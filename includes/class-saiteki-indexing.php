<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Instant indexing: IndexNow and the Google Indexing API (multi-key rotation).
 *
 * IndexNow: new posts, changed posts (at most once a day per post) and removed posts.
 * Google:   new posts with a video (optionally only livestreams).
 * Every request is written to a short log that the admin screen and WP-CLI show.
 */
class Saiteki_Indexing {
    /** URLs per IndexNow request while a long-running process (bulk import) keeps publishing. */
    const INDEXNOW_FLUSH_AT = 500;

    /** Entries kept in the log. */
    const LOG_SIZE = 100;
    const LOG_OPTION = 'saiteki_index_log';

    /** Post meta: time of the last IndexNow notification about a changed post. */
    const META_SENT = '_saiteki_indexnow_sent';

    /** Notifications from REST requests wait here for one minute (see defer_rest()). */
    const PENDING = 'saiteki_index_pending';
    const CRON    = 'saiteki_index_deferred';

    /** Largest accepted key file / pasted key input in bytes. */
    const MAX_KEY_INPUT = 1048576;

    private static $options = array();

    /** URLs to send to IndexNow in one batch: url => array( post_id, check ). */
    private static $indexnow_queue = array();

    /** Post IDs published during this request that still have to be checked for the Google Indexing API. */
    private static $google_queue = array();

    /** Permalinks of published posts captured before an update: post_id => url. */
    private static $old_urls = array();

    public static function init( $options ) {
        self::$options = $options;

        // Auto-generate an (encrypted) IndexNow key on first run, or when the stored one
        // can no longer be decrypted (e.g. the wp-config.php salts were changed).
        // A failed attempt is not repeated for an hour, so a broken OpenSSL setup cannot
        // turn every request into a settings write.
        if ( self::indexnow_key() === '' && ! get_transient( 'saiteki_indexnow_regen_lock' ) ) {
            self::regenerate_indexnow_key();
        }

        // parse_request runs before the main query: no 404 query for the key file.
        add_action( 'parse_request', array( __CLASS__, 'serve_indexnow_txt' ), 1 );
        add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
        add_action( 'pre_post_update', array( __CLASS__, 'remember_url' ), 10, 1 );
        add_action( 'post_updated', array( __CLASS__, 'on_update' ), 10, 3 );
        add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ), 10, 2 );
        add_action( self::CRON, array( __CLASS__, 'run_deferred' ) );
    }

    /**
     * The block editor publishes through the REST API and saves the fields of the Saiteki box
     * in a second request right after. Notifications from REST requests therefore wait one
     * minute (WP-Cron), so a "noindex" set together with the first publish is respected.
     */
    private static function defer_rest(): bool {
        return defined( 'REST_REQUEST' ) && REST_REQUEST && ! doing_action( self::CRON );
    }

    private static function store_pending( string $kind, array $items ) {
        $pending = get_option( self::PENDING, array() );
        $pending = is_array( $pending ) ? $pending : array();
        $current = isset( $pending[ $kind ] ) && is_array( $pending[ $kind ] ) ? $pending[ $kind ] : array();
        $pending[ $kind ] = $current + $items; // keys are URLs or post IDs: union keeps them
        update_option( self::PENDING, $pending, false );
        if ( ! wp_next_scheduled( self::CRON ) ) {
            wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON );
        }
    }

    /**
     * WP-Cron: sends the notifications collected in REST requests.
     */
    public static function run_deferred() {
        $pending = get_option( self::PENDING, array() );
        delete_option( self::PENDING );
        if ( ! is_array( $pending ) ) return;

        if ( ! empty( $pending['indexnow'] ) && is_array( $pending['indexnow'] ) ) {
            self::$indexnow_queue = $pending['indexnow'] + self::$indexnow_queue;
            self::flush_indexnow();
        }
        if ( ! empty( $pending['google'] ) && is_array( $pending['google'] ) ) {
            self::$google_queue = $pending['google'] + self::$google_queue;
            self::flush_google();
        }
    }

    private static function opt( string $key ): string {
        if ( empty( self::$options ) ) self::$options = Saiteki_Core::get_options();
        return (string) ( self::$options[ $key ] ?? '' );
    }

    // -----------------------------------------------------------------
    // IndexNow key
    // -----------------------------------------------------------------

    public static function indexnow_key(): string {
        if ( empty( self::$options ) ) self::$options = Saiteki_Core::get_options();
        return (string) Saiteki_Crypto::decrypt( self::$options['indexnow_key'] ?? '' );
    }

    public static function regenerate_indexnow_key(): string {
        $new_key   = bin2hex( random_bytes( 16 ) );
        $encrypted = Saiteki_Crypto::encrypt( $new_key );
        if ( ! is_string( $encrypted ) || $encrypted === '' ) {
            set_transient( 'saiteki_indexnow_regen_lock', 1, HOUR_IN_SECONDS );
            return '';
        }
        delete_transient( 'saiteki_indexnow_regen_lock' );
        self::$options = Saiteki_Core::update_options( array( 'indexnow_key' => $encrypted ) );
        return $new_key;
    }

    public static function indexnow_key_url(): string {
        $key = self::indexnow_key();
        return $key === '' ? '' : home_url( '/' . $key . '.txt' );
    }

    /**
     * Serves /{key}.txt so IndexNow can verify ownership. Only .txt requests decrypt the key.
     */
    public static function serve_indexnow_txt() {
        if ( ! isset( $_SERVER['REQUEST_URI'] ) ) return;
        $path = (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
        if ( ! str_ends_with( $path, '.txt' ) ) return;

        $key = self::indexnow_key();
        if ( $key === '' ) return;

        $expected = (string) wp_parse_url( home_url( '/' . $key . '.txt' ), PHP_URL_PATH );
        if ( $path === $expected ) {
            status_header( 200 );
            header( 'Content-Type: text/plain; charset=utf-8' );
            header( 'X-Robots-Tag: noindex' );
            echo esc_html( $key );
            exit;
        }
    }

    // -----------------------------------------------------------------
    // Post events
    // -----------------------------------------------------------------

    /**
     * True for published posts of a handled type that may be reported (no password).
     */
    private static function reportable( $post ): bool {
        return $post instanceof WP_Post
            && $post->post_password === ''
            && in_array( $post->post_type, Saiteki_Core::post_types( self::$options ?: null ), true );
    }

    /**
     * New posts: IndexNow and Google. Posts leaving "publish": IndexNow (removed URL).
     */
    public static function on_transition( $new_status, $old_status, $post ) {
        if ( ! self::reportable( $post ) ) return;

        if ( $new_status === 'publish' && $old_status !== 'publish' ) {
            $url = get_permalink( $post->ID );
            if ( ! $url || ! apply_filters( 'saiteki_should_index', true, $post, $url ) ) return;

            self::queue_indexnow( $url, (int) $post->ID, true );
            if ( self::google_key_count() > 0 ) {
                self::queue_google( (int) $post->ID );
            }
            return;
        }

        // Trashed, unpublished, made private: tell IndexNow that the URL changed (it is gone now).
        if ( $old_status === 'publish' && $new_status !== 'publish' && self::opt( 'indexnow_deletions' ) === '1' ) {
            $url = self::$old_urls[ $post->ID ] ?? '';
            if ( $url !== '' ) self::queue_indexnow( $url, (int) $post->ID, false );
        }
    }

    /**
     * Captures the permalink of a published post before it is changed or trashed:
     * afterwards the slug may differ (WordPress appends "__trashed").
     */
    public static function remember_url( $post_id ) {
        $post = get_post( $post_id );
        if ( $post instanceof WP_Post && $post->post_status === 'publish' && self::reportable( $post ) ) {
            self::$old_urls[ (int) $post_id ] = (string) get_permalink( $post );
        }
    }

    /**
     * Changed posts: IndexNow at most once a day per post. A changed URL is always reported,
     * together with the old one.
     */
    public static function on_update( $post_id, $after, $before ) {
        if ( self::opt( 'indexnow_updates' ) !== '1' ) return;
        if ( ! $after instanceof WP_Post || ! $before instanceof WP_Post ) return;
        if ( $after->post_status !== 'publish' || $before->post_status !== 'publish' || ! self::reportable( $after ) ) return;

        $new_url = (string) get_permalink( $after );
        $old_url = self::$old_urls[ (int) $post_id ] ?? $new_url;
        $moved   = $old_url !== $new_url;

        $changed = $moved
            || $after->post_title !== $before->post_title
            || $after->post_content !== $before->post_content
            || $after->post_excerpt !== $before->post_excerpt;
        if ( ! $changed ) return;

        $last = (int) get_post_meta( $post_id, self::META_SENT, true );
        if ( ! $moved && $last > time() - DAY_IN_SECONDS ) return;
        if ( ! apply_filters( 'saiteki_should_index', true, $after, $new_url ) ) return;

        update_post_meta( $post_id, self::META_SENT, time() );
        self::queue_indexnow( $new_url, (int) $post_id, true );
        if ( $moved ) self::queue_indexnow( $old_url, (int) $post_id, false );
    }

    /**
     * Published posts deleted without the trash.
     */
    public static function on_delete( $post_id, $post = null ) {
        if ( self::opt( 'indexnow_deletions' ) !== '1' ) return;
        $post = $post instanceof WP_Post ? $post : get_post( $post_id );
        if ( ! $post instanceof WP_Post || $post->post_status !== 'publish' || ! self::reportable( $post ) ) return;
        $url = (string) get_permalink( $post );
        if ( $url !== '' ) self::queue_indexnow( $url, (int) $post_id, false );
    }

    // -----------------------------------------------------------------
    // Google queue
    // -----------------------------------------------------------------

    /**
     * Collects a published post for the Google Indexing API.
     *
     * Google is only notified about posts that contain a video. That cannot be decided here:
     * importers (yunyu) publish the post first and store the video ID as post meta afterwards.
     * The check therefore runs one step later: when the next post is published, or at shutdown.
     */
    private static function queue_google( int $post_id ) {
        self::flush_google(); // earlier posts of this request are complete by now

        if ( empty( self::$google_queue ) && ! has_action( 'shutdown', array( __CLASS__, 'flush_google' ) ) ) {
            add_action( 'shutdown', array( __CLASS__, 'flush_google' ), 5 );
        }
        self::$google_queue[ $post_id ] = true;
    }

    public static function flush_google() {
        if ( empty( self::$google_queue ) ) return;
        if ( self::defer_rest() ) {
            self::store_pending( 'google', self::$google_queue );
            self::$google_queue = array();
            return;
        }
        $ids                = array_keys( self::$google_queue );
        self::$google_queue = array();

        foreach ( $ids as $post_id ) {
            if ( get_post_status( $post_id ) !== 'publish' || Saiteki_Core::is_hidden( $post_id ) ) continue;
            if ( ! self::post_has_video( $post_id ) ) continue;
            if ( self::opt( 'google_live_only' ) === '1' && ! self::post_is_live( $post_id ) ) continue;
            $url = get_permalink( $post_id );
            if ( $url ) self::ping_google_api( $url );
        }
    }

    /**
     * True when the post contains a video: Saiteki's own video detection, or the video ID
     * stored by the yunyu importer.
     */
    public static function post_has_video( int $post_id ): bool {
        if ( Saiteki_Core::video( $post_id )['video_id'] !== '' ) return true;
        foreach ( array( '_yunyu_video', '_yunyu_video_id', 'yunyu_video_id' ) as $meta_key ) {
            if ( (string) get_post_meta( $post_id, $meta_key, true ) !== '' ) return true;
        }
        return false;
    }

    /**
     * True when the post is a livestream: a real start time is known (see Saiteki_Core::video()).
     * These are the pages Google's Indexing API is officially meant for (BroadcastEvent).
     */
    public static function post_is_live( int $post_id ): bool {
        $start = (string) ( Saiteki_Core::video( $post_id )['live_start'] ?? '' );
        return $start !== '' && false !== strtotime( $start );
    }

    // -----------------------------------------------------------------
    // IndexNow queue
    // -----------------------------------------------------------------

    /**
     * Collects a URL for IndexNow.
     *
     * IndexNow answers with HTTP 429 when a site sends many single-URL requests in a row
     * (bulk imports). All URLs of one request or CLI run are therefore sent together:
     * at shutdown, or earlier whenever INDEXNOW_FLUSH_AT URLs have piled up.
     *
     * @param bool $check Drop the URL at sending time if the post is marked noindex by then
     *                    (the editor saves its fields after the status change).
     */
    private static function queue_indexnow( string $url, int $post_id = 0, bool $check = true ) {
        if ( empty( self::$indexnow_queue ) && ! has_action( 'shutdown', array( __CLASS__, 'flush_indexnow' ) ) ) {
            add_action( 'shutdown', array( __CLASS__, 'flush_indexnow' ), 5 );
        }
        self::$indexnow_queue[ $url ] = array( $post_id, $check );

        if ( count( self::$indexnow_queue ) >= self::INDEXNOW_FLUSH_AT ) {
            self::flush_indexnow();
        }
    }

    public static function flush_indexnow() {
        if ( empty( self::$indexnow_queue ) ) return;
        $queue                = self::$indexnow_queue;
        self::$indexnow_queue = array();
        if ( self::defer_rest() ) {
            self::store_pending( 'indexnow', $queue );
            return;
        }

        $urls = array();
        foreach ( $queue as $url => $entry ) {
            list( $post_id, $check ) = $entry;
            if ( $check && $post_id > 0 && Saiteki_Core::is_hidden( $post_id ) ) continue;
            $urls[] = $url;
        }
        if ( $urls ) self::ping_indexnow( $urls );
    }

    /**
     * Sends one or more URLs to IndexNow (up to 10,000 per request) and logs every request.
     *
     * @param string|string[] $urls
     * @return array|WP_Error|null Response of the last request, null without key or URLs.
     */
    public static function ping_indexnow( $urls, string $source = 'auto' ) {
        $key  = self::indexnow_key();
        $urls = array_values( array_unique( array_filter( (array) $urls ) ) );
        if ( $key === '' || empty( $urls ) ) return null;
        $host = wp_parse_url( home_url(), PHP_URL_HOST );

        $response = null;
        foreach ( array_chunk( $urls, 10000 ) as $chunk ) {
            $response = wp_remote_post( 'https://api.indexnow.org/indexnow', array(
                'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
                'body'    => wp_json_encode( array(
                    'host'        => $host,
                    'key'         => $key,
                    'keyLocation' => home_url( '/' . $key . '.txt' ),
                    'urlList'     => $chunk,
                ) ),
                'timeout' => 8,
            ) );
            $code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
            self::log( 'indexnow', $chunk, $code, is_wp_error( $response ) ? $response->get_error_message() : self::indexnow_message( $code ), '', $source );
        }
        return $response;
    }

    public static function indexnow_message( int $code ): string {
        switch ( $code ) {
            case 200:
            case 202: return __( 'Accepted', 'saiteki' );
            case 400: return __( 'Bad request', 'saiteki' );
            case 403: return __( 'Key not verified', 'saiteki' );
            case 422: return __( 'URL does not belong to this host', 'saiteki' );
            case 429: return __( 'Too many requests', 'saiteki' );
        }
        return '';
    }

    // -----------------------------------------------------------------
    // Google keys
    // -----------------------------------------------------------------

    /**
     * Turns decoded JSON into a list of service-account arrays (accepts a single key or a list).
     */
    public static function normalize_key_list( $json ): array {
        if ( ! is_array( $json ) || empty( $json ) ) return array();
        $list = isset( $json[0] ) && is_array( $json[0] ) ? $json : array( $json );
        return array_values( array_filter( $list, 'is_array' ) );
    }

    /**
     * True when the keys come from a file named in wp-config.php (SAITEKI_GOOGLE_KEYS_FILE):
     * they are then never stored in the database and cannot be changed in the admin.
     */
    public static function keys_from_file(): bool {
        return defined( 'SAITEKI_GOOGLE_KEYS_FILE' ) && is_string( SAITEKI_GOOGLE_KEYS_FILE ) && SAITEKI_GOOGLE_KEYS_FILE !== '';
    }

    /**
     * Problem with the key file, '' when it is fine (or not used).
     */
    public static function key_file_error(): string {
        if ( ! self::keys_from_file() ) return '';
        $file = (string) SAITEKI_GOOGLE_KEYS_FILE;
        if ( ! is_file( $file ) || ! is_readable( $file ) ) {
            return __( 'The key file named in SAITEKI_GOOGLE_KEYS_FILE does not exist or cannot be read.', 'saiteki' );
        }
        if ( filesize( $file ) > self::MAX_KEY_INPUT ) {
            return __( 'The key file is larger than 1 MB.', 'saiteki' );
        }
        if ( empty( self::read_key_file() ) ) {
            return __( 'The key file contains no valid service account JSON.', 'saiteki' );
        }
        return '';
    }

    /**
     * True when the key file lies inside the WordPress directory, where the web server might serve it.
     */
    public static function key_file_in_webroot(): bool {
        if ( ! self::keys_from_file() ) return false;
        $file = realpath( (string) SAITEKI_GOOGLE_KEYS_FILE );
        $root = realpath( ABSPATH );
        return $file && $root && str_starts_with( $file, trailingslashit( $root ) );
    }

    private static function read_key_file(): array {
        static $cache = null;
        if ( null !== $cache ) return $cache;
        $cache = array();

        $file = (string) SAITEKI_GOOGLE_KEYS_FILE;
        if ( ! is_file( $file ) || ! is_readable( $file ) || filesize( $file ) > self::MAX_KEY_INPUT ) return $cache;
        $raw = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file named by the site owner
        if ( ! is_string( $raw ) ) return $cache;

        list( $valid ) = self::parse_google_input( $raw );
        $cache = $valid;
        return $cache;
    }

    /**
     * Returns the decoded service-account key list (always a list, even for a single key).
     */
    public static function get_google_keys(): array {
        if ( self::keys_from_file() ) return self::read_key_file();
        $stored = saiteki_get_setting( 'saiteki_google_keys', '' );
        if ( ! is_string( $stored ) || $stored === '' ) return array();
        return self::normalize_key_list( json_decode( Saiteki_Crypto::decrypt( $stored ), true ) );
    }

    /**
     * Number of usable keys, without decrypting anything in database mode.
     */
    public static function google_key_count(): int {
        if ( self::keys_from_file() ) return count( self::read_key_file() );
        return (int) ( empty( self::$options ) ? Saiteki_Core::get_options() : self::$options )['google_key_count'];
    }

    /**
     * True when keys are stored but cannot be decrypted any more (salts changed).
     */
    public static function google_keys_unreadable(): bool {
        if ( self::keys_from_file() ) return false;
        $stored = saiteki_get_setting( 'saiteki_google_keys', '' );
        return is_string( $stored ) && $stored !== '' && empty( self::get_google_keys() );
    }

    /**
     * Stores the key list encrypted and updates the key counter. Not possible in file mode.
     */
    public static function save_google_keys( array $keys, bool $reset_rotation = true ): void {
        if ( self::keys_from_file() ) return;
        $keys = array_values( $keys );
        if ( empty( $keys ) ) {
            saiteki_delete_setting( 'saiteki_google_keys' );
            saiteki_delete_setting( 'saiteki_google_key_index' );
        } else {
            saiteki_update_setting( 'saiteki_google_keys', Saiteki_Crypto::encrypt( (string) wp_json_encode( $keys ) ) );
            if ( $reset_rotation ) {
                saiteki_update_setting( 'saiteki_google_key_index', 0 );
            }
        }
        self::$options = Saiteki_Core::update_options( array( 'google_key_count' => count( $keys ) ) );
    }

    /**
     * Parses pasted service-account JSON. Several files may be pasted one after another.
     *
     * @return array{0: array, 1: int} Valid keys and the number of skipped entries.
     */
    public static function parse_google_input( string $input ): array {
        $input = trim( $input );
        if ( $input === '' ) return array( array(), 0 );
        if ( strlen( $input ) > self::MAX_KEY_INPUT ) return array( array(), 1 );

        $fixed  = '[' . preg_replace( '/\}\s*,?\s*\{/', '},{', trim( $input, "[] \t\n\r\0\x0B," ) ) . ']';
        $parsed = json_decode( $fixed, true, 16 );
        if ( ! is_array( $parsed ) ) return array( array(), 1 );

        $valid = array();
        foreach ( $parsed as $sa ) {
            if ( is_array( $sa ) && ! empty( $sa['client_email'] ) && is_string( $sa['client_email'] ) && ! empty( $sa['private_key'] )
                && is_string( $sa['private_key'] ) && openssl_pkey_get_private( $sa['private_key'] ) ) {
                $valid[ strtolower( $sa['client_email'] ) ] = $sa; // the same account pasted twice counts once
            }
        }
        return array( array_values( $valid ), count( $parsed ) - count( $valid ) );
    }

    // -----------------------------------------------------------------
    // Google requests
    // -----------------------------------------------------------------

    /**
     * Reports one URL to Google. Multi-key rotation: one key per reported post, round robin.
     *
     * @return int HTTP status code, 0 when nothing was sent.
     */
    public static function ping_google_api( $url, string $source = 'auto' ): int {
        $keys = self::get_google_keys();
        if ( empty( $keys ) ) return 0;

        $total         = count( $keys );
        $current_index = (int) saiteki_get_setting( 'saiteki_google_key_index', 0 );
        $active_key    = $keys[ $current_index % $total ];
        if ( $total > 1 ) {
            saiteki_update_setting( 'saiteki_google_key_index', $current_index + 1 );
        }

        if ( empty( $active_key['client_email'] ) || empty( $active_key['private_key'] ) ) return 0;
        $account = (string) $active_key['client_email'];

        $error = '';
        $token = self::get_access_token( $active_key, false, $error );
        if ( $token === '' ) {
            self::log( 'google', array( (string) $url ), 0, $error !== '' ? $error : __( 'No access token', 'saiteki' ), $account, $source );
            return 0;
        }

        $response = wp_remote_post( 'https://indexing.googleapis.com/v3/urlNotifications:publish', array(
            'headers' => array(
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $token,
            ),
            'body'    => wp_json_encode( array( 'url' => $url, 'type' => 'URL_UPDATED' ) ),
            'timeout' => 8,
        ) );

        if ( is_wp_error( $response ) ) {
            self::log( 'google', array( (string) $url ), 0, $response->get_error_message(), $account, $source );
            return 0;
        }
        $code    = (int) wp_remote_retrieve_response_code( $response );
        $body    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        $message = 200 === $code ? __( 'Accepted', 'saiteki' ) : ( is_array( $body ) && ! empty( $body['error']['message'] ) ? (string) $body['error']['message'] : '' );
        self::log( 'google', array( (string) $url ), $code, $message, $account, $source );
        return $code;
    }

    /**
     * Checks that a stored key can still obtain an access token. Uses no indexing quota.
     *
     * @return true|WP_Error
     */
    public static function test_google_key( int $position ) {
        $keys = self::get_google_keys();
        if ( ! isset( $keys[ $position ] ) ) {
            return new WP_Error( 'saiteki_no_key', __( 'This key does not exist any more.', 'saiteki' ) );
        }
        $error = '';
        $token = self::get_access_token( $keys[ $position ], true, $error );
        if ( $token === '' ) {
            return new WP_Error( 'saiteki_token', $error !== '' ? $error : __( 'Google did not return an access token.', 'saiteki' ) );
        }
        return true;
    }

    /**
     * OAuth access token for a service account. Tokens are valid for 60 minutes and are
     * cached (encrypted) for 55, so only the first publish per hour and key waits for Google.
     */
    private static function get_access_token( array $sa, bool $fresh = false, string &$error = '' ): string {
        $cache_key = 'saiteki_gtoken_' . md5( (string) $sa['client_email'] );
        if ( ! $fresh ) {
            $cached = get_transient( $cache_key );
            if ( is_string( $cached ) && $cached !== '' ) {
                $token = Saiteki_Crypto::decrypt( $cached );
                if ( $token !== '' ) return $token;
            }
        }

        $b64url = static fn( string $s ): string => rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
        $now    = time();
        $input  = $b64url( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) ) . '.' . $b64url( wp_json_encode( array(
            'iss'   => $sa['client_email'],
            'scope' => 'https://www.googleapis.com/auth/indexing',
            'aud'   => 'https://oauth2.googleapis.com/token',
            'exp'   => $now + 3600,
            'iat'   => $now,
        ) ) );

        $signature = '';
        if ( ! openssl_sign( $input, $signature, (string) $sa['private_key'], 'SHA256' ) ) {
            $error = __( 'The private key cannot be used for signing.', 'saiteki' );
            return '';
        }

        $response = wp_remote_post( 'https://oauth2.googleapis.com/token', array(
            'timeout' => 8,
            'body'    => array(
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $input . '.' . $b64url( $signature ),
            ),
        ) );
        if ( is_wp_error( $response ) ) {
            $error = $response->get_error_message();
            return '';
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $body['access_token'] ) ) {
            $error = is_array( $body ) && ! empty( $body['error_description'] )
                ? (string) $body['error_description']
                : 'HTTP ' . (int) wp_remote_retrieve_response_code( $response );
            return '';
        }

        $ttl = max( 60, (int) ( $body['expires_in'] ?? 3600 ) - 300 );
        set_transient( $cache_key, Saiteki_Crypto::encrypt( (string) $body['access_token'] ), $ttl );
        return (string) $body['access_token'];
    }

    /**
     * Repairs private keys that lost their "\n" escapes in versions <= 1.2.0
     * ("-----BEGIN PRIVATE KEY-----nMIIE...n-----END PRIVATE KEY-----n").
     * PEM bodies are split into 64-character lines, so every 65th character is the lost newline.
     */
    public static function repair_private_key( string $pem ): string {
        if ( str_contains( $pem, "\n" ) ) return $pem;
        if ( ! preg_match( '/^-----BEGIN ([A-Z ]+)-----n(.+)n-----END \1-----n?$/s', $pem, $m ) ) return $pem;

        $body  = $m[2];
        $lines = array();
        while ( strlen( $body ) > 64 ) {
            if ( $body[64] !== 'n' ) return $pem; // not the expected layout, leave untouched
            $lines[] = substr( $body, 0, 64 );
            $body    = substr( $body, 65 );
        }
        $lines[] = $body;

        return "-----BEGIN {$m[1]}-----\n" . implode( "\n", $lines ) . "\n-----END {$m[1]}-----\n";
    }

    // -----------------------------------------------------------------
    // Log
    // -----------------------------------------------------------------

    /**
     * Adds one request to the log (newest first, LOG_SIZE entries, not autoloaded).
     *
     * @param string   $service 'indexnow' or 'google'.
     * @param string[] $urls    URLs of the request; only the first one and the count are kept.
     */
    public static function log( string $service, array $urls, int $code, string $message, string $account = '', string $source = 'auto' ) {
        $log = get_option( self::LOG_OPTION, array() );
        $log = is_array( $log ) ? $log : array();
        array_unshift( $log, array(
            't'       => time(),
            'service' => $service,
            'url'     => (string) ( $urls[0] ?? '' ),
            'count'   => count( $urls ),
            'code'    => $code,
            'message' => mb_substr( $message, 0, 300 ),
            'account' => $account,
            'source'  => $source,
        ) );
        update_option( self::LOG_OPTION, array_slice( $log, 0, self::LOG_SIZE ), false );
    }

    public static function get_log(): array {
        $log = get_option( self::LOG_OPTION, array() );
        return is_array( $log ) ? $log : array();
    }

    public static function clear_log() {
        delete_option( self::LOG_OPTION );
    }

    /**
     * True for HTTP codes that mean "accepted".
     */
    public static function ok_code( int $code ): bool {
        return $code >= 200 && $code < 300;
    }
}
