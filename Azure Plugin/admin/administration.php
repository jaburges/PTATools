<?php
defined('ABSPATH') || exit;
if (!current_user_can('manage_options')) {
    wp_die('Administrator access required.', '', ['response'=>403]);
}
$hub = sanitize_key(wp_unslash($_GET['page'] ?? ''));
$sections = [
    'azure-plugin-settings' => ['Settings', [
        'Organization, modules and site defaults'=>'organization',
        'Calendar · Microsoft connection, mappings and sync'=>'calendar&tab=settings',
        'Ticket settings and Wallet'=>'tickets&tab=settings',
        'Volunteer reminders'=>'volunteer',
        'Email delivery'=>'emails&tab=settings',
        'Newsletter delivery'=>'newsletter&tab=settings',
        'Forms and registration'=>'forms&tab=settings',
        'Membership'=>'membership',
        'Product fields'=>'selling-product-fields',
        'Order rules'=>'system-rules',
        'School year and class counts'=>'system-classes',
        'OneDrive and SharePoint'=>'onedrive-media',
        'Mobile app'=>'home-screen',
    ]],
    'azure-plugin-access' => ['Access & AI', [
        'PTA Roles and assignments'=>'pta',
        'WordPress role editor'=>'pta-role-editor',
        'WordPress menu visibility'=>'system-menu',
        'Microsoft sign-in'=>'sso',
        'Microsoft 365 groups'=>'pta-groups',
        'AI Connectors'=>'system-ai-connectors',
    ]],
    'azure-plugin-maintenance' => ['Maintenance', [
        'Activity and logs'=>'system',
        'Scheduled jobs'=>'system-schedules',
        'Backups and restore'=>'backup',
        'Email logs'=>'emails&tab=logs',
        'Calendar sync and history'=>'calendar&tab=settings&section=sync',
        'Media import and repair'=>'onedrive-media',
        'Advanced maintenance'=>'system-critical',
    ]],
];
if (!isset($sections[$hub])) {
    wp_die('Unknown administration page.');
}
[$title,$links] = $sections[$hub];
?>
<div class="wrap">
    <h1><?php echo esc_html($title); ?></h1>
    <p>
        <?php foreach ($links as $caption=>$path) : ?>
            <a class="button" style="margin:0 6px 6px 0" href="<?php echo esc_url(admin_url('admin.php?page=azure-plugin-'.$path)); ?>"><?php echo esc_html($caption); ?></a>
        <?php endforeach; ?>
    </p>
    <?php if ($hub === 'azure-plugin-access') : ?>
        <?php require __DIR__.'/assignment-policy.php'; ?>
    <?php endif; ?>
</div>
