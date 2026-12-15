<?php
if (!defined('ABSPATH')) {
    exit;
}

/** Roster writes confer access. Delegated capabilities alone are not approval. */
final class Azure_PTA_Roster_Access {
    public static function can_manage() {
        return current_user_can('manage_options')
            && in_array('administrator', (array) wp_get_current_user()->roles, true);
    }

    public static function require_manager() {
        if (!self::can_manage()) {
            throw new RuntimeException('Administrator access required.');
        }
    }

    public static function check_admin_ajax() {
        if (!self::can_manage()) {
            wp_send_json_error('Administrator access required.', 403);
        }
        if (!wp_verify_nonce($_POST['nonce'] ?? '', 'azure_plugin_nonce')) {
            wp_send_json_error('Invalid nonce', 403);
        }
    }
}
