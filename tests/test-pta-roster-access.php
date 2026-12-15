<?php
/** Offline permission and roster regression checks. Run: php tests/test-pta-roster-access.php */
require_once __DIR__ . '/wp-shim.php';
define('AZURE_PLUGIN_PATH', dirname(__DIR__) . '/Azure Plugin/');
require_once AZURE_PLUGIN_PATH . 'includes/class-pta-database.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-pta-manager.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-pta-groups-manager.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-pta-sync-engine.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-ptsa-jwt.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-ptsa-rest-api.php';

class RosterResponse extends Error {}
class WP_REST_Request extends ArrayObject {
    public function get_json_params() { return $this->getArrayCopy(); }
}
function rest_ensure_response($value) { return $value; }
function wp_send_json_error($message, $status = 400) { throw new RosterResponse($message, $status); }
function wp_send_json_success($result = null) { throw new RosterResponse(json_encode($result), 200); }
function wp_verify_nonce($nonce, $action) { return $action === 'azure_plugin_nonce' && $nonce === 'valid'; }
function check_admin_referer($action) {
    if (($_POST['_wpnonce'] ?? '') !== $action) throw new RosterResponse('Invalid nonce', 403);
}
function wp_nonce_field($action) {}
function current_user_can($cap) { return in_array($cap, $GLOBALS['caps'], true); }
function wp_get_current_user() { return (object) array('roles' => $GLOBALS['roles']); }
function get_current_user_id() { return 7; }
function get_current_blog_id() { return 1; }
function get_userdata($id) {
    return (object) array('ID' => $id, 'display_name' => 'Morgan', 'user_email' => 'private@example.test',
        'user_login' => 'private-login', 'first_name' => 'Morgan', 'last_name' => 'Private');
}
function get_user_by($field, $value) { return get_userdata($field === 'email' ? 8 : $value); }
function get_user_meta($id, $key, $single) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_user_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; return true; }
function wp_unslash($value) { return $value; }
function wp_slash($value) { return $value; }
function esc_textarea($value) { return esc_html($value); }
function sanitize_textarea_field($value) { return trim(strip_tags($value)); }
function sanitize_text_field($value) { return trim(strip_tags($value)); }
function wp_list_pluck($items, $key) { return array_column($items, $key); }
function do_action($hook, ...$args) { WP_Shim::$did_actions[$hook] = did_action($hook) + 1; }

class RosterDB extends Fake_WPDB {
    public $users = 'wp_users';

    public function get_col($sql) { return array(); }
    public function get_var($sql) {
        if (str_starts_with($sql, 'SHOW TABLES LIKE')) return 'present';
        return parent::get_var($sql);
    }

    // Supply the joins the shared shim does not emulate.
    public function get_results($sql, $output = null) {
        if (!str_contains($sql, 'FROM wp_pta_role_assignments')) {
            return parent::get_results($sql, $output);
        }
        $field = str_contains($sql, 'WHERE ra.role_id') ? 'role_id' : 'user_id';
        $rows = array();
        foreach ($this->tables['wp_pta_role_assignments'] as $row) {
            if ($row['status'] === 'active' && $row[$field] == $this->prepare_args[0]) {
                $rows[] = (object) ($row + array('role_name' => 'President', 'display_name' => 'Morgan', 'user_email' => 'private@example.test'));
            }
        }
        return $rows;
    }
}

function roster_ajax($object, $method) {
    try {
        $object->$method();
    } catch (RosterResponse $response) {
        return $response->getCode();
    }
    return 0;
}
function roster_page() {
    ob_start();
    try {
        include AZURE_PLUGIN_PATH . 'admin/pta-page.php';
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

$t = new TestRunner('PTA roster access');
$wpdb = new RosterDB();
$wpdb->tables['wp_pta_roles'] = array(array('id' => 2, 'name' => 'President', 'department_id' => 4, 'max_occupants' => 1));
$wpdb->tables['wp_pta_departments'] = array(array('id' => 4, 'name' => 'Board', 'vp_user_id' => 8));
$wpdb->tables['wp_pta_role_assignments'] = array();
$manager = Azure_PTA_Manager::get_instance();
$groups = new Azure_PTA_Groups_Manager();
$api = new Azure_PTSA_REST_API();
$request = new WP_REST_Request(array('id' => 1, 'role_id' => 2, 'user_id' => 8, 'roles' => array('administrator')));

// Even an old custom role with broad WordPress capabilities cannot manage the roster.
$roles = array('azuread');
$caps = array('edit_users', 'list_users', 'promote_user', 'manage_options', 'pta_assignment_propose');
$_POST = array('nonce' => 'valid');
foreach (array($manager, $groups, new Azure_PTA_Sync_Engine()) as $service) {
    foreach (get_class_methods($service) as $method) {
        if (strpos($method, 'ajax_') === 0) {
            $t->equals(403, roster_ajax($service, $method), "Non-admin blocked from $method");
        }
    }
}
foreach (array('update_user', 'create_pta_role_assignment', 'delete_pta_role_assignment', 'get_pta_roles_org') as $method) {
    $result = $api->$method($request);
    $t->check(is_wp_error($result) && $result->get_error_data()['status'] === 403, "Non-admin blocked from REST $method");
}
foreach (array(
    array($manager, 'assign_user_to_role', array(8, 2, false, 1)),
    array($manager, 'remove_user_from_role', array(8, 2)),
    array($manager, 'replace_role_assignment', array(2, 8, 9)),
    array($manager, 'update_department_vp', array(4, 8)),
    array($manager, 'ensure_department_vp_role', array(4)),
    array($groups, 'create_group_mapping', array('role', 2, 'group')),
    array($groups, 'delete_group_mapping', array(1)),
    array('Azure_PTA_Database', 'seed_initial_data', array(true)),
) as list($service, $method, $args)) {
    $blocked = false;
    try {
        call_user_func_array(array($service, $method), $args);
    } catch (RuntimeException $e) {
        $blocked = $e->getMessage() === 'Administrator access required.';
    }
    $t->check($blocked, "Non-admin blocked from service $method");
}
$t->equals(array(), $manager->auto_assign_roles_from_job_title(8, 'President')['assigned'], 'SSO titles never assign roles');
$t->equals(array(), $wpdb->writes, 'No denied operations wrote data');
$t->equals(array(), WP_Shim::$http_calls, 'No denied operations reached the HTTP shim');

$roles = array('administrator');
$caps = array('manage_options');
$_POST = array();
$t->equals(403, roster_ajax($manager, 'ajax_assign_role'), 'Administrator still needs valid nonce');
$t->equals(array(), $manager->auto_assign_roles_from_job_title(8, 'President')['assigned'], 'Admin session does not auto-approve titles');
WP_Shim::on_request('oauth2', 200, array('access_token' => 'fixture'));
WP_Shim::on_request('/users?', 200, array('value' => array(array('mail' => 'private@example.test', 'jobTitle' => 'President'))));
$_POST = array('nonce' => 'valid');
$t->equals(200, roster_ajax($manager, 'ajax_import_roles_from_azure'), 'Administrator can import titles for review');
$t->equals('President', get_user_meta(8, 'azure_job_title', true), 'Import saves reference metadata');
$t->equals(array(), $wpdb->writes, 'Even a matching imported title cannot grant access');
$t->equals(1, did_action('pta_assignments_changed'), 'Import invalidates access');
$t->equals(array('ok' => true, 'id' => 1), $api->create_pta_role_assignment($request), 'Administrator can explicitly assign via REST');
$t->equals(7, $wpdb->tables['wp_pta_role_assignments'][0]['assigned_by'], 'Administrator recorded as approver');
$t->equals(2, did_action('pta_assignments_changed'), 'Assignment invalidates access');
$t->equals('private@example.test', $api->get_pta_roles_org($request)['users'][0]['email'], 'Administrator retains full roster');

$roles = array('azuread');
$caps = array('pta_directory_view');
$directory = $api->get_pta_roles_org($request);
$t->equals(array('name' => 'Board', 'vp_user' => array('display_name' => 'Morgan'), 'roles' => array(array(
    'name' => 'President', 'assignments' => array(array('user' => array('display_name' => 'Morgan'))), 'vacancy_count' => 0,
))), $directory['departments'][0], 'Officer REST roster contains only directory fields');
$_POST = array('pta_proposal' => 'Change duties', '_wpnonce' => 'pta_propose_duty');
$html = roster_page();
$t->check(str_contains($html, 'Morgan') && !preg_match('/private|Manage People|pta_proposal|<script/i', $html), 'Read-only directory omits private data, proposal form and admin controls');
$t->equals('', get_user_meta(7, '_pta_duty_proposal_1', true), 'Read-only viewer cannot submit proposals');
$caps = array('pta_assignment_propose');
$html = roster_page();
$t->check(!str_contains($html, 'Morgan') && str_contains($html, 'Proposal saved'), 'Proposal-only grant cannot read directory');
$t->equals('Change duties', get_user_meta(7, '_pta_duty_proposal_1', true), 'Proposal stored separately under signed-in user');
$t->equals(2, did_action('pta_assignments_changed'), 'Proposal never applies a change');

$roles = array('administrator');
$caps = array('manage_options');
$t->equals(array('ok' => true), $api->delete_pta_role_assignment($request), 'Administrator can remove assignment');
$t->equals(3, did_action('pta_assignments_changed'), 'Removal invalidates access');
$_POST = array('nonce' => 'valid', 'user_ids' => array(8), 'role_id' => 2, 'action_type' => 'replace');
$t->equals(200, roster_ajax($manager, 'ajax_bulk_change_role'), 'Bulk can reapprove a previous assignment');
$t->equals(4, did_action('pta_assignments_changed'), 'Bulk invalidates access');
$t->equals(1, count($wpdb->tables['wp_pta_role_assignments']), 'Reapproval respects unique user/role key');
$t->equals('active', $wpdb->tables['wp_pta_role_assignments'][0]['status'], 'Reapproval reactivates the assignment');
$manager->replace_role_assignment(2, 8, 8, true);
$t->equals(5, did_action('pta_assignments_changed'), 'Primary-only edit invalidates access');
$_POST = array('nonce' => 'valid', 'role_id' => 2, 'name' => 'Chair', 'department_id' => 4);
$t->equals(200, roster_ajax($manager, 'ajax_update_role'), 'Administrator can edit role definitions');
$t->equals(6, did_action('pta_assignments_changed'), 'Role definition edit invalidates access');

$wpdb->tables['wp_pta_o365_groups'] = array(array('id' => 3, 'group_id' => 'board', 'is_active' => 1));
$mapping_id = $groups->create_group_mapping('department', 4, 'board');
$t->equals(7, did_action('pta_assignments_changed'), 'Department group mapping invalidates access');
$groups->delete_group_mapping($mapping_id);
$t->equals(8, did_action('pta_assignments_changed'), 'Removing group mapping invalidates access');

$wpdb->next_ids['wp_pta_roles'] = 50;
$wpdb->next_ids['wp_pta_departments'] = 50;
$before = $wpdb->tables['wp_pta_role_assignments'];
$t->equals(200, roster_ajax($manager, 'ajax_reimport_default_tables'), 'Administrator can import CSV defaults');
$count = count($wpdb->tables['wp_pta_roles']);
$t->check($count > 1, 'Missing defaults are added');
$t->equals('Chair', $wpdb->tables['wp_pta_roles'][0]['name'], 'Custom role is preserved');
$t->equals($before, $wpdb->tables['wp_pta_role_assignments'], 'CSV defaults preserve assignment IDs');
$t->equals(200, roster_ajax($manager, 'ajax_reimport_default_tables'), 'CSV import can be repeated');
$t->equals($count, count($wpdb->tables['wp_pta_roles']), 'Repeated imports do not duplicate roles');
$t->equals(10, did_action('pta_assignments_changed'), 'Each CSV import invalidates access');
exit($t->finish() ? 1 : 0);
