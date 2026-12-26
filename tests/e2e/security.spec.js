// Access rules per role and location, against the demo school.
//   t.kuipers  = user,  school 1 only      r.verbeek = admin, schools 1 + 2
//   b.hoekstra = visitor, school 3 (view)  demo      = superadmin
// Every request is sent by hand (not through the screens), because hiding a button
// is not protection: the server itself must refuse.
import { test, expect, request } from '@playwright/test';
import { sql } from './helpers.js';
import { execFileSync } from 'node:child_process';

const PW = 'demo1234';
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAEElEQVR4nGP4z8AARAwQCgAf7gP9i18U1AAAAABJRU5ErkJggg==', 'base64');
const one = (query) => sql(query);

class Client {
  static async create(baseURL, user, { password = PW, location, remember = false } = {}) {
    const c = new Client();
    c.http = await request.newContext({ baseURL });
    if (user) {
      c.last = await c.login(user, password, remember);
      await c.http.get('/select_location.php');
      if (location) await c.post('/switch_location.php', { location_id: location });
    }
    return c;
  }
  async token(path = '/modules/users/profile.php') {
    const html = await (await this.http.get(path)).text();
    return html.match(/name="csrf_token" value="([0-9a-f]+)"/)?.[1] ?? '';
  }
  async login(username, password, remember = false) {
    const form = { csrf_token: await this.token('/index.php'), username, password };
    if (remember) form.remember_me = '1';
    return this.http.post('/index.php', { form });
  }
  async post(path, form, options = {}) {
    return this.http.post(path, { form: { csrf_token: await this.token(), ...form }, ...options });
  }
  get(path, options) { return this.http.get(path, options); }
}

let base, school1, school2, school3;
const assetIn = (location, offset = 0) => Number(one(`SELECT id FROM assets WHERE location_id=${location} ORDER BY id LIMIT 1 OFFSET ${offset}`));
const field = (id, column) => one(`SELECT ${column} FROM assets WHERE id=${id}`);

test.beforeAll(async ({}, info) => {
  execFileSync('bash', ['tools/dev/stack.sh', 'seed'], { stdio: 'ignore' });
  base = info.project.use.baseURL;
  [school1, school2, school3] = one('SELECT id FROM locations ORDER BY id').split('\n').map(Number);
});

test('a user of school 1 cannot see an asset of school 3', async () => {
  const user = await Client.create(base, 't.kuipers');
  const id = assetIn(school3);
  const serial = field(id, 'serial_number');
  const res = await user.get(`/modules/assets/view.php?id=${id}`);
  expect(res.status()).toBe(403);
  expect(await res.text()).not.toContain(serial);
  for (const url of [`scan.php?id=${id}`, `scan.php?asset=${field(id, 'asset_number')}`]) {
    const html = await (await user.get(`/modules/assets/${url}`)).text();
    expect(html).toContain('geen toegang');
    expect(html).not.toContain(field(id, 'model'));
  }
  const label = await user.post('/modules/labels/print.php', { 'asset_ids[]': id, format: 'medium', show_serial: '1' });
  expect(await label.text()).not.toContain(serial);
  // Own school still works, everywhere.
  const own = assetIn(school1);
  expect((await user.get(`/modules/assets/view.php?id=${own}`)).status()).toBe(200);
  expect(await (await user.get(`/modules/assets/scan.php?id=${own}`)).text()).toContain(field(own, 'model'));
});

test('a user of school 1 cannot change assets of school 3', async () => {
  const user = await Client.create(base, 't.kuipers');
  const id = assetIn(school3, 1);
  const other = assetIn(school3, 2);
  const own = assetIn(school1);
  const before = one(`SELECT * FROM assets WHERE id=${id}`);

  await user.post('/modules/assets/bulk_edit.php', { action: 'bulk_update', field_name: 'notes', field_value: 'X', 'asset_ids[]': id });
  await user.post('/modules/assets/bulk_edit.php', { action: 'bulk_update', field_name: 'location_id', field_value: school1, 'asset_ids[]': id });
  await user.post('/modules/assets/copy_asset.php', { action: 'copy', source_id: own, 'target_ids[]': id, 'copy_fields[]': 'room' });
  await user.post('/modules/assets/template_sync.php?template_id=1', { action: 'sync', template_id: 1, 'asset_ids[]': id, 'sync_fields[]': 'cpu' });
  await user.post('/modules/assets/index.php', { bulk_action: 'change_status', action_value: 'Afgevoerd', 'asset_ids[]': id });
  await user.post(`/modules/assets/edit.php?id=${id}`, { brand: 'X', model: 'X' });
  expect(one(`SELECT * FROM assets WHERE id=${id}`)).toBe(before);

  await user.post('/modules/assets/relations.php', { action: 'add', asset_id: id, related_id: other });
  await user.post('/modules/assets/relations.php', { action: 'add', asset_id: own, related_id: id });
  expect(one(`SELECT COUNT(*) FROM asset_relations WHERE (asset_id=${id} AND related_id=${other}) OR (asset_id=${own} AND related_id=${id})`)).toBe('0');

  await user.http.post(`/modules/assets/images.php?id=${id}`, { multipart: {
    csrf_token: await user.token(), action: 'upload', image: { name: 'a.png', mimeType: 'image/png', buffer: PNG } } });
  expect(one(`SELECT COUNT(*) FROM asset_images WHERE asset_id=${id}`)).toBe('0');
});

test('the same actions do work on the own school', async () => {
  const user = await Client.create(base, 't.kuipers');
  const a = assetIn(school1, 3);
  const b = assetIn(school1, 4);
  await user.post('/modules/assets/bulk_edit.php', { action: 'bulk_update', field_name: 'notes', field_value: 'Eigen school', 'asset_ids[]': a });
  expect(field(a, 'notes')).toBe('Eigen school');
  await user.post('/modules/assets/index.php', { bulk_action: 'change_status', action_value: 'In reparatie', 'asset_ids[]': a });
  expect(field(a, 'status')).toBe('In reparatie');
  expect(Number(one(`SELECT COUNT(*) FROM audit_log WHERE table_name='assets' AND record_id=${a} AND action='BULK_UPDATE'`))).toBe(2);
  await user.post('/modules/assets/copy_asset.php', { action: 'copy', source_id: a, 'target_ids[]': b, 'copy_fields[]': 'notes' });
  expect(field(b, 'notes')).toBe('Eigen school');
  await user.post('/modules/assets/relations.php', { action: 'add', asset_id: a, related_id: b });
  const rel = one(`SELECT id FROM asset_relations WHERE asset_id=${a} AND related_id=${b}`);
  expect(rel).not.toBe('');
  await user.post('/modules/assets/relations.php', { action: 'delete', asset_id: b, relation_id: rel });
  expect(one(`SELECT COUNT(*) FROM asset_relations WHERE id=${rel}`)).toBe('0');
  await user.http.post(`/modules/assets/images.php?id=${a}`, { multipart: {
    csrf_token: await user.token(), action: 'upload', image: { name: 'a.png', mimeType: 'image/png', buffer: PNG } } });
  expect(one(`SELECT COUNT(*) FROM asset_images WHERE asset_id=${a}`)).toBe('1');
  const label = await user.post('/modules/labels/print.php', { 'asset_ids[]': a, format: 'medium', show_serial: '1' });
  expect(await label.text()).toContain(field(a, 'asset_number'));
});

test('an admin of schools 1 and 2 cannot delete assets of school 3, but can on own schools', async () => {
  const admin = await Client.create(base, 'r.verbeek', { location: school1 });
  const id = assetIn(school3, 4);
  await admin.post(`/modules/assets/delete.php?id=${id}`, { confirm: 'DELETE' });
  await admin.post('/modules/assets/index.php', { bulk_action: 'delete_assets', 'asset_ids[]': id });
  await admin.post('/modules/assets/bulk_edit.php', { action: 'bulk_update', field_name: 'delete_assets', 'asset_ids[]': id });
  expect(one(`SELECT COUNT(*) FROM assets WHERE id=${id}`)).toBe('1');

  const own = assetIn(school2, 5);   // other school than the selected one, but editable
  await admin.http.post(`/modules/assets/images.php?id=${own}`, { multipart: {
    csrf_token: await admin.token(), action: 'upload', image: { name: 'a.png', mimeType: 'image/png', buffer: PNG } } });
  const photo = one(`SELECT filename FROM asset_images WHERE asset_id=${own}`);
  expect((await admin.get(`/assets/uploads/asset_images/${photo}`)).status()).toBe(200);
  await admin.post(`/modules/assets/delete.php?id=${own}`, { confirm: 'DELETE' });
  expect(one(`SELECT COUNT(*) FROM assets WHERE id=${own}`)).toBe('0');
  expect((await admin.get(`/assets/uploads/asset_images/${photo}`)).headers()['content-type']).not.toContain('image');

  const moved = assetIn(school1, 6);
  await admin.post('/modules/assets/bulk_edit.php', { action: 'bulk_update', field_name: 'location_id', field_value: school2, 'asset_ids[]': moved });
  expect(field(moved, 'location_id')).toBe(String(school2));
});

test('view-only on a location really is view-only', async () => {
  sql(`UPDATE user_locations SET can_edit=0 WHERE user_id=(SELECT id FROM users WHERE username='t.kuipers')`);
  try {
    const user = await Client.create(base, 't.kuipers');
    const id = assetIn(school1, 8);
    const status = field(id, 'status');
    expect((await user.get(`/modules/assets/view.php?id=${id}`)).status()).toBe(200);
    expect((await user.get('/modules/assets/add.php')).status()).toBe(403);
    await user.post('/modules/assets/add.php', { brand: 'X', model: 'ALLEENLEZEN' });
    expect(one("SELECT COUNT(*) FROM assets WHERE model='ALLEENLEZEN'")).toBe('0');
    await user.post('/modules/assets/index.php', { bulk_action: 'change_status', action_value: 'Afgevoerd', 'asset_ids[]': id });
    expect(field(id, 'status')).toBe(status);
    expect(await (await user.get('/modules/assets/')).text()).not.toContain('+ Asset toevoegen');
  } finally {
    sql(`UPDATE user_locations SET can_edit=1 WHERE user_id=(SELECT id FROM users WHERE username='t.kuipers')`);
  }
});

test('permissions "export data" and "read knowledge base" are enforced', async () => {
  const setPerm = (role, key, on) => sql(`UPDATE role_permissions SET enabled=${on} WHERE role='${role}' AND permission_key='${key}'`);
  const admin = await Client.create(base, 'r.verbeek', { location: school1 });
  const csv = '/modules/reports/generate.php?type=all&export=csv';
  expect((await admin.get(csv)).headers()['content-type']).toContain('text/csv');
  setPerm('admin', 'export_data', 0);
  setPerm('admin', 'view_kb', 0);
  try {
    expect((await admin.get(csv)).status()).toBe(403);
    expect((await admin.get('/modules/reports/generate.php?type=all&export=pdf')).status()).toBe(403);
    expect(await (await admin.get('/modules/reports/generate.php?type=all')).text()).not.toContain('export=csv');
    for (const p of ['article.php?id=1', 'index.php', 'kb_search.php?search=a']) {
      expect((await admin.get(`/modules/kb/${p}`)).status(), p).toBe(403);
    }
  } finally {
    setPerm('admin', 'export_data', 1);
    setPerm('admin', 'view_kb', 1);
  }
  expect((await admin.get('/modules/kb/article.php?id=1')).status()).toBe(200);
});

test('nobody can hand out a higher role than their own', async () => {
  sql("INSERT INTO role_permissions (role, permission_key, enabled) VALUES ('user','manage_users',1) ON DUPLICATE KEY UPDATE enabled=1");
  try {
    const user = await Client.create(base, 't.kuipers');
    const uid = one("SELECT id FROM users WHERE username='t.kuipers'");
    const target = one("SELECT id FROM users WHERE username='n.amrani'");
    const form = { full_name: 'T', username: 't.kuipers', email: 't.kuipers@lindewaard.example', active: '1' };
    await user.post(`/modules/users/edit.php?id=${uid}`, { ...form, role: 'superadmin' });
    expect(one(`SELECT role FROM users WHERE id=${uid}`)).toBe('user');
    await user.post(`/modules/users/edit.php?id=${target}`, { full_name: 'N', username: 'n.amrani', email: 'n.amrani@lindewaard.example', active: '1', role: 'admin' });
    expect(one(`SELECT role FROM users WHERE id=${target}`)).toBe('user');
    const adminId = one("SELECT id FROM users WHERE username='r.verbeek'");
    await user.post(`/modules/users/edit.php?id=${adminId}`, { full_name: 'R', username: 'r.verbeek', email: 'r@x.example', active: '1', role: 'user' });
    expect(one(`SELECT role FROM users WHERE id=${adminId}`)).toBe('admin');
  } finally {
    sql("UPDATE role_permissions SET enabled=0 WHERE role='user' AND permission_key='manage_users'");
  }
});

test('deactivating a user ends the running session at once', async () => {
  const user = await Client.create(base, 'n.amrani', { remember: true });
  expect((await user.get('/dashboard.php', { maxRedirects: 0 })).status()).toBe(200);
  const boss = await Client.create(base, 'demo');
  const id = one("SELECT id FROM users WHERE username='n.amrani'");
  await boss.get(`/modules/users/toggle.php?id=${id}&csrf=${await boss.token()}`);
  expect(one(`SELECT active FROM users WHERE id=${id}`)).toBe('0');
  expect((await user.get('/dashboard.php', { maxRedirects: 0 })).headers().location).toContain('index.php');
  expect(one(`SELECT COUNT(*) FROM remember_tokens WHERE user_id=${id}`)).toBe('0');
  sql(`UPDATE users SET active=1 WHERE id=${id}`);
});

test('changing the password logs out other devices, not this one', async () => {
  const here = await Client.create(base, 'n.amrani', { remember: true });
  const elsewhere = await Client.create(base, 'n.amrani', { remember: true });
  await here.post('/modules/users/profile.php', { full_name: 'Nadia Amrani', email: 'n.amrani@lindewaard.example',
    current_password: PW, new_password: 'nieuw-wachtwoord', new_password2: 'nieuw-wachtwoord' });
  expect((await here.get('/dashboard.php', { maxRedirects: 0 })).status()).toBe(200);
  expect((await elsewhere.get('/dashboard.php', { maxRedirects: 0 })).headers().location).toContain('index.php');
  const again = await Client.create(base, 'n.amrani', { password: 'nieuw-wachtwoord' });
  expect((await again.get('/dashboard.php', { maxRedirects: 0 })).status()).toBe(200);
});

test('"30 dagen ingelogd" works on select_location.php after the session expired', async () => {
  const user = await Client.create(base, 'r.verbeek', { remember: true });
  const state = await user.http.storageState();
  state.cookies = state.cookies.filter((c) => c.name === 'assettrack_remember');
  expect(state.cookies).toHaveLength(1);
  const later = await request.newContext({ baseURL: base, storageState: state });
  const res = await later.get('/select_location.php');
  expect(res.status()).toBe(200);
  expect(await res.text()).toContain('OBS De Zonnewijzer');
});

test('login is blocked after 10 wrong passwords, only for that account', async () => {
  sql('DELETE FROM login_attempts');
  try {
    const visitor = await Client.create(base);
    for (let i = 0; i < 10; i++) await visitor.login('b.hoekstra', `fout-${i}`);
    const blocked = await visitor.login('b.hoekstra', PW);
    expect(await blocked.text()).toContain('Te veel mislukte inlogpogingen');
    // The e-mail address of the same account is no way around it.
    expect(await (await visitor.login('b.hoekstra@lindewaard.example', PW)).text()).toContain('Te veel mislukte');
    const colleague = await Client.create(base, 'r.verbeek');
    expect((await colleague.get('/select_location.php', { maxRedirects: 0 })).status()).toBe(200);
    sql('UPDATE login_attempts SET attempted_at = DATE_SUB(attempted_at, INTERVAL 16 MINUTE)');
    const later = await Client.create(base, 'b.hoekstra');
    expect((await later.get('/dashboard.php', { maxRedirects: 0 })).status()).toBe(200);
  } finally {
    sql('DELETE FROM login_attempts');
  }
});

test('no script injection through the report type or stored links', async () => {
  const boss = await Client.create(base, 'demo', { location: school1 });
  const html = await (await boss.get(`/modules/reports/generate.php?type=${encodeURIComponent('"><script>alert(1)</script>')}`)).text();
  expect(html).not.toContain('<script>alert(1)');
  const id = assetIn(school1, 9);
  sql(`UPDATE assets SET manufacturer_url='javascript:alert(1)' WHERE id=${id}`);
  expect(await (await boss.get(`/modules/assets/view.php?id=${id}`)).text()).not.toContain('href="javascript:');
  sql(`UPDATE assets SET manufacturer_url='www.dell.com/support' WHERE id=${id}`);
  expect(await (await boss.get(`/modules/assets/view.php?id=${id}`)).text()).toContain('href="https://www.dell.com/support"');
  sql("UPDATE kb_articles SET external_url='javascript:alert(1)' WHERE id=1");
  for (const p of ['article.php?id=1', 'index.php']) {
    expect(await (await boss.get(`/modules/kb/${p}`)).text()).not.toContain('javascript:alert');
  }
});

test('bulk edit refuses invalid values with a message instead of an error page', async () => {
  const boss = await Client.create(base, 'demo', { location: school1 });
  const id = assetIn(school1, 10);
  const bulk = (field_name, field_value, extra = {}) =>
    boss.post('/modules/assets/bulk_edit.php', { action: 'bulk_update', field_name, field_value, 'asset_ids[]': id, ...extra });
  const before = one(`SELECT * FROM assets WHERE id=${id}`);
  for (const [name, value] of [['depreciation_years', 'abc'], ['purchase_date', '31-02-2026'], ['mac_address', 'geen-mac'],
    ['lan_ip_address', '999.1.1.1'], ['status', 'Onzin'], ['location_id', '9999'], ['ram', 'x'.repeat(5000)]]) {
    const res = await bulk(name, value);
    expect(res.status(), name).toBe(200);
    expect(await res.text(), name).toContain('Er is niets gewijzigd.');
  }
  expect(one(`SELECT * FROM assets WHERE id=${id}`)).toBe(before);
  await bulk('purchase_date', '28-02-2026');
  expect(field(id, 'purchase_date')).toBe('2026-02-28');
  await bulk('mac_address', '025a00aabb01');
  expect(field(id, 'mac_address')).toBe('02:5A:00:AA:BB:01');
  await bulk('purchase_date', '', { clear_field: '1' });
  expect(field(id, 'purchase_date')).toBe('NULL');
});

test('backup: complete zip, and a clear error instead of a zip without a database', async () => {
  const boss = await Client.create(base, 'demo', { location: school1 });
  const ok = await boss.post('/modules/settings/backup.php', { backup_type: 'full' });
  expect(ok.headers()['content-type']).toBe('application/zip');
  const names = (await ok.body()).toString('latin1');
  for (const f of ['files/migrations/0004_login_attempts.php', 'files/favicon.ico', 'files/includes/auth.php', 'database/assettrack_db_']) {
    expect(names, f).toContain(f);
  }
  sql('RENAME TABLE assets TO assets_weg');
  try {
    const bad = await boss.post('/modules/settings/backup.php', { backup_type: 'full' });
    expect(bad.headers()['content-type']).toContain('text/html');
    expect(await bad.text()).toContain('er is geen backup gemaakt');
  } finally {
    sql('RENAME TABLE assets_weg TO assets');
  }
});

test('an admin only manages accounts whose locations are all his own', async () => {
  const hash = one("SELECT password_hash FROM users WHERE username='r.verbeek'");
  const add = (name, rights) => {
    sql(`INSERT INTO users (full_name, username, email, password_hash, role, active) VALUES ('${name}','${name}','${name}@x.example','${hash}','admin',1)`);
    const id = one(`SELECT id FROM users WHERE username='${name}'`);
    for (const [loc, view, edit] of rights) sql(`INSERT INTO user_locations (user_id, location_id, can_view, can_edit) VALUES (${id},${loc},${view},${edit})`);
    return id;
  };
  const other  = add('zz.other', [[school3, 1, 1]]);
  const shared = add('zz.shared', [[school1, 1, 1], [school3, 1, 1]]);
  const mine   = add('zz.mine', [[school1, 1, 1]]);
  const none   = add('zz.none', []);
  const rid = one("SELECT id FROM users WHERE username='r.verbeek'");
  const pw = (id) => one(`SELECT password_hash FROM users WHERE id=${id}`);
  const take = (c, id, name) => c.post(`/modules/users/edit.php?id=${id}`, { full_name: name, username: name, email: `${name}@x.example`, role: 'admin', active: '1', password: 'overgenomen1', password2: 'overgenomen1' });
  try {
    const admin = await Client.create(base, 'r.verbeek', { location: school1 });
    for (const [id, name] of [[other, 'zz.other'], [shared, 'zz.shared']]) {
      await take(admin, id, name);
      expect(pw(id)).toBe(hash);
      await admin.get(`/modules/users/toggle.php?id=${id}&csrf=${await admin.token()}`);
      expect(one(`SELECT active FROM users WHERE id=${id}`)).toBe('1');
    }
    await take(admin, mine, 'zz.mine');
    expect(pw(mine)).not.toBe(hash);
    await admin.get(`/modules/users/toggle.php?id=${mine}&csrf=${await admin.token()}`);
    expect(one(`SELECT active FROM users WHERE id=${mine}`)).toBe('0');

    const list = await (await admin.get('/modules/users/')).text();
    expect(list).not.toContain('zz.other');
    for (const name of ['zz.shared', 'zz.mine', 'zz.none', 'r.verbeek']) expect(list).toContain(name);
    expect(list).not.toContain(`edit.php?id=${shared}"`);
    for (const id of [mine, none, rid]) expect(list).toContain(`edit.php?id=${id}"`);

    // Same location, but the account may do more there than the admin himself.
    sql(`UPDATE user_locations SET can_edit=0 WHERE user_id=${rid} AND location_id=${school1}`);
    const before = pw(mine);
    await take(admin, mine, 'zz.mine');
    expect(pw(mine)).toBe(before);

    const root = await Client.create(base, 'demo');
    await take(root, other, 'zz.other');
    expect(pw(other)).not.toBe(hash);
  } finally {
    sql(`UPDATE user_locations SET can_edit=1 WHERE user_id=${rid} AND location_id=${school1}`);
    sql("DELETE FROM users WHERE username LIKE 'zz.%'");
  }
});

test('linked assets of another school stay hidden, and the link survives', async () => {
  const [a, near, far] = [assetIn(school1), assetIn(school1, 1), assetIn(school3)];
  const article = one('SELECT id FROM kb_articles ORDER BY id LIMIT 1');
  const nr = (id) => field(id, 'asset_number');
  sql(`DELETE FROM asset_relations WHERE asset_id=${a} OR related_id=${a}`);
  sql(`INSERT INTO asset_relations (asset_id, related_id, relation_type) VALUES (${a},${near},'peripheral'),(${a},${far},'peripheral'),(${far},${a},'network')`);
  sql(`DELETE FROM kb_article_assets WHERE article_id=${article}`);
  sql(`INSERT INTO kb_article_assets (article_id, asset_id) VALUES (${article},${a}),(${article},${far})`);
  try {
    const user = await Client.create(base, 't.kuipers');
    const html = await (await user.get(`/modules/assets/view.php?id=${a}`)).text();
    expect(html).toContain(nr(near));
    expect(html).not.toContain(nr(far));
    expect(html).toContain('2 gekoppelde assets staan op een locatie');
    const root = await Client.create(base, 'demo');
    expect(await (await root.get(`/modules/assets/view.php?id=${a}`)).text()).toContain(nr(far));

    const admin = await Client.create(base, 'r.verbeek', { location: school1 });
    const form = await (await admin.get(`/modules/kb/article_edit.php?id=${article}`)).text();
    expect(form).toContain(nr(a));
    expect(form).not.toContain(nr(far));
    const cat = one(`SELECT category_id FROM kb_articles WHERE id=${article}`);
    const extra = assetIn(school3, 1);
    await admin.http.post(`/modules/kb/article_edit.php?id=${article}`, {
      headers: { 'content-type': 'application/x-www-form-urlencoded' },
      data: `csrf_token=${await admin.token()}&title=T&content=C&category_id=${cat}&linked_assets[]=${near}&linked_assets[]=${extra}`,
    });
    const linked = one(`SELECT asset_id FROM kb_article_assets WHERE article_id=${article}`).split('\n').map(Number).sort((x, y) => x - y);
    expect(linked).toEqual([near, far].sort((x, y) => x - y));
  } finally {
    sql(`DELETE FROM asset_relations WHERE asset_id=${a} OR related_id=${a}`);
  }
});

test('types and categories only change through their button, not through a link', async ({ page }) => {
  sql("INSERT INTO asset_types (name, active) VALUES ('ZZ d''Test',1)");
  sql("INSERT INTO kb_categories (name, icon, sort_order, active) VALUES ('ZZ Cat','📋',99,1)");
  const type = one("SELECT id FROM asset_types WHERE name LIKE 'ZZ%'");
  const cat = one("SELECT id FROM kb_categories WHERE name='ZZ Cat'");
  const left = () => [one(`SELECT active FROM asset_types WHERE id=${type}`), one(`SELECT COUNT(*) FROM kb_categories WHERE id=${cat}`)];
  const root = await Client.create(base, 'demo');
  await root.get(`/modules/settings/asset_types.php?toggle_type=${type}`);
  await root.get(`/modules/settings/asset_types.php?delete_type=${type}`);
  await root.get(`/modules/kb/categories.php?delete=${cat}`);
  await root.http.post('/modules/settings/asset_types.php', { form: { form: 'delete_type', type_id: type } });
  await root.http.post('/modules/kb/categories.php', { form: { form: 'delete', cat_id: cat } });
  expect(left()).toEqual(['1', '1']);

  // The real buttons in the browser
  await page.goto('/index.php');
  await page.fill('[name=username]', 'demo');
  await page.fill('[name=password]', PW);
  await page.click('button[type=submit]');
  page.on('dialog', (d) => d.accept());
  await page.goto('/modules/settings/asset_types.php');
  const row = page.locator('tr', { hasText: "ZZ d'Test" });
  await row.getByRole('button', { name: 'Hernoemen' }).click();
  await expect(page.locator('#renameNew')).toHaveValue("ZZ d'Test");
  await row.getByRole('button', { name: 'Deactiveren' }).click();
  await expect(page.locator('.alert-success')).toContainText('Status gewijzigd');
  expect(left()[0]).toBe('0');
  await row.getByRole('button', { name: '✕' }).click();
  await expect(page.locator('.alert-success')).toContainText('verwijderd');
  expect(one(`SELECT COUNT(*) FROM asset_types WHERE id=${type}`)).toBe('0');
  await page.goto('/modules/kb/categories.php');
  await page.locator('tr', { hasText: 'ZZ Cat' }).getByRole('button', { name: '✕' }).click();
  await expect(page.locator('.alert-success')).toContainText('verwijderd');
  expect(left()[1]).toBe('0');
});
