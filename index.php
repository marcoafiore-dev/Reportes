<?php
require_once __DIR__ . '/funciones.php';
$usuario = requerirLogin();

if ($usuario['rol'] === 'admin') {
    sincronizarReportes(); // mantiene la tabla `reportes` al día con el catálogo
}

$reportes     = reportesVisibles($usuario);
$arbol        = arbolReportes($reportes);
$disponibles  = count(array_filter($reportes, fn($r) => $r['archivo'] !== null));
$enDesarrollo = count($reportes) - $disponibles;

// Los reportes por pasos registran una fila por paso: para Inicio se cuenta
// una sola ejecución por reporte (su último paso, el que arma el resultado).
$pasosFinales = ['movimientos', 'saldos', 'matriz', 'distribucion', 'analisis', 'antiguedad', 'distribuidora'];
$soloUnaPorEjecucion = "(params_json NOT LIKE '%\"bloque\"%' OR "
    . implode(' OR ', array_map(fn($b) => "params_json LIKE '%\"bloque\":\"$b\"%'", $pasosFinales)) . ')';
$ejecHoy = $usuario['rol'] === 'admin'
    ? (int)dbValor("SELECT COUNT(*) FROM log_ejecuciones WHERE creado_en >= CURDATE() AND $soloUnaPorEjecucion")
    : (int)dbValor("SELECT COUNT(*) FROM log_ejecuciones WHERE creado_en >= CURDATE() AND usuario_id = ? AND $soloUnaPorEjecucion", [(int)$usuario['id']]);
$recientes = dbFilas("SELECT reporte, params_json, desde_cache, duracion_ms, ok, creado_en FROM log_ejecuciones
                      WHERE usuario_id = ? AND $soloUnaPorEjecucion ORDER BY id DESC LIMIT 6", [(int)$usuario['id']]);
$catalogo = catalogoReportes();

// Última vez que el usuario generó cada reporte.
$ultimoPorReporte = [];
foreach (dbFilas("SELECT reporte, MAX(creado_en) ultimo FROM log_ejecuciones WHERE usuario_id = ? AND ok = 1 AND $soloUnaPorEjecucion GROUP BY reporte", [(int)$usuario['id']]) as $x) {
    $ultimoPorReporte[$x['reporte']] = $x['ultimo'];
}
$ultimaGeneral = $recientes[0] ?? null;

/** "hoy 10:44", "ayer 18:02" o "23/10 17:58". */
function cuando(string $fechaHora): string {
    $t = strtotime($fechaHora);
    if (date('Y-m-d', $t) === date('Y-m-d')) return 'hoy ' . date('H:i', $t);
    if (date('Y-m-d', $t) === date('Y-m-d', strtotime('-1 day'))) return 'ayer ' . date('H:i', $t);
    return date('d/m H:i', $t);
}
$colorModulo = ['Finanzas' => '#742472', 'Ventas - Clientes' => '#0e7490', 'Administración' => '#475467'];
$iconoModulo = ['Finanzas' => 'fas fa-coins', 'Ventas - Clientes' => 'fas fa-shopping-cart', 'Administración' => 'fas fa-cog'];

$nombreCorto = explode(' ', trim($usuario['nombre']))[0];
$tituloPagina = 'Hola, ' . mb_convert_case($nombreCorto, MB_CASE_TITLE, 'UTF-8');
$subtituloPagina = 'Elegí un reporte. Están organizados igual que en el menú de SAP.';
$vistaActiva = 'inicio';
include __DIR__ . '/header.php';
?>
<section class="kpis">
    <div class="kpi"><span class="kpi-ic"><i class="fas fa-file-alt"></i></span><div class="kpi-cuerpo"><div class="kpi-l">Reportes disponibles</div><div class="kpi-v"><?= $disponibles ?></div><div class="kpi-d"><?= $enDesarrollo ? $enDesarrollo . ' en desarrollo' : 'listos para generar' ?></div></div></div>
    <div class="kpi"><span class="kpi-ic"><i class="fas fa-bolt"></i></span><div class="kpi-cuerpo"><div class="kpi-l"><?= $usuario['rol'] === 'admin' ? 'Ejecuciones hoy' : 'Tus ejecuciones hoy' ?></div><div class="kpi-v"><?= $ejecHoy ?></div><div class="kpi-d"><?= $usuario['rol'] === 'admin' ? 'de todos los usuarios' : 'reportes generados' ?></div></div></div>
    <div class="kpi"><span class="kpi-ic"><i class="fas fa-clock"></i></span><div class="kpi-cuerpo"><div class="kpi-l">Tu último reporte</div><div class="kpi-v txt"><?= $ultimaGeneral ? e(cuando($ultimaGeneral['creado_en'])) : '—' ?></div><div class="kpi-d"><?= $ultimaGeneral ? e($catalogo[$ultimaGeneral['reporte']]['nombre'] ?? $ultimaGeneral['reporte']) : 'todavía no generaste ninguno' ?></div></div></div>
    <div class="kpi"><span class="kpi-ic"><i class="fas fa-database"></i></span><div class="kpi-cuerpo"><div class="kpi-l">Base SAP</div><div class="kpi-v txt"><?= e(SAP_SL_COMPANYDB) ?></div><div class="kpi-d"><span class="tag <?= SAP_ENTORNO === 'prod' ? 'prod' : 'test' ?>"><?= SAP_ENTORNO === 'prod' ? 'PROD' : 'TEST' ?></span><?= SAP_ENTORNO === 'prod' ? 'producción' : 'base de pruebas' ?></div></div></div>
</section>

<div class="inicio-grid">
    <div>
        <?php foreach ($arbol as $modulo => $subs):
            $cant = array_sum(array_map('count', $subs)); ?>
            <section class="modulo">
                <div class="modulo-h">
                    <span class="ic" style="--c:<?= e($colorModulo[$modulo] ?? '#742472') ?>"><i class="<?= e($iconoModulo[$modulo] ?? 'fas fa-folder') ?>"></i></span>
                    <h2><?= e($modulo) ?></h2>
                    <span><?= e(implode(' · ', array_filter(array_keys($subs)))) ?><?= array_filter(array_keys($subs)) ? ' · ' : '' ?><?= $cant ?> reporte<?= $cant === 1 ? '' : 's' ?></span>
                </div>
                <div class="catalogo">
                    <?php foreach ($subs as $lista): foreach ($lista as $r): $listo = $r['archivo'] !== null; ?>
                        <a class="rep <?= $listo ? '' : 'pendiente' ?>" href="<?= $listo ? e($r['archivo']) : 'reporte_pendiente.php?r=' . e($r['codigo']) ?>" title="SAP: <?= e(implode(' › ', array_merge($r['ruta'], [$r['nombre']]))) ?>">
                            <div class="rep-t"><i class="<?= e($r['icono']) ?>"></i><?= e($r['nombre']) ?></div>
                            <div class="rep-d"><?= e($r['descripcion']) ?></div>
                            <div class="rep-f">
                                <span><?= !$listo ? 'En desarrollo' : (isset($ultimoPorReporte[$r['codigo']]) ? 'Último: ' . e(cuando($ultimoPorReporte[$r['codigo']])) : 'Sin generar todavía') ?></span>
                                <span class="ir"><?= $listo ? 'Abrir →' : 'Pronto' ?></span>
                            </div>
                        </a>
                    <?php endforeach; endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>
        <?php if (!$reportes): ?>
            <div class="card-r"><div class="vacio"><div class="vacio-ic"><i class="fas fa-lock"></i></div><h4>Sin reportes asignados</h4><p>Pedile a un administrador que te habilite los reportes que necesitás.</p></div></div>
        <?php endif; ?>
    </div>

    <aside>
        <section class="card-r">
            <div class="card-r-h"><h3>Tus últimas ejecuciones</h3><?php if ($usuario['rol'] === 'admin'): ?><div class="der"><a href="actividad.php" class="small fw-600">Ver todas</a></div><?php endif; ?></div>
            <div style="padding:4px 0">
                <?php if (!$recientes): ?>
                    <p class="text-muted small px-3 my-3">Todavía no generaste ningún reporte.</p>
                <?php else: ?>
                    <ul class="lista">
                        <?php foreach ($recientes as $x):
                            $r = $catalogo[$x['reporte']] ?? null;
                            $p = json_decode((string)$x['params_json'], true) ?: [];
                            $rango = isset($p['desde'], $p['hasta']) ? etiquetaRango($p['desde'], $p['hasta']) : ''; ?>
                            <li>
                                <span class="l-ic"><i class="<?= e($r['icono'] ?? 'fas fa-file-alt') ?>"></i></span>
                                <div style="min-width:0">
                                    <a href="<?= e($r['archivo'] ?? 'index.php') ?>" class="l-t"><?= e($r['nombre'] ?? $x['reporte']) ?></a>
                                    <div class="l-s num"><?= e(cuando($x['creado_en'])) ?><?= $rango ? ' · ' . e($rango) : '' ?></div>
                                </div>
                                <div class="l-d">
                                    <?php if (!(int)$x['ok']): ?><span class="pill mal">Error</span>
                                    <?php elseif ((int)$x['desde_cache']): ?><span class="pill">Caché</span>
                                    <?php else: ?><span class="pill ok">SAP</span><?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </section>
    </aside>
</div>
<?php include __DIR__ . '/footer.php'; ?>
