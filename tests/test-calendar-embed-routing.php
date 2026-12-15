<?php
// Real admin handlers and mailbox selection, no Graph requests.
require_once __DIR__ . '/wp-shim.php';
require_once dirname(__DIR__) . '/Azure Plugin/includes/class-calendar-connections.php';
require_once dirname(__DIR__) . '/Azure Plugin/includes/class-admin.php';
require_once dirname(__DIR__) . '/Azure Plugin/includes/class-pta-roster-access.php';

class Azure_Settings {
    public static function get_all_settings() { return WP_Shim::$settings; }
    public static function is_module_enabled($module) { return !empty(WP_Shim::$settings["enable_$module"]); }
    public static function update_settings($changes) {
        WP_Shim::$settings = array_merge(WP_Shim::$settings, $changes);
        return true;
    }
}
class Azure_Calendar_Series_Auth {
    public static function is_ready() { return true; }
}
class Azure_Calendar_GraphAPI {
    public static $calls = [];
    public static $error = null;
    public function get_all_mailbox_calendars($account, $mailboxes) {
        return [['id'=>'a', 'mailbox_email'=>$mailboxes[0]], ['id'=>'b', 'mailbox_email'=>$mailboxes[1]]];
    }
    public function get_calendar_events(...$args) {
        self::$calls[] = $args;
        return [['title'=>'School play','description'=>'Not displayed']];
    }
    public function get_last_fetch_error() { return self::$error; }
}
function current_user_can($cap) { return in_array($cap, $GLOBALS['grants'], true); }
function wp_get_current_user() { return (object) ['roles'=>$GLOBALS['roles']]; }
function wp_unslash($s) { return $s; }
function sanitize_email($email) { return $email; }
function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL); }
function wp_verify_nonce($nonce, $action) { return $nonce === 'ok' && $action === 'azure_plugin_nonce'; }
// Emulate WordPress ending the request, outside catch (Exception).
class JsonResult extends Error {
    public function __construct(public bool $success, public mixed $data) { parent::__construct(); }
}
function wp_send_json_success($data) { throw new JsonResult(true, $data); }
function wp_send_json_error($data) { throw new JsonResult(false, $data); }
function request_result($method, array $changes = []) {
    global $admin;
    $_POST = $changes + ['nonce'=>'ok', 'calendar_id'=>'b', 'mailbox_email'=>'second@example.org', 'enabled'=>'true'];
    try {
        $admin->$method();
    } catch (JsonResult $response) {
        return $response;
    }
    throw new RuntimeException('Handler did not send a response');
}

$t = new TestRunner('Calendar Embed routing');
$admin = (new ReflectionClass(Azure_Admin::class))->newInstanceWithoutConstructor();
WP_Shim::$settings = ['enable_calendar'=>true, 'calendar_embed_mailboxes'=>['first@example.org','second@example.org']];
$preview = 'ajax_calendar_get_events';
$toggle = 'ajax_toggle_calendar_embed';
$grants = ['pta_calendar_view'];
$roles = ['azuread'];
foreach ([$preview, $toggle] as $method) {
    $t->check(!request_result($method)->success, "$method: view-only is insufficient");
}
$grants = ['pta_calendar_embed'];
foreach ([$preview, $toggle] as $method) {
    foreach (['nonce'=>'bad', 'mailbox_email'=>'first@example.org', 'calendar_id'=>'missing'] as $key=>$value) {
        $t->check(!request_result($method, [$key=>$value])->success, "$method: reject invalid $key");
    }
}
$t->equals([], Azure_Calendar_GraphAPI::$calls, 'no event requests for rejected targets');
$t->check(!isset(WP_Shim::$settings['calendar_embed_enabled_calendars']), 'rejected toggles do not save');
$result = request_result($preview, ['user_email'=>'ignored@example.org','max_events'=>99]);
$t->check($result->success && $result->data[0]['title'] === 'School play' && !isset($result->data[0]['description']), 'delegated preview returns display fields');
$args = Azure_Calendar_GraphAPI::$calls[0];
$t->equals(['b',10,'','second@example.org'], [$args[0],$args[3],$args[5],$args[6]], 'selected mailbox passed separately from optional shared account');
$t->check(request_result($toggle)->success, 'delegate can publish');
$t->equals(['second@example.org::b'], WP_Shim::$settings['calendar_embed_enabled_calendars'], 'only selected mailbox calendar published');
$grants = ['manage_options','promote_users'];
$t->check(request_result($toggle, ['enabled'=>'false'])->success, 'admin can unpublish');
$t->equals([], WP_Shim::$settings['calendar_embed_enabled_calendars'], 'calendar removed');
Azure_Calendar_GraphAPI::$error = 'unavailable';
$t->check(!request_result($preview)->success, 'Graph failure is not an empty preview');
$t->equals('Administrator access required.', request_result('ajax_save_role_caps')->data, 'custom non-administrator cannot edit WP permissions');
exit($t->finish() ? 1 : 0);
