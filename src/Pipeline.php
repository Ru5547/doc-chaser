<?php
declare(strict_types=1);

use Anthropic\Client;

require_once __DIR__ . '/MailFetcher.php';
require_once __DIR__ . '/IntakeAgent.php';
require_once __DIR__ . '/DraftAgent.php';

/** The jobs the web pages trigger: check mail, read mail, write drafts. */
final class Pipeline
{
    private static function nameOf(array $r): string
    {
        return (string)($r['name'] ?? $r['client_name'] ?? $r['email'] ?? 'Client');
    }

    /** Fetch new mail (if a mailbox is set up), then let the agent read every unread email. */
    public static function checkMail(PDO $db, array $config): array
    {
        $out = ['fetched' => null, 'processed' => 0, 'errors' => []];

        $imap = $config['imap'] ?? [];
        if (!empty($imap['username']) && !empty($imap['password'])) {
            try {
                $out['fetched'] = (new MailFetcher($db, $imap))->fetch(false);
            } catch (Throwable $e) {
                $out['errors'][] = 'Mailbox: ' . $e->getMessage();
            }
        } else {
            $out['errors'][] = 'No mailbox is set up in config.php yet, so only saved emails were read.';
        }

        $out['processed'] = self::readPending($db, $config, $out['errors']);
        return $out;
    }

    /** Runs the intake agent on every email not yet read. Returns how many were read. */
    public static function readPending(PDO $db, array $config, array &$errors): int
    {
        $todo = $db->query('SELECT * FROM inbox WHERE processed = 0 ORDER BY id')->fetchAll();
        if (!$todo) {
            return 0;
        }
        $agent = new IntakeAgent(new Client(apiKey: (string)$config['anthropic_api_key']), $db);
        $done = 0;
        foreach ($todo as $m) {
            try {
                $agent->process($m);
                $db->prepare('UPDATE inbox SET processed = 1 WHERE id = ?')->execute([(int)$m['id']]);
                $done++;
            } catch (Throwable $e) {
                $errors[] = 'Email #' . $m['id'] . ': ' . $e->getMessage();
            }
        }
        return $done;
    }

    /** Turns a checkMail result into [type, message] pairs for the page. */
    public static function messages(array $r): array
    {
        $m = [];
        if ($r['fetched'] !== null) {
            $f = $r['fetched'];
            $m[] = ['ok', "Mailbox checked: {$f['imported']} new email(s) saved, {$f['unmatched']} from unknown senders ignored" . ($f['files'] > 0 ? ", {$f['files']} file(s) saved." : '.')];
        }
        if ($r['processed'] > 0) {
            $m[] = ['ok', "The agent read {$r['processed']} email(s). See the Inbox page for what it did."];
        } elseif (!$r['errors']) {
            $m[] = ['info', 'No new emails to read.'];
        }
        foreach ($r['errors'] as $e) {
            $m[] = ['bad', $e];
        }
        return $m;
    }

    /** Writes a reminder draft for one engagement. Returns [type, message]. */
    public static function draftFor(PDO $db, array $config, int $engId): array
    {
        $st = $db->prepare('SELECT e.id AS eid, e.tax_year, e.due_date, c.* FROM engagements e JOIN clients c ON c.id = e.client_id WHERE e.id = ?');
        $st->execute([$engId]);
        $r = $st->fetch();
        if (!$r) {
            return ['bad', 'Client not found.'];
        }
        $wait = $db->prepare("SELECT COUNT(*) FROM drafts WHERE engagement_id = ? AND status = 'draft'");
        $wait->execute([$engId]);
        if ((int)$wait->fetchColumn() > 0) {
            return ['info', 'A reminder is already waiting for your approval on the Drafts page.'];
        }
        $agent = new DraftAgent(new Client(apiKey: (string)$config['anthropic_api_key']), $db);
        $res = $agent->draft($engId, self::nameOf($r), (string)$r['tax_year'], (string)$r['due_date']);
        return match ($res['status']) {
            'saved' => ['ok', 'Reminder written. Review and approve it on the Drafts page.'],
            'skipped' => ['info', 'Nothing is missing for this client, so no reminder is needed.'],
            default => ['bad', 'The agent could not save a draft (' . $res['status'] . '). Try again.'],
        };
    }

    /** Writes drafts for every client with missing documents and no waiting draft. */
    public static function draftAll(PDO $db, array $config): array
    {
        $rows = $db->query(
            "SELECT e.id AS eid, e.tax_year, e.due_date, c.*
             FROM engagements e JOIN clients c ON c.id = e.client_id
             WHERE NOT EXISTS (SELECT 1 FROM drafts d WHERE d.engagement_id = e.id AND d.status = 'draft')
             ORDER BY e.id"
        )->fetchAll();

        $agent = new DraftAgent(new Client(apiKey: (string)$config['anthropic_api_key']), $db);
        $saved = 0;
        $errors = [];
        foreach ($rows as $r) {
            try {
                $res = $agent->draft((int)$r['eid'], self::nameOf($r), (string)$r['tax_year'], (string)$r['due_date']);
                if ($res['status'] === 'saved') {
                    $saved++;
                }
            } catch (Throwable $e) {
                $errors[] = self::nameOf($r) . ': ' . $e->getMessage();
            }
        }
        $m = [['ok', $saved > 0 ? "{$saved} reminder draft(s) written. Review them below." : 'No new drafts were needed.']];
        foreach ($errors as $e) {
            $m[] = ['bad', $e];
        }
        return $m;
    }
}
