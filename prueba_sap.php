<?php
/* ==============================================================
   prueba_sap.php — diagnóstico paso a paso (solo admin).
   Cada paso es un request corto y muestra texto plano con tiempos y
   errores, para ver dónde se corta cuando el Diagnóstico da HTTP 500.
   Abrir los pasos EN ORDEN. Se puede borrar cuando todo funcione.
============================================================== */
ini_set('display_errors', '1');
error_reporting(E_ALL);
require_once __DIR__ . '/funciones.php';
requerirAdmin();
session_write_close();
header('Content-Type: text/plain; charset=utf-8');

$paso = $_GET['paso'] ?? '';
$t0 = microtime(true);
$seg = fn() => number_format(microtime(true) - $t0, 2, ',', '') . ' s';

if ($paso === '') {
    header('Content-Type: text/html; charset=utf-8');
    echo '<h3>Prueba SAP paso a paso — base ' . e(SAP_SL_COMPANYDB) . ' (' . e(SAP_ENTORNO) . ')</h3><p>Abrí los pasos en orden, de a uno:</p><ol>';
    foreach ([
        'servidor' => 'Servidor: PHP, límites, extensiones, escritura del archivo de sesión',
        'conexion' => 'Conexión de red al Service Layer (sin login, timeout 15 s)',
        'login'    => 'Login a SAP',
        'crear'    => 'Crear / actualizar una consulta de prueba (RPT_DIAG_PING)',
        'ejecutar' => 'Ejecutar la consulta de prueba',
        'jdt1'     => 'Consulta pesada: líneas de asiento del mes anterior (JDT1)',
    ] as $k => $txt) {
        echo '<li><a href="?paso=' . $k . '" target="_blank">' . e($txt) . '</a></li>';
    }
    echo '</ol>';
    exit;
}

try {
    switch ($paso) {
        case 'servidor':
            echo 'PHP ' . PHP_VERSION . ' · SAPI ' . PHP_SAPI . "\n";
            echo 'max_execution_time = ' . ini_get('max_execution_time') . " s\n";
            echo 'memory_limit = ' . ini_get('memory_limit') . "\n";
            echo 'set_time_limit disponible: ' . (function_exists('set_time_limit') && @set_time_limit(300) ? 'sí' : 'NO') . "\n";
            echo 'max_execution_time después de set_time_limit = ' . ini_get('max_execution_time') . " s\n";
            echo 'disable_functions = ' . (ini_get('disable_functions') ?: '(ninguna)') . "\n";
            echo 'curl: ' . (function_exists('curl_version') ? curl_version()['version'] . ' / SSL ' . curl_version()['ssl_version'] : 'NO INSTALADO') . "\n";
            echo 'mysqli: ' . (extension_loaded('mysqli') ? 'sí' : 'NO') . ' · mysqlnd: ' . (extension_loaded('mysqlnd') ? 'sí' : 'NO') . "\n";
            echo 'Servidor web: ' . ($_SERVER['SERVER_SOFTWARE'] ?? '?') . "\n";
            $f = SAP_SL_SESSION_CACHE_FILE;
            $ok = @file_put_contents($f . '.test', 'ok') !== false;
            @unlink($f . '.test');
            echo 'Escritura en ' . basename($f) . ': ' . ($ok ? 'OK' : 'NO SE PUEDE ESCRIBIR (dar permiso de escritura a la carpeta del sitio)') . "\n";
            break;

        case 'conexion':
            $ch = curl_init(rtrim(SAP_SL_BASE_URL, '/') . '/');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => SAP_SL_VERIFY_SSL, CURLOPT_SSL_VERIFYHOST => SAP_SL_VERIFY_SSL ? 2 : 0]);
            curl_exec($ch);
            $err = curl_error($ch);
            $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $ip = curl_getinfo($ch, CURLINFO_PRIMARY_IP);
            curl_close($ch);
            echo 'URL: ' . SAP_SL_BASE_URL . "\nIP: $ip\nHTTP: $http\n";
            echo $err !== '' ? "ERROR de red: $err\n" : "Conexión OK (cualquier código HTTP sirve: lo importante es que respondió)\n";
            break;

        case 'login':
            @unlink(SAP_SL_SESSION_CACHE_FILE);
            $cookie = sapLogin();
            echo 'Login OK contra ' . SAP_SL_COMPANYDB . ' con ' . SAP_SL_USERNAME . "\nCookie: " . substr($cookie, 0, 40) . "…\n";
            echo 'Archivo de sesión guardado: ' . (is_file(SAP_SL_SESSION_CACHE_FILE) ? 'sí' : 'NO (no se puede escribir; cada request va a hacer login de nuevo)') . "\n";
            break;

        case 'crear':
            dbq('DELETE FROM sap_consultas WHERE codigo = ?', ['RPT_DIAG_PING']);
            sapAsegurarConsulta('RPT_DIAG_PING', 'Reportes - Ping', 'select count(T0.DimCode) as cantidad from ODIM T0');
            echo "Consulta RPT_DIAG_PING creada/actualizada en SAP.\n";
            break;

        case 'ejecutar':
            $f = sapConsulta('RPT_DIAG_PING', 'Reportes - Ping', 'select count(T0.DimCode) as cantidad from ODIM T0');
            echo 'Consulta ejecutada OK. Resultado: ' . json_encode($f) . "\n";
            break;

        case 'jdt1':
            [$d, $h] = rangoRapido('mes_anterior');
            $f = sapConsulta('RPT_DIAG_USO_DIM', 'Reportes - Diagnóstico uso de dimensiones',
                'select count(T1.Line_ID) as lineas, count(T1.ProfitCode) as dim1, count(T1.OcrCode2) as dim2, '
                . 'count(T1.OcrCode3) as dim3, count(T1.OcrCode4) as dim4, count(T1.OcrCode5) as dim5 '
                . 'from JDT1 T1 where T1.RefDate >= :desde and T1.RefDate <= :hasta', ['desde' => sapFecha($d), 'hasta' => sapFecha($h)]);
            echo "Período $d a $h\nResultado: " . json_encode($f) . "\n";
            break;

        default:
            echo "Paso desconocido.\n";
    }
} catch (Throwable $ex) {
    echo 'ERROR: ' . get_class($ex) . ': ' . $ex->getMessage() . "\n(" . basename($ex->getFile()) . ':' . $ex->getLine() . ")\n";
}
echo "\nTiempo: " . $seg() . "\n";
