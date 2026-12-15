<?php
/**
 * Calendar > Config tab
 *
 * Single landing page for everything a calendar admin has to wire up
 * before the Embed and Sync tabs become useful:
 *
 *   1. Microsoft 365 connection — the M365 account that signs in,
 *      the shared mailbox whose calendars we read, the Authenticate
 *      / Re-auth / Revoke buttons, and a clear status badge.
 *   2. Azure App credentials — either inherited from the global
 *      "Common Credentials" or overridden per-calendar. Includes the
 *      same Test Credentials affordance as the global Config page.
 *   3. Sync defaults — frequency + date window used by the global
 *      cron when at least one mapping has sync_enabled=1.
 *
 * Per-calendar display defaults (timezone, view, theme, cache) stay
 * on the Embed tab because they affect rendering, not connection.
 *
 * @package AzurePlugin
 * @since   3.115
 */

if (!defined('ABSPATH')) {
    exit;
}

$settings = Azure_Settings::get_all_settings();

$use_common      = (bool) ($settings['use_common_credentials'] ?? true);
$cal_user_email  = class_exists('Azure_Calendar_Connections')
    ? Azure_Calendar_Connections::user_email()
    : (string) ($settings['calendar_embed_user_email'] ?? '');
$cal_mailboxes   = class_exists('Azure_Calendar_Connections')
    ? Azure_Calendar_Connections::mailboxes()
    : array_filter(array((string) ($settings['calendar_embed_mailbox_email'] ?? '')));
$cal_mailbox     = $cal_mailboxes[0] ?? '';
$cal_module_on   = !empty($settings['enable_calendar']);

$cal_creds = class_exists('Azure_Settings') ? Azure_Settings::get_credentials('calendar') : array(
    'client_id'     => '',
    'client_secret' => '',
    'tenant_id'     => '',
);

$cal_authenticated = false;
if ($cal_module_on && $cal_user_email && class_exists('Azure_Calendar_Auth')) {
    try {
        $auth_check        = new Azure_Calendar_Auth();
        $cal_authenticated = (bool) $auth_check->has_valid_user_token($cal_user_email);
    } catch (\Throwable $e) {
        $cal_authenticated = false;
    }
}

$show_auth_success = isset($_GET['auth']) && $_GET['auth'] === 'success';

$default_freq      = (string) ($settings['calendar_sync_default_frequency'] ?? 'hourly');
$default_lookback  = (int)    ($settings['calendar_sync_lookback_days']    ?? 30);
$default_lookahead = (int)    ($settings['calendar_sync_lookahead_days']   ?? 365);

$frequency_labels = array(
    '15min'      => __('Every 15 minutes', 'azure-plugin'),
    '30min'      => __('Every 30 minutes', 'azure-plugin'),
    'hourly'     => __('Hourly', 'azure-plugin'),
    'twicedaily' => __('Twice daily', 'azure-plugin'),
    'daily'      => __('Daily', 'azure-plugin'),
);

$tec_active = class_exists('Azure_Event_CPT') && Azure_Event_CPT::tec_plugin_active();
$event_owner = class_exists('Azure_Event_CPT') ? Azure_Event_CPT::get_owner() : 'pta';
$event_source = class_exists('Azure_Event_CPT') ? Azure_Event_CPT::get_data_source() : 'pta';
if (!in_array($event_source, array('tribe', 'pta'), true)) {
    $event_source = $event_owner === 'pta' ? 'pta' : 'tribe';
}
?>

<?php if (empty($GLOBALS['azure_tab_mode'])): ?>
<div class="wrap azure-admin-wrap">
    <h1><span class="dashicons dashicons-admin-generic"></span> <?php esc_html_e('Calendar Config', 'azure-plugin'); ?></h1>
<?php endif; ?>

<div class="azure-admin-content">

    <?php if (!$cal_module_on): ?>
        <div class="notice notice-warning inline" style="padding:14px 16px;">
            <p>
                <strong><?php esc_html_e('Calendar module is disabled.', 'azure-plugin'); ?></strong>
                <?php esc_html_e('Enable the Calendar module from the PTA Tools Config screen, then return here to connect Microsoft 365.', 'azure-plugin'); ?>
                <a class="button" style="margin-left:8px;" href="<?php echo esc_url(admin_url('admin.php?page=azure-plugin')); ?>">
                    <?php esc_html_e('Open Plugin Config', 'azure-plugin'); ?>
                </a>
            </p>
        </div>
    <?php endif; ?>

    <?php if ($show_auth_success): ?>
        <div class="notice notice-success is-dismissible" style="padding:10px 14px;">
            <p><strong><?php esc_html_e('Success!', 'azure-plugin'); ?></strong> <?php esc_html_e('Calendar authorization completed. You can now configure Embed and Sync.', 'azure-plugin'); ?></p>
        </div>
    <?php endif; ?>

    <!-- =========================================================
         0) Event store — PTA Tools, TEC, or both while migrating
         ========================================================= -->
    <div class="azure-card">
        <h2 style="display:flex; align-items:center; gap:8px;">
            <span class="dashicons dashicons-database"></span>
            <?php esc_html_e('Event store', 'azure-plugin'); ?>
        </h2>
        <p class="description">
            <?php esc_html_e('Outlook calendar sync writes events into WordPress. You can keep using The Events Calendar, switch to PTA Tools events, or dual-write both while you migrate.', 'azure-plugin'); ?>
        </p>
        <?php if ($tec_active): ?>
            <div class="notice notice-info inline" style="margin:0 0 12px; padding:10px 14px;">
                <p style="margin:0;">
                    <strong><?php esc_html_e('The Events Calendar is installed.', 'azure-plugin'); ?></strong>
                    <?php esc_html_e('You can stay on it. Migration to PTA Tools is optional.', 'azure-plugin'); ?>
                </p>
            </div>
        <?php else: ?>
            <div class="notice notice-success inline" style="margin:0 0 12px; padding:10px 14px;">
                <p style="margin:0;"><?php esc_html_e('The Events Calendar is not active. Outlook sync uses PTA Tools events.', 'azure-plugin'); ?></p>
            </div>
        <?php endif; ?>

        <form method="post" action="">
            <?php wp_nonce_field('azure_plugin_settings'); ?>
            <table class="form-table">
                <tr>
                    <th scope="row"><?php esc_html_e('Where should Outlook events live?', 'azure-plugin'); ?></th>
                    <td>
                        <fieldset>
                            <label style="display:block; margin-bottom:10px;">
                                <input type="radio" name="pta_calendar_owner" value="pta" <?php checked($event_owner, 'pta'); ?>>
                                <strong><?php esc_html_e('PTA Tools events', 'azure-plugin'); ?></strong>
                                <span class="description" style="display:block; margin-left:22px;">
                                    <?php esc_html_e('Recommended. Calendar, Upcoming, and /event/ URLs use the native PTA Tools store.', 'azure-plugin'); ?>
                                </span>
                            </label>
                            <label style="display:block; margin-bottom:10px;">
                                <input type="radio" name="pta_calendar_owner" value="tec" <?php checked($event_owner, 'tec'); ?> <?php disabled(!$tec_active && $event_owner !== 'tec'); ?>>
                                <strong><?php esc_html_e('The Events Calendar', 'azure-plugin'); ?></strong>
                                <span class="description" style="display:block; margin-left:22px;">
                                    <?php if ($tec_active): ?>
                                        <?php esc_html_e('Stay on TEC. Outlook sync keeps writing tribe_events. PTA Tools will not take over /event/ URLs.', 'azure-plugin'); ?>
                                    <?php else: ?>
                                        <?php esc_html_e('Activate The Events Calendar first if you want to stay on it.', 'azure-plugin'); ?>
                                    <?php endif; ?>
                                </span>
                            </label>
                            <label style="display:block; margin-bottom:10px;">
                                <input type="radio" name="pta_calendar_owner" value="both" class="azure-event-store-both" <?php checked($event_owner, 'both'); ?> <?php disabled(!$tec_active && $event_owner !== 'both'); ?>>
                                <strong><?php esc_html_e('Both (migration)', 'azure-plugin'); ?></strong>
                                <span class="description" style="display:block; margin-left:22px;">
                                    <?php esc_html_e('Dual-write Outlook events to TEC and PTA Tools. Use this while you compare, then switch the site to PTA Tools and deactivate TEC.', 'azure-plugin'); ?>
                                </span>
                            </label>
                        </fieldset>
                    </td>
                </tr>
                <tr class="azure-event-store-reader" <?php echo $event_owner === 'both' ? '' : 'style="display:none;"'; ?>>
                    <th scope="row"><?php esc_html_e('Show events on the site from', 'azure-plugin'); ?></th>
                    <td>
                        <fieldset>
                            <label style="display:block; margin-bottom:8px;">
                                <input type="radio" name="pta_calendar_data_source" value="tribe" <?php checked($event_source, 'tribe'); ?>>
                                <?php esc_html_e('The Events Calendar (until you are ready to cut over)', 'azure-plugin'); ?>
                            </label>
                            <label style="display:block;">
                                <input type="radio" name="pta_calendar_data_source" value="pta" <?php checked($event_source, 'pta'); ?>>
                                <?php esc_html_e('PTA Tools events', 'azure-plugin'); ?>
                            </label>
                        </fieldset>
                    </td>
                </tr>
            </table>
            <p class="submit">
                <button type="submit" name="azure_plugin_submit" class="button button-primary">
                    <?php esc_html_e('Save Event Store', 'azure-plugin'); ?>
                </button>
            </p>
        </form>
    </div>

    <!-- =========================================================
         1) Microsoft 365 connection
         ========================================================= -->
    <div class="azure-card">
        <h2 style="display:flex; align-items:center; gap:8px;">
            <span class="dashicons dashicons-admin-network"></span>
            <?php esc_html_e('Microsoft 365 Connection', 'azure-plugin'); ?>
        </h2>
        <p class="description">
            <?php esc_html_e('The shared mailboxes whose calendars the Embed, Sync and Series tabs use. The Microsoft account that reads and writes them is the one shared sign-in connected on Calendar → Series. Use a separate shared mailbox (not an M365 Group) for any calendar that people need to invite, e.g. math@.', 'azure-plugin'); ?>
        </p>

        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e('Microsoft sign-in', 'azure-plugin'); ?></th>
                <td>
                    <?php
                    $shared = class_exists('Azure_Calendar_Series_Auth') ? Azure_Calendar_Series_Auth::connection() : array('status' => 'disconnected', 'account' => '');
                    $shared_mode = class_exists('Azure_Calendar_Series_Auth') ? Azure_Calendar_Series_Auth::mode() : 'delegated';
                    $series_url = admin_url('admin.php?page=azure-plugin-calendar&tab=series');
                    ?>
                    <?php if ($shared_mode === 'app'): ?>
                        <strong><?php esc_html_e('App-only (application permission)', 'azure-plugin'); ?></strong>
                    <?php elseif ($shared['status'] === 'connected'): ?>
                        <span style="color:#1f6e2a;font-weight:600;"><?php echo esc_html(sprintf(__('Connected as %s', 'azure-plugin'), $shared['account'])); ?></span>
                    <?php elseif ($shared['status'] === 'needs_reconnect'): ?>
                        <span style="color:#b32d2e;font-weight:600;"><?php esc_html_e('Needs reconnecting', 'azure-plugin'); ?></span>
                    <?php else: ?>
                        <span style="color:#b32d2e;font-weight:600;"><?php esc_html_e('Not connected', 'azure-plugin'); ?></span>
                    <?php endif; ?>
                    — <a href="<?php echo esc_url($series_url); ?>"><?php esc_html_e('Manage on Calendar → Series', 'azure-plugin'); ?></a>
                    <p class="description"><?php esc_html_e('Calendar sync, embeds and recurring series all use this one shared sign-in. The older per-user sign-in on this page is retired.', 'azure-plugin'); ?></p>
                    <input type="hidden" id="calendar_embed_user_email" value="<?php echo esc_attr($cal_user_email); ?>">
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="calendar-mailbox-list"><?php esc_html_e('Shared mailboxes', 'azure-plugin'); ?></label>
                </th>
                <td>
                    <div id="calendar-mailbox-list">
                        <?php
                        $mailbox_rows = !empty($cal_mailboxes) ? $cal_mailboxes : array('');
                        foreach ($mailbox_rows as $mb):
                        ?>
                        <p class="calendar-mailbox-row" style="margin:0 0 6px; display:flex; gap:6px; align-items:center;">
                            <input type="email"
                                   class="regular-text calendar-mailbox-input"
                                   value="<?php echo esc_attr($mb); ?>"
                                   placeholder="calendar@yourorg.net"
                                   <?php disabled(!$cal_module_on); ?>>
                            <button type="button" class="button calendar-mailbox-remove" <?php disabled(!$cal_module_on); ?>>&times;</button>
                        </p>
                        <?php endforeach; ?>
                    </div>
                    <p>
                        <button type="button" class="button" id="calendar-mailbox-add" <?php disabled(!$cal_module_on); ?>>
                            <?php esc_html_e('Add mailbox', 'azure-plugin'); ?>
                        </button>
                    </p>
                    <p class="description"><?php esc_html_e('Each address is a shared mailbox the signed-in account can access. Secondary calendars inside one mailbox stay here; inviteable calendars (Math Adventures) need their own mailbox.', 'azure-plugin'); ?></p>
                    <input type="hidden" id="calendar_embed_mailbox_email" value="<?php echo esc_attr($cal_mailbox); ?>">
                    <button type="button" class="button button-primary" id="save-calendar-emails" style="margin-top:6px;" <?php disabled(!$cal_module_on); ?>>
                        <span class="dashicons dashicons-saved"></span> <?php esc_html_e('Save Connection', 'azure-plugin'); ?>
                    </button>
                </td>
            </tr>
            <?php if ($cal_authenticated): ?>
            <tr>
                <th scope="row"><?php esc_html_e('Old sign-in', 'azure-plugin'); ?></th>
                <td>
                    <p class="description"><?php echo esc_html(sprintf(__('The retired per-user sign-in (%s) is no longer used by the Calendar module. Its stored token is shared with the Email module, so it is left in place.', 'azure-plugin'), $cal_user_email)); ?></p>
                </td>
            </tr>
            <?php endif; ?>
        </table>
    </div>

    <!-- =========================================================
         2) Azure App credentials (read-only or override)
         ========================================================= -->
    <div class="azure-card">
        <h2 style="display:flex; align-items:center; gap:8px;">
            <span class="dashicons dashicons-shield"></span>
            <?php esc_html_e('Azure App Credentials', 'azure-plugin'); ?>
        </h2>

        <?php if ($use_common): ?>
            <p class="description">
                <?php
                printf(
                    /* translators: %s = link to global PTA Tools Config */
                    esc_html__('Using common credentials from %s. To give Calendar its own App Registration, switch off "Use Common Credentials" on the main Config screen.', 'azure-plugin'),
                    '<a href="' . esc_url(admin_url('admin.php?page=azure-plugin#credentials-section')) . '">' . esc_html__('PTA Tools Config', 'azure-plugin') . '</a>'
                );
                ?>
            </p>
            <table class="form-table">
                <tr>
                    <th scope="row"><?php esc_html_e('Client ID', 'azure-plugin'); ?></th>
                    <td>
                        <code class="azure-readonly-cred"><?php echo esc_html($cal_creds['client_id'] ?: __('(not set)', 'azure-plugin')); ?></code>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Tenant ID', 'azure-plugin'); ?></th>
                    <td>
                        <code class="azure-readonly-cred"><?php echo esc_html($cal_creds['tenant_id'] ?: 'common'); ?></code>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Client Secret', 'azure-plugin'); ?></th>
                    <td>
                        <code class="azure-readonly-cred"><?php echo $cal_creds['client_secret'] ? esc_html(str_repeat('•', 18)) : esc_html__('(not set)', 'azure-plugin'); ?></code>
                    </td>
                </tr>
            </table>
        <?php else: ?>
            <form method="post" action="">
                <?php wp_nonce_field('azure_plugin_settings'); ?>
                <p class="description">
                    <?php esc_html_e('Common Credentials are disabled — Calendar uses its own Azure App Registration below.', 'azure-plugin'); ?>
                </p>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="calendar_client_id"><?php esc_html_e('Client ID', 'azure-plugin'); ?></label></th>
                        <td>
                            <input type="text" name="calendar_client_id" id="calendar_client_id"
                                   value="<?php echo esc_attr($settings['calendar_client_id'] ?? ''); ?>"
                                   class="regular-text">
                            <p class="description"><?php esc_html_e('Calendar-specific Azure App Registration Client ID.', 'azure-plugin'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="calendar_client_secret"><?php esc_html_e('Client Secret', 'azure-plugin'); ?></label></th>
                        <td>
                            <input type="password" name="calendar_client_secret" id="calendar_client_secret"
                                   value="<?php echo esc_attr($settings['calendar_client_secret'] ?? ''); ?>"
                                   class="regular-text" autocomplete="new-password">
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="calendar_tenant_id"><?php esc_html_e('Tenant ID', 'azure-plugin'); ?></label></th>
                        <td>
                            <input type="text" name="calendar_tenant_id" id="calendar_tenant_id"
                                   value="<?php echo esc_attr($settings['calendar_tenant_id'] ?? 'common'); ?>"
                                   class="regular-text">
                            <p class="description"><?php esc_html_e("Tenant ID, or 'common' for multi-tenant.", 'azure-plugin'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <td colspan="2">
                            <button type="button" class="button test-credentials"
                                    data-client-id-field="calendar_client_id"
                                    data-client-secret-field="calendar_client_secret"
                                    data-tenant-id-field="calendar_tenant_id">
                                <?php esc_html_e('Test Credentials', 'azure-plugin'); ?>
                            </button>
                            <span class="credentials-status"></span>
                        </td>
                    </tr>
                </table>
                <p class="submit">
                    <button type="submit" name="azure_plugin_submit" class="button button-primary">
                        <?php esc_html_e('Save Credentials', 'azure-plugin'); ?>
                    </button>
                </p>
            </form>
        <?php endif; ?>
    </div>

    <!-- =========================================================
         3) Sync defaults
         ========================================================= -->
    <div class="azure-card">
        <h2 style="display:flex; align-items:center; gap:8px;">
            <span class="dashicons dashicons-clock"></span>
            <?php esc_html_e('Sync Defaults', 'azure-plugin'); ?>
        </h2>
        <p class="description">
            <?php esc_html_e('These defaults drive the global Outlook → WordPress cron when at least one mapping has Sync enabled. Per-mapping schedules on the Sync tab override the global cadence.', 'azure-plugin'); ?>
        </p>
        <form method="post" action="">
            <?php wp_nonce_field('azure_plugin_settings'); ?>
            <table class="form-table">
                <tr>
                    <th scope="row"><label for="calendar_sync_default_frequency"><?php esc_html_e('Default frequency', 'azure-plugin'); ?></label></th>
                    <td>
                        <select name="calendar_sync_default_frequency" id="calendar_sync_default_frequency">
                            <?php foreach ($frequency_labels as $value => $label): ?>
                                <option value="<?php echo esc_attr($value); ?>" <?php selected($default_freq, $value); ?>>
                                    <?php echo esc_html($label); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="calendar_sync_lookback_days"><?php esc_html_e('Look back', 'azure-plugin'); ?></label></th>
                    <td>
                        <input type="number" name="calendar_sync_lookback_days" id="calendar_sync_lookback_days"
                               value="<?php echo esc_attr($default_lookback); ?>" min="0" max="3650" style="width:90px;">
                        <?php esc_html_e('days', 'azure-plugin'); ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="calendar_sync_lookahead_days"><?php esc_html_e('Look ahead', 'azure-plugin'); ?></label></th>
                    <td>
                        <input type="number" name="calendar_sync_lookahead_days" id="calendar_sync_lookahead_days"
                               value="<?php echo esc_attr($default_lookahead); ?>" min="0" max="3650" style="width:90px;">
                        <?php esc_html_e('days', 'azure-plugin'); ?>
                    </td>
                </tr>
            </table>
            <p class="submit">
                <button type="submit" name="azure_plugin_submit" class="button button-primary">
                    <?php esc_html_e('Save Sync Defaults', 'azure-plugin'); ?>
                </button>
            </p>
        </form>
    </div>

</div>

<?php if (empty($GLOBALS['azure_tab_mode'])): ?>
</div>
<?php endif; ?>

<style>
.azure-readonly-cred {
    display: inline-block;
    padding: 4px 8px;
    background: #f6f7f7;
    border: 1px solid #dcdcde;
    border-radius: 3px;
    color: #1d2327;
    font-family: Menlo, Consolas, monospace;
}
.azure-card .status-badge { font-weight: 600; }
</style>

<script>
jQuery(function ($) {
    var nonce = (window.azure_plugin_ajax && azure_plugin_ajax.nonce) ? azure_plugin_ajax.nonce : '';
    var ajaxUrl = (window.azure_plugin_ajax && azure_plugin_ajax.ajax_url) ? azure_plugin_ajax.ajax_url : (window.ajaxurl || '/wp-admin/admin-ajax.php');

    function collectMailboxes() {
        var list = [];
        $('.calendar-mailbox-input').each(function () {
            var v = ($(this).val() || '').trim();
            if (v) { list.push(v); }
        });
        return list;
    }

    $('#calendar-mailbox-add').on('click', function () {
        var $row = $('<p class="calendar-mailbox-row" style="margin:0 0 6px; display:flex; gap:6px; align-items:center;">' +
            '<input type="email" class="regular-text calendar-mailbox-input" placeholder="math@yourorg.net">' +
            '<button type="button" class="button calendar-mailbox-remove">&times;</button></p>');
        $('#calendar-mailbox-list').append($row);
        $row.find('input').focus();
    });

    $(document).on('click', '.calendar-mailbox-remove', function () {
        var $rows = $('.calendar-mailbox-row');
        if ($rows.length <= 1) {
            $rows.find('input').val('');
            return;
        }
        $(this).closest('.calendar-mailbox-row').remove();
    });

    $('#save-calendar-emails').on('click', function () {
        var $btn = $(this);
        var userEmail = $('#calendar_embed_user_email').val();
        var mailboxes = collectMailboxes();
        if (!mailboxes.length) { alert('Enter at least one shared mailbox email.'); return; }

        $btn.prop('disabled', true).html('<span class="spinner is-active" style="float:none;margin:0 6px 0 0;"></span> Saving...');
        $.post(ajaxUrl, {
            action: 'azure_save_calendar_embed_email',
            user_email: userEmail,
            mailbox_emails: mailboxes.join('\n'),
            nonce: nonce
        }).done(function (resp) {
            if (resp && resp.success) {
                window.location.reload();
            } else {
                alert('Failed to save: ' + (resp && resp.data ? resp.data : 'Unknown error'));
                $btn.prop('disabled', false).html('<span class="dashicons dashicons-saved"></span> Save Connection');
            }
        }).fail(function () {
            alert('Network error saving calendar connection.');
            $btn.prop('disabled', false).html('<span class="dashicons dashicons-saved"></span> Save Connection');
        });
    });

    $('#calendar-auth, #calendar-reauth').on('click', function () {
        var $btn = $(this);
        var userEmail = $('#calendar_embed_user_email').val();
        if (!userEmail) { alert('Save your M365 account email first.'); return; }
        $btn.prop('disabled', true).html('<span class="spinner is-active" style="float:none;margin:0 6px 0 0;"></span> Redirecting...');
        $.post(ajaxUrl, {
            action: 'azure_calendar_embed_authorize',
            user_email: userEmail,
            nonce: nonce
        }).done(function (resp) {
            if (resp && resp.success && resp.data && resp.data.auth_url) {
                window.location.href = resp.data.auth_url;
            } else {
                alert('Failed to start authorization: ' + (resp && resp.data ? resp.data : 'Unknown error'));
                $btn.prop('disabled', false).html('<span class="dashicons dashicons-admin-network"></span> Authenticate Calendar');
            }
        }).fail(function () {
            alert('Network error starting authorization.');
            $btn.prop('disabled', false).html('<span class="dashicons dashicons-admin-network"></span> Authenticate Calendar');
        });
    });

    $('input[name="pta_calendar_owner"]').on('change', function () {
        $('.azure-event-store-reader').toggle($(this).val() === 'both');
    });

    $('#revoke-calendar-auth').on('click', function () {
        if (!window.confirm('Remove the tokens from the retired per-user calendar sign-in? Sync and embeds use the shared sign-in and are not affected.')) return;
        var $btn = $(this);
        var mailboxEmail = $('#calendar_embed_user_email').val() || collectMailboxes()[0] || $('#calendar_embed_mailbox_email').val();
        $btn.prop('disabled', true).text('Revoking...');
        $.post(ajaxUrl, {
            action: 'azure_calendar_embed_revoke',
            email: mailboxEmail,
            nonce: nonce
        }).done(function (resp) {
            if (resp && resp.success) {
                window.location.reload();
            } else {
                alert('Failed to revoke: ' + (resp && resp.data ? resp.data : 'Unknown error'));
                $btn.prop('disabled', false).text('Revoke access');
            }
        }).fail(function () {
            alert('Network error during revoke.');
            $btn.prop('disabled', false).text('Revoke access');
        });
    });
});
</script>
