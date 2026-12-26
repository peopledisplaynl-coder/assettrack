// Replaced by /sw.js in 4.4.0. This version only cleans up after the old one:
// it removes the stored pages and then unregisters itself.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => {
  event.waitUntil(caches.delete('assettrack-v2').then(() => self.registration.unregister()));
});
