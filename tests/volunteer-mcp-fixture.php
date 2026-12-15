<?php
/**
 * Volunteer MCP fixture: the real AI Connectors dispatcher over in-memory
 * SQLite copies of the volunteer tables, a few calendar events, and
 * volunteers with names and emails that must never reach the audit log.
 */
require_once __DIR__ . '/ai-connectors-shim.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-ai-connectors-module.php';
Azure_AI_Connectors_Module::load();

function sanitize_textarea_field($s) { return trim(strip_tags((string) $s)); }
function get_post($id) {
    $e = $GLOBALS['vol_events'][(int) $id] ?? null;
    return $e ? (object) array('ID' => (int) $id, 'post_title' => $e['title'], 'post_type' => $e['type'] ?? 'pta_event', 'post_status' => $e['status'] ?? 'publish') : null;
}
function get_post_type($id) { $p = get_post($id); return $p ? $p->post_type : false; }
function get_the_title($id) { $p = get_post($id); return $p ? $p->post_title : ''; }
function get_permalink($id) { return 'https://example.test/events/' . (int) $id . '/'; }
function get_posts($args = array()) {
    return array_keys(array_filter($GLOBALS['vol_events'], function ($e) { return ($e['type'] ?? 'pta_event') === 'pta_event'; }));
}

/** Y-m-d $days from today, in the site timezone. */
function vol_day($days) {
    return gmdate('Y-m-d', strtotime(current_time('Y-m-d') . ' ' . ($days >= 0 ? '+' : '') . $days . ' days'));
}

/** Keep the MySQL lock trace, but exercise actual commits and rollbacks in SQLite. */
class Volunteer_MCP_DB extends Sqlite_WPDB {
    public $engines = 3;
    public $trace = array();
    public $fail_sql = '';
    public $fail_nth = 1;
    public $fail_result = false;

    private function fails($sql) {
        $this->trace[] = $sql;
        $this->last_error = '';
        if ($this->fail_sql !== '' && strpos($sql, $this->fail_sql) !== false && --$this->fail_nth === 0) {
            if ($this->fail_result === false) {
                $this->last_error = 'Injected failure for ada.lovelace@example.test';
            }
            return true;
        }
        return false;
    }

    public function get_var($sql) {
        if ($this->fails($sql)) {
            return null;
        }
        return strpos($sql, 'information_schema.TABLES') !== false ? $this->engines : parent::get_var($sql);
    }

    public function get_results($sql, $output = 'OBJECT') {
        if ($this->fails($sql)) {
            return array();
        }
        return parent::get_results(preg_replace('/ FOR UPDATE$/', '', $sql), $output);
    }

    public function query($sql) {
        if ($this->fails($sql)) {
            return $this->fail_result;
        }
        if ($sql === 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') {
            return 0;
        }
        return parent::query($sql === 'START TRANSACTION' ? 'BEGIN' : $sql);
    }
}

/** Fresh site: users 1-5 staff, 20-22 volunteers, sheets 10-14. */
function volunteer_fixture() {
    AI_Test::reset(new Volunteer_MCP_DB());
    WP_Shim::$settings = array('enable_ai_connectors' => true, 'enable_volunteer' => true);
    $db = $GLOBALS['wpdb'];
    $db->exec("CREATE TABLE wp_azure_volunteer_sheets (
        id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, description TEXT, pta_event_id INTEGER DEFAULT 0,
        event_date TEXT DEFAULT NULL, event_location TEXT DEFAULT '', grade TEXT DEFAULT '', teacher TEXT DEFAULT '',
        status TEXT DEFAULT 'open', allow_group INTEGER NOT NULL DEFAULT 0, allow_teen INTEGER NOT NULL DEFAULT 0,
        donate_url TEXT DEFAULT '', donate_label TEXT DEFAULT '', donate_amounts TEXT DEFAULT '',
        is_template INTEGER NOT NULL DEFAULT 0, template_id INTEGER DEFAULT 0, series_key TEXT DEFAULT '',
        outlook_calendar_id TEXT DEFAULT '', created_by INTEGER DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT)");
    $db->exec("CREATE TABLE wp_azure_volunteer_activities (
        id INTEGER PRIMARY KEY AUTOINCREMENT, sheet_id INTEGER NOT NULL, name TEXT NOT NULL, description TEXT,
        spots_needed INTEGER NOT NULL DEFAULT 1, slot_start TEXT, slot_end TEXT, donate_prompt INTEGER NOT NULL DEFAULT 0,
        sort_order INTEGER DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    $db->exec("CREATE TABLE wp_azure_volunteer_signups (
        id INTEGER PRIMARY KEY AUTOINCREMENT, activity_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
        party_size INTEGER NOT NULL DEFAULT 1, signed_up_at TEXT DEFAULT CURRENT_TIMESTAMP, reminder_sent INTEGER DEFAULT 0,
        reminders_sent TEXT DEFAULT '', UNIQUE (activity_id, user_id))");

    $next = vol_day(10);
    $later = vol_day(40);
    $past = vol_day(-10);
    $GLOBALS['vol_events'] = array(
        301 => array('title' => 'Book Fair', 'start' => $next . ' 15:00:00', 'venue' => 'Library'),
        302 => array('title' => 'Science Night', 'start' => $later . ' 18:00:00', 'venue' => 'Gym'),
        303 => array('title' => 'Private board meeting', 'start' => $later . ' 19:00:00', 'status' => 'private'),
        401 => array('title' => 'Art Docent', 'start' => vol_day(7) . ' 12:30:00', 'master' => 'ART'),
        402 => array('title' => 'Art Docent', 'start' => vol_day(14) . ' 12:30:00', 'master' => 'ART'),
        403 => array('title' => 'Art Docent', 'start' => vol_day(21) . ' 12:30:00', 'master' => 'ART'),
        900 => array('title' => 'A blog post', 'type' => 'post'),
    );
    foreach ($GLOBALS['vol_events'] as $id => $e) {
        update_post_meta($id, '_EventStartDate', $e['start'] ?? '');
        update_post_meta($id, '_EventVenue', $e['venue'] ?? '');
        if (!empty($e['master'])) {
            update_post_meta($id, '_outlook_calendar_id', 'CAL');
            update_post_meta($id, '_outlook_series_master_id', $e['master']);
        }
    }

    AI_Test::add_user(1, array('administrator'), 'admin');
    AI_Test::add_user(2, array('azuread'), 'entra');
    AI_Test::add_user(3, array('editor'), 'editor')->allcaps = array('read' => true, 'edit_posts' => true, 'edit_pages' => true,
        'publish_posts' => true, 'delete_posts' => true, 'upload_files' => true, 'read_private_posts' => true);
    AI_Test::add_user(4, array('shop_manager'), 'shop');
    AI_Test::add_user(5, array('subscriber'), 'parent');
    $ada = AI_Test::add_user(20, array('subscriber'), 'ada');
    $ada->display_name = 'Ada Lovelace';
    $ada->user_email = 'ada.lovelace@example.test';
    $grace = AI_Test::add_user(21, array('subscriber'), 'grace');
    $grace->display_name = '=Grace Hopper';
    $grace->user_email = 'grace.hopper@example.test';
    $teen = AI_Test::add_user(22, array('teen_volunteer'), 'teen-abc');
    $teen->display_name = 'Teen volunteer';
    $teen->user_email = 'teen.helper@example.test';

    $sheets = array(
        // Single sheet on the Book Fair, two slots.
        array('id' => 10, 'title' => 'Book Fair helpers', 'description' => 'Help sell books', 'pta_event_id' => 301, 'event_date' => $next . ' 15:00:00', 'event_location' => 'Library', 'allow_group' => 1),
        // Undated, unlinked single sheet.
        array('id' => 11, 'title' => 'Garden crew', 'event_location' => 'Courtyard', 'status' => 'closed'),
        // Past sheet.
        array('id' => 12, 'title' => 'Fall picnic', 'event_date' => $past . ' 11:00:00', 'event_location' => 'Field'),
        // Series template and one copied date.
        array('id' => 13, 'title' => 'Art Docent', 'is_template' => 1, 'series_key' => Azure_Volunteer_Signup::build_series_key('CAL', 'ART', ''), 'outlook_calendar_id' => 'CAL'),
        array('id' => 14, 'title' => 'Art Docent', 'template_id' => 13, 'pta_event_id' => 401, 'event_date' => vol_day(7) . ' 12:30:00', 'series_key' => Azure_Volunteer_Signup::build_series_key('CAL', 'ART', '')),
    );
    foreach ($sheets as $sheet) {
        $db->insert('wp_azure_volunteer_sheets', $sheet);
    }
    $acts = array(
        array('id' => 100, 'sheet_id' => 10, 'name' => 'Cashier', 'spots_needed' => 3, 'slot_start' => $next . ' 15:00:00', 'slot_end' => $next . ' 16:00:00', 'sort_order' => 0),
        array('id' => 101, 'sheet_id' => 10, 'name' => 'Setup', 'spots_needed' => 2, 'sort_order' => 1),
        array('id' => 110, 'sheet_id' => 11, 'name' => 'Weeding', 'spots_needed' => 4),
        array('id' => 120, 'sheet_id' => 12, 'name' => 'Grill', 'spots_needed' => 1),
        array('id' => 130, 'sheet_id' => 13, 'name' => 'Docent', 'spots_needed' => 2),
        array('id' => 140, 'sheet_id' => 14, 'name' => 'Docent', 'spots_needed' => 2),
    );
    foreach ($acts as $act) {
        $db->insert('wp_azure_volunteer_activities', $act);
    }
    $signups = array(
        array('activity_id' => 100, 'user_id' => 20, 'party_size' => 2, 'signed_up_at' => '2026-09-01 10:00:00'),
        array('activity_id' => 100, 'user_id' => 22, 'party_size' => 1, 'signed_up_at' => '2026-09-02 10:00:00'),
        array('activity_id' => 101, 'user_id' => 21, 'party_size' => 1, 'signed_up_at' => '2026-09-03 10:00:00'),
        array('activity_id' => 120, 'user_id' => 20, 'party_size' => 1, 'signed_up_at' => '2026-08-01 10:00:00'),
        array('activity_id' => 140, 'user_id' => 21, 'party_size' => 1, 'signed_up_at' => '2026-09-04 10:00:00'),
    );
    foreach ($signups as $row) {
        $db->insert('wp_azure_volunteer_signups', $row);
    }
    AI_Test::login(1);
    return $db;
}

/** Call a tool as the logged-in user; returns structuredContent, or the error text when $expect_error. */
function volunteer_rpc($name, array $args = array(), $expect_error = false, ?array $scopes = null) {
    $request = array('jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 1,
        'params' => array('name' => $name, 'arguments' => $args));
    $reply = Azure_AI_Connectors_MCP::handle_message($request,
        array('user' => wp_get_current_user(), 'scopes' => $scopes ?? Azure_AI_Connectors_Policy::scopes()))['result'];
    if ($reply['isError'] !== $expect_error) {
        throw new RuntimeException($name . ': ' . $reply['content'][0]['text']);
    }
    if ($expect_error) {
        return $reply['content'][0]['text'];
    }
    return json_decode(wp_json_encode($reply['structuredContent'] ?? array()), true);
}

function volunteer_tool_names(array $tools) {
    $names = preg_grep('/^vol_/', array_keys($tools));
    sort($names);
    return array_values($names);
}
