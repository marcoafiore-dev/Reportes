/* ==============================================================
   app.js — comportamiento común de todas las páginas:
   buscador de reportes (Ctrl+K / botón "Buscar reporte…").
   Los ítems llegan en window.BUSCADOR (footer.php).
============================================================== */
(function ($) {
    'use strict';
    const items = window.BUSCADOR || [];
    const $q = $('#bk-q'), $lista = $('#bk-lista');
    let visibles = [], sel = 0;

    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const norm = s => String(s ?? '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');

    function filtrar() {
        const palabras = norm($q.val()).split(/\s+/).filter(Boolean);
        visibles = items.filter(it => {
            const txt = norm([it.nombre, it.ruta, it.grupo, it.extra].join(' '));
            return palabras.every(p => txt.includes(p));
        });
        sel = 0;
        pintar();
    }

    function pintar() {
        if (!visibles.length) { $lista.html('<div class="bk-vacio">No hay reportes que coincidan.</div>'); return; }
        let html = '', grupo = null;
        visibles.forEach((it, i) => {
            if (it.grupo !== grupo) { grupo = it.grupo; html += `<div class="bk-g">${esc(grupo)}</div>`; }
            html += `<a class="bk-it ${i === sel ? 'sel' : ''}" href="${esc(it.url)}" data-i="${i}">
                <span class="ic"><i class="${esc(it.icono)}"></i></span>
                <span style="min-width:0"><b>${esc(it.nombre)}</b><span>${esc(it.ruta)}</span></span>
                <span class="enter">Enter ↵</span></a>`;
        });
        $lista.html(html);
        const $s = $lista.find('.bk-it.sel')[0];
        if ($s) $s.scrollIntoView({ block: 'nearest' });
    }

    function abrir() {
        document.body.classList.add('bk-abierto');
        $q.val('');
        filtrar();
        setTimeout(() => $q.trigger('focus'), 10);
    }
    function cerrar() { document.body.classList.remove('bk-abierto'); }

    $('#btn-buscar').on('click', abrir);
    $('#bk-velo').on('click', cerrar);
    $q.on('input', filtrar);
    $lista.on('mousemove', '.bk-it', function () {
        const i = +$(this).data('i');
        if (i !== sel) { sel = i; $lista.find('.bk-it').removeClass('sel').eq(i).addClass('sel'); }
    });

    $(document).on('keydown', ev => {
        const abierto = document.body.classList.contains('bk-abierto');
        if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 'k') {
            ev.preventDefault();
            abierto ? cerrar() : abrir();
            return;
        }
        if (!abierto) return;
        if (ev.key === 'Escape') { cerrar(); }
        else if (ev.key === 'ArrowDown' && visibles.length) { ev.preventDefault(); sel = (sel + 1) % visibles.length; pintar(); }
        else if (ev.key === 'ArrowUp' && visibles.length) { ev.preventDefault(); sel = (sel - 1 + visibles.length) % visibles.length; pintar(); }
        else if (ev.key === 'Enter' && visibles[sel]) { ev.preventDefault(); location.href = visibles[sel].url; }
    });

    /* ---------- Panel de ayuda del informe ---------- */
    const $ay = $('#ay-panel');
    if ($ay.length) {
        const abrirAyuda = () => document.body.classList.add('ay-abierto');
        const cerrarAyuda = () => document.body.classList.remove('ay-abierto');
        $('#btn-ayuda').on('click', abrirAyuda);
        $('#ay-cerrar, #ay-velo').on('click', cerrarAyuda);
        $ay.on('click', '.ay-tabs button', function () {
            const t = $(this).data('tab');
            $(this).addClass('on').siblings().removeClass('on');
            $ay.find('.ay-tab').attr('hidden', true).filter(`[data-tab="${t}"]`).removeAttr('hidden');
        });
        $(document).on('keydown', ev => { if (ev.key === 'Escape' && document.body.classList.contains('ay-abierto')) cerrarAyuda(); });
    } else {
        $('#btn-ayuda').remove();
    }
})(jQuery);
