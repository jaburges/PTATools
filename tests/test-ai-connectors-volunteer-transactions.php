<?php
/** Volunteer MCP: fail each step independently and compare all three tables after rollback. */
require_once __DIR__ . '/volunteer-mcp-fixture.php';

class Azure_Upcoming_Module {
    public static $invalidations = array();
    public static function invalidate_cache() {
        self::$invalidations[] = end($GLOBALS['wpdb']->trace);
    }
}

function volunteer_snapshot($db) {
    $rows = array();
    foreach (array('sheets', 'activities', 'signups') as $table) {
        $rows[$table] = $db->get_results("SELECT * FROM wp_azure_volunteer_{$table} ORDER BY id", ARRAY_A);
    }
    return $rows;
}

$t = new TestRunner('AI Connectors volunteer transactions');
$create = array('title' => 'New sheet', 'slots' => array(array('name' => 'A'), array('name' => 'B')));
$edit = array('id' => 10, 'title' => 'Edited', 'slots' => array(array('id' => 100, 'spots_needed' => 4), array('name' => 'C')));
$series = array('id' => 11, 'event_id' => 402, 'series' => true);
$remove = array('id' => 10, 'slot_id' => 100, 'confirm' => true);
$db = volunteer_fixture();
$db->engines = 2;
$error = volunteer_rpc('vol_remove_slot', $remove, true);
$t->check(strpos($error, '500:') === 0 && !in_array('START TRANSACTION', $db->trace, true), 'nontransactional tables prevent writes');
$t->equals(3, volunteer_rpc('vol_get_sheet', array('id' => 10))['signups'], 'reads still work and all signups remain');

// Label => tool, arguments, SQL fragment, optional occurrence and wpdb return value.
foreach (array(
    'isolation' => array('vol_create_sheet', $create, 'SET TRANSACTION'),
    'begin' => array('vol_create_sheet', $create, 'START TRANSACTION'),
    'new sheet' => array('vol_create_sheet', $create, 'INSERT INTO wp_azure_volunteer_sheets'),
    'second new slot' => array('vol_create_sheet', $create, 'INSERT INTO wp_azure_volunteer_activities', 2),
    'capacity check' => array('vol_update_sheet', $edit, 'FROM wp_azure_volunteer_signups'),
    'sheet update' => array('vol_update_sheet', $edit, 'UPDATE wp_azure_volunteer_sheets'),
    'slot update' => array('vol_update_sheet', $edit, 'UPDATE wp_azure_volunteer_activities'),
    'slot append' => array('vol_update_sheet', $edit, 'INSERT INTO wp_azure_volunteer_activities'),
    'series propagation' => array('vol_update_sheet', array('id' => 13, 'title' => 'New'), 'UPDATE wp_azure_volunteer_sheets', 2),
    'link' => array('vol_link_sheet', array('id' => 11, 'event_id' => 302), 'UPDATE wp_azure_volunteer_sheets'),
    'unlink' => array('vol_unlink_sheet', array('id' => 10, 'confirm' => true), 'UPDATE wp_azure_volunteer_sheets'),
    'series signup check' => array('vol_link_sheet', $series, 'FROM wp_azure_volunteer_signups'),
    'template conversion' => array('vol_link_sheet', $series, 'UPDATE wp_azure_volunteer_sheets'),
    'second date' => array('vol_link_sheet', $series, 'INSERT INTO wp_azure_volunteer_sheets', 2),
    'second date slot copy' => array('vol_link_sheet', $series, 'INSERT INTO wp_azure_volunteer_activities', 2),
    'signup delete' => array('vol_remove_slot', $remove, 'DELETE FROM wp_azure_volunteer_signups'),
    'short signup delete' => array('vol_remove_slot', $remove, 'DELETE FROM wp_azure_volunteer_signups', 1, 1),
    'slot delete' => array('vol_remove_slot', $remove, 'DELETE FROM wp_azure_volunteer_activities'),
    'missing slot at delete' => array('vol_remove_slot', $remove, 'DELETE FROM wp_azure_volunteer_activities', 1, 0),
    'readback' => array('vol_remove_slot', $remove, 'FROM wp_azure_volunteer_activities', 2),
    'commit' => array('vol_remove_slot', $remove, 'COMMIT'),
) as $label => $case) {
    $db = volunteer_fixture();
    list($tool, $args, $sql) = $case;
    if ($args === $series) {
        $db->exec("UPDATE wp_azure_volunteer_sheets SET status = 'trashed' WHERE id IN (13, 14)");
    }
    $before = volunteer_snapshot($db);
    $db->trace = array();
    $db->fail_sql = $sql;
    $db->fail_nth = $case[3] ?? 1;
    $db->fail_result = $case[4] ?? false;
    $error = volunteer_rpc($tool, $args, true);
    $t->check($db->fail_nth === 0 && strpos($error, '500:') === 0 && strpos($error, '@example.test') === false,
        "$label: database failure is a redacted tool error", $error);
    if (!in_array($label, array('isolation', 'begin'), true)) {
        $t->check(in_array('ROLLBACK', $db->trace, true), "$label: transaction rolled back");
    }
    $t->equals($before, volunteer_snapshot($db), "$label: no partial change");
    $t->equals('error', $db->get_var('SELECT status FROM wp_azure_ai_audit ORDER BY id DESC LIMIT 1'), "$label: audited as failure");
}

$db = volunteer_fixture();
$db->exec("CREATE TRIGGER fail_slot BEFORE DELETE ON wp_azure_volunteer_activities
           BEGIN SELECT RAISE(ABORT, 'ada.lovelace@example.test'); END");
$before = volunteer_snapshot($db);
$error = volunteer_rpc('vol_remove_slot', $remove, true);
$t->check(strpos($error, '500:') === 0 && strpos($error, '@example.test') === false && volunteer_snapshot($db) === $before,
    'an exception after deleting signups also restores every row');
$t->equals(array(), Azure_Upcoming_Module::$invalidations, 'failed writes never invalidate the upcoming cache');

$db = volunteer_fixture();
$db->trace = array();
volunteer_rpc('vol_update_sheet', array('id' => 10, 'slots' => array(array('id' => 100, 'spots_needed' => 2))), true);
$t->check(preg_match('/REPEATABLE READ.*START TRANSACTION.*sheets WHERE id = 10 FOR UPDATE.*activities WHERE sheet_id = 10[^\n]+FOR UPDATE.*signups WHERE activity_id IN \(100,101\)[^\n]+FOR UPDATE.*ROLLBACK/s',
    implode("\n", $db->trace)) === 1, 'capacity guard locks the sheet, slots and signups before rejecting a shrink');
$db->trace = array();
$deleted = volunteer_rpc('vol_remove_slot', $remove);
$t->check(preg_match('/signups WHERE activity_id IN \(100\)[^\n]+FOR UPDATE.*DELETE FROM wp_azure_volunteer_signups.*DELETE FROM wp_azure_volunteer_activities.*COMMIT/s',
    implode("\n", $db->trace)) === 1 && $deleted['removed_signups'] === 2, 'delete locks signup range before both deletes and commit');
$t->equals(array('COMMIT'), Azure_Upcoming_Module::$invalidations, 'cache invalidated only after commit');
$empty = volunteer_rpc('vol_remove_slot', array('id' => 11, 'slot_id' => 110, 'confirm' => true));
$t->equals(0, $empty['removed_signups'], 'a truly empty slot can be deleted');

exit($t->finish() > 0 ? 1 : 0);
