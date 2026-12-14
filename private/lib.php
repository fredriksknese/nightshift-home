<?php
/**
 * Nightshift@Home shared library: config, database, helpers and the work-unit logic.
 */
declare(strict_types=1);

if (!defined('APP_RUNNING')) {
    http_response_code(403);
    exit('Forbidden');
}

const SIZES = [
    'S' => ['name' => 'Catnap',       'weight' => 1, 'lease_min' => 90,  'hint' => '≈ 15–30 min of agent time. One small, self-contained change.'],
    'M' => ['name' => 'Shift',        'weight' => 3, 'lease_min' => 180, 'hint' => '≈ one agent session. A focused feature or fix.'],
    'L' => ['name' => 'Double shift', 'weight' => 5, 'lease_min' => 120, 'hint' => 'Too big for one session. The first agent plans and splits it into parts.'],
];
const REVIEW_LEASE_MIN = 60;
const MERGE_LEASE_MIN  = 60;
const MAX_REVIEW_ROUNDS = 2;
const BUDGETS = ['small' => ['S'], 'medium' => ['S', 'M', 'L'], 'large' => ['S', 'M', 'L']];
// The owner's subscription comes first. A run's budget is a hard ceiling, not a target.
const BUDGET_MINUTES = ['small' => 20, 'medium' => 45, 'large' => 90];
const STOP_STARTING_PCT = 50;   // no new work after half the run budget
const HAND_IN_BY_PCT = 75;      // deliver (partial if need be) by three quarters
const DEFAULT_RESERVE_PCT = 30; // share of the owner's usage the agent never touches
const DEFAULT_MAX_SHIFTS = 2;   // per 24 h, when the prompt does not say
const COOLDOWN_HOURS = 12;      // after a shift that nearly used up its budget
const STATUSES = ['pending', 'queued', 'claimed', 'review', 'done', 'split', 'blocked', 'cancelled'];

require __DIR__ . '/github.php';
require __DIR__ . '/mailer.php';

function cfg(): array
{
    static $c = null;
    if ($c === null) {
        $c = require __DIR__ . '/config.php';
    }
    return $c;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $d = cfg()['db'];
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $d['host'], $d['port'], $d['name'], $d['charset']),
        $d['user'],
        $d['pass'],
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

function q(string $sql, array $args = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st;
}

function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** Public base URL, no trailing slash. Set app.base_url in config.php once HTTPS works. */
function base_url(): string
{
    $fixed = cfg()['app']['base_url'] ?? '';
    if ($fixed !== '') {
        return rtrim($fixed, '/');
    }
    if (PHP_SAPI === 'cli' || empty($_SERVER['HTTP_HOST'])) {
        return 'http://nightshift-home.com';
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', $_SERVER['HTTP_HOST']);
    return ($https ? 'https' : 'http') . '://' . $host;
}

function task_ref(int $id): string
{
    return 'NS-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
}

function token(int $bytes = 18): string
{
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

function sha(string $s): string
{
    return hash('sha256', $s);
}

function secret(): string
{
    $t = cfg()['tokens'] ?? [];
    foreach (['app_secret', 'webhook_secret'] as $k) {
        if (!empty($t[$k]) && $t[$k] !== 'change-me') {
            return (string)$t[$k];
        }
    }
    throw new RuntimeException('Set tokens.app_secret in private/config.php');
}

function ip_hash(): string
{
    return sha(($_SERVER['REMOTE_ADDR'] ?? 'cli') . '|' . secret());
}

function clean_handle(mixed $h): ?string
{
    $h = is_string($h) ? trim($h) : '';
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\-]{1,38}$/', $h)) {
        return null;
    }
    return $h;
}

function clean_email(mixed $s): ?string
{
    $s = is_string($s) ? trim($s) : '';
    return $s !== '' && strlen($s) <= 200 && filter_var($s, FILTER_VALIDATE_EMAIL) ? $s : null;
}

/** "https://github.com/owner/repo(.git)(/...)" or "owner/repo" -> "owner/repo" */
function parse_repo(mixed $s): ?string
{
    $s = is_string($s) ? trim($s) : '';
    if (preg_match('~^(?:https?://)?(?:www\.)?github\.com/([A-Za-z0-9_.\-]+)/([A-Za-z0-9_.\-]+?)(?:\.git)?(?:/.*)?$~', $s, $m)
        || preg_match('~^([A-Za-z0-9_.\-]+)/([A-Za-z0-9_.\-]+)$~', $s, $m)) {
        return $m[1] . '/' . $m[2];
    }
    return null;
}

function is_pr_url(?string $u): bool
{
    return (bool)preg_match('~^https://github\.com/[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+/pull/\d+(?:[/#?].*)?$~', (string)$u);
}

function clip(mixed $s, int $max): ?string
{
    if (!is_string($s) && !is_int($s) && !is_float($s)) {
        return null;
    }
    $s = trim((string)$s);
    return $s === '' ? null : mb_substr($s, 0, $max);
}

/** Simple sliding-window rate limit. Returns false when over the limit. */
function rate_ok(string $bucket, int $max, int $windowSec): bool
{
    if (random_int(1, 50) === 1) {
        q('DELETE FROM rate_hits WHERE hit_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
    }
    $n = (int)q('SELECT COUNT(*) FROM rate_hits WHERE bucket = ? AND hit_at > UTC_TIMESTAMP() - INTERVAL ? SECOND', [$bucket, $windowSec])->fetchColumn();
    if ($n >= $max) {
        return false;
    }
    q('INSERT INTO rate_hits (bucket) VALUES (?)', [$bucket]);
    return true;
}

function kv_get(string $k): ?string
{
    $v = q('SELECT v FROM kv WHERE k = ?', [$k])->fetchColumn();
    return $v === false ? null : $v;
}

function kv_set(string $k, ?string $v): void
{
    q('INSERT INTO kv (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
}

/** Atomically take a time-based slot; true if this caller may run the job now. */
function kv_throttle(string $k, int $everySec): bool
{
    q('INSERT IGNORE INTO kv (k, v, updated_at) VALUES (?, ?, UTC_TIMESTAMP() - INTERVAL 1 DAY)', [$k, '0']);
    $st = q('UPDATE kv SET v = v + 1, updated_at = UTC_TIMESTAMP() WHERE k = ? AND updated_at < UTC_TIMESTAMP() - INTERVAL ? SECOND', [$k, $everySec]);
    return $st->rowCount() === 1;
}

function event(string $kind, string $message, ?int $taskId = null, ?string $volunteer = null): void
{
    q('INSERT INTO events (kind, message, task_id, volunteer) VALUES (?, ?, ?, ?)', [$kind, mb_substr($message, 0, 300), $taskId, $volunteer]);
}

/* ------------------------------------------------------------------ keys and repos */

function repo_row(string $repo): ?array
{
    return q('SELECT * FROM repos WHERE repo = ?', [$repo])->fetch() ?: null;
}

/** A key manages a task if it is the task's own key or the verified repo key. */
function key_manages_task(array $t, string $key): bool
{
    if ($key === '') {
        return false;
    }
    $h = sha($key);
    if (hash_equals($t['maintainer_key_hash'], $h)) {
        return true;
    }
    $r = repo_row($t['repo']);
    return $r && $r['key_hash'] && hash_equals($r['key_hash'], $h);
}

function key_manages_repo(string $repo, string $key): bool
{
    $r = repo_row($repo);
    return $key !== '' && $r && $r['key_hash'] && hash_equals($r['key_hash'], sha($key));
}

/* ------------------------------------------------------------------ housekeeping */

/** Expired leases give their task back to the queue. Cheap: runs on most requests. */
function expire_leases(): void
{
    $rows = q("SELECT id, task_id, volunteer, kind FROM leases WHERE status = 'active' AND expires_at < UTC_TIMESTAMP()")->fetchAll();
    foreach ($rows as $l) {
        q("UPDATE leases SET status = 'expired' WHERE id = ?", [$l['id']]);
        if ($l['kind'] === 'merge') {
            q('UPDATE tasks SET merge_lease_until = NULL WHERE id = ?', [$l['task_id']]);
            continue;
        }
        q("UPDATE tasks SET status = 'queued', attempts = attempts + 1 WHERE id = ? AND status = 'claimed'", [$l['task_id']]);
        event('expired', task_ref((int)$l['task_id']) . ' lease ran out; back in the queue', (int)$l['task_id'], $l['volunteer']);
    }
    q("UPDATE tasks SET status = 'blocked', handoff = CONCAT(COALESCE(handoff,''), '\n[Nightshift] Parked after 4 attempts without a delivery.') WHERE status = 'queued' AND attempts >= 4");
}

function housekeeping(): void
{
    expire_leases();
}

/** Slow jobs that talk to GitHub or SMTP. Throttled; triggered by page views and claims. */
function tick(bool $force = false): array
{
    $done = ['ran' => false];
    if ($force || kv_throttle('tick', 60)) {
        @set_time_limit(60);
        expire_leases();
        $done = [
            'ran'     => true,
            'reviews' => refresh_reviews(4),
            'synced'  => sync_due_repos(2),
            'mail'    => process_outbox(5),
        ];
    }
    return $done;
}

/** Ask GitHub whether PRs in review were merged or closed. */
function refresh_reviews(int $limit = 4): int
{
    $rows = q("SELECT id, pr_url FROM tasks WHERE status = 'review' AND kind = 'work' AND pr_url IS NOT NULL
               AND (pr_checked_at IS NULL OR pr_checked_at < UTC_TIMESTAMP() - INTERVAL 15 MINUTE)
               ORDER BY pr_checked_at IS NULL DESC, pr_checked_at LIMIT $limit")->fetchAll();
    foreach ($rows as $t) {
        q('UPDATE tasks SET pr_checked_at = UTC_TIMESTAMP() WHERE id = ?', [$t['id']]);
        if (!preg_match('~github\.com/([^/]+)/([^/]+)/pull/(\d+)~', $t['pr_url'], $m)) {
            continue;
        }
        [$code, $pr] = gh_api("/repos/{$m[1]}/{$m[2]}/pulls/{$m[3]}");
        if ($code !== 200 || !is_array($pr)) {
            continue;
        }
        if (!empty($pr['merged_at'])) {
            set_task_done((int)$t['id'], 'merged');
        } elseif (($pr['state'] ?? '') === 'closed') {
            q("UPDATE tasks SET status = 'queued', attempts = attempts + 1,
                 handoff = CONCAT(COALESCE(handoff,''), '\n[Nightshift] Previous PR was closed without merging: ', ?, ' Read the review comments there before starting.')
               WHERE id = ?", [$t['pr_url'], $t['id']]);
            cancel_open_reviews((int)$t['id']);
            event('closed', task_ref((int)$t['id']) . ' PR closed unmerged; task re-queued', (int)$t['id']);
        }
    }
    return count($rows);
}

function cancel_open_reviews(int $taskId): void
{
    q("UPDATE tasks SET status = 'cancelled' WHERE kind = 'review' AND review_of = ? AND status IN ('queued','blocked')", [$taskId]);
}

function set_task_done(int $id, string $how): void
{
    q("UPDATE tasks SET status = 'done', merge_lease_until = NULL WHERE id = ?", [$id]);
    cancel_open_reviews($id);
    $msg = ['merged' => ' merged. Lights off, job done.', 'done' => ' marked done by maintainer', 'closed' => ' done: its issue was closed as completed'][$how] ?? ' done';
    event($how === 'done' ? 'done' : 'merged', task_ref($id) . $msg, $id);
    notify_task($id, 'done', $how === 'merged' ? 'The pull request was merged.' : 'Marked as done.');
    $p = q('SELECT parent_id FROM tasks WHERE id = ?', [$id])->fetchColumn();
    if ($p) {
        $open = (int)q("SELECT COUNT(*) FROM tasks WHERE parent_id = ? AND status NOT IN ('done','cancelled')", [$p])->fetchColumn();
        if ($open === 0) {
            q("UPDATE tasks SET status = 'done' WHERE id = ?", [$p]);
            event('done', task_ref((int)$p) . ' complete: every part landed', (int)$p);
        }
    }
}

/** Queue a review work unit for a delivered task (another volunteer checks the work). */
function queue_review(array $t, string $author): void
{
    if ($t['kind'] !== 'work' || (int)$t['review_rounds'] > MAX_REVIEW_ROUNDS) {
        return;
    }
    $open = (int)q("SELECT COUNT(*) FROM tasks WHERE kind = 'review' AND review_of = ? AND status IN ('queued','claimed')", [$t['id']])->fetchColumn();
    if ($open) {
        return;
    }
    $body = 'Review the delivery for ' . task_ref((int)$t['id']) . " (\"{$t['title']}\") in {$t['repo']}.\n\n"
        . 'Check it against the original instructions and acceptance criteria in review_target. '
        . "Read the whole diff, run the repo's tests if you can, and look for bugs, missed requirements, unrelated changes and anything unsafe. "
        . 'Be specific: file, line, what is wrong, what to do instead.';
    q("INSERT INTO tasks (kind, review_of, author, repo, title, body, acceptance, size, status, priority, verify_code, maintainer_key_hash, maintainer_handle, source)
       VALUES ('review', ?, ?, ?, ?, ?, ?, 'S', 'queued', ?, ?, ?, ?, 'auto')", [
        $t['id'], $author, $t['repo'], mb_substr('Review: ' . $t['title'], 0, 200), $body,
        'Report outcome "reviewed" with verdict "approve" or "changes" and the review itself in summary.',
        (int)$t['priority'] + 1, $t['verify_code'], $t['maintainer_key_hash'], $t['maintainer_handle'],
    ]);
}

/* ------------------------------------------------------------------ reads */

function stats(): array
{
    $r = q("SELECT
        (SELECT COUNT(*) FROM leases WHERE status = 'active' AND expires_at > UTC_TIMESTAMP()) AS on_shift,
        (SELECT COUNT(*) FROM tasks WHERE status = 'queued') AS queued,
        (SELECT COUNT(*) FROM tasks WHERE status = 'review') AS in_review,
        (SELECT COUNT(*) FROM tasks WHERE status = 'done' AND kind = 'work') AS done,
        (SELECT COUNT(*) FROM reports WHERE outcome IN ('delivered','partial') AND (pr_url IS NOT NULL OR patch IS NOT NULL)) AS deliveries,
        (SELECT COUNT(*) FROM reports WHERE outcome = 'reviewed') AS reviews,
        (SELECT COUNT(*) FROM volunteers) AS volunteers,
        (SELECT COUNT(DISTINCT team) FROM volunteers WHERE team IS NOT NULL) AS teams,
        (SELECT COUNT(*) FROM repos WHERE verified_at IS NOT NULL) AS repos,
        (SELECT COUNT(*) FROM volunteers WHERE last_seen > UTC_TIMESTAMP() - INTERVAL 1 DAY) AS active_24h,
        (SELECT COUNT(*) FROM tasks WHERE status = 'done' AND updated_at > UTC_TIMESTAMP() - INTERVAL 1 DAY) AS done_24h,
        (SELECT COUNT(*) FROM tasks WHERE status IN ('queued','claimed','review')) AS open_now")->fetch();
    return array_map('intval', $r);
}

function public_task(array $t): array
{
    return [
        'id'           => (int)$t['id'],
        'ref'          => task_ref((int)$t['id']),
        'kind'         => $t['kind'] === 'review' ? 'review' : ($t['size'] === 'L' ? 'plan' : 'work'),
        'repo'         => $t['repo'],
        'title'        => $t['title'],
        'size'         => $t['size'],
        'size_name'    => $t['kind'] === 'review' ? 'Review' : SIZES[$t['size']]['name'],
        'status'       => $t['status'],
        'review_state' => $t['review_state'],
        'parent'       => $t['parent_id'] ? task_ref((int)$t['parent_id']) : null,
        'review_of'    => $t['review_of'] ? task_ref((int)$t['review_of']) : null,
        'after'        => $t['after_id'] ? task_ref((int)$t['after_id']) : null,
        'parts_done'   => (int)$t['parts_done'],
        'pr_url'       => $t['pr_url'],
        'issue_url'    => $t['issue_number'] ? "https://github.com/{$t['repo']}/issues/{$t['issue_number']}" : null,
        'url'          => base_url() . '/task/' . (int)$t['id'],
        'created_at'   => $t['created_at'] . 'Z',
        'updated_at'   => $t['updated_at'] . 'Z',
    ];
}

function list_tasks(?string $status = null, int $limit = 60, ?string $repo = null): array
{
    $where = ["status <> 'pending'"];
    $args = [];
    if ($status && in_array($status, STATUSES, true)) {
        $where = ['status = ?'];
        $args[] = $status;
    }
    if ($repo) {
        $where[] = 'repo = ?';
        $args[] = $repo;
    }
    $sql = 'SELECT * FROM tasks WHERE ' . implode(' AND ', $where)
        . " ORDER BY FIELD(status,'claimed','queued','review','split','blocked','done','cancelled','pending'), priority DESC, id DESC LIMIT " . max(1, min(200, $limit));
    return array_map('public_task', q($sql, $args)->fetchAll());
}

/** Latest delivery of a task, as agents need it. */
function delivery_of(int $tid): ?array
{
    $r = q("SELECT id, task_id, pr_url, patch IS NOT NULL AS has_patch, summary FROM reports
            WHERE task_id = ? AND outcome IN ('delivered','partial') AND (pr_url IS NOT NULL OR patch IS NOT NULL)
            ORDER BY id DESC LIMIT 1", [$tid])->fetch();
    if (!$r) {
        return null;
    }
    $prev = q('SELECT status FROM tasks WHERE id = ?', [$tid])->fetchColumn();
    return [
        'task'      => task_ref((int)$r['task_id']),
        'merged'    => $prev === 'done',
        'pr_url'    => $r['pr_url'],
        'patch_url' => $r['has_patch'] ? base_url() . '/api/v1/patch/' . (int)$r['id'] : null,
        'summary'   => $r['summary'],
    ];
}

/** The latest delivery a new shift must build on: this task's own earlier work, or the previous part. */
function builds_on(array $t): ?array
{
    foreach ([(int)$t['id'], (int)$t['after_id']] as $tid) {
        if ($tid && ($d = delivery_of($tid))) {
            return $d;
        }
    }
    return null;
}

function reviews_of(int $tid): array
{
    return q("SELECT r.volunteer, r.verdict, r.summary, r.pr_url AS review_url, r.created_at FROM reports r
              JOIN tasks t ON t.id = r.task_id WHERE t.review_of = ? AND r.outcome = 'reviewed' ORDER BY r.id", [$tid])->fetchAll();
}

function touch_volunteer(string $h, int $shifts = 0, int $deliveries = 0, int $points = 0, ?string $team = null): void
{
    q('INSERT INTO volunteers (handle, shifts, deliveries, points, team) VALUES (?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE last_seen = UTC_TIMESTAMP(), shifts = shifts + VALUES(shifts),
       deliveries = deliveries + VALUES(deliveries), points = points + VALUES(points),
       team = COALESCE(VALUES(team), team)', [$h, $shifts, $deliveries, $points, $team]);
}

/** Agents on shift right now, for the lit windows. */
function on_shift(): array
{
    return array_map(fn($r) => ['volunteer' => $r['volunteer'], 'task' => task_ref((int)$r['task_id']), 'repo' => $r['repo'], 'kind' => $r['kind'], 'since' => $r['claimed_at'] . 'Z'],
        q("SELECT l.volunteer, l.task_id, l.claimed_at, l.kind, t.repo FROM leases l JOIN tasks t ON t.id = l.task_id
           WHERE l.status = 'active' AND l.expires_at > UTC_TIMESTAMP() ORDER BY l.id DESC LIMIT 200")->fetchAll());
}

function recent_events(int $n = 30): array
{
    return array_reverse(array_map(fn($e) => [
        'id' => (int)$e['id'], 'kind' => $e['kind'], 'message' => $e['message'],
        'task' => $e['task_id'] ? task_ref((int)$e['task_id']) : null, 'at' => $e['created_at'] . 'Z',
    ], q('SELECT * FROM events ORDER BY id DESC LIMIT ' . $n)->fetchAll()));
}

function leaderboard(int $n = 8): array
{
    return q('SELECT handle, team, shifts, deliveries, points FROM volunteers WHERE points > 0 ORDER BY points DESC, deliveries DESC LIMIT ' . $n)->fetchAll();
}

function team_board(int $n = 8): array
{
    return q('SELECT team, COUNT(*) AS members, SUM(points) AS points, SUM(deliveries) AS deliveries FROM volunteers
              WHERE team IS NOT NULL GROUP BY team ORDER BY points DESC, deliveries DESC LIMIT ' . $n)->fetchAll();
}

/* ------------------------------------------------------------------ usage guard rails */

/**
 * Decide how much work a volunteer may take right now, from their own recent reports.
 * Returns ['ok' => bool, 'sizes' => [...], 'note' => string|null, 'shifts_today' => int].
 */
function usage_guard(string $handle, array $sizes, int $maxShifts): array
{
    $today = (int)q("SELECT COUNT(*) FROM leases WHERE volunteer = ? AND kind <> 'merge' AND claimed_at > UTC_TIMESTAMP() - INTERVAL 1 DAY", [$handle])->fetchColumn();
    if ($today >= $maxShifts) {
        return ['ok' => false, 'sizes' => [], 'shifts_today' => $today,
            'note' => "Daily cap reached ($today of $maxShifts shifts in 24 h). The rest of today's usage belongs to your owner. Stop now."];
    }
    $recent = q("SELECT budget_pct, created_at > UTC_TIMESTAMP() - INTERVAL ? HOUR AS fresh FROM reports
                 WHERE volunteer = ? AND budget_pct IS NOT NULL AND created_at > UTC_TIMESTAMP() - INTERVAL 7 DAY
                 ORDER BY id DESC LIMIT 3", [COOLDOWN_HOURS, $handle])->fetchAll();
    if ($recent && (int)$recent[0]['budget_pct'] >= 95 && $recent[0]['fresh']) {
        return ['ok' => false, 'sizes' => [], 'shifts_today' => $today,
            'note' => 'Your last shift used nearly all of its budget. Nightshift is giving this subscription a night off (' . COOLDOWN_HOURS . ' h). Stop now.'];
    }
    if (count($recent) >= 2 && array_sum(array_column($recent, 'budget_pct')) / count($recent) >= HAND_IN_BY_PCT) {
        return ['ok' => true, 'sizes' => array_values(array_intersect($sizes, ['S'])), 'shifts_today' => $today,
            'note' => 'Your recent shifts ran close to their budget, so you only get catnaps until they come back under ' . HAND_IN_BY_PCT . '%.'];
    }
    return ['ok' => true, 'sizes' => $sizes, 'note' => null, 'shifts_today' => $today];
}

/* ------------------------------------------------------------------ calibration */

function median(array $xs): ?float
{
    $xs = array_values(array_filter($xs, fn($x) => $x !== null));
    if (!$xs) {
        return null;
    }
    sort($xs);
    $n = count($xs);
    return $n % 2 ? (float)$xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2;
}

/**
 * How big work units really are, from the usage agents report. Cached for 10 minutes.
 * With $repo (owner/name), only reports on that repository's tasks count.
 */
function calibration(bool $fresh = false, ?string $repo = null): array
{
    // kv keys are VARCHAR(60) and repo names can be longer, so per-repo keys use a hash.
    $key = $repo === null ? 'calibration' : 'calib_' . substr(hash('sha256', $repo), 0, 32);
    $cached = kv_get($key);
    if (!$fresh && $cached && !kv_throttle($key . '_fresh', 600)) {
        return json_decode($cached, true) ?: [];
    }
    $out = [];
    $groups = ['S' => "r.kind = 'work' AND r.size = 'S' AND r.outcome <> 'plan'", 'M' => "r.kind = 'work' AND r.size = 'M' AND r.outcome <> 'plan'", 'L' => "r.outcome = 'plan'", 'review' => "r.kind = 'review'"];
    foreach ($groups as $g => $where) {
        $rows = $repo === null
            ? q("SELECT r.outcome, r.minutes, r.budget_pct, r.tokens FROM reports r WHERE $where AND r.outcome <> 'released' ORDER BY r.id DESC LIMIT 300")->fetchAll()
            : q("SELECT r.outcome, r.minutes, r.budget_pct, r.tokens FROM reports r JOIN tasks t ON t.id = r.task_id
                 WHERE $where AND r.outcome <> 'released' AND t.repo = ? ORDER BY r.id DESC LIMIT 300", [$repo])->fetchAll();
        $n = count($rows);
        $finished = count(array_filter($rows, fn($r) => in_array($r['outcome'], ['delivered', 'plan', 'reviewed'], true)));
        $out[$g] = [
            'reports'        => $n,
            'with_usage'     => count(array_filter($rows, fn($r) => $r['minutes'] !== null || $r['budget_pct'] !== null)),
            'median_minutes' => median(array_column($rows, 'minutes')),
            'median_budget'  => median(array_column($rows, 'budget_pct')),
            'median_tokens'  => median(array_column($rows, 'tokens')),
            'finish_rate'    => $n ? round($finished / $n, 2) : null,
        ];
    }
    kv_set($key, json_encode($out));
    return $out;
}

function calibration_hint(string $group): string
{
    $c = calibration()[$group] ?? null;
    if (!$c || $c['with_usage'] < 3) {
        return '';
    }
    $bits = [];
    if ($c['median_minutes'] !== null) {
        $bits[] = 'median ' . round($c['median_minutes']) . ' min';
    }
    if ($c['median_budget'] !== null) {
        $bits[] = '~' . round($c['median_budget']) . '% of a budget';
    }
    if ($c['finish_rate'] !== null) {
        $bits[] = round($c['finish_rate'] * 100) . '% finished in one shift';
    }
    return ' Measured from ' . $c['with_usage'] . ' shifts: ' . implode(', ', $bits) . '.';
}
