<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/service.php';
requireLogin();
requirePermission('view_assets');
$issue = getIssue((int)($_GET['id'] ?? 0));
$asset = $issue ? getAssetById((int)$issue['asset_id']) : null;
if (!$asset || !canViewAsset($asset)) denyAccess('Deze melding bestaat niet of hoort bij een locatie waar u geen toegang toe heeft.');
$mayEdit = hasPermission('edit_assets') && canEditAsset($asset);
$errors  = [];
$form    = ['status' => $issue['status'], 'supplier' => $issue['supplier'], 'work_notes' => $issue['work_notes'],
            'cost' => $issue['cost'] !== null ? number_format((float)$issue['cost'], 2, ',', '') : ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$mayEdit) denyAccess('U heeft geen bewerkrechten voor dit apparaat.');
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Ongeldige CSRF token.';
    } elseif (($_POST['action'] ?? '') === 'delete') {
        if ($issue['status'] === 'repair') {
            $errors[] = 'Zet de melding eerst op Opgelost, dan krijgt het apparaat zijn oude status terug.';
        } else {
            execute("DELETE FROM asset_issues WHERE id = ?", [$issue['id']]);
            logAudit('ISSUE_DELETE', 'assets', (int)$asset['id'], ['issue_id' => $issue['id']], null);
            header('Location: ' . BASE_URL . '/modules/issues/?success=' . urlencode('Melding verwijderd.'));
            exit;
        }
    } else {
        foreach ($form as $k => $v) $form[$k] = trim((string)($_POST[$k] ?? ''));
        $cost = $form['cost'] !== '' ? parseAmount($form['cost']) : null;
        if (!isset(ISSUE_STATUSES[$form['status']])) $errors[] = 'Kies een geldige status.';
        if ($form['cost'] !== '' && $cost === null) $errors[] = 'De kosten zijn geen geldig bedrag, bijvoorbeeld 45,50.';
        if (!$errors) {
            updateIssue($issue, $form['status'], $form['supplier'] !== '' ? mb_substr($form['supplier'], 0, 255) : null, $cost,
                $form['work_notes'] !== '' ? mb_substr($form['work_notes'], 0, 5000) : null, isset($_POST['sync']));
            header('Location: ' . BASE_URL . '/modules/issues/issue.php?id=' . $issue['id'] . '&success=1');
            exit;
        }
    }
}
$pageTitle = 'Melding ' . $asset['asset_number'];
include __DIR__ . '/../../templates/header.php';
?>
<div class="page-header">
    <div><h1>Melding</h1><p style="margin-top:4px;"><a href="<?= BASE_URL ?>/modules/assets/view.php?id=<?= (int)$asset['id'] ?>"><strong><?= htmlspecialchars($asset['asset_number']) ?></strong> <?= htmlspecialchars(trim($asset['brand'] . ' ' . $asset['model'])) ?></a>
        <span style="color:#6b7280;">· <?= htmlspecialchars($asset['location_name'] . ($asset['room'] ? ', ' . $asset['room'] : '')) ?></span></p></div>
    <a href="<?= BASE_URL ?>/modules/issues/?show=<?= $issue['status'] ?>" class="btn btn-secondary">← Naar meldingen</a>
</div>
<?php if (isset($_GET['success'])): ?><div class="alert alert-success">Opgeslagen.</div><?php endif; ?>
<?php foreach ($errors as $e): ?><div class="alert alert-danger"><?= htmlspecialchars($e) ?></div><?php endforeach; ?>
<div class="layout-side" style="--side:320px;">
    <div class="card"><div class="card-body">
        <p style="white-space:pre-wrap;overflow-wrap:anywhere;font-size:1.05rem;margin:0 0 20px;"><?= htmlspecialchars($issue['description']) ?></p>
        <?php if ($mayEdit): ?>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
            <div class="form-group"><label for="iStatus">Status</label>
                <select name="status" id="iStatus" class="form-control"><?php foreach (ISSUE_STATUSES as $k => $l): ?><option value="<?= $k ?>" <?= $form['status'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
                <label style="margin-top:8px;font-weight:normal;"><input type="checkbox" name="sync" value="1" checked> Status van het apparaat laten meelopen</label></div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;">
                <div class="form-group"><label for="iSupplier">Reparateur</label><input type="text" name="supplier" id="iSupplier" class="form-control" maxlength="255" value="<?= htmlspecialchars((string)$form['supplier']) ?>"></div>
                <div class="form-group"><label for="iCost">Kosten (€)</label><input type="text" name="cost" id="iCost" class="form-control" inputmode="decimal" value="<?= htmlspecialchars($form['cost']) ?>" placeholder="45,50"></div>
            </div>
            <div class="form-group"><label for="iNotes">Wat is er gedaan?</label><textarea name="work_notes" id="iNotes" class="form-control" rows="4" maxlength="5000"><?= htmlspecialchars((string)$form['work_notes']) ?></textarea></div>
            <button type="submit" class="btn btn-primary">Opslaan</button>
        </form>
        <?php elseif ($issue['work_notes']): ?><h3>Wat is er gedaan?</h3><p style="white-space:pre-wrap;"><?= htmlspecialchars($issue['work_notes']) ?></p><?php endif; ?>
    </div></div>
    <div class="card"><div class="card-body">
        <p><?= issueBadge($issue['status']) ?></p>
        <p style="margin:12px 0;">Gemeld op <?= formatDateTime($issue['created_at']) ?><br>door <?= htmlspecialchars($issue['user_name'] ?: ($issue['reporter_name'] ?: 'onbekend')) ?><?= $issue['reported_by'] ? '' : ' (niet ingelogd)' ?></p>
        <?php if ($issue['resolved_at']): ?><p style="margin:12px 0;">Opgelost op <?= formatDateTime($issue['resolved_at']) ?><?= $issue['resolved_name'] ? '<br>door ' . htmlspecialchars($issue['resolved_name']) : '' ?></p><?php endif; ?>
        <p style="margin:12px 0;">Apparaat staat nu op: <strong><?= htmlspecialchars($asset['status']) ?></strong></p>
        <?php if ($mayEdit): ?>
        <form method="POST" onsubmit="return confirm('Deze melding verwijderen?')"><input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>"><input type="hidden" name="action" value="delete">
            <button type="submit" class="btn btn-sm btn-secondary">Melding verwijderen</button></form>
        <?php endif; ?>
    </div></div>
</div>
<?php include __DIR__ . '/../../templates/footer.php'; ?>
