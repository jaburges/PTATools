<?php
/** Request-local PTA duties. Never copy a person's WordPress roles to another occupant. */
defined('ABSPATH') || exit;
require_once __DIR__ . '/class-pta-roster-access.php';

final class Azure_PTA_Access {
    const OPTION = 'pta_assignment_policy_v1';
    const WORKSPACE = 'pta_workspace';

    // Task => [sidebar destination, label, departments, positions]. Names are
    // used only during initial installation. Subsequent decisions use IDs.
    const TASKS = array(
        'pta_calendar_view' => ['calendar', 'View events and print calendars', ['board','communications','events','volunteers','during','after','arts','ways'], ['calendar']],
        'pta_calendar_embed' => ['calendar', 'Embed and share', ['communications'], ['calendar']],
        'pta_create_calendar_series' => ['calendar', 'Create series', ['events','during','after','arts'], ['calendar','vp_after']],
        'pta_manage_calendar_series' => ['calendar', 'Manage series and resolve Outlook changes', [], ['vp_events','calendar']],
        'pta_volunteer_assigned' => ['volunteer', 'Manage assigned sheets', ['events','volunteers','during','after','arts'], ['vp_after']],
        'pta_volunteer_all' => ['volunteer', 'Coordinate all sheets', [], ['vp_volunteers']],
        'pta_rsvp_assigned' => ['rsvp', 'Manage assigned events', ['events','arts','after'], ['vp_after']],
        'pta_rsvp_export' => ['rsvp', 'Export attendance', [], ['vp_events']],
        'pta_ticket_scan' => ['tickets', 'Scan assigned events', [], ['scanner','vp_events','carnival','theater','talent']],
        'pta_ticket_seats' => ['tickets', 'Assign seats', [], ['vp_events','vp_arts']],
        'pta_newsletter_draft' => ['newsletter', 'Create and edit drafts', ['communications'], []],
        'pta_newsletter_templates' => ['newsletter', 'Templates and statistics', [], ['newsletter','vp_communications']],
        'pta_newsletter_send' => ['newsletter', 'Send and schedule', [], ['newsletter','vp_communications']],
        'pta_newsletter_audience' => ['newsletter', 'Manage audiences and unsubscribes', [], ['vp_communications']],
        'pta_forms_design' => ['forms', 'Design forms', ['events','volunteers','communications','after'], ['vp_after']],
        'pta_forms_responses' => ['forms', 'Review assigned responses', [], ['vp_events','vp_volunteers','vp_after']],
        'pta_message_templates' => ['emails', 'Edit shared messages', [], ['vp_communications']],
        'pta_notifications_draft' => ['notifications', 'Compose drafts', ['communications'], []],
        'pta_notifications_send' => ['notifications', 'Send and schedule', [], ['vp_communications']],
        'pta_directory_view' => ['pta', 'Read officer directory', ['board'], ['rooms']],
        'pta_assignment_propose' => ['pta', 'Propose assignment changes', [], ['president','executive','secretary']],
        'pta_membership_review' => ['membership', 'Review roster and reconcile', [], ['treasurer','membership']],
        'pta_membership_export' => ['membership', 'Export member data', [], ['treasurer']],
        'pta_auction_display' => ['selling', 'Run event display', ['ways'], []],
        'pta_auction_manage' => ['selling', 'Manage bidding and winners', [], ['vp_ways']],
        'pta_classes_assigned' => ['selling-classes', 'Manage assigned classes', [], ['vp_during','vp_after','vp_arts']],
        'pta_classes_reconcile' => ['selling-classes', 'Reconcile payments', [], ['treasurer']],
        'pta_donations_board' => ['selling-donations', 'Public fundraising board', ['ways'], []],
        'pta_donations_campaign' => ['selling-donations', 'Manage campaigns', [], ['giving','vp_ways']],
        'pta_donations_reconcile' => ['selling-donations', 'Reconcile contributions', [], ['treasurer']],
        'pta_reports_totals' => ['selling-reports', 'Fundraising totals', [], ['vp_ways','president','ways_treasurer','treasurer']],
        'pta_reports_orders' => ['selling-reports', 'Order details and exports', [], ['treasurer']],
        'pta_order_review' => ['selling-reports', 'Order reconciliation', [], ['treasurer']],
    );

    const DEPARTMENTS = array(
        'board' => ['Board of Directors','Exec Board'],
        'communications' => ['Communications'],
        'events' => ['Events'],
        'volunteers' => ['Volunteers'],
        'during' => ['Enrichment - During School'],
        'after' => ['Enrichment - Before and After School','Enrichment - After School'],
        'arts' => ['Enrichment - Performing Arts'],
        'ways' => ['Ways and Means'],
    );

    // Match the home department too: a Ways and Means Treasurer is not
    // automatically the officer responsible for all financial records.
    const POSITIONS = array(
        'board' => [
            'president'=>['President'], 'executive'=>['Executive VP','Executive Vice President','VP Board of Directors'],
            'secretary'=>['Secretary'], 'treasurer'=>['Treasurer'],
            'vp_communications'=>['VP Communications','VP Communications and Technology'],
            'vp_events'=>['VP Events','VP Community Events'], 'vp_volunteers'=>['VP Volunteers'],
            'vp_ways'=>['VP Ways and Means'], 'vp_arts'=>['VP Performing Arts','VP Enrichment - Performing Arts'],
            'vp_after'=>['VP Enrichment - After School','VP Enrichment - Before and After School'],
            'vp_during'=>['VP Enrichment - During School'],
        ],
        'communications' => ['newsletter'=>['Newsletter'], 'calendar'=>['Calendar Coordinator','Online Calendar Manager']],
        'events' => ['carnival'=>['Fall Carnival'],'scanner'=>['Check-in volunteer']],
        'volunteers' => ['rooms'=>['Room Parent Liaison']],
        'arts' => ['talent'=>['Talent Show'],'theater'=>['Theater','Theater Program']],
        'ways' => ['giving'=>['Annual Giving Campaign'],'ways_treasurer'=>['Treasurer'],'membership'=>['Membership']],
    );

    const PAGES = array(
        'calendar'=>'Calendar', 'volunteer'=>'Volunteer Sign-ups', 'rsvp'=>'RSVP', 'tickets'=>'Tickets',
        'newsletter'=>'Newsletters', 'forms'=>'Forms', 'emails'=>'Message Templates', 'notifications'=>'Notifications',
        'pta'=>'PTA Roles', 'membership'=>'Membership', 'selling'=>'Auction', 'selling-classes'=>'Classes',
        'selling-donations'=>'Donations', 'selling-reports'=>'Reports',
    );
    const MODULES = array(
        'calendar'=>'calendar', 'volunteer'=>'volunteer', 'rsvp'=>'rsvp', 'tickets'=>'tickets',
        // Message templates work with native wp_mail too; enable_email only
        // controls the Azure delivery provider.
        'newsletter'=>'newsletter', 'forms'=>'forms', 'notifications'=>'home_screen', 'pta'=>'pta',
        'selling'=>'auction', 'selling-classes'=>'classes', 'selling-donations'=>'donations',
    );
    const SPECIALISTS = array(
        'scan_tickets'=>['tickets'],
        'manage_pta_finance'=>['membership','selling-donations'],
        'manage_woocommerce'=>['tickets','selling','selling-classes','selling-donations','selling-reports'],
    );
    const RECORDS = [
        'pta_volunteer_assigned'=>['event','sheet'],
        'pta_rsvp_assigned'=>['event'],
        'pta_ticket_scan'=>['event'],
        'pta_ticket_seats'=>['event'],
        'pta_classes_assigned'=>['class'],
        'pta_forms_responses'=>['form'],
    ];

    private static $resolved = [];
    private static $catalog;

    public static function register() {
        add_filter('user_has_cap', [self::class,'filter_caps'], 20, 4);
        add_filter('woocommerce_prevent_admin_access', [self::class,'allow_workspace']);
        add_filter('pta_event_user_assigned', [self::class,'event_scope'], 10, 4);
        add_filter('pta_volunteer_sheet_user_assigned', [self::class,'sheet_scope'], 10, 3);
        add_action('pta_assignments_changed', [self::class,'flush']);
        add_action('switch_blog', [self::class,'flush']);
        add_action('update_option_' . self::OPTION, [self::class,'flush']);
        add_action('admin_post_pta_assignment_policy', [self::class,'save']);
    }

    public static function allow_workspace($prevent) {
        return $prevent && !current_user_can(self::WORKSPACE);
    }

    public static function event_scope($assigned, $event, $user_id, $task) {
        return $assigned || self::assigned_record($user_id, $task, 'event', $event);
    }

    public static function sheet_scope($assigned, $sheet, $user_id) {
        return $assigned || self::assigned_record($user_id, 'pta_volunteer_assigned', 'sheet', $sheet);
    }

    // The caller also checks the task and the underlying record's validity.
    // A scope must come from the same rule as the task, not another duty.
    public static function assigned_record($user_id, $task, $type, $id) {
        if (!in_array($type, self::RECORDS[$task] ?? [], true) || (int) $id < 1) {
            return false;
        }
        foreach (self::sources($user_id) as $entry) {
            if (in_array($task, $entry['tasks'], true)
                && in_array((int) $id, $entry['records'][$task][$type] ?? [], true)) {
                return true;
            }
        }
        return false;
    }

    /** Administrator picker; never infer ownership from titles or mailbox names. */
    public static function record_choices($type) {
        global $wpdb;
        static $lists = [];
        $key = $wpdb->prefix.$type;
        if (isset($lists[$key])) {
            return $lists[$key];
        }
        if ($type === 'event') {
            $rows = $wpdb->get_results("SELECT ID AS id, post_title AS title FROM {$wpdb->posts}
                WHERE post_type='pta_event' AND post_status IN ('publish','private','draft','future') ORDER BY ID DESC");
        } elseif ($type === 'class' && function_exists('wc_get_products')) {
            $rows = [];
            foreach (wc_get_products(['type'=>'class','limit'=>-1,'status'=>['publish','draft','pending']]) as $product) {
                $rows[] = (object) ['id'=>$product->get_id(),'title'=>$product->get_name()];
            }
        } elseif ($type === 'sheet') {
            $rows = $wpdb->get_results("SELECT id, title FROM {$wpdb->prefix}azure_volunteer_sheets
                WHERE status <> 'trashed' AND COALESCE(is_template,0)=0 ORDER BY id DESC");
        } elseif ($type === 'form') {
            $rows = $wpdb->get_results("SELECT id, title FROM {$wpdb->prefix}azure_forms ORDER BY title");
        } else {
            return [];
        }
        return $lists[$key] = array_column((array) $rows, 'title', 'id');
    }

    public static function flush() {
        self::$catalog = null;
        self::$resolved = [];
    }

    public static function catalog() {
        global $wpdb;
        if (self::$catalog !== null) {
            return self::$catalog;
        }
        $items = [];
        $depts = $wpdb->get_results("SELECT id, name, created_at FROM {$wpdb->prefix}pta_departments ORDER BY name");
        $roles = $wpdb->get_results("SELECT id, name, department_id, vp_for_department_id, created_at FROM {$wpdb->prefix}pta_roles ORDER BY name");
        if (!is_array($depts) || !is_array($roles)) {
            return [];
        }
        foreach ($depts as $d) {
            $items['d'.$d->id] = ['name'=>$d->name, 'created'=>$d->created_at, 'parents'=>[]];
        }
        foreach ($roles as $r) {
            $home = 'd'.$r->department_id;
            if (!isset($items[$home])) {
                continue;
            }
            $parents = [$home];
            if ($r->vp_for_department_id && isset($items['d'.$r->vp_for_department_id])) {
                $parents[] = 'd'.$r->vp_for_department_id;
            }
            $items['r'.$r->id] = ['name'=>$r->name, 'created'=>$r->created_at, 'parents'=>array_unique($parents)];
        }
        return self::$catalog = $items;
    }

    public static function defaults($items) {
        $policy = $departments = [];
        foreach ($items as $key=>$item) {
            $role = $key[0] === 'r';
            $home = $role ? ($departments[$item['parents'][0]] ?? '') : '';
            $names = $role ? (self::POSITIONS[$home] ?? []) : self::DEPARTMENTS;
            $tasks = [];
            foreach ($names as $alias=>$titles) {
                if (!in_array(trim($item['name']), $titles, true)) {
                    continue;
                }
                if (!$role) {
                    $departments[$key] = $alias;
                }
                foreach (self::TASKS as $task=>$spec) {
                    if (in_array($alias, $spec[$role ? 3 : 2], true)) {
                        $tasks[] = $task;
                    }
                }
            }
            $policy[$key] = ['created'=>$item['created'], 'tasks'=>$tasks, 'hidden'=>[], 'members'=>[]];
        }
        return $policy;
    }

    public static function install() {
        if (get_option(self::OPTION, null) !== null) {
            return;
        }
        $items = self::catalog();
        if ($items) {
            add_option(self::OPTION, self::defaults($items), '', false);
            self::flush();
        }
    }

    public static function choices($key) {
        return array_filter(self::TASKS, static function ($spec) use ($key) {
            return $key[0] === 'r' || !empty($spec[2]);
        });
    }

    public static function policy() {
        $stored = (array) get_option(self::OPTION, []);
        $policy = [];
        foreach (self::catalog() as $key=>$item) {
            // Reimporting the starter tables can reuse a numeric ID.
            $entry = $stored[$key] ?? [];
            if (empty($entry['created']) || $entry['created'] !== $item['created']) {
                $entry = ['created'=>$item['created'], 'tasks'=>[], 'hidden'=>[], 'members'=>[]];
            }
            $policy[$key] = $entry;
        }
        return $policy;
    }

    public static function sources($user_id) {
        global $wpdb;
        $user_id = (int) $user_id;
        if (!$user_id || !Azure_Settings::get_setting('enable_pta')) {
            return [];
        }
        if (isset(self::$resolved[$user_id])) {
            return self::$resolved[$user_id];
        }
        $policy = self::policy();
        $items = self::catalog();
        $active = [];
        foreach ($policy as $key=>$entry) {
            if ($key[0] === 'd' && in_array($user_id, $entry['members'], true)) {
                $active[] = $key;
            }
        }
        $roles = $wpdb->get_col($wpdb->prepare(
            "SELECT role_id FROM {$wpdb->prefix}pta_role_assignments WHERE user_id = %d AND status = 'active'", $user_id
        ));
        foreach ((array) $roles as $id) {
            if (isset($items['r'.$id])) {
                $active[] = 'r'.$id;
                $active = array_merge($active, $items['r'.$id]['parents']);
            }
        }
        return self::$resolved[$user_id] = array_intersect_key($policy, array_flip($active));
    }

    public static function enabled($page) {
        if ($page === 'selling-reports') {
            return class_exists('WooCommerce');
        }
        if ($page === 'membership') {
            return class_exists('Azure_Membership_Module');
        }
        return !isset(self::MODULES[$page]) || Azure_Settings::get_setting('enable_'.self::MODULES[$page]);
    }

    public static function page_cap($page) {
        return 'pta_page_' . str_replace('-', '_', $page);
    }

    /** Compute only the requested task/page. Never grant manage_options or write WP roles. */
    public static function allows($cap, $base, $sources) {
        if (array_key_exists($cap, $base) && !$base[$cap]) {
            return false;
        }
        $workspace = $cap === self::WORKSPACE;
        if (!empty($base['manage_options']) || ($workspace && !empty($base['access_pta_tools']))) {
            return true;
        }
        foreach (self::SPECIALISTS as $grant=>$pages) {
            if (!empty($base[$grant]) && ($workspace || in_array($cap, array_map([self::class,'page_cap'], $pages), true))) {
                return true;
            }
        }
        foreach (self::TASKS as $task=>$spec) {
            if (!$workspace && $cap !== $task && $cap !== self::page_cap($spec[0])) {
                continue;
            }
            if (array_key_exists($task, $base)) {
                if ($base[$task]) {
                    return true;
                }
                continue;
            }
            foreach ($sources as $key=>$entry) {
                if (($key[0] === 'r' || $spec[2]) && in_array($task, $entry['tasks'], true) && self::enabled($spec[0])) {
                    return true;
                }
            }
        }
        return false;
    }

    public static function filter_caps($base, $required, $args, $user) {
        foreach ($required as $cap) {
            if ($cap !== self::WORKSPACE && !isset(self::TASKS[$cap]) && strpos($cap, 'pta_page_') !== 0) {
                continue;
            }
            if (array_key_exists($cap, $base) || !$user->ID) {
                continue;
            }
            if (self::allows($cap, $base, []) || self::allows($cap, $base, self::sources($user->ID))) {
                $base[$cap] = true;
            }
        }
        return $base;
    }

    public static function role_can($role_slug, $capability) {
        $role = get_role($role_slug);
        if (!$role) {
            return false;
        }
        if ($capability === self::WORKSPACE || isset(self::TASKS[$capability]) || strpos($capability, 'pta_page_') === 0) {
            return self::allows($capability, $role->capabilities, []);
        }
        return $role->has_cap($capability);
    }

    public static function menu_visibility($user_id, $capability, $page_slug) {
        if (strpos($capability, 'pta_page_') !== 0) {
            return null;
        }
        $visible = null;
        foreach (self::sources($user_id) as $key=>$entry) {
            if (self::allows($capability, [], [$key=>$entry])) {
                if (!in_array($page_slug, $entry['hidden'], true)) {
                    return true;
                }
                $visible = false;
            }
        }
        return $visible;
    }

    public static function save() {
        if (!Azure_PTA_Roster_Access::can_manage() || !current_user_can('promote_users')) {
            wp_die('Administrator access required.', '', ['response'=>403]);
        }
        $key = sanitize_key(wp_unslash($_POST['source'] ?? ''));
        check_admin_referer('pta_assignment_policy_'.$key);
        $policy = self::policy();
        if (!isset($policy[$key]) || !hash_equals(md5(serialize($policy)), (string) ($_POST['revision'] ?? ''))) {
            wp_die('The roster or policy changed. Reload before saving.', '', ['response'=>409]);
        }
        $entry = $policy[$key];
        $operation = sanitize_key(wp_unslash($_POST['operation'] ?? ''));
        $target = 0;
        if ($operation === 'rules') {
            $entry['tasks'] = array_values(array_intersect(array_keys(self::choices($key)), (array) ($_POST['tasks'] ?? [])));
            $pages = array_map(static function ($task) { return 'azure-plugin-'.self::TASKS[$task][0]; }, $entry['tasks']);
            $entry['hidden'] = array_values(array_unique(array_intersect($pages, (array) ($_POST['hidden'] ?? []))));
            $entry['records'] = array_intersect_key($entry['records'] ?? [], array_flip($entry['tasks']));
            foreach ($entry['tasks'] as $task) {
                foreach (self::RECORDS[$task] ?? [] as $type) {
                    if (!isset($_POST['scope_present'][$task][$type])) {
                        continue;
                    }
                    $valid = array_keys(self::record_choices($type));
                    $entry['records'][$task][$type] = array_values(array_intersect($valid, (array) ($_POST['scope'][$task][$type] ?? [])));
                }
            }
        } elseif ($key[0] === 'd' && in_array($operation, ['join','leave'], true)) {
            $target = absint($_POST['member'] ?? 0);
            if (!$target || ($operation === 'join' && (!is_user_member_of_blog($target) || !get_userdata($target)))) {
                wp_die('Select a user of this site.');
            }
            $entry['members'] = $operation === 'join'
                ? array_values(array_unique(array_merge($entry['members'], [$target])))
                : array_values(array_diff($entry['members'], [$target]));
        } else {
            wp_die('Unknown assignment operation.');
        }
        if ($entry !== $policy[$key]) {
            $policy[$key] = $entry;
            if (!update_option(self::OPTION, $policy, false)) {
                wp_die('Unable to save the access policy. Reload and try again.');
            }
            do_action('pta_assignments_changed');
            Azure_Database::log_activity('admin', 'pta_access_'.$operation, $key, (string) $target, [
                'tasks'=>$entry['tasks'], 'hidden'=>$entry['hidden'], 'records'=>$entry['records'] ?? [],
            ]);
        }
        wp_safe_redirect(admin_url('admin.php?page=azure-plugin-access&source='.$key.'&saved=1'));
        exit;
    }
}
