<?php
/* ==============================================================
   usuarios.php — ABM de usuarios y permisos por reporte (solo admin).
   Los admin ven todos los reportes; a los usuarios comunes se les
   asignan reportes puntuales.
   - Al crear un usuario (o cambiarle la contraseña) queda marcado para
     que la cambie en su primer ingreso (debe_cambiar_clave).
   - Inhabilitar: no puede ingresar ni ver nada (si tenía la sesión
     abierta, se le corta en el próximo clic). Eliminar: se borra el
     usuario y sus permisos; su historial queda en el registro.
============================================================== */
require_once __DIR__ . '/funciones.php';
$yo = requerirAdmin();
sincronizarReportes();

$reportes = catalogoReportes();
foreach ($reportes as $c => &$r) { $r['codigo'] = $c; }
unset($r);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfValidar()) {
        flash('error', 'La página venció. Volvé a intentar.');
        redirigir('usuarios.php');
    }
    $accion = (string)($_POST['accion'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $nombre = trim((string)($_POST['nombre'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $rol = ($_POST['rol'] ?? 'usuario') === 'admin' ? 'admin' : 'usuario';
    $activo = isset($_POST['activo']) ? 1 : 0;
    $permisos = array_values(array_intersect(array_keys($reportes), (array)($_POST['permisos'] ?? [])));
    $pass = (string)($_POST['password'] ?? '');

    $error = null;
    if ($accion === 'crear' || $accion === 'editar') {
        if ($nombre === '') $error = 'Completá el nombre.';
        elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $error = 'El email no es válido.';
    }
    if ($accion === 'crear') {
        $usuario = trim((string)($_POST['usuario'] ?? ''));
        if (!$error && $usuario === '') $error = 'Completá el usuario.';
        if (!$error && $pass === '') $error = 'Completá la contraseña.';
        if (!$error && ($m = clavePolitica($pass, $usuario)) !== '') $error = $m;
        if (!$error && dbValor('SELECT 1 FROM usuarios WHERE usuario = ?', [$usuario])) $error = "Ya existe el usuario \"$usuario\".";
        if (!$error) {
            $conn->begin_transaction();
            dbq('INSERT INTO usuarios (usuario, nombre, email, password_hash, rol, activo, debe_cambiar_clave) VALUES (?, ?, ?, ?, ?, ?, 1)',
                [$usuario, $nombre, $email ?: null, password_hash($pass, PASSWORD_DEFAULT), $rol, $activo]);
            $nuevoId = (int)$conn->insert_id;
            foreach ($rol === 'admin' ? [] : $permisos as $c) {
                dbq('INSERT INTO permisos_reporte (usuario_id, reporte_codigo) VALUES (?, ?)', [$nuevoId, $c]);
            }
            $conn->commit();
            auditar('usuario_alta', "Alta de $usuario (rol $rol, " . ($activo ? 'activo' : 'inactivo') . ')');
            flash('success', "Usuario \"$usuario\" creado. En su primer ingreso va a tener que cambiar la contraseña.");
        }
    } elseif ($accion === 'editar') {
        if (!$error && $id === $yo['id'] && ($rol !== 'admin' || !$activo)) $error = 'No podés quitarte el rol de administrador ni desactivarte a vos mismo.';
        if (!$error && $pass !== '' && ($m = clavePolitica($pass, (string)dbValor('SELECT usuario FROM usuarios WHERE id = ?', [$id]))) !== '') $error = $m;
        if (!$error) {
            $conn->begin_transaction();
            dbq('UPDATE usuarios SET nombre = ?, email = ?, rol = ?, activo = ? WHERE id = ?', [$nombre, $email ?: null, $rol, $activo, $id]);
            if ($pass !== '') {
                // Contraseña puesta por un administrador: el usuario la cambia al ingresar
                // (salvo que sea el propio administrador cambiando la suya).
                dbq('UPDATE usuarios SET password_hash = ?, intentos_fallidos = 0, bloqueado_hasta = NULL, debe_cambiar_clave = ? WHERE id = ?',
                    [password_hash($pass, PASSWORD_DEFAULT), $id === (int)$yo['id'] ? 0 : 1, $id]);
            }
            dbq('DELETE FROM permisos_reporte WHERE usuario_id = ?', [$id]);
            foreach ($rol === 'admin' ? [] : $permisos as $c) {
                dbq('INSERT INTO permisos_reporte (usuario_id, reporte_codigo) VALUES (?, ?)', [$id, $c]);
            }
            $conn->commit();
            auditar('usuario_edicion', "Usuario #$id: rol $rol, " . ($activo ? 'activo' : 'inactivo') . ', ' . count($permisos) . ' reportes' . ($pass !== '' ? ', contraseña blanqueada' : ''));
            flash('success', 'Cambios guardados.' . ($pass !== '' ? ($id === (int)$yo['id'] ? ' Se actualizó tu contraseña.' : ' Se actualizó la contraseña: el usuario va a tener que cambiarla al ingresar.') : ''));
        }
    } elseif ($accion === 'inhabilitar' || $accion === 'habilitar') {
        $obj = dbFila('SELECT usuario FROM usuarios WHERE id = ?', [$id]);
        if (!$obj) $error = 'El usuario no existe.';
        elseif ($id === (int)$yo['id']) $error = 'No podés inhabilitarte a vos mismo.';
        else {
            dbq('UPDATE usuarios SET activo = ? WHERE id = ?', [$accion === 'habilitar' ? 1 : 0, $id]);
            auditar('usuario_' . $accion, "Usuario #$id {$obj['usuario']}");
            flash('success', $accion === 'habilitar' ? "Usuario \"{$obj['usuario']}\" habilitado." : "Usuario \"{$obj['usuario']}\" inhabilitado: ya no puede ingresar.");
        }
    } elseif ($accion === 'eliminar') {
        $obj = dbFila('SELECT usuario, rol FROM usuarios WHERE id = ?', [$id]);
        if (!$obj) $error = 'El usuario no existe.';
        elseif ($id === (int)$yo['id']) $error = 'No podés eliminarte a vos mismo.';
        elseif ($obj['rol'] === 'admin' && (int)dbValor("SELECT COUNT(*) FROM usuarios WHERE rol = 'admin' AND activo = 1 AND id <> ?", [$id]) === 0) $error = 'Tiene que quedar al menos un administrador activo.';
        else {
            dbq('DELETE FROM permisos_reporte WHERE usuario_id = ?', [$id]);
            dbq('DELETE FROM usuarios WHERE id = ?', [$id]);
            auditar('usuario_baja', "Eliminó al usuario #$id {$obj['usuario']} ({$obj['rol']})");
            flash('success', "Usuario \"{$obj['usuario']}\" eliminado.");
        }
    } elseif ($accion === 'desbloquear') {
        dbq('UPDATE usuarios SET intentos_fallidos = 0, bloqueado_hasta = NULL WHERE id = ?', [$id]);
        auditar('usuario_desbloqueo', "Usuario #$id");
        flash('success', 'Usuario desbloqueado.');
    } else {
        $error = 'Acción inválida.';
    }
    if ($error) flash('error', $error);
    redirigir('usuarios.php');
}

$usuarios = dbFilas('SELECT id, usuario, nombre, email, rol, activo, debe_cambiar_clave, bloqueado_hasta, ultimo_login FROM usuarios ORDER BY activo DESC, nombre');
$permisosPorUsuario = [];
foreach (dbFilas('SELECT usuario_id, reporte_codigo FROM permisos_reporte') as $p) {
    $permisosPorUsuario[(int)$p['usuario_id']][] = $p['reporte_codigo'];
}
foreach ($usuarios as &$u) {
    $u['permisos'] = $permisosPorUsuario[(int)$u['id']] ?? [];
    $u['bloqueado'] = $u['bloqueado_hasta'] !== null && strtotime($u['bloqueado_hasta']) > time();
}
unset($u);

$usuario = $yo;
$tituloPagina = 'Usuarios';
$subtituloPagina = 'Administradores ven todos los reportes. A los usuarios comunes se les asignan reportes puntuales.';
$vistaActiva = 'usuarios';
$migas = ['Administración', 'Usuarios'];
include __DIR__ . '/header.php';
?>
<?php
$totAdmin = count(array_filter($usuarios, fn($x) => $x['rol'] === 'admin'));
$totActivos = count(array_filter($usuarios, fn($x) => (int)$x['activo'] && !$x['bloqueado']));
$totBloq = count(array_filter($usuarios, fn($x) => $x['bloqueado']));
$totInac = count(array_filter($usuarios, fn($x) => !(int)$x['activo']));
?>
<section class="kpis">
    <div class="kpi"><div class="kpi-l">Usuarios</div><div class="kpi-v"><?= count($usuarios) ?></div><div class="kpi-d"><?= $totActivos ?> activos</div></div>
    <div class="kpi"><div class="kpi-l">Administradores</div><div class="kpi-v"><?= $totAdmin ?></div><div class="kpi-d">ven todos los reportes</div></div>
    <div class="kpi"><div class="kpi-l">Usuarios comunes</div><div class="kpi-v"><?= count($usuarios) - $totAdmin ?></div><div class="kpi-d">con reportes asignados</div></div>
    <div class="kpi"><div class="kpi-l">Inhabilitados o bloqueados</div><div class="kpi-v <?= $totBloq ? 'neg' : '' ?>"><?= $totInac + $totBloq ?></div><div class="kpi-d"><?= $totInac ?> inhabilitado<?= $totInac === 1 ? '' : 's' ?> · <?= $totBloq ?> por intentos fallidos</div></div>
</section>

<section class="card-r">
    <div class="card-r-h">
        <h3>Usuarios de la plataforma</h3><span class="sub num"><?= count($usuarios) ?></span>
        <div class="der"><button type="button" class="btn-r primario chico" id="btn-nuevo"><i class="fas fa-plus"></i>Nuevo usuario</button></div>
    </div>
    <div class="card-r-b" style="padding:12px 0 14px">
        <div class="tabla-wrap">
        <table class="tabla-reporte" id="tabla-usuarios">
            <thead><tr><th>Usuario</th><th>Nombre</th><th>Rol</th><th>Reportes</th><th>Estado</th><th class="r">Último ingreso</th><th class="r"></th></tr></thead>
            <tbody>
            <?php foreach ($usuarios as $u): ?>
                <tr>
                    <td class="cod"><?= e($u['usuario']) ?></td>
                    <td><?= e($u['nombre']) ?><?php if ($u['email']): ?><div class="small text-muted"><?= e($u['email']) ?></div><?php endif; ?></td>
                    <td><?= $u['rol'] === 'admin' ? '<span class="pill marca">Administrador</span>' : '<span class="pill">Usuario</span>' ?></td>
                    <td class="text-muted"><?= $u['rol'] === 'admin' ? 'Todos' : (count($u['permisos']) ? count($u['permisos']) . ' asignado' . (count($u['permisos']) > 1 ? 's' : '') : '<span style="color:var(--mal)">Ninguno</span>') ?></td>
                    <td>
                        <?php if (!(int)$u['activo']): ?><span class="estado-punto no">Inhabilitado</span>
                        <?php elseif ($u['bloqueado']): ?><span class="estado-punto" style="--c:#ef4444;color:var(--mal)">Bloqueado</span>
                        <?php else: ?><span class="estado-punto si">Activo</span><?php endif; ?>
                        <?php if ((int)$u['debe_cambiar_clave'] && (int)$u['activo']): ?><div><span class="pill aviso mt-1" title="Ingresó o va a ingresar con una contraseña temporal">Debe cambiar la contraseña</span></div><?php endif; ?>
                    </td>
                    <td class="r num text-nowrap" data-order="<?= e($u['ultimo_login'] ?? '') ?>"><?= $u['ultimo_login'] ? date('d/m/Y H:i', strtotime($u['ultimo_login'])) : '<span class="text-muted">Nunca</span>' ?></td>
                    <td class="r text-nowrap">
                        <?php if ($u['bloqueado']): ?>
                            <form method="post" class="d-inline"><?= csrfCampo() ?><input type="hidden" name="accion" value="desbloquear"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                <button class="btn-r chico" title="Desbloquear"><i class="fas fa-unlock"></i>Desbloquear</button></form>
                        <?php endif; ?>
                        <button type="button" class="btn-r chico btn-editar" data-usuario='<?= e(json_encode(array_intersect_key($u, array_flip(['id', 'usuario', 'nombre', 'email', 'rol', 'activo', 'permisos'])), JSON_UNESCAPED_UNICODE)) ?>'>
                            <i class="fas fa-pen"></i>Editar
                        </button>
                        <?php if ((int)$u['id'] !== (int)$yo['id']): ?>
                            <form method="post" class="d-inline form-accion" data-usuario="<?= e($u['usuario']) ?>"><?= csrfCampo() ?><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                <?php if ((int)$u['activo']): ?>
                                    <button class="btn-r chico" name="accion" value="inhabilitar" title="No va a poder ingresar ni ver nada"><i class="fas fa-user-slash"></i>Inhabilitar</button>
                                <?php else: ?>
                                    <button class="btn-r chico" name="accion" value="habilitar" title="Vuelve a poder ingresar"><i class="fas fa-user-check" style="color:var(--ok)"></i>Habilitar</button>
                                <?php endif; ?>
                                <button class="btn-r chico peligro" name="accion" value="eliminar" title="Eliminar el usuario"><i class="fas fa-trash-alt"></i></button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
</section>

<div class="modal fade" id="modal-usuario" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form method="post" class="modal-content" id="form-usuario" autocomplete="off">
            <?= csrfCampo() ?>
            <input type="hidden" name="accion" value="crear">
            <input type="hidden" name="id" value="">
            <div class="modal-header"><h5 class="modal-title">Nuevo usuario</h5><button type="button" class="close" data-dismiss="modal" aria-label="Cerrar"><span>&times;</span></button></div>
            <div class="modal-body">
                <div class="form-row">
                    <div class="form-group col-md-4">
                        <label class="form-lbl">Usuario</label>
                        <input type="text" name="usuario" class="form-control" maxlength="50" required>
                    </div>
                    <div class="form-group col-md-4">
                        <label class="form-lbl">Nombre y apellido</label>
                        <input type="text" name="nombre" class="form-control" required>
                    </div>
                    <div class="form-group col-md-4">
                        <label class="form-lbl">Email</label>
                        <input type="email" name="email" class="form-control">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group col-md-4">
                        <label class="form-lbl">Rol</label>
                        <select name="rol" class="form-control">
                            <option value="usuario">Usuario</option>
                            <option value="admin">Administrador</option>
                        </select>
                    </div>
                    <div class="form-group col-md-5">
                        <label class="form-lbl">Contraseña <span class="text-muted" style="font-weight:400" id="ayuda-pass"></span></label>
                        <input type="password" name="password" class="form-control" autocomplete="new-password" minlength="8" placeholder="Mín. 8, letras y números">
                    </div>
                    <div class="form-group col-md-3 d-flex align-items-end">
                        <div class="custom-control custom-switch mb-2">
                            <input type="checkbox" class="custom-control-input" id="sw-activo" name="activo" checked>
                            <label class="custom-control-label" for="sw-activo">Habilitado</label>
                        </div>
                    </div>
                </div>
                <div class="nota info" id="nota-clave" style="margin-top:-4px"><i class="fas fa-key"></i><div>Es una <b>contraseña temporal</b>: en su primer ingreso el sistema le va a pedir que la cambie por una propia.</div></div>
                <div id="bloque-permisos">
                    <label class="form-lbl d-block">Reportes que puede ver</label>
                    <div class="permisos-lista">
                        <?php foreach (arbolReportes($reportes) as $modulo => $subs): foreach ($subs as $sub => $defs): ?>
                            <div class="permisos-grupo"><?= e($modulo . ($sub !== '' ? ' › ' . $sub : '')) ?></div>
                            <?php foreach ($defs as $d): ?>
                                <div class="custom-control custom-checkbox">
                                    <input type="checkbox" class="custom-control-input" id="perm-<?= e($d['codigo']) ?>" name="permisos[]" value="<?= e($d['codigo']) ?>">
                                    <label class="custom-control-label" for="perm-<?= e($d['codigo']) ?>"><?= e($d['nombre']) ?>
                                        <?php if (!$d['archivo']): ?><span class="pill ml-1">Pronto</span><?php endif; ?></label>
                                </div>
                            <?php endforeach; ?>
                        <?php endforeach; endforeach; ?>
                    </div>
                </div>
                <div id="nota-admin" class="nota info mb-0" style="display:none"><i class="fas fa-info-circle"></i><div>Los administradores ven todos los reportes y gestionan usuarios.</div></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-r" data-dismiss="modal">Cancelar</button>
                <button type="submit" class="btn-r primario"><i class="fas fa-check"></i>Guardar</button>
            </div>
        </form>
    </div>
</div>
<?php ob_start(); ?>
<script>
$(function () {
    $('#tabla-usuarios').DataTable({
        order: [],
        columnDefs: [{ orderable: false, targets: -1 }]
    });
    const $m = $('#modal-usuario'), f = document.getElementById('form-usuario');
    const sincronizarRol = () => {
        const admin = f.rol.value === 'admin';
        $('#bloque-permisos').toggle(!admin);
        $('#nota-admin').toggle(admin);
    };
    $(f.rol).on('change', sincronizarRol);

    $('#btn-nuevo').on('click', function () {
        f.reset();
        f.accion.value = 'crear'; f.id.value = '';
        $(f.usuario).prop('readonly', false).prop('required', true);
        $(f.password).prop('required', true);
        $('#ayuda-pass').text('(temporal)');
        $('#nota-clave').show();
        $m.find('.modal-title').text('Nuevo usuario');
        sincronizarRol();
        $m.modal('show');
    });
    // Inhabilitar / eliminar: confirmación antes de enviar.
    $('#tabla-usuarios').on('click', '.form-accion button', function (ev) {
        ev.preventDefault();
        const $f = $(this).closest('form'), accion = this.value, quien = $f.data('usuario');
        const textos = {
            inhabilitar: ['¿Inhabilitar a "' + quien + '"?', 'No va a poder ingresar ni ver ningún reporte. Si está conectado, se le corta la sesión. Lo podés volver a habilitar cuando quieras.', 'Inhabilitar'],
            habilitar: ['¿Habilitar a "' + quien + '"?', 'Va a poder volver a ingresar con su contraseña.', 'Habilitar'],
            eliminar: ['¿Eliminar a "' + quien + '"?', 'Se borra el usuario y sus permisos. No se puede deshacer. Su historial queda en el registro de ejecuciones. Si solo querés que no ingrese, usá Inhabilitar.', 'Eliminar'],
        }[accion];
        Swal.fire({ icon: accion === 'eliminar' ? 'warning' : 'question', title: textos[0], text: textos[1], showCancelButton: true,
            confirmButtonText: textos[2], cancelButtonText: 'Cancelar', confirmButtonColor: accion === 'eliminar' ? '#b42318' : '#742472', reverseButtons: true })
            .then(r => { if (r.isConfirmed) { $f.append($('<input type="hidden" name="accion">').val(accion)); $f[0].submit(); } });
    });

    $('#tabla-usuarios').on('click', '.btn-editar', function () {
        const u = $(this).data('usuario');
        f.reset();
        f.accion.value = 'editar'; f.id.value = u.id;
        f.usuario.value = u.usuario; $(f.usuario).prop('readonly', true).prop('required', false);
        f.nombre.value = u.nombre; f.email.value = u.email || ''; f.rol.value = u.rol;
        $(f.password).prop('required', false);
        $('#ayuda-pass').text('(dejala vacía para no cambiarla)');
        $('#nota-clave').toggle(String(u.id) !== '<?= (int)$yo['id'] ?>');
        $('#sw-activo').prop('checked', String(u.activo) === '1');
        $(f).find('[name="permisos[]"]').each(function () { this.checked = (u.permisos || []).includes(this.value); });
        $m.find('.modal-title').text('Editar ' + u.usuario);
        sincronizarRol();
        $m.modal('show');
    });
});
</script>
<?php $jsPagina = ob_get_clean(); include __DIR__ . '/footer.php'; ?>
