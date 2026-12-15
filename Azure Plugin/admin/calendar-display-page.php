<?php
if (!defined('ABSPATH')) {
    exit;
}

if (!current_user_can('manage_options')) {
    wp_die(esc_html__('Only administrators can change Calendar settings.', 'azure-plugin'), 403);
}
$settings = Azure_Settings::get_all_settings();
$calendar_authenticated = class_exists('Azure_Calendar_Connections') && class_exists('Azure_Calendar_Series_Auth') && Azure_Calendar_Series_Auth::is_ready();
$mailbox_calendars = $calendar_authenticated ? Azure_Calendar_Connections::available_calendars() : array();
$timezones = array(
    'America/New_York' => 'Eastern Time (US & Canada)',
    'America/Chicago' => 'Central Time (US & Canada)',
    'America/Denver' => 'Mountain Time (US & Canada)',
    'America/Los_Angeles' => 'Pacific Time (US & Canada)',
    'America/Phoenix' => 'Arizona',
    'America/Anchorage' => 'Alaska',
    'Pacific/Honolulu' => 'Hawaii',
    'UTC' => 'UTC',
    'Europe/London' => 'London',
    'Europe/Paris' => 'Paris',
    'Europe/Berlin' => 'Berlin',
    'Asia/Tokyo' => 'Tokyo',
    'Asia/Shanghai' => 'Shanghai',
    'Australia/Sydney' => 'Sydney',
);
?>
<div class="azure-admin-content">
    <div class="azure-card">
        <h2><?php esc_html_e('Calendar timezones', 'azure-plugin'); ?></h2>
        <?php foreach ($mailbox_calendars as $calendar): ?>
            <?php $current_tz = $settings['calendar_timezone_' . $calendar['id']] ?? azure_wp_timezone_string(); ?>
            <div class="calendar-settings-form calendar-timezone-setting">
                <label>
                    <strong><?php echo esc_html($calendar['name'] . ' — ' . ($calendar['mailbox_email'] ?? Azure_Calendar_Connections::primary_mailbox())); ?></strong>
                    <select class="calendar-timezone-select">
                        <?php foreach ($timezones as $value => $label): ?>
                            <option value="<?php echo esc_attr($value); ?>" <?php selected($current_tz, $value); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="button" class="button save-calendar-settings" data-calendar-id="<?php echo esc_attr($calendar['id']); ?>">
                    <?php esc_html_e('Save timezone', 'azure-plugin'); ?>
                </button>
            </div>
        <?php endforeach; ?>
        <?php if (!$mailbox_calendars): ?>
            <p><?php esc_html_e('No mailbox calendars are available.', 'azure-plugin'); ?></p>
        <?php endif; ?>
    </div>
        <div class="calendar-settings-section">
            <form method="post" action="">
                <?php wp_nonce_field('azure_plugin_settings'); ?>
                <!-- Display Settings -->
                <div class="calendar-display">
                    <h2>Display Settings</h2>

                    <table class="form-table">
                        <tr>
                            <th scope="row">Default Timezone</th>
                            <td>
                                <select name="calendar_default_timezone">
                                    <?php $current_timezone = $settings['calendar_default_timezone'] ?? azure_wp_timezone_string(); ?>
                                    <?php foreach ($timezones as $value => $label): ?>
                                    <option value="<?php echo esc_attr($value); ?>" <?php selected($current_timezone, $value); ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description">Default timezone for calendar displays</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Default View</th>
                            <td>
                                <select name="calendar_default_view">
                                    <?php
                                    $current_view = $settings['calendar_default_view'] ?? 'month';
                                    $views = array(
                                        'month' => 'Month View',
                                        'week' => 'Week View',
                                        'day' => 'Day View',
                                        'list' => 'List View'
                                    );
                                    ?>
                                    <?php foreach ($views as $value => $label): ?>
                                    <option value="<?php echo esc_attr($value); ?>" <?php selected($current_view, $value); ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description">Default view for calendar displays</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Color Theme</th>
                            <td>
                                <select name="calendar_default_color_theme">
                                    <?php
                                    $current_theme = $settings['calendar_default_color_theme'] ?? 'blue';
                                    $themes = array(
                                        'blue' => 'Blue',
                                        'green' => 'Green',
                                        'red' => 'Red',
                                        'purple' => 'Purple',
                                        'orange' => 'Orange',
                                        'gray' => 'Gray'
                                    );
                                    ?>
                                    <?php foreach ($themes as $value => $label): ?>
                                    <option value="<?php echo esc_attr($value); ?>" <?php selected($current_theme, $value); ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description">Default color theme for calendar events</p>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- Performance Settings -->
                <div class="calendar-performance">
                    <h2>Performance Settings</h2>

                    <table class="form-table">
                        <tr>
                            <th scope="row">Cache Duration</th>
                            <td>
                                <input type="number" name="calendar_cache_duration" value="<?php echo intval($settings['calendar_cache_duration'] ?? 3600); ?>" min="300" max="86400" class="small-text" />
                                <span>seconds</span>
                                <p class="description">How long to cache calendar data (300-86400 seconds)</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Max Events Per Calendar</th>
                            <td>
                                <input type="number" name="calendar_max_events_per_calendar" value="<?php echo intval($settings['calendar_max_events_per_calendar'] ?? 100); ?>" min="10" max="1000" class="small-text" />
                                <span>events</span>
                                <p class="description">Maximum number of events to fetch per calendar (10-1000)</p>
                            </td>
                        </tr>
                    </table>
                </div>

                <p class="submit">
                    <input type="submit" name="azure_plugin_submit" class="button-primary" value="Save Calendar Settings" />
                </p>
            </form>
        </div>

</div>
<script>
jQuery(function ($) {
    $('.save-calendar-settings').click(function() {
        var calendarId = $(this).data('calendar-id');
        var timezone = $(this).closest('.calendar-settings-form').find('.calendar-timezone-select').val();
        var button = $(this).prop('disabled', true);

        $.post(ajaxurl, {
            action: 'azure_save_calendar_timezone',
            calendar_id: calendarId,
            timezone: timezone,
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success) {
                alert('Timezone saved.');
            } else {
                alert('Failed to save timezone: ' + (response.data || 'Unknown error'));
            }
        }).fail(function() {
            alert('Failed to save timezone.');
        }).always(function() {
            button.prop('disabled', false);
        });
    });
});
</script>
<style>
.calendar-timezone-setting {
    margin: 15px 0;
    padding: 10px;
    background: #f9f9f9;
    border-radius: 4px;
}

.calendar-timezone-setting label {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}

.calendar-timezone-select {
    flex: 1;
    min-width: 150px;
}

.calendar-display,
.calendar-performance {
    background: #fff;
    padding: 20px;
    border: 1px solid #ccd0d4;
    border-radius: 8px;
    margin-bottom: 20px;
}

</style>
