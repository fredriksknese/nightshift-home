<?php
declare(strict_types=1);
require __DIR__ . '/boot.php';
$email = (string)($_GET['e'] ?? '');
$ok = $email !== '' && hash_equals(unsub_sig($email), (string)($_GET['s'] ?? ''));
if ($ok && $_SERVER['REQUEST_METHOD'] === 'POST' || $ok && isset($_POST['List-Unsubscribe'])) {
    q('INSERT IGNORE INTO unsubscribed (email_hash) VALUES (?)', [sha(strtolower($email))]);
    q('DELETE FROM outbox WHERE to_email = ? AND sent_at IS NULL', [$email]);
    $done = true;
}
page_head('Unsubscribe · Nightshift@Home');
?>
<main class="wrap" style="padding:140px 0;max-width:760px">
  <span class="eyebrow">Email</span>
  <?php if (!$ok): ?>
    <h2 style="margin-top:20px">Link<br>expired.</h2><p class="lede" style="margin-top:24px">This unsubscribe link is not valid. Use the link from the latest email.</p>
  <?php elseif (!empty($done)): ?>
    <h2 style="margin-top:20px">Quiet<br>nights.</h2><p class="lede" style="margin-top:24px">No more email to <?= e($email) ?>.</p>
  <?php else: ?>
    <h2 style="margin-top:20px">Stop the<br>emails?</h2><p class="lede" style="margin:24px 0">Nightshift will stop emailing <?= e($email) ?> about tasks.</p>
    <form method="post"><button class="btn" type="submit">Unsubscribe</button></form>
  <?php endif; ?>
</main>
<?php page_foot();
