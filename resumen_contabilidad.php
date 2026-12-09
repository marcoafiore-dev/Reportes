<?php
/* ==============================================================
   resumen_contabilidad.php — Finanzas › Contabilidad de costos ›
   Informe de resumen de contabilidad de costos (réplica de SAP B1).
   Matriz de cuentas (o grupos de cuentas) × centros de costo.
   Los datos los trae resumen_contabilidad_ajax.php (por pasos).
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = requerirLogin();
$reporte = requerirReporte($usuario, 'cc_resumen_contabilidad');

$tituloPagina = $reporte['nombre'];
$subtituloPagina = $reporte['descripcion'];
$vistaActiva = 'cc_resumen_contabilidad';
$migas = array_merge($reporte['ruta'], [$reporte['nombre']]);
$accionesReporte = true;
include __DIR__ . '/header.php';

filtrosRango('Período', 'mes_anterior', [
    ['nombre' => 'dim', 'etiqueta' => 'Dimensión', 'valor' => '1', 'tipo' => 'segmentos', 'opciones' => ['1' => 'Unidad de Negocio', '2' => 'Ciudad']],
    ['nombre' => 'nivel', 'etiqueta' => 'Detalle', 'valor' => 'grupo', 'tipo' => 'segmentos', 'opciones' => ['grupo' => 'Grupo de cuentas', 'cuenta' => 'Cuenta']],
    filtroComparar(),
]);

$scriptsPagina = ['assets/vendor/chartjs/chart.umd.min.js', 'assets/vendor/xlsx/xlsx.full.min.js', 'assets/vendor/jspdf/jspdf.umd.min.js', 'assets/vendor/jspdf/jspdf.plugin.autotable.min.js', 'assets/js/visor.js?v=12'];
$jsPagina = '<script>window.REPORTE = ' . json_encode([
    'codigo'  => 'cc_resumen_contabilidad',
    'nombre'  => $reporte['nombre'],
    'ruta'    => $reporte['ruta'],
    'ajax'    => 'resumen_contabilidad_ajax.php',
    'hoy'     => date('Y-m-d'),
    'bloques' => [
        ['id' => 'centros', 'titulo' => 'Centros de costo'],
        ['id' => 'cuentas', 'titulo' => 'Plan de cuentas'],
        ['id' => 'normas',  'titulo' => 'Normas de reparto'],
        ['id' => 'comparacion', 'titulo' => 'Período comparado'],
        ['id' => 'matriz',  'titulo' => 'Matriz por centro y cuenta'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
include __DIR__ . '/footer.php';
