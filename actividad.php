<?php
/* ==============================================================
   actividad.php — registro de ejecuciones (solo admin): quién corrió
   qué reporte, con qué parámetros, cuánto tardó y si dio error.
============================================================== */
require_once __DIR__ . '/funciones.php';
$yo = requerirAdmin();

$filas = dbFilas('SELECT l.*, u.usuario, u.nombre FROM log_ejecuciones l LEFT JOIN usuarios u ON u.id = l.usuario_id
              ORDER BY l.id DESC LIMIT 500');
$catalogo = catalogoReportes();
$resumen = dbFila('SELECT COUNT(*) total, SUM(ok = 0) errores, SUM(desde_cache) cache,
                       AVG(CASE WHEN desde_cache = 0 AND ok = 1 THEN duracion_ms END) prom_ms
                FROM log_ejecuciones WHERE creado_en >= DATE_SUB(NOW(), INTERVAL 30 DAY)');

$usuario = $yo;
$tituloPagina = 'Registro de ejecuciones';
$subtituloPagina = 'Últimas 500 ejecuciones. Indicadores de los últimos 30 días.';
$vistaActiva = 'actividad';
$migas = ['Administración', 'Registro de ejecuciones'];
include __DIR__ . '/header.php';
?>
<?php
$total = (int)$resumen['total'];
$kpis = [
    ['Ejecuciones', number_format($total, 0, ',', '.'), 'últimos 30 días', ''],
    ['Con error', number_format((int)$resumen['errores'], 0, ',', '.'), $total ? round((int)$resumen['errores'] * 100 / $total) . ' % del total' : '—', (int)$resumen['errores'] ? 'neg' : ''],
    ['Servidas desde caché', $total ? round((int)$resumen['cache'] * 100 / $total) . ' %' : '—', 'sin consultar SAP', ''],
    ['Tiempo promedio en vivo', $resumen['prom_ms'] ? number_format($resumen['prom_ms'] / 1000, 1, ',', '.') . ' s' : '—', 'consultas a SAP', ''],
];
?>
<section class="kpis">
    <?php foreach ($kpis as [$t, $v, $d, $c]): ?>
        <div class="kpi"><div class="kpi-l"><?= e($t) ?></div><div class="kpi-v <?= $c ?>"><?= e($v) ?></div><div class="kpi-d"><?= e($d) ?></div></div>
    <?php endforeach; ?>
</section>

<section class="card-r">
    <div class="card-r-h"><h3>Últimas ejecuciones</h3><span class="sub num"><?= count($filas) ?></span></div>
    <div class="card-r-b" style="padding:12px 0 14px">
        <div class="tabla-wrap">
        <table class="tabla-reporte" id="tabla-log">
            <thead><tr><th>Fecha</th><th>Usuario</th><th>Reporte</th><th>Parámetros</th><th class="r">Duración</th><th class="r">Filas</th><th>Resultado</th></tr></thead>
            <tbody>
            <?php foreach ($filas as $f):
                $def = $catalogo[$f['reporte']] ?? null;
                $p = json_decode((string)$f['params_json'], true) ?: []; ?>
                <tr>
                    <td class="num text-nowrap" data-order="<?= e($f['creado_en']) ?>"><?= date('d/m/Y H:i:s', strtotime($f['creado_en'])) ?></td>
                    <td><?= e($f['nombre'] ?? '—') ?></td>
                    <td><?= e($def['nombre'] ?? $f['reporte']) ?></td>
                    <td class="text-muted small"><?= e(implode(' · ', array_map(fn($k, $v) => str_replace('_', ' ', $k) . ': ' . (is_scalar($v) ? $v : json_encode($v)), array_keys($p), $p))) ?></td>
                    <td class="r num" data-order="<?= (int)$f['duracion_ms'] ?>"><?= number_format($f['duracion_ms'] / 1000, 1, ',', '.') ?> s</td>
                    <td class="r num"><?= number_format((int)$f['filas'], 0, ',', '.') ?></td>
                    <td>
                        <?php if (!(int)$f['ok']): ?><span class="pill mal" title="<?= e($f['error']) ?>">Error</span>
                            <div class="small text-truncate" style="max-width:320px;color:var(--mal)" title="<?= e($f['error']) ?>"><?= e($f['error']) ?></div>
                        <?php elseif ((int)$f['desde_cache']): ?><span class="pill aviso">Caché</span>
                        <?php else: ?><span class="pill ok">SAP</span><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
</section>
<?php ob_start(); ?>
<script>
$('#tabla-log').DataTable({
    order: [[0, 'desc']], pageLength: 50,
    language: { emptyTable: 'Todavía no se ejecutó ningún reporte' }
});
</script>
<?php $jsPagina = ob_get_clean(); include __DIR__ . '/footer.php'; ?>
