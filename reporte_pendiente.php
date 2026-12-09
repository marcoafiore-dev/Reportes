<?php
/* ==============================================================
   reporte_pendiente.php?r=<codigo> — pantalla para los reportes del
   catálogo que todavía no tienen vista ("Pronto").
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = requerirLogin();
$codigo = (string)($_GET['r'] ?? '');
$r = requerirReporte($usuario, $codigo);
if ($r['archivo']) {
    redirigir($r['archivo']);
}

$tituloPagina = $r['nombre'];
$subtituloPagina = $r['descripcion'];
$vistaActiva = $codigo;
$migas = array_merge($r['ruta'], [$r['nombre']]);
include __DIR__ . '/header.php';
?>
<section class="card-r">
    <div class="vacio">
        <div class="vacio-ic"><i class="<?= e($r['icono']) ?>"></i></div>
        <h4>Este reporte está en desarrollo</h4>
        <p>Va a replicar <strong><?= e(implode(' › ', $migas)) ?></strong> de SAP Business One.</p>
        <p class="text-muted small">Fuente en SAP: <?= e($r['detalle_sap']) ?></p>
        <a href="index.php" class="btn-r mt-3"><i class="fas fa-arrow-left"></i>Volver al inicio</a>
    </div>
</section>
<?php include __DIR__ . '/footer.php'; ?>
