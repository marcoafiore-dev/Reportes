/**
 * Reportes Logant · App instalable: registra sw_reportes.js y maneja "Instalar app".
 *
 * La opción (cualquier elemento con data-pwa-install) se muestra SIEMPRE, salvo cuando
 * Reportes ya está abierto como app instalada:
 *  - Si el navegador ofrece la instalación directa → abre el cuadro nativo de instalar.
 *  - Si no → muestra los pasos para instalarla desde el menú de Chrome o Edge.
 */
(function () {
  'use strict';

  if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
      navigator.serviceWorker.register('sw_reportes.js', { scope: './' }).catch(function (err) {
        console.warn('[Reportes] No se pudo registrar el service worker:', err);
      });
    });
  }

  var deferredPrompt = null;
  var instalada = window.matchMedia('(display-mode: standalone)').matches ||
                  window.matchMedia('(display-mode: window-controls-overlay)').matches ||
                  window.navigator.standalone === true;

  function mostrar(v) {
    document.querySelectorAll('[data-pwa-install]').forEach(function (b) { b.style.display = v ? '' : 'none'; });
  }

  window.addEventListener('beforeinstallprompt', function (e) {
    e.preventDefault();
    deferredPrompt = e;
  });

  window.addEventListener('appinstalled', function () {
    deferredPrompt = null;
    instalada = true;
    mostrar(false);
    aviso('Reportes instalado', '<p style="margin:0">Ya tenés el acceso directo de Reportes en el escritorio y en el menú Inicio.</p>');
  });

  /* ── Aviso simple (sin dependencias, para que funcione también en login.html) ── */
  function aviso(titulo, html) {
    var prev = document.getElementById('repPwaModal');
    if (prev) prev.remove();
    var m = document.createElement('div');
    m.id = 'repPwaModal';
    m.setAttribute('role', 'dialog');
    m.setAttribute('aria-modal', 'true');
    m.style.cssText = 'position:fixed;inset:0;z-index:99999;background:rgba(16,24,40,.55);display:flex;align-items:center;justify-content:center;padding:16px;font-family:Inter,system-ui,sans-serif';
    m.innerHTML =
      '<div style="background:#fff;border-radius:16px;max-width:440px;width:100%;padding:28px 26px;box-shadow:0 24px 64px rgba(0,0,0,.3);color:#101828">' +
        '<div style="display:flex;align-items:center;gap:12px;margin-bottom:14px">' +
          '<img src="img/reportes/icon-192.png" alt="" style="width:44px;height:44px;border-radius:10px">' +
          '<h5 style="margin:0;font-size:17px;font-weight:700">' + titulo + '</h5>' +
        '</div>' +
        '<div style="font-size:14px;line-height:1.55;color:#475467">' + html + '</div>' +
        '<div style="text-align:right;margin-top:18px">' +
          '<button type="button" data-cerrar style="background:#9b3d98;color:#fff;border:none;border-radius:8px;padding:9px 20px;font-weight:600;font-size:14px;cursor:pointer">Entendido</button>' +
        '</div>' +
      '</div>';
    m.addEventListener('click', function (ev) { if (ev.target === m || ev.target.hasAttribute('data-cerrar')) m.remove(); });
    document.addEventListener('keydown', function esc(ev) { if (ev.key === 'Escape') { m.remove(); document.removeEventListener('keydown', esc); } });
    document.body.appendChild(m);
  }

  function pasosManuales() {
    var ua = navigator.userAgent;
    var esEdge = /Edg\//.test(ua);
    var esChrome = /Chrome\//.test(ua) && !esEdge && !/OPR\//.test(ua);
    var pasos;
    if (esEdge) {
      pasos = '<ol style="padding-left:20px;margin:0">' +
              '<li>Abrí el menú <b>…</b> (arriba a la derecha).</li>' +
              '<li>Entrá a <b>Aplicaciones</b>.</li>' +
              '<li>Elegí <b>Instalar este sitio como una aplicación</b> y confirmá.</li></ol>';
    } else if (esChrome) {
      pasos = '<ol style="padding-left:20px;margin:0">' +
              '<li>Abrí el menú <b>⋮</b> (arriba a la derecha).</li>' +
              '<li>Entrá a <b>Transmitir, guardar y compartir</b>.</li>' +
              '<li>Elegí <b>Instalar página como app…</b> y confirmá.</li></ol>';
    } else {
      pasos = '<p style="margin:0">Para instalar Reportes como aplicación abrí el sistema en <b>Google Chrome</b> o <b>Microsoft Edge</b>.</p>';
    }
    aviso('Instalar Reportes en este equipo', pasos +
      '<p style="margin:12px 0 0;font-size:13px;color:#8a94a3">Queda el ícono en el escritorio y en el menú Inicio, y Reportes abre en su propia ventana.</p>');
  }

  document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-pwa-install]');
    if (!btn) return;
    e.preventDefault();
    if (deferredPrompt) {
      deferredPrompt.prompt();
      deferredPrompt.userChoice.finally(function () { deferredPrompt = null; });
    } else {
      pasosManuales();
    }
  });

  document.addEventListener('DOMContentLoaded', function () { mostrar(!instalada); });
})();
