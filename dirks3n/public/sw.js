/* dirks3n – Service Worker
 * Speichert nur die App-Hülle (HTML/CSS/JS/Icons) für schnelles Starten.
 * Gesundheitsdaten (api.php) werden NIE zwischengespeichert.
 * Empfängt außerdem Push-Mitteilungen (Erinnerungen, Coach, Monatsbericht).
 */
const CACHE = 'dirks3n-shell-v41';
const V = '?v=41';
const SHELL = [
  './',
  'index.html',
  'manifest.webmanifest',
  'assets/css/tokens.css' + V,
  'assets/css/app.css' + V,
  'assets/css/components.css' + V,
  'assets/css/design.css' + V,
  'assets/css/u16.css' + V,
  ...['theme', 'icons', 'core', 'motion', 'ui', 'heute', 'home', 'gewohnheiten', 'training', 'trainhub', 'ernaehrung', 'yoga', 'nlparse', 'kalender', 'statistik', 'coach', 'ziele16', 'profil', 'garmin', 'analyse', 'training16', 'lernen', 'karten', 'lernstat', 'wissen', 'nw', 'fragen16', 'lern', 'koerper', 'mehr', 'body16', 'explore', 'foto', 'wochenplan', 'einstufung', 'workouts', 'verein', 'styleguide'].map((f) => `assets/js/${f}.js${V}`),
  'assets/fonts/inter-latin.woff2',
  'assets/fonts/jetbrains-mono-500.woff2',
  'assets/vendor/chart.umd.min.js?v=4.4.7',
  'assets/vendor/katex/katex.min.js?v=0.16.11',
  'assets/vendor/katex/katex.min.css?v=0.16.11',
  'assets/vendor/katex/auto-render.min.js?v=0.16.11',
  'assets/icons/icon-192.png',
  'assets/icons/apple-touch-icon-180.png',
  'assets/icons/icon-512.png',
  'assets/icons/favicon-32.png',
];

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(CACHE).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (e) => {
  const url = new URL(e.request.url);
  if (e.request.method !== 'GET' || url.origin !== location.origin) return;
  if (url.pathname.endsWith('.php')) return; // API & Google-Login immer direkt vom Server
  if (e.request.mode === 'navigate') {
    e.respondWith(fetch(e.request).catch(() => caches.match('index.html')));
    return;
  }
  e.respondWith(caches.match(e.request).then((hit) => hit || fetch(e.request)));
});

// ------------------------------------------------------------------ Push-Mitteilungen
self.addEventListener('push', (e) => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch (err) { d = { title: 'dirks3n', body: e.data ? e.data.text() : '' }; }
  e.waitUntil(self.registration.showNotification(d.title || 'dirks3n', {
    body: d.body || '',
    icon: 'assets/icons/icon-192.png',
    badge: 'assets/icons/icon-192.png',
    tag: d.tag || undefined,
    data: { url: d.url || '#/heute' },
  }));
});

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const target = (e.notification.data && e.notification.data.url) || '#/heute';
  e.waitUntil((async () => {
    const all = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const c of all) {
      if ('focus' in c) { c.postMessage({ url: target }); return c.focus(); }
    }
    return self.clients.openWindow('./' + (target.startsWith('#') ? target : '#' + target));
  })());
});
