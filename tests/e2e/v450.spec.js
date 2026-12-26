// Stocktaking rounds and e-mail reminders (4.5.0).
import { test, expect } from '@playwright/test';
import { login, sql } from './helpers.js';
import { execFileSync } from 'node:child_process';
import { readdirSync, readFileSync, rmSync, mkdirSync } from 'node:fs';

const MAIL = 'tests/.tmp/mail';
const mails = () => readdirSync(MAIL).sort().map((f) => {
  const raw = readFileSync(`${MAIL}/${f}`, 'utf8');
  const parts = [...raw.matchAll(/base64\r\n\r\n([\s\S]*?)--at-/g)].map((m) => Buffer.from(m[1], 'base64').toString());
  return { to: raw.match(/^To: (.*)\r/m)[1], from: raw.match(/^From: .*<(.*)>/m)[1], text: parts[0], html: parts[1] };
});
let s1, s2, s3;

test.beforeAll(() => {
  execFileSync('bash', ['tools/dev/stack.sh', 'seed'], { stdio: 'ignore' });
  [s1, s2, s3] = sql('SELECT id FROM locations ORDER BY id').split('\n');
});
test.beforeEach(({ page }) => {
  page.on('pageerror', (e) => { throw e; });
  page.on('dialog', (d) => d.accept());
});

test('a round: start, scan, other room, unexpected, finish, update rooms, export', async ({ page }) => {
  const own = sql(`SELECT id, asset_number, room FROM assets WHERE location_id=${s1} AND status<>'Afgevoerd' AND room IS NOT NULL ORDER BY id LIMIT 3`).split('\n').map((r) => r.split('\t'));
  const total = Number(sql(`SELECT COUNT(*) FROM assets WHERE location_id=${s1} AND status<>'Afgevoerd'`));
  sql(`UPDATE assets SET model='Geheim model' WHERE location_id=${s3}`);
  const [farId, farNr, farModel] = sql(`SELECT id, asset_number, model FROM assets WHERE location_id=${s3} LIMIT 1`).split('\t');
  const otherRoom = sql(`SELECT name FROM rooms WHERE location_id=${s1} AND name<>'${own[1][2]}' LIMIT 1`);
  await login(page, 't.kuipers');
  await page.goto('/modules/assets/');
  await page.getByRole('link', { name: 'Inventarisatie' }).click();
  await page.getByRole('button', { name: 'Ronde starten' }).click();
  await expect(page).toHaveURL(/scan\.php\?id=\d+/);
  await expect(page.locator('#invExpected')).toHaveText(String(total));

  // QR code of a label with an old domain, through the camera callback; twice in a row counts once
  await page.evaluate((id) => { window.invOnCode(`https://oud.example/modules/assets/scan.php?id=${id}`); window.invOnCode(`https://oud.example/modules/assets/scan.php?id=${id}`); }, own[0][0]);
  await expect(page.locator('#invResult')).toHaveClass('found');
  await expect(page.locator('#invLog li')).toHaveCount(1);
  // Hand scanner: types fast and presses Enter; the room is kept
  await page.selectOption('#invRoomNow', otherRoom);
  await page.fill('#invCode', own[1][1]); await page.keyboard.press('Enter');
  await page.fill('#invCode', 'BESTAAT-NIET'); await page.keyboard.press('Enter');
  await page.fill('#invCode', farNr); await page.keyboard.press('Enter');
  await expect(page.locator('#invLog li')).toHaveCount(4);
  await expect(page.locator('#invResult')).toContainText('hoort bij een andere locatie');
  await expect(page.locator('body')).not.toContainText(farModel);   // no details of a school without access
  await expect(page.locator('#invLog')).toContainText(`Staat geregistreerd in ${own[1][2]}`);
  await expect(page.locator('#invLog')).toContainText('Geen asset gevonden bij BESTAAT-NIET');
  await expect(page.locator('#invFound')).toHaveText('2');

  await page.getByRole('link', { name: 'Klaar, naar resultaat' }).click();
  await expect(page.locator('#groep-missing summary')).toContainText(`(${total - 2})`);
  await expect(page.locator('#groep-unexpected')).toContainText('Andere locatie');
  await expect(page.locator('#groep-unexpected')).not.toContainText(farModel);
  await expect(page.locator(`a[href$="view.php?id=${farId}"]`)).toHaveCount(0);
  // Damaged label: tick off by hand, and undo
  const row = page.locator('#groep-missing tr', { hasText: own[2][1] });
  await row.getByRole('button', { name: 'Gevonden' }).click();
  await expect(page.locator('#groep-missing summary')).toContainText(`(${total - 3})`);
  await page.locator('#groep-found summary').click();
  await page.locator('#groep-found tr', { hasText: own[2][1] }).getByRole('button', { name: 'Ongedaan' }).click();
  await expect(page.locator('#groep-missing summary')).toContainText(`(${total - 2})`);

  await page.getByRole('button', { name: 'Ronde afronden' }).click();
  await expect(page.locator('#groep-missing summary')).toContainText('Vermist');
  expect(sql(`SELECT room FROM assets WHERE id=${own[1][0]}`)).toBe(own[1][2]);   // nothing changed yet
  await page.locator('#groep-room').getByRole('button', { name: 'Ruimte bijwerken' }).click();
  await expect(page.locator('.alert-success')).toContainText('1 asset(s)');
  expect(sql(`SELECT room FROM assets WHERE id=${own[1][0]}`)).toBe(otherRoom);
  await page.goto(`/modules/assets/view.php?id=${own[1][0]}`);
  await expect(page.locator('main')).toContainText(`in ${otherRoom}`);

  const id = sql('SELECT MAX(id) FROM inventory_rounds');
  await page.context().clearCookies();
  await login(page, 'r.verbeek');
  const csv = await (await page.request.get(`/modules/inventory/round.php?id=${id}&export=csv`)).text();
  expect(csv.trim().split('\n').length).toBe(1 + total + 1);
  expect(csv).toContain(`Vermist;${own[2][1]}`);
  // Scanning in a finished round is refused
  await page.goto('/modules/users/profile.php');
  const token = await page.locator('input[name="csrf_token"]').first().getAttribute('value');
  expect((await page.request.post(`/modules/inventory/scan.php?id=${id}`, { form: { csrf_token: token, code: own[2][1] } })).status()).toBe(409);
});

test('a round per room; rights per location and role', async ({ page }) => {
  const [room, n] = sql(`SELECT room, COUNT(*) FROM assets WHERE location_id=${s3} AND status<>'Afgevoerd' AND room IS NOT NULL GROUP BY room LIMIT 1`).split('\t');
  await login(page);
  await page.goto('/modules/inventory/');
  await page.selectOption('#invLocation', s3);
  await page.selectOption('#invRoom', room);
  await page.getByRole('button', { name: 'Ronde starten' }).click();
  await expect(page.locator('#invExpected')).toHaveText(n);
  const id = new URL(page.url()).searchParams.get('id');
  const nr = sql(`SELECT asset_number FROM assets WHERE location_id=${s3} LIMIT 1`);

  const attempt = async (user) => {
    await page.context().clearCookies();
    await login(page, user, 'demo1234', user === 'b.hoekstra' ? 'SBO De Kompasroos' : undefined);
    await page.goto('/modules/users/profile.php');
    const token = await page.locator('input[name="csrf_token"]').first().getAttribute('value');
    const scan = await page.request.post(`/modules/inventory/scan.php?id=${id}`, { form: { csrf_token: token, code: nr } });
    const view = await page.request.get(`/modules/inventory/round.php?id=${id}`);
    const close = await page.request.post(`/modules/inventory/round.php?id=${id}`, { form: { csrf_token: token, action: 'close' } });
    return [scan.status(), view.status(), close.status()];
  };
  expect(await attempt('t.kuipers')).toEqual([403, 403, 403]);          // other school
  expect((await attempt('b.hoekstra'))[0]).toBe(403);                   // visitor: no permission
  sql("UPDATE role_permissions SET enabled=1 WHERE role='visitor' AND permission_key='do_inventory'");
  expect(await attempt('b.hoekstra')).toEqual([403, 200, 403]);         // view-only: may look, not count
  expect(sql(`SELECT CONCAT(status, '|', (SELECT COUNT(*) FROM inventory_items WHERE round_id=${id} AND found_at IS NOT NULL)) FROM inventory_rounds WHERE id=${id}`)).toBe('open|0');
  // Without a security token nothing happens either
  expect((await page.request.post(`/modules/inventory/scan.php?id=${id}`, { form: { code: nr } })).status()).toBe(401);
});

test('no connection: the scan is clearly reported as not saved', async ({ page, context }) => {
  await login(page, 't.kuipers');
  await page.goto('/modules/inventory/');
  await page.getByRole('button', { name: 'Ronde starten' }).click();
  await expect(page.locator('#invCode')).toBeVisible();
  await context.setOffline(true);
  await page.fill('#invCode', 'AT-00001'); await page.keyboard.press('Enter');
  await expect(page.locator('#invResult')).toContainText('NIET opgeslagen');
});

test('reminders: settings, test mail, cron, own school only, not twice', async ({ page, request }) => {
  rmSync(MAIL, { recursive: true, force: true }); mkdirSync(MAIL, { recursive: true });
  const day = (n) => sql(`SELECT DATE_ADD(CURDATE(), INTERVAL ${n} DAY)`);
  sql(`UPDATE assets SET warranty_end_date=NULL, replacement_due_date='2099-01-01', autoupdate_expiry=NULL, in_repair_since=NULL`);
  const [a1] = sql(`SELECT id FROM assets WHERE location_id=${s1} LIMIT 2`).split('\n');
  const a3 = sql(`SELECT id FROM assets WHERE location_id=${s3} LIMIT 1`);
  sql(`UPDATE assets SET warranty_end_date='${day(20)}', model='Garantie-een' WHERE id=${a1}`);
  sql(`UPDATE assets SET status='In reparatie', in_repair_since='${day(-45)}', model='Reparatie-drie' WHERE id=${a3}`);

  await login(page);
  await page.goto('/modules/settings/reminders.php');
  await page.check('input[name="enabled"]');
  await page.getByRole('button', { name: 'Opslaan' }).click();
  await expect(page.locator('.alert-danger')).toContainText('minstens één ontvanger');
  await page.fill('#rAll', 'geen-adres');
  await page.getByRole('button', { name: 'Opslaan' }).click();
  await expect(page.locator('.alert-danger')).toContainText("'geen-adres' is geen geldig");
  await page.fill('#rAll', 'ict@lindewaard.example');
  await page.fill(`#rLoc${s1}`, 'school1@lindewaard.example');
  await page.fill(`#rLoc${s2}`, 'school2@lindewaard.example');
  await page.fill('#rFrom', 'assettrack@lindewaard.example');
  await page.getByRole('button', { name: 'Opslaan' }).click();
  await expect(page.locator('.alert-success')).toContainText('opgeslagen');
  await page.getByRole('button', { name: 'Testmail naar mijzelf' }).click();
  await expect(page.locator('.alert-success')).toContainText('Testmail verstuurd');
  expect(mails().length).toBe(1);

  expect((await request.get('/cron.php')).status()).toBe(403);
  expect((await request.get('/cron.php?key=fout')).status()).toBe(403);
  const url = await page.locator('code', { hasText: 'cron.php?key=' }).textContent();
  expect(await (await request.get(url)).text()).toContain('2 mail(s) verstuurd, 1 ontvanger(s) zonder meldingen');
  const sent = mails().slice(1);
  const all = sent.find((m) => m.to === 'ict@lindewaard.example'), one = sent.find((m) => m.to === 'school1@lindewaard.example');
  expect(all.text).toContain('Garantie-een'); expect(all.text).toContain('Reparatie-drie');
  expect(one.text).toContain('Garantie-een'); expect(one.text).not.toContain('Reparatie-drie');
  expect(all.from).toBe('assettrack@lindewaard.example');
  expect(one.html).toContain(`/modules/assets/view.php?id=${a1}`);
  expect(await (await request.get(url)).text()).toContain('geen herinnering gepland');
  expect(mails().length).toBe(3);
  // The command line needs no key
  const cli = execFileSync('php', ['cron.php'], { env: { ...process.env, ASSETTRACK_CONFIG: 'tests/.tmp/config.php' } }).toString();
  expect(cli).toContain('geen herinnering gepland');

  await page.context().clearCookies();
  await login(page, 'r.verbeek');
  expect((await page.goto('/modules/settings/reminders.php')).status()).toBe(403);
});
