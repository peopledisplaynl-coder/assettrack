// Behaviour that was fixed in 4.4.0.
import { test, expect } from '@playwright/test';
import { login, sql } from './helpers.js';
import { execFileSync } from 'node:child_process';

const loc = (name) => sql(`SELECT id FROM locations WHERE name='${name}'`);
const iso = (days) => new Date(Date.now() + days * 864e5).toISOString().slice(0, 10);

test.beforeAll(() => { execFileSync('bash', ['tools/dev/stack.sh', 'seed'], { stdio: 'ignore' }); });
test.beforeEach(({ page }) => {
  page.on('pageerror', (e) => { throw e; });
  page.on('dialog', (d) => d.accept());
});

test('import: known columns are linked, custom fields, dates and Ja are stored, rooms only at the end', async ({ page }) => {
  sql("INSERT INTO custom_fields (field_name,field_label,field_type,active,sort_order) VALUES ('test_datum','Testdatum','date',1,90)");
  const csv = 'Assetnummer;Merk;Model;Lokaal;Bedrijfskritisch;In reparatie sinds;Testdatum;Vervangingsdatum\n'
    + 'IMP-1;Acer;C1;Nieuw Lokaal;Ja;05-08-2026;1-2-2026;1-3-2027\nIMP-2;Acer;C1;Nieuw Lokaal;Nee;fout;;\nIMP-2;Acer;C1;;;;;\n';
  await login(page);
  await page.goto('/modules/assets/import.php');
  await page.selectOption('select[name="location_id"]', { label: 'OBS De Zonnewijzer' });
  await page.setInputFiles('input[type="file"]', { name: 'x.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) });
  await page.getByRole('button', { name: 'Volgende stap' }).click();
  await expect(page.getByLabel('Lokaal', { exact: true })).toHaveValue('room');
  await expect(page.getByLabel('Testdatum', { exact: true })).toHaveValue('custom_test_datum');
  await page.getByRole('button', { name: 'Controleren' }).click();
  await expect(page.locator('main')).toContainText("Assetnummer 'IMP-2' komt ook voor bij rij 2");
  await expect(page.locator('main')).toContainText("In reparatie sinds: 'fout' is geen geldige datum");
  expect(sql("SELECT COUNT(*) FROM rooms WHERE name='Nieuw Lokaal'")).toBe('0');
  await page.getByRole('button', { name: 'Importeren (2 rijen)' }).click();
  await expect(page.locator('.alert-success')).toContainText('2 asset(s)');
  expect(sql("SELECT CONCAT_WS('|',business_critical,in_repair_since,replacement_due_date,room) FROM assets WHERE asset_number='IMP-1'")).toBe('1|2026-08-05|2027-03-01|Nieuw Lokaal');
  expect(sql("SELECT v.value FROM custom_field_values v JOIN assets a ON a.id=v.asset_id WHERE a.asset_number='IMP-1'")).toBe('2026-02-01');
  expect(sql("SELECT COUNT(*) FROM rooms WHERE name='Nieuw Lokaal'")).toBe('1');
  expect(sql("SELECT COUNT(*) FROM audit_log WHERE action='IMPORT'")).toBe('2');
});

test('dashboard tiles show the same number as the report behind them', async ({ page }) => {
  sql(`INSERT INTO assets (asset_number,location_id,brand,model,status,purchase_date,depreciation_years,warranty_end_date) VALUES
    ('VV-1',${loc('OBS De Zonnewijzer')},'X','Y','In gebruik','${iso(60 - 5 * 365)}',5,'${iso(-5)}'),
    ('VV-2',${loc('OBS De Zonnewijzer')},'X','Y','Afgevoerd','${iso(60 - 5 * 365)}',5,'${iso(-5)}')`);
  for (const user of ['demo', 'r.verbeek']) {
    await page.context().clearCookies();
    await page.goto('/index.php');
    await login(page, user);
    for (const label of ['Vervangen binnen 6 maanden', 'Verlopen Garanties', 'In reparatie']) {
      await page.goto('/dashboard.php');
      const tile = page.locator('a.stat-card', { hasText: label });
      const number = Number((await tile.locator('h3').textContent()).replace(/\D/g, ''));
      await tile.click();
      await expect(page).toHaveURL(/generate\.php/);
      const link = page.locator('a[href*="export=csv"]').first();
      const rows = number ? (await (await page.request.get(await link.getAttribute('href').then((h) => new URL(h, page.url()).href))).text()).trim().split('\n').length : 0;
      if (number) expect(rows, `${user}: ${label}`).toBeGreaterThanOrEqual(number);
      if (label.startsWith('Verv') || label.startsWith('Verl')) {
        await expect(page.locator('main')).toContainText('VV-1');
        await expect(page.locator('main')).not.toContainText('VV-2');
      }
    }
  }
  // Without the right to see reports: status tiles open the filtered list, the others are no link.
  await page.context().clearCookies();
  await login(page, 't.kuipers');
  await expect(page.locator('a.stat-card', { hasText: 'Verlopen Garanties' })).toHaveCount(0);
  await page.locator('a.stat-card', { hasText: 'In reparatie' }).click();
  await expect(page).toHaveURL(/assets\/\?status=In\+reparatie/);
});

test('edit form keeps what was typed after an error, and keeps an unlisted room', async ({ page }) => {
  const id = sql("SELECT id FROM assets ORDER BY id LIMIT 1");
  sql(`UPDATE assets SET room='Oude naam' WHERE id=${id}`);
  await login(page);
  await page.goto(`/modules/assets/edit.php?id=${id}`);
  await expect(page.locator('#roomSelect')).toHaveValue('Oude naam');
  await page.fill('input[name="model"]', 'Getypt model');
  await page.fill('input[name="mac_address"]', 'fout');
  await page.getByRole('button', { name: 'Opslaan' }).click();
  await expect(page.locator('.alert-danger')).toContainText('MAC');
  await expect(page.locator('input[name="model"]')).toHaveValue('Getypt model');
  await page.fill('input[name="mac_address"]', '');
  await page.getByRole('button', { name: 'Opslaan' }).click();
  await expect(page.locator('.alert-success')).toBeVisible();
  expect(sql(`SELECT CONCAT(model,'|',room) FROM assets WHERE id=${id}`)).toBe('Getypt model|Oude naam');
});

test('renaming a room moves its assets along; a double name is refused', async ({ page }) => {
  const [id, name, location] = sql("SELECT r.id, r.name, r.location_id FROM rooms r JOIN assets a ON a.room=r.name AND a.location_id=r.location_id LIMIT 1").split('\t');
  const other = sql(`SELECT name FROM rooms WHERE location_id=${location} AND id<>${id} AND active=1 LIMIT 1`);
  const count = sql(`SELECT COUNT(*) FROM assets WHERE location_id=${location} AND room='${name}'`);
  await login(page);
  const rename = async (to) => {
    await page.goto(`/modules/settings/locations.php?action=rooms&edit=${id}`);
    const form = page.locator('form', { has: page.locator('input[name="post_action"][value="room_update"]') });
    await form.locator('input[name="name"]').fill(to);
    await form.locator('button[type="submit"]').first().click();
  };
  await rename(other);
  await expect(page.locator('.alert-danger')).toContainText('al een ruimte');
  await rename('Hernoemd lokaal');
  await expect(page.locator('.alert-success')).toContainText(`${count} asset(s) aangepast`);
  expect(sql(`SELECT COUNT(*) FROM assets WHERE location_id=${location} AND room='Hernoemd lokaal'`)).toBe(count);
});

test('location rights of an existing user can be changed, within the rights of the manager', async ({ page }) => {
  const [s1, s2, s3] = sql('SELECT id FROM locations ORDER BY id').split('\n');
  const uid = sql("SELECT id FROM users WHERE username='t.kuipers'");
  const rights = () => sql(`SELECT GROUP_CONCAT(location_id,':',can_view,can_edit ORDER BY location_id) FROM user_locations WHERE user_id=${uid}`);
  await login(page, 'r.verbeek');
  await page.goto(`/modules/users/edit.php?id=${uid}`);
  await expect(page.locator(`input[name="location_${s3}_view"]`)).toHaveCount(0);
  await page.check(`input[name="location_${s2}_view"]`);
  await page.getByRole('button', { name: 'Opslaan' }).click();
  await expect(page.locator('.alert-success')).toContainText('bijgewerkt');
  expect(rights()).toBe(`${s1}:11,${s2}:10`);
  // Forged field for a school that is not his
  await page.goto(`/modules/users/edit.php?id=${uid}`);
  await page.evaluate((s) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = `location_${s}_edit`; i.value = '1'; document.querySelector('main form').append(i); }, s3);
  await page.uncheck(`input[name="location_${s2}_view"]`);
  await page.getByRole('button', { name: 'Opslaan' }).click();
  expect(rights()).toBe(`${s1}:11`);
  expect(sql(`SELECT COUNT(*) FROM audit_log WHERE table_name='users' AND record_id=${uid}`)).toBe('2');
  // Not on your own account
  await page.goto(`/modules/users/edit.php?id=${sql("SELECT id FROM users WHERE username='r.verbeek'")}`);
  await expect(page.locator('input[name="location_rights"]')).toHaveCount(0);
});

test('logo upload refuses SVG, audit log filter is safe and readable', async ({ page }) => {
  await login(page);
  await page.goto('/modules/settings/appearance.php');
  await page.setInputFiles('input[name="app_logo"]', { name: 'logo.png', mimeType: 'image/png', buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>') });
  await page.locator('form', { has: page.locator('input[name="app_logo"]') }).locator('button[type="submit"]').click();
  await expect(page.locator('.alert-danger')).toContainText('logo');
  const res = await page.goto("/modules/settings/system.php?date=2026-01-01'%20OR%20'1'='1");
  expect(res.status()).toBe(200);
  await expect(page.locator('main')).toContainText('wijzigde AT-');
  await page.goto(`/modules/settings/system.php?date=1999-01-01`);
  await expect(page.locator('main')).toContainText('Totaal 0 records');
});

test('offline: a clear page, and no asset pages in the cache', async ({ page, context }) => {
  await login(page);
  await page.evaluate(() => navigator.serviceWorker.ready);
  await page.goto('/modules/assets/index.php');
  const cached = await page.evaluate(async () => (await Promise.all((await caches.keys()).map(async (k) => (await (await caches.open(k)).keys()).map((r) => new URL(r.url).pathname)))).flat());
  expect(cached.length).toBeGreaterThan(2);
  expect(cached.filter((p) => p.endsWith('.php') || p.endsWith('/'))).toEqual([]);
  await context.setOffline(true);
  await page.goto('/dashboard.php').catch(() => {});
  await expect(page.locator('body')).toContainText('Geen internetverbinding');
});
