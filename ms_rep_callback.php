<?php
/* ==============================================================
   ms_rep_callback.php — vuelta del login de Microsoft 365.
   1. Valida state (anti-CSRF) y canjea el code por tokens (server-to-server, con PKCE).
   2. Valida el id_token (tenant, audiencia, emisor, nonce, vencimiento).
   3. Busca el usuario por ms_oid o email y abre la MISMA sesión que authLogin()
      ($_SESSION['usuario'] + ultima_actividad). Rol y permisos por reporte no cambian.
   Los errores se muestran en login.html igual que los del login normal (login_estado.php).
============================================================== */
require_once __DIR__ . '/funciones.php';
$cfg = require __DIR__ . '/ms365_config.php';

function msVolver(string $mensaje): void {
    $_SESSION['login_error'] = $mensaje;
    redirigir('login.html');
}

function msLog(string $msg): void {
    error_log('[Reportes login MS] ' . $msg);
}

function repB64urlDecode(string $txt): string {
    $txt = strtr($txt, '-_', '+/');
    return base64_decode($txt . str_repeat('=', (4 - strlen($txt) % 4) % 4)) ?: '';
}

const MS_ERR_CONEXION = 'No se pudo conectar con Microsoft. Probá de nuevo en unos minutos.';

// ── 1. Respuesta de Microsoft ─────────────────────────────────────────
if (isset($_GET['error'])) {
    msLog('MS error: ' . ($_GET['error'] ?? '') . ' ' . ($_GET['error_description'] ?? ''));
    msVolver($_GET['error'] === 'access_denied' ? 'Se canceló el ingreso con Microsoft.' : MS_ERR_CONEXION);
}

$oauth = $_SESSION['ms_oauth_rep'] ?? null;
unset($_SESSION['ms_oauth_rep']);

if (!$oauth || empty($_GET['state']) || !hash_equals($oauth['state'], (string)$_GET['state'])
    || time() - (int)$oauth['ts'] > 600) {
    msVolver('El intento de ingreso venció. Volvé a tocar "Ingresar con Microsoft".');
}
if (empty($_GET['code'])) {
    msVolver(MS_ERR_CONEXION);
}

// ── 2. Canje del code por tokens ──────────────────────────────────────
$ch = curl_init('https://login.microsoftonline.com/' . rawurlencode($cfg['tenant_id']) . '/oauth2/v2.0/token');
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 15,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_POSTFIELDS     => http_build_query([
        'client_id'     => $cfg['client_id'],
        'client_secret' => $cfg['client_secret'],
        'grant_type'    => 'authorization_code',
        'code'          => $_GET['code'],
        'redirect_uri'  => $oauth['redirect'],
        'code_verifier' => $oauth['verifier'],
        'scope'         => 'openid profile email',
    ]),
]);
$resp     = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr  = curl_error($ch);
curl_close($ch);

if ($resp === false || $httpCode !== 200) {
    msLog("Token endpoint HTTP $httpCode $curlErr " . substr((string)$resp, 0, 500));
    msVolver(MS_ERR_CONEXION);
}
$tokens = json_decode($resp, true);
if (empty($tokens['id_token'])) {
    msVolver(MS_ERR_CONEXION);
}

// ── 3. Validación del id_token ────────────────────────────────────────
// Llega directo del endpoint de Microsoft por TLS (OIDC Core §3.1.3.7); igual se validan los claims.
$partes = explode('.', $tokens['id_token']);
$claims = count($partes) === 3 ? json_decode(repB64urlDecode($partes[1]), true) : null;

$issEsperado = 'https://login.microsoftonline.com/' . $cfg['tenant_id'] . '/v2.0';
if (
    !is_array($claims)
    || ($claims['aud'] ?? '') !== $cfg['client_id']
    || ($claims['iss'] ?? '') !== $issEsperado
    || ($claims['tid'] ?? '') !== $cfg['tenant_id']
    || !hash_equals($oauth['nonce'], (string)($claims['nonce'] ?? ''))
    || (int)($claims['exp'] ?? 0) < time() - 60
) {
    msLog('id_token inválido: ' . json_encode(['aud' => $claims['aud'] ?? null, 'iss' => $claims['iss'] ?? null]));
    msVolver(MS_ERR_CONEXION);
}

$oid    = (string)($claims['oid'] ?? '');
$emails = array_values(array_unique(array_filter([
    strtolower(trim((string)($claims['email'] ?? ''))),
    strtolower(trim((string)($claims['preferred_username'] ?? ''))),
])));
if ($oid === '' || !$emails) {
    msVolver(MS_ERR_CONEXION);
}
$email1 = $emails[0];
$email2 = $emails[1] ?? $emails[0];

// ── 4. Usuario de Reportes vinculado ──────────────────────────────────
try {
    asegurarEsquema();
    $filas = dbFilas(
        'SELECT * FROM usuarios
          WHERE ms_oid = ? OR LOWER(TRIM(email)) IN (?, ?)
          ORDER BY (ms_oid = ?) DESC
          LIMIT 2',
        [$oid, $email1, $email2, $oid]
    );
} catch (Throwable $e) {
    msLog('SQL: ' . $e->getMessage() . ' (¿falta correr sql/001_usuarios_ms.sql?)');
    msVolver(MS_ERR_CONEXION);
}

if (!$filas) {
    msLog("Sin usuario de Reportes para $email1 ($oid)");
    msVolver('Tu cuenta de Microsoft no está asociada a ningún usuario de Reportes. Pedile a un administrador que cargue tu correo en tu usuario.');
}
$u = $filas[0];
// Dos usuarios con el mismo correo y ninguno vinculado todavía → no adivinar
if (count($filas) > 1 && $u['ms_oid'] !== $oid) {
    msLog("Correo $email1 en más de un usuario de Reportes");
    msVolver('Tu correo figura en más de un usuario de Reportes. Avisá a un administrador.');
}
if (!(int)$u['activo']) {
    msVolver('Tu usuario está inhabilitado. Consultá con un administrador.');
}
// La cuenta MS ya quedó asociada a este usuario: no se acepta otra distinta
if (!empty($u['ms_oid']) && $u['ms_oid'] !== $oid) {
    msLog("OID distinto para usuario {$u['id']}: $oid vs {$u['ms_oid']}");
    msVolver('Tu usuario ya está vinculado a otra cuenta de Microsoft. Ingresá con tu cuenta habitual o avisá a un administrador.');
}

try {
    // Primer ingreso: fija el OID. Siempre: limpia intentos fallidos y bloqueo (Microsoft ya validó a la persona).
    dbq('UPDATE usuarios SET ms_oid = ?, intentos_fallidos = 0, bloqueado_hasta = NULL, ultimo_login = NOW() WHERE id = ?', [$oid, (int)$u['id']]);

    // Contraseña temporal pendiente (usuario nuevo o reseteado): con Microsoft no hace falta elegir una.
    // Se anula la temporal (que conoce quien la dio) para que no quede una clave válida dando vueltas.
    // Si después quiere entrar con usuario y contraseña, un administrador se la resetea.
    if ((int)($u['debe_cambiar_clave'] ?? 0)) {
        dbq('UPDATE usuarios SET debe_cambiar_clave = 0, password_hash = ? WHERE id = ?',
            [password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), (int)$u['id']]);
    }
} catch (Throwable $e) {
    msLog('SQL al actualizar usuario ' . $u['id'] . ': ' . $e->getMessage());
    msVolver(MS_ERR_CONEXION);
}

// ── 5. Sesión (igual que authLogin) ───────────────────────────────────
session_regenerate_id(true);
unset($_SESSION['cambio_clave'], $_SESSION['login_error'], $_SESSION['login_usuario']);
$_SESSION['usuario'] = ['id' => (int)$u['id'], 'usuario' => $u['usuario'], 'nombre' => $u['nombre'], 'rol' => $u['rol']];
$_SESSION['ultima_actividad'] = time();
$_SESSION['login_origen'] = 'microsoft';
auditar('login_ok', 'Microsoft 365');

redirigir($oauth['volver'] ?: 'index.php');
