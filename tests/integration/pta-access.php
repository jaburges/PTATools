<?php
// CLI entry point for run-pta-access.sh. Never bootstrap an existing installation.
if (PHP_SAPI !== 'cli' || getenv('WORDPRESS_DB_HOST') !== 'db'
    || getenv('WORDPRESS_DB_NAME') !== 'pta_fixture' || getcwd() !== '/usr/src/wordpress') {
    exit(1);
}

$step = $argv[1];
$checks = 0;
function expect_same($expected, $actual, string $message): void {
    global $step, $checks;
    ++$checks;
    if ($expected !== $actual) {
        throw new RuntimeException("$step: $message: expected " . json_encode($expected) . ', got ' . json_encode($actual));
    }
}

function caps(string $context, array $allow, array $deny): void {
    foreach ([$allow, $deny] as $index => $list) {
        foreach ($list as $cap) {
            expect_same($index === 0, current_user_can($cap), "$context: current_user_can($cap)");
        }
    }
}

function fixture_row(string $table, array $data): int {
    global $wpdb;
    $result = $wpdb->insert($wpdb->prefix . $table, $data);
    expect_same(1, $result, "Insert $table: $wpdb->last_error");
    return (int) $wpdb->insert_id;
}

function fixture_user(string $name, string $role): int {
    $id = wp_insert_user([
        'user_login' => $name, 'user_email' => "$name@example.invalid",
        'user_pass' => wp_generate_password(), 'role' => $role,
    ]);
    if (is_wp_error($id)) {
        throw new RuntimeException("$name: " . $id->get_error_message());
    }
    return $id;
}

function change_membership(int $department, int $user, string $operation): void {
    $key = "d$department";
    $_POST = $_REQUEST = [
        'operation' => $operation, 'member' => $user, 'source' => $key,
        '_wpnonce' => wp_create_nonce('pta_assignment_policy_'.$key),
        'revision' => md5(serialize(Azure_PTA_Access::policy())),
    ];
    $redirect = static function ($url) use ($key) {
        expect_same(true, str_contains($url, "source=$key&saved=1"), 'successful membership save');
        throw new LogicException('redirect completed');
    };
    add_filter('wp_redirect', $redirect);
    try {
        do_action('admin_post_pta_assignment_policy');
        throw new RuntimeException('Membership handler did not redirect');
    } catch (LogicException $e) {
        expect_same('redirect completed', $e->getMessage(), 'expected redirect');
    } finally {
        remove_filter('wp_redirect', $redirect);
        $_POST = $_REQUEST = [];
    }
}

define('DISABLE_WP_CRON', true);
define('WP_DISABLE_FATAL_ERROR_HANDLER', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('AUTOMATIC_UPDATER_DISABLED', true);
define('WP_ADMIN', true);
define('WP_INSTALLING', $step === 'install');
$_SERVER['HTTP_HOST'] = 'pta.example.invalid';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['PHP_SELF'] = $_SERVER['REQUEST_URI'] = '/wp-admin/index.php';
$GLOBALS['wp_filter']['pre_wp_mail'][0][] = ['function' => '__return_true', 'accepted_args' => 0];
$GLOBALS['wp_filter']['pre_http_request'][0][] = [
    'function' => static fn() => new WP_Error('offline', 'Offline fixture'), 'accepted_args' => 0,
];
// Exercise the upgrade as an already loaded Azure AD user, before init priority 10.
if ($step === 'upgrade' || str_starts_with($step, 'menu-')) {
    $login = $step === 'upgrade' ? 'editor' : ($step === 'menu-hidden' ? 'writer' : substr($step, 5));
    $GLOBALS['wp_filter']['determine_current_user'][99][] = [
        'function' => static fn() => (int) get_user_by('login', $login)->ID, 'accepted_args' => 0,
    ];
}
require 'wp-load.php';

if ($step === 'install') {
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $site = wp_install('Fixture', 'admin', 'admin@example.invalid', false, '', wp_generate_password());
    expect_same(1, (int) $site['user_id'], 'fresh WordPress admin');
    echo "WordPress $wp_version, PHP " . PHP_VERSION . ', ' . $wpdb->get_var('SELECT VERSION()') . "\n";
} elseif ($step === 'seed') {
    // The previous release already has the role, roster, and active plugin.
    // Do not activate the new plugin: that would bypass the upgrade under test.
    define('AZURE_PLUGIN_VERSION', '3.147.221');
    define('AZURE_PLUGIN_PATH', WP_PLUGIN_DIR . '/Azure Plugin/');
    require_once AZURE_PLUGIN_PATH . 'includes/class-logger.php';
    require_once AZURE_PLUGIN_PATH . 'includes/class-pta-database.php';
    require_once AZURE_PLUGIN_PATH . 'includes/class-newsletter-module.php';
    require_once AZURE_PLUGIN_PATH . 'includes/class-finance-role.php';
    Azure_PTA_Database::create_pta_tables();
    Azure_Newsletter_Module::create_tables();
    Azure_Finance_Role::ensure_role();
    // Existing sites get this column from the first administrator builder save.
    if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}azure_newsletters LIKE 'recipient_lists'")) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}azure_newsletters ADD COLUMN recipient_lists text");
    }

    $legacy = get_role('editor')->capabilities + ['manage_options' => true, 'access_pta_tools' => true];
    add_role('azuread', 'Azure AD User', $legacy);
    foreach (['editor', 'writer', 'vp', 'multi'] as $name) {
        $ids[$name] = fixture_user($name, 'azuread');
    }
    $ids['finance'] = fixture_user('finance', 'finance');
    (new WP_User($ids['multi']))->add_role('finance');
    (new WP_User(1))->add_role('azuread');
    wp_set_current_user($ids['editor']);
    caps('legacy role', ['edit_pages', 'manage_options', 'access_pta_tools'], []);
    $board = fixture_row('pta_departments', ['name' => 'Exec Board', 'slug' => 'board']);
    $comms = fixture_row('pta_departments', ['name' => 'Communications', 'slug' => 'comms']);
    $newsletter = fixture_row('pta_roles', ['name' => 'Newsletter', 'slug' => 'newsletter', 'department_id' => $comms]);
    $vp = fixture_row('pta_roles', [
        'name' => 'VP Communications', 'slug' => 'vp', 'department_id' => $board, 'vp_for_department_id' => $comms,
    ]);
    fixture_row('pta_role_assignments', ['role_id' => $vp, 'user_id' => $ids['vp']]);
    update_option('fixture_ids', compact('ids', 'newsletter', 'comms'));
    update_option('azure_plugin_settings', ['enable_pta' => true, 'enable_newsletter' => true, 'enable_home_screen' => true]);
    update_option('azure_plugin_db_version', AZURE_PLUGIN_VERSION);
    update_option('active_plugins', ['Azure Plugin/azure-plugin.php']);
} elseif ($step === 'upgrade') {
    ['ids' => $ids, 'newsletter' => $newsletter, 'comms' => $comms] = get_option('fixture_ids');
    expect_same(AZURE_PLUGIN_VERSION, get_option('azure_plugin_db_version'), 'upgrade completed on init');
    echo "Plugin 3.147.221 fixture upgraded to " . AZURE_PLUGIN_VERSION . "\n";
    expect_same($ids['editor'], get_current_user_id(), 'user loaded during migration');
    $editor_caps = get_role('editor')->capabilities;
    expect_same($editor_caps, get_role('azuread')->capabilities, 'Azure AD matches editor');
    $blanket = ['manage_options', 'access_pta_tools'];
    expect_same($editor_caps + array_fill_keys($blanket, true), get_option('pta_azuread_before_assignment_access'), 'rollback copy');
    $tasks = ['pta_workspace', 'pta_page_newsletter', 'pta_newsletter_draft'];
    $dispatch = ['pta_newsletter_send', 'pta_newsletter_templates'];
    caps('unassigned after migration', ['edit_pages', 'publish_posts', 'upload_files'], [...$blanket, ...$tasks, ...$dispatch]);

    wp_set_current_user($ids['vp']);
    // Directory comes from the board; notification drafts only from the led department.
    caps('VP', [...$tasks, ...$dispatch, 'pta_directory_view', 'pta_notifications_draft', 'pta_newsletter_audience'], $blanket);

    wp_set_current_user(1);
    caps('administrator plus Azure AD', ['manage_options', 'manage_pta_finance', ...$tasks, ...$dispatch], []);
    wp_set_current_user($ids['finance']);
    caps('finance', ['pta_workspace', 'manage_pta_finance', 'manage_woocommerce', 'pta_page_membership'], ['manage_options', ...$dispatch]);
    wp_set_current_user($ids['multi']);
    caps('pre-existing Azure AD plus finance', ['edit_pages', 'manage_pta_finance', 'pta_workspace'], [...$blanket, ...$dispatch]);

    wp_set_current_user(1);
    change_membership($comms, $ids['writer'], 'join');
    expect_same(true, user_can($ids['writer'], 'pta_newsletter_draft'), 'direct department grant');
    change_membership($comms, $ids['writer'], 'leave');
    expect_same(false, user_can($ids['writer'], 'pta_newsletter_draft'), 'direct department removal');
    change_membership($comms, $ids['writer'], 'join');
    $policy = get_option(Azure_PTA_Access::OPTION);
    wp_set_current_user($ids['writer']);
    caps('department member', $tasks, [...$blanket, ...$dispatch, 'pta_newsletter_audience']);
    $draft = [
        'name' => 'Fixture', 'subject' => 'Fixture', 'content_html' => '<p>Test</p>', 'content_json' => '{}',
        'from_name' => 'Fixture', 'from_email' => 'writer@example.invalid', 'recipient_lists' => '["fixture"]', 'status' => 'draft',
    ];
    $id = Azure_Newsletter_Draft_Store::save_builder(0, $draft);
    expect_same(true, is_int($id) && $id > 0, 'create draft: ' . json_encode($id));
    $draft['subject'] = 'Edited';
    expect_same($id, Azure_Newsletter_Draft_Store::save_builder($id, $draft), 'edit draft');
    $revision = Azure_Newsletter_Draft_Store::revision(Azure_Newsletter_Draft_Store::get($id));
    $schedule = static fn() => Azure_Newsletter_Draft_Store::schedule_reviewed($id, $revision, '2099-01-01 12:00:00');
    $denied = $schedule();
    expect_same('newsletter_forbidden', is_wp_error($denied) ? $denied->get_error_code() : $denied, 'draft-only scheduling');

    $manager = Azure_PTA_Manager::get_instance();
    wp_set_current_user(1);
    $manager->assign_user_to_role($ids['writer'], $newsletter);
    wp_set_current_user($ids['writer']);
    caps('newsletter position', [...$tasks, ...$dispatch], [...$blanket, 'pta_newsletter_audience']);
    // A policy edit must take effect even if sources were cached earlier in the request.
    $restricted = $policy;
    $restricted["r$newsletter"]['tasks'] = array_values(array_diff($policy["r$newsletter"]['tasks'], ['pta_newsletter_send']));
    wp_set_current_user(1);
    update_option(Azure_PTA_Access::OPTION, $restricted);
    wp_set_current_user($ids['writer']);
    caps('position retained, dispatch removed', [...$tasks, 'pta_newsletter_templates'], ['pta_newsletter_send']);
    $denied = $schedule();
    expect_same('newsletter_forbidden', is_wp_error($denied) ? $denied->get_error_code() : $denied, 'dispatch removed by policy');
    wp_set_current_user(1);
    update_option(Azure_PTA_Access::OPTION, $policy);
    wp_set_current_user($ids['writer']);
    caps('policy restored', $dispatch, $blanket);
    wp_set_current_user(1);
    $manager->remove_user_from_role($ids['writer'], $newsletter);
    wp_set_current_user($ids['writer']);
    caps('removed position, still in department', $tasks, $dispatch);
    $denied = $schedule();
    expect_same('newsletter_forbidden', is_wp_error($denied) ? $denied->get_error_code() : $denied, 'revoked dispatch');
    expect_same('draft', Azure_Newsletter_Draft_Store::get($id)['status'], 'denial leaves draft unchanged');
    wp_set_current_user(1);
    $manager->assign_user_to_role($ids['writer'], $newsletter);
    expect_same(true, user_can($ids['writer'], 'pta_newsletter_send'), 'reactivated inactive assignment');
    $manager->remove_user_from_role($ids['writer'], $newsletter);
    expect_same(false, user_can($ids['writer'], 'pta_newsletter_send'), 'second removal');

    $manager->assign_user_to_role($ids['multi'], $newsletter);
    wp_set_current_user($ids['multi']);
    caps('two WP roles plus position', ['edit_pages', 'manage_pta_finance', ...$tasks, ...$dispatch], $blanket);
    $scheduled = $schedule();
    expect_same('scheduled', is_wp_error($scheduled) ? $scheduled->get_error_message() : $scheduled['status'], 'approved dispatch');
    wp_set_current_user(1);
    $manager->remove_user_from_role($ids['multi'], $newsletter);
    wp_set_current_user($ids['multi']);
    caps('two WP roles after removal', ['edit_pages', 'manage_pta_finance', 'pta_workspace'], [...$blanket, ...$dispatch, 'pta_newsletter_draft']);
    expect_same(['azuread' => true, 'finance' => true], wp_get_current_user()->caps, 'no assignment grants persisted');
    // The next request exercises a patch upgrade with an existing customized
    // policy and the original rollback snapshot, as on an upgraded site.
    update_option('fixture_access_policy', get_option(Azure_PTA_Access::OPTION));
    update_option('azure_plugin_db_version', '3.148.0');
} elseif (str_starts_with($step, 'menu-')) {
    if ($step === 'menu-editor') {
        expect_same(AZURE_PLUGIN_VERSION, get_option('azure_plugin_db_version'), 'patch upgrade applied');
        expect_same(get_option('fixture_access_policy'), get_option(Azure_PTA_Access::OPTION), 'policy preserved on patch upgrade');
        expect_same(true, get_option('pta_azuread_before_assignment_access')['manage_options'], 'original rollback snapshot preserved');
    }
    // Load WordPress's own menu construction and pruning in a fresh request per user.
    require_once ABSPATH . 'wp-admin/includes/admin.php';
    $hidden = $step === 'menu-hidden';
    if ($hidden) {
        $policy = Azure_PTA_Access::policy();
        $policy['d'.get_option('fixture_ids')['comms']]['hidden'] = ['azure-plugin-newsletter'];
        update_option(Azure_PTA_Access::OPTION, $policy);
        caps('hide link only', ['pta_newsletter_draft','pta_page_newsletter'], ['pta_newsletter_send']);
    }
    if ($login !== 'editor') {
        $pagenow = 'admin.php';
        $plugin_page = $_GET['page'] = $hidden ? 'azure-plugin-newsletter' : 'azure-plugin';
    }
    require ABSPATH . 'wp-admin/menu.php';
    if ($hidden) {
        expect_same(true, user_can_access_admin_page(), 'hidden link still resolves before rendering');
    }
    // The CLI fixture has no admin-header script loader. Exercise the
    // registered menu preference callback without unrelated widget hooks.
    $menus = Azure_Admin_Menu_Customizer::get_instance();
    expect_same(1, has_action('admin_head', [$menus,'apply_hidden_items']), 'visibility runs at render time');
    $menus->apply_hidden_items();
    $workspace = $login !== 'editor';
    expect_same($workspace, in_array('azure-plugin', array_column($menu, 2), true), 'PTA Tools menu');
    $pagenow = 'admin.php';
    $plugin_page = $_GET['page'] = 'azure-plugin';
    expect_same($workspace, user_can_access_admin_page(), 'dashboard route');
    $links = [
        'azure-plugin-newsletter' => !$hidden && in_array($login, ['writer', 'admin'], true),
        'azure-plugin-membership' => in_array($login, ['finance', 'admin'], true),
        'azure-plugin-access' => $login === 'admin',
        'azure-plugin-settings' => $login === 'admin',
    ];
    ob_start();
    if ($workspace) {
        do_action(get_plugin_page_hookname('azure-plugin', ''));
    }
    $html = ob_get_clean();
    foreach ($links as $slug => $visible) {
        expect_same($visible, in_array($slug, array_column($submenu['azure-plugin'] ?? [], 2), true), "submenu $slug");
        expect_same($visible, str_contains($html, "admin.php?page=$slug\""), "dashboard link $slug");
        $plugin_page = $_GET['page'] = $slug;
        $parent_file = '';
        if (!$hidden || $slug !== 'azure-plugin-newsletter') {
            expect_same($visible, user_can_access_admin_page(), "route $slug");
        }
        if ($login === 'admin' && $slug === 'azure-plugin-access') {
            ob_start();
            do_action(get_plugin_page_hookname($slug, 'azure-plugin'));
            $policy_page = ob_get_clean();
            expect_same(true, str_contains($policy_page, 'Automatic access from PTA Roles'), 'render assignment controls');
            expect_same(true, str_contains($policy_page, 'VP Communications'), 'show actual positions');
            expect_same(true, str_contains($policy_page, 'pta_assignment_policy'), 'render policy form');
        }
    }
    foreach (['azure-plugin-organization', 'azure-plugin-system-menu', 'azure-plugin-sso','azure-plugin-pta-role-editor'] as $slug) {
        $plugin_page = $_GET['page'] = $slug;
        $parent_file = '';
        expect_same($login === 'admin', user_can_access_admin_page(), "hidden setup route $slug");
    }
    if ($login === 'admin') {
        $admin = Azure_Admin::get_instance();
        expect_same(10, has_action('wp_ajax_azure_calendar_embed_preview', [$admin,'ajax_calendar_get_events']), 'dedicated preview handler');
        expect_same(false, has_action('wp_ajax_azure_calendar_get_events', [$admin,'ajax_calendar_get_events']), 'no duplicate Graph action');
        Azure_Settings::update_settings(['email_hve_username'=>'legacy','use_common_credentials'=>true]);
        $_GET = ['page'=>'azure-plugin-emails', 'tab'=>'settings'];
        $_POST = [
            '_wpnonce'=>wp_create_nonce('azure_plugin_settings'), 'azure_plugin_submit'=>'Save',
            'email_auth_method'=>'acs', 'email_acs_override_wp_mail'=>'on', 'email_acs_display_name'=>'Fixture',
        ];
        $admin->admin_init();
        expect_same('Fixture', Azure_Settings::get_setting('email_acs_display_name'), 'email settings saved from plural route');
        expect_same(true, Azure_Settings::get_setting('email_acs_override_wp_mail'), 'ACS mail preference saved');
        expect_same('legacy', Azure_Settings::get_setting('email_hve_username'), 'untouched legacy mail settings');
        expect_same(true, Azure_Settings::is_module_enabled('pta'), 'email save preserves unrelated settings');
        unset($_POST['email_acs_override_wp_mail']);
        $admin->admin_init();
        expect_same(false, Azure_Settings::get_setting('email_acs_override_wp_mail'), 'ACS mail preference can be cleared');
    }
} else {
    throw new InvalidArgumentException("Unknown step: $step");
}
echo "PASS $step ($checks checks)\n";
touch("/tmp/passed-$step");
