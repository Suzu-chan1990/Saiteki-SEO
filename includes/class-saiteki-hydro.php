<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Bridge to Hydro Shortlinks: the Hydro short URL becomes the rel="shortlink" of a post.
 * og:url stays the canonical URL.
 *
 * Hydro creates its links itself (on import). Saiteki only reads them:
 *  - the result is memoized per request (core asks twice: <head> tag + HTTP Link header),
 *  - the slug is remembered in post meta (_saiteki_hydro_slug) and re-checked with a
 *    lookup on Hydro's unique slug index, so Hydro's API is only asked once per post
 *    (or again if the link was deleted or the permalink changed).
 */
class Saiteki_Hydro {
    const META = '_saiteki_hydro_slug';

    public static function init( array $options ) {
        // Hydro's API module loads later (plugins_loaded, 25): availability is checked when the filter runs.
        add_filter( 'pre_get_shortlink', array( __CLASS__, 'shortlink' ), 10, 2 );
    }

    public static function available(): bool {
        return function_exists( 'hydro_create_or_get_shortlink' );
    }

    /**
     * pre_get_shortlink: returns the Hydro short URL of a published post.
     */
    public static function shortlink( $return, $id ) {
        static $memo = array();

        if ( false !== $return || ! self::available() ) return $return;
        $post = $id ? get_post( $id ) : ( is_singular() ? get_queried_object() : null );
        if ( ! $post instanceof WP_Post || $post->post_status !== 'publish' ) return $return;
        if ( ! in_array( $post->post_type, Saiteki_Core::post_types(), true ) ) return $return;

        if ( ! array_key_exists( $post->ID, $memo ) ) {
            $memo[ $post->ID ] = self::resolve( $post );
        }
        return $memo[ $post->ID ] !== '' ? $memo[ $post->ID ] : $return;
    }

    private static function resolve( WP_Post $post ): string {
        global $wpdb;
        $permalink = (string) get_permalink( $post );
        $slug      = (string) get_post_meta( $post->ID, self::META, true );

        if ( $slug !== '' ) {
            // Read-only check on the UNIQUE slug index: the slug still exists and still points here.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $ok = $wpdb->get_var( $wpdb->prepare(
                "SELECT 1 FROM {$wpdb->prefix}shortlinks WHERE slug = %s AND url = %s LIMIT 1",
                $slug, esc_url_raw( $permalink )
            ) );
            if ( $ok ) return home_url( '/' . $slug );
        }

        $short = hydro_create_or_get_shortlink( $permalink );
        if ( ! $short || ! is_string( $short ) ) return '';

        $new_slug = trim( (string) wp_parse_url( $short, PHP_URL_PATH ), '/' );
        if ( $new_slug !== '' && $new_slug !== $slug ) {
            update_post_meta( $post->ID, self::META, $new_slug );
        }
        return $short;
    }
}
