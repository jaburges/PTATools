<?php
/**
 * Event Manager role and the calendar series capability.
 *
 * pta_manage_calendar_series lets someone use Calendar → Series and the
 * series MCP tools without being a site administrator. Connecting or
 * disconnecting the Microsoft account, the sign-in mode and the per-calendar
 * "Allow MCP control" switch stay with administrators (manage_options).
 *
 * Every series write, from the tab or from MCP, goes through the one shared
 * Microsoft sign-in an administrator connected; Event Managers never need
 * their own Exchange access and never see tokens.
 *
 * @package AzurePlugin
 * @since   3.147.221
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_Calendar_Series_Roles {

    const ROLE = 'pta_event_manager';
    const CAP  = 'pta_manage_calendar_series';
    const CREATE_CAP = 'pta_create_calendar_series';

    /** Roles that have been given the capability once; never re-added after removal. */
    const SEEDED_OPTION = 'azure_calendar_series_caps_seeded';

    /**
     * Create the role and give administrators the capability. Safe to run on
     * every upgrade: an existing role is left as the site configured it, and
     * a capability an admin removed is not put back.
     */
    public static function ensure() {
        if (!function_exists('get_role')) {
            return;
        }
        if (!get_role(self::ROLE)) {
            add_role(self::ROLE, __('Event Manager', 'azure-plugin'), array(
                'read'    => true,
                self::CAP => true,
            ));
        }
        $seeded = (array) get_option(self::SEEDED_OPTION, array());
        if (!in_array('administrator', $seeded, true)) {
            $admin = get_role('administrator');
            if ($admin) {
                if (!array_key_exists(self::CAP, (array) $admin->capabilities)) {
                    $admin->add_cap(self::CAP);
                }
                $seeded[] = 'administrator';
                update_option(self::SEEDED_OPTION, $seeded, false);
            }
        }
    }

    /**
     * Can this user use the Series tab and the series tools? Holders of
     * manage_options keep the access they had before the role existed.
     *
     * @param WP_User|int|null $user
     */
    public static function can_manage($user = null) {
        if ($user === null) {
            return current_user_can(self::CAP) || current_user_can('manage_options');
        }
        return user_can($user, self::CAP) || user_can($user, 'manage_options');
    }

    /** Create-only access applies to the WordPress form, never to MCP. */
    public static function can_create() {
        return self::can_manage() || current_user_can(self::CREATE_CAP);
    }

    /**
     * Connect/Disconnect, sign-in mode and per-calendar MCP control.
     */
    public static function can_administer() {
        return current_user_can('manage_options');
    }

    /**
     * Event Managers may connect an AI assistant even without edit_posts;
     * the role grid still decides which tools they get (none until ticked).
     *
     * @param bool    $allowed
     * @param WP_User $user
     * @return bool
     */
    public static function filter_can_connect($allowed, $user) {
        if ($allowed || !$user || empty($user->ID)) {
            return (bool) $allowed;
        }
        return (bool) user_can($user, self::CAP);
    }

    /**
     * Uninstall: people who only had the Event Manager role become
     * subscribers (never role-less), then the role and capability go.
     */
    public static function uninstall() {
        if (function_exists('get_users')) {
            foreach ((array) get_users(array('role' => self::ROLE)) as $user) {
                $user->remove_role(self::ROLE);
                if (empty($user->roles)) {
                    $user->add_role('subscriber');
                }
            }
        }
        if (function_exists('wp_roles')) {
            foreach (array_keys(wp_roles()->roles) as $slug) {
                $role = get_role($slug);
                if ($role && array_key_exists(self::CAP, (array) $role->capabilities)) {
                    $role->remove_cap(self::CAP);
                }
            }
        }
        if (function_exists('remove_role')) {
            remove_role(self::ROLE);
        }
        delete_option(self::SEEDED_OPTION);
    }
}
