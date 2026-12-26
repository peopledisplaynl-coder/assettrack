<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

requireLogin();
requirePermission('edit_assets');
requireLocation();

$id    = (int)($_GET['id'] ?? 0);
$asset = getAssetById($id);

if (!$asset) {
    header('Location: ' . BASE_URL . '/modules/assets/?error=Asset+niet+gevonden');
    exit;
}

if (!canEditAsset($asset)) {
    denyAccess('U heeft geen bewerkrechten voor deze locatie.');
}

// Kan deze gebruiker het asset naar een andere locatie verplaatsen?
// (superadmin ziet altijd alle locaties; iemand met toegang tot maar 1
// locatie heeft sowieso nergens anders naartoe te verplaatsen)
$userLocations     = getUserLocations();
$canChangeLocation = count($userLocations) > 1;

$errors  = [];
$success = '';
$assetTitle = $asset['asset_number'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        die('CSRF token ongeldig.');
    }

    $oldValues = $asset;

    // Assetnummer — controleer op duplicaat
    $newAssetNumber = trim($_POST['asset_number'] ?? '') ?: $asset['asset_number'];
    if ($newAssetNumber !== $asset['asset_number']) {
        $existing = queryOne("SELECT id FROM assets WHERE asset_number = ? AND id != ?",
                             [$newAssetNumber, $id]);
        if ($existing) $errors[] = "Assetnummer '$newAssetNumber' is al in gebruik bij een ander asset.";
    }

    $data = [
        'room'                     => trim($_POST['room'] ?? ''),
        'brand'                    => trim($_POST['brand'] ?? ''),
        'model'                    => trim($_POST['model'] ?? ''),
        'type'                     => trim($_POST['type'] ?? ''),
        'serial_number'            => trim($_POST['serial_number'] ?? ''),
        'status'                   => trim($_POST['status'] ?? 'Beschikbaar'),
        'assigned_to'              => trim($_POST['assigned_to'] ?? ''),
        'installed_date'           => trim($_POST['installed_date'] ?? '') ?: null,
        'purchase_date'            => trim($_POST['purchase_date'] ?? '') ?: null,
        'warranty_end_date'        => trim($_POST['warranty_end_date'] ?? '') ?: null,
        'depreciation_years'       => (int)($_POST['depreciation_years'] ?? 5),
        'autoupdate_expiry'        => trim($_POST['autoupdate_expiry'] ?? '') ?: null,
        'replacement_due_date'     => trim($_POST['replacement_due_date'] ?? ($asset['replacement_due_date'] ?? '')) ?: null,
        'advised_replacement_date' => trim($_POST['advised_replacement_date'] ?? '') ?: null,
        'mac_address'              => trim($_POST['mac_address'] ?? ''),
        'lan_ip_address'           => trim($_POST['lan_ip_address'] ?? ''),
        'management_ip'            => trim($_POST['management_ip'] ?? ''),
        'most_recent_user'         => trim($_POST['most_recent_user'] ?? ''),
        'notes'                    => trim($_POST['notes'] ?? ''),
        'touchscreen_monitor_type' => trim($_POST['touchscreen_monitor_type'] ?? ''),
        'monitor_count'            => (int)($_POST['monitor_count'] ?? 1),
        'monitor_serial'           => trim($_POST['monitor_serial'] ?? ''),
        'in_repair_since'          => trim($_POST['in_repair_since'] ?? '') ?: null,
        'out_of_service_since'     => trim($_POST['out_of_service_since'] ?? '') ?: null,
        'ram'                      => trim($_POST['ram'] ?? ''),
        'cpu'                      => trim($_POST['cpu'] ?? ''),
        'operating_system'         => trim($_POST['operating_system'] ?? ''),
        'business_critical'        => isset($_POST['business_critical']) ? 1 : 0,
        'phone_number'             => trim($_POST['phone_number'] ?? ''),
        'access_point_number'      => trim($_POST['access_point_number'] ?? ''),
        'manufacturer_url'         => trim($_POST['manufacturer_url'] ?? ''),
    ];

    // Locatie wijzigen (verplaatsen) - alleen toegestaan als de gebruiker
    // toegang heeft tot meer dan 1 locatie, en alleen naar een locatie waar
    // hij ook daadwerkelijk mag bewerken.
    if ($canChangeLocation) {
        $requestedLocationId = (int)($_POST['location_id'] ?? $asset['location_id']);
        if ($requestedLocationId !== (int)$asset['location_id']) {
            if (!canEditLocation($requestedLocationId)) {
                $errors[] = 'Geen bewerkrechten voor de gekozen locatie.';
            } else {
                $data['location_id'] = $requestedLocationId;
            }
        }
    }

    // Validatie
    if (empty($data['brand']))  $errors[] = 'Merk is verplicht';
    if (empty($data['model']))  $errors[] = 'Model is verplicht';
    if (!empty($data['mac_address'])) {
        if (!isValidMAC($data['mac_address'])) {
            $errors[] = 'Ongeldig MAC adres (bijv. 00:11:22:33:44:55 of 001122334455)';
        } else {
            $data['mac_address'] = normalizeMAC($data['mac_address']);
        }
    }
    if (!empty($data['lan_ip_address']) && !isValidIP($data['lan_ip_address']))
        $errors[] = 'Ongeldig LAN IP adres';
    if (!empty($data['management_ip']) && !isValidIP($data['management_ip']))
        $errors[] = 'Ongeldig Management IP adres';

    if (empty($errors)) {
        try {
            updateAsset($id, $data);
            // Assetnummer apart updaten als het gewijzigd is
            if ($newAssetNumber !== $asset['asset_number']) {
                execute("UPDATE assets SET asset_number = ? WHERE id = ?", [$newAssetNumber, $id]);
                $asset['asset_number'] = $assetTitle = $newAssetNumber;
            }
            registerBrandUsage($data['brand']);
            logAudit('UPDATE', 'assets', $id, $oldValues, array_merge($asset, $data));
            saveCustomFieldValues($id, $_POST['custom'] ?? []);
            $success = 'Asset succesvol bijgewerkt!';
            $asset   = array_merge($asset, $data);
        } catch (Exception $e) {
            $errors[] = 'Fout bij opslaan: ' . $e->getMessage();
        }
    }
    if ($errors) {
        // Niets opgeslagen: laat zien wat er is ingevuld, niet de oude waarden.
        $asset = array_merge($asset, $data, ['asset_number' => $newAssetNumber]);
    }
}

// Keuzelijsten
$brands   = getBrands();
$types    = getAssetTypes();
$statuses = getAssetStatuses();
$rooms    = getRoomsByLocation((int)$asset['location_id']);
$customFields = getActiveCustomFields();
$customPosted = ($_SERVER['REQUEST_METHOD'] === 'POST') ? ($_POST['custom'] ?? []) : getCustomFieldValues($id);

$pageTitle = 'Asset bewerken';
include __DIR__ . '/../../templates/header.php';
?>

<div class="page-header">
    <h1>Asset bewerken: <?= htmlspecialchars($assetTitle) ?></h1>
    <div style="display:flex;gap:10px;">
        <a href="<?= BASE_URL ?>/modules/assets/view.php?id=<?= $asset['id'] ?>" class="btn btn-secondary">Bekijken</a>
        <a href="<?= htmlspecialchars(getAssetsListUrl()) ?>" class="btn btn-secondary">← Terug</a>
    </div>
</div>

<?php if ($success): ?>
<div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
<?php endif; ?>
<?php if ($errors): ?>
<div class="alert alert-danger">
    <ul style="margin:0;padding-left:20px;"><?php foreach ($errors as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?></ul>
</div>
<?php endif; ?>

<form method="POST">
    <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">

    <!-- SECTIE 1: Algemeen -->
    <div class="card" style="margin-bottom:20px;">
        <div class="card-body">
            <h3 style="margin-top:0;color:#1a2332;border-bottom:1px solid #e5e7eb;padding-bottom:10px;">Algemeen</h3>
            <div class="form-group" style="margin-bottom:15px;">
                <label>
                    Assetnummer
                    <span style="font-size:0.75rem;color:#94a3b8;font-weight:normal;margin-left:6px;">
                        (aanpassen om te hernoemen)
                    </span>
                </label>
                <input type="text" name="asset_number" class="form-control"
                       value="<?= htmlspecialchars($asset['asset_number']) ?>"
                       style="font-weight:700;font-size:1rem;max-width:300px;"
                       placeholder="bijv. AT-001">
                <small style="color:#6b7280;">Laat leeg om het huidige nummer te behouden.</small>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:15px;">
                <div class="form-group">
                    <label>Status</label>
                    <select name="status" class="form-control">
                        <?php foreach ($statuses as $val => $lbl): ?>
                        <option value="<?= htmlspecialchars($val) ?>" <?= $asset['status'] === $val ? 'selected' : '' ?>><?= htmlspecialchars($lbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Merk *</label>
                    <input type="text" name="brand" class="form-control" list="brands-list"
                           value="<?= htmlspecialchars($asset['brand'] ?? '') ?>" required autocomplete="off">
                    <datalist id="brands-list">
                        <?php foreach ($brands as $b): ?>
                        <option value="<?= htmlspecialchars($b['name']) ?>">
                        <?php endforeach; ?>
                    </datalist>
                </div>
                <div class="form-group">
                    <label>Model *</label>
                    <input type="text" name="model" class="form-control"
                           value="<?= htmlspecialchars($asset['model'] ?? '') ?>" required>
                </div>
                <div class="form-group">
                    <label>Soort</label>
                    <input type="text" name="type" class="form-control" list="types-list"
                           value="<?= htmlspecialchars($asset['type'] ?? '') ?>" autocomplete="off">
                    <datalist id="types-list">
                        <?php foreach ($types as $t): ?>
                        <option value="<?= htmlspecialchars($t['name']) ?>">
                        <?php endforeach; ?>
                    </datalist>
                </div>
                <div class="form-group">
                    <label>Serienummer</label>
                    <input type="text" name="serial_number" class="form-control"
                           value="<?= htmlspecialchars($asset['serial_number'] ?? '') ?>">
                </div>
                <?php if ($canChangeLocation): ?>
                <div class="form-group">
                    <label>Locatie</label>
                    <select name="location_id" id="locationSelect" class="form-control">
                        <?php foreach ($userLocations as $loc): ?>
                        <option value="<?= (int)$loc['id'] ?>"
                                <?= (int)$asset['location_id'] === (int)$loc['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars(($loc['org_name'] ?? '') . ' — ' . $loc['name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <small style="color:#6b7280;">Verplaatst dit asset naar een andere locatie — kies hieronder ook de juiste ruimte.</small>
                </div>
                <?php endif; ?>
                <div class="form-group">
                    <label>Ruimte</label>
                    <select name="room" id="roomSelect" class="form-control">
                        <option value="">- Kies ruimte -</option>
                        <?php if (!empty($asset['room']) && !in_array($asset['room'], array_column($rooms, 'name'), true)): ?>
                        <option value="<?= htmlspecialchars($asset['room']) ?>" selected><?= htmlspecialchars($asset['room']) ?> (niet in de ruimtelijst)</option>
                        <?php endif; ?>
                        <?php foreach ($rooms as $room): ?>
                        <option value="<?= htmlspecialchars($room['name']) ?>"
                                <?= $asset['room'] === $room['name'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($room['name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Fabrikant URL</label>
                    <input type="text" name="manufacturer_url" class="form-control"
                           value="<?= htmlspecialchars($asset['manufacturer_url'] ?? '') ?>"
                           placeholder="https://..." style="width:100%;">
                </div>
            </div>
        </div>
    </div>

    <!-- SECTIE 2: Gebruik -->
    <div class="card" style="margin-bottom:20px;">
        <div class="card-body">
            <h3 style="margin-top:0;color:#1a2332;border-bottom:1px solid #e5e7eb;padding-bottom:10px;">Gebruik</h3>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:15px;">
                <div class="form-group">
                    <label>In gebruik bij</label>
                    <input type="text" name="assigned_to" class="form-control"
                           value="<?= htmlspecialchars($asset['assigned_to'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Meest recente gebruiker</label>
                    <input type="text" name="most_recent_user" class="form-control"
                           value="<?= htmlspecialchars($asset['most_recent_user'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Geïnstalleerd op</label>
                    <input type="date" name="installed_date" class="form-control"
                           value="<?= htmlspecialchars($asset['installed_date'] ?? '') ?>">
                </div>
                <div class="form-group" style="display:flex;align-items:center;gap:10px;padding-top:25px;">
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                        <input type="checkbox" name="business_critical" value="1"
                               <?= ($asset['business_critical'] ?? 0) ? 'checked' : '' ?>>
                        <span>Bedrijfskritisch</span>
                    </label>
                </div>
            </div>
        </div>
    </div>

    <!-- SECTIE 3: Financieel -->
    <div class="card" style="margin-bottom:20px;">
        <div class="card-body">
            <h3 style="margin-top:0;color:#1a2332;border-bottom:1px solid #e5e7eb;padding-bottom:10px;">Financieel & Garantie</h3>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:15px;">
                <div class="form-group">
                    <label>Aankoopdatum</label>
                    <input type="date" name="purchase_date" class="form-control" id="purchase_date"
                           value="<?= htmlspecialchars($asset['purchase_date'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Einde garantieperiode</label>
                    <input type="date" name="warranty_end_date" class="form-control"
                           value="<?= htmlspecialchars($asset['warranty_end_date'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Afschrijvingstermijn (jaren)</label>
                    <input type="number" name="depreciation_years" class="form-control" id="depreciation_years"
                           value="<?= htmlspecialchars($asset['depreciation_years'] ?? 5) ?>" min="1" max="20">
                </div>
                <div class="form-group">
                    <label>Vervangingsdatum (handmatig)</label>
                    <input type="date" name="replacement_due_date" class="form-control"
                           value="<?= htmlspecialchars($asset['replacement_due_date'] ?? '') ?>">
                    <small style="color:#6b7280;">Leeg laten = aankoopdatum + afschrijvingstermijn.</small>
                </div>
                <div class="form-group">
                    <label>Advies vervangingsdatum</label>
                    <input type="date" name="advised_replacement_date" class="form-control" id="advised_replacement_date"
                           value="<?= htmlspecialchars($asset['advised_replacement_date'] ?? '') ?>">
                </div>
            </div>
        </div>
    </div>

    <!-- SECTIE 4: Netwerk -->
    <div class="card" style="margin-bottom:20px;">
        <div class="card-body">
            <h3 style="margin-top:0;color:#1a2332;border-bottom:1px solid #e5e7eb;padding-bottom:10px;">Netwerk</h3>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:15px;">
                <div class="form-group">
                    <label>MAC-adres</label>
                    <input type="text" name="mac_address" class="form-control"
                           value="<?= htmlspecialchars($asset['mac_address'] ?? '') ?>"
                           placeholder="00:11:22:33:44:55">
                </div>
                <div class="form-group">
                    <label>LAN IP-adres</label>
                    <input type="text" name="lan_ip_address" class="form-control"
                           value="<?= htmlspecialchars($asset['lan_ip_address'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Management IP</label>
                    <input type="text" name="management_ip" class="form-control"
                           value="<?= htmlspecialchars($asset['management_ip'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Access Point nummer</label>
                    <input type="text" name="access_point_number" class="form-control"
                           value="<?= htmlspecialchars($asset['access_point_number'] ?? '') ?>">
                </div>
            </div>
        </div>
    </div>

    <!-- SECTIE 5: Hardware -->
    <div class="card" style="margin-bottom:20px;">
        <div class="card-body">
            <h3 style="margin-top:0;color:#1a2332;border-bottom:1px solid #e5e7eb;padding-bottom:10px;">Hardware</h3>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:15px;">
                <div class="form-group">
                    <label>RAM</label>
                    <input type="text" name="ram" class="form-control"
                           value="<?= htmlspecialchars($asset['ram'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>CPU</label>
                    <input type="text" name="cpu" class="form-control"
                           value="<?= htmlspecialchars($asset['cpu'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Besturingssysteem</label>
                    <input type="text" name="operating_system" class="form-control"
                           value="<?= htmlspecialchars($asset['operating_system'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Monitor type</label>
                    <input type="text" name="touchscreen_monitor_type" class="form-control"
                           value="<?= htmlspecialchars($asset['touchscreen_monitor_type'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Aantal monitoren</label>
                    <input type="number" name="monitor_count" class="form-control"
                           value="<?= htmlspecialchars($asset['monitor_count'] ?? 1) ?>" min="0" max="10">
                </div>
                <div class="form-group">
                    <label>Serienummer monitor</label>
                    <input type="text" name="monitor_serial" class="form-control"
                           value="<?= htmlspecialchars($asset['monitor_serial'] ?? '') ?>">
                </div>
            </div>
        </div>
    </div>

    <!-- SECTIE 6: Beheer -->
    <div class="card" style="margin-bottom:20px;">
        <div class="card-body">
            <h3 style="margin-top:0;color:#1a2332;border-bottom:1px solid #e5e7eb;padding-bottom:10px;">Beheer</h3>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:15px;">
                <div class="form-group">
                    <label>Telefoon nummer</label>
                    <input type="text" name="phone_number" class="form-control"
                           value="<?= htmlspecialchars($asset['phone_number'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Vervaldatum autoupdate</label>
                    <input type="date" name="autoupdate_expiry" class="form-control"
                           value="<?= htmlspecialchars($asset['autoupdate_expiry'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>In reparatie sinds</label>
                    <input type="date" name="in_repair_since" class="form-control"
                           value="<?= htmlspecialchars($asset['in_repair_since'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Buiten gebruik sinds</label>
                    <input type="date" name="out_of_service_since" class="form-control"
                           value="<?= htmlspecialchars($asset['out_of_service_since'] ?? '') ?>">
                </div>
            </div>
        </div>
    </div>

    <?php if (!empty($customFields)): ?>
    <!-- SECTIE 7: Aangepaste velden -->
    <div class="card" style="margin-bottom:20px;">
        <div class="card-body">
            <h3 style="margin-top:0;color:#1a2332;border-bottom:1px solid #e5e7eb;padding-bottom:10px;">Aangepaste velden</h3>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:15px;">
                <?php foreach ($customFields as $cf): ?>
                    <?php renderCustomFieldInput($cf, $customPosted[$cf['id']] ?? null); ?>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- SECTIE 8: Opmerking -->
    <div class="card" style="margin-bottom:20px;">
        <div class="card-body">
            <h3 style="margin-top:0;color:#1a2332;border-bottom:1px solid #e5e7eb;padding-bottom:10px;">Opmerking</h3>
            <div class="form-group">
                <textarea name="notes" class="form-control" rows="4"><?= htmlspecialchars($asset['notes'] ?? '') ?></textarea>
            </div>
        </div>
    </div>

    <!-- Fotogalerij sectie -->
    <?php $assetImages = getAssetImages($asset['id']); ?>
    <div class="card" style="margin-bottom:20px;">
        <div class="card-body">
            <div style="display:flex;justify-content:space-between;
                        align-items:center;margin-bottom:15px;">
                <h3 style="margin:0;color:#1a2332;">Foto's</h3>
                <a href="<?= BASE_URL ?>/modules/assets/images.php?id=<?= $asset['id'] ?>" 
                   class="btn btn-secondary">
                    📷 Foto's beheren
                </a>
            </div>
            <?php if (empty($assetImages)): ?>
                <p style="color:#6b7280;">
                    Nog geen foto's toegevoegd. 
                    <a href="<?= BASE_URL ?>/modules/assets/images.php?id=<?= $asset['id'] ?>">
                        Foto's toevoegen →
                    </a>
                </p>
            <?php else: ?>
                <div style="display:grid;
                            grid-template-columns:repeat(auto-fill,minmax(120px,1fr));
                            gap:10px;">
                    <?php foreach (array_slice($assetImages, 0, 6) as $index => $image): ?>
                    <div style="position:relative;">
                        <img src="<?= BASE_URL ?>/assets/uploads/asset_images/<?= htmlspecialchars($image['filename']) ?>" 
                             style="width:100%;height:90px;object-fit:cover;
                                    border-radius:8px;display:block;">
                        <?php if ($index === 0): ?>
                        <span style="position:absolute;top:5px;left:5px;
                                     background:#2563eb;color:#fff;
                                     padding:2px 7px;border-radius:999px;
                                     font-size:0.7rem;font-weight:600;">
                            Hoofdfoto
                        </span>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                    <?php if (count($assetImages) > 6): ?>
                    <div style="display:flex;align-items:center;justify-content:center;
                                height:90px;background:#f1f5f9;border-radius:8px;
                                color:#64748b;font-weight:600;">
                        +<?= count($assetImages) - 6 ?> meer
                    </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div style="display:flex;gap:10px;margin-bottom:30px;">
        <button type="submit" class="btn btn-primary">Opslaan</button>
        <a href="<?= BASE_URL ?>/modules/assets/view.php?id=<?= $asset['id'] ?>" class="btn btn-secondary">Annuleren</a>
    </div>
</form>

<script>
document.getElementById('purchase_date')?.addEventListener('change', calculateReplacement);
document.getElementById('depreciation_years')?.addEventListener('change', calculateReplacement);

function calculateReplacement() {
    const purchase = document.getElementById('purchase_date')?.value;
    const years    = parseInt(document.getElementById('depreciation_years')?.value) || 0;
    const field    = document.getElementById('advised_replacement_date');
    if (purchase && years && field && !field.value) {
        const date = new Date(purchase);
        date.setFullYear(date.getFullYear() + years);
        field.value = date.toISOString().split('T')[0];
    }
}
</script>

<?php if ($canChangeLocation): ?>
<script>
// De ruimte-keuzelijst hoort bij een locatie - bij het wisselen van locatie
// hier ook de ruimte-opties verversen naar die van de nieuw gekozen locatie.
const roomsByLocation = <?= json_encode(array_combine(
    array_map(fn($l) => (string)$l['id'], $userLocations),
    array_map(fn($l) => array_column(getRoomsByLocation((int)$l['id']), 'name'), $userLocations)
), JSON_UNESCAPED_UNICODE) ?>;
document.getElementById('locationSelect')?.addEventListener('change', function() {
    const roomSelect = document.getElementById('roomSelect');
    const rooms = roomsByLocation[this.value] || [];
    const current = roomSelect.value;
    roomSelect.innerHTML = '<option value="">- Kies ruimte -</option>';
    rooms.forEach(name => {
        const opt = document.createElement('option');
        opt.value = name;
        opt.textContent = name;
        if (name === current) opt.selected = true;
        roomSelect.appendChild(opt);
    });
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../templates/footer.php'; ?>
