/**
 * Connections for the deploy script. Both return the same small interface:
 *   exists(path), get(path) -> Buffer | null (null = not on the server),
 *   put(Buffer, path), mkdir(path), list(path) -> [{name, dir}], end()
 *
 * FTP (default) is what the separate FTP accounts in Plesk offer. It always uses
 * TLS: the password is never sent over an unencrypted connection. SFTP only works
 * with the system user of a Plesk subscription ("protocol": "sftp").
 */
import { Readable, Writable } from 'node:stream';

/** Protocol and port for a target. Port 22 without "protocol" is an old SFTP setting. */
export function connectionSettings(target) {
  const protocol = String(target.protocol || 'ftp').toLowerCase();
  if (!['ftp', 'sftp'].includes(protocol)) throw new Error(`Onbekend protocol "${target.protocol}": gebruik "ftp" of "sftp".`);
  const port = Number(target.port) || (protocol === 'sftp' ? 22 : 21);
  return { protocol, port: protocol === 'ftp' && port === 22 ? 21 : port };
}

/** Name of the certificate when a known authority signed it, otherwise its fingerprint. */
function certificateId(socket) {
  const cert = socket.getPeerCertificate();
  return socket.authorized ? `naam:${cert.subject?.CN}` : `vingerafdruk:${cert.fingerprint256}`;
}

/**
 * @param knownCert   certificate id seen on an earlier deploy, or undefined
 * @param rememberCert called with the id after a successful login
 */
export async function connectFtp({ host, port, username, password, knownCert, rememberCert }) {
  const { Client } = await import('basic-ftp');
  let client;
  let cert = knownCert;
  const open = async () => {
    client = new Client(30000);
    try {
      await client.connect(host, port);
      // Connecting by IP address never matches the name on the certificate, so the
      // identity is checked here instead: it must be the same as on the first deploy.
      await client.useTLS({ rejectUnauthorized: false, checkServerIdentity: () => undefined });
      const id = certificateId(client.ftp.socket);
      if (cert && cert !== id) {
        throw new Error(`het certificaat van ${host} is anders dan de vorige keer (was ${cert}, nu ${id}). `
          + 'Het wachtwoord is niet verstuurd. Heeft de host de server aangepast, verwijder dan .deploy-state-cert.json en probeer het opnieuw.');
      }
      await client.login(username, password);
      await client.useDefaultSettings();
      if (!knownCert && !cert) rememberCert?.(id);
      cert = id;
    } catch (e) {
      const encrypted = client.ftp.hasTLS;
      client.close();
      if (e.code === 530) throw new Error('de gebruikersnaam of het wachtwoord klopt niet.');
      if (e.code >= 500 && !encrypted) throw new Error(`${host} ondersteunt geen versleutelde FTP; het wachtwoord is niet verstuurd (${e.message})`);
      throw e;
    }
  };
  await open();

  // Shared hosting now and then drops a connection. Log in again and repeat that one step;
  // every step may safely be done twice.
  const run = async (step) => {
    for (let attempt = 1; ; attempt++) {
      try {
        if (client.closed) await open();
        return await step(client);
      } catch (e) {
        if (!isConnectionProblem(e)) throw e;
        client.close();
        if (attempt === RETRIES) throw new Error(`de server verbreekt steeds de verbinding (${e.message}). Probeer het over een paar minuten opnieuw.`);
        console.log(`  verbinding verbroken, poging ${attempt + 1} van ${RETRIES}...`);
        await new Promise((r) => { setTimeout(r, attempt * RETRY_WAIT); });
      }
    }
  };
  const notFound = (e) => e.code === 550 || e.code === 450;
  const orMissing = async (step, missing) => {
    try { return await run(step); } catch (e) { if (notFound(e)) return missing; throw e; }
  };
  return {
    get: (path) => orMissing(async (c) => {
      const chunks = [];
      await c.downloadTo(new Writable({ write(chunk, _enc, done) { chunks.push(chunk); done(); } }), path);
      return Buffer.concat(chunks);
    }, null),
    list: (path) => run(async (c) => (await c.list(path || '/'))
      .filter((i) => i.name !== '.' && i.name !== '..').map((i) => ({ name: i.name, dir: i.isDirectory }))),
    // Asks without a data connection: listing a folder that does not exist makes some
    // servers drop the connection. SIZE knows files, CWD knows folders (paths are absolute).
    exists: async (path) => await orMissing(async (c) => { await c.size(path); return true; }, false)
      || orMissing(async (c) => { await c.send(`CWD ${path}`); return true; }, false),
    put: (buffer, path) => run(async (c) => {
      await c.uploadFrom(Readable.from([buffer], { objectMode: false }), path);
      // After a dropped transfer the answer of the server can be wrong: check what arrived.
      if (await c.size(path) !== buffer.length) throw Object.assign(new Error(`${path} is niet compleet aangekomen`), { code: 'ECONNRESET' });
    }),
    mkdir: (path) => run((c) => c.send(`MKD ${path}`)),
    end: async () => client.close(),
  };
}

const RETRIES = 4;
const RETRY_WAIT = 1500;

/** Dropped or timed out connection (worth another try), not an answer of the server. */
export function isConnectionProblem(e) {
  if (typeof e.code === 'number') return e.code === 421 || e.code === 425 || e.code === 426;
  return ['ECONNRESET', 'EPIPE', 'ETIMEDOUT', 'ECONNABORTED', 'ECONNREFUSED'].includes(e.code)
    || /ECONNRESET|EPIPE|timeout|timed out|closed|socket|can't parse response/i.test(e.message || '');
}

export async function connectSftp({ host, port, username, password, privateKey }) {
  const { default: SftpClient } = await import('ssh2-sftp-client');
  const sftp = new SftpClient();
  await sftp.connect({ host, port, username, password, privateKey, readyTimeout: 30000 });
  return {
    exists: async (path) => Boolean(await sftp.exists(path)),
    get: async (path) => ((await sftp.exists(path)) ? sftp.get(path) : null),
    put: (buffer, path) => sftp.put(buffer, path),
    mkdir: (path) => sftp.mkdir(path, false),
    list: async (path) => (await sftp.list(path || '.')).map((i) => ({ name: i.name, dir: i.type === 'd' })),
    end: () => sftp.end(),
  };
}
