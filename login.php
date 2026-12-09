<?php
require_once __DIR__ . '/funciones.php';

// Sin usuarios todavía: primero hay que crear el administrador.
if ((int)dbValor('SELECT COUNT(*) FROM usuarios') === 0) {
    redirigir('setup.php');
}
if (usuarioActual() !== null) {
    redirigir('index.php');
}

$error = $_SESSION['login_error'] ?? null;
$usuarioPrevio = $_SESSION['login_usuario'] ?? '';
unset($_SESSION['login_error'], $_SESSION['login_usuario']);
$volver = (string)($_GET['volver'] ?? '');
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Login — Reportes · Logística Antártica S.A.</title>
  <link rel="icon" href="img/logant.png">

  <link href="assets/vendor/fonts/inter.css" rel="stylesheet">
  <link href="assets/vendor/bootstrap5/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/fontawesome6/css/all.min.css" rel="stylesheet" />
  <script src="assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>

  <style>
    :root {
      --brand: #9b3d98;
      --brand-600: #742472;
      --bg-900: #0b1116;
      --bg-800: #111821;
      --card-1: rgba(255,255,255,.08);
      --card-2: rgba(255,255,255,.04);
      --muted: #93a6b2;
    }

    html, body { height: 100%; }
    body {
      margin: 0;
      font-family: 'Inter', system-ui, -apple-system, Segoe UI, Roboto, Helvetica, Arial;
      color: #e7eef3;
      background: radial-gradient(60% 80% at 10% 0%, rgba(155,61,152,.18), transparent 60%),
                  radial-gradient(60% 80% at 100% 20%, rgba(116,36,114,.12), transparent 60%),
                  linear-gradient(180deg, #0a0f14 0%, #0b1116 100%);
      overflow-x: hidden;
    }

    .blob {
      position: fixed; inset: -20% -20% auto auto; width: 60vmax; height: 60vmax;
      background: radial-gradient(circle at 30% 30%, rgba(155,61,152,.25), transparent 55%),
                  radial-gradient(circle at 70% 70%, rgba(116,36,114,.2), transparent 60%);
      filter: blur(60px); opacity: .35; mix-blend-mode: screen; pointer-events: none;
      animation: float 18s ease-in-out infinite alternate;
    }
    @keyframes float { from{ transform: translate3d(-5%, -3%, 0) scale(1);} to{ transform: translate3d(3%, 4%, 0) scale(1.08);} }

    .shell { min-height: 100dvh; display: grid; grid-template-columns: 1fr; }
    @media (min-width: 992px){ .shell { grid-template-columns: 1.1fr .9fr; } }

    .brand-pane { position: relative; padding: clamp(28px, 6vw, 64px); }
    .brand-pane .backdrop {
      position: absolute; inset: 0; background: url('img/fondo01.jpg') center/cover no-repeat; opacity: .28; filter: grayscale(.2) contrast(1.05);
    }
    .brand-pane .overlay { position: absolute; inset: 0; background: linear-gradient(90deg, rgba(11,17,22,.9) 0%, rgba(11,17,22,.2) 80%, transparent 100%); }
    .brand-content { position: relative; z-index: 2; max-width: 720px; }

    .logo { height: clamp(46px, 7vw, 72px); filter: drop-shadow(0 10px 30px rgba(155,61,152,.35)); }
    .hero-title { font-weight: 800; letter-spacing: .2px; }
    .bullet { display:flex; gap:.75rem; align-items:flex-start; }
    .bullet i { color: var(--brand); opacity:.9; margin-top:.15rem; }

    .auth-wrap { display:flex; align-items:center; justify-content:center; padding: 32px 16px; background: linear-gradient(180deg, transparent, rgba(155,61,152,.04) 120%); }
    .auth-card {
      width: 100%; max-width: 460px; position: relative; border-radius: 18px; padding: 28px 24px; background: linear-gradient(180deg, var(--card-1), var(--card-2));
      border: 1px solid rgba(255,255,255,.12); backdrop-filter: blur(14px) saturate(120%);
      box-shadow: 0 20px 60px rgba(0,0,0,.45);
    }
    .auth-card::before {
      content:""; position:absolute; inset: -1px; border-radius: 19px; padding:1px; background: linear-gradient(120deg, rgba(155,61,152,.65), rgba(255,255,255,.04), rgba(155,61,152,.25)); -webkit-mask: linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0); -webkit-mask-composite: xor; mask-composite: exclude; pointer-events:none;
    }

    .logo-wrap { position: relative; display: inline-block; margin-bottom: 8px; }
    .left-badge {
      position: absolute; top: -8px; right: -14px;
      background: linear-gradient(135deg, #742472, #9b3d98);
      color: #fff; font-size: 9px; font-weight: 800; text-transform: uppercase; letter-spacing: 1.5px;
      padding: 3px 9px; border-radius: 20px; box-shadow: 0 4px 12px rgba(155,61,152,.5);
    }

    .muted { color: var(--muted); }

    .form-floating > .form-control, .form-floating > .form-select { background: rgba(255,255,255,.06); border: 1px solid rgba(255,255,255,.18); color:#e7eef3; }
    .form-floating > label { color: #b7c7d0; }
    .form-floating > label::after { background: transparent !important; }
    .form-control:focus { border-color: var(--brand); box-shadow: 0 0 0 .25rem rgba(155,61,152,.25); }

    .btn-brand {
      --bs-btn-bg: var(--brand); --bs-btn-border-color: var(--brand);
      --bs-btn-hover-bg: var(--brand-600); --bs-btn-hover-border-color: var(--brand-600);
      --bs-btn-focus-shadow-rgb: 155,61,152; color:#fff; font-weight:800; letter-spacing:.2px;
    }

    .shake { animation: shake .42s cubic-bezier(.36,.07,.19,.97) both; transform: translate3d(0,0,0); backface-visibility: hidden; perspective: 1000px; }
    @keyframes shake { 10%,90%{transform:translateX(-1px);} 20%,80%{transform:translateX(2px);} 30%,50%,70%{transform:translateX(-4px);} 40%,60%{transform:translateX(4px);} }

    .strength { height: 6px; background: rgba(255,255,255,.1); border-radius: 100px; overflow: hidden; }
    .strength > span { display:block; height:100%; width:0%; background: linear-gradient(90deg, #f87171, #facc15, #22c55e); transition: width .25s ease; }

    .footer { color: var(--muted); font-size: .875rem; }
  </style>
</head>

<body>
  <div class="blob" aria-hidden="true"></div>
  <div class="shell">
    <aside class="brand-pane d-none d-lg-block">
      <div class="backdrop" aria-hidden="true"></div>
      <div class="overlay" aria-hidden="true"></div>
      <div class="brand-content position-relative">
        <img src="img/logant.png" alt="Logística Antártica" class="logo mb-4" />
        <h2 class="hero-title display-6 mb-3">Plataforma de <span style="color:var(--brand)">Reportes</span> para decisiones ágiles</h2>
        <p class="lead text-white-50 mb-4">
          Informes de contabilidad de costos y ventas tomados directamente de <b>SAP Business One</b>.<br>
          Los mismos reportes de SAP, con filtros, gráficos y exportación a Excel.<br>
          Integración directa con el ecosistema <b>Logant</b>.
        </p>
        <div class="d-grid gap-3">
          <div class="bullet"><i class="fa-solid fa-sitemap"></i><p class="mb-0 text-white-50">Contabilidad de costos: distribución, centros de costo y resumen.</p></div>
          <div class="bullet"><i class="fa-solid fa-chart-line"></i><p class="mb-0 text-white-50">Análisis de ventas por cliente, artículo y vendedor.</p></div>
          <div class="bullet"><i class="fa-solid fa-shield-halved"></i><p class="mb-0 text-white-50">Acceso por usuario y permisos por reporte, con registro de cada consulta.</p></div>
        </div>
      </div>
    </aside>

    <main class="auth-wrap">
      <section class="auth-card">

        <div class="text-center mb-3">
          <div class="logo-wrap">
            <img src="img/logant.png" alt="Logística Antártica" style="height:42px" />
            <div class="left-badge">v1.0</div>
          </div>
          <h1 class="h4 mb-0 fw-bold">Logística Antártica S.A.</h1>
          <p class="muted small mb-0 mt-1">Plataforma de Reportes</p>
        </div>

        <?php if ($error): ?>
        <div id="loginAlert" class="alert alert-danger" role="alert">
          <i class="fa-solid fa-triangle-exclamation me-1"></i>
          <?= e($error) ?>
        </div>
        <?php endif; ?>

        <form id="loginForm" class="needs-validation" novalidate method="POST" action="login_handler.php">
          <?= csrfCampo() ?>
          <input type="hidden" name="volver" value="<?= e($volver) ?>" />

          <div class="form-floating mb-3">
            <input type="text" class="form-control" id="username" name="username" placeholder="Usuario" autocomplete="username" value="<?= e($usuarioPrevio) ?>" required />
            <label for="username"><i class="fa-regular fa-user me-1"></i> Usuario</label>
            <div class="invalid-feedback">Ingresá tu usuario.</div>
          </div>

          <div class="form-floating mb-2 position-relative">
            <input type="password" class="form-control" id="password" name="password" placeholder="Contraseña" autocomplete="current-password" required />
            <label for="password"><i class="fa-solid fa-key me-1"></i> Contraseña</label>
            <button type="button" class="btn btn-sm position-absolute end-0 top-50 translate-middle-y me-2 text-light" aria-label="Mostrar u ocultar contraseña" id="togglePass" tabindex="-1" style="background: transparent">
              <i class="fa-regular fa-eye"></i>
            </button>
            <div class="invalid-feedback">Ingresá tu contraseña.</div>
          </div>

          <div class="strength mb-3" aria-hidden="true"><span id="strengthBar"></span></div>

          <div class="d-flex justify-content-between align-items-center mb-3">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" value="1" id="remember" name="remember">
              <label class="form-check-label" for="remember">Recordarme</label>
            </div>
            <span class="small muted">¿Sin acceso? Pedilo a un administrador.</span>
          </div>

          <button id="submitBtn" class="btn btn-brand btn-lg w-100" type="submit">
            <span class="btn-text"><i class="fa-solid fa-right-to-bracket me-2"></i> Ingresar</span>
            <span class="btn-wait d-none"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Verificando…</span>
          </button>
        </form>

        <p class="footer mt-4 mb-0">
          © <?= date('Y') ?> Logística Antártica S.A.
        </p>
      </section>
    </main>
  </div>

  <script src="assets/vendor/bootstrap5/bootstrap.bundle.min.js"></script>
  <script>
    const toggle = document.getElementById('togglePass');
    const pass   = document.getElementById('password');
    toggle?.addEventListener('click', () => {
      const isPwd = pass.type === 'password';
      pass.type = isPwd ? 'text' : 'password';
      toggle.innerHTML = `<i class="fa-regular ${isPwd ? 'fa-eye-slash' : 'fa-eye'}"></i>`;
      pass.focus();
    });

    const form = document.getElementById('loginForm');
    const submitBtn = document.getElementById('submitBtn');
    const btnText = submitBtn.querySelector('.btn-text');
    const btnWait = submitBtn.querySelector('.btn-wait');

    form.addEventListener('submit', function (e) {
      if (!form.checkValidity()) {
        e.preventDefault();
        e.stopPropagation();
        form.classList.add('was-validated');
        document.querySelector('.auth-card').classList.add('shake');
        setTimeout(()=>document.querySelector('.auth-card').classList.remove('shake'), 500);
        return;
      }
      submitBtn.disabled = true;
      btnText.classList.add('d-none');
      btnWait.classList.remove('d-none');
    }, false);

    const strengthBar = document.getElementById('strengthBar');
    pass.addEventListener('input', () => {
      const v = pass.value || '';
      strengthBar.style.width = Math.min(100, v.length * 10) + '%';
    });

    (function loadStoredUser() {
      try {
        const savedUser = localStorage.getItem('rpt_remember_user') || '';
        const savedFlag = localStorage.getItem('rpt_remember_flag') === '1';
        const campo = document.getElementById('username');
        if (savedUser && !campo.value) campo.value = savedUser;
        document.getElementById('remember').checked = savedFlag;
        if (campo.value) pass.focus(); else campo.focus();
      } catch (e) {}
    })();

    form.addEventListener('submit', function () {
      try {
        if (document.getElementById('remember').checked) {
          localStorage.setItem('rpt_remember_user', document.getElementById('username').value.trim());
          localStorage.setItem('rpt_remember_flag', '1');
        } else {
          localStorage.removeItem('rpt_remember_user');
          localStorage.removeItem('rpt_remember_flag');
        }
      } catch (e) {}
    });

    <?php if ($error): ?>
    document.querySelector('.auth-card').classList.add('shake');
    <?php endif; ?>
  </script>
</body>
</html>
