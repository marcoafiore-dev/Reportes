<?php
// Bloqueo de acceso directo por URL (refuerzo de web.config / .htaccess).
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(403); exit; }
/* ==============================================================
   config_privada.php — lee las credenciales de la configuración privada
   (FUERA del webroot): C:/Inetpub/vhosts/logisticaantartica.com/private/reportes_config.php
   Base de datos, secreto de Microsoft 365 y usuarios del Service Layer de SAP
   ya no están escritos en el código del sitio.
============================================================== */

function repConfig(?string $clave = null, $defecto = null)
{
    static $cfg = null;
    if ($cfg === null) {
        $candidatos = [
            getenv('REPORTES_CONFIG') ?: '',
            dirname(__DIR__) . '/private/reportes_config.php',
            'C:/Inetpub/vhosts/logisticaantartica.com/private/reportes_config.php',
        ];
        $todo = null;
        foreach ($candidatos as $f) {
            if ($f !== '' && @is_file($f)) { $todo = require $f; break; }
        }
        $host = preg_replace('/:\d+$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
        if (is_array($todo) && ($host === '' || !isset($todo['sitios'][$host]))) {
            $host = (string)($todo['sitio_por_defecto'] ?? '');
        }
        if (!is_array($todo) || !isset($todo['sitios'][$host]) || !is_array($todo['sitios'][$host])) {
            error_log('[reportes] Falta private/reportes_config.php o no tiene sección para ' . ($_SERVER['HTTP_HOST'] ?? 'CLI'));
            if (PHP_SAPI !== 'cli' && !headers_sent()) {
                http_response_code(503);
                header('Content-Type: text/plain; charset=utf-8');
            }
            exit("El sistema no está configurado correctamente. Avisá a Sistemas.\n");
        }
        $cfg = $todo['sitios'][$host];
    }
    if ($clave === null) return $cfg;
    return array_key_exists($clave, $cfg) ? $cfg[$clave] : $defecto;
}
