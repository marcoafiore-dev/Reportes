<?php
/* ==============================================================
   analisis_ventas.php — Ventas - Clientes › Informes de ventas ›
   Análisis de ventas (réplica del informe de SAP B1).
   Ventas netas por cliente, unidad de negocio, ciudad, artículo o empleado de ventas.
   Datos: analisis_ventas_ajax.php (por pasos).
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = requerirLogin();
$reporte = requerirReporte($usuario, 'ventas_analisis');

$tituloPagina = $reporte['nombre'];
$subtituloPagina = $reporte['descripcion'];
$vistaActiva = 'ventas_analisis';
$migas = array_merge($reporte['ruta'], [$reporte['nombre']]);
$accionesReporte = true;
include __DIR__ . '/header.php';

filtrosRango('Período', 'mes_anterior', [
    ['nombre' => 'agrupar', 'etiqueta' => 'Analizar por', 'valor' => 'clientes', 'tipo' => 'segmentos',
        'opciones' => ['clientes' => 'Clientes', 'areas' => 'Área de facturación', 'unidades' => 'Unidad de negocio', 'ciudades' => 'Ciudad', 'articulos' => 'Artículos']],
    ['nombre' => 'docs', 'etiqueta' => 'Documentos', 'valor' => 'neto', 'opciones' => ['neto' => 'Facturas − notas de crédito', 'facturas' => 'Solo facturas']],
    ['nombre' => 'vista', 'etiqueta' => 'Totales', 'valor' => 'total', 'tipo' => 'segmentos', 'opciones' => ['total' => 'Del período', 'mensual' => 'Por mes']],
    ['nombre' => 'moneda', 'etiqueta' => 'Moneda', 'valor' => 'ARS', 'tipo' => 'segmentos', 'opciones' => ['ARS' => 'Pesos', 'USD' => 'Dólares']],
    filtroComparar(),
]);

$scriptsPagina = ['assets/vendor/chartjs/chart.umd.min.js', 'assets/vendor/xlsx/xlsx.full.min.js', 'assets/vendor/jspdf/jspdf.umd.min.js', 'assets/vendor/jspdf/jspdf.plugin.autotable.min.js', 'assets/js/visor.js?v=15'];
$jsPagina = '<script>window.REPORTE = ' . json_encode([
    'codigo'  => 'ventas_analisis',
    'nombre'  => $reporte['nombre'],
    'ruta'    => $reporte['ruta'],
    'ajax'    => 'analisis_ventas_ajax.php',
    'hoy'     => date('Y-m-d'),
    'bloques' => [
        ['id' => 'vendedores', 'titulo' => 'Empleados de ventas'],
        ['id' => 'maestros',   'titulo' => 'Centros de costo y normas de reparto'],
        ['id' => 'campos',     'titulo' => 'Campos de número de factura y libro de ventas'],
        ['id' => 'cambio',     'titulo' => 'Tipo de cambio del dólar'],
        ['id' => 'fac_doc',    'titulo' => 'Facturas'],
        ['id' => 'fac_ext',    'titulo' => 'Número de factura y libro de ventas'],
        ['id' => 'fac_lin',    'titulo' => 'Líneas de facturas'],
        ['id' => 'nc_doc',     'titulo' => 'Notas de crédito'],
        ['id' => 'nc_ext',     'titulo' => 'Número y libro de las notas de crédito'],
        ['id' => 'nc_lin',     'titulo' => 'Líneas de notas de crédito'],
        ['id' => 'comp_fac',   'titulo' => 'Facturas del período comparado'],
        ['id' => 'comp_nc',    'titulo' => 'Notas de crédito del período comparado'],
        ['id' => 'analisis',   'titulo' => 'Análisis'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
include __DIR__ . '/footer.php';
