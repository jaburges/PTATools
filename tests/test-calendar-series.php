<?php
/**
 * WordPress-first recurring series: the plugin writes the series to the
 * mailbox with Graph (mocked), keeps pta_event posts and volunteer sheets
 * attached through edits, and pull syncs never duplicate them.
 *
 * Run: php tests/test-calendar-series.php
 */

require_once __DIR__ . '/calendar-series-fixture.php';

$t = new TestRunner('Calendar recurring series');

// ---------------------------------------------------------------------
// Pure helpers
// ---------------------------------------------------------------------

$weekly = Azure_Calendar_Series_Manager::sanitize_input(watchdogs_input());
$t->check(is_array($weekly), 'WatchDOGS input validates');
$t->equals(
    array('2027-01-08', '2027-01-15', '2027-01-22', '2027-01-29', '2027-02-05', '2027-02-12', '2027-02-19', '2027-02-26'),
    Azure_Calendar_Series_Manager::expand_dates($weekly),
    'weekly Fridays expand to eight dates'
);
$fortnight = Azure_Calendar_Series_Manager::sanitize_input(watchdogs_input(array('pattern_interval' => 2, 'days_of_week' => array('monday', 'friday'), 'excluded_dates' => '')));
$t->equals(
    array('2027-01-08', '2027-01-18', '2027-01-22', '2027-02-01', '2027-02-05', '2027-02-15', '2027-02-19'),
    Azure_Calendar_Series_Manager::expand_dates($fortnight),
    'every other week counts weeks from the start date\'s week (Sunday-first, like Outlook)'
);
$second_tue = Azure_Calendar_Series_Manager::sanitize_input(watchdogs_input(array(
    'pattern_type' => 'relativeMonthly', 'week_index' => 'second', 'days_of_week' => array('tuesday'),
    'start_date' => '2026-09-01', 'end_date' => '2027-01-31', 'excluded_dates' => '2026-12-08',
)));
$t->equals(
    array('2026-09-08', '2026-10-13', '2026-11-10', '2026-12-08', '2027-01-12'),
    Azure_Calendar_Series_Manager::expand_dates($second_tue),
    'second Tuesday of the month'
);
$last_thu = Azure_Calendar_Series_Manager::sanitize_input(watchdogs_input(array(
    'pattern_type' => 'relativeMonthly', 'week_index' => 'last', 'days_of_week' => array('thursday'),
    'start_date' => '2026-09-01', 'end_date' => '2026-11-30', 'excluded_dates' => '',
)));
$t->equals(array('2026-09-24', '2026-10-29', '2026-11-26'), Azure_Calendar_Series_Manager::expand_dates($last_thu), 'last Thursday of the month');
$fifteenth = Azure_Calendar_Series_Manager::sanitize_input(watchdogs_input(array(
    'pattern_type' => 'absoluteMonthly', 'day_of_month' => 15, 'start_date' => '2026-09-20', 'end_date' => '2027-01-14', 'excluded_dates' => '',
)));
$t->equals(array('2026-10-15', '2026-11-15', '2026-12-15'), Azure_Calendar_Series_Manager::expand_dates($fifteenth), '15th of the month, inside the start and end dates');

$rec = Azure_Calendar_Series_Manager::build_recurrence($second_tue, '2026-09-08', 'Pacific Standard Time');
$t->equals(
    array('type' => 'relativeMonthly', 'interval' => 1, 'daysOfWeek' => array('tuesday'), 'index' => 'second'),
    $rec['pattern'],
    'relativeMonthly pattern uses daysOfWeek + index'
);
$t->equals(
    array('type' => 'endDate', 'startDate' => '2026-09-08', 'endDate' => '2027-01-31', 'recurrenceTimeZone' => 'Pacific Standard Time'),
    $rec['range'],
    'range starts on the first occurrence and ends on the end date'
);

$bad = Azure_Calendar_Series_Manager::sanitize_input(watchdogs_input(array('excluded_dates' => '2027-01-21')));
$t->check(is_wp_error($bad) && strpos($bad->get_error_message(), 'not in the series: 2027-01-21') !== false, 'an excluded date that is not a Friday is rejected');
$bad = Azure_Calendar_Series_Manager::sanitize_input(watchdogs_input(array('end_time' => '07:00')));
$t->check(is_wp_error($bad) && strpos($bad->get_error_message(), 'end time') !== false, 'an end time before the start time is rejected');
$bad = Azure_Calendar_Series_Manager::sanitize_input(watchdogs_input(array('days_of_week' => array())));
$t->check(is_wp_error($bad), 'a weekly series needs a weekday');
$t->equals('America/Los_Angeles', Azure_Calendar_Series_Manager::sanitize_input(watchdogs_input(array('timezone' => 'Mars/Olympus')))['timezone'], 'unknown time zones fall back to America/Los_Angeles');

// ---------------------------------------------------------------------
// Create
// ---------------------------------------------------------------------

$w = series_world();
$ex = $w['exchange'];
$manager = $w['manager'];

$created = $manager->create(watchdogs_input());
$t->check(is_array($created) && $created['id'] > 0, 'create succeeds', is_wp_error($created) ? $created->get_error_message() : '');
$series_id = $created['id'];
$series = Azure_Calendar_Series_Manager::get($series_id);

$post = $ex->last_call('POST');
$t->check(strpos($post['url'], '/users/watchdogscalendar@wilderptsa.net/calendars/CAL-W/events') !== false, 'POSTs to the mapped calendar in the target mailbox');
$t->equals('WatchDOGS morning', $post['body']['subject'], 'subject is the title');
$t->equals(array('dateTime' => '2027-01-08T07:45:00', 'timeZone' => 'Pacific Standard Time'), $post['body']['start'], 'starts on the first Friday at 7:45 Pacific');
$t->equals(array('type' => 'weekly', 'interval' => 1, 'daysOfWeek' => array('friday'), 'firstDayOfWeek' => 'sunday'), $post['body']['recurrence']['pattern'], 'weekly Friday pattern');
$t->equals('2027-02-26', $post['body']['recurrence']['range']['endDate'], 'ends on the end date');
$t->check(!isset($post['body']['attendees']), 'no attendees: an organizer-owned event, not an invitation');
$t->check(!empty($post['body']['transactionId']), 'sends a transactionId so a retried POST cannot duplicate the series');
$t->check(strpos(json_encode($post['body']['singleValueExtendedProperties']), '#series-' . $series_id) !== false, 'tags the event with the plugin series ID');

$t->equals('M1', $series['series_master_id'], 'stores the seriesMasterId');
$t->equals('uid-M1', $series['ical_uid'], 'stores the master iCalUId');
$t->equals('WatchDOGS', $series['category_name'], 'category defaults to the mapping category');
$t->equals(2, $ex->count_calls('DELETE'), 'two excluded dates are deleted as occurrences');
$t->check(!isset($ex->masters['M1']['deleted']['2027-01-15']), 'non-excluded dates are left alone');

$live = sp_live_events();
$t->equals(6, count($live), 'six pta_event posts (eight Fridays minus two)');
$t->equals(0, sp_post_on('2027-01-22') + sp_post_on('2027-02-12'), 'no posts on the excluded dates');
$jan15 = sp_post_on('2027-01-15');
$t->equals('M1', get_post_meta($jan15, '_outlook_series_master_id', true), 'posts carry the seriesMasterId');
$t->equals('OCC_M1_2027-01-15T07:45', get_post_meta($jan15, '_outlook_event_id', true), 'posts carry the occurrence ID');
$t->equals('uid-M1-2027-01-15-r1', get_post_meta($jan15, '_outlook_ical_uid', true), 'posts carry the occurrence iCalUId');
$t->equals($series_id, (int) get_post_meta($jan15, '_pta_series_id', true), 'posts carry the series record ID');
$t->equals('2027-01-15 07:45:00', get_post_meta($jan15, '_EventStartDate', true), 'post start is 7:45 local');
$t->equals('Front entrance', get_post_meta($jan15, '_EventVenue', true), 'location becomes the venue');
$t->equals(array('WatchDOGS'), $GLOBALS['sp_terms'][$jan15], 'posts get the series category');
$t->equals(6, count(Azure_Calendar_Series_Manager::get($series_id)['occurrences']), 'the series record lists its six occurrences');

// ---------------------------------------------------------------------
// Volunteer sheets attach, and a pull sync matches instead of duplicating
// ---------------------------------------------------------------------

$template_id = sp_add_volunteer_template('CAL-W', 'M1');
$t->equals(6, count(sp_sheets_by_event()), 'a volunteer series template puts a sheet on each date');
sp_sign_up_on_event($jan15, 501);
$sheets_before = sp_sheets_by_event();

$GLOBALS['sp_extra_outlook_events'] = array(array(
    'id' => 'ONE-OFF', 'subject' => 'Book fair setup', 'type' => 'singleInstance',
    'start' => array('dateTime' => '2027-02-03T15:00:00', 'timeZone' => 'Pacific Standard Time'),
    'end' => array('dateTime' => '2027-02-03T17:00:00', 'timeZone' => 'Pacific Standard Time'),
));
$sync = sp_pull_sync($ex);
$t->equals(7, $sync['events_synced'], 'pull sync sees the six occurrences plus a one-off');
$t->equals(0, $sync['events_deleted'], 'pull sync trashes nothing');
$t->equals(7, count(sp_live_events()), 'only the one-off is new: no duplicate occurrence posts');
$t->equals($sheets_before, sp_sheets_by_event(), 'no sheet is added, moved or lost by the pull sync');
$t->equals(array('WatchDOGS'), $GLOBALS['sp_terms'][$jan15], 'pull sync keeps the series category');

// ---------------------------------------------------------------------
// Edit fields only: PATCH the master, no schedule rewrite
// ---------------------------------------------------------------------

$patches = $ex->count_calls('PATCH');
$deletes = $ex->count_calls('DELETE');
$result = $manager->update($series_id, watchdogs_input(array('title' => 'WatchDOGS drop-off', 'location' => 'Bus loop')));
$t->check(is_array($result), 'a title and location edit saves', is_wp_error($result) ? $result->get_error_message() : '');
$patch = $ex->last_call('PATCH');
$t->equals($patches + 1, $ex->count_calls('PATCH'), 'one PATCH');
$t->check(strpos($patch['url'], '/events/M1') !== false, 'PATCHes the series master');
$t->check(!isset($patch['body']['recurrence']) && !isset($patch['body']['start']), 'field edits leave the schedule alone');
$t->equals($deletes, $ex->count_calls('DELETE'), 'field edits delete nothing');
$t->equals('WatchDOGS drop-off', get_the_title($jan15), 'the post title follows');
$t->equals('Bus loop', get_post_meta($jan15, '_EventVenue', true), 'the venue follows');
$t->equals($sheets_before, sp_sheets_by_event(), 'sheets stay attached to the same posts');

// ---------------------------------------------------------------------
// Time edit: Exchange rebuilds the dates with new IDs
// ---------------------------------------------------------------------

$ex->make_exception('M1', '2027-02-05', array('subject' => 'WatchDOGS - assembly day'));
$posts_before = sp_live_events();
$blocked = $manager->update($series_id, watchdogs_input(array('title' => 'WatchDOGS drop-off', 'location' => 'Bus loop', 'start_time' => '07:30')));
$t->check(is_wp_error($blocked) && $blocked->get_error_code() === 'confirm_discard_exceptions', 'a schedule edit that would discard an Outlook single-date change asks first');
$data = is_wp_error($blocked) ? $blocked->get_error_data() : array();
$t->equals('2027-02-05', $data['exceptions'][0]['date'] ?? '', 'and names the date that would lose its change');
$t->equals('WatchDOGS - assembly day', $ex->instances('M1')[3]['subject'], 'nothing was written while asking');

$result = $manager->update($series_id, watchdogs_input(array('title' => 'WatchDOGS drop-off', 'location' => 'Bus loop', 'start_time' => '07:30')), array('discard_exceptions' => 1));
$t->check(is_array($result), 'confirmed time edit saves', is_wp_error($result) ? $result->get_error_message() : '');
$patch = $ex->last_call('PATCH');
$t->equals('2027-01-08T07:30:00', $patch['body']['start']['dateTime'] ?? '', 'PATCH carries the new start time');
$t->check(isset($patch['body']['recurrence']), 'PATCH rewrites the recurrence');
$t->check(!empty($ex->masters['M1']['deleted']['2027-01-22']) && !empty($ex->masters['M1']['deleted']['2027-02-12']), 'excluded dates are deleted again after Exchange rebuilt them');
$t->equals($posts_before, sp_live_events(), 'the same post IDs: regenerated occurrences re-key their posts');
$t->equals('OCC_M1_2027-01-15T07:30', get_post_meta($jan15, '_outlook_event_id', true), 'posts now hold the new occurrence IDs');
$t->equals('2027-01-15 07:30:00', get_post_meta($jan15, '_EventStartDate', true), 'and the new time');
$t->equals($sheets_before, sp_sheets_by_event(), 'sheets survive the regenerated occurrences');
$t->equals(1, count($w['wpdb']->tables['wp_azure_volunteer_signups']), 'the sign-up survives');

$sync = sp_pull_sync($ex);
$t->equals(0, $sync['events_deleted'], 'pull sync after the rebuild trashes nothing');
$t->equals(7, count(sp_live_events()), 'and creates no duplicates');

// ---------------------------------------------------------------------
// Exclude a date that has a sign-up
// ---------------------------------------------------------------------

$blocked = $manager->update($series_id, watchdogs_input(array('title' => 'WatchDOGS drop-off', 'location' => 'Bus loop', 'start_time' => '07:30', 'excluded_dates' => "2027-01-15\n2027-01-22\n2027-02-12")));
$t->check(is_wp_error($blocked) && $blocked->get_error_code() === 'confirm_remove_signups', 'excluding a date with sign-ups asks first');
$t->equals(1, is_wp_error($blocked) ? $blocked->get_error_data()['signups'] : 0, 'and counts the sign-up');

$deletes = $ex->count_calls('DELETE');
$result = $manager->update($series_id, watchdogs_input(array('title' => 'WatchDOGS drop-off', 'location' => 'Bus loop', 'start_time' => '07:30', 'excluded_dates' => "2027-01-15\n2027-01-22\n2027-02-12")), array('remove_signups' => 1));
$t->check(is_array($result), 'confirmed exclusion saves');
$t->equals($deletes + 1, $ex->count_calls('DELETE'), 'one occurrence DELETE');
$t->check(strpos($ex->last_call('DELETE')['url'], 'OCC_M1_2027-01-15T07%3A30') !== false, 'deletes the Jan 15 occurrence');
$t->equals('trash', get_post_status($jan15), 'the Jan 15 post is trashed');
$t->check(!isset(sp_sheets_by_event()[$jan15]), 'its sheet goes with it (no orphan)');
$t->equals(5, count(sp_sheets_by_event()), 'the other five sheets stay');
$sync = sp_pull_sync($ex);
$t->equals('trash', get_post_status($jan15), 'a pull sync does not bring the excluded date back');
$t->equals(6, count(sp_live_events()), 'five occurrences plus the one-off');

// ---------------------------------------------------------------------
// Re-include it: Exchange can only restore it by rebuilding the series
// ---------------------------------------------------------------------

$result = $manager->update($series_id, watchdogs_input(array('title' => 'WatchDOGS drop-off', 'location' => 'Bus loop', 'start_time' => '07:30')));
$t->check(is_array($result), 're-including a date saves', is_wp_error($result) ? $result->get_error_message() : '');
$t->check(isset($ex->last_call('PATCH')['body']['recurrence']), 're-including rewrites the recurrence so Outlook rebuilds the date');
$t->equals(array(), $result['notices'] ?? array('x'), 'Outlook brought it back');
$t->equals('publish', get_post_status($jan15), 'the same Jan 15 post comes back from the trash');
$t->equals(6, count(sp_sheets_by_event()), 'and the volunteer template gives it a fresh sheet');
$live_rows = array_filter($w['wpdb']->tables['wp_azure_volunteer_sheets'], function ($row) { return ($row['status'] ?? '') !== 'trashed'; });
$t->equals(7, count($live_rows), 'one template and six dated sheets: no duplicates');

// ---------------------------------------------------------------------
// Outlook-side changes are recorded, not lost or silently applied
// ---------------------------------------------------------------------

$ex->masters['M1']['event']['subject'] = 'WatchDOGS (renamed in Outlook)';
$ex->delete_in_outlook('M1', '2027-02-19');
$ex->make_exception('M1', '2027-01-29', array('subject' => 'WatchDOGS - late start'));
$sync = sp_pull_sync($ex);
$state = Azure_Calendar_Series_Manager::get($series_id)['outlook_state'];
$t->equals('WatchDOGS (renamed in Outlook)', $state['drift']['title']['outlook'] ?? '', 'a series rename in Outlook is recorded as drift');
$t->equals('WatchDOGS drop-off', Azure_Calendar_Series_Manager::get($series_id)['title'], 'the plugin copy keeps its title');
$t->equals(array('2027-02-19'), $state['deleted_dates'], 'a date deleted in Outlook is recorded');
$t->equals('2027-01-29', $state['exceptions'][0]['date'] ?? '', 'a single date edited in Outlook is recorded');
$t->check(WP_Shim::logged('was changed in Outlook'), 'the change is logged');
$t->equals('WatchDOGS - late start', get_the_title(sp_post_on('2027-01-29')), 'the website shows the Outlook single-date change');

$deletes = $ex->count_calls('DELETE');
$result = $manager->update($series_id, watchdogs_input(array('title' => 'WatchDOGS drop-off', 'location' => 'Bus loop', 'start_time' => '07:30', 'end_time' => '08:30')), array('discard_exceptions' => 1));
$t->check(is_array($result), 'pushing a schedule change over Outlook edits works once confirmed');
$t->check(!empty($ex->masters['M1']['deleted']['2027-02-19']), 'the date deleted in Outlook stays deleted after the rebuild');
$t->equals('WatchDOGS drop-off', $ex->masters['M1']['event']['subject'], 'the plugin title is pushed back');
$t->check(empty(Azure_Calendar_Series_Manager::get($series_id)['outlook_state']['drift']), 'drift is cleared after a push');

// ---------------------------------------------------------------------
// Accept the Outlook version instead
// ---------------------------------------------------------------------

$ex->masters['M1']['event']['subject'] = 'WatchDOGS (Outlook wins)';
$ex->masters['M1']['event']['body'] = array('contentType' => 'text', 'content' => 'Edited in Outlook');
$patches = $ex->count_calls('PATCH');
$accepted = $manager->accept_outlook($series_id);
$t->check(is_array($accepted), 'accept the Outlook version', is_wp_error($accepted) ? $accepted->get_error_message() : '');
$t->equals('WatchDOGS (Outlook wins)', Azure_Calendar_Series_Manager::get($series_id)['title'], 'the plugin copy takes the Outlook title');
$t->check(in_array('2027-02-19', Azure_Calendar_Series_Manager::get($series_id)['excluded_dates'], true), 'Outlook-deleted dates become excluded dates');
$t->equals($patches, $ex->count_calls('PATCH'), 'accepting writes nothing to Outlook');

// ---------------------------------------------------------------------
// Delete
// ---------------------------------------------------------------------

sp_sign_up_on_event(sp_post_on('2027-02-26'), 502);
$blocked = $manager->delete($series_id);
$t->check(is_wp_error($blocked) && $blocked->get_error_code() === 'confirm_remove_signups', 'deleting a series with sign-ups asks first');
$t->check(isset($ex->masters['M1']), 'nothing deleted while asking');
$result = $manager->delete($series_id, array('remove_signups' => 1));
$t->check(is_array($result), 'confirmed delete works');
$t->check(!isset($ex->masters['M1']), 'the master is deleted in Outlook');
$t->equals(null, Azure_Calendar_Series_Manager::get($series_id), 'the series record is gone');
$t->equals(1, count(sp_live_events()), 'only the one-off event is left');
$t->equals(array(), sp_sheets_by_event(), 'no orphaned dated sheets');
$t->check(Azure_Volunteer_Signup::get_sheet($template_id) !== null, 'the volunteer series template is kept');

// ---------------------------------------------------------------------
// A series created in Outlook (not by the plugin): a time change there
// gives every date a new ID, and the pull sync keeps the same posts.
// ---------------------------------------------------------------------

$w = series_world();
$ex = $w['exchange'];
$ex->handle('POST', 'https://graph.microsoft.com/v1.0/users/watchdogscalendar@wilderptsa.net/calendars/CAL-W/events', array(
    'subject' => 'Art docent training',
    'start' => array('dateTime' => '2027-03-02T14:00:00', 'timeZone' => 'Pacific Standard Time'),
    'end' => array('dateTime' => '2027-03-02T15:00:00', 'timeZone' => 'Pacific Standard Time'),
    'recurrence' => array('pattern' => array('type' => 'weekly', 'interval' => 1, 'daysOfWeek' => array('tuesday')), 'range' => array('startDate' => '2027-03-02', 'endDate' => '2027-03-23')),
));
sp_pull_sync($ex);
$native_posts = sp_live_events();
$t->equals(4, count($native_posts), 'an Outlook-created series syncs four Tuesdays');
$t->equals('', (string) get_post_meta($native_posts[0], '_pta_series_id', true), 'it is not marked as a plugin series');
sp_add_volunteer_template('CAL-W', 'M1');
sp_sign_up_on_event($native_posts[1], 777);
$native_sheets = sp_sheets_by_event();
$ex->handle('PATCH', 'https://graph.microsoft.com/v1.0/users/x/events/M1', array(
    'start' => array('dateTime' => '2027-03-02T15:00:00', 'timeZone' => 'Pacific Standard Time'),
    'end' => array('dateTime' => '2027-03-02T16:00:00', 'timeZone' => 'Pacific Standard Time'),
));
$sync = sp_pull_sync($ex);
$t->equals(0, $sync['events_deleted'], 'after the time change in Outlook, the pull sync trashes nothing');
$t->equals($native_posts, sp_live_events(), 'and keeps the same posts');
$t->equals('2027-03-09 15:00:00', get_post_meta($native_posts[1], '_EventStartDate', true), 'with the new time');
$t->equals($native_sheets, sp_sheets_by_event(), 'so its volunteer sheets stay attached');
$t->equals(1, count($w['wpdb']->tables['wp_azure_volunteer_signups']), 'and the sign-up survives');

exit($t->finish() === 0 ? 0 : 1);
