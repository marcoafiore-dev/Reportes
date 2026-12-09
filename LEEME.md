# Plataforma de Reportes — Logística Antártica

Sitio: reportes.logisticaantartica.com · Base: db.reportes · Datos: SAP Business One (Service Layer)

## Instalación
1. Subir todo al document root del sitio.
2. Copiar la carpeta `img/` de otro sistema (usa `img/logant.png` y `img/fondo01.jpg`).
3. phpMyAdmin → base `db.reportes` → Importar `install.sql`.
4. Revisar `db_connection.php` (usuario / contraseña / base).
5. Abrir `/setup.php` y crear el primer administrador (después se desactiva solo).
6. Administración › Sistema › Diagnóstico de conexión SAP → Generar.

## Archivos
- `db_connection.php` — conexión mysqli `$conn` (lo único que toca la base).
- `sap_service_layer.php` — configuración SAP (`SAP_ENTORNO` test/prod), sapLogin(), sapRequest(), sapConsulta().
- `funciones.php` — sesión, login, permisos, catálogo de reportes, caché y log.
- `header.php` / `sidebar.php` / `footer.php` — layout común (AdminLTE).
- `login.html` (+ `login_estado.php` para el token) + `login_handler.php`, `logout.php`, `setup.php`, `index.php`, `usuarios.php`, `actividad.php`.
- Cada reporte: `vista.php` + `vista_ajax.php` (ej. `diagnostico_sap.php` + `diagnostico_sap_ajax.php`).

## Agregar un reporte
1. Sumarlo en `catalogoReportes()` (funciones.php) con su `archivo`.
2. Crear la vista copiando `diagnostico_sap.php` (cambiar código y ajax).
3. Crear el `_ajax.php` copiando `diagnostico_sap_ajax.php`: valida, llama a `reporteEjecutar()` y arma
   kpis / avisos / gráficos / tablas con `sapConsulta()`.
