<?php
declare(strict_types=1);

/*
 * Forges: the single place that knows hosts.
 *
 * Canonical repo ids:
 *   GitHub    owner/name                       (unchanged, so existing rows, badges and URLs keep working)
 *   GitLab    gitlab.com/group[/subgroup...]/name
 *   Codeberg  codeberg.org/owner/name           (Forgejo)
 *
 * Hosts are a fixed allowlist. No self-hosted instances: every URL we build or fetch
 * points at one of these, which keeps user input from steering requests elsewhere (SSRF).
 */

const FORGES = [
    'github.com'   => ['forge' => 'github',  'name' => 'GitHub',   'pr' => 'pull',              'issues' => 'issues'],
    'gitlab.com'   => ['forge' => 'gitlab',  'name' => 'GitLab',   'pr' => '-/merge_requests',  'issues' => '-/issues'],
    'codeberg.org' => ['forge' => 'forgejo', 'name' => 'Codeberg', 'pr' => 'pulls',             'issues' => 'issues'],
];
const FORGE_SEGMENT = '[A-Za-z0-9_.\-]+';
const GITLAB_MAX_DEPTH = 20; // group/subgroups/name, GitLab's own nesting limit
const REPO_ID_MAX = 255;     // tasks.repo and repos.repo are VARCHAR(255)
const REPO_INPUT_HELP = 'repo must be a public GitHub, GitLab or Codeberg repository, like https://github.com/owner/name';

/** Any repo URL or id on an allowed forge -> canonical id, or null. */
function parse_repo(mixed $s): ?string
{
    $s = is_string($s) ? trim($s) : '';
    $seg = FORGE_SEGMENT;
    // GitHub, exactly as before: "https://github.com/owner/repo(.git)(/...)" or "owner/repo".
    if (preg_match("~^(?:https?://)?(?:www\.)?github\.com/($seg)/($seg?)(?:\.git)?(?:/.*)?$~", $s, $m)
        || preg_match("~^($seg)/($seg)$~", $s, $m)) {
        // GitHub owners never contain dots, so "gitlab.com/x" is not a GitHub repo.
        return isset(FORGES[strtolower($m[1])]) ? null : repo_id_fits($m[1] . '/' . $m[2]);
    }
    // Codeberg: owner/name, then anything (/issues/3, /pulls/4, ...).
    if (preg_match("~^(?:https?://)?(?:www\.)?codeberg\.org/($seg)/($seg?)(?:\.git)?(?:[/?#].*)?$~", $s, $m)) {
        return forge_segments_ok([$m[1], $m[2]]) ? repo_id_fits('codeberg.org/' . $m[1] . '/' . $m[2]) : null;
    }
    // GitLab: any depth of groups; pages below a project start with "/-/".
    if (preg_match('~^(?:https?://)?(?:www\.)?gitlab\.com/(.+)$~', $s, $m)) {
        $path = preg_split('~/-(?:/|$)|[?#]~', $m[1], 2)[0];
        $path = preg_replace('~\.git$~', '', rtrim($path, '/'));
        $parts = explode('/', $path);
        if (count($parts) < 2 || count($parts) > GITLAB_MAX_DEPTH || !forge_segments_ok($parts)
            || !preg_match('~^' . $seg . '(?:/' . $seg . ')+$~', $path)) {
            return null;
        }
        return repo_id_fits('gitlab.com/' . $path);
    }
    return null;
}

/** The id if it fits the repo columns, else null (never truncate: that would name another repo). */
function repo_id_fits(string $id): ?string
{
    return strlen($id) <= REPO_ID_MAX ? $id : null;
}

/** No empty, "." or ".." path segments: they would rewrite the URLs we build. */
function forge_segments_ok(array $parts): bool
{
    foreach ($parts as $p) {
        if ($p === '' || trim($p, '.') === '') {
            return false;
        }
    }
    return true;
}

/** Host of a canonical repo id. GitHub ids carry no host. */
function repo_host(string $repo): string
{
    $first = strtolower(explode('/', $repo, 2)[0]);
    return $first !== 'github.com' && isset(FORGES[$first]) ? $first : 'github.com';
}

/** 'github' | 'gitlab' | 'forgejo' */
function repo_forge(string $repo): string
{
    return FORGES[repo_host($repo)]['forge'];
}

/** Human name of the forge, for links: 'GitHub' | 'GitLab' | 'Codeberg' */
function repo_forge_name(string $repo): string
{
    return FORGES[repo_host($repo)]['name'];
}

/** Path on the forge: 'owner/name' or 'group/sub/name'. */
function repo_path(string $repo): string
{
    $host = repo_host($repo);
    return str_starts_with(strtolower($repo), $host . '/') ? substr($repo, strlen($host) + 1) : $repo;
}

function repo_web_url(string $repo): string
{
    return 'https://' . repo_host($repo) . '/' . repo_path($repo);
}

function repo_clone_url(string $repo): string
{
    return repo_web_url($repo) . '.git';
}

function repo_issue_url(string $repo, int|string $n): string
{
    return repo_web_url($repo) . '/' . FORGES[repo_host($repo)]['issues'] . '/' . (int)$n;
}

/**
 * Repo id a pull/merge request URL belongs to, or null if it is not one:
 * GitHub /pull/N, GitLab /-/merge_requests/N, Codeberg /pulls/N.
 */
function pr_repo_from_url(?string $u): ?string
{
    $u = (string)$u;
    foreach (FORGES as $host => $f) {
        $prefix = 'https://' . $host . '/';
        if (!str_starts_with($u, $prefix)) {
            continue;
        }
        $pr = preg_quote($f['pr'], '~');
        if (!preg_match("~^(.+?)/$pr/\d+(?:[/#?].*)?$~", substr($u, strlen($prefix)), $m)) {
            return null;
        }
        $path = $m[1];
        $depth = substr_count($path, '/') + 1;
        if ($f['forge'] === 'gitlab' ? $depth < 2 || $depth > GITLAB_MAX_DEPTH : $depth !== 2) {
            return null;
        }
        if (!preg_match('~^' . FORGE_SEGMENT . '(?:/' . FORGE_SEGMENT . ')+$~', $path)) {
            return null;
        }
        if ($f['forge'] !== 'github' && !forge_segments_ok(explode('/', $path))) {
            return null;
        }
        return repo_id_fits($f['forge'] === 'github' ? $path : $host . '/' . $path);
    }
    return null;
}

/** Number of a pull/merge request URL on an allowed forge, or null. */
function pr_number_from_url(?string $u): ?int
{
    $repo = pr_repo_from_url($u);
    if ($repo === null) {
        return null;
    }
    $pr = preg_quote(FORGES[repo_host($repo)]['pr'], '~');
    return preg_match("~/$pr/(\d+)(?:[/#?]|$)~", (string)$u, $m) ? (int)$m[1] : null;
}

/** Is this a pull/merge request URL (on $repo, when given)? */
function is_pr_url(?string $u, ?string $repo = null): bool
{
    $r = pr_repo_from_url($u);
    return $r !== null && ($repo === null || strcasecmp($r, $repo) === 0);
}
