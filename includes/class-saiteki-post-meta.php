<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Optional SEO fields in the post editor: description, noindex, leave out of the sitemap.
 * Values are only stored when they are set, so posts without changes keep no extra meta rows.
 */
class Saiteki_Post_Meta {
    const NONCE = 'saiteki_post_meta';

    public static function init( array $options ) {
        add_action( 'add_meta_boxes', array( __CLASS__, 'add_box' ) );
        add_action( 'save_post', array( __CLASS__, 'save' ), 10, 2 );
    }

    private static function types(): array {
        return array_merge( Saiteki_Core::post_types(), array( 'page' ) );
    }

    public static function add_box( $post_type ) {
        if ( ! in_array( $post_type, self::types(), true ) ) return;
        add_meta_box( 'saiteki-seo', __( 'Saiteki SEO', 'saiteki' ), array( __CLASS__, 'render' ), $post_type, 'normal', 'low' );
    }

    public static function render( $post ) {
        $seo = Saiteki_Core::post_seo( (int) $post->ID );
        wp_nonce_field( self::NONCE, 'saiteki_post_meta_nonce' );
        ?>
        <p>
            <label for="saiteki-desc"><strong><?php esc_html_e( 'Meta description', 'saiteki' ); ?></strong></label><br>
            <textarea id="saiteki-desc" name="saiteki_desc" rows="3" maxlength="300" class="widefat"><?php echo esc_textarea( $seo['desc'] ); ?></textarea>
            <span class="description"><?php esc_html_e( 'Optional. Used for the meta description, Open Graph and Twitter. Empty: the excerpt or the start of the content is used. About 150 characters are shown in search results.', 'saiteki' ); ?></span>
        </p>
        <p>
            <label><input type="checkbox" name="saiteki_noindex" value="1" <?php checked( $seo['noindex'] ); ?>> <?php esc_html_e( 'Hide from search engines (noindex)', 'saiteki' ); ?></label><br>
            <label><input type="checkbox" name="saiteki_no_sitemap" value="1" <?php checked( $seo['no_sitemap'] ); ?>> <?php esc_html_e( 'Leave out of the sitemap', 'saiteki' ); ?></label>
        </p>
        <p class="description"><?php esc_html_e( 'Posts with one of these options are not reported to IndexNow or Google.', 'saiteki' ); ?></p>
        <?php
    }

    public static function save( $post_id, $post ) {
        if ( ! isset( $_POST['saiteki_post_meta_nonce'] ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['saiteki_post_meta_nonce'] ) ), self::NONCE ) ) return;
        if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) return;
        if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, self::types(), true ) ) return;
        if ( ! current_user_can( 'edit_post', $post_id ) ) return;

        $desc = isset( $_POST['saiteki_desc'] ) ? sanitize_textarea_field( wp_unslash( $_POST['saiteki_desc'] ) ) : '';
        $desc = mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $desc ) ), 0, 300 );
        self::store( $post_id, Saiteki_Core::META_DESC, $desc );
        self::store( $post_id, Saiteki_Core::META_NOINDEX, empty( $_POST['saiteki_noindex'] ) ? '' : '1' );
        self::store( $post_id, Saiteki_Core::META_NO_SITEMAP, empty( $_POST['saiteki_no_sitemap'] ) ? '' : '1' );
    }

    /**
     * Writes a value, or removes the row when the value is empty.
     */
    private static function store( int $post_id, string $key, string $value ) {
        if ( $value === '' ) {
            delete_post_meta( $post_id, $key );
        } elseif ( (string) get_post_meta( $post_id, $key, true ) !== $value ) {
            update_post_meta( $post_id, $key, $value );
        }
    }
}
