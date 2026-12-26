// Loans and fault reports (4.6.0).
import { test, expect, request as api } from '@playwright/test';
import { login, sql } from './helpers.js';
import { execFileSync } from 'node:child_process';
import { readdirSync, rmSync, mkdirSync, readFileSync } from 'node:fs';

const MAIL = 'tests/.tmp/mail';
let s1, s3;
const free = (loc, n = 0) => sql(`SELECT a.id, a.asset_number, a.status, a.assigned_to FROM assets a WHERE a.location_id=${loc} AND a.status='In gebruik' AND a.assigned_to IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM asset_loans l WHERE l.asset_id=a.id) AND NOT EXISTS (SELECT 1 FROM asset_issues i WHERE i.asset_id=a.id) ORDER BY a.id LIMIT 1 OFFSET ${n}`).split('\t');
const state = (id) => sql(`SELECT CONCAT(status,'|',IFNULL(assigned_to,'')) FROM assets WHERE id=${id}`);
const token = async (page) => { await page.goto('/modules/users/profile.php'); return page.locator('input[name="csrf_token"]').first().getAttribute('value'); };

test.beforeAll(() => {
  execFileSync('bash', ['tools/dev/stack.sh', 'seed'], { stdio: 'ignore' });
  [s1, , s3] = sql('SELECT id FROM locations ORDER BY id').split('\n');
});
test.beforeEach(({ page }) => {
  page.on('pageerror', (e) => { throw e; });
  page.on('dialog', (d) => d.accept());
});

test('lend with signature and terms, form, take back with a defect', async ({ page }) => {
  const [id, nr, , before] = free(s1);
  await login(page, 't.kuipers');
  await page.goto('/modules/assets/');
  await page.getByRole('link', { name: 'Uitleen' }).click();
  await page.fill('#loanCode', nr); await page.keyboard.press('Enter');
  await expect(page).toHaveURL(new RegExp(`loan\\.php\\?asset=${id}`));
  await page.fill('#borrower', 'Groep 5, leerling <b>9</b>');
  const due = new Date(Date.now() + 7 * 864e5).toISOString().slice(0, 10);
  await page.fill('#due', due);
  await page.check('input[name="agreed"]');
  await page.locator('summary', { hasText: 'Handtekening' }).click();
  await page.locator('#pad').scrollIntoViewIfNeeded();
  const box = await page.locator('#pad').boundingBox();
  await page.mouse.move(box.x + 30, box.y + 60); await page.mouse.down(); await page.mouse.move(box.x + 160, box.y + 100, { steps: 5 }); await page.mouse.up();
  await page.getByRole('button', { name: 'Uitlenen' }).click();
  await expect(page).toHaveURL(/receipt\.php/);
  await expect(page.locator('main')).toContainText('Groep 5, leerling <b>9</b>');
  await expect(page.getByAltText('Handtekening')).toBeVisible();
  expect(state(id)).toBe('In gebruik|Groep 5, leerling <b>9</b>');

  // Not twice
  await page.goto(`/modules/loans/loan.php?asset=${id}`);
  await expect(page.locator('.alert-danger')).toContainText('al uitgeleend');
  const t = await token(page);
  await page.request.post(`/modules/loans/loan.php?asset=${id}`, { form: { csrf_token: t, borrower: 'Tweede', agreed: '1' } });
  expect(sql(`SELECT COUNT(*) FROM asset_loans WHERE asset_id=${id}`)).toBe('1');

  // The same number now leads to taking back
  await page.goto('/modules/loans/');
  await page.fill('#loanCode', nr); await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/return\.php/);
  await page.check('input[name="defect"]');
  await page.getByRole('button', { name: 'Innemen' }).click();
  await expect(page.locator('.alert-danger')).toContainText('wat er kapot is');
  await page.fill('#note', 'Scharnier los');
  await page.getByRole('button', { name: 'Innemen' }).click();
  await expect(page.locator('.alert-success')).toContainText('Het defect staat bij Meldingen');
  expect(state(id)).toBe(`In gebruik|${before}`);
  expect(sql(`SELECT CONCAT(IFNULL(signature,'weg'),'|',return_note) FROM asset_loans WHERE asset_id=${id}`)).toBe('weg|Scharnier los');
  expect(sql(`SELECT description FROM asset_issues WHERE asset_id=${id}`)).toBe('Scharnier los');
});

test('repair: status goes along and comes back, also with two reports', async ({ page }) => {
  const [id] = free(s1);
  const before = state(id);
  await login(page, 't.kuipers');
  const ids = [];
  for (const text of ['Scherm knippert', 'Accu loopt snel leeg']) {
    await page.goto(`/modules/assets/view.php?id=${id}`);
    await page.getByRole('link', { name: 'Defect melden' }).click();
    await page.fill('#d', text);
    await page.getByRole('button', { name: 'Melding versturen' }).click();
    await expect(page.locator('#meldingen')).toContainText(text);
    ids.push(sql('SELECT MAX(id) FROM asset_issues'));
  }
  const set = async (issue, status, extra = {}) => {
    await page.goto(`/modules/issues/issue.php?id=${issue}`);
    await page.selectOption('#iStatus', status);
    for (const [sel, v] of Object.entries(extra)) await page.fill(sel, v);
    await page.getByRole('button', { name: 'Opslaan' }).click();
  };
  await set(ids[0], 'repair', { '#iCost': 'veel' });
  await expect(page.locator('.alert-danger')).toContainText('geen geldig bedrag');
  await set(ids[0], 'repair', { '#iSupplier': 'Reparatiebalie' });
  expect(state(id)).toMatch(/^In reparatie/);
  expect(sql(`SELECT in_repair_since=CURDATE() FROM assets WHERE id=${id}`)).toBe('1');
  await set(ids[1], 'repair');
  await set(ids[0], 'done', { '#iCost': '45,50', '#iNotes': 'Kabel vervangen' });
  expect(state(id)).toMatch(/^In reparatie/);
  await set(ids[1], 'done', { '#iCost': '10' });
  expect(state(id)).toBe(before);
  await page.goto(`/modules/assets/view.php?id=${id}`);
  await expect(page.locator('#meldingen')).toContainText('totaal € 55,50');
});

test('rights: other school and view-only users', async ({ page }) => {
  const [far] = free(s3);
  sql(`INSERT INTO asset_loans (asset_id,borrower,loaned_at) VALUES (${far},'Geheime lener',NOW())`);
  const loan = sql('SELECT MAX(id) FROM asset_loans');
  sql(`INSERT INTO asset_issues (asset_id,description,created_at) VALUES (${far},'Geheime melding',NOW())`);
  const issue = sql('SELECT MAX(id) FROM asset_issues');
  await login(page, 't.kuipers');
  const t = await token(page);
  for (const url of [`loans/loan.php?asset=${far}`, `loans/return.php?id=${loan}`, `loans/receipt.php?id=${loan}`, `issues/issue.php?id=${issue}`, `issues/report.php?id=${far}`]) {
    expect((await page.request.get(`/modules/${url}`)).status(), url).toBe(403);
    expect((await page.request.post(`/modules/${url}`, { form: { csrf_token: t, status: 'done', description: 'abcdef', borrower: 'x' } })).status(), url).toBe(403);
  }
  for (const list of ['loans/', 'issues/']) expect(await (await page.request.get(`/modules/${list}`)).text()).not.toContain('Geheime');
  expect(await (await page.request.get(`/modules/loans/?code=${far}`)).text()).not.toContain('Geheime');

  await page.context().clearCookies();
  await login(page, 'b.hoekstra');   // visitor, may only look at school 3
  const v = await token(page);
  expect((await page.request.get('/modules/loans/')).status()).toBe(403);
  expect((await page.request.get(`/modules/issues/issue.php?id=${issue}`)).status()).toBe(200);
  expect((await page.request.post(`/modules/issues/issue.php?id=${issue}`, { form: { csrf_token: v, status: 'done' } })).status()).toBe(403);
  expect(sql(`SELECT status FROM asset_issues WHERE id=${issue}`)).toBe('open');
  expect((await page.goto('/modules/settings/service.php')).status()).toBe(403);
});

test('reporting without logging in: off by default, shows nothing, limited, mails', async ({ page, baseURL }) => {
  const [id, nr] = free(s1);
  const model = sql(`SELECT model FROM assets WHERE id=${id}`);
  await page.goto(`/modules/assets/scan.php?id=${id}`);
  await expect(page).toHaveURL(/index\.php/);
  await page.goto(`/modules/issues/report.php?id=${id}`);
  await expect(page).toHaveURL(/index\.php/);

  await page.context().clearCookies();
  await login(page);
  await page.goto('/modules/settings/service.php');
  await page.check('input[name="public_reports"]'); await page.check('input[name="issue_notify"]');
  await page.getByRole('button', { name: 'Opslaan' }).click();
  await expect(page.locator('.alert-success')).toBeVisible();
  sql("UPDATE companies SET reminder_from='assettrack@lindewaard.example'");   // the test server has an IP address as name
  sql(`UPDATE locations SET reminder_emails='school1@lindewaard.example' WHERE id=${s1}`);
  sql("UPDATE locations SET reminder_emails='ander@lindewaard.example' WHERE id=" + s3);
  rmSync(MAIL, { recursive: true, force: true }); mkdirSync(MAIL, { recursive: true });

  await page.context().clearCookies();
  await page.goto(`/modules/assets/scan.php?id=${id}`);
  await page.getByRole('link', { name: 'Defect melden' }).click();
  for (const secret of [nr, model]) await expect(page.locator('body')).not.toContainText(secret);
  await page.fill('#d', 'Toets A ontbreekt'); await page.fill('#n', 'Groep 7');
  await page.getByRole('button', { name: 'Melding versturen' }).click();
  await expect(page.locator('body')).toContainText('Bedankt');
  expect(sql(`SELECT CONCAT(description,'|',reporter_name,'|',IFNULL(reported_by,'-')) FROM asset_issues WHERE asset_id=${id}`)).toBe('Toets A ontbreekt|Groep 7|-');
  const files = readdirSync(MAIL);
  expect(files.length).toBe(1);
  expect(readFileSync(`${MAIL}/${files[0]}`, 'utf8')).toContain('To: school1@lindewaard.example');

  const anon = await api.newContext({ baseURL });
  const send = async (asset, extra = {}) => {
    const html = await (await anon.get(`/modules/issues/report.php?id=${asset}`)).text();
    return (await anon.post(`/modules/issues/report.php?id=${asset}`, { form: { csrf_token: html.match(/csrf_token" value="([0-9a-f]+)/)[1], description: 'nog een melding', ...extra } })).text();
  };
  const count = () => Number(sql('SELECT COUNT(*) FROM asset_issues'));
  const n = count();
  const unknown = await send(999999);              // same answer for an asset that does not exist
  expect(unknown).toContain('Bedankt');
  await send(id, { website: 'spam' });             // robot
  expect(count()).toBe(n);
  for (let k = 0; k < 4; k++) await send(id);      // at most three open ones per asset
  expect(count()).toBe(n + 2);
  // After logging in from the scan page you still land on the asset
  await page.goto(`/modules/assets/scan.php?id=${id}`);
  await page.getByRole('link', { name: 'Inloggen' }).click();
  await page.fill('input[name="username"]', 't.kuipers'); await page.fill('input[name="password"]', 'demo1234');
  await page.click('button[type="submit"]');
  await expect(page).toHaveURL(new RegExp(`scan\\.php\\?id=${id}`));
  await expect(page.getByRole('link', { name: 'Uitlenen' })).toBeVisible();
});

test('dashboard and reminder mail mention late loans and old reports', async ({ page }) => {
  await login(page);
  await expect(page.locator('main')).toContainText('1 uitgeleend apparaat is te laat');
  await page.getByRole('link', { name: 'uitgeleend apparaat is te laat' }).click();
  await expect(page.locator('main')).toContainText('Groep 8, leerling 03');
  await page.goto('/modules/settings/reminders.php');
  await expect(page.locator('main')).toContainText('Uitgeleend en te laat terug');
  await expect(page.locator('main')).toContainText('Melding langer dan een week open');
});
