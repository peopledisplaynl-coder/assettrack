<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

requireLogin();
requirePermission('import_assets');
requireLocation();

$step = (int)($_GET['step'] ?? 1);
$userLocations = getUserLocations();
$errors = [];
$success = '';
$canUpdate = hasPermission('edit_assets'); // may also change assets that already exist

// Zorg dat sessie bestaat
if (!isset($_SESSION['import_state'])) {
    $_SESSION['import_state'] = [];
}

// Stap 1: Upload CSV
if ($step === 1) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
            $errors[] = 'Ongeldige CSRF token.';
        } else {
            // Controleer locatie selectie
            $selectedLocationId = (int)($_POST['location_id'] ?? 0);
            if ($selectedLocationId <= 0) {
                $errors[] = 'Selecteer een locatie.';
            } else {
                // Controleer of gebruiker toegang heeft tot deze locatie
                $hasAccess = false;
                foreach ($userLocations as $loc) {
                    if ($loc['id'] === $selectedLocationId && canEditLocation($selectedLocationId)) {
                        $hasAccess = true;
                        break;
                    }
                }
                if (!$hasAccess) {
                    $errors[] = 'Je hebt geen bewerkrechten voor deze locatie.';
                }
            }

            if (empty($errors)) {
                if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
                    $errors[] = 'Kies een CSV bestand.';
                } elseif (strncmp((string)file_get_contents($_FILES['csv_file']['tmp_name'], false, null, 0, 4), "PK\x03\x04", 4) === 0) {
                    $errors[] = 'Dit is een zip- of Excel-bestand. Pak een zip eerst uit en kies het CSV-bestand dat erin zit. Een Excel-bestand sla je eerst op als CSV.';
                } else {
                    $file = $_FILES['csv_file'];
                    if ($file['size'] > 2 * 1024 * 1024) {
                        $errors[] = 'Maximale bestandsgrootte is 2MB.';
                    } else {
                        $mime = mime_content_type($file['tmp_name']);
                        if (!in_array($mime, ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'])) {
                            $errors[] = 'Kies een geldig CSV bestand.';
                        } else {
                            $content = file_get_contents($file['tmp_name']);
                            $delimiter = $_POST['delimiter'] ?? '';

                            // "CSV UTF-8" from Excel starts with a byte-order mark. Strip it,
                            // otherwise the first column name shows up as "\"Assetnummer\"".
                            if (strncmp($content, "\xEF\xBB\xBF", 3) === 0) {
                                $content = substr($content, 3);
                            }

                            // Excel exporteert CSV's op Windows vaak als Windows-1252/ANSI
                            // i.p.v. UTF-8 (met name als er accenten in voorkomen, bijv.
                            // "Conciërge" of "Geïnstalleerd"). Zonder deze conversie kwamen
                            // zulke tekens er als "?" of kapotte tekens uit. Alleen
                            // converteren als het bestand ECHT geen geldige UTF-8 is —
                            // een bestand dat al UTF-8 is, blijft ongewijzigd.
                            if (!mb_check_encoding($content, 'UTF-8')) {
                                $converted = @mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
                                if ($converted !== false) {
                                    $content = $converted;
                                }
                            }

                            if (!in_array($delimiter, [';', ',', "\t"], true)) $delimiter = detectDelimiter($content);

                            // CSV parsen met fgetcsv() op een geheugenstream i.p.v. het bestand
                            // eerst zelf op "\n" op te knippen en dan per regel str_getcsv() aan
                            // te roepen. Dat laatste breekt namelijk op een aangeleverd veld met
                            // een regeleinde erin (bijv. een meerregelige "Opmerking", heel normaal
                            // bij een export vanuit Excel) -- zo'n veld werd dan in meerdere losse,
                            // onzinnige "rijen" opgeknipt (met o.a. een veel te lange waarde in de
                            // Assetnummer-kolom, wat later een database-fout gaf: "Data too long for
                            // column 'asset_number'"). fgetcsv() leest een quoted veld met een
                            // regeleinde erin wél als één logisch geheel, zoals Excel het bedoelde.
                            $csvData = [];
                            $headers = null;
                            $rowNum  = 0;
                            $stream  = fopen('php://temp', 'r+');
                            fwrite($stream, $content);
                            rewind($stream);
                            while (($row = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
                                // Volledig lege regel (bijv. een lege regel aan het einde van het
                                // bestand) -- fgetcsv() geeft dan een array met exact 1 NULL-waarde.
                                if ($row === [null]) {
                                    continue;
                                }
                                $row = array_map(fn($v) => trim((string)$v), $row);
                                if ($rowNum === 0) {
                                    $headers = $row;
                                } else {
                                    $record = [];
                                    foreach ($headers as $idx => $header) {
                                        $record[$header] = $row[$idx] ?? '';
                                    }
                                    $csvData[] = $record;
                                }
                                $rowNum++;
                            }
                            fclose($stream);

                            if (count($csvData) > 2000) {
                                $errors[] = 'Maximaal 2000 rijen per bestand. Splits de lijst op, bijvoorbeeld per school.';
                            } else {
                                if (empty($csvData)) {
                                    $errors[] = 'CSV bestand bevat geen gegevens.';
                                } else {
                                    $_SESSION['import_state'] = ['source' => detectImportSource($headers)];
                                    $_SESSION['import_state']['csv_data'] = $csvData;
                                    $_SESSION['import_state']['headers'] = $headers;
                                    $_SESSION['import_state']['delimiter'] = $delimiter;
                                    $_SESSION['import_state']['location_id'] = $selectedLocationId;
                                    header('Location: ' . BASE_URL . '/modules/assets/import.php?step=2');
                                    exit;
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}

// Stap 2: Kolomkoppeling
elseif ($step === 2) {
    if (!isset($_SESSION['import_state']['csv_data'])) {
        header('Location: ' . BASE_URL . '/modules/assets/import.php?step=1');
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
            $errors[] = 'Ongeldige CSRF token.';
        } else {
            $mapping = [];
            $headers = $_SESSION['import_state']['headers'];
            $posted  = array_map('strval', (array)($_POST['mapping'] ?? [])); // kolomnummer => veld
            foreach ($posted as $i => $assetField) {
                if ($assetField === 'skip' || !isset($headers[$i])) continue;
                if (in_array($assetField, $mapping, true)) {
                    $errors[] = "Kolom '{$headers[$i]}' is aan een veld gekoppeld dat al bij een andere kolom is gekozen.";
                    continue;
                }
                $mapping[$headers[$i]] = $assetField;
            }

            if ($errors) {
                // opnieuw tonen met de gekozen koppeling
            } elseif (empty($mapping)) {
                $errors[] = 'Selecteer minstens één kolom om te importeren.';
            } else {
                $_SESSION['import_state']['mapping'] = $mapping;
                $mode = (string)($_POST['existing'] ?? 'skip');
                $_SESSION['import_state']['mode'] = $canUpdate && in_array($mode, ['fill', 'overwrite'], true) ? $mode : 'skip';
                $_SESSION['import_state']['skip_retired'] = isset($_POST['skip_retired']);
                $_SESSION['import_state']['defaults'] = [
                    'type'   => in_array($_POST['default_type'] ?? '', array_column(getAssetTypes(), 'name'), true) ? $_POST['default_type'] : '',
                    'status' => in_array($_POST['default_status'] ?? '', getAssetStatuses(), true) ? $_POST['default_status'] : '',
                ];
                header('Location: ' . BASE_URL . '/modules/assets/import.php?step=3');
                exit;
            }
        }
    }
}

// Stap 3: Validatie en import
elseif ($step === 3) {
    if (!isset($_SESSION['import_state']['csv_data']) || !isset($_SESSION['import_state']['mapping'])) {
        header('Location: ' . BASE_URL . '/modules/assets/import.php?step=1');
        exit;
    }

    $csvData = $_SESSION['import_state']['csv_data'];
    $mapping = $_SESSION['import_state']['mapping'];
    $importLocationId = $_SESSION['import_state']['location_id'];

    $customByKey = [];
    foreach (getActiveCustomFields() as $cf) $customByKey['custom_' . $cf['field_name']] = $cf;

    $mode     = $_SESSION['import_state']['mode'] ?? 'skip';
    $defaults = $_SESSION['import_state']['defaults'] ?? [];
    $brands   = array_column(getBrands(), 'name');

    // Chromebooks that were deprovisioned in Google are no longer in use
    $retiredCount = 0;
    if (!empty($_SESSION['import_state']['skip_retired'])) {
        foreach ($_SESSION['import_state']['headers'] as $header) {
            if (importKey($header) !== 'provisionstatus') continue;
            $kept = array_filter($csvData, fn($row) => !str_starts_with(strtoupper(trim($row[$header] ?? '')), 'DEPROVISION'));
            $retiredCount += count($csvData) - count($kept);
            $csvData = $kept;
        }
    }

    // Valideer rijen (alleen valideren, er wordt nog niets opgeslagen)
    $customValues = [];
    $validationResults = [];
    foreach ($csvData as $idx => $row) {
        $mappedData = [];
        foreach ($mapping as $csvCol => $assetField) {
            if (strpos($assetField, 'custom_') === 0) continue;
            if (isset(IMPORT_FIELDS[$assetField])) $mappedData[$assetField] = $row[$csvCol] ?? '';
        }
        $validationResults[$idx] = planImportRow($mappedData, $importLocationId, $mode, $defaults, $brands);
        $existingCustom = $validationResults[$idx]['action'] !== 'new' && $validationResults[$idx]['valid']
            ? getCustomFieldValues((int)$validationResults[$idx]['asset']['id']) : null;
        foreach ($mapping as $csvCol => $assetField) {
            if (!isset($customByKey[$assetField])) continue;
            [$value, $warning] = parseImportCustomValue($customByKey[$assetField], (string)($row[$csvCol] ?? ''));
            $fieldId = (int)$customByKey[$assetField]['id'];
            if ($value !== null && $existingCustom !== null) {
                $old = (string)($existingCustom[$fieldId] ?? '');
                if ($old === $value || ($mode === 'fill' && $old !== '')) continue;
                $validationResults[$idx]['action'] = 'update';
                $validationResults[$idx]['custom_changes'][] = $customByKey[$assetField]['field_label'] . ': ' . ($old === '' ? 'leeg' : $old) . " → $value";
            }
            if ($value !== null) $customValues[$idx][$fieldId] = $value;
            if ($warning !== null) $validationResults[$idx]['warnings'][] = $warning;
        }
    }

    // Dubbele serie- en assetnummers binnen dit bestand (validateAssetRow ziet alleen de database)
    foreach (['serial_number' => 'Serienummer', 'asset_number' => 'Assetnummer'] as $field => $label) {
        $seen = [];
        foreach ($validationResults as $idx => $result) {
            $value = trim((string)($result['data'][$field] ?? ''));
            if (!$result['valid'] || $value === '') continue;
            $key = mb_strtolower($value);
            if (isset($seen[$key])) {
                $validationResults[$idx]['valid'] = false;
                $validationResults[$idx]['errors'][] = "$label '$value' komt ook voor bij rij " . ($seen[$key] + 1) . ' in dit bestand.';
            } else {
                $seen[$key] = $idx;
            }
        }
    }

    $seen = []; // the same existing asset twice, e.g. once by serial number and once by asset number
    foreach ($validationResults as $idx => $result) {
        if (!$result['valid'] || !$result['asset']) continue;
        $id = (int)$result['asset']['id'];
        if (isset($seen[$id])) {
            $validationResults[$idx]['valid']    = false;
            $validationResults[$idx]['errors'][] = "Asset {$result['asset']['asset_number']} komt ook voor bij rij " . ($seen[$id] + 1) . ' in dit bestand.';
        } else {
            $seen[$id] = $idx;
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
            $errors[] = 'Ongeldige CSRF token.';
        } else {
            @set_time_limit(300);
            $updatedCount  = 0;
            $importedCount = 0;
            $failedRows    = [];
            foreach ($csvData as $idx => $row) {
                // Sla rijen met fouten over — waarschuwingen mogen wel
                if (!$validationResults[$idx]['valid']) {
                    continue;
                }
                // Gebruik de reeds geparsede data uit de validatiestap
                // (datums zijn al omgezet naar Y-m-d, status herkend, enz.)
                $plan = $validationResults[$idx];
                if ($plan['action'] === 'same') continue;
                if ($plan['action'] === 'update') {
                    try {
                        if ($plan['changes']) importUpdateAsset($plan['asset'], $plan['changes']);
                        foreach ($customValues[$idx] ?? [] as $fieldId => $value) {
                            execute("INSERT INTO custom_field_values (asset_id, field_id, value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value = ?",
                                [(int)$plan['asset']['id'], $fieldId, $value, $value]);
                        }
                        $updatedCount++;
                    } catch (Exception $e) {
                        $failedRows[] = "Rij " . ($idx + 1) . ": " . $e->getMessage();
                    }
                    continue;
                }
                $mappedData = $plan['data'];
                $result = importAssetFromRow($mappedData, $importLocationId);
                if ($result['success']) {
                    $importedCount++;
                    foreach ($customValues[$idx] ?? [] as $fieldId => $value) {
                        execute("INSERT INTO custom_field_values (asset_id, field_id, value) VALUES (?, ?, ?)", [$result['id'], $fieldId, $value]);
                    }
                } else {
                    $reason = $result['errors'][0] ?? 'Onbekende fout';
                    $failedRows[] = "Rij " . ($idx + 1) . ": " . $reason;
                }
            }

            if ($importedCount + $updatedCount > 0) {
                $success = implode(', ', array_filter([
                    $importedCount ? "$importedCount asset(s) toegevoegd" : '',
                    $updatedCount ? "$updatedCount asset(s) bijgewerkt" : '',
                ])) . '.';
                if (!empty($failedRows)) {
                    $success .= ' (' . count($failedRows) . ' rij(en) mislukten alsnog tijdens het opslaan, zie hieronder.)';
                }
                unset($_SESSION['import_state']);
                if (empty($failedRows)) {
                    header('Location: ' . BASE_URL . '/modules/assets/?success=' . urlencode($success));
                    exit;
                }
                // Er zijn deels mislukte rijen — toon die op deze pagina i.p.v. direct door te sturen
                $errors = $failedRows;
            } elseif (!empty($failedRows)) {
                $errors[] = 'Geen enkele rij kon worden opgeslagen:';
                $errors = array_merge($errors, $failedRows);
            } else {
                $errors[] = 'Geen geldige rijen om te importeren.';
            }
        }
    }
}

$pageTitle = 'Assets importeren';
include __DIR__ . '/../../templates/header.php';
?>

<div class="page-header">
    <h1>Assets importeren</h1>
    <a href="<?= BASE_URL ?>/modules/assets/" class="btn btn-secondary">← Terug naar assets</a>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger">
    <ul>
        <?php foreach ($errors as $error): ?>
        <li><?= htmlspecialchars($error) ?></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<?php if ($success): ?>
<div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
<?php endif; ?>

<div style="display:flex;gap:10px;margin-bottom:30px;justify-content:center;">
    <div style="display:flex;align-items:center;gap:10px;">
        <span class="badge <?= $step >= 1 ? 'badge-success' : 'badge-secondary' ?>">1. Upload</span>
        <span style="color:#cbd5e1;">→</span>
        <span class="badge <?= $step >= 2 ? 'badge-success' : 'badge-secondary' ?>">2. Koppeling</span>
        <span style="color:#cbd5e1;">→</span>
        <span class="badge <?= $step >= 3 ? 'badge-success' : 'badge-secondary' ?>">3. Validatie</span>
    </div>
</div>

<!-- STAP 1: Upload CSV -->
<?php if ($step === 1): ?>
<div class="card">
    <div class="card-body">
        <h2>Stap 1: CSV bestand uploaden</h2>
        <p>Bereidt uw CSV bestand voor. Het bestand moet:</p>
        <ul>
            <li>Maximaal 2MB groot zijn</li>
            <li>Maximaal 2000 rijen bevatten (zonder de kopregel)</li>
            <li>Een kopregels met kolomnamen hebben</li>
            <li>Gescheiden zijn door komma (,) of puntkomma (;)</li>
        </ul>
        <p>Een lijst uit <strong>Intune</strong> of <strong>Google Workspace</strong> kun je direct gebruiken; de kolommen worden herkend.
           Kies per bestand één locatie. Een zip uit Intune pak je eerst uit.</p>

        <hr style="margin:30px 0;">

        <form method="post" enctype="multipart/form-data" style="max-width:600px;display:grid;gap:15px;">
            <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">

            <div class="form-group">
                <label>Importeer naar locatie *</label>
                <select name="location_id" class="form-control" required>
                    <option value="">Selecteer locatie...</option>
                    <?php foreach ($userLocations as $loc): ?>
                    <option value="<?= $loc['id'] ?>"><?= htmlspecialchars($loc['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label>CSV bestand *</label>
                <input type="file" name="csv_file" accept=".csv,text/csv" required>
            </div>

            <div class="form-group">
                <label>Scheidingsteken</label>
                <select name="delimiter" class="form-control">
                    <option value="">Automatisch herkennen</option>
                    <option value=";">Puntkomma (;)</option>
                    <option value=",">Komma (,)</option>
                </select>
            </div>

            <div style="background:#f3f4f6;padding:15px;border-radius:8px;">
                <strong>Voorbeeld template:</strong><br>
                <a href="<?= BASE_URL ?>/assets/downloads/import_template.csv" class="btn btn-secondary btn-small" download>
                    📥 import_template.csv
                </a>
            </div>

            <button type="submit" class="btn btn-primary">Volgende stap →</button>
        </form>
    </div>
</div>

<!-- STAP 2: Kolomkoppeling -->
<?php elseif ($step === 2): ?>
<div class="card" style="margin-bottom:20px;">
    <div class="card-body">
        <h2>Stap 2: Kolomkoppeling</h2>
        <?php $source = $_SESSION['import_state']['source'] ?? ''; ?>
        <?php if ($source): ?>
        <div class="alert alert-info">Herkend als lijst uit <strong><?= $source === 'google' ? 'Google Workspace (Chromebooks)' : 'Intune' ?></strong>.
            Gegevens over gebruikers worden niet vanzelf gekoppeld.</div>
        <?php endif; ?>
        <p>Kolommen met een bekende naam zijn al gekoppeld. Controleer de keuzes en vul aan waar nodig.</p>

        <div style="background:#f3f4f6;padding:15px;border-radius:8px;margin-bottom:20px;overflow-x:auto;">
            <strong style="display:block;margin-bottom:10px;">CSV preview (eerste 3 rijen):</strong>
            <table class="data-table" style="font-size:0.85rem;">
                <thead>
                    <tr>
                        <?php foreach ($_SESSION['import_state']['headers'] as $header): ?>
                        <th><?= htmlspecialchars($header) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_slice($_SESSION['import_state']['csv_data'], 0, 3) as $row): ?>
                    <tr>
                        <?php foreach ($_SESSION['import_state']['headers'] as $header): ?>
                        <td><?= htmlspecialchars($row[$header] ?? '') ?></td>
                        <?php endforeach; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">

            <?php
            $customFields = query("SELECT field_name, field_label FROM custom_fields WHERE active = 1 ORDER BY sort_order");
            $chosen = $posted ?? suggestImportMapping($_SESSION['import_state']['headers'], $customFields);
            $option = fn($value, $label, $i) => '<option value="' . htmlspecialchars($value) . '"'
                . (($chosen[$i] ?? 'skip') === $value ? ' selected' : '') . '>' . htmlspecialchars($label) . '</option>';
            ?>

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr));gap:20px;">
                <?php foreach ($_SESSION['import_state']['headers'] as $i => $csvCol): ?>
                <div class="form-group">
                    <label><?= htmlspecialchars($csvCol) ?></label>
                    <select name="mapping[<?= (int)$i ?>]" aria-label="<?= htmlspecialchars($csvCol) ?>" class="form-control">
                        <option value="skip">- Niet importeren -</option>
                        <optgroup label="Standaard velden">
                            <?php foreach (IMPORT_FIELDS as $field => $label) echo $option($field, $label, $i); ?>
                        </optgroup>
                        <?php if (!empty($customFields)): ?>
                        <optgroup label="Custom velden">
                            <?php foreach ($customFields as $cf): ?>
                            <?= $option('custom_' . $cf['field_name'], $cf['field_label'], $i) ?>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endif; ?>
                    </select>
                </div>
                <?php endforeach; ?>
            </div>

            <?php
            $isPost        = $_SERVER['REQUEST_METHOD'] === 'POST';
            $defaultType   = $isPost ? (string)($_POST['default_type'] ?? '') : ($source === 'google' ? 'Chromebook' : '');
            $defaultStatus = $isPost ? (string)($_POST['default_status'] ?? '') : 'Beschikbaar';
            $existing      = $isPost ? (string)($_POST['existing'] ?? '') : 'fill';
            $hasRetired    = in_array('provisionstatus', array_map('importKey', $_SESSION['import_state']['headers']), true);
            ?>
            <h3 style="margin:30px 0 10px;">Nieuwe apparaten</h3>
            <p style="margin:0 0 12px;color:#6b7280;">Voor rijen waarbij dit niet in het bestand staat.</p>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:20px;">
                <div class="form-group">
                    <label for="defaultType">Soort</label>
                    <select name="default_type" id="defaultType" class="form-control">
                        <option value="">Leeg laten</option>
                        <?php foreach (getAssetTypes() as $t): ?>
                        <option <?= $t['name'] === $defaultType ? 'selected' : '' ?>><?= htmlspecialchars($t['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="defaultStatus">Status</label>
                    <select name="default_status" id="defaultStatus" class="form-control">
                        <?php foreach (getAssetStatuses() as $status): ?>
                        <option <?= $status === $defaultStatus ? 'selected' : '' ?>><?= htmlspecialchars($status) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <?php if ($hasRetired): ?>
            <label style="display:flex;gap:8px;align-items:center;margin-top:10px;">
                <input type="checkbox" name="skip_retired" value="1" <?= !$isPost || isset($_POST['skip_retired']) ? 'checked' : '' ?>>
                Uitgeschreven Chromebooks (deprovisioned) overslaan
            </label>
            <?php endif; ?>

            <?php if ($canUpdate): ?>
            <h3 style="margin:30px 0 10px;">Apparaten die al in AssetTrack staan</h3>
            <p style="margin:0 0 12px;color:#6b7280;">Herkend aan het serienummer, of anders aan het assetnummer. Een lege cel wist nooit iets.</p>
            <?php foreach (['fill' => 'Alleen lege velden aanvullen', 'overwrite' => 'Gegevens uit het bestand overnemen', 'skip' => 'Overslaan'] as $value => $label): ?>
            <label style="display:flex;gap:8px;align-items:center;margin-bottom:8px;">
                <input type="radio" name="existing" value="<?= $value ?>" <?= $existing === $value ? 'checked' : '' ?>> <?= $label ?>
            </label>
            <?php endforeach; ?>
            <?php endif; ?>

            <div style="margin-top:30px;display:flex;gap:10px;flex-wrap:wrap;">
                <button type="submit" class="btn btn-primary">Controleren →</button>
                <a href="<?= BASE_URL ?>/modules/assets/import.php?step=1" class="btn btn-secondary">← Terug</a>
            </div>
        </form>
    </div>
</div>

<!-- STAP 3: Validatie en import -->
<?php elseif ($step === 3): ?>
<?php
$counts = ['new' => 0, 'update' => 0, 'same' => 0, 'error' => 0];
$statsWarnings = 0;
foreach ($validationResults as $result) {
    $counts[$result['valid'] ? $result['action'] : 'error']++;
    if ($result['valid'] && $result['action'] !== 'same' && $result['warnings']) $statsWarnings++;
}
$toImport = $counts['new'] + $counts['update'];
$showOld  = fn($v) => $v === null || $v === '' ? 'leeg' : (string)$v;
?>
<div class="card" style="margin-bottom:20px;">
    <div class="card-body">
        <h2>Stap 3: Validatie en import</h2>
        <?php if ($retiredCount): ?>
        <p><?= $retiredCount ?> uitgeschreven Chromebook(s) overgeslagen.</p>
        <?php endif; ?>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:15px;margin-bottom:30px;">
            <?php foreach ([['new', 'Nieuw', '#d1fae5', '#047857'], ['update', 'Bijwerken', '#dbeafe', '#1e40af'],
                            ['same', 'Ongewijzigd', '#f1f5f9', '#475569'], ['error', $mode === 'skip' ? 'Fout of overgeslagen' : 'Fouten', '#fee2e2', '#991b1b']] as [$key, $label, $bg, $color]): ?>
            <div data-count="<?= $key ?>" style="background:<?= $bg ?>;color:<?= $color ?>;padding:15px;border-radius:8px;border-left:4px solid <?= $color ?>;">
                <div style="font-weight:600;font-size:1.5rem;"><?= $counts[$key] ?></div>
                <div style="font-size:0.9rem;"><?= $label ?></div>
            </div>
            <?php endforeach; ?>
        </div>

        <div style="max-height:500px;overflow-y:auto;border:1px solid #e5e7eb;border-radius:8px;">
            <?php foreach ($validationResults as $idx => $result): ?>
            <div style="padding:12px;border-bottom:1px solid #f3f4f6;<?php
                if ($result['valid'] && $result['action'] === 'same') {
                    echo 'background:#f8fafc;';
                } elseif ($result['valid'] && empty($result['warnings'])) {
                    echo 'background:#f0fdf4;';
                } elseif ($result['valid'] && !empty($result['warnings'])) {
                    echo 'background:#fffbeb;';
                } else {
                    echo 'background:#fef2f2;';
                }
            ?>">
                <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px;flex-wrap:wrap;">
                    <?php if ($result['valid'] && empty($result['warnings'])): ?>
                        <span style="display:inline-block;width:6px;height:6px;background:#10b981;border-radius:50%;"></span>
                        <strong>Rij <?= $idx + 1 ?>: <?= ['new' => 'nieuw', 'update' => 'bijwerken', 'same' => 'geen wijzigingen'][$result['action']] ?></strong>
                    <?php elseif ($result['valid'] && !empty($result['warnings'])): ?>
                        <span style="display:inline-block;width:6px;height:6px;background:#f59e0b;border-radius:50%;"></span>
                        <strong>Rij <?= $idx + 1 ?>: <?= ['new' => 'nieuw', 'update' => 'bijwerken', 'same' => 'geen wijzigingen'][$result['action']] ?>, met waarschuwing</strong>
                    <?php else: ?>
                        <span style="display:inline-block;width:6px;height:6px;background:#ef4444;border-radius:50%;"></span>
                        <strong>Rij <?= $idx + 1 ?>: Fout</strong>
                    <?php endif; ?>
                    <?php $d = $result['valid'] && $result['asset'] ? $result['asset'] : $result['data']; ?>
                    <span style="color:#6b7280;font-size:0.85rem;"><?= htmlspecialchars(implode(' · ', array_filter([
                        $d['asset_number'] ?? '', trim(($d['brand'] ?? '') . ' ' . ($d['model'] ?? '')), $d['serial_number'] ?? '']))) ?></span>
                </div>

                <?php if ($result['valid'] && ($result['changes'] || !empty($result['custom_changes']))): ?>
                <div style="color:#1e40af;font-size:0.9rem;margin-bottom:6px;">
                    <?php foreach ($result['changes'] as $field => $value): ?>
                    <div><?= htmlspecialchars(IMPORT_FIELDS[$field] . ': ' . $showOld($result['asset'][$field]) . ' → ' . $value) ?></div>
                    <?php endforeach; ?>
                    <?php foreach ($result['custom_changes'] ?? [] as $line): ?><div><?= htmlspecialchars($line) ?></div><?php endforeach; ?>
                </div>
                <?php endif; ?>

                <?php if (!empty($result['warnings'])): ?>
                <div style="color:#92400e;font-size:0.9rem;margin-bottom:6px;">
                    <strong>Waarschuwingen:</strong>
                    <?php foreach ($result['warnings'] as $warning): ?>
                        <div>⚠ <?= htmlspecialchars($warning) ?></div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <?php if (!empty($result['errors'])): ?>
                <div style="color:#7f1d1d;font-size:0.9rem;">
                    <strong>Fouten:</strong>
                    <?php foreach ($result['errors'] as $error): ?>
                        <div>✕ <?= htmlspecialchars($error) ?></div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>

        <?php if ($toImport > 0): ?>
        <?php if ($statsWarnings > 0 && $counts['error'] === 0): ?>
        <div class="alert alert-warning" style="margin-top:16px;">
            ⚠️ <strong><?= $statsWarnings ?> rijen hebben waarschuwingen</strong> maar kunnen wel worden geïmporteerd.
            Waarschuwingen zijn meldingen (bijv. ruimte niet gevonden, datum als tekst), geen blokkerende fouten.
        </div>
        <?php endif; ?>
        <form method="post" style="margin-top:12px;">
            <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
            <button type="submit" class="btn btn-primary">✓ Importeren (<?= $toImport ?> rijen)</button>
            <a href="<?= BASE_URL ?>/modules/assets/import.php?step=1" class="btn btn-secondary">← Opnieuw beginnen</a>
        </form>
        <?php else: ?>
        <div style="margin-top:20px;">
            <a href="<?= BASE_URL ?>/modules/assets/import.php?step=1" class="btn btn-secondary">← Opnieuw beginnen</a>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../templates/footer.php';
