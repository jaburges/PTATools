<?php
/**
 * Calendar → Series tab.
 *
 * Recurring series the plugin owns: it writes them into a mapped mailbox
 * calendar with Microsoft Graph (no invitation, so nothing to accept) and
 * keeps their pta_event posts and volunteer sheets in step.
 *
 * @package AzurePlugin
 * @since   3.147.220
 */

if (!defined('ABSPATH')) {
    exit;
}

// A create-only user must never reach an existing series via mixed query parameters.
$is_new = $is_new_series ?? (($_GET['tab'] ?? '') === 'new-series' || !empty($_GET['new']));
$edit_id = isset($_GET['edit']) ? absint($_GET['edit']) : 0;
$delete_id = isset($_GET['delete']) ? absint($_GET['delete']) : 0;
if (!class_exists('Azure_Calendar_Series_Roles')
    || ($is_new && (!Azure_Calendar_Series_Roles::can_create() || $edit_id || $delete_id))
    || (!$is_new && !Azure_Calendar_Series_Roles::can_manage())) {
    wp_die(esc_html__('You do not have permission to open this calendar task.', 'azure-plugin'), 403);
}
$is_series_admin = Azure_Calendar_Series_Roles::can_administer();

if (!class_exists('Azure_Calendar_Series_Manager') || !class_exists('Azure_Calendar_Mapping_Manager')) {
    echo '<div class="notice notice-error"><p>' . esc_html__('The calendar series module is not loaded.', 'azure-plugin') . '</p></div>';
    return;
}

$series_list = !$is_new && !$edit_id ? Azure_Calendar_Series_Manager::all() : array();
$mappings    = (new Azure_Calendar_Mapping_Manager())->get_all_mappings();
$mapping_by_id = array();
foreach ((array) $mappings as $m) {
    $mapping_by_id[(int) $m->id] = $m;
}
$taxonomy   = class_exists('Azure_Event_CPT') ? Azure_Event_CPT::write_taxonomy() : 'pta_event_category';
$categories = taxonomy_exists($taxonomy) ? get_terms(array('taxonomy' => $taxonomy, 'hide_empty' => false)) : array();
if (is_wp_error($categories)) {
    $categories = array();
}
$notice     = Azure_Calendar_Series_Admin::take_notice();
$form_state = Azure_Calendar_Series_Admin::take_form_state();
$action_url = admin_url('admin-post.php');
$day_labels = array(
    'sunday' => __('Sun', 'azure-plugin'), 'monday' => __('Mon', 'azure-plugin'), 'tuesday' => __('Tue', 'azure-plugin'),
    'wednesday' => __('Wed', 'azure-plugin'), 'thursday' => __('Thu', 'azure-plugin'), 'friday' => __('Fri', 'azure-plugin'),
    'saturday' => __('Sat', 'azure-plugin'),
);

$mapping_label = function ($mapping_id) use ($mapping_by_id, $is_series_admin) {
    $m = $mapping_by_id[(int) $mapping_id] ?? null;
    if (!$m) {
        return __('(mapping deleted)', 'azure-plugin');
    }
    return Azure_Calendar_Mapping_Manager::mapping_label($m) . ($is_series_admin ? ' — ' . (string) $m->mailbox_email : '');
};
?>
<div class="azure-admin-content azure-calendar-series">

<?php if ($notice): ?>
    <div class="notice notice-<?php echo esc_attr($notice['type'] === 'error' ? 'error' : ($notice['type'] === 'warning' ? 'warning' : 'success')); ?> is-dismissible">
        <p><?php echo esc_html($notice['message']); ?></p>
        <?php if (!empty($notice['details'])): ?>
            <ul style="list-style:disc;margin-left:20px;">
                <?php foreach ($notice['details'] as $line): ?>
                    <li><?php echo esc_html(is_scalar($line) ? (string) $line : wp_json_encode($line)); ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
<?php endif; ?>


<?php if (!Azure_Calendar_Series_Auth::is_ready() || empty($mapping_by_id)): ?>
    <div class="notice notice-warning inline"><p><?php esc_html_e('Calendar setup is incomplete. Contact an administrator before saving series.', 'azure-plugin'); ?></p></div>
<?php endif; ?>
<div class="azure-card">
    <?php if ($is_new): ?>
        <p><?php esc_html_e('Create a weekly or monthly series in Outlook. Each date becomes a website event. No invitations are sent.', 'azure-plugin'); ?></p>
    <?php else: ?>
        <h2><?php esc_html_e('Manage recurring series', 'azure-plugin'); ?></h2>
        <p><?php esc_html_e('Edits keep volunteer sign-ups attached. Whole-series changes in Outlook are flagged below; changes to individual dates are kept.', 'azure-plugin'); ?></p>
    <?php endif; ?>
</div>

<?php
// ---------------------------------------------------------------
// Delete confirmation
// ---------------------------------------------------------------
if ($delete_id && ($victim = Azure_Calendar_Series_Manager::get($delete_id))):
?>
<div class="azure-card">
    <h2><?php echo esc_html(sprintf(__('Delete “%s”?', 'azure-plugin'), $victim['title'])); ?></h2>
    <p><?php esc_html_e('This deletes the series in Outlook and moves its website events to the trash. Their volunteer sign-up sheets are deleted with them. Volunteer series templates are kept.', 'azure-plugin'); ?></p>
    <form method="post" action="<?php echo esc_url($action_url); ?>">
        <input type="hidden" name="action" value="azure_calendar_series_delete">
        <input type="hidden" name="series_id" value="<?php echo esc_attr($delete_id); ?>">
        <?php wp_nonce_field('azure_calendar_series_delete_' . $delete_id); ?>
        <label><input type="checkbox" name="confirm_remove_signups" value="1"> <?php esc_html_e('Yes, delete the sign-ups on these dates too', 'azure-plugin'); ?></label>
        <p>
            <button type="submit" class="button button-link-delete"><?php esc_html_e('Delete series', 'azure-plugin'); ?></button>
            <a class="button" href="<?php echo esc_url(Azure_Calendar_Series_Admin::page_url()); ?>"><?php esc_html_e('Cancel', 'azure-plugin'); ?></a>
        </p>
    </form>
</div>
<?php
endif;

// ---------------------------------------------------------------
// Create / edit form
// ---------------------------------------------------------------
if ($is_new || $edit_id):
    $stored = $edit_id ? Azure_Calendar_Series_Manager::get($edit_id) : null;
    if ($edit_id && !$stored) {
        echo '<div class="notice notice-error"><p>' . esc_html__('That series no longer exists.', 'azure-plugin') . '</p></div>';
    } else {
        $defaults = array(
            'title' => '', 'description' => '', 'mapping_id' => 0, 'category_name' => '', 'location' => '',
            'timezone' => Azure_Calendar_Series_Manager::DEFAULT_TIMEZONE, 'pattern_type' => 'weekly', 'pattern_interval' => 1,
            'days_of_week' => array(), 'day_of_month' => 1, 'week_index' => 'first', 'start_date' => '', 'end_date' => '',
            'start_time' => '', 'end_time' => '', 'excluded_dates' => array(),
        );
        $values = $stored ? array_merge($defaults, Azure_Calendar_Series_Manager::as_input($stored)) : $defaults;
        $state_matches = $form_state && (int) $form_state['id'] === (int) $edit_id;
        if ($state_matches && !empty($form_state['input'])) {
            $values = array_merge($values, $form_state['input']);
        }
        $excluded_text = is_array($values['excluded_dates']) ? implode("\n", $values['excluded_dates']) : (string) $values['excluded_dates'];
        $error_code = $state_matches ? (string) $form_state['code'] : '';
        $error_data = $state_matches ? (array) $form_state['data'] : array();
        $outlook = $stored ? (array) $stored['outlook_state'] : array();
?>
<div class="azure-card">
    <h2><?php echo $stored ? esc_html(sprintf(__('Edit “%s”', 'azure-plugin'), $stored['title'])) : esc_html__('New recurring series', 'azure-plugin'); ?></h2>

    <?php if ($state_matches && $form_state['error'] !== ''): ?>
        <div class="notice <?php echo strpos($error_code, 'confirm_') === 0 ? 'notice-warning' : 'notice-error'; ?> inline">
            <p><?php echo esc_html($form_state['error']); ?></p>
            <?php if ($error_code === 'confirm_discard_exceptions' && !empty($error_data['exceptions'])): ?>
                <ul style="list-style:disc;margin-left:20px;">
                    <?php foreach ($error_data['exceptions'] as $exception): ?>
                        <li><?php echo esc_html(sprintf('%s — %s', $exception['date'], $exception['title'])); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php elseif ($error_code === 'confirm_remove_signups' && !empty($error_data['dates'])): ?>
                <p><?php echo esc_html(implode(', ', array_filter($error_data['dates']))); ?></p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php $preview = $state_matches ? ($form_state['preview'] ?? null) : null; ?>
    <?php if (is_array($preview)): ?>
        <div class="azure-series-preview" style="border:1px solid #c3c4c7;border-left:4px solid #2271b1;background:#f6f7f7;padding:10px 14px;margin:10px 0 16px;">
            <h3 style="margin:4px 0 8px;"><?php esc_html_e('Preview — nothing has been saved', 'azure-plugin'); ?></h3>
            <?php if (empty($preview['valid'])): ?>
                <p style="color:#b32d2e;"><?php echo esc_html((string) ($preview['errors'] ?? '')); ?></p>
            <?php endif; ?>
            <?php if (!empty($preview['pattern_dates'])): ?>
                <p><strong><?php echo esc_html(sprintf(_n('%d date', '%d dates', (int) ($preview['count'] ?? 0), 'azure-plugin'), (int) ($preview['count'] ?? 0))); ?></strong>
                    <?php if (!empty($preview['excluded_dates'])): ?>
                        <?php echo esc_html(sprintf(_n('(%d excluded)', '(%d excluded)', count($preview['excluded_dates']), 'azure-plugin'), count($preview['excluded_dates']))); ?>
                    <?php endif; ?>
                </p>
                <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:8px;">
                    <?php
                    $excluded_set = array_flip((array) $preview['excluded_dates']);
                    $holiday_set = array();
                    foreach ((array) ($preview['suggested_exclusions'] ?? array()) as $h) {
                        $holiday_set[$h['date']] = trim(($holiday_set[$h['date']] ?? '') . ' · ' . $h['source_label'] . ': ' . $h['reason'], ' ·');
                    }
                    foreach ((array) $preview['pattern_dates'] as $date):
                        $is_ex = isset($excluded_set[$date]);
                        $is_hol = isset($holiday_set[$date]);
                        $style = $is_ex ? 'background:#fcf0f1;color:#8a2424;text-decoration:line-through;' : ($is_hol ? 'background:#fcf9e8;color:#614200;border-color:#dba617;' : 'background:#fff;');
                        ?>
                        <span title="<?php echo esc_attr($is_hol ? $holiday_set[$date] : ($is_ex ? __('Excluded', 'azure-plugin') : '')); ?>" style="border:1px solid #dcdcde;border-radius:3px;padding:2px 6px;font-size:12px;<?php echo esc_attr($style); ?>">
                            <?php echo esc_html(gmdate('D M j, Y', strtotime($date . ' 12:00:00 UTC'))); ?>
                        </span>
                    <?php endforeach; ?>
                </div>
                <p class="description"><?php esc_html_e('Struck through: excluded. Yellow: a suggested skip date (see the list below) that is still in the series. Add the ones that apply to Excluded dates.', 'azure-plugin'); ?></p>
            <?php endif; ?>
            <?php if (!$is_series_admin && !empty($preview['warnings'])): ?>
                <p style="color:#996800;"><?php esc_html_e('Some skip dates could not be checked. Verify the dates before saving.', 'azure-plugin'); ?></p>
            <?php else: ?>
                <?php foreach ((array) ($preview['warnings'] ?? array()) as $warning): ?>
                    <p style="color:#996800;"><span class="dashicons dashicons-warning"></span> <?php echo esc_html($warning); ?></p>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if (!empty($preview['suggested_exclusions'])): ?>
                <p><strong><?php esc_html_e('Suggested skip dates', 'azure-plugin'); ?></strong></p>
                <ul style="margin-left:4px;">
                    <?php
                    $source_colors = array('calendar' => '#2271b1', 'federal_holidays' => '#8a6d00', 'district' => '#1f6e2a');
                    foreach ($preview['suggested_exclusions'] as $h):
                        ?>
                        <li style="margin:3px 0;">
                            <code><?php echo esc_html($h['date']); ?></code>
                            <span style="display:inline-block;font-size:11px;padding:1px 6px;border-radius:3px;color:#fff;background:<?php echo esc_attr($source_colors[$h['source']] ?? '#50575e'); ?>;"><?php echo esc_html($h['source_label']); ?></span>
                            <?php echo esc_html($h['reason']); ?>
                            <?php if (!empty($h['likely_no_school'])): ?>
                                <em style="color:#646970;"><?php esc_html_e('(looks like no school)', 'azure-plugin'); ?></em>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if ($is_series_admin && !empty($preview['exclusion_sources'])): ?>
                <p class="description">
                    <?php
                    $bits = array();
                    foreach ($preview['exclusion_sources'] as $src) {
                        $state = $src['status'] === 'ok' ? sprintf(_n('%d suggestion', '%d suggestions', (int) $src['count'], 'azure-plugin'), (int) $src['count'])
                            : ($src['status'] === 'not_configured' ? __('not set up', 'azure-plugin') : ($src['status'] === 'error' ? __('could not be read', 'azure-plugin') : __('off', 'azure-plugin')));
                        $bits[] = $src['label'] . ': ' . $state;
                    }
                    echo esc_html(__('Sources checked — ', 'azure-plugin') . implode('; ', $bits));
                    ?>
                </p>
            <?php endif; ?>
            <?php if (!empty($preview['changes'])): $ch = $preview['changes']; ?>
                <p>
                    <?php if (!empty($ch['removed_dates'])): ?>
                        <?php echo esc_html(sprintf(__('Removes %1$s (%2$d volunteer sign-ups).', 'azure-plugin'), implode(', ', $ch['removed_dates']), (int) $ch['signups_on_removed'])); ?>
                    <?php endif; ?>
                    <?php if (!empty($ch['added_dates'])): ?>
                        <?php echo esc_html(sprintf(__('Adds %s.', 'azure-plugin'), implode(', ', $ch['added_dates']))); ?>
                    <?php endif; ?>
                    <?php if (!empty($ch['outlook_exceptions_discarded'])): ?>
                        <?php echo esc_html(sprintf(__('Discards %d single-date change(s) made in Outlook.', 'azure-plugin'), count($ch['outlook_exceptions_discarded']))); ?>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <form method="post" action="<?php echo esc_url($action_url); ?>" class="azure-series-form">
        <input type="hidden" name="action" value="azure_calendar_series_save">
        <input type="hidden" name="series_id" value="<?php echo esc_attr($edit_id); ?>">
        <?php wp_nonce_field('azure_calendar_series_save_' . $edit_id); ?>

        <table class="form-table">
            <tr>
                <th scope="row"><label for="series-title"><?php esc_html_e('Title', 'azure-plugin'); ?></label></th>
                <td><input type="text" id="series-title" name="title" class="regular-text" required maxlength="255" value="<?php echo esc_attr($values['title']); ?>"></td>
            </tr>
            <tr>
                <th scope="row"><label for="series-mapping"><?php esc_html_e('Calendar', 'azure-plugin'); ?></label></th>
                <td>
                    <?php if ($stored): ?>
                        <input type="hidden" name="mapping_id" value="<?php echo esc_attr($stored['mapping_id']); ?>">
                        <strong><?php echo esc_html($mapping_label($stored['mapping_id'])); ?></strong>
                        <p class="description"><?php esc_html_e('To move a series to another calendar, delete it and create it again there.', 'azure-plugin'); ?></p>
                    <?php else: ?>
                        <select id="series-mapping" name="mapping_id" required>
                            <option value=""><?php esc_html_e('Choose a mapped calendar…', 'azure-plugin'); ?></option>
                            <?php foreach ($mapping_by_id as $id => $m): ?>
                                <option value="<?php echo esc_attr($id); ?>" <?php selected((int) $values['mapping_id'], $id); ?>><?php echo esc_html($mapping_label($id)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="series-category"><?php esc_html_e('Category', 'azure-plugin'); ?></label></th>
                <td>
                    <select id="series-category" name="category_name">
                        <option value=""><?php esc_html_e('Same as the calendar mapping', 'azure-plugin'); ?></option>
                        <?php foreach ($categories as $term): ?>
                            <option value="<?php echo esc_attr($term->name); ?>" <?php selected($values['category_name'], $term->name); ?>><?php echo esc_html($term->name); ?></option>
                        <?php endforeach; ?>
                    </select>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Repeats', 'azure-plugin'); ?></th>
                <td>
                    <select name="pattern_type" id="series-pattern-type">
                        <option value="weekly" <?php selected($values['pattern_type'], 'weekly'); ?>><?php esc_html_e('Weekly', 'azure-plugin'); ?></option>
                        <option value="absoluteMonthly" <?php selected($values['pattern_type'], 'absoluteMonthly'); ?>><?php esc_html_e('Monthly on a day of the month', 'azure-plugin'); ?></option>
                        <option value="relativeMonthly" <?php selected($values['pattern_type'], 'relativeMonthly'); ?>><?php esc_html_e('Monthly on the nth weekday', 'azure-plugin'); ?></option>
                    </select>
                    <label style="margin-left:12px;"><?php esc_html_e('every', 'azure-plugin'); ?>
                        <input type="number" name="pattern_interval" min="1" max="52" style="width:70px;" value="<?php echo esc_attr($values['pattern_interval']); ?>">
                        <span class="series-unit-weekly"><?php esc_html_e('week(s)', 'azure-plugin'); ?></span>
                        <span class="series-unit-monthly"><?php esc_html_e('month(s)', 'azure-plugin'); ?></span>
                    </label>
                    <div class="series-row-days" style="margin-top:8px;">
                        <?php foreach ($day_labels as $day => $label): ?>
                            <label style="margin-right:8px;"><input type="checkbox" name="days_of_week[]" value="<?php echo esc_attr($day); ?>" <?php checked(in_array($day, (array) $values['days_of_week'], true)); ?>> <?php echo esc_html($label); ?></label>
                        <?php endforeach; ?>
                    </div>
                    <div class="series-row-dom" style="margin-top:8px;">
                        <label><?php esc_html_e('Day of the month', 'azure-plugin'); ?>
                            <input type="number" name="day_of_month" min="1" max="28" style="width:70px;" value="<?php echo esc_attr(max(1, (int) $values['day_of_month'])); ?>">
                        </label>
                    </div>
                    <div class="series-row-nth" style="margin-top:8px;">
                        <label><?php esc_html_e('Which week', 'azure-plugin'); ?>
                            <select name="week_index">
                                <?php foreach (Azure_Calendar_Series_Manager::WEEK_INDEXES as $index): ?>
                                    <option value="<?php echo esc_attr($index); ?>" <?php selected($values['week_index'], $index); ?>><?php echo esc_html(ucfirst($index)); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <span class="description"><?php esc_html_e('Tick one weekday above.', 'azure-plugin'); ?></span>
                    </div>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Dates', 'azure-plugin'); ?></th>
                <td>
                    <label><?php esc_html_e('From', 'azure-plugin'); ?> <input type="date" name="start_date" required value="<?php echo esc_attr($values['start_date']); ?>"></label>
                    <label style="margin-left:12px;"><?php esc_html_e('until', 'azure-plugin'); ?> <input type="date" name="end_date" required value="<?php echo esc_attr($values['end_date']); ?>"></label>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Time', 'azure-plugin'); ?></th>
                <td>
                    <input type="time" name="start_time" required value="<?php echo esc_attr($values['start_time']); ?>">
                    &ndash;
                    <input type="time" name="end_time" required value="<?php echo esc_attr($values['end_time']); ?>">
                    <select name="timezone" style="margin-left:12px;">
                        <?php foreach (Azure_Calendar_Series_Manager::timezones() as $tz => $label): ?>
                            <option value="<?php echo esc_attr($tz); ?>" <?php selected($values['timezone'], $tz); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="series-location"><?php esc_html_e('Location', 'azure-plugin'); ?></label></th>
                <td><input type="text" id="series-location" name="location" class="regular-text" value="<?php echo esc_attr($values['location']); ?>"></td>
            </tr>
            <tr>
                <th scope="row"><label for="series-excluded"><?php esc_html_e('Excluded dates', 'azure-plugin'); ?></label></th>
                <td>
                    <textarea id="series-excluded" name="excluded_dates" rows="4" cols="20" placeholder="2027-01-22"><?php echo esc_textarea($excluded_text); ?></textarea>
                    <p class="description"><?php esc_html_e('One date per line (YYYY-MM-DD), for example no-school Fridays. These dates are removed from the series in Outlook.', 'azure-plugin'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="series-description"><?php esc_html_e('Description', 'azure-plugin'); ?></label></th>
                <td><textarea id="series-description" name="description" rows="4" class="large-text"><?php echo esc_textarea($values['description']); ?></textarea></td>
            </tr>
            <?php if ($error_code === 'confirm_discard_exceptions'): ?>
            <tr>
                <th scope="row"><?php esc_html_e('Confirm', 'azure-plugin'); ?></th>
                <td><label><input type="checkbox" name="confirm_discard_exceptions" value="1"> <?php esc_html_e('Replace the single-date changes made in Outlook', 'azure-plugin'); ?></label></td>
            </tr>
            <?php endif; ?>
            <?php if ($error_code === 'confirm_remove_signups'): ?>
            <tr>
                <th scope="row"><?php esc_html_e('Confirm', 'azure-plugin'); ?></th>
                <td><label><input type="checkbox" name="confirm_remove_signups" value="1"> <?php esc_html_e('Remove those dates and their volunteer sign-ups', 'azure-plugin'); ?></label></td>
            </tr>
            <?php endif; ?>
            <?php if (!empty($outlook['deleted_dates'])): ?>
            <tr>
                <th scope="row"><?php esc_html_e('Deleted in Outlook', 'azure-plugin'); ?></th>
                <td>
                    <?php echo esc_html(implode(', ', $outlook['deleted_dates'])); ?>
                    <p><label><input type="checkbox" name="confirm_restore_outlook_deleted" value="1"> <?php esc_html_e('Bring these dates back if this save rebuilds the series', 'azure-plugin'); ?></label></p>
                    <p class="description"><?php esc_html_e('Otherwise they stay deleted. Add them to Excluded dates to make that permanent.', 'azure-plugin'); ?></p>
                </td>
            </tr>
            <?php endif; ?>
        </table>

        <p>
            <button type="submit" name="preview" value="1" class="button" formnovalidate><?php esc_html_e('Preview dates', 'azure-plugin'); ?></button>
            <button type="submit" class="button button-primary"><?php echo $stored ? esc_html__('Save and update Outlook', 'azure-plugin') : esc_html__('Create in Outlook', 'azure-plugin'); ?></button>

            <?php if (Azure_Calendar_Series_Roles::can_manage()): ?>
            <a class="button" href="<?php echo esc_url(Azure_Calendar_Series_Admin::page_url()); ?>"><?php esc_html_e('Cancel', 'azure-plugin'); ?></a>

            <?php endif; ?>
        </p>
    </form>

    <?php if ($stored): ?>
        <?php $dates = array_values(array_diff(Azure_Calendar_Series_Manager::expand_dates($stored), $stored['excluded_dates'], (array) ($outlook['deleted_dates'] ?? array()))); ?>
        <h3><?php echo esc_html(sprintf(_n('%d date', '%d dates', count($dates), 'azure-plugin'), count($dates))); ?></h3>
        <p class="description"><?php echo esc_html(implode(', ', $dates)); ?></p>
    <?php endif; ?>
</div>

<?php if ($stored && (!empty($outlook['drift']) || !empty($outlook['exceptions']) || !empty($outlook['missing']) || $stored['status'] !== 'active')): ?>
<div class="azure-card">
    <h2><?php esc_html_e('Changed in Outlook', 'azure-plugin'); ?></h2>
    <?php if ($is_series_admin && $stored['last_error'] !== ''): ?>
        <p><strong><?php esc_html_e('Last problem:', 'azure-plugin'); ?></strong> <?php echo esc_html($stored['last_error']); ?></p>
    <?php endif; ?>
    <?php if ($stored['status'] === 'deleted_in_outlook' || !empty($outlook['missing'])): ?>
        <p><?php esc_html_e('Outlook no longer lists this series. Push the plugin version to create it again; volunteer series templates move to the new series.', 'azure-plugin'); ?></p>
    <?php endif; ?>
    <?php if (!empty($outlook['drift'])): ?>
        <p><?php esc_html_e('The whole series was edited in Outlook. The website shows what Outlook has; the plugin keeps its own copy until you choose:', 'azure-plugin'); ?></p>
        <table class="widefat striped" style="max-width:640px;">
            <thead><tr><th><?php esc_html_e('Field', 'azure-plugin'); ?></th><th><?php esc_html_e('Plugin', 'azure-plugin'); ?></th><th><?php esc_html_e('Outlook', 'azure-plugin'); ?></th></tr></thead>
            <tbody>
            <?php foreach ($outlook['drift'] as $field => $pair): ?>
                <tr>
                    <td><?php echo esc_html(str_replace('_', ' ', $field)); ?></td>
                    <?php if ($field === 'dates'): ?>
                        <td>&mdash;</td><td><?php echo esc_html(sprintf(__('extra dates: %s', 'azure-plugin'), implode(', ', (array) $pair))); ?></td>
                    <?php else: ?>
                        <td><?php echo esc_html($pair['plugin'] ?? ''); ?></td><td><?php echo esc_html($pair['outlook'] ?? ''); ?></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    <?php if (!empty($outlook['exceptions'])): ?>
        <p><?php esc_html_e('Single dates changed in Outlook (kept unless the schedule is rebuilt):', 'azure-plugin'); ?></p>
        <ul style="list-style:disc;margin-left:20px;">
            <?php foreach ($outlook['exceptions'] as $exception): ?>
                <li><?php echo esc_html(trim(sprintf('%s — %s %s %s', $exception['date'], $exception['title'], $exception['start'] ?? '', $exception['location'] ?? ''))); ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <div style="display:flex;gap:12px;flex-wrap:wrap;">
        <form method="post" action="<?php echo esc_url($action_url); ?>">
            <input type="hidden" name="action" value="azure_calendar_series_resolve">
            <input type="hidden" name="mode" value="push">
            <input type="hidden" name="series_id" value="<?php echo esc_attr($edit_id); ?>">
            <?php wp_nonce_field('azure_calendar_series_resolve_' . $edit_id); ?>
            <?php if (!empty($outlook['exceptions'])): ?>
                <label style="display:block;margin-bottom:6px;"><input type="checkbox" name="confirm_discard_exceptions" value="1"> <?php esc_html_e('Also replace the single-date changes', 'azure-plugin'); ?></label>
            <?php endif; ?>
            <button type="submit" class="button button-primary"><?php esc_html_e('Push plugin version to Outlook', 'azure-plugin'); ?></button>
        </form>
        <?php if (!empty($outlook['drift'])): ?>
        <form method="post" action="<?php echo esc_url($action_url); ?>">
            <input type="hidden" name="action" value="azure_calendar_series_resolve">
            <input type="hidden" name="mode" value="accept">
            <input type="hidden" name="series_id" value="<?php echo esc_attr($edit_id); ?>">
            <?php wp_nonce_field('azure_calendar_series_resolve_' . $edit_id); ?>
            <button type="submit" class="button"><?php esc_html_e('Use the Outlook version', 'azure-plugin'); ?></button>
        </form>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    var type = document.getElementById('series-pattern-type');
    if (!type) return;
    var form = type.form;
    function show(sel, on) {
        form.querySelectorAll(sel).forEach(function (el) { el.style.display = on ? '' : 'none'; });
    }
    function update() {
        var v = type.value;
        show('.series-row-days', v !== 'absoluteMonthly');
        show('.series-row-dom', v === 'absoluteMonthly');
        show('.series-row-nth', v === 'relativeMonthly');
        show('.series-unit-weekly', v === 'weekly');
        show('.series-unit-monthly', v !== 'weekly');
    }
    type.addEventListener('change', update);
    update();
})();
</script>
<?php
    }
endif;

// ---------------------------------------------------------------
// List
// ---------------------------------------------------------------
if (!$is_new && !$edit_id):
?>
<div class="azure-card">
    <p>
        <a class="button button-primary <?php echo empty($mapping_by_id) ? 'disabled' : ''; ?>" href="<?php echo esc_url(empty($mapping_by_id) ? '#' : Azure_Calendar_Series_Admin::page_url(array('new' => 1))); ?>">
            <span class="dashicons dashicons-plus-alt" style="vertical-align:text-bottom;"></span> <?php esc_html_e('Add series', 'azure-plugin'); ?>
        </a>
    </p>
    <?php if (empty($series_list)): ?>
        <p><em><?php esc_html_e('No series yet.', 'azure-plugin'); ?></em></p>
    <?php else: ?>
    <table class="wp-list-table widefat fixed striped">
        <thead>
            <tr>
                <th><?php esc_html_e('Series', 'azure-plugin'); ?></th>
                <th><?php esc_html_e('Repeats', 'azure-plugin'); ?></th>
                <th><?php esc_html_e('Dates', 'azure-plugin'); ?></th>
                <th><?php esc_html_e('Calendar', 'azure-plugin'); ?></th>
                <th><?php esc_html_e('Outlook', 'azure-plugin'); ?></th>
                <th style="width:140px;"><?php esc_html_e('Actions', 'azure-plugin'); ?></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($series_list as $s): ?>
            <?php $state_text = Azure_Calendar_Series_Manager::describe_state((array) $s['outlook_state']); ?>
            <tr>
                <td>
                    <strong><?php echo esc_html($s['title']); ?></strong>
                    <div class="description"><?php echo esc_html(trim($s['category_name'] . ' · ' . $s['location'], ' ·')); ?></div>
                </td>
                <td><?php echo esc_html(Azure_Calendar_Series_Admin::describe_pattern($s)); ?><br><small><?php echo esc_html($s['start_time'] . '–' . $s['end_time'] . ' ' . $s['timezone']); ?></small></td>
                <td>
                    <?php echo esc_html($s['start_date'] . ' → ' . $s['end_date']); ?>
                    <?php if ($s['excluded_dates']): ?>
                        <br><small><?php echo esc_html(sprintf(_n('%d date excluded', '%d dates excluded', count($s['excluded_dates']), 'azure-plugin'), count($s['excluded_dates']))); ?></small>
                    <?php endif; ?>
                </td>
                <td><?php echo esc_html($mapping_label($s['mapping_id'])); ?></td>
                <td>
                    <?php if ($s['status'] === 'active' && $state_text === 'no changes'): ?>
                        <span style="color:#1f6e2a;"><?php esc_html_e('In sync', 'azure-plugin'); ?></span>
                    <?php else: ?>
                        <span style="color:#996800;"><?php echo esc_html($s['status'] !== 'active' ? $s['status'] . ($is_series_admin && $s['last_error'] !== '' ? ': ' . $s['last_error'] : '') : $state_text); ?></span>
                    <?php endif; ?>
                </td>
                <td>
                    <a class="button button-small" href="<?php echo esc_url(Azure_Calendar_Series_Admin::page_url(array('edit' => $s['id']))); ?>"><?php esc_html_e('Edit', 'azure-plugin'); ?></a>
                    <a class="button button-small button-link-delete" href="<?php echo esc_url(Azure_Calendar_Series_Admin::page_url(array('delete' => $s['id']))); ?>"><?php esc_html_e('Delete', 'azure-plugin'); ?></a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>
<?php endif; ?>

</div>
