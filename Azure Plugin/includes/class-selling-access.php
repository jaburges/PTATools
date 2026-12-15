<?php
/** Selling menu visibility and page admission. Actions check their own narrower grants. */
if (!defined('ABSPATH')) {
    exit;
}

final class Azure_Selling_Access {
    private const TASKS = array(
        'auction'        => array('pta_auction_manage', 'pta_auction_display'),
        'classes'        => array('pta_classes_reconcile', 'pta_classes_assigned'),
        'donations'      => array('manage_pta_finance', 'pta_donations_reconcile', 'pta_donations_campaign', 'pta_donations_board'),
        'reports'        => array('pta_reports_orders', 'pta_reports_totals', 'pta_order_review'),
    );

    /** Return a granted primitive for add_submenu_page(), or false to omit the tab. */
    public static function tab_capability($tab) {
        if ($tab === 'product-fields') {
            return current_user_can('manage_options') ? 'manage_options' : false;
        }
        if (!isset(self::TASKS[$tab])) {
            return false;
        }
        $page = $tab === 'auction' ? 'selling' : 'selling-' . $tab;
        if (class_exists('Azure_PTA_Access') && !Azure_PTA_Access::enabled($page) && !current_user_can('manage_options')) {
            return false;
        }
        foreach (array_merge(array('manage_woocommerce', 'manage_options'), self::TASKS[$tab]) as $cap) {
            if (current_user_can($cap)) {
                return $cap;
            }
        }
        return false;
    }

    public static function can_manage_shop() {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    public static function can_manage_auction() {
        return self::can_manage_shop() || current_user_can('pta_auction_manage');
    }

    public static function can_run_display() {
        return current_user_can('manage_options') || current_user_can('pta_auction_display');
    }
}
