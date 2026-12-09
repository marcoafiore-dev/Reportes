/**
 * Reportes Logant · Service worker de la app instalable.
 *
 *  - Pantallas PHP: SIEMPRE desde la red (sesión y datos de SAP frescos; nada se guarda).
 *    Sin conexión → reportes_offline.html.
 *  - Íconos de la app → caché.
 *  - Todo lo demás (los *_ajax.php que consultan SAP, exportaciones, assets, logout) pasa
 *    directo a la red, sin intervención.
 *
 * Para forzar actualización en todos los equipos: subir VERSION.
 */
const VERSION = 'reportes-v1';
const OFFLINE = 'reportes_offline.html';
const PRECACHE = [
  OFFLINE,
  'img/reportes/icon-192.png',
  'img/reportes/icon-512.png',
  'img/reportes/apple-touch-icon.png',
];

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(VERSION).then((c) => c.addAll(PRECACHE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k.startsWith('reportes-') && k !== VERSION).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method !== 'GET') return;                       // POST (login, generar reporte) → red directa
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;

  // Abrir una pantalla: red primero; sin conexión → aviso offline
  if (req.mode === 'navigate') {
    e.respondWith(fetch(req).catch(() => caches.match(OFFLINE)));
    return;
  }

  // Íconos de la app: caché primero
  if (url.pathname.includes('/img/reportes/')) {
    e.respondWith(caches.match(req).then((r) => r || fetch(req)));
  }
  // Cualquier otra cosa: no se intercepta
});
