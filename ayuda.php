<?php
// Bloqueo de acceso directo por URL.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(403); exit; }
/* ==============================================================
   ayuda.php — textos del panel "Ayuda" de cada informe:
   Cómo se lee · Cálculos · Glosario · ¿No coincide con SAP?
   Lo usa footer.php cuando la vista pone $accionesReporte = true.
   Para un informe nuevo: agregar su entrada en ayudaReporte().
============================================================== */

/** Paso numerado de "Cómo leerlo". */
function ayPaso(int $n, string $titulo, string $texto): string {
    return '<div class="ay-paso"><span class="n">' . $n . '</span><div><b>' . $titulo . '</b><span>' . $texto . '</span></div></div>';
}
/** Pregunta desplegable. */
function ayFaq(int $n, string $q, string $a, bool $abierta = false): string {
    return '<details class="ay-faq"' . ($abierta ? ' open' : '') . '><summary><span class="ic">' . $n . '</span>' . $q . '<i class="fas fa-chevron-down c"></i></summary><div class="a">' . $a . '</div></details>';
}
/** Fila de "Cálculos". */
function ayCalc(string $nombre, string $formula, string $nota = ''): string {
    return '<div class="ay-calc"><b>' . $nombre . '</b><code>' . $formula . '</code>' . ($nota !== '' ? '<span>' . $nota . '</span>' : '') . '</div>';
}

/** Glosario común (se filtra por los términos que usa cada informe). */
function ayGlosario(array $terminos): string {
    $g = [
        'centro'    => ['Centro de costo', 'Área a la que se le asignan ingresos y gastos (por ejemplo UN-PUE · Puerto). En SAP se agrupan en dimensiones.'],
        'dimension' => ['Dimensión', 'Forma de agrupar los centros. En Logant: <b>Dimensión 1 = Unidad de Negocio</b> y <b>Dimensión 2 = Ciudad</b>. Un mismo asiento puede tener las dos.'],
        'norma'     => ['Norma de reparto', 'Regla que dice a qué centro va un importe. Las <b>directas</b> van 100 % a un centro; las <b>que reparten</b> lo dividen entre varios (por ejemplo 60 % / 40 %).'],
        'resultado' => ['Cuentas de resultado', 'Cuentas de ingreso (tipo I) y de gasto (tipo E) del plan de cuentas. Las de balance (caja, bancos, proveedores) no entran en estos informes.'],
        'contab'    => ['Fecha de contabilización', 'Fecha con la que el asiento impacta en la contabilidad. Es la que usan los filtros de período.'],
        'sincentro' => ['(sin centro)', 'Importes cargados en cuentas de resultado sin la dimensión completa. Se muestran aparte para que el total cierre con la contabilidad.'],
        'margen'    => ['Margen', 'Resultado sobre ingresos, en %. En ventas: beneficio bruto sobre las ventas de artículos.'],
        'nc'        => ['Nota de crédito', 'Documento que anula total o parcialmente una factura (devolución, descuento, error). Resta de las ventas.'],
        'beneficio' => ['Beneficio bruto', 'Venta menos el costo del artículo vendido, como lo calcula SAP en cada línea. Los servicios no tienen costo cargado.'],
        'servicio'  => ['Documento de servicio', 'Factura sin artículos de inventario (se factura un texto y una cuenta). Entra en las ventas, pero no tiene costo ni beneficio bruto.'],
        'cache'     => ['Desde caché', 'El informe se armó hace poco con los mismos filtros y se muestra guardado. Con <i class="fas fa-sync-alt"></i> se vuelve a consultar SAP.'],
        'comparar'  => ['Comparar con', '"Período anterior" es el mismo largo justo antes (septiembre contra agosto). "Mismo período del año anterior" es septiembre 2026 contra septiembre 2025.'],
    ];
    $html = '<div class="ay-bloque"><dl class="ay-glos">';
    foreach ($terminos as $t) {
        if (isset($g[$t])) $html .= '<dt>' . $g[$t][0] . '</dt><dd>' . $g[$t][1] . '</dd>';
    }
    return $html . '</dl></div>';
}

/** Preguntas comunes de "¿No coincide con SAP?" para los informes de costos. */
function ayFaqCostos(): string {
    return '<div class="ay-bloque"><h4>Si un número no te coincide con SAP, revisá en este orden</h4><p class="m0">En la gran mayoría de los casos la diferencia es de criterio, no de datos.</p></div>'
        . ayFaq(1, 'Las mismas fechas y el mismo tipo de fecha', 'La plataforma usa la <b>fecha de contabilización</b> del asiento. Si en SAP filtrás por fecha de documento o de vencimiento, los totales pueden ser distintos.', true)
        . ayFaq(2, 'La misma dimensión', 'Unidad de Negocio es la dimensión 1 y Ciudad la dimensión 2. Si en SAP elegiste otra, los centros no van a coincidir.')
        . ayFaq(3, 'Las normas de reparto', 'Lo cargado con una norma que reparte (por ejemplo 60 % / 40 %) se divide entre sus centros. Si en SAP lo ves por norma y no por centro, los importes por centro cambian; el total general es el mismo.')
        . ayFaq(4, 'Los asientos sin centro de costo', 'Lo que no tiene la dimensión cargada aparece como "(sin centro)". Algunos informes de SAP lo dejan afuera: restalo para comparar.')
        . ayFaq(5, 'Solo cuentas de resultado', 'Acá entran únicamente las cuentas de ingreso (I) y de gasto (E). Si el informe de SAP incluye cuentas de balance, los totales no van a coincidir.')
        . ayFaq(6, '¿Lo generaste hace un rato?', 'Si dice "Desde caché", los números son de la última consulta (hasta 15 minutos si el período incluye el mes en curso). Tocá <i class="fas fa-sync-alt"></i> para traerlos de nuevo.')
        . ayFinal();
}
function ayFinal(): string {
    return '<div class="ay-bloque"><h4>¿Sigue sin coincidir?</h4><p>Exportá el Excel y mandalo junto con la captura del informe de SAP al administrador de la plataforma.</p>'
        . '<div class="ay-ok"><i class="fas fa-check-circle"></i>El Excel ya incluye los filtros usados, la base de SAP y la hora en que se generó.</div></div>';
}
function ayAtajos(): string {
    return '<div class="ay-bloque"><h4>Atajos</h4><p class="m0"><kbd>Ctrl</kbd> <kbd>K</kbd> buscar otro reporte · clic en una fila: detalle · clic en un indicador comparado: qué cambió · '
        . '<i class="fas fa-file-pdf" style="color:#b42318"></i> PDF para enviar · <i class="fas fa-file-excel" style="color:#067647"></i> Excel para seguir trabajando</p></div>';
}
function aySap(string $ruta, string $como): string {
    return '<div class="ay-sap"><i class="fas fa-link"></i><div><b>Equivale en SAP a:</b> ' . $ruta . '. ' . $como . '</div></div>';
}

/** Contenido de la ayuda de un informe: ['titulo', 'tabs' => [[titulo, html]]] o null. */
function ayudaReporte(string $codigo): ?array {
    switch ($codigo) {
        case 'cc_informe_centro_costos':
            return ['titulo' => 'Informe de centro de costos', 'tabs' => [
                ['Cómo se lee',
                    '<div class="ay-bloque"><h4>¿Para qué sirve?</h4><p>Muestra cuánto ganó o perdió cada <b>centro de costo</b> (unidad de negocio o ciudad) en el período: sus ingresos, sus gastos y la diferencia. Sirve para ver qué áreas dejan resultado y cuáles no, y cómo cambian de un período a otro.</p>'
                    . aySap('Finanzas › Contabilidad de costos › Informe de centro de costos', 'Para comparar, sacalo en SAP con las mismas fechas de contabilización y la misma dimensión.') . '</div>'
                    . '<div class="ay-bloque"><h4>Cómo leerlo en 4 pasos</h4>'
                    . ayPaso(1, 'Elegí el período y la dimensión', '"Mes anterior" es lo más común. Unidad de Negocio agrupa por área; Ciudad, por sucursal.')
                    . ayPaso(2, 'Leé "En resumen"', 'Son las conclusiones principales, armadas con los mismos números del informe.')
                    . ayPaso(3, 'Mirá los indicadores y el gráfico', 'Si elegiste "Comparar con", cada indicador muestra cuánto subió o bajó: tocalo para ver qué lo explica. En el gráfico, verde gana y rojo pierde.')
                    . ayPaso(4, 'Hacé clic en un centro', 'Se abren los asientos que forman su número: fecha, cuenta, documento y comentario.')
                    . '</div>' . ayAtajos()],
                ['Cálculos', '<div class="ay-bloque">'
                    . ayCalc('Ingresos', 'Haber − Debe · cuentas de ingreso (I)')
                    . ayCalc('Gastos', 'Debe − Haber · cuentas de gasto (E)')
                    . ayCalc('Resultado', 'Ingresos − Gastos')
                    . ayCalc('Margen', 'Resultado ÷ Ingresos × 100')
                    . ayCalc('Variación', '(Actual − Comparado) ÷ |Comparado| × 100', 'En gastos, que suba se marca en rojo.')
                    . ayCalc('Normas que reparten', 'Importe × % de cada centro', 'Se usan los porcentajes vigentes en el período.')
                    . '<p class="m0 ay-nota">Se toman las líneas de asiento (JDT1) con fecha de contabilización dentro del período. El tipo de cada cuenta sale del plan de cuentas de SAP.</p></div>'],
                ['Glosario', ayGlosario(['centro', 'dimension', 'norma', 'resultado', 'contab', 'sincentro', 'margen', 'comparar', 'cache'])],
                ['¿No coincide con SAP?', ayFaqCostos()],
            ]];
        case 'cc_resumen_contabilidad':
            return ['titulo' => 'Informe de resumen de contabilidad de costos', 'tabs' => [
                ['Cómo se lee',
                    '<div class="ay-bloque"><h4>¿Para qué sirve?</h4><p>Es una <b>matriz</b>: en las filas, las cuentas (o grupos de cuentas) de ingreso y de gasto; en las columnas, los centros de costo. Sirve para ver <b>en qué se va el gasto de cada centro</b> y de dónde vienen sus ingresos.</p>'
                    . aySap('Finanzas › Contabilidad de costos › Informe de resumen de contabilidad de costos', 'Para comparar, usá las mismas fechas de contabilización y la misma dimensión.') . '</div>'
                    . '<div class="ay-bloque"><h4>Cómo leerlo</h4>'
                    . ayPaso(1, 'Elegí el detalle', '"Grupo de cuentas" junta las cuentas por su cuenta madre del plan de cuentas; "Cuenta" muestra cada una.')
                    . ayPaso(2, 'Recorré la matriz', 'Arriba los ingresos, abajo los gastos, cada bloque con su total. La última fila es el resultado de cada centro. La primera columna queda fija al desplazarte.')
                    . ayPaso(3, 'Mirá la composición', 'El gráfico muestra cómo se reparte el gasto de cada centro entre los principales grupos de cuentas.')
                    . ayPaso(4, 'Hacé clic en una fila', 'Se abren los asientos de esa cuenta o grupo, con el centro de cada línea.')
                    . '</div>' . ayAtajos()],
                ['Cálculos', '<div class="ay-bloque">'
                    . ayCalc('Ingresos', 'Haber − Debe · cuentas de ingreso (I)')
                    . ayCalc('Gastos', 'Debe − Haber · cuentas de gasto (E)')
                    . ayCalc('Resultado por centro', 'Total ingresos − Total gastos de la columna')
                    . ayCalc('Grupo de cuentas', 'Cuenta madre en el plan de cuentas', 'Si una cuenta no tiene madre, se muestra sola.')
                    . ayCalc('Normas que reparten', 'Importe × % de cada centro')
                    . '</div>'],
                ['Glosario', ayGlosario(['centro', 'dimension', 'norma', 'resultado', 'contab', 'sincentro', 'comparar', 'cache'])],
                ['¿No coincide con SAP?', ayFaqCostos()],
            ]];
        case 'cc_informe_distribucion':
            return ['titulo' => 'Informe de distribución', 'tabs' => [
                ['Cómo se lee',
                    '<div class="ay-bloque"><h4>¿Para qué sirve?</h4><p>Muestra <b>con qué normas de reparto</b> se cargaron los ingresos y gastos del período y <b>cómo se distribuyeron</b> entre los centros de costo. Sirve para controlar los repartos (por ejemplo, los gastos de administración que se dividen entre varias unidades).</p>'
                    . aySap('Finanzas › Contabilidad de costos › Informe de distribución', 'Para comparar, usá las mismas fechas de contabilización y la misma dimensión.') . '</div>'
                    . '<div class="ay-bloque"><h4>Cómo leerlo</h4>'
                    . ayPaso(1, 'Filtrá las normas', '"Que reparten" muestra solo las normas que dividen entre varios centros; "Directas", las que van 100 % a uno.')
                    . ayPaso(2, 'Mirá lo repartido', 'El indicador "Repartido entre varios centros" y el gráfico de lo que recibe cada centro muestran el peso de los repartos.')
                    . ayPaso(3, 'Revisá cada norma', 'La tabla "Normas usadas" dice a qué centros distribuye y con qué porcentaje.')
                    . ayPaso(4, 'Hacé clic', 'En una norma, ves sus asientos; en una fila de "Distribución a centros", solo la parte que le tocó a ese centro.')
                    . '</div>' . ayAtajos()],
                ['Cálculos', '<div class="ay-bloque">'
                    . ayCalc('Gastos imputados', 'Debe − Haber · cuentas E, por norma')
                    . ayCalc('Ingresos imputados', 'Haber − Debe · cuentas I, por norma')
                    . ayCalc('Asignado a un centro', 'Importe de la norma × % del centro', 'Porcentajes vigentes en el período (si la norma tiene varias versiones, la más reciente).')
                    . ayCalc('% repartido', '(Gastos + ingresos de normas que reparten) ÷ total')
                    . '</div>'],
                ['Glosario', ayGlosario(['norma', 'centro', 'dimension', 'resultado', 'contab', 'sincentro', 'comparar', 'cache'])],
                ['¿No coincide con SAP?', ayFaqCostos()],
            ]];
        case 'ventas_analisis':
            return ['titulo' => 'Análisis de ventas', 'tabs' => [
                ['Cómo se lee',
                    '<div class="ay-bloque"><h4>¿Para qué sirve?</h4><p>Muestra <b>cuánto se vendió</b> en el período, a quién, en qué unidad de negocio, qué y por qué vendedor, con el <b>beneficio bruto</b> de los artículos. Sirve para ver los principales clientes, la evolución de las ventas y el peso de cada unidad de negocio.</p>'
                    . aySap('Ventas - Clientes › Informes de ventas › Análisis de ventas', 'Para comparar, elegí la misma pestaña (Clientes, Artículos o Empleados de ventas), facturas y las mismas fechas de contabilización.') . '</div>'
                    . '<div class="ay-bloque"><h4>Cómo leerlo</h4>'
                    . ayPaso(1, 'Elegí cómo analizar', 'Por cliente, área de facturación (Transporte, Paquetería…, el campo de la factura), unidad de negocio o ciudad (dimensiones contables de las líneas) o artículo. "Por mes" agrega una tabla con una columna por mes.')
                    . ayPaso(2, 'Leé "En resumen"', 'Variación de las ventas, concentración, notas de crédito, margen y clientes nuevos o que dejaron de comprar.')
                    . ayPaso(3, 'Mirá la evolución', 'El gráfico arranca por semana (por mes si el período es largo). Arriba a la derecha se cambia a día, mes, trimestre o año.')
                    . ayPaso(4, 'Hacé clic en una fila', 'Ves los documentos con su número de factura, o las líneas del artículo. Clic en un documento: se abre completo, consultado en SAP en ese momento (cabecera, líneas, saldo pendiente y anexos, como el PDF de la factura).')
                    . '</div>' . ayAtajos()],
                ['Cálculos', '<div class="ay-bloque">'
                    . ayCalc('Importe de una línea', 'Total de la línea sin IVA × (1 − descuento del documento)')
                    . ayCalc('Ventas netas', 'Facturas − Notas de crédito', 'Las notas de crédito ya están restadas: no hay que restarlas de nuevo.')
                    . ayCalc('Facturado', 'Facturas del período sin IVA', 'Incluye las notas de débito (en SAP son facturas).')
                    . ayCalc('Beneficio bruto', 'Ganancia bruta de cada línea (SAP) = venta − costo del artículo', 'Si la venta no tiene costo cargado en SAP (servicios o artículos sin costo) se muestra "No aplica": no hay cálculo, no es un 0.')
                    . ayCalc('Margen', 'Beneficio bruto ÷ ventas con costo × 100')
                    . ayCalc('Por unidad de negocio o ciudad', 'Centro de costo de cada línea (dimensión 1 o 2)', 'Si la línea tiene una norma que reparte entre varios centros, se divide con sus porcentajes, igual que en SAP.')
                    . ayCalc('Número de factura', 'Letra + punto de venta (5 dígitos) + número (8 dígitos)', 'El número interno de SAP queda en la columna "Nº interno".')
                    . ayCalc('% del total', 'Ventas netas de la fila ÷ ventas netas totales × 100')
                    . ayCalc('En dólares', 'Importe del mes ÷ dólar BNA billete venta del último día hábil de ese mes', 'Todo el mes se divide por el mismo valor (no el del día de cada factura). Es el que carga en SAP el add-on del BNA; en el mes en curso, el último cargado. El valor usado se ve en el aviso de arriba.')
                    . '<p class="m0 ay-nota">Importes en pesos (moneda local), o en dólares con "Moneda: Dólares". No se cuentan las facturas canceladas, los documentos de cancelación ni los marcados "No libro".</p></div>'],
                ['Glosario', ayGlosario(['nc', 'beneficio', 'margen', 'servicio', 'dimension', 'centro', 'norma', 'contab', 'comparar', 'cache'])],
                ['¿No coincide con SAP?',
                    '<div class="ay-bloque"><h4>Si un número no te coincide con SAP o con el IVA ventas, revisá en este orden</h4><p class="m0">En la gran mayoría de los casos la diferencia es de criterio, no de datos.</p></div>'
                    . ayFaq(1, 'Las mismas fechas y el mismo tipo de fecha', 'La plataforma usa la <b>fecha de contabilización</b> de las facturas y notas de crédito.', true)
                    . ayFaq(2, 'Documentos "No libro"', 'Las facturas marcadas "NL" en el libro de ventas (no conectaron con ARCA y se pasaron a no libro para anularlas) no se cuentan nunca. Están al final, en "Documentos no contados".')
                    . ayFaq(3, 'Con o sin notas de crédito', 'Con "Facturas − notas de crédito" se restan las notas. Si en SAP sacás solo facturas, elegí "Solo facturas" acá.')
                    . ayFaq(4, 'Sin IVA', 'Los importes son netos de impuestos (IVA y percepciones). Si comparás contra el total de los documentos, no va a coincidir: usá la columna de importe sin impuestos.')
                    . ayFaq(5, 'Descuento del documento', 'Se aplica el descuento general de cada factura a sus líneas, igual que en el total del documento.')
                    . ayFaq(6, 'Documentos cancelados', 'No se cuentan las facturas canceladas ni sus documentos de cancelación.')
                    . ayFaq(7, 'El beneficio bruto dice "No aplica"', 'SAP calcula el beneficio restando el costo del artículo. Las facturas de servicio o de artículos sin costo no tienen nada que restar: entran en las ventas pero no en el beneficio ni en el margen.')
                    . ayFinal()],
            ]];
        case 'ventas_saldos':
            return ['titulo' => 'Antigüedad de saldos de clientes', 'tabs' => [
                ['Cómo se lee',
                    '<div class="ay-bloque"><h4>¿Para qué sirve?</h4><p>Muestra <b>cuánto deben los clientes ahora</b> y desde cuándo: lo que todavía no venció y lo vencido, por tramos de días. Sirve para ver rápido qué clientes están complicados y, por unidad de negocio, qué le toca seguir a cada gerente.</p>'
                    . aySap('Ventas - Clientes › Informes de ventas › Antigüedad de saldos de clientes', 'Para comparar, usá la misma fecha de vencimiento, todos los clientes y la moneda local.') . '</div>'
                    . '<div class="ay-bloque"><h4>Cómo leerlo</h4>'
                    . ayPaso(1, 'Elegí la fecha', '"Vencimiento al" es la fecha contra la que se calculan los días vencidos. Por defecto, hoy. Los saldos son siempre los de este momento.')
                    . ayPaso(2, 'Elegí cómo verlo', 'Por cliente, por cliente y unidad de negocio (el mismo cliente aparece una vez por cada unidad) o solo por unidad de negocio.')
                    . ayPaso(3, 'Leé los tramos', 'No vencido y vencido por días. La tabla está ordenada por la deuda vencida: arriba, los clientes a seguir.')
                    . ayPaso(4, 'Hacé clic en una fila', 'Ves cada documento abierto con su número, vencimiento, días vencidos y saldo.')
                    . '</div>' . ayAtajos()],
                ['Cálculos', '<div class="ay-bloque">'
                    . ayCalc('Saldo', 'Pendiente de cada documento abierto del cliente (debe − haber pendiente)', 'Positivo: el cliente debe. Negativo: saldo a favor (pago a cuenta o nota de crédito sin aplicar).')
                    . ayCalc('Días vencido', '"Vencimiento al" − fecha de vencimiento del documento')
                    . ayCalc('Tramo', 'No vencido si los días son 0 o menos; si no, el tramo de días que corresponde')
                    . ayCalc('Unidad de negocio', 'La de las líneas de la factura (dimensión 1)', 'Si una factura tiene líneas de varias unidades, su saldo se reparte en proporción a los importes. Pagos a cuenta y asientos quedan "Sin unidad".')
                    . ayCalc('Moneda', '"Todo en pesos": los documentos en dólares, en pesos. "Dólares aparte": esos documentos van a una tabla propia, en dólares.')
                    . '</div>'],
                ['¿No coincide con SAP?',
                    ayFaq(1, 'La misma fecha de vencimiento', 'En SAP, el informe pide la fecha de antigüedad: usá la misma que "Vencimiento al".', true)
                    . ayFaq(2, 'Moneda', 'En SAP elegí moneda local (si elegís la del socio de negocio, mezcla pesos y dólares).')
                    . ayFaq(3, 'Saldos al momento', 'La plataforma muestra los saldos de ahora (se actualizan cada 15 minutos o con "Actualizar"). Un cobro cargado recién puede tardar en verse.')
                    . ayFinal()],
            ]];
        case 'ventas_distribuidora':
            return ['titulo' => 'Distribuidora: entregas y facturación', 'tabs' => [
                ['Cómo se lee',
                    '<div class="ay-bloque"><h4>¿Para qué sirve?</h4><p>Muestra lo que la Distribuidora (PyG) <b>envió a entrega</b> (entregas de SAP) y <b>a facturación</b> (facturas), por artículo o por cliente, y lo que se entregó y <b>todavía no se facturó</b>.</p></div>'
                    . '<div class="ay-bloque"><h4>Cómo leerlo</h4>'
                    . ayPaso(1, 'Elegí el período', 'Se filtra por fecha de contabilización de las entregas y de las facturas.')
                    . ayPaso(2, 'Mirá lo pendiente', '"Entregado sin facturar" es lo de las entregas del período; "Pendiente de facturar hoy" son todas las entregas abiertas en SAP, de cualquier fecha. La tabla de pendientes muestra primero las más viejas.')
                    . ayPaso(3, 'Hacé clic en una fila', 'Ves cada entrega y factura del artículo o cliente, con su número y si la factura salió de una entrega.')
                    . '</div>' . ayAtajos()],
                ['Cálculos', '<div class="ay-bloque">'
                    . ayCalc('Enviado a entrega', 'Σ líneas de entregas del período, sin IVA, con el descuento del documento')
                    . ayCalc('Enviado a facturación', 'Σ líneas de facturas del período, sin IVA', 'No cuenta facturas canceladas ni marcadas "No libro".')
                    . ayCalc('Sin facturar', 'Cantidad abierta de la línea de entrega (la que todavía no pasó a una factura) × precio de la línea')
                    . ayCalc('Distribuidora', 'Según el filtro: Unidad de negocio o Área del documento = Distribuidora, o artículos que empiezan con 8 o 9', 'Arriba se ve cuántos documentos encuentra cada criterio.')
                    . '</div>'],
                ['¿No coincide con SAP?', ayFaq(1, 'Criterio de Distribuidora', 'Si un documento no aparece, probá otro criterio en "Distribuidora según": puede que no tenga cargada la unidad de negocio o el área.', true)
                    . ayFaq(2, 'Entregas cerradas sin factura', 'Una entrega cerrada a mano en SAP (sin factura) ya no cuenta como pendiente.') . ayFinal()],
            ]];
        case 'diagnostico_sap':
            return ['titulo' => 'Diagnóstico de conexión SAP', 'tabs' => [
                ['Cómo se lee', '<div class="ay-bloque"><h4>¿Para qué sirve?</h4><p>Prueba que la plataforma se conecta con SAP y muestra la configuración que usan los informes de costos: dimensiones activas, centros de costo, normas de reparto y cuántos asientos tienen cada dimensión cargada.</p>'
                    . '<p class="m0">Si un informe falla, generá primero este diagnóstico: el paso que da error indica qué parte de SAP no responde.</p></div>' . ayAtajos()],
                ['Glosario', ayGlosario(['dimension', 'centro', 'norma', 'contab', 'cache'])],
            ]];
    }
    return null;
}

/** HTML del panel de ayuda (oculto hasta que se toca "Ayuda"). */
function panelAyuda(string $codigo): string {
    $a = ayudaReporte($codigo);
    if (!$a) return '';
    $tabs = '';
    $cuerpos = '';
    foreach ($a['tabs'] as $i => [$titulo, $html]) {
        $tabs .= '<button type="button" class="' . ($i === 0 ? 'on' : '') . '" data-tab="' . $i . '">' . e($titulo) . '</button>';
        $cuerpos .= '<div class="ay-tab" data-tab="' . $i . '"' . ($i === 0 ? '' : ' hidden') . '>' . $html . '</div>';
    }
    return '<div class="ay-velo" id="ay-velo"></div>
<aside class="ay-panel" id="ay-panel" role="dialog" aria-label="Ayuda">
    <div class="det-cab"><div style="min-width:0"><div class="det-ruta">Ayuda</div><h2>' . e($a['titulo']) . '</h2><p>Qué muestra, cómo se calcula y cómo compararlo con SAP</p></div>
        <div class="acc"><button type="button" class="btn-r icono" id="ay-cerrar" aria-label="Cerrar"><i class="fas fa-times"></i></button></div></div>
    <div class="ay-tabs" role="tablist">' . $tabs . '</div>
    <div class="det-cuerpo">' . $cuerpos . '</div>
</aside>';
}
