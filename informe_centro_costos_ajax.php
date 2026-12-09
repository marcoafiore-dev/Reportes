<?php
/* ==============================================================
   informe_centro_costos_ajax.php — Informe de centro de costos.

   Réplica del informe de SAP B1 (Finanzas › Contabilidad de costos ›
   Informe de centro de costos): saldos de las cuentas de RESULTADO
   (OACT.ActType = I ingresos / E gastos) por centro de costo de la
   dimensión elegida, en el período (fecha de contabilización).

     Ingresos  = haber − debe   (cuentas I)
     Gastos    = debe − haber   (cuentas E)
     Resultado = ingresos − gastos

   Dimensión 1 = JDT1.ProfitCode (Unidad de Negocio)
   Dimensión 2 = JDT1.OcrCode2   (Ciudad)
   Las líneas sin centro en esa dimensión se muestran como "(sin centro)"
   para que el total cierre con la contabilidad.

   SQLQueries del Service Layer NO deja consultar OACT ni OPRC: la
   consulta guardada es solo sobre JDT1 (centro, cuenta, debe, haber) y
   el plan de cuentas y los centros se leen de las entidades OData
   (/ChartOfAccounts, /ProfitCenters), cacheadas. El cruce se hace en PHP.

   Pasos (un request cada uno, ver informe_centro_costos.php):
     centros  maestro /ProfitCenters   (caché 6 h)
     cuentas  maestro /ChartOfAccounts (caché 12 h)
     normas   maestro /DistributionRules (caché 6 h)
     saldos   consulta guardada sobre JDT1 + armado del informe

   Los importes imputados a normas de reparto que reparten entre varios
   centros se distribuyen según sus porcentajes (ccDistribuir), como en SAP.

   comparacion  (si se eligió "Comparar con") movimientos del otro período
   detalle      clic en un centro: sus líneas de asiento (panel lateral)
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = ajaxReporteInicio('cc_informe_centro_costos');

$bloque = (string)($_POST['bloque'] ?? '');
$dim = (string)($_POST['dim'] ?? '1');
$cuentas = (string)($_POST['cuentas'] ?? 'resultado');
$comp = (string)($_POST['comp'] ?? '');
$clave = (string)($_POST['clave'] ?? '');
$tabla = (string)($_POST['tabla'] ?? '');
$kpi = (string)($_POST['kpi'] ?? '');
if (!in_array($bloque, ['centros', 'cuentas', 'normas', 'comparacion', 'saldos', 'detalle', 'comparar'], true) || !in_array($dim, ['1', '2'], true)
    || !in_array($cuentas, ['resultado', 'ingresos', 'gastos'], true) || !in_array($comp, ['', 'anterior', 'anio'], true)
    || ($bloque === 'comparar' && !in_array($kpi, ['ingresos', 'gastos', 'resultado'], true))
    || ($bloque === 'detalle' && !preg_match('/^[A-Za-z0-9_.\- ]{1,50}$/', $clave))) {
    responderJson(['ok' => false, 'error' => 'Parámetros inválidos.'], 422);
}
try {
    [$desde, $hasta] = validarRango($_POST['desde'] ?? '', $_POST['hasta'] ?? '');
} catch (InvalidArgumentException $ex) {
    responderJson(['ok' => false, 'error' => $ex->getMessage()], 422);
}
$forzar = ($_POST['forzar'] ?? '0') === '1';

$params = ['desde' => $desde, 'hasta' => $hasta, 'dim' => $dim, 'cuentas' => $cuentas, 'comp' => $comp, 'bloque' => $bloque];
if ($bloque === 'detalle') { $params['clave'] = $clave; $params['tabla'] = $tabla; }
if ($bloque === 'comparar') $params['kpi'] = $kpi;

// Los pasos de maestros solo calientan su caché (no se guarda resultado del paso).
$ttl = in_array($bloque, ['saldos', 'detalle', 'comparar'], true) ? null : 0;

reporteEjecutar('cc_informe_centro_costos', $params, $usuario, $forzar, $ttl, function (array $p) {
    $res = ['kpis' => [], 'avisos' => [], 'graficos' => [], 'tablas' => []];

    if ($p['bloque'] === 'centros') {
        $ccs = sapCentrosCosto();
        $res['avisos'][] = ['tipo' => 'info', 'texto' => count(array_filter($ccs, fn($c) => (string)$c['dimension'] === $p['dim'])) . ' centros de ' . CC_NOMBRE_DIM[$p['dim']]];
        return $res;
    }
    if ($p['bloque'] === 'cuentas') {
        $plan = sapPlanCuentas();
        $res['avisos'][] = ['tipo' => 'info', 'texto' => count(array_filter($plan, fn($c) => $c['tipo'] !== 'N')) . ' cuentas de resultado'];
        return $res;
    }

    if ($p['bloque'] === 'normas') {
        $normas = ccNormasDim($p['dim'], $p['desde'], $p['hasta']);
        $ind = count(array_filter($normas, fn($n) => !$n['directa']));
        $res['avisos'][] = ['tipo' => 'info', 'texto' => $ind . ' norma' . ($ind === 1 ? '' : 's') . ' de reparto'];
        return $res;
    }

    $rc = rangoComparacion($p['desde'], $p['hasta'], $p['comp']);
    if ($p['bloque'] === 'comparacion') {
        if ($rc) ccMovimientosCache($p['dim'], $rc['desde'], $rc['hasta']);
        return $res;
    }

    if ($p['bloque'] === 'comparar') {
        if (!$rc) throw new InvalidArgumentException('Elegí un período en "Comparar con".');
        return ccCompPanel($p['dim'], $p['desde'], $p['hasta'], $rc, $p['kpi'], ucfirst($p['kpi']) . ' por ' . mb_strtolower(CC_NOMBRE_DIM[$p['dim']]));
    }

    if ($p['bloque'] === 'detalle' && $p['tabla'] === 'sin_centro') {
        return ccPanelSinCentro($p['dim'], $p['desde'], $p['hasta'], $p['cuentas']);
    }

    if ($p['bloque'] === 'detalle') {
        // Líneas del centro + lo que le llega por normas que reparten.
        $partes = [['lineas' => ccLineasCodigo($p['dim'], $p['clave'], $p['desde'], $p['hasta']), 'fraccion' => 1.0, 'norma' => '', 'centro' => $p['clave']]];
        foreach (ccNormasHacia($p['dim'], $p['clave'], $p['desde'], $p['hasta']) as $norma => $fr) {
            $partes[] = ['lineas' => ccLineasCodigo($p['dim'], $norma, $p['desde'], $p['hasta']), 'fraccion' => $fr, 'norma' => $norma, 'centro' => $p['clave']];
        }
        $det = ccPanelAsientos($partes, $p['dim'], $p['cuentas']);
        $nombre = ccNombresCentros($p['dim'])[$p['clave']] ?? '';
        $det['titulo'] = $p['clave'] . ($nombre !== '' ? ' · ' . $nombre : '');
        $det['subtitulo'] = CC_NOMBRE_DIM[$p['dim']] . ' · ' . date('d/m/Y', strtotime($p['desde'])) . ' – ' . date('d/m/Y', strtotime($p['hasta']))
            . (count($partes) > 1 ? ' · incluye lo repartido por ' . implode(', ', array_column(array_slice($partes, 1), 'norma')) : '');
        return $det;
    }

    // ---- Nombres de centros de la dimensión y plan de cuentas ----
    $nombreCC = [];
    foreach (sapCentrosCosto() as $c) {
        if ((string)$c['dimension'] === $p['dim']) {
            $nombreCC[$c['codigo']] = $c['nombre'];
        }
    }

    $plan = sapPlanCuentas();

    // ---- Movimientos por centro y cuenta (solo JDT1; compartido con el Resumen) ----
    $dist = ccDistribuir(ccMovimientosCache($p['dim'], $p['desde'], $p['hasta']), $p['dim'], $p['desde'], $p['hasta']);
    // Período comparado (lo cargó el paso "comparacion"; acá se lee de la caché).
    $ant = $rc ? ccTotales(ccMovimientosCache($p['dim'], $rc['desde'], $rc['hasta'], false), $p['dim'], $rc['desde'], $rc['hasta'])['centros'] : null;
    $filas = $dist['filas'];
    if ($aviso = ccAvisoRepartos($dist['repartos'])) $res['avisos'][] = $aviso;

    $porCentro = [];
    $detalle = [];
    $cuentasDesconocidas = [];
    foreach ($filas as $f) {
        $cuenta = (string)($f['cuenta'] ?? '');
        if (!isset($plan[$cuenta])) {
            $cuentasDesconocidas[$cuenta] = true;
            continue;
        }
        $tipo = $plan[$cuenta]['tipo'];
        if ($tipo === 'N') continue; // cuentas de balance: no van en este informe
        if ($p['cuentas'] === 'ingresos' && $tipo !== 'I') continue;
        if ($p['cuentas'] === 'gastos' && $tipo !== 'E') continue;
        $cc = trim((string)($f['cc'] ?? '')) !== '' ? trim((string)$f['cc']) : '(sin centro)';
        $debe = (float)$f['debe'];
        $haber = (float)$f['haber'];
        $ing = $tipo === 'I' ? $haber - $debe : 0.0;
        $gas = $tipo === 'E' ? $debe - $haber : 0.0;

        if (!isset($porCentro[$cc])) {
            $porCentro[$cc] = ['cc' => $cc, 'nombre' => $nombreCC[$cc] ?? ($cc === '(sin centro)' ? 'Asientos sin centro de costo' : ''), 'ingresos' => 0.0, 'gastos' => 0.0, 'lineas' => 0];
        }
        $porCentro[$cc]['ingresos'] += $ing;
        $porCentro[$cc]['gastos'] += $gas;
        $porCentro[$cc]['lineas'] += (int)$f['lineas'];

        $detalle[] = [
            'cc' => $cc, 'nombre_cc' => $porCentro[$cc]['nombre'],
            'cuenta' => $cuenta, 'nombre_cuenta' => $plan[$cuenta]['nombre'],
            'tipo' => $tipo === 'I' ? 'Ingreso' : 'Gasto',
            'debe' => $debe, 'haber' => $haber, 'saldo' => $tipo === 'I' ? $ing : $gas,
        ];
    }

    $campoPrincipal = $p['cuentas'] === 'resultado' ? 'resultado' : $p['cuentas'];
    $valorAnt = function (?array $a) use ($p): float {
        if (!$a) return 0.0;
        $i = (float)($a['ingresos'] ?? 0); $g = (float)($a['gastos'] ?? 0);
        return $p['cuentas'] === 'resultado' ? $i - $g : ($p['cuentas'] === 'ingresos' ? $i : $g);
    };
    foreach ($porCentro as &$c) {
        $c['resultado'] = $c['ingresos'] - $c['gastos'];
        $c['margen'] = abs($c['ingresos']) > 0.005 ? round($c['resultado'] * 100 / $c['ingresos'], 1) : null;
        if ($c['cc'] === '(sin centro)') $c['_sin_det'] = 1;
        if ($ant !== null) {
            $va = $valorAnt($ant[$c['cc'] === '(sin centro)' ? '' : $c['cc']] ?? null);
            $c['anterior'] = round($va, 2);
            $c['var'] = pctVar($c[$campoPrincipal], $va);
        }
    }
    unset($c);
    // Orden: primero los centros reales por resultado, al final "(sin centro)".
    uasort($porCentro, fn($a, $b) => [$a['cc'] === '(sin centro)', -$a['resultado']] <=> [$b['cc'] === '(sin centro)', -$b['resultado']]);
    usort($detalle, fn($a, $b) => [$a['cc'] === '(sin centro)', $a['cc'], $a['tipo'] === 'Gasto', $a['cuenta']] <=> [$b['cc'] === '(sin centro)', $b['cc'], $b['tipo'] === 'Gasto', $b['cuenta']]);

    $totIng = array_sum(array_column($porCentro, 'ingresos'));
    $totGas = array_sum(array_column($porCentro, 'gastos'));
    $totRes = $totIng - $totGas;
    $sinCentro = $porCentro['(sin centro)'] ?? null;
    $conMov = count(array_filter(array_keys($porCentro), fn($k) => $k !== '(sin centro)'));

    // ---- KPIs ----
    $antIng = $ant !== null ? array_sum(array_column($ant, 'ingresos')) : null;
    $antGas = $ant !== null ? array_sum(array_column($ant, 'gastos')) : null;
    if ($rc) compResultado($res, $rc);
    if ($p['cuentas'] !== 'gastos') {
        $res['kpis'][] = ['titulo' => 'Ingresos', 'valor' => $totIng, 'formato' => 'moneda', 'detalle' => 'cuentas de ingreso (I)', 'comparado' => $antIng, 'comp_id' => 'ingresos',
            'ayuda' => 'Lo cargado en las cuentas de ingreso del plan de cuentas (tipo I), con fecha de contabilización dentro del período. Incluye lo que llega por normas de reparto.', 'formula' => 'Ingresos = Haber − Debe · cuentas I'];
    }
    if ($p['cuentas'] !== 'ingresos') {
        $res['kpis'][] = ['titulo' => 'Gastos', 'valor' => $totGas, 'formato' => 'moneda', 'detalle' => 'cuentas de gasto (E)', 'comparado' => $antGas, 'inverso' => true, 'comp_id' => 'gastos',
            'ayuda' => 'Lo cargado en las cuentas de gasto del plan de cuentas (tipo E), con fecha de contabilización dentro del período. Incluye lo que llega por normas de reparto, según sus porcentajes.', 'formula' => 'Gastos = Debe − Haber · cuentas E'];
    }
    if ($p['cuentas'] === 'resultado') {
        $res['kpis'][] = ['titulo' => 'Resultado', 'valor' => $totRes, 'formato' => 'moneda', 'signo' => true,
            'detalle' => abs($totIng) > 0.005 ? 'margen ' . number_format($totRes * 100 / $totIng, 1, ',', '.') . ' %' : 'sin ingresos en el período',
            'comparado' => $ant !== null ? $antIng - $antGas : null, 'comp_id' => 'resultado',
            'ayuda' => 'Lo que queda de los ingresos después de los gastos. En verde si es ganancia, en rojo si es pérdida. El margen es el resultado sobre los ingresos.', 'formula' => 'Resultado = Ingresos − Gastos'];
    }
    $res['kpis'][] = ['titulo' => 'Centros con movimiento', 'valor' => $conMov, 'formato' => 'numero', 'total' => count($nombreCC),
        'detalle' => CC_NOMBRE_DIM[$p['dim']], 'ayuda' => 'Centros de costo de la dimensión que tuvieron ingresos o gastos en el período, sobre el total de centros definidos en SAP.'];

    if ($cuentasDesconocidas) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => count($cuentasDesconocidas) . ' cuenta(s) con movimientos no figuran en el plan de cuentas cacheado ('
            . implode(', ', array_slice(array_keys($cuentasDesconocidas), 0, 5)) . (count($cuentasDesconocidas) > 5 ? '…' : '') . '). Tocá "Actualizar" para releer el plan de cuentas.'];
    }
    if (!$porCentro) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No hay movimientos en cuentas de resultado para este período.'];
        return $res;
    }
    if ($sinCentro && (abs($sinCentro['ingresos']) + abs($sinCentro['gastos'])) > 0.005) {
        $partes = [];
        if ($p['cuentas'] !== 'gastos') $partes[] = 'ingresos $ ' . number_format($sinCentro['ingresos'], 2, ',', '.');
        if ($p['cuentas'] !== 'ingresos') $partes[] = 'gastos $ ' . number_format($sinCentro['gastos'], 2, ',', '.');
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'Hay movimientos sin centro de ' . CC_NOMBRE_DIM[$p['dim']]
            . ' (' . implode(' · ', $partes) . ', ' . number_format($sinCentro['lineas'], 0, ',', '.') . ' líneas). Se muestran como "(sin centro)" para que el total cierre con la contabilidad.',
            'explicacion' => 'Suele pasar con asientos manuales o documentos cargados sin la dimensión ' . CC_NOMBRE_DIM[$p['dim']] . '. Conviene completarla en SAP para que el informe por centro sea exacto.',
            'accion' => ['texto' => 'Ver esos asientos', 'tabla' => 'sin_centro', 'clave' => 'x', 'titulo' => 'Asientos sin centro de costo']];
    }

    // ---- En resumen ----
    $nomCC = [];
    $act = ['ingresos' => [], 'gastos' => [], 'resultado' => []];
    $antK = $ant !== null ? ['ingresos' => [], 'gastos' => [], 'resultado' => []] : null;
    foreach ($porCentro as $k => $c) {
        $nomCC[$k] = $k . ($c['nombre'] !== '' ? ' · ' . $c['nombre'] : '');
        foreach (['ingresos', 'gastos', 'resultado'] as $m) $act[$m][$k] = $c[$m];
    }
    if ($ant !== null) {
        foreach ($ant as $k => $a) {
            $kk = $k === '' ? '(sin centro)' : $k;
            $nomCC[$kk] = $nomCC[$kk] ?? ($kk . (isset($nombreCC[$k]) ? ' · ' . $nombreCC[$k] : ''));
            $antK['ingresos'][$kk] = $a['ingresos']; $antK['gastos'][$kk] = $a['gastos']; $antK['resultado'][$kk] = $a['ingresos'] - $a['gastos'];
        }
    }
    $items = [];
    if ($p['cuentas'] !== 'gastos') $items[] = fraseTotal('Los', 'ingresos', $totIng, $antIng, $act['ingresos'], $antK['ingresos'] ?? null, $nomCC, false, $rc, 'ingresos');
    if ($p['cuentas'] !== 'ingresos') $items[] = fraseTotal('Los', 'gastos', $totGas, $antGas, $act['gastos'], $antK['gastos'] ?? null, $nomCC, true, $rc, 'gastos');
    if ($p['cuentas'] === 'resultado') {
        $perd = array_filter($porCentro, fn($c) => $c['cc'] !== '(sin centro)' && $c['resultado'] < -0.005);
        uasort($perd, fn($a, $b) => $a['resultado'] <=> $b['resultado']);
        $margen = abs($totIng) > 0.005 ? $totRes * 100 / $totIng : null;
        $antRes = $ant !== null ? $antIng - $antGas : null;
        $t = ($totRes >= 0 ? 'El **resultado** fue **' . fmtCorto($totRes) . '**' : 'El período cerró con una **pérdida** de ' . marcaColor(fmtCorto(abs($totRes)), false))
            . ($margen !== null ? ' (margen **' . fmtPct($margen) . '**' . ($antRes !== null && abs((float)$antIng) > 0.005 ? ', en ' . $rc['etiqueta'] . ' fue ' . fmtPct($antRes * 100 / $antIng) : '') . ')' : '') . '.';
        if ($perd) {
            $peor = reset($perd);
            $t .= ' **' . count($perd) . ' de ' . $conMov . ' centros dieron pérdida**; el más afectado es **' . $nomCC[$peor['cc']] . '** (' . marcaColor(fmtCorto($peor['resultado']), false) . ').';
        } else {
            $t .= ' **Todos los centros dieron ganancia.**';
        }
        $items[] = ['tipo' => $antRes !== null ? ($totRes >= $antRes ? 'bien' : 'mal') : ($totRes >= 0 && !$perd ? 'bien' : 'alerta'), 'texto' => $t . ($rc ? ' {{kpi:resultado|Ver qué cambió}}' : '')];
        if ($antK) {
            $mejora = null; $md = 0.0;
            foreach ($act['resultado'] as $k => $v) {
                if ($k === '(sin centro)') continue;
                $d = $v - ($antK['resultado'][$k] ?? 0);
                if ($d > $md) { $md = $d; $mejora = $k; }
            }
            if ($mejora !== null) {
                $va = $antK['resultado'][$mejora] ?? 0;
                $items[] = ['tipo' => 'bien', 'texto' => 'El que más mejoró fue **' . $nomCC[$mejora] . '**: resultado de ' . marcaColor(fmtCorto($act['resultado'][$mejora]), $act['resultado'][$mejora] >= 0)
                    . ' contra ' . ($va < 0 ? 'una pérdida de ' . fmtCorto(abs($va)) : fmtCorto($va)) . ' en ' . $rc['etiqueta'] . '.'];
            }
        }
    }
    $res['resumen'] = resumenBloque($items, $rc, $p['desde'], $p['hasta']);

    // ---- Gráficos (top 12 centros) ----
    $top = array_slice(array_values(array_filter($porCentro, fn($c) => $c['cc'] !== '(sin centro)')), 0, 12);
    $etiqueta = fn($c) => $c['cc'] . ($c['nombre'] !== '' ? ' · ' . mb_strimwidth($c['nombre'], 0, 22, '…') : '');
    if ($p['cuentas'] === 'resultado') {
        $res['graficos'][] = ['id' => 'resultado', 'titulo' => 'Resultado por centro de costo', 'subtitulo' => count($top) < $conMov ? 'los ' . count($top) . ' principales' : '',
            'tipo' => 'horizontalBar', 'formato' => 'moneda', 'ancho' => 6,
            'labels' => array_map($etiqueta, $top),
            'series' => [['nombre' => 'Resultado', 'datos' => array_map(fn($c) => round($c['resultado'], 2), $top),
                'colores' => array_map(fn($c) => $c['resultado'] >= 0 ? '#16a34a' : '#dc2626', $top)]],
            'leyenda' => [['texto' => 'Ganancia', 'color' => '#16a34a'], ['texto' => 'Pérdida', 'color' => '#dc2626']]];
        $res['graficos'][] = ['id' => 'ing_gas', 'titulo' => 'Ingresos y gastos por centro', 'tipo' => 'horizontalBar', 'formato' => 'moneda', 'ancho' => 6,
            'labels' => array_map($etiqueta, $top),
            'series' => [
                ['nombre' => 'Ingresos', 'datos' => array_map(fn($c) => round($c['ingresos'], 2), $top), 'color' => '#0e7490'],
                ['nombre' => 'Gastos', 'datos' => array_map(fn($c) => round($c['gastos'], 2), $top), 'color' => '#d97706'],
            ]];
    } else {
        $campo = $p['cuentas'] === 'ingresos' ? 'ingresos' : 'gastos';
        usort($top, fn($a, $b) => $b[$campo] <=> $a[$campo]);
        $res['graficos'][] = ['id' => $campo, 'titulo' => ucfirst($campo) . ' por centro de costo', 'tipo' => 'horizontalBar', 'formato' => 'moneda', 'ancho' => 12,
            'labels' => array_map($etiqueta, $top),
            'series' => [['nombre' => ucfirst($campo), 'datos' => array_map(fn($c) => round($c[$campo], 2), $top), 'color' => $campo === 'ingresos' ? '#0e7490' : '#d97706']]];
    }

    // ---- Tablas ----
    $colsResumen = [['clave' => 'cc', 'titulo' => 'Centro', 'tipo' => 'codigo'], ['clave' => 'nombre', 'titulo' => 'Nombre']];
    if ($p['cuentas'] !== 'gastos') $colsResumen[] = ['clave' => 'ingresos', 'titulo' => 'Ingresos', 'tipo' => 'moneda', 'total' => true];
    if ($p['cuentas'] !== 'ingresos') $colsResumen[] = ['clave' => 'gastos', 'titulo' => 'Gastos', 'tipo' => 'moneda', 'total' => true];
    if ($p['cuentas'] === 'resultado') {
        $colsResumen[] = ['clave' => 'resultado', 'titulo' => 'Resultado', 'tipo' => 'moneda', 'total' => true, 'destacar' => true];
        $colsResumen[] = ['clave' => 'margen', 'titulo' => 'Margen', 'tipo' => 'porcentaje', 'estilo' => 'margen'];
    } else {
        $colsResumen[count($colsResumen) - 1]['destacar'] = true;
    }
    if ($ant !== null) {
        $nomCampo = ['resultado' => 'Resultado', 'ingresos' => 'Ingresos', 'gastos' => 'Gastos'][$p['cuentas']];
        $colsResumen[] = ['clave' => 'anterior', 'titulo' => $nomCampo . ' ' . $rc['etiqueta'], 'tipo' => 'moneda', 'total' => true, 'ayuda' => 'Mismo concepto en el período comparado'];
        $colsResumen[] = ['clave' => 'var', 'titulo' => 'Var.', 'tipo' => 'variacion', 'inverso' => $p['cuentas'] === 'gastos', 'ayuda' => 'Variación contra ' . $rc['etiqueta']];
    }
    $colsResumen[] = ['clave' => 'lineas', 'titulo' => 'Líneas', 'tipo' => 'numero', 'total' => true];
    $res['tablas'][] = ['id' => 'resumen', 'titulo' => 'Resumen por centro de costo · ' . CC_NOMBRE_DIM[$p['dim']], 'filas' => array_values($porCentro), 'columnas' => $colsResumen,
        'detalle' => ['clave' => 'cc', 'titulo' => 'Ver las líneas de asiento del centro']];

    $res['tablas'][] = ['id' => 'detalle', 'titulo' => 'Detalle por centro y cuenta', 'colapsada' => true, 'filas' => $detalle, 'columnas' => [
        ['clave' => 'cc', 'titulo' => 'Centro', 'tipo' => 'codigo'],
        ['clave' => 'nombre_cc', 'titulo' => 'Nombre del centro'],
        ['clave' => 'cuenta', 'titulo' => 'Cuenta', 'tipo' => 'codigo'],
        ['clave' => 'nombre_cuenta', 'titulo' => 'Nombre de la cuenta'],
        ['clave' => 'tipo', 'titulo' => 'Tipo'],
        ['clave' => 'debe', 'titulo' => 'Debe', 'tipo' => 'moneda', 'total' => true],
        ['clave' => 'haber', 'titulo' => 'Haber', 'tipo' => 'moneda', 'total' => true],
        ['clave' => 'saldo', 'titulo' => 'Saldo', 'tipo' => 'moneda'],
    ]];
    return $res;
});
