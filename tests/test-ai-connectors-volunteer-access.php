<?php
/** Volunteer MCP tools: who gets which tool, who sees volunteer PII, and what reaches logs. */
require_once __DIR__ . '/volunteer-mcp-fixture.php';

class WP_REST_Request {
    private $token;
    private $payload;
    public function __construct($token, $payload) {
        $this->token = $token;
        $this->payload = $payload;
    }
    public function get_header($key) { return $key === 'authorization' ? 'Bearer ' . $this->token : ''; }
    public function get_method() { return 'POST'; }
    public function get_body() { return wp_json_encode($this->payload); }
}
class WP_REST_Response {
    public $data;
    public $status;
    public function __construct($data, $status) {
        $this->data = $data;
        $this->status = $status;
    }
    public function header($name, $value) {}
}
function is_admin() { return false; }

function vol_http($token, $message) {
    return Azure_AI_Connectors_Module::get_instance()->rest_mcp(new WP_REST_Request($token, $message));
}
function vol_call($name, array $args = array(), $id = 1) {
    return array('jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => array('name' => $name, 'arguments' => $args));
}
function vol_listed($token) {
    $names = array_column(vol_http($token, array('jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'))->data['result']['tools'], 'name');
    $names = array_values(preg_grep('/^vol_/', $names));
    sort($names);
    return $names;
}
function vol_token($user_id, ?array $scopes = null) {
    return Azure_AI_Connectors_Tokens::create_pat($user_id, 'Test', 1, $scopes ?? Azure_AI_Connectors_Policy::scopes())['token'];
}

$t = new TestRunner('AI Connectors volunteer access');
$db = volunteer_fixture();
$scopes = Azure_AI_Connectors_Policy::scopes();

$all = array('vol_create_sheet', 'vol_export_signups', 'vol_get_sheet', 'vol_link_sheet', 'vol_list_sheets', 'vol_remove_slot', 'vol_unlink_sheet', 'vol_update_sheet');
$t->equals($all, volunteer_tool_names(Azure_AI_Connectors_Registry::all()), 'eight volunteer tools are registered');
foreach (array('vol_unlink_sheet', 'vol_remove_slot') as $name) {
    $tool = Azure_AI_Connectors_Registry::get($name);
    $t->check($tool['access'] === 'admin' && in_array('confirm', $tool['input_schema']['required'], true) && $tool['kind'] === 'destructive',
        "$name is destructive, administrator-only and requires confirm");
}
foreach (array('volunteer', 'volunteer_people', 'volunteer_edit', 'volunteer_create') as $group) {
    $t->check(isset(Azure_AI_Connectors_Access::grantable_groups()[$group]), "role grid offers $group");
}

// ─── Tool lists per role ────────────────────────────────────────────
$admin = vol_token(1);
$entra = vol_token(2);
$editor = vol_token(3);
$shop = vol_token(4);
$t->equals($all, vol_listed($admin), 'administrators get every volunteer tool');
$t->equals(array('vol_get_sheet', 'vol_list_sheets'), vol_listed($entra), 'Azure AD users get sheet info only by default');
$t->equals(array('vol_get_sheet', 'vol_list_sheets'), vol_listed($editor), 'editors get sheet info only');
$t->equals(array(), vol_listed($shop), 'roles without a volunteer grant get no volunteer tools');

// ─── Personal details ───────────────────────────────────────────────
$detail = function ($token, $id = 10) {
    return vol_http($token, vol_call('vol_get_sheet', array('id' => $id)))->data['result'];
};
$hidden = $detail($editor);
$text = wp_json_encode($hidden);
$t->check(!$hidden['isError'] && $hidden['structuredContent']['personal_details'] === 'hidden', 'editor reads the sheet with personal details hidden');
$t->check(strpos($text, 'Lovelace') === false && strpos($text, '@example.test') === false && strpos($text, 'user_id') === false, 'no names, emails or user ids for editors');
$t->equals(array(2, 1), array_column($hidden['structuredContent']['slots'], 'signups_count'), 'editors still get signup counts per slot');
$t->equals(4, $hidden['structuredContent']['spots_filled'], 'and fill totals');
$t->check(!isset($hidden['structuredContent']['slots'][0]['signups']), 'no signups array at all when hidden');
$hidden = $detail($entra)['structuredContent'];
$t->check($hidden['personal_details'] === 'hidden' && !isset($hidden['slots'][0]['signups']) && $hidden['spots_filled'] === 4,
    'even with access_pta_tools Azure AD users get counts without personal data by default');
foreach (array('vol_export_signups' => array(), 'vol_update_sheet' => array('title' => 'Changed'), 'vol_link_sheet' => array('event_id' => 302)) as $tool => $args) {
    $denied = vol_http($entra, vol_call($tool, array('id' => 11) + $args))->data['result'];
    $t->check($denied['isError'] && strpos($denied['content'][0]['text'], 'Your role is not allowed') !== false, "$tool requires an explicit Azure AD grant");
}
Azure_AI_Connectors_Settings::save(array('role_access' => array('azuread' => array('volunteer', 'volunteer_people', 'volunteer_edit'))));
$t->equals(array('vol_export_signups', 'vol_get_sheet', 'vol_list_sheets'), vol_listed(vol_token(2, array('pta:read'))), 'read-only connections never list granted writes');
$shown = $detail($entra);
$t->equals('ada.lovelace@example.test', $shown['structuredContent']['slots'][0]['signups'][0]['email'], 'explicit names and emails grant enables personal details for Azure AD users');
$t->equals(3, vol_http($entra, vol_call('vol_export_signups', array('id' => 10)))->data['result']['structuredContent']['count'], 'explicit grant enables export');

Azure_AI_Connectors_Settings::save(array('role_access' => array('editor' => array('volunteer', 'volunteer_people'), 'azuread' => array('volunteer', 'volunteer_edit'))));
$t->equals('hidden', $detail($editor)['structuredContent']['personal_details'], 'a grid grant cannot give PII to a role without access_pta_tools');
$t->equals(array('vol_get_sheet', 'vol_list_sheets'), vol_listed($editor), 'nor the export tool');
$t->equals('hidden', $detail($entra)['structuredContent']['personal_details'], 'unticking names and emails hides them from Azure AD users');
$t->equals(array('vol_get_sheet', 'vol_link_sheet', 'vol_list_sheets', 'vol_update_sheet'), vol_listed($entra), 'and removes their export tool immediately');
$export = vol_http($entra, vol_call('vol_export_signups', array('id' => 10)));
$t->check($export->data['result']['isError'] && strpos(wp_json_encode($export->data), 'Lovelace') === false, 'calling export anyway is refused without data');

// Custom roles follow their capabilities.
$coordinator = AI_Test::add_user(6, array('volunteer_coordinator'), 'coord');
$coordinator->allcaps = array('read' => true, 'edit_posts' => true, 'access_pta_tools' => true);
Azure_AI_Connectors_Settings::save(array('role_access' => array('volunteer_coordinator' => array('volunteer', 'volunteer_people', 'volunteer_create'))));
$coord = vol_token(6);
$t->equals(array('vol_create_sheet', 'vol_export_signups', 'vol_get_sheet', 'vol_list_sheets'), vol_listed($coord), 'a custom role gets exactly its granted groups');
$coordinator->allcaps['access_pta_tools'] = false;
$t->equals(array('vol_get_sheet', 'vol_list_sheets'), vol_listed($coord), 'without access_pta_tools the same grant gives sheet info only');
$t->equals('hidden', $detail($coord)['structuredContent']['personal_details'], 'and no personal details');
$coordinator->allcaps['access_pta_tools'] = true;
Azure_AI_Connectors_Settings::save(Azure_AI_Connectors_Settings::defaults());

// ─── Destructive calls ──────────────────────────────────────────────
$denied = vol_http($entra, vol_call('vol_unlink_sheet', array('id' => 10, 'confirm' => true)))->data['result'];
$t->check($denied['isError'] && strpos($denied['content'][0]['text'], 'Your role is not allowed') !== false, 'Azure AD users cannot unlink even with confirm=true');
$t->equals(301, (int) $db->get_var('SELECT pta_event_id FROM wp_azure_volunteer_sheets WHERE id = 10'), 'the sheet stays linked');
$unconfirmed = vol_http($admin, vol_call('vol_remove_slot', array('id' => 10, 'slot_id' => 100)))->data['result'];
$t->check($unconfirmed['isError'] && strpos($unconfirmed['content'][0]['text'], 'needs confirm=true') !== false, 'administrators must confirm removals');
$t->equals(2, (int) $db->get_var('SELECT COUNT(*) FROM wp_azure_volunteer_signups WHERE activity_id = 100'), 'nothing removed without confirm');
$notrue = vol_http($admin, vol_call('vol_remove_slot', array('id' => 10, 'slot_id' => 100, 'confirm' => 'true')))->data['result'];
$t->check($notrue['isError'], 'confirm must be the boolean true');
$created = vol_http($entra, vol_call('vol_create_sheet', array('title' => 'X')))->data['result'];
$t->check($created['isError'], 'Azure AD users cannot create sheets until the grid allows it');
$edit_grant = array('role_access' => array('azuread' => array('volunteer', 'volunteer_edit')));
Azure_AI_Connectors_Settings::save($edit_grant);
$read_only = vol_http(vol_token(2, array('pta:read')), vol_call('vol_update_sheet', array('id' => 11, 'title' => 'Y')))->data['result'];
$t->check($read_only['isError'] && strpos($read_only['content'][0]['text'], 'read-only') !== false, 'read-only tokens cannot update');
$ok = vol_http($entra, vol_call('vol_update_sheet', array('id' => 11, 'status' => 'open')))->data['result'];
$t->check(!$ok['isError'] && $ok['structuredContent']['status'] === 'open' && $ok['structuredContent']['personal_details'] === 'hidden',
    'explicit edit grant enables updates without personal details');

// ─── Logs and audit ─────────────────────────────────────────────────
Azure_AI_Connectors_Settings::save($edit_grant + array('rate_limit_per_minute' => 1));
WP_Shim::$transients = array();
$batch = vol_http(vol_token(2), array(
    vol_call('vol_update_sheet', array('id' => 11, 'description' => 'Ask Ada Lovelace (ada.lovelace@example.test)')),
    vol_call('vol_update_sheet', array('id' => 11, 'title' => 'Grace Hopper crew'), 2),
));
$t->check(!$batch->data[0]['result']['isError'] && $batch->data[1]['result']['structuredContent']['status'] === 429, 'per-user volunteer write limit applies inside a batch');
Azure_AI_Connectors_Settings::save(Azure_AI_Connectors_Settings::defaults());
vol_http($admin, vol_call('vol_list_sheets', array('search' => 'Lovelace', 'when' => 'all', 'from' => vol_day(-30))));
vol_http($admin, vol_call('vol_export_signups', array('id' => 10, 'format' => 'csv')));
vol_http($admin, vol_call('vol_create_sheet', array('title' => 'Hopper helpers', 'slots' => array(array('name' => 'ada.lovelace@example.test', 'user_id' => 20))))); // invalid
$row = $db->get_row("SELECT * FROM wp_azure_ai_audit WHERE tool = 'vol_update_sheet' AND status = 'ok' ORDER BY id DESC");
$t->equals(array('id' => 11, 'fields' => array('description')), json_decode($row->args_summary, true), 'audit keeps the sheet id and which fields changed, not their values');
$list_row = $db->get_row("SELECT * FROM wp_azure_ai_audit WHERE tool = 'vol_list_sheets' ORDER BY id DESC");
$t->equals(array('when' => 'all', 'from' => vol_day(-30), 'fields' => array('search')), json_decode($list_row->args_summary, true), 'list audit keeps filters but not the search text');
$invalid = $db->get_row("SELECT * FROM wp_azure_ai_audit WHERE tool = 'vol_create_sheet' ORDER BY id DESC");
$t->check($invalid->status === 'error' && $invalid->message === '', 'validation messages that could echo input are not stored');
$audit = wp_json_encode($db->get_results('SELECT * FROM wp_azure_ai_audit'));
$t->check(strpos($audit, 'Lovelace') === false && strpos($audit, 'Hopper') === false && strpos($audit, '@example.test') === false, 'no volunteer names or emails anywhere in the audit log');

$definition = Azure_AI_Connectors_Registry::get('vol_get_sheet');
$definition['callback'] = function () { throw new RuntimeException('lookup failed for ada.lovelace@example.test'); };
Azure_AI_Connectors_Registry::register('vol_get_sheet', $definition);
$failed = vol_http($admin, vol_call('vol_get_sheet', array('id' => 10)))->data['result'];
$t->check($failed['isError'] && WP_Shim::logged('vol_get_sheet threw RuntimeException') && !WP_Shim::logged('lovelace'), 'exception details that could hold PII never reach the site log');
$t->check(!WP_Shim::logged('@example.test') && !WP_Shim::logged('Lovelace'), 'nothing in the site log names a volunteer');

// ─── Skill file, instructions and module switch ─────────────────────
$skill = Azure_AI_Connectors_Skill::render(get_userdata(3));
$t->check(strpos($skill, '### Volunteer sign-ups') !== false && strpos($skill, Azure_AI_Connectors_MCP::VOLUNTEER_INSTRUCTIONS) !== false, 'skill has a volunteer section and the privacy rule');
$t->check(strpos($skill, '`vol_export_signups` (read; needs access_pta_tools') !== false && strpos($skill, '`vol_export_signups`') < strpos($skill, 'not available to you', strpos($skill, '`vol_export_signups`')), 'skill shows the export gating and marks it unavailable to editors');
$t->check(strpos(Azure_AI_Connectors_MCP::instructions(), 'vol_list_sheets') !== false, 'server instructions mention the volunteer tools');
WP_Shim::$settings['enable_volunteer'] = false;
$t->equals(array(), vol_listed($admin), 'switching the Volunteer module off hides the tools');
$t->check(strpos(Azure_AI_Connectors_MCP::instructions(), 'vol_list_sheets') === false, 'and drops the instructions');
Azure_AI_Connectors_Registry::reset();
$t->equals(array(), volunteer_tool_names(Azure_AI_Connectors_Registry::all()), 'nothing is registered while the module is off');

exit($t->finish() > 0 ? 1 : 0);
