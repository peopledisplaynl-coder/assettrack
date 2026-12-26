<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/inventory.php';
requireLogin();
requirePermission('do_inventory');

$round = getInventoryRound((int)($_GET['id'] ?? 0));
if (!$round || !canViewLocation((int)$round['location_id'])) denyAccess('Deze ronde bestaat niet of hoort bij een locatie waar u geen toegang toe heeft.');
$id      = (int)$round['id'];
$mayEdit = canEditLocation((int)$round['location_id']);
$open    = $round['status'] === 'open';
$url     = BASE_URL . '/modules/inventory/round.php?id=' . $id;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$mayEdit) denyAccess('U heeft geen bewerkrechten voor deze locatie.');
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        header("Location: $url&error=" . urlencode('Ongeldige aanvraag, probeer het opnieuw.'));
        exit;
    }
    $action = $_POST['action'] ?? '';
    $itemId = (int)($_POST['item_id'] ?? 0);
    $done   = '';
    if ($action === 'found' && $open) {
        execute("UPDATE inventory_items SET found_at = NOW(), found_by = ?, found_room = ? WHERE id = ? AND round_id = ? AND found_at IS NULL",
            [getUserId(), $round['room'], $itemId, $id]);
        $done = 'Gemarkeerd als gevonden.';
    } elseif ($action === 'undo' && $open) {
        execute("DELETE FROM inventory_items WHERE id = ? AND round_id = ? AND expected = 0", [$itemId, $id]);
        execute("UPDATE inventory_items SET found_at = NULL, found_by = NULL, found_room = NULL WHERE id = ? AND round_id = ?", [$itemId, $id]);
        $done = 'Scan ongedaan gemaakt.';
    } elseif ($action === 'note') {
        execute("UPDATE inventory_items SET note = ? WHERE id = ? AND round_id = ?", [mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255) ?: null, $itemId, $id]);
        $done = 'Opmerking opgeslagen.';
    } elseif ($action === 'close' && $open) {
        execute("UPDATE inventory_rounds SET status = 'closed', closed_by = ?, closed_at = NOW() WHERE id = ?", [getUserId(), $id]);
        logAudit('CLOSE', 'inventory_rounds', $id, null, ['name' => $round['name']] + inventorySummary($id));
        $done = 'Ronde afgerond.';
    } elseif ($action === 'reopen' && !$open) {
        execute("UPDATE inventory_rounds SET status = 'open', closed_by = NULL, closed_at = NULL WHERE id = ?", [$id]);
        logAudit('REOPEN', 'inventory_rounds', $id, null, ['name' => $round['name']]);
        $done = 'Ronde heropend.';
    } elseif ($action === 'delete' && in_array(getRole(), ['admin', 'superadmin'], true)) {
        execute("DELETE FROM inventory_rounds WHERE id = ?", [$id]);
        logAudit('DELETE', 'inventory_rounds', $id, ['name' => $round['name']], null);
        header('Location: ' . BASE_URL . '/modules/inventory/?success=' . urlencode('Ronde verwijderd. De assets zelf zijn niet gewijzigd.'));
        exit;
    } elseif ($action === 'rooms') {
        requirePermission('edit_assets');
        $count  = 0;
        $chosen = array_map('intval', (array)($_POST['items'] ?? []));
        foreach (getInventoryItems($id) as $item) {
            if (!in_array((int)$item['id'], $chosen, true) || empty($item['asset_id']) || empty($item['found_room'])) continue;
            if ((int)$item['location_id'] !== (int)$round['location_id'] || $item['current_room'] === $item['found_room']) continue;
            updateAsset((int)$item['asset_id'], ['room' => $item['found_room']]);
            logAudit('UPDATE', 'assets', (int)$item['asset_id'], ['room' => $item['current_room']], ['room' => $item['found_room']]);
            $count++;
        }
        $done = "Ruimte van $count asset(s) bijgewerkt.";
    }
    header("Location: $url" . ($done ? '&success=' . urlencode($done) : ''));
    exit;
}

$summary = inventorySummary($id);
$groups  = ['missing' => [], 'room' => [], 'unexpected' => [], 'found' => []];
foreach (getInventoryItems($id) as $item) {
    if (!$item['expected'])               $groups['unexpected'][] = $item;
    elseif (!$item['found_at'])           $groups['missing'][]    = $item;
    elseif (inventoryRoomDiffers($item))  $groups['room'][]       = $item;
    else                                  $groups['found'][]      = $item;
}
$titles = [
    'missing'    => $open ? 'Nog niet gevonden' : 'Vermist',
    'room'       => 'Gevonden in een andere ruimte',
    'unexpected' => 'Onverwacht',
    'found'      => 'Gevonden',
];

if (($_GET['export'] ?? '') === 'csv') {
    requirePermission('export_data');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="inventarisatie_' . $id . '_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Resultaat', 'Assetnummer', 'Merk en model', 'Geregistreerde ruimte', 'Gevonden in', 'Gescand op', 'Gescand door', 'Opmerking'], ';', '"', '\\');
    foreach ($groups as $key => $items) {
        foreach ($items as $i) {
            fputcsv($out, [$titles[$key], $i['asset_number'], $i['description'], $i['expected_room'], $i['found_room'],
                $i['found_at'] ? formatDateTime($i['found_at']) : '', $i['found_name'], $i['note']], ';', '"', '\\');
        }
    }
    exit;
}

$csrf = '<input type="hidden" name="csrf_token" value="' . generateCsrfToken() . '">';
$button = fn(string $action, string $label, string $class = 'btn-secondary', string $confirm = '', int $item = 0) =>
    '<form method="POST" style="display:inline;margin:0;"' . ($confirm ? ' onsubmit="return confirm(\'' . $confirm . '\')"' : '') . '>' . $csrf
    . '<input type="hidden" name="action" value="' . $action . '">' . ($item ? '<input type="hidden" name="item_id" value="' . $item . '">' : '')
    . '<button type="submit" class="btn ' . ($item ? 'btn-sm ' : '') . $class . '">' . $label . '</button></form>';
$canFixRooms = $mayEdit && hasPermission('edit_assets');

$pageTitle = $round['name'];
include __DIR__ . '/../../templates/header.php';
?>
<style>
.inv-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.inv-note input { min-width: 130px; font-size: 0.8rem; padding: 5px 8px; }
@media (max-width: 480px) { .inv-tiles { grid-template-columns: 1fr 1fr !important; gap: 10px; } .inv-tiles .stat-card { padding: 12px; gap: 10px; } .inv-tiles .stat-icon { width: 36px; height: 36px; } }
@media print { .inv-actions, .inv-act, footer, .page-header .btn { display: none !important; } details > *:not(summary) { display: block; } }
</style>
<div class="page-header">
    <div>
        <h1><?= htmlspecialchars($round['name']) ?></h1>
        <p style="color:#6b7280;margin-top:4px;">
            <?= htmlspecialchars($round['location_name']) ?><?= $round['room'] ? ' · ' . htmlspecialchars($round['room']) : '' ?><?= $round['asset_type'] ? ' · ' . htmlspecialchars($round['asset_type']) : '' ?>
            · gestart <?= formatDateTime($round['started_at']) ?><?= $round['started_name'] ? ' door ' . htmlspecialchars($round['started_name']) : '' ?>
            <?php if (!$open): ?> · afgerond <?= formatDateTime($round['closed_at']) ?><?= $round['closed_name'] ? ' door ' . htmlspecialchars($round['closed_name']) : '' ?><?php endif; ?>
        </p>
    </div>
    <div class="inv-actions">
        <?php if ($open && $mayEdit): ?>
        <a href="<?= BASE_URL ?>/modules/inventory/scan.php?id=<?= $id ?>" class="btn btn-primary">📷 Verder scannen</a>
        <?= $button('close', 'Ronde afronden', 'btn-success', $summary['missing'] ? "Er zijn nog {$summary['missing']} assets niet gevonden. Toch afronden?" : 'Ronde afronden?') ?>
        <?php endif; ?>
        <?php if (hasPermission('export_data')): ?><a href="<?= $url ?>&export=csv" class="btn btn-secondary">CSV</a><?php endif; ?>
        <button type="button" class="btn btn-secondary" onclick="window.print()">Afdrukken</button>
        <a href="<?= BASE_URL ?>/modules/inventory/" class="btn btn-secondary">← Terug</a>
    </div>
</div>

<?php if (!empty($_GET['success'])): ?><div class="alert alert-success"><?= htmlspecialchars((string)$_GET['success']) ?></div><?php endif; ?>
<?php if (!empty($_GET['error'])): ?><div class="alert alert-danger"><?= htmlspecialchars((string)$_GET['error']) ?></div><?php endif; ?>

<div class="dashboard-grid inv-tiles" style="margin-bottom:20px;">
    <?php foreach ([['✅', $summary['found'] . ' / ' . $summary['expected'], 'Gevonden', ''], ['❓', $summary['missing'], $titles['missing'], $summary['missing'] && !$open ? 'danger' : ''],
                    ['🚪', count($groups['room']), 'Andere ruimte', $groups['room'] ? 'warning' : ''], ['⚠️', $summary['unexpected'], 'Onverwacht', $summary['unexpected'] ? 'warning' : '']] as [$icon, $n, $label, $class]): ?>
    <div class="stat-card <?= $class ?>"><div class="stat-icon"><?= $icon ?></div><div class="stat-content"><h3><?= $n ?></h3><p><?= $label ?></p></div></div>
    <?php endforeach; ?>
</div>

<?php foreach ($groups as $key => $items): if (!$items) continue;
    $fixable = $canFixRooms && $key !== 'missing' && $key !== 'found'
        ? array_filter($items, fn($i) => $i['asset_id'] && $i['found_room'] && (int)$i['location_id'] === (int)$round['location_id'] && $i['current_room'] !== $i['found_room']) : [];
    $fixIds = array_column($fixable, 'id'); ?>
<details class="card" style="margin-bottom:16px;" <?= $key !== 'found' ? 'open' : '' ?> id="groep-<?= $key ?>">
    <summary style="padding:16px 20px;cursor:pointer;font-weight:700;"><?= $titles[$key] ?> (<?= count($items) ?>)</summary>
    <div class="card-body" style="padding-top:0;overflow-x:auto;">
        <table class="data-table">
            <thead><tr>
                <?php if ($fixIds): ?><th class="inv-act"></th><?php endif; ?>
                <th>Asset</th><th>Geregistreerd in</th>
                <?php if ($key !== 'missing'): ?><th>Gevonden in</th><th>Gescand</th><?php else: ?><th>In gebruik bij</th><?php endif; ?>
                <th>Opmerking</th><?php if ($open && $mayEdit): ?><th class="inv-act"></th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($items as $i): $visible = $i['asset_id'] && canViewLocation((int)$i['location_id']); ?>
            <tr>
                <?php if ($fixIds): ?><td class="inv-act"><?php if (in_array($i['id'], $fixIds)): ?><input type="checkbox" form="rooms-<?= $key ?>" name="items[]" value="<?= (int)$i['id'] ?>" checked aria-label="Ruimte bijwerken voor <?= htmlspecialchars($i['asset_number']) ?>"><?php endif; ?></td><?php endif; ?>
                <td><?php if ($visible): ?><a href="<?= BASE_URL ?>/modules/assets/view.php?id=<?= (int)$i['asset_id'] ?>"><strong><?= htmlspecialchars($i['asset_number']) ?></strong></a><?php else: ?><strong><?= htmlspecialchars($i['asset_number']) ?></strong><?php endif; ?>
                    <div style="color:#6b7280;font-size:0.8rem;"><?= htmlspecialchars((string)$i['description']) ?><?= $key === 'unexpected' ? ' · ' . inventoryUnexpectedReason($i, $round) : '' ?></div></td>
                <td><?= htmlspecialchars($i['expected_room'] ?: '-') ?></td>
                <?php if ($key !== 'missing'): ?>
                <td><?= htmlspecialchars($i['found_room'] ?: '-') ?></td>
                <td style="font-size:0.8rem;"><?= formatDateTime($i['found_at']) ?><br><?= htmlspecialchars((string)$i['found_name']) ?></td>
                <?php else: ?>
                <td><?= htmlspecialchars((string)($i['assigned_to'] ?: '-')) ?></td>
                <?php endif; ?>
                <td><?php if ($mayEdit): ?>
                    <form method="POST" class="inv-note" style="margin:0;"><?= $csrf ?><input type="hidden" name="action" value="note"><input type="hidden" name="item_id" value="<?= (int)$i['id'] ?>">
                        <input type="text" name="note" class="form-control" maxlength="255" value="<?= htmlspecialchars((string)$i['note']) ?>" onchange="this.form.submit()" aria-label="Opmerking bij <?= htmlspecialchars($i['asset_number']) ?>"></form>
                    <?php else: ?><?= htmlspecialchars((string)$i['note']) ?><?php endif; ?></td>
                <?php if ($open && $mayEdit): ?><td class="inv-act"><?= $key === 'missing' ? $button('found', '✓ Gevonden', 'btn-secondary', '', (int)$i['id']) : $button('undo', 'Ongedaan', 'btn-secondary', '', (int)$i['id']) ?></td><?php endif; ?>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($fixIds): ?>
        <form method="POST" id="rooms-<?= $key ?>" class="inv-act" style="margin-top:12px;" onsubmit="return confirm('Bij de aangevinkte assets de ruimte wijzigen in de ruimte waar ze gevonden zijn?')">
            <?= $csrf ?><input type="hidden" name="action" value="rooms">
            <button type="submit" class="btn btn-primary">Ruimte bijwerken van aangevinkte assets</button>
        </form>
        <?php endif; ?>
    </div>
</details>
<?php endforeach; ?>

<?php if ($mayEdit): ?>
<div class="inv-actions">
    <?php if (!$open) echo $button('reopen', 'Ronde heropenen'); ?>
    <?php if (in_array(getRole(), ['admin', 'superadmin'], true)) echo $button('delete', 'Ronde verwijderen', 'btn-danger', 'Deze ronde met alle scans verwijderen? De assets zelf blijven staan.'); ?>
</div>
<?php endif; ?>
<?php include __DIR__ . '/../../templates/footer.php'; ?>
