<?php
// Bloqueo de acceso directo por URL.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(403); exit; }
/* ==============================================================
   sap_service_layer.php — Plataforma de Reportes
   Copia recortada del sap_service_layer.php del SIOC: solo lo
   necesario para CONSULTAR (login con sesión cacheada + request
   genérico + reintento si la sesión venció). Mismas firmas que en
   el SIOC: sapLogin(), sapRequest(), sapRequestIntegraciones().
   No crea ni modifica documentos en SAP.
============================================================== */

/* ==============================================================
   ⚙️ CONFIGURACIÓN
============================================================== */

// 'test' = Z_LOGANT_R1 | 'prod' = LOGANT_PROD
// Pasar a 'prod' cuando cada reporte esté validado contra test.
require_once __DIR__ . '/config_privada.php';
$__sap = repConfig('sap');
define('SAP_ENTORNO', $__sap['entorno'] === 'test' ? 'test' : 'prod');
define('SAP_SL_BASE_URL', $__sap['base_url']);
define('SAP_SL_COMPANYDB', $__sap[SAP_ENTORNO]['companydb']);
define('SAP_SL_USERNAME', $__sap[SAP_ENTORNO]['usuario']);
define('SAP_SL_PASSWORD', $__sap[SAP_ENTORNO]['password']);
unset($__sap);

// ⚠️ TEMPORAL (igual que en el SIOC): el certificado del Service Layer
// está vencido. Volver a true cuando Teknos lo renueve.
define('SAP_SL_VERIFY_SSL', false);

// Sesión cacheada PROPIA de esta plataforma (no compartir con el SIOC).
// Fuera del webroot: el archivo tiene la cookie de sesión de SAP.
define('SAP_SL_SESSION_CACHE_FILE', (string)repConfig('sap_cache_file', sys_get_temp_dir() . '/reportes_sap_session_cache.json'));

// Timeout por request (seg.): los informes tardan más que un alta de OC.
define('SAP_SL_TIMEOUT', 180);

// Prefijo de las consultas guardadas (/SQLQueries) que crea esta
// plataforma, para distinguirlas de las del SIOC (SIOC_*).
define('SAP_SQL_PREFIJO', 'RPT_');

/* ==============================================================
   🔌 Login / sesión
============================================================== */
function sapLogin(): string {
    if (is_file(SAP_SL_SESSION_CACHE_FILE)) {
        $cache = json_decode((string)@file_get_contents(SAP_SL_SESSION_CACHE_FILE), true);
        if (is_array($cache) && !empty($cache['cookie']) && !empty($cache['creado_en'])
            && ($cache['companydb'] ?? null) === SAP_SL_COMPANYDB
            && (time() - (int)$cache['creado_en']) < (25 * 60)) {
            return $cache['cookie'];
        }
    }

    $ch = curl_init(rtrim(SAP_SL_BASE_URL, '/') . '/Login');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode(['CompanyDB' => SAP_SL_COMPANYDB, 'UserName' => SAP_SL_USERNAME, 'Password' => SAP_SL_PASSWORD]),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_SSL_VERIFYPEER => SAP_SL_VERIFY_SSL,
        CURLOPT_SSL_VERIFYHOST => SAP_SL_VERIFY_SSL ? 2 : 0,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $respuesta = curl_exec($ch);
    if ($respuesta === false) {
        $error = curl_error($ch);
        curl_close($ch);
        throw new Exception('No se pudo conectar al Service Layer: ' . $error);
    }
    $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerLen = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    $headers = substr($respuesta, 0, $headerLen);
    $body    = substr($respuesta, $headerLen);
    if ($httpCode !== 200) {
        $detalle = json_decode($body, true);
        throw new Exception("Login al Service Layer falló (HTTP $httpCode): " . ($detalle['error']['message']['value'] ?? $body));
    }

    $cookies = [];
    foreach (explode("\r\n", $headers) as $linea) {
        if (stripos($linea, 'Set-Cookie:') === 0) {
            $partes = explode(';', trim(substr($linea, strlen('Set-Cookie:'))));
            $cookies[] = trim($partes[0]);
        }
    }
    if (empty($cookies)) {
        throw new Exception('El Service Layer respondió 200 pero no envió cookies de sesión.');
    }
    $cookieString = implode('; ', $cookies);

    @file_put_contents(SAP_SL_SESSION_CACHE_FILE, json_encode([
        'cookie' => $cookieString, 'creado_en' => time(), 'companydb' => SAP_SL_COMPANYDB,
    ]), LOCK_EX);

    return $cookieString;
}

/**
 * Request genérico al Service Layer. Devuelve
 * ['http_code' => int, 'body' => array|null, 'raw' => string].
 */
function sapRequest(string $metodo, string $endpoint, ?array $payload, string $cookie, array $headersExtra = []): array {
    $ch = curl_init(rtrim(SAP_SL_BASE_URL, '/') . '/' . ltrim($endpoint, '/'));
    $metodo = strtoupper($metodo);

    $headers = ['Content-Type: application/json', 'Cookie: ' . $cookie];
    foreach ($headersExtra as $h) {
        $headers[] = $h;
    }
    if (in_array($metodo, ['PATCH', 'PUT'], true)) {
        $headers[] = 'If-Match: *';
    }
    $bodyJson = $payload !== null ? json_encode($payload) : null;
    if ($bodyJson !== null) {
        $headers[] = 'Content-Length: ' . strlen($bodyJson);
    }

    $opciones = [
        CURLOPT_CUSTOMREQUEST  => $metodo,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => SAP_SL_VERIFY_SSL,
        CURLOPT_SSL_VERIFYHOST => SAP_SL_VERIFY_SSL ? 2 : 0,
        CURLOPT_TIMEOUT        => SAP_SL_TIMEOUT,
    ];
    if ($bodyJson !== null) {
        $opciones[CURLOPT_POSTFIELDS] = $bodyJson;
    }
    curl_setopt_array($ch, $opciones);

    $raw = curl_exec($ch);
    if ($raw === false) {
        $error = curl_error($ch);
        curl_close($ch);
        throw new Exception('Error de conexión con el Service Layer: ' . $error);
    }
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['http_code' => $httpCode, 'body' => $raw !== '' ? json_decode($raw, true) : null, 'raw' => $raw];
}

/** sapRequest con la sesión cacheada y un reintento si venció (401). */
function sapRequestIntegraciones(string $metodo, string $endpoint, ?array $payload = null, array $headers = []): array {
    $r = sapRequest($metodo, $endpoint, $payload, sapLogin(), $headers);
    if ($r['http_code'] === 401) {
        @unlink(SAP_SL_SESSION_CACHE_FILE);
        $r = sapRequest($metodo, $endpoint, $payload, sapLogin(), $headers);
    }
    return $r;
}

function sapErrorDe(array $r): string {
    $msg = $r['body']['error']['message']['value'] ?? null;
    if (!is_string($msg) || $msg === '') {
        $msg = substr(trim((string)$r['raw']), 0, 300);
    }
    return "SAP respondió HTTP {$r['http_code']}: $msg";
}

/* ==============================================================
   📊 Consultas guardadas (/SQLQueries) para los reportes
   Los informes nativos de SAP no están en el Service Layer: se
   replican con consultas guardadas que se crean, se mantienen al día
   y se ejecutan con parámetros.

   sapConsulta('RPT_CC_SALDOS', 'Reportes - Saldos por CC',
       "select T1.ProfitCode as cc, sum(T1.Debit) as debe from JDT1 T1 where T1.RefDate >= :desde ...",
       ['desde' => '20260901', 'hasta' => '20260930']);

   - Devuelve TODAS las filas (pagina sola) con claves en minúscula:
     usar alias en minúscula en el SQL.
   - Si el SQL cambia en el código, se actualiza solo en SAP (se
     guarda un hash en la tabla sap_consultas).
   - SQLQueries no admite UNION en varias versiones: si hace falta,
     dos consultas y se combinan en PHP.
============================================================== */
function sapConsulta(string $codigo, string $nombre, string $sql, array $params = [], int $maxPaginas = 400): array {
    if (strpos($codigo, SAP_SQL_PREFIJO) !== 0) {
        $codigo = SAP_SQL_PREFIJO . $codigo;
    }
    if (strlen($codigo) > 20) {
        throw new InvalidArgumentException("El código de consulta \"$codigo\" supera los 20 caracteres que admite SAP.");
    }
    $nombre = mb_substr($nombre, 0, 100);
    sapAsegurarConsulta($codigo, $nombre, $sql);

    $partes = [];
    foreach ($params as $k => $v) {
        $v = (string)$v;
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string)$k) || !preg_match('/^[A-Za-z0-9_.\- ]*$/', $v)) {
            throw new InvalidArgumentException("Parámetro inválido para la consulta $codigo: $k");
        }
        $partes[] = $k . "='" . $v . "'";
    }
    $body = $partes ? ['ParamList' => implode('&', $partes)] : null;

    $endpoint = "/SQLQueries('$codigo')/List";
    $filas = [];
    $recreada = false;
    for ($pag = 0; $pag < $maxPaginas; $pag++) {
        $r = sapRequestIntegraciones('POST', $endpoint, $body, ['Prefer: odata.maxpagesize=500']);

        // La consulta ya no existe en SAP (la borraron o cambió la base): se recrea.
        if ($r['http_code'] === 404 && $pag === 0 && !$recreada) {
            $recreada = true;
            dbq('DELETE FROM sap_consultas WHERE codigo = ? AND companydb = ?', [$codigo, SAP_SL_COMPANYDB]);
            sapAsegurarConsulta($codigo, $nombre, $sql);
            $pag--;
            continue;
        }
        if ($r['http_code'] !== 200) {
            throw new RuntimeException("Error al ejecutar la consulta $codigo. " . sapErrorDe($r));
        }
        foreach ($r['body']['value'] ?? [] as $f) {
            $filas[] = array_change_key_case($f, CASE_LOWER);
        }
        $next = $r['body']['odata.nextLink'] ?? $r['body']['@odata.nextLink'] ?? null;
        if (!$next) {
            return $filas;
        }
        $endpoint = '/' . ltrim(preg_replace('#^.*?/b1s/v\d/#', '', $next), '/');
    }
    throw new RuntimeException("La consulta $codigo devolvió más de " . ($maxPaginas * 500) . ' filas. Acotá el rango.');
}

/** Crea la consulta en SAP o la actualiza si su SQL cambió. */
function sapAsegurarConsulta(string $codigo, string $nombre, string $sql): void {
    $hash = sha1($sql . '|' . $nombre);
    if (dbValor('SELECT sql_hash FROM sap_consultas WHERE codigo = ? AND companydb = ?', [$codigo, SAP_SL_COMPANYDB]) === $hash) {
        return;
    }
    $crear = sapRequestIntegraciones('POST', '/SQLQueries', ['SqlCode' => $codigo, 'SqlName' => $nombre, 'SqlText' => $sql]);
    if ($crear['http_code'] !== 201) {
        // Tabla no habilitada para SQLQueries en el Service Layer: no tiene
        // sentido intentar el PATCH (sería otro pedido lento con el mismo error).
        $msgCrear = sapErrorDe($crear);
        if (stripos($msgCrear, 'not accessible') !== false || stripos($msgCrear, 'no accesible') !== false) {
            throw new RuntimeException('SAP no permite usar esa tabla en consultas del Service Layer (' . $msgCrear . '). '
                . 'Hay que usar la entidad OData equivalente o pedirle a Teknos que la habilite para SQLQueries.');
        }
        $upd = sapRequestIntegraciones('PATCH', "/SQLQueries('$codigo')", ['SqlName' => $nombre, 'SqlText' => $sql]);
        if (!in_array($upd['http_code'], [200, 204], true)) {
            throw new RuntimeException("No se pudo crear la consulta $codigo en SAP (" . sapErrorDe($crear) . ') ni actualizarla (' . sapErrorDe($upd) . ').');
        }
    }
    dbq('INSERT INTO sap_consultas (codigo, nombre, sql_hash, companydb) VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE nombre = VALUES(nombre), sql_hash = VALUES(sql_hash)',
        [$codigo, $nombre, $hash, SAP_SL_COMPANYDB]);
}

/**
 * GET paginado de una entidad OData del Service Layer (ej. "/ProfitCenters").
 * Sirve para los maestros que SQLQueries no deja consultar (ODIM, OPRC,
 * OOCR...): las entidades nativas no dependen de esa habilitación.
 * Devuelve todas las filas tal cual las manda SAP.
 */
function sapGetTodo(string $endpoint, int $maxPaginas = 50): array {
    $filas = [];
    for ($pag = 0; $pag < $maxPaginas; $pag++) {
        $r = sapRequestIntegraciones('GET', $endpoint, null, ['Prefer: odata.maxpagesize=500']);
        if ($r['http_code'] !== 200) {
            throw new RuntimeException("Error al consultar $endpoint. " . sapErrorDe($r));
        }
        $filas = array_merge($filas, $r['body']['value'] ?? []);
        $next = $r['body']['odata.nextLink'] ?? $r['body']['@odata.nextLink'] ?? null;
        if (!$next) {
            return $filas;
        }
        $endpoint = '/' . ltrim(preg_replace('#^.*?/b1s/v\d/#', '', $next), '/');
    }
    return $filas;
}

/** 'YYYY-MM-DD' -> 'YYYYMMDD' (formato de los :parámetros de fecha). */
function sapFecha(string $ymd): string {
    return str_replace('-', '', $ymd);
}
