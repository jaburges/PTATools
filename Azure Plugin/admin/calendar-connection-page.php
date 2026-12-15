<?php
if (!defined('ABSPATH')) {
    exit;
}

if (!current_user_can('manage_options')) {
    wp_die(esc_html__('Only administrators can change Calendar settings.', 'azure-plugin'), 403);
}

if (!class_exists('Azure_Calendar_Series_Admin') || !class_exists('Azure_Calendar_Series_Auth') || !class_exists('Azure_Calendar_Mapping_Manager')) {
    return;
}
$notice = Azure_Calendar_Series_Admin::take_notice(true);
$mappings = (new Azure_Calendar_Mapping_Manager())->get_all_mappings();
$action_url = admin_url('admin-post.php');
$series_mode = Azure_Calendar_Series_Auth::mode();
$connection = Azure_Calendar_Series_Auth::connection();
?>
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

<div class="azure-card">
    <h2><?php esc_html_e('Microsoft connection for the Calendar module', 'azure-plugin'); ?></h2>
    <?php if ($series_mode === 'delegated'): ?>
        <p><?php esc_html_e('Calendar sync, calendar embeds and recurring series all use the Microsoft account connected here (delegated). Connect the mailbox owner or a delegate who can read and edit the mapped mailbox calendars, for example the person who manages the shared calendar mailboxes.', 'azure-plugin'); ?></p>
        <?php if ($connection['status'] === 'connected'): ?>
            <p><span style="color:#1f6e2a;font-weight:600;"><?php esc_html_e('Connected', 'azure-plugin'); ?></span>
                <?php echo esc_html(sprintf(__('as %1$s since %2$s', 'azure-plugin'), $connection['account'] !== '' ? $connection['account'] : __('(unknown account)', 'azure-plugin'), $connection['connected_at'])); ?>
                <br><small><?php echo esc_html(sprintf(__('Granted: %s', 'azure-plugin'), implode(', ', $connection['scopes']))); ?></small></p>
        <?php elseif ($connection['status'] === 'needs_reconnect'): ?>
            <p><span style="color:#b32d2e;font-weight:600;"><?php esc_html_e('Needs reconnecting', 'azure-plugin'); ?></span>
                <?php echo esc_html(sprintf(__('The sign-in for %1$s expired or was revoked (%2$s).', 'azure-plugin'), $connection['account'] !== '' ? $connection['account'] : __('the connected account', 'azure-plugin'), $connection['last_error'])); ?></p>
        <?php else: ?>
            <p><span style="color:#996800;font-weight:600;"><?php esc_html_e('Not connected', 'azure-plugin'); ?></span></p>
        <?php endif; ?>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <form method="post" action="<?php echo esc_url($action_url); ?>">
                <input type="hidden" name="action" value="azure_calendar_series_connect">
                <?php wp_nonce_field('azure_calendar_series_connect'); ?>
                <button type="submit" class="button button-primary"><?php echo $connection['status'] === 'disconnected' ? esc_html__('Connect Microsoft account', 'azure-plugin') : esc_html__('Reconnect', 'azure-plugin'); ?></button>
            </form>
            <?php if ($connection['status'] !== 'disconnected'): ?>
            <form method="post" action="<?php echo esc_url($action_url); ?>" onsubmit="return confirm('<?php echo esc_js(__('Delete the stored Microsoft tokens? Series cannot be saved to Outlook until someone connects again.', 'azure-plugin')); ?>');">
                <input type="hidden" name="action" value="azure_calendar_series_disconnect">
                <?php wp_nonce_field('azure_calendar_series_disconnect'); ?>
                <button type="submit" class="button button-link-delete"><?php esc_html_e('Disconnect', 'azure-plugin'); ?></button>
            </form>
            <?php endif; ?>
        </div>
        <p class="description">
            <?php echo esc_html(sprintf(__('Redirect URI to register on the app registration (Web platform): %s', 'azure-plugin'), Azure_Calendar_Series_Auth::redirect_uri())); ?><br>
            <?php echo esc_html($connection['key_source'] === 'option'
                ? __('Tokens are encrypted with a key stored in the database. For stronger protection set PTA_TOOLS_TOKEN_KEY in wp-config.php or the environment (changing it later means reconnecting).', 'azure-plugin')
                : __('Tokens are encrypted with PTA_TOOLS_TOKEN_KEY.', 'azure-plugin')); ?>
        </p>
    <?php else: ?>
        <p><?php esc_html_e('Calendar sync, embeds and series use the app registration\'s app-only token. It needs the Calendars.ReadWrite application permission, scoped to the mapped mailboxes.', 'azure-plugin'); ?></p>
    <?php endif; ?>
    <form method="post" action="<?php echo esc_url($action_url); ?>" style="margin-top:8px;">
        <input type="hidden" name="action" value="azure_calendar_series_mode">
        <?php wp_nonce_field('azure_calendar_series_mode'); ?>
        <label for="series-auth-mode"><strong><?php esc_html_e('Sign-in mode', 'azure-plugin'); ?></strong></label>
        <select id="series-auth-mode" name="mode">
            <option value="delegated" <?php selected($series_mode, 'delegated'); ?>><?php esc_html_e('Connected account (delegated) — recommended', 'azure-plugin'); ?></option>
            <option value="app" <?php selected($series_mode, 'app'); ?>><?php esc_html_e('App-only (application permission)', 'azure-plugin'); ?></option>
        </select>
        <button type="submit" class="button"><?php esc_html_e('Save mode', 'azure-plugin'); ?></button>
    </form>
    <p class="description"><?php esc_html_e('This is the only Microsoft sign-in the Calendar module uses: sync, embeds, the Series tab, Event Managers and AI assistants all go through it, so nobody else needs their own Microsoft access or sees the tokens. Which calendars AI assistants may change is set per calendar under Settings → Sync & mappings (Allow MCP control).', 'azure-plugin'); ?></p>
</div>

<div class="azure-card">
    <h2><?php esc_html_e('Calendar access', 'azure-plugin'); ?></h2>
    <form method="post" action="<?php echo esc_url($action_url); ?>" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <input type="hidden" name="action" value="azure_calendar_series_check">
        <?php wp_nonce_field('azure_calendar_series_check'); ?>
        <label for="series-check-mapping"><strong><?php esc_html_e('Check read and edit access to', 'azure-plugin'); ?></strong></label>
        <select id="series-check-mapping" name="mapping_id">
            <?php foreach ((array) $mappings as $m): ?>
                <option value="<?php echo esc_attr($m->id); ?>"><?php echo esc_html(Azure_Calendar_Mapping_Manager::mapping_label($m) . ' — ' . $m->mailbox_email); ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="button" <?php disabled(empty($mappings)); ?>><?php esc_html_e('Check access', 'azure-plugin'); ?></button>
        <span class="description"><?php esc_html_e('Read-only: nothing is written to Outlook.', 'azure-plugin'); ?></span>
    </form>
</div>
