<?php
/**
 * Combined Emails Module Page
 * Tabs: Email Logs | Sending | Messages | Settings
 *
 * v3.123: added the Sending tab (per-service routing table editor)
 * and moved it ahead of Settings since it's the new primary
 * configuration surface. Settings remains for module toggle,
 * credentials, and queue display.
 */
if (!defined('ABSPATH')) {
    exit;
}

$admin = current_user_can('manage_options');
$valid_tabs = array('logs', 'sending', 'messages', 'settings');
$active_tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : '';
if (!in_array($active_tab, $valid_tabs, true)) {
    $active_tab = 'messages';
}
if (!$admin && ($active_tab !== 'messages' || !current_user_can('pta_message_templates'))) {
    wp_die(esc_html__('Permission denied.', 'azure-plugin'), 403);
}

$GLOBALS['azure_tab_mode'] = true;
?>
<div class="wrap">
    <h1><span class="dashicons dashicons-email-alt"></span> <?php _e('Emails', 'azure-plugin'); ?></h1>

    <nav class="azure-tabs-nav">
        <?php if ($admin): ?>
        <a href="<?php echo esc_url(admin_url('admin.php?page=azure-plugin-emails&tab=logs')); ?>"
           class="azure-tab-link <?php echo $active_tab === 'logs' ? 'active' : ''; ?>">
            <span class="dashicons dashicons-list-view"></span> Email Logs
        </a>
        <a href="<?php echo esc_url(admin_url('admin.php?page=azure-plugin-emails&tab=sending')); ?>"
           class="azure-tab-link <?php echo $active_tab === 'sending' ? 'active' : ''; ?>">
            <span class="dashicons dashicons-randomize"></span> Sending
        </a>
        <?php endif; ?>
        <a href="<?php echo esc_url(admin_url('admin.php?page=azure-plugin-emails&tab=messages')); ?>"
           class="azure-tab-link <?php echo $active_tab === 'messages' ? 'active' : ''; ?>">
            <span class="dashicons dashicons-edit"></span> <?php esc_html_e('Messages', 'azure-plugin'); ?>
        </a>
        <?php if ($admin): ?>
        <a href="<?php echo esc_url(admin_url('admin.php?page=azure-plugin-emails&tab=settings')); ?>"
           class="azure-tab-link <?php echo $active_tab === 'settings' ? 'active' : ''; ?>">
            <span class="dashicons dashicons-admin-generic"></span> Settings
        </a>
        <?php endif; ?>
    </nav>

    <?php
    switch ($active_tab) {
        case 'logs':
            include AZURE_PLUGIN_PATH . 'admin/email-logs-page.php';
            break;
        case 'sending':
            include AZURE_PLUGIN_PATH . 'admin/email-sending-page.php';
            break;
        case 'messages':
            include AZURE_PLUGIN_PATH . 'admin/email-messages-page.php';
            break;
        case 'settings':
            include AZURE_PLUGIN_PATH . 'admin/email-page.php';
            break;
    }
    ?>
</div>
<?php unset($GLOBALS['azure_tab_mode']); ?>
