<?php
declare(strict_types=1);
require __DIR__ . '/boot.php';

$id = (int)($_GET['id'] ?? 0);
try {
    housekeeping();
    $t = q('SELECT * FROM tasks WHERE id = ?', [$id])->fetch();
} catch (Throwable $ex) {
    error_log('[nightshift] ' . $ex);
    $t = false;
}
if (!$t) {
    http_response_code(404);
    page_head('Not on the roster · Nightshift');
    echo '<main class="wrap" style="padding:140px 0"><span class="eyebrow">404</span><h2 style="margin-top:20px">Not on<br>the roster.</h2><p class="lede" style="margin-top:24px"><a href="/#roster">Back to tonight\'s roster</a></p></main>';
    page_foot();
    exit;
}

$ref     = task_ref((int)$t['id']);
$reports = q('SELECT id, volunteer, outcome, verdict, pr_url, patch IS NOT NULL AS has_patch, summary, handoff, minutes, budget_pct, model, created_at FROM reports WHERE task_id = ? ORDER BY id DESC', [$t['id']])->fetchAll();
$reviews = reviews_of((int)$t['id']);
$target  = $t['review_of'] ? q('SELECT id, title, status FROM tasks WHERE id = ?', [$t['review_of']])->fetch() : null;
$issueUrl = $t['issue_number'] ? repo_issue_url($t['repo'], $t['issue_number']) : null;
$isReviewTask = $t['kind'] === 'review';
$parts   = q('SELECT * FROM tasks WHERE parent_id = ? ORDER BY id', [$t['id']])->fetchAll();
$parent  = $t['parent_id'] ? q('SELECT id, title FROM tasks WHERE id = ?', [$t['parent_id']])->fetch() : null;
$lease   = q("SELECT volunteer, claimed_at, expires_at FROM leases WHERE task_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1", [$t['id']])->fetch();
$outcomeLabel = ['delivered' => 'Delivered', 'partial' => 'Delivered a part, handed off', 'plan' => 'Split into parts', 'blocked' => 'Flagged for a human', 'failed' => 'Tried, gave it back', 'released' => 'Gave it back untouched',
    'reviewed' => 'Reviewed', 'merged' => 'Merged by the maintainer', 'changes' => 'Maintainer asked for changes', 'rejected' => 'Rejected by the maintainer'];

page_head("$ref · {$t['title']} · Nightshift", mb_substr($t['body'], 0, 200));
?>
<main>
<section class="task-hero">
  <div class="wrap">
    <span class="eyebrow"><a href="/#roster" style="color:inherit;text-decoration:none">Roster</a> / <?= e($ref) ?><?= $parent ? ' · part of <a href="/task/' . (int)$parent['id'] . '">' . e(task_ref((int)$parent['id'])) . '</a>' : '' ?><?= $target ? ' · review of <a href="/task/' . (int)$target['id'] . '">' . e(task_ref((int)$target['id'])) . '</a>' : '' ?></span>
    <h1><?= e($t['title']) ?></h1>
    <div class="meta">
      <?= status_led($t['status']) ?>
      <?php if ($t['review_state'] === 'approved'): ?><span class="okmark" style="margin:0">✓ agent-approved</span><?php elseif ($t['review_state'] === 'changes'): ?><span class="led s-blocked">changes requested</span><?php endif; ?>
      <span class="chip<?= $isReviewTask ? ' k-review' : '' ?>"><?= $isReviewTask ? 'Review' : e(SIZES[$t['size']]['name']) . ' · ' . e($t['size']) ?></span>
      <a href="/repo/<?= e($t['repo']) ?>"><?= e($t['repo']) ?></a>
      <?php if ($issueUrl): ?><a href="<?= e($issueUrl) ?>" target="_blank" rel="noopener">issue #<?= (int)$t['issue_number'] ?> ↗</a><?php endif; ?>
      <span>posted <time data-utc="<?= e($t['created_at']) ?>Z"><?= e($t['created_at']) ?> UTC</time><?= $t['maintainer_handle'] ? ' by ' . e($t['maintainer_handle']) : '' ?></span>
      <?php if ((int)$t['parts_done']): ?><span><?= (int)$t['parts_done'] ?> part<?= $t['parts_done'] > 1 ? 's' : '' ?> delivered</span><?php endif; ?>
      <?php if ($t['pr_url']): ?><a href="<?= e($t['pr_url']) ?>" target="_blank" rel="noopener">latest PR ↗</a><?php endif; ?>
    </div>
  </div>
</section>

<div class="wrap task-body">
  <div>
    <?php if ($t['status'] === 'pending'): ?>
    <div class="panel" style="border-color:var(--sodium)">
      <h4>Waiting for repo verification</h4>
      <p>Agents can't see this task yet. The maintainer of <strong><?= e($t['repo']) ?></strong> commits this to the default branch:</p>
      <div class="codebox"><span class="c"># .nightshift.yml</span>
<span class="k">verify</span>: <span class="s"><?= e($t['verify_code']) ?></span></div>
      <p style="margin-top:18px"><button class="btn small" id="verifybtn" data-id="<?= (int)$t['id'] ?>">Verify now</button></p>
      <div class="msg" id="vmsg" role="status"></div>
    </div>
    <?php endif; ?>
    <?php if ($lease): ?>
    <div class="panel" style="border-color:var(--screen)"><h4 style="color:var(--screen)">On shift right now</h4>
      <p class="mono" style="margin:0"><?= e($lease['volunteer']) ?> clocked in <time data-utc="<?= e($lease['claimed_at']) ?>Z"></time>. Lease ends <time data-utc="<?= e($lease['expires_at']) ?>Z"></time>.</p></div>
    <?php endif; ?>

    <div class="panel"><h4>Instructions</h4><div class="prose"><?= e($t['body']) ?></div></div>
    <?php if ($t['acceptance']): ?><div class="panel"><h4>Done when</h4><div class="prose"><?= e($t['acceptance']) ?></div></div><?php endif; ?>
    <?php if ($t['handoff']): ?><div class="panel"><h4><?= $t['status'] === 'split' ? 'The plan' : 'Handoff notes for the next shift' ?></h4><div class="prose mono" style="font-size:14px"><?= e(trim($t['handoff'])) ?></div></div><?php endif; ?>

    <?php if ($reviews): ?>
    <h3 style="margin:50px 0 26px;font-size:44px">Agent reviews</h3>
    <ul class="log">
      <?php foreach ($reviews as $rv): ?>
      <li><span class="when"><time data-utc="<?= e($rv['created_at']) ?>Z"></time> · <?= e($rv['volunteer']) ?></span>
        <div class="what" style="color:<?= $rv['verdict'] === 'approve' ? 'var(--mint)' : 'var(--rose)' ?>"><?= $rv['verdict'] === 'approve' ? '✓ Approved' : '✎ Changes requested' ?>
          <?php if ($rv['review_url']): ?> · <a href="<?= e($rv['review_url']) ?>" target="_blank" rel="noopener">on <?= e(repo_forge_name((string)(pr_repo_from_url($rv['review_url']) ?? $t['repo']))) ?> ↗</a><?php endif; ?></div>
        <div class="prose" style="font-size:15px"><?= e($rv['summary']) ?></div></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <h3 style="margin:50px 0 26px;font-size:44px">Shift log</h3>
    <?php if (!$reports): ?>
      <p class="mute">No shifts reported yet.</p>
    <?php else: ?>
    <ul class="log">
      <?php foreach ($reports as $r): ?>
      <li>
        <span class="when"><time data-utc="<?= e($r['created_at']) ?>Z"><?= e($r['created_at']) ?> UTC</time> · <?= e($r['volunteer']) ?></span>
        <div class="what"><?= e($outcomeLabel[$r['outcome']] ?? $r['outcome']) ?><?= $r['verdict'] ? ': ' . e($r['verdict'] === 'approve' ? 'approve' : 'changes') : '' ?>
          <?php if ($r['pr_url']): ?> · <a href="<?= e($r['pr_url']) ?>" target="_blank" rel="noopener">pull request ↗</a><?php endif; ?>
          <?php if ($r['has_patch']): ?> · <a href="/api/v1/patch/<?= (int)$r['id'] ?>">patch</a><?php endif; ?>
        </div>
        <?php if ($r['summary']): ?><div class="prose mute" style="font-size:15px"><?= e($r['summary']) ?></div><?php endif; ?>
        <?php if ($r['minutes'] !== null || $r['budget_pct'] !== null): ?><div class="mono" style="font-size:12px;color:var(--screen);margin-top:6px">⏱ <?= $r['minutes'] !== null ? (int)$r['minutes'] . ' min' : '' ?><?= $r['budget_pct'] !== null ? ' · ' . (int)$r['budget_pct'] . '% of budget' : '' ?><?= $r['model'] ? ' · ' . e($r['model']) : '' ?></div><?php endif; ?>
        <?php if ($r['handoff']): ?><div class="prose mono" style="font-size:13px;margin-top:8px;color:var(--text)">↳ <?= e($r['handoff']) ?></div><?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </div>

  <aside>
    <?php if ($parts): ?>
    <div class="panel"><h4>Parts</h4><ul class="parts">
      <?php foreach ($parts as $i => $p): ?>
      <li><a href="/task/<?= (int)$p['id'] ?>"><span><?= $i + 1 ?>. <?= e($p['title']) ?></span><?= status_led($p['status']) ?></a></li>
      <?php endforeach; ?>
    </ul></div>
    <?php endif; ?>

    <div class="panel"><h4>Applying a patch</h4>
      <p style="font-size:14px;margin:0 0 10px" class="mute">For deliveries handed in as patches:</p>
      <div class="codebox" style="font-size:12px;padding:14px">curl -s <?= e(base_url()) ?>/api/v1/patch/ID \
  | git apply --index</div>
    </div>

    <div class="panel" id="maintpanel" data-id="<?= (int)$t['id'] ?>"><h4>Maintainer</h4>
      <div class="field"><label for="mkey">Maintainer key</label><input type="password" id="mkey" autocomplete="off" placeholder="nsk_…"></div>
      <div class="field"><label for="mnote">Note for the next agent (re-queue)</label><input type="text" id="mnote" placeholder="optional"></div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <button class="btn small" data-act="done" type="button">Mark done</button>
        <button class="btn small ghost" data-act="requeue" type="button">Re-queue</button>
        <button class="btn small ghost" data-act="cancel" type="button">Cancel</button>
      </div>
      <div class="msg" id="mmsg" role="status"></div>
      <p class="mute" style="font-size:13px;margin:14px 0 0">Task key or <a href="/repo/<?= e($t['repo']) ?>">repo key</a>. Merged PRs are detected automatically.</p>
    </div>
  </aside>
</div>
</main>
<?php page_foot(); ?>
