<?php
declare(strict_types=1);

use Anthropic\Client;
require_once __DIR__ . '/RunLog.php';
final class DraftAgent
{
    private const MAX_TURNS = 4;
    private ?int $savedId = null;

    public function __construct(
        private Client $client,
        private PDO $db,
        private string $model = 'claude-haiku-5-5',
    ) {
    }

    private function tools(): array
    {
        return [[
            'name' => 'save_draft',
            'description' => 'Save the reminder email as a draft for the CPA to approve. You write only the subject, the opening and the closing. The system adds the document list itself.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'subject' => ['type' => 'string', 'description' => 'Short subject line.'],
                    'intro' => ['type' => 'string', 'description' => 'Greeting and 1 to 3 short sentences that come before the document list.'],
                    'closing' => ['type' => 'string', 'description' => '1 or 2 short sentences after the list, then a sign-off.'],
                ],
                'required' => ['subject', 'intro', 'closing'],
            ],
        ]];
    }

    private function missingItems(int $engId): array
    {
        $st = $this->db->prepare("SELECT item FROM checklist_items WHERE engagement_id = ? AND status = 'missing' ORDER BY id");
        $st->execute([$engId]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    private function prompt(string $name, string $year, string $due, array $items): string
    {
        $count = count($items);
        $list = '- ' . implode("\n- ", $items);
        return <<<TXT
You write a short, polite reminder email for a CPA firm. The client is still missing {$count} document(s) for their {$year} tax work.

Client name: {$name}
Due date: {$due}
Missing documents (for your information only):
{$list}

Rules:
- Call save_draft once with a subject, an intro and a closing.
- Do NOT write the document list. The system adds it between your intro and your closing.
- Simple, warm, plain words. Short. No pressure or threats.
- Mention the due date once.
- No links, no email addresses, no money amounts.
- Sign off as "Your CPA team".
- After save_draft succeeds, reply with one short sentence.
TXT;
    }

    /** Writes one draft for one engagement. */
    public function draft(int $engId, string $name, string $year, string $due): array
    {
        $items = $this->missingItems($engId);
        if (!$items) {
            return ['status' => 'skipped', 'summary' => 'Nothing missing.', 'steps' => [], 'input_tokens' => 0, 'output_tokens' => 0];
        }
        RunLog::checkDailyLimit($this->db);
        $t0 = microtime(true);
        $this->savedId = null;
        $messages = [['role' => 'user', 'content' => $this->prompt($name, $year, $due, $items)]];
        $steps = [];
        $summary = '';
        $inTok = 0;
        $outTok = 0;

        for ($turn = 1; $turn <= self::MAX_TURNS; $turn++) {
            $response = $this->client->messages->create(
                maxTokens: 1000,
                messages: $messages,
                model: $this->model,
                tools: $this->tools(),
            );
            $inTok += (int)($response->usage->inputTokens ?? 0);
            $outTok += (int)($response->usage->outputTokens ?? 0);

            if ($response->stopReason !== 'tool_use') {
                foreach ($response->content as $block) {
                    if ($block->type === 'text') {
                        $summary .= $block->text;
                    }
                }
                break;
            }

            $results = [];
            foreach ($response->content as $block) {
                if ($block->type !== 'tool_use') {
                    continue;
                }
                $input = (array)$block->input;
                [$text, $ok] = $this->runTool($block->name, $input, $engId, $items);
                $steps[] = ['tool' => $block->name, 'ok' => $ok, 'result' => $text];
                $results[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $block->id,
                    'content' => $text,
                    'is_error' => !$ok,
                ];
            }
            $messages[] = ['role' => 'assistant', 'content' => $response->content];
            $messages[] = ['role' => 'user', 'content' => $results];
        }

        $result = [
            'status' => $this->savedId ? 'saved' : 'no_draft',
            'summary' => trim($summary),
            'steps' => $steps,
            'input_tokens' => $inTok,
            'output_tokens' => $outTok,
        ];
        RunLog::save($this->db, 'draft', 'engagement', $engId, $result, (int)((microtime(true) - $t0) * 1000));
        return $result;
    }

    /** Returns [text, ok]. The rules live here, in code. */
    private function runTool(string $name, array $in, int $engId, array $items): array
    {
        if ($name !== 'save_draft') {
            return ['Unknown tool.', false];
        }
        if ($this->savedId !== null) {
            return ['Rejected: a draft is already saved.', false];
        }

        $subject = trim((string)($in['subject'] ?? ''));
        $intro = trim((string)($in['intro'] ?? ''));
        $closing = trim((string)($in['closing'] ?? ''));

        if ($subject === '' || mb_strlen($subject) > 120) {
            return ['Rejected: the subject must be 1 to 120 characters.', false];
        }
        if (mb_strlen($intro) < 10 || mb_strlen($intro) > 600) {
            return ['Rejected: the intro must be 10 to 600 characters.', false];
        }
        if (mb_strlen($closing) < 5 || mb_strlen($closing) > 400) {
            return ['Rejected: the closing must be 5 to 400 characters.', false];
        }
        $all = $subject . ' ' . $intro . ' ' . $closing;
        if (preg_match('~https?://|www\.|\.com\b~i', $all)) {
            return ['Rejected: no links or web addresses.', false];
        }
        if (preg_match('/\$\s?\d|\d\s?(usd|dollars)/i', $all)) {
            return ['Rejected: no money amounts.', false];
        }

        // The document list is built by code, never by the model.
        $body = $intro . "\n\n- " . implode("\n- ", $items) . "\n\n" . $closing;

        $ins = $this->db->prepare("INSERT INTO drafts (engagement_id, subject, body, status) VALUES (?, ?, ?, 'draft')");
        $ins->execute([$engId, $subject, $body]);
        $this->savedId = (int)$this->db->lastInsertId();
        return ['Draft saved for CPA approval.', true];
    }
}