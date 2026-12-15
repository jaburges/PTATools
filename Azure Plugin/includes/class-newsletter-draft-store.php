<?php
/**
 * Campaign persistence only. Callers authorize the request and supply sanitized,
 * unslashed data (including the builder source and its corresponding render).
 * Nothing here dispatches AJAX, expands shortcodes, publishes or queues mail.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Azure_Newsletter_Draft_Store {
    private const EDITABLE = array('subject', 'content_json', 'content_html');
    private const SNAPSHOTS = 5;
    private const SNAPSHOT_BYTES = 8388608;
    private const LAST_TEST = 'azure_newsletter_last_test_';

    private static function db_error() {
        return new WP_Error('newsletter_storage', 'Could not safely read or save the newsletter.', array('status' => 500));
    }

    private static function read_row($id, $lock = false) {
        global $wpdb;
        $sql = "SELECT * FROM {$wpdb->prefix}azure_newsletters WHERE id = %d";
        $row = $wpdb->get_row($wpdb->prepare($sql . ($lock ? ' FOR UPDATE' : ''), $id), ARRAY_A);
        if ($wpdb->last_error) {
            return self::db_error();
        }
        return $row ?: new WP_Error('newsletter_not_found', 'Newsletter not found.', array('status' => 404));
    }

    public static function get($id) {
        $row = self::read_row($id);
        if (is_wp_error($row)) {
            return $row;
        }
        $safe = self::guard($row);
        return is_wp_error($safe) ? $safe : $row;
    }

    public static function search($status, $search, $limit) {
        global $wpdb;
        if (!in_array($status, array(null, '', 'draft', 'all'), true)) {
            return array();
        }
        $like = '%' . $wpdb->esc_like((string) $search) . '%';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT n.id, n.name, n.subject, n.status, n.updated_at FROM {$wpdb->prefix}azure_newsletters n
             WHERE n.status = 'draft' AND n.scheduled_at IS NULL AND n.sent_at IS NULL
               AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}azure_newsletter_queue q WHERE q.newsletter_id = n.id)
               AND (n.name LIKE %s OR n.subject LIKE %s)
             ORDER BY n.updated_at DESC, n.id DESC LIMIT %d",
            $like, $like, max(1, min(50, (int) $limit))
        ), ARRAY_A);
        return $wpdb->last_error || !is_array($rows) ? self::db_error() : $rows;
    }

    public static function revision(array $row) {
        // Includes the private archive token, which changes even on same-second,
        // identical saves. Never expose the token or the raw DB row to clients.
        ksort($row);
        return hash('sha256', serialize($row));
    }

    private static function guard(array $row, $lock = false) {
        global $wpdb;
        if (empty($row['id']) || ($row['status'] ?? null) !== 'draft'
            || !array_key_exists('scheduled_at', $row) || $row['scheduled_at'] !== null
            || !array_key_exists('sent_at', $row) || $row['sent_at'] !== null) {
            return new WP_Error('newsletter_not_draft', 'Only unscheduled, unsent drafts are editable.', array('status' => 409));
        }

        // Cron also reclaims failed mail. Reject *any* send history, including
        // a draft with pending recipients. Lock even the empty newsletter_id
        // range on save so a new recipient cannot slip in before commit.
        $sql = "SELECT COUNT(*) FROM {$wpdb->prefix}azure_newsletter_queue WHERE newsletter_id = %d";
        $count = $wpdb->get_var($wpdb->prepare($sql . ($lock ? ' FOR UPDATE' : ''), $row['id']));
        if ($wpdb->last_error || !is_numeric($count)) {
            return self::db_error();
        }
        if ((string) $count !== '0') {
            return new WP_Error('newsletter_queued', 'Newsletter has queued recipients or send history.', array('status' => 409));
        }
        return true;
    }

    private static function check_revision(array $row, $revision) {
        if (!is_string($revision) || !hash_equals(self::revision($row), $revision)) {
            return new WP_Error('newsletter_conflict', 'Newsletter changed. Reload the draft before editing.', array('status' => 409));
        }
        return true;
    }

    public static function check_draft(array $row, $revision) {
        $safe = self::guard($row);
        return is_wp_error($safe) ? $safe : self::check_revision($row, $revision);
    }

    /**
     * Final cleanup for both designer exports and server-rendered email.
     * Input is unslashed. MCP copy has already passed its tighter field rules;
     * applying wp_kses_post to the entire email would remove the mobile CSS.
     */
    public static function clean_email_html($html) {
        if (!is_string($html) || $html === '') {
            return '';
        }
        $filters = array(
            '/<\?.*?\?>/is' => '',
            '/<script\b[^>]*>.*?<\/script>/is' => '',
            '/\s+on\w+\s*=\s*["\'][^"\']*["\']/i' => '',
            '/\s+on\w+\s*=\s*[^\s>]*/i' => '',
            '/href\s*=\s*["\']?\s*javascript:[^"\'>\s]*/i' => 'href="#"',
        );
        foreach ($filters as $pattern => $replacement) {
            $html = preg_replace($pattern, $replacement, $html) ?? $html;
        }
        require_once __DIR__ . '/class-newsletter-shortcodes.php';
        return Azure_Newsletter_Shortcodes::clean_tokens_in_html($html);
    }

    /**
     * Shared builder/MCP write, deliberately separate from the admin-only
     * follow-up actions. Preserve the builder's per-save archive token rotation.
     */
    private static function persist($id, array $data) {
        global $wpdb;
        $table = $wpdb->prefix . 'azure_newsletters';
        $data['updated_at'] = current_time('mysql');
        $data['archive_token'] = wp_generate_password(32, false);
        if ($id > 0) {
            return $wpdb->update($table, $data, array('id' => $id)) === 1 ? $id : self::db_error();
        }
        $data['created_by'] = get_current_user_id();
        $data['created_at'] = $data['updated_at'];
        return $wpdb->insert($table, $data) === 1 ? (int) $wpdb->insert_id : self::db_error();
    }

    /** @internal Builder only. Editing queued content changes the outgoing mail. */
    public static function save_builder($id, array $data) {
        if (current_user_can('manage_options')) {
            return self::persist((int) $id, $data);
        }
        if (!current_user_can('pta_newsletter_draft')) {
            return new WP_Error('newsletter_forbidden', 'Permission denied.', array('status' => 403));
        }
        if (current_user_can('pta_newsletter_send')) {
            return self::persist((int) $id, $data);
        }
        if (($data['status'] ?? '') !== 'draft' || isset($data['scheduled_at']) || isset($data['sent_at'])) {
            return new WP_Error('newsletter_forbidden', 'Sending permission required.', array('status' => 403));
        }
        if ($id <= 0) {
            return self::persist(0, $data);
        }
        $row = self::get($id);
        if (is_wp_error($row)) {
            return $row;
        }
        $saved = self::commit($row, self::revision($row), $data);
        return is_wp_error($saved) ? $saved : (int) $id;
    }

    /** Approve exactly the saved draft shown in Quick View, without editing it. */
    public static function schedule_reviewed($id, $revision, $scheduled_at) {
        if (!current_user_can('manage_options') && !current_user_can('pta_newsletter_send')) {
            return new WP_Error('newsletter_forbidden', 'Sending permission required.', array('status' => 403));
        }
        $row = self::get($id);
        if (is_wp_error($row)) {
            return $row;
        }
        $lists = json_decode($row['recipient_lists'] ?? '', true);
        if (empty($row['subject']) || empty($row['content_html']) || !is_email($row['from_email'] ?? '')
            || !is_array($lists) || !$lists) {
            return new WP_Error('newsletter_incomplete', 'Complete the draft and select recipients before sending.');
        }
        return self::commit($row, $revision, array('status' => 'scheduled', 'scheduled_at' => $scheduled_at));
    }

    /**
     * Rollback (trusted PHP, no public restore route): read the non-autoloaded
     * azure_newsletter_draft_snapshots_{id} option with json_decode(..., true).
     * Review the desired entry (newest first), fetch the current draft via get()
     * and pass that row, its revision and the entry's 'changes' to save(). This
     * takes a fresh backup and never restores delivery settings or old tokens.
     *
     * Use the same DB transaction as the campaign, not update_option(): WP's
     * object cache must not see an uncommitted history or supply a stale one.
     */
    private static function snapshot($key, array $row) {
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s FOR UPDATE", $key
        ));
        $history = $raw === null ? array() : json_decode($raw, true);
        if ($wpdb->last_error || !is_array($history)) {
            return false;
        }
        // Multiple uploads can share the same unchanged draft revision.
        if (($history[0]['revision'] ?? null) === self::revision($row)) {
            return true;
        }
        array_unshift($history, array(
            'revision' => self::revision($row),
            'saved_at' => current_time('mysql'),
            'user_id' => get_current_user_id(),
            // Older HTML-only campaigns can have NULL project data. Match
            // what the builder writes for empty fields when restoring.
            'changes' => array_map('strval', array_intersect_key($row, array_flip(self::EDITABLE))),
        ));
        $history = array_slice($history, 0, self::SNAPSHOTS);
        do {
            $json = json_encode($history, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json !== false && strlen($json) <= self::SNAPSHOT_BYTES) {
                $data = array('option_value' => $json, 'autoload' => 'no');
                $name = array('option_name' => $key);
                return $raw === null
                    ? $wpdb->insert($wpdb->options, $name + $data) === 1
                    : $wpdb->update($wpdb->options, $data, $name) === 1;
            }
            array_pop($history);
        } while ($history);
        return false;
    }

    public static function save(array $row, $revision, array $changes) {
        if (array_diff(array_keys($changes), self::EDITABLE)
            || count(array_filter($changes, 'is_string')) !== count($changes)
            || isset($changes['content_json']) !== isset($changes['content_html'])) {
            return new WP_Error('newsletter_fields', 'Supply only subject or paired content_json and content_html.', array('status' => 400));
        }
        if (isset($changes['content_html'])) {
            $changes['content_html'] = self::clean_email_html($changes['content_html']);
        }
        return self::commit($row, $revision, $changes);
    }

    public static function snapshot_for_upload(array $row, $revision) {
        return self::commit($row, $revision, null);
    }

    private static function commit(array $row, $revision, ?array $changes) {
        global $wpdb;
        $match = self::check_revision($row, $revision);
        if (is_wp_error($match) || empty($row['id'])) {
            return is_wp_error($match) ? $match : self::db_error();
        }

        // Fail closed on non-transactional tables or missing queue storage.
        $engines = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s) AND ENGINE = 'InnoDB'",
            $wpdb->prefix . 'azure_newsletters', $wpdb->prefix . 'azure_newsletter_queue', $wpdb->options
        ));
        if ((string) $engines !== '3'
            || $wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false
            || $wpdb->query('START TRANSACTION') === false) {
            return self::db_error();
        }

        $committed = false;
        try {
            $current = self::read_row($row['id'], true);
            if (is_wp_error($current)) {
                return $current;
            }
            $safe = self::guard($current, true);
            if (is_wp_error($safe)) {
                return $safe;
            }
            $match = self::check_revision($current, $revision);
            if (is_wp_error($match)) {
                return $match;
            }
            $key = 'azure_newsletter_draft_snapshots_' . $current['id'];
            if (!self::snapshot($key, $current)) {
                return new WP_Error('newsletter_snapshot', 'Could not back up draft. No edit saved.', array('status' => 500));
            }
            $saved = $current;
            if ($changes !== null) {
                $id = self::persist($current['id'], $changes);
                if (is_wp_error($id)) {
                    return $id;
                }
                $saved = self::read_row($id, true);
                if (is_wp_error($saved) || self::revision($saved) === $revision) {
                    return self::db_error();
                }
            }
            if ($wpdb->query('COMMIT') === false) {
                return self::db_error();
            }
            $committed = true;
            wp_cache_delete($key, 'options');
            wp_cache_delete('notoptions', 'options');
            return $saved;
        } finally {
            if (!$committed) {
                $wpdb->query('ROLLBACK');
            }
        }
    }

    public static function last_test($id) {
        $value = get_option(self::LAST_TEST . (int) $id, null);
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @internal Called only after a successful editor test, never for settings tests. */
    public static function record_test($id) {
        global $wpdb;
        if ($id > 0 && $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}azure_newsletters WHERE id = %d", $id
        ))) {
            update_option(self::LAST_TEST . (int) $id, current_time('mysql'), false);
        }
    }
}
