<?php
/**
 * Microsoft Graph sign-in for Calendar → Series writes.
 *
 * Default mode is delegated: an administrator connects a Microsoft account
 * (the mailbox owner or a delegate of a shared calendar mailbox) with the
 * OAuth 2.0 authorization code flow + PKCE, and series are written as that
 * account through /users/{mailbox}/... using Calendars.ReadWrite.Shared.
 *
 * The alternate "app" mode uses the app registration's app-only token
 * (Azure_Calendar_Auth::get_app_access_token) and needs the Calendars.ReadWrite
 * application permission instead.
 *
 * Tokens are stored encrypted (Azure_Token_Crypto) in one non-autoloaded
 * option and never logged. A refresh that Microsoft rejects for good
 * (revoked consent, password reset, expired refresh token) deletes the
 * tokens and flags the connection for Reconnect.
 *
 * @package AzurePlugin
 * @since   3.147.220
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_Calendar_Series_Auth {

    const OPTION       = 'azure_calendar_series_connection';
    const MODE_SETTING = 'calendar_series_auth_mode';
    const STATE_PREFIX = 'azure_cal_series_oauth_';
    const STATE_TTL    = 600;

    /** openid + profile only identify the account; they need no admin consent. */
    const SCOPES = array(
        'https://graph.microsoft.com/Calendars.ReadWrite',
        'https://graph.microsoft.com/Calendars.ReadWrite.Shared',
        'offline_access',
        'openid',
        'profile',
    );

    const REQUIRED_SCOPES = array('Calendars.ReadWrite', 'Calendars.ReadWrite.Shared');

    /** Token endpoint errors that mean the stored refresh token will never work again. */
    const PERMANENT_ERRORS = array('invalid_grant', 'interaction_required', 'consent_required', 'unauthorized_client', 'invalid_client');

    // ---------------------------------------------------------------
    // Mode
    // ---------------------------------------------------------------

    /**
     * @return string 'delegated' (default) or 'app'
     */
    public static function mode() {
        $mode = class_exists('Azure_Settings') ? (string) Azure_Settings::get_setting(self::MODE_SETTING, 'delegated') : 'delegated';
        return $mode === 'app' ? 'app' : 'delegated';
    }

    public static function set_mode($mode) {
        Azure_Settings::update_setting(self::MODE_SETTING, $mode === 'app' ? 'app' : 'delegated');
    }

    /**
     * Token source for the current mode: this class (delegated) or the
     * app-only calendar auth.
     *
     * @return Azure_Calendar_Series_Auth|Azure_Calendar_Auth|null
     */
    public static function token_source() {
        if (self::mode() === 'app') {
            return class_exists('Azure_Calendar_Auth') ? new Azure_Calendar_Auth() : null;
        }
        return new self();
    }

    /**
     * Whether calendar calls can get a token: app-only mode, or a connected
     * (not revoked) delegated sign-in. Cheap; makes no network call.
     */
    public static function is_ready() {
        return self::mode() === 'app' || self::connection()['status'] === 'connected';
    }

    /**
     * Access token for any calendar call, from the one shared sign-in:
     * the connected account (delegated, default) or the app-only token.
     * Calendar sync, calendar discovery, embeds and series all use this.
     *
     * @return string|WP_Error
     */
    public static function graph_token() {
        if (self::mode() === 'app') {
            if (!class_exists('Azure_Calendar_Auth')) {
                return new WP_Error('app_token', 'Calendar authentication is not available.');
            }
            $auth = new Azure_Calendar_Auth();
            $token = $auth->get_app_access_token();
            return $token ? (string) $token : new WP_Error('app_token', 'No app-only token: ' . (string) $auth->get_last_app_token_error());
        }
        return (new self())->get_series_token();
    }

    /**
     * The redirect URI to register on the Entra app (Web platform).
     */
    public static function redirect_uri() {
        return admin_url('admin-post.php?action=azure_calendar_series_oauth');
    }

    // ---------------------------------------------------------------
    // Connect
    // ---------------------------------------------------------------

    /**
     * Start the authorization code + PKCE flow.
     *
     * @param int $user_id WordPress user starting it; only they can finish it.
     * @return string|WP_Error Microsoft sign-in URL.
     */
    public function begin_authorization($user_id) {
        $creds = $this->credentials();
        if ($creds['client_id'] === '' || $creds['client_secret'] === '') {
            return new WP_Error('no_credentials', 'Add the app registration\'s client ID and secret under PTA Tools → System → Config first.');
        }
        $state = wp_generate_password(43, false, false);
        $verifier = self::base64url(random_bytes(48));
        set_transient(self::STATE_PREFIX . $state, array(
            'user_id'  => (int) $user_id,
            'verifier' => $verifier,
        ), self::STATE_TTL);

        return 'https://login.microsoftonline.com/' . rawurlencode($creds['tenant']) . '/oauth2/v2.0/authorize?' . http_build_query(array(
            'client_id'             => $creds['client_id'],
            'response_type'         => 'code',
            'redirect_uri'          => self::redirect_uri(),
            'response_mode'         => 'query',
            'scope'                 => implode(' ', self::SCOPES),
            'state'                 => $state,
            'code_challenge'        => self::pkce_challenge($verifier),
            'code_challenge_method' => 'S256',
            'prompt'                => 'select_account',
        ), '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Finish the flow from the redirect back.
     *
     * @return array{account:string}|WP_Error
     */
    public function complete_authorization($state, $code, $error, $error_description, $user_id) {
        $state = (string) $state;
        if (!preg_match('/^[A-Za-z0-9]{20,64}$/', $state)) {
            return new WP_Error('invalid_state', 'The sign-in response was not started from this site. Click Connect again.');
        }
        $key = self::STATE_PREFIX . $state;
        $pending = get_transient($key);
        delete_transient($key);
        if (!is_array($pending) || (int) ($pending['user_id'] ?? 0) !== (int) $user_id || empty($pending['verifier'])) {
            return new WP_Error('invalid_state', 'The sign-in expired or was started by someone else. Click Connect again.');
        }

        if ((string) $error !== '') {
            $why = self::first_line($error_description);
            $hint = in_array($error, array('consent_required', 'access_denied'), true)
                ? ' If your organization requires an administrator to approve apps, ask a Global Administrator to grant consent for the PTA Tools app, then connect again.'
                : '';
            return new WP_Error('consent_denied', sprintf('Microsoft did not grant access (%s). %s%s', sanitize_text_field($error), $why, $hint));
        }
        if ((string) $code === '') {
            return new WP_Error('invalid_response', 'Microsoft returned no authorization code. Click Connect again.');
        }

        $creds = $this->credentials();
        $data = $this->token_request($creds, array(
            'grant_type'    => 'authorization_code',
            'code'          => (string) $code,
            'redirect_uri'  => self::redirect_uri(),
            'code_verifier' => (string) $pending['verifier'],
            'scope'         => implode(' ', self::SCOPES),
        ));
        if (is_wp_error($data)) {
            return $data;
        }
        if (!empty($data['error'])) {
            Azure_Logger::error('Calendar Series: delegated sign-in failed - ' . sanitize_text_field((string) $data['error']) . ' ' . self::aadsts_code($data['error_description'] ?? ''), 'Calendar');
            return new WP_Error('token_exchange', sprintf('Microsoft refused the sign-in (%s). %s', sanitize_text_field((string) $data['error']), self::first_line($data['error_description'] ?? '')));
        }
        if (empty($data['access_token']) || empty($data['refresh_token'])) {
            return new WP_Error('token_exchange', 'Microsoft did not return a refresh token. Make sure offline_access is allowed for the app, then connect again.');
        }
        $missing = self::missing_scopes((string) ($data['scope'] ?? ''));
        if ($missing) {
            return new WP_Error('missing_scope', 'The sign-in did not grant ' . implode(' and ', $missing) . '. Add these delegated Microsoft Graph permissions to the app registration (and grant consent if your tenant requires it), then connect again.');
        }

        $account = self::account_from_id_token((string) ($data['id_token'] ?? ''));
        if (!$this->save_tokens($data, array(
            'account'      => $account,
            'connected_at' => current_time('mysql'),
            'connected_by' => (int) $user_id,
        ))) {
            return new WP_Error('encrypt_failed', 'The tokens could not be encrypted, so nothing was stored.');
        }
        Azure_Logger::info('Calendar Series: delegated Microsoft account connected (' . $account . ')', 'Calendar');
        if (class_exists('Azure_Database')) {
            Azure_Database::log_activity('calendar', 'series_delegated_connected', 'auth', null, array('account' => $account));
        }
        return array('account' => $account);
    }

    // ---------------------------------------------------------------
    // Use
    // ---------------------------------------------------------------

    /**
     * Access token for series writes, refreshed when needed.
     *
     * @return string|WP_Error
     */
    public function get_series_token() {
        $conn = get_option(self::OPTION, array());
        if (!is_array($conn) || empty($conn['status'])) {
            return new WP_Error('delegated_not_connected', 'No Microsoft account is connected for the Calendar module (sync and series). An administrator clicks Connect on PTA Tools → Calendar → Settings.');
        }
        if ($conn['status'] !== 'connected') {
            return new WP_Error('delegated_reconnect', self::reconnect_message($conn));
        }

        if (!empty($conn['access']) && (int) ($conn['expires_at'] ?? 0) > time() + 120) {
            $access = Azure_Token_Crypto::decrypt($conn['access'], 'calendar-series-access');
            if ($access !== false && $access !== '') {
                return $access;
            }
        }

        $refresh = Azure_Token_Crypto::decrypt((string) ($conn['refresh'] ?? ''), 'calendar-series-refresh');
        if ($refresh === false || $refresh === '') {
            $this->mark_needs_reconnect('stored token unreadable (encryption key changed?)');
            return new WP_Error('delegated_reconnect', self::reconnect_message(get_option(self::OPTION, array())));
        }

        $data = $this->token_request($this->credentials(), array(
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refresh,
            'scope'         => implode(' ', self::SCOPES),
        ));
        if (is_wp_error($data)) {
            return $data;
        }
        if (!empty($data['error'])) {
            $error = (string) $data['error'];
            $reason = trim($error . ' ' . self::aadsts_code($data['error_description'] ?? ''));
            if (in_array($error, self::PERMANENT_ERRORS, true)) {
                $this->mark_needs_reconnect($reason);
                return new WP_Error('delegated_reconnect', self::reconnect_message(get_option(self::OPTION, array())));
            }
            Azure_Logger::warning('Calendar Series: token refresh failed - ' . $reason, 'Calendar');
            return new WP_Error('token_refresh', 'Microsoft could not refresh the calendar sign-in right now (' . $reason . '). Try again in a few minutes.');
        }
        if (empty($data['access_token'])) {
            return new WP_Error('token_refresh', 'Microsoft returned no access token. Try again in a few minutes.');
        }
        if (!$this->save_tokens($data, array(), $refresh)) {
            return new WP_Error('encrypt_failed', 'The refreshed token could not be encrypted.');
        }
        return (string) $data['access_token'];
    }

    /**
     * Who is connected and in what state. Never contains tokens.
     *
     * @return array{status:string,account:string,scopes:string[],connected_at:string,last_error:string,last_error_at:string,key_source:string}
     */
    public static function connection() {
        $conn = get_option(self::OPTION, array());
        $conn = is_array($conn) ? $conn : array();
        return array(
            'status'       => (string) ($conn['status'] ?? 'disconnected'),
            'account'      => (string) ($conn['account'] ?? ''),
            'scopes'       => array_values((array) ($conn['scopes'] ?? array())),
            'connected_at' => (string) ($conn['connected_at'] ?? ''),
            'last_error'   => (string) ($conn['last_error'] ?? ''),
            'last_error_at' => (string) ($conn['last_error_at'] ?? ''),
            'key_source'   => class_exists('Azure_Token_Crypto') ? Azure_Token_Crypto::key_source() : '',
        );
    }

    /**
     * Forget the connection: delete the stored tokens.
     */
    public function disconnect() {
        $account = self::connection()['account'];
        delete_option(self::OPTION);
        Azure_Logger::info('Calendar Series: delegated Microsoft account disconnected' . ($account !== '' ? " ({$account})" : ''), 'Calendar');
        if (class_exists('Azure_Database')) {
            Azure_Database::log_activity('calendar', 'series_delegated_disconnected', 'auth', null, array('account' => $account));
        }
    }

    /**
     * Drop the tokens but keep who was connected, for the Reconnect notice.
     *
     * @param string $reason Error code only; never a token.
     */
    public function mark_needs_reconnect($reason) {
        $conn = get_option(self::OPTION, array());
        $conn = is_array($conn) ? $conn : array();
        unset($conn['refresh'], $conn['access']);
        $conn['status'] = 'needs_reconnect';
        $conn['last_error'] = (string) $reason;
        $conn['last_error_at'] = current_time('mysql');
        update_option(self::OPTION, $conn, false);
        Azure_Logger::warning('Calendar Series: delegated Microsoft sign-in needs reconnecting (' . $reason . ')', 'Calendar');
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function save_tokens(array $data, array $extra, $previous_refresh = '') {
        $conn = get_option(self::OPTION, array());
        $conn = is_array($conn) ? $conn : array();
        $refresh = (string) ($data['refresh_token'] ?? '');
        if ($refresh === '') {
            $refresh = (string) $previous_refresh;
        }
        $enc_refresh = Azure_Token_Crypto::encrypt($refresh, 'calendar-series-refresh');
        $enc_access = Azure_Token_Crypto::encrypt((string) $data['access_token'], 'calendar-series-access');
        if ($enc_refresh === false || $enc_access === false) {
            return false;
        }
        $scopes = isset($data['scope']) ? self::scope_names((string) $data['scope']) : (array) ($conn['scopes'] ?? array());
        $conn = array_merge($conn, $extra, array(
            'status'          => 'connected',
            'refresh'         => $enc_refresh,
            'access'          => $enc_access,
            'expires_at'      => time() + max(60, (int) ($data['expires_in'] ?? 3600)),
            'scopes'          => $scopes,
            'last_error'      => '',
            'last_error_at'   => '',
            'last_refresh_at' => current_time('mysql'),
        ));
        update_option(self::OPTION, $conn, false);
        return true;
    }

    /**
     * POST to the token endpoint. Returns the decoded body (which may hold
     * an `error`), or WP_Error when Microsoft could not be reached.
     */
    private function token_request(array $creds, array $body) {
        $response = wp_remote_post('https://login.microsoftonline.com/' . rawurlencode($creds['tenant']) . '/oauth2/v2.0/token', array(
            'body'    => array_merge(array(
                'client_id'     => $creds['client_id'],
                'client_secret' => $creds['client_secret'],
            ), $body),
            'timeout' => 30,
        ));
        if (is_wp_error($response)) {
            Azure_Logger::warning('Calendar Series: token endpoint unreachable - ' . $response->get_error_message(), 'Calendar');
            return new WP_Error('token_transport', 'Could not reach Microsoft sign-in: ' . $response->get_error_message());
        }
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        return is_array($data) ? $data : array('error' => 'invalid_response');
    }

    private function credentials() {
        $c = class_exists('Azure_Settings') ? Azure_Settings::get_credentials('calendar') : array();
        $tenant = trim((string) ($c['tenant_id'] ?? ''));
        return array(
            'client_id'     => (string) ($c['client_id'] ?? ''),
            'client_secret' => (string) ($c['client_secret'] ?? ''),
            'tenant'        => ($tenant === '' || $tenant === 'common') ? 'organizations' : $tenant,
        );
    }

    private static function reconnect_message(array $conn) {
        $who = (string) ($conn['account'] ?? '');
        return sprintf(
            'The Microsoft sign-in for the Calendar module%s has expired or was revoked%s. Calendar sync and series are paused until an administrator clicks Reconnect on PTA Tools → Calendar → Settings.',
            $who !== '' ? " ({$who})" : '',
            !empty($conn['last_error']) ? ' (' . $conn['last_error'] . ')' : ''
        );
    }

    public static function pkce_challenge($verifier) {
        return self::base64url(hash('sha256', (string) $verifier, true));
    }

    private static function base64url($bytes) {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * Granted scopes without the Graph resource prefix.
     *
     * @return string[]
     */
    public static function scope_names($scope) {
        $out = array();
        foreach (preg_split('/\s+/', trim((string) $scope)) ?: array() as $s) {
            if ($s === '') {
                continue;
            }
            $out[] = preg_replace('~^https://graph\.microsoft\.com/~i', '', $s);
        }
        return $out;
    }

    /**
     * Required scopes missing from a granted scope string.
     *
     * @return string[]
     */
    public static function missing_scopes($scope) {
        $granted = array_map('strtolower', self::scope_names($scope));
        $missing = array();
        foreach (self::REQUIRED_SCOPES as $required) {
            if (!in_array(strtolower($required), $granted, true)) {
                $missing[] = $required;
            }
        }
        return $missing;
    }

    private static function account_from_id_token($jwt) {
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return '';
        }
        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);
        if (!is_array($claims)) {
            return '';
        }
        foreach (array('preferred_username', 'upn', 'email') as $claim) {
            if (!empty($claims[$claim])) {
                return sanitize_text_field((string) $claims[$claim]);
            }
        }
        return '';
    }

    public static function aadsts_code($description) {
        return preg_match('/AADSTS\d+/', (string) $description, $m) ? $m[0] : '';
    }

    private static function first_line($text) {
        $line = strtok((string) $text, "\r\n");
        return $line === false ? '' : sanitize_text_field($line);
    }
}
