<?php
/**
 * Calendar → Series admin handlers (admin-post.php).
 *
 *   azure_calendar_series_save     create or edit a series
 *   azure_calendar_series_delete   delete a series (Outlook + posts)
 *   azure_calendar_series_resolve  push the plugin version / accept Outlook's
 *   azure_calendar_series_check    read-only Graph permission check
 *
 * Administrators only (manage_options); every form carries its own nonce.
 * A save that needs confirmation (Outlook single-date changes would be
 * discarded, or volunteer sign-ups would be removed) returns to the form
 * with the submitted values and the matching checkbox.
 *
 * @package AzurePlugin
 * @since   3.147.218
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_Calendar_Series_Admin {

    const FORM_TRANSIENT   = 'azure_calendar_series_form_';
    const NOTICE_TRANSIENT = 'azure_calendar_series_notice_';

    public function __construct() {
        add_action('admin_post_azure_calendar_series_save', array($this, 'handle_save'));
        add_action('admin_post_azure_calendar_series_delete', array($this, 'handle_delete'));
        add_action('admin_post_azure_calendar_series_resolve', array($this, 'handle_resolve'));
        add_action('admin_post_azure_calendar_series_check', array($this, 'handle_check'));
    }

    public static function page_url(array $args = array()) {
        return add_query_arg(array_merge(array('page' => 'azure-plugin-calendar', 'tab' => 'series'), $args), admin_url('admin.php'));
    }

    private function require_admin() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Only administrators can manage calendar series.', 'azure-plugin'), 403);
        }
    }

    private function manager() {
        return new Azure_Calendar_Series_Manager();
    }

    /**
     * Form fields from $_POST, unslashed. Sanitizing happens in
     * Azure_Calendar_Series_Manager::sanitize_input().
     */
    private static function posted_input() {
        $post = wp_unslash($_POST);
        $keys = array('title', 'description', 'mapping_id', 'category_name', 'location', 'timezone', 'pattern_type', 'pattern_interval', 'day_of_month', 'week_index', 'start_date', 'end_date', 'start_time', 'end_time', 'excluded_dates');
        $input = array();
        foreach ($keys as $key) {
            $input[$key] = isset($post[$key]) ? (is_array($post[$key]) ? '' : (string) $post[$key]) : '';
        }
        $input['days_of_week'] = isset($post['days_of_week']) && is_array($post['days_of_week'])
            ? array_map('sanitize_key', $post['days_of_week'])
            : array();
        return $input;
    }

    private static function posted_confirm() {
        $confirm = array();
        foreach (array('discard_exceptions', 'remove_signups', 'restore_outlook_deleted') as $flag) {
            if (!empty($_POST['confirm_' . $flag])) {
                $confirm[$flag] = true;
            }
        }
        return $confirm;
    }

    public static function set_notice($type, $message, array $details = array()) {
        set_transient(self::NOTICE_TRANSIENT . get_current_user_id(), array(
            'type'    => $type,
            'message' => $message,
            'details' => $details,
        ), 5 * MINUTE_IN_SECONDS);
    }

    public static function take_notice() {
        $key = self::NOTICE_TRANSIENT . get_current_user_id();
        $notice = get_transient($key);
        delete_transient($key);
        return is_array($notice) ? $notice : null;
    }

    public static function take_form_state() {
        $key = self::FORM_TRANSIENT . get_current_user_id();
        $state = get_transient($key);
        delete_transient($key);
        return is_array($state) ? $state : null;
    }

    private function back_to_form($id, array $input, WP_Error $error) {
        set_transient(self::FORM_TRANSIENT . get_current_user_id(), array(
            'id'    => (int) $id,
            'input' => $input,
            'code'  => $error->get_error_code(),
            'error' => $error->get_error_message(),
            'data'  => $error->get_error_data(),
        ), 10 * MINUTE_IN_SECONDS);
        wp_safe_redirect(self::page_url($id ? array('edit' => (int) $id) : array('new' => 1)));
        exit;
    }

    private function done($type, $message, array $details = array(), array $args = array()) {
        self::set_notice($type, $message, $details);
        wp_safe_redirect(self::page_url($args));
        exit;
    }

    public function handle_save() {
        $this->require_admin();
        $id = isset($_POST['series_id']) ? absint($_POST['series_id']) : 0;
        check_admin_referer('azure_calendar_series_save_' . $id);

        $input = self::posted_input();
        $manager = $this->manager();
        $result = $id
            ? $manager->update($id, $input, self::posted_confirm())
            : $manager->create($input);

        if (is_wp_error($result)) {
            $this->back_to_form($id, $input, $result);
        }
        $message = $id
            ? __('Series saved and updated in Outlook.', 'azure-plugin')
            : __('Series created in Outlook and added to the website calendar.', 'azure-plugin');
        $this->done(empty($result['notices']) ? 'success' : 'warning', $message, $result['notices']);
    }

    public function handle_delete() {
        $this->require_admin();
        $id = isset($_POST['series_id']) ? absint($_POST['series_id']) : 0;
        check_admin_referer('azure_calendar_series_delete_' . $id);

        $result = $this->manager()->delete($id, self::posted_confirm());
        if (is_wp_error($result)) {
            if ($result->get_error_code() === 'confirm_remove_signups') {
                $data = (array) $result->get_error_data();
                self::set_notice('warning', $result->get_error_message(), array_filter((array) ($data['dates'] ?? array())));
                wp_safe_redirect(self::page_url(array('delete' => $id)));
                exit;
            }
            $this->done('error', $result->get_error_message());
        }
        $this->done('success', sprintf(
            /* translators: %d: number of website events removed */
            __('Series deleted in Outlook. %d website event(s) moved to the trash.', 'azure-plugin'),
            (int) $result['removed_posts']
        ));
    }

    public function handle_resolve() {
        $this->require_admin();
        $id = isset($_POST['series_id']) ? absint($_POST['series_id']) : 0;
        check_admin_referer('azure_calendar_series_resolve_' . $id);
        $mode = isset($_POST['mode']) ? sanitize_key(wp_unslash($_POST['mode'])) : '';

        $manager = $this->manager();
        if ($mode === 'accept') {
            $result = $manager->accept_outlook($id);
            $ok = __('The plugin now uses the Outlook version of this series.', 'azure-plugin');
        } elseif ($mode === 'push') {
            $result = $manager->push($id, self::posted_confirm());
            $ok = __('The plugin version was pushed to Outlook.', 'azure-plugin');
        } else {
            $this->done('error', __('Unknown action.', 'azure-plugin'));
        }

        if (is_wp_error($result)) {
            if (strpos($result->get_error_code(), 'confirm_') === 0) {
                $series = Azure_Calendar_Series_Manager::get($id);
                $this->back_to_form($id, $series ? Azure_Calendar_Series_Manager::as_input($series) : array(), $result);
            }
            $this->done('error', $result->get_error_message(), array(), array('edit' => $id));
        }
        $this->done(empty($result['notices']) ? 'success' : 'warning', $ok, $result['notices'], array('edit' => $id));
    }

    public function handle_check() {
        $this->require_admin();
        check_admin_referer('azure_calendar_series_check');
        $mapping_id = isset($_POST['mapping_id']) ? absint($_POST['mapping_id']) : 0;
        $check = $this->manager()->check_access($mapping_id);
        $details = array();
        if (!empty($check['roles'])) {
            $details[] = sprintf(__('Application roles in the token: %s', 'azure-plugin'), implode(', ', $check['roles']));
        }
        $this->done($check['ok'] ? 'success' : 'error', $check['message'], $details);
    }

    /**
     * "Every 2 weeks on Monday, Friday" style summary.
     */
    public static function describe_pattern(array $s) {
        $every = (int) $s['pattern_interval'];
        $days = array_map('ucfirst', (array) $s['days_of_week']);
        switch ($s['pattern_type']) {
            case 'absoluteMonthly':
                $unit = $every === 1 ? __('Monthly', 'azure-plugin') : sprintf(__('Every %d months', 'azure-plugin'), $every);
                return sprintf(__('%1$s on day %2$d', 'azure-plugin'), $unit, (int) $s['day_of_month']);
            case 'relativeMonthly':
                $unit = $every === 1 ? __('Monthly', 'azure-plugin') : sprintf(__('Every %d months', 'azure-plugin'), $every);
                return sprintf(__('%1$s on the %2$s %3$s', 'azure-plugin'), $unit, $s['week_index'], implode(', ', $days));
            case 'weekly':
                $unit = $every === 1 ? __('Weekly', 'azure-plugin') : sprintf(__('Every %d weeks', 'azure-plugin'), $every);
                return sprintf(__('%1$s on %2$s', 'azure-plugin'), $unit, implode(', ', $days));
            default:
                return (string) $s['pattern_type'];
        }
    }
}
