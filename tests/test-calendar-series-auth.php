<?php
/**
 * Delegated sign-in for calendar series: PKCE connect, encrypted token
 * store, refresh, revocation, disconnect, mode selection, and the
 * delegated permission check.
 *
 * Run: php tests/test-calendar-series-auth.php
 */

require_once __DIR__ . '/calendar-series-fixture.php';

if (!function_exists('wp_generate_password')) {
    function wp_generate_password($length = 12, $special = true, $extra = false) {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $out;
    }
}

$t = new TestRunner('Calendar series delegated sign-in');

function auth_reset() {
    WP_Shim::$options = array();
    WP_Shim::$transients = array();
    WP_Shim::$http_responses = array();
    WP_Shim::$http_calls = array();
    WP_Shim::$logs = array();
    WP_Shim::$settings = array('client_id' => 'app-id', 'client_secret' => 'app-secret', 'tenant_id' => 'tenant-guid');
}

function id_token_for($upn) {
    return 'eyJhbGciOiJub25lIn0.' . rtrim(strtr(base64_encode(json_encode(array('preferred_username' => $upn))), '+/', '-_'), '=') . '.';
}

/** Run begin + complete with a canned token response. Returns [auth, begin_url, result]. */
function connect_jamie(array $token_body = array()) {
    $auth = new Azure_Calendar_Series_Auth();
    $url = $auth->begin_authorization(1);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    WP_Shim::on_request('oauth2/v2.0/token', 200, array_merge(array(
        'access_token'  => 'AT-ONE-secret',
        'refresh_token' => 'RT-ONE-secret',
        'expires_in'    => 3599,
        'scope'         => 'https://graph.microsoft.com/Calendars.ReadWrite https://graph.microsoft.com/Calendars.ReadWrite.Shared openid profile offline_access',
        'id_token'      => id_token_for('jamie@wilderptsa.net'),
    ), $token_body));
    $result = $auth->complete_authorization($q['state'], 'AUTH-CODE', '', '', 1);
    return array($auth, $url, $result, $q);
}

function stored_option_text() {
    return json_encode(get_option(Azure_Calendar_Series_Auth::OPTION, array()));
}

// ---------------------------------------------------------------------
// Encryption at rest
// ---------------------------------------------------------------------
auth_reset();
$c = Azure_Token_Crypto::encrypt('refresh-token-value', 'ctx-a');
$t->check(is_string($c) && strpos($c, 'refresh-token-value') === false, 'ciphertext does not contain the token');
$t->equals('refresh-token-value', Azure_Token_Crypto::decrypt($c, 'ctx-a'), 'decrypts with the same context');
$t->equals(false, Azure_Token_Crypto::decrypt($c, 'ctx-b'), 'another context cannot decrypt it');
// The last Base64 character can contain unused padding bits. Change a full sextet.
$tampered = $c;
$tampered[-4] = $c[-4] === 'A' ? 'B' : 'A';
$t->equals(false, Azure_Token_Crypto::decrypt($tampered, 'ctx-a'), 'tampered ciphertext is rejected');
$t->equals('option', Azure_Token_Crypto::key_source(), 'without PTA_TOOLS_TOKEN_KEY the key lives in its own option');
$t->check(strlen((string) get_option(Azure_Token_Crypto::KEY_OPTION)) >= 64, 'a random key is generated once');
$crypto_code = '';
foreach (token_get_all(file_get_contents(AZURE_PLUGIN_PATH . 'includes/class-token-crypto.php')) as $tok) {
    $crypto_code .= (is_array($tok) && in_array($tok[0], array(T_COMMENT, T_DOC_COMMENT), true)) ? '' : (is_array($tok) ? $tok[1] : $tok);
}
$t->check(strpos($crypto_code, 'wp_salt') === false, 'the key never comes from wp_salt (regenerated on every container revision)');
putenv('PTA_TOOLS_TOKEN_KEY=env-key-material-0123456789abcdef');
$t->equals('env', Azure_Token_Crypto::key_source(), 'PTA_TOOLS_TOKEN_KEY in the environment wins over the option');
$t->equals(false, Azure_Token_Crypto::decrypt($c, 'ctx-a'), 'ciphertext from another key cannot be read');
putenv('PTA_TOOLS_TOKEN_KEY');

// ---------------------------------------------------------------------
// Connect: authorization code + PKCE
// ---------------------------------------------------------------------
auth_reset();
list($auth, $url, $result, $q) = connect_jamie();
$t->check(strpos($url, 'https://login.microsoftonline.com/tenant-guid/oauth2/v2.0/authorize?') === 0, 'sends the admin to the tenant\'s authorize endpoint');
$t->equals('code', $q['response_type'], 'authorization code flow');
$t->equals('S256', $q['code_challenge_method'], 'PKCE with S256');
$t->equals('https://example.test/wp-admin/admin-post.php?action=azure_calendar_series_oauth', $q['redirect_uri'], 'redirect URI is the admin-post callback');
foreach (array('Calendars.ReadWrite', 'Calendars.ReadWrite.Shared', 'offline_access') as $scope) {
    $t->check(preg_match('~(^| |/)' . preg_quote($scope, '~') . '( |$)~', $q['scope']) === 1, "asks for {$scope}");
}
$exchange = WP_Shim::$http_calls[0]['args']['body'];
$t->equals('authorization_code', $exchange['grant_type'], 'redeems the code');
$t->equals(Azure_Calendar_Series_Auth::pkce_challenge($exchange['code_verifier']), $q['code_challenge'], 'with the verifier matching the challenge');
$t->equals($q['redirect_uri'], $exchange['redirect_uri'], 'and the same redirect URI');
$t->check(is_array($result) && $result['account'] === 'jamie@wilderptsa.net', 'connected as Jamie (from the id_token)');
$conn = Azure_Calendar_Series_Auth::connection();
$t->equals('connected', $conn['status'], 'connection is stored');
$t->check(in_array('Calendars.ReadWrite.Shared', $conn['scopes'], true), 'granted scopes are recorded');
$t->check(strpos(stored_option_text(), 'RT-ONE-secret') === false && strpos(stored_option_text(), 'AT-ONE-secret') === false, 'tokens are encrypted at rest');
$t->check(!array_key_exists('refresh', $conn) && !array_key_exists('access', $conn), 'connection() never exposes token fields');
$t->check(!WP_Shim::logged('RT-ONE') && !WP_Shim::logged('AT-ONE') && !WP_Shim::logged('AUTH-CODE'), 'tokens and codes are never logged');

$replay = $auth->complete_authorization($q['state'], 'AUTH-CODE', '', '', 1);
$t->equals('invalid_state', is_wp_error($replay) ? $replay->get_error_code() : '', 'a state cannot be used twice');

auth_reset();
$auth = new Azure_Calendar_Series_Auth();
parse_str((string) parse_url($auth->begin_authorization(1), PHP_URL_QUERY), $q);
$other = $auth->complete_authorization($q['state'], 'AUTH-CODE', '', '', 2);
$t->equals('invalid_state', is_wp_error($other) ? $other->get_error_code() : '', 'another WordPress user cannot finish someone else\'s sign-in');
$t->equals(0, count(WP_Shim::$http_calls), 'and no code is redeemed');
$forged = $auth->complete_authorization('forged-state-forged-state-1234', 'AUTH-CODE', '', '', 1);
$t->equals('invalid_state', is_wp_error($forged) ? $forged->get_error_code() : '', 'an unknown state is rejected');

auth_reset();
$auth = new Azure_Calendar_Series_Auth();
parse_str((string) parse_url($auth->begin_authorization(1), PHP_URL_QUERY), $q);
$denied = $auth->complete_authorization($q['state'], '', 'consent_required', 'AADSTS65001: The user or administrator has not consented.', 1);
$t->equals('consent_denied', is_wp_error($denied) ? $denied->get_error_code() : '', 'declined or blocked consent is reported');
$t->check(is_wp_error($denied) && strpos($denied->get_error_message(), 'Global Administrator') !== false, 'and explains admin consent may be required by tenant policy');

auth_reset();
list(, , $result) = connect_jamie(array('scope' => 'https://graph.microsoft.com/Calendars.ReadWrite openid offline_access'));
$t->equals('missing_scope', is_wp_error($result) ? $result->get_error_code() : '', 'a sign-in without Calendars.ReadWrite.Shared is refused');
$t->equals('disconnected', Azure_Calendar_Series_Auth::connection()['status'], 'and nothing is stored');

auth_reset();
WP_Shim::$settings['client_secret'] = '';
$t->equals('no_credentials', ($e = (new Azure_Calendar_Series_Auth())->begin_authorization(1)) instanceof WP_Error ? $e->get_error_code() : '', 'connect needs the app credentials first');

// ---------------------------------------------------------------------
// Using and refreshing the token
// ---------------------------------------------------------------------
auth_reset();
list($auth) = connect_jamie();
WP_Shim::$http_calls = array();
$t->equals('AT-ONE-secret', $auth->get_series_token(), 'a fresh access token is used as-is');
$t->equals(0, count(WP_Shim::$http_calls), 'without calling Microsoft');

$opt = get_option(Azure_Calendar_Series_Auth::OPTION);
$opt['expires_at'] = time() - 10;
update_option(Azure_Calendar_Series_Auth::OPTION, $opt);
WP_Shim::$http_responses = array();
WP_Shim::on_request('oauth2/v2.0/token', 200, array('access_token' => 'AT-TWO-secret', 'refresh_token' => 'RT-TWO-secret', 'expires_in' => 3599, 'scope' => 'Calendars.ReadWrite Calendars.ReadWrite.Shared'));
$t->equals('AT-TWO-secret', $auth->get_series_token(), 'an expired access token is refreshed automatically');
$refresh = WP_Shim::$http_calls[0]['args']['body'];
$t->equals('refresh_token', $refresh['grant_type'], 'with the refresh_token grant');
$t->equals('RT-ONE-secret', $refresh['refresh_token'], 'using the stored (decrypted) refresh token');
$opt = get_option(Azure_Calendar_Series_Auth::OPTION);
$t->equals('RT-TWO-secret', Azure_Token_Crypto::decrypt($opt['refresh'], 'calendar-series-refresh'), 'the rotated refresh token is stored');
$t->check(strpos(stored_option_text(), 'RT-TWO-secret') === false, 'still encrypted');

$opt['expires_at'] = time() - 10;
update_option(Azure_Calendar_Series_Auth::OPTION, $opt);
WP_Shim::$http_responses = array();
WP_Shim::on_request('oauth2/v2.0/token', 200, array('access_token' => 'AT-THREE', 'expires_in' => 3599));
$auth->get_series_token();
$opt = get_option(Azure_Calendar_Series_Auth::OPTION);
$t->equals('RT-TWO-secret', Azure_Token_Crypto::decrypt($opt['refresh'], 'calendar-series-refresh'), 'a refresh response without a new refresh token keeps the old one');

// Transient failure: still connected.
$opt['expires_at'] = time() - 10;
update_option(Azure_Calendar_Series_Auth::OPTION, $opt);
WP_Shim::$http_responses = array();
$down = $auth->get_series_token();
$t->equals('token_transport', is_wp_error($down) ? $down->get_error_code() : '', 'an unreachable token endpoint is a temporary error');
$t->equals('connected', Azure_Calendar_Series_Auth::connection()['status'], 'and does not drop the connection');
WP_Shim::on_request('oauth2/v2.0/token', 503, array('error' => 'temporarily_unavailable', 'error_description' => 'AADSTS90033: busy'));
$busy = $auth->get_series_token();
$t->equals('token_refresh', is_wp_error($busy) ? $busy->get_error_code() : '', 'a non-permanent token error is temporary too');
$t->equals('connected', Azure_Calendar_Series_Auth::connection()['status'], 'still connected');

// Revoked consent / password reset: needs Reconnect.
WP_Shim::$http_responses = array();
WP_Shim::on_request('oauth2/v2.0/token', 400, array('error' => 'invalid_grant', 'error_description' => "AADSTS50173: The provided grant has expired due to it being revoked.\r\nTrace ID: abc"));
$revoked = $auth->get_series_token();
$t->equals('delegated_reconnect', is_wp_error($revoked) ? $revoked->get_error_code() : '', 'a revoked refresh token needs Reconnect');
$t->check(is_wp_error($revoked) && strpos($revoked->get_error_message(), 'Reconnect') !== false && strpos($revoked->get_error_message(), 'jamie@wilderptsa.net') !== false, 'the message names the account and says Reconnect');
$conn = Azure_Calendar_Series_Auth::connection();
$t->equals('needs_reconnect', $conn['status'], 'the connection is flagged');
$t->equals('invalid_grant AADSTS50173', $conn['last_error'], 'with the error code, not the description');
$opt = get_option(Azure_Calendar_Series_Auth::OPTION);
$t->check(!isset($opt['refresh']) && !isset($opt['access']), 'the dead tokens are deleted');
$t->check(WP_Shim::logged('needs reconnecting (invalid_grant AADSTS50173)') && !WP_Shim::logged('RT-'), 'the failure is logged without tokens');
WP_Shim::$http_calls = array();
$again = $auth->get_series_token();
$t->equals('delegated_reconnect', is_wp_error($again) ? $again->get_error_code() : '', 'later calls keep asking for Reconnect');
$t->equals(0, count(WP_Shim::$http_calls), 'without hammering Microsoft');

// Reconnect clears it.
WP_Shim::$http_responses = array();
list($auth) = connect_jamie();
$t->equals('connected', Azure_Calendar_Series_Auth::connection()['status'], 'Reconnect restores the connection');
$t->equals('', Azure_Calendar_Series_Auth::connection()['last_error'], 'and clears the error');

// Encryption key changed under us.
putenv('PTA_TOOLS_TOKEN_KEY=a-brand-new-key-0123456789abcdef');
$changed = $auth->get_series_token();
$t->equals('delegated_reconnect', is_wp_error($changed) ? $changed->get_error_code() : '', 'tokens encrypted with an old key mean Reconnect');
putenv('PTA_TOOLS_TOKEN_KEY');

// Disconnect.
WP_Shim::$http_responses = array();
list($auth) = connect_jamie();
$auth->disconnect();
$t->equals(null, get_option(Azure_Calendar_Series_Auth::OPTION, null), 'Disconnect deletes the stored tokens');
$t->equals('delegated_not_connected', ($e = $auth->get_series_token()) instanceof WP_Error ? $e->get_error_code() : '', 'and series writes then ask for a connection');

// ---------------------------------------------------------------------
// Mode selection
// ---------------------------------------------------------------------
auth_reset();
$t->equals('delegated', Azure_Calendar_Series_Auth::mode(), 'delegated is the default mode');
$t->check(Azure_Calendar_Series_Auth::token_source() instanceof Azure_Calendar_Series_Auth, 'and uses the connected account');
$t->equals('delegated', (new Azure_Calendar_Series_Graph())->mode(), 'the Graph writer defaults to delegated');
Azure_Calendar_Series_Auth::set_mode('app');
$t->equals('app', Azure_Calendar_Series_Auth::mode(), 'app-only can be chosen');
$t->check(Azure_Calendar_Series_Auth::token_source() instanceof Azure_Calendar_Auth, 'and uses the app-only calendar auth');
$t->equals('app', (new Azure_Calendar_Series_Graph())->mode(), 'the Graph writer follows the setting');
Azure_Calendar_Series_Auth::set_mode('something-else');
$t->equals('delegated', Azure_Calendar_Series_Auth::mode(), 'anything else falls back to delegated');

// ---------------------------------------------------------------------
// One sign-in for everything: calendar sync, discovery and embeds
// ---------------------------------------------------------------------
auth_reset();
$t->check(!Azure_Calendar_Series_Auth::is_ready(), 'nothing is ready before anyone connects');
$t->equals('delegated_not_connected', ($e = Azure_Calendar_Series_Auth::graph_token()) instanceof WP_Error ? $e->get_error_code() : '', 'calendar reads have no token until the shared sign-in is connected');
connect_jamie();
$t->check(Azure_Calendar_Series_Auth::is_ready(), 'connecting makes calendar reads ready');
$t->equals('AT-ONE-secret', Azure_Calendar_Series_Auth::graph_token(), 'calendar reads use the shared delegated token');
Azure_Calendar_Series_Auth::set_mode('app');
WP_Shim::$http_responses = array();
WP_Shim::$transients = array();
WP_Shim::on_request('oauth2/v2.0/token', 200, array('access_token' => 'APP-ONLY', 'expires_in' => 3599));
$t->check(Azure_Calendar_Series_Auth::is_ready(), 'app-only mode is ready without a connected account');
$t->equals('APP-ONLY', Azure_Calendar_Series_Auth::graph_token(), 'and calendar reads use the app-only token');
Azure_Calendar_Series_Auth::set_mode('delegated');
(new Azure_Calendar_Series_Auth())->mark_needs_reconnect('invalid_grant');
$t->check(!Azure_Calendar_Series_Auth::is_ready(), 'a revoked sign-in is not ready');

$graph_src = file_get_contents(AZURE_PLUGIN_PATH . 'includes/class-calendar-graph-api.php');
$t->check(strpos($graph_src, 'get_user_access_token') === false && strpos($graph_src, '->get_access_token(') === false, 'no calendar Graph call uses the retired per-user sign-in');
foreach (array('includes/class-calendar-sync-engine.php', 'includes/class-calendar-sync-ajax.php') as $file) {
    $src = file_get_contents(AZURE_PLUGIN_PATH . $file);
    $t->check(strpos($src, 'empty($user_email)') === false, basename($file) . ' no longer requires the old Calendar Config account');
}
foreach (array('admin/calendar-sync-page.php', 'admin/calendar-page.php') as $file) {
    $src = file_get_contents(AZURE_PLUGIN_PATH . $file);
    $t->check(strpos($src, 'has_valid_user_token') === false && strpos($src, 'Azure_Calendar_Series_Auth::is_ready()') !== false, basename($file) . ' checks the shared sign-in');
}

// ---------------------------------------------------------------------
// Series writes in delegated mode
// ---------------------------------------------------------------------
$world = series_world();
auth_reset();
list($jamie) = connect_jamie();
$graph = new Test_Series_Graph($jamie, $world['exchange']);
$manager = new Azure_Calendar_Series_Manager($graph, new Azure_Calendar_Sync_Engine(false), new Azure_Calendar_GraphAPI());
$created = $manager->create(watchdogs_input());
$t->check(is_array($created), 'a series is created with the delegated token', is_wp_error($created) ? $created->get_error_message() : '');
$t->equals('Bearer AT-ONE-secret', $graph->headers[0]['Authorization'] ?? '', 'Graph calls carry the connected account\'s token');
$t->check(strpos($world['exchange']->calls[0]['url'], '/users/watchdogscalendar@wilderptsa.net/calendars/CAL-W/events') !== false, 'and write to the shared mailbox through /users/{mailbox}');

$check = $manager->check_access(1);
$t->check($check['ok'], 'Check access passes when the account can edit the calendar');
$t->check(strpos($check['message'], 'Nothing was written') !== false, 'and says nothing was written');
$t->check(strpos(implode(' ', $check['details']), 'jamie@wilderptsa.net') !== false, 'and names the signed-in account');
$writes = $world['exchange']->count_calls('POST') + $world['exchange']->count_calls('PATCH') + $world['exchange']->count_calls('DELETE');
$world['exchange']->can_edit = false;
$check = $manager->check_access(1);
$t->check(!$check['ok'], 'Check access fails when the account can only read');
$t->check(strpos($check['message'], 'Editor') !== false, 'and says to grant Editor rights in Exchange');
$t->equals($writes, $world['exchange']->count_calls('POST') + $world['exchange']->count_calls('PATCH') + $world['exchange']->count_calls('DELETE'), 'Check access never writes');

$world['exchange']->forbid = true;
$denied = $manager->create(watchdogs_input(array('title' => 'Another')));
$t->equals('graph_permission', is_wp_error($denied) ? $denied->get_error_code() : '', 'a 403 in delegated mode is a permission error');
$t->check(is_wp_error($denied) && strpos($denied->get_error_message(), 'as jamie@wilderptsa.net') !== false && strpos($denied->get_error_message(), 'Editor') !== false, 'naming the account and the Exchange calendar permission');
$t->check(is_wp_error($denied) && strpos($denied->get_error_message(), 'Application Calendars.ReadWrite') === false, 'not the app-only RBAC role');
$world['exchange']->forbid = false;

$jamie->mark_needs_reconnect('invalid_grant AADSTS50173');
$blocked = (new Azure_Calendar_Series_Manager(new Test_Series_Graph(new Azure_Calendar_Series_Auth(), $world['exchange']), new Azure_Calendar_Sync_Engine(false), new Azure_Calendar_GraphAPI()))->create(watchdogs_input(array('title' => 'Blocked')));
$t->equals('delegated_reconnect', is_wp_error($blocked) ? $blocked->get_error_code() : '', 'with a revoked sign-in, saving a series asks for Reconnect');

// ---------------------------------------------------------------------
// Admin gates
// ---------------------------------------------------------------------
$admin = file_get_contents(AZURE_PLUGIN_PATH . 'includes/class-calendar-series-admin.php');
foreach (array('handle_connect' => "check_admin_referer('azure_calendar_series_connect')", 'handle_disconnect' => "check_admin_referer('azure_calendar_series_disconnect')", 'handle_mode' => "check_admin_referer('azure_calendar_series_mode')") as $fn => $nonce) {
    $body = substr($admin, strpos($admin, "function {$fn}("), 400);
    $t->check(strpos($body, '$this->require_admin();') !== false && strpos($body, $nonce) !== false, "{$fn} requires an administrator and its nonce");
}
$oauth = substr($admin, strpos($admin, 'function handle_oauth('), 600);
$t->check(strpos($oauth, '$this->require_admin();') !== false && strpos($oauth, 'get_current_user_id()') !== false, 'the OAuth callback requires an administrator and binds the state to them');

exit($t->finish() === 0 ? 0 : 1);
