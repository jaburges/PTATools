<?php
/**
 * Runs when the plugin is deleted from wp-admin (not on deactivation).
 *
 * Only removes what has no use without the plugin and would otherwise linger:
 * the Event Manager role and its capability (its members become subscribers,
 * never role-less), the stored Microsoft tokens for calendar series and the
 * key that encrypted them, and the per-calendar MCP switches. Module tables
 * and content are kept, as before.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/includes/class-calendar-series-roles.php';

Azure_Calendar_Series_Roles::uninstall();

delete_option('azure_calendar_series_connection');
delete_option('azure_pta_token_key');
delete_option('azure_calendar_mcp_control');
