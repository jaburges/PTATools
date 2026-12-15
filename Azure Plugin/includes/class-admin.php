<?php
/**
 * Azure Plugin Admin Class
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_Admin {
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance == null) {
            self::$instance = new Azure_Admin();
        }
        return self::$instance;
    }
    
    public function __construct() {
        try {
        if (!class_exists('Azure_Admin_Menu_Customizer')) {
            $customizer = AZURE_PLUGIN_PATH . 'includes/class-admin-menu-customizer.php';
            if (file_exists($customizer)) {
                require_once $customizer;
            }
        }
        if (class_exists('Azure_Admin_Menu_Customizer')) {
            Azure_Admin_Menu_Customizer::get_instance();
        }
        add_action('admin_menu', array($this, 'admin_menu'));
        add_action('admin_head', array($this, 'remove_empty_headings'), 2);
        add_action('admin_head', array($this, 'menu_heading_css'));
        add_action('admin_footer', array($this, 'menu_heading_script'));
        add_filter('submenu_file', array($this, 'filter_submenu_file'));
        add_action('admin_init', array($this, 'admin_init'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        add_action('wp_dashboard_setup', array($this, 'add_dashboard_widgets'));
        add_action('wp_ajax_azure_test_credentials', array($this, 'ajax_test_credentials'));
        add_action('wp_ajax_azure_toggle_module', array($this, 'ajax_toggle_module'));
        add_action('wp_ajax_azure_clear_media_library', array($this, 'ajax_clear_media_library'));
        add_action('wp_ajax_azure_regen_diag_key', array($this, 'ajax_regen_diag_key'));
        add_action('wp_ajax_azure_save_org_settings', array($this, 'ajax_save_org_settings'));
        add_action('wp_ajax_azure_run_cron_now', array($this, 'ajax_run_cron_now'));
        add_action('wp_ajax_azure_calendar_authorize', array($this, 'ajax_calendar_authorize'));
        add_action('wp_ajax_azure_get_role_caps', array($this, 'ajax_get_role_caps'));
        add_action('wp_ajax_azure_save_role_caps', array($this, 'ajax_save_role_caps'));

        // Role CRUD (Add / Clone / Rename / Delete + Re-seed PTA caps)
        add_action('wp_ajax_azure_add_role', array($this, 'ajax_add_role'));
        add_action('wp_ajax_azure_clone_role', array($this, 'ajax_clone_role'));
        add_action('wp_ajax_azure_rename_role', array($this, 'ajax_rename_role'));
        add_action('wp_ajax_azure_delete_role', array($this, 'ajax_delete_role'));
        add_action('wp_ajax_azure_reseed_pta_caps', array($this, 'ajax_reseed_pta_caps'));
        add_action('wp_ajax_azure_sync_prod_to_staging_db', array($this, 'ajax_sync_prod_to_staging_db'));
        add_action('wp_ajax_azure_burst_redis_cache', array($this, 'ajax_burst_redis_cache'));
        add_action('wp_ajax_azure_burst_w3tc_cache', array($this, 'ajax_burst_w3tc_cache'));
        add_action('wp_ajax_azure_burst_afd_cache', array($this, 'ajax_burst_afd_cache'));
            
            // Calendar Embed AJAX handlers
            add_action('wp_ajax_azure_save_calendar_embed_email', array($this, 'ajax_save_calendar_embed_email'));
            add_action('wp_ajax_azure_calendar_embed_authorize', array($this, 'ajax_calendar_embed_authorize'));
            add_action('wp_ajax_azure_calendar_embed_check_auth', array($this, 'ajax_calendar_embed_check_auth'));
            add_action('wp_ajax_azure_calendar_embed_revoke', array($this, 'ajax_calendar_embed_revoke'));
            add_action('wp_ajax_azure_toggle_calendar_embed', array($this, 'ajax_toggle_calendar_embed'));
            add_action('wp_ajax_azure_save_calendar_timezone', array($this, 'ajax_save_calendar_timezone'));
            add_action('wp_ajax_azure_calendar_get_events', array($this, 'ajax_calendar_get_events'));
            
            
            // OneDrive Media AJAX handlers
            add_action('wp_ajax_azure_onedrive_authorize', array($this, 'ajax_onedrive_authorize'));
            add_action('wp_ajax_onedrive_media_test_connection', array($this, 'ajax_onedrive_test_connection'));
            add_action('wp_ajax_onedrive_media_sync_from_onedrive', array($this, 'ajax_onedrive_sync_from_onedrive'));
            add_action('wp_ajax_onedrive_media_browse_folders', array($this, 'ajax_onedrive_browse_folders'));
            add_action('wp_ajax_onedrive_media_create_year_folders', array($this, 'ajax_onedrive_create_year_folders'));
            add_action('wp_ajax_onedrive_media_resolve_sharepoint_site', array($this, 'ajax_resolve_sharepoint_site'));
            add_action('wp_ajax_onedrive_media_list_sharepoint_drives', array($this, 'ajax_list_sharepoint_drives'));
            
        add_action('wp_ajax_azure_test_sso_connection', array($this, 'ajax_test_sso_connection'));
        add_action('wp_ajax_azure_test_storage_connection', array($this, 'ajax_test_storage_connection'));
        add_action('wp_ajax_azure_test_calendar_connection', array($this, 'ajax_test_calendar_connection'));
        add_action('wp_ajax_azure_delete_backup', array($this, 'ajax_delete_backup'));
        add_action('wp_ajax_azure_clear_logs', array($this, 'ajax_clear_logs'));
        add_action('wp_ajax_azure_refresh_logs', array($this, 'ajax_refresh_logs'));
        add_action('wp_ajax_azure_download_logs', array($this, 'ajax_download_logs'));
        add_action('wp_ajax_azure_export_settings', array($this, 'ajax_export_settings'));
        add_action('wp_ajax_azure_import_settings', array($this, 'ajax_import_settings'));
        add_action('wp_ajax_azure_get_recent_activity', array($this, 'ajax_get_recent_activity'));
        // Debug: Log that admin AJAX handlers are registered
        if (class_exists('Azure_Logger')) {
                try {
            Azure_Logger::debug('Admin: All AJAX handlers registered successfully', 'Admin');
                } catch (Exception $e) {
                    // Silently fail - logging is not critical
                    error_log('Azure Admin: Failed to log debug message - ' . $e->getMessage());
                }
            }
        } catch (Exception $e) {
            // Log constructor error
            error_log('Azure Admin: Constructor failed - ' . $e->getMessage());
            throw $e;
        }
    }
    
    public function admin_menu() {
        try {
            // Resolve old tab bookmarks before WordPress tests admission to
            // the auction page, which may be disabled for this account.
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
                && ($GLOBALS['pagenow'] ?? '') === 'admin.php'
                && ($_GET['page'] ?? '') === 'azure-plugin-selling'
                && is_string($_GET['tab'] ?? null) && isset(self::selling_tab_labels()[$_GET['tab']])) {
                $query = wp_unslash($_GET);
                $query['page'] .= '-'.$query['tab'];
                unset($query['tab']);
                wp_safe_redirect(add_query_arg(urlencode_deep($query), admin_url('admin.php')));
                exit;
            }
            $pta_cap = Azure_PTA_Access::WORKSPACE;
            add_menu_page(
            'PTA Tools',
            'PTA Tools',
            $pta_cap,
            'azure-plugin',
            array($this, 'admin_workspace'),
            'dashicons-admin-plugins',
            30
        );

        add_submenu_page(
            'azure-plugin',
            'PTA Tools',
            'Dashboard',
            $pta_cap,
            'azure-plugin',
            array($this, 'admin_workspace')
        );

        $this->add_menu_heading('scheduling', __('Events & Volunteers', 'azure-plugin'), $pta_cap);
        $this->task_page('azure-plugin-calendar', 'calendar_combined');
        $this->task_page('azure-plugin-volunteer', 'volunteer');
        $this->task_page('azure-plugin-rsvp', 'rsvp');
        $this->task_page('azure-plugin-tickets', 'tickets');
        $this->add_menu_heading('communications', __('Communications', 'azure-plugin'), $pta_cap);
        $this->task_page('azure-plugin-newsletter', 'newsletter');
        $this->task_page('azure-plugin-forms', 'forms');
        $this->task_page('azure-plugin-emails', 'emails');
        $this->task_page('azure-plugin-notifications', 'notifications');
        $this->add_menu_heading('roles', __('People', 'azure-plugin'), $pta_cap);
        $this->task_page('azure-plugin-pta', 'pta');
        $this->register_membership_menu(Azure_PTA_Access::page_cap('membership'));
        $this->add_menu_heading('selling', __('Selling & Fundraising', 'azure-plugin'), $pta_cap);
        $this->task_page('azure-plugin-selling', 'selling');
        foreach (self::selling_tab_labels() as $tab => $label) {
            if ($tab !== 'product-fields') {
                $this->task_page('azure-plugin-selling-' . $tab, 'selling');
            }
        }

        $this->add_menu_heading('administration', __('Administration', 'azure-plugin'), 'manage_options');
        foreach (['settings'=>'Settings', 'access'=>'Access & AI', 'maintenance'=>'Maintenance'] as $slug=>$title) {
            add_submenu_page('azure-plugin', $title, $title, 'manage_options', 'azure-plugin-'.$slug, [$this,'admin_hub']);
        }

        // Preserve deep links, form actions and OAuth redirects without a
        // second sidebar entry for each individual setup or recovery screen.
        // Use a stable hidden parent: null can inherit the current request's
        // screen hook (e.g. dashboard_page_* instead of admin_page_*).
        add_submenu_page('azure-plugin-settings', 'Organization & modules', 'Organization & modules', 'manage_options',
            'azure-plugin-organization', [$this,'admin_page']);
        add_submenu_page('azure-plugin-access', 'SSO', 'SSO', 'manage_options', 'azure-plugin-sso', [$this,'admin_page_sso']);
        add_submenu_page('azure-plugin-settings', 'Product Fields', 'Product Fields', 'manage_options',
            'azure-plugin-selling-product-fields', [$this,'admin_page_selling']);
        
        add_submenu_page(
            'azure-plugin-pta',
            'PTA Tools - PTA Groups',
            'O365 Groups',
            'manage_options',
            'azure-plugin-pta-groups',
            array($this, 'admin_page_pta_groups')
        );

        add_submenu_page(
            'azure-plugin-pta',
            'PTA Tools - Role Editor',
            'Role Editor',
            'manage_options',
            'azure-plugin-pta-role-editor',
            array($this, 'admin_page_pta_role_editor')
        );

        add_submenu_page(
            'azure-plugin-settings',
            'PTA Tools - Rule email',
            'Rule email',
            'manage_options',
            'azure-plugin-selling-rule-email',
            array($this, 'admin_page_selling_rule_email')
        );

        add_submenu_page(
            'azure-plugin-maintenance',
            'PTA Tools - Scheduled Backup',
            __('Scheduled Backup', 'azure-plugin'),
            'manage_options',
            'azure-plugin-backup',
            array($this, 'admin_page_backup')
        );
        add_submenu_page(
            'azure-plugin-settings',
            'PTA Tools - OneDrive Media',
            __('OneDrive Media', 'azure-plugin'),
            'manage_options',
            'azure-plugin-onedrive-media',
            array($this, 'admin_page_onedrive_media')
        );

        foreach (self::system_tab_labels() as $tab => $label) {
            $slug = ($tab === 'logs') ? 'azure-plugin-system' : 'azure-plugin-system-' . $tab;
            add_submenu_page(
                'azure-plugin-maintenance',
                'PTA Tools - ' . $label,
                $label,
                'manage_options',
                $slug,
                array($this, 'admin_page_system')
            );
        }
        add_submenu_page(
            'azure-plugin-settings',
            'PTA Tools - Mobile App',
            __('Mobile App', 'azure-plugin'),
            'manage_options',
            'azure-plugin-home-screen',
            array($this, 'admin_page_mobile')
        );

        // Tickets sub-pages (hidden from menu)
        add_submenu_page(
            'azure-plugin-tickets',
            'Check-in Scanner',
            'Check-in Scanner',
            current_user_can('pta_ticket_scan') ? 'pta_ticket_scan' : 'scan_tickets',
            'azure-plugin-tickets-checkin',
            array($this, 'admin_page_tickets_checkin')
        );

        do_action('azure_pta_menu_registered');
        
        } catch (Error $e) {
            Azure_Logger::error('Admin menu fatal error: ' . $e->getMessage(), array(
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ));
            throw $e;
        } catch (Exception $e) {
            Azure_Logger::error('Admin menu error: ' . $e->getMessage(), array(
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ));
            throw $e;
        }
    }

    private function task_page($slug, $handler) {
        $page = substr($slug, strlen('azure-plugin-'));
        $label = Azure_PTA_Access::PAGES[$page];
        $enabled = Azure_PTA_Access::enabled($page);
        add_submenu_page($enabled ? 'azure-plugin' : 'azure-plugin-settings', 'PTA Tools - '.$label, $label,
            $enabled ? Azure_PTA_Access::page_cap($page) : 'manage_options',
            $slug, [$this,'admin_page_'.$handler]);
    }

    public function remove_empty_headings() {
        global $submenu;
        $has_link = false;
        foreach (array_reverse($submenu['azure-plugin'] ?? []) as $entry) {
            if (strpos($entry[2], 'azure-menu-heading-') === 0) {
                if (!$has_link) {
                    remove_submenu_page('azure-plugin', $entry[2]);
                }
                $has_link = false;
            } elseif (current_user_can($entry[1])) {
                $has_link = true;
            }
        }
    }

    public function admin_workspace() {
        global $submenu;
        if (!current_user_can(Azure_PTA_Access::WORKSPACE)) {
            wp_die('PTA Tools access required.', '', ['response'=>403]);
        }
        echo '<div class="wrap"><h1>PTA Tools</h1><p>Choose a task for your current duties.</p>';
        foreach ($submenu['azure-plugin'] ?? [] as $entry) {
            if ($entry[2] === 'azure-plugin' || !current_user_can($entry[1])) {
                continue;
            }
            if (strpos($entry[2], 'azure-menu-heading-') === 0) {
                echo '<h2>'.esc_html($entry[0]).'</h2>';
            } else {
                echo '<a class="button" style="margin:0 8px 8px 0" href="'.esc_url(admin_url('admin.php?page='.$entry[2])).'">'.esc_html($entry[0]).'</a>';
            }
        }
        echo '</div>';
    }

    public function admin_hub() {
        if (!current_user_can('manage_options')) {
            wp_die('Administrator access required.', '', ['response'=>403]);
        }
        include AZURE_PLUGIN_PATH . 'admin/administration.php';
    }

    private function add_menu_heading($id, $label, $cap) {
        add_submenu_page(
            'azure-plugin',
            $label,
            $label,
            $cap,
            'azure-menu-heading-' . $id,
            array($this, 'admin_page_menu_heading')
        );
    }

    public function admin_page_menu_heading() {
        wp_safe_redirect(admin_url('admin.php?page=azure-plugin'));
        exit;
    }

    private function register_membership_menu($pta_cap) {
        if (!class_exists('Azure_Membership_Module')) {
            return;
        }
        $membership = Azure_Membership_Module::get_instance();
        add_submenu_page(
            'azure-plugin',
            __('Membership', 'azure-plugin'),
            __('Membership', 'azure-plugin'),
            $pta_cap,
            'azure-plugin-membership',
            array($membership, 'render_admin_page')
        );
    }

    public function admin_page_volunteer() {
        try {
            include AZURE_PLUGIN_PATH . 'admin/volunteer-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Volunteer Sign up', $e);
        }
    }

    public function admin_page_rsvp() {
        try {
            include AZURE_PLUGIN_PATH . 'admin/rsvp-page.php';
        } catch (Exception $e) {
            $this->render_error_page('RSVP', $e);
        }
    }

    public function admin_page_forms() {
        try {
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/forms-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Forms', $e);
        }
    }

    public function admin_page_notifications() {
        if (!class_exists('Azure_Home_Screen')) {
            return;
        }
        Azure_Home_Screen::get_instance()->render_admin_page('notifications');
    }

    public function admin_page_mobile() {
        if (!class_exists('Azure_Home_Screen')) {
            return;
        }
        Azure_Home_Screen::get_instance()->render_admin_page('pin');
    }

    /** Selling tabs that have their own menu entry (`azure-plugin-selling-<tab>`). Auction is the parent page. */
    private static function selling_tab_labels() {
        return array(
            'classes' => __('Classes', 'azure-plugin'),
            'product-fields' => __('Product Fields', 'azure-plugin'),
            'donations' => __('Donations', 'azure-plugin'),
            'reports' => __('Reports', 'azure-plugin'),
        );
    }

    /** System tabs in menu order. Logs is the parent page; the rest are `azure-plugin-system-<tab>`. */
    private static function system_tab_labels() {
        return array(
            'critical' => __('Critical', 'azure-plugin'),
            'logs' => __('Logs', 'azure-plugin'),
            'schedules' => __('Schedules', 'azure-plugin'),
            'classes' => __('Class Count', 'azure-plugin'),
            'menu' => __('Admin Menu', 'azure-plugin'),
            'ai-connectors' => __('AI Connectors', 'azure-plugin'),
            'config' => __('Config', 'azure-plugin'),
            'rules' => __('Rules', 'azure-plugin'),
        );
    }

    /**
     * The admin page and tab being viewed, as array(page, tab).
     *
     * A Selling or System tab opened from its own menu entry
     * (`?page=azure-plugin-selling-reports`) resolves to the same pair as the
     * tab link (`?page=azure-plugin-selling&tab=reports`). Asset loading runs
     * before the page renders, so checks must use this rather than `$_GET`.
     */
    public static function current_tabbed_page() {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        $parents = array(
            'azure-plugin-selling' => array_keys(self::selling_tab_labels()),
            'azure-plugin-system' => array_diff(array_keys(self::system_tab_labels()), array('logs')),
        );
        foreach ($parents as $parent => $tabs) {
            $prefix = $parent . '-';
            if (strpos($page, $prefix) === 0 && in_array(substr($page, strlen($prefix)), $tabs, true)) {
                return array($parent, substr($page, strlen($prefix)));
            }
        }
        return array($page, $tab);
    }

    public function filter_submenu_file($submenu_file) {
        $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        if ($page === 'azure-plugin-selling') {
            return ($tab === '' || $tab === 'auction') ? 'azure-plugin-selling' : 'azure-plugin-selling-' . $tab;
        }
        if ($page === 'azure-plugin-system') {
            return ($tab === '' || $tab === 'logs') ? 'azure-plugin-system' : 'azure-plugin-system-' . $tab;
        }
        return $submenu_file;
    }

    public function menu_heading_css() {
        echo '<style>
#toplevel_page_azure-plugin .wp-submenu a[href*="azure-menu-heading"]{cursor:pointer;color:#a7aaad !important;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.04em;padding-left:12px;padding-right:28px;position:relative;}
#toplevel_page_azure-plugin .wp-submenu a[href*="azure-menu-heading"]:hover,#toplevel_page_azure-plugin .wp-submenu a[href*="azure-menu-heading"]:focus{background:transparent !important;color:#dcdcde !important;box-shadow:none;}
#toplevel_page_azure-plugin .wp-submenu a[href*="azure-menu-heading"]::after{content:"";position:absolute;right:12px;top:50%;margin-top:-1px;border:4px solid transparent;border-top-color:#a7aaad;}
#toplevel_page_azure-plugin .wp-submenu li.is-open > a[href*="azure-menu-heading"]::after{margin-top:-5px;border-top-color:transparent;border-bottom-color:#a7aaad;}
#toplevel_page_azure-plugin .wp-submenu > li:has(a[href*="azure-menu-heading"]) ~ li:not(:has(a[href*="azure-menu-heading"])){display:none;}
#toplevel_page_azure-plugin .wp-submenu > li.is-open{display:block !important;}
#toplevel_page_azure-plugin .wp-submenu a{padding-left:22px;}
#toplevel_page_azure-plugin .wp-submenu a[href$="page=azure-plugin"]{padding-left:12px;}
</style>';
    }

    public function menu_heading_script() {
        ?>
        <script>
        (function () {
          var root = document.getElementById('toplevel_page_azure-plugin');
          if (!root) return;
          var list = root.querySelector('.wp-submenu');
          if (!list) return;
          var items = Array.prototype.slice.call(list.children);
          var groups = [];
          var group = null;
          items.forEach(function (li) {
            var link = li.querySelector('a');
            if (!link) return;
            var href = link.getAttribute('href') || '';
            if (href.indexOf('azure-menu-heading') !== -1) {
              group = { heading: li, kids: [] };
              groups.push(group);
              link.setAttribute('role', 'button');
              return;
            }
            if (group) group.kids.push(li);
          });
          function setOpen(entry, open) {
            entry.heading.classList.toggle('is-open', open);
            var link = entry.heading.querySelector('a');
            if (link) link.setAttribute('aria-expanded', open ? 'true' : 'false');
            entry.kids.forEach(function (kid) {
              kid.classList.toggle('is-open', open);
            });
          }
          groups.forEach(function (entry) {
            var current = entry.kids.some(function (kid) {
              return kid.classList.contains('current');
            });
            setOpen(entry, current);
            entry.heading.querySelector('a').addEventListener('click', function (event) {
              event.preventDefault();
              var open = !entry.heading.classList.contains('is-open');
              groups.forEach(function (other) { setOpen(other, false); });
              setOpen(entry, open);
            });
          });
        })();
        </script>
        <?php
    }
    
    public function admin_init() {
        try {
            // Register settings through our Settings class to avoid conflicts
            Azure_Settings::get_instance()->register_settings();
            
            // Handle form submissions
            if (isset($_POST['azure_plugin_submit'])) {
                $this->handle_settings_save();
            }
        } catch (Error $e) {
            Azure_Logger::error('Admin init fatal error: ' . $e->getMessage(), array(
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ));
            throw $e;
        } catch (Exception $e) {
            Azure_Logger::error('Admin init error: ' . $e->getMessage(), array(
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ));
            throw $e;
        }
    }
    
    public function enqueue_admin_scripts($hook) {
        // Check if we're on any Azure Plugin admin page - be very permissive
        $is_azure_page = (
            strpos($hook, 'azure-plugin') !== false ||
            strpos($hook, 'azure_plugin') !== false ||
            strpos($hook, 'azure-') !== false ||
            (isset($_GET['page']) && strpos($_GET['page'], 'azure') !== false)
        );
        
        if (!$is_azure_page) {
            return;
        }
        
        // Use timestamp for cache busting during development/debugging
        $cache_version = AZURE_PLUGIN_VERSION . '.' . time();
        
        wp_enqueue_script('jquery');
        wp_enqueue_style('azure-plugin-admin', AZURE_PLUGIN_URL . 'css/admin.css', array(), $cache_version);
        wp_enqueue_script('azure-plugin-admin', AZURE_PLUGIN_URL . 'js/admin.js', array('jquery'), $cache_version);
        
        // Load page-specific CSS files
        list($current_page, $current_tab) = self::current_tabbed_page();
        
        $tabbed_pages = array(
            'azure-plugin-calendar', 'azure-plugin-system',
            'azure-plugin-emails', 'azure-plugin-selling',
        );
        if (in_array($current_page, $tabbed_pages)) {
            wp_enqueue_style('azure-admin-tabs', AZURE_PLUGIN_URL . 'css/admin-tabs.css', array(), $cache_version);
        }
        if ($current_page === 'azure-plugin-system' && $current_tab === 'menu') {
            wp_enqueue_script(
                'azure-admin-menu-editor',
                AZURE_PLUGIN_URL . 'js/admin-menu-editor.js',
                array('jquery'),
                $cache_version,
                true
            );
        }

        switch ($current_page) {
            case 'azure-plugin-backup':
                wp_enqueue_style('azure-backup-frontend', AZURE_PLUGIN_URL . 'css/backup-frontend.css', array(), $cache_version);
                break;
            case 'azure-plugin-emails':
                wp_enqueue_style('azure-email-frontend', AZURE_PLUGIN_URL . 'css/email-frontend.css', array(), $cache_version);
                break;
            case 'azure-plugin-calendar':
                wp_enqueue_style('azure-calendar-frontend', AZURE_PLUGIN_URL . 'css/calendar-frontend.css', array(), $cache_version);
                // Calendar Sync tab interactions (mapping CRUD, Sync
                // Now, history). The script is small and idempotent so
                // we enqueue it for the whole Calendar page rather
                // than gating on the active tab.
                wp_enqueue_script(
                    'azure-calendar-sync-admin',
                    AZURE_PLUGIN_URL . 'js/calendar-sync-admin.js',
                    array('jquery'),
                    $cache_version,
                    true
                );
                wp_localize_script('azure-calendar-sync-admin', 'azureCalendarSync', array(
                    'ajaxUrl' => admin_url('admin-ajax.php'),
                    'nonce'   => wp_create_nonce('azure_plugin_nonce'),
                ));
                $poster_defaults = $current_tab === 'settings' && ($_GET['section'] ?? '') === 'printed'
                    && current_user_can('manage_options');
                if (($current_tab === 'printed' || $poster_defaults) && class_exists('Azure_Printed_Calendar')
                    && Azure_Printed_Calendar::can_print()) {
                    wp_enqueue_media();
                    wp_enqueue_script('azure-printed-calendar-admin', AZURE_PLUGIN_URL . 'js/printed-calendar-admin.js', array('jquery'), $cache_version, true);
                    $printed_settings = array();
                    foreach (array_keys(Azure_Printed_Calendar::calendars()) as $calendar_id) {
                        $settings = Azure_Printed_Calendar::settings($calendar_id);
                        $settings['header_url'] = $settings['header_id'] ? (string) wp_get_attachment_image_url($settings['header_id'], 'medium') : '';
                        $meta = $settings['header_id'] ? wp_get_attachment_metadata($settings['header_id']) : array();
                        $settings['header_width'] = is_array($meta) && isset($meta['width']) ? (int) $meta['width'] : 0;
                        $settings['live_link'] = Azure_Printed_Calendar::live_link($calendar_id, $settings);
                        $printed_settings[$calendar_id] = $settings;
                    }
                    wp_localize_script('azure-printed-calendar-admin', 'azurePrintedCalendar', array(
                        'ajaxUrl'    => admin_url('admin-ajax.php'),
                        'posterUrl'  => admin_url('admin-post.php'),
                        'action'     => Azure_Printed_Calendar::ACTION,
                        'posterNonce'=> wp_create_nonce(Azure_Printed_Calendar::ACTION),
                        'saveAction' => Azure_Printed_Calendar::SAVE_ACTION,
                        'saveNonce'  => wp_create_nonce(Azure_Printed_Calendar::SAVE_ACTION),
                        'settings'   => $printed_settings,
                        'papers'     => Azure_Printed_Calendar::PAPERS,
                        'strings'    => array(
                            'chooseHeader' => __('Choose a header picture', 'azure-plugin'),
                            'useHeader'    => __('Use this picture', 'azure-plugin'),
                            'saving'       => __('Saving…', 'azure-plugin'),
                            'saved'        => __('Saved', 'azure-plugin'),
                            'saveFailed'   => __('Could not save. Please try again.', 'azure-plugin'),
                            'lowRes'       => __('This picture is %dpx wide, so it will look soft printed large. 2500px or wider is best.', 'azure-plugin'),
                            'noLink'       => __('No page embeds this calendar yet, so there is no QR code. Add a live calendar link below.', 'azure-plugin'),
                            'events'       => __('%d events', 'azure-plugin'),
                            'oneEvent'     => __('1 event', 'azure-plugin'),
                            'overflow'     => __('This month is too busy to fit; some lessons may be cut off. Try a larger paper size or Mon–Fri.', 'azure-plugin'),
                        ),
                    ));
                }
                break;
            case 'azure-plugin-system':
                if ($current_tab === 'rules') {
                    wp_enqueue_style('azure-order-rules-admin', AZURE_PLUGIN_URL . 'css/order-rules-admin.css', array(), $cache_version);
                    wp_enqueue_script('azure-order-rules-admin', AZURE_PLUGIN_URL . 'js/order-rules-admin.js', array('jquery'), $cache_version, true);
                    wp_localize_script('azure-order-rules-admin', 'azureOrderRules', array(
                        'ajaxUrl' => admin_url('admin-ajax.php'),
                        'nonce' => wp_create_nonce('azure_order_rules'),
                        'confirmDelete' => __('Delete this rule? The email design will be removed too.', 'azure-plugin'),
                    ));
                }
                if ($current_tab === 'config') {
                    wp_enqueue_style('azure-calendar-frontend', AZURE_PLUGIN_URL . 'css/calendar-frontend.css', array(), $cache_version);
                }
                break;
            case 'azure-plugin-newsletter':
                // Newsletter admin styles and scripts
                wp_enqueue_media();
                wp_enqueue_style('azure-newsletter-admin', AZURE_PLUGIN_URL . 'css/newsletter-admin.css', array(), $cache_version);
                wp_enqueue_script('azure-newsletter-admin', AZURE_PLUGIN_URL . 'js/newsletter-admin.js', array('jquery'), $cache_version, true);
                wp_localize_script('azure-newsletter-admin', 'azureNewsletter', array(
                    'ajaxUrl' => admin_url('admin-ajax.php'),
                    'nonce' => wp_create_nonce('azure_newsletter_nonce'),
                    'strings' => array(
                        'confirmDelete' => __('Are you sure you want to delete this?', 'azure-plugin'),
                        'saving' => __('Saving...', 'azure-plugin'),
                        'saved' => __('Saved!', 'azure-plugin'),
                        'error' => __('Error occurred', 'azure-plugin'),
                        'recipients' => __('recipients', 'azure-plugin'),
                    )
                ));
                break;
        }

        wp_localize_script('azure-plugin-admin', 'azure_plugin_ajax', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('azure_plugin_nonce')
        ));
    }
    
    private function handle_settings_save() {
        if (!current_user_can('manage_options') || !wp_verify_nonce($_POST['_wpnonce'], 'azure_plugin_settings')) {
            wp_die('Unauthorized access');
        }
        
        $current_page = $_GET['page'] ?? 'azure-plugin';
        if ($current_page === 'azure-plugin-organization') {
            $current_page = 'azure-plugin';
        }
        
        // Start with current settings to preserve existing values
        $settings = Azure_Settings::get_all_settings();
        
        // Only update module enable states when saving from main page
        if ($current_page === 'azure-plugin') {
            $settings['enable_sso'] = isset($_POST['enable_sso']) ? (bool)$_POST['enable_sso'] : false;
            $settings['enable_backup'] = isset($_POST['enable_backup']) ? (bool)$_POST['enable_backup'] : false;
            $settings['enable_calendar'] = isset($_POST['enable_calendar']) ? (bool)$_POST['enable_calendar'] : false;
            $settings['enable_email'] = isset($_POST['enable_email']) ? (bool)$_POST['enable_email'] : false;
            $settings['enable_pta'] = isset($_POST['enable_pta']) ? (bool)$_POST['enable_pta'] : false;
            $settings['enable_onedrive_media'] = isset($_POST['enable_onedrive_media']) ? (bool)$_POST['enable_onedrive_media'] : false;
        }
        // For module-specific pages, preserve current module states
        
        // Common credentials (only update if on main page or if explicitly posted)
        if ($current_page === 'azure-plugin' || isset($_POST['use_common_credentials'])) {
            $settings['use_common_credentials'] = isset($_POST['use_common_credentials']);
        }
        if (isset($_POST['common_client_id'])) {
            $settings['common_client_id'] = sanitize_text_field($_POST['common_client_id']);
        }
        if (isset($_POST['common_client_secret'])) {
            $settings['common_client_secret'] = sanitize_text_field($_POST['common_client_secret']);
        }
        if (isset($_POST['common_tenant_id'])) {
            $settings['common_tenant_id'] = sanitize_text_field($_POST['common_tenant_id']);
        } else if ($current_page === 'azure-plugin') {
            // Set default tenant ID only on main page if not provided
            $settings['common_tenant_id'] = 'common';
        }
        
        // Debug settings (only update from main page)
        if ($current_page === 'azure-plugin') {
            $settings['debug_mode'] = isset($_POST['debug_mode']);
            $settings['debug_modules'] = isset($_POST['debug_modules']) 
                ? array_map('sanitize_text_field', $_POST['debug_modules']) 
                : array();
            if (isset($_POST['platform_staging_database_name'])) {
                $settings['platform_staging_database_name'] = sanitize_text_field(wp_unslash($_POST['platform_staging_database_name']));
            }
            if (isset($_POST['platform_staging_site_url'])) {
                $settings['platform_staging_site_url'] = esc_url_raw(trim(wp_unslash($_POST['platform_staging_site_url'])));
            }
        }
        
        // Module-specific settings based on which page we're on
        
        switch ($current_page) {
            case 'azure-plugin-sso':
                $this->save_sso_settings($settings);
                break;
            case 'azure-plugin-backup':
                $this->save_backup_settings($settings);
                break;
            case 'azure-plugin-calendar':
                $this->save_calendar_settings($settings);
                break;
            case 'azure-plugin-email':
                $this->save_email_settings($settings);
                break;
            case 'azure-plugin-onedrive-media':
                $this->save_onedrive_media_settings($settings);
                break;
        }
        
        Azure_Settings::update_settings($settings);
        Azure_Database::log_activity('admin', 'settings_saved', 'settings', $current_page);
        
        add_action('admin_notices', function() {
            echo '<div class="notice notice-success is-dismissible"><p>Settings saved successfully!</p></div>';
        });
    }
    
    private function save_sso_settings(&$settings) {
        // Handle use_common_credentials checkbox from SSO page
        $settings['use_common_credentials'] = isset($_POST['use_common_credentials']);
        
        // Only save module-specific credentials if not using common credentials
        if (!$settings['use_common_credentials']) {
            $settings['sso_client_id'] = sanitize_text_field($_POST['sso_client_id'] ?? '');
            $settings['sso_client_secret'] = sanitize_text_field($_POST['sso_client_secret'] ?? '');
            $settings['sso_tenant_id'] = sanitize_text_field($_POST['sso_tenant_id'] ?? 'common');
        }
        
        $settings['sso_require_sso'] = isset($_POST['sso_require_sso']);
        $settings['sso_auto_create_users'] = isset($_POST['sso_auto_create_users']);
        $settings['sso_default_role'] = sanitize_text_field($_POST['sso_default_role'] ?? 'subscriber');
        $settings['sso_show_on_login_page'] = isset($_POST['sso_show_on_login_page']);
        $settings['sso_login_button_text'] = sanitize_text_field($_POST['sso_login_button_text'] ?? 'Sign in with Microsoft');
        $settings['sso_login_org_heading']   = sanitize_text_field($_POST['sso_login_org_heading'] ?? '');
        
        // Custom role settings
        $settings['sso_use_custom_role'] = isset($_POST['sso_use_custom_role']);
        $settings['sso_custom_role_name'] = sanitize_text_field($_POST['sso_custom_role_name'] ?? 'AzureAD');
        
        // Sync settings
        $settings['sso_sync_enabled'] = isset($_POST['sso_sync_enabled']);
        $settings['sso_sync_frequency'] = sanitize_text_field($_POST['sso_sync_frequency'] ?? 'daily');
        $settings['sso_preserve_local_data'] = isset($_POST['sso_preserve_local_data']);
    }
    
    private function save_backup_settings(&$settings) {
        if (!Azure_Settings::get_setting('use_common_credentials')) {
            $settings['backup_client_id'] = sanitize_text_field($_POST['backup_client_id'] ?? '');
            $settings['backup_client_secret'] = sanitize_text_field($_POST['backup_client_secret'] ?? '');
        }
        
        // Azure Storage settings - using correct field names
        $settings['backup_storage_account_name'] = sanitize_text_field($_POST['azure_plugin_settings']['backup_storage_account_name'] ?? '');
        $settings['backup_storage_account_key'] = sanitize_text_field($_POST['azure_plugin_settings']['backup_storage_account_key'] ?? '');
        $settings['backup_storage_container_name'] = sanitize_text_field($_POST['azure_plugin_settings']['backup_storage_container_name'] ?? 'wordpress-backups');
        
        // Legacy field names for backwards compatibility
        if (empty($settings['backup_storage_account_name']) && !empty($_POST['backup_storage_account'])) {
            $settings['backup_storage_account_name'] = sanitize_text_field($_POST['backup_storage_account']);
        }
        if (empty($settings['backup_storage_account_key']) && !empty($_POST['backup_storage_key'])) {
            $settings['backup_storage_account_key'] = sanitize_text_field($_POST['backup_storage_key']);
        }
        if (empty($settings['backup_storage_container_name']) && !empty($_POST['backup_container_name'])) {
            $settings['backup_storage_container_name'] = sanitize_text_field($_POST['backup_container_name']);
        }
        
        // Backup configuration settings - from azure_plugin_settings array
        $settings['backup_types'] = isset($_POST['azure_plugin_settings']['backup_types']) 
            ? array_map('sanitize_text_field', $_POST['azure_plugin_settings']['backup_types']) 
            : array();

        // Explicit list (including empty) — do not treat a missing POST key
        // as "all plugins/themes". Unchecked boxes are omitted from POST.
        $settings['backup_selected_plugins'] = isset($_POST['azure_plugin_settings']['backup_selected_plugins'])
            ? array_map('sanitize_text_field', (array) $_POST['azure_plugin_settings']['backup_selected_plugins'])
            : array();
        $settings['backup_selected_themes'] = isset($_POST['azure_plugin_settings']['backup_selected_themes'])
            ? array_map('sanitize_text_field', (array) $_POST['azure_plugin_settings']['backup_selected_themes'])
            : array();
        
        $settings['backup_schedule_enabled'] = isset($_POST['azure_plugin_settings']['backup_schedule_enabled']);
        
        $settings['backup_schedule_frequency'] = isset($_POST['azure_plugin_settings']['backup_schedule_frequency'])
            ? sanitize_text_field($_POST['azure_plugin_settings']['backup_schedule_frequency'])
            : 'daily';
        
        $settings['backup_retention_days'] = isset($_POST['azure_plugin_settings']['backup_retention_days'])
            ? intval($_POST['azure_plugin_settings']['backup_retention_days'])
            : 30;

        $settings['backup_split_size'] = isset($_POST['azure_plugin_settings']['backup_split_size'])
            ? max(25, intval($_POST['azure_plugin_settings']['backup_split_size']))
            : 400;

        // Legacy: also check direct POST variables for backwards compatibility
        if (empty($settings['backup_types']) && isset($_POST['backup_types'])) {
            $settings['backup_types'] = array_map('sanitize_text_field', $_POST['backup_types']);
        }
        if (!isset($_POST['azure_plugin_settings']['backup_schedule_enabled']) && isset($_POST['backup_schedule_enabled'])) {
        $settings['backup_schedule_enabled'] = isset($_POST['backup_schedule_enabled']);
        }
        if (!isset($_POST['azure_plugin_settings']['backup_schedule_frequency']) && isset($_POST['backup_schedule_frequency'])) {
            $settings['backup_schedule_frequency'] = sanitize_text_field($_POST['backup_schedule_frequency']);
        }
        if (!isset($_POST['azure_plugin_settings']['backup_retention_days']) && isset($_POST['backup_retention_days'])) {
            $settings['backup_retention_days'] = intval($_POST['backup_retention_days']);
        }
        
        // Other backup settings (these might be directly in POST or in subpages)
        $settings['backup_schedule_time'] = sanitize_text_field($_POST['backup_schedule_time'] ?? '02:00');
        $settings['backup_email_notifications'] = isset($_POST['backup_email_notifications']);
        $settings['backup_notification_email'] = sanitize_email($_POST['backup_notification_email'] ?? get_option('admin_email'));

        $hosting = isset($_POST['azure_plugin_settings']['backup_hosting_mode'])
            ? sanitize_key($_POST['azure_plugin_settings']['backup_hosting_mode'])
            : 'auto';
        if (!in_array($hosting, array('auto', 'app_service', 'container'), true)) {
            $hosting = 'auto';
        }
        $settings['backup_hosting_mode'] = $hosting;
    }
    
    private function save_calendar_settings(&$settings) {
        if (!Azure_Settings::get_setting('use_common_credentials')) {
            // Only overwrite credentials when the field is actually
            // present on the posted form (Config tab posts these;
            // Sync Defaults form on the same tab does not, so we
            // mustn't blank them out on every save).
            if (isset($_POST['calendar_client_id'])) {
                $settings['calendar_client_id'] = sanitize_text_field($_POST['calendar_client_id']);
            }
            if (isset($_POST['calendar_client_secret'])) {
                $settings['calendar_client_secret'] = sanitize_text_field($_POST['calendar_client_secret']);
            }
            if (isset($_POST['calendar_tenant_id'])) {
                $settings['calendar_tenant_id'] = sanitize_text_field($_POST['calendar_tenant_id']);
            }
        }

        // Embed tab — display defaults. Same guard so the Config tab's
        // Sync Defaults form doesn't accidentally reset display settings.
        if (isset($_POST['calendar_default_timezone'])) {
            $settings['calendar_default_timezone'] = sanitize_text_field($_POST['calendar_default_timezone']);
        }
        if (isset($_POST['calendar_default_view'])) {
            $settings['calendar_default_view'] = sanitize_text_field($_POST['calendar_default_view']);
        }
        if (isset($_POST['calendar_default_color_theme'])) {
            $settings['calendar_default_color_theme'] = sanitize_text_field($_POST['calendar_default_color_theme']);
        }
        if (isset($_POST['calendar_cache_duration'])) {
            $settings['calendar_cache_duration'] = intval($_POST['calendar_cache_duration']);
        }
        if (isset($_POST['calendar_max_events_per_calendar'])) {
            $settings['calendar_max_events_per_calendar'] = intval($_POST['calendar_max_events_per_calendar']);
        }

        // Config tab > Sync Defaults form (v3.115). Drive the global
        // azure_calendar_sync_events cron schedule + manual-sync date
        // window. Reconcile the cron entry immediately so the user
        // doesn't wait for the next ensure_events_scheduled pass.
        $sync_keys_present = isset($_POST['calendar_sync_default_frequency'])
            || isset($_POST['calendar_sync_lookback_days'])
            || isset($_POST['calendar_sync_lookahead_days']);

        if (isset($_POST['calendar_sync_default_frequency'])) {
            $settings['calendar_sync_default_frequency'] = sanitize_text_field($_POST['calendar_sync_default_frequency']);
        }
        if (isset($_POST['calendar_sync_lookback_days'])) {
            $settings['calendar_sync_lookback_days'] = max(0, min(3650, intval($_POST['calendar_sync_lookback_days'])));
        }
        if (isset($_POST['calendar_sync_lookahead_days'])) {
            $settings['calendar_sync_lookahead_days'] = max(0, min(3650, intval($_POST['calendar_sync_lookahead_days'])));
        }

        if ($sync_keys_present && class_exists('Azure_PTA_Cron')) {
            // Defer to after Azure_Settings::update_settings() runs.
            add_action('shutdown', array('Azure_PTA_Cron', 'ensure_events_scheduled'));
        }

        // Config tab > Event store. Own form so Sync Defaults / credentials
        // saves do not reset these flags.
        if (isset($_POST['pta_calendar_owner']) && class_exists('Azure_Event_CPT')) {
            $owner = Azure_Event_CPT::sanitize_owner(wp_unslash($_POST['pta_calendar_owner']));
            $settings[Azure_Event_CPT::FLAG_OWNER] = $owner;
            if ($owner === 'pta') {
                $settings[Azure_Event_CPT::FLAG_DATA_SOURCE] = 'pta';
            } elseif ($owner === 'tec') {
                $settings[Azure_Event_CPT::FLAG_DATA_SOURCE] = 'tribe';
            } else {
                $reader = isset($_POST['pta_calendar_data_source'])
                    ? Azure_Event_CPT::sanitize_data_source(wp_unslash($_POST['pta_calendar_data_source']))
                    : 'tribe';
                $settings[Azure_Event_CPT::FLAG_DATA_SOURCE] = $reader === 'both' ? 'tribe' : $reader;
            }
            set_transient('pta_event_flush_rewrite_rules', 1, 5 * MINUTE_IN_SECONDS);
        }
    }
    
    private function save_email_settings(&$settings) {
        if (!Azure_Settings::get_setting('use_common_credentials')) {
            $settings['email_client_id'] = sanitize_text_field($_POST['email_client_id'] ?? '');
            $settings['email_client_secret'] = sanitize_text_field($_POST['email_client_secret'] ?? '');
            $settings['email_tenant_id'] = sanitize_text_field($_POST['email_tenant_id'] ?? 'common');
        }
        
        $settings['email_auth_method'] = sanitize_text_field($_POST['email_auth_method'] ?? 'graph_api');
        $settings['email_send_as_alias'] = sanitize_text_field($_POST['email_send_as_alias'] ?? '');
        $settings['email_override_wp_mail'] = isset($_POST['email_override_wp_mail']);
        
        // HVE settings
        $settings['email_hve_smtp_server'] = sanitize_text_field($_POST['email_hve_smtp_server'] ?? 'smtp-hve.office365.com');
        $settings['email_hve_smtp_port'] = intval($_POST['email_hve_smtp_port'] ?? 587);
        $settings['email_hve_username'] = sanitize_text_field($_POST['email_hve_username'] ?? '');
        $settings['email_hve_password'] = sanitize_text_field($_POST['email_hve_password'] ?? '');
        $settings['email_hve_from_email'] = sanitize_email($_POST['email_hve_from_email'] ?? '');
        $settings['email_hve_encryption'] = sanitize_text_field($_POST['email_hve_encryption'] ?? 'tls');
        
        // ACS settings
        $settings['email_acs_connection_string'] = sanitize_text_field($_POST['email_acs_connection_string'] ?? '');
        $settings['email_acs_endpoint'] = sanitize_url($_POST['email_acs_endpoint'] ?? '');
        $settings['email_acs_access_key'] = sanitize_text_field($_POST['email_acs_access_key'] ?? '');
        $settings['email_acs_from_email'] = sanitize_email($_POST['email_acs_from_email'] ?? '');
        $settings['email_acs_display_name'] = sanitize_text_field($_POST['email_acs_display_name'] ?? '');
    }
    
    private function save_onedrive_media_settings(&$settings) {
        // Module-specific credentials (only save if not using common credentials)
        if (!Azure_Settings::get_setting('use_common_credentials')) {
            $settings['onedrive_media_client_id'] = sanitize_text_field($_POST['onedrive_media_client_id'] ?? '');
            $settings['onedrive_media_client_secret'] = sanitize_text_field($_POST['onedrive_media_client_secret'] ?? '');
            $settings['onedrive_media_tenant_id'] = sanitize_text_field($_POST['onedrive_media_tenant_id'] ?? 'common');
        }
        
        // Storage configuration
        $settings['onedrive_media_storage_type'] = sanitize_text_field($_POST['onedrive_media_storage_type'] ?? 'onedrive');
        $settings['onedrive_media_sharepoint_site_url'] = sanitize_url($_POST['onedrive_media_sharepoint_site_url'] ?? '');
        $settings['onedrive_media_site_id'] = sanitize_text_field($_POST['onedrive_media_site_id'] ?? '');
        $settings['onedrive_media_drive_id'] = sanitize_text_field($_POST['onedrive_media_drive_id'] ?? '');
        $settings['onedrive_media_drive_name'] = sanitize_text_field($_POST['onedrive_media_drive_name'] ?? '');
        
        // Folder configuration
        $settings['onedrive_media_base_folder'] = sanitize_text_field($_POST['onedrive_media_base_folder'] ?? 'WordPress Media');
        $settings['onedrive_media_use_year_folders'] = isset($_POST['onedrive_media_use_year_folders']);
        
        // Sync settings
        $settings['onedrive_media_auto_sync'] = isset($_POST['onedrive_media_auto_sync']);
        $settings['onedrive_media_sync_frequency'] = sanitize_text_field($_POST['onedrive_media_sync_frequency'] ?? 'hourly');

        $direction = sanitize_text_field($_POST['onedrive_media_sync_direction'] ?? 'wp_to_onedrive');
        if (!in_array($direction, array('wp_to_onedrive', 'onedrive_to_wp', 'two_way'), true)) {
            $direction = 'wp_to_onedrive';
        }
        $settings['onedrive_media_sync_direction'] = $direction;

        // Media library options
        $settings['onedrive_media_keep_local_copies'] = true;
        $settings['onedrive_media_delete_propagation'] = isset($_POST['onedrive_media_delete_propagation']);

        // Advanced options
        $settings['onedrive_media_max_file_size'] = intval($_POST['onedrive_media_max_file_size'] ?? 4294967296);
        $settings['onedrive_media_chunk_size'] = intval($_POST['onedrive_media_chunk_size'] ?? 10485760);

        $min_year = intval($_POST['onedrive_media_import_min_year'] ?? 2026);
        $settings['onedrive_media_import_min_year'] = ($min_year >= 1970 && $min_year <= 2100) ? $min_year : 0;
    }
    
    public function admin_page() {
        try {
            $settings = Azure_Settings::get_all_settings();

            // Debug: Log current settings when page loads
            error_log('Azure Plugin: Main page loaded, settings: ' . json_encode(array(
                'enable_sso' => $settings['enable_sso'] ?? 'not_set',
                'enable_backup' => $settings['enable_backup'] ?? 'not_set',
                'enable_calendar' => $settings['enable_calendar'] ?? 'not_set',
                'enable_email' => $settings['enable_email'] ?? 'not_set',
                'enable_pta' => $settings['enable_pta'] ?? 'not_set'
            )));
            
            include AZURE_PLUGIN_PATH . 'admin/main-page.php';
        } catch (Exception $e) {
            echo '<div class="wrap"><h1>PTA Tools - Error</h1>';
            echo '<div class="notice notice-error"><p><strong>Critical Error:</strong> ' . esc_html($e->getMessage()) . '</p></div>';
            echo '<p>Please check the system logs for more details. If this persists, try deactivating and reactivating the plugin.</p>';
            echo '</div>';
            Azure_Logger::error('Admin Page: Critical error - ' . $e->getMessage());
            Azure_Logger::error('Admin Page: Stack trace - ' . $e->getTraceAsString());
        }
    }
    
    public function admin_page_sso() {
        Azure_Logger::info('ADMIN: SSO page requested - starting admin_page_sso()');
        
        try {
            Azure_Logger::info('ADMIN: Getting all settings for SSO page');
            $settings = Azure_Settings::get_all_settings();
            Azure_Logger::info('ADMIN: Settings retrieved successfully, including SSO page');
            include AZURE_PLUGIN_PATH . 'admin/sso-page.php';
            Azure_Logger::info('ADMIN: SSO page included successfully');
        } catch (Exception $e) {
            Azure_Logger::error('ADMIN: Critical error in SSO page - ' . $e->getMessage());
            Azure_Logger::error('ADMIN: SSO error stack trace - ' . $e->getTraceAsString());
            $this->render_error_page('SSO', $e);
        }
    }
    
    public function admin_page_backup() {
        try {
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/backup-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Backup', $e);
        }
    }
    
    public function admin_page_calendar() {
        try {
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/calendar-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Calendar', $e);
        }
    }
    
    public function admin_page_email() {
        try {
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/email-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Email', $e);
        }
    }
    
    public function admin_page_pta() {
        try {
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/pta-page.php';
        } catch (Exception $e) {
            $this->render_error_page('PTA Roles', $e);
        }
    }
    
    public function admin_page_pta_groups() {
        try {
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/pta-groups-page.php';
        } catch (Exception $e) {
            $this->render_error_page('PTA Groups', $e);
        }
    }

    public function admin_page_pta_role_editor() {
        try {
            include AZURE_PLUGIN_PATH . 'admin/pta-role-editor-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Role Editor', $e);
        }
    }

    public function admin_page_onedrive_media() {
        try {
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/onedrive-media-page.php';
        } catch (Exception $e) {
            $this->render_error_page('OneDrive Media', $e);
        }
    }
    
    public function admin_page_classes() {
        try {
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/classes-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Classes', $e);
        }
    }
    
    public function admin_page_upcoming() {
        try {
            include AZURE_PLUGIN_PATH . 'admin/upcoming-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Upcoming Events', $e);
        }
    }
    
    public function admin_page_newsletter() {
        try {
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/newsletter-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Newsletter', $e);
        }
    }
    
    public function admin_page_tickets() {
        try {
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/tickets-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Event Tickets', $e);
        }
    }
    
    public function admin_page_auction() {
        try {
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/auction-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Auction', $e);
        }
    }
    
    public function admin_page_product_fields() {
        try {
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/product-fields-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Product Fields', $e);
        }
    }
    
    public function admin_page_tickets_checkin() {
        try {
            include AZURE_PLUGIN_PATH . 'admin/tickets-checkin.php';
        } catch (Exception $e) {
            $this->render_error_page('Check-in Scanner', $e);
        }
    }
    
    public function admin_page_logs() {
        try {
            $logs = Azure_Logger::get_logs(200);
            include AZURE_PLUGIN_PATH . 'admin/logs-page.php';
        } catch (Exception $e) {
            $this->render_error_page('System Logs', $e);
        }
    }
    
    public function admin_page_email_logs() {
        try {
            // Get email statistics
            $email_logger = Azure_Email_Logger::get_instance();
            $email_stats = $email_logger->get_email_stats();
        
            include AZURE_PLUGIN_PATH . 'admin/email-logs-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Email Logs', $e);
        }
    }
    
    public function admin_page_calendar_combined() {
        try {
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/calendar-combined-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Calendar', $e);
        }
    }

    public function admin_page_system() {
        try {
            list(, $tab) = self::current_tabbed_page();
            if ($tab !== '') {
                $_GET['tab'] = $tab;
            }
            $logs = Azure_Logger::get_logs(200);
            include AZURE_PLUGIN_PATH . 'admin/system-page.php';
        } catch (Exception $e) {
            $this->render_error_page('System', $e);
        }
    }

    public function admin_page_emails() {
        try {
            if (empty($_GET['tab'])) {
                $_GET['tab'] = 'messages';
            }
            if (current_user_can('manage_options') && $_GET['tab'] === 'logs') {
                $email_logger = Azure_Email_Logger::get_instance();
                $email_stats = $email_logger->get_email_stats();
            }
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/emails-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Emails', $e);
        }
    }

    public function admin_page_selling() {
        try {
            list(, $tab) = self::current_tabbed_page();
            if ($tab !== '') {
                $_GET['tab'] = $tab;
            }
            $settings = Azure_Settings::get_all_settings();
            include AZURE_PLUGIN_PATH . 'admin/selling-page.php';
        } catch (Exception $e) {
            $this->render_error_page('Selling', $e);
        }
    }

    public function admin_page_selling_rule_email() {
        try {
            include AZURE_PLUGIN_PATH . 'admin/order-rule-email-editor.php';
        } catch (Exception $e) {
            $this->render_error_page('Rule email', $e);
        }
    }

    /**
     * Render error page for admin pages
     */
    private function render_error_page($page_name, $exception) {
        echo '<div class="wrap">';
        echo '<h1>PTA Tools - ' . esc_html($page_name) . ' - Error</h1>';
        echo '<div class="notice notice-error"><p><strong>Critical Error:</strong> ' . esc_html($exception->getMessage()) . '</p></div>';
        echo '<p>Please check the system logs for more details. If this persists, try deactivating and reactivating the plugin.</p>';
        echo '<p><a href="' . admin_url('admin.php?page=azure-plugin') . '" class="button">&larr; Back to PTA Tools</a></p>';
        echo '</div>';
        
        // Log the error
        Azure_Logger::error("Admin Page ($page_name): Critical error - " . $exception->getMessage());
        Azure_Logger::error("Admin Page ($page_name): Stack trace - " . $exception->getTraceAsString());
    }
    
    public function ajax_test_credentials() {
        // Clean any output buffers to prevent whitespace before JSON
        while (ob_get_level()) {
            ob_end_clean();
        }
        
        // Start fresh output buffer
        ob_start();
        
        // Security checks
        if (!current_user_can('manage_options')) {
            Azure_Logger::warning('Admin: Unauthorized credentials test attempt');
            wp_send_json_error('Unauthorized access - insufficient permissions');
            return;
        }
        
        if (!wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            Azure_Logger::warning('Admin: Invalid nonce in credentials test');
            wp_send_json_error('Unauthorized access - invalid nonce');
            return;
        }
        
        // Validate inputs
        if (empty($_POST['client_id']) || empty($_POST['client_secret']) || empty($_POST['tenant_id'])) {
            wp_send_json_error('Missing required credentials');
            return;
        }
        
        $client_id = sanitize_text_field($_POST['client_id']);
        $client_secret = sanitize_text_field($_POST['client_secret']);
        $tenant_id = sanitize_text_field($_POST['tenant_id']);
        
        try {
            $result = Azure_Settings::validate_credentials($client_id, $client_secret, $tenant_id);
            
            // Ensure result has required properties
            if (!isset($result['valid']) || !isset($result['message'])) {
                // Clean output buffer and send response
                ob_end_clean();
                wp_send_json_error('Invalid validation response');
                exit;
            }
            
            Azure_Logger::debug('Admin: Credentials test completed - Valid: ' . ($result['valid'] ? 'Yes' : 'No'));
            
            // Clean output buffer before sending JSON
            ob_end_clean();
            
            // Return in proper format based on validation result
            if ($result['valid']) {
                wp_send_json_success($result);
            } else {
                wp_send_json_error($result['message']);
            }
            exit;
        } catch (Exception $e) {
            Azure_Logger::error('Admin: Credentials test exception: ' . $e->getMessage());
            ob_end_clean();
            wp_send_json_error('Error testing credentials: ' . $e->getMessage());
            exit;
        }
    }
    
    public function ajax_toggle_module() {
        // Security checks for AJAX requests
        if (!current_user_can('manage_options')) {
            Azure_Logger::warning('Admin: Unauthorized access attempt from user ' . get_current_user_id());
            wp_send_json_error('Unauthorized access - insufficient permissions');
            return;
        }
        
        if (!wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            Azure_Logger::warning('Admin: Invalid nonce in AJAX request from user ' . get_current_user_id());
            wp_send_json_error('Unauthorized access - invalid nonce');
            return;
        }
        
        if (!isset($_POST['module']) || !isset($_POST['enabled'])) {
            Azure_Logger::warning('Admin: Missing required parameters in toggle_module AJAX request');
            wp_send_json_error('Missing required parameters');
            return;
        }
        
        $module = sanitize_text_field($_POST['module']);
        $enabled = $_POST['enabled'] === 'true';
        
        // Validate module name
        $valid_modules = array('sso', 'backup', 'calendar', 'email', 'pta', 'tec_integration', 'onedrive_media', 'classes', 'newsletter', 'tickets', 'auction', 'product_fields', 'donations', 'volunteer', 'rsvp', 'forms', 'home_screen', 'ai_connectors', 'no_comments', 'block_registration', 'anti_spam_filter');
        if (!in_array($module, $valid_modules)) {
            wp_send_json_error('Invalid module name: ' . $module);
        }
        
        try {
            // Debug: Check current settings before update
            $current_settings = Azure_Settings::get_all_settings();
            $current_value = Azure_Settings::is_module_enabled($module);
            
            $result = Azure_Settings::enable_module($module, $enabled);
            
            // Debug: Check settings after update
            $new_settings = Azure_Settings::get_all_settings();
            $new_value = Azure_Settings::is_module_enabled($module);
            
            if ($result) {
                Azure_Database::log_activity('admin', 'module_toggled', 'module', $module, array('enabled' => $enabled));
                wp_send_json_success(array(
                    'message' => ucfirst($module) . ' module ' . ($enabled ? 'enabled' : 'disabled') . ' successfully',
                    'debug' => array(
                        'current_value' => $current_value,
                        'new_value' => $new_value,
                        'update_result' => $result,
                        'settings_key' => "enable_{$module}"
                    )
                ));
                return;
            } else {
                Azure_Logger::error("Admin: Failed to toggle {$module} module - update_option returned false");
                wp_send_json_error(array(
                    'message' => 'Failed to update module settings',
                    'details' => 'update_option returned false',
                    'settings_key' => "enable_{$module}",
                    'current_value' => $current_value
                ));
                return;
            }
        } catch (Exception $e) {
            Azure_Logger::error("Admin: Exception toggling {$module} module: " . $e->getMessage());
            wp_send_json_error(array(
                'message' => 'Error toggling module',
                'error' => $e->getMessage()
            ));
            return;
        }
    }

    /**
     * Role Editor: return the capabilities array for a given role.
     */
    public function ajax_get_role_caps() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        if (empty($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Invalid nonce');
        }

        $role_slug = isset($_POST['role']) ? sanitize_key($_POST['role']) : '';
        if (empty($role_slug)) {
            wp_send_json_error('Missing role');
        }

        $role = get_role($role_slug);
        if (!$role) {
            wp_send_json_error('Role not found');
        }

        // Return cap => bool map.
        $caps = array();
        foreach ($role->capabilities as $cap => $has) {
            $caps[$cap] = !empty($has);
        }

        wp_send_json_success(array(
            'role'         => $role_slug,
            'capabilities' => $caps,
        ));
    }

    /**
     * Role Editor: persist a capability map to the selected role.
     *
     * Accepts the complete desired cap set; any cap not in the posted array that
     * the role currently has will be removed. The Administrator role is locked
     * to prevent accidental lockout.
     */
    public function ajax_save_role_caps() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        if (empty($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Invalid nonce');
        }

        $role_slug = isset($_POST['role']) ? sanitize_key($_POST['role']) : '';
        if (empty($role_slug)) {
            wp_send_json_error('Missing role');
        }

        // Block editing administrator to prevent lockout.
        $protected = array('administrator');
        if (in_array($role_slug, $protected, true)) {
            wp_send_json_error('The administrator role is protected and cannot be edited from this UI.');
        }

        $role = get_role($role_slug);
        if (!$role) {
            wp_send_json_error('Role not found');
        }

        $posted = isset($_POST['capabilities']) && is_array($_POST['capabilities']) ? $_POST['capabilities'] : array();

        // Sanitize: keep only keys that are valid cap slugs (lowercase letters/numbers/underscores).
        $desired = array();
        foreach ($posted as $cap => $enabled) {
            $cap_clean = preg_replace('/[^a-z0-9_]/', '', strtolower($cap));
            if (empty($cap_clean)) continue;
            $desired[$cap_clean] = !empty($enabled) && $enabled !== '0';
        }

        // Always preserve the azure_ad_user marker if the role already had it,
        // so we don't silently orphan a role from its "Azure AD synced" status.
        if (!empty($role->capabilities['azure_ad_user']) && !isset($desired['azure_ad_user'])) {
            $desired['azure_ad_user'] = true;
        }

        $before = $role->capabilities;
        $added = 0; $removed = 0;

        // Add / update caps that should be enabled.
        foreach ($desired as $cap => $enabled) {
            $currently = !empty($before[$cap]);
            if ($enabled && !$currently) {
                $role->add_cap($cap, true);
                $added++;
            } elseif (!$enabled && $currently) {
                $role->remove_cap($cap);
                $removed++;
            } elseif (!$enabled && array_key_exists($cap, $before)) {
                // Existing cap is explicitly stored as false — normalize by removing.
                $role->remove_cap($cap);
            }
        }

        // Remove caps the role currently has but were not included in the posted set at all.
        foreach ($before as $cap => $has) {
            if (!isset($desired[$cap])) {
                $role->remove_cap($cap);
                if (!empty($has)) { $removed++; }
            }
        }

        // Refresh the role object and count final state.
        $role = get_role($role_slug);
        $enabled_final = 0;
        $disabled_final = 0;
        foreach ($role->capabilities as $v) {
            if (!empty($v)) { $enabled_final++; } else { $disabled_final++; }
        }

        Azure_Logger::info("Role Editor: Saved capabilities for '{$role_slug}' (added {$added}, removed {$removed}, final enabled {$enabled_final})");
        if (class_exists('Azure_Database')) {
            Azure_Database::log_activity('admin', 'role_caps_saved', 'role', $role_slug, array(
                'added'   => $added,
                'removed' => $removed,
                'enabled' => $enabled_final,
            ));
        }

        wp_send_json_success(array(
            'role'     => $role_slug,
            'enabled'  => $enabled_final,
            'disabled' => $disabled_final,
            'added'    => $added,
            'removed'  => $removed,
        ));
    }

    // =====================================================================
    // ROLE TYPE CRUD (Add / Clone / Rename / Delete) + Re-seed PTA caps
    //
    // The visual editor toolbar exposes these actions next to the cap
    // toggle UI. Each handler takes the same nonce (`azure_plugin_nonce`)
    // and requires `manage_options`.
    //
    // Roles that can never be deleted from the UI: WP built-ins (admin,
    // editor, author, contributor, subscriber) plus the SSO-managed
    // `azuread` role. WP allows deleting these but doing so reliably
    // breaks WordPress.
    // =====================================================================

    /**
     * Reserved role slugs that this UI refuses to delete.
     */
    private static $protected_role_slugs = array(
        'administrator', 'editor', 'author', 'contributor', 'subscriber', 'azuread',
    );

    private function role_crud_unauthorized_response() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        if (empty($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Invalid nonce');
        }
    }

    /**
     * Validate a role slug for create/clone. Returns sanitised slug or
     * sends a JSON error and exits.
     */
    private function validate_new_role_slug($raw) {
        $slug = sanitize_key($raw);
        if (empty($slug)) {
            wp_send_json_error('Role slug is required.');
        }
        if (!preg_match('/^[a-z][a-z0-9_]{1,38}$/', $slug)) {
            wp_send_json_error('Role slug must start with a letter and contain only a-z, 0-9, and underscores (max 39 chars).');
        }
        if (get_role($slug)) {
            wp_send_json_error("A role with slug '{$slug}' already exists.");
        }
        return $slug;
    }

    /**
     * Build a starting cap map for a new role based on the "start_from"
     * selector value: empty | all_pta | <existing-role-slug>.
     */
    private function build_initial_caps_for_new_role($start_from) {
        $start_from = sanitize_key($start_from);
        if ($start_from === 'empty' || $start_from === '') {
            // WP needs at least `read` to make the role usable in admin.
            return array('read' => true);
        }
        if ($start_from === 'all_pta') {
            $caps = array('read' => true);
            if (class_exists('Azure_Capabilities')) {
                foreach (Azure_Capabilities::get_registry() as $entry) {
                    $caps[$entry['slug']] = true;
                }
            }
            return $caps;
        }
        // Treat as existing role slug — clone its caps.
        $source = get_role($start_from);
        if (!$source) {
            wp_send_json_error("Source role '{$start_from}' not found.");
        }
        $caps = array();
        foreach ($source->capabilities as $cap => $has) {
            if (!empty($has)) {
                $caps[$cap] = true;
            }
        }
        // Don't carry over the SSO marker — new roles aren't Azure-AD.
        unset($caps['azure_ad_user']);
        return $caps;
    }

    /**
     * AJAX: Create a brand-new WordPress role.
     *
     * POST: slug, display_name, start_from (empty | all_pta | <existing-slug>), nonce
     */
    public function ajax_add_role() {
        $this->role_crud_unauthorized_response();

        $slug = $this->validate_new_role_slug($_POST['slug'] ?? '');
        $display_name = sanitize_text_field($_POST['display_name'] ?? '');
        if (empty($display_name)) {
            wp_send_json_error('Display name is required.');
        }
        $start_from = sanitize_key($_POST['start_from'] ?? 'empty');
        $caps = $this->build_initial_caps_for_new_role($start_from);

        $result = add_role($slug, $display_name, $caps);
        if (!$result instanceof WP_Role) {
            wp_send_json_error('add_role() failed — slug may have been registered concurrently.');
        }

        if (class_exists('Azure_Logger')) {
            Azure_Logger::info("Role Editor: Created role '{$slug}' (display='{$display_name}', start_from='{$start_from}', " . count($caps) . " caps)", 'Admin');
        }
        if (class_exists('Azure_Database')) {
            Azure_Database::log_activity('admin', 'role_created', 'role', $slug, array(
                'display_name' => $display_name,
                'start_from'   => $start_from,
                'cap_count'    => count($caps),
            ));
        }

        wp_send_json_success(array(
            'slug'         => $slug,
            'display_name' => $display_name,
            'cap_count'    => count(array_filter($caps)),
        ));
    }

    /**
     * AJAX: Clone an existing role into a new one.
     *
     * POST: source_slug, slug, display_name, nonce
     */
    public function ajax_clone_role() {
        $this->role_crud_unauthorized_response();

        $source_slug = sanitize_key($_POST['source_slug'] ?? '');
        if (empty($source_slug) || !get_role($source_slug)) {
            wp_send_json_error('Source role not found.');
        }
        $new_slug = $this->validate_new_role_slug($_POST['slug'] ?? '');
        $display_name = sanitize_text_field($_POST['display_name'] ?? '');
        if (empty($display_name)) {
            wp_send_json_error('Display name is required.');
        }

        $caps = $this->build_initial_caps_for_new_role($source_slug);
        $result = add_role($new_slug, $display_name, $caps);
        if (!$result instanceof WP_Role) {
            wp_send_json_error('add_role() failed.');
        }

        if (class_exists('Azure_Logger')) {
            Azure_Logger::info("Role Editor: Cloned '{$source_slug}' -> '{$new_slug}' (" . count($caps) . " caps)", 'Admin');
        }
        if (class_exists('Azure_Database')) {
            Azure_Database::log_activity('admin', 'role_cloned', 'role', $new_slug, array(
                'source_slug'  => $source_slug,
                'display_name' => $display_name,
                'cap_count'    => count($caps),
            ));
        }

        wp_send_json_success(array(
            'slug'         => $new_slug,
            'display_name' => $display_name,
            'source_slug'  => $source_slug,
            'cap_count'    => count(array_filter($caps)),
        ));
    }

    /**
     * AJAX: Rename a role's display name. Slug stays immutable to avoid
     * orphaning users who reference the role by slug.
     *
     * POST: slug, display_name, nonce
     */
    public function ajax_rename_role() {
        $this->role_crud_unauthorized_response();

        $slug = sanitize_key($_POST['slug'] ?? '');
        $display_name = sanitize_text_field($_POST['display_name'] ?? '');
        if (empty($slug) || empty($display_name)) {
            wp_send_json_error('Slug and display name are required.');
        }
        $role = get_role($slug);
        if (!$role) {
            wp_send_json_error("Role '{$slug}' not found.");
        }

        // WP_Roles doesn't expose a public renamer, but the option-backed
        // store is a simple array keyed by slug — read, mutate, write.
        $option_key = wp_roles()->role_key;
        $stored = get_option($option_key, array());
        if (!isset($stored[$slug])) {
            wp_send_json_error("Role '{$slug}' is registered in code (not in the database) and cannot be renamed from this UI.");
        }
        $stored[$slug]['name'] = $display_name;
        update_option($option_key, $stored);

        // Refresh the in-memory cache so subsequent calls see the new name.
        wp_roles()->roles[$slug]['name'] = $display_name;

        if (class_exists('Azure_Logger')) {
            Azure_Logger::info("Role Editor: Renamed role '{$slug}' to '{$display_name}'", 'Admin');
        }
        if (class_exists('Azure_Database')) {
            Azure_Database::log_activity('admin', 'role_renamed', 'role', $slug, array(
                'display_name' => $display_name,
            ));
        }

        wp_send_json_success(array(
            'slug'         => $slug,
            'display_name' => $display_name,
        ));
    }

    /**
     * AJAX: Delete a role. If users are currently assigned to the role,
     * the caller must include reassign_to (a fallback role slug) and we
     * bulk-update them before removing the role.
     *
     * POST: slug, reassign_to, nonce
     */
    public function ajax_delete_role() {
        $this->role_crud_unauthorized_response();

        $slug = sanitize_key($_POST['slug'] ?? '');
        if (empty($slug)) {
            wp_send_json_error('Slug is required.');
        }
        if (in_array($slug, self::$protected_role_slugs, true)) {
            wp_send_json_error("Role '{$slug}' is protected and cannot be deleted from this UI.");
        }
        $role = get_role($slug);
        if (!$role) {
            wp_send_json_error("Role '{$slug}' not found.");
        }

        // Find users currently on this role.
        $user_ids = get_users(array(
            'role'   => $slug,
            'fields' => 'ID',
            'number' => -1,
        ));
        $user_count = is_array($user_ids) ? count($user_ids) : 0;

        $reassign_to = sanitize_key($_POST['reassign_to'] ?? '');
        $reassigned = 0;

        if ($user_count > 0) {
            if (empty($reassign_to)) {
                wp_send_json_error(array(
                    'message'    => "Cannot delete '{$slug}': {$user_count} user(s) are assigned. Pick a role to reassign them to.",
                    'user_count' => $user_count,
                ));
            }
            if ($reassign_to === $slug) {
                wp_send_json_error('Reassign target must differ from the role being deleted.');
            }
            if (!get_role($reassign_to)) {
                wp_send_json_error("Reassign target '{$reassign_to}' not found.");
            }
            foreach ((array) $user_ids as $uid) {
                $user = get_user_by('id', (int) $uid);
                if ($user) {
                    $user->set_role($reassign_to);
                    $reassigned++;
                }
            }
        }

        remove_role($slug);

        if (class_exists('Azure_Logger')) {
            Azure_Logger::info("Role Editor: Deleted role '{$slug}' (reassigned {$reassigned} users to '{$reassign_to}')", 'Admin');
        }
        if (class_exists('Azure_Database')) {
            Azure_Database::log_activity('admin', 'role_deleted', 'role', $slug, array(
                'reassigned_count' => $reassigned,
                'reassigned_to'    => $reassign_to,
            ));
        }

        wp_send_json_success(array(
            'slug'             => $slug,
            'reassigned_count' => $reassigned,
            'reassigned_to'    => $reassign_to,
        ));
    }

    /**
     * AJAX: Re-run Azure_Capabilities::seed() to add any missing PTA-Tools
     * caps to their default roles. Useful after a registry version bump
     * or if an operator manually removed a cap and wants the defaults back.
     */
    public function ajax_reseed_pta_caps() {
        $this->role_crud_unauthorized_response();

        if (!class_exists('Azure_Capabilities')) {
            wp_send_json_error('Capability registry not loaded.');
        }

        $result = Azure_Capabilities::seed(true);
        wp_send_json_success($result);
    }

    /**
     * AJAX: Probe or clean up stale capabilities left over from a now-
     * inactive plugin (e.g. TEC after the pta_event migration).
     *
     * POST:
     *   target  string — registry key from Azure_Capabilities::get_stale_cap_targets()
     *   action  'probe' | 'cleanup' (default 'probe')
     *   nonce   azure_plugin_nonce
     *
     * The cleanup action refuses to run while the source plugin is still
     * detected as active — see Azure_Capabilities::cleanup_stale_target().
     */
    public function ajax_cleanup_stale_caps() {
        $this->role_crud_unauthorized_response();

        if (!class_exists('Azure_Capabilities')) {
            wp_send_json_error('Capability registry not loaded.');
        }

        $target_key = sanitize_key($_POST['target'] ?? '');
        if (empty($target_key)) {
            wp_send_json_error('Missing target.');
        }

        $action = sanitize_key($_POST['action_kind'] ?? 'probe');
        if ($action === 'cleanup') {
            $result = Azure_Capabilities::cleanup_stale_target($target_key);
            if (empty($result['ok'])) {
                wp_send_json_error(array(
                    'message' => $result['reason'] ?? 'Cleanup refused.',
                    'result'  => $result,
                ));
            }
            if (class_exists('Azure_Database')) {
                Azure_Database::log_activity('admin', 'stale_caps_cleaned', 'capabilities', $target_key, array(
                    'caps_removed'  => $result['caps_removed'],
                    'roles_touched' => $result['roles_touched'],
                ));
            }
            wp_send_json_success($result);
        }

        // Default: probe.
        $probe = Azure_Capabilities::probe_stale_target($target_key);
        wp_send_json_success($probe);
    }

    private function render_credentials_section($module, $settings) {
        $use_common = $settings['use_common_credentials'] ?? true;
        ?>
        <div class="credentials-section">
            <h3>Azure Credentials</h3>
            
            <?php if ($module === 'main'): ?>
            <table class="form-table">
                <tr>
                    <th scope="row">Use Common Credentials</th>
                    <td>
                        <label>
                            <input type="checkbox" name="use_common_credentials" <?php checked($use_common); ?> />
                            Use the same Azure credentials for all enabled modules
                        </label>
                        <p class="description">When enabled, all modules will use the common credentials below. When disabled, each module can have its own credentials.</p>
                    </td>
                </tr>
            </table>
            
            <div id="common-credentials" <?php echo !$use_common ? 'style="display:none;"' : ''; ?>>
                <h4>Common Credentials</h4>
                <table class="form-table">
                    <tr>
                        <th scope="row">Client ID</th>
                        <td>
                            <input type="text" name="common_client_id" value="<?php echo esc_attr($settings['common_client_id'] ?? ''); ?>" class="regular-text" />
                            <p class="description">Your Azure App Registration Client ID</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Client Secret</th>
                        <td>
                            <input type="password" name="common_client_secret" value="<?php echo esc_attr($settings['common_client_secret'] ?? ''); ?>" class="regular-text" />
                            <p class="description">Your Azure App Registration Client Secret</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Tenant ID</th>
                        <td>
                            <input type="text" name="common_tenant_id" value="<?php echo esc_attr($settings['common_tenant_id'] ?? 'common'); ?>" class="regular-text" />
                            <p class="description">Your Azure Tenant ID (or 'common' for multi-tenant)</p>
                        </td>
                    </tr>
                    <tr>
                        <td colspan="2">
                            <button type="button" class="button test-credentials" 
                                data-client-id-field="common_client_id" 
                                data-client-secret-field="common_client_secret" 
                                data-tenant-id-field="common_tenant_id">
                                Test Credentials
                            </button>
                            <span class="credentials-status"></span>
                        </td>
                    </tr>
                </table>
            </div>
            <?php endif; ?>
            
            <?php if ($module !== 'main' && !$use_common): ?>
            <div id="<?php echo $module; ?>-credentials">
                <h4><?php echo ucfirst($module); ?> Specific Credentials</h4>
                <table class="form-table">
                    <tr>
                        <th scope="row">Client ID</th>
                        <td>
                            <input type="text" name="<?php echo $module; ?>_client_id" value="<?php echo esc_attr($settings[$module . '_client_id'] ?? ''); ?>" class="regular-text" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Client Secret</th>
                        <td>
                            <input type="password" name="<?php echo $module; ?>_client_secret" value="<?php echo esc_attr($settings[$module . '_client_secret'] ?? ''); ?>" class="regular-text" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Tenant ID</th>
                        <td>
                            <input type="text" name="<?php echo $module; ?>_tenant_id" value="<?php echo esc_attr($settings[$module . '_tenant_id'] ?? 'common'); ?>" class="regular-text" />
                        </td>
                    </tr>
                    <tr>
                        <td colspan="2">
                            <button type="button" class="button test-credentials" 
                                data-client-id-field="<?php echo $module; ?>_client_id" 
                                data-client-secret-field="<?php echo $module; ?>_client_secret" 
                                data-tenant-id-field="<?php echo $module; ?>_tenant_id">
                                Test Credentials
                            </button>
                            <span class="credentials-status"></span>
                        </td>
                    </tr>
                </table>
            </div>
            <?php endif; ?>
        </div>
        <?php
    }
    
    public function ajax_calendar_authorize() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        if (!class_exists('Azure_Calendar_Auth')) {
            wp_send_json_error('Calendar authentication class not found');
        }
        
        try {
            $auth = new Azure_Calendar_Auth();
            $auth_url = $auth->get_authorization_url();
            
            if ($auth_url) {
                wp_send_json_success(array('auth_url' => $auth_url));
            } else {
                wp_send_json_error('Failed to generate authorization URL. Check your credentials.');
            }
        } catch (Exception $e) {
            wp_send_json_error('Authorization failed: ' . $e->getMessage());
        }
    }
    
    public function ajax_test_sso_connection() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        if (!class_exists('Azure_SSO_Auth')) {
            wp_send_json_error('SSO authentication class not found');
        }
        
        try {
            // Get credentials
            $settings = Azure_Settings::get_all_settings();
            $client_id = Azure_Settings::get_setting('use_common_credentials') ? 
                         $settings['common_client_id'] : $settings['sso_client_id'];
            $client_secret = Azure_Settings::get_setting('use_common_credentials') ? 
                             $settings['common_client_secret'] : $settings['sso_client_secret'];
            $tenant_id = Azure_Settings::get_setting('use_common_credentials') ? 
                         $settings['common_tenant_id'] : $settings['sso_tenant_id'];
            
            if (empty($client_id) || empty($client_secret) || empty($tenant_id)) {
                wp_send_json_error('Missing SSO credentials. Please configure them first.');
            }
            
            $auth = new Azure_SSO_Auth();
            $test_result = $auth->test_connection($client_id, $client_secret, $tenant_id);
            
            $response_data = array(
                'message' => $test_result['message'],
                'checks'  => $test_result['checks'] ?? array()
            );
            
            if ($test_result['success']) {
                wp_send_json_success($response_data);
            } else {
                wp_send_json_error($response_data);
            }
        } catch (Exception $e) {
            wp_send_json_error(array('message' => 'SSO test failed: ' . $e->getMessage(), 'checks' => array()));
        }
    }
    
    public function ajax_test_storage_connection() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        if (!class_exists('Azure_Backup_Storage')) {
            wp_send_json_error('Backup storage class not found');
        }
        
        try {
            // Get storage credentials from POST or settings (check both new and old names)
            $storage_account = isset($_POST['storage_account']) 
                ? sanitize_text_field($_POST['storage_account']) 
                : (Azure_Settings::get_setting('backup_storage_account_name') ?: Azure_Settings::get_setting('backup_storage_account'));
            
            $storage_key = isset($_POST['storage_key']) 
                ? sanitize_text_field($_POST['storage_key']) 
                : (Azure_Settings::get_setting('backup_storage_account_key') ?: Azure_Settings::get_setting('backup_storage_key'));
            
            $container_name = isset($_POST['container_name']) 
                ? sanitize_text_field($_POST['container_name']) 
                : (Azure_Settings::get_setting('backup_storage_container_name') ?: Azure_Settings::get_setting('backup_container_name'));
            
            if (empty($storage_account) || empty($storage_key)) {
                wp_send_json_error('Missing storage credentials. Please configure Storage Account Name and Access Key.');
            }
            
            if (empty($container_name)) {
                $container_name = 'wordpress-backups';
            }
            
            $storage = new Azure_Backup_Storage();
            $test_result = $storage->test_connection($storage_account, $storage_key, $container_name);
            
            if ($test_result['success']) {
                wp_send_json_success($test_result['message']);
            } else {
                wp_send_json_error($test_result['message']);
            }
        } catch (Exception $e) {
            wp_send_json_error('Storage test failed: ' . $e->getMessage());
        }
    }
    
    public function ajax_test_calendar_connection() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        if (!class_exists('Azure_Calendar_Auth')) {
            wp_send_json_error('Calendar authentication class not found');
        }
        
        try {
            $auth = new Azure_Calendar_Auth();
            $test_result = $auth->test_connection();
            
            if ($test_result['success']) {
                wp_send_json_success($test_result['message']);
            } else {
                wp_send_json_error($test_result['message']);
            }
        } catch (Exception $e) {
            wp_send_json_error('Calendar test failed: ' . $e->getMessage());
        }
    }
    
    public function ajax_delete_backup() {
        $allowed = class_exists('Azure_Capabilities')
            ? Azure_Capabilities::user_can('delete_pta_backups')
            : current_user_can('manage_options');
        if (!$allowed || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        if (!isset($_POST['backup_id'])) {
            wp_send_json_error('Missing backup ID');
        }
        
        $backup_id = intval($_POST['backup_id']);
        
        if (!class_exists('Azure_Backup_Restore')) {
            wp_send_json_error('Backup restore class not found');
        }
        
        try {
            $restore = new Azure_Backup_Restore();
            $result = $restore->delete_backup($backup_id);
            
            if ($result['success']) {
                wp_send_json_success($result['message']);
            } else {
                wp_send_json_error($result['message']);
            }
        } catch (Exception $e) {
            wp_send_json_error('Delete backup failed: ' . $e->getMessage());
        }
    }
    
    public function ajax_clear_logs() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        try {
            // Use the logger's clear method to clear both file and database logs
            Azure_Logger::clear_logs();
            Azure_Logger::info('Admin: Logs cleared by user ' . get_current_user_id());
            
            wp_send_json_success('Logs cleared successfully');
        } catch (Exception $e) {
            wp_send_json_error('Failed to clear logs: ' . $e->getMessage());
        }
    }
    
    public function ajax_refresh_logs() {
        // Debug: Log that AJAX handler was called
        Azure_Logger::debug('Admin: ajax_refresh_logs called', 'Admin');
        
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            Azure_Logger::error('Admin: ajax_refresh_logs unauthorized access', 'Admin');
            wp_send_json_error('Unauthorized access');
        }
        
        try {
            $level_filter = sanitize_text_field($_POST['level'] ?? '');
            $module_filter = sanitize_text_field($_POST['module'] ?? '');
            
            $log_lines = Azure_Logger::get_formatted_logs(500, $level_filter, $module_filter);
            
            $html = '';
            if (empty($log_lines)) {
                $html = '<div class="log-line info">No logs available yet. Activity will appear here as you use the plugin modules.</div>';
            } else {
                foreach ($log_lines as $line) {
                    if (!trim($line)) continue;
                    
                    // Parse log line and determine level class
                    $level_class = 'info';
                    if (strpos($line, '- ERROR -') !== false) $level_class = 'error';
                    elseif (strpos($line, '- WARNING -') !== false) $level_class = 'warning';
                    elseif (strpos($line, '- DEBUG -') !== false) $level_class = 'debug';
                    
                    // Extract parts for better formatting
                    if (preg_match('/^(\d{2}-\d{2}-\d{4} \d{2}:\d{2}:\d{2}) (\[.*?\]) - (\w+) - (.*)$/', $line, $matches)) {
                        $timestamp = esc_html($matches[1]);
                        $module = esc_html($matches[2]);
                        $level = esc_html($matches[3]);
                        $message = esc_html($matches[4]);
                        $module_clean = strtolower(trim($module, '[]'));
                        
                        $html .= sprintf(
                            '<div class="log-line %s" data-level="%s" data-module="%s">
                                <span class="log-timestamp">%s</span>
                                <span class="log-module module-badge module-%s">%s</span>
                                <span class="log-level level-%s">%s</span>
                                <span class="log-message">%s</span>
                            </div>',
                            $level_class,
                            strtolower($level),
                            $module_clean,
                            $timestamp,
                            $module_clean,
                            $module,
                            strtolower($level),
                            $level,
                            $message
                        );
                    } else {
                        $html .= '<div class="log-line ' . $level_class . '">' . esc_html($line) . '</div>';
                    }
                }
            }
            
            wp_send_json_success(array(
                'html' => $html,
                'count' => count($log_lines)
            ));
        } catch (Exception $e) {
            wp_send_json_error('Failed to refresh logs: ' . $e->getMessage());
        }
    }
    
    public function ajax_download_logs() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        try {
            $log_lines = Azure_Logger::get_formatted_logs(2000); // Get more lines for download
            
            if (empty($log_lines)) {
                wp_send_json_error('No logs available to download');
                return;
            }
            
            $filename = 'azure-plugin-logs-' . date('Y-m-d-H-i-s') . '.txt';
            $content = "PTA Tools Logs - Downloaded on " . date('Y-m-d H:i:s') . "\n";
            $content .= str_repeat("=", 60) . "\n\n";
            $content .= implode("\n", $log_lines);
            
            wp_send_json_success(array(
                'filename' => $filename,
                'content' => $content
            ));
        } catch (Exception $e) {
            wp_send_json_error('Failed to prepare logs for download: ' . $e->getMessage());
        }
    }
    
    public function ajax_export_settings() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        try {
            $settings = Azure_Settings::get_all_settings();
            
            // Remove sensitive data
            unset($settings['common_client_secret']);
            unset($settings['sso_client_secret']);
            unset($settings['backup_client_secret']);
            unset($settings['calendar_client_secret']);
            unset($settings['email_client_secret']);
            unset($settings['backup_storage_key']);
            
            $export_data = array(
                'plugin_version' => AZURE_PLUGIN_VERSION,
                'export_date' => current_time('mysql'),
                'settings' => $settings
            );
            
            Azure_Logger::info('Admin: Settings exported by user ' . get_current_user_id());
            
            wp_send_json_success(json_encode($export_data, JSON_PRETTY_PRINT));
        } catch (Exception $e) {
            wp_send_json_error('Failed to export settings: ' . $e->getMessage());
        }
    }
    
    public function ajax_import_settings() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        try {
            $settings_data = json_decode(stripslashes($_POST['settings_data']), true);
            
            if (!$settings_data || !isset($settings_data['settings'])) {
                wp_send_json_error('Invalid settings file format');
            }
            
            $current_settings = Azure_Settings::get_all_settings();
            $import_settings = $settings_data['settings'];
            
            // Merge settings (keep sensitive data from current settings)
            $final_settings = array_merge($import_settings, array(
                'common_client_secret' => $current_settings['common_client_secret'] ?? '',
                'sso_client_secret' => $current_settings['sso_client_secret'] ?? '',
                'backup_client_secret' => $current_settings['backup_client_secret'] ?? '',
                'calendar_client_secret' => $current_settings['calendar_client_secret'] ?? '',
                'email_client_secret' => $current_settings['email_client_secret'] ?? '',
                'backup_storage_key' => $current_settings['backup_storage_key'] ?? ''
            ));
            
            Azure_Settings::update_settings($final_settings);
            
            Azure_Logger::info('Admin: Settings imported by user ' . get_current_user_id());
            
            wp_send_json_success('Settings imported successfully');
        } catch (Exception $e) {
            wp_send_json_error('Failed to import settings: ' . $e->getMessage());
        }
    }
    
    /**
     * Reset setup wizard for testing
     */
    public function ajax_get_recent_activity() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        try {
            global $wpdb;
            $activity_table = Azure_Database::get_table_name('activity_log');
            
            if (!$activity_table) {
                wp_send_json_success('');
            }
            
            $recent_activity = $wpdb->get_results("SELECT * FROM {$activity_table} ORDER BY created_at DESC LIMIT 20");
            
            $html = '';
            foreach ($recent_activity as $activity) {
                $user_name = 'System';
                if ($activity->user_id) {
                    $user = get_user_by('id', $activity->user_id);
                    $user_name = $user ? $user->display_name : 'User #' . $activity->user_id;
                }
                
                $html .= '<tr>';
                $html .= '<td><span class="module-badge module-' . esc_attr($activity->module) . '">' . esc_html(strtoupper($activity->module)) . '</span></td>';
                $html .= '<td>' . esc_html($activity->action) . '</td>';
                $html .= '<td>';
                if ($activity->object_type) {
                    $html .= esc_html($activity->object_type);
                    if ($activity->object_id) {
                        $html .= ' <code>#' . esc_html($activity->object_id) . '</code>';
                    }
                } else {
                    $html .= '-';
                }
                $html .= '</td>';
                $html .= '<td>' . esc_html($user_name) . '</td>';
                $html .= '<td><span class="status-indicator ' . esc_attr($activity->status) . '">' . esc_html(ucfirst($activity->status)) . '</span></td>';
                $html .= '<td>' . esc_html($activity->created_at) . '</td>';
                $html .= '<td>';
                if ($activity->details) {
                    $html .= '<button type="button" class="button button-small view-details" data-details="' . esc_attr($activity->details) . '">View</button>';
                } else {
                    $html .= '-';
                }
                $html .= '</td>';
                $html .= '</tr>';
            }
            
            wp_send_json_success($html);
        } catch (Exception $e) {
            wp_send_json_error('Failed to get recent activity: ' . $e->getMessage());
        }
    }
    
    // ==========================================
    // Calendar Embed AJAX Handlers
    // ==========================================
    
    public function ajax_save_calendar_embed_email() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        $user_email = sanitize_email($_POST['user_email'] ?? '');
        $mailbox_raw = $_POST['mailbox_emails'] ?? ($_POST['mailboxes'] ?? ($_POST['mailbox_email'] ?? ''));
        if (is_string($mailbox_raw)) {
            $mailbox_raw = wp_unslash($mailbox_raw);
        }
        $mailboxes = class_exists('Azure_Calendar_Connections')
            ? Azure_Calendar_Connections::normalize_mailboxes($mailbox_raw)
            : array_filter(array(sanitize_email((string) $mailbox_raw)));
        
        // The account is no longer needed: calendar reads use the shared
        // sign-in connected on Calendar → Series.
        if (empty($mailboxes)) {
            wp_send_json_error('At least one shared mailbox email is required');
        }
        
        try {
            if (class_exists('Azure_Calendar_Connections')) {
                Azure_Calendar_Connections::save($user_email, $mailboxes);
            } else {
                Azure_Settings::update_settings(array(
                    'calendar_embed_user_email' => $user_email,
                    'calendar_embed_mailbox_email' => $mailboxes[0],
                    'calendar_embed_mailboxes' => $mailboxes,
                ));
            }
            
            // Verify the emails were saved by reading them back
            $saved_user_email = Azure_Settings::get_setting('calendar_embed_user_email', '');
            $saved_mailbox_email = Azure_Settings::get_setting('calendar_embed_mailbox_email', '');
            
            if ($saved_user_email === $user_email && $saved_mailbox_email === $mailboxes[0]) {
                if (class_exists('Azure_Logger')) {
                    try {
                        Azure_Logger::info('Calendar Embed: Settings saved', array(
                            'user_email' => $user_email,
                            'mailboxes' => $mailboxes
                        ));
                    } catch (Exception $e) {
                        // Ignore logging errors
                    }
                }
                wp_send_json_success('Settings saved successfully');
            } else {
                wp_send_json_error('Failed to save settings to database');
            }
        } catch (Exception $e) {
            wp_send_json_error('Failed to save settings: ' . $e->getMessage());
        }
    }
    
    public function ajax_calendar_embed_authorize() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        $user_email = sanitize_email($_POST['user_email'] ?? '');
        
        if (empty($user_email)) {
            wp_send_json_error('Your M365 account email is required');
        }
        
        if (!class_exists('Azure_Calendar_Auth')) {
            wp_send_json_error('Calendar authentication class not found');
        }
        
        try {
            // Check if credentials are configured
            $credentials = Azure_Settings::get_credentials('calendar');
            
            if (empty($credentials['client_id'])) {
                wp_send_json_error('Azure App Registration credentials not configured. Please configure them in Main Settings.');
            }
            
            if (empty($credentials['tenant_id'])) {
                wp_send_json_error('Azure Tenant ID not configured. Please configure it in Main Settings.');
            }
            
            $auth = new Azure_Calendar_Auth();
            // Authenticate as the user (not the shared mailbox)
            $auth_url = $auth->get_authorization_url_for_user($user_email, 'azure-plugin-calendar');
            
            if ($auth_url) {
                wp_send_json_success(array('auth_url' => $auth_url));
            } else {
                wp_send_json_error('Failed to generate authorization URL. Check your credentials in Main Settings.');
            }
        } catch (Exception $e) {
            wp_send_json_error('Authorization failed: ' . $e->getMessage());
        }
    }
    
    public function ajax_calendar_embed_check_auth() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        $email = sanitize_email($_POST['email'] ?? '');
        
        if (empty($email)) {
            wp_send_json_error('Email is required');
        }
        
        if (!class_exists('Azure_Calendar_Auth')) {
            wp_send_json_error('Calendar authentication class not found');
        }
        
        try {
            $auth = new Azure_Calendar_Auth();
            $is_authenticated = $auth->has_valid_user_token($email);
            
            if ($is_authenticated) {
                wp_send_json_success('Authenticated');
            } else {
                wp_send_json_error('Not yet authenticated');
            }
        } catch (Exception $e) {
            wp_send_json_error('Check failed: ' . $e->getMessage());
        }
    }
    
    public function ajax_calendar_embed_revoke() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        $email = sanitize_email($_POST['email'] ?? '');
        
        if (empty($email)) {
            wp_send_json_error('Email is required');
        }
        
        if (!class_exists('Azure_Calendar_Auth')) {
            wp_send_json_error('Calendar authentication class not found');
        }
        
        try {
            $auth = new Azure_Calendar_Auth();
            $auth->revoke_user_tokens($email);
            
            Azure_Logger::info('Calendar Embed: User tokens revoked', array('email' => $email));
            wp_send_json_success('Authorization revoked successfully');
        } catch (Exception $e) {
            wp_send_json_error('Revoke failed: ' . $e->getMessage());
        }
    }
    
    public function ajax_toggle_calendar_embed() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
            $calendar_id = sanitize_text_field($_POST['calendar_id'] ?? '');
        $calendar_name = sanitize_text_field($_POST['calendar_name'] ?? '');
        $mailbox_email = sanitize_email($_POST['mailbox_email'] ?? '');
        $enabled = filter_var($_POST['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (empty($calendar_id)) {
            wp_send_json_error('Calendar ID is required');
        }

        try {
            $settings = Azure_Settings::get_all_settings();
            $enabled_calendars = $settings['calendar_embed_enabled_calendars'] ?? array();
            if (!is_array($enabled_calendars)) {
                $enabled_calendars = array();
            }
            if ($mailbox_email === '' && class_exists('Azure_Calendar_Connections')) {
                $mailbox_email = Azure_Calendar_Connections::primary_mailbox();
            }

            if (class_exists('Azure_Calendar_Connections')) {
                $enabled_calendars = Azure_Calendar_Connections::set_embed_enabled(
                    $enabled_calendars,
                    $mailbox_email,
                    $calendar_id,
                    $enabled
                );
            } elseif ($enabled) {
                if (!in_array($calendar_id, $enabled_calendars, true)) {
                    $enabled_calendars[] = $calendar_id;
                }
            } else {
                $enabled_calendars = array_values(array_diff($enabled_calendars, array($calendar_id)));
            }
            
            Azure_Settings::update_settings(array(
                'calendar_embed_enabled_calendars' => $enabled_calendars
            ));
            
            Azure_Logger::info(
                'Calendar Embed: Calendar ' . ($enabled ? 'enabled' : 'disabled'), 
                array('calendar_id' => $calendar_id, 'calendar_name' => $calendar_name)
            );
            
            wp_send_json_success('Calendar updated successfully');
        } catch (Exception $e) {
            wp_send_json_error('Failed to update calendar: ' . $e->getMessage());
        }
    }
    
    public function ajax_save_calendar_timezone() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        $calendar_id = sanitize_text_field($_POST['calendar_id'] ?? '');
        $timezone = sanitize_text_field($_POST['timezone'] ?? '');
        
        if (empty($calendar_id) || empty($timezone)) {
            wp_send_json_error('Calendar ID and timezone are required');
        }
        
        try {
            Azure_Settings::update_settings(array(
                'calendar_timezone_' . $calendar_id => $timezone
            ));
            
            Azure_Logger::info(
                'Calendar Embed: Timezone saved', 
                array('calendar_id' => $calendar_id, 'timezone' => $timezone)
            );
            
            wp_send_json_success('Timezone saved successfully');
        } catch (Exception $e) {
            wp_send_json_error('Failed to save timezone: ' . $e->getMessage());
        }
    }
    
    public function ajax_calendar_get_events() {
        if (!current_user_can('manage_options') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Unauthorized access');
        }
        
        $calendar_id = sanitize_text_field($_POST['calendar_id'] ?? '');
        $user_email = sanitize_email($_POST['user_email'] ?? '');
        $max_events = intval($_POST['max_events'] ?? 10);
        
        if (empty($calendar_id)) {
            wp_send_json_error('Calendar ID is required');
        }
        
        if (empty($user_email)) {
            wp_send_json_error('User email is required');
        }
        
        try {
            if (!class_exists('Azure_Calendar_GraphAPI')) {
                wp_send_json_error('Calendar API class not found');
            }
            
            $graph_api = new Azure_Calendar_GraphAPI();
            
            // Get events from the calendar
            $start_date = date('Y-m-d\TH:i:s');
            $end_date = date('Y-m-d\TH:i:s', strtotime('+30 days'));
            
            $events = $graph_api->get_calendar_events(
                $calendar_id, 
                $start_date, 
                $end_date, 
                $max_events,
                false, // don't force refresh
                $user_email
            );
            
            if ($events === false) {
                wp_send_json_error('Failed to retrieve events from Microsoft Graph API');
            }
            
            // Format events for display
            // Note: Events are already processed by the GraphAPI class
            $formatted_events = array();
            foreach ($events as $event) {
                $formatted_events[] = array(
                    'title' => $event['title'] ?? 'Untitled Event',
                    'start' => $event['start'] ?? '',
                    'end' => $event['end'] ?? '',
                    'location' => $event['location'] ?? '',
                    'description' => $event['description'] ?? ''
                );
            }
            
            Azure_Logger::info('Calendar Embed: Events retrieved', array(
                'calendar_id' => $calendar_id,
                'user_email' => $user_email,
                'event_count' => count($formatted_events)
            ));
            
            wp_send_json_success($formatted_events);
        } catch (Exception $e) {
            Azure_Logger::error('Calendar Embed: Failed to get events', array(
                'error' => $e->getMessage(),
                'calendar_id' => $calendar_id,
                'user_email' => $user_email
            ));
            wp_send_json_error('Failed to retrieve events: ' . $e->getMessage());
        }
    }
    
    /**
     * AJAX: OneDrive authorization
     */
    public function ajax_onedrive_authorize() {
        check_ajax_referer('azure_plugin_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        if (!class_exists('Azure_OneDrive_Media_Auth')) {
            wp_send_json_error('OneDrive authentication class not found');
        }
        
        try {
            $auth = new Azure_OneDrive_Media_Auth();
            $auth_url = $auth->get_authorization_url();
            
            if ($auth_url) {
                wp_send_json_success(array('auth_url' => $auth_url));
            } else {
                wp_send_json_error('Failed to generate authorization URL');
            }
        } catch (Exception $e) {
            wp_send_json_error('Authorization failed: ' . $e->getMessage());
        }
    }
    
    /**
     * AJAX: Test OneDrive connection
     */
    public function ajax_onedrive_test_connection() {
        check_ajax_referer('azure_plugin_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        if (!class_exists('Azure_OneDrive_Media_Auth')) {
            wp_send_json_error('OneDrive authentication class not found');
        }
        
        try {
            $auth = new Azure_OneDrive_Media_Auth();
            $result = $auth->test_connection();
            
            if ($result['success']) {
                wp_send_json_success($result['message']);
            } else {
                wp_send_json_error($result['message']);
            }
        } catch (Exception $e) {
            wp_send_json_error('Connection test failed: ' . $e->getMessage());
        }
    }
    
    /**
     * AJAX: Sync from OneDrive
     */
    public function ajax_onedrive_sync_from_onedrive() {
        check_ajax_referer('azure_plugin_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        if (!class_exists('Azure_OneDrive_Media_Manager')) {
            wp_send_json_error('OneDrive Media Manager class not found');
        }
        
        try {
            $manager = Azure_OneDrive_Media_Manager::get_instance();
            $result = $manager->sync_from_onedrive();
            
            if ($result['success']) {
                wp_send_json_success(array('message' => $result['message']));
            } else {
                wp_send_json_error($result['message']);
            }
        } catch (Exception $e) {
            wp_send_json_error('Sync failed: ' . $e->getMessage());
        }
    }
    
    /**
     * AJAX: Browse OneDrive folders
     */
    public function ajax_onedrive_browse_folders() {
        check_ajax_referer('azure_plugin_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        if (!class_exists('Azure_OneDrive_Media_GraphAPI')) {
            wp_send_json_error('OneDrive Graph API class not found');
        }
        
        try {
            $path = isset($_POST['path']) ? sanitize_text_field($_POST['path']) : '/';
            $path = trim($path, '/'); // Remove leading/trailing slashes
            
            $graph_api = new Azure_OneDrive_Media_GraphAPI();
            $items = $graph_api->list_folder($path);
            
            if ($items !== false) {
                // Filter to only folders
                $folders = array_filter($items, function($item) {
                    return isset($item['is_folder']) && $item['is_folder'];
                });
                
                // Format for UI
                $formatted_folders = array_map(function($folder) use ($path) {
                    $folder_path = $path ? $path . '/' . $folder['name'] : $folder['name'];
                    return array(
                        'name' => $folder['name'],
                        'path' => '/' . $folder_path . '/'
                    );
                }, array_values($folders));
                
                wp_send_json_success(array('folders' => $formatted_folders));
            } else {
                wp_send_json_error('Failed to retrieve folders');
            }
        } catch (Exception $e) {
            wp_send_json_error('Browse failed: ' . $e->getMessage());
        }
    }
    
    /**
     * AJAX: Create year folders
     */
    public function ajax_onedrive_create_year_folders() {
        check_ajax_referer('azure_plugin_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        if (!class_exists('Azure_OneDrive_Media_GraphAPI')) {
            wp_send_json_error('OneDrive Graph API class not found');
        }
        
        try {
            $graph_api = new Azure_OneDrive_Media_GraphAPI();
            $base_folder = Azure_Settings::get_setting('onedrive_media_base_folder', 'WordPress Media');
            
            $current_year = (int) date('Y');
            $folders_to_create = array();

            // Detect earliest year from existing WordPress uploads
            $upload_dir = wp_upload_dir();
            $upload_base = $upload_dir['basedir'];
            if (is_dir($upload_base)) {
                foreach (scandir($upload_base) as $entry) {
                    if (preg_match('/^(\d{4})$/', $entry) && is_dir($upload_base . '/' . $entry)) {
                        $yr = (int) $entry;
                        if ($yr >= 2010 && $yr <= $current_year) {
                            $folders_to_create[] = (string) $yr;
                        }
                    }
                }
            }

            // Ensure at least the current year exists
            if (!in_array((string) $current_year, $folders_to_create, true)) {
                $folders_to_create[] = (string) $current_year;
            }
            sort($folders_to_create);
            
            $created = array();
            $errors = array();
            
            foreach ($folders_to_create as $folder_name) {
                $result = $graph_api->create_folder($base_folder, $folder_name);
                if ($result) {
                    $created[] = $folder_name;
                } else {
                    $errors[] = $folder_name;
                }
            }
            
            if (count($created) > 0) {
                $message = 'Created ' . count($created) . ' folder(s): ' . implode(', ', $created);
                if (count($errors) > 0) {
                    $message .= '. Failed: ' . implode(', ', $errors);
                }
                wp_send_json_success(array('message' => $message));
            } else {
                wp_send_json_error('Failed to create any folders');
            }
        } catch (Exception $e) {
            wp_send_json_error('Create folders failed: ' . $e->getMessage());
        }
    }
    
    /**
     * AJAX: Resolve SharePoint site URL to Site ID
     */
    public function ajax_resolve_sharepoint_site() {
        check_ajax_referer('azure_plugin_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        if (!class_exists('Azure_OneDrive_Media_Auth')) {
            wp_send_json_error('OneDrive authentication class not found');
        }
        
        $site_url = isset($_POST['site_url']) ? esc_url_raw($_POST['site_url']) : '';
        
        if (empty($site_url)) {
            wp_send_json_error('Site URL is required');
        }
        
        try {
            $auth = new Azure_OneDrive_Media_Auth();
            $access_token = $auth->get_access_token();
            
            if (!$access_token) {
                wp_send_json_error('No access token available. Please authorize first.');
            }
            
            // Parse the site URL to get the hostname and path
            $parsed_url = parse_url($site_url);
            $hostname = $parsed_url['host'] ?? '';
            $path = isset($parsed_url['path']) ? trim($parsed_url['path'], '/') : '';
            
            // Build Graph API URL to get site by URL
            // Format: /sites/{hostname}:/{path}
            if (empty($path)) {
                // Root site
                $api_url = "https://graph.microsoft.com/v1.0/sites/{$hostname}";
            } else {
                $api_url = "https://graph.microsoft.com/v1.0/sites/{$hostname}:/{$path}";
            }
            
            $response = wp_remote_get($api_url, array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ),
                'timeout' => 30
            ));
            
            if (is_wp_error($response)) {
                wp_send_json_error('Failed to connect to SharePoint: ' . $response->get_error_message());
            }
            
            $response_code = wp_remote_retrieve_response_code($response);
            
            if ($response_code === 200) {
                $site_data = json_decode(wp_remote_retrieve_body($response), true);
                wp_send_json_success(array(
                    'site_id' => $site_data['id'],
                    'site_name' => $site_data['displayName'] ?? $site_data['name'] ?? 'SharePoint Site',
                    'site_url' => $site_data['webUrl'] ?? $site_url
                ));
            } else {
                $error_body = wp_remote_retrieve_body($response);
                $error_data = json_decode($error_body, true);
                $error_message = $error_data['error']['message'] ?? 'Unknown error';
                wp_send_json_error('Failed to resolve site (HTTP ' . $response_code . '): ' . $error_message);
            }
        } catch (Exception $e) {
            wp_send_json_error('Error resolving site: ' . $e->getMessage());
        }
    }
    
    /**
     * AJAX: List SharePoint document libraries (drives)
     */
    public function ajax_list_sharepoint_drives() {
        check_ajax_referer('azure_plugin_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        if (!class_exists('Azure_OneDrive_Media_Auth')) {
            wp_send_json_error('OneDrive authentication class not found');
        }
        
        $site_id = isset($_POST['site_id']) ? sanitize_text_field($_POST['site_id']) : '';
        
        if (empty($site_id)) {
            wp_send_json_error('Site ID is required');
        }
        
        try {
            $auth = new Azure_OneDrive_Media_Auth();
            $access_token = $auth->get_access_token();
            
            if (!$access_token) {
                wp_send_json_error('No access token available. Please authorize first.');
            }
            
            // Get all drives for this site
            $api_url = "https://graph.microsoft.com/v1.0/sites/{$site_id}/drives";
            
            $response = wp_remote_get($api_url, array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ),
                'timeout' => 30
            ));
            
            if (is_wp_error($response)) {
                wp_send_json_error('Failed to list document libraries: ' . $response->get_error_message());
            }
            
            $response_code = wp_remote_retrieve_response_code($response);
            
            if ($response_code === 200) {
                $data = json_decode(wp_remote_retrieve_body($response), true);
                $drives = array();
                
                foreach ($data['value'] ?? array() as $drive) {
                    $drives[] = array(
                        'id' => $drive['id'],
                        'name' => $drive['name'],
                        'description' => $drive['description'] ?? '',
                        'type' => $drive['driveType'] ?? 'documentLibrary'
                    );
                }
                
                wp_send_json_success(array('drives' => $drives));
            } else {
                $error_body = wp_remote_retrieve_body($response);
                $error_data = json_decode($error_body, true);
                $error_message = $error_data['error']['message'] ?? 'Unknown error';
                wp_send_json_error('Failed to list drives (HTTP ' . $response_code . '): ' . $error_message);
            }
        } catch (Exception $e) {
            wp_send_json_error('Error listing drives: ' . $e->getMessage());
        }
    }
    
    /**
     * Add dashboard widgets for enabled modules
     */
    public function add_dashboard_widgets() {
        // Only for users who can manage the plugin
        if (!current_user_can('manage_options')) {
            return;
        }
        
        // Microsoft PTA Overview widget (always show)
        wp_add_dashboard_widget(
            'azure_plugin_overview',
            __('PTA Tools Overview', 'azure-plugin'),
            array($this, 'render_overview_widget')
        );
        
        // SSO widget (if enabled)
        if (Azure_Settings::is_module_enabled('sso')) {
            wp_add_dashboard_widget(
                'azure_sso_stats',
                __('SSO Statistics', 'azure-plugin'),
                array($this, 'render_sso_widget')
            );
        }
        
        // PTA Roles widget (if enabled)
        if (Azure_Settings::is_module_enabled('pta')) {
            wp_add_dashboard_widget(
                'azure_pta_stats',
                __('PTA Roles Overview', 'azure-plugin'),
                array($this, 'render_pta_widget')
            );
        }
        
        // Backup widget (if enabled)
        if (Azure_Settings::is_module_enabled('backup')) {
            wp_add_dashboard_widget(
                'azure_backup_stats',
                __('Backup Status', 'azure-plugin'),
                array($this, 'render_backup_widget')
            );
        }
        
        // Calendar Sync widget (if enabled)
        if (Azure_Settings::is_module_enabled('calendar')) {
            wp_add_dashboard_widget(
                'azure_calendar_sync_stats',
                __('Calendar Sync', 'azure-plugin'),
                array($this, 'render_calendar_sync_widget')
            );
        }
        
        // Upcoming events widget (reads from pta_event CPT).
        wp_add_dashboard_widget(
            'azure_pta_events_stats',
            __('Upcoming Events', 'azure-plugin'),
            array($this, 'render_pta_events_widget')
        );

        
        // OneDrive Media widget (if enabled)
        if (Azure_Settings::is_module_enabled('onedrive_media')) {
            wp_add_dashboard_widget(
                'azure_onedrive_media_stats',
                __('OneDrive Media', 'azure-plugin'),
                array($this, 'render_onedrive_media_widget')
            );
        }
        
        // Auction dashboard widget is owned by Azure_Auction_Module
        // (class-auction-module.php → register_dashboard_widget) which
        // renders the Active / Staged / Bids / Total $$ stat grid. The
        // legacy 2-line text widget that used to live here has been
        // removed so the two registrations don't fight each other.
    }
    
    /**
     * Render Overview Widget
     */
    public function render_overview_widget() {
        $settings = Azure_Settings::get_all_settings();
        $enabled_modules = array();
        
        $module_map = array(
            'enable_sso' => array('name' => 'SSO Authentication', 'icon' => 'admin-users'),
            'enable_backup' => array('name' => 'Cloud Backup', 'icon' => 'backup'),
            'enable_calendar' => array('name' => 'Calendar', 'icon' => 'calendar-alt'),
            'enable_email' => array('name' => 'Email', 'icon' => 'email-alt'),
            'enable_pta' => array('name' => 'PTA Roles', 'icon' => 'groups'),
            'enable_newsletter' => array('name' => 'Newsletter', 'icon' => 'megaphone'),
            'enable_onedrive_media' => array('name' => 'OneDrive Media', 'icon' => 'cloud-upload'),
            'enable_auction' => array('name' => 'Auction', 'icon' => 'hammer'),
        );
        
        foreach ($module_map as $key => $info) {
            if (!empty($settings[$key])) {
                $enabled_modules[] = $info;
            }
        }
        ?>
        <style>
            .azure-overview-widget .enabled-modules { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 15px; }
            .azure-overview-widget .module-badge { display: inline-flex; align-items: center; gap: 5px; padding: 5px 10px; background: #f0f6fc; border-radius: 3px; font-size: 12px; line-height: 1.4; }
            .azure-overview-widget .module-badge .dashicons { font-size: 14px; width: 14px; height: 14px; line-height: 14px; color: #0078d4; vertical-align: middle; }
            .azure-overview-widget .quick-links { display: flex; gap: 10px; flex-wrap: wrap; }
        </style>
        <div class="azure-overview-widget">
            <p><strong><?php echo count($enabled_modules); ?></strong> <?php _e('modules enabled', 'azure-plugin'); ?></p>
            
            <div class="enabled-modules">
                <?php foreach ($enabled_modules as $module): ?>
                <span class="module-badge">
                    <span class="dashicons dashicons-<?php echo esc_attr($module['icon']); ?>"></span>
                    <?php echo esc_html($module['name']); ?>
                </span>
                <?php endforeach; ?>
            </div>
            
            <p style="margin-top: 12px; margin-bottom: 4px;"><strong><?php _e('Plugin Dependencies', 'azure-plugin'); ?></strong></p>
            <div class="enabled-modules">
                <?php
                $deps = array(
                    array('WooCommerce', class_exists('WooCommerce'), 'woocommerce'),
                );
                foreach ($deps as $dep):
                    $color = $dep[1] ? '#46b450' : '#dc3232';
                    $icon = $dep[1] ? 'yes-alt' : 'warning';
                    $install_url = admin_url('plugin-install.php?s=' . urlencode($dep[2]) . '&tab=search&type=term');
                ?>
                <?php if (!$dep[1]): ?>
                <a href="<?php echo esc_url($install_url); ?>" class="module-badge" style="background: #fcf0f0; text-decoration: none; color: inherit;">
                    <span class="dashicons dashicons-<?php echo $icon; ?>" style="color: <?php echo $color; ?>;"></span>
                    <?php echo esc_html($dep[0]); ?>
                </a>
                <?php else: ?>
                <span class="module-badge" style="background: #f0f6fc;">
                    <span class="dashicons dashicons-<?php echo $icon; ?>" style="color: <?php echo $color; ?>;"></span>
                    <?php echo esc_html($dep[0]); ?>
                </span>
                <?php endif; ?>
                <?php endforeach; ?>
            </div>

            <div class="quick-links">
                <a href="<?php echo admin_url('admin.php?page=azure-plugin'); ?>" class="button button-primary">
                    <?php _e('Dashboard', 'azure-plugin'); ?>
                </a>
                <a href="<?php echo admin_url('admin.php?page=azure-plugin-system'); ?>" class="button">
                    <?php _e('System Logs', 'azure-plugin'); ?>
                </a>
            </div>
        </div>
        <?php
    }
    
    /**
     * Render SSO Widget
     */
    public function render_sso_widget() {
        global $wpdb;
        $activity_table  = Azure_Database::get_table_name('activity_log');
        $sso_users_table = Azure_Database::get_table_name('sso_users');

        $stats = array(
            'total_users'      => 0,
            'logins_today'     => 0,
            'last_sync'        => null,
            'last_sync_status' => 'unknown',
        );

        // Canonical SSO user count comes from the mapping table
        // (`wp_azure_sso_users`), which is the authoritative record of
        // who has signed in via Microsoft Entra. The old query against
        // `wp_usermeta WHERE meta_key = 'azure_object_id'` always
        // returned 0 because nothing in this codebase ever writes that
        // meta key — the mapping has always lived in the dedicated
        // table. Guard the query so a missing table can't break the
        // widget render.
        if ($sso_users_table) {
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $sso_users_table));
            if ($exists === $sso_users_table) {
                $stats['total_users'] = (int) $wpdb->get_var(
                    "SELECT COUNT(DISTINCT wordpress_user_id) FROM {$sso_users_table}"
                );
            }
        }

        // Logins today + last sync rely on the activity log; if it
        // isn't provisioned they stay at their defaults (0 / null),
        // but the user count above still renders correctly.
        if ($activity_table) {
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $activity_table));
            if ($exists === $activity_table) {
                $stats['logins_today'] = (int) $wpdb->get_var(
                    "SELECT COUNT(*) FROM {$activity_table} WHERE module = 'sso' AND action = 'user_login' AND DATE(created_at) = CURDATE()"
                );

                $last_sync = $wpdb->get_row(
                    "SELECT created_at, status FROM {$activity_table} WHERE module = 'sso' AND action = 'users_synced' ORDER BY created_at DESC LIMIT 1"
                );
                if ($last_sync) {
                    $stats['last_sync']        = $last_sync->created_at;
                    $stats['last_sync_status'] = $last_sync->status;
                }
            }
        }
        ?>
        <style>
            .azure-sso-widget .dashboard-widget-stats { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; margin-bottom: 15px; }
            .azure-sso-widget .stat-card { background: #f9f9f9; padding: 12px; text-align: center; border-radius: 4px; border-left: 3px solid #0078d4; }
            .azure-sso-widget .stat-card .stat-number { font-size: 22px; font-weight: 700; color: #1d2327; }
            .azure-sso-widget .stat-card .stat-label { font-size: 11px; color: #646970; text-transform: uppercase; }
            .azure-sso-widget .stat-card.success { border-left-color: #00a32a; }
            .azure-sso-widget .stat-card.warning { border-left-color: #dba617; }
            .azure-sso-widget .last-sync { font-size: 12px; color: #666; margin-bottom: 10px; }
        </style>
        <div class="azure-sso-widget">
            <div class="dashboard-widget-stats">
                <div class="stat-card">
                    <div class="stat-number"><?php echo number_format($stats['total_users']); ?></div>
                    <div class="stat-label"><?php _e('SSO Users', 'azure-plugin'); ?></div>
                </div>
                <div class="stat-card <?php echo $stats['logins_today'] > 0 ? 'success' : ''; ?>">
                    <div class="stat-number"><?php echo number_format($stats['logins_today']); ?></div>
                    <div class="stat-label"><?php _e('Logins Today', 'azure-plugin'); ?></div>
                </div>
            </div>
            
            <?php if ($stats['last_sync']): ?>
            <p class="last-sync">
                <?php _e('Last Sync:', 'azure-plugin'); ?> 
                <?php echo date('M j, Y g:i A', strtotime($stats['last_sync'])); ?>
                <?php if ($stats['last_sync_status'] === 'success'): ?>
                <span style="color: #00a32a;">✓</span>
                <?php endif; ?>
            </p>
            <?php endif; ?>
            
            <a href="<?php echo admin_url('admin.php?page=azure-plugin-sso'); ?>" class="button">
                <?php _e('Manage SSO', 'azure-plugin'); ?>
            </a>
        </div>
        <?php
    }
    
    /**
     * Render PTA Widget
     */
    public function render_pta_widget() {
        global $wpdb;
        
        $stats = array(
            'departments' => 0,
            'total_roles' => 0,
            'filled_roles' => 0,
            'open_positions' => 0
        );
        
        // Use direct table names (PTA tables use 'pta_' prefix not 'azure_')
        $departments_table = $wpdb->prefix . 'pta_departments';
        $roles_table = $wpdb->prefix . 'pta_roles';
        $assignments_table = $wpdb->prefix . 'pta_role_assignments';
        
        if ($wpdb->get_var("SHOW TABLES LIKE '{$departments_table}'") === $departments_table) {
            $stats['departments'] = $wpdb->get_var("SELECT COUNT(*) FROM {$departments_table}") ?: 0;
        }
        
        if ($wpdb->get_var("SHOW TABLES LIKE '{$roles_table}'") === $roles_table) {
            $stats['total_roles'] = $wpdb->get_var("SELECT COUNT(*) FROM {$roles_table}") ?: 0;
            
            // Get filled count and calculate open positions
            $active_assignments = $wpdb->get_var("SELECT COUNT(*) FROM {$assignments_table} WHERE status = 'active'") ?: 0;
            
            // Calculate total capacity and open positions
            $total_capacity = $wpdb->get_var("SELECT COALESCE(SUM(max_occupants), 0) FROM {$roles_table}") ?: 0;
            $stats['open_positions'] = max(0, $total_capacity - $active_assignments);
            
            // Count roles that have at least one filled position
            $stats['filled_roles'] = $wpdb->get_var(
                "SELECT COUNT(DISTINCT r.id) FROM {$roles_table} r 
                 INNER JOIN {$assignments_table} a ON r.id = a.role_id 
                 WHERE a.status = 'active'"
            ) ?: 0;
        }
        ?>
        <style>
            .azure-pta-widget .dashboard-widget-stats { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; margin-bottom: 15px; }
            .azure-pta-widget .stat-card { background: #f9f9f9; padding: 12px; text-align: center; border-radius: 4px; border-left: 3px solid #0078d4; }
            .azure-pta-widget .stat-card .stat-number { font-size: 22px; font-weight: 700; color: #1d2327; }
            .azure-pta-widget .stat-card .stat-label { font-size: 11px; color: #646970; text-transform: uppercase; }
            .azure-pta-widget .stat-card.success { border-left-color: #00a32a; }
            .azure-pta-widget .stat-card.warning { border-left-color: #dba617; }
        </style>
        <div class="azure-pta-widget">
            <div class="dashboard-widget-stats">
                <div class="stat-card">
                    <div class="stat-number"><?php echo number_format($stats['departments']); ?></div>
                    <div class="stat-label"><?php _e('Departments', 'azure-plugin'); ?></div>
                </div>
                <div class="stat-card">
                    <div class="stat-number"><?php echo number_format($stats['total_roles']); ?></div>
                    <div class="stat-label"><?php _e('Total Roles', 'azure-plugin'); ?></div>
                </div>
                <div class="stat-card success">
                    <div class="stat-number"><?php echo number_format($stats['filled_roles']); ?></div>
                    <div class="stat-label"><?php _e('Filled Roles', 'azure-plugin'); ?></div>
                </div>
                <div class="stat-card <?php echo $stats['open_positions'] > 0 ? 'warning' : 'success'; ?>">
                    <div class="stat-number"><?php echo number_format($stats['open_positions']); ?></div>
                    <div class="stat-label"><?php _e('Open Positions', 'azure-plugin'); ?></div>
                </div>
            </div>
            
            <a href="<?php echo admin_url('admin.php?page=azure-plugin-pta'); ?>" class="button">
                <?php _e('Manage Roles', 'azure-plugin'); ?>
            </a>
        </div>
        <?php
    }
    
    /**
     * Render Backup Widget
     */
    public function render_backup_widget() {
        $stats = class_exists('Azure_Backup')
            ? Azure_Backup::dashboard_stats()
            : array('last_backup' => null, 'last_backup_status' => 'unknown', 'backups_this_month' => 0, 'next_backup' => null, 'schedule_enabled' => false);
        ?>
        <style>
            .azure-backup-widget .backup-status { display: flex; align-items: center; gap: 10px; margin-bottom: 15px; padding: 12px; background: #f9f9f9; border-radius: 4px; }
            .azure-backup-widget .backup-status.success { border-left: 3px solid #00a32a; }
            .azure-backup-widget .backup-status.error { border-left: 3px solid #d63638; }
            .azure-backup-widget .backup-status .dashicons { font-size: 24px; width: 24px; height: 24px; }
            .azure-backup-widget .backup-status.success .dashicons { color: #00a32a; }
            .azure-backup-widget .backup-status.error .dashicons { color: #d63638; }
            .azure-backup-widget .backup-info { flex: 1; }
            .azure-backup-widget .backup-info strong { display: block; }
            .azure-backup-widget .backup-info span { font-size: 12px; color: #666; }
            .azure-backup-widget .backup-actions { display: flex; gap: 10px; }
        </style>
        <div class="azure-backup-widget">
            <div class="backup-status <?php echo esc_attr($stats['last_backup_status']); ?>">
                <span class="dashicons dashicons-<?php echo $stats['last_backup_status'] === 'success' ? 'yes-alt' : 'warning'; ?>"></span>
                <div class="backup-info">
                    <?php if ($stats['last_backup']): ?>
                    <strong><?php echo $stats['last_backup_status'] === 'error' ? esc_html__('Latest backup failed', 'azure-plugin') : esc_html__('Last Backup', 'azure-plugin'); ?></strong>
                    <span><?php echo esc_html(($stats['last_backup_status'] === 'error' ? __('Last good backup: ', 'azure-plugin') : '') . get_date_from_gmt($stats['last_backup'], 'M j, Y g:i A')); ?></span>
                    <?php else: ?>
                    <strong><?php _e('No backups yet', 'azure-plugin'); ?></strong>
                    <span><?php _e('Run your first backup', 'azure-plugin'); ?></span>
                    <?php endif; ?>
                </div>
            </div>
            
            <p style="margin-bottom: 6px;">
                <strong><?php echo (int) $stats['backups_this_month']; ?></strong> <?php _e('backups this month', 'azure-plugin'); ?>
            </p>
            <p style="margin-bottom: 15px; color: #646970;">
                <?php
                if ($stats['next_backup']) {
                    echo esc_html(sprintf(__('Next automatic backup: %s', 'azure-plugin'), wp_date('M j, Y g:i A', $stats['next_backup'])));
                } elseif ($stats['schedule_enabled']) {
                    esc_html_e('Automatic backups are on but not scheduled yet.', 'azure-plugin');
                } else {
                    esc_html_e('Automatic backups are off.', 'azure-plugin');
                }
                ?>
            </p>
            
            <div class="backup-actions">
                <a href="<?php echo admin_url('admin.php?page=azure-plugin-backup'); ?>" class="button button-primary">
                    <?php _e('Run Backup', 'azure-plugin'); ?>
                </a>
                <a href="<?php echo admin_url('admin.php?page=azure-plugin-backup'); ?>" class="button">
                    <?php _e('Settings', 'azure-plugin'); ?>
                </a>
            </div>
        </div>
        <?php
    }
    
    /**
     * Render Calendar Sync Widget
     */
    public function render_calendar_sync_widget() {
        global $wpdb;
        
        $stats = array(
            'mappings_count' => 0,
            'events_synced' => 0,
            'last_sync' => null,
            'sync_errors' => 0
        );
        
        // Get calendar mappings (was wp_azure_tec_calendar_mappings, renamed
        // to wp_azure_calendar_mappings in the v3.97 TEC retirement migration).
        $mappings_table = Azure_Database::get_table_name('calendar_mappings');
        if ($mappings_table && $wpdb->get_var("SHOW TABLES LIKE '{$mappings_table}'") === $mappings_table) {
            $stats['mappings_count'] = $wpdb->get_var("SELECT COUNT(*) FROM {$mappings_table} WHERE sync_enabled = 1") ?: 0;
            $last_sync = $wpdb->get_var("SELECT MAX(last_sync) FROM {$mappings_table} WHERE sync_enabled = 1");
            $stats['last_sync'] = $last_sync;
        }

        // Count pta_event posts with an Outlook source ID (i.e. Calendar Sync pulled them in).
        $stats['events_synced'] = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
             WHERE p.post_type = 'pta_event'
             AND p.post_status = 'publish'
             AND pm.meta_key = '_outlook_event_id'
             AND pm.meta_value IS NOT NULL
             AND pm.meta_value != ''"
        );
        ?>
        <style>
            .azure-calendar-sync-widget .dashboard-widget-stats { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; margin-bottom: 15px; }
            .azure-calendar-sync-widget .stat-card { background: #f9f9f9; padding: 12px; text-align: center; border-radius: 4px; border-left: 3px solid #0078d4; }
            .azure-calendar-sync-widget .stat-card .stat-number { font-size: 22px; font-weight: 700; color: #1d2327; }
            .azure-calendar-sync-widget .stat-card .stat-label { font-size: 11px; color: #646970; text-transform: uppercase; }
            .azure-calendar-sync-widget .stat-card.success { border-left-color: #00a32a; }
            .azure-calendar-sync-widget .last-sync { font-size: 12px; color: #666; margin-bottom: 10px; }
        </style>
        <div class="azure-calendar-sync-widget">
            <div class="dashboard-widget-stats">
                <div class="stat-card">
                    <div class="stat-number"><?php echo number_format($stats['mappings_count']); ?></div>
                    <div class="stat-label"><?php _e('Active Mappings', 'azure-plugin'); ?></div>
                </div>
                <div class="stat-card success">
                    <div class="stat-number"><?php echo number_format($stats['events_synced']); ?></div>
                    <div class="stat-label"><?php _e('Events Synced', 'azure-plugin'); ?></div>
                </div>
            </div>
            
            <?php if ($stats['last_sync']): ?>
            <p class="last-sync">
                <?php _e('Last Sync:', 'azure-plugin'); ?> 
                <?php echo date('M j, Y g:i A', strtotime($stats['last_sync'])); ?>
            </p>
            <?php endif; ?>
            
            <?php if (current_user_can('manage_options')): ?>
            <div class="azure-calendar-sync-now" style="margin:0 0 12px;">
                <button type="button" class="button" id="azure-dash-calendar-sync" style="background:#d63638;border-color:#d63638;color:#fff;">
                    <?php esc_html_e('Sync now', 'azure-plugin'); ?>
                </button>
                <p class="description" style="margin:4px 0 0;font-size:11px;color:#b32d2e;"><?php esc_html_e('This will slow the site', 'azure-plugin'); ?></p>
                <p id="azure-dash-calendar-sync-result" style="margin:6px 0 0;font-size:12px;"></p>
            </div>
            <script>
            jQuery(function ($) {
                $('#azure-dash-calendar-sync').on('click', function () {
                    var $btn = $(this);
                    var $out = $('#azure-dash-calendar-sync-result');
                    $btn.prop('disabled', true).text('<?php echo esc_js(__('Syncing…', 'azure-plugin')); ?>');
                    $out.text('');
                    $.post(ajaxurl, {
                        action: 'azure_calendar_manual_sync',
                        nonce: '<?php echo esc_js(wp_create_nonce('azure_plugin_nonce')); ?>'
                    }).done(function (res) {
                        if (res && res.success) {
                            var d = res.data || {};
                            $out.css('color', '#1d2327').text(
                                '<?php echo esc_js(__('Synced', 'azure-plugin')); ?> ' + (d.total_events_synced || 0) +
                                ' <?php echo esc_js(__('events across', 'azure-plugin')); ?> ' + (d.calendars_synced || 0) +
                                ' <?php echo esc_js(__('calendars.', 'azure-plugin')); ?>' +
                                (d.total_events_deleted ? ' <?php echo esc_js(__('Removed', 'azure-plugin')); ?> ' + d.total_events_deleted + '.' : '') +
                                (d.total_errors ? ' <?php echo esc_js(__('Errors:', 'azure-plugin')); ?> ' + d.total_errors + '.' : '')
                            );
                        } else {
                            $out.css('color', '#b32d2e').text((res && res.data) ? res.data : '<?php echo esc_js(__('Sync failed.', 'azure-plugin')); ?>');
                        }
                    }).fail(function () {
                        $out.css('color', '#b32d2e').text('<?php echo esc_js(__('Sync request failed. It may still be running; check again in a few minutes.', 'azure-plugin')); ?>');
                    }).always(function () {
                        $btn.prop('disabled', false).text('<?php echo esc_js(__('Sync now', 'azure-plugin')); ?>');
                    });
                });
            });
            </script>
            <?php endif; ?>

            <a href="<?php echo admin_url('admin.php?page=azure-plugin-calendar&tab=sync'); ?>" class="button">
                <?php _e('Manage Calendar Sync', 'azure-plugin'); ?>
            </a>
        </div>
        <?php
    }
    
    /**
     * Render Upcoming Events Widget (reads from pta_event CPT).
     */
    public function render_pta_events_widget() {
        global $wpdb;

        $count_in_range = function ($start_sql, $end_sql) use ($wpdb) {
            return (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
                 WHERE p.post_type = 'pta_event'
                 AND p.post_status = 'publish'
                 AND pm.meta_key = '_EventStartDate'
                 AND pm.meta_value BETWEEN %s AND %s",
                $start_sql,
                $end_sql
            ));
        };

        $today = new DateTime('today', wp_timezone());
        if (class_exists('Azure_Upcoming_Module')) {
            list($this_start, $this_end) = Azure_Upcoming_Module::compute_week_boundaries('sunday', 0, $today);
            list($next_start, $next_end) = Azure_Upcoming_Module::compute_week_boundaries('sunday', 1, $today);
        } else {
            $this_start = clone $today;
            $this_start->modify('-' . (int) $today->format('w') . ' days');
            $this_start->setTime(0, 0, 0);
            $this_end = clone $this_start;
            $this_end->modify('+6 days');
            $this_end->setTime(23, 59, 59);
            $next_start = clone $this_start;
            $next_start->modify('+7 days');
            $next_end = clone $this_end;
            $next_end->modify('+7 days');
        }

        $stats = array(
            'this_week'      => $count_in_range($this_start->format('Y-m-d H:i:s'), $this_end->format('Y-m-d H:i:s')),
            'next_week'      => $count_in_range($next_start->format('Y-m-d H:i:s'), $next_end->format('Y-m-d H:i:s')),
            'total_upcoming' => $count_in_range(date('Y-m-d 00:00:00'), date('Y-m-d 23:59:59', strtotime('+30 days'))),
        );
        ?>
        <style>
            .azure-pta-events-widget .dashboard-widget-stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-bottom: 15px; }
            .azure-pta-events-widget .stat-card { background: #f9f9f9; padding: 12px; text-align: center; border-radius: 4px; border-left: 3px solid #0078d4; }
            .azure-pta-events-widget .stat-card .stat-number { font-size: 22px; font-weight: 700; color: #1d2327; }
            .azure-pta-events-widget .stat-card .stat-label { font-size: 11px; color: #646970; text-transform: uppercase; }
            .azure-pta-events-widget .stat-card.primary { border-left-color: #0078d4; }
            .azure-pta-events-widget .stat-card.info { border-left-color: #72aee6; }
        </style>
        <div class="azure-pta-events-widget">
            <div class="dashboard-widget-stats">
                <div class="stat-card primary">
                    <div class="stat-number"><?php echo number_format($stats['this_week']); ?></div>
                    <div class="stat-label"><?php _e('This Week', 'azure-plugin'); ?></div>
                </div>
                <div class="stat-card info">
                    <div class="stat-number"><?php echo number_format($stats['next_week']); ?></div>
                    <div class="stat-label"><?php _e('Next Week', 'azure-plugin'); ?></div>
                </div>
                <div class="stat-card">
                    <div class="stat-number"><?php echo number_format($stats['total_upcoming']); ?></div>
                    <div class="stat-label"><?php _e('Next 30 Days', 'azure-plugin'); ?></div>
                </div>
            </div>

            <a href="<?php echo admin_url('edit.php?post_type=pta_event'); ?>" class="button">
                <?php _e('View Events', 'azure-plugin'); ?>
            </a>
        </div>
        <?php
    }
    
    /**
     * Render OneDrive Media Widget
     */
    public function render_onedrive_media_widget() {
        global $wpdb;
        
        $stats = array(
            'backed_up' => 0,
            'library_total' => 0,
            'awaiting' => 0,
            'last_sync' => null,
            'total_size' => 0
        );

        $stats['library_total'] = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'"
        );

        $files_table = Azure_Database::get_table_name('onedrive_files');
        if ($files_table && $wpdb->get_var("SHOW TABLES LIKE '{$files_table}'") === $files_table) {
            $stats['backed_up'] = (int) $wpdb->get_var(
                "SELECT COUNT(DISTINCT attachment_id) FROM {$files_table}
                  WHERE attachment_id IS NOT NULL AND sync_status = 'synced'"
            );

            $stats['last_sync'] = $wpdb->get_var("SELECT MAX(updated_at) FROM {$files_table}");

            $total_bytes = $wpdb->get_var("SELECT SUM(file_size) FROM {$files_table}") ?: 0;
            $stats['total_size'] = size_format($total_bytes);
        }

        $stats['awaiting'] = max(0, $stats['library_total'] - $stats['backed_up']);
        ?>
        <style>
            .azure-onedrive-media-widget .dashboard-widget-stats { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; margin-bottom: 15px; }
            .azure-onedrive-media-widget .stat-card { background: #f9f9f9; padding: 12px; text-align: center; border-radius: 4px; border-left: 3px solid #0078d4; }
            .azure-onedrive-media-widget .stat-card .stat-number { font-size: 22px; font-weight: 700; color: #1d2327; }
            .azure-onedrive-media-widget .stat-card .stat-label { font-size: 11px; color: #646970; text-transform: uppercase; }
            .azure-onedrive-media-widget .stat-card.success { border-left-color: #00a32a; }
            .azure-onedrive-media-widget .last-sync { font-size: 12px; color: #666; margin-bottom: 10px; }
        </style>
        <div class="azure-onedrive-media-widget">
            <div class="dashboard-widget-stats">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo number_format($stats['backed_up']); ?> / <?php echo number_format($stats['library_total']); ?></div>
                    <div class="stat-label"><?php _e('Backed Up', 'azure-plugin'); ?></div>
                </div>
                <div class="stat-card">
                    <div class="stat-number"><?php echo number_format($stats['awaiting']); ?></div>
                    <div class="stat-label"><?php _e('Awaiting Backup', 'azure-plugin'); ?></div>
                </div>
            </div>
            
            <?php if ($stats['last_sync']): ?>
            <p class="last-sync">
                <?php _e('Last Backup:', 'azure-plugin'); ?> 
                <?php echo date('M j, Y g:i A', strtotime($stats['last_sync'])); ?>
                <?php if ($stats['total_size']): ?>
                <br><?php _e('Total Size:', 'azure-plugin'); ?> <?php echo $stats['total_size']; ?>
                <?php endif; ?>
            </p>
            <?php else: ?>
            <p class="last-sync"><?php _e('No files synced yet', 'azure-plugin'); ?></p>
            <?php endif; ?>
            
            <a href="<?php echo admin_url('admin.php?page=azure-plugin-onedrive-media'); ?>" class="button">
                <?php _e('Manage OneDrive Media', 'azure-plugin'); ?>
            </a>
        </div>
        <?php
    }
    
    // render_auction_widget() removed in v3.101 — superseded by
    // Azure_Auction_Module::render_dashboard_widget() in
    // class-auction-module.php (Active / Staged / Bids / Total $$ stat grid).

    /**
     * AJAX: Clear the entire WordPress media library in batches.
     * Removes attachment posts, postmeta, local files, and OneDrive mappings.
     * Does NOT delete files from SharePoint/OneDrive.
     */
    public function ajax_save_org_settings() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
            return;
        }
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Invalid nonce');
            return;
        }

        $fields = array('org_domain', 'org_name', 'org_team_name', 'org_admin_email');
        foreach ($fields as $field) {
            if (isset($_POST[$field])) {
                Azure_Settings::update_setting($field, sanitize_text_field($_POST[$field]));
            }
        }

        wp_send_json_success(array('message' => 'Organization settings saved.'));
    }

    public function ajax_run_cron_now() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
            return;
        }
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Invalid nonce');
            return;
        }

        $hook = sanitize_text_field($_POST['hook'] ?? '');
        if (empty($hook)) {
            wp_send_json_error('No hook specified');
            return;
        }

        $allowed_hooks = array(
            'azure_backup_scheduled', 'azure_backup_cleanup',
            'azure_sso_scheduled_sync', 'onedrive_media_auto_sync',
            'pta_sync_o365_groups_scheduled', 'pta_sync_group_memberships_scheduled',
            'pta_process_sync_queue', 'pta_daily_cleanup',
            'azure_process_email_queue', 'azure_mail_token_refresh',
            'azure_calendar_token_refresh',
            'azure_newsletter_process_queue', 'azure_newsletter_check_bounces',
            'azure_newsletter_weekly_validation', 'azure_newsletter_sync_mailgun_stats',
            'azure_tickets_cleanup_reservations',
        );

        if (!in_array($hook, $allowed_hooks)) {
            wp_send_json_error('Hook not allowed');
            return;
        }

        do_action($hook);
        wp_send_json_success(array('message' => 'Job executed: ' . $hook));
    }

    public function ajax_regen_diag_key() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
            return;
        }
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Invalid nonce');
            return;
        }
        $key = Azure_Diagnostics_API::regenerate_api_key();
        wp_send_json_success(array('key' => $key));
    }

    public function ajax_clear_media_library() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
            return;
        }
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_send_json_error('Invalid nonce');
            return;
        }

        @set_time_limit(120);

        global $wpdb;
        $batch = 100;

        // Temporarily unhook OneDrive delete so we don't remove files from SharePoint
        if (class_exists('Azure_OneDrive_Media_Manager')) {
            $manager = Azure_OneDrive_Media_Manager::get_instance();
            if ($manager) {
                remove_action('delete_attachment', array($manager, 'handle_delete_attachment'), 10);
            }
        }

        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' ORDER BY ID ASC LIMIT %d",
            $batch
        ));

        if (empty($ids)) {
            // All attachments gone — also truncate OneDrive mapping table
            $onedrive_table = Azure_Database::get_table_name('onedrive_files');
            $wpdb->query("TRUNCATE TABLE {$onedrive_table}");

            Azure_Logger::info('Clear Media Library: Complete — all attachments and mappings removed.');
            wp_send_json_success(array(
                'done'    => true,
                'deleted' => 0,
                'message' => 'Media library cleared. OneDrive mappings truncated.',
            ));
            return;
        }

        $deleted = 0;
        foreach ($ids as $id) {
            wp_delete_attachment((int) $id, true);
            $deleted++;
        }

        $remaining = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'");

        // Re-hook OneDrive delete
        if (isset($manager) && $manager) {
            add_action('delete_attachment', array($manager, 'handle_delete_attachment'), 10, 1);
        }

        wp_send_json_success(array(
            'done'      => false,
            'deleted'   => $deleted,
            'remaining' => $remaining,
            'message'   => "Deleted {$deleted} attachments... {$remaining} remaining.",
        ));
    }

    public function ajax_sync_prod_to_staging_db() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'azure-plugin'));
        }
        if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'azure_plugin_nonce')) {
            wp_send_json_error(__('Invalid nonce', 'azure-plugin'));
        }

        require_once AZURE_PLUGIN_PATH . 'includes/class-platform-sync.php';
        $result = Azure_Platform_Sync::sync_prod_db_to_staging();

        if (empty($result['success'])) {
            wp_send_json_error($result['message'] ?? __('Sync failed.', 'azure-plugin'));
        }

        wp_send_json_success(array(
            'message' => $result['message'],
            'details' => $result['details'] ?? array(),
        ));
    }

    /**
     * Flush Redis / WordPress object cache (System → Critical).
     */
    public function ajax_burst_redis_cache() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'azure-plugin'));
        }
        if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'azure_plugin_nonce')) {
            wp_send_json_error(__('Invalid nonce', 'azure-plugin'));
        }

        require_once AZURE_PLUGIN_PATH . 'includes/class-platform-sync.php';
        $result = Azure_Platform_Sync::burst_redis_cache();

        if (empty($result['success'])) {
            wp_send_json_error($result['message'] ?? __('Redis flush failed.', 'azure-plugin'));
        }

        wp_send_json_success(array('message' => $result['message']));
    }

    /**
     * Flush W3 Total Cache layers (System → Critical).
     */
    public function ajax_burst_w3tc_cache() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'azure-plugin'));
        }
        if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'azure_plugin_nonce')) {
            wp_send_json_error(__('Invalid nonce', 'azure-plugin'));
        }

        require_once AZURE_PLUGIN_PATH . 'includes/class-platform-sync.php';
        $result = Azure_Platform_Sync::burst_w3tc_cache();

        if (empty($result['success'])) {
            wp_send_json_error($result['message'] ?? __('W3TC flush failed.', 'azure-plugin'));
        }

        wp_send_json_success(array(
            'message' => $result['message'],
            'details' => $result['details'] ?? array(),
        ));
    }

    /**
     * Purge Azure Front Door edge cache (System → Critical).
     */
    public function ajax_burst_afd_cache() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Unauthorized', 'azure-plugin'));
        }
        if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'azure_plugin_nonce')) {
            wp_send_json_error(__('Invalid nonce', 'azure-plugin'));
        }

        require_once AZURE_PLUGIN_PATH . 'includes/class-platform-sync.php';
        $result = Azure_Platform_Sync::burst_afd_cache();

        if (empty($result['success'])) {
            wp_send_json_error($result['message'] ?? __('Front Door purge failed.', 'azure-plugin'));
        }

        wp_send_json_success(array(
            'message' => $result['message'],
            'details' => $result['details'] ?? array(),
        ));
    }
}