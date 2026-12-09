/* ==============================================================
   visor.js — dibuja cualquier reporte a partir del JSON de su _ajax.php
   (KPIs, notas, gráficos Chart.js, tablas DataTables, Excel, PDF y el
   panel de detalle al hacer clic en una fila).

   window.REPORTE = { codigo, nombre, ruta, ajax, hoy, bloques? }
   Si hay 'bloques', se pide un bloque por request, en orden, y se va
   dibujando lo que llega (el servidor corta los pedidos largos).

   Lo que puede devolver el ajax (todas las claves son opcionales):
     kpis:     [{ titulo, valor, formato: moneda|numero|porcentaje|texto, detalle, etiqueta: {texto, tipo}, signo: true,
                  comparado: valor del período comparado, inverso: true (si subir es malo, ej. gastos) }]
     avisos:   [{ tipo: success|info|warning|danger, texto }]   success/info van a la línea de estado; warning/danger como nota
     graficos: [{ id, titulo, subtitulo, tipo: bar|horizontalBar|line|pie|doughnut, labels, series: [{ nombre, datos, color, colores }],
                  formato, ancho, leyenda: [{ texto, color }], nota, apilado }]
     tablas:   [{ id, titulo, subtitulo, filas, colapsada, clase: 'matriz', opciones: { paginar, ordenar, buscar },
                  columnas: [{ clave, titulo, ayuda, total, destacar, inverso,
                               tipo: texto|codigo|moneda|numero|porcentaje|fecha|badge|dimension|etiqueta|variacion,
                               estilo: 'margen' | 'barra' (para porcentajes), si, no, mapa }],
                  detalle: { clave, clave2?, titulo } → clic en la fila abre el panel con bloque=detalle }]
               fila._clase: seccion|subtotal|total (destacada, no suma) · fila._sin_det: sin detalle · fila._var_inv: variación invertida
     comparacion: { etiqueta, desde, hasta }   (si se eligió "Comparar con")
   El bloque "detalle" devuelve { titulo, subtitulo, kpis, avisos, tablas } y se dibuja en el panel lateral.
============================================================== */
(function ($) {
    'use strict';

    const R = window.REPORTE;
    const CSRF = $('meta[name="csrf-token"]').attr('content');
    const USUARIO = $('meta[name="usuario"]').attr('content') || '';
    const PALETA = ['#742472', '#0e7490', '#d97706', '#4f46e5', '#059669', '#be185d', '#64748b', '#0284c7', '#a16207', '#7c3aed'];
    const NUMERICOS = ['moneda', 'numero', 'porcentaje', 'variacion'];

    let ultimo = null;      // última respuesta completa (para exportar)
    let detalleActual = null; // último detalle abierto (para exportar)
    let graficos = [];      // instancias Chart.js
    let ejecutando = false;
    let reloj = null;
    let contTablas = 0;

    /* ---------------- Formatos ---------------- */
    const nf2 = new Intl.NumberFormat('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const nf0 = new Intl.NumberFormat('es-AR', { maximumFractionDigits: 2 });
    const nf1 = new Intl.NumberFormat('es-AR', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const num = v => { const n = parseFloat(v); return isNaN(n) ? 0 : n; };
    const vacio = v => v === null || v === undefined || v === '';
    // Símbolo de moneda del resultado que se está mostrando ("$" o "US$"): lo manda el servidor en d.simbolo.
    let SIMB = '$';
    const usarSimbolo = d => { SIMB = (d && d.simbolo) || '$'; };
    const moneda = v => { const n = num(v); return (n < 0 ? '-' : '') + SIMB + ' ' + nf2.format(Math.abs(n)); };
    function monedaCorta(v) {
        const n = num(v), a = Math.abs(n), s = n < 0 ? '-' : '';
        if (a >= 1e6) return s + SIMB + ' ' + nf0.format(Math.round(a / 1e5) / 10) + ' M';
        if (a >= 1e3) return s + SIMB + ' ' + nf0.format(Math.round(a / 100) / 10) + ' mil';
        return moneda(n);
    }
    function fecha(v) {
        if (vacio(v)) return '';
        const m = String(v).match(/^(\d{4})-?(\d{2})-?(\d{2})/);
        return m ? `${m[3]}/${m[2]}/${m[1]}` : String(v);
    }
    const fechaIso = v => { const m = String(v ?? '').match(/^(\d{4})-?(\d{2})-?(\d{2})/); return m ? `${m[1]}-${m[2]}-${m[3]}` : ''; };
    function fechaHora(s) {
        const m = String(s || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
        return m ? `${m[3]}/${m[2]}/${m[1]} ${m[4]}:${m[5]}` : s;
    }
    const pct = v => nf0.format(num(v)) + ' %';
    function formatear(v, tipo) {
        if (NUMERICOS.includes(tipo) && vacio(v)) return '<span class="text-muted">—</span>';
        switch (tipo) {
            case 'moneda': return moneda(v);
            case 'numero': return nf0.format(num(v));
            case 'porcentaje': return pct(v);
            case 'fecha': return fecha(v) || '<span class="text-muted">—</span>';
            default: return esc(v);
        }
    }
    /** Texto plano de una celda (Excel / PDF). */
    function textoCelda(v, c) {
        if (vacio(v)) return (c && c.vacio) || '';
        switch (c.tipo) {
            case 'moneda': return moneda(v);
            case 'numero': return nf0.format(num(v));
            case 'porcentaje': return c.estilo ? nf1.format(num(v)) + ' %' : pct(v);
            case 'variacion': return (num(v) > 0 ? '+' : '') + nf1.format(num(v)) + ' %';
            case 'fecha': return fecha(v);
            case 'badge': return esSi(v) ? (c.si || 'Sí') : (esNo(v) ? (c.no || 'No') : String(v));
            case 'enlace': return '';
            case 'etiqueta': return ((c.mapa || {})[v] || [v])[0];
            case 'dimension': return 'Dim ' + v;
            default: return String(v);
        }
    }
    const esSi = v => ['Y', 'tYES', 'S', 'Si', 'Sí', '1', 'true', true, 1].includes(v);
    const esNo = v => ['N', 'tNO', 'No', '0', 'false', false, 0].includes(v);

    /** Variación % y si es buena o mala (inverso: subir es malo). */
    function claseVar(v, inverso) {
        const n = num(v);
        if (Math.abs(n) < 0.05) return 'neutro';
        return (n > 0) !== !!inverso ? 'bien' : 'mal';
    }
    function htmlVar(v, inverso) {
        if (vacio(v)) return '<span class="text-muted">—</span>';
        const n = num(v), cl = claseVar(n, inverso);
        const ic = Math.abs(n) < 0.05 ? '' : `<i class="fas fa-caret-${n > 0 ? 'up' : 'down'}"></i>`;
        return `<span class="var ${cl}">${ic}${n > 0 ? '+' : ''}${nf1.format(n)} %</span>`;
    }

    /* ---------------- Rangos rápidos ---------------- */
    const ymd = d => d.toISOString().slice(0, 10);
    function rango(clave) {
        const [y, m, d] = R.hoy.split('-').map(Number);
        const hoy = new Date(Date.UTC(y, m - 1, d));
        const ini = (yy, mm) => new Date(Date.UTC(yy, mm, 1));
        switch (clave) {
            case 'mes_actual': return [ymd(ini(y, m - 1)), ymd(hoy)];
            case 'ultimos_3_meses': return [ymd(ini(y, m - 3)), ymd(hoy)];
            case 'anio_actual': return [`${y}-01-01`, ymd(hoy)];
            case 'anio_anterior': return [`${y - 1}-01-01`, `${y - 1}-12-31`];
            default: return [ymd(ini(y, m - 2)), ymd(new Date(Date.UTC(y, m - 1, 0)))];
        }
    }
    $('.rangos-rapidos').on('click', '[data-rango]', function () {
        const [d, h] = rango($(this).data('rango'));
        $('[name="desde"]').val(d);
        $('[name="hasta"]').val(h);
        $(this).addClass('active').siblings().removeClass('active');
    });
    $('#form-filtros input[type=date]').on('change', () => $('.rangos-rapidos .chip').removeClass('active'));

    /* ---------------- Ejecución ---------------- */
    function frenarReloj() { if (reloj) { clearInterval(reloj); reloj = null; } }

    /** Maneja 401/419 (devuelve null) o arma el mensaje de error de un request fallido. */
    function mensajeError(xhr, estado) {
        const res = xhr.responseJSON || {};
        if (xhr.status === 401) {
            Swal.fire({ icon: 'warning', title: 'Sesión vencida', text: res.error || 'Volvé a ingresar.' })
                .then(() => { location.href = 'login.html?volver=' + encodeURIComponent(location.pathname + location.search); });
            return null;
        }
        if (xhr.status === 419) {
            Swal.fire({ icon: 'warning', text: res.error }).then(() => location.reload());
            return null;
        }
        if (res.error) return res.error;
        return estado === 'timeout'
            ? 'SAP tardó demasiado en responder. Probá con un rango más chico.'
            : 'Error inesperado del servidor (HTTP ' + xhr.status + '). Probablemente el servidor cortó el pedido por tiempo.';
    }

    /** Filtros con los que se generó el último resultado (el detalle y las exportaciones usan los mismos). */
    let filtrosUsados = null;
    function pedir(extra, forzar, filtros) {
        const datos = (filtros || $('#form-filtros').serializeArray()).slice();
        datos.push({ name: 'forzar', value: forzar ? '1' : '0' });
        Object.entries(extra || {}).forEach(([k, v]) => datos.push({ name: k, value: v }));
        return $.ajax({ url: R.ajax, method: 'POST', data: $.param(datos), headers: { 'X-CSRF-Token': CSRF }, dataType: 'json', timeout: 310000 });
    }

    function terminar() {
        frenarReloj();
        ejecutando = false;
        $('#btn-generar').prop('disabled', false);
        $('#resultado').removeClass('resultado-cargando');
        if (ultimo) $('#btn-excel, #btn-pdf, #btn-refrescar').prop('disabled', false);
    }

    function ejecutar(forzar) {
        if (ejecutando) return;
        const form = document.getElementById('form-filtros');
        if (!form.reportValidity()) return;
        ejecutando = true;
        filtrosUsados = $(form).serializeArray();
        filtrosTexto = leerFiltros();
        $('#btn-generar, #btn-refrescar, #btn-excel, #btn-pdf').prop('disabled', true);
        $('#resultado').addClass('resultado-cargando');

        if (Array.isArray(R.bloques) && R.bloques.length) {
            ejecutarPorBloques(forzar);
            return;
        }

        const t0 = Date.now();
        const pintar = () => $('#estado-reporte').html(`<span class="cargando"><span class="spinner"></span>Consultando SAP… <strong class="num">${Math.floor((Date.now() - t0) / 1000)} s</strong></span>`
            + (Date.now() - t0 > 8000 ? '<span class="text-muted">Los informes grandes pueden tardar hasta un minuto.</span>' : ''));
        pintar();
        reloj = setInterval(pintar, 1000);

        pedir({}, forzar, filtrosUsados)
            .done(res => { ultimo = res; pintarResultado(res.datos || {}); pintarEstado(res.meta || {}, res.datos || {}); })
            .fail((xhr, estado) => {
                $('#estado-reporte').empty();
                const msg = mensajeError(xhr, estado);
                if (msg) Swal.fire({ icon: 'error', title: 'No se pudo generar el reporte', text: msg });
            })
            .always(terminar);
    }

    function ejecutarPorBloques(forzar) {
        const total = R.bloques.length;
        const acumulado = { kpis: [], avisos: [], graficos: [], tablas: [], comparacion: null, resumen: null };
        const resultados = [];   // 'ok' | 'mal' por bloque
        const t0 = Date.now();
        let i = 0, meta = null, metaCache = null, cortado = false;

        const barra = () => R.bloques.map((_, j) => `<span class="${resultados[j] ? 'p-' + resultados[j] : (j === i ? 'p-actual' : '')}"></span>`).join('');
        const pintarProgreso = () => {
            const b = R.bloques[Math.min(i, total - 1)];
            $('#estado-reporte').html(`<span class="cargando"><span class="spinner"></span>Paso <strong>${i + 1} de ${total}</strong>: ${esc(b.titulo)}…</span>`
                + `<span class="pasos">${barra()}</span><span class="num">${Math.floor((Date.now() - t0) / 1000)} s</span>`);
        };
        frenarReloj();
        pintarProgreso();
        reloj = setInterval(pintarProgreso, 1000);

        const siguiente = () => {
            if (cortado) return;
            if (i >= total) {
                frenarReloj();
                // Si algún paso con datos vino de la caché, se informa (con la fecha en que se generó).
                ultimo = { datos: acumulado, meta: Object.assign({}, meta || {}, { duracion_ms: Date.now() - t0 },
                    metaCache ? { desde_cache: true, generado_en: metaCache.generado_en } : { desde_cache: false }) };
                if (meta) {
                    pintarEstado(ultimo.meta, acumulado, resultados);
                } else {
                    $('#estado-reporte').html('<span class="error"><i class="fas fa-times-circle mr-1"></i>Ningún paso se pudo completar.</span>');
                }
                terminar();
                return;
            }
            const b = R.bloques[i];
            pedir({ bloque: b.id }, forzar, filtrosUsados)
                .done(res => {
                    const d = res.datos || {};
                    ['kpis', 'avisos', 'graficos', 'tablas'].forEach(k => acumulado[k].push(...(d[k] || [])));
                    if (d.comparacion) acumulado.comparacion = d.comparacion;
                    if (d.resumen) acumulado.resumen = d.resumen;
                    if (d.simbolo) acumulado.simbolo = d.simbolo;
                    meta = res.meta || meta;
                    if (res.meta && res.meta.desde_cache) metaCache = res.meta;
                    resultados[i] = 'ok';
                })
                .fail((xhr, estado) => {
                    const msg = mensajeError(xhr, estado);
                    if (msg === null) { cortado = true; terminar(); return; }
                    resultados[i] = 'mal';
                    acumulado.avisos.push({ tipo: 'danger', texto: `${b.titulo}: ${msg}` });
                })
                .always(() => {
                    if (cortado) return;
                    pintarResultado(acumulado);
                    i++;
                    siguiente();
                });
        };
        siguiente();
    }

    $('#form-filtros').on('submit', ev => { ev.preventDefault(); ejecutar(false); });
    $('#btn-refrescar').on('click', () => ejecutar(true));
    $('#btn-excel').on('click', () => exportarExcel(ultimo && ultimo.datos, ultimo && ultimo.meta));
    $('#btn-pdf').on('click', () => exportarPdf(ultimo && ultimo.datos, ultimo && ultimo.meta));

    /** Línea de estado: origen de los datos, tiempo, pasos, base y los avisos informativos. */
    function pintarEstado(meta, datos, resultados) {
        const partes = [];
        if (meta.desde_cache) {
            partes.push(`<span class="cache"><i class="fas fa-bolt"></i>Desde caché</span>`, `<span>generado el ${esc(fechaHora(meta.generado_en))}</span>`);
        } else {
            partes.push(`<span class="ok">Datos en vivo de SAP</span>`, `<span class="num">${nf0.format(Math.round((meta.duracion_ms || 0) / 100) / 10)} s</span>`);
        }
        if (resultados && resultados.length) {
            const ok = resultados.filter(r => r === 'ok').length;
            partes.push(`<span class="pasos">${resultados.map(r => `<span class="p-${r}"></span>`).join('')}</span><span>${ok} de ${resultados.length} pasos${ok < resultados.length ? ' · <span class="error">' + (resultados.length - ok) + ' con error</span>' : ''}</span>`);
        }
        (datos.avisos || []).filter(a => a.tipo === 'info' || a.tipo === 'success').forEach(a => {
            const comp = /^Comparado con /.test(a.texto);
            partes.push(comp ? `<span class="comp"><i class="fas fa-exchange-alt"></i>${esc(a.texto)}</span>` : `<span>${esc(a.texto)}</span>`);
        });
        $('#estado-reporte').html(partes.join('<span class="sep">·</span>'));
    }

    /* ---------------- Render ---------------- */
    function htmlNotas(avisos) {
        return (avisos || []).filter(a => a.tipo === 'warning' || a.tipo === 'danger').map(a => {
            const ic = a.tipo === 'danger' ? 'times-circle' : 'exclamation-triangle';
            const acc = a.accion ? `<button type="button" class="btn-r nota-accion" data-accion="${esc(JSON.stringify(a.accion))}"><i class="fas fa-search"></i>${esc(a.accion.texto)}</button>` : '';
            return `<div class="nota ${esc(a.tipo)}"><i class="fas fa-${ic}"></i><div class="nota-txt">${esc(a.texto)}${a.explicacion ? `<small>${esc(a.explicacion)}</small>` : ''}</div>${acc}</div>`;
        }).join('');
    }
    // Botón de un aviso: abre el detalle que indica (ej. asientos sin centro de costo).
    $(document).on('click', '.nota-accion', function () {
        const a = JSON.parse($(this).attr('data-accion'));
        abrirPanel({ bloque: 'detalle', tabla: a.tabla, clave: a.clave }, 'Detalle', a.titulo || a.texto, '');
    });

    /* ---------------- "En resumen" ---------------- */
    // Marcas del servidor: **negrita** [-rojo-] [+verde+] {{kpi:id|texto}}. Se escapa antes de interpretarlas.
    function marcas(t) {
        return esc(t)
            .replace(/\*\*(.+?)\*\*/g, '<b>$1</b>')
            .replace(/\[-(.+?)-\]/g, '<span class="rojo">$1</span>')
            .replace(/\[\+(.+?)\+\]/g, '<span class="verde">$1</span>')
            .replace(/\{\{kpi:([a-z_]+)\|(.+?)\}\}/g, '<a class="lnk" data-kpi-id="$1">$2 →</a>');
    }
    const sinMarcas = t => String(t || '').replace(/\*\*(.+?)\*\*/g, '$1').replace(/\[-(.+?)-\]/g, '$1').replace(/\[\+(.+?)\+\]/g, '$1').replace(/\s*\{\{kpi:[a-z_]+\|.+?\}\}/g, '');
    const ICONO_RES = { mal: 'arrow-down', bien: 'arrow-up', igual: 'equals', alerta: 'exclamation', info: 'info' };
    function htmlResumen(r) {
        if (!r || !(r.items || []).length) return '';
        return `<section class="resumen"><div class="resumen-h"><span class="ic"><i class="fas fa-lightbulb"></i></span><h3>En resumen</h3><span class="sub">${esc(r.subtitulo || '')}</span>
            <div class="der"><button type="button" class="btn-r chico" id="btn-copiar-resumen"><i class="far fa-copy"></i>Copiar</button></div></div>
            <ul>${r.items.map(it => `<li><span class="b ${esc(it.tipo)}"><i class="fas fa-${ICONO_RES[it.tipo] || 'info'}"></i></span><div>${marcas(it.texto)}</div></li>`).join('')}</ul></section>`;
    }
    function textoResumen(r) {
        return (r && r.items || []).map(it => '• ' + sinMarcas(it.texto)).join('\n');
    }

    function valorKpi(k) {
        if (vacio(k.valor) && k.vacio) return { v: esc(k.vacio), clase: 'txt na' };
        switch (k.formato) {
            case 'moneda': return { v: moneda(k.valor), clase: 'moneda' + (k.signo ? ((num(k.valor) < 0) !== !!k.invertir_color ? ' neg' : ' pos') : '') };
            case 'numero': return { v: nf0.format(num(k.valor)), clase: '' };
            case 'porcentaje': return { v: pct(k.valor), clase: '' };
            case 'variacion':
                if (vacio(k.valor)) return { v: '—', clase: '' };
                return { v: (num(k.valor) > 0 ? '+' : '') + nf1.format(num(k.valor)) + ' %', clase: claseVar(k.valor, k.inverso) === 'bien' ? 'pos' : (claseVar(k.valor, k.inverso) === 'mal' ? 'neg' : '') };
            default: return { v: esc(k.valor), clase: 'txt' };
        }
    }
    /** Variación de un KPI contra el comparado: { pct, clase } o null. */
    function varKpi(k) {
        if (vacio(k.comparado)) return null;
        const ant = num(k.comparado), act = num(k.valor);
        if (Math.abs(ant) < 0.005) return null;
        const p = (act - ant) * 100 / Math.abs(ant);
        return { pct: p, clase: claseVar(p, k.inverso) };
    }
    function htmlKpis(kpis, comparacion) {
        if (!(kpis || []).length) return '';
        return '<section class="kpis">' + kpis.map((k, i) => {
            const click = comparacion && k.comp_id && !vacio(k.comparado);
            const { v, clase } = valorKpi(k);
            let valor = v + (k.total !== undefined ? ` <small>/ ${esc(k.total)}</small>` : '');
            const tag = k.etiqueta ? `<span class="tag ${esc(k.etiqueta.tipo || '')}">${esc(k.etiqueta.texto)}</span>` : '';
            let comp = '';
            if (comparacion && !vacio(k.comparado)) {
                const vk = varKpi(k);
                const antTxt = k.formato === 'moneda' ? monedaCorta(k.comparado) : nf0.format(num(k.comparado));
                comp = `<div class="kpi-c">${vk ? `<span class="delta ${vk.clase === 'neutro' ? '' : vk.clase}">${vk.clase === 'neutro' ? '=' : `<i class="fas fa-caret-${vk.pct >= 0 ? 'up' : 'down'}"></i>`}${nf1.format(Math.abs(vk.pct))} %</span>` : '<span class="delta">nuevo</span>'}vs. ${esc(comparacion.etiqueta)} (${antTxt})</div>`;
                if (click) comp += '<div class="kpi-ver">Ver qué cambió <i class="fas fa-arrow-right"></i></div>';
            }
            const inf = k.ayuda ? `<span class="inf" tabindex="0" aria-label="Qué es"><i class="fas fa-info-circle"></i><span class="tip"><b>${esc(k.titulo)}</b>${esc(k.ayuda)}${k.formula ? `<code>${esc(k.formula)}</code>` : ''}</span></span>` : '';
            return `<div class="kpi${click ? ' kpi-click' : ''}"${click ? ` data-kpi="${i}" role="button" tabindex="0"` : ''}><div class="kpi-cuerpo"><div class="kpi-l">${esc(k.titulo)}${inf}</div><div class="kpi-v ${clase}">${valor}</div>`
                + (k.detalle || tag ? `<div class="kpi-d">${tag}${esc(k.detalle || '')}</div>` : '') + comp + `</div></div>`;
        }).join('') + '</section>';
    }

    function pintarResultado(d) {
        usarSimbolo(d);
        graficos.forEach(g => g.destroy());
        graficos = [];
        const $r = $('#resultado').empty();

        $r.append(htmlResumen(d.resumen));
        $r.append(htmlNotas(d.avisos));
        $r.append(htmlKpis(d.kpis, d.comparacion));
        $r.find('.resumen .lnk').on('click', function () {
            const k = (d.kpis || []).find(x => x.comp_id === $(this).data('kpi-id'));
            if (k && d.comparacion) abrirPanel({ bloque: 'comparar', kpi: k.comp_id }, 'Comparación de períodos', k.titulo, 'vs. ' + d.comparacion.etiqueta);
        });
        $r.find('#btn-copiar-resumen').on('click', function () {
            const txt = R.nombre + ' · ' + (d.resumen.subtitulo || '').split(' · ')[0] + '\n' + textoResumen(d.resumen);
            const listo = () => { $(this).html('<i class="fas fa-check"></i>Copiado'); setTimeout(() => $(this).html('<i class="far fa-copy"></i>Copiar'), 1800); };
            if (navigator.clipboard) navigator.clipboard.writeText(txt).then(listo, () => {}); else { const t = $('<textarea>').val(txt).appendTo('body').select(); document.execCommand('copy'); t.remove(); listo(); }
        });
        $r.find('.kpi .inf').on('click keydown', ev => ev.stopPropagation());
        $r.find('.kpi-click').on('click keydown', function (ev) {
            if (ev.type === 'keydown' && ev.key !== 'Enter' && ev.key !== ' ') return;
            ev.preventDefault();
            const k = d.kpis[+$(this).data('kpi')];
            abrirPanel({ bloque: 'comparar', kpi: k.comp_id }, 'Comparación de períodos', k.titulo, 'vs. ' + d.comparacion.etiqueta);
        });

        if ((d.graficos || []).length) {
            const $f = $('<div class="fila-graficos"></div>');
            d.graficos.forEach((g, i) => {
                const alto = g.tipo === 'horizontalBar' ? Math.max(120, (g.labels || []).length * 34 + 30) : 260;
                const leyenda = (g.leyenda || []).length ? `<div class="leyenda">${g.leyenda.map(l => `<span style="--c:${esc(l.color)}">${esc(l.texto)}</span>`).join('')}</div>` : '';
                const nota = g.nota ? `<div class="nota warning" style="margin:12px 0 0"><i class="fas fa-info-circle"></i><div>${esc(g.nota)}</div></div>` : '';
                const vistas = (g.vistas || []).length > 1
                    ? `<div class="der"><div class="seg-graf" role="group" aria-label="Agrupar el gráfico">${g.vistas.map(v => `<button type="button" data-graf="${i}" data-vista="${esc(v.id)}" class="${v.id === g.vista ? 'on' : ''}">${esc(v.nombre)}</button>`).join('')}</div></div>` : '';
                $f.append(`<section class="card-r" style="--ancho:${Math.min(12, Math.max(4, g.ancho || 6))}">
                    <div class="card-r-h"><h3 data-titulo-graf="${i}">${esc(g.titulo)}</h3>${g.subtitulo ? `<span class="sub">${esc(g.subtitulo)}</span>` : ''}${vistas}</div>
                    <div class="card-r-b"><div class="grafico-caja" style="height:${alto}px"><canvas id="graf-${i}"></canvas></div>${leyenda}${nota}</div></section>`);
            });
            $r.append($f);
            d.graficos.forEach((g, i) => graficos.push(crearGrafico('graf-' + i, g)));
            // Cambiar la vista de un gráfico (ej. por día / semana / mes) sin volver a pedir datos.
            $f.on('click', '.seg-graf button', function () {
                const i = +$(this).data('graf'), g = d.graficos[i];
                const v = (g.vistas || []).find(x => x.id === String($(this).data('vista')));
                if (!v || !graficos[i]) return;
                g.vista = v.id;
                $(this).addClass('on').siblings().removeClass('on');
                const ch = graficos[i];
                ch.data.labels = v.labels;
                v.series.forEach((s, j) => { if (ch.data.datasets[j]) ch.data.datasets[j].data = s.datos; });
                ch.update();
                if (v.titulo) $f.find(`[data-titulo-graf="${i}"]`).text(v.titulo);
            });
        }

        (d.tablas || []).forEach(t => $r.append(crearTabla(t, true)));

        if (!(d.avisos || []).length && !(d.kpis || []).length && !(d.tablas || []).length && !(d.graficos || []).length) {
            $r.append('<div class="card-r"><div class="vacio"><div class="vacio-ic"><i class="fas fa-inbox"></i></div><h4>Sin datos</h4><p>El reporte no devolvió datos para estos filtros.</p></div></div>');
        }
    }

    function crearGrafico(id, g) {
        Chart.defaults.font.family = "'Inter', system-ui, sans-serif";
        Chart.defaults.font.size = 12;
        Chart.defaults.color = '#8a94a3';
        const fmt = g.formato === 'moneda' ? monedaCorta : (g.formato === 'porcentaje' ? v => nf0.format(v) + ' %' : v => nf0.format(v));
        const fmtTip = g.formato === 'moneda' ? moneda : fmt;
        const torta = g.tipo === 'pie' || g.tipo === 'doughnut';
        const horizontal = g.tipo === 'horizontalBar';
        const series = (g.series || []).map((s, i) => {
            const color = s.color || PALETA[i % PALETA.length];
            const colores = s.colores || (torta ? g.labels.map((_, j) => PALETA[j % PALETA.length]) : null);
            return {
                label: s.nombre, data: s.datos,
                backgroundColor: colores || color,
                borderColor: torta ? '#fff' : (colores || color),
                borderWidth: torta ? 2 : (g.tipo === 'line' ? 2 : 0),
                borderRadius: torta ? 0 : 4,
                borderSkipped: false,
                tension: 0.25,
                pointRadius: g.tipo === 'line' ? 2 : 0,
                barThickness: horizontal ? (g.apilado ? 16 : 14) : undefined,
                maxBarThickness: 36,
                categoryPercentage: 0.7,
            };
        });
        return new Chart(document.getElementById(id), {
            type: horizontal ? 'bar' : g.tipo,
            data: { labels: g.labels, datasets: series },
            options: {
                responsive: true, maintainAspectRatio: false,
                indexAxis: horizontal ? 'y' : 'x',
                cutout: g.tipo === 'doughnut' ? '62%' : undefined,
                plugins: {
                    legend: { display: torta || series.length > 1, position: torta ? 'right' : 'top', align: 'start', labels: { boxWidth: 10, boxHeight: 10, color: '#475467' } },
                    tooltip: {
                        backgroundColor: '#101828', padding: 10, cornerRadius: 8, titleFont: { weight: '600' },
                        callbacks: { label: c => ` ${c.dataset.label ? c.dataset.label + ': ' : ''}${fmtTip(torta ? c.parsed : (horizontal ? c.parsed.x : c.parsed.y))}` },
                    },
                },
                scales: torta ? {} : {
                    [horizontal ? 'x' : 'y']: { stacked: !!g.apilado, beginAtZero: true, border: { display: false }, ticks: { callback: v => fmt(v), maxTicksLimit: 6 }, grid: { color: '#eff1f4' } },
                    [horizontal ? 'y' : 'x']: { stacked: !!g.apilado, border: { color: '#e6e8ec' }, grid: { display: false }, ticks: { color: '#475467' } },
                },
            },
        });
    }

    function celda(v, c, fila) {
        switch (c.tipo) {
            case 'enlace':   // v = URL relativa de la plataforma; c.texto = texto del enlace
                return vacio(v) ? '' : `<a href="${esc(v)}" target="_blank" rel="noopener" class="enlace-celda" onclick="event.stopPropagation()"><i class="fas fa-external-link-alt mr-1"></i>${esc(c.texto || 'Abrir')}</a>`;
            case 'badge':
                if (esSi(v)) return `<span class="estado-punto si">${esc(c.si || 'Sí')}</span>`;
                if (esNo(v)) return `<span class="estado-punto no">${esc(c.no || 'No')}</span>`;
                return vacio(v) ? '' : `<span class="pill">${esc(v)}</span>`;
            case 'etiqueta': {   // c.mapa = { valor: ['Texto', 'ok|mal|marca|aviso|'] }
                const m = (c.mapa || {})[v];
                return m ? `<span class="pill ${esc(m[1] || '')}">${esc(m[0])}</span>` : esc(v);
            }
            case 'dimension': {
                const n = parseInt(v, 10);
                return `<span class="chip-dim ${n === 1 ? '' : (n === 2 ? 'd2' : 'dx')}">Dim ${esc(v)}</span>`;
            }
            case 'moneda': {
                if (vacio(v)) return `<span class="text-muted">${esc(c.vacio || '—')}</span>`;
                const t = moneda(v);
                if (c.estilo === 'diferencia') {
                    const cl = claseVar(num(v) > 0 ? 1 : -1, c.inverso);
                    return `<span class="var ${Math.abs(num(v)) < 0.005 ? 'neutro' : cl}">${num(v) > 0 ? '+' : ''}${t}</span>`;
                }
                return num(v) < 0 ? `<span class="neg">${t}</span>` : t;
            }
            case 'variacion':
                return htmlVar(v, !!c.inverso !== !!(fila && fila._var_inv));
            case 'porcentaje':
                if (vacio(v)) return `<span class="text-muted">${esc(c.vacio || '—')}</span>`;
                if (c.estilo === 'margen') return `<span class="mg ${num(v) < 0 ? 'neg' : (num(v) < 5 ? 'bajo' : '')}">${nf1.format(num(v))} %</span>`;
                if (c.estilo === 'barra') return `<span class="barra-pct">${nf1.format(num(v))} %<i><b style="width:${Math.max(0, Math.min(100, num(v)))}%"></b></i></span>`;
                return pct(v);
            default: return formatear(v, c.tipo);
        }
    }

    /** Fila con detalle disponible (no destacada, con valor en la clave). */
    /** Total de una columna; null si la columna admite "vacío" (ej. No aplica) y ninguna fila tiene valor. */
    const sumaCol = (filas, c) => (c.vacio && filas.every(f => vacio(f[c.clave]))) ? null : filas.reduce((a, f) => a + num(f[c.clave]), 0);
    const tieneDetalle = (t, f) => t.detalle && f && !f._clase && !f._sin_det && !vacio(f[t.detalle.clave]);

    function crearTabla(t, conDetalle, enPanel) {
        const id = 'tabla-' + (++contTablas);
        const cols = t.columnas || [];
        const derecha = c => NUMERICOS.includes(c.tipo) || c.tipo === 'fecha';
        const op = t.opciones || {};
        const det = conDetalle && t.detalle;
        const hayTotales = cols.some(c => c.total);
        const totales = {};
        const filasDato = (t.filas || []).filter(f => !f._clase);
        cols.forEach(c => { if (c.total) totales[c.clave] = sumaCol(filasDato, c); });
        const thExtra = det ? '<th></th>' : '';

        const $card = $(`<section class="card-r ${t.colapsada ? 'plegada' : ''}">
            <div class="card-r-h">
                <h3>${esc(t.titulo)}</h3><span class="sub num">${t.subtitulo ? esc(t.subtitulo) : nf0.format(filasDato.length)}</span>
                ${det ? `<span class="sub"><i class="fas fa-mouse-pointer mr-1"></i>clic en una fila para ver el detalle</span>` : ''}
                <div class="der"><button type="button" class="btn-plegar" aria-label="Mostrar u ocultar"><i class="fas fa-chevron-${t.colapsada ? 'down' : 'up'}"></i></button></div>
            </div>
            <div class="card-r-b" style="padding:14px 0 14px"><div class="tabla-wrap"><table id="${id}" class="tabla-reporte ${esc(t.clase || '')} ${det ? 'con-detalle' : ''}">
                <thead><tr>${cols.map(c => `<th class="${derecha(c) ? 'r' : ''}"${c.ayuda ? ` title="${esc(c.ayuda)}"` : ''}>${esc(c.titulo)}</th>`).join('')}${thExtra}</tr></thead>
                <tbody></tbody>
                ${hayTotales ? `<tfoot><tr>${cols.map((c, j) => `<th class="${derecha(c) ? 'r' : ''}">${c.total ? celda(totales[c.clave], c) : (j === 0 ? 'Total' : '')}</th>`).join('')}${thExtra}</tr></tfoot>` : ''}
            </table></div></div></section>`);

        $card.find('.btn-plegar').on('click', function () {
            $card.toggleClass('plegada');
            $(this).find('i').toggleClass('fa-chevron-up fa-chevron-down');
            if (!$card.hasClass('plegada')) $('#' + id).DataTable().columns.adjust();
        });

        setTimeout(() => {
            const columnas = cols.map(c => ({
                data: f => f[c.clave],
                className: (derecha(c) ? 'r text-nowrap' : '') + (c.tipo === 'codigo' ? ' cod' : '') + (c.destacar ? ' destacar' : ''),
                render: (v, tipo, fila) => {
                    if (fila && fila._clase === 'seccion' && c !== cols[0]) return '';
                    if (tipo === 'sort' || tipo === 'type') {
                        return NUMERICOS.includes(c.tipo) || c.tipo === 'dimension' ? (vacio(v) ? -Infinity : num(v)) : (c.tipo === 'fecha' ? fechaIso(v) : (v ?? ''));
                    }
                    if (tipo === 'filter') return c.tipo === 'fecha' ? fecha(v) : (v ?? '');
                    return celda(v, c, fila);
                },
            }));
            if (det) columnas.push({ data: null, orderable: false, searchable: false, className: 'ir-det', render: (v, tipo, f) => tieneDetalle(t, f) ? '<i class="fas fa-chevron-right"></i>' : '' });
            const dt = $('#' + id).DataTable({
                data: t.filas || [],
                columns: columnas,
                order: [],
                deferRender: true,
                paging: op.paginar !== false,
                info: op.paginar !== false,
                ordering: op.ordenar !== false,
                searching: op.buscar !== false,
                lengthChange: op.paginar !== false,
                createdRow: (row, data) => {
                    if (data._clase) row.classList.add('fila-' + data._clase);
                    if (det && tieneDetalle(t, data)) row.title = t.detalle.titulo || 'Ver detalle';
                },
            });
            if (det) {
                $('#' + id + ' tbody').on('click', 'tr', function () {
                    const f = dt.row(this).data();
                    if (tieneDetalle(t, f)) abrirDetalle(t, f, !!enPanel);
                });
            }
        }, 0);
        return $card;
    }

    /* ---------------- Panel de detalle ---------------- */
    const $velo = $('<div class="det-velo"></div>').appendTo('body');
    const $panel = $(`<aside class="det-panel" role="dialog" aria-label="Detalle">
        <div class="det-cab">
            <div style="min-width:0"><div class="det-ruta"></div><h2></h2><p></p></div>
            <div class="acc">
                <button type="button" class="btn-r" id="det-pdf" disabled><i class="fas fa-file-pdf"></i>PDF</button>
                <button type="button" class="btn-r" id="det-excel" disabled><i class="fas fa-file-excel"></i>Excel</button>
                <button type="button" class="btn-r icono" id="det-cerrar" aria-label="Cerrar"><i class="fas fa-times"></i></button>
            </div>
        </div>
        <div class="det-cuerpo"></div>
    </aside>`).appendTo('body');
    let pedidoDetalle = null;

    // Historial del panel: al abrir un detalle desde otro detalle (ej. un documento de SAP
    // desde la lista de documentos de un cliente) se puede volver al anterior.
    let pilaPanel = [];
    let panelActual = null;
    function cerrarDetalle() {
        pilaPanel = [];
        document.body.classList.remove('det-abierto');
        if (pedidoDetalle) { pedidoDetalle.abort(); pedidoDetalle = null; }
    }
    $velo.on('click', cerrarDetalle);
    $('#det-cerrar').on('click', cerrarDetalle);
    $(document).on('keydown', ev => { if (ev.key === 'Escape' && document.body.classList.contains('det-abierto') && !document.body.classList.contains('bk-abierto')) cerrarDetalle(); });
    $('#det-excel').on('click', () => detalleActual && exportarExcel(detalleActual.datos, detalleActual.meta, true));
    $('#det-pdf').on('click', () => detalleActual && exportarPdf(detalleActual.datos, detalleActual.meta, true));

    function abrirDetalle(t, f, desdePanel) {
        const extra = { bloque: 'detalle', tabla: t.id, clave: f[t.detalle.clave] };
        if (t.detalle.clave2) extra.clave2 = f[t.detalle.clave2] ?? '';
        if (desdePanel && panelActual) pilaPanel.push(panelActual); else pilaPanel = [];
        const titulo = t.detalle.clave === 'docentry' ? (f.numero || f.interno || '') + (f.nombre ? ' · ' + f.nombre : '') : f[t.detalle.clave] + (f.nombre ? ' · ' + f.nombre : '');
        abrirPanel(extra, t.titulo, titulo, t.detalle.titulo || '');
    }

    let graficosPanel = [];
    function abrirPanel(extra, ruta, titulo, subtitulo) {
        panelActual = { extra, ruta, titulo, subtitulo };
        if (pedidoDetalle) pedidoDetalle.abort();
        detalleActual = null;
        graficosPanel.forEach(g => g.destroy());
        graficosPanel = [];
        $('#det-excel, #det-pdf').prop('disabled', true);
        $panel.find('.det-ruta').text(ruta);
        $panel.find('h2').text(titulo);
        $panel.find('p').text(subtitulo || '');
        const $c = $panel.find('.det-cuerpo').html('<div class="det-cargando"><span class="spinner"></span>Consultando…</div>');
        document.body.classList.add('det-abierto');

        pedidoDetalle = pedir(extra, false, filtrosUsados);
        pedidoDetalle
            .done(res => {
                const d = res.datos || {};
                usarSimbolo(d);
                detalleActual = { datos: d, meta: res.meta || {} };
                if (d.titulo) $panel.find('h2').text(d.titulo);
                if (d.subtitulo) $panel.find('p').text(d.subtitulo);
                $c.empty();
                if (pilaPanel.length) {
                    $('<button type="button" class="det-volver"><i class="fas fa-arrow-left mr-1"></i>Volver</button>').appendTo($c).on('click', () => {
                        const ant = pilaPanel.pop();
                        if (ant) abrirPanel(ant.extra, ant.ruta, ant.titulo, ant.subtitulo);
                    });
                }
                $c.append(htmlNotas(d.avisos)).append(htmlKpis(d.kpis, null));
                (d.graficos || []).forEach((g, i) => {
                    const alto = g.tipo === 'horizontalBar' ? Math.max(120, (g.labels || []).length * 30 + 30) : 240;
                    const leyenda = (g.leyenda || []).length ? `<div class="leyenda">${g.leyenda.map(l => `<span style="--c:${esc(l.color)}">${esc(l.texto)}</span>`).join('')}</div>` : '';
                    $c.append(`<section class="card-r"><div class="card-r-h"><h3>${esc(g.titulo)}</h3></div>
                        <div class="card-r-b"><div class="grafico-caja" style="height:${alto}px"><canvas id="det-graf-${i}"></canvas></div>${leyenda}</div></section>`);
                    graficosPanel.push(crearGrafico('det-graf-' + i, g));
                });
                (d.tablas || []).forEach(tt => $c.append(crearTabla(tt, !!(tt.detalle && tt.detalle.enPanel), true)));
                $('#det-excel, #det-pdf').prop('disabled', false);
            })
            .fail((xhr, estado) => {
                if (estado === 'abort') return;
                const msg = mensajeError(xhr, estado);
                if (msg !== null) $c.html(`<div class="nota danger"><i class="fas fa-times-circle"></i><div>${esc(msg)}</div></div>`);
            })
            .always(() => { pedidoDetalle = null; });
    }

    /* ---------------- Filtros en texto (para Excel y PDF) ---------------- */
    let filtrosTexto = [];
    function leerFiltros() {
        const res = [];
        const d = $('[name="desde"]').val(), h = $('[name="hasta"]').val();
        if (d && h) res.push([$('#form-filtros .campo label').first().text() || 'Período', fecha(d) + ' al ' + fecha(h)]);
        $('#form-filtros .campo').slice(d && h ? 1 : 0).each(function () {
            const $c = $(this);
            const etiqueta = $c.children('label, .lbl').first().text();
            const $sel = $c.find('select');
            const $fecha = $c.find('input[type=date]');
            const valor = $sel.length ? $sel.find('option:selected').text() : ($fecha.length ? fecha($fecha.val()) : $c.find('input:checked').next('span').text());
            if (etiqueta && valor) res.push([etiqueta, valor]);
        });
        return res;
    }

    /* ---------------- Excel ---------------- */
    function exportarExcel(d, meta, esDetalle) {
        usarSimbolo(d);
        if (!d || typeof XLSX === 'undefined') return;
        meta = meta || {};
        const wb = XLSX.utils.book_new();
        const titulo = esDetalle ? (d.titulo || 'Detalle') : R.nombre;

        const resumen = [[titulo], [esDetalle ? R.nombre + (d.subtitulo ? ' · ' + d.subtitulo : '') : R.ruta.join(' > ')], []];
        filtrosTexto.forEach(([k, v]) => resumen.push([k, v]));
        resumen.push(['Base SAP', (meta.companydb || '') + (meta.entorno === 'prod' ? '' : ' (TEST)')]);
        resumen.push(['Generado', fechaHora(meta.generado_en) + (USUARIO ? ' · ' + USUARIO : '')]);
        if (d.resumen && (d.resumen.items || []).length) {
            resumen.push([], ['En resumen']);
            d.resumen.items.forEach(it => resumen.push([sinMarcas(it.texto)]));
        }
        const filaKpi = {};   // fila de cada KPI en la hoja (para el formato de los números)
        if ((d.kpis || []).length) {
            resumen.push([]);
            const hayComp = d.comparacion && d.kpis.some(k => !vacio(k.comparado));
            resumen.push(['Indicador', 'Valor', 'Detalle'].concat(hayComp ? [d.comparacion.etiqueta, 'Var. %'] : []));
            d.kpis.forEach(k => {
                const esNum = ['moneda', 'numero', 'porcentaje'].includes(k.formato);
                const fila = [k.titulo, vacio(k.valor) ? (k.vacio || '') : (esNum ? num(k.valor) : k.valor), k.detalle || ''];
                if (hayComp && !vacio(k.comparado)) {
                    const vk = varKpi(k);
                    fila.push(esNum ? Math.round(num(k.comparado) * 100) / 100 : k.comparado, vk ? Math.round(vk.pct * 10) / 10 : '');
                }
                filaKpi[resumen.length] = k.formato;
                resumen.push(fila);
            });
        }
        const hRes = XLSX.utils.aoa_to_sheet(resumen);
        hRes['!cols'] = [{ wch: 32 }, { wch: 24 }, { wch: 40 }, { wch: 22 }, { wch: 10 }];
        Object.entries(filaKpi).forEach(([r, formato]) => {
            [1, 3].forEach(c => { const ref = XLSX.utils.encode_cell({ r: +r, c }); if (hRes[ref] && typeof hRes[ref].v === 'number' && formato === 'moneda') hRes[ref].z = `"${SIMB}" #,##0.00;[Red]-"${SIMB}" #,##0.00`; });
            const ref = XLSX.utils.encode_cell({ r: +r, c: 4 }); if (hRes[ref] && typeof hRes[ref].v === 'number') hRes[ref].z = '+0.0" %";-0.0" %"';
        });
        XLSX.utils.book_append_sheet(wb, hRes, 'Resumen');

        const usados = new Set(['Resumen']);
        (d.tablas || []).forEach((t, i) => {
            const cols = t.columnas || [];
            const filas = [cols.map(c => c.titulo)];
            (t.filas || []).forEach(f => filas.push(cols.map(c => {
                const v = f[c.clave];
                if (NUMERICOS.includes(c.tipo)) return vacio(v) ? (c.vacio || '') : num(v);
                if (['fecha', 'badge', 'etiqueta'].includes(c.tipo)) return textoCelda(v, c);
                return v ?? '';
            })));
            if (cols.some(c => c.total)) {
                filas.push(cols.map((c, j) => c.total ? (sumaCol((t.filas || []).filter(f => !f._clase), c) ?? (c.vacio || '')) : (j === 0 ? 'Total' : '')));
            }
            const hoja = XLSX.utils.aoa_to_sheet(filas);
            hoja['!cols'] = cols.map(c => ({ wch: ['moneda', 'numero'].includes(c.tipo) ? 18 : Math.min(45, Math.max(10, c.titulo.length + 4)) }));
            const fmtMoneda = `"${SIMB}" #,##0.00;[Red]-"${SIMB}" #,##0.00`;
            cols.forEach((c, j) => {
                if (c.tipo !== 'moneda' && c.tipo !== 'variacion' && c.tipo !== 'porcentaje') return;
                for (let r = 1; r < filas.length; r++) {
                    const ref = XLSX.utils.encode_cell({ r, c: j });
                    if (hoja[ref] && typeof hoja[ref].v === 'number') hoja[ref].z = c.tipo === 'moneda' ? fmtMoneda : '0.0" %"';
                }
            });
            let nombre = (t.titulo || 'Tabla ' + (i + 1)).replace(/[\\\/\?\*\[\]:]/g, ' ').slice(0, 28).trim();
            const base = nombre;
            let n = 2;
            while (usados.has(nombre)) nombre = base.slice(0, 26) + ' ' + n++;
            usados.add(nombre);
            XLSX.utils.book_append_sheet(wb, hoja, nombre);
        });

        XLSX.writeFile(wb, nombreArchivo(esDetalle ? d.titulo : '', meta) + '.xlsx');
    }

    function nombreArchivo(sufijo, meta) {
        const p = (meta && meta.parametros) || {};
        const limpio = s => String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^A-Za-z0-9_-]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 40);
        return R.codigo + (sufijo ? '_' + limpio(sufijo) : '') + (p.desde ? `_${p.desde}_a_${p.hasta}` : '_' + R.hoy);
    }

    /* ---------------- PDF con membrete ---------------- */
    let logoPdf;   // dataURL del logo (o null si no hay)
    function cargarLogo() {
        if (logoPdf !== undefined) return Promise.resolve(logoPdf);
        return fetch('img/logant.png').then(r => r.ok ? r.blob() : null).then(b => b ? new Promise(ok => {
            const fr = new FileReader();
            fr.onload = () => {
                const img = new Image();
                img.onload = () => ok({ url: fr.result, w: img.naturalWidth, h: img.naturalHeight });
                img.onerror = () => ok(null);
                img.src = fr.result;
            };
            fr.readAsDataURL(b);
        }) : null).catch(() => null).then(l => (logoPdf = l));
    }
    // Las fuentes estándar del PDF no tienen algunos símbolos: se reemplazan.
    const txtPdf = s => String(s ?? '').replace(/−/g, '-').replace(/→/g, '->').replace(/[▲]/g, '+').replace(/[▼]/g, '-').replace(/…/g, '...').replace(/[^\x00-\xFF–—‘’“”•›‹€]/g, '');

    async function exportarPdf(d, meta, esDetalle) {
        usarSimbolo(d);
        if (!d || !window.jspdf) return;
        meta = meta || {};
        const btn = esDetalle ? $('#det-pdf') : $('#btn-pdf');
        btn.prop('disabled', true);
        try {
            const logo = await cargarLogo();
            const { jsPDF } = window.jspdf;
            const doc = new jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a4' });
            const W = doc.internal.pageSize.getWidth(), H = doc.internal.pageSize.getHeight(), M = 12;
            const VIOLETA = [116, 36, 114], GRIS = [71, 84, 103], CLARO = [138, 148, 163], BORDE = [230, 232, 236];
            const titulo = esDetalle ? (d.titulo || 'Detalle') : R.nombre;
            const generado = new Date().toLocaleString('es-AR', { dateStyle: 'short', timeStyle: 'short' });

            // Membrete (se repite en cada página)
            const membrete = () => {
                doc.setFillColor(...VIOLETA);
                doc.rect(0, 0, W, 2.2, 'F');
                let x = M;
                if (logo) {
                    const h = 11, w = Math.min(40, h * logo.w / logo.h);
                    doc.addImage(logo.url, 'PNG', M, 6, w, h);
                    x = M + w + 4;
                } else {
                    doc.setFillColor(...VIOLETA);
                    doc.roundedRect(M, 6, 11, 11, 2, 2, 'F');
                    doc.setTextColor(255); doc.setFont('helvetica', 'bold'); doc.setFontSize(9);
                    doc.text('LA', M + 5.5, 13, { align: 'center' });
                    x = M + 15;
                }
                doc.setTextColor(16, 24, 40); doc.setFont('helvetica', 'bold'); doc.setFontSize(11);
                doc.text('Logística Antártica S.A.', x, 10.5);
                doc.setFont('helvetica', 'normal'); doc.setFontSize(8); doc.setTextColor(...CLARO);
                doc.text('Plataforma de Reportes · SAP Business One', x, 15);
                doc.setFontSize(8); doc.setTextColor(...GRIS);
                doc.text(txtPdf(`Base SAP: ${meta.companydb || ''}${meta.entorno === 'prod' ? '' : ' (TEST)'}`), W - M, 10.5, { align: 'right' });
                doc.text(txtPdf(`Generado el ${generado}${USUARIO ? ' por ' + USUARIO : ''}`), W - M, 15, { align: 'right' });
                doc.setDrawColor(...BORDE); doc.setLineWidth(0.3);
                doc.line(M, 20, W - M, 20);
            };
            const pie = () => {
                const n = doc.internal.getNumberOfPages();
                for (let i = 1; i <= n; i++) {
                    doc.setPage(i);
                    doc.setFontSize(7.5); doc.setTextColor(...CLARO); doc.setFont('helvetica', 'normal');
                    doc.text(txtPdf(`${R.nombre} · Uso interno`), M, H - 6);
                    doc.text(`Página ${i} de ${n}`, W - M, H - 6, { align: 'right' });
                }
            };

            membrete();
            let y = 28;
            doc.setFont('helvetica', 'bold'); doc.setFontSize(16); doc.setTextColor(16, 24, 40);
            doc.text(txtPdf(titulo), M, y);
            y += 5.5;
            doc.setFont('helvetica', 'normal'); doc.setFontSize(9); doc.setTextColor(...GRIS);
            doc.text(txtPdf(esDetalle ? `${R.nombre}${d.subtitulo ? ' · ' + d.subtitulo : ''}` : R.ruta.concat([R.nombre]).join(' › ')), M, y);
            y += 6;

            // Filtros
            if (filtrosTexto.length) {
                doc.setFontSize(8.5);
                let x = M;
                filtrosTexto.forEach(([k, v]) => {
                    const t1 = txtPdf(k + ': '), t2 = txtPdf(v);
                    doc.setFont('helvetica', 'normal'); doc.setTextColor(...CLARO);
                    const w1 = doc.getTextWidth(t1);
                    doc.setFont('helvetica', 'bold'); doc.setTextColor(...GRIS);
                    const w2 = doc.getTextWidth(t2);
                    if (x + w1 + w2 > W - M) { x = M; y += 4.5; }
                    doc.setFont('helvetica', 'normal'); doc.setTextColor(...CLARO); doc.text(t1, x, y);
                    doc.setFont('helvetica', 'bold'); doc.setTextColor(...GRIS); doc.text(t2, x + w1, y);
                    x += w1 + w2 + 7;
                });
                y += 6;
            }

            // KPIs en recuadros
            const kpis = d.kpis || [];
            if (kpis.length) {
                const porFila = Math.min(kpis.length, 5), gap = 4;
                const w = (W - 2 * M - gap * (porFila - 1)) / porFila, h = 19;
                kpis.forEach((k, i) => {
                    const col = i % porFila, fila = Math.floor(i / porFila);
                    const x = M + col * (w + gap), yy = y + fila * (h + gap);
                    doc.setDrawColor(...BORDE); doc.setFillColor(255, 255, 255); doc.setLineWidth(0.3);
                    doc.roundedRect(x, yy, w, h, 2, 2, 'FD');
                    doc.setFont('helvetica', 'normal'); doc.setFontSize(7.5); doc.setTextColor(...GRIS);
                    doc.text(txtPdf(k.titulo), x + 3.5, yy + 5);
                    const { v } = valorKpi(k);
                    let valor = $('<i>').html(v).text() + (k.total !== undefined ? ' / ' + k.total : '');
                    doc.setFont('helvetica', 'bold'); doc.setFontSize(12.5);
                    const colorKpi = valorKpi(k).clase;
                    doc.setTextColor(...(/\bneg\b/.test(colorKpi) ? [180, 35, 24] : (/\bpos\b/.test(colorKpi) ? [6, 118, 71] : [16, 24, 40])));
                    while (doc.getTextWidth(txtPdf(valor)) > w - 7 && doc.getFontSize() > 8) doc.setFontSize(doc.getFontSize() - 0.5);
                    doc.text(txtPdf(valor), x + 3.5, yy + 11.5);
                    doc.setFont('helvetica', 'normal'); doc.setFontSize(7); doc.setTextColor(...CLARO);
                    let sub = k.detalle || '';
                    const vk = varKpi(k);
                    if (d.comparacion && vk) sub = `${vk.pct >= 0 ? '+' : '-'}${nf1.format(Math.abs(vk.pct))} % vs. ${d.comparacion.etiqueta}`;
                    doc.text(doc.splitTextToSize(txtPdf(sub), w - 7)[0] || '', x + 3.5, yy + 16);
                });
                y += Math.ceil(kpis.length / porFila) * (h + gap) + 2;
            }

            // En resumen
            if (d.resumen && (d.resumen.items || []).length) {
                const lineas = d.resumen.items.map(it => doc.splitTextToSize(txtPdf('•  ' + sinMarcas(it.texto)), W - 2 * M - 8));
                const alto = 9 + lineas.reduce((a, l) => a + l.length * 4.1 + 1.5, 0);
                if (y + alto > H - 14) { doc.addPage(); membrete(); y = 28; }
                doc.setDrawColor(...BORDE); doc.setFillColor(255, 255, 255); doc.setLineWidth(0.3);
                doc.roundedRect(M, y, W - 2 * M, alto, 2, 2, 'FD');
                doc.setFillColor(...VIOLETA); doc.rect(M, y, 1.2, alto, 'F');
                doc.setFont('helvetica', 'bold'); doc.setFontSize(9.5); doc.setTextColor(16, 24, 40);
                doc.text('En resumen', M + 4, y + 5.5);
                let yy = y + 10.5;
                doc.setFont('helvetica', 'normal'); doc.setFontSize(8.5); doc.setTextColor(...GRIS);
                lineas.forEach(l => { doc.text(l, M + 4, yy); yy += l.length * 4.1 + 1.5; });
                y += alto + 5;
            }

            // Gráficos (los del informe o los del panel, como imagen)
            {
                const canvases = (esDetalle ? $('.det-cuerpo canvas') : $('#resultado canvas')).toArray();
                for (let i = 0; i < canvases.length; i += 2) {
                    const par = canvases.slice(i, i + 2);
                    const w = par.length === 2 ? (W - 2 * M - 6) / 2 : W - 2 * M;
                    const alturas = par.map(cv => Math.min(70, w * cv.height / cv.width));
                    const hMax = Math.max(...alturas) + 8;
                    if (y + hMax > H - 14) { doc.addPage(); membrete(); y = 28; }
                    par.forEach((cv, j) => {
                        const x = M + j * (w + 6);
                        const tit = $(cv).closest('.card-r').find('h3').first().text();
                        doc.setFont('helvetica', 'bold'); doc.setFontSize(9); doc.setTextColor(16, 24, 40);
                        doc.text(txtPdf(tit), x, y + 3);
                        const hImg = alturas[j], wImg = Math.min(w, hImg * cv.width / cv.height);
                        doc.addImage(cv.toDataURL('image/png', 1.0), 'PNG', x, y + 5, wImg, hImg);
                    });
                    y += hMax + 4;
                }
            }

            // Tablas
            (d.tablas || []).forEach(t => {
                const cols = t.columnas || [];
                if (!cols.length) return;
                if (y > H - 40) { doc.addPage(); membrete(); y = 28; }
                doc.setFont('helvetica', 'bold'); doc.setFontSize(10.5); doc.setTextColor(16, 24, 40);
                doc.text(txtPdf(t.titulo), M, y + 2);
                const filasDato = (t.filas || []).filter(f => !f._clase);
                const der = c => NUMERICOS.includes(c.tipo);
                const foot = cols.some(c => c.total) ? [cols.map((c, j) => c.total ? textoCelda(sumaCol(filasDato, c), c) : (j === 0 ? 'Total' : ''))] : undefined;
                doc.autoTable({
                    startY: y + 4,
                    margin: { left: M, right: M, top: 26, bottom: 12 },
                    head: [cols.map(c => txtPdf(c.titulo))],
                    body: (t.filas || []).map(f => cols.map(c => txtPdf(textoCelda(f[c.clave], c)))),
                    foot: foot ? foot.map(r => r.map(txtPdf)) : undefined,
                    showFoot: 'lastPage',
                    theme: 'plain',
                    styles: { font: 'helvetica', fontSize: cols.length > 12 ? 6.2 : (cols.length > 8 ? 7 : 8), cellPadding: { top: 1.6, bottom: 1.6, left: 2, right: 2 }, textColor: [16, 24, 40], lineColor: BORDE, overflow: 'linebreak' },
                    headStyles: { fillColor: [249, 250, 251], textColor: GRIS, fontStyle: 'bold', lineWidth: { bottom: 0.3 } },
                    footStyles: { fillColor: [249, 250, 251], fontStyle: 'bold', lineWidth: { top: 0.3 } },
                    bodyStyles: { lineWidth: { bottom: 0.1 } },
                    columnStyles: Object.fromEntries(cols.map((c, j) => [j, Object.assign(der(c) ? { halign: 'right', cellWidth: 'wrap' } : {}, c.destacar ? { fontStyle: 'bold' } : {}, c.tipo === 'codigo' ? { textColor: VIOLETA } : {})])),
                    didParseCell: data => {
                        const f = (t.filas || [])[data.row.index];
                        if (data.section === 'head') data.cell.styles.halign = der(cols[data.column.index]) ? 'right' : 'left';
                        if (data.section !== 'body' || !f) return;
                        if (f._clase) {
                            data.cell.styles.fontStyle = 'bold';
                            if (f._clase === 'seccion') { data.cell.styles.fillColor = [249, 250, 251]; data.cell.styles.textColor = CLARO; }
                            if (f._clase === 'total') data.cell.styles.fillColor = [247, 240, 247];
                        }
                        const c = cols[data.column.index];
                        const v = f[c.clave];
                        if (c.tipo === 'variacion' && !vacio(v)) {
                            const cl = claseVar(v, !!c.inverso !== !!f._var_inv);
                            if (cl !== 'neutro') data.cell.styles.textColor = cl === 'bien' ? [6, 118, 71] : [180, 35, 24];
                        } else if (c.tipo === 'moneda' && c.estilo === 'diferencia' && Math.abs(num(v)) >= 0.005) {
                            data.cell.styles.textColor = claseVar(num(v) > 0 ? 1 : -1, c.inverso) === 'bien' ? [6, 118, 71] : [180, 35, 24];
                        } else if (c.tipo === 'moneda' && num(v) < 0) {
                            data.cell.styles.textColor = [180, 35, 24];
                        }
                    },
                    didDrawPage: () => membrete(),
                });
                y = doc.lastAutoTable.finalY + 9;
            });

            pie();
            doc.save(nombreArchivo(esDetalle ? d.titulo : '', meta) + '.pdf');
        } catch (e) {
            console.error(e);
            Swal.fire({ icon: 'error', text: 'No se pudo armar el PDF: ' + e.message });
        } finally {
            btn.prop('disabled', false);
        }
    }

    // Estado inicial
    $('#estado-reporte').html('<span class="text-muted"><i class="fas fa-info-circle mr-1"></i>Elegí el período y tocá <strong>Generar</strong>.</span>');
})(jQuery);
