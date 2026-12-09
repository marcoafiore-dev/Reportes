<?php
// Bloqueo de acceso directo por URL.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(403); exit; }
/* ==============================================================
   sidebar.php — menú lateral claro. Se arma solo con catalogoReportes()
   (funciones.php) y los permisos del usuario, replicando las rutas
   del menú de SAP. Abajo, el usuario con "Cerrar sesión".
   Lo incluye header.php (usa $iniciales de ahí).
============================================================== */
$arbolMenu = arbolReportes(reportesVisibles($usuario));
if ($usuario['rol'] === 'admin' && !isset($arbolMenu['Administración'])) {
    $arbolMenu['Administración'] = [];
}
$iconoGrupo = ['Contabilidad de costos' => 'fas fa-sitemap', 'Informes de ventas' => 'fas fa-chart-line', 'Sistema' => 'fas fa-cog'];
$linkReporte = fn($r) => $r['archivo'] ? e($r['archivo']) : 'reporte_pendiente.php?r=' . e($r['codigo']);
?>
<aside class="side">
    <a href="index.php" class="side-marca">
        <span class="marca-logo"><img src="img/logant.png" alt="" onerror="this.remove()"><i class="fas fa-chart-bar" style="color:#fff;font-size:14px"></i></span>
        <span class="marca-txt"><b><?= e(APP_NOMBRE) ?></b><small>SAP Business One</small></span>
    </a>

    <nav class="side-nav">
        <a href="index.php" class="side-item <?= $vistaActiva === 'inicio' ? 'activo' : '' ?>"><i class="fas fa-th-large"></i>Inicio</a>

        <?php foreach ($arbolMenu as $modulo => $subs): ?>
            <div class="side-sec"><?= e($modulo) ?></div>
            <?php foreach ($subs as $sub => $lista): ?>
                <?php if ($sub !== '' && $modulo !== 'Administración'): ?>
                    <div class="side-grupo"><i class="<?= e($iconoGrupo[$sub] ?? 'fas fa-folder') ?>"></i><?= e($sub) ?><span class="cnt"><?= count($lista) ?></span></div>
                    <div class="side-hijos">
                        <?php foreach ($lista as $r): ?>
                            <a href="<?= $linkReporte($r) ?>" class="side-item <?= $vistaActiva === $r['codigo'] ? 'activo' : '' ?>" title="<?= e($r['nombre']) ?>">
                                <span class="txt"><?= e($r['menu'] ?? $r['nombre']) ?></span>
                                <?php if (!$r['archivo']): ?><span class="pronto">Pronto</span><?php endif; ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <?php foreach ($lista as $r): ?>
                        <a href="<?= $linkReporte($r) ?>" class="side-item <?= $vistaActiva === $r['codigo'] ? 'activo' : '' ?>" title="<?= e($r['nombre']) ?>">
                            <i class="<?= e($r['icono']) ?>"></i><span class="txt"><?= e($r['menu'] ?? $r['nombre']) ?></span>
                            <?php if (!$r['archivo']): ?><span class="pronto">Pronto</span><?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php endforeach; ?>

            <?php if ($modulo === 'Administración' && $usuario['rol'] === 'admin'): ?>
                <a href="usuarios.php" class="side-item <?= $vistaActiva === 'usuarios' ? 'activo' : '' ?>"><i class="fas fa-users"></i>Usuarios</a>
                <a href="actividad.php" class="side-item <?= $vistaActiva === 'actividad' ? 'activo' : '' ?>"><i class="fas fa-history"></i>Registro de ejecuciones</a>
            <?php endif; ?>
        <?php endforeach; ?>

        <!-- Instalar Reportes como app (reportes_pwa.js la oculta si ya se abrió desde la app instalada) -->
        <a href="#" class="side-item" data-pwa-install title="Instalar Reportes en este equipo" style="display:none"><i class="fas fa-desktop"></i><span class="txt">Instalar app</span></a>
    </nav>

    <div class="side-usuario dropup">
        <button type="button" class="usuario-menu" data-toggle="dropdown" aria-label="Menú de usuario">
            <span class="avatar"><?= e($iniciales) ?></span>
            <span style="min-width:0"><span class="u-nombre d-block"><?= e($usuario['nombre']) ?></span><span class="u-rol"><?= $usuario['rol'] === 'admin' ? 'Administrador' : 'Usuario' ?></span></span>
            <i class="fas fa-ellipsis-v"></i>
        </button>
        <div class="dropdown-menu">
            <span class="dropdown-item-text small text-muted"><?= e($usuario['usuario']) ?></span>
            <div class="dropdown-divider"></div>
            <a href="logout.php?csrf_token=<?= e(csrfToken()) ?>" class="dropdown-item"><i class="fas fa-sign-out-alt mr-2"></i>Cerrar sesión</a>
        </div>
    </div>
</aside>
