<?php
/**
 * Series preview skip-date sources: events already on the mapped calendars,
 * US federal holidays and a configurable school district ICS feed, each
 * labelled with its source; source selection; caching and safe failure.
 *
 * Run: php tests/test-calendar-series-skip-sources.php
 */

require_once __DIR__ . '/calendar-series-fixture.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-calendar-district-feed.php';

if (!function_exists('wp_safe_remote_get')) {
    function wp_safe_remote_get($url, $args = array()) { return WP_Shim::http($url, $args); }
}

const DISTRICT_URL = 'https://calendar.example-district.org/district.ics';
$ics = file_get_contents(__DIR__ . '/fixtures/district-calendar.ics');

$t = new TestRunner('Calendar series skip-date sources');

// ─── ICS parsing ────────────────────────────────────────────────────────
$parsed = Azure_Calendar_District_Feed::parse_ics($ics);
$events = $parsed['events'];
$t->equals(3, count($events), 'three usable events: two all-day, one multi-day (timed, cancelled and repeating are dropped)');
$t->equals(array('start' => '2027-01-18', 'end' => '2027-01-18', 'summary' => 'No School - Martin Luther King Jr. Day', 'likely_no_school' => true), $events[0], 'an all-day event is one day (DTEND is exclusive)');
$t->equals(array('2027-02-08', '2027-02-08', 'Early Release Day (secondary)', false), array_values($events[1]), 'folded lines are joined; "Early Release" is not flagged as no school');
$t->equals(array('2027-02-15', '2027-02-19', 'Mid-Winter Break, schools closed', true), array_values($events[2]), 'a multi-day break covers every day; escaped commas are unescaped');
$t->equals(1, $parsed['skipped_repeating'], 'repeating events are counted and skipped');

// ─── URL setting ────────────────────────────────────────────────────────
$t->equals('', Azure_Calendar_District_Feed::sanitize_url('  '), 'blank clears the setting');
$t->equals(DISTRICT_URL, Azure_Calendar_District_Feed::sanitize_url(DISTRICT_URL), 'https is accepted');
$t->equals('https://cal.example.org/feed.ics', Azure_Calendar_District_Feed::sanitize_url('webcal://cal.example.org/feed.ics'), 'webcal:// becomes https://');
foreach (array('ftp://example.org/a.ics', 'javascript:alert(1)', 'file:///etc/passwd', 'not a url') as $bad) {
    $t->check(is_wp_error(Azure_Calendar_District_Feed::sanitize_url($bad)), "rejects {$bad}");
}
$t->equals('', Azure_Calendar_District_Feed::url(), 'no district calendar is set by default');
$t->check(strpos(file_get_contents(AZURE_PLUGIN_PATH . 'includes/class-calendar-district-feed.php'), 'lwsd') === false, 'no district is hard-coded');

// ─── A series and some events already on the mapped calendars ───────────
$w = series_world();
$w['wpdb']->tables['wp_azure_calendar_mappings'][] = array('id' => 2, 'outlook_calendar_id' => 'CAL-ART', 'mailbox_email' => 'artcalendar@example.org', 'outlook_calendar_name' => 'Calendar', 'display_name' => 'Art Docent', 'category_name' => 'Art', 'mapping_mode' => 'single');
function sp_event($id, $cal, $title, $start, $end, $all_day = false) {
    $GLOBALS['sp_posts'][$id] = array('post_type' => 'pta_event', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => '');
    update_post_meta($id, '_outlook_calendar_id', $cal);
    update_post_meta($id, '_EventStartDate', $start);
    update_post_meta($id, '_EventEndDate', $end);
    update_post_meta($id, '_EventAllDay', $all_day ? 'yes' : 'no');
}
sp_event(9001, 'CAL-W', 'Kindergarten tour', '2027-01-11 08:00:00', '2027-01-11 09:00:00');
sp_event(9002, 'CAL-ART', 'PTSA Fun Run', '2027-02-08 00:00:00', '2027-02-09 00:00:00', true);
sp_event(9003, 'CAL-W', 'Afternoon club', '2027-01-25 15:00:00', '2027-01-25 16:00:00');
sp_event(9004, 'CAL-OTHER', 'Unmapped calendar event', '2027-01-04 08:00:00', '2027-01-04 09:00:00');
$mondays = watchdogs_input(array('days_of_week' => array('monday'), 'start_date' => '2027-01-04', 'end_date' => '2027-02-22', 'start_time' => '07:45', 'end_time' => '08:30', 'excluded_dates' => ''));

function by_source(array $preview, $source) {
    return array_values(array_filter($preview['suggested_exclusions'], function ($s) use ($source) { return $s['source'] === $source; }));
}

// Not configured: calendar events and holidays only, no warning, no fetch.
WP_Shim::$http_calls = array();
$p = $w['manager']->preview($mondays);
$t->equals('not_configured', $p['exclusion_sources']['district']['status'], 'without a URL the district source says not configured');
$t->check(empty($p['warnings']), 'and that is not a warning');
$t->equals(0, count(WP_Shim::$http_calls), 'and nothing is fetched');

$cal = by_source($p, 'calendar');
$t->equals(array('2027-01-11', '2027-02-08'), array_column($cal, 'date'), 'calendar source: a time clash and an all-day event on another mapped calendar');
$t->equals('Calendar: WatchDOGS', $cal[0]['source_label'], 'each calendar suggestion names its calendar');
$t->check(strpos($cal[0]['reason'], 'Clashes with "Kindergarten tour" 08:00–09:00') !== false, 'a clash says what and when');
$t->equals('Calendar: Art Docent', $cal[1]['source_label'], 'events on other mapped calendars count too');
$t->check(strpos($cal[1]['reason'], 'All-day event "PTSA Fun Run"') !== false, 'an all-day event is a blackout');
$t->equals(array('2027-01-11'), array_column($p['overlaps'], 'date'), 'overlaps still lists the time clashes');
$fed = by_source($p, 'federal_holidays');
$t->equals(array('2027-01-18', '2027-02-15'), array_column($fed, 'date'), 'federal source: MLK Day and Presidents\' Day');
$t->equals('US federal holiday', $fed[0]['source_label'], 'labelled as a federal holiday');

// Configured: the district feed joins in.
Azure_Calendar_District_Feed::set_url(DISTRICT_URL);
WP_Shim::$http_calls = array();
WP_Shim::on_request('example-district.org', 200, $ics);
$p = $w['manager']->preview($mondays);
$t->equals('ok', $p['exclusion_sources']['district']['status'], 'the district feed is read');
$t->equals(DISTRICT_URL, WP_Shim::$http_calls[0]['url'], 'from the configured URL');
$t->equals(10, WP_Shim::$http_calls[0]['args']['timeout'], 'with a 10 second timeout');
$t->equals(2097152, WP_Shim::$http_calls[0]['args']['limit_response_size'], 'and a 2 MB size cap');
$district = by_source($p, 'district');
$t->equals(array('2027-01-18', '2027-02-08', '2027-02-15'), array_column($district, 'date'), 'district source: MLK, early release and the first Monday of the break');
$t->equals('District calendar', $district[0]['source_label'], 'labelled as the district calendar');
$t->check($district[0]['likely_no_school'] === true && $district[1]['likely_no_school'] === false, 'each district suggestion says whether it looks like no school');
$t->equals(array('calendar', 'federal_holidays', 'district'), array_column(array_values(array_filter($p['suggested_exclusions'], function ($s) { return in_array($s['date'], array('2027-01-11', '2027-01-18'), true); })), 'source'), 'suggestions are sorted by date, then source');
$t->equals(array(1, 2, 3), array($p['exclusion_sources']['calendar']['count'] - 1, $p['exclusion_sources']['federal_holidays']['count'], $p['exclusion_sources']['district']['count']), 'each source reports its count');

$w['manager']->preview($mondays);
$t->equals(1, count(WP_Shim::$http_calls), 'the feed is cached, not fetched on every preview');
$t->equals(21600, WP_Shim::$transient_ttls['azure_district_ics_' . md5(DISTRICT_URL)], 'for six hours');

// Source selection.
WP_Shim::$transients = array();
WP_Shim::$http_calls = array();
$p = $w['manager']->preview($mondays, 0, array('federal_holidays'));
$t->equals(array('federal_holidays'), array_values(array_unique(array_column($p['suggested_exclusions'], 'source'))), 'only the chosen sources are used');
$t->equals('skipped', $p['exclusion_sources']['district']['status'], 'others are reported as skipped');
$t->equals(0, count(WP_Shim::$http_calls), 'and a skipped district feed is not fetched');
$t->equals(array('calendar', 'district'), Azure_Calendar_Series_Manager::exclusion_sources(array('district', 'bogus', 'calendar')), 'unknown source names are dropped');

// Safe failure: preview still works with a warning.
WP_Shim::$transients = array();
WP_Shim::$http_responses = array();
WP_Shim::on_request('example-district.org', 503, 'Service Unavailable');
$p = $w['manager']->preview($mondays);
$t->check($p['valid'] && $p['count'] === 8, 'with the feed down the preview still works');
$t->equals('error', $p['exclusion_sources']['district']['status'], 'the district source reports the error');
$t->check(strpos(implode(' ', $p['warnings'] ?? array()), 'HTTP 503') !== false, 'and the preview carries a warning');
$t->check(count(by_source($p, 'calendar')) === 2 && count(by_source($p, 'federal_holidays')) === 2, 'the other sources still apply');
$t->equals(900, WP_Shim::$transient_ttls['azure_district_ics_' . md5(DISTRICT_URL)], 'a failure is cached briefly so a dead feed is not hammered');
$t->check(WP_Shim::logged('district calendar feed unavailable'), 'the failure is logged');

WP_Shim::$transients = array();
WP_Shim::$http_responses = array();
WP_Shim::on_request('example-district.org', 200, '<html>Calendar</html>');
$p = $w['manager']->preview($mondays);
$t->check($p['exclusion_sources']['district']['status'] === 'error' && strpos($p['exclusion_sources']['district']['message'], 'not an ICS') !== false, 'a page that is not ICS is reported, not parsed');

WP_Shim::$transients = array();
WP_Shim::$http_responses = array();
$p = $w['manager']->preview($mondays);
$t->check($p['exclusion_sources']['district']['status'] === 'error', 'a transport error is reported too');

// Editing: the series' own events are not suggested.
WP_Shim::$transients = array();
WP_Shim::$http_responses = array();
WP_Shim::on_request('example-district.org', 200, $ics);
$created = $w['manager']->create($mondays);
$p = $w['manager']->preview(array('location' => 'Gym'), $created['id']);
$t->equals(array('2027-01-11', '2027-02-08'), array_column(by_source($p, 'calendar'), 'date'), 'an edit preview ignores the series\' own dates on the calendar');

// Admin setting.
$admin = file_get_contents(AZURE_PLUGIN_PATH . 'includes/class-calendar-series-admin.php');
$fn = substr($admin, strpos($admin, 'function handle_district_url('), 400);
$t->check(strpos($fn, '$this->require_admin();') !== false && strpos($fn, "check_admin_referer('azure_calendar_district_url')") !== false, 'only administrators can set the district URL, with a nonce');
$sync = file_get_contents(AZURE_PLUGIN_PATH . 'admin/calendar-sync-page.php');
$t->check(strpos($sync, "wp_nonce_field('azure_calendar_district_url')") !== false && strpos($sync, "current_user_can('manage_options')") !== false, 'the Sync tab shows the setting form to administrators');
$t->check(strpos(file_get_contents(AZURE_PLUGIN_PATH . 'includes/class-calendar-district-feed.php'), 'wp_safe_remote_get') !== false, 'the feed is fetched with wp_safe_remote_get (no private or loopback hosts)');

exit($t->finish() === 0 ? 0 : 1);
