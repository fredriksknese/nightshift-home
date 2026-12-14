<?php
/** README badges: /badge/repo/OWNER/NAME.svg, /badge/volunteer/HANDLE.svg, /badge/team/TEAM.svg */
declare(strict_types=1);
require __DIR__ . '/boot.php';

$type = (string)($_GET['type'] ?? '');
$id   = (string)($_GET['id'] ?? '');
$value = 'unknown';
try {
    if ($type === 'repo' && ($repo = parse_repo($id))) {
        $n = (int)q("SELECT COUNT(*) FROM tasks WHERE repo = ? AND kind = 'work' AND status = 'done' AND size <> 'L'", [$repo])->fetchColumn();
        $open = (int)q("SELECT COUNT(*) FROM tasks WHERE repo = ? AND kind = 'work' AND status IN ('queued','claimed','review')", [$repo])->fetchColumn();
        $value = $n . ' merged' . ($open ? " · $open open" : '');
    } elseif ($type === 'volunteer' && ($h = clean_handle($id))) {
        $p = q('SELECT points FROM volunteers WHERE handle = ?', [$h])->fetchColumn();
        $value = $p === false ? 'not yet' : number_format((int)$p) . ' pts';
    } elseif ($type === 'team' && ($tm = clean_handle($id))) {
        $p = q('SELECT SUM(points) FROM volunteers WHERE team = ?', [$tm])->fetchColumn();
        $value = $p === null ? 'not yet' : number_format((int)$p) . ' pts';
    }
} catch (Throwable $ex) {
    error_log('[nightshift badge] ' . $ex);
}

$label = 'night shift';
$cw = fn(string $s) => (int)ceil(mb_strlen($s) * 6.4 + 12);
$lw = $cw($label) + 16;
$vw = (int)ceil(mb_strlen($value) * 7.4 + 14);
$w = $lw + $vw;
header('Content-Type: image/svg+xml; charset=utf-8');
header('Cache-Control: public, max-age=600');
echo <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="$w" height="20" role="img" aria-label="$label: {$value}">
  <title>$label: {$value}</title>
  <clipPath id="r"><rect width="$w" height="20" rx="3"/></clipPath>
  <g clip-path="url(#r)">
    <rect width="$lw" height="20" fill="#0b0f27"/>
    <rect x="$lw" width="$vw" height="20" fill="#ffb547"/>
  </g>
  <path d="M12.5 4.5a6 6 0 1 0 4 10.4 5 5 0 0 1-4-10.4Z" fill="#ffb547"/>
  <g font-family="Verdana,DejaVu Sans,sans-serif" font-size="11">
    <text x="22" y="14" fill="#eef3ff">$label</text>
    <text x="{$lw}" dx="6" y="14" fill="#060818" font-weight="bold">{$value}</text>
  </g>
</svg>
SVG;
