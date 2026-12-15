<?php
/**
 * Combined Selling Module Page
 * Tabs: Auction | Classes | Product Fields | Donations | Reports | Rules
 */
if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/../includes/class-selling-access.php';

$active_tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'auction';
if ($active_tab === 'rules') {
    $url = admin_url('admin.php?page=azure-plugin-system&tab=rules');
    if (!empty($_GET['edit'])) {
        $url = add_query_arg('edit', absint($_GET['edit']), $url);
    }
    wp_safe_redirect($url);
    exit;
}
// Legacy slugs (v3.67/v3.68) — the Parent Tools / Consolidate / CSV import
// surfaces moved out of Selling. Bounce visitors who follow old bookmarks
// to the new User Management page (in PTA Tools) so they don't 404.
if (in_array($active_tab, array('parent-tools', 'parent-children-import', 'product-fields-consolidate'), true)) {
    wp_safe_redirect(admin_url('admin.php?page=azure-plugin-user-management&tab=role-editor'));
    exit;
}
$selling_tabs = array(
    'auction'        => array('hammer', __('Auction', 'azure-plugin')),
    'classes'        => array('welcome-learn-more', __('Classes', 'azure-plugin')),
    'product-fields' => array('forms', __('Product Fields', 'azure-plugin')),
    'donations'      => array('heart', __('Donations', 'azure-plugin')),
    'reports'        => array('media-spreadsheet', __('Reports', 'azure-plugin')),
);
$selling_tabs = array_filter($selling_tabs, array('Azure_Selling_Access', 'tab_capability'), ARRAY_FILTER_USE_KEY);
if (!isset($selling_tabs[$active_tab])) {
    wp_die(esc_html__('Forbidden', 'azure-plugin'), 403);
}

$GLOBALS['azure_tab_mode'] = true;
?>
<div class="wrap">
    <h1><span class="dashicons dashicons-cart"></span> <?php _e('Selling', 'azure-plugin'); ?></h1>

    <nav class="azure-tabs-nav">
        <?php foreach ($selling_tabs as $tab_id => $tab_info):
            $slug = 'azure-plugin-selling' . ($tab_id === 'auction' ? '' : '-' . $tab_id);
        ?>
        <a href="<?php echo esc_url(admin_url('admin.php?page=' . $slug)); ?>"
           class="azure-tab-link <?php echo $active_tab === $tab_id ? 'active' : ''; ?>">
            <span class="dashicons dashicons-<?php echo esc_attr($tab_info[0]); ?>"></span> <?php echo esc_html($tab_info[1]); ?>
        </a>
        <?php endforeach; ?>
    </nav>

    <?php
    switch ($active_tab) {
        case 'auction':
            include AZURE_PLUGIN_PATH . 'admin/auction-page.php';
            break;
        case 'classes':
            include AZURE_PLUGIN_PATH . 'admin/classes-page.php';
            break;
        case 'product-fields':
            include AZURE_PLUGIN_PATH . 'admin/product-fields-page.php';
            break;
        case 'donations':
            include AZURE_PLUGIN_PATH . 'admin/donations-page.php';
            break;
        case 'reports':
            include AZURE_PLUGIN_PATH . 'admin/orders-reports-page.php';
            break;
    }
    ?>
</div>
<?php unset($GLOBALS['azure_tab_mode']); ?>
