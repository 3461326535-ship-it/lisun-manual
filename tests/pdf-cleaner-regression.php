<?php
/**
 * Standalone regression tests for the PDF download, image cleaner and proxy subscription fixes.
 * Run: php tests/pdf-cleaner-regression.php
 *
 * No WordPress, no network, no Chrome. All WP APIs used by the classes are stubbed below.
 */
if (PHP_SAPI !== 'cli') {
    exit;
}

$GLOBALS['t'] = ['pass' => 0, 'fail' => 0];
$GLOBALS['test_root'] = rtrim(sys_get_temp_dir(), '/\\') . '/lisun-regress-' . getmypid();
@mkdir($GLOBALS['test_root'] . '/site', 0777, true);
define('ABSPATH', $GLOBALS['test_root'] . '/site/');

function t_ok($cond, $label) {
    if ($cond) {
        $GLOBALS['t']['pass']++;
        echo "PASS {$label}\n";
    } else {
        $GLOBALS['t']['fail']++;
        echo "FAIL {$label}\n";
    }
    return (bool) $cond;
}
function t_eq($actual, $expected, $label) {
    if ($actual === $expected) {
        return t_ok(true, $label);
    }
    return t_ok(false, $label . ' | got=' . var_export($actual, true) . ' expected=' . var_export($expected, true));
}

/* ------------------------------------------------------------------ WP stubs */

$GLOBALS['options'] = [];
$GLOBALS['transients'] = [];
$GLOBALS['actions'] = [];
$GLOBALS['http_calls'] = [];
$GLOBALS['http_fail'] = false;
$GLOBALS['deleted_attachments'] = [];
$GLOBALS['attachment_urls'] = [];
$GLOBALS['url_to_id'] = [];

class Lisun_Test_Response extends Exception {
    public $kind;
    public $data;
    public function __construct($kind, $data) {
        parent::__construct($kind);
        $this->kind = $kind;
        $this->data = $data;
    }
}

trait Lisun_Manual_Nonce_Trait {
    private static function check_nonce() {}
}

function get_option($key, $default = false) {
    return array_key_exists($key, $GLOBALS['options']) ? $GLOBALS['options'][$key] : $default;
}
function update_option($key, $value, $autoload = null) {
    $GLOBALS['options'][$key] = $value;
    return true;
}
function set_transient($key, $value, $ttl = 0) {
    $GLOBALS['transients'][$key] = ['value' => $value, 'ttl' => $ttl];
    return true;
}
function get_transient($key) {
    return isset($GLOBALS['transients'][$key]) ? $GLOBALS['transients'][$key]['value'] : false;
}
function delete_transient($key) {
    unset($GLOBALS['transients'][$key]);
    return true;
}
function add_action($hook, $cb, $priority = 10, $accepted = 1) {
    $GLOBALS['actions'][$hook][] = $cb;
    return true;
}
function add_filter($hook, $cb, $priority = 10, $accepted = 1) {
    return true;
}
function remove_action($hook, $cb, $priority = 10) {
    return true;
}
function apply_filters($hook, $value, ...$args) {
    return $value;
}
function wp_generate_password($length = 12, $special = false, $extra = false) {
    $GLOBALS['pw_seq'] = ($GLOBALS['pw_seq'] ?? 0) + 1;
    $s = base_convert((string) $GLOBALS['pw_seq'], 10, 36);
    $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    $i = 0;
    while (strlen($s) < $length) {
        $s .= $chars[($GLOBALS['pw_seq'] * 7 + $i++) % 62];
    }
    return substr($s, 0, max(1, (int) $length));
}
function home_url($path = '') {
    return 'https://example.test' . $path;
}
function get_post_meta($id, $key, $single = true) {
    return '';
}
function wp_salt($scheme = 'auth') {
    return 'unit-test-site-secret-salt';
}
function wp_upload_dir() {
    return [
        'basedir' => ($GLOBALS['upload_basedir'] ?? rtrim(sys_get_temp_dir(), '/\\') . '/lisun-test-uploads'),
        'baseurl' => 'https://example.test/wp-content/uploads',
    ];
}
function wp_mkdir_p($dir) {
    return is_dir($dir) ? true : @mkdir($dir, 0777, true);
}
function get_post_modified_time($format, $gmt = false, $post = null) {
    return 0;
}
function is_singular($type = '') {
    return true;
}
function get_the_ID() {
    return $GLOBALS['the_id'] ?? 123;
}
function nocache_headers() {}
function esc_attr($s) {
    return htmlspecialchars((string) $s, ENT_QUOTES);
}
function esc_html($s) {
    return esc_attr($s);
}
function __($s, $domain = null) {
    return $s;
}
function wp_json_encode($v) {
    return json_encode($v);
}
function is_wp_error($x) {
    return $x instanceof WP_Error;
}
function wp_remote_retrieve_response_code($resp) {
    return (int) ($resp['response']['code'] ?? 0);
}
function wp_remote_retrieve_body($resp) {
    return (string) ($resp['body'] ?? '');
}
function wp_remote_request($url, $args = []) {
    $GLOBALS['http_calls'][] = [$url, $args];
    if (!empty($GLOBALS['http_fail'])) {
        return ['response' => ['code' => 500], 'body' => 'reload failed'];
    }
    return ['response' => ['code' => 200], 'body' => '{}'];
}
function wp_remote_get($url, $args = []) {
    return wp_remote_request($url, $args);
}
function wp_send_json_success($data = null) {
    throw new Lisun_Test_Response('success', $data);
}
function wp_send_json_error($data = null) {
    throw new Lisun_Test_Response('error', $data);
}
function get_the_date($fmt, $id = null) {
    return '2026-01-01 00:00:00';
}
function wp_get_attachment_metadata($id) {
    return [];
}
function wp_get_attachment_url($id) {
    return $GLOBALS['attachment_urls'][$id] ?? '';
}
function wp_get_attachment_image_url($id, $size = 'thumbnail') {
    return $GLOBALS['attachment_urls'][$id] ?? '';
}
function attachment_url_to_postid($url) {
    return (int) ($GLOBALS['url_to_id'][$url] ?? 0);
}
function wp_update_post($args, $wp_error = false) {
    global $wpdb;
    $id = (int) $args['ID'];
    foreach ($wpdb->posts_rows as $row) {
        if ((int) $row->ID === $id) {
            $row->post_content = $args['post_content'];
            return $id;
        }
    }
    return 0;
}
function wp_delete_attachment($id, $force = false) {
    $GLOBALS['deleted_attachments'][] = (int) $id;
    return ['id' => (int) $id];
}

class WP_Error {
    private $message;
    public function __construct($message = '') { $this->message = $message; }
    public function get_error_message() { return $this->message; }
}

/** Minimal $wpdb double: understands only the SELECTs issued by the image cleaner. */
class Lisun_Fake_Wpdb {
    public $posts = 'wp_posts';
    public $postmeta = 'wp_postmeta';
    public $termmeta = 'wp_termmeta';
    public $term_taxonomy = 'wp_term_taxonomy';
    public $options = 'wp_options';
    public $posts_rows = [];
    public $postmeta_rows = [];
    public $termmeta_rows = [];
    public $term_taxonomy_rows = [];
    public $option_rows = [];

    public function esc_like($s) {
        return addcslashes((string) $s, '_%\\');
    }
    public function prepare($query, ...$args) {
        return $query;
    }
    public function get_results($sql) {
        if (strpos($sql, 'FROM wp_term_taxonomy') !== false) {
            return array_values($this->term_taxonomy_rows);
        }
        if (strpos($sql, 'FROM wp_options') !== false) {
            return array_values($this->option_rows);
        }
        if (strpos($sql, 'FROM wp_postmeta') !== false) {
            return $this->filtered($this->postmeta_rows, 'meta_id', $sql);
        }
        if (strpos($sql, 'FROM wp_termmeta') !== false) {
            return $this->filtered($this->termmeta_rows, 'meta_id', $sql);
        }
        if (strpos($sql, 'FROM wp_posts') !== false) {
            if (strpos($sql, "post_type = 'manual'") !== false) {
                return array_values(array_filter($this->posts_rows, function ($r) {
                    return $r->post_type === 'manual';
                }));
            }
            return $this->filtered($this->posts_rows, 'ID', $sql);
        }
        return [];
    }
    public function get_col($sql) {
        $rows = $this->get_results($sql);
        $out = [];
        foreach ($rows as $r) {
            if (isset($r->ID)) $out[] = $r->ID;
        }
        return $out;
    }
    private function filtered(array $rows, $col, $sql) {
        $last = 0;
        if (preg_match('/\b' . $col . '\s*>\s*(\d+)/', $sql, $m)) {
            $last = (int) $m[1];
        }
        $limit = 500;
        if (preg_match('/LIMIT\s+(\d+)/i', $sql, $m)) {
            $limit = (int) $m[1];
        }
        $out = array_values(array_filter($rows, function ($r) use ($col, $last) {
            return (int) $r->$col > $last;
        }));
        usort($out, function ($a, $b) use ($col) {
            return ((int) $a->$col) <=> ((int) $b->$col);
        });
        return array_slice($out, 0, $limit);
    }
}

require dirname(__DIR__) . '/includes/class-pdf-download.php';
require dirname(__DIR__) . '/includes/class-image-cleaner.php';
require dirname(__DIR__) . '/includes/class-proxy-subscription.php';

/* ================================================================== PDF download */

t_ok(
    Lisun_Manual_Pdf_Download::TOKEN_TTL > Lisun_Manual_Pdf_Download::GEN_WAIT + Lisun_Manual_Pdf_Download::GEN_TIMEOUT,
    'PDF: TOKEN_TTL covers GEN_WAIT + GEN_TIMEOUT'
);
t_eq(Lisun_Manual_Pdf_Download::TOKEN_TTL, 600, 'PDF: TOKEN_TTL is 600s');
t_eq(Lisun_Manual_Pdf_Download::GEN_WAIT, 90, 'PDF: GEN_WAIT unchanged');

$uploads = '/var/www/example.com/wp-content/uploads';
t_eq(
    Lisun_Manual_Pdf_Download::resolve_cache_dir('/var/lib/lisun-private/pdf/', '/var/www/example.com', $uploads),
    '/var/lib/lisun-private/pdf',
    'PDF: explicit (constant/filter) cache dir wins'
);
$default_dir = Lisun_Manual_Pdf_Download::resolve_cache_dir('', '/var/www/example.com', $uploads);
t_eq($default_dir, '/var/www/lisun-manual-pdf-cache-example.com', 'PDF: default cache dir is a sibling of ABSPATH (outside webroot)');
t_ok(strpos($default_dir . '/', '/var/www/example.com/') !== 0, 'PDF: default cache dir is not inside the site root');
t_eq(
    Lisun_Manual_Pdf_Download::resolve_cache_dir('relative/pdf', '/var/www/example.com', $uploads),
    $default_dir,
    'PDF: relative configured path is ignored'
);
t_eq(
    Lisun_Manual_Pdf_Download::resolve_cache_dir('', '', $uploads),
    $uploads . '/lisun-pdf',
    'PDF: uploads fallback only when ABSPATH is unknown'
);
t_eq(
    Lisun_Manual_Pdf_Download::resolve_cache_dir('', '/var/www/site1/wp', $uploads),
    '/var/www/site1/lisun-manual-pdf-cache-wp',
    'PDF: per-site cache dir name avoids cross-site collisions'
);

$f1 = Lisun_Manual_Pdf_Download::cache_filename(42, 'zh', 'https://a.test', 'secret-1');
$f2 = Lisun_Manual_Pdf_Download::cache_filename(42, 'zh', 'https://a.test', 'secret-1');
t_eq($f1, $f2, 'PDF: cache filename stable for same post/lang/home_url/secret');
t_ok($f1 !== Lisun_Manual_Pdf_Download::cache_filename(42, 'zh', 'https://a.test', 'secret-2'), 'PDF: filename depends on site secret (not derivable from public inputs)');
t_ok($f1 !== Lisun_Manual_Pdf_Download::cache_filename(42, 'en', 'https://a.test', 'secret-1'), 'PDF: filename depends on lang');
t_ok($f1 !== Lisun_Manual_Pdf_Download::cache_filename(43, 'zh', 'https://a.test', 'secret-1'), 'PDF: filename depends on post_id');
t_ok((bool) preg_match('/^42-[0-9a-f]{32}-[0-9a-f]{32}\.pdf$/', $f1), 'PDF: filename is {post_id}-{md5}-{hmac}.pdf');
t_ok(strpos($f1, md5('42|zh|https://a.test|v' . Lisun_Manual_Pdf_Download::CACHE_VER)) !== false, 'PDF: filename keeps md5(public inputs|CACHE_VER) segment');

// cache_file_for() is consistent, lands in the private dir and writes defense-in-depth files.
$GLOBALS['upload_basedir'] = $GLOBALS['test_root'] . '/site/wp-content/uploads';
@mkdir($GLOBALS['upload_basedir'], 0777, true);
$ref = new ReflectionClass(Lisun_Manual_Pdf_Download::class);
$private_method = function ($name) use ($ref) {
    $m = $ref->getMethod($name);
    // PHP 8.0 requires explicit access on each returned method object;
    // 8.1+ makes private methods callable by default.
    if (PHP_VERSION_ID < 80100) $m->setAccessible(true);
    return $m;
};
$m_cache_file = $private_method('cache_file_for');
$cf1 = $m_cache_file->invoke(null, 42);
$cf2 = $m_cache_file->invoke(null, 42);
t_eq($cf1, $cf2, 'PDF: cache_file_for() is stable across calls');
t_eq(dirname($cf1), str_replace('\\', '/', $GLOBALS['test_root']) . '/lisun-manual-pdf-cache-site', 'PDF: cache_file_for() uses default private dir');
t_ok(strpos($cf1, '/wp-content/uploads/') === false, 'PDF: new cache is not under uploads');
t_ok(is_file(dirname($cf1) . '/.htaccess') && strpos((string) file_get_contents(dirname($cf1) . '/.htaccess'), 'Require all denied') !== false, 'PDF: cache dir gets Apache deny .htaccess');
t_ok(is_file(dirname($cf1) . '/index.php'), 'PDF: cache dir gets index.php');

// PDF structure checks (reject HTML login pages even if they are larger than 2KB).
$pdf_ok = $GLOBALS['test_root'] . '/ok.pdf';
file_put_contents($pdf_ok, "%PDF-1.4\n" . str_repeat('x', 3000) . "\n%%EOF\n");
t_ok(Lisun_Manual_Pdf_Download::is_valid_pdf_file($pdf_ok), 'PDF: valid %PDF-...%%EOF file accepted');
$html_big = $GLOBALS['test_root'] . '/login.pdf';
file_put_contents($html_big, '<!DOCTYPE html><html><body>' . str_repeat('Enter the password to view this manual. ', 200) . '</body></html>');
t_ok(!Lisun_Manual_Pdf_Download::is_valid_pdf_file($html_big), 'PDF: large login HTML page rejected');
$tiny_pdf = $GLOBALS['test_root'] . '/tiny.pdf';
file_put_contents($tiny_pdf, "%PDF-1.4\n%%EOF\n");
t_ok(!Lisun_Manual_Pdf_Download::is_valid_pdf_file($tiny_pdf), 'PDF: too small PDF rejected');
t_ok(!Lisun_Manual_Pdf_Download::is_valid_pdf_file($GLOBALS['test_root'] . '/missing.pdf'), 'PDF: missing file rejected');

// Token lifecycle via reflection: issue -> valid -> renew after expiry -> one-time delete.
$m_issue = $private_method('issue_token');
$m_renew = $private_method('renew_token');
$m_delete = $private_method('delete_token');
$m_valid = $private_method('token_valid');

$token = $m_issue->invoke(null, 77);
$tkey = 'lisun_pdf_t_' . md5($token);
t_ok(isset($GLOBALS['transients'][$tkey]), 'PDF: issue_token stores transient');
t_eq($GLOBALS['transients'][$tkey]['ttl'], Lisun_Manual_Pdf_Download::TOKEN_TTL, 'PDF: token transient TTL equals TOKEN_TTL');
t_eq($GLOBALS['transients'][$tkey]['value']['pid'], 77, 'PDF: token transient binds post id');
t_ok($m_valid->invoke(null, $token, 77, false) === true, 'PDF: issued token is valid for its post');
t_ok($m_valid->invoke(null, $token, 78, false) === false, 'PDF: token is not valid for another post');

// Simulate a wait that outlived the first transient: renew_token() re-creates it for the render request.
unset($GLOBALS['transients'][$tkey]);
t_ok($m_valid->invoke(null, $token, 77, false) === false, 'PDF: expired token is invalid before renewal');
t_ok($m_renew->invoke(null, $token, 77) === true, 'PDF: renew_token re-issues the transient before rendering');
t_ok(isset($GLOBALS['transients'][$tkey]), 'PDF: renewed token transient exists');
t_eq($GLOBALS['transients'][$tkey]['ttl'], Lisun_Manual_Pdf_Download::TOKEN_TTL, 'PDF: renewed token gets full TTL');
t_ok($m_valid->invoke(null, $token, 77, false) === true, 'PDF: renewed token is valid again');
$m_delete->invoke(null, $token);
t_ok(!isset($GLOBALS['transients'][$tkey]), 'PDF: delete_token removes transient after one-time download');
t_ok($m_valid->invoke(null, $token, 77, false) === false, 'PDF: token no longer valid after use');

// maybe_render_page(): only a valid local token request sets the "authorized render" flag.
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$token2 = $m_issue->invoke(null, 88);
$GLOBALS['the_id'] = 88;
$_GET = [Lisun_Manual_Pdf_Download::Q_RENDER => '1', Lisun_Manual_Pdf_Download::Q_TOKEN => $token2];
Lisun_Manual_Pdf_Download::maybe_render_page();
$rkey = 'lisun_pdf_r_' . md5($token2);
t_ok(isset($GLOBALS['transients'][$rkey]), 'PDF: valid local render request sets authorization flag');
t_eq($GLOBALS['transients'][$rkey]['value']['pid'], 88, 'PDF: render flag binds post id');
$m_consume = $private_method('consume_render_authorization');
t_ok($m_consume->invoke(null, $token2, 88) === true, 'PDF: generate-side check consumes authorized render flag');
t_ok(!isset($GLOBALS['transients'][$rkey]), 'PDF: render flag is one-time (consumed)');
t_ok($m_consume->invoke(null, $token2, 88) === false, 'PDF: second consume (e.g. 401 login page render) is rejected');

$_GET = [Lisun_Manual_Pdf_Download::Q_RENDER => '1', Lisun_Manual_Pdf_Download::Q_TOKEN => 'definitely-not-a-valid-token-00000000'];
$count_before = count($GLOBALS['transients']);
Lisun_Manual_Pdf_Download::maybe_render_page();
t_eq(count($GLOBALS['transients']), $count_before, 'PDF: invalid token never sets render flag');

/* ================================================================== image cleaner */

function lisun_reset_media_fixture() {
    $db = new Lisun_Fake_Wpdb();
    $GLOBALS['wpdb'] = $db;
    $GLOBALS['options'] = [];
    $GLOBALS['transients'] = [];
    $GLOBALS['deleted_attachments'] = [];
    $GLOBALS['attachment_urls'] = [];

    $base = 'https://example.test/wp-content/uploads/2024/05/';
    $GLOBALS['url_to_id'] = [
        $base . 'photo.jpg' => 104,
        $base . 'resized.jpg' => 120,
        $base . 'banner.jpg' => 112,
        $base . 'hero.jpg' => 117,
    ];

    $db->posts_rows = [
        (object) ['ID' => 10, 'post_type' => 'manual', 'post_content' => '<img class="wp-image-100 size-full" src="x">'],
        (object) ['ID' => 11, 'post_type' => 'page', 'post_content' => '<img class="wp-image-101">'],
        (object) ['ID' => 12, 'post_type' => 'product', 'post_content' => '[gallery ids="102, 103" columns="2"]'],
        (object) ['ID' => 13, 'post_type' => 'post', 'post_content' => '<img src="' . $base . 'photo.jpg">'],
        (object) ['ID' => 14, 'post_type' => 'page', 'post_content' => '<!-- wp:image {"id":105,"sizeSlug":"large"} /-->'],
        (object) ['ID' => 15, 'post_type' => 'manual', 'post_content' => '<img src="' . $base . 'resized-300x200.jpg">'],
        (object) ['ID' => 16, 'post_type' => 'post', 'post_content' => '<!-- wp:gallery {"ids":[124,125]} -->'],
        (object) ['ID' => 17, 'post_type' => 'revision', 'post_content' => '<img class="wp-image-126">'],
        (object) ['ID' => 18, 'post_type' => 'page', 'post_content' => '<img data-id="129">'],
    ];
    $db->postmeta_rows = [
        (object) ['meta_id' => 1, 'post_id' => 20, 'meta_key' => '_thumbnail_id', 'meta_value' => '106'],
        (object) ['meta_id' => 2, 'post_id' => 21, 'meta_key' => '_product_image_gallery', 'meta_value' => '107,108'],
        (object) ['meta_id' => 3, 'post_id' => 22, 'meta_key' => 'acf_gallery', 'meta_value' => 'a:2:{i:0;i:109;i:1;s:3:"110";}'],
        (object) ['meta_id' => 4, 'post_id' => 23, 'meta_key' => 'page_builder', 'meta_value' => '{"image":{"id":111,"url":"' . $base . 'banner.jpg"}}'],
        (object) ['meta_id' => 5, 'post_id' => 24, 'meta_key' => '_edit_lock', 'meta_value' => '200:1700000000'],
        // noisy attachment metadata for (unreferenced) attachment 200: width/filesize 200 must NOT count as a reference
        (object) ['meta_id' => 6, 'post_id' => 200, 'meta_key' => '_wp_attachment_metadata', 'meta_value' => serialize(['width' => 200, 'height' => 200, 'filesize' => 200])],
        (object) ['meta_id' => 7, 'post_id' => 25, 'meta_key' => 'custom_id_list', 'meta_value' => '127, 128'],
    ];
    $db->termmeta_rows = [
        (object) ['meta_id' => 1, 'term_id' => 31, 'meta_key' => 'thumbnail_id', 'meta_value' => '113'],
    ];
    $db->term_taxonomy_rows = [
        (object) ['term_taxonomy_id' => 41, 'description' => '<img class="wp-image-114">'],
    ];
    $db->option_rows = [
        (object) ['option_name' => 'plugin_setting_id', 'option_value' => '115'],
        (object) ['option_name' => 'plugin_json', 'option_value' => '{"logo_id":116}'],
        (object) ['option_name' => 'plugin_banner', 'option_value' => $base . 'hero.jpg'],
        (object) ['option_name' => 'theme_mods', 'option_value' => 'a:1:{s:11:"custom_logo";s:3:"118";}'],
        (object) ['option_name' => 'lisun_img_maps', 'option_value' => serialize(['widget' => ['attachment_id' => 119, 'url' => $base . 'map.jpg']])],
        // transients/caches (including the cleaner's own scan snapshots) must never count as references
        (object) ['option_name' => '_transient_lisun_img_scan_ids', 'option_value' => serialize([100, 101, 102, 200])],
        (object) ['option_name' => '_site_transient_lisun_img_scan_result', 'option_value' => serialize([100, 101, 200])],
        (object) ['option_name' => '_transient_timeout_lisun_img_scan_ids', 'option_value' => '9999999999'],
    ];
}

lisun_reset_media_fixture();
$refs = Lisun_Manual_Image_Cleaner::get_all_referenced_attachment_ids(true);

$must = [];
foreach ([
    [100, 'manual wp-image-N'], [101, 'page post_content wp-image-N'], [102, 'gallery shortcode ids (1)'],
    [103, 'gallery shortcode ids (2)'], [104, 'post_content image URL'], [105, 'Gutenberg JSON id'],
    [120, 'resized thumbnail URL -> base file'], [124, 'Gutenberg gallery JSON ids (1)'], [125, 'Gutenberg gallery JSON ids (2)'],
    [126, 'revision post_content'], [129, 'data-id attribute'],
    [106, '_thumbnail_id meta'], [107, '_product_image_gallery (1)'], [108, '_product_image_gallery (2)'],
    [109, 'serialized ACF gallery (1)'], [110, 'serialized ACF gallery (2)'], [111, 'JSON meta id'],
    [112, 'JSON meta image URL'], [127, 'comma list meta (1)'], [128, 'comma list meta (2)'],
    [113, 'term meta'], [114, 'term description'],
    [115, 'option integer id'], [116, 'option JSON id'], [117, 'option image URL'],
    [118, 'serialized theme_mods id'], [119, 'lisun_img_maps attachment_id'],
] as $pair) {
    $must[] = $pair[0];
    t_ok(in_array($pair[0], $refs, true), 'Image refs: includes ' . $pair[0] . ' (' . $pair[1] . ')');
}
foreach ([200 => '_wp_attachment_metadata / _edit_lock / transient noise', 121 => 'never referenced', 999 => 'never referenced'] as $neg => $why) {
    t_ok(!in_array($neg, $refs, true), 'Image refs: excludes ' . $neg . ' (' . $why . ')');
}
t_eq(count($refs), count(array_unique($refs)), 'Image refs: returns unique ints');

// ---- clean: referenced elsewhere => keep; only manual/map referenced => rewrite + delete ----
function lisun_reset_clean_fixture($dry_run_test = false) {
    $db = new Lisun_Fake_Wpdb();
    $GLOBALS['wpdb'] = $db;
    $GLOBALS['transients'] = [];
    $GLOBALS['deleted_attachments'] = [];
    $GLOBALS['http_calls'] = [];

    $base = 'https://example.test/wp-content/uploads/2024/05/';
    $GLOBALS['attachment_urls'] = [
        300 => $base . 'keep300.jpg', 301 => $base . 'old301.jpg',
        304 => $base . 'keep304.jpg', 302 => $base . 'dup302.jpg',
        305 => $base . 'keep305.jpg', 303 => $base . 'dup303.jpg',
    ];
    $GLOBALS['url_to_id'] = [];
    $GLOBALS['options'] = [
        'lisun_img_maps' => ['widget' => ['attachment_id' => 301, 'url' => $base . 'old301.jpg']],
    ];
    $db->posts_rows = [
        (object) ['ID' => 50, 'post_type' => 'manual', 'post_content' => '<img class="wp-image-301"><img class="wp-image-3010">'],
        (object) ['ID' => 51, 'post_type' => 'product', 'post_content' => '<img class="wp-image-302">'],
        (object) ['ID' => 52, 'post_type' => 'manual', 'post_content' => '<img class="wp-image-303">'],
    ];
    $db->postmeta_rows = [];
    $db->termmeta_rows = [];
    $db->term_taxonomy_rows = [];
    $db->option_rows = [];
    $GLOBALS['transients']['lisun_img_scan_result'] = ['value' => [
        ['md5' => 'aaa', 'keeper' => ['id' => 300, 'url' => $GLOBALS['attachment_urls'][300], 'file' => 'keep300.jpg', 'size' => 100],
            'duplicates' => [['id' => 301, 'url' => $GLOBALS['attachment_urls'][301], 'file' => 'old301.jpg', 'size' => 100, 'path' => '/tmp/old301.jpg']]],
        ['md5' => 'bbb', 'keeper' => ['id' => 304, 'url' => $GLOBALS['attachment_urls'][304], 'file' => 'keep304.jpg', 'size' => 100],
            'duplicates' => [['id' => 302, 'url' => $GLOBALS['attachment_urls'][302], 'file' => 'dup302.jpg', 'size' => 100, 'path' => '/tmp/dup302.jpg']]],
        ['md5' => 'ccc', 'keeper' => ['id' => 305, 'url' => $GLOBALS['attachment_urls'][305], 'file' => 'keep305.jpg', 'size' => 100],
            'duplicates' => [['id' => 303, 'url' => $GLOBALS['attachment_urls'][303], 'file' => 'dup303.jpg', 'size' => 100, 'path' => '/tmp/dup303.jpg']]],
    ], 'ttl' => 300];
}

function lisun_run_clean($group, $dup, $acc = '', $dry = 0) {
    $_POST = [
        'group_index' => $group,
        'dup_index' => $dup,
        'dry_run' => $dry,
        'accumulated_results' => $acc,
    ];
    try {
        Lisun_Manual_Image_Cleaner::ajax_clean_chunk();
    } catch (Lisun_Test_Response $e) {
        if ($e->kind !== 'success') {
            throw new RuntimeException('unexpected error response: ' . json_encode($e->data));
        }
        return $e->data;
    }
    throw new RuntimeException('no json response');
}

lisun_reset_clean_fixture();
$d = lisun_run_clean(0, 0, '', '1');
t_ok(empty($GLOBALS['deleted_attachments']), 'Clean dry-run: no attachment deleted');
t_eq($GLOBALS['wpdb']->posts_rows[0]->post_content, '<img class="wp-image-301"><img class="wp-image-3010">', 'Clean dry-run: post_content untouched');
t_eq($GLOBALS['options']['lisun_img_maps']['widget']['attachment_id'], 301, 'Clean dry-run: image map untouched');
t_eq(json_decode($d['accumulated_results'], true)['deleted_count'], 0, 'Clean dry-run: deleted_count stays 0');

lisun_reset_clean_fixture();
$acc = '';
// Group 0: dup 301 referenced only by manual post_content + image map -> rewrite and delete.
$d = lisun_run_clean(0, 0, $acc);
$acc = $d['accumulated_results'];
$r = json_decode($acc, true);
$manual50 = $GLOBALS['wpdb']->posts_rows[0]->post_content;
t_eq($manual50, '<img class="wp-image-300"><img class="wp-image-3010">', 'Clean: wp-image refs rewritten with digit boundary (3010 untouched)');
t_eq($GLOBALS['options']['lisun_img_maps']['widget']['attachment_id'], 300, 'Clean: lisun_img_maps updated to keeper');
t_eq($r['deleted_count'], 1, 'Clean: rewriteable-only duplicate deleted');
t_eq($r['skipped_count'], 0, 'Clean: no skip for rewriteable-only duplicate');
t_eq($GLOBALS['deleted_attachments'], [301], 'Clean: only dup 301 physically deleted');

// Group 1: dup 302 is referenced by a product post type -> must be kept.
$d = lisun_run_clean(1, 0, $acc);
$acc = $d['accumulated_results'];
$r = json_decode($acc, true);
t_eq($GLOBALS['wpdb']->posts_rows[1]->post_content, '<img class="wp-image-302">', 'Clean: product post_content left untouched');
t_eq($r['deleted_count'], 1, 'Clean: kept duplicate not counted as deleted');
t_eq($r['skipped_count'], 1, 'Clean: duplicate referenced by other post type is skipped');
t_eq($r['skipped'], [302], 'Clean: skipped list contains product-referenced attachment');

// Group 2: dup 303 referenced only by manual content -> rewrite and delete.
$d = lisun_run_clean(2, 0, $acc);
$acc = $d['accumulated_results'];
$r = json_decode($acc, true);
t_eq($GLOBALS['wpdb']->posts_rows[2]->post_content, '<img class="wp-image-305">', 'Clean: second manual ref rewritten');
t_eq($r['deleted_count'], 2, 'Clean: second rewriteable-only duplicate deleted');
t_eq($r['skipped_count'], 1, 'Clean: skip count preserved across chunks');
t_eq($GLOBALS['deleted_attachments'], [301, 303], 'Clean: referenced-elsewhere attachment 302 never passed to wp_delete_attachment');

/* ================================================================== proxy subscription */

$GLOBALS['t_root_proxy'] = $GLOBALS['test_root'] . '/proxy';
@mkdir($GLOBALS['t_root_proxy'], 0777, true);
$cfg = $GLOBALS['t_root_proxy'] . '/config.yaml';
$yaml = "proxy-providers:\n  test-provider:\n    type: http\n    url: \"https://old.example/sub\"\n    interval: 3600\n";
file_put_contents($cfg, $yaml);
$GLOBALS['options'] = [
    'lisun_proxy_subscription_url' => 'https://old.example/sub',
    'lisun_proxy_subscription_config_path' => $cfg,
    'lisun_proxy_subscription_provider' => 'test-provider',
    'lisun_proxy_subscription_controller' => 'http://127.0.0.1:9090',
    'lisun_proxy_subscription_secret' => 's3cret',
    'lisun_proxy_subscription_auto_apply' => false,
];
$GLOBALS['http_calls'] = [];
$GLOBALS['http_fail'] = true;
$res = Lisun_Manual_Proxy_Subscription::apply_to_mihomo('https://new.example/sub');
t_ok(empty($res['ok']), 'Proxy: reload failure reported as failure');
t_eq(file_get_contents($cfg), $yaml, 'Proxy: reload failure restores the original config');
$backs = glob($GLOBALS['t_root_proxy'] . '/config.yaml.bak-*');
t_ok(count($backs) === 1, 'Proxy: timestamped backup created before write');
t_eq(file_get_contents($backs[0]), $yaml, 'Proxy: backup contains pre-change config');
t_eq(count(glob($GLOBALS['t_root_proxy'] . '/*.tmp-*')), 0, 'Proxy: no temp file left after rollback');

$GLOBALS['http_fail'] = false;
$res = Lisun_Manual_Proxy_Subscription::apply_to_mihomo('https://new.example/sub');
t_ok(!empty($res['ok']), 'Proxy: successful apply reported ok');
$proxy_tls = new ReflectionMethod('Lisun_Manual_Proxy_Subscription', 'controller_should_verify_ssl');
if (PHP_VERSION_ID < 80100) $proxy_tls->setAccessible(true);
t_ok($proxy_tls->invoke(null, 'https://controller.example:9090') === true,
    'Proxy: remote controller HTTPS keeps certificate verification');
t_ok($proxy_tls->invoke(null, 'http://127.0.0.1:9090') === false,
    'Proxy: loopback controller may use its local self-signed certificate');
$after = file_get_contents($cfg);
t_ok(strpos($after, 'url: "https://new.example/sub"') !== false, 'Proxy: provider url updated in config');
t_ok(strpos($after, 'interval: 3600') !== false && strpos($after, 'type: http') !== false, 'Proxy: rest of YAML preserved');
$backs2 = glob($GLOBALS['t_root_proxy'] . '/config.yaml.bak-*');
t_eq(count($backs2), 2, 'Proxy: every apply creates its own backup (no overwrite)');
t_eq(count(array_unique($backs2)), 2, 'Proxy: backup filenames are unique');
t_eq(count(glob($GLOBALS['t_root_proxy'] . '/*.tmp-*')), 0, 'Proxy: no temp file left after success');
$old_backup_content = file_get_contents($backs[0]);
t_eq($old_backup_content, $yaml, 'Proxy: earlier backup is never overwritten by a later apply');

// Deferred auto-apply: first save sets URL + provider/path/controller/secret + auto_apply in one request.
$cfg2 = $GLOBALS['t_root_proxy'] . '/config2.yaml';
file_put_contents($cfg2, $yaml);
$GLOBALS['options'] = [
    'lisun_proxy_subscription_url' => '',
    'lisun_proxy_subscription_config_path' => '/nonexistent/old-default.yaml',
    'lisun_proxy_subscription_provider' => '',
    'lisun_proxy_subscription_controller' => '',
    'lisun_proxy_subscription_secret' => '',
    'lisun_proxy_subscription_auto_apply' => false,
];
$GLOBALS['http_calls'] = [];
$GLOBALS['http_fail'] = false;
$GLOBALS['actions'] = [];
// Simulate options.php saving fields one by one (the URL hook fires while the other options are still old).
Lisun_Manual_Proxy_Subscription::url_added('lisun_proxy_subscription_url', 'https://firstsave.example/sub');
update_option('lisun_proxy_subscription_url', 'https://firstsave.example/sub');
update_option('lisun_proxy_subscription_provider', 'test-provider');
update_option('lisun_proxy_subscription_config_path', $cfg2);
update_option('lisun_proxy_subscription_controller', 'http://127.0.0.1:9090');
update_option('lisun_proxy_subscription_secret', 's3cret');
Lisun_Manual_Proxy_Subscription::auto_apply_changed(false, true, 'lisun_proxy_subscription_auto_apply');
update_option('lisun_proxy_subscription_auto_apply', true);
t_eq(count($GLOBALS['http_calls']), 0, 'Proxy: auto-apply waits until all settings are saved (no HTTP inside update hooks)');
t_eq(count($GLOBALS['actions']['shutdown'] ?? []), 1, 'Proxy: shutdown handler is queued exactly once');
foreach ($GLOBALS['actions']['shutdown'] ?? [] as $cb) {
    call_user_func($cb);
}
t_ok(!empty(get_option('lisun_proxy_subscription_last_apply_ok')), 'Proxy: deferred apply succeeds with values from the same request');
t_ok(strpos((string) file_get_contents($cfg2), 'https://firstsave.example/sub') !== false, 'Proxy: first-save URL written to the newly configured path');
t_eq(count($GLOBALS['http_calls']), 1, 'Proxy: deferred auto-apply reloads Mihomo exactly once');

// Auto-apply disabled: queued shutdown handler must not write anything.
$GLOBALS['http_calls'] = [];
update_option('lisun_proxy_subscription_auto_apply', false);
Lisun_Manual_Proxy_Subscription::url_changed('https://firstsave.example/sub', 'https://disabled.example/sub', 'lisun_proxy_subscription_url');
foreach ($GLOBALS['actions']['shutdown'] ?? [] as $cb) {
    call_user_func($cb);
}
t_eq(count($GLOBALS['http_calls']), 0, 'Proxy: no apply when auto_apply is disabled');

/* ------------------------------------------------------------------ cleanup + summary */
$GLOBALS['http_fail'] = false;
function lisun_test_rrmdir($dir) {
    foreach (glob($dir . '/*') ?: [] as $f) {
        is_dir($f) ? lisun_test_rrmdir($f) : @unlink($f);
    }
    foreach (glob($dir . '/.*') ?: [] as $f) {
        if (basename($f) !== '.' && basename($f) !== '..') {
            @unlink($f);
        }
    }
    @rmdir($dir);
}
if ($GLOBALS['t']['fail'] === 0) {
    lisun_test_rrmdir($GLOBALS['test_root']);
}
echo "\n";
if ($GLOBALS['t']['fail'] > 0) {
    echo "FAILED: {$GLOBALS['t']['fail']} failed, {$GLOBALS['t']['pass']} passed\n";
    exit(1);
}
echo "ALL OK: {$GLOBALS['t']['pass']} assertions passed\n";
