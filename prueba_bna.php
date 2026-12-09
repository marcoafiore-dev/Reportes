<?php
/* ==============================================================
   prueba_bna.php — PRUEBA (solo admin): ¿el servidor puede leer la
   cotización del dólar del Banco Nación?
   El BNA no tiene una API pública: se lee la misma tabla que se ve en
   www.bna.com.ar/Personas (Cotización Billetes y Cotización Divisas),
   y el histórico por fecha (para el último día hábil de cada mes).
   También muestra el tipo de cambio que el add-on carga en SAP, para
   comparar. Solo lee; no guarda nada. 👉 Borrar cuando terminemos la prueba.
============================================================== */
require_once __DIR__ . '/funciones.php';
requerirAdmin();
session_write_close();
@set_time_limit(60);

function bnaGet(string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36',
        CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml', 'Accept-Language: es-AR,es;q=0.9'],
    ]);
    $html = curl_exec($ch);
    $err = $html === false ? curl_error($ch) : '';
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['http' => $http, 'html' => (string)$html, 'error' => $err];
}

/** Filas "moneda | compra | venta" de cada tabla de la página, agrupadas por el id del bloque que la contiene. */
function bnaTablas(string $html): array {
    $res = [];
    if (trim($html) === '') return $res;
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xp = new DOMXPath($doc);
    foreach ($xp->query('//table') as $i => $t) {
        $bloque = '';
        for ($n = $t->parentNode; $n && $n instanceof DOMElement; $n = $n->parentNode) {
            if ($n->getAttribute('id') !== '') { $bloque = $n->getAttribute('id'); break; }
        }
        $filas = [];
        foreach ($xp->query('.//tr', $t) as $tr) {
            $celdas = [];
            foreach ($xp->query('./th|./td', $tr) as $td) $celdas[] = trim(preg_replace('/\s+/', ' ', $td->textContent));
            if (array_filter($celdas, fn($c) => $c !== '')) $filas[] = $celdas;
        }
        if ($filas) $res[] = ['bloque' => $bloque ?: 'tabla ' . ($i + 1), 'filas' => $filas];
    }
    return $res;
}

/** Número argentino "1.630,00" → 1630.0 */
function bnaNum(string $t): ?float {
    $t = preg_replace('/[^\d,.\-]/', '', $t);
    if ($t === '') return null;
    if (strpos($t, ',') !== false) $t = str_replace(['.', ','], ['', '.'], $t);
    return is_numeric($t) ? (float)$t : null;
}

$fecha = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['fecha'] ?? '')) ? $_GET['fecha'] : date('Y-m-d', strtotime('last day of previous month'));
// Último día hábil del mes de esa fecha (sin feriados: solo saca sábado y domingo).
$ultimo = new DateTime(date('Y-m-t', strtotime($fecha)));
while ((int)$ultimo->format('N') >= 6) $ultimo->modify('-1 day');

$hoy = bnaGet('https://www.bna.com.ar/Personas');
$histUrl = 'https://www.bna.com.ar/Cotizador/HistoricoPrincipales?id=billetes&fecha=' . rawurlencode($ultimo->format('d/m/Y')) . '&filtroEuro=0&filtroDolar=1';
$hist = bnaGet($histUrl);
$histDiv = bnaGet(str_replace('id=billetes', 'id=divisas', $histUrl));

header('Content-Type: text/html; charset=utf-8');
?><!doctype html><html lang="es"><head><meta charset="utf-8"><title>Prueba cotización BNA</title>
<style>
body{font:13px/1.45 Inter,Arial,sans-serif;color:#101828;margin:24px;background:#f8f9fb}
h2{margin:0 0 6px} h3{margin:22px 0 6px;font-size:15px}
table{border-collapse:collapse;background:#fff;border:1px solid #e4e7ec;margin:6px 0 10px} td,th{padding:4px 10px;border-bottom:1px solid #f0f1f3;text-align:left}
.ok{color:#067647;font-weight:600} .err{color:#b42318;font-weight:600} .dolar td{background:#ecfdf3;font-weight:600}
pre{background:#fff;border:1px solid #e4e7ec;padding:8px;max-height:220px;overflow:auto;white-space:pre-wrap}
</style></head><body>
<h2>Prueba: cotización del dólar del Banco Nación</h2>
<p>El BNA no tiene una API pública: se lee la tabla de su página. Esto prueba si el servidor llega a la página y si se puede leer el valor.</p>
<?php
$mostrar = function (string $titulo, array $r, string $url) {
    echo '<h3>' . e($titulo) . '</h3><p><small>' . e($url) . '</small><br>';
    if ($r['error'] !== '' || $r['http'] !== 200) {
        echo '<span class="err">No se pudo leer: HTTP ' . (int)$r['http'] . ' ' . e($r['error']) . '</span></p>';
        return;
    }
    $tablas = bnaTablas($r['html']);
    echo '<span class="ok">Página leída (' . number_format(strlen($r['html'])) . ' bytes) · ' . count($tablas) . ' tabla(s)</span></p>';
    foreach ($tablas as $t) {
        echo '<b>' . e($t['bloque']) . '</b><table>';
        foreach (array_slice($t['filas'], 0, 12) as $f) {
            $esDolar = stripos(implode(' ', $f), 'lar') !== false && preg_match('/d[oó]lar/i', implode(' ', $f));
            echo '<tr' . ($esDolar ? ' class="dolar"' : '') . '>' . implode('', array_map(fn($c) => '<td>' . e($c) . '</td>', $f)) . '</tr>';
        }
        echo '</table>';
    }
    if (!$tablas) echo '<pre>' . e(mb_substr(strip_tags($r['html']), 0, 1500)) . '</pre>';
};
$mostrar('1. Cotización de hoy (página Personas)', $hoy, 'https://www.bna.com.ar/Personas');
$mostrar('2. Histórico billetes · último día hábil de ' . $ultimo->format('m/Y') . ' (' . $ultimo->format('d/m/Y') . ')', $hist, $histUrl);
$mostrar('3. Histórico divisas · mismo día', $histDiv, str_replace('id=billetes', 'id=divisas', $histUrl));

// ---- 4. Lo que tiene SAP (el add-on carga el tipo de cambio diario) ----
echo '<h3>4. Tipo de cambio del dólar cargado en SAP (por el add-on)</h3>';
try {
    $monedas = sapGetTodo('/Currencies?$select=' . rawurlencode('Code,Name'));
    $usd = null;
    foreach ($monedas as $m) {
        if (preg_match('/^(USD|U\$S|US\$|DOL)/i', (string)$m['Code']) || preg_match('/d[oó]lar|usd/i', (string)($m['Name'] ?? ''))) { $usd = (string)$m['Code']; break; }
    }
    echo '<p>Monedas en SAP: ' . e(implode(' · ', array_map(fn($m) => $m['Code'] . ' (' . ($m['Name'] ?? '') . ')', $monedas))) . '</p>';
    if (!$usd) throw new RuntimeException('No se encontró el dólar entre las monedas de SAP.');
    echo '<table><tr><th>Fecha</th><th>Tipo de cambio en SAP (' . e($usd) . ')</th></tr>';
    $dias = [];
    for ($d = (clone $ultimo)->modify('-4 days'); $d <= new DateTime(date('Y-m-t', strtotime($fecha))); $d->modify('+1 day')) $dias[] = clone $d;
    $dias[] = new DateTime('today');
    foreach ($dias as $d) {
        $r = sapRequestIntegraciones('POST', '/SBOBobService_GetCurrencyRate', ['Currency' => $usd, 'Date' => $d->format('Ymd')]);
        $v = $r['http_code'] === 200 ? (is_array($r['body']) ? ($r['body']['value'] ?? json_encode($r['body'])) : $r['raw']) : 'sin valor (' . sapErrorDe($r) . ')';
        $marca = $d->format('Y-m-d') === $ultimo->format('Y-m-d') ? ' class="dolar"' : '';
        echo '<tr' . $marca . '><td>' . e($d->format('d/m/Y')) . ($marca ? ' (último día hábil)' : '') . ($d->format('Y-m-d') === date('Y-m-d') ? ' (hoy)' : '') . '</td><td>' . e(is_numeric($v) ? number_format((float)$v, 4, ',', '.') : (string)$v) . '</td></tr>';
    }
    echo '</table><p>Si el valor del último día hábil coincide con el BNA (billete o divisa, venta), lo podemos tomar directo de SAP.</p>';
} catch (Throwable $ex) {
    echo '<p class="err">' . e($ex->getMessage()) . '</p>';
}
?>
<p>Otro mes: <form style="display:inline"><input type="date" name="fecha" value="<?= e($fecha) ?>"> <button>Probar</button></form>
(se toma el último día hábil de ese mes; los feriados no se descuentan todavía).</p>
</body></html>