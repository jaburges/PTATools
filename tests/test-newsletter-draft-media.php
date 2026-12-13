<?php
/**
 * Run: php tests/test-newsletter-draft-media.php
 * Also test emitted headers: REDIRECT_STATUS=200 REQUEST_METHOD=GET SCRIPT_FILENAME="$PWD/tests/test-newsletter-draft-media.php" php-cgi
 * No network, real Media Library, or newsletter database required.
 */

require_once __DIR__ . '/wp-shim.php';
require_once dirname(__DIR__) . '/Azure Plugin/includes/class-newsletter-draft-media.php';

class Azure_Newsletter_Draft_Store {
    public static $reads = array();
    public static $row;

    public static function get($id) {
        self::$reads[] = $id;
        return self::$row;
    }
}

function current_user_can($cap) { return !empty($GLOBALS['caps'][$cap]); }
function sanitize_text_field($text) { return trim(strip_tags($text)); }
function wp_slash($value) { return addslashes($value); }
function wp_safe_remote_get($url, $args) {
    $args['reject_unsafe_urls'] = true;
    return WP_Shim::http($url, $args);
}
function wp_tempnam($name) {
    return $GLOBALS['temp_files'][] = tempnam(sys_get_temp_dir(), 'nl-media-');
}
function wp_delete_file($path) { unlink($path); }
function wp_generate_attachment_metadata() {}
function wp_get_image_editor($path, $args) {
    return $GLOBALS['decode_error'] ?? new stdClass();
}
function media_handle_sideload($file, $parent) {
    $GLOBALS['imports'][] = array($file['name'], $parent, file_get_contents($file['tmp_name']));
    return $GLOBALS['import_result'];
}
function wp_get_attachment_url($id) { return $GLOBALS['attachment_url']; }
function wp_delete_attachment($id, $force) { $GLOBALS['deleted'][] = array($id, $force); }
function wp_get_upload_dir() { return wp_upload_dir(); }
function wp_die($message, $title, $args) { throw new RuntimeException($message, $args['response']); }
function nocache_headers() { $GLOBALS['no_cache'] = true; }
function wp_kses($html, $tags, $protocols) {
    // Observe the actual allowlist and distinguish filtered output from raw HTML.
    $GLOBALS['filter_args'] = array($html, $tags, $protocols);
    return '<table><tr><td>[test_token]</td></tr></table>';
}

// Keep output buffered so the final successful preview can send headers and exit.
ob_start();
$t = new TestRunner('Newsletter draft media');
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC';
$bytes = base64_decode($png);
$fields = array('filename' => 'feature.png', 'alt' => '  <b>School play</b>  ');
$remote = $fields + array('url' => 'https://images.example.test/feature.png');
$encoded = $fields + array('base64' => $png);
$caps = array('pta_newsletter_edit' => true, 'upload_files' => true);
$imports = $temp_files = $deleted = array();
$import_result = 42;
$attachment_url = 'https://example.test/wp-content/uploads/feature.png';
WP_Shim::$settings['enable_newsletter'] = true;

foreach (array_keys($caps) as $cap) {
    $caps[$cap] = false;
    $error = Azure_Newsletter_Draft_Media::upload($remote);
    $t->equals(403, $error->get_error_data()['status'], "upload requires $cap");
    $caps[$cap] = true;
}
WP_Shim::$settings['enable_newsletter'] = false;
$t->check(is_wp_error(Azure_Newsletter_Draft_Media::upload($remote)), 'disabled module denies uploads');
WP_Shim::$settings['enable_newsletter'] = true;

foreach (array(
    'no source' => $fields,
    'two sources' => $remote + $encoded,
    'invalid base64' => array('base64' => $png . '!') + $fields,
    'oversized base64' => array('base64' => str_repeat('A', 7 * 1024 * 1024)) + $fields,
    'non-string source' => array('url' => array()) + $fields,
    'file URL' => array('url' => 'file:///example.png') + $fields,
    'blank sanitized alt' => array('alt' => '<br>') + $remote,
    'missing filename' => array('alt' => 'Image', 'base64' => $png),
    'path' => array('filename' => '../feature.png') + $remote,
    'double extension' => array('filename' => 'feature.php.png') + $remote,
    'non-raster extension' => array('filename' => 'feature.svg') + $remote,
    'disguised SVG' => array('base64' => base64_encode('<svg></svg>')) + $fields,
    'extension mismatch' => array('filename' => 'feature.jpg') + $encoded,
    'excessive width' => array('base64' => base64_encode(substr_replace($bytes, pack('N', 6001), 16, 4))) + $fields,
    'excessive pixels' => array('base64' => base64_encode(substr_replace($bytes, pack('NN', 4000, 4000), 16, 8))) + $fields,
) as $label => $args) {
    $t->check(is_wp_error(Azure_Newsletter_Draft_Media::upload($args)), "rejects $label");
}
unset($args);
$t->equals(array(), WP_Shim::$http_calls, 'invalid and unauthorized inputs never start a download');
$t->equals(array(), $temp_files, 'invalid inputs do not reach the image decoder');

WP_Shim::on_request('feature.png', 302, '');
WP_Shim::on_request('feature.png', 200, str_pad($bytes, 5 * 1024 * 1024 + 1));
WP_Shim::on_request('feature.png', 200, $bytes);
$t->check(is_wp_error(Azure_Newsletter_Draft_Media::upload($remote)), 'refuses redirect responses');
$t->check(is_wp_error(Azure_Newsletter_Draft_Media::upload($remote)), 'refuses oversized binary response');
$t->check(is_wp_error(Azure_Newsletter_Draft_Media::upload(array('url' => 'https://no-stub.test/') + $fields)), 'handles HTTP errors');
$http = WP_Shim::$http_calls[0]['args'];
$t->check(!empty($http['reject_unsafe_urls']), 'uses WP safe HTTP API');
$t->equals(0, $http['redirection'], 'does not follow redirects');
$t->equals(5 * 1024 * 1024 + 1, $http['limit_response_size'], 'bounds network reads and detects truncation');
$t->equals(false, $http['decompress'], 'disables expansion of compressed responses');
$decode_error = new WP_Error('decode', 'Failed to decode');
$t->check(is_wp_error(Azure_Newsletter_Draft_Media::upload($encoded)), 'rejects decoder errors despite valid header');
unset($decode_error);
$t->equals(array(), $imports, 'failed validation never reaches the Media Library');

$expected = array('image_id' => 42, 'image_url' => $attachment_url, 'alt' => 'School play');
foreach (array('URL' => $remote, 'base64' => $encoded) as $label => $args) {
    $t->equals($expected, Azure_Newsletter_Draft_Media::upload($args), "$label returns sanitized attachment details");
    $t->equals(array('feature.png', 0, $bytes), end($imports), "$label imports the image unattached");
    $t->equals('School play', get_post_meta(42, '_wp_attachment_image_alt', true), "$label persists alt text");
}
$import_result = new WP_Error('sideload', 'Import failed');
$t->equals($import_result, Azure_Newsletter_Draft_Media::upload($encoded), 'returns Media Library errors');
$import_result = 45;
$attachment_url = false;
$t->check(is_wp_error(Azure_Newsletter_Draft_Media::upload($encoded)), 'missing attachment URL fails the import');
$t->equals(array(array(45, true)), $deleted, 'rolls back only the incomplete attachment');
$t->equals(array(), array_filter($temp_files, 'file_exists'), 'temporary files cleaned on success and failure');

function preview_status() {
    try {
        Azure_Newsletter_Draft_Media::preview();
    } catch (RuntimeException $e) {
        return $e->getCode();
    }
    return 200;
}

Azure_Newsletter_Draft_Media::init();
$url = Azure_Newsletter_Draft_Media::preview_url(7);
$t->equals('https://example.test/wp-admin/admin-post.php?action=azure_newsletter_draft_preview&id=7', $url, 'authenticated preview URL has no token');
parse_str(parse_url($url, PHP_URL_QUERY), $_GET);
$_SERVER['REQUEST_METHOD'] = 'GET';
$caps['pta_newsletter_edit'] = false;
$t->equals(403, preview_status(), 'preview requires newsletter edit access');
$caps = array('pta_newsletter_edit' => true);
WP_Shim::$settings['enable_newsletter'] = false;
$t->equals(403, preview_status(), 'preview requires the newsletter module');
WP_Shim::$settings['enable_newsletter'] = true;
$_SERVER['REQUEST_METHOD'] = 'POST';
$t->equals(405, preview_status(), 'preview only accepts GET');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET['id'] = '7invalid';
$t->equals(404, preview_status(), 'malformed id does not select a draft');
$t->equals(array(), Azure_Newsletter_Draft_Store::$reads, 'denials happen before fetching content');
$_GET['id'] = '7';
Azure_Newsletter_Draft_Store::$row = new WP_Error('missing', 'No issue');
$t->equals(404, preview_status(), 'store error does not disclose content');
foreach (array('scheduled', 'sending', 'sent', '') as $status) {
    Azure_Newsletter_Draft_Store::$row = array('status' => $status);
    $t->equals(404, preview_status(), "denies non-draft status '$status'");
}

$raw = '<script>test()</script><table><tr><td>[test_token]</td></tr></table>';
Azure_Newsletter_Draft_Store::$row = array('status' => 'draft', 'content_html' => $raw);
ob_start();
register_shutdown_function(function () use ($t, $raw) {
    $output = ob_get_clean();
    $t->equals(7, end(Azure_Newsletter_Draft_Store::$reads), 'reads the requested draft');
    $t->check(!empty($GLOBALS['no_cache']), 'disables caching');
    if (PHP_SAPI !== 'cli') {
        $headers = headers_list();
        $t->check(in_array('Referrer-Policy: no-referrer', $headers, true), 'does not disclose the preview URL');
        $t->check(in_array('X-Content-Type-Options: nosniff', $headers, true), 'disables MIME sniffing');
        $t->check(in_array("Content-Security-Policy: sandbox; default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'; style-src 'unsafe-inline'; img-src https://example.test/wp-content/uploads/", $headers, true), 'sandboxes draft HTML and limits image requests to the uploads directory');
    }
    list($html, $tags, $protocols) = $GLOBALS['filter_args'];
    $t->equals($raw, $html, 'stored HTML reaches KSES without shortcode expansion');
    $t->equals(array('http', 'https'), $protocols, 'limits URL protocols');
    $t->check(isset($tags['table'], $tags['img']['src'], $tags['style']), 'preserves email layout and imagery');
    $t->check(!array_intersect(array('script', 'iframe', 'form', 'meta', 'base', 'object'), array_keys($tags))
        && !isset($tags['a']['href']) && !isset($tags['img']['onerror']), 'excludes active content and navigation');
    $t->check(strpos($output, '[test_token]') !== false && strpos($output, '<script>') === false, 'outputs only filtered markup');
    exit($t->finish() === 0 ? 0 : 1);
});
Azure_Newsletter_Draft_Media::preview();
