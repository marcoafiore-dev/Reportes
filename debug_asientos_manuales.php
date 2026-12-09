<?php
/**
 * debug_asientos_manuales.php
 * ------------------------------------------------------------------
 * Asientos SIN documento de respaldo en SAP (cargados manualmente),
 * con una clasificación PROPUESTA para validar con Maxi.
 * 100% SOLO LECTURA. Un paso por request vía AJAX (timeout FastCGI).
 *
 *   1. Plan de cuentas (para nombrar cuentas y clasificar)
 *   2. Por mes: cómo se reparten TODOS los asientos según su origen
 *      (OriginalJournal: factura, pago, cobro, asiento manual, etc.)
 *   3. Por mes: asientos MANUALES (OriginalJournal = ttJournalEntry),
 *      con sus líneas y una categoría propuesta
 *   4. Consolidado + descarga CSV (una fila por línea de asiento)
 *
 * Parámetros opcionales:
 *   ?desde=2026-07-31   default: 2026-07-31 (arranque de SAP)
 *   ?hasta=2026-10-31   default: hoy
 *
 * La categoría es una HEURÍSTICA por texto (memo, referencias, código
 * de transacción y, si no alcanza, nombres de cuenta). Es una propuesta
 * para revisar con Maxi, no una clasificación contable.
 * Usa sap_service_layer.php. Borrar del servidor después de usarlo.
 * ------------------------------------------------------------------
 */
error_reporting(E_ALL);
ini_set('display_errors', 1);
@set_time_limit(110);

require_once __DIR__ . '/sap_service_layer.php';

const PREFER_PAGINA = ['Prefer: odata.maxpagesize=100'];

$desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['desde'] ?? '') ? $_GET['desde'] : '2026-07-31';
$hasta = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['hasta'] ?? '') ? $_GET['hasta'] : date('Y-m-d');

$cacheCuentas = sys_get_temp_dir() . '/debug_asientos_cuentas_' . md5(SAP_SL_COMPANYDB) . '.json';

// Categorías propuestas: el orden importa (gana la primera que matchea)
$categorias = [
    'Saldos iniciales / apertura'           => '/SALDOS? INICIAL|APERTURA/i',
    'Sueldos y cargas sociales'             => '/SUELDO|JORNAL|REMUNERA|CARGAS SOC|APORTE|CONTRIBUC|F\.?\s?931|SINDICA|\bSAC\b|AGUINALDO|VACACION|LIQUIDACI[OÓ]N FINAL|INDEMNIZ|\bART\b|OBRA SOCIAL/i',
    'Amortizaciones'                        => '/AMORTIZ|DEPRECIA/i',
    'Previsiones / provisiones / devengamientos' => '/PREVISI|PROVISI|DEVENG/i',
    'Impuestos'                             => '/IIBB|INGRESOS BRUTOS|GANANCIAS|PERCEPC|RETENC|IMPUESTO|SICORE|SIRCREB|\bIVA\b|TASA MUNIC/i',
    'Gastos y comisiones bancarias'         => '/BANCARI|COMISI[OÓ]N|MANT\.? DE CUENTA|LEY 25\.?413|DEB.{0,4}CRED/i',
    'Caja / fondos fijos / rendiciones'     => '/CAJA|FONDO FIJO|RENDICI|ARQUEO/i',
    'Ajustes / reclasificaciones'           => '/AJUSTE|RECLASIF|CORRECC|REVERS|ANULA|DIF(ERENCIA)?\.? DE CAMBIO|REDONDEO|REGULARIZ/i',
];

// Nombres legibles de OriginalJournal
$origenes = [
    'ttJournalEntry'          => 'Asiento manual (sin documento)',
    'ttPurchaseInvoice'       => 'Factura de proveedor',
    'ttPurchaseCreditNote'    => 'NC de proveedor',
    'ttPurchaseDownPayment'   => 'Anticipo de proveedor',
    'ttPurchaseDeliveryNote'  => 'Entrada de mercancía',
    'ttVendorPayment'         => 'Pago efectuado',
    'ttARInvoice'             => 'Factura de cliente',
    'ttARCreditNote'          => 'NC de cliente',
    'ttDownPayment'           => 'Anticipo de cliente',
    'ttReceipt'               => 'Cobro',
    'ttDeposit'               => 'Depósito',
    'ttGoodsIssue'            => 'Salida de mercancía',
    'ttGoodsReceipt'          => 'Entrada de mercancía (inv.)',
    'ttRecurringPostings'     => 'Contabilización periódica',
    'ttExchangeRateDifferences' => 'Diferencias de cambio',
];

/* ---------------------------- Helpers SAP ---------------------------- */

function slGet(string $path, array $params = []): array {
    $qs = [];
    foreach ($params as $k => $v) $qs[] = $k . '=' . rawurlencode((string)$v);
    try {
        $r = sapRequestIntegraciones('GET', '/' . ltrim($path, '/') . ($qs ? '?' . implode('&', $qs) : ''), null, PREFER_PAGINA);
    } catch (Throwable $t) {
        return ['ok' => false, 'value' => [], 'error' => $t->getMessage()];
    }
    if ($r['http_code'] !== 200) {
        return ['ok' => false, 'value' => [], 'error' => $r['body']['error']['message']['value'] ?? ('HTTP ' . $r['http_code'] . ' ' . substr((string)$r['raw'], 0, 300))];
    }
    return ['ok' => true, 'value' => $r['body']['value'] ?? [], 'error' => ''];
}

/** Paginado: sigue mientras SAP devuelva filas (nunca comparar contra $top). */
function slGetAll(string $path, array $params, int $maxPaginas = 60): array {
    $todos = [];
    $skip  = 0;
    for ($i = 0; $i < $maxPaginas; $i++) {
        $r = slGet($path, $params + ['$skip' => $skip]);
        if (!$r['ok']) return ['ok' => false, 'value' => $todos, 'error' => $r['error'], 'cortado' => false];
        if (count($r['value']) === 0) return ['ok' => true, 'value' => $todos, 'error' => '', 'cortado' => false];
        $todos = array_merge($todos, $r['value']);
        $skip += count($r['value']);
    }
    return ['ok' => true, 'value' => $todos, 'error' => '', 'cortado' => true];
}

function q(string $v): string { return "'" . str_replace("'", "''", $v) . "'"; }

/* ----------------------------- Render helpers ----------------------------- */

function h($v): string {
    if (is_array($v)) $v = json_encode($v, JSON_UNESCAPED_UNICODE);
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function money($n): string { return number_format((float)$n, 2, ',', '.'); }

function tabla(array $filas, string $vacio = 'Sin resultados', array $numericas = []): string {
    if (!$filas) return "<p class='vacio'>" . h($vacio) . "</p>";
    $cols = [];
    foreach ($filas as $f) foreach (array_keys($f) as $k) $cols[$k] = true;
    $cols = array_keys($cols);
    $html = '<table><thead><tr>';
    foreach ($cols as $c) $html .= '<th>' . h($c) . '</th>';
    $html .= '</tr></thead><tbody>';
    foreach ($filas as $f) {
        $html .= '<tr>';
        foreach ($cols as $c) {
            $v = $f[$c] ?? '';
            $html .= in_array($c, $numericas, true) ? '<td class="num">' . h(money($v)) . '</td>' : '<td>' . h($v) . '</td>';
        }
        $html .= '</tr>';
    }
    return $html . '</tbody></table>';
}

function error_box(string $titulo, string $msg): string {
    return "<div class='err'><b>" . h($titulo) . ":</b> " . h($msg) . "</div>";
}

/** Rango [inicio, fin] de un mes 'AAAA-MM', recortado a desde/hasta */
function rangoMes(string $mes, string $desde, string $hasta): array {
    $ini = max("$mes-01", $desde);
    $fin = min(date('Y-m-t', strtotime("$mes-01")), $hasta);
    return [$ini, $fin];
}

function clasificar(string $textoCabecera, string $textoCuentas, array $categorias): string {
    foreach ($categorias as $cat => $re) if (preg_match($re, $textoCabecera)) return $cat;
    foreach ($categorias as $cat => $re) if (preg_match($re, $textoCuentas)) return $cat . ' (por cuenta)';
    return 'Sin clasificar';
}

/* ======================================================================
   MODO AJAX
====================================================================== */
if (isset($_GET['paso'])) {
    header('Content-Type: application/json; charset=utf-8');
    $paso = $_GET['paso'];
    $mes  = preg_match('/^\d{4}-\d{2}$/', $_GET['mes'] ?? '') ? $_GET['mes'] : '';
    $html = '';
    $filasCsv = [];

    switch ($paso) {

        /* 1. Plan de cuentas -> cache en archivo temporal */
        case 'cuentas':
            $r = slGetAll('ChartOfAccounts', ['$select' => 'Code,Name,AccountType,ActiveAccount'], 40);
            if (!$r['ok']) { $html = error_box('ChartOfAccounts', $r['error']); break; }
            $mapa = [];
            foreach ($r['value'] as $c) $mapa[$c['Code']] = $c['Name'] ?? '';
            @file_put_contents($cacheCuentas, json_encode($mapa, JSON_UNESCAPED_UNICODE));
            $porTipo = [];
            foreach ($r['value'] as $c) $porTipo[$c['AccountType'] ?? '?'] = ($porTipo[$c['AccountType'] ?? '?'] ?? 0) + 1;
            $html = '<p>' . count($mapa) . ' cuentas cargadas.</p>'
                  . tabla(array_map(fn($k, $v) => ['Tipo de cuenta' => $k, 'Cantidad' => $v], array_keys($porTipo), $porTipo));
            break;

        /* 2. Reparto de TODOS los asientos del mes según su origen */
        case 'origenes':
            if (!$mes) { $html = error_box('Parámetro', 'Mes inválido'); break; }
            [$ini, $fin] = rangoMes($mes, $desde, $hasta);
            $r = slGetAll('JournalEntries', [
                '$select' => 'JdtNum,OriginalJournal',
                '$filter' => 'ReferenceDate ge ' . q($ini) . ' and ReferenceDate le ' . q($fin),
            ]);
            if (!$r['ok']) $html .= error_box('JournalEntries', $r['error']);
            $conteo = [];
            foreach ($r['value'] as $a) {
                $o = (string)($a['OriginalJournal'] ?? '?');
                $conteo[$o] = ($conteo[$o] ?? 0) + 1;
            }
            arsort($conteo);
            $total = array_sum($conteo);
            $html .= "<p><b>$total</b> asientos entre $ini y $fin" . ($r['cortado'] ? ' (cortado: hay más)' : '') . '.</p>';
            $html .= tabla(array_map(fn($k, $v) => [
                'OriginalJournal' => $k,
                'Origen'          => $GLOBALS['origenes'][$k] ?? '—',
                'Asientos'        => $v,
                '%'               => $total ? round($v * 100 / $total, 1) . '%' : '',
            ], array_keys($conteo), $conteo));
            break;

        /* 3. Asientos MANUALES del mes con líneas y categoría propuesta */
        case 'manuales':
            if (!$mes) { $html = error_box('Parámetro', 'Mes inválido'); break; }
            [$ini, $fin] = rangoMes($mes, $desde, $hasta);
            $cuentas = is_file($cacheCuentas) ? (json_decode(file_get_contents($cacheCuentas), true) ?: []) : [];

            $filtro = "OriginalJournal eq 'ttJournalEntry' and ReferenceDate ge " . q($ini) . ' and ReferenceDate le ' . q($fin);
            $selectCompleto = 'JdtNum,ReferenceDate,Memo,Reference,Reference2,Reference3,TransactionCode,AutoStorno,StornoDate,JournalEntryLines';
            $selectMinimo   = 'JdtNum,ReferenceDate,Memo,Reference,Reference2,TransactionCode,JournalEntryLines';

            $r = slGetAll('JournalEntries', ['$select' => $selectCompleto, '$filter' => $filtro, '$orderby' => 'JdtNum'], 30);
            if (!$r['ok'] && stripos($r['error'], 'invalid') !== false) {
                $r = slGetAll('JournalEntries', ['$select' => $selectMinimo, '$filter' => $filtro, '$orderby' => 'JdtNum'], 30);
            }
            if (!$r['ok']) { $html .= error_box('JournalEntries (manuales)', $r['error']); if (!$r['value']) break; }

            $detalle = [];
            $resumen = [];
            foreach ($r['value'] as $a) {
                $lineas = $a['JournalEntryLines'] ?? [];
                $textoCab = implode(' ', array_filter([
                    $a['Memo'] ?? '', $a['Reference'] ?? '', $a['Reference2'] ?? '', $a['Reference3'] ?? '', $a['TransactionCode'] ?? '',
                ]));
                $textoCtas = implode(' ', array_map(fn($l) => ($cuentas[$l['AccountCode'] ?? ''] ?? '') . ' ' . ($l['LineMemo'] ?? ''), $lineas));
                $cat = clasificar($textoCab, $textoCtas, $categorias);

                $debe = array_sum(array_map(fn($l) => (float)($l['Debit'] ?? 0), $lineas));
                $resumen[$cat]['Asientos'] = ($resumen[$cat]['Asientos'] ?? 0) + 1;
                $resumen[$cat]['Total Debe'] = ($resumen[$cat]['Total Debe'] ?? 0) + $debe;

                $ctasTxt = [];
                foreach ($lineas as $l) {
                    $cod = $l['AccountCode'] ?? '';
                    $nom = $cuentas[$cod] ?? '';
                    $ctasTxt[] = trim("$cod $nom") . ((float)($l['Debit'] ?? 0) ? ' D ' . money($l['Debit']) : ' H ' . money($l['Credit'] ?? 0));
                    $filasCsv[] = [
                        $a['JdtNum'] ?? '', substr((string)($a['ReferenceDate'] ?? ''), 0, 10), $a['TransactionCode'] ?? '',
                        $a['Memo'] ?? '', $a['Reference'] ?? '', $a['Reference2'] ?? '', $cat,
                        $cod, $nom, $l['ShortName'] ?? '', (float)($l['Debit'] ?? 0), (float)($l['Credit'] ?? 0),
                        $l['CostingCode'] ?? '', $l['CostingCode2'] ?? '', $l['LineMemo'] ?? '',
                    ];
                }
                $detalle[] = [
                    'JdtNum'       => $a['JdtNum'] ?? '',
                    'Fecha'        => substr((string)($a['ReferenceDate'] ?? ''), 0, 10),
                    'Cód. trans.'  => $a['TransactionCode'] ?? '',
                    'Memo'         => $a['Memo'] ?? '',
                    'Ref1 / Ref2'  => trim(($a['Reference'] ?? '') . ' / ' . ($a['Reference2'] ?? ''), ' /'),
                    'Categoría propuesta' => $cat,
                    'Total'        => $debe,
                    'Cuentas'      => implode(' | ', $ctasTxt),
                    'Reversión'    => (($a['AutoStorno'] ?? '') === 'tYES') ? 'Sí ' . substr((string)($a['StornoDate'] ?? ''), 0, 10) : '',
                ];
            }

            uasort($resumen, fn($x, $y) => $y['Total Debe'] <=> $x['Total Debe']);
            $html .= '<p><b>' . count($detalle) . '</b> asientos manuales entre ' . h($ini) . ' y ' . h($fin) . ($r['cortado'] ?? false ? ' (cortado: hay más)' : '') . '.</p>';
            if (!$cuentas) $html .= "<p class='aviso'>No se cargó el plan de cuentas: la clasificación por nombre de cuenta no funciona.</p>";
            $html .= '<h4>Por categoría propuesta</h4>'
                   . tabla(array_map(fn($k, $v) => ['Categoría' => $k] + $v, array_keys($resumen), $resumen), 'Sin asientos manuales', ['Total Debe']);
            $html .= '<details><summary>Ver detalle (' . count($detalle) . ')</summary>' . tabla($detalle, '', ['Total']) . '</details>';
            break;

        default:
            $html = error_box('Parámetro', 'Paso inválido');
    }

    echo json_encode(['html' => $html, 'csv' => $filasCsv], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ======================================================================
   MODO PÁGINA
====================================================================== */
$meses = [];
for ($m = strtotime(substr($desde, 0, 7) . '-01'); $m <= strtotime($hasta); $m = strtotime('+1 month', $m)) {
    $meses[] = date('Y-m', $m);
}
$pasos = [['paso' => 'cuentas', 'titulo' => '1. Plan de cuentas']];
foreach ($meses as $m) $pasos[] = ['paso' => 'origenes', 'mes' => $m, 'titulo' => "2. Origen de todos los asientos — $m"];
foreach ($meses as $m) $pasos[] = ['paso' => 'manuales', 'mes' => $m, 'titulo' => "3. Asientos manuales (sin documento) — $m"];
?><!doctype html>
<html lang="es" translate="no"><head><meta charset="utf-8">
<meta name="google" content="notranslate">
<title>Debug asientos manuales</title>
<style>
 body{font-family:Segoe UI,Arial,sans-serif;font-size:13px;margin:20px;color:#222}
 h1{font-size:20px} h3{font-size:15px;margin-top:24px;border-bottom:2px solid #0d6efd;padding-bottom:4px}
 h4{font-size:13px;margin:10px 0 4px}
 table{border-collapse:collapse;margin:6px 0 14px;width:100%}
 th,td{border:1px solid #ccc;padding:4px 6px;text-align:left;vertical-align:top}
 th{background:#f1f3f5} tr:nth-child(even) td{background:#fafafa} td.num{text-align:right;white-space:nowrap}
 details summary{cursor:pointer;color:#0d6efd;margin:6px 0}
 .vacio{color:#888;font-style:italic} .err{background:#fde2e2;border:1px solid #f5a3a3;padding:6px;margin:6px 0}
 .aviso{background:#fff3cd;border:1px solid #ffe08a;padding:6px;margin:6px 0}
 .ok{background:#e3f6e8;border:1px solid #9bd3ab;padding:6px;margin:6px 0} code{background:#eee;padding:1px 4px}
 .cargando{color:#0d6efd} button{padding:6px 12px;font-size:13px;cursor:pointer}
</style></head><body class="notranslate">
<h1>Asientos sin documento de respaldo</h1>
<p>Base activa: <code><?= h(SAP_SL_COMPANYDB) ?></code> — Desde <code><?= h($desde) ?></code> hasta <code><?= h($hasta) ?></code></p>
<p class="aviso">La categoría es una <b>propuesta automática</b> por texto (memo, referencias, código de transacción y nombres de cuenta) para validar con Maxi.</p>
<div id="estado" class="cargando">Iniciando…</div>
<div id="consolidado"></div>
<div id="salida"></div>

<script>
const PASOS = <?= json_encode($pasos, JSON_UNESCAPED_UNICODE) ?>;
const BASE  = <?= json_encode(strtok($_SERVER['REQUEST_URI'], '?')) ?>;
const QS    = <?= json_encode(http_build_query(['desde' => $desde, 'hasta' => $hasta])) ?>;
const CSV_COLS = ['JdtNum','Fecha','Cod. transaccion','Memo','Ref1','Ref2','Categoria propuesta','Cuenta','Nombre cuenta','ShortName (cuenta/socio)','Debe','Haber','UN','Ciudad','Memo linea','Categoria validada (Maxi)'];
const csv = [];

function esc(v) { return String(v ?? '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c])); }
function fmt(n) { return Number(n).toLocaleString('es-AR', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }

function descargarCsv() {
  const celda = v => typeof v === 'number' ? String(v).replace('.', ',') : '"' + String(v ?? '').replace(/"/g, '""') + '"';
  const lineas = [CSV_COLS.map(celda).join(';')].concat(csv.map(f => f.concat(['']).map(celda).join(';')));
  const blob = new Blob(['\ufeff' + lineas.join('\r\n')], { type: 'text/csv;charset=utf-8' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = 'asientos_manuales_<?= h(SAP_SL_COMPANYDB) ?>_<?= h($desde) ?>_<?= h($hasta) ?>.csv';
  a.click();
}

function renderConsolidado() {
  const porAsiento = {};
  csv.forEach(f => { const k = f[0]; if (!porAsiento[k]) porAsiento[k] = { cat: f[6], debe: 0 }; porAsiento[k].debe += Number(f[10]) || 0; });
  const res = {};
  Object.values(porAsiento).forEach(a => { res[a.cat] = res[a.cat] || { n: 0, debe: 0 }; res[a.cat].n++; res[a.cat].debe += a.debe; });
  const filas = Object.entries(res).sort((a, b) => b[1].debe - a[1].debe)
    .map(([c, v]) => `<tr><td>${esc(c)}</td><td>${v.n}</td><td class="num">${fmt(v.debe)}</td></tr>`).join('');
  document.getElementById('consolidado').innerHTML =
    `<h3>Consolidado del período — ${Object.keys(porAsiento).length} asientos manuales</h3>
     <table><thead><tr><th>Categoría propuesta</th><th>Asientos</th><th>Total Debe</th></tr></thead><tbody>${filas || '<tr><td colspan="3">Sin asientos manuales</td></tr>'}</tbody></table>
     <button onclick="descargarCsv()">⬇ Descargar CSV para validar con Maxi (${csv.length} líneas)</button>`;
}

(async function () {
  const salida = document.getElementById('salida');
  const estado = document.getElementById('estado');

  for (let i = 0; i < PASOS.length; i++) {
    const p = PASOS[i];
    estado.textContent = `Consultando ${i + 1}/${PASOS.length}: ${p.titulo}…`;

    const bloque = document.createElement('div');
    bloque.innerHTML = `<h3></h3><div class="cuerpo cargando">Consultando…</div>`;
    bloque.querySelector('h3').textContent = p.titulo;
    salida.appendChild(bloque);
    const cuerpo = bloque.querySelector('.cuerpo');

    const url = `${BASE}?${QS}&paso=${encodeURIComponent(p.paso)}` + (p.mes ? `&mes=${encodeURIComponent(p.mes)}` : '');
    try {
      const resp = await fetch(url);
      const texto = await resp.text();
      let data;
      try { data = JSON.parse(texto); }
      catch (e) { throw new Error(`HTTP ${resp.status} — ${resp.status === 500 ? 'timeout o error fatal en el servidor' : texto.slice(0, 200)}`); }
      cuerpo.classList.remove('cargando');
      cuerpo.innerHTML = data.html;
      if (Array.isArray(data.csv) && data.csv.length) { csv.push(...data.csv); renderConsolidado(); }
    } catch (e) {
      cuerpo.classList.remove('cargando');
      cuerpo.innerHTML = `<div class="err"><b>Falló:</b> ${e.message}</div>`;
    }
  }
  renderConsolidado();
  estado.className = 'ok';
  estado.textContent = 'Fin del rastreo.';
})();
</script>
</body></html>
