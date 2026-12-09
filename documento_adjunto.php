<?php
/* ==============================================================
   documento_adjunto.php — abre un anexo de un documento de SAP
   (por ejemplo, el PDF de la factura electrónica), a pedido.
   Lo pide al Service Layer en el momento y lo pasa al navegador; no
   se guarda nada. Requiere permiso al Análisis de ventas.
   GET: id = AttachmentEntry del documento · linea = número de anexo
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = requerirLogin();
requerirReporte($usuario, 'ventas_analisis');
session_write_close();

$id = (int)($_GET['id'] ?? 0);
$linea = (int)($_GET['linea'] ?? -1);
if ($id <= 0 || $linea < 0) { http_response_code(400); exit('Anexo inválido.'); }

try {
    $a = sapRequestIntegraciones('GET', "/Attachments2($id)");
    $x = $a['body']['Attachments2_Lines'][$linea] ?? null;
    if ($a['http_code'] !== 200 || !$x) { http_response_code(404); exit('No se encontró el anexo en SAP.'); }
    $nombre = (string)($x['FileName'] ?? 'anexo') . (!empty($x['FileExtension']) ? '.' . $x['FileExtension'] : '');
    $r = sapRequestIntegraciones('GET', "/Attachments2($id)/\$value?filename='" . rawurlencode($nombre) . "'");
    if ($r['http_code'] !== 200 || $r['raw'] === '') {
        http_response_code(502);
        exit('SAP no devolvió el archivo (' . htmlspecialchars(sapErrorDe($r)) . '). Puede que la carpeta de anexos del servidor de SAP no sea accesible para el Service Layer.');
    }
    $ext = strtolower((string)($x['FileExtension'] ?? ''));
    $tipos = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'xml' => 'application/xml', 'txt' => 'text/plain'];
    header('Content-Type: ' . ($tipos[$ext] ?? 'application/octet-stream'));
    header('Content-Disposition: ' . (isset($tipos[$ext]) ? 'inline' : 'attachment') . '; filename="' . str_replace('"', '', $nombre) . '"');
    header('Content-Length: ' . strlen($r['raw']));
    header('X-Content-Type-Options: nosniff');
    echo $r['raw'];
} catch (Throwable $ex) {
    http_response_code(500);
    echo 'Error al traer el anexo: ' . htmlspecialchars($ex->getMessage());
}
