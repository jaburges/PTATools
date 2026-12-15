<?php
/**
 * Run: php tests/test-calendar-series-failures.php
 * Intercept only HTTP responses; exercise the real series adapter, manager,
 * event processor, sync engine and volunteer hooks.
 */
require_once __DIR__ . '/calendar-series-fixture.php';

class Scripted_Series_Graph extends Test_Series_Graph {
    public $pages = array();
    public $reads = array();

    protected function send($url, array $args) {
        if ($args['method'] === 'GET' && strpos($url, '/instances?') !== false) {
            $this->reads[] = $url;
            if ($this->pages) {
                $body = array_shift($this->pages);
                if ($body !== null) { // null delegates this read to the fake mailbox.
                    return is_array($body) ? $body : array('code' => 200, 'body' => $body);
                }
            }
        }
        return parent::send($url, $args);
    }
}

$t = new TestRunner('Calendar series failure safety');
$w = series_world();
$ex = $w['exchange'];
$graph = new Scripted_Series_Graph($w['auth'], $ex);
$manager = new Azure_Calendar_Series_Manager($graph);
$input = watchdogs_input(array('excluded_dates' => ''));
$id = $manager->create($input)['id'];
$series = Azure_Calendar_Series_Manager::get($id);
sp_add_volunteer_template('CAL-W', 'M1');
sp_sign_up_on_event(sp_post_on('2027-02-26'), 501);
$posts = sp_live_events();
$tables = $w['wpdb']->tables;
$rows = $ex->instances('M1');
$next = 'https://graph.microsoft.com/v1.0/users/watchdogscalendar%40wilderptsa.net/events/M1/instances?$skiptoken=abc%2B123';
$first = json_encode(array('value' => array($rows[0]), '@odata.nextLink' => $next));
$rest = json_encode(array('value' => array_slice($rows, 1)));
$bad = array(
    'blank body' => '',
    'HTML' => '<html>temporarily unavailable</html>',
    'truncated JSON' => substr($rest, 0, -2),
    'invalid UTF-8' => "{\"value\":[],\"msg\":\"\xff\"}",
    'no envelope' => '[]',
    'missing value' => '{}',
    'null value' => '{"value":null}',
    'scalar value' => '{"value":"oops"}',
    'object value' => '{"value":{}}',
    'numeric object keys' => '{"value":{"0":' . json_encode($rows[1]) . '}}',
    'error envelope' => '{"error":{"code":"ErrorItemNotFound"},"value":[]}',
    'non-event row' => '{"value":[null]}',
    'incomplete event' => '{"value":[{"id":"only-id"}]}',
    'incorrect count' => '{"value":[],"@odata.count":8}',
);
foreach (array(null, false, 23, '0', '', " \t", 'abc def', array(), 'M1') as $invalid_id) {
    $bad['invalid ID ' . json_encode($invalid_id)] = json_encode(array('value' => array(array_merge($rows[1], array('id' => $invalid_id)))));
}
foreach (array('id', 'start', 'end', 'originalStart', 'seriesMasterId', 'type', 'isCancelled', 'isAllDay', 'subject', 'iCalUId') as $field) {
    $partial = $rows[1];
    unset($partial[$field]);
    $bad['missing ' . $field] = json_encode(array('value' => array($partial)));
}
foreach (array(
    'seriesMasterId' => 'OTHER', 'type' => 'singleInstance', 'isCancelled' => 'yes',
    'originalStart' => '2027-02-31T16:45:00Z', 'start' => array('dateTime' => 'tomorrow', 'timeZone' => 'UTC'),
    'iCalUId' => array(), 'body' => array('content' => array()), 'location' => 'unknown',
) as $key => $value) {
    $bad['invalid ' . $key] = json_encode(array('value' => array(array_merge($rows[1], array($key => $value)))));
}
foreach (array(null, false, array(), 1, '', ' ', 'not a URL', 'https://example.test/next', str_replace('M1', 'M2', $next)) as $link) {
    $bad['invalid nextLink ' . json_encode($link)] = json_encode(array('value' => array($rows[1]), '@odata.nextLink' => $link));
}

// An unreadable response must block both stale-post pruning and the schedule
// rewrite that would otherwise turn inferred absences into Outlook DELETEs.
foreach ($bad as $label => $body) {
    $safe = true;
    foreach (array(array($body), array($first, $body)) as $pages) {
        $graph->pages = $pages;
        $written = $manager->materialize($series);
        $graph->pages = $pages;
        $pushed = $manager->push($id, array('remove_signups' => 1));
        $safe = $safe && is_wp_error($written) && is_wp_error($pushed) && !$graph->pages
            && !$ex->count_calls('PATCH') && !$ex->count_calls('DELETE')
            && $posts === sp_live_events() && $tables === $w['wpdb']->tables;
    }
    $t->check($safe, $label . ' fails closed on first and later pages');
}

$graph->pages = array($first, json_encode(array('value' => array($rows[0]))));
$t->check(is_wp_error($manager->materialize($series)), 'duplicate ID across pages is rejected');
$graph->pages = array($first, json_encode(array('value' => array(array_merge($rows[0], array('id' => 'DIFFERENT'))))));
$t->check(is_wp_error($manager->push($id)) && !$ex->count_calls('PATCH'), 'two IDs for one original date cannot trigger a rewrite');
$graph->pages = array($first, json_encode(array('value' => array($rows[1]), '@odata.nextLink' => $next)));
$t->check(is_wp_error($manager->materialize($series)), 'a repeated continuation fails the read');
$graph->pages = array($first, array('code' => 404, 'body' => '{}'));
$result = $manager->push($id);
$t->check(is_wp_error($result) && Azure_Calendar_Series_Manager::get($id) === $series, 'a continuation 404 does not mark the master deleted');
$graph->pages = array($first, '{"value":{}}');
$t->check(is_wp_error($manager->accept_outlook($id)) && $tables === $w['wpdb']->tables, 'accepting Outlook preserves the old state on failure');
$graph->pages = array($first, $rest);
$result = $manager->materialize($series);
$t->check(is_array($result) && $result['posts'] === 8 && $posts === sp_live_events(), 'a complete paged response preserves all posts');
$t->equals($next, end($graph->reads), 'the Graph continuation is followed verbatim');
$graph->pages = array('{"value":[]}');
$t->equals(array(), $graph->list_instances($series['mailbox_email'], 'M1', '2027-03-01T00:00:00Z', '2027-04-01T00:00:00Z'), 'an explicit empty list is distinct from a malformed page');

// The preflight succeeds, then the exclusion read fails after returning the
// very date we would delete on page one. No partial DELETE or cleanup.
$graph->pages = array(null, $first, '{"value":{}}');
$result = $manager->update($id, array_merge($input, array('excluded_dates' => '2027-01-08')));
$t->check(!empty($result['notices']) && $ex->count_calls('PATCH') === 1 && !$ex->count_calls('DELETE'), 'incomplete post-PATCH pages never drive an occurrence DELETE');
$t->check($posts === sp_live_events() && Azure_Calendar_Series_Manager::get($id)['occurrences'] === $series['occurrences'], 'failed exclusion leaves the website copy intact');

// A real missing occurrence with a signup would normally be pruned. An
// unrelated wp_update_post failure must stop that cleanup and state commit.
$ex->delete_in_outlook('M1', '2027-02-26');
$before = $w['wpdb']->tables;
$GLOBALS['sp_fail_update'] = sp_post_on('2027-02-19');
$result = $manager->materialize(Azure_Calendar_Series_Manager::get($id));
unset($GLOBALS['sp_fail_update']);
$t->check(is_wp_error($result) && $result->get_error_code() === 'occurrence_write_failed', 'a late occurrence write failure reaches the caller');
$t->check($posts === sp_live_events() && $before === $w['wpdb']->tables, 'failed upsert preserves the stale post, signup, sheets and reconciliation state');
$manager->update($id, array_merge($input, array('excluded_dates' => '2027-01-08')), array('remove_signups' => 1));
$t->check($ex->count_calls('DELETE') === 1 && !empty($ex->masters['M1']['deleted']['2027-01-08']), 'saving again with complete data retries the requested exclusion');

// A manual trash must survive exclusion, re-inclusion and a new Graph ID.
$w = series_world();
$manager = $w['manager'];
$id = $manager->create($input)['id'];
$manual = sp_post_on('2027-01-15');
$excluded = sp_post_on('2027-01-22');
wp_trash_post($manual);
$manager->update($id, array_merge($input, array('excluded_dates' => "2027-01-15\n2027-01-22")));
$manager->update($id, $input);
$t->equals('trash', get_post_status($manual), 're-including a date does not untrash a manually removed post');
$t->equals('publish', get_post_status($excluded), 're-including restores the post the manager actually excluded');
$manager->update($id, array_merge($input, array('start_time' => '07:30')));
$t->equals(0, sp_post_on('2027-01-15'), 'regenerated IDs do not publish a replacement for a manual trash');
sp_pull_sync($w['exchange']);
$t->equals(0, sp_post_on('2027-01-15'), 'the hourly pull also respects manual trash under a new ID');

// Outlook can restore a removed occurrence with both a different ID and UID.
$w = series_world();
$ex = $w['exchange'];
sp_add_volunteer_template('CAL-W', 'M1');
$w['manager']->create($input);
$original = sp_post_on('2027-01-15');
$activity = sp_sign_up_on_event($original, 42);
$t->check($original && $activity, 'the original date has a signup');
$ex->delete_in_outlook('M1', '2027-01-15');
sp_pull_sync($ex);
$t->equals('trash', get_post_status($original), 'a genuinely absent date is hidden');
unset($ex->masters['M1']['deleted']['2027-01-15']);
$ex->masters['M1']['rev']++;
$ex->masters['M1']['event']['start']['dateTime'] = '2027-01-08T07:30:00';
sp_pull_sync($ex);
$t->equals($original, sp_post_on('2027-01-15'), 'the returning date reuses the original post despite new Outlook IDs');
$t->check(isset(sp_sheets_by_event()[$original]), 'the restored date has its sheet');
$t->equals($activity, $w['wpdb']->tables['wp_azure_volunteer_signups'][0]['activity_id'] ?? null, 'the same signup is still attached');

exit($t->finish() === 0 ? 0 : 1);
