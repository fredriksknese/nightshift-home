<?php
/**
 * Forges, read-only and public: PR status, .nightshift.yml, and importing labelled issues.
 * Works without any token. If config.php has tokens.github_token / gitlab_token / codeberg_token
 * (read-only tokens owned by the site, never a volunteer's), each is sent only to its own host.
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

/**
 * Read-only API call to GitLab or Codeberg. The host comes from the fixed FORGES allowlist, never from input.
 * An optional site token (tokens.gitlab_token / tokens.codeberg_token) is sent only to its own host.
 * @return array{0:int,1:string} code, raw body
 */
function forge_api_raw(string $repo, string $path, int $timeout = 8): array
{
    $forge = repo_forge($repo);
    $base = ['gitlab' => 'https://gitlab.com/api/v4', 'forgejo' => 'https://codeberg.org/api/v1'][$forge]
        ?? throw new LogicException("forge_api_raw is not for $forge");
    $tok = cfg()['tokens'][$forge === 'gitlab' ? 'gitlab_token' : 'codeberg_token'] ?? '';
    $h = ['Accept: application/json'];
    if ($tok !== '' && $tok !== 'change-me') {
        // An Authorization header (not PRIVATE-TOKEN) so curl drops it if a redirect leaves the host.
        $h[] = 'Authorization: ' . ($forge === 'gitlab' ? 'Bearer ' : 'token ') . $tok;
    }
    [$code, $body] = http_get($base . $path, $timeout, $h);
    return [$code, $body];
}

/** API path of a project/repo: GitLab /projects/<urlencoded path>, Codeberg /repos/<owner>/<name>. */
function forge_repo_api_path(string $repo): string
{
    $path = repo_path($repo);
    return repo_forge($repo) === 'gitlab'
        ? '/projects/' . rawurlencode($path)
        : '/repos/' . implode('/', array_map('rawurlencode', explode('/', $path)));
}

/**
 * Does $repo exist publicly on its forge?
 * @return array{exists:?bool,public:?bool,repo:string,default_branch:?string,code:int}
 *   exists/public are null when the forge could not be asked (rate limit, outage); repo is the canonical id with the forge's own casing.
 */
function forge_repo_info(string $repo): array
{
    $forge = repo_forge($repo);
    if ($forge === 'github') {
        [$code, $g] = gh_api("/repos/$repo");
    } else {
        [$code, $body] = forge_api_raw($repo, forge_repo_api_path($repo));
        $g = $code === 200 ? json_decode($body, true) : null;
    }
    $out = ['exists' => null, 'public' => null, 'repo' => $repo, 'default_branch' => null, 'code' => $code];
    if ($code === 404) {
        $out['exists'] = false; // private repos also answer 404 to anonymous calls
    } elseif ($code === 200 && is_array($g)) {
        $name = (string)($forge === 'gitlab' ? ($g['path_with_namespace'] ?? '') : ($g['full_name'] ?? ''));
        $out['exists'] = true;
        $out['public'] = $forge === 'gitlab' ? ($g['visibility'] ?? '') === 'public' : empty($g['private']);
        $out['default_branch'] = isset($g['default_branch']) ? (string)$g['default_branch'] : null;
        // The forge's own spelling (or new name after a rename), kept on the same host.
        $canon = $name !== '' ? parse_repo($forge === 'github' ? $name : repo_host($repo) . '/' . $name) : null;
        if ($canon !== null) {
            $out['repo'] = $canon;
        }
    }
    return $out;
}

/**
 * State of a pull/merge request on its forge: 'merged', 'closed' (unmerged), 'open', or null if unknown.
 * GitHub /pulls/N, GitLab /merge_requests/:iid, Codeberg /pulls/N.
 */
function forge_pr_state(string $prUrl): ?string
{
    $repo = pr_repo_from_url($prUrl);
    $n = $repo !== null ? pr_number_from_url($prUrl) : null;
    if ($n === null) {
        return null;
    }
    $forge = repo_forge($repo);
    if ($forge === 'github') {
        [$code, $pr] = gh_api("/repos/$repo/pulls/$n");
    } else {
        [$code, $body] = forge_api_raw($repo, forge_repo_api_path($repo) . ($forge === 'gitlab' ? '/merge_requests/' : '/pulls/') . $n);
        $pr = $code === 200 ? json_decode($body, true) : null;
    }
    if ($code !== 200 || !is_array($pr)) {
        return null;
    }
    $merged = match ($forge) {
        'github'  => !empty($pr['merged_at']),
        'gitlab'  => ($pr['state'] ?? '') === 'merged',
        default   => ($pr['merged'] ?? false) === true,
    };
    if ($merged) {
        return 'merged';
    }
    return ($pr['state'] ?? '') === 'closed' ? 'closed' : 'open';
}

/** Fetch .nightshift.yml from the default branch. Returns [httpCode, text]. */
function fetch_nightshift_yml(string $repo): array
{
    switch (repo_forge($repo)) {
        case 'github':
            [$code, $body] = http_get("https://raw.githubusercontent.com/$repo/HEAD/.nightshift.yml?t=" . time(), 6);
            break;
        case 'gitlab':
            $ref = forge_repo_info($repo)['default_branch'] ?? 'HEAD';
            [$code, $body] = forge_api_raw($repo, forge_repo_api_path($repo) . '/repository/files/.nightshift.yml/raw?ref=' . rawurlencode($ref), 6);
            break;
        default: // forgejo: no ref means the default branch
            [$code, $body] = forge_api_raw($repo, forge_repo_api_path($repo) . '/raw/.nightshift.yml', 6);
    }
    return [$code, $code === 200 ? mb_substr($body, 0, 20000) : ''];
}

/** Shared check for registration and task posting. Throws with a message naming the right forge. */
function require_public_repo(string $repo): string
{
    $info = forge_repo_info($repo);
    $forge = repo_forge_name($repo);
    if ($info['exists'] === false) {
        throw new InvalidArgumentException("$forge has no public repository " . repo_path($repo) . '.');
    }
    if ($info['public'] === false) {
        throw new InvalidArgumentException('Only public repositories for now.');
    }
    return $info['repo'];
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
 * Start (or restart) registration of a public GitHub, GitLab or Codeberg repo for issue import.
 * Returns the verify code for .nightshift.yml and a new repo key (shown once, stored hashed).
 * @throws InvalidArgumentException for input the caller should report back
 */
function register_repo(string $input, ?string $handle, ?string $email): array
{
    $repo = parse_repo($input) ?? throw new InvalidArgumentException(REPO_INPUT_HELP);
    $repo = require_public_repo($repo);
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

/**
 * Labelled issues of a repo on its forge, normalised to
 * {number, title, body, state 'open'|'closed', completed, labels[] strings, url, is_pr}.
 * @return array{0:int,1:?array,2:?string} code, issues (null on error), etag (GitHub only)
 */
function forge_fetch_issues(string $repo, string $label, ?string $etag): array
{
    $l = rawurlencode($label);
    $forge = repo_forge($repo);
    if ($forge === 'github') {
        [$code, $list, $etag] = gh_api("/repos/$repo/issues?labels=$l&state=all&per_page=50&sort=updated&direction=desc", $etag);
    } else {
        $q = $forge === 'gitlab'
            ? "/issues?labels=$l&state=all&per_page=50&order_by=updated_at&sort=desc"
            : "/issues?labels=$l&state=all&type=issues&limit=50";
        [$code, $body] = forge_api_raw($repo, forge_repo_api_path($repo) . $q);
        $list = $code === 200 ? json_decode($body, true) : null;
        $etag = null;
    }
    if ($code !== 200 || !is_array($list)) {
        return [$code, null, $etag];
    }
    $out = [];
    foreach ($list as $i) {
        if (!is_array($i)) {
            continue;
        }
        $state = (string)($i['state'] ?? '');
        $closed = $state === 'closed';
        $out[] = [
            'number'    => (int)($forge === 'gitlab' ? ($i['iid'] ?? 0) : ($i['number'] ?? 0)),
            'title'     => (string)($i['title'] ?? ''),
            'body'      => (string)($forge === 'gitlab' ? ($i['description'] ?? '') : ($i['body'] ?? '')),
            'state'     => $closed ? 'closed' : (in_array($state, ['open', 'opened'], true) ? 'open' : $state),
            // Only GitHub tells "completed" from "not planned"; elsewhere a closed issue counts as completed.
            'completed' => $closed && ($forge !== 'github' || ($i['state_reason'] ?? '') === 'completed'),
            'labels'    => array_map(fn($x) => is_array($x) ? (string)($x['name'] ?? '') : (string)$x, (array)($i['labels'] ?? [])),
            'url'       => (string)($forge === 'gitlab' ? ($i['web_url'] ?? '') : ($i['html_url'] ?? '')),
            'is_pr'     => !empty($i['pull_request']),
        ];
    }
    return [$code, $out, $etag];
}

/** Footer for an imported task body, with the closing keyword that works on that forge. */
function issue_footer(string $repo, string $url, int $num): string
{
    return match (repo_forge($repo)) {
        'gitlab'  => "\n\n---\nImported from GitLab issue: $url\nMention `Closes #$num` in your merge request description.",
        'forgejo' => "\n\n---\nImported from Codeberg issue: $url\nMention `Fixes #$num` in your PR description.",
        default   => "\n\n---\nImported from GitHub issue: $url\nMention `Fixes #$num` in your PR description.",
    };
}

/** Import or update tasks from issues labelled with the repo's import label. Returns a short note. */
function sync_repo(array $r): string
{
    q('UPDATE repos SET last_sync = UTC_TIMESTAMP() WHERE id = ?', [$r['id']]);
    $label = $r['import_label'] ?: 'nightshift';
    [$code, $issues, $etag] = forge_fetch_issues($r['repo'], $label, $r['etag']);
    if ($code === 304) {
        q('UPDATE repos SET sync_note = ? WHERE id = ?', ['No changes since last look (' . gmdate('H:i') . ' UTC).', $r['id']]);
        return 'unchanged';
    }
    if ($issues === null) {
        $forge = repo_forge_name($r['repo']);
        $note = $code === 403 || $code === 429 ? "$forge rate limit reached; will retry." : "$forge answered HTTP $code.";
        q('UPDATE repos SET sync_note = ? WHERE id = ?', [$note, $r['id']]);
        return $note;
    }
    $seen = [];
    $new = $upd = $closed = 0;
    foreach ($issues as $i) {
        if ($i['is_pr'] || $i['number'] < 1) {
            continue;
        }
        $num = $i['number'];
        $seen[] = $num;
        $title = mb_substr($i['title'], 0, 200);
        $raw = $i['body'];
        $body = mb_substr(trim($raw) !== '' ? $raw : '(No description. Read the issue and its comments.)', 0, 18000)
            . issue_footer($r['repo'], $i['url'], $num);
        $size = size_from_labels($i['labels'], $label);
        $acc = acceptance_from_body($raw);
        $t = q('SELECT * FROM tasks WHERE repo = ? AND issue_number = ? AND kind = \'work\' AND parent_id IS NULL ORDER BY id DESC LIMIT 1', [$r['repo'], $num])->fetch();

        if ($i['state'] === 'open') {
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
            $completed = $i['completed'];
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
