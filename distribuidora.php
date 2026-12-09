<?php
/* ==============================================================
   distribuidora.php — Ventas - Clientes › Informes de ventas ›
   Distribuidora: entregas y facturación (negocio PyG).
   Lo enviado a entrega (entregas de SAP) y a facturación (facturas),
   por artículo o cliente, y lo entregado que todavía no se facturó.
   Datos: distribuidora_ajax.php (por pasos).
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = requerirLogin();
$reporte = requerirReporte($usuario, 'ventas_distribuidora');

$tituloPagina = $reporte['nombre'];
$subtituloPagina = $reporte['descripcion'];
$vistaActiva = 'ventas_distribuidora';
$migas = array_merge($reporte['ruta'], [$reporte['nombre']]);
$accionesReporte = true;
include __DIR__ . '/header.php';

filtrosRango('Período', 'mes_anterior', [
    ['nombre' => 'ver', 'etiqueta' => 'Analizar por', 'valor' => 'articulos', 'tipo' => 'segmentos', 'opciones' => ['articulos' => 'Artículos', 'clientes' => 'Clientes']],
    ['nombre' => 'criterio', 'etiqueta' => 'Distribuidora según', 'valor' => 'unidad',
        'opciones' => ['unidad' => 'Unidad de negocio del documento', 'area' => 'Área del documento', 'articulos' => 'Artículos que empiezan con 8 o 9']],
]);

$scriptsPagina = ['assets/vendor/chartjs/chart.umd.min.js', 'assets/vendor/xlsx/xlsx.full.min.js', 'assets/vendor/jspdf/jspdf.umd.min.js', 'assets/vendor/jspdf/jspdf.plugin.autotable.min.js', 'assets/js/visor.js?v=15'];
$jsPagina = '<script>window.REPORTE = ' . json_encode([
    'codigo'  => 'ventas_distribuidora',
    'nombre'  => $reporte['nombre'],
    'ruta'    => $reporte['ruta'],
    'ajax'    => 'distribuidora_ajax.php',
    'hoy'     => date('Y-m-d'),
    'bloques' => [
        ['id' => 'campos',        'titulo' => 'Campos de SAP'],
        ['id' => 'entregas',      'titulo' => 'Entregas del período'],
        ['id' => 'facturas',      'titulo' => 'Facturas del período'],
        ['id' => 'fac_ext',       'titulo' => 'Número de factura y libro de ventas'],
        ['id' => 'pendientes',    'titulo' => 'Entregas pendientes de facturar'],
        ['id' => 'distribuidora', 'titulo' => 'Armado del informe'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
include __DIR__ . '/footer.php';
