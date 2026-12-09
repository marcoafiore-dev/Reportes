<?php
// Bloqueo de acceso directo por URL (refuerzo de .htaccess / web.config).
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(403); exit; }

require_once __DIR__ . '/config_privada.php';
$__db = repConfig('db');
$servername = $__db['host'];
$username   = $__db['user'];
$password   = $__db['pass'];
$dbname     = $__db['name'];
unset($__db);

// Crear conexión
$conn = new mysqli($servername, $username, $password, $dbname);

// Verificar conexión
if ($conn->connect_error) {
    error_log('[reportes] Conexión a la base fallida: ' . $conn->connect_error);
    die('No se pudo conectar con la base de datos. Intentá de nuevo en unos minutos.');
}
$conn->set_charset('utf8mb4');
?>
