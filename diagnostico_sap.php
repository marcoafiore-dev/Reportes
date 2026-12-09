<?php
/* ==============================================================
   diagnostico_sap.php — Administración › Sistema › Diagnóstico.
   Vista: filtros + resultado. Los datos los trae diagnostico_sap_ajax.php
   y los dibuja assets/js/visor.js (KPIs, gráficos, tablas, Excel).
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = requerirLogin();
$reporte = requerirReporte($usuario, 'diagnostico_sap');

$tituloPagina = $reporte['nombre'];
$subtituloPagina = $reporte['descripcion'];
$vistaActiva = 'diagnostico_sap';
$migas = array_merge($reporte['ruta'], [$reporte['nombre']]);
$accionesReporte = true;
include __DIR__ . '/header.php';

filtrosRango('Período', 'mes_anterior');

$scriptsPagina = ['assets/vendor/chartjs/chart.umd.min.js', 'assets/vendor/xlsx/xlsx.full.min.js', 'assets/vendor/jspdf/jspdf.umd.min.js', 'assets/vendor/jspdf/jspdf.plugin.autotable.min.js', 'assets/js/visor.js?v=12'];
$jsPagina = '<script>window.REPORTE = ' . json_encode([
    'codigo' => 'diagnostico_sap',
    'nombre' => $reporte['nombre'],
    'ruta'   => $reporte['ruta'],
    'ajax'   => 'diagnostico_sap_ajax.php',
    // Un request por bloque (el Service Layer es lento y IIS corta los pedidos largos).
    'bloques' => [
        ['id' => 'conexion',    'titulo' => 'Conexión con SAP'],
        ['id' => 'dimensiones', 'titulo' => 'Dimensiones'],
        ['id' => 'centros',     'titulo' => 'Centros de costo'],
        ['id' => 'normas',      'titulo' => 'Normas de reparto'],
        ['id' => 'uso',         'titulo' => 'Uso de dimensiones en asientos'],
        ['id' => 'movimientos', 'titulo' => 'Movimientos por centro de costo'],
    ],
    'hoy'    => date('Y-m-d'),
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
include __DIR__ . '/footer.php';
