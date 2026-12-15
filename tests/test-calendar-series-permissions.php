<?php
/**
 * Calendar series without the Graph permission it needs: clear admin
 * errors, nothing half-written.
 *
 * Run: php tests/test-calendar-series-permissions.php
 */

require_once __DIR__ . '/calendar-series-fixture.php';

$t = new TestRunner('Calendar series permissions');

// App-only mode (the alternate mode): Graph refuses the write (no
// Calendars.ReadWrite application permission, or mailbox outside the RBAC scope).
$w = series_world(array());
$w['exchange']->forbid = true;
$result = $w['manager']->create(watchdogs_input());
$t->check(is_wp_error($result), 'create fails when Graph returns 403');
$t->equals('graph_permission', is_wp_error($result) ? $result->get_error_code() : '', 'as a permission error');
$message = is_wp_error($result) ? $result->get_error_message() : '';
$t->check(strpos($message, 'Calendars.ReadWrite application permission') !== false, 'the message names the permission');
$t->check(strpos($message, 'watchdogscalendar@wilderptsa.net') !== false, 'the message names the mailbox');
$t->check(strpos($message, 'Application Calendars.ReadWrite') !== false, 'the message mentions the Exchange RBAC role');
$t->check(strpos($message, 'ErrorAccessDenied') !== false, 'the message keeps the Graph error code');
$t->equals(array(), $w['wpdb']->tables['wp_azure_calendar_series'], 'no series record is left behind');
$t->equals(0, count(sp_live_events()), 'no posts are written');
$t->check(WP_Shim::logged('HTTP 403'), 'the failure is logged');

// The app cannot get a token at all (bad secret, missing tenant).
$w = series_world();
$w['auth']->error = 'Microsoft refused the app token (invalid_client). AADSTS7000215: Invalid client secret provided.';
$result = $w['manager']->create(watchdogs_input());
$t->equals('graph_no_app_token', is_wp_error($result) ? $result->get_error_code() : '', 'a token failure is its own error');
$t->check(is_wp_error($result) && strpos($result->get_error_message(), 'AADSTS7000215') !== false, 'and passes on why Microsoft refused');
$t->equals(0, count($w['exchange']->calls), 'no Graph call is attempted without a token');

// Permission check button: read-only, reports the token's roles.
$w = series_world(array());
$w['exchange']->forbid = true;
$check = $w['manager']->check_access(1);
$t->check(!$check['ok'], 'the check fails when the calendar cannot be read');
$t->check(!$check['has_role'], 'and reports the token has no Calendars.ReadWrite role');
$t->equals(0, $w['exchange']->count_calls('POST') + $w['exchange']->count_calls('PATCH') + $w['exchange']->count_calls('DELETE'), 'the check never writes');

$w = series_world(array('Calendars.ReadWrite', 'Mail.Send'));
$t->equals(array('Calendars.ReadWrite', 'Mail.Send'), Azure_Calendar_Auth::token_roles($w['auth']->token), 'roles are read from the token');
$t->equals(array(), Azure_Calendar_Auth::token_roles('not-a-jwt'), 'a malformed token has no roles');

// The real app-token request: client credentials against the tenant, cached.
WP_Shim::$http_responses = array();
WP_Shim::$http_calls = array();
WP_Shim::$transients = array();
WP_Shim::$settings = array('client_id' => 'app-id', 'client_secret' => 's3cret', 'tenant_id' => 'tenant-guid');
WP_Shim::on_request('login.microsoftonline.com/tenant-guid/oauth2/v2.0/token', 200, array('access_token' => 'APP-TOKEN', 'expires_in' => 3599));
$auth = new Azure_Calendar_Auth();
$t->equals('APP-TOKEN', $auth->get_app_access_token(), 'gets an app-only token');
$body = WP_Shim::$http_calls[0]['args']['body'] ?? array();
$t->equals('client_credentials', $body['grant_type'] ?? '', 'with the client credentials grant');
$t->equals('https://graph.microsoft.com/.default', $body['scope'] ?? '', 'for the .default Graph scope');
$auth->get_app_access_token();
$t->equals(1, count(WP_Shim::$http_calls), 'the token is cached');

WP_Shim::$settings = array('client_id' => 'app-id', 'client_secret' => 's3cret', 'tenant_id' => 'common');
$auth = new Azure_Calendar_Auth();
$t->equals(false, $auth->get_app_access_token(true), 'the "common" tenant cannot issue app-only tokens');
$t->check(strpos((string) $auth->get_last_app_token_error(), 'tenant ID') !== false, 'and says the tenant ID is needed');

WP_Shim::$http_calls = array();
WP_Shim::$http_responses = array();
WP_Shim::$settings = array('client_id' => 'app-id', 'client_secret' => 'bad', 'tenant_id' => 'tenant-guid');
WP_Shim::on_request('oauth2/v2.0/token', 401, array('error' => 'invalid_client', 'error_description' => "AADSTS7000215: Invalid client secret provided.\r\nTrace ID: x"));
$auth = new Azure_Calendar_Auth();
$t->equals(false, $auth->get_app_access_token(true), 'a refused token request returns false');
$t->check(strpos((string) $auth->get_last_app_token_error(), 'invalid_client') !== false, 'with the Entra error code');

$err = Azure_Calendar_Series_Graph::error_for_status(429, 'TooManyRequests', 'slow down');
$t->equals('graph_unavailable', $err->get_error_code(), 'throttling is reported as temporary');

// Only administrators reach the series screens and handlers.
$admin = file_get_contents(AZURE_PLUGIN_PATH . 'includes/class-calendar-series-admin.php');
$t->check(strpos($admin, 'if (!Azure_Calendar_Series_Roles::can_administer())') !== false, 'the admin guard requires an administrator');
$t->check(strpos($admin, 'if (!Azure_Calendar_Series_Roles::can_manage())') !== false, 'the series guard requires the Event Manager capability or an administrator');
$t->equals(substr_count($admin, 'public function handle_') - 1, substr_count($admin, '$this->require_admin();') + substr_count($admin, '$this->require_manager();'), 'every handler except the signed-out OAuth landing calls a guard');
$t->check(substr_count($admin, 'check_admin_referer(') >= 4, 'every form handler checks its nonce');
$page = file_get_contents(AZURE_PLUGIN_PATH . 'admin/calendar-series-page.php');
$t->check(strpos($page, "!Azure_Calendar_Series_Roles::can_manage()") !== false, 'the Series tab requires the Event Manager capability or an administrator');
$t->check(substr_count($page, 'wp_nonce_field(') >= 4, 'every form on the page carries a nonce');

exit($t->finish() === 0 ? 0 : 1);
