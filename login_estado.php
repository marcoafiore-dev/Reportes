<?php
/* ==============================================================
   login_estado.php — lo consulta login.html al cargar (es estático):
   devuelve el token CSRF, el error del último intento (si hubo) y si
   hay que ir a setup.php o ya hay sesión iniciada. También si hay un
   cambio de contraseña pendiente (primer ingreso) y sus mensajes.
============================================================== */
require_once __DIR__ . '/funciones.php';

$error = $_SESSION['login_error'] ?? null;
$usuarioPrevio = $_SESSION['login_usuario'] ?? '';
$mensaje = $_SESSION['login_ok'] ?? null;
$errorCambio = $_SESSION['cambio_error'] ?? null;
unset($_SESSION['login_error'], $_SESSION['login_usuario'], $_SESSION['login_ok'], $_SESSION['cambio_error']);
$cambio = cambioClavePendiente();

responderJson([
    'setup'      => (int)dbValor('SELECT COUNT(*) FROM usuarios') === 0,
    'logueado'   => usuarioActual() !== null,
    'csrf_token' => csrfToken(),
    'error'      => $error,
    'usuario'    => $usuarioPrevio,
    'mensaje'    => $mensaje,
    'cambio'     => $cambio ? ['usuario' => $cambio['usuario'], 'nombre' => $cambio['nombre']] : null,
    'cambio_error' => $errorCambio,
]);
