<?php
/* ==============================================================
   cambiar_clave_handler.php — cambio de contraseña obligatorio del
   primer ingreso (o después de que un administrador la resetea).
   Lo usa la "página de atrás" de login.html.

   Requiere el pedido pendiente que deja authLogin() en la sesión
   ($_SESSION['cambio_clave'], vence a los CAMBIO_CLAVE_MIN minutos).
   Al guardar: vuelve al login para ingresar con la contraseña nueva.
============================================================== */
require_once __DIR__ . '/funciones.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirigir('login.html');
}

$pend = cambioClavePendiente();

// "Volver al inicio de sesión": se descarta el cambio pendiente.
if (($_POST['accion'] ?? '') === 'cancelar') {
    unset($_SESSION['cambio_clave']);
    redirigir('login.html');
}

if (!$pend) {
    $_SESSION['login_error'] = 'Pasó demasiado tiempo. Volvé a ingresar con tu contraseña actual.';
    redirigir('login.html');
}

$actual = (string)($_POST['actual'] ?? '');
$nueva = (string)($_POST['nueva'] ?? '');
$repetir = (string)($_POST['repetir'] ?? '');

$error = null;
$u = dbFila('SELECT id, usuario, password_hash, activo FROM usuarios WHERE id = ?', [(int)$pend['id']]);
if (!csrfValidar()) {
    $error = 'La página venció. Volvé a intentar.';
} elseif (!$u || !(int)$u['activo']) {
    unset($_SESSION['cambio_clave']);
    $_SESSION['login_error'] = 'Tu usuario está inhabilitado. Consultá con un administrador.';
    redirigir('login.html');
} elseif ($actual === '' || $nueva === '' || $repetir === '') {
    $error = 'Completá los tres campos.';
} elseif (!password_verify($actual, $u['password_hash'])) {
    $error = 'La contraseña actual no es correcta.';
} elseif ($nueva !== $repetir) {
    $error = 'La contraseña nueva y su repetición no coinciden.';
} elseif ($nueva === $actual) {
    $error = 'La contraseña nueva tiene que ser distinta de la actual.';
} elseif (($motivo = clavePolitica($nueva, (string)$u['usuario'])) !== '') {
    $error = $motivo;
}

if ($error !== null) {
    $_SESSION['cambio_error'] = $error;
    redirigir('login.html?cambiar=1');
}

dbq('UPDATE usuarios SET password_hash = ?, debe_cambiar_clave = 0, intentos_fallidos = 0, bloqueado_hasta = NULL WHERE id = ?',
    [password_hash($nueva, PASSWORD_DEFAULT), (int)$u['id']]);
unset($_SESSION['cambio_clave']);
auditar('cambio_password', 'cambio de contraseña temporal', (string)$u['usuario'], (int)$u['id']);
session_regenerate_id(true);
$_SESSION['login_ok'] = 'Contraseña actualizada. Ingresá con tu contraseña nueva.';
$_SESSION['login_usuario'] = $u['usuario'];
redirigir('login.html?listo=1');
