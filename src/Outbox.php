<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sends approved reminders. Rules live here in code:
 * - only drafts you approved, only once
 * - to the client's email on file (never an address from the draft text)
 * - off until config.php says test mode or live
 * - a daily limit
 */
final class Outbox
{
    /** Sends one approved draft. Returns [ok, message]. */
    public static function send(PDO $db, array $config, int $draftId, ?callable $sender = null): array
    {
        $mail = $config['mail'] ?? [];
        $live = ($mail['live'] ?? false) === true;
        $test = trim((string)($mail['test_recipient'] ?? ''));
        if (!$live && !filter_var($test, FILTER_VALIDATE_EMAIL)) {
            return [false, 'Sending is switched off. In config.php, set mail.test_recipient (to test) or mail.live = true.'];
        }

        $cap = (int)($mail['max_per_day'] ?? 50);
        $today = (int)$db->query("SELECT COUNT(*) FROM drafts WHERE date(sent_at) = date('now')")->fetchColumn();
        if ($today >= $cap) {
            return [false, "Daily sending limit of {$cap} reached. Try again tomorrow."];
        }

        // Claim the draft first, so a double click cannot send it twice.
        $claim = $db->prepare("UPDATE drafts SET status = 'sending' WHERE id = ? AND status = 'approved' AND sent_at IS NULL");
        $claim->execute([$draftId]);
        if ($claim->rowCount() !== 1) {
            return [false, 'That draft is not approved, or it was already sent.'];
        }

        $st = $db->prepare('SELECT d.subject, d.body, c.email FROM drafts d JOIN engagements e ON e.id = d.engagement_id JOIN clients c ON c.id = e.client_id WHERE d.id = ?');
        $st->execute([$draftId]);
        $row = $st->fetch();

        $fail = function (string $why) use ($db, $draftId): array {
            $db->prepare("UPDATE drafts SET status = 'approved', send_error = ? WHERE id = ?")->execute([mb_substr($why, 0, 300), $draftId]);
            return [false, $why];
        };

        if (!$row || !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
            return $fail("The client's email address on file is not valid.");
        }
        $subject = trim((string)$row['subject']);
        if ($subject === '' || preg_match('/[\r\n]/', $subject)) {
            return $fail('The subject is empty or has a line break. Edit the draft and approve it again.');
        }

        $to = $live ? $row['email'] : $test;
        if (!$live) {
            $subject = '[TEST - would go to ' . $row['email'] . '] ' . $subject;
        }

        $sender ??= [self::class, 'smtp'];
        try {
            $sender($config, $to, $subject, (string)$row['body']);
        } catch (Throwable $e) {
            return $fail('Could not send: ' . $e->getMessage());
        }

        $db->prepare("UPDATE drafts SET status = 'sent', sent_at = CURRENT_TIMESTAMP, send_error = NULL WHERE id = ?")->execute([$draftId]);
        return [true, $live ? 'Sent to ' . $row['email'] . '.' : 'TEST MODE: sent to ' . $test . ' instead of ' . $row['email'] . '.'];
    }

    /** Sends one email through Gmail with the mailbox login from config.php. */
    public static function smtp(array $config, string $to, string $subject, string $body): void
    {
        $imap = $config['imap'] ?? [];
        $user = (string)($imap['username'] ?? '');
        $pass = (string)($imap['password'] ?? '');
        if ($user === '' || $pass === '') {
            throw new RuntimeException('The mailbox login is missing in config.php.');
        }

        $m = new PHPMailer(true);
        $m->isSMTP();
        $m->Host = 'smtp.gmail.com';
        $m->Port = 587;
        $m->SMTPAuth = true;
        $m->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $m->Username = $user;
        $m->Password = $pass;
        $m->Timeout = 25;
        $m->CharSet = 'UTF-8';
        $m->setFrom($user, (string)($config['mail']['from_name'] ?? ''));
        $m->addAddress($to);
        $m->isHTML(false);
        $m->Subject = $subject;
        $m->Body = $body;
        $m->send();
    }

    /** What the Drafts page should tell the CPA about the sending mode. */
    public static function mode(array $config): array
    {
        $mail = $config['mail'] ?? [];
        if (($mail['live'] ?? false) === true) {
            return ['live', 'LIVE: approved reminders are emailed to the clients.'];
        }
        $test = trim((string)($mail['test_recipient'] ?? ''));
        if (filter_var($test, FILTER_VALIDATE_EMAIL)) {
            return ['test', 'TEST MODE: every email goes to ' . $test . ', not to the client.'];
        }
        return ['off', 'Sending is off. Set mail.test_recipient in config.php to try it safely.'];
    }
}
