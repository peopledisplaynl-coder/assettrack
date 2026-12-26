<?php
/**
 * "Scannen en labelen" (modules/labels/stick.php): find a device by the barcode of the
 * manufacturer, put it in the right room and print our own label.
 */
require_once __DIR__ . '/inventory.php';

/** Shortest piece of a serial number that may match on its own. */
const SERIAL_MIN_PART = 4;

/**
 * Assets that belong to a scanned or typed code.
 * 1. our own label, asset number or the exact serial number (any location, so that a device that
 *    moved is recognised); 2. manufacturer codes with more in them, like "1S20XX0001MZPF12345" or
 *    "S5CD1234567"; 3. a typed part of a serial number. 2 and 3 only look where the user may look.
 * @return array<int, array>
 */
function findAssetsByScan(string $code): array {
    $code = trim(mb_substr($code, 0, 500));
    if ($code === '') return [];
    $base = "SELECT a.*, l.name AS location_name FROM assets a LEFT JOIN locations l ON l.id = a.location_id WHERE ";

    // An "id" only means something in our own link; manufacturers use the same word in theirs.
    if (preg_match('~^https?://~i', $code) && str_contains($code, 'scan.php')) {
        [$id, $number] = parseAssetCode($code);
        return $id > 0 ? query($base . 'a.id = ?', [$id]) : query($base . 'a.asset_number = ?', [$number]);
    }
    $exact = query($base . 'a.serial_number = ? OR a.asset_number = ? ORDER BY a.asset_number LIMIT 6', [$code, $code]);
    if ($exact) return $exact;

    $locations = array_map(fn($l) => (int)$l['id'], getUserLocations());
    if (!$locations) return [];
    $marks = implode(',', array_fill(0, count($locations), '?'));
    $plain = preg_replace('/\s+/', '', $code);
    $found = query($base . "a.location_id IN ($marks) AND CHAR_LENGTH(a.serial_number) >= 6 AND LOCATE(a.serial_number, ?) > 0
                            ORDER BY CHAR_LENGTH(a.serial_number) DESC LIMIT 6", array_merge($locations, [$plain]));
    if ($found) return $found;
    if (mb_strlen($plain) < SERIAL_MIN_PART) return [];
    return query($base . "a.location_id IN ($marks) AND LOCATE(?, a.serial_number) > 0 ORDER BY a.serial_number LIMIT 6",
        array_merge($locations, [$plain]));
}

/** What the page may show about an asset; nothing but the number when it is at a location without access. */
function stickCard(array $asset, int $locationId): array {
    if (!canViewAsset($asset)) {
        return ['id' => 0, 'number' => $asset['asset_number'], 'blocked' => 'Dit apparaat hoort bij een locatie waar u geen toegang toe heeft.'];
    }
    $moved = (int)$asset['location_id'] !== $locationId;
    return [
        'id' => (int)$asset['id'], 'number' => $asset['asset_number'], 'name' => trim($asset['brand'] . ' ' . $asset['model']),
        'type' => (string)$asset['type'], 'serial' => (string)$asset['serial_number'], 'room' => (string)$asset['room'],
        'status' => $asset['status'], 'location' => (string)$asset['location_name'], 'moved' => $moved,
        'blocked' => canEditAsset($asset) ? '' : 'U mag dit apparaat bekijken, maar niet wijzigen.',
    ];
}

/** The newest open stocktaking round that this device could be part of. */
function openRoundFor(int $locationId, ?string $room, ?string $type): ?array {
    return queryOne("SELECT * FROM inventory_rounds WHERE location_id = ? AND status = 'open' AND (room IS NULL OR room = ?)
                     AND (asset_type IS NULL OR asset_type = ?) ORDER BY id DESC LIMIT 1", [$locationId, $room, $type]);
}

/**
 * Puts the asset at this location and in this room ('' = leave the room as it is), and counts it in
 * an open stocktaking round. The caller has checked the rights.
 * @return string what was done, for on screen
 */
function stickAsset(array $asset, int $locationId, string $room): string {
    $changes = [];
    if ((int)$asset['location_id'] !== $locationId) $changes = ['location_id' => $locationId, 'room' => $room !== '' ? $room : null];
    elseif ($room !== '' && $room !== (string)$asset['room']) $changes = ['room' => $room];
    if ($changes) {
        updateAsset((int)$asset['id'], $changes);
        logAudit('UPDATE', 'assets', (int)$asset['id'], array_intersect_key($asset, $changes), $changes);
    }
    $done = $asset['asset_number'];
    if (isset($changes['location_id'])) $done .= ' verplaatst naar deze locatie';
    if (!empty($changes['room']))       $done .= (isset($changes['location_id']) ? ', ' : ' staat nu ') . "in $room";
    if (!$changes)                      $done .= $room !== '' ? " staat in $room" : ' blijft in ' . ($asset['room'] ?: 'geen ruimte');

    if (hasPermission('do_inventory')) {
        $now   = getAssetById((int)$asset['id']);
        $round = openRoundFor($locationId, $now['room'], $now['type']);
        if ($round) {
            recordInventoryScan($round, $now['asset_number'], $room);
            $done .= '. Geteld in ' . $round['name'];
        }
    }
    return $done . '.';
}
