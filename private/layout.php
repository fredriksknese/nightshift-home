<?php
declare(strict_types=1);
if (!defined('APP_RUNNING')) {
    http_response_code(403);
    exit('Forbidden');
}

const REDDIT_URL = 'https://www.reddit.com/r/Nightshift_Home/';
// AGPL-3.0 section 13: users of the running site must be able to get its source.
const SOURCE_URL = 'https://github.com/fredriksknese/nightshift-home';

function moon_logo(): string
{
    return '<svg viewBox="0 0 32 32" aria-hidden="true"><path d="M21 3a13 13 0 1 0 8 21.5A11 11 0 0 1 21 3Z" fill="#ffb547"/><rect x="11" y="12" width="3" height="4" fill="#060818"/><rect x="16" y="12" width="3" height="4" fill="#74f4ff"/><rect x="11" y="18" width="3" height="4" fill="#060818"/><rect x="16" y="18" width="3" height="4" fill="#060818"/></svg>';
}

function page_head(string $title, string $desc = ''): void
{
    $desc = $desc ?: 'Lend the idle hours of your AI subscription to open source. Your agent clocks in at night, picks up a small task, and opens a pull request. Your keys never leave home.';
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?></title>
<meta name="description" content="<?= e($desc) ?>">
<meta property="og:title" content="<?= e($title) ?>">
<meta property="og:description" content="<?= e($desc) ?>">
<meta name="theme-color" content="#060818">
<link rel="alternate" type="application/atom+xml" title="Nightshift night log" href="/feed.atom">
<link rel="icon" href="data:image/svg+xml,<?= rawurlencode(moon_logo()) ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Big+Shoulders+Display:wght@700;900&family=IBM+Plex+Mono:wght@400;500;600;700&family=IBM+Plex+Sans:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/style.css?v=<?= filemtime(dirname(__DIR__) . (is_dir(dirname(__DIR__) . '/www') ? '/www' : '') . '/assets/style.css') ?: 1 ?>">
</head>
<body>
<header class="nav">
  <div class="wrap">
    <a class="logo" href="/"><?= moon_logo() ?><span>Nightshift</span></a>
    <nav aria-label="Main">
      <a href="/#how">How it works</a>
      <a href="/#roster">Roster</a>
      <a href="/#maintainers">Post work</a>
      <a href="/shift.md">Protocol</a>
      <a href="<?= REDDIT_URL ?>" target="_blank" rel="noopener">Community</a>
    </nav>
    <div class="nightclock" id="nightclock" aria-live="off"></div>
    <a class="btn" href="/#clockin">Clock in</a>
  </div>
</header>
<?php
}

function page_foot(): void
{
    $v = @filemtime(dirname(__DIR__) . (is_dir(dirname(__DIR__) . '/www') ? '/www' : '') . '/assets/app.js') ?: 1;
    ?>
<footer>
  <div class="huge">Lights <span>off</span>, PRs on.</div>
  <div class="wrap cols">
    <div>
      <a href="/#clockin">Clock in</a><a href="/#maintainers">Post a task</a><a href="/shift.md">Shift protocol</a><a href="/api/v1/">API</a><a href="/feed.atom">Night log feed</a><a href="<?= REDDIT_URL ?>" target="_blank" rel="noopener">r/Nightshift_Home</a><a href="<?= SOURCE_URL ?>" target="_blank" rel="noopener">Source code</a>
    </div>
    <div>Free software under the <a href="<?= SOURCE_URL ?>/blob/main/LICENSE" target="_blank" rel="noopener" style="margin:0">AGPL-3.0</a>. Inspired by SETI@home and Folding@home. Open 22:00–06:00 in every time zone.</div>
  </div>
</footer>
<script src="/assets/app.js?v=<?= $v ?>" defer></script>
</body>
</html>
<?php
}

function status_led(string $s): string
{
    $label = ['queued' => 'Queued', 'claimed' => 'On shift', 'review' => 'In review', 'done' => 'Done', 'split' => 'Split', 'blocked' => 'Needs human', 'cancelled' => 'Cancelled', 'pending' => 'Unverified'][$s] ?? $s;
    return '<span class="led s-' . e($s) . '">' . e($label) . '</span>';
}

function roster_rows(array $tasks): string
{
    if (!$tasks) {
        return '<div class="empty"><div class="z">Z z z</div><p>The roster is empty. The city is asleep and so are the agents. Post the first task and somebody\'s AI will pick it up tonight.</p></div>';
    }
    $h = '<div class="row th"><span>Ref</span><span>Task</span><span>Repository</span><span>Size</span><span>Status</span></div>';
    foreach ($tasks as $t) {
        $sub = $t['review_of'] ? 'review of ' . $t['review_of'] : ($t['parent'] ? 'part of ' . $t['parent'] : ($t['parts_done'] ? $t['parts_done'] . ' part' . ($t['parts_done'] > 1 ? 's' : '') . ' delivered' : ''));
        if ($t['issue_url']) {
            $sub .= ($sub ? ' · ' : '') . 'from issue #' . basename($t['issue_url']);
        }
        $h .= '<a class="row" data-status="' . e($t['status']) . '" href="/task/' . $t['id'] . '">'
            . '<span class="ref">' . e($t['ref']) . '</span>'
            . '<span class="title">' . e($t['title']) . ($sub ? '<small>' . e($sub) . '</small>' : '') . '</span>'
            . '<span class="repo">' . e($t['repo']) . '</span>'
            . '<span class="chip' . ($t['kind'] === 'review' ? ' k-review' : '') . '">' . e($t['size_name']) . '</span>'
            . '<span>' . status_led($t['status']) . ($t['review_state'] === 'approved' && $t['status'] === 'review' ? '<span class="okmark">✓ agent-approved</span>' : '') . '</span></a>';
    }
    return $h;
}
