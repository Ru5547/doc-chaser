<?php
declare(strict_types=1);

require_once __DIR__ . '/Schema.php';

final class ClientSetup
{
    /**
     * Adds a client, one engagement (tax year), the chosen services,
     * and the checklist built from those services. Shared documents are asked once.
     * Returns the new engagement id.
     */
    public static function create(PDO $db, string $name, string $email, int $year, string $due, array $serviceIds): int
    {
        $nameCol = Schema::pick($db, 'clients', ['name', 'client_name']);
        $itemCol = Schema::pick($db, 'service_items', ['item', 'name', 'title', 'label']);
        $svcCol = Schema::pick($db, 'service_items', ['service_id']);
        if (!$nameCol || !$itemCol || !$svcCol) {
            throw new RuntimeException('The service tables look different from what this page expects. Run "php show_schema.php" and send me the output.');
        }

        $status = (string)($db->query('SELECT status FROM engagements ORDER BY id LIMIT 1')->fetchColumn() ?: 'open');
        $serviceIds = array_values(array_unique(array_map('intval', $serviceIds)));
        $in = implode(',', $serviceIds);

        $db->beginTransaction();
        try {
            $db->prepare("INSERT INTO clients ({$nameCol}, email) VALUES (?, ?)")->execute([$name, $email]);
            $clientId = (int)$db->lastInsertId();

            $db->prepare('INSERT INTO engagements (client_id, tax_year, due_date, status) VALUES (?, ?, ?, ?)')
                ->execute([$clientId, $year, $due, $status]);
            $engId = (int)$db->lastInsertId();

            $link = $db->prepare('INSERT INTO engagement_services (engagement_id, service_id) VALUES (?, ?)');
            foreach ($serviceIds as $sid) {
                $link->execute([$engId, $sid]);
            }

            $items = $db->query(
                "SELECT {$itemCol} FROM service_items WHERE {$svcCol} IN ({$in}) GROUP BY {$itemCol} ORDER BY MIN(id)"
            )->fetchAll(PDO::FETCH_COLUMN);

            $add = $db->prepare("INSERT INTO checklist_items (engagement_id, item, status) VALUES (?, ?, 'missing')");
            foreach ($items as $it) {
                $add->execute([$engId, str_replace('{year}', (string)$year, (string)$it)]);
            }

            $db->commit();
            return $engId;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /** Deletes a client and everything saved for them (rows and files). */
    public static function delete(PDO $db, int $clientId): void
    {
        require_once __DIR__ . '/AttachmentStore.php';

        $engIds = array_map('intval', $db->query('SELECT id FROM engagements WHERE client_id = ' . (int)$clientId)->fetchAll(PDO::FETCH_COLUMN));
        $inboxIds = [];
        $runIds = [];
        $db->beginTransaction();
        try {
            foreach ($engIds as $eid) {
                $st = $db->prepare('SELECT id FROM inbox WHERE engagement_id = ?');
                $st->execute([$eid]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $iid) {
                    $inboxIds[] = (int)$iid;
                }
            }
            foreach ($inboxIds as $iid) {
                $db->prepare('DELETE FROM review_flags WHERE inbox_id = ?')->execute([$iid]);
                $db->prepare('DELETE FROM item_notes WHERE inbox_id = ?')->execute([$iid]);
                $db->prepare('DELETE FROM attachments WHERE inbox_id = ?')->execute([$iid]);
                $r = $db->prepare("SELECT id FROM agent_runs WHERE ref_type = 'inbox' AND ref_id = ?");
                $r->execute([$iid]);
                foreach ($r->fetchAll(PDO::FETCH_COLUMN) as $rid) {
                    $runIds[] = (int)$rid;
                }
            }
            foreach ($engIds as $eid) {
                $r = $db->prepare("SELECT id FROM agent_runs WHERE ref_type = 'engagement' AND ref_id = ?");
                $r->execute([$eid]);
                foreach ($r->fetchAll(PDO::FETCH_COLUMN) as $rid) {
                    $runIds[] = (int)$rid;
                }
            }
            foreach (array_unique($runIds) as $rid) {
                $db->prepare('DELETE FROM agent_steps WHERE run_id = ?')->execute([$rid]);
                $db->prepare('DELETE FROM agent_runs WHERE id = ?')->execute([$rid]);
            }
            $hasMsgEng = (bool)Schema::pick($db, 'messages', ['engagement_id']);
            foreach ($engIds as $eid) {
                $db->prepare('DELETE FROM item_notes WHERE item_id IN (SELECT id FROM checklist_items WHERE engagement_id = ?)')->execute([$eid]);
                $db->prepare('DELETE FROM inbox WHERE engagement_id = ?')->execute([$eid]);
                $db->prepare('DELETE FROM drafts WHERE engagement_id = ?')->execute([$eid]);
                $db->prepare('DELETE FROM checklist_items WHERE engagement_id = ?')->execute([$eid]);
                $db->prepare('DELETE FROM engagement_services WHERE engagement_id = ?')->execute([$eid]);
                if ($hasMsgEng) {
                    $db->prepare('DELETE FROM messages WHERE engagement_id = ?')->execute([$eid]);
                }
                $db->prepare('DELETE FROM engagements WHERE id = ?')->execute([$eid]);
            }
            $db->prepare('DELETE FROM clients WHERE id = ?')->execute([$clientId]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        // Files last, after the database is clean.
        foreach ($inboxIds as $iid) {
            AttachmentStore::deleteFor($iid);
        }
    }
}
