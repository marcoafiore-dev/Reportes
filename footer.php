<?php
// Bloqueo de acceso directo por URL.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(403); exit; }
/* ==============================================================
   footer.php — cierra el layout y carga los scripts.
   Opcional en la vista, antes de incluirlo:
     $scriptsPagina = ['assets/js/visor.js', ...];   // archivos extra
     $jsPagina      = '<script>...</script>';        // JS propio de la vista (va antes de $scriptsPagina)
============================================================== */
$scriptsPagina = $scriptsPagina ?? [];
$jsPagina = $jsPagina ?? '';

// Ítems del buscador (Ctrl+K): reportes que el usuario puede ver + páginas generales.
$itemsBuscador = [['grupo' => 'General', 'nombre' => 'Inicio', 'ruta' => 'Catálogo de reportes', 'icono' => 'fas fa-th-large', 'url' => 'index.php']];
foreach (reportesVisibles($usuario) as $r) {
    $itemsBuscador[] = ['grupo' => 'Reportes', 'nombre' => $r['nombre'] . ($r['archivo'] ? '' : ' (pronto)'), 'ruta' => implode(' › ', $r['ruta']),
        'icono' => $r['icono'], 'url' => $r['archivo'] ?: 'reporte_pendiente.php?r=' . $r['codigo'], 'extra' => $r['descripcion'] . ' ' . ($r['menu'] ?? '')];
}
if ($usuario['rol'] === 'admin') {
    $itemsBuscador[] = ['grupo' => 'Administración', 'nombre' => 'Usuarios', 'ruta' => 'Usuarios y permisos por reporte', 'icono' => 'fas fa-users', 'url' => 'usuarios.php'];
    $itemsBuscador[] = ['grupo' => 'Administración', 'nombre' => 'Registro de ejecuciones', 'ruta' => 'Quién corrió qué y cuánto tardó', 'icono' => 'fas fa-history', 'url' => 'actividad.php'];
}
?>
        </main>
        <footer class="pie"><?= e(APP_NOMBRE) ?> · datos de SAP Business One (<?= e(SAP_SL_COMPANYDB) ?>)</footer>
    </div>
</div>

<?php if (!empty($accionesReporte)) { require_once __DIR__ . '/ayuda.php'; echo panelAyuda((string)$vistaActiva); } ?>

<!-- Buscador de reportes (Ctrl+K) -->
<div class="bk-velo" id="bk-velo"></div>
<div class="bk" id="bk" role="dialog" aria-label="Buscar reporte">
    <div class="bk-in"><i class="fas fa-search"></i><input type="text" id="bk-q" placeholder="Buscar reporte o página…" autocomplete="off"><kbd>Esc</kbd></div>
    <div class="bk-lista" id="bk-lista"></div>
    <div class="bk-pie"><span><kbd>↑</kbd> <kbd>↓</kbd> moverse</span><span><kbd>Enter</kbd> abrir</span><span><kbd>Esc</kbd> cerrar</span></div>
</div>
<script>window.BUSCADOR = <?= json_encode($itemsBuscador, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>

<script src="assets/vendor/jquery/jquery.min.js"></script>
<script src="assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
<script src="assets/vendor/datatables/jquery.dataTables.min.js"></script>
<script src="assets/vendor/datatables/dataTables.bootstrap4.min.js"></script>
<script src="assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
<script>
    // Idioma y diseño comunes de todas las tablas.
    $.extend(true, $.fn.dataTable.defaults, {
        dom: '<"dt-arriba"lf><"dt-scroll"t><"dt-abajo"ip>',
        autoWidth: false,
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'Todos']],
        language: {
            decimal: ',', thousands: '.', emptyTable: 'Sin datos', info: '_START_ a _END_ de _TOTAL_', infoEmpty: '0 registros',
            infoFiltered: '(de _MAX_)', lengthMenu: 'Mostrar _MENU_', search: '', searchPlaceholder: 'Buscar…', zeroRecords: 'No hay coincidencias',
            paginate: { first: '«', last: '»', next: '›', previous: '‹' }
        }
    });
    if (window.__flash) {
        Swal.fire({icon: window.__flash.tipo, text: window.__flash.mensaje, timer: window.__flash.tipo === 'success' ? 2500 : undefined, showConfirmButton: window.__flash.tipo !== 'success'});
    }
</script>
<script src="assets/js/app.js?v=2"></script>
<?= $jsPagina ?>
<?php foreach ($scriptsPagina as $s): ?>
<script src="<?= e($s) ?>"></script>
<?php endforeach; ?>
</body>
</html>
