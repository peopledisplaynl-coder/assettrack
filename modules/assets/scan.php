<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/service.php';

// PRIVACY (gemeld door de gebruiker op 2026-09-08): deze pagina toonde
// voorheen assetgegevens aan IEDEREEN die de QR-code/link opende, ook zonder
// in te loggen -- isLoggedIn() werd alleen gebruikt om een paar EXTRA velden
// (zoals "In gebruik bij") te verbergen, niet om de kerngegevens (status,
// assetnummer, merk, model, ruimte, locatie) af te schermen. Dat mag niet:
// wie niet is ingelogd mag helemaal geen assetgegevens te zien krijgen. Bij
// een niet-ingelogde bezoeker onthouden we welke scan-URL het was en sturen
// we door naar de inlogpagina; na een geslaagde login komt de gebruiker
// automatisch terug op precies dit device (zie index.php).
if (!isLoggedIn()) {
    $requestUri = $_SERVER['REQUEST_URI'] ?? '';
    // Alleen een relatief, same-site pad onthouden -- nooit een extern adres.
    if ($requestUri !== '' && $requestUri[0] === '/') {
        $_SESSION['redirect_after_login'] = $requestUri;
    }
    // Defect melden zonder inloggen (alleen als de superadmin dat aanzet): een keuzescherm
    // zonder enig gegeven van het apparaat.
    $scanId = (int)($_GET['id'] ?? 0);
    if (!$scanId && is_string($_GET['asset'] ?? null)) {
        $scanId = (int)(queryOne("SELECT id FROM assets WHERE asset_number = ?", [trim($_GET['asset'])])['id'] ?? 0);
    }
    if (!empty(serviceSettings()['public_reports'])) {
        ?><!DOCTYPE html>
<html lang="nl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex"><title>AssetTrack</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css"><style>body{background:#f0f4f8;font-family:system-ui,sans-serif;margin:0}.wrap{max-width:420px;margin:0 auto;padding:40px 16px;display:grid;gap:12px}.btn{justify-content:center;padding:16px;font-size:1rem}</style></head>
<body><div class="wrap"><h1 style="font-size:1.3rem;text-align:center;">Wat wil je doen?</h1>
<a class="btn btn-primary" href="<?= BASE_URL ?>/modules/issues/report.php?id=<?= $scanId ?>">🛠️ Defect melden</a>
<a class="btn btn-secondary" href="<?= BASE_URL ?>/index.php">Inloggen</a></div></body></html><?php
        exit;
    }
    header('Location: ' . BASE_URL . '/index.php');
    exit;
}

$asset = null;
$error = null;
$id = (int)($_GET['id'] ?? 0);
$assetNumber = trim($_GET['asset'] ?? '');

if ($id > 0) {
    $asset = getAssetById($id);
} elseif ($assetNumber !== '') {
    $asset = queryOne(
        "SELECT a.*, l.name as location_name, o.name as org_name
         FROM assets a
         LEFT JOIN locations l ON a.location_id = l.id
         LEFT JOIN organisations o ON l.organisation_id = o.id
         WHERE a.asset_number = ?",
        [$assetNumber]
    );
}

if (!$asset) {
    $error = 'Asset niet gevonden.';
} elseif (!hasPermission('view_assets') || !canViewAsset($asset)) {
    $asset = null;
    $error = 'Dit asset hoort bij een locatie waar u geen toegang toe heeft.';
}

$canEdit = $asset && hasPermission('edit_assets') && canEditAsset($asset);
$showPhotos = isLoggedIn() && $asset && !empty(getAssetImages($asset['id']));
$assetTitle = $asset['asset_number'] ?? 'AssetTrack';
?><!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= htmlspecialchars($assetTitle) ?> — AssetTrack Scan</title>
    <meta name="theme-color" content="#1a2332">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css">
    <style>
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #f8fafc; color: #1f2937; }
        .mobile-shell { min-height: 100vh; display: flex; flex-direction: column; }
        .topbar { background: #1a2332; color: white; padding: 16px 18px; display: flex; align-items: center; justify-content: space-between; }
        .topbar a { color: white; text-decoration: none; font-weight: 600; }
        /* BUG (2026-09-08): deze pagina laadt ook de gedeelde assets/css/style.css,
           die een algemene "main { max-width:1280px; margin:0 auto; }"-regel
           bevat. Omdat <main class="content"> hier ook een <main>-element is,
           gold die regel ONGEWILD ook hier -- en door dezelfde flex/auto-marge
           eigenaardigheid als bij Instellingen/Rapporten kromp de content op
           mobiel terug naar een smal kolommetje met veel witruimte ernaast,
           i.p.v. de volle telefoonbreedte te gebruiken. Expliciet override: op
           mobiel/telefoonbreedte vult .content de volle breedte; op een breder
           scherm (iemand opent de scanlink toevallig op een laptop) blijft het
           net als een telefoonkaart gecentreerd i.p.v. eindeloos breed uit te
           rekken. */
        .content { width: 100%; max-width: 480px; margin: 0 auto; padding: 20px; flex: 1; }
        .card { background: white; border-radius: 18px; box-shadow: 0 10px 30px rgba(15,23,42,0.08); padding: 20px; margin-bottom: 18px; }
        .status-badge { display: inline-flex; padding: 10px 14px; border-radius: 999px; font-weight: 700; color: white; margin-bottom: 18px; }
        .status-In\ gebruik { background: #10b981; }
        .status-Beschikbaar { background: #3b82f6; }
        .status-In\ reparatie { background: #f59e0b; }
        .status-Buiten\ gebruik { background: #ef4444; }
        .status-Afgevoerd { background: #6b7280; }
        .field-row { display: grid; gap: 6px; margin-bottom: 14px; }
        .field-label { color: #6b7280; font-size: 0.85rem; }
        .field-value { font-size: 1.05rem; font-weight: 600; }
        .button-row { display: grid; gap: 12px; margin-top: 18px; }
        .btn-mobile { display: inline-flex; justify-content: center; align-items: center; padding: 14px; border-radius: 14px; text-decoration: none; color: white; font-weight: 700; }
        .btn-primary { background: #2563eb; }
        .btn-secondary { background: #4b5563; }
        .link-small { display: block; text-align: center; margin-top: 12px; color: #2563eb; text-decoration: none; font-weight: 600; }
        .error-card { background: #fef2f2; color: #991b1b; }
    </style>
</head>
<body>
<div class="mobile-shell">
    <header class="topbar">
        <div><strong>AssetTrack</strong></div>
        <div>
            <?php if (isLoggedIn()): ?>
                <a href="<?= BASE_URL ?>/logout.php">Uitloggen</a>
            <?php else: ?>
                <a href="<?= BASE_URL ?>/index.php">Inloggen</a>
            <?php endif; ?>
        </div>
    </header>
    <main class="content">
        <?php if ($error): ?>
            <div class="card error-card">
                <h2>Fout</h2>
                <p><?= htmlspecialchars($error) ?></p>
                <a href="<?= BASE_URL ?>/modules/assets/" class="btn-mobile btn-secondary">Naar overzicht</a>
            </div>
        <?php else: ?>
            <div class="card">
                <?php
                $statusColors = [
                    'In gebruik'     => '#10b981',
                    'Beschikbaar'    => '#3b82f6',
                    'In reparatie'   => '#f59e0b',
                    'Buiten gebruik' => '#ef4444',
                    'Afgevoerd'      => '#6b7280',
                ];
                $statusColor = $statusColors[$asset['status'] ?? ''] ?? '#6b7280';
                ?>
                <div class="status-badge" style="background:<?= $statusColor ?>;">
                    <?= htmlspecialchars($asset['status'] ?: 'Beschikbaar') ?>
                </div>
                <div class="field-row">
                    <div class="field-label">Assetnummer</div>
                    <div class="field-value"><?= htmlspecialchars($asset['asset_number'] ?? '-') ?></div>
                </div>
                <div class="field-row">
                    <div class="field-label">Merk</div>
                    <div class="field-value"><?= htmlspecialchars($asset['brand'] ?: '-') ?></div>
                </div>
                <div class="field-row">
                    <div class="field-label">Model</div>
                    <div class="field-value"><?= htmlspecialchars($asset['model'] ?: '-') ?></div>
                </div>
                <div class="field-row">
                    <div class="field-label">Ruimte</div>
                    <div class="field-value"><?= htmlspecialchars($asset['room'] ?: '-') ?></div>
                </div>
                <div class="field-row">
                    <div class="field-label">Locatie</div>
                    <div class="field-value"><?= htmlspecialchars($asset['location_name'] ?: '-') ?></div>
                </div>
                <?php if (isLoggedIn()): ?>
                <div class="field-row">
                    <div class="field-label">In gebruik bij</div>
                    <div class="field-value"><?= htmlspecialchars($asset['assigned_to'] ?: '-') ?></div>
                </div>
                <?php endif; ?>
                <div class="button-row">
                    <?php if ($canEdit): ?>
                        <a href="<?= BASE_URL ?>/modules/assets/edit.php?id=<?= $asset['id'] ?>" class="btn-mobile btn-primary">Bewerken</a>
                    <?php endif; ?>
                    <?php $loan = getActiveLoan((int)$asset['id']); if (hasPermission('manage_loans') && canEditAsset($asset)): ?>
                        <?php if ($loan): ?><a href="<?= BASE_URL ?>/modules/loans/return.php?id=<?= (int)$loan['id'] ?>" class="btn-mobile btn-primary">↩️ Innemen</a>
                        <?php elseif (in_array($asset['status'], LOAN_FROM_STATUSES, true)): ?><a href="<?= BASE_URL ?>/modules/loans/loan.php?asset=<?= $asset['id'] ?>" class="btn-mobile btn-primary">🔁 Uitlenen</a><?php endif; ?>
                    <?php endif; ?>
                    <a href="<?= BASE_URL ?>/modules/issues/report.php?id=<?= $asset['id'] ?>" class="btn-mobile btn-secondary">🛠️ Defect melden</a>
                    <?php if ($showPhotos): ?>
                        <a href="<?= BASE_URL ?>/modules/assets/view.php?id=<?= $asset['id'] ?>" class="btn-mobile btn-secondary">Foto&apos;s bekijken</a>
                    <?php endif; ?>
                    <a href="<?= BASE_URL ?>/modules/assets/" class="btn-mobile btn-secondary">Naar volledig overzicht</a>
                </div>
            </div>
        <?php endif; ?>
    </main>
</div>
</body>
</html>
