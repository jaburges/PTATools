<?php
/** Volunteer MCP tools: listing, sheet detail, export and sheet writes. */
require_once __DIR__ . '/volunteer-mcp-fixture.php';

$t = new TestRunner('AI Connectors volunteer sheets');
$db = volunteer_fixture();

// ─── vol_list_sheets ────────────────────────────────────────────────
$list = volunteer_rpc('vol_list_sheets');
$t->equals(array(13, 11, 14, 10), array_column($list['sheets'], 'id'), 'upcoming: series template first, then undated and dated sheets soonest first; past sheet left out');
$t->equals('upcoming', $list['when'], 'default filter is upcoming');
$fair = $list['sheets'][3];
$t->equals('single', $fair['kind'], 'one-off sheet is single');
$t->equals(array('id' => 301, 'title' => 'Book Fair', 'start' => vol_day(10) . ' 15:00:00', 'url' => 'https://example.test/events/301/'), $fair['linked_event'], 'linked event id, title, start and link');
$t->equals(array(2, 5, 4, 1, 3), array($fair['slot_count'], $fair['spots_needed'], $fair['spots_filled'], $fair['spots_open'], $fair['signups']), 'slot count, spots needed, filled (party sizes), open and signup rows');
$t->check(strpos(wp_json_encode($list), 'Lovelace') === false && strpos(wp_json_encode($list), '@example.test') === false, 'listing carries no volunteer names or emails');
$t->equals(array('template_id' => 13, 'dates' => 1), $list['sheets'][0]['series'], 'template reports its series and number of dates');
$t->equals('series_date', $list['sheets'][2]['kind'], 'copied date is a series_date');
$t->equals(13, $list['sheets'][2]['series']['template_id'], 'series date points at its template');

$t->equals(array(12), array_column(volunteer_rpc('vol_list_sheets', array('when' => 'past'))['sheets'], 'id'), 'past: only sheets dated before today');
$t->equals(5, volunteer_rpc('vol_list_sheets', array('when' => 'all'))['total'], 'all: every sheet that is not trashed');
$range = volunteer_rpc('vol_list_sheets', array('when' => 'all', 'from' => vol_day(5), 'to' => vol_day(8)));
$t->equals(array(14), array_column($range['sheets'], 'id'), 'date range keeps only dated sheets inside it');
$t->equals(array(10), array_column(volunteer_rpc('vol_list_sheets', array('search' => 'library'))['sheets'], 'id'), 'search matches location');
$t->equals(array(11), array_column(volunteer_rpc('vol_list_sheets', array('status' => 'closed'))['sheets'], 'id'), 'status filter');
$paged = volunteer_rpc('vol_list_sheets', array('limit' => 2, 'page' => 2));
$t->equals(array(14, 10), array_column($paged['sheets'], 'id'), 'paging');
$t->equals(4, $paged['total'], 'total counts every match, not just the page');
$t->check(strpos(volunteer_rpc('vol_list_sheets', array('from' => '2026-02-30'), true), 'from must be a date') !== false, 'impossible dates rejected');
$t->check(strpos(volunteer_rpc('vol_list_sheets', array('when' => 'soon'), true), 'must be one of') !== false, 'unknown filter rejected by the schema');

// ─── vol_get_sheet ──────────────────────────────────────────────────
$sheet = volunteer_rpc('vol_get_sheet', array('id' => 10));
$t->equals('included', $sheet['personal_details'], 'administrator sees personal details');
$t->equals(array('Cashier', 'Setup'), array_column($sheet['slots'], 'name'), 'slots in sort order');
$cashier = $sheet['slots'][0];
$t->equals(array(3, 3, 0, 2), array($cashier['spots_needed'], $cashier['spots_filled'], $cashier['spots_open'], $cashier['signups_count']), 'per-slot fill counts');
$t->equals('3:00 PM – 4:00 PM', $cashier['time_label'], 'slot time label');
$t->equals(array('Ada Lovelace', 'ada.lovelace@example.test', 2, false), array($cashier['signups'][0]['name'], $cashier['signups'][0]['email'], $cashier['signups'][0]['party_size'], $cashier['signups'][0]['teen']), 'signup name, email and party size');
$t->check($cashier['signups'][1]['teen'] === true, 'teen sign-ups are marked');
$t->equals('Help sell books', $sheet['description'], 'description returned');
$template = volunteer_rpc('vol_get_sheet', array('id' => 13));
$t->equals(array(14), array_column($template['series']['dates'], 'sheet_id'), 'template lists its dated sheets');
$t->check(strpos(volunteer_rpc('vol_get_sheet', array('id' => 999), true), '404') === 0, 'unknown sheet is a 404');

// ─── vol_export_signups ─────────────────────────────────────────────
$export = volunteer_rpc('vol_export_signups', array('id' => 10));
$t->equals(array('Activity', 'Time', 'Name', 'Email', 'People', 'Signed up'), $export['columns'], 'same columns as the wp-admin CSV');
$t->equals(3, $export['count'], 'one row per person per slot');
$t->equals(array('activity' => 'Cashier', 'time' => '3:00 PM – 4:00 PM', 'name' => 'Ada Lovelace', 'email' => 'ada.lovelace@example.test', 'people' => '2', 'signed_up' => '2026-09-01 10:00:00'), $export['rows'][0], 'structured row');
$csv = volunteer_rpc('vol_export_signups', array('id' => 10, 'format' => 'csv'));
$t->check(strpos($csv['csv'], "Activity,Time,Name,Email,People,\"Signed up\"\n") === 0, 'CSV starts with the header row');
$t->check(strpos($csv['csv'], "'=Grace Hopper") !== false, 'CSV neutralises formula-like cells, as the wp-admin export does');
$t->equals('book-fair-helpers-signups.csv', $csv['filename'], 'CSV filename matches the wp-admin download');
$acts = Azure_Volunteer_Signup::get_activities(10);
$expected = Azure_Volunteer_Signup::export_rows(Azure_Volunteer_Signup::get_sheet(10), $acts, Azure_Volunteer_Signup::signups_for_activities($acts));
$t->equals(count($expected) - 1, $export['count'], 'export reuses the module\'s export_rows');

// ─── vol_create_sheet ───────────────────────────────────────────────
$created = volunteer_rpc('vol_create_sheet', array(
    'title' => ' Carnival <b>booths</b> ', 'description' => 'Run a booth', 'event_date' => vol_day(30) . ' 17:00',
    'event_location' => 'Field', 'allow_group' => true,
    'slots' => array(
        array('name' => 'Ring toss', 'spots_needed' => 2, 'slot_start' => '17:00', 'slot_end' => '18:00'),
        array('name' => 'Face paint', 'description' => 'Bring brushes'),
    ),
));
$t->equals('Carnival booths', $created['title'], 'title sanitized');
$t->equals(vol_day(30) . ' 17:00:00', $created['event_date'], 'date stored as a datetime');
$t->equals(array('single', 'open', true, null), array($created['kind'], $created['status'], $created['allow_group'], $created['linked_event']), 'new sheet is an open, unlinked single sheet');
$t->equals(array(vol_day(30) . ' 17:00:00', 2), array($created['slots'][0]['slot_start'], $created['slots'][0]['spots_needed']), 'slot times are pinned to the sheet date');
$t->equals(1, $created['slots'][1]['spots_needed'], 'spots_needed defaults to 1');
$t->equals(1, (int) $db->get_var('SELECT created_by FROM wp_azure_volunteer_sheets WHERE id = ' . (int) $created['id']), 'created_by is the connected user');

$linked = volunteer_rpc('vol_create_sheet', array('title' => 'Science Night tables', 'event_id' => 302, 'slots' => array(array('name' => 'Table'))));
$t->equals(array(302, vol_day(40) . ' 18:00:00', 'Gym'), array($linked['linked_event']['id'], $linked['event_date'], $linked['event_location']), 'linked create takes the event date and venue');

$before = (int) $db->get_var('SELECT COUNT(*) FROM wp_azure_volunteer_sheets');
foreach (array(
    'blank title' => array('title' => '   '),
    'bad date' => array('title' => 'X', 'event_date' => '14/09/2026'),
    'slot without name' => array('title' => 'X', 'slots' => array(array('spots_needed' => 2))),
    'too many spots' => array('title' => 'X', 'slots' => array(array('name' => 'A', 'spots_needed' => 501))),
    'string spots' => array('title' => 'X', 'slots' => array(array('name' => 'A', 'spots_needed' => 'lots'))),
    'unknown slot field' => array('title' => 'X', 'slots' => array(array('name' => 'A', 'user_id' => 20))),
    'slot id on create' => array('title' => 'X', 'slots' => array(array('id' => 100, 'name' => 'A'))),
    'time without a date' => array('title' => 'X', 'slots' => array(array('name' => 'A', 'slot_start' => '15:00'))),
    'not a calendar event' => array('title' => 'X', 'event_id' => 900),
    'missing event' => array('title' => 'X', 'event_id' => 12345),
) as $label => $args) {
    $error = volunteer_rpc('vol_create_sheet', $args, true);
    $t->check(strpos($error, '400') === 0, "create rejects $label", $error);
}
$t->equals($before, (int) $db->get_var('SELECT COUNT(*) FROM wp_azure_volunteer_sheets'), 'rejected creates write nothing');

// ─── vol_update_sheet ───────────────────────────────────────────────
$updated = volunteer_rpc('vol_update_sheet', array('id' => 11, 'title' => 'Garden crew (spring)', 'status' => 'open',
    'slots' => array(array('id' => 110, 'spots_needed' => 6), array('name' => 'Mulching', 'spots_needed' => 2))));
$t->equals(array('Garden crew (spring)', 'open', 'Courtyard'), array($updated['title'], $updated['status'], $updated['event_location']), 'only sent fields change');
$t->equals(array(array('Weeding', 6), array('Mulching', 2)), array_map(function ($s) { return array($s['name'], $s['spots_needed']); }, $updated['slots']), 'slot patched by id and new slot appended');
$t->check(strpos(volunteer_rpc('vol_update_sheet', array('id' => 10, 'slots' => array(array('id' => 100, 'spots_needed' => 2))), true), 'already has 3 spaces taken') !== false, 'cannot shrink a slot below the spaces already taken');
$t->check(strpos(volunteer_rpc('vol_update_sheet', array('id' => 10, 'slots' => array(array('id' => 110, 'name' => 'Moved'))), true), 'not on this sheet') !== false, 'slots from another sheet are refused');
$t->check(strpos(volunteer_rpc('vol_update_sheet', array('id' => 10, 'event_date' => vol_day(3)), true), 'takes its date from its linked event') !== false, 'linked sheets keep their event date');
$t->check(strpos(volunteer_rpc('vol_update_sheet', array('id' => 11), true), 'at least one field') !== false, 'an empty update is refused');
$t->check(strpos(volunteer_rpc('vol_update_sheet', array('id' => 13, 'slots' => array(array('name' => 'Extra'))), true), 'Slots on a series template') !== false, 'template slots are not edited over MCP');
$t->equals('Cashier', $db->get_var('SELECT name FROM wp_azure_volunteer_activities WHERE id = 100'), 'refused updates change nothing');
$series = volunteer_rpc('vol_update_sheet', array('id' => 13, 'title' => 'Art Docent (Room 4)', 'event_location' => 'Room 4'));
$t->equals(1, $series['series_dates_updated'], 'template field edits reach every date');
$t->equals(array('Art Docent (Room 4)', 'Room 4'), array_values((array) $db->get_row('SELECT title, event_location FROM wp_azure_volunteer_sheets WHERE id = 14')), 'the dated sheet took the new title and location');
$t->equals(1, (int) $db->get_var('SELECT COUNT(*) FROM wp_azure_volunteer_signups WHERE activity_id = 140'), 'series edits keep signups on dated sheets');

// ─── vol_link_sheet / vol_unlink_sheet ──────────────────────────────
$t->check(strpos(volunteer_rpc('vol_link_sheet', array('id' => 10, 'event_id' => 302), true), 'Unlink it with vol_unlink_sheet first') !== false, 'moving a linked sheet requires an unlink first');
$t->check(strpos(volunteer_rpc('vol_link_sheet', array('id' => 14, 'event_id' => 302), true), 'Only single sheets') !== false, 'series dates follow their series');
$same = volunteer_rpc('vol_link_sheet', array('id' => 10, 'event_id' => 301));
$t->equals('Already linked to that event.', $same['note'], 'relinking the same event is a no-op');
$t->check(strpos(volunteer_rpc('vol_unlink_sheet', array('id' => 10), true), 'needs confirm=true') !== false, 'unlink needs confirm=true');
$unlinked = volunteer_rpc('vol_unlink_sheet', array('id' => 10, 'confirm' => true));
$t->equals(array(301, null, 3), array($unlinked['unlinked_event_id'], $unlinked['linked_event'], $unlinked['signups']), 'unlink detaches the event and keeps signups');
$t->check(strpos(volunteer_rpc('vol_unlink_sheet', array('id' => 10, 'confirm' => true), true), 'not linked') !== false, 'unlinking twice is refused');
$t->check(strpos(volunteer_rpc('vol_unlink_sheet', array('id' => 14, 'confirm' => true), true), 'done in wp-admin') !== false, 'series dates cannot be unlinked');
$relinked = volunteer_rpc('vol_link_sheet', array('id' => 10, 'event_id' => 302));
$t->equals(array(302, vol_day(40) . ' 18:00:00', 'Library'), array($relinked['linked_event']['id'], $relinked['event_date'], $relinked['event_location']), 'link takes the event date and keeps an existing location');

$t->check(strpos(volunteer_rpc('vol_link_sheet', array('id' => 12, 'event_id' => 401, 'series' => true), true), 'has 1 signups') !== false, 'a sheet with signups cannot become a series template');
$t->check(strpos(volunteer_rpc('vol_link_sheet', array('id' => (int) $created['id'], 'event_id' => 402, 'series' => true), true), 'Sheet 13 is already the template') !== false, 'a series has at most one template');
$db->update('wp_azure_volunteer_sheets', array('status' => 'trashed'), array('id' => 13));
$db->update('wp_azure_volunteer_sheets', array('status' => 'trashed'), array('id' => 14));
$template = volunteer_rpc('vol_link_sheet', array('id' => (int) $created['id'], 'event_id' => 402, 'series' => true));
$t->equals(array('series_template', 3, null, null), array($template['kind'], $template['series_dates_created'], $template['event_date'], $template['linked_event']), 'series link turns the sheet into a template copied onto every date');
$t->equals(array(401, 402, 403), array_column($template['series']['dates'], 'event_id'), 'one dated sheet per event in the series');
$copy = volunteer_rpc('vol_get_sheet', array('id' => $template['series']['dates'][0]['sheet_id']));
$t->equals(array('Ring toss', vol_day(7) . ' 17:00:00'), array($copy['slots'][0]['name'], $copy['slots'][0]['slot_start']), 'copied slots move to each event\'s date');

// ─── vol_remove_slot ────────────────────────────────────────────────
$t->check(strpos(volunteer_rpc('vol_remove_slot', array('id' => 10, 'slot_id' => 100), true), 'needs confirm=true') !== false, 'remove slot needs confirm=true');
$t->check(strpos(volunteer_rpc('vol_remove_slot', array('id' => 10, 'slot_id' => 110, 'confirm' => true), true), '404') === 0, 'slot from another sheet is a 404');
$t->check(strpos(volunteer_rpc('vol_remove_slot', array('id' => (int) $template['id'], 'slot_id' => (int) $template['slots'][0]['id'], 'confirm' => true), true), 'series template') !== false, 'template slots cannot be removed over MCP');
$removed = volunteer_rpc('vol_remove_slot', array('id' => 10, 'slot_id' => 100, 'confirm' => true));
$t->equals(array(100, 2, array('Setup')), array($removed['removed_slot_id'], $removed['removed_signups'], array_column($removed['slots'], 'name')), 'remove deletes the slot and its signups only');
$t->equals(0, (int) $db->get_var('SELECT COUNT(*) FROM wp_azure_volunteer_signups WHERE activity_id = 100'), 'its signups are gone');
$t->equals(1, (int) $db->get_var('SELECT COUNT(*) FROM wp_azure_volunteer_signups WHERE activity_id = 101'), 'other slots keep theirs');

// ─── Module switch ──────────────────────────────────────────────────
WP_Shim::$settings['enable_volunteer'] = false;
$t->check(strpos(volunteer_rpc('vol_list_sheets', array(), true), 'not available') !== false, 'tools stop working when the Volunteer module is switched off');

exit($t->finish() > 0 ? 1 : 0);
