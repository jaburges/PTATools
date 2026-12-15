<?php
/**
 * Calendar → Series admin handlers (admin-post.php).
 *
 *   azure_calendar_series_save     create or edit a series
 *   azure_calendar_series_delete   delete a series (Outlook + posts)
 *   azure_calendar_series_resolve  push the plugin version / accept Outlook's
 *   azure_calendar_series_check    read-only Graph permission check
 *   azure_calendar_series_connect  start the delegated Microsoft sign-in (PKCE)
 *   azure_calendar_series_oauth    sign-in redirect back (state-checked, single use)
 *   azure_calendar_series_disconnect  delete the stored delegated tokens
 *   azure_calendar_series_mode     delegated (default) or app-only
 *   azure_calendar_mapping_mcp     per-calendar "Allow MCP control"
 *   azure_calendar_district_url    school district calendar (ICS) URL for skip-date suggestions
 *
 * Series save/delete/resolve/check: Event Managers (pta_manage_calendar_series)
 * and administrators. Connect, Disconnect, sign-in mode and MCP control:
 * administrators only (manage_options). Every form carries its own nonce,
 * and the OAuth redirect is bound to the admin who started it by its state.
 * A save that needs confirmation (Outlook single-date changes would be
 * discarded, or volunteer sign-ups would be removed) returns to the form
 * with the submitted values and the matching checkbox.
 *
 * @package AzurePlugin
 * @since   3.147.220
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
        add_action('admin_post_azure_calendar_series_connect', array($this, 'handle_connect'));
        add_action('admin_post_azure_calendar_series_oauth', array($this, 'handle_oauth'));
        add_action('admin_post_nopriv_azure_calendar_series_oauth', array($this, 'handle_oauth_signed_out'));
        add_action('admin_post_azure_calendar_series_disconnect', array($this, 'handle_disconnect'));
        add_action('admin_post_azure_calendar_series_mode', array($this, 'handle_mode'));
        add_action('admin_post_azure_calendar_mapping_mcp', array($this, 'handle_mapping_mcp'));
        add_action('admin_post_azure_calendar_district_url', array($this, 'handle_district_url'));
        add_action('admin_notices', array($this, 'reconnect_notice'));
        add_action('admin_menu', array($this, 'register_event_manager_menu'), 20);
    }

    const STANDALONE_SLUG = 'azure-plugin-calendar-series';

    /**
     * Event Managers cannot open PTA Tools (it needs access_pta_tools), so
     * they get the Series screen as its own menu item.
     */
    public function register_event_manager_menu() {
        if (current_user_can(self::pta_cap()) || !Azure_Calendar_Series_Roles::can_manage()) {
            return;
        }
        add_menu_page(
            __('Calendar Series', 'azure-plugin'),
            __('Calendar Series', 'azure-plugin'),
            Azure_Calendar_Series_Roles::CAP,
            self::STANDALONE_SLUG,
            array($this, 'render_standalone'),
            'dashicons-calendar-alt',
            31
        );
    }

    public function render_standalone() {
        echo '<div class="wrap"><h1><span class="dashicons dashicons-calendar-alt"></span> ' . esc_html__('Calendar Series', 'azure-plugin') . '</h1>';
        include AZURE_PLUGIN_PATH . 'admin/calendar-series-page.php';
        echo '</div>';
    }

    private static function pta_cap() {
        return class_exists('Azure_Admin_Menu_Customizer') ? Azure_Admin_Menu_Customizer::CAP : 'access_pta_tools';
    }

    /**
     * The Series screen this user can open: the Calendar tab, or the
     * standalone Event Manager page.
     */
    public static function page_url(array $args = array()) {
        if (!current_user_can(self::pta_cap()) && Azure_Calendar_Series_Roles::can_manage()) {
            return add_query_arg(array_merge(array('page' => self::STANDALONE_SLUG), $args), admin_url('admin.php'));
        }
        return add_query_arg(array_merge(array('page' => 'azure-plugin-calendar', 'tab' => 'series'), $args), admin_url('admin.php'));
    }

    /** Connect, Disconnect, sign-in mode and MCP control. */
    private function require_admin() {
        if (!Azure_Calendar_Series_Roles::can_administer()) {
            wp_die(esc_html__('Only administrators can change the Microsoft connection and MCP control.', 'azure-plugin'), 403);
        }
    }

    /** Creating, editing and deleting series. */
    private function require_manager() {
        if (!Azure_Calendar_Series_Roles::can_manage()) {
            wp_die(esc_html__('You need the Event Manager role (or administrator access) to manage calendar series.', 'azure-plugin'), 403);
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
        $this->require_manager();
        $id = isset($_POST['series_id']) ? absint($_POST['series_id']) : 0;
        check_admin_referer('azure_calendar_series_save_' . $id);

        $input = self::posted_input();
        $manager = $this->manager();
        if (!empty($_POST['preview'])) {
            set_transient(self::FORM_TRANSIENT . get_current_user_id(), array(
                'id'      => $id,
                'input'   => $input,
                'code'    => '',
                'error'   => '',
                'data'    => array(),
                'preview' => $manager->preview($input, $id),
            ), 10 * MINUTE_IN_SECONDS);
            wp_safe_redirect(self::page_url($id ? array('edit' => $id) : array('new' => 1)));
            exit;
        }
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
        $this->require_manager();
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
        $this->require_manager();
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
        $this->require_manager();
        check_admin_referer('azure_calendar_series_check');
        $mapping_id = isset($_POST['mapping_id']) ? absint($_POST['mapping_id']) : 0;
        $check = $this->manager()->check_access($mapping_id);
        $this->done($check['ok'] ? 'success' : 'error', $check['message'], (array) ($check['details'] ?? array()));
    }

    public function handle_connect() {
        $this->require_admin();
        check_admin_referer('azure_calendar_series_connect');
        $url = (new Azure_Calendar_Series_Auth())->begin_authorization(get_current_user_id());
        if (is_wp_error($url)) {
            $this->done('error', $url->get_error_message());
        }
        wp_redirect($url);
        exit;
    }

    public function handle_oauth() {
        $this->require_admin();
        $get = wp_unslash($_GET);
        $result = (new Azure_Calendar_Series_Auth())->complete_authorization(
            (string) ($get['state'] ?? ''),
            (string) ($get['code'] ?? ''),
            sanitize_key((string) ($get['error'] ?? '')),
            (string) ($get['error_description'] ?? ''),
            get_current_user_id()
        );
        if (is_wp_error($result)) {
            $this->done('error', $result->get_error_message());
        }
        $this->done('success', sprintf(
            /* translators: %s: Microsoft account */
            __('Connected to Microsoft as %s. Calendar series are written as this account.', 'azure-plugin'),
            $result['account'] !== '' ? $result['account'] : __('the signed-in account', 'azure-plugin')
        ));
    }

    public function handle_oauth_signed_out() {
        wp_die(esc_html__('Your WordPress session ended during the Microsoft sign-in. Sign in to WordPress and click Connect again.', 'azure-plugin'), 403);
    }

    public function handle_disconnect() {
        $this->require_admin();
        check_admin_referer('azure_calendar_series_disconnect');
        (new Azure_Calendar_Series_Auth())->disconnect();
        $this->done('success', __('Disconnected. The stored Microsoft tokens were deleted. To also remove the app\'s access on the Microsoft side, remove it under My Apps or Enterprise applications.', 'azure-plugin'));
    }

    public function handle_mapping_mcp() {
        $this->require_admin();
        $mapping_id = isset($_POST['mapping_id']) ? absint($_POST['mapping_id']) : 0;
        check_admin_referer('azure_calendar_mapping_mcp_' . $mapping_id);
        $allowed = !empty($_POST['allowed']);
        Azure_Calendar_Mapping_Manager::set_mcp_allowed($mapping_id, $allowed);
        if (class_exists('Azure_Database')) {
            Azure_Database::log_activity('calendar', $allowed ? 'mapping_mcp_control_on' : 'mapping_mcp_control_off', 'mapping', (string) $mapping_id);
        }
        wp_safe_redirect(add_query_arg('mcp_saved', $allowed ? 'on' : 'off', admin_url('admin.php?page=azure-plugin-calendar&tab=sync')));
        exit;
    }

    public function handle_district_url() {
        $this->require_admin();
        check_admin_referer('azure_calendar_district_url');
        $raw = isset($_POST['district_url']) ? (string) wp_unslash($_POST['district_url']) : '';
        $saved = Azure_Calendar_District_Feed::set_url($raw);
        $back = admin_url('admin.php?page=azure-plugin-calendar&tab=sync');
        if (is_wp_error($saved)) {
            self::set_notice('error', $saved->get_error_message());
        } elseif (Azure_Calendar_District_Feed::url() === '') {
            self::set_notice('success', __('District calendar removed. Series previews use calendar events and federal holidays only.', 'azure-plugin'));
        } else {
            $feed = Azure_Calendar_District_Feed::events();
            if ($feed['status'] === 'ok') {
                self::set_notice('success', sprintf(
                    /* translators: %d: number of all-day events read */
                    __('District calendar saved. Read %d all-day event(s) to suggest as skip dates in series previews.', 'azure-plugin'),
                    count($feed['events'])
                ));
            } else {
                self::set_notice('warning', __('District calendar saved, but it could not be read yet: ', 'azure-plugin') . $feed['message']);
            }
        }
        wp_safe_redirect($back);
        exit;
    }

    public function handle_mode() {
        $this->require_admin();
        check_admin_referer('azure_calendar_series_mode');
        $mode = isset($_POST['mode']) ? sanitize_key(wp_unslash($_POST['mode'])) : 'delegated';
        Azure_Calendar_Series_Auth::set_mode($mode);
        $this->done('success', Azure_Calendar_Series_Auth::mode() === 'app'
            ? __('Calendar series now use the app-only token (Calendars.ReadWrite application permission).', 'azure-plugin')
            : __('Calendar series now use the connected Microsoft account (delegated).', 'azure-plugin'));
    }

    /**
     * Admin notice on PTA Tools screens when the delegated sign-in needs
     * reconnecting, with the Reconnect button right there.
     */
    public function reconnect_notice() {
        if (!current_user_can('manage_options') || Azure_Calendar_Series_Auth::mode() !== 'delegated') {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && strpos((string) $screen->id, 'azure-plugin') === false) {
            return;
        }
        $conn = Azure_Calendar_Series_Auth::connection();
        if ($conn['status'] === 'connected') {
            return;
        }
        if ($conn['status'] === 'needs_reconnect') {
            echo '<div class="notice notice-error"><p><strong>' . esc_html__('Calendar: Microsoft sign-in needs reconnecting.', 'azure-plugin') . '</strong> ';
            echo esc_html(sprintf(
                __('The sign-in for %1$s expired or was revoked (%2$s). Calendar sync and series are paused until an administrator reconnects; nothing is deleted meanwhile.', 'azure-plugin'),
                $conn['account'] !== '' ? $conn['account'] : __('the connected account', 'azure-plugin'),
                $conn['last_error'] !== '' ? $conn['last_error'] : __('no reason given', 'azure-plugin')
            ));
        } else {
            $mappings = class_exists('Azure_Calendar_Mapping_Manager') ? (new Azure_Calendar_Mapping_Manager())->get_enabled_calendars() : array();
            if (empty($mappings)) {
                return;
            }
            echo '<div class="notice notice-warning"><p><strong>' . esc_html__('Calendar: connect the shared Microsoft sign-in.', 'azure-plugin') . '</strong> ';
            echo esc_html__('Calendar sync, embeds and series now use one shared sign-in instead of the old per-user Calendar Config sign-in. Sync is paused until an administrator connects it; nothing is deleted meanwhile.', 'azure-plugin');
        }
        echo '</p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:0 0 8px;">';
        echo '<input type="hidden" name="action" value="azure_calendar_series_connect">';
        wp_nonce_field('azure_calendar_series_connect');
        echo '<button type="submit" class="button button-primary">' . esc_html($conn['status'] === 'needs_reconnect' ? __('Reconnect', 'azure-plugin') : __('Connect', 'azure-plugin')) . '</button></form></div>';
    }

    /**
     * "Every 2 weeks on Monday, Friday" style summary.
     */
    public static function describe_pattern(array $s) {
        return Azure_Calendar_Series_Manager::describe_pattern($s);
    }
}
