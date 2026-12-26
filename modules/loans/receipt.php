<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/service.php';
requireLogin();
requirePermission('manage_loans');
$loan  = getLoan((int)($_GET['id'] ?? 0));
$asset = $loan ? getAssetById((int)$loan['asset_id']) : null;
if (!$asset || !canViewAsset($asset)) denyAccess('Deze uitlening bestaat niet of hoort bij een locatie waar u geen toegang toe heeft.');
$settings = serviceSettings();
$terms    = trim((string)$settings['loan_terms']);
$pageTitle = 'Uitleenformulier ' . $asset['asset_number'];
include __DIR__ . '/../../templates/header.php';
?>
<style>
.receipt { max-width: 720px; margin: 0 auto; }
.receipt dl { display: grid; grid-template-columns: 170px 1fr; gap: 8px 16px; margin: 0 0 20px; }
.receipt dt { color: #6b7280; } .receipt dd { margin: 0; font-weight: 600; overflow-wrap: anywhere; }
.receipt .signs { display: grid; grid-template-columns: 1fr 1fr; gap: 30px; margin-top: 30px; }
.receipt .line { border-bottom: 1px solid #1f2937; height: 90px; display: flex; align-items: flex-end; }
@media (max-width: 480px) { .receipt dl { grid-template-columns: 110px 1fr; } }
@media print { .no-print, footer, .demo-strip { display: none !important; } .receipt .card { border: 0; } main { padding: 0; } }
</style>
<div class="receipt">
<?php if (isset($_GET['new'])): ?><div class="alert alert-success no-print"><?= htmlspecialchars($asset['asset_number']) ?> is uitgeleend aan <?= htmlspecialchars($loan['borrower']) ?>.</div><?php endif; ?>
<div class="no-print" style="display:flex;gap:10px;margin-bottom:16px;flex-wrap:wrap;">
    <button type="button" class="btn btn-primary" onclick="window.print()">Afdrukken</button>
    <a href="<?= BASE_URL ?>/modules/loans/" class="btn btn-secondary">← Naar uitleen</a>
</div>
<div class="card"><div class="card-body" style="padding:30px;">
    <h1 style="margin-top:0;">Uitleenformulier</h1>
    <p style="color:#6b7280;margin-bottom:20px;"><?= htmlspecialchars($asset['org_name'] . ', ' . $asset['location_name']) ?></p>
    <dl>
        <dt>Apparaat</dt><dd><?= htmlspecialchars(trim($asset['brand'] . ' ' . $asset['model'])) ?></dd>
        <dt>Assetnummer</dt><dd><?= htmlspecialchars($asset['asset_number']) ?></dd>
        <?php if ($asset['serial_number']): ?><dt>Serienummer</dt><dd><?= htmlspecialchars($asset['serial_number']) ?></dd><?php endif; ?>
        <dt>Uitgeleend aan</dt><dd><?= htmlspecialchars($loan['borrower']) ?></dd>
        <dt>Uitgeleend op</dt><dd><?= formatDate($loan['loaned_at']) ?><?= $loan['loaned_name'] ? ' door ' . htmlspecialchars($loan['loaned_name']) : '' ?></dd>
        <dt>Terug op</dt><dd><?= $loan['due_date'] ? formatDate($loan['due_date']) : 'geen vaste datum' ?></dd>
        <?php if ($loan['note']): ?><dt>Opmerking</dt><dd><?= htmlspecialchars($loan['note']) ?></dd><?php endif; ?>
        <?php if ($loan['returned_at']): ?><dt>Ingeleverd op</dt><dd><?= formatDate($loan['returned_at']) ?></dd><?php endif; ?>
    </dl>
    <?php if ($terms !== ''): ?><h3>Voorwaarden</h3><p style="font-size:0.9rem;line-height:1.6;"><?= nl2br(htmlspecialchars($terms)) ?></p><?php endif; ?>
    <?php if (!$loan['returned_at']): ?>
    <div class="signs">
        <div>Handtekening ontvanger<div class="line"><?php if ($loan['signature']): ?><img src="data:image/png;base64,<?= htmlspecialchars($loan['signature']) ?>" alt="Handtekening" style="max-width:100%;max-height:85px;"><?php endif; ?></div></div>
        <div>Handtekening school<div class="line"></div></div>
    </div>
    <?php endif; ?>
</div></div>
</div>
<?php include __DIR__ . '/../../templates/footer.php'; ?>
