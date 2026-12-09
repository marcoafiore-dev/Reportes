<?php
/* ==============================================================
   ms_rep_login.php — inicio del login con Microsoft 365
   (OAuth2 Authorization Code + PKCE). La vuelta llega a ms_rep_callback.php.
   Usa la misma sesión (RPTSESSID) que el login normal, vía funciones.php.
============================================================== */
require_once __DIR__ . '/funciones.php';
$cfg = require __DIR__ . '/ms365_config.php';

function repB64url(string $bin): string {
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

// Solo se vuelve a una página interna del sitio (mismo criterio que login_handler.php).
$volver = (string)($_GET['volver'] ?? '');
if ($volver === '' || !preg_match('#^/?[A-Za-z0-9_\-./?=&%]*$#', $volver) || strpos($volver, '//') !== false || stripos($volver, 'login') !== false) {
    $volver = 'index.php';
}

$guid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
if (!preg_match($guid, (string)$cfg['tenant_id']) || !preg_match($guid, (string)$cfg['client_id'])
    || empty($cfg['client_secret']) || strpos((string)$cfg['client_secret'], 'PEGAR') === 0) {
    error_log('[Reportes login MS] ms365_config.php incompleto (tenant_id / client_id / client_secret)');
    $_SESSION['login_error'] = 'El ingreso con Microsoft no está configurado en el servidor. Avisá a Sistemas.';
    redirigir('login.html');
}

// Entra solo acepta las URL de vuelta registradas en la app, así que el host no se puede falsear.
$host = strtolower(preg_replace('/[^a-z0-9.\-:]/i', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
$dir  = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$redirectUri = 'https://' . $host . $dir . '/ms_rep_callback.php';

$state     = bin2hex(random_bytes(16));
$nonce     = bin2hex(random_bytes(16));
$verifier  = repB64url(random_bytes(48));
$challenge = repB64url(hash('sha256', $verifier, true));

$_SESSION['ms_oauth_rep'] = [
    'state'    => $state,
    'nonce'    => $nonce,
    'verifier' => $verifier,
    'redirect' => $redirectUri,
    'volver'   => $volver,
    'ts'       => time(),
];

$params = [
    'client_id'             => $cfg['client_id'],
    'response_type'         => 'code',
    'redirect_uri'          => $redirectUri,
    'response_mode'         => 'query',
    'scope'                 => 'openid profile email',
    'state'                 => $state,
    'nonce'                 => $nonce,
    'code_challenge'        => $challenge,
    'code_challenge_method' => 'S256',
    'prompt'                => 'select_account',
];
if (!empty($cfg['domain_hint'])) {
    $params['domain_hint'] = $cfg['domain_hint'];
}

redirigir('https://login.microsoftonline.com/' . rawurlencode($cfg['tenant_id'])
        . '/oauth2/v2.0/authorize?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
