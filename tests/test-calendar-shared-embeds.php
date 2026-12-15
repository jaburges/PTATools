<?php
/** Direct Outlook embeds must not require a second Calendar Config account. */
require_once __DIR__ . '/wp-shim.php';
require_once dirname(__DIR__) . '/Azure Plugin/includes/class-calendar-shortcode.php';

function shortcode_atts($defaults, $atts) { return array_merge($defaults, $atts); }
function sanitize_email($email) { return filter_var($email, FILTER_SANITIZE_EMAIL); }
function add_shortcode($tag, $handler) {}

class Azure_Calendar_GraphAPI {
    public $requests = array();

    public function get_calendar_events($id, $start, $end, $limit, $force, $user, $mailbox) {
        $this->requests[] = array($id, $user, $mailbox);
        return array();
    }

    public function get_last_fetch_error() {
        return 'Shared account disconnected';
    }
}

$t = new TestRunner('Shared calendar embeds');
$shortcode = new Azure_Calendar_Shortcode();
$api = new Azure_Calendar_GraphAPI();
write_private($shortcode, 'graph_api', $api);
WP_Shim::$settings = array('calendar_embed_mailbox_email' => 'primary@example.test');
foreach (array('calendar_shortcode', 'events_list_shortcode') as $method) {
    foreach (array('email', 'mailbox_email') as $key) {
        $html = $shortcode->$method(array('source' => 'outlook', 'id' => 'cal', $key => 'other@example.test'));
        $t->equals(array('cal', null, 'other@example.test'), array_shift($api->requests), "$method: $key selects the mailbox without legacy credentials");
        $t->check(strpos($html, 'Failed to load') !== false, "$method: failed reads do not appear to be empty calendars");
    }
}
$shortcode->calendar_shortcode(array('source' => 'outlook', 'id' => 'default'));
$t->equals(array('default', null, 'primary@example.test'), array_shift($api->requests), 'unqualified calendar retains its configured mailbox');
$shortcode->calendar_shortcode(array('source' => 'outlook', 'id' => 'own', 'user_email' => 'old@example.test'));
$t->equals(array('own', null, null), array_shift($api->requests), 'legacy own-calendar embeds keep their /me target');

exit($t->finish() === 0 ? 0 : 1);
