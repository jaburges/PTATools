<?php
/**
 * AI Connectors Media Library tools: list recent attachments and upload a
 * file (base64 or a public https URL) as a new attachment.
 *
 * Uploads go through wp_handle_sideload with an explicit mime list, so
 * only images, PDFs and common office documents are accepted even for
 * accounts with unfiltered_upload, and the file's real content must match
 * its extension (wp_check_filetype_and_ext). URL downloads use
 * wp_safe_remote_get, follow at most MAX_REDIRECTS https redirects that
 * are each re-validated, and stop at the site's upload size limit.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Azure_AI_Connectors_Media_Tools {

    const FETCH_TIMEOUT = 20;
    const MAX_REDIRECTS = 3;

    const DOCUMENT_MIMES = array(
        'application/pdf',
        'application/msword',
        'application/vnd.ms-excel',
        'application/vnd.ms-powerpoint',
        'application/rtf',
        'text/plain',
        'text/csv',
    );
    const DOCUMENT_MIME_PREFIXES = array(
        'application/vnd.openxmlformats-officedocument.',
        'application/vnd.oasis.opendocument.',
    );

    /** pta_list_media type filter => post_mime_type. */
    const LIST_TYPES = array(
        'image'    => 'image',
        'pdf'      => 'application/pdf',
        'document' => array(
            'application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint', 'application/rtf',
            'text/plain', 'text/csv',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/vnd.oasis.opendocument.text',
            'application/vnd.oasis.opendocument.spreadsheet',
            'application/vnd.oasis.opendocument.presentation',
        ),
    );

    public static function register() {
        $r = 'Azure_AI_Connectors_Registry';
        $P = 'Azure_AI_Connectors_Policy';
        $self = __CLASS__;

        $r::register('pta_list_media', array(
            'group'        => 'media',
            'title'        => 'List Media Library files',
            'description'  => 'Files in the Media Library, newest first, with id, URL, type, size and alt text. Filter by search text, type or the post they are attached to. Use the ids for product images or in page content.',
            'kind'         => $P::KIND_READ,
            'permission'   => array('upload_files'),
            'access'       => 'media',
            'input_schema' => array('type' => 'object', 'properties' => array(
                'search'      => array('type' => 'string', 'maxLength' => 200),
                'type'        => array('type' => 'string', 'enum' => array('any', 'image', 'pdf', 'document'), 'description' => 'Default any.'),
                'attached_to' => array('type' => 'integer', 'minimum' => 0, 'description' => 'Only files attached to this post or page id; 0 for unattached files.'),
                'per_page'    => array('type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Default 20.'),
                'page'        => array('type' => 'integer', 'minimum' => 1),
            )),
            'callback'     => array($self, 'list_media'),
        ));
        $r::register('pta_upload_media', array(
            'group'        => 'media',
            'title'        => 'Upload a file to the Media Library',
            'description'  => 'Add an image, PDF or office document to the Media Library from base64 data (file) or a public https URL (url); send exactly one. Thumbnails are generated as for a wp-admin upload. Returns the new attachment id, URL, type and size. Files over the site\'s upload limit, other file types, and files whose content does not match their extension are refused.',
            'kind'         => $P::KIND_CREATE,
            'permission'   => array('upload_files'),
            'access'       => 'media',
            'open_world'   => true,
            'input_schema' => array('type' => 'object', 'required' => array('filename'), 'properties' => array(
                'file'               => array('type' => 'string', 'description' => 'File content, base64-encoded. A data: URI prefix is allowed.'),
                'url'                => array('type' => 'string', 'maxLength' => 2048, 'description' => 'Public https:// URL to download the file from.'),
                'filename'           => array('type' => 'string', 'maxLength' => 200, 'description' => 'File name with extension, e.g. spring-fair.jpg.'),
                'title'              => array('type' => 'string', 'maxLength' => 300),
                'alt_text'           => array('type' => 'string', 'maxLength' => 500, 'description' => 'Alternative text for images.'),
                'caption'            => array('type' => 'string', 'maxLength' => 1000),
                'attach_to_post_id'  => array('type' => 'integer', 'minimum' => 1, 'description' => 'Attach the file to this post, page or product. Needs permission to edit it.'),
            )),
            'callback'     => array($self, 'upload_media'),
        ));
    }

    // ─── Rules ───────────────────────────────────────────────────────

    /**
     * WordPress's allowed mime types for this user, narrowed to images
     * (no SVG), PDFs and common documents.
     *
     * @return array<string,string> extension regex => mime
     */
    public static function allowed_mimes() {
        $out = array();
        foreach ((array) get_allowed_mime_types() as $exts => $mime) {
            if (self::mime_allowed((string) $mime)) {
                $out[$exts] = $mime;
            }
        }
        return (array) apply_filters('pta_ai_connectors_media_mimes', $out);
    }

    public static function mime_allowed($mime) {
        if (strpos($mime, 'image/') === 0) {
            return $mime !== 'image/svg+xml';
        }
        if (in_array($mime, self::DOCUMENT_MIMES, true)) {
            return true;
        }
        foreach (self::DOCUMENT_MIME_PREFIXES as $prefix) {
            if (strpos($mime, $prefix) === 0) {
                return true;
            }
        }
        return false;
    }

    public static function max_bytes() {
        return max(0, (int) apply_filters('pta_ai_connectors_media_max_bytes', (int) wp_max_upload_size()));
    }

    /** Base name only, sanitised; '' when nothing usable is left. */
    public static function clean_filename($name) {
        $name = str_replace('\\', '/', (string) $name);
        $name = basename($name);
        $name = preg_replace('/[\x00-\x1f\x7f]/', '', $name);
        $name = sanitize_file_name($name);
        $name = ltrim((string) $name, '.');
        return $name;
    }

    public static function is_https_url($url) {
        $parts = parse_url((string) $url);
        return is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && !empty($parts['host'])
            && !isset($parts['user'])
            && !isset($parts['pass']);
    }

    // ─── Tools ───────────────────────────────────────────────────────

    public static function list_media(array $args) {
        if (!current_user_can('upload_files')) {
            return new WP_Error('pta_ai_forbidden', 'You cannot use the Media Library.');
        }
        $per_page = (int) ($args['per_page'] ?? 20);
        $page = (int) ($args['page'] ?? 1);
        $query_args = array(
            'post_type'           => 'attachment',
            'post_status'         => 'inherit',
            's'                   => (string) ($args['search'] ?? ''),
            'posts_per_page'      => $per_page,
            'paged'               => $page,
            'orderby'             => 'date',
            'order'               => 'DESC',
            'ignore_sticky_posts' => true,
        );
        $type = (string) ($args['type'] ?? 'any');
        if (isset(self::LIST_TYPES[$type])) {
            $query_args['post_mime_type'] = self::LIST_TYPES[$type];
        }
        if (isset($args['attached_to'])) {
            $query_args['post_parent'] = (int) $args['attached_to'];
        }
        $query = new WP_Query($query_args);
        $items = array();
        foreach ((array) $query->posts as $post) {
            $items[] = self::summary($post);
        }
        return array(
            'items' => $items,
            'total' => (int) $query->found_posts,
            'page'  => $page,
            'pages' => (int) $query->max_num_pages,
        );
    }

    public static function upload_media(array $args) {
        if (!current_user_can('upload_files')) {
            return new WP_Error('pta_ai_forbidden', 'You cannot upload files.');
        }

        $post_id = (int) ($args['attach_to_post_id'] ?? 0);
        if ($post_id) {
            $parent = get_post($post_id);
            if (!$parent || $parent->post_type === 'attachment') {
                return new WP_Error('pta_ai_not_found', 'No post, page or product with id ' . $post_id . '.');
            }
            if (!current_user_can('edit_post', $post_id)) {
                return new WP_Error('pta_ai_forbidden', 'You cannot edit that item, so you cannot attach files to it.');
            }
        }

        $has_file = isset($args['file']) && $args['file'] !== '';
        $has_url = isset($args['url']) && $args['url'] !== '';
        if ($has_file === $has_url) {
            return new WP_Error('pta_ai_bad_args', 'Send either file (base64) or url, not both.');
        }

        $filename = self::clean_filename($args['filename'] ?? '');
        if ($filename === '' || strpos($filename, '.') === false) {
            return new WP_Error('pta_ai_bad_args', 'filename needs a name and an extension, e.g. flyer.pdf.');
        }
        $mimes = self::allowed_mimes();
        $guess = wp_check_filetype($filename, $mimes);
        if (empty($guess['ext']) || empty($guess['type'])) {
            return new WP_Error('pta_ai_bad_type', 'That file type is not allowed. Upload an image, PDF or office document.');
        }

        $max = self::max_bytes();
        self::load_wp_media();
        $tmp = wp_tempnam($filename);
        if (!$tmp) {
            return new WP_Error('pta_ai_upload_failed', 'Could not create a temporary file.');
        }

        $written = $has_file ? self::write_base64((string) $args['file'], $tmp, $max) : self::download((string) $args['url'], $tmp, $max);
        if (is_wp_error($written)) {
            self::cleanup($tmp);
            return $written;
        }

        $check = wp_check_filetype_and_ext($tmp, $filename, $mimes);
        if (empty($check['ext']) || empty($check['type'])) {
            self::cleanup($tmp);
            return new WP_Error('pta_ai_bad_type', 'The file content does not match an allowed type for ' . $filename . '.');
        }
        if (!empty($check['proper_filename'])) {
            $filename = self::clean_filename($check['proper_filename']);
        }

        $file_array = array('name' => $filename, 'tmp_name' => $tmp, 'type' => $check['type'], 'error' => 0, 'size' => filesize($tmp));
        $file = wp_handle_sideload($file_array, array('test_form' => false, 'test_size' => true, 'test_type' => true, 'mimes' => $mimes));
        if (!is_array($file) || isset($file['error'])) {
            self::cleanup($tmp);
            return new WP_Error('pta_ai_upload_failed', 'WordPress refused the file: ' . (is_array($file) ? (string) $file['error'] : 'unknown error') . '.');
        }

        $title = isset($args['title']) ? sanitize_text_field($args['title']) : '';
        if ($title === '') {
            $title = sanitize_text_field(preg_replace('/\.[^.]+$/', '', wp_basename($file['file'])));
        }
        $attachment = array(
            'post_mime_type' => $file['type'],
            'guid'           => $file['url'],
            'post_parent'    => $post_id,
            'post_title'     => $title,
            'post_content'   => '',
            'post_excerpt'   => isset($args['caption']) ? sanitize_textarea_field($args['caption']) : '',
            'post_status'    => 'inherit',
            'post_author'    => get_current_user_id(),
        );
        $id = wp_insert_attachment(wp_slash($attachment), $file['file'], $post_id, true);
        if (is_wp_error($id) || !$id) {
            wp_delete_file($file['file']);
            return is_wp_error($id) ? $id : new WP_Error('pta_ai_upload_failed', 'The attachment could not be saved.');
        }
        $meta = wp_generate_attachment_metadata($id, $file['file']);
        if (is_array($meta)) {
            wp_update_attachment_metadata($id, $meta);
        }
        if (isset($args['alt_text'])) {
            update_post_meta($id, '_wp_attachment_image_alt', sanitize_text_field($args['alt_text']));
        }

        return self::summary(get_post($id)) + array(
            'edit_link' => admin_url('post.php?post=' . (int) $id . '&action=edit'),
        );
    }

    // ─── Helpers ─────────────────────────────────────────────────────

    /** @return true|WP_Error */
    private static function write_base64($data, $tmp, $max) {
        if (preg_match('/^data:[^,]{0,200};base64,/i', $data, $m)) {
            $data = substr($data, strlen($m[0]));
        }
        $data = preg_replace('/\s+/', '', $data);
        if (strlen($data) > (int) ceil($max / 3) * 4 + 4) {
            return self::too_large($max);
        }
        $bytes = base64_decode($data, true);
        if ($bytes === false) {
            return new WP_Error('pta_ai_bad_args', 'file is not valid base64.');
        }
        if ($bytes === '') {
            return new WP_Error('pta_ai_bad_args', 'The file is empty.');
        }
        if (strlen($bytes) > $max) {
            return self::too_large($max);
        }
        if (file_put_contents($tmp, $bytes) !== strlen($bytes)) {
            return new WP_Error('pta_ai_upload_failed', 'Could not write the temporary file.');
        }
        return true;
    }

    /**
     * Download to $tmp. Error messages never include the URL, which may
     * carry a signed token in its query string.
     *
     * @return true|WP_Error
     */
    private static function download($url, $tmp, $max) {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if (!self::is_https_url($url) || !wp_http_validate_url($url)) {
                return new WP_Error('pta_ai_bad_url', $hop === 0
                    ? 'url must be a public https:// address.'
                    : 'The URL redirected to an address that is not public https.');
            }
            $response = wp_safe_remote_get($url, array(
                'timeout'             => self::FETCH_TIMEOUT,
                'redirection'         => 0,
                'reject_unsafe_urls'  => true,
                'limit_response_size' => $max + 1,
                'stream'              => true,
                'filename'            => $tmp,
                'user-agent'          => 'PTA Tools AI Connectors',
            ));
            if (is_wp_error($response)) {
                return new WP_Error('pta_ai_fetch_failed', 'Could not download the file (' . $response->get_error_code() . ').');
            }
            $code = (int) wp_remote_retrieve_response_code($response);
            if (in_array($code, array(301, 302, 303, 307, 308), true)) {
                $location = (string) wp_remote_retrieve_header($response, 'location');
                if ($location === '') {
                    return new WP_Error('pta_ai_fetch_failed', 'The URL redirected without a destination.');
                }
                $url = class_exists('WP_Http') ? WP_Http::make_absolute_url($location, $url) : $location;
                continue;
            }
            if ($code !== 200) {
                return new WP_Error('pta_ai_fetch_failed', 'The URL answered HTTP ' . $code . '.');
            }
            $declared = (int) wp_remote_retrieve_header($response, 'content-length');
            clearstatcache(true, $tmp);
            $size = file_exists($tmp) ? (int) filesize($tmp) : 0;
            if ($declared > $max || $size > $max) {
                return self::too_large($max);
            }
            if ($size === 0) {
                return new WP_Error('pta_ai_fetch_failed', 'The URL returned an empty file.');
            }
            return true;
        }
        return new WP_Error('pta_ai_fetch_failed', 'The URL redirected too many times.');
    }

    private static function too_large($max) {
        return new WP_Error('pta_ai_too_large', 'The file is larger than this site\'s upload limit of ' . size_format($max) . '.');
    }

    private static function cleanup($tmp) {
        if (is_string($tmp) && $tmp !== '' && file_exists($tmp)) {
            wp_delete_file($tmp);
        }
    }

    private static function summary($post) {
        $id = (int) $post->ID;
        $meta = wp_get_attachment_metadata($id);
        $meta = is_array($meta) ? $meta : array();
        $path = get_attached_file($id);
        $size = isset($meta['filesize']) ? (int) $meta['filesize'] : (($path && file_exists($path)) ? (int) filesize($path) : 0);
        $out = array(
            'id'          => $id,
            'title'       => get_the_title($post),
            'filename'    => $path ? wp_basename($path) : '',
            'url'         => (string) wp_get_attachment_url($id),
            'mime_type'   => (string) $post->post_mime_type,
            'size'        => $size,
            'alt_text'    => (string) get_post_meta($id, '_wp_attachment_image_alt', true),
            'caption'     => (string) $post->post_excerpt,
            'attached_to' => (int) $post->post_parent,
            'date'        => (string) $post->post_date,
        );
        if (isset($meta['width'], $meta['height'])) {
            $out['width'] = (int) $meta['width'];
            $out['height'] = (int) $meta['height'];
        }
        return $out;
    }

    /** The file and image helpers live in wp-admin and are not loaded for REST requests. */
    private static function load_wp_media() {
        foreach (array(
            'wp_handle_sideload'              => 'file.php',
            'wp_generate_attachment_metadata' => 'image.php',
        ) as $function => $file) {
            if (!function_exists($function)) {
                require_once ABSPATH . 'wp-admin/includes/' . $file;
            }
        }
    }
}
