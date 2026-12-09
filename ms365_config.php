<?php
// Bloqueo de acceso directo por URL (refuerzo de .htaccess / web.config).
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(403); exit; }
/**
 * Reportes · Configuración de Microsoft 365 (Entra ID) para el login.
 * Misma app de Entra que SIVA, SIOC e IndumGest ("SIVA Planilla Choferes").
 *
 * El secreto de la app se lee de la configuración privada (private/reportes_config.php).
 */
require_once __DIR__ . '/config_privada.php';
return [
    'tenant_id'     => '1afa1aed-4a0d-467f-8ad1-aaa807737986',
    'client_id'     => 'ed858c95-3ccf-4665-a709-74c7ae880874',
    'client_secret' => (string)repConfig('ms365_client_secret', ''), // en private/reportes_config.php
    'domain_hint'   => '',
];
