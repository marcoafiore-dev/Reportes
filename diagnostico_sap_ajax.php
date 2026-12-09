<?php
/* ==============================================================
   diagnostico_sap_ajax.php — prueba de punta a punta contra SAP.

   Se ejecuta POR BLOQUES (parámetro "bloque"): cada uno es un request
   corto, porque el Service Layer tarda ~10 s por pedido y en un solo
   request IIS lo cortaba (HTTP 500). La vista los pide en orden y va
   mostrando cada resultado (ver 'bloques' en diagnostico_sap.php).

   Bloques:
     conexion     login a SAP + datos del servidor
     dimensiones  /Dimensions        (tabla ODIM; SQLQueries no la permite)
     centros      /ProfitCenters     (tabla OPRC)
     normas       /DistributionRules (tablas OOCR + OCR1)
     uso          qué dimensiones se usan en los asientos (JDT1, SQLQueries)
     movimientos  movimientos del período por centro de costo (JDT1)
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = ajaxReporteInicio('diagnostico_sap');

$bloques = ['conexion', 'dimensiones', 'centros', 'normas', 'uso', 'movimientos'];
$bloque = (string)($_POST['bloque'] ?? '');
if (!in_array($bloque, $bloques, true)) {
    responderJson(['ok' => false, 'error' => 'Bloque inválido.'], 422);
}
try {
    [$desde, $hasta] = validarRango($_POST['desde'] ?? '', $_POST['hasta'] ?? '');
} catch (InvalidArgumentException $ex) {
    responderJson(['ok' => false, 'error' => $ex->getMessage()], 422);
}
$forzar = ($_POST['forzar'] ?? '0') === '1';

// Dimensiones: [n => ['nombre' => 'Unidad Negocio', 'activa' => bool]] (si no se pueden leer, vacío).
function infoDims(): array {
    static $info = null;
    if ($info === null) {
        $info = [];
        try {
            foreach (sapDimensiones() as $d) {
                $nom = trim($d['descripcion'] !== '' ? $d['descripcion'] : $d['nombre']);
                $info[$d['dimension']] = ['nombre' => mb_strtoupper(mb_substr($nom, 0, 1)) . mb_strtolower(mb_substr($nom, 1)), 'activa' => $d['activa'] === 'Y'];
            }
        } catch (Throwable $t) {
        }
    }
    return $info;
}

// "Dim 1 · Unidad Negocio" / "Dim 3 · inactiva"
function etiquetaDim(int $n): string {
    $d = infoDims()[$n] ?? null;
    if ($d && !$d['activa']) return "Dim $n · inactiva";
    return "Dim $n" . ($d && $d['nombre'] !== '' ? ' · ' . $d['nombre'] : '');
}

// Color de la barra de cada dimensión: Dim 1 violeta, Dim 2 verde azulado, inactivas gris.
function colorDim(int $n): string {
    $d = infoDims()[$n] ?? null;
    if ($d && !$d['activa']) return '#cfd4db';
    return [1 => '#742472', 2 => '#0e7490'][$n] ?? '#64748b';
}

function leyendaDims(): array {
    $l = [];
    foreach (infoDims() as $n => $d) {
        if ($d['activa']) $l[] = ['texto' => $d['nombre'] ?: "Dim $n", 'color' => colorDim($n)];
    }
    $l[] = ['texto' => 'Inactiva', 'color' => '#cfd4db'];
    return $l;
}

// ttl 0: el diagnóstico siempre consulta en vivo (los maestros igual quedan cacheados unas horas).
reporteEjecutar('diagnostico_sap', ['desde' => $desde, 'hasta' => $hasta, 'bloque' => $bloque], $usuario, $forzar, 0, function (array $p) {
    $res = ['kpis' => [], 'avisos' => [], 'graficos' => [], 'tablas' => []];
    $params = ['desde' => sapFecha($p['desde']), 'hasta' => sapFecha($p['hasta'])];

    switch ($p['bloque']) {
        case 'conexion':
            $t = microtime(true);
            sapLogin();
            $ms = (int)round((microtime(true) - $t) * 1000);
            $res['kpis'][] = ['titulo' => 'Base SAP', 'valor' => SAP_SL_COMPANYDB, 'formato' => 'texto',
                'etiqueta' => ['texto' => SAP_ENTORNO === 'prod' ? 'PROD' : 'TEST', 'tipo' => SAP_ENTORNO === 'prod' ? 'prod' : 'test'],
                'detalle' => 'login ' . ($ms < 50 ? 'reutilizado' : number_format($ms / 1000, 1, ',', '') . ' s')];
            if (empty($GLOBALS['rpt_limite_tiempo_ok'])) {
                $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'El hosting no permite ampliar el tiempo máximo de ejecución (max_execution_time = '
                    . ini_get('max_execution_time') . ' s). Conviene subirlo a 300 en Plesk › Configuración de PHP.'];
            }
            $res['avisos'][] = ['tipo' => 'info', 'texto' => 'PHP ' . PHP_VERSION . ' · ' . str_replace('Microsoft-', '', (string)($_SERVER['SERVER_SOFTWARE'] ?? '')) . ' · límite ' . ini_get('max_execution_time') . ' s'];
            break;

        case 'dimensiones':
            $dims = sapDimensiones();
            $activas = array_filter($dims, fn($d) => $d['activa'] === 'Y');
            $res['kpis'][] = ['titulo' => 'Dimensiones activas', 'valor' => count($activas), 'total' => count($dims), 'formato' => 'numero',
                'detalle' => implode(' · ', array_map(fn($d) => infoDims()[$d['dimension']]['nombre'] ?? $d['nombre'], $activas))];
            $res['tablas'][] = ['id' => 'dimensiones', 'titulo' => 'Dimensiones', 'filas' => $dims, 'columnas' => [
                ['clave' => 'dimension', 'titulo' => 'Dimensión', 'tipo' => 'dimension'],
                ['clave' => 'nombre', 'titulo' => 'Nombre'],
                ['clave' => 'descripcion', 'titulo' => 'Descripción'],
                ['clave' => 'activa', 'titulo' => 'Estado', 'tipo' => 'badge', 'si' => 'Activa', 'no' => 'Inactiva'],
            ]];
            break;

        case 'centros':
            $ccs = sapCentrosCosto();
            $porDim = array_fill(1, 5, 0);
            foreach ($ccs as $c) {
                $porDim[$c['dimension']] = ($porDim[$c['dimension']] ?? 0) + 1;
            }
            ksort($porDim);
            $act = count(array_filter($ccs, fn($c) => $c['activo'] === 'Y'));
            $res['kpis'][] = ['titulo' => 'Centros de costo', 'valor' => count($ccs), 'formato' => 'numero',
                'detalle' => $act . ' activos' . (count($ccs) - $act ? ' · ' . (count($ccs) - $act) . ' inactivo' . (count($ccs) - $act > 1 ? 's' : '') : '')];
            $res['graficos'][] = ['id' => 'cc_por_dim', 'titulo' => 'Centros de costo por dimensión', 'subtitulo' => count($ccs) . ' centros', 'tipo' => 'horizontalBar', 'formato' => 'numero', 'ancho' => 6,
                'labels' => array_map('etiquetaDim', array_keys($porDim)),
                'series' => [['nombre' => 'Centros de costo', 'datos' => array_values($porDim), 'colores' => array_map('colorDim', array_keys($porDim))]],
                'leyenda' => leyendaDims()];
            $res['tablas'][] = ['id' => 'centros', 'titulo' => 'Centros de costo', 'filas' => $ccs, 'columnas' => [
                ['clave' => 'codigo', 'titulo' => 'Código', 'tipo' => 'codigo'],
                ['clave' => 'nombre', 'titulo' => 'Nombre'],
                ['clave' => 'dimension', 'titulo' => 'Dimensión', 'tipo' => 'dimension'],
                ['clave' => 'activo', 'titulo' => 'Estado', 'tipo' => 'badge', 'si' => 'Activo', 'no' => 'Inactivo'],
                ['clave' => 'vigente_desde', 'titulo' => 'Vigente desde', 'tipo' => 'fecha'],
                ['clave' => 'vigente_hasta', 'titulo' => 'Vigente hasta', 'tipo' => 'fecha'],
            ]];
            break;

        case 'normas':
            $normas = sapNormasReparto();
            $filas = array_map(fn($n) => [
                'dimension' => $n['dimension'], 'codigo' => $n['codigo'], 'nombre' => $n['nombre'], 'directa' => $n['directa'],
                'activa' => $n['activa'], 'total' => $n['total'],
                'centros' => implode(', ', array_map(fn($l) => $l['centro'] . ($n['total'] > 0 ? ' ' . round($l['valor'] * 100 / $n['total'], 1) . '%' : ''), $n['lineas'])),
            ], $normas);
            $ind = count(array_filter($normas, fn($n) => $n['directa'] === 'N'));
            $res['kpis'][] = ['titulo' => 'Normas de reparto', 'valor' => count($normas), 'formato' => 'numero',
                'detalle' => $ind === 1 ? '1 reparte entre varios centros' : "$ind reparten entre varios centros"];
            $res['tablas'][] = ['id' => 'normas', 'titulo' => 'Normas de reparto', 'colapsada' => true, 'filas' => $filas, 'columnas' => [
                ['clave' => 'codigo', 'titulo' => 'Código', 'tipo' => 'codigo'],
                ['clave' => 'nombre', 'titulo' => 'Nombre'],
                ['clave' => 'dimension', 'titulo' => 'Dimensión', 'tipo' => 'dimension'],
                ['clave' => 'directa', 'titulo' => 'Tipo', 'tipo' => 'badge', 'si' => 'Directa', 'no' => 'Reparto'],
                ['clave' => 'activa', 'titulo' => 'Estado', 'tipo' => 'badge', 'si' => 'Activa', 'no' => 'Inactiva'],
                ['clave' => 'centros', 'titulo' => 'Reparte a'],
            ]];
            break;

        case 'uso':
            $uso = sapConsulta('RPT_DIAG_USO_DIM', 'Reportes - Diagnóstico uso de dimensiones',
                'select count(T1.Line_ID) as lineas, count(T1.ProfitCode) as dim1, count(T1.OcrCode2) as dim2, '
                . 'count(T1.OcrCode3) as dim3, count(T1.OcrCode4) as dim4, count(T1.OcrCode5) as dim5 '
                . 'from JDT1 T1 where T1.RefDate >= :desde and T1.RefDate <= :hasta', $params);
            $lineas = (int)($uso[0]['lineas'] ?? 0);
            $res['kpis'][] = ['titulo' => 'Líneas de asiento', 'valor' => $lineas, 'formato' => 'numero', 'detalle' => 'en el período elegido'];
            $pct = [];
            for ($i = 1; $i <= 5; $i++) {
                $pct[] = $lineas > 0 ? round((int)($uso[0]["dim$i"] ?? 0) * 100 / $lineas, 1) : 0;
            }
            $inactivasConDato = array_filter(range(1, 5), fn($n) => isset(infoDims()[$n]) && !infoDims()[$n]['activa'] && $pct[$n - 1] > 0);
            $res['graficos'][] = ['id' => 'uso_dim', 'titulo' => 'Líneas de asiento con la dimensión cargada', 'subtitulo' => number_format($lineas, 0, ',', '.') . ' líneas', 'tipo' => 'horizontalBar', 'formato' => 'porcentaje', 'ancho' => 6,
                'labels' => array_map('etiquetaDim', range(1, 5)),
                'series' => [['nombre' => '% de líneas', 'datos' => $pct, 'colores' => array_map('colorDim', range(1, 5))]],
                'nota' => $inactivasConDato ? 'Las dimensiones ' . implode(', ', $inactivasConDato) . ' están inactivas: ese porcentaje son campos con texto vacío, no centros reales. Los informes usan solo las dimensiones activas.' : null];
            if ($lineas === 0) {
                $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No hay asientos en el período elegido. Probá con otro rango.'];
            }
            break;

        case 'movimientos':
            $nombreCC = [];
            try {
                foreach (sapCentrosCosto() as $c) {
                    $nombreCC[$c['codigo']] = $c['nombre'];
                }
            } catch (Throwable $t) {
            }
            $mov = sapConsulta('RPT_DIAG_MOV_CC', 'Reportes - Diagnóstico movimientos por CC',
                'select T1.ProfitCode as cc, count(T1.Line_ID) as lineas, sum(T1.Debit) as debe, sum(T1.Credit) as haber '
                . 'from JDT1 T1 where T1.RefDate >= :desde and T1.RefDate <= :hasta group by T1.ProfitCode', $params);
            foreach ($mov as &$m) {
                $m['cc'] = ($m['cc'] ?? '') !== '' ? $m['cc'] : '(sin centro)';
                $m['nombre'] = $nombreCC[$m['cc']] ?? '';
                $m['debe'] = (float)$m['debe'];
                $m['haber'] = (float)$m['haber'];
                $m['saldo'] = $m['debe'] - $m['haber'];
                $m['lineas'] = (int)$m['lineas'];
            }
            unset($m);
            usort($mov, fn($a, $b) => $b['lineas'] <=> $a['lineas']);
            $res['tablas'][] = ['id' => 'movimientos', 'titulo' => 'Movimientos del período por centro de costo (' . etiquetaDim(1) . ')', 'filas' => $mov, 'columnas' => [
                ['clave' => 'cc', 'titulo' => 'Centro', 'tipo' => 'codigo'],
                ['clave' => 'nombre', 'titulo' => 'Nombre'],
                ['clave' => 'lineas', 'titulo' => 'Líneas', 'tipo' => 'numero', 'total' => true],
                ['clave' => 'debe', 'titulo' => 'Debe', 'tipo' => 'moneda', 'total' => true],
                ['clave' => 'haber', 'titulo' => 'Haber', 'tipo' => 'moneda', 'total' => true],
                ['clave' => 'saldo', 'titulo' => 'Saldo', 'tipo' => 'moneda', 'total' => true],
            ]];
            break;
    }
    return $res;
});
