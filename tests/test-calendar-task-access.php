<?php
/** Exercise the actual Calendar templates and admin handlers without WordPress or Graph. */
require_once __DIR__ . '/calendar-series-fixture.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-calendar-series-roles.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-calendar-series-admin.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-calendar-sync-ajax.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-printed-calendar.php';

class Calendar_Response extends RuntimeException {}
function current_user_can($cap) { return in_array($cap, $GLOBALS['calendar_caps'], true); }
function wp_die($message, $code) { throw new Calendar_Response($message, $code); }
function wp_send_json_error($data, $code = 403) { throw new Calendar_Response('Denied', $code); }
function check_admin_referer($action) { throw new Calendar_Response($action); }
function check_ajax_referer($action, $field, $die = true) {
    if (!$die) { return true; }
    throw new Calendar_Response($action);
}
function wp_safe_redirect($url) { throw new Calendar_Response($url, 302); }
function absint($value) { return abs((int) $value); }
function wp_unslash($value) { return $value; }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_-]/', '', strtolower($key)); }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
function get_terms($args) { return array(); }
function shortcode_exists($tag) { return $tag === 'up-next'; }
function do_shortcode($text) { return 'Live events'; }
function esc_html__($str) { return esc_html($str); }
function esc_html_e($str) { echo esc_html($str); }
function _e($str) { echo $str; }
function esc_attr_e($str) { echo esc_attr($str); }
function esc_textarea($str) { return esc_html($str); }
function esc_url($str) { return esc_attr($str); }
function selected($a, $b = true) { if ($a == $b) { echo ' selected'; } }
function checked($a, $b = true) { if ($a == $b) { echo ' checked'; } }
function disabled($a, $b = true) { if ($a == $b) { echo ' disabled'; } }
function wp_nonce_field($action) { echo '<input data-nonce="' . esc_attr($action) . '">'; }

function calendar_page($query = array(), $file = 'calendar-combined-page.php') {
    $_GET = $query;
    ob_start();
    try {
        include AZURE_PLUGIN_PATH . 'admin/' . $file;
        return ob_get_contents();
    } catch (Calendar_Response $e) {
        return $e->getCode();
    } finally {
        ob_end_clean();
        unset($GLOBALS['azure_tab_mode']);
    }
}

// Stop at the nonce check so an allowed request cannot reach the live implementation.
function calendar_action($object, $method, $post = array()) {
    $_POST = $post;
    try {
        $object->$method();
        return 'no guard';
    } catch (Calendar_Response $e) {
        return $e->getCode() === 403 ? 403 : $e->getMessage();
    }
}

$t = new TestRunner('Calendar task boundaries');
series_world();
WP_Shim::$settings = array('enable_calendar' => true, 'use_common_credentials' => false, 'calendar_client_secret' => 'private-test-value');
$series = new Azure_Calendar_Series_Admin();
$print = new Azure_Printed_Calendar();
$calendar_caps = array('access_pta_tools');
$t->equals(403, calendar_page(), 'workspace access alone does not grant a Calendar task');
$t->equals(403, calendar_action($print, 'serve'), 'workspace access alone cannot print');
$t->equals(403, calendar_action($series, 'handle_save'), 'workspace access alone cannot create');

$calendar_caps = array('pta_calendar_view');
$events = calendar_page();
$t->check(strpos($events, 'Live events') !== false && strpos($events, 'tab=settings') === false && strpos($events, 'tab=embed') === false, 'viewer lands on live events without settings or publishing');
$poster = calendar_page(array('tab' => 'printed', 'section' => 'printed'));
$t->check(strpos($poster, 'pta-print-print') !== false && strpos($poster, 'id="pta-print-save"') === false && strpos($poster, 'pta-print-choose') === false, 'viewer can print but cannot edit shared poster defaults');
$t->equals(Azure_Printed_Calendar::ACTION, calendar_action($print, 'serve'), 'viewer reaches the poster nonce');
$t->equals(403, calendar_action($print, 'ajax_save'), 'viewer cannot save poster settings');
foreach (array('sync', 'config', 'settings', 'series', 'new-series', 'embed') as $tab) {
    $t->equals(403, calendar_page(array('tab' => $tab)), "viewer cannot open $tab directly");
}
foreach (array('calendar-sync-page.php', 'calendar-config-page.php', 'calendar-display-page.php', 'calendar-settings-page.php', 'calendar-page.php') as $file) {
    $t->equals(403, calendar_page(array(), $file), "independent guard: $file");
}
$t->equals(403, calendar_action(new Azure_Calendar_Sync_Ajax(), 'ajax_manual_sync'), 'viewer cannot trigger sync');

$calendar_caps = array('pta_calendar_embed');
$publish = calendar_page();
$t->check(strpos($publish, 'azure_toggle_calendar_embed') !== false && strpos($publish, 'azure_calendar_embed_preview') !== false, 'publisher lands on embedding and preview');
$t->check(strpos($publish, 'azure_calendar_get_events') === false, 'preview does not call the admin-only Graph action');
foreach (array('private-test-value', 'calendar_client_secret', 'azure_plugin_settings', 'azure_save_calendar_timezone', 'azure_toggle_module', 'tab=settings') as $marker) {
    $t->check(strpos($publish, $marker) === false, "publishing omits $marker");
}
$t->equals(403, calendar_page(array('tab' => 'printed')), 'publishing alone cannot print');

$calendar_caps = array('pta_page_calendar', 'pta_create_calendar_series');
$new = calendar_page();
$t->check(strpos($new, 'azure_calendar_series_save_0') !== false && strpos($new, 'tab=series') === false, 'creator lands on the new form without the management tab');
$t->check(strpos(Azure_Calendar_Series_Admin::page_url(), 'tab=new-series') !== false, 'post-save destination remains accessible to creators');
$t->equals('azure_calendar_series_save_0', calendar_action($series, 'handle_save'), 'new saves reach the create nonce');
$t->equals(403, calendar_page(array('tab' => 'series')), 'creator cannot list series');
foreach (array('edit', 'delete') as $key) {
    $t->equals(403, calendar_page(array('tab' => 'new-series', $key => 1)), "new form does not accept $key");
}
foreach (array('handle_delete', 'handle_resolve', 'handle_save') as $method) {
    $t->equals(403, calendar_action($series, $method, array('series_id' => 1)), "creator cannot call $method for an existing series");
}
$t->equals(403, calendar_action($series, 'handle_save', array('series_id' => 1, 'preview' => 1)), 'creator cannot preview changes to an existing series');

$calendar_caps = array('pta_manage_calendar_series');
$t->equals('azure_calendar_series_save_0', calendar_action($series, 'handle_save'), 'specialist may still create');
$t->equals('azure_calendar_series_save_9', calendar_action($series, 'handle_save', array('series_id' => 9)), 'specialist may still edit');
foreach (array('check', 'connect', 'disconnect', 'mode', 'oauth', 'mapping_mcp', 'district_url') as $action) {
    $t->equals(403, calendar_action($series, 'handle_' . $action), "specialist cannot call $action");
}
$calendar_caps[] = 'pta_page_calendar';
$_GET = array('page' => Azure_Calendar_Series_Admin::STANDALONE_SLUG, 'edit' => 9);
$t->check(strpos(calendar_action($series, 'redirect_standalone'), 'tab=series&edit=9') !== false, 'old specialist bookmarks preserve the requested series');
$t->check(strpos(calendar_page(array('tab' => 'series', 'new' => 1)), 'azure_calendar_series_save_0') !== false, 'legacy create links open the new series task');

$calendar_caps = array('manage_options');
Azure_Calendar_Series_Admin::set_notice('success', 'Private check results', array(), true);
$t->check(strpos(calendar_page(array('tab' => 'series')), 'Private check results') === false, 'settings notices are not consumed by the series task');
$setup = calendar_page(array('tab' => 'settings'));
$t->check(strpos($setup, 'Private check results') !== false, 'access check result appears in settings');
$t->check(strpos($setup, 'azure_calendar_series_check') !== false && strpos($setup, 'calendar_client_secret') !== false && strpos($setup, 'calendar_sync_default_frequency') !== false, 'administrator has connection, check access, credentials and sync defaults together');
$display = calendar_page(array('tab' => 'settings', 'section' => 'display'));
$t->check(strpos($display, 'calendar_cache_duration') !== false && strpos($display, 'azure_save_calendar_timezone') !== false, 'display and caching controls moved to admin settings');
$t->check(strpos(calendar_page(array('tab' => 'settings', 'section' => 'printed')), 'id="pta-print-save"') !== false, 'administrator can edit print defaults in settings');
$t->equals('azure_calendar_series_check', calendar_action($series, 'handle_check'), 'administrator reaches the access check nonce');
$t->equals(Azure_Printed_Calendar::SAVE_ACTION, calendar_action($print, 'ajax_save'), 'administrator reaches the poster save nonce');
$t->equals(array(), WP_Shim::$http_calls, 'tests made no HTTP requests');
exit($t->finish() === 0 ? 0 : 1);
