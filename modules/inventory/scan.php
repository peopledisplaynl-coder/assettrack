<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/inventory.php';

$round = isLoggedIn() ? getInventoryRound((int)($_GET['id'] ?? 0)) : null;
$mayScan = $round && hasPermission('do_inventory') && canEditLocation((int)$round['location_id']);

// A scan, sent by the script below. Always answers with JSON.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!isLoggedIn() || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(401);
        $answer = ['ok' => false, 'kind' => 'error', 'message' => 'U bent uitgelogd. Laad de pagina opnieuw; wat al gescand is, is bewaard.'];
    } elseif (!$mayScan) {
        http_response_code(403);
        $answer = ['ok' => false, 'kind' => 'error', 'message' => 'U heeft geen rechten voor deze ronde.'];
    } elseif ($round['status'] !== 'open') {
        http_response_code(409);
        $answer = ['ok' => false, 'kind' => 'error', 'message' => 'Deze ronde is al afgerond.'];
    } else {
        $answer = recordInventoryScan($round, mb_substr((string)($_POST['code'] ?? ''), 0, 1000), trim((string)($_POST['room'] ?? '')));
        $answer['summary'] = inventorySummary((int)$round['id']);
    }
    echo json_encode($answer, JSON_UNESCAPED_UNICODE);
    exit;
}

requireLogin();
requirePermission('do_inventory');
if (!$round || !canViewLocation((int)$round['location_id'])) denyAccess('Deze ronde bestaat niet of hoort bij een locatie waar u geen toegang toe heeft.');
if (!$mayScan || $round['status'] !== 'open') {
    header('Location: ' . BASE_URL . '/modules/inventory/round.php?id=' . (int)$round['id']);
    exit;
}
$summary   = inventorySummary((int)$round['id']);
$rooms     = $round['room'] !== null ? [] : getRoomNamesInUse([(int)$round['location_id']]);
$pageTitle = 'Scannen';
include __DIR__ . '/../../templates/header.php';
?>
<style>
.inv { max-width: 560px; margin: 0 auto; }
.inv-count { display: flex; align-items: baseline; gap: 8px; font-size: 1rem; }
.inv-count strong { font-size: 2rem; }
.inv-bar { height: 10px; background: #e5e7eb; border-radius: 5px; overflow: hidden; margin: 6px 0 16px; }
.inv-bar div { height: 100%; background: #10b981; transition: width .3s; }
#invReader { width: 100%; border-radius: 12px; overflow: hidden; background: #0f172a; }
#invResult { min-height: 58px; border-radius: 12px; padding: 14px 16px; margin: 12px 0; font-weight: 600; background: #f1f5f9; color: #475569; }
#invResult.found { background: #d1fae5; color: #065f46; }
#invResult.again { background: #e0e7ff; color: #3730a3; }
#invResult.room, #invResult.unexpected { background: #fef3c7; color: #92400e; }
#invResult.unknown, #invResult.error { background: #fee2e2; color: #991b1b; }
#invLog { list-style: none; margin: 0; padding: 0; }
#invLog li { padding: 8px 0; border-bottom: 1px solid #f1f5f9; font-size: 0.9rem; color: #374151; }
</style>
<div class="inv">
    <div class="page-header">
        <h1 style="font-size:1.2rem;"><?= htmlspecialchars($round['name']) ?></h1>
        <a href="<?= BASE_URL ?>/modules/inventory/round.php?id=<?= (int)$round['id'] ?>" class="btn btn-secondary">Klaar, naar resultaat</a>
    </div>
    <div class="card"><div class="card-body">
        <div class="inv-count"><strong id="invFound"><?= $summary['found'] ?></strong> van <span id="invExpected"><?= $summary['expected'] ?></span> gevonden<span id="invUnexpected" style="color:#92400e;"><?= $summary['unexpected'] ? " · {$summary['unexpected']} onverwacht" : '' ?></span></div>
        <div class="inv-bar"><div id="invBar" style="width:<?= $summary['expected'] ? round(100 * $summary['found'] / $summary['expected']) : 0 ?>%"></div></div>

        <?php if ($round['room'] !== null): ?>
        <p style="margin:0 0 12px;">Ruimte: <strong><?= htmlspecialchars($round['room']) ?></strong></p>
        <?php else: ?>
        <div class="form-group">
            <label for="invRoomNow">Ik ben nu in</label>
            <select id="invRoomNow" class="form-control">
                <option value="">Ruimte niet bijhouden</option>
                <?php foreach ($rooms as $name): ?><option value="<?= htmlspecialchars($name) ?>"><?= htmlspecialchars($name) ?></option><?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>

        <div id="invReader"></div>
        <button type="button" id="invCamera" class="btn btn-primary" style="width:100%;margin-top:10px;justify-content:center;">📷 Camera starten</button>
        <div id="invResult" role="status" aria-live="polite">Scan een label of typ een assetnummer.</div>
        <form id="invForm" style="display:flex;gap:8px;">
            <input type="text" id="invCode" class="form-control" autocomplete="off" placeholder="Assetnummer of handscanner" aria-label="Assetnummer of handscanner">
            <button type="submit" class="btn btn-secondary">Toevoegen</button>
        </form>
    </div></div>
    <div class="card" style="margin-top:16px;"><div class="card-body">
        <h3 style="margin-top:0;">Zojuist gescand</h3>
        <ul id="invLog"></ul>
    </div></div>
</div>
<script>
(function () {
    const $ = (id) => document.getElementById(id);
    const token = <?= json_encode(generateCsrfToken()) ?>;
    const roomSelect = $('invRoomNow'), roomKey = 'invRoom<?= (int)$round['id'] ?>';
    try { if (roomSelect && localStorage.getItem(roomKey)) roomSelect.value = localStorage.getItem(roomKey); } catch (e) {}
    if (roomSelect) {
        if (roomSelect.selectedIndex < 0) roomSelect.value = '';
        roomSelect.addEventListener('change', () => { try { localStorage.setItem(roomKey, roomSelect.value); } catch (e) {} });
    }
    let audio = null;
    function beep(good) {
        if (navigator.vibrate) navigator.vibrate(good ? 80 : [80, 60, 80]);
        try {
            audio = audio || new (window.AudioContext || window.webkitAudioContext)();
            const o = audio.createOscillator(), g = audio.createGain();
            o.frequency.value = good ? 880 : 300; g.gain.value = 0.08;
            o.connect(g); g.connect(audio.destination); o.start(); o.stop(audio.currentTime + (good ? 0.09 : 0.25));
        } catch (e) {}
    }
    function show(kind, message) {
        $('invResult').className = kind; $('invResult').textContent = message;
        if (kind === 'error') return;
        const li = document.createElement('li');
        li.textContent = message; $('invLog').prepend(li);
        while ($('invLog').children.length > 15) $('invLog').lastChild.remove();
    }
    // One request at a time, in order: a fast hand scanner must not lose a code.
    let queue = Promise.resolve();
    function send(code) {
        const body = new URLSearchParams({ csrf_token: token, code: code, room: roomSelect ? roomSelect.value : '' });
        queue = queue.then(async () => {
            let data;
            try {
                data = await (await fetch(location.href, { method: 'POST', body })).json();
            } catch (e) {
                beep(false); show('error', 'Geen verbinding: ' + code + ' is NIET opgeslagen. Scan dit label opnieuw.');
                return;
            }
            beep(data.kind === 'found' || data.kind === 'again');
            show(data.kind, data.message);
            if (data.summary) {
                const s = data.summary;
                $('invFound').textContent = s.found; $('invExpected').textContent = s.expected;
                $('invUnexpected').textContent = s.unexpected ? ' · ' + s.unexpected + ' onverwacht' : '';
                $('invBar').style.width = (s.expected ? 100 * s.found / s.expected : 0) + '%';
            }
        });
        return queue;
    }
    $('invForm').addEventListener('submit', (e) => {
        e.preventDefault();
        const code = $('invCode').value.trim();
        $('invCode').value = ''; $('invCode').focus();
        if (code) send(code);
    });

    // Camera: keeps running, the same label counts again only after 4 seconds out of sight.
    let camera = null, last = '', lastSeen = 0;
    window.invOnCode = function (text) {
        const now = Date.now(), same = text === last && now - lastSeen < 4000;
        last = text; lastSeen = now;
        if (!same) send(text);
    };
    $('invCamera').addEventListener('click', async () => {
        if (camera) {
            try { await camera.stop(); camera.clear(); } catch (e) {}
            camera = null; $('invCamera').textContent = '📷 Camera starten'; return;
        }
        if (typeof Html5Qrcode === 'undefined') { show('error', 'De camerascanner kon niet worden geladen. Typ het assetnummer of gebruik een handscanner.'); return; }
        const c = new Html5Qrcode('invReader', { formatsToSupport: [Html5QrcodeSupportedFormats.QR_CODE, Html5QrcodeSupportedFormats.CODE_128] });
        try {
            await c.start({ facingMode: 'environment' }, { fps: 10, qrbox: { width: 240, height: 240 } }, window.invOnCode, () => {});
            camera = c; $('invCamera').textContent = '⏹ Camera stoppen';
        } catch (e) {
            show('error', 'De camera kon niet starten. Geef toestemming voor de camera of typ het assetnummer.');
        }
    });
})();
</script>
<!-- After our own script: typing and hand scanners must work while this is still loading. -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js"></script>
<?php include __DIR__ . '/../../templates/footer.php'; ?>
