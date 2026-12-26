<?php
/**
 * Stocktaking ("inventarisatieronde"). Starting a round stores which assets should be
 * there; every scan marks one as found. Results per item:
 *   expected + found = gevonden | expected, not found = nog niet gevonden (open) / vermist (closed)
 *   not expected + found = onverwacht (other room, other location, disposed)
 * A round never changes an asset by itself.
 */

/** Id and/or number from a scanned label: a scan.php link (any domain) or a bare number. */
function parseAssetCode(string $code): array {
    $code = trim($code);
    if (preg_match('~^https?://~i', $code)) {
        parse_str((string)parse_url($code, PHP_URL_QUERY), $q);
        return [is_string($q['id'] ?? null) ? (int)$q['id'] : 0, is_string($q['asset'] ?? null) ? trim($q['asset']) : ''];
    }
    return [0, $code];
}

function getInventoryRound(int $id): ?array {
    return queryOne("SELECT r.*, l.name AS location_name, s.full_name AS started_name, c.full_name AS closed_name
                     FROM inventory_rounds r JOIN locations l ON l.id = r.location_id
                     LEFT JOIN users s ON s.id = r.started_by LEFT JOIN users c ON c.id = r.closed_by
                     WHERE r.id = ?", [$id]);
}

/** @return int round id, or 0 when there is nothing to count */
function createInventoryRound(string $name, int $locationId, ?string $room, ?string $type): int {
    $where  = "location_id = ? AND status <> 'Afgevoerd'";
    $params = [$locationId];
    if ($room !== null) { $where .= ' AND room = ?'; $params[] = $room; }
    if ($type !== null) { $where .= ' AND type = ?'; $params[] = $type; }
    if (!(int)queryOne("SELECT COUNT(*) AS n FROM assets WHERE $where", $params)['n']) return 0;

    getDB()->beginTransaction();
    execute("INSERT INTO inventory_rounds (name, location_id, room, asset_type, started_by, started_at) VALUES (?, ?, ?, ?, ?, NOW())",
        [$name, $locationId, $room, $type, getUserId()]);
    $id = (int)lastInsertId();
    execute("INSERT INTO inventory_items (round_id, asset_id, asset_number, description, expected_room, expected)
             SELECT ?, id, asset_number, TRIM(CONCAT_WS(' ', brand, model)), room, 1 FROM assets WHERE $where",
        array_merge([$id], $params));
    getDB()->commit();
    logAudit('INSERT', 'inventory_rounds', $id, null, ['name' => $name]);
    return $id;
}

/** Counts for one round. */
function inventorySummary(int $roundId): array {
    $row = queryOne("SELECT SUM(expected = 1) AS expected, SUM(expected = 1 AND found_at IS NOT NULL) AS found,
                            SUM(expected = 1 AND found_at IS NULL) AS missing, SUM(expected = 0) AS unexpected
                     FROM inventory_items WHERE round_id = ?", [$roundId]);
    return array_map('intval', $row);
}

/** Is this item found in another room than registered? */
function inventoryRoomDiffers(array $item): bool {
    return !empty($item['found_at']) && !empty($item['found_room']) && $item['found_room'] !== (string)$item['expected_room'];
}

/**
 * Handles one scan. $room is the room the user says he is in ('' = not kept).
 * @return array{ok: bool, kind: string, message: string, item?: int}
 */
function recordInventoryScan(array $round, string $code, string $room): array {
    [$id, $number] = parseAssetCode($code);
    $asset = $id > 0 ? getAssetById($id) : null;
    if (!$asset && $number !== '') $asset = queryOne("SELECT * FROM assets WHERE asset_number = ?", [$number]);
    if (!$asset) {
        $shown = $number !== '' ? $number : ($id > 0 ? "nummer $id" : 'deze code');
        return ['ok' => false, 'kind' => 'unknown', 'message' => "Geen asset gevonden bij $shown."];
    }

    $foundRoom = $room !== '' ? mb_substr($room, 0, 100) : $round['room'];
    $item = queryOne("SELECT * FROM inventory_items WHERE round_id = ? AND asset_id = ?", [$round['id'], $asset['id']]);
    $visible = canViewAsset($asset);
    $label   = $asset['asset_number'] . ($visible ? ' — ' . trim($asset['brand'] . ' ' . $asset['model']) : '');

    if ($item && $item['found_at']) {
        if ($foundRoom && $foundRoom !== $item['found_room']) {
            execute("UPDATE inventory_items SET found_room = ? WHERE id = ?", [$foundRoom, $item['id']]);
        }
        return ['ok' => true, 'kind' => 'again', 'message' => "$label was al gescand.", 'item' => (int)$item['id']];
    }
    if ($item) {
        execute("UPDATE inventory_items SET found_at = NOW(), found_by = ?, found_room = ? WHERE id = ?", [getUserId(), $foundRoom, $item['id']]);
        $item = queryOne("SELECT * FROM inventory_items WHERE id = ?", [$item['id']]);
        $message = "$label gevonden.";
        if (inventoryRoomDiffers($item)) $message .= ' Staat geregistreerd in ' . ($item['expected_room'] ?: 'geen ruimte') . '.';
        return ['ok' => true, 'kind' => inventoryRoomDiffers($item) ? 'room' : 'found', 'message' => $message, 'item' => (int)$item['id']];
    }

    // Not on the list. Two scanners at the same moment: the unique key keeps one row.
    execute("INSERT IGNORE INTO inventory_items (round_id, asset_id, asset_number, description, expected_room, expected, found_at, found_by, found_room)
             VALUES (?, ?, ?, ?, ?, 0, NOW(), ?, ?)",
        [$round['id'], $asset['id'], $asset['asset_number'], $visible ? trim($asset['brand'] . ' ' . $asset['model']) : null,
         $visible ? $asset['room'] : null, getUserId(), $foundRoom]);
    if ((int)$asset['location_id'] !== (int)$round['location_id']) {
        $why = 'hoort bij een andere locatie';
    } elseif ($asset['status'] === 'Afgevoerd') {
        $why = 'staat als afgevoerd geregistreerd';
    } elseif ($round['room'] !== null && $asset['room'] !== $round['room']) {
        $why = 'hoort in ' . ($asset['room'] ?: 'geen ruimte');
    } else {
        $why = 'stond niet op de lijst van deze ronde';
    }
    return ['ok' => true, 'kind' => 'unexpected', 'message' => "$label $why."];
}

/** Why an unexpected item was not on the list, based on the asset as it is now. */
function inventoryUnexpectedReason(array $item, array $round): string {
    if (empty($item['asset_id'])) return 'Asset is verwijderd';
    if ((int)$item['location_id'] !== (int)$round['location_id']) return 'Andere locatie';
    if ($item['status'] === 'Afgevoerd') return 'Staat als afgevoerd';
    if ($round['room'] === null && $round['asset_type'] === null) return 'Na de start toegevoegd of verplaatst';
    return 'Andere ruimte of soort';
}

/** Items of a round with the current state of the asset. */
function getInventoryItems(int $roundId): array {
    return query("SELECT i.*, a.location_id, a.status, a.room AS current_room, a.assigned_to, u.full_name AS found_name
                  FROM inventory_items i LEFT JOIN assets a ON a.id = i.asset_id LEFT JOIN users u ON u.id = i.found_by
                  WHERE i.round_id = ? ORDER BY i.expected_room, i.asset_number", [$roundId]);
}

/** Last time this asset was scanned in a round, or null. */
function lastInventorySighting(int $assetId): ?array {
    return queryOne("SELECT i.found_at, i.found_room, r.name FROM inventory_items i JOIN inventory_rounds r ON r.id = i.round_id
                     WHERE i.asset_id = ? AND i.found_at IS NOT NULL ORDER BY i.found_at DESC LIMIT 1", [$assetId]);
}
