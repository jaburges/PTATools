<?php
/**
 * Volunteer Sign Up Module
 *
 * SignUpGenius-style volunteer coordination linked to PTA events.
 * Admins create sign-up sheets with activities/slots; users claim spots.
 *
 * Linked event posts are the plugin's own `pta_event` CPT (see
 * class-event-cpt.php). Meta keys (_EventStartDate, _EventVenueID) are
 * intentionally shared with the legacy TEC schema for backward-compat;
 * see docs/tec-retirement-audit-2026-05-22.md for the migration history.
 */
if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('Azure_Email_Messages')) {
    require_once __DIR__ . '/class-email-messages.php';
}

class Azure_Volunteer_Signup {

    private static $instance = null;

    const MESSAGES_OPTION = 'azure_email_messages';

    /** Teen sign-ups allowed per network per hour. */
    const TEEN_RATE_LIMIT = 5;

    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->init_hooks();
    }

    private function init_hooks() {
        self::ensure_slot_columns();
        self::ensure_recurring_columns();
        self::ensure_audience_columns();
        self::ensure_group_columns();
        self::ensure_donate_columns();
        self::register_account_endpoint();

        add_action('template_redirect', array($this, 'maybe_serve_calendar'), 0);
        add_action('template_redirect', array($this, 'maybe_serve_subscribe_page'), 0);
        add_filter('woocommerce_account_menu_items', array(__CLASS__, 'insert_account_menu_item'), 20);
        add_action('woocommerce_account_volunteered_endpoint', array($this, 'render_account_page'));

        // Admin AJAX
        add_action('wp_ajax_azure_volunteer_save_sheet', array($this, 'ajax_save_sheet'));
        add_action('wp_ajax_azure_volunteer_delete_sheet', array($this, 'ajax_delete_sheet'));
        add_action('wp_ajax_azure_volunteer_get_sheet', array($this, 'ajax_get_sheet'));
        add_action('wp_ajax_azure_volunteer_series_preview', array($this, 'ajax_series_preview'));
        add_action('admin_post_azure_volunteer_export', array($this, 'handle_export_csv'));

        add_action('wp_trash_post', array($this, 'on_event_trashed'));
        add_action('before_delete_post', array($this, 'on_event_deleted'));
        add_action('untrashed_post', array($this, 'on_event_untrashed'));

        // Frontend AJAX (logged-in users)
        add_action('wp_ajax_azure_volunteer_signup', array($this, 'ajax_signup'));
        add_action('wp_ajax_azure_volunteer_withdraw', array($this, 'ajax_withdraw'));

        // Guests get a "must login" response
        add_action('wp_ajax_nopriv_azure_volunteer_signup', array($this, 'ajax_login_required'));
        add_action('wp_ajax_nopriv_azure_volunteer_withdraw', array($this, 'ajax_login_required'));
        add_action('wp_ajax_nopriv_azure_volunteer_teen_signup', array($this, 'ajax_teen_signup'));

        // Shortcode
        add_shortcode('volunteer_signup', array($this, 'shortcode_render'));

        // Frontend assets
        add_action('wp_enqueue_scripts', array($this, 'maybe_enqueue_frontend'));

        // One recurring sweep. Azure_PTA_Cron owns the schedule so a
        // signup never creates its own cron event.
        add_action('azure_volunteer_send_reminders', array($this, 'send_reminders'));

        add_action('admin_init', array($this, 'save_reminder_settings'));
    }

    // ──────────────────────────────────────────────
    // Data helpers
    // ──────────────────────────────────────────────

    public static function get_sheets($status = 'all') {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$t) {
            return array();
        }
        $sql = "SELECT * FROM {$t}";
        if ($status !== 'all') {
            $sql .= $wpdb->prepare(" WHERE status = %s", $status);
        } else {
            $sql .= " WHERE status <> 'trashed'";
        }
        $sql .= " ORDER BY is_template DESC, event_date ASC, created_at DESC";
        return $wpdb->get_results($sql);
    }

    /**
     * Admin list: one-off sheets stay as rows. A recurring template and
     * every sheet copied from it become one collapsed series.
     *
     * @param object[] $sheets
     * @return array<int, array{kind:string,template:?object,sheets:object[]}>
     */
    public static function group_sheets_for_list($sheets) {
        $templates = array();
        $children = array();
        $singles = array();

        foreach ((array) $sheets as $sheet) {
            if (!is_object($sheet)) {
                continue;
            }
            if (!empty($sheet->is_template)) {
                $templates[(int) $sheet->id] = $sheet;
                continue;
            }
            $template_id = (int) ($sheet->template_id ?? 0);
            if ($template_id > 0) {
                if (!isset($children[$template_id])) {
                    $children[$template_id] = array();
                }
                $children[$template_id][] = $sheet;
                continue;
            }
            $singles[] = $sheet;
        }

        $by_date = function ($a, $b) {
            return strcmp((string) ($a->event_date ?? ''), (string) ($b->event_date ?? ''));
        };

        $groups = array();
        foreach ($templates as $id => $template) {
            $kids = isset($children[$id]) ? $children[$id] : array();
            usort($kids, $by_date);
            unset($children[$id]);
            $groups[] = array(
                'kind'     => 'series',
                'template' => $template,
                'sheets'   => $kids,
            );
        }
        foreach ($children as $kids) {
            usort($kids, $by_date);
            $groups[] = array(
                'kind'     => 'series',
                'template' => null,
                'sheets'   => $kids,
            );
        }
        foreach ($singles as $sheet) {
            $groups[] = array(
                'kind'     => 'single',
                'template' => null,
                'sheets'   => array($sheet),
            );
        }

        usort($groups, function ($a, $b) {
            $key = function ($group) {
                $dates = array();
                foreach ($group['sheets'] as $sheet) {
                    if (!empty($sheet->event_date)) {
                        $dates[] = (string) $sheet->event_date;
                    }
                }
                sort($dates);
                $title = '';
                if ($group['template'] && isset($group['template']->title)) {
                    $title = (string) $group['template']->title;
                } elseif (!empty($group['sheets'][0]->title)) {
                    $title = (string) $group['sheets'][0]->title;
                }
                return ($dates ? $dates[0] : '9999-99-99') . ' ' . $title;
            };
            return strcmp($key($a), $key($b));
        });

        return $groups;
    }

    /** Request locking reads only inside a transaction, in sheet → activities → signups order. */
    public static function get_sheet($id, $lock = false) {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        return $t ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t} WHERE id = %d" . ($lock ? ' FOR UPDATE' : ''), $id)) : null;
    }

    public static function get_activities($sheet_id, $lock = false) {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_activities');
        return $t ? $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$t} WHERE sheet_id = %d ORDER BY sort_order ASC, id ASC" . ($lock ? ' FOR UPDATE' : ''),
            $sheet_id
        )) : array();
    }

    public static function get_signups_for_activity($activity_id) {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_signups');
        return $t ? $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$t} WHERE activity_id = %d ORDER BY signed_up_at ASC",
            $activity_id
        )) : array();
    }

    /**
     * Spaces taken, not rows: a group signup of 4 fills 4 spaces.
     */
    public static function count_signups($activity_id) {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_signups');
        return $t ? (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(GREATEST(party_size, 1)), 0) FROM {$t} WHERE activity_id = %d",
            $activity_id
        )) : 0;
    }

    public static function party_size_of($signup) {
        return max(1, (int) (is_object($signup) ? ($signup->party_size ?? 1) : 1));
    }

    public static function sheet_allows_group($sheet) {
        return is_object($sheet) && !empty($sheet->allow_group);
    }

    public static function sheet_allows_teen($sheet) {
        return is_object($sheet) && !empty($sheet->allow_teen);
    }

    /** "Jamie" for one person, "Jamie × 4" for a group. */
    public static function signup_label($name, $party_size) {
        $party_size = max(1, (int) $party_size);
        return $party_size > 1 ? $name . ' × ' . $party_size : (string) $name;
    }

    /**
     * People one person may bring to a slot: everything still open plus
     * the spaces their own signup already holds.
     */
    public static function max_party_size($spots_needed, $filled, $own = 0) {
        return max(0, (int) $spots_needed - (int) $filled + max(0, (int) $own));
    }

    /**
     * A typed party size: a whole number of at least 1, or 0 when it is
     * anything else ("abc", "2.5", "-1", "").
     *
     * @param mixed $raw
     * @return int
     */
    public static function parse_party_size($raw) {
        if (is_int($raw)) {
            return $raw >= 1 ? $raw : 0;
        }
        if (!is_scalar($raw)) {
            return 0;
        }
        $raw = trim((string) $raw);
        if (!preg_match('/^\d{1,5}$/', $raw)) {
            return 0;
        }
        return max(0, (int) $raw);
    }

    /**
     * @return int People to book, or 0 when the request does not fit.
     */
    public static function resolve_party_size($requested, $allow_group, $room) {
        $room = (int) $room;
        if ($room < 1) {
            return 0;
        }
        if (!$allow_group) {
            return 1;
        }
        $requested = (int) $requested;
        if ($requested < 1) {
            $requested = 1;
        }
        return $requested <= $room ? $requested : 0;
    }

    /**
     * @return array{spots_needed:int,spots_filled:int,spots_open:int}
     */
    public static function activity_fill($spots_needed, $signed_up) {
        $need = max(0, (int) $spots_needed);
        $have = max(0, (int) $signed_up);
        return array(
            'spots_needed' => $need,
            'spots_filled' => $have,
            'spots_open'   => max(0, $need - $have),
        );
    }

    /**
     * @param array<int, array{spots_needed:int,spots_filled:int}> $activities
     * @return array{spots_needed:int,spots_filled:int,spots_open:int}
     */
    public static function sheet_fill_totals(array $activities) {
        $need = 0;
        $have = 0;
        foreach ($activities as $row) {
            $need += max(0, (int) ($row['spots_needed'] ?? 0));
            $have += max(0, (int) ($row['spots_filled'] ?? 0));
        }
        return array(
            'spots_needed' => $need,
            'spots_filled' => $have,
            'spots_open'   => max(0, $need - $have),
        );
    }

    /**
     * Combined fill for every live signup sheet attached to an event.
     * Templates and trashed sheets are skipped. Null when the event
     * has no spots to fill.
     *
     * @param int $event_id
     * @return array{spots_needed:int,spots_filled:int,spots_open:int}|null
     */
    public static function fill_for_event($event_id) {
        global $wpdb;
        $event_id = (int) $event_id;
        if ($event_id <= 0 || !isset($wpdb)) {
            return null;
        }
        $sheets_t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$sheets_t) {
            return null;
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, pta_event_id, is_template, status FROM {$sheets_t} WHERE pta_event_id = %d AND is_template = 0 AND status <> %s",
            $event_id,
            'trashed'
        ));
        $fills = array();
        foreach ((array) $rows as $sheet) {
            if (!is_object($sheet)) {
                continue;
            }
            if ((int) ($sheet->pta_event_id ?? 0) !== $event_id) {
                continue;
            }
            if (!empty($sheet->is_template)) {
                continue;
            }
            if ((string) ($sheet->status ?? '') === 'trashed') {
                continue;
            }
            $sheet_id = (int) $sheet->id;
            foreach (self::get_activities($sheet_id) as $activity) {
                if (!is_object($activity) || (int) ($activity->sheet_id ?? 0) !== $sheet_id) {
                    continue;
                }
                $activity_id = (int) $activity->id;
                $signed = 0;
                foreach (self::get_signups_for_activity($activity_id) as $signup) {
                    if (is_object($signup) && (int) ($signup->activity_id ?? 0) === $activity_id) {
                        $signed += self::party_size_of($signup);
                    }
                }
                $fills[] = self::activity_fill((int) ($activity->spots_needed ?? 1), $signed);
            }
        }
        if (!$fills) {
            return null;
        }
        $totals = self::sheet_fill_totals($fills);
        if ($totals['spots_needed'] <= 0) {
            return null;
        }
        return $totals;
    }

    /**
     * Compact sheet rows for the iOS home widget / list.
     *
     * @param object[]|null $sheets
     * @return array<int, array>
     */
    public static function rest_sheet_summaries($sheets = null) {
        if (!self::user_can_manage_sheets()) {
            return array();
        }
        $sheets = is_array($sheets) ? $sheets : self::get_sheets('all');
        $out = array();
        foreach ($sheets as $sheet) {
            if (!self::user_can_manage_sheet($sheet)) {
                continue;
            }
            if (!empty($sheet->is_template) || ($sheet->status ?? '') === 'trashed') {
                continue;
            }
            $activities = self::get_activities((int) $sheet->id);
            $fills = array();
            foreach ($activities as $activity) {
                $fills[] = self::activity_fill(
                    (int) ($activity->spots_needed ?? 1),
                    self::count_signups((int) $activity->id)
                );
            }
            $totals = self::sheet_fill_totals($fills);
            $out[] = array(
                'id'            => (int) $sheet->id,
                'title'         => (string) ($sheet->title ?? ''),
                'description'   => (string) ($sheet->description ?? ''),
                'event_date'    => (string) ($sheet->event_date ?? ''),
                'event_location'=> (string) ($sheet->event_location ?? ''),
                'status'        => (string) ($sheet->status ?? 'open'),
                'activities'    => count($activities),
                'spots_needed'  => $totals['spots_needed'],
                'spots_filled'  => $totals['spots_filled'],
                'spots_open'    => $totals['spots_open'],
            );
        }
        return $out;
    }

    /**
     * @param int $id
     * @return array|null
     */
    public static function rest_sheet_detail($id) {
        $sheet = self::get_sheet((int) $id);
        if (!self::user_can_manage_sheet($sheet)) {
            return null;
        }
        $activities_out = array();
        $fills = array();
        foreach (self::get_activities((int) $sheet->id) as $activity) {
            $signups = array();
            $taken = 0;
            foreach (self::get_signups_for_activity((int) $activity->id) as $signup) {
                $user = function_exists('get_userdata') ? get_userdata((int) $signup->user_id) : null;
                $party = self::party_size_of($signup);
                $taken += $party;
                $signups[] = array(
                    'id'           => (int) $signup->id,
                    'user_id'      => (int) $signup->user_id,
                    'display_name' => $user ? (string) $user->display_name : ('User #' . (int) $signup->user_id),
                    'email'        => $user ? (string) $user->user_email : '',
                    'party_size'   => $party,
                    'signed_up_at' => (string) ($signup->signed_up_at ?? ''),
                );
            }
            $fill = self::activity_fill((int) ($activity->spots_needed ?? 1), $taken);
            $fills[] = $fill;
            $activities_out[] = array(
                'id'            => (int) $activity->id,
                'name'          => (string) ($activity->name ?? ''),
                'description'   => (string) ($activity->description ?? ''),
                'slot_start'    => (string) ($activity->slot_start ?? ''),
                'slot_end'      => (string) ($activity->slot_end ?? ''),
                'time_label'    => self::slot_time_label($sheet, $activity),
                'spots_needed'  => $fill['spots_needed'],
                'spots_filled'  => $fill['spots_filled'],
                'spots_open'    => $fill['spots_open'],
                'signups'       => $signups,
            );
        }
        $totals = self::sheet_fill_totals($fills);
        return array(
            'id'             => (int) $sheet->id,
            'title'          => (string) ($sheet->title ?? ''),
            'description'    => (string) ($sheet->description ?? ''),
            'event_date'     => (string) ($sheet->event_date ?? ''),
            'event_location' => (string) ($sheet->event_location ?? ''),
            'status'         => (string) ($sheet->status ?? 'open'),
            'allow_group'    => self::sheet_allows_group($sheet),
            'spots_needed'   => $totals['spots_needed'],
            'spots_filled'   => $totals['spots_filled'],
            'spots_open'     => $totals['spots_open'],
            'activities'     => $activities_out,
        );
    }

    public static function ensure_slot_columns() {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_activities');
        if (!$t || !isset($wpdb)) {
            return;
        }
        $cols = $wpdb->get_col("SHOW COLUMNS FROM {$t}", 0);
        if (!is_array($cols)) {
            return;
        }
        if (!in_array('slot_start', $cols, true)) {
            $wpdb->query("ALTER TABLE {$t} ADD COLUMN slot_start datetime DEFAULT NULL");
        }
        if (!in_array('slot_end', $cols, true)) {
            $wpdb->query("ALTER TABLE {$t} ADD COLUMN slot_end datetime DEFAULT NULL");
        }
    }

    public static function ensure_recurring_columns() {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$t || !isset($wpdb)) {
            return;
        }
        $cols = $wpdb->get_col("SHOW COLUMNS FROM {$t}", 0);
        if (!is_array($cols)) {
            return;
        }
        $adds = array(
            'is_template'         => 'tinyint(1) NOT NULL DEFAULT 0',
            'template_id'         => 'bigint(20) UNSIGNED DEFAULT 0',
            'series_key'          => 'varchar(255) DEFAULT \'\'',
            'outlook_calendar_id' => 'varchar(255) DEFAULT \'\'',
        );
        foreach ($adds as $col => $def) {
            if (!in_array($col, $cols, true)) {
                $wpdb->query("ALTER TABLE {$t} ADD COLUMN {$col} {$def}");
            }
        }
        // Outlook calendar ids are longer than varchar(255). A strict insert
        // then fails and the recurring sheet never appears in the list.
        $cal_col = $wpdb->get_row("SHOW COLUMNS FROM {$t} LIKE 'outlook_calendar_id'");
        if ($cal_col && isset($cal_col->Type) && stripos((string) $cal_col->Type, 'varchar') !== false) {
            $wpdb->query("ALTER TABLE {$t} MODIFY outlook_calendar_id text");
        }
    }

    /**
     * Grade and teacher scope a sheet to a class. Blank means the sheet
     * is a general opportunity.
     */
    public static function ensure_audience_columns() {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$t || !isset($wpdb) || !method_exists($wpdb, 'get_col')) {
            return;
        }
        $cols = $wpdb->get_col("SHOW COLUMNS FROM {$t}", 0);
        if (!is_array($cols)) {
            return;
        }
        $adds = array(
            'grade'   => "varchar(50) NOT NULL DEFAULT ''",
            'teacher' => "varchar(191) NOT NULL DEFAULT ''",
        );
        foreach ($adds as $col => $def) {
            if (!in_array($col, $cols, true)) {
                $wpdb->query("ALTER TABLE {$t} ADD COLUMN {$col} {$def}");
            }
        }
    }

    /**
     * Each signup can receive more than one reminder. reminders_sent
     * stores the lead times, in seconds, that already went out.
     */
    public static function ensure_reminder_sent_column() {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_signups');
        if (!$t || !isset($wpdb) || !method_exists($wpdb, 'get_col')) {
            return;
        }
        $cols = $wpdb->get_col("SHOW COLUMNS FROM {$t}", 0);
        if (!is_array($cols) || in_array('reminders_sent', $cols, true)) {
            return;
        }
        $wpdb->query("ALTER TABLE {$t} ADD COLUMN reminders_sent varchar(191) DEFAULT ''");
    }

    /**
     * Group and teen signups: sheets.allow_group, sheets.allow_teen and
     * signups.party_size. Visitors reach count_signups() before any admin
     * request runs dbDelta, so the columns are added here; the option skips
     * SHOW COLUMNS once they exist.
     */
    public static function ensure_group_columns() {
        global $wpdb;
        if (function_exists('get_option') && get_option('azure_volunteer_group_columns') === '2') {
            return;
        }
        $sheets_t = Azure_Database::get_table_name('volunteer_sheets');
        $signups_t = Azure_Database::get_table_name('volunteer_signups');
        if (!$sheets_t || !$signups_t || !isset($wpdb) || !method_exists($wpdb, 'get_col')) {
            return;
        }
        $sheet_cols = $wpdb->get_col("SHOW COLUMNS FROM {$sheets_t}", 0);
        $signup_cols = $wpdb->get_col("SHOW COLUMNS FROM {$signups_t}", 0);
        if (!is_array($sheet_cols) || !is_array($signup_cols) || !$sheet_cols || !$signup_cols) {
            return;
        }
        $ok = true;
        if (!in_array('allow_group', $sheet_cols, true)) {
            $ok = $wpdb->query("ALTER TABLE {$sheets_t} ADD COLUMN allow_group tinyint(1) NOT NULL DEFAULT 0") !== false && $ok;
        }
        if (!in_array('allow_teen', $sheet_cols, true)) {
            $ok = $wpdb->query("ALTER TABLE {$sheets_t} ADD COLUMN allow_teen tinyint(1) NOT NULL DEFAULT 0") !== false && $ok;
        }
        if (!in_array('party_size', $signup_cols, true)) {
            $ok = $wpdb->query("ALTER TABLE {$signups_t} ADD COLUMN party_size smallint(5) UNSIGNED NOT NULL DEFAULT 1 AFTER user_id") !== false && $ok;
        }
        if ($ok && function_exists('update_option')) {
            update_option('azure_volunteer_group_columns', '2', true);
        }
    }

    /**
     * Donate-after-signup: sheets.donate_url/label/amounts and
     * activities.donate_prompt.
     */
    public static function ensure_donate_columns() {
        global $wpdb;
        if (function_exists('get_option') && get_option('azure_volunteer_donate_columns') === '1') {
            return;
        }
        $sheets_t = Azure_Database::get_table_name('volunteer_sheets');
        $activities_t = Azure_Database::get_table_name('volunteer_activities');
        if (!$sheets_t || !$activities_t || !isset($wpdb) || !method_exists($wpdb, 'get_col')) {
            return;
        }
        $sheet_cols = $wpdb->get_col("SHOW COLUMNS FROM {$sheets_t}", 0);
        $act_cols = $wpdb->get_col("SHOW COLUMNS FROM {$activities_t}", 0);
        if (!is_array($sheet_cols) || !is_array($act_cols) || !$sheet_cols || !$act_cols) {
            return;
        }
        $ok = true;
        $sheet_adds = array(
            'donate_url'     => "varchar(500) DEFAULT ''",
            'donate_label'   => "varchar(191) DEFAULT ''",
            'donate_amounts' => "varchar(191) DEFAULT ''",
        );
        foreach ($sheet_adds as $col => $def) {
            if (!in_array($col, $sheet_cols, true)) {
                $ok = $wpdb->query("ALTER TABLE {$sheets_t} ADD COLUMN {$col} {$def}") !== false && $ok;
            }
        }
        if (!in_array('donate_prompt', $act_cols, true)) {
            $ok = $wpdb->query("ALTER TABLE {$activities_t} ADD COLUMN donate_prompt tinyint(1) NOT NULL DEFAULT 0") !== false && $ok;
        }
        if ($ok && function_exists('update_option')) {
            update_option('azure_volunteer_donate_columns', '1', true);
        }
    }

    const DEFAULT_DONATE_AMOUNTS = '5,10,25,50,100';
    const DONATE_MIN = 5;
    const DONATE_MAX = 100;

    /**
     * Whole-dollar presets between DONATE_MIN and DONATE_MAX, ascending.
     * An empty or unusable list falls back to DEFAULT_DONATE_AMOUNTS.
     *
     * @param string $raw e.g. "5, 10, $25"
     * @return int[]
     */
    public static function parse_donate_amounts($raw) {
        $out = array();
        foreach (preg_split('/[\s,;]+/', (string) $raw) as $part) {
            $part = ltrim(trim($part), '$');
            if ($part === '' || !preg_match('/^\d+$/', $part)) {
                continue;
            }
            $n = (int) $part;
            if ($n >= self::DONATE_MIN && $n <= self::DONATE_MAX) {
                $out[$n] = $n;
            }
        }
        if (!$out) {
            return $raw === self::DEFAULT_DONATE_AMOUNTS ? array() : self::parse_donate_amounts(self::DEFAULT_DONATE_AMOUNTS);
        }
        sort($out);
        return array_slice(array_values($out), 0, 8);
    }

    /**
     * http(s) URLs only; anything else is dropped.
     */
    public static function sanitize_donate_url($raw) {
        $url = trim((string) $raw);
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return '';
        }
        $clean = function_exists('esc_url_raw') ? esc_url_raw($url, array('http', 'https')) : $url;
        return substr((string) $clean, 0, 500);
    }

    /**
     * @param string $url
     * @param int    $amount
     * @return string Donation link with ?donate_amount= for [pta-donate].
     */
    public static function donate_amount_url($url, $amount) {
        $url = (string) $url;
        if (function_exists('add_query_arg')) {
            return (string) add_query_arg('donate_amount', (int) $amount, $url);
        }
        return $url . (strpos($url, '?') === false ? '?' : '&') . 'donate_amount=' . (int) $amount;
    }

    /**
     * The donate prompt to show after a signup, or null when the sheet has
     * no donation link or none of the chosen activities asks for one.
     *
     * @param object   $sheet
     * @param object[] $activities Activities just signed up for.
     * @return array{url:string,label:string,activities:string[],amounts:array<int,array{amount:int,label:string,url:string}>}|null
     */
    public static function donate_offer($sheet, $activities) {
        if (!is_object($sheet)) {
            return null;
        }
        $url = self::sanitize_donate_url($sheet->donate_url ?? '');
        if ($url === '') {
            return null;
        }
        $names = array();
        foreach ((array) $activities as $act) {
            if (is_object($act) && !empty($act->donate_prompt)) {
                $names[] = (string) ($act->name ?? '');
            }
        }
        if (!$names) {
            return null;
        }
        $label = trim((string) ($sheet->donate_label ?? ''));
        if ($label === '') {
            $label = __('Donate', 'azure-plugin');
        }
        $amounts = array();
        foreach (self::parse_donate_amounts((string) ($sheet->donate_amounts ?? '')) as $n) {
            $amounts[] = array('amount' => $n, 'label' => '$' . $n, 'url' => self::donate_amount_url($url, $n));
        }
        return array(
            'url'        => $url,
            'label'      => $label,
            'activities' => $names,
            'amounts'    => $amounts,
        );
    }

    /**
     * Prefer Outlook seriesMasterId; fall back to calendar + title.
     *
     * @param string $calendar_id
     * @param string $series_master_id
     * @param string $title
     * @return string
     */
    public static function build_series_key($calendar_id, $series_master_id, $title) {
        $cal    = trim((string) $calendar_id);
        $master = trim((string) $series_master_id);
        if ($master !== '') {
            return 'series:' . hash('sha256', $cal . "\n" . $master);
        }
        $norm = strtolower(trim(preg_replace('/\s+/', ' ', (string) $title)));
        if ($norm === '') {
            return '';
        }
        return 'title:' . hash('sha256', $cal . "\n" . $norm);
    }

    /**
     * True when an event belongs to the series stored on a template.
     * Hashed keys fit the column; unhashed keys from older saves still match.
     */
    public static function event_matches_series_key($series_key, $calendar_id, $series_master_id, $title) {
        $series_key = (string) $series_key;
        if ($series_key === '') {
            return false;
        }
        $primary = self::build_series_key($calendar_id, $series_master_id, $title);
        $by_title = self::build_series_key($calendar_id, '', $title);
        if ($series_key === $primary || ($by_title !== '' && $series_key === $by_title)) {
            return true;
        }
        $cal = trim((string) $calendar_id);
        $master = trim((string) $series_master_id);
        $norm = strtolower(trim(preg_replace('/\s+/', ' ', (string) $title)));
        if (strpos($series_key, 'series:') === 0 && !preg_match('/^series:[a-f0-9]{64}$/', $series_key)) {
            $parts = explode(':', $series_key, 3);
            $want_cal = $parts[1] ?? '';
            $want_master = $parts[2] ?? '';
            return $want_master !== '' && $want_master === $master && ($want_cal === '' || $want_cal === $cal);
        }
        if (strpos($series_key, 'title:') === 0 && !preg_match('/^title:[a-f0-9]{64}$/', $series_key)) {
            $parts = explode(':', $series_key, 3);
            $want_cal = $parts[1] ?? '';
            $want_title = $parts[2] ?? '';
            return $want_title !== '' && $want_title === $norm && ($want_cal === '' || $want_cal === $cal);
        }
        return false;
    }

    public static function series_key_for_event($event_id) {
        $event_id = (int) $event_id;
        if (!$event_id) {
            return '';
        }
        $master = (string) get_post_meta($event_id, '_outlook_series_master_id', true);
        $cal    = (string) get_post_meta($event_id, '_outlook_calendar_id', true);
        $title  = function_exists('get_the_title') ? (string) get_the_title($event_id) : '';
        return self::build_series_key($cal, $master, $title);
    }

    public static function title_series_key_for_event($event_id) {
        $event_id = (int) $event_id;
        if (!$event_id) {
            return '';
        }
        $cal   = (string) get_post_meta($event_id, '_outlook_calendar_id', true);
        $title = function_exists('get_the_title') ? (string) get_the_title($event_id) : '';
        return self::build_series_key($cal, '', $title);
    }

    /**
     * After Outlook sync updates a pta_event: keep instance dates in sync
     * and create a sheet from any matching recurring template.
     */
    public static function on_event_synced($event_id) {
        $event_id = (int) $event_id;
        if (!$event_id) {
            return;
        }
        self::ensure_recurring_columns();
        self::refresh_instance_from_event($event_id);
        $keys = array_values(array_unique(array_filter(array(
            self::series_key_for_event($event_id),
            self::title_series_key_for_event($event_id),
        ))));
        if (empty($keys)) {
            return;
        }
        foreach (self::get_templates_for_series_keys($keys) as $template) {
            self::ensure_instance_for_event($template, $event_id);
        }
    }

    /**
     * Post meta on a trashed pta_event: sheet id => status before the sheet
     * was moved to the trash with it, so restoring the event restores them.
     */
    const TRASHED_SHEETS_META = '_pta_volunteer_trashed_sheets';

    /**
     * A trashed event moves its sign-up sheets to the trash with it, and
     * restoring the event brings them back with their sign-ups. An event
     * that is only changed keeps them. Series templates are not tied to
     * one event and stay.
     */
    public function on_event_trashed($post_id) {
        $post_id = (int) $post_id;
        if (!$post_id || !function_exists('get_post_type') || get_post_type($post_id) !== 'pta_event') {
            return;
        }
        self::trash_sheets_for_event($post_id);
    }

    /**
     * A permanently deleted event takes its sign-up sheets with it.
     */
    public function on_event_deleted($post_id) {
        $post_id = (int) $post_id;
        if (!$post_id || !function_exists('get_post_type') || get_post_type($post_id) !== 'pta_event') {
            return;
        }
        self::delete_sheets_for_event($post_id);
    }

    /**
     * Move an event's dated sheets to the trash (status `trashed`). Their
     * activities and sign-ups stay, and the previous status of each is kept
     * on the event so restore_sheets_for_event() can put it back.
     *
     * @param int $event_id
     * @return int Sheets moved to the trash.
     */
    public static function trash_sheets_for_event($event_id) {
        global $wpdb;
        $event_id = (int) $event_id;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$t || $event_id <= 0) {
            return 0;
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, pta_event_id, is_template, status FROM {$t} WHERE pta_event_id = %d",
            $event_id
        ));
        $saved = get_post_meta($event_id, self::TRASHED_SHEETS_META, true);
        $saved = is_array($saved) ? $saved : array();
        $trashed = 0;
        foreach ((array) $rows as $row) {
            if (!is_object($row) || (int) ($row->pta_event_id ?? 0) !== $event_id || !empty($row->is_template)) {
                continue;
            }
            $status = (string) ($row->status ?? 'open');
            if ($status === 'trashed') {
                continue;
            }
            $wpdb->update($t, array('status' => 'trashed'), array('id' => (int) $row->id));
            $saved[(int) $row->id] = $status === 'closed' ? 'closed' : 'open';
            $trashed++;
        }
        if ($trashed) {
            update_post_meta($event_id, self::TRASHED_SHEETS_META, $saved);
            if (class_exists('Azure_Upcoming_Module')) {
                Azure_Upcoming_Module::invalidate_cache();
            }
        }
        return $trashed;
    }

    /**
     * Bring back the sheets trash_sheets_for_event() moved to the trash, with
     * the status each had before. Sheets trashed any other way stay trashed.
     *
     * @param int $event_id
     * @return int|null Sheets restored, or null when the event has no record of trashed sheets.
     */
    public static function restore_sheets_for_event($event_id) {
        global $wpdb;
        $event_id = (int) $event_id;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$t || $event_id <= 0) {
            return null;
        }
        $saved = get_post_meta($event_id, self::TRASHED_SHEETS_META, true);
        if (!is_array($saved) || empty($saved)) {
            return null;
        }
        $restored = 0;
        foreach ($saved as $sheet_id => $status) {
            $sheet = self::get_sheet((int) $sheet_id);
            if (!$sheet || (int) ($sheet->pta_event_id ?? 0) !== $event_id || (string) ($sheet->status ?? '') !== 'trashed') {
                continue;
            }
            $wpdb->update(
                $t,
                array('status' => $status === 'closed' ? 'closed' : 'open'),
                array('id' => (int) $sheet_id)
            );
            $restored++;
        }
        delete_post_meta($event_id, self::TRASHED_SHEETS_META);
        if ($restored && class_exists('Azure_Upcoming_Module')) {
            Azure_Upcoming_Module::invalidate_cache();
        }
        return $restored;
    }

    /**
     * @param int $event_id
     * @return int Sheets deleted.
     */
    public static function delete_sheets_for_event($event_id) {
        global $wpdb;
        $event_id = (int) $event_id;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$t || $event_id <= 0) {
            return 0;
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, pta_event_id, is_template FROM {$t} WHERE pta_event_id = %d",
            $event_id
        ));
        $deleted = 0;
        foreach ((array) $rows as $row) {
            if (!is_object($row) || (int) ($row->pta_event_id ?? 0) !== $event_id || !empty($row->is_template)) {
                continue;
            }
            self::delete_one_sheet((int) $row->id);
            $deleted++;
        }
        if ($deleted && class_exists('Azure_Upcoming_Module')) {
            Azure_Upcoming_Module::invalidate_cache();
        }
        return $deleted;
    }

    /**
     * Tidy dated sheets whose event is gone. A sheet on an event in the
     * trash is moved to the trash with it (restored if the event is); a
     * sheet on a permanently deleted event is deleted. Catches events
     * removed before their sheets were handled.
     *
     * @return int Sheets moved to the trash or deleted.
     */
    public static function purge_orphan_sheets() {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$t || !function_exists('get_post_status')) {
            return 0;
        }
        $rows = $wpdb->get_results("SELECT id, pta_event_id, is_template, status FROM {$t} WHERE is_template = 0 AND pta_event_id > 0");
        $changed = 0;
        $trashed_events = array();
        foreach ((array) $rows as $row) {
            if (!is_object($row) || !empty($row->is_template)) {
                continue;
            }
            $event_id = (int) ($row->pta_event_id ?? 0);
            if ($event_id <= 0) {
                continue;
            }
            $status = get_post_status($event_id);
            if ($status === false) {
                self::delete_one_sheet((int) $row->id);
                $changed++;
            } elseif ($status === 'trash' && (string) ($row->status ?? '') !== 'trashed') {
                $trashed_events[$event_id] = true;
            }
        }
        foreach (array_keys($trashed_events) as $event_id) {
            $changed += self::trash_sheets_for_event($event_id);
        }
        if ($changed && class_exists('Azure_Upcoming_Module')) {
            Azure_Upcoming_Module::invalidate_cache();
        }
        return $changed;
    }

    public function on_event_untrashed($post_id) {
        $post_id = (int) $post_id;
        if (!$post_id || !function_exists('get_post_type') || get_post_type($post_id) !== 'pta_event') {
            return;
        }
        self::restore_sheets_for_event($post_id);
        self::on_event_synced($post_id);
    }

    /**
     * @param string[] $keys
     * @return object[]
     */
    public static function get_templates_for_series_keys(array $keys, $lock = false) {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        $keys = array_values(array_filter($keys));
        if (!$t || empty($keys)) {
            return array();
        }
        $placeholders = implode(',', array_fill(0, count($keys), '%s'));
        $sql = "SELECT * FROM {$t} WHERE is_template = 1 AND status <> 'trashed' AND series_key IN ({$placeholders})";
        return $wpdb->get_results($wpdb->prepare($sql . ($lock ? ' FOR UPDATE' : ''), $keys)) ?: array();
    }

    public static function refresh_instance_from_event($event_id) {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$t) {
            return;
        }
        $meta = self::event_sheet_fields($event_id);
        if ($meta === null) {
            return;
        }
        $wpdb->update(
            $t,
            array(
                'event_date'     => $meta['event_date'],
                'event_location' => $meta['event_location'],
            ),
            array('pta_event_id' => (int) $event_id, 'is_template' => 0)
        );
    }

    /**
     * @return array{title:string,event_date:string,event_location:string}|null
     */
    public static function event_sheet_fields($event_id) {
        $event_id = (int) $event_id;
        $post = function_exists('get_post') ? get_post($event_id) : null;
        if (!$post) {
            return null;
        }
        $location = (string) get_post_meta($event_id, '_EventVenue', true);
        $venue_id = (int) get_post_meta($event_id, '_EventVenueID', true);
        if ($location === '' && $venue_id) {
            $location = (string) get_the_title($venue_id);
        }
        return array(
            'title'          => (string) $post->post_title,
            'event_date'     => (string) get_post_meta($event_id, '_EventStartDate', true),
            'event_location' => $location,
        );
    }

    /**
     * Clone template activities onto an event if no instance exists yet.
     *
     * @param object $template
     * @param int    $event_id
     * @return int Instance sheet id, or 0.
     */
    public static function ensure_instance_for_event($template, $event_id) {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        $event_id = (int) $event_id;
        $template_id = (int) ($template->id ?? 0);
        if (!$t || !$event_id || !$template_id) {
            return 0;
        }
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$t} WHERE template_id = %d AND pta_event_id = %d AND status <> 'trashed' LIMIT 1",
            $template_id,
            $event_id
        ));
        if (!empty($wpdb->last_error)) {
            return 0;
        }
        if ($existing) {
            return (int) $existing;
        }
        $meta = self::event_sheet_fields($event_id);
        if ($meta === null) {
            return 0;
        }
        $sheet_title = trim((string) ($template->title ?? ''));
        $inserted = $wpdb->insert($t, array(
            'title'               => $sheet_title !== '' ? $sheet_title : $meta['title'],
            'description'         => (string) ($template->description ?? ''),
            'pta_event_id'        => $event_id,
            'event_date'          => $meta['event_date'] ?: null,
            'event_location'      => $meta['event_location'],
            'grade'               => (string) ($template->grade ?? ''),
            'teacher'             => (string) ($template->teacher ?? ''),
            'status'              => ($template->status ?? 'open') === 'closed' ? 'closed' : 'open',
            'allow_group'         => self::sheet_allows_group($template) ? 1 : 0,
            'allow_teen'          => self::sheet_allows_teen($template) ? 1 : 0,
            'donate_url'          => (string) ($template->donate_url ?? ''),
            'donate_label'        => (string) ($template->donate_label ?? ''),
            'donate_amounts'      => (string) ($template->donate_amounts ?? ''),
            'is_template'         => 0,
            'template_id'         => $template_id,
            'series_key'          => (string) ($template->series_key ?? ''),
            'outlook_calendar_id' => (string) ($template->outlook_calendar_id ?? ''),
            'created_by'          => (int) ($template->created_by ?? 0),
        ));
        $instance_id = (int) $wpdb->insert_id;
        if ($inserted !== 1 || !$instance_id) {
            return 0;
        }
        return self::copy_activities($template_id, $instance_id, $meta['event_date']) ? $instance_id : 0;
    }

    /**
     * Recurring dates share the template's grade and teacher.
     *
     * @param int    $template_id
     * @param string $grade
     * @param string $teacher
     */
    public static function sync_audience_to_instances($template_id, $grade, $teacher) {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        $template_id = (int) $template_id;
        if (!$t || !$template_id) {
            return;
        }
        $wpdb->update(
            $t,
            array(
                'grade'   => (string) $grade,
                'teacher' => (string) $teacher,
            ),
            array('template_id' => $template_id, 'is_template' => 0)
        );
    }

    public static function copy_activities($from_sheet_id, $to_sheet_id, $event_date = '') {
        global $wpdb;
        $activities_t = Azure_Database::get_table_name('volunteer_activities');
        if (!$activities_t) {
            return false;
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$activities_t} WHERE sheet_id = %d ORDER BY sort_order ASC, id ASC",
            (int) $from_sheet_id
        ));
        if (!is_array($rows) || !empty($wpdb->last_error)) {
            return false;
        }
        foreach ((array) $rows as $row) {
            $slot_start = (string) ($row->slot_start ?? '');
            $slot_end   = (string) ($row->slot_end ?? '');
            if ($event_date !== '') {
                $slot_start = self::redate_slot_to_event($slot_start, $event_date);
                $slot_end   = self::redate_slot_to_event($slot_end, $event_date);
            }
            $inserted = $wpdb->insert($activities_t, array(
                'sheet_id'     => (int) $to_sheet_id,
                'name'         => (string) $row->name,
                'description'  => (string) ($row->description ?? ''),
                'spots_needed' => (int) $row->spots_needed,
                'slot_start'   => $slot_start !== '' ? $slot_start : null,
                'slot_end'     => $slot_end !== '' ? $slot_end : null,
                'donate_prompt'=> empty($row->donate_prompt) ? 0 : 1,
                'sort_order'   => (int) ($row->sort_order ?? 0),
            ));
            if ($inserted !== 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * Activities on one sheet. Filters in PHP because the test database
     * returns every row from the table.
     *
     * @param int $sheet_id
     * @return object[]
     */
    public static function activities_for_sheet($sheet_id) {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_activities');
        $sheet_id = (int) $sheet_id;
        if (!$t || $sheet_id <= 0) {
            return array();
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$t} WHERE sheet_id = %d ORDER BY sort_order ASC, id ASC",
            $sheet_id
        ));
        $out = array();
        foreach ((array) $rows as $row) {
            if (is_object($row) && (int) ($row->sheet_id ?? 0) === $sheet_id) {
                $out[] = $row;
            }
        }
        usort($out, function ($a, $b) {
            $order = ((int) ($a->sort_order ?? 0)) <=> ((int) ($b->sort_order ?? 0));
            return $order !== 0 ? $order : ((int) $a->id <=> (int) $b->id);
        });
        return $out;
    }

    /**
     * Every dated sheet copied from a template, plus the template itself.
     *
     * @param object $sheet
     * @return int[]
     */
    public static function series_sheet_ids($sheet) {
        global $wpdb;
        if (!is_object($sheet)) {
            return array();
        }
        $template_id = !empty($sheet->is_template) ? (int) $sheet->id : (int) ($sheet->template_id ?? 0);
        if ($template_id <= 0) {
            return array((int) $sheet->id);
        }
        $ids = array($template_id);
        $t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$t) {
            return $ids;
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, template_id, is_template FROM {$t} WHERE template_id = %d",
            $template_id
        ));
        foreach ((array) $rows as $row) {
            if (!is_object($row) || (int) ($row->template_id ?? 0) !== $template_id) {
                continue;
            }
            $ids[] = (int) $row->id;
        }
        $ids = array_values(array_unique(array_filter($ids)));
        return $ids;
    }

    /**
     * Remove one sheet, its activities, and the signups on those activities.
     *
     * @param int $sheet_id
     */
    public static function delete_one_sheet($sheet_id) {
        global $wpdb;
        $sheet_id = (int) $sheet_id;
        if ($sheet_id <= 0) {
            return;
        }
        $activities_t = Azure_Database::get_table_name('volunteer_activities');
        $signups_t = Azure_Database::get_table_name('volunteer_signups');
        $sheets_t = Azure_Database::get_table_name('volunteer_sheets');
        foreach (self::activities_for_sheet($sheet_id) as $activity) {
            $wpdb->delete($signups_t, array('activity_id' => (int) $activity->id));
            $wpdb->delete($activities_t, array('id' => (int) $activity->id));
        }
        if ($sheets_t) {
            $wpdb->delete($sheets_t, array('id' => $sheet_id));
        }
    }

    /**
     * Delete a template and every dated sheet copied from it.
     * A sheet that is not part of a series deletes only itself.
     *
     * @param int $sheet_id
     * @return int
     */
    public static function delete_series($sheet_id) {
        $sheet = self::get_sheet($sheet_id);
        if (!$sheet) {
            return 0;
        }
        $ids = self::series_sheet_ids($sheet);
        foreach ($ids as $id) {
            self::delete_one_sheet($id);
        }
        return count($ids);
    }

    /**
     * Copy a template's details onto every dated sheet in the series.
     * Signups stay on an activity whose name is unchanged. Removed
     * activities take their signups with them. Each date keeps its own
     * event and its own event date.
     *
     * @param object $source Saved template, or one instance when the series template is gone.
     * @return int Instances overwritten.
     */
    public static function overwrite_series_instances($source) {
        global $wpdb;
        if (!is_object($source)) {
            return 0;
        }
        $source_id = (int) ($source->id ?? 0);
        $template_id = !empty($source->is_template) ? $source_id : (int) ($source->template_id ?? 0);
        if ($source_id <= 0 || $template_id <= 0) {
            return 0;
        }
        $sheets_t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$sheets_t) {
            return 0;
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$sheets_t} WHERE template_id = %d",
            $template_id
        ));
        $source_acts = self::activities_for_sheet($source_id);
        $count = 0;
        foreach ((array) $rows as $row) {
            if (!is_object($row) || (int) ($row->template_id ?? 0) !== $template_id) {
                continue;
            }
            if (!empty($row->is_template) || (int) $row->id === $source_id) {
                continue;
            }
            if ((string) ($row->status ?? '') === 'trashed') {
                continue;
            }
            $wpdb->update($sheets_t, array(
                'title'          => (string) ($source->title ?? ''),
                'description'    => (string) ($source->description ?? ''),
                'event_location' => (string) ($source->event_location ?? ''),
                'grade'          => (string) ($source->grade ?? ''),
                'teacher'        => (string) ($source->teacher ?? ''),
                'status'         => ($source->status ?? 'open') === 'closed' ? 'closed' : 'open',
                'allow_group'    => self::sheet_allows_group($source) ? 1 : 0,
                'allow_teen'     => self::sheet_allows_teen($source) ? 1 : 0,
                'donate_url'     => (string) ($source->donate_url ?? ''),
                'donate_label'   => (string) ($source->donate_label ?? ''),
                'donate_amounts' => (string) ($source->donate_amounts ?? ''),
            ), array('id' => (int) $row->id));
            self::sync_activities_onto_sheet($source_acts, $row);
            $count++;
        }
        return $count;
    }

    /**
     * @param object[] $source_acts
     * @param object   $target Sheet that keeps its own event date.
     */
    public static function sync_activities_onto_sheet($source_acts, $target) {
        global $wpdb;
        $activities_t = Azure_Database::get_table_name('volunteer_activities');
        $signups_t = Azure_Database::get_table_name('volunteer_signups');
        $target_id = (int) ($target->id ?? 0);
        if (!$activities_t || !$target_id) {
            return;
        }
        $event_date = (string) ($target->event_date ?? '');
        $existing = self::activities_for_sheet($target_id);
        $used = array();
        $keep = array();
        foreach ((array) $source_acts as $i => $src) {
            if (!is_object($src)) {
                continue;
            }
            $match = null;
            foreach ($existing as $ex) {
                $ex_id = (int) $ex->id;
                if (isset($used[$ex_id])) {
                    continue;
                }
                if ((string) ($ex->name ?? '') === (string) ($src->name ?? '')) {
                    $match = $ex;
                    $used[$ex_id] = true;
                    break;
                }
            }
            $slot_start = self::redate_slot_to_event((string) ($src->slot_start ?? ''), $event_date);
            $slot_end = self::redate_slot_to_event((string) ($src->slot_end ?? ''), $event_date);
            $data = array(
                'name'         => (string) ($src->name ?? ''),
                'description'  => (string) ($src->description ?? ''),
                'spots_needed' => max(1, (int) ($src->spots_needed ?? 1)),
                'slot_start'   => $slot_start !== '' ? $slot_start : null,
                'slot_end'     => $slot_end !== '' ? $slot_end : null,
                'donate_prompt'=> empty($src->donate_prompt) ? 0 : 1,
                'sort_order'   => $i,
            );
            if ($match) {
                $wpdb->update($activities_t, $data, array('id' => (int) $match->id));
                $keep[] = (int) $match->id;
            } else {
                $data['sheet_id'] = $target_id;
                $wpdb->insert($activities_t, $data);
                $keep[] = (int) $wpdb->insert_id;
            }
        }
        foreach ($existing as $ex) {
            $ex_id = (int) $ex->id;
            if (in_array($ex_id, $keep, true)) {
                continue;
            }
            if ($signups_t) {
                $wpdb->delete($signups_t, array('activity_id' => $ex_id));
            }
            $wpdb->delete($activities_t, array('id' => $ex_id));
        }
    }

    /**
     * Dated sheets copied from one template.
     *
     * @param int $template_id
     * @return object[]
     */
    public static function instances_for_template($template_id, $lock = false) {
        global $wpdb;
        $template_id = (int) $template_id;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$t || $template_id <= 0) {
            return array();
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$t} WHERE template_id = %d AND is_template = 0" . ($lock ? ' FOR UPDATE' : ''),
            $template_id
        ));
        $out = array();
        foreach ((array) $rows as $row) {
            if (is_object($row) && (int) ($row->template_id ?? 0) === $template_id && empty($row->is_template)) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * Upcoming dates in the series versus upcoming dates with a sheet.
     *
     * @param object      $template
     * @param string|null $today Y-m-d
     * @return array{in_series:int,with_sheet:int,missing:int}
     */
    public static function series_health($template, $today = null) {
        $today = $today ?: (function_exists('current_time') ? current_time('Y-m-d') : date('Y-m-d'));
        $in_series = 0;
        $upcoming = array();
        foreach (self::find_event_ids_for_series_key((string) ($template->series_key ?? '')) as $event_id) {
            $day = substr((string) get_post_meta((int) $event_id, '_EventStartDate', true), 0, 10);
            if ($day !== '' && $day >= $today) {
                $in_series++;
                $upcoming[(int) $event_id] = true;
            }
        }
        $with_sheet = 0;
        foreach (self::instances_for_template((int) ($template->id ?? 0)) as $sheet) {
            if (isset($upcoming[(int) ($sheet->pta_event_id ?? 0)])) {
                $with_sheet++;
            }
        }
        return array(
            'in_series'  => $in_series,
            'with_sheet' => $with_sheet,
            'missing'    => max(0, $in_series - $with_sheet),
        );
    }

    /**
     * What linking a template to a series would change.
     *
     * @param object $template
     * @param string $series_key
     * @return array{add:int[],remove:int[],keep:int[],signups:int}
     */
    public static function plan_series_reconnect($template, $series_key) {
        $wanted = array();
        foreach (self::find_event_ids_for_series_key((string) $series_key) as $event_id) {
            $wanted[(int) $event_id] = true;
        }
        $have = array();
        $remove = array();
        $keep = array();
        $signups = 0;
        foreach (self::instances_for_template((int) ($template->id ?? 0)) as $sheet) {
            $event_id = (int) ($sheet->pta_event_id ?? 0);
            if ($event_id > 0 && isset($wanted[$event_id]) && !isset($have[$event_id]) && (string) ($sheet->status ?? '') !== 'trashed') {
                $have[$event_id] = true;
                $keep[] = (int) $sheet->id;
                continue;
            }
            $remove[] = (int) $sheet->id;
            foreach (self::activities_for_sheet((int) $sheet->id) as $activity) {
                foreach (self::get_signups_for_activity((int) $activity->id) as $signup) {
                    if (is_object($signup) && (int) ($signup->activity_id ?? 0) === (int) $activity->id) {
                        $signups++;
                    }
                }
            }
        }
        $add = array();
        foreach (array_keys($wanted) as $event_id) {
            if (!isset($have[$event_id])) {
                $add[] = (int) $event_id;
            }
        }
        return array('add' => $add, 'remove' => $remove, 'keep' => $keep, 'signups' => $signups);
    }

    /**
     * Point a template at its current series: add sheets for events in the
     * series and delete sheets for events that are not.
     *
     * @param object $template
     * @return array{added:int,removed:int,signups:int}
     */
    public static function reconnect_series($template) {
        $plan = self::plan_series_reconnect($template, (string) ($template->series_key ?? ''));
        foreach ($plan['remove'] as $sheet_id) {
            self::delete_one_sheet($sheet_id);
        }
        $added = 0;
        foreach ($plan['add'] as $event_id) {
            if (self::ensure_instance_for_event($template, $event_id)) {
                $added++;
            }
        }
        return array('added' => $added, 'removed' => count($plan['remove']), 'signups' => (int) $plan['signups']);
    }

    public static function apply_template_to_matching_events($template) {
        $created = 0;
        $event_ids = self::find_event_ids_for_series_key((string) ($template->series_key ?? ''));
        foreach ($event_ids as $event_id) {
            if (self::ensure_instance_for_event($template, $event_id)) {
                $created++;
            }
        }
        return $created;
    }

    /**
     * @param string $series_key
     * @return int[]
     */
    public static function find_event_ids_for_series_key($series_key) {
        $series_key = (string) $series_key;
        if ($series_key === '' || !function_exists('get_posts')) {
            return array();
        }
        $ids = get_posts(array(
            'post_type'      => 'pta_event',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ));
        if ($ids && function_exists('update_meta_cache')) {
            update_meta_cache('post', $ids);
        }
        $matched = array();
        foreach ($ids as $id) {
            $id = (int) $id;
            $cal = function_exists('get_post_meta') ? (string) get_post_meta($id, '_outlook_calendar_id', true) : '';
            $master = function_exists('get_post_meta') ? (string) get_post_meta($id, '_outlook_series_master_id', true) : '';
            $title = function_exists('get_the_title') ? (string) get_the_title($id) : '';
            if (self::event_matches_series_key($series_key, $cal, $master, $title)) {
                $matched[] = $id;
            }
        }
        return $matched;
    }

    public static function pacific_timezone() {
        return 'America/Los_Angeles';
    }

    /**
     * Accept a full datetime or a time-of-day and pin it to the sheet date.
     */
    public static function normalize_slot_datetime($value, $sheet_date = '') {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $value)) {
            return str_replace('T', ' ', substr($value, 0, 16)) . ':00';
        }
        $date_part = '';
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', (string) $sheet_date, $m)) {
            $date_part = $m[1];
        }
        if ($date_part === '') {
            return '';
        }
        if (preg_match('/^(\d{1,2}:\d{2})/', $value, $tm)) {
            $time = $tm[1];
            if (strlen($time) === 4) {
                $time = '0' . $time;
            }
            return $date_part . ' ' . $time . ':00';
        }
        return '';
    }

    /**
     * Keep the clock time, move it onto another occurrence date.
     */
    public static function redate_slot_to_event($slot, $event_date) {
        $slot = trim((string) $slot);
        if ($slot === '') {
            return '';
        }
        if (preg_match('/(\d{2}:\d{2})/', $slot, $m)) {
            return self::normalize_slot_datetime($m[1], $event_date);
        }
        return self::normalize_slot_datetime($slot, $event_date);
    }

    /**
     * @return array{start:?string,end:?string}
     */
    public static function slot_bounds($sheet, $activity) {
        $start = '';
        $end = '';
        if (is_object($activity)) {
            $start = isset($activity->slot_start) ? trim((string) $activity->slot_start) : '';
            $end = isset($activity->slot_end) ? trim((string) $activity->slot_end) : '';
        }
        if ($start === '' && is_object($sheet) && !empty($sheet->event_date)) {
            $start = (string) $sheet->event_date;
        }
        if ($start !== '' && $end === '') {
            $ts = strtotime($start);
            $end = $ts ? date('Y-m-d H:i:s', $ts + HOUR_IN_SECONDS) : '';
        }
        return array(
            'start' => $start !== '' ? $start : null,
            'end'   => $end !== '' ? $end : null,
        );
    }

    public static function slot_time_label($sheet, $activity) {
        $bounds = self::slot_bounds($sheet, $activity);
        if (empty($bounds['start'])) {
            return '';
        }
        try {
            $tz = new DateTimeZone(self::pacific_timezone());
            $start = new DateTime($bounds['start'], $tz);
            $label = $start->format('g:i A');
            if (!empty($bounds['end'])) {
                $end = new DateTime($bounds['end'], $tz);
                $label .= ' – ' . $end->format('g:i A');
            }
            return $label;
        } catch (Exception $e) {
            return '';
        }
    }

    /**
     * Calendar date of the shift, in Pacific Time.
     */
    public static function slot_date_label($sheet, $activity) {
        $bounds = self::slot_bounds($sheet, $activity);
        if (empty($bounds['start'])) {
            return '';
        }
        try {
            $start = new DateTime($bounds['start'], new DateTimeZone(self::pacific_timezone()));
            return $start->format('F j, Y');
        } catch (Exception $e) {
            return '';
        }
    }

    /**
     * Unix time for a Pacific wall-clock slot. Stored values have no
     * timezone, and WordPress runs PHP in UTC, so strtotime() would
     * shift the reminder by seven or eight hours.
     *
     * @param string $start
     * @return int
     */
    public static function slot_start_timestamp($start) {
        $start = trim((string) $start);
        if ($start === '') {
            return 0;
        }
        try {
            $dt = new DateTime($start, new DateTimeZone(self::pacific_timezone()));
            return $dt->getTimestamp();
        } catch (Exception $e) {
            return 0;
        }
    }

    /**
     * True when a shift should get a reminder on this sweep.
     * With one lead (the default, two hours) that is the whole window.
     * With several leads, only the band the shift is in right now is due,
     * so a 2-day note and a 2-hour note go out on different sweeps.
     *
     * @param string   $start
     * @param int      $now_ts
     * @param int|null $window_seconds Null uses the saved schedule.
     */
    public static function reminder_is_due($start, $now_ts, $window_seconds = null) {
        if ($window_seconds === null) {
            return self::reminder_due_seconds($start, $now_ts) > 0;
        }
        $start_ts = self::slot_start_timestamp($start);
        if ($start_ts <= 0 || $now_ts <= 0 || (int) $window_seconds <= 0) {
            return false;
        }
        $delta = $start_ts - (int) $now_ts;
        return $delta > 0 && $delta <= (int) $window_seconds;
    }

    /**
     * Lead, in seconds, of the reminder that should send now. 0 when none.
     *
     * @param string     $start
     * @param int        $now_ts
     * @param array|null $schedule
     * @return int
     */
    public static function reminder_due_seconds($start, $now_ts, $schedule = null) {
        if ($schedule === null) {
            $schedule = self::reminder_schedule();
        }
        $leads = array();
        foreach ((array) $schedule as $row) {
            $seconds = (int) ($row['seconds'] ?? 0);
            if ($seconds > 0) {
                $leads[$seconds] = true;
            }
        }
        if (!$leads) {
            return 0;
        }
        $leads = array_keys($leads);
        rsort($leads, SORT_NUMERIC);
        $start_ts = self::slot_start_timestamp($start);
        if ($start_ts <= 0 || (int) $now_ts <= 0) {
            return 0;
        }
        $delta = $start_ts - (int) $now_ts;
        if ($delta <= 0) {
            return 0;
        }
        $count = count($leads);
        for ($i = 0; $i < $count; $i++) {
            $outer = (int) $leads[$i];
            $inner = ($i + 1 < $count) ? (int) $leads[$i + 1] : 0;
            if ($delta <= $outer && $delta > $inner) {
                return $outer;
            }
        }
        return 0;
    }

    public static function reminders_enabled() {
        if (!class_exists('Azure_Settings')) {
            return true;
        }
        $value = Azure_Settings::get_setting('volunteer_reminder_enabled', '1');
        return (string) $value !== '0';
    }

    /**
     * Farthest reminder lead. 0 when reminders are off.
     *
     * @return int seconds
     */
    public static function reminder_lead_seconds() {
        if (!self::reminders_enabled()) {
            return 0;
        }
        $max = 0;
        foreach (self::reminder_schedule() as $row) {
            $max = max($max, (int) $row['seconds']);
        }
        return $max;
    }

    /**
     * The single lead saved before reminders became a list.
     * A signup flagged reminder_sent under that system already got this one.
     *
     * @return int seconds
     */
    public static function legacy_reminder_seconds() {
        $amount = 2;
        $unit = 'hours';
        if (class_exists('Azure_Settings')) {
            $amount = (int) Azure_Settings::get_setting('volunteer_reminder_amount', 2);
            $unit = (string) Azure_Settings::get_setting('volunteer_reminder_unit', 'hours');
        }
        $row = self::normalize_reminder_schedule(array(array(
            'amount' => $amount > 0 ? $amount : 2,
            'unit'   => $unit,
        )));
        return $row ? (int) $row[0]['seconds'] : (2 * HOUR_IN_SECONDS);
    }

    /**
     * @param mixed $raw JSON list or an array of amount/unit rows
     * @return array<int, array{amount:int,unit:string}>
     */
    public static function decode_reminder_schedule($raw) {
        if (is_array($raw)) {
            return $raw;
        }
        $raw = (string) $raw;
        if ($raw === '') {
            return array();
        }
        if (function_exists('wp_unslash')) {
            $raw = wp_unslash($raw);
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : array();
    }

    /**
     * Drop duplicates, clamp each lead to 1–30 hours or days, keep at most 8.
     *
     * @param mixed $rows
     * @return array<int, array{amount:int,unit:string,seconds:int}>
     */
    public static function normalize_reminder_schedule($rows) {
        if (!is_array($rows)) {
            return array();
        }
        $out = array();
        $seen = array();
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $amount = (int) ($row['amount'] ?? 0);
            $unit = (($row['unit'] ?? '') === 'days') ? 'days' : 'hours';
            if ($amount < 1) {
                $amount = 1;
            }
            if ($amount > 30) {
                $amount = 30;
            }
            $seconds = $amount * ($unit === 'days' ? DAY_IN_SECONDS : HOUR_IN_SECONDS);
            if (isset($seen[$seconds])) {
                continue;
            }
            $seen[$seconds] = true;
            $out[] = array(
                'amount'  => $amount,
                'unit'    => $unit,
                'seconds' => $seconds,
            );
            if (count($out) >= 8) {
                break;
            }
        }
        return $out;
    }

    /**
     * @return array<int, array{amount:int,unit:string,seconds:int}>
     */
    public static function reminder_schedule() {
        $items = array();
        if (class_exists('Azure_Settings')) {
            $items = self::normalize_reminder_schedule(
                self::decode_reminder_schedule(Azure_Settings::get_setting('volunteer_reminder_schedule', ''))
            );
        }
        if ($items) {
            return $items;
        }
        $legacy = self::legacy_reminder_seconds();
        $unit = ($legacy % DAY_IN_SECONDS === 0) ? 'days' : 'hours';
        $amount = (int) ($legacy / ($unit === 'days' ? DAY_IN_SECONDS : HOUR_IN_SECONDS));
        return self::normalize_reminder_schedule(array(array(
            'amount' => $amount > 0 ? $amount : 2,
            'unit'   => $unit,
        )));
    }

    /**
     * Lead keys already mailed for this signup.
     * The old reminder_sent flag counts as the single lead that existed then.
     *
     * @param object $signup
     * @return array<int, true>
     */
    public static function reminder_sent_keys($signup) {
        $raw = is_object($signup) ? (string) ($signup->reminders_sent ?? '') : '';
        $keys = array();
        foreach (explode(',', $raw) as $part) {
            $part = (int) trim($part);
            if ($part > 0) {
                $keys[$part] = true;
            }
        }
        if (is_object($signup) && !empty($signup->reminder_sent) && !$keys) {
            $legacy = self::legacy_reminder_seconds();
            if ($legacy > 0) {
                $keys[$legacy] = true;
            }
        }
        return $keys;
    }

    public static function reminder_settings() {
        $enabled = self::reminders_enabled();
        $schedule = self::reminder_schedule();
        $first = $schedule ? $schedule[0] : array('amount' => 2, 'unit' => 'hours', 'seconds' => 2 * HOUR_IN_SECONDS);
        return array(
            'enabled'  => $enabled,
            'amount'   => (int) $first['amount'],
            'unit'     => (string) $first['unit'],
            'schedule' => $schedule,
        );
    }

    public static function site_name() {
        $name = function_exists('get_bloginfo') ? trim((string) get_bloginfo('name')) : '';
        return $name !== '' ? $name : __('PTA', 'azure-plugin');
    }

    /**
     * @return array<string, array>
     */
    public static function default_messages() {
        return Azure_Email_Messages::catalog();
    }

    public static function message_overrides() {
        return Azure_Email_Messages::overrides();
    }

    public static function message_for($key) {
        return Azure_Email_Messages::message_for($key);
    }

    public static function apply_message_tokens($text, array $vars) {
        return Azure_Email_Messages::apply($text, $vars);
    }

    public static function reminder_subject() {
        $msg = self::message_for('volunteer_reminder');
        $vars = self::notice_vars('', '', null, array(), '', '');
        return self::apply_message_tokens($msg['subject'], $vars);
    }

    /**
     * @param string $param
     * @param string $token
     * @return string
     */
    private static function token_url($param, $token) {
        return function_exists('add_query_arg')
            ? (string) add_query_arg($param, $token, home_url('/'))
            : (string) home_url('/?' . $param . '=' . rawurlencode($token));
    }

    /**
     * https URL of this person's private shift feed.
     *
     * @param int $user_id
     * @return string
     */
    public static function calendar_feed_url($user_id) {
        $user_id = (int) $user_id;
        if ($user_id <= 0 || !function_exists('home_url')) {
            return '';
        }
        $token = self::calendar_token_for_user($user_id);
        if ($token === '') {
            return '';
        }
        return self::token_url('pta_volunteer_ics', $token);
    }

    /**
     * @param string $feed_url
     * @return string
     */
    public static function webcal_url($feed_url) {
        return (string) preg_replace('#^https?://#', 'webcal://', (string) $feed_url);
    }

    /**
     * Link for the email Subscribe button: an https page that offers the
     * private feed to each calendar app. Gmail, Outlook on the web and most
     * phone mail apps drop a webcal:// href, which leaves a dead button.
     *
     * @param int $user_id
     * @return string
     */
    public static function calendar_subscribe_url($user_id) {
        $user_id = (int) $user_id;
        if ($user_id <= 0 || !function_exists('home_url') || self::is_teen_user($user_id)) {
            return '';
        }
        $token = self::calendar_token_for_user($user_id);
        if ($token === '') {
            return '';
        }
        return self::token_url('pta_volunteer_subscribe', $token);
    }

    /**
     * @param object|null $sheet
     * @param object[]    $activities
     * @param int         $user_id
     * @return array<string, string>
     */
    public static function notice_vars($user_name, $intro, $sheet, $activities, $event_title = '', $event_url = '', $user_id = 0) {
        $event_name = trim((string) $event_title);
        if ($event_name === '' && is_object($sheet)) {
            $event_name = trim((string) ($sheet->title ?? ''));
        }

        $shift_items = array();
        foreach ((array) $activities as $act) {
            if (is_string($act)) {
                $shift_items[] = '<li style="margin:0 0 6px 0;">' . self::email_text($act) . '</li>';
                continue;
            }
            if (!is_object($act)) {
                continue;
            }
            $date = self::slot_date_label($sheet, $act);
            $time = self::slot_time_label($sheet, $act);
            $when = $date;
            if ($time !== '') {
                $when = $when !== '' ? $when . ', ' . $time . ' Pacific Time' : $time . ' Pacific Time';
            }
            $line = self::email_text($act->name);
            if ($when !== '') {
                $line .= ' — ' . self::email_text($when);
            }
            $shift_items[] = '<li style="margin:0 0 6px 0;">' . $line . '</li>';
        }

        $location = '';
        if (is_object($sheet) && !empty($sheet->event_location)) {
            $location = '<p style="margin:0 0 16px 0;font-size:15px;line-height:1.5;color:#3c434a;">Location: ' . self::email_text($sheet->event_location) . '</p>';
        }
        $event_url = trim((string) $event_url);
        $event_link = '';
        if ($event_url !== '') {
            $safe_url = self::email_text($event_url);
            $event_link = '<p style="margin:0 0 16px 0;font-size:15px;line-height:1.5;color:#3c434a;"><a href="' . $safe_url . '" style="color:#0073aa;">View the event</a></p>';
        }
        $subscribe = self::calendar_subscribe_url($user_id);
        $subscribe_button = '';
        if ($subscribe !== '') {
            $safe_sub = self::email_text($subscribe);
            $subscribe_button = '<p style="text-align:center;margin:24px 0;">'
                . '<a href="' . $safe_sub . '" style="display:inline-block;padding:14px 28px;background:#0078d4;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:600;font-size:15px;">Subscribe</a>'
                . '</p>'
                . '<p style="margin:0 0 16px 0;font-size:15px;line-height:1.5;color:#3c434a;">Subscribe once. Your calendar checks this private link and adds or drops shifts when you sign up or cancel.</p>';
        } elseif (self::is_teen_user($user_id)) {
            // Teens have no account page, so the button slot carries their cancel link instead.
            $user_name = __('there', 'azure-plugin');
            $subscribe_button = self::teen_cancel_links($user_id, $activities);
        }

        return array(
            'name'              => (string) $user_name,
            'intro'             => (string) $intro,
            'event'             => $event_name,
            'shifts'            => $shift_items ? '<ul style="margin:0 0 16px 20px;padding:0;font-size:15px;line-height:1.5;color:#3c434a;">' . implode('', $shift_items) . '</ul>' : '',
            'location'          => $location,
            'event_link'        => $event_link,
            'event_url'         => $event_url,
            'subscribe_url'     => $subscribe,
            'subscribe_button'  => $subscribe_button,
            'site_name'         => self::site_name(),
        );
    }

    private static function email_text($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    public static function is_teen_user($user_id) {
        return class_exists('Azure_Teen_Volunteer') && Azure_Teen_Volunteer::is_teen_id($user_id);
    }

    /**
     * @param object[] $activities
     */
    private static function teen_cancel_links($user_id, $activities) {
        $acts = array_values(array_filter((array) $activities, function ($a) {
            return is_object($a) && !empty($a->id);
        }));
        if (!$acts) {
            return '';
        }
        $out = '';
        foreach ($acts as $act) {
            $label = count($acts) > 1
                /* translators: %s: activity name */
                ? sprintf(__('Cancel %s', 'azure-plugin'), (string) $act->name)
                : __('Cancel my sign-up', 'azure-plugin');
            $out .= '<p style="text-align:center;margin:24px 0;">'
                . '<a href="' . self::email_text(Azure_Teen_Volunteer::cancel_url($user_id, (int) $act->id)) . '" style="display:inline-block;padding:14px 28px;background:#ffffff;color:#b32d2e;border:1px solid #b32d2e;text-decoration:none;border-radius:6px;font-weight:600;font-size:15px;">' . self::email_text($label) . '</a>'
                . '</p>';
        }
        return $out . '<p style="margin:0 0 16px 0;font-size:15px;line-height:1.5;color:#3c434a;">' . self::email_text(__('Can\'t make it? Use this link to free up your spot for someone else. Please keep it private.', 'azure-plugin')) . '</p>';
    }

    public static function volunteer_notice($user_name, $intro, $sheet, $activities, $event_title = '', $event_url = '', $user_id = 0) {
        $vars = self::notice_vars($user_name, $intro, $sheet, $activities, $event_title, $event_url, $user_id);
        return Azure_Email_Messages::render('volunteer_confirmation', $vars)[1];
    }

    /**
     * @return array{0:string,1:string} subject, body
     */
    public static function compose_volunteer_message($key, $user_name, $sheet, $activities, $event_title = '', $event_url = '', $user_id = 0) {
        $msg = self::message_for($key);
        if (!$msg) {
            $key = 'volunteer_confirmation';
            $msg = self::default_messages()[$key];
        }
        $intro = isset($msg['intro']) ? (string) $msg['intro'] : '';
        $vars = self::notice_vars($user_name, $intro, $sheet, $activities, $event_title, $event_url, $user_id);
        return Azure_Email_Messages::render($key, $vars);
    }

    public static function build_slot_ics($sheet, $activity, $user = null) {
        $event = self::slot_vevent($sheet, $activity, $user);
        if ($event === '') {
            return '';
        }
        return self::wrap_calendar(array($event));
    }

    /**
     * One VEVENT for a shift. UID stays stable so a calendar subscription
     * updates the same event instead of adding a duplicate.
     *
     * @param object|null $sheet
     * @param object|null $activity
     * @param object|null $user
     * @return string
     */
    public static function slot_vevent($sheet, $activity, $user = null) {
        $bounds = self::slot_bounds($sheet, $activity);
        if (empty($bounds['start'])) {
            return '';
        }
        $tz_name = self::pacific_timezone();
        try {
            $tz = new DateTimeZone($tz_name);
            $start = new DateTime($bounds['start'], $tz);
            $end = !empty($bounds['end'])
                ? new DateTime($bounds['end'], $tz)
                : (clone $start)->modify('+1 hour');
            $utc = new DateTimeZone('UTC');
            $start->setTimezone($utc);
            $end->setTimezone($utc);
        } catch (Exception $e) {
            return '';
        }
        $host = 'localhost';
        if (function_exists('home_url')) {
            $parsed = parse_url(home_url(), PHP_URL_HOST);
            if (is_string($parsed) && $parsed !== '') {
                $host = $parsed;
            }
        }
        $uid = 'pta-volunteer-' . (int) ($activity->id ?? 0) . '-' . (int) ($user ? $user->ID : 0) . '@' . $host;
        $summary = trim(($sheet && $sheet->title ? $sheet->title . ': ' : '') . ($activity->name ?? 'Volunteer'));
        $location = ($sheet && !empty($sheet->event_location)) ? (string) $sheet->event_location : '';
        $desc = trim((string) ($activity->description ?? ''));
        $esc = function ($s) {
            return preg_replace(
                array('/\\\\/', '/,/', '/;/', "/\r\n|\r|\n/"),
                array('\\\\', '\\,', '\\;', '\\n'),
                (string) $s
            );
        };
        $lines = array(
            'BEGIN:VEVENT',
            'UID:' . $uid,
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'DTSTART:' . $start->format('Ymd\THis\Z'),
            'DTEND:' . $end->format('Ymd\THis\Z'),
            'SUMMARY:' . $esc($summary),
            'DESCRIPTION:' . $esc($desc !== '' ? $desc : $summary),
            'LOCATION:' . $esc($location),
            'END:VEVENT',
        );
        return implode("\r\n", $lines);
    }

    /**
     * @param string[] $events VEVENT blocks.
     * @param string   $name
     * @return string
     */
    public static function wrap_calendar(array $events, $name = '') {
        $lines = array(
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//PTA Tools//Volunteer Slot//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
        );
        $name = trim((string) $name);
        if ($name !== '') {
            $lines[] = 'X-WR-CALNAME:' . $name;
        }
        foreach ($events as $event) {
            $event = trim((string) $event);
            if ($event !== '') {
                $lines[] = $event;
            }
        }
        $lines[] = 'END:VCALENDAR';
        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * Everything behind one person's private feed link: their shifts plus,
     * when the RSVP module is on, the events they RSVP'd to.
     *
     * @param int         $user_id
     * @param object|null $user
     * @return string
     */
    public static function feed_ics_for_user($user_id, $user = null) {
        $events = self::shift_vevents(self::signups_for_user($user_id), $user);
        if (class_exists('Azure_Event_Rsvp')) {
            $events = array_merge($events, Azure_Event_Rsvp::feed_vevents_for_user((int) $user_id));
        }
        return self::wrap_calendar($events, 'Volunteering');
    }

    /**
     * Personal feed of the shifts this person is still signed up for.
     *
     * @param array<int,array{sheet:object,activity:object}> $rows
     * @param object|null $user
     * @param DateTimeInterface|string|null $now
     * @return string
     */
    public static function build_feed_ics(array $rows, $user = null, $now = null) {
        return self::wrap_calendar(self::shift_vevents($rows, $user, $now), 'Volunteering');
    }

    /**
     * @param array<int,array{sheet:object,activity:object}> $rows
     * @param object|null $user
     * @param DateTimeInterface|string|null $now
     * @return string[] VEVENT blocks for shifts that have not ended.
     */
    public static function shift_vevents(array $rows, $user = null, $now = null) {
        $events = array();
        foreach ($rows as $row) {
            $sheet = isset($row['sheet']) ? $row['sheet'] : null;
            $activity = isset($row['activity']) ? $row['activity'] : null;
            if (!$activity) {
                continue;
            }
            if (!self::slot_is_upcoming($sheet, $activity, $now)) {
                continue;
            }
            $event = self::slot_vevent($sheet, $activity, $user);
            if ($event !== '') {
                $events[] = $event;
            }
        }
        return $events;
    }

    /**
     * A shift is still on the calendar when its end (or start) has not passed.
     *
     * @param object|null $sheet
     * @param object|null $activity
     * @param DateTimeInterface|string|null $now
     * @return bool
     */
    public static function slot_is_upcoming($sheet, $activity, $now = null) {
        $bounds = self::slot_bounds($sheet, $activity);
        $mark = !empty($bounds['end']) ? $bounds['end'] : ($bounds['start'] ?? '');
        if ($mark === '') {
            return false;
        }
        try {
            $tz = new DateTimeZone(self::pacific_timezone());
            $end = new DateTimeImmutable($mark, $tz);
            if ($now instanceof DateTimeImmutable) {
                $current = $now->setTimezone($tz);
            } elseif ($now instanceof DateTime) {
                $current = DateTimeImmutable::createFromMutable($now)->setTimezone($tz);
            } elseif (is_string($now) && $now !== '') {
                $current = new DateTimeImmutable($now, $tz);
            } else {
                $current = new DateTimeImmutable('now', $tz);
            }
        } catch (Exception $e) {
            return false;
        }
        return $end >= $current;
    }

    /**
     * School year runs Aug 1 through the following Aug 1.
     *
     * @param DateTimeInterface|string|null $now
     * @return array{from:string,until:string,label:string,today:string}
     */
    public static function school_year_bounds($now = null) {
        $tz = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('America/Los_Angeles');
        try {
            if ($now instanceof DateTimeImmutable) {
                $current = $now->setTimezone($tz);
            } elseif ($now instanceof DateTime) {
                $current = DateTimeImmutable::createFromMutable($now)->setTimezone($tz);
            } elseif (is_string($now) && $now !== '') {
                $current = new DateTimeImmutable($now, $tz);
            } else {
                $current = new DateTimeImmutable('now', $tz);
            }
        } catch (Exception $e) {
            $current = new DateTimeImmutable('now', $tz);
        }
        $month = (int) $current->format('n');
        $year = (int) $current->format('Y');
        $start_year = ($month >= 8) ? $year : ($year - 1);
        return array(
            'from'  => sprintf('%04d-08-01 00:00:00', $start_year),
            'until' => sprintf('%04d-08-01 00:00:00', $start_year + 1),
            'today' => $current->format('Y-m-d') . ' 00:00:00',
            'label' => $start_year . '–' . ($start_year + 1),
        );
    }

    /**
     * @param string   $title
     * @param string[] $teachers
     * @param string[] $grades
     * @return array{teacher:string,grade:string}
     */
    public static function audience_from_title($title, array $teachers, array $grades) {
        $title = trim((string) $title);
        $teacher = '';
        $grade = '';
        $parts = preg_split('/\s+[\x{2013}\x{2014}-]\s+/u', $title, 2);
        $left = (is_array($parts) && count($parts) === 2) ? trim((string) $parts[0]) : '';
        if ($left !== '') {
            $left_grade = self::match_label($left, $grades);
            $left_teacher = self::match_label($left, $teachers);
            if ($left_grade !== '' && $left_teacher === '') {
                $grade = $left_grade;
            } elseif ($left_teacher !== '') {
                $teacher = $left_teacher;
            } elseif (!$teachers && !self::looks_like_grade($left, $grades)) {
                $teacher = $left;
            }
        }
        if ($grade === '') {
            $grade = self::grade_from_title($title, $grades);
        }
        return array('teacher' => $teacher, 'grade' => $grade);
    }

    /**
     * Activity name before " - Teacher", otherwise the full title.
     * "Math Adventures - Example" groups as Math Adventures.
     *
     * @param string $title
     * @return string
     */
    public static function opportunity_group_label($title) {
        $title = trim((string) $title);
        $parts = preg_split('/\s+[\x{2013}\x{2014}-]\s+/u', $title, 2);
        if (is_array($parts) && count($parts) === 2 && trim((string) $parts[0]) !== '') {
            return trim((string) $parts[0]);
        }
        return $title;
    }

    /**
     * Event name shown before the role on a signup row, e.g. "Example Signup"
     * for the event "Example Signup - Math Adventures" under the Math Adventures
     * group. Dash-separated parts that repeat the group are dropped; '' means
     * the event adds nothing beyond the group.
     *
     * @param string $group       Group heading ('' when the list is not grouped).
     * @param string $event_title Linked event title.
     * @param string $sheet_title Sheet title, used when there is no event.
     * @return string
     */
    public static function opportunity_event_label($group, $event_title, $sheet_title = '') {
        $group = trim((string) $group);
        $source = trim((string) $event_title);
        if ($source === '') {
            $source = trim((string) $sheet_title);
        }
        if ($source === '') {
            return '';
        }
        if ($group === '') {
            return $source;
        }
        $parts = preg_split('/\s+[\x{2013}\x{2014}-]\s+/u', $source);
        $keep = array();
        foreach ((array) $parts as $part) {
            $part = trim((string) $part);
            if ($part !== '' && strcasecmp($part, $group) !== 0) {
                $keep[] = $part;
            }
        }
        if ($keep || trim((string) $event_title) === '') {
            return implode(' - ', $keep);
        }
        return self::opportunity_event_label($group, '', $sheet_title);
    }

    /**
     * @param object $sheet
     * @return bool
     */
    public static function sheet_is_general($sheet) {
        $teacher = trim((string) ($sheet->teacher ?? ''));
        $grade = trim((string) ($sheet->grade ?? ''));
        return $teacher === '' && $grade === '';
    }

    /**
     * A sheet matches when some child fits every value that is set.
     * Blank grade and teacher is a general sheet and matches everyone.
     *
     * @param object $sheet
     * @param array<int,array{grade?:string,teacher?:string}> $children
     * @return bool
     */
    public static function sheet_matches_children($sheet, array $children) {
        if (self::sheet_is_general($sheet)) {
            return true;
        }
        $teacher = trim((string) ($sheet->teacher ?? ''));
        $grade = trim((string) ($sheet->grade ?? ''));
        foreach ($children as $child) {
            if (!is_array($child)) {
                continue;
            }
            $child_teacher = trim((string) ($child['teacher'] ?? ''));
            $child_grade = trim((string) ($child['grade'] ?? ''));
            $teacher_ok = $teacher === '' || self::names_match($teacher, $child_teacher);
            $grade_ok = $grade === '' || self::names_match($grade, $child_grade);
            if ($teacher_ok && $grade_ok) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string   $value
     * @param string[] $allowed Empty allows any trimmed value.
     * @param int      $max
     * @return string
     */
    public static function sanitize_audience_value($value, array $allowed, $max = 191) {
        $value = function_exists('sanitize_text_field')
            ? sanitize_text_field((string) $value)
            : trim(strip_tags((string) $value));
        if ($value === '') {
            return '';
        }
        if ($allowed) {
            return self::match_label($value, $allowed);
        }
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, (int) $max);
        }
        return substr($value, 0, (int) $max);
    }

    /**
     * @param string   $value
     * @param string[] $options
     * @return string The option's original spelling, or ''.
     */
    public static function match_label($value, array $options) {
        $needle = self::norm_name($value);
        if ($needle === '') {
            return '';
        }
        foreach ($options as $option) {
            $option = (string) $option;
            if (self::norm_name($option) === $needle) {
                return $option;
            }
        }
        return '';
    }

    /**
     * @param string $a
     * @param string $b
     * @return bool
     */
    public static function names_match($a, $b) {
        $a = self::norm_name($a);
        $b = self::norm_name($b);
        return $a !== '' && $a === $b;
    }

    /**
     * @param string $value
     * @return string
     */
    public static function norm_name($value) {
        $value = strtolower(trim((string) $value));
        $value = preg_replace('/\b(miss|mrs|ms|mr|dr)\.?\s*/u', ' ', $value);
        $value = preg_replace("/['’]s$/", '', (string) $value);
        $value = preg_replace('/\s+/', ' ', (string) $value);
        return trim((string) $value);
    }

    /**
     * @param string   $value
     * @param string[] $grades
     * @return bool
     */
    public static function looks_like_grade($value, array $grades) {
        $value = trim((string) $value);
        if ($value === '') {
            return false;
        }
        if (self::match_label($value, $grades) !== '') {
            return true;
        }
        return (bool) preg_match('/^grade\s+\S+$/i', $value);
    }

    /**
     * Grade is assigned only when the title says it plainly. A range such
     * as K-3 is left blank, and a bare number is not treated as a grade.
     *
     * @param string   $title
     * @param string[] $grades
     * @return string
     */
    public static function grade_from_title($title, array $grades) {
        $title = (string) $title;
        if (preg_match('/\b(?:prek|pre-k|k|\d{1,2})\s*[-–—]\s*(?:prek|pre-k|k|\d{1,2})\b/i', $title)) {
            return '';
        }
        $grades = array_values(array_filter(array_map('strval', $grades), 'strlen'));
        usort($grades, function ($a, $b) {
            return strlen($b) - strlen($a);
        });
        foreach ($grades as $grade) {
            if (preg_match('/^\d+$/', $grade)) {
                if (preg_match('/\bgrade\s+' . preg_quote($grade, '/') . '\b/i', $title)) {
                    return $grade;
                }
                continue;
            }
            if (preg_match('/\b' . preg_quote($grade, '/') . '\b/i', $title)) {
                return $grade;
            }
        }
        return '';
    }

    public static function user_signed_up($activity_id, $user_id) {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_signups');
        return $t ? (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$t} WHERE activity_id = %d AND user_id = %d",
            $activity_id,
            $user_id
        )) : false;
    }

    // ──────────────────────────────────────────────
    // Admin AJAX — save sheet + activities
    // ──────────────────────────────────────────────

    /** Page / new sheet access only. Existing records need user_can_manage_sheet(). */
    public static function user_can_manage_sheets() {
        return self::user_can_manage_all_sheets()
            || (function_exists('current_user_can') && current_user_can('pta_volunteer_assigned') && get_current_user_id() > 0);
    }

    public static function user_can_manage_all_sheets() {
        return function_exists('current_user_can') && (current_user_can('manage_options') || current_user_can('pta_volunteer_all'));
    }

    /**
     * Pass a stored sheet, never posted creator IDs or event membership.
     * Additional organizers need a trusted sheet-ID → WP user-ID mapping
     * via pta_volunteer_sheet_user_assigned; the table only has created_by.
     */
    public static function user_can_manage_sheet($sheet) {
        if (!is_object($sheet) || (int) ($sheet->id ?? 0) <= 0) {
            return false;
        }
        if (self::user_can_manage_all_sheets()) {
            return true;
        }
        // A template save always rewrites other dates, including future syncs.
        if (!empty($sheet->is_template) || ($sheet->status ?? '') === 'trashed' || !self::user_can_manage_sheets()) {
            return false;
        }
        $user_id = (int) get_current_user_id();
        return (int) ($sheet->created_by ?? 0) === $user_id
            || true === apply_filters('pta_volunteer_sheet_user_assigned', false, (int) $sheet->id, $user_id);
    }

    public static function can_link_event($event_id) {
        return self::user_can_manage_all_sheets()
            || (self::user_can_manage_sheets() && class_exists('Azure_Event_CPT')
                && Azure_Event_CPT::assigned_to_current_user($event_id, 'pta_volunteer_assigned'));
    }

    public function ajax_save_sheet() {
        check_ajax_referer('azure_plugin_nonce', 'nonce');
        if (!self::user_can_manage_sheets()) {
            wp_send_json_error('Permission denied.');
        }

        global $wpdb;
        $sheets_t = Azure_Database::get_table_name('volunteer_sheets');
        $activities_t = Azure_Database::get_table_name('volunteer_activities');
        $sheet_id    = absint($_POST['sheet_id'] ?? 0);
        $existing_sheet = $sheet_id ? self::get_sheet($sheet_id) : null;
        if (($sheet_id && !self::user_can_manage_sheet($existing_sheet))
            || ((!empty($_POST['is_recurring']) || !empty($_POST['apply_to_series'])) && !self::user_can_manage_all_sheets())) {
            wp_send_json_error('Permission denied.', 403);
        }
        self::ensure_recurring_columns();
        self::ensure_audience_columns();
        self::ensure_group_columns();
        self::ensure_donate_columns();

        $title       = sanitize_text_field($_POST['title'] ?? '');
        $description = sanitize_textarea_field($_POST['description'] ?? '');
        // `pta_event_id` is the new field; accept the legacy `tec_event_id` POST
        // key too so any cached admin JS keeps working until the next refresh.
        $is_recurring = !empty($_POST['is_recurring']);
        $assign      = $is_recurring ? true : !empty($_POST['assign_to_event']);
        $event_choice = isset($_POST['pta_event_id']) ? wp_unslash($_POST['pta_event_id']) : ($_POST['tec_event_id'] ?? '0');
        $event_date  = sanitize_text_field($_POST['event_date'] ?? '');
        $event_loc   = sanitize_text_field($_POST['event_location'] ?? '');
        $status      = in_array($_POST['status'] ?? '', array('open', 'closed'), true) ? $_POST['status'] : 'open';
        $grade_options = class_exists('Azure_Product_Fields_Module')
            ? Azure_Product_Fields_Module::get_grade_options()
            : array();
        $teacher_options = class_exists('Azure_Product_Fields_Module')
            ? Azure_Product_Fields_Module::get_teacher_options()
            : array();
        $grade = self::sanitize_audience_value($_POST['grade'] ?? '', $grade_options, 50);
        $teacher = self::sanitize_audience_value($_POST['teacher'] ?? '', $teacher_options, 191);

        if (empty($title)) {
            wp_send_json_error('Title is required.');
        }

        $new_event_title = sanitize_text_field($_POST['new_event_title'] ?? '');
        $event_id = 0;
        // Resolve permissions before resolve_assigned_event_id can publish a post.
        if ($assign && !$is_recurring) {
            $event_choice = is_scalar($event_choice) ? trim((string) $event_choice) : '';
            if (in_array($event_choice, array('__new__', 'new'), true)) {
                if (!current_user_can('manage_options') && !current_user_can('publish_posts')) {
                    wp_send_json_error('Permission denied.', 403);
                }
            } elseif (absint($event_choice) !== (int) ($existing_sheet->pta_event_id ?? 0)
                && !self::can_link_event(absint($event_choice))) {
                wp_send_json_error('Permission denied.', 403);
            }
        }
        if ($is_recurring) {
            $event_id = absint($event_choice);
            if (!$event_id || (function_exists('get_post_type') && get_post_type($event_id) !== 'pta_event')) {
                wp_send_json_error('Pick an existing event in the series. Recurring sheets cannot create a new event.');
            }
        } else {
            $event_id = self::resolve_assigned_event_id(
                $assign,
                $event_choice,
                $new_event_title !== '' ? $new_event_title : $title,
                $event_date,
                $event_loc
            );
            if ($assign && $event_id <= 0) {
                wp_send_json_error('Select an event or create a new one.');
            }
        }

        // Auto-populate from the linked pta_event if the admin picked one.
        // Meta keys (_EventStartDate, _EventVenueID) are inherited from TEC's
        // schema so this is a straight read regardless of legacy origin.
        if ($event_id) {
            $event_post = get_post($event_id);
            if ($event_post && in_array($event_post->post_type, array('pta_event', 'tribe_events'), true)) {
                if (empty($title)) {
                    $title = $event_post->post_title;
                }
                $start = get_post_meta($event_id, '_EventStartDate', true);
                if ($start) {
                    $event_date = $start;
                }
                $venue_id = get_post_meta($event_id, '_EventVenueID', true);
                if ($venue_id && empty($event_loc)) {
                    $event_loc = get_the_title($venue_id);
                }
            }
        }

        $editing_instance = $existing_sheet && empty($existing_sheet->is_template) && !empty($existing_sheet->template_id);
        $make_template = $is_recurring && !$editing_instance;

        $data = array(
            'title'          => $title,
            'description'    => $description,
            'pta_event_id'   => $make_template ? 0 : $event_id,
            'event_date'     => $make_template ? null : ($event_date ?: null),
            'event_location' => $event_loc,
            'grade'          => $grade,
            'teacher'        => $teacher,
            'status'         => $status,
            'allow_group'    => empty($_POST['allow_group']) ? 0 : 1,
            'allow_teen'     => empty($_POST['allow_teen']) ? 0 : 1,
            'donate_url'     => self::sanitize_donate_url(wp_unslash($_POST['donate_url'] ?? '')),
            'donate_label'   => sanitize_text_field(wp_unslash($_POST['donate_label'] ?? '')),
            'donate_amounts' => implode(',', self::parse_donate_amounts(sanitize_text_field(wp_unslash($_POST['donate_amounts'] ?? '')))),
        );
        if ($make_template) {
            $series_key = self::series_key_for_event($event_id);
            if ($series_key === '') {
                wp_send_json_error('That event has no series key yet. Sync the Outlook calendar, or pick an event whose title matches the rest of the series.');
            }
            $data['is_template'] = 1;
            $data['template_id'] = 0;
            $data['series_key'] = $series_key;
            $data['outlook_calendar_id'] = (string) get_post_meta($event_id, '_outlook_calendar_id', true);
        }

        if ($make_template) {
            unset($data['event_date']);
        } elseif ($data['event_date'] === null) {
            unset($data['event_date']);
        }

        if ($sheet_id) {
            $updated = $wpdb->update($sheets_t, $data, array('id' => $sheet_id));
            if ($updated === false) {
                wp_send_json_error($wpdb->last_error ?: 'Could not update the sign-up sheet.');
            }
        } else {
            $data['created_by'] = get_current_user_id();
            $inserted = $wpdb->insert($sheets_t, $data);
            if ($inserted === false) {
                wp_send_json_error($wpdb->last_error ?: 'Could not save the sign-up sheet.');
            }
            $sheet_id = (int) $wpdb->insert_id;
        }
        if (!$sheet_id) {
            wp_send_json_error('Could not save the sign-up sheet.');
        }

        // Sync activities (sent as JSON array)
        $activities_json = $_POST['activities'] ?? '[]';
        $activities = json_decode(stripslashes($activities_json), true);
        if (!is_array($activities)) {
            $activities = array();
        }

        // Get existing activity IDs
        $existing_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$activities_t} WHERE sheet_id = %d",
            $sheet_id
        ));
        $keep_ids = array();

        foreach ($activities as $i => $act) {
            $act_name  = sanitize_text_field($act['name'] ?? '');
            $act_desc  = sanitize_textarea_field($act['description'] ?? '');
            $act_spots = max(1, absint($act['spots_needed'] ?? 1));
            $act_id    = absint($act['id'] ?? 0);
            $slot_start = self::normalize_slot_datetime($act['slot_start'] ?? '', $event_date);
            $slot_end   = self::normalize_slot_datetime($act['slot_end'] ?? '', $event_date);

            if (empty($act_name)) {
                continue;
            }

            $act_data = array(
                'name'         => $act_name,
                'description'  => $act_desc,
                'spots_needed' => $act_spots,
                'slot_start'   => $slot_start !== '' ? $slot_start : null,
                'slot_end'     => $slot_end !== '' ? $slot_end : null,
                'donate_prompt'=> empty($act['donate_prompt']) ? 0 : 1,
                'sort_order'   => $i,
            );

            if ($act_id && in_array($act_id, $existing_ids)) {
                $wpdb->update($activities_t, $act_data, array('id' => $act_id));
                $keep_ids[] = $act_id;
            } else {
                $act_data['sheet_id'] = $sheet_id;
                $wpdb->insert($activities_t, $act_data);
                $keep_ids[] = $wpdb->insert_id;
            }
        }

        // Delete removed activities (and their signups)
        $signups_t = Azure_Database::get_table_name('volunteer_signups');
        $remove_ids = array_diff($existing_ids, $keep_ids);
        foreach ($remove_ids as $rid) {
            $wpdb->delete($signups_t, array('activity_id' => $rid));
            $wpdb->delete($activities_t, array('id' => $rid));
        }

        $instances = 0;
        $reconnect = null;
        if ($make_template) {
            $template = self::get_sheet($sheet_id);
            $old_key = ($existing_sheet && !empty($existing_sheet->is_template)) ? (string) ($existing_sheet->series_key ?? '') : '';
            if ($template && $existing_sheet && $old_key !== (string) ($template->series_key ?? '')) {
                $reconnect = self::reconnect_series($template);
                $instances = (int) $reconnect['added'];
            } elseif ($template) {
                $instances = (int) self::apply_template_to_matching_events($template);
                if (!$instances) {
                    $instances = self::ensure_instance_for_event($template, $event_id) ? 1 : 0;
                }
            }
        }
        $saved = self::get_sheet($sheet_id);
        $apply_series = !empty($_POST['apply_to_series']);
        if ($saved && !empty($saved->is_template)) {
            self::sync_audience_to_instances($sheet_id, $grade, $teacher);
            self::overwrite_series_instances($saved);
        } elseif ($saved && $apply_series && !empty($saved->template_id)) {
            self::overwrite_series_instances($saved);
        }

        $payload = array(
            'sheet_id'  => $sheet_id,
            'instances' => $instances,
        );
        if ($reconnect !== null) {
            $payload['reconnect'] = $reconnect;
        } elseif ($make_template && $instances === 0) {
            $payload['warning'] = 'The template was saved, but it could not be copied onto the events in that series.';
        }
        $this->touch_upcoming_cache();
        wp_send_json_success($payload);
    }

    /**
     * Counts for the reconnect confirm: what picking a series would add and remove.
     */
    public function ajax_series_preview() {
        check_ajax_referer('azure_plugin_nonce', 'nonce');
        if (!self::user_can_manage_all_sheets()) {
            wp_send_json_error('Permission denied.');
        }
        $template = self::get_sheet(absint($_POST['sheet_id'] ?? 0));
        $event_id = absint($_POST['pta_event_id'] ?? 0);
        if (!$template || empty($template->is_template) || !$event_id) {
            wp_send_json_error('Pick a series.');
        }
        $key = self::series_key_for_event($event_id);
        if ($key === '') {
            wp_send_json_error('That event is not part of a synced series.');
        }
        $plan = self::plan_series_reconnect($template, $key);
        wp_send_json_success(array(
            'changed' => $key !== (string) ($template->series_key ?? ''),
            'add'     => count($plan['add']),
            'remove'  => count($plan['remove']),
            'keep'    => count($plan['keep']),
            'signups' => (int) $plan['signups'],
        ));
    }

    public function ajax_delete_sheet() {
        check_ajax_referer('azure_plugin_nonce', 'nonce');
        if (!self::user_can_manage_sheets()) {
            wp_send_json_error('Permission denied.');
        }

        $sheet_id = absint($_POST['sheet_id'] ?? 0);
        if (!self::user_can_manage_sheet(self::get_sheet($sheet_id))
            || (!empty($_POST['series']) && !self::user_can_manage_all_sheets())) {
            wp_send_json_error('Permission denied.', 403);
        }

        if (!empty($_POST['series'])) {
            self::delete_series($sheet_id);
        } else {
            self::delete_one_sheet($sheet_id);
        }
        $this->touch_upcoming_cache();

        wp_send_json_success();
    }

    /**
     * @param int $sheet_id
     * @return string admin-post URL for this sheet's CSV.
     */
    public static function export_url($sheet_id) {
        $sheet_id = (int) $sheet_id;
        $url = admin_url('admin-post.php?action=azure_volunteer_export&sheet_id=' . $sheet_id);
        return function_exists('wp_nonce_url') ? wp_nonce_url($url, 'azure_volunteer_export_' . $sheet_id) : $url;
    }

    /**
     * One row per person per activity, so someone who picked three options
     * appears three times, each with their own party size.
     *
     * @param object   $sheet
     * @param object[] $activities
     * @param object[] $signups  activity_id, user_id, party_size, signed_up_at
     * @return array<int,string[]> Header row first.
     */
    public static function export_rows($sheet, $activities, $signups) {
        $rows = array(array('Activity', 'Time', 'Name', 'Email', 'People', 'Signed up'));
        $by_activity = array();
        foreach ((array) $signups as $s) {
            $by_activity[(int) $s->activity_id][] = $s;
        }
        foreach ((array) $activities as $act) {
            foreach ($by_activity[(int) $act->id] ?? array() as $s) {
                $user = function_exists('get_userdata') ? get_userdata((int) $s->user_id) : null;
                $rows[] = array(
                    (string) $act->name,
                    self::slot_time_label($sheet, $act),
                    $user ? (string) $user->display_name : '',
                    $user ? (string) $user->user_email : '',
                    (string) self::party_size_of($s),
                    (string) ($s->signed_up_at ?? ''),
                );
            }
        }
        return $rows;
    }

    /**
     * Every signup on these activities, oldest first.
     *
     * @param object[] $activities
     * @return object[]
     */
    public static function signups_for_activities($activities, $lock = false) {
        global $wpdb;
        $signups_t = Azure_Database::get_table_name('volunteer_signups');
        $ids = array();
        foreach ((array) $activities as $activity) {
            if (is_object($activity) && (int) ($activity->id ?? 0) > 0) {
                $ids[] = (int) $activity->id;
            }
        }
        if (!$signups_t || !$ids || !isset($wpdb)) {
            return array();
        }
        $sql = "SELECT * FROM {$signups_t} WHERE activity_id IN (" . implode(',', $ids) . ") ORDER BY signed_up_at ASC, id ASC";
        return (array) $wpdb->get_results($sql . ($lock ? ' FOR UPDATE' : ''));
    }

    /**
     * A leading =, +, - or @ makes spreadsheets run the cell as a formula.
     */
    public static function csv_cell($value) {
        $value = (string) $value;
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    public function handle_export_csv() {
        $sheet_id = absint($_GET['sheet_id'] ?? 0);
        if (!self::user_can_manage_sheets()) {
            wp_die(esc_html__('You do not have permission to export sign-ups.', 'azure-plugin'), 403);
        }
        check_admin_referer('azure_volunteer_export_' . $sheet_id);
        $sheet = self::get_sheet($sheet_id);
        if (!self::user_can_manage_sheet($sheet)) {
            wp_die(esc_html__('Sheet not found.', 'azure-plugin'), 404);
        }
        $activities = self::get_activities($sheet_id);
        $signups = self::signups_for_activities($activities);
        $name = sanitize_title($sheet->title) ?: 'signups';
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '-signups.csv"');
        $out = fopen('php://output', 'w');
        foreach (self::export_rows($sheet, $activities, $signups) as $row) {
            fputcsv($out, array_map(array(__CLASS__, 'csv_cell'), $row), ',', '"', '\\');
        }
        fclose($out);
        exit;
    }

    public function ajax_get_sheet() {
        check_ajax_referer('azure_plugin_nonce', 'nonce');

        // Admin sheet editor only. Without this any logged-in user could walk
        // sheet_id and read every sheet's activities and spot counts.
        if (!self::user_can_manage_sheets()) {
            wp_send_json_error('Permission denied.');
        }

        $id = absint($_GET['sheet_id'] ?? $_POST['sheet_id'] ?? 0);
        $sheet = self::get_sheet($id);
        if (!self::user_can_manage_sheet($sheet)) {
            wp_send_json_error('Sheet not found.');
        }
        $activities = self::get_activities($id);
        $acts_out = array();
        foreach ($activities as $a) {
            $acts_out[] = array(
                'id'           => (int) $a->id,
                'name'         => $a->name,
                'description'  => $a->description ?? '',
                'spots_needed' => (int) $a->spots_needed,
                'slot_start'   => isset($a->slot_start) ? (string) $a->slot_start : '',
                'slot_end'     => isset($a->slot_end) ? (string) $a->slot_end : '',
                'donate_prompt'=> empty($a->donate_prompt) ? 0 : 1,
            );
        }
        $event_id = (int) ($sheet->pta_event_id ?? 0);
        $event_title = '';
        if ($event_id && function_exists('get_the_title')) {
            $event_title = (string) get_the_title($event_id);
        }
        unset($sheet->outlook_calendar_id, $sheet->created_by);
        if (empty($sheet->is_template)) {
            unset($sheet->series_key);
        }
        wp_send_json_success(array(
            'sheet'       => $sheet,
            'activities'  => $acts_out,
            'event_title' => $event_title,
            'is_template' => !empty($sheet->is_template),
            'is_instance' => empty($sheet->is_template) && !empty($sheet->template_id),
        ));
    }

    /**
     * @param bool   $assign
     * @param mixed  $choice  Event ID, or "__new__" to create one.
     * @return int Event post ID, or 0 when unassigned / create failed.
     */
    public static function resolve_assigned_event_id($assign, $choice, $title = '', $event_date = '', $location = '') {
        if (!$assign) {
            return 0;
        }
        $choice = is_string($choice) ? trim($choice) : (string) $choice;
        if ($choice === '__new__' || $choice === 'new') {
            return self::create_event_from_sheet_fields($title, $event_date, $location);
        }
        $id = absint($choice);
        if (!$id) {
            return 0;
        }
        if (function_exists('get_post_type') && get_post_type($id) && get_post_type($id) !== 'pta_event') {
            $legacy = get_post_type($id);
            if ($legacy !== 'tribe_events') {
                return 0;
            }
        }
        return $id;
    }

    /**
     * Publish a pta_event from sheet fields so the signup can show on it.
     *
     * @return int New post ID, or 0 on failure.
     */
    public static function create_event_from_sheet_fields($title, $event_date = '', $location = '') {
        $title = trim((string) $title);
        if ($title === '' || !function_exists('wp_insert_post')) {
            return 0;
        }
        $post_id = wp_insert_post(array(
            'post_type'    => 'pta_event',
            'post_status'  => 'publish',
            'post_title'   => $title,
            'post_content' => '',
        ), true);
        if (is_wp_error($post_id) || !$post_id) {
            return 0;
        }
        $start = trim((string) $event_date);
        if ($start === '') {
            $start = function_exists('current_time') ? current_time('mysql') : gmdate('Y-m-d H:i:s');
        }
        $start_ts = strtotime($start);
        $end = $start_ts ? date('Y-m-d H:i:s', $start_ts + HOUR_IN_SECONDS) : $start;
        $tz = function_exists('azure_wp_timezone_string') ? azure_wp_timezone_string() : 'America/Los_Angeles';
        update_post_meta($post_id, '_EventStartDate', $start);
        update_post_meta($post_id, '_EventEndDate', $end);
        update_post_meta($post_id, '_EventAllDay', 'no');
        update_post_meta($post_id, '_EventTimezone', $tz);
        $location = trim((string) $location);
        if ($location !== '') {
            update_post_meta($post_id, '_EventVenue', $location);
            update_post_meta($post_id, '_pta_event_venue_source', 'manual');
        }
        return (int) $post_id;
    }

    /**
     * @param int $event_id
     * @return object[]
     */
    public static function get_sheets_for_event($event_id) {
        global $wpdb;
        $event_id = (int) $event_id;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$t || !$event_id || !isset($wpdb)) {
            return array();
        }
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$t} WHERE pta_event_id = %d AND status <> 'trashed' AND (is_template = 0 OR is_template IS NULL) ORDER BY event_date ASC, id ASC",
            $event_id
        ));
    }

    /**
     * HTML for every open/closed sheet assigned to a pta_event.
     */
    public static function render_for_event($event_id) {
        $sheets = self::get_sheets_for_event($event_id);
        if (empty($sheets)) {
            return '';
        }
        $user_id = function_exists('get_current_user_id') ? get_current_user_id() : 0;
        $self = self::get_instance();
        ob_start();
        echo '<section class="pta-event-volunteer-signups">';
        echo '<h2 class="pta-event-section">' . esc_html__('Volunteer Sign Up', 'azure-plugin') . '</h2>';
        foreach ($sheets as $sheet) {
            if (self::user_can_manage_sheet($sheet)) {
                $edit = admin_url('admin.php?page=azure-plugin-volunteer&edit_sheet=' . (int) $sheet->id);
                echo '<p class="azure-vs-admin-edit"><a href="' . esc_url($edit) . '">' . esc_html__('Edit this event’s sign-up sheet', 'azure-plugin') . '</a></p>';
            }
            $self->render_frontend($sheet, self::get_activities($sheet->id), $user_id);
        }
        echo '</section>';
        return ob_get_clean();
    }

    // ──────────────────────────────────────────────
    // Frontend AJAX — signup / withdraw
    // ──────────────────────────────────────────────

    public function ajax_login_required() {
        wp_send_json_error(array('message' => __('Please log in to volunteer.', 'azure-plugin')));
    }

    /**
     * A signup may have read the old slot before an MCP edit acquired its locks.
     * Wait on the same sheet first, then recheck eligibility and capacity before
     * writing. Keep email, account creation and other side effects outside.
     */
    private static function save_signup($act, $user_id, $size, $existing = null, $teen = false) {
        global $wpdb;
        $activities = Azure_Database::get_table_name('volunteer_activities');
        $signups = Azure_Database::get_table_name('volunteer_signups');
        if ($wpdb->query('START TRANSACTION') === false) {
            return false;
        }
        $committed = false;
        try {
            $sheet = self::get_sheet((int) $act->sheet_id, true);
            if (!$sheet || !empty($sheet->is_template) || $sheet->status !== 'open'
                || ($teen && !self::sheet_allows_teen($sheet)) || ($size > 1 && !self::sheet_allows_group($sheet))) {
                return false;
            }
            $slot = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$activities} WHERE id = %d AND sheet_id = %d FOR UPDATE", $act->id, $sheet->id
            ));
            if (!$slot) {
                return false;
            }
            $filled = self::count_signups((int) $slot->id);
            $own = $existing ? self::party_size_of($existing) : 0;
            if (!empty($wpdb->last_error) || $size > self::max_party_size($slot->spots_needed, $filled, $own)) {
                return false;
            }
            if ($existing) {
                $saved = $wpdb->update($signups, array('party_size' => $size), array('id' => (int) $existing->id, 'party_size' => $own));
            } else {
                $saved = $wpdb->insert($signups, array('activity_id' => (int) $slot->id, 'user_id' => $user_id, 'party_size' => $size));
            }
            $committed = $saved === 1 && $wpdb->query('COMMIT') !== false;
            return $committed;
        } finally {
            if (!$committed) {
                $wpdb->query('ROLLBACK');
            }
        }
    }

    public function ajax_signup() {
        check_ajax_referer('azure_volunteer_front', 'nonce');
        $user_id = get_current_user_id();
        if (!$user_id) {
            wp_send_json_error(array('message' => __('Please log in to volunteer.', 'azure-plugin')));
        }

        global $wpdb;
        $activity_ids = isset($_POST['activity_ids']) ? array_map('absint', (array) $_POST['activity_ids']) : array();
        if (empty($activity_ids)) {
            wp_send_json_error(array('message' => __('No activities selected.', 'azure-plugin')));
        }

        $signups_t    = Azure_Database::get_table_name('volunteer_signups');
        $activities_t = Azure_Database::get_table_name('volunteer_activities');
        $requested_sizes = array();
        if (isset($_POST['party_sizes']) && is_array($_POST['party_sizes'])) {
            foreach (wp_unslash($_POST['party_sizes']) as $aid => $raw) {
                $size = self::parse_party_size($raw);
                if ($size < 1) {
                    wp_send_json_error(array('message' => __('Enter a whole number of people, 1 or more.', 'azure-plugin')));
                }
                $requested_sizes[absint($aid)] = $size;
            }
        }
        $added = array();
        $added_acts = array();
        $too_many = '';
        $unchanged = false;
        $resized = false;

        foreach ($activity_ids as $aid) {
            $act = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$activities_t} WHERE id = %d", $aid));
            if (!$act) {
                continue;
            }
            $sheet = self::get_sheet((int) $act->sheet_id);
            if (!$sheet || in_array((string) ($sheet->status ?? ''), array('closed', 'trashed'), true)) {
                continue;
            }
            $allow_group = self::sheet_allows_group($sheet);
            $existing = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$signups_t} WHERE activity_id = %d AND user_id = %d",
                $aid,
                $user_id
            ));
            $own = $existing ? self::party_size_of($existing) : 0;
            if ($existing && (!$allow_group || !isset($requested_sizes[$aid]) || (int) $requested_sizes[$aid] === $own)) {
                $unchanged = true;
                continue;
            }
            $room = self::max_party_size((int) $act->spots_needed, self::count_signups($aid), $own);
            $size = self::resolve_party_size($requested_sizes[$aid] ?? 1, $allow_group, $room);
            if ($size < 1) {
                if ($room > 0) {
                    $too_many = sprintf(
                        /* translators: 1: activity name, 2: spaces left */
                        _n('%1$s only has %2$d space left.', '%1$s only has %2$d spaces left.', $room, 'azure-plugin'),
                        $act->name,
                        $room
                    );
                }
                continue;
            }
            if (!self::save_signup($act, $user_id, $size, $existing)) {
                continue;
            }
            $resized = $resized || (bool) $existing;
            $act->party_size = $size;
            $added[] = self::signup_label($act->name, $size);
            $added_acts[] = $act;
        }

        if (empty($added)) {
            if ($too_many !== '') {
                $message = $too_many;
            } elseif ($unchanged) {
                $message = __('You are already signed up for that number of people.', 'azure-plugin');
            } else {
                $message = __('Could not sign up — spots may already be full.', 'azure-plugin');
            }
            wp_send_json_error(array('message' => $message));
        }

        $sheet_id = (int) $added_acts[0]->sheet_id;
        $this->send_confirmation_email($user_id, $sheet_id, $added_acts);
        $this->notify_organizer(
            'volunteer_organizer_signup',
            $user_id,
            self::get_sheet($sheet_id),
            $added_acts,
            $resized && count($added_acts) === 1 ? __('changed their group size for', 'azure-plugin') : null
        );
        $this->touch_upcoming_cache();

        wp_send_json_success(array(
            'message'    => sprintf(__('You signed up for: %s', 'azure-plugin'), implode(', ', $added)),
            'activities' => $added,
            'donate'     => self::donate_offer(self::get_sheet($sheet_id), $added_acts),
        ));
    }

    public function ajax_withdraw() {
        check_ajax_referer('azure_volunteer_front', 'nonce');
        $user_id = get_current_user_id();
        if (!$user_id) {
            wp_send_json_error(array('message' => __('Please log in.', 'azure-plugin')));
        }

        global $wpdb;
        $activity_id = absint($_POST['activity_id'] ?? 0);
        if (!$activity_id) {
            wp_send_json_error(array('message' => __('Invalid activity.', 'azure-plugin')));
        }

        $this->withdraw($user_id, $activity_id);
        wp_send_json_success(array('message' => __('You have withdrawn from this activity.', 'azure-plugin')));
    }

    /**
     * Removes a person's sign-up for an activity and tells the organizer.
     *
     * @return bool Whether there was a sign-up to remove.
     */
    public function withdraw($user_id, $activity_id) {
        global $wpdb;
        $signups_t = Azure_Database::get_table_name('volunteer_signups');
        $activities_t = Azure_Database::get_table_name('volunteer_activities');
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$signups_t} WHERE activity_id = %d AND user_id = %d",
            $activity_id,
            $user_id
        ));
        $removed = $wpdb->delete($signups_t, array('activity_id' => $activity_id, 'user_id' => $user_id));
        if ($existing && $removed) {
            $act = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$activities_t} WHERE id = %d", $activity_id));
            if ($act) {
                $act->party_size = self::party_size_of($existing);
                $this->notify_organizer('volunteer_organizer_cancel', $user_id, self::get_sheet((int) $act->sheet_id), array($act));
            }
        }
        $this->touch_upcoming_cache();
        return (bool) ($existing && $removed);
    }

    /** "Setup crew — Friday, October 30, 4:00–6:00 PM (Fall Festival)" */
    public static function shift_summary($activity_id) {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_activities');
        $act = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t} WHERE id = %d", $activity_id));
        $sheet = $act ? self::get_sheet((int) $act->sheet_id) : null;
        if (!$act || !$sheet) {
            return '';
        }
        $when = trim(self::slot_date_label($sheet, $act) . ', ' . self::slot_time_label($sheet, $act), ', ');
        $out = (string) $act->name;
        if ($when !== '') {
            $out .= ' — ' . $when;
        }
        return $out . ' (' . (string) $sheet->title . ')';
    }

    /**
     * Signed-out sign-up on a sheet that allows teen volunteers: one person,
     * identified only by email, with both attestations ticked.
     */
    public function ajax_teen_signup() {
        if (!check_ajax_referer('azure_volunteer_front', 'nonce', false)) {
            wp_send_json_error(array('message' => __('This page is out of date. Please refresh it and try again.', 'azure-plugin')));
        }
        if (empty($_POST['attest_age']) || empty($_POST['attest_training'])) {
            wp_send_json_error(array('message' => __('Please tick both boxes to sign up.', 'azure-plugin')));
        }
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        if ($email === '' || !is_email($email)) {
            wp_send_json_error(array('message' => __('Please enter a valid email address.', 'azure-plugin')));
        }

        global $wpdb;
        $activities_t = Azure_Database::get_table_name('volunteer_activities');
        $act = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$activities_t} WHERE id = %d", absint($_POST['activity_id'] ?? 0)));
        $sheet = $act ? self::get_sheet((int) $act->sheet_id) : null;
        if (!$sheet || !self::sheet_allows_teen($sheet) || in_array((string) ($sheet->status ?? ''), array('closed', 'trashed'), true) || !empty($sheet->is_template)) {
            wp_send_json_error(array('message' => __('Teen volunteer sign-ups aren\'t open for this activity.', 'azure-plugin')));
        }

        $ip = class_exists('Azure_Forms_Module') ? Azure_Forms_Module::client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $rate_key = 'pta_teen_rate_' . md5($ip);
        $count = (int) get_transient($rate_key);
        if ($count >= self::TEEN_RATE_LIMIT) {
            wp_send_json_error(array('message' => __('Too many sign-ups from your network. Please try again later.', 'azure-plugin')));
        }
        set_transient($rate_key, $count + 1, HOUR_IN_SECONDS);

        if (class_exists('Azure_Anti_Spam') && Azure_Anti_Spam::check_signup('', $email, '') !== null) {
            wp_send_json_error(array('message' => __('Your response could not be accepted. Please contact us if you think this is a mistake.', 'azure-plugin')));
        }

        $user_id = Azure_Teen_Volunteer::find_or_create($email);
        if (is_wp_error($user_id)) {
            wp_send_json_error(array('message' => $user_id->get_error_message(), 'code' => $user_id->get_error_code()));
        }
        if (self::user_signed_up((int) $act->id, $user_id)) {
            wp_send_json_error(array('message' => __('That email is already signed up for this activity.', 'azure-plugin')));
        }
        if (self::max_party_size((int) $act->spots_needed, self::count_signups((int) $act->id)) < 1) {
            wp_send_json_error(array('message' => __('Sorry, this activity just filled up.', 'azure-plugin')));
        }
        if (!self::save_signup($act, $user_id, 1, null, true)) {
            wp_send_json_error(array('message' => __('Could not sign up — spots may already be full.', 'azure-plugin')));
        }

        $act->party_size = 1;
        $this->send_confirmation_email($user_id, (int) $sheet->id, array($act));
        $this->notify_organizer('volunteer_organizer_signup', $user_id, $sheet, array($act));
        $this->touch_upcoming_cache();

        wp_send_json_success(array(
            /* translators: 1: activity name, 2: email address */
            'message' => sprintf(__('You\'re signed up for %1$s. We\'ve emailed a confirmation to %2$s, with a link to cancel if you can\'t make it.', 'azure-plugin'), $act->name, $email),
        ));
    }

    /**
     * Signup counts are baked into cached [up-next] HTML.
     */
    private function touch_upcoming_cache() {
        if (class_exists('Azure_Upcoming_Module')) {
            Azure_Upcoming_Module::invalidate_cache();
        }
    }

    // ──────────────────────────────────────────────
    // Emails
    // ──────────────────────────────────────────────

    private function send_confirmation_email($user_id, $sheet_id, $activities) {
        $user = get_userdata($user_id);
        $sheet = self::get_sheet($sheet_id);
        if (!$user || !$sheet) {
            return;
        }

        list($event_title, $event_url) = $this->event_notice_fields($sheet);
        if ($event_title === '') {
            $event_title = (string) $sheet->title;
        }
        list($subject, $message) = self::compose_volunteer_message(
            'volunteer_confirmation',
            $user->display_name,
            $sheet,
            self::with_party_in_names($activities),
            $event_title,
            $event_url,
            (int) $user->ID
        );

        wp_mail($user->user_email, $subject, $message, array('Content-Type: text/html; charset=UTF-8'));
    }

    /**
     * The sheet's creator, who gets a short notice about sign-ups and
     * cancellations. Null when the sheet has no creator, the account is
     * gone or has no email, or the creator is the volunteer.
     *
     * @param object $sheet
     * @param int    $volunteer_id
     * @return object|null WP_User-like
     */
    public static function organizer_for_sheet($sheet, $volunteer_id) {
        $creator_id = is_object($sheet) ? (int) ($sheet->created_by ?? 0) : 0;
        if ($creator_id <= 0 || $creator_id === (int) $volunteer_id || !function_exists('get_userdata')) {
            return null;
        }
        $user = get_userdata($creator_id);
        if (!$user || trim((string) ($user->user_email ?? '')) === '') {
            return null;
        }
        return $user;
    }

    public static function sheet_admin_url($sheet) {
        $id = is_object($sheet) ? (int) ($sheet->id ?? 0) : 0;
        return function_exists('admin_url') ? (string) admin_url('admin.php?page=azure-plugin-volunteer&edit_sheet=' . $id) : '';
    }

    /**
     * @param string   $key       volunteer_organizer_signup | volunteer_organizer_cancel
     * @param object   $organizer WP_User-like
     * @param object   $volunteer WP_User-like
     * @param object   $sheet
     * @param object[] $activities Each may carry party_size.
     * @param string   $intro     Overrides the message's "signed up for" text.
     * @return array{0:string,1:string} subject, body
     */
    public static function compose_organizer_message($key, $organizer, $volunteer, $sheet, $activities, $event_title = '', $intro = null) {
        $shift_vars = self::notice_vars('', '', $sheet, self::with_party_in_names($activities), $event_title, '', 0);
        $url = self::sheet_admin_url($sheet);
        $vars = array(
            'name'            => (string) ($organizer->display_name ?? ''),
            'volunteer'       => (string) ($volunteer->display_name ?? ''),
            'volunteer_email' => (string) ($volunteer->user_email ?? ''),
            'event'           => $shift_vars['event'],
            'shifts'          => $shift_vars['shifts'],
            'sheet_url'       => $url,
            'sheet_link'      => $url === '' ? '' : '<p style="margin:0 0 16px 0;font-size:15px;line-height:1.5;color:#3c434a;"><a href="' . self::email_text($url) . '" style="color:#0073aa;">' . self::email_text(__('View the sign-up sheet', 'azure-plugin')) . '</a></p>',
            'site_name'       => self::site_name(),
        );
        if ($intro !== null) {
            $vars['intro'] = (string) $intro;
        }
        return Azure_Email_Messages::render($key, $vars);
    }

    /**
     * @param object[] $activities
     */
    private function notify_organizer($key, $volunteer_id, $sheet, $activities, $intro = null) {
        $organizer = self::organizer_for_sheet($sheet, $volunteer_id);
        $volunteer = function_exists('get_userdata') ? get_userdata((int) $volunteer_id) : null;
        if (!$organizer || !$volunteer || empty($activities)) {
            return false;
        }
        list($event_title) = $this->event_notice_fields($sheet);
        list($subject, $body) = self::compose_organizer_message($key, $organizer, $volunteer, $sheet, $activities, $event_title, $intro);
        if ($body === '') {
            return false;
        }
        return (bool) wp_mail($organizer->user_email, $subject, $body, array(
            'Content-Type: text/html; charset=UTF-8',
            'Reply-To: ' . $volunteer->user_email,
        ));
    }

    /**
     * Copies of the activities with "(4 people)" after the name of any
     * group signup, for confirmation and reminder emails.
     *
     * @param object[] $activities Each may carry party_size.
     * @return object[]
     */
    public static function with_party_in_names($activities) {
        $out = array();
        foreach ((array) $activities as $act) {
            if (!is_object($act)) {
                continue;
            }
            $copy = clone $act;
            $size = self::party_size_of($act);
            if ($size > 1) {
                $copy->name = sprintf(
                    /* translators: 1: activity name, 2: number of people */
                    __('%1$s (%2$d people)', 'azure-plugin'),
                    (string) ($act->name ?? ''),
                    $size
                );
            }
            $out[] = $copy;
        }
        return $out;
    }

    /**
     * @param object $sheet
     * @return array{0:string,1:string} event title, permalink
     */
    private function event_notice_fields($sheet) {
        $title = '';
        $url = '';
        $event_id = (int) ($sheet->pta_event_id ?? 0);
        if ($event_id <= 0 || !function_exists('get_post')) {
            return array($title, $url);
        }
        $post = get_post($event_id);
        if (!$post) {
            return array($title, $url);
        }
        $title = (string) $post->post_title;
        if ($post->post_status !== 'trash' && function_exists('get_permalink')) {
            $link = get_permalink($event_id);
            if (is_string($link) && $link !== '') {
                $url = $link;
            }
        }
        return array($title, $url);
    }

    public function send_reminders() {
        global $wpdb;
        if (!self::reminders_enabled()) {
            return;
        }
        $schedule = self::reminder_schedule();
        if (!$schedule) {
            return;
        }
        $sheets_t   = Azure_Database::get_table_name('volunteer_sheets');
        $signups_t  = Azure_Database::get_table_name('volunteer_signups');
        if (!$sheets_t || !$signups_t) {
            return;
        }
        self::ensure_reminder_sent_column();

        $now = time();
        $sheets = $wpdb->get_results("SELECT * FROM {$sheets_t} WHERE status = 'open'");
        $checked = 0;

        foreach ((array) $sheets as $sheet) {
            if (!empty($sheet->is_template)) {
                continue;
            }
            $activities = self::get_activities($sheet->id);
            list($event_title, $event_url) = $this->event_notice_fields($sheet);
            foreach ($activities as $act) {
                $bounds = self::slot_bounds($sheet, $act);
                if (empty($bounds['start'])) {
                    continue;
                }
                $due = self::reminder_due_seconds($bounds['start'], $now, $schedule);
                if ($due <= 0) {
                    continue;
                }
                $checked++;
                $signups = $wpdb->get_results($wpdb->prepare(
                    "SELECT * FROM {$signups_t} WHERE activity_id = %d",
                    $act->id
                ));
                foreach ($signups as $signup) {
                    $sent = self::reminder_sent_keys($signup);
                    if (isset($sent[$due])) {
                        continue;
                    }
                    $user = get_userdata($signup->user_id);
                    if (!$user) {
                        continue;
                    }

                    $reminded = clone $act;
                    $reminded->party_size = self::party_size_of($signup);
                    list($subject, $body) = self::compose_volunteer_message(
                        'volunteer_reminder',
                        $user->display_name,
                        $sheet,
                        self::with_party_in_names(array($reminded)),
                        $event_title,
                        $event_url,
                        (int) $user->ID
                    );

                    wp_mail($user->user_email, $subject, $body, array('Content-Type: text/html; charset=UTF-8'));

                    $sent[$due] = true;
                    $wpdb->update($signups_t, array(
                        'reminder_sent'  => 1,
                        'reminders_sent' => implode(',', array_keys($sent)),
                    ), array('id' => $signup->id));
                }
            }
        }

        if (class_exists('Azure_Logger')) {
            Azure_Logger::debug_module('Volunteer', 'Reminder sweep completed. Slots inside a reminder window: ' . $checked);
        }
    }

    /** Where teens send questions about volunteer training; the admin email until set. */
    public static function teen_contact_email() {
        $email = class_exists('Azure_Settings') ? (string) Azure_Settings::get_setting('volunteer_teen_contact', '') : '';
        return $email !== '' ? $email : (string) get_option('admin_email');
    }

    public function save_reminder_settings() {
        if (empty($_POST['azure_volunteer_reminder_settings'])) {
            return;
        }
        if (!current_user_can('manage_options')) {
            return;
        }
        check_admin_referer('azure_volunteer_reminder_settings');

        $enabled = !empty($_POST['volunteer_reminder_enabled']) ? '1' : '0';
        $amounts = isset($_POST['volunteer_reminder_amount']) ? (array) $_POST['volunteer_reminder_amount'] : array();
        $units = isset($_POST['volunteer_reminder_unit']) ? (array) $_POST['volunteer_reminder_unit'] : array();
        $rows = array();
        foreach ($amounts as $i => $amount) {
            $rows[] = array(
                'amount' => $amount,
                'unit'   => $units[$i] ?? 'hours',
            );
        }
        $schedule = self::normalize_reminder_schedule($rows);
        if (!$schedule) {
            $schedule = self::normalize_reminder_schedule(array(array('amount' => 2, 'unit' => 'hours')));
        }
        $stored = array();
        foreach ($schedule as $row) {
            $stored[] = array(
                'amount' => (int) $row['amount'],
                'unit'   => (string) $row['unit'],
            );
        }
        if (class_exists('Azure_Settings')) {
            Azure_Settings::update_setting('volunteer_reminder_enabled', $enabled);
            Azure_Settings::update_setting('volunteer_reminder_schedule', wp_json_encode($stored));
            Azure_Settings::update_setting('volunteer_teen_contact', sanitize_email(wp_unslash($_POST['volunteer_teen_contact'] ?? '')));
        }

        $redirect = wp_get_referer();
        if (!$redirect) {
            $redirect = admin_url('admin.php?page=azure-plugin-volunteer');
        }
        wp_safe_redirect(add_query_arg('volunteer_reminder', 'saved', $redirect));
        exit;
    }

    public static function save_message($key, $subject, $body) {
        Azure_Email_Messages::save_message($key, $subject, $body);
    }

    public static function reset_message($key) {
        Azure_Email_Messages::reset_message($key);
    }

    // ──────────────────────────────────────────────
    // Shortcode [volunteer_signup id="123"]
    // ──────────────────────────────────────────────

    public function shortcode_render($atts) {
        $atts = shortcode_atts(array('id' => 0), $atts, 'volunteer_signup');
        $sheet_id = absint($atts['id']);
        if (!$sheet_id) {
            return '<p>' . __('Please specify a sign-up sheet ID.', 'azure-plugin') . '</p>';
        }

        $sheet = self::get_sheet($sheet_id);
        if (!$sheet) {
            return '<p>' . __('Sign-up sheet not found.', 'azure-plugin') . '</p>';
        }

        $activities = self::get_activities($sheet_id);
        $user_id = get_current_user_id();

        ob_start();
        $this->render_frontend($sheet, $activities, $user_id);
        return ob_get_clean();
    }

    private function render_frontend($sheet, $activities, $user_id) {
        $event_date_str = '';
        if ($sheet->event_date) {
            $event_date_str = date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($sheet->event_date));
        }
        $is_closed = ($sheet->status === 'closed');
        ?>
        <div class="azure-volunteer-sheet" data-sheet-id="<?php echo esc_attr($sheet->id); ?>">
            <div class="azure-vs-header">
                <h3><?php echo esc_html($sheet->title); ?></h3>
                <?php if ($sheet->description): ?>
                    <p class="azure-vs-desc"><?php echo esc_html($sheet->description); ?></p>
                <?php endif; ?>
                <div class="azure-vs-meta">
                    <?php if ($event_date_str): ?>
                        <span class="azure-vs-date"><span class="dashicons dashicons-calendar-alt"></span> <?php echo esc_html($event_date_str); ?></span>
                    <?php endif; ?>
                    <?php if ($sheet->event_location): ?>
                        <span class="azure-vs-location"><span class="dashicons dashicons-location"></span> <?php echo esc_html($sheet->event_location); ?></span>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($is_closed): ?>
                <p class="azure-vs-closed"><?php _e('Sign-ups are closed for this event.', 'azure-plugin'); ?></p>
            <?php else: ?>

            <?php
            $login_url = function_exists('wp_login_url')
                ? wp_login_url(function_exists('get_permalink') ? get_permalink() : '')
                : '';
            ?>
            <div class="azure-vs-table-wrap">
                <table class="azure-vs-table">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Activity', 'azure-plugin'); ?></th>
                            <th><?php esc_html_e('Time', 'azure-plugin'); ?></th>
                            <th><?php esc_html_e('Spaces', 'azure-plugin'); ?></th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php
                    $allow_group = self::sheet_allows_group($sheet);
                    $allow_teen = !$user_id && self::sheet_allows_teen($sheet);
                    foreach ($activities as $act):
                        $filled = self::count_signups($act->id);
                        $total  = (int) $act->spots_needed;
                        $full   = ($filled >= $total);
                        $signups = self::get_signups_for_activity($act->id);
                        $own = 0;
                        foreach ($signups as $s) {
                            if ($user_id && (int) $s->user_id === (int) $user_id) {
                                $own = self::party_size_of($s);
                            }
                        }
                        $signed = $own > 0;
                        $max_party = self::max_party_size($total, $filled, $own);
                        $time_label = self::slot_time_label($sheet, $act);
                    ?>
                        <tr class="azure-vs-activity <?php echo $full ? 'full' : ''; ?> <?php echo $signed ? 'signed-up' : ''; ?>"
                            data-activity-id="<?php echo esc_attr($act->id); ?>"
                            data-activity-name="<?php echo esc_attr($act->name); ?>"
                            data-activity-time="<?php echo esc_attr($time_label); ?>"
                            data-sheet-title="<?php echo esc_attr($sheet->title); ?>">
                            <td>
                                <strong><?php echo esc_html($act->name); ?></strong>
                                <?php if ($act->description): ?>
                                    <div class="azure-vs-act-desc"><?php echo esc_html($act->description); ?></div>
                                <?php endif; ?>
                                <?php if ($signups): ?>
                                    <div class="azure-vs-act-volunteers">
                                        <?php foreach ($signups as $s):
                                            $vol = get_userdata($s->user_id);
                                            $name = $vol ? $vol->display_name : __('Unknown', 'azure-plugin');
                                        ?>
                                            <span class="azure-vs-volunteer <?php echo ($user_id && (int) $s->user_id === (int) $user_id) ? 'is-me' : ''; ?>">
                                                <?php echo esc_html(self::signup_label($name, self::party_size_of($s))); ?>
                                                <?php if ($user_id && (int) $s->user_id === (int) $user_id): ?>
                                                    <button type="button" class="azure-vs-withdraw" data-activity-id="<?php echo esc_attr($act->id); ?>" title="<?php esc_attr_e('Withdraw', 'azure-plugin'); ?>">&times;</button>
                                                <?php endif; ?>
                                            </span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td><?php echo $time_label !== '' ? esc_html($time_label) : '—'; ?></td>
                            <td><?php echo esc_html(sprintf(__('%1$d of %2$d filled', 'azure-plugin'), $filled, $total)); ?></td>
                            <td class="azure-vs-act-action">
                                <?php if ($signed): ?>
                                    <span class="azure-vs-signed-badge"><?php echo esc_html($own > 1
                                        ? sprintf(__('Signed up × %d', 'azure-plugin'), $own)
                                        : __('Signed up', 'azure-plugin')); ?></span>
                                    <?php if ($allow_group && $max_party > 1): ?>
                                        <span class="azure-vs-party-wrap">
                                            <label class="azure-vs-party-label">
                                                <?php esc_html_e('People', 'azure-plugin'); ?>
                                                <input type="number" class="azure-vs-party" min="1" step="1" max="<?php echo (int) $max_party; ?>" value="<?php echo (int) $own; ?>" inputmode="numeric" />
                                            </label>
                                            <button type="button" class="button azure-vs-update-btn"><?php esc_html_e('Update', 'azure-plugin'); ?></button>
                                        </span>
                                    <?php endif; ?>
                                <?php elseif ($full): ?>
                                    <span class="azure-vs-full-badge"><?php esc_html_e('Full', 'azure-plugin'); ?></span>
                                <?php elseif ($user_id): ?>
                                    <?php if ($allow_group && $max_party > 1): ?>
                                        <label class="azure-vs-party-label">
                                            <?php esc_html_e('People', 'azure-plugin'); ?>
                                            <input type="number" class="azure-vs-party" min="1" step="1" max="<?php echo (int) $max_party; ?>" value="1" inputmode="numeric" />
                                        </label>
                                    <?php endif; ?>
                                    <button type="button" class="button azure-vs-signup-btn">
                                        <?php esc_html_e('Sign Up', 'azure-plugin'); ?>
                                    </button>
                                <?php else: ?>
                                    <a class="button azure-vs-signup-btn<?php echo $allow_teen ? ' azure-vs-guest-btn' : ''; ?>" href="<?php echo esc_url($login_url); ?>">
                                        <?php esc_html_e('Sign Up', 'azure-plugin'); ?>
                                    </a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="azure-vs-message" style="display:none;"></p>
            <?php if (!$user_id): ?>
                <div class="azure-vs-login-prompt">
                    <p><?php printf(
                        __('Please %ssign in%s with your usual WordPress account to volunteer.', 'azure-plugin'),
                        '<a href="' . esc_url($login_url) . '">',
                        '</a>'
                    ); ?>
                    <?php if ($allow_teen): ?>
                        <?php esc_html_e('Teen volunteers (13 or older) can sign up with just an email address: click Sign Up.', 'azure-plugin'); ?>
                    <?php endif; ?></p>
                </div>
            <?php endif; ?>

            <?php endif; // closed check ?>
        </div>
        <?php
    }

    // ──────────────────────────────────────────────
    // My Account — Volunteered
    // ──────────────────────────────────────────────

    public static function register_account_endpoint() {
        if (function_exists('add_rewrite_endpoint')) {
            add_rewrite_endpoint('volunteered', EP_ROOT | EP_PAGES);
        }
        add_filter('woocommerce_get_query_vars', array(__CLASS__, 'register_account_query_var'));
        add_filter('request', array(__CLASS__, 'map_account_request'));

        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        $on_endpoint = (bool) preg_match('#/my-account/volunteered(/|$)#', $uri);
        if ($on_endpoint || (function_exists('get_option') && get_option('azure_volunteer_account_flushed') !== 'yes')) {
            if (!self::rewrite_rules_have_volunteered()) {
                add_action('wp_loaded', array(__CLASS__, 'flush_account_endpoint'), 999);
            } elseif (function_exists('update_option') && get_option('azure_volunteer_account_flushed') !== 'yes') {
                update_option('azure_volunteer_account_flushed', 'yes', false);
            }
        }
    }

    /**
     * @param array<string,string> $vars
     * @return array<string,string>
     */
    public static function register_account_query_var($vars) {
        $vars['volunteered'] = 'volunteered';
        return $vars;
    }

    /**
     * @param array<string,mixed> $vars
     * @return array<string,mixed>
     */
    public static function map_account_request($vars) {
        $pagename = isset($vars['pagename']) ? trim((string) $vars['pagename'], '/') : '';
        if ($pagename !== 'my-account/volunteered') {
            return $vars;
        }
        $vars['pagename'] = 'my-account';
        $vars['volunteered'] = '';
        unset($vars['name'], $vars['error']);
        return $vars;
    }

    /**
     * @param mixed $rules
     * @return bool
     */
    public static function rewrite_rules_have_volunteered($rules = null) {
        if ($rules === null) {
            $rules = function_exists('get_option') ? get_option('rewrite_rules') : array();
        }
        if (!is_array($rules)) {
            return false;
        }
        foreach (array_keys($rules) as $pattern) {
            if (strpos((string) $pattern, '/volunteered') !== false) {
                return true;
            }
        }
        return false;
    }

    public static function flush_account_endpoint() {
        if (function_exists('flush_rewrite_rules')) {
            flush_rewrite_rules(false);
        }
        if (function_exists('update_option')) {
            update_option('azure_volunteer_account_flushed', 'yes', false);
        }
    }

    /**
     * @param array<string,string> $items
     * @return array<string,string>
     */
    public static function insert_account_menu_item($items) {
        if (!is_array($items) || isset($items['volunteered'])) {
            return $items;
        }
        $label = function_exists('__') ? __('Signups', 'azure-plugin') : 'Signups';
        foreach (array('profile', 'my-children', 'orders') as $anchor) {
            if (!isset($items[$anchor])) {
                continue;
            }
            $rebuilt = array();
            foreach ($items as $key => $item) {
                $rebuilt[$key] = $item;
                if ($key === $anchor) {
                    $rebuilt['volunteered'] = $label;
                }
            }
            return $rebuilt;
        }
        $items['volunteered'] = $label;
        return $items;
    }

    public function render_account_page() {
        $user_id = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        if (!$user_id) {
            return;
        }
        $feed_url = self::calendar_feed_url($user_id);
        $webcal_url = self::webcal_url($feed_url);
        $subscribe_url = self::calendar_subscribe_url($user_id);
        $signups = self::signups_for_user($user_id);
        $opportunities = self::opportunities_for_user($user_id, $signups);
        $nonce = function_exists('wp_create_nonce') ? wp_create_nonce('azure_volunteer_front') : '';
        $ajax_url = function_exists('admin_url') ? admin_url('admin-ajax.php') : '';
        $template = AZURE_PLUGIN_PATH . 'templates/my-account-volunteered.php';
        if (file_exists($template)) {
            include $template;
        }
    }

    /**
     * @param int $user_id
     * @return string
     */
    public static function calendar_token_for_user($user_id) {
        $user_id = (int) $user_id;
        if (!$user_id || !function_exists('get_user_meta')) {
            return '';
        }
        $token = (string) get_user_meta($user_id, 'pta_volunteer_ics_token', true);
        if ($token !== '') {
            return $token;
        }
        try {
            $token = bin2hex(random_bytes(16));
        } catch (Exception $e) {
            $token = md5(uniqid((string) $user_id, true));
        }
        update_user_meta($user_id, 'pta_volunteer_ics_token', $token);
        return $token;
    }

    /**
     * @param string $token
     * @return int
     */
    public static function user_id_for_calendar_token($token) {
        $token = strtolower((string) $token);
        if (!preg_match('/^[a-f0-9]{32}$/', $token) || !function_exists('get_users')) {
            return 0;
        }
        $users = get_users(array(
            'meta_key'   => 'pta_volunteer_ics_token',
            'meta_value' => $token,
            'number'     => 1,
            'fields'     => 'ID',
        ));
        if (!$users) {
            return 0;
        }
        $first = $users[0];
        return (int) (is_object($first) ? $first->ID : $first);
    }

    /**
     * Static so the RSVP module can serve the same feed when the
     * Volunteer module is off.
     */
    public static function maybe_serve_calendar() {
        if (empty($_GET['pta_volunteer_ics'])) {
            return;
        }
        $token = function_exists('sanitize_text_field')
            ? sanitize_text_field(wp_unslash($_GET['pta_volunteer_ics']))
            : (string) $_GET['pta_volunteer_ics'];
        $user_id = self::user_id_for_calendar_token($token);
        if (!$user_id) {
            if (function_exists('status_header')) {
                status_header(404);
            }
            exit;
        }
        $user = function_exists('get_userdata') ? get_userdata($user_id) : (object) array('ID' => $user_id);
        $ics = self::feed_ics_for_user($user_id, $user);
        if (function_exists('nocache_headers')) {
            nocache_headers();
        }
        header('Content-Type: text/calendar; charset=utf-8');
        header('Cache-Control: private, max-age=300');
        echo $ics;
        exit;
    }

    /**
     * Calendar app choices for one private feed.
     *
     * @param string $feed_url https feed URL
     * @param string $name     calendar name shown in Outlook
     * @return array<int,array{label:string,hint:string,url:string}>
     */
    public static function subscribe_options($feed_url, $name) {
        $feed_url = (string) $feed_url;
        if ($feed_url === '') {
            return array();
        }
        $webcal = self::webcal_url($feed_url);
        $add_from_web = 'calendar/0/addfromweb?url=' . rawurlencode($feed_url) . '&name=' . rawurlencode((string) $name);
        return array(
            array('label' => 'Apple Calendar or Outlook app', 'hint' => 'iPhone, iPad, Mac, Outlook for Windows', 'url' => $webcal),
            array('label' => 'Google Calendar', 'hint' => 'Gmail and Android', 'url' => 'https://calendar.google.com/calendar/render?cid=' . rawurlencode($webcal)),
            array('label' => 'Outlook.com', 'hint' => 'Hotmail, Live and Outlook.com accounts', 'url' => 'https://outlook.live.com/' . $add_from_web),
            array('label' => 'Microsoft 365', 'hint' => 'Work or school Outlook on the web', 'url' => 'https://outlook.office.com/' . $add_from_web),
        );
    }

    /**
     * @param string $feed_url
     * @param string $site_name
     * @return string
     */
    public static function subscribe_page_html($feed_url, $site_name) {
        $name = trim((string) $site_name) !== '' ? trim((string) $site_name) . ' volunteering' : 'Volunteering';
        $e = function ($v) {
            return self::email_text($v);
        };
        $with_rsvp = class_exists('Azure_Event_Rsvp');
        $heading = $with_rsvp ? 'Subscribe to your volunteer shifts and RSVPs' : 'Subscribe to your volunteer shifts';
        $blurb = $with_rsvp
            ? 'Pick your calendar. It checks this private link and adds or drops shifts and events when you sign up, RSVP or cancel.'
            : 'Pick your calendar. It checks this private link and adds or drops shifts when you sign up or cancel.';
        $buttons = '';
        foreach (self::subscribe_options($feed_url, $name) as $opt) {
            $buttons .= '<a class="opt" href="' . $e($opt['url']) . '"><strong>' . $e($opt['label']) . '</strong><span>' . $e($opt['hint']) . '</span></a>';
        }
        return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow">'
            . '<title>' . $e('Subscribe to your shifts — ' . $name) . '</title>'
            . '<style>body{margin:0;background:#f6f6f6;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Helvetica,Arial,sans-serif;color:#1d2327}'
            . '.card{max-width:520px;margin:32px auto;background:#fff;border-radius:8px;padding:28px;box-shadow:0 1px 3px rgba(0,0,0,.05)}'
            . 'h1{font-size:22px;margin:0 0 8px}p{font-size:15px;line-height:1.5;color:#3c434a;margin:0 0 16px}'
            . '.opt{display:block;padding:14px 16px;margin:0 0 10px;border:1px solid #dcdcde;border-radius:6px;text-decoration:none;color:#1d2327}'
            . '.opt:first-of-type{background:#0078d4;border-color:#0078d4;color:#fff}.opt span{display:block;font-size:13px;opacity:.8;margin-top:2px}'
            . 'input{width:100%;box-sizing:border-box;padding:8px;font-size:13px;border:1px solid #dcdcde;border-radius:4px}</style></head><body>'
            . '<div class="card"><p style="font-size:13px;color:#646970;margin:0 0 8px">' . $e($site_name) . '</p>'
            . '<h1>' . $e($heading) . '</h1>'
            . '<p>' . $e($blurb) . '</p>'
            . $buttons
            . '<p style="margin-top:20px">Another app? Paste this link where it asks for a calendar URL:</p>'
            . '<input type="text" readonly value="' . $e($feed_url) . '" onfocus="this.select()">'
            . '<p style="font-size:13px;color:#646970;margin-top:12px">Keep this link private. Anyone with it can see your ' . ($with_rsvp ? 'shifts and RSVPs' : 'shifts') . '.</p>'
            . '</div></body></html>';
    }

    public static function maybe_serve_subscribe_page() {
        if (empty($_GET['pta_volunteer_subscribe'])) {
            return;
        }
        $token = function_exists('sanitize_text_field')
            ? sanitize_text_field(wp_unslash($_GET['pta_volunteer_subscribe']))
            : (string) $_GET['pta_volunteer_subscribe'];
        $user_id = self::user_id_for_calendar_token($token);
        if (function_exists('nocache_headers')) {
            nocache_headers();
        }
        if (!$user_id) {
            if (function_exists('status_header')) {
                status_header(404);
            }
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        echo self::subscribe_page_html(self::calendar_feed_url($user_id), self::site_name());
        exit;
    }

    /**
     * @param int $user_id
     * @return array<int,array{sheet:object,activity:object,signup_id:int}>
     */
    public static function signups_for_user($user_id) {
        global $wpdb;
        $user_id = (int) $user_id;
        $signups_t = Azure_Database::get_table_name('volunteer_signups');
        $activities_t = Azure_Database::get_table_name('volunteer_activities');
        $sheets_t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$user_id || !$signups_t || !$activities_t || !$sheets_t) {
            return array();
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT su.id AS signup_id, su.activity_id, su.party_size,
                    a.name AS activity_name, a.description AS activity_description,
                    a.spots_needed, a.slot_start, a.slot_end, a.sheet_id,
                    sh.title, sh.event_date, sh.event_location, sh.grade, sh.teacher,
                    sh.pta_event_id, sh.status, sh.allow_group
             FROM {$signups_t} su
             INNER JOIN {$activities_t} a ON a.id = su.activity_id
             INNER JOIN {$sheets_t} sh ON sh.id = a.sheet_id
             WHERE su.user_id = %d AND sh.is_template = 0 AND sh.status <> 'trashed'
             ORDER BY COALESCE(a.slot_start, sh.event_date) ASC, su.id ASC",
            $user_id
        ));
        $out = array();
        foreach ((array) $rows as $row) {
            $out[] = self::pair_from_row($row);
        }
        return $out;
    }

    /**
     * Open shifts this school year that still have room and match this family.
     *
     * @param int $user_id
     * @param array<int,array{sheet:object,activity:object}>|null $signups
     * @return array{label:string,general:array,specific:array,children:array}
     */
    public static function opportunities_for_user($user_id, $signups = null) {
        $bounds = self::school_year_bounds();
        $children = self::children_audience($user_id);
        if ($signups === null) {
            $signups = self::signups_for_user($user_id);
        }
        $taken = array();
        foreach ($signups as $row) {
            $taken[(int) ($row['activity']->id ?? 0)] = true;
        }
        $sheets = self::open_sheets_in_range($bounds['today'], $bounds['until']);
        $general = array();
        $specific = array();
        foreach ($sheets as $sheet) {
            if (!self::sheet_matches_children($sheet, $children)) {
                continue;
            }
            $slots = array();
            foreach (self::get_activities((int) $sheet->id) as $activity) {
                $activity_id = (int) $activity->id;
                if (!empty($taken[$activity_id])) {
                    continue;
                }
                if (!self::slot_is_upcoming($sheet, $activity)) {
                    continue;
                }
                $needed = max(1, (int) $activity->spots_needed);
                $filled = (int) self::count_signups($activity_id);
                if ($filled >= $needed) {
                    continue;
                }
                $slots[] = array(
                    'activity' => $activity,
                    'filled'   => $filled,
                    'needed'   => $needed,
                );
            }
            if (!$slots) {
                continue;
            }
            $label = self::opportunity_group_label((string) $sheet->title);
            $bucket = self::sheet_is_general($sheet) ? 'general' : 'specific';
            $entry = array('sheet' => $sheet, 'slots' => $slots);
            if ($bucket === 'general') {
                $general[$label][] = $entry;
            } else {
                $specific[$label][] = $entry;
            }
        }
        ksort($general);
        ksort($specific);
        return array(
            'label'    => $bounds['label'],
            'general'  => $general,
            'specific' => $specific,
            'children' => $children,
        );
    }

    /**
     * @param int $user_id
     * @return array<int,array{grade:string,teacher:string}>
     */
    public static function children_audience($user_id) {
        if (!class_exists('Azure_User_Children')) {
            return array();
        }
        $out = array();
        foreach ((array) Azure_User_Children::get_children_for_user((int) $user_id) as $child) {
            $child_id = (int) ($child->id ?? 0);
            $meta = $child_id ? Azure_User_Children::get_child_meta($child_id) : array();
            $out[] = array(
                'grade'   => Azure_User_Children::grade_from_meta($meta),
                'teacher' => Azure_User_Children::teacher_from_meta($meta),
            );
        }
        return $out;
    }

    /**
     * @param string $from Inclusive datetime.
     * @param string $until Exclusive datetime.
     * @return object[]
     */
    public static function open_sheets_in_range($from, $until) {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$t) {
            return array();
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$t}
             WHERE is_template = 0 AND status = 'open'
               AND event_date >= %s AND event_date < %s
             ORDER BY event_date ASC, title ASC",
            $from,
            $until
        ));
        return is_array($rows) ? $rows : array();
    }

    /**
     * @param object $row
     * @return array{sheet:object,activity:object,signup_id:int}
     */
    public static function pair_from_row($row) {
        $sheet = (object) array(
            'id'             => (int) ($row->sheet_id ?? 0),
            'title'          => (string) ($row->title ?? ''),
            'event_date'     => (string) ($row->event_date ?? ''),
            'event_location' => (string) ($row->event_location ?? ''),
            'grade'          => (string) ($row->grade ?? ''),
            'teacher'        => (string) ($row->teacher ?? ''),
            'pta_event_id'   => (int) ($row->pta_event_id ?? 0),
            'status'         => (string) ($row->status ?? ''),
            'allow_group'    => (int) ($row->allow_group ?? 0),
        );
        $activity = (object) array(
            'id'           => (int) ($row->activity_id ?? 0),
            'sheet_id'     => (int) ($row->sheet_id ?? 0),
            'name'         => (string) ($row->activity_name ?? ''),
            'description'  => (string) ($row->activity_description ?? ''),
            'spots_needed' => (int) ($row->spots_needed ?? 1),
            'slot_start'   => (string) ($row->slot_start ?? ''),
            'slot_end'     => (string) ($row->slot_end ?? ''),
        );
        return array(
            'sheet'      => $sheet,
            'activity'   => $activity,
            'signup_id'  => (int) ($row->signup_id ?? 0),
            'party_size' => self::party_size_of($row),
        );
    }

    // ──────────────────────────────────────────────
    // Frontend assets
    // ──────────────────────────────────────────────

    public function maybe_enqueue_frontend() {
        global $post;
        $need = false;
        if (function_exists('is_singular') && is_singular('pta_event') && $post) {
            $need = !empty(self::get_sheets_for_event((int) $post->ID));
        }
        if (!$need && $post && function_exists('has_shortcode') && has_shortcode($post->post_content, 'volunteer_signup')) {
            $need = true;
        }
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        if (!$need && preg_match('#/my-account/volunteered(/|$)#', $uri)) {
            $need = true;
        }
        if (!$need && function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('volunteered')) {
            $need = true;
        }
        if (!$need) {
            return;
        }

        wp_enqueue_style(
            'azure-volunteer-frontend',
            AZURE_PLUGIN_URL . 'css/volunteer-frontend.css',
            array(),
            defined('AZURE_PLUGIN_VERSION') ? AZURE_PLUGIN_VERSION : '1.0'
        );

        wp_enqueue_script(
            'azure-volunteer-frontend',
            AZURE_PLUGIN_URL . 'js/volunteer-frontend.js',
            array('jquery'),
            defined('AZURE_PLUGIN_VERSION') ? AZURE_PLUGIN_VERSION : '1.0',
            true
        );

        wp_localize_script('azure-volunteer-frontend', 'azureVolunteer', array(
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('azure_volunteer_front'),
            'i18n'    => array(
                'saving'   => __('Saving...', 'azure-plugin'),
                'saved'    => __('Saved!', 'azure-plugin'),
                'error'    => __('Something went wrong.', 'azure-plugin'),
                'confirm_title' => __('Confirm sign-up', 'azure-plugin'),
                'confirm_btn' => __('Confirm sign-up', 'azure-plugin'),
                'cancel' => __('Cancel', 'azure-plugin'),
                'confirm_withdraw' => __('Withdraw from this activity?', 'azure-plugin'),
                /* translators: %d: number of people */
                'party_people' => __('For %d people', 'azure-plugin'),
                /* translators: %d: spaces left */
                'party_max' => __('Only %d spaces are left.', 'azure-plugin'),
                'party_whole' => __('Enter a whole number of people, 1 or more.', 'azure-plugin'),
                /* translators: %d: number of people already booked */
                'party_same' => __('You are already signed up for %d. Change the number, then press Update.', 'azure-plugin'),
                'donate_intro' => __('Thanks for signing up! You chose to donate. Pick an amount:', 'azure-plugin'),
                'donate_done' => __('Done', 'azure-plugin'),
                'guest_title' => __('Sign up to volunteer', 'azure-plugin'),
                'guest_intro' => __('Sign in with your account, or sign up as a teen volunteer.', 'azure-plugin'),
                'sign_in' => __('Sign in', 'azure-plugin'),
                'parent_sign_in' => __('Parent Sign In', 'azure-plugin'),
                'teen_btn' => __('Teen volunteer', 'azure-plugin'),
                'teen_title' => __('Teen volunteer sign-up', 'azure-plugin'),
                'teen_age' => __('I attest I am 13 years or older', 'azure-plugin'),
                /* translators: %s: contact email address */
                'teen_training' => __('I have completed or will complete the LWSD volunteer training (email %s with questions)', 'azure-plugin'),
                'teen_contact' => self::teen_contact_email(),
                'teen_email' => __('Email address', 'azure-plugin'),
                'teen_privacy' => __('We only keep your email address, to confirm and remind you about this shift. It is deleted after June 30 and never added to newsletters.', 'azure-plugin'),
                'teen_submit' => __('Sign up', 'azure-plugin'),
                'teen_ticks' => __('Please tick both boxes to sign up.', 'azure-plugin'),
                'teen_bad_email' => __('Please enter a valid email address.', 'azure-plugin'),
            ),
        ));
    }

    // ──────────────────────────────────────────────
    // Admin helpers (PTA event picker)
    // ──────────────────────────────────────────────

    /**
     * List upcoming pta_event posts for the admin "link to event" picker.
     * Returns an array of {id, title, date, location} sorted by start date.
     */
    public static function get_pta_events_for_dropdown($include_id = 0) {
        $events = get_posts(array(
            'post_type'      => 'pta_event',
            'posts_per_page' => 100,
            'post_status'    => 'publish',
            'orderby'        => 'meta_value',
            'meta_key'       => '_EventStartDate',
            'order'          => 'ASC',
            'meta_query'     => array(array(
                'key'     => '_EventStartDate',
                'value'   => date('Y-m-d'),
                'compare' => '>=',
                'type'    => 'DATE',
            )),
        ));
        $seen = array();
        $out = array();
        foreach ($events as $e) {
            $out[] = self::event_dropdown_row($e);
            $seen[(int) $e->ID] = true;
        }
        $include_id = (int) $include_id;
        if ($include_id && empty($seen[$include_id])) {
            $extra = get_post($include_id);
            if ($extra && $extra->post_type === 'pta_event') {
                array_unshift($out, self::event_dropdown_row($extra));
            }
        }
        return $out;
    }

    private static function event_dropdown_row($e) {
        $start = get_post_meta($e->ID, '_EventStartDate', true);
        $venue_id = get_post_meta($e->ID, '_EventVenueID', true);
        $location = '';
        if ($venue_id) {
            $location = get_the_title($venue_id);
        }
        if ($location === '') {
            $location = (string) get_post_meta($e->ID, '_EventVenue', true);
        }
        return array(
            'id'       => $e->ID,
            'title'    => $e->post_title,
            'date'     => $start,
            'location' => $location,
        );
    }

    /**
     * One row per Outlook series. The option value is the next upcoming
     * occurrence so saving can copy the sheet onto every date in the series.
     *
     * @return array<int,array{id:int,title:string,date:string,location:string,count:int,series_key:string}>
     */
    public static function get_recurring_series_for_dropdown() {
        if (!function_exists('get_posts')) {
            return array();
        }
        $events = get_posts(array(
            'post_type'      => 'pta_event',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'meta_query'     => array(array(
                'key'     => '_outlook_series_master_id',
                'value'   => '',
                'compare' => '!=',
            )),
        ));
        $groups = array();
        $today = function_exists('current_time') ? current_time('Y-m-d') : date('Y-m-d');
        foreach ($events as $e) {
            $cal = (string) get_post_meta($e->ID, '_outlook_calendar_id', true);
            $master = (string) get_post_meta($e->ID, '_outlook_series_master_id', true);
            $key = self::build_series_key($cal, $master, $e->post_title);
            if ($key === '') {
                continue;
            }
            $start = (string) get_post_meta($e->ID, '_EventStartDate', true);
            if (!isset($groups[$key])) {
                $row = self::event_dropdown_row($e);
                $row['series_key'] = $key;
                $row['count'] = 0;
                $row['next_date'] = '';
                $groups[$key] = $row;
            }
            $groups[$key]['count']++;
            $day = substr($start, 0, 10);
            $is_upcoming = $day !== '' && $day >= $today;
            $picked = (string) $groups[$key]['next_date'];
            $picked_upcoming = $picked !== '' && substr($picked, 0, 10) >= $today;
            $replace = $picked === ''
                || ($is_upcoming && !$picked_upcoming)
                || ($is_upcoming && $picked_upcoming && $start < $picked)
                || (!$picked_upcoming && !$is_upcoming && $start > $picked);
            if ($replace) {
                $row = self::event_dropdown_row($e);
                $groups[$key]['id'] = $row['id'];
                $groups[$key]['title'] = $row['title'];
                $groups[$key]['date'] = $row['date'];
                $groups[$key]['location'] = $row['location'];
                $groups[$key]['next_date'] = $start;
            }
        }
        $out = array_values($groups);
        usort($out, function ($a, $b) {
            return strcasecmp((string) $a['title'], (string) $b['title']);
        });
        return $out;
    }

    /**
     * Back-compat shim: any external code still calling the legacy
     * `get_tec_events_for_dropdown()` continues to work and now reads
     * pta_event under the hood. Safe to remove in a future major.
     */
    public static function get_tec_events_for_dropdown() {
        return self::get_pta_events_for_dropdown();
    }
}
