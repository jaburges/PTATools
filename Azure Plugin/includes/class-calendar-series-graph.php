<?php
/**
 * Microsoft Graph writes for plugin-owned recurring series.
 *
 * Every call goes to the target mailbox's own endpoints (/users/{mailbox}/...),
 * so the series is an event in that mailbox, not an invitation that needs
 * accepting.
 *
 * Token source (Azure_Calendar_Series_Auth::mode()):
 *   - delegated (default): the connected admin's token with
 *     Calendars.ReadWrite.Shared; that account needs edit rights on the
 *     mailbox calendar (delegate / folder permission or Full Access).
 *   - app: the app registration's app-only token with the Calendars.ReadWrite
 *     application permission.
 * A 401/403 comes back as a WP_Error whose message tells an admin what to
 * grant for the mode in use; see docs/calendar-recurring-series.md.
 *
 * @package AzurePlugin
 * @since   3.147.220
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_Calendar_Series_Graph {

    const GRAPH = 'https://graph.microsoft.com/v1.0';

    const INSTANCE_SELECT = 'id,subject,start,end,location,body,isAllDay,isCancelled,seriesMasterId,type,iCalUId,originalStart,categories';

    /**
     * Delegated source (has get_series_token()) or app-only source (has
     * get_app_access_token()).
     *
     * @var object|null
     */
    private $auth;

    /** @var string|null */
    private $token;

    /**
     * @param object|null $auth Token source; defaults to the configured mode's.
     */
    public function __construct($auth = null) {
        if ($auth === null && class_exists('Azure_Calendar_Series_Auth')) {
            $auth = Azure_Calendar_Series_Auth::token_source();
        }
        $this->auth = $auth;
    }

    /**
     * @return string 'delegated' or 'app'
     */
    public function mode() {
        return ($this->auth && method_exists($this->auth, 'get_series_token')) ? 'delegated' : 'app';
    }

    /**
     * Create the series master in a mailbox calendar.
     *
     * @return array|WP_Error Created event (id, iCalUId, ...).
     */
    public function create_event($mailbox, $calendar_id, array $payload, $windows_timezone = '') {
        $url = self::GRAPH . '/users/' . self::user_segment($mailbox) . '/calendars/' . rawurlencode($calendar_id) . '/events';
        return $this->request('POST', $url, $payload, array(201), $windows_timezone);
    }

    /**
     * @return array|WP_Error
     */
    public function update_event($mailbox, $event_id, array $patch, $windows_timezone = '') {
        $url = self::GRAPH . '/users/' . self::user_segment($mailbox) . '/events/' . rawurlencode($event_id);
        return $this->request('PATCH', $url, $patch, array(200), $windows_timezone);
    }

    /**
     * @return array|WP_Error
     */
    public function get_event($mailbox, $event_id, $windows_timezone = '') {
        $url = self::GRAPH . '/users/' . self::user_segment($mailbox) . '/events/' . rawurlencode($event_id)
            . '?$select=id,subject,body,start,end,location,recurrence,iCalUId,type';
        return $this->request('GET', $url, null, array(200), $windows_timezone, array('outlook.body-content-type="text"'));
    }

    /**
     * Delete an event or a single occurrence. A 404 means it is already gone.
     *
     * @return true|WP_Error
     */
    public function delete_event($mailbox, $event_id) {
        $url = self::GRAPH . '/users/' . self::user_segment($mailbox) . '/events/' . rawurlencode($event_id);
        $result = $this->request('DELETE', $url, null, array(204, 404));
        return is_wp_error($result) ? $result : true;
    }

    /**
     * Every occurrence and exception of a series in a date range, following
     * paging. Any failed page fails the whole call, so callers never mistake
     * a partial list for a complete one.
     *
     * @param string $start ISO 8601 (UTC) range start.
     * @param string $end   ISO 8601 (UTC) range end.
     * @return array|WP_Error Raw Graph events.
     */
    public function list_instances($mailbox, $master_id, $start, $end, $windows_timezone = '') {
        $endpoint = self::GRAPH . '/users/' . self::user_segment($mailbox) . '/events/' . rawurlencode($master_id) . '/instances';
        $url = $endpoint . '?' . http_build_query(array(
            'startDateTime' => $start,
            'endDateTime'   => $end,
            '$select'       => self::INSTANCE_SELECT,
            '$top'          => 200,
        ));
        $all = array();
        $visited = array();
        $expected = null;
        do {
            if (isset($visited[$url]) || count($visited) >= 25) {
                return new WP_Error('graph_paging', 'Outlook repeated a page or exceeded the 25-page limit for occurrences.');
            }
            $visited[$url] = true;
            $page = $this->request('GET', $url, null, array(200), $windows_timezone, array(), true);
            if (is_wp_error($page)) {
                // A lost continuation is not evidence that the master was deleted.
                if (count($visited) > 1 && $page->get_error_code() === 'graph_not_found') {
                    return new WP_Error('graph_paging', 'Outlook could not retrieve the next page of occurrences. Try again.');
                }
                return $page;
            }
            if (array_key_exists('@odata.count', $page)) {
                $count = $page['@odata.count'];
                if (!is_int($count) || $count < 0 || ($expected !== null && $expected !== $count)) {
                    return new WP_Error('graph_paging', 'Outlook returned an invalid occurrence count.');
                }
                $expected = $count;
            }
            foreach ($page['value'] as $row) {
                if (!self::valid_instance($row, $master_id) || isset($all[$row['id']])) {
                    return new WP_Error('graph_instances', 'Outlook returned an incomplete or duplicate occurrence. Try again.');
                }
                $all[$row['id']] = $row;
            }
            if (!array_key_exists('@odata.nextLink', $page)) {
                break;
            }
            $url = $page['@odata.nextLink'];
            // The continuation query is opaque. Only send the token to the same Graph collection.
            if (!is_string($url) || strpos($url, self::GRAPH . '/') !== 0 || preg_match('/[\s\x00-\x1f#\\\\]|%(?![0-9a-f]{2})/i', $url)
                || !filter_var($url, FILTER_VALIDATE_URL) || !parse_url($url, PHP_URL_QUERY)
                || rawurldecode(explode('?', $url, 2)[0]) !== rawurldecode($endpoint)) {
                return new WP_Error('graph_paging', 'Outlook returned an invalid next page of occurrences.');
            }
        } while (true);
        if ($expected !== null && count($all) !== $expected) {
            return new WP_Error('graph_paging', 'Outlook did not return the expected number of occurrences.');
        }
        return array_values($all);
    }

    /** Validate identity and scheduling data before any caller can infer missing dates. */
    private static function valid_instance($row, $master_id) {
        if (!is_array($row) || empty($row['id']) || !is_string($row['id'])
            || preg_match('/[\s\x00-\x1f\x7f]/u', $row['id']) || $row['id'] === $master_id
            || ($row['seriesMasterId'] ?? null) !== $master_id
            || !in_array($row['type'] ?? null, array('occurrence', 'exception'), true)
            || !is_bool($row['isCancelled'] ?? null) || !is_bool($row['isAllDay'] ?? null)
            || !is_string($row['iCalUId'] ?? null) || trim($row['iCalUId']) === ''
            || !is_string($row['subject'] ?? null)
            || (isset($row['body']) && (!is_array($row['body']) || !is_string($row['body']['content'] ?? '')))
            || (isset($row['location']) && (!is_array($row['location']) || !is_string($row['location']['displayName'] ?? '')))
            || !self::valid_timestamp($row['originalStart'] ?? null, true)) {
            return false;
        }
        foreach (array('start', 'end') as $field) {
            $time = $row[$field] ?? null;
            if (!is_array($time) || !self::valid_timestamp($time['dateTime'] ?? null)
                || !is_string($time['timeZone'] ?? null) || trim($time['timeZone']) === '') {
                return false;
            }
        }
        return true;
    }

    private static function valid_timestamp($value, $require_offset = false) {
        // date_parse alone also accepts relative expressions and normalizes impossible dates.
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?(Z|[+-](?:0\d|1[0-3]):[0-5]\d|[+-]14:00)?$/D', $value, $parts)
            || ($require_offset && empty($parts[1]))) {
            return false;
        }
        $date = date_parse($value);
        return !$date['error_count'] && !$date['warning_count'];
    }

    /**
     * Permission check for the Series tab, without writing anything: read the
     * target calendar and its canEdit flag, which Exchange computes for the
     * caller (the connected account in delegated mode).
     *
     * @return array{ok:bool,message:string,details:string[],roles:string[],has_role:bool}
     */
    public function check_access($mailbox, $calendar_id) {
        $out = array('ok' => false, 'message' => '', 'details' => array(), 'roles' => array(), 'has_role' => false);
        $token = $this->token();
        if (is_wp_error($token)) {
            $out['message'] = $token->get_error_message();
            return $out;
        }
        $delegated = $this->mode() === 'delegated';
        if ($delegated) {
            $conn = Azure_Calendar_Series_Auth::connection();
            $out['details'][] = sprintf('Signed in as %s (delegated).', $conn['account'] !== '' ? $conn['account'] : 'the connected account');
            $missing = Azure_Calendar_Series_Auth::missing_scopes(implode(' ', $conn['scopes']));
            if ($missing) {
                $out['message'] = 'The connected sign-in is missing ' . implode(' and ', $missing) . '. Add the delegated permission to the app registration and click Reconnect.';
                return $out;
            }
            $out['details'][] = 'Granted: ' . implode(', ', $conn['scopes']) . '.';
        } else {
            $out['roles'] = class_exists('Azure_Calendar_Auth') ? Azure_Calendar_Auth::token_roles($token) : array();
            $out['has_role'] = in_array('Calendars.ReadWrite', $out['roles'], true);
            $out['details'][] = $out['roles']
                ? 'Application roles in the token: ' . implode(', ', $out['roles']) . '.'
                : 'The app-only token carries no application roles (expected with Exchange RBAC for Applications).';
        }

        $url = self::GRAPH . '/users/' . self::user_segment($mailbox) . '/calendars/' . rawurlencode($calendar_id) . '?$select=id,name,canEdit,owner';
        $result = $this->request('GET', $url, null, array(200));
        if (is_wp_error($result)) {
            $out['message'] = $result->get_error_message();
            return $out;
        }
        $name = (string) ($result['name'] ?? $calendar_id);
        $who = $delegated ? 'The connected account' : 'The app';
        if (array_key_exists('canEdit', $result) && !$result['canEdit']) {
            $out['message'] = $delegated
                ? sprintf('%s can read "%s" in %s but cannot edit it. In Exchange, give that account Editor rights on the mailbox calendar (or Full Access), then check again.', $who, $name, $mailbox)
                : sprintf('%s can read "%s" in %s but Outlook reports it cannot edit it.', $who, $name, $mailbox);
            return $out;
        }
        $out['ok'] = true;
        $out['message'] = sprintf('%s can read and edit "%s" in %s. Nothing was written.', $who, $name, $mailbox);
        return $out;
    }

    /**
     * Mailbox address as a path segment. Graph accepts the @ as-is.
     */
    private static function user_segment($mailbox) {
        return str_replace('%40', '@', rawurlencode((string) $mailbox));
    }

    /**
     * @return string|WP_Error
     */
    private function token() {
        if ($this->token !== null) {
            return $this->token;
        }
        if ($this->auth && method_exists($this->auth, 'get_series_token')) {
            $token = $this->auth->get_series_token();
            if (is_wp_error($token)) {
                return $token;
            }
            $this->token = (string) $token;
            return $this->token;
        }
        if (!$this->auth || !method_exists($this->auth, 'get_app_access_token')) {
            return new WP_Error('graph_no_app_token', 'Calendar authentication is not available.');
        }
        $token = $this->auth->get_app_access_token();
        if (!$token) {
            $why = method_exists($this->auth, 'get_last_app_token_error') ? (string) $this->auth->get_last_app_token_error() : '';
            return new WP_Error(
                'graph_no_app_token',
                trim('Could not get an app-only Microsoft Graph token for the calendar app registration. ' . $why
                    . ' Check the client ID, secret and tenant ID under PTA Tools → System → Config.')
            );
        }
        $this->token = (string) $token;
        return $this->token;
    }

    /**
     * @param string     $method
     * @param string     $url
     * @param array|null $body
     * @param int[]      $ok_codes
     * @param string     $windows_timezone Windows time zone for Prefer: outlook.timezone.
     * @param string[]   $prefer           Extra Prefer header values.
     * @param bool       $instance_page    Require a Graph collection before decoding to arrays.
     * @return array|WP_Error Decoded body ([] when empty).
     */
    private function request($method, $url, $body, array $ok_codes, $windows_timezone = '', array $prefer = array(), $instance_page = false) {
        $token = $this->token();
        if (is_wp_error($token)) {
            return $token;
        }
        $headers = array(
            'Authorization' => 'Bearer ' . $token,
            'Content-Type'  => 'application/json',
        );
        if ($windows_timezone !== '') {
            array_unshift($prefer, 'outlook.timezone="' . $windows_timezone . '"');
        }
        if ($prefer) {
            $headers['Prefer'] = implode(', ', $prefer);
        }
        $args = array(
            'method'  => $method,
            'headers' => $headers,
            'timeout' => 30,
        );
        if ($body !== null) {
            $args['body'] = wp_json_encode($body);
        }

        $response = $this->send($url, $args);
        if (is_wp_error($response)) {
            return new WP_Error('graph_transport', 'Could not reach Microsoft Graph: ' . $response->get_error_message() . ' It is safe to try again: a repeated save does not create the series twice.');
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $raw = wp_remote_retrieve_body($response);
        $raw = is_string($raw) ? $raw : '';
        if ($instance_page && $code === 200) {
            // Associative decoding turns both {} and [] into an empty PHP array.
            $page = json_decode($raw);
            if (!is_object($page) || !is_array($page->value ?? null) || property_exists($page, 'error')) {
                return new WP_Error('graph_instances', 'Outlook returned an unreadable or incomplete page of occurrences. Try again.');
            }
            unset($page);
        }
        $data = $raw !== '' ? json_decode($raw, true) : array();
        if (!is_array($data)) {
            $data = array();
        }

        if (in_array($code, $ok_codes, true)) {
            return $data;
        }

        $graph_code = (string) ($data['error']['code'] ?? '');
        $graph_msg  = (string) ($data['error']['message'] ?? '');
        Azure_Logger::error("Calendar Series: Graph {$method} failed with HTTP {$code} {$graph_code}: {$graph_msg}", 'Calendar');
        return self::error_for_status($code, $graph_code, $graph_msg, $url, $this->mode());
    }

    /**
     * @return array|WP_Error
     */
    protected function send($url, array $args) {
        return wp_remote_request($url, $args);
    }

    /**
     * Turn a Graph failure into a message an admin can act on.
     *
     * @return WP_Error
     */
    public static function error_for_status($code, $graph_code, $graph_msg, $url = '', $mode = 'app') {
        $mailbox = '';
        if (preg_match('~/users/([^/?]+)~', (string) $url, $m)) {
            $mailbox = rawurldecode($m[1]);
        }
        $detail = trim($graph_code . ($graph_msg !== '' ? ': ' . $graph_msg : ''));
        $data = array('status' => (int) $code, 'graph_code' => $graph_code);

        if (($code === 401 || $code === 403) && $mode === 'delegated') {
            $who = class_exists('Azure_Calendar_Series_Auth') ? Azure_Calendar_Series_Auth::connection()['account'] : '';
            $message = $code === 401
                ? sprintf('Microsoft Graph did not accept the connected sign-in%s (HTTP 401%s). An administrator can reconnect under Calendar → Settings.', $who !== '' ? " ({$who})" : '', $detail !== '' ? ', ' . $detail : '')
                : sprintf(
                    'Microsoft Graph refused to write to %s as %s (HTTP 403%s). That account needs edit rights on the mailbox calendar: in Exchange give it Editor (or delegate) permission on the calendar folder, or Full Access to the mailbox, and make sure the sign-in granted Calendars.ReadWrite.Shared. See docs/calendar-recurring-series.md.',
                    $mailbox !== '' ? $mailbox : 'the mailbox',
                    $who !== '' ? $who : 'the connected account',
                    $detail !== '' ? ', ' . $detail : ''
                );
            return new WP_Error('graph_permission', $message, $data);
        }
        if ($code === 401 || $code === 403) {
            $message = sprintf(
                'Microsoft Graph refused to write to %s (HTTP %d%s). In app-only mode the PTA Tools app registration needs the Calendars.ReadWrite application permission for this mailbox: either grant it in Entra with admin consent, or assign the Exchange "Application Calendars.ReadWrite" role scoped to this mailbox. If you use an application access policy or RBAC scope, check the mailbox is inside it. See docs/calendar-recurring-series.md.',
                $mailbox !== '' ? $mailbox : 'the mailbox',
                (int) $code,
                $detail !== '' ? ', ' . $detail : ''
            );
            return new WP_Error('graph_permission', $message, $data);
        }
        if ($code === 404) {
            return new WP_Error('graph_not_found', 'Outlook could not find the mailbox, calendar or event' . ($detail !== '' ? " ({$detail})" : '') . '.', $data);
        }
        if ($code === 429 || $code >= 500) {
            return new WP_Error('graph_unavailable', sprintf('Microsoft Graph is busy or unavailable (HTTP %d). Nothing was lost; try again in a few minutes.', (int) $code), $data);
        }
        return new WP_Error('graph_error', sprintf('Microsoft Graph returned HTTP %d%s.', (int) $code, $detail !== '' ? ": {$detail}" : ''), $data);
    }
}
