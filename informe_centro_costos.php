<?php
/* ==============================================================
   informe_centro_costos.php — Finanzas › Contabilidad de costos ›
   Informe de centro de costos (réplica del informe de SAP B1).
   Vista: filtros + resultado. Los datos los trae
   informe_centro_costos_ajax.php (por pasos) y los dibuja visor.js.
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = requerirLogin();
$reporte = requerirReporte($usuario, 'cc_informe_centro_costos');

$tituloPagina = $reporte['nombre'];
$subtituloPagina = $reporte['descripcion'];
$vistaActiva = 'cc_informe_centro_costos';
$migas = array_merge($reporte['ruta'], [$reporte['nombre']]);
$accionesReporte = true;
include __DIR__ . '/header.php';

filtrosRango('Período', 'mes_anterior', [
    ['nombre' => 'dim', 'etiqueta' => 'Dimensión', 'valor' => '1', 'tipo' => 'segmentos', 'opciones' => ['1' => 'Unidad de Negocio', '2' => 'Ciudad']],
    ['nombre' => 'cuentas', 'etiqueta' => 'Cuentas', 'valor' => 'resultado', 'tipo' => 'segmentos', 'opciones' => ['resultado' => 'Ingresos y gastos', 'ingresos' => 'Ingresos', 'gastos' => 'Gastos']],
    filtroComparar(),
]);

$scriptsPagina = ['assets/vendor/chartjs/chart.umd.min.js', 'assets/vendor/xlsx/xlsx.full.min.js', 'assets/vendor/jspdf/jspdf.umd.min.js', 'assets/vendor/jspdf/jspdf.plugin.autotable.min.js', 'assets/js/visor.js?v=12'];
$jsPagina = '<script>window.REPORTE = ' . json_encode([
    'codigo'  => 'cc_informe_centro_costos',
    'nombre'  => $reporte['nombre'],
    'ruta'    => $reporte['ruta'],
    'ajax'    => 'informe_centro_costos_ajax.php',
    'hoy'     => date('Y-m-d'),
    // 1) centros y 2) plan de cuentas (quedan en caché) · 3) saldos del período.
    'bloques' => [
        ['id' => 'centros', 'titulo' => 'Centros de costo'],
        ['id' => 'cuentas', 'titulo' => 'Plan de cuentas'],
        ['id' => 'normas',  'titulo' => 'Normas de reparto'],
        ['id' => 'comparacion', 'titulo' => 'Período comparado'],
        ['id' => 'saldos',  'titulo' => 'Saldos por centro y cuenta'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
include __DIR__ . '/footer.php';
