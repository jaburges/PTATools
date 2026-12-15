<?php
/**
 * School district calendar feed (ICS) for suggesting series exclusions.
 *
 * An administrator sets the district calendar's ICS URL under Calendar → Settings → Sync & mappings.
 * It is blank by default and nothing district-specific is built in: every
 * site points at its own district. The feed is fetched server-side with
 * wp_safe_remote_get (no private or loopback hosts), with a short timeout and
 * a size cap, parsed once and cached. A failing feed never breaks the series
 * preview: it reports status "error" and the preview shows a warning.
 *
 * Only all-day and multi-day events are offered as skip dates; timed events
 * (board meetings, concerts) are not. Repeating events (RRULE) are skipped.
 *
 * @package AzurePlugin
 * @since   3.147.221
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_Calendar_District_Feed {

    const SETTING        = 'calendar_district_calendar_url';
    const CACHE_PREFIX   = 'azure_district_ics_';
    const CACHE_TTL      = 21600;
    const FAILURE_TTL    = 900;
    const TIMEOUT        = 10;
    const MAX_BYTES      = 2097152;
    const MAX_EVENTS     = 5000;

    /** Words that usually mean there is no school that day. */
    const NO_SCHOOL_PATTERN = '/\b(no school|no classes|school (is )?closed|closure|holiday|break|recess|vacation|non[- ]?student|teacher (work|prep|planning)|professional (development|learning)|staff development|conferences?|day off|observed|snow day)\b/i';

    /**
     * Normalize an admin-entered URL: http(s) only (webcal:// becomes
     * https://), with a host. Blank clears the setting.
     *
     * @return string|WP_Error '' for blank.
     */
    public static function sanitize_url($raw) {
        $url = trim((string) $raw);
        if ($url === '') {
            return '';
        }
        if (stripos($url, 'webcal://') === 0) {
            $url = 'https://' . substr($url, 9);
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, array('http', 'https'), true) || empty($parts['host']) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return new WP_Error('district_url_invalid', 'Enter the district calendar as an http:// or https:// address (webcal:// links are accepted too).');
        }
        return esc_url_raw($url, array('http', 'https'));
    }

    public static function url() {
        return class_exists('Azure_Settings') ? (string) Azure_Settings::get_setting(self::SETTING, '') : '';
    }

    /**
     * @return true|WP_Error
     */
    public static function set_url($raw) {
        $url = self::sanitize_url($raw);
        if (is_wp_error($url)) {
            return $url;
        }
        $old = self::url();
        Azure_Settings::update_setting(self::SETTING, $url);
        if ($old !== '') {
            delete_transient(self::cache_key($old));
        }
        if ($url !== '') {
            delete_transient(self::cache_key($url));
        }
        return true;
    }

    private static function cache_key($url) {
        return self::CACHE_PREFIX . md5((string) $url);
    }

    /**
     * Every all-day/multi-day event in the feed (cached).
     *
     * @return array{status:string,message:string,events:array<int,array{start:string,end:string,summary:string,likely_no_school:bool}>,skipped_repeating:int}
     */
    public static function events() {
        $url = self::url();
        if ($url === '') {
            return array('status' => 'not_configured', 'message' => 'No district calendar URL is set (Calendar → Settings → Sync & mappings).', 'events' => array(), 'skipped_repeating' => 0);
        }
        $key = self::cache_key($url);
        $cached = get_transient($key);
        if (is_array($cached) && isset($cached['status'])) {
            return $cached;
        }

        $fetch = function_exists('wp_safe_remote_get') ? 'wp_safe_remote_get' : 'wp_remote_get';
        $response = $fetch($url, array(
            'timeout'             => self::TIMEOUT,
            'redirection'         => 3,
            'limit_response_size' => self::MAX_BYTES,
            'headers'             => array('Accept' => 'text/calendar, text/plain;q=0.8, */*;q=0.5'),
        ));
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (is_wp_error($response)) {
            $result = self::failure("Could not read the district calendar from {$host}: " . $response->get_error_message());
        } elseif ((int) wp_remote_retrieve_response_code($response) !== 200) {
            $result = self::failure("The district calendar at {$host} returned HTTP " . (int) wp_remote_retrieve_response_code($response) . '.');
        } else {
            $body = (string) wp_remote_retrieve_body($response);
            if (stripos($body, 'BEGIN:VCALENDAR') === false) {
                $result = self::failure("The district calendar at {$host} is not an ICS (iCalendar) feed.");
            } else {
                $parsed = self::parse_ics($body);
                $result = array('status' => 'ok', 'message' => '', 'events' => $parsed['events'], 'skipped_repeating' => $parsed['skipped_repeating']);
            }
        }
        set_transient($key, $result, $result['status'] === 'ok' ? self::CACHE_TTL : self::FAILURE_TTL);
        if ($result['status'] !== 'ok') {
            Azure_Logger::warning('Calendar: district calendar feed unavailable - ' . $result['message'], 'Calendar');
        }
        return $result;
    }

    private static function failure($message) {
        return array('status' => 'error', 'message' => $message, 'events' => array(), 'skipped_repeating' => 0);
    }

    /**
     * Parse VEVENTs. All-day (VALUE=DATE) and multi-day events become
     * inclusive date ranges; timed single-day events and cancelled events
     * are dropped; repeating events are counted and skipped.
     *
     * @return array{events:array,skipped_repeating:int}
     */
    public static function parse_ics($text) {
        $text = str_replace(array("\r\n", "\r"), "\n", (string) $text);
        $text = preg_replace("/\n[ \t]/", '', $text);
        $events = array();
        $skipped = 0;
        $current = null;
        foreach (explode("\n", $text) as $line) {
            if ($line === 'BEGIN:VEVENT') {
                $current = array();
                continue;
            }
            if ($line === 'END:VEVENT') {
                if ($current !== null) {
                    $event = self::event_from_props($current);
                    if ($event === 'repeating') {
                        $skipped++;
                    } elseif (is_array($event)) {
                        $events[] = $event;
                    }
                }
                $current = null;
                if (count($events) >= self::MAX_EVENTS) {
                    break;
                }
                continue;
            }
            if ($current === null || strpos($line, ':') === false) {
                continue;
            }
            list($name_params, $value) = explode(':', $line, 2);
            $bits = explode(';', $name_params);
            $name = strtoupper(array_shift($bits));
            $params = array();
            foreach ($bits as $bit) {
                if (strpos($bit, '=') !== false) {
                    list($k, $v) = explode('=', $bit, 2);
                    $params[strtoupper($k)] = trim($v, '"');
                }
            }
            if (!isset($current[$name])) {
                $current[$name] = array('value' => $value, 'params' => $params);
            }
        }
        usort($events, function ($a, $b) {
            return strcmp($a['start'], $b['start']);
        });
        return array('events' => $events, 'skipped_repeating' => $skipped);
    }

    /**
     * @return array|string|null Event, 'repeating', or null to drop.
     */
    private static function event_from_props(array $p) {
        if (empty($p['DTSTART'])) {
            return null;
        }
        if (strtoupper((string) ($p['STATUS']['value'] ?? '')) === 'CANCELLED') {
            return null;
        }
        if (!empty($p['RRULE'])) {
            return 'repeating';
        }
        $start = self::ics_date($p['DTSTART']);
        if ($start === null) {
            return null;
        }
        $end = !empty($p['DTEND']) ? self::ics_date($p['DTEND']) : null;
        if ($start['all_day']) {
            // DTEND is exclusive for all-day events.
            $last = $end ? gmdate('Y-m-d', strtotime($end['date'] . ' 12:00:00 UTC') - DAY_IN_SECONDS) : $start['date'];
            if ($last < $start['date']) {
                $last = $start['date'];
            }
        } else {
            $last = $end ? $end['date'] : $start['date'];
            if ($end && !$end['all_day'] && $end['time'] === '000000' && $last > $start['date']) {
                $last = gmdate('Y-m-d', strtotime($last . ' 12:00:00 UTC') - DAY_IN_SECONDS);
            }
            if ($last === $start['date']) {
                return null;
            }
        }
        $summary = self::unescape((string) ($p['SUMMARY']['value'] ?? ''));
        return array(
            'start'            => $start['date'],
            'end'              => $last,
            'summary'          => $summary !== '' ? $summary : 'District calendar event',
            'likely_no_school' => (bool) preg_match(self::NO_SCHOOL_PATTERN, $summary),
        );
    }

    /**
     * @return array{date:string,time:string,all_day:bool}|null
     */
    private static function ics_date(array $prop) {
        $value = trim((string) $prop['value']);
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $m)) {
            return array('date' => "{$m[1]}-{$m[2]}-{$m[3]}", 'time' => '', 'all_day' => true);
        }
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z?)$/', $value, $m)) {
            return null;
        }
        $date = "{$m[1]}-{$m[2]}-{$m[3]}";
        if ($m[7] === 'Z') {
            try {
                $dt = new DateTime("{$date} {$m[4]}:{$m[5]}:{$m[6]}", new DateTimeZone('UTC'));
                $dt->setTimezone(new DateTimeZone(function_exists('azure_wp_timezone_string') ? (azure_wp_timezone_string() ?: 'UTC') : 'UTC'));
                return array('date' => $dt->format('Y-m-d'), 'time' => $dt->format('His'), 'all_day' => false);
            } catch (\Throwable $e) {
                return null;
            }
        }
        return array('date' => $date, 'time' => $m[4] . $m[5] . $m[6], 'all_day' => false);
    }

    private static function unescape($text) {
        $text = str_replace(array('\\n', '\\N', '\\,', '\\;', '\\\\'), array(' ', ' ', ',', ';', '\\'), $text);
        return trim(preg_replace('/\s+/', ' ', strip_tags($text)));
    }
}
