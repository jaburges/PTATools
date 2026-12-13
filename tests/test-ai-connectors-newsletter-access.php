<?php
/** Role grants, bearer-authenticated MCP calls and newsletter audit privacy. */
require_once __DIR__ . '/ai-connectors-shim.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-ai-connectors-module.php';

class Newsletter_Test_Role {
    public $capabilities;
    public function __construct(array $caps) { $this->capabilities = $caps; }
    public function add_cap($cap) { $this->capabilities[$cap] = true; }
    public function has_cap($cap) { return !empty($this->capabilities[$cap]); }
}
function get_role($slug) { return $GLOBALS['roles'][$slug] ?? null; }
function is_admin() { return false; }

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
function newsletter_request($token, $message) {
    return Azure_AI_Connectors_Module::get_instance()->rest_mcp(new WP_REST_Request($token, $message));
}
function newsletter_call($name, array $args = array(), $id = 1) {
    return array('jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => array('name' => $name, 'arguments' => $args));
}
function newsletter_names($tools) {
    $names = preg_grep('/^nl_/', array_keys($tools));
    sort($names);
    return $names;
}

$t = new TestRunner('AI Connectors newsletter access');
Azure_AI_Connectors_Module::load();
AI_Test::reset();
WP_Shim::$settings = array('enable_ai_connectors' => true);
$roles = array_map(function ($caps) { return new Newsletter_Test_Role($caps); }, AI_Test::roles());
$cap = 'pta_newsletter_edit';
$scopes = Azure_AI_Connectors_Policy::scopes();
Azure_AI_Connectors_Module::load();
$t->check(!get_role('administrator')->has_cap($cap), 'disabled newsletter module does not provision roles');
$t->equals(array(), newsletter_names(Azure_AI_Connectors_Registry::all()), 'disabled module registers no newsletter tools');

WP_Shim::$settings['enable_newsletter'] = true;
$roles['administrator']->capabilities[$cap] = false;
Azure_AI_Connectors_Module::load();
$t->check(!get_role('administrator')->has_cap($cap), 'pre-existing explicit false grants are not overridden');
AI_Test::reset();
WP_Shim::$settings = array('enable_ai_connectors' => true, 'enable_newsletter' => true);
$roles = array_map(function ($caps) { return new Newsletter_Test_Role($caps); }, AI_Test::roles());
Azure_AI_Connectors_Module::load();
$t->check(get_role('administrator')->has_cap($cap) && !get_role('newsletter_editor')->has_cap($cap), 'no grant to other editorial roles');
$t->check(!get_role('azuread')->has_cap($cap) && !get_role('shop_manager')->has_cap($cap), 'no broad editor or manage_options grant');
$roles['communications'] = new Newsletter_Test_Role(array('edit_posts' => true));
Azure_AI_Connectors_Module::load();
$t->check(get_role('communications')->has_cap($cap), 'a communications role added later gets its initial grant');
unset($roles['communications']->capabilities[$cap]);
Azure_AI_Connectors_Module::load();
$t->check(!get_role('communications')->has_cap($cap), 'an explicitly removed grant stays removed');
$roles['communications']->add_cap($cap);
$t->check(isset(Azure_AI_Connectors_Access::grantable_groups()['newsletter']), 'role grid offers newsletter group');

$admin = AI_Test::add_user(1, array('administrator'));
$admin->allcaps = get_role('administrator')->capabilities;
$writer = AI_Test::add_user(2, array('communications'));
$writer->allcaps = get_role('communications')->capabilities;
$writer_token = Azure_AI_Connectors_Tokens::create_pat(2, 'Writer', 1, $scopes)['token'];
AI_Test::add_user(3, array('azuread'));
$token = Azure_AI_Connectors_Tokens::create_pat(3, 'Staff', 1, $scopes)['token'];
$ping = newsletter_request($token, array('jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'));
$t->check($ping->status === 200 && $ping->data['result'] instanceof stdClass, 'non-tool replies keep their original HTTP status and shape');
$read = array('nl_get_newsletter', 'nl_list_block_types', 'nl_list_newsletters', 'nl_preview');
$all = array_merge($read, array('nl_add_block', 'nl_remove_block', 'nl_reorder_blocks', 'nl_update_block', 'nl_update_meta', 'nl_upload_image'));
sort($all);
$t->equals($all, newsletter_names(Azure_AI_Connectors_Registry::all()), 'only the ten draft tools are registered');
AI_Test::login(1);
$t->equals($all, newsletter_names(Azure_AI_Connectors_Registry::available($scopes)), 'administrator with grant gets all newsletter tools');
$t->equals($read, newsletter_names(Azure_AI_Connectors_Registry::available(array('pta:read'))), 'read-only tokens never receive writes');
$admin->allcaps[$cap] = false;
$t->equals(array(), newsletter_names(Azure_AI_Connectors_Registry::available($scopes)), 'explicit administrator denial wins');
AI_Test::login(2);
$t->check(isset(Azure_AI_Connectors_Registry::available($scopes)['nl_update_block']), 'communications can edit drafts');
$types = newsletter_request($writer_token, newsletter_call('nl_list_block_types'));
$t->check(isset($types->data['result']['structuredContent']['types']['section']), 'authenticated request reaches the real block type callback');
$upload = newsletter_request($writer_token, newsletter_call('nl_upload_image'));
$t->equals(403, $upload->status, 'uploads additionally require upload_files');
$t->check(strpos(Azure_AI_Connectors_Skill::render($writer), '### Draft newsletters') !== false, 'skill shows the newsletter workflow');
WP_Shim::$settings['enable_newsletter'] = false;
$t->equals(array(), newsletter_names(Azure_AI_Connectors_Registry::available($scopes)), 'already registered tools recheck module availability');
WP_Shim::$settings['enable_newsletter'] = true;
Azure_AI_Connectors_Settings::save(array('role_access' => array('communications' => array(), 'azuread' => array('newsletter'))));
$t->equals(array(), newsletter_names(Azure_AI_Connectors_Registry::available($scopes)), 'explicitly clearing the grid row revokes access');
$t->equals(403, newsletter_request($writer_token, newsletter_call('nl_list_block_types'))->status, 'the same token loses access immediately after a grid change');

$secret = 'U2Vuc2l0aXZlIGltYWdl';
$args = array('id' => 19, 'fields' => array('title' => 'Private subject'), 'base64' => $secret, 'block_id' => $secret);
foreach ($all as $name) {
    $response = newsletter_request($token, newsletter_call($name, $args));
    $result = $response->data['result'];
    $t->check($response->status === 403 && $result['isError'] && $result['structuredContent']['status'] === 403
        && $result['structuredContent']['code'] === 'pta_ai_forbidden', "$name checks capability before arguments and confirmation");
}
$batch = newsletter_request($token, array(newsletter_call('nl_preview'), newsletter_call('pta_whoami', array(), 2)));
$t->check($batch->status === 200 && $batch->data[0]['result']['structuredContent']['status'] === 403
    && !$batch->data[1]['result']['isError'], 'mixed batch preserves unrelated calls and per-tool denials');

// Isolate the dispatcher's write counter and audit from the builder's storage.
$definition = Azure_AI_Connectors_Registry::get('nl_add_block');
$definition['input_schema'] = array('properties' => array('id' => array('type' => 'integer'),
    'fields' => array('type' => 'object'), 'base64' => array('type' => 'string')));
$definition['callback'] = function () { return array('block' => array('block_id' => 'b_0123456789abcdef0123')); };
Azure_AI_Connectors_Registry::register('nl_add_block', $definition);
Azure_AI_Connectors_Settings::save(array('rate_limit_per_minute' => 1));
$writer_token = Azure_AI_Connectors_Tokens::create_pat(2, 'New connection', 1, $scopes)['token'];
$batch = newsletter_request($writer_token, array(newsletter_call('nl_add_block', $args), newsletter_call('nl_add_block', $args, 2)));
$t->check(!$batch->data[0]['result']['isError'] && $batch->data[1]['result']['structuredContent']['status'] === 429,
    'per-write limit applies inside a single HTTP request');
$row = $GLOBALS['wpdb']->get_row("SELECT * FROM wp_azure_ai_audit WHERE tool = 'nl_add_block' AND status = 'ok'");
$t->check($row && (int) $row->user_id === 2 && !empty($row->created_at), 'audit records the actor and timestamp');
$t->equals(array('id' => 19, 'block_id' => 'b_0123456789abcdef0123'), json_decode($row->args_summary, true), 'audit records only newsletter and generated block id');

Azure_AI_Connectors_Settings::save(Azure_AI_Connectors_Settings::defaults());
$order = array_map(function ($n) { return sprintf('b_%020x', $n); }, range(1, 25));
Azure_AI_Connectors_Audit::log(array('tool' => 'nl_reorder_blocks', 'args' => array('id' => 19, 'block_ids' => $order)));
$reorder = $GLOBALS['wpdb']->get_row("SELECT * FROM wp_azure_ai_audit WHERE tool = 'nl_reorder_blocks' AND status = 'ok'");
$t->equals($order, json_decode($reorder->args_summary, true)['block_ids'], 'reorder audits retain all affected block ids');
$definition['callback'] = function ($input) { throw new RuntimeException($input['base64']); };
Azure_AI_Connectors_Registry::register('nl_add_block', $definition);
$response = newsletter_request($writer_token, newsletter_call('nl_add_block', $args));
$t->check($response->data['result']['isError'] && !WP_Shim::logged($secret), 'exception details cannot leak private content to the site log');
$rows = wp_json_encode($GLOBALS['wpdb']->get_results('SELECT * FROM wp_azure_ai_audit'));
$t->check(strpos($rows, $secret) === false && strpos($rows, 'Private subject') === false, 'denied, successful and failed calls never log raw fields or base64');

exit($t->finish() > 0 ? 1 : 0);
