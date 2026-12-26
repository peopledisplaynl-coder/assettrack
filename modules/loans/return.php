<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/service.php';
requireLogin();
requirePermission('manage_loans');
$loan  = getLoan((int)($_GET['id'] ?? 0));
$asset = $loan ? getAssetById((int)$loan['asset_id']) : null;
if (!$asset || !canEditAsset($asset)) denyAccess('Deze uitlening bestaat niet of hoort bij een locatie waar u geen bewerkrechten voor heeft.');
if ($loan['returned_at']) {
    header('Location: ' . BASE_URL . '/modules/loans/?success=' . urlencode($asset['asset_number'] . ' was al ingenomen.'));
    exit;
}
// Went into repair during the loan? Then it stays there unless chosen otherwise.
$choices = array_values(array_unique(array_filter([$asset['status'] === 'In reparatie' ? 'In reparatie' : null, $loan['prev_status'] ?: 'Beschikbaar', 'Beschikbaar', 'In gebruik'])));
$errors  = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $status = (string)($_POST['status'] ?? '');
    $note   = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 500);
    $defect = isset($_POST['defect']);
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) $errors[] = 'Ongeldige CSRF token.';
    if (!in_array($status, $choices, true)) $errors[] = 'Kies een geldige status.';
    if ($defect && $note === '') $errors[] = 'Omschrijf bij Opmerking wat er kapot is.';
    if (!$errors) {
        $message = $asset['asset_number'] . ' is ingenomen.';
        if (returnLoan($loan, $status, $note !== '' ? $note : null) && $defect) {
            createIssue((int)$asset['id'], $note, getUserId(), null);
            $message .= ' Het defect staat bij Meldingen.';
        }
        header('Location: ' . BASE_URL . '/modules/loans/?success=' . urlencode($message));
        exit;
    }
}
$pageTitle = 'Innemen';
include __DIR__ . '/../../templates/header.php';
?>
<div style="max-width:640px;margin:0 auto;">
<div class="page-header">
    <div><h1>Innemen</h1><p style="color:#6b7280;margin-top:4px;"><strong><?= htmlspecialchars($asset['asset_number']) ?></strong> <?= htmlspecialchars(trim($asset['brand'] . ' ' . $asset['model'])) ?></p></div>
    <a href="<?= BASE_URL ?>/modules/loans/" class="btn btn-secondary">← Naar uitleen</a>
</div>
<?php foreach ($errors as $e): ?><div class="alert alert-danger"><?= htmlspecialchars($e) ?></div><?php endforeach; ?>
<form method="POST" class="card"><div class="card-body">
    <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
    <p>Uitgeleend aan <strong><?= htmlspecialchars($loan['borrower']) ?></strong> op <?= formatDate($loan['loaned_at']) ?><?= $loan['due_date'] ? ', terug op ' . formatDate($loan['due_date']) : '' ?>.
        <?php if (loanIsLate($loan)): ?><span class="badge badge-danger">Te laat</span><?php endif; ?></p>
    <?php if ($loan['note']): ?><p style="color:#6b7280;">Bij uitgifte genoteerd: <?= htmlspecialchars($loan['note']) ?></p><?php endif; ?>
    <div class="form-group"><label for="status">Status na inname</label>
        <select name="status" id="status" class="form-control"><?php foreach ($choices as $c): ?><option <?= ($_POST['status'] ?? $choices[0]) === $c ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option><?php endforeach; ?></select></div>
    <div class="form-group"><label for="note">Opmerking</label>
        <input type="text" name="note" id="note" class="form-control" maxlength="500" value="<?= htmlspecialchars((string)($_POST['note'] ?? '')) ?>" placeholder="bijv. compleet en onbeschadigd"></div>
    <div class="form-group"><label><input type="checkbox" name="defect" value="1" <?= isset($_POST['defect']) ? 'checked' : '' ?>> Er is iets kapot, maak er een melding van</label></div>
    <button type="submit" class="btn btn-primary">Innemen</button>
</div></form>
</div>
<?php include __DIR__ . '/../../templates/footer.php'; ?>
