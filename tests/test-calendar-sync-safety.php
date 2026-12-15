<?php
/**
 * Calendar sync must not destroy events or volunteer sign-ups when Graph
 * fails (issue #87):
 *   - a failed fetch writes, trashes and purges nothing and counts as an error;
 *   - a prune larger than the safety cap is skipped and reported;
 *   - an event the sync trashed is restored when Outlook lists it again,
 *     while an event an admin trashed stays in the trash;
 *   - sign-up sheets go to the trash with their event and come back with it.
 *
 * Run: php tests/test-calendar-sync-safety.php
 */

require_once __DIR__ . '/wp-shim.php';

$GLOBALS['pta_test_filters'] = array();
if (!function_exists('apply_filters')) {
    function apply_filters($hook, $value, ...$args) {
        return array_key_exists($hook, $GLOBALS['pta_test_filters'])
            ? $GLOBALS['pta_test_filters'][$hook]
            : $value;
    }
}
if (!function_exists('azure_wp_timezone_string')) {
    function azure_wp_timezone_string() {
        return 'UTC';
    }
}

// ---------------------------------------------------------------------------
// In-memory posts. wp_trash_post / wp_untrash_post call the volunteer hooks
// the way core fires wp_trash_post / untrashed_post.
// ---------------------------------------------------------------------------

$GLOBALS['pta_posts'] = array();
$GLOBALS['pta_next_post_id'] = 100;

function pta_volunteer_hooks() {
    static $instance = null;
    if ($instance === null) {
        $instance = (new ReflectionClass('Azure_Volunteer_Signup'))->newInstanceWithoutConstructor();
    }
    return $instance;
}

function get_post_status($id) {
    return isset($GLOBALS['pta_posts'][(int) $id]) ? $GLOBALS['pta_posts'][(int) $id]['post_status'] : false;
}
function get_post_type($id) {
    return isset($GLOBALS['pta_posts'][(int) $id]) ? $GLOBALS['pta_posts'][(int) $id]['post_type'] : false;
}
function get_post($id) {
    return isset($GLOBALS['pta_posts'][(int) $id]) ? (object) ($GLOBALS['pta_posts'][(int) $id] + array('ID' => (int) $id)) : null;
}
function get_the_title($id) {
    return isset($GLOBALS['pta_posts'][(int) $id]) ? $GLOBALS['pta_posts'][(int) $id]['post_title'] : '';
}
function wp_insert_post($data, $wp_error = false) {
    $id = $GLOBALS['pta_next_post_id']++;
    $GLOBALS['pta_posts'][$id] = array(
        'post_type'   => $data['post_type'],
        'post_status' => $data['post_status'],
        'post_title'  => $data['post_title'],
    );
    return $id;
}
function wp_update_post($data, $wp_error = false) {
    $id = (int) $data['ID'];
    foreach (array('post_type', 'post_status', 'post_title') as $key) {
        if (isset($data[$key])) {
            $GLOBALS['pta_posts'][$id][$key] = $data[$key];
        }
    }
    return $id;
}
function wp_trash_post($id) {
    $id = (int) $id;
    if (get_post_status($id) === false || get_post_status($id) === 'trash') {
        return false;
    }
    pta_volunteer_hooks()->on_event_trashed($id);
    update_post_meta($id, '_wp_trash_meta_status', $GLOBALS['pta_posts'][$id]['post_status']);
    update_post_meta($id, '_wp_trash_meta_time', (string) (1700000000 + $GLOBALS['pta_trash_clock']++));
    $GLOBALS['pta_posts'][$id]['post_status'] = 'trash';
    return (object) array('ID' => $id);
}
$GLOBALS['pta_trash_clock'] = 0;
function wp_untrash_post($id) {
    $id = (int) $id;
    if (get_post_status($id) !== 'trash') {
        return false;
    }
    $GLOBALS['pta_posts'][$id]['post_status'] = 'draft';
    delete_post_meta($id, '_wp_trash_meta_status');
    delete_post_meta($id, '_wp_trash_meta_time');
    pta_volunteer_hooks()->on_event_untrashed($id);
    return (object) array('ID' => $id);
}
function delete_post_meta($id, $key) {
    unset(WP_Shim::$post_meta[(int) $id][$key]);
    return true;
}
function sanitize_email($e) { return (string) $e; }
function sanitize_text_field($s) { return (string) $s; }
function esc_url_raw($u) { return (string) $u; }
function taxonomy_exists($t) { return false; }

require_once dirname(__DIR__) . '/Azure Plugin/includes/class-volunteer-signup.php';
require_once dirname(__DIR__) . '/Azure Plugin/includes/class-calendar-graph-api.php';
require_once dirname(__DIR__) . '/Azure Plugin/includes/class-calendar-sync-engine.php';

/**
 * Fake_WPDB plus the two joined post/meta queries the sync engine runs
 * (find_event_by_outlook_id and plan_prune), answered from the posts above.
 */
class Sync_Test_WPDB extends Fake_WPDB {
    private $last_args = array();

    public function get_col($sql, $x = 0) {
        return array('id', 'is_template', 'template_id', 'series_key', 'outlook_calendar_id', 'status');
    }

    public function prepare($sql, ...$args) {
        $this->last_args = (count($args) === 1 && is_array($args[0])) ? $args[0] : $args;
        return parent::prepare($sql, ...$args);
    }

    public function get_var($sql) {
        if (strpos($sql, "pm.meta_key = '_outlook_event_id'") !== false) {
            list($outlook_id, $post_type) = $this->last_args;
            $this->prepare_args = array();
            $match = array();
            foreach ($GLOBALS['pta_posts'] as $id => $post) {
                if ($post['post_type'] === $post_type && (string) get_post_meta($id, '_outlook_event_id', true) === (string) $outlook_id) {
                    $match[$id] = $post['post_status'] === 'trash' ? 1 : 0;
                }
            }
            if (!$match) {
                return null;
            }
            asort($match);
            return (string) array_key_first($match);
        }
        return parent::get_var($sql);
    }

    public function get_results($sql, $output = null) {
        if (strpos($sql, 'AS outlook_event_id') !== false) {
            list($post_type, $calendar_id, $start, $end) = $this->last_args;
            $this->prepare_args = array();
            $rows = array();
            foreach ($GLOBALS['pta_posts'] as $id => $post) {
                $oeid  = (string) get_post_meta($id, '_outlook_event_id', true);
                $begin = (string) get_post_meta($id, '_EventStartDate', true);
                if ($post['post_type'] === $post_type
                    && in_array($post['post_status'], array('publish', 'future', 'draft', 'private'), true)
                    && (string) get_post_meta($id, '_outlook_calendar_id', true) === (string) $calendar_id
                    && $oeid !== '' && $begin >= $start && $begin <= $end) {
                    $rows[] = (object) array('ID' => $id, 'outlook_calendar_id' => $calendar_id, 'outlook_event_id' => $oeid, 'start_date' => $begin);
                }
            }
            return $rows;
        }
        $rows = parent::get_results($sql, $output);
        if (strpos($sql, 'is_template = 1') !== false) {
            $this->prepare_args = array();
            $rows = array_values(array_filter($rows, function ($r) { return !empty($r->is_template); }));
        }
        return $rows;
    }
}

/** Stands in for Azure_Calendar_GraphAPI: returns canned events or a canned failure. */
class Sync_Test_Graph {
    public $events = array();
    public $error = null;
    public $truncated = false;
    public function get_calendar_events() { return $this->error === null ? $this->events : array(); }
    public function get_last_fetch_error() { return $this->error; }
    public function is_last_fetch_truncated() { return $this->truncated; }
}

const CAL = 'cal-watchdogs';
const START = '2026-12-01T00:00:00Z';
const END = '2027-06-01T00:00:00Z';

function processed_event($n) {
    $day = sprintf('2027-01-%02d', ($n % 28) + 1);
    return array(
        'id'          => 'evt-' . $n,
        'title'       => 'WatchDOGS ' . $n,
        'start'       => $day . 'T08:00:00+00:00',
        'end'         => $day . 'T09:00:00+00:00',
        'allDay'      => false,
        'location'    => 'School',
        'description' => '',
    );
}

function events_range($from, $to) {
    $out = array();
    for ($n = $from; $n <= $to; $n++) {
        $out[] = processed_event($n);
    }
    return $out;
}

function reset_world() {
    global $wpdb;
    WP_Shim::reset();
    $GLOBALS['pta_test_filters'] = array();
    $GLOBALS['pta_posts'] = array();
    $GLOBALS['pta_next_post_id'] = 100;
    $wpdb = new Sync_Test_WPDB();
    $wpdb->tables['wp_azure_volunteer_sheets'] = array();
    $wpdb->tables['wp_azure_volunteer_activities'] = array();
    $wpdb->tables['wp_azure_volunteer_signups'] = array();
}

function engine_with($graph) {
    $engine = new Azure_Calendar_Sync_Engine();
    write_private($engine, 'graph_api', $graph);
    return $engine;
}

function run_sync($graph) {
    return engine_with($graph)->sync_single_calendar(CAL, 'WatchDOGS', START, END, 'user@example.test', 'box@example.test');
}

function post_id_for($outlook_id) {
    foreach ($GLOBALS['pta_posts'] as $id => $post) {
        if ((string) get_post_meta($id, '_outlook_event_id', true) === $outlook_id) {
            return $id;
        }
    }
    return 0;
}

function trashed_count() {
    return count(array_filter($GLOBALS['pta_posts'], function ($p) { return $p['post_status'] === 'trash'; }));
}

function add_sheet($id, $event_id, $status = 'open') {
    global $wpdb;
    $wpdb->tables['wp_azure_volunteer_sheets'][] = array(
        'id' => $id, 'title' => 'Sheet ' . $id, 'pta_event_id' => $event_id, 'is_template' => 0,
        'template_id' => 0, 'status' => $status, 'event_date' => '', 'event_location' => '',
    );
    $wpdb->tables['wp_azure_volunteer_activities'][] = array('id' => $id * 10, 'sheet_id' => $id, 'name' => 'Volunteer');
    $wpdb->tables['wp_azure_volunteer_signups'][] = array('id' => $id * 100, 'activity_id' => $id * 10, 'user_id' => 7);
}

$t = new TestRunner('Calendar sync safety (issue #87)');

// ---------------------------------------------------------------------------
// 1. A failed fetch prunes nothing, purges nothing and counts as an error.
// ---------------------------------------------------------------------------
reset_world();
$graph = new Sync_Test_Graph();
$graph->events = events_range(1, 21);
$first = run_sync($graph);
$t->equals(21, $first['events_synced'], 'baseline: 21 events sync');
add_sheet(1, post_id_for('evt-3'));
// An orphan sheet whose event an admin trashed by hand is only tidied on a successful sync.
$GLOBALS['pta_posts'][999] = array('post_type' => 'pta_event', 'post_status' => 'trash', 'post_title' => 'Old');
add_sheet(2, 999);

$graph->error = 'Graph request failed: cURL error 28: Operation timed out after 30002 milliseconds with 0 bytes received';
$failed = run_sync($graph);
$t->equals(false, $failed['success'], 'a failed fetch is not a success');
$t->equals(1, $failed['errors'], 'a failed fetch counts as one error');
$t->equals(0, $failed['events_deleted'], 'a failed fetch trashes nothing');
$t->equals($graph->error, $failed['error_message'], 'the result carries the fetch error');
$t->equals(1, trashed_count(), 'every synced event is still published');
$t->equals('open', Azure_Volunteer_Signup::get_sheet(1)->status, 'the event\'s sign-up sheet is untouched');
$t->equals('open', Azure_Volunteer_Signup::get_sheet(2)->status, 'the orphan sheet purge did not run');
$t->check(WP_Shim::logged('not pruning local events') && WP_Shim::logged('errors=1'), 'the log says the prune was skipped, with errors=1');

$graph->error = null;
$graph->events = 'not a list';
$odd = run_sync($graph);
$t->check(empty($odd['success']) && $odd['errors'] === 1 && trashed_count() === 1, 'a non-list result with no error is treated as a failed fetch');

// The multi-calendar run reports the failure in its totals and message.
$overall_engine = new class extends Azure_Calendar_Sync_Engine {
    public function sync_single_calendar($calendar_id, $category_or_mapping, $start_date = null, $end_date = null, $user_email = null, $mailbox_email = null) {
        return array('success' => false, 'calendar_id' => $calendar_id, 'events_synced' => 0, 'events_deleted' => 0, 'errors' => 1, 'error_message' => 'Graph returned HTTP 503');
    }
};
if (!class_exists('Azure_Calendar_Mapping_Manager')) {
    class Azure_Calendar_Mapping_Manager {
        public function get_enabled_calendars() {
            return array((object) array('outlook_calendar_id' => CAL, 'outlook_calendar_name' => 'WatchDOGS'));
        }
        public function update_last_sync($id, $mailbox) { return true; }
        public static function categories_for_event($event, $mapping) { return array('WatchDOGS'); }
    }
}
$overall = $overall_engine->sync_all_enabled_calendars(START, END, 'user@example.test', 'box@example.test');
$t->equals(false, $overall['success'], 'the multi-calendar run is not a success');
$t->equals(1, $overall['total_errors'], 'the failed calendar is counted in total_errors');
$t->check(
    strpos($overall['message'] ?? '', 'WatchDOGS: Graph returned HTTP 503') !== false,
    'the run message names the calendar and the error for the admin UI',
    $overall['message'] ?? ''
);

// ---------------------------------------------------------------------------
// 2. The safety cap.
// ---------------------------------------------------------------------------
$default = Azure_Calendar_Sync_Engine::prune_limits(CAL);
$t->equals(array('max_count' => 25, 'max_percent' => 50, 'percent_grace' => 3), $default, 'default cap: 25 events or 50% per sync');
$t->equals('', Azure_Calendar_Sync_Engine::prune_cap_exceeded(7, 28, $default), '7 of 28 (the real cancellations) is allowed');
$t->check(Azure_Calendar_Sync_Engine::prune_cap_exceeded(21, 21, $default) !== '', '21 of 21 (the production incident) is blocked');
$t->check(Azure_Calendar_Sync_Engine::prune_cap_exceeded(26, 400, $default) !== '', 'more than 25 at once is blocked');
$t->equals('', Azure_Calendar_Sync_Engine::prune_cap_exceeded(1, 1, $default), 'deleting the only event of a tiny calendar is allowed');
$t->equals('', Azure_Calendar_Sync_Engine::prune_cap_exceeded(3, 4, $default), 'small prunes skip the percentage rule');
$t->check(Azure_Calendar_Sync_Engine::prune_cap_exceeded(4, 6, $default) !== '', '4 of 6 is blocked');
$t->equals('', Azure_Calendar_Sync_Engine::prune_cap_exceeded(100, 100, array('max_count' => 0, 'max_percent' => 0)), 'zero turns the limits off');

WP_Shim::$settings['calendar_sync_prune_max_count'] = 5;
$t->equals(5, Azure_Calendar_Sync_Engine::prune_limits(CAL)['max_count'], 'the count limit comes from settings');
$GLOBALS['pta_test_filters']['azure_calendar_sync_prune_limits'] = array('max_count' => 2, 'max_percent' => 10, 'percent_grace' => 0);
$t->equals(array('max_count' => 2, 'max_percent' => 10, 'percent_grace' => 0), Azure_Calendar_Sync_Engine::prune_limits(CAL), 'the filter overrides settings');

// Graph succeeds but returns nothing: every event would go, so the cap stops it.
reset_world();
$graph = new Sync_Test_Graph();
$graph->events = events_range(1, 21);
run_sync($graph);
add_sheet(1, post_id_for('evt-3'));
$GLOBALS['pta_posts'][999] = array('post_type' => 'pta_event', 'post_status' => 'trash', 'post_title' => 'Old');
add_sheet(2, 999);
$graph->events = array();
$capped = run_sync($graph);
$t->equals(0, $capped['events_deleted'], 'an empty Graph response does not trash 21 of 21 events');
$t->equals(1, trashed_count(), 'all 21 events are still published');
$t->check(empty($capped['success']) && $capped['errors'] === 1 && !empty($capped['prune_skipped']), 'the skipped prune is reported as an error');
$t->check(strpos($capped['error_message'], 'would trash 21 of 21') !== false, 'the report says what would have been trashed', $capped['error_message']);
$t->equals('open', Azure_Volunteer_Signup::get_sheet(2)->status, 'the sheet purge is skipped with the prune');

// A real, small deletion still goes through.
$graph->events = events_range(1, 18);
$small = run_sync($graph);
$t->equals(3, $small['events_deleted'], '3 events deleted in Outlook are trashed');
$t->check(!empty($small['success']) && $small['errors'] === 0, 'an allowed prune is a clean success');
$t->equals('trashed', Azure_Volunteer_Signup::get_sheet(2)->status, 'the purge runs after an allowed prune and soft-deletes');

// Raising the cap lets an intended mass deletion through.
$GLOBALS['pta_test_filters']['azure_calendar_sync_prune_limits'] = array('max_count' => 0, 'max_percent' => 0);
$graph->events = array();
$all = run_sync($graph);
$t->equals(18, $all['events_deleted'], 'with the limits off, a full prune runs');

// Never relink occurrences from a partial batch.
reset_world();
$graph = new Sync_Test_Graph();
$graph->events = events_range(1, 10);
run_sync($graph);
$graph->events = events_range(1, 4);
$graph->truncated = true;
$trunc = run_sync($graph);
$t->equals(0, $trunc['events_synced'], 'a truncated fetch makes no changes');
$t->equals(0, $trunc['events_deleted'], 'a truncated fetch trashes nothing');
$t->check(empty($trunc['success']) && $trunc['errors'] === 1, 'a truncated fetch is reported as an error');

// An event Graph returned but that fails to save is still in Outlook: keep its post.
reset_world();
$graph = new Sync_Test_Graph();
$graph->events = events_range(1, 10);
run_sync($graph);
$graph->events = events_range(1, 10);
$graph->events[2]['start'] = 'not a date';
$graph->events[2]['id'] = 'changed-outlook-id';
$bad = run_sync($graph);
$t->check(!$bad['success'] && $bad['prune_skipped'], 'a failed write under a new ID blocks cleanup of the old occurrence');
$t->equals(1, $bad['errors'], 'an event that fails to save is counted as an error');
$t->equals(0, $bad['events_deleted'], 'an event that fails to save is not pruned');
$t->equals('publish', get_post_status(post_id_for('evt-3')), 'its existing post stays published');

// ---------------------------------------------------------------------------
// 3. A reappearing event untrashes the post the sync trashed.
// ---------------------------------------------------------------------------
reset_world();
$graph = new Sync_Test_Graph();
$graph->events = events_range(1, 10);
run_sync($graph);
$post_count = count($GLOBALS['pta_posts']);
$gone = post_id_for('evt-2');
$admin_trashed = post_id_for('evt-5');
$readmin = post_id_for('evt-6');

$graph->events = array_values(array_filter(events_range(1, 10), function ($e) { return $e['id'] !== 'evt-2'; }));
run_sync($graph);
$t->equals('trash', get_post_status($gone), 'an event removed from Outlook is trashed');
$t->check(Azure_Calendar_Sync_Engine::was_trashed_by_sync($gone), 'the sync marks the post it trashed');

wp_trash_post($admin_trashed);
$t->check(!Azure_Calendar_Sync_Engine::was_trashed_by_sync($admin_trashed), 'a post an admin trashed is not marked');

// Sync trashes evt-6, an admin restores it, then trashes it again by hand.
$graph->events = array_values(array_filter(events_range(1, 10), function ($e) { return !in_array($e['id'], array('evt-2', 'evt-6'), true); }));
run_sync($graph);
$t->equals('trash', get_post_status($readmin), 'evt-6 is trashed by the sync');
wp_untrash_post($readmin);
wp_trash_post($readmin);
$t->check(!Azure_Calendar_Sync_Engine::was_trashed_by_sync($readmin), 'a restore and manual re-trash invalidates the sync marker');

$graph->events = events_range(1, 10);
$back = run_sync($graph);
$t->equals('publish', get_post_status($gone), 'the reappearing event\'s post is restored and published');
$t->equals('', (string) get_post_meta($gone, Azure_Calendar_Sync_Engine::TRASHED_BY_SYNC_META, true), 'the marker is cleared on restore');
$t->equals($post_count, count($GLOBALS['pta_posts']), 'no duplicate post is created');
$t->equals('trash', get_post_status($admin_trashed), 'a post an admin trashed stays in the trash');
$t->equals('trash', get_post_status($readmin), 'a post an admin re-trashed stays in the trash');
$t->check(WP_Shim::logged("restored pta_event #{$gone}") && WP_Shim::logged("leaving trashed pta_event #{$admin_trashed}"), 'restores and kept-trashed posts are both logged');

$t->check(!Azure_Calendar_Sync_Engine::may_update_existing_outlook_event('trash'), 'an admin-trashed post is not republished');
$t->check(Azure_Calendar_Sync_Engine::may_update_existing_outlook_event('trash', true), 'a sync-trashed post may be republished');

// ---------------------------------------------------------------------------
// 4. Sheets are soft-deleted with their event and restored with it.
// ---------------------------------------------------------------------------
reset_world();
$graph = new Sync_Test_Graph();
$graph->events = events_range(1, 10);
run_sync($graph);
$event = post_id_for('evt-4');
add_sheet(1, $event, 'open');
add_sheet(2, $event, 'closed');
add_sheet(3, $event, 'trashed');
add_sheet(4, post_id_for('evt-7'), 'open');

$graph->events = array_values(array_filter(events_range(1, 10), function ($e) { return $e['id'] !== 'evt-4'; }));
run_sync($graph);
$t->equals('trash', get_post_status($event), 'the event is trashed');
$t->equals('trashed', Azure_Volunteer_Signup::get_sheet(1)->status, 'its open sheet is moved to the trash');
$t->equals('trashed', Azure_Volunteer_Signup::get_sheet(2)->status, 'its closed sheet is moved to the trash');
$t->equals(4, count($wpdb->tables['wp_azure_volunteer_signups']), 'no sign-ups are deleted');
$t->equals(4, count($wpdb->tables['wp_azure_volunteer_activities']), 'no activities are deleted');
$t->equals('open', Azure_Volunteer_Signup::get_sheet(4)->status, 'another event\'s sheet is untouched');

$graph->events = events_range(1, 10);
run_sync($graph);
$t->equals('publish', get_post_status($event), 'the event is restored when it reappears');
$t->equals('open', Azure_Volunteer_Signup::get_sheet(1)->status, 'the open sheet comes back open');
$t->equals('closed', Azure_Volunteer_Signup::get_sheet(2)->status, 'the closed sheet comes back closed');
$t->equals('trashed', Azure_Volunteer_Signup::get_sheet(3)->status, 'a sheet that was already trashed stays trashed');
$t->equals('', get_post_meta($event, Azure_Volunteer_Signup::TRASHED_SHEETS_META, true), 'the event forgets the sheets once restored');
$t->equals(3, count(array_filter($wpdb->tables['wp_azure_volunteer_sheets'], function ($s) use ($event) { return (int) $s['pta_event_id'] === $event; })), 'restoring does not create extra sheets');

// Permanent deletion still deletes.
pta_volunteer_hooks()->on_event_deleted($event);
$t->equals(null, Azure_Volunteer_Signup::get_sheet(1), 'permanently deleting the event deletes its sheets');
$t->equals(1, count($wpdb->tables['wp_azure_volunteer_signups']), 'and their sign-ups, leaving the other event\'s');

exit($t->finish() === 0 ? 0 : 1);
