<?php
declare(strict_types=1);

/**
 * Riwayat isi pesan grup untuk fitur "Gunakan Lagi".
 *
 * Disimpan di tabel khusus (MEDIUMTEXT) -- bukan di log_wa -- supaya pesan panjang
 * tersimpan utuh. log_wa hanya catatan log umum dan kolomnya tidak dirancang untuk
 * menampung isi pesan panjang.
 */

function crmGroupMessageHistoryEnsure(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = (bool)$conn->query("CREATE TABLE IF NOT EXISTS crm_group_message_history (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        message_hash CHAR(32) NOT NULL,
        message MEDIUMTEXT NOT NULL,
        group_id VARCHAR(100) NULL,
        group_name VARCHAR(150) NULL,
        status VARCHAR(30) NOT NULL DEFAULT '',
        sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_cgmh_hash (message_hash, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    return $ready;
}

function crmGroupMessageHistoryRecord(mysqli $conn, string $message, string $groupId, string $groupName, string $status): void
{
    $message = trim($message);
    if ($message === '' || !crmGroupMessageHistoryEnsure($conn)) {
        return;
    }
    $hash = md5($message);
    $stmt = $conn->prepare("INSERT INTO crm_group_message_history (message_hash, message, group_id, group_name, status) VALUES (?, ?, ?, ?, ?)");
    if ($stmt) {
        $stmt->bind_param('sssss', $hash, $message, $groupId, $groupName, $status);
        $stmt->execute();
        $stmt->close();
    }
}

/**
 * @return array<int, array{sent_content: string, latest_id: int, latest_at: string, usage_count: int}>
 */
function crmGroupMessageHistoryList(mysqli $conn, int $limit = 12): array
{
    $items = [];
    $seen = [];

    if (crmGroupMessageHistoryEnsure($conn)) {
        $res = $conn->query("
            SELECT h.id, h.message, h.sent_at, x.usage_count
            FROM crm_group_message_history h
            JOIN (
                SELECT MAX(id) AS max_id, COUNT(*) AS usage_count
                FROM crm_group_message_history
                GROUP BY message_hash
                ORDER BY max_id DESC
                LIMIT " . (int)$limit . "
            ) x ON x.max_id = h.id
            ORDER BY h.id DESC
        ");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $text = (string)$row['message'];
                $seen[md5($text)] = true;
                $items[] = [
                    'sent_content' => $text,
                    'latest_id' => (int)$row['id'],
                    'latest_at' => (string)$row['sent_at'],
                    'usage_count' => (int)$row['usage_count'],
                ];
            }
        }
    }

    // Pelengkap: riwayat lama yang hanya ada di log_wa (sebelum tabel ini dibuat).
    if (count($items) < $limit) {
        $res = $conn->query("
            SELECT id, created_at,
                   SUBSTRING(message, LOCATE(' :: ', message) + 4) AS sent_content
            FROM log_wa
            WHERE message LIKE '%[GRUP]%' AND message LIKE '% :: %'
            ORDER BY id DESC
            LIMIT 2000
        ");
        if ($res) {
            $legacy = [];
            while ($row = $res->fetch_assoc()) {
                $text = trim((string)$row['sent_content']);
                if ($text === '') continue;
                $hash = md5($text);
                if (isset($seen[$hash])) continue;
                if (isset($legacy[$hash])) {
                    $legacy[$hash]['usage_count']++;
                    continue;
                }
                $legacy[$hash] = [
                    'sent_content' => $text,
                    'latest_id' => 0,
                    'latest_at' => (string)$row['created_at'],
                    'usage_count' => 1,
                ];
            }
            foreach ($legacy as $item) {
                if (count($items) >= $limit) break;
                $items[] = $item;
            }
        }
    }

    return $items;
}

function crmGroupMessageHistoryClear(mysqli $conn): void
{
    if (crmGroupMessageHistoryEnsure($conn)) {
        $conn->query("DELETE FROM crm_group_message_history");
    }
}
