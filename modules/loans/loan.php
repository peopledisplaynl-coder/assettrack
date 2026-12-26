<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/service.php';
requireLogin();
requirePermission('manage_loans');
$asset = getAssetById((int)($_GET['asset'] ?? 0));
if (!$asset || !canEditAsset($asset)) denyAccess('Dit apparaat bestaat niet of hoort bij een locatie waar u geen bewerkrechten voor heeft.');

$blocker = loanBlocker($asset);
$terms   = trim((string)(serviceSettings()['loan_terms'] ?? ''));
$errors  = [];
$form    = ['borrower' => '', 'due_date' => '', 'note' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($form as $k => $v) $form[$k] = trim((string)($_POST[$k] ?? ''));
    $signature = (string)($_POST['signature'] ?? '');
    $clean     = $signature !== '' ? cleanSignature($signature) : null;
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) $errors[] = 'Ongeldige CSRF token.';
    if ($blocker) $errors[] = $blocker;
    if ($form['borrower'] === '' || mb_strlen($form['borrower']) > 255) $errors[] = 'Vul in aan wie u het apparaat uitleent.';
    if ($form['due_date'] !== '') {
        $due = parseImportDate($form['due_date']);
        if ($due === null) $errors[] = 'De inleverdatum is geen geldige datum.';
        elseif ($due < date('Y-m-d')) $errors[] = 'De inleverdatum ligt in het verleden.';
    }
    if ($signature !== '' && $clean === null) $errors[] = 'De handtekening kon niet worden gelezen. Teken opnieuw.';
    if ($terms !== '' && !isset($_POST['agreed'])) $errors[] = 'Vink aan dat de ontvanger akkoord gaat met de voorwaarden.';
    if (!$errors) {
        $id = loanAsset((int)$asset['id'], $form['borrower'], $due ?? null, $form['note'] !== '' ? mb_substr($form['note'], 0, 500) : null, $clean);
        if ($id) {
            header('Location: ' . BASE_URL . '/modules/loans/receipt.php?id=' . $id . '&new=1');
            exit;
        }
        $errors[] = 'Dit apparaat is zojuist door iemand anders uitgeleend.';
    }
}
$pageTitle = 'Uitlenen';
include __DIR__ . '/../../templates/header.php';
?>
<div style="max-width:640px;margin:0 auto;">
<div class="page-header">
    <div><h1>Uitlenen</h1><p style="color:#6b7280;margin-top:4px;"><strong><?= htmlspecialchars($asset['asset_number']) ?></strong> <?= htmlspecialchars(trim($asset['brand'] . ' ' . $asset['model'])) ?></p></div>
    <a href="<?= BASE_URL ?>/modules/loans/" class="btn btn-secondary">← Naar uitleen</a>
</div>
<?php foreach ($errors ?: array_filter([$blocker]) as $e): ?><div class="alert alert-danger"><?= htmlspecialchars($e) ?></div><?php endforeach; ?>
<?php if (!$blocker): ?>
<form method="POST" class="card" id="loanForm"><div class="card-body">
    <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
    <input type="hidden" name="signature" id="signature">
    <div class="form-group"><label for="borrower">Aan wie *</label>
        <input type="text" name="borrower" id="borrower" class="form-control" required maxlength="255" value="<?= htmlspecialchars($form['borrower']) ?>" autocomplete="off">
        <small style="color:#6b7280;">Voor leerlingen is een groep of leerlingnummer genoeg; een volledige naam is meestal niet nodig.</small></div>
    <?php if ($asset['assigned_to']): ?><p style="font-size:0.85rem;color:#92400e;margin-bottom:16px;">Staat nu op naam van <strong><?= htmlspecialchars($asset['assigned_to']) ?></strong>. Na het innemen komt dat vanzelf terug.</p><?php endif; ?>
    <div class="form-group"><label for="due">Terug op</label>
        <input type="date" name="due_date" id="due" class="form-control" min="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars($form['due_date']) ?>">
        <small style="color:#6b7280;">Mag leeg blijven als er geen vaste datum is.</small></div>
    <div class="form-group"><label for="note">Opmerking</label>
        <input type="text" name="note" id="note" class="form-control" maxlength="500" value="<?= htmlspecialchars($form['note']) ?>" placeholder="bijv. inclusief lader en hoes"></div>
    <?php if ($terms !== ''): ?>
    <div class="form-group"><label>Voorwaarden</label>
        <div style="background:#f8fafc;border:1px solid #e5e7eb;border-radius:8px;padding:12px;max-height:180px;overflow:auto;font-size:0.9rem;"><?= nl2br(htmlspecialchars($terms)) ?></div>
        <label style="margin-top:8px;"><input type="checkbox" name="agreed" value="1" required> De ontvanger gaat akkoord met de voorwaarden</label></div>
    <?php endif; ?>
    <details style="margin-bottom:18px;"><summary style="cursor:pointer;">Handtekening op het scherm (mag ook later op papier)</summary>
        <canvas id="pad" width="580" height="180" style="width:100%;height:180px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;touch-action:none;margin-top:8px;"></canvas>
        <button type="button" class="btn btn-sm btn-secondary" id="padClear">Wissen</button></details>
    <button type="submit" class="btn btn-primary">Uitlenen</button>
</div></form>
<script>
(function () {
    const pad = document.getElementById('pad'), ctx = pad.getContext('2d'); let drawing = false, used = false;
    ctx.lineWidth = 2.5; ctx.lineCap = 'round'; ctx.strokeStyle = '#0f172a';
    const at = (e) => { const r = pad.getBoundingClientRect(); return [(e.clientX - r.left) * pad.width / r.width, (e.clientY - r.top) * pad.height / r.height]; };
    pad.addEventListener('pointerdown', (e) => { drawing = true; used = true; pad.setPointerCapture(e.pointerId); ctx.beginPath(); ctx.moveTo(...at(e)); });
    pad.addEventListener('pointermove', (e) => { if (drawing) { ctx.lineTo(...at(e)); ctx.stroke(); } });
    ['pointerup', 'pointercancel'].forEach((n) => pad.addEventListener(n, () => { drawing = false; }));
    document.getElementById('padClear').addEventListener('click', () => { ctx.clearRect(0, 0, pad.width, pad.height); used = false; });
    document.getElementById('loanForm').addEventListener('submit', () => { document.getElementById('signature').value = used ? pad.toDataURL('image/png') : ''; });
})();
</script>
<?php endif; ?>
</div>
<?php include __DIR__ . '/../../templates/footer.php'; ?>
