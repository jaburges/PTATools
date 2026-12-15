<?php
/**
 * AI Connectors permissions: which tools each kind of account gets through
 * the role grid, confirm=true, read-only connections, and the MCP JSON-RPC
 * layer that enforces them.
 *
 * Run: php tests/test-ai-connectors-permissions.php
 */

require_once __DIR__ . '/ai-connectors-shim.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-private-storage.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-ai-connectors-module.php';
Azure_AI_Connectors_Module::load();

// WooCommerce present, so store tools are offered.
function wc_get_product($id = 0) { return false; }
function wc_get_orders($args = array()) { return array(); }

$t = new TestRunner('AI Connectors permissions');

$ALL = Azure_AI_Connectors_Policy::scopes();
$READ = array(Azure_AI_Connectors_Policy::SCOPE_READ);

function setup_site() {
    AI_Test::reset();
    WP_Shim::$settings = array('enable_calendar' => true, 'enable_ai_connectors' => true);
    AI_Test::add_user(1, array('administrator'), 'admin');
    AI_Test::add_user(2, array('shop_manager'), 'shop');
    AI_Test::add_user(3, array('azuread'), 'entra');
    AI_Test::add_user(4, array('newsletter_editor'), 'writer');
    AI_Test::add_user(5, array('subscriber'), 'parent');
    AI_Test::add_user(6, array('administrator', 'azuread'), 'boardadmin');
    AI_Test::add_user(7, array('administrator', 'shop_manager'), 'shopadmin');
    AI_Test::add_user(8, array('azuread', 'shop_manager'), 'shopstaff');
    AI_Test::add_user(9, array('finance', 'azuread'), 'treasurer');
}

function save_grid(array $grid) {
    Azure_AI_Connectors_Settings::save(array_merge(Azure_AI_Connectors_Settings::get(), array('role_access' => $grid)));
}

function tools_for($user_id, array $scopes) {
    AI_Test::login($user_id);
    $names = array_keys(Azure_AI_Connectors_Registry::available($scopes));
    sort($names);
    return $names;
}

function sorted(array $names) {
    sort($names);
    return $names;
}

$base = array('pta_whoami', 'pta_list_events');
$content_edit = array('pta_list_content', 'pta_get_content', 'pta_update_content');
$reports_read = array('pta_list_reports', 'pta_get_report', 'pta_export_report');
$reports_edit = array('pta_list_report_columns', 'pta_create_report', 'pta_update_report');
$products = array('pta_list_products', 'pta_get_product', 'pta_store_options', 'pta_create_product', 'pta_update_product', 'pta_set_product_attributes', 'pta_list_variations', 'pta_create_variation', 'pta_update_variation');
$catalog_read = array('pta_list_categories', 'pta_list_attributes');
$catalog_edit = array('pta_create_category', 'pta_update_category', 'pta_create_attribute', 'pta_update_attribute');
$fields = array('pta_list_product_fields', 'pta_save_product_field_group', 'pta_save_product_field');
$stripe = array('pta_stripe_balance', 'pta_stripe_list_payouts', 'pta_stripe_get_payout', 'pta_stripe_fees', 'pta_stripe_list_disputes');
$orders_coupons = array('pta_list_orders', 'pta_get_order', 'pta_list_coupons', 'pta_create_coupon');
$media = array('pta_list_media', 'pta_upload_media');
$shop_tools_expected = sorted(array_merge($base, $media, $reports_read, $reports_edit, $products, $catalog_read, $catalog_edit, $orders_coupons));

// ─── Default grid ────────────────────────────────────────────────────

setup_site();
$every = sorted(array_keys(Azure_AI_Connectors_Registry::all()));
$t->equals(52, count($every), 'the tool set has 52 tools (45 plus 7 calendar series tools)');
$t->check(!in_array('pta_set_module', $every, true), 'there is no tool for switching modules');
foreach (array_merge($reports_read, $reports_edit, $products, $catalog_read, $catalog_edit, $fields, $stripe, $media) as $name) {
    $t->check(in_array($name, $every, true), "{$name} is registered");
}
foreach (Azure_AI_Connectors_Registry::all() as $name => $tool) {
    if (in_array($tool['kind'], array('destructive', 'admin'), true)) {
        $t->check($tool['access'] !== '', "{$name} ({$tool['kind']}) belongs to an access group");
    }
}

// Off here: the brand guide (until an admin turns it on), product fields
// (module off) and Stripe (no Stripe gateway).
$admin_tools = array_values(array_diff($every, array_merge(array('pta_get_brand_guide'), $fields, $stripe)));
$t->equals($admin_tools, tools_for(1, $ALL), 'an administrator gets every tool that is switched on');

$t->equals(sorted(array_merge($base, $content_edit, array('pta_create_content'), $media, $reports_read)), tools_for(3, $ALL), 'an Azure AD user gets pages and posts (no trash), the Media Library and read-only reports');
$t->equals($shop_tools_expected, tools_for(2, $ALL), 'a shop manager gets the Media Library, reports, products, store setup, orders and coupons, and no page tools');
$t->equals(
    sorted(array_merge($shop_tools_expected, $content_edit, array('pta_create_content'))),
    tools_for(8, $ALL),
    'an Azure AD user who is also a shop manager gets both sets'
);
$t->equals(tools_for(8, $ALL), tools_for(9, $ALL), 'finance gets the shop manager set (Stripe is off on this test site)');
$t->equals(sorted($base), tools_for(4, $ALL), 'a role that is not in the grid gets only the basic tools, whatever its capabilities');
$t->equals(sorted($base), tools_for(5, $ALL), 'a subscriber or parent can only see who they are and the calendar');
$t->equals($admin_tools, tools_for(6, $ALL), 'an administrator who also has the azuread role keeps every tool');
$t->equals($admin_tools, tools_for(7, $ALL), 'an administrator who is also a shop manager keeps every tool');

AI_Test::login(3);
$t->check(current_user_can('delete_posts') && current_user_can('manage_options'), 'the azuread role really holds delete_posts and manage_options');
$azure_tools = tools_for(3, $ALL);
foreach (array('pta_trash_content', 'pta_calendar_sync', 'pta_list_modules', 'pta_create_report', 'pta_update_product') as $name) {
    $t->check(!in_array($name, $azure_tools, true), "no {$name} for Azure AD users");
}
$t->check(!Azure_AI_Connectors_Policy::can_administer(3), 'an Azure AD user cannot administer AI Connectors despite manage_options');
$t->check(Azure_AI_Connectors_Policy::can_administer(1), 'an administrator can');
$t->check(!Azure_AI_Connectors_Policy::can_administer(2), 'a shop manager cannot');

AI_Test::login(2);
$t->check(current_user_can('delete_posts') && current_user_can('edit_pages'), 'the shop_manager role really holds editor capabilities');
$shop_tools = tools_for(2, $ALL);
$t->check(!in_array('pta_create_content', $shop_tools, true) && !in_array('pta_trash_content', $shop_tools, true), 'so the grid is what keeps page tools from shop managers');

$t->equals(array('content', 'content_create', 'media', 'volunteer', 'volunteer_people', 'volunteer_edit', 'reports'), Azure_AI_Connectors_Access::groups_for(3), 'groups_for lists an Azure AD user\'s groups');
$t->equals(array_keys(Azure_AI_Connectors_Access::groups()), Azure_AI_Connectors_Access::groups_for(1), 'administrators get every group, including admin');
$t->equals(array('content', 'content_create', 'media', 'volunteer', 'volunteer_people', 'volunteer_edit', 'reports', 'reports_edit', 'products', 'catalog', 'orders', 'coupons', 'stripe'), Azure_AI_Connectors_Access::groups_for(9), 'groups combine across roles');

// ─── Changing the grid ───────────────────────────────────────────────

setup_site();
save_grid(array('azuread' => array('content')));
$t->equals(sorted(array_merge($base, $content_edit)), tools_for(3, $ALL), 'unticking create and reports takes them away from Azure AD users');
$t->equals($shop_tools_expected, tools_for(2, $ALL), 'roles not in the saved grid keep their defaults');

save_grid(array('azuread' => array('content'), 'shop_manager' => array()));
$t->equals(sorted($base), tools_for(2, $ALL), 'a role saved with nothing ticked gets only the basic tools');

save_grid(array('newsletter_editor' => array('content', 'content_create', 'content_trash')));
$writer = tools_for(4, $ALL);
$t->check(in_array('pta_create_content', $writer, true) && in_array('pta_update_content', $writer, true), 'a custom role can be given page tools');
$t->check(!in_array('pta_trash_content', $writer, true), 'but not trash when the role cannot delete posts');

save_grid(array('subscriber' => array('content', 'products', 'reports')));
$t->equals(sorted($base), tools_for(5, $ALL), 'ticking boxes never grants more than WordPress capabilities allow');

save_grid(array('azuread' => array('admin', 'content', 'calendar_sync', 'nonsense'), 'administrator' => array()));
$t->equals(array('content', 'calendar_sync'), Azure_AI_Connectors_Settings::value('role_access')['azuread'], 'the admin group and unknown groups cannot be granted');
$t->check(!isset(Azure_AI_Connectors_Settings::value('role_access')['administrator']), 'the administrator row cannot be saved');
$t->equals($admin_tools, tools_for(1, $ALL), 'administrators keep every tool whatever is saved');
$cal = tools_for(3, $ALL);
$t->check(in_array('pta_calendar_sync', $cal, true) && !in_array('pta_list_modules', $cal, true), 'calendar sync can be granted; admin tools cannot');

// ─── Read-only connections ───────────────────────────────────────────

setup_site();
$read_only = tools_for(1, $READ);
$expected_read = array_values(array_filter($admin_tools, function ($name) {
    return Azure_AI_Connectors_Registry::get($name)['kind'] === 'read';
}));
$t->equals($expected_read, $read_only, 'a read-only connection only offers read tools, even to an administrator');
$t->check(in_array('pta_list_content', $read_only, true) && in_array('pta_export_report', $read_only, true) && !in_array('pta_update_product', $read_only, true), 'read tools stay and write tools go');

// ─── Registry rules for destructive tools ────────────────────────────

$trash = Azure_AI_Connectors_Registry::get('pta_trash_content');
$t->check(in_array('confirm', $trash['input_schema']['required'], true), 'destructive tools require a confirm argument');
$t->equals('boolean', $trash['input_schema']['properties']['confirm']['type'], 'confirm is a boolean');
$t->check(strpos($trash['description'], 'confirm=true') !== false, 'the description says confirm=true is needed');
$mcp_trash = Azure_AI_Connectors_Registry::to_mcp($trash);
$t->check($mcp_trash['annotations']['destructiveHint'] === true && $mcp_trash['annotations']['readOnlyHint'] === false, 'the trash tool is annotated destructive');
$confirm_admin = Azure_AI_Connectors_Registry::register('test_reset_thing', array(
    'kind'             => Azure_AI_Connectors_Policy::KIND_ADMIN,
    'requires_confirm' => true,
    'permission'       => array('manage_options'),
    'callback'         => function () { return array(); },
));
$t->check($confirm_admin === true && in_array('confirm', Azure_AI_Connectors_Registry::get('test_reset_thing')['input_schema']['required'], true), 'a non-destructive tool can opt in to confirm=true');
Azure_AI_Connectors_Registry::unregister('test_reset_thing');
$t->check(Azure_AI_Connectors_Registry::to_mcp(Azure_AI_Connectors_Registry::get('pta_list_events'))['annotations']['readOnlyHint'] === true, 'read tools are annotated read-only');

$removed = 0;
$r = Azure_AI_Connectors_Registry::register('test_remove_widget', array(
    'title'        => 'Remove a widget',
    'description'  => 'Removes a widget.',
    'kind'         => Azure_AI_Connectors_Policy::KIND_DESTRUCTIVE,
    'permission'   => array('read'),
    'input_schema' => array('type' => 'object', 'required' => array('id'), 'properties' => array('id' => array('type' => 'integer'))),
    'callback'     => function (array $args) use (&$removed) {
        $removed++;
        return array('removed' => $args['id']);
    },
));
$t->check($r === true, 'other modules can register tools');
$t->check(is_wp_error(Azure_AI_Connectors_Registry::register('Bad Name', array('callback' => 'strlen'))), 'tool names are validated');
$t->check(is_wp_error(Azure_AI_Connectors_Registry::register('test_bad_kind', array('callback' => 'strlen', 'kind' => 'nuke'))), 'unknown kinds are refused');

// ─── MCP layer ───────────────────────────────────────────────────────

function mcp($user_id, $method, array $params = array(), array $scopes = null, $id = 1) {
    $scopes = $scopes === null ? Azure_AI_Connectors_Policy::scopes() : $scopes;
    AI_Test::login($user_id);
    $token = (object) array('id' => 90 + $user_id, 'token_type' => 'pat', 'name' => 'test', 'scope' => implode(' ', $scopes));
    $msg = array('jsonrpc' => '2.0', 'method' => $method, 'params' => $params);
    if ($id !== null) {
        $msg['id'] = $id;
    }
    return Azure_AI_Connectors_MCP::handle_payload($msg, array(
        'user'         => wp_get_current_user(),
        'token'        => $token,
        'scopes'       => $scopes,
        'client_label' => 'Test client',
    ));
}

function call_tool($user_id, $name, array $args, array $scopes = null) {
    return mcp($user_id, 'tools/call', array('name' => $name, 'arguments' => $args), $scopes);
}

function audit_rows() {
    return $GLOBALS['wpdb']->get_results('SELECT * FROM wp_azure_ai_audit ORDER BY id');
}

$init = mcp(1, 'initialize', array('protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => array('name' => 't', 'version' => '1')));
$t->equals('2025-06-18', $init['result']['protocolVersion'], 'initialize keeps a supported protocol version');
$t->check(isset($init['result']['capabilities']['tools']), 'initialize advertises tools');
$t->equals('pta-tools', $init['result']['serverInfo']['name'], 'initialize names the server');
$t->check(strpos($init['result']['instructions'], 'confirm=true') !== false, 'server instructions explain confirm=true');
$init = mcp(1, 'initialize', array('protocolVersion' => '1999-01-01'));
$t->equals(Azure_AI_Connectors_MCP::PROTOCOL_VERSIONS[0], $init['result']['protocolVersion'], 'an unknown version gets the newest supported one');
$t->equals('2025-11-25', Azure_AI_Connectors_MCP::PROTOCOL_VERSIONS[0], 'the newest supported version is 2025-11-25');

$t->check(mcp(1, 'notifications/initialized', array(), null, null) === null, 'notifications get no response (HTTP 202)');
$t->check(mcp(1, 'ping')['result'] instanceof stdClass, 'ping answers with an empty result');
$t->equals(-32601, mcp(1, 'resources/read')['error']['code'], 'unknown methods are method-not-found');
$bad = Azure_AI_Connectors_MCP::handle_payload(array('method' => 'ping', 'id' => 1), array('scopes' => array()));
$t->equals(-32600, $bad['error']['code'], 'a message without jsonrpc 2.0 is an invalid request');
$batch = Azure_AI_Connectors_MCP::handle_payload(array(
    array('jsonrpc' => '2.0', 'id' => 'a', 'method' => 'ping'),
    array('jsonrpc' => '2.0', 'method' => 'notifications/initialized'),
), array('scopes' => array()));
$t->check(is_array($batch) && count($batch) === 1 && $batch[0]['id'] === 'a', 'a batch answers only its requests');

$listed = array_map(function ($tool) { return $tool['name']; }, mcp(3, 'tools/list')['result']['tools']);
sort($listed);
$t->equals(tools_for(3, $ALL), $listed, 'tools/list for an Azure AD user lists exactly the tools the grid gives it');
$listed_sub = array_map(function ($tool) { return $tool['name']; }, mcp(5, 'tools/list')['result']['tools']);
$t->check(!in_array('pta_trash_content', $listed_sub, true) && !in_array('pta_list_orders', $listed_sub, true), 'tools/list for a parent hides tools they cannot use');
$t->check(in_array('test_remove_widget', array_map(function ($tool) { return $tool['name']; }, mcp(1, 'tools/list')['result']['tools']), true), 'a registered tool is listed for users who may use it');

// confirm=true behaviour
$res = call_tool(1, 'test_remove_widget', array('id' => 7));
$t->check($res['result']['isError'] === true && strpos($res['result']['content'][0]['text'], 'confirm=true') !== false, 'a destructive call without confirm is refused and says to ask the user');
$t->equals(0, $removed, 'the destructive tool did not run without confirm');
$res = call_tool(1, 'test_remove_widget', array('id' => 7, 'confirm' => 'true'));
$t->check($res['result']['isError'] === true && $removed === 0, 'confirm must be the boolean true, not the string "true"');
$res = call_tool(1, 'test_remove_widget', array('id' => 7, 'confirm' => false));
$t->check($res['result']['isError'] === true && $removed === 0, 'confirm=false is refused');
$res = call_tool(1, 'test_remove_widget', array('id' => 7, 'confirm' => true));
$t->check($res['result']['isError'] === false && $removed === 1, 'with confirm=true the destructive tool runs');
$t->equals(array('removed' => 7), $res['result']['structuredContent'], 'the result is returned as structured content');
$t->check(strpos($res['result']['content'][0]['text'], '"removed": 7') !== false, 'and as JSON text');

$res = call_tool(3, 'test_remove_widget', array('id' => 8, 'confirm' => true));
$t->check($res['result']['isError'] === true && $removed === 1, 'an Azure AD user cannot run a destructive tool with no access group, even with confirm=true and the capability');
$t->check(strpos($res['result']['content'][0]['text'], 'Your role is not allowed') !== false, 'and is told why');
$res = call_tool(3, 'pta_trash_content', array('id' => 12, 'confirm' => true));
$t->check($res['result']['isError'] === true && strpos($res['result']['content'][0]['text'], 'Your role is not allowed') !== false, 'an Azure AD user cannot trash content even with confirm=true');
$res = call_tool(1, 'test_remove_widget', array('id' => 9, 'confirm' => true), $READ);
$t->check($res['result']['isError'] === true && $removed === 1, 'a read-only connection cannot run a destructive tool');
$res = call_tool(5, 'pta_calendar_sync', array());
$t->check($res['result']['isError'] === true && strpos($res['result']['content'][0]['text'], 'not allowed') !== false, 'a parent calling an admin tool directly is refused');
$res = call_tool(2, 'pta_trash_content', array('id' => 12, 'confirm' => true));
$t->check($res['result']['isError'] === true && strpos($res['result']['content'][0]['text'], 'Your role is not allowed') !== false, 'a shop manager cannot trash content even with confirm=true, and is told why');
$res = call_tool(2, 'pta_create_content', array('title' => 'x'));
$t->check($res['result']['isError'] === true && strpos($res['result']['content'][0]['text'], 'Your role is not allowed') !== false, 'a shop manager cannot create content');
$shop_who = call_tool(2, 'pta_whoami', array())['result']['structuredContent'];
$t->equals(array('media', 'reports', 'reports_edit', 'products', 'catalog', 'orders', 'coupons'), array_column($shop_who['access']['groups'], 'group'), 'whoami lists the shop manager\'s access groups');
$t->check(!isset($shop_who['restrictions']), 'whoami no longer reports the old Entra and shop manager rules');
$res = call_tool(1, 'pta_nope', array());
$t->equals(-32602, $res['error']['code'], 'an unknown tool is an invalid-params error');
$res = call_tool(1, 'test_remove_widget', array('id' => 'seven', 'confirm' => true));
$t->check($res['result']['isError'] === true && strpos($res['result']['content'][0]['text'], 'id must be integer') !== false && $removed === 1, 'arguments are validated against the schema');

$who = call_tool(3, 'pta_whoami', array());
$data = $who['result']['structuredContent'];
$t->equals(3, $data['user']['id'], 'whoami reports the connected account');
$t->equals(array('content', 'content_create', 'media', 'volunteer', 'volunteer_people', 'volunteer_edit', 'reports'), array_column($data['access']['groups'], 'group'), 'whoami lists the Azure AD user\'s access groups');
$t->check($data['access']['groups'][0]['label'] !== '', 'with labels');
$t->equals('https://example.test/wp-json/pta-tools/v1/mcp', $data['site']['mcp_url'], 'whoami gives the MCP URL');

// ─── Audit log ───────────────────────────────────────────────────────

$rows = audit_rows();
$statuses = array_map(function ($r) { return $r->status; }, $rows);
$t->check(in_array('confirm_required', $statuses, true), 'calls missing confirm are audited');
$t->check(in_array('denied', $statuses, true), 'denied calls are audited');
$t->check(in_array('ok', $statuses, true), 'successful calls are audited');
$t->check(in_array('invalid', $statuses, true), 'invalid calls are audited');
$last_ok = null;
foreach ($rows as $row) {
    if ($row->status === 'ok' && $row->tool === 'test_remove_widget') {
        $last_ok = $row;
    }
}
$t->check($last_ok && (int) $last_ok->user_id === 1 && $last_ok->client_label === 'Test client' && (int) $last_ok->token_id === 91, 'an audit row records user, client and token');
$t->check($last_ok && strpos($last_ok->args_summary, '"id":7') !== false, 'an audit row records an argument summary');

$summary = Azure_AI_Connectors_Audit::summarize_args(array(
    'password'      => 'hunter2',
    'access_token'  => 'ptat_secret',
    'nested'        => array('client_secret' => 'xyz', 'ok' => 1),
    'content'       => str_repeat('<p>long text</p>', 50),
    'email'         => 'jane.doe@example.com',
    'title'         => str_repeat('a', 300),
));
$t->check(strpos($summary, 'hunter2') === false && strpos($summary, 'ptat_secret') === false && strpos($summary, 'xyz') === false, 'secrets never reach the audit log');
$t->check(strpos($summary, '[redacted]') !== false, 'secret keys are marked redacted');
$t->check(strpos($summary, 'long text') === false && strpos($summary, '[800 chars]') !== false, 'page content is reduced to its length');
$t->check(strpos($summary, 'jane.doe@') === false && strpos($summary, 'j***@example.com') !== false, 'email addresses are masked');
$t->check(strpos($summary, '[300 chars]') !== false, 'long strings are truncated');

$GLOBALS['wpdb']->query("UPDATE wp_azure_ai_audit SET created_at = '2001-01-01 00:00:00' WHERE id = 1");
$before = count(audit_rows());
Azure_AI_Connectors_Audit::purge(90);
$t->equals($before - 1, count(audit_rows()), 'retention purges entries older than the setting');
$page = Azure_AI_Connectors_Audit::query(array('status' => 'denied'), 1, 50);
$t->check($page['total'] > 0 && $page['rows'][0]->status === 'denied', 'the admin view can filter by result');

// ─── Argument validation ─────────────────────────────────────────────

$schema = array('type' => 'object', 'required' => array('n'), 'properties' => array(
    'n'    => array('type' => 'integer', 'minimum' => 1, 'maximum' => 10),
    'mode' => array('type' => 'string', 'enum' => array('a', 'b')),
    'ids'  => array('type' => 'array', 'items' => array('type' => 'integer'), 'maxItems' => 2),
));
$t->equals(array('n' => 5), Azure_AI_Connectors_Registry::validate_args($schema, array('n' => '5', 'extra' => 'dropped')), 'integers sent as strings are accepted and unknown arguments dropped');
$t->check(is_wp_error(Azure_AI_Connectors_Registry::validate_args($schema, array())), 'missing required arguments are refused');
$t->check(is_wp_error(Azure_AI_Connectors_Registry::validate_args($schema, array('n' => 11))), 'maximum is enforced');
$t->check(is_wp_error(Azure_AI_Connectors_Registry::validate_args($schema, array('n' => 1, 'mode' => 'c'))), 'enum is enforced');
$t->check(is_wp_error(Azure_AI_Connectors_Registry::validate_args($schema, array('n' => 1, 'ids' => array(1, 2, 3)))), 'maxItems is enforced');
$t->check(is_wp_error(Azure_AI_Connectors_Registry::validate_args($schema, array(1, 2))), 'a JSON array is not accepted as arguments');

// ─── Skill file ──────────────────────────────────────────────────────

setup_site();
AI_Test::login(5);
$skill = Azure_AI_Connectors_Skill::render(wp_get_current_user());
$t->check(strpos($skill, "---\nname: example-test-pta-tools\n") === 0, 'the skill file starts with front matter named after the site');
$t->check(strpos($skill, 'https://example.test/wp-json/pta-tools/v1/mcp') !== false, 'the skill file gives the MCP URL');
foreach (array('### Claude', '### ChatGPT', '### Gemini', '### Microsoft Copilot', '### Grok Bot', '### Muse and other MCP clients') as $heading) {
    $t->check(strpos($skill, $heading) !== false, 'the skill file explains ' . trim($heading, '# '));
}
foreach (array_keys(Azure_AI_Connectors_Registry::all()) as $name) {
    $t->check(strpos($skill, '`' . $name . '`') !== false, 'the skill file lists ' . $name);
}
$t->check(strpos($skill, '`pta_trash_content` (destructive, needs confirm=true; needs delete_posts or delete_pages, role access "Pages and posts: move to the trash") - not available to you') !== false, 'tools the user cannot use are marked for them, with their access group');
$t->check(strpos($skill, 'Entra') === false && strpos($skill, 'shop manager') === false, 'the skill file no longer mentions the old Entra and shop manager rules');
$t->check(strpos($skill, 'A site administrator chooses which groups of tools each role may use') !== false, 'the skill rules explain the role grid');
$t->check(strpos($skill, 'always created as drafts') !== false, 'the skill rules say new items are drafts');
foreach (array('### Order reports', '### Store setup', '### Finance (Stripe)') as $heading) {
    $t->check(strpos($skill, $heading) !== false, 'the skill file has a section ' . trim($heading, '# '));
}
$t->check(strpos($skill, 'Each link works once, within 15 minutes') !== false, 'the skill rules say download links are single-use');
$t->check(strpos($skill, 'pta_set_module') === false, 'the skill file no longer mentions pta_set_module');
$t->check(strpos($skill, '`pta_whoami` (read; needs read):') !== false, 'tools the user can use are not marked');
$t->check(strpos($skill, 'PTA Tools > System > AI Connectors > Apps') !== false, 'the skill file explains assistant approval');

// ─── Who can connect ─────────────────────────────────────────────────

setup_site();
AI_Test::add_user(30, array('newsletter_editor'), 'writer');
foreach (array(1 => 'an administrator', 2 => 'a shop manager', 3 => 'an Azure AD user', 30 => 'any role that can edit posts') as $id => $who) {
    $t->check(Azure_AI_Connectors_Policy::can_connect($id), $who . ' can connect an assistant');
}
$t->check(!Azure_AI_Connectors_Policy::can_connect(5), 'a parent or subscriber cannot connect an assistant');
$t->check(!Azure_AI_Connectors_Policy::can_connect(999), 'an unknown user cannot connect');
AI_Test::login(5);
$t->check(!Azure_AI_Connectors_Policy::can_connect(), 'the signed-in parent is refused too');
AI_Test::login(2);
$t->check(Azure_AI_Connectors_Policy::can_connect(), 'the signed-in shop manager is allowed');

Azure_AI_Connectors_Settings::save(array_merge(Azure_AI_Connectors_Settings::defaults(), array('connect_capability' => 'manage_woocommerce')));
$t->check(Azure_AI_Connectors_Policy::can_connect(2) && Azure_AI_Connectors_Policy::can_connect(1), 'store staff only: administrators and shop managers still connect');
$t->check(!Azure_AI_Connectors_Policy::can_connect(3) && !Azure_AI_Connectors_Policy::can_connect(30), 'store staff only: Azure AD and editor-only accounts do not');
Azure_AI_Connectors_Settings::save(Azure_AI_Connectors_Settings::defaults());

exit($t->finish() > 0 ? 1 : 0);
