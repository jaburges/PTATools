<?php
/** Run: php tests/test-volunteer-operational-access.php */
require_once __DIR__ . '/wp-shim.php';
require_once __DIR__ . '/sqlite-wpdb.php';
require_once dirname(__DIR__) . '/Azure Plugin/includes/class-volunteer-signup.php';

function current_user_can($cap) { return in_array($cap, $GLOBALS['caps'], true); }
function get_current_user_id() { return 7; }
function apply_filters($hook, $value, ...$args) {
    return $hook === 'pta_volunteer_sheet_user_assigned' && $args === array(3, 7) ? true : $value;
}
function absint($value) { return abs((int) $value); }
function check_ajax_referer(...$args) { return true; }
function check_admin_referer(...$args) { return true; }
function esc_html__($text, $domain) { return $text; }
function wp_die($message, $status) { throw new RuntimeException($message, $status); }
function wp_send_json_error($message, $status = 400) { throw new RuntimeException($message, $status); }
function wp_send_json_success($data) { throw new RuntimeException('success', 200); }
function call_sheet_action($method, $input) {
    $_GET = $_POST = $input;
    $signup = (new ReflectionClass(Azure_Volunteer_Signup::class))->newInstanceWithoutConstructor();
    try {
        $signup->$method();
    } catch (RuntimeException $e) {
        return $e->getCode();
    }
    return 0;
}

$t = new TestRunner('Volunteer operational access');
$wpdb = new Sqlite_WPDB();
$wpdb->exec("CREATE TABLE wp_azure_volunteer_sheets (
    id INTEGER PRIMARY KEY, created_by INTEGER, is_template INTEGER, template_id INTEGER,
    status TEXT DEFAULT 'open', event_date TEXT, created_at TEXT
)");
$wpdb->exec("INSERT INTO wp_azure_volunteer_sheets (id, created_by, is_template, template_id) VALUES
    (1, 7, 0, 5), (2, 8, 0, 5), (3, 8, 0, 0), (4, 0, 0, 0), (5, 7, 1, 0)");
$wpdb->exec('CREATE TABLE wp_azure_volunteer_activities (id INTEGER, sheet_id INTEGER, sort_order INTEGER)');
$v = Azure_Volunteer_Signup::class;
$caps = array('access_pta_tools');
$t->equals(array(), $v::rest_sheet_summaries(), 'workspace-only users cannot list sheets');
$t->equals(null, $v::rest_sheet_detail(1), 'workspace-only users cannot read even their own sheet');
$caps = array('pta_volunteer_assigned');
$t->equals(array(1, 3), array_column($v::rest_sheet_summaries(), 'id'), 'only owned and explicitly assigned dates appear');
$t->equals(3, $v::rest_sheet_detail(3)['id'], 'an explicit assignment grants that sheet');
$t->equals(null, $v::rest_sheet_detail(2), 'another date in the series remains private');
$t->equals(null, $v::rest_sheet_detail(4), 'unknown owner fails closed');
$t->equals(200, call_sheet_action('ajax_get_sheet', array('sheet_id' => 1)), 'editor opens an owned date');
foreach (array('ajax_get_sheet', 'ajax_save_sheet', 'ajax_delete_sheet', 'handle_export_csv') as $method) {
    $t->check(call_sheet_action($method, array('sheet_id' => 2, 'created_by' => 7)) >= 400, $method . ' ignores a forged creator');
}
$t->equals(403, call_sheet_action('ajax_save_sheet', array('sheet_id' => 1, 'apply_to_series' => 1)), 'one date cannot rewrite siblings');
$t->equals(403, call_sheet_action('ajax_save_sheet', array('sheet_id' => 5)), 'omitting the recurring flag cannot bypass template protection');
$t->equals(403, call_sheet_action('ajax_delete_sheet', array('sheet_id' => 1, 'series' => 1)), 'one date cannot delete siblings');
$t->equals(400, call_sheet_action('ajax_series_preview', array('sheet_id' => 5)), 'series preview is not a single-sheet operation');
$caps = array('pta_volunteer_all');
$t->equals(array(1, 2, 3, 4), array_column($v::rest_sheet_summaries(), 'id'), 'coordinator sees all dates');
$t->check($v::user_can_manage_sheet($v::get_sheet(5)), 'coordinator manages templates');
$t->equals(0, call_sheet_action('save_reminder_settings', array('azure_volunteer_reminder_settings' => 1)), 'even the coordinator cannot change global reminders');
$caps = array('manage_options');
$t->check($v::user_can_manage_sheet($v::get_sheet(2)), 'administrator retains access');
exit($t->finish() > 0 ? 1 : 0);
