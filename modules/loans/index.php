<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/service.php';
requireLogin();
requirePermission('manage_loans');
requireLocation();

// Quick entry: type or scan a number -> lend, or take back when it is out.
if (isset($_GET['code'])) {
    require_once __DIR__ . '/../../includes/inventory.php';
    [$id, $number] = parseAssetCode((string)$_GET['code']);
    $asset = $id ? getAssetById($id) : ($number !== '' ? queryOne("SELECT * FROM assets WHERE asset_number = ?", [$number]) : null);
    if ($asset && canEditAsset($asset)) {
        $loan = getActiveLoan((int)$asset['id']);
        header('Location: ' . BASE_URL . '/modules/loans/' . ($loan ? 'return.php?id=' . $loan['id'] : 'loan.php?asset=' . $asset['id']));
        exit;
    }
    $error = $asset ? 'U heeft geen bewerkrechten voor de locatie van dit apparaat.' : 'Geen apparaat gevonden bij dit nummer.';
}

$show   = in_array($_GET['show'] ?? '', ['late', 'history'], true) ? $_GET['show'] : 'active';
$search = trim((string)($_GET['search'] ?? ''));
$locationId = getLocationId();
$ids    = $locationId ? [$locationId] : array_map('intval', array_column(getUserLocations(), 'id'));
$marks  = implode(',', array_fill(0, max(1, count($ids)), '?'));
$where  = "a.location_id IN ($marks) AND " . ['active' => 'l.returned_at IS NULL', 'late' => 'l.returned_at IS NULL AND l.due_date < CURDATE()', 'history' => 'l.returned_at IS NOT NULL'][$show];
$params = $ids ?: [0];
if ($search !== '') {
    $where .= ' AND (l.borrower LIKE ? OR a.asset_number LIKE ? OR a.brand LIKE ? OR a.model LIKE ?)';
    array_push($params, ...array_fill(0, 4, "%$search%"));
}
$loans = query("SELECT l.*, a.asset_number, a.brand, a.model, u.full_name AS loaned_name FROM asset_loans l JOIN assets a ON a.id = l.asset_id
                LEFT JOIN users u ON u.id = l.loaned_by WHERE $where
                ORDER BY " . ($show === 'history' ? 'l.returned_at DESC' : 'l.due_date IS NULL, l.due_date, l.loaned_at') . ' LIMIT 1000', $params);
if (($_GET['export'] ?? '') === 'csv') {
    requirePermission('export_data');
    sendCsv('uitleen', ['Assetnummer', 'Merk en model', 'Uitgeleend aan', 'Uitgeleend op', 'Terug op', 'Ingeleverd', 'Opmerking', 'Opmerking bij inname'],
        array_map(fn($l) => [$l['asset_number'], trim($l['brand'] . ' ' . $l['model']), $l['borrower'], formatDate($l['loaned_at']), formatDate($l['due_date']), formatDate($l['returned_at']), $l['note'], $l['return_note']], $loans));
}
$canEditHere = canEditLocation($locationId);
$link = fn(string $s) => BASE_URL . '/modules/loans/?' . http_build_query(array_filter(['show' => $s, 'search' => $search]));
$pageTitle = 'Uitleen';
include __DIR__ . '/../../templates/header.php';
?>
<div class="page-header">
    <h1>Uitleen</h1>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <?php if (hasPermission('export_data')): ?><a href="<?= htmlspecialchars($link($show)) ?>&export=csv" class="btn btn-secondary">CSV</a><?php endif; ?>
        <a href="<?= BASE_URL ?>/modules/assets/" class="btn btn-secondary">← Naar assets</a>
    </div>
</div>
<?php if (!empty($_GET['success'])): ?><div class="alert alert-success"><?= htmlspecialchars((string)$_GET['success']) ?></div><?php endif; ?>
<?php if (!empty($error)): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<?php if ($canEditHere): ?>
<form method="GET" class="card" style="margin-bottom:16px;"><div class="card-body" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
    <div style="flex:1;min-width:200px;"><label for="loanCode">Uitlenen of innemen</label>
        <input type="text" name="code" id="loanCode" class="form-control" required autocomplete="off" autofocus placeholder="Assetnummer, of scan het label met een handscanner"></div>
    <button type="submit" class="btn btn-primary">Verder</button>
</div></form>
<?php endif; ?>

<div class="card"><div class="card-body">
    <form method="GET" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;">
        <?php foreach (['active' => 'Uitgeleend', 'late' => 'Te laat', 'history' => 'Ingeleverd'] as $k => $label): ?>
        <a href="<?= htmlspecialchars($link($k)) ?>" class="btn btn-sm <?= $show === $k ? 'btn-primary' : 'btn-secondary' ?>"><?= $label ?></a>
        <?php endforeach; ?>
        <input type="hidden" name="show" value="<?= $show ?>">
        <input type="text" name="search" class="form-control" style="flex:1;min-width:160px;" value="<?= htmlspecialchars($search) ?>" placeholder="Zoek op naam of apparaat" aria-label="Zoek op naam of apparaat">
        <button type="submit" class="btn btn-secondary btn-sm">Zoeken</button>
    </form>
    <?php if (!$loans): ?>
    <p style="color:#6b7280;"><?= ['active' => 'Er is niets uitgeleend.', 'late' => 'Er is niets te laat.', 'history' => 'Er is nog niets ingeleverd.'][$show] ?></p>
    <?php else: ?>
    <table class="data-table">
        <thead><tr><th>Apparaat</th><th>Aan</th><th>Sinds</th><th><?= $show === 'history' ? 'Ingeleverd' : 'Terug op' ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($loans as $l): ?>
        <tr>
            <td><a href="<?= BASE_URL ?>/modules/assets/view.php?id=<?= (int)$l['asset_id'] ?>"><strong><?= htmlspecialchars($l['asset_number']) ?></strong></a>
                <div style="color:#6b7280;font-size:0.8rem;"><?= htmlspecialchars(trim($l['brand'] . ' ' . $l['model'])) ?></div></td>
            <td><?= htmlspecialchars($l['borrower']) ?></td>
            <td style="white-space:nowrap;"><?= formatDate($l['loaned_at']) ?></td>
            <td><?php if ($show === 'history'): ?><?= formatDate($l['returned_at']) ?><?php if ($l['return_note']): ?><div style="color:#6b7280;font-size:0.8rem;"><?= htmlspecialchars($l['return_note']) ?></div><?php endif; ?>
                <?php else: ?><?= $l['due_date'] ? formatDate($l['due_date']) : 'geen datum' ?> <?php if (loanIsLate($l)): ?><span class="badge badge-danger">Te laat</span><?php endif; ?><?php endif; ?></td>
            <td style="white-space:nowrap;"><?php if ($show !== 'history'): ?>
                <?php if ($canEditHere): ?><a href="<?= BASE_URL ?>/modules/loans/return.php?id=<?= (int)$l['id'] ?>" class="btn btn-sm btn-primary">Innemen</a><?php endif; ?>
                <a href="<?= BASE_URL ?>/modules/loans/receipt.php?id=<?= (int)$l['id'] ?>" class="btn btn-sm btn-secondary">Formulier</a><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div></div>
<?php include __DIR__ . '/../../templates/footer.php'; ?>
