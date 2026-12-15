<?php
/**
 * Door check-in from the PTSA Board app: the performance list, scanning a
 * code against the night at the door, and undoing a scan.
 *
 * Run: php tests/test-ptsa-rest-tickets.php
 */

require_once __DIR__ . '/wp-shim.php';
require_once __DIR__ . '/sqlite-wpdb.php';

if (!defined('AZURE_PLUGIN_PATH')) {
    define('AZURE_PLUGIN_PATH', dirname(__DIR__) . '/Azure Plugin/');
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
}
if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags($s) { return strip_tags((string) $s); }
}
if (!function_exists('wp_salt')) {
    function wp_salt($scheme = 'auth') { return 'test-salt-' . $scheme; }
}
function rest_ensure_response($data) { return $data; }
function register_rest_route($ns, $route, $args) { PRT::$routes[$ns . $route] = $args; return true; }
function get_current_user_id() { return PRT::$user; }
function get_userdata($id) { return $id === 7 ? (object) array('display_name' => 'Door Dana') : false; }
function get_the_title($id) { return $id === 900 ? 'Wilder Gym' : ''; }
function wc_get_product($id) { return PRT::$products[$id] ?? null; }
function wc_get_products($args) { return array_keys(PRT::$products); }
function current_user_can($cap) { return in_array($cap, PRT::$caps, true); }
function get_post($id) {
    return in_array($id, array(71, 72), true)
        ? (object) array('ID' => $id, 'post_type' => 'pta_event', 'post_status' => 'publish', 'post_author' => $id === 71 ? 7 : 8)
        : null;
}
function apply_filters($hook, $value, ...$args) { return $value; }
function mysql2date($format, $date) { return wp_date($format, strtotime($date)); }
function absint($v) { return abs((int) $v); }
function wp_unslash($v) { return $v; }
function check_ajax_referer(...$args) { return true; }
function wp_send_json_error($data) { throw new RuntimeException('denied', 403); }
function wp_send_json_success($data) { throw new RuntimeException('accepted', 200); }
function prt_ajax_scan($code, $performance) {
    $_POST = array('ticket_code' => $code, 'product_id' => $performance);
    $module = (new ReflectionClass(Azure_Tickets_Module::class))->newInstanceWithoutConstructor();
    try {
        $module->ajax_checkin();
    } catch (RuntimeException $e) {
        return $e->getCode();
    }
    return 0;
}

class WP_REST_Request implements ArrayAccess {
    private $params; private $json; private $headers;
    public function __construct(array $params = array(), array $json = array(), array $headers = array()) { $this->params = $params; $this->json = $json; $this->headers = $headers; }
    public function get_json_params() { return $this->json; }
    public function get_header($k) { return $this->headers[strtolower($k)] ?? null; }
    public function offsetExists($k): bool { return isset($this->params[$k]); }
    public function offsetGet($k): mixed { return $this->params[$k] ?? null; }
    public function offsetSet($k, $v): void { $this->params[$k] = $v; }
    public function offsetUnset($k): void { unset($this->params[$k]); }
}

class PRT_Product {
    private $name; private $type;
    public function __construct($name, $type = 'ticket') { $this->name = $name; $this->type = $type; }
    public function get_name() { return $this->name; }
    public function get_type() { return $this->type; }
}

class PRT {
    public static $routes = array();
    public static $products = array();
    public static $user = 7;
    public static $signed_in_checks = 0;
    public static $caps = array();
}

require_once AZURE_PLUGIN_PATH . 'includes/class-event-cpt.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-tickets-layout.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-tickets-inventory.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-tickets-config.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-tickets-module.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-tickets-checkin.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-ptsa-rest-tickets.php';

$GLOBALS['wpdb'] = tickets_test_wpdb();
$wpdb = $GLOBALS['wpdb'];
if ($wpdb->is_mysql()) {
    $src = file_get_contents(AZURE_PLUGIN_PATH . 'includes/class-tickets-module.php');
    preg_match('/\$sql_tickets = "CREATE TABLE \$table_tickets \((.*?)\) \$charset_collate;"/s', $src, $t_ddl);
    preg_match('/\$sql_checkins = "CREATE TABLE \$table_checkins \((.*?)\) \$charset_collate;"/s', $src, $c_ddl);
    foreach (array('wp_azure_tickets' => $t_ddl[1], 'wp_azure_ticket_checkins' => $c_ddl[1]) as $table => $ddl) {
        $wpdb->exec("DROP TABLE IF EXISTS $table");
        $wpdb->exec("CREATE TABLE $table ($ddl) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");
    }
} else {
    $wpdb->exec("CREATE TABLE wp_azure_tickets (
        id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER, product_id INTEGER, event_id INTEGER, venue_id INTEGER,
        section_id TEXT, row_letter TEXT, seat_number INTEGER, attendee_name TEXT, attendee_email TEXT,
        ticket_code TEXT UNIQUE, qr_data TEXT, status TEXT DEFAULT 'active', checked_in_at TEXT, checked_in_by INTEGER, created_at TEXT)");
    $wpdb->exec("CREATE TABLE wp_azure_ticket_checkins (
        id INTEGER PRIMARY KEY AUTOINCREMENT, ticket_id INTEGER, action TEXT, user_id INTEGER, device_info TEXT, notes TEXT, created_at TEXT)");
}

Azure_Tickets_Config::$now = strtotime('2026-11-13 18:30:00 America/Los_Angeles');

$VENUE = 900;
$FRI = 501;
$SAT = 502;
$PAST = 503;
PRT::$products = array(
    $FRI  => new PRT_Product('Peter Pan – Fri 13 Nov'),
    $SAT  => new PRT_Product('Peter Pan – Sat 14 Nov'),
    $PAST => new PRT_Product('Spring Show'),
    77    => new PRT_Product('Hoodie', 'simple'),
);
WP_Shim::$post_meta[$VENUE]['_azure_seating_layout'] = json_encode(array('blocks' => array(
    array('id' => 'left', 'type' => 'rectangle', 'name' => 'Left', 'price' => 15, 'startRow' => 'D', 'rowCount' => 2, 'seatsPerRow' => 8),
)));
foreach (array($FRI => '2026-11-13T19:00', $SAT => '2026-11-14T19:00', $PAST => '2026-05-01T19:00') as $id => $when) {
    WP_Shim::$post_meta[$id]['_ticket_venue_id'] = $VENUE;
    WP_Shim::$post_meta[$id]['_ticket_event_date'] = $when;
}

$ticket = function ($code, $product, $row, $seat, $name, $status = 'active') use ($wpdb) {
    $wpdb->insert('wp_azure_tickets', array(
        'order_id' => 1, 'product_id' => $product, 'section_id' => 'left', 'row_letter' => $row, 'seat_number' => $seat,
        'attendee_name' => $name, 'ticket_code' => $code, 'qr_data' => $code, 'status' => $status, 'created_at' => '2026-11-01 10:00:00',
    ));
};
$ticket('FRIAAAAAA2', $FRI, 'D', 4, 'Jane Smith');
$ticket('FRIBBBBBB3', $FRI, 'D', 5, '');
$ticket('FRICCCCCC4', $FRI, 'E', 1, 'Gone', 'cancelled');
$ticket('SATAAAAAA2', $SAT, 'D', 4, 'Sam');

$t = new TestRunner('PTSA REST tickets');
$R = 'Azure_PTSA_REST_Tickets';

// ── Routes ─────────────────────────────────────────────────────────────
function __auth__($request) { PRT::$signed_in_checks++; return true; }
$R::register('ptsa/v1', '__auth__');
$t->equals(
    array('ptsa/v1/tickets/performances', 'ptsa/v1/tickets/performances/(?P<id>\d+)', 'ptsa/v1/tickets/performances/(?P<id>\d+)/seats', 'ptsa/v1/tickets/checkin', 'ptsa/v1/tickets/lookup', 'ptsa/v1/tickets/(?P<id>\d+)/undo', 'ptsa/v1/tickets/door'),
    array_keys(PRT::$routes),
    'the seven door routes are registered'
);
$t->equals('__auth__', PRT::$routes['ptsa/v1/tickets/performances']['permission_callback'], 'the performance list needs the app sign-in');
$t->equals('__auth__', PRT::$routes['ptsa/v1/tickets/performances/(?P<id>\d+)']['permission_callback'], 'and so does the door list');
$t->equals('__auth__', PRT::$routes['ptsa/v1/tickets/performances/(?P<id>\d+)/seats']['permission_callback'], 'and the seat map, which a door token can\'t reach');
$r = $R::get_seats(new WP_REST_Request(array('id' => 501)));
$t->check($r instanceof WP_Error && $r->get_error_data()['status'] === 403, 'the seat map shows buyers\' details, so it needs manage_woocommerce');
$t->equals('__return_true', PRT::$routes['ptsa/v1/tickets/door']['permission_callback'], 'swapping a PIN for a door token is open; the PIN is the check');
$gate = PRT::$routes['ptsa/v1/tickets/checkin']['permission_callback'];
$t->check($gate(new WP_REST_Request()) === true && PRT::$signed_in_checks === 1, 'check-in without a door token falls through to the app sign-in');

// ── Performance list ───────────────────────────────────────────────────
$t->check($R::list_performances(new WP_REST_Request()) instanceof WP_Error, 'sign-in alone does not list performances or PINs');
$t->check($R::get_performance(new WP_REST_Request(array('id' => $FRI))) instanceof WP_Error, 'sign-in alone cannot read the door list');
PRT::$caps = array('scan_tickets');
$list = $R::list_performances(new WP_REST_Request());
$t->equals(array($FRI, $SAT), array_column($list, 'id'), 'upcoming performances only (not last spring, not the hoodie), earliest first');
$t->equals('Fri 13 Nov, 7:00pm', $list[0]['when'], 'with the time in the site timezone');
$t->equals('Wilder Gym', $list[0]['venue'], 'and the venue name');
$t->check($list[0]['has_seats'] === true, 'and whether it has a seating plan to show');
$t->equals(array('sold' => 2, 'checked_in' => 0), $list[0]['stats'], 'sold counts active tickets, not cancelled ones');

// ── Lookup (scan without checking in) ──────────────────────────────────
$look = function ($code, $product) use ($R) {
    return $R::lookup(new WP_REST_Request(array(), array('code' => $code, 'product_id' => $product)));
};
$r = $look('friaaaaaa2', $FRI);
$t->check($r['success'] && $r['status'] === 'valid', 'lookup: a good ticket for tonight is valid');
$t->equals('Left · Row D, Seat 4', $r['ticket']['seat'], 'lookup: with the seat');
$t->equals(array('sold' => 2, 'checked_in' => 0), $r['stats'], 'lookup: and the counter, unchanged');
$t->equals('active', $wpdb->get_var("SELECT status FROM wp_azure_tickets WHERE ticket_code = 'FRIAAAAAA2'"), 'lookup: the ticket is not checked in');
$t->equals('0', (string) $wpdb->get_var('SELECT COUNT(*) FROM wp_azure_ticket_checkins'), 'lookup: and nothing is logged');
$t->equals('wrong_performance', $look('SATAAAAAA2', $FRI)['status'], 'lookup: Saturday\'s ticket on Friday is refused like a check-in');
$t->equals('invalid', $look('FRICCCCCC4', $FRI)['status'], 'lookup: a cancelled ticket is invalid');
$t->equals('not_found', $look('NOPE234567', $FRI)['status'], 'lookup: an unknown code is not found');
$t->equals('not_found', $look('', $FRI)['status'], 'lookup: an empty scan is not a ticket');
$t->check($look('FRIBBBBBB3', 77) instanceof WP_Error, 'lookup: needs a ticket performance');

// ── Scanning ───────────────────────────────────────────────────────────
$scan = function ($code, $product) use ($R) {
    return $R::checkin(new WP_REST_Request(array(), array('code' => $code, 'product_id' => $product)));
};
$r = $scan('friaaaaaa2', $FRI);
$t->check($r['success'] && $r['status'] === 'success', 'a valid ticket for tonight checks in (case does not matter)');
$t->equals('Left · Row D, Seat 4', $r['ticket']['seat'], 'the door sees the seat');
$t->equals('Jane Smith', $r['ticket']['attendee'], 'and the name');
$t->equals(array('sold' => 2, 'checked_in' => 1), $r['stats'], 'the counter moves');
$t->equals('7', (string) $wpdb->get_var("SELECT checked_in_by FROM wp_azure_tickets WHERE ticket_code = 'FRIAAAAAA2'"), 'the scan is recorded against the signed-in user');
$t->equals('checkin', $wpdb->get_var("SELECT action FROM wp_azure_ticket_checkins WHERE ticket_id = 1"), 'and logged');

$r = $scan('FRIAAAAAA2', $FRI);
$t->check(!$r['success'] && $r['status'] === 'already_used', 'a second scan is refused');
$t->equals('Door Dana', $r['ticket']['checked_in_by'], 'saying who scanned it');
$t->equals('already_used', $look('FRIAAAAAA2', $FRI)['status'], 'lookup after check-in: already used');
$t->check($r['ticket']['checked_in_time'] !== '', 'and when');

$r = $scan('SATAAAAAA2', $FRI);
$t->check(!$r['success'] && $r['status'] === 'wrong_performance', 'Saturday\'s ticket is refused on Friday');
$t->equals('This ticket is for Peter Pan – Sat 14 Nov', $r['message'], 'naming the right night');
$t->equals('active', $wpdb->get_var("SELECT status FROM wp_azure_tickets WHERE ticket_code = 'SATAAAAAA2'"), 'and it stays valid for Saturday');

$r = $scan('FRICCCCCC4', $FRI);
$t->check(!$r['success'] && $r['status'] === 'invalid' && $r['message'] === 'Ticket has been cancelled', 'a cancelled ticket says so');

$r = $scan('NOPE234567', $FRI);
$t->check(!$r['success'] && $r['status'] === 'not_found', 'an unknown code is not found');
$r = $scan('{"nope":1}', $FRI);
$t->check(!$r['success'] && $r['status'] === 'not_found', 'a QR that is not a ticket reads as not found');

$r = $scan('FRIBBBBBB3', 77);
$t->check($r instanceof WP_Error && $r->get_error_message() === 'Choose a performance first.', 'scanning needs a ticket performance');
$t->equals('active', $wpdb->get_var("SELECT status FROM wp_azure_tickets WHERE ticket_code = 'FRIBBBBBB3'"), 'and checks nothing in without one');

$r = $scan('FRIBBBBBB3', $FRI);
$t->equals('Guest', $r['ticket']['attendee'], 'a ticket without a name shows Guest');

// ── Door list and undo ─────────────────────────────────────────────────
$perf = $R::get_performance(new WP_REST_Request(array('id' => $FRI)));
$t->equals(array('D4', 'D5'), array_map(function ($x) { return preg_replace('/.*Row (\w), Seat (\d+).*/', '$1$2', $x['seat']); }, $perf['tickets']), 'the door list has tonight\'s tickets by seat, without the cancelled one');
$t->equals(array('used', 'used'), array_column($perf['tickets'], 'status'), 'with their status');
$t->check($R::get_performance(new WP_REST_Request(array('id' => 77))) instanceof WP_Error, 'a non-ticket product is not a performance');

$id = (int) $perf['tickets'][0]['id'];
$r = $R::undo(new WP_REST_Request(array('id' => $id)));
$t->check($r['success'] && $r['ticket']['status'] === 'active', 'undo puts the ticket back');
$t->equals(array('sold' => 2, 'checked_in' => 1), $r['stats'], 'and the counter goes down');
$t->check($R::undo(new WP_REST_Request(array('id' => $id))) instanceof WP_Error, 'undoing a ticket that is not checked in is refused');
$r = $scan('FRIAAAAAA2', $FRI);
$t->check($r['success'], 'and it can be scanned again');
$t->equals('', $list[0]['door_pin'], 'signed-in callers see the door PIN on each performance; blank when none is set');

// ── Door PIN (volunteers without a sign-in) ────────────────────────────
$D = 'Azure_Tickets_Door';
$t->equals('', $D::clean_pin('12345'), 'a PIN needs at least 6 digits');
$t->equals('', $D::clean_pin('123456789'), 'and at most 8');
$t->equals('246810', $D::clean_pin(' 246-810 '), 'spaces and dashes are dropped');

$open = function ($pin) use ($R) {
    return $R::open_door(new WP_REST_Request(array(), array('pin' => $pin)));
};
$r = $open('246810');
$t->check($r instanceof WP_Error && $r->get_error_data()['status'] === 401, 'no performance has a PIN yet, so none opens');

WP_Shim::$post_meta[$FRI][$D::META_PIN] = '246810';
WP_Shim::$post_meta[$SAT][$D::META_PIN] = '135790';
WP_Shim::$transients = array();
$fri_start = Azure_Tickets_Config::event_ts($FRI);
Azure_Tickets_Config::$now = $fri_start - 1800;
$r = $open('246810');
$t->check(is_array($r) && $r['token'] !== '', 'Friday\'s PIN opens Friday half an hour before the show');
$t->equals($FRI, $r['performance']['id'], 'naming the performance');
$t->check(!isset($r['performance']['stats']) && !isset($r['performance']['door_pin']), 'without the counter or the PIN');
$t->equals($fri_start + 8 * HOUR_IN_SECONDS, $r['expires_at'], 'and it lasts until 8 hours after the start');
$fri_token = $r['token'];

// Delegated check-in is per linked performance, without global lookup, PINs or undo.
PRT::$caps = array('pta_ticket_scan');
$t->equals(array(), $R::list_performances(new WP_REST_Request()), 'unlinked performances are not delegated');
WP_Shim::$post_meta[$FRI]['_ticket_event_id'] = 71;
WP_Shim::$post_meta[$SAT]['_ticket_event_id'] = 72;
$assigned = $R::list_performances(new WP_REST_Request());
$t->equals(array($FRI), array_column($assigned, 'id'), 'only the assigned performance is visible');
$t->check(!isset($assigned[0]['door_pin']), 'delegation does not disclose the door PIN');
$t->check($R::get_performance(new WP_REST_Request(array('id' => $FRI))) instanceof WP_Error, 'scanner cannot browse ticket holders');
$t->check($R::undo(new WP_REST_Request(array('id' => 1))) instanceof WP_Error, 'scanner cannot undo');
$t->check($look('FRIAAAAAA2', $FRI) instanceof WP_Error, 'scanner cannot look up by code');
$t->check($scan('SATAAAAAA2', $SAT) instanceof WP_Error, 'no check-in for an unrelated performance');
$r = $scan('SATAAAAAA2', $FRI);
$t->check($r['status'] === 'not_found' && !isset($r['ticket']), 'a foreign code cannot reveal its attendee or event');
$ticket('FRIDDDDDD5', $FRI, 'E', 2, 'Assigned');
$r = $scan('FRIDDDDDD5', $FRI);
$t->check($r['success'] && !isset($r['ticket']['checked_in_by']) && !isset($r['stats']), 'assigned check-in succeeds with limited data');
$t->check(!Azure_Tickets_Module::can_manage_seats($FRI), 'check-in does not grant seating');
$t->equals(403, prt_ajax_scan('SATAAAAAA2', 0), 'delegated web scanner cannot request all events');
$t->equals(403, prt_ajax_scan('SATAAAAAA2', $FRI), 'web check-in validates the actual ticket against the selector');
$t->equals(403, prt_ajax_scan('SATAAAAAA2', $SAT), 'web check-in cannot select another event');
$t->equals('active', $wpdb->get_var("SELECT status FROM wp_azure_tickets WHERE ticket_code = 'SATAAAAAA2'"), 'rejected requests do not change the ticket');
$ticket('FRIEEEEEX6', $FRI, 'E', 3, 'Assigned Web');
$t->equals(200, prt_ajax_scan('FRIEEEEEX6', $FRI), 'web check-in admits an assigned ticket');
PRT::$caps = array('pta_ticket_seats');
$t->check(Azure_Tickets_Module::can_manage_seats($FRI) && !Azure_Tickets_Module::can_manage_seats($SAT), 'seating is scoped to assigned performances');
$map = $R::get_seats(new WP_REST_Request(array('id' => $FRI)));
$t->check(!empty($map['orders']) && !isset($map['performance']['door_pin'])
    && !array_intersect(array('email', 'phone', 'url'), array_keys($map['orders'][0])), 'delegated map omits contacts, order links and PIN');
$t->check($R::get_seats(new WP_REST_Request(array('id' => $SAT))) instanceof WP_Error, 'unassigned seat map is denied');
$t->check($scan('FRIAAAAAA2', $FRI) instanceof WP_Error, 'seating is not check-in');
$wpdb->exec("UPDATE wp_azure_tickets SET event_id = 72 WHERE ticket_code = 'FRIDDDDDD5'");
$t->check(!Azure_Tickets_Module::can_manage_seats($FRI), 'a conflicting ticket event blocks delegation');
$wpdb->exec("UPDATE wp_azure_tickets SET event_id = 71 WHERE ticket_code = 'FRIDDDDDD5'");
PRT::$caps = array('manage_woocommerce');
$t->check(Azure_Tickets_Module::can_manage_seats($SAT), 'WooCommerce retains global seating');
PRT::$caps = array('manage_options');
$t->check(Azure_Tickets_Module::can_manage_seats($SAT) && Azure_Tickets_Module::can_scan($SAT), 'administrator retains all seats and scanning');
PRT::$caps = array();

$r = $open('135790');
$t->check($r instanceof WP_Error, 'Saturday\'s PIN does not open on Friday evening; its window starts 12 hours before Saturday\'s show');

$door = function ($token, $route = 'checkin') use ($R) {
    $req = new WP_REST_Request(array(), array(), array('authorization' => 'Door ' . $token));
    return $R::authorize_door_or('__auth__', $req);
};
$checks = PRT::$signed_in_checks;
$t->check($door($fri_token) === true && PRT::$signed_in_checks === $checks, 'a door token passes without the app sign-in');

PRT::$user = 0;
$r = $look('SATAAAAAA2', $FRI);
$t->check($r['status'] === 'not_found' && !isset($r['ticket']), 'a door token does not disclose another performance\'s ticket');
$r = $look('SATAAAAAA2', $SAT);
$t->check($r instanceof WP_Error && $r->get_error_code() === 'ptsa_tickets_door_scope', 'a Friday door token cannot scan for Saturday');
$r = $scan('FRIBBBBBB3', $FRI);
$t->check(!$r['success'] && $r['status'] === 'already_used', 'a door scan gives the same outcome');
$t->check(!isset($r['stats']), 'without the counter');
$t->check(!isset($r['ticket']['seat']) && !isset($r['ticket']['checked_in_by']), 'or the seat and who scanned');
$t->equals(array('FRIBBBBBB3', 'Guest'), array($r['ticket']['code'], $r['ticket']['attendee']), 'but with the ticket number and name');

$fid = (int) $wpdb->get_var("SELECT id FROM wp_azure_tickets WHERE ticket_code = 'FRIBBBBBB3'");
$r = $R::undo(new WP_REST_Request(array('id' => $fid)));
$t->check($r['success'] && !isset($r['stats']), 'a volunteer can undo a Friday check-in');
$r = $scan('FRIBBBBBB3', $FRI);
$t->check($r['success'] && $r['status'] === 'success', 'and scan it again');
$t->equals('0', (string) $wpdb->get_var("SELECT checked_in_by FROM wp_azure_tickets WHERE ticket_code = 'FRIBBBBBB3'"), 'recorded as a door-PIN check-in, not as a board member');
$sid = (int) $wpdb->get_var("SELECT id FROM wp_azure_tickets WHERE ticket_code = 'SATAAAAAA2'");
$r = $R::undo(new WP_REST_Request(array('id' => $sid)));
$t->check($r instanceof WP_Error && $r->get_error_code() === 'ptsa_tickets_door_scope', 'and cannot undo anything for another night');

$r = $door($fri_token . 'x');
$t->check($r instanceof WP_Error && $r->get_error_data()['status'] === 401, 'a tampered token is refused');
WP_Shim::$post_meta[$FRI][$D::META_PIN] = '999111';
$r = $door($fri_token);
$t->check($r instanceof WP_Error && $r->get_error_code() === 'ptsa_tickets_door_expired', 'changing the PIN ends sessions that used the old one');
WP_Shim::$post_meta[$FRI][$D::META_PIN] = '246810';
$t->check($door($fri_token) === true, 'and putting it back restores them');
Azure_Tickets_Config::$now = $fri_start + 8 * HOUR_IN_SECONDS + 1;
$t->check($door($fri_token) instanceof WP_Error, 'the token stops working once the night is over');
$t->check($open('246810') instanceof WP_Error, 'and the PIN no longer opens Friday');
Azure_Tickets_Config::$now = $fri_start - 13 * HOUR_IN_SECONDS;
$t->check($open('246810') instanceof WP_Error, 'nor does it open more than 12 hours early');
Azure_Tickets_Config::$now = $fri_start - 1800;

WP_Shim::$transients = array();
for ($i = 0; $i < Azure_Tickets_Door::FAILURES_PER_ADDRESS; $i++) {
    $open('000000');
}
$r = $open('246810');
$t->check($r instanceof WP_Error && $r->get_error_data()['status'] === 429, 'after 10 wrong PINs even the right one is refused for a while');
WP_Shim::$transients = array();
$t->check(is_array($open('246810')), 'and works again once the window passes');

exit($t->finish() > 0 ? 1 : 0);
