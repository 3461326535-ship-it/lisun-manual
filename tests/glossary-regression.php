<?php
/**
 * Standalone CLI regression test for the glossary M1-5 fixes:
 *   php tests/glossary-regression.php
 *
 * Uses only small WordPress stubs (no WordPress bootstrap, no database).
 */

if (PHP_SAPI !== 'cli') exit;

define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');

$GLOBALS['t_options'] = [];
$GLOBALS['t_post_meta'] = [];
$GLOBALS['t_admin'] = true;
$GLOBALS['t_title_hook'] = null;

class GlossaryTestExit extends Exception {
    public $data;
    public $success;
    public function __construct($data, $success) {
        parent::__construct('json exit');
        $this->data = $data;
        $this->success = $success;
    }
}

class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct($code = '', $message = '', $data = '') {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error($thing) { return $thing instanceof WP_Error; }

function absint($value) { return abs((int) $value); }
function __($text, $domain = null) { return (string) $text; }
function wp_unslash($value) {
    if (is_array($value)) return array_map('wp_unslash', $value);
    return is_string($value) ? stripslashes($value) : $value;
}
function sanitize_text_field($value) {
    if (is_array($value)) return array_map('sanitize_text_field', $value);
    return trim(strip_tags((string) $value));
}
function sanitize_textarea_field($value) {
    return trim(strip_tags((string) $value));
}
function sanitize_key($value) {
    return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $value));
}
function get_option($name, $default = false) {
    return array_key_exists($name, $GLOBALS['t_options']) ? $GLOBALS['t_options'][$name] : $default;
}
function update_option($name, $value, $autoload = null) {
    $GLOBALS['t_options'][$name] = $value;
    return true;
}
function delete_option($name) {
    unset($GLOBALS['t_options'][$name]);
    return true;
}
function current_time($type = 'mysql') {
    if ($type === 'timestamp') return time();
    if ($type === 'Y/m/d') return date('Y/m/d');
    if ($type === 'Y') return date('Y');
    return date('Y-m-d H:i:s');
}
function wp_generate_uuid4() {
    $hex = md5(uniqid('', true) . mt_rand(1000, 999999));
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
        . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
}
function wp_json_encode($value) {
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
function wp_verify_nonce($nonce, $action) {
    return $nonce === 'good' && $action === 'lisun_manual_nonce';
}
function wp_create_nonce($action) { return 'good'; }
function check_ajax_referer($action, $query_arg = false, $stop = true) {
    if ($action !== 'lisun_manual_nonce' || !$query_arg) return false;
    return (($_POST[$query_arg] ?? '') === 'good') ? 1 : false;
}
function current_user_can($capability) {
    $args = func_get_args();
    if ($capability === 'manage_options') return $GLOBALS['t_admin'];
    if ($capability === 'edit_post') {
        return !empty($GLOBALS['t_can_edit_post'])
            && (int) ($args[1] ?? 0) === (int) ($GLOBALS['t_edit_post_id'] ?? 0);
    }
    return false;
}
function get_post_type($post_id) {
    return (string) ($GLOBALS['t_post_type'] ?? 'manual');
}
function wp_send_json_error($data = null, $status = null) {
    throw new GlossaryTestExit($data, false);
}
function wp_send_json_success($data = null) {
    throw new GlossaryTestExit($data, true);
}
function get_the_title($post_id) {
    if (!empty($GLOBALS['t_title_hook'])) {
        $hook = $GLOBALS['t_title_hook'];
        $GLOBALS['t_title_hook'] = null;
        $hook((int) $post_id);
    }
    return 'Title ' . (int) $post_id;
}
function get_current_user_id() { return 1; }
function get_post_meta($post_id, $key, $single = false) {
    $all = $GLOBALS['t_post_meta'][$post_id][$key] ?? null;
    if ($all === null) return $single ? '' : [];
    return $single ? $all : (array) $all;
}
function update_post_meta($post_id, $key, $value) {
    $GLOBALS['t_post_meta'][$post_id][$key] = $value;
    return true;
}
function update_meta_cache($type, $ids) { return true; }

class WP_REST_Response {
    public $data;
    public $status;
    public function __construct($data = null, $status = 200) {
        $this->data = $data;
        $this->status = $status;
    }
    public function get_data() { return $this->data; }
    public function get_status() { return $this->status; }
}

class GlossaryTestRequest {
    private $params;
    public function __construct($params) { $this->params = $params; }
    public function get_param($key, $default = null) {
        return array_key_exists($key, $this->params) ? $this->params[$key] : $default;
    }
}

require dirname(__DIR__) . '/includes/trait-nonce.php';
require dirname(__DIR__) . '/includes/class-glossary.php';
require dirname(__DIR__) . '/includes/class-glossary-apply.php';

$GLOBALS['t_fail'] = 0;
$GLOBALS['t_pass'] = 0;
function check($condition, $label, $detail = '') {
    if ($condition) {
        $GLOBALS['t_pass']++;
        echo "PASS $label\n";
    } else {
        $GLOBALS['t_fail']++;
        echo "FAIL $label" . ($detail !== '' ? " :: $detail" : '') . "\n";
    }
}

function make_term($id, $zh, $en) {
    return [
        'term_id' => $id,
        'zh' => $zh,
        'en' => $en,
        'note' => '',
        'category' => 'manual',
        'scope' => 'article',
        'import_date' => '2026/01/01',
    ];
}

function reset_glossary_options($terms = []) {
    $GLOBALS['t_options'] = [
        'lisun_glossary' => array_values($terms),
        'lisun_glossary_revision' => 1,
        'lisun_glossary_term_revisions' => [],
        'lisun_glossary_term_snapshots' => [],
    ];
    $GLOBALS['t_post_meta'] = [];
}

function apply_private_method($method, $args = []) {
    $m = new ReflectionMethod('Lisun_Manual_Glossary', $method);
    if (PHP_VERSION_ID < 80100) $m->setAccessible(true);
    return $m->invokeArgs(null, $args);
}

/* -------------------------------------------------------------------------
 * 1. REST /glossary: warnings do not block a whole-table sync; only errors do.
 * ---------------------------------------------------------------------- */
$voltId = 'term_' . str_pad('a1', 24, '0', STR_PAD_LEFT);
$volt = make_term($voltId, '电压表', 'voltmeter');
reset_glossary_options([$volt]);
$warningEntries = [
    $volt,
    [
        'term_id' => '',
        'zh' => '电压',
        'en' => 'voltage',
        'note' => '',
        'category' => 'manual',
        'scope' => 'article',
        'import_date' => '2026/01/01',
    ],
];
$response = Lisun_Manual_Glossary::rest_update_glossary(new GlossaryTestRequest(['glossary' => $warningEntries]));
check($response->get_status() === 200, 'REST warning-only glossary returns 200');
check(!isset($response->get_data()['error']), 'REST warning response has no error key');
check(!empty($response->get_data()['warnings']), 'REST 200 response keeps warning details');
check(count($response->get_data()['warnings'] ?? []) > 0
    && ($response->get_data()['warnings'][0]['severity'] ?? '') === 'warning', 'warnings are severity=warning');
check(($response->get_data()['total'] ?? 0) === 2, 'REST warning sync saved both terms');
check(count((array) get_option('lisun_glossary', [])) === 2, 'warning sync persisted the glossary option');

reset_glossary_options([$volt]);
$duplicateEntries = [
    ['term_id' => '', 'zh' => '电压', 'en' => 'voltage', 'note' => '', 'category' => 'manual', 'scope' => 'article', 'import_date' => '2026/01/01'],
    ['term_id' => '', 'zh' => '电压', 'en' => 'voltage', 'note' => '', 'category' => 'manual', 'scope' => 'article', 'import_date' => '2026/01/01'],
];
$response = Lisun_Manual_Glossary::rest_update_glossary(new GlossaryTestRequest(['glossary' => $duplicateEntries]));
check($response->get_status() === 409, 'REST error-level issue still returns 409');
$errorIssues = $response->get_data()['issues'] ?? [];
$onlyErrors = !empty($errorIssues);
foreach ($errorIssues as $issue) {
    if (($issue['severity'] ?? 'error') === 'warning') $onlyErrors = false;
}
check($onlyErrors, 'REST 409 lists only error-level issues');
check(count((array) get_option('lisun_glossary', [])) === 1, 'rejected REST sync did not modify glossary');

/* -------------------------------------------------------------------------
 * 2. CSV export authorization: POST nonce works; explicit GET nonce also works
 *    but a missing/wrong nonce or a non-admin is always rejected.
 * ---------------------------------------------------------------------- */
function try_export_authorization($post, $get, $isAdmin) {
    $_POST = $post;
    $_GET = $get;
    $GLOBALS['t_admin'] = $isAdmin;
    try {
        apply_private_method('authorize_export', []);
        return ['ok' => true, 'message' => ''];
    } catch (GlossaryTestExit $e) {
        return ['ok' => false, 'message' => (string) ($e->data['message'] ?? '')];
    }
}
$cases = [
    ['POST good nonce + admin', ['_nonce' => 'good'], [], true, true],
    ['POST good nonce + non-admin', ['_nonce' => 'good'], [], false, false],
    ['POST bad nonce + admin', ['_nonce' => 'bad'], [], true, false],
    ['POST missing nonce falls through to GET (missing) -> reject', ['format' => 'csv'], [], true, false],
    ['GET good nonce + admin', [], ['_nonce' => 'good'], true, true],
    ['GET good nonce + non-admin', [], ['_nonce' => 'good'], false, false],
    ['GET missing nonce + admin', [], [], true, false],
    ['GET bad nonce + admin', [], ['_nonce' => 'bad'], true, false],
];
foreach ($cases as $case) {
    $result = try_export_authorization($case[1], $case[2], $case[3]);
    check($result['ok'] === $case[4], 'export auth: ' . $case[0], $result['message']);
}
$exportSource = file_get_contents(dirname(__DIR__) . '/includes/class-glossary.php');
check(strpos($exportSource, "wp_verify_nonce(\$nonce, 'lisun_manual_nonce')") !== false
    && strpos($exportSource, "current_user_can('manage_options')") !== false,
    'export GET path verifies nonce and capability');
$templateSource = file_get_contents(dirname(__DIR__) . '/templates/admin/glossary-list.php');
check(strpos($templateSource, "window.location.href = ajaxurl + '?action=lisun_export_glossary") === false
    && strpos($templateSource, "action: ajaxurl, style: 'display:none;'") !== false,
    'glossary list export uses a POST form instead of a GET URL');

// Per-manual term panel: nonce field action and handler check must agree.
check(strpos($exportSource, "wp_nonce_field('lisun_manual_nonce', 'lisun_post_terms_nonce')") !== false,
    'post term metabox uses the lisun_manual_nonce action');
check(preg_match('/private static function check_post_term_access\(\)\s*\{\s*self::check_nonce_only\(\);/', $exportSource) === 1
    && strpos($exportSource, "current_user_can('edit_post', \$post_id)") !== false,
    'post term handlers verify nonce then edit_post capability');
function try_post_term_access($post, $isAdmin, $canEdit, $postType = 'manual') {
    $_POST = $post;
    $GLOBALS['t_admin'] = $isAdmin;
    $GLOBALS['t_can_edit_post'] = $canEdit;
    $GLOBALS['t_edit_post_id'] = 55;
    $GLOBALS['t_post_type'] = $postType;
    try {
        $m = new ReflectionMethod('Lisun_Manual_Glossary', 'check_post_term_access');
        if (PHP_VERSION_ID < 80100) $m->setAccessible(true);
        return ['ok' => true, 'post_id' => $m->invoke(null), 'message' => ''];
    } catch (GlossaryTestExit $e) {
        return ['ok' => false, 'post_id' => 0, 'message' => (string) ($e->data['message'] ?? '')];
    }
}
$r = try_post_term_access(['_nonce' => 'good', 'post_id' => 55], false, true);
check($r['ok'] && $r['post_id'] === 55, 'post term access: valid nonce + edit_post (non-admin editor) allowed', $r['message']);
$r = try_post_term_access(['_nonce' => 'bad', 'post_id' => 55], true, true);
check(!$r['ok'], 'post term access: bad nonce rejected');
$r = try_post_term_access(['_nonce' => 'good', 'post_id' => 55], true, false);
check(!$r['ok'], 'post term access: nonce alone does not grant edit_post');
$r = try_post_term_access(['_nonce' => 'good', 'post_id' => 55], true, true);
$r2 = try_post_term_access(['_nonce' => 'good', 'post_id' => 55], true, true, 'post');
check($r['ok'] && !$r2['ok'], 'post term access: only manual post type is accepted');
$GLOBALS['t_admin'] = true;
$GLOBALS['t_can_edit_post'] = false;
$_POST = [];

/* -------------------------------------------------------------------------
 * 3. ajax_save(): an unknown term_id must not fall back to the stale index.
 * ---------------------------------------------------------------------- */
$termA = make_term('term_' . str_pad('a2', 24, '0', STR_PAD_LEFT), '电流', 'current');
$termB = make_term('term_' . str_pad('a3', 24, '0', STR_PAD_LEFT), '电压', 'voltage');
reset_glossary_options([$termA, $termB]);
$_POST = [
    '_nonce' => 'good',
    'term_id' => 'term_' . str_pad('ff', 24, '0', STR_PAD_LEFT),
    'index' => '1',
    'zh' => '电压',
    'en' => 'SHOULD NOT BE SAVED',
    'note' => '',
    'category' => 'manual',
    'scope' => 'article',
];
$threw = null;
try {
    Lisun_Manual_Glossary::ajax_save();
} catch (GlossaryTestExit $e) {
    $threw = $e;
}
check($threw !== null && !$threw->success
    && strpos((string) ($threw->data['message'] ?? ''), '不存在') !== false,
    'ajax_save stale term_id returns "术语不存在"');
$afterStale = get_option('lisun_glossary', []);
check(($afterStale[1]['en'] ?? '') === 'voltage', 'ajax_save stale term_id did not overwrite another term');

// Legacy clients that send no term_id may still address a row by index.
reset_glossary_options([$termA, $termB]);
$_POST = [
    '_nonce' => 'good',
    'term_id' => '',
    'index' => '1',
    'zh' => '电压',
    'en' => 'potential difference',
    'confirm_warnings' => '1',
    'note' => '',
    'category' => 'manual',
    'scope' => 'article',
];
$threw = null;
try {
    Lisun_Manual_Glossary::ajax_save();
} catch (GlossaryTestExit $e) {
    $threw = $e;
}
check($threw !== null && $threw->success, 'ajax_save without term_id keeps index fallback');
check((get_option('lisun_glossary', [])[1]['en'] ?? '') === 'potential difference',
    'ajax_save index fallback updated the requested row');
$_POST = [];
$_GET = [];
$GLOBALS['t_admin'] = true;

/* -------------------------------------------------------------------------
 * 4. Trash -> restore must keep the per-term revision when zh/en are unchanged.
 * ---------------------------------------------------------------------- */
$revTerm = make_term('term_' . str_pad('b1', 24, '0', STR_PAD_LEFT), '漏电流', 'leakage current');
reset_glossary_options([$revTerm]);
$GLOBALS['t_options']['lisun_glossary_revision'] = 4;
$GLOBALS['t_options']['lisun_glossary_term_revisions'] = [$revTerm['term_id'] => 4];

apply_private_method('persist_entries', [[], [$revTerm]]);
check((int) (get_option('lisun_glossary_term_revisions', [])[$revTerm['term_id']] ?? 0) === 4,
    'moving a term to trash keeps its term revision');
$snapshotAfterDelete = get_option('lisun_glossary_term_snapshots', [])[$revTerm['term_id']] ?? null;
check($snapshotAfterDelete === ['漏电流', 'leakage current'], 'trash keeps the zh/en snapshot');

apply_private_method('persist_entries', [[$revTerm], []]);
check((int) (get_option('lisun_glossary_term_revisions', [])[$revTerm['term_id']] ?? 0) === 4,
    'restoring the same zh/en keeps the old term revision');
check((int) get_option('lisun_glossary_revision', 0) === 6, 'delete+restore still advances the global revision');
$sameSnapshot = new ReflectionMethod('Lisun_Manual_Glossary_Apply', 'same_term_snapshot');
if (PHP_VERSION_ID < 80100) $sameSnapshot->setAccessible(true);
check($sameSnapshot->invoke(null,
    ['zh' => '漏电流', 'en' => 'leakage current', 'term_revision' => 4],
    ['zh' => '漏电流', 'en' => 'leakage current', 'term_revision' => Lisun_Manual_Glossary::get_term_revision($revTerm['term_id'])]
) === true, 'pre-trash application snapshot still matches the restored term');

$noteChanged = $revTerm;
$noteChanged['note'] = 'only a note';
apply_private_method('persist_entries', [[$noteChanged], [$revTerm]]);
check((int) (get_option('lisun_glossary_term_revisions', [])[$revTerm['term_id']] ?? 0) === 4,
    'note-only edit does not change the term revision');

$enChanged = $revTerm;
$enChanged['en'] = 'leakage';
apply_private_method('persist_entries', [[$enChanged], [$noteChanged]]);
check((int) (get_option('lisun_glossary_term_revisions', [])[$revTerm['term_id']] ?? 0) === 8,
    'real zh/en change still advances the term revision');
check(get_option('lisun_glossary_term_snapshots', [])[$revTerm['term_id']] === ['漏电流', 'leakage'],
    'snapshot updated after a semantic change');

/* -------------------------------------------------------------------------
 * 5. Batched list lookup, post-level undo meta and read-only history.
 * ---------------------------------------------------------------------- */
class GlossaryTestDb {
    public $prefix = 'wp_';
    public $rows = [];
    public $queries = [];
    public $dbh = false;
    public $locks = [];
    public $deny_lock = false;
    public $insert_calls = 0;
    public $last_error = '';
    public function prepare($sql, ...$args) {
        if (count($args) === 1 && is_array($args[0])) $args = $args[0];
        $i = 0;
        return preg_replace_callback('/%(s|d)/', function ($m) use (&$i, $args) {
            $value = $args[$i++] ?? '';
            if ($m[1] === 'd') return (string) (int) $value;
            return "'" . addslashes((string) $value) . "'";
        }, $sql);
    }
    public function get_results($sql, $format = null) {
        $this->queries[] = $sql;
        if (strpos($sql, 'lisun_translate_queue') !== false) return [];
        $rows = $this->rows;
        if (preg_match('/term_id IN \(([^)]*)\)/', $sql, $m)) {
            $ids = array_map(function ($s) { return trim($s, " '\""); }, explode(',', $m[1]));
            $rows = array_values(array_filter($rows, function ($r) use ($ids) {
                return in_array((string) $r['term_id'], $ids, true);
            }));
        } elseif (preg_match("/term_id = '([^']+)'/", $sql, $m)) {
            $rows = array_values(array_filter($rows, function ($r) use ($m) {
                return (string) $r['term_id'] === $m[1];
            }));
        }
        usort($rows, function ($a, $b) {
            return strcmp((string) $b['created_at'], (string) $a['created_at']);
        });
        if (preg_match('/LIMIT (\d+)/', $sql, $m)) $rows = array_slice($rows, 0, (int) $m[1]);
        return $rows;
    }
    public function get_row($sql, $format = null) {
        $this->queries[] = $sql;
        if (preg_match("/batch_id = '([^']+)'/", $sql, $m)) {
            foreach ($this->rows as $row) {
                if ((string) $row['batch_id'] === $m[1]) return $row;
            }
        }
        return null;
    }
    public function update($table, $data, $where) {
        $this->queries[] = 'UPDATE ' . $table;
        $changed = 0;
        foreach ($this->rows as &$row) {
            $match = true;
            foreach ($where as $key => $value) {
                if ((string) ($row[$key] ?? '') !== (string) $value) { $match = false; break; }
            }
            if (!$match) continue;
            foreach ($data as $key => $value) $row[$key] = $value;
            $changed++;
        }
        unset($row);
        return $changed;
    }
    public function insert($table, $data, $format = null) {
        $this->queries[] = 'INSERT ' . $table;
        $this->insert_calls++;
        $this->rows[] = $data;
        return 1;
    }
    public function query($sql) {
        $this->queries[] = $sql;
        return 0;
    }
    public function get_var($sql) {
        $this->queries[] = $sql;
        if (strpos($sql, 'GET_LOCK(') !== false) {
            $this->locks[] = ['GET_LOCK', $sql];
            return $this->deny_lock ? '0' : '1';
        }
        if (strpos($sql, 'RELEASE_LOCK(') !== false) {
            $this->locks[] = ['RELEASE_LOCK', $sql];
            return '1';
        }
        return null;
    }
}

function reset_apply_caches() {
    foreach (['latest_cache' => [], 'list_state_cache' => null, 'job_locks' => []] as $name => $value) {
        $p = new ReflectionProperty('Lisun_Manual_Glossary_Apply', $name);
        if (PHP_VERSION_ID < 80100) $p->setAccessible(true);
        $p->setValue(null, $value);
    }
}

function add_test_batch($db, $term, $batch_id, $apps, $created, $status = 'done') {
    $snapshot = [
        'term_id' => $term['term_id'],
        'zh' => $term['zh'],
        'en' => $term['en'],
        'term_revision' => 1,
    ];
    $db->rows[] = [
        'batch_id' => $batch_id,
        'term_id' => $term['term_id'],
        'status' => $status,
        'total_jobs' => count($apps),
        'skipped_jobs' => 0,
        'created_at' => gmdate('Y-m-d H:i:s', $created),
        'updated_at' => gmdate('Y-m-d H:i:s', $created),
        'details_json' => json_encode(['term' => $snapshot, 'scope' => 'all', 'applications' => $apps]),
    ];
}

$pageTerms = [];
$pageRevisions = [];
$db = new GlossaryTestDb();
for ($i = 1; $i <= 50; $i++) {
    $t = make_term('term_' . sprintf('%024x', $i), '工业术语' . $i, 'industrial term ' . $i);
    $pageTerms[] = $t;
    $pageRevisions[$t['term_id']] = 1;
    add_test_batch($db, $t, 'page-' . $i, [
        ['post_id' => 1000 + $i, 'status' => 'done', 'pushed' => true],
    ], 1700000000 - $i);
}
$GLOBALS['t_options'] = [
    'lisun_glossary' => $pageTerms,
    'lisun_glossary_revision' => 1,
    'lisun_glossary_term_revisions' => $pageRevisions,
];
$GLOBALS['t_post_meta'] = [];
$GLOBALS['wpdb'] = $db;
reset_apply_caches();
$before = count($db->queries);
$batchResult = Lisun_Manual_Glossary_Apply::latest_for_terms(array_column($pageTerms, 'term_id'));
$queryDelta = count($db->queries) - $before;
check(count($batchResult) === 50, 'latest_for_terms returns a summary for every term');
$allOne = true;
foreach ($batchResult as $summary) {
    if (!is_array($summary) || ($summary['current_applied_count'] ?? null) !== 1) $allOne = false;
}
check($allOne, 'latest_for_terms current_applied_count matches the single-term lookup');
check($queryDelta === 2, 'latest_for_terms runs a fixed 2 queries for 50 terms', 'queries=' . $queryDelta);

// Post-level undo sources must be honoured by the list counter.
$metaTerm = make_term('term_' . substr(md5('meta-term'), 0, 24), '术语meta', 'meta term');
$cleanTerm = make_term('term_' . substr(md5('clean-term'), 0, 24), '术语clean', 'clean term');
$db = new GlossaryTestDb();
add_test_batch($db, $metaTerm, 'bm', [
    ['post_id' => 7, 'status' => 'done', 'applied_revision_id' => 33],
    ['post_id' => 8, 'status' => 'done', 'applied_revision_id' => 44],
], 1700000100);
add_test_batch($db, $cleanTerm, 'bc', [
    ['post_id' => 9, 'status' => 'done', 'applied_revision_id' => 55],
], 1700000100);
$GLOBALS['t_options'] = [
    'lisun_glossary' => [$metaTerm, $cleanTerm],
    'lisun_glossary_revision' => 1,
    'lisun_glossary_term_revisions' => [$metaTerm['term_id'] => 1, $cleanTerm['term_id'] => 1],
];
$GLOBALS['t_post_meta'] = [
    7 => ['_lisun_manual_glossary_undo_index' => [
        $metaTerm['term_id'] => ['33' => [
            'undone' => true, 'batch_id' => 'bm', 'applied_revision_id' => 33,
        ]],
    ]],
    8 => ['_lisun_manual_glossary_apply_history' => [[
        'post_id' => 8, 'batch_id' => 'bm', 'applied_revision_id' => 44, 'undone' => true,
    ]]],
];
$GLOBALS['wpdb'] = $db;
reset_apply_caches();
$metaResult = Lisun_Manual_Glossary_Apply::latest_for_terms([$metaTerm['term_id'], $cleanTerm['term_id']]);
check(($metaResult[$metaTerm['term_id']]['current_applied_count'] ?? null) === 0,
    'latest_for_term count respects post undo_index and legacy history meta');
check(($metaResult[$metaTerm['term_id']]['current_status'] ?? '') === 'stale',
    'latest_for_term shows stale when all applications are undone via post meta');
check(($metaResult[$cleanTerm['term_id']]['current_applied_count'] ?? null) === 1,
    'unrelated term keeps its applied count');

// history() over a terminal batch must not UPDATE the batch row / updated_at.
$histTerm = make_term('term_' . substr(md5('hist-term'), 0, 24), '术语hist', 'hist term');
$db = new GlossaryTestDb();
add_test_batch($db, $histTerm, 'bh', [['post_id' => 12, 'status' => 'failed']], 1700000200, 'done');
$originalUpdatedAt = $db->rows[0]['updated_at'];
$GLOBALS['t_options'] = [
    'lisun_glossary' => [$histTerm],
    'lisun_glossary_revision' => 1,
    'lisun_glossary_term_revisions' => [$histTerm['term_id'] => 1],
];
$GLOBALS['t_post_meta'] = [];
$GLOBALS['wpdb'] = $db;
reset_apply_caches();
$before = count($db->queries);
$history = Lisun_Manual_Glossary_Apply::history($histTerm['term_id'], 30);
$newQueries = array_slice($db->queries, $before);
$didUpdate = false;
foreach ($newQueries as $sql) {
    if (stripos($sql, 'UPDATE ') !== false) $didUpdate = true;
}
check(count($history) === 1, 'history returns the terminal batch');
check(!$didUpdate, 'history read on a terminal batch performs no UPDATE');
check($db->rows[0]['updated_at'] === $originalUpdatedAt, 'history read leaves updated_at untouched');
$setStatus = new ReflectionMethod('Lisun_Manual_Glossary_Apply', 'set_batch_status');
if (PHP_VERSION_ID < 80100) $setStatus->setAccessible(true);
$before = count($db->queries);
$setStatus->invoke(null, 'bh', 'done');
$statusSql = '';
foreach (array_slice($db->queries, $before) as $sql) {
    if (stripos($sql, 'UPDATE ') === 0) $statusSql = $sql;
}
check(strpos($statusSql, "AND status <> 'done'") !== false,
    'set_batch_status is a no-op UPDATE when the status is unchanged');

/* -------------------------------------------------------------------------
 * 6. record_job_result(): per-batch advisory lock + re-entrant same-request call.
 * ---------------------------------------------------------------------- */
$recTerm = make_term('term_' . substr(md5('record-term'), 0, 24), '术语record', 'record term');
$db = new GlossaryTestDb();
$db->dbh = true;
$db->rows[] = [
    'batch_id' => 'rb',
    'term_id' => $recTerm['term_id'],
    'status' => 'processing',
    'total_jobs' => 2,
    'skipped_jobs' => 0,
    'created_at' => '2026-01-01 00:00:00',
    'updated_at' => '2026-01-01 00:00:00',
    'details_json' => json_encode([
        'term' => ['term_id' => $recTerm['term_id'], 'zh' => $recTerm['zh'], 'en' => $recTerm['en'], 'term_revision' => 1],
        'applications' => [],
    ]),
];
$GLOBALS['t_options'] = [
    'lisun_glossary' => [$recTerm],
    'lisun_glossary_revision' => 1,
    'lisun_glossary_term_revisions' => [$recTerm['term_id'] => 1],
];
$GLOBALS['t_post_meta'] = [];
$GLOBALS['wpdb'] = $db;
reset_apply_caches();
// The title lookup triggers a nested call for a second article in the same request.
$GLOBALS['t_title_hook'] = function ($post_id) use ($recTerm) {
    if ((int) $post_id === 101) {
        Lisun_Manual_Glossary_Apply::record_job_result(
            'rb', 102, $recTerm['term_id'], 'direct', 'failed', []
        );
    }
};
Lisun_Manual_Glossary_Apply::record_job_result('rb', 101, $recTerm['term_id'], 'direct', 'failed', []);
$storedDetails = json_decode((string) $db->rows[0]['details_json'], true);
$storedPostIds = array_map(function ($app) { return (int) ($app['post_id'] ?? 0); },
    (array) ($storedDetails['applications'] ?? []));
sort($storedPostIds);
check($storedPostIds === [101, 102], 'nested same-request record_job_result keeps both applications',
    json_encode($storedPostIds));
$getLocks = 0;
$releaseLocks = 0;
foreach ($db->locks as $lock) {
    if ($lock[0] === 'GET_LOCK') $getLocks++;
    if ($lock[0] === 'RELEASE_LOCK') $releaseLocks++;
}
check($getLocks === 1, 'GET_LOCK acquired once for the re-entrant call chain', 'count=' . $getLocks);
check($releaseLocks === 1, 'RELEASE_LOCK called once on the outermost return', 'count=' . $releaseLocks);
$lockProp = new ReflectionProperty('Lisun_Manual_Glossary_Apply', 'job_locks');
if (PHP_VERSION_ID < 80100) $lockProp->setAccessible(true);
check($lockProp->getValue() === [], 'request-level lock depth is cleaned up after finally');

// Sequential results for two different articles in the same batch both persist.
Lisun_Manual_Glossary_Apply::record_job_result('rb', 103, $recTerm['term_id'], 'direct', 'failed', []);
$storedDetails = json_decode((string) $db->rows[0]['details_json'], true);
$storedPostIds = array_map(function ($app) { return (int) ($app['post_id'] ?? 0); },
    (array) ($storedDetails['applications'] ?? []));
sort($storedPostIds);
check($storedPostIds === [101, 102, 103], 'sequential record_job_result appends without replacing earlier rows');

/* -------------------------------------------------------------------------
 * 7. V2 full-translation records + undo share the same re-entrant batch lock.
 * ---------------------------------------------------------------------- */
if (!class_exists('Lisun_Manual_Translate')) {
    class Lisun_Manual_Translate {
        public static $undo_calls = 0;
        public static $undo_result = null;
        public static $diagnostics = [];
        public static function undo_glossary_apply($post_id, $applied_revision_id) {
            self::$undo_calls++;
            return self::$undo_result;
        }
        public static function is_en_locked($post_id) { return false; }
        public static function diagnostic_log($message) { self::$diagnostics[] = $message; }
    }
}
if (!class_exists('Lisun_Manual_V2_Repository')) {
    class Lisun_Manual_V2_Repository {
        public static function get_active_snapshot($post_id) {
            return ['revision' => ['id' => 88]];
        }
        public static function previous_revision_id($post_id, $revision_id) {
            return (int) $revision_id > 1 ? 77 : 0;
        }
    }
}

$fullTerm = make_term('term_' . substr(md5('full-lock-term'), 0, 24), '全量电压', 'full voltage');
$GLOBALS['t_options'] = [
    'lisun_glossary' => [$fullTerm],
    'lisun_glossary_revision' => 9,
    'lisun_glossary_term_revisions' => [$fullTerm['term_id'] => 1],
];
$GLOBALS['t_post_meta'] = [];
$GLOBALS['t_title_hook'] = null;
$GLOBALS['wpdb'] = $fullDb = new GlossaryTestDb();
$fullDb->dbh = true;
reset_apply_caches();
$fullMethod = new ReflectionMethod('Lisun_Manual_Glossary_Apply', 'record_full_translation_term');
if (PHP_VERSION_ID < 80100) $fullMethod->setAccessible(true);
$fullAudit = [
    'hit_count' => 1,
    'visible_applied_count' => 1,
    'visible_missing_count' => 0,
    'stable_anchor_count' => 1,
    'unapplied_count' => 0,
];
$fullRecord = $fullMethod->invoke(null, 901, 77, $fullTerm, $fullAudit);
check(is_array($fullRecord) && ($fullRecord['status'] ?? '') === 'done' && empty($fullRecord['warning']),
    'full-translation record helper returns the done status');
check(count($fullDb->rows) === 1, 'full-translation record helper inserted exactly one batch row');
$fullDetails = json_decode((string) ($fullDb->rows[0]['details_json'] ?? ''), true);
check(($fullDetails['source'] ?? '') === 'full_translate'
    && count((array) ($fullDetails['applications'] ?? [])) === 1
    && ($fullDetails['applications'][0]['post_id'] ?? 0) === 901,
    'full-translation final details update is committed inside the same lock');
$fullLockEvents = array_count_values(array_map(function ($l) { return $l[0]; }, $fullDb->locks));
check(($fullLockEvents['GET_LOCK'] ?? 0) === 1 && ($fullLockEvents['RELEASE_LOCK'] ?? 0) === 1,
    'full-translation outer lock re-enters record_job_result with one GET/release pair');
$expectedFullLock = 'lisun_gloss_job_' . substr(md5((string) $fullDb->rows[0]['batch_id']), 0, 40);
check(isset($fullDb->locks[0][1]) && strpos($fullDb->locks[0][1], $expectedFullLock) !== false,
    'full-translation path uses the record_job_result batch lock name');
check($lockProp->getValue() === [], 'full-translation lock depth is zero after return');

// A retry after the batch exists must wait for the lock and then skip the write.
$beforeRetryLocks = count($fullDb->locks);
$fullRetry = $fullMethod->invoke(null, 901, 77, $fullTerm, $fullAudit);
$retryLocks = array_slice($fullDb->locks, $beforeRetryLocks);
$fullRetryEvents = array_count_values(array_map(function ($l) { return $l[0]; }, $retryLocks));
check($fullRetry === null && count($fullDb->rows) === 1
    && ($fullRetryEvents['GET_LOCK'] ?? 0) === 1 && ($fullRetryEvents['RELEASE_LOCK'] ?? 0) === 1,
    'existing full-translation batch is detected only after acquiring and releasing the shared lock');

// Simulate a concurrent writer owning the lock: no INSERT or UPDATE may happen.
$fullBusyDb = new GlossaryTestDb();
$fullBusyDb->dbh = true;
$fullBusyDb->deny_lock = true;
$GLOBALS['wpdb'] = $fullBusyDb;
reset_apply_caches();
$fullBusyRecord = $fullMethod->invoke(null, 902, 77, $fullTerm, $fullAudit);
$busyLockEvents = array_count_values(array_map(function ($l) { return $l[0]; }, $fullBusyDb->locks));
check($fullBusyRecord === null && $fullBusyDb->insert_calls === 0 && empty($fullBusyDb->rows)
    && ($busyLockEvents['GET_LOCK'] ?? 0) === 1 && ($busyLockEvents['RELEASE_LOCK'] ?? 0) === 0
    && $lockProp->getValue() === [],
    'full-translation record does not write while another writer holds the batch lock');
$fullBusyDb->deny_lock = false;
$fullAfterBusy = $fullMethod->invoke(null, 902, 77, $fullTerm, $fullAudit);
check(is_array($fullAfterBusy) && count($fullBusyDb->rows) === 1,
    'full-translation record succeeds once the lock is released');

// An exception inside the locked cycle must still release the lock.
$fullThrowDb = new GlossaryTestDb();
$fullThrowDb->dbh = true;
$GLOBALS['wpdb'] = $fullThrowDb;
reset_apply_caches();
$GLOBALS['t_title_hook'] = function ($post_id) { throw new RuntimeException('simulated locked-cycle exception'); };
$fullThrew = false;
try {
    $fullMethod->invoke(null, 903, 77, $fullTerm, $fullAudit);
} catch (RuntimeException $e) {
    $fullThrew = true;
}
$GLOBALS['t_title_hook'] = null;
$throwEvents = array_count_values(array_map(function ($l) { return $l[0]; }, $fullThrowDb->locks));
check($fullThrew && ($throwEvents['GET_LOCK'] ?? 0) === 1 && ($throwEvents['RELEASE_LOCK'] ?? 0) === 1
    && empty($fullThrowDb->rows) && $lockProp->getValue() === [],
    'full-translation exception still releases the batch lock and clears request depth');
$fullAfterThrow = $fullMethod->invoke(null, 903, 77, $fullTerm, $fullAudit);
check(is_array($fullAfterThrow) && count($fullThrowDb->rows) === 1,
    'full-translation lock is reusable after an exception');

// undo: lock the requested/source batch around the details_json read-modify-write.
$undoTerm = make_term('term_' . substr(md5('undo-lock-term'), 0, 24), '撤销电压', 'undo voltage');
$GLOBALS['t_options'] = [
    'lisun_glossary' => [$undoTerm],
    'lisun_glossary_revision' => 9,
    'lisun_glossary_term_revisions' => [$undoTerm['term_id'] => 1],
];
$GLOBALS['t_post_meta'] = [];
$undoDb = new GlossaryTestDb();
$undoDb->dbh = true;
add_test_batch($undoDb, $undoTerm, 'undo-b', [
    ['post_id' => 211, 'term_id' => $undoTerm['term_id'], 'status' => 'done', 'pushed' => true, 'applied_revision_id' => 88],
    ['post_id' => 212, 'term_id' => $undoTerm['term_id'], 'status' => 'done', 'pushed' => true, 'applied_revision_id' => 88],
], 1700000300, 'done');
$GLOBALS['wpdb'] = $undoDb;
$GLOBALS['t_admin'] = true;
$GLOBALS['t_title_hook'] = null;
Lisun_Manual_Translate::$undo_calls = 0;
Lisun_Manual_Translate::$undo_result = [
    'restored' => true,
    'previous_revision_id' => 77,
    'applied_revision_id' => 88,
    'pushed' => true,
];
$_POST = [
    '_nonce' => 'good',
    'batch_id' => 'undo-b',
    'post_id' => '211',
    'applied_revision_id' => '88',
];
reset_apply_caches();
$undoExit = null;
try {
    Lisun_Manual_Glossary_Apply::ajax_undo();
} catch (GlossaryTestExit $e) {
    $undoExit = $e;
}
$undoDetails = json_decode((string) ($undoDb->rows[0]['details_json'] ?? ''), true);
$undoByPost = [];
foreach ((array) ($undoDetails['applications'] ?? []) as $application) {
    $undoByPost[(int) ($application['post_id'] ?? 0)] = $application;
}
check($undoExit !== null && $undoExit->success, 'ajax_undo succeeds in the lock test harness');
check(!empty($undoDetails['undone_posts']['211']['undone'])
    && !empty($undoByPost[211]['undone']) && empty($undoByPost[212]['undone']),
    'ajax_undo marks only the requested application as undone');
$undoLockEvents = array_count_values(array_map(function ($l) { return $l[0]; }, $undoDb->locks));
$expectedUndoLock = 'lisun_gloss_job_' . substr(md5('undo-b'), 0, 40);
check(($undoLockEvents['GET_LOCK'] ?? 0) === 1 && ($undoLockEvents['RELEASE_LOCK'] ?? 0) === 1,
    'ajax_undo batch details cycle takes exactly one GET_LOCK and one RELEASE_LOCK');
check(isset($undoDb->locks[0][1]) && strpos($undoDb->locks[0][1], $expectedUndoLock) !== false,
    'ajax_undo uses the same batch lock name as record_job_result');
check($lockProp->getValue() === [], 'ajax_undo lock depth is cleared after success');

// A pending worker's lock blocks the undo JSON write; once release happens, retry succeeds.
$undoBusyDb = new GlossaryTestDb();
$undoBusyDb->dbh = true;
add_test_batch($undoBusyDb, $undoTerm, 'undo-b', [
    ['post_id' => 211, 'term_id' => $undoTerm['term_id'], 'status' => 'done', 'pushed' => true, 'applied_revision_id' => 88],
], 1700000300, 'done');
$undoBusyDb->deny_lock = true;
$GLOBALS['wpdb'] = $undoBusyDb;
$GLOBALS['t_post_meta'] = [];
reset_apply_caches();
Lisun_Manual_Translate::$undo_calls = 0;
$busyUndoExit = null;
try {
    Lisun_Manual_Glossary_Apply::ajax_undo();
} catch (GlossaryTestExit $e) {
    $busyUndoExit = $e;
}
$undoBusyDetails = json_decode((string) ($undoBusyDb->rows[0]['details_json'] ?? ''), true);
$undoBusyEvents = array_count_values(array_map(function ($l) { return $l[0]; }, $undoBusyDb->locks));
check($busyUndoExit !== null && !$busyUndoExit->success
    && ($undoBusyEvents['GET_LOCK'] ?? 0) === 1 && ($undoBusyEvents['RELEASE_LOCK'] ?? 0) === 0,
    'ajax_undo reports a busy lock instead of claiming success');
check(empty($undoBusyDetails['undone_posts']) && $lockProp->getValue() === [],
    'ajax_undo does not overwrite details_json when GET_LOCK fails');

$undoBusyDb->deny_lock = false;
$GLOBALS['t_post_meta'] = [];
reset_apply_caches();
$undoRetryExit = null;
try {
    Lisun_Manual_Glossary_Apply::ajax_undo();
} catch (GlossaryTestExit $e) {
    $undoRetryExit = $e;
}
$undoRetryDetails = json_decode((string) ($undoBusyDb->rows[0]['details_json'] ?? ''), true);
check($undoRetryExit !== null && $undoRetryExit->success
    && !empty($undoRetryDetails['undone_posts']['211']['undone']),
    'ajax_undo writes its marker once the batch lock becomes available');
check($lockProp->getValue() === [] && Lisun_Manual_Translate::$undo_calls === 2,
    'ajax_undo retries the same callback and leaves no lock depth behind');
$_POST = [];

echo "\n" . $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . " failed\n";
exit($GLOBALS['t_fail'] ? 1 : 0);
