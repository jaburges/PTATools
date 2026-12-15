<?php
/**
 * Microsoft Graph API handler for Calendar functionality
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_Calendar_GraphAPI {
    
    private $auth;
    private $cache_duration;

    /**
     * Where read tokens come from: callable returning string|WP_Error.
     * Defaults to the one shared Microsoft sign-in (Calendar → Series).
     *
     * @var callable|null
     */
    private $token_provider = null;

    /** @var string|null Reason the last get_calendar_events() call failed. */
    private $last_fetch_error = null;

    /** @var bool Whether the last get_calendar_events() call stopped before Graph's last page. */
    private $last_fetch_truncated = false;

    /** Graph's page size for calendarView; larger result sets follow @odata.nextLink. */
    const EVENTS_PAGE_SIZE = 500;
    
    public function __construct() {
        if (class_exists('Azure_Calendar_Auth')) {
            $this->auth = new Azure_Calendar_Auth();
        }
        
        $this->cache_duration = Azure_Settings::get_setting('calendar_cache_duration', 3600);
        
        // AJAX handlers
        add_action('wp_ajax_azure_calendar_get_calendars', array($this, 'ajax_get_calendars'));
        add_action('wp_ajax_azure_calendar_get_events', array($this, 'ajax_get_events'));
        add_action('wp_ajax_azure_calendar_create_event', array($this, 'ajax_create_event'));
        add_action('wp_ajax_azure_calendar_update_event', array($this, 'ajax_update_event'));
        add_action('wp_ajax_azure_calendar_delete_event', array($this, 'ajax_delete_event'));
    }
    
    /**
     * Get user calendars from Microsoft Graph
     * If $user_email is provided, gets calendars for that specific user (shared mailbox)
     */
    public function get_calendars($user_email = null, $force_refresh = false) {
        if (!$this->auth) {
            return array();
        }
        
        // Use different cache key for different users
        $cache_key = $user_email ? 'azure_calendar_calendars_' . md5($user_email) : 'azure_calendar_calendars';
        
        if (!$force_refresh) {
            $cached_data = $this->get_cached_data($cache_key);
            if ($cached_data !== false) {
                return $cached_data;
            }
        }
        
        $access_token = $this->shared_token();
        if (!$access_token) {
            return array();
        }
        
        try {
            // Build API URL - use specific user endpoint if user_email provided, otherwise use /me
            if ($user_email) {
                $api_url = "https://graph.microsoft.com/v1.0/users/{$user_email}/calendars";
                Azure_Logger::debug("Calendar API: Fetching calendars for user: {$user_email}");
            } else {
                $api_url = 'https://graph.microsoft.com/v1.0/me/calendars';
                Azure_Logger::debug("Calendar API: Fetching calendars for authenticated user");
            }
            
            $response = wp_remote_get($api_url, array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ),
                'timeout' => 30
            ));
            
            if (is_wp_error($response)) {
                Azure_Logger::error('Calendar API: Failed to get calendars - ' . $response->get_error_message());
                return array();
            }
            
            $response_code = wp_remote_retrieve_response_code($response);
            $response_body = wp_remote_retrieve_body($response);
            
            if ($response_code !== 200) {
                Azure_Logger::error('Calendar API: Calendar request failed with status ' . $response_code . ': ' . $response_body);
                return array();
            }
            
            $data = json_decode($response_body, true);
            $calendars = $data['value'] ?? array();
            
            // Cache the results
            $this->cache_data($cache_key, $calendars, $this->cache_duration);
            
            Azure_Logger::info('Calendar API: Retrieved ' . count($calendars) . ' calendars');
            
            return $calendars;
            
        } catch (Exception $e) {
            Azure_Logger::error('Calendar API: Exception getting calendars - ' . $e->getMessage());
            return array();
        }
    }
    
    /**
     * Alias for get_calendars with user_email
     * Makes it easier to read: get_user_calendars($email) vs get_calendars($email)
     */
    public function get_user_calendars($user_email, $force_refresh = false) {
        return $this->get_calendars($user_email, $force_refresh);
    }
    
    /**
     * Get calendars from a mailbox using delegated access
     * 
     * @param string $authenticated_user_email The user who authenticated (has the token)
     * @param string $mailbox_email The mailbox to access (shared mailbox)
     * @param bool $force_refresh Force refresh cache
     * @return array Array of calendars
     */
    public function get_mailbox_calendars($authenticated_user_email, $mailbox_email, $force_refresh = false) {
        if (!$this->auth) {
            return array();
        }
        
        // Use different cache key for different mailboxes
        $cache_key = 'azure_calendar_mailbox_' . md5($authenticated_user_email . '_' . $mailbox_email);
        
        if (!$force_refresh) {
            $cached_data = $this->get_cached_data($cache_key);
            if ($cached_data !== false) {
                return $this->stamp_mailbox_on_calendars($cached_data, $mailbox_email);
            }
        }
        
        $access_token = $this->shared_token();
        if (!$access_token) {
            return array();
        }
        
        try {
            // Use the MAILBOX's endpoint with the USER's token
            $api_url = "https://graph.microsoft.com/v1.0/users/{$mailbox_email}/calendars";
            Azure_Logger::debug("Calendar API: Fetching calendars for mailbox '{$mailbox_email}' using token from '{$authenticated_user_email}'");
            
            $response = wp_remote_get($api_url, array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ),
                'timeout' => 30
            ));
            
            if (is_wp_error($response)) {
                Azure_Logger::error('Calendar API: Failed to get mailbox calendars - ' . $response->get_error_message());
                return array();
            }
            
            $response_code = wp_remote_retrieve_response_code($response);
            $response_body = wp_remote_retrieve_body($response);
            
            if ($response_code !== 200) {
                Azure_Logger::error('Calendar API: Mailbox calendar request failed with status ' . $response_code . ': ' . $response_body);
                return array();
            }
            
            $data = json_decode($response_body, true);
            $calendars = $this->stamp_mailbox_on_calendars($data['value'] ?? array(), $mailbox_email);
            
            // Cache the results
            $this->cache_data($cache_key, $calendars, $this->cache_duration);
            
            Azure_Logger::info("Calendar API: Retrieved " . count($calendars) . " calendars from mailbox '{$mailbox_email}'");
            
            return $calendars;
            
        } catch (Exception $e) {
            Azure_Logger::error('Calendar API: Exception getting mailbox calendars - ' . $e->getMessage());
            return array();
        }
    }

    /**
     * @param mixed  $calendars
     * @param string $mailbox_email
     * @return array
     */
    private function stamp_mailbox_on_calendars($calendars, $mailbox_email) {
        if (!is_array($calendars)) {
            return array();
        }
        foreach ($calendars as &$calendar) {
            if (is_array($calendar)) {
                $calendar['mailbox_email'] = $mailbox_email;
            }
        }
        unset($calendar);
        return $calendars;
    }

    /**
     * Discover calendars from every configured shared mailbox.
     *
     * @param string   $authenticated_user_email
     * @param string[] $mailbox_emails
     * @param bool     $force_refresh
     * @return array
     */
    public function get_all_mailbox_calendars($authenticated_user_email, $mailbox_emails, $force_refresh = false) {
        $mailbox_emails = class_exists('Azure_Calendar_Connections')
            ? Azure_Calendar_Connections::normalize_mailboxes($mailbox_emails)
            : (array) $mailbox_emails;
        $all = array();
        foreach ($mailbox_emails as $mailbox_email) {
            $calendars = $this->get_mailbox_calendars($authenticated_user_email, $mailbox_email, $force_refresh);
            if (!is_array($calendars)) {
                continue;
            }
            foreach ($calendars as $calendar) {
                $all[] = $calendar;
            }
        }
        return $all;
    }
    
    /**
     * Get calendar events
     * @param string $calendar_id The calendar ID to fetch events from
     * @param string $start_date Start date for events (ISO format)
     * @param string $end_date End date for events (ISO format)
     * @param int $max_events Maximum number of events to fetch
     * @param bool $force_refresh Force refresh from API (skip cache)
     * @param string $user_email The authenticated user's email (to get token)
     * @param string $mailbox_email Optional shared mailbox email (if different from user)
     */
    public function get_calendar_events($calendar_id, $start_date = null, $end_date = null, $max_events = null, $force_refresh = false, $user_email = null, $mailbox_email = null) {
        $this->last_fetch_error = null;
        $this->last_fetch_truncated = false;

        if (!$this->auth) {
            $this->last_fetch_error = 'No calendar auth available';
            return array();
        }
        
        // Default date range: next 30 days
        if (!$start_date) {
            $start_date = date('Y-m-d\TH:i:s\Z');
        }
        if (!$end_date) {
            $end_date = date('Y-m-d\TH:i:s\Z', strtotime('+30 days'));
        }
        
        $max_events = (int) ($max_events ?: Azure_Settings::get_setting('calendar_max_events_per_calendar', 100));
        if ($max_events < 1) {
            $max_events = 100;
        }
        
        // Include mailbox in cache key if provided
        $cache_key = 'azure_calendar_events_' . md5($calendar_id . $start_date . $end_date . $max_events . ($mailbox_email ?? ''));
        
        if (!$force_refresh) {
            $cached_data = $this->get_cached_data($cache_key);
            if ($cached_data !== false) {
                return $cached_data;
            }
        }
        
        $access_token = $this->shared_token();
        if (!$access_token) {
            $this->last_fetch_error = 'No access token: ' . $this->last_token_error;
            return array();
        }
        
        try {
            // Build the API URL with query parameters. v3.125 added
            // isOnlineMeeting/onlineMeeting so the sync engine can
            // write joinUrl into the dedicated meta key — fixes the
            // case where a Teams-scheduled event's body doesn't
            // contain a scrape-able Join link and the per-event
            // Join button silently disappears.
            $query_params = array(
                'startDateTime' => $start_date,
                'endDateTime'   => $end_date,
                '$top'          => min($max_events, self::EVENTS_PAGE_SIZE),
                '$orderby'      => 'start/dateTime',
                '$select'       => 'id,subject,start,end,location,attendees,body,isAllDay,showAs,sensitivity,categories,isCancelled,isOnlineMeeting,onlineMeeting,onlineMeetingUrl,onlineMeetingProvider,webLink,seriesMasterId,type,iCalUId,originalStart',
            );
            
            // Use /users/{mailbox}/calendars/ for shared mailbox, otherwise /me/calendars/
            if ($mailbox_email) {
                $api_url = "https://graph.microsoft.com/v1.0/users/{$mailbox_email}/calendars/{$calendar_id}/calendarView?" . http_build_query($query_params);
                Azure_Logger::info("Calendar API: Fetching events from mailbox '{$mailbox_email}' calendar '{$calendar_id}' using token from '{$user_email}'", 'Calendar');
            } else {
                $api_url = "https://graph.microsoft.com/v1.0/me/calendars/{$calendar_id}/calendarView?" . http_build_query($query_params);
                Azure_Logger::info("Calendar API: Fetching events from /me/calendars/{$calendar_id} (no mailbox specified)", 'Calendar');
            }
            
            Azure_Logger::debug("Calendar API: Full URL: " . substr($api_url, 0, 200) . "...", 'Calendar');
            
            // Ask Graph for wall-clock times in the site timezone so the
            // dateTime + timeZone pair is an unambiguous instant. The plugin
            // used to default this to America/New_York, which turned a
            // 11 AM Pacific Outlook event into 6 PM on a UTC WordPress site.
            $settings = Azure_Settings::get_all_settings();
            $preferred_timezone = azure_wp_timezone_string();
            if (!empty($settings['calendar_timezone_' . $calendar_id])) {
                $preferred_timezone = $settings['calendar_timezone_' . $calendar_id];
            }
            
            // Convert IANA timezone to Windows format for Graph API if needed
            $outlook_timezone = $this->convert_iana_to_windows_timezone($preferred_timezone);
            
            Azure_Logger::debug("Calendar API: Using timezone preference: {$outlook_timezone} (from: {$preferred_timezone})", 'Calendar');
            
            $headers = array(
                'Authorization' => 'Bearer ' . $access_token,
                'Content-Type' => 'application/json',
                'Prefer' => 'outlook.timezone="' . $outlook_timezone . '"'
            );
            $error_context = ($mailbox_email ? "mailbox '{$mailbox_email}'" : "user's own calendars") . ", calendar ID '{$calendar_id}'";

            // Follow @odata.nextLink so a calendar with more events than one
            // page holds is read in full. A failure on any page fails the
            // whole fetch: a partial list would look like deletions to the
            // sync engine's prune step.
            $events    = array();
            $expected_count = null;
            $page_url  = $api_url;
            $page      = 0;
            $max_pages = max(1, (int) self::filter('azure_calendar_graph_max_pages', 20));
            while ($page_url !== '') {
                $page++;
                $data = $this->fetch_events_page($page_url, $headers, $page, $error_context);
                if ($data === null) {
                    return array();
                }
                if (array_key_exists('@odata.count', $data)) {
                    $count = $data['@odata.count'];
                    if (!is_int($count) || $count < 0 || ($expected_count !== null && $expected_count !== $count)) {
                        $this->last_fetch_error = 'Graph returned an inconsistent calendar count';
                        return array();
                    }
                    $expected_count = $count;
                }
                foreach ($data['value'] as $raw_event) {
                    if (isset($events[$raw_event['id']])) {
                        $this->last_fetch_error = 'Graph returned a duplicate calendar event; snapshot incomplete';
                        return array();
                    }
                    $events[$raw_event['id']] = $raw_event;
                }
                $next = (isset($data['@odata.nextLink']) && is_string($data['@odata.nextLink'])) ? $data['@odata.nextLink'] : '';
                if ($next === '') {
                    break;
                }
                if (count($events) >= $max_events || $page >= $max_pages) {
                    $this->last_fetch_truncated = true;
                    Azure_Logger::warning("Calendar API: Stopped after {$page} page(s) and " . count($events) . " events for {$error_context}; Graph has more (limit {$max_events} events / {$max_pages} pages)", 'Calendar');
                    break;
                }
                $page_url = $next;
            }
            if (!$this->last_fetch_truncated && $expected_count !== null && count($events) !== $expected_count) {
                $this->last_fetch_error = 'Graph returned an incomplete calendar';
                return array();
            }
            if (count($events) > $max_events) {
                $events = array_slice($events, 0, $max_events);
                $this->last_fetch_truncated = true;
            }
            
            Azure_Logger::info("Calendar API: Raw events count from Graph API: " . count($events) . " ({$page} page(s))", 'Calendar');
            
            // Process events for easier frontend consumption
            $processed_events = $this->process_events($events);
            
            Azure_Logger::info("Calendar API: Processed events count: " . count($processed_events), 'Calendar');
            
            // The cache stores rows, not the completeness flag.
            if (!$this->last_fetch_truncated) {
                $this->cache_data($cache_key, $processed_events, $this->cache_duration);
            }
            
            $mailbox_context = $mailbox_email ? " (mailbox: {$mailbox_email})" : '';
            Azure_Logger::info('Calendar API: Retrieved ' . count($processed_events) . ' events for calendar ' . $calendar_id . $mailbox_context);
            
            return $processed_events;
            
        } catch (Exception $e) {
            Azure_Logger::error('Calendar API: Exception getting events - ' . $e->getMessage());
            $this->last_fetch_error = $e->getMessage();
            return array();
        }
    }

    /** @var string|null Why shared_token() last failed. */
    private $last_token_error = null;

    /**
     * Access token for every calendar call (sync, calendar discovery, embed,
     * the legacy event AJAX): the one shared Microsoft sign-in an
     * administrator connects on Calendar → Series, delegated by default or
     * app-only when that mode is chosen. The older per-user Calendar Config
     * sign-in is no longer used for calendar reads.
     *
     * @return string|false
     */
    private function shared_token() {
        $this->last_token_error = null;
        $provider = $this->token_provider;
        if ($provider === null) {
            self::load_shared_signin();
            $provider = class_exists('Azure_Calendar_Series_Auth') ? array('Azure_Calendar_Series_Auth', 'graph_token') : null;
        }
        $token = $provider ? call_user_func($provider) : new WP_Error('no_signin', 'The shared Microsoft sign-in is not available.');
        if (is_wp_error($token) || !is_string($token) || $token === '') {
            $this->last_token_error = is_wp_error($token) ? $token->get_error_message() : 'No token returned.';
            Azure_Logger::error('Calendar API: no Microsoft token - ' . $this->last_token_error, 'Calendar');
            return false;
        }
        return $token;
    }

    /**
     * The shared sign-in classes load with the admin side of the calendar
     * module; front-end embeds need them too.
     */
    private static function load_shared_signin() {
        foreach (array('class-token-crypto.php', 'class-calendar-auth.php', 'class-calendar-series-auth.php') as $file) {
            if (file_exists(__DIR__ . '/' . $file)) {
                require_once __DIR__ . '/' . $file;
            }
        }
    }

    /**
     * Why the last calendar call had no token, if it failed.
     *
     * @return string|null
     */
    public function get_last_token_error() {
        return $this->last_token_error;
    }

    /**
     * Why the last get_calendar_events() call came back empty, if it failed.
     *
     * An empty result is ambiguous — it means either "this calendar genuinely
     * has no events in the window" or "the request failed". Callers that act
     * destructively on absence (the sync engine prunes local events Outlook no
     * longer lists) must be able to tell the two apart, or a transient 401/429
     * looks exactly like the calendar being emptied.
     *
     * @return string|null Null when the last fetch succeeded.
     */
    public function get_last_fetch_error() {
        return $this->last_fetch_error;
    }

    /**
     * Whether the last get_calendar_events() call hit its event or page
     * limit while Graph still had more pages. The events returned are real,
     * but anything missing from them may simply not have been read.
     *
     * @return bool
     */
    public function is_last_fetch_truncated() {
        return $this->last_fetch_truncated;
    }

    /**
     * GET one calendarView page. Transport errors, HTTP 429 and 5xx, and
     * unreadable bodies are retried once after a short backoff. On failure
     * sets last_fetch_error and returns null.
     *
     * @param string $url
     * @param array  $headers
     * @param int    $page          1-based page number, for messages.
     * @param string $error_context Mailbox and calendar, for the log.
     * @return array|null Decoded body with a `value` list, or null.
     */
    private function fetch_events_page($url, array $headers, $page, $error_context) {
        $attempts = 1 + max(0, (int) self::filter('azure_calendar_graph_retries', 1));
        $timeout  = max(5, (int) self::filter('azure_calendar_graph_timeout', 45));
        $where    = $page > 1 ? " on page {$page}" : '';

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $retry_after = 0;
            $response = wp_remote_get($url, array(
                'headers' => $headers,
                'timeout' => $timeout,
            ));

            if (is_wp_error($response)) {
                $error = 'Graph request failed' . $where . ': ' . $response->get_error_message();
                $retryable = true;
            } else {
                $code = (int) wp_remote_retrieve_response_code($response);
                $body = (string) wp_remote_retrieve_body($response);
                Azure_Logger::debug("Calendar API: Events response code: {$code}{$where}", 'Calendar');

                if ($code === 200) {
                    // Associative decoding alone turns both {} and [] into an
                    // empty array. Only the latter can be an empty calendar.
                    if (self::valid_events_page(json_decode($body))) {
                        return json_decode($body, true);
                    }
                    $error = 'Graph returned an unreadable events response' . $where . ' (HTTP ' . $code . ', ' . strlen($body) . ' bytes)';
                    $retryable = true;
                } else {
                    $error = 'Graph returned HTTP ' . $code . $where;
                    $retryable = ($code === 429 || $code >= 500);
                    $retry_after = (int) wp_remote_retrieve_header($response, 'retry-after');
                    Azure_Logger::error("Calendar API: Events request failed for {$error_context}{$where} - Status {$code}: " . substr($body, 0, 1000));
                    if ($code === 404) {
                        Azure_Logger::error("Calendar API: 404 error typically means the calendar ID doesn't exist in the target mailbox. You may need to delete and re-create calendar mappings after changing mailbox settings.");
                    }
                }
            }

            if (!$retryable || $attempt >= $attempts) {
                Azure_Logger::error("Calendar API: Failed to get events for {$error_context} - {$error}" . ($attempt > 1 ? " (after {$attempt} attempts)" : ''));
                $this->last_fetch_error = $error;
                return null;
            }

            $delay = $retry_after > 0 ? $retry_after : 2 * $attempt;
            $delay = (int) self::filter('azure_calendar_graph_retry_delay', min($delay, 10), $attempt);
            Azure_Logger::warning("Calendar API: {$error} for {$error_context}; retrying in {$delay}s", 'Calendar');
            if ($delay > 0) {
                sleep($delay);
            }
        }

        return null;
    }

    private static function valid_events_page($page) {
        if (!is_object($page) || property_exists($page, 'error') || !is_array($page->value ?? null)) {
            return false;
        }
        if (property_exists($page, '@odata.nextLink')) {
            $next = $page->{'@odata.nextLink'};
            if (!is_string($next) || !filter_var($next, FILTER_VALIDATE_URL)
                || strpos($next, 'https://graph.microsoft.com/v1.0/') !== 0) {
                return false;
            }
        }
        foreach ($page->value as $row) {
            if (!is_object($row) || !is_string($row->id ?? null) || empty($row->id) || preg_match('/\s/', $row->id)) {
                return false;
            }
            if (isset($row->isCancelled) && !is_bool($row->isCancelled)) {
                return false;
            }
            if (!empty($row->isCancelled)) {
                continue;
            }
            foreach (array('start', 'end') as $field) {
                $date = $row->{$field}->dateTime ?? null;
                if (!is_string($date) || trim($date) === '' || strtotime($date) === false) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * apply_filters() when WordPress is loaded.
     *
     * @param string $hook
     * @param mixed  $value
     * @param mixed  ...$args
     * @return mixed
     */
    private static function filter($hook, $value, ...$args) {
        return function_exists('apply_filters') ? apply_filters($hook, $value, ...$args) : $value;
    }

    /**
     * Create a new event
     */
    public function create_event($calendar_id, $event_data) {
        if (!$this->auth) {
            return false;
        }
        
        $access_token = $this->shared_token();
        
        if (!$access_token) {
            Azure_Logger::error('Calendar API: No access token available for creating event');
            return false;
        }
        
        try {
            $api_url = "https://graph.microsoft.com/v1.0/me/calendars/{$calendar_id}/events";
            
            $response = wp_remote_post($api_url, array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ),
                'body' => json_encode($event_data),
                'timeout' => 30
            ));
            
            if (is_wp_error($response)) {
                Azure_Logger::error('Calendar API: Failed to create event - ' . $response->get_error_message());
                return false;
            }
            
            $response_code = wp_remote_retrieve_response_code($response);
            $response_body = wp_remote_retrieve_body($response);
            
            if ($response_code === 201) {
                $created_event = json_decode($response_body, true);
                Azure_Logger::info('Calendar API: Event created successfully with ID: ' . $created_event['id']);
                
                // Clear calendar events cache
                $this->clear_events_cache($calendar_id);
                
                return $created_event;
            } else {
                Azure_Logger::error('Calendar API: Event creation failed with status ' . $response_code . ': ' . $response_body);
                return false;
            }
            
        } catch (Exception $e) {
            Azure_Logger::error('Calendar API: Exception creating event - ' . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Update an existing event
     */
    public function update_event($calendar_id, $event_id, $event_data) {
        if (!$this->auth) {
            return false;
        }
        
        $access_token = $this->shared_token();
        
        if (!$access_token) {
            Azure_Logger::error('Calendar API: No access token available for updating event');
            return false;
        }
        
        try {
            $api_url = "https://graph.microsoft.com/v1.0/me/calendars/{$calendar_id}/events/{$event_id}";
            
            $response = wp_remote_request($api_url, array(
                'method' => 'PATCH',
                'headers' => array(
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type' => 'application/json'
                ),
                'body' => json_encode($event_data),
                'timeout' => 30
            ));
            
            if (is_wp_error($response)) {
                Azure_Logger::error('Calendar API: Failed to update event - ' . $response->get_error_message());
                return false;
            }
            
            $response_code = wp_remote_retrieve_response_code($response);
            $response_body = wp_remote_retrieve_body($response);
            
            if ($response_code === 200) {
                $updated_event = json_decode($response_body, true);
                Azure_Logger::info('Calendar API: Event updated successfully: ' . $event_id);
                
                // Clear calendar events cache
                $this->clear_events_cache($calendar_id);
                
                return $updated_event;
            } else {
                Azure_Logger::error('Calendar API: Event update failed with status ' . $response_code . ': ' . $response_body);
                return false;
            }
            
        } catch (Exception $e) {
            Azure_Logger::error('Calendar API: Exception updating event - ' . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Delete an event
     */
    public function delete_event($calendar_id, $event_id) {
        if (!$this->auth) {
            return false;
        }
        
        $access_token = $this->shared_token();
        
        if (!$access_token) {
            Azure_Logger::error('Calendar API: No access token available for deleting event');
            return false;
        }
        
        try {
            $api_url = "https://graph.microsoft.com/v1.0/me/calendars/{$calendar_id}/events/{$event_id}";
            
            $response = wp_remote_request($api_url, array(
                'method' => 'DELETE',
                'headers' => array(
                    'Authorization' => 'Bearer ' . $access_token
                ),
                'timeout' => 30
            ));
            
            if (is_wp_error($response)) {
                Azure_Logger::error('Calendar API: Failed to delete event - ' . $response->get_error_message());
                return false;
            }
            
            $response_code = wp_remote_retrieve_response_code($response);
            
            if ($response_code === 204) {
                Azure_Logger::info('Calendar API: Event deleted successfully: ' . $event_id);
                
                // Clear calendar events cache
                $this->clear_events_cache($calendar_id);
                
                return true;
            } else {
                $response_body = wp_remote_retrieve_body($response);
                Azure_Logger::error('Calendar API: Event deletion failed with status ' . $response_code . ': ' . $response_body);
                return false;
            }
            
        } catch (Exception $e) {
            Azure_Logger::error('Calendar API: Exception deleting event - ' . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Whether a raw Graph event is cancelled.
     *
     * calendarView keeps returning occurrences after Outlook "Delete
     * series" / Cancel — they come back with isCancelled=true instead
     * of disappearing. Importing those re-publishes trashed pta_event
     * posts and keeps them on the embed. Treat only real booleans /
     * "true" as cancelled; Graph's string "false" must stay importable.
     */
    public static function is_cancelled_graph_event($event) {
        if (!is_array($event) || !array_key_exists('isCancelled', $event)) {
            return false;
        }
        $flag = $event['isCancelled'];
        return $flag === true || $flag === 1 || $flag === '1' || $flag === 'true';
    }

    /**
     * Process events for frontend consumption
     */
    public function process_events($events) {
        $processed = array();

        foreach ($events as $event) {
            if (self::is_cancelled_graph_event($event)) {
                continue;
            }
            // Extract online-meeting fields. Graph returns these only
            // when isOnlineMeeting is true; we still expose the keys
            // so downstream callers can `?? ''` cleanly. Provider can
            // be: 'teamsForBusiness' | 'skypeForBusiness' |
            // 'skypeForConsumer' | 'unknown'.
            $is_online       = !empty($event['isOnlineMeeting']);
            $online_obj      = isset($event['onlineMeeting']) && is_array($event['onlineMeeting']) ? $event['onlineMeeting'] : array();
            $join_url        = $online_obj['joinUrl'] ?? ($event['onlineMeetingUrl'] ?? '');
            $online_provider = $event['onlineMeetingProvider'] ?? '';

            $processed[] = array(
                'id'              => $event['id'] ?? '',
                'title'           => $event['subject'] ?? '',
                'start'           => $this->format_datetime($event['start'] ?? array()),
                'end'             => $this->format_datetime($event['end'] ?? array()),
                'allDay'          => $event['isAllDay'] ?? false,
                'location'        => $this->format_location($event['location'] ?? array()),
                'description'     => $this->format_body($event['body'] ?? array()),
                'attendees'       => $this->format_attendees($event['attendees'] ?? array()),
                'categories'      => $event['categories'] ?? array(),
                'showAs'          => $event['showAs'] ?? 'busy',
                'sensitivity'     => $event['sensitivity'] ?? 'normal',
                'isOnlineMeeting' => $is_online,
                'joinUrl'         => is_string($join_url) ? $join_url : '',
                'onlineProvider'  => is_string($online_provider) ? $online_provider : '',
                'webLink'         => $event['webLink'] ?? '',
                'seriesMasterId'  => $event['seriesMasterId'] ?? '',
                'type'            => $event['type'] ?? '',
                'iCalUId'         => $event['iCalUId'] ?? '',
                'originalStart'   => $event['originalStart'] ?? '',
            );
        }

        return $processed;
    }
    
    /**
     * Format datetime from Graph API response
     * Returns ISO 8601 format with timezone offset for proper FullCalendar handling
     */
    private function format_datetime($datetime_obj) {
        if (empty($datetime_obj['dateTime'])) {
            return '';
        }
        
        $raw = $datetime_obj['dateTime'];
        // Graph emits 7 fractional digits; PHP DateTime accepts at most 6.
        $raw = preg_replace('/\.\d+/', '', $raw);

        $timezone = $datetime_obj['timeZone'] ?? 'UTC';
        $timezone = $this->convert_windows_timezone($timezone);

        try {
            if (preg_match('/Z$|[+-]\d{2}:\d{2}$/', $raw)) {
                $dt = new DateTime($raw);
            } else {
                $dt = new DateTime($raw, new DateTimeZone($timezone));
            }
            return $dt->format('c');
        } catch (Exception $e) {
            Azure_Logger::warning("Calendar: Failed to parse datetime with timezone '{$timezone}': " . $e->getMessage(), 'Calendar');
            try {
                $dt = new DateTime($raw, new DateTimeZone('UTC'));
                return $dt->format('c');
            } catch (Exception $e2) {
                return $raw;
            }
        }
    }
    
    /**
     * Convert Windows timezone names to IANA timezone identifiers
     * Microsoft Graph API returns Windows timezone names, but PHP requires IANA names
     */
    private function convert_windows_timezone($windows_tz) {
        // Common Windows to IANA timezone mappings
        $timezone_map = array(
            // US Timezones
            'Pacific Standard Time' => 'America/Los_Angeles',
            'Pacific Daylight Time' => 'America/Los_Angeles',
            'Mountain Standard Time' => 'America/Denver',
            'Mountain Daylight Time' => 'America/Denver',
            'Central Standard Time' => 'America/Chicago',
            'Central Daylight Time' => 'America/Chicago',
            'Eastern Standard Time' => 'America/New_York',
            'Eastern Daylight Time' => 'America/New_York',
            'Alaska Standard Time' => 'America/Anchorage',
            'Alaska Daylight Time' => 'America/Anchorage',
            'Hawaii-Aleutian Standard Time' => 'Pacific/Honolulu',
            'Hawaiian Standard Time' => 'Pacific/Honolulu',
            
            // Europe
            'GMT Standard Time' => 'Europe/London',
            'British Summer Time' => 'Europe/London',
            'W. Europe Standard Time' => 'Europe/Berlin',
            'Central European Standard Time' => 'Europe/Budapest',
            'Romance Standard Time' => 'Europe/Paris',
            'Central Europe Standard Time' => 'Europe/Prague',
            'E. Europe Standard Time' => 'Europe/Bucharest',
            'FLE Standard Time' => 'Europe/Helsinki',
            'GTB Standard Time' => 'Europe/Athens',
            'Russian Standard Time' => 'Europe/Moscow',
            
            // Asia Pacific
            'China Standard Time' => 'Asia/Shanghai',
            'Tokyo Standard Time' => 'Asia/Tokyo',
            'Korea Standard Time' => 'Asia/Seoul',
            'Singapore Standard Time' => 'Asia/Singapore',
            'India Standard Time' => 'Asia/Kolkata',
            'AUS Eastern Standard Time' => 'Australia/Sydney',
            'AUS Central Standard Time' => 'Australia/Darwin',
            'E. Australia Standard Time' => 'Australia/Brisbane',
            'Cen. Australia Standard Time' => 'Australia/Adelaide',
            'W. Australia Standard Time' => 'Australia/Perth',
            'New Zealand Standard Time' => 'Pacific/Auckland',
            
            // Others
            'UTC' => 'UTC',
            'Coordinated Universal Time' => 'UTC',
            'tzone://Microsoft/Utc' => 'UTC',
        );
        
        // Check if it's already a valid IANA timezone
        try {
            new DateTimeZone($windows_tz);
            return $windows_tz; // It's already valid
        } catch (Exception $e) {
            // Not a valid IANA timezone, try to map it
        }
        
        // Look up in our mapping
        if (isset($timezone_map[$windows_tz])) {
            return $timezone_map[$windows_tz];
        }
        
        // Try case-insensitive lookup
        foreach ($timezone_map as $win_tz => $iana_tz) {
            if (strcasecmp($win_tz, $windows_tz) === 0) {
                return $iana_tz;
            }
        }
        
        // Log unknown timezone and fall back to UTC
        Azure_Logger::warning("Calendar: Unknown timezone '{$windows_tz}', falling back to UTC", 'Calendar');
        return 'UTC';
    }
    
    /**
     * Convert IANA timezone identifiers to Windows timezone names
     * Used when making requests to Microsoft Graph API with Prefer header
     */
    public function convert_iana_to_windows_timezone($iana_tz) {
        // IANA to Windows timezone mappings (reverse of the above)
        $timezone_map = array(
            // US Timezones
            'America/Los_Angeles' => 'Pacific Standard Time',
            'America/Denver' => 'Mountain Standard Time',
            'America/Phoenix' => 'US Mountain Standard Time',
            'America/Chicago' => 'Central Standard Time',
            'America/New_York' => 'Eastern Standard Time',
            'America/Anchorage' => 'Alaskan Standard Time',
            'Pacific/Honolulu' => 'Hawaiian Standard Time',
            
            // Europe
            'Europe/London' => 'GMT Standard Time',
            'Europe/Berlin' => 'W. Europe Standard Time',
            'Europe/Paris' => 'Romance Standard Time',
            'Europe/Budapest' => 'Central European Standard Time',
            'Europe/Prague' => 'Central Europe Standard Time',
            'Europe/Bucharest' => 'E. Europe Standard Time',
            'Europe/Helsinki' => 'FLE Standard Time',
            'Europe/Athens' => 'GTB Standard Time',
            'Europe/Moscow' => 'Russian Standard Time',
            
            // Asia Pacific
            'Asia/Shanghai' => 'China Standard Time',
            'Asia/Hong_Kong' => 'China Standard Time',
            'Asia/Tokyo' => 'Tokyo Standard Time',
            'Asia/Seoul' => 'Korea Standard Time',
            'Asia/Singapore' => 'Singapore Standard Time',
            'Asia/Kolkata' => 'India Standard Time',
            'Australia/Sydney' => 'AUS Eastern Standard Time',
            'Australia/Melbourne' => 'AUS Eastern Standard Time',
            'Australia/Darwin' => 'AUS Central Standard Time',
            'Australia/Brisbane' => 'E. Australia Standard Time',
            'Australia/Adelaide' => 'Cen. Australia Standard Time',
            'Australia/Perth' => 'W. Australia Standard Time',
            'Pacific/Auckland' => 'New Zealand Standard Time',
            
            // Others
            'UTC' => 'UTC',
        );
        
        // Direct lookup
        if (isset($timezone_map[$iana_tz])) {
            return $timezone_map[$iana_tz];
        }
        
        // Try case-insensitive lookup
        foreach ($timezone_map as $iana => $windows) {
            if (strcasecmp($iana, $iana_tz) === 0) {
                return $windows;
            }
        }
        
        // If the timezone is already a Windows name (like from WordPress settings), return it
        // Check if it looks like a Windows timezone name (contains "Standard Time" or "Daylight Time")
        if (strpos($iana_tz, 'Standard Time') !== false || strpos($iana_tz, 'Daylight Time') !== false) {
            return $iana_tz;
        }
        
        // Log and fall back to UTC
        Azure_Logger::debug("Calendar: No Windows timezone mapping for '{$iana_tz}', using UTC", 'Calendar');
        return 'UTC';
    }
    
    /**
     * Format location from Graph API response
     */
    private function format_location($location_obj) {
        if (empty($location_obj)) {
            return '';
        }
        
        return $location_obj['displayName'] ?? '';
    }
    
    /**
     * Format body from Graph API response
     */
    private function format_body($body_obj) {
        if (empty($body_obj['content'])) {
            return '';
        }
        
        $content = $body_obj['content'];
        
        if (($body_obj['contentType'] ?? '') === 'html') {
            $content = self::clean_outlook_html($content);
        }
        
        return $content;
    }

    /**
     * Keep links and basic structure from an Outlook HTML body; drop styling.
     * Stripping every tag used to lose link targets ("Sign up here" with no URL).
     *
     * @param string $html
     * @return string
     */
    public static function clean_outlook_html($html) {
        $html = (string) $html;
        $html = preg_replace('~<(head|style|script|title)\b[^>]*>.*?</\1>~is', '', $html);
        $html = preg_replace('~<!--.*?-->~s', '', $html);
        // Outlook puts each line in its own <div>; keep the breaks once the tags go.
        $html = preg_replace('~</(div|tr|h[1-6])>~i', "\n", $html);
        $html = preg_replace('~<br\s*/?>~i', "\n", $html);

        $html = preg_replace_callback('~href=(["\'])(.*?)\1~is', function ($m) {
            $url = self::unwrap_safelink(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'));
            if (!preg_match('~^(https?:|mailto:|tel:)~i', $url)) {
                return '';
            }
            return 'href="' . esc_attr($url) . '"';
        }, $html);

        $html = wp_kses($html, array(
            'a'      => array('href' => true),
            'p'      => array(),
            'strong' => array(),
            'b'      => array(),
            'em'     => array(),
            'i'      => array(),
            'u'      => array(),
            'ul'     => array(),
            'ol'     => array(),
            'li'     => array(),
        ));

        $html = str_replace(array("\xC2\xA0", '&nbsp;'), ' ', $html);
        $html = preg_replace("~[ \t]+~", ' ', $html);
        $html = preg_replace("~ *\n *~", "\n", $html);
        $html = preg_replace("~\n{3,}~", "\n\n", $html);
        $html = preg_replace('~<p>\s*</p>~i', '', $html);
        $html = trim($html);

        if (function_exists('make_clickable')) {
            $html = make_clickable($html);
        }
        return $html;
    }

    /**
     * Outlook "Safe Links" wrap every URL; link to the real address instead.
     */
    private static function unwrap_safelink($url) {
        $url = trim((string) $url);
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($host !== '' && stripos($host, 'safelinks.protection.outlook.com') !== false) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            if (!empty($q['url']) && preg_match('~^https?://~i', (string) $q['url'])) {
                return (string) $q['url'];
            }
        }
        return $url;
    }
    
    /**
     * Format attendees from Graph API response
     */
    private function format_attendees($attendees) {
        $formatted = array();
        
        foreach ($attendees as $attendee) {
            $formatted[] = array(
                'name' => $attendee['emailAddress']['name'] ?? '',
                'email' => $attendee['emailAddress']['address'] ?? '',
                'response' => $attendee['status']['response'] ?? 'none',
                'type' => $attendee['type'] ?? 'required'
            );
        }
        
        return $formatted;
    }
    
    /**
     * Cache data
     */
    private function cache_data($key, $data, $expiration = 3600) {
        global $wpdb;
        $table = Azure_Database::get_table_name('calendar_cache');
        
        if (!$table) {
            return false;
        }
        
        $expires_at = date('Y-m-d H:i:s', time() + $expiration);
        
        // Delete existing cache entry
        $wpdb->delete($table, array('cache_key' => $key), array('%s'));
        
        // Insert new cache entry
        return $wpdb->insert(
            $table,
            array(
                'cache_key' => $key,
                'calendar_id' => '',
                'event_data' => json_encode($data),
                'expires_at' => $expires_at
            ),
            array('%s', '%s', '%s', '%s')
        );
    }
    
    /**
     * Get cached data
     */
    private function get_cached_data($key) {
        global $wpdb;
        $table = Azure_Database::get_table_name('calendar_cache');
        
        if (!$table) {
            return false;
        }
        
        $cached = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE cache_key = %s AND expires_at > NOW()",
            $key
        ));
        
        if ($cached) {
            return json_decode($cached->event_data, true);
        }
        
        return false;
    }
    
    /**
     * Clear events cache for a calendar
     */
    private function clear_events_cache($calendar_id) {
        global $wpdb;
        $table = Azure_Database::get_table_name('calendar_cache');
        
        if (!$table) {
            return;
        }
        
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE cache_key LIKE %s",
            'azure_calendar_events_' . $calendar_id . '%'
        ));
    }
    
    /**
     * Clear all cached data
     */
    public function clear_all_cache() {
        global $wpdb;
        $table = Azure_Database::get_table_name('calendar_cache');
        
        if (!$table) {
            return false;
        }
        
        return $wpdb->query("DELETE FROM {$table}");
    }
    
    /**
     * AJAX handlers
     */
    public function ajax_get_calendars() {
        if (!current_user_can('manage_options') || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_die('Unauthorized access');
        }
        
        $force_refresh = isset($_POST['force_refresh']) && $_POST['force_refresh'];
        // Signature is get_calendars($user_email, $force_refresh) — passing the
        // flag first made it the user email ("1"), so a forced refresh looked up
        // a token for a nonexistent user instead of refreshing the cache.
        $calendars = $this->get_calendars(null, $force_refresh);
        
        wp_send_json_success($calendars);
    }
    
    public function ajax_get_events() {
        if (!current_user_can('manage_options') || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_die('Unauthorized access');
        }
        
        $calendar_id = sanitize_text_field($_POST['calendar_id'] ?? '');
        $start_date = sanitize_text_field($_POST['start_date'] ?? '');
        $end_date = sanitize_text_field($_POST['end_date'] ?? '');
        $max_events = intval($_POST['max_events'] ?? 0);
        $force_refresh = isset($_POST['force_refresh']) && $_POST['force_refresh'];
        
        if (empty($calendar_id)) {
            wp_send_json_error('Calendar ID is required');
        }
        
        $events = $this->get_calendar_events($calendar_id, $start_date, $end_date, $max_events, $force_refresh);
        
        wp_send_json_success($events);
    }
    
    public function ajax_create_event() {
        if (!current_user_can('manage_options') || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_die('Unauthorized access');
        }
        
        $calendar_id = sanitize_text_field($_POST['calendar_id'] ?? '');
        $event_data = $_POST['event_data'] ?? array();
        
        if (empty($calendar_id) || empty($event_data)) {
            wp_send_json_error('Calendar ID and event data are required');
        }
        
        $result = $this->create_event($calendar_id, $event_data);
        
        if ($result) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error('Failed to create event');
        }
    }
    
    public function ajax_update_event() {
        if (!current_user_can('manage_options') || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_die('Unauthorized access');
        }
        
        $calendar_id = sanitize_text_field($_POST['calendar_id'] ?? '');
        $event_id = sanitize_text_field($_POST['event_id'] ?? '');
        $event_data = $_POST['event_data'] ?? array();
        
        if (empty($calendar_id) || empty($event_id) || empty($event_data)) {
            wp_send_json_error('Calendar ID, event ID and event data are required');
        }
        
        $result = $this->update_event($calendar_id, $event_id, $event_data);
        
        if ($result) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error('Failed to update event');
        }
    }
    
    public function ajax_delete_event() {
        if (!current_user_can('manage_options') || !wp_verify_nonce($_POST['nonce'], 'azure_plugin_nonce')) {
            wp_die('Unauthorized access');
        }
        
        $calendar_id = sanitize_text_field($_POST['calendar_id'] ?? '');
        $event_id = sanitize_text_field($_POST['event_id'] ?? '');
        
        if (empty($calendar_id) || empty($event_id)) {
            wp_send_json_error('Calendar ID and event ID are required');
        }
        
        $result = $this->delete_event($calendar_id, $event_id);
        
        if ($result) {
            wp_send_json_success('Event deleted successfully');
        } else {
            wp_send_json_error('Failed to delete event');
        }
    }
}
