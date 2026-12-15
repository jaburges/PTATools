<?php
/**
 * Calendar Sync Admin Page
 *
 * Native Outlook → pta_event sync console. Replaces the v3.97-retired
 * TEC integration page and the v3.112 read-only stats placeholder.
 * Provides: stats header, mapping table (add/edit/delete + per-row
 * sync toggle), Sync Now / Repair buttons, and an activity-log
 * powered Recent Sync History panel.
 *
 * Auth (M365 user email + shared mailbox) lives on the Config page;
 * if the user hasn't signed in yet we show a notice + deep link
 * instead of inlining auth here.
 *
 * @package AzurePlugin
 * @since   3.113
 */

if (!defined('ABSPATH')) {
    exit;
}

global $wpdb;

$settings              = Azure_Settings::get_all_settings();
$calendar_user_email   = class_exists('Azure_Calendar_Connections')
    ? Azure_Calendar_Connections::user_email()
    : (string) ($settings['calendar_embed_user_email'] ?? '');
$calendar_mailboxes    = class_exists('Azure_Calendar_Connections')
    ? Azure_Calendar_Connections::mailboxes()
    : array_filter(array((string) ($settings['calendar_embed_mailbox_email'] ?? '')));
$calendar_mailbox      = $calendar_mailboxes[0] ?? '';
// Sync reads through the one shared sign-in (Calendar → Series).
$calendar_authenticated = class_exists('Azure_Calendar_Series_Auth') && Azure_Calendar_Series_Auth::is_ready() && !empty($calendar_mailboxes);

$mapping_manager  = class_exists('Azure_Calendar_Mapping_Manager') ? new Azure_Calendar_Mapping_Manager() : null;
$calendar_mappings = $mapping_manager ? $mapping_manager->get_all_mappings() : array();

$mapping_stats = $mapping_manager ? $mapping_manager->get_mapping_statistics() : array(
    'total' => 0, 'enabled' => 0, 'disabled' => 0, 'scheduled' => 0,
);

$synced_event_count = (int) $wpdb->get_var(
    "SELECT COUNT(*) FROM {$wpdb->posts} p
     INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_outlook_event_id'
     WHERE p.post_type = 'pta_event'
       AND p.post_status = 'publish'
       AND pm.meta_value <> ''"
);

$upcoming_event_count = (int) $wpdb->get_var($wpdb->prepare(
    "SELECT COUNT(*) FROM {$wpdb->posts} p
     INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_EventStartDate'
     WHERE p.post_type = 'pta_event'
       AND p.post_status = 'publish'
       AND pm.meta_value >= %s",
    current_time('mysql')
));

$mappings_table = class_exists('Azure_Database')
    ? Azure_Database::get_table_name('calendar_mappings')
    : $wpdb->prefix . 'azure_calendar_mappings';
$last_sync = $mappings_table
    ? (string) $wpdb->get_var("SELECT MAX(last_sync) FROM {$mappings_table}")
    : '';

$config_url = admin_url('admin.php?page=azure-plugin-system&tab=config');

$frequency_labels = array(
    '15min'      => __('Every 15 min', 'azure-plugin'),
    '30min'      => __('Every 30 min', 'azure-plugin'),
    'hourly'     => __('Hourly', 'azure-plugin'),
    'twicedaily' => __('Twice daily', 'azure-plugin'),
    'daily'      => __('Daily', 'azure-plugin'),
);
?>

<?php if (empty($GLOBALS['azure_tab_mode'])): ?>
<div class="wrap azure-admin-wrap">
    <h1><span class="dashicons dashicons-update"></span> <?php esc_html_e('Calendar Sync', 'azure-plugin'); ?></h1>
<?php endif; ?>

<div class="azure-admin-content">

    <div class="azure-card">
        <h2><?php esc_html_e('Native Calendar Sync', 'azure-plugin'); ?></h2>
        <p>
            <?php esc_html_e('Map Outlook calendars to PTA event categories and pull events directly into pta_event posts. Outlook is the source of truth — any change there overwrites the local copy on the next sync.', 'azure-plugin'); ?>
        </p>
        <p class="description">
            <?php esc_html_e('Recurring series created on the Series tab are the exception: the plugin owns those, and Outlook-side changes to them are flagged on that tab.', 'azure-plugin'); ?>
        </p>
    </div>

    <div class="azure-card ptsa-meetings-shortcode">
        <h2><?php esc_html_e('PTSA meetings shortcode', 'azure-plugin'); ?></h2>
        <p>
            <?php esc_html_e('List every event tagged with the PTSA Meeting category — Board meetings and General meetings — with a link to the event page and any media files attached to it.', 'azure-plugin'); ?>
        </p>
        <p>
            <code id="ptsa-meetings-shortcode">[ptsa-meetings]</code>
            <button type="button" class="button button-small" id="ptsa-meetings-copy"><?php esc_html_e('Copy', 'azure-plugin'); ?></button>
        </p>
        <p class="description">
            <?php esc_html_e('Do not filter on the event title. Tag meetings as “PTSA Meeting” so the list stays accurate when names vary. The plugin creates that category, tags existing Board and General meetings on upgrade, and re-applies the tag on Outlook sync when the title matches. You can also add the category by hand on any other event.', 'azure-plugin'); ?>
        </p>
        <p><strong><?php esc_html_e('Optional attributes', 'azure-plugin'); ?></strong></p>
        <ul>
            <li><code>upcoming="true"</code> — <?php esc_html_e('hide past meetings', 'azure-plugin'); ?></li>
            <li><code>limit="10"</code> — <?php esc_html_e('cap how many events are shown (default: all)', 'azure-plugin'); ?></li>
            <li><code>show_attachments="false"</code> — <?php esc_html_e('hide agenda / minutes / other file links', 'azure-plugin'); ?></li>
            <li><code>show_location="false"</code> — <?php esc_html_e('hide the in-person location', 'azure-plugin'); ?></li>
            <li><code>show_join="false"</code> — <?php esc_html_e('hide the Teams / online meeting URL', 'azure-plugin'); ?></li>
            <li><code>show_time="false"</code> — <?php esc_html_e('date only', 'azure-plugin'); ?></li>
        </ul>
        <p class="description">
            <?php esc_html_e('On each event, use Event Details to set In-person location, a Teams join link, and Attachments (media library). Azure AD users and admins can upload files there. Outlook still fills location and join URL on sync unless you override them.', 'azure-plugin'); ?>
        </p>
    </div>
    <script>
    (function () {
        var btn = document.getElementById('ptsa-meetings-copy');
        var code = document.getElementById('ptsa-meetings-shortcode');
        if (!btn || !code) return;
        btn.addEventListener('click', function () {
            var text = code.textContent || '';
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text);
            } else {
                window.prompt('Copy this shortcode:', text);
            }
        });
    })();
    </script>

    <!-- Stats row -->
    <div class="azure-stat-row" style="display:flex; gap:16px; flex-wrap:wrap; margin:16px 0;">
        <div class="azure-stat-box" style="background:#fff;border:1px solid #ccd0d4;padding:16px;min-width:180px;">
            <span class="azure-stat-number" style="display:block;font-size:28px;font-weight:700;"><?php echo (int) $mapping_stats['total']; ?></span>
            <span class="azure-stat-label"><?php esc_html_e('Calendar mappings', 'azure-plugin'); ?></span>
            <span style="display:block;color:#646970;font-size:12px;margin-top:4px;">
                <?php printf(esc_html__('%d enabled, %d scheduled', 'azure-plugin'), (int) $mapping_stats['enabled'], (int) $mapping_stats['scheduled']); ?>
            </span>
        </div>
        <div class="azure-stat-box" style="background:#fff;border:1px solid #ccd0d4;padding:16px;min-width:180px;">
            <span class="azure-stat-number" style="display:block;font-size:28px;font-weight:700;"><?php echo esc_html(number_format($synced_event_count)); ?></span>
            <span class="azure-stat-label"><?php esc_html_e('Synced events', 'azure-plugin'); ?></span>
        </div>
        <div class="azure-stat-box" style="background:#fff;border:1px solid #ccd0d4;padding:16px;min-width:180px;">
            <span class="azure-stat-number" style="display:block;font-size:28px;font-weight:700;"><?php echo esc_html(number_format($upcoming_event_count)); ?></span>
            <span class="azure-stat-label"><?php esc_html_e('Upcoming pta_event posts', 'azure-plugin'); ?></span>
        </div>
        <div class="azure-stat-box" style="background:#fff;border:1px solid #ccd0d4;padding:16px;min-width:220px;">
            <span class="azure-stat-number" style="display:block;font-size:16px;font-weight:700;">
                <?php echo $last_sync ? esc_html($last_sync) : esc_html__('Never', 'azure-plugin'); ?>
            </span>
            <span class="azure-stat-label"><?php esc_html_e('Last sync', 'azure-plugin'); ?></span>
        </div>
    </div>

    <?php if (!$calendar_authenticated): ?>
        <div class="notice notice-warning inline" style="padding:14px 16px;">
            <p>
                <strong><?php esc_html_e('Microsoft sign-in required.', 'azure-plugin'); ?></strong><br>
                <?php esc_html_e('Calendar Sync reads through the one shared Microsoft sign-in (connected by an administrator on Calendar → Series) and needs at least one shared mailbox on the Config tab. Scheduled syncs are paused until both are in place; nothing is deleted meanwhile.', 'azure-plugin'); ?>
                <a class="button button-primary" style="margin-left:8px;" href="<?php echo esc_url(admin_url('admin.php?page=azure-plugin-calendar&tab=series')); ?>">
                    <?php esc_html_e('Open Calendar → Series', 'azure-plugin'); ?>
                </a>
                <a class="button" style="margin-left:4px;" href="<?php echo esc_url($config_url); ?>">
                    <?php esc_html_e('Shared mailboxes', 'azure-plugin'); ?>
                </a>
            </p>
        </div>
    <?php endif; ?>

    <!-- Calendar Mappings -->
    <div class="azure-card">
        <h2 style="display:flex;align-items:center;gap:8px;">
            <span class="dashicons dashicons-admin-links"></span>
            <?php esc_html_e('Calendar Mappings', 'azure-plugin'); ?>
        </h2>
        <p class="description">
            <?php esc_html_e('Each row maps one Outlook calendar to one or more event categories. Events pulled from that calendar are tagged with the chosen category.', 'azure-plugin'); ?>
        </p>
        <p class="description">
            <?php esc_html_e('Allow MCP control (administrators only, off by default) lets AI assistants connected through PTA Tools MCP create and change recurring series on that calendar. With it off they can still list and preview. People on the Calendar → Series tab are not affected.', 'azure-plugin'); ?>
        </p>
        <?php if (isset($_GET['mcp_saved'])): ?>
            <div class="notice notice-success inline"><p><?php echo $_GET['mcp_saved'] === 'on' ? esc_html__('MCP control turned on for that calendar.', 'azure-plugin') : esc_html__('MCP control turned off for that calendar.', 'azure-plugin'); ?></p></div>
        <?php endif; ?>

        <div class="calendar-mappings-actions" style="display:flex; gap:8px; flex-wrap:wrap; margin:12px 0;">
            <button type="button" class="button button-primary" id="add-calendar-mapping" <?php disabled(!$calendar_authenticated); ?>>
                <span class="dashicons dashicons-plus-alt"></span> <?php esc_html_e('Add Mapping', 'azure-plugin'); ?>
            </button>
            <button type="button" class="button" id="calendar-manual-sync-now-mapping" <?php disabled(!$calendar_authenticated || empty($calendar_mappings)); ?>>
                <span class="dashicons dashicons-update"></span> <?php esc_html_e('Sync Now', 'azure-plugin'); ?>
            </button>
            <button type="button" class="button" id="calendar-repair-metadata-btn" title="<?php esc_attr_e('Backfill missing UTC/timezone/duration meta on existing synced events', 'azure-plugin'); ?>">
                <span class="dashicons dashicons-admin-tools"></span> <?php esc_html_e('Repair Event Metadata', 'azure-plugin'); ?>
            </button>
        </div>

        <div id="sync-progress" style="display:none; margin:8px 0 16px;">
            <p id="sync-status-message" style="margin:0; color:#1d2327;"></p>
        </div>

        <?php if (empty($calendar_mappings)): ?>
            <div class="notice notice-info inline" style="margin:0;">
                <p>
                    <?php esc_html_e('No calendar mappings yet. Click Add Mapping to connect an Outlook calendar to a PTA category.', 'azure-plugin'); ?>
                </p>
            </div>
        <?php else: ?>
            <table class="wp-list-table widefat fixed striped calendar-mappings-table">
                <thead>
                    <tr>
                        <th style="width:70px;"><?php esc_html_e('Sync', 'azure-plugin'); ?></th>
                        <th><?php esc_html_e('Outlook Calendar', 'azure-plugin'); ?></th>
                        <th><?php esc_html_e('Mailbox', 'azure-plugin'); ?></th>
                        <th><?php esc_html_e('PTA Category', 'azure-plugin'); ?></th>
                        <th style="width:180px;"><?php esc_html_e('Schedule', 'azure-plugin'); ?></th>
                        <th style="width:160px;"><?php esc_html_e('Last Sync', 'azure-plugin'); ?></th>
                        <th style="width:150px;" title="<?php esc_attr_e('Let AI assistants (PTA Tools MCP) create and change recurring series on this calendar. Off by default. The Series tab is not affected.', 'azure-plugin'); ?>"><?php esc_html_e('Allow MCP control', 'azure-plugin'); ?></th>
                        <th style="width:160px;"><?php esc_html_e('Actions', 'azure-plugin'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($calendar_mappings as $mapping): ?>
                        <tr data-mapping-id="<?php echo esc_attr($mapping->id); ?>">
                            <td>
                                <label class="switch">
                                    <input type="checkbox"
                                           class="mapping-sync-toggle"
                                           data-mapping-id="<?php echo esc_attr($mapping->id); ?>"
                                           <?php checked(!empty($mapping->sync_enabled)); ?> />
                                    <span class="slider"></span>
                                </label>
                            </td>
                            <td>
                                <?php
                                $label = class_exists('Azure_Calendar_Mapping_Manager')
                                    ? Azure_Calendar_Mapping_Manager::mapping_label($mapping)
                                    : (string) $mapping->outlook_calendar_name;
                                $outlook_title = (string) $mapping->outlook_calendar_name;
                                ?>
                                <strong><?php echo esc_html($label); ?></strong>
                                <?php if ($label !== $outlook_title && $outlook_title !== ''): ?>
                                    <div style="color:#646970;font-size:12px;">
                                        <?php echo esc_html(sprintf(__('Outlook: %s', 'azure-plugin'), $outlook_title)); ?>
                                    </div>
                                <?php endif; ?>
                                <div style="color:#646970;font-size:12px;">
                                    <code><?php echo esc_html($mapping->outlook_calendar_id); ?></code>
                                </div>
                            </td>
                            <td><?php echo esc_html(!empty($mapping->mailbox_email) ? $mapping->mailbox_email : $calendar_mailbox); ?></td>
                            <td>
                                <?php
                                $mode = isset($mapping->mapping_mode) ? $mapping->mapping_mode : 'single';
                                if ($mode === 'rules') {
                                    $rules = Azure_Calendar_Mapping_Manager::decode_category_rules($mapping->category_rules ?? '');
                                    if (empty($rules)) {
                                        echo '<em>' . esc_html__('Many categories (no rules yet)', 'azure-plugin') . '</em>';
                                    } else {
                                        foreach ($rules as $rule) {
                                            $look = $rule['look_in'] === 'body' ? __('body', 'azure-plugin') : ($rule['look_in'] === 'subject_or_body' ? __('subject or body', 'azure-plugin') : __('subject', 'azure-plugin'));
                                            echo '<div style="margin-bottom:4px;"><span class="azure-category-badge" style="display:inline-block;background:#2271b1;color:#fff;padding:2px 8px;border-radius:3px;font-size:12px;">';
                                            echo esc_html($rule['category_name']);
                                            echo '</span> <small style="color:#646970;">';
                                            printf(esc_html__('if “%1$s” in %2$s', 'azure-plugin'), esc_html($rule['term']), esc_html($look));
                                            echo '</small></div>';
                                        }
                                        if (!empty($mapping->category_name)) {
                                            echo '<div><small style="color:#646970;">' . esc_html(sprintf(__('Fallback: %s', 'azure-plugin'), $mapping->category_name)) . '</small></div>';
                                        }
                                    }
                                } else {
                                    ?>
                                <span class="azure-category-badge" style="display:inline-block;background:#2271b1;color:#fff;padding:2px 10px;border-radius:3px;font-size:12px;">
                                    <?php echo esc_html($mapping->category_name); ?>
                                </span>
                                <?php } ?>
                            </td>
                            <td>
                                <?php if (!empty($mapping->schedule_enabled)): ?>
                                    <span class="dashicons dashicons-clock" style="color:#2271b1;"></span>
                                    <?php $freq = $mapping->schedule_frequency ?: 'hourly'; ?>
                                    <?php echo esc_html($frequency_labels[$freq] ?? $freq); ?>
                                    <br>
                                    <small style="color:#646970;">
                                        <?php
                                        printf(
                                            esc_html__('%1$d days back, %2$d days ahead', 'azure-plugin'),
                                            (int) ($mapping->schedule_lookback_days ?? 30),
                                            (int) ($mapping->schedule_lookahead_days ?? 365)
                                        );
                                        ?>
                                    </small>
                                <?php else: ?>
                                    <em style="color:#999;"><?php esc_html_e('Manual only', 'azure-plugin'); ?></em>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($mapping->last_sync): ?>
                                    <?php echo esc_html(date_i18n('M j, Y g:i a', strtotime($mapping->last_sync))); ?>
                                <?php else: ?>
                                    <em style="color:#999;"><?php esc_html_e('Never', 'azure-plugin'); ?></em>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php $mcp_on = Azure_Calendar_Mapping_Manager::mcp_allowed((int) $mapping->id); ?>
                                <?php if (current_user_can('manage_options')): ?>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="mapping-mcp-form" style="margin:0;">
                                        <input type="hidden" name="action" value="azure_calendar_mapping_mcp">
                                        <input type="hidden" name="mapping_id" value="<?php echo esc_attr($mapping->id); ?>">
                                        <input type="hidden" name="allowed" value="<?php echo $mcp_on ? '0' : '1'; ?>">
                                        <?php wp_nonce_field('azure_calendar_mapping_mcp_' . (int) $mapping->id); ?>
                                        <label class="switch" title="<?php echo esc_attr($mcp_on ? __('On: AI assistants may change series here. Click to turn off.', 'azure-plugin') : __('Off: AI assistants can only read and preview series here. Click to turn on.', 'azure-plugin')); ?>">
                                            <input type="checkbox" class="mapping-mcp-toggle" <?php checked($mcp_on); ?> onchange="this.form.submit()">
                                            <span class="slider"></span>
                                        </label>
                                        <span style="font-size:12px;color:#646970;"><?php echo $mcp_on ? esc_html__('On', 'azure-plugin') : esc_html__('Off', 'azure-plugin'); ?></span>
                                    </form>
                                <?php else: ?>
                                    <?php echo $mcp_on ? esc_html__('On', 'azure-plugin') : esc_html__('Off', 'azure-plugin'); ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <button type="button"
                                        class="button button-small edit-mapping"
                                        data-mapping-id="<?php echo esc_attr($mapping->id); ?>">
                                    <?php esc_html_e('Edit', 'azure-plugin'); ?>
                                </button>
                                <button type="button"
                                        class="button button-small button-link-delete delete-mapping"
                                        data-mapping-id="<?php echo esc_attr($mapping->id); ?>">
                                    <?php esc_html_e('Delete', 'azure-plugin'); ?>
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <!-- School district calendar -->
    <div class="azure-card" id="district-calendar">
        <h2 style="display:flex;align-items:center;gap:8px;">
            <span class="dashicons dashicons-welcome-learn-more"></span>
            <?php esc_html_e('School district calendar', 'azure-plugin'); ?>
        </h2>
        <?php
        $district_notice = class_exists('Azure_Calendar_Series_Admin') ? Azure_Calendar_Series_Admin::take_notice() : null;
        $district_url = class_exists('Azure_Calendar_District_Feed') ? Azure_Calendar_District_Feed::url() : '';
        ?>
        <?php if ($district_notice): ?>
            <div class="notice notice-<?php echo esc_attr($district_notice['type'] === 'error' ? 'error' : ($district_notice['type'] === 'warning' ? 'warning' : 'success')); ?> inline"><p><?php echo esc_html($district_notice['message']); ?></p></div>
        <?php endif; ?>
        <p class="description">
            <?php esc_html_e('Optional. The ICS (iCalendar) address of your school district\'s calendar. Series previews then suggest its all-day events (no-school days, breaks, conferences) as dates to exclude, labelled "District calendar". It is read on the server, cached for six hours, and if it cannot be read the preview still works and shows a warning.', 'azure-plugin'); ?>
        </p>
        <?php if (current_user_can('manage_options')): ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                <input type="hidden" name="action" value="azure_calendar_district_url">
                <?php wp_nonce_field('azure_calendar_district_url'); ?>
                <label for="district-url" class="screen-reader-text"><?php esc_html_e('District calendar URL', 'azure-plugin'); ?></label>
                <input type="url" id="district-url" name="district_url" class="large-text" style="max-width:560px;" value="<?php echo esc_attr($district_url); ?>" placeholder="https://www.example-district.org/calendar.ics">
                <button type="submit" class="button button-primary"><?php esc_html_e('Save', 'azure-plugin'); ?></button>
            </form>
            <p class="description"><?php esc_html_e('http://, https:// or webcal:// links. Leave blank to turn it off.', 'azure-plugin'); ?></p>
        <?php else: ?>
            <p><?php echo $district_url !== '' ? esc_html($district_url) : esc_html__('Not set.', 'azure-plugin'); ?></p>
        <?php endif; ?>
    </div>

    <!-- Sync History -->
    <div class="azure-card">
        <h2 style="display:flex;align-items:center;gap:8px;">
            <span class="dashicons dashicons-backup"></span>
            <?php esc_html_e('Recent Sync History', 'azure-plugin'); ?>
            <button type="button" class="button button-small" id="refresh-sync-history" style="margin-left:auto;">
                <span class="dashicons dashicons-update"></span> <?php esc_html_e('Refresh', 'azure-plugin'); ?>
            </button>
        </h2>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th style="width:180px;"><?php esc_html_e('Date / time', 'azure-plugin'); ?></th>
                    <th style="width:110px;"><?php esc_html_e('Type', 'azure-plugin'); ?></th>
                    <th><?php esc_html_e('Calendar(s)', 'azure-plugin'); ?></th>
                    <th style="width:130px;"><?php esc_html_e('Events synced', 'azure-plugin'); ?></th>
                    <th style="width:110px;"><?php esc_html_e('Status', 'azure-plugin'); ?></th>
                </tr>
            </thead>
            <tbody id="sync-history-list">
                <tr>
                    <td colspan="5" style="text-align:center; padding:20px;">
                        <em style="color:#666;"><?php esc_html_e('Loading sync history...', 'azure-plugin'); ?></em>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

</div>

<?php if (empty($GLOBALS['azure_tab_mode'])): ?>
</div>
<?php endif; ?>

<!-- Calendar Mapping Modal -->
<div id="calendar-mapping-modal" class="azure-modal" style="display:none; position:fixed; inset:0; z-index:99999; background:rgba(0,0,0,0.45);">
    <div class="modal-overlay" style="position:absolute; inset:0;"></div>
    <div class="modal-content" style="position:relative; max-width:680px; margin:80px auto; background:#fff; border-radius:6px; padding:0; box-shadow:0 10px 40px rgba(0,0,0,0.2);">
        <div class="modal-header" style="display:flex; align-items:center; justify-content:space-between; padding:14px 20px; border-bottom:1px solid #dcdcde;">
            <h2 id="mapping-modal-title" style="margin:0; font-size:16px;"><?php esc_html_e('Add Calendar Mapping', 'azure-plugin'); ?></h2>
            <button type="button" class="modal-close button-link" style="font-size:22px; line-height:1;">&times;</button>
        </div>
        <form id="calendar-mapping-form" style="padding:18px 20px;">
            <input type="hidden" id="mapping-id" name="mapping_id" value="">

            <table class="form-table" style="margin-top:0;">
                <tr>
                    <th scope="row"><label for="outlook-calendar-select"><?php esc_html_e('Outlook Calendar', 'azure-plugin'); ?></label></th>
                    <td>
                        <select id="outlook-calendar-select" name="outlook_calendar_id" class="regular-text" required>
                            <option value=""><?php esc_html_e('Loading calendars...', 'azure-plugin'); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="mapping-display-name"><?php esc_html_e('Calendar name', 'azure-plugin'); ?></label></th>
                    <td>
                        <input type="text" id="mapping-display-name" name="display_name" class="regular-text"
                               placeholder="<?php esc_attr_e('Art Calendar', 'azure-plugin'); ?>">
                        <p class="description"><?php esc_html_e('Your name for this calendar. Outlook often calls every mailbox calendar “Calendar”, so this is what shows in the table and in newsletter exclude-calendars.', 'azure-plugin'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('How to categorize', 'azure-plugin'); ?></th>
                    <td>
                        <label style="display:block;margin-bottom:6px;">
                            <input type="radio" name="mapping_mode" id="mapping-mode-single" value="single" checked>
                            <?php esc_html_e('Map calendar to a single category', 'azure-plugin'); ?>
                        </label>
                        <label style="display:block;">
                            <input type="radio" name="mapping_mode" id="mapping-mode-rules" value="rules">
                            <?php esc_html_e('Map calendar to many categories', 'azure-plugin'); ?>
                        </label>
                        <p class="description"><?php esc_html_e('Many-categories looks for a term in each event’s subject or body, then assigns that category.', 'azure-plugin'); ?></p>
                    </td>
                </tr>
                <tr id="single-category-row">
                    <th scope="row"><label for="pta-category-select"><?php esc_html_e('PTA Category', 'azure-plugin'); ?></label></th>
                    <td>
                        <select id="pta-category-select" name="category_id" class="regular-text">
                            <option value=""><?php esc_html_e('Loading categories...', 'azure-plugin'); ?></option>
                        </select>
                        <p class="description"><?php esc_html_e('Pick an existing event category, or type a new one below.', 'azure-plugin'); ?></p>
                        <input type="text" id="new-category-name" name="new_category_name" class="regular-text" style="margin-top:6px;"
                               placeholder="<?php esc_attr_e('Or create a new category…', 'azure-plugin'); ?>">
                    </td>
                </tr>
                <tr id="rules-category-row" style="display:none;">
                    <th scope="row"><?php esc_html_e('Term rules', 'azure-plugin'); ?></th>
                    <td>
                        <p class="description"><?php esc_html_e('If an event matches more than one term, it gets every matching category. If none match, the fallback below is used (optional).', 'azure-plugin'); ?></p>
                        <div id="category-rules-list"></div>
                        <p>
                            <button type="button" class="button" id="add-category-rule"><?php esc_html_e('Add rule', 'azure-plugin'); ?></button>
                        </p>
                        <label for="fallback-category-select"><strong><?php esc_html_e('Fallback category', 'azure-plugin'); ?></strong></label>
                        <select id="fallback-category-select" class="regular-text" style="display:block;margin-top:4px;">
                            <option value=""><?php esc_html_e('None — leave unmatched events uncategorized', 'azure-plugin'); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Sync enabled', 'azure-plugin'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" id="sync-enabled-checkbox" checked>
                            <?php esc_html_e('Pull events from this calendar during Sync Now / scheduled syncs.', 'azure-plugin'); ?>
                        </label>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Schedule', 'azure-plugin'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" id="schedule-enabled-checkbox">
                            <?php esc_html_e('Run a dedicated cron for this mapping on its own frequency.', 'azure-plugin'); ?>
                        </label>
                    </td>
                </tr>
                <tr id="schedule-frequency-row" style="display:none;">
                    <th scope="row"><label for="schedule-frequency-select"><?php esc_html_e('Frequency', 'azure-plugin'); ?></label></th>
                    <td>
                        <select id="schedule-frequency-select">
                            <option value="15min"><?php esc_html_e('Every 15 minutes', 'azure-plugin'); ?></option>
                            <option value="30min"><?php esc_html_e('Every 30 minutes', 'azure-plugin'); ?></option>
                            <option value="hourly" selected><?php esc_html_e('Hourly', 'azure-plugin'); ?></option>
                            <option value="twicedaily"><?php esc_html_e('Twice daily', 'azure-plugin'); ?></option>
                            <option value="daily"><?php esc_html_e('Daily', 'azure-plugin'); ?></option>
                        </select>
                    </td>
                </tr>
                <tr id="schedule-daterange-row" style="display:none;">
                    <th scope="row"><?php esc_html_e('Date window', 'azure-plugin'); ?></th>
                    <td>
                        <label>
                            <?php esc_html_e('Look back', 'azure-plugin'); ?>
                            <input type="number" id="schedule-lookback-days" value="30" min="0" max="3650" style="width:80px;">
                            <?php esc_html_e('days', 'azure-plugin'); ?>
                        </label>
                        &nbsp;&nbsp;
                        <label>
                            <?php esc_html_e('Look ahead', 'azure-plugin'); ?>
                            <input type="number" id="schedule-lookahead-days" value="365" min="0" max="3650" style="width:80px;">
                            <?php esc_html_e('days', 'azure-plugin'); ?>
                        </label>
                    </td>
                </tr>
            </table>

            <p style="text-align:right; margin:18px 0 0;">
                <button type="button" class="button" id="cancel-mapping-btn"><?php esc_html_e('Cancel', 'azure-plugin'); ?></button>
                <button type="submit" class="button button-primary" id="save-mapping-btn">
                    <span class="dashicons dashicons-saved"></span> <?php esc_html_e('Save Mapping', 'azure-plugin'); ?>
                </button>
            </p>
        </form>
    </div>
</div>

<style>
.calendar-mappings-table .switch {
    position: relative; display: inline-block; width: 38px; height: 22px;
}
.calendar-mappings-table .switch input { opacity: 0; width: 0; height: 0; }
.calendar-mappings-table .slider {
    position: absolute; cursor: pointer; inset: 0; background-color: #c3c4c7;
    transition: background-color .2s; border-radius: 22px;
}
.calendar-mappings-table .slider:before {
    position: absolute; content: ""; height: 16px; width: 16px; left: 3px; bottom: 3px;
    background-color: #fff; transition: transform .2s; border-radius: 50%;
}
.calendar-mappings-table input:checked + .slider { background-color: #2271b1; }
.calendar-mappings-table input:checked + .slider:before { transform: translateX(16px); }
.azure-status-success { color: #1f6e2a; font-weight: 600; }
.azure-status-failed  { color: #b32d2e; font-weight: 600; }
body.modal-open { overflow: hidden; }
.ptsa-meetings-shortcode code { font-size: 14px; }
.ptsa-meetings-shortcode ul { margin: 0 0 12px 1.2em; }
.ptsa-meetings-shortcode li { margin: 4px 0; }
</style>
