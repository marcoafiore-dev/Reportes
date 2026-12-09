<?php
// Bloqueo de acceso directo por URL.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(403); exit; }
/* ==============================================================
   funciones.php — se incluye al principio de cada vista y ajax.
   Sesión, login, permisos, catálogo de reportes, caché y log.
   La base de datos se usa SOLO con $conn de db_connection.php.
============================================================== */

define('APP_NOMBRE', 'Reportes Logant');
define('CACHE_TTL_ABIERTO', 15 * 60);       // rango que incluye el mes en curso
define('CACHE_TTL_CERRADO', 7 * 24 * 3600); // meses ya cerrados
define('MAX_DIAS_RANGO', 800);
// Subirlo cuando cambia lo que arma un informe: invalida los resultados guardados en caché.
define('VERSION_INFORMES', '5');
define('LOGIN_MAX_INTENTOS', 5);
define('LOGIN_BLOQUEO_MIN', 15);
define('SESION_INACTIVIDAD', 2 * 3600);

date_default_timezone_set('America/Argentina/Ushuaia');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once __DIR__ . '/db_connection.php';
require_once __DIR__ . '/sap_service_layer.php';

$conn->query("SET time_zone = '" . date('P') . "'");

/* ==============================================================
   🔒 Seguridad general (HTTPS, headers, errores)
============================================================== */
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
if (PHP_SAPI !== 'cli') {
    $__https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $__host  = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if (!$__https && $__host !== '' && strpos($__host, 'localhost') !== 0 && strpos($__host, '127.0.0.1') !== 0) {
        header('Location: https://' . $_SERVER['HTTP_HOST'] . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }
    if (!headers_sent()) {
        header_remove('X-Powered-By');
        // nosniff, X-Frame-Options y Referrer-Policy los pone web.config
        header("Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; object-src 'none'; form-action 'self' https://login.microsoftonline.com");
        header('Permissions-Policy: geolocation=(), camera=(), microphone=(), payment=()');
        if ($__https) header('Strict-Transport-Security: max-age=31536000');
    }
    unset($__https, $__host);
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.use_only_cookies', '1');
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('RPTSESSID');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

/* ==============================================================
   🗄️ Base de datos (mysqli, con sentencias preparadas)
============================================================== */

/** Ejecuta una consulta preparada sobre $conn y devuelve el statement. */
function dbq(string $sql, array $params = []): mysqli_stmt {
    global $conn;
    $st = $conn->prepare($sql);
    if ($params) {
        $tipos = '';
        foreach ($params as $p) {
            $tipos .= is_int($p) ? 'i' : (is_float($p) ? 'd' : 's');
        }
        $st->bind_param($tipos, ...$params);
    }
    $st->execute();
    return $st;
}

function dbFilas(string $sql, array $params = []): array {
    $res = dbq($sql, $params)->get_result();
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

function dbFila(string $sql, array $params = []): ?array {
    $res = dbq($sql, $params)->get_result();
    return $res ? ($res->fetch_assoc() ?: null) : null;
}

/** Primera columna de la primera fila (o null). */
function dbValor(string $sql, array $params = []) {
    $res = dbq($sql, $params)->get_result();
    $f = $res ? $res->fetch_row() : null;
    return $f[0] ?? null;
}

/* ==============================================================
   🧰 Helpers
============================================================== */
function e($valor): string {
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrfToken(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrfCampo(): string {
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}

/** Valida el token que viene por POST (csrf_token) o por header X-CSRF-Token. */
function csrfValidar(): bool {
    $enviado = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($enviado) && $enviado !== '' && hash_equals(csrfToken(), $enviado);
}

function responderJson(array $datos, int $http = 200): void {
    while (ob_get_level()) {
        ob_end_clean();
    }
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function redirigir(string $url): void {
    header('Location: ' . $url);
    exit;
}

/** Mensaje para mostrar con SweetAlert2 en la próxima página. */
function flash(string $tipo, string $mensaje): void {
    $_SESSION['flash'] = ['tipo' => $tipo, 'mensaje' => $mensaje];
}

function flashTomar(): ?array {
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

/* ==============================================================
   🛡️ Auditoría, límite por IP y política de contraseñas
   Tablas seg_auditoria y seg_login_intentos (sql/seguridad_reportes.sql).
   Si no existen, el sistema sigue funcionando y lo deja en el log de PHP.
============================================================== */
function ipCliente(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

function auditar(string $accion, string $detalle = '', ?string $usuario = null, ?int $usuarioId = null): void {
    try {
        $u = $_SESSION['usuario'] ?? null;
        dbq('INSERT INTO seg_auditoria (fecha, id_usuario, usuario, accion, detalle, ip, user_agent, script) VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?)', [
            (int)($usuarioId ?? ($u['id'] ?? 0)),
            mb_substr((string)($usuario ?? ($u['usuario'] ?? '')), 0, 100),
            mb_substr($accion, 0, 60),
            mb_substr($detalle, 0, 1000),
            ipCliente(),
            mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            mb_substr(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), 0, 100),
        ]);
    } catch (Throwable $t) {
        error_log('[reportes] Auditoría no disponible: ' . $t->getMessage());
    }
}

/** Fallos de login desde la IP actual en la ventana de bloqueo (complementa el bloqueo por usuario). */
function loginFallosIp(): int {
    try {
        return (int)dbValor('SELECT COUNT(*) FROM seg_login_intentos WHERE clave = ? AND exito = 0 AND creado > DATE_SUB(NOW(), INTERVAL ? MINUTE)',
            ['ip:' . ipCliente(), LOGIN_BLOQUEO_MIN]);
    } catch (Throwable $t) {
        error_log('[reportes] seg_login_intentos no disponible: ' . $t->getMessage());
        return 0;
    }
}

function loginRegistrarIp(bool $exito): void {
    try {
        dbq('INSERT INTO seg_login_intentos (clave, ip, exito, creado) VALUES (?, ?, ?, NOW())', ['ip:' . ipCliente(), ipCliente(), $exito ? 1 : 0]);
    } catch (Throwable $t) {
        // la tabla puede no existir todavía
    }
}

/** Devuelve '' si la contraseña cumple la política, o el motivo. */
function clavePolitica(string $clave, string $usuario = ''): string {
    if (mb_strlen($clave) < 8) return 'La contraseña tiene que tener al menos 8 caracteres.';
    if (!preg_match('/\pL/u', $clave) || !preg_match('/\d/', $clave)) return 'La contraseña tiene que combinar letras y números.';
    if ($usuario !== '' && mb_stripos($clave, $usuario) !== false) return 'La contraseña no puede contener el nombre de usuario.';
    return '';
}

/* ==============================================================
   🔐 Login y permisos
============================================================== */

/** Devuelve null si el login salió bien, o el mensaje de error. */
/**
 * Agrega a la base las columnas nuevas si todavía no existen (para no
 * tener que correr SQL a mano al actualizar). Se revisa una vez por sesión.
 */
function asegurarEsquema(): void {
    global $conn;
    if (($_SESSION['esquema_ok'] ?? '') === '2') return;
    $r = $conn->query("SHOW COLUMNS FROM usuarios LIKE 'debe_cambiar_clave'");
    if ($r && $r->num_rows === 0) {
        $conn->query('ALTER TABLE usuarios ADD COLUMN debe_cambiar_clave TINYINT(1) NOT NULL DEFAULT 0 AFTER activo');
    }
    $_SESSION['esquema_ok'] = '2';
}

/** authLogin() devuelve esto cuando la contraseña es correcta pero hay que cambiarla. */
const AUTH_CAMBIAR_CLAVE = '__cambiar_clave__';
/** Minutos que tiene el usuario para cambiar la contraseña después de ingresar la temporal. */
const CAMBIO_CLAVE_MIN = 15;

/** Pedido de cambio de contraseña pendiente (después de un login con clave temporal), o null. */
function cambioClavePendiente(): ?array {
    $c = $_SESSION['cambio_clave'] ?? null;
    if (!$c || (int)$c['expira'] < time()) {
        unset($_SESSION['cambio_clave']);
        return null;
    }
    return $c;
}

function authLogin(string $usuario, string $password): ?string {
    asegurarEsquema();
    $u = dbFila('SELECT * FROM usuarios WHERE usuario = ? LIMIT 1', [$usuario]);
    $generico = 'Usuario o contraseña incorrectos.';
    if (!$u) {
        password_verify($password, '$2y$10$YWDX7aNWv12.4oqzEODuVebqsltmeN63Sc7AK.TJqLr7KqlVCf2Ry'); // tiempo constante
        auditar('login_fallido', 'usuario inexistente', $usuario);
        return $generico;
    }
    if (!(int)$u['activo']) {
        auditar('login_fallido', 'usuario inhabilitado', $u['usuario'], (int)$u['id']);
        return 'Tu usuario está inhabilitado. Consultá con un administrador.';
    }
    if ($u['bloqueado_hasta'] !== null && strtotime($u['bloqueado_hasta']) > time()) {
        return 'Demasiados intentos fallidos. Probá de nuevo en ' . (int)ceil((strtotime($u['bloqueado_hasta']) - time()) / 60) . ' min.';
    }
    if (!password_verify($password, $u['password_hash'])) {
        $intentos = (int)$u['intentos_fallidos'] + 1;
        if ($intentos >= LOGIN_MAX_INTENTOS) {
            dbq('UPDATE usuarios SET intentos_fallidos = 0, bloqueado_hasta = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id = ?', [LOGIN_BLOQUEO_MIN, (int)$u['id']]);
            auditar('login_bloqueado', 'Usuario bloqueado ' . LOGIN_BLOQUEO_MIN . ' min por intentos fallidos', $u['usuario'], (int)$u['id']);
            return 'Demasiados intentos fallidos. El usuario queda bloqueado ' . LOGIN_BLOQUEO_MIN . ' min.';
        }
        dbq('UPDATE usuarios SET intentos_fallidos = ? WHERE id = ?', [$intentos, (int)$u['id']]);
        auditar('login_fallido', 'contraseña incorrecta', $u['usuario'], (int)$u['id']);
        return $generico;
    }
    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
        dbq('UPDATE usuarios SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), (int)$u['id']]);
    }
    // Usuario nuevo o con contraseña reseteada: primero tiene que cambiarla.
    if ((int)($u['debe_cambiar_clave'] ?? 0)) {
        dbq('UPDATE usuarios SET intentos_fallidos = 0, bloqueado_hasta = NULL WHERE id = ?', [(int)$u['id']]);
        session_regenerate_id(true);
        unset($_SESSION['usuario']);
        $_SESSION['cambio_clave'] = ['id' => (int)$u['id'], 'usuario' => $u['usuario'], 'nombre' => $u['nombre'], 'expira' => time() + CAMBIO_CLAVE_MIN * 60];
        return AUTH_CAMBIAR_CLAVE;
    }
    dbq('UPDATE usuarios SET intentos_fallidos = 0, bloqueado_hasta = NULL, ultimo_login = NOW() WHERE id = ?', [(int)$u['id']]);

    session_regenerate_id(true);
    unset($_SESSION['cambio_clave']);
    $_SESSION['usuario'] = ['id' => (int)$u['id'], 'usuario' => $u['usuario'], 'nombre' => $u['nombre'], 'rol' => $u['rol']];
    $_SESSION['ultima_actividad'] = time();
    auditar('login_ok', 'usuario y contraseña');
    return null;
}

function authLogout(): void {
    if (!empty($_SESSION['usuario'])) auditar('logout', '');
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'domain' => $p['domain'],
            'secure' => $p['secure'], 'httponly' => $p['httponly'], 'samesite' => 'Lax']);
    }
    session_destroy();
}

function usuarioActual(): ?array {
    if (empty($_SESSION['usuario'])) {
        return null;
    }
    if (time() - (int)($_SESSION['ultima_actividad'] ?? 0) > SESION_INACTIVIDAD) {
        authLogout();
        return null;
    }
    // Se revisa en la base en cada pedido: si un administrador lo inhabilitó,
    // lo eliminó o le reseteó la contraseña, la sesión se corta en el acto.
    asegurarEsquema();
    $u = dbFila('SELECT usuario, nombre, rol, activo, debe_cambiar_clave FROM usuarios WHERE id = ?', [(int)$_SESSION['usuario']['id']]);
    if (!$u || !(int)$u['activo'] || (int)$u['debe_cambiar_clave']) {
        authLogout();
        return null;
    }
    $_SESSION['usuario'] = ['id' => (int)$_SESSION['usuario']['id'], 'usuario' => $u['usuario'], 'nombre' => $u['nombre'], 'rol' => $u['rol']];
    $_SESSION['ultima_actividad'] = time();
    return $_SESSION['usuario'];
}

/** Corta si no hay sesión: redirige al login (vistas) o 401 (ajax). */
function requerirLogin(bool $esAjax = false): array {
    $u = usuarioActual();
    if ($u === null) {
        if ($esAjax) {
            responderJson(['ok' => false, 'error' => 'La sesión venció. Volvé a ingresar.'], 401);
        }
        redirigir('login.html?volver=' . urlencode($_SERVER['REQUEST_URI'] ?? 'index.php'));
    }
    return $u;
}

function requerirAdmin(bool $esAjax = false): array {
    $u = requerirLogin($esAjax);
    if ($u['rol'] !== 'admin') {
        if ($esAjax) {
            responderJson(['ok' => false, 'error' => 'No tenés permisos para esta acción.'], 403);
        }
        http_response_code(403);
        exit('No tenés permisos para ver esta página.');
    }
    return $u;
}

/* ==============================================================
   📚 Catálogo de reportes
   Para agregar uno: sumarlo acá con su 'archivo' (la vista) y crear
   la vista + su _ajax.php (ver diagnostico_sap.php como ejemplo).
   'ruta' replica el menú de SAP; 'menu' es el nombre corto del menú lateral.
   Sin 'archivo' = "Pronto".
============================================================== */
function catalogoReportes(): array {
    return [
        'cc_informe_distribucion' => [
            'nombre' => 'Informe de distribución', 'menu' => 'Distribución', 'ruta' => ['Finanzas', 'Contabilidad de costos'], 'icono' => 'fas fa-random',
            'descripcion' => 'Importes contabilizados por norma de reparto y cómo se distribuyeron a cada centro de costo.',
            'detalle_sap' => 'JDT1 (OcrCode/ProfitCode, OcrCode2..5) + OOCR / OCR1 (normas de reparto y sus centros)', 'archivo' => 'informe_distribucion.php',
        ],
        'cc_informe_centro_costos' => [
            'nombre' => 'Informe de centro de costos', 'menu' => 'Centro de costos', 'ruta' => ['Finanzas', 'Contabilidad de costos'], 'icono' => 'fas fa-sitemap',
            'descripcion' => 'Saldos de cuentas de resultado (ingresos y gastos) por centro de costo y período.',
            'detalle_sap' => 'JDT1 + OACT (cuentas de resultado) + OPRC (centros de costo)', 'archivo' => 'informe_centro_costos.php',
        ],
        'cc_resumen_contabilidad' => [
            'nombre' => 'Informe de resumen de contabilidad de costos', 'menu' => 'Resumen de costos', 'ruta' => ['Finanzas', 'Contabilidad de costos'], 'icono' => 'fas fa-table',
            'descripcion' => 'Matriz de centros de costo por cuenta o grupo de cuentas, totalizada por dimensión.',
            'detalle_sap' => 'JDT1 + OACT + OPRC + ODIM', 'archivo' => 'resumen_contabilidad.php',
        ],
        'ventas_analisis' => [
            'nombre' => 'Análisis de ventas', 'menu' => 'Análisis de ventas', 'ruta' => ['Ventas - Clientes', 'Informes de ventas'], 'icono' => 'fas fa-chart-line',
            'descripcion' => 'Ventas netas por cliente, unidad de negocio, ciudad, artículo o empleado de ventas (facturas menos notas de crédito), con beneficio bruto.',
            'detalle_sap' => 'OINV/INV1 − ORIN/RIN1 (facturas y notas de crédito de clientes) + OSLP (empleados de ventas)', 'archivo' => 'analisis_ventas.php',
        ],
        'ventas_saldos' => [
            'nombre' => 'Antigüedad de saldos de clientes', 'menu' => 'Saldos de clientes', 'ruta' => ['Ventas - Clientes', 'Informes de ventas'], 'icono' => 'fas fa-hourglass-half',
            'descripcion' => 'Lo que deben los clientes hoy, vencido y no vencido por tramos de días, por cliente y por unidad de negocio.',
            'detalle_sap' => 'JDT1 (partidas abiertas de clientes) + OINV/INV1 y ORIN/RIN1 abiertas (número y unidad de negocio) + /BusinessPartners', 'archivo' => 'saldos_clientes.php',
        ],
        'ventas_distribuidora' => [
            'nombre' => 'Distribuidora: entregas y facturación', 'menu' => 'Distribuidora (PyG)', 'ruta' => ['Ventas - Clientes', 'Informes de ventas'], 'icono' => 'fas fa-truck-loading',
            'descripcion' => 'Lo enviado a entrega y a facturación del negocio Distribuidora (PyG), por artículo o cliente, con lo entregado pendiente de facturar.',
            'detalle_sap' => 'ODLN/DLN1 (entregas) + OINV/INV1 (facturas, con la entrega de origen) + entregas abiertas', 'archivo' => 'distribuidora.php',
        ],
        'diagnostico_sap' => [
            'nombre' => 'Diagnóstico de conexión SAP', 'menu' => 'Diagnóstico SAP', 'ruta' => ['Administración', 'Sistema'], 'icono' => 'fas fa-stethoscope',
            'descripcion' => 'Prueba la conexión con SAP y muestra dimensiones, centros de costo, normas de reparto y uso de dimensiones en asientos.',
            'detalle_sap' => 'ODIM, OPRC, OOCR, JDT1', 'archivo' => 'diagnostico_sap.php',
        ],
    ];
}

/** Copia el catálogo a la tabla `reportes` (la usan los permisos). */
function sincronizarReportes(): void {
    foreach (catalogoReportes() as $codigo => $r) {
        dbq('INSERT INTO reportes (codigo, nombre, ruta, estado) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE nombre = VALUES(nombre), ruta = VALUES(ruta), estado = VALUES(estado), sincronizado_en = NOW()',
            [$codigo, $r['nombre'], implode(' › ', $r['ruta']), $r['archivo'] ? 'disponible' : 'en_desarrollo']);
    }
}

/** Reportes que puede ver el usuario (admin: todos los activos). */
function reportesVisibles(array $u): array {
    $inactivos = array_column(dbFilas('SELECT codigo FROM reportes WHERE activo = 0'), 'codigo');
    $permitidos = $u['rol'] === 'admin' ? null
        : array_column(dbFilas('SELECT reporte_codigo FROM permisos_reporte WHERE usuario_id = ?', [(int)$u['id']]), 'reporte_codigo');
    $res = [];
    foreach (catalogoReportes() as $codigo => $r) {
        if (in_array($codigo, $inactivos, true)) continue;
        if ($permitidos !== null && !in_array($codigo, $permitidos, true)) continue;
        $res[$codigo] = $r + ['codigo' => $codigo];
    }
    return $res;
}

/** Agrupa por ruta (["Finanzas" => ["Contabilidad de costos" => [...]]]), Administración al final. */
function arbolReportes(array $reportes): array {
    $arbol = [];
    foreach ($reportes as $r) {
        $arbol[$r['ruta'][0]][implode(' › ', array_slice($r['ruta'], 1))][] = $r;
    }
    if (isset($arbol['Administración'])) {
        $adm = $arbol['Administración'];
        unset($arbol['Administración']);
        $arbol['Administración'] = $adm;
    }
    return $arbol;
}

/** Corta si el usuario no puede ver el reporte. */
function requerirReporte(array $u, string $codigo, bool $esAjax = false): array {
    $visibles = reportesVisibles($u);
    if (!isset($visibles[$codigo])) {
        if ($esAjax) {
            responderJson(['ok' => false, 'error' => 'El reporte no existe o no tenés permiso para verlo.'], 403);
        }
        flash('error', 'El reporte no existe o no tenés permiso para verlo.');
        redirigir('index.php');
    }
    return $visibles[$codigo];
}

/* ==============================================================
   📅 Rangos de fechas
============================================================== */
function rangoRapido(string $clave): array {
    $hoy = new DateTimeImmutable('today');
    switch ($clave) {
        case 'mes_actual':      return [$hoy->modify('first day of this month')->format('Y-m-d'), $hoy->format('Y-m-d')];
        case 'ultimos_3_meses': return [$hoy->modify('first day of -2 month')->format('Y-m-d'), $hoy->format('Y-m-d')];
        case 'anio_actual':     return [$hoy->format('Y') . '-01-01', $hoy->format('Y-m-d')];
        case 'anio_anterior':   $y = (int)$hoy->format('Y') - 1; return ["$y-01-01", "$y-12-31"];
        default:                return [$hoy->modify('first day of last month')->format('Y-m-d'), $hoy->modify('last day of last month')->format('Y-m-d')];
    }
}

/** Valida desde/hasta del POST. Lanza InvalidArgumentException con mensaje para el usuario. */
function validarRango(?string $desde, ?string $hasta): array {
    $desde = (string)$desde;
    $hasta = (string)$hasta;
    foreach ([$desde, $hasta] as $f) {
        $dt = DateTime::createFromFormat('!Y-m-d', $f);
        if (!$dt || $dt->format('Y-m-d') !== $f) {
            throw new InvalidArgumentException('Elegí un rango de fechas válido.');
        }
    }
    if ($desde > $hasta) {
        throw new InvalidArgumentException('La fecha desde es posterior a la fecha hasta.');
    }
    if ((strtotime($hasta) - strtotime($desde)) / 86400 > MAX_DIAS_RANGO) {
        throw new InvalidArgumentException('El rango es demasiado largo. Máximo ' . MAX_DIAS_RANGO . ' días.');
    }
    return [$desde, $hasta];
}

/* ==============================================================
   ▶️ Ejecución de un reporte (caché + log), para los *_ajax.php

   reporteEjecutar('diagnostico_sap', ['desde' => ..., 'hasta' => ...], $u, $forzar, null,
       function (array $p) { ... return ['kpis' => [], 'avisos' => [], 'graficos' => [], 'tablas' => []]; });

   $ttl: null = automático (15 min si el rango llega al mes en curso,
   7 días si son meses cerrados); 0 = sin caché.
   Responde el JSON directamente (no vuelve).
============================================================== */
function reporteEjecutar(string $codigo, array $p, array $u, bool $forzar, ?int $ttl, callable $generar): void {
    $t0 = microtime(true);
    ksort($p);
    $paramsJson = json_encode($p, JSON_UNESCAPED_UNICODE);
    $hash = sha1(SAP_SL_COMPANYDB . '|v' . VERSION_INFORMES . '|' . $paramsJson);
    $desdeCache = false;
    $datos = null;
    $generadoEn = null;
    try {
        if (!$forzar) {
            $c = dbFila('SELECT datos, creado_en FROM cache_reportes WHERE reporte = ? AND params_hash = ? AND vence_en > NOW()', [$codigo, $hash]);
            if ($c) {
                $datos = json_decode($c['datos'], true);
                $generadoEn = $c['creado_en'];
                $desdeCache = is_array($datos);
            }
        }
        if (!$desdeCache) {
            $datos = $generar($p);
            $generadoEn = date('Y-m-d H:i:s');
            if ($ttl === null) {
                $ttl = (!isset($p['hasta']) || $p['hasta'] >= date('Y-m-01')) ? CACHE_TTL_ABIERTO : CACHE_TTL_CERRADO;
            }
            if ($ttl > 0) {
                dbq('INSERT INTO cache_reportes (reporte, params_hash, params_json, datos, creado_en, vence_en)
                     VALUES (?, ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND))
                     ON DUPLICATE KEY UPDATE params_json = VALUES(params_json), datos = VALUES(datos), creado_en = NOW(), vence_en = VALUES(vence_en)',
                    [$codigo, $hash, $paramsJson, json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $ttl]);
            }
            if (random_int(1, 20) === 1) {
                dbq('DELETE FROM cache_reportes WHERE vence_en < NOW()');
            }
        }
        $filas = 0;
        foreach ($datos['tablas'] ?? [] as $t) {
            $filas += count($t['filas'] ?? []);
        }
        $ms = (int)round((microtime(true) - $t0) * 1000);
        reporteLog($u, $codigo, $paramsJson, $desdeCache, $ms, $filas, true, null);
        responderJson(['ok' => true, 'datos' => $datos, 'meta' => [
            'desde_cache' => $desdeCache, 'generado_en' => $generadoEn, 'duracion_ms' => $ms,
            'companydb' => SAP_SL_COMPANYDB, 'entorno' => SAP_ENTORNO, 'parametros' => $p,
        ]]);
    } catch (Throwable $ex) {
        $ms = (int)round((microtime(true) - $t0) * 1000);
        if (!$ex instanceof InvalidArgumentException) {
            error_log('[reportes] ' . $codigo . ': ' . $ex->getMessage());
        }
        reporteLog($u, $codigo, $paramsJson, false, $ms, 0, false, $ex->getMessage());
        responderJson(['ok' => false, 'error' => $ex->getMessage()], 422);
    }
}

function reporteLog(array $u, string $codigo, string $paramsJson, bool $cache, int $ms, int $filas, bool $ok, ?string $error): void {
    try {
        dbq('INSERT INTO log_ejecuciones (usuario_id, reporte, params_json, desde_cache, duracion_ms, filas, ok, error, ip) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [(int)$u['id'], $codigo, $paramsJson, (int)$cache, $ms, $filas, (int)$ok, $error !== null ? mb_substr($error, 0, 2000) : null, substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);
    } catch (Throwable $t) {
        error_log('[reportes] no se pudo registrar el log: ' . $t->getMessage());
    }
}

/* ==============================================================
   🗂️ Maestros de SAP (cacheados)
   El Service Layer es lento (~10 s por pedido) y los maestros casi no
   cambian: se guardan en cache_reportes (reporte = 'maestro') por
   unas horas. "Actualizar desde SAP" los vuelve a traer ($GLOBALS['rpt_forzar']).
============================================================== */
function cacheMaestro(string $clave, int $ttl, callable $traer, ?bool $forzar = null): array {
    $hash = sha1(SAP_SL_COMPANYDB . '|' . $clave);
    if (!($forzar ?? !empty($GLOBALS['rpt_forzar']))) {
        $c = dbFila("SELECT datos FROM cache_reportes WHERE reporte = 'maestro' AND params_hash = ? AND vence_en > NOW()", [$hash]);
        if ($c && is_array($d = json_decode($c['datos'], true))) {
            return $d;
        }
    }
    $datos = $traer();
    dbq("INSERT INTO cache_reportes (reporte, params_hash, params_json, datos, creado_en, vence_en)
         VALUES ('maestro', ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND))
         ON DUPLICATE KEY UPDATE datos = VALUES(datos), creado_en = NOW(), vence_en = VALUES(vence_en)",
        [$hash, $clave, json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $ttl]);
    return $datos;
}

/** tYES / Y / true -> 'Y'; el resto -> 'N'. */
function sapSiNo($v): string {
    return in_array($v, ['tYES', 'Y', 'y', true, 1, '1'], true) ? 'Y' : 'N';
}

/** Dimensiones (entidad /Dimensions = tabla ODIM). */
function sapDimensiones(): array {
    return cacheMaestro('dimensiones', 6 * 3600, function () {
        $res = [];
        foreach (sapGetTodo('/Dimensions') as $d) {
            $res[] = [
                'dimension'   => (int)($d['DimensionCode'] ?? $d['DimCode'] ?? 0),
                'nombre'      => (string)($d['DimensionName'] ?? $d['DimName'] ?? ''),
                'descripcion' => (string)($d['DimensionDescription'] ?? $d['DimDesc'] ?? ''),
                'activa'      => sapSiNo($d['IsActive'] ?? $d['DimActive'] ?? null),
            ];
        }
        usort($res, fn($a, $b) => $a['dimension'] <=> $b['dimension']);
        return $res;
    });
}

/** Centros de costo (entidad /ProfitCenters = tabla OPRC). */
function sapCentrosCosto(): array {
    return cacheMaestro('centros_costo', 6 * 3600, function () {
        $res = [];
        foreach (sapGetTodo('/ProfitCenters') as $c) {
            $res[] = [
                'codigo'        => (string)($c['CenterCode'] ?? $c['PrcCode'] ?? ''),
                'nombre'        => (string)($c['CenterName'] ?? $c['PrcName'] ?? ''),
                'dimension'     => (int)($c['InWhichDimension'] ?? $c['DimCode'] ?? 0),
                'activo'        => sapSiNo($c['Active'] ?? null),
                'vigente_desde' => $c['EffectiveFrom'] ?? $c['ValidFrom'] ?? null,
                'vigente_hasta' => $c['EffectiveTo'] ?? $c['ValidTo'] ?? null,
            ];
        }
        usort($res, fn($a, $b) => [$a['dimension'], $a['codigo']] <=> [$b['dimension'], $b['codigo']]);
        return $res;
    });
}

/**
 * Plan de cuentas (entidad /ChartOfAccounts = tabla OACT, que SQLQueries
 * no deja consultar). Devuelve [codigo => ['nombre', 'tipo' => I|E|N, 'padre']].
 * tipo: I = ingresos, E = gastos, N = balance/otras (como OACT.ActType).
 */
function sapPlanCuentas(): array {
    return cacheMaestro('plan_cuentas', 12 * 3600, function () {
        try {
            $filas = sapGetTodo('/ChartOfAccounts?$select=' . rawurlencode('Code,Name,AccountType,FatherAccountKey'));
        } catch (RuntimeException $ex) {
            // Por si esta versión del Service Layer no reconoce algún campo del $select.
            $filas = sapGetTodo('/ChartOfAccounts');
        }
        $tipos = ['at_Revenues' => 'I', 'at_Expenses' => 'E', 'I' => 'I', 'E' => 'E'];
        $res = [];
        foreach ($filas as $c) {
            $codigo = (string)($c['Code'] ?? $c['AcctCode'] ?? '');
            if ($codigo === '') continue;
            $res[$codigo] = [
                'nombre' => (string)($c['Name'] ?? $c['AcctName'] ?? ''),
                'tipo'   => $tipos[$c['AccountType'] ?? $c['ActType'] ?? ''] ?? 'N',
                'padre'  => (string)($c['FatherAccountKey'] ?? $c['FatherNum'] ?? ''),
            ];
        }
        return $res;
    });
}

/**
 * Caché de datos de SAP de un rango de fechas (mismo TTL que los reportes:
 * 15 min si llega al mes en curso, 7 días si son meses cerrados).
 * $forzar: null = según "Actualizar desde SAP"; false = usar la caché aunque
 * se esté actualizando (la cargó un paso anterior del mismo pedido).
 */
function cacheRango(string $clave, string $desde, string $hasta, callable $traer, ?bool $forzar = null): array {
    $ttl = $hasta >= date('Y-m-01') ? CACHE_TTL_ABIERTO : CACHE_TTL_CERRADO;
    return cacheMaestro("rango|$clave|$desde|$hasta", $ttl, $traer, $forzar);
}

/* ==============================================================
   ↔️ Comparación con otro período
============================================================== */
/**
 * Período a comparar:
 *   'anio'     = el mismo rango un año antes.
 *   'anterior' = el rango del mismo largo justo antes. Si arranca el día 1,
 *                se corre por meses (sep → ago; 01/10–26/10 → 01/09–26/09;
 *                jul–sep → abr–jun); si no, por cantidad de días.
 * Devuelve ['desde', 'hasta', 'etiqueta'] o null si $modo es ''.
 */
function rangoComparacion(string $desde, string $hasta, string $modo): ?array {
    if ($modo !== 'anterior' && $modo !== 'anio') return null;
    $d = new DateTimeImmutable($desde);
    $h = new DateTimeImmutable($hasta);
    // Corre una fecha N meses hacia atrás sin pasarse de mes (31/03 − 1 mes = 28/02).
    $restarMeses = function (DateTimeImmutable $f, int $n, bool $finDeMes): DateTimeImmutable {
        $base = $f->modify('first day of this month')->modify("-$n month");
        $ultimo = (int)$base->format('t');
        $dia = $finDeMes ? $ultimo : min((int)$f->format('j'), $ultimo);
        return $base->setDate((int)$base->format('Y'), (int)$base->format('n'), $dia);
    };
    $esFinDeMes = $h->format('j') === $h->format('t');
    if ($modo === 'anio') {
        $cd = $restarMeses($d, 12, false);
        $ch = $restarMeses($h, 12, $esFinDeMes);
    } elseif ($d->format('j') === '1') {
        $meses = ((int)$h->format('Y') - (int)$d->format('Y')) * 12 + (int)$h->format('n') - (int)$d->format('n') + 1;
        $cd = $restarMeses($d, $meses, false);
        $ch = $restarMeses($h, $meses, $esFinDeMes);
    } else {
        $dias = (int)$d->diff($h)->days;
        $ch = $d->modify('-1 day');
        $cd = $ch->modify("-$dias day");
    }
    return ['desde' => $cd->format('Y-m-d'), 'hasta' => $ch->format('Y-m-d'), 'etiqueta' => etiquetaRango($cd->format('Y-m-d'), $ch->format('Y-m-d'))];
}

/** "sep 2026", "jul – sep 2026", "ene 2025 – mar 2026" o "01/09 – 15/09/2026". */
function etiquetaRango(string $desde, string $hasta): string {
    $mes = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    $d = new DateTimeImmutable($desde);
    $h = new DateTimeImmutable($hasta);
    $m = fn(DateTimeImmutable $f) => $mes[(int)$f->format('n') - 1];
    if ($d->format('j') === '1' && $h->format('j') === $h->format('t')) {
        if ($d->format('Y-m') === $h->format('Y-m')) return $m($d) . ' ' . $d->format('Y');
        return $d->format('Y') === $h->format('Y') ? $m($d) . ' – ' . $m($h) . ' ' . $h->format('Y') : $m($d) . ' ' . $d->format('Y') . ' – ' . $m($h) . ' ' . $h->format('Y');
    }
    return $d->format('Y') === $h->format('Y') ? $d->format('d/m') . ' – ' . $h->format('d/m/Y') : $d->format('d/m/Y') . ' – ' . $h->format('d/m/Y');
}

/** Variación % de $act contra $ant (null si no hay base para comparar). */
function pctVar(float $act, float $ant): ?float {
    return abs($ant) < 0.005 ? null : round(($act - $ant) * 100 / abs($ant), 1);
}

/** Datos de la comparación para el visor: etiqueta en KPIs y aviso en la línea de estado. */
function compResultado(array &$res, array $comp): void {
    $res['comparacion'] = ['etiqueta' => $comp['etiqueta'], 'desde' => $comp['desde'], 'hasta' => $comp['hasta']];
    $res['avisos'][] = ['tipo' => 'info', 'texto' => 'Comparado con ' . $comp['etiqueta']
        . ' (' . date('d/m/Y', strtotime($comp['desde'])) . ' – ' . date('d/m/Y', strtotime($comp['hasta'])) . ')'];
}

/**
 * Tabla "qué explica la diferencia": actual vs comparado por clave, ordenada
 * por la diferencia más grande (en valor absoluto).
 * $act / $ant: [clave => importe] · $nombres: [clave => nombre]
 */
function compTabla(string $id, string $titulo, string $tituloCodigo, array $act, array $ant, array $nombres, array $rc, bool $inverso = false, string $etiquetaActual = 'Período', string $sinCodigo = '(sin código)'): array {
    $filas = [];
    foreach (array_unique(array_merge(array_map('strval', array_keys($act)), array_map('strval', array_keys($ant)))) as $k) {
        $a = (float)($act[$k] ?? 0); $b = (float)($ant[$k] ?? 0);
        if (abs($a) < 0.005 && abs($b) < 0.005) continue;
        $filas[] = ['codigo' => $k === '' ? $sinCodigo : $k, 'nombre' => $nombres[$k] ?? '', 'actual' => round($a, 2), 'anterior' => round($b, 2),
            'diferencia' => round($a - $b, 2), 'var' => pctVar($a, $b), 'estado' => abs($b) < 0.005 ? 'nuevo' : (abs($a) < 0.005 ? 'sin' : '')];
    }
    usort($filas, fn($x, $y) => abs($y['diferencia']) <=> abs($x['diferencia']));
    return ['id' => $id, 'titulo' => $titulo, 'subtitulo' => count($filas) . ' · ordenado por la diferencia más grande', 'filas' => $filas,
        'opciones' => ['paginar' => count($filas) > 25], 'columnas' => [
        ['clave' => 'codigo', 'titulo' => $tituloCodigo, 'tipo' => 'codigo'],
        ['clave' => 'nombre', 'titulo' => 'Nombre'],
        ['clave' => 'estado', 'titulo' => '', 'tipo' => 'etiqueta', 'mapa' => ['nuevo' => ['Nuevo', 'ok'], 'sin' => ['Sin movimiento', '']]],
        ['clave' => 'actual', 'titulo' => $etiquetaActual, 'tipo' => 'moneda', 'total' => true, 'destacar' => true],
        ['clave' => 'anterior', 'titulo' => $rc['etiqueta'], 'tipo' => 'moneda', 'total' => true],
        ['clave' => 'diferencia', 'titulo' => 'Diferencia', 'tipo' => 'moneda', 'total' => true, 'estilo' => 'diferencia', 'inverso' => $inverso],
        ['clave' => 'var', 'titulo' => 'Var.', 'tipo' => 'variacion', 'inverso' => $inverso],
    ]];
}

/**
 * Panel de la comparación de un indicador: cuatro KPIs (actual, comparado,
 * diferencia, variación), gráfico con las principales diferencias y las tablas.
 * $tablas: salidas de compTabla(); la primera alimenta el gráfico.
 */
function compPanel(string $titulo, float $actual, float $anterior, array $rc, string $desde, string $hasta, array $tablas, bool $inverso = false, string $formato = 'moneda'): array {
    $etAct = etiquetaRango($desde, $hasta);
    $dif = $actual - $anterior;
    $res = ['titulo' => $titulo . ' · ' . $etAct . ' vs. ' . $rc['etiqueta'], 'subtitulo' => 'Qué explica la diferencia entre los dos períodos',
        'kpis' => [
            ['titulo' => $etAct, 'valor' => $actual, 'formato' => $formato, 'detalle' => date('d/m/Y', strtotime($desde)) . ' – ' . date('d/m/Y', strtotime($hasta))],
            ['titulo' => $rc['etiqueta'], 'valor' => $anterior, 'formato' => $formato, 'detalle' => date('d/m/Y', strtotime($rc['desde'])) . ' – ' . date('d/m/Y', strtotime($rc['hasta']))],
            ['titulo' => 'Diferencia', 'valor' => $dif, 'formato' => $formato, 'signo' => true, 'invertir_color' => $inverso,
                'detalle' => abs($dif) < 0.005 ? 'sin cambios' : (($dif > 0) !== $inverso ? 'a favor' : 'en contra')],
            ['titulo' => 'Variación', 'valor' => pctVar($actual, $anterior), 'formato' => 'variacion', 'inverso' => $inverso,
                'detalle' => abs($anterior) < 0.005 ? 'sin base para comparar' : 'sobre ' . $rc['etiqueta']],
        ],
        'avisos' => [], 'graficos' => [], 'tablas' => $tablas];
    $t = $tablas[0] ?? null;
    if ($t && $t['filas']) {
        $top = array_slice($t['filas'], 0, 10);
        $res['graficos'][] = ['id' => 'comp_top', 'titulo' => 'Principales diferencias · ' . mb_strtolower($t['titulo']), 'tipo' => 'horizontalBar', 'formato' => $formato, 'ancho' => 12,
            'labels' => array_map(fn($f) => mb_strimwidth($f['codigo'] . ($f['nombre'] !== '' ? ' · ' . $f['nombre'] : ''), 0, 40, '…'), $top),
            'series' => [['nombre' => 'Diferencia', 'datos' => array_column($top, 'diferencia'),
                'colores' => array_map(fn($f) => abs($f['diferencia']) < 0.005 ? '#cfd4db' : ((($f['diferencia'] > 0) !== $inverso) ? '#16a34a' : '#dc2626'), $top)]],
            'leyenda' => [['texto' => $inverso ? 'Bajó (a favor)' : 'Subió', 'color' => '#16a34a'], ['texto' => $inverso ? 'Subió (en contra)' : 'Bajó', 'color' => '#dc2626']]];
    }
    return $res;
}

/**
 * Comparación de un indicador de costos (ingresos | gastos | resultado) entre el
 * período y el comparado, por centro y por cuenta. Usa los movimientos en caché.
 */
function ccCompPanel(string $dim, string $desde, string $hasta, array $rc, string $campo, string $titulo): array {
    $plan = sapPlanCuentas();
    $nombresCC = ccNombresCentros($dim) + ['' => 'Asientos sin centro de costo'];
    $nombresCta = array_map(fn($c) => $c['nombre'], $plan);
    $armar = function (string $d, string $h) use ($dim, $plan, $campo): array {
        $t = ccTotales(ccMovimientosCache($dim, $d, $h, false), $dim, $d, $h);
        $porCC = array_map(fn($c) => $campo === 'resultado' ? $c['ingresos'] - $c['gastos'] : $c[$campo], $t['centros']);
        $porCta = [];
        foreach ($t['cuentas'] as $cta => $vals) {
            $tipo = $plan[$cta]['tipo'] ?? 'N';
            if ($campo === 'ingresos' && $tipo !== 'I') continue;
            if ($campo === 'gastos' && $tipo !== 'E') continue;
            $porCta[$cta] = array_sum($vals) * ($campo === 'resultado' && $tipo === 'E' ? -1 : 1);
        }
        return [$porCC, $porCta];
    };
    [$ccA, $ctaA] = $armar($desde, $hasta);
    [$ccB, $ctaB] = $armar($rc['desde'], $rc['hasta']);
    $inv = $campo === 'gastos';
    $et = etiquetaRango($desde, $hasta);
    $tablas = [
        compTabla('comp_centros', 'Por centro de costo', 'Centro', $ccA, $ccB, $nombresCC, $rc, $inv, $et, '(sin centro)'),
        compTabla('comp_cuentas', 'Por cuenta', 'Cuenta', $ctaA, $ctaB, $nombresCta, $rc, $inv, $et),
    ];
    return compPanel($titulo, array_sum($ccA), array_sum($ccB), $rc, $desde, $hasta, $tablas, $inv);
}

/* ==============================================================
   💬 "En resumen": frases armadas con los números del informe
   Marcas que entiende visor.js (el texto se escapa antes):
     **negrita**  [-en rojo-]  [+en verde+]  {{kpi:id|texto}} abre la comparación de ese KPI
============================================================== */
/** "$ 844,3 M", "$ 12,5 mil", "$ 950"; negativo con "−". */
function fmtCorto(float $v): string {
    $a = abs($v);
    $t = $a >= 1e6 ? number_format($a / 1e6, 1, ',', '.') . ' M' : ($a >= 1e3 ? number_format($a / 1e3, 1, ',', '.') . ' mil' : number_format($a, 0, ',', '.'));
    return ($v < 0 ? '−' : '') . ($GLOBALS['fmt_simbolo'] ?? '$') . ' ' . $t;
}
function fmtPct(float $p): string {
    return number_format($p, 1, ',', '.') . ' %';
}
/** Texto marcado en verde o rojo según si es bueno. */
function marcaColor(string $t, bool $bueno): string {
    return $bueno ? "[+$t+]" : "[-$t-]";
}

/**
 * Frase sobre un total y su variación (si hay comparación), con lo que más la explica.
 * $porAct/$porAnt: [clave => importe] · $nombres: [clave => "COD · Nombre"].
 * Devuelve ['tipo' => mal|bien|igual|info, 'texto'].
 */
function fraseTotal(string $articulo, string $nombre, float $act, ?float $ant, array $porAct, ?array $porAnt, array $nombres, bool $inverso, ?array $rc, ?string $kpi): array {
    $txt = "$articulo **$nombre** " . ($articulo === 'El' || $articulo === 'La' ? 'fue' : 'fueron') . ' **' . fmtCorto($act) . '**';
    if ($rc === null || $ant === null) {
        arsort($porAct);
        $top = array_key_first($porAct);
        if ($top !== null && $act > 0.005 && $porAct[$top] > 0) {
            $txt .= '. El **' . fmtPct($porAct[$top] * 100 / $act) . '** vino de **' . ($nombres[$top] ?? $top) . '**.';
        } else {
            $txt .= '.';
        }
        return ['tipo' => 'info', 'texto' => $txt];
    }
    $var = pctVar($act, $ant);
    $dif = $act - $ant;
    if ($var === null) {
        return ['tipo' => 'info', 'texto' => $txt . ' (en ' . $rc['etiqueta'] . ' no hubo).'];
    }
    if (abs($var) < 3) {
        $tipo = 'igual';
        $txt = "$articulo **$nombre** se " . ($articulo === 'El' || $articulo === 'La' ? 'mantuvo estable' : 'mantuvieron estables') . ': **' . fmtCorto($act) . '** (' . ($var >= 0 ? '+' : '−') . fmtPct(abs($var)) . ' contra ' . $rc['etiqueta'] . ').';
    } else {
        $bueno = ($dif > 0) !== $inverso;
        $tipo = $bueno ? 'bien' : 'mal';
        $txt .= ', ' . marcaColor(fmtPct(abs($var)) . ($dif > 0 ? ' más' : ' menos'), $bueno) . ' que en ' . $rc['etiqueta'] . '.';
        // Quién explica la diferencia: la clave con mayor variación en el mismo sentido.
        $mejor = null; $mejorDif = 0.0;
        foreach (array_unique(array_merge(array_keys($porAct), array_keys($porAnt ?? []))) as $k) {
            $d = (float)($porAct[$k] ?? 0) - (float)($porAnt[$k] ?? 0);
            if (($dif > 0 && $d > $mejorDif) || ($dif < 0 && $d < $mejorDif)) { $mejor = $k; $mejorDif = $d; }
        }
        if ($mejor !== null && abs($dif) > 0.005) {
            $parte = $mejorDif / $dif;
            $mov = $dif > 0 ? 'suba' : 'caída';
            $intro = $parte >= 0.7 ? "Casi toda la $mov se explica por" : ($parte >= 0.4 ? "La mayor parte de la $mov se explica por" : 'Lo que más pesó fue');
            $txt .= " $intro **" . ($nombres[$mejor] ?? $mejor) . '** (' . marcaColor(($mejorDif > 0 ? '+' : '') . fmtCorto($mejorDif), $bueno) . ')'
                . (abs((float)($porAct[$mejor] ?? 0)) < 0.005 ? ", que no tuvo $nombre en este período" : '') . '.';
        }
    }
    if ($kpi) $txt .= " {{kpi:$kpi|Ver qué cambió}}";
    return ['tipo' => $tipo, 'texto' => $txt];
}

/** Bloque "En resumen" del informe. */
function resumenBloque(array $items, ?array $rc, string $desde, string $hasta): ?array {
    $items = array_values(array_filter($items));
    if (!$items) return null;
    return ['items' => $items, 'subtitulo' => etiquetaRango($desde, $hasta) . ($rc ? ' comparado con ' . $rc['etiqueta'] : '') . ' · armado con los números de este informe'];
}

/* ==============================================================
   📒 Contabilidad de costos — compartido por los informes
   Dimensión 1 = JDT1.ProfitCode (Unidad de Negocio)
   Dimensión 2 = JDT1.OcrCode2   (Ciudad)
============================================================== */
const CC_COLUMNA_DIM = ['1' => 'ProfitCode', '2' => 'OcrCode2'];
const CC_NOMBRE_DIM  = ['1' => 'Unidad de Negocio', '2' => 'Ciudad'];

/**
 * Movimientos del período por centro de costo (de la dimensión) y cuenta,
 * solo sobre JDT1 (SQLQueries no deja usar OACT/OPRC). Una consulta
 * guardada por dimensión; la usan el Informe de centro de costos y el
 * Resumen de contabilidad de costos (mismo SQL = no se reescribe en SAP).
 * Filas: ['cc', 'cuenta', 'debe', 'haber', 'lineas'].
 */
function ccMovimientos(string $dim, string $desde, string $hasta): array {
    $col = CC_COLUMNA_DIM[$dim];
    return sapConsulta('RPT_CC_MOV_D' . $dim, 'Reportes - Centro de costos (dim ' . $dim . ')',
        "select T1.$col as cc, T1.Account as cuenta, sum(T1.Debit) as debe, sum(T1.Credit) as haber, count(T1.Line_ID) as lineas "
        . 'from JDT1 T1 where T1.RefDate >= :desde and T1.RefDate <= :hasta '
        . "group by T1.$col, T1.Account",
        ['desde' => sapFecha($desde), 'hasta' => sapFecha($hasta)]);
}

/**
 * Normas de reparto de una dimensión con sus porcentajes vigentes en el
 * período: [codigo => ['nombre', 'directa' => bool, 'centros' => [centro => fracción 0..1]]].
 * Una norma directa (o un código que no es norma) va 100 % a sí misma.
 * Si una norma tiene líneas con vigencia, se toman las que se superponen
 * con el período; si hay varias versiones superpuestas, se usa la más nueva.
 */
function ccNormasDim(string $dim, string $desde, string $hasta): array {
    $res = [];
    foreach (sapNormasReparto() as $n) {
        if ((string)$n['dimension'] !== $dim) continue;
        $lineas = array_filter($n['lineas'], function ($l) use ($desde, $hasta) {
            $d = $l['desde'] ? substr((string)$l['desde'], 0, 10) : null;
            $h = $l['hasta'] ? substr((string)$l['hasta'], 0, 10) : null;
            return ($d === null || $d <= $hasta) && ($h === null || $h >= $desde);
        });
        // Varias versiones superpuestas: quedarse con las de vigencia más reciente.
        $inicios = array_filter(array_map(fn($l) => $l['desde'] ? substr((string)$l['desde'], 0, 10) : '', $lineas));
        if ($inicios) {
            $ultimo = max($inicios);
            $lineas = array_filter($lineas, fn($l) => !$l['desde'] || substr((string)$l['desde'], 0, 10) === $ultimo);
        }
        $suma = array_sum(array_map(fn($l) => $l['valor'], $lineas));
        $centros = [];
        if ($suma > 0) {
            foreach ($lineas as $l) {
                if ($l['centro'] !== '' && $l['valor'] > 0) {
                    $centros[$l['centro']] = ($centros[$l['centro']] ?? 0) + $l['valor'] / $suma;
                }
            }
        }
        if (!$centros) {
            $centros = [$n['codigo'] => 1.0];
        }
        $directa = $n['directa'] === 'Y' || (count($centros) === 1 && isset($centros[$n['codigo']]));
        $res[$n['codigo']] = ['nombre' => $n['nombre'], 'directa' => $directa, 'centros' => $centros];
    }
    return $res;
}

/**
 * Reparte entre centros los movimientos imputados a normas de reparto
 * indirectas (como hace SAP en sus informes de costos). Recibe las filas
 * de ccMovimientos() y devuelve:
 *   'filas'    las mismas filas con 'cc' = centro real (las de normas
 *              indirectas se parten según sus porcentajes; las líneas
 *              se cuentan solo en el primer centro para no duplicarlas)
 *   'repartos' [norma => ['debe', 'haber', 'centros' => [centro => fracción]]] de lo repartido
 */
function ccDistribuir(array $movs, string $dim, string $desde, string $hasta): array {
    $normas = ccNormasDim($dim, $desde, $hasta);
    $filas = [];
    $repartos = [];
    foreach ($movs as $f) {
        $codigo = trim((string)($f['cc'] ?? ''));
        $n = $normas[$codigo] ?? null;
        if ($codigo === '' || $n === null || $n['directa']) {
            $filas[] = $f;
            continue;
        }
        $primero = true;
        foreach ($n['centros'] as $centro => $frac) {
            $filas[] = ['cc' => $centro, 'cuenta' => $f['cuenta'], 'debe' => (float)$f['debe'] * $frac, 'haber' => (float)$f['haber'] * $frac,
                'lineas' => $primero ? (int)$f['lineas'] : 0, 'norma' => $codigo];
            $primero = false;
        }
        $repartos[$codigo]['debe'] = ($repartos[$codigo]['debe'] ?? 0) + (float)$f['debe'];
        $repartos[$codigo]['haber'] = ($repartos[$codigo]['haber'] ?? 0) + (float)$f['haber'];
        $repartos[$codigo]['centros'] = $n['centros'];
        $repartos[$codigo]['nombre'] = $n['nombre'];
    }
    return ['filas' => $filas, 'repartos' => $repartos];
}

/** Aviso estándar cuando hubo importes repartidos por normas indirectas. */
function ccAvisoRepartos(array $repartos): ?array {
    if (!$repartos) return null;
    $txt = [];
    foreach ($repartos as $cod => $r) {
        $txt[] = $cod . ' (' . implode(' · ', array_map(fn($c, $fr) => $c . ' ' . number_format($fr * 100, 1, ',', '') . ' %', array_keys($r['centros']), $r['centros'])) . ')';
    }
    return ['tipo' => 'info', 'texto' => 'Repartido por normas: ' . implode('; ', $txt)];
}

/** Movimientos de un rango con caché (los usa el paso final, la comparación y el detalle). */
function ccMovimientosCache(string $dim, string $desde, string $hasta, ?bool $forzar = null): array {
    return cacheRango('cc_mov_d' . $dim, $desde, $hasta, fn() => ccMovimientos($dim, $desde, $hasta), $forzar);
}

/**
 * Totales por centro (ya repartidos por normas) y por cuenta, solo cuentas
 * de resultado. centros: [cc => ['ingresos', 'gastos', 'lineas']] ('' = sin centro);
 * cuentas: [cuenta => [cc => saldo]] (saldo con el signo natural de su tipo).
 */
function ccTotales(array $movs, string $dim, string $desde, string $hasta): array {
    $plan = sapPlanCuentas();
    $centros = [];
    $cuentas = [];
    foreach (ccDistribuir($movs, $dim, $desde, $hasta)['filas'] as $f) {
        $cuenta = (string)($f['cuenta'] ?? '');
        $tipo = $plan[$cuenta]['tipo'] ?? 'N';
        if ($tipo === 'N') continue;
        $cc = trim((string)($f['cc'] ?? ''));
        $saldo = $tipo === 'I' ? (float)$f['haber'] - (float)$f['debe'] : (float)$f['debe'] - (float)$f['haber'];
        $centros[$cc]['ingresos'] = ($centros[$cc]['ingresos'] ?? 0) + ($tipo === 'I' ? $saldo : 0);
        $centros[$cc]['gastos'] = ($centros[$cc]['gastos'] ?? 0) + ($tipo === 'E' ? $saldo : 0);
        $centros[$cc]['lineas'] = ($centros[$cc]['lineas'] ?? 0) + (int)($f['lineas'] ?? 0);
        $cuentas[$cuenta][$cc] = ($cuentas[$cuenta][$cc] ?? 0) + $saldo;
    }
    return ['centros' => $centros, 'cuentas' => $cuentas];
}

/** Origen del asiento (JDT1.TransType). */
const CC_ORIGEN = [
    '13' => 'Factura de cliente', '14' => 'N. crédito de cliente', '15' => 'Entrega', '16' => 'Devolución',
    '18' => 'Factura de proveedor', '19' => 'N. crédito de proveedor', '20' => 'Entrada de mercancías', '21' => 'Devolución a proveedor',
    '24' => 'Cobro', '30' => 'Asiento manual', '46' => 'Pago', '59' => 'Entrada de stock', '60' => 'Salida de stock',
    '67' => 'Transferencia de stock', '69' => 'Costos de importación', '162' => 'Revalorización', '-2' => 'Saldo inicial', '-3' => 'Cierre de período',
];

/** Líneas de asiento (JDT1) de un código de la dimensión (centro o norma) en el período. */
function ccLineasCodigo(string $dim, string $codigo, string $desde, string $hasta): array {
    $col = CC_COLUMNA_DIM[$dim];
    return cacheRango("cc_lin_d{$dim}_" . $codigo, $desde, $hasta, fn() => sapConsulta('RPT_CC_LIN_D' . $dim, 'Reportes - Detalle de asientos por centro (dim ' . $dim . ')',
        "select T1.TransId as asiento, T1.Line_ID as linea, T1.RefDate as fecha, T1.Account as cuenta, T1.$col as cc, T1.Debit as debe, T1.Credit as haber, "
        . 'T1.LineMemo as memo, T1.Ref1 as ref1, T1.TransType as origen, T1.BaseRef as doc from JDT1 T1 '
        . "where T1.RefDate >= :desde and T1.RefDate <= :hasta and T1.$col = :cc",
        ['desde' => sapFecha($desde), 'hasta' => sapFecha($hasta), 'cc' => $codigo]));
}

/** Líneas de asiento (JDT1) de una cuenta en el período, con su código de la dimensión. */
function ccLineasCuenta(string $dim, string $cuenta, string $desde, string $hasta): array {
    $col = CC_COLUMNA_DIM[$dim];
    return cacheRango("cc_cta_d{$dim}_" . $cuenta, $desde, $hasta, fn() => sapConsulta('RPT_CC_CTA_D' . $dim, 'Reportes - Detalle de asientos por cuenta (dim ' . $dim . ')',
        "select T1.TransId as asiento, T1.Line_ID as linea, T1.RefDate as fecha, T1.Account as cuenta, T1.$col as cc, T1.Debit as debe, T1.Credit as haber, "
        . 'T1.LineMemo as memo, T1.Ref1 as ref1, T1.TransType as origen, T1.BaseRef as doc from JDT1 T1 '
        . 'where T1.RefDate >= :desde and T1.RefDate <= :hasta and T1.Account = :cta',
        ['desde' => sapFecha($desde), 'hasta' => sapFecha($hasta), 'cta' => $cuenta]));
}

/**
 * Arma el panel de detalle a partir de líneas de asiento.
 * $partes: [['lineas' => [...], 'fraccion' => 0..1, 'norma' => código o '', 'centro' => centro destino o '']]
 * $cuentas: 'resultado' | 'ingresos' | 'gastos'. Devuelve ['kpis', 'tablas', 'avisos'].
 */
function ccPanelAsientos(array $partes, string $dim, string $cuentas = 'resultado', bool $porCentro = false): array {
    $plan = sapPlanCuentas();
    $nombreCC = ccNombresCentros($dim);
    $filas = [];
    $porCuenta = [];
    $porCC = [];
    $ing = 0.0; $gas = 0.0;
    $asientos = [];
    foreach ($partes as $parte) {
        foreach ($parte['lineas'] as $l) {
            $cuenta = (string)($l['cuenta'] ?? '');
            $tipo = $plan[$cuenta]['tipo'] ?? 'N';
            if ($tipo === 'N' || ($cuentas === 'ingresos' && $tipo !== 'I') || ($cuentas === 'gastos' && $tipo !== 'E')) continue;
            $fr = (float)$parte['fraccion'];
            $saldo = ($tipo === 'I' ? (float)$l['haber'] - (float)$l['debe'] : (float)$l['debe'] - (float)$l['haber']) * $fr;
            $cc = $parte['centro'] !== '' ? $parte['centro'] : trim((string)($l['cc'] ?? ''));
            $tipo === 'I' ? $ing += $saldo : $gas += $saldo;
            $asientos[(string)$l['asiento']] = true;
            $porCuenta[$cuenta] = ($porCuenta[$cuenta] ?? 0) + $saldo;
            if ($porCentro) {
                $porCC[$cc]['ing'] = ($porCC[$cc]['ing'] ?? 0) + ($tipo === 'I' ? $saldo : 0);
                $porCC[$cc]['gas'] = ($porCC[$cc]['gas'] ?? 0) + ($tipo === 'E' ? $saldo : 0);
            }
            $origen = (string)($l['origen'] ?? '');
            $filas[] = [
                'fecha' => $l['fecha'] ?? '', 'asiento' => (string)($l['asiento'] ?? ''), 'origen' => CC_ORIGEN[$origen] ?? ($origen !== '' ? 'Tipo ' . $origen : ''),
                'doc' => (string)($l['doc'] ?? ''), 'cuenta' => $cuenta, 'nombre_cuenta' => $plan[$cuenta]['nombre'] ?? '',
                'cc' => $cc, 'norma' => $parte['norma'], 'porcentaje' => $fr < 0.99999 ? round($fr * 100, 2) : null,
                'memo' => trim((string)($l['memo'] ?? '') . ((string)($l['ref1'] ?? '') !== '' ? ' · ' . $l['ref1'] : '')),
                'ingreso' => $tipo === 'I' ? round($saldo, 2) : null, 'gasto' => $tipo === 'E' ? round($saldo, 2) : null,
            ];
        }
    }
    usort($filas, fn($a, $b) => [$a['fecha'], $a['asiento']] <=> [$b['fecha'], $b['asiento']]);
    $res = ['kpis' => [], 'tablas' => [], 'avisos' => []];
    if ($cuentas !== 'gastos') $res['kpis'][] = ['titulo' => 'Ingresos', 'valor' => $ing, 'formato' => 'moneda'];
    if ($cuentas !== 'ingresos') $res['kpis'][] = ['titulo' => 'Gastos', 'valor' => $gas, 'formato' => 'moneda'];
    if ($cuentas === 'resultado') $res['kpis'][] = ['titulo' => 'Resultado', 'valor' => $ing - $gas, 'formato' => 'moneda', 'signo' => true];
    $res['kpis'][] = ['titulo' => 'Asientos', 'valor' => count($asientos), 'formato' => 'numero', 'detalle' => count($filas) . ' líneas'];

    if ($porCentro && $porCC) {
        uasort($porCC, fn($a, $b) => ($b['ing'] + $b['gas']) <=> ($a['ing'] + $a['gas']));
        $res['tablas'][] = ['id' => 'det_centros', 'titulo' => 'Por centro de costo', 'filas' => array_map(fn($cc, $v) => [
            'cc' => $cc !== '' ? $cc : '(sin centro)', 'nombre' => $nombreCC[$cc] ?? '', 'ingresos' => round($v['ing'], 2), 'gastos' => round($v['gas'], 2),
        ], array_keys($porCC), $porCC), 'columnas' => [
            ['clave' => 'cc', 'titulo' => 'Centro', 'tipo' => 'codigo'], ['clave' => 'nombre', 'titulo' => 'Nombre'],
            ['clave' => 'ingresos', 'titulo' => 'Ingresos', 'tipo' => 'moneda', 'total' => true], ['clave' => 'gastos', 'titulo' => 'Gastos', 'tipo' => 'moneda', 'total' => true],
        ], 'opciones' => ['paginar' => count($porCC) > 25]];
    } elseif (count($porCuenta) > 1) {
        arsort($porCuenta);
        $res['tablas'][] = ['id' => 'det_cuentas', 'titulo' => 'Por cuenta', 'filas' => array_map(fn($c, $v) => [
            'cuenta' => $c, 'nombre' => $plan[$c]['nombre'] ?? '', 'tipo' => ($plan[$c]['tipo'] ?? '') === 'I' ? 'Ingreso' : 'Gasto', 'importe' => round($v, 2),
        ], array_keys($porCuenta), $porCuenta), 'columnas' => [
            ['clave' => 'cuenta', 'titulo' => 'Cuenta', 'tipo' => 'codigo'], ['clave' => 'nombre', 'titulo' => 'Nombre'],
            ['clave' => 'tipo', 'titulo' => 'Tipo'], ['clave' => 'importe', 'titulo' => 'Importe', 'tipo' => 'moneda'],
        ], 'opciones' => ['paginar' => count($porCuenta) > 25]];
    }
    $hayReparto = (bool)array_filter($filas, fn($f) => $f['porcentaje'] !== null);
    $cols = [
        ['clave' => 'fecha', 'titulo' => 'Fecha', 'tipo' => 'fecha'],
        ['clave' => 'asiento', 'titulo' => 'Asiento', 'tipo' => 'codigo'],
        ['clave' => 'origen', 'titulo' => 'Origen'],
        ['clave' => 'doc', 'titulo' => 'Documento', 'tipo' => 'codigo'],
        ['clave' => 'cuenta', 'titulo' => 'Cuenta', 'tipo' => 'codigo'],
        ['clave' => 'nombre_cuenta', 'titulo' => 'Nombre de la cuenta'],
    ];
    if ($porCentro) $cols[] = ['clave' => 'cc', 'titulo' => 'Centro', 'tipo' => 'codigo'];
    if ($hayReparto) {
        $cols[] = ['clave' => 'norma', 'titulo' => 'Norma', 'tipo' => 'codigo'];
        $cols[] = ['clave' => 'porcentaje', 'titulo' => '%', 'tipo' => 'porcentaje', 'ayuda' => 'Porcentaje que le toca a este centro por la norma de reparto'];
    }
    $cols[] = ['clave' => 'memo', 'titulo' => 'Comentario'];
    if ($cuentas !== 'gastos') $cols[] = ['clave' => 'ingreso', 'titulo' => 'Ingreso', 'tipo' => 'moneda', 'total' => true];
    if ($cuentas !== 'ingresos') $cols[] = ['clave' => 'gasto', 'titulo' => 'Gasto', 'tipo' => 'moneda', 'total' => true];
    $res['tablas'][] = ['id' => 'det_asientos', 'titulo' => 'Líneas de asiento', 'filas' => $filas, 'columnas' => $cols];
    if (!$filas) $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No hay líneas de asiento en cuentas de resultado para esta selección.'];
    return $res;
}

/** Líneas de una cuenta SIN código en la dimensión (asientos sin centro de costo). */
function ccLineasSinCentro(string $dim, string $cuenta, string $desde, string $hasta): array {
    $col = CC_COLUMNA_DIM[$dim];
    return cacheRango("cc_sin_d{$dim}_" . $cuenta, $desde, $hasta, fn() => sapConsulta('RPT_CC_SIN_D' . $dim, 'Reportes - Asientos sin centro de costo (dim ' . $dim . ')',
        "select T1.TransId as asiento, T1.Line_ID as linea, T1.RefDate as fecha, T1.Account as cuenta, T1.$col as cc, T1.Debit as debe, T1.Credit as haber, "
        . 'T1.LineMemo as memo, T1.Ref1 as ref1, T1.TransType as origen, T1.BaseRef as doc from JDT1 T1 '
        . "where T1.RefDate >= :desde and T1.RefDate <= :hasta and T1.Account = :cta and (T1.$col is null or T1.$col = '')",
        ['desde' => sapFecha($desde), 'hasta' => sapFecha($hasta), 'cta' => $cuenta]));
}

/** Panel con los asientos de cuentas de resultado que no tienen centro en la dimensión. */
function ccPanelSinCentro(string $dim, string $desde, string $hasta, string $cuentas = 'resultado'): array {
    $plan = sapPlanCuentas();
    $ctas = [];
    foreach (ccMovimientosCache($dim, $desde, $hasta, false) as $f) {
        $c = (string)($f['cuenta'] ?? '');
        $t = $plan[$c]['tipo'] ?? 'N';
        if (trim((string)($f['cc'] ?? '')) === '' && $t !== 'N' && ($cuentas === 'resultado' || ($cuentas === 'ingresos') === ($t === 'I'))) {
            $ctas[$c] = abs((float)$f['debe'] - (float)$f['haber']);
        }
    }
    arsort($ctas);
    $avisos = [];
    if (count($ctas) > 25) {
        $avisos[] = ['tipo' => 'warning', 'texto' => count($ctas) . ' cuentas tienen movimientos sin centro: se muestran las 25 con más importe.'];
        $ctas = array_slice($ctas, 0, 25, true);
    }
    $partes = [];
    foreach (array_keys($ctas) as $c) {
        $partes[] = ['lineas' => ccLineasSinCentro($dim, (string)$c, $desde, $hasta), 'fraccion' => 1.0, 'norma' => '', 'centro' => ''];
    }
    $det = ccPanelAsientos($partes, $dim, $cuentas);
    $det['avisos'] = array_merge($avisos, $det['avisos']);
    $det['titulo'] = 'Asientos sin centro de ' . CC_NOMBRE_DIM[$dim];
    $det['subtitulo'] = 'Cuentas de resultado sin ' . mb_strtolower(CC_NOMBRE_DIM[$dim]) . ' · ' . date('d/m/Y', strtotime($desde)) . ' – ' . date('d/m/Y', strtotime($hasta))
        . ' · para corregir en SAP, abrí el asiento y completá la dimensión';
    return $det;
}

/** Normas que reparten hacia un centro: [norma => fracción]. */
function ccNormasHacia(string $dim, string $centro, string $desde, string $hasta): array {
    $res = [];
    foreach (ccNormasDim($dim, $desde, $hasta) as $cod => $n) {
        if (!$n['directa'] && isset($n['centros'][$centro])) $res[$cod] = $n['centros'][$centro];
    }
    return $res;
}

/** Nombres de los centros de costo de una dimensión: [codigo => nombre]. */
function ccNombresCentros(string $dim): array {
    $res = [];
    foreach (sapCentrosCosto() as $c) {
        if ((string)$c['dimension'] === $dim) {
            $res[$c['codigo']] = $c['nombre'];
        }
    }
    return $res;
}

/** Normas de reparto (entidad /DistributionRules = tablas OOCR + OCR1). */
function sapNormasReparto(): array {
    return cacheMaestro('normas_reparto', 6 * 3600, function () {
        $res = [];
        foreach (sapGetTodo('/DistributionRules') as $n) {
            $lineas = [];
            foreach ($n['DistributionRuleLines'] ?? [] as $l) {
                $lineas[] = [
                    'centro' => (string)($l['CenterCode'] ?? ''),
                    'valor'  => (float)($l['TotalInCenter'] ?? $l['Value'] ?? 0),
                    'desde'  => $l['EffectiveFrom'] ?? null,
                    'hasta'  => $l['EffectiveTo'] ?? null,
                ];
            }
            $res[] = [
                'codigo'    => (string)($n['FactorCode'] ?? $n['OcrCode'] ?? ''),
                'nombre'    => (string)($n['FactorDescription'] ?? $n['OcrName'] ?? ''),
                'dimension' => (int)($n['InWhichDimension'] ?? $n['DimCode'] ?? 0),
                'directa'   => sapSiNo($n['Direct'] ?? null),
                'activa'    => sapSiNo($n['Active'] ?? 'tYES'),
                'total'     => (float)($n['TotalFactor'] ?? $n['OcrTotal'] ?? 0),
                'lineas'    => $lineas,
            ];
        }
        usort($res, fn($a, $b) => [$a['dimension'], $a['codigo']] <=> [$b['dimension'], $b['codigo']]);
        return $res;
    });
}

/* ==============================================================
   🧾 Ventas — Análisis de ventas
   Facturas (OINV/INV1) y notas de crédito (ORIN/RIN1) de clientes.
   Importes en moneda local, sin IVA (INV1.LineTotal), descontando el
   descuento de cabecera (DiscPrcnt). Se excluyen los documentos
   cancelados (CANCELED = 'Y') y los de cancelación ('C'), y los
   marcados "No libro" (NL) en el libro de ventas (ver vtaCampos()).
   Los datos se guardan en cache_reportes por rango para que cada paso
   (un pedido corto a SAP) deje lo suyo y el último solo arme el informe.
============================================================== */
const VTA_TABLAS = ['fac' => ['OINV', 'INV1'], 'nc' => ['ORIN', 'RIN1']];

/** Texto que se muestra cuando una venta no tiene beneficio bruto calculable. */
const VTA_SIN_COSTO = 'No aplica';

/**
 * Campos de SAP para el número de factura y la marca "No libro".
 * null = se detectan solos (vtaCampos). Si la detección no acierta, se
 * pueden fijar acá, por ejemplo:
 *   VTA_FOLIO_MANUAL    = ['letra' => 'Letter', 'pv' => 'PTICode', 'num' => 'FolNumFrom'];
 *   VTA_NO_LIBRO_MANUAL = ['campo' => 'U_LibroVentas', 'valor' => 'NL'];
 */
const VTA_FOLIO_MANUAL = null;
const VTA_NO_LIBRO_MANUAL = null;

/**
 * Beneficio bruto de una línea o documento (GrssProfit de SAP con el
 * descuento de cabecera) o null si SAP no tiene costo para esa venta:
 * documentos de servicio (sin artículo) o artículos con la ganancia
 * bruta en 0 (sin costo cargado). Con null no entra en el beneficio
 * ni en el margen, y en pantalla se ve "No aplica" en lugar de un 0
 * que parecería calculado.
 */
function vtaBeneficio(array $l, float $factor, bool $conArticulo = true): ?float {
    $b = (float)($l['beneficio'] ?? 0);
    if (!$conArticulo || abs($b) < 0.005) return null;
    return $b * $factor;
}

/**
 * Detecta (una vez cada 24 h) de qué campos de SAP sale:
 *  - el número de factura: letra + punto de venta (5 dígitos) + número (8 dígitos).
 *    Se prueban los campos de la localización argentina (Letter, PTICode,
 *    FolNumFrom) y los estándar (FolioPref, FolioNum); gana el primero que
 *    tenga números cargados en las facturas recientes.
 *  - la marca "No libro": un campo de usuario de la factura cuyos valores
 *    válidos incluyan "NL" (o "No libro"), o cuyo nombre diga "libro";
 *    si no hay, el Indicador del documento (OINV.Indicator) con valor "NL".
 * ['folio' => cols|null, 'folio_txt', 'nolibro' => ['campo','valor','nombre']|null, 'campos_usuario' => [...], 'errores' => [...]]
 */
function vtaCampos(?bool $forzar = null): array {
    return cacheMaestro('vta_campos_v3', 24 * 3600, function () {
        $res = ['folio' => null, 'folio_txt' => '', 'nolibro' => null, 'area' => null, 'campos_usuario' => [], 'errores' => []];
        // ---- Número de factura ----
        $candidatos = VTA_FOLIO_MANUAL ? [VTA_FOLIO_MANUAL] : [
            ['letra' => 'Letter', 'pv' => 'PTICode', 'num' => 'FolNumFrom'],
            ['pref' => 'FolioPref', 'num' => 'FolioNum'],
        ];
        foreach ($candidatos as $i => $cols) {
            $sel = implode(', ', array_map(fn($alias, $col) => "T0.$col as $alias", array_keys($cols), $cols));
            try {
                $filas = sapConsulta('RPT_VTA_PRUEBA_F' . $i, 'Reportes - Ventas: prueba de campos de número de factura',
                    "select top 30 T0.DocEntry as docentry, $sel from OINV T0 where T0.DocDate >= :desde",
                    ['desde' => sapFecha(date('Y-m-d', strtotime('-90 days')))]);
                $conNumero = array_filter($filas, fn($f) => (int)preg_replace('/\D/', '', (string)($f['num'] ?? '')) > 0);
                if ($conNumero) {
                    $res['folio'] = $cols;
                    $res['folio_txt'] = implode(' + ', $cols);
                    break;
                }
                $res['errores'][] = implode(' + ', $cols) . ': sin números cargados';
            } catch (Throwable $ex) {
                $res['errores'][] = implode(' + ', $cols) . ': ' . mb_substr($ex->getMessage(), 0, 200);
            }
        }
        // ---- Marca "No libro" ----
        if (VTA_NO_LIBRO_MANUAL) {
            $res['nolibro'] = VTA_NO_LIBRO_MANUAL + ['nombre' => VTA_NO_LIBRO_MANUAL['campo']];
        } else {
            try {
                $udf = sapGetTodo("/UserFieldsMD?\$filter=" . rawurlencode("TableName eq 'OINV'"));
                $porNombre = null;
                foreach ($udf as $u) {
                    $col = 'U_' . (string)($u['Name'] ?? '');
                    $desc = (string)($u['Description'] ?? '');
                    $valores = array_map(fn($v) => ['valor' => (string)($v['Value'] ?? ''), 'desc' => (string)($v['Description'] ?? '')], $u['ValidValuesMD'] ?? []);
                    $res['campos_usuario'][] = $col . ($desc !== '' ? " ($desc)" : '') . ($valores ? ': ' . implode(', ', array_map(fn($v) => $v['valor'], $valores)) : '');
                    foreach ($valores as $v) {
                        if (strcasecmp($v['valor'], 'NL') === 0 || preg_match('/no\s*libro/i', $v['desc'])) {
                            $res['nolibro'] = $res['nolibro'] ?? ['campo' => $col, 'valor' => $v['valor'], 'nombre' => $desc !== '' ? $desc : $col];
                        }
                    }
                    if (empty($res['area']) && preg_match('/^U_\w*UnidadNegocio$/i', $col)) {
                        $res['area'] = ['campo' => $col, 'nombre' => $desc !== '' ? $desc : $col,
                            'valores' => array_column(array_map(fn($v) => [$v['valor'], $v['desc'] !== '' ? $v['desc'] : $v['valor']], $valores), 1, 0)];
                    }
                    if (!$porNombre && preg_match('/libro/i', $col . ' ' . $desc)) {
                        $porNombre = ['campo' => $col, 'valor' => 'NL', 'nombre' => $desc !== '' ? $desc : $col];
                    }
                }
                $res['nolibro'] = $res['nolibro'] ?? $porNombre;
            } catch (Throwable $ex) {
                $res['errores'][] = 'No libro (campos de usuario): ' . mb_substr($ex->getMessage(), 0, 200);
            }
            // Si no es un campo de usuario, se prueba con el "Indicador" del documento (campo estándar de SAP).
            if (!$res['nolibro']) {
                try {
                    $vals = sapConsulta('RPT_VTA_PRUEBA_IND', 'Reportes - Ventas: valores del indicador de facturas',
                        'select T0.Indicator as valor, count(T0.DocEntry) as n from OINV T0 where T0.DocDate >= :desde group by T0.Indicator',
                        ['desde' => sapFecha(date('Y-m-d', strtotime('-365 days')))]);
                    foreach ($vals as $v) {
                        if (strcasecmp(trim((string)($v['valor'] ?? '')), 'NL') === 0) {
                            $res['nolibro'] = ['campo' => 'Indicator', 'valor' => trim((string)$v['valor']), 'nombre' => 'Indicador'];
                        }
                    }
                    $res['indicadores'] = array_map(fn($v) => (trim((string)($v['valor'] ?? '')) ?: '(vacío)') . ' (' . (int)($v['n'] ?? 0) . ')', $vals);
                } catch (Throwable $ex) {
                    $res['errores'][] = 'Indicador: ' . mb_substr($ex->getMessage(), 0, 200);
                }
            }
            if (!$res['nolibro']) $res['errores'][] = 'No libro: ningún campo de usuario ni el Indicador de la factura tiene el valor "NL"';
        }
        if ($res['nolibro'] && !preg_match('/^(U_[A-Za-z0-9_]+|Indicator)$/', $res['nolibro']['campo'])) $res['nolibro'] = null;
        if ($res['folio'] && array_filter($res['folio'], fn($c) => !preg_match('/^[A-Za-z0-9_]+$/', $c))) $res['folio'] = null;
        if ($res['area'] && !preg_match('/^U_[A-Za-z0-9_]+$/', $res['area']['campo'])) $res['area'] = null;
        return $res;
    }, $forzar);
}

/**
 * Datos extra de cada documento del período: número de factura (letra,
 * punto de venta, número) y la marca "No libro". [docentry => ['folio' => 'A 00005-00152283', 'nolibro' => bool]]
 * + '_error' si la consulta no se pudo hacer (el informe sigue con el número interno).
 */
function vtaExtras(string $tipo, string $desde, string $hasta): array {
    $cfg = vtaCampos(false);
    [$cab] = VTA_TABLAS[$tipo];
    $cols = $cfg['folio'] ?? [];
    $nl = $cfg['nolibro'] ?? null;
    $area = $cfg['area']['campo'] ?? null;
    $areaVal = $cfg['area']['valores'] ?? [];
    $clave = "vta_ext_{$tipo}_" . substr(sha1(json_encode([$cols, $nl, $area])), 0, 8);
    return cacheRango($clave, $desde, $hasta, function () use ($tipo, $cab, $cols, $nl, $area, $areaVal, $desde, $hasta) {
        $fechas = ['desde' => sapFecha($desde), 'hasta' => sapFecha($hasta)];
        // Se intenta con todo; si algún campo no existe en este documento, se prueba sin él.
        $intentos = [[$nl, $area], [null, $area], [$nl, null], [null, null]];
        $intentos = array_values(array_unique(array_filter($intentos, fn($x) => $cols || $x[0] || $x[1]), SORT_REGULAR));
        $errores = [];
        foreach ($intentos as $n => [$marca, $ar]) {
            $sel = array_map(fn($alias, $col) => "T0.$col as $alias", array_keys($cols), $cols);
            if ($marca) $sel[] = 'T0.' . $marca['campo'] . ' as libro';
            if ($ar) $sel[] = "T0.$ar as area";
            if (!$sel) break;
            try {
                $filas = sapConsulta('RPT_VTA_EXT_' . strtoupper($tipo) . ($n ? (string)$n : ''), "Reportes - Ventas: número de factura, libro y área ($cab)",
                    'select T0.DocEntry as docentry, ' . implode(', ', $sel) . " from $cab T0 where T0.DocDate >= :desde and T0.DocDate <= :hasta and T0.CANCELED = 'N'", $fechas);
                $res = [];
                foreach ($filas as $f) {
                    $a = trim((string)($f['area'] ?? ''));
                    $res[(string)$f['docentry']] = ['folio' => $cols ? vtaFormatoFolio($f) : '', 'nolibro' => $marca && strcasecmp(trim((string)($f['libro'] ?? '')), $marca['valor']) === 0,
                        'area' => $a, 'area_nombre' => $a !== '' ? ($areaVal[$a] ?? $a) : ''];
                }
                if ($errores) $res['_error'] = implode(' · ', $errores);
                return $res;
            } catch (Throwable $ex) {
                $errores[] = mb_substr($ex->getMessage(), 0, 300);
            }
        }
        return $errores ? ['_error' => implode(' · ', $errores)] : [];
    });
}

/* ==============================================================
   💵 Tipo de cambio del dólar (criterio de Administración)
   Se usa el Dólar U.S.A. billete venta del Banco Nación del último día
   hábil de cada mes, y todos los importes del mes se dividen por ese
   valor (no el de la fecha de cada factura). Lo carga en SAP un add-on
   todos los días (el valor del día D es el cierre BNA del día hábil
   anterior), así que se lee de SAP con SBOBobService_GetCurrencyRate.
============================================================== */

/** Código del dólar en las monedas de SAP (USD). */
function sapCodigoDolar(): string {
    $r = cacheMaestro('moneda_usd', 24 * 3600, function () {
        foreach (sapGetTodo('/Currencies?$select=' . rawurlencode('Code,Name')) as $m) {
            $c = (string)($m['Code'] ?? '');
            if (preg_match('/^(USD|U\$S|US\$)$/i', $c) || preg_match('/d[oó]lar/i', (string)($m['Name'] ?? ''))) return ['codigo' => $c];
        }
        return ['codigo' => 'USD'];
    });
    return $r['codigo'];
}

/** Tipo de cambio del dólar que tiene SAP para una fecha, o null si no hay. */
function sapTipoCambio(string $fecha): ?float {
    $ttl = $fecha < date('Y-m-d') ? 30 * 86400 : 15 * 60;
    $r = cacheMaestro('tc_usd|' . $fecha, $ttl, function () use ($fecha) {
        $resp = sapRequestIntegraciones('POST', '/SBOBobService_GetCurrencyRate', ['Currency' => sapCodigoDolar(), 'Date' => str_replace('-', '', $fecha)]);
        if ($resp['http_code'] !== 200) return ['tc' => null];
        $b = $resp['body'];
        $v = is_array($b) ? ($b['value'] ?? null) : (is_numeric($b) ? $b : (is_numeric(trim((string)$resp['raw'])) ? trim((string)$resp['raw']) : null));
        return ['tc' => is_numeric($v) && (float)$v > 0 ? (float)$v : null];
    });
    return $r['tc'];
}

/**
 * Tipo de cambio de cada mes del rango: ['YYYY-MM' => ['tc' => float|null, 'fecha' => 'Y-m-d']].
 * Mes cerrado: el que SAP tiene el último día del mes (ya trae el cierre del
 * último día hábil). Mes en curso: el último cargado (hoy o días anteriores).
 */
function tcMensual(string $desde, string $hasta): array {
    $res = [];
    for ($m = new DateTime(substr($desde, 0, 7) . '-01'); $m->format('Y-m') <= substr($hasta, 0, 7); $m->modify('+1 month')) {
        $ym = $m->format('Y-m');
        $dia = new DateTime(min($m->format('Y-m-t'), date('Y-m-d')));
        $tc = null;
        for ($i = 0; $i < 8 && $tc === null; $i++) {
            $tc = sapTipoCambio($dia->format('Y-m-d'));
            if ($tc === null) $dia->modify('-1 day');
        }
        $res[$ym] = ['tc' => $tc, 'fecha' => $tc !== null ? $dia->format('Y-m-d') : null];
    }
    return $res;
}

/** Arma "A 00005-00152283" con los campos que trajo vtaExtras(); '' si no hay número. */
function vtaFormatoFolio(array $f): string {
    $num = (int)preg_replace('/\D/', '', (string)($f['num'] ?? ''));
    if ($num <= 0) return '';
    if (array_key_exists('pref', $f)) {           // FolioPref: "A0005", "0005" o "A"
        $pref = strtoupper(trim((string)$f['pref']));
        $letra = preg_match('/^[A-Z]/', $pref, $m) ? $m[0] : '';
        $pv = preg_replace('/\D/', '', $pref);
    } else {
        $letra = strtoupper(trim((string)($f['letra'] ?? '')));
        $pv = preg_replace('/\D/', '', (string)($f['pv'] ?? ''));
    }
    return trim($letra . ' ' . ($pv !== '' ? str_pad($pv, 5, '0', STR_PAD_LEFT) . '-' : '') . str_pad((string)$num, 8, '0', STR_PAD_LEFT));
}

/** Cabeceras de facturas ('fac') o notas de crédito ('nc') del período. */
function vtaDocumentos(string $tipo, string $desde, string $hasta): array {
    [$cab] = VTA_TABLAS[$tipo];
    return cacheRango("vta2_doc_$tipo", $desde, $hasta, fn() => sapConsulta('RPT_VTA_DOC_' . strtoupper($tipo), 'Reportes - Análisis de ventas: documentos ' . $cab,
        'select T0.DocEntry as docentry, T0.DocNum as numero, T0.DocDate as fecha, T0.CardCode as cliente, T0.CardName as nombre, '
        . 'T0.SlpCode as vendedor, T0.DocType as clase, T0.DocSubType as subtipo, T0.DocCur as moneda, T0.DocTotal as total, T0.VatSum as iva '
        . "from $cab T0 where T0.DocDate >= :desde and T0.DocDate <= :hasta and T0.CANCELED = 'N'",
        ['desde' => sapFecha($desde), 'hasta' => sapFecha($hasta)]));
}

/**
 * Líneas del período agrupadas por documento, artículo y centro de costo
 * de las dimensiones 1 (Unidad de negocio) y 2 (Ciudad). Filas: docentry,
 * cliente, vendedor, fecha, descuento, articulo, descripcion, un, ciudad,
 * cantidad, importe, beneficio, lineas.
 */
function vtaLineas(string $tipo, string $desde, string $hasta): array {
    [$cab, $lin] = VTA_TABLAS[$tipo];
    return cacheRango("vta2_lin_$tipo", $desde, $hasta, fn() => sapConsulta('RPT_VTA_LIN_' . strtoupper($tipo), 'Reportes - Análisis de ventas: líneas ' . $lin,
        'select T0.DocEntry as docentry, T0.CardCode as cliente, T0.SlpCode as vendedor, T0.DocDate as fecha, T0.DiscPrcnt as descuento, '
        . 'T1.ItemCode as articulo, T1.Dscription as descripcion, T1.OcrCode as un, T1.OcrCode2 as ciudad, '
        . 'sum(T1.Quantity) as cantidad, sum(T1.LineTotal) as importe, sum(T1.GrssProfit) as beneficio, count(T1.LineNum) as lineas '
        . "from $cab T0 inner join $lin T1 on T0.DocEntry = T1.DocEntry "
        . "where T0.DocDate >= :desde and T0.DocDate <= :hasta and T0.CANCELED = 'N' "
        . 'group by T0.DocEntry, T0.CardCode, T0.SlpCode, T0.DocDate, T0.DiscPrcnt, T1.ItemCode, T1.Dscription, T1.OcrCode, T1.OcrCode2',
        ['desde' => sapFecha($desde), 'hasta' => sapFecha($hasta)]));
}

/** DocEntry de los documentos "No libro" del período (no se cuentan nunca). */
function vtaNoLibro(string $tipo, string $desde, string $hasta): array {
    $res = [];
    foreach (vtaExtras($tipo, $desde, $hasta) as $de => $x) {
        if ($de !== '_error' && !empty($x['nolibro'])) $res[(string)$de] = true;
    }
    return $res;
}

/**
 * Partes de una línea en una dimensión (1 = Unidad de negocio, 2 = Ciudad):
 * si el código es una norma de reparto que divide entre varios centros, se
 * reparte con sus porcentajes, igual que en SAP. [[centro, fracción, norma|'']]
 */
function vtaPartes(array $l, string $dim, array $normas): array {
    $cod = trim((string)($l[$dim === '1' ? 'un' : 'ciudad'] ?? ''));
    $n = $cod !== '' ? ($normas[$cod] ?? null) : null;
    if (!$n || $n['directa'] || !$n['centros']) return [[$cod, 1.0, '']];
    $res = [];
    foreach ($n['centros'] as $centro => $frac) $res[] = [$centro, (float)$frac, $cod];
    return $res;
}

/**
 * Detalle de ventas para el panel lateral (clic en una fila).
 *   'cliente' / 'vendedor': un renglón por documento (importe y beneficio sumados).
 *   'articulo': las líneas del artículo.  'servicio': las líneas de documentos de servicio.
 */
function vtaDetalle(string $tipo, string $campo, string $valor, string $desde, string $hasta): array {
    [$cab, $lin] = VTA_TABLAS[$tipo];
    $T = strtoupper($tipo);
    $fechas = ['desde' => sapFecha($desde), 'hasta' => sapFecha($hasta)];
    $base = "from $cab T0 inner join $lin T1 on T0.DocEntry = T1.DocEntry where T0.DocDate >= :desde and T0.DocDate <= :hasta and T0.CANCELED = 'N' ";
    if ($campo === 'cliente' || $campo === 'vendedor') {
        $col = $campo === 'cliente' ? 'T0.CardCode' : 'T0.SlpCode';
        $cod = ($campo === 'cliente' ? 'RPT_VTA_DC_' : 'RPT_VTA_DV_') . $T;
        return cacheRango("vta2_det_{$campo}_{$tipo}_$valor", $desde, $hasta, fn() => sapConsulta($cod, "Reportes - Ventas: documentos por $campo ($cab)",
            'select T0.DocEntry as docentry, T0.DocNum as numero, T0.DocDate as fecha, T0.CardCode as cliente, T0.CardName as nombre, T0.SlpCode as vendedor, T0.DocType as clase, '
            . 'T0.DiscPrcnt as descuento, sum(T1.LineTotal) as importe, sum(T1.GrssProfit) as beneficio, count(T1.LineNum) as lineas '
            . $base . "and $col = :valor "
            . 'group by T0.DocEntry, T0.DocNum, T0.DocDate, T0.CardCode, T0.CardName, T0.SlpCode, T0.DocType, T0.DiscPrcnt',
            $fechas + ['valor' => $valor]));
    }
    $select = 'select T0.DocEntry as docentry, T0.DocNum as numero, T0.DocDate as fecha, T0.CardCode as cliente, T0.CardName as nombre, T0.SlpCode as vendedor, T0.DiscPrcnt as descuento, '
        . 'T1.ItemCode as articulo, T1.Dscription as descripcion, T1.Quantity as cantidad, T1.Price as precio, T1.LineTotal as importe, T1.GrssProfit as beneficio ';
    if ($campo === 'servicio') {
        return cacheRango("vta2_det_serv_$tipo", $desde, $hasta, fn() => sapConsulta('RPT_VTA_DS_' . $T, "Reportes - Ventas: líneas de servicio ($cab)",
            $select . $base . "and T0.DocType = 'S'", $fechas));
    }
    return cacheRango("vta2_det_art_{$tipo}_$valor", $desde, $hasta, fn() => sapConsulta('RPT_VTA_DA_' . $T, "Reportes - Ventas: líneas por artículo ($cab)",
        $select . $base . 'and T1.ItemCode = :valor', $fechas + ['valor' => $valor]));
}

/** Empleados de ventas (entidad /SalesPersons = tabla OSLP): [codigo => nombre]. */
function sapVendedores(): array {
    return cacheMaestro('vendedores', 6 * 3600, function () {
        $res = [];
        foreach (sapGetTodo('/SalesPersons') as $v) {
            $res[(string)($v['SalesEmployeeCode'] ?? $v['SlpCode'] ?? '')] = (string)($v['SalesEmployeeName'] ?? $v['SlpName'] ?? '');
        }
        $res['-1'] = $res['-1'] ?? '- Ningún empleado de ventas -';
        return $res;
    });
}

/**
 * Inicio común de los *_ajax.php de reportes: método, sesión, CSRF y
 * permiso. Devuelve el usuario. Libera la sesión para no bloquear
 * otras pestañas mientras SAP responde.
 */
function ajaxReporteInicio(string $codigo): array {
    ini_set('display_errors', '0'); // un warning impreso rompería el JSON
    ob_start();                      // cualquier salida suelta se descarta en responderJson()

    // Los errores FATALES de PHP (tiempo máximo de ejecución, memoria,
    // función inexistente en un include) no los atrapa ningún try/catch:
    // sin esto el navegador solo ve "HTTP 500". Acá se convierten en un
    // JSON con el mensaje real, así se ve en pantalla qué pasó.
    $inicio = microtime(true);
    register_shutdown_function(function () use ($codigo, $inicio) {
        $e = error_get_last();
        if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            return;
        }
        $seg = (int)round(microtime(true) - $inicio);
        $msg = 'PHP cortó la ejecución del reporte: ' . $e['message'] . ' (' . basename($e['file']) . ':' . $e['line'] . ').'
             . " Duró $seg s; max_execution_time = " . ini_get('max_execution_time') . ' s, memory_limit = ' . ini_get('memory_limit') . '.';
        error_log('[reportes] ' . $codigo . ': ' . $msg);
        while (ob_get_level()) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    });

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        responderJson(['ok' => false, 'error' => 'Método no permitido.'], 405);
    }
    $u = requerirLogin(true);
    if (!csrfValidar()) {
        responderJson(['ok' => false, 'error' => 'La página venció. Recargá e intentá de nuevo.'], 419);
    }
    requerirReporte($u, $codigo, true);
    session_write_close();
    // Algunos hostings deshabilitan set_time_limit: se guarda si funcionó
    // para avisarlo en el Diagnóstico.
    $GLOBALS['rpt_limite_tiempo_ok'] = function_exists('set_time_limit') && @set_time_limit(300);
    $GLOBALS['rpt_forzar'] = ($_POST['forzar'] ?? '0') === '1';
    return $u;
}

/**
 * Barra de filtros por rango de fechas + línea de estado + contenedor del resultado (vistas de reportes).
 * Los botones (Generar, Excel, PDF, Actualizar) van junto al título: la vista pone $accionesReporte = true.
 * $extras: filtros adicionales:
 *   ['nombre' => 'dim', 'etiqueta' => 'Dimensión', 'opciones' => ['1' => 'Unidad de Negocio'], 'valor' => '1']
 *   'tipo' => 'segmentos' los dibuja como botones (pocas opciones); por defecto, lista desplegable.
 */
function filtrosRango(string $etiqueta = 'Período', string $defecto = 'mes_anterior', array $extras = []): void {
    [$d, $h] = rangoRapido($defecto); ?>
    <form id="form-filtros" class="filtros" autocomplete="off">
        <div class="campo">
            <label for="f-desde"><?= e($etiqueta) ?></label>
            <input type="date" id="f-desde" name="desde" value="<?= e($d) ?>" required>
            <span class="flecha">→</span>
            <input type="date" name="hasta" value="<?= e($h) ?>" required aria-label="Hasta">
        </div>
        <div class="chips rangos-rapidos">
            <?php foreach (['mes_anterior' => 'Mes anterior', 'mes_actual' => 'Este mes', 'ultimos_3_meses' => 'Últimos 3 meses', 'anio_actual' => 'Año en curso', 'anio_anterior' => 'Año anterior'] as $k => $txt): ?>
                <button type="button" class="chip <?= $k === $defecto ? 'active' : '' ?>" data-rango="<?= $k ?>"><?= $txt ?></button>
            <?php endforeach; ?>
        </div>
        <?php foreach ($extras as $x): ?>
            <?php if (($x['tipo'] ?? '') === 'segmentos'): ?>
                <div class="campo">
                    <span class="lbl"><?= e($x['etiqueta']) ?></span>
                    <div class="seg" role="radiogroup" aria-label="<?= e($x['etiqueta']) ?>">
                        <?php foreach ($x['opciones'] as $v => $txt): ?>
                            <label><input type="radio" name="<?= e($x['nombre']) ?>" id="f-<?= e($x['nombre'] . '-' . $v) ?>" value="<?= e($v) ?>" <?= (string)$v === (string)($x['valor'] ?? '') ? 'checked' : '' ?>><span><?= e($txt) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php else: ?>
                <div class="campo">
                    <label for="f-<?= e($x['nombre']) ?>"><?= e($x['etiqueta']) ?></label>
                    <select id="f-<?= e($x['nombre']) ?>" name="<?= e($x['nombre']) ?>">
                        <?php foreach ($x['opciones'] as $v => $txt): ?>
                            <option value="<?= e($v) ?>" <?= (string)$v === (string)($x['valor'] ?? '') ? 'selected' : '' ?>><?= e($txt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
    </form>
    <div id="estado-reporte" class="estado"></div>
    <div id="resultado"></div>
    <?php
}

/**
 * Filtros de un informe "a una fecha" (sin rango): una fecha de referencia
 * (por defecto hoy) y los filtros extra, con el mismo formato que filtrosRango().
 */
function filtrosFecha(string $etiqueta, array $extras = []): void { ?>
    <form id="form-filtros" class="filtros" autocomplete="off">
        <div class="campo">
            <label for="f-fecha"><?= e($etiqueta) ?></label>
            <input type="date" id="f-fecha" name="fecha" value="<?= e(date('Y-m-d')) ?>" required>
        </div>
        <?php foreach ($extras as $x): ?>
            <div class="campo">
                <?php if (($x['tipo'] ?? '') === 'segmentos'): ?>
                    <span class="lbl"><?= e($x['etiqueta']) ?></span>
                    <div class="seg" role="radiogroup" aria-label="<?= e($x['etiqueta']) ?>">
                        <?php foreach ($x['opciones'] as $v => $txt): ?>
                            <label><input type="radio" name="<?= e($x['nombre']) ?>" value="<?= e($v) ?>" <?= (string)$v === (string)($x['valor'] ?? '') ? 'checked' : '' ?>><span><?= e($txt) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <label for="f-<?= e($x['nombre']) ?>"><?= e($x['etiqueta']) ?></label>
                    <select id="f-<?= e($x['nombre']) ?>" name="<?= e($x['nombre']) ?>">
                        <?php foreach ($x['opciones'] as $v => $txt): ?>
                            <option value="<?= e($v) ?>" <?= (string)$v === (string)($x['valor'] ?? '') ? 'selected' : '' ?>><?= e($txt) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </form>
    <div id="estado-reporte" class="estado"></div>
    <div id="resultado"></div>
    <?php
}

/** Filtro "Comparar con" (mismo para todos los informes). */
function filtroComparar(): array {
    return ['nombre' => 'comp', 'etiqueta' => 'Comparar con', 'valor' => '',
        'opciones' => ['' => 'Sin comparar', 'anterior' => 'Período anterior', 'anio' => 'Mismo período del año anterior']];
}
