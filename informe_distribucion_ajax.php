<?php
/* ==============================================================
   informe_distribucion_ajax.php — Informe de distribución.

   Réplica del informe de SAP B1 (Finanzas › Contabilidad de costos ›
   Informe de distribución): para cada norma de reparto de la dimensión,
   cuánto se imputó en el período en cuentas de resultado y cómo se
   distribuyó entre sus centros de costo según sus porcentajes.

     Ingresos = haber − debe (cuentas I) · Gastos = debe − haber (cuentas E)

   En JDT1 la columna de la dimensión (ProfitCode / OcrCode2) guarda la
   NORMA: si es directa coincide con el centro (100 %); si reparte, el
   importe se divide entre sus centros (ccNormasDim en funciones.php).
   Usa la misma consulta de movimientos que los otros informes de costos.

   Pasos: centros · cuentas · normas · comparacion · distribucion
   detalle: clic en una norma (o norma + centro) → sus líneas de asiento.
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = ajaxReporteInicio('cc_informe_distribucion');

$bloque = (string)($_POST['bloque'] ?? '');
$dim = (string)($_POST['dim'] ?? '1');
$filtroNormas = (string)($_POST['normas'] ?? 'todas');
$comp = (string)($_POST['comp'] ?? '');
$clave = (string)($_POST['clave'] ?? '');
$clave2 = (string)($_POST['clave2'] ?? '');
$tabla = (string)($_POST['tabla'] ?? '');
$reCod = '/^[A-Za-z0-9_.\- ]{1,50}$/';
$kpi = (string)($_POST['kpi'] ?? '');
if (!in_array($bloque, ['centros', 'cuentas', 'normas', 'comparacion', 'distribucion', 'detalle', 'comparar'], true) || !in_array($dim, ['1', '2'], true)
    || !in_array($filtroNormas, ['todas', 'reparto', 'directas'], true) || !in_array($comp, ['', 'anterior', 'anio'], true)
    || ($bloque === 'comparar' && !in_array($kpi, ['ingresos', 'gastos', 'reparto'], true))
    || ($bloque === 'detalle' && (!preg_match($reCod, $clave) || ($clave2 !== '' && !preg_match($reCod, $clave2))))) {
    responderJson(['ok' => false, 'error' => 'Parámetros inválidos.'], 422);
}
try {
    [$desde, $hasta] = validarRango($_POST['desde'] ?? '', $_POST['hasta'] ?? '');
} catch (InvalidArgumentException $ex) {
    responderJson(['ok' => false, 'error' => $ex->getMessage()], 422);
}
$forzar = ($_POST['forzar'] ?? '0') === '1';
$params = ['desde' => $desde, 'hasta' => $hasta, 'dim' => $dim, 'normas' => $filtroNormas, 'comp' => $comp, 'bloque' => $bloque];
if ($bloque === 'detalle') { $params['clave'] = $clave; $params['clave2'] = $clave2; $params['tabla'] = $tabla; }
if ($bloque === 'comparar') $params['kpi'] = $kpi;

reporteEjecutar('cc_informe_distribucion', $params, $usuario, $forzar, in_array($bloque, ['distribucion', 'detalle', 'comparar'], true) ? null : 0, function (array $p) {
    $res = ['kpis' => [], 'avisos' => [], 'graficos' => [], 'tablas' => []];

    switch ($p['bloque']) {
        case 'centros':
            $res['avisos'][] = ['tipo' => 'info', 'texto' => count(ccNombresCentros($p['dim'])) . ' centros de ' . CC_NOMBRE_DIM[$p['dim']]];
            return $res;
        case 'cuentas':
            $res['avisos'][] = ['tipo' => 'info', 'texto' => count(array_filter(sapPlanCuentas(), fn($c) => $c['tipo'] !== 'N')) . ' cuentas de resultado'];
            return $res;
        case 'normas':
            $normas = ccNormasDim($p['dim'], $p['desde'], $p['hasta']);
            $res['avisos'][] = ['tipo' => 'info', 'texto' => count($normas) . ' normas (' . count(array_filter($normas, fn($n) => !$n['directa'])) . ' con reparto)'];
            return $res;
    }

    $rc = rangoComparacion($p['desde'], $p['hasta'], $p['comp']);
    if ($p['bloque'] === 'comparacion') {
        if ($rc) ccMovimientosCache($p['dim'], $rc['desde'], $rc['hasta']);
        return $res;
    }

    $nombreCC = ccNombresCentros($p['dim']);
    $plan = sapPlanCuentas();
    $normas = ccNormasDim($p['dim'], $p['desde'], $p['hasta']);
    $SIN = '(sin norma)';

    if ($p['bloque'] === 'comparar') {
        if (!$rc) throw new InvalidArgumentException('Elegí un período en "Comparar con".');
        // Por norma (sin repartir), por cuenta y, para lo repartido, por centro que lo recibe.
        $armar = function (string $d, string $h) use ($p, $plan) {
            $normasR = ccNormasDim($p['dim'], $d, $h);
            $porNorma = []; $porCta = []; $porCentro = [];
            foreach (ccMovimientosCache($p['dim'], $d, $h, false) as $f) {
                $cta = (string)($f['cuenta'] ?? '');
                $t = $plan[$cta]['tipo'] ?? 'N';
                $cod = trim((string)($f['cc'] ?? ''));
                if ($t === 'N' || $cod === '') continue;
                $n = $normasR[$cod] ?? null;
                $directa = $n === null || $n['directa'];
                if ($p['kpi'] === 'reparto' && $directa) continue;
                if (($p['normas'] === 'reparto' && $directa) || ($p['normas'] === 'directas' && !$directa)) continue;
                if ($p['kpi'] === 'ingresos' && $t !== 'I') continue;
                if ($p['kpi'] === 'gastos' && $t !== 'E') continue;
                $v = $t === 'I' ? (float)$f['haber'] - (float)$f['debe'] : (float)$f['debe'] - (float)$f['haber'];
                $porNorma[$cod] = ($porNorma[$cod] ?? 0) + $v;
                $porCta[$cta] = ($porCta[$cta] ?? 0) + $v;
                foreach ($n['centros'] ?? [$cod => 1.0] as $c => $fr) $porCentro[$c] = ($porCentro[$c] ?? 0) + $v * $fr;
            }
            return [$porNorma, $porCta, $porCentro];
        };
        [$nA, $cA, $ccA] = $armar($p['desde'], $p['hasta']);
        [$nB, $cB, $ccB] = $armar($rc['desde'], $rc['hasta']);
        $nomNormas = array_map(fn($n) => $n['nombre'], $normas);
        $nomCtas = array_map(fn($c) => $c['nombre'], $plan);
        $inv = $p['kpi'] !== 'ingresos';
        $et = etiquetaRango($p['desde'], $p['hasta']);
        $tablas = [compTabla('comp_normas', 'Por norma de reparto', 'Norma', $nA, $nB, $nomNormas, $rc, $inv, $et)];
        if ($p['kpi'] === 'reparto') $tablas[] = compTabla('comp_centros', 'Por centro que recibe', 'Centro', $ccA, $ccB, $nombreCC, $rc, $inv, $et);
        $tablas[] = compTabla('comp_cuentas', 'Por cuenta', 'Cuenta', $cA, $cB, $nomCtas, $rc, $inv, $et);
        $tit = ['ingresos' => 'Ingresos imputados', 'gastos' => 'Gastos imputados', 'reparto' => 'Repartido entre varios centros'][$p['kpi']];
        return compPanel($tit, array_sum($nA), array_sum($nB), $rc, $p['desde'], $p['hasta'], $tablas, $inv);
    }

    if ($p['bloque'] === 'detalle' && $p['tabla'] === 'sin_centro') {
        return ccPanelSinCentro($p['dim'], $p['desde'], $p['hasta']);
    }

    if ($p['bloque'] === 'detalle') {
        // Líneas imputadas a la norma; con centro, solo la parte que le toca a ese centro.
        $n = $normas[$p['clave']] ?? null;
        $fr = $p['clave2'] !== '' ? (float)($n['centros'][$p['clave2']] ?? 1.0) : 1.0;
        $det = ccPanelAsientos([['lineas' => ccLineasCodigo($p['dim'], $p['clave'], $p['desde'], $p['hasta']), 'fraccion' => $fr,
            'norma' => $fr < 0.99999 ? $p['clave'] : '', 'centro' => $p['clave2']]], $p['dim']);
        $det['titulo'] = $p['clave'] . ($n && $n['nombre'] !== '' ? ' · ' . $n['nombre'] : '') . ($p['clave2'] !== '' && $p['clave2'] !== $p['clave'] ? ' → ' . $p['clave2'] : '');
        $det['subtitulo'] = ($n && !$n['directa'] ? 'Norma de reparto (' . implode(' · ', array_map(fn($c, $f) => $c . ' ' . number_format($f * 100, 1, ',', '') . ' %', array_keys($n['centros']), $n['centros'])) . ')' : 'Norma directa')
            . ' · ' . date('d/m/Y', strtotime($p['desde'])) . ' – ' . date('d/m/Y', strtotime($p['hasta']));
        return $det;
    }

    // Período comparado: gastos e ingresos por norma (sin repartir).
    $antNorma = null;
    if ($rc) {
        $antNorma = [];
        foreach (ccMovimientosCache($p['dim'], $rc['desde'], $rc['hasta'], false) as $f) {
            $t = $plan[(string)($f['cuenta'] ?? '')]['tipo'] ?? 'N';
            if ($t === 'N') continue;
            $cod = trim((string)($f['cc'] ?? '')) !== '' ? trim((string)$f['cc']) : $SIN;
            $antNorma[$cod]['ingresos'] = ($antNorma[$cod]['ingresos'] ?? 0) + ($t === 'I' ? (float)$f['haber'] - (float)$f['debe'] : 0);
            $antNorma[$cod]['gastos'] = ($antNorma[$cod]['gastos'] ?? 0) + ($t === 'E' ? (float)$f['debe'] - (float)$f['haber'] : 0);
        }
    }

    // ---- Importes por norma (sin repartir todavía) ----
    $porNorma = [];
    $desconocidas = [];
    foreach (ccMovimientosCache($p['dim'], $p['desde'], $p['hasta']) as $f) {
        $cuenta = (string)($f['cuenta'] ?? '');
        if (!isset($plan[$cuenta])) { $desconocidas[$cuenta] = true; continue; }
        $tipo = $plan[$cuenta]['tipo'];
        if ($tipo === 'N') continue;
        $cod = trim((string)($f['cc'] ?? '')) !== '' ? trim((string)$f['cc']) : $SIN;
        if (!isset($porNorma[$cod])) {
            $n = $normas[$cod] ?? null;
            $porNorma[$cod] = [
                'norma'   => $cod,
                'nombre'  => $n['nombre'] ?? ($nombreCC[$cod] ?? ($cod === $SIN ? 'Asientos sin norma de reparto' : '')),
                'directa' => $cod === $SIN ? null : ($n === null ? true : $n['directa']),
                'centros' => $cod === $SIN ? [] : ($n['centros'] ?? [$cod => 1.0]),
                'ingresos' => 0.0, 'gastos' => 0.0, 'lineas' => 0,
            ];
        }
        if ($tipo === 'I') $porNorma[$cod]['ingresos'] += (float)$f['haber'] - (float)$f['debe'];
        else $porNorma[$cod]['gastos'] += (float)$f['debe'] - (float)$f['haber'];
        $porNorma[$cod]['lineas'] += (int)$f['lineas'];
    }

    if ($desconocidas) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => count($desconocidas) . ' cuenta(s) con movimientos no figuran en el plan de cuentas cacheado ('
            . implode(', ', array_slice(array_keys($desconocidas), 0, 5)) . (count($desconocidas) > 5 ? '…' : '') . '). Tocá "Actualizar" para releer el plan de cuentas.'];
    }
    $sinNorma = $porNorma[$SIN] ?? null;
    unset($porNorma[$SIN]);

    // Filtro por tipo de norma
    $porNorma = array_filter($porNorma, fn($n) => $p['normas'] === 'todas' || ($p['normas'] === 'reparto' ? !$n['directa'] : $n['directa']));
    uasort($porNorma, fn($a, $b) => [$a['directa'], -abs($a['gastos']) - abs($a['ingresos'])] <=> [$b['directa'], -abs($b['gastos']) - abs($b['ingresos'])]);

    // ---- Distribución a centros ----
    $distribucion = [];
    $recibido = [];   // por centro, solo de normas que reparten
    foreach ($porNorma as $n) {
        foreach ($n['centros'] as $centro => $frac) {
            $distribucion[] = [
                'norma' => $n['norma'], 'tipo' => $n['directa'] ? 'Y' : 'N', 'centro' => $centro, 'nombre_centro' => $nombreCC[$centro] ?? '',
                'porcentaje' => round($frac * 100, 2),
                'ingresos' => round($n['ingresos'] * $frac, 2), 'gastos' => round($n['gastos'] * $frac, 2),
            ];
            if (!$n['directa']) {
                $recibido[$centro]['ingresos'] = ($recibido[$centro]['ingresos'] ?? 0) + $n['ingresos'] * $frac;
                $recibido[$centro]['gastos'] = ($recibido[$centro]['gastos'] ?? 0) + $n['gastos'] * $frac;
            }
        }
    }

    // ---- KPIs ----
    $totGas = array_sum(array_column($porNorma, 'gastos'));
    $totIng = array_sum(array_column($porNorma, 'ingresos'));
    $reparto = array_filter($porNorma, fn($n) => !$n['directa']);
    $gasRep = array_sum(array_column($reparto, 'gastos'));
    $ingRep = array_sum(array_column($reparto, 'ingresos'));
    // Comparado: mismas normas que quedaron después del filtro.
    $antDe = fn(string $campo, ?array $cods = null) => $antNorma === null ? null
        : array_sum(array_map(fn($c) => $antNorma[$c][$campo] ?? 0, $cods ?? array_keys($porNorma)));
    if ($rc) compResultado($res, $rc);
    $res['kpis'][] = ['titulo' => 'Gastos imputados', 'valor' => $totGas, 'formato' => 'moneda', 'detalle' => count($porNorma) . ' normas con movimiento',
        'comparado' => $antDe('gastos'), 'inverso' => true, 'comp_id' => 'gastos',
        'ayuda' => 'Gastos de cuentas de resultado (tipo E) cargados con una norma de reparto de la dimensión, antes de repartirlos.', 'formula' => 'Gastos = Debe − Haber · cuentas E'];
    $res['kpis'][] = ['titulo' => 'Ingresos imputados', 'valor' => $totIng, 'formato' => 'moneda', 'detalle' => 'cuentas de ingreso (I)', 'comparado' => $antDe('ingresos'), 'comp_id' => 'ingresos',
        'ayuda' => 'Ingresos de cuentas de resultado (tipo I) cargados con una norma de la dimensión.', 'formula' => 'Ingresos = Haber − Debe · cuentas I'];
    $res['kpis'][] = ['titulo' => 'Repartido entre varios centros', 'valor' => $gasRep + $ingRep, 'formato' => 'moneda',
        'comparado' => $antNorma === null ? null : $antDe('gastos', array_keys($reparto)) + $antDe('ingresos', array_keys($reparto)), 'comp_id' => 'reparto', 'inverso' => true,
        'ayuda' => 'Lo cargado con normas que reparten entre varios centros (por ejemplo 60 % / 40 %). Se divide según los porcentajes de la norma vigentes en el período.',
        'detalle' => count($reparto) . ' norma' . (count($reparto) === 1 ? '' : 's') . ($totGas + $totIng ? ' · ' . number_format(($gasRep + $ingRep) * 100 / ($totGas + $totIng), 1, ',', '.') . ' % del total' : '')];
    $res['kpis'][] = ['titulo' => 'Centros que reciben reparto', 'valor' => count($recibido), 'formato' => 'numero', 'total' => count($nombreCC), 'detalle' => CC_NOMBRE_DIM[$p['dim']],
        'ayuda' => 'Centros que recibieron una parte de algún importe repartido por norma, sobre el total de centros de la dimensión.'];

    if (!$porNorma) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => $p['normas'] === 'reparto'
            ? 'En este período no se usó ninguna norma que reparta entre varios centros.'
            : 'No hay movimientos en cuentas de resultado para este período.'];
        return $res;
    }
    if ($sinNorma && (abs($sinNorma['ingresos']) + abs($sinNorma['gastos'])) > 0.005) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'Hay movimientos en cuentas de resultado sin norma de ' . CC_NOMBRE_DIM[$p['dim']]
            . ' (ingresos $ ' . number_format($sinNorma['ingresos'], 2, ',', '.') . ' · gastos $ ' . number_format($sinNorma['gastos'], 2, ',', '.') . '). No se incluyen en la distribución.',
            'explicacion' => 'Suele pasar con asientos manuales o documentos cargados sin la dimensión. Conviene completarla en SAP.',
            'accion' => ['texto' => 'Ver esos asientos', 'tabla' => 'sin_centro', 'clave' => 'x', 'titulo' => 'Asientos sin norma']];
    }
    if (!$reparto && $p['normas'] !== 'directas') {
        $res['avisos'][] = ['tipo' => 'info', 'texto' => 'Sin normas con reparto en el período: todo se imputó directo a cada centro'];
    }

    // ---- En resumen ----
    $nomN = [];
    foreach ($porNorma as $k => $n) $nomN[$k] = $k . ($n['nombre'] !== '' ? ' · ' . $n['nombre'] : '');
    foreach (array_keys($antNorma ?? []) as $k) $nomN[$k] = $nomN[$k] ?? ($k . (isset($normas[$k]) && $normas[$k]['nombre'] !== '' ? ' · ' . $normas[$k]['nombre'] : ''));
    // Gastos por norma del período comparado (solo las normas que siguen en el informe).
    $antGasN = $antNorma !== null ? array_map(fn($a) => $a['gastos'] ?? 0, array_intersect_key($antNorma, $porNorma)) : null;
    $items = [fraseTotal('Los', 'gastos imputados', $totGas, $antDe('gastos'), array_map(fn($n) => $n['gastos'], $porNorma), $antGasN, $nomN, true, $rc, 'gastos')];
    if ($reparto) {
        $txt = [];
        foreach ($reparto as $n) {
            $txt[] = '**' . $n['norma'] . '** → ' . implode(', ', array_map(fn($c, $f) => $c . ' ' . number_format($f * 100, 0, ',', '.') . ' %', array_keys($n['centros']), $n['centros']));
        }
        $items[] = ['tipo' => 'info', 'texto' => 'Se repartieron **' . fmtCorto($gasRep + $ingRep) . '** entre varios centros (' . fmtPct(($gasRep + $ingRep) * 100 / max(0.01, $totGas + $totIng)) . ' del total), con '
            . count($reparto) . ' norma' . (count($reparto) === 1 ? '' : 's') . ': ' . implode('; ', array_slice($txt, 0, 3)) . (count($txt) > 3 ? '…' : '') . '.'];
        $mas = $recibido; uasort($mas, fn($a, $b) => (($b['gastos'] ?? 0) + ($b['ingresos'] ?? 0)) <=> (($a['gastos'] ?? 0) + ($a['ingresos'] ?? 0)));
        $c = array_key_first($mas);
        $items[] = ['tipo' => 'info', 'texto' => 'El centro que más recibe por reparto es **' . $c . (isset($nombreCC[$c]) ? ' · ' . $nombreCC[$c] : '') . '** (' . fmtCorto(($mas[$c]['gastos'] ?? 0) + ($mas[$c]['ingresos'] ?? 0)) . ').'];
    } elseif ($p['normas'] !== 'directas') {
        $items[] = ['tipo' => 'info', 'texto' => 'En el período **no se usaron normas que repartan**: todo se imputó directo a cada centro.'];
    }
    if ($sinNorma && abs($sinNorma['gastos']) + abs($sinNorma['ingresos']) > 0.005) {
        $items[] = ['tipo' => 'alerta', 'texto' => 'Hay **' . fmtCorto($sinNorma['gastos'] + $sinNorma['ingresos']) . '** cargados sin norma: no se pueden asignar a ningún centro.'];
    }
    $res['resumen'] = resumenBloque($items, $rc, $p['desde'], $p['hasta']);

    // ---- Gráficos ----
    if ($recibido) {
        uasort($recibido, fn($a, $b) => ($b['gastos'] + $b['ingresos']) <=> ($a['gastos'] + $a['ingresos']));
        $labels = array_map(fn($c) => $c . (isset($nombreCC[$c]) ? ' · ' . mb_strimwidth($nombreCC[$c], 0, 22, '…') : ''), array_keys($recibido));
        $res['graficos'][] = ['id' => 'recibido', 'titulo' => 'Lo que recibe cada centro por reparto', 'subtitulo' => 'normas que reparten entre varios centros',
            'tipo' => 'horizontalBar', 'formato' => 'moneda', 'ancho' => 6, 'labels' => $labels,
            'series' => array_values(array_filter([
                $gasRep ? ['nombre' => 'Gastos', 'datos' => array_map(fn($r) => round($r['gastos'] ?? 0, 2), array_values($recibido)), 'color' => '#d97706'] : null,
                $ingRep ? ['nombre' => 'Ingresos', 'datos' => array_map(fn($r) => round($r['ingresos'] ?? 0, 2), array_values($recibido)), 'color' => '#0e7490'] : null,
            ]))];
    }
    $top = array_slice($porNorma, 0, 12, true);
    $res['graficos'][] = ['id' => 'por_norma', 'titulo' => 'Gastos por norma de reparto', 'subtitulo' => count($porNorma) > 12 ? 'las 12 principales' : '',
        'tipo' => 'horizontalBar', 'formato' => 'moneda', 'ancho' => $recibido ? 6 : 12,
        'labels' => array_map(fn($n) => $n['norma'] . ($n['nombre'] !== '' ? ' · ' . mb_strimwidth($n['nombre'], 0, 22, '…') : ''), array_values($top)),
        'series' => [['nombre' => 'Gastos', 'datos' => array_map(fn($n) => round($n['gastos'], 2), array_values($top)),
            'colores' => array_map(fn($n) => $n['directa'] ? '#0e7490' : '#742472', array_values($top))]],
        'leyenda' => [['texto' => 'Reparte entre varios centros', 'color' => '#742472'], ['texto' => 'Directa', 'color' => '#0e7490']]];

    // ---- Tablas ----
    $filasNormas = array_map(fn($n) => [
        'norma' => $n['norma'], 'nombre' => $n['nombre'], 'tipo' => $n['directa'] ? 'Y' : 'N',
        'reparto' => implode(' · ', array_map(fn($c, $fr) => $c . ' ' . number_format($fr * 100, 1, ',', '') . ' %', array_keys($n['centros']), $n['centros'])),
        'ingresos' => round($n['ingresos'], 2), 'gastos' => round($n['gastos'], 2), 'lineas' => $n['lineas'],
    ] + ($antNorma !== null ? ['gastos_ant' => round($antNorma[$n['norma']]['gastos'] ?? 0, 2), 'var' => pctVar($n['gastos'], $antNorma[$n['norma']]['gastos'] ?? 0)] : []),
    array_values($porNorma));
    $colsNormas = [
        ['clave' => 'norma', 'titulo' => 'Norma', 'tipo' => 'codigo'],
        ['clave' => 'nombre', 'titulo' => 'Nombre'],
        ['clave' => 'tipo', 'titulo' => 'Tipo', 'tipo' => 'etiqueta', 'mapa' => ['Y' => ['Directa', ''], 'N' => ['Reparto', 'marca']]],
        ['clave' => 'reparto', 'titulo' => 'Distribuye a'],
        ['clave' => 'ingresos', 'titulo' => 'Ingresos', 'tipo' => 'moneda', 'total' => true],
        ['clave' => 'gastos', 'titulo' => 'Gastos', 'tipo' => 'moneda', 'total' => true, 'destacar' => true],
    ];
    if ($antNorma !== null) {
        $colsNormas[] = ['clave' => 'gastos_ant', 'titulo' => 'Gastos ' . $rc['etiqueta'], 'tipo' => 'moneda', 'total' => true];
        $colsNormas[] = ['clave' => 'var', 'titulo' => 'Var.', 'tipo' => 'variacion', 'inverso' => true, 'ayuda' => 'Variación de los gastos contra ' . $rc['etiqueta']];
    }
    $colsNormas[] = ['clave' => 'lineas', 'titulo' => 'Líneas', 'tipo' => 'numero', 'total' => true];
    $res['tablas'][] = ['id' => 'normas', 'titulo' => 'Normas usadas en el período · ' . CC_NOMBRE_DIM[$p['dim']], 'filas' => $filasNormas, 'columnas' => $colsNormas,
        'detalle' => ['clave' => 'norma', 'titulo' => 'Ver las líneas de asiento de la norma']];
    $res['tablas'][] = ['id' => 'distribucion', 'titulo' => 'Distribución a centros de costo', 'colapsada' => count($reparto) === 0, 'filas' => $distribucion,
        'detalle' => ['clave' => 'norma', 'clave2' => 'centro', 'titulo' => 'Ver las líneas que le tocan a este centro'], 'columnas' => [
        ['clave' => 'norma', 'titulo' => 'Norma', 'tipo' => 'codigo'],
        ['clave' => 'tipo', 'titulo' => 'Tipo', 'tipo' => 'etiqueta', 'mapa' => ['Y' => ['Directa', ''], 'N' => ['Reparto', 'marca']]],
        ['clave' => 'centro', 'titulo' => 'Centro', 'tipo' => 'codigo'],
        ['clave' => 'nombre_centro', 'titulo' => 'Nombre del centro'],
        ['clave' => 'porcentaje', 'titulo' => '%', 'tipo' => 'porcentaje'],
        ['clave' => 'ingresos', 'titulo' => 'Ingresos asignados', 'tipo' => 'moneda', 'total' => true],
        ['clave' => 'gastos', 'titulo' => 'Gastos asignados', 'tipo' => 'moneda', 'total' => true],
    ]];
    return $res;
});
