<?php
/**
 * AI Connectors Media Library tools: pta_upload_media (base64 and https
 * URL), its capability, file type, size and SSRF rules, what reaches the
 * audit log, and pta_list_media.
 *
 * Run: php tests/test-ai-connectors-media.php
 */

require_once __DIR__ . '/ai-connectors-shim.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-private-storage.php';
require_once AZURE_PLUGIN_PATH . 'includes/class-ai-connectors-module.php';
Azure_AI_Connectors_Module::load();

// ─── WordPress media and HTTP stand-ins ──────────────────────────────

class Media_Test {
    /** @var array<int,object> */
    public static $posts = array();
    public static $next_id = 100;
    public static $meta = array();
    public static $files = array();
    public static $tempfiles = array();
    public static $sideloads = array();
    public static $generated = array();
    public static $queries = array();
    public static $dir = '';

    public static function reset() {
        foreach (array_merge(self::$tempfiles, array_values(self::$files)) as $path) {
            if (is_string($path) && file_exists($path)) {
                unlink($path);
            }
        }
        self::$posts = array();
        self::$next_id = 100;
        self::$meta = array();
        self::$files = array();
        self::$tempfiles = array();
        self::$sideloads = array();
        self::$generated = array();
        self::$queries = array();
        if (self::$dir === '') {
            self::$dir = sys_get_temp_dir() . '/pta-media-test-' . getmypid();
            if (!is_dir(self::$dir)) {
                mkdir(self::$dir);
            }
        }
        self::add_post(50, 'post', 'Spring fair');
        self::add_post(51, 'post', 'Someone else\'s post');
    }

    public static function add_post($id, $type, $title, array $extra = array()) {
        self::$posts[$id] = (object) array_merge(array(
            'ID' => $id, 'post_type' => $type, 'post_title' => $title, 'post_status' => $type === 'attachment' ? 'inherit' : 'publish',
            'post_mime_type' => '', 'post_parent' => 0, 'post_excerpt' => '', 'post_date' => '2026-12-01 10:00:' . sprintf('%02d', $id % 60),
        ), $extra);
        return self::$posts[$id];
    }

    public static function http($needle, $code, $body, array $headers = array()) {
        WP_Shim::$http_responses[$needle][] = array('code' => $code, 'body' => $body, 'headers' => $headers);
    }
}

function get_post($id) { return Media_Test::$posts[(int) $id] ?? null; }
function get_the_title($post) { return is_object($post) ? $post->post_title : (Media_Test::$posts[(int) $post]->post_title ?? ''); }
function wp_basename($path) { return basename((string) $path); }
function wp_slash($value) { return $value; }
function sanitize_textarea_field($s) { return trim(strip_tags((string) $s)); }
function wp_delete_file($path) { if (file_exists($path)) { unlink($path); } }

function get_allowed_mime_types($user = null) {
    return array(
        'jpg|jpeg|jpe' => 'image/jpeg',
        'png'          => 'image/png',
        'gif'          => 'image/gif',
        'webp'         => 'image/webp',
        'svg'          => 'image/svg+xml',
        'pdf'          => 'application/pdf',
        'doc'          => 'application/msword',
        'docx'         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'txt|asc|c|cc|h|srt' => 'text/plain',
        'csv'          => 'text/csv',
        'mp4|m4v'      => 'video/mp4',
        'zip'          => 'application/zip',
        'htm|html'     => 'text/html',
        'js'           => 'application/javascript',
    );
}
function wp_check_filetype($filename, $mimes = null) {
    foreach ((array) ($mimes ?? get_allowed_mime_types()) as $ext_preg => $type) {
        if (preg_match('!\.(' . $ext_preg . ')$!i', (string) $filename, $m)) {
            return array('ext' => strtolower($m[1]), 'type' => $type);
        }
    }
    return array('ext' => false, 'type' => false);
}
/** Like core: the extension must be allowed and the content must really be that type. */
function wp_check_filetype_and_ext($file, $filename, $mimes = null) {
    $wp = wp_check_filetype($filename, $mimes);
    if (!$wp['type']) {
        return array('ext' => false, 'type' => false, 'proper_filename' => false);
    }
    $real = (new finfo(FILEINFO_MIME_TYPE))->file($file);
    $ok = strpos($wp['type'], 'image/') === 0 || $wp['type'] === 'application/pdf' ? $real === $wp['type'] : strpos((string) $real, 'text/') === 0 || $real === $wp['type'];
    return $ok ? $wp + array('proper_filename' => false) : array('ext' => false, 'type' => false, 'proper_filename' => false);
}
function wp_tempnam($filename = '') {
    $path = tempnam(sys_get_temp_dir(), 'pta');
    Media_Test::$tempfiles[] = $path;
    return $path;
}
function wp_handle_sideload(&$file, $overrides = false) {
    Media_Test::$sideloads[] = array('file' => $file, 'overrides' => $overrides);
    $check = wp_check_filetype_and_ext($file['tmp_name'], $file['name'], $overrides['mimes'] ?? null);
    if (!$check['type']) {
        return array('error' => 'Sorry, you are not allowed to upload this file type.');
    }
    $dest = Media_Test::$dir . '/' . $file['name'];
    rename($file['tmp_name'], $dest);
    return array('file' => $dest, 'url' => 'https://example.test/wp-content/uploads/2026/12/' . $file['name'], 'type' => $check['type']);
}
function wp_insert_attachment($att, $file, $parent = 0, $wp_error = false) {
    $id = Media_Test::$next_id++;
    Media_Test::add_post($id, 'attachment', $att['post_title'], array(
        'post_mime_type' => $att['post_mime_type'], 'post_parent' => (int) $parent, 'post_excerpt' => $att['post_excerpt'],
        'post_author' => $att['post_author'], 'guid' => $att['guid'],
    ));
    Media_Test::$files[$id] = $file;
    return $id;
}
function wp_generate_attachment_metadata($id, $file) {
    Media_Test::$generated[] = $id;
    $meta = array('filesize' => filesize($file));
    $size = @getimagesize($file);
    if ($size) {
        $meta += array('width' => $size[0], 'height' => $size[1], 'sizes' => array('thumbnail' => array('file' => 'thumb.png')));
    }
    return $meta;
}
function wp_update_attachment_metadata($id, $meta) { Media_Test::$meta[$id] = $meta; return true; }
function wp_get_attachment_metadata($id) { return Media_Test::$meta[$id] ?? false; }
function get_attached_file($id) { return Media_Test::$files[$id] ?? false; }
function wp_get_attachment_url($id) {
    return isset(Media_Test::$files[$id]) ? 'https://example.test/wp-content/uploads/2026/12/' . basename(Media_Test::$files[$id]) : false;
}

/** Core rejects private, loopback and link-local hosts and odd ports. */
function wp_http_validate_url($url) {
    $host = (string) parse_url($url, PHP_URL_HOST);
    if ($host === '' || $host === 'localhost') {
        return false;
    }
    if (filter_var($host, FILTER_VALIDATE_IP) && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return false;
    }
    $port = parse_url($url, PHP_URL_PORT);
    return ($port === null || in_array($port, array(80, 443, 8080), true)) ? $url : false;
}
function wp_safe_remote_get($url, $args = array()) {
    $response = WP_Shim::http($url, $args);
    if (!is_wp_error($response) && !empty($args['stream'])) {
        $body = (string) $response['body'];
        if (!empty($args['limit_response_size'])) {
            $body = substr($body, 0, (int) $args['limit_response_size']);
        }
        file_put_contents($args['filename'], $body);
        $response['body'] = '';
    }
    return $response;
}
class WP_Http {
    public static function make_absolute_url($maybe_relative, $url) {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $maybe_relative)) {
            return $maybe_relative;
        }
        $p = parse_url($url);
        return $p['scheme'] . '://' . $p['host'] . '/' . ltrim($maybe_relative, '/');
    }
}
class WP_Query {
    public $posts = array();
    public $found_posts = 0;
    public $max_num_pages = 0;
    public function __construct(array $args) {
        Media_Test::$queries[] = $args;
        $items = array_values(array_filter(Media_Test::$posts, function ($p) use ($args) {
            if ($p->post_type !== $args['post_type']) {
                return false;
            }
            if (isset($args['post_parent']) && (int) $p->post_parent !== (int) $args['post_parent']) {
                return false;
            }
            if (!empty($args['post_mime_type'])) {
                $ok = false;
                foreach ((array) $args['post_mime_type'] as $mime) {
                    $ok = $ok || strpos($p->post_mime_type, $mime) === 0;
                }
                if (!$ok) {
                    return false;
                }
            }
            return $args['s'] === '' || stripos($p->post_title, $args['s']) !== false;
        }));
        usort($items, function ($a, $b) { return $b->ID <=> $a->ID; });
        $this->found_posts = count($items);
        $this->max_num_pages = (int) ceil(count($items) / $args['posts_per_page']);
        $this->posts = array_slice($items, ($args['paged'] - 1) * $args['posts_per_page'], $args['posts_per_page']);
    }
}

// ─── Fixtures ────────────────────────────────────────────────────────

$PNG = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
$PHP = "<?php system(\$_GET['c']); ?>";

$ALL = Azure_AI_Connectors_Policy::scopes();
$READ = array(Azure_AI_Connectors_Policy::SCOPE_READ);

function setup_site() {
    AI_Test::reset();
    Media_Test::reset();
    WP_Shim::$settings = array('enable_ai_connectors' => true);
    AI_Test::add_user(1, array('administrator'), 'admin');
    AI_Test::add_user(2, array('shop_manager'), 'shop');
    AI_Test::add_user(3, array('azuread'), 'entra');
    AI_Test::add_user(4, array('newsletter_editor'), 'writer');
    AI_Test::add_user(5, array('subscriber'), 'parent');
    // Entra user 3 may edit post 50 but not 51; administrators may edit both.
    AI_Test::$meta_caps = function ($cap, $user, array $args) {
        if ($cap !== 'edit_post') {
            return null;
        }
        $post = (int) $args[0];
        return in_array('administrator', $user->roles, true) ? isset(Media_Test::$posts[$post]) : ($user->ID === 3 && $post === 50);
    };
}

function mcp_call($user_id, $name, array $args, array $scopes = null, $method = 'tools/call') {
    $scopes = $scopes === null ? Azure_AI_Connectors_Policy::scopes() : $scopes;
    AI_Test::login($user_id);
    $token = (object) array('id' => 90 + $user_id, 'token_type' => 'pat', 'name' => 'test', 'scope' => implode(' ', $scopes));
    $res = Azure_AI_Connectors_MCP::handle_payload(
        array('jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $method === 'tools/call' ? array('name' => $name, 'arguments' => $args) : array()),
        array('user' => wp_get_current_user(), 'token' => $token, 'scopes' => $scopes, 'client_label' => 'Test client')
    );
    return $res['result'];
}

function upload($user_id, array $args, array $scopes = null) {
    return mcp_call($user_id, 'pta_upload_media', $args, $scopes);
}

function err_text(array $result) {
    return !empty($result['isError']) ? (string) $result['content'][0]['text'] : '';
}

function listed($user_id, array $scopes) {
    $names = array_map(function ($tool) { return $tool['name']; }, mcp_call($user_id, '', array(), $scopes, 'tools/list')['tools']);
    sort($names);
    return $names;
}

function temp_left_behind() {
    foreach (Media_Test::$tempfiles as $path) {
        if (file_exists($path)) {
            return true;
        }
    }
    return false;
}

$t = new TestRunner('AI Connectors media');

// ─── Registration and who gets the tools ─────────────────────────────

setup_site();
$up = Azure_AI_Connectors_Registry::get('pta_upload_media');
$ls = Azure_AI_Connectors_Registry::get('pta_list_media');
$t->check($up && $ls, 'pta_upload_media and pta_list_media are registered');
$t->equals(array('create', array('upload_files'), 'media', 'media'), array($up['kind'], $up['permission'], $up['access'], $up['group']), 'upload is a create tool needing upload_files and the media group');
$t->equals(array('read', array('upload_files'), 'media'), array($ls['kind'], $ls['permission'], $ls['access']), 'list is a read tool needing upload_files and the media group');
$t->check(!Azure_AI_Connectors_Policy::requires_confirm($up), 'uploading is not destructive, so it needs no confirm=true');
$ann = Azure_AI_Connectors_Registry::to_mcp($up)['annotations'];
$t->check($ann['readOnlyHint'] === false && $ann['destructiveHint'] === false && $ann['openWorldHint'] === true, 'upload is annotated as a non-destructive write that can reach the internet');
$t->equals(array('filename'), $up['input_schema']['required'], 'only filename is required');
$t->check(isset($up['input_schema']['properties']['attach_to_post_id'], $up['input_schema']['properties']['alt_text'], $up['input_schema']['properties']['caption'], $up['input_schema']['properties']['title']), 'title, alt_text, caption and attach_to_post_id are accepted');

foreach (array(1 => 'an administrator', 2 => 'a shop manager', 3 => 'an Azure AD user') as $id => $who) {
    $names = listed($id, $ALL);
    $t->check(in_array('pta_upload_media', $names, true) && in_array('pta_list_media', $names, true), $who . ' gets both media tools');
}
foreach (array(4 => 'a role outside the grid', 5 => 'a parent') as $id => $who) {
    $names = listed($id, $ALL);
    $t->check(!in_array('pta_upload_media', $names, true) && !in_array('pta_list_media', $names, true), $who . ' gets no media tools');
}
$ro = listed(3, $READ);
$t->check(in_array('pta_list_media', $ro, true) && !in_array('pta_upload_media', $ro, true), 'a read-only connection can list media but not upload');
$t->check(!empty(err_text(upload(3, array('filename' => 'a.png', 'file' => base64_encode($PNG)), $READ))) && !Media_Test::$sideloads, 'and an upload over it is refused');

$t->check(strpos(err_text(upload(5, array('filename' => 'a.png', 'file' => base64_encode($PNG)))), 'not allowed') !== false && !Media_Test::$sideloads, 'a parent calling the upload tool directly is refused');

Azure_AI_Connectors_Settings::save(array_merge(Azure_AI_Connectors_Settings::get(), array('role_access' => array('newsletter_editor' => array('media')))));
$t->check(!in_array('pta_upload_media', listed(4, $ALL), true), 'ticking media for a role without upload_files grants nothing');
Azure_AI_Connectors_Settings::save(array_merge(Azure_AI_Connectors_Settings::get(), array('role_access' => array('azuread' => array('content')))));
$t->check(strpos(err_text(upload(3, array('filename' => 'a.png', 'file' => base64_encode($PNG)))), 'Your role is not allowed') !== false, 'unticking media takes uploads away from Azure AD users even though they hold upload_files');

// The callback checks upload_files itself as well.
setup_site();
AI_Test::login(4);
$direct = Azure_AI_Connectors_Media_Tools::upload_media(array('filename' => 'a.png', 'file' => base64_encode($PNG)));
$t->check(is_wp_error($direct) && $direct->get_error_code() === 'pta_ai_forbidden', 'the upload callback refuses an account without upload_files on its own');
$t->check(is_wp_error(Azure_AI_Connectors_Media_Tools::list_media(array())), 'so does the list callback');

// ─── Base64 upload ───────────────────────────────────────────────────

setup_site();
$res = upload(3, array('filename' => 'spring-fair.png', 'file' => base64_encode($PNG), 'alt_text' => 'Kids at the <b>fair</b>', 'caption' => 'Spring fair 2026'));
$data = $res['structuredContent'] ?? array();
$t->check(empty($res['isError']), 'an Azure AD user can upload a PNG as base64', err_text($res));
$t->equals(100, $data['id'] ?? null, 'it returns the attachment id');
$t->equals('https://example.test/wp-content/uploads/2026/12/spring-fair.png', $data['url'] ?? null, 'and its URL');
$t->equals('image/png', $data['mime_type'] ?? null, 'and its mime type');
$t->equals(strlen($PNG), $data['size'] ?? null, 'and its size in bytes');
$t->equals(array(1, 1), array($data['width'] ?? null, $data['height'] ?? null), 'and image dimensions');
$t->equals('spring-fair', $data['title'] ?? null, 'the title defaults to the file name without extension');
$t->equals('Kids at the fair', $data['alt_text'] ?? null, 'alt text is saved, sanitised');
$t->equals('Spring fair 2026', $data['caption'] ?? null, 'the caption is saved');
$t->equals(0, $data['attached_to'] ?? null, 'it is not attached to anything by default');
$t->equals(array(100), Media_Test::$generated, 'attachment metadata and thumbnails are generated');
$t->check(isset(Media_Test::$meta[100]['sizes']['thumbnail']), 'and saved');
$t->equals(3, (int) Media_Test::$posts[100]->post_author, 'the uploader is the connected user');
$ov = Media_Test::$sideloads[0]['overrides'];
$t->check($ov['test_form'] === false && $ov['test_size'] === true && $ov['test_type'] === true, 'wp_handle_sideload checks size and type');
$t->check(!in_array('image/svg+xml', $ov['mimes'], true) && !in_array('text/html', $ov['mimes'], true) && !in_array('application/javascript', $ov['mimes'], true) && !in_array('video/mp4', $ov['mimes'], true) && !in_array('application/zip', $ov['mimes'], true), 'with a mime list that leaves out SVG, HTML, scripts, video and archives');
$t->check(in_array('image/jpeg', $ov['mimes'], true) && in_array('application/pdf', $ov['mimes'], true) && in_array('application/msword', $ov['mimes'], true) && in_array('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $ov['mimes'], true) && in_array('text/csv', $ov['mimes'], true), 'and keeps images, PDF and office documents');
$t->check(!temp_left_behind(), 'no temporary file is left behind');

$res = upload(3, array('filename' => 'logo.png', 'file' => 'data:image/png;base64,' . chunk_split(base64_encode($PNG), 20), 'title' => 'School logo'));
$t->check(empty($res['isError']) && $res['structuredContent']['title'] === 'School logo', 'a data: URI with line breaks is accepted, and title is used', err_text($res));

$res = upload(1, array('filename' => 'minutes.pdf', 'file' => base64_encode($PDF)));
$t->check(empty($res['isError']) && $res['structuredContent']['mime_type'] === 'application/pdf', 'an administrator can upload a PDF', err_text($res));

// ─── Attaching to a post ─────────────────────────────────────────────

setup_site();
$res = upload(3, array('filename' => 'a.png', 'file' => base64_encode($PNG), 'attach_to_post_id' => 50));
$t->check(empty($res['isError']) && $res['structuredContent']['attached_to'] === 50, 'a file can be attached to a post the user can edit', err_text($res));
$t->equals(50, (int) Media_Test::$posts[100]->post_parent, 'the attachment\'s parent is that post');
$before = count(Media_Test::$sideloads);
$res = upload(3, array('filename' => 'a.png', 'file' => base64_encode($PNG), 'attach_to_post_id' => 51));
$t->check(strpos(err_text($res), 'cannot edit that item') !== false, 'attaching to a post the user cannot edit is refused');
$t->equals($before, count(Media_Test::$sideloads), 'and nothing is uploaded');
$res = upload(3, array('filename' => 'a.png', 'file' => base64_encode($PNG), 'attach_to_post_id' => 999));
$t->check(strpos(err_text($res), 'No post, page or product') !== false, 'attaching to a missing post is refused');
$res = upload(1, array('filename' => 'a.png', 'file' => base64_encode($PNG), 'attach_to_post_id' => 100));
$t->check(strpos(err_text($res), 'No post, page or product') !== false, 'a file cannot be attached to another attachment');
$res = upload(1, array('filename' => 'a.png', 'file' => base64_encode($PNG), 'attach_to_post_id' => 51));
$t->check(empty($res['isError']), 'an administrator can attach to any post');

// ─── Arguments, names, types and sizes ───────────────────────────────

setup_site();
$t->check(strpos(err_text(upload(3, array('filename' => 'a.png'))), 'either file') !== false, 'neither file nor url is refused');
$t->check(strpos(err_text(upload(3, array('filename' => 'a.png', 'file' => base64_encode($PNG), 'url' => 'https://cdn.example.org/a.png'))), 'not both') !== false, 'both file and url is refused');
$t->check(strpos(err_text(upload(3, array('file' => base64_encode($PNG)))), 'filename') !== false, 'filename is required');
$t->check(strpos(err_text(upload(3, array('filename' => 'noextension', 'file' => base64_encode($PNG)))), 'extension') !== false, 'a filename without an extension is refused');
$t->check(strpos(err_text(upload(3, array('filename' => '.png', 'file' => base64_encode($PNG)))), 'extension') !== false, 'a dot-file name is refused');
$res = upload(3, array('filename' => '../../wp-config/../evil\\photo.png', 'file' => base64_encode($PNG)));
$t->check(empty($res['isError']) && $res['structuredContent']['filename'] === 'photo.png', 'directory parts are stripped from the filename', err_text($res));
$t->equals('photo.png', Media_Test::$sideloads[0]['file']['name'], 'only the base name reaches wp_handle_sideload');

$before = count(Media_Test::$sideloads);
foreach (array('shell.php', 'page.html', 'logo.svg', 'clip.mp4', 'site.zip', 'app.js', 'photo.png.php') as $bad) {
    $t->check(strpos(err_text(upload(1, array('filename' => $bad, 'file' => base64_encode($PNG)))), 'not allowed') !== false, $bad . ' is refused, even for an administrator');
}
$t->equals($before, count(Media_Test::$sideloads), 'refused types never reach wp_handle_sideload');

$res = upload(1, array('filename' => 'photo.png', 'file' => base64_encode($PHP)));
$t->check(strpos(err_text($res), 'does not match') !== false, 'PHP code named photo.png is refused because its content is not a PNG');
$res = upload(1, array('filename' => 'report.pdf', 'file' => base64_encode($PNG)));
$t->check(strpos(err_text($res), 'does not match') !== false, 'a PNG named .pdf is refused');
$t->check(!temp_left_behind(), 'refused files leave no temporary file behind');

$t->check(strpos(err_text(upload(1, array('filename' => 'a.png', 'file' => 'not base64!!'))), 'not valid base64') !== false, 'invalid base64 is refused');
$t->check(!empty(upload(1, array('filename' => 'a.png', 'file' => '===='))['isError']), 'base64 that decodes to nothing is refused');

AI_Test::$filters['pta_ai_connectors_media_max_bytes'] = function () { return 40; };
$before = count(Media_Test::$posts);
$res = upload(1, array('filename' => 'a.png', 'file' => base64_encode($PNG)));
$t->check(strpos(err_text($res), 'upload limit of 40B') !== false, 'a file over the upload limit is refused', err_text($res));
$t->equals($before, count(Media_Test::$posts), 'and no attachment is created');
$res = upload(1, array('filename' => 'a.txt', 'file' => base64_encode(str_repeat('a', 40))));
$t->check(empty($res['isError']), 'a file exactly at the limit is accepted', err_text($res));
unset(AI_Test::$filters['pta_ai_connectors_media_max_bytes']);
$t->equals(256 * 1024 * 1024, Azure_AI_Connectors_Media_Tools::max_bytes(), 'the limit is wp_max_upload_size()');

// ─── URL upload ──────────────────────────────────────────────────────

setup_site();
Media_Test::http('cdn.example.org/flyer.pdf', 200, $PDF, array('content-length' => (string) strlen($PDF)));
$res = upload(3, array('filename' => 'flyer.pdf', 'url' => 'https://cdn.example.org/flyer.pdf?sig=SECRETTOKEN123'));
$t->check(empty($res['isError']) && $res['structuredContent']['mime_type'] === 'application/pdf', 'a PDF can be uploaded from an https URL', err_text($res));
$t->equals(strlen($PDF), $res['structuredContent']['size'] ?? null, 'with its size');
$args = WP_Shim::$http_calls[0]['args'];
$t->check($args['timeout'] === 20 && $args['redirection'] === 0 && $args['reject_unsafe_urls'] === true, 'the download uses a timeout, follows no redirects by itself and rejects unsafe URLs');
$t->equals(256 * 1024 * 1024 + 1, $args['limit_response_size'], 'and stops reading past the upload limit');
$t->check($args['stream'] === true && in_array($args['filename'], Media_Test::$tempfiles, true), 'and streams to a temporary file');

$calls = count(WP_Shim::$http_calls);
foreach (array(
    'http://cdn.example.org/a.png'        => 'plain http',
    'ftp://cdn.example.org/a.png'         => 'ftp',
    'file:///etc/passwd'                  => 'file://',
    'https://127.0.0.1/a.png'             => 'loopback',
    'https://10.0.0.5/a.png'              => 'a private address',
    'https://169.254.169.254/latest/meta-data' => 'the cloud metadata address',
    'https://localhost/a.png'             => 'localhost',
    'https://cdn.example.org:2375/a.png'  => 'an unusual port',
    'https://user:pw@cdn.example.org/a.png' => 'a URL with credentials',
) as $url => $what) {
    $t->check(strpos(err_text(upload(1, array('filename' => 'a.png', 'url' => $url))), 'public https') !== false, $what . ' is refused');
}
$t->equals($calls, count(WP_Shim::$http_calls), 'refused URLs are never requested');

Media_Test::http('one.example.org/start', 302, '', array('location' => 'https://two.example.org/photo.png'));
Media_Test::http('two.example.org/photo.png', 200, $PNG);
$res = upload(1, array('filename' => 'photo.png', 'url' => 'https://one.example.org/start'));
$t->check(empty($res['isError']) && $res['structuredContent']['mime_type'] === 'image/png', 'an https redirect is followed', err_text($res));

foreach (array(
    'http://two.example.org/photo.png' => 'to plain http',
    'https://192.168.1.10/photo.png'   => 'to a private address',
) as $target => $what) {
    WP_Shim::$http_responses = array();
    Media_Test::http('bounce.example.org', 301, '', array('location' => $target));
    Media_Test::http('two.example.org', 200, $PNG);
    Media_Test::http('192.168.1.10', 200, $PNG);
    $calls = count(WP_Shim::$http_calls);
    $t->check(strpos(err_text(upload(1, array('filename' => 'photo.png', 'url' => 'https://bounce.example.org/x'))), 'redirected to an address that is not public https') !== false, 'a redirect ' . $what . ' is refused');
    $t->equals($calls + 1, count(WP_Shim::$http_calls), 'and the redirect target is never requested');
}

WP_Shim::$http_responses = array();
Media_Test::http('loop.example.org', 302, '', array('location' => 'https://loop.example.org/again'));
$t->check(strpos(err_text(upload(1, array('filename' => 'a.png', 'url' => 'https://loop.example.org/a'))), 'too many times') !== false, 'redirect loops stop');
$t->equals(Azure_AI_Connectors_Media_Tools::MAX_REDIRECTS + 1, count(array_filter(WP_Shim::$http_calls, function ($c) { return strpos($c['url'], 'loop.example.org') !== false; })), 'after ' . Azure_AI_Connectors_Media_Tools::MAX_REDIRECTS . ' redirects');

Media_Test::http('gone.example.org', 404, 'Not found');
$res = upload(1, array('filename' => 'a.png', 'url' => 'https://gone.example.org/a.png?token=SECRETTOKEN123'));
$t->check(strpos(err_text($res), 'HTTP 404') !== false && strpos(err_text($res), 'SECRETTOKEN123') === false, 'a 404 is reported without repeating the URL');
WP_Shim::$http_responses['down.example.org'][] = new WP_Error('http_request_failed', 'cURL error 28 for https://down.example.org/a.png?token=SECRETTOKEN123');
$res = upload(1, array('filename' => 'a.png', 'url' => 'https://down.example.org/a.png?token=SECRETTOKEN123'));
$t->check(strpos(err_text($res), 'Could not download') !== false && strpos(err_text($res), 'SECRETTOKEN123') === false, 'a network failure is reported without the URL or its token');
Media_Test::http('empty.example.org', 200, '');
$t->check(strpos(err_text(upload(1, array('filename' => 'a.png', 'url' => 'https://empty.example.org/a.png'))), 'empty') !== false, 'an empty download is refused');
Media_Test::http('fake.example.org', 200, $PHP);
$t->check(strpos(err_text(upload(1, array('filename' => 'a.png', 'url' => 'https://fake.example.org/a.png'))), 'does not match') !== false, 'downloaded content is type-checked too');

AI_Test::$filters['pta_ai_connectors_media_max_bytes'] = function () { return 40; };
Media_Test::http('big.example.org', 200, $PNG);
$t->check(strpos(err_text(upload(1, array('filename' => 'a.png', 'url' => 'https://big.example.org/a.png'))), 'upload limit') !== false, 'a download over the limit is refused');
Media_Test::http('liar.example.org', 200, 'small', array('content-length' => '999999'));
$t->check(strpos(err_text(upload(1, array('filename' => 'a.txt', 'url' => 'https://liar.example.org/a.txt'))), 'upload limit') !== false, 'a declared Content-Length over the limit is refused');
unset(AI_Test::$filters['pta_ai_connectors_media_max_bytes']);
$t->check(!temp_left_behind(), 'failed downloads leave no temporary file behind');

// ─── Nothing sensitive is logged ─────────────────────────────────────

$audit = $GLOBALS['wpdb']->get_results('SELECT * FROM wp_azure_ai_audit');
$summaries = implode("\n", array_map(function ($r) { return $r->args_summary . ' ' . $r->message; }, $audit));
$t->check(in_array('pta_upload_media', array_column($audit, 'tool'), true), 'uploads are audited');
$t->check(strpos($summaries, 'SECRETTOKEN123') === false && strpos($summaries, 'sig=') === false && strpos($summaries, 'token=') === false, 'URL query strings (signed tokens) never reach the audit log');
$t->check(strpos($summaries, 'https://cdn.example.org/flyer.pdf') !== false, 'but the URL without its query is recorded');
setup_site();
upload(3, array('filename' => 'spring-fair.png', 'file' => base64_encode($PNG)));
$row = $GLOBALS['wpdb']->get_results('SELECT * FROM wp_azure_ai_audit')[0];
$t->check(strpos($row->args_summary, substr(base64_encode($PNG), 0, 12)) === false, 'file contents never reach the audit log');
$t->check(strpos($row->args_summary, '"file":"[' . strlen(base64_encode($PNG)) . ' chars]"') !== false, 'only their length is recorded');
$t->check(strpos($row->args_summary, 'spring-fair.png') !== false, 'the filename is recorded');
$t->check(!WP_Shim::$logs, 'nothing is written to the plugin log');

// ─── Listing ─────────────────────────────────────────────────────────

setup_site();
upload(3, array('filename' => 'fair-photo.png', 'file' => base64_encode($PNG), 'attach_to_post_id' => 50, 'alt_text' => 'Fair'));
upload(3, array('filename' => 'minutes.pdf', 'file' => base64_encode($PDF)));
upload(3, array('filename' => 'budget.csv', 'file' => base64_encode("item,amount\nBooks,10\n")));
$res = mcp_call(2, 'pta_list_media', array());
$items = $res['structuredContent']['items'] ?? array();
$t->check(empty($res['isError']), 'a shop manager can list media', err_text($res));
$t->equals(array(102, 101, 100), array_column($items, 'id'), 'newest first');
$t->equals(3, $res['structuredContent']['total'], 'with a total');
$t->equals(array('id', 'title', 'filename', 'url', 'mime_type', 'size', 'alt_text', 'caption', 'attached_to', 'date', 'width', 'height'), array_keys($items[2]), 'items carry id, URL, type, size, alt text and dimensions');
$q = Media_Test::$queries[0];
$t->check($q['post_type'] === 'attachment' && $q['post_status'] === 'inherit' && $q['orderby'] === 'date' && $q['order'] === 'DESC', 'it queries attachments by date');
$t->equals(array(101), array_column(mcp_call(2, 'pta_list_media', array('type' => 'pdf'))['structuredContent']['items'], 'id'), 'type=pdf lists PDFs');
$t->equals(array(100), array_column(mcp_call(2, 'pta_list_media', array('type' => 'image'))['structuredContent']['items'], 'id'), 'type=image lists images');
$t->equals(array(102), array_column(mcp_call(2, 'pta_list_media', array('type' => 'document'))['structuredContent']['items'], 'id'), 'type=document lists office and text files');
$t->equals(array(100), array_column(mcp_call(2, 'pta_list_media', array('attached_to' => 50))['structuredContent']['items'], 'id'), 'attached_to filters by post');
$t->equals(array(102, 101), array_column(mcp_call(2, 'pta_list_media', array('attached_to' => 0))['structuredContent']['items'], 'id'), 'attached_to=0 lists unattached files');
$t->equals(array(101), array_column(mcp_call(2, 'pta_list_media', array('search' => 'minutes'))['structuredContent']['items'], 'id'), 'search matches titles');
$paged = mcp_call(2, 'pta_list_media', array('per_page' => 2, 'page' => 2))['structuredContent'];
$t->check($paged['items'][0]['id'] === 100 && $paged['page'] === 2 && $paged['pages'] === 2, 'it paginates');
$t->check(!empty(mcp_call(2, 'pta_list_media', array('per_page' => 500))['isError']), 'per_page is capped at 100');
$t->check(strpos(err_text(mcp_call(5, 'pta_list_media', array())), 'not allowed') !== false, 'a parent cannot list media');

// ─── Skill file ──────────────────────────────────────────────────────

setup_site();
AI_Test::login(3);
$skill = Azure_AI_Connectors_Skill::render(wp_get_current_user());
$t->check(strpos($skill, "### Media Library\n") !== false, 'the skill file has a Media Library section');
$t->check(strpos($skill, '`pta_upload_media` (create; needs upload_files, role access "Media Library: list and upload files"):') !== false, 'it lists pta_upload_media with its permission and role access');
$t->check(strpos($skill, '`pta_list_media` (read; needs upload_files, role access "Media Library: list and upload files"):') !== false, 'and pta_list_media');
$t->check(strpos($skill, '7. Upload files with `pta_upload_media`') !== false, 'the rules explain how to upload');

Media_Test::reset();
rmdir(Media_Test::$dir);

exit($t->finish() > 0 ? 1 : 0);
