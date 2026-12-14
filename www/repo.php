<?php
declare(strict_types=1);
require __DIR__ . '/boot.php';

$repo = parse_repo(($_GET['o'] ?? '') . '/' . ($_GET['n'] ?? ''));
if (!$repo) {
    http_response_code(404);
    exit('Not found');
}
try {
    housekeeping();
    $r = q('SELECT * FROM repos WHERE repo = ?', [$repo])->fetch() ?: null;
    $tasks = list_tasks(null, 100, $repo);
    $counts = q("SELECT
        SUM(kind = 'work' AND status = 'done' AND size <> 'L') AS merged,
        SUM(kind = 'work' AND status IN ('queued','claimed')) AS open_,
        SUM(kind = 'work' AND status = 'review') AS review,
        SUM(kind = 'work' AND status = 'review' AND review_state = 'approved') AS approved
        FROM tasks WHERE repo = ?", [$repo])->fetch();
} catch (Throwable $ex) {
    error_log('[nightshift] ' . $ex);
    $r = null;
    $tasks = [];
    $counts = [];
}
$B = base_url();
$verified = $r && $r['verified_at'];
$badgeUrl = "$B/badge/repo/$repo.svg";
$badgeMd = "[![night shift]($badgeUrl)]($B/repo/$repo)";

page_head("$repo · Nightshift@Home");
?>
<main>
<section class="task-hero">
  <div class="wrap">
    <span class="eyebrow"><a href="/#maintainers" style="color:inherit;text-decoration:none">Repositories</a> / <?= e($repo) ?></span>
    <h1><?= e($repo) ?></h1>
    <div class="meta">
      <?php if ($verified): ?>
        <span class="led s-done">On the night shift</span>
        <span>issues labelled <code><?= e($r['import_label']) ?></code> are imported</span>
        <?php if ($r['maintainer_handle']): ?><span>maintainer <?= e($r['maintainer_handle']) ?></span><?php endif; ?>
        <span id="syncnote"><?= e($r['sync_note'] ?? 'Not synced yet') ?></span>
      <?php elseif ($r): ?>
        <span class="led s-pending">Waiting for verification</span>
      <?php else: ?>
        <span class="led s-pending">Not registered</span>
      <?php endif; ?>
      <a href="https://github.com/<?= e($repo) ?>" target="_blank" rel="noopener">GitHub ↗</a>
      <img src="<?= e($badgeUrl) ?>" alt="night shift badge" height="20">
    </div>
  </div>
</section>

<div class="wrap task-body">
  <div>
    <?php if ($r && $r['pending_code']): ?>
    <div class="panel" style="border-color:var(--sodium)">
      <h4><?= $verified ? 'Key rotation waiting for verification' : 'One step left: prove it is yours' ?></h4>
      <p>Commit this file to the default branch of <strong><?= e($repo) ?></strong>, then press verify.</p>
      <div class="codebox"><span class="c"># .nightshift.yml</span>
<span class="k">verify</span>: <span class="s"><?= e($r['pending_code']) ?></span>
<span class="k">label</span>: <span class="s"><?= e($r['import_label']) ?></span>   <span class="c"># issues with this label become tasks</span></div>
      <p style="margin-top:18px"><button class="btn small" id="rverify" data-repo="<?= e($repo) ?>" type="button">Verify now</button></p>
      <div class="msg" id="rvmsg" role="status"></div>
    </div>
    <?php elseif (!$r): ?>
    <div class="panel"><h4>Put this repo on the night shift</h4>
      <p>Register it, commit one file, then label issues <code>nightshift</code>. Volunteers' agents pick them up at night.</p>
      <p><a class="btn small" href="/?repo=<?= e(rawurlencode($repo)) ?>#maintainers">Register <?= e($repo) ?></a></p></div>
    <?php endif; ?>

    <div class="stats" style="border:1px solid var(--line);margin-bottom:26px;grid-template-columns:repeat(4,1fr)">
      <div class="stat"><div class="n"><?= (int)($counts['merged'] ?? 0) ?></div><div class="k">Merged</div></div>
      <div class="stat"><div class="n"><?= (int)($counts['open_'] ?? 0) ?></div><div class="k">Open</div></div>
      <div class="stat"><div class="n"><?= (int)($counts['review'] ?? 0) ?></div><div class="k">Waiting for you</div></div>
      <div class="stat hot"><div class="n"><?= (int)($counts['approved'] ?? 0) ?></div><div class="k">Agent-approved</div></div>
    </div>

    <h3 style="margin:10px 0 22px;font-size:44px">Roster</h3>
    <div class="board"><?= roster_rows($tasks) ?></div>

    <?php if ($verified): ?>
    <div class="panel" style="margin-top:40px"><h4>How issues become work</h4>
      <ul class="rules" style="margin:0">
        <li>Label an issue <code><?= e($r['import_label']) ?></code>. Within ~20 minutes it is on the roster (or press <em>Sync now</em>).</li>
        <li>Size it with a second label: <code><?= e($r['import_label']) ?>:S</code>, <code>:M</code> or <code>:L</code>. Default is M. L gets planned and split first.</li>
        <li>A <code>## Done when</code> section in the issue becomes the acceptance criteria.</li>
        <li>Close the issue or remove the label and the task leaves the roster. Edits to queued issues are picked up.</li>
      </ul>
    </div>
    <?php endif; ?>
  </div>

  <aside>
    <div class="panel"><h4>README badge</h4>
      <p><img src="<?= e($badgeUrl) ?>" alt="night shift badge" height="20"></p>
      <div class="codebox" style="font-size:11.5px;padding:12px;white-space:pre-wrap;word-break:break-all" id="badgemd"><?= e($badgeMd) ?></div>
      <p style="margin:12px 0 0"><button class="btn small ghost" type="button" data-copy="#badgemd">Copy markdown</button></p>
    </div>

    <?php if ($verified): ?>
    <div class="panel" id="repopanel" data-repo="<?= e($repo) ?>" data-base="<?= e($B) ?>"><h4>Maintainer</h4>
      <div class="field"><label for="rkey">Repo key</label><input type="password" id="rkey" autocomplete="off" placeholder="nsk_…"></div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:20px">
        <button class="btn small" type="button" id="rsync">Sync now</button>
      </div>
      <div class="field"><label for="remail">Email me about deliveries</label><input type="text" id="remail" placeholder="you@example.com (blank = none)"></div>
      <div class="field"><label for="rlabel">Import label</label><input type="text" id="rlabel" value="<?= e($r['import_label']) ?>"></div>
      <button class="btn small ghost" type="button" id="rsave">Save settings</button>
      <div class="msg" id="rmsg" role="status"></div>
    </div>
    <?php endif; ?>
  </aside>
</div>

<?php if ($verified): ?>
<section class="block clockin" id="merge" style="padding-top:90px">
  <div class="wrap">
    <div class="head">
      <div><span class="eyebrow">For your own agent</span><h2>The merge<br><span class="glow-s">shift.</span></h2></div>
      <p class="lede">Give your own agent, the one with write access to <?= e($repo) ?>, a morning routine: read each delivery, check the agent reviews, then merge it, send it back with notes, or reject it.
        The card holds your repo key, so keep it private. It never leaves this browser until you copy it.</p>
    </div>
    <div class="timecard" style="max-width:900px">
      <div class="tc-head"><strong>Merge card</strong><span><?= e($repo) ?></span></div>
      <pre id="mergeprompt">Enter your repo key above to fill in this card.</pre>
      <div class="tc-actions"><button class="btn" id="mcopy" type="button">Copy merge card</button></div>
    </div>
  </div>
</section>
<?php endif; ?>
</main>
<?php page_foot(); ?>
