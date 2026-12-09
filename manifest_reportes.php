<?php
/**
 * Reportes Logant · Manifiesto de la app instalable (PWA).
 * Se sirve desde PHP (y no como manifest.json) porque web.config / .htaccess bloquean
 * los .json del sitio (ahí está la caché de sesión de SAP) y IIS no tiene el MIME .webmanifest.
 * Las rutas son relativas al sitio.
 */
header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=3600');

// Si el sitio de pruebas tiene "test" en el dominio, la app se instala con otro nombre
$esTest = stripos($_SERVER['HTTP_HOST'] ?? '', 'test') !== false;

echo json_encode([
    'id'               => 'index.php',
    'name'             => 'Reportes Logant' . ($esTest ? ' TEST' : ''),
    'short_name'       => $esTest ? 'Reportes TEST' : 'Reportes',
    'description'      => 'Informes de SAP Business One — Logística Antártica.',
    'lang'             => 'es-AR',
    'dir'              => 'ltr',
    'start_url'        => 'index.php?origen=app',
    'scope'            => './',
    'display'          => 'standalone',
    'display_override' => ['window-controls-overlay', 'standalone'],
    'orientation'      => 'any',
    'background_color' => '#f4f5f7',
    'theme_color'      => '#9b3d98',
    'categories'       => ['business', 'finance', 'productivity'],
    'icons'            => [
        ['src' => 'img/reportes/icon-192.png',          'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'img/reportes/icon-512.png',          'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'img/reportes/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
