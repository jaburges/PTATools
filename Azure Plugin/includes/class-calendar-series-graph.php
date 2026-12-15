<?php
/**
 * Microsoft Graph writes for plugin-owned recurring series.
 *
 * Every call uses the calendar app registration's app-only token and the
 * target mailbox's own endpoints (/users/{mailbox}/...), so the series is an
 * event the mailbox organizes, not an invitation that needs accepting.
 *
 * Needs the Calendars.ReadWrite application permission, granted either in
 * Entra (with admin consent) or through Exchange RBAC for Applications.
 * A 401/403 comes back as a WP_Error whose message tells an admin what to
 * grant; see docs/calendar-recurring-series.md.
 *
 * @package AzurePlugin
 * @since   3.147.218
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_Calendar_Series_Graph {

    const GRAPH = 'https://graph.microsoft.com/v1.0';

    const INSTANCE_SELECT = 'id,subject,start,end,location,body,isAllDay,isCancelled,seriesMasterId,type,iCalUId,originalStart,categories';

    /** @var Azure_Calendar_Auth|null */
    private $auth;

    /** @var string|null */
    private $token;

    /**
     * @param Azure_Calendar_Auth|null $auth
     */
    public function __construct($auth = null) {
        if ($auth === null && class_exists('Azure_Calendar_Auth')) {
            $auth = new Azure_Calendar_Auth();
        }
        $this->auth = $auth;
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
        $url = self::GRAPH . '/users/' . self::user_segment($mailbox) . '/events/' . rawurlencode($master_id) . '/instances?'
            . http_build_query(array(
                'startDateTime' => $start,
                'endDateTime'   => $end,
                '$select'       => self::INSTANCE_SELECT,
                '$top'          => 200,
            ));
        $all = array();
        $pages = 0;
        while ($url !== '' && $pages < 25) {
            $pages++;
            $page = $this->request('GET', $url, null, array(200), $windows_timezone);
            if (is_wp_error($page)) {
                return $page;
            }
            foreach ((array) ($page['value'] ?? array()) as $row) {
                if (is_array($row)) {
                    $all[] = $row;
                }
            }
            $url = (string) ($page['@odata.nextLink'] ?? '');
        }
        if ($url !== '') {
            return new WP_Error('graph_paging', 'Outlook returned more occurrences than the plugin will page through (5,000).');
        }
        return $all;
    }

    /**
     * Read-only permission check for the Series tab: can the app read the
     * target calendar, and which application roles does its token carry?
     *
     * @return array{ok:bool,message:string,roles:string[],has_role:bool}
     */
    public function check_access($mailbox, $calendar_id) {
        $token = $this->token();
        if (is_wp_error($token)) {
            return array('ok' => false, 'message' => $token->get_error_message(), 'roles' => array(), 'has_role' => false);
        }
        $roles = class_exists('Azure_Calendar_Auth') ? Azure_Calendar_Auth::token_roles($token) : array();
        $has_role = in_array('Calendars.ReadWrite', $roles, true);
        $url = self::GRAPH . '/users/' . self::user_segment($mailbox) . '/calendars/' . rawurlencode($calendar_id) . '?$select=id,name,canEdit';
        $result = $this->request('GET', $url, null, array(200));
        if (is_wp_error($result)) {
            return array('ok' => false, 'message' => $result->get_error_message(), 'roles' => $roles, 'has_role' => $has_role);
        }
        $name = (string) ($result['name'] ?? $calendar_id);
        $message = $has_role
            ? sprintf('The app can read "%s" in %s and its token carries Calendars.ReadWrite.', $name, $mailbox)
            : sprintf('The app can read "%s" in %s. Its token has no Calendars.ReadWrite role, which is expected with Exchange RBAC for Applications; saving a series is the real write test.', $name, $mailbox);
        return array('ok' => true, 'message' => $message, 'roles' => $roles, 'has_role' => $has_role);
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
     * @return array|WP_Error Decoded body ([] when empty).
     */
    private function request($method, $url, $body, array $ok_codes, $windows_timezone = '', array $prefer = array()) {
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
        $raw  = (string) wp_remote_retrieve_body($response);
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
        return self::error_for_status($code, $graph_code, $graph_msg, $url);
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
    public static function error_for_status($code, $graph_code, $graph_msg, $url = '') {
        $mailbox = '';
        if (preg_match('~/users/([^/?]+)~', (string) $url, $m)) {
            $mailbox = rawurldecode($m[1]);
        }
        $detail = trim($graph_code . ($graph_msg !== '' ? ': ' . $graph_msg : ''));
        $data = array('status' => (int) $code, 'graph_code' => $graph_code);

        if ($code === 401 || $code === 403) {
            $message = sprintf(
                'Microsoft Graph refused to write to %s (HTTP %d%s). The PTA Tools app registration needs the Calendars.ReadWrite application permission for this mailbox: either grant it in Entra with admin consent, or assign the Exchange "Application Calendars.ReadWrite" role scoped to this mailbox. If you use an application access policy or RBAC scope, check the mailbox is inside it. See docs/calendar-recurring-series.md.',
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
