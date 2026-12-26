<?php
/**
 * Dashboard page for AssetTrack
 */

require_once 'includes/db.php';
require_once 'includes/auth.php';
require_once 'includes/functions.php';
require_once 'includes/service.php';

requireLogin();
requireLocation();

$stats = getDashboardStats();
$recentActivity = getRecentActivity(10);

// Get current location info
$currentLocationId = getLocationId();
$currentLocation = null;
if ($currentLocationId) {
    $currentLocation = queryOne(
        "SELECT l.*, o.name as org_name FROM locations l
         JOIN organisations o ON l.organisation_id = o.id
         WHERE l.id = ?",
        [$currentLocationId]
    );
}

// Tegels linken naar het rapport met precies deze apparaten. Wie geen rapporten mag zien,
// krijgt bij de statustegels de gefilterde assetlijst.
$tileLocation = getRole() === 'superadmin' ? '' : (string)$currentLocationId;
$tileUrl = fn(array $q) => hasPermission('view_reports')
    ? BASE_URL . '/modules/reports/generate.php?' . http_build_query($q + ['location_id' => $tileLocation])
    : ($q['type'] === 'all' && hasPermission('view_assets')
        ? BASE_URL . '/modules/assets/?' . http_build_query(['status' => $q['status'] ?? '']) : null);
$tileTag = function (string $class, ?string $url) use (&$tileEnd): string {
    $tileEnd = $url ? '</a>' : '</div>';
    return $url ? '<a class="' . $class . '" href="' . htmlspecialchars($url) . '">' : '<div class="' . $class . '">';
};

$pageTitle = 'Dashboard';
include 'templates/header.php';
?>

<div class="page-header">
    <div>
        <h1>Dashboard</h1>
        <p>Welkom terug, <?php echo htmlspecialchars(getCurrentUsername()); ?>!</p>
        <?php if ($currentLocation): ?>
        <p style="color: #64748b; margin-top: 2px;">
            📍 <?php echo htmlspecialchars($currentLocation['org_name'] . ' - ' . $currentLocation['name']); ?>
        </p>
        <?php endif; ?>
    </div>
</div>

<div class="dashboard-grid">
    <!-- Total Assets -->
    <?= $tileTag('stat-card', $tileUrl(['type' => 'all'])) ?>
        <div class="stat-icon">📦</div>
        <div class="stat-content">
            <h3><?php echo number_format($stats['total_assets']); ?></h3>
            <p>Totaal Assets</p>
        </div>
    <?= $tileEnd ?>

    <!-- Assets by Status -->
    <?php foreach (getAssetStatuses() as $status => $label): ?>
        <?= $tileTag('stat-card', $tileUrl(['type' => 'all', 'status' => $status])) ?>
            <div class="stat-icon">
                <?php
                $icons = [
                    'In gebruik' => '✅',
                    'Beschikbaar' => '📦',
                    'In reparatie' => '🔧',
                    'Buiten gebruik' => '❌',
                    'Afgevoerd' => '🗑️'
                ];
                echo $icons[$status] ?? '📦';
                ?>
            </div>
            <div class="stat-content">
                <h3><?php echo number_format($stats['assets_by_status'][$status] ?? 0); ?></h3>
                <p><?php echo htmlspecialchars($label); ?></p>
            </div>
        <?= $tileEnd ?>
    <?php endforeach; ?>

    <!-- Due for Replacement -->
    <?= $tileTag('stat-card warning', $tileUrl(['type' => 'replacement', 'months' => 6])) ?>
        <div class="stat-icon">⚠️</div>
        <div class="stat-content">
            <h3><?php echo number_format($stats['due_for_replacement']); ?></h3>
            <p>Vervangen binnen 6 maanden</p>
        </div>
    <?= $tileEnd ?>

    <!-- Expired Warranties -->
    <?= $tileTag('stat-card danger', $tileUrl(['type' => 'warranty'])) ?>
        <div class="stat-icon">🚨</div>
        <div class="stat-content">
            <h3><?php echo number_format($stats['expired_warranties']); ?></h3>
            <p>Verlopen Garanties</p>
        </div>
    <?= $tileEnd ?>
</div>

<?php
$service = $currentLocationId ? serviceCounts((int)$currentLocationId) : ['loans' => 0, 'late' => 0, 'issues' => 0];
$notices = [];
if ($service['issues'] && hasPermission('view_assets')) $notices[] = ['/modules/issues/', '🛠️', $service['issues'] === 1 ? '1 melding is nog niet opgelost' : "{$service['issues']} meldingen zijn nog niet opgelost", 'alert-warning'];
if ($service['late'] && hasPermission('manage_loans'))   $notices[] = ['/modules/loans/?show=late', '🔁', $service['late'] === 1 ? '1 uitgeleend apparaat is te laat' : "{$service['late']} uitgeleende apparaten zijn te laat", 'alert-danger'];
foreach ($notices as [$path, $icon, $label, $class]): ?>
<div class="alert <?= $class ?>" style="margin-bottom:16px;"><?= $icon ?> <a href="<?= BASE_URL . $path ?>" style="color:inherit;font-weight:700;"><?= $label ?></a></div>
<?php endforeach;
$openRounds = hasPermission('do_inventory') && $currentLocationId
    ? query("SELECT id, name FROM inventory_rounds WHERE status = 'open' AND location_id = ? ORDER BY started_at DESC LIMIT 3", [$currentLocationId]) : [];
foreach ($openRounds as $r): ?>
<div class="alert alert-info" style="background:#eff6ff;border:1px solid #bfdbfe;color:#1e40af;margin-bottom:16px;">
    📋 Inventarisatie bezig: <a href="<?= BASE_URL ?>/modules/inventory/round.php?id=<?= (int)$r['id'] ?>" style="color:inherit;font-weight:700;"><?= htmlspecialchars($r['name']) ?></a>
</div>
<?php endforeach; ?>

<div class="dashboard-section">
    <h2>Recente Activiteit</h2>
    <div class="activity-list">
        <?php if (empty($recentActivity)): ?>
            <p class="no-data">Geen recente activiteit gevonden.</p>
        <?php else: ?>
            <?php foreach ($recentActivity as $activity): ?>
                <div class="activity-item">
                    <div class="activity-icon">
                        <?php
                        $actionIcons = [
                            'INSERT' => '➕',
                            'UPDATE' => '✏️',
                            'DELETE' => '🗑️',
                            'IMPORT' => '📥',
                            'BULK_UPDATE' => '✏️'
                        ];
                        echo $actionIcons[$activity['action']] ?? '📝';
                        ?>
                    </div>
                    <div class="activity-content">
                        <p>
                            <?php [$verb, $what] = describeActivity($activity); ?>
                            <strong><?= htmlspecialchars($activity['username'] ?? 'Systeem') ?></strong>
                            <?= htmlspecialchars($verb) ?>
                            <?php if (!empty($activity['asset_id'])): ?>
                            <a href="<?= BASE_URL ?>/modules/assets/view.php?id=<?= (int)$activity['asset_id'] ?>"><?= htmlspecialchars($what) ?></a>
                            <?php else: ?>
                            <strong><?= htmlspecialchars($what) ?></strong>
                            <?php endif; ?>
                        </p>
                        <small><?php echo formatDateTime($activity['created_at']); ?></small>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php include 'templates/footer.php'; ?>
