<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/inventory.php';
requireLogin();
requirePermission('do_inventory');
requireLocation();

$locations = getUserLocations();
$editable  = array_values(array_filter($locations, fn($l) => canEditLocation((int)$l['id'])));
$errors    = [];
$form      = ['name' => '', 'location_id' => getLocationId(), 'room' => '', 'asset_type' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form = array_map(fn($k) => trim((string)($_POST[$k] ?? '')), array_combine(array_keys($form), array_keys($form)));
    $locationId = (int)$form['location_id'];
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Ongeldige CSRF token.';
    } elseif (!in_array($locationId, array_map('intval', array_column($editable, 'id')), true)) {
        $errors[] = 'U heeft geen bewerkrechten voor deze locatie.';
    } else {
        $name = mb_substr($form['name'] !== '' ? $form['name'] : 'Inventarisatie ' . date('d-m-Y') . ($form['room'] !== '' ? ' — ' . $form['room'] : ''), 0, 255);
        $id = createInventoryRound($name, $locationId, $form['room'] !== '' ? $form['room'] : null, $form['asset_type'] !== '' ? $form['asset_type'] : null);
        if ($id) {
            header('Location: ' . BASE_URL . '/modules/inventory/scan.php?id=' . $id);
            exit;
        }
        $errors[] = 'Bij deze keuze horen geen assets. Kies een andere ruimte of soort.';
    }
}

$ids    = array_map('intval', array_column($locations, 'id'));
$marks  = implode(',', array_fill(0, max(1, count($ids)), '?'));
$rounds = $ids ? query("SELECT r.*, l.name AS location_name FROM inventory_rounds r JOIN locations l ON l.id = r.location_id
                        WHERE r.location_id IN ($marks) ORDER BY r.status = 'open' DESC, r.started_at DESC LIMIT 100", $ids) : [];
$roomsByLocation = [];
foreach ($editable as $l) $roomsByLocation[(int)$l['id']] = getRoomNamesInUse([(int)$l['id']]);

$pageTitle = 'Inventarisatie';
include __DIR__ . '/../../templates/header.php';
?>
<div class="page-header">
    <h1>Inventarisatie</h1>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <?php if (hasPermission('print_labels') && hasPermission('edit_assets')): ?>
        <a href="<?= BASE_URL ?>/modules/labels/stick.php" class="btn btn-secondary">🏷️ Scannen en labelen</a>
        <?php endif; ?>
        <a href="<?= BASE_URL ?>/modules/assets/" class="btn btn-secondary">← Naar assets</a>
    </div>
</div>

<?php if (!empty($_GET['success'])): ?><div class="alert alert-success"><?= htmlspecialchars((string)$_GET['success']) ?></div><?php endif; ?>
<?php foreach ($errors as $e): ?><div class="alert alert-danger"><?= htmlspecialchars($e) ?></div><?php endforeach; ?>

<div class="layout-side" style="--side:340px;">
    <div class="card">
        <div class="card-body">
            <h3 style="margin-top:0;">Rondes</h3>
            <?php if (!$rounds): ?>
            <p style="color:#6b7280;">Er is nog geen inventarisatie gedaan. Start een ronde, loop langs de lokalen en scan de labels.
                Daarna zie je wat er gevonden is, wat ontbreekt en wat op een andere plek staat.</p>
            <?php else: ?>
            <table class="data-table">
                <thead><tr><th>Ronde</th><th>Locatie</th><th>Gevonden</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($rounds as $r): $s = inventorySummary((int)$r['id']); ?>
                <tr>
                    <td><a href="<?= BASE_URL ?>/modules/inventory/round.php?id=<?= (int)$r['id'] ?>"><strong><?= htmlspecialchars($r['name']) ?></strong></a>
                        <div style="color:#6b7280;font-size:0.8rem;"><?= formatDateTime($r['started_at']) ?><?= $r['room'] ? ' · ' . htmlspecialchars($r['room']) : '' ?><?= $r['asset_type'] ? ' · ' . htmlspecialchars($r['asset_type']) : '' ?></div></td>
                    <td><?= htmlspecialchars($r['location_name']) ?></td>
                    <td><?= $s['found'] ?> van <?= $s['expected'] ?></td>
                    <td><span class="badge <?= $r['status'] === 'open' ? 'badge-warning' : 'badge-success' ?>"><?= $r['status'] === 'open' ? 'Bezig' : 'Afgerond' ?></span></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <h3 style="margin-top:0;">Nieuwe ronde</h3>
            <?php if (!$editable): ?>
            <p style="color:#6b7280;">U kunt de rondes bekijken. Voor een nieuwe ronde zijn bewerkrechten op een locatie nodig.</p>
            <?php else: ?>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
                <div class="form-group">
                    <label for="invLocation">Locatie</label>
                    <select name="location_id" id="invLocation" class="form-control">
                        <?php foreach ($editable as $l): ?>
                        <option value="<?= (int)$l['id'] ?>" <?= (int)$form['location_id'] === (int)$l['id'] ? 'selected' : '' ?>><?= htmlspecialchars($l['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="invRoom">Ruimte</label>
                    <select name="room" id="invRoom" class="form-control" data-value="<?= htmlspecialchars($form['room']) ?>"></select>
                </div>
                <div class="form-group">
                    <label for="invType">Soort</label>
                    <select name="asset_type" id="invType" class="form-control">
                        <option value="">Alle soorten</option>
                        <?php foreach (getAssetTypes() as $t): ?>
                        <option value="<?= htmlspecialchars($t['name']) ?>" <?= $form['asset_type'] === $t['name'] ? 'selected' : '' ?>><?= htmlspecialchars($t['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="invName">Naam (mag leeg blijven)</label>
                    <input type="text" name="name" id="invName" class="form-control" maxlength="255" value="<?= htmlspecialchars($form['name']) ?>" placeholder="Inventarisatie <?= date('d-m-Y') ?>">
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center;">Ronde starten</button>
            </form>
            <script>
            (function () {
                const rooms = <?= json_encode($roomsByLocation, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
                const loc = document.getElementById('invLocation'), sel = document.getElementById('invRoom');
                function fill() {
                    sel.innerHTML = '';
                    [''].concat(rooms[loc.value] || []).forEach(function (name) {
                        sel.add(new Option(name || 'Hele locatie', name, false, name === sel.dataset.value));
                    });
                }
                loc.addEventListener('change', fill); fill();
            })();
            </script>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php include __DIR__ . '/../../templates/footer.php'; ?>
