<?php
if (!defined('ABSPATH')) {
    exit;
}

$volunteer_admin = current_user_can('manage_options');
$volunteer_loaded = class_exists('Azure_Volunteer_Signup');
if (!$volunteer_admin && (!$volunteer_loaded || !Azure_Volunteer_Signup::user_can_manage_sheets())) {
    wp_die(esc_html__('You cannot manage sign-ups.', 'azure-plugin'), 403);
}
?>

<?php if (empty($GLOBALS['azure_tab_mode'])): ?>
<div class="wrap">
    <h1><span class="dashicons dashicons-groups"></span> <?php _e('Volunteer Sign Up', 'azure-plugin'); ?></h1>
<?php endif; ?>

<?php
if ($volunteer_admin && class_exists('Azure_Home_Screen')) {
    Azure_Home_Screen::render_module_switch('volunteer', __('Volunteer sign-up sheets.', 'azure-plugin'));
}
if (!$volunteer_loaded) {
    if (empty($GLOBALS['azure_tab_mode'])) {
        echo '</div>';
    }
    return;
}
$all_sheets = Azure_Volunteer_Signup::user_can_manage_all_sheets();
$sheets = array_filter((array) Azure_Volunteer_Signup::get_sheets(), array('Azure_Volunteer_Signup', 'user_can_manage_sheet'));
$pta_events = array_filter(Azure_Volunteer_Signup::get_pta_events_for_dropdown(), function ($event) {
    return Azure_Volunteer_Signup::can_link_event($event['id']);
});
$recurring_series = $all_sheets ? Azure_Volunteer_Signup::get_recurring_series_for_dropdown() : array();

if ($volunteer_admin):
$reminder = Azure_Volunteer_Signup::reminder_settings();
$reminder_rows = !empty($reminder['schedule']) ? $reminder['schedule'] : array(array('amount' => 2, 'unit' => 'hours'));
if (!empty($_GET['volunteer_reminder']) && $_GET['volunteer_reminder'] === 'saved'):
?>
<div class="notice notice-success is-dismissible" style="margin: 15px 0;"><p><?php esc_html_e('Reminder settings saved.', 'azure-plugin'); ?></p></div>
<?php endif; ?>

<div style="background:#fff; border:1px solid #ccd0d4; padding:12px 16px; margin: 8px 0 16px;">
    <form method="post">
        <?php wp_nonce_field('azure_volunteer_reminder_settings'); ?>
        <input type="hidden" name="azure_volunteer_reminder_settings" value="1" />
        <label for="azure-vs-reminder-enabled" style="font-weight:600;">
            <input type="checkbox" name="volunteer_reminder_enabled" id="azure-vs-reminder-enabled" value="1" <?php checked(!empty($reminder['enabled'])); ?> />
            <?php esc_html_e('Send email reminder to volunteers', 'azure-plugin'); ?>
        </label>
        <div id="azure-vs-reminder-when" style="margin:8px 0 0 24px;<?php echo empty($reminder['enabled']) ? 'display:none;' : ''; ?>">
            <div id="azure-vs-reminder-list">
                <?php foreach ($reminder_rows as $row): ?>
                <div class="azure-vs-reminder-row" style="margin:0 0 6px;">
                    <select name="volunteer_reminder_amount[]" aria-label="<?php esc_attr_e('How long before the shift', 'azure-plugin'); ?>">
                        <?php for ($n = 1; $n <= 30; $n++): ?>
                            <option value="<?php echo (int) $n; ?>" <?php selected((int) $row['amount'], $n); ?>><?php echo (int) $n; ?></option>
                        <?php endfor; ?>
                    </select>
                    <select name="volunteer_reminder_unit[]" aria-label="<?php esc_attr_e('Hours or days', 'azure-plugin'); ?>">
                        <option value="hours" <?php selected($row['unit'], 'hours'); ?>><?php esc_html_e('hours', 'azure-plugin'); ?></option>
                        <option value="days" <?php selected($row['unit'], 'days'); ?>><?php esc_html_e('days', 'azure-plugin'); ?></option>
                    </select>
                    <span class="description"><?php esc_html_e('before the shift', 'azure-plugin'); ?></span>
                    <button type="button" class="button-link azure-vs-reminder-remove" style="margin-left:8px;"><?php esc_html_e('Remove', 'azure-plugin'); ?></button>
                </div>
                <?php endforeach; ?>
            </div>
            <button type="button" class="button" id="azure-vs-reminder-add"><?php esc_html_e('Add reminder', 'azure-plugin'); ?></button>
        </div>
        <p style="margin:12px 0 0;">
            <label for="azure-vs-teen-contact" style="font-weight:600;"><?php esc_html_e('Teen volunteer questions email', 'azure-plugin'); ?></label><br />
            <input type="email" class="regular-text" name="volunteer_teen_contact" id="azure-vs-teen-contact"
                value="<?php echo esc_attr(class_exists('Azure_Settings') ? (string) Azure_Settings::get_setting('volunteer_teen_contact', '') : ''); ?>"
                placeholder="<?php echo esc_attr(get_option('admin_email')); ?>" />
            <span class="description"><?php esc_html_e('Shown next to the training checkbox on teen sign-ups. Leave blank to use the site admin email.', 'azure-plugin'); ?></span>
        </p>
        <button type="submit" class="button button-primary" style="margin-top:8px;"><?php esc_html_e('Save', 'azure-plugin'); ?></button>
    </form>
    <p class="description" style="margin:8px 0 0;">
        <?php
        printf(
            /* translators: %s: admin URL of the email message editor */
            esc_html__('One hourly check sends each reminder once, when the shift enters that window. For example, 2 days and then 2 hours. Edit the wording under %s.', 'azure-plugin'),
            '<a href="' . esc_url(admin_url('admin.php?page=azure-plugin-emails&tab=messages')) . '">' . esc_html__('Emails → Messages', 'azure-plugin') . '</a>'
        );
        ?>
    </p>
</div>
<script>
(function () {
    var enabled = document.getElementById('azure-vs-reminder-enabled');
    var when = document.getElementById('azure-vs-reminder-when');
    var list = document.getElementById('azure-vs-reminder-list');
    var add = document.getElementById('azure-vs-reminder-add');
    if (!enabled || !when || !list || !add) return;
    function syncRemove() {
        var rows = list.querySelectorAll('.azure-vs-reminder-row');
        Array.prototype.forEach.call(rows, function (row) {
            var button = row.querySelector('.azure-vs-reminder-remove');
            if (button) button.style.display = rows.length > 1 ? '' : 'none';
        });
    }
    enabled.addEventListener('change', function () {
        when.style.display = enabled.checked ? '' : 'none';
    });
    add.addEventListener('click', function () {
        var rows = list.querySelectorAll('.azure-vs-reminder-row');
        if (!rows.length || rows.length >= 8) return;
        var clone = rows[0].cloneNode(true);
        var amount = clone.querySelector('[name="volunteer_reminder_amount[]"]');
        var unit = clone.querySelector('[name="volunteer_reminder_unit[]"]');
        if (amount) amount.value = '2';
        if (unit) unit.value = 'hours';
        list.appendChild(clone);
        syncRemove();
    });
    list.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('.azure-vs-reminder-remove') : null;
        if (!button) return;
        var rows = list.querySelectorAll('.azure-vs-reminder-row');
        if (rows.length <= 1) return;
        var row = button.closest('.azure-vs-reminder-row');
        if (row) row.remove();
        syncRemove();
    });
    syncRemove();
})();
</script>
<?php endif; ?>

<?php if ($all_sheets): ?>
<p class="description" style="margin: 8px 0 16px;">
    <?php _e('Create a single sheet, or a recurring template that copies itself onto every event in an Outlook series. Each occurrence gets its own sheet and its own signups. Series are grouped and start collapsed. Edit or Delete on the series row changes every date, including dates you edited on their own. Expand a series and use the buttons on one date to change only that event.', 'azure-plugin'); ?>
</p>
<?php endif; ?>

<div class="azure-module-content">
    <div class="azure-action-row" style="margin-bottom: 16px;">
        <button type="button" class="button button-primary" id="azure-vs-new-sheet">
            <span class="dashicons dashicons-plus-alt2"></span> <?php _e('New Sign-Up Sheet', 'azure-plugin'); ?>
        </button>
        <?php if ($all_sheets): ?>
        <button type="button" class="button" id="azure-vs-new-recurring-sheet">
            <span class="dashicons dashicons-plus-alt2"></span> <?php _e('Recurring Sign-Up Sheet', 'azure-plugin'); ?>
        </button>
        <?php endif; ?>
    </div>

    <?php if (empty($sheets)): ?>
        <p><?php _e('No sign-up sheets yet. Create one above.', 'azure-plugin'); ?></p>
    <?php else: ?>
    <table class="wp-list-table widefat fixed striped">
        <thead>
            <tr>
                <th style="width:22%;"><?php _e('Title', 'azure-plugin'); ?></th>
                <th><?php _e('Type', 'azure-plugin'); ?></th>
                <th><?php _e('Assigned event', 'azure-plugin'); ?></th>
                <th><?php _e('Event Date', 'azure-plugin'); ?></th>
                <th><?php _e('Location', 'azure-plugin'); ?></th>
                <th><?php _e('Activities', 'azure-plugin'); ?></th>
                <th><?php _e('Status', 'azure-plugin'); ?></th>
                <th><?php _e('Shortcode', 'azure-plugin'); ?></th>
                <th style="width:150px;"><?php _e('Actions', 'azure-plugin'); ?></th>
            </tr>
        </thead>
        <tbody>
        <?php
        $sheet_stats = function ($sheet) {
            $acts = Azure_Volunteer_Signup::get_activities($sheet->id);
            $spots = 0;
            $filled = 0;
            foreach ($acts as $a) {
                $spots += (int) $a->spots_needed;
                $filled += Azure_Volunteer_Signup::count_signups($a->id);
            }
            return array(count($acts), $filled, $spots);
        };
        $format_sheet_date = function ($value) {
            if (!$value) {
                return '—';
            }
            return date_i18n(get_option('date_format'), strtotime($value));
        };
        $groups = Azure_Volunteer_Signup::group_sheets_for_list($sheets);
        foreach ($groups as $group):
            $is_series = $all_sheets && $group['kind'] === 'series';
            $parent = $group['template'] ? $group['template'] : null;
            $children = $group['sheets'];
            $series_key = '';
            if ($is_series) {
                $series_key = $parent ? 't' . (int) $parent->id : 't' . (int) ($children[0]->template_id ?? 0);
            }

            if ($is_series && $parent):
                $roles = 0;
                $filled = 0;
                $spots = 0;
                $stat_sheets = $children ? $children : array($parent);
                foreach ($stat_sheets as $stat_sheet) {
                    list($role_count, $filled_count, $spot_count) = $sheet_stats($stat_sheet);
                    $roles += $role_count;
                    $filled += $filled_count;
                    $spots += $spot_count;
                }
                $dates = array();
                foreach ($children as $child) {
                    if (!empty($child->event_date)) {
                        $dates[] = (string) $child->event_date;
                    }
                }
                sort($dates);
                if (count($dates) > 1) {
                    $date_label = $format_sheet_date($dates[0]) . ' – ' . $format_sheet_date($dates[count($dates) - 1]);
                } elseif (count($dates) === 1) {
                    $date_label = $format_sheet_date($dates[0]);
                } else {
                    $date_label = '—';
                }
                $child_count = count($children);
                $health = Azure_Volunteer_Signup::series_health($parent);
                $health_note = '';
                if ($health['in_series'] === 0) {
                    $health_note = __('No upcoming dates in the linked Outlook series.', 'azure-plugin');
                } elseif ($health['missing'] > 0) {
                    $health_note = sprintf(
                        /* translators: %d: number of dates */
                        _n('%d upcoming date has no sign-up sheet.', '%d upcoming dates have no sign-up sheet.', $health['missing'], 'azure-plugin'),
                        $health['missing']
                    );
                }
            ?>
            <tr class="azure-vs-series" data-series="<?php echo esc_attr($series_key); ?>">
                <td>
                    <?php if ($child_count > 0): ?>
                        <button type="button" class="button-link azure-vs-series-toggle" data-series="<?php echo esc_attr($series_key); ?>" aria-expanded="false">
                            <span class="azure-vs-series-caret" aria-hidden="true">▸</span>
                            <span class="screen-reader-text"><?php esc_html_e('Expand series', 'azure-plugin'); ?></span>
                        </button>
                    <?php endif; ?>
                    <strong><?php echo esc_html($parent->title); ?></strong>
                    <?php if ($health_note !== ''): ?>
                        <div class="azure-vs-series-warning">
                            <?php echo esc_html($health_note); ?>
                            <button type="button" class="button-link azure-vs-edit-sheet" data-id="<?php echo esc_attr($parent->id); ?>" data-apply-series="1" data-reconnect="1"><?php esc_html_e('Reconnect', 'azure-plugin'); ?></button>
                        </div>
                    <?php endif; ?>
                </td>
                <td><?php echo esc_html__('Series', 'azure-plugin'); ?></td>
                <td><?php echo esc_html(sprintf(_n('%d event', '%d events', $child_count, 'azure-plugin'), $child_count)); ?></td>
                <td><?php echo esc_html($date_label); ?></td>
                <td><?php echo $parent->event_location ? esc_html($parent->event_location) : '—'; ?></td>
                <td><?php echo (int) $roles; ?> <?php _e('roles', 'azure-plugin'); ?> — <?php echo (int) $filled; ?>/<?php echo (int) $spots; ?> <?php _e('filled', 'azure-plugin'); ?></td>
                <td>
                    <span class="azure-vs-status-badge <?php echo esc_attr($parent->status); ?>">
                        <?php echo $parent->status === 'open' ? __('Open', 'azure-plugin') : __('Closed', 'azure-plugin'); ?>
                    </span>
                </td>
                <td><input type="text" readonly value='[volunteer_signup id="<?php echo esc_attr($parent->id); ?>"]' onclick="this.select();" class="code" style="width:100%;font-size:11px;" /></td>
                <td>
                    <button type="button" class="button button-small azure-vs-edit-sheet" data-id="<?php echo esc_attr($parent->id); ?>" data-apply-series="1" title="<?php esc_attr_e('Edit every date in this series', 'azure-plugin'); ?>">
                        <span class="dashicons dashicons-edit" style="font-size:14px;width:14px;height:14px;line-height:14px;vertical-align:middle;"></span>
                    </button>
                    <button type="button" class="button button-small button-link-delete azure-vs-delete-sheet" data-id="<?php echo esc_attr($parent->id); ?>" data-series-delete="1" title="<?php esc_attr_e('Delete every sign-up in this series', 'azure-plugin'); ?>">
                        <span class="dashicons dashicons-trash" style="font-size:14px;width:14px;height:14px;line-height:14px;vertical-align:middle;"></span>
                    </button>
                </td>
            </tr>
            <?php elseif ($is_series && !empty($children)): ?>
            <tr class="azure-vs-series" data-series="<?php echo esc_attr($series_key); ?>">
                <td>
                    <button type="button" class="button-link azure-vs-series-toggle" data-series="<?php echo esc_attr($series_key); ?>" aria-expanded="false">
                        <span class="azure-vs-series-caret" aria-hidden="true">▸</span>
                        <span class="screen-reader-text"><?php esc_html_e('Expand series', 'azure-plugin'); ?></span>
                    </button>
                    <strong><?php echo esc_html($children[0]->title); ?></strong>
                </td>
                <td><?php echo esc_html__('Series', 'azure-plugin'); ?></td>
                <td><?php echo esc_html(sprintf(_n('%d event', '%d events', count($children), 'azure-plugin'), count($children))); ?></td>
                <td>—</td>
                <td>—</td>
                <td>—</td>
                <td>—</td>
                <td>—</td>
                <td>
                    <button type="button" class="button button-small azure-vs-edit-sheet" data-id="<?php echo esc_attr($children[0]->id); ?>" data-apply-series="1" title="<?php esc_attr_e('Edit every date in this series', 'azure-plugin'); ?>">
                        <span class="dashicons dashicons-edit" style="font-size:14px;width:14px;height:14px;line-height:14px;vertical-align:middle;"></span>
                    </button>
                    <button type="button" class="button button-small button-link-delete azure-vs-delete-sheet" data-id="<?php echo esc_attr($children[0]->id); ?>" data-series-delete="1" title="<?php esc_attr_e('Delete every sign-up in this series', 'azure-plugin'); ?>">
                        <span class="dashicons dashicons-trash" style="font-size:14px;width:14px;height:14px;line-height:14px;vertical-align:middle;"></span>
                    </button>
                </td>
            </tr>
            <?php endif;

            $rows = $children;
            foreach ($rows as $s):
                list($role_count, $filled, $spots) = $sheet_stats($s);
                $row_class = $is_series ? 'azure-vs-series-child' : '';
                $row_title = (string) $s->title;
                $linked_for_title = (int) ($s->pta_event_id ?? 0);
                if ($is_series && $linked_for_title && function_exists('get_the_title')) {
                    $event_title = get_the_title($linked_for_title);
                    if ($event_title) {
                        $row_title = $event_title;
                    }
                }
            ?>
            <tr class="<?php echo esc_attr($row_class); ?>" <?php echo $is_series ? 'data-series="' . esc_attr($series_key) . '" hidden' : ''; ?>>
                <td class="<?php echo $is_series ? 'azure-vs-series-child-title' : ''; ?>"><strong><?php echo esc_html($row_title); ?></strong></td>
                <td><?php echo $is_series ? esc_html__('Event', 'azure-plugin') : esc_html__('Single', 'azure-plugin'); ?></td>
                <td><?php
                    $linked = (int) ($s->pta_event_id ?? 0);
                    if ($linked && function_exists('get_the_title') && get_the_title($linked)) {
                        $url = get_permalink($linked);
                        echo $url
                            ? '<a href="' . esc_url($url) . '">' . esc_html(get_the_title($linked)) . '</a>'
                            : esc_html(get_the_title($linked));
                    } else {
                        echo '—';
                    }
                ?></td>
                <td><?php echo esc_html($format_sheet_date($s->event_date)); ?></td>
                <td><?php echo $s->event_location ? esc_html($s->event_location) : '—'; ?></td>
                <td><?php echo (int) $role_count; ?> <?php _e('roles', 'azure-plugin'); ?> — <?php echo (int) $filled; ?>/<?php echo (int) $spots; ?> <?php _e('filled', 'azure-plugin'); ?></td>
                <td>
                    <span class="azure-vs-status-badge <?php echo esc_attr($s->status); ?>">
                        <?php echo $s->status === 'open' ? __('Open', 'azure-plugin') : __('Closed', 'azure-plugin'); ?>
                    </span>
                </td>
                <td><input type="text" readonly value='[volunteer_signup id="<?php echo esc_attr($s->id); ?>"]' onclick="this.select();" class="code" style="width:100%;font-size:11px;" /></td>
                <td>
                    <button type="button" class="button button-small azure-vs-edit-sheet" data-id="<?php echo esc_attr($s->id); ?>">
                        <span class="dashicons dashicons-edit" style="font-size:14px;width:14px;height:14px;line-height:14px;vertical-align:middle;"></span>
                    </button>
                    <a class="button button-small" href="<?php echo esc_url(Azure_Volunteer_Signup::export_url($s->id)); ?>" title="<?php esc_attr_e('Download sign-ups (CSV)', 'azure-plugin'); ?>">
                        <span class="dashicons dashicons-download" style="font-size:14px;width:14px;height:14px;line-height:14px;vertical-align:middle;"></span>
                    </a>
                    <button type="button" class="button button-small button-link-delete azure-vs-delete-sheet" data-id="<?php echo esc_attr($s->id); ?>">
                        <span class="dashicons dashicons-trash" style="font-size:14px;width:14px;height:14px;line-height:14px;vertical-align:middle;"></span>
                    </button>
                </td>
            </tr>
            <?php endforeach;
        endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>

<!-- Sheet Editor Modal -->
<div id="azure-vs-modal" class="azure-vs-modal-overlay" style="display:none;">
    <div class="azure-vs-modal-content">
        <div class="azure-vs-modal-header">
            <h2 id="azure-vs-modal-title"><?php _e('New Sign-Up Sheet', 'azure-plugin'); ?></h2>
            <button type="button" class="azure-vs-modal-close">&times;</button>
        </div>
        <div class="azure-vs-modal-body">
            <input type="hidden" id="azure-vs-sheet-id" value="0" />
            <input type="hidden" id="azure-vs-is-recurring" value="0" />
            <input type="hidden" id="azure-vs-apply-series" value="0" />
            <input type="hidden" id="azure-vs-orig-series-key" value="" />
            <div id="azure-vs-reconnect-help" class="notice notice-warning inline" style="display:none;margin:0 0 12px;">
                <p><?php _e('Pick the Outlook series these sign-ups belong to. Saving adds a sheet for each date in that series and deletes sheets, and their signups, for dates that are not in it.', 'azure-plugin'); ?></p>
            </div>
            <p id="azure-vs-recurring-help" class="description" style="display:none;margin:0 0 12px;">
                <?php _e('Pick any event in the series (for example Grade 1 Math Adventures). We copy this sheet onto every matching event. Later Outlook dates get a new sheet automatically. Saving the series row afterwards replaces every date, including dates you changed on their own.', 'azure-plugin'); ?>
            </p>
            <table class="form-table">
                <tr>
                    <th><label for="azure-vs-title"><?php _e('Title', 'azure-plugin'); ?></label></th>
                    <td><input type="text" id="azure-vs-title" class="regular-text" /></td>
                </tr>
                <tr>
                    <th><label for="azure-vs-description"><?php _e('Description', 'azure-plugin'); ?></label></th>
                    <td><textarea id="azure-vs-description" rows="2" class="large-text"></textarea></td>
                </tr>
                <?php
                $vs_grades = class_exists('Azure_Product_Fields_Module')
                    ? Azure_Product_Fields_Module::get_grade_options()
                    : array('PreK', 'K', '1', '2', '3', '4', '5');
                $vs_teachers = class_exists('Azure_Product_Fields_Module')
                    ? Azure_Product_Fields_Module::get_teacher_options()
                    : array();
                ?>
                <tr>
                    <th><label for="azure-vs-grade"><?php _e('Grade', 'azure-plugin'); ?></label></th>
                    <td>
                        <select id="azure-vs-grade">
                            <option value=""><?php _e('Any grade', 'azure-plugin'); ?></option>
                            <?php foreach ($vs_grades as $grade_option): ?>
                                <option value="<?php echo esc_attr($grade_option); ?>"><?php echo esc_html($grade_option); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php _e('Leave this on Any grade unless the sheet is only for one grade. Used on both single and recurring sheets.', 'azure-plugin'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="azure-vs-teacher"><?php _e('Teacher', 'azure-plugin'); ?></label></th>
                    <td>
                        <?php if ($vs_teachers): ?>
                            <select id="azure-vs-teacher">
                                <option value=""><?php _e('Any teacher', 'azure-plugin'); ?></option>
                                <?php foreach ($vs_teachers as $teacher_option): ?>
                                    <option value="<?php echo esc_attr($teacher_option); ?>"><?php echo esc_html($teacher_option); ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <input type="text" id="azure-vs-teacher" class="regular-text" value="" placeholder="<?php esc_attr_e('Any teacher', 'azure-plugin'); ?>" />
                        <?php endif; ?>
                        <p class="description"><?php _e('Leave blank for a general sheet such as Carnival. A teacher limits it to families in that class.', 'azure-plugin'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php _e('Assign to an event', 'azure-plugin'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" id="azure-vs-assign-event" value="1" />
                            <?php _e('Assign to an event', 'azure-plugin'); ?>
                        </label>
                        <p class="description"><?php _e('When assigned, this sign-up appears on the event page.', 'azure-plugin'); ?></p>
                    </td>
                </tr>
                <tr class="azure-vs-event-fields" style="display:none;">
                    <th><label for="azure-vs-pta-event"><?php _e('Event', 'azure-plugin'); ?></label></th>
                    <td>
                        <select id="azure-vs-pta-event" class="regular-text">
                            <option value="0"><?php _e('— Select an event —', 'azure-plugin'); ?></option>
                            <optgroup label="<?php esc_attr_e('Recurring series', 'azure-plugin'); ?>" id="azure-vs-series-events">
                                <?php foreach ($recurring_series as $ev):
                                    $count = (int) ($ev['count'] ?? 0);
                                    $when = !empty($ev['date']) ? date_i18n('M j, Y', strtotime($ev['date'])) : '';
                                    $label = $ev['title'];
                                    if ($when !== '') {
                                        $label .= ' — ' . sprintf(
                                            /* translators: 1: next date, 2: number of dates in the series */
                                            _n('next %1$s, %2$d date', 'next %1$s, %2$d dates', $count, 'azure-plugin'),
                                            $when,
                                            $count
                                        );
                                    }
                                ?>
                                    <option value="<?php echo esc_attr($ev['id']); ?>"
                                            data-recurring="1"
                                            data-series-key="<?php echo esc_attr($ev['series_key'] ?? ''); ?>"
                                            data-date="<?php echo esc_attr($ev['date']); ?>"
                                            data-location="<?php echo esc_attr($ev['location'] ?? ''); ?>"
                                    ><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                            <optgroup label="<?php esc_attr_e('Single events', 'azure-plugin'); ?>" id="azure-vs-single-events">
                                <?php foreach ($pta_events as $ev): ?>
                                    <option value="<?php echo esc_attr($ev['id']); ?>"
                                            data-date="<?php echo esc_attr($ev['date']); ?>"
                                            data-location="<?php echo esc_attr($ev['location'] ?? ''); ?>"
                                    ><?php echo esc_html($ev['title']); ?><?php echo !empty($ev['date']) ? ' (' . esc_html(date_i18n('M j', strtotime($ev['date']))) . ')' : ''; ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                            <?php if ($volunteer_admin || current_user_can('publish_posts')): ?>
                            <option value="__new__"><?php _e('Create new event…', 'azure-plugin'); ?></option>
                            <?php endif; ?>
                        </select>
                        <p id="azure-vs-no-series" class="description" style="display:none;"><?php _e('No recurring Outlook events are synced yet. Sync a calendar that has a repeating event, then pick that series here.', 'azure-plugin'); ?></p>
                    </td>
                </tr>
                <tr class="azure-vs-new-event-fields" style="display:none;">
                    <th><label for="azure-vs-new-event-title"><?php _e('New event title', 'azure-plugin'); ?></label></th>
                    <td>
                        <input type="text" id="azure-vs-new-event-title" class="regular-text" />
                        <p class="description"><?php _e('Leave blank to use the sign-up title. Date and location below become the new event.', 'azure-plugin'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="azure-vs-event-date"><?php _e('Event Date', 'azure-plugin'); ?></label></th>
                    <td><input type="datetime-local" id="azure-vs-event-date" /></td>
                </tr>
                <tr>
                    <th><label for="azure-vs-event-location"><?php _e('Event Location', 'azure-plugin'); ?></label></th>
                    <td><input type="text" id="azure-vs-event-location" class="regular-text" /></td>
                </tr>
                <tr>
                    <th><label for="azure-vs-status"><?php _e('Status', 'azure-plugin'); ?></label></th>
                    <td>
                        <select id="azure-vs-status">
                            <option value="open"><?php _e('Open', 'azure-plugin'); ?></option>
                            <option value="closed"><?php _e('Closed', 'azure-plugin'); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th><?php _e('Group Signups', 'azure-plugin'); ?></th>
                    <td>
                        <label for="azure-vs-allow-group">
                            <input type="checkbox" id="azure-vs-allow-group" value="1" />
                            <?php _e('Enable Group Signups', 'azure-plugin'); ?>
                        </label>
                        <p class="description"><?php _e('Lets one person sign up several people (family and friends) for a role. They show as "Jamie × 4" and take four spaces.', 'azure-plugin'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php _e('Teen Volunteers', 'azure-plugin'); ?></th>
                    <td>
                        <label for="azure-vs-allow-teen">
                            <input type="checkbox" id="azure-vs-allow-teen" value="1" />
                            <?php _e('Allow Teen Volunteer signups', 'azure-plugin'); ?>
                        </label>
                        <p class="description"><?php _e('Visitors who aren\'t signed in can sign up as a teen volunteer with just an email address, after confirming they are 13 or older and will complete the LWSD volunteer training. Each teen signs up only themselves, even with group signups on. Their email is kept until June 30 and never added to newsletters.', 'azure-plugin'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="azure-vs-donate-url"><?php _e('Donate after sign-up', 'azure-plugin'); ?></label></th>
                    <td>
                        <input type="url" id="azure-vs-donate-url" class="regular-text" placeholder="https://" />
                        <p class="description"><?php _e('Donation page link, for example a page with [pta-donate]. Tick "Ask to donate" on the activities that should show a donate button straight after someone signs up.', 'azure-plugin'); ?></p>
                        <p>
                            <label for="azure-vs-donate-label"><?php _e('Button text', 'azure-plugin'); ?></label>
                            <input type="text" id="azure-vs-donate-label" class="regular-text" placeholder="<?php esc_attr_e('Donate to bulbs', 'azure-plugin'); ?>" />
                        </p>
                        <p>
                            <label for="azure-vs-donate-amounts"><?php _e('Amounts ($)', 'azure-plugin'); ?></label>
                            <input type="text" id="azure-vs-donate-amounts" class="regular-text" placeholder="<?php echo esc_attr(Azure_Volunteer_Signup::DEFAULT_DONATE_AMOUNTS); ?>" />
                            <span class="description"><?php printf(esc_html__('Whole dollars from $%1$d to $%2$d, separated by commas.', 'azure-plugin'), Azure_Volunteer_Signup::DONATE_MIN, Azure_Volunteer_Signup::DONATE_MAX); ?></span>
                        </p>
                    </td>
                </tr>
            </table>

            <h3><?php _e('Activities / Roles', 'azure-plugin'); ?></h3>
            <p class="description"><?php _e('Add volunteer roles. Start and end times are Pacific Time and combine with the event date.', 'azure-plugin'); ?></p>
            <div class="azure-vs-activity-headings">
                <span><?php esc_html_e('Activity', 'azure-plugin'); ?></span>
                <span><?php esc_html_e('Start', 'azure-plugin'); ?></span>
                <span><?php esc_html_e('End', 'azure-plugin'); ?></span>
                <span><?php esc_html_e('Spots', 'azure-plugin'); ?></span>
                <span><?php esc_html_e('Description', 'azure-plugin'); ?></span>
                <span><?php esc_html_e('Ask to donate', 'azure-plugin'); ?></span>
            </div>
            <div id="azure-vs-activities-list"></div>
            <button type="button" class="button" id="azure-vs-add-activity">
                <span class="dashicons dashicons-plus-alt2" style="font-size:14px;width:14px;height:14px;line-height:20px;vertical-align:middle;"></span> <?php _e('Add Activity', 'azure-plugin'); ?>
            </button>
        </div>
        <div class="azure-vs-modal-footer">
            <button type="button" class="button button-primary" id="azure-vs-save-sheet"><?php _e('Save Sheet', 'azure-plugin'); ?></button>
            <button type="button" class="button azure-vs-modal-close"><?php _e('Cancel', 'azure-plugin'); ?></button>
        </div>
    </div>
</div>

<script>
jQuery(function($) {
    var activityIdx = 0;

    function timeFromMysql(dt) {
        if (!dt) return '';
        var m = String(dt).match(/(\d{2}:\d{2})/);
        return m ? m[1] : '';
    }

    function addActivityRow(data) {
        data = data || {};
        var id = data.id || 0;
        var name = data.name || '';
        var desc = data.description || '';
        var spots = data.spots_needed || 1;
        var start = timeFromMysql(data.slot_start);
        var end = timeFromMysql(data.slot_end);
        var html = '<div class="azure-vs-activity-row" data-idx="' + activityIdx + '">' +
            '<input type="hidden" class="act-id" value="' + id + '" />' +
            '<input type="text" class="act-name regular-text" placeholder="<?php esc_attr_e('Activity name', 'azure-plugin'); ?>" value="' + $('<div>').text(name).html() + '" />' +
            '<input type="time" class="act-start" value="' + start + '" title="<?php esc_attr_e('Start (Pacific)', 'azure-plugin'); ?>" />' +
            '<input type="time" class="act-end" value="' + end + '" title="<?php esc_attr_e('End (Pacific)', 'azure-plugin'); ?>" />' +
            '<input type="number" class="act-spots" min="1" value="' + spots + '" title="<?php esc_attr_e('Spots needed', 'azure-plugin'); ?>" />' +
            '<input type="text" class="act-desc" placeholder="<?php esc_attr_e('Description (optional)', 'azure-plugin'); ?>" value="' + $('<div>').text(desc).html() + '" />' +
            '<label class="act-donate-wrap" title="<?php esc_attr_e('Show the donate button after someone signs up for this', 'azure-plugin'); ?>"><input type="checkbox" class="act-donate" value="1"' + (parseInt(data.donate_prompt, 10) === 1 ? ' checked' : '') + ' /> <span class="screen-reader-text"><?php esc_html_e('Ask to donate', 'azure-plugin'); ?></span></label>' +
            '<button type="button" class="button button-link-delete azure-vs-remove-activity" title="<?php esc_attr_e('Remove', 'azure-plugin'); ?>">&times;</button>' +
            '</div>';
        $('#azure-vs-activities-list').append(html);
        activityIdx++;
    }

    $('#azure-vs-add-activity').on('click', function() { addActivityRow(); });
    $(document).on('click', '.azure-vs-remove-activity', function() { $(this).closest('.azure-vs-activity-row').remove(); });

    function syncEventFields() {
        var assign = $('#azure-vs-assign-event').is(':checked');
        $('.azure-vs-event-fields').toggle(assign);
        var choice = $('#azure-vs-pta-event').val();
        $('.azure-vs-new-event-fields').toggle(assign && choice === '__new__');
    }

    function setRecurringMode(on) {
        $('#azure-vs-is-recurring').val(on ? '1' : '0');
        $('#azure-vs-recurring-help').toggle(!!on);
        $('#azure-vs-series-events').toggle(!!on);
        $('#azure-vs-single-events').toggle(!on);
        $('#azure-vs-no-series').toggle(!!on && $('#azure-vs-series-events option').length === 0);
        if (on) {
            $('#azure-vs-assign-event').prop('checked', true).prop('disabled', true);
            $('#azure-vs-pta-event option[value="__new__"]').hide();
            var selected = $('#azure-vs-pta-event option:selected');
            if (selected.attr('data-recurring') !== '1') {
                $('#azure-vs-pta-event').val(0);
            }
        } else {
            $('#azure-vs-assign-event').prop('disabled', false);
            $('#azure-vs-pta-event option[value="__new__"]').show();
            if ($('#azure-vs-pta-event option:selected').attr('data-recurring') === '1') {
                $('#azure-vs-pta-event').val(0);
            }
        }
        syncEventFields();
    }

    function openModal(editId, recurring, applySeries, reconnect) {
        activityIdx = 0;
        $('#azure-vs-apply-series').val(applySeries ? '1' : '0');
        $('#azure-vs-orig-series-key').val('');
        $('#azure-vs-reconnect-help').hide();
        $('#azure-vs-activities-list').empty();
        $('#azure-vs-sheet-id').val(0);
        $('#azure-vs-title').val('');
        $('#azure-vs-description').val('');
        $('#azure-vs-grade').val('');
        $('#azure-vs-teacher').val('');
        $('#azure-vs-assign-event').prop('checked', false);
        $('#azure-vs-pta-event').val(0);
        $('#azure-vs-new-event-title').val('');
        $('#azure-vs-event-date').val('');
        $('#azure-vs-event-location').val('');
        $('#azure-vs-status').val('open');
        $('#azure-vs-allow-group').prop('checked', false);
        $('#azure-vs-allow-teen').prop('checked', false);
        $('#azure-vs-donate-url, #azure-vs-donate-label, #azure-vs-donate-amounts').val('');
        setRecurringMode(!!recurring);
        var newTitle = recurring
            ? '<?php echo esc_js(__('New Recurring Sign-Up Sheet', 'azure-plugin')); ?>'
            : '<?php echo esc_js(__('New Sign-Up Sheet', 'azure-plugin')); ?>';
        $('#azure-vs-modal-title').text(editId ? '<?php echo esc_js(__('Edit Sign-Up Sheet', 'azure-plugin')); ?>' : newTitle);

        if (editId) {
            $.get(ajaxurl, { action: 'azure_volunteer_get_sheet', sheet_id: editId, nonce: azure_plugin_ajax.nonce }, function(res) {
                if (!res.success) return;
                var s = res.data.sheet;
                $('#azure-vs-sheet-id').val(s.id);
                $('#azure-vs-title').val(s.title);
                $('#azure-vs-description').val(s.description || '');
                $('#azure-vs-grade').val(s.grade || '');
                var teacher = s.teacher || '';
                var $teacher = $('#azure-vs-teacher');
                if ($teacher.is('select') && teacher && !$teacher.find('option').filter(function() { return this.value === teacher; }).length) {
                    $teacher.append($('<option>').attr('value', teacher).text(teacher));
                }
                $teacher.val(teacher);
                var eventId = parseInt(s.pta_event_id || s.tec_event_id || 0, 10);
                $('#azure-vs-assign-event').prop('checked', eventId > 0);
                if (eventId > 0 && $('#azure-vs-pta-event option[value="' + eventId + '"]').length === 0) {
                    var label = res.data.event_title || ('Event #' + eventId);
                    $('#azure-vs-pta-event').append(
                        $('<option>').attr('value', eventId).text(label)
                    );
                }
                $('#azure-vs-pta-event').val(eventId > 0 ? String(eventId) : 0);
                $('#azure-vs-new-event-title').val('');
                if (s.event_date) {
                    var d = s.event_date.replace(' ', 'T').substring(0, 16);
                    $('#azure-vs-event-date').val(d);
                }
                $('#azure-vs-event-location').val(s.event_location || '');
                $('#azure-vs-status').val(s.status);
                $('#azure-vs-allow-group').prop('checked', parseInt(s.allow_group, 10) === 1);
                $('#azure-vs-allow-teen').prop('checked', parseInt(s.allow_teen, 10) === 1);
                $('#azure-vs-donate-url').val(s.donate_url || '');
                $('#azure-vs-donate-label').val(s.donate_label || '');
                $('#azure-vs-donate-amounts').val(s.donate_amounts || '');
                setRecurringMode(!!res.data.is_template);
                var seriesFound = false;
                if (res.data.is_template && s.series_key) {
                    $('#azure-vs-orig-series-key').val(s.series_key);
                    $('#azure-vs-pta-event option[data-series-key]').each(function() {
                        if ($(this).attr('data-series-key') === s.series_key) {
                            $('#azure-vs-pta-event').val($(this).val());
                            seriesFound = true;
                        }
                    });
                }
                if (res.data.is_template && (reconnect || !seriesFound)) {
                    if (!seriesFound) {
                        $('#azure-vs-pta-event').val(0);
                    }
                    $('#azure-vs-reconnect-help').show();
                }
                if (res.data.is_instance) {
                    $('#azure-vs-modal-title').text('<?php echo esc_js(__('Edit this event’s sign-up', 'azure-plugin')); ?>');
                } else if (res.data.is_template) {
                    $('#azure-vs-apply-series').val('1');
                    $('#azure-vs-modal-title').text('<?php echo esc_js(__('Edit series', 'azure-plugin')); ?>');
                }
                syncEventFields();
                (res.data.activities || []).forEach(function(a) { addActivityRow(a); });
            });
        } else {
            addActivityRow();
        }

        $('#azure-vs-modal').show();
    }

    $('#azure-vs-new-sheet').on('click', function() { openModal(0, false); });
    $('#azure-vs-new-recurring-sheet').on('click', function() { openModal(0, true); });
    $(document).on('click', '.azure-vs-edit-sheet', function() {
        openModal($(this).data('id'), false, $(this).attr('data-apply-series') === '1', $(this).attr('data-reconnect') === '1');
    });
    $(document).on('click', '.azure-vs-modal-close', function() { $('#azure-vs-modal').hide(); });
    $('#azure-vs-modal').on('click', function(e) { if (e.target === this) $(this).hide(); });

    $('#azure-vs-save-sheet').on('click', function() {
        var $btn = $(this);
        var activities = [];
        $('#azure-vs-activities-list .azure-vs-activity-row').each(function() {
            var name = $(this).find('.act-name').val();
            if (!name) return;
            activities.push({
                id: $(this).find('.act-id').val() || 0,
                name: name,
                description: $(this).find('.act-desc').val(),
                spots_needed: $(this).find('.act-spots').val() || 1,
                slot_start: $(this).find('.act-start').val() || '',
                slot_end: $(this).find('.act-end').val() || '',
                donate_prompt: $(this).find('.act-donate').is(':checked') ? 1 : 0
            });
        });

        var eventDate = $('#azure-vs-event-date').val();
        if (eventDate) {
            eventDate = eventDate.replace('T', ' ') + ':00';
        }

        if ($('#azure-vs-is-recurring').val() === '1') {
            var recEv = $('#azure-vs-pta-event').val();
            var recOpt = $('#azure-vs-pta-event option:selected');
            if (!recEv || recEv === '0' || recEv === '__new__' || recOpt.attr('data-recurring') !== '1') {
                alert('<?php echo esc_js(__('Pick a recurring event series.', 'azure-plugin')); ?>');
                return;
            }
        } else if ($('#azure-vs-assign-event').is(':checked')) {
            var ev = $('#azure-vs-pta-event').val();
            if (!ev || ev === '0') {
                alert('<?php echo esc_js(__('Select an event or choose Create new event.', 'azure-plugin')); ?>');
                return;
            }
        }

        var editingSeries = $('#azure-vs-apply-series').val() === '1' && parseInt($('#azure-vs-sheet-id').val(), 10) > 0;
        var pickedKey = $('#azure-vs-pta-event option:selected').attr('data-series-key') || '';
        var reconnecting = editingSeries && $('#azure-vs-is-recurring').val() === '1'
            && pickedKey !== '' && pickedKey !== $('#azure-vs-orig-series-key').val();

        if (reconnecting) {
            $btn.prop('disabled', true);
            $.post(ajaxurl, {
                action: 'azure_volunteer_series_preview',
                nonce: azure_plugin_ajax.nonce,
                sheet_id: $('#azure-vs-sheet-id').val(),
                pta_event_id: $('#azure-vs-pta-event').val()
            }, function(res) {
                $btn.prop('disabled', false);
                if (!res.success) {
                    alert(res.data || 'Error');
                    return;
                }
                var p = res.data;
                var msg = '<?php echo esc_js(__('Reconnect this series to the selected Outlook series?', 'azure-plugin')); ?>'
                    + '\n\n' + '<?php echo esc_js(__('Sheets added:', 'azure-plugin')); ?> ' + p.add
                    + '\n' + '<?php echo esc_js(__('Sheets kept:', 'azure-plugin')); ?> ' + p.keep
                    + '\n' + '<?php echo esc_js(__('Sheets deleted:', 'azure-plugin')); ?> ' + p.remove;
                if (p.signups > 0) {
                    msg += '\n\n' + '<?php echo esc_js(__('Signups on deleted sheets are removed:', 'azure-plugin')); ?> ' + p.signups;
                }
                msg += '\n\n' + '<?php echo esc_js(__('Every date also takes the title, roles and details from this series. Calendar events are not changed.', 'azure-plugin')); ?>';
                if (confirm(msg)) {
                    doSave();
                }
            }).fail(function() {
                $btn.prop('disabled', false);
                alert('Network error.');
            });
            return;
        }

        if (editingSeries && !confirm('<?php echo esc_js(__('This updates every date in the series, including dates you edited on their own. Calendar events are not changed. Continue?', 'azure-plugin')); ?>')) {
            return;
        }
        doSave();

        function doSave() {
        $btn.prop('disabled', true).text('<?php echo esc_js(__('Saving...', 'azure-plugin')); ?>');
        $.post(ajaxurl, {
            action: 'azure_volunteer_save_sheet',
            nonce: azure_plugin_ajax.nonce,
            sheet_id: $('#azure-vs-sheet-id').val(),
            title: $('#azure-vs-title').val(),
            description: $('#azure-vs-description').val(),
            grade: $('#azure-vs-grade').val() || '',
            teacher: $('#azure-vs-teacher').val() || '',
            assign_to_event: $('#azure-vs-assign-event').is(':checked') ? 1 : 0,
            pta_event_id: $('#azure-vs-pta-event').val() || 0,
            new_event_title: $('#azure-vs-new-event-title').val() || '',
            event_date: eventDate,
            event_location: $('#azure-vs-event-location').val(),
            status: $('#azure-vs-status').val(),
            allow_group: $('#azure-vs-allow-group').is(':checked') ? 1 : 0,
            allow_teen: $('#azure-vs-allow-teen').is(':checked') ? 1 : 0,
            donate_url: $('#azure-vs-donate-url').val(),
            donate_label: $('#azure-vs-donate-label').val(),
            donate_amounts: $('#azure-vs-donate-amounts').val(),
            is_recurring: $('#azure-vs-is-recurring').val() === '1' ? 1 : 0,
            apply_to_series: $('#azure-vs-apply-series').val() === '1' ? 1 : 0,
            activities: JSON.stringify(activities)
        }, function(res) {
            $btn.prop('disabled', false).text('<?php echo esc_js(__('Save Sheet', 'azure-plugin')); ?>');
            if (res.success) {
                if (res.data && res.data.warning) {
                    alert(res.data.warning);
                }
                location.reload();
            } else {
                alert(res.data || 'Error saving sheet.');
            }
        }).fail(function() {
            $btn.prop('disabled', false).text('<?php echo esc_js(__('Save Sheet', 'azure-plugin')); ?>');
            alert('Network error.');
        });
        }
    });

    $(document).on('click', '.azure-vs-delete-sheet', function() {
        var series = $(this).attr('data-series-delete') === '1';
        var msg = series
            ? '<?php echo esc_js(__('Delete every sign-up sheet in this series, and the signups on them? The calendar events stay.', 'azure-plugin')); ?>'
            : '<?php echo esc_js(__('Delete this sign-up sheet and all signups?', 'azure-plugin')); ?>';
        if (!confirm(msg)) return;
        var id = $(this).data('id');
        $.post(ajaxurl, { action: 'azure_volunteer_delete_sheet', nonce: azure_plugin_ajax.nonce, sheet_id: id, series: series ? 1 : 0 }, function(res) {
            if (res.success) location.reload();
            else alert(res.data || 'Error');
        });
    });

    var editFromUrl = <?php echo (int) (isset($_GET['edit_sheet']) ? $_GET['edit_sheet'] : 0); ?>;
    if (editFromUrl) {
        openModal(editFromUrl);
    }

    $('#azure-vs-assign-event').on('change', syncEventFields);
    $('#azure-vs-pta-event').on('change', function() {
        syncEventFields();
        var $opt = $(this).find(':selected');
        if ($opt.val() === '__new__' || $opt.val() === '0') {
            return;
        }
        var date = $opt.data('date') || '';
        var location = $opt.data('location') || '';
        if (date) {
            var dt = date.replace(' ', 'T').substring(0, 16);
            $('#azure-vs-event-date').val(dt);
        }
        if (location) {
            $('#azure-vs-event-location').val(location);
        }
    });

    $(document).on('click', '.azure-vs-series-toggle', function() {
        var key = $(this).attr('data-series');
        var open = $(this).attr('aria-expanded') === 'true';
        $(this).attr('aria-expanded', open ? 'false' : 'true');
        $(this).find('.azure-vs-series-caret').text(open ? '▸' : '▾');
        $('tr.azure-vs-series-child[data-series="' + key + '"]').prop('hidden', open);
    });
});
</script>

<style>
.azure-vs-status-badge {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 3px;
    font-size: 12px;
    font-weight: 600;
}
.azure-vs-status-badge.open { background: #d4edda; color: #155724; }
.azure-vs-status-badge.closed { background: #f8d7da; color: #721c24; }
.azure-vs-series-toggle { text-decoration: none; margin-right: 4px; }
.azure-vs-series-child-title { padding-left: 28px !important; }
tr.azure-vs-series { background: #f6f7f7; }
.azure-vs-series-warning { margin-top: 4px; color: #8a5a00; font-size: 12px; }
.azure-vs-series-warning .button-link { font-size: 12px; margin-left: 4px; }
tr.azure-vs-series-child[hidden] { display: none !important; }

.azure-vs-modal-overlay {
    position: fixed; top: 0; left: 0; right: 0; bottom: 0;
    background: rgba(0,0,0,0.5); z-index: 100000;
    display: flex; align-items: center; justify-content: center;
}
.azure-vs-modal-content {
    background: #fff; border-radius: 8px; width: 780px; max-width: 95vw;
    max-height: 85vh; display: flex; flex-direction: column;
    box-shadow: 0 4px 20px rgba(0,0,0,0.3);
}
.azure-vs-modal-header {
    padding: 16px 20px; border-bottom: 1px solid #ddd;
    display: flex; justify-content: space-between; align-items: center;
}
.azure-vs-modal-header h2 { margin: 0; font-size: 18px; }
.azure-vs-modal-close {
    background: none; border: none; font-size: 22px; cursor: pointer; padding: 0;
    width: 28px; height: 28px; line-height: 28px; text-align: center;
}
.azure-vs-modal-body { padding: 16px 20px; overflow-y: auto; flex: 1; }
.azure-vs-modal-body .form-table th { padding: 10px 10px 10px 0; width: 130px; }
.azure-vs-modal-body .form-table td { padding: 8px 0; }
.azure-vs-modal-body h3 { margin: 20px 0 4px; }
.azure-vs-modal-footer {
    padding: 14px 20px; border-top: 1px solid #ddd;
    display: flex; gap: 10px; justify-content: flex-end;
    background: #f6f7f7;
    border-radius: 0 0 8px 8px;
}

.azure-vs-activity-headings {
    display: flex; gap: 6px; align-items: center;
    font-size: 11px; text-transform: uppercase; color: #646970;
    letter-spacing: 0.03em; margin-top: 8px;
}
.azure-vs-activity-headings span:nth-child(1) { width: 28%; min-width: 140px; }
.azure-vs-activity-headings span:nth-child(2),
.azure-vs-activity-headings span:nth-child(3) { width: 110px; }
.azure-vs-activity-headings span:nth-child(4) { width: 60px; }
.azure-vs-activity-headings span:nth-child(5) { width: 22%; min-width: 120px; }
.azure-vs-activity-headings span:nth-child(6) { width: 90px; }
.azure-vs-activity-row .act-donate-wrap { width: 90px; text-align: center; }
.azure-vs-activity-row {
    display: flex; gap: 6px; align-items: center;
    margin-bottom: 6px; padding: 6px 0; flex-wrap: wrap;
}
.azure-vs-activity-row .act-name { width: 28%; min-width: 140px; }
.azure-vs-activity-row .act-desc { width: 22%; min-width: 120px; }
.azure-vs-activity-row .act-start,
.azure-vs-activity-row .act-end { width: 110px; }
.azure-vs-activity-row .act-spots { width: 60px; }
.azure-vs-activity-row input[type="text"],
.azure-vs-activity-row input[type="number"],
.azure-vs-activity-row input[type="time"] {
    font-size: 13px;
}
</style>

<?php if (empty($GLOBALS['azure_tab_mode'])): ?>
</div>
<?php endif; ?>
