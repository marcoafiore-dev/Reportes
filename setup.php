<?php
/* ==============================================================
   setup.php — creación del PRIMER administrador.
   Solo funciona mientras la tabla usuarios esté vacía; después
   redirige al login. Antes, importá install.sql en phpMyAdmin.
============================================================== */
require_once __DIR__ . '/funciones.php';

try {
    $cantidad = (int)dbValor('SELECT COUNT(*) FROM usuarios');
} catch (mysqli_sql_exception $ex) {
    http_response_code(500);
    exit('Falta crear las tablas: importá install.sql en phpMyAdmin (base ' . e($dbname) . ') y recargá esta página.');
}
if ($cantidad > 0) {
    redirigir('login.html');
}

$errores = [];
$datos = ['usuario' => '', 'nombre' => '', 'email' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($datos as $k => $_) {
        $datos[$k] = trim((string)($_POST[$k] ?? ''));
    }
    $pass  = (string)($_POST['password'] ?? '');
    $pass2 = (string)($_POST['password2'] ?? '');

    if (!csrfValidar()) $errores[] = 'La página venció. Volvé a intentar.';
    if ($datos['usuario'] === '') $errores[] = 'Completá el usuario.';
    if ($datos['nombre'] === '') $errores[] = 'Completá el nombre.';
    if ($datos['email'] !== '' && !filter_var($datos['email'], FILTER_VALIDATE_EMAIL)) $errores[] = 'El email no es válido.';
    if ($pass === '') $errores[] = 'Completá la contraseña.';
    if ($pass !== $pass2) $errores[] = 'Las contraseñas no coinciden.';

    if (!$errores) {
        dbq("INSERT INTO usuarios (usuario, nombre, email, password_hash, rol) VALUES (?, ?, ?, ?, 'admin')",
            [$datos['usuario'], $datos['nombre'], $datos['email'] ?: null, password_hash($pass, PASSWORD_DEFAULT)]);
        sincronizarReportes();
        authLogin($datos['usuario'], $pass);
        flash('success', 'Administrador creado. ¡Bienvenido!');
        redirigir('index.php');
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Configuración inicial — Reportes · Logística Antártica S.A.</title>
  <link rel="icon" href="img/logant.png">
  <link href="assets/vendor/fonts/inter.css" rel="stylesheet">
  <link href="assets/vendor/fontawesome6/css/all.min.css" rel="stylesheet" />
  <style>
    :root { --marca: #9b3d98; --marca-600: #742472; --marca-700: #5e1d5c; --marca-50: #f6eef6; --bg: #f5f6f8; --borde: #e5e7eb; --texto: #111827; --texto-2: #4b5563; --muted: #8a93a0; --mal: #b91c1c; }
    * { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 40px 16px; font-family: 'Inter', system-ui, sans-serif; color: var(--texto); background: var(--bg); -webkit-font-smoothing: antialiased; }
    .caja { width: 100%; max-width: 460px; background: #fff; border: 1px solid var(--borde); border-radius: 14px; padding: 32px 30px; }
    .logo { display: flex; align-items: center; gap: 10px; margin-bottom: 22px; }
    .logo img { height: 30px; }
    .logo b { font-size: 15px; }
    .paso { display: inline-block; font-size: 11.5px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--marca-600); background: var(--marca-50); border-radius: 999px; padding: 3px 10px; margin-bottom: 12px; }
    h1 { font-size: 22px; font-weight: 700; letter-spacing: -.02em; margin: 0 0 6px; }
    .sub { color: var(--texto-2); font-size: 14px; margin: 0 0 24px; }
    .errores { background: #fef2f2; color: var(--mal); border: 1px solid #fecaca; border-radius: 8px; padding: 10px 12px; font-size: 13px; margin-bottom: 18px; }
    label { display: block; font-size: 13px; font-weight: 600; color: var(--texto-2); margin-bottom: 6px; }
    label small { font-weight: 400; color: var(--muted); }
    input { width: 100%; height: 42px; border: 1px solid var(--borde); border-radius: 8px; padding: 0 12px; font: 14px 'Inter', sans-serif; color: var(--texto); margin-bottom: 16px; }
    input:focus { outline: none; border-color: var(--marca); box-shadow: 0 0 0 4px var(--marca-50); }
    .dos { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
    button { width: 100%; height: 46px; border: 0; border-radius: 8px; background: var(--marca-600); color: #fff; font: 600 15px 'Inter', sans-serif; cursor: pointer; margin-top: 6px; }
    button:hover { background: var(--marca-700); }
    .nota { margin-top: 18px; font-size: 12.5px; color: var(--muted); display: flex; gap: 8px; }
  </style>
</head>
<body>
  <section class="caja">
    <div class="logo"><img src="img/logant.png" alt="" onerror="this.remove()"><b>Reportes Logant</b></div>
    <span class="paso">Configuración inicial</span>
    <h1>Creá el administrador</h1>
    <p class="sub">Es el primer usuario de la plataforma. Después vas a poder crear el resto desde Administración › Usuarios.</p>
    <?php if ($errores): ?>
      <div class="errores"><?= implode('<br>', array_map('e', $errores)) ?></div>
    <?php endif; ?>
    <form method="post">
      <?= csrfCampo() ?>
      <label for="u">Usuario</label>
      <input type="text" id="u" name="usuario" maxlength="50" value="<?= e($datos['usuario']) ?>" required autofocus>
      <label for="n">Nombre y apellido</label>
      <input type="text" id="n" name="nombre" value="<?= e($datos['nombre']) ?>" required>
      <label for="m">Email <small>(opcional)</small></label>
      <input type="email" id="m" name="email" value="<?= e($datos['email']) ?>">
      <div class="dos">
        <div><label for="p1">Contraseña</label><input type="password" id="p1" name="password" autocomplete="new-password" required></div>
        <div><label for="p2">Repetir</label><input type="password" id="p2" name="password2" autocomplete="new-password" required></div>
      </div>
      <button type="submit"><i class="fa-solid fa-user-shield"></i>&nbsp; Crear administrador</button>
    </form>
    <div class="nota"><i class="fa-solid fa-circle-info" style="margin-top:2px"></i>Esta pantalla se desactiva sola una vez creado el primer usuario.</div>
  </section>
</body>
</html>
