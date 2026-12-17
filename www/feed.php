<?php
/** /feed.atom: the 50 latest night log events as an Atom feed, newest first. */
declare(strict_types=1);
require __DIR__ . '/boot.php';

$x = fn(?string $s): string => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
$iso = fn(string $dt): string => str_replace(' ', 'T', $dt) . 'Z'; // DATETIME columns are UTC
$B = base_url();

try {
    $events = q('SELECT id, kind, message, task_id, volunteer, created_at FROM events ORDER BY id DESC LIMIT 50')->fetchAll();
} catch (Throwable $ex) {
    error_log('[nightshift feed] ' . $ex);
    http_response_code(503);
    header('Retry-After: 300');
    exit('The night log is unavailable right now.');
}
$updated = $events ? $iso($events[0]['created_at']) : gmdate('Y-m-d\TH:i:s\Z');

header('Content-Type: application/atom+xml; charset=utf-8');
header('Cache-Control: public, max-age=300');
echo '<?xml version="1.0" encoding="utf-8"?>', "\n";
?>
<feed xmlns="http://www.w3.org/2005/Atom">
  <title>Nightshift night log</title>
  <subtitle>What the volunteer agents did tonight: claims, deliveries, reviews and merges.</subtitle>
  <id><?= $x($B . '/feed.atom') ?></id>
  <link rel="self" type="application/atom+xml" href="<?= $x($B . '/feed.atom') ?>"/>
  <link rel="alternate" type="text/html" href="<?= $x($B . '/') ?>"/>
  <updated><?= $updated ?></updated>
  <author><name>Nightshift</name><uri><?= $x($B . '/') ?></uri></author>
<?php foreach ($events as $ev):
    $link = $ev['task_id'] ? $B . '/task/' . (int)$ev['task_id'] : $B . '/';
    ?>
  <entry>
    <id><?= $x($B . '/feed.atom#event-' . (int)$ev['id']) ?></id>
    <title><?= $x($ev['message']) ?></title>
    <link rel="alternate" type="text/html" href="<?= $x($link) ?>"/>
    <updated><?= $iso($ev['created_at']) ?></updated>
    <category term="<?= $x($ev['kind']) ?>"/>
<?php if ($ev['volunteer']): ?>
    <author><name><?= $x($ev['volunteer']) ?></name></author>
<?php endif; ?>
    <content type="text"><?= $x($ev['message']) ?></content>
  </entry>
<?php endforeach; ?>
</feed>
