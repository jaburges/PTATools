<?php
/** Calendar settings are separate from the day-to-day calendar tasks. */
if (!defined('ABSPATH')) {
    exit;
}
if (!current_user_can('manage_options')) {
    wp_die(esc_html__('Only administrators can change Calendar settings.', 'azure-plugin'), 403);
}

$sections = array(
    'connection' => array(__('Connection & defaults', 'azure-plugin'), 'calendar-config-page.php'),
    'sync'       => array(__('Sync & mappings', 'azure-plugin'), 'calendar-sync-page.php'),
    'display'    => array(__('Display & caching', 'azure-plugin'), 'calendar-display-page.php'),
    'printed'    => array(__('Poster defaults', 'azure-plugin'), 'calendar-printed-page.php'),
    'themes'     => array(__('Upcoming themes', 'azure-plugin'), 'upcoming-page.php'),
);
$section = ($_GET['tab'] ?? '') === 'sync' ? 'sync' : sanitize_key(wp_unslash($_GET['section'] ?? ''));
if (!isset($sections[$section])) {
    $section = 'connection';
}
?>
<nav class="subsubsub" aria-label="<?php esc_attr_e('Calendar settings', 'azure-plugin'); ?>">
    <?php foreach ($sections as $key => list($title)): ?>
        <?php if ($key !== 'connection'): ?> | <?php endif; ?>
        <a href="<?php echo esc_url(admin_url('admin.php?page=azure-plugin-calendar&tab=settings&section=' . $key)); ?>"
           <?php if ($key === $section): ?>class="current" aria-current="page"<?php endif; ?>><?php echo esc_html($title); ?></a>
    <?php endforeach; ?>
</nav>
<div class="clear"></div>
<?php
$editing_poster_defaults = $section === 'printed';
include AZURE_PLUGIN_PATH . 'admin/' . $sections[$section][1];
