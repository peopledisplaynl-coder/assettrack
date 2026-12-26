<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/reminders.php';
requireLogin();
if (getRole() !== 'superadmin') denyAccess('Alleen een superadmin kan de herinneringen instellen.');

$settings  = getReminderSettings();
$companyId = (int)$settings['id'];
$errors    = [];
$success   = '';

$settings = rememberAppUrl($settings);
$appUrl   = $settings['app_url'];
$locations = query("SELECT id, name, reminder_emails FROM locations WHERE active = 1 ORDER BY name");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Ongeldige CSRF token.';
    } elseif (($_POST['action'] ?? '') === 'test') {
        $me = queryOne("SELECT email FROM users WHERE id = ?", [getUserId()])['email'];
        $reminders = collectReminders($settings, array_map('intval', array_column($locations, 'id')), reminderNow());
        $mail = $reminders ? renderReminderMail($reminders, $settings['app_name'] ?: 'AssetTrack', $appUrl)
            : ['subject' => 'AssetTrack: testmail', 'text' => "De mail werkt. Er zijn nu geen meldingen.\n", 'html' => '<p>De mail werkt. Er zijn nu geen meldingen.</p>'];
        if (sendAppMail($me, $mail['subject'], $mail['html'], $mail['text'], reminderFromAddress($settings), $settings['app_name'] ?: 'AssetTrack')) {
            $success = "Testmail verstuurd naar $me. Niets ontvangen? Kijk ook bij ongewenste mail.";
        } else {
            $errors[] = "De server kon geen mail versturen naar $me. Controleer het afzenderadres.";
        }
    } else {
        $enabled = isset($_POST['enabled']) ? 1 : 0;
        [$recipients, $bad] = parseEmailList($_POST['recipients'] ?? '');
        $perLocation = [];
        foreach ($locations as $k => $l) {
            [$list, $badHere] = parseEmailList($_POST['location_emails'][$l['id']] ?? '');
            $perLocation[(int)$l['id']] = $list;
            $bad = array_merge($bad, $badHere);
            $locations[$k]['reminder_emails'] = trim((string)($_POST['location_emails'][$l['id']] ?? ''));
        }
        $from   = trim((string)($_POST['from'] ?? ''));
        $limits = [];
        foreach (['reminder_warranty_days' => 365, 'reminder_replace_months' => 24, 'reminder_repair_days' => 365] as $field => $max) {
            $limits[$field] = max(1, min($max, (int)($_POST[$field] ?? 0)));
        }
        $settings = array_merge($settings, $limits, [
            'reminder_enabled'    => $enabled,
            'reminder_frequency'  => ($_POST['frequency'] ?? '') === 'monthly' ? 'monthly' : 'weekly',
            'reminder_weekday'    => max(1, min(7, (int)($_POST['weekday'] ?? 1))),
            'reminder_recipients' => trim((string)($_POST['recipients'] ?? '')),
            'reminder_from'       => $from ?: null,
        ]);
        foreach ($bad as $b) $errors[] = "'$b' is geen geldig e-mailadres.";
        if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) $errors[] = 'Het afzenderadres is geen geldig e-mailadres.';
        if ($enabled && !$bad && !$recipients && !array_filter($perLocation)) $errors[] = 'Vul minstens één ontvanger in.';
        if (!$errors) {
            execute("UPDATE companies SET reminder_enabled=?, reminder_frequency=?, reminder_weekday=?, reminder_recipients=?, reminder_from=?,
                     reminder_warranty_days=?, reminder_replace_months=?, reminder_repair_days=? WHERE id=?",
                [$enabled, $settings['reminder_frequency'], $settings['reminder_weekday'], implode("\n", $recipients) ?: null, $settings['reminder_from'],
                 $limits['reminder_warranty_days'], $limits['reminder_replace_months'], $limits['reminder_repair_days'], $companyId]);
            foreach ($perLocation as $lid => $list) execute("UPDATE locations SET reminder_emails=? WHERE id=?", [implode("\n", $list) ?: null, $lid]);
            logAudit('UPDATE', 'reminders', $companyId, null, ['enabled' => $enabled]);
            $success   = 'Herinneringen opgeslagen.';
            $settings  = getReminderSettings();
            $locations = query("SELECT id, name, reminder_emails FROM locations WHERE active = 1 ORDER BY name");
        }
    }
}

$counts = [];
foreach (collectReminders($settings, array_map('intval', array_column($locations, 'id')), reminderNow()) as $l) {
    foreach ($l['lists'] as $list) $counts[$list['title']] = ($counts[$list['title']] ?? 0) + count($list['rows']);
}
$days = [1 => 'maandag', 'dinsdag', 'woensdag', 'donderdag', 'vrijdag', 'zaterdag', 'zondag'];
$pageTitle = 'Herinneringen';
include __DIR__ . '/../../templates/header.php';
?>
<div class="page-header">
    <h1>✉️ Herinneringen per e-mail</h1>
    <a href="<?= BASE_URL ?>/modules/settings/" class="btn btn-secondary">← Terug</a>
</div>
<?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
<?php foreach ($errors as $e): ?><div class="alert alert-danger"><?= htmlspecialchars($e) ?></div><?php endforeach; ?>

<div class="layout-side" style="--side:380px;">
    <form method="POST" class="card">
        <div class="card-body">
            <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
            <div class="form-group">
                <label><input type="checkbox" name="enabled" value="1" <?= $settings['reminder_enabled'] ? 'checked' : '' ?>> <strong>Herinneringen versturen</strong></label>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;">
                <div class="form-group"><label for="rFreq">Hoe vaak</label>
                    <select name="frequency" id="rFreq" class="form-control">
                        <option value="weekly">Elke week</option>
                        <option value="monthly" <?= $settings['reminder_frequency'] === 'monthly' ? 'selected' : '' ?>>Elke maand (de eerste)</option>
                    </select></div>
                <div class="form-group" id="rDayGroup"><label for="rDay">Op</label>
                    <select name="weekday" id="rDay" class="form-control">
                        <?php foreach ($days as $n => $day): ?><option value="<?= $n ?>" <?= (int)$settings['reminder_weekday'] === $n ? 'selected' : '' ?>><?= $day ?></option><?php endforeach; ?>
                    </select></div>
            </div>
            <h3>Wie krijgt de mail?</h3>
            <div class="form-group">
                <label for="rAll">Alle locaties</label>
                <textarea name="recipients" id="rAll" class="form-control" rows="2" style="min-height:64px;" placeholder="ict@mijnschool.nl"><?= htmlspecialchars((string)$settings['reminder_recipients']) ?></textarea>
                <small style="color:#6b7280;">Meer adressen? Zet elk adres op een eigen regel.</small>
            </div>
            <?php foreach ($locations as $l): ?>
            <div class="form-group">
                <label for="rLoc<?= (int)$l['id'] ?>">Alleen <?= htmlspecialchars($l['name']) ?></label>
                <textarea name="location_emails[<?= (int)$l['id'] ?>]" id="rLoc<?= (int)$l['id'] ?>" class="form-control" rows="1" style="min-height:42px;height:42px;"><?= htmlspecialchars((string)$l['reminder_emails']) ?></textarea>
            </div>
            <?php endforeach; ?>
            <h3>Wat staat erin?</h3>
            <?php foreach ([['reminder_warranty_days', 'Garantie loopt af binnen', 'dagen', 365], ['reminder_replace_months', 'Vervangen of einde updates binnen', 'maanden', 24], ['reminder_repair_days', 'Langer in reparatie dan', 'dagen', 365]] as [$f, $label, $unit, $max]): ?>
            <div class="form-group" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                <label for="<?= $f ?>" style="margin:0;flex:1;min-width:200px;"><?= $label ?></label>
                <input type="number" name="<?= $f ?>" id="<?= $f ?>" class="form-control" style="width:90px;" min="1" max="<?= $max ?>" value="<?= (int)$settings[$f] ?>"> <span style="width:65px;"><?= $unit ?></span>
            </div>
            <?php endforeach; ?>
            <div class="form-group">
                <label for="rFrom">Afzender (mag leeg blijven)</label>
                <input type="email" name="from" id="rFrom" class="form-control" value="<?= htmlspecialchars((string)$settings['reminder_from']) ?>" placeholder="<?= htmlspecialchars(reminderFromAddress(['app_url' => $appUrl])) ?>">
                <small style="color:#6b7280;">Gebruik een adres van je eigen domein bij deze hosting, anders komt de mail vaak bij ongewenste mail terecht.</small>
            </div>
            <button type="submit" class="btn btn-primary">Opslaan</button>
        </div>
    </form>

    <div>
        <div class="card" style="margin-bottom:16px;"><div class="card-body">
            <h3 style="margin-top:0;">Nu te melden</h3>
            <?php if (!$counts): ?><p style="color:#6b7280;">Er is nu niets te melden. Dan wordt er ook geen mail verstuurd.</p><?php endif; ?>
            <?php foreach ($counts as $title => $n): ?><p style="margin:0 0 6px;"><strong><?= $n ?></strong> <?= htmlspecialchars($title) ?></p><?php endforeach; ?>
            <form method="POST" style="margin-top:14px;">
                <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>"><input type="hidden" name="action" value="test">
                <button type="submit" class="btn btn-secondary">Testmail naar mijzelf</button>
            </form>
            <p style="color:#6b7280;font-size:0.8rem;margin-top:12px;">Laatste keer: <?= htmlspecialchars($settings['reminder_last_result'] ?: 'nog niet verstuurd') ?></p>
        </div></div>
        <div class="card"><div class="card-body">
            <h3 style="margin-top:0;">Eenmalig instellen bij de hosting</h3>
            <p style="font-size:0.9rem;">De server moet AssetTrack elke dag even aanroepen. Maak daarvoor in Plesk bij <strong>Geplande taken</strong> een taak:</p>
            <ol style="font-size:0.9rem;padding-left:20px;line-height:1.7;">
                <li>Kies <strong>Een PHP-script uitvoeren</strong>.</li>
                <li>Script: <code style="word-break:break-all;"><?= htmlspecialchars(dirname(__DIR__, 2) . '/cron.php') ?></code></li>
                <li>PHP-versie: <?= PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION ?>, uitvoeren: elke dag, bijvoorbeeld om 07:00.</li>
            </ol>
            <details style="font-size:0.85rem;"><summary style="cursor:pointer;">Kan dat niet? Laat dan dit adres ophalen</summary>
                <p style="word-break:break-all;"><code><?= htmlspecialchars($appUrl . '/cron.php?key=' . $settings['cron_key']) ?></code></p>
                <p style="color:#6b7280;">Houd dit adres voor jezelf.</p></details>
        </div></div>
    </div>
</div>
<script>
(function () {
    const f = document.getElementById('rFreq'), d = document.getElementById('rDayGroup');
    const t = () => { d.style.display = f.value === 'weekly' ? '' : 'none'; };
    f.addEventListener('change', t); t();
})();
</script>
<?php include __DIR__ . '/../../templates/footer.php'; ?>
