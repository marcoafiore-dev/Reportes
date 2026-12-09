<?php
/* ==============================================================
   distribuidora_ajax.php — Distribuidora: entregas y facturación.

   Pedido (ticket #6444): "todo lo enviado a entrega y facturación sobre
   el negocio Distribuidora (PyG)". Usuario: Vanesa Sánchez.

     Enviado a entrega     = entregas de clientes (ODLN/DLN1) del período
     Enviado a facturación = facturas de clientes (OINV/INV1) del período
     Pendiente de facturar = cantidad abierta de las entregas (DLN1.OpenQty):
                             lo entregado que todavía no pasó a una factura
   Importes en pesos sin IVA, con el descuento del documento. No se cuentan
   documentos cancelados ni facturas "No libro".

   Qué es "Distribuidora" (filtro "Distribuidora según"; a validar con
   Administración / Rodrigo, por eso se puede elegir y el informe muestra
   cuántos documentos encuentra cada criterio):
     unidad    → campo Unidad de Negocio del documento (U_PG_UnidadNegocio) = Distribuidora
     area      → campo Área del documento (U_PG_Area) = Distribuidora
     articulos → artículos cuyo código empieza con 8 o 9

   Pasos: campos · entregas · facturas · fac_ext · pendientes · distribuidora
   detalle: clic en un artículo / cliente → sus entregas y facturas.
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = ajaxReporteInicio('ventas_distribuidora');

$bloque   = (string)($_POST['bloque'] ?? '');
$ver      = (string)($_POST['ver'] ?? 'articulos');
$criterio = (string)($_POST['criterio'] ?? 'unidad');
$clave    = (string)($_POST['clave'] ?? '');
$tabla    = (string)($_POST['tabla'] ?? '');
if (!in_array($bloque, ['campos', 'entregas', 'facturas', 'fac_ext', 'pendientes', 'distribuidora', 'detalle'], true)
    || !in_array($ver, ['articulos', 'clientes'], true) || !in_array($criterio, ['unidad', 'area', 'articulos'], true)
    || ($bloque === 'detalle' && !preg_match('/^[\p{L}\p{N}_.\-() ]{1,60}$/u', $clave))) {
    responderJson(['ok' => false, 'error' => 'Parámetros inválidos.'], 422);
}
try {
    [$desde, $hasta] = validarRango($_POST['desde'] ?? '', $_POST['hasta'] ?? '');
} catch (InvalidArgumentException $ex) {
    responderJson(['ok' => false, 'error' => $ex->getMessage()], 422);
}
$forzar = ($_POST['forzar'] ?? '0') === '1';
$final = in_array($bloque, ['distribuidora', 'detalle'], true);
$params = ['desde' => $desde, 'hasta' => $hasta, 'bloque' => $bloque] + ($final ? ['ver' => $ver, 'criterio' => $criterio] : []);
if ($bloque === 'detalle') { $params['clave'] = $clave; $params['tabla'] = $tabla; }

const DIS_UDF = ['unidad' => 'U_PG_UnidadNegocio', 'area' => 'U_PG_Area'];
const DIS_TTL_ABIERTAS = 15 * 60;

/**
 * Líneas de entregas ('ent') o facturas ('fac') del período, de todos los
 * negocios (el filtro de Distribuidora se aplica después, para poder
 * comparar criterios). Trae los campos de usuario si existen; si SAP no
 * los tiene, sigue sin ellos y lo marca en '_sin_udf'.
 */
function disLineas(string $tipo, string $desde, string $hasta): array {
    [$cab, $lin] = $tipo === 'ent' ? ['ODLN', 'DLN1'] : ['OINV', 'INV1'];
    return cacheRango("dis_lin_$tipo", $desde, $hasta, function () use ($tipo, $cab, $lin, $desde, $hasta) {
        $base = 'select T0.DocEntry as docentry, T0.DocNum as numero, T0.DocDate as fecha, T0.CardCode as cliente, T0.CardName as nombre, T0.DiscPrcnt as descuento, '
            . 'T1.LineNum as linea, T1.ItemCode as articulo, T1.Dscription as descripcion, T1.Quantity as cantidad, T1.OpenQty as pendiente, T1.LineTotal as importe, '
            . ($tipo === 'fac' ? 'T1.BaseType as base_tipo, T1.BaseEntry as base_doc, ' : '') . 'T1.LineStatus as estado';
        $resto = " from $cab T0 inner join $lin T1 on T0.DocEntry = T1.DocEntry where T0.DocDate >= :desde and T0.DocDate <= :hasta and T0.CANCELED = 'N'";
        $fechas = ['desde' => sapFecha($desde), 'hasta' => sapFecha($hasta)];
        $T = strtoupper($tipo);
        try {
            return sapConsulta("RPT_DIS_$T", "Reportes - Distribuidora: líneas ($cab)", $base . ', T0.U_PG_UnidadNegocio as un, T0.U_PG_Area as area' . $resto, $fechas);
        } catch (Throwable $ex) {
            $filas = sapConsulta("RPT_DIS_{$T}2", "Reportes - Distribuidora: líneas sin campos de usuario ($cab)", $base . $resto, $fechas);
            return ['_sin_udf' => mb_substr($ex->getMessage(), 0, 300)] + $filas;
        }
    });
}

/** Líneas de entregas abiertas (pendientes de facturar), de cualquier fecha. Se actualizan cada 15 minutos. */
function disAbiertas(): array {
    return cacheMaestro('dis_abiertas|' . date('Y-m-d'), DIS_TTL_ABIERTAS, function () {
        $base = 'select T0.DocEntry as docentry, T0.DocNum as numero, T0.DocDate as fecha, T0.CardCode as cliente, T0.CardName as nombre, T0.DiscPrcnt as descuento, '
            . 'T1.LineNum as linea, T1.ItemCode as articulo, T1.Dscription as descripcion, T1.Quantity as cantidad, T1.OpenQty as pendiente, T1.LineTotal as importe';
        $resto = " from ODLN T0 inner join DLN1 T1 on T0.DocEntry = T1.DocEntry where T0.DocStatus = 'O' and T0.CANCELED = 'N' and T1.LineStatus = 'O'";
        try {
            return sapConsulta('RPT_DIS_ABIERTAS', 'Reportes - Distribuidora: entregas abiertas', $base . ', T0.U_PG_UnidadNegocio as un, T0.U_PG_Area as area' . $resto);
        } catch (Throwable $ex) {
            return ['_sin_udf' => mb_substr($ex->getMessage(), 0, 300)] + sapConsulta('RPT_DIS_ABIERTAS2', 'Reportes - Distribuidora: entregas abiertas (sin campos de usuario)', $base . $resto);
        }
    });
}

/** ¿La línea es de la Distribuidora según el criterio elegido? */
function disEs(array $l, string $criterio): bool {
    if ($criterio === 'articulos') return (bool)preg_match('/^[89]/', trim((string)($l['articulo'] ?? '')));
    $v = (string)($l[$criterio === 'unidad' ? 'un' : 'area'] ?? '');
    if ($v === '') return false;
    if (stripos($v, 'distribu') !== false) return true;
    // El valor guardado puede ser un código: se compara también con su descripción.
    static $valores = null;
    $valores ??= vtaCampos(false)['area']['valores'] ?? [];
    $desc = $criterio === 'unidad' ? ($valores[$v] ?? '') : '';
    return stripos($desc, 'distribu') !== false;
}

/** Filas sin la marca interna '_sin_udf'. */
function disFilas(array $f): array {
    unset($f['_sin_udf']);
    return $f;
}

reporteEjecutar('ventas_distribuidora', $params, $usuario, $forzar, $final ? null : 0, function (array $p) {
    $res = ['kpis' => [], 'avisos' => [], 'graficos' => [], 'tablas' => []];
    $nf = fn($n) => number_format($n, 0, ',', '.');
    switch ($p['bloque']) {
        case 'campos':
            vtaCampos();
            return $res;
        case 'entregas':
            $res['avisos'][] = ['tipo' => 'info', 'texto' => $nf(count(disFilas(disLineas('ent', $p['desde'], $p['hasta'])))) . ' líneas de entregas'];
            return $res;
        case 'facturas':
            $res['avisos'][] = ['tipo' => 'info', 'texto' => $nf(count(disFilas(disLineas('fac', $p['desde'], $p['hasta'])))) . ' líneas de facturas'];
            return $res;
        case 'fac_ext':
            vtaExtras('fac', $p['desde'], $p['hasta']);
            return $res;
        case 'pendientes':
            $res['avisos'][] = ['tipo' => 'info', 'texto' => $nf(count(disFilas(disAbiertas()))) . ' líneas de entregas abiertas'];
            return $res;
        case 'detalle':
            return disPanelDetalle($p);
    }

    // ---- Armado (de la caché que dejaron los pasos) ----
    $GLOBALS['rpt_forzar'] = false;
    $crit = $p['criterio'];
    $ent = disLineas('ent', $p['desde'], $p['hasta']);
    $fac = disLineas('fac', $p['desde'], $p['hasta']);
    $abiertas = disAbiertas();
    $sinUdf = $ent['_sin_udf'] ?? $fac['_sin_udf'] ?? $abiertas['_sin_udf'] ?? null;
    [$ent, $fac, $abiertas] = [disFilas($ent), disFilas($fac), disFilas($abiertas)];
    $ext = vtaExtras('fac', $p['desde'], $p['hasta']);
    $fac = array_values(array_filter($fac, fn($l) => empty($ext[(string)$l['docentry']]['nolibro'])));

    if ($sinUdf && $crit !== 'articulos') {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'SAP no tiene los campos Unidad de negocio / Área en las entregas o facturas: elegí "Artículos que empiezan con 8 o 9".', 'explicacion' => $sinUdf];
    }
    // Cuántos documentos encuentra cada criterio, para elegir el correcto.
    $cuenta = function (array $lineas, string $c) {
        return count(array_unique(array_map(fn($l) => $l['docentry'], array_filter($lineas, fn($l) => disEs($l, $c)))));
    };
    $res['avisos'][] = ['tipo' => 'info', 'texto' => 'Criterios: ' . implode(' · ', array_map(fn($c, $n) => "$n: " . $cuenta($ent, $c) . ' entregas / ' . $cuenta($fac, $c) . ' facturas',
        ['unidad', 'area', 'articulos'], ['Unidad de negocio', 'Área', 'Artículos 8/9'])),
        'explicacion' => 'Cuántos documentos del período encuentra cada forma de identificar a la Distribuidora. Si no coinciden, conviene validar con Administración cuál es la correcta. Se cambia en el filtro "Distribuidora según".'];

    $ent = array_values(array_filter($ent, fn($l) => disEs($l, $crit)));
    $fac = array_values(array_filter($fac, fn($l) => disEs($l, $crit)));
    $abiertas = array_values(array_filter($abiertas, fn($l) => disEs($l, $crit)));
    $ymd = fn($f) => preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', (string)$f, $m) ? "$m[1]-$m[2]-$m[3]" : '';
    $imp = fn($l) => (float)($l['importe'] ?? 0) * (1 - (float)($l['descuento'] ?? 0) / 100);
    $impPend = fn($l) => (float)($l['cantidad'] ?? 0) != 0.0 ? $imp($l) * (float)($l['pendiente'] ?? 0) / (float)$l['cantidad'] : 0.0;

    // ---- Agrupado por artículo o cliente ----
    $porArt = $p['ver'] === 'articulos';
    $claveDe = fn($l) => $porArt ? (trim((string)($l['articulo'] ?? '')) ?: '(sin artículo)') : (string)($l['cliente'] ?? '');
    $nombreDe = fn($l) => $porArt ? (string)($l['descripcion'] ?? '') : (string)($l['nombre'] ?? '');
    $g = [];
    $nuevo = fn($l) => ['codigo' => $claveDe($l), 'nombre' => $nombreDe($l), 'ent_cant' => 0.0, 'ent_imp' => 0.0, 'ent_docs' => [], 'fac_cant' => 0.0, 'fac_imp' => 0.0, 'fac_docs' => [],
        'pend_cant' => 0.0, 'pend_imp' => 0.0];
    $porDiaEnt = [];
    $porDiaFac = [];
    foreach ($ent as $l) {
        $k = $claveDe($l);
        $g[$k] = $g[$k] ?? $nuevo($l);
        $g[$k]['ent_cant'] += (float)$l['cantidad'];
        $g[$k]['ent_imp'] += $imp($l);
        $g[$k]['ent_docs'][$l['docentry']] = true;
        $g[$k]['pend_cant'] += (float)($l['pendiente'] ?? 0);
        $g[$k]['pend_imp'] += $impPend($l);
        $f = $ymd($l['fecha']);
        $porDiaEnt[$f] = ($porDiaEnt[$f] ?? 0) + $imp($l);
    }
    foreach ($fac as $l) {
        $k = $claveDe($l);
        $g[$k] = $g[$k] ?? $nuevo($l);
        $g[$k]['fac_cant'] += (float)$l['cantidad'];
        $g[$k]['fac_imp'] += $imp($l);
        $g[$k]['fac_docs'][$l['docentry']] = true;
        $f = $ymd($l['fecha']);
        $porDiaFac[$f] = ($porDiaFac[$f] ?? 0) + $imp($l);
    }
    uasort($g, fn($a, $b) => max($b['ent_imp'], $b['fac_imp']) <=> max($a['ent_imp'], $a['fac_imp']));
    $tot = ['ent' => array_sum(array_map($imp, $ent)), 'fac' => array_sum(array_map($imp, $fac)), 'pend_per' => array_sum(array_column($g, 'pend_imp')),
        'abiertas' => array_sum(array_map($impPend, $abiertas))];
    $docsEnt = count(array_unique(array_column($ent, 'docentry')));
    $docsFac = count(array_unique(array_column($fac, 'docentry')));
    $hoy = new DateTimeImmutable('today');
    $dias = fn($l) => (int)(new DateTimeImmutable($ymd($l['fecha']) ?: 'today'))->diff($hoy)->days;
    $masVieja = $abiertas ? max(array_map($dias, $abiertas)) : 0;

    // ---- KPIs ----
    $res['kpis'][] = ['titulo' => 'Enviado a entrega', 'valor' => round($tot['ent'], 2), 'formato' => 'moneda', 'detalle' => $nf($docsEnt) . ' entregas · sin IVA',
        'ayuda' => 'Importe de las entregas de la Distribuidora en el período (remitos de SAP), sin IVA.'];
    $res['kpis'][] = ['titulo' => 'Enviado a facturación', 'valor' => round($tot['fac'], 2), 'formato' => 'moneda', 'detalle' => $nf($docsFac) . ' facturas · sin IVA',
        'ayuda' => 'Importe de las facturas de la Distribuidora en el período, sin IVA. No cuenta canceladas ni "No libro".'];
    $res['kpis'][] = ['titulo' => 'Entregado sin facturar', 'valor' => round($tot['pend_per'], 2), 'formato' => 'moneda', 'inverso' => true,
        'detalle' => 'de las entregas del período' . ($tot['ent'] > 0.005 ? ' · ' . number_format($tot['pend_per'] * 100 / $tot['ent'], 1, ',', '.') . ' %' : ''),
        'ayuda' => 'Parte de las entregas del período que todavía no pasó a una factura (cantidad abierta de cada línea).'];
    $res['kpis'][] = ['titulo' => 'Pendiente de facturar hoy', 'valor' => round($tot['abiertas'], 2), 'formato' => 'moneda', 'inverso' => true,
        'detalle' => count(array_unique(array_column($abiertas, 'docentry'))) . ' entregas abiertas' . ($masVieja ? ' · la más vieja, ' . $masVieja . ' días' : ''),
        'ayuda' => 'Todas las entregas de la Distribuidora que siguen abiertas en SAP, de cualquier fecha.'];

    // ---- En resumen ----
    $items = [];
    if ($tot['ent'] > 0.005 || $tot['fac'] > 0.005) {
        $items[] = ['tipo' => 'info', 'texto' => 'En el período se enviaron a entrega **' . fmtCorto($tot['ent']) . '** y a facturación **' . fmtCorto($tot['fac']) . '**.'];
        if ($tot['pend_per'] > 0.005) $items[] = ['tipo' => 'alerta', 'texto' => 'De lo entregado en el período, **' . fmtCorto($tot['pend_per']) . '** todavía no se facturó.'];
        if ($masVieja > 30) $items[] = ['tipo' => 'alerta', 'texto' => 'Hay entregas abiertas de hace **' . $masVieja . ' días**: revisar si falta facturarlas o cerrarlas en SAP.'];
    }
    $res['resumen'] = resumenBloque($items, null, $p['desde'], $p['hasta']);
    if (!$g && !$abiertas) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No hay entregas ni facturas de la Distribuidora con este criterio en el período.'];
        return $res;
    }

    // ---- Gráficos ----
    $res['graficos'][] = disGraficoSemanal($porDiaEnt, $porDiaFac, $p['desde'], $p['hasta']);
    $porCliPend = [];
    foreach ($abiertas as $l) {
        $c = (string)$l['nombre'] ?: (string)$l['cliente'];
        $porCliPend[$c] = ($porCliPend[$c] ?? 0) + $impPend($l);
    }
    arsort($porCliPend);
    $top = array_slice($porCliPend, 0, 10, true);
    if ($top) {
        $res['graficos'][] = ['id' => 'pendiente', 'titulo' => 'Pendiente de facturar por cliente', 'subtitulo' => 'entregas abiertas hoy', 'tipo' => 'horizontalBar', 'formato' => 'moneda', 'ancho' => 6,
            'labels' => array_map(fn($c) => mb_strimwidth($c, 0, 30, '…'), array_keys($top)), 'series' => [['nombre' => 'Pendiente', 'datos' => array_map(fn($v) => round($v, 2), array_values($top)), 'color' => '#d97706']]];
    }

    // ---- Tabla principal ----
    $filas = [];
    foreach ($g as $x) {
        $filas[] = ['codigo' => $x['codigo'], 'nombre' => $x['nombre'],
            'ent_docs' => count($x['ent_docs']), 'ent_cant' => round($x['ent_cant'], 2), 'ent_imp' => round($x['ent_imp'], 2),
            'fac_docs' => count($x['fac_docs']), 'fac_cant' => round($x['fac_cant'], 2), 'fac_imp' => round($x['fac_imp'], 2),
            'pend_cant' => round($x['pend_cant'], 2), 'pend_imp' => round($x['pend_imp'], 2)];
    }
    $cols = [
        ['clave' => 'codigo', 'titulo' => $porArt ? 'Artículo' : 'Cliente', 'tipo' => 'codigo'],
        ['clave' => 'nombre', 'titulo' => $porArt ? 'Descripción' : 'Nombre'],
        ['clave' => 'ent_docs', 'titulo' => 'Entregas', 'tipo' => 'numero'],
        ['clave' => 'ent_cant', 'titulo' => 'Cant. entregada', 'tipo' => 'numero', 'total' => $porArt],
        ['clave' => 'ent_imp', 'titulo' => 'Enviado a entrega', 'tipo' => 'moneda', 'total' => true, 'destacar' => true],
        ['clave' => 'fac_docs', 'titulo' => 'Facturas', 'tipo' => 'numero'],
        ['clave' => 'fac_cant', 'titulo' => 'Cant. facturada', 'tipo' => 'numero', 'total' => $porArt],
        ['clave' => 'fac_imp', 'titulo' => 'Enviado a facturación', 'tipo' => 'moneda', 'total' => true, 'destacar' => true],
        ['clave' => 'pend_cant', 'titulo' => 'Cant. sin facturar', 'tipo' => 'numero', 'total' => $porArt, 'ayuda' => 'De las entregas del período'],
        ['clave' => 'pend_imp', 'titulo' => 'Entregado sin facturar', 'tipo' => 'moneda', 'total' => true],
    ];
    $res['tablas'][] = ['id' => 'resumen', 'titulo' => $porArt ? 'Por artículo' : 'Por cliente', 'subtitulo' => 'enviado a entrega y a facturación en el período', 'filas' => $filas, 'columnas' => $cols,
        'detalle' => ['clave' => 'codigo', 'titulo' => $porArt ? 'Ver las entregas y facturas del artículo' : 'Ver las entregas y facturas del cliente'], 'opciones' => ['paginar' => count($filas) > 25]];

    // ---- Entregas abiertas (pendientes de facturar, de cualquier fecha) ----
    $filasAb = array_map(fn($l) => ['numero' => (string)$l['numero'], 'fecha' => $ymd($l['fecha']), 'dias' => $dias($l), 'cliente' => (string)$l['cliente'], 'nombre' => (string)$l['nombre'],
        'articulo' => (string)$l['articulo'], 'descripcion' => (string)$l['descripcion'], 'cantidad' => round((float)$l['cantidad'], 2), 'pendiente' => round((float)$l['pendiente'], 2),
        'importe' => round($impPend($l), 2)], $abiertas);
    usort($filasAb, fn($a, $b) => $b['dias'] <=> $a['dias']);
    $res['tablas'][] = ['id' => 'abiertas', 'titulo' => 'Entregas pendientes de facturar', 'subtitulo' => 'abiertas hoy en SAP, de cualquier fecha · las más viejas primero', 'colapsada' => count($filasAb) > 50,
        'filas' => $filasAb, 'opciones' => ['paginar' => count($filasAb) > 25], 'columnas' => [
            ['clave' => 'numero', 'titulo' => 'Entrega', 'tipo' => 'codigo', 'ayuda' => 'Número de la entrega en SAP'],
            ['clave' => 'fecha', 'titulo' => 'Fecha', 'tipo' => 'fecha'],
            ['clave' => 'dias', 'titulo' => 'Días', 'tipo' => 'numero', 'ayuda' => 'Días desde la entrega'],
            ['clave' => 'cliente', 'titulo' => 'Cliente', 'tipo' => 'codigo'],
            ['clave' => 'nombre', 'titulo' => 'Nombre'],
            ['clave' => 'articulo', 'titulo' => 'Artículo', 'tipo' => 'codigo'],
            ['clave' => 'descripcion', 'titulo' => 'Descripción'],
            ['clave' => 'cantidad', 'titulo' => 'Cant. entregada', 'tipo' => 'numero'],
            ['clave' => 'pendiente', 'titulo' => 'Cant. sin facturar', 'tipo' => 'numero'],
            ['clave' => 'importe', 'titulo' => 'Importe sin facturar', 'tipo' => 'moneda', 'total' => true, 'destacar' => true],
        ]];
    return $res;
});

/** Gráfico entregado vs facturado: por semana (o por mes si el período es largo), con vistas día / semana / mes. */
function disGraficoSemanal(array $ent, array $fac, string $desde, string $hasta): array {
    $d0 = new DateTimeImmutable($desde);
    $h0 = new DateTimeImmutable($hasta);
    $dias = (int)$d0->diff($h0)->days + 1;
    $mes = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    $armar = function (callable $clave) use ($d0, $h0, $ent, $fac): array {
        $r = [];
        for ($f = $d0; $f <= $h0; $f = $f->modify('+1 day')) {
            $k = $clave($f);
            if (!isset($r[$k])) $r[$k] = ['d' => $f, 'h' => $f, 'e' => 0.0, 'f' => 0.0];
            $r[$k]['h'] = $f;
            $r[$k]['e'] += (float)($ent[$f->format('Y-m-d')] ?? 0);
            $r[$k]['f'] += (float)($fac[$f->format('Y-m-d')] ?? 0);
        }
        return array_values($r);
    };
    $vistas = [];
    if ($dias <= 93) $vistas['dia'] = ['Día', $armar(fn($f) => $f->format('Y-m-d')), fn($x) => $x['d']->format('d/m')];
    if ($dias <= 400) $vistas['semana'] = ['Semana', $armar(fn($f) => $f->modify('monday this week')->format('Y-m-d')), fn($x) => $x['d']->format('d/m') . '–' . $x['h']->format('d/m')];
    $vistas['mes'] = ['Mes', $armar(fn($f) => $f->format('Y-m')), fn($x) => $mes[(int)$x['d']->format('n') - 1] . ' ' . $x['d']->format('y')];
    $defecto = $dias <= 93 ? 'semana' : 'mes';
    $lista = [];
    foreach ($vistas as $id => [$nombre, $r, $et]) {
        $lista[] = ['id' => $id, 'nombre' => $nombre, 'titulo' => 'Entregado y facturado por ' . mb_strtolower($nombre), 'labels' => array_map($et, $r),
            'series' => [['nombre' => 'Enviado a entrega', 'datos' => array_map(fn($x) => round($x['e'], 2), $r)], ['nombre' => 'Enviado a facturación', 'datos' => array_map(fn($x) => round($x['f'], 2), $r)]]];
    }
    $v = $lista[array_search($defecto, array_column($lista, 'id'))];
    return ['id' => 'evolucion', 'titulo' => $v['titulo'], 'tipo' => 'bar', 'formato' => 'moneda', 'ancho' => 6, 'labels' => $v['labels'],
        'series' => [['nombre' => 'Enviado a entrega', 'datos' => $v['series'][0]['datos'], 'color' => '#0e7490'], ['nombre' => 'Enviado a facturación', 'datos' => $v['series'][1]['datos'], 'color' => '#742472']],
        'vistas' => $lista, 'vista' => $defecto];
}

/** Panel: entregas y facturas de un artículo o cliente en el período (de la caché). */
function disPanelDetalle(array $p): array {
    $GLOBALS['rpt_forzar'] = false;
    $porArt = $p['ver'] === 'articulos';
    $ext = vtaExtras('fac', $p['desde'], $p['hasta']);
    $ymd = fn($f) => preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', (string)$f, $m) ? "$m[1]-$m[2]-$m[3]" : '';
    $imp = fn($l) => (float)($l['importe'] ?? 0) * (1 - (float)($l['descuento'] ?? 0) / 100);
    $es = function ($l) use ($p, $porArt) {
        if (!disEs($l, $p['criterio'])) return false;
        return $porArt ? ((trim((string)($l['articulo'] ?? '')) ?: '(sin artículo)') === $p['clave']) : ((string)($l['cliente'] ?? '') === $p['clave']);
    };
    $filas = [];
    foreach (['ent' => 'Entrega', 'fac' => 'Factura'] as $t => $nom) {
        foreach (disFilas(disLineas($t, $p['desde'], $p['hasta'])) as $l) {
            if (!$es($l)) continue;
            $de = (string)$l['docentry'];
            if ($t === 'fac' && !empty($ext[$de]['nolibro'])) continue;
            $num = $t === 'fac' && ($ext[$de]['folio'] ?? '') !== '' ? $ext[$de]['folio'] : (string)$l['numero'];
            $filas[] = ['tipo' => $nom, 'numero' => $num, 'interno' => (string)$l['numero'], 'fecha' => $ymd($l['fecha']), 'cliente' => (string)$l['cliente'], 'nombre' => (string)$l['nombre'],
                'articulo' => (string)$l['articulo'], 'descripcion' => (string)$l['descripcion'], 'cantidad' => round((float)$l['cantidad'], 2),
                'pendiente' => $t === 'ent' ? round((float)($l['pendiente'] ?? 0), 2) : null,
                'origen' => $t === 'fac' ? ((string)($l['base_tipo'] ?? '') === '15' ? 'De entrega' : 'Directa') : '',
                'importe' => round($imp($l), 2)];
        }
    }
    usort($filas, fn($a, $b) => [$a['fecha'], $a['tipo'], $a['numero']] <=> [$b['fecha'], $b['tipo'], $b['numero']]);
    $ent = array_filter($filas, fn($f) => $f['tipo'] === 'Entrega');
    $fac = array_filter($filas, fn($f) => $f['tipo'] === 'Factura');
    $res = ['kpis' => [], 'avisos' => [], 'tablas' => []];
    $res['titulo'] = $p['clave'] . (isset($filas[0]) ? ' · ' . ($porArt ? $filas[0]['descripcion'] : $filas[0]['nombre']) : '');
    $res['subtitulo'] = ($porArt ? 'Artículo' : 'Cliente') . ' · ' . date('d/m/Y', strtotime($p['desde'])) . ' – ' . date('d/m/Y', strtotime($p['hasta'])) . ' · importes sin IVA';
    $res['kpis'][] = ['titulo' => 'Enviado a entrega', 'valor' => round(array_sum(array_column($ent, 'importe')), 2), 'formato' => 'moneda', 'detalle' => count(array_unique(array_column($ent, 'interno'))) . ' entregas'];
    $res['kpis'][] = ['titulo' => 'Enviado a facturación', 'valor' => round(array_sum(array_column($fac, 'importe')), 2), 'formato' => 'moneda', 'detalle' => count(array_unique(array_column($fac, 'interno'))) . ' facturas'];
    $res['tablas'][] = ['id' => 'det_docs', 'titulo' => 'Entregas y facturas', 'filas' => $filas, 'opciones' => ['paginar' => count($filas) > 25], 'columnas' => array_values(array_filter([
        ['clave' => 'tipo', 'titulo' => 'Tipo', 'tipo' => 'etiqueta', 'mapa' => ['Entrega' => ['Entrega', ''], 'Factura' => ['Factura', 'ok']]],
        ['clave' => 'numero', 'titulo' => 'Número', 'tipo' => 'codigo'],
        ['clave' => 'fecha', 'titulo' => 'Fecha', 'tipo' => 'fecha'],
        $porArt ? ['clave' => 'cliente', 'titulo' => 'Cliente', 'tipo' => 'codigo'] : ['clave' => 'articulo', 'titulo' => 'Artículo', 'tipo' => 'codigo'],
        $porArt ? ['clave' => 'nombre', 'titulo' => 'Nombre'] : ['clave' => 'descripcion', 'titulo' => 'Descripción'],
        ['clave' => 'cantidad', 'titulo' => 'Cantidad', 'tipo' => 'numero'],
        ['clave' => 'pendiente', 'titulo' => 'Sin facturar', 'tipo' => 'numero', 'ayuda' => 'Cantidad de la entrega que todavía no pasó a una factura'],
        ['clave' => 'origen', 'titulo' => 'Origen', 'ayuda' => 'Si la factura se hizo a partir de una entrega o directa'],
        ['clave' => 'importe', 'titulo' => 'Importe', 'tipo' => 'moneda', 'destacar' => true],
    ]))];
    if (!$filas) $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No hay entregas ni facturas para esta selección.'];
    return $res;
}
