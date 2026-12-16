<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Frontend output: meta description, Open Graph, Twitter cards, canonicals and JSON-LD.
 * Everything is generated from existing post data. Only the optional fields from the editor
 * (description, noindex, sitemap exclusion) are stored per post, and only when they are set.
 */
class Saiteki_Frontend {
    private static $options = array();

    /** Width and height of featured images found by image(), keyed by URL. */
    private static $image_sizes = array();

    public static function init( $options ) {
        self::$options = $options;
        add_action( 'wp_head', array( __CLASS__, 'render_seo_tags' ), 1 );
        add_filter( 'wp_robots', array( __CLASS__, 'robots' ) );

        // Core's rel_canonical stays active: it covers posts and pages (including comment pages).
        // Saiteki only adds canonicals where core prints none (home, posts page, categories, tags).

        if ( self::$options['enable_dynamic_titles'] === '1' ) {
            add_filter( 'document_title_parts', array( __CLASS__, 'dynamic_title' ) );
        }
    }

    /**
     * Appends the configured suffix (default "Video {year}") to the title of single posts.
     * {year} is the current year, {post_year} the year the post was published.
     */
    public static function dynamic_title( $title_parts ) {
        if ( is_singular( Saiteki_Core::post_types( self::$options ) ) ) {
            $suffix = strtr( (string) self::$options['title_suffix'], array(
                '{year}'      => wp_date( 'Y' ),
                '{post_year}' => (string) get_the_date( 'Y', get_queried_object() ),
            ) );
            $suffix = trim( $suffix );
            if ( $suffix !== '' ) {
                $title_parts['tagline'] = $suffix;
            }
        }
        return $title_parts;
    }

    /**
     * noindex, follow for thin or duplicate pages, and for posts marked "noindex" in the editor.
     * Uses the core robots API, so there is only one robots meta tag.
     *
     * Search results are noindex by default: spammers link to "?s=..." URLs with their own
     * text to get it indexed on other sites.
     */
    public static function robots( array $robots ): array {
        $o       = self::$options;
        $noindex = ( $o['noindex_tags'] === '1' && is_tag() )
            || ( $o['noindex_search'] === '1' && ( is_search() || is_404() ) )
            || ( $o['noindex_date'] === '1' && is_date() )
            || ( $o['noindex_author'] === '1' && is_author() )
            || ( is_singular() && Saiteki_Core::post_seo( (int) get_queried_object_id() )['noindex'] );

        if ( $noindex ) {
            unset( $robots['index'] );
            $robots['noindex'] = true;
            $robots['follow']  = true;
        }
        return $robots;
    }

    /**
     * Canonical URL of the current archive page, including pagination (/page/2/).
     */
    private static function archive_url( string $base ): string {
        $paged = max( 1, (int) get_query_var( 'paged' ) );
        if ( $paged === 1 ) return $base;
        global $wp_rewrite;
        if ( $wp_rewrite->using_permalinks() ) {
            return trailingslashit( $base ) . user_trailingslashit( $wp_rewrite->pagination_base . '/' . $paged, 'paged' );
        }
        return add_query_arg( 'paged', $paged, $base );
    }

    /**
     * Meta description of a post: field from the editor, excerpt, then the start of the content.
     * Returns '' for password-protected posts, so no protected text leaks into the head.
     */
    private static function description( WP_Post $post ): string {
        if ( post_password_required( $post ) ) return '';

        $custom = Saiteki_Core::plain( Saiteki_Core::post_seo( (int) $post->ID )['desc'] );
        if ( $custom !== '' ) return $custom;

        if ( has_excerpt( $post ) ) {
            $excerpt = Saiteki_Core::plain( get_the_excerpt( $post ) );
            if ( $excerpt !== '' ) return $excerpt;
        }

        // Content without shortcodes, blocks markup and bare URLs (video embeds).
        $text = Saiteki_Core::plain( strip_shortcodes( excerpt_remove_blocks( $post->post_content ) ) );
        $text = trim( (string) preg_replace( '~https?://\S+~', '', $text ) );
        return mb_strlen( $text ) >= 40 ? wp_html_excerpt( $text, 160, '…' ) : '';
    }

    /**
     * URL of the featured image; remembers its size for og:image:width/height.
     */
    private static function image( int $post_id ): string {
        $thumb = (int) get_post_thumbnail_id( $post_id );
        if ( $thumb <= 0 ) return '';
        $src = wp_get_attachment_image_src( $thumb, 'full' );
        if ( ! is_array( $src ) || empty( $src[0] ) ) return '';
        if ( ! empty( $src[1] ) && ! empty( $src[2] ) ) {
            self::$image_sizes[ (string) $src[0] ] = array( (int) $src[1], (int) $src[2] );
        }
        return (string) $src[0];
    }

    /**
     * WebSite and Organization on the home page, so search engines show the right site name.
     */
    private static function site_schema( string $site ) {
        $home  = home_url( '/' );
        $graph = array(
            array(
                '@type'     => 'WebSite',
                '@id'       => $home . '#website',
                'url'       => $home,
                'name'      => $site,
                'publisher' => array( '@id' => $home . '#organization' ),
            ),
            array(
                '@type' => 'Organization',
                '@id'   => $home . '#organization',
                'name'  => $site,
                'url'   => $home,
            ),
        );
        $tagline = Saiteki_Core::plain( get_bloginfo( 'description' ) );
        if ( $tagline !== '' ) $graph[0]['description'] = $tagline;

        $logo = get_site_icon_url( 512 );
        if ( $logo ) {
            $graph[1]['logo'] = array( '@type' => 'ImageObject', 'url' => $logo, 'width' => 512, 'height' => 512 );
        }

        self::json_ld( array( '@context' => 'https://schema.org', '@graph' => $graph ) );
    }

    private static function get_latest_grid_image(): string {
        global $wp_query;
        if ( ! empty( $wp_query->posts ) && $wp_query->posts[0] instanceof WP_Post ) {
            $first_post = $wp_query->posts[0];
            $img        = self::image( (int) $first_post->ID );
            if ( $img !== '' ) return $img;

            $video = Saiteki_Core::video( $first_post->ID );
            if ( $video['video_id'] !== '' ) {
                return Saiteki_Core::youtube_thumb( (string) $video['video_id'] );
            }
        }
        return '';
    }

    private static function json_ld( array $data ) {
        echo '<script type="application/ld+json">' . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ) . '</script>' . PHP_EOL;
    }

    public static function render_seo_tags() {
        echo PHP_EOL;
        $site = Saiteki_Core::plain( get_bloginfo( 'name' ) );

        if ( is_singular( Saiteki_Core::post_types( self::$options ) ) ) {
            self::render_post( get_queried_object(), $site );
        }
        elseif ( is_singular() && ! is_front_page() ) {
            // Pages and other post types: description + social tags (core prints the canonical).
            $post    = get_queried_object();
            $title   = Saiteki_Core::plain( get_the_title( $post ) );
            $excerpt = self::description( $post );
            if ( $excerpt === '' ) $excerpt = $title . ' - ' . $site;

            self::print_meta_tags( $title, $excerpt, get_permalink( $post ), self::image( (int) $post->ID ), 'website', '', $title );
        }
        elseif ( is_front_page() || is_home() || is_category() ) {
            $is_cat = is_category();

            if ( $is_cat ) {
                $cat_name = Saiteki_Core::plain( single_cat_title( '', false ) );
                $title    = $cat_name . ' - ' . $site;
                $excerpt  = Saiteki_Core::plain( category_description() );
                /* translators: 1: category name, 2: site name */
                if ( $excerpt === '' ) $excerpt = sprintf( __( 'All videos from the category %1$s on %2$s.', 'saiteki' ), $cat_name, $site );
                $base = get_category_link( get_queried_object_id() );
            } else {
                $title   = $site;
                $excerpt = Saiteki_Core::plain( get_bloginfo( 'description' ) );
                // A static front page can carry its own description from the editor.
                if ( is_front_page() && is_singular() ) {
                    $custom = Saiteki_Core::plain( Saiteki_Core::post_seo( (int) get_queried_object_id() )['desc'] );
                    if ( $custom !== '' ) $excerpt = $custom;
                }
                // A separate posts page ("Posts page" in Settings > Reading) has its own URL.
                $posts_page = ( is_home() && ! is_front_page() ) ? (int) get_option( 'page_for_posts' ) : 0;
                if ( $posts_page > 0 ) {
                    $title = Saiteki_Core::plain( get_the_title( $posts_page ) ) . ' - ' . $site;
                    $base  = get_permalink( $posts_page );
                } else {
                    $base = home_url( '/' );
                }
            }

            $url = self::archive_url( is_string( $base ) && $base !== '' ? $base : home_url( '/' ) );
            if ( ! is_singular() ) { // a static front page already gets its canonical from core
                echo '<link rel="canonical" href="' . esc_url( $url ) . '">' . PHP_EOL;
            }

            self::print_meta_tags( $title, $excerpt, $url, self::get_latest_grid_image(), 'website', '', $title );

            if ( self::$options['enable_schema'] === '1' && is_front_page() && ! is_paged() ) {
                self::site_schema( $site );
            }

            if ( self::$options['enable_schema'] === '1' ) {
                global $wp_query;
                if ( ! is_singular() && ! empty( $wp_query->posts ) ) {
                    $item_list = array(
                        '@context'        => 'https://schema.org',
                        '@type'           => 'ItemList',
                        'itemListElement' => array(),
                    );
                    $position = 1;
                    foreach ( $wp_query->posts as $grid_post ) {
                        if ( ! $grid_post instanceof WP_Post ) continue;
                        $item_list['itemListElement'][] = array(
                            '@type'    => 'ListItem',
                            'position' => $position,
                            'url'      => get_permalink( $grid_post->ID ),
                            'name'     => Saiteki_Core::plain( get_the_title( $grid_post->ID ) ),
                        );
                        $position++;
                    }
                    if ( ! empty( $item_list['itemListElement'] ) ) {
                        self::json_ld( $item_list );
                    }
                }
            }
        }
        elseif ( is_tag() ) {
            // Tags are noindex by default (see robots()): canonical + social tags only.
            $tag      = get_queried_object();
            $link     = get_tag_link( $tag->term_id );
            $url      = self::archive_url( is_string( $link ) ? $link : home_url( '/' ) );
            $tag_name = Saiteki_Core::plain( single_tag_title( '', false ) );

            echo '<link rel="canonical" href="' . esc_url( $url ) . '">' . PHP_EOL;
            /* translators: %s: tag name */
            self::print_meta_tags( $tag_name . ' - ' . $site, sprintf( __( 'Video archive for the tag %s', 'saiteki' ), $tag_name ), $url, '', 'website', '', '' );
        }

        echo PHP_EOL;
    }

    private static function render_post( WP_Post $post, string $site ) {
        $title     = Saiteki_Core::plain( get_the_title( $post ) );
        $canonical = get_permalink( $post );
        $protected = post_password_required( $post );
        $excerpt   = self::description( $post );
        if ( $excerpt === '' ) {
            /* translators: 1: video title, 2: site name */
            $excerpt = sprintf( __( 'Watch %1$s on %2$s.', 'saiteki' ), $title, $site );
        }

        $image_url = self::image( (int) $post->ID );
        $video     = $protected ? array( 'video_id' => '', 'views' => 0, 'duration' => '', 'live_start' => '', 'live_end' => '' ) : Saiteki_Core::video( $post->ID );
        $video_id  = (string) $video['video_id'];
        $views     = (int) $video['views'];
        $duration  = (string) $video['duration'];

        if ( ! $image_url && $video_id !== '' ) {
            $image_url = Saiteki_Core::youtube_thumb( $video_id );
        }

        self::print_meta_tags( $title, $excerpt, $canonical, $image_url, $video_id !== '' ? 'video.other' : 'article', $video_id, $title );

        if ( self::$options['enable_schema'] !== '1' ) return;

        if ( $video_id !== '' ) {
            $schema = array(
                '@context'     => 'https://schema.org',
                '@type'        => 'VideoObject',
                'name'         => $title,
                'description'  => $excerpt,
                'thumbnailUrl' => array( $image_url ),
                'uploadDate'   => get_the_date( 'c', $post ),
                'embedUrl'     => 'https://www.youtube.com/embed/' . rawurlencode( $video_id ),
                'url'          => $canonical,
            );
            // Only ISO 8601 durations (PT3M21S) are valid in schema.org.
            if ( preg_match( '/^P(?!$)(\d+D)?(T(?=\d)(\d+H)?(\d+M)?(\d+S)?)?$/', $duration ) ) {
                $schema['duration'] = $duration;
            }
            if ( $views > 0 ) {
                $schema['interactionStatistic'] = array(
                    '@type'                => 'InteractionCounter',
                    'interactionType'      => array( '@type' => 'WatchAction' ),
                    'userInteractionCount' => $views,
                );
            }
            // Livestreams: BroadcastEvent embedded in the VideoObject. Only printed when real
            // livestream times are known (see Saiteki_Core::video()), never for ordinary uploads.
            $live_start = strtotime( (string) $video['live_start'] );
            if ( $live_start ) {
                $broadcast = array(
                    '@type'           => 'BroadcastEvent',
                    'isLiveBroadcast' => true,
                    'startDate'       => gmdate( 'c', $live_start ),
                );
                $live_end = strtotime( (string) $video['live_end'] );
                if ( $live_end && $live_end > $live_start ) {
                    $broadcast['endDate'] = gmdate( 'c', $live_end );
                }
                $schema['publication'] = $broadcast;
            }
            self::json_ld( $schema );
        }

        $categories  = get_the_category( $post->ID );
        $breadcrumbs = array(
            '@context'        => 'https://schema.org',
            '@type'           => 'BreadcrumbList',
            'itemListElement' => array(
                array( '@type' => 'ListItem', 'position' => 1, 'name' => __( 'Home', 'saiteki' ), 'item' => home_url( '/' ) ),
            ),
        );

        $pos = 2;
        if ( ! empty( $categories ) ) {
            $breadcrumbs['itemListElement'][] = array(
                '@type' => 'ListItem', 'position' => $pos, 'name' => Saiteki_Core::plain( $categories[0]->name ), 'item' => get_category_link( $categories[0]->term_id ),
            );
            $pos++;
        }
        $breadcrumbs['itemListElement'][] = array(
            '@type' => 'ListItem', 'position' => $pos, 'name' => $title, 'item' => $canonical,
        );

        self::json_ld( $breadcrumbs );
    }

    private static function print_meta_tags( $title, $description, $url, $image_url, $type, $video_id, $image_alt = '' ) {
        $description = wp_html_excerpt( (string) $description, 300, '…' );

        if ( $description !== '' ) {
            echo '<meta name="description" content="' . esc_attr( $description ) . '">' . PHP_EOL;
        }
        echo '<meta property="og:title" content="' . esc_attr( $title ) . '">' . PHP_EOL;
        if ( $description !== '' ) {
            echo '<meta property="og:description" content="' . esc_attr( $description ) . '">' . PHP_EOL;
        }
        echo '<meta property="og:type" content="' . esc_attr( $type ) . '">' . PHP_EOL;
        echo '<meta property="og:url" content="' . esc_url( $url ) . '">' . PHP_EOL;
        echo '<meta property="og:site_name" content="' . esc_attr( Saiteki_Core::plain( get_bloginfo( 'name' ) ) ) . '">' . PHP_EOL;
        $locale = get_locale();
        if ( preg_match( '/^[a-z]{2,3}_[A-Z]{2}$/', $locale ) ) { // Open Graph expects language_TERRITORY
            echo '<meta property="og:locale" content="' . esc_attr( $locale ) . '">' . PHP_EOL;
        }

        if ( $image_url ) {
            echo '<meta property="og:image" content="' . esc_url( $image_url ) . '">' . PHP_EOL;
            $size = self::$image_sizes[ $image_url ] ?? null;
            if ( $size ) {
                echo '<meta property="og:image:width" content="' . esc_attr( (string) $size[0] ) . '">' . PHP_EOL;
                echo '<meta property="og:image:height" content="' . esc_attr( (string) $size[1] ) . '">' . PHP_EOL;
            }
            if ( $image_alt !== '' ) {
                echo '<meta property="og:image:alt" content="' . esc_attr( $image_alt ) . '">' . PHP_EOL;
            }
        }

        // og:type "video.other" needs the player itself, otherwise networks show no video.
        if ( $video_id ) {
            $player = esc_url( 'https://www.youtube.com/embed/' . rawurlencode( $video_id ) );
            echo '<meta property="og:video" content="' . $player . '">' . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped with esc_url() above
            echo '<meta property="og:video:secure_url" content="' . $player . '">' . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped with esc_url() above
            echo '<meta property="og:video:type" content="text/html">' . PHP_EOL;
            echo '<meta property="og:video:width" content="1280">' . PHP_EOL;
            echo '<meta property="og:video:height" content="720">' . PHP_EOL;
        }

        if ( self::$options['enable_twitter_cards'] === '1' && $video_id ) {
            echo '<meta name="twitter:card" content="player">' . PHP_EOL;
            echo '<meta name="twitter:player" content="' . esc_url( 'https://www.youtube.com/embed/' . rawurlencode( $video_id ) ) . '">' . PHP_EOL;
            echo '<meta name="twitter:player:width" content="1280">' . PHP_EOL;
            echo '<meta name="twitter:player:height" content="720">' . PHP_EOL;
        } else {
            echo '<meta name="twitter:card" content="summary_large_image">' . PHP_EOL;
        }
        echo '<meta name="twitter:title" content="' . esc_attr( $title ) . '">' . PHP_EOL;
        if ( $description !== '' ) {
            echo '<meta name="twitter:description" content="' . esc_attr( $description ) . '">' . PHP_EOL;
        }
        if ( $image_url ) echo '<meta name="twitter:image" content="' . esc_url( $image_url ) . '">' . PHP_EOL;
    }
}
