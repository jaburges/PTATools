<?php
/**
 * Media Library imports and a read-only, authenticated newsletter draft preview.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Azure_Newsletter_Draft_Media {
    private const PREVIEW_ACTION = 'azure_newsletter_draft_preview';
    private const MAX_BYTES = 5 * 1024 * 1024;
    private const IMAGE_TYPES = array(
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
    );

    public static function init() {
        add_action('admin_post_' . self::PREVIEW_ACTION, array(__CLASS__, 'preview'));
    }

    public static function preview_url($id) {
        return admin_url('admin-post.php?action=' . self::PREVIEW_ACTION . '&id=' . (int) $id);
    }

    /** No bearer token: opening this link requires the viewer's own WordPress session. */
    public static function preview() {
        if (!current_user_can('pta_newsletter_edit') || !Azure_Settings::is_module_enabled('newsletter')) {
            wp_die('Newsletter preview is not available.', '', array('response' => 403));
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            wp_die('Use GET to preview a newsletter.', '', array('response' => 405));
        }

        $id = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        $row = $id ? Azure_Newsletter_Draft_Store::get($id) : null;
        if (!is_array($row) || ($row['status'] ?? '') !== 'draft') {
            wp_die('Newsletter draft not found.', '', array('response' => 404));
        }

        // Never run the sender, shortcodes, tracking, or the_content filters. Keep
        // the email layout, but omit link destinations, forms, frames and scripts.
        $attrs = array_fill_keys(explode(' ', 'id class style title align valign width height bgcolor dir'), true);
        $tags = array_fill_keys(explode(' ', 'body div span center p br hr h1 h2 h3 h4 h5 h6 a strong b em i u s small sup sub blockquote ul ol li thead tbody tfoot tr td th'), $attrs);
        $tags['table'] = $attrs + array('border' => true, 'cellpadding' => true, 'cellspacing' => true, 'role' => true);
        $tags['td'] += array('colspan' => true, 'rowspan' => true);
        $tags['img'] = $attrs + array('src' => true, 'alt' => true, 'border' => true);
        $tags['style'] = array('type' => true);
        $html = wp_kses((string) ($row['content_html'] ?? ''), $tags, array('http', 'https'));

        // Limit all image loads (including CSS backgrounds) to the uploads
        // directory. Do not allow arbitrary tracking pixels or admin requests.
        $uploads = rtrim(wp_get_upload_dir()['baseurl'] ?? '', '/');
        $images = preg_match('~^https?://[a-z0-9.-]+(:[0-9]+)?/[a-z0-9_./%-]+$~iD', $uploads)
            ? $uploads . '/' : "'none'";
        if (headers_sent()) {
            wp_die('Cannot display a sandboxed preview.', '', array('response' => 500));
        }
        nocache_headers();
        header('Content-Type: text/html; charset=UTF-8');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox; default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'; style-src 'unsafe-inline'; img-src " . $images);
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
        echo $html;
        exit;
    }

    /**
     * The draft write coordinator owns revision checks, snapshots and auditing.
     * A newsletter ID is not a WP post ID: leave this attachment unattached.
     *
     * @return array|WP_Error
     */
    public static function upload(array $args) {
        if (!current_user_can('pta_newsletter_edit') || !current_user_can('upload_files')
            || !Azure_Settings::is_module_enabled('newsletter')) {
            return new WP_Error('pta_ai_forbidden', 'You cannot upload newsletter images.', array('status' => 403));
        }

        $name = $args['filename'] ?? '';
        $alt = $args['alt'] ?? '';
        if (!is_string($name) || strlen($name) > 200 || strpbrk($name, "/\\\0") !== false
            || !is_string($alt) || strlen($alt) > 1000) {
            return new WP_Error('pta_ai_bad_args', 'Provide a filename and alt text.');
        }
        $name = sanitize_file_name($name);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $alt = trim(sanitize_text_field($alt));
        if ($alt === '' || !isset(self::IMAGE_TYPES[$ext]) || substr_count($name, '.') !== 1 || $name[0] === '.') {
            return new WP_Error('pta_ai_bad_args', 'Use a JPEG, PNG, GIF or WebP filename and nonempty alt text.');
        }

        $bytes = self::image_bytes($args, min(self::MAX_BYTES, wp_max_upload_size()));
        if (is_wp_error($bytes)) {
            return $bytes;
        }
        // Bound decoded dimensions before handing the file to a full image decoder.
        $info = @getimagesizefromstring($bytes);
        if (!$info || $info['mime'] !== self::IMAGE_TYPES[$ext] || !$info[0] || !$info[1]
            || max($info[0], $info[1]) > 6000 || $info[0] * $info[1] > 12000000) {
            return new WP_Error('pta_ai_bad_args', 'Image must match its extension and fit within 6000 pixels per side and 12 megapixels.');
        }

        if (!function_exists('wp_tempnam')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if (!function_exists('wp_generate_attachment_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
        if (!function_exists('media_handle_sideload')) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
        }
        $tmp = wp_tempnam($name);
        if (!$tmp) {
            return new WP_Error('pta_ai_upload_failed', 'Cannot create a temporary file.');
        }
        try {
            if (file_put_contents($tmp, $bytes) !== strlen($bytes)) {
                return new WP_Error('pta_ai_upload_failed', 'Cannot write the temporary image.');
            }
            // A recognizable image header alone does not mean the file decodes.
            if (is_wp_error(wp_get_image_editor($tmp, array('mime_type' => $info['mime'])))) {
                return new WP_Error('pta_ai_bad_args', 'WordPress could not decode this image.');
            }
            $file = array('name' => $name, 'tmp_name' => $tmp, 'size' => strlen($bytes), 'error' => 0);
            $id = media_handle_sideload($file, 0);
        } finally {
            if (is_file($tmp)) {
                wp_delete_file($tmp);
            }
        }
        if (is_wp_error($id)) {
            return $id;
        }
        $url = wp_get_attachment_url($id);
        if (!$url || (!update_post_meta($id, '_wp_attachment_image_alt', wp_slash($alt))
            && get_post_meta($id, '_wp_attachment_image_alt', true) !== $alt)) {
            wp_delete_attachment($id, true);
            return new WP_Error('pta_ai_upload_failed', 'Could not save the newsletter image and alt text.');
        }
        return array('image_id' => (int) $id, 'image_url' => $url, 'alt' => $alt);
    }

    private static function image_bytes(array $args, $limit) {
        $url = $args['url'] ?? '';
        $base64 = $args['base64'] ?? '';
        if (!is_string($url) || !is_string($base64) || (($url === '') === ($base64 === ''))) {
            return new WP_Error('pta_ai_bad_args', 'Provide exactly one of url or base64.');
        }
        if ($url !== '') {
            if (strlen($url) > 4096 || !preg_match('~^https?://~i', $url)) {
                return new WP_Error('pta_ai_bad_args', 'Provide an HTTP or HTTPS image URL.');
            }
            // WP validates the destination. An extra byte distinguishes a full
            // response at the limit from an oversized one truncated by WP.
            $response = wp_safe_remote_get($url, array(
                'timeout' => 10,
                'redirection' => 0,
                'limit_response_size' => $limit + 1,
                'decompress' => false,
                'headers' => array('Accept-Encoding' => 'identity'),
            ));
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                return new WP_Error('pta_ai_upload_failed', 'Could not download the image.');
            }
            $bytes = wp_remote_retrieve_body($response);
        } else {
            if (strlen($base64) > 4 * (int) ceil($limit / 3)) {
                return new WP_Error('pta_ai_bad_args', 'Encoded image exceeds the upload limit.');
            }
            $bytes = base64_decode($base64, true);
        }
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > $limit) {
            return new WP_Error('pta_ai_bad_args', 'Provide a valid image within the upload limit of ' . $limit . ' bytes.');
        }
        return $bytes;
    }
}
