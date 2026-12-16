<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * WP-CLI commands: wp saiteki <sitemap|indexnow|google|log> ...
 */
class Saiteki_CLI {

    public static function register() {
        if ( ! class_exists( 'WP_CLI' ) ) return;
        WP_CLI::add_command( 'saiteki sitemap', 'Saiteki_CLI_Sitemap' );
        WP_CLI::add_command( 'saiteki indexnow', 'Saiteki_CLI_IndexNow' );
        WP_CLI::add_command( 'saiteki google', 'Saiteki_CLI_Google' );
        WP_CLI::add_command( 'saiteki log', 'Saiteki_CLI_Log' );
    }

    /**
     * Loads the indexing module even when instant indexing is switched off (manual commands).
     */
    public static function indexing() {
        require_once SAITEKI_PATH . 'includes/class-saiteki-indexing.php';
    }

    public static function sitemap_module() {
        require_once SAITEKI_PATH . 'includes/class-saiteki-sitemap.php';
    }

    /**
     * Prints the result of one IndexNow or Google request.
     */
    public static function report( string $label, int $code, string $message ) {
        $line = sprintf( '%s: HTTP %d%s', $label, $code, $message !== '' ? ' (' . $message . ')' : '' );
        if ( Saiteki_Indexing::ok_code( $code ) ) {
            WP_CLI::success( $line );
        } else {
            WP_CLI::warning( $line );
        }
    }
}

if ( class_exists( 'WP_CLI_Command' ) ) :

/**
 * Sitemap tools.
 */
class Saiteki_CLI_Sitemap extends WP_CLI_Command {

    /**
     * Rebuilds the cached sitemap index on the next request.
     *
     * ## EXAMPLES
     *
     *     wp saiteki sitemap flush
     */
    public function flush( $args, $assoc_args ) {
        Saiteki_CLI::sitemap_module();
        delete_transient( Saiteki_Sitemap::INDEX_CACHE );
        WP_CLI::success( 'The sitemap index will be rebuilt on the next request.' );
    }

    /**
     * Prints the URLs of the sitemap files.
     *
     * ## EXAMPLES
     *
     *     wp saiteki sitemap url
     */
    public function url( $args, $assoc_args ) {
        Saiteki_CLI::sitemap_module();
        $o     = Saiteki_Core::get_options();
        $pages = Saiteki_Sitemap::page_count();
        WP_CLI::line( Saiteki_Sitemap::index_url( $o ) );
        WP_CLI::line( Saiteki_Sitemap::pages_url( $o ) );
        for ( $i = 1; $i <= $pages; $i++ ) {
            WP_CLI::line( Saiteki_Sitemap::chunk_url( $i, $o ) );
        }
        if ( $o['enable_sitemap_cleaner'] !== '1' ) {
            WP_CLI::warning( 'The sitemap engine is switched off: these URLs are not served.' );
        }
    }
}

/**
 * IndexNow tools.
 */
class Saiteki_CLI_IndexNow extends WP_CLI_Command {

    /**
     * Sends URLs to IndexNow.
     *
     * ## OPTIONS
     *
     * [<url>...]
     * : One or more URLs of this site.
     *
     * [--since=<date>]
     * : All published posts changed since this date (anything strtotime() understands, e.g. "2026-12-01" or "-2 days").
     *
     * [--dry-run]
     * : Only list the URLs.
     *
     * ## EXAMPLES
     *
     *     wp saiteki indexnow submit https://example.com/my-post/
     *     wp saiteki indexnow submit --since="-1 day"
     */
    public function submit( $args, $assoc_args ) {
        global $wpdb;
        Saiteki_CLI::indexing();

        $urls  = array();
        $host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
        foreach ( $args as $url ) {
            if ( (string) wp_parse_url( $url, PHP_URL_HOST ) !== $host ) {
                WP_CLI::warning( "Skipped (other host): $url" );
                continue;
            }
            $urls[] = esc_url_raw( $url );
        }

        if ( isset( $assoc_args['since'] ) ) {
            $since = strtotime( (string) $assoc_args['since'] );
            if ( ! $since ) WP_CLI::error( 'Invalid --since date.' );
            $types  = Saiteki_Core::post_types();
            $holder = implode( ',', array_fill( 0, count( $types ), '%s' ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            $ids = $wpdb->get_col( $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_password = '' AND post_type IN ($holder) AND post_modified_gmt >= %s ORDER BY ID ASC",
                array_merge( $types, array( gmdate( 'Y-m-d H:i:s', $since ) ) )
            ) );
            foreach ( (array) $ids as $id ) {
                if ( Saiteki_Core::is_hidden( (int) $id ) ) continue;
                $url = get_permalink( (int) $id );
                if ( $url ) $urls[] = $url;
            }
        }

        $urls = array_values( array_unique( $urls ) );
        if ( empty( $urls ) ) WP_CLI::error( 'No URLs to send.' );

        if ( isset( $assoc_args['dry-run'] ) ) {
            foreach ( $urls as $url ) WP_CLI::line( $url );
            WP_CLI::success( count( $urls ) . ' URLs (not sent).' );
            return;
        }

        if ( Saiteki_Indexing::indexnow_key() === '' ) WP_CLI::error( 'No IndexNow key. Run: wp saiteki indexnow key --regenerate' );

        $response = Saiteki_Indexing::ping_indexnow( $urls, 'cli' );
        if ( is_wp_error( $response ) ) WP_CLI::error( $response->get_error_message() );
        $code = (int) wp_remote_retrieve_response_code( $response );
        Saiteki_CLI::report( count( $urls ) . ' URLs', $code, Saiteki_Indexing::indexnow_message( $code ) );
    }

    /**
     * Shows the IndexNow key and the URL of the key file.
     *
     * ## OPTIONS
     *
     * [--regenerate]
     * : Generate a new key. The old key file stops working immediately.
     *
     * ## EXAMPLES
     *
     *     wp saiteki indexnow key
     */
    public function key( $args, $assoc_args ) {
        Saiteki_CLI::indexing();
        if ( isset( $assoc_args['regenerate'] ) ) {
            if ( Saiteki_Indexing::regenerate_indexnow_key() === '' ) WP_CLI::error( 'The key could not be encrypted (OpenSSL).' );
            WP_CLI::success( 'New key generated.' );
        }
        $key = Saiteki_Indexing::indexnow_key();
        if ( $key === '' ) WP_CLI::error( 'No readable key stored. Run with --regenerate.' );
        WP_CLI::line( $key );
        WP_CLI::line( Saiteki_Indexing::indexnow_key_url() );
    }
}

/**
 * Google Indexing API tools.
 */
class Saiteki_CLI_Google extends WP_CLI_Command {

    /**
     * Tests every stored key: requests an access token. Uses no indexing quota.
     *
     * ## EXAMPLES
     *
     *     wp saiteki google test
     */
    public function test( $args, $assoc_args ) {
        Saiteki_CLI::indexing();
        $keys = Saiteki_Indexing::get_google_keys();
        if ( empty( $keys ) ) WP_CLI::error( 'No Google keys stored.' );

        $rows = array();
        $bad  = 0;
        foreach ( $keys as $i => $sa ) {
            $result = Saiteki_Indexing::test_google_key( $i );
            if ( is_wp_error( $result ) ) $bad++;
            $rows[] = array(
                '#'       => $i + 1,
                'account' => (string) ( $sa['client_email'] ?? '?' ),
                'result'  => is_wp_error( $result ) ? $result->get_error_message() : 'OK',
            );
        }
        WP_CLI\Utils\format_items( 'table', $rows, array( '#', 'account', 'result' ) );
        if ( $bad > 0 ) {
            WP_CLI::warning( "$bad of " . count( $keys ) . ' keys failed.' );
        } else {
            WP_CLI::success( count( $keys ) . ' keys OK.' );
        }
    }

    /**
     * Reports one URL to Google with the next key of the rotation. Uses indexing quota.
     *
     * ## OPTIONS
     *
     * <url>
     * : URL of this site.
     *
     * ## EXAMPLES
     *
     *     wp saiteki google submit https://example.com/my-video/
     */
    public function submit( $args, $assoc_args ) {
        Saiteki_CLI::indexing();
        $url = esc_url_raw( (string) $args[0] );
        if ( (string) wp_parse_url( $url, PHP_URL_HOST ) !== (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) {
            WP_CLI::error( 'The URL does not belong to this site.' );
        }
        if ( Saiteki_Indexing::google_key_count() === 0 ) WP_CLI::error( 'No Google keys stored.' );

        $code  = Saiteki_Indexing::ping_google_api( $url, 'cli' );
        $entry = Saiteki_Indexing::get_log()[0] ?? array();
        Saiteki_CLI::report( (string) ( $entry['account'] ?? 'Google' ), $code, (string) ( $entry['message'] ?? '' ) );
    }
}

/**
 * Log of the IndexNow and Google requests.
 */
class Saiteki_CLI_Log extends WP_CLI_Command {

    /**
     * Lists the latest requests.
     *
     * ## OPTIONS
     *
     * [--limit=<n>]
     * : Number of entries.
     * ---
     * default: 20
     * ---
     *
     * [--format=<format>]
     * : table, csv, json or yaml.
     * ---
     * default: table
     * ---
     *
     * ## EXAMPLES
     *
     *     wp saiteki log list --limit=50
     *
     * @subcommand list
     */
    public function list_( $args, $assoc_args ) {
        Saiteki_CLI::indexing();
        $rows = array();
        foreach ( array_slice( Saiteki_Indexing::get_log(), 0, max( 1, (int) $assoc_args['limit'] ) ) as $e ) {
            $rows[] = array(
                'time'    => wp_date( 'Y-m-d H:i:s', (int) $e['t'] ),
                'service' => $e['service'],
                'urls'    => (int) $e['count'],
                'url'     => $e['url'],
                'code'    => (int) $e['code'],
                'message' => $e['message'],
                'account' => $e['account'],
                'source'  => $e['source'] ?? '',
            );
        }
        if ( empty( $rows ) ) {
            WP_CLI::line( 'The log is empty.' );
            return;
        }
        WP_CLI\Utils\format_items( (string) $assoc_args['format'], $rows, array( 'time', 'service', 'urls', 'url', 'code', 'message', 'account', 'source' ) );
    }

    /**
     * Empties the log.
     *
     * ## EXAMPLES
     *
     *     wp saiteki log clear
     */
    public function clear( $args, $assoc_args ) {
        Saiteki_CLI::indexing();
        Saiteki_Indexing::clear_log();
        WP_CLI::success( 'Log cleared.' );
    }
}

endif;
