<?php
/**
 * AI Connectors: settings and the permission policy every tool call goes
 * through.
 *
 * A tool is usable when all of these hold for the signed-in user:
 *   - the user has the tool's WordPress capability (current_user_can), so
 *     custom roles get exactly what their capabilities allow;
 *   - the connection's scope allows the tool's kind (read-only connections
 *     only see read tools);
 *   - one of the user's roles has the tool's access group ticked in the
 *     role grid (Azure_AI_Connectors_Access). People with several roles get
 *     everything any of their roles allows; administrators get every group.
 *     The grid is what stops an editor-capable role (azuread, shop_manager)
 *     reaching tools its capabilities would otherwise allow.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_AI_Connectors_Settings {

    const OPTION = 'azure_ai_connectors_settings';

    /** Assistant domains a staff member tried to connect that are not approved yet. */
    const PENDING_OPTION = 'azure_ai_connectors_pending_hosts';
    const PENDING_MAX = 25;

    /** Minimum capabilities an admin can pick for "who can connect". */
    const CONNECT_CAPABILITIES = array('edit_posts', 'manage_woocommerce', 'manage_options');

    /** @var array|null */
    private static $cache = null;

    public static function defaults() {
        return array(
            'access_token_ttl'          => HOUR_IN_SECONDS,
            'refresh_token_ttl'         => 30 * DAY_IN_SECONDS,
            'rate_limit_per_minute'     => 60,
            'audit_retention_days'      => 90,
            'allow_dynamic_registration' => true,
            'redirect_hosts'            => array('claude.ai', 'claude.com', 'chatgpt.com', 'chat.openai.com'),
            'connect_capability'        => 'edit_posts',
            'allowed_origins'           => array('https://claude.ai', 'https://chatgpt.com', 'https://chat.openai.com'),
            'pat_max_days'              => 365,
            'role_access'               => array(),
            'brand_guide_enabled'       => false,
            'brand_guide_page_id'       => 0,
        );
    }

    public static function get() {
        if (self::$cache === null) {
            $saved = get_option(self::OPTION, array());
            self::$cache = array_merge(self::defaults(), is_array($saved) ? $saved : array());
        }
        return self::$cache;
    }

    public static function value($key) {
        $all = self::get();
        return array_key_exists($key, $all) ? $all[$key] : null;
    }

    public static function save(array $input) {
        $clean = self::sanitize($input);
        update_option(self::OPTION, $clean, false);
        self::$cache = null;
        return $clean;
    }

    public static function reset_cache() {
        self::$cache = null;
    }

    public static function sanitize(array $input) {
        $d = self::defaults();
        $int = function ($key, $min, $max) use ($input, $d) {
            $v = isset($input[$key]) ? (int) $input[$key] : (int) $d[$key];
            return max($min, min($max, $v));
        };

        $origins = isset($input['allowed_origins']) ? $input['allowed_origins'] : array();
        if (is_string($origins)) {
            $origins = preg_split('/[\s,]+/', $origins);
        }
        $clean_origins = array();
        foreach ((array) $origins as $origin) {
            $origin = self::normalize_origin((string) $origin);
            if ($origin !== '') {
                $clean_origins[] = $origin;
            }
        }

        $hosts = isset($input['redirect_hosts']) ? $input['redirect_hosts'] : $d['redirect_hosts'];
        if (is_string($hosts)) {
            $hosts = preg_split('/[\s,]+/', $hosts);
        }
        $clean_hosts = array();
        foreach ((array) $hosts as $host) {
            $host = self::normalize_host((string) $host);
            if ($host !== '') {
                $clean_hosts[] = $host;
            }
        }

        $connect_cap = isset($input['connect_capability']) ? (string) $input['connect_capability'] : $d['connect_capability'];
        if (!in_array($connect_cap, self::CONNECT_CAPABILITIES, true)) {
            $connect_cap = $d['connect_capability'];
        }

        return array(
            'access_token_ttl'           => $int('access_token_ttl', 300, DAY_IN_SECONDS),
            'refresh_token_ttl'          => $int('refresh_token_ttl', HOUR_IN_SECONDS, 365 * DAY_IN_SECONDS),
            'rate_limit_per_minute'      => $int('rate_limit_per_minute', 1, 1000),
            'audit_retention_days'       => $int('audit_retention_days', 1, 3650),
            'allow_dynamic_registration' => !empty($input['allow_dynamic_registration']),
            'redirect_hosts'             => array_values(array_unique($clean_hosts)),
            'connect_capability'         => $connect_cap,
            'allowed_origins'            => array_values(array_unique($clean_origins)),
            'pat_max_days'               => $int('pat_max_days', 0, 3650),
            'role_access'                => Azure_AI_Connectors_Access::sanitize_grid($input['role_access'] ?? array()),
            'brand_guide_enabled'        => !empty($input['brand_guide_enabled']),
            'brand_guide_page_id'        => isset($input['brand_guide_page_id']) ? max(0, (int) $input['brand_guide_page_id']) : 0,
        );
    }

    /**
     * scheme://host[:port], lowercased, or '' when the value is not an
     * http(s) origin.
     */
    public static function normalize_origin($origin) {
        $origin = trim($origin);
        if ($origin === '') {
            return '';
        }
        $parts = parse_url($origin);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && $scheme !== 'http') {
            return '';
        }
        $out = $scheme . '://' . strtolower($parts['host']);
        if (!empty($parts['port'])) {
            $out .= ':' . (int) $parts['port'];
        }
        return $out;
    }

    /**
     * A bare lowercase domain such as claude.ai, or '' when the value is not
     * one. A pasted URL is reduced to its host.
     */
    public static function normalize_host($host) {
        $host = strtolower(trim($host));
        if (strpos($host, '://') !== false) {
            $host = (string) parse_url($host, PHP_URL_HOST);
        }
        $host = trim(preg_replace('/^\*\./', '', $host), '.');
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host)) {
            return '';
        }
        return $host;
    }

    /**
     * Whether an OAuth redirect may receive authorization codes. https
     * redirects must be on an approved assistant domain or one of its
     * subdomains. Loopback and private-use scheme redirects land on the
     * user's own device, so they are not restricted here.
     */
    public static function redirect_host_approved($uri) {
        if (strtolower((string) parse_url((string) $uri, PHP_URL_SCHEME)) !== 'https') {
            return true;
        }
        $host = strtolower((string) parse_url((string) $uri, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }
        foreach ((array) self::value('redirect_hosts') as $approved) {
            $approved = (string) $approved;
            if ($host === $approved || substr($host, -strlen('.' . $approved)) === '.' . $approved) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string,array{client_name:string,user_id:int,first_seen:string,last_seen:string,attempts:int}> */
    public static function pending_hosts() {
        $pending = get_option(self::PENDING_OPTION, array());
        return is_array($pending) ? $pending : array();
    }

    /**
     * Remember that a signed-in staff member tried to connect an assistant
     * whose redirect domain is not approved, so an admin can approve it.
     */
    public static function record_pending_host($host, $client_name, $user_id) {
        $host = self::normalize_host((string) $host);
        if ($host === '') {
            return;
        }
        $pending = self::pending_hosts();
        $now = gmdate('Y-m-d H:i:s');
        $entry = isset($pending[$host]) ? $pending[$host] : array('first_seen' => $now, 'attempts' => 0);
        $entry['client_name'] = mb_substr((string) $client_name, 0, 120);
        $entry['user_id'] = (int) $user_id;
        $entry['last_seen'] = $now;
        $entry['attempts'] = (int) $entry['attempts'] + 1;
        unset($pending[$host]);
        $pending[$host] = $entry;
        if (count($pending) > self::PENDING_MAX) {
            $pending = array_slice($pending, -self::PENDING_MAX, null, true);
        }
        update_option(self::PENDING_OPTION, $pending, false);
    }

    public static function approve_host($host) {
        $host = self::normalize_host((string) $host);
        if ($host === '') {
            return false;
        }
        $all = self::get();
        $all['redirect_hosts'] = array_merge((array) $all['redirect_hosts'], array($host));
        self::save($all);
        self::dismiss_host($host);
        return true;
    }

    public static function dismiss_host($host) {
        $pending = self::pending_hosts();
        unset($pending[(string) $host]);
        update_option(self::PENDING_OPTION, $pending, false);
    }
}

class Azure_AI_Connectors_Policy {

    const KIND_READ        = 'read';
    const KIND_CREATE      = 'create';
    const KIND_UPDATE      = 'update';
    const KIND_DESTRUCTIVE = 'destructive';
    const KIND_ADMIN       = 'admin';

    const SCOPE_READ  = 'pta:read';
    const SCOPE_WRITE = 'pta:write';

    public static function kinds() {
        return array(self::KIND_READ, self::KIND_CREATE, self::KIND_UPDATE, self::KIND_DESTRUCTIVE, self::KIND_ADMIN);
    }

    public static function scopes() {
        return array(self::SCOPE_READ, self::SCOPE_WRITE);
    }

    /**
     * Keep only scopes this server knows; an empty or unknown request gets
     * both, so the consent screen decides.
     *
     * @param string|array $requested
     * @return string[]
     */
    public static function normalize_scopes($requested) {
        $list = is_array($requested) ? $requested : preg_split('/\s+/', trim((string) $requested));
        $out = array_values(array_intersect(self::scopes(), array_map('strval', (array) $list)));
        if (empty($out)) {
            return self::scopes();
        }
        if (in_array(self::SCOPE_WRITE, $out, true) && !in_array(self::SCOPE_READ, $out, true)) {
            array_unshift($out, self::SCOPE_READ);
        }
        return $out;
    }

    public static function scope_allows($kind, array $scopes) {
        if ($kind === self::KIND_READ) {
            return in_array(self::SCOPE_READ, $scopes, true) || in_array(self::SCOPE_WRITE, $scopes, true);
        }
        return in_array(self::SCOPE_WRITE, $scopes, true);
    }

    /**
     * Who may connect an assistant at all: PTA staff, not parents or
     * customers. Defaults to edit_posts, which administrators, editors,
     * Entra (azuread) accounts, shop managers and finance hold and parent,
     * customer, alumni and school_staff accounts do not. Checked when a
     * connection is approved, when a personal token is created and on every
     * MCP request, so demoting someone stops their existing connections.
     *
     * @param WP_User|int|null $user
     */
    public static function can_connect($user = null) {
        $user = self::resolve_user($user);
        if (!$user || empty($user->ID)) {
            return false;
        }
        $cap = (string) Azure_AI_Connectors_Settings::value('connect_capability');
        if (!in_array($cap, Azure_AI_Connectors_Settings::CONNECT_CAPABILITIES, true)) {
            $cap = 'edit_posts';
        }
        $is_current = (int) $user->ID === (int) get_current_user_id();
        $allowed = $is_current ? current_user_can($cap) : user_can($user, $cap);
        return (bool) apply_filters('pta_ai_connectors_can_connect', $allowed, $user);
    }

    /**
     * Who may change AI Connectors settings and see or revoke everyone's
     * connections: administrators. manage_options alone is not enough,
     * because the Azure AD User role holds it.
     *
     * @param WP_User|int|null $user
     */
    public static function can_administer($user = null) {
        $user = self::resolve_user($user);
        if (!$user || empty($user->ID)) {
            return false;
        }
        $is_current = (int) $user->ID === (int) get_current_user_id();
        $has_cap = $is_current ? current_user_can('manage_options') : user_can($user, 'manage_options');
        return $has_cap && Azure_AI_Connectors_Access::is_admin_user($user);
    }

    /**
     * Can the current user use this tool over a connection with $scopes?
     * Capabilities are checked with current_user_can, so call this after
     * wp_set_current_user().
     *
     * @return true|WP_Error
     */
    public static function check(array $tool, array $scopes) {
        $user = wp_get_current_user();
        if (!$user || empty($user->ID)) {
            return new WP_Error('pta_ai_not_signed_in', 'No signed-in user.');
        }
        // This capability is mandatory even for reads and administrators.
        // Check it before the grid so a missing role grant can't mask the 403.
        $newsletter = strpos($tool['name'] ?? '', 'nl_') === 0;
        if ($newsletter && !current_user_can(Azure_AI_Connectors_Access::NEWSLETTER_CAP)) {
            return new WP_Error('pta_ai_forbidden', 'Newsletter tools require pta_newsletter_edit.', array('status' => 403));
        }
        if (isset($tool['available']) && is_callable($tool['available']) && !call_user_func($tool['available'])) {
            return new WP_Error('pta_ai_unavailable', 'This tool is not available on this site right now.');
        }
        $kind = (string) ($tool['kind'] ?? self::KIND_READ);
        if (!Azure_AI_Connectors_Access::allows($user, $tool)) {
            return new WP_Error(
                'pta_ai_role_access',
                'Your role is not allowed to use this tool through AI Connectors. A site administrator chooses what each role can do under PTA Tools > System > AI Connectors > Settings.',
                $newsletter ? array('status' => 403) : ''
            );
        }
        if (!self::has_permission($tool)) {
            return new WP_Error('pta_ai_forbidden', 'Your WordPress account does not have permission to use this tool.', $newsletter ? array('status' => 403) : '');
        }
        if (!self::scope_allows($kind, $scopes)) {
            return new WP_Error('pta_ai_insufficient_scope', 'This connection is read-only. Reconnect and allow changes to use this tool.');
        }
        return true;
    }

    public static function has_permission(array $tool) {
        $caps = isset($tool['permission']) ? (array) $tool['permission'] : array('read');
        $ok = false;
        foreach ($caps as $cap) {
            if (current_user_can((string) $cap)) {
                $ok = true;
                break;
            }
        }
        if ($ok && isset($tool['permission_callback']) && is_callable($tool['permission_callback'])) {
            $ok = (bool) call_user_func($tool['permission_callback']);
        }
        return $ok;
    }

    public static function requires_confirm(array $tool) {
        if (!empty($tool['requires_confirm'])) {
            return true;
        }
        return ($tool['kind'] ?? '') === self::KIND_DESTRUCTIVE;
    }

    public static function confirmed(array $args) {
        return isset($args['confirm']) && $args['confirm'] === true;
    }

    private static function resolve_user($user) {
        if ($user === null) {
            return wp_get_current_user();
        }
        if (is_object($user)) {
            return $user;
        }
        return get_userdata((int) $user);
    }
}
