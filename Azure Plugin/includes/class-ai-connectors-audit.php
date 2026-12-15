<?php
/**
 * AI Connectors audit log: one row per tools/call.
 *
 * Arguments are summarised, never stored whole: anything that looks like a
 * credential is dropped, long text is reduced to its length, and email
 * addresses are masked the same way the plugin's own logs mask them.
 * Uploaded file data is reduced to its length and URLs lose their query
 * string and fragment, where signed links carry their tokens. Newsletter
 * and volunteer tools keep only identifiers.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_AI_Connectors_Audit {

    const STATUS_OK       = 'ok';
    const STATUS_ERROR    = 'error';
    const STATUS_DENIED   = 'denied';
    const STATUS_CONFIRM  = 'confirm_required';
    const STATUS_INVALID  = 'invalid';

    const SECRET_KEYS = '/pass|secret|token|api[_-]?key|authori[sz]ation|cookie|card|cvv|iban|ssn/i';
    const TEXT_KEYS   = '/^(content|description|short_description|body|excerpt|html|note|message|file|data|base64)$/i';
    const URL_KEYS    = '/(^|_)url$/i';

    public static function table() {
        return Azure_Database::get_table_name('ai_audit');
    }

    /**
     * @param array $entry user_id, token_id, client_label, tool, args, status, message, duration_ms
     */
    public static function log(array $entry) {
        global $wpdb;
        if (!isset($wpdb)) {
            return;
        }
        $args = $entry['args'] ?? array();
        $tool = (string) ($entry['tool'] ?? '');
        $newsletter = strpos($tool, 'nl_') === 0;
        $series = strpos($tool, 'cal_') === 0;
        if ($newsletter || $series || strpos($tool, 'vol_') === 0) {
            // Store only identifiers, retaining the full order even beyond
            // the generic summary's 20-item cutoff. Never include draft copy
            // or anything that could name a volunteer.
            $summary = wp_json_encode($newsletter ? self::newsletter_ids($args) : ($series ? self::series_args($args) : self::volunteer_args($args)));
            if (in_array($entry['status'] ?? '', array(self::STATUS_INVALID, self::STATUS_ERROR), true)) {
                // Validation and callback error messages can echo user input.
                $entry['message'] = '';
            }
        } else {
            $summary = self::summarize_args($args);
        }
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        $wpdb->insert(self::table(), array(
            'created_at'   => gmdate('Y-m-d H:i:s'),
            'user_id'      => (int) ($entry['user_id'] ?? 0),
            'token_id'     => (int) ($entry['token_id'] ?? 0),
            'client_label' => mb_substr((string) ($entry['client_label'] ?? ''), 0, 190),
            'tool'         => mb_substr((string) ($entry['tool'] ?? ''), 0, 100),
            'args_summary' => $summary,
            'status'       => mb_substr((string) ($entry['status'] ?? self::STATUS_OK), 0, 20),
            'message'      => mb_substr(self::mask((string) ($entry['message'] ?? '')), 0, 255),
            'duration_ms'  => (int) ($entry['duration_ms'] ?? 0),
            'ip_hash'      => $ip !== '' ? hash('sha256', $ip . (function_exists('wp_salt') ? wp_salt('nonce') : '')) : '',
        ));
    }

    /** Allowlist identifiers only; denied and invalid calls have unvalidated arguments. */
    private static function newsletter_ids($args) {
        $ids = array();
        if (!is_array($args)) {
            return $ids;
        }
        if (isset($args['id']) && is_numeric($args['id'])) {
            $ids['id'] = (int) $args['id'];
        }
        // Match Azure_Newsletter_Draft_Project::identify(), not arbitrary strings.
        $valid = static function ($id) {
            return is_string($id) && preg_match('/^b_[0-9a-f]{20}$/D', $id);
        };
        if (isset($args['block_id']) && $valid($args['block_id'])) {
            $ids['block_id'] = $args['block_id'];
        }
        if (isset($args['block_ids']) && is_array($args['block_ids'])) {
            $ids['block_ids'] = array_values(array_filter(array_slice($args['block_ids'], 0, 500), $valid));
        }
        return $ids;
    }

    /**
     * Volunteer tools: ids, fixed enum values and the names of changed
     * fields. Titles, descriptions and search text are free text that can
     * name a person, so their values are never kept.
     */
    /**
     * Calendar series tools: ids, enums, dates, how many dates were sent and
     * the names of changed fields; never titles, descriptions or locations.
     */
    private static function series_args($args) {
        $out = array();
        if (!is_array($args)) {
            return $out;
        }
        foreach (array('id', 'mapping_id', 'interval', 'day_of_month') as $key) {
            if (isset($args[$key]) && is_numeric($args[$key])) {
                $out[$key] = (int) $args[$key];
            }
        }
        foreach (array('pattern_type', 'week_index', 'timezone') as $key) {
            if (isset($args[$key]) && is_string($args[$key]) && preg_match('~^[A-Za-z_/]{1,40}$~', $args[$key])) {
                $out[$key] = $args[$key];
            }
        }
        foreach (array('start_date', 'end_date') as $key) {
            if (isset($args[$key]) && is_string($args[$key]) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $args[$key])) {
                $out[$key] = $args[$key];
            }
        }
        foreach (array('excluded_dates', 'add_excluded_dates') as $key) {
            if (isset($args[$key]) && is_array($args[$key])) {
                $out[$key] = count($args[$key]);
            }
        }
        foreach (array('confirm', 'restore_outlook_deleted') as $key) {
            if (isset($args[$key]) && is_bool($args[$key])) {
                $out[$key] = $args[$key];
            }
        }
        if (isset($args['exclusion_sources']) && is_array($args['exclusion_sources'])) {
            $out['exclusion_sources'] = array_values(array_intersect(array('calendar', 'federal_holidays', 'district'), $args['exclusion_sources']));
        }
        $fields = array_intersect(array_keys($args), array('title', 'description', 'category', 'location', 'days_of_week', 'start_time', 'end_time', 'volunteer_sheet'));
        if ($fields) {
            $out['fields'] = array_values($fields);
        }
        return $out;
    }

    private static function volunteer_args($args) {
        $out = array();
        if (!is_array($args)) {
            return $out;
        }
        foreach (array('id', 'event_id', 'slot_id', 'limit', 'page') as $key) {
            if (isset($args[$key]) && is_numeric($args[$key])) {
                $out[$key] = (int) $args[$key];
            }
        }
        $enums = array(
            'when'   => array('upcoming', 'past', 'all'),
            'status' => array('open', 'closed', 'any'),
            'format' => array('rows', 'csv'),
        );
        foreach ($enums as $key => $allowed) {
            if (isset($args[$key]) && in_array($args[$key], $allowed, true)) {
                $out[$key] = $args[$key];
            }
        }
        foreach (array('from', 'to') as $key) {
            if (isset($args[$key]) && is_string($args[$key]) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $args[$key])) {
                $out[$key] = $args[$key];
            }
        }
        foreach (array('series', 'confirm') as $key) {
            if (isset($args[$key]) && is_bool($args[$key])) {
                $out[$key] = $args[$key];
            }
        }
        $fields = array_intersect(array_keys($args), array('title', 'description', 'event_date', 'event_location', 'grade', 'teacher', 'allow_group', 'allow_teen', 'search'));
        if ($fields) {
            $out['fields'] = array_values($fields);
        }
        if (isset($args['slots']) && is_array($args['slots'])) {
            $out['slots'] = count($args['slots']);
            $ids = array();
            foreach (array_slice($args['slots'], 0, 50) as $slot) {
                if (is_array($slot) && isset($slot['id']) && is_int($slot['id'])) {
                    $ids[] = $slot['id'];
                }
            }
            if ($ids) {
                $out['slot_ids'] = $ids;
            }
        }
        return $out;
    }

    /**
     * JSON summary of tool arguments, at most 2000 characters.
     *
     * @param mixed $args
     */
    public static function summarize_args($args) {
        $json = wp_json_encode(self::summarize_value($args, '', 0), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return '';
        }
        return strlen($json) > 2000 ? substr($json, 0, 1990) . '…' : $json;
    }

    private static function summarize_value($value, $key, $depth) {
        if ($key !== '' && preg_match(self::SECRET_KEYS, (string) $key)) {
            return '[redacted]';
        }
        if (is_array($value)) {
            if ($depth >= 3) {
                return '[' . count($value) . ' items]';
            }
            $out = array();
            $i = 0;
            foreach ($value as $k => $v) {
                if ($i++ >= 20) {
                    $out['…'] = (count($value) - 20) . ' more';
                    break;
                }
                $out[$k] = self::summarize_value($v, is_string($k) ? $k : $key, $depth + 1);
            }
            return $out;
        }
        if (is_string($value)) {
            if ($key !== '' && preg_match(self::TEXT_KEYS, (string) $key)) {
                return '[' . mb_strlen($value) . ' chars]';
            }
            if ($key !== '' && preg_match(self::URL_KEYS, (string) $key)) {
                $value = preg_replace('/[?#].*$/s', '', $value);
            }
            $value = self::mask($value);
            return mb_strlen($value) > 120 ? mb_substr($value, 0, 60) . '… [' . mb_strlen($value) . ' chars]' : $value;
        }
        if (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
            return $value;
        }
        return '[' . gettype($value) . ']';
    }

    private static function mask($text) {
        return class_exists('Azure_Private_Storage') ? Azure_Private_Storage::mask_emails($text) : $text;
    }

    /**
     * @param array $filters user_id, tool, status
     * @return array{rows:object[],total:int}
     */
    public static function query(array $filters = array(), $page = 1, $per_page = 50) {
        global $wpdb;
        $where = array('1=1');
        $args = array();
        if (!empty($filters['user_id'])) {
            $where[] = 'user_id = %d';
            $args[] = (int) $filters['user_id'];
        }
        if (!empty($filters['tool'])) {
            $where[] = 'tool = %s';
            $args[] = (string) $filters['tool'];
        }
        if (!empty($filters['status'])) {
            $where[] = 'status = %s';
            $args[] = (string) $filters['status'];
        }
        $where_sql = implode(' AND ', $where);
        $count_sql = 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE ' . $where_sql;
        $total = (int) $wpdb->get_var($args ? $wpdb->prepare($count_sql, $args) : $count_sql);
        $offset = max(0, ((int) $page - 1) * (int) $per_page);
        $rows_sql = 'SELECT * FROM ' . self::table() . ' WHERE ' . $where_sql . ' ORDER BY id DESC LIMIT %d OFFSET %d';
        $rows = $wpdb->get_results($wpdb->prepare($rows_sql, array_merge($args, array((int) $per_page, $offset))));
        return array('rows' => (array) $rows, 'total' => $total);
    }

    public static function purge($retention_days) {
        global $wpdb;
        $cutoff = gmdate('Y-m-d H:i:s', time() - max(1, (int) $retention_days) * DAY_IN_SECONDS);
        return (int) $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE created_at < %s', $cutoff));
    }
}
