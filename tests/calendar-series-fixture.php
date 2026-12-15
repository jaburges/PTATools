<?php
/**
 * Shared fixture for the calendar series tests: an in-memory post store,
 * a $wpdb that answers the sync engine's postmeta joins, and a fake
 * Exchange mailbox behind Azure_Calendar_Series_Graph::send().
 *
 * The fake mailbox models the Exchange behaviour the feature depends on:
 * occurrence IDs embed the occurrence's start time, so rewriting the
 * schedule gives every date a new ID; rewriting the schedule also brings
 * back deleted dates and throws away single-date exceptions.
 */

require_once __DIR__ . '/wp-shim.php';

if (!defined('AZURE_PLUGIN_PATH')) {
    define('AZURE_PLUGIN_PATH', dirname(__DIR__) . '/Azure Plugin/');
}

WP_Shim::$timezone = 'America/Los_Angeles';

if (!function_exists('azure_wp_timezone_string')) {
    function azure_wp_timezone_string() { return WP_Shim::$timezone; }
}
function sanitize_text_field($v) { return trim(strip_tags((string) $v)); }
function sanitize_textarea_field($v) { return trim(strip_tags((string) $v)); }
function sanitize_email($v) { return strtolower(trim((string) $v)); }
function is_email($v) { return (bool) filter_var($v, FILTER_VALIDATE_EMAIL); }
function esc_url_raw($v) { return (string) $v; }
function wp_strip_all_tags($v) { return trim(strip_tags((string) $v)); }
function wp_kses($v, $allowed = array()) { return strip_tags((string) $v); }
function wp_generate_uuid4() { return sprintf('%04x%04x-0000-4000-8000-%012x', mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand()); }
function get_current_user_id() { return 1; }
function delete_post_meta($id, $key) { unset(WP_Shim::$post_meta[$id][$key]); return true; }
function taxonomy_exists($t) { return true; }
function wp_set_object_terms($id, $terms, $tax, $append = false) { $GLOBALS['sp_terms'][$id] = (array) $terms; return true; }
function wp_get_object_terms($id, $tax, $args = array()) { return $GLOBALS['sp_terms'][$id] ?? array(); }

$GLOBALS['sp_posts'] = array();
$GLOBALS['sp_terms'] = array();
$GLOBALS['sp_next_post'] = 1000;

function wp_insert_post($data, $wp_error = false) {
    $id = $GLOBALS['sp_next_post']++;
    $GLOBALS['sp_posts'][$id] = array(
        'post_type'    => $data['post_type'] ?? 'post',
        'post_status'  => $data['post_status'] ?? 'publish',
        'post_title'   => $data['post_title'] ?? '',
        'post_content' => $data['post_content'] ?? '',
    );
    return $id;
}
function wp_update_post($data, $wp_error = false) {
    $id = (int) $data['ID'];
    foreach (array('post_type', 'post_status', 'post_title', 'post_content') as $k) {
        if (isset($data[$k])) {
            $GLOBALS['sp_posts'][$id][$k] = $data[$k];
        }
    }
    return $id;
}
function get_post_status($id) { return $GLOBALS['sp_posts'][(int) $id]['post_status'] ?? false; }
function get_post_type($id) { return $GLOBALS['sp_posts'][(int) $id]['post_type'] ?? false; }
function get_post($id) {
    $p = $GLOBALS['sp_posts'][(int) $id] ?? null;
    return $p ? (object) array_merge(array('ID' => (int) $id), $p) : null;
}
function get_the_title($id) { return $GLOBALS['sp_posts'][(int) $id]['post_title'] ?? ''; }
function wp_trash_post($id) {
    $id = (int) $id;
    if (!isset($GLOBALS['sp_posts'][$id]) || $GLOBALS['sp_posts'][$id]['post_status'] === 'trash') {
        return false;
    }
    $GLOBALS['sp_posts'][$id]['post_status'] = 'trash';
    // Mirrors Azure_Volunteer_Signup::on_event_trashed, hooked to wp_trash_post.
    Azure_Volunteer_Signup::delete_sheets_for_event($id);
    return get_post($id);
}
function wp_untrash_post($id) {
    $id = (int) $id;
    $GLOBALS['sp_posts'][$id]['post_status'] = 'draft';
    // Mirrors Azure_Volunteer_Signup::on_event_untrashed.
    Azure_Volunteer_Signup::set_instance_status_for_event($id, 'open');
    Azure_Volunteer_Signup::on_event_synced($id);
    return get_post($id);
}
function get_posts($args = array()) {
    $type = $args['post_type'] ?? 'post';
    $status = $args['post_status'] ?? 'publish';
    $statuses = $status === 'any' ? null : (array) $status;
    $out = array();
    foreach ($GLOBALS['sp_posts'] as $id => $p) {
        if ($p['post_type'] !== $type) continue;
        if ($statuses !== null && !in_array($p['post_status'], $statuses, true)) continue;
        if ($statuses === null && $p['post_status'] === 'trash') continue;
        if (isset($args['meta_key']) && (string) get_post_meta($id, $args['meta_key'], true) !== (string) ($args['meta_value'] ?? '')) continue;
        $out[] = $id;
    }
    $limit = (int) ($args['posts_per_page'] ?? -1);
    return $limit > 0 ? array_slice($out, 0, $limit) : $out;
}

/** Live (non-trash) pta_event post IDs. */
function sp_live_events() {
    return get_posts(array('post_type' => 'pta_event', 'post_status' => array('publish', 'draft', 'future', 'private', 'pending'), 'posts_per_page' => -1));
}

require_once AZURE_PLUGIN_PATH . 'includes/class-calendar-connections.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-calendar-auth.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-calendar-graph-api.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-calendar-mapping-manager.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-calendar-sync-engine.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-calendar-series-graph.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-calendar-series-manager.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-volunteer-signup.php';

class Series_Test_WPDB extends Fake_WPDB {
    public function get_col($sql, $x = 0) {
        if (stripos($sql, 'SHOW COLUMNS') !== false) {
            return null;
        }
        $args = $this->prepare_args;
        $this->prepare_args = array();
        if (strpos($sql, 'pm.meta_key = %s') !== false) {
            list($key, $value, $cal, $type) = $args;
            $out = array();
            foreach ($GLOBALS['sp_posts'] as $id => $p) {
                if ($p['post_type'] === $type && $p['post_status'] !== 'trash'
                    && (string) get_post_meta($id, $key, true) === (string) $value
                    && (string) get_post_meta($id, '_outlook_calendar_id', true) === (string) $cal) {
                    $out[] = $id;
                }
            }
            return $out;
        }
        return array();
    }

    public function get_var($sql) {
        if (strpos($sql, "pm.meta_key = '_outlook_event_id'") !== false) {
            list($value, $type) = $this->prepare_args;
            $this->prepare_args = array();
            foreach ($GLOBALS['sp_posts'] as $id => $p) {
                if ($p['post_type'] === $type && (string) get_post_meta($id, '_outlook_event_id', true) === (string) $value) {
                    return $id;
                }
            }
            return null;
        }
        return parent::get_var($sql);
    }

    public function get_results($sql, $output = null) {
        if (strpos($sql, 'AS outlook_calendar_id') !== false) {
            list($type, $cal, $from, $until) = $this->prepare_args;
            $this->prepare_args = array();
            $rows = array();
            foreach ($GLOBALS['sp_posts'] as $id => $p) {
                $start = (string) get_post_meta($id, '_EventStartDate', true);
                $oeid = (string) get_post_meta($id, '_outlook_event_id', true);
                if ($p['post_type'] === $type && in_array($p['post_status'], array('publish', 'future', 'draft', 'private'), true)
                    && (string) get_post_meta($id, '_outlook_calendar_id', true) === (string) $cal
                    && $oeid !== '' && $start >= $from && $start <= $until) {
                    $rows[] = (object) array('ID' => $id, 'outlook_calendar_id' => $cal, 'outlook_event_id' => $oeid, 'start_date' => $start);
                }
            }
            return $rows;
        }
        if (strpos($sql, 'is_template = 1') !== false && strpos($sql, 'series_key IN') !== false) {
            $keys = $this->prepare_args;
            $this->prepare_args = array();
            $rows = array();
            foreach (parent::get_results($sql) as $row) {
                if (!empty($row->is_template) && ($row->status ?? '') !== 'trashed' && in_array($row->series_key ?? '', $keys, true)) {
                    $rows[] = $row;
                }
            }
            return $rows;
        }
        $this->prepare_args = array();
        return parent::get_results($sql, $output);
    }

    public function query($sql) { return 0; }
}

/**
 * Fake mailbox. Weekly patterns only, which is all the scenarios use.
 */
class Fake_Exchange {
    public $masters = array();
    public $calls = array();
    public $forbid = false;
    private $next = 1;

    public function handle($method, $url, array $body) {
        $this->calls[] = array('method' => $method, 'url' => $url, 'body' => $body);
        if ($this->forbid) {
            return array(403, array('error' => array('code' => 'ErrorAccessDenied', 'message' => 'Access is denied. Check credentials and try again.')));
        }
        $path = parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        if ($method === 'POST' && preg_match('~/calendars/[^/]+/events$~', $path)) {
            $id = 'M' . $this->next++;
            $this->masters[$id] = array('event' => $body, 'deleted' => array(), 'exceptions' => array(), 'rev' => 1);
            return array(201, array('id' => $id, 'iCalUId' => 'uid-' . $id));
        }
        if (!preg_match('~/events/([^/]+)(/instances)?$~', $path, $m)) {
            return array(400, array('error' => array('code' => 'BadRequest', 'message' => 'Unexpected ' . $path)));
        }
        $id = rawurldecode($m[1]);
        if (!empty($m[2])) {
            if (!isset($this->masters[$id])) {
                return array(404, array('error' => array('code' => 'ErrorItemNotFound', 'message' => 'Not found')));
            }
            return array(200, array('value' => $this->instances($id, $query['startDateTime'], $query['endDateTime'])));
        }
        if (isset($this->masters[$id])) {
            if ($method === 'PATCH') {
                if (isset($body['recurrence']) || isset($body['start'])) {
                    $this->masters[$id]['deleted'] = array();
                    $this->masters[$id]['exceptions'] = array();
                    $this->masters[$id]['rev']++;
                }
                $this->masters[$id]['event'] = array_merge($this->masters[$id]['event'], $body);
                return array(200, array('id' => $id));
            }
            if ($method === 'DELETE') {
                unset($this->masters[$id]);
                return array(204, array());
            }
            if ($method === 'GET') {
                return array(200, array_merge(array('id' => $id), $this->masters[$id]['event']));
            }
        }
        foreach ($this->masters as $mid => $master) {
            foreach ($this->all_dates($mid) as $date) {
                if ($this->occurrence_id($mid, $date) === $id && $method === 'DELETE') {
                    $this->masters[$mid]['deleted'][$date] = true;
                    return array(204, array());
                }
            }
        }
        return array(404, array('error' => array('code' => 'ErrorItemNotFound', 'message' => 'Not found')));
    }

    public function all_dates($mid) {
        $e = $this->masters[$mid]['event'];
        $p = $e['recurrence']['pattern'];
        $r = $e['recurrence']['range'];
        $days = array_flip($p['daysOfWeek']);
        $names = array('sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday');
        $out = array();
        $d = new DateTime($r['startDate']);
        $first_week = (clone $d)->modify('-' . $d->format('w') . ' days');
        while ($d->format('Y-m-d') <= $r['endDate']) {
            $week = (clone $d)->modify('-' . $d->format('w') . ' days');
            $n = (int) round(($week->getTimestamp() - $first_week->getTimestamp()) / 604800);
            if (isset($days[$names[(int) $d->format('w')]]) && $n % (int) $p['interval'] === 0) {
                $out[] = $d->format('Y-m-d');
            }
            $d->modify('+1 day');
        }
        return $out;
    }

    public function occurrence_id($mid, $date) {
        return 'OCC_' . $mid . '_' . $date . 'T' . substr($this->masters[$mid]['event']['start']['dateTime'], 11, 5);
    }

    /** Edit one date in Outlook (a single-occurrence exception). */
    public function make_exception($mid, $date, array $fields) {
        $this->masters[$mid]['exceptions'][$date] = $fields;
    }

    /** Delete one date in Outlook. */
    public function delete_in_outlook($mid, $date) {
        $this->masters[$mid]['deleted'][$date] = true;
    }

    public function instances($mid, $from = '1970-01-01T00:00:00Z', $until = '2100-01-01T00:00:00Z') {
        $e = $this->masters[$mid]['event'];
        $tz = new DateTimeZone('America/Los_Angeles');
        $out = array();
        foreach ($this->all_dates($mid) as $date) {
            if (!empty($this->masters[$mid]['deleted'][$date])) {
                continue;
            }
            $start = new DateTime($date . ' ' . substr($e['start']['dateTime'], 11, 8), $tz);
            $end = new DateTime($date . ' ' . substr($e['end']['dateTime'], 11, 8), $tz);
            $utc = (clone $start)->setTimezone(new DateTimeZone('UTC'));
            $iso = $utc->format('Y-m-d\TH:i:s\Z');
            if ($iso < $from || $iso >= $until) {
                continue;
            }
            $ex = $this->masters[$mid]['exceptions'][$date] ?? null;
            $out[] = array(
                'id'             => $this->occurrence_id($mid, $date),
                'subject'        => $ex['subject'] ?? $e['subject'],
                'start'          => array('dateTime' => $start->format('Y-m-d\TH:i:s.0000000'), 'timeZone' => 'Pacific Standard Time'),
                'end'            => array('dateTime' => $end->format('Y-m-d\TH:i:s.0000000'), 'timeZone' => 'Pacific Standard Time'),
                'location'       => array('displayName' => $ex['location'] ?? ($e['location']['displayName'] ?? '')),
                'isAllDay'       => false,
                'isCancelled'    => false,
                'seriesMasterId' => $mid,
                'type'           => $ex ? 'exception' : 'occurrence',
                'iCalUId'        => 'uid-' . $mid . '-' . $date . '-r' . $this->masters[$mid]['rev'],
                'originalStart'  => $iso,
            );
        }
        return $out;
    }

    /** calendarView for a pull sync: every master's live instances. */
    public function calendar_view() {
        $all = array();
        foreach (array_keys($this->masters) as $mid) {
            $all = array_merge($all, $this->instances($mid));
        }
        return $all;
    }

    public function count_calls($method, $needle = '') {
        $n = 0;
        foreach ($this->calls as $c) {
            if ($c['method'] === $method && ($needle === '' || strpos($c['url'], $needle) !== false)) {
                $n++;
            }
        }
        return $n;
    }

    public function last_call($method) {
        for ($i = count($this->calls) - 1; $i >= 0; $i--) {
            if ($this->calls[$i]['method'] === $method) {
                return $this->calls[$i];
            }
        }
        return null;
    }
}

class Fake_Series_Auth {
    public $token;
    public $error = null;
    public function __construct($roles = array('Calendars.ReadWrite')) {
        $this->token = 'eyJhbGciOiJub25lIn0.' . rtrim(strtr(base64_encode(json_encode(array('roles' => $roles))), '+/', '-_'), '=') . '.sig';
    }
    public function get_app_access_token($force = false) { return $this->error === null ? $this->token : false; }
    public function get_last_app_token_error() { return $this->error; }
}

/** The fake mailbox is wired in at the transport seam. */
class Test_Series_Graph extends Azure_Calendar_Series_Graph {
    public $exchange;
    public function __construct($auth, Fake_Exchange $exchange) {
        parent::__construct($auth);
        $this->exchange = $exchange;
    }
    protected function send($url, array $args) {
        $body = isset($args['body']) ? json_decode($args['body'], true) : array();
        list($code, $data) = $this->exchange->handle($args['method'], $url, (array) $body);
        return array('code' => $code, 'body' => $data ? json_encode($data) : '', 'headers' => array());
    }
}

/** Pull-sync Graph client that reads the fake mailbox's calendarView. */
class Fake_Pull_GraphAPI extends Azure_Calendar_GraphAPI {
    public $exchange;
    public function get_calendar_events($calendar_id, $start_date = null, $end_date = null, $max_events = null, $force_refresh = false, $user_email = null, $mailbox_email = null) {
        $extra = $GLOBALS['sp_extra_outlook_events'] ?? array();
        return $this->process_events(array_merge($this->exchange->calendar_view(), $extra));
    }
    public function get_last_fetch_error() { return null; }
}

/**
 * Fresh world: database, posts, fake mailbox, manager.
 *
 * @return array{wpdb:Series_Test_WPDB,exchange:Fake_Exchange,manager:Azure_Calendar_Series_Manager,graph:Test_Series_Graph,auth:Fake_Series_Auth}
 */
function series_world($roles = array('Calendars.ReadWrite')) {
    global $wpdb;
    WP_Shim::$post_meta = array();
    WP_Shim::$logs = array();
    WP_Shim::$transients = array();
    $GLOBALS['sp_posts'] = array();
    $GLOBALS['sp_terms'] = array();
    $GLOBALS['sp_extra_outlook_events'] = array();
    $wpdb = new Series_Test_WPDB();
    $wpdb->tables['wp_azure_calendar_mappings'] = array(array(
        'id'                    => 1,
        'outlook_calendar_id'   => 'CAL-W',
        'mailbox_email'         => 'watchdogscalendar@wilderptsa.net',
        'outlook_calendar_name' => 'Calendar',
        'category_name'         => 'WatchDOGS',
        'mapping_mode'          => 'single',
    ));
    $wpdb->tables['wp_azure_calendar_series'] = array();
    $wpdb->tables['wp_azure_volunteer_sheets'] = array();
    $wpdb->tables['wp_azure_volunteer_activities'] = array();
    $wpdb->tables['wp_azure_volunteer_signups'] = array();
    Azure_Calendar_Series_Manager::flush_cache();

    $exchange = new Fake_Exchange();
    $auth = new Fake_Series_Auth($roles);
    $graph = new Test_Series_Graph($auth, $exchange);
    $manager = new Azure_Calendar_Series_Manager($graph, new Azure_Calendar_Sync_Engine(false), new Azure_Calendar_GraphAPI());
    return array('wpdb' => $wpdb, 'exchange' => $exchange, 'manager' => $manager, 'graph' => $graph, 'auth' => $auth);
}

/** WatchDOGS Fridays, Jan 8 – Feb 26 2027 (eight Fridays), two excluded. */
function watchdogs_input(array $over = array()) {
    return array_merge(array(
        'title'          => 'WatchDOGS morning',
        'description'    => 'Dads and father figures at drop-off.',
        'mapping_id'     => 1,
        'category_name'  => '',
        'location'       => 'Front entrance',
        'timezone'       => 'America/Los_Angeles',
        'pattern_type'   => 'weekly',
        'pattern_interval' => 1,
        'days_of_week'   => array('friday'),
        'start_date'     => '2027-01-08',
        'end_date'       => '2027-02-26',
        'start_time'     => '07:45',
        'end_time'       => '08:45',
        'excluded_dates' => "2027-01-22\n2027-02-12",
    ), $over);
}

/** Post for the series occurrence on a local date, or 0. */
function sp_post_on($date) {
    foreach (sp_live_events() as $id) {
        if (substr((string) get_post_meta($id, '_EventStartDate', true), 0, 10) === $date) {
            return $id;
        }
    }
    return 0;
}

/** Add a volunteer series template for a master and spawn its dated sheets. */
function sp_add_volunteer_template($calendar_id, $master) {
    global $wpdb;
    $key = Azure_Volunteer_Signup::build_series_key($calendar_id, $master, '');
    $wpdb->insert('wp_azure_volunteer_sheets', array(
        'title' => 'WatchDOGS volunteers', 'description' => '', 'is_template' => 1, 'template_id' => 0,
        'pta_event_id' => 0, 'series_key' => $key, 'status' => 'open', 'outlook_calendar_id' => $calendar_id, 'created_by' => 1,
    ));
    $template_id = $wpdb->insert_id;
    $wpdb->insert('wp_azure_volunteer_activities', array(
        'sheet_id' => $template_id, 'name' => 'Greeter', 'description' => '', 'spots_needed' => 2, 'slot_start' => '', 'slot_end' => '', 'sort_order' => 0,
    ));
    Azure_Volunteer_Signup::apply_template_to_matching_events(Azure_Volunteer_Signup::get_sheet($template_id));
    return $template_id;
}

/** Dated (non-template) sheets: event_id => [sheet ids]. */
function sp_sheets_by_event() {
    global $wpdb;
    $out = array();
    foreach ($wpdb->tables['wp_azure_volunteer_sheets'] as $row) {
        if (empty($row['is_template'])) {
            $out[(int) $row['pta_event_id']][] = (int) $row['id'];
        }
    }
    ksort($out);
    return $out;
}

function sp_sign_up_on_event($event_id, $user_id) {
    global $wpdb;
    foreach (Azure_Volunteer_Signup::get_sheets_for_event($event_id) as $sheet) {
        if ((int) $sheet->pta_event_id !== (int) $event_id) continue;
        foreach (Azure_Volunteer_Signup::activities_for_sheet((int) $sheet->id) as $act) {
            $wpdb->insert('wp_azure_volunteer_signups', array('activity_id' => (int) $act->id, 'user_id' => $user_id, 'party_size' => 1));
            return (int) $act->id;
        }
    }
    return 0;
}

function sp_pull_sync(Fake_Exchange $exchange) {
    $engine = new Azure_Calendar_Sync_Engine(false);
    $pull = new Fake_Pull_GraphAPI();
    $pull->exchange = $exchange;
    write_private($engine, 'graph_api', $pull);
    $mapping = (new Azure_Calendar_Mapping_Manager())->get_mapping_by_id(1);
    return $engine->sync_single_calendar('CAL-W', $mapping, '2026-12-01T00:00:00Z', '2027-12-01T00:00:00Z', 'jamie@wilderptsa.net', 'watchdogscalendar@wilderptsa.net');
}
