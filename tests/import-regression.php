<?php
/**
 * Standalone CLI regression tests for import remediation (M2-1 / M2-2).
 *
 * Run: php tests/import-regression.php
 *
 * No WordPress bootstrap, database or network access. Each section runs in its own
 * PHP process so the stub parser (import flow) and the real parser class (image map
 * tests) never collide.
 */
if (PHP_SAPI !== 'cli') {
    exit;
}

$section = isset($argv[1]) ? (string) $argv[1] : '';

if ($section === '') {
    $failed = false;
    foreach ([['--parser', 'parser/image-map'], ['--import', 'import/lock/docx']] as $pair) {
        $cmd = [PHP_BINARY, __FILE__, $pair[0]];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            fwrite(STDERR, "FAIL could not start section {$pair[1]}\n");
            $failed = true;
            continue;
        }
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($out !== '') {
            echo $out;
        }
        if ($err !== '') {
            fwrite(STDERR, $err);
        }
        if ($code !== 0) {
            fwrite(STDERR, "FAIL section {$pair[1]} exited with {$code}\n");
            $failed = true;
        }
    }
    exit($failed ? 1 : 0);
}

function t_accessible($method) {
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    return $method;
}

function t_check($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function t_rmdir($dir) {
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

function t_workdir() {
    $dir = sys_get_temp_dir() . '/lisun-import-test-' . getmypid() . '-' . uniqid();
    mkdir($dir, 0777, true);
    return str_replace('\\', '/', $dir);
}

// ---------------------------------------------------------------------------
// Section 1: real parser — image map SSRF removal + rename disabled
// ---------------------------------------------------------------------------
function run_parser_section() {
    define('ABSPATH', __DIR__ . '/');
    define('LISUN_MANUAL_PATH', __DIR__ . '/');

    $GLOBALS['t_remote_calls'] = 0;
    $GLOBALS['t_side_effects'] = 0;
    $GLOBALS['t_files'] = [];

    function get_option($key, $default = false) { return $default; }
    function update_option($key, $value, $autoload = null) { $GLOBALS['t_side_effects']++; return true; }
    function get_attached_file($id) { return $GLOBALS['t_files'][(int) $id] ?? ''; }
    function wp_get_attachment_url($id) { return (int) $id === 7 ? 'https://example.test/wp-content/uploads/local-a.jpg' : ''; }
    function wp_get_attachment_image_url($id, $size = 'thumbnail') { return ''; }
    function wp_remote_head($url, $args = []) {
        $GLOBALS['t_remote_calls']++;
        return ['response' => ['code' => 200]];
    }
    function wp_remote_retrieve_response_code($response) { return 200; }
    function is_wp_error($value) { return false; }
    function get_post_meta($id, $key, $single = false) { return ''; }
    function update_post_meta($id, $key, $value) { $GLOBALS['t_side_effects']++; return true; }
    function wp_update_post($args) { $GLOBALS['t_side_effects']++; return 0; }
    function wp_upload_dir() { return ['basedir' => __DIR__, 'baseurl' => 'https://example.test/uploads']; }

    require dirname(__DIR__) . '/includes/class-import-parser.php';

    $rc = new ReflectionClass('Lisun_Manual_Import_Parser');
    $parser = $rc->newInstanceWithoutConstructor();
    $method = $rc->getMethod('get_usable_image_map');
    t_accessible($method);

    $tmp = t_workdir();
    try {
        // Local readable attachment: reuse is preserved and URL is refreshed from WP.
        $local = $tmp . '/local.jpg';
        file_put_contents($local, 'fake-jpg');
        $GLOBALS['t_files'][7] = $local;
        $usable = $method->invoke($parser, [
            'attachment_id' => 7,
            'url'           => 'https://example.test/old-url.jpg',
            'hash'          => 'abc',
        ]);
        t_check(is_array($usable), 'local readable attachment must remain reusable');
        t_check(($usable['attachment_id'] ?? 0) === 7, 'local attachment id preserved');
        t_check(($usable['url'] ?? '') === 'https://example.test/wp-content/uploads/local-a.jpg', 'local URL refreshed from attachment');

        // attachment_id=0 legacy URL must NOT trigger any remote probe.
        $bad = $method->invoke($parser, [
            'attachment_id' => 0,
            'url'           => 'http://169.254.169.254/latest/meta-data/',
            'hash'          => 'def',
        ]);
        t_check($bad === null, 'attachment_id=0 historical map must be rejected');
        t_check($GLOBALS['t_remote_calls'] === 0, 'no wp_remote_head/SSRF probe for user supplied URL');

        // attachment exists in map but file is gone: also no probe.
        $GLOBALS['t_files'][8] = $tmp . '/missing.jpg';
        $missing = $method->invoke($parser, [
            'attachment_id' => 8,
            'url'           => 'http://127.0.0.1:8080/internal',
            'hash'          => 'ghi',
        ]);
        t_check($missing === null, 'missing local attachment file must be rejected');
        t_check($GLOBALS['t_remote_calls'] === 0, 'missing local file must not fall back to remote HEAD');

        // maybe_update_map_name is intentionally disabled until a complete rename exists.
        $rename = $rc->getMethod('maybe_update_map_name');
        t_accessible($rename);
        $rename->invoke($parser, ['hash' => 'abc', 'name' => 'image1.jpg'], 'LPCE-2-fig01');
        t_check($GLOBALS['t_side_effects'] === 0, 'automatic attachment rename must be disabled (no metadata/map writes)');

        // Source guards for ZIP hardening (ZipArchive ext is not required on this test host).
        $import_src = (string) file_get_contents(dirname(__DIR__) . '/includes/class-import.php');
        t_check(strpos($import_src, '->extractTo(') === false, 'ajax_upload_zip must not call extractTo()');
        t_check(strpos($import_src, 'getStream(') !== false, 'ZIP entries should be streamed via getStream()');
        t_check(strpos($import_src, "wp_remote_head") === false, 'import code must not call wp_remote_head');
        t_check(substr_count($import_src, 'wp_insert_post([') === 3, 'expected exactly 3 wp_insert_post call sites');
        preg_match_all('/wp_insert_post\(\[(?:.|\n)*?\]\s*,\s*true\s*\)/', $import_src, $m);
        t_check(count($m[0]) === 3, 'all wp_insert_post call sites must pass $wp_error=true');

        echo "PASS local attachment map reuse\n";
        echo "PASS no remote probe for attachment_id=0 / missing local file\n";
        echo "PASS automatic attachment rename disabled\n";
        echo "PASS ZIP/insert source guards\n";
    } finally {
        t_rmdir($tmp);
    }
}

// ---------------------------------------------------------------------------
// Section 2: class-import.php — private DOCX storage, import lock, failure handling
// ---------------------------------------------------------------------------
function run_import_section() {
    function get_current_blog_id() { return (int) ($GLOBALS['t_blog_id'] ?? 1); }
    $root = t_workdir();
    define('ABSPATH', $root . '/site/');
    define('WP_CONTENT_DIR', $root . '/site/wp-content');
    define('LISUN_MANUAL_PATH', $root . '/plugin/');
    define('MINUTE_IN_SECONDS', 60);
    define('HOUR_IN_SECONDS', 3600);
    define('DAY_IN_SECONDS', 86400);

    mkdir($root . '/site', 0777, true);
    mkdir($root . '/site/wp-content', 0777, true);
    mkdir($root . '/plugin/uploads', 0777, true);
    mkdir($root . '/plugin/backups', 0777, true);

    $stored = 'doc_test.docx';
    $filepath = $root . '/plugin/uploads/' . $stored;
    file_put_contents($filepath, 'fake-docx-source');
    file_put_contents($root . '/plugin/backups/zh_5.docx', 'legacy-docx-5');
    file_put_contents($root . '/plugin/backups/zh_6.docx', 'legacy-docx-6');
    $new_source = $root . '/plugin/uploads/doc_new.docx';
    file_put_contents($new_source, 'new-docx-content');

    $GLOBALS['t_options'] = [];
    $GLOBALS['t_transients'] = [];
    $GLOBALS['t_meta'] = [];
    $GLOBALS['t_insert_calls'] = 0;
    $GLOBALS['t_insert_wp_error_arg'] = null;
    $GLOBALS['t_insert_result'] = 0;
    $GLOBALS['t_posts'] = [
        6 => (object) ['ID' => 6, 'post_type' => 'manual', 'post_content' => 'old content'],
        5 => (object) ['ID' => 5, 'post_type' => 'manual', 'post_content' => 'old content'],
    ];

    function get_option($key, $default = false) { return array_key_exists($key, $GLOBALS['t_options']) ? $GLOBALS['t_options'][$key] : $default; }
    function add_option($key, $value, $deprecated = '', $autoload = 'yes') {
        if (array_key_exists($key, $GLOBALS['t_options'])) return false;
        $GLOBALS['t_options'][$key] = $value;
        return true;
    }
    function update_option($key, $value, $autoload = null) { $GLOBALS['t_options'][$key] = $value; return true; }
    function delete_option($key) { unset($GLOBALS['t_options'][$key]); return true; }
    function get_transient($key) {
        if (!isset($GLOBALS['t_transients'][$key])) return false;
        $row = $GLOBALS['t_transients'][$key];
        if (!empty($row['expires']) && $row['expires'] < time()) { unset($GLOBALS['t_transients'][$key]); return false; }
        return $row['value'];
    }
    function set_transient($key, $value, $expiration = 0) {
        $GLOBALS['t_transients'][$key] = ['value' => $value, 'expires' => $expiration ? time() + $expiration : 0];
        return true;
    }
    function delete_transient($key) { unset($GLOBALS['t_transients'][$key]); return true; }
    function get_post_meta($id, $key, $single = false) { return $GLOBALS['t_meta'][(int) $id][$key] ?? ($single ? '' : []); }
    function update_post_meta($id, $key, $value) { $GLOBALS['t_meta'][(int) $id][$key] = $value; return true; }
    function delete_post_meta($id, $key) { unset($GLOBALS['t_meta'][(int) $id][$key]); return true; }
    function get_post($id) { return $GLOBALS['t_posts'][(int) $id] ?? null; }
    function wp_mkdir_p($dir) { return is_dir($dir) || mkdir($dir, 0777, true); }
    function apply_filters($tag, $value) { return $value; }
    function current_time($type) { return '2026-12-18 12:00:00'; }
    function get_current_user_id() { return 7; }
    function wp_generate_uuid4() { static $n = 0; return 'uuid-' . ++$n; }
    function wp_generate_password($length = 12, $special = true, $extra = false) { return str_repeat('x', (int) $length); }
    function sanitize_text_field($value) { return trim((string) $value); }
    function sanitize_key($value) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value)); }
    function sanitize_file_name($value) { return basename(str_replace('\\', '/', (string) $value)); }
    function sanitize_title($value) { return strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string) $value)); }
    function wp_unslash($value) { return is_string($value) ? stripslashes($value) : $value; }
    function absint($value) { return abs((int) $value); }
    function wp_json_encode($value) { return json_encode($value); }
    function __($text, $domain = null) { return $text; }
    function wp_strip_all_tags($text, $remove_breaks = false) { return strip_tags((string) $text); }

    class WP_Error {
        private $code;
        private $message;
        public function __construct($code = '', $message = '') { $this->code = $code; $this->message = $message; }
        public function get_error_message() { return $this->message; }
        public function get_error_code() { return $this->code; }
    }
    function is_wp_error($value) { return $value instanceof WP_Error; }

    class TestJsonResponse extends Exception {
        public $success;
        public $data;
        public function __construct($success, $data) { parent::__construct('json response'); $this->success = $success; $this->data = $data; }
    }
    function wp_send_json_error($data = null, $status_code = null) { throw new TestJsonResponse(false, $data); }
    function wp_send_json_success($data = null, $status_code = null) { throw new TestJsonResponse(true, $data); }

    function wp_insert_post($args, $wp_error = false) {
        $GLOBALS['t_insert_calls']++;
        $GLOBALS['t_insert_wp_error_arg'] = $wp_error;
        return $GLOBALS['t_insert_result'];
    }
    function get_edit_post_link($id, $context = 'display') { return 'https://example.test/wp-admin/post.php?post=' . (int) $id . '&action=edit'; }
    function get_permalink($id) { return 'https://example.test/?p=' . (int) $id; }
    function get_the_title($id) { return 'Title'; }
    function wp_update_post($args, $wp_error = false) { return 0; }
    function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
    function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }

    trait Lisun_Manual_Nonce_Trait {
        private static function check_nonce() {}
    }
    // Stub table layout so prepare_import_content stays pure in this test.
    class Lisun_Manual_Table_Layout {
        public static function apply_table_widths($content) { return $content; }
        public static function apply_to_content($content) { return $content; }
    }
    // Stub parser: only used by the sync/batch failure-path tests.
    class Lisun_Manual_Import_Parser {
        public function parse($filepath) {
            return [
                'title'             => 'Stub title',
                'blocks'            => ['<p>Stub body</p>'],
                'original_filename' => 'doc_test.docx',
            ];
        }
    }

    require dirname(__DIR__) . '/includes/class-import.php';

    $rc = new ReflectionClass('Lisun_Manual_Import');
    $acquire = $rc->getMethod('acquire_import_lock');
    t_accessible($acquire);
    $release = $rc->getMethod('release_import_lock');
    t_accessible($release);
    $save_backup = $rc->getMethod('save_docx_backup');
    t_accessible($save_backup);
    $save_snapshot = $rc->getMethod('save_replace_snapshot');
    t_accessible($save_snapshot);
    $remember = $rc->getMethod('remember_import_done');
    t_accessible($remember);
    $migrate = $rc->getMethod('migrate_legacy_docx_for_post');
    t_accessible($migrate);

    try {
        // ---- private DOCX storage -------------------------------------------------
        $private_dir = Lisun_Manual_Import::get_private_docx_dir();
        t_check(strpos($private_dir, '.lisun-manual-private/') !== false, 'default private dir should be .lisun-manual-private/');
        t_check(strpos($private_dir, $root . '/site/') !== 0, 'private dir must be outside the site web root');
        $GLOBALS['t_blog_id'] = 2;
        $other_blog_dir = Lisun_Manual_Import::get_private_docx_dir();
        $GLOBALS['t_blog_id'] = 1;
        t_check($private_dir !== $other_blog_dir && strpos($other_blog_dir, '.lisun-manual-private/') !== false,
            'same install with different blog IDs gets separate private DOCX directories');
        t_check(strpos(LISUN_MANUAL_PATH, 'plugin/') !== false, 'test plugin path is temporary');

        // Legacy post 5 points at public backups/zh_5.docx.
        $GLOBALS['t_meta'][5]['_lisun_manual_docx_path'] = $root . '/plugin/backups/zh_5.docx';
        $save_backup->invoke(null, 5, $new_source, false);
        $meta5 = $GLOBALS['t_meta'][5]['_lisun_manual_docx_path'] ?? '';
        t_check(strpos($meta5, $private_dir) === 0, 'new DOCX backup must be stored in the private dir');
        t_check(is_file($meta5) && file_get_contents($meta5) === 'new-docx-content', 'new DOCX backup file content must match source');
        t_check(strpos($meta5, 'backups/') === false, 'new meta must not keep public backups path');
        $legacy_files = glob($private_dir . 'legacy/*zh_5.docx');
        t_check(!empty($legacy_files) && file_get_contents($legacy_files[0]) === 'legacy-docx-5', 'old public DOCX should be copied into private legacy dir');
        t_check(is_file($root . '/plugin/backups/zh_5.docx'), 'legacy public file is intentionally left for rollback/cleanup');

        // Replace snapshot: migrates old path, copies snapshot into private replacements/.
        $GLOBALS['t_meta'][6]['_lisun_manual_docx_path'] = $root . '/plugin/backups/zh_6.docx';
        $save_snapshot->invoke(null, 6);
        $meta6 = $GLOBALS['t_meta'][6]['_lisun_manual_docx_path'] ?? '';
        t_check(strpos($meta6, $private_dir . 'legacy/') === 0, 'legacy docx_path meta migrated to private legacy dir');
        $history = $GLOBALS['t_meta'][6]['_lisun_manual_replace_history'] ?? [];
        $last = end($history);
        t_check(is_array($last), 'replace history entry written');
        t_check(strpos($last['docx_copy'], $private_dir . 'replacements/') === 0, 'snapshot copy must be in private replacements dir');
        t_check(is_file($last['docx_copy']) && file_get_contents($last['docx_copy']) === 'legacy-docx-6', 'snapshot copy content preserved');
        t_check(strpos($last['docx_path'], $private_dir) === 0, 'history docx_path migrated to private dir');

        // ---- atomic single-winner import lock -------------------------------------
        $lock1 = $acquire->invoke(null, $stored, 'job-1');
        t_check(!empty($lock1['acquired']), 'first lock acquisition wins');
        $lock2 = $acquire->invoke(null, $stored, 'job-2');
        t_check(empty($lock2['acquired']), 'second concurrent acquisition must be rejected');
        t_check(($lock2['holder']['job_id'] ?? '') === 'job-1', 'busy result exposes the holder job id');
        $release->invoke(null, $stored, $lock1['token']);
        $lock3 = $acquire->invoke(null, $stored, 'job-3');
        t_check(!empty($lock3['acquired']), 'lock can be re-acquired after release');
        $release->invoke(null, $stored, $lock3['token']);

        // Wrong token must not release someone else's lock.
        $lock4 = $acquire->invoke(null, $stored, 'job-4');
        $release->invoke(null, $stored, 'totally-wrong-token');
        $still = $acquire->invoke(null, $stored, 'job-5');
        t_check(empty($still['acquired']), 'release with wrong token must not clear the lock');
        $release->invoke(null, $stored, $lock4['token']);

        $GLOBALS['t_options']['lisun_uploaded_docs'] = [
            $stored => ['filename' => $stored, 'stored_name' => $stored, 'stored_path' => $filepath],
        ];

        // ---- wp_insert_post(..., true) failure: no success, source file retained, lock released
        $_POST = ['stored_name' => $stored, 'post_title' => 'T'];
        $GLOBALS['t_insert_result'] = 0;
        $GLOBALS['t_insert_calls'] = 0;
        $GLOBALS['t_insert_wp_error_arg'] = null;
        $sync_response = null;
        try {
            Lisun_Manual_Import::ajax_do_import();
        } catch (TestJsonResponse $e) {
            $sync_response = $e;
        }
        while (ob_get_level() > 0) { ob_end_clean(); }
        t_check($sync_response instanceof TestJsonResponse && $sync_response->success === false, 'sync import must return error when insert returns 0');
        t_check(strpos((string) ($sync_response->data['message'] ?? ''), '未返回文章 ID') !== false, 'sync error should mention missing post ID');
        t_check($GLOBALS['t_insert_calls'] === 1 && $GLOBALS['t_insert_wp_error_arg'] === true, 'sync wp_insert_post must be called with $wp_error=true');
        t_check(is_file($filepath), 'failed sync import must NOT delete the source DOCX');
        $after_fail = $acquire->invoke(null, $stored, 'probe');
        t_check(!empty($after_fail['acquired']), 'import lock must be released after failure');
        $release->invoke(null, $stored, $after_fail['token']);

        // WP_Error from insert must surface its message and not unlink.
        $GLOBALS['t_insert_result'] = new WP_Error('db_error', 'database insert blocked');
        $sync_error = null;
        try {
            Lisun_Manual_Import::ajax_do_import();
        } catch (TestJsonResponse $e) {
            $sync_error = $e;
        }
        while (ob_get_level() > 0) { ob_end_clean(); }
        t_check($sync_error instanceof TestJsonResponse && $sync_error->success === false, 'sync import must return error on WP_Error');
        t_check(($sync_error->data['message'] ?? '') === 'database insert blocked', 'WP_Error message should be surfaced');
        t_check(is_file($filepath), 'WP_Error import must keep the source DOCX');

        // ---- completed record prevents duplicate insert ---------------------------------
        $remember->invoke(null, $stored, 'job-done-1', ['post_id' => 77, 'edit_url' => 'https://example.test/edit-77']);
        $GLOBALS['t_insert_result'] = 123;
        $GLOBALS['t_insert_calls'] = 0;
        $done_response = null;
        try {
            Lisun_Manual_Import::ajax_do_import();
        } catch (TestJsonResponse $e) {
            $done_response = $e;
        }
        while (ob_get_level() > 0) { ob_end_clean(); }
        t_check($done_response instanceof TestJsonResponse && $done_response->success === true, 'repeat import returns remembered success');
        t_check(($done_response->data['post_id'] ?? 0) === 77, 'repeat import returns original post id');
        t_check($GLOBALS['t_insert_calls'] === 0, 'completed record must prevent a second wp_insert_post');
        delete_transient('lisun_import_done_' . md5($stored));

        // ---- batch failure: same $wp_error and no unlink / lock leak ---------------------------
        $_POST = ['stored_names' => [$stored]];
        $GLOBALS['t_insert_result'] = 0;
        $GLOBALS['t_insert_calls'] = 0;
        $GLOBALS['t_insert_wp_error_arg'] = null;
        $batch_response = null;
        try {
            Lisun_Manual_Import::ajax_batch_import();
        } catch (TestJsonResponse $e) {
            $batch_response = $e;
        }
        while (ob_get_level() > 0) { ob_end_clean(); }
        t_check($batch_response instanceof TestJsonResponse && $batch_response->success === true, 'batch response wrapper is success');
        t_check(($batch_response->data['ok'] ?? -1) === 0 && ($batch_response->data['fail'] ?? 0) === 1, 'batch must count the insert failure as fail');
        t_check(strpos((string) ($batch_response->data['results'][0]['message'] ?? ''), '未返回文章 ID') !== false, 'batch failure should mention missing post ID');
        t_check($GLOBALS['t_insert_calls'] === 1 && $GLOBALS['t_insert_wp_error_arg'] === true, 'batch wp_insert_post must pass $wp_error=true');
        t_check(is_file($filepath), 'batch failure must NOT delete the source DOCX');
        $after_batch = $acquire->invoke(null, $stored, 'probe');
        t_check(!empty($after_batch['acquired']), 'batch per-file lock must be released after failure');
        $release->invoke(null, $stored, $after_batch['token']);

        echo "PASS private DOCX storage + legacy migration/fallback\n";
        echo "PASS import lock single winner / wrong-token safety / failure release\n";
        echo "PASS sync+batch wp_insert_post wp_error=true failure keeps source file\n";
        echo "PASS completed import record prevents duplicate insert\n";
    } finally {
        t_rmdir($root);
    }
}

try {
    if ($section === '--parser') {
        run_parser_section();
    } elseif ($section === '--import') {
        run_import_section();
    } else {
        throw new RuntimeException('unknown section');
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
}
