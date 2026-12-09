<?php
// Bloqueo de acceso directo por URL.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(403); exit; }
/* ==============================================================
   header.php — <head>, menú lateral (sidebar.php) y barra superior.
   Antes de incluirlo, la vista define:
     $usuario          (requerirLogin())
     $tituloPagina     título de la página
     $subtituloPagina  (opcional) descripción corta, al lado del título
     $vistaActiva      'inicio' | código de reporte | 'usuarios' | 'actividad'
     $migas            (opcional) ['Finanzas', 'Contabilidad de costos', ...]
     $accionesReporte  (opcional) true = botones Generar / Excel / PDF / Actualizar junto al título
============================================================== */
$subtituloPagina = $subtituloPagina ?? '';
$migas = $migas ?? [];
$flash = flashTomar();
$esProd = SAP_ENTORNO === 'prod';
$partesNombre = preg_split('/\s+/', trim($usuario['nombre'])) ?: [''];
$iniciales = mb_strtoupper(mb_substr($partesNombre[0], 0, 1) . (count($partesNombre) > 1 ? mb_substr(end($partesNombre), 0, 1) : ''));
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(csrfToken()) ?>">
    <meta name="usuario" content="<?= e($usuario['nombre']) ?>">
    <title><?= e($tituloPagina) ?> · <?= e(APP_NOMBRE) ?></title>
    <link rel="icon" href="img/logant.png">
    <link rel="stylesheet" href="assets/vendor/fonts/inter.css">
    <link rel="stylesheet" href="assets/vendor/fontawesome/css/all.min.css">
    <link rel="stylesheet" href="assets/vendor/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="assets/vendor/datatables/dataTables.bootstrap4.min.css">
    <link rel="stylesheet" href="assets/css/app.css?v=13">
    <!-- PWA: app instalable (acceso directo en escritorio) -->
    <link rel="manifest" href="manifest_reportes.php">
    <meta name="theme-color" content="#9b3d98">
    <link rel="apple-touch-icon" href="img/reportes/apple-touch-icon.png">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Reportes">
    <script src="reportes_pwa.js" defer></script>
</head>
<body>
<div class="app">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <div class="velo" onclick="document.body.classList.remove('menu-abierto')"></div>

    <div class="main">
        <header class="top">
            <button type="button" class="btn-menu" aria-label="Abrir menú" onclick="document.body.classList.toggle('menu-abierto')"><i class="fas fa-bars"></i></button>
            <div class="migas">
                <?php if ($migas): ?>
                    <?php foreach ($migas as $i => $m): ?>
                        <?= $i ? '<span class="sep">›</span>' : '' ?><?= $i === count($migas) - 1 ? '<b>' . e($m) . '</b>' : e($m) ?>
                    <?php endforeach; ?>
                <?php else: ?>
                    <b><?= e($tituloPagina) ?></b>
                <?php endif; ?>
            </div>
            <div class="top-der">
                <button type="button" class="btn-buscar" id="btn-buscar" aria-label="Buscar reporte"><i class="fas fa-search"></i><span>Buscar reporte…</span><kbd>Ctrl K</kbd></button>
                <span class="chip-base <?= $esProd ? 'prod' : 'test' ?>" title="Base de SAP que se está consultando"><?= e(SAP_SL_COMPANYDB) ?><?= $esProd ? '' : ' · TEST' ?></span>
            </div>
        </header>

        <main class="contenido">
            <div class="titulo">
                <div class="titulo-txt">
                    <h1><?= e($tituloPagina) ?></h1>
                    <?php if ($subtituloPagina !== ''): ?><p><?= e($subtituloPagina) ?></p><?php endif; ?>
                </div>
                <?php if (!empty($accionesReporte)): ?>
                    <div class="titulo-acc">
                        <button type="button" class="btn-r" id="btn-ayuda" title="Qué muestra este informe y cómo se calcula"><i class="far fa-question-circle"></i>Ayuda</button>
                        <button type="button" class="btn-r icono" id="btn-refrescar" title="Actualizar desde SAP (ignora la caché)" aria-label="Actualizar desde SAP" disabled><i class="fas fa-sync-alt"></i></button>
                        <button type="button" class="btn-r" id="btn-pdf" disabled><i class="fas fa-file-pdf"></i>PDF</button>
                        <button type="button" class="btn-r" id="btn-excel" disabled><i class="fas fa-file-excel"></i>Excel</button>
                        <button type="submit" form="form-filtros" class="btn-r primario" id="btn-generar"><i class="fas fa-play"></i>Generar</button>
                    </div>
                <?php endif; ?>
            </div>
<?php if ($flash): ?>
<script>window.__flash = <?= json_encode($flash, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>
<?php endif; ?>
