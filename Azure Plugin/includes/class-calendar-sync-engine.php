<?php
/**
 * Calendar Sync Engine
 *
 * Pulls events from Outlook calendars (via Microsoft Graph) and writes
 * them into the configured event store. Default is native `pta_event`.
 * Sites that still run The Events Calendar can stay on `tribe_events`,
 * or dual-write both while they migrate. Outlook is the system of record.
 *
 * Wired into init_calendar_components() in azure-plugin.php (backend
 * only). Cron handler (`azure_calendar_sync_events`) is registered in
 * the constructor and dispatched by class-pta-cron.php.
 *
 * @package AzurePlugin
 * @since   3.113
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_Calendar_Sync_Engine {

    /**
     * Post meta set on posts the prune step trashed. Its value is the post's
     * `_wp_trash_meta_time` at that moment, so a post an admin restored and
     * later trashed by hand no longer matches and stays in the trash.
     */
    const TRASHED_BY_SYNC_META = '_pta_trashed_by_sync';

    /** Default cap on posts one prune may trash for one calendar. */
    const DEFAULT_PRUNE_MAX_COUNT = 25;

    /** Default cap on the share (%) of a calendar's synced posts one prune may trash. */
    const DEFAULT_PRUNE_MAX_PERCENT = 50;

    /** Prunes of up to this many posts ignore the percentage cap, so small calendars can still lose events. */
    const DEFAULT_PRUNE_PERCENT_GRACE = 3;

    /** @var Azure_Calendar_GraphAPI|null */
    private $graph_api;

    /**
     * Event IDs Graph returned in the batch being written. A post still
     * holding one of these IDs belongs to that event and must not be
     * claimed by another occurrence's fallback match.
     *
     * @var array<string,bool>
     */
    private $batch_event_ids = array();

    /**
     * @param bool $register_hooks False for callers that only need the
     *                             upsert helpers (the cron handlers are
     *                             registered once, by the plugin bootstrap).
     */
    public function __construct($register_hooks = true) {
        if (class_exists('Azure_Calendar_GraphAPI')) {
            $this->graph_api = new Azure_Calendar_GraphAPI();
        }

        if (!$register_hooks) {
            return;
        }

        // Cron entry point. The schedule itself is owned by
        // Azure_PTA_Cron::ensure_events_scheduled(); this only binds
        // the handler that fires when the event runs.
        add_action('azure_calendar_sync_events', array($this, 'run_scheduled_sync'));

        // Per-mapping cron hooks (one event per mapping, see
        // Azure_Calendar_Mapping_Manager::schedule_mapping_sync()).
        add_action('azure_calendar_mapping_sync', array($this, 'run_mapping_sync'), 10, 1);
    }

    /**
     * Cron entry point. Syncs every enabled mapping using the global
     * default frequency. Per-mapping schedules call `run_mapping_sync`
     * directly via their own cron hook.
     */
    public function run_scheduled_sync() {
        Azure_Logger::info('Calendar Sync Engine: Scheduled sync starting', 'Calendar');

        $user_email    = class_exists('Azure_Calendar_Connections') ? Azure_Calendar_Connections::user_email() : '';
        $mailbox_email = class_exists('Azure_Calendar_Connections') ? Azure_Calendar_Connections::primary_mailbox() : '';

        // The account comes from the shared sign-in (Calendar → Series);
        // only the mailbox has to be configured.
        if (empty($mailbox_email)) {
            Azure_Logger::warning('Calendar Sync Engine: Scheduled sync skipped, mailbox not configured', 'Calendar');
            return;
        }

        $results = $this->sync_all_enabled_calendars(null, null, $user_email, $mailbox_email);

        if (class_exists('Azure_Database')) {
            Azure_Database::log_activity(
                'calendar',
                'scheduled_sync_completed',
                'sync',
                null,
                array(
                    'calendars'      => $results['total_calendars']      ?? 0,
                    'events_synced'  => $results['total_events_synced']  ?? 0,
                    'events_deleted' => $results['total_events_deleted'] ?? 0,
                    'errors'         => $results['total_errors']         ?? 0,
                    'message'        => $results['message']              ?? '',
                ),
                ($results['success'] ?? false) ? 'success' : 'error'
            );
        }
    }

    /**
     * Per-mapping cron entry point. Bound to `azure_calendar_mapping_sync`
     * with the mapping id as a single argument.
     *
     * @param int $mapping_id
     */
    public function run_mapping_sync($mapping_id) {
        $mapping_id = (int) $mapping_id;
        if (!$mapping_id) {
            return;
        }
        if (!class_exists('Azure_Calendar_Mapping_Manager')) {
            return;
        }

        $manager = new Azure_Calendar_Mapping_Manager();
        $mapping = $manager->get_mapping_by_id($mapping_id);
        if (!$mapping) {
            Azure_Logger::warning("Calendar Sync Engine: scheduled mapping {$mapping_id} not found", 'Calendar');
            return;
        }

        $user_email    = class_exists('Azure_Calendar_Connections') ? Azure_Calendar_Connections::user_email() : '';
        $mailbox_email = class_exists('Azure_Calendar_Connections')
            ? Azure_Calendar_Connections::mailbox_for_mapping($mapping)
            : '';
        // The account comes from the shared sign-in (Calendar → Series);
        // only the mailbox has to be configured.
        if (empty($mailbox_email)) {
            Azure_Logger::warning("Calendar Sync Engine: scheduled mapping {$mapping_id} skipped, mailbox not configured", 'Calendar');
            return;
        }

        $lookback  = (int) ($mapping->schedule_lookback_days ?? 30);
        $lookahead = (int) ($mapping->schedule_lookahead_days ?? 365);
        $start     = gmdate('Y-m-d\TH:i:s\Z', strtotime("-{$lookback} days"));
        $end       = gmdate('Y-m-d\TH:i:s\Z', strtotime("+{$lookahead} days"));

        $result = $this->sync_single_calendar(
            $mapping->outlook_calendar_id,
            $mapping,
            $start,
            $end,
            $user_email,
            $mailbox_email
        );

        $manager->update_last_sync($mapping->outlook_calendar_id, $mailbox_email);

        if (class_exists('Azure_Database')) {
            Azure_Database::log_activity(
                'calendar',
                'mapping_scheduled_sync_completed',
                'sync',
                (string) $mapping_id,
                array(
                    'mapping_id'     => $mapping_id,
                    'calendar_name'  => $mapping->outlook_calendar_name,
                    'events_synced'  => $result['events_synced']  ?? 0,
                    'events_deleted' => $result['events_deleted'] ?? 0,
                    'errors'         => $result['errors']         ?? 0,
                    'message'        => empty($result['success'])
                        ? self::failure_message(array($mapping->outlook_calendar_name . ': ' . ($result['error_message'] ?? 'sync failed')))
                        : '',
                ),
                ($result['success'] ?? false) ? 'success' : 'error'
            );
        }
    }

    /**
     * Sync every mapping that has `sync_enabled = 1`. Date range is
     * the global default (30 days back / 365 days ahead) when not
     * supplied. Per-mapping date ranges are only honoured by the
     * per-mapping cron path.
     *
     * @param string|null $start_date    ISO 8601 (Z) start range.
     * @param string|null $end_date      ISO 8601 (Z) end range.
     * @param string|null $user_email    Authenticated M365 user email.
     * @param string|null $mailbox_email Shared mailbox to read from.
     * @return array {
     *     @type bool   $success
     *     @type int    $total_calendars
     *     @type int    $total_events_synced
     *     @type int    $total_errors
     *     @type array  $calendar_results  keyed by outlook_calendar_id
     * }
     */
    public function sync_all_enabled_calendars($start_date = null, $end_date = null, $user_email = null, $mailbox_email = null) {
        if (!class_exists('Azure_Calendar_Mapping_Manager')) {
            Azure_Logger::error('Calendar Sync Engine: Mapping manager not available', 'Calendar');
            return array(
                'success'             => false,
                'total_calendars'     => 0,
                'total_events_synced' => 0,
                'total_errors'        => 1,
                'calendar_results'    => array(),
                'message'             => 'Mapping manager not available',
            );
        }

        $manager  = new Azure_Calendar_Mapping_Manager();
        $mappings = $manager->get_enabled_calendars();

        if (empty($mappings)) {
            Azure_Logger::info('Calendar Sync Engine: No enabled calendars to sync', 'Calendar');
            return array(
                'success'             => true,
                'total_calendars'     => 0,
                'total_events_synced' => 0,
                'total_errors'        => 0,
                'calendar_results'    => array(),
            );
        }

        if (!$start_date) {
            $start_date = gmdate('Y-m-d\TH:i:s\Z', strtotime('-30 days'));
        }
        if (!$end_date) {
            $end_date = gmdate('Y-m-d\TH:i:s\Z', strtotime('+365 days'));
        }

        Azure_Logger::info('Calendar Sync Engine: starting multi-calendar sync for ' . count($mappings) . ' calendars', 'Calendar');

        $overall = array(
            'success'              => true,
            'total_calendars'      => count($mappings),
            'total_events_synced'  => 0,
            'total_events_deleted' => 0,
            'total_errors'         => 0,
            'calendar_results'     => array(),
        );
        $failures = array();

        foreach ($mappings as $mapping) {
            $mapping_mailbox = class_exists('Azure_Calendar_Connections')
                ? Azure_Calendar_Connections::mailbox_for_mapping($mapping, $mailbox_email)
                : $mailbox_email;
            $result = $this->sync_single_calendar(
                $mapping->outlook_calendar_id,
                $mapping,
                $start_date,
                $end_date,
                $user_email,
                $mapping_mailbox
            );

            $calendar_name = (string) ($mapping->outlook_calendar_name ?? '');
            if ($calendar_name !== '') {
                $result['calendar_name'] = $calendar_name;
            }
            $result_key = $mapping_mailbox . '::' . $mapping->outlook_calendar_id;
            $overall['calendar_results'][$result_key] = $result;
            $overall['total_events_synced']  += (int) ($result['events_synced']  ?? 0);
            $overall['total_events_deleted'] += (int) ($result['events_deleted'] ?? 0);
            $overall['total_errors']         += (int) ($result['errors']         ?? 0);

            if (empty($result['success'])) {
                $overall['success'] = false;
                $failures[] = ($calendar_name !== '' ? $calendar_name : $mapping->outlook_calendar_id)
                    . ': ' . ($result['error_message'] ?? 'sync failed');
            }

            $manager->update_last_sync($mapping->outlook_calendar_id, $mapping_mailbox);
        }

        if ($failures) {
            $overall['message'] = self::failure_message($failures);
        }

        Azure_Logger::info(
            "Calendar Sync Engine: multi-calendar sync complete. Events synced: {$overall['total_events_synced']}, deleted: {$overall['total_events_deleted']}, errors: {$overall['total_errors']}",
            'Calendar'
        );

        return $overall;
    }

    /**
     * Sync a single Outlook calendar into pta_event posts.
     *
     * @param string      $calendar_id        Outlook calendar ID.
     * @param string|object $category_or_mapping Category name, or mapping row (single vs rules).
     * @param string|null $start_date         ISO 8601 (Z) range start.
     * @param string|null $end_date           ISO 8601 (Z) range end.
     * @param string|null $user_email         Authenticated M365 user email.
     * @param string|null $mailbox_email      Shared mailbox to read from.
     * @return array { success, calendar_id, events_synced, events_deleted, errors, error_message? }
     */
    public function sync_single_calendar($calendar_id, $category_or_mapping, $start_date = null, $end_date = null, $user_email = null, $mailbox_email = null) {
        if (!$this->graph_api) {
            return array(
                'success'        => false,
                'calendar_id'    => $calendar_id,
                'events_synced'  => 0,
                'events_deleted' => 0,
                'errors'         => 1,
                'error_message'  => 'Graph API client unavailable',
            );
        }

        if (!$start_date) {
            $start_date = gmdate('Y-m-d\TH:i:s\Z', strtotime('-30 days'));
        }
        if (!$end_date) {
            $end_date = gmdate('Y-m-d\TH:i:s\Z', strtotime('+365 days'));
        }

        Azure_Logger::info(
            "Calendar Sync Engine: fetching events for {$calendar_id} ({$start_date} -> {$end_date}) as {$user_email} / mailbox {$mailbox_email}",
            'Calendar'
        );

        $max_events = max(1, (int) self::filter('azure_calendar_sync_max_events', 2000, $calendar_id));

        try {
            $events = $this->graph_api->get_calendar_events(
                $calendar_id,
                $start_date,
                $end_date,
                $max_events,
                true,
                $user_email,
                $mailbox_email
            );
        } catch (\Throwable $e) {
            return $this->fetch_failed_result($calendar_id, 'Graph fetch threw - ' . $e->getMessage());
        }

        // A failed request also comes back as an empty list, and pruning treats
        // absence as deletion — so a transient 401/429/timeout would trash every
        // local pta_event in the window. Bail out before any writes unless we
        // know the fetch actually succeeded.
        $fetch_error = method_exists($this->graph_api, 'get_last_fetch_error')
            ? $this->graph_api->get_last_fetch_error()
            : null;
        if ($fetch_error === null && !is_array($events)) {
            $fetch_error = 'Graph returned no event list';
        }
        if ($fetch_error !== null) {
            return $this->fetch_failed_result($calendar_id, $fetch_error);
        }

        $truncated = method_exists($this->graph_api, 'is_last_fetch_truncated')
            && $this->graph_api->is_last_fetch_truncated();
        if ($truncated) {
            // A missing page could contain another occurrence with the same
            // identity. Do not relink a post using only part of the series.
            return $this->fetch_failed_result($calendar_id, 'Graph has more events than one sync reads (' . count($events) . ' read)');
        }

        $synced       = 0;
        $errors       = 0;
        $seen_ids     = array();

        $write_types = class_exists('Azure_Event_CPT')
            ? Azure_Event_CPT::write_post_types()
            : array('pta_event');

        $this->set_batch_event_ids($events);

        foreach ($events as $event) {
            // Outlook still has this event even if writing it fails below,
            // so its existing post must not be pruned.
            if (is_array($event) && !empty($event['id'])) {
                $seen_ids[(string) $event['id']] = true;
            }
            try {
                $categories = class_exists('Azure_Calendar_Mapping_Manager')
                    ? Azure_Calendar_Mapping_Manager::categories_for_event($event, $category_or_mapping)
                    : (is_string($category_or_mapping) ? array($category_or_mapping) : array());
                if (class_exists('Azure_Calendar_Series_Manager')) {
                    $series_category = Azure_Calendar_Series_Manager::category_for_event($event);
                    if ($series_category !== '') {
                        $categories = array($series_category);
                    }
                }
                $wrote = true;
                foreach ($write_types as $post_type) {
                    if (!$this->upsert_event($event, $calendar_id, $categories, $post_type, $mailbox_email)) {
                        $wrote = false;
                    }
                }
                if ($wrote) {
                    $synced++;
                } else {
                    $errors++;
                }
            } catch (\Throwable $e) {
                $event_id = isset($event['id']) ? $event['id'] : '(no id)';
                Azure_Logger::error("Calendar Sync Engine: exception syncing event {$event_id} - " . $e->getMessage(), 'Calendar');
                $errors++;
            }
        }

        // Prune posts whose Outlook source has been deleted.
        // Scoped to (a) this calendar, (b) each write post type, and
        // (c) the same date window we just asked Graph about. Skipped when
        // Graph had more events than we read, or when the prune is larger
        // than the safety cap allows.
        $deleted       = 0;
        $prune_skipped = '';
        if ($errors) {
            $prune_skipped = 'One or more Outlook events could not be saved; nothing was removed';
        } elseif (defined('EMPTY_TRASH_DAYS') && !EMPTY_TRASH_DAYS) {
            $prune_skipped = 'WordPress trash is disabled; refusing permanent deletion';
        } else {
            $limits = self::prune_limits($calendar_id);
            $plans  = array();
            foreach ($write_types as $post_type) {
                $plans[$post_type] = $this->plan_prune($calendar_id, $seen_ids, $start_date, $end_date, $post_type);
                $blocked = self::prune_cap_exceeded(count($plans[$post_type]['orphans']), $plans[$post_type]['candidates'], $limits);
                if ($blocked !== '') {
                    $prune_skipped = "{$blocked}; nothing was removed (raise calendar_sync_prune_max_count / calendar_sync_prune_max_percent or the azure_calendar_sync_prune_limits filter if this is intended)";
                    break;
                }
            }
            if ($prune_skipped === '') {
                foreach ($plans as $post_type => $plan) {
                    $deleted += $this->trash_orphans($plan['orphans'], $post_type);
                }
            }
        }

        // Only a complete snapshot that passed the deletion guard can
        // establish that a series date disappeared in Outlook.
        if ($prune_skipped === '' && class_exists('Azure_Calendar_Series_Manager')) {
            try {
                Azure_Calendar_Series_Manager::reconcile_from_sync($calendar_id, (string) $mailbox_email, $events, $start_date, $end_date);
            } catch (\Throwable $e) {
                Azure_Logger::warning('Calendar Sync Engine: series reconcile failed - ' . $e->getMessage(), 'Calendar');
            }
        }

        if ($prune_skipped !== '') {
            $errors = max(1, $errors);
            Azure_Logger::error("Calendar Sync Engine: {$calendar_id} prune skipped - {$prune_skipped}. Sign-up sheet cleanup skipped too.", 'Calendar');
        } elseif (class_exists('Azure_Volunteer_Signup')) {
            $orphans = Azure_Volunteer_Signup::purge_orphan_sheets();
            if ($orphans) {
                Azure_Logger::info("Calendar Sync Engine: moved {$orphans} sign-up sheet(s) whose event was removed to the trash", 'Calendar');
            }
        }

        Azure_Logger::info(
            "Calendar Sync Engine: {$calendar_id} done. synced={$synced}, deleted={$deleted}, errors={$errors}",
            'Calendar'
        );

        $result = array(
            'success'        => $prune_skipped === '',
            'calendar_id'    => $calendar_id,
            'events_synced'  => $synced,
            'events_deleted' => $deleted,
            'errors'         => $errors,
            'prune_skipped'  => $prune_skipped !== '',
        );
        if ($prune_skipped !== '') {
            $result['error_message'] = $prune_skipped;
        }
        return $result;
    }

    /**
     * Result for a calendar whose Graph fetch failed. Nothing was written,
     * trashed or purged.
     *
     * @param string $calendar_id
     * @param string $fetch_error
     * @return array
     */
    private function fetch_failed_result($calendar_id, $fetch_error) {
        Azure_Logger::error(
            "Calendar Sync Engine: skipping {$calendar_id} — Graph fetch failed ({$fetch_error}); not pruning local events or sign-up sheets. synced=0, deleted=0, errors=1",
            'Calendar'
        );
        return array(
            'success'        => false,
            'calendar_id'    => $calendar_id,
            'events_synced'  => 0,
            'events_deleted' => 0,
            'errors'         => 1,
            'prune_skipped'  => true,
            'error_message'  => $fetch_error,
        );
    }

    /**
     * One-line summary of the calendars that failed, for the admin notice,
     * the activity log and the AI Connectors sync tool.
     *
     * @param string[] $failures "Calendar: reason" lines.
     * @return string
     */
    public static function failure_message(array $failures) {
        $count = count($failures);
        return ($count === 1
                ? '1 calendar failed to sync, so no events or sign-up sheets were removed from it: '
                : "{$count} calendars failed to sync, so no events or sign-up sheets were removed from them: ")
            . implode(' | ', $failures);
    }

    /**
     * Safety cap on one prune, from settings and the
     * `azure_calendar_sync_prune_limits` filter. A zero disables that rule.
     *
     * @param string $calendar_id
     * @return array{max_count:int,max_percent:int,percent_grace:int}
     */
    public static function prune_limits($calendar_id = '') {
        $limits = array(
            'max_count'     => (int) Azure_Settings::get_setting('calendar_sync_prune_max_count', self::DEFAULT_PRUNE_MAX_COUNT),
            'max_percent'   => (int) Azure_Settings::get_setting('calendar_sync_prune_max_percent', self::DEFAULT_PRUNE_MAX_PERCENT),
            'percent_grace' => self::DEFAULT_PRUNE_PERCENT_GRACE,
        );
        $limits = self::filter('azure_calendar_sync_prune_limits', $limits, $calendar_id);
        return array(
            'max_count'     => max(0, (int) ($limits['max_count'] ?? 0)),
            'max_percent'   => max(0, (int) ($limits['max_percent'] ?? 0)),
            'percent_grace' => max(0, (int) ($limits['percent_grace'] ?? 0)),
        );
    }

    /**
     * Why a prune of $orphans out of $candidates synced posts is too large,
     * or '' when it is allowed.
     *
     * @param int   $orphans    Posts the prune would trash.
     * @param int   $candidates Synced posts for this calendar in the window.
     * @param array $limits     From prune_limits().
     * @return string
     */
    public static function prune_cap_exceeded($orphans, $candidates, array $limits) {
        $orphans    = (int) $orphans;
        $candidates = (int) $candidates;
        if ($orphans <= 0) {
            return '';
        }
        $max_count = (int) ($limits['max_count'] ?? 0);
        if ($max_count > 0 && $orphans > $max_count) {
            return "would trash {$orphans} events, more than the limit of {$max_count} per sync";
        }
        $max_percent = (int) ($limits['max_percent'] ?? 0);
        $grace       = (int) ($limits['percent_grace'] ?? 0);
        if ($max_percent > 0 && $orphans > $grace && $candidates > 0 && $orphans * 100 > $max_percent * $candidates) {
            $percent = (int) round($orphans * 100 / $candidates);
            return "would trash {$orphans} of {$candidates} synced events ({$percent}%), more than the limit of {$max_percent}% per sync";
        }
        return '';
    }

    /**
     * Whether a trashed post was put there by the prune step and has not
     * been restored or re-trashed by hand since.
     *
     * @param int $post_id
     * @return bool
     */
    public static function was_trashed_by_sync($post_id) {
        $marker     = (string) get_post_meta((int) $post_id, self::TRASHED_BY_SYNC_META, true);
        $trashed_at = (string) get_post_meta((int) $post_id, '_wp_trash_meta_time', true);
        return $marker !== '' && $marker === $trashed_at;
    }

    /**
     * apply_filters() when WordPress is loaded.
     *
     * @param string $hook
     * @param mixed  $value
     * @param mixed  ...$args
     * @return mixed
     */
    private static function filter($hook, $value, ...$args) {
        return function_exists('apply_filters') ? apply_filters($hook, $value, ...$args) : $value;
    }

    /**
     * Find every pta_event whose `_outlook_calendar_id` matches and
     * whose `_outlook_event_id` is NOT in the seen set, provided its
     * `_EventStartDate` falls within the supplied sync window. The caller
     * checks the safety cap, then trashes them with trash_orphans().
     *
     * Why the window filter: Graph was only asked about events in
     * [$start, $end]. An older or further-future pta_event is missing
     * from the response for a benign reason (we didn't ask), not
     * because it was deleted at source. Restricting the prune to the
     * same window avoids false-positive deletions.
     *
     * Why trash (not force-delete): the prune fires on every sync run
     * and a malformed Graph response (rate-limit, partial result) could
     * temporarily return zero events. Trash is reversible from the WP
     * admin Events list within the standard 30-day retention.
     *
     * Locally-authored events (no `_outlook_event_id` meta or empty
     * string) are never touched.
     *
     * @param string $calendar_id    Outlook calendar id (matches `_outlook_calendar_id`).
     * @param array  $seen_ids       map of outlook_event_id => true that came back from Graph.
     * @param string $start_date_iso ISO 8601 window start (UTC, e.g. `2026-05-01T00:00:00Z`).
     * @param string $end_date_iso   ISO 8601 window end.
     * @param string $post_type      Event store post type.
     * @return array{candidates:int,orphans:array<int,string>} Synced posts in the window, and post id => outlook id to trash.
     */
    private function plan_prune($calendar_id, array $seen_ids, $start_date_iso, $end_date_iso, $post_type = 'pta_event') {
        global $wpdb;

        $plan = array('candidates' => 0, 'orphans' => array());

        // Convert ISO-Z to WP-local 'Y-m-d H:i:s' to compare against
        // `_EventStartDate` (which is WP-local in TEC's schema, see
        // upsert_event() above).
        $wp_tz       = azure_wp_timezone_string();
        $window_start = $this->iso_to_wp_local($start_date_iso, $wp_tz);
        $window_end   = $this->iso_to_wp_local($end_date_iso,   $wp_tz);
        if ($window_start === false || $window_end === false) {
            return $plan;
        }

        // Candidate posts: same calendar, start date inside the window,
        // not already trashed. Limit defensively so a pathological
        // result set can't run away.
        $candidates = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID,
                    cal.meta_value  AS outlook_calendar_id,
                    oeid.meta_value AS outlook_event_id,
                    start.meta_value AS start_date
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} cal
                 ON p.ID = cal.post_id AND cal.meta_key = '_outlook_calendar_id'
             INNER JOIN {$wpdb->postmeta} oeid
                 ON p.ID = oeid.post_id AND oeid.meta_key = '_outlook_event_id'
             INNER JOIN {$wpdb->postmeta} start
                 ON p.ID = start.post_id AND start.meta_key = '_EventStartDate'
             WHERE p.post_type   = %s
               AND p.post_status IN ('publish','future','draft','private')
               AND cal.meta_value = %s
               AND oeid.meta_value <> ''
               AND start.meta_value >= %s
               AND start.meta_value <= %s
             LIMIT 2000",
            (string) $post_type,
            (string) $calendar_id,
            $window_start,
            $window_end
        ));

        if (empty($candidates)) {
            return $plan;
        }

        $plan['candidates'] = count($candidates);
        foreach ($candidates as $row) {
            $outlook_id = (string) $row->outlook_event_id;
            if ($outlook_id === '' || isset($seen_ids[$outlook_id])) {
                // Still present in Outlook — leave alone.
                continue;
            }
            $plan['orphans'][(int) $row->ID] = $outlook_id;
        }

        return $plan;
    }

    /**
     * Trash the posts plan_prune() found, marking each so it is restored if
     * its Outlook event comes back.
     *
     * Why trash (not force-delete): trash is reversible from the WP admin
     * Events list within the standard 30-day retention, and upsert_event()
     * restores a sync-trashed post on its own when Graph lists it again.
     *
     * @param array<int,string> $orphans   post id => outlook event id.
     * @param string            $post_type Event store post type.
     * @return int Count of posts trashed.
     */
    private function trash_orphans(array $orphans, $post_type = 'pta_event') {
        $deleted = 0;
        foreach ($orphans as $post_id => $outlook_id) {
            $post_id = (int) $post_id;
            $result  = wp_trash_post($post_id);
            if ($result) {
                $deleted++;
                $trashed_at = (string) get_post_meta($post_id, '_wp_trash_meta_time', true);
                if ($trashed_at !== '') {
                    update_post_meta($post_id, self::TRASHED_BY_SYNC_META, $trashed_at);
                }
                Azure_Logger::info(
                    "Calendar Sync Engine: trashed orphan {$post_type} #{$post_id} (outlook_event_id={$outlook_id})",
                    'Calendar'
                );
            } else {
                Azure_Logger::warning(
                    "Calendar Sync Engine: failed to trash orphan {$post_type} #{$post_id} (outlook_event_id={$outlook_id})",
                    'Calendar'
                );
            }
        }

        return $deleted;
    }

    /**
     * Convert an ISO 8601 (Z) string used for Graph windows into the
     * WP-local datetime form used by `_EventStartDate`.
     *
     * @return string|false
     */
    private function iso_to_wp_local($iso, $wp_timezone) {
        if (!is_string($iso) || $iso === '') return false;
        try {
            $dt = new DateTime($iso);
            $dt->setTimezone(new DateTimeZone($wp_timezone ?: 'UTC'));
            return $dt->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Upsert one processed Graph event (from get_calendar_events) into
     * a pta_event post. Outlook is always the source of truth: any
     * existing pta_event found by `_outlook_event_id` is overwritten.
     *
     * @param array  $event         Processed event ({id,title,start,end,allDay,location,description,categories}).
     * @param string $calendar_id   Outlook calendar ID (stored in _outlook_calendar_id).
     * @param string|string[] $category_name Category term(s) to assign.
     * @param string $post_type Event store post type (pta_event or tribe_events).
     * @return int|false post ID on success, false on failure.
     */
    private function upsert_event(array $event, $calendar_id, $category_name, $post_type = 'pta_event', $mailbox_email = '') {
        if (empty($event['id'])) {
            return false;
        }

        $allowed_types = class_exists('Azure_Event_CPT')
            ? Azure_Event_CPT::write_post_types()
            : array('pta_event');
        if (!in_array($post_type, $allowed_types, true) && $post_type !== 'pta_event' && $post_type !== 'tribe_events') {
            $post_type = 'pta_event';
        }

        $outlook_event_id = (string) $event['id'];
        $existing_id      = $this->find_event_by_outlook_id($outlook_event_id, $post_type);
        if (!$existing_id) {
            $existing_id = $this->find_regenerated_occurrence($event, $calendar_id, $post_type);
            if ($existing_id) {
                Azure_Logger::info(
                    "Calendar Sync Engine: occurrence of series {$event['seriesMasterId']} got a new Outlook ID; keeping {$post_type} #{$existing_id}",
                    'Calendar'
                );
            }
        }

        // Resolve TZ + dates in WP-local form
        $wp_timezone = azure_wp_timezone_string();
        $start_local = $this->to_wp_local_datetime($event['start'] ?? '', $wp_timezone);
        $end_local   = $this->to_wp_local_datetime($event['end'] ?? '',   $wp_timezone);

        if (!$start_local || !$end_local) {
            Azure_Logger::warning("Calendar Sync Engine: bad date for event {$outlook_event_id}, skipping", 'Calendar');
            return false;
        }

        $title       = isset($event['title']) ? (string) $event['title'] : '';
        $description = isset($event['description']) ? (string) $event['description'] : '';
        $all_day     = !empty($event['allDay']);
        $venue       = isset($event['location']) ? (string) $event['location'] : '';

        $post_data = array(
            'post_type'    => $post_type,
            'post_status'  => 'publish',
            'post_title'   => $title !== '' ? $title : '(Untitled event)',
            'post_content' => $description,
        );

        $restored = false;
        if ($existing_id) {
            $existing_status = function_exists('get_post_status') ? get_post_status($existing_id) : '';
            $trashed_by_sync = $existing_status === 'trash' && self::was_trashed_by_sync($existing_id);
            if (!self::may_update_existing_outlook_event($existing_status, $trashed_by_sync)) {
                Azure_Logger::info(
                    "Calendar Sync Engine: leaving trashed {$post_type} #{$existing_id} in trash (outlook_event_id={$outlook_event_id})",
                    'Calendar'
                );
                return $existing_id;
            }
            if ($trashed_by_sync) {
                // Fires untrashed_post, which restores the event's sign-up sheets.
                if (!wp_untrash_post($existing_id)) {
                    Azure_Logger::error("Calendar Sync Engine: failed to restore sync-trashed {$post_type} #{$existing_id} (outlook_event_id={$outlook_event_id})", 'Calendar');
                    return false;
                }
                $restored = true;
                Azure_Logger::info(
                    "Calendar Sync Engine: restored {$post_type} #{$existing_id} from the trash; its Outlook event is back (outlook_event_id={$outlook_event_id})",
                    'Calendar'
                );
            }
            $post_data['ID'] = $existing_id;
            $post_id = wp_update_post($post_data, true);
        } else {
            $post_id = wp_insert_post($post_data, true);
        }

        if (is_wp_error($post_id) || !$post_id) {
            $msg = is_wp_error($post_id) ? $post_id->get_error_message() : 'unknown error';
            Azure_Logger::error("Calendar Sync Engine: wp_insert/update_post failed for {$outlook_event_id}: {$msg}", 'Calendar');
            return false;
        }

        $post_id = (int) $post_id;
        if ($restored) {
            delete_post_meta($post_id, self::TRASHED_BY_SYNC_META);
        }

        // Core event meta (matches TEC's stored schema; pta_event reuses these names)
        update_post_meta($post_id, '_EventStartDate', $start_local);
        update_post_meta($post_id, '_EventEndDate',   $end_local);
        update_post_meta($post_id, '_EventStartDateUTC', $this->to_utc_datetime($start_local, $wp_timezone));
        update_post_meta($post_id, '_EventEndDateUTC',   $this->to_utc_datetime($end_local,   $wp_timezone));
        update_post_meta($post_id, '_EventAllDay', $all_day ? 'yes' : 'no');
        update_post_meta($post_id, '_EventTimezone', $wp_timezone);
        update_post_meta($post_id, '_EventTimezoneAbbr', $this->get_timezone_abbr($wp_timezone));

        $duration = strtotime($end_local) - strtotime($start_local);
        if ($duration > 0) {
            update_post_meta($post_id, '_EventDuration', $duration);
        }

        $venue_source = (string) get_post_meta($post_id, '_pta_event_venue_source', true);
        if ($venue !== '' && $venue_source !== 'manual') {
            update_post_meta($post_id, '_EventVenue', $venue);
        }

        // Sync bookkeeping
        update_post_meta($post_id, '_outlook_event_id',    $outlook_event_id);
        update_post_meta($post_id, '_outlook_calendar_id', (string) $calendar_id);
        if ($mailbox_email !== '') {
            update_post_meta($post_id, '_outlook_mailbox_email', sanitize_email($mailbox_email));
        }
        $event_type = (string) ($event['type'] ?? '');
        $series_master = (string) ($event['seriesMasterId'] ?? '');
        if ($series_master === '' && in_array($event_type, array('seriesMaster', 'occurrence', 'exception'), true)) {
            $series_master = (string) $outlook_event_id;
        }
        if ($series_master !== '') {
            update_post_meta($post_id, '_outlook_series_master_id', $series_master);
        }
        if ($event_type !== '') {
            update_post_meta($post_id, '_outlook_event_type', $event_type);
        }
        $ical_uid = (string) ($event['iCalUId'] ?? '');
        if ($ical_uid !== '') {
            update_post_meta($post_id, '_outlook_ical_uid', $ical_uid);
        }
        $original_start = (string) ($event['originalStart'] ?? '');
        if ($original_start !== '') {
            update_post_meta($post_id, '_outlook_original_start', $original_start);
        }
        $occurrence_key = self::occurrence_key($event);
        if ($occurrence_key !== '') {
            update_post_meta($post_id, '_pta_occurrence_key', $occurrence_key);
        }
        if ($series_master !== '' && class_exists('Azure_Calendar_Series_Manager')) {
            $series_id = Azure_Calendar_Series_Manager::series_id_for_master($series_master);
            if ($series_id) {
                update_post_meta($post_id, '_pta_series_id', (int) $series_id);
            }
        }
        update_post_meta($post_id, '_outlook_last_sync',   current_time('mysql'));
        update_post_meta($post_id, '_outlook_sync_status', 'synced');
        update_post_meta($post_id, '_sync_direction',      'from_outlook');

        // Online-meeting joinUrl. v3.125: Graph fetch now selects
        // isOnlineMeeting + onlineMeeting + onlineMeetingUrl +
        // onlineMeetingProvider + webLink. Write the canonical
        // joinUrl into the dedicated meta key that
        // Azure_Event_CPT::extract_online_meeting_url() checks
        // first, so the Join button works for Teams-scheduled
        // events whose body doesn't contain a scrape-able URL.
        // Anything previously body-scraped still works because the
        // helper falls back to scanning the post body.
        $join_url = isset($event['joinUrl']) ? (string) $event['joinUrl'] : '';
        $join_source = (string) get_post_meta($post_id, '_pta_online_meeting_url_source', true);
        if ($join_source !== 'manual') {
            if ($join_url !== '') {
                update_post_meta($post_id, '_pta_online_meeting_url', esc_url_raw($join_url));
                update_post_meta($post_id, '_pta_online_meeting_url_source', 'outlook');
                if (!empty($event['onlineProvider'])) {
                    update_post_meta($post_id, '_pta_online_meeting_provider', sanitize_text_field($event['onlineProvider']));
                }
            } else {
                // Clear stale Outlook-sourced values only. Manual
                // editor entries (source=manual) are left alone.
                $previous = get_post_meta($post_id, '_pta_online_meeting_url', true);
                if ($previous && $join_source === 'outlook') {
                    delete_post_meta($post_id, '_pta_online_meeting_url');
                    delete_post_meta($post_id, '_pta_online_meeting_url_source');
                }
            }
        }

        // Category: the Outlook mapping category is the primary term.
        // Keep extra local tags (PTSA Meeting) and re-apply that tag when
        // the title is a Board / General meeting so the next sync does not
        // wipe the shortcode's discovery category.
        $terms = array();
        $category_names = is_array($category_name) ? $category_name : array($category_name);
        $category_names = array_values(array_unique(array_filter(array_map('trim', $category_names))));
        if (!empty($category_names)) {
            update_post_meta($post_id, '_pta_event_category_name', $category_names[0]);
            $terms = array_merge($terms, $category_names);
        }
        $taxonomy = class_exists('Azure_Event_CPT')
            ? Azure_Event_CPT::write_taxonomy($post_type)
            : 'pta_event_category';
        if (taxonomy_exists($taxonomy)) {
            if (class_exists('Azure_PTSA_Meetings')) {
                $existing = wp_get_object_terms($post_id, $taxonomy, array('fields' => 'names'));
                if (!is_wp_error($existing)) {
                    $terms = array_merge($terms, Azure_PTSA_Meetings::preserved_category_names($existing));
                }
                if (Azure_PTSA_Meetings::is_meeting_title($title)) {
                    $terms[] = Azure_PTSA_Meetings::CATEGORY_NAME;
                }
            }
            $terms = array_values(array_unique(array_filter($terms)));
            if (!empty($terms)) {
                wp_set_object_terms($post_id, $terms, $taxonomy, false);
            }
        }

        if (class_exists('Azure_Volunteer_Signup') && $post_type === 'pta_event') {
            Azure_Volunteer_Signup::on_event_synced($post_id);
        }

        return $post_id;
    }

    /**
     * Whether an existing Outlook-linked post may be overwritten.
     *
     * Posts an admin trashed stay trashed. Graph calendarView can keep
     * listing a deleted series (sometimes even with isCancelled=false);
     * publishing over the trash row would put the meetings back on the
     * site. Posts the sync itself trashed (see was_trashed_by_sync()) are
     * restored, because Outlook listing them again means they are back.
     *
     * @param string $post_status     WordPress post status.
     * @param bool   $trashed_by_sync Whether the prune step trashed it.
     * @return bool
     */
    public static function may_update_existing_outlook_event($post_status, $trashed_by_sync = false) {
        return $post_status !== 'trash' || $trashed_by_sync;
    }

    /**
     * Write one processed Graph event to every event-store post type.
     * Used by the series manager so its posts get exactly the same meta as
     * a pull sync, and the next pull sync matches them instead of
     * creating duplicates.
     *
     * @param array           $event         Processed Graph event.
     * @param string          $calendar_id
     * @param string|string[] $categories
     * @param string          $mailbox_email
     * @param array           $batch         Every processed event in this write, for the fallback-match guard.
     * @return int|false The pta_event post ID (or the first post type written).
     */
    public function upsert_occurrence(array $event, $calendar_id, $categories, $mailbox_email = '', array $batch = array()) {
        $this->set_batch_event_ids($batch ?: array($event));
        $write_types = class_exists('Azure_Event_CPT')
            ? Azure_Event_CPT::write_post_types()
            : array('pta_event');
        $result = false;
        foreach ($write_types as $post_type) {
            $post_id = $this->upsert_event($event, $calendar_id, $categories, $post_type, $mailbox_email);
            if (!$post_id) {
                return false;
            }
            if ($result === false || $post_type === 'pta_event') {
                $result = (int) $post_id;
            }
        }
        return $result;
    }

    /**
     * Stable identity for one date of a recurring series:
     * seriesMasterId + the local date it was originally scheduled on.
     *
     * Outlook can hand an occurrence a new ID (for example after the series
     * time changes), but its master and original date stay the same, so
     * this keeps the same pta_event post — and its sign-up sheets —
     * attached across regenerations.
     *
     * @param array $event Processed Graph event.
     * @return string Empty when the event is not part of a series.
     */
    public static function occurrence_key(array $event) {
        $master = (string) ($event['seriesMasterId'] ?? '');
        if ($master === '' || ($event['type'] ?? '') === 'seriesMaster') {
            return '';
        }
        $when = (string) ($event['originalStart'] ?? '');
        if ($when === '') {
            $when = (string) ($event['start'] ?? '');
        }
        if ($when === '') {
            return '';
        }
        try {
            $dt = new DateTime(preg_replace('/\.\d+/', '', $when), new DateTimeZone('UTC'));
            $dt->setTimezone(new DateTimeZone(azure_wp_timezone_string() ?: 'UTC'));
            return $master . '|' . $dt->format('Y-m-d');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * @param array $events Processed Graph events.
     */
    private function set_batch_event_ids(array $events) {
        $this->batch_event_ids = array();
        foreach ($events as $event) {
            if (is_array($event) && !empty($event['id'])) {
                $this->batch_event_ids[(string) $event['id']] = true;
            }
        }
    }

    /**
     * Find the post for a series occurrence whose Outlook ID changed: same
     * calendar, then the same iCalUId or the same master + original date.
     * Include trash so the caller can distinguish a manual deletion from
     * an automatic one. Never take a post owned by another current event.
     *
     * @param array  $event
     * @param string $calendar_id
     * @param string $post_type
     * @return int|false
     */
    private function find_regenerated_occurrence(array $event, $calendar_id, $post_type) {
        if ((string) ($event['seriesMasterId'] ?? '') === '') {
            return false;
        }
        $lookups = array(
            '_outlook_ical_uid'  => (string) ($event['iCalUId'] ?? ''),
            '_pta_occurrence_key' => self::occurrence_key($event),
        );
        foreach ($lookups as $meta_key => $value) {
            if ($value === '') {
                continue;
            }
            foreach ($this->find_occurrences_by_meta($meta_key, $value, (string) $calendar_id, $post_type) as $candidate) {
                $owner = (string) get_post_meta($candidate, '_outlook_event_id', true);
                if ($owner !== '' && $owner !== (string) $event['id'] && isset($this->batch_event_ids[$owner])) {
                    continue;
                }
                return (int) $candidate;
            }
        }
        // Before 3.147.220, posts had the master and local start but no
        // occurrence key. Exchange may re-ID them before the first new sync.
        // Only reuse an unambiguous, previously unkeyed match.
        $key = $lookups['_pta_occurrence_key'];
        if ($key === '') {
            return false;
        }
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
             JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key='_outlook_series_master_id'
             JOIN {$wpdb->postmeta} c ON c.post_id=p.ID AND c.meta_key='_outlook_calendar_id'
             JOIN {$wpdb->postmeta} d ON d.post_id=p.ID AND d.meta_key='_EventStartDate'
             LEFT JOIN {$wpdb->postmeta} k ON k.post_id=p.ID AND k.meta_key='_pta_occurrence_key'
             WHERE p.post_type=%s AND m.meta_value=%s AND c.meta_value=%s
               AND LEFT(d.meta_value,10)=%s AND k.post_id IS NULL LIMIT 2",
            $post_type, $event['seriesMasterId'], $calendar_id, substr($key, -10)
        ));
        if (count((array) $ids) !== 1) {
            return false;
        }
        $owner = (string) get_post_meta($ids[0], '_outlook_event_id', true);
        return $owner !== '' && !isset($this->batch_event_ids[$owner]) ? (int) $ids[0] : false;
    }

    /**
     * @return int[]
     */
    private function find_occurrences_by_meta($meta_key, $meta_value, $calendar_id, $post_type) {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
             INNER JOIN {$wpdb->postmeta} cal ON p.ID = cal.post_id AND cal.meta_key = '_outlook_calendar_id'
             WHERE pm.meta_key = %s
               AND pm.meta_value = %s
               AND cal.meta_value = %s
               AND p.post_type = %s
             ORDER BY (p.post_status = 'trash') ASC, p.ID ASC
             LIMIT 10",
            $meta_key,
            $meta_value,
            $calendar_id,
            $post_type
        ));
        return array_map('intval', (array) $ids);
    }

    /**
     * Look up an existing synced event by `_outlook_event_id` + post type.
     *
     * @param string $outlook_event_id
     * @param string $post_type
     * @return int|false
     */
    private function find_event_by_outlook_id($outlook_event_id, $post_type = 'pta_event') {
        global $wpdb;

        if ($outlook_event_id === '') {
            return false;
        }

        $post_id = $wpdb->get_var($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
             WHERE pm.meta_key = '_outlook_event_id'
               AND pm.meta_value = %s
               AND p.post_type = %s
             ORDER BY (p.post_status = 'trash') ASC, p.ID ASC
             LIMIT 1",
            $outlook_event_id,
            $post_type
        ));

        return $post_id ? (int) $post_id : false;
    }

    /**
     * Convert a Graph-processed datetime (ISO 8601 with offset, e.g.
     * 2026-06-01T09:00:00-07:00) to the WP-local 'Y-m-d H:i:s' form
     * that TEC's `_EventStartDate` expects.
     *
     * @param string $iso          Source ISO 8601 string.
     * @param string $wp_timezone  Target IANA timezone (WP setting).
     * @return string|false
     */
    private function to_wp_local_datetime($iso, $wp_timezone) {
        if (!is_string($iso) || $iso === '') {
            return false;
        }
        try {
            $dt = new DateTime($iso);
            $dt->setTimezone(new DateTimeZone($wp_timezone ?: 'UTC'));
            return $dt->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Convert a WP-local 'Y-m-d H:i:s' string back to UTC for the
     * `_EventStartDateUTC` / `_EventEndDateUTC` meta.
     *
     * @param string $local        WP-local datetime.
     * @param string $wp_timezone  Source IANA timezone.
     * @return string
     */
    private function to_utc_datetime($local, $wp_timezone) {
        try {
            $dt = new DateTime($local, new DateTimeZone($wp_timezone ?: 'UTC'));
            $dt->setTimezone(new DateTimeZone('UTC'));
            return $dt->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return $local;
        }
    }

    /**
     * Resolve the short tz abbreviation (`PST`, `EDT`, …) for a tz string.
     *
     * @param string $tz_string
     * @return string
     */
    private function get_timezone_abbr($tz_string) {
        try {
            $tz = new DateTimeZone($tz_string ?: 'UTC');
            $dt = new DateTime('now', $tz);
            return $dt->format('T');
        } catch (\Throwable $e) {
            return 'UTC';
        }
    }

    /**
     * Repair missing UTC/duration/timezone meta on existing pta_event
     * posts that came from a pre-v3.97 sync. Ported from the deleted
     * TEC integration ajax.
     *
     * @return array { repaired, errors, message }
     */
    public function repair_event_metadata() {
        global $wpdb;

        $events = $wpdb->get_results(
            "SELECT p.ID,
                    pm_start.meta_value AS start_date,
                    pm_end.meta_value   AS end_date
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm_outlook
                 ON p.ID = pm_outlook.post_id AND pm_outlook.meta_key = '_outlook_event_id'
             LEFT JOIN {$wpdb->postmeta} pm_start
                 ON p.ID = pm_start.post_id AND pm_start.meta_key = '_EventStartDate'
             LEFT JOIN {$wpdb->postmeta} pm_end
                 ON p.ID = pm_end.post_id AND pm_end.meta_key = '_EventEndDate'
             WHERE p.post_type IN ('pta_event','tribe_events')
               AND p.post_status = 'publish'"
        );

        if (empty($events)) {
            return array('repaired' => 0, 'errors' => 0, 'message' => 'No synced events found to repair.');
        }

        $wp_timezone = azure_wp_timezone_string();
        $repaired = 0;
        $errors   = 0;

        foreach ($events as $event) {
            try {
                if (empty($event->start_date) || empty($event->end_date)) {
                    $errors++;
                    continue;
                }

                $event_id = (int) $event->ID;
                update_post_meta($event_id, '_EventStartDateUTC', $this->to_utc_datetime($event->start_date, $wp_timezone));
                update_post_meta($event_id, '_EventEndDateUTC',   $this->to_utc_datetime($event->end_date,   $wp_timezone));
                update_post_meta($event_id, '_EventTimezone',     $wp_timezone);
                update_post_meta($event_id, '_EventTimezoneAbbr', $this->get_timezone_abbr($wp_timezone));

                $duration = strtotime($event->end_date) - strtotime($event->start_date);
                update_post_meta($event_id, '_EventDuration', max(0, $duration));

                $repaired++;
            } catch (\Throwable $e) {
                Azure_Logger::error("Calendar Sync Engine: repair failed for {$event->ID} - " . $e->getMessage(), 'Calendar');
                $errors++;
            }
        }

        return array(
            'repaired' => $repaired,
            'errors'   => $errors,
            'message'  => "Repaired metadata for {$repaired} events.",
        );
    }
}
