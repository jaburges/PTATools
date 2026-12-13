<?php
/**
 * Run: php tests/test-newsletter-draft-store.php (PDO SQLite, no WP or network).
 * Executes reads, writes and rollbacks in memory. MySQL-only lock clauses are
 * asserted in the query trace, not simulated as actual InnoDB concurrency.
 */

require_once __DIR__ . '/wp-shim.php';
require_once dirname(__DIR__) . '/Azure Plugin/includes/class-newsletter-ajax.php';

define('ARRAY_A', 'ARRAY_A');
function current_user_can($cap) { return $cap === 'manage_options' && !empty($GLOBALS['builder_admin']); }
function get_current_user_id() { return 17; }
function wp_generate_password($length, $special) { return bin2hex(random_bytes($length / 2)); }
function wp_cache_delete($key, $group) { $GLOBALS['invalidated'][] = "$group:$key"; }

class Newsletter_Draft_DB extends Fake_WPDB {
    public $db;
    public $options = 'wp_options';
    public $trace = array();
    public $fail = '';
    public $engines = 3;

    public function __construct() {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE wp_azure_newsletters (
            id INTEGER PRIMARY KEY, name TEXT, subject TEXT, content_json TEXT, content_html TEXT,
            status TEXT, scheduled_at TEXT, sent_at TEXT, recipient_lists TEXT, archive_token TEXT UNIQUE,
            created_by INTEGER, created_at TEXT, updated_at TEXT
        );
        CREATE TABLE wp_azure_newsletter_queue (newsletter_id INTEGER, status TEXT);
        CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT)");
    }

    public function prepare($sql, ...$args) {
        return preg_replace_callback('/%[ds]/', function ($m) use (&$args) {
            $value = array_shift($args);
            return $m[0] === '%d' ? (int) $value : $this->db->quote($value);
        }, $sql);
    }

    public function query($sql) {
        $this->trace[] = $sql;
        if ($sql === $this->fail) {
            return false;
        }
        if ($sql === 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') {
            return 0;
        }
        return $this->db->exec($sql === 'START TRANSACTION' ? 'BEGIN' : $sql);
    }

    public function get_results($sql, $output = null) {
        $this->trace[] = $sql;
        $this->last_error = '';
        if ($this->fail && strpos($sql, $this->fail) !== false) {
            $this->last_error = 'read failed';
            return array();
        }
        $sql = preg_replace('/ FOR UPDATE$/', '', $sql);
        // SQLite needs an explicit LIKE escape character.
        $sql = preg_replace("/LIKE ('(?:''|[^'])*')/", "LIKE $1 ESCAPE '\\\\'", $sql);
        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function get_row($sql, $output = null) {
        return $this->get_results($sql, $output)[0] ?? null;
    }

    public function get_var($sql) {
        if (strpos($sql, 'information_schema.TABLES') !== false) {
            return $this->engines;
        }
        $row = $this->get_row($sql);
        return $row ? reset($row) : null;
    }

    public function insert($table, $data, $format = null) {
        $this->trace[] = "insert $table";
        if ($this->fail === "insert $table") {
            return false;
        }
        $cols = implode(',', array_keys($data));
        $values = implode(',', array_fill(0, count($data), '?'));
        $stmt = $this->db->prepare("INSERT INTO $table ($cols) VALUES ($values)");
        $stmt->execute(array_values($data));
        $this->insert_id = (int) $this->db->lastInsertId();
        return $stmt->rowCount();
    }

    public function update($table, $data, $where, $format = null, $where_format = null) {
        $this->trace[] = "update $table";
        if ($this->fail === "update $table") {
            return false;
        }
        $set = implode('=?, ', array_keys($data)) . '=?';
        $where_sql = implode('=? AND ', array_keys($where)) . '=?';
        $stmt = $this->db->prepare("UPDATE $table SET $set WHERE $where_sql");
        $stmt->execute(array_merge(array_values($data), array_values($where)));
        return $stmt->rowCount();
    }

    public function history() {
        return json_decode($this->get_var("SELECT option_value FROM wp_options WHERE option_name = 'azure_newsletter_draft_snapshots_1'") ?? '[]', true);
    }
}

$t = new TestRunner('Newsletter draft store');
$wpdb = new Newsletter_Draft_DB();
$store = Azure_Newsletter_Draft_Store::class;
$data = array(
    'name' => 'December 12th newsletter test', 'subject' => "School's 100% update",
    'content_json' => '{"blocks":[{"title":"Welcome"}]}', 'content_html' => '<p>Welcome</p>',
    'status' => 'draft', 'recipient_lists' => '["all"]',
);
$t->check(is_wp_error($store::save_builder(0, $data)), 'builder-only persistence denies non-admin callers');
$builder_admin = true;
$id = $store::save_builder(0, $data);
$t->equals(1, $id, 'builder creates a campaign via shared persistence');
$store::save_builder(0, array('status' => 'sent') + $data);
$row = $store::get($id);
$rev = $store::revision($row);
$summary = array_intersect_key($row, array_flip(array('id', 'name', 'subject', 'status', 'updated_at')));
$t->equals(array($summary), $store::search('draft', 'December 12', 10), 'search returns only the matching draft summary');
$t->equals(array($summary), $store::search('', "School's 100%", 10), 'subject search handles quotes and literal percent');
$t->equals(array(), $store::search('draft', '_', 10), 'a literal underscore is not a wildcard');
$t->equals(array(), $store::search('sent', '', 10), 'search cannot enumerate sent campaigns');
$t->check(is_wp_error($store::get(2)) && is_wp_error($store::get(404)), 'sent and missing issues are not returned');
$t->equals(true, $store::check_draft($row, $rev), 'fresh revision passes');
foreach (array('scheduled', 'sending', 'paused', 'sent', 'pending', '', null) as $status) {
    $other = array('status' => $status) + $row;
    $t->check(is_wp_error($store::check_draft($other, $store::revision($other))), 'reject status ' . var_export($status, true));
}
foreach (array('scheduled_at', 'sent_at') as $field) {
    $other = array($field => current_time('mysql')) + $row;
    $t->check(is_wp_error($store::check_draft($other, $store::revision($other))), "reject draft with $field");
}
foreach (array('status', 'scheduled_at', 'name', 'archive_token', 'recipient_lists', 'wp_page_id', 'id', 'content_html') as $field) {
    $t->check(is_wp_error($store::save($row, $rev, array($field => 'other'))), "cannot write $field alone");
}
$t->check(is_wp_error($store::save($row, '', array())), 'missing revision is rejected');

// A second writer may save identical content during the same clock tick.
$store::save_builder($id, $data);
$wpdb->update('wp_azure_newsletters', array('updated_at' => $row['updated_at']), array('id' => $id));
$builder_admin = false;
$t->equals('newsletter_conflict', $store::save($row, $rev, array('subject' => 'stale'))->get_error_code(), 'same-second builder no-op conflicts under lock');
$row = $store::get($id);
$rev = $store::revision($row);
$wpdb->query("UPDATE wp_azure_newsletters SET status='scheduled' WHERE id=1");
$t->equals('newsletter_not_draft', $store::save($row, $rev, array())->get_error_code(), 'locked re-read detects schedule after fetch');
$wpdb->query("UPDATE wp_azure_newsletters SET status='draft' WHERE id=1");
foreach (array('pending', 'failed', 'sent') as $queue_status) {
    $wpdb->insert('wp_azure_newsletter_queue', array('newsletter_id' => $id, 'status' => $queue_status));
    $t->equals('newsletter_queued', $store::save($row, $rev, array())->get_error_code(), "$queue_status queue row blocks stale save");
    $t->equals(array(), $store::search('draft', '', 3), 'queue history excluded from results');
    $wpdb->query('DELETE FROM wp_azure_newsletter_queue');
}
$wpdb->engines = 2;
$t->check(is_wp_error($store::save($row, $rev, array())), 'requires transactional tables');
$wpdb->engines = 3;
foreach (array('START TRANSACTION', 'FROM wp_azure_newsletter_queue', 'FROM wp_options', 'insert wp_options', 'update wp_azure_newsletters', 'COMMIT') as $fail) {
    $wpdb->fail = $fail;
    $result = $store::save($row, $rev, array('subject' => 'not saved'));
    $wpdb->fail = '';
    $t->check(is_wp_error($result) && $store::get($id) === $row && !$wpdb->history(), "fail closed and roll back on $fail failure");
}

$wpdb->trace = array();
$change = array('content_json' => json_encode(array('blocks' => array(array('title' => 'C:\Books')))), 'content_html' => '<p>C:\Books</p>');
$saved = $store::save($row, $rev, $change);
$t->check(preg_match('/REPEATABLE READ.*START TRANSACTION.*wp_azure_newsletters WHERE id = 1 FOR UPDATE.*wp_azure_newsletter_queue WHERE newsletter_id = 1 FOR UPDATE.*insert wp_options.*update wp_azure_newsletters.*COMMIT/s', implode("\n", $wpdb->trace)) === 1, 'transaction locks campaign and queue range, then snapshots before saving');
$t->equals($saved, $store::get($id), 'save returns the persisted full row');
$t->equals($change, array_intersect_key($saved, $change), 'source and HTML round-trip without unslashing');
$t->equals($row['recipient_lists'], $saved['recipient_lists'], 'recipient settings unchanged');
$t->equals('no', $wpdb->get_var('SELECT autoload FROM wp_options'), 'backup does not autoload');
$t->check(in_array('options:azure_newsletter_draft_snapshots_1', $invalidated, true), 'committed backup invalidates WP cache');
$backup = $wpdb->history()[0];
$t->equals($rev, $backup['revision'], 'backup identifies previous revision');
$restored = $store::save($saved, $store::revision($saved), $backup['changes']);
$t->equals($row['content_json'], $restored['content_json'], 'documented rollback restores source');
$t->equals($row['content_html'], $restored['content_html'], 'documented rollback restores HTML');
$restored = $store::save($restored, $store::revision($restored), array('subject' => "Today's issue"));
$t->equals("Today's issue", $restored['subject'], 'subject-only edit persists');
$t->equals($row['content_json'], $restored['content_json'], 'subject-only edit preserves source');
$rev = $store::revision($restored);
$t->equals($restored, $store::snapshot_for_upload($restored, $rev), 'upload snapshot does not rotate the campaign revision');
$history = $wpdb->history();
$store::snapshot_for_upload($restored, $rev);
$t->equals($history, $wpdb->history(), 'repeated upload snapshots do not evict earlier history');
for ($i = 0; $i < 6; $i++) {
    $previous = $store::revision($restored);
    $restored = $store::save($restored, $previous, array());
    $t->check($previous !== $store::revision($restored), 'no-op save rotates revision');
}
$t->equals(5, count($wpdb->history()), 'history is bounded');
$t->equals($previous, $wpdb->history()[0]['revision'], 'newest rollback point comes first');
$t->equals(null, $store::last_test($id), 'saves do not imply a test send');
$store::record_test(0);
$store::record_test(404);
$t->equals(array(), WP_Shim::$options, 'no test metadata for unsaved or missing campaigns');
$store::record_test($id);
$t->check((bool) strtotime($store::last_test($id)), 'successful saved-ID test records a datetime');
$t->equals(array(), WP_Shim::$http_calls, 'no outbound requests');
exit($t->finish() ? 1 : 0);
