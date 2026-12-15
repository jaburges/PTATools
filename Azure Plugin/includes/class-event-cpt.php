<?php
/**
 * PTA Event CPT
 *
 * Native Custom Post Types for events, venues, and organizers, plus the
 * matching taxonomy. This is PTA Tools' canonical event store, replacing
 * the legacy The Events Calendar (TEC) integration retired in v3.97. See
 * docs/tec-retirement-audit-2026-05-22.md for the migration audit.
 *
 * The `pta_calendar_owner` flag chooses the Outlook sync write target.
 * Sites that never saved it default to `pta` unless The Events Calendar
 * is still active, in which case they stay on `tec` until an admin
 * picks PTA Tools or a dual-write migration. Recognized values:
 *   - `pta`   -> registers pta_event/pta_venue/pta_organizer only (default
 *                when TEC is not installed)
 *   - `both`  -> dual-write Outlook events to pta_event and tribe_events
 *                while a site migrates
 *   - `tec`   -> stay on TEC: do not register pta_event; Outlook sync
 *                writes tribe_events. Offered when TEC is active.
 *
 * Meta key compatibility:
 *   pta_event deliberately reuses TEC's meta key names (_EventStartDate,
 *   _EventEndDate, _EventVenueID, etc.) so existing data survives the
 *   migration without a postmeta rewrite, and so any code that reads
 *   these keys works against both old and new posts during the transition.
 *
 * Taxonomy compatibility:
 *   The public taxonomy slug `tribe_events_cat` is preserved (set in
 *   $rewrite['slug']) so existing category URLs, term IDs, and tag-archive
 *   permalinks keep working.
 *
 * @package AzurePlugin
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_Event_CPT {

    private static $instance = null;

    const POST_TYPE_EVENT     = 'pta_event';
    const POST_TYPE_VENUE     = 'pta_venue';
    const POST_TYPE_ORGANIZER = 'pta_organizer';

    /**
     * Record scope only; callers must also check the operation's primitive cap.
     * A local event's author is a WP user. Outlook's sync account and a
     * pta_organizer post ID are NOT organizer user IDs. A trusted assignment
     * provider can map those events explicitly, separately for each operation.
     */
    public static function assigned_to_current_user($event_id, $operation) {
        $event_id = (int) $event_id;
        $user_id = (int) get_current_user_id();
        if ($event_id <= 0 || $user_id <= 0) {
            return false;
        }
        $event = get_post($event_id);
        if (!$event || (int) ($event->ID ?? 0) !== $event_id || ($event->post_type ?? '') !== self::POST_TYPE_EVENT
            || !in_array($event->post_status ?? '', array('publish', 'future', 'draft', 'private'), true)) {
            return false;
        }
        $local_author = (int) ($event->post_author ?? 0) === $user_id
            && !get_post_meta($event_id, '_outlook_event_id', true)
            && !get_post_meta($event_id, '_outlook_calendar_id', true);
        return true === apply_filters('pta_event_user_assigned', $local_author, $event_id, $user_id, $operation);
    }

    // Internal taxonomy name for register_taxonomy(). The PUBLIC slug is
    // 'tribe_events_cat' (set in $rewrite['slug']) so existing category
    // URLs and term IDs survive the migration. This taxonomy attaches to
    // BOTH tribe_events and pta_event so terms are shared.
    const TAXONOMY_CATEGORY = 'pta_event_category';
    const TAXONOMY_PUBLIC_SLUG = 'tribe_events_cat';

    // Settings keys.
    const FLAG_OWNER       = 'pta_calendar_owner';
    const FLAG_DATA_SOURCE = 'pta_calendar_data_source';

    /**
     * Test-only override for tec_plugin_active(). Null means detect normally.
     *
     * @var bool|null
     */
    public static $tec_active_override = null;

    // Media filename used when an event has no featured image of its own.
    // Looked up in the Media Library (not a hardcoded site URL) so a
    // fresh install is not branded with another PTA's calendar art.
    const PLACEHOLDER_FILENAME = 'event-placeholder.jpeg';
    const PLACEHOLDER_SETTING  = 'event_placeholder_image_id';

    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Whether The Events Calendar plugin is loaded.
     *
     * @return bool
     */
    public static function tec_plugin_active() {
        if (self::$tec_active_override !== null) {
            return (bool) self::$tec_active_override;
        }
        if (class_exists('Tribe__Events__Main')) {
            return true;
        }
        return function_exists('post_type_exists') && post_type_exists('tribe_events');
    }

    /**
     * Raw settings array used by owner / data-source getters.
     *
     * @return array
     */
    private static function settings_array() {
        if (class_exists('Azure_Settings')) {
            $opts = Azure_Settings::get_all_settings();
            return is_array($opts) ? $opts : array();
        }
        $opts = get_option('azure_plugin_settings', array());
        return is_array($opts) ? $opts : array();
    }

    /**
     * @param mixed $val
     * @return string One of 'tec', 'both', 'pta'.
     */
    public static function sanitize_owner($val) {
        $val = is_string($val) ? strtolower(trim($val)) : '';
        if (!in_array($val, array('tec', 'both', 'pta'), true)) {
            return self::tec_plugin_active() ? 'tec' : 'pta';
        }
        if ($val === 'tec' && !self::tec_plugin_active()) {
            return 'pta';
        }
        if ($val === 'both' && !self::tec_plugin_active()) {
            return 'pta';
        }
        return $val;
    }

    /**
     * @param mixed $val
     * @return string One of 'tribe', 'both', 'pta'.
     */
    public static function sanitize_data_source($val) {
        $val = is_string($val) ? strtolower(trim($val)) : '';
        return in_array($val, array('tribe', 'both', 'pta'), true) ? $val : 'pta';
    }

    /**
     * Returns the current owner flag.
     *
     * Unset: stay on TEC if that plugin is active, otherwise PTA Tools.
     * An explicit saved value wins, except `tec`/`both` degrade to `pta`
     * when TEC is no longer installed.
     *
     * @return string One of 'tec', 'both', 'pta'.
     */
    public static function get_owner() {
        $opts = self::settings_array();
        if (!array_key_exists(self::FLAG_OWNER, $opts) || $opts[self::FLAG_OWNER] === '' || $opts[self::FLAG_OWNER] === null) {
            return self::tec_plugin_active() ? 'tec' : 'pta';
        }
        return self::sanitize_owner($opts[self::FLAG_OWNER]);
    }

    /**
     * True when this plugin should register pta_event (and related types).
     * Stay-on-TEC sites skip registration so TEC keeps the Events menu.
     * If TEC was removed but the flag still says tec, register ours so
     * Outlook sync has a place to write.
     */
    public static function is_pta_owner_active() {
        return self::get_owner() !== 'tec' || !self::tec_plugin_active();
    }

    /**
     * Post types Outlook sync should upsert into.
     *
     * @return string[]
     */
    public static function write_post_types() {
        $owner = self::get_owner();
        $tec_ok = self::tec_plugin_active();
        if ($owner === 'tec') {
            return $tec_ok ? array('tribe_events') : array(self::POST_TYPE_EVENT);
        }
        if ($owner === 'both') {
            $types = array(self::POST_TYPE_EVENT);
            if ($tec_ok) {
                $types[] = 'tribe_events';
            }
            return $types;
        }
        return array(self::POST_TYPE_EVENT);
    }

    /**
     * Category taxonomy for a write target (or the primary write type).
     *
     * @param string|null $post_type
     * @return string
     */
    public static function write_taxonomy($post_type = null) {
        if ($post_type === null) {
            $types = self::write_post_types();
            $post_type = isset($types[0]) ? $types[0] : self::POST_TYPE_EVENT;
        }
        return $post_type === 'tribe_events' ? self::TAXONOMY_PUBLIC_SLUG : self::TAXONOMY_CATEGORY;
    }

    /**
     * Returns the current read-side data source flag.
     *
     * Controls which post type consumer-facing shortcodes/templates
     * read from. Independent of the writer-side `owner` flag so we can
     * keep dual-writing while still reading the old data, then flip to
     * `pta` only when we're confident the new data path works.
     *
     * @return string One of 'tribe', 'both', 'pta'.
     */
    public static function get_data_source() {
        $opts = self::settings_array();
        if (!array_key_exists(self::FLAG_DATA_SOURCE, $opts) || $opts[self::FLAG_DATA_SOURCE] === '' || $opts[self::FLAG_DATA_SOURCE] === null) {
            return self::get_owner() === 'pta' ? 'pta' : 'tribe';
        }
        return self::sanitize_data_source($opts[self::FLAG_DATA_SOURCE]);
    }

    /**
     * Returns the post type a consumer should query for events given
     * the current data_source flag.
     *
     * 'tribe' -> 'tribe_events'  (Phase 1-4 default)
     * 'both'  -> 'tribe_events'  (still prefer tribe; pta is just a mirror)
     * 'pta'   -> 'pta_event'     (Phase 5 cutover)
     *
     * Consumers should use this rather than hard-coding the post type
     * name so a single flag flip migrates the whole site at once.
     *
     * @return string Post type slug.
     */
    public static function query_post_type() {
        $src = self::get_data_source();
        if ($src === 'pta') {
            return self::POST_TYPE_EVENT;
        }
        return 'tribe_events';
    }

    /**
     * Returns the taxonomy a consumer should query for event categories.
     *
     * Both taxonomies share term IDs in our setup (Phase 0 attached the
     * pta_event_category taxonomy to BOTH post types using the same
     * public slug 'tribe_events_cat'), so for category filters by NAME
     * either works. For tax_query lookups we pick the matching
     * taxonomy name to keep WP's term_relationships joins efficient.
     *
     * @return string Taxonomy slug.
     */
    public static function query_taxonomy() {
        $src = self::get_data_source();
        if ($src === 'pta') {
            return self::TAXONOMY_CATEGORY;
        }
        return self::TAXONOMY_PUBLIC_SLUG; // 'tribe_events_cat'
    }

    /**
     * Tells consumers whether TEC is required as a hard dependency.
     *
     * Returns true unless data_source is 'pta' (Phase 5+) AND TEC's
     * Tribe__Events__Main class is unavailable. Lets shortcodes drop
     * the legacy "TEC must be active" guards at cutover time without
     * changing behaviour now.
     *
     * @return bool
     */
    public static function tec_required() {
        return self::get_data_source() !== 'pta';
    }

    private function __construct() {
        // CPT/taxonomy registration must happen on `init`. We register
        // at priority 20 because the parent plugin's bootstrap calls
        // get_instance() from INSIDE its own `init` callback (priority 10).
        // Once WP has dispatched a priority, you cannot add a callback
        // for an EARLIER priority and have it fire — so registering at
        // a HIGHER priority (20) is the safe choice.
        add_action('init', array($this, 'register_types'), 20);
        // One-shot rewrite-rules flush after a flag flip. The diagnostics
        // endpoint sets a transient when the owner flag changes, and we
        // honour it here on the next request (any context) by calling
        // flush_rewrite_rules() once and clearing the transient.
        add_action('init', array($this, 'maybe_flush_rewrite_rules'), 99);

        // Front-end lists ([up-next], /events/, related cards, the
        // ChromeNews ticker) all go through get_post_thumbnail_id().
        // When an event has no featured image, substitute the calendar
        // placeholder from the media library. Admin edit screens skip
        // this so "Set event image" still means the event has none.
        add_filter('post_thumbnail_id', array($this, 'maybe_use_event_placeholder_thumbnail'), 10, 2);

        // Phase 4 admin UI: meta-box + list-table columns so editors
        // can author and triage pta_event posts without TEC's UI. Only
        // wire these up in admin/REST contexts where they actually
        // matter — front-end requests pay nothing.
        if (is_admin() || (defined('REST_REQUEST') && REST_REQUEST)) {
            add_action('add_meta_boxes_' . self::POST_TYPE_EVENT, array($this, 'register_event_metabox'));
            add_action('save_post_' . self::POST_TYPE_EVENT, array($this, 'save_event_metabox'), 10, 2);
            add_action('admin_enqueue_scripts', array($this, 'enqueue_event_editor_assets'));
            add_filter('manage_' . self::POST_TYPE_EVENT . '_posts_columns', array($this, 'event_admin_columns'));
            add_action('manage_' . self::POST_TYPE_EVENT . '_posts_custom_column', array($this, 'event_admin_column_value'), 10, 2);
            add_filter('manage_edit-' . self::POST_TYPE_EVENT . '_sortable_columns', array($this, 'event_admin_sortable_columns'));
            add_action('pre_get_posts', array($this, 'event_admin_orderby'));
        }

        // Phase 5 frontend single-event view: when data_source=pta,
        // hijack /event/<slug>/ requests so they resolve to pta_event
        // (otherwise WP picks tribe_events first because TEC registered
        // its rewrite rule earlier in `init`). Then load our template
        // override so the page renders with PTA-Tools markup.
        if (!is_admin() && !(defined('REST_REQUEST') && REST_REQUEST) && !wp_doing_ajax()) {
            add_filter('request', array($this, 'map_event_permalink_request'));
            add_filter('redirect_canonical', array($this, 'keep_event_permalink'), 10, 2);
            add_action('pre_get_posts', array($this, 'maybe_swap_to_pta_event_on_single'));
            // We use `template_include` (the last filter in the
            // template-resolution chain) at high priority so we beat
            // anything the theme or other plugins (like TEC) hook
            // earlier. `single_template` alone gets overwritten by
            // theme defaults that hook the same filter at priority 10.
            add_filter('single_template', array($this, 'maybe_load_single_template'), 99);
            add_filter('template_include', array($this, 'maybe_load_single_template'), 99);
            add_action('wp_enqueue_scripts', array($this, 'maybe_enqueue_single_event_styles'));
            // .ics download handler — `?pta_ical=<id>` on any URL.
            add_action('init', array($this, 'maybe_serve_ics'), 99);
        }

        // If the parent plugin's `init` has already fired (e.g., we were
        // instantiated late by a REST request), register synchronously
        // so the post type is available for the rest of THIS request.
        // Idempotent: WP register_post_type() silently no-ops re-registers.
        if (did_action('init')) {
            $this->register_types();
        }
    }

    public function maybe_flush_rewrite_rules() {
        $need = false;
        if (get_transient('pta_event_flush_rewrite_rules')) {
            delete_transient('pta_event_flush_rewrite_rules');
            $need = true;
        }
        // After TEC left, leftover tribe_events rewrite rows 404 /event/<slug>.
        if (get_option('pta_event_rewrite_version') !== '3.147.41') {
            update_option('pta_event_rewrite_version', '3.147.41', false);
            $need = true;
        }
        if (!$need) {
            return;
        }
        flush_rewrite_rules(false);
        if (class_exists('Azure_Logger')) {
            Azure_Logger::info(
                'Event CPT: rewrite rules flushed after pta_calendar_owner flag change',
                array('module' => 'Events')
            );
        }
    }

    /**
     * Register pta_event, pta_venue, pta_organizer, and the shared
     * category taxonomy. Only fires when the owner flag enables PTA.
     */
    public function register_types() {
        if (!self::is_pta_owner_active()) {
            return;
        }

        $this->register_event_post_type();
        $this->register_venue_post_type();
        $this->register_organizer_post_type();
        $this->register_category_taxonomy();

        if (class_exists('Azure_Logger')) {
            Azure_Logger::debug(
                'Event CPT: registered pta_event/pta_venue/pta_organizer (owner=' . self::get_owner() . ')',
                array('module' => 'Events')
            );
        }
    }

    private function register_event_post_type() {
        $labels = array(
            'name'                  => 'Events',
            'singular_name'         => 'Event',
            'menu_name'             => 'Events',
            'name_admin_bar'        => 'Event',
            'add_new'               => 'Add New',
            'add_new_item'          => 'Add New Event',
            'edit_item'             => 'Edit Event',
            'new_item'              => 'New Event',
            'view_item'             => 'View Event',
            'view_items'            => 'View Events',
            'search_items'          => 'Search Events',
            'not_found'             => 'No events found.',
            'not_found_in_trash'    => 'No events found in trash.',
            'all_items'             => 'All Events',
            'archives'              => 'Event Archives',
            'attributes'            => 'Event Attributes',
            'insert_into_item'      => 'Insert into event',
            'uploaded_to_this_item' => 'Uploaded to this event',
            'featured_image'        => 'Event image',
            'set_featured_image'    => 'Set event image',
            'remove_featured_image' => 'Remove event image',
            'use_featured_image'    => 'Use as event image',
        );

        $args = array(
            'labels'              => $labels,
            'description'         => 'PTA Tools events synced from Outlook and authored locally.',
            'public'              => true,
            'publicly_queryable'  => true,
            'show_ui'             => true,
            'show_in_menu'        => true,
            'show_in_admin_bar'   => true,
            'show_in_nav_menus'   => true,
            'show_in_rest'        => true,
            'menu_position'       => 25,
            'menu_icon'           => 'dashicons-calendar-alt',
            'capability_type'     => 'post',
            'map_meta_cap'        => true,
            'hierarchical'        => false,
            'has_archive'         => 'events',
            'rewrite'             => array(
                'slug'       => 'event',
                'with_front' => false,
                'feeds'      => true,
                'pages'      => true,
            ),
            'query_var'           => true,
            'supports'            => array(
                'title',
                'editor',
                'author',
                'thumbnail',
                'excerpt',
                'revisions',
                'custom-fields',
            ),
        );

        /**
         * Filter the pta_event post type registration args.
         *
         * @param array $args Args passed to register_post_type().
         */
        $args = apply_filters('pta_event_post_type_args', $args);

        register_post_type(self::POST_TYPE_EVENT, $args);
    }

    private function register_venue_post_type() {
        $labels = array(
            'name'               => 'Venues',
            'singular_name'      => 'Venue',
            'menu_name'          => 'Venues',
            'add_new'            => 'Add New',
            'add_new_item'       => 'Add New Venue',
            'edit_item'          => 'Edit Venue',
            'new_item'           => 'New Venue',
            'view_item'          => 'View Venue',
            'search_items'       => 'Search Venues',
            'not_found'          => 'No venues found.',
            'not_found_in_trash' => 'No venues found in trash.',
            'all_items'          => 'All Venues',
        );

        $args = array(
            'labels'              => $labels,
            'public'              => true,
            'publicly_queryable'  => true,
            'show_ui'             => true,
            // Tucked under Events admin menu.
            'show_in_menu'        => 'edit.php?post_type=' . self::POST_TYPE_EVENT,
            'show_in_rest'        => true,
            'has_archive'         => false,
            'rewrite'             => array('slug' => 'venue', 'with_front' => false),
            'query_var'           => true,
            'capability_type'     => 'post',
            'map_meta_cap'        => true,
            'supports'            => array('title', 'editor', 'thumbnail', 'custom-fields'),
        );

        $args = apply_filters('pta_venue_post_type_args', $args);

        register_post_type(self::POST_TYPE_VENUE, $args);
    }

    private function register_organizer_post_type() {
        $labels = array(
            'name'               => 'Organizers',
            'singular_name'      => 'Organizer',
            'menu_name'          => 'Organizers',
            'add_new'            => 'Add New',
            'add_new_item'       => 'Add New Organizer',
            'edit_item'          => 'Edit Organizer',
            'new_item'           => 'New Organizer',
            'view_item'          => 'View Organizer',
            'search_items'       => 'Search Organizers',
            'not_found'          => 'No organizers found.',
            'not_found_in_trash' => 'No organizers found in trash.',
            'all_items'          => 'All Organizers',
        );

        $args = array(
            'labels'              => $labels,
            'public'              => true,
            'publicly_queryable'  => true,
            'show_ui'             => true,
            'show_in_menu'        => 'edit.php?post_type=' . self::POST_TYPE_EVENT,
            'show_in_rest'        => true,
            'has_archive'         => false,
            'rewrite'             => array('slug' => 'organizer', 'with_front' => false),
            'query_var'           => true,
            'capability_type'     => 'post',
            'map_meta_cap'        => true,
            'supports'            => array('title', 'editor', 'thumbnail', 'custom-fields'),
        );

        $args = apply_filters('pta_organizer_post_type_args', $args);

        register_post_type(self::POST_TYPE_ORGANIZER, $args);
    }

    /**
     * Register the shared category taxonomy.
     *
     * The taxonomy NAME is `pta_event_category` (internal) but the
     * public rewrite slug is `tribe_events_cat` so that existing URLs
     * like /tribe_events_cat/fundraisers/ keep working. The taxonomy
     * attaches to BOTH tribe_events (legacy) and pta_event (new) so
     * terms are shared during the migration window.
     */
    private function register_category_taxonomy() {
        $labels = array(
            'name'              => 'Event Categories',
            'singular_name'     => 'Event Category',
            'search_items'      => 'Search Event Categories',
            'all_items'         => 'All Event Categories',
            'parent_item'       => 'Parent Event Category',
            'parent_item_colon' => 'Parent Event Category:',
            'edit_item'         => 'Edit Event Category',
            'update_item'       => 'Update Event Category',
            'add_new_item'      => 'Add New Event Category',
            'new_item_name'     => 'New Event Category Name',
            'menu_name'         => 'Categories',
        );

        // Attach to pta_event always; ALSO attach to tribe_events when
        // TEC is active so terms are shared between the two post types.
        $object_types = array(self::POST_TYPE_EVENT);
        if (post_type_exists('tribe_events')) {
            $object_types[] = 'tribe_events';
        }

        $public_slug = apply_filters(
            'pta_event_category_slug',
            self::TAXONOMY_PUBLIC_SLUG
        );

        $args = array(
            'labels'            => $labels,
            'hierarchical'      => true,
            'public'            => true,
            'show_ui'           => true,
            'show_admin_column' => true,
            'show_in_rest'      => true,
            'query_var'         => true,
            'rewrite'           => array(
                'slug'         => $public_slug,
                'with_front'   => false,
                'hierarchical' => true,
            ),
        );

        $args = apply_filters('pta_event_category_taxonomy_args', $args);

        register_taxonomy(self::TAXONOMY_CATEGORY, $object_types, $args);
    }

    // =====================================================================
    // PHASE 4 ADMIN UI
    //
    // Minimal meta-box and list-table columns so editors can author
    // pta_event posts without depending on TEC's classic-editor UI.
    // We deliberately keep TEC's meta key names (_EventStartDate, etc.)
    // so anything saved here is also readable by tribe_events code paths
    // and survives a future TEC removal.
    // =====================================================================

    /**
     * Register the Event Details meta-box on the pta_event editor.
     */
    public function register_event_metabox() {
        add_meta_box(
            'pta_event_details',
            __('Event Details', 'azure-plugin'),
            array($this, 'render_event_metabox'),
            self::POST_TYPE_EVENT,
            'normal',
            'high'
        );
    }

    /**
     * Media library picker on the event editor. Azure AD / editor /
     * administrator roles already have upload_files.
     */
    public function enqueue_event_editor_assets($hook) {
        if (!in_array($hook, array('post.php', 'post-new.php'), true)) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->post_type !== self::POST_TYPE_EVENT) {
            return;
        }
        if (!current_user_can('upload_files')) {
            return;
        }
        wp_enqueue_media();
        wp_enqueue_script(
            'pta-event-attachments',
            AZURE_PLUGIN_URL . 'js/event-attachments.js',
            array('jquery', 'media-editor'),
            AZURE_PLUGIN_VERSION,
            true
        );
    }

    /**
     * Render the meta-box. Reads existing _Event* meta and shows simple
     * form fields. The save handler writes them back into the same keys.
     *
     * Datetimes use HTML5 datetime-local inputs; the format we send to
     * the input is `Y-m-d\TH:i` and we round-trip back to `Y-m-d H:i:s`
     * on save.
     *
     * @param \WP_Post $post Current event post.
     */
    public function render_event_metabox($post) {
        wp_nonce_field('pta_event_details_save', 'pta_event_details_nonce');

        $start    = get_post_meta($post->ID, '_EventStartDate', true);
        $end      = get_post_meta($post->ID, '_EventEndDate', true);
        $all_day  = get_post_meta($post->ID, '_EventAllDay', true) === 'yes';
        $venue    = get_post_meta($post->ID, '_EventVenue', true);
        $join_url = (string) get_post_meta($post->ID, '_pta_online_meeting_url', true);
        $url      = get_post_meta($post->ID, '_EventURL', true);
        $cost     = get_post_meta($post->ID, '_EventCost', true);
        $hide_up  = get_post_meta($post->ID, '_EventHideFromUpcoming', true) === 'yes';
        $att_ids  = self::listed_attachment_ids($post->ID);
        $can_upload = current_user_can('upload_files');

        // datetime-local wants 'Y-m-d\TH:i'; tolerate empty.
        $to_dtl = function ($s) {
            if (!$s) return '';
            $ts = strtotime($s);
            return $ts ? date('Y-m-d\TH:i', $ts) : '';
        };

        $outlook_id    = get_post_meta($post->ID, '_outlook_event_id', true);
        $tec_mirror_id = (int) get_post_meta($post->ID, '_tec_event_mirror_id', true);

        ?>
        <style>
            .pta-event-grid { display:grid; grid-template-columns:160px 1fr; gap:10px 16px; align-items:center; max-width:760px; }
            .pta-event-grid label { font-weight:600; }
            .pta-event-grid input[type="text"], .pta-event-grid input[type="datetime-local"], .pta-event-grid input[type="url"] { width:100%; max-width:380px; }
            .pta-event-grid .pta-event-attachments { align-self:start; }
            .pta-event-attachment-list { list-style:none; margin:0 0 8px; padding:0; }
            .pta-event-attachment-row { margin:0 0 6px; }
            .pta-event-attachment-remove { margin-left:8px; color:#b32d2e; }
            .pta-event-mirror-info { margin-top:14px; padding:10px 12px; background:#f6f7f7; border-left:3px solid #2271b1; font-size:12px; color:#50575e; }
            .pta-event-mirror-info code { background:rgba(0,0,0,0.05); padding:1px 5px; }
        </style>
        <div class="pta-event-grid">
            <label for="pta_event_start"><?php esc_html_e('Start date/time', 'azure-plugin'); ?></label>
            <input type="datetime-local" id="pta_event_start" name="pta_event_start" value="<?php echo esc_attr($to_dtl($start)); ?>">

            <label for="pta_event_end"><?php esc_html_e('End date/time', 'azure-plugin'); ?></label>
            <input type="datetime-local" id="pta_event_end" name="pta_event_end" value="<?php echo esc_attr($to_dtl($end)); ?>">

            <label for="pta_event_all_day"><?php esc_html_e('All day', 'azure-plugin'); ?></label>
            <label><input type="checkbox" id="pta_event_all_day" name="pta_event_all_day" value="yes" <?php checked($all_day); ?>> <?php esc_html_e('This is an all-day event', 'azure-plugin'); ?></label>

            <label for="pta_event_venue"><?php esc_html_e('In-person location', 'azure-plugin'); ?></label>
            <input type="text" id="pta_event_venue" name="pta_event_venue" value="<?php echo esc_attr($venue); ?>" placeholder="<?php esc_attr_e('e.g. Library, Room 12', 'azure-plugin'); ?>">

            <label for="pta_event_join_url"><?php esc_html_e('Teams meeting join link', 'azure-plugin'); ?></label>
            <input type="url" id="pta_event_join_url" name="pta_event_join_url" value="<?php echo esc_attr($join_url); ?>" placeholder="https://teams.microsoft.com/l/meetup-join/...">

            <label for="pta_event_url"><?php esc_html_e('Event URL', 'azure-plugin'); ?></label>
            <input type="url" id="pta_event_url" name="pta_event_url" value="<?php echo esc_attr($url); ?>" placeholder="https://...">

            <label for="pta_event_cost"><?php esc_html_e('Cost', 'azure-plugin'); ?></label>
            <input type="text" id="pta_event_cost" name="pta_event_cost" value="<?php echo esc_attr($cost); ?>" placeholder="<?php esc_attr_e('Free, $5, etc.', 'azure-plugin'); ?>">

            <label for="pta_event_hide_upcoming"><?php esc_html_e('Hide from upcoming', 'azure-plugin'); ?></label>
            <label><input type="checkbox" id="pta_event_hide_upcoming" name="pta_event_hide_upcoming" value="yes" <?php checked($hide_up); ?>> <?php esc_html_e('Don\'t show in upcoming-events lists/widgets', 'azure-plugin'); ?></label>

            <label class="pta-event-attachments"><?php esc_html_e('Attachments', 'azure-plugin'); ?></label>
            <div class="pta-event-attachments">
                <ul id="pta-event-attachment-list" class="pta-event-attachment-list">
                    <?php foreach ($att_ids as $att_id) :
                        $att_url = wp_get_attachment_url($att_id);
                        if (!$att_url) {
                            continue;
                        }
                        $att_title = get_the_title($att_id);
                        if ($att_title === '') {
                            $att_title = basename(wp_parse_url($att_url, PHP_URL_PATH));
                        }
                    ?>
                        <li class="pta-event-attachment-row" data-id="<?php echo esc_attr((string) $att_id); ?>">
                            <input type="hidden" name="pta_event_attachment_ids[]" value="<?php echo esc_attr((string) $att_id); ?>">
                            <a href="<?php echo esc_url($att_url); ?>" target="_blank" rel="noopener"><?php echo esc_html($att_title); ?></a>
                            <?php if ($can_upload) : ?>
                                <button type="button" class="button-link pta-event-attachment-remove"><?php esc_html_e('Remove', 'azure-plugin'); ?></button>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($can_upload) : ?>
                    <button type="button" class="button" id="pta-event-attachment-add"><?php esc_html_e('Add files from media library', 'azure-plugin'); ?></button>
                    <p class="description" style="margin:6px 0 0;">
                        <?php esc_html_e('Agendas, minutes, and other files. Azure AD users and admins can upload or pick existing media. Listed as download URLs on the event page.', 'azure-plugin'); ?>
                    </p>
                <?php else : ?>
                    <p class="description"><?php esc_html_e('You do not have permission to upload files.', 'azure-plugin'); ?></p>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($outlook_id || $tec_mirror_id): ?>
            <div class="pta-event-mirror-info">
                <strong><?php esc_html_e('Sync info (read-only):', 'azure-plugin'); ?></strong><br>
                <?php if ($outlook_id): ?>
                    <?php esc_html_e('Outlook event ID:', 'azure-plugin'); ?> <code><?php echo esc_html(substr($outlook_id, 0, 32) . (strlen($outlook_id) > 32 ? '…' : '')); ?></code><br>
                <?php endif; ?>
                <?php if ($tec_mirror_id): ?>
                    <?php
                    printf(
                        /* translators: %d is the tribe_events post ID */
                        esc_html__('Mirrored from tribe_events #%d', 'azure-plugin'),
                        $tec_mirror_id
                    );
                    ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php
    }

    /**
     * Persist the meta-box fields back to postmeta. Handles the standard
     * autosave/permission guards.
     *
     * Note: we don't fight the dual-write mirror here. If this post is
     * a Phase 2 mirror of a tribe_events post, edits made via this UI
     * land on pta_event but the next Outlook sync will overwrite them
     * (Outlook is the system of record). For locally-authored events
     * with no _outlook_event_id, edits stick.
     *
     * @param int      $post_id The pta_event ID being saved.
     * @param \WP_Post $post    The post object.
     */
    public function save_event_metabox($post_id, $post) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) { return; }
        if (wp_is_post_revision($post_id)) { return; }
        if (!isset($_POST['pta_event_details_nonce']) || !wp_verify_nonce($_POST['pta_event_details_nonce'], 'pta_event_details_save')) { return; }
        if (!current_user_can('edit_post', $post_id)) { return; }

        // datetime-local sends 'Y-m-d\TH:i'. Convert to TEC's stored
        // format 'Y-m-d H:i:s'. Empty values clear the meta (WP's
        // update_post_meta with '' just stores empty; we delete instead
        // to keep the row clean).
        $parse_dtl = function ($v) {
            if ($v === '' || $v === null) return '';
            $ts = strtotime((string) $v);
            return $ts ? date('Y-m-d H:i:s', $ts) : '';
        };

        $fields = array(
            '_EventStartDate'        => $parse_dtl(isset($_POST['pta_event_start']) ? $_POST['pta_event_start'] : ''),
            '_EventEndDate'          => $parse_dtl(isset($_POST['pta_event_end']) ? $_POST['pta_event_end'] : ''),
            '_EventVenue'            => isset($_POST['pta_event_venue']) ? sanitize_text_field($_POST['pta_event_venue']) : '',
            '_EventURL'              => isset($_POST['pta_event_url']) ? esc_url_raw($_POST['pta_event_url']) : '',
            '_EventCost'             => isset($_POST['pta_event_cost']) ? sanitize_text_field($_POST['pta_event_cost']) : '',
            '_EventAllDay'           => !empty($_POST['pta_event_all_day']) ? 'yes' : 'no',
            '_EventHideFromUpcoming' => !empty($_POST['pta_event_hide_upcoming']) ? 'yes' : 'no',
        );

        // Only flip source to "manual" when the editor actually changed
        // the value. A save that only adds attachments must not freeze
        // Outlook-synced location / join URL.
        $join_url = isset($_POST['pta_event_join_url']) ? esc_url_raw(wp_unslash($_POST['pta_event_join_url'])) : '';
        $current_join = esc_url_raw((string) get_post_meta($post_id, '_pta_online_meeting_url', true));
        if ($join_url !== $current_join) {
            if ($join_url !== '') {
                update_post_meta($post_id, '_pta_online_meeting_url', $join_url);
                update_post_meta($post_id, '_pta_online_meeting_url_source', 'manual');
            } else {
                delete_post_meta($post_id, '_pta_online_meeting_url');
                delete_post_meta($post_id, '_pta_online_meeting_url_source');
            }
        }

        $current_venue = (string) get_post_meta($post_id, '_EventVenue', true);
        if ($fields['_EventVenue'] !== $current_venue) {
            if ($fields['_EventVenue'] !== '') {
                update_post_meta($post_id, '_pta_event_venue_source', 'manual');
            } else {
                delete_post_meta($post_id, '_pta_event_venue_source');
            }
        }

        $listed_before = self::listed_attachment_ids($post_id);
        $att_ids = self::normalize_attachment_ids(
            isset($_POST['pta_event_attachment_ids']) ? wp_unslash($_POST['pta_event_attachment_ids']) : array()
        );
        if (empty($att_ids)) {
            delete_post_meta($post_id, '_pta_event_attachment_ids');
        } else {
            update_post_meta($post_id, '_pta_event_attachment_ids', $att_ids);
        }
        if (current_user_can('upload_files')) {
            foreach ($att_ids as $att_id) {
                $att = get_post($att_id);
                if (!$att || $att->post_type !== 'attachment') {
                    continue;
                }
                if ((int) $att->post_parent === 0) {
                    wp_update_post(array(
                        'ID'          => $att_id,
                        'post_parent' => $post_id,
                    ));
                }
            }
            // The event page also lists the event's child media, so a removed
            // file keeps showing until it is detached from the event.
            foreach (self::removed_attachment_ids($listed_before, $att_ids) as $att_id) {
                $att = get_post($att_id);
                if ($att && $att->post_type === 'attachment' && (int) $att->post_parent === (int) $post_id) {
                    wp_update_post(array(
                        'ID'          => $att_id,
                        'post_parent' => 0,
                    ));
                }
            }
        }

        foreach ($fields as $key => $value) {
            if ($value === '' || $value === 'no') {
                // Clean up: don't keep empty-string or default-no rows.
                if ($value === 'no' && in_array($key, array('_EventAllDay', '_EventHideFromUpcoming'), true)) {
                    delete_post_meta($post_id, $key);
                } elseif ($value === '') {
                    delete_post_meta($post_id, $key);
                } else {
                    update_post_meta($post_id, $key, $value);
                }
            } else {
                update_post_meta($post_id, $key, $value);
            }
        }

        // Update derived UTC versions when the start/end dates were saved.
        // _EventStartDateUTC and _EventEndDateUTC are how TEC indexes
        // events for queries; keeping them in sync means our pta_event
        // posts stay queryable through any TEC-style lookup.
        $tz = get_option('timezone_string', 'UTC');
        if (empty($tz)) { $tz = 'UTC'; }
        foreach (array(
            '_EventStartDate' => '_EventStartDateUTC',
            '_EventEndDate'   => '_EventEndDateUTC',
        ) as $local_key => $utc_key) {
            $local = $fields[$local_key];
            if ($local) {
                try {
                    $dt = new \DateTime($local, new \DateTimeZone($tz));
                    $dt->setTimezone(new \DateTimeZone('UTC'));
                    update_post_meta($post_id, $utc_key, $dt->format('Y-m-d H:i:s'));
                } catch (\Exception $e) {
                    update_post_meta($post_id, $utc_key, $local);
                }
            } else {
                delete_post_meta($post_id, $utc_key);
            }
        }

        // _EventDuration in seconds (some TEC views look this up).
        $start = $fields['_EventStartDate'];
        $end   = $fields['_EventEndDate'];
        if ($start && $end) {
            $duration = strtotime($end) - strtotime($start);
            update_post_meta($post_id, '_EventDuration', max(0, $duration));
        }
    }

    /**
     * Replace the default columns on the pta_event admin list with
     * Title / Start / Venue / Category / Source. Date is moved to the
     * end so admins see event-relevant info first.
     *
     * @param array $columns Default WP columns.
     * @return array
     */
    public function event_admin_columns($columns) {
        $new = array();
        foreach ($columns as $k => $v) {
            $new[$k] = $v;
            if ($k === 'title') {
                $new['pta_event_start']    = __('Starts', 'azure-plugin');
                $new['pta_event_venue']    = __('Location', 'azure-plugin');
                $new['pta_event_category'] = __('Category', 'azure-plugin');
                $new['pta_event_source']   = __('Source', 'azure-plugin');
            }
        }
        return $new;
    }

    /**
     * Render values for our custom columns.
     *
     * @param string $column_name Column slug.
     * @param int    $post_id     Current post ID.
     */
    public function event_admin_column_value($column_name, $post_id) {
        switch ($column_name) {
            case 'pta_event_start':
                $start = get_post_meta($post_id, '_EventStartDate', true);
                if (!$start) { echo '<em>—</em>'; break; }
                $ts = strtotime($start);
                if (!$ts) { echo esc_html($start); break; }
                $all_day = get_post_meta($post_id, '_EventAllDay', true) === 'yes';
                if ($all_day) {
                    echo esc_html(date_i18n(get_option('date_format', 'M j, Y'), $ts));
                    echo ' <span style="color:#888;">(' . esc_html__('all day', 'azure-plugin') . ')</span>';
                } else {
                    echo esc_html(date_i18n(get_option('date_format', 'M j, Y'), $ts));
                    echo ' <span style="color:#888;">' . esc_html(date_i18n(get_option('time_format', 'g:i a'), $ts)) . '</span>';
                }
                break;

            case 'pta_event_venue':
                $venue = get_post_meta($post_id, '_EventVenue', true);
                echo $venue ? esc_html($venue) : '<em>—</em>';
                break;

            case 'pta_event_category':
                $terms = get_the_terms($post_id, self::TAXONOMY_CATEGORY);
                if (!$terms || is_wp_error($terms)) { echo '<em>—</em>'; break; }
                $names = array_map(function ($t) { return esc_html($t->name); }, $terms);
                echo implode(', ', $names);
                break;

            case 'pta_event_source':
                $outlook_id    = get_post_meta($post_id, '_outlook_event_id', true);
                $tec_mirror_id = (int) get_post_meta($post_id, '_tec_event_mirror_id', true);
                if ($outlook_id) {
                    echo '<span title="' . esc_attr__('Synced from Outlook', 'azure-plugin') . '" style="color:#2271b1;">📅 Outlook</span>';
                } elseif ($tec_mirror_id) {
                    echo '<span title="' . esc_attr(sprintf(__('Mirrored from tribe_events #%d', 'azure-plugin'), $tec_mirror_id)) . '" style="color:#9c27b0;">🔁 Mirrored</span>';
                } else {
                    echo '<span style="color:#999;">' . esc_html__('Local', 'azure-plugin') . '</span>';
                }
                break;
        }
    }

    /**
     * Make our Starts column sortable by `_EventStartDate`.
     *
     * @param array $columns
     * @return array
     */
    public function event_admin_sortable_columns($columns) {
        $columns['pta_event_start'] = 'pta_event_start';
        return $columns;
    }

    /**
     * Honor the Starts-column sort by routing the query orderby to the
     * _EventStartDate meta_key. Only fires on the pta_event admin list.
     *
     * @param \WP_Query $query
     */
    public function event_admin_orderby($query) {
        if (!is_admin() || !$query->is_main_query()) {
            return;
        }
        if ($query->get('post_type') !== self::POST_TYPE_EVENT) {
            return;
        }
        if ($query->get('orderby') === 'pta_event_start') {
            $query->set('meta_key', '_EventStartDate');
            $query->set('orderby', 'meta_value');
        }
    }

    // =====================================================================
    // PHASE 5 FRONTEND SINGLE-EVENT VIEW
    //
    // The /event/<slug>/ URL is registered as a rewrite rule by BOTH
    // tribe_events (TEC) and pta_event (us) — they collide. WP keeps
    // both rules in the rewrite array, but on a single-post lookup it
    // resolves to whichever post type registered its rewrite first,
    // which is tribe_events because TEC hooks `init` earlier than us.
    //
    // To honour the `pta_calendar_data_source = pta` flag, we:
    //   1. swap the main query's post_type from tribe_events to
    //      pta_event in `pre_get_posts` (preserving the slug match)
    //   2. load our own template via `single_template` so the page
    //      renders without depending on TEC's templates at all
    //
    // When data_source != 'pta' we don't touch anything; TEC stays in
    // charge of /event/<slug>/.
    // =====================================================================

    /**
     * True when this plugin should answer /event/<slug> and /events/.
     * After TEC is gone the stored data_source may still say `tribe`,
     * which left leftover tribe_events rewrite rows 404ing every event.
     */
    public static function should_own_event_urls() {
        if (self::get_owner() === 'tec' && self::tec_plugin_active()) {
            return false;
        }
        if (self::tec_plugin_active() && self::get_data_source() !== 'pta') {
            return false;
        }
        return true;
    }

    /**
     * Force /event/<slug>/ onto pta_event even when rewrite_rules still
     * point at tribe_events or fall through as a page path.
     *
     * @param array $vars
     * @return array
     */
    public function map_event_permalink_request($vars) {
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        $path = wp_parse_url($uri, PHP_URL_PATH);
        return self::remap_event_query_vars(is_array($vars) ? $vars : array(), is_string($path) ? $path : '');
    }

    /**
     * @param array  $vars
     * @param string $path Request path, with or without a trailing slash.
     * @return array
     */
    public static function remap_event_query_vars($vars, $path) {
        if (!self::should_own_event_urls()) {
            return $vars;
        }
        $path = trim((string) $path);
        if ($path === '') {
            return $vars;
        }
        $path = '/' . trim($path, '/');

        if ($path === '/events') {
            $vars['post_type'] = self::POST_TYPE_EVENT;
            unset($vars['pagename'], $vars['name'], $vars['error'], $vars['tribe_events'], $vars['attachment']);
            return $vars;
        }

        if (preg_match('#^/event/([^/]+)$#', $path, $m)) {
            $vars['post_type'] = self::POST_TYPE_EVENT;
            $vars['name'] = $m[1];
            $vars['pta_event'] = $m[1];
            unset($vars['pagename'], $vars['page'], $vars['error'], $vars['tribe_events'], $vars['attachment']);
        }
        return $vars;
    }

    /**
     * Do not canonical-redirect /event/school-dance/ onto the old page
     * at /school-dance/.
     *
     * @param string|false $redirect_url
     * @param string       $requested_url
     * @return string|false
     */
    public function keep_event_permalink($redirect_url, $requested_url) {
        if (!$redirect_url || !self::should_own_event_urls()) {
            return $redirect_url;
        }
        $path = wp_parse_url($requested_url, PHP_URL_PATH);
        if (is_string($path) && preg_match('#^/event/[^/]+/?$#', $path)) {
            return false;
        }
        return $redirect_url;
    }

    /**
     * Re-route singular AND archive event URLs to pta_event when
     * data_source=pta.
     *
     * Both `/event/<slug>/` and `/events/` get registered against TWO
     * post types — tribe_events (TEC) and pta_event (us). TEC's
     * rewrite rules win the lookup because TEC hooks `init` earlier
     * than we do. This filter catches the resulting `tribe_events`
     * query and rewrites it to `pta_event`.
     *
     * @param \WP_Query $query
     */
    public function maybe_swap_to_pta_event_on_single($query) {
        if (!$query->is_main_query()) { return; }
        if ($query->is_admin) { return; }
        if ($query->is_feed()) { return; }
        if (!self::should_own_event_urls()) { return; }

        $pt = $query->get('post_type');
        // The TEC rewrite-rule resolution always sets post_type to
        // tribe_events on /event/<slug>/ and on /events/ archive.
        if ($pt !== 'tribe_events') { return; }

        $is_single  = (string) $query->get('name') !== '' || (int) $query->get('p') !== 0;
        $is_archive = !empty($query->is_post_type_archive)
            || ((string) $query->get('post_type') === 'tribe_events' && empty($query->get('name')) && empty($query->get('p')));

        if (!$is_single && !$is_archive) {
            return;
        }

        $query->set('post_type', self::POST_TYPE_EVENT);
        $query->set('tribe_events', null);

        if ($is_archive) {
            // Default the archive query to upcoming events ordered by
            // _EventStartDate ascending, with a sensible page size.
            // The archive template can override this via its own
            // WP_Query if it wants a different cut.
            $query->set('orderby', 'meta_value');
            $query->set('meta_key', '_EventStartDate');
            $query->set('order', 'ASC');
            $query->set('posts_per_page', 50);

            // Restrict to events from the START of today onward unless
            // the URL asks for a specific month (?pta_month=YYYY-MM).
            $month = isset($_GET['pta_month']) ? (string) $_GET['pta_month'] : '';
            if (preg_match('/^\d{4}-\d{2}$/', $month)) {
                $start = $month . '-01 00:00:00';
                $end   = date('Y-m-d 23:59:59', strtotime($month . '-01 +1 month -1 day'));
            } else {
                $start = date('Y-m-d 00:00:00', current_time('timestamp'));
                $end   = '2099-12-31 23:59:59';
            }
            $query->set('meta_query', array(
                array(
                    'key'     => '_EventStartDate',
                    'value'   => $start,
                    'compare' => '>=',
                    'type'    => 'DATETIME',
                ),
                array(
                    'key'     => '_EventStartDate',
                    'value'   => $end,
                    'compare' => '<=',
                    'type'    => 'DATETIME',
                ),
            ));
        }
    }

    /**
     * Load our single-event OR archive template when WP is about to
     * render a pta_event request.
     *
     * @param string $template Theme-resolved template path.
     * @return string Possibly-overridden template path.
     */
    public function maybe_load_single_template($template) {
        if (is_singular(self::POST_TYPE_EVENT)) {
            $custom = AZURE_PLUGIN_PATH . 'templates/single-pta_event.php';
            if (file_exists($custom)) {
                return $custom;
            }
        }
        if (is_post_type_archive(self::POST_TYPE_EVENT)) {
            $custom = AZURE_PLUGIN_PATH . 'templates/archive-pta_event.php';
            if (file_exists($custom)) {
                return $custom;
            }
        }
        return $template;
    }

    /**
     * Enqueue the single-event / archive stylesheet only on the
     * relevant pages.
     */
    public function maybe_enqueue_single_event_styles() {
        // Shared Join-meeting button + card-grid styles. Loaded on
        // both single + archive so the helper-rendered button looks
        // right in either context.
        if (is_singular(self::POST_TYPE_EVENT) || is_post_type_archive(self::POST_TYPE_EVENT)) {
            wp_enqueue_style(
                'pta-event-shared',
                AZURE_PLUGIN_URL . 'css/pta-event-shared.css',
                array(),
                AZURE_PLUGIN_VERSION
            );
        }
        if (is_singular(self::POST_TYPE_EVENT)) {
            wp_enqueue_style(
                'pta-event-single',
                AZURE_PLUGIN_URL . 'css/pta-event-single.css',
                array('pta-event-shared'),
                AZURE_PLUGIN_VERSION
            );
        }
        if (is_post_type_archive(self::POST_TYPE_EVENT)) {
            wp_enqueue_style(
                'pta-event-archive',
                AZURE_PLUGIN_URL . 'css/pta-event-archive.css',
                array('pta-event-shared'),
                AZURE_PLUGIN_VERSION
            );
        }
    }

    /**
     * Build a Google Maps embed URL from a free-form address. Public
     * (no API key) embed via the `maps.google.com/maps?q=...&output=embed`
     * pattern. Caller is responsible for sizing the iframe.
     *
     * @param string $address
     * @return string URL safe to drop into an iframe src.
     */
    public static function google_map_embed_url($address) {
        if (empty($address)) { return ''; }
        return 'https://maps.google.com/maps?q=' . rawurlencode($address) . '&output=embed';
    }

    /**
     * Compose a "venue display block" from a tribe_venue post (or, in
     * future phases, a pta_venue post) — name, street, city/state/zip,
     * Google Map link, and a map embed URL.
     *
     * Returns false if the venue can't be resolved.
     *
     * @param int $venue_id
     * @return array|false
     */
    public static function get_venue_block($venue_id) {
        $venue_id = (int) $venue_id;
        if ($venue_id <= 0) { return false; }
        $post = get_post($venue_id);
        if (!$post) { return false; }

        $address = (string) get_post_meta($venue_id, '_VenueAddress', true);
        $city    = (string) get_post_meta($venue_id, '_VenueCity', true);
        $state   = (string) get_post_meta($venue_id, '_VenueStateProvince', true);
        if ($state === '') {
            $state = (string) get_post_meta($venue_id, '_VenueState', true);
        }
        $zip     = (string) get_post_meta($venue_id, '_VenueZip', true);
        $country = (string) get_post_meta($venue_id, '_VenueCountry', true);

        $line2_parts = array();
        if ($city)  { $line2_parts[] = $city . ($state ? ',' : ''); }
        if ($state) { $line2_parts[] = $state; }
        if ($zip)   { $line2_parts[] = $zip; }
        $line2 = trim(implode(' ', $line2_parts));

        $map_query_parts = array_filter(array($post->post_title, $address, $line2, $country));
        $map_query = trim(implode(', ', $map_query_parts));

        return array(
            'id'              => $venue_id,
            'name'            => $post->post_title,
            'permalink'       => get_permalink($venue_id),
            'address'         => $address,
            'city_state_zip'  => $line2,
            'country'         => $country,
            'map_query'       => $map_query,
            'map_embed_url'   => self::google_map_embed_url($map_query),
            'map_link_url'    => $map_query
                ? 'https://maps.google.com/maps?q=' . rawurlencode($map_query)
                : '',
        );
    }

    /**
     * Format an event's date/time as TEC does on the single-event view:
     * "May 14 @ 6:00 PM - 8:00 PM" or "May 14" (all-day).
     *
     * @param int $post_id
     * @return string
     */
    public static function format_event_datetime_heading($post_id) {
        $start   = get_post_meta($post_id, '_EventStartDate', true);
        $end     = get_post_meta($post_id, '_EventEndDate', true);
        $all_day = get_post_meta($post_id, '_EventAllDay', true) === 'yes';
        if (!$start) { return ''; }

        $date_fmt = get_option('date_format', 'F j');
        $time_fmt = get_option('time_format', 'g:i A');

        $start_ts = strtotime($start);
        $end_ts   = $end ? strtotime($end) : $start_ts;

        if ($all_day) {
            // Same-day all-day -> "May 14"; multi-day -> "May 14 - May 16"
            $sd = date_i18n($date_fmt, $start_ts);
            if ($end_ts && date('Ymd', $end_ts) !== date('Ymd', $start_ts)) {
                return $sd . ' - ' . date_i18n($date_fmt, $end_ts);
            }
            return $sd;
        }

        $sd = date_i18n($date_fmt, $start_ts);
        $st = date_i18n($time_fmt, $start_ts);
        $et = date_i18n($time_fmt, $end_ts);

        if ($end_ts && date('Ymd', $end_ts) !== date('Ymd', $start_ts)) {
            // Multi-day with times: "May 14 @ 6:00 PM - May 15 @ 8:00 PM"
            return $sd . ' @ ' . $st . ' - ' . date_i18n($date_fmt, $end_ts) . ' @ ' . $et;
        }
        return $sd . ' @ ' . $st . ' - ' . $et;
    }

    /**
     * Build a Google Calendar template URL for an event so visitors
     * can drop it into their personal calendar with one click.
     *
     * @param int $post_id
     * @return string
     */
    public static function google_calendar_url($post_id) {
        $title = get_the_title($post_id);
        $start = get_post_meta($post_id, '_EventStartDate', true);
        $end   = get_post_meta($post_id, '_EventEndDate', true);
        $venue_name = (string) get_post_meta($post_id, '_EventVenue', true);
        if (!$venue_name) {
            $vid = (int) get_post_meta($post_id, '_EventVenueID', true);
            if ($vid > 0) {
                $venue_block = self::get_venue_block($vid);
                $venue_name  = $venue_block ? $venue_block['name'] : '';
            }
        }
        $description = wp_strip_all_tags(get_the_excerpt($post_id));

        $tz = azure_wp_timezone_string();
        $fmt_for_gcal = function ($s) use ($tz) {
            if (!$s) return '';
            try {
                $dt = new \DateTime($s, new \DateTimeZone($tz));
                $dt->setTimezone(new \DateTimeZone('UTC'));
                return $dt->format('Ymd\THis\Z');
            } catch (\Exception $e) {
                return '';
            }
        };
        $start_g = $fmt_for_gcal($start);
        $end_g   = $fmt_for_gcal($end);

        $params = array(
            'action'   => 'TEMPLATE',
            'text'     => $title,
            'dates'    => $start_g . '/' . $end_g,
            'details'  => $description,
            'location' => $venue_name,
        );
        return 'https://calendar.google.com/calendar/render?' . http_build_query($params);
    }

    /**
     * Look up sibling events in the same category, excluding the
     * current post. Used by the Related Events carousel on the single
     * event view.
     *
     * @param int $post_id
     * @param int $limit
     * @return \WP_Post[]
     */
    public static function get_related_events($post_id, $limit = 3) {
        $terms = wp_get_object_terms($post_id, self::TAXONOMY_CATEGORY, array('fields' => 'ids'));
        if (is_wp_error($terms) || empty($terms)) {
            // Fall back to upcoming events generally if the post has no
            // category — better than an empty carousel.
            $args = array(
                'post_type'      => self::POST_TYPE_EVENT,
                'post_status'    => 'publish',
                'posts_per_page' => $limit,
                'post__not_in'   => array($post_id),
                'meta_key'       => '_EventStartDate',
                'orderby'        => 'meta_value',
                'order'          => 'ASC',
                'meta_query'     => array(
                    array(
                        'key'     => '_EventStartDate',
                        'value'   => current_time('Y-m-d H:i:s'),
                        'compare' => '>=',
                        'type'    => 'DATETIME',
                    ),
                ),
            );
        } else {
            $args = array(
                'post_type'      => self::POST_TYPE_EVENT,
                'post_status'    => 'publish',
                'posts_per_page' => $limit,
                'post__not_in'   => array($post_id),
                'meta_key'       => '_EventStartDate',
                'orderby'        => 'meta_value',
                'order'          => 'ASC',
                'tax_query'      => array(array(
                    'taxonomy' => self::TAXONOMY_CATEGORY,
                    'field'    => 'term_id',
                    'terms'    => $terms,
                )),
                'meta_query'     => array(
                    array(
                        'key'     => '_EventStartDate',
                        'value'   => current_time('Y-m-d H:i:s'),
                        'compare' => '>=',
                        'type'    => 'DATETIME',
                    ),
                ),
            );
        }
        $q = new \WP_Query($args);
        return (array) $q->posts;
    }

    /**
     * If a request comes in with ?pta_ical=<id>, stream a single
     * .ics file for that pta_event (or its TEC mirror) so visitors
     * can drop the event into iCal / Outlook / Apple Calendar.
     *
     * If `?pta_ical_feed=1` is present we instead emit a full-calendar
     * VCALENDAR containing every published pta_event in a wide window
     * — that's what calendar apps subscribe to via webcal://.
     *
     * Hooked very late on `init` to short-circuit before any theme
     * output starts.
     */
    public function maybe_serve_ics() {
        if (!empty($_GET['pta_ical_feed'])) {
            $this->serve_ics_feed();
            return;
        }
        if (empty($_GET['pta_ical'])) { return; }
        $id = (int) $_GET['pta_ical'];
        if ($id <= 0) { return; }

        $post = get_post($id);
        if (!$post || $post->post_status !== 'publish') {
            status_header(404);
            exit;
        }
        if (!in_array($post->post_type, array(self::POST_TYPE_EVENT, 'tribe_events'), true)) {
            status_header(404);
            exit;
        }

        $title = $post->post_title;
        $start = get_post_meta($id, '_EventStartDate', true);
        $end   = get_post_meta($id, '_EventEndDate', true);
        $tz    = azure_wp_timezone_string();
        $venue = (string) get_post_meta($id, '_EventVenue', true);
        if (!$venue) {
            $vid = (int) get_post_meta($id, '_EventVenueID', true);
            if ($vid > 0) {
                $vb = self::get_venue_block($vid);
                if ($vb) {
                    $venue = trim($vb['name'] . ', ' . $vb['address'] . ', ' . $vb['city_state_zip']);
                }
            }
        }
        $description = wp_strip_all_tags(get_the_excerpt($post));
        $url = get_permalink($post);

        $fmt = function ($s) use ($tz) {
            if (!$s) return '';
            try {
                $dt = new \DateTime($s, new \DateTimeZone($tz));
                $dt->setTimezone(new \DateTimeZone('UTC'));
                return $dt->format('Ymd\THis\Z');
            } catch (\Exception $e) {
                return '';
            }
        };
        $ics_start = $fmt($start);
        $ics_end   = $fmt($end);
        if (!$ics_start) {
            status_header(400);
            exit;
        }

        $ics_escape = function ($s) {
            return preg_replace(
                array('/\\\\/','/,/','/;/',"/\r\n|\r|\n/"),
                array('\\\\', '\\,', '\\;', '\\n'),
                (string) $s
            );
        };

        $uid = 'pta-event-' . $id . '@' . parse_url(home_url(), PHP_URL_HOST);
        $now = gmdate('Ymd\THis\Z');

        $lines = array(
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//PTA Tools//Single Event//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:' . $uid,
            'DTSTAMP:' . $now,
            'DTSTART:' . $ics_start,
            'DTEND:' . ($ics_end ?: $ics_start),
            'SUMMARY:' . $ics_escape($title),
            'DESCRIPTION:' . $ics_escape($description),
            'LOCATION:' . $ics_escape($venue),
            'URL:' . $url,
            'END:VEVENT',
            'END:VCALENDAR',
        );

        nocache_headers();
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . sanitize_title($title) . '.ics"');
        echo implode("\r\n", $lines);
        exit;
    }

    /**
     * Stream the full calendar feed (all published pta_event posts in
     * a wide window) as an .ics file. This is what `webcal://` apps
     * subscribe to — they re-fetch the URL on a schedule and any
     * additions, edits, or deletions in pta_event flow through.
     *
     * Uses a 5-minute transient to avoid rebuilding the file on every
     * subscriber poll. The ETag/Last-Modified headers let well-behaved
     * clients (Apple Calendar, Outlook, Google) skip the body when
     * nothing changed.
     */
    private function serve_ics_feed() {
        if (!post_type_exists(self::POST_TYPE_EVENT)) {
            status_header(404);
            exit;
        }

        $calendar_id = isset($_GET['calendar_id'])
            ? sanitize_text_field(wp_unslash($_GET['calendar_id']))
            : '';
        $cache_key = $calendar_id === ''
            ? 'pta_ics_feed_v2'
            : 'pta_ics_feed_cal_' . md5($calendar_id);
        $cached    = get_transient($cache_key);

        if (!is_array($cached) || empty($cached['body']) || empty($cached['etag'])) {
            try {
                $cached = $this->build_ics_feed($calendar_id);
                set_transient($cache_key, $cached, 5 * MINUTE_IN_SECONDS);
            } catch (\Throwable $e) {
                // Surface the underlying error to the WordPress
                // debug log so we can triage feed regressions without
                // needing to flip WP_DEBUG_DISPLAY on.
                if (function_exists('error_log')) {
                    error_log('[pta_ics_feed] build_ics_feed failed: '
                        . $e->getMessage() . ' @ '
                        . $e->getFile() . ':' . $e->getLine());
                }
                status_header(500);
                header('Content-Type: text/plain; charset=utf-8');
                echo "ICS feed build failed.\n";
                echo $e->getMessage() . "\n@ " . basename($e->getFile()) . ':' . $e->getLine() . "\n";
                exit;
            }
        }

        // Conditional GET — let subscribers skip the body when the
        // feed hasn't changed since their last poll.
        $client_etag = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim((string) $_SERVER['HTTP_IF_NONE_MATCH'], '"') : '';
        if ($client_etag !== '' && $client_etag === $cached['etag']) {
            status_header(304);
            header('ETag: "' . $cached['etag'] . '"');
            header('Cache-Control: public, max-age=300');
            exit;
        }

        header('Content-Type: text/calendar; charset=utf-8');
        $ics_filename = sanitize_title(get_bloginfo('name')) . '-events.ics';
        if ($ics_filename === '-events.ics') { $ics_filename = 'events.ics'; }
        header('Content-Disposition: inline; filename="' . $ics_filename . '"');
        header('ETag: "' . $cached['etag'] . '"');
        header('Cache-Control: public, max-age=300');
        echo $cached['body'];
        exit;
    }

    /**
     * Build a full-calendar VCALENDAR body from pta_event posts.
     *
     * Date handling:
     *   - Timed events  → DTSTART/DTEND as floating UTC (Ymd\THis\Z)
     *   - All-day events → DTSTART/DTEND as VALUE=DATE (YYYYMMDD).
     *     iCal's DTEND is exclusive for all-day too, so we bump
     *     end-of-day timestamps by one day to match calendar-app
     *     expectations.
     *
     * @return array{ body:string, etag:string, count:int }
     */
    private function build_ics_feed($calendar_id = '') {
        $back_days = 180;
        $fwd_days  = 540;
        $start_w   = date('Y-m-d 00:00:00', strtotime("-{$back_days} days"));
        $end_w     = date('Y-m-d 23:59:59', strtotime("+{$fwd_days} days"));

        $meta_query = array(
            'relation' => 'AND',
            array(
                'key'     => '_EventStartDate',
                'value'   => array($start_w, $end_w),
                'compare' => 'BETWEEN',
                'type'    => 'DATETIME',
            ),
        );
        foreach (self::calendar_scope_clauses($calendar_id) as $clause) {
            $meta_query[] = $clause;
        }

        $query = new \WP_Query(array(
            'post_type'              => self::POST_TYPE_EVENT,
            'post_status'            => array('publish'),
            'posts_per_page'         => 1000,
            'no_found_rows'          => true,
            'update_post_meta_cache' => true,
            'meta_query'             => $meta_query,
            'orderby'  => 'meta_value',
            'meta_key' => '_EventStartDate',
            'order'    => 'ASC',
        ));

        $tz_string = azure_wp_timezone_string();
        $host      = parse_url(home_url(), PHP_URL_HOST);
        $now_utc   = gmdate('Ymd\THis\Z');

        $escape = function ($s) {
            return preg_replace(
                array('/\\\\/', '/,/', '/;/', "/\r\n|\r|\n/"),
                array('\\\\', '\\,', '\\;', '\\n'),
                (string) $s
            );
        };

        $fmt_utc = function ($local) use ($tz_string) {
            if (!$local) { return ''; }
            try {
                $dt = new \DateTime($local, new \DateTimeZone($tz_string));
                $dt->setTimezone(new \DateTimeZone('UTC'));
                return $dt->format('Ymd\THis\Z');
            } catch (\Exception $e) {
                return '';
            }
        };

        $blog_name = wp_strip_all_tags(get_bloginfo('name'));

        $lines = array();
        $lines[] = 'BEGIN:VCALENDAR';
        $lines[] = 'VERSION:2.0';
        $lines[] = 'PRODID:-//PTA Tools//Calendar Feed//EN';
        $lines[] = 'CALSCALE:GREGORIAN';
        $lines[] = 'METHOD:PUBLISH';
        $lines[] = 'X-WR-CALNAME:' . $escape($blog_name . ' Events');
        $lines[] = 'X-WR-TIMEZONE:' . $escape($tz_string);
        $lines[] = 'REFRESH-INTERVAL;VALUE=DURATION:PT1H';
        $lines[] = 'X-PUBLISHED-TTL:PT1H';

        $count = 0;
        if (!empty($query->posts)) {
            foreach ($query->posts as $post) {
                $start  = (string) get_post_meta($post->ID, '_EventStartDate', true);
                $end    = (string) get_post_meta($post->ID, '_EventEndDate',   true);
                $allday = strtolower((string) get_post_meta($post->ID, '_EventAllDay', true));
                $is_all = in_array($allday, array('yes', '1', 'true'), true);

                if ($is_all) {
                    $sd = substr($start, 0, 10);
                    if ($sd === '') { continue; }
                    $ed_date = substr($end, 0, 10);
                    $ed_time = substr($end, 11);
                    if ($ed_date === '') {
                        $ed_emit = date('Ymd', strtotime($sd . ' +1 day'));
                    } elseif ($ed_time !== '00:00:00' && $ed_time !== '') {
                        $ed_emit = date('Ymd', strtotime($ed_date . ' +1 day'));
                    } else {
                        $ed_emit = date('Ymd', strtotime($ed_date));
                    }
                    $sd_emit = date('Ymd', strtotime($sd));
                    $dtstart_line = 'DTSTART;VALUE=DATE:' . $sd_emit;
                    $dtend_line   = 'DTEND;VALUE=DATE:'   . $ed_emit;
                } else {
                    $sd_emit = $fmt_utc($start);
                    $ed_emit = $end ? $fmt_utc($end) : $sd_emit;
                    if (!$sd_emit) { continue; }
                    $dtstart_line = 'DTSTART:' . $sd_emit;
                    $dtend_line   = 'DTEND:'   . ($ed_emit ?: $sd_emit);
                }

                $venue = (string) get_post_meta($post->ID, '_EventVenue', true);
                if (!$venue) {
                    $vid = (int) get_post_meta($post->ID, '_EventVenueID', true);
                    if ($vid > 0) {
                        $vb = self::get_venue_block($vid);
                        if ($vb) {
                            $venue = trim($vb['name'] . ', ' . $vb['address'] . ', ' . $vb['city_state_zip']);
                        }
                    }
                }

                $cats     = wp_get_post_terms($post->ID, self::TAXONOMY_CATEGORY, array('fields' => 'names'));
                $cats_str = is_array($cats) ? implode(',', array_map($escape, $cats)) : '';

                $description = wp_strip_all_tags(get_the_excerpt($post));
                $url         = get_permalink($post);
                $modified    = strtotime($post->post_modified_gmt . ' UTC') ?: time();
                $uid         = 'pta-event-' . $post->ID . '@' . $host;

                $lines[] = 'BEGIN:VEVENT';
                $lines[] = 'UID:' . $uid;
                $lines[] = 'DTSTAMP:' . $now_utc;
                $lines[] = 'LAST-MODIFIED:' . gmdate('Ymd\THis\Z', $modified);
                $lines[] = $dtstart_line;
                $lines[] = $dtend_line;
                $lines[] = 'SUMMARY:' . $escape($post->post_title);
                if ($description !== '') {
                    $lines[] = 'DESCRIPTION:' . $escape($description);
                }
                if ($venue !== '') {
                    $lines[] = 'LOCATION:' . $escape($venue);
                }
                if ($cats_str !== '') {
                    $lines[] = 'CATEGORIES:' . $cats_str;
                }
                $lines[] = 'URL:' . $url;
                $lines[] = 'END:VEVENT';
                $count++;
            }
        }
        $lines[] = 'END:VCALENDAR';

        $body = implode("\r\n", $lines);
        return array(
            'body'  => $body,
            'etag'  => substr(md5($body), 0, 16),
            'count' => $count,
        );
    }

    /**
     * Public URLs (https + webcal) for the calendar feed.
     * A calendar id limits the feed to that Outlook calendar.
     * Returns array{ ics:string, webcal:string } or null when the
     * pta_event CPT isn't active.
     *
     * @param string $calendar_id Outlook calendar id, or '' for every event.
     */
    public static function get_feed_urls($calendar_id = '') {
        if (!post_type_exists(self::POST_TYPE_EVENT)) {
            return null;
        }
        $args = array('pta_ical_feed' => '1');
        $calendar_id = trim((string) $calendar_id);
        if ($calendar_id !== '') {
            $args['calendar_id'] = $calendar_id;
        }
        $base = add_query_arg($args, home_url('/'));
        $webcal = preg_replace('#^https?://#i', 'webcal://', $base);
        return array(
            'ics'    => $base,
            'webcal' => $webcal,
        );
    }

    /**
     * Extra meta_query clauses that keep a pta_event query on one Outlook
     * calendar. Empty when the caller did not name a calendar, so the
     * site-wide calendar still includes every published event.
     *
     * @param string $calendar_id Outlook calendar id (shortcode `id`).
     * @return array<int, array<string, string>>
     */
    public static function calendar_scope_clauses($calendar_id) {
        $calendar_id = trim((string) $calendar_id);
        if ($calendar_id === '') {
            return array();
        }
        return array(
            array(
                'key'     => '_outlook_calendar_id',
                'value'   => $calendar_id,
                'compare' => '=',
            ),
        );
    }

    /**
     * Sanitize a list of media-library attachment IDs.
     *
     * @param mixed $raw Post meta, posted array, or comma-separated string.
     * @return int[]
     */
    /**
     * Front-end only: if this event has no featured image, use the
     * calendar placeholder from the media library.
     *
     * @param int          $thumbnail_id
     * @param WP_Post|null $post
     * @return int
     */
    public function maybe_use_event_placeholder_thumbnail($thumbnail_id, $post) {
        if ((int) $thumbnail_id > 0) {
            return $thumbnail_id;
        }
        if (!($post instanceof WP_Post) || $post->post_type !== self::POST_TYPE_EVENT) {
            return $thumbnail_id;
        }
        if (is_admin() && !wp_doing_ajax()) {
            return $thumbnail_id;
        }
        $placeholder = self::get_placeholder_attachment_id();
        return $placeholder > 0 ? $placeholder : $thumbnail_id;
    }

    /**
     * Attachment ID of event-placeholder.jpeg (or a saved setting).
     *
     * @return int
     */
    public static function get_placeholder_attachment_id() {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $cached = 0;

        if (class_exists('Azure_Settings')) {
            $saved = (int) Azure_Settings::get_setting(self::PLACEHOLDER_SETTING, 0);
            if ($saved > 0 && function_exists('get_post_type') && get_post_type($saved) === 'attachment') {
                $cached = $saved;
                return $cached;
            }
        }

        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) {
            return $cached;
        }

        $like = '%' . $wpdb->esc_like(self::PLACEHOLDER_FILENAME);
        $id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta}
             WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s
             ORDER BY post_id DESC LIMIT 1",
            $like
        ));
        if ($id > 0) {
            $cached = $id;
            if (class_exists('Azure_Settings')
                && !(int) Azure_Settings::get_setting(self::PLACEHOLDER_SETTING, 0)
            ) {
                Azure_Settings::update_setting(self::PLACEHOLDER_SETTING, $id);
            }
        }

        return $cached;
    }

    /**
     * Sanitize a list of media-library attachment IDs.
     *
     * @param mixed $raw Post meta, posted array, or comma-separated string.
     * @return int[]
     */
    public static function normalize_attachment_ids($raw) {
        if (is_string($raw) && $raw !== '') {
            $raw = preg_split('/[\s,]+/', $raw);
        }
        if (!is_array($raw)) {
            return array();
        }
        $ids = array();
        foreach ($raw as $value) {
            $id = (int) $value;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
    }

    /**
     * Media-library files the event page lists: the curated IDs, then the
     * event's child attachments, minus the featured image. Same set as
     * Azure_PTSA_Meetings::get_event_attachments() so the editor can see and
     * remove everything the page shows.
     *
     * @param int $post_id
     * @return int[]
     */
    public static function listed_attachment_ids($post_id) {
        $post_id  = (int) $post_id;
        $featured = (int) get_post_thumbnail_id($post_id);
        $ids      = self::normalize_attachment_ids(get_post_meta($post_id, '_pta_event_attachment_ids', true));
        $children = get_children(array(
            'post_parent' => $post_id,
            'post_type'   => 'attachment',
            'post_status' => 'inherit',
            'numberposts' => 50,
            'orderby'     => 'menu_order title',
            'order'       => 'ASC',
            'fields'      => 'ids',
        ));
        if (is_array($children)) {
            $ids = self::normalize_attachment_ids(array_merge($ids, array_map('intval', $children)));
        }
        return array_values(array_filter($ids, function ($id) use ($featured) {
            return $id !== $featured;
        }));
    }

    /**
     * IDs that were listed before the save but not submitted with it.
     *
     * @param int[] $before
     * @param int[] $submitted
     * @return int[]
     */
    public static function removed_attachment_ids($before, $submitted) {
        return array_values(array_diff(
            self::normalize_attachment_ids($before),
            self::normalize_attachment_ids($submitted)
        ));
    }

    /**
     * In-person location label: structured venue post, then free-text.
     *
     * @param int $post_id
     * @return string
     */
    public static function get_in_person_location($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return '';
        }
        $venue_id = (int) get_post_meta($post_id, '_EventVenueID', true);
        if ($venue_id > 0) {
            $block = self::get_venue_block($venue_id);
            if (is_array($block) && !empty($block['name'])) {
                return (string) $block['name'];
            }
        }
        return trim((string) get_post_meta($post_id, '_EventVenue', true));
    }

    /**
     * Find a Teams / Zoom / Google Meet / Webex / etc. URL on an event.
     *
     * Lookup order (first match wins):
     *   1) Dedicated meta key `_pta_online_meeting_url` (Outlook sync
     *      writes Graph onlineMeeting.joinUrl here; editors can also
     *      set it on the Event Details metabox).
     *   2) The post body / excerpt — both <a href> and bare-text URLs.
     *   3) The `_EventURL` meta (TEC's "Event Website").
     *   4) The venue display name and venue post body (Outlook sometimes
     *      stores the meeting URL as the location string).
     *
     * Only known meeting-provider hostnames are returned. Generic URLs
     * land elsewhere on the page (Website, body content) and shouldn't
     * be promoted to a "Join meeting" button.
     *
     * @param int $post_id pta_event (or tribe_events) post ID.
     * @return string URL, or '' if no meeting link found.
     */
    public static function extract_online_meeting_url($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return '';
        }

        // 1) Manually-curated meta — the source of truth if present.
        $manual = (string) get_post_meta($post_id, '_pta_online_meeting_url', true);
        if ($manual !== '') {
            $manual = esc_url_raw($manual);
            if ($manual) { return $manual; }
        }

        // Collect every plausible URL source from the post + venue and
        // run it through the meeting-host filter. Bare-text URLs (from
        // Outlook's body) are picked up by the second regex; <a href=>
        // links survive the body strip via the first regex.
        $candidates = array(
            (string) get_post_field('post_content', $post_id),
            (string) get_post_field('post_excerpt', $post_id),
            (string) get_post_meta($post_id, '_EventURL',   true),
            (string) get_post_meta($post_id, '_EventVenue', true),
        );
        $venue_id = (int) get_post_meta($post_id, '_EventVenueID', true);
        if ($venue_id > 0) {
            $candidates[] = (string) get_the_title($venue_id);
            $candidates[] = (string) get_post_field('post_content', $venue_id);
            $candidates[] = (string) get_post_meta($venue_id, '_VenueURL',     true);
            $candidates[] = (string) get_post_meta($venue_id, '_VenueAddress', true);
        }

        $urls = array();
        foreach ($candidates as $text) {
            if ($text === '') { continue; }
            $decoded = html_entity_decode($text, ENT_QUOTES, get_bloginfo('charset'));

            // <a href="..."> links survive even when the rest of the
            // HTML is stripped by wp_strip_all_tags() upstream.
            if (preg_match_all("~href=[\"'](https?://[^\"']+)[\"']~i", $decoded, $m)) {
                foreach ($m[1] as $u) { $urls[] = $u; }
            }

            // Bare-text URLs (Outlook body pastes the join link inline).
            $plain = wp_strip_all_tags($decoded);
            if (preg_match_all('~https?://[^\s<>"\']+~i', $plain, $m2)) {
                foreach ($m2[0] as $u) { $urls[] = $u; }
            }
        }

        if (empty($urls)) {
            return '';
        }

        // Normalise (trim trailing punctuation, dedupe) and pick the
        // first known meeting provider.
        $seen = array();
        foreach ($urls as $u) {
            $u = rtrim($u, '.,;:!?)]}');
            $u = esc_url_raw($u);
            if (!$u || isset($seen[$u])) { continue; }
            $seen[$u] = true;

            $host = strtolower((string) wp_parse_url($u, PHP_URL_HOST));
            if ($host === '') { continue; }

            $needles = array(
                'teams.microsoft.com', 'teams.live.com',
                'zoom.us', 'zoomgov.com',
                'meet.google.com',
                'webex.com',
                'gotomeeting.com', 'goto.com',
                'bluejeans.com',
                'skype.com',
                'whereby.com',
            );
            foreach ($needles as $needle) {
                if (strpos($host, $needle) !== false) {
                    return $u;
                }
            }
        }

        return '';
    }

    /**
     * Provider slug for a meeting URL (teams, zoom, meet, …).
     *
     * @param string $url
     * @return string
     */
    public static function online_meeting_provider_slug($url) {
        if (!is_string($url) || $url === '') {
            return 'generic';
        }
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return 'generic';
        }
        if (strpos($host, 'teams.microsoft.com') !== false || strpos($host, 'teams.live.com') !== false) {
            return 'teams';
        }
        if (strpos($host, 'zoom.us') !== false || strpos($host, 'zoomgov.com') !== false) {
            return 'zoom';
        }
        if (strpos($host, 'meet.google.com') !== false) {
            return 'meet';
        }
        if (strpos($host, 'webex.com') !== false) {
            return 'webex';
        }
        if (strpos($host, 'gotomeeting.com') !== false || strpos($host, 'goto.com') !== false) {
            return 'goto';
        }
        if (strpos($host, 'skype.com') !== false) {
            return 'skype';
        }
        return 'generic';
    }

    /**
     * Provider label for a meeting URL ("Teams", "Zoom", etc.) for
     * display next to the Join button. Falls back to "Online meeting"
     * when the provider can't be identified.
     *
     * @param string $url
     * @return string
     */
    public static function online_meeting_provider_label($url) {
        if (!is_string($url) || $url === '') { return ''; }
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if ($host === '') { return __('Online meeting', 'azure-plugin'); }

        $map = array(
            'teams.microsoft.com' => 'Microsoft Teams',
            'teams.live.com'      => 'Microsoft Teams',
            'zoom.us'             => 'Zoom',
            'zoomgov.com'         => 'Zoom (Gov)',
            'meet.google.com'     => 'Google Meet',
            'webex.com'           => 'Webex',
            'gotomeeting.com'     => 'GoToMeeting',
            'goto.com'            => 'GoTo Meeting',
            'bluejeans.com'       => 'BlueJeans',
            'skype.com'           => 'Skype',
            'whereby.com'         => 'Whereby',
        );
        foreach ($map as $needle => $label) {
            if (strpos($host, $needle) !== false) {
                return $label;
            }
        }
        return __('Online meeting', 'azure-plugin');
    }

    /**
     * Monochrome SVG for an icon-only join control. currentColor so themes
     * can tint it.
     *
     * @param string $slug From online_meeting_provider_slug().
     * @return string
     */
    public static function join_meeting_icon_svg($slug) {
        $slug = is_string($slug) ? $slug : 'generic';
        if ($slug === 'teams') {
            return '<svg class="pta-join-meeting-svg" width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
                . '<path fill="currentColor" d="M19.14 7.5h-4.05A4.12 4.12 0 0 0 11.1 4.5a4.1 4.1 0 0 0-4.05 3.15H5.86A2.86 2.86 0 0 0 3 10.51v5.63A2.86 2.86 0 0 0 5.86 19h3.2A3.64 3.64 0 0 0 12.5 21.5h6.64A3.86 3.86 0 0 0 23 17.64V11.36A3.86 3.86 0 0 0 19.14 7.5zM11.1 6.2c.96 0 1.78.64 2.03 1.51H9.07A2.1 2.1 0 0 1 11.1 6.2zM5.86 17.3A1.16 1.16 0 0 1 4.7 16.14v-5.63c0-.64.52-1.16 1.16-1.16h2.05v7.95H5.86zm13.28 2.5h-6.64c-1.18 0-2.14-.96-2.14-2.14V11.36c0-1.18.96-2.14 2.14-2.14h6.64c1.18 0 2.14.96 2.14 2.14v6.28c0 1.18-.96 2.16-2.14 2.16z"/>'
                . '</svg>';
        }
        if ($slug === 'meet') {
            return '<svg class="pta-join-meeting-svg" width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
                . '<path fill="currentColor" d="M17 10.2V7.5A1.5 1.5 0 0 0 15.5 6h-11A1.5 1.5 0 0 0 3 7.5v9A1.5 1.5 0 0 0 4.5 18h11a1.5 1.5 0 0 0 1.5-1.5v-2.7l4 2.7V7.5l-4 2.7z"/>'
                . '</svg>';
        }
        // Zoom, Webex, GoTo, Skype, and unknown providers share a camera.
        return '<svg class="pta-join-meeting-svg" width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
            . '<path fill="currentColor" d="M17 10.5V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2v-3.5l5 3.5V7l-5 3.5z"/>'
            . '</svg>';
    }

    /**
     * Taller-than-wide featured images (flyers, calendar graphics) are shown
     * whole instead of cropped to fill a landscape box.
     *
     * @param int $post_id
     * @return bool
     */
    public static function thumbnail_is_portrait($post_id) {
        if (!function_exists('get_post_thumbnail_id') || !function_exists('wp_get_attachment_metadata')) {
            return false;
        }
        $thumb_id = (int) get_post_thumbnail_id((int) $post_id);
        if ($thumb_id <= 0) {
            return false;
        }
        $meta = wp_get_attachment_metadata($thumb_id);
        $w = is_array($meta) ? (int) ($meta['width'] ?? 0) : 0;
        $h = is_array($meta) ? (int) ($meta['height'] ?? 0) : 0;
        return $w > 0 && $h > $w * 1.05;
    }

    /**
     * Render the standard "Join meeting" control. Returns '' when there is
     * no URL so callers can include it unconditionally.
     *
     * @param int    $post_id pta_event ID.
     * @param string $variant 'inline' (default), 'block', 'icon', or 'compact'.
     * @return string HTML or empty string.
     */
    public static function render_join_meeting_button($post_id, $variant = 'inline') {
        return self::render_join_meeting_markup(self::extract_online_meeting_url($post_id), $variant);
    }

    /**
     * @param string $url
     * @param string $variant 'inline', 'block', 'icon', or 'compact'.
     * @return string HTML or empty string.
     */
    public static function render_join_meeting_markup($url, $variant = 'inline') {
        $url = is_string($url) ? trim($url) : '';
        if ($url === '') {
            return '';
        }
        $label = self::online_meeting_provider_label($url);
        $slug  = self::online_meeting_provider_slug($url);
        if ($variant === 'compact') {
            $aria = sprintf(
                /* translators: %s: meeting provider name, e.g. Microsoft Teams */
                __('Join %s meeting', 'azure-plugin'),
                $label
            );
            return sprintf(
                '<a class="pta-join-meeting pta-join-meeting--compact" href="%s" target="_blank" rel="noopener noreferrer" data-provider="%s" aria-label="%s" title="%s">%s</a>',
                esc_url($url),
                esc_attr($slug),
                esc_attr($aria),
                esc_attr($aria),
                esc_html__('Join', 'azure-plugin')
            );
        }
        if ($variant === 'icon') {
            $aria = sprintf(
                /* translators: %s: meeting provider name, e.g. Microsoft Teams */
                __('Join %s meeting', 'azure-plugin'),
                $label
            );
            return sprintf(
                '<a class="pta-join-meeting pta-join-meeting--icon" href="%s" target="_blank" rel="noopener noreferrer" data-provider="%s" aria-label="%s" title="%s">%s</a>',
                esc_url($url),
                esc_attr($slug),
                esc_attr($aria),
                esc_attr($aria),
                self::join_meeting_icon_svg($slug)
            );
        }
        $cls = $variant === 'block' ? 'pta-join-meeting pta-join-meeting--block'
                                    : 'pta-join-meeting';
        return sprintf(
            '<a class="%s" href="%s" target="_blank" rel="noopener noreferrer" data-provider="%s">'
                . '<span class="pta-join-meeting-icon" aria-hidden="true">&#128249;</span>'
                . '<span class="pta-join-meeting-label">%s</span>'
                . '<span class="pta-join-meeting-provider">%s</span>'
                . '</a>',
            esc_attr($cls),
            esc_url($url),
            esc_attr($label),
            esc_html__('Join meeting', 'azure-plugin'),
            esc_html($label)
        );
    }
}
