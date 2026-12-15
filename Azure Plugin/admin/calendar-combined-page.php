<?php
/**
 * The navigation and the dispatcher share one list of authorized tasks.
 */
if (!defined('ABSPATH')) {
    exit;
}

$requested = sanitize_key(wp_unslash($_GET['tab'] ?? ''));
if ($requested === 'volunteer') {
    $url = admin_url('admin.php?page=azure-plugin-volunteer');
    if (isset($_GET['edit_sheet'])) {
        $url = add_query_arg('edit_sheet', absint($_GET['edit_sheet']), $url);
    }
    wp_safe_redirect($url);
    exit;
}

// Keep old Calendar links usable, subject to the destination's permission.
if ($requested === 'config' || $requested === 'sync' || ($requested === '' && ($_GET['auth'] ?? '') === 'success')) {
    $requested = 'settings';
} elseif ($requested === 'series' && !empty($_GET['new'])) {
    $requested = 'new-series';
}

$is_admin = current_user_can('manage_options');
$tabs = array();
if ($is_admin || current_user_can('pta_calendar_view')) {
    $tabs['upcoming'] = array('clock', __('Upcoming Events', 'azure-plugin'));
    $tabs['printed'] = array('printer', __('Printed Calendars', 'azure-plugin'));
}
if ($is_admin || current_user_can('pta_calendar_embed')) {
    $tabs['embed'] = array('calendar-alt', __('Embed', 'azure-plugin'));
}
if (class_exists('Azure_Calendar_Series_Roles') && Azure_Calendar_Series_Roles::can_create()) {
    $tabs['new-series'] = array('plus-alt', __('New Series', 'azure-plugin'));
    if (Azure_Calendar_Series_Roles::can_manage()) {
        $tabs['series'] = array('backup', __('Manage Series', 'azure-plugin'));
    }
}
if ($is_admin) {
    $tabs['settings'] = array('admin-generic', __('Settings', 'azure-plugin'));
}
$active_tab = $requested !== '' ? $requested : key($tabs);
if (!$tabs || !isset($tabs[$active_tab])) {
    wp_die(esc_html__('You do not have permission to open this calendar task.', 'azure-plugin'), 403);
}

$GLOBALS['azure_tab_mode'] = true;
?>
<div class="wrap">
    <h1><span class="dashicons dashicons-calendar-alt"></span> <?php _e('Calendar', 'azure-plugin'); ?></h1>

    <nav class="azure-tabs-nav">
        <?php foreach ($tabs as $slug => list($icon, $label)): ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=azure-plugin-calendar&tab=' . $slug)); ?>"
               class="azure-tab-link <?php echo $active_tab === $slug ? 'active' : ''; ?>">
                <span class="dashicons dashicons-<?php echo esc_attr($icon); ?>"></span> <?php echo esc_html($label); ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <?php
    switch ($active_tab) {
        case 'settings':
            include AZURE_PLUGIN_PATH . 'admin/calendar-settings-page.php';
            break;
        case 'new-series':
        case 'series':
            $is_new_series = $active_tab === 'new-series';
            include AZURE_PLUGIN_PATH . 'admin/calendar-series-page.php';
            break;
        case 'upcoming':
            if (shortcode_exists('up-next')) {
                echo do_shortcode('[up-next show-location="true"]');
            } else {
                echo '<p>' . esc_html__('Upcoming events are unavailable. Please contact an administrator.', 'azure-plugin') . '</p>';
            }
            break;
        case 'printed':
            include AZURE_PLUGIN_PATH . 'admin/calendar-printed-page.php';
            break;
        case 'embed':
            include AZURE_PLUGIN_PATH . 'admin/calendar-page.php';
            break;
    }
    ?>
</div>
<?php unset($GLOBALS['azure_tab_mode']); ?>
