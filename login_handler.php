<?php
/* ==============================================================
   login_handler.php — procesa el formulario de login.html
============================================================== */
require_once __DIR__ . '/funciones.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirigir('login.html');
}

$usuario = trim((string)($_POST['username'] ?? ''));
$password = (string)($_POST['password'] ?? '');

// Solo se vuelve a una página interna del sitio.
$volver = (string)($_POST['volver'] ?? '');
if ($volver === '' || !preg_match('#^/?[A-Za-z0-9_\-./?=&%]*$#', $volver) || strpos($volver, '//') !== false || stripos($volver, 'login') !== false) {
    $volver = 'index.php';
}

if (!csrfValidar()) {
    $error = 'La página venció. Volvé a intentar.';
} elseif ($usuario === '' || $password === '') {
    $error = 'Completá usuario y contraseña.';
} elseif (loginFallosIp() >= 20) {
    // Límite por IP (además del bloqueo por usuario): frena las pruebas contra muchos usuarios a la vez
    auditar('login_bloqueado', 'Demasiados intentos desde la IP ' . ipCliente(), $usuario);
    $error = 'Demasiados intentos fallidos desde esta conexión. Probá de nuevo en ' . LOGIN_BLOQUEO_MIN . ' min.';
} else {
    $error = authLogin($usuario, $password);
    if ($error !== null && $error !== AUTH_CAMBIAR_CLAVE) {
        loginRegistrarIp(false);
    }
}

if ($error === null) {
    redirigir($volver);
}
// Contraseña temporal correcta: se da vuelta la hoja para cambiarla.
if ($error === AUTH_CAMBIAR_CLAVE) {
    redirigir('login.html?cambiar=1');
}

$_SESSION['login_error'] = $error;
$_SESSION['login_usuario'] = $usuario;
redirigir('login.html' . ($volver !== 'index.php' ? '?volver=' . urlencode($volver) : ''));
