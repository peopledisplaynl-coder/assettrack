<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/label_formats.php';
require_once __DIR__ . '/../../includes/labelling.php';

$mayStick = isLoggedIn() && hasPermission('print_labels') && hasPermission('edit_assets');

// Find or save, sent by the script below. Always answers with JSON. The location comes from the
// page, so that switching location in another tab never puts a device at the wrong school.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $locationId = (int)($_POST['location'] ?? 0);
    $room       = trim((string)($_POST['room'] ?? ''));
    $fail = function (int $status, string $message): never {
        http_response_code($status);
        exit(json_encode(['ok' => false, 'message' => $message], JSON_UNESCAPED_UNICODE));
    };
    if (!isLoggedIn() || !verifyCsrfToken($_POST['csrf_token'] ?? '')) $fail(401, 'U bent uitgelogd. Laad de pagina opnieuw; wat al opgeslagen is, is bewaard.');
    if (!$mayStick || $locationId <= 0 || !canViewLocation($locationId) || !canEditLocation($locationId)) $fail(403, 'U heeft geen rechten voor deze locatie.');

    if (($_POST['action'] ?? '') === 'find') {
        $cards = array_map(fn($a) => stickCard($a, $locationId), findAssetsByScan((string)($_POST['code'] ?? '')));
        exit(json_encode(['ok' => true, 'assets' => $cards], JSON_UNESCAPED_UNICODE));
    }
    $asset = getAssetById((int)($_POST['id'] ?? 0));
    if (!$asset || !canEditAsset($asset)) $fail(403, 'U mag dit apparaat niet wijzigen.');
    if ($room !== '' && !in_array($room, getRoomNamesInUse([$locationId]), true)) $fail(422, 'Deze ruimte bestaat niet (meer). Laad de pagina opnieuw.');
    exit(json_encode(['ok' => true, 'message' => stickAsset($asset, $locationId, $room)], JSON_UNESCAPED_UNICODE));
}

requireLogin();
requirePermission('print_labels');
requirePermission('edit_assets');
requireLocation();
$locationId = getLocationId();
if (!$locationId) { // a superadmin may work without a location, but not here
    header('Location: ' . BASE_URL . '/select_location.php');
    exit;
}
if (!canEditLocation($locationId)) denyAccess('U heeft voor deze locatie alleen leesrechten.');
$location  = queryOne("SELECT name FROM locations WHERE id = ?", [$locationId]);
$rooms     = getRoomNamesInUse([$locationId]);
$templates = hasPermission('add_assets') ? query("SELECT id, name FROM asset_templates WHERE active = 1 ORDER BY name") : [];
$round     = hasPermission('do_inventory')
    ? queryOne("SELECT id, name FROM inventory_rounds WHERE location_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1", [$locationId]) : null;
$formats   = array_filter(labelFormats(), fn($group) => !str_contains($group, 'A4'), ARRAY_FILTER_USE_KEY);
$pageTitle = 'Scannen en labelen';
include __DIR__ . '/../../templates/header.php';
?>
<style>
.st { max-width: 560px; margin: 0 auto; }
.st .card { margin-bottom: 16px; }
.st .btn { justify-content: center; }
.st [hidden] { display: none !important; }
#stReader { position: relative; border-radius: 12px; overflow: hidden; background: #0f172a; line-height: 0; }
#stVideo { width: 100%; aspect-ratio: 4 / 3; object-fit: cover; }
@media (pointer: coarse) { #stEnter { display: none; } }
#stBand { position: absolute; left: 4%; width: 92%; top: 25%; height: 50%; border: 2px solid white; border-radius: 8px; box-shadow: 0 0 0 999px rgba(15,23,42,.45); }
#stBand::after { content: ''; position: absolute; left: 0; right: 0; top: 50%; border-top: 2px solid #ef4444; }
#stMessage { border-radius: 12px; padding: 12px 16px; margin: 12px 0; font-weight: 600; background: #f1f5f9; color: #475569; }
#stMessage.good { background: #d1fae5; color: #065f46; }
#stMessage.warn { background: #fef3c7; color: #92400e; }
#stMessage.bad  { background: #fee2e2; color: #991b1b; }
#stNumber { font-size: 1.8rem; font-weight: 700; margin: 0; }
#stFacts { margin: 8px 0 14px; color: #374151; line-height: 1.6; }
.st-stack { display: grid; gap: 10px; }
.st-pick { display: block; width: 100%; text-align: left; padding: 12px; border: 1px solid #e5e7eb; border-radius: 10px; background: white; cursor: pointer; font: inherit; }
#stLog { list-style: none; margin: 0; padding: 0; }
#stLog li { padding: 8px 0; border-bottom: 1px solid #f1f5f9; font-size: 0.9rem; color: #374151; }
.st-fields label { display: flex; gap: 8px; align-items: center; margin-bottom: 6px; }
</style>
<div class="st">
    <div class="page-header">
        <h1 style="font-size:1.3rem;">Scannen en labelen</h1>
        <a href="<?= BASE_URL ?>/modules/labels/" class="btn btn-secondary">← Labels</a>
    </div>

    <div class="card"><div class="card-body">
        <p style="margin:0 0 12px;">Locatie: <strong><?= htmlspecialchars($location['name'] ?? '') ?></strong>
            <?php if ($round): ?><br><small style="color:#065f46;">Telt meteen mee in inventarisatie: <?= htmlspecialchars($round['name']) ?></small><?php endif; ?></p>
        <div class="form-group">
            <label for="stRoom">Ik ben nu in</label>
            <select id="stRoom" class="form-control">
                <option value="">Ruimte niet wijzigen</option>
                <?php foreach ($rooms as $name): ?><option value="<?= htmlspecialchars($name) ?>"><?= htmlspecialchars($name) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div id="stReader" hidden><video id="stVideo" playsinline muted></video><div id="stBand"></div></div>
        <div id="stDecode" style="position:absolute;width:1px;height:1px;overflow:hidden;visibility:hidden;"></div>
        <button type="button" id="stCamera" class="btn btn-primary" style="width:100%;margin:10px 0;">📷 Camera starten</button>
        <form id="stForm" style="display:flex;gap:8px;">
            <input type="text" id="stCode" class="form-control" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="Serienummer of handscanner" aria-label="Serienummer of handscanner">
            <button type="submit" class="btn btn-secondary">Zoeken</button>
        </form>
        <div id="stMessage" role="status" aria-live="polite">Scan de streepjescode met het serienummer op het apparaat.</div>
    </div></div>

    <div class="card" id="stFound" hidden><div class="card-body">
        <p id="stNumber"></p>
        <div id="stFacts"></div>
        <div class="st-stack">
            <button type="button" id="stPrint" class="btn btn-primary"></button>
            <button type="button" id="stSave" class="btn btn-secondary"></button>
            <button type="button" id="stSkip" class="btn btn-secondary">Overslaan</button>
        </div>
        <p id="stEnter" style="margin:10px 0 0;color:#6b7280;font-size:0.8rem;">Enter is opslaan en label printen.</p>
    </div></div>

    <div class="card" id="stChoose" hidden><div class="card-body">
        <h3 style="margin-top:0;">Welk apparaat is het?</h3>
        <div class="st-stack" id="stList"></div>
    </div></div>

    <div class="card" id="stNew" hidden><div class="card-body">
        <h3 style="margin-top:0;">Staat nog niet in AssetTrack</h3>
        <?php if (hasPermission('add_assets')): ?>
        <form method="GET" action="<?= BASE_URL ?>/modules/assets/add.php" class="st-stack">
            <input type="hidden" name="return" value="stick">
            <input type="hidden" name="room" id="stNewRoom">
            <div><label for="stNewSerial">Serienummer</label><input type="text" name="serial_number" id="stNewSerial" class="form-control" maxlength="100"></div>
            <?php if ($templates): ?>
            <div><label for="stNewTemplate">Template</label><select name="template_id" id="stNewTemplate" class="form-control">
                <option value="">Zonder template</option>
                <?php foreach ($templates as $t): ?><option value="<?= (int)$t['id'] ?>"><?= htmlspecialchars($t['name']) ?></option><?php endforeach; ?>
            </select></div>
            <?php endif; ?>
            <button type="submit" class="btn btn-primary">Toevoegen</button>
        </form>
        <?php else: ?><p>Noteer het serienummer en vraag een beheerder om het toe te voegen.</p><?php endif; ?>
    </div></div>

    <div class="card"><div class="card-body">
        <details id="stSettings">
            <summary style="cursor:pointer;font-weight:600;">Label: <span id="stFormatName"></span></summary>
            <form id="stLabel" method="POST" target="atLabel" style="margin-top:12px;">
                <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
                <input type="hidden" name="asset_ids[]" id="stLabelId">
                <input type="hidden" name="auto_print" value="1">
                <div class="form-group"><label for="stFormat">Formaat</label>
                    <select name="format" id="stFormat" class="form-control">
                        <?php foreach ($formats as $group => $items): foreach ($items as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $value === 'medium' ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                        <?php endforeach; endforeach; ?>
                    </select></div>
                <div id="stCustom" style="display:flex;gap:10px;" hidden>
                    <div class="form-group"><label for="stW">Breedte (mm)</label><input type="number" name="custom_w" id="stW" class="form-control" value="62" min="20" max="200"></div>
                    <div class="form-group"><label for="stH">Hoogte (mm)</label><input type="number" name="custom_h" id="stH" class="form-control" value="29" min="15" max="200"></div>
                </div>
                <div class="form-group"><label for="stCodeType">Code</label>
                    <select name="code_type" id="stCodeType" class="form-control"><option value="qr">QR-code</option><option value="barcode">Streepjescode</option></select></div>
                <div class="st-fields">
                    <?php foreach (['show_brand_model' => 'Merk + Model', 'show_serial' => 'Serienummer', 'show_location' => 'Locatienaam', 'show_room' => 'Ruimte', 'show_company' => 'Organisatienaam'] as $name => $label): ?>
                    <label><input type="checkbox" class="st-field" name="<?= $name ?>" value="1" <?= in_array($name, ['show_brand_model', 'show_serial'], true) ? 'checked' : '' ?>> <?= $label ?></label>
                    <?php endforeach; ?>
                    <label><input type="checkbox" name="rotate_label" value="1"> Label 90° gedraaid afdrukken</label>
                </div>
                <small id="stMax" style="color:#6b7280;"></small>
            </form>
        </details>
    </div></div>

    <div class="card"><div class="card-body">
        <h3 style="margin-top:0;">Zojuist gedaan (<span id="stDone">0</span>)</h3>
        <ul id="stLog"></ul>
    </div></div>
</div>
<script>
(function () {
    const $ = (id) => document.getElementById(id);
    const token = <?= json_encode(generateCsrfToken()) ?>, here = <?= (int)$locationId ?>;
    const maxFields = <?= json_encode(labelMaxFields()) ?>;
    const printUrl = <?= json_encode(BASE_URL . '/modules/labels/print.php') ?>, imageUrl = <?= json_encode(BASE_URL . '/modules/labels/export_image.php') ?>;
    const roomKey = 'stickRoom' + here, labelKey = 'assettrack_stick_label_v1';
    const store = {
        get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
        set(k, v) { try { localStorage.setItem(k, v); } catch (e) {} },
    };
    let current = null, busy = false;

    // Room: remembered per location
    $('stRoom').value = store.get(roomKey) || '';
    if ($('stRoom').selectedIndex < 0) $('stRoom').value = '';
    $('stRoom').addEventListener('change', () => { store.set(roomKey, $('stRoom').value); if (current) buttons(); });

    // Label settings: remembered on this device
    const form = $('stLabel'), fields = [...document.querySelectorAll('.st-field')];
    function labelUi(changed) {
        const format = $('stFormat').value, max = maxFields[format] ?? 4;
        $('stCustom').style.display = format === 'custom' ? 'flex' : 'none';
        fields.filter((f) => f.checked).slice(max).forEach((f) => { if (f !== changed || max === 0) f.checked = false; });
        if (fields.filter((f) => f.checked).length > max) { const f = fields.find((x) => x.checked && x !== changed); if (f) f.checked = false; }
        const full = fields.filter((f) => f.checked).length >= max;
        fields.forEach((f) => { f.disabled = full && !f.checked; });
        $('stMax').textContent = max ? 'Op dit formaat passen ' + max + ' extra velden.' : 'Op dit formaat past alleen het assetnummer met de code.';
        $('stFormatName').textContent = $('stFormat').selectedOptions[0].textContent;
        form.action = format.startsWith('fichero') ? imageUrl : printUrl;
    }
    try {
        const saved = JSON.parse(store.get(labelKey) || 'null');
        if (saved) for (const el of form.elements) {
            if (!el.name || el.type === 'hidden' || !(el.name in saved)) continue;
            if (el.type === 'checkbox') el.checked = saved[el.name]; else el.value = saved[el.name];
        }
        if ($('stFormat').selectedIndex < 0) $('stFormat').value = 'medium';
    } catch (e) {}
    form.addEventListener('change', (e) => {
        labelUi(e.target);
        const values = {};
        for (const el of form.elements) if (el.name && el.type !== 'hidden') values[el.name] = el.type === 'checkbox' ? el.checked : el.value;
        store.set(labelKey, JSON.stringify(values));
    });
    form.addEventListener('submit', (e) => { e.preventDefault(); });
    labelUi();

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
    function say(kind, text) { $('stMessage').className = kind; $('stMessage').textContent = text; }
    async function post(data) {
        const body = new URLSearchParams({ csrf_token: token, location: here, ...data });
        try { return await (await fetch(location.pathname, { method: 'POST', body })).json(); }
        catch (e) { return { ok: false, message: 'Geen verbinding. Er is NIETS opgeslagen. Probeer het opnieuw.' }; }
    }
    function reset(focus) {
        current = null;
        for (const id of ['stFound', 'stChoose', 'stNew']) $(id).hidden = true;
        if (focus && matchMedia('(pointer: fine)').matches) $('stCode').focus();
    }
    function buttons() {
        const move = current.moved ? 'Verplaatsen naar deze locatie' : 'Opslaan';
        $('stPrint').textContent = '🖨️ ' + move + ' en label printen';
        $('stSave').textContent = current.moved ? 'Alleen verplaatsen' : 'Alleen opslaan';
        $('stPrint').disabled = $('stSave').disabled = busy;
    }
    function showAsset(a) {
        reset();
        if (a.blocked && !a.id) { beep(false); say('bad', a.number + ': ' + a.blocked); return; }
        current = a;
        $('stNumber').textContent = a.number;
        $('stFacts').replaceChildren(...[a.name + (a.type ? ' (' + a.type + ')' : ''), 'Serienummer: ' + (a.serial || 'onbekend'),
            'Staat nu in: ' + (a.room || 'geen ruimte') + (a.moved ? ', ' + (a.location || 'geen locatie') : ''), 'Status: ' + a.status]
            .map((t) => { const d = document.createElement('div'); d.textContent = t; return d; }));
        $('stFound').hidden = false;
        $('stPrint').hidden = $('stSave').hidden = !!a.blocked;
        buttons();
        if (a.blocked) { beep(false); say('warn', a.blocked); }
        else if (a.moved) { beep(false); say('warn', 'Let op: dit apparaat staat bij een andere locatie.'); }
        else if (a.status === 'Afgevoerd') { beep(false); say('warn', "Let op: dit apparaat staat als 'Afgevoerd'."); }
        else { beep(true); say('good', a.number + ' gevonden.'); }
        $('stFound').scrollIntoView({ block: 'nearest' });
        if (matchMedia('(pointer: fine)').matches) $('stCode').focus();
    }
    async function find(code) {
        if (busy) return;
        busy = true; say('', 'Zoeken…');
        const answer = await post({ action: 'find', code });
        busy = false; reset();
        if (!answer.ok) { beep(false); say('bad', answer.message); return; }
        if (answer.assets.length === 1) { showAsset(answer.assets[0]); return; }
        beep(false);
        if (!answer.assets.length) {
            say('warn', 'Niets gevonden bij ' + code.slice(0, 60) + '. Zit er nog een streepjescode op? Scan dan die met het serienummer (S/N).');
            $('stNewSerial') && ($('stNewSerial').value = /^https?:/i.test(code) ? '' : code.trim().slice(0, 100));
            $('stNew').hidden = false;
            return;
        }
        say('warn', 'Er passen meerdere apparaten bij deze code.');
        $('stList').replaceChildren(...answer.assets.map((a) => {
            const b = document.createElement('button');
            b.type = 'button'; b.className = 'st-pick';
            b.textContent = a.id ? a.number + ' · ' + a.name + ' · ' + a.serial + (a.moved ? ' · ' + a.location : '') : a.number + ' · geen toegang';
            b.addEventListener('click', () => showAsset(a));
            return b;
        }));
        $('stChoose').hidden = false;
    }
    async function save(print) {
        if (!current || busy) return;
        busy = true; buttons();
        const asset = current;
        // Open the window during the click, otherwise the browser blocks it as a pop-up
        const win = print ? window.open('', 'atLabel') : null;
        const answer = await post({ action: 'save', id: asset.id, room: $('stRoom').value });
        busy = false;
        if (!answer.ok) { if (win) win.close(); buttons(); beep(false); say('bad', answer.message); return; }
        if (win) { $('stLabelId').value = asset.id; form.submit(); }
        const li = document.createElement('li'); li.textContent = (win ? '🏷️ ' : '') + answer.message;
        $('stLog').prepend(li); $('stDone').textContent = Number($('stDone').textContent) + 1;
        while ($('stLog').children.length > 30) $('stLog').lastChild.remove();
        reset(true);
        if (print && !win) say('bad', answer.message + ' Het label is niet geopend: sta pop-ups toe voor deze site.');
        else say('good', answer.message);
    }
    $('stPrint').addEventListener('click', () => save(true));
    $('stSave').addEventListener('click', () => save(false));
    $('stSkip').addEventListener('click', () => { reset(true); say('', 'Scan het volgende apparaat.'); });
    if ($('stNewRoom')) $('stNewRoom').form.addEventListener('submit', () => { $('stNewRoom').value = $('stRoom').value; });
    $('stForm').addEventListener('submit', (e) => {
        e.preventDefault();
        const code = $('stCode').value.trim();
        $('stCode').value = '';
        // Enter without a code confirms. The focus stays here and not on the button: otherwise the Enter
        // of the next scan would print a label for the previous device.
        if (code) find(code); else if (current && !current.blocked) save(true);
    });

    // Camera: only looks for the next device when the last one is finished, and never twice the same code in a row
    let camera = null, last = '', lastSeen = 0;
    window.stickOnCode = function (text) {
        const now = Date.now(), same = text === last && now - lastSeen < 4000;
        last = text; lastSeen = now;
        if (!same && !current && !busy && $('stChoose').hidden) find(text);
    };
    // Own camera loop instead of Html5Qrcode.start(): that one looks at a copy as small as the picture on
    // the screen, too coarse for the tiny barcodes on laptops. This reads the band at full camera resolution.
    const BAND = { w: 0.92, h: 0.5 }, video = $('stVideo'), canvas = document.createElement('canvas');
    let native = null, library = null;
    async function decoder() {
        if (native || library) return;
        if ('BarcodeDetector' in window) {
            const known = await BarcodeDetector.getSupportedFormats().catch(() => []);
            const want = ['code_128', 'code_39', 'code_93', 'qr_code', 'data_matrix'].filter((f) => known.includes(f));
            if (want.includes('code_128') && want.includes('code_39')) { native = new BarcodeDetector({ formats: want }); return; }
        }
        if (typeof Html5Qrcode === 'undefined') throw new Error('library');
        const F = Html5QrcodeSupportedFormats;
        library = new Html5Qrcode('stDecode', { formatsToSupport: [F.CODE_128, F.CODE_39, F.CODE_93, F.QR_CODE, F.DATA_MATRIX], verbose: false });
    }
    async function readFrame() {
        // Only the part inside the white frame; the picture is cut off to 4:3 (object-fit: cover)
        const scale = Math.max(video.clientWidth / video.videoWidth, video.clientHeight / video.videoHeight);
        const w = Math.round(video.clientWidth / scale * BAND.w), h = Math.round(video.clientHeight / scale * BAND.h);
        if (!w || !h) return null;
        canvas.width = w; canvas.height = h;
        canvas.getContext('2d').drawImage(video, (video.videoWidth - w) / 2, (video.videoHeight - h) / 2, w, h, 0, 0, w, h);
        if (native) {
            const middle = (c) => Math.abs(c.boundingBox.y + c.boundingBox.height / 2 - h / 2);
            const codes = (await native.detect(canvas)).sort((x, y) => middle(x) - middle(y)); // the one on the line
            return codes.length ? codes[0].rawValue : null;
        }
        const blob = await new Promise((done) => canvas.toBlob(done, 'image/jpeg', 0.9));
        return library.scanFile(new File([blob], 'scan.jpg', { type: 'image/jpeg' }), false).catch(() => null);
    }
    function stopCamera() {
        if (camera) camera.getTracks().forEach((t) => t.stop());
        camera = null; video.srcObject = null; $('stReader').hidden = true; $('stCamera').textContent = '📷 Camera starten';
    }
    $('stCamera').addEventListener('click', async () => {
        if (camera) { stopCamera(); return; }
        try { await decoder(); } catch (e) { say('bad', 'De camerascanner kon niet worden geladen. Typ het serienummer of gebruik een handscanner.'); return; }
        try {
            camera = await navigator.mediaDevices.getUserMedia({ audio: false, video: { facingMode: 'environment', width: { ideal: 1920 }, height: { ideal: 1080 } } });
            video.srcObject = camera; $('stReader').hidden = false; $('stCamera').textContent = '⏹ Camera stoppen';
            await video.play();
        } catch (e) {
            stopCamera(); say('bad', 'De camera kon niet starten. Geef toestemming voor de camera of typ het serienummer.'); return;
        }
        const mine = camera;
        while (camera === mine) {
            if (!document.hidden && !current && !busy) {
                const text = await readFrame().catch(() => null);
                if (text && camera === mine) window.stickOnCode(text);
            }
            await new Promise((next) => setTimeout(next, 120));
        }
    });

    const given = new URLSearchParams(location.search).get('code');
    if (given) { history.replaceState(null, '', location.pathname); find(given); }
    else if (matchMedia('(pointer: fine)').matches) $('stCode').focus();
})();
</script>
<!-- After our own script: typing and hand scanners must work while this is still loading. -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js"></script>
<?php include __DIR__ . '/../../templates/footer.php'; ?>
