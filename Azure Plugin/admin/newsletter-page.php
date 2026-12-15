<?php
/**
 * Newsletter Module Main Page
 */

if (!defined('ABSPATH')) {
    exit;
}

$admin = current_user_can('manage_options');
$can_draft = $admin || current_user_can('pta_newsletter_draft');
$can_send = $admin || current_user_can('pta_newsletter_send');
$can_templates = $admin || current_user_can('pta_newsletter_templates');
$can_audience = $admin || current_user_can('pta_newsletter_audience');
$valid_tabs = array_merge(
    $can_draft || $can_send ? array('campaigns') : array(),
    $can_templates ? array('templates') : array(),
    $can_audience ? array('lists', 'unsubscribed') : array(),
    $can_send ? array('queue') : array(),
    $can_templates ? array('statistics') : array(),
    $admin ? array('settings') : array()
);
$current_tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : ($valid_tabs[0] ?? '');
$editor = ($_GET['action'] ?? '') === 'new';
$template_editor = !empty($_GET['save_as_template']) || (int) ($_GET['edit_template'] ?? 0) > 0;
if (!in_array($current_tab, $valid_tabs, true)
    || ($editor && ($template_editor ? !$can_templates : !$can_draft))
    || ($editor && !empty($_GET['id']) && !$can_draft)) {
    wp_die(esc_html__('Permission denied.', 'azure-plugin'), 403);
}
$settings = Azure_Settings::get_all_settings();
?>

<div class="wrap azure-newsletter-wrap">
    <h1>
        <span class="dashicons dashicons-email-alt" style="font-size: 30px; width: 30px; height: 30px; margin-right: 10px;"></span>
        <?php _e('Newsletter', 'azure-plugin'); ?>
    </h1>
    
    <?php
    if ($admin && !$editor && $current_tab === 'settings' && class_exists('Azure_Home_Screen')) {
        Azure_Home_Screen::render_module_switch('newsletter', __('Newsletters, lists, and sending.', 'azure-plugin'));
    }
    ?>
    
    <nav class="nav-tab-wrapper wp-clearfix">
        <?php if ($can_draft || $can_send): ?>
        <a href="<?php echo admin_url('admin.php?page=azure-plugin-newsletter&tab=campaigns'); ?>" 
           class="nav-tab <?php echo $current_tab === 'campaigns' ? 'nav-tab-active' : ''; ?>">
            <span class="dashicons dashicons-email"></span> <?php _e('Campaigns', 'azure-plugin'); ?>
        </a>
        <?php endif; ?>
        <?php if ($can_draft): ?>
        <a href="<?php echo admin_url('admin.php?page=azure-plugin-newsletter&action=new'); ?>" 
           class="nav-tab nav-tab-create">
            <span class="dashicons dashicons-plus-alt"></span> <?php _e('Create New', 'azure-plugin'); ?>
        </a>
        <?php endif; ?>
        <?php if ($can_templates): ?>
        <a href="<?php echo admin_url('admin.php?page=azure-plugin-newsletter&tab=templates'); ?>" 
           class="nav-tab <?php echo $current_tab === 'templates' ? 'nav-tab-active' : ''; ?>">
            <span class="dashicons dashicons-layout"></span> <?php _e('Templates', 'azure-plugin'); ?>
        </a>
        <?php endif; ?>
        <?php if ($can_audience): ?>
        <a href="<?php echo admin_url('admin.php?page=azure-plugin-newsletter&tab=lists'); ?>" 
           class="nav-tab <?php echo $current_tab === 'lists' ? 'nav-tab-active' : ''; ?>">
            <span class="dashicons dashicons-groups"></span> <?php _e('Lists', 'azure-plugin'); ?>
        </a>
        <a href="<?php echo admin_url('admin.php?page=azure-plugin-newsletter&tab=unsubscribed'); ?>" 
           class="nav-tab <?php echo $current_tab === 'unsubscribed' ? 'nav-tab-active' : ''; ?>">
            <span class="dashicons dashicons-dismiss"></span> <?php _e('Unsubscribed', 'azure-plugin'); ?>
        </a>
        <?php endif; ?>
        <?php if ($can_send): ?>
        <a href="<?php echo admin_url('admin.php?page=azure-plugin-newsletter&tab=queue'); ?>" 
           class="nav-tab <?php echo $current_tab === 'queue' ? 'nav-tab-active' : ''; ?>">
            <span class="dashicons dashicons-list-view"></span> <?php _e('Queue', 'azure-plugin'); ?>
        </a>
        <?php endif; ?>
        <?php if ($can_templates): ?>
        <a href="<?php echo admin_url('admin.php?page=azure-plugin-newsletter&tab=statistics'); ?>" 
           class="nav-tab <?php echo $current_tab === 'statistics' ? 'nav-tab-active' : ''; ?>">
            <span class="dashicons dashicons-chart-bar"></span> <?php _e('Statistics', 'azure-plugin'); ?>
        </a>
        <?php endif; ?>
        <?php if ($admin): ?>
        <a href="<?php echo admin_url('admin.php?page=azure-plugin-newsletter&tab=settings'); ?>" 
           class="nav-tab <?php echo $current_tab === 'settings' ? 'nav-tab-active' : ''; ?>">
            <span class="dashicons dashicons-admin-generic"></span> <?php _e('Settings', 'azure-plugin'); ?>
        </a>
        <?php endif; ?>
    </nav>
    
    <div class="tab-content">
        <?php
        // Check for editor action first
        if ($editor) {
            include AZURE_PLUGIN_PATH . 'admin/newsletter-editor.php';
        } else {
            // Include the appropriate tab content
            switch ($current_tab) {
                case 'campaigns':
                    include AZURE_PLUGIN_PATH . 'admin/newsletter-campaigns.php';
                    break;
                case 'templates':
                    include AZURE_PLUGIN_PATH . 'admin/newsletter-templates.php';
                    break;
                case 'lists':
                    include AZURE_PLUGIN_PATH . 'admin/newsletter-lists.php';
                    break;
                case 'unsubscribed':
                    include AZURE_PLUGIN_PATH . 'admin/newsletter-unsubscribed.php';
                    break;
                case 'queue':
                    include AZURE_PLUGIN_PATH . 'admin/newsletter-queue.php';
                    break;
                case 'statistics':
                    include AZURE_PLUGIN_PATH . 'admin/newsletter-statistics.php';
                    break;
                case 'settings':
                    include AZURE_PLUGIN_PATH . 'admin/newsletter-settings.php';
                    break;
            }
        }
        ?>
    </div>
</div>

<style>
.azure-newsletter-wrap .nav-tab-wrapper {
    margin-bottom: 0;
    border-bottom: 1px solid #c3c4c7;
    padding-left: 0;
}
.azure-newsletter-wrap .nav-tab {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 10px 15px;
}
.azure-newsletter-wrap .nav-tab .dashicons {
    font-size: 16px;
    width: 16px;
    height: 16px;
}
.azure-newsletter-wrap .nav-tab-create {
    background: #2271b1;
    color: #fff;
    border-color: #2271b1;
}
.azure-newsletter-wrap .nav-tab-create:hover {
    background: #135e96;
}
.azure-newsletter-wrap .tab-content {
    background: #fff;
    border: 1px solid #c3c4c7;
    border-top: none;
    padding: 20px;
}
</style>
