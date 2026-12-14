<?php
/**
 * Mail: maintainers get a short note when something happens to their task.
 * Messages are queued in `outbox` and sent by tick() over SMTP (config mail.smtp).
 */
declare(strict_types=1);

if (!defined('APP_RUNNING')) {
    http_response_code(403);
    exit('Forbidden');
}

function unsub_sig(string $email): string
{
    return substr(hash_hmac('sha256', strtolower($email), secret()), 0, 24);
}

function unsub_url(string $email): string
{
    return base_url() . '/unsubscribe?e=' . rawurlencode($email) . '&s=' . unsub_sig($email);
}

function is_unsubscribed(string $email): bool
{
    return (bool)q('SELECT 1 FROM unsubscribed WHERE email_hash = ?', [sha(strtolower($email))])->fetchColumn();
}

function queue_mail(string $to, string $subject, string $body): void
{
    if (is_unsubscribed($to)) {
        return;
    }
    // At most 30 mails per address per day, whatever happens.
    $n = (int)q('SELECT COUNT(*) FROM outbox WHERE to_email = ? AND created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY', [$to])->fetchColumn();
    if ($n >= 30) {
        return;
    }
    $body .= "\n\n-- \nNightshift@Home · " . base_url() . "\nStop these emails: " . unsub_url($to) . "\n";
    q('INSERT INTO outbox (to_email, subject, body) VALUES (?, ?, ?)', [$to, mb_substr($subject, 0, 200), $body]);
}

/** Who hears about a task: the address given with the task, else the repo's maintainer address. */
function task_recipient(array $t): ?string
{
    if (!empty($t['notify_email'])) {
        return $t['notify_email'];
    }
    $root = $t;
    foreach (['review_of', 'parent_id'] as $col) {
        if (!empty($root[$col])) {
            $p = q('SELECT * FROM tasks WHERE id = ?', [$root[$col]])->fetch();
            if ($p && !empty($p['notify_email'])) {
                return $p['notify_email'];
            }
        }
    }
    $r = repo_row($t['repo']);
    return $r['email'] ?? null;
}

function notify_task(int $taskId, string $what, string $detail = ''): void
{
    $t = q('SELECT * FROM tasks WHERE id = ?', [$taskId])->fetch();
    if (!$t || !($to = task_recipient($t))) {
        return;
    }
    $ref = task_ref($taskId);
    $subjects = [
        'delivered' => "[$ref] Work handed in: {$t['title']}",
        'partial'   => "[$ref] A part was handed in: {$t['title']}",
        'plan'      => "[$ref] Split into parts: {$t['title']}",
        'blocked'   => "[$ref] Needs you: {$t['title']}",
        'approve'   => "[$ref] Agent review: approved",
        'changes'   => "[$ref] Agent review: changes requested",
        'done'      => "[$ref] Done: {$t['title']}",
    ];
    $body = "Hello from the night shift.\n\n"
        . ($subjects[$what] ?? "[$ref] Update") . "\n"
        . "Repository: {$t['repo']}\n\n"
        . ($detail !== '' ? trim($detail) . "\n\n" : '')
        . 'Task page: ' . base_url() . '/task/' . $taskId . "\n";
    queue_mail($to, $subjects[$what] ?? "[$ref] Update", $body);
}

function process_outbox(int $max): int
{
    $rows = q('SELECT * FROM outbox WHERE sent_at IS NULL AND attempts < 4 ORDER BY id LIMIT ' . $max)->fetchAll();
    $sent = 0;
    foreach ($rows as $m) {
        $err = smtp_send($m['to_email'], $m['subject'], $m['body']);
        if ($err === null) {
            q('UPDATE outbox SET sent_at = UTC_TIMESTAMP(), attempts = attempts + 1, error = NULL WHERE id = ?', [$m['id']]);
            $sent++;
        } else {
            q('UPDATE outbox SET attempts = attempts + 1, error = ? WHERE id = ?', [mb_substr($err, 0, 300), $m['id']]);
            error_log('[nightshift mail] ' . $err);
            break; // the server is probably unhappy; try again next tick
        }
    }
    return $sent;
}

/** Minimal SMTP client (STARTTLS on 587 or implicit TLS on 465). Returns null on success, else an error. */
function smtp_send(string $to, string $subject, string $body): ?string
{
    $c = cfg()['mail']['smtp'] ?? null;
    if (!$c || empty($c['host']) || empty($c['user'])) {
        return 'SMTP not configured';
    }
    $implicit = ($c['encryption'] ?? '') === 'ssl';
    $ctx = stream_context_create(['ssl' => ['peer_name' => $c['host'], 'verify_peer' => true]]);
    $fp = @stream_socket_client(($implicit ? 'ssl://' : 'tcp://') . $c['host'] . ':' . (int)$c['port'], $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        return "connect: $errstr";
    }
    stream_set_timeout($fp, 15);
    $read = function () use ($fp): string {
        $out = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $out .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        return $out;
    };
    $cmd = function (?string $line, array $ok) use ($fp, $read): string {
        if ($line !== null) {
            fwrite($fp, $line . "\r\n");
        }
        $r = $read();
        if (!in_array((int)substr($r, 0, 3), $ok, true)) {
            throw new RuntimeException(trim(($line !== null && str_starts_with($line, 'AUTH') ? 'AUTH' : (string)$line) . ' -> ' . $r));
        }
        return $r;
    };
    $host = parse_url(base_url(), PHP_URL_HOST) ?: 'nightshift-home.com';
    try {
        $cmd(null, [220]);
        $cmd("EHLO $host", [250]);
        if (!$implicit && ($c['encryption'] ?? '') === 'tls') {
            $cmd('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new RuntimeException('TLS handshake failed');
            }
            $cmd("EHLO $host", [250]);
        }
        $cmd('AUTH LOGIN', [334]);
        $cmd(base64_encode($c['user']), [334]);
        $cmd(base64_encode($c['pass']), [235]);
        $from = $c['from_email'] ?: $c['user'];
        $cmd("MAIL FROM:<$from>", [250]);
        $cmd('RCPT TO:<' . str_replace(['<', '>', "\r", "\n"], '', $to) . '>', [250, 251]);
        $cmd('DATA', [354]);
        $headers = [
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'From: ' . mb_encode_mimeheader($c['from_name'] ?: 'Nightshift@Home', 'UTF-8', 'Q') . " <$from>",
            "To: <$to>",
            'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'Q'),
            'Message-ID: <' . bin2hex(random_bytes(12)) . "@$host>",
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            'List-Unsubscribe: <' . unsub_url($to) . '>',
            'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
            'Auto-Submitted: auto-generated',
        ];
        if (!empty($c['reply_to'])) {
            $headers[] = 'Reply-To: <' . $c['reply_to'] . '>';
        }
        $text = preg_replace("/\r\n|\r|\n/", "\r\n", $body);
        $text = preg_replace('/^\./m', '..', $text); // dot-stuffing
        fwrite($fp, implode("\r\n", $headers) . "\r\n\r\n" . $text . "\r\n.\r\n");
        $cmd(null, [250]);
        $cmd('QUIT', [221]);
        fclose($fp);
        return null;
    } catch (Throwable $ex) {
        @fclose($fp);
        return $ex->getMessage();
    }
}
