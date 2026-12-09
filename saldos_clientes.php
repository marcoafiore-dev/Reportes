<?php
/* ==============================================================
   saldos_clientes.php — Ventas - Clientes › Informes de ventas ›
   Antigüedad de saldos de clientes.
   Lo que deben los clientes, vencido y no vencido por tramos de días
   (según la fecha de vencimiento de cada documento), por cliente y por
   unidad de negocio. Datos: saldos_clientes_ajax.php (por pasos).
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = requerirLogin();
$reporte = requerirReporte($usuario, 'ventas_saldos');

$tituloPagina = $reporte['nombre'];
$subtituloPagina = $reporte['descripcion'];
$vistaActiva = 'ventas_saldos';
$migas = array_merge($reporte['ruta'], [$reporte['nombre']]);
$accionesReporte = true;
include __DIR__ . '/header.php';

filtrosFecha('Vencimiento al', [
    ['nombre' => 'ver', 'etiqueta' => 'Ver por', 'valor' => 'clientes', 'tipo' => 'segmentos',
        'opciones' => ['clientes' => 'Cliente', 'cliente_un' => 'Cliente y unidad de negocio', 'unidades' => 'Unidad de negocio']],
    ['nombre' => 'tramos', 'etiqueta' => 'Tramos', 'valor' => 'cortos', 'tipo' => 'segmentos',
        'opciones' => ['cortos' => '7 · 30 · 60 · 90 días', 'largos' => '30 · 60 · 90 · 120 días']],
    ['nombre' => 'moneda', 'etiqueta' => 'Moneda', 'valor' => 'local', 'tipo' => 'segmentos',
        'opciones' => ['local' => 'Todo en pesos', 'separada' => 'Dólares aparte']],
]);

$scriptsPagina = ['assets/vendor/chartjs/chart.umd.min.js', 'assets/vendor/xlsx/xlsx.full.min.js', 'assets/vendor/jspdf/jspdf.umd.min.js', 'assets/vendor/jspdf/jspdf.plugin.autotable.min.js', 'assets/js/visor.js?v=15'];
$jsPagina = '<script>window.REPORTE = ' . json_encode([
    'codigo'  => 'ventas_saldos',
    'nombre'  => $reporte['nombre'],
    'ruta'    => $reporte['ruta'],
    'ajax'    => 'saldos_clientes_ajax.php',
    'hoy'     => date('Y-m-d'),
    'bloques' => [
        ['id' => 'clientes',   'titulo' => 'Clientes'],
        ['id' => 'maestros',   'titulo' => 'Centros de costo y normas de reparto'],
        ['id' => 'campos',     'titulo' => 'Campos de número de factura'],
        ['id' => 'abiertos',   'titulo' => 'Saldos abiertos de clientes'],
        ['id' => 'docs_fac',   'titulo' => 'Facturas abiertas'],
        ['id' => 'docs_nc',    'titulo' => 'Notas de crédito abiertas'],
        ['id' => 'antiguedad', 'titulo' => 'Armado del informe'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
include __DIR__ . '/footer.php';
