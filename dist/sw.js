// SEB Progressive Web App Service Worker (Network-first, safe for dynamic PHP APIs)
const CACHE_NAME = 'seb-pwa-v1';

self.addEventListener('install', (event) => {
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', (event) => {
  // Pass through all requests directly to network so live inventory/auth data is never stale
  if (event.request.method !== 'GET') return;
});
