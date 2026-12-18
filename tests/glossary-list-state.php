<?php
// Standalone CLI regression test: php tests/glossary-list-state.php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');
function absint($value) { return abs((int) $value); }
class Lisun_Manual_Glossary {
    public static $terms = [];
    public static function get_by_id() { return self::$terms; }
    public static function get_term_revision($id) { return 1; }
}
class ListStateDb {
    public $prefix = 'wp_';
    public $rows = [];
    public function prepare($sql, $id) { return str_replace('%s', "'$id'", $sql); }
    public function get_row($sql, $format) { return $this->get_results($sql, $format)[0] ?? null; }
    public function get_results($sql, $format) {
        $rows = $this->rows;
        if (preg_match("/WHERE term_id = '([^']+)'/", $sql, $m)) {
            $rows = array_values(array_filter($rows, function ($r) use ($m) { return $r['term_id'] === $m[1]; }));
        }
        return preg_match('/LIMIT (\d+)/', $sql, $m) ? array_slice($rows, 0, (int) $m[1]) : $rows;
    }
}
require dirname(__DIR__) . '/includes/class-glossary-apply.php';
$wpdb = new ListStateDb();
function batch($term, $id, $apps, $extra = []) {
    global $wpdb;
    $snapshot = ['term_id' => $term, 'zh' => '术语' . $term, 'en' => $term];
    Lisun_Manual_Glossary::$terms[$term] = $snapshot;
    $n = count($wpdb->rows);
    $wpdb->rows[] = ['batch_id' => 'b' . $n, 'term_id' => $id, 'status' => 'done', 'total_jobs' => 1,
        'created_at' => gmdate('Y-m-d H:i:s', 1700000000 - $n),
        'details_json' => json_encode($extra + ['term' => $snapshot] + ($apps === null ? [] : ['applications' => $apps]))];
}
$one = ['post_id' => 1, 'status' => 'done'];
batch('mixed', '0', [['post_id' => 3, 'undone' => true], ['post_id' => 4]]);
batch('mixed', 'mixed', [$one, ['post_id' => 3]]);
batch('mixed', 'old_import', [$one, ['post_id' => 2]]);
batch('local', 'local', [$one + ['pushed' => false], ['post_id' => 2, 'status' => 'done', 'local_only' => true]]);
batch('local', '0', [$one]);
batch('selected', 'selected', null, ['candidates' => [$one, ['post_id' => 2]], 'processed_post_ids' => [2]]);
batch('legacy', '0', [], ['candidates' => [$one, ['post_id' => 2]]]);
batch('pending', 'pending', [$one]);
batch('pending', '0', null, ['candidates' => [['post_id' => 2]], 'processed_post_ids' => [2]]);
$wpdb->rows[count($wpdb->rows) - 1]['status'] = 'queued';
batch('separate', 'separate', [$one]);
batch('unrelated', '0', [['post_id' => 2]]);
batch('reapply', 'reapply', [$one + ['applied_revision_id' => 20]]);
batch('reapply', '0', [], ['undone_posts' => [1 => ['undone' => true, 'applied_revision_id' => 19]]]);
batch('undo', '0', [], ['undone_posts' => [1 => ['undone' => true, 'applied_revision_id' => 9]]]);
batch('undo', 'undo', [$one + ['applied_revision_id' => 9]]);
batch('retry', 'retry', [['post_id' => 1, 'status' => 'failed', 'pushed' => false]]);
batch('retry', '0', [$one]);
batch('audit', '0', [['post_id' => 1, 'status' => 'failed', 'pushed' => true, 'post_apply_audit' => ['visible_applied_count' => 1]],
    ['post_id' => 2, 'status' => 'done', 'pushed' => true, 'post_apply_audit' => ['term_count_failure' => true]]]);
$oldText = ['term_id' => 'changed', 'zh' => '术语changed', 'en' => 'previous'];
batch('changed', 'changed', [$one, ['post_id' => 3, 'term_snapshot' => $oldText]]);
batch('changed', 'changed', [['post_id' => 2], ['post_id' => 4]], ['term' => $oldText]);
batch('changed', 'changed', [['post_id' => 4]]); // older matching state must not resurface
batch('window', 'window', [$one]);
for ($i = 0; $i < 1000; ++$i) batch('other', 'other', [$one]);
batch('window', 'window', [['post_id' => 2]]);
batch('old', 'old', [$one]);
$fail = 0;
foreach (['mixed' => 3, 'local' => 0, 'selected' => 1, 'legacy' => 2, 'undo' => 0, 'retry' => 1, 'audit' => 1,
    'window' => 2, 'old' => 1, 'pending' => 1, 'separate' => 1, 'reapply' => 1, 'changed' => 1] as $term => $expected) {
    $row = Lisun_Manual_Glossary_Apply::latest_for_term($term);
    if (($row['current_applied_count'] ?? null) !== $expected || ($row['current_status'] ?? '') !== ($expected ? 'done' : 'stale')
        || ($term === 'mixed' && $row['batch_id'] !== 'b0')) {
        echo "FAIL $term expected $expected, got " . json_encode($row) . "\n";
        ++$fail;
    } else echo "PASS $term\n";
}
exit($fail ? 1 : 0);
