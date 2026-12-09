<?php
/* ==============================================================
   resumen_contabilidad_ajax.php — Informe de resumen de contabilidad
   de costos (réplica de SAP B1, Finanzas › Contabilidad de costos).

   Matriz: filas = grupos de cuentas (cuenta madre del plan de cuentas)
   o cuentas de resultado; columnas = centros de costo de la dimensión
   elegida + Total. Secciones Ingresos y Gastos con su subtotal y, al
   pie, el Resultado por centro.

     Ingresos = haber − debe (cuentas I) · Gastos = debe − haber (cuentas E)

   Usa la MISMA consulta de movimientos que el Informe de centro de
   costos (ccMovimientos en funciones.php) y los mismos maestros
   cacheados (/ProfitCenters, /ChartOfAccounts).

   Los importes de normas que reparten entre varios centros se
   distribuyen según sus porcentajes (ccDistribuir), como en SAP.

   Pasos: centros · cuentas · normas · comparacion · matriz
   detalle: clic en una fila (cuenta o grupo) o en un centro → líneas de asiento.
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = ajaxReporteInicio('cc_resumen_contabilidad');

$bloque = (string)($_POST['bloque'] ?? '');
$dim = (string)($_POST['dim'] ?? '1');
$nivel = (string)($_POST['nivel'] ?? 'grupo');
$comp = (string)($_POST['comp'] ?? '');
$clave = (string)($_POST['clave'] ?? '');
$tabla = (string)($_POST['tabla'] ?? '');
$kpi = (string)($_POST['kpi'] ?? '');
if (!in_array($bloque, ['centros', 'cuentas', 'normas', 'comparacion', 'matriz', 'detalle', 'comparar'], true) || !in_array($dim, ['1', '2'], true)
    || !in_array($nivel, ['grupo', 'cuenta'], true) || !in_array($comp, ['', 'anterior', 'anio'], true)
    || ($bloque === 'comparar' && !in_array($kpi, ['ingresos', 'gastos', 'resultado'], true))
    || ($bloque === 'detalle' && (!preg_match('/^[A-Za-z0-9_.\- ]{1,50}$/', $clave) || !in_array($tabla, ['matriz', 'centros', 'sin_centro'], true)))) {
    responderJson(['ok' => false, 'error' => 'Parámetros inválidos.'], 422);
}
try {
    [$desde, $hasta] = validarRango($_POST['desde'] ?? '', $_POST['hasta'] ?? '');
} catch (InvalidArgumentException $ex) {
    responderJson(['ok' => false, 'error' => $ex->getMessage()], 422);
}
$forzar = ($_POST['forzar'] ?? '0') === '1';
$params = ['desde' => $desde, 'hasta' => $hasta, 'dim' => $dim, 'nivel' => $nivel, 'comp' => $comp, 'bloque' => $bloque];
if ($bloque === 'detalle') { $params['clave'] = $clave; $params['tabla'] = $tabla; }
if ($bloque === 'comparar') $params['kpi'] = $kpi;

reporteEjecutar('cc_resumen_contabilidad', $params, $usuario, $forzar, in_array($bloque, ['matriz', 'detalle', 'comparar'], true) ? null : 0, function (array $p) {
    $res = ['kpis' => [], 'avisos' => [], 'graficos' => [], 'tablas' => []];

    if ($p['bloque'] === 'centros') {
        $res['avisos'][] = ['tipo' => 'info', 'texto' => count(ccNombresCentros($p['dim'])) . ' centros de ' . CC_NOMBRE_DIM[$p['dim']]];
        return $res;
    }
    if ($p['bloque'] === 'cuentas') {
        $res['avisos'][] = ['tipo' => 'info', 'texto' => count(array_filter(sapPlanCuentas(), fn($c) => $c['tipo'] !== 'N')) . ' cuentas de resultado'];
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
        return ccCompPanel($p['dim'], $p['desde'], $p['hasta'], $rc, $p['kpi'], ucfirst($p['kpi']));
    }

    $nombreCC = ccNombresCentros($p['dim']);
    $plan = sapPlanCuentas();
    $SIN = '(sin centro)';

    // Grupo de una cuenta = su cuenta madre en el plan (si no tiene, la cuenta misma).
    $grupoDe = function (string $cuenta) use ($plan): string {
        $padre = $plan[$cuenta]['padre'] ?? '';
        return $padre !== '' ? $padre : $cuenta;
    };

    if ($p['bloque'] === 'detalle' && $p['tabla'] === 'sin_centro') {
        return ccPanelSinCentro($p['dim'], $p['desde'], $p['hasta']);
    }

    if ($p['bloque'] === 'detalle') {
        $periodo = date('d/m/Y', strtotime($p['desde'])) . ' – ' . date('d/m/Y', strtotime($p['hasta']));
        if ($p['tabla'] === 'centros') {
            // Un centro: sus líneas + lo que le llega por normas que reparten.
            $partes = [['lineas' => ccLineasCodigo($p['dim'], $p['clave'], $p['desde'], $p['hasta']), 'fraccion' => 1.0, 'norma' => '', 'centro' => $p['clave']]];
            foreach (ccNormasHacia($p['dim'], $p['clave'], $p['desde'], $p['hasta']) as $norma => $fr) {
                $partes[] = ['lineas' => ccLineasCodigo($p['dim'], $norma, $p['desde'], $p['hasta']), 'fraccion' => $fr, 'norma' => $norma, 'centro' => $p['clave']];
            }
            $det = ccPanelAsientos($partes, $p['dim']);
            $det['titulo'] = $p['clave'] . (isset($nombreCC[$p['clave']]) ? ' · ' . $nombreCC[$p['clave']] : '');
            $det['subtitulo'] = CC_NOMBRE_DIM[$p['dim']] . ' · ' . $periodo;
            return $det;
        }
        // Una fila de la matriz: la cuenta, o las cuentas del grupo con movimiento en el período.
        $ctas = [$p['clave']];
        if ($p['nivel'] === 'grupo') {
            $ctas = [];
            foreach (ccMovimientosCache($p['dim'], $p['desde'], $p['hasta'], false) as $f) {
                $c = (string)($f['cuenta'] ?? '');
                if (($plan[$c]['tipo'] ?? 'N') !== 'N' && $grupoDe($c) === $p['clave']) $ctas[$c] = $c;
            }
            $ctas = array_values($ctas);
        }
        $avisos = [];
        if (count($ctas) > 25) {
            $avisos[] = ['tipo' => 'warning', 'texto' => 'El grupo tiene ' . count($ctas) . ' cuentas con movimiento: se muestran las 25 primeras. Elegí "Por cuenta" para ver cada una.'];
            $ctas = array_slice($ctas, 0, 25);
        }
        $normas = ccNormasDim($p['dim'], $p['desde'], $p['hasta']);
        $partes = [];
        foreach ($ctas as $c) {
            $directas = [];
            foreach (ccLineasCuenta($p['dim'], $c, $p['desde'], $p['hasta']) as $l) {
                $cod = trim((string)($l['cc'] ?? ''));
                $n = $normas[$cod] ?? null;
                if ($cod === '' || $n === null || $n['directa']) { $directas[] = $l; continue; }
                foreach ($n['centros'] as $centro => $fr) {
                    $partes[] = ['lineas' => [$l], 'fraccion' => $fr, 'norma' => $cod, 'centro' => $centro];
                }
            }
            $partes[] = ['lineas' => $directas, 'fraccion' => 1.0, 'norma' => '', 'centro' => ''];
        }
        $det = ccPanelAsientos($partes, $p['dim'], 'resultado', true);
        $det['avisos'] = array_merge($avisos, $det['avisos']);
        $det['titulo'] = $p['clave'] . ' · ' . (($plan[$p['clave']]['nombre'] ?? '') !== '' ? $plan[$p['clave']]['nombre'] : 'Cuenta ' . $p['clave']);
        $det['subtitulo'] = ($p['nivel'] === 'grupo' ? 'Grupo de cuentas (' . count($ctas) . ' con movimiento)' : 'Cuenta') . ' · ' . CC_NOMBRE_DIM[$p['dim']] . ' · ' . $periodo;
        return $det;
    }

    // ---- Acumular: [tipo][clave][centro] = saldo ----
    $matriz = ['I' => [], 'E' => []];
    $gastosPorGrupo = [];      // para el gráfico (siempre por grupo)
    $centros = [];
    $desconocidas = [];
    $dist = ccDistribuir(ccMovimientosCache($p['dim'], $p['desde'], $p['hasta']), $p['dim'], $p['desde'], $p['hasta']);
    // Período comparado: total por fila (cuenta o grupo), por tipo.
    $antClave = null;
    if ($rc) {
        $antClave = ['I' => [], 'E' => []];
        foreach (ccTotales(ccMovimientosCache($p['dim'], $rc['desde'], $rc['hasta'], false), $p['dim'], $rc['desde'], $rc['hasta'])['cuentas'] as $c => $porCc) {
            $t = $plan[$c]['tipo'] ?? 'N';
            if ($t === 'N') continue;
            $k = $p['nivel'] === 'grupo' ? $grupoDe((string)$c) : (string)$c;
            $antClave[$t][$k] = ($antClave[$t][$k] ?? 0) + array_sum($porCc);
        }
    }
    if ($aviso = ccAvisoRepartos($dist['repartos'])) $res['avisos'][] = $aviso;
    foreach ($dist['filas'] as $f) {
        $cuenta = (string)($f['cuenta'] ?? '');
        if (!isset($plan[$cuenta])) { $desconocidas[$cuenta] = true; continue; }
        $tipo = $plan[$cuenta]['tipo'];
        if ($tipo === 'N') continue;
        $cc = trim((string)($f['cc'] ?? '')) !== '' ? trim((string)$f['cc']) : $SIN;
        $saldo = $tipo === 'I' ? (float)$f['haber'] - (float)$f['debe'] : (float)$f['debe'] - (float)$f['haber'];
        $clave = $p['nivel'] === 'grupo' ? $grupoDe($cuenta) : $cuenta;

        $matriz[$tipo][$clave][$cc] = ($matriz[$tipo][$clave][$cc] ?? 0) + $saldo;
        $centros[$cc] = true;
        if ($tipo === 'E') {
            $g = $grupoDe($cuenta);
            $gastosPorGrupo[$g][$cc] = ($gastosPorGrupo[$g][$cc] ?? 0) + $saldo;
        }
    }

    if (!$centros) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No hay movimientos en cuentas de resultado para este período.'];
        return $res;
    }
    if ($desconocidas) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => count($desconocidas) . ' cuenta(s) con movimientos no figuran en el plan de cuentas cacheado ('
            . implode(', ', array_slice(array_keys($desconocidas), 0, 5)) . (count($desconocidas) > 5 ? '…' : '') . '). Tocá "Actualizar" para releer el plan de cuentas.'];
    }

    // Columnas: centros por código, "(sin centro)" al final.
    $listaCentros = array_keys($centros);
    usort($listaCentros, fn($a, $b) => [$a === $SIN, $a] <=> [$b === $SIN, $b]);
    $colDe = [];
    foreach ($listaCentros as $i => $cc) {
        $colDe[$cc] = 'c' . $i;
    }

    $nombreCuenta = fn(string $clave) => $clave . ' · ' . (($plan[$clave]['nombre'] ?? '') !== '' ? $plan[$clave]['nombre'] : 'Cuenta ' . $clave);
    $armarFila = function (string $concepto, array $valores, string $clase = '', ?float $anterior = null, string $clave = '', bool $inverso = false) use ($listaCentros, $colDe, $rc) {
        $fila = ['concepto' => $concepto];
        if ($clase !== '') $fila['_clase'] = $clase;
        if ($clave !== '') $fila['_det'] = $clave;
        $total = 0.0;
        foreach ($listaCentros as $cc) {
            $v = $valores[$cc] ?? null;
            $fila[$colDe[$cc]] = $v === null ? null : round($v, 2);
            $total += (float)$v;
        }
        $fila['total'] = round($total, 2);
        if ($rc) {
            $fila['anterior'] = round((float)$anterior, 2);
            $fila['var'] = pctVar($total, (float)$anterior);
            // En gastos, que suban es malo: el visor lo pinta al revés.
            if ($inverso) $fila['_var_inv'] = 1;
        }
        return $fila;
    };

    // ---- Filas de la matriz ----
    $filas = [];
    $subtotal = ['I' => [], 'E' => []];
    foreach (['I' => 'Ingresos', 'E' => 'Gastos'] as $tipo => $titulo) {
        $filas[] = ['concepto' => $titulo, '_clase' => 'seccion'];
        $claves = $matriz[$tipo];
        uasort($claves, fn($a, $b) => array_sum($b) <=> array_sum($a));
        foreach ($claves as $clave => $vals) {
            $filas[] = $armarFila($nombreCuenta((string)$clave), $vals, '', $antClave[$tipo][$clave] ?? 0.0, (string)$clave, $tipo === 'E');
            foreach ($vals as $cc => $v) {
                $subtotal[$tipo][$cc] = ($subtotal[$tipo][$cc] ?? 0) + $v;
            }
        }
        if (!$claves) {
            $filas[] = ['concepto' => 'Sin movimientos', 'total' => null];
        }
        $filas[] = $armarFila('Total ' . mb_strtolower($titulo), $subtotal[$tipo], 'subtotal', $antClave ? array_sum($antClave[$tipo]) : null, '', $tipo === 'E');
    }
    $resultado = [];
    foreach ($listaCentros as $cc) {
        $resultado[$cc] = ($subtotal['I'][$cc] ?? 0) - ($subtotal['E'][$cc] ?? 0);
    }
    $filas[] = $armarFila('Resultado (ingresos − gastos)', $resultado, 'total', $antClave ? array_sum($antClave['I']) - array_sum($antClave['E']) : null);

    // ---- KPIs ----
    $totIng = array_sum($subtotal['I']);
    $totGas = array_sum($subtotal['E']);
    $totRes = $totIng - $totGas;
    $antIng = $antClave ? array_sum($antClave['I']) : null;
    $antGas = $antClave ? array_sum($antClave['E']) : null;
    if ($rc) compResultado($res, $rc);
    $res['kpis'][] = ['titulo' => 'Ingresos', 'valor' => $totIng, 'formato' => 'moneda', 'detalle' => count($matriz['I']) . ($p['nivel'] === 'grupo' ? ' grupos' : ' cuentas'), 'comparado' => $antIng, 'comp_id' => 'ingresos',
        'ayuda' => 'Lo cargado en las cuentas de ingreso (tipo I) en el período, sumando todos los centros de la dimensión.', 'formula' => 'Ingresos = Haber − Debe · cuentas I'];
    $res['kpis'][] = ['titulo' => 'Gastos', 'valor' => $totGas, 'formato' => 'moneda', 'detalle' => count($matriz['E']) . ($p['nivel'] === 'grupo' ? ' grupos' : ' cuentas'), 'comparado' => $antGas, 'inverso' => true, 'comp_id' => 'gastos',
        'ayuda' => 'Lo cargado en las cuentas de gasto (tipo E) en el período, sumando todos los centros de la dimensión.', 'formula' => 'Gastos = Debe − Haber · cuentas E'];
    $res['kpis'][] = ['titulo' => 'Resultado', 'valor' => $totRes, 'formato' => 'moneda', 'signo' => true,
        'detalle' => abs($totIng) > 0.005 ? 'margen ' . number_format($totRes * 100 / $totIng, 1, ',', '.') . ' %' : 'sin ingresos en el período',
        'comparado' => $antClave ? $antIng - $antGas : null, 'comp_id' => 'resultado',
        'ayuda' => 'Ingresos menos gastos. Es la última fila de la matriz, por centro y en total.', 'formula' => 'Resultado = Ingresos − Gastos'];
    $res['kpis'][] = ['titulo' => 'Centros con movimiento', 'valor' => count(array_diff($listaCentros, [$SIN])), 'total' => count($nombreCC), 'formato' => 'numero', 'detalle' => CC_NOMBRE_DIM[$p['dim']],
        'ayuda' => 'Centros de la dimensión con ingresos o gastos en el período, sobre el total definido en SAP.'];

    // ---- Aviso: movimientos sin centro (con acceso a esos asientos) ----
    if (isset($centros[$SIN])) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'Hay movimientos sin centro de ' . CC_NOMBRE_DIM[$p['dim']] . ' (ingresos ' . fmtCorto($subtotal['I'][$SIN] ?? 0)
            . ' · gastos ' . fmtCorto($subtotal['E'][$SIN] ?? 0) . '). Están en la columna "(sin centro)" para que el total cierre con la contabilidad.',
            'explicacion' => 'Suele pasar con asientos manuales o documentos cargados sin la dimensión. Conviene completarla en SAP.',
            'accion' => ['texto' => 'Ver esos asientos', 'tabla' => 'sin_centro', 'clave' => 'x', 'titulo' => 'Asientos sin centro de costo']];
    }

    // ---- En resumen ----
    $nomClave = [];
    foreach (['I', 'E'] as $t) {
        foreach (array_merge(array_keys($matriz[$t]), array_keys($antClave[$t] ?? [])) as $k) $nomClave[$t][(string)$k] = $nombreCuenta((string)$k);
    }
    $sumas = fn(array $m) => array_map(fn($v) => array_sum($v), $m);
    $items = [
        fraseTotal('Los', 'ingresos', $totIng, $antIng, $sumas($matriz['I']), $antClave['I'] ?? null, $nomClave['I'] ?? [], false, $rc, 'ingresos'),
        fraseTotal('Los', 'gastos', $totGas, $antGas, $sumas($matriz['E']), $antClave['E'] ?? null, $nomClave['E'] ?? [], true, $rc, 'gastos'),
    ];
    $perd = array_filter($resultado, fn($v, $cc) => $cc !== $SIN && $v < -0.005, ARRAY_FILTER_USE_BOTH);
    asort($perd);
    $antRes = $antClave ? $antIng - $antGas : null;
    $t = ($totRes >= 0 ? 'El **resultado** fue **' . fmtCorto($totRes) . '**' : 'El período cerró con una **pérdida** de ' . marcaColor(fmtCorto(abs($totRes)), false))
        . (abs($totIng) > 0.005 ? ' (margen **' . fmtPct($totRes * 100 / $totIng) . '**' . ($antRes !== null && abs((float)$antIng) > 0.005 ? ', en ' . $rc['etiqueta'] . ' fue ' . fmtPct($antRes * 100 / $antIng) : '') . ')' : '') . '.';
    if ($perd) {
        $peor = array_key_first($perd);
        $t .= ' **' . count($perd) . ' de ' . count(array_diff($listaCentros, [$SIN])) . ' centros dieron pérdida**; el más afectado es **' . $peor . (isset($nombreCC[$peor]) ? ' · ' . $nombreCC[$peor] : '') . '** (' . marcaColor(fmtCorto($perd[$peor]), false) . ').';
    }
    $items[] = ['tipo' => $antRes !== null ? ($totRes >= $antRes ? 'bien' : 'mal') : ($perd ? 'alerta' : 'bien'), 'texto' => $t . ($rc ? ' {{kpi:resultado|Ver qué cambió}}' : '')];
    $res['resumen'] = resumenBloque($items, $rc, $p['desde'], $p['hasta']);

    // ---- Gráfico: composición de los gastos por centro (6 grupos principales + Otros) ----
    if ($gastosPorGrupo) {
        uasort($gastosPorGrupo, fn($a, $b) => array_sum($b) <=> array_sum($a));
        $principales = array_slice($gastosPorGrupo, 0, 6, true);
        $otros = array_slice($gastosPorGrupo, 6, null, true);
        $gastoCentro = [];
        foreach ($gastosPorGrupo as $vals) {
            foreach ($vals as $cc => $v) $gastoCentro[$cc] = ($gastoCentro[$cc] ?? 0) + $v;
        }
        arsort($gastoCentro);
        $ccGraf = array_slice(array_keys($gastoCentro), 0, 12);
        $paleta = ['#742472', '#0e7490', '#d97706', '#4f46e5', '#059669', '#be185d'];
        $series = [];
        $i = 0;
        foreach ($principales as $g => $vals) {
            $series[] = ['nombre' => mb_strimwidth(($plan[$g]['nombre'] ?? '') !== '' ? $plan[$g]['nombre'] : $g, 0, 28, '…'),
                'datos' => array_map(fn($cc) => round($vals[$cc] ?? 0, 2), $ccGraf), 'color' => $paleta[$i++ % 6]];
        }
        if ($otros) {
            $series[] = ['nombre' => 'Otros', 'color' => '#cfd4db', 'datos' => array_map(function ($cc) use ($otros) {
                $s = 0.0;
                foreach ($otros as $vals) $s += $vals[$cc] ?? 0;
                return round($s, 2);
            }, $ccGraf)];
        }
        $res['graficos'][] = ['id' => 'composicion', 'titulo' => 'Composición de los gastos por centro', 'subtitulo' => 'por grupo de cuentas',
            'tipo' => 'horizontalBar', 'apilado' => true, 'formato' => 'moneda', 'ancho' => 12,
            'labels' => array_map(fn($cc) => $cc . (isset($nombreCC[$cc]) ? ' · ' . mb_strimwidth($nombreCC[$cc], 0, 22, '…') : ''), $ccGraf),
            'series' => $series];
    }

    // ---- Tabla matriz ----
    $columnas = [['clave' => 'concepto', 'titulo' => $p['nivel'] === 'grupo' ? 'Grupo de cuentas' : 'Cuenta']];
    foreach ($listaCentros as $cc) {
        $columnas[] = ['clave' => $colDe[$cc], 'titulo' => $cc, 'ayuda' => $nombreCC[$cc] ?? ($cc === $SIN ? 'Asientos sin centro de costo' : ''), 'tipo' => 'moneda'];
    }
    $columnas[] = ['clave' => 'total', 'titulo' => 'Total', 'tipo' => 'moneda', 'destacar' => true];
    if ($rc) {
        $columnas[] = ['clave' => 'anterior', 'titulo' => 'Total ' . $rc['etiqueta'], 'tipo' => 'moneda', 'ayuda' => 'Total del período comparado'];
        $columnas[] = ['clave' => 'var', 'titulo' => 'Var.', 'tipo' => 'variacion', 'ayuda' => 'Variación contra ' . $rc['etiqueta'] . ' (en gastos, subir es negativo)'];
    }
    $res['tablas'][] = ['id' => 'matriz', 'titulo' => 'Resumen por ' . ($p['nivel'] === 'grupo' ? 'grupo de cuentas' : 'cuenta') . ' y centro · ' . CC_NOMBRE_DIM[$p['dim']],
        'subtitulo' => count($listaCentros) . ' centros', 'clase' => 'matriz', 'opciones' => ['paginar' => false, 'ordenar' => false],
        'filas' => $filas, 'columnas' => $columnas, 'detalle' => ['clave' => '_det', 'titulo' => 'Ver las líneas de asiento']];

    // Referencia de los códigos de las columnas.
    $ref = [];
    foreach ($listaCentros as $cc) {
        $ref[] = ['cc' => $cc, 'nombre' => $nombreCC[$cc] ?? ($cc === $SIN ? 'Asientos sin centro de costo' : ''),
            'ingresos' => round($subtotal['I'][$cc] ?? 0, 2), 'gastos' => round($subtotal['E'][$cc] ?? 0, 2), 'resultado' => round($resultado[$cc], 2)]
            + ($cc === $SIN ? ['_sin_det' => 1] : []);
    }
    $res['tablas'][] = ['id' => 'centros', 'titulo' => 'Centros de costo', 'colapsada' => true, 'filas' => $ref, 'columnas' => [
        ['clave' => 'cc', 'titulo' => 'Centro', 'tipo' => 'codigo'],
        ['clave' => 'nombre', 'titulo' => 'Nombre'],
        ['clave' => 'ingresos', 'titulo' => 'Ingresos', 'tipo' => 'moneda', 'total' => true],
        ['clave' => 'gastos', 'titulo' => 'Gastos', 'tipo' => 'moneda', 'total' => true],
        ['clave' => 'resultado', 'titulo' => 'Resultado', 'tipo' => 'moneda', 'total' => true, 'destacar' => true],
    ], 'detalle' => ['clave' => 'cc', 'titulo' => 'Ver las líneas de asiento del centro']];
    return $res;
});
