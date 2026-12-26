<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/service.php';
requireLogin();
requirePermission('view_assets');
requireLocation();
$show   = in_array($_GET['show'] ?? '', ['repair', 'done'], true) ? $_GET['show'] : 'open';
$search = trim((string)($_GET['search'] ?? ''));
$locationId = getLocationId();
$ids    = $locationId ? [$locationId] : array_map('intval', array_column(getUserLocations(), 'id'));
$params = $ids ?: [0];
$where  = 'a.location_id IN (' . implode(',', array_fill(0, count($params), '?')) . ') AND i.status = ?';
$params[] = $show;
if ($search !== '') {
    $where .= ' AND (i.description LIKE ? OR i.supplier LIKE ? OR a.asset_number LIKE ? OR a.brand LIKE ? OR a.model LIKE ?)';
    array_push($params, ...array_fill(0, 5, "%$search%"));
}
$issues = query("SELECT i.*, a.asset_number, a.brand, a.model, a.room, u.full_name AS user_name FROM asset_issues i JOIN assets a ON a.id = i.asset_id
                 LEFT JOIN users u ON u.id = i.reported_by WHERE $where ORDER BY " . ($show === 'done' ? 'i.resolved_at DESC' : 'i.created_at') . ' LIMIT 1000', $params);
if (($_GET['export'] ?? '') === 'csv') {
    requirePermission('export_data');
    sendCsv('meldingen', ['Assetnummer', 'Merk en model', 'Ruimte', 'Gemeld op', 'Gemeld door', 'Melding', 'Status', 'Reparateur', 'Kosten', 'Wat is er gedaan', 'Opgelost op'],
        array_map(fn($i) => [$i['asset_number'], trim($i['brand'] . ' ' . $i['model']), $i['room'], formatDate($i['created_at']), $i['user_name'] ?: $i['reporter_name'], $i['description'],
            ISSUE_STATUSES[$i['status']], $i['supplier'], $i['cost'] !== null ? number_format((float)$i['cost'], 2, ',', '') : '', $i['work_notes'], formatDate($i['resolved_at'])], $issues));
}
$link = fn(string $s) => BASE_URL . '/modules/issues/?' . http_build_query(array_filter(['show' => $s, 'search' => $search]));
$pageTitle = 'Meldingen en reparaties';
include __DIR__ . '/../../templates/header.php';
?>
<div class="page-header">
    <h1>Meldingen en reparaties</h1>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <?php if (hasPermission('export_data')): ?><a href="<?= htmlspecialchars($link($show)) ?>&export=csv" class="btn btn-secondary">CSV</a><?php endif; ?>
        <a href="<?= BASE_URL ?>/modules/assets/" class="btn btn-secondary">← Naar assets</a>
    </div>
</div>
<?php if (!empty($_GET['success'])): ?><div class="alert alert-success"><?= htmlspecialchars((string)$_GET['success']) ?></div><?php endif; ?>
<div class="card"><div class="card-body">
    <form method="GET" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;">
        <?php foreach (ISSUE_STATUSES as $k => $label): ?><a href="<?= htmlspecialchars($link($k)) ?>" class="btn btn-sm <?= $show === $k ? 'btn-primary' : 'btn-secondary' ?>"><?= $label ?></a><?php endforeach; ?>
        <input type="hidden" name="show" value="<?= $show ?>">
        <input type="text" name="search" class="form-control" style="flex:1;min-width:160px;" value="<?= htmlspecialchars($search) ?>" placeholder="Zoek op apparaat of tekst" aria-label="Zoek op apparaat of tekst">
        <button type="submit" class="btn btn-secondary btn-sm">Zoeken</button>
    </form>
    <?php if (!$issues): ?>
    <p style="color:#6b7280;">Geen meldingen in deze lijst. Een defect meld je op de pagina van het apparaat, of door het label te scannen.</p>
    <?php else: ?>
    <table class="data-table">
        <thead><tr><th>Apparaat</th><th>Melding</th><th>Gemeld</th><th><?= $show === 'open' ? 'Ruimte' : 'Reparateur en kosten' ?></th></tr></thead>
        <tbody>
        <?php foreach ($issues as $i): ?>
        <tr>
            <td><a href="<?= BASE_URL ?>/modules/issues/issue.php?id=<?= (int)$i['id'] ?>"><strong><?= htmlspecialchars($i['asset_number']) ?></strong></a>
                <div style="color:#6b7280;font-size:0.8rem;"><?= htmlspecialchars(trim($i['brand'] . ' ' . $i['model'])) ?></div></td>
            <td style="max-width:420px;overflow-wrap:anywhere;"><?= htmlspecialchars(mb_strimwidth($i['description'], 0, 160, '…')) ?></td>
            <td><?= formatDate($i['created_at']) ?><div style="color:#6b7280;font-size:0.8rem;"><?= htmlspecialchars($i['user_name'] ?: ($i['reporter_name'] ?: 'onbekend')) ?></div></td>
            <td><?= $show === 'open' ? htmlspecialchars($i['room'] ?: '-') : htmlspecialchars($i['supplier'] ?: '-') . ($i['cost'] !== null ? '<div>€ ' . number_format((float)$i['cost'], 2, ',', '.') . '</div>' : '') ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div></div>
<?php include __DIR__ . '/../../templates/footer.php'; ?>
