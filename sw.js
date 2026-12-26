// Service worker of AssetTrack. It stands in the root, because a service worker only
// covers its own folder. It stores static files only (icons, style sheet), NEVER pages:
// those hold asset data and may be opened on a shared device.
const BASE = self.location.pathname.replace(/\/sw\.js$/, '');
const CACHE = 'assettrack-static-v1';
const STATIC = ['/manifest.json', '/assets/css/style.css', '/assets/img/icon-192.png', '/assets/img/icon-512.png', '/favicon.ico'];

const OFFLINE_PAGE = `<!DOCTYPE html><html lang="nl"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><title>Offline — AssetTrack</title>
<style>body{font-family:sans-serif;text-align:center;padding:60px 20px;background:#f0f4f8}h1{color:#1a2332}p{color:#64748b}
button{padding:10px 20px;border:0;border-radius:8px;background:#2563eb;color:#fff;font-size:1rem}</style></head>
<body><h1>📦 AssetTrack</h1><p>Geen internetverbinding.<br>Probeer het opnieuw als je online bent.</p>
<button onclick="location.reload()">Opnieuw proberen</button></body></html>`;

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(CACHE)
    .then((cache) => Promise.all(STATIC.map((path) => cache.add(BASE + path).catch(() => {}))))
    .then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
  // Also removes "assettrack-v2" of versions before 4.4.0, which did hold pages.
  event.waitUntil(caches.keys()
    .then((keys) => Promise.all(keys.filter((k) => k.startsWith('assettrack-') && k !== CACHE).map((k) => caches.delete(k))))
    .then(() => self.clients.claim()));
});

self.addEventListener('fetch', (event) => {
  const { request } = event;
  if (request.method !== 'GET') return;
  if (request.mode === 'navigate') {
    event.respondWith(fetch(request).catch(() => new Response(OFFLINE_PAGE, { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } })));
    return;
  }
  const url = new URL(request.url);
  if (url.origin === self.location.origin && STATIC.includes(url.pathname.slice(BASE.length))) {
    event.respondWith(fetch(request).catch(() => caches.match(request, { ignoreSearch: true }).then((hit) => hit || Response.error())));
  }
});
