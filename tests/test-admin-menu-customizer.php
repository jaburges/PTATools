<?php
/**
 * Per-role admin menu visibility.
 *
 * Run: php tests/test-admin-menu-customizer.php
 */

require_once __DIR__ . '/wp-shim.php';

if (!defined('AZURE_PLUGIN_PATH')) {
    define('AZURE_PLUGIN_PATH', dirname(__DIR__) . '/Azure Plugin/');
}

require_once dirname(__DIR__) . '/Azure Plugin/includes/class-admin-menu-customizer.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-pta-access.php';

$t = new TestRunner('Admin menu customizer');

$menu = array(
    array('Dashboard', 'read', 'index.php', '', 'menu-top', 'menu-dashboard', 'dashicons-dashboard'),
    array('', 'read', 'separator1', '', 'wp-menu-separator'),
    array('Posts <span class="update-plugins">3</span>', 'edit_posts', 'edit.php', '', 'menu-top', 'menu-posts', 'dashicons-admin-post'),
    array('PTA Tools', 'pta_workspace', 'azure-plugin', '', 'menu-top', 'toplevel_page_azure-plugin', 'dashicons-admin-plugins'),
);
$submenu = array(
    'edit.php' => array(
        array('All Posts', 'edit_posts', 'edit.php'),
        array('Add New', 'edit_posts', 'post-new.php'),
    ),
    'azure-plugin' => array(
        array('Dashboard', 'manage_options', 'azure-plugin'),
        array('Scheduling', 'access_pta_tools', 'azure-menu-heading-scheduling'),
        array('Calendar', 'pta_page_calendar', 'azure-plugin-calendar'),
        array('System', 'manage_options', 'azure-plugin-system'),
        array('Access', 'manage_options', 'azure-plugin-access'),
    ),
);

$catalog = Azure_Admin_Menu_Customizer::catalog_from_globals($menu, $submenu);
$ids = Azure_Admin_Menu_Customizer::catalog_ids($catalog);
$labels = array_map(function ($n) { return $n['label']; }, $catalog);

$t->check(!in_array('separator1', $ids, true), 'separators are omitted from the catalog');
$t->check(in_array('index.php', $ids, true), 'Dashboard is in the catalog');
$t->check(in_array('edit.php', $ids, true), 'Posts is in the catalog');
$t->check(in_array('edit.php::post-new.php', $ids, true), 'submenu IDs use parent::child');
$t->check(in_array('azure-plugin::azure-plugin-system', $ids, true), 'System is a PTA Tools child');
$t->check(!in_array('azure-plugin::azure-menu-heading-scheduling', $ids, true), 'section labels are not links');
$t->check(in_array('Posts 3', $labels, true) || in_array('Posts', $labels, true), 'Posts label is cleaned of HTML');
$t->check(strpos(implode(' ', $labels), '<span') === false, 'catalog labels have no HTML tags');

$t->equals(
    array(),
    Azure_Admin_Menu_Customizer::hidden_for_roles(array('azuread'), array(), false),
    'no stored hides means the role sees everything'
);

$stored = array(
    'azuread' => array('hidden' => array('edit.php', 'azure-plugin::azure-plugin-system')),
    'editor' => array('hidden' => array('edit.php')),
    'administrator' => array('hidden' => array('edit.php', 'azure-plugin', 'azure-plugin::azure-plugin-system')),
);

$t->equals(
    array('edit.php', 'azure-plugin::azure-plugin-system'),
    Azure_Admin_Menu_Customizer::hidden_for_roles(array('azuread'), $stored, false),
    'azuread hides every item stored for that role'
);

$t->equals(
    array('edit.php'),
    Azure_Admin_Menu_Customizer::hidden_for_roles(array('azuread', 'editor'), $stored, false),
    'multi-role users hide only items every role has unchecked'
);

$admin_hidden = Azure_Admin_Menu_Customizer::hidden_for_roles(array('administrator'), $stored, true);
$t->check(!in_array('azure-plugin', $admin_hidden, true), 'administrator cannot hide PTA Tools');
$t->check(!in_array('azure-plugin::azure-plugin-system', $admin_hidden, true), 'administrator cannot hide System');
$t->check(in_array('edit.php', $admin_hidden, true), 'administrator can still hide Posts');

$sanitized = Azure_Admin_Menu_Customizer::sanitize_hidden(
    array('edit.php', 'not-a-menu', 'azure-plugin', 'azure-plugin::azure-plugin-system'),
    $ids,
    'administrator'
);
$t->check(in_array('edit.php', $sanitized, true), 'known menu IDs are kept');
$t->check(!in_array('not-a-menu', $sanitized, true), 'unknown IDs are dropped');
$t->check(!in_array('azure-plugin', $sanitized, true), 'locked PTA Tools cannot be saved hidden for administrator');
$t->check(!in_array('azure-plugin::azure-plugin-system', $sanitized, true), 'locked System cannot be saved hidden for administrator');

$azuread_saved = Azure_Admin_Menu_Customizer::sanitize_hidden(
    array('azure-plugin::azure-plugin-system'),
    $ids,
    'azuread'
);
$t->equals(
    array('azure-plugin::azure-plugin-system'),
    $azuread_saved,
    'non-admin roles may hide System in their own menu'
);

// Save round trip. admin_menu never fires on admin-ajax.php, so the save
// request runs with no catalog snapshot.
class AMC_Json_Exit extends Exception {
    public $success;
    public $data;
    public function __construct($success, $data) {
        parent::__construct('json');
        $this->success = $success;
        $this->data = $data;
    }
}
function check_ajax_referer($action, $arg) { return true; }
function current_user_can($cap) { return !in_array($cap, $GLOBALS['amc_denied'] ?? array(), true); }
function map_meta_cap($cap, $id) { return array($cap === 'customize' ? 'edit_theme_options' : $cap); }
class AMC_Role {
    public $capabilities;
    public function __construct(...$caps) { $this->capabilities = array_fill_keys($caps, true); }
    public function has_cap($cap) { return !empty($this->capabilities[$cap]); }
    public function add_cap($cap) { $this->capabilities[$cap] = true; }
}
$GLOBALS['amc_roles'] = array(
    'administrator' => new AMC_Role('read', 'edit_posts', 'manage_options'),
    'editor' => new AMC_Role('read', 'edit_posts'),
    'azuread' => new AMC_Role('read', 'pta_calendar_view'),
    'designer' => new AMC_Role('edit_theme_options'),
);
function get_role($role) { return $GLOBALS['amc_roles'][$role] ?? null; }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function wp_unslash($value) { return $value; }
function translate_user_role($name) { return $name; }
function wp_roles() {
    return (object) array('roles' => array(
        'administrator' => array('name' => 'Administrator'),
        'editor' => array('name' => 'Editor'),
        'azuread' => array('name' => 'Azure AD User'),
    ));
}
function wp_send_json_success($data = null) { throw new AMC_Json_Exit(true, $data); }
function wp_send_json_error($data = null) { throw new AMC_Json_Exit(false, $data); }

function amc_save($role, array $hidden, $editable = null) {
    $_POST = array('nonce' => 'n', 'role' => $role, 'hidden' => $hidden);
    if ($editable !== null) {
        $_POST['editable'] = json_encode($editable);
        $_POST['hidden'] = json_encode($hidden);
    }
    try {
        Azure_Admin_Menu_Customizer::get_instance()->ajax_save();
    } catch (AMC_Json_Exit $e) {
        return $e;
    }
    return null;
}

WP_Shim::$options = array();
Azure_Admin_Menu_Customizer::$catalog = $catalog;
$caps = Azure_Admin_Menu_Customizer::remember_catalog_ids($catalog);
Azure_Admin_Menu_Customizer::$catalog = null;
$C = 'Azure_Admin_Menu_Customizer';
$calendar = 'azure-plugin::azure-plugin-calendar';
$access = 'azure-plugin::azure-plugin-access';
$t->equals('pta_page_calendar', $caps[$calendar], 'registered child capability survives the snapshot');
$t->equals(array('index.php', 'azure-plugin', $calendar), $C::eligible_ids_for_role('azuread', $caps), 'derived page access lists only the eligible links');
$t->equals(array('index.php', 'edit.php', 'edit.php::edit.php', 'edit.php::post-new.php'), $C::eligible_ids_for_role('editor', $caps), 'native menu checks use the selected role, not the admin');
$t->equals(array(), $C::eligible_ids_for_role('unknown', $caps), 'no grants means no choices');

$res = amc_save('editor', array('edit.php', 'edit.php::post-new.php', 'not-a-menu'));
$t->check($res !== null && $res->success, 'save succeeds without a catalog snapshot in the request');
$t->equals(array('edit.php', 'edit.php::post-new.php'), $res->data['hidden'], 'save echoes the hidden items it kept');
$stored_after = Azure_Admin_Menu_Customizer::stored();
$t->equals(array('edit.php', 'edit.php::post-new.php'), $stored_after['editor']['hidden'] ?? null, 'saved hides are what the editor loads back for the role');
$t->check(!isset($stored_after['azuread']), 'saving one role leaves other roles untouched');

amc_save('azuread', array('azure-plugin::azure-plugin-calendar'));
$stored_after = Azure_Admin_Menu_Customizer::stored();
$t->equals(array('edit.php', 'edit.php::post-new.php'), $stored_after['editor']['hidden'], 'saving a second role keeps the first');
$t->equals(array('azure-plugin::azure-plugin-calendar'), $stored_after['azuread']['hidden'], 'second role is saved under its own slug');

$admin_res = amc_save('administrator', array('edit.php', 'azure-plugin', $access));
$t->equals(array('edit.php'), $admin_res->data['hidden'], 'save still strips locked items for administrator');
$t->check(get_role('administrator')->has_cap($C::CAP), 'administrator receives the PTA Tools capability');
$t->check(!get_role('azuread')->has_cap($C::CAP), 'initializing the editor does not grant Azure AD users access');

$res = amc_save('editor', array('edit.php', $calendar), array('edit.php', $calendar));
$t->equals(array('edit.php', 'edit.php::post-new.php'), $res->data['hidden'], 'disabled children retain their choices and ungranted IDs cannot be added');
$res = amc_save('editor', array('edit.php'));
$t->equals(array('edit.php', 'edit.php::post-new.php'), $res->data['hidden'], 'legacy saves omitting disabled children retain hidden selections');
unset(get_role('azuread')->capabilities['pta_calendar_view']);
$res = amc_save('azuread', array('index.php'), $ids);
$t->equals(array('index.php', $calendar), $res->data['hidden'], 'a capability lost since rendering preserves the filtered choice');
get_role('azuread')->add_cap('pta_calendar_view');
$res = amc_save('azuread', array(), array('index.php'));
$t->equals(array($calendar), $res->data['hidden'], 'a newly granted link outside the rendered selection is retained');

$hides = array('azuread' => array('hidden' => array($calendar)), 'editor' => array('hidden' => array('edit.php::post-new.php')));
$roles = array('azuread', 'editor');
$t->equals(array($calendar, 'edit.php::post-new.php'), $C::hidden_for_roles($roles, $hides, false, $catalog, 17), 'a role lacking the registered capability has no show vote');

// Exercise the actual access resolver with a single department membership.
$wpdb = new class extends Fake_WPDB {
    public function get_col($sql) { return array(); }
};
$wpdb->tables['wp_pta_departments'] = array(array('id' => 1, 'name' => 'Events', 'created_at' => '2026-01-01'));
WP_Shim::$settings['enable_pta'] = true;
WP_Shim::$settings['enable_calendar'] = true;
WP_Shim::$options[Azure_PTA_Access::OPTION]['d1'] = array(
    'created' => '2026-01-01', 'tasks' => array('pta_calendar_view'), 'members' => array(17), 'hidden' => array(),
);
Azure_PTA_Access::flush();
$t->equals(array('edit.php::post-new.php'), $C::hidden_for_roles($roles, $hides, false, $catalog, 17), 'a contributing PTA source can show a link hidden by a WP role');
$t->equals(array(), $C::hidden_for_roles(array('azuread'), array('azuread' => array('hidden' => array('azure-plugin'))), false, $catalog, 17), 'a PTA-visible link keeps its container when the WP role hides the parent');
$t->equals(array($calendar, 'edit.php::post-new.php'), $C::hidden_for_roles($roles, $hides, false, $catalog, 18), 'a different user does not inherit department preferences');
WP_Shim::$options[Azure_PTA_Access::OPTION]['d1']['hidden'] = array('azure-plugin-calendar');
Azure_PTA_Access::flush();
$t->equals(array($calendar), $C::hidden_for_roles(array('editor'), array(), false, $catalog, 17), 'PTA-only access respects an all-hidden PTA preference');
$t->equals(array(), $C::hidden_for_roles($roles, array(), false, $catalog, 17), 'a granting WP role can show the link despite a PTA hide');
get_role('editor')->add_cap('pta_calendar_view');
$t->equals(array('edit.php::post-new.php'), $C::hidden_for_roles($roles, $hides, false, $catalog, 17), 'another granting WP role gets a show vote');
$hides['editor']['hidden'] = array('azure-plugin');
$t->equals(array($calendar), $C::hidden_for_roles($roles, $hides, false, $catalog, 17), 'a role hiding the parent cannot opt its children back in');
$GLOBALS['amc_denied'] = array('pta_page_calendar');
$t->equals(array(), $C::hidden_for_roles($roles, $hides, false, $catalog, 17), 'WP handles denied pages without any menu preference overriding it');
$GLOBALS['amc_denied'] = array();
$t->equals(array(), $C::hidden_for_roles(array('administrator'), array('administrator' => array('hidden' => array($access))), true, $catalog, 17), 'stored data cannot hide the new administrator access editor');

$tab = file_get_contents(dirname(__DIR__) . '/Azure Plugin/admin/system-menu-tab.php');
$t->check(strpos($tab, 'remember_catalog_ids(') !== false, 'Admin Menu tab records the IDs it renders');

$t->equals('access_pta_tools', Azure_Admin_Menu_Customizer::CAP, 'the legacy PTA Tools capability remains stable');
$php = file_get_contents(AZURE_PLUGIN_PATH . 'includes/class-admin.php');
$t->check(strpos($php, 'Azure_PTA_Access::WORKSPACE') !== false, 'PTA Tools uses the derived workspace capability');
$t->check(strpos($php, "'Dashboard'") !== false, 'Dashboard submenu is registered');
$system = file_get_contents(AZURE_PLUGIN_PATH . 'admin/system-page.php');
$t->check(strpos($system, 'tab=menu') !== false, 'System has an Admin Menu tab');

// ─── Stable IDs for page-dependent submenu links ────────────────────

$t->equals('customize.php', $C::normalize_slug('customize.php?return=%2Fwp-admin%2Fedit.php'), 'Customize drops the per-page return= argument');
$t->equals('customize.php', $C::normalize_slug('customize.php?return=%2Fwp-admin%2Fadmin.php%3Fpage%3Dazure-plugin-system'), 'so it is the same ID on every page');
$t->equals('customize.php?autofocus%5Bcontrol%5D=header_image', $C::normalize_slug('customize.php?return=%2Fwp-admin%2F&#038;autofocus%5Bcontrol%5D=header_image'), 'other arguments are kept and HTML-encoded ampersands decoded');
$t->equals('edit.php?post_type=product', $C::normalize_slug('edit.php?post_type=product'), 'ordinary slugs are unchanged');
$t->equals('azure-plugin-system', $C::normalize_slug('azure-plugin-system'), 'slugs without a query are unchanged');

$theme_catalog = $C::catalog_from_globals(
    array(array('Appearance', 'switch_themes', 'themes.php', '', 'menu-top')),
    array('themes.php' => array(
        array('Themes', 'switch_themes', 'themes.php'),
        array('Customize', 'customize', 'customize.php?return=%2Fwp-admin%2Fedit.php'),
    ))
);
$t->equals(array('themes.php', 'themes.php::themes.php', 'themes.php::customize.php'), $C::catalog_ids($theme_catalog), 'the catalog uses the stable Customize ID');
$t->equals(array('themes.php', 'themes.php::customize.php'), $C::eligible_ids_for_role('designer', $C::remember_catalog_ids($theme_catalog)), 'a native child can keep its parent container without granting the parent page');
$t->equals(array($calendar), amc_save('azuread', array())->data['hidden'], 'a missing plugin cannot erase saved choices');

$GLOBALS['submenu'] = array('themes.php' => array(
    array('Themes', 'switch_themes', 'themes.php'),
    array('Customize', 'customize', 'customize.php?return=%2Fwp-admin%2Fusers.php'),
));
$t->equals(array('customize.php', 'customize.php?return=%2Fwp-admin%2Fusers.php'), $C::raw_submenu_slugs('themes.php', 'customize.php'), 'hiding Customize finds its link on any page');
$t->equals(array('themes.php'), $C::raw_submenu_slugs('themes.php', 'themes.php'), 'other links are matched exactly');
unset($GLOBALS['submenu']);

$js = file_get_contents(dirname(__DIR__) . '/Azure Plugin/js/admin-menu-editor.js');
$t->check(strpos($js, "data('ownVisible'") !== false, 'the editor remembers each child\'s own state while its parent is unticked');

$t->check(strpos($js, '.azure-ame-check:enabled') !== false, 'only enabled checkboxes are submitted for editing');

exit($t->finish() === 0 ? 0 : 1);
