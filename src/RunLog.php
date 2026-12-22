<?php
declare(strict_types=1);

final class RunLog
{
    public const DAILY_LIMIT = 200;

    /** Stops the agent if too many runs happened today. */
    public static function checkDailyLimit(PDO $db): void
    {
        $count = (int)$db->query("SELECT COUNT(*) FROM agent_runs WHERE date(created_at) = date('now')")->fetchColumn();
        if ($count >= self::DAILY_LIMIT) {
            throw new RuntimeException('Daily limit of ' . self::DAILY_LIMIT . ' agent runs reached. Try again tomorrow.');
        }
    }

    public static function runsToday(PDO $db): int
    {
        return (int)$db->query("SELECT COUNT(*) FROM agent_runs WHERE date(created_at) = date('now')")->fetchColumn();
    }

    /** Saves one run and its steps. A logging problem must never undo work already done. */
    public static function save(PDO $db, string $agent, string $refType, int $refId, array $r, int $ms): void
    {
        try {
            $db->beginTransaction();
            $ins = $db->prepare('INSERT INTO agent_runs (agent, ref_type, ref_id, status, summary, input_tokens, output_tokens, duration_ms) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $ins->execute([
                $agent, $refType, $refId,
                (string)($r['status'] ?? ''),
                mb_substr((string)($r['summary'] ?? ''), 0, 1000),
                (int)($r['input_tokens'] ?? 0),
                (int)($r['output_tokens'] ?? 0),
                $ms,
            ]);
            $runId = (int)$db->lastInsertId();

            $st = $db->prepare('INSERT INTO agent_steps (run_id, step_no, tool, input, ok, result) VALUES (?, ?, ?, ?, ?, ?)');
            foreach (($r['steps'] ?? []) as $i => $s) {
                $st->execute([
                    $runId, $i + 1, (string)$s['tool'],
                    isset($s['input']) ? mb_substr((string)$s['input'], 0, 1000) : null,
                    $s['ok'] ? 1 : 0,
                    mb_substr((string)$s['result'], 0, 2000),
                ]);
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('RunLog failed: ' . $e->getMessage());
        }
    }
}