<?php
/**
 * WordPress-first recurring event series.
 *
 * Admins define a weekly or monthly series here; the plugin writes it into
 * the target mailbox calendar with Microsoft Graph (organizer-owned, no
 * invitation), deletes excluded dates as occurrences, and writes each
 * occurrence to a pta_event post with the same meta a pull sync would, so
 * pull syncs match them instead of duplicating them.
 *
 * Conflict rules (full text in docs/calendar-recurring-series.md):
 *   - Series-level fields are owned by the plugin. Outlook-side series edits
 *     are recorded as drift and shown on the Series tab; nothing overwrites
 *     them until an admin pushes the plugin version or accepts Outlook's.
 *   - Single-date changes made in Outlook (moved or edited occurrences,
 *     deleted occurrences) win for that date. A plugin edit that would make
 *     Exchange discard them asks for confirmation first.
 *   - Removing dates that have volunteer sign-ups asks for confirmation.
 *
 * @package AzurePlugin
 * @since   3.147.220
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_Calendar_Series_Manager {

    const DEFAULT_TIMEZONE = 'America/Los_Angeles';

    const PATTERNS = array('weekly', 'absoluteMonthly', 'relativeMonthly');

    const DAYS = array('sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday');

    const WEEK_INDEXES = array('first', 'second', 'third', 'fourth', 'last');

    /** Longest series the plugin will write, in days. */
    const MAX_SPAN_DAYS = 731;

    /** Identifies plugin-written events in Outlook (PS_PUBLIC_STRINGS named property). */
    const EXTENDED_PROPERTY_ID = 'String {00020329-0000-0000-C000-000000000046} Name PtaToolsSeries';

    /** @var Azure_Calendar_Series_Graph */
    private $graph;

    /** @var Azure_Calendar_Sync_Engine */
    private $engine;

    /** @var Azure_Calendar_GraphAPI */
    private $graph_api;

    /** @var array|null id => decoded row, per request. */
    private static $cache = null;

    public function __construct($graph = null, $engine = null, $graph_api = null) {
        $this->graph     = $graph ?: new Azure_Calendar_Series_Graph();
        $this->engine    = $engine ?: new Azure_Calendar_Sync_Engine(false);
        $this->graph_api = $graph_api ?: new Azure_Calendar_GraphAPI();
    }

    // ---------------------------------------------------------------
    // Storage
    // ---------------------------------------------------------------

    public static function table() {
        return Azure_Database::get_table_name('calendar_series');
    }

    public static function flush_cache() {
        self::$cache = null;
    }

    /**
     * @return array<int,array>
     */
    public static function all() {
        global $wpdb;
        if (self::$cache !== null) {
            return self::$cache;
        }
        self::$cache = array();
        $table = self::table();
        if (!$table || !isset($wpdb)) {
            return self::$cache;
        }
        $rows = $wpdb->get_results("SELECT * FROM {$table} ORDER BY start_date ASC, id ASC");
        foreach ((array) $rows as $row) {
            $series = self::decode_row($row);
            if ($series['id']) {
                self::$cache[$series['id']] = $series;
            }
        }
        return self::$cache;
    }

    /**
     * @return array|null
     */
    public static function get($id) {
        $all = self::all();
        return $all[(int) $id] ?? null;
    }

    public static function series_id_for_master($master_id) {
        $master_id = (string) $master_id;
        if ($master_id === '') {
            return 0;
        }
        foreach (self::all() as $series) {
            if ($series['series_master_id'] !== '' && hash_equals($series['series_master_id'], $master_id)) {
                return (int) $series['id'];
            }
        }
        return 0;
    }

    /**
     * The category a pull sync should give an occurrence of a plugin series.
     * Empty for anything else, so the mapping's rules still apply.
     */
    public static function category_for_event($event) {
        if (!is_array($event)) {
            return '';
        }
        $series = self::get(self::series_id_for_master((string) ($event['seriesMasterId'] ?? '')));
        return $series ? (string) $series['category_name'] : '';
    }

    private static function decode_row($row) {
        $row = (array) $row;
        $json = function ($value) {
            $decoded = is_string($value) && $value !== '' ? json_decode($value, true) : null;
            return is_array($decoded) ? $decoded : array();
        };
        return array(
            'id'                 => (int) ($row['id'] ?? 0),
            'title'              => (string) ($row['title'] ?? ''),
            'description'        => (string) ($row['description'] ?? ''),
            'mapping_id'         => (int) ($row['mapping_id'] ?? 0),
            'mailbox_email'      => (string) ($row['mailbox_email'] ?? ''),
            'outlook_calendar_id' => (string) ($row['outlook_calendar_id'] ?? ''),
            'category_name'      => (string) ($row['category_name'] ?? ''),
            'location'           => (string) ($row['location'] ?? ''),
            'timezone'           => (string) ($row['timezone'] ?? self::DEFAULT_TIMEZONE),
            'pattern_type'       => (string) ($row['pattern_type'] ?? 'weekly'),
            'pattern_interval'   => max(1, (int) ($row['pattern_interval'] ?? 1)),
            'days_of_week'       => array_values(array_filter(explode(',', (string) ($row['days_of_week'] ?? '')))),
            'day_of_month'       => (int) ($row['day_of_month'] ?? 0),
            'week_index'         => (string) ($row['week_index'] ?? ''),
            'start_date'         => (string) ($row['start_date'] ?? ''),
            'end_date'           => (string) ($row['end_date'] ?? ''),
            'start_time'         => substr((string) ($row['start_time'] ?? ''), 0, 5),
            'end_time'           => substr((string) ($row['end_time'] ?? ''), 0, 5),
            'excluded_dates'     => array_values(array_map('strval', $json($row['excluded_dates'] ?? ''))),
            'series_master_id'   => (string) ($row['series_master_id'] ?? ''),
            'ical_uid'           => (string) ($row['ical_uid'] ?? ''),
            'transaction_id'     => (string) ($row['transaction_id'] ?? ''),
            'occurrences'        => $json($row['occurrences'] ?? ''),
            'outlook_state'      => $json($row['outlook_state'] ?? ''),
            'status'             => (string) ($row['status'] ?? 'active'),
            'last_error'         => (string) ($row['last_error'] ?? ''),
            'last_pushed_at'     => (string) ($row['last_pushed_at'] ?? ''),
            'created_by'         => (int) ($row['created_by'] ?? 0),
        );
    }

    private static function encode_fields(array $series) {
        return array(
            'title'               => $series['title'],
            'description'         => $series['description'],
            'mapping_id'          => (int) $series['mapping_id'],
            'mailbox_email'       => $series['mailbox_email'],
            'outlook_calendar_id' => $series['outlook_calendar_id'],
            'category_name'       => $series['category_name'],
            'location'            => $series['location'],
            'timezone'            => $series['timezone'],
            'pattern_type'        => $series['pattern_type'],
            'pattern_interval'    => (int) $series['pattern_interval'],
            'days_of_week'        => implode(',', $series['days_of_week']),
            'day_of_month'        => (int) $series['day_of_month'],
            'week_index'          => $series['week_index'],
            'start_date'          => $series['start_date'],
            'end_date'            => $series['end_date'],
            'start_time'          => $series['start_time'],
            'end_time'            => $series['end_time'],
            'excluded_dates'      => wp_json_encode(array_values($series['excluded_dates'])),
        );
    }

    private static function save_row($id, array $data) {
        global $wpdb;
        $data['updated_at'] = current_time('mysql');
        foreach (array('occurrences', 'outlook_state') as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                $data[$key] = wp_json_encode($data[$key]);
            }
        }
        $wpdb->update(self::table(), $data, array('id' => (int) $id));
        self::flush_cache();
    }

    // ---------------------------------------------------------------
    // Validation and pure helpers
    // ---------------------------------------------------------------

    /**
     * Time zones offered in the form: those Graph knows by a Windows name.
     *
     * @return array<string,string>
     */
    public static function timezones() {
        return array(
            'America/Los_Angeles' => 'Pacific (Los Angeles)',
            'America/Denver'      => 'Mountain (Denver)',
            'America/Phoenix'     => 'Arizona (Phoenix)',
            'America/Chicago'     => 'Central (Chicago)',
            'America/New_York'    => 'Eastern (New York)',
            'America/Anchorage'   => 'Alaska (Anchorage)',
            'Pacific/Honolulu'    => 'Hawaii (Honolulu)',
            'Europe/London'       => 'London',
            'UTC'                 => 'UTC',
        );
    }

    /**
     * Normalize and validate form input.
     *
     * @param array      $raw      Unslashed form fields.
     * @param array|null $existing Stored series when editing.
     * @return array|WP_Error
     */
    public static function sanitize_input(array $raw, $existing = null) {
        $errors = array();
        $s = array();

        $s['title'] = trim(sanitize_text_field((string) ($raw['title'] ?? '')));
        if ($s['title'] === '') {
            $errors[] = 'Give the series a title.';
        }
        $s['title'] = function_exists('mb_substr') ? mb_substr($s['title'], 0, 255) : substr($s['title'], 0, 255);
        $s['description'] = sanitize_textarea_field((string) ($raw['description'] ?? ''));
        $s['location'] = trim(sanitize_text_field((string) ($raw['location'] ?? '')));

        $s['mapping_id'] = (int) ($raw['mapping_id'] ?? 0);
        if ($existing && $s['mapping_id'] !== (int) $existing['mapping_id']) {
            $errors[] = 'The target calendar of an existing series cannot change. Delete the series and create it again on the other calendar.';
        }

        $tz = (string) ($raw['timezone'] ?? self::DEFAULT_TIMEZONE);
        $s['timezone'] = array_key_exists($tz, self::timezones()) ? $tz : self::DEFAULT_TIMEZONE;

        $type = (string) ($raw['pattern_type'] ?? 'weekly');
        $s['pattern_type'] = in_array($type, self::PATTERNS, true) ? $type : 'weekly';
        $max_interval = $s['pattern_type'] === 'weekly' ? 52 : 12;
        $s['pattern_interval'] = (int) ($raw['pattern_interval'] ?? 1);
        if ($s['pattern_interval'] < 1 || $s['pattern_interval'] > $max_interval) {
            $errors[] = sprintf('Repeat every 1 to %d %s.', $max_interval, $s['pattern_type'] === 'weekly' ? 'weeks' : 'months');
            $s['pattern_interval'] = max(1, min($max_interval, $s['pattern_interval']));
        }

        $days = array_map('strtolower', array_map('strval', (array) ($raw['days_of_week'] ?? array())));
        $s['days_of_week'] = array_values(array_intersect(self::DAYS, $days));
        $s['day_of_month'] = 0;
        $s['week_index'] = '';
        if ($s['pattern_type'] === 'weekly') {
            if (empty($s['days_of_week'])) {
                $errors[] = 'Pick at least one day of the week.';
            }
        } elseif ($s['pattern_type'] === 'absoluteMonthly') {
            $s['days_of_week'] = array();
            $s['day_of_month'] = (int) ($raw['day_of_month'] ?? 0);
            if ($s['day_of_month'] < 1 || $s['day_of_month'] > 28) {
                $errors[] = 'Pick a day of the month from 1 to 28. For the end of the month use "last" with a weekday.';
            }
        } else {
            $index = (string) ($raw['week_index'] ?? '');
            $s['week_index'] = in_array($index, self::WEEK_INDEXES, true) ? $index : '';
            if ($s['week_index'] === '') {
                $errors[] = 'Pick which week of the month (first, second, third, fourth or last).';
            }
            if (count($s['days_of_week']) !== 1) {
                $errors[] = 'Pick exactly one weekday for an "nth weekday of the month" series.';
            }
        }

        $s['start_date'] = self::clean_date((string) ($raw['start_date'] ?? ''));
        $s['end_date'] = self::clean_date((string) ($raw['end_date'] ?? ''));
        if ($s['start_date'] === '' || $s['end_date'] === '') {
            $errors[] = 'Enter a start date and an end date.';
        } elseif ($s['end_date'] < $s['start_date']) {
            $errors[] = 'The end date is before the start date.';
        } elseif ((strtotime($s['end_date']) - strtotime($s['start_date'])) / DAY_IN_SECONDS > self::MAX_SPAN_DAYS) {
            $errors[] = 'A series can run for at most two years.';
        }

        $s['start_time'] = self::clean_time((string) ($raw['start_time'] ?? ''));
        $s['end_time'] = self::clean_time((string) ($raw['end_time'] ?? ''));
        if ($s['start_time'] === '' || $s['end_time'] === '') {
            $errors[] = 'Enter a start time and an end time.';
        } elseif ($s['end_time'] <= $s['start_time']) {
            $errors[] = 'The end time must be after the start time on the same day.';
        }

        $excluded = $raw['excluded_dates'] ?? array();
        if (is_string($excluded)) {
            $excluded = preg_split('/[\s,;]+/', $excluded) ?: array();
        }
        $s['excluded_dates'] = array();
        $bad = array();
        foreach ((array) $excluded as $value) {
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            $date = self::clean_date($value);
            if ($date === '') {
                $bad[] = $value;
                continue;
            }
            $s['excluded_dates'][$date] = $date;
        }
        ksort($s['excluded_dates']);
        $s['excluded_dates'] = array_values($s['excluded_dates']);

        $category = trim(sanitize_text_field((string) ($raw['category_name'] ?? '')));
        $s['category_name'] = $category;

        if (empty($errors)) {
            $pattern_dates = self::expand_dates($s);
            $not_in_series = array_diff($s['excluded_dates'], $pattern_dates);
            if ($bad) {
                $errors[] = 'These excluded dates are not dates (use YYYY-MM-DD): ' . implode(', ', $bad) . '.';
            }
            if ($not_in_series) {
                $errors[] = 'These excluded dates are not in the series: ' . implode(', ', $not_in_series) . '.';
            }
            if (empty(array_diff($pattern_dates, $s['excluded_dates']))) {
                $errors[] = 'The pattern and dates give no occurrences.';
            }
        }

        if ($errors) {
            return new WP_Error('invalid_series', implode(' ', $errors), array('input' => $s));
        }
        return $s;
    }

    /**
     * Graph transactionId: resubmitting the same form within the hour gets
     * the same ID, so a POST retried after a timeout cannot create the
     * series twice. Later identical submissions get a new ID.
     */
    private static function transaction_id(array $s, $salt = '') {
        $user = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        $hash = md5($user . '|' . $salt . '|' . gmdate('Y-m-d H') . '|' . wp_json_encode(self::encode_fields($s)));
        return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-' . substr($hash, 12, 4) . '-' . substr($hash, 16, 4) . '-' . substr($hash, 20, 12);
    }

    private static function clean_date($value) {
        $value = trim($value);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return '';
        }
        return $value;
    }

    private static function clean_time($value) {
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)/', trim($value), $m)) {
            return '';
        }
        return $m[1] . ':' . $m[2];
    }

    /**
     * Every date the pattern produces between the start and end dates,
     * before exclusions, using Outlook's rules (weeks start on Sunday,
     * intervals count from the start date's week or month).
     *
     * @return string[] Y-m-d dates.
     */
    public static function expand_dates(array $s) {
        $dates = array();
        if (empty($s['start_date']) || empty($s['end_date'])) {
            return $dates;
        }
        $utc = new DateTimeZone('UTC');
        $start = new DateTimeImmutable($s['start_date'], $utc);
        $end = new DateTimeImmutable($s['end_date'], $utc);
        $interval = max(1, (int) $s['pattern_interval']);

        if ($s['pattern_type'] === 'weekly') {
            $wanted = array_flip(array_map(function ($d) {
                return array_search($d, self::DAYS, true);
            }, $s['days_of_week']));
            $base_week = $start->modify('-' . (int) $start->format('w') . ' days');
            for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
                if (!isset($wanted[(int) $d->format('w')])) {
                    continue;
                }
                $week = $d->modify('-' . (int) $d->format('w') . ' days');
                $weeks_apart = (int) round(($week->getTimestamp() - $base_week->getTimestamp()) / WEEK_IN_SECONDS);
                if ($weeks_apart % $interval === 0) {
                    $dates[] = $d->format('Y-m-d');
                }
            }
            return $dates;
        }

        $month = $start->modify('first day of this month');
        while ($month <= $end) {
            if ($s['pattern_type'] === 'absoluteMonthly') {
                $day = (int) $s['day_of_month'];
                $candidate = $day <= (int) $month->format('t') ? $month->setDate((int) $month->format('Y'), (int) $month->format('n'), $day) : null;
            } else {
                $weekday = $s['days_of_week'][0] ?? 'monday';
                $phrase = ($s['week_index'] === 'last' ? 'last' : $s['week_index']) . ' ' . $weekday . ' of ' . $month->format('F Y');
                $candidate = new DateTimeImmutable($phrase, $utc);
            }
            if ($candidate && $candidate >= $start && $candidate <= $end) {
                $dates[] = $candidate->format('Y-m-d');
            }
            $month = $month->modify('+' . $interval . ' months');
        }
        return $dates;
    }

    /**
     * Graph patternedRecurrence for a series.
     */
    public static function build_recurrence(array $s, $first_date, $windows_timezone) {
        $pattern = array('type' => $s['pattern_type'], 'interval' => (int) $s['pattern_interval']);
        if ($s['pattern_type'] === 'weekly') {
            $pattern['daysOfWeek'] = array_values($s['days_of_week']);
            $pattern['firstDayOfWeek'] = 'sunday';
        } elseif ($s['pattern_type'] === 'absoluteMonthly') {
            $pattern['dayOfMonth'] = (int) $s['day_of_month'];
        } else {
            $pattern['daysOfWeek'] = array_values($s['days_of_week']);
            $pattern['index'] = $s['week_index'];
        }
        return array(
            'pattern' => $pattern,
            'range'   => array(
                'type'                => 'endDate',
                'startDate'           => $first_date,
                'endDate'             => $s['end_date'],
                'recurrenceTimeZone'  => $windows_timezone,
            ),
        );
    }

    /**
     * Event body for POST (everything) or PATCH (only what changed).
     *
     * @param array  $s
     * @param string $windows_timezone
     * @param bool   $with_schedule Include start, end and recurrence.
     */
    public static function build_payload(array $s, $windows_timezone, $with_schedule = true) {
        $payload = array(
            'subject'  => $s['title'],
            'body'     => array('contentType' => 'text', 'content' => (string) $s['description']),
            'location' => array('displayName' => (string) $s['location']),
        );
        if ($with_schedule) {
            $dates = self::expand_dates($s);
            $first = $dates[0] ?? $s['start_date'];
            $payload['start'] = array('dateTime' => $first . 'T' . $s['start_time'] . ':00', 'timeZone' => $windows_timezone);
            $payload['end'] = array('dateTime' => $first . 'T' . $s['end_time'] . ':00', 'timeZone' => $windows_timezone);
            $payload['isAllDay'] = false;
            $payload['recurrence'] = self::build_recurrence($s, $first, $windows_timezone);
        }
        return $payload;
    }

    /**
     * Whether an edit changes anything Exchange rebuilds occurrences for.
     */
    public static function schedule_changed(array $old, array $new) {
        foreach (array('pattern_type', 'pattern_interval', 'day_of_month', 'week_index', 'start_date', 'end_date', 'start_time', 'end_time', 'timezone') as $key) {
            if ((string) $old[$key] !== (string) $new[$key]) {
                return true;
            }
        }
        $a = $old['days_of_week'];
        $b = $new['days_of_week'];
        sort($a);
        sort($b);
        return $a !== $b;
    }

    /**
     * Local date (in $tz) of an ISO 8601 instant.
     */
    public static function local_date($iso, $tz) {
        $iso = (string) $iso;
        if ($iso === '') {
            return '';
        }
        try {
            $dt = new DateTime(preg_replace('/\.\d+/', '', $iso), new DateTimeZone('UTC'));
            $dt->setTimezone(new DateTimeZone($tz ?: 'UTC'));
            return $dt->format('Y-m-d');
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function local_time($iso, $tz) {
        try {
            $dt = new DateTime(preg_replace('/\.\d+/', '', (string) $iso), new DateTimeZone('UTC'));
            $dt->setTimezone(new DateTimeZone($tz ?: 'UTC'));
            return $dt->format('H:i');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Date an occurrence was scheduled on, before any Outlook-side move.
     * Graph events may be raw (start is an object) or processed (start is ISO).
     */
    private static function occurrence_date(array $event, $tz) {
        $original = (string) ($event['originalStart'] ?? '');
        if ($original !== '') {
            return self::local_date($original, $tz);
        }
        $start = $event['start'] ?? '';
        if (is_array($start)) {
            $start = (string) ($start['dateTime'] ?? '');
            return substr($start, 0, 10);
        }
        return self::local_date((string) $start, $tz);
    }

    private function windows_timezone($tz) {
        return $tz === 'UTC' ? 'UTC' : $this->graph_api->convert_iana_to_windows_timezone($tz);
    }

    private static function range_utc(array $s) {
        $tz = new DateTimeZone($s['timezone'] ?: self::DEFAULT_TIMEZONE);
        $start = new DateTime($s['start_date'] . ' 00:00:00', $tz);
        $end = new DateTime($s['end_date'] . ' 00:00:00', $tz);
        $end->modify('+1 day');
        $start->setTimezone(new DateTimeZone('UTC'));
        $end->setTimezone(new DateTimeZone('UTC'));
        return array($start->format('Y-m-d\TH:i:s\Z'), $end->format('Y-m-d\TH:i:s\Z'));
    }

    /**
     * Mapping row + resolved mailbox, or WP_Error.
     */
    private static function resolve_target($mapping_id) {
        if (!class_exists('Azure_Calendar_Mapping_Manager')) {
            return new WP_Error('no_mapping', 'Calendar mappings are not available.');
        }
        $manager = new Azure_Calendar_Mapping_Manager();
        $mapping = $manager->get_mapping_by_id((int) $mapping_id);
        if (!$mapping) {
            return new WP_Error('no_mapping', 'Pick the calendar to write the series to. An administrator can add it under Calendar → Settings → Sync & mappings if it is not listed.');
        }
        $mailbox = class_exists('Azure_Calendar_Connections')
            ? Azure_Calendar_Connections::mailbox_for_mapping($mapping)
            : (string) ($mapping->mailbox_email ?? '');
        if ($mailbox === '') {
            return new WP_Error('no_mapping', 'That calendar mapping has no mailbox. An administrator can set the shared mailbox under Calendar → Settings.');
        }
        return array('mapping' => $mapping, 'mailbox' => $mailbox, 'calendar_id' => (string) $mapping->outlook_calendar_id);
    }

    // ---------------------------------------------------------------
    // Create / update / delete
    // ---------------------------------------------------------------

    /**
     * @param array $raw Form input.
     * @return array|WP_Error {id, notices[]}
     */
    public function create(array $raw) {
        global $wpdb;
        $s = self::sanitize_input($raw);
        if (is_wp_error($s)) {
            return $s;
        }
        $target = self::resolve_target($s['mapping_id']);
        if (is_wp_error($target)) {
            return $target;
        }
        $s['mailbox_email'] = $target['mailbox'];
        $s['outlook_calendar_id'] = $target['calendar_id'];
        if ($s['category_name'] === '') {
            $s['category_name'] = (string) ($target['mapping']->category_name ?? '');
        }

        $row = self::encode_fields($s);
        $row['status'] = 'pending';
        $row['transaction_id'] = self::transaction_id($s);
        $row['created_by'] = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        $row['created_at'] = current_time('mysql');
        $row['updated_at'] = $row['created_at'];
        $wpdb->insert(self::table(), $row);
        $id = (int) $wpdb->insert_id;
        self::flush_cache();
        if (!$id) {
            return new WP_Error('db_error', 'Could not save the series: ' . $wpdb->last_error);
        }

        $result = $this->push_new_master($id);
        if (is_wp_error($result)) {
            $wpdb->delete(self::table(), array('id' => $id));
            self::flush_cache();
            return $result;
        }
        $this->log('series_created', $id, array('title' => $s['title'], 'mailbox' => $s['mailbox_email']));
        return array('id' => $id, 'notices' => $result['notices']);
    }

    /**
     * POST a new master for a stored series, delete its excluded dates and
     * write its posts.
     *
     * @return array|WP_Error {notices[]}
     */
    private function push_new_master($id) {
        $s = self::get($id);
        $windows = $this->windows_timezone($s['timezone']);
        $payload = self::build_payload($s, $windows, true);
        $payload['transactionId'] = $s['transaction_id'];
        $payload['singleValueExtendedProperties'] = array(array(
            'id'    => self::EXTENDED_PROPERTY_ID,
            'value' => home_url('/') . '#series-' . (int) $id,
        ));

        $created = $this->graph->create_event($s['mailbox_email'], $s['outlook_calendar_id'], $payload, $windows);
        if (is_wp_error($created)) {
            return $created;
        }
        if (empty($created['id'])) {
            return new WP_Error('graph_error', 'Outlook accepted the series but returned no event ID.');
        }
        self::save_row($id, array(
            'series_master_id' => (string) $created['id'],
            'ical_uid'         => (string) ($created['iCalUId'] ?? ''),
            'status'           => 'active',
            'last_error'       => '',
            'last_pushed_at'   => current_time('mysql'),
        ));

        $notices = array();
        $s = self::get($id);
        $deleted = $this->delete_dates($s, $s['excluded_dates']);
        if (is_wp_error($deleted)) {
            $notices[] = 'The series was created, but some excluded dates could not be removed from Outlook: ' . $deleted->get_error_message() . ' Save the series again to retry.';
            self::save_row($id, array('status' => 'needs_attention', 'last_error' => $deleted->get_error_message()));
            return array('notices' => $notices);
        }
        $written = $this->materialize(self::get($id));
        if (is_wp_error($written)) {
            $notices[] = 'The series is in Outlook, but the website copy could not be refreshed yet: ' . $written->get_error_message() . ' The next calendar sync will pick it up.';
        }
        return array('notices' => $notices);
    }

    /**
     * Apply an edit.
     *
     * @param int   $id
     * @param array $raw     Form input.
     * @param array $confirm Flags: discard_exceptions, remove_signups, restore_outlook_deleted, force_schedule.
     * @return array|WP_Error {id, notices[]}. WP_Error codes confirm_* carry details in data.
     */
    public function update($id, array $raw, array $confirm = array()) {
        $old = self::get($id);
        if (!$old) {
            return new WP_Error('not_found', 'That series no longer exists.');
        }
        $new = self::sanitize_input($raw, $old);
        if (is_wp_error($new)) {
            return $new;
        }
        $new['mailbox_email'] = $old['mailbox_email'];
        $new['outlook_calendar_id'] = $old['outlook_calendar_id'];
        if ($new['category_name'] === '') {
            $new['category_name'] = $old['category_name'];
        }

        if (!$this->lock($id)) {
            return new WP_Error('busy', 'This series is being saved in another tab. Wait a moment and try again.');
        }
        try {
            return $this->apply_update($old, $new, $confirm);
        } finally {
            $this->unlock($id);
        }
    }

    private function apply_update(array $old, array $new, array $confirm) {
        $id = (int) $old['id'];
        $windows = $this->windows_timezone($new['timezone']);

        if ($old['series_master_id'] === '' || $old['status'] === 'deleted_in_outlook') {
            return $this->recreate($old, $new);
        }

        $readded = array_values(array_diff($old['excluded_dates'], $new['excluded_dates']));
        $added = array_values(array_diff($new['excluded_dates'], $old['excluded_dates']));
        $regenerate = self::schedule_changed($old, $new) || !empty($readded) || !empty($confirm['force_schedule']);

        // Look before writing: Exchange throws away single-date exceptions
        // and brings back deleted dates when the schedule is rewritten, and
        // dropped dates take their volunteer sign-ups with them.
        $current = $this->list_instances($old, self::wider_range($old, $new));
        if (is_wp_error($current)) {
            if ($current->get_error_code() === 'graph_not_found') {
                self::save_row($id, array('status' => 'deleted_in_outlook'));
                return new WP_Error('deleted_in_outlook', 'This series was deleted in Outlook. Save again to create it in Outlook from the plugin\'s copy.');
            }
            return $current;
        }
        $outlook_deleted = self::dates_missing_from($old, $current);
        $respect_deleted = empty($confirm['restore_outlook_deleted']) ? $outlook_deleted : array();

        if ($regenerate) {
            $exceptions = self::exceptions_in($current, $old['timezone']);
            if ($exceptions && empty($confirm['discard_exceptions'])) {
                return new WP_Error(
                    'confirm_discard_exceptions',
                    'Changing the schedule makes Outlook rebuild every date, which throws away changes made in Outlook to single dates. Tick the box to go ahead.',
                    array('exceptions' => $exceptions)
                );
            }
        }

        $keep_dates = array_values(array_diff(self::expand_dates($new), $new['excluded_dates'], $regenerate ? $respect_deleted : $outlook_deleted));
        $impact = $this->removal_impact($old, $keep_dates);
        if ($impact['signups'] > 0 && empty($confirm['remove_signups'])) {
            return new WP_Error(
                'confirm_remove_signups',
                sprintf('This edit removes %d date(s) that have %d volunteer sign-up(s). Their sign-up sheets will be deleted. Tick the box to go ahead.', count($impact['dates']), $impact['signups']),
                $impact
            );
        }

        $patch = self::build_payload($new, $windows, $regenerate);
        $patched = $this->graph->update_event($old['mailbox_email'], $old['series_master_id'], $patch, $windows);
        if (is_wp_error($patched)) {
            return $patched;
        }

        $row = self::encode_fields($new);
        $row['last_pushed_at'] = current_time('mysql');
        $row['status'] = 'active';
        $row['last_error'] = '';
        $state = $old['outlook_state'];
        unset($state['drift']);
        if ($regenerate) {
            if (!empty($confirm['discard_exceptions'])) {
                $discarded = self::exceptions_in($current, $old['timezone']);
                if ($discarded) {
                    $this->log('series_outlook_exceptions_discarded', $id, array('exceptions' => $discarded), 'warning');
                }
            }
            $state['deleted_dates'] = $respect_deleted;
        }
        $row['outlook_state'] = $state;
        self::save_row($id, $row);

        $notices = array();
        // After a failed exclusion read, the saved form already includes those
        // dates. Retry only exclusions the admin still requests on this save.
        $to_delete = $old['status'] === 'needs_attention' ? $new['excluded_dates'] : $added;
        if ($regenerate) {
            $to_delete = array_merge($new['excluded_dates'], $respect_deleted);
        }
        $deleted = $this->delete_dates(self::get($id), $to_delete);
        if (is_wp_error($deleted)) {
            $notices[] = 'Saved, but some dates could not be removed from Outlook: ' . $deleted->get_error_message() . ' Save again to retry.';
            self::save_row($id, array('status' => 'needs_attention', 'last_error' => $deleted->get_error_message()));
            return array('id' => $id, 'notices' => $notices);
        }

        $written = $this->materialize(self::get($id), $readded);
        if (is_wp_error($written)) {
            $notices[] = 'Saved in Outlook, but the website copy could not be refreshed yet: ' . $written->get_error_message();
        } elseif ($readded) {
            $missing = array_values(array_diff($readded, $written['dates']));
            if ($missing) {
                $notices[] = 'Outlook did not bring back ' . implode(', ', $missing) . '. Use "Push to Outlook" to rebuild the series.';
            }
        }

        $this->log('series_updated', $id, array('schedule_rewritten' => $regenerate, 'excluded_added' => $added, 'excluded_removed' => $readded));
        return array('id' => $id, 'notices' => $notices);
    }

    /**
     * The master is gone from Outlook: write a new one from the stored copy
     * and move volunteer series templates over to it.
     */
    private function recreate(array $old, array $new) {
        $id = (int) $old['id'];
        $row = self::encode_fields($new);
        $row['transaction_id'] = self::transaction_id($new, $old['series_master_id']);
        self::save_row($id, $row);
        $result = $this->push_new_master($id);
        if (is_wp_error($result)) {
            return $result;
        }
        $fresh = self::get($id);
        if ($old['series_master_id'] !== '' && class_exists('Azure_Volunteer_Signup')) {
            $moved = self::relink_volunteer_series($old['outlook_calendar_id'], $old['series_master_id'], $fresh['series_master_id']);
            if ($moved) {
                $result['notices'][] = sprintf('%d volunteer series template(s) now follow the new Outlook series.', $moved);
            }
        }
        $this->log('series_recreated', $id, array('old_master' => $old['series_master_id']));
        return array('id' => $id, 'notices' => $result['notices']);
    }

    /**
     * Push the plugin's copy to Outlook again (rewrites the schedule).
     */
    public function push($id, array $confirm = array()) {
        $s = self::get($id);
        if (!$s) {
            return new WP_Error('not_found', 'That series no longer exists.');
        }
        $confirm['force_schedule'] = true;
        return $this->update($id, self::as_input($s), $confirm);
    }

    /**
     * Adopt the Outlook master's subject, location, times and pattern into
     * the plugin's copy. Nothing is written to Outlook.
     */
    public function accept_outlook($id) {
        $s = self::get($id);
        if (!$s || $s['series_master_id'] === '') {
            return new WP_Error('not_found', 'That series is not in Outlook.');
        }
        $windows = $this->windows_timezone($s['timezone']);
        $master = $this->graph->get_event($s['mailbox_email'], $s['series_master_id'], $windows);
        if (is_wp_error($master)) {
            return $master;
        }
        $input = self::as_input($s);
        $input['title'] = (string) ($master['subject'] ?? $s['title']);
        $input['location'] = (string) ($master['location']['displayName'] ?? '');
        if (($master['body']['contentType'] ?? '') === 'text') {
            $input['description'] = (string) ($master['body']['content'] ?? '');
        }
        $start = (string) ($master['start']['dateTime'] ?? '');
        $end = (string) ($master['end']['dateTime'] ?? '');
        if ($start !== '' && $end !== '') {
            $input['start_time'] = substr($start, 11, 5);
            $input['end_time'] = substr($end, 11, 5);
        }
        $rec = $master['recurrence'] ?? null;
        if (is_array($rec)) {
            $pattern = (array) ($rec['pattern'] ?? array());
            $range = (array) ($rec['range'] ?? array());
            if (!in_array($pattern['type'] ?? '', self::PATTERNS, true) || ($range['type'] ?? '') !== 'endDate') {
                return new WP_Error('unsupported_pattern', 'Outlook now uses a repeat pattern the plugin cannot edit (only weekly or monthly with an end date). Change it back in Outlook, or push the plugin version.');
            }
            $input['pattern_type'] = $pattern['type'];
            $input['pattern_interval'] = (int) ($pattern['interval'] ?? 1);
            $input['days_of_week'] = (array) ($pattern['daysOfWeek'] ?? array());
            $input['day_of_month'] = (int) ($pattern['dayOfMonth'] ?? 0);
            $input['week_index'] = (string) ($pattern['index'] ?? '');
            $input['start_date'] = (string) ($range['startDate'] ?? $s['start_date']);
            $input['end_date'] = (string) ($range['endDate'] ?? $s['end_date']);
        }
        $deleted = (array) ($s['outlook_state']['deleted_dates'] ?? array());
        $input['excluded_dates'] = array_values(array_unique(array_merge($s['excluded_dates'], $deleted)));

        $new = self::sanitize_input($input, $s);
        if (is_wp_error($new)) {
            return new WP_Error('unsupported_pattern', 'The Outlook version cannot be stored as-is: ' . $new->get_error_message());
        }
        $new['mailbox_email'] = $s['mailbox_email'];
        $new['outlook_calendar_id'] = $s['outlook_calendar_id'];
        $new['category_name'] = $new['category_name'] !== '' ? $new['category_name'] : $s['category_name'];
        $row = self::encode_fields($new);
        $state = $s['outlook_state'];
        unset($state['drift']);
        $state['deleted_dates'] = array();
        $new['outlook_state'] = $state;
        $written = $this->materialize(array_merge($s, $new));
        if (is_wp_error($written)) {
            return $written;
        }
        self::save_row($id, $row);
        $this->log('series_outlook_accepted', $id, array());
        return array('id' => (int) $id, 'notices' => array());
    }

    /**
     * Delete the series in Outlook and its posts here.
     *
     * @return array|WP_Error {removed_posts}
     */
    public function delete($id, array $confirm = array()) {
        global $wpdb;
        $s = self::get($id);
        if (!$s) {
            return new WP_Error('not_found', 'That series no longer exists.');
        }
        $impact = $this->removal_impact($s, array());
        if ($impact['signups'] > 0 && empty($confirm['remove_signups'])) {
            return new WP_Error(
                'confirm_remove_signups',
                sprintf('This series has %d volunteer sign-up(s). Deleting it deletes their sign-up sheets. Tick the box to go ahead.', $impact['signups']),
                $impact
            );
        }
        if ($s['series_master_id'] !== '') {
            $gone = $this->graph->delete_event($s['mailbox_email'], $s['series_master_id']);
            if (is_wp_error($gone)) {
                return $gone;
            }
        }
        $removed = 0;
        foreach (self::post_ids_for_series($s) as $post_id) {
            if (wp_trash_post($post_id)) {
                $removed++;
            }
        }
        $wpdb->delete(self::table(), array('id' => (int) $id));
        self::flush_cache();
        $this->log('series_deleted', $id, array('title' => $s['title'], 'posts_trashed' => $removed));
        return array('removed_posts' => $removed);
    }

    /**
     * Stored series as form input (for push and accept).
     */
    public static function as_input(array $s) {
        $keys = array('title', 'description', 'mapping_id', 'category_name', 'location', 'timezone', 'pattern_type', 'pattern_interval', 'days_of_week', 'day_of_month', 'week_index', 'start_date', 'end_date', 'start_time', 'end_time', 'excluded_dates');
        return array_intersect_key($s, array_flip($keys));
    }

    /**
     * Raw occurrences of a stored series over its own dates, or over the
     * dates of $range when given.
     *
     * @return array|WP_Error
     */
    private function list_instances(array $s, $range = null) {
        list($from, $until) = self::range_utc($range ?: $s);
        $instances = $this->graph->list_instances(
            $s['mailbox_email'],
            $s['series_master_id'],
            $from,
            $until,
            $this->windows_timezone($s['timezone'])
        );
        if (is_wp_error($instances)) {
            return $instances;
        }
        // Supported series have one scheduled slot per local date. Two IDs for
        // one slot make both absence inference and exclusion DELETEs ambiguous.
        $dates = array();
        foreach ($instances as $instance) {
            $date = self::occurrence_date($instance, $s['timezone']);
            if ($date === '' || isset($dates[$date])) {
                return new WP_Error('graph_instances', 'Outlook returned an invalid or duplicate occurrence date. Try again.');
            }
            $dates[$date] = true;
        }
        return $instances;
    }

    private static function wider_range(array $a, array $b) {
        $r = $b;
        $r['start_date'] = min($a['start_date'], $b['start_date']);
        $r['end_date'] = max($a['end_date'], $b['end_date']);
        return $r;
    }

    /**
     * Delete the occurrences that fall on the given dates.
     *
     * @return true|WP_Error
     */
    private function delete_dates(array $s, array $dates) {
        $dates = array_flip(array_filter(array_map('strval', $dates)));
        if (empty($dates)) {
            return true;
        }
        $instances = $this->list_instances($s);
        if (is_wp_error($instances)) {
            return $instances;
        }
        $failed = array();
        foreach ($instances as $instance) {
            if (Azure_Calendar_GraphAPI::is_cancelled_graph_event($instance) || empty($instance['id'])) {
                continue;
            }
            $date = self::occurrence_date($instance, $s['timezone']);
            if (!isset($dates[$date])) {
                continue;
            }
            $result = $this->graph->delete_event($s['mailbox_email'], (string) $instance['id']);
            if (is_wp_error($result)) {
                $failed[] = $date . ' (' . $result->get_error_message() . ')';
            }
        }
        return $failed ? new WP_Error('graph_error', implode('; ', $failed)) : true;
    }

    /**
     * Dates the stored series should have that a complete instance list
     * lacks: occurrences someone deleted in Outlook.
     *
     * @return string[]
     */
    private static function dates_missing_from(array $s, array $instances) {
        $present = array();
        foreach ($instances as $instance) {
            if (!Azure_Calendar_GraphAPI::is_cancelled_graph_event($instance)) {
                $present[self::occurrence_date($instance, $s['timezone'])] = true;
            }
        }
        $missing = array();
        foreach (array_diff(self::expand_dates($s), $s['excluded_dates']) as $date) {
            if (!isset($present[$date])) {
                $missing[] = $date;
            }
        }
        return $missing;
    }

    /**
     * Outlook-side single-date changes among raw instances.
     *
     * @return array<int,array{date:string,title:string,start:string}>
     */
    private static function exceptions_in(array $instances, $tz) {
        $out = array();
        foreach ($instances as $instance) {
            if (($instance['type'] ?? '') !== 'exception' || Azure_Calendar_GraphAPI::is_cancelled_graph_event($instance)) {
                continue;
            }
            $out[] = array(
                'date'  => self::occurrence_date($instance, $tz),
                'title' => (string) ($instance['subject'] ?? ''),
                'start' => (string) ($instance['start']['dateTime'] ?? ''),
            );
        }
        return $out;
    }

    // ---------------------------------------------------------------
    // Website copy
    // ---------------------------------------------------------------

    /**
     * Read the series' occurrences from Outlook and write them to pta_event
     * posts. Posts of dates Outlook no longer has are trashed — but only
     * after a complete, successful read and successful occurrence writes.
     *
     * @param array    $s
     * @param string[] $restore_dates Re-included dates; only restore posts trashed by the corresponding exclusion.
     * @return array|WP_Error {dates[], posts, trashed}
     */
    public function materialize(array $s, array $restore_dates = array()) {
        if ($s['series_master_id'] === '') {
            return new WP_Error('not_in_outlook', 'The series is not in Outlook yet.');
        }
        $raw = $this->list_instances($s);
        if (is_wp_error($raw)) {
            return $raw;
        }
        $events = $this->graph_api->process_events($raw);
        $restore = array_flip($restore_dates);
        $categories = $s['category_name'] !== '' ? array($s['category_name']) : array();
        $live = self::post_ids_for_series($s);
        $trash = self::trashed_dates($s, $live);
        $seen = array();
        $occurrences = array();
        $dates = array();
        foreach ($events as $event) {
            $date = self::occurrence_date($event, $s['timezone']);
            if (empty($event['id']) || $date === '' || ($event['seriesMasterId'] ?? '') !== $s['series_master_id']) {
                return new WP_Error('invalid_occurrence', 'An Outlook occurrence could not be processed. No posts were removed.');
            }
            // A schedule rewrite can change the Outlook ID. Do not publish a replacement
            // for a manually trashed date, even when the ID no longer matches.
            $post_id = $trash[$date] ?? 0;
            if ($post_id && Azure_Calendar_Sync_Engine::was_trashed_by_sync($post_id)) {
                // Use the engine's identity match and untrash hooks, even
                // if Exchange regenerated the occurrence ID.
                $post_id = 0;
            }
            if ($post_id && isset($restore[$date])
                && get_post_meta($post_id, '_pta_series_exclusion', true) === self::exclusion_marker($s, $post_id, $date)) {
                if (!wp_untrash_post($post_id)) {
                    return new WP_Error('restore_failed', 'Could not restore the website occurrence for ' . $date . '.');
                }
                delete_post_meta($post_id, '_pta_series_exclusion');
                $post_id = 0;
            }
            if (!$post_id) {
                $post_id = $this->engine->upsert_occurrence($event, $s['outlook_calendar_id'], $categories, $s['mailbox_email'], $events);
                if (!is_int($post_id) || $post_id <= 0) {
                    return new WP_Error('occurrence_write_failed', 'Could not save the website occurrence for ' . $date . '. No posts were removed.');
                }
            }
            $seen[(string) $event['id']] = true;
            $dates[] = $date;
            $occurrences[(string) $event['id']] = array(
                'date'     => $date,
                'ical_uid' => (string) ($event['iCalUId'] ?? ''),
                'post_id'  => (int) $post_id,
                'type'     => (string) ($event['type'] ?? ''),
            );
        }

        $trashed = 0;
        foreach ($live as $post_id) {
            $owner = (string) get_post_meta($post_id, '_outlook_event_id', true);
            if ($owner === '' || isset($seen[$owner])) {
                continue;
            }
            $date = self::post_local_date($post_id, $s['timezone']);
            if (wp_trash_post($post_id)) {
                $trashed++;
                if (in_array($date, $s['excluded_dates'], true) && get_post_status($post_id) === 'trash') {
                    update_post_meta($post_id, '_pta_series_exclusion', self::exclusion_marker($s, $post_id, $date));
                }
            }
        }

        $state = self::analyze_outlook_state($s, $events, $s['start_date'], $s['end_date']);
        $state = self::merge_state($s['outlook_state'], $state, $s['start_date'], $s['end_date']);
        self::save_row($s['id'], array('occurrences' => $occurrences, 'outlook_state' => $state));
        if ($trashed && class_exists('Azure_Upcoming_Module')) {
            Azure_Upcoming_Module::invalidate_cache();
        }
        return array('dates' => $dates, 'posts' => count($occurrences), 'trashed' => $trashed);
    }

    /** Bind permission to restore to this exclusion and this trip to the trash. */
    private static function exclusion_marker(array $s, $post_id, $date) {
        return $s['id'] . '|' . $date . '|' . get_post_meta($post_id, '_wp_trash_meta_time', true);
    }

    private static function trashed_dates(array $s, array $live) {
        $ids = get_posts(array(
            'post_type'      => 'pta_event',
            'post_status'    => 'trash',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_key'       => '_outlook_series_master_id',
            'meta_value'     => $s['series_master_id'],
        ));
        $trash = array();
        foreach ((array) $ids as $post_id) {
            if (get_post_meta($post_id, '_outlook_calendar_id', true) === $s['outlook_calendar_id']
                && get_post_meta($post_id, '_outlook_series_master_id', true) === $s['series_master_id']) {
                $trash[self::post_local_date($post_id, $s['timezone'])] = (int) $post_id;
            }
        }
        if ($trash) {
            foreach ($live as $post_id) {
                unset($trash[self::post_local_date($post_id, $s['timezone'])]);
            }
        }
        return $trash;
    }

    /**
     * Live pta_event posts belonging to a series.
     *
     * @return int[]
     */
    public static function post_ids_for_series(array $s) {
        $ids = array();
        $queries = array(array('_pta_series_id', (string) (int) $s['id']));
        if ($s['series_master_id'] !== '') {
            $queries[] = array('_outlook_series_master_id', $s['series_master_id']);
        }
        foreach ($queries as $q) {
            $found = get_posts(array(
                'post_type'      => 'pta_event',
                'post_status'    => array('publish', 'future', 'draft', 'pending', 'private'),
                'posts_per_page' => -1,
                'fields'         => 'ids',
                'no_found_rows'  => true,
                'meta_key'       => $q[0],
                'meta_value'     => $q[1],
            ));
            foreach ((array) $found as $post_id) {
                $ids[(int) $post_id] = (int) $post_id;
            }
        }
        return array_values($ids);
    }

    /**
     * Which of the series' current posts fall outside $keep_dates, and how
     * many volunteer sign-ups are on them.
     *
     * @return array{dates:string[],post_ids:int[],signups:int}
     */
    public function removal_impact(array $s, array $keep_dates) {
        $keep = array_flip($keep_dates);
        $out = array('dates' => array(), 'post_ids' => array(), 'signups' => 0);
        foreach (self::post_ids_for_series($s) as $post_id) {
            $date = self::post_local_date($post_id, $s['timezone']);
            if ($date !== '' && isset($keep[$date])) {
                continue;
            }
            $out['post_ids'][] = $post_id;
            $out['dates'][] = $date;
            $out['signups'] += self::signups_on_event($post_id);
        }
        sort($out['dates']);
        return $out;
    }

    private static function post_local_date($post_id, $tz) {
        $original = (string) get_post_meta($post_id, '_outlook_original_start', true);
        if ($original !== '') {
            return self::local_date($original, $tz);
        }
        $utc = (string) get_post_meta($post_id, '_EventStartDateUTC', true);
        return $utc !== '' ? self::local_date($utc . 'Z', $tz) : '';
    }

    private static function signups_on_event($post_id) {
        if (!class_exists('Azure_Volunteer_Signup')) {
            return 0;
        }
        $count = 0;
        foreach ((array) Azure_Volunteer_Signup::get_sheets_for_event($post_id) as $sheet) {
            if (!is_object($sheet) || (int) ($sheet->pta_event_id ?? 0) !== (int) $post_id || !empty($sheet->is_template)) {
                continue;
            }
            foreach (Azure_Volunteer_Signup::activities_for_sheet((int) $sheet->id) as $activity) {
                foreach ((array) Azure_Volunteer_Signup::get_signups_for_activity((int) $activity->id) as $signup) {
                    if (is_object($signup) && (int) ($signup->activity_id ?? 0) === (int) $activity->id) {
                        $count++;
                    }
                }
            }
        }
        return $count;
    }

    /**
     * Point volunteer series templates (and their dated sheets) at a new
     * Outlook series master.
     *
     * @return int Template rows moved.
     */
    public static function relink_volunteer_series($calendar_id, $old_master, $new_master) {
        global $wpdb;
        $t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$t) {
            return 0;
        }
        $old_key = Azure_Volunteer_Signup::build_series_key($calendar_id, $old_master, '');
        $new_key = Azure_Volunteer_Signup::build_series_key($calendar_id, $new_master, '');
        if ($old_key === '' || $new_key === '' || $old_key === $new_key) {
            return 0;
        }
        $moved = (int) $wpdb->update($t, array('series_key' => $new_key), array('series_key' => $old_key, 'is_template' => 1));
        $wpdb->update($t, array('series_key' => $new_key), array('series_key' => $old_key, 'is_template' => 0));
        if ($moved) {
            foreach (Azure_Volunteer_Signup::get_templates_for_series_keys(array($new_key)) as $template) {
                Azure_Volunteer_Signup::apply_template_to_matching_events($template);
            }
        }
        return $moved;
    }

    // ---------------------------------------------------------------
    // Outlook-side changes
    // ---------------------------------------------------------------

    /**
     * Compare what Outlook has for a date window with the plugin's copy.
     *
     * @param array  $s
     * @param array  $events     Processed Graph events (any calendar events; others are ignored).
     * @param string $from       Y-m-d window start (inclusive).
     * @param string $until      Y-m-d window end (inclusive).
     * @return array{exceptions:array,deleted_dates:string[],drift:array,missing:bool}
     */
    public static function analyze_outlook_state(array $s, array $events, $from, $until) {
        $tz = $s['timezone'];
        $expected = array();
        foreach (self::expand_dates($s) as $date) {
            if ($date >= $from && $date <= $until && !in_array($date, $s['excluded_dates'], true)) {
                $expected[$date] = true;
            }
        }
        $present = array();
        $exceptions = array();
        $drift = array();
        $seen = 0;
        foreach ($events as $event) {
            if (!is_array($event) || (string) ($event['seriesMasterId'] ?? '') !== $s['series_master_id']) {
                continue;
            }
            $seen++;
            $date = self::occurrence_date($event, $tz);
            $present[$date] = true;
            $type = (string) ($event['type'] ?? '');
            if ($type === 'exception') {
                $exceptions[] = array(
                    'date'     => $date,
                    'title'    => (string) ($event['title'] ?? ''),
                    'start'    => self::local_time($event['start'] ?? '', $tz),
                    'location' => (string) ($event['location'] ?? ''),
                );
                continue;
            }
            if ($type !== 'occurrence') {
                continue;
            }
            $checks = array(
                'title'      => array($s['title'], (string) ($event['title'] ?? '')),
                'location'   => array($s['location'], (string) ($event['location'] ?? '')),
                'start_time' => array($s['start_time'], self::local_time($event['start'] ?? '', $tz)),
                'end_time'   => array($s['end_time'], self::local_time($event['end'] ?? '', $tz)),
            );
            foreach ($checks as $field => $pair) {
                if (trim($pair[0]) !== trim($pair[1]) && !isset($drift[$field])) {
                    $drift[$field] = array('plugin' => $pair[0], 'outlook' => $pair[1]);
                }
            }
            if (!isset($expected[$date]) && !in_array($date, $s['excluded_dates'], true)) {
                $drift['dates'][] = $date;
            }
        }
        $deleted = array();
        if ($seen > 0) {
            foreach (array_keys($expected) as $date) {
                if (!isset($present[$date])) {
                    $deleted[] = $date;
                }
            }
        }
        return array(
            'exceptions'    => $exceptions,
            'deleted_dates' => $deleted,
            'drift'         => $drift,
            'missing'       => $seen === 0 && !empty($expected),
        );
    }

    /**
     * Replace the window's part of the stored state with a fresh reading.
     */
    private static function merge_state(array $old, array $fresh, $from, $until) {
        $outside = function ($date) use ($from, $until) {
            return $date < $from || $date > $until;
        };
        $deleted = array_values(array_filter((array) ($old['deleted_dates'] ?? array()), $outside));
        $exceptions = array_values(array_filter((array) ($old['exceptions'] ?? array()), function ($e) use ($outside) {
            return $outside((string) ($e['date'] ?? ''));
        }));
        $merged = array(
            'exceptions'    => array_merge($exceptions, $fresh['exceptions']),
            'deleted_dates' => array_values(array_unique(array_merge($deleted, $fresh['deleted_dates']))),
            'drift'         => $fresh['drift'],
            'missing'       => !empty($fresh['missing']),
            'checked_at'    => current_time('mysql'),
        );
        sort($merged['deleted_dates']);
        return $merged;
    }

    /**
     * Pull-sync hook: record Outlook-side changes to plugin series on this
     * calendar. Never writes to Outlook or to the plugin's series fields.
     *
     * @param string $calendar_id
     * @param string $mailbox
     * @param array  $events      Processed events from a successful fetch.
     * @param string $start_iso
     * @param string $end_iso
     */
    public static function reconcile_from_sync($calendar_id, $mailbox, array $events, $start_iso, $end_iso) {
        // The caller checks pagination and the prune safety cap before
        // reaching here. A complete calendar may span several 500-row pages.
        foreach (self::all() as $s) {
            if ($s['series_master_id'] === '' || $s['outlook_calendar_id'] !== (string) $calendar_id) {
                continue;
            }
            if ($mailbox !== '' && strcasecmp($s['mailbox_email'], $mailbox) !== 0) {
                continue;
            }
            $from = max($s['start_date'], self::local_date($start_iso, $s['timezone']));
            $until = min($s['end_date'], self::local_date($end_iso, $s['timezone']));
            if ($from === '' || $until === '' || $from > $until) {
                continue;
            }
            $fresh = self::analyze_outlook_state($s, $events, $from, $until);
            $state = self::merge_state($s['outlook_state'], $fresh, $from, $until);
            $before = self::state_signature($s['outlook_state']);
            $after = self::state_signature($state);
            if ($after !== $before && $after !== self::state_signature(array())) {
                Azure_Logger::warning(sprintf(
                    'Calendar Series: "%s" was changed in Outlook (%s)',
                    $s['title'],
                    self::describe_state($state)
                ), 'Calendar');
                if (class_exists('Azure_Database')) {
                    Azure_Database::log_activity('calendar', 'series_outlook_change', 'series', (string) $s['id'], $state, 'warning');
                }
            }
            self::save_row($s['id'], array('outlook_state' => $state));
        }
    }

    private static function state_signature(array $state) {
        return md5(wp_json_encode(array(
            $state['exceptions'] ?? array(),
            $state['deleted_dates'] ?? array(),
            $state['drift'] ?? array(),
            !empty($state['missing']),
        )));
    }

    /**
     * One-line summary of Outlook-side changes, for logs and the admin list.
     */
    public static function describe_state(array $state) {
        $parts = array();
        if (!empty($state['missing'])) {
            $parts[] = 'not found in Outlook';
        }
        foreach ((array) ($state['drift'] ?? array()) as $field => $values) {
            if ($field === 'dates') {
                $parts[] = 'extra dates ' . implode(', ', (array) $values);
            } else {
                $parts[] = sprintf('%s is "%s" in Outlook', str_replace('_', ' ', $field), $values['outlook'] ?? '');
            }
        }
        if (!empty($state['exceptions'])) {
            $parts[] = count($state['exceptions']) . ' single date(s) edited';
        }
        if (!empty($state['deleted_dates'])) {
            $parts[] = 'deleted dates ' . implode(', ', $state['deleted_dates']);
        }
        return $parts ? implode('; ', $parts) : 'no changes';
    }

    // ---------------------------------------------------------------
    // Preview (no writes)
    // ---------------------------------------------------------------

    /**
     * What a create or edit would produce, without writing anything.
     *
     * Returns the generated dates, the excluded dates, US federal holidays
     * that fall on remaining dates (as suggestions to exclude), existing
     * events on the same calendar that overlap, and for an edit the dates
     * that would be removed (with their volunteer sign-up counts) and any
     * Outlook single-date changes the edit would discard.
     *
     * @param array         $raw         Form-style input (merged onto the stored series when $existing_id is set).
     * @param int           $existing_id Series being edited, or 0 for a new one.
     * @param string[]|null $sources     Skip-date sources to include (see EXCLUSION_SOURCES); null for all.
     * @return array
     */
    public function preview(array $raw, $existing_id = 0, $sources = null) {
        $old = $existing_id ? self::get($existing_id) : null;
        if ($existing_id && !$old) {
            return array('valid' => false, 'errors' => 'That series no longer exists.');
        }
        $input = $old ? array_merge(self::as_input($old), $raw) : $raw;
        $s = self::sanitize_input($input, $old);
        $out = array('valid' => !is_wp_error($s));
        if (is_wp_error($s)) {
            $out['errors'] = $s->get_error_message();
            $s = (array) ($s->get_error_data()['input'] ?? array());
            if (empty($s['start_date']) || empty($s['end_date']) || empty($s['pattern_type'])) {
                return $out;
            }
        }

        $mapping_id = $old ? (int) $old['mapping_id'] : (int) ($s['mapping_id'] ?? 0);
        $target = self::resolve_target($mapping_id);
        $calendar_id = $old ? $old['outlook_calendar_id'] : (is_wp_error($target) ? '' : $target['calendar_id']);
        if (!is_wp_error($target)) {
            $out['calendar'] = array(
                'mapping_id'  => $mapping_id,
                'name'        => Azure_Calendar_Mapping_Manager::mapping_label($target['mapping']),
                'mailbox'     => $target['mailbox'],
                'mcp_control' => Azure_Calendar_Mapping_Manager::mcp_allowed($mapping_id),
            );
        }

        $pattern = self::expand_dates($s);
        $excluded = array_values(array_intersect((array) ($s['excluded_dates'] ?? array()), $pattern));
        $live = array_values(array_diff($pattern, $excluded));
        $out['pattern_dates'] = $pattern;
        $out['excluded_dates'] = $excluded;
        $out['occurrences'] = array();
        foreach ($live as $date) {
            $out['occurrences'][] = array(
                'date'    => $date,
                'weekday' => gmdate('l', strtotime($date . ' 12:00:00 UTC')),
                'start'   => (string) ($s['start_time'] ?? ''),
                'end'     => (string) ($s['end_time'] ?? ''),
            );
        }
        $out['count'] = count($live);

        $suggest = self::suggest_exclusions($s, $live, $old ? (int) $old['id'] : 0, self::exclusion_sources($sources));
        $out['suggested_exclusions'] = $suggest['suggestions'];
        $out['exclusion_sources'] = $suggest['sources'];
        $out['overlaps'] = $suggest['overlaps'];
        if ($suggest['warnings']) {
            $out['warnings'] = $suggest['warnings'];
        }

        $out['needs_confirm'] = false;
        $out['confirm_reasons'] = array();
        if ($old) {
            $readded = array_values(array_diff($old['excluded_dates'], $excluded));
            $rewrite = self::schedule_changed($old, $s) || !empty($readded);
            $impact = $this->removal_impact($old, $live);
            $changes = array(
                'schedule_rewrite'   => $rewrite,
                'added_dates'        => array_values(array_diff($live, array_diff(self::expand_dates($old), $old['excluded_dates']))),
                'removed_dates'      => array_values(array_filter($impact['dates'])),
                'signups_on_removed' => $impact['signups'],
            );
            if ($rewrite) {
                $instances = $this->list_instances($old, self::wider_range($old, $s + $old));
                if (is_wp_error($instances)) {
                    $changes['outlook_check'] = 'unavailable: ' . $instances->get_error_message();
                } else {
                    $changes['outlook_check'] = 'ok';
                    $changes['outlook_exceptions_discarded'] = self::exceptions_in($instances, $old['timezone']);
                    if ($changes['outlook_exceptions_discarded']) {
                        $out['needs_confirm'] = true;
                        $out['confirm_reasons'][] = count($changes['outlook_exceptions_discarded']) . ' single-date change(s) made in Outlook would be discarded.';
                    }
                }
            }
            if ($impact['signups'] > 0) {
                $out['needs_confirm'] = true;
                $out['confirm_reasons'][] = sprintf('%d removed date(s) have %d volunteer sign-up(s); their sheets would be deleted.', count($changes['removed_dates']), $impact['signups']);
            }
            $out['changes'] = $changes;
        }
        return $out;
    }

    /**
     * What deleting a series would remove.
     *
     * @return array|WP_Error
     */
    public function delete_preview($id) {
        $s = self::get($id);
        if (!$s) {
            return new WP_Error('not_found', 'That series no longer exists.');
        }
        $impact = $this->removal_impact($s, array());
        return array(
            'series_id'       => (int) $s['id'],
            'title'           => $s['title'],
            'mailbox'         => $s['mailbox_email'],
            'outlook'         => $s['series_master_id'] !== '' ? 'The whole series is deleted from the mailbox calendar.' : 'Not in Outlook.',
            'website_events'  => count($impact['post_ids']),
            'dates'           => array_values(array_filter($impact['dates'])),
            'signups_lost'    => $impact['signups'],
            'kept'            => 'Volunteer series templates are kept.',
        );
    }

    /** Skip-date sources for the preview: key => label shown on each suggestion. */
    const EXCLUSION_SOURCES = array(
        'calendar'         => 'Calendar events',
        'federal_holidays' => 'US federal holiday',
        'district'         => 'District calendar',
    );

    /**
     * Requested sources, validated; null or empty means all.
     *
     * @return string[]
     */
    public static function exclusion_sources($requested) {
        $all = array_keys(self::EXCLUSION_SOURCES);
        if ($requested === null || $requested === array()) {
            return $all;
        }
        return array_values(array_intersect($all, array_map('strval', (array) $requested)));
    }

    /**
     * Dates the admin may want to leave out, each labelled with its source:
     *   calendar          events already in WordPress from any mapped calendar
     *                     (synced pta_event posts) that clash in time, or are
     *                     all-day / multi-day on that date; no Graph calls
     *   federal_holidays  US federal holidays
     *   district          all-day events from the district ICS feed set on
     *                     Calendar → Settings → Sync & mappings (cached; a failing feed is a warning)
     *
     * @param array    $s       Sanitized series fields.
     * @param string[] $dates   Occurrence dates (Y-m-d).
     * @param int      $own_id  Series being edited (its own events are ignored).
     * @param string[] $sources
     * @return array{suggestions:array,sources:array,overlaps:array,warnings:string[]}
     */
    private static function suggest_exclusions(array $s, array $dates, $own_id, array $sources) {
        $suggestions = array();
        $status = array();
        $warnings = array();
        $overlaps = array();
        $wanted = array_flip($dates);
        foreach (self::EXCLUSION_SOURCES as $key => $label) {
            $status[$key] = array('included' => in_array($key, $sources, true), 'status' => 'skipped', 'count' => 0, 'label' => $label);
        }

        if ($status['federal_holidays']['included']) {
            $holidays = self::us_holidays($dates);
            foreach ($dates as $date) {
                if (isset($holidays[$date])) {
                    $suggestions[] = array('date' => $date, 'source' => 'federal_holidays', 'source_label' => self::EXCLUSION_SOURCES['federal_holidays'],
                        'reason' => $holidays[$date] . ' (check the school calendar)');
                }
            }
            $status['federal_holidays']['status'] = 'ok';
        }

        if ($status['calendar']['included']) {
            foreach (self::calendar_conflicts($s, $dates, $own_id) as $c) {
                $suggestions[] = array('date' => $c['date'], 'source' => 'calendar', 'source_label' => 'Calendar: ' . $c['calendar'],
                    'reason' => $c['kind'] === 'clash'
                        ? sprintf('Clashes with "%s" %s–%s', $c['title'], $c['start'], $c['end'])
                        : sprintf('All-day event "%s"', $c['title']),
                    'event_id' => $c['event_id']);
                if ($c['kind'] === 'clash') {
                    $overlaps[] = array_intersect_key($c, array_flip(array('date', 'event_id', 'title', 'start', 'end', 'calendar')));
                }
            }
            $status['calendar']['status'] = 'ok';
        }

        if ($status['district']['included']) {
            if (!class_exists('Azure_Calendar_District_Feed')) {
                $status['district']['status'] = 'unavailable';
            } else {
                $feed = Azure_Calendar_District_Feed::events();
                $status['district']['status'] = $feed['status'];
                if ($feed['message'] !== '') {
                    $status['district']['message'] = $feed['message'];
                }
                if ($feed['status'] === 'error') {
                    $warnings[] = 'District calendar skipped: ' . $feed['message'] . ' The other sources still apply.';
                }
                foreach ($feed['events'] as $event) {
                    for ($d = $event['start']; $d <= $event['end']; $d = gmdate('Y-m-d', strtotime($d . ' 12:00:00 UTC') + DAY_IN_SECONDS)) {
                        if (isset($wanted[$d])) {
                            $suggestions[] = array('date' => $d, 'source' => 'district', 'source_label' => self::EXCLUSION_SOURCES['district'],
                                'reason' => $event['summary'], 'likely_no_school' => $event['likely_no_school']);
                        }
                    }
                }
            }
        }

        foreach ($suggestions as $row) {
            $status[$row['source']]['count']++;
        }
        $order = array_flip(array_keys(self::EXCLUSION_SOURCES));
        usort($suggestions, function ($a, $b) use ($order) {
            return strcmp($a['date'], $b['date']) ?: ($order[$a['source']] <=> $order[$b['source']]);
        });
        return array('suggestions' => $suggestions, 'sources' => $status, 'overlaps' => $overlaps, 'warnings' => $warnings);
    }

    /**
     * Events already in WordPress from any mapped calendar that clash with
     * an occurrence's time, or cover its date as an all-day / multi-day event.
     *
     * @return array<int,array{date:string,event_id:int,title:string,calendar:string,start:string,end:string,kind:string}>
     */
    private static function calendar_conflicts(array $s, array $dates, $own_series_id) {
        if (empty($dates) || empty($s['start_time']) || empty($s['end_time']) || !function_exists('get_posts') || !class_exists('Azure_Calendar_Mapping_Manager')) {
            return array();
        }
        $wanted = array_flip($dates);
        $wp_tz = new DateTimeZone(azure_wp_timezone_string() ?: 'UTC');
        $series_tz = new DateTimeZone($s['timezone'] ?: self::DEFAULT_TIMEZONE);
        $calendars = array();
        foreach ((array) (new Azure_Calendar_Mapping_Manager())->get_all_mappings() as $m) {
            $calendars[(string) $m->outlook_calendar_id] = Azure_Calendar_Mapping_Manager::mapping_label($m);
        }
        $first = reset($dates);
        $last = end($dates);
        $out = array();
        foreach ($calendars as $calendar_id => $calendar_name) {
            $ids = get_posts(array(
                'post_type'      => 'pta_event',
                'post_status'    => array('publish', 'future', 'private'),
                'posts_per_page' => -1,
                'fields'         => 'ids',
                'no_found_rows'  => true,
                'meta_key'       => '_outlook_calendar_id',
                'meta_value'     => (string) $calendar_id,
                'meta_query'     => array(array(
                    'key'     => '_EventStartDate',
                    'value'   => array(gmdate('Y-m-d', strtotime($first . ' -14 days')) . ' 00:00:00', $last . ' 23:59:59'),
                    'compare' => 'BETWEEN',
                    'type'    => 'DATETIME',
                )),
            ));
            foreach ((array) $ids as $post_id) {
                if ($own_series_id && (int) get_post_meta($post_id, '_pta_series_id', true) === (int) $own_series_id) {
                    continue;
                }
                $start = (string) get_post_meta($post_id, '_EventStartDate', true);
                $end = (string) get_post_meta($post_id, '_EventEndDate', true) ?: $start;
                if ($start === '') {
                    continue;
                }
                try {
                    $ev_start = new DateTime($start, $wp_tz);
                    $ev_end = new DateTime($end, $wp_tz);
                } catch (\Throwable $e) {
                    continue;
                }
                $ev_start->setTimezone($series_tz);
                $ev_end->setTimezone($series_tz);
                $title = function_exists('get_the_title') ? (string) get_the_title($post_id) : '';
                $all_day = get_post_meta($post_id, '_EventAllDay', true) === 'yes' || ($ev_end->getTimestamp() - $ev_start->getTimestamp()) >= 23 * HOUR_IN_SECONDS;
                $row = array('event_id' => (int) $post_id, 'title' => $title, 'calendar' => $calendar_name, 'start' => $ev_start->format('H:i'), 'end' => $ev_end->format('H:i'));
                if ($all_day) {
                    $last_day = $ev_end->format('Y-m-d');
                    if ($ev_end->format('H:i') === '00:00' && $last_day > $ev_start->format('Y-m-d')) {
                        $last_day = gmdate('Y-m-d', strtotime($last_day . ' 12:00:00 UTC') - DAY_IN_SECONDS);
                    }
                    for ($d = $ev_start->format('Y-m-d'); $d <= $last_day; $d = gmdate('Y-m-d', strtotime($d . ' 12:00:00 UTC') + DAY_IN_SECONDS)) {
                        if (isset($wanted[$d])) {
                            $out[] = $row + array('date' => $d, 'kind' => 'all_day');
                        }
                    }
                    continue;
                }
                $date = $ev_start->format('Y-m-d');
                if (isset($wanted[$date]) && $ev_start->format('H:i') < $s['end_time'] && $ev_end->format('H:i') > $s['start_time']) {
                    $out[] = $row + array('date' => $date, 'kind' => 'clash');
                }
            }
        }
        usort($out, function ($a, $b) {
            return strcmp($a['date'] . $a['start'], $b['date'] . $b['start']);
        });
        return $out;
    }

    /**
     * US federal holidays (observed dates are not shifted) for the years
     * covering $dates.
     *
     * @param string[] $dates
     * @return array<string,string> Y-m-d => name
     */
    public static function us_holidays(array $dates) {
        $years = array();
        foreach ($dates as $date) {
            $years[(int) substr((string) $date, 0, 4)] = true;
        }
        $out = array();
        foreach (array_keys($years) as $y) {
            $nth = function ($phrase) use ($y) {
                return (new DateTimeImmutable($phrase . ' ' . $y, new DateTimeZone('UTC')))->format('Y-m-d');
            };
            $list = array(
                sprintf('%04d-01-01', $y)          => "New Year's Day",
                $nth('third monday of january')    => 'Martin Luther King Jr. Day',
                $nth('third monday of february')   => "Presidents' Day",
                $nth('last monday of may')         => 'Memorial Day',
                sprintf('%04d-06-19', $y)          => 'Juneteenth',
                sprintf('%04d-07-04', $y)          => 'Independence Day',
                $nth('first monday of september')  => 'Labor Day',
                $nth('second monday of october')   => "Indigenous Peoples' Day / Columbus Day",
                sprintf('%04d-11-11', $y)          => 'Veterans Day',
                $nth('fourth thursday of november') => 'Thanksgiving Day',
                sprintf('%04d-12-25', $y)          => 'Christmas Day',
            );
            $out += $list;
        }
        return $out;
    }

    /**
     * "Every 2 weeks on Monday, Friday" style summary.
     */
    public static function describe_pattern(array $s) {
        $every = (int) $s['pattern_interval'];
        $days = array_map('ucfirst', (array) $s['days_of_week']);
        switch ($s['pattern_type']) {
            case 'absoluteMonthly':
                $unit = $every === 1 ? __('Monthly', 'azure-plugin') : sprintf(__('Every %d months', 'azure-plugin'), $every);
                return sprintf(__('%1$s on day %2$d', 'azure-plugin'), $unit, (int) $s['day_of_month']);
            case 'relativeMonthly':
                $unit = $every === 1 ? __('Monthly', 'azure-plugin') : sprintf(__('Every %d months', 'azure-plugin'), $every);
                return sprintf(__('%1$s on the %2$s %3$s', 'azure-plugin'), $unit, $s['week_index'], implode(', ', $days));
            case 'weekly':
                $unit = $every === 1 ? __('Weekly', 'azure-plugin') : sprintf(__('Every %d weeks', 'azure-plugin'), $every);
                return sprintf(__('%1$s on %2$s', 'azure-plugin'), $unit, implode(', ', $days));
            default:
                return (string) $s['pattern_type'];
        }
    }

    // ---------------------------------------------------------------
    // Misc
    // ---------------------------------------------------------------

    /**
     * Read-only permission check for a calendar mapping.
     */
    public function check_access($mapping_id) {
        $target = self::resolve_target($mapping_id);
        if (is_wp_error($target)) {
            return array('ok' => false, 'message' => $target->get_error_message(), 'roles' => array(), 'has_role' => false);
        }
        return $this->graph->check_access($target['mailbox'], $target['calendar_id']);
    }

    private function lock($id) {
        $key = 'azure_calendar_series_lock_' . (int) $id;
        if (get_transient($key)) {
            return false;
        }
        set_transient($key, 1, 2 * MINUTE_IN_SECONDS);
        return true;
    }

    private function unlock($id) {
        delete_transient('azure_calendar_series_lock_' . (int) $id);
    }

    private function log($action, $id, array $details, $status = 'success') {
        Azure_Logger::info("Calendar Series: {$action} #{$id}", 'Calendar');
        if (class_exists('Azure_Database')) {
            Azure_Database::log_activity('calendar', $action, 'series', (string) $id, $details, $status);
        }
    }
}
