<?php
/**
 * Per-role wp-admin sidebar visibility. Preferences never grant access.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_Admin_Menu_Customizer {

    const OPTION = 'azure_admin_menu_visibility';
    const CATALOG_OPTION = 'azure_admin_menu_catalog_ids';
    const CAP = 'access_pta_tools';
    const ID_SEP = '::';

    /** @var array|null Snapshot of $menu/$submenu before hides are applied. */
    public static $catalog = null;

    private static $instance = null;

    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        self::ensure_capabilities();
        add_action('admin_menu', array($this, 'snapshot_menu'), 9998);
        // WordPress still needs the submenu to resolve and authorize direct
        // links after admin_menu. Hide preferences only before menu rendering.
        add_action('admin_head', array($this, 'apply_hidden_items'), 1);
        add_action('wp_ajax_azure_save_admin_menu_visibility', array($this, 'ajax_save'));
    }

    /** WordPress does not grant custom caps to administrators automatically. */
    public static function ensure_capabilities() {
        if (!function_exists('get_role')) {
            return;
        }
        $role = get_role('administrator');
        if ($role && !$role->has_cap(self::CAP)) {
            $role->add_cap(self::CAP);
        }
    }

    public static function user_can_use_pta_tools($user_id = null) {
        if ($user_id === null) {
            return current_user_can('manage_options') || current_user_can(self::CAP);
        }
        return user_can($user_id, 'manage_options') || user_can($user_id, self::CAP);
    }

    /**
     * IDs that must stay visible for administrators so they cannot
     * hide the last path into this editor.
     *
     * @return string[]
     */
    public static function locked_ids() {
        return array(
            'azure-plugin',
            'azure-plugin' . self::ID_SEP . 'azure-plugin-system',
            'azure-plugin' . self::ID_SEP . 'azure-plugin-system-menu',
            'azure-plugin' . self::ID_SEP . 'azure-plugin-access',
        );
    }

    /**
     * @param array $menu    WordPress $menu
     * @param array $submenu WordPress $submenu
     * @return array<int,array{id:string,label:string,capability:string,children:array}>
     */
    public static function catalog_from_globals($menu, $submenu) {
        $tree = array();
        if (!is_array($menu)) {
            return $tree;
        }
        foreach ($menu as $item) {
            if (!is_array($item) || empty($item[2])) {
                continue;
            }
            $slug = (string) $item[2];
            $classes = isset($item[4]) ? (string) $item[4] : '';
            if (strpos($classes, 'wp-menu-separator') !== false || strpos($slug, 'separator') === 0) {
                continue;
            }
            $label = self::clean_label(isset($item[0]) ? $item[0] : '');
            if ($label === '') {
                continue;
            }
            $node = array(
                'id' => $slug,
                'label' => $label,
                'capability' => (string) ($item[1] ?? ''),
                'children' => array(),
            );
            if (is_array($submenu) && !empty($submenu[$slug]) && is_array($submenu[$slug])) {
                foreach ($submenu[$slug] as $sub) {
                    if (!is_array($sub) || empty($sub[2])) {
                        continue;
                    }
                    $sub_label = self::clean_label(isset($sub[0]) ? $sub[0] : '');
                    if ($sub_label === '') {
                        continue;
                    }
                    $child_slug = self::normalize_slug((string) $sub[2]);
                    if (strpos($child_slug, 'azure-menu-heading-') === 0) {
                        continue; // Section labels are not navigable menu items.
                    }
                    $node['children'][] = array(
                        'id' => $slug . self::ID_SEP . $child_slug,
                        'parent' => $slug,
                        'slug' => $child_slug,
                        'label' => $sub_label,
                        'capability' => (string) ($sub[1] ?? ''),
                    );
                }
            }
            $tree[] = $node;
        }
        return $tree;
    }

    /**
     * Stable ID for a submenu slug. Customize links carry the current
     * page in ?return=, and some slugs arrive HTML-encoded, so the raw
     * slug differs from page to page.
     */
    public static function normalize_slug($slug) {
        $slug = html_entity_decode((string) $slug, ENT_QUOTES, 'UTF-8');
        $q = strpos($slug, '?');
        if ($q === false) {
            return $slug;
        }
        $parts = array_filter(explode('&', substr($slug, $q + 1)), function ($part) {
            return $part !== '' && strpos($part, 'return=') !== 0;
        });
        $base = substr($slug, 0, $q);
        return $parts ? $base . '?' . implode('&', $parts) : $base;
    }

    public static function clean_label($html) {
        $text = is_string($html) ? $html : '';
        $text = preg_replace('/<[^>]*>/', '', $text);
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        $text = preg_replace('/\s+/', ' ', $text);
        return trim($text);
    }

    /**
     * Valid checkbox IDs from a catalog tree.
     *
     * @param array $catalog
     * @return string[]
     */
    public static function catalog_ids($catalog) {
        return array_keys(self::catalog_capabilities($catalog));
    }

    private static function catalog_capabilities($catalog) {
        $caps = array();
        foreach ((array) $catalog as $node) {
            if (!empty($node['id'])) {
                $caps[$node['id']] = $node['capability'] ?? '';
            }
            foreach ($node['children'] ?? array() as $child) {
                if (!empty($child['id'])) {
                    $caps[$child['id']] = $child['capability'] ?? '';
                }
            }
        }
        return $caps;
    }

    /**
     * admin_menu does not run on admin-ajax.php. Remember the registered
     * capabilities so save can recheck the role, even if grants changed.
     */
    public static function remember_catalog_ids($catalog) {
        $caps = self::catalog_capabilities($catalog);
        update_option(self::CATALOG_OPTION, array('capabilities' => $caps), false);
        return $caps;
    }

    private static function is_pta_cap($cap) {
        return $cap === self::CAP || strpos($cap, 'pta_') === 0;
    }

    private static function role_can($role, $cap) {
        if (self::is_pta_cap($cap) && class_exists('Azure_PTA_Access')) {
            return Azure_PTA_Access::role_can($role, $cap);
        }
        $wp_role = get_role($role);
        if (!$wp_role) {
            return false;
        }
        // Resolve native meta caps (e.g. customize) without the editor's grants.
        $required = function_exists('map_meta_cap') ? map_meta_cap($cap, 0) : array($cap);
        foreach ($required as $primitive) {
            if ($primitive === 'do_not_allow' || !$wp_role->has_cap($primitive)) {
                return false;
            }
        }
        return true;
    }

    /** WP can retain a parent as a container for an accessible submenu. */
    public static function eligible_ids_for_role($role, array $caps) {
        $grants = array();
        $ids = array();
        foreach ($caps as $id => $cap) {
            if ($cap === '') {
                continue;
            }
            if (!isset($grants[$cap])) {
                $grants[$cap] = self::role_can($role, $cap);
            }
            if ($grants[$cap]) {
                $parent = explode(self::ID_SEP, $id, 2)[0];
                $ids[$parent] = true;
                $ids[$id] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * Only sources granting a link can vote to show it. No preference
     * source (e.g. an individual WP grant) leaves WordPress's default intact.
     * Without a catalog, callers must supply already-eligible roles.
     */
    public static function hidden_for_roles(array $user_roles, array $stored, $can_manage_options, $catalog = null, $user_id = null) {
        $catalog = $catalog ?? self::$catalog;
        $caps = self::catalog_capabilities($catalog);
        // Leave inaccessible entries to WP's own pruning and no-privilege bookkeeping.
        $effective = array_filter($caps, function ($cap) {
            return $cap !== '' && current_user_can($cap);
        });
        $visible = array();
        if ($catalog === null) {
            $ids = array();
            foreach ($user_roles as $role) {
                $ids = array_merge($ids, (array) ($stored[$role]['hidden'] ?? array()));
            }
        }
        foreach ($user_roles as $role) {
            $hidden = array_fill_keys((array) ($stored[$role]['hidden'] ?? array()), true);
            if ($catalog !== null) {
                $ids = self::eligible_ids_for_role($role, $effective);
            }
            foreach ($ids as $id) {
                $parent = explode(self::ID_SEP, $id, 2)[0];
                $visible[$id] = !empty($visible[$id]) || (!isset($hidden[$parent]) && !isset($hidden[$id]));
            }
        }
        if ($user_id && class_exists('Azure_PTA_Access')) {
            foreach ($effective as $id => $cap) {
                if (!self::is_pta_cap($cap)) {
                    continue;
                }
                $parts = explode(self::ID_SEP, $id, 2);
                $vote = Azure_PTA_Access::menu_visibility($user_id, $cap, $parts[1] ?? $parts[0]);
                if ($vote !== null) {
                    $visible[$id] = !empty($visible[$id]) || $vote;
                    // A PTA grant for a child also needs its sidebar container.
                    if ($vote && isset($parts[1])) {
                        $visible[$parts[0]] = true;
                    }
                }
            }
        }
        $hidden = array_keys($visible, false, true);
        if ($can_manage_options) {
            $hidden = array_values(array_diff($hidden, self::locked_ids()));
        }
        return $hidden;
    }

    /**
     * @param string[] $ids
     * @param string[] $valid_ids
     * @param string   $role
     * @return string[]
     */
    public static function sanitize_hidden(array $ids, array $valid_ids, $role) {
        $valid = array_flip($valid_ids);
        $out = array();
        foreach ($ids as $id) {
            $id = (string) $id;
            if ($id !== '' && isset($valid[$id])) {
                $out[] = $id;
            }
        }
        $out = array_values(array_unique($out));
        if ($role === 'administrator') {
            $out = array_values(array_diff($out, self::locked_ids()));
        }
        return $out;
    }

    public function snapshot_menu() {
        global $menu, $submenu;
        self::$catalog = self::catalog_from_globals(
            is_array($menu) ? $menu : array(),
            is_array($submenu) ? $submenu : array()
        );
    }

    public function apply_hidden_items() {
        if (!is_admin() || !function_exists('wp_get_current_user')) {
            return;
        }
        $user = wp_get_current_user();
        if (!$user || empty($user->ID) || !is_array(self::$catalog)) {
            return;
        }
        $hidden = self::hidden_for_roles(
            (array) $user->roles,
            self::stored(),
            current_user_can('manage_options'),
            self::$catalog,
            $user->ID
        );
        foreach ($hidden as $id) {
            $pos = strpos($id, self::ID_SEP);
            if ($pos === false) {
                remove_menu_page($id);
            } else {
                $parent = substr($id, 0, $pos);
                $child = substr($id, $pos + strlen(self::ID_SEP));
                foreach (self::raw_submenu_slugs($parent, $child) as $raw) {
                    remove_submenu_page($parent, $raw);
                }
            }
        }
    }

    /**
     * Raw $submenu slugs under $parent whose normalized form is $child.
     *
     * @return string[]
     */
    public static function raw_submenu_slugs($parent, $child) {
        global $submenu;
        $out = array($child);
        if (!empty($submenu[$parent]) && is_array($submenu[$parent])) {
            foreach ($submenu[$parent] as $sub) {
                if (is_array($sub) && isset($sub[2]) && self::normalize_slug((string) $sub[2]) === $child) {
                    $out[] = (string) $sub[2];
                }
            }
        }
        return array_values(array_unique($out));
    }

    public static function stored() {
        $stored = get_option(self::OPTION, array());
        return is_array($stored) ? $stored : array();
    }

    public static function role_choices() {
        $choices = array();
        if (!function_exists('wp_roles')) {
            return $choices;
        }
        $roles = wp_roles();
        $items = $roles && isset($roles->roles) ? $roles->roles : array();
        foreach ($items as $slug => $data) {
            $choices[$slug] = isset($data['name']) ? translate_user_role($data['name']) : $slug;
        }
        return $choices;
    }

    /** Accept legacy form arrays as well as the editor's JSON lists. */
    private static function posted_ids($field) {
        $ids = wp_unslash($_POST[$field] ?? array());
        if (is_string($ids)) {
            $ids = json_decode($ids, true);
        }
        if (!is_array($ids) || array_filter($ids, 'is_string') !== $ids) {
            wp_send_json_error('Invalid menu selection.');
        }
        return $ids;
    }

    public function ajax_save() {
        check_ajax_referer('azure_plugin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permission denied');
        }
        $role = isset($_POST['role']) ? sanitize_key(wp_unslash($_POST['role'])) : '';
        $roles = self::role_choices();
        if ($role === '' || !isset($roles[$role])) {
            wp_send_json_error('Unknown role');
        }
        $catalog = get_option(self::CATALOG_OPTION, array());
        if (!isset($catalog['capabilities']) || !is_array($catalog['capabilities'])) {
            wp_send_json_error('Reload the menu editor before saving.');
        }
        $valid_ids = self::eligible_ids_for_role($role, $catalog['capabilities']);
        // A disabled child, a filtered row or a plugin missing on this
        // request must not lose a previously saved preference.
        if (isset($_POST['editable'])) {
            $valid_ids = array_intersect($valid_ids, self::posted_ids('editable'));
        }
        $stored = self::stored();
        $previous = (array) ($stored[$role]['hidden'] ?? array());
        $hidden = self::sanitize_hidden(self::posted_ids('hidden'), $valid_ids, $role);
        if (!isset($_POST['editable'])) {
            // Older clients omit every child of an unchecked parent.
            $valid_ids = array_filter($valid_ids, function ($id) use ($hidden) {
                $parts = explode(self::ID_SEP, $id, 2);
                return !isset($parts[1]) || !in_array($parts[0], $hidden, true);
            });
        }
        $retained = array_diff($previous, $valid_ids);
        if ($role === 'administrator') {
            $retained = array_diff($retained, self::locked_ids());
        }
        $hidden = array_values(array_unique(array_merge($hidden, $retained)));
        $stored[$role] = array('hidden' => $hidden);
        update_option(self::OPTION, $stored, false);
        wp_send_json_success(array(
            'role' => $role,
            'hidden' => $hidden,
        ));
    }
}
