#!/usr/bin/env node
/**
 * AssetTrack deploy: uploads changed app files to a server over FTP (with TLS) or SFTP.
 *
 *   npm run deploy                 deploy to the default target (deploy.config.json)
 *   npm run deploy -- productie    deploy to a named target
 *   npm run deploy -- test --dry-run   show what would be uploaded, upload nothing
 *   npm run deploy -- test --full      ignore the state file, compare everything again
 *   npm run deploy -- test --stale     also list server files that no longer exist locally
 *   npm run deploy -- test --compare   download and compare every app file with the server,
 *                                      report differences, upload nothing (also fills the
 *                                      state file, so the next deploy only sends real changes)
 *
 * Safety rules (hard-coded, not configurable):
 *  - includes/config.php is never uploaded or overwritten.
 *  - assets/uploads/** (photos, avatars, logos) is never uploaded or overwritten;
 *    only missing upload folders get created, with their empty index.php guard.
 *  - install/ is never uploaded to an existing server (use "npm run package" for
 *    a fresh install).
 *  - Nothing is ever deleted on the server; --stale only reports.
 *  - The password is asked for every run and never written to disk. It may also come
 *    from AT_DEPLOY_PASSWORD, or from "password" in deploy.config.json (not in git).
 *
 * Only changed files are uploaded: .deploy-state-<target>.json remembers the
 * hash of every file that was uploaded successfully (saved after each file, so
 * an interrupted deploy simply continues next time). Uploads run one at a time
 * and folders are created one level at a time (shared hosting does not like
 * parallel transfers or recursive mkdir).
 */
import { createHash } from 'node:crypto';
import { existsSync, readFileSync, readdirSync, statSync, writeFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';
import { connectFtp, connectSftp, connectionSettings } from './remote.mjs';

export const ROOT = fileURLToPath(new URL('../../', import.meta.url));

/** Top-level entries that make up the app on the server. */
export const APP_ENTRIES = [
  'assets', 'includes', 'migrations', 'modules', 'templates',
  'cron.php', 'dashboard.php', 'favicon.ico', 'index.php', 'logout.php', 'manifest.json',
  'select_location.php', 'sw.js', 'switch_location.php',
];

/** Paths (relative, forward slashes) that must never be uploaded. */
export function isProtected(rel) {
  return rel === 'includes/config.php'
    || rel.startsWith('assets/uploads/')
    || rel.startsWith('install/')
    || /(^|\/)\.(?!htaccess$)/.test(rel)          // dotfiles, except .htaccess
    || /\.(md|log|bak|tmp|swp|zip)$/i.test(rel);
}

/** Upload folders that must exist on the server (created when missing, never overwritten). */
export const ENSURE_DIRS = ['assets/uploads', 'assets/uploads/asset_images', 'assets/uploads/user_avatars'];

export function listLocalFiles(root = ROOT) {
  const out = [];
  const walk = (abs) => {
    const rel = relative(root, abs).replaceAll('\\', '/');
    const st = statSync(abs);
    if (st.isDirectory()) {
      for (const name of readdirSync(abs).sort()) walk(join(abs, name));
    } else if (!isProtected(rel)) {
      out.push(rel);
    }
  };
  for (const entry of APP_ENTRIES) {
    if (existsSync(join(root, entry))) walk(join(root, entry));
  }
  return out;
}

export function hashFile(abs) {
  return createHash('sha1').update(readFileSync(abs)).digest('hex');
}

/** Files whose hash differs from the state file. */
export function changedFiles(files, state, root = ROOT) {
  return files.filter((rel) => state[rel] !== hashFile(join(root, rel)));
}

function loadConfig() {
  const file = join(ROOT, 'deploy.config.json');
  if (!existsSync(file)) {
    console.error('deploy.config.json ontbreekt. Kopieer deploy.config.example.json naar deploy.config.json en vul de gegevens in.');
    process.exit(1);
  }
  return JSON.parse(readFileSync(file, 'utf8'));
}

/**
 * Ask for a password without showing it. Uses raw keyboard mode, which works the
 * same in Windows PowerShell/cmd, Windows Terminal and Unix terminals; each key
 * is shown as "*". Refuses to ask when there is no interactive terminal, so a
 * password can never end up visible in a log.
 */
export function askHidden(question, input = process.stdin, output = process.stdout) {
  return new Promise((resolve, reject) => {
    if (!input.isTTY || typeof input.setRawMode !== 'function') {
      reject(new Error('Geen interactieve terminal: zet het wachtwoord in de omgevingsvariabele AT_DEPLOY_PASSWORD.'));
      return;
    }
    output.write(question);
    let value = '';
    input.setRawMode(true);
    input.resume();
    input.setEncoding('utf8');
    const finish = (err) => {
      input.setRawMode(false);
      input.pause();
      input.removeListener('data', onData);
      output.write('\n');
      if (err) reject(err); else resolve(value);
    };
    const onData = (chunk) => {
      for (const ch of chunk) {
        if (ch === '\r' || ch === '\n') return finish();
        if (ch === '\u0003') return finish(new Error('Afgebroken.'));          // Ctrl+C
        if (ch === '\u0008' || ch === '\u007f') {                             // Backspace
          if (value.length) { value = value.slice(0, -1); output.write('\b \b'); }
          continue;
        }
        if (ch < ' ') continue;                                             // other control keys
        value += ch;
        output.write('*');
      }
    };
    input.on('data', onData);
  });
}

async function ensureRemoteDir(remote, base, relDir, known) {
  let cur = base;
  for (const part of relDir.split('/').filter(Boolean)) {
    cur = `${cur}/${part}`;
    if (known.has(cur)) continue;
    if (!(await remote.exists(cur))) {
      await remote.mkdir(cur);
      console.log(`  map aangemaakt: ${cur}`);
    }
    known.add(cur);
  }
}

async function listRemoteFiles(remote, base, rel = '') {
  const out = [];
  for (const item of await remote.list(rel ? `${base}/${rel}` : base)) {
    const childRel = rel ? `${rel}/${item.name}` : item.name;
    if (item.dir) out.push(...await listRemoteFiles(remote, base, childRel));
    else out.push(childRel);
  }
  return out;
}

async function main() {
  const args = process.argv.slice(2);
  const flags = new Set(args.filter((a) => a.startsWith('--')));
  const config = loadConfig();
  const targetName = args.find((a) => !a.startsWith('--')) || config.default;
  const target = config.targets?.[targetName];
  if (!target) {
    console.error(`Onbekend doel "${targetName}". Beschikbaar: ${Object.keys(config.targets || {}).join(', ')}`);
    process.exit(1);
  }
  const { protocol, port } = connectionSettings(target);
  let base = String(target.remotePath || '/').replace(/^\.?\/*/, protocol === 'ftp' ? '/' : '$&').replace(/\/+$/, '');
  const stateFile = join(ROOT, `.deploy-state-${targetName}.json`);
  const state = !flags.has('--full') && existsSync(stateFile) ? JSON.parse(readFileSync(stateFile, 'utf8')) : {};

  const files = listLocalFiles();
  const todo = changedFiles(files, state);
  const version = readFileSync(join(ROOT, 'includes/version.php'), 'utf8').match(/APP_VERSION',\s*'([^']+)'/)?.[1];
  console.log(`AssetTrack ${version} -> ${targetName} (${protocol}: ${target.username}@${target.host}:${base || '/'})`);
  console.log(`${files.length} app-bestanden, ${todo.length} gewijzigd sinds de vorige deploy naar ${targetName}.`);

  if (flags.has('--dry-run') && !flags.has('--compare')) {
    todo.forEach((f) => console.log(`  zou uploaden: ${f}`));
    console.log('Droogtest: er is niets geüpload.');
    if (!flags.has('--stale')) return;
  }

  const password = process.env.AT_DEPLOY_PASSWORD || target.password
    || (target.privateKey ? undefined : await askHidden(`Wachtwoord voor ${target.username}@${target.host}: `));
  const login = { host: target.host, port, username: target.username, password };
  let remote;
  if (protocol === 'sftp') {
    remote = await connectSftp({ ...login, privateKey: target.privateKey ? readFileSync(target.privateKey) : undefined });
  } else {
    const certFile = join(ROOT, '.deploy-state-cert.json');
    const certs = existsSync(certFile) ? JSON.parse(readFileSync(certFile, 'utf8')) : {};
    remote = await connectFtp({
      ...login,
      knownCert: certs[target.host],
      rememberCert: (id) => writeFileSync(certFile, JSON.stringify({ ...certs, [target.host]: id }, null, 1)),
    });
  }
  console.log('Verbonden.');

  try {
    let found = await remote.exists(`${base}/includes/config.php`);
    if (!found && protocol === 'ftp' && base && await remote.exists('/includes/config.php')) {
      // A separate FTP account starts inside the folder of its own site.
      console.log(`Dit account komt direct in de map van de site uit; "${base}" wordt overgeslagen.`);
      base = '';
      found = true;
    }
    if (!found) {
      console.error(`Op ${base || '/'} staat geen includes/config.php. Is dit wel een bestaande AssetTrack-installatie? Deploy afgebroken.`);
      // Help to find the right folder: what is there, and is the site one level deeper?
      const items = await remote.list(base || '/');
      console.error(`In deze map staat: ${items.slice(0, 30).map((i) => i.name + (i.dir ? '/' : '')).join(', ') || 'niets'}`);
      for (const { name } of items.filter((i) => i.dir).slice(0, 30)) {
        if (await remote.exists(`${base}/${name}/includes/config.php`)) console.error(`AssetTrack staat wel in "${base}/${name}". Gebruik dat als "remotePath", als dit de goede site is.`);
      }
      process.exitCode = 1;
      return;
    }

    if (flags.has('--compare')) {
      const differs = [];
      const missing = [];
      for (const rel of files) {
        const content = await remote.get(`${base}/${rel}`);
        if (content === null) { missing.push(rel); delete state[rel]; continue; }
        const remoteHash = createHash('sha1').update(content).digest('hex');
        const localHash = hashFile(join(ROOT, rel));
        // Ignore pure line-ending differences (CRLF vs LF) for text files.
        const norm = (b) => createHash('sha1').update(b.toString('latin1').replace(/\r\n/g, '\n')).digest('hex');
        if (remoteHash === localHash || (!/\.(png|ico|jpg|gif|pdf)$/i.test(rel) && norm(content) === norm(readFileSync(join(ROOT, rel))))) {
          state[rel] = localHash;
        } else {
          differs.push(rel);
          delete state[rel];
        }
      }
      writeFileSync(stateFile, JSON.stringify(state, null, 1));
      console.log(`Vergelijking met ${targetName}: ${files.length - differs.length - missing.length} gelijk, ${differs.length} anders, ${missing.length} ontbreken op de server.`);
      differs.forEach((f) => console.log(`  anders:     ${f}`));
      missing.forEach((f) => console.log(`  ontbreekt:  ${f}`));
      console.log('Er is niets geüpload. Een volgende "npm run deploy" stuurt alleen de afwijkende en ontbrekende bestanden.');
    }

    if (!flags.has('--dry-run') && !flags.has('--compare')) {
      const knownDirs = new Set();
      for (const dir of ENSURE_DIRS) {
        await ensureRemoteDir(remote, base, dir, knownDirs);
        const guard = `${base}/${dir}/index.php`;
        if (!(await remote.exists(guard))) await remote.put(Buffer.from('<?php // Beveiligd'), guard);
      }
      let n = 0;
      for (const rel of todo) {
        const dir = rel.includes('/') ? rel.slice(0, rel.lastIndexOf('/')) : '';
        if (dir) await ensureRemoteDir(remote, base, dir, knownDirs);
        await remote.put(readFileSync(join(ROOT, rel)), `${base}/${rel}`);
        state[rel] = hashFile(join(ROOT, rel));
        writeFileSync(stateFile, JSON.stringify(state, null, 1));
        console.log(`  [${++n}/${todo.length}] ${rel}`);
      }
      writeFileSync(stateFile, JSON.stringify(state, null, 1));
      console.log(todo.length ? `${todo.length} bestand(en) geüpload.` : 'Alles was al bijgewerkt.');
    }

    if (flags.has('--stale')) {
      const local = new Set(files);
      const stale = [];
      const top = await remote.list(base);
      for (const entry of APP_ENTRIES) {
        const st = top.find((i) => i.name === entry);
        if (!st) continue;
        const found = st.dir ? (await listRemoteFiles(remote, `${base}/${entry}`)).map((f) => `${entry}/${f}`) : [entry];
        stale.push(...found.filter((f) => !local.has(f) && !isProtected(f)));
      }
      console.log(stale.length ? 'Op de server, maar niet (meer) in het project (niet verwijderd):' : 'Geen verouderde bestanden gevonden.');
      stale.forEach((f) => console.log(`  ${f}`));
    }
  } finally {
    await remote.end();
  }

  if (target.url && !flags.has('--dry-run') && !flags.has('--compare')) {
    // The first request after a deploy runs pending database migrations.
    try {
      const res = await fetch(`${target.url.replace(/\/+$/, '')}/index.php`, { redirect: 'manual' });
      console.log(`Controle ${target.url}: HTTP ${res.status} (database-updates worden bij dit eerste verzoek uitgevoerd).`);
    } catch (e) {
      console.log(`Kon ${target.url} niet controleren: ${e.message}`);
    }
  }
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  main().catch((e) => { console.error(`Deploy mislukt: ${e.message}`); process.exit(1); });
}
