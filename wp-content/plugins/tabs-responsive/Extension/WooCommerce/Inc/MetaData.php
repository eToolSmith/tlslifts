<?php

namespace TABS_RES_PLUGINS\Extension\WooCommerce\Inc;

/**
 *
 * @author biplo
 */
trait MetaData {

    public function save_icon_meta_box_content($post_id) {
        if (!isset($_POST['responsive_tabs_meta_box_icon_nonce'], $_POST['post_type'])) {
            return;
        }


        if (!wp_verify_nonce($_POST['responsive_tabs_meta_box_icon_nonce'], 'responsive_tabs_meta_box_icon')) {
            return;
        }
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (RESPONSIVE_TABS_WOOCOMMERCE_POST_TYPE != $_POST['post_type']) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        if (isset($_POST['responsive-woo-tab-icon']) && !empty($_POST['responsive-woo-tab-icon'])) {
            $icon = sanitize_text_field(wp_unslash($_POST['responsive-woo-tab-icon']));

            update_post_meta($post_id, 'responsive_woo_tabs_icon', $icon);
        }
    }

    public function save_callback_meta_box_content($post_id) {
        if (!isset($_POST['render_meta_box_callback_function_nonce'], $_POST['post_type'])) {
            return;
        }


        if (!wp_verify_nonce($_POST['render_meta_box_callback_function_nonce'], 'render_meta_box_callback_function')) {
            return;
        }
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (RESPONSIVE_TABS_WOOCOMMERCE_POST_TYPE != $_POST['post_type']) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        if (isset($_POST['responsive-woo-tab-callback'])) {
            // Security: only allowlisted callbacks (see Product\Data::allowed_tab_callbacks()).
            $callback = $this->sanitize_tab_callback(wp_unslash($_POST['responsive-woo-tab-callback']));

            update_post_meta($post_id, 'responsive_woo_tabs_callback', $callback);
        }
    }

}
