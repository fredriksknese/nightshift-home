<?php
/**
 * Smoke test for the API: runs the main flows end to end against the configured database.
 *
 *   php tools/smoke.php --yes-wipe [--repo=owner/name]
 *
 * WIPES EVERY TABLE in the database from private/config.php. Point that file at a test database.
 * Refuses to run unless app.debug is true or --yes-wipe is given.
 *
 * Flow: post task -> claim -> partial -> claim -> plan -> claim part 1 -> deliver -> review (changes)
 *       -> fix -> review (approve) -> merge shift -> done.
 * Prints PASS/FAIL per step and exits non-zero on the first failure.
 *
 * The API runs under PHP's built-in server on 127.0.0.1. Deliveries are patches, so no PR is
 * looked up. Posting a task asks GitHub whether --repo is public (default octocat/Hello-World);
 * if GitHub can't be reached the post still goes through.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}
define('APP_RUNNING', true);
$root = dirname(__DIR__);
require $root . '/private/lib.php';

$opts = getopt('', ['yes-wipe', 'repo:']);
if (empty(cfg()['app']['debug']) && !isset($opts['yes-wipe'])) {
    fwrite(STDERR, "Refusing to run: this truncates every table in the configured database.\n"
        . "Set app.debug = true in private/config.php or pass --yes-wipe.\n");
    exit(2);
}
$repo = parse_repo($opts['repo'] ?? 'octocat/Hello-World') ?? exit("--repo must be owner/name\n");

/* ------------------------------------------------------------------ helpers */

$step = 0;
function pass(string $what): void
{
    global $step;
    printf("PASS %2d  %s\n", ++$step, $what);
}

function check(bool $ok, string $what, mixed $detail = null): void
{
    global $step;
    if ($ok) {
        pass($what);
        return;
    }
    printf("FAIL %2d  %s\n", ++$step, $what);
    if ($detail !== null) {
        echo '         ', is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    }
    exit(1);
}

/** @return array{0:int,1:array} HTTP code, decoded JSON */
function api(string $method, string $route, array $data = []): array
{
    global $base;
    $url = $base . '/api.php?r=' . rawurlencode($route);
    $c = curl_init();
    if ($method === 'GET') {
        $url .= $data ? '&' . http_build_query($data) : '';
    } else {
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    }
    curl_setopt_array($c, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $body = (string)curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    $json = json_decode($body, true);
    return [$code, is_array($json) ? $json : ['raw' => mb_substr($body, 0, 2000)]];
}

function claim(string $vol): array
{
    return api('GET', 'claim', ['volunteer' => $vol, 'budget' => 'medium', 'client' => 'smoke', 'max_shifts' => 12]);
}

function report(string $lease, array $data): array
{
    return api('POST', 'report', ['lease' => $lease, 'usage' => ['minutes' => 5, 'budget_pct' => 10, 'model' => 'smoke']] + $data);
}

function task_row(int $id): array
{
    return q('SELECT * FROM tasks WHERE id = ?', [$id])->fetch() ?: [];
}

const PATCH = "diff --git a/README b/README\n--- a/README\n+++ b/README\n@@ -1 +1 @@\n-old\n+new\n";

/* ------------------------------------------------------------------ setup */

$sql = file_get_contents($root . '/private/schema.sql');
foreach (array_filter(array_map('trim', explode(';', preg_replace('/^--.*$/m', '', $sql)))) as $stmt) {
    db()->exec($stmt);
}
db()->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
    db()->exec('TRUNCATE TABLE `' . str_replace('`', '', (string)$table) . '`');
}
db()->exec('SET FOREIGN_KEY_CHECKS = 1');
pass('schema applied, tables wiped');

// A verified repo whose key vouches for new tasks. last_sync = now keeps issue import from calling GitHub.
$repoKey = 'nsk_smoke_' . bin2hex(random_bytes(8));
q("INSERT INTO repos (repo, key_hash, maintainer_handle, verified_at, last_sync) VALUES (?, ?, 'smoke', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    [$repo, sha($repoKey)]);

$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$base = "http://127.0.0.1:$port";
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root . '/www'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(fn() => is_resource($server) && proc_terminate($server));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100_000);
}
[$code, $d] = api('GET', '');
check($code === 200 && ($d['name'] ?? '') === 'Nightshift API', "API answers on $base", $d);

/* ------------------------------------------------------------------ flow */

[$code, $d] = api('POST', 'tasks', [
    'repo' => $repo, 'repo_key' => $repoKey, 'size' => 'M', 'handle' => 'smoke',
    'title' => 'Smoke test task', 'instructions' => 'Change README from old to new. This is a smoke test task.',
    'acceptance' => 'README says new.',
]);
check($code === 201 && ($d['status'] ?? '') === 'queued', 'post task (live via repo key)', $d);
$taskId = (int)$d['id'];

[$code, $d] = claim('smoke-a');
check($code === 200 && ($d['task']['ref'] ?? '') === task_ref($taskId) && $d['task']['kind'] === 'work' && $d['task']['part'] === 1, 'claim: volunteer A gets the task', $d);
[$code, $d] = report($d['lease']['token'], ['outcome' => 'partial', 'patch' => PATCH, 'summary' => 'First slice.', 'handoff' => 'Done: slice 1. Left: the rest.']);
$t = task_row($taskId);
check($code === 200 && $t['status'] === 'queued' && (int)$t['parts_done'] === 1, 'partial: task back in queue with handoff', $d);

[$code, $d] = claim('smoke-a');
check($code === 200 && ($d['task']['ref'] ?? '') === task_ref($taskId) && $d['task']['part'] === 2 && str_contains((string)$d['task']['handoff'], 'slice 1'), 'claim: part 2 carries the handoff', $d);
[$code, $d] = report($d['lease']['token'], ['outcome' => 'plan', 'sequential' => true, 'summary' => 'Split in two.', 'subtasks' => [
    ['title' => 'Part one', 'instructions' => 'Do part one of the smoke task.', 'acceptance' => 'Part one done.', 'size' => 'S'],
    ['title' => 'Part two', 'instructions' => 'Do part two of the smoke task.', 'acceptance' => 'Part two done.', 'size' => 'S'],
]]);
$kids = q('SELECT id, after_id FROM tasks WHERE parent_id = ? ORDER BY id', [$taskId])->fetchAll();
check($code === 200 && task_row($taskId)['status'] === 'split' && count($kids) === 2 && (int)$kids[1]['after_id'] === (int)$kids[0]['id'], 'plan: task split into 2 sequential parts', $d);
$part1 = (int)$kids[0]['id'];

[$code, $d] = claim('smoke-a');
check($code === 200 && ($d['task']['ref'] ?? '') === task_ref($part1) && ($d['task']['parent']['ref'] ?? '') === task_ref($taskId), 'claim: part 1 of the plan', $d);
[$code, $d] = report($d['lease']['token'], ['outcome' => 'delivered', 'patch' => PATCH, 'summary' => 'Part one as a patch.']);
check($code === 200 && task_row($part1)['status'] === 'review', 'deliver: part 1 in review', $d);

[$code, $d] = claim('smoke-b');
check($code === 200 && ($d['task']['kind'] ?? '') === 'review' && ($d['task']['review_target']['ref'] ?? '') === task_ref($part1), 'claim: volunteer B gets the review', $d);
[$code, $d] = report($d['lease']['token'], ['outcome' => 'reviewed', 'verdict' => 'changes', 'summary' => 'README:1 should say "new" with a capital N.']);
$t = task_row($part1);
check($code === 200 && $t['status'] === 'queued' && $t['review_state'] === 'changes' && str_contains((string)$t['handoff'], 'capital N'), 'review (changes): part 1 back in queue with notes', $d);

[$code, $d] = claim('smoke-a');
check($code === 200 && ($d['task']['ref'] ?? '') === task_ref($part1) && str_contains((string)$d['task']['handoff'], 'Changes requested'), 'claim: fix shift sees the review notes', $d);
[$code, $d] = report($d['lease']['token'], ['outcome' => 'delivered', 'patch' => PATCH, 'summary' => 'Fixed the capital N.']);
check($code === 200 && task_row($part1)['status'] === 'review', 'fix: delivered again', $d);

[$code, $d] = claim('smoke-b');
check($code === 200 && ($d['task']['kind'] ?? '') === 'review' && ($d['task']['review_target']['ref'] ?? '') === task_ref($part1), 'claim: second review', $d);
[$code, $d] = report($d['lease']['token'], ['outcome' => 'reviewed', 'verdict' => 'approve', 'summary' => 'Applied the patch, README now reads New. Approve.']);
check($code === 200 && task_row($part1)['review_state'] === 'approved', 'review (approve): part 1 approved', $d);

[$code, $d] = api('GET', 'claim', ['role' => 'maintainer', 'repo' => $repo, 'key' => $repoKey]);
check($code === 200 && ($d['task']['kind'] ?? '') === 'merge' && ($d['task']['ref'] ?? '') === task_ref($part1) && $d['task']['review_state'] === 'approved', 'merge shift: maintainer gets the approved delivery', $d);
[$code, $d] = report($d['lease']['token'], ['outcome' => 'merged', 'summary' => 'Merged.']);
check($code === 200 && task_row($part1)['status'] === 'done', 'merged: part 1 done', $d);

$t2 = task_row((int)$kids[1]['id']);
check($t2['status'] === 'queued' && task_row($taskId)['status'] === 'split', 'done: part 2 still queued, parent stays split until it lands', ['part2' => $t2['status'], 'parent' => task_row($taskId)['status']]);

echo "\nAll $step steps passed.\n";
exit(0);
