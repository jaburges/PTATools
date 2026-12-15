<?php
/**
 * MCP tools for Calendar → Series (recurring series written to a mapped
 * mailbox calendar).
 *
 *   cal_list_calendars   mapped calendars, and whether MCP may write to each
 *   cal_list_series      series, optionally for one calendar
 *   cal_get_series       one series with its dates and Outlook-side changes
 *   cal_preview_series   dates a create/edit would produce, suggested
 *                        exclusions, overlaps and what an edit would remove;
 *                        never writes
 *   cal_create_series    create (optionally with a volunteer sheet)
 *   cal_update_series    edit; asks for confirm=true with a preview when the
 *                        edit would remove sign-ups or Outlook changes
 *   cal_delete_series    destructive, confirm=true (preview without it)
 *
 * MCP control off means read-only, by design: list, get and preview work on
 * every mapped calendar whatever its "Allow MCP control" switch says, and
 * report mcp_control so the assistant can explain. Create, update and delete
 * are refused server-side (guard_calendar) unless the switch is on. The
 * switch is set per calendar on Calendar → Sync by administrators and is off
 * by default. Access needs the pta_manage_calendar_series capability (Event
 * Manager role) or manage_options, plus the calendar_series /
 * calendar_series_edit role-grid groups, which no role gets by default.
 *
 * All writes go through the one Microsoft sign-in an administrator connected
 * on the Series tab (or the app-only token in app mode). Callers never need
 * their own Exchange access, and no tool returns token material.
 */
if (!defined('ABSPATH')) { exit; }

final class Azure_AI_Connectors_Series_Tools {

    const READ_GROUP = 'calendar_series';
    const EDIT_GROUP = 'calendar_series_edit';

    /** @var Azure_Calendar_Series_Manager|null Injected by tests. */
    private static $manager = null;

    public static function calendar_enabled() {
        return class_exists('Azure_Settings') && Azure_Settings::is_module_enabled('calendar');
    }

    /**
     * Calendar and series classes are loaded only in wp-admin; MCP requests
     * arrive over REST, so load what the tools need.
     */
    public static function load_dependencies() {
        $dir = __DIR__ . '/';
        foreach (array(
            'class-calendar-connections.php', 'class-calendar-auth.php', 'class-calendar-graph-api.php',
            'class-calendar-mapping-manager.php', 'class-calendar-sync-engine.php', 'class-token-crypto.php',
            'class-calendar-series-auth.php', 'class-calendar-series-graph.php', 'class-calendar-series-manager.php',
            'class-calendar-series-roles.php', 'class-calendar-district-feed.php', 'class-volunteer-signup.php',
        ) as $file) {
            require_once $dir . $file;
        }
    }

    public static function register() {
        self::load_dependencies();
        $policy = Azure_AI_Connectors_Policy::class;
        $caps = array(Azure_Calendar_Series_Roles::CAP, 'manage_options');
        $id = array('id' => array('type' => 'integer', 'minimum' => 1, 'description' => 'Series id from cal_list_series.'));
        $dates = array('type' => 'array', 'maxItems' => 400, 'items' => array('type' => 'string'));
        $fields = array(
            'title'          => array('type' => 'string', 'maxLength' => 255),
            'description'    => array('type' => 'string', 'maxLength' => 5000),
            'category'       => array('type' => 'string', 'maxLength' => 255, 'description' => 'Event category name. Empty uses the calendar mapping\'s category.'),
            'location'       => array('type' => 'string', 'maxLength' => 255),
            'timezone'       => array('type' => 'string', 'enum' => array_keys(Azure_Calendar_Series_Manager::timezones()), 'description' => 'Default America/Los_Angeles.'),
            'pattern_type'   => array('type' => 'string', 'enum' => Azure_Calendar_Series_Manager::PATTERNS, 'description' => 'weekly, absoluteMonthly (day of month) or relativeMonthly (nth weekday).'),
            'interval'       => array('type' => 'integer', 'minimum' => 1, 'maximum' => 52, 'description' => 'Every N weeks (weekly, max 52) or months (max 12).'),
            'days_of_week'   => array('type' => 'array', 'maxItems' => 7, 'items' => array('type' => 'string'), 'description' => 'sunday..saturday. Weekly: one or more. relativeMonthly: exactly one.'),
            'day_of_month'   => array('type' => 'integer', 'minimum' => 1, 'maximum' => 28),
            'week_index'     => array('type' => 'string', 'enum' => Azure_Calendar_Series_Manager::WEEK_INDEXES),
            'start_date'     => array('type' => 'string', 'maxLength' => 10, 'description' => 'YYYY-MM-DD.'),
            'end_date'       => array('type' => 'string', 'maxLength' => 10, 'description' => 'YYYY-MM-DD, at most two years after the start.'),
            'start_time'     => array('type' => 'string', 'maxLength' => 5, 'description' => 'HH:MM, 24-hour.'),
            'end_time'       => array('type' => 'string', 'maxLength' => 5, 'description' => 'HH:MM, after start_time.'),
            'excluded_dates' => $dates + array('description' => 'YYYY-MM-DD dates to leave out (no-school days, holidays). Replaces the list on update.'),
        );
        $mapping = array('mapping_id' => array('type' => 'integer', 'minimum' => 1, 'description' => 'Calendar from cal_list_calendars.'));
        $add_excluded = array('add_excluded_dates' => $dates + array('description' => 'Dates to add to the existing excluded dates.'));

        $tools = array(
            'cal_list_calendars' => array('List mapped calendars',
                'Every calendar mapped in the Calendar module (mailbox, category, number of series) and whether AI assistants may create or change series on it (mcp_control). Read-only; lists calendars with MCP control off too.',
                $policy::KIND_READ, self::READ_GROUP, array(), array()),
            'cal_list_series' => array('List recurring series',
                'Recurring series the site manages, with their calendar, pattern, dates, times, excluded-date count and any changes made in Outlook. Read-only; works on calendars with MCP control off.',
                $policy::KIND_READ, self::READ_GROUP, $mapping, array()),
            'cal_get_series' => array('Get a recurring series',
                'One series with every date it produces, its excluded dates, Outlook-side changes and linked volunteer series templates (counts only). Read-only; works on calendars with MCP control off.',
                $policy::KIND_READ, self::READ_GROUP, $id, array('id')),
            'cal_preview_series' => array('Preview a recurring series',
                'Dry run: the dates a new series (send mapping_id and the fields) or an edit (send id and the changed fields) would produce, suggested exclusions labelled by source (calendar: clashing or all-day events already on the mapped calendars; federal_holidays; district: the school district calendar feed if an admin set one), and for an edit the dates and sign-ups it would remove. Writes nothing and works on calendars with MCP control off. Use it to propose excluded dates to the user before creating or updating.',
                $policy::KIND_READ, self::READ_GROUP, array('id' => array('type' => 'integer', 'minimum' => 1, 'description' => 'Series to preview an edit of. Omit for a new series.')) + $mapping + $fields + $add_excluded + array(
                    'exclusion_sources' => array('type' => 'array', 'maxItems' => 3, 'items' => array('type' => 'string'), 'description' => 'Which skip-date sources to include: calendar, federal_holidays, district. Default: all available.'),
                ), array()),
            'cal_create_series' => array('Create a recurring series',
                'Create a series in a mapped calendar\'s mailbox (an organizer-owned event, no invitation) and add its dates to the website calendar. Run cal_preview_series first and agree the excluded dates with the user. Refused unless the calendar has "Allow MCP control" on. Optionally create a volunteer sheet for every date, or link an existing sheet, with volunteer_sheet.',
                $policy::KIND_CREATE, self::EDIT_GROUP, $mapping + $fields + array(
                    'volunteer_sheet' => array('type' => 'object', 'description' => '{"sheet_id": 12} links an existing sheet as the template for every date; {"title": "...", "slots": [{"name": "...", "spots_needed": 2}]} creates one. Needs the volunteer create/edit access.'),
                ), array('mapping_id', 'title', 'pattern_type', 'start_date', 'end_date', 'start_time', 'end_time')),
            'cal_update_series' => array('Update a recurring series',
                'Change only the fields you send. If the edit would remove dates that have volunteer sign-ups, or discard single-date changes made in Outlook, nothing is changed and a preview of what would be lost comes back; show it to the user and call again with confirm=true only after they agree. Refused unless the calendar has "Allow MCP control" on.',
                $policy::KIND_UPDATE, self::EDIT_GROUP, $id + $fields + $add_excluded + array(
                    'restore_outlook_deleted' => array('type' => 'boolean', 'description' => 'Bring back dates deleted in Outlook if the schedule is rebuilt.'),
                    'confirm' => array('type' => 'boolean', 'description' => 'Only after the user agreed to the losses in the preview.'),
                ), array('id')),
            'cal_delete_series' => array('Delete a recurring series',
                'Delete the series from the mailbox calendar and its dates from the website. Volunteer sheets on those dates and their sign-ups are deleted; series templates are kept. Without confirm=true it returns what would be lost. Refused unless the calendar has "Allow MCP control" on.',
                $policy::KIND_DESTRUCTIVE, self::EDIT_GROUP, $id, array('id')),
        );

        foreach ($tools as $name => list($title, $description, $kind, $access, $props, $required)) {
            $def = array(
                'group' => 'calendar', 'access' => $access, 'kind' => $kind,
                'title' => $title, 'description' => $description,
                'permission' => $caps,
                'available' => array(__CLASS__, 'calendar_enabled'),
                'input_schema' => array('type' => 'object', 'properties' => $props, 'required' => $required, 'additionalProperties' => false),
                'callback' => static function (array $args, array $context = array()) use ($name) {
                    try {
                        return self::run($name, $args, $context);
                    } catch (InvalidArgumentException $e) {
                        return new WP_Error('series_invalid', $e->getMessage(), array('status' => 400));
                    }
                },
            );
            if ($name === 'cal_delete_series') {
                $def['confirm_preview'] = static function (array $args) {
                    return self::delete_preview((int) ($args['id'] ?? 0));
                };
            }
            Azure_AI_Connectors_Registry::register($name, $def);
        }
    }

    private static function manager() {
        return self::$manager ?: new Azure_Calendar_Series_Manager();
    }

    private static function run($name, array $args, array $context) {
        if (!self::calendar_enabled()) {
            return new WP_Error('pta_ai_unavailable', 'The Calendar module is off.', array('status' => 403));
        }
        switch ($name) {
            case 'cal_list_calendars':
                return self::list_calendars();
            case 'cal_list_series':
                return self::list_series((int) ($args['mapping_id'] ?? 0));
            case 'cal_preview_series':
                return self::preview($args);
            case 'cal_create_series':
                return self::create($args, $context);
        }
        $series = Azure_Calendar_Series_Manager::get((int) ($args['id'] ?? 0));
        if (!$series) {
            return new WP_Error('series_not_found', 'No series with that id.', array('status' => 404));
        }
        switch ($name) {
            case 'cal_get_series':
                return self::detail($series);
            case 'cal_update_series':
                return self::update($series, $args);
            case 'cal_delete_series':
                return self::delete($series);
        }
        return new WP_Error('pta_ai_unknown_tool', 'Unknown calendar series tool.');
    }

    // ─── Reads ───────────────────────────────────────────────────────

    private static function list_calendars() {
        $counts = array();
        foreach (Azure_Calendar_Series_Manager::all() as $s) {
            $counts[$s['mapping_id']] = ($counts[$s['mapping_id']] ?? 0) + 1;
        }
        $out = array();
        foreach ((array) (new Azure_Calendar_Mapping_Manager())->get_all_mappings() as $m) {
            $out[] = array(
                'mapping_id'   => (int) $m->id,
                'name'         => Azure_Calendar_Mapping_Manager::mapping_label($m),
                'mailbox'      => Azure_Calendar_Connections::mailbox_for_mapping($m),
                'category'     => (string) ($m->category_name ?? ''),
                'series_count' => $counts[(int) $m->id] ?? 0,
                'mcp_control'  => Azure_Calendar_Mapping_Manager::mcp_allowed((int) $m->id),
            );
        }
        return array('calendars' => $out, 'note' => 'mcp_control=false means series on that calendar can be read and previewed but not created or changed through AI tools; an administrator turns it on under Calendar → Sync.');
    }

    private static function list_series($mapping_id) {
        $out = array();
        foreach (Azure_Calendar_Series_Manager::all() as $s) {
            if ($mapping_id && $s['mapping_id'] !== $mapping_id) {
                continue;
            }
            $out[] = self::summary($s);
        }
        return array('series' => $out, 'total' => count($out));
    }

    private static function summary(array $s) {
        $dates = array_values(array_diff(Azure_Calendar_Series_Manager::expand_dates($s), $s['excluded_dates']));
        return array(
            'id'              => $s['id'],
            'title'           => $s['title'],
            'mapping_id'      => $s['mapping_id'],
            'calendar'        => self::calendar_name($s['mapping_id']),
            'mailbox'         => $s['mailbox_email'],
            'category'        => $s['category_name'],
            'location'        => $s['location'],
            'pattern'         => Azure_Calendar_Series_Manager::describe_pattern($s),
            'start_date'      => $s['start_date'],
            'end_date'        => $s['end_date'],
            'start_time'      => $s['start_time'],
            'end_time'        => $s['end_time'],
            'timezone'        => $s['timezone'],
            'dates_count'     => count($dates),
            'excluded_count'  => count($s['excluded_dates']),
            'status'          => $s['status'],
            'outlook_changes' => Azure_Calendar_Series_Manager::describe_state((array) $s['outlook_state']),
            'mcp_control'     => Azure_Calendar_Mapping_Manager::mcp_allowed($s['mapping_id']),
        );
    }

    private static function detail(array $s) {
        $out = self::summary($s) + array(
            'description'    => $s['description'],
            'pattern_type'   => $s['pattern_type'],
            'interval'       => $s['pattern_interval'],
            'days_of_week'   => $s['days_of_week'],
            'day_of_month'   => $s['day_of_month'] ?: null,
            'week_index'     => $s['week_index'] ?: null,
            'excluded_dates' => $s['excluded_dates'],
            'dates'          => array_values(array_diff(Azure_Calendar_Series_Manager::expand_dates($s), $s['excluded_dates'], (array) ($s['outlook_state']['deleted_dates'] ?? array()))),
            'outlook_state'  => array(
                'exceptions'    => array_values((array) ($s['outlook_state']['exceptions'] ?? array())),
                'deleted_dates' => array_values((array) ($s['outlook_state']['deleted_dates'] ?? array())),
                'drift'         => (array) ($s['outlook_state']['drift'] ?? array()),
            ),
            'volunteer_templates' => array(),
        );
        if ($s['series_master_id'] !== '') {
            $key = Azure_Volunteer_Signup::build_series_key($s['outlook_calendar_id'], $s['series_master_id'], '');
            foreach (Azure_Volunteer_Signup::get_templates_for_series_keys(array($key)) as $template) {
                if ((string) ($template->series_key ?? '') !== $key) {
                    continue;
                }
                $out['volunteer_templates'][] = array('sheet_id' => (int) $template->id, 'title' => (string) $template->title);
            }
        }
        return $out;
    }

    private static function preview(array $args) {
        $id = (int) ($args['id'] ?? 0);
        $input = self::series_input($args);
        if ($id) {
            $series = Azure_Calendar_Series_Manager::get($id);
            if (!$series) {
                return new WP_Error('series_not_found', 'No series with that id.', array('status' => 404));
            }
            unset($input['mapping_id']);
            $input = self::merge_excluded($input, $args, $series['excluded_dates']);
        } else {
            if (empty($input['mapping_id'])) {
                throw new InvalidArgumentException('Send mapping_id (from cal_list_calendars) to preview a new series, or id to preview an edit.');
            }
            $input = self::merge_excluded($input, $args, array());
        }
        $sources = isset($args['exclusion_sources']) ? Azure_Calendar_Series_Manager::exclusion_sources($args['exclusion_sources']) : null;
        if ($sources === array()) {
            throw new InvalidArgumentException('exclusion_sources can contain calendar, federal_holidays and district.');
        }
        return self::manager()->preview($input, $id, $sources) + array('written' => false);
    }

    // ─── Writes ──────────────────────────────────────────────────────

    private static function create(array $args, array $context) {
        $input = self::series_input($args);
        $input = self::merge_excluded($input, $args, array());
        $blocked = self::guard_calendar((int) $input['mapping_id']);
        if ($blocked) {
            return $blocked;
        }
        $volunteer = isset($args['volunteer_sheet']) ? (array) $args['volunteer_sheet'] : null;
        if ($volunteer !== null) {
            $denied = self::check_volunteer($volunteer, $context);
            if ($denied) {
                return $denied;
            }
        }
        $result = self::manager()->create($input);
        if (is_wp_error($result)) {
            return self::write_error($result);
        }
        $series = Azure_Calendar_Series_Manager::get($result['id']);
        $out = array('series' => self::detail($series), 'notices' => $result['notices']);
        if ($volunteer !== null) {
            $out['volunteer_sheet'] = self::attach_volunteer($volunteer, $series, $context);
        }
        self::touch();
        return $out;
    }

    private static function update(array $series, array $args) {
        $blocked = self::guard_calendar($series['mapping_id']);
        if ($blocked) {
            return $blocked;
        }
        $changes = self::series_input($args);
        unset($changes['mapping_id']);
        $changes = self::merge_excluded($changes, $args, $series['excluded_dates']);
        if (empty($changes)) {
            throw new InvalidArgumentException('Send at least one field to change.');
        }
        $input = array_merge(Azure_Calendar_Series_Manager::as_input($series), $changes);
        $confirm = array();
        if (($args['confirm'] ?? null) === true) {
            $confirm['discard_exceptions'] = true;
            $confirm['remove_signups'] = true;
        }
        if (!empty($args['restore_outlook_deleted'])) {
            $confirm['restore_outlook_deleted'] = true;
        }
        $manager = self::manager();
        $result = $manager->update($series['id'], $input, $confirm);
        if (is_wp_error($result)) {
            if (strpos($result->get_error_code(), 'confirm_') === 0) {
                return new WP_Error(
                    'confirm_required',
                    'Not done: ' . $result->get_error_message() . ' Show the user the preview of what would be lost and call again with confirm=true only after they agree.',
                    array('status' => 409, 'preview' => $manager->preview($changes, $series['id']))
                );
            }
            return self::write_error($result);
        }
        self::touch();
        return array('series' => self::detail(Azure_Calendar_Series_Manager::get($series['id'])), 'notices' => $result['notices']);
    }

    private static function delete(array $series) {
        $blocked = self::guard_calendar($series['mapping_id']);
        if ($blocked) {
            return $blocked;
        }
        $result = self::manager()->delete($series['id'], array('remove_signups' => true));
        if (is_wp_error($result)) {
            return self::write_error($result);
        }
        self::touch();
        return array('deleted' => true, 'series_id' => $series['id'], 'website_events_trashed' => (int) $result['removed_posts']);
    }

    /**
     * Shown instead of deleting when confirm=true is missing.
     */
    public static function delete_preview($id) {
        $series = Azure_Calendar_Series_Manager::get($id);
        if (!$series) {
            return array('error' => 'No series with that id.');
        }
        $preview = self::manager()->delete_preview($id);
        if (is_wp_error($preview)) {
            return array('error' => $preview->get_error_message());
        }
        $preview['mcp_control'] = Azure_Calendar_Mapping_Manager::mcp_allowed($series['mapping_id']);
        return $preview;
    }

    // ─── Helpers ─────────────────────────────────────────────────────

    /**
     * WP_Error when AI tools may not write to this calendar, else null.
     * Called by every write tool (create, update, delete) and never by the
     * read tools: with the switch off a calendar stays readable and
     * previewable, but nothing on it can be created, changed or deleted.
     */
    public static function guard_calendar($mapping_id) {
        $mapping = (new Azure_Calendar_Mapping_Manager())->get_mapping_by_id((int) $mapping_id);
        if (!$mapping) {
            return new WP_Error('series_no_calendar', 'No mapped calendar with that mapping_id. Use cal_list_calendars.', array('status' => 404));
        }
        if (!Azure_Calendar_Mapping_Manager::mcp_allowed((int) $mapping_id)) {
            return new WP_Error(
                'mcp_control_off',
                sprintf('AI tools may not create or change series on "%s": its "Allow MCP control" switch is off. An administrator can turn it on under Calendar → Sync, or the change can be made on the Series tab.', Azure_Calendar_Mapping_Manager::mapping_label($mapping)),
                array('status' => 403)
            );
        }
        return null;
    }

    private static function calendar_name($mapping_id) {
        $mapping = (new Azure_Calendar_Mapping_Manager())->get_mapping_by_id((int) $mapping_id);
        return $mapping ? Azure_Calendar_Mapping_Manager::mapping_label($mapping) : '';
    }

    /**
     * Tool arguments → series manager input (only keys that were sent).
     */
    private static function series_input(array $args) {
        $map = array(
            'title' => 'title', 'description' => 'description', 'mapping_id' => 'mapping_id', 'category' => 'category_name',
            'location' => 'location', 'timezone' => 'timezone', 'pattern_type' => 'pattern_type', 'interval' => 'pattern_interval',
            'days_of_week' => 'days_of_week', 'day_of_month' => 'day_of_month', 'week_index' => 'week_index',
            'start_date' => 'start_date', 'end_date' => 'end_date', 'start_time' => 'start_time', 'end_time' => 'end_time',
            'excluded_dates' => 'excluded_dates',
        );
        $out = array();
        foreach ($map as $arg => $key) {
            if (array_key_exists($arg, $args)) {
                $out[$key] = $args[$arg];
            }
        }
        return $out;
    }

    private static function merge_excluded(array $input, array $args, array $current) {
        if (!empty($args['add_excluded_dates'])) {
            $base = array_key_exists('excluded_dates', $input) ? (array) $input['excluded_dates'] : $current;
            $input['excluded_dates'] = array_values(array_unique(array_merge($base, (array) $args['add_excluded_dates'])));
        }
        return $input;
    }

    private static function write_error(WP_Error $error) {
        $status = array(
            'invalid_series' => 400, 'not_found' => 404, 'busy' => 409, 'graph_permission' => 403,
            'delegated_not_connected' => 503, 'delegated_reconnect' => 503, 'deleted_in_outlook' => 409,
            'no_mapping' => 404, 'graph_not_found' => 404,
        );
        $code = $error->get_error_code();
        return new WP_Error($code, $error->get_error_message(), array('status' => $status[$code] ?? 502));
    }

    /**
     * Same checks as calling the volunteer tools directly, before anything
     * is written.
     */
    private static function check_volunteer(array $volunteer, array $context) {
        if (!class_exists('Azure_AI_Connectors_Volunteer_Tools') || !Azure_AI_Connectors_Access::volunteer_enabled()) {
            return new WP_Error('pta_ai_unavailable', 'The Volunteer Sign up module is off, so volunteer_sheet cannot be used.', array('status' => 403));
        }
        $needed = isset($volunteer['sheet_id']) ? array('vol_link_sheet') : array('vol_create_sheet', 'vol_link_sheet');
        if (!isset($volunteer['sheet_id']) && trim((string) ($volunteer['title'] ?? '')) === '' && empty($volunteer['slots'])) {
            throw new InvalidArgumentException('volunteer_sheet needs sheet_id, or a title and/or slots for a new sheet.');
        }
        foreach ($needed as $tool_name) {
            $tool = Azure_AI_Connectors_Registry::get($tool_name);
            $ok = $tool ? Azure_AI_Connectors_Policy::check($tool, (array) ($context['scopes'] ?? array())) : new WP_Error('pta_ai_unavailable', 'Volunteer tools are not available.');
            if (is_wp_error($ok)) {
                return new WP_Error('volunteer_forbidden', 'Not done: your account cannot use ' . $tool_name . ', which volunteer_sheet needs. Create the series without volunteer_sheet, or ask an administrator for volunteer access.', array('status' => 403));
            }
        }
        return null;
    }

    /**
     * Make a volunteer sheet the template for every date of the new series,
     * through the volunteer tools' own create and link code.
     */
    private static function attach_volunteer(array $volunteer, array $series, array $context) {
        $posts = Azure_Calendar_Series_Manager::post_ids_for_series($series);
        usort($posts, function ($a, $b) {
            return strcmp((string) get_post_meta($a, '_EventStartDate', true), (string) get_post_meta($b, '_EventStartDate', true));
        });
        if (empty($posts)) {
            return array('error' => 'The series has no website dates yet, so no sheet was linked. Link one later with vol_link_sheet (series=true).');
        }
        $sheet_id = (int) ($volunteer['sheet_id'] ?? 0);
        $created = false;
        if (!$sheet_id) {
            $made = self::call_tool('vol_create_sheet', array_filter(array(
                'title' => trim((string) ($volunteer['title'] ?? '')) !== '' ? (string) $volunteer['title'] : $series['title'],
                'slots' => isset($volunteer['slots']) ? (array) $volunteer['slots'] : null,
            ), function ($v) { return $v !== null; }), $context);
            if (is_wp_error($made)) {
                return array('error' => 'The series was created, but the volunteer sheet was not: ' . $made->get_error_message());
            }
            $sheet_id = (int) ($made['id'] ?? $made['sheet']['id'] ?? 0);
            $created = true;
        }
        $linked = self::call_tool('vol_link_sheet', array('id' => $sheet_id, 'event_id' => (int) $posts[0], 'series' => true), $context);
        if (is_wp_error($linked)) {
            return array('sheet_id' => $sheet_id, 'created' => $created, 'error' => 'The sheet could not be linked to the series: ' . $linked->get_error_message());
        }
        return array('sheet_id' => $sheet_id, 'created' => $created, 'linked' => true, 'dates' => count($posts));
    }

    private static function call_tool($name, array $args, array $context) {
        $tool = Azure_AI_Connectors_Registry::get($name);
        if (!$tool) {
            return new WP_Error('pta_ai_unavailable', $name . ' is not available.');
        }
        $valid = Azure_AI_Connectors_Registry::validate_args($tool['input_schema'], $args);
        if (is_wp_error($valid)) {
            return $valid;
        }
        return call_user_func($tool['callback'], $valid, $context);
    }

    private static function touch() {
        if (class_exists('Azure_Upcoming_Module')) {
            Azure_Upcoming_Module::invalidate_cache();
        }
    }
}
