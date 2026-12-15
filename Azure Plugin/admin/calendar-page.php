<?php
if (!defined('ABSPATH')) {
    exit;
}

if (!current_user_can('manage_options') && !current_user_can('pta_calendar_embed')) {
    wp_die(esc_html__('You do not have permission to publish calendars.', 'azure-plugin'), 403);
}
$enabled_calendars = Azure_Settings::get_setting('calendar_embed_enabled_calendars', array());
$calendar_authenticated = class_exists('Azure_Calendar_Connections') && class_exists('Azure_Calendar_Series_Auth') && Azure_Calendar_Series_Auth::is_ready();
$mailbox_calendars = $calendar_authenticated ? Azure_Calendar_Connections::available_calendars() : array();

$calendars_by_mailbox = array();
foreach ($mailbox_calendars as $calendar) {
    $mb = $calendar['mailbox_email'] ?? Azure_Calendar_Connections::primary_mailbox();
    $calendars_by_mailbox[$mb][] = $calendar;
}

?>
<?php if (empty($GLOBALS['azure_tab_mode'])): ?>
<div class="wrap">
    <h1>PTA Tools - Calendar Embed</h1>
<?php endif; ?>

    <div class="azure-calendar-dashboard">
        <?php if (empty($calendars_by_mailbox)): ?>
            <div class="notice notice-warning inline"><p><?php esc_html_e('No calendars are available for embedding. Contact an administrator.', 'azure-plugin'); ?></p></div>
        <?php else: ?>
        <div class="calendar-list-section">
            <h2><span class="dashicons dashicons-calendar-alt"></span> Available Calendars from Mailboxes</h2>
            <p class="description">Select the calendars you want to enable for embedding.</p>

            <?php foreach ($calendars_by_mailbox as $mailbox_email => $calendars): ?>
            <h3 style="margin-top:20px;"><?php echo esc_html($mailbox_email); ?></h3>
            <div class="calendars-grid">
                <?php foreach ($calendars as $calendar):
                    $embed_enabled = Azure_Calendar_Connections::is_embed_enabled($enabled_calendars, $mailbox_email, $calendar['id']);
                ?>
                <div class="calendar-item" data-calendar-id="<?php echo esc_attr($calendar['id']); ?>" data-mailbox-email="<?php echo esc_attr($mailbox_email); ?>">
                    <div class="calendar-header">
                        <div class="calendar-title-section">
                        <h3><?php echo esc_html($calendar['name']); ?></h3>
                            <label class="calendar-enable-toggle">
                                <input type="checkbox"
                                       class="calendar-embed-toggle"
                                       data-calendar-id="<?php echo esc_attr($calendar['id']); ?>"
                                       data-calendar-name="<?php echo esc_attr($calendar['name']); ?>"
                                       data-mailbox-email="<?php echo esc_attr($mailbox_email); ?>"
                                       <?php checked($embed_enabled); ?> />
                                <span>Enable for embedding</span>
                            </label>
                        </div>
                        <div class="calendar-actions">
                            <button type="button" class="button button-small preview-calendar"
                                    data-calendar-id="<?php echo esc_attr($calendar['id']); ?>"
                                    data-mailbox-email="<?php echo esc_attr($mailbox_email); ?>">
                                Preview
                            </button>
                        </div>
                    </div>

                    <div class="calendar-info">
                        <p><strong>Calendar ID:</strong> <code class="selectable-text"><?php echo esc_html($calendar['id']); ?></code></p>
                        <?php if (isset($calendar['description']) && !empty($calendar['description'])): ?>
                        <p><strong>Description:</strong> <?php echo esc_html($calendar['description']); ?></p>
                        <?php endif; ?>

                        <div class="calendar-shortcodes">
                            <h4>Shortcodes for embedding:</h4>
                            <div class="shortcode-examples">
                                <div class="shortcode">
                                    <label>Calendar View:</label>
                                    <input type="text" readonly
                                           value='[azure_calendar email="<?php echo esc_attr($mailbox_email); ?>" id="<?php echo esc_attr($calendar['id']); ?>" view="month"]'
                                           onclick="this.select();" class="shortcode-input">
                                </div>
                                <div class="shortcode">
                                    <label>Events List:</label>
                                    <input type="text" readonly
                                           value='[azure_calendar_events email="<?php echo esc_attr($mailbox_email); ?>" id="<?php echo esc_attr($calendar['id']); ?>" limit="10"]'
                                           onclick="this.select();" class="shortcode-input">
                                    <p class="description">Add <code>include_signups="true"</code> to show volunteer spots on this list, such as 0/2. The month calendar is unchanged.</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <!-- Shortcode Documentation -->
        <div class="calendar-shortcodes-section">
            <h2>Calendar Shortcodes</h2>

            <div class="shortcode-documentation">
                <div class="shortcode-example">
                    <h4>Full Calendar Display</h4>
                    <code>[azure_calendar id="calendar_id" view="month" height="600px"]</code>

                    <h5>Basic Parameters:</h5>
                    <ul>
                        <li><code>id</code> - Required. The calendar ID from above</li>
                        <li><code>email</code> - Shared mailbox email (e.g., calendar@domain.com)</li>
                        <li><code>view</code> - month, week, day, list (default: month)</li>
                        <li><code>height</code> - CSS height value (default: 600px)</li>
                        <li><code>width</code> - CSS width value (default: 100%)</li>
                        <li><code>timezone</code> - Override default timezone</li>
                        <li><code>max_events</code> - Maximum events to show (default: 100)</li>
                        <li><code>show_weekends</code> - true/false (default: true)</li>
                        <li><code>first_day</code> - 0 = Sunday, 1 = Monday (default: 0)</li>
                        <li><code>time_format</code> - 12h or 24h (default: 24h)</li>
                    </ul>

                    <h5>Time Range Parameters (for week/day views):</h5>
                    <ul>
                        <li><code>slot_min_time</code> - Start time for day/week views (default: 08:00:00)</li>
                        <li><code>slot_max_time</code> - End time for day/week views (default: 18:00:00)</li>
                        <li><code>slot_duration</code> - Duration of each time slot (default: 00:30:00)</li>
                    </ul>

                    <h5>Example with Time Range:</h5>
                    <code>[azure_calendar email="calendar@domain.com" id="calendar_id" view="week" slot_min_time="08:00:00" slot_max_time="18:00:00"]</code>
                    <p class="description">This limits the week view to show only 8am - 6pm, hiding empty early morning and late evening hours.</p>
                </div>

                <div class="shortcode-example">
                    <h4>Events List</h4>
                    <code>[azure_calendar_events id="calendar_id" limit="10" format="list"]</code>

                    <h5>Parameters:</h5>
                    <ul>
                        <li><code>id</code> - Required. The calendar ID</li>
                        <li><code>email</code> - Shared mailbox email (e.g., calendar@domain.com)</li>
                        <li><code>limit</code> - Number of events to show (default: 10)</li>
                        <li><code>format</code> - list, grid, compact (default: list)</li>
                        <li><code>upcoming_only</code> - true/false (default: true)</li>
                        <li><code>show_dates</code> - true/false (default: true)</li>
                        <li><code>show_times</code> - true/false (default: true)</li>
                        <li><code>show_location</code> - true/false (default: true)</li>
                        <li><code>show_description</code> - true/false (default: false)</li>
                        <li><code>include_signups</code> - true/false (default: false). Shows volunteer spots on this list, such as 0/2. The month calendar is unchanged.</li>
                    </ul>
                </div>
            </div>
        </div>
    </div><!-- End Calendar Dashboard -->

<?php if (empty($GLOBALS['azure_tab_mode'])): ?>
</div><!-- End wrap -->
<?php endif; ?>
<!-- Calendar Preview Modal -->
<div id="calendar-preview-modal" class="modal" style="display: none;">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Calendar Preview</h2>
            <button type="button" class="modal-close">&times;</button>
        </div>
        <div class="modal-body">
            <div id="calendar-preview-container">
                Loading...
            </div>
        </div>
    </div>
</div>
<script>
jQuery(document).ready(function($) {
    // Toggle calendar enable/disable for embedding
    $('.calendar-embed-toggle').change(function() {
        var calendarId = $(this).data('calendar-id');
        var calendarName = $(this).data('calendar-name');
        var mailboxEmail = $(this).data('mailbox-email') || '';
        var enabled = $(this).is(':checked');
        var toggle = $(this).prop('disabled', true);

        $.post(ajaxurl, {
            action: 'azure_toggle_calendar_embed',
            calendar_id: calendarId,
            calendar_name: calendarName,
            mailbox_email: mailboxEmail,
            enabled: enabled,
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (!response.success) {
                alert('❌ Failed to toggle calendar: ' + (response.data || 'Unknown error'));
                toggle.prop('checked', !enabled);
            }
        }).fail(function() {
            toggle.prop('checked', !enabled);
            alert('Could not update this calendar.');
        }).always(function() {
            toggle.prop('disabled', false);
        });
    });

    // Handle calendar preview
    $('.preview-calendar').click(function() {
        var calendarId = $(this).data('calendar-id');
        var mailboxEmail = $(this).data('mailbox-email');
        var modal = $('#calendar-preview-modal');
        var container = $('#calendar-preview-container');

        modal.show();
        container.html('Loading calendar preview...');

        $.post(ajaxurl, {
            action: 'azure_calendar_get_events',
            calendar_id: calendarId,
            mailbox_email: mailboxEmail,
            max_events: 10,
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success) {
                var events = response.data;
                container.html('<h3>Upcoming Events</h3>');

                if (events.length === 0) {
                    container.append('<p>No upcoming events found.</p>');
                } else {
                    var list = $('<ul>').appendTo(container);
                    events.forEach(function(event) {
                        var startDate = new Date(event.start).toLocaleString();
                        var item = $('<li>').appendTo(list);
                        item.append($('<strong>').text(event.title), '<br>', $('<small>').text(startDate));
                        if (event.location) {
                            item.append('<br>', $('<em>').text('Location: ' + event.location));
                        }
                    });
                }
            } else {
                container.text('Failed to load calendar events.');
            }
        }).fail(function() {
            container.text('Failed to load calendar events.');
        });
    });

    // Handle modal close
    $('.modal-close, .modal').click(function(e) {
        if (e.target === this) {
            $('.modal').hide();
        }
    });

});
</script>

<style>
.calendar-list-section {
    background: #fff;
    padding: 20px;
    border: 1px solid #ccd0d4;
    border-radius: 8px;
    margin-bottom: 20px;
}

.calendar-list-section h2 {
    margin-top: 0;
    color: #333;
    display: flex;
    align-items: center;
}

.calendars-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: 20px;
    margin-top: 15px;
}

.calendar-item {
    background: #fff;
    border: 1px solid #ccd0d4;
    border-radius: 8px;
    padding: 20px;
}

.calendar-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    margin-bottom: 15px;
    padding-bottom: 10px;
    border-bottom: 1px solid #eee;
}

.calendar-title-section {
    flex: 1;
}

.calendar-title-section h3 {
    margin: 0 0 8px 0;
    color: #0073aa;
}

.calendar-enable-toggle {
    display: flex;
    align-items: center;
    gap: 5px;
    font-size: 13px;
    color: #666;
    cursor: pointer;
}

.calendar-enable-toggle input[type="checkbox"] {
    margin: 0;
}

.calendar-actions {
    display: flex;
    gap: 5px;
}

.calendar-info p {
    margin: 10px 0;
    font-size: 13px;
}

.calendar-info .selectable-text {
    font-size: 11px;
    cursor: text;
    user-select: all;
    display: inline-block;
    max-width: 100%;
    word-break: break-all;
    overflow-wrap: anywhere;
    background: #f5f5f5;
    border: 1px solid #e5e5e5;
    border-radius: 3px;
    padding: 2px 6px;
    line-height: 1.5;
    vertical-align: middle;
}

.calendar-info p strong {
    display: inline-block;
    min-width: 90px;
    vertical-align: top;
}

.calendar-shortcodes {
    margin-top: 15px;
    padding-top: 15px;
    border-top: 1px solid #eee;
}

.calendar-shortcodes h4 {
    margin: 0 0 10px 0;
    font-size: 13px;
    color: #666;
}

.shortcode-examples .shortcode {
    margin: 8px 0;
}

.shortcode-examples label {
    display: inline-block;
    width: 100px;
    font-size: 12px;
    color: #666;
    vertical-align: top;
    padding-top: 6px;
}

.shortcode-examples .shortcode-input {
    width: calc(100% - 110px);
    font-size: 11px;
    font-family: monospace;
    background: #f9f9f9;
    border: 1px solid #ddd;
    padding: 4px 6px;
    cursor: pointer;
}

.calendar-shortcodes-section {
    background: #fff;
    padding: 20px;
    border: 1px solid #ccd0d4;
    border-radius: 8px;
    margin-top: 20px;
}

.shortcode-documentation {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(400px, 1fr));
    gap: 20px;
}

.shortcode-example {
    border: 1px solid #ddd;
    padding: 15px;
    border-radius: 4px;
    background: #f9f9f9;
}

.shortcode-example h4 {
    margin-top: 0;
    color: #0073aa;
}

.shortcode-example code {
    display: block;
    background: #fff;
    padding: 10px;
    border: 1px solid #ddd;
    border-radius: 4px;
    margin: 10px 0;
    font-size: 13px;
    word-break: break-all;
}

.shortcode-example h5 {
    margin: 15px 0 5px 0;
    color: #333;
}

.shortcode-example ul {
    margin: 0;
    padding-left: 20px;
}

.shortcode-example li {
    margin-bottom: 5px;
    font-size: 13px;
}

/* Modal Styles */
.modal {
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    background: rgba(0,0,0,0.5);
    z-index: 9999;
    display: flex;
    align-items: center;
    justify-content: center;
}

.modal-content {
    background: #fff;
    border-radius: 8px;
    max-width: 800px;
    width: 90%;
    max-height: 80%;
    overflow-y: auto;
}

.modal-header {
    padding: 20px;
    border-bottom: 1px solid #eee;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.modal-header h2 {
    margin: 0;
}

.modal-close {
    background: none;
    border: none;
    font-size: 24px;
    cursor: pointer;
    padding: 0;
    width: 30px;
    height: 30px;
    display: flex;
    align-items: center;
    justify-content: center;
}

.modal-body {
    padding: 20px;
}

</style>
