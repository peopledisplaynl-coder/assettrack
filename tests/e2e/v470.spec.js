// Scan and label by serial number, import from Intune/Google and updating existing assets (4.7.0).
import { test, expect } from '@playwright/test';
import { login, sql } from './helpers.js';
import { execFileSync } from 'node:child_process';

let s1, s2, s3;
test.beforeAll(() => {
  execFileSync('bash', ['tools/dev/stack.sh', 'seed'], { stdio: 'ignore' });
  [s1, s2, s3] = sql('SELECT id FROM locations ORDER BY id').split('\n');
});
test.beforeEach(({ page }) => {
  page.on('pageerror', (e) => { throw e; });
  page.on('dialog', (d) => d.accept());
});

async function upload(page, csv, name = 'lijst.csv') {
  await page.goto('/modules/assets/import.php');
  await page.selectOption('select[name="location_id"]', { label: 'OBS De Zonnewijzer' });
  await page.setInputFiles('input[type="file"]', { name, mimeType: 'text/csv', buffer: Buffer.from(csv) });
  await page.getByRole('button', { name: 'Volgende stap' }).click();
}
const count = (page, key) => page.locator(`[data-count="${key}"] div`).first();

test('scan, choose room, print: the device moves, is counted and the label opens', async ({ page, context }) => {
  await context.route('**/qrcode.min.js', (r) => r.fulfill({ contentType: 'text/javascript',
    body: 'window.QRCode = function (el) { el.textContent = "QR"; }; QRCode.CorrectLevel = { M: 0 };' }));
  await context.addInitScript(() => { window.print = () => { window.__printed = true; }; });
  const rooms = sql(`SELECT name FROM rooms WHERE location_id=${s1} LIMIT 2`).split('\n');
  sql(`INSERT INTO assets (asset_number,location_id,brand,model,type,serial_number,status,room) VALUES
    ('ST-1',${s1},'HP','ProBook','Laptop','5CD9988776','In gebruik','${rooms[0]}'),
    ('ST-2',${s1},'Lenovo','ThinkPad','Laptop','PF7766554','In gebruik','${rooms[0]}'),
    ('ST-3',${s1},'Lenovo','ThinkPad','Laptop','PF7766999','In gebruik',NULL)`);
  await login(page, 't.kuipers');
  await page.goto('/modules/inventory/');
  await page.getByRole('button', { name: 'Ronde starten' }).click();
  await page.goto('/modules/labels/');
  await page.getByRole('link', { name: 'Scannen en labelen' }).click();
  await expect(page.locator('main')).toContainText('Telt meteen mee in inventarisatie');
  await page.selectOption('#stRoom', rooms[1]);

  // Barcode of the manufacturer with the "S" in front, through the camera; twice in a row counts once
  await page.evaluate(() => { window.stickOnCode('S5CD9988776'); window.stickOnCode('S5CD9988776'); });
  await expect(page.locator('#stNumber')).toHaveText('ST-1');
  await expect(page.locator('#stFacts')).toContainText(`Staat nu in: ${rooms[0]}`);
  expect(sql("SELECT room FROM assets WHERE asset_number='ST-1'")).toBe(rooms[0]);     // looking changes nothing
  const [label] = await Promise.all([context.waitForEvent('page'), page.locator('#stPrint').click()]);
  await expect(label.locator('.asset-nr')).toHaveText('ST-1');
  await expect(label.locator('.label')).toContainText('5CD9988776');
  await expect.poll(() => label.evaluate(() => window.__printed)).toBe(true);
  await label.close();
  await expect(page.locator('#stLog li')).toHaveText(new RegExp(`ST-1 staat nu in ${rooms[1]}\\. Geteld in`));
  expect(sql("SELECT room FROM assets WHERE asset_number='ST-1'")).toBe(rooms[1]);
  expect(sql("SELECT found_room FROM inventory_items WHERE asset_number='ST-1' AND found_at IS NOT NULL")).toBe(rooms[1]);

  // Lenovo code with model and serial; hand scanner. The next scan never prints the previous device.
  await page.fill('#stCode', '1S20XX0001MZPF7766554'); await page.keyboard.press('Enter');
  await expect(page.locator('#stNumber')).toHaveText('ST-2');
  await page.keyboard.type('PF7766'); await page.keyboard.press('Enter');                // typed part: two match
  await expect(page.locator('#stList button')).toHaveCount(2);
  expect(sql("SELECT room FROM assets WHERE asset_number='ST-2'")).toBe(rooms[0]);
  await page.locator('#stList button', { hasText: 'ST-3' }).click();
  await page.locator('#stSave').click();
  await expect(page.locator('#stDone')).toHaveText('2');
  expect(context.pages().length).toBe(1);
  // A maker's web link with an id in it is not our label
  await page.fill('#stCode', 'https://support.example/product?id=1'); await page.keyboard.press('Enter');
  await expect(page.locator('#stNew')).toBeVisible();
});

test('label settings are remembered; new device goes to the add form and back', async ({ page }) => {
  await login(page);
  await page.goto('/modules/labels/stick.php');
  const room = await page.locator('#stRoom option').nth(1).getAttribute('value');
  await page.selectOption('#stRoom', room);
  await page.locator('#stSettings summary').click();
  await page.selectOption('#stFormat', 'dymo_11355');
  await expect(page.locator('.st-field:checked')).toHaveCount(0);
  await page.reload();
  await expect(page.locator('#stFormatName')).toContainText('Dymo 11355');
  await expect(page.locator('#stRoom')).toHaveValue(room);
  await page.fill('#stCode', 'NIEUW12345'); await page.keyboard.press('Enter');
  await expect(page.locator('#stNewSerial')).toHaveValue('NIEUW12345');
  await page.locator('#stNew').getByRole('button', { name: 'Toevoegen' }).click();
  await expect(page.locator('input[name="serial_number"]')).toHaveValue('NIEUW12345');
  await expect(page.locator('select[name="room"]')).toHaveValue(room);
  await page.locator('[name="brand"]').evaluate((el) => { if (el.tagName === 'SELECT') el.value = el.options[1].value; else el.value = 'HP'; });
  await page.fill('input[name="model"]', 'Testmodel');
  await page.locator('main form[method="POST"] button[type="submit"]').last().click();
  await expect(page).toHaveURL(/stick\.php/);
  await expect(page.locator('#stFacts')).toContainText('NIEUW12345');
});

test('rights: other school, view-only and no token', async ({ page }) => {
  sql(`INSERT INTO assets (asset_number,location_id,brand,model,serial_number,status) VALUES ('ST-9',${s3},'HP','Geheim model','GEHEIM99999','In gebruik')`);
  const id = sql("SELECT id FROM assets WHERE asset_number='ST-9'");
  await login(page, 't.kuipers');
  await page.goto('/modules/labels/stick.php');
  await page.fill('#stCode', 'GEHEIM99999'); await page.keyboard.press('Enter');
  await expect(page.locator('#stMessage')).toContainText('geen toegang');
  await expect(page.locator('body')).not.toContainText('Geheim model');
  await page.fill('#stCode', 'HEIM999'); await page.keyboard.press('Enter');            // part of a number: not even that it exists
  await expect(page.locator('#stNew')).toBeVisible();
  const token = await page.locator('#stLabel input[name="csrf_token"]').getAttribute('value');
  const send = async (form) => (await page.request.post('/modules/labels/stick.php', { form })).status();
  expect(await send({ csrf_token: token, action: 'save', location: s1, id, room: '' })).toBe(403);   // not his asset
  const own = sql(`SELECT id FROM assets WHERE location_id=${s1} LIMIT 1`);
  expect(await send({ csrf_token: token, action: 'save', location: s3, id: own, room: '' })).toBe(403); // not his location
  expect(await send({ csrf_token: token, action: 'save', location: s1, id: own, room: 'Verzonnen' })).toBe(422);
  expect(await send({ action: 'save', location: s1, id: own, room: '' })).toBe(401);
  expect(sql(`SELECT location_id FROM assets WHERE id=${id}`)).toBe(s3);
  // Superadmin may move it
  await page.context().clearCookies();
  await login(page);
  await page.goto('/modules/labels/stick.php');
  await page.fill('#stCode', 'GEHEIM99999'); await page.keyboard.press('Enter');
  await expect(page.locator('#stMessage')).toContainText('andere locatie');
  await page.getByRole('button', { name: 'Alleen verplaatsen' }).click();
  await expect(page.locator('#stLog')).toContainText('ST-9 verplaatst naar deze locatie');
  expect(sql(`SELECT location_id FROM assets WHERE id=${id}`)).toBe(s1);
});

test('no connection: clearly not saved, no label', async ({ page, context }) => {
  await login(page);
  await page.goto('/modules/labels/stick.php');
  await page.fill('#stCode', sql(`SELECT asset_number FROM assets WHERE location_id=${s1} LIMIT 1`)); await page.keyboard.press('Enter');
  await expect(page.locator('#stFound')).toBeVisible();
  await context.setOffline(true);
  await page.locator('#stSave').click();
  await expect(page.locator('#stMessage')).toContainText('NIETS opgeslagen');
  await expect(page.locator('#stFound')).toBeVisible();
});

test('Google list: comma, retired devices, brand from the model, dates and existing assets', async ({ page }) => {
  sql(`INSERT INTO assets (asset_number,location_id,brand,model,type,serial_number,status,room,notes) VALUES
    ('GO-1',${s1},'HP','Eigen naam','Chromebook','GSERIAL001','In gebruik',NULL,NULL),
    ('GO-2',${s3},'HP','X','Chromebook','GSERIAL002','In gebruik',NULL,NULL)`);
  const csv = 'deviceId,serialNumber,model,orgUnitPath,provisionStatus,annotatedUser,macAddress,autoUpdateExpiration\n'
    + 'a,GSERIAL001,HP Chromebook 11 G8,/School,ACTIVE,kind@school.example,020000000001,1874966400000\n'
    + 'b,GSERIAL002,HP Chromebook 11 G8,/School,ACTIVE,,,2029-06\n'
    + 'c,GSERIAL003,HP Chromebook 11 G8,/School,ACTIVE,kind2@school.example,020000000003,2029-06-01\n'
    + 'd,GSERIAL004,HP Chromebook 11 G8,/School,DEPROVISIONED,,,\n'
    + 'e,GSERIAL003,HP Chromebook 11 G8,/School,ACTIVE,,,\n';
  await login(page);
  await upload(page, csv);
  await expect(page.locator('.alert-info')).toContainText('Google Workspace');
  await expect(page.getByLabel('annotatedUser', { exact: true })).toHaveValue('skip');
  await expect(page.locator('#defaultType')).toHaveValue('Chromebook');
  await page.selectOption('#defaultStatus', 'In gebruik');
  await page.getByRole('button', { name: 'Controleren' }).click();
  await expect(page.locator('main')).toContainText('1 uitgeschreven Chromebook');
  await expect(count(page, 'new')).toHaveText('1');
  await expect(count(page, 'update')).toHaveText('2');
  await expect(count(page, 'error')).toHaveText('1');
  await expect(page.locator('main')).toContainText('Vervaldatum autoupdate: leeg → 2029-06-01');
  await expect(page.locator('main')).toContainText('en blijft daar');
  await page.getByRole('button', { name: 'Importeren (3 rijen)' }).click();
  await expect(page.locator('.alert-success')).toContainText('1 asset(s) toegevoegd, 2 asset(s) bijgewerkt');
  const get = (serial) => sql(`SELECT CONCAT_WS('|',location_id,brand,model,type,status,autoupdate_expiry,mac_address,most_recent_user) FROM assets WHERE serial_number='${serial}'`);
  expect(get('GSERIAL001')).toBe(`${s1}|HP|Eigen naam|Chromebook|In gebruik|2029-06-01|02:00:00:00:00:01`);
  expect(get('GSERIAL002')).toBe(`${s3}|HP|X|Chromebook|In gebruik|2029-06-30`);
  expect(get('GSERIAL003')).toBe(`${s1}|HP|Chromebook 11 G8|Chromebook|In gebruik|2029-06-01|02:00:00:00:00:03`);
  expect(get('GSERIAL004')).toBe('');
  // The same list again changes nothing
  await upload(page, csv);
  await page.getByRole('button', { name: 'Controleren' }).click();
  await expect(count(page, 'same')).toHaveText('3');
  await expect(page.getByRole('button', { name: /^✓ Importeren/ })).toHaveCount(0);
});

test('Intune list: overwrite mode, empty cells keep their value, skip mode', async ({ page }) => {
  sql(`INSERT INTO assets (asset_number,location_id,brand,model,serial_number,status,notes) VALUES
    ('IN-1',${s1},'Dell','Oud model','ISERIAL1','In reparatie','blijft staan')`);
  const csv = '"Device name","Managed by","Serial number","Manufacturer","Model","Primary user UPN","Notes"\n'
    + '"PC-1","Intune","ISERIAL1","Dell Inc.","Latitude 5440","x@school.example",""\n'
    + '"PC-2","Intune","System Serial Number","LENOVO","20XX","",""\n';
  await login(page);
  await upload(page, csv);
  await expect(page.locator('.alert-info')).toContainText('Intune');
  await page.getByLabel('Gegevens uit het bestand overnemen').check();
  await page.selectOption('#defaultType', 'Laptop');
  await page.getByRole('button', { name: 'Controleren' }).click();
  await expect(page.locator('main')).toContainText('Model: Oud model → Latitude 5440');
  await expect(page.locator('main')).toContainText('is geen echt serienummer');
  await page.getByRole('button', { name: 'Importeren (2 rijen)' }).click();
  expect(sql("SELECT CONCAT_WS('|',brand,model,type,status,notes) FROM assets WHERE serial_number='ISERIAL1'")).toBe('Dell|Latitude 5440|Laptop|In reparatie|blijft staan');
  expect(sql("SELECT CONCAT_WS('|',brand,IFNULL(serial_number,'geen')) FROM assets WHERE model='20XX'")).toBe('Lenovo|geen');
  await upload(page, csv.replace('Latitude 5440', 'Anders'));
  await page.getByLabel('Overslaan', { exact: true }).check();
  await page.getByRole('button', { name: 'Controleren' }).click();
  await expect(page.locator('main')).toContainText('bestaat al bij asset IN-1');
  await expect(count(page, 'update')).toHaveText('0');
  // A zip from Intune gets a clear answer
  await upload(page, 'PK\x03\x04rest', 'export.zip');
  await expect(page.locator('.alert-danger')).toContainText('Pak een zip eerst uit');
});

test('import never changes an asset of a school without edit rights', async ({ page }) => {
  sql("UPDATE role_permissions SET enabled=1 WHERE role='user' AND permission_key='import_assets'");
  sql(`INSERT INTO assets (asset_number,location_id,brand,model,serial_number,status) VALUES ('RE-1',${s3},'HP','Y','RSERIAL01','In gebruik')`);
  await login(page, 't.kuipers');
  const res = await page.goto('/modules/assets/import.php');
  test.skip(res.status() !== 200, 'role has no import');
  await upload(page, 'Serienummer;Merk;Opmerking\nRSERIAL01;Acer;hack\n');
  await page.getByLabel('Gegevens uit het bestand overnemen').check();
  await page.getByRole('button', { name: 'Controleren' }).click();
  await expect(page.locator('main')).toContainText('geen bewerkrechten');
  await expect(count(page, 'error')).toHaveText('1');
  expect(sql("SELECT brand FROM assets WHERE asset_number='RE-1'")).toBe('HP');
});
