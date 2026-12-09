<?php
/* ==============================================================
   reporte.php?r=<codigo> — visor genérico. El formulario de filtros
   se arma con los 'parametros' de la definición; los datos llegan por
   AJAX desde api/run.php y los dibuja assets/js/visor.js.
============================================================== */
require __DIR__ . '/core/bootstrap.php';
$usuario = requerirLogin();

$codigo = (string)($_GET['r'] ?? '');
$def = ReportRegistry::obtener($codigo);
$visibles = ReportRegistry::visiblesPara($usuario);
if ($def === null || !isset($visibles[$codigo])) {
    flash('error', 'El reporte no existe o no tenés permiso para verlo.');
    redirigir('index.php');
}

$migas = array_merge($def['ruta'], [$def['nombre']]);
$listo = $def['estado'] === 'disponible';

layoutInicio($def['nombre'], $codigo, $usuario, $def['descripcion'], $migas);

if (!$listo): ?>
    <div class="card card-panel">
        <div class="card-body text-center py-5">
            <div class="estado-vacio-icono"><i class="<?= e($def['icono']) ?>"></i></div>
            <h4 class="mt-3 mb-2">Este reporte está en desarrollo</h4>
            <p class="text-muted mb-1">Va a replicar <strong><?= e(implode(' → ', $migas)) ?></strong> de SAP Business One.</p>
            <?php if ($def['detalle_sap'] !== ''): ?>
                <p class="text-muted small mb-0">Fuente en SAP: <?= e($def['detalle_sap']) ?></p>
            <?php endif; ?>
        </div>
    </div>
<?php layoutFin(); exit; endif;

// Definición "serializable" para el JS (sin la función ejecutar).
$paramsJs = [];
$valores = [];
foreach ($def['parametros'] as $prm) {
    $paramsJs[] = array_intersect_key($prm, array_flip(['nombre', 'tipo', 'etiqueta', 'opciones', 'default']));
    if ($prm['tipo'] === 'rango_fechas') {
        [$d, $h] = ReportRunner::rangoPorDefecto($prm['default'] ?? 'mes_anterior');
        $valores[$prm['nombre'] . '_desde'] = $d;
        $valores[$prm['nombre'] . '_hasta'] = $h;
    }
}
?>
<div class="card card-panel filtros-card">
    <div class="card-body">
        <form id="form-filtros" class="filtros-form" autocomplete="off">
            <?php foreach ($def['parametros'] as $prm): $n = $prm['nombre']; ?>
                <?php if ($prm['tipo'] === 'rango_fechas'): ?>
                    <div class="filtro-grupo filtro-rango">
                        <label class="filtro-label"><?= e($prm['etiqueta']) ?></label>
                        <div class="d-flex flex-wrap align-items-center">
                            <input type="date" class="form-control form-control-sm filtro-fecha" name="<?= e($n) ?>_desde" value="<?= e($valores[$n . '_desde']) ?>" required>
                            <span class="mx-2 text-muted">a</span>
                            <input type="date" class="form-control form-control-sm filtro-fecha" name="<?= e($n) ?>_hasta" value="<?= e($valores[$n . '_hasta']) ?>" required>
                        </div>
                        <div class="rangos-rapidos" data-param="<?= e($n) ?>">
                            <button type="button" class="btn btn-xs btn-chip" data-rango="mes_anterior">Mes anterior</button>
                            <button type="button" class="btn btn-xs btn-chip" data-rango="mes_actual">Este mes</button>
                            <button type="button" class="btn btn-xs btn-chip" data-rango="ultimos_3_meses">Últimos 3 meses</button>
                            <button type="button" class="btn btn-xs btn-chip" data-rango="anio_actual">Año en curso</button>
                            <button type="button" class="btn btn-xs btn-chip" data-rango="anio_anterior">Año anterior</button>
                        </div>
                    </div>
                <?php elseif ($prm['tipo'] === 'select'): ?>
                    <div class="filtro-grupo">
                        <label class="filtro-label" for="f-<?= e($n) ?>"><?= e($prm['etiqueta']) ?></label>
                        <select class="form-control form-control-sm" id="f-<?= e($n) ?>" name="<?= e($n) ?>">
                            <?php foreach ($prm['opciones'] as $v => $txt): ?>
                                <option value="<?= e($v) ?>" <?= (string)$v === (string)($prm['default'] ?? '') ? 'selected' : '' ?>><?= e($txt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php else: ?>
                    <div class="filtro-grupo">
                        <label class="filtro-label" for="f-<?= e($n) ?>"><?= e($prm['etiqueta']) ?></label>
                        <input type="text" class="form-control form-control-sm" id="f-<?= e($n) ?>" name="<?= e($n) ?>" value="<?= e($prm['default'] ?? '') ?>" maxlength="100">
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>

            <div class="filtro-acciones">
                <button type="submit" class="btn btn-primary btn-sm" id="btn-generar"><i class="fas fa-play mr-1"></i>Generar</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="btn-refrescar" title="Ignorar la caché y consultar SAP de nuevo" disabled>
                    <i class="fas fa-sync-alt mr-1"></i>Actualizar desde SAP
                </button>
                <button type="button" class="btn btn-outline-success btn-sm" id="btn-excel" disabled><i class="fas fa-file-excel mr-1"></i>Excel</button>
            </div>
        </form>
        <div id="estado-reporte" class="estado-reporte"></div>
    </div>
</div>

<div id="resultado"></div>

<script>
    window.REPORTE = <?= json_encode([
        'codigo'     => $def['codigo'],
        'nombre'     => $def['nombre'],
        'ruta'       => $def['ruta'],
        'parametros' => $paramsJs,
        'hoy'        => date('Y-m-d'),
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
</script>
<?php
layoutFin([
    'assets/vendor/chartjs/chart.umd.min.js',
    'assets/vendor/xlsx/xlsx.full.min.js',
    'assets/js/visor.js?v=1',
]);
