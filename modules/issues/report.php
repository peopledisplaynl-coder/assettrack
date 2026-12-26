<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/service.php';

/*
 * Report a fault, reached by scanning the label. Works without logging in when the
 * superadmin allows that. Then this page shows NOTHING about the asset, and gives the
 * same answer whether the asset exists or not.
 */
$loggedIn = isLoggedIn();
$public   = !$loggedIn;
if ($public && empty(serviceSettings()['public_reports'])) requireLogin();

$assetId = (int)($_GET['id'] ?? 0);
$asset   = getAssetById($assetId);
if (!$public) {
    requirePermission('view_assets');
    if (!$asset || !canViewAsset($asset)) denyAccess('Dit apparaat bestaat niet of hoort bij een locatie waar u geen toegang toe heeft.');
}
$errors = [];
$done   = false;
$text   = trim((string)($_POST['description'] ?? ''));
$name   = trim((string)($_POST['name'] ?? ''));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) $errors[] = 'De pagina was verlopen. Verstuur de melding nog een keer.';
    if (mb_strlen($text) < 5) $errors[] = 'Omschrijf kort wat er aan de hand is.';
    if (!$errors) {
        if (!$public) {
            $id = createIssue($assetId, $text, getUserId(), null);
            header('Location: ' . BASE_URL . '/modules/assets/view.php?id=' . $assetId . '&reported=' . $id . '#meldingen');
            exit;
        }
        // Honeypot: people do not see the field "website", form robots fill it in.
        if (($_POST['website'] ?? '') === '' && $asset && $asset['status'] !== 'Afgevoerd' && publicReportAllowed($assetId)) {
            createIssue($assetId, $text, null, $name !== '' ? $name : null);
        }
        $done = true;
    }
}
?><!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex">
<title>Defect melden</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../../assets/css/style.css') ?>">
<style>body{background:#f0f4f8;font-family:system-ui,-apple-system,'Segoe UI',sans-serif;margin:0} .wrap{max-width:480px;margin:0 auto;padding:24px 16px} .btn{justify-content:center} .hp{position:absolute;left:-5000px}</style>
</head>
<body><div class="wrap">
<div class="card"><div class="card-body">
<?php if ($done): ?>
    <h1 style="font-size:1.3rem;margin-top:0;">Bedankt!</h1>
    <p>Je melding is verstuurd. Je kunt deze pagina sluiten.</p>
<?php else: ?>
    <h1 style="font-size:1.3rem;margin-top:0;">Defect melden</h1>
    <p style="color:#4b5563;"><?= $public ? 'Wat is er aan de hand met dit apparaat?' : '<strong>' . htmlspecialchars($asset['asset_number']) . '</strong> ' . htmlspecialchars(trim($asset['brand'] . ' ' . $asset['model'])) ?></p>
    <?php foreach ($errors as $e): ?><div class="alert alert-danger"><?= htmlspecialchars($e) ?></div><?php endforeach; ?>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
        <div class="form-group"><label for="d">Wat is er kapot?</label>
            <textarea name="description" id="d" class="form-control" rows="5" maxlength="2000" required placeholder="bijv. het scherm blijft zwart"><?= htmlspecialchars($text) ?></textarea></div>
        <?php if ($public): ?>
        <div class="form-group"><label for="n">Je naam of groep (mag leeg blijven)</label><input type="text" name="name" id="n" class="form-control" maxlength="100" value="<?= htmlspecialchars($name) ?>"></div>
        <div class="hp" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary" style="width:100%;">Melding versturen</button>
    </form>
    <?php if (!$public): ?><p style="margin:14px 0 0;"><a href="<?= BASE_URL ?>/modules/assets/view.php?id=<?= $assetId ?>">← Terug naar het apparaat</a></p><?php endif; ?>
<?php endif; ?>
</div></div>
</div></body></html>
