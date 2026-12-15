<?php
/** Administrator-only duty mapping. The existing roster remains the owner of positions. */
defined('ABSPATH') || exit;
if (!Azure_PTA_Roster_Access::can_manage() || !current_user_can('promote_users')) {
    return;
}
if (!Azure_Settings::get_setting('enable_pta')) {
    echo '<p>Enable PTA Roles in Settings to use assignment-based permissions.</p>';
    return;
}
$catalog = Azure_PTA_Access::catalog();
$policy = Azure_PTA_Access::policy();
if (!$catalog) {
    echo '<p>Set up departments and positions in PTA Roles first.</p>';
    return;
}
$key = sanitize_key(wp_unslash($_GET['source'] ?? ''));
if (!isset($catalog[$key])) {
    $key = array_key_first($catalog);
}
$item = $catalog[$key];
$entry = $policy[$key];
$revision = md5(serialize($policy));
$source_name = static function ($id) use ($catalog) {
    $source = $catalog[$id];
    return $source['name'].($source['parents'] ? ' · '.$catalog[$source['parents'][0]]['name'] : ' (department)');
};
$fields = static function ($operation) use ($key, $revision) {
    wp_nonce_field('pta_assignment_policy_'.$key, '_wpnonce', false);
    foreach (['operation'=>$operation,'action'=>'pta_assignment_policy','source'=>$key,'revision'=>$revision] as $field=>$value) {
        printf('<input type="hidden" name="%s" value="%s">', esc_attr($field), esc_attr($value));
    }
};
?>
<hr>
<h2>Automatic access from PTA Roles</h2>
<p>Assign people in PTA Roles. Department tasks apply through every active position and linked VP post.
Removing a duty ends only its grants. WordPress roles and AI permissions remain separate.</p>
<?php if (isset($_GET['saved'])) : ?>
    <div class="notice notice-success is-dismissible"><p>Access policy saved.</p></div>
<?php endif; ?>
<form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
    <input type="hidden" name="page" value="azure-plugin-access">
    <label for="pta-source">Department or position</label>
    <select name="source" id="pta-source">
        <?php foreach ($catalog as $id=>$row) : ?>
            <option value="<?php echo esc_attr($id); ?>" <?php selected($key,$id); ?>><?php echo esc_html($source_name($id)); ?></option>
        <?php endforeach; ?>
    </select>
    <button class="button">Review access</button>
</form>
<h3><?php echo esc_html($source_name($key)); ?></h3>
<?php foreach ($item['parents'] as $parent) : ?>
    <p>Also inherits from <a href="<?php echo esc_url(admin_url('admin.php?page=azure-plugin-access&source='.$parent)); ?>"><?php echo esc_html($source_name($parent)); ?></a>.</p>
<?php endforeach; ?>
<p>Check the tasks this assignment should grant. Hiding a link does not revoke the task.
If another source shows the same link it stays visible. Sensitive tasks are available only for positions.</p>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
    <?php $fields('rules'); ?>
    <table class="widefat striped" style="max-width:980px">
        <thead><tr><th>PTA Tools page</th><th>Grant tasks</th><th>Menu</th></tr></thead>
        <tbody>
        <?php foreach (Azure_PTA_Access::PAGES as $page=>$label) :
            $tasks = array_filter(Azure_PTA_Access::choices($key), static function ($spec) use ($page) {
                return $spec[0] === $page;
            });
            if (!$tasks) { continue; }
            $slug = 'azure-plugin-'.$page;
            ?>
            <tr>
                <th scope="row"><?php echo esc_html($label); ?>
                    <?php if (!Azure_PTA_Access::enabled($page)) : ?><br><small>Module disabled</small><?php endif; ?>
                </th>
                <td>
                    <?php foreach ($tasks as $task=>$spec) :
                        $inherited = array_filter($item['parents'], static function ($id) use ($policy,$task) {
                            return in_array($task, $policy[$id]['tasks'], true);
                        });
                        ?>
                        <label style="display:block;margin-bottom:5px">
                            <input type="checkbox" name="tasks[]" value="<?php echo esc_attr($task); ?>"
                                <?php checked(in_array($task,$entry['tasks'],true)); ?>>
                            <?php echo esc_html($spec[1]); ?>
                            <?php if ($inherited) : ?>
                                <small> · Also from <?php echo esc_html(implode(', ',array_map($source_name,$inherited))); ?></small>
                            <?php endif; ?>
                        </label>
                        <?php foreach (Azure_PTA_Access::RECORDS[$task] ?? [] as $type) :
                            if (!Azure_PTA_Access::enabled($page)) { continue; }
                            $options = Azure_PTA_Access::record_choices($type);
                            if (!$options) { continue; }
                            $selected = $entry['records'][$task][$type] ?? [];
                            $field = '['.$task.']['.$type.']';
                            ?>
                            <details style="margin:4px 0 10px 22px">
                                <summary>Additional <?php echo esc_html($type === 'class' ? 'classes' : $type.'s'); ?> (<?php echo count($selected); ?>)</summary>
                                <p>Check the task above for this assignment, then select the records it covers. Existing ownership still applies.</p>
                                <input type="hidden" name="scope_present<?php echo esc_attr($field); ?>" value="1">
                                <select multiple style="width:100%;max-width:440px" size="6" name="scope<?php echo esc_attr($field); ?>[]" aria-label="<?php echo esc_attr($spec[1].' · '.$type); ?>">
                                    <?php foreach ($options as $id=>$caption) : ?>
                                        <option value="<?php echo (int) $id; ?>" <?php selected(in_array((int) $id,$selected,true)); ?>><?php echo esc_html('#'.$id.' · '.$caption); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </details>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </td>
                <td><label><input type="checkbox" name="hidden[]" value="<?php echo esc_attr($slug); ?>"
                    <?php checked(in_array($slug,$entry['hidden'],true)); ?>> Hide link</label></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php submit_button('Save tasks and visibility'); ?>
</form>
<?php if ($key[0] === 'd') : ?>
    <h3>Direct department members</h3>
    <p>Use this only for people who do not need a named position. Removing a direct membership will not remove an active position.</p>
    <?php foreach ($entry['members'] as $member) :
        $person = get_userdata($member);
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php $fields('leave'); ?>
            <input type="hidden" name="member" value="<?php echo (int) $member; ?>">
            <?php echo esc_html($person ? $person->display_name : 'Former account'); ?> (#<?php echo (int) $member; ?>)
            <button class="button-link-delete">Remove membership</button>
        </form>
    <?php endforeach; ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php $fields('join'); ?>
        <label for="member">Site user</label>
        <?php wp_dropdown_users(['name'=>'member','show_option_none'=>'Select a person','option_none_value'=>0,'show'=>'display_name_with_login']); ?>
        <button class="button">Add to <?php echo esc_html($item['name']); ?></button>
    </form>
<?php endif; ?>
<hr>
<h2>Check a person’s access</h2>
<form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
    <input type="hidden" name="page" value="azure-plugin-access">
    <input type="hidden" name="source" value="<?php echo esc_attr($key); ?>">
    <label for="preview">Site user</label>
    <?php
    $uid = absint($_GET['preview'] ?? 0);
    wp_dropdown_users(['name'=>'preview','selected'=>$uid,'show_option_none'=>'Select a person','option_none_value'=>0,'show'=>'display_name_with_login']);
    ?>
    <button class="button">Preview permissions</button>
</form>
<?php if ($uid && is_user_member_of_blog($uid) && ($person = get_userdata($uid))) :
    $sources = Azure_PTA_Access::sources($uid);
    ?>
    <p>WordPress roles: <?php echo esc_html(implode(', ', $person->roles)); ?>.
        Active sources: <?php echo esc_html(implode(', ',array_map($source_name,array_keys($sources))) ?: 'None'); ?>.</p>
    <ul class="ul-disc">
    <?php foreach (Azure_PTA_Access::PAGES as $page=>$label) :
        $cap = Azure_PTA_Access::page_cap($page);
        if (!Azure_PTA_Access::enabled($page) || !user_can($person, $cap)) { continue; }
        $reasons = [];
        foreach ($sources as $id=>$row) {
            if (Azure_PTA_Access::allows($cap, [], [$id=>$row])) {
                $reasons[] = $source_name($id);
            }
        }
        if (Azure_PTA_Access::allows($cap, $person->allcaps, [])) {
            $reasons[] = 'WordPress permissions';
        }
        ?>
        <li><strong><?php echo esc_html($label); ?></strong> · <?php echo esc_html(implode(', ', $reasons)); ?></li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>
