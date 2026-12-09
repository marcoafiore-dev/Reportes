<?php
/* ==============================================================
   informe_distribucion.php — Finanzas › Contabilidad de costos ›
   Informe de distribución (réplica del informe de SAP B1).
   Importes imputados a cada norma de reparto y cómo se distribuyeron
   a los centros de costo. Datos: informe_distribucion_ajax.php (por pasos).
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = requerirLogin();
$reporte = requerirReporte($usuario, 'cc_informe_distribucion');

$tituloPagina = $reporte['nombre'];
$subtituloPagina = $reporte['descripcion'];
$vistaActiva = 'cc_informe_distribucion';
$migas = array_merge($reporte['ruta'], [$reporte['nombre']]);
$accionesReporte = true;
include __DIR__ . '/header.php';

filtrosRango('Período', 'mes_anterior', [
    ['nombre' => 'dim', 'etiqueta' => 'Dimensión', 'valor' => '1', 'tipo' => 'segmentos', 'opciones' => ['1' => 'Unidad de Negocio', '2' => 'Ciudad']],
    ['nombre' => 'normas', 'etiqueta' => 'Normas', 'valor' => 'todas', 'tipo' => 'segmentos', 'opciones' => ['todas' => 'Todas', 'reparto' => 'Que reparten', 'directas' => 'Directas']],
    filtroComparar(),
]);

$scriptsPagina = ['assets/vendor/chartjs/chart.umd.min.js', 'assets/vendor/xlsx/xlsx.full.min.js', 'assets/vendor/jspdf/jspdf.umd.min.js', 'assets/vendor/jspdf/jspdf.plugin.autotable.min.js', 'assets/js/visor.js?v=12'];
$jsPagina = '<script>window.REPORTE = ' . json_encode([
    'codigo'  => 'cc_informe_distribucion',
    'nombre'  => $reporte['nombre'],
    'ruta'    => $reporte['ruta'],
    'ajax'    => 'informe_distribucion_ajax.php',
    'hoy'     => date('Y-m-d'),
    'bloques' => [
        ['id' => 'centros',      'titulo' => 'Centros de costo'],
        ['id' => 'cuentas',      'titulo' => 'Plan de cuentas'],
        ['id' => 'normas',       'titulo' => 'Normas de reparto'],
        ['id' => 'comparacion',  'titulo' => 'Período comparado'],
        ['id' => 'distribucion', 'titulo' => 'Distribución del período'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
include __DIR__ . '/footer.php';
