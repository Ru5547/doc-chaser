<?php
declare(strict_types=1);

use Webklex\PHPIMAP\ClientManager;

require_once __DIR__ . '/AttachmentStore.php';

final class MailFetcher
{
    public function __construct(private PDO $db, private array $imap)
    {
    }

    /** Reads recent mail. With $dry = true nothing is saved. */
    public function fetch(bool $dry = false, int $days = 3, int $limit = 30): array
    {
        $cm = new ClientManager();
        $client = $cm->make([
            'host' => $this->imap['host'],
            'port' => $this->imap['port'],
            'encryption' => 'ssl',
            'validate_cert' => true,
            'username' => $this->imap['username'],
            'password' => $this->imap['password'],
            'protocol' => 'imap',
        ]);
        $client->connect();

        $messages = $client->getFolder('INBOX')
            ->query()
            ->since(date('d-M-Y', strtotime("-{$days} days")))
            ->leaveUnread()
            ->limit($limit)
            ->get();

        $out = ['seen' => 0, 'imported' => 0, 'duplicate' => 0, 'unmatched' => 0, 'files' => 0, 'rows' => []];

        $dupInbox = $this->db->prepare('SELECT 1 FROM inbox WHERE message_id = ?');
        $dupUn = $this->db->prepare('SELECT 1 FROM unmatched_mail WHERE message_id = ?');
        $match = $this->db->prepare('SELECT e.id FROM engagements e JOIN clients c ON c.id = e.client_id WHERE lower(c.email) = ? ORDER BY e.tax_year DESC LIMIT 1');
        $addInbox = $this->db->prepare('INSERT INTO inbox (engagement_id, from_email, subject, body, attachments, message_id) VALUES (?, ?, ?, ?, ?, ?)');
        $addUn = $this->db->prepare('INSERT OR IGNORE INTO unmatched_mail (message_id, from_email, subject) VALUES (?, ?, ?)');

        foreach ($messages as $m) {
            $out['seen']++;

            $mid = trim((string)$m->getMessageId());
            if ($mid === '') {
                $mid = 'uid-' . $m->getUid();
            }
            $fromList = $m->getFrom();
            $from = strtolower(trim((string)($fromList[0]->mail ?? '')));
            $subject = mb_substr(trim((string)$m->getSubject()), 0, 200);

            $body = trim((string)$m->getTextBody());
            if ($body === '') {
                $body = trim(html_entity_decode(strip_tags((string)$m->getHTMLBody())));
            }
            $body = mb_substr($body, 0, 3000);

            // Attachment names, and (only when really importing) their contents.
            $names = [];
            $files = [];
            foreach ($m->getAttachments() as $a) {
                $n = trim((string)(method_exists($a, 'getName') ? $a->getName() : ($a->name ?? '')));
                if ($n === '') {
                    continue;
                }
                $names[] = $n;
                $content = null;
                if (!$dry) {
                    try {
                        $content = method_exists($a, 'getContent') ? $a->getContent() : ($a->content ?? null);
                    } catch (Throwable $e) {
                        $content = null;
                    }
                }
                $files[] = [$n, is_string($content) ? $content : null];
            }
            $namesText = mb_substr(implode(', ', $names), 0, 500);

            $dupInbox->execute([$mid]);
            $isDup = (bool)$dupInbox->fetchColumn();
            $dupUn->execute([$mid]);
            $isDup = $isDup || (bool)$dupUn->fetchColumn();
            if ($isDup) {
                $out['duplicate']++;
                $out['rows'][] = ['already saved', $from, $subject, $namesText];
                continue;
            }

            $match->execute([$from]);
            $engId = $match->fetchColumn();

            if ($engId === false) {
                $out['unmatched']++;
                $out['rows'][] = ['unknown sender (not sent to AI)', $from, $subject, $namesText];
                if (!$dry) {
                    $addUn->execute([$mid, $from, $subject]);
                }
                continue;
            }

            $out['imported']++;
            $out['rows'][] = [$dry ? 'would import' : 'imported', $from, $subject, $namesText];
            if (!$dry) {
                $addInbox->execute([(int)$engId, $from, $subject, $body, $namesText, $mid]);
                $inboxId = (int)$this->db->lastInsertId();
                if ($files) {
                    try {
                        $out['files'] += AttachmentStore::saveAll($this->db, $inboxId, $files);
                    } catch (Throwable $e) {
                        error_log('Saving attachments failed: ' . $e->getMessage());
                    }
                }
            }
        }

        $client->disconnect();
        return $out;
    }
}
