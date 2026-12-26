<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/service.php';
requireLogin();
if (getRole() !== 'superadmin') denyAccess('Alleen een superadmin kan dit instellen.');
$errors = [];
$saved  = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Ongeldige CSRF token.';
    } else {
        $terms = mb_substr(trim((string)($_POST['loan_terms'] ?? '')), 0, 10000);
        execute("UPDATE companies SET loan_terms = ?, public_reports = ?, issue_notify = ? WHERE id = ?",
            [$terms !== '' ? $terms : null, isset($_POST['public_reports']) ? 1 : 0, isset($_POST['issue_notify']) ? 1 : 0, serviceSettings()['id']]);
        logAudit('UPDATE', 'service', 0, null, ['public_reports' => isset($_POST['public_reports'])]);
        $saved = true;
    }
}
require_once __DIR__ . '/../../includes/reminders.php';
$s = rememberAppUrl(serviceSettings());
$hasRecipients = (bool)reminderRecipients($s);
$pageTitle = 'Uitleen en meldingen';
include __DIR__ . '/../../templates/header.php';
?>
<div class="page-header"><h1>🔁 Uitleen en meldingen</h1><a href="<?= BASE_URL ?>/modules/settings/" class="btn btn-secondary">← Terug</a></div>
<?php if ($saved): ?><div class="alert alert-success">Opgeslagen.</div><?php endif; ?>
<?php foreach ($errors as $e): ?><div class="alert alert-danger"><?= htmlspecialchars($e) ?></div><?php endforeach; ?>
<form method="POST" class="card" style="max-width:760px;"><div class="card-body">
    <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
    <h3 style="margin-top:0;">Defect melden</h3>
    <div class="form-group"><label><input type="checkbox" name="public_reports" value="1" <?= $s['public_reports'] ? 'checked' : '' ?>> Melden zonder inloggen</label>
        <small style="color:#6b7280;display:block;">Wie het label met een telefoon scant, kan dan een defect melden zonder account. Gegevens van het apparaat blijven verborgen.</small></div>
    <div class="form-group"><label><input type="checkbox" name="issue_notify" value="1" <?= $s['issue_notify'] ? 'checked' : '' ?>> Mail sturen bij een nieuwe melding</label>
        <small style="color:#6b7280;display:block;">Gaat naar de ontvangers bij <a href="<?= BASE_URL ?>/modules/settings/reminders.php">Herinneringen</a>, per school.<?= $hasRecipients ? '' : ' <strong>Daar zijn nog geen ontvangers ingevuld.</strong>' ?></small></div>
    <h3>Uitlenen</h3>
    <div class="form-group"><label for="terms">Voorwaarden op het uitleenformulier (mag leeg blijven)</label>
        <textarea name="loan_terms" id="terms" class="form-control" rows="7" maxlength="10000" placeholder="bijv. De ontvanger gaat zorgvuldig met het apparaat om en meldt schade direct."><?= htmlspecialchars((string)$s['loan_terms']) ?></textarea></div>
    <button type="submit" class="btn btn-primary">Opslaan</button>
</div></form>
<?php include __DIR__ . '/../../templates/footer.php'; ?>
