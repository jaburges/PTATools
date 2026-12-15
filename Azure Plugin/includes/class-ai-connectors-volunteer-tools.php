<?php
/**
 * MCP tools for the Volunteer Sign up module.
 *
 * Sheet details and fill counts are open to the "volunteer" role-grid group.
 * Volunteer names and emails are personal: they are returned only when the
 * account holds access_pta_tools (the Volunteer admin page capability) and
 * the "volunteer_people" group. Writes also need access_pta_tools. Unlinking
 * and removing slots are destructive and stay with administrators.
 *
 * Series templates and the dates copied from them are managed by the
 * module's own series code; tools here refuse changes that would make that
 * code delete sheets or signups.
 */
if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-volunteer-signup.php';

final class Azure_AI_Connectors_Volunteer_Tools {

    const WHEN = array('upcoming', 'past', 'all');
    const SLOT_KEYS = array('id', 'name', 'description', 'spots_needed', 'slot_start', 'slot_end');
    const MAX_SPOTS = 500;
    const EXPORT_KEYS = array('activity', 'time', 'name', 'email', 'people', 'signed_up');

    /** Sheet columns a series template shares with its dates. */
    const SERIES_COLUMNS = array('title', 'description', 'event_location', 'grade', 'teacher', 'status', 'allow_group', 'allow_teen');

    public static function register() {
        $policy = Azure_AI_Connectors_Policy::class;
        $cap = Azure_AI_Connectors_Access::VOLUNTEER_CAP;
        $id = array('id' => array('type' => 'integer', 'minimum' => 1, 'description' => 'Sheet id from vol_list_sheets.'));
        $slot = array('type' => 'object', 'additionalProperties' => false, 'description' => 'name, description, spots_needed (1-500), slot_start and slot_end ("15:30" or "2026-09-14 15:30"). Include id to change an existing slot.');
        $fields = array(
            'title' => array('type' => 'string', 'maxLength' => 255),
            'description' => array('type' => 'string', 'maxLength' => 5000),
            'event_date' => array('type' => 'string', 'maxLength' => 19, 'description' => 'Sheet date, e.g. 2026-09-14 or 2026-09-14 15:30. Empty clears it.'),
            'event_location' => array('type' => 'string', 'maxLength' => 500),
            'status' => array('type' => 'string', 'enum' => array('open', 'closed')),
            'allow_group' => array('type' => 'boolean', 'description' => 'Let one person sign up a group (party size).'),
            'allow_teen' => array('type' => 'boolean', 'description' => 'Let teens sign up with just an email address.'),
            'grade' => array('type' => 'string', 'maxLength' => 50),
            'teacher' => array('type' => 'string', 'maxLength' => 191),
        );
        $reader = array('edit_posts', $cap);
        $tools = array(
            'vol_list_sheets' => array('List volunteer sign-up sheets',
                'Sheets with their linked event or series, dates, slot count and fill counts. No volunteer names. Default: upcoming sheets and series templates, soonest first.',
                $policy::KIND_READ, 'volunteer', $reader, array(
                    'when' => array('type' => 'string', 'enum' => self::WHEN, 'description' => 'upcoming (default, includes undated sheets and series templates), past or all.'),
                    'from' => array('type' => 'string', 'maxLength' => 10, 'description' => 'Earliest sheet date, YYYY-MM-DD.'),
                    'to' => array('type' => 'string', 'maxLength' => 10, 'description' => 'Latest sheet date, YYYY-MM-DD.'),
                    'search' => array('type' => 'string', 'maxLength' => 200, 'description' => 'Matches title or location.'),
                    'status' => array('type' => 'string', 'enum' => array('open', 'closed', 'any')),
                    'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 100),
                    'page' => array('type' => 'integer', 'minimum' => 1),
                ), array()),
            'vol_get_sheet' => array('Get a volunteer sign-up sheet',
                'One sheet with every slot and its fill count. Volunteer names and emails are included only for accounts allowed to see them; otherwise personal_details is "hidden" and only counts are returned.',
                $policy::KIND_READ, 'volunteer', $reader, $id, array('id')),
            'vol_export_signups' => array('Export volunteer sign-ups',
                'Every signup on one sheet: activity, time, name, email, party size and when they signed up, as structured rows or CSV text, the same as the wp-admin CSV download. Personal data: show it only to the user who asked.',
                $policy::KIND_READ, 'volunteer_people', array($cap), $id + array(
                    'format' => array('type' => 'string', 'enum' => array('rows', 'csv'), 'description' => 'rows (default) or csv.'),
                ), array('id')),
            'vol_create_sheet' => array('Create a volunteer sign-up sheet',
                'Create a single sheet with its slots, optionally linked to an existing calendar event (it then takes that event\'s date). To make it a recurring series use vol_link_sheet with series=true.',
                $policy::KIND_CREATE, 'volunteer_create', array($cap), $fields + array(
                    'event_id' => array('type' => 'integer', 'minimum' => 1, 'description' => 'Calendar event (pta_event) to show the sheet on.'),
                    'slots' => array('type' => 'array', 'maxItems' => 50, 'items' => $slot),
                ), array('title')),
            'vol_update_sheet' => array('Update a volunteer sign-up sheet',
                'Change only the fields you send. Slots with an id are patched, slots without one are added; slots you leave out are kept. Editing a series template updates every date in the series; its slots are edited in wp-admin.',
                $policy::KIND_UPDATE, 'volunteer_edit', array($cap), $id + $fields + array(
                    'slots' => array('type' => 'array', 'maxItems' => 50, 'items' => $slot),
                ), array('id')),
            'vol_link_sheet' => array('Link a volunteer sheet to an event or series',
                'Show a single sheet on a calendar event, taking the event\'s date. With series=true the sheet becomes the template for that event\'s recurring Outlook series and is copied onto every date (only for sheets with no signups yet).',
                $policy::KIND_UPDATE, 'volunteer_edit', array($cap), $id + array(
                    'event_id' => array('type' => 'integer', 'minimum' => 1),
                    'series' => array('type' => 'boolean'),
                ), array('id', 'event_id')),
            'vol_unlink_sheet' => array('Unlink a volunteer sheet from its event',
                'Stop showing a single sheet on its calendar event. The sheet and its signups are kept.',
                $policy::KIND_DESTRUCTIVE, Azure_AI_Connectors_Access::ADMIN_GROUP, array($cap), $id, array('id')),
            'vol_remove_slot' => array('Remove a volunteer slot',
                'Remove one slot from a sheet together with everyone signed up for it. Not for series templates.',
                $policy::KIND_DESTRUCTIVE, Azure_AI_Connectors_Access::ADMIN_GROUP, array($cap), $id + array(
                    'slot_id' => array('type' => 'integer', 'minimum' => 1),
                ), array('id', 'slot_id')),
        );
        foreach ($tools as $name => list($title, $description, $kind, $access, $caps, $props, $required)) {
            $def = array(
                'group' => 'volunteer', 'access' => $access, 'kind' => $kind,
                'title' => $title, 'description' => $description,
                'permission' => $caps,
                'available' => array('Azure_AI_Connectors_Access', 'volunteer_enabled'),
                'input_schema' => array('type' => 'object', 'properties' => $props, 'required' => $required, 'additionalProperties' => false),
                'callback' => static function (array $args) use ($name, $kind) {
                    try {
                        return self::run($name, $args, $kind !== Azure_AI_Connectors_Policy::KIND_READ);
                    } catch (InvalidArgumentException $e) {
                        return new WP_Error('volunteer_invalid', $e->getMessage(), array('status' => 400));
                    } catch (RuntimeException $e) {
                        return new WP_Error('volunteer_database', 'The volunteer request could not be completed.', array('status' => 500));
                    }
                },
            );
            Azure_AI_Connectors_Registry::register($name, $def);
        }
    }

    /** Volunteer names and emails: the admin page capability plus the role grant. */
    public static function can_see_people() {
        return current_user_can(Azure_AI_Connectors_Access::VOLUNTEER_CAP)
            && Azure_AI_Connectors_Access::allows(null, array('access' => 'volunteer_people'));
    }

    private static function run($name, array $args, $write) {
        global $wpdb;
        if (!Azure_AI_Connectors_Access::volunteer_enabled()) {
            return new WP_Error('pta_ai_unavailable', 'The Volunteer Sign up module is off.', array('status' => 403));
        }
        if (!$write) {
            return self::dispatch($name, $args, false);
        }

        // As for newsletter drafts, fail closed if rollback or range locks aren't available.
        $engines = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s) AND ENGINE = 'InnoDB'",
            Azure_Database::get_table_name('volunteer_sheets'),
            Azure_Database::get_table_name('volunteer_activities'),
            Azure_Database::get_table_name('volunteer_signups')
        ));
        self::checked((string) $engines === '3');
        self::checked($wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'));
        self::checked($wpdb->query('START TRANSACTION'));
        $committed = false;
        try {
            $result = self::dispatch($name, $args, true);
            if (is_wp_error($result)) {
                return $result;
            }
            self::checked($wpdb->query('COMMIT'));
            $committed = true;
        } finally {
            if (!$committed) {
                self::checked($wpdb->query('ROLLBACK'));
            }
        }
        self::touch();
        return $result;
    }

    /** Zero changed rows is valid for an idempotent update. Reads can return [] on SQL errors. */
    private static function checked($result) {
        global $wpdb;
        if ($result === false || !empty($wpdb->last_error)) {
            throw new RuntimeException('Volunteer database operation failed.');
        }
        return $result;
    }

    private static function dispatch($name, array $args, $write) {
        if ($name === 'vol_list_sheets') {
            return self::list_sheets($args);
        }
        if ($name === 'vol_create_sheet') {
            return self::create_sheet($args);
        }
        $sheet = self::checked(Azure_Volunteer_Signup::get_sheet((int) $args['id'], $write));
        if (!$sheet || (string) ($sheet->status ?? '') === 'trashed') {
            return new WP_Error('volunteer_not_found', 'No volunteer sheet with that id.', array('status' => 404));
        }
        switch ($name) {
            case 'vol_get_sheet':
                return self::sheet_detail($sheet);
            case 'vol_export_signups':
                return self::export($sheet, $args['format'] ?? 'rows');
            case 'vol_update_sheet':
                return self::update_sheet($sheet, $args);
            case 'vol_link_sheet':
                return self::link_sheet($sheet, (int) $args['event_id'], !empty($args['series']));
            case 'vol_unlink_sheet':
                return self::unlink_sheet($sheet);
            case 'vol_remove_slot':
                return self::remove_slot($sheet, (int) $args['slot_id']);
        }
        return new WP_Error('pta_ai_unknown_tool', 'Unknown volunteer tool.');
    }

    // ─── Reads ───────────────────────────────────────────────────────

    private static function list_sheets(array $args) {
        $when = $args['when'] ?? 'upcoming';
        $from = self::day($args['from'] ?? '', 'from');
        $to = self::day($args['to'] ?? '', 'to');
        $status = $args['status'] ?? 'any';
        $search = strtolower(trim((string) ($args['search'] ?? '')));
        $today = current_time('Y-m-d');
        $ranged = $from !== '' || $to !== '';

        $all = (array) Azure_Volunteer_Signup::get_sheets('all');
        $dates_per_template = array();
        foreach ($all as $sheet) {
            if (empty($sheet->is_template) && (int) ($sheet->template_id ?? 0) > 0) {
                $tid = (int) $sheet->template_id;
                $dates_per_template[$tid] = ($dates_per_template[$tid] ?? 0) + 1;
            }
        }

        $matches = array();
        foreach ($all as $sheet) {
            if ($status !== 'any' && (string) ($sheet->status ?? 'open') !== $status) {
                continue;
            }
            $day = substr((string) ($sheet->event_date ?? ''), 0, 10);
            if (!empty($sheet->is_template) || $day === '') {
                if ($when === 'past' || $ranged) {
                    continue;
                }
            } else {
                if (($when === 'upcoming' && $day < $today) || ($when === 'past' && $day >= $today)
                    || ($from !== '' && $day < $from) || ($to !== '' && $day > $to)) {
                    continue;
                }
            }
            if ($search !== '') {
                $haystack = strtolower((string) ($sheet->title ?? '') . ' ' . (string) ($sheet->event_location ?? ''));
                if (strpos($haystack, $search) === false) {
                    continue;
                }
            }
            $matches[] = $sheet;
        }
        usort($matches, static function ($a, $b) use ($when) {
            $order = (int) !empty($b->is_template) <=> (int) !empty($a->is_template);
            if ($order !== 0) {
                return $order;
            }
            $by_date = strcmp((string) ($a->event_date ?? ''), (string) ($b->event_date ?? ''));
            return $when === 'past' ? -$by_date : $by_date;
        });

        $limit = (int) ($args['limit'] ?? 50);
        $page = (int) ($args['page'] ?? 1);
        $slice = array_slice($matches, ($page - 1) * $limit, $limit);
        $activities = self::activities_by_sheet(array_map(static function ($s) { return (int) $s->id; }, $slice));
        $signups = self::signups_by_activity($activities ? array_merge(...array_values($activities)) : array());

        $sheets = array();
        foreach ($slice as $sheet) {
            $row = self::summary($sheet, $activities[(int) $sheet->id] ?? array(), $signups);
            if (!empty($sheet->is_template)) {
                $row['series']['dates'] = $dates_per_template[(int) $sheet->id] ?? 0;
            }
            $sheets[] = $row;
        }
        return array('sheets' => $sheets, 'total' => count($matches), 'page' => $page, 'when' => $when, 'today' => $today);
    }

    private static function sheet_detail($sheet) {
        self::checked((bool) $sheet);
        $acts = self::checked(Azure_Volunteer_Signup::get_activities((int) $sheet->id));
        $signups = self::signups_by_activity($acts);
        $people = self::can_see_people();
        $slots = array();
        foreach ($acts as $act) {
            $rows = $signups[(int) $act->id] ?? array();
            $taken = 0;
            foreach ($rows as $s) {
                $taken += Azure_Volunteer_Signup::party_size_of($s);
            }
            $slot = array(
                'id' => (int) $act->id,
                'name' => (string) $act->name,
                'description' => (string) ($act->description ?? ''),
                'slot_start' => (string) ($act->slot_start ?? '') ?: null,
                'slot_end' => (string) ($act->slot_end ?? '') ?: null,
                'time_label' => Azure_Volunteer_Signup::slot_time_label($sheet, $act),
            ) + Azure_Volunteer_Signup::activity_fill((int) ($act->spots_needed ?? 1), $taken) + array(
                'signups_count' => count($rows),
            );
            if ($people) {
                $slot['signups'] = array_map(array(__CLASS__, 'person'), $rows);
            }
            $slots[] = $slot;
        }
        $out = self::summary($sheet, $acts, $signups) + array(
            'description' => (string) ($sheet->description ?? ''),
            'slots' => $slots,
            'personal_details' => $people ? 'included' : 'hidden',
        );
        if (!$people) {
            $out['personal_details_note'] = 'Volunteer names and emails need the access_pta_tools capability and the "Volunteer sign-ups: names and emails" role access.';
        }
        if (!empty($sheet->is_template)) {
            $out['series']['dates'] = array();
            foreach (self::checked(Azure_Volunteer_Signup::instances_for_template((int) $sheet->id)) as $instance) {
                if ((string) ($instance->status ?? '') === 'trashed') {
                    continue;
                }
                $out['series']['dates'][] = array(
                    'sheet_id' => (int) $instance->id,
                    'event_id' => (int) ($instance->pta_event_id ?? 0),
                    'event_date' => (string) ($instance->event_date ?? '') ?: null,
                    'status' => (string) ($instance->status ?? 'open'),
                );
            }
        }
        return $out;
    }

    private static function export($sheet, $format) {
        $acts = Azure_Volunteer_Signup::get_activities((int) $sheet->id);
        $rows = Azure_Volunteer_Signup::export_rows($sheet, $acts, Azure_Volunteer_Signup::signups_for_activities($acts));
        $columns = array_shift($rows);
        $out = array(
            'id' => (int) $sheet->id, 'title' => (string) $sheet->title,
            'columns' => $columns, 'count' => count($rows),
            'filename' => (sanitize_title((string) $sheet->title) ?: 'signups') . '-signups.csv',
        );
        if ($format === 'csv') {
            $handle = fopen('php://temp', 'r+');
            foreach (array_merge(array($columns), $rows) as $row) {
                fputcsv($handle, array_map(array('Azure_Volunteer_Signup', 'csv_cell'), $row), ',', '"', '\\');
            }
            rewind($handle);
            $out['csv'] = stream_get_contents($handle);
            fclose($handle);
            return $out;
        }
        $out['rows'] = array_map(static function ($row) {
            return array_combine(self::EXPORT_KEYS, $row);
        }, $rows);
        return $out;
    }

    // ─── Writes ──────────────────────────────────────────────────────

    private static function create_sheet(array $args) {
        global $wpdb;
        $data = self::sheet_fields($args) + array('status' => 'open', 'pta_event_id' => 0, 'created_by' => get_current_user_id());
        if (!empty($args['event_id'])) {
            $event_id = self::event_id($args['event_id']);
            $data = self::adopt_event($data, $event_id, $data['event_location'] ?? '');
        }
        $slots = self::slots_input($args['slots'] ?? array(), $data['event_date'] ?? '', false);
        if (!array_key_exists('event_date', $data) || $data['event_date'] === null) {
            unset($data['event_date']);
        }
        self::checked($wpdb->insert(Azure_Database::get_table_name('volunteer_sheets'), $data) === 1 && $wpdb->insert_id);
        $sheet_id = (int) $wpdb->insert_id;
        foreach ($slots as $i => $slot) {
            self::insert_slot($sheet_id, $slot, $i);
        }
        return self::sheet_detail(Azure_Volunteer_Signup::get_sheet($sheet_id));
    }

    private static function update_sheet($sheet, array $args) {
        global $wpdb;
        $kind = self::kind($sheet);
        $data = self::sheet_fields($args);
        if (array_key_exists('event_date', $data) && ($kind !== 'single' || (int) ($sheet->pta_event_id ?? 0) > 0)) {
            throw new InvalidArgumentException('This sheet takes its date from its linked event or series. Change the event instead.');
        }
        $slots = isset($args['slots']) ? (array) $args['slots'] : array();
        if ($slots && $kind === 'series_template') {
            throw new InvalidArgumentException('Slots on a series template are copied onto every date and can delete signups there. Edit them in wp-admin, or edit one date\'s sheet.');
        }
        if (!$data && !$slots) {
            throw new InvalidArgumentException('Send at least one field or slot to change.');
        }
        $date = array_key_exists('event_date', $data) ? (string) $data['event_date'] : (string) ($sheet->event_date ?? '');
        $existing = array();
        foreach (self::checked(Azure_Volunteer_Signup::get_activities((int) $sheet->id, true)) as $act) {
            $existing[(int) $act->id] = $act;
        }
        $patches = self::slots_input($slots, $date, true);
        $taken = self::taken_by_activity(array_values($existing));
        foreach ($patches as $patch) {
            if (!isset($patch['id'])) {
                continue;
            }
            if (!isset($existing[$patch['id']])) {
                throw new InvalidArgumentException('Slot ' . $patch['id'] . ' is not on this sheet.');
            }
            if (isset($patch['spots_needed']) && $patch['spots_needed'] < ($taken[$patch['id']] ?? 0)) {
                throw new InvalidArgumentException('Slot ' . $patch['id'] . ' already has ' . $taken[$patch['id']] . ' spaces taken; spots_needed cannot be lower.');
            }
        }

        $sheets_t = Azure_Database::get_table_name('volunteer_sheets');
        if ($data) {
            self::checked($wpdb->update($sheets_t, $data, array('id' => (int) $sheet->id)));
        }
        $next = count($existing);
        foreach ($patches as $patch) {
            if (isset($patch['id'])) {
                $id = $patch['id'];
                unset($patch['id']);
                if ($patch) {
                    self::checked($wpdb->update(Azure_Database::get_table_name('volunteer_activities'), $patch, array('id' => $id)));
                }
            } else {
                self::insert_slot((int) $sheet->id, $patch, $next++);
            }
        }
        $result = array();
        if ($kind === 'series_template') {
            $shared = array_intersect_key($data, array_flip(self::SERIES_COLUMNS));
            $count = 0;
            foreach (self::checked(Azure_Volunteer_Signup::instances_for_template((int) $sheet->id, true)) as $instance) {
                if ($shared && (string) ($instance->status ?? '') !== 'trashed') {
                    self::checked($wpdb->update($sheets_t, $shared, array('id' => (int) $instance->id)));
                    $count++;
                }
            }
            $result['series_dates_updated'] = $count;
        }
        return self::sheet_detail(Azure_Volunteer_Signup::get_sheet((int) $sheet->id)) + $result;
    }

    private static function link_sheet($sheet, $event_id, $series) {
        global $wpdb;
        if (self::kind($sheet) !== 'single') {
            throw new InvalidArgumentException('Only single sheets can be linked. Series templates and their dates follow their Outlook series.');
        }
        $event_id = self::event_id($event_id);
        $current = (int) ($sheet->pta_event_id ?? 0);
        if ($current > 0 && $current !== $event_id) {
            throw new InvalidArgumentException('This sheet is linked to event ' . $current . '. Unlink it with vol_unlink_sheet first.');
        }
        $sheets_t = Azure_Database::get_table_name('volunteer_sheets');
        if (!$series) {
            if ($current === $event_id) {
                return self::sheet_detail($sheet) + array('note' => 'Already linked to that event.');
            }
            $data = self::adopt_event(array('pta_event_id' => $event_id), $event_id, (string) ($sheet->event_location ?? ''));
            self::checked($wpdb->update($sheets_t, $data, array('id' => (int) $sheet->id)) === 1);
            return self::sheet_detail(Azure_Volunteer_Signup::get_sheet((int) $sheet->id));
        }

        $acts = self::checked(Azure_Volunteer_Signup::get_activities((int) $sheet->id, true));
        $signups = count(self::checked(Azure_Volunteer_Signup::signups_for_activities($acts, true)));
        if ($signups > 0) {
            throw new InvalidArgumentException('This sheet has ' . $signups . ' signups. Series templates do not take signups, so create a new sheet for the series.');
        }
        $key = Azure_Volunteer_Signup::series_key_for_event($event_id);
        if ($key === '') {
            throw new InvalidArgumentException('That event is not part of a synced Outlook series.');
        }
        $taken = self::checked(Azure_Volunteer_Signup::get_templates_for_series_keys(array($key), true));
        if ($taken) {
            throw new InvalidArgumentException('Sheet ' . (int) $taken[0]->id . ' is already the template for that series.');
        }
        self::checked($wpdb->update($sheets_t, array(
            'is_template' => 1, 'template_id' => 0, 'series_key' => $key, 'pta_event_id' => 0, 'event_date' => null,
            'outlook_calendar_id' => (string) get_post_meta($event_id, '_outlook_calendar_id', true),
        ), array('id' => (int) $sheet->id)) === 1);
        $template = Azure_Volunteer_Signup::get_sheet((int) $sheet->id);
        self::checked(!empty($template->is_template));
        // A best-effort count would hide a failed date or copied slot.
        $events = self::checked(Azure_Volunteer_Signup::find_event_ids_for_series_key($key)) ?: array($event_id);
        foreach ($events as $date_id) {
            self::checked(Azure_Volunteer_Signup::ensure_instance_for_event($template, $date_id) > 0);
        }
        return self::sheet_detail($template) + array('series_dates_created' => count($events));
    }

    private static function unlink_sheet($sheet) {
        global $wpdb;
        if (self::kind($sheet) !== 'single') {
            throw new InvalidArgumentException('Series templates and their dates cannot be unlinked here; removing a series deletes its sheets and signups, which is done in wp-admin.');
        }
        $event_id = (int) ($sheet->pta_event_id ?? 0);
        if ($event_id <= 0) {
            throw new InvalidArgumentException('This sheet is not linked to an event.');
        }
        self::checked($wpdb->update(Azure_Database::get_table_name('volunteer_sheets'), array('pta_event_id' => 0), array('id' => (int) $sheet->id)) === 1);
        return self::sheet_detail(Azure_Volunteer_Signup::get_sheet((int) $sheet->id)) + array('unlinked_event_id' => $event_id);
    }

    private static function remove_slot($sheet, $slot_id) {
        global $wpdb;
        if (self::kind($sheet) === 'series_template') {
            throw new InvalidArgumentException('Slots on a series template are copied onto every date. Remove them in wp-admin, or from one date\'s sheet.');
        }
        $slot = null;
        foreach (self::checked(Azure_Volunteer_Signup::get_activities((int) $sheet->id, true)) as $act) {
            if ((int) $act->id === $slot_id) {
                $slot = $act;
            }
        }
        if (!$slot) {
            return new WP_Error('volunteer_not_found', 'That slot is not on this sheet.', array('status' => 404));
        }
        $expected = count(self::checked(Azure_Volunteer_Signup::signups_for_activities(array($slot), true)));
        $removed = $wpdb->delete(Azure_Database::get_table_name('volunteer_signups'), array('activity_id' => $slot_id));
        self::checked($removed === $expected);
        self::checked($wpdb->delete(Azure_Database::get_table_name('volunteer_activities'),
            array('id' => $slot_id, 'sheet_id' => (int) $sheet->id)) === 1);
        return self::sheet_detail($sheet) + array('removed_slot_id' => $slot_id, 'removed_signups' => $removed);
    }

    // ─── Helpers ─────────────────────────────────────────────────────

    private static function kind($sheet) {
        if (!empty($sheet->is_template)) {
            return 'series_template';
        }
        return (int) ($sheet->template_id ?? 0) > 0 ? 'series_date' : 'single';
    }

    private static function summary($sheet, array $acts, array $signups) {
        $fills = array();
        $rows = 0;
        foreach ($acts as $act) {
            $taken = 0;
            foreach ($signups[(int) $act->id] ?? array() as $s) {
                $taken += Azure_Volunteer_Signup::party_size_of($s);
                $rows++;
            }
            $fills[] = Azure_Volunteer_Signup::activity_fill((int) ($act->spots_needed ?? 1), $taken);
        }
        $kind = self::kind($sheet);
        return array(
            'id' => (int) $sheet->id,
            'title' => (string) ($sheet->title ?? ''),
            'kind' => $kind,
            'status' => (string) ($sheet->status ?? 'open'),
            'event_date' => (string) ($sheet->event_date ?? '') ?: null,
            'event_location' => (string) ($sheet->event_location ?? ''),
            'grade' => (string) ($sheet->grade ?? ''),
            'teacher' => (string) ($sheet->teacher ?? ''),
            'linked_event' => self::event_info((int) ($sheet->pta_event_id ?? 0)),
            'series' => $kind === 'single' ? null : array('template_id' => $kind === 'series_template' ? (int) $sheet->id : (int) $sheet->template_id),
            'slot_count' => count($acts),
        ) + Azure_Volunteer_Signup::sheet_fill_totals($fills) + array(
            'signups' => $rows,
            'allow_group' => Azure_Volunteer_Signup::sheet_allows_group($sheet),
            'allow_teen' => Azure_Volunteer_Signup::sheet_allows_teen($sheet),
            'edit_url' => Azure_Volunteer_Signup::sheet_admin_url($sheet),
        );
    }

    private static function person($signup) {
        $user = get_userdata((int) $signup->user_id);
        $teen = $user && in_array('teen_volunteer', (array) ($user->roles ?? array()), true);
        return array(
            'user_id' => (int) $signup->user_id,
            'name' => $user ? (string) $user->display_name : '',
            'email' => $user ? (string) $user->user_email : '',
            'party_size' => Azure_Volunteer_Signup::party_size_of($signup),
            'signed_up_at' => (string) ($signup->signed_up_at ?? ''),
            'teen' => $teen,
        );
    }

    private static function event_info($event_id) {
        if ($event_id <= 0) {
            return null;
        }
        $post = get_post($event_id);
        if (!$post || ($post->post_status ?? '') === 'trash') {
            return array('id' => $event_id, 'missing' => true);
        }
        if (($post->post_status ?? '') === 'private' && !current_user_can('read_private_posts')) {
            return array('id' => $event_id);
        }
        return array(
            'id' => $event_id,
            'title' => (string) get_the_title($event_id),
            'start' => (string) get_post_meta($event_id, '_EventStartDate', true) ?: null,
            'url' => (string) get_permalink($event_id),
        );
    }

    /** @return array<int,object[]> sheet id => activities */
    private static function activities_by_sheet(array $sheet_ids) {
        global $wpdb;
        $ids = array_values(array_filter(array_map('intval', $sheet_ids)));
        if (!$ids) {
            return array();
        }
        $t = Azure_Database::get_table_name('volunteer_activities');
        $out = array();
        foreach ((array) $wpdb->get_results("SELECT * FROM {$t} WHERE sheet_id IN (" . implode(',', $ids) . ') ORDER BY sort_order ASC, id ASC') as $row) {
            $out[(int) $row->sheet_id][] = $row;
        }
        return $out;
    }

    /** @return array<int,object[]> activity id => signups */
    private static function signups_by_activity(array $activities, $lock = false) {
        $out = array();
        foreach (self::checked(Azure_Volunteer_Signup::signups_for_activities($activities, $lock)) as $row) {
            $out[(int) $row->activity_id][] = $row;
        }
        return $out;
    }

    private static function taken_by_activity(array $activities) {
        $taken = array();
        foreach (self::signups_by_activity($activities, true) as $activity_id => $rows) {
            foreach ($rows as $row) {
                $taken[$activity_id] = ($taken[$activity_id] ?? 0) + Azure_Volunteer_Signup::party_size_of($row);
            }
        }
        return $taken;
    }

    /** Sanitized sheet columns for the fields present in $args. */
    private static function sheet_fields(array $args) {
        $data = array();
        if (array_key_exists('title', $args)) {
            $data['title'] = sanitize_text_field($args['title']);
            if ($data['title'] === '') {
                throw new InvalidArgumentException('The title cannot be blank.');
            }
        }
        if (array_key_exists('description', $args)) {
            $data['description'] = sanitize_textarea_field($args['description']);
        }
        if (array_key_exists('event_location', $args)) {
            $data['event_location'] = sanitize_text_field($args['event_location']);
        }
        if (array_key_exists('event_date', $args)) {
            $data['event_date'] = self::event_date($args['event_date']);
        }
        if (isset($args['status'])) {
            $data['status'] = $args['status'];
        }
        foreach (array('allow_group', 'allow_teen') as $flag) {
            if (array_key_exists($flag, $args)) {
                $data[$flag] = $args[$flag] ? 1 : 0;
            }
        }
        $fields_module = class_exists('Azure_Product_Fields_Module');
        if (array_key_exists('grade', $args)) {
            $data['grade'] = Azure_Volunteer_Signup::sanitize_audience_value($args['grade'], $fields_module ? Azure_Product_Fields_Module::get_grade_options() : array(), 50);
        }
        if (array_key_exists('teacher', $args)) {
            $data['teacher'] = Azure_Volunteer_Signup::sanitize_audience_value($args['teacher'], $fields_module ? Azure_Product_Fields_Module::get_teacher_options() : array(), 191);
        }
        return $data;
    }

    /** Validated slot rows; $partial allows omitted fields on slots with an id. */
    private static function slots_input(array $slots, $sheet_date, $partial) {
        $out = array();
        foreach (array_values($slots) as $i => $slot) {
            $n = $i + 1;
            if (!is_array($slot) || ($slot !== array() && array_keys($slot) === range(0, count($slot) - 1))) {
                throw new InvalidArgumentException("Slot {$n} must be an object.");
            }
            $unknown = array_diff(array_keys($slot), self::SLOT_KEYS);
            if ($unknown) {
                throw new InvalidArgumentException("Slot {$n} has unknown fields: " . implode(', ', $unknown) . '.');
            }
            $row = array();
            $existing = $partial && isset($slot['id']);
            if (isset($slot['id'])) {
                if (!$partial || !is_int($slot['id']) || $slot['id'] < 1) {
                    throw new InvalidArgumentException("Slot {$n}: id is only for changing an existing slot with vol_update_sheet.");
                }
                $row['id'] = $slot['id'];
            }
            if (array_key_exists('name', $slot) || !$existing) {
                $row['name'] = sanitize_text_field(is_string($slot['name'] ?? null) ? $slot['name'] : '');
                if ($row['name'] === '') {
                    throw new InvalidArgumentException("Slot {$n} needs a name.");
                }
            }
            if (array_key_exists('description', $slot)) {
                if (!is_string($slot['description'])) {
                    throw new InvalidArgumentException("Slot {$n}: description must be text.");
                }
                $row['description'] = sanitize_textarea_field($slot['description']);
            }
            if (array_key_exists('spots_needed', $slot) || !$existing) {
                $spots = $slot['spots_needed'] ?? 1;
                if (!is_int($spots) || $spots < 1 || $spots > self::MAX_SPOTS) {
                    throw new InvalidArgumentException("Slot {$n}: spots_needed must be a whole number from 1 to " . self::MAX_SPOTS . '.');
                }
                $row['spots_needed'] = $spots;
            }
            foreach (array('slot_start', 'slot_end') as $key) {
                if (!array_key_exists($key, $slot)) {
                    continue;
                }
                $raw = is_string($slot[$key]) ? trim($slot[$key]) : null;
                $value = $raw === null ? '' : Azure_Volunteer_Signup::normalize_slot_datetime($raw, $sheet_date);
                if ($raw === null || ($raw !== '' && $value === '')) {
                    throw new InvalidArgumentException("Slot {$n}: {$key} must be a time like 15:30 (the sheet needs a date) or a date and time like 2026-09-14 15:30.");
                }
                $row[$key] = $value !== '' ? $value : null;
            }
            $out[] = $row;
        }
        return $out;
    }

    private static function insert_slot($sheet_id, array $slot, $order) {
        global $wpdb;
        unset($slot['id']);
        self::checked($wpdb->insert(Azure_Database::get_table_name('volunteer_activities'), $slot + array(
            'sheet_id' => (int) $sheet_id, 'description' => '', 'sort_order' => (int) $order,
        )) === 1);
    }

    /** Linked sheets take the event's date, and its venue when they have none. */
    private static function adopt_event(array $data, $event_id, $location) {
        $fields = Azure_Volunteer_Signup::event_sheet_fields($event_id);
        $data['pta_event_id'] = $event_id;
        if ($fields && $fields['event_date'] !== '') {
            $data['event_date'] = $fields['event_date'];
        }
        if ($fields && trim((string) $location) === '' && $fields['event_location'] !== '') {
            $data['event_location'] = $fields['event_location'];
        }
        return $data;
    }

    private static function event_id($event_id) {
        $event_id = (int) $event_id;
        $post = $event_id > 0 ? get_post($event_id) : null;
        if (!$post || get_post_type($event_id) !== 'pta_event' || ($post->post_status ?? '') === 'trash') {
            throw new InvalidArgumentException('No calendar event with that id.');
        }
        return $event_id;
    }

    private static function event_date($value) {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::\d{2})?)?$/D', $value, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) ($m[4] ?? 0) < 24 && (int) ($m[5] ?? 0) < 60) {
            return sprintf('%s-%s-%s %s:%s:00', $m[1], $m[2], $m[3], $m[4] ?? '00', $m[5] ?? '00');
        }
        throw new InvalidArgumentException('event_date must look like 2026-09-14 or 2026-09-14 15:30.');
    }

    private static function day($value, $key) {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException("{$key} must be a date like 2026-09-14.");
        }
        return $value;
    }

    /** Signup counts are baked into cached [up-next] HTML. */
    private static function touch() {
        if (class_exists('Azure_Upcoming_Module')) {
            Azure_Upcoming_Module::invalidate_cache();
        }
    }
}
