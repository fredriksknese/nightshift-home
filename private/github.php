<?php
/**
 * GitHub, read-only and public: PR status, .nightshift.yml, and importing labelled issues.
 * Works without any token. If config.php has tokens.github_token (a read-only token owned by
 * the site, never a volunteer's), it is used to raise the rate limit.
 */
declare(strict_types=1);

if (!defined('APP_RUNNING')) {
    http_response_code(403);
    exit('Forbidden');
}

/** @return array{0:int,1:string,2:array<string,string>} code, body, lowercased headers */
function http_get(string $url, int $timeout = 6, array $headers = []): array
{
    $resp = [];
    $c = curl_init($url);
    curl_setopt_array($c, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_USERAGENT      => 'Nightshift/0.2 (+https://nightshift-home.com)',
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$resp) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $resp[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    return [$code, is_string($body) ? $body : '', $resp];
}

/** @return array{0:int,1:mixed,2:?string} code, decoded JSON, etag */
function gh_api(string $path, ?string $etag = null): array
{
    $h = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'];
    $tok = cfg()['tokens']['github_token'] ?? '';
    if ($tok !== '' && $tok !== 'change-me') {
        $h[] = 'Authorization: Bearer ' . $tok;
    }
    if ($etag) {
        $h[] = 'If-None-Match: ' . $etag;
    }
    [$code, $body, $hd] = http_get('https://api.github.com' . $path, 8, $h);
    if (isset($hd['x-ratelimit-remaining'])) {
        kv_set('gh_ratelimit', $hd['x-ratelimit-remaining'] . '/' . ($hd['x-ratelimit-limit'] ?? '?') . ' reset ' . ($hd['x-ratelimit-reset'] ?? ''));
    }
    return [$code, $code === 200 ? json_decode($body, true) : null, $hd['etag'] ?? null];
}

/** Fetch .nightshift.yml from the default branch. Returns [httpCode, text]. */
function fetch_nightshift_yml(string $repo): array
{
    [$code, $body] = http_get("https://raw.githubusercontent.com/$repo/HEAD/.nightshift.yml?t=" . time(), 6);
    return [$code, $code === 200 ? mb_substr($body, 0, 20000) : ''];
}

/** Tiny reader for the flat keys we care about: `key: value`. Not a YAML parser. */
function yml_value(string $yml, string $key): ?string
{
    if (preg_match('/^' . preg_quote($key, '/') . '\s*:\s*["\']?([^"\'\r\n#]+?)["\']?\s*(?:#.*)?$/mi', $yml, $m)) {
        return trim($m[1]);
    }
    return null;
}

/**
 * Start (or restart) registration of a public GitHub repo for issue import.
 * Returns the verify code for .nightshift.yml and a new repo key (shown once, stored hashed).
 * @throws InvalidArgumentException for input the caller should report back
 */
function register_repo(string $input, ?string $handle, ?string $email): array
{
    $repo = parse_repo($input) ?? throw new InvalidArgumentException('repo must be a GitHub repository, like https://github.com/owner/name');
    if (repo_forge($repo) !== 'github') {
        throw new InvalidArgumentException('Only GitHub repositories can be registered for now.');
    }
    [$code, $g] = gh_api("/repos/$repo");
    if ($code === 404) {
        throw new InvalidArgumentException("GitHub has no public repository $repo.");
    }
    if ($code === 200 && is_array($g)) {
        if (!empty($g['private'])) {
            throw new InvalidArgumentException('Only public repositories for now.');
        }
        $repo = $g['full_name'] ?? $repo;
    }
    $verify = 'ns-' . strtolower(token(9));
    $key = 'nsk_' . token(24);
    q('INSERT INTO repos (repo, pending_code, pending_key_hash, pending_email, pending_handle) VALUES (?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE pending_code = VALUES(pending_code), pending_key_hash = VALUES(pending_key_hash),
       pending_email = VALUES(pending_email), pending_handle = VALUES(pending_handle)', [$repo, $verify, sha($key), $email, $handle]);
    return ['repo' => $repo, 'verify_code' => $verify, 'repo_key' => $key];
}

/* ------------------------------------------------------------------ issue import */

function sync_due_repos(int $max): int
{
    $rows = q("SELECT * FROM repos WHERE verified_at IS NOT NULL
               AND (last_sync IS NULL OR last_sync < UTC_TIMESTAMP() - INTERVAL 20 MINUTE)
               ORDER BY last_sync IS NULL DESC, last_sync LIMIT $max")->fetchAll();
    foreach ($rows as $r) {
        sync_repo($r);
    }
    return count($rows);
}

function size_from_labels(array $labels, string $label): string
{
    foreach ($labels as $l) {
        $n = strtolower(is_array($l) ? (string)($l['name'] ?? '') : (string)$l);
        if (preg_match('/^(?:' . preg_quote(strtolower($label), '/') . '|size)\s*[:\/\-_ ]\s*(s|m|l|small|medium|large)$/', $n, $m)) {
            return strtoupper($m[1][0]);
        }
    }
    return 'M';
}

/** Pull "Done when / Acceptance" out of an issue body, if the author wrote one. */
function acceptance_from_body(string $body): ?string
{
    if (preg_match('/^#{1,4}\s*(?:done when|acceptance(?: criteria)?|definition of done)\s*:?\s*$(.+?)(?=^#{1,4}\s|\z)/ims', $body, $m)) {
        return clip($m[1], 4000);
    }
    return null;
}

/** Import or update tasks from issues labelled with the repo's import label. Returns a short note. */
function sync_repo(array $r): string
{
    q('UPDATE repos SET last_sync = UTC_TIMESTAMP() WHERE id = ?', [$r['id']]);
    $label = $r['import_label'] ?: 'nightshift';
    [$code, $issues, $etag] = gh_api("/repos/{$r['repo']}/issues?labels=" . rawurlencode($label) . '&state=all&per_page=50&sort=updated&direction=desc', $r['etag']);
    if ($code === 304) {
        q('UPDATE repos SET sync_note = ? WHERE id = ?', ['No changes since last look (' . gmdate('H:i') . ' UTC).', $r['id']]);
        return 'unchanged';
    }
    if ($code !== 200 || !is_array($issues)) {
        $note = $code === 403 || $code === 429 ? 'GitHub rate limit reached; will retry.' : "GitHub answered HTTP $code.";
        q('UPDATE repos SET sync_note = ? WHERE id = ?', [$note, $r['id']]);
        return $note;
    }
    $seen = [];
    $new = $upd = $closed = 0;
    foreach ($issues as $i) {
        if (!is_array($i) || isset($i['pull_request'])) {
            continue;
        }
        $num = (int)$i['number'];
        $seen[] = $num;
        $title = mb_substr((string)$i['title'], 0, 200);
        $raw = (string)($i['body'] ?? '');
        $body = mb_substr(trim($raw) !== '' ? $raw : '(No description. Read the issue and its comments.)', 0, 18000)
            . "\n\n---\nImported from GitHub issue: {$i['html_url']}\nMention `Fixes #$num` in your PR description.";
        $size = size_from_labels($i['labels'] ?? [], $label);
        $acc = acceptance_from_body($raw);
        $t = q('SELECT * FROM tasks WHERE repo = ? AND issue_number = ? AND kind = \'work\' AND parent_id IS NULL ORDER BY id DESC LIMIT 1', [$r['repo'], $num])->fetch();

        if (($i['state'] ?? '') === 'open') {
            if (!$t) {
                q("INSERT INTO tasks (repo, title, body, acceptance, size, status, verify_code, maintainer_key_hash, maintainer_handle, source, issue_number, notify_email)
                   VALUES (?, ?, ?, ?, ?, 'queued', ?, ?, ?, 'issue', ?, ?)",
                    [$r['repo'], $title, $body, $acc, $size, 'repo', $r['key_hash'], $r['maintainer_handle'], $num, null]);
                $id = (int)db()->lastInsertId();
                event('imported', task_ref($id) . " imported from {$r['repo']}#$num", $id);
                $new++;
            } elseif (in_array($t['status'], ['queued', 'pending'], true)
                && ($t['title'] !== $title || $t['body'] !== $body || $t['size'] !== $size || $t['acceptance'] !== $acc)) {
                q("UPDATE tasks SET title = ?, body = ?, size = ?, acceptance = ?, status = 'queued' WHERE id = ?", [$title, $body, $size, $acc, $t['id']]);
                $upd++;
            } elseif ($t['status'] === 'cancelled') {
                q("UPDATE tasks SET status = 'queued', attempts = 0 WHERE id = ?", [$t['id']]);
                event('requeued', task_ref((int)$t['id']) . " back on the roster: {$r['repo']}#$num was reopened", (int)$t['id']);
                $upd++;
            }
        } elseif ($t) {
            $completed = ($i['state_reason'] ?? '') === 'completed';
            if ($t['status'] === 'review' && $completed) {
                set_task_done((int)$t['id'], 'closed');
                $closed++;
            } elseif (in_array($t['status'], ['queued', 'pending', 'blocked'], true)) {
                q("UPDATE tasks SET status = 'cancelled' WHERE id = ? OR (parent_id = ? AND status IN ('queued','blocked'))", [$t['id'], $t['id']]);
                event('cancelled', task_ref((int)$t['id']) . " taken off the roster: {$r['repo']}#$num was closed", (int)$t['id']);
                $closed++;
            }
        }
    }
    // A complete listing lets us notice issues whose label was removed.
    if (count($issues) < 50) {
        $ph = $seen ? implode(',', array_map('intval', $seen)) : '0';
        $gone = q("SELECT id FROM tasks WHERE repo = ? AND source = 'issue' AND status = 'queued' AND issue_number NOT IN ($ph)", [$r['repo']])->fetchAll(PDO::FETCH_COLUMN);
        foreach ($gone as $gid) {
            q("UPDATE tasks SET status = 'cancelled' WHERE id = ?", [$gid]);
            event('cancelled', task_ref((int)$gid) . " taken off the roster: label `$label` removed", (int)$gid);
            $closed++;
        }
    }
    $note = sprintf('%s UTC: %d new, %d updated, %d closed.', gmdate('H:i'), $new, $upd, $closed);
    q('UPDATE repos SET etag = ?, sync_note = ? WHERE id = ?', [$etag, $note, $r['id']]);
    return $note;
}
