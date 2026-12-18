<?php
/**
 * Private GitHub REST proxy for the site owner's own agents:  /gh/<api path>  ->  https://api.github.com/<api path>
 *
 * For sandboxes that can reach this site but cannot make GitHub API calls themselves (e.g. to open a PR).
 * Off unless config.php has a `github_proxy` block. Then:
 *   - Callers send `X-Proxy-Key: <key>`; config.php stores only its SHA-256 (key_sha256).
 *   - The GitHub token lives in config.php and is added here. A caller's own Authorization header is dropped.
 *   - Only /user, /rate_limit and /repos/{owner}/{name}/... for the repos in `repos` are passed on,
 *     with the methods in `methods`. Anything else gets 403. Unknown or missing key: 404, as if off.
 *
 *   curl -H "X-Proxy-Key: $NS_GH_KEY" https://nightshift-home.com/gh/repos/OWNER/NAME/pulls \
 *        -d '{"title":"…","head":"my-branch","base":"main","body":"…"}'
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function gh_fail(int $code, string $msg): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['message' => $msg, 'proxy' => true], JSON_UNESCAPED_SLASHES);
    exit;
}

$px = cfg()['github_proxy'] ?? null;
$keyHash = is_array($px) ? strtolower((string)($px['key_sha256'] ?? '')) : '';
$token = is_array($px) ? (string)($px['token'] ?? '') : '';
$given = (string)($_SERVER['HTTP_X_PROXY_KEY'] ?? '');
if (!preg_match('/^[0-9a-f]{64}$/', $keyHash) || $token === '' || $given === '' || !hash_equals($keyHash, sha($given))) {
    gh_fail(404, 'Not Found');
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$methods = array_map('strtoupper', (array)($px['methods'] ?? ['GET', 'POST', 'PATCH', 'PUT']));
if (!in_array($method, $methods, true)) {
    gh_fail(405, "Method $method is not allowed through this proxy.");
}

// The API path: everything after /gh in the raw request URI.
$uri = (string)($_SERVER['REQUEST_URI'] ?? '');
[$rawPath, $query] = array_pad(explode('?', $uri, 2), 2, '');
if (!preg_match('#^/gh(/[A-Za-z0-9_.\-/%~:+,@]*)$#', $rawPath, $m)) {
    gh_fail(400, 'Bad path.');
}
$path = $m[1];
if (str_contains($path, '..') || str_contains($path, '//') || stripos($path, '%2e') !== false || stripos($path, '%2f') !== false) {
    gh_fail(400, 'Bad path.');
}

$repos = array_map('strtolower', (array)($px['repos'] ?? []));
$ok = in_array($path, ['/user', '/rate_limit'], true);
if (!$ok && preg_match('#^/repos/([^/]+)/([^/]+)(?:/|$)#', $path, $r)) {
    $ok = in_array(strtolower(rawurldecode($r[1]) . '/' . rawurldecode($r[2])), $repos, true);
}
if (!$ok) {
    gh_fail(403, 'This path or repository is not on the proxy allowlist.');
}

$body = file_get_contents('php://input', false, null, 0, 10 * 1024 * 1024 + 1);
if ($body === false || strlen($body) > 10 * 1024 * 1024) {
    gh_fail(413, 'Body too large (10 MB max).');
}

$h = [
    'Authorization: Bearer ' . $token,
    'Accept: ' . ($_SERVER['HTTP_ACCEPT'] ?? 'application/vnd.github+json'),
    'X-GitHub-Api-Version: ' . ($_SERVER['HTTP_X_GITHUB_API_VERSION'] ?? '2022-11-28'),
];
if (!empty($_SERVER['CONTENT_TYPE'])) {
    $h[] = 'Content-Type: ' . $_SERVER['CONTENT_TYPE'];
}
if ($body !== '' && empty($_SERVER['CONTENT_TYPE'])) {
    $h[] = 'Content-Type: application/json';
}

$pass = ['content-type', 'link', 'location', 'etag', 'retry-after', 'x-github-request-id',
         'x-ratelimit-limit', 'x-ratelimit-remaining', 'x-ratelimit-reset', 'x-ratelimit-used', 'x-oauth-scopes'];
$self = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'nightshift-home.com') . '/gh/';
$c = curl_init('https://api.github.com' . $path . ($query !== '' ? '?' . $query : ''));
curl_setopt_array($c, [
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_CONNECTTIMEOUT => 6,
    CURLOPT_USERAGENT      => 'Nightshift-proxy/1.0',
    CURLOPT_HTTPHEADER     => $h,
    CURLOPT_HEADERFUNCTION => function ($ch, $line) use ($pass, $self) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $k = strtolower(trim($k));
            if (in_array($k, $pass, true)) {
                // Keep pagination and redirects on the proxy.
                $v = str_replace('https://api.github.com/', $self, trim($v));
                header("$k: $v", false);
            }
        }
        return strlen($line);
    },
]);
if ($method === 'HEAD') {
    curl_setopt($c, CURLOPT_NOBODY, true);
} elseif ($method !== 'GET' || $body !== '') {
    curl_setopt($c, CURLOPT_POSTFIELDS, $body);
}
$resp = curl_exec($c);
$code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
$err = curl_error($c);
curl_close($c);

if ($resp === false || $code === 0) {
    gh_fail(502, 'GitHub could not be reached: ' . $err);
}
http_response_code($code);
echo $resp;
