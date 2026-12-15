<?php
/**
 * System → Admin Menu tab
 */
if (!defined('ABSPATH')) {
    exit;
}

if (!current_user_can('manage_options')) {
    wp_die(__('You do not have sufficient permissions to access this page.', 'azure-plugin'));
}

$roles = Azure_Admin_Menu_Customizer::role_choices();
$default_role = isset($roles['azuread']) ? 'azuread' : (isset($roles['editor']) ? 'editor' : (string) array_key_first($roles));
$catalog = is_array(Azure_Admin_Menu_Customizer::$catalog) ? Azure_Admin_Menu_Customizer::$catalog : array();
$menu_caps = Azure_Admin_Menu_Customizer::remember_catalog_ids($catalog);
$stored = Azure_Admin_Menu_Customizer::stored();
$hidden_by_role = array();
$eligible_by_role = array();
foreach (array_keys($roles) as $slug) {
    $eligible_by_role[$slug] = Azure_Admin_Menu_Customizer::eligible_ids_for_role($slug, $menu_caps);
    $hidden_by_role[$slug] = isset($stored[$slug]['hidden']) && is_array($stored[$slug]['hidden'])
        ? array_values($stored[$slug]['hidden'])
        : array();
}
?>
<div class="azure-admin-menu-editor">
    <p class="description">
        <?php esc_html_e('Only links available to the selected WordPress role are listed. Uncheck a link to hide it without changing access. If another role grants the link and shows it, the user will still see it.', 'azure-plugin'); ?>
    </p>

    <div class="azure-ame-toolbar">
        <label for="azure-ame-role">
            <strong><?php esc_html_e('Role', 'azure-plugin'); ?></strong>
        </label>
        <select id="azure-ame-role">
            <?php foreach ($roles as $slug => $label): ?>
                <option value="<?php echo esc_attr($slug); ?>" <?php selected($slug, $default_role); ?>>
                    <?php echo esc_html($label); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <button type="button" class="button button-primary" id="azure-ame-save"><?php esc_html_e('Save menu for role', 'azure-plugin'); ?></button>
        <span id="azure-ame-status" class="azure-ame-status" aria-live="polite"></span>
    </div>

    <p class="description" id="azure-ame-lock-note" hidden>
        <?php esc_html_e('PTA Tools and Access & AI stay visible for administrators so they can return to this editor.', 'azure-plugin'); ?>
    </p>

    <p class="description" id="azure-ame-empty" hidden>
        <?php esc_html_e('No sidebar links are available to this role.', 'azure-plugin'); ?>
    </p>
    <div class="azure-ame-sidebar" id="azure-ame-sidebar" hidden>
        <?php foreach ($catalog as $node): ?>
            <?php $parent_id = $node['id']; ?>
            <div class="azure-ame-item" data-id="<?php echo esc_attr($parent_id); ?>">
                <label class="azure-ame-row">
                    <input type="checkbox" class="azure-ame-check" value="<?php echo esc_attr($parent_id); ?>" checked>
                    <span class="azure-ame-icon dashicons dashicons-menu-alt"></span>
                    <span class="azure-ame-label"><?php echo esc_html($node['label']); ?></span>
                </label>
                <?php if (!empty($node['children'])): ?>
                    <div class="azure-ame-children">
                        <?php foreach ($node['children'] as $child): ?>
                            <label class="azure-ame-row azure-ame-child" data-id="<?php echo esc_attr($child['id']); ?>">
                                <input type="checkbox" class="azure-ame-check" value="<?php echo esc_attr($child['id']); ?>" checked>
                                <span class="azure-ame-label"><?php echo esc_html($child['label']); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<script>
window.azureAdminMenuEditor = {
    ajaxUrl: <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>,
    nonce: <?php echo wp_json_encode(wp_create_nonce('azure_plugin_nonce')); ?>,
    hidden: <?php echo wp_json_encode($hidden_by_role); ?>,
    eligible: <?php echo wp_json_encode($eligible_by_role); ?>,
    locked: <?php echo wp_json_encode(array('administrator' => Azure_Admin_Menu_Customizer::locked_ids())); ?>,
    defaultRole: <?php echo wp_json_encode($default_role); ?>
};
</script>
