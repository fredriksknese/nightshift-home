<?php
/**
 * Operator command line for the server. Not reachable from the web.
 *
 *   php private/admin.php register [--handle=NAME] OWNER/REPO [OWNER/REPO ...]
 *       Starts registration for each repo, without the web API's daily limit.
 *       Prints one JSON line per repo: {repo, verify_code, repo_key} or {repo, error}.
 *       The repo keys are secrets: redirect the output into a private file.
 *
 *   php private/admin.php repos
 *       Lists registered repos and their state.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}
define('APP_RUNNING', true);
require __DIR__ . '/lib.php';

$args = array_slice($argv, 1);
$cmd = array_shift($args);
$handle = null;
foreach ($args as $i => $a) {
    if (str_starts_with($a, '--handle=')) {
        $handle = clean_handle(substr($a, 9));
        unset($args[$i]);
    }
}

switch ($cmd) {
    case 'register':
        foreach ($args as $r) {
            try {
                echo json_encode(register_repo($r, $handle, null), JSON_UNESCAPED_SLASHES), "\n";
            } catch (Throwable $ex) {
                echo json_encode(['repo' => $r, 'error' => $ex->getMessage()], JSON_UNESCAPED_SLASHES), "\n";
            }
        }
        break;

    case 'repos':
        foreach (q('SELECT repo, import_label, verified_at, pending_code IS NOT NULL AS pending, last_sync, sync_note FROM repos ORDER BY repo')->fetchAll() as $r) {
            printf("%-42s %-9s %-8s %s\n", $r['repo'], $r['verified_at'] ? 'verified' : 'unverif.', $r['pending'] ? 'pending' : '', $r['sync_note'] ?? '');
        }
        break;

    default:
        fwrite(STDERR, "usage: php private/admin.php register [--handle=NAME] OWNER/REPO ... | repos\n");
        exit(1);
}
