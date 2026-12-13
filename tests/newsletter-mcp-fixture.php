<?php
/** Offline dispatcher and SQL fixture shared with the real GrapesJS round trip. */
require_once __DIR__ . '/ai-connectors-shim.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-ai-connectors-module.php';
Azure_AI_Connectors_Module::load();

function wp_generate_password($length, $special) { return bin2hex(random_bytes($length / 2)); }
function wp_cache_delete($key, $group) {}
function is_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL); }
function wp_attachment_is_image($id) { return $id === 22; }
function wp_get_attachment_url($id) { return 'https://example.test/uploads/fair.jpg'; }

// Exercise the plugin's KSES calls and additional URL / content checks offline.
// Staging runs WordPress's own KSES implementation.
function wp_kses_post($html) {
    $GLOBALS['kses_called'] = true;
    return strip_tags($html, '<p><div><em><strong><a><b><br><ul><li>');
}
function wp_kses($html, $tags, $protocols) {
    if ($protocols !== array('http', 'https', 'mailto') || isset($tags['img'], $tags['script'])) {
        throw new LogicException('Unexpected rich text rules.');
    }
    return preg_replace('/\s+on[a-z]+="[^"]*"/i', '', $html);
}

class Newsletter_MCP_DB extends Sqlite_WPDB {
    public $options = 'wp_options';
    public function esc_like($text) { return addcslashes($text, '_%\\'); }
    public function prepare($sql, ...$args) {
        return parent::prepare(str_replace(' FOR UPDATE', '', $sql), ...$args);
    }
    public function get_var($sql) {
        return strpos($sql, 'information_schema.TABLES') !== false ? 3 : parent::get_var($sql);
    }
    public function query($sql) {
        if (strpos($sql, 'SET TRANSACTION') === 0) { return 0; }
        return parent::query($sql === 'START TRANSACTION' ? 'BEGIN' : $sql);
    }
}

function newsletter_fixture($project, $html) {
    global $wpdb;
    AI_Test::reset();
    WP_Shim::$settings = array('enable_newsletter' => true, 'enable_ai_connectors' => true);
    AI_Test::add_user(1, array('administrator'))->allcaps['pta_newsletter_edit'] = true;
    AI_Test::login(1);
    $wpdb = new Newsletter_MCP_DB();
    $wpdb->exec('CREATE TABLE wp_azure_newsletters (id INTEGER PRIMARY KEY, name TEXT, subject TEXT,
        status TEXT, scheduled_at TEXT, sent_at TEXT, updated_at TEXT, archive_token TEXT,
        content_html TEXT, content_json TEXT, recipient_lists TEXT);
        CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT);
        CREATE TABLE wp_azure_newsletter_queue (newsletter_id INTEGER);
        CREATE TABLE wp_azure_ai_audit (created_at TEXT, user_id INTEGER, token_id INTEGER, client_label TEXT,
            tool TEXT, args_summary TEXT, status TEXT, message TEXT, duration_ms INTEGER, ip_hash TEXT)');
    $wpdb->insert('wp_azure_newsletters', array('id' => 1, 'name' => 'December 12th newsletter test',
        'status' => 'draft', 'subject' => 'December', 'updated_at' => current_time('mysql'), 'recipient_lists' => '["staff"]',
        'content_json' => $project, 'content_html' => $html, 'archive_token' => 'never-return-this'));
}

function newsletter_rpc($name, array $args, $expect_error = false) {
    $request = array('jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 1,
        'params' => array('name' => $name, 'arguments' => $args));
    $reply = Azure_AI_Connectors_MCP::handle_message($request,
        array('user' => wp_get_current_user(), 'scopes' => Azure_AI_Connectors_Policy::scopes()))['result'];
    if ($reply['isError'] !== $expect_error) {
        throw new RuntimeException($name . ': ' . $reply['content'][0]['text']);
    }
    return json_decode(wp_json_encode($reply['structuredContent'] ?? array()), true);
}

// The JS test supplies a real designer save, then reopens the persisted result.
if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $input = json_decode(stream_get_contents(STDIN), true);
    newsletter_fixture($input['json'], $input['html']);
    $draft = newsletter_rpc('nl_get_newsletter', array('id' => 1));
    $rev = $draft['revision'];
    foreach ($input['operations'] as $op) {
        $args = $op['args'] + array('id' => 1, 'revision' => $rev);
        if (isset($op['index'])) {
            $args['block_id'] = $draft['blocks'][$op['index']]['block_id'];
        }
        $rev = newsletter_rpc($op['name'], $args)['revision'];
    }
    $row = Azure_Newsletter_Draft_Store::get(1);
    echo wp_json_encode(array('project' => json_decode($row['content_json']), 'html' => $row['content_html'],
        'blocks' => newsletter_rpc('nl_get_newsletter', array('id' => 1))['blocks']));
}
