<?php
/**
 * Every way a Graph calendarView fetch can fail is recorded as a fetch
 * error, so the sync engine never mistakes a failure for an empty calendar
 * (issue #87): transport errors, non-2xx responses, unreadable bodies and a
 * failure on a later page. Also covers paging, truncation and the retry.
 *
 * Run: php tests/test-calendar-graph-fetch-errors.php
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
        return 'America/Los_Angeles';
    }
}

require_once dirname(__DIR__) . '/Azure Plugin/includes/class-calendar-graph-api.php';

class Graph_Fetch_Test_Auth {
    public function get_user_access_token($email) { return 'token'; }
    public function get_access_token() { return 'token'; }
}

$wpdb = new Fake_WPDB();
$t = new TestRunner('Calendar Graph fetch errors');

function graph_event($id) {
    return array(
        'id'      => $id,
        'subject' => 'Event ' . $id,
        'start'   => array('dateTime' => '2026-12-20T10:00:00', 'timeZone' => 'Pacific Standard Time'),
        'end'     => array('dateTime' => '2026-12-20T11:00:00', 'timeZone' => 'Pacific Standard Time'),
    );
}

function fresh_api() {
    WP_Shim::reset();
    $GLOBALS['pta_test_filters'] = array('azure_calendar_graph_retry_delay' => 0);
    $api = new Azure_Calendar_GraphAPI();
    write_private($api, 'auth', new Graph_Fetch_Test_Auth());
    // Calendar reads take their token from the one shared sign-in.
    write_private($api, 'token_provider', function () { return 'shared-token'; });
    return $api;
}

function fetch($api, $max = 500) {
    return $api->get_calendar_events('cal-1', '2026-12-01T00:00:00Z', '2027-01-31T00:00:00Z', $max, true, 'user@example.test', 'box@example.test');
}

function queue_error($needle, $message) {
    WP_Shim::$http_responses[$needle][] = new WP_Error('http_request_failed', $message);
}

// Transport error (the production cURL timeout), on both attempts.
$api = fresh_api();
queue_error('/calendarView', 'cURL error 28: Operation timed out after 30002 milliseconds with 0 bytes received');
$events = fetch($api);
$t->equals(array(), $events, 'a timed-out fetch returns no events');
$t->check(
    strpos((string) $api->get_last_fetch_error(), 'cURL error 28') !== false,
    'a timed-out fetch records a fetch error',
    (string) $api->get_last_fetch_error()
);
$t->equals(2, count(WP_Shim::$http_calls), 'a transport error is retried once');
$t->equals(45, WP_Shim::$http_calls[0]['args']['timeout'], 'the Graph fetch waits 45 seconds');

// Unreadable 200 bodies.
foreach (array(
    'an HTML error page' => '<html>Service Unavailable</html>',
    'an empty body'      => '',
    'JSON without value' => '{"error":{"code":"x"}}',
    'value not a list'   => '{"value":"nope"}',
    'empty object instead of array' => '{"value":{}}',
    'object instead of rows' => '{"value":{"0":{"id":"a"}}}',
    'null row' => '{"value":[null]}',
    'missing ID' => '{"value":[{}]}',
    'non-string ID' => '{"value":[{"id":23}]}',
    'blank ID' => '{"value":[{"id":" "}]}',
    'missing event dates' => '{"value":[{"id":"a"}]}',
    'mixed error and list' => '{"value":[],"error":{}}',
    'broken continuation' => '{"value":[],"@odata.nextLink":false}',
    'blank continuation' => '{"value":[],"@odata.nextLink":""}',
    'invalid continuation URL' => '{"value":[],"@odata.nextLink":"not-a-url"}',
) as $label => $body) {
    $api = fresh_api();
    WP_Shim::on_request('/calendarView', 200, $body);
    $events = fetch($api);
    $t->check(
        $events === array() && strpos((string) $api->get_last_fetch_error(), 'unreadable') !== false,
        "a 200 with {$label} is a fetch error, not an empty calendar",
        (string) $api->get_last_fetch_error()
    );
}

// Non-2xx.
$api = fresh_api();
WP_Shim::on_request('/calendarView', 206, '{"value":[]}');
fetch($api);
$t->check($api->get_last_fetch_error() !== null, 'HTTP partial content cannot authorize a prune');

$api = fresh_api();
WP_Shim::on_request('/calendarView', 404, '{"error":{"code":"ErrorItemNotFound"}}');
fetch($api);
$t->equals('Graph returned HTTP 404', $api->get_last_fetch_error(), 'a 404 is a fetch error');
$t->equals(1, count(WP_Shim::$http_calls), 'a 404 is not retried');

$api = fresh_api();
WP_Shim::on_request('/calendarView', 503, 'busy');
fetch($api);
$t->equals('Graph returned HTTP 503', $api->get_last_fetch_error(), 'a 503 on both attempts is a fetch error');
$t->equals(2, count(WP_Shim::$http_calls), 'a 503 is retried once');

// Retry recovers.
$api = fresh_api();
WP_Shim::on_request('/calendarView', 429, 'slow down');
WP_Shim::on_request('/calendarView', 200, array('value' => array(graph_event('a'), graph_event('b'))));
$events = fetch($api);
$t->equals(null, $api->get_last_fetch_error(), 'a 429 followed by a good response succeeds');
$t->equals(2, count($events), 'the retried fetch returns its events');

// Empty calendar is not an error.
$api = fresh_api();
WP_Shim::on_request('/calendarView', 200, array('value' => array()));
$events = fetch($api);
$t->check($events === array() && $api->get_last_fetch_error() === null, 'a genuinely empty calendar is not an error');

// Paging: follows @odata.nextLink.
$api = fresh_api();
WP_Shim::on_request('/calendarView', 200, '{"value":[],"@odata.count":21}');
fetch($api);
$t->check($api->get_last_fetch_error() !== null, 'a misleading empty list with a nonzero count cannot prune');
$api = fresh_api();
WP_Shim::on_request('/calendarView', 200, array('value' => array(graph_event('dup'), graph_event('dup'))));
fetch($api);
$t->check($api->get_last_fetch_error() !== null, 'duplicate occurrences are not a complete calendar');

$api = fresh_api();
WP_Shim::on_request('/calendarView?', 200, array(
    'value' => array(graph_event('p1-a'), graph_event('p1-b')),
    '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/next-page-2',
));
WP_Shim::on_request('next-page-2', 200, array(
    'value' => array(graph_event('p2-a')),
    '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/next-page-3',
));
WP_Shim::on_request('next-page-3', 200, array('value' => array(graph_event('p3-a'))));
$events = fetch($api);
$ids = array_map(function ($e) { return $e['id']; }, $events);
$t->equals(array('p1-a', 'p1-b', 'p2-a', 'p3-a'), $ids, 'every page is read');
$t->check($api->get_last_fetch_error() === null && !$api->is_last_fetch_truncated(), 'a fully read calendar is complete');

// Paging: a later page fails.
$api = fresh_api();
WP_Shim::on_request('/calendarView?', 200, array(
    'value' => array(graph_event('p1-a')),
    '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/next-page-2',
));
queue_error('next-page-2', 'cURL error 28: Operation timed out');
$events = fetch($api);
$t->equals(array(), $events, 'a failure on page 2 returns no events, not page 1 alone');
$t->check(
    strpos((string) $api->get_last_fetch_error(), 'page 2') !== false,
    'a failure on page 2 records a fetch error naming the page',
    (string) $api->get_last_fetch_error()
);

$api = fresh_api();
WP_Shim::on_request('/calendarView?', 200, array(
    'value' => array(graph_event('p1-a')),
    '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/next-page-2',
));
WP_Shim::on_request('next-page-2', 200, 'not json');
fetch($api);
$t->check(strpos((string) $api->get_last_fetch_error(), 'unreadable') !== false, 'an unreadable page 2 is a fetch error');

// Truncation: more pages than the event limit allows.
$api = fresh_api();
WP_Shim::on_request('/calendarView?', 200, array(
    'value' => array(graph_event('a'), graph_event('b')),
    '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/next-page-2',
));
$events = fetch($api, 2);
$t->equals(2, count($events), 'a capped fetch returns the events it read');
$t->check($api->get_last_fetch_error() === null && $api->is_last_fetch_truncated(), 'a capped fetch is flagged as truncated');
$t->equals(1, count(WP_Shim::$http_calls), 'a capped fetch stops paging');
$t->check(strpos(WP_Shim::$http_calls[0]['url'], urlencode('$top') . '=2') !== false, 'the page size follows a small limit');

// No auth / no token.
$api = fresh_api();
write_private($api, 'auth', null);
fetch($api);
$t->check($api->get_last_fetch_error() !== null, 'no calendar auth is a fetch error');

$t->check(fetch(fresh_api()) === array(), 'a fresh fetch with no stub fails closed');

// The token comes from the shared sign-in, never the old per-user one.
$api = fresh_api();
WP_Shim::on_request('/calendarView?', 200, array('value' => array(graph_event('a'))));
fetch($api);
$t->equals('Bearer shared-token', WP_Shim::$http_calls[0]['args']['headers']['Authorization'] ?? '', 'calendar reads use the shared sign-in token');

$api = fresh_api();
write_private($api, 'token_provider', function () { return new WP_Error('delegated_reconnect', 'The Microsoft sign-in for the Calendar module has expired or was revoked.'); });
$events = fetch($api);
$t->equals(array(), $events, 'with the shared sign-in revoked, nothing is fetched');
$t->check(strpos((string) $api->get_last_fetch_error(), 'expired or was revoked') !== false, 'and it is a fetch error (so the sync never prunes)', (string) $api->get_last_fetch_error());
$t->equals(0, count(WP_Shim::$http_calls), 'and Graph is not called without a token');

exit($t->finish() === 0 ? 0 : 1);
