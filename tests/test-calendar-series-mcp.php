<?php
/**
 * Calendar series MCP tools and the Event Manager role: per-calendar MCP
 * control, capability and role-grid checks, preview and exclusions,
 * confirm=true paths, several mapped calendars, and the shared Microsoft
 * sign-in behind every write.
 *
 * Run: php tests/test-calendar-series-mcp.php
 */

require_once __DIR__ . '/ai-connectors-shim.php';
require_once __DIR__ . '/calendar-series-fixture.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-ai-connectors-module.php';
Azure_AI_Connectors_Module::load();
require_once AZURE_PLUGIN_PATH . 'includes/class-calendar-series-admin.php';

// ─── Minimal WordPress roles registry ───────────────────────────────────
class Series_Test_Role {
    public $name;
    public $capabilities;
    public function __construct($name, array $caps) { $this->name = $name; $this->capabilities = $caps; }
    public function add_cap($cap) { $this->capabilities[$cap] = true; }
    public function remove_cap($cap) { unset($this->capabilities[$cap]); }
    public function has_cap($cap) { return !empty($this->capabilities[$cap]); }
}
$GLOBALS['sp_roles'] = array();
function get_role($slug) { return $GLOBALS['sp_roles'][$slug] ?? null; }
function add_role($slug, $name, array $caps) {
    if (isset($GLOBALS['sp_roles'][$slug])) { return null; }
    return $GLOBALS['sp_roles'][$slug] = new Series_Test_Role($name, $caps);
}
function remove_role($slug) { unset($GLOBALS['sp_roles'][$slug]); }
function wp_roles() {
    return new class {
        public $roles;
        public function __construct() { $this->roles = array_map(function ($r) { return array('name' => $r->name); }, $GLOBALS['sp_roles']); }
        public function get_names() { return array_map(function ($r) { return $r['name']; }, $this->roles); }
    };
}
function get_users($args = array()) {
    $out = array();
    foreach (AI_Test::$users as $u) {
        if (in_array($args['role'] ?? '', (array) $u->roles, true)) { $out[] = $u; }
    }
    return $out;
}
if (!function_exists('add_query_arg')) {
    function add_query_arg($args, $url = '') { return $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($args); }
}
$GLOBALS['sp_menus'] = array();
function add_menu_page($title, $menu, $cap, $slug, $cb = null, $icon = '', $pos = null) { $GLOBALS['sp_menus'][] = compact('slug', 'cap'); return $slug; }
if (!function_exists('wp_generate_password')) {
    function wp_generate_password($length = 12, $special = true, $extra = false) { return substr(str_repeat(bin2hex(random_bytes(32)), 2), 0, $length); }
}

/** Fresh site: users, three mapped calendars, shared sign-in connected as Jamie. */
function mcp_world() {
    AI_Test::reset();
    $w = series_world();
    WP_Shim::$timezone = 'America/Los_Angeles';
    WP_Shim::$settings = array('enable_ai_connectors' => true, 'enable_calendar' => true, 'enable_volunteer' => true,
        'client_id' => 'app-id', 'client_secret' => 'app-secret', 'tenant_id' => 'tenant-guid');
    $w['wpdb']->tables['wp_azure_calendar_mappings'][] = array('id' => 2, 'outlook_calendar_id' => 'CAL-ART', 'mailbox_email' => 'artcalendar@example.org', 'outlook_calendar_name' => 'Calendar', 'display_name' => 'Art Docent', 'category_name' => 'Art', 'mapping_mode' => 'single');
    $w['wpdb']->tables['wp_azure_calendar_mappings'][] = array('id' => 3, 'outlook_calendar_id' => 'CAL-MAIN', 'mailbox_email' => 'calendar@example.org', 'outlook_calendar_name' => 'Calendar', 'display_name' => 'School calendar', 'category_name' => 'General', 'mapping_mode' => 'single');
    $GLOBALS['sp_roles'] = array('administrator' => new Series_Test_Role('Administrator', AI_Test::roles()['administrator']));
    Azure_Calendar_Series_Roles::ensure();

    AI_Test::add_user(1, array('administrator'), 'admin');
    AI_Test::add_user(2, array('azuread'), 'entra');
    $em = AI_Test::add_user(7, array('pta_event_manager'), 'eventmgr');
    $em->allcaps = array('read' => true, Azure_Calendar_Series_Roles::CAP => true);
    AI_Test::add_user(8, array('subscriber'), 'parent');
    AI_Test::$users[1]->allcaps[Azure_Calendar_Series_Roles::CAP] = true;
    AI_Test::$filters['pta_ai_connectors_can_connect'] = array('Azure_Calendar_Series_Roles', 'filter_can_connect');

    // The one shared sign-in, connected by the administrator.
    AI_Test::login(1);
    $auth = new Azure_Calendar_Series_Auth();
    parse_str((string) parse_url($auth->begin_authorization(1), PHP_URL_QUERY), $q);
    WP_Shim::on_request('oauth2/v2.0/token', 200, array(
        'access_token' => 'SHARED-AT', 'refresh_token' => 'SHARED-RT', 'expires_in' => 3599,
        'scope' => 'Calendars.ReadWrite Calendars.ReadWrite.Shared openid profile offline_access',
        'id_token' => 'e30.' . rtrim(strtr(base64_encode(json_encode(array('preferred_username' => 'jamie@example.org'))), '+/', '-_'), '=') . '.',
    ));
    $auth->complete_authorization($q['state'], 'CODE', '', '', 1);

    Azure_AI_Connectors_Settings::reset_cache();
    return array_merge($w, inject_manager($w['exchange']));
}

/**
 * The tools build a manager per call in production; tests hand them one wired
 * to the fake mailbox, reading the token from the shared sign-in like
 * production does. A fresh one drops the Graph client's per-request token.
 */
function inject_manager(Fake_Exchange $exchange) {
    $graph = new Test_Series_Graph(new Azure_Calendar_Series_Auth(), $exchange);
    $manager = new Azure_Calendar_Series_Manager($graph, new Azure_Calendar_Sync_Engine(false), new Azure_Calendar_GraphAPI());
    $prop = new ReflectionProperty('Azure_AI_Connectors_Series_Tools', 'manager');
    if (PHP_VERSION_ID < 80100) { $prop->setAccessible(true); }
    $prop->setValue(null, $manager);
    return array('graph' => $graph, 'manager' => $manager);
}

function grant(array $grid) {
    Azure_AI_Connectors_Settings::save(array_merge(Azure_AI_Connectors_Settings::get(), array('role_access' => $grid)));
    Azure_AI_Connectors_Settings::reset_cache();
}

/** tools/call as $user. Returns [isError, structuredContent, text]. */
function cal($user, $name, array $args = array(), ?array $scopes = null) {
    AI_Test::login($user);
    $reply = Azure_AI_Connectors_MCP::handle_message(
        array('jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 1, 'params' => array('name' => $name, 'arguments' => $args)),
        array('user' => wp_get_current_user(), 'scopes' => $scopes ?? Azure_AI_Connectors_Policy::scopes())
    )['result'];
    return array($reply['isError'], json_decode(wp_json_encode($reply['structuredContent'] ?? array()), true), $reply['content'][0]['text'] ?? '');
}

function series_args(array $over = array()) {
    return array_merge(array(
        'mapping_id' => 1, 'title' => 'Morning drop-off helpers', 'pattern_type' => 'weekly', 'days_of_week' => array('monday'),
        'start_date' => '2027-01-04', 'end_date' => '2027-02-22', 'start_time' => '07:45', 'end_time' => '08:30', 'location' => 'Front entrance',
    ), $over);
}

$t = new TestRunner('Calendar series MCP and Event Manager');

// ─── Registration and the role grid ─────────────────────────────────────
$w = mcp_world();
$names = array_values(preg_grep('/^cal_/', array_keys(Azure_AI_Connectors_Registry::all())));
sort($names);
$t->equals(array('cal_create_series', 'cal_delete_series', 'cal_get_series', 'cal_list_calendars', 'cal_list_series', 'cal_preview_series', 'cal_update_series'), $names, 'seven calendar series tools are registered');
$delete = Azure_AI_Connectors_Registry::get('cal_delete_series');
$t->check($delete['kind'] === 'destructive' && in_array('confirm', $delete['input_schema']['required'], true), 'cal_delete_series is destructive and requires confirm');
$t->equals('read', Azure_AI_Connectors_Registry::get('cal_preview_series')['kind'], 'the preview is a read tool');
foreach (array('calendar_series', 'calendar_series_edit') as $group) {
    $t->check(isset(Azure_AI_Connectors_Access::grantable_groups()[$group]), "the role grid offers $group");
    $granted = false;
    foreach (Azure_AI_Connectors_Access::DEFAULTS as $groups) {
        $granted = $granted || in_array($group, $groups, true);
    }
    $t->check(!$granted, "$group is unticked for every role by default");
}
$t->check(isset(Azure_AI_Connectors_Access::grid_roles()['pta_event_manager']), 'the Event Manager role appears in the role grid');

// ─── Event Manager role ─────────────────────────────────────────────────
$t->check(get_role('pta_event_manager') && get_role('pta_event_manager')->has_cap('pta_manage_calendar_series'), 'the Event Manager role exists with pta_manage_calendar_series');
$t->check(get_role('administrator')->has_cap('pta_manage_calendar_series'), 'administrators get the capability');
get_role('pta_event_manager')->add_cap('edit_events_extra');
get_role('administrator')->remove_cap('pta_manage_calendar_series');
Azure_Calendar_Series_Roles::ensure();
$t->check(get_role('pta_event_manager')->has_cap('edit_events_extra'), 'running ensure() again leaves a customised role alone');
$t->check(!get_role('administrator')->has_cap('pta_manage_calendar_series'), 'and does not re-add a capability an admin removed');
get_role('administrator')->add_cap('pta_manage_calendar_series');

AI_Test::login(7);
$t->check(Azure_Calendar_Series_Roles::can_manage(), 'an Event Manager can manage series');
$t->check(!Azure_Calendar_Series_Roles::can_administer(), 'but cannot connect, disconnect or change MCP control');
$t->check(strpos(Azure_Calendar_Series_Admin::page_url(), 'page=azure-plugin-calendar-series') !== false, 'Event Managers are sent to their own Calendar Series screen');
$GLOBALS['sp_menus'] = array();
(new Azure_Calendar_Series_Admin())->register_event_manager_menu();
$t->equals(array(array('slug' => 'azure-plugin-calendar-series', 'cap' => 'pta_manage_calendar_series')), $GLOBALS['sp_menus'], 'and get a Calendar Series menu gated by the capability');
AI_Test::login(1);
$GLOBALS['sp_menus'] = array();
(new Azure_Calendar_Series_Admin())->register_event_manager_menu();
$t->equals(array(), $GLOBALS['sp_menus'], 'administrators use Calendar → Series instead');
$t->check(strpos(Azure_Calendar_Series_Admin::page_url(), 'tab=series') !== false, 'and are sent to the Calendar tab');
AI_Test::login(8);
$t->check(!Azure_Calendar_Series_Roles::can_manage(), 'subscribers cannot manage series');
$t->check(Azure_Calendar_Series_Roles::filter_can_connect(false, AI_Test::$users[7]), 'Event Managers may connect an AI assistant');
$t->check(!Azure_Calendar_Series_Roles::filter_can_connect(false, AI_Test::$users[8]), 'subscribers still may not');

// ─── Who gets the tools ─────────────────────────────────────────────────
list($err, , $text) = cal(7, 'cal_list_series');
$t->check($err && strpos($text, 'role is not allowed') !== false, 'an Event Manager gets nothing until an admin ticks the grid');
list($err) = cal(2, 'cal_list_series');
$t->check($err, 'Azure AD users get nothing by default either');
list($err) = cal(1, 'cal_list_series');
$t->check(!$err, 'administrators get the series tools');
grant(array('pta_event_manager' => array('calendar_series')));
list($err) = cal(7, 'cal_list_series');
$t->check(!$err, 'ticking calendar_series lets an Event Manager read');
list($err, , $text) = cal(7, 'cal_create_series', series_args());
$t->check($err && strpos($text, 'role is not allowed') !== false, 'but not create without calendar_series_edit');
grant(array('pta_event_manager' => array('calendar_series', 'calendar_series_edit'), 'subscriber' => array('calendar_series', 'calendar_series_edit')));
list($err, , $text) = cal(8, 'cal_list_series');
$t->check($err && strpos($text, 'does not have permission') !== false, 'a ticked role without the capability is still refused');

// ─── Per-calendar MCP control ───────────────────────────────────────────
$t->equals(false, Azure_Calendar_Mapping_Manager::mcp_allowed(1), 'MCP control is off by default');
list($err, $data, $text) = cal(7, 'cal_create_series', series_args());
$t->check($err && ($data['code'] ?? '') === 'mcp_control_off' && strpos($text, 'Allow MCP control') !== false, 'creating on a calendar with MCP control off is refused');
$t->equals(0, count($w['exchange']->calls), 'and nothing reaches Outlook');
$t->equals(array(), $w['wpdb']->tables['wp_azure_calendar_series'], 'and no series is stored');
list($err, $data) = cal(7, 'cal_preview_series', series_args());
$t->check(!$err && $data['calendar']['mcp_control'] === false && $data['count'] > 0, 'preview still works on that calendar and says MCP control is off');
list($err, $data) = cal(7, 'cal_list_calendars');
$t->equals(array(false, false, false), array_column($data['calendars'], 'mcp_control'), 'cal_list_calendars shows every mapped calendar with its switch');
$t->equals(array('watchdogscalendar@wilderptsa.net', 'artcalendar@example.org', 'calendar@example.org'), array_column($data['calendars'], 'mailbox'), 'all mapped mailboxes are listed, not just one');

Azure_Calendar_Mapping_Manager::set_mcp_allowed(1, true);
Azure_Calendar_Mapping_Manager::set_mcp_allowed(2, true);
Azure_Calendar_Mapping_Manager::set_mcp_allowed(3, true);
list($err, , $text) = cal(7, 'cal_list_calendars');
$t->check(!$err && strpos($text, 'SHARED-') === false, 'no tool output contains token material');

// ─── Preview and exclusions ─────────────────────────────────────────────
update_post_meta(5001, '_outlook_calendar_id', 'CAL-W');
update_post_meta(5001, '_EventStartDate', '2027-02-01 08:00:00');
update_post_meta(5001, '_EventEndDate', '2027-02-01 09:00:00');
$GLOBALS['sp_posts'][5001] = array('post_type' => 'pta_event', 'post_status' => 'publish', 'post_title' => 'Assembly', 'post_content' => '');
$before = count($w['exchange']->calls);
list($err, $data) = cal(7, 'cal_preview_series', series_args(array('excluded_dates' => array('2027-02-15'))));
$t->check(!$err && $data['written'] === false, 'the preview writes nothing');
$t->equals($before, count($w['exchange']->calls), 'and makes no Graph calls for a new series');
$t->equals(8, count($data['pattern_dates']), 'eight Mondays between Jan 4 and Feb 22');
$t->equals(array('2027-02-15'), $data['excluded_dates'], 'the exclusion is applied');
$t->equals(7, $data['count'], 'leaving seven dates');
$federal = array_values(array_filter($data['suggested_exclusions'], function ($s) { return $s['source'] === 'federal_holidays'; }));
$t->equals(array('2027-01-18'), array_column($federal, 'date'), 'Martin Luther King Jr. Day is suggested (Presidents\' Day is already excluded)');
$t->check(strpos($federal[0]['reason'], 'Martin Luther King') !== false && $federal[0]['source_label'] === 'US federal holiday', 'with its name and source label');
$t->equals(array('2027-02-01'), array_column($data['overlaps'], 'date'), 'an existing event at the same time on that calendar is reported');
$clash = array_values(array_filter($data['suggested_exclusions'], function ($s) { return $s['source'] === 'calendar'; }));
$t->check(count($clash) === 1 && $clash[0]['date'] === '2027-02-01' && strpos($clash[0]['source_label'], 'Calendar: ') === 0, 'and suggested as a skip date labelled with its calendar');
$t->equals(array('calendar', 'federal_holidays', 'district'), array_keys($data['exclusion_sources']), 'all three sources are reported by default');
$t->equals('not_configured', $data['exclusion_sources']['district']['status'], 'the district feed is not set up on this site');
list($err, $data) = cal(7, 'cal_preview_series', series_args(array('excluded_dates' => array('2027-02-15'), 'exclusion_sources' => array('federal_holidays'))));
$t->check(!$err && array_values(array_unique(array_column($data['suggested_exclusions'], 'source'))) === array('federal_holidays') && $data['exclusion_sources']['calendar']['status'] === 'skipped', 'exclusion_sources limits the preview to the chosen sources');
list($err, , $text) = cal(7, 'cal_preview_series', series_args(array('exclusion_sources' => array('astrology'))));
$t->check($err && strpos($text, 'exclusion_sources can contain') !== false, 'unknown sources are rejected');
$t->equals('Monday', $data['occurrences'][0]['weekday'], 'occurrences carry their weekday');
list($err, $data) = cal(7, 'cal_preview_series', series_args(array('excluded_dates' => array('2027-01-19'))));
$t->check(!$err && $data['valid'] === false && strpos($data['errors'], 'not in the series: 2027-01-19') !== false, 'an excluded date that is not a Monday is flagged, not written');

// ─── Create on several calendars, through the shared sign-in ────────────
list($err, $data, $text) = cal(7, 'cal_create_series', series_args(array('excluded_dates' => array('2027-01-18', '2027-02-15'))));
$t->check(!$err, 'an Event Manager creates a series on an MCP-enabled calendar', $err ? $text : '');
$wd = $data['series'];
$t->equals(6, count($wd['dates']), 'with the two exclusions');
$t->equals('Bearer SHARED-AT', end($w['graph']->headers)['Authorization'] ?? '', 'Graph calls use the shared sign-in, not the Event Manager\'s own');
$t->check(strpos($w['exchange']->calls[0]['url'], '/users/watchdogscalendar@wilderptsa.net/calendars/CAL-W/events') !== false, 'written to that calendar\'s mailbox');
$t->check(strpos($text, 'SHARED-') === false, 'the response holds no token');

list($err, $data) = cal(7, 'cal_create_series', series_args(array('mapping_id' => 2, 'title' => 'Art docent', 'days_of_week' => array('wednesday'))));
$t->check(!$err, 'a series on the art calendar');
$art = $data['series'];
list($err, $data) = cal(1, 'cal_create_series', series_args(array('mapping_id' => 3, 'title' => 'PTSA board', 'pattern_type' => 'relativeMonthly', 'week_index' => 'second', 'days_of_week' => array('tuesday'), 'start_date' => '2027-01-01', 'end_date' => '2027-06-30', 'start_time' => '18:30', 'end_time' => '20:00')));
$t->check(!$err, 'and a monthly one on the main school calendar');
$board = $data['series'];
$urls = array_column(array_filter($w['exchange']->calls, function ($c) { return $c['method'] === 'POST'; }), 'url');
$t->check(strpos($urls[1], '/users/artcalendar@example.org/calendars/CAL-ART/events') !== false && strpos($urls[2], '/users/calendar@example.org/calendars/CAL-MAIN/events') !== false, 'each series goes to its own mapped mailbox and calendar');
$t->equals(array('Art'), $GLOBALS['sp_terms'][Azure_Calendar_Series_Manager::post_ids_for_series(Azure_Calendar_Series_Manager::get($art['id']))[0]], 'art posts get the art calendar\'s category');
$t->equals('CAL-MAIN', get_post_meta(Azure_Calendar_Series_Manager::post_ids_for_series(Azure_Calendar_Series_Manager::get($board['id']))[0], '_outlook_calendar_id', true), 'board posts are on the main calendar');
list(, $data) = cal(7, 'cal_list_series', array('mapping_id' => 2));
$t->equals(array('Art docent'), array_column($data['series'], 'title'), 'cal_list_series filters by calendar');

// Switch off on one calendar: MCP edits there stop; the Series tab still works.
Azure_Calendar_Mapping_Manager::set_mcp_allowed(2, false);
list($err, $data) = cal(7, 'cal_update_series', array('id' => $art['id'], 'location' => 'Art room'));
$t->check($err && $data['code'] === 'mcp_control_off', 'with MCP control off, updates are refused');
list($err, $data) = cal(7, 'cal_delete_series', array('id' => $art['id'], 'confirm' => true));
$t->check($err && $data['code'] === 'mcp_control_off', 'and so are confirmed deletes');
list($err) = cal(7, 'cal_get_series', array('id' => $art['id']));
$t->check(!$err, 'reads still work');
AI_Test::login(7);
$ui = $w['manager']->update($art['id'], array_merge(Azure_Calendar_Series_Manager::as_input(Azure_Calendar_Series_Manager::get($art['id'])), array('location' => 'Art room')));
$t->check(is_array($ui), 'the Series tab is not affected by the switch');
$t->equals('Bearer SHARED-AT', end($w['graph']->headers)['Authorization'] ?? '', 'and also writes through the shared sign-in');

// ─── confirm=true paths ─────────────────────────────────────────────────
sp_add_volunteer_template('CAL-W', 'M1');
$jan25 = sp_post_on('2027-01-25');
sp_sign_up_on_event($jan25, 501);
$deletes = $w['exchange']->count_calls('DELETE');
list($err, $data, $text) = cal(7, 'cal_update_series', array('id' => $wd['id'], 'add_excluded_dates' => array('2027-01-25')));
$t->check($err && $data['code'] === 'confirm_required', 'excluding a date with a sign-up needs confirm=true');
$t->equals(array('2027-01-25'), $data['preview']['changes']['removed_dates'] ?? null, 'and the preview names the date');
$t->equals(1, $data['preview']['changes']['signups_on_removed'] ?? null, 'and counts the sign-up that would be lost');
$t->check(strpos($text, 'Preview:') !== false, 'the preview is also in the text for clients without structured content');
$t->check(strpos($text, 'parent') === false && strpos($text, '501') === false, 'without naming the volunteer');
$t->equals($deletes, $w['exchange']->count_calls('DELETE'), 'nothing is deleted while asking');
list($err, $data) = cal(7, 'cal_update_series', array('id' => $wd['id'], 'add_excluded_dates' => array('2027-01-25'), 'confirm' => true));
$t->check(!$err, 'with confirm=true the date is excluded');
$t->equals('trash', get_post_status($jan25), 'its event goes to the trash');
$t->check(in_array('2027-01-25', $data['series']['excluded_dates'], true), 'and the series lists it as excluded');

list($err, $data, $text) = cal(7, 'cal_delete_series', array('id' => $board['id']));
$t->check($err && $data['code'] === 'confirm_required', 'delete without confirm=true is refused');
$t->check(($data['preview']['website_events'] ?? 0) === 6 && isset($data['preview']['signups_lost']), 'and previews the six events and the sign-ups that would go');
$t->check(isset($w['exchange']->masters['M3']), 'the series is still in Outlook');
AI_Test::login(7);
$t->check(!current_user_can('manage_options') && current_user_can('pta_manage_calendar_series'), 'the caller is an Event Manager, not an administrator');
list($err, $data) = cal(7, 'cal_delete_series', array('id' => $board['id'], 'confirm' => true));
$t->check(!$err && $data['deleted'] === true, 'an Event Manager deletes a whole series with confirm=true');
$t->check(!isset($w['exchange']->masters['M3']), 'from Outlook too');

// ─── MCP control off = read-only (explicit) ─────────────────────────────
Azure_Calendar_Mapping_Manager::set_mcp_allowed(1, false);
foreach (array(
    array('cal_list_calendars', array()),
    array('cal_list_series', array('mapping_id' => 1)),
    array('cal_get_series', array('id' => $wd['id'])),
    array('cal_preview_series', array('id' => $wd['id'], 'location' => 'Gym')),
    array('cal_preview_series', series_args()),
) as list($tool, $args)) {
    list($err) = cal(7, $tool, $args);
    $t->check(!$err, "MCP control off: {$tool} still works (read-only)");
}
$writes_before = $w['exchange']->count_calls('POST') + $w['exchange']->count_calls('PATCH') + $w['exchange']->count_calls('DELETE');
foreach (array(
    array('cal_create_series', series_args(array('title' => 'Blocked'))),
    array('cal_update_series', array('id' => $wd['id'], 'location' => 'Gym')),
    array('cal_update_series', array('id' => $wd['id'], 'add_excluded_dates' => array('2027-02-08'), 'confirm' => true)),
    array('cal_delete_series', array('id' => $wd['id'], 'confirm' => true)),
) as list($tool, $args)) {
    list($err, $data) = cal(7, $tool, $args);
    $t->check($err && ($data['code'] ?? '') === 'mcp_control_off', "MCP control off: {$tool} is refused");
}
$t->equals($writes_before, $w['exchange']->count_calls('POST') + $w['exchange']->count_calls('PATCH') + $w['exchange']->count_calls('DELETE'), 'MCP control off: nothing is written to Outlook');
foreach (array('cal_list_calendars', 'cal_list_series', 'cal_get_series', 'cal_preview_series') as $tool) {
    $t->check(stripos(Azure_AI_Connectors_Registry::get($tool)['description'], 'MCP control off') !== false, "{$tool} says it works with MCP control off");
}
foreach (array('cal_create_series', 'cal_update_series', 'cal_delete_series') as $tool) {
    $t->check(strpos(Azure_AI_Connectors_Registry::get($tool)['description'], 'Refused unless the calendar has "Allow MCP control" on') !== false, "{$tool} says it is refused with MCP control off");
}
Azure_Calendar_Mapping_Manager::set_mcp_allowed(1, true);

// ─── Shared sign-in states ──────────────────────────────────────────────
(new Azure_Calendar_Series_Auth())->mark_needs_reconnect('invalid_grant AADSTS50173');
inject_manager($w['exchange']);
list($err, $data, $text) = cal(7, 'cal_create_series', series_args(array('title' => 'Another')));
$t->check($err && $data['code'] === 'delegated_reconnect' && strpos($text, 'Reconnect') !== false, 'with the shared sign-in revoked, writes ask for an administrator to reconnect');
$t->check(!Azure_Calendar_Series_Roles::can_administer(), 'which an Event Manager cannot do themselves');

// ─── Volunteer sheet with create ────────────────────────────────────────
list($err, $data, $text) = cal(7, 'cal_create_series', series_args(array('title' => 'With sheet', 'volunteer_sheet' => array('title' => 'Helpers'))));
$t->check($err && $data['code'] === 'volunteer_forbidden', 'volunteer_sheet is refused up front for an account without volunteer access');

$audit_rows = $w['wpdb']->tables['wp_azure_ai_audit'] ?? array();

// ─── Volunteer sheet created and linked through the vol_* tools ─────────
$v = mcp_world();
Azure_Calendar_Mapping_Manager::set_mcp_allowed(2, true);
list($err, $data, $text) = cal(1, 'cal_create_series', series_args(array('mapping_id' => 2, 'title' => 'Art docent', 'days_of_week' => array('wednesday'),
    'volunteer_sheet' => array('title' => 'Art docent helpers', 'slots' => array(array('name' => 'Docent', 'spots_needed' => 2))))));
$t->check(!$err && !empty($data['volunteer_sheet']['linked']) && $data['volunteer_sheet']['created'] === true, 'create can add a new volunteer sheet and link it to every date', $err ? $text : json_encode($data['volunteer_sheet'] ?? null));
$template = Azure_Volunteer_Signup::get_sheet((int) ($data['volunteer_sheet']['sheet_id'] ?? 0));
$t->check($template && (int) $template->is_template === 1 && $template->series_key === Azure_Volunteer_Signup::build_series_key('CAL-ART', $data['series'] ? Azure_Calendar_Series_Manager::get($data['series']['id'])['series_master_id'] : '', ''), 'the sheet becomes the template for the new Outlook series');
$t->equals(count($data['series']['dates']), count(sp_sheets_by_event()), 'every date gets its own sheet');
$t->equals(array(array('sheet_id' => (int) $template->id, 'title' => 'Art docent helpers')), cal(1, 'cal_get_series', array('id' => $data['series']['id']))[1]['volunteer_templates'], 'cal_get_series shows the linked template');

// ─── The Series tab as an Event Manager and as an administrator ─────────
foreach (array('esc_html_e' => 'echo esc_html($t);', 'esc_attr_e' => 'echo esc_attr($t);', '_e' => 'echo $t;', 'esc_html__' => 'return esc_html($t);', 'esc_attr__' => 'return esc_attr($t);') as $fn => $body) {
    if (!function_exists($fn)) { eval("function {$fn}(\$t, \$d = null) { {$body} }"); }
}
if (!function_exists('_n')) { function _n($s, $p, $n, $d = null) { return $n == 1 ? $s : $p; } }
if (!function_exists('selected')) { function selected($a, $b = true) { echo (string) $a === (string) $b ? ' selected' : ''; } }
if (!function_exists('checked')) { function checked($a, $b = true) { echo (string) $a === (string) $b ? ' checked' : ''; } }
if (!function_exists('disabled')) { function disabled($a, $b = true) { echo $a ? ' disabled' : ''; } }
if (!function_exists('wp_nonce_field')) { function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" data-action="' . esc_attr($action) . '">'; } }
if (!function_exists('esc_url')) { function esc_url($u) { return htmlspecialchars((string) $u, ENT_QUOTES); } }
if (!function_exists('esc_js')) { function esc_js($s) { return addslashes((string) $s); } }
if (!function_exists('esc_textarea')) { function esc_textarea($s) { return htmlspecialchars((string) $s, ENT_QUOTES); } }
if (!function_exists('get_terms')) { function get_terms($args) { return array(); } }
function wp_die($message, $code) { throw new RuntimeException($message, $code); }
function render_series_tab($user, $page = 'calendar-series-page.php') {
    AI_Test::login($user);
    $_GET = array();
    ob_start();
    try {
        include AZURE_PLUGIN_PATH . 'admin/' . $page;
        return ob_get_clean();
    } catch (RuntimeException $e) {
        ob_end_clean();
        return $e->getCode();
    }
}
$em_view = render_series_tab(7);
$t->check(strpos($em_view, 'jamie@example.org') === false && strpos($em_view, 'MCP control') === false && strpos($em_view, 'azure_calendar_series_check') === false, 'an Event Manager sees no connection, MCP or access check configuration');
$t->check(strpos($em_view, 'azure_calendar_series_connect') === false && strpos($em_view, 'azure_calendar_series_disconnect') === false && strpos($em_view, 'azure_calendar_series_mode') === false, 'but no Connect, Disconnect or sign-in mode controls');
$t->check(strpos($em_view, 'Add series') !== false && strpos($em_view, 'Art docent') !== false, 'and can add and see series');
$t->check(strpos($em_view, 'SHARED-') === false, 'and never a token');
$admin_view = render_series_tab(1);
$t->check(strpos($admin_view, 'azure_calendar_series_connect') === false, 'the operations page has no admin setup controls');
$settings_view = render_series_tab(1, 'calendar-connection-page.php');
foreach (array('connect', 'disconnect', 'mode', 'check') as $action) {
    $t->check(strpos($settings_view, 'azure_calendar_series_' . $action) !== false, "Calendar settings include $action for administrators");
}
$t->equals(403, render_series_tab(7, 'calendar-connection-page.php'), 'the specialist cannot open the connection page directly');
$t->equals(403, render_series_tab(8), 'other accounts are turned away');
AI_Test::$users[8]->allcaps['pta_create_calendar_series'] = true;
$t->check(!Azure_Calendar_Series_Roles::filter_can_connect(false, AI_Test::$users[8]), 'create-only access does not enable MCP connections');
$t->check(!Azure_Calendar_Series_Roles::can_manage(AI_Test::$users[8]), 'create-only access does not grant the MCP management capability');

// ─── Audit log keeps identifiers only ───────────────────────────────────
$rows = array_values(array_filter($audit_rows, function ($r) { return strpos($r['tool'], 'cal_') === 0; }));
$t->check(count($rows) > 5, 'series tool calls are audited');
$joined = json_encode($rows);
$t->check(strpos($joined, 'Morning drop-off') === false && strpos($joined, 'Front entrance') === false && strpos($joined, 'SHARED-') === false, 'without titles, locations or tokens');
$t->check(strpos($joined, '\\"fields\\"') !== false || strpos($joined, '"fields"') !== false, 'but with the names of the fields sent');

// ─── Uninstall ──────────────────────────────────────────────────────────
AI_Test::$users[7]->roles = array('pta_event_manager');
$GLOBALS['sp_role_changes'] = array();
AI_Test::$users[7] = new class(7) extends WP_User {
    public function __construct($id) { parent::__construct($id, array('pta_event_manager'), 'eventmgr'); }
    public function remove_role($r) { $this->roles = array_values(array_diff($this->roles, array($r))); }
    public function add_role($r) { $this->roles[] = $r; }
};
Azure_Calendar_Series_Roles::uninstall();
$t->equals(null, get_role('pta_event_manager'), 'uninstall removes the Event Manager role');
$t->check(!get_role('administrator')->has_cap('pta_manage_calendar_series'), 'and the capability');
$t->equals(array('subscriber'), AI_Test::$users[7]->roles, 'former Event Managers become subscribers, never role-less');

exit($t->finish() === 0 ? 0 : 1);
