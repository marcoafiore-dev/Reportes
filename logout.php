<?php
require_once __DIR__ . '/funciones.php';

// El link de "Cerrar sesión" lleva el token CSRF para que un sitio
// externo no pueda desloguear al usuario con una imagen o un link.
if (hash_equals(csrfToken(), (string)($_GET['csrf_token'] ?? ''))) {
    authLogout();
}
redirigir('login.html');
