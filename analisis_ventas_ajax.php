<?php
/* ==============================================================
   analisis_ventas_ajax.php — Análisis de ventas.

   Réplica del informe de SAP B1 (Ventas - Clientes › Informes de ventas ›
   Análisis de ventas), por cliente / artículo / empleado de ventas, y
   además por Unidad de negocio (dimensión 1) o Ciudad (dimensión 2).

     Ventas netas = facturas (OINV/INV1) − notas de crédito (ORIN/RIN1)
     Importe = INV1.LineTotal × (1 − descuento de cabecera), moneda local, sin IVA
     Beneficio bruto = INV1.GrssProfit; "No aplica" si SAP no tiene costo (vtaBeneficio)

   No se cuentan: documentos cancelados y de cancelación (CANCELED <> 'N')
   ni los marcados "No libro" (NL) en el libro de ventas: facturas que no
   conectaron con ARCA y se pasan a no libro para poder anularlas.
   Número de documento: el de la factura (letra + punto de venta + número),
   no el número interno de SAP (vtaExtras / vtaFormatoFolio).

   Pasos: vendedores · maestros · campos · fac_doc · fac_ext · fac_lin ·
          nc_doc · nc_ext · nc_lin · comp_fac · comp_nc · analisis
   (cada paso trae una consulta y la deja en caché; "analisis" arma el informe).
   detalle: clic en una fila → sus documentos o líneas.
   comparar: clic en un indicador comparado → qué explica la diferencia.
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = ajaxReporteInicio('ventas_analisis');

const VTA_AGRUPAR = ['clientes', 'articulos', 'vendedores', 'areas', 'unidades', 'ciudades'];
const VTA_SIN_AREA = '(sin area)';

$bloque  = (string)($_POST['bloque'] ?? '');
$agrupar = (string)($_POST['agrupar'] ?? 'clientes');
$docs    = (string)($_POST['docs'] ?? 'neto');
$vista   = (string)($_POST['vista'] ?? 'total');
$comp    = (string)($_POST['comp'] ?? '');
$clave   = (string)($_POST['clave'] ?? '');
$tabla   = (string)($_POST['tabla'] ?? '');
$kpi     = (string)($_POST['kpi'] ?? '');
$moneda  = (string)($_POST['moneda'] ?? 'ARS');
$clave2  = (string)($_POST['clave2'] ?? '');
if (!in_array($bloque, ['vendedores', 'maestros', 'campos', 'cambio', 'fac_doc', 'fac_ext', 'fac_lin', 'nc_doc', 'nc_ext', 'nc_lin', 'comp_fac', 'comp_nc', 'analisis', 'detalle', 'comparar'], true)
    || !in_array($agrupar, VTA_AGRUPAR, true) || !in_array($moneda, ['ARS', 'USD'], true)
    || !in_array($docs, ['neto', 'facturas'], true) || !in_array($vista, ['total', 'mensual'], true) || !in_array($comp, ['', 'anterior', 'anio'], true)
    || ($bloque === 'comparar' && !in_array($kpi, ['neto', 'facturado', 'nc', 'beneficio', 'clientes'], true))
    || ($bloque === 'detalle' && (!preg_match('/^[\p{L}\p{N}_.\-() ]{1,50}$/u', $clave) || !preg_match('/^[a-z]{0,4}$/', $clave2)))) {
    responderJson(['ok' => false, 'error' => 'Parámetros inválidos.'], 422);
}
try {
    [$desde, $hasta] = validarRango($_POST['desde'] ?? '', $_POST['hasta'] ?? '');
} catch (InvalidArgumentException $ex) {
    responderJson(['ok' => false, 'error' => $ex->getMessage()], 422);
}
$forzar = ($_POST['forzar'] ?? '0') === '1';
// Los pasos de datos no dependen de cómo se agrupa: misma clave de caché para todos.
$final = in_array($bloque, ['analisis', 'detalle', 'comparar'], true);
$params = $final
    ? ['desde' => $desde, 'hasta' => $hasta, 'agrupar' => $agrupar, 'docs' => $docs, 'vista' => $vista, 'comp' => $comp, 'moneda' => $moneda, 'bloque' => $bloque]
    : ['desde' => $desde, 'hasta' => $hasta, 'docs' => $docs, 'comp' => $comp, 'bloque' => $bloque] + ($bloque === 'cambio' ? ['moneda' => $moneda] : []);
if ($bloque === 'detalle') { $params['clave'] = $clave; $params['clave2'] = $clave2; $params['tabla'] = $tabla; }
if ($bloque === 'comparar') $params['kpi'] = $kpi;

// El documento de SAP se consulta siempre en el momento (no se guarda en caché).
$verDocumento = $bloque === 'detalle' && in_array($tabla, ['documentos', 'excluidos', 'det_docs'], true);
reporteEjecutar('ventas_analisis', $params, $usuario, $forzar, $final && !$verDocumento ? null : 0, function (array $p) {
    $res = ['kpis' => [], 'avisos' => [], 'graficos' => [], 'tablas' => []];
    $nf = fn($n) => number_format($n, 0, ',', '.');

    switch ($p['bloque']) {
        case 'vendedores':
            $res['avisos'][] = ['tipo' => 'info', 'texto' => (count(sapVendedores()) - 1) . ' empleados de ventas'];
            return $res;
        case 'maestros':
            $res['avisos'][] = ['tipo' => 'info', 'texto' => count(sapCentrosCosto()) . ' centros de costo · ' . count(sapNormasReparto()) . ' normas'];
            return $res;
        case 'cambio':
            if ($p['moneda'] === 'USD') {
                $tc = tcMensual($p['desde'], $p['hasta']);
                if ($rc = rangoComparacion($p['desde'], $p['hasta'], $p['comp'])) $tc += tcMensual($rc['desde'], $rc['hasta']);
                $res['avisos'][] = ['tipo' => 'info', 'texto' => 'Dólar: ' . implode(' · ', array_map(fn($ym, $t) => $ym . ' ' . ($t['tc'] ? number_format($t['tc'], 2, ',', '.') : 'sin dato'), array_keys($tc), $tc))];
            }
            return $res;
        case 'campos':
            $c = vtaCampos();
            $res['avisos'][] = ['tipo' => 'info', 'texto' => 'Nº de factura: ' . ($c['folio'] ? $c['folio_txt'] : 'número interno') . ' · No libro: ' . ($c['nolibro']['campo'] ?? 'no encontrado')];
            return $res;
        case 'fac_doc':
            $res['avisos'][] = ['tipo' => 'info', 'texto' => $nf(count(vtaDocumentos('fac', $p['desde'], $p['hasta']))) . ' facturas'];
            return $res;
        case 'fac_ext':
            vtaExtras('fac', $p['desde'], $p['hasta']);
            return $res;
        case 'fac_lin':
            vtaLineas('fac', $p['desde'], $p['hasta']);
            return $res;
        case 'nc_doc':
            if ($p['docs'] === 'neto') {
                $res['avisos'][] = ['tipo' => 'info', 'texto' => $nf(count(vtaDocumentos('nc', $p['desde'], $p['hasta']))) . ' notas de crédito'];
            }
            return $res;
        case 'nc_ext':
            if ($p['docs'] === 'neto') vtaExtras('nc', $p['desde'], $p['hasta']);
            return $res;
        case 'nc_lin':
            if ($p['docs'] === 'neto') vtaLineas('nc', $p['desde'], $p['hasta']);
            return $res;
        case 'comp_fac':
        case 'comp_nc':
            $t = $p['bloque'] === 'comp_fac' ? 'fac' : 'nc';
            if (($rc = rangoComparacion($p['desde'], $p['hasta'], $p['comp'])) && ($t === 'fac' || $p['docs'] === 'neto')) {
                vtaDocumentos($t, $rc['desde'], $rc['hasta']);
                vtaExtras($t, $rc['desde'], $rc['hasta']);
                vtaLineas($t, $rc['desde'], $rc['hasta']);
            }
            return $res;
        case 'detalle':
            if (in_array($p['tabla'], ['documentos', 'excluidos', 'det_docs'], true)) return vtaDocumentoSap($p);
            return vtaSimbolo(vtaPanelDetalle($p), $p);
        case 'comparar':
            return vtaSimbolo(vtaCompPanel($p), $p);
    }

    // ---- Paso final: usa lo que dejaron los pasos anteriores (no vuelve a SAP) ----
    $GLOBALS['rpt_forzar'] = false;
    $neto = $p['docs'] === 'neto';
    $ag = $p['agrupar'];
    $porDim = vtaDimAgrupar($ag);   // '1' / '2' / null
    try {
        $vendedores = sapVendedores();
    } catch (Throwable $ex) {
        $vendedores = ['-1' => '- Ningún empleado de ventas -'];
    }
    $normas = $porDim ? ccNormasDim($porDim, $p['desde'], $p['hasta']) : [];
    $nombresCentros = $porDim ? ccNombresCentros($porDim) : [];
    $SIN = $porDim === '1' ? '(sin unidad)' : '(sin ciudad)';
    $tipos = $neto ? ['fac' => 1, 'nc' => -1] : ['fac' => 1];
    $SERV = '(servicio)';
    $ym = fn($f): string => preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', (string)$f, $m) ? "$m[1]-$m[2]-$m[3]" : '';
    $campos = vtaCampos(false);
    if ($p['moneda'] === 'USD') $GLOBALS['fmt_simbolo'] = 'US$';

    // Arma todo lo de un rango (el del informe o el comparado) con lo que dejaron los pasos.
    $armar = function (string $d0, string $h0) use ($tipos, $ag, $porDim, $normas, $nombresCentros, $SIN, $vendedores, $ym, $SERV, $p): array {
        $cv = vtaConversor($p['moneda'], $d0, $h0);
        $nombreCliente = [];
        $cantDocs = ['fac' => [], 'nc' => []];   // [grupo => n] (clientes / vendedores)
        $docsGrupo = ['fac' => [], 'nc' => []];  // [grupo => [docentry => true]] (unidades / ciudades)
        $clientesVend = [];
        $clientesFac = [];
        $filasDocs = [];
        $excluidos = [];
        $nDocs = ['fac' => 0, 'nc' => 0];
        $nd = ['n' => 0, 'importe' => 0.0];      // notas de débito (facturas con subtipo DN)
        $errorExt = null;
        $esND = [];
        $noLibro = [];
        $areaDoc = ['fac' => [], 'nc' => []];   // [docentry => [código, nombre]] del área de facturación
        foreach ($tipos as $t => $signo) {
            $ext = vtaExtras($t, $d0, $h0);
            if (isset($ext['_error'])) $errorExt = $ext['_error'];
            $noLibro[$t] = vtaNoLibro($t, $d0, $h0);
            foreach (vtaDocumentos($t, $d0, $h0) as $d) {
                $de = (string)($d['docentry'] ?? '');
                $cli = (string)($d['cliente'] ?? '');
                $ven = (string)($d['vendedor'] ?? '-1');
                $folio = $ext[$de]['folio'] ?? '';
                $subtipo = strtoupper(trim((string)($d['subtipo'] ?? '')));
                $tipoDoc = $t === 'fac' ? ($subtipo === 'DN' ? 'ND' : 'F') : 'NC';
                $areaDoc[$t][$de] = ($ext[$de]['area'] ?? '') !== '' ? [$ext[$de]['area'], $ext[$de]['area_nombre']] : [VTA_SIN_AREA, 'Sin área de facturación'];
                $fila = [
                    'docentry' => $de, 'objt' => $t, 'area' => $ext[$de]['area_nombre'] ?? '',
                    'tipo' => $tipoDoc, 'numero' => $folio !== '' ? $folio : (string)($d['numero'] ?? ''), 'interno' => (string)($d['numero'] ?? ''), 'fecha' => $ym($d['fecha'] ?? ''),
                    'cliente' => $cli, 'nombre' => (string)($d['nombre'] ?? ''), 'vendedor' => $vendedores[$ven] ?? $ven,
                    'clase' => ($d['clase'] ?? '') === 'dDocument_Service' || ($d['clase'] ?? '') === 'S' ? 'S' : 'I',
                    'iva' => round($signo * (float)($d['iva'] ?? 0) * $cv($d['fecha'] ?? ''), 2), 'total' => round($signo * (float)($d['total'] ?? 0) * $cv($d['fecha'] ?? ''), 2),
                ];
                if (isset($noLibro[$t][$de])) { $excluidos[] = $fila; continue; }
                if ($tipoDoc === 'ND') $esND[$de] = true;
                $nombreCliente[$cli] = (string)($d['nombre'] ?? '');
                $nDocs[$t]++;
                if ($ag === 'clientes' || $ag === 'vendedores' || $ag === 'areas') {
                    $k = $ag === 'clientes' ? $cli : ($ag === 'areas' ? $areaDoc[$t][$de][0] : $ven);
                    $cantDocs[$t][$k] = ($cantDocs[$t][$k] ?? 0) + 1;
                }
                $clientesVend[$ven][$cli] = true;
                if ($t === 'fac') $clientesFac[$cli] = true;
                $filasDocs[] = $fila;
            }
        }

        // ---- Líneas: importes por grupo, por mes y por día ----
        $grupos = [];
        $porMes = [];
        $porDia = [];
        $tot = ['fac' => 0.0, 'nc' => 0.0, 'ben' => 0.0, 'base' => 0.0, 'serv' => 0.0, 'sincosto' => 0.0];
        foreach ($tipos as $t => $signo) {
            foreach (vtaLineas($t, $d0, $h0) as $l) {
                $de = (string)($l['docentry'] ?? '');
                if (isset($noLibro[$t][$de])) continue;
                $factor = (1 - (float)($l['descuento'] ?? 0) / 100) * $cv($l['fecha'] ?? '');
                $impLinea = (float)($l['importe'] ?? 0) * $factor;
                $art = trim((string)($l['articulo'] ?? ''));
                $esArt = $art !== '';
                $benLinea = vtaBeneficio($l, $factor, $esArt);
                $fecha = $ym($l['fecha'] ?? '');
                $cli = (string)($l['cliente'] ?? '');
                $ven = (string)($l['vendedor'] ?? '-1');
                if ($t === 'fac' && isset($esND[$de])) { $nd['importe'] += $impLinea; }
                // Partes de la línea: una sola, salvo por unidad / ciudad con una norma que reparte.
                $partes = $porDim ? vtaPartes($l, $porDim, $normas) : [[null, 1.0, '']];
                foreach ($partes as [$centro, $frac]) {
                    $imp = $impLinea * $frac;
                    switch ($ag) {
                        case 'clientes':   $clave = $cli; $nombre = $nombreCliente[$cli] ?? ''; break;
                        case 'vendedores': $clave = $ven; $nombre = $vendedores[$ven] ?? ''; break;
                        case 'areas':      [$clave, $nombre] = $areaDoc[$t][$de] ?? [VTA_SIN_AREA, 'Sin área de facturación']; break;
                        case 'articulos':  $clave = $esArt ? $art : $SERV; $nombre = $esArt ? (string)($l['descripcion'] ?? '') : 'Documentos de servicio (sin artículo)'; break;
                        default:           $clave = $centro !== '' ? $centro : $SIN; $nombre = $centro !== '' ? ($nombresCentros[$centro] ?? '') : 'Líneas sin centro de costo';
                    }
                    if (!isset($grupos[$clave])) {
                        $grupos[$clave] = ['codigo' => $clave, 'nombre' => $nombre, 'fac' => 0.0, 'nc' => 0.0, 'ben' => 0.0, 'base' => 0.0, 'cantidad' => 0.0, 'lineas' => 0, 'meses' => []];
                    } elseif ($grupos[$clave]['nombre'] === '' && $nombre !== '') {
                        $grupos[$clave]['nombre'] = $nombre;
                    }
                    $g = &$grupos[$clave];
                    $g[$t] += $imp;
                    $tot[$t] += $imp;
                    if ($esArt) $g['cantidad'] += $signo * (float)($l['cantidad'] ?? 0) * $frac;
                    else $tot['serv'] += $signo * $imp;
                    if ($benLinea !== null) {
                        $g['ben'] += $signo * $benLinea * $frac;
                        $g['base'] += $signo * $imp;
                        $tot['ben'] += $signo * $benLinea * $frac;
                        $tot['base'] += $signo * $imp;
                    } else {
                        $tot['sincosto'] += $signo * $imp;
                    }
                    if ($frac >= 0.999 || $centro === $partes[0][0]) $g['lineas'] += (int)($l['lineas'] ?? 0);
                    if ($porDim) $docsGrupo[$t][$clave][$de] = true;
                    $mes = substr($fecha, 0, 7);
                    $g['meses'][$mes] = ($g['meses'][$mes] ?? 0) + $signo * $imp;
                    $porMes[$mes] = ($porMes[$mes] ?? 0) + $signo * $imp;
                    $porDia[$fecha] = ($porDia[$fecha] ?? 0) + $signo * $imp;
                    unset($g);
                }
            }
        }
        if ($porDim) {
            foreach (['fac', 'nc'] as $t) foreach ($docsGrupo[$t] as $k => $ds) $cantDocs[$t][$k] = count($ds);
        }
        return compact('nombreCliente', 'cantDocs', 'clientesVend', 'clientesFac', 'filasDocs', 'excluidos', 'nDocs', 'nd', 'grupos', 'porMes', 'porDia', 'tot', 'errorExt');
    };
    extract($armar($p['desde'], $p['hasta']));
    $rc = rangoComparacion($p['desde'], $p['hasta'], $p['comp']);
    $ant = $rc ? $armar($rc['desde'], $rc['hasta']) : null;
    if ($ant) {
        foreach ($ant['grupos'] as &$g) $g['neto'] = $g['fac'] - $g['nc'];
        unset($g);
    }

    $totNeto = $tot['fac'] - $tot['nc'];
    $titGrupo = ['clientes' => 'Clientes', 'articulos' => 'Artículos', 'vendedores' => 'Empleados de ventas', 'areas' => 'Áreas de facturación', 'unidades' => 'Unidades de negocio', 'ciudades' => 'Ciudades'][$ag];

    // ---- KPIs (sin el de notas de crédito: ya están restadas en Ventas netas) ----
    if ($rc) compResultado($res, $rc);
    $at = $ant['tot'] ?? null;
    $res['kpis'][] = ['titulo' => $neto ? 'Ventas netas' : 'Ventas', 'valor' => $totNeto, 'formato' => 'moneda',
        'detalle' => ($p['moneda'] === 'USD' ? 'en US$ · ' : '') . 'sin IVA · ' . ($neto ? 'notas de crédito ya restadas' . ($tot['nc'] > 0.005 ? ' (' . fmtCorto($tot['nc']) . ')' : '') : 'solo facturas'),
        'comparado' => $at ? $at['fac'] - $at['nc'] : null, 'comp_id' => 'neto',
        'ayuda' => 'Importe de las facturas de clientes menos las notas de crédito (ya restadas), sin IVA y con el descuento del documento. No cuenta documentos cancelados ni los marcados "No libro".',
        'formula' => 'Ventas netas = Σ líneas de facturas − Σ líneas de NC'];
    $nND = count(array_filter($filasDocs, fn($f) => $f['tipo'] === 'ND'));
    $res['kpis'][] = ['titulo' => 'Facturado', 'valor' => $tot['fac'], 'formato' => 'moneda',
        'detalle' => $nf($nDocs['fac']) . ' facturas' . ($nND ? ' · incluye ' . $nND . ' nota' . ($nND === 1 ? '' : 's') . ' de débito' : ''),
        'comparado' => $at['fac'] ?? null, 'comp_id' => 'facturado',
        'ayuda' => 'Importe de las facturas de clientes del período, sin IVA, antes de restar las notas de crédito. Incluye las notas de débito (en SAP son facturas).'];
    if (abs($tot['base']) > 0.005) {
        $res['kpis'][] = ['titulo' => 'Beneficio bruto', 'valor' => $tot['ben'], 'formato' => 'moneda', 'signo' => true, 'comparado' => $at['ben'] ?? null, 'comp_id' => 'beneficio',
            'ayuda' => 'Venta menos costo de los artículos vendidos, como lo calcula SAP en cada línea. Las ventas sin costo cargado en SAP (servicios o artículos sin costo) no entran.', 'formula' => 'Margen = Beneficio bruto ÷ ventas con costo',
            'detalle' => 'margen ' . number_format($tot['ben'] * 100 / $tot['base'], 1, ',', '.') . ' % · ventas con costo'];
    } elseif (abs($tot['fac']) > 0.005) {
        $res['kpis'][] = ['titulo' => 'Beneficio bruto', 'valor' => null, 'formato' => 'moneda', 'vacio' => VTA_SIN_COSTO, 'detalle' => 'sin costo cargado en SAP',
            'ayuda' => 'SAP calcula el beneficio bruto como venta menos costo del artículo. Estas ventas no tienen costo cargado en SAP (servicios o artículos sin costo), así que no hay beneficio para mostrar.'];
    }
    $res['kpis'][] = ['titulo' => 'Clientes facturados', 'valor' => count($clientesFac), 'formato' => 'numero', 'detalle' => 'con al menos una factura',
        'comparado' => $ant ? count($ant['clientesFac']) : null, 'comp_id' => 'clientes',
        'ayuda' => 'Clientes distintos con al menos una factura en el período.'];

    // ---- Avisos ----
    if ($p['moneda'] === 'USD') {
        $res['simbolo'] = 'US$';
        $tcs = tcMensual($p['desde'], $p['hasta']) + ($rc ? tcMensual($rc['desde'], $rc['hasta']) : []);
        ksort($tcs);
        $res['avisos'][] = ['tipo' => 'info', 'texto' => 'Importes en dólares: cada mes dividido por el dólar BNA billete venta de su cierre ('
            . implode(' · ', array_map(fn($ym, $t) => etiquetaRango($ym . '-01', date('Y-m-t', strtotime($ym . '-01'))) . ': $ ' . number_format($t['tc'], 2, ',', '.'), array_keys($tcs), $tcs)) . ')',
            'explicacion' => 'Criterio de Administración: el tipo de cambio del último día hábil del mes (Banco Nación, billete, venta), el mismo para todo el mes. Lo carga en SAP un add-on; en el mes en curso se usa el último valor cargado.'];
    }
    if ($excluidos) {
        $res['avisos'][] = ['tipo' => 'info', 'texto' => count($excluidos) . ' documento' . (count($excluidos) === 1 ? '' : 's') . ' marcado' . (count($excluidos) === 1 ? '' : 's') . ' "No libro" no se cuenta' . (count($excluidos) === 1 ? '' : 'n')
            . ' (' . fmtCorto(abs(array_sum(array_column($excluidos, 'total')))) . ' con IVA)',
            'explicacion' => 'Son facturas que no conectaron con ARCA y se pasaron a "No libro" para poder anularlas: el documento existe en SAP pero no impacta en el libro de ventas. Están al final, en "Documentos no contados".'];
    }
    if (!$campos['nolibro']) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No se encontró en SAP el campo que marca los documentos "No libro": si hay alguno en el período, se está contando.',
            'explicacion' => 'Se busca el valor "NL" en los campos de usuario de la factura y en su Indicador.'
                . (!empty($campos['indicadores']) ? ' Valores del Indicador en las facturas del último año: ' . implode(' · ', $campos['indicadores']) . '.' : '')
                . ' Para saber dónde está la marca: en SAP abrí una factura NL, activá Ver › Información del sistema y pasá el mouse sobre el campo que dice NL; abajo aparece la tabla y el campo. Se fija en VTA_NO_LIBRO_MANUAL (funciones.php).'];
    }
    if (!$campos['folio']) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No se encontraron en SAP los campos del número de factura: se muestra el número interno.',
            'explicacion' => implode(' · ', $campos['errores']) . '. Se puede fijar a mano en VTA_FOLIO_MANUAL (funciones.php).'];
    }
    if ($errorExt) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No se pudo leer el número de factura o la marca "No libro" de algunos documentos.', 'explicacion' => $errorExt];
    }
    if (!$grupos) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No hay facturas' . ($neto ? ' ni notas de crédito' : '') . ' de clientes en este período.'];
        return $res;
    }
    if ($ag === 'articulos' && abs($tot['serv']) > 0.005 && $totNeto != 0.0) {
        $res['avisos'][] = ['tipo' => 'info', 'texto' => number_format($tot['serv'] * 100 / $totNeto, 1, ',', '.') . ' % de las ventas son documentos de servicio (sin artículo), en una sola fila'];
    }
    if (abs($tot['sincosto']) > 0.005 && $totNeto != 0.0) {
        $res['avisos'][] = ['tipo' => 'info', 'texto' => number_format($tot['sincosto'] * 100 / $totNeto, 1, ',', '.') . ' % de las ventas no tiene costo cargado en SAP (servicios o artículos sin costo): ahí el beneficio bruto y el margen dicen "' . VTA_SIN_COSTO . '"',
            'explicacion' => 'SAP calcula el beneficio bruto restando el costo del artículo vendido. Si la venta es de un servicio o de un artículo sin costo, no hay nada que restar y SAP lo deja en 0. Para no mostrar un 0 que parece calculado, la plataforma lo deja fuera del beneficio y del margen.'];
    }
    if ($porDim && isset($grupos[$SIN])) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => fmtCorto($grupos[$SIN]['fac'] - $grupos[$SIN]['nc']) . ' de ventas en líneas sin ' . ($porDim === '1' ? 'unidad de negocio' : 'ciudad') . ' cargada'];
    }

    // ---- Gráfico de evolución: por semana (por defecto), día, mes, trimestre o año ----
    $meses = [];
    for ($m = new DateTime(substr($p['desde'], 0, 7) . '-01'); $m->format('Y-m') <= substr($p['hasta'], 0, 7); $m->modify('+1 month')) {
        $meses[] = $m->format('Y-m');
    }
    $nomMes = fn($ym) => ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'][(int)substr($ym, 5, 2) - 1] . ' ' . substr($ym, 2, 2);
    $res['graficos'][] = vtaGraficoEvolucion($porDia, $p['desde'], $p['hasta'], ($neto ? 'Ventas netas' : 'Ventas'));

    foreach ($grupos as &$g) $g['neto'] = $g['fac'] - $g['nc'];
    unset($g);
    uasort($grupos, fn($a, $b) => $b['neto'] <=> $a['neto']);

    // ---- En resumen ----
    $nomG = [];
    $sinCod = fn($k) => $k === $SERV || $k === $SIN || $ag === 'areas';
    foreach ($grupos as $k => $g) $nomG[$k] = ($sinCod($k) ? '' : $k . ' · ') . ($g['nombre'] !== '' ? $g['nombre'] : $k);
    foreach ($ant['grupos'] ?? [] as $k => $g) $nomG[$k] = $nomG[$k] ?? (($sinCod($k) ? '' : $k . ' · ') . $g['nombre']);
    $palabra = ['clientes' => ['cliente', 'clientes'], 'articulos' => ['artículo', 'artículos'], 'vendedores' => ['vendedor', 'vendedores'], 'areas' => ['área de facturación', 'áreas de facturación'],
        'unidades' => ['unidad de negocio', 'unidades de negocio'], 'ciudades' => ['ciudad', 'ciudades']][$ag];
    $items = [fraseTotal('Las', $neto ? 'ventas netas' : 'ventas', $totNeto, $at ? $at['fac'] - $at['nc'] : null,
        array_map(fn($g) => $g['neto'], $grupos), $ant ? array_map(fn($g) => $g['neto'], $ant['grupos']) : null, $nomG, false, $rc, 'neto')];
    if (count($grupos) > 3 && $totNeto > 0.005) {
        $top3 = array_sum(array_map(fn($g) => $g['neto'], array_slice($grupos, 0, 3)));
        $pc = $top3 * 100 / $totNeto;
        $fem = $porDim || $ag === 'areas';
        $items[] = ['tipo' => $pc >= 60 && !$porDim ? 'alerta' : 'info', 'texto' => ($fem ? 'Las' : 'Los') . ' 3 principales ' . $palabra[1] . ' concentran el **' . fmtPct($pc) . '** de las ventas'
            . ($pc >= 60 && !$porDim ? ': hay mucha dependencia de pocos ' . $palabra[1] . '.' : '.') . ($fem ? ' La primera es **' : ' El primero es **') . $nomG[array_key_first($grupos)] . '** (' . fmtCorto(reset($grupos)['neto']) . ').'];
    }
    if ($neto && $tot['nc'] > 0.005 && $tot['fac'] > 0.005) {
        $pnc = $tot['nc'] * 100 / $tot['fac'];
        $items[] = ['tipo' => $pnc >= 5 ? 'alerta' : 'info', 'texto' => 'Las **notas de crédito** (ya restadas) fueron **' . fmtCorto($tot['nc']) . '**, el ' . fmtPct($pnc) . ' de lo facturado'
            . ($pnc >= 5 ? '. Es un porcentaje alto: conviene revisar los motivos.' : '.')];
    }
    if (abs($tot['base']) > 0.005) {
        $m = $tot['ben'] * 100 / $tot['base'];
        $mAnt = $at && abs($at['base']) > 0.005 ? $at['ben'] * 100 / $at['base'] : null;
        $items[] = ['tipo' => $mAnt === null ? ($m < 5 ? 'alerta' : 'info') : ($m >= $mAnt ? 'bien' : 'mal'),
            'texto' => 'El **margen bruto** de las ventas con costo cargado fue **' . fmtPct($m) . '**' . ($mAnt !== null ? ' (en ' . $rc['etiqueta'] . ': ' . fmtPct($mAnt) . ')' : '') . '.' . ($rc ? ' {{kpi:beneficio|Ver qué cambió}}' : '')];
    }
    if ($ant) {
        $nuevos = count(array_diff_key($clientesFac, $ant['clientesFac']));
        $perdidos = count(array_diff_key($ant['clientesFac'], $clientesFac));
        if ($nuevos || $perdidos) {
            $items[] = ['tipo' => $perdidos > $nuevos ? 'mal' : 'bien', 'texto' => 'Respecto de ' . $rc['etiqueta'] . ': **' . $nuevos . ' cliente' . ($nuevos === 1 ? ' nuevo' : 's nuevos') . '** y **'
                . $perdidos . ($perdidos === 1 ? ' que dejó' : ' que dejaron') . ' de comprar**. {{kpi:clientes|Ver cuáles}}'];
        }
    }
    $res['resumen'] = resumenBloque($items, $rc, $p['desde'], $p['hasta']);

    $top = array_slice($grupos, 0, 10, true);
    $res['graficos'][] = ['id' => 'top', 'titulo' => ($porDim ? 'Ventas por ' : 'Principales ') . mb_strtolower($porDim ? $palabra[0] : $titGrupo), 'subtitulo' => count($grupos) > 10 ? '10 de ' . $nf(count($grupos)) : '',
        'tipo' => 'horizontalBar', 'formato' => 'moneda', 'ancho' => 6,
        'labels' => array_map(fn($g) => mb_strimwidth($g['nombre'] !== '' ? $g['nombre'] : $g['codigo'], 0, 30, '…'), array_values($top)),
        'series' => [['nombre' => 'Ventas', 'datos' => array_map(fn($g) => round($g['neto'], 2), array_values($top)), 'color' => '#0e7490']]];

    // ---- Tabla principal ----
    $filas = [];
    foreach ($grupos as $g) {
        $f = ['codigo' => $g['codigo'], 'nombre' => $g['nombre']];
        if ($ag === 'vendedores') $f['clientes'] = count($clientesVend[$g['codigo']] ?? []);
        if ($ag === 'articulos') {
            $f['cantidad'] = $g['codigo'] === $SERV ? null : round($g['cantidad'], 2);
            $f['lineas'] = $g['lineas'];
        } else {
            $f['facturas'] = $cantDocs['fac'][$g['codigo']] ?? 0;
            if ($neto) $f['notas'] = $cantDocs['nc'][$g['codigo']] ?? 0;
        }
        $f['facturado'] = round($g['fac'], 2);
        if ($neto) $f['nc'] = round($g['nc'], 2);
        $f['neto'] = round($g['neto'], 2);
        $f['beneficio'] = abs($g['base']) > 0.005 ? round($g['ben'], 2) : null;
        $f['margen'] = abs($g['base']) > 0.005 ? round($g['ben'] * 100 / $g['base'], 1) : null;
        $f['participacion'] = $totNeto != 0.0 ? round($g['neto'] * 100 / $totNeto, 1) : null;
        if ($ant) {
            $va = (float)($ant['grupos'][$g['codigo']]['neto'] ?? 0);
            $f['anterior'] = round($va, 2);
            $f['var'] = pctVar($g['neto'], $va);
        }
        $filas[] = $f;
    }
    $cols = [
        $ag === 'areas' ? null : ['clave' => 'codigo', 'titulo' => 'Código', 'tipo' => 'codigo'],
        ['clave' => 'nombre', 'titulo' => ['clientes' => 'Cliente', 'articulos' => 'Descripción', 'vendedores' => 'Empleado de ventas', 'areas' => 'Área de facturación', 'unidades' => 'Unidad de negocio', 'ciudades' => 'Ciudad'][$ag]],
    ];
    if ($ag === 'vendedores') $cols[] = ['clave' => 'clientes', 'titulo' => 'Clientes', 'tipo' => 'numero'];
    if ($ag === 'articulos') {
        $cols[] = ['clave' => 'cantidad', 'titulo' => 'Cantidad', 'tipo' => 'numero', 'ayuda' => 'Cantidad neta vendida (facturas − notas de crédito), en la unidad de venta'];
        $cols[] = ['clave' => 'lineas', 'titulo' => 'Líneas', 'tipo' => 'numero', 'total' => true];
    } else {
        $cols[] = ['clave' => 'facturas', 'titulo' => 'Facturas', 'tipo' => 'numero', 'total' => !$porDim, 'ayuda' => $porDim ? 'Facturas con al menos una línea de este centro (una factura puede tener varios)' : null];
        if ($neto) $cols[] = ['clave' => 'notas', 'titulo' => 'N. crédito', 'tipo' => 'numero', 'total' => !$porDim];
    }
    $cols[] = ['clave' => 'facturado', 'titulo' => 'Facturado', 'tipo' => 'moneda', 'total' => true];
    if ($neto) $cols[] = ['clave' => 'nc', 'titulo' => 'Notas de crédito', 'tipo' => 'moneda', 'total' => true, 'ayuda' => 'Ya restadas en Ventas netas'];
    $cols[] = ['clave' => 'neto', 'titulo' => $neto ? 'Ventas netas' : 'Ventas', 'tipo' => 'moneda', 'total' => true, 'destacar' => true];
    if ($ant) {
        $cols[] = ['clave' => 'anterior', 'titulo' => ($neto ? 'Netas ' : 'Ventas ') . $rc['etiqueta'], 'tipo' => 'moneda', 'total' => true, 'ayuda' => 'Ventas del período comparado'];
        $cols[] = ['clave' => 'var', 'titulo' => 'Var.', 'tipo' => 'variacion', 'ayuda' => 'Variación contra ' . $rc['etiqueta']];
    }
    $cols[] = ['clave' => 'beneficio', 'titulo' => 'Beneficio bruto', 'tipo' => 'moneda', 'total' => true, 'vacio' => VTA_SIN_COSTO, 'ayuda' => 'Importe − costo (GrssProfit de SAP). "No aplica": sin costo cargado en SAP'];
    $cols[] = ['clave' => 'margen', 'titulo' => 'Margen', 'tipo' => 'porcentaje', 'estilo' => 'margen', 'vacio' => VTA_SIN_COSTO, 'ayuda' => 'Beneficio bruto / ventas con costo'];
    $cols[] = ['clave' => 'participacion', 'titulo' => '% del total', 'tipo' => 'porcentaje', 'estilo' => 'barra'];
    $cols = array_values(array_map(fn($c) => array_filter($c, fn($v) => $v !== null), array_filter($cols)));

    $tituloDet = ['clientes' => 'Ver los documentos del cliente', 'articulos' => 'Ver las líneas del artículo', 'vendedores' => 'Ver los documentos del vendedor', 'areas' => 'Ver los documentos del área',
        'unidades' => 'Ver los documentos de la unidad de negocio', 'ciudades' => 'Ver los documentos de la ciudad'][$ag];
    $tablaResumen = ['id' => 'resumen', 'titulo' => $titGrupo, 'filas' => $filas, 'columnas' => $cols, 'detalle' => ['clave' => 'codigo', 'titulo' => $tituloDet]];
    if ($porDim) {
        $tablaResumen['subtitulo'] = 'dimensión ' . $porDim . ' de SAP · las líneas con una norma que reparte se dividen con sus porcentajes';
    }

    if ($p['vista'] === 'mensual') {
        $filasMes = [];
        foreach ($grupos as $g) {
            $f = ['codigo' => $g['codigo'], 'nombre' => $g['nombre']];
            foreach ($meses as $m) $f['m' . str_replace('-', '', $m)] = round($g['meses'][$m] ?? 0, 2);
            $f['total'] = round($g['neto'], 2);
            $filasMes[] = $f;
        }
        $colsMes = $ag === 'areas' ? [$cols[0]] : [['clave' => 'codigo', 'titulo' => 'Código', 'tipo' => 'codigo'], $cols[1]];
        foreach ($meses as $m) $colsMes[] = ['clave' => 'm' . str_replace('-', '', $m), 'titulo' => $nomMes($m), 'tipo' => 'moneda', 'total' => true];
        $colsMes[] = ['clave' => 'total', 'titulo' => 'Total', 'tipo' => 'moneda', 'total' => true, 'destacar' => true];
        $res['tablas'][] = ['id' => 'mensual', 'titulo' => $titGrupo . ' por mes', 'subtitulo' => ($neto ? 'ventas netas' : 'ventas') . ' sin IVA',
            'clase' => 'matriz', 'filas' => $filasMes, 'columnas' => $colsMes, 'detalle' => $tablaResumen['detalle']];
        $tablaResumen['colapsada'] = true;
    }
    $res['tablas'][] = $tablaResumen;

    // ---- Detalle de documentos ----
    $colsDocs = [
        ['clave' => 'tipo', 'titulo' => 'Tipo', 'tipo' => 'etiqueta', 'mapa' => ['F' => ['Factura', ''], 'ND' => ['Nota de débito', 'marca'], 'NC' => ['Nota de crédito', 'aviso']]],
        ['clave' => 'numero', 'titulo' => 'Número', 'tipo' => 'codigo', 'ayuda' => 'Número de factura: letra + punto de venta + número'],
        ['clave' => 'interno', 'titulo' => 'Nº interno', 'tipo' => 'codigo', 'ayuda' => 'Número de documento de SAP (DocNum), para buscarlo en SAP'],
        ['clave' => 'fecha', 'titulo' => 'Fecha', 'tipo' => 'fecha'],
        ['clave' => 'cliente', 'titulo' => 'Cliente', 'tipo' => 'codigo'],
        ['clave' => 'nombre', 'titulo' => 'Nombre'],
        ['clave' => 'area', 'titulo' => 'Área de facturación'],
        ['clave' => 'clase', 'titulo' => 'Clase', 'tipo' => 'etiqueta', 'mapa' => ['I' => ['Artículo', ''], 'S' => ['Servicio', 'marca']]],
        ['clave' => 'iva', 'titulo' => 'IVA', 'tipo' => 'moneda', 'total' => true],
        ['clave' => 'total', 'titulo' => 'Total documento', 'tipo' => 'moneda', 'total' => true, 'ayuda' => 'Total con impuestos. Las notas de crédito restan'],
    ];
    usort($filasDocs, fn($a, $b) => [$a['fecha'], $a['tipo'], $a['numero']] <=> [$b['fecha'], $b['tipo'], $b['numero']]);
    $verDoc = ['clave' => 'docentry', 'clave2' => 'objt', 'titulo' => 'Ver el documento en SAP'];
    $res['tablas'][] = ['id' => 'documentos', 'titulo' => 'Documentos', 'subtitulo' => 'clic en un documento para verlo completo en SAP', 'colapsada' => true, 'filas' => $filasDocs, 'columnas' => $colsDocs, 'detalle' => $verDoc];
    if ($excluidos) {
        $res['tablas'][] = ['id' => 'excluidos', 'titulo' => 'Documentos no contados ("No libro")', 'subtitulo' => 'no impactan en el libro de ventas', 'colapsada' => true,
            'filas' => $excluidos, 'columnas' => $colsDocs, 'detalle' => $verDoc];
    }
    return $res;
});

/**
 * Conversión de moneda: con 'ARS' devuelve siempre 1; con 'USD', 1 / el tipo
 * de cambio de cierre del mes de la fecha (tcMensual: BNA billete venta del
 * último día hábil, el que carga el add-on en SAP). Todos los importes de un
 * mes se dividen por el mismo valor, como lo informa Administración.
 */
function vtaConversor(string $moneda, string $desde, string $hasta): callable {
    if ($moneda !== 'USD') return fn($fecha) => 1.0;
    $tc = tcMensual($desde, $hasta);
    $faltan = array_keys(array_filter($tc, fn($t) => !$t['tc']));
    if ($faltan) throw new RuntimeException('No hay tipo de cambio del dólar en SAP para ' . implode(', ', $faltan) . '.');
    return function ($fecha) use ($tc) {
        $ym = preg_match('/^(\d{4})-?(\d{2})/', (string)$fecha, $m) ? "$m[1]-$m[2]" : '';
        return isset($tc[$ym]) ? 1 / $tc[$ym]['tc'] : 1.0;
    };
}

/** Marca el resultado de un panel con el símbolo de la moneda elegida. */
function vtaSimbolo(array $res, array $p): array {
    if ($p['moneda'] === 'USD') $res['simbolo'] = 'US$';
    return $res;
}

/** '1' (Unidad de negocio) / '2' (Ciudad) si se agrupa por una dimensión; si no, null. */
function vtaDimAgrupar(string $ag): ?string {
    return ['unidades' => '1', 'ciudades' => '2'][$ag] ?? null;
}

/**
 * Gráfico de evolución con varias vistas (el usuario la cambia arriba del
 * gráfico, sin volver a consultar): día, semana (por defecto), mes,
 * trimestre y año. Solo se ofrecen las que tienen sentido para el rango;
 * en rangos largos el defecto pasa a mes.
 */
function vtaGraficoEvolucion(array $porDia, string $desde, string $hasta, string $titulo): array {
    $d0 = new DateTimeImmutable($desde);
    $h0 = new DateTimeImmutable($hasta);
    $dias = (int)$d0->diff($h0)->days + 1;
    $mesCorto = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    $ddmm = fn(DateTimeImmutable $f) => $f->format('d/m');
    // [clave => [etiqueta, valor]] en orden, para cada agrupación.
    $armar = function (callable $claveDe, callable $etiquetaDe) use ($d0, $h0, $porDia): array {
        $res = [];
        for ($f = $d0; $f <= $h0; $f = $f->modify('+1 day')) {
            $k = $claveDe($f);
            if (!isset($res[$k])) $res[$k] = ['et' => $etiquetaDe($f), 'v' => 0.0, 'desde' => $f, 'hasta' => $f];
            $res[$k]['v'] += (float)($porDia[$f->format('Y-m-d')] ?? 0);
            $res[$k]['hasta'] = $f;
        }
        return $res;
    };
    $vistas = [];
    if ($dias <= 93) {
        $r = $armar(fn($f) => $f->format('Y-m-d'), fn($f) => $f->format('d/m'));
        $vistas['dia'] = ['Día', array_column($r, 'et'), array_column($r, 'v')];
    }
    if ($dias <= 400) {
        // Semanas de lunes a domingo, recortadas al rango.
        $r = $armar(fn($f) => $f->modify('monday this week')->format('Y-m-d'), fn($f) => '');
        $vistas['semana'] = ['Semana', array_map(fn($s) => $ddmm($s['desde']) . '–' . $ddmm($s['hasta']), array_values($r)), array_column($r, 'v')];
    }
    $r = $armar(fn($f) => $f->format('Y-m'), fn($f) => $mesCorto[(int)$f->format('n') - 1] . ' ' . $f->format('y'));
    $vistas['mes'] = ['Mes', array_column($r, 'et'), array_column($r, 'v')];
    if (count($r) >= 3) {
        $r = $armar(fn($f) => $f->format('Y') . '-' . (int)ceil($f->format('n') / 3), fn($f) => 'T' . (int)ceil($f->format('n') / 3) . ' ' . $f->format('y'));
        $vistas['trimestre'] = ['Trimestre', array_column($r, 'et'), array_column($r, 'v')];
    }
    if ((int)$h0->format('Y') > (int)$d0->format('Y')) {
        $r = $armar(fn($f) => $f->format('Y'), fn($f) => $f->format('Y'));
        $vistas['anio'] = ['Año', array_column($r, 'et'), array_column($r, 'v')];
    }
    // Por defecto: semana; si el rango supera ~3 meses, por mes.
    $defecto = isset($vistas['semana']) && $dias <= 93 ? 'semana' : 'mes';
    $lista = [];
    foreach ($vistas as $id => [$nombre, $labels, $valores]) {
        $lista[] = ['id' => $id, 'nombre' => $nombre, 'titulo' => "$titulo por " . mb_strtolower($nombre === 'Día' ? 'día' : $nombre),
            'labels' => $labels, 'series' => [['nombre' => 'Ventas', 'datos' => array_map(fn($v) => round($v, 2), $valores)]]];
    }
    $v = $vistas[$defecto];
    return ['id' => 'evolucion', 'titulo' => "$titulo por " . mb_strtolower($v[0] === 'Día' ? 'día' : $v[0]), 'tipo' => 'bar', 'formato' => 'moneda', 'ancho' => 6,
        'labels' => $v[1], 'series' => [['nombre' => 'Ventas', 'datos' => array_map(fn($x) => round($x, 2), $v[2]), 'color' => '#742472']],
        'vistas' => $lista, 'vista' => $defecto];
}

/** Panel de detalle: documentos (cliente / vendedor / unidad / ciudad) o líneas (artículo) del período. */
function vtaPanelDetalle(array $p): array {
    $GLOBALS['rpt_forzar'] = false;
    $neto = $p['docs'] === 'neto';
    $tipos = $neto ? ['fac' => 1, 'nc' => -1] : ['fac' => 1];
    try { $vendedores = sapVendedores(); } catch (Throwable $ex) { $vendedores = []; }
    $ag = $p['agrupar'];
    $ym = fn($f) => preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', (string)$f, $m) ? "$m[1]-$m[2]-$m[3]" : '';
    if ($p['moneda'] === 'USD') $GLOBALS['fmt_simbolo'] = 'US$';
    if (vtaDimAgrupar($ag) || $ag === 'areas') return vtaPanelDimension($p, $tipos, $vendedores, $ym);
    $cv = vtaConversor($p['moneda'], $p['desde'], $p['hasta']);

    $campo = ['clientes' => 'cliente', 'vendedores' => 'vendedor', 'articulos' => 'articulo'][$ag];
    if ($campo === 'articulo' && $p['clave'] === '(servicio)') $campo = 'servicio';

    $filas = [];
    $tot = ['fac' => 0.0, 'nc' => 0.0, 'ben' => 0.0, 'base' => 0.0];
    $docs = ['fac' => [], 'nc' => []];
    $porCliente = [];
    $nombre = '';
    foreach ($tipos as $t => $signo) {
        $ext = vtaExtras($t, $p['desde'], $p['hasta']);
        $subtipo = [];
        if ($t === 'fac') foreach (vtaDocumentos($t, $p['desde'], $p['hasta']) as $d) $subtipo[(string)$d['docentry']] = strtoupper(trim((string)($d['subtipo'] ?? '')));
        foreach (vtaDetalle($t, $campo, $p['clave'], $p['desde'], $p['hasta']) as $r) {
            $de = (string)($r['docentry'] ?? '');
            if (!empty($ext[$de]['nolibro'])) continue;
            $factor = (1 - (float)($r['descuento'] ?? 0) / 100) * $cv($r['fecha'] ?? '');
            $imp = (float)($r['importe'] ?? 0) * $factor;
            $servicio = $campo === 'servicio' || in_array($r['clase'] ?? '', ['S', 'dDocument_Service'], true);
            $ben = vtaBeneficio($r, $factor, !$servicio);
            $tot[$t] += $imp;
            if ($ben !== null) { $tot['ben'] += $signo * $ben; $tot['base'] += $signo * $imp; }
            $docs[$t][$de] = true;
            $cli = (string)($r['cliente'] ?? '');
            if ($campo === 'cliente') $nombre = (string)($r['nombre'] ?? '');
            if ($campo === 'articulo' && $nombre === '') $nombre = (string)($r['descripcion'] ?? '');
            $porCliente[$cli]['nombre'] = (string)($r['nombre'] ?? '');
            $porCliente[$cli]['neto'] = ($porCliente[$cli]['neto'] ?? 0) + $signo * $imp;
            $porCliente[$cli]['cantidad'] = ($porCliente[$cli]['cantidad'] ?? 0) + $signo * (float)($r['cantidad'] ?? 0);
            $folio = $ext[$de]['folio'] ?? '';
            $f = ['docentry' => $de, 'objt' => $t, 'tipo' => $t === 'fac' ? (($subtipo[$de] ?? '') === 'DN' ? 'ND' : 'F') : 'NC', 'numero' => $folio !== '' ? $folio : (string)($r['numero'] ?? ''), 'interno' => (string)($r['numero'] ?? ''), 'fecha' => $ym($r['fecha'] ?? ''),
                'cliente' => $cli, 'nombre' => (string)($r['nombre'] ?? ''), 'vendedor' => $vendedores[(string)($r['vendedor'] ?? '')] ?? (string)($r['vendedor'] ?? '')];
            if ($campo === 'articulo' || $campo === 'servicio') {
                $f['descripcion'] = (string)($r['descripcion'] ?? '');
                $f['cantidad'] = round($signo * (float)($r['cantidad'] ?? 0), 2);
                $f['precio'] = round((float)($r['precio'] ?? 0) * $cv($r['fecha'] ?? ''), 2);
            }
            $f['importe'] = round($signo * $imp, 2);
            $f['beneficio'] = $ben === null ? null : round($signo * $ben, 2);
            $f['margen'] = $ben !== null && abs($imp) > 0.005 ? round($ben * 100 / $imp, 1) : null;
            $filas[] = $f;
        }
    }
    usort($filas, fn($a, $b) => [$a['fecha'], $a['numero']] <=> [$b['fecha'], $b['numero']]);

    if ($campo === 'vendedor') $nombre = $vendedores[$p['clave']] ?? '';
    if ($campo === 'servicio') $nombre = 'Documentos de servicio (sin artículo)';
    $res = ['kpis' => [], 'tablas' => [], 'avisos' => []];
    $res['titulo'] = ($campo === 'servicio' ? '' : $p['clave'] . ($nombre !== '' ? ' · ' : '')) . $nombre;
    $res['subtitulo'] = ['cliente' => 'Cliente', 'vendedor' => 'Empleado de ventas', 'articulo' => 'Artículo', 'servicio' => 'Servicios'][$campo]
        . ' · ' . date('d/m/Y', strtotime($p['desde'])) . ' – ' . date('d/m/Y', strtotime($p['hasta'])) . ' · importes sin IVA';
    vtaKpisPanel($res, $tot, $docs, $neto);
    if (($campo === 'articulo' || $campo === 'servicio' || $campo === 'vendedor') && count($porCliente) > 1) {
        $res['tablas'][] = vtaTablaPorCliente($porCliente, $campo === 'articulo');
    }
    $cols = vtaColsDocsPanel(true, $campo !== 'cliente', $campo !== 'vendedor', $campo === 'articulo' || $campo === 'servicio', $campo === 'servicio');
    $res['tablas'][] = ['id' => 'det_docs', 'titulo' => $campo === 'articulo' || $campo === 'servicio' ? 'Líneas' : 'Documentos', 'filas' => $filas, 'columnas' => $cols,
        'detalle' => ['clave' => 'docentry', 'clave2' => 'objt', 'titulo' => 'Ver el documento en SAP', 'enPanel' => true]];
    if (!$filas) $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No hay documentos para esta selección en el período.'];
    return $res;
}

/** Detalle de una unidad de negocio o ciudad: los documentos con líneas de ese centro (de la caché, sin ir a SAP). */
function vtaPanelDimension(array $p, array $tipos, array $vendedores, callable $ym): array {
    $modoArea = $p['agrupar'] === 'areas';
    $dim = vtaDimAgrupar($p['agrupar']);
    $normas = $modoArea ? [] : ccNormasDim($dim, $p['desde'], $p['hasta']);
    $nombres = $modoArea ? [] : ccNombresCentros($dim);
    $SIN = $modoArea ? VTA_SIN_AREA : ($dim === '1' ? '(sin unidad)' : '(sin ciudad)');
    $neto = $p['docs'] === 'neto';
    $cv = vtaConversor($p['moneda'], $p['desde'], $p['hasta']);
    $porDoc = [];
    $tot = ['fac' => 0.0, 'nc' => 0.0, 'ben' => 0.0, 'base' => 0.0];
    $docs = ['fac' => [], 'nc' => []];
    $porCliente = [];
    $repartido = false;
    foreach ($tipos as $t => $signo) {
        $ext = vtaExtras($t, $p['desde'], $p['hasta']);
        $cab = [];
        foreach (vtaDocumentos($t, $p['desde'], $p['hasta']) as $d) $cab[(string)$d['docentry']] = $d;
        foreach (vtaLineas($t, $p['desde'], $p['hasta']) as $l) {
            $de = (string)($l['docentry'] ?? '');
            if (!empty($ext[$de]['nolibro'])) continue;
            $partes = $modoArea ? [[(string)($ext[$de]['area'] ?? ''), 1.0, '']] : vtaPartes($l, $dim, $normas);
            if ($modoArea && ($ext[$de]['area'] ?? '') !== '') $nombres[$ext[$de]['area']] = $ext[$de]['area_nombre'];
            foreach ($partes as [$centro, $frac, $norma]) {
                if (($centro !== '' ? $centro : $SIN) !== $p['clave']) continue;
                $factor = (1 - (float)($l['descuento'] ?? 0) / 100) * $cv($l['fecha'] ?? '');
                $imp = (float)($l['importe'] ?? 0) * $factor * $frac;
                $ben = vtaBeneficio($l, $factor, trim((string)($l['articulo'] ?? '')) !== '');
                $ben = $ben === null ? null : $ben * $frac;
                $tot[$t] += $imp;
                if ($ben !== null) { $tot['ben'] += $signo * $ben; $tot['base'] += $signo * $imp; }
                $docs[$t][$de] = true;
                if ($norma !== '') $repartido = true;
                $d = $cab[$de] ?? [];
                $k = $t . $de;
                if (!isset($porDoc[$k])) {
                    $folio = $ext[$de]['folio'] ?? '';
                    $porDoc[$k] = ['docentry' => $de, 'objt' => $t, 'tipo' => $t === 'fac' ? (strtoupper(trim((string)($d['subtipo'] ?? ''))) === 'DN' ? 'ND' : 'F') : 'NC',
                        'numero' => $folio !== '' ? $folio : (string)($d['numero'] ?? ''), 'interno' => (string)($d['numero'] ?? ''), 'fecha' => $ym($l['fecha'] ?? ''),
                        'cliente' => (string)($l['cliente'] ?? ''), 'nombre' => (string)($d['nombre'] ?? ''), 'vendedor' => $vendedores[(string)($l['vendedor'] ?? '')] ?? (string)($l['vendedor'] ?? ''),
                        'norma' => '', 'importe' => 0.0, 'beneficio' => null, '_base' => 0.0];
                }
                $porDoc[$k]['importe'] += $signo * $imp;
                if ($norma !== '' && strpos($porDoc[$k]['norma'], $norma) === false) $porDoc[$k]['norma'] = trim($porDoc[$k]['norma'] . ' ' . $norma);
                if ($ben !== null) { $porDoc[$k]['beneficio'] = ($porDoc[$k]['beneficio'] ?? 0) + $signo * $ben; $porDoc[$k]['_base'] += $signo * $imp; }
                $cli = (string)($l['cliente'] ?? '');
                $porCliente[$cli]['nombre'] = (string)($d['nombre'] ?? ($porCliente[$cli]['nombre'] ?? ''));
                $porCliente[$cli]['neto'] = ($porCliente[$cli]['neto'] ?? 0) + $signo * $imp;
                $porCliente[$cli]['cantidad'] = 0;
            }
        }
    }
    $filas = array_values(array_map(function ($f) {
        $f['importe'] = round($f['importe'], 2);
        $f['margen'] = $f['beneficio'] !== null && abs($f['_base']) > 0.005 ? round($f['beneficio'] * 100 / $f['_base'], 1) : null;
        $f['beneficio'] = $f['beneficio'] === null ? null : round($f['beneficio'], 2);
        unset($f['_base']);
        return $f;
    }, $porDoc));
    usort($filas, fn($a, $b) => [$a['fecha'], $a['numero']] <=> [$b['fecha'], $b['numero']]);

    $res = ['kpis' => [], 'tablas' => [], 'avisos' => []];
    if ($modoArea) {
        $res['titulo'] = $p['clave'] === $SIN ? 'Documentos sin área de facturación' : ($nombres[$p['clave']] ?? $p['clave']);
    } else {
        $res['titulo'] = $p['clave'] === $SIN ? 'Líneas sin ' . ($dim === '1' ? 'unidad de negocio' : 'ciudad') : $p['clave'] . (isset($nombres[$p['clave']]) ? ' · ' . $nombres[$p['clave']] : '');
    }
    $res['subtitulo'] = ($modoArea ? 'Área de facturación' : ($dim === '1' ? 'Unidad de negocio' : 'Ciudad')) . ' · ' . date('d/m/Y', strtotime($p['desde'])) . ' – ' . date('d/m/Y', strtotime($p['hasta'])) . ' · importes sin IVA';
    vtaKpisPanel($res, $tot, $docs, $neto);
    if ($repartido) $res['avisos'][] = ['tipo' => 'info', 'texto' => 'Algunas líneas tienen una norma de reparto: acá se muestra solo la parte que le corresponde a este centro.'];
    if (count($porCliente) > 1) $res['tablas'][] = vtaTablaPorCliente($porCliente, false);
    $cols = vtaColsDocsPanel(true, true, true, false, false);
    if ($repartido) array_splice($cols, 6, 0, [['clave' => 'norma', 'titulo' => 'Norma de reparto', 'tipo' => 'codigo']]);
    $cols[array_search('importe', array_column($cols, 'clave'))]['ayuda'] = 'La parte de cada documento que corresponde a este centro, sin IVA';
    $res['tablas'][] = ['id' => 'det_docs', 'titulo' => 'Documentos', 'filas' => $filas, 'columnas' => $cols,
        'detalle' => ['clave' => 'docentry', 'clave2' => 'objt', 'titulo' => 'Ver el documento en SAP', 'enPanel' => true]];
    if (!$filas) $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No hay documentos para esta selección en el período.'];
    return $res;
}

/** KPIs del panel de detalle (sin el de notas de crédito, igual que el informe). */
function vtaKpisPanel(array &$res, array $tot, array $docs, bool $neto): void {
    $res['kpis'][] = ['titulo' => $neto ? 'Ventas netas' : 'Ventas', 'valor' => $tot['fac'] - $tot['nc'], 'formato' => 'moneda',
        'detalle' => $neto && count($docs['nc']) ? count($docs['nc']) . ' nota' . (count($docs['nc']) === 1 ? '' : 's') . ' de crédito ya restada' . (count($docs['nc']) === 1 ? '' : 's') . ' (' . fmtCorto($tot['nc']) . ')' : ''];
    $res['kpis'][] = ['titulo' => 'Facturado', 'valor' => $tot['fac'], 'formato' => 'moneda', 'detalle' => count($docs['fac']) . ' factura' . (count($docs['fac']) === 1 ? '' : 's')];
    if (abs($tot['base']) > 0.005) {
        $res['kpis'][] = ['titulo' => 'Beneficio bruto', 'valor' => $tot['ben'], 'formato' => 'moneda', 'signo' => true,
            'detalle' => 'margen ' . number_format($tot['ben'] * 100 / $tot['base'], 1, ',', '.') . ' %'];
    } elseif (count($docs['fac']) || count($docs['nc'])) {
        $res['kpis'][] = ['titulo' => 'Beneficio bruto', 'valor' => null, 'formato' => 'moneda', 'vacio' => VTA_SIN_COSTO, 'detalle' => 'sin costo cargado en SAP',
            'ayuda' => 'SAP calcula el beneficio bruto como venta menos costo del artículo. Estas ventas no tienen costo cargado en SAP (servicios o artículos sin costo).'];
    }
}

function vtaTablaPorCliente(array $porCliente, bool $conCantidad): array {
    uasort($porCliente, fn($a, $b) => $b['neto'] <=> $a['neto']);
    $cols = [['clave' => 'cliente', 'titulo' => 'Cliente', 'tipo' => 'codigo'], ['clave' => 'nombre', 'titulo' => 'Nombre']];
    if ($conCantidad) $cols[] = ['clave' => 'cantidad', 'titulo' => 'Cantidad', 'tipo' => 'numero', 'total' => true];
    $cols[] = ['clave' => 'neto', 'titulo' => 'Ventas', 'tipo' => 'moneda', 'total' => true, 'destacar' => true];
    return ['id' => 'det_clientes', 'titulo' => 'Por cliente', 'columnas' => $cols, 'opciones' => ['paginar' => count($porCliente) > 25],
        'filas' => array_map(fn($c, $v) => ['cliente' => $c, 'nombre' => $v['nombre'], 'cantidad' => round($v['cantidad'], 2), 'neto' => round($v['neto'], 2)], array_keys($porCliente), $porCliente)];
}

/** Columnas de la tabla de documentos / líneas del panel de detalle. */
function vtaColsDocsPanel(bool $interno, bool $cliente, bool $vendedor, bool $lineas, bool $descripcion): array {
    $cols = [
        ['clave' => 'tipo', 'titulo' => 'Tipo', 'tipo' => 'etiqueta', 'mapa' => ['F' => ['Factura', ''], 'ND' => ['Nota de débito', 'marca'], 'NC' => ['Nota de crédito', 'aviso']]],
        ['clave' => 'numero', 'titulo' => 'Número', 'tipo' => 'codigo', 'ayuda' => 'Número de factura: letra + punto de venta + número'],
    ];
    if ($interno) $cols[] = ['clave' => 'interno', 'titulo' => 'Nº interno', 'tipo' => 'codigo', 'ayuda' => 'Número de documento de SAP (DocNum)'];
    $cols[] = ['clave' => 'fecha', 'titulo' => 'Fecha', 'tipo' => 'fecha'];
    if ($cliente) { $cols[] = ['clave' => 'cliente', 'titulo' => 'Cliente', 'tipo' => 'codigo']; $cols[] = ['clave' => 'nombre', 'titulo' => 'Nombre']; }
    if ($vendedor) $cols[] = ['clave' => 'vendedor', 'titulo' => 'Empleado de ventas'];
    if ($lineas) {
        if ($descripcion) $cols[] = ['clave' => 'descripcion', 'titulo' => 'Descripción'];
        $cols[] = ['clave' => 'cantidad', 'titulo' => 'Cantidad', 'tipo' => 'numero'];
        $cols[] = ['clave' => 'precio', 'titulo' => 'Precio', 'tipo' => 'moneda'];
    }
    $cols[] = ['clave' => 'importe', 'titulo' => 'Importe', 'tipo' => 'moneda', 'total' => true, 'destacar' => true, 'ayuda' => 'Sin IVA, con el descuento del documento. Las notas de crédito restan'];
    $cols[] = ['clave' => 'beneficio', 'titulo' => 'Beneficio bruto', 'tipo' => 'moneda', 'total' => true, 'vacio' => VTA_SIN_COSTO];
    $cols[] = ['clave' => 'margen', 'titulo' => 'Margen', 'tipo' => 'porcentaje', 'estilo' => 'margen', 'vacio' => VTA_SIN_COSTO];
    return $cols;
}

/** Panel "qué explica la diferencia" de un indicador de ventas contra el período comparado. */
function vtaCompPanel(array $p): array {
    $rc = rangoComparacion($p['desde'], $p['hasta'], $p['comp']);
    if (!$rc) throw new InvalidArgumentException('Elegí un período en "Comparar con".');
    $GLOBALS['rpt_forzar'] = false;   // los datos de los dos períodos ya los trajeron los pasos
    $neto = $p['docs'] === 'neto';
    $tipos = $neto ? ['fac' => 1, 'nc' => -1] : ['fac' => 1];
    try { $vendedores = sapVendedores(); } catch (Throwable $ex) { $vendedores = []; }
    $kpi = $p['kpi'];
    $dimAg = vtaDimAgrupar($p['agrupar']);
    $normas = $dimAg ? ccNormasDim($dimAg, $p['desde'], $p['hasta']) : [];
    $nombres = ['cliente' => [], 'articulo' => ['' => 'Documentos de servicio (sin artículo)'], 'vendedor' => $vendedores, 'area' => ['' => 'Sin área de facturación'], 'centro' => $dimAg ? ccNombresCentros($dimAg) : []];

    if ($p['moneda'] === 'USD') $GLOBALS['fmt_simbolo'] = 'US$';
    // [dimensión => [clave => valor]] del indicador en un rango.
    $armar = function (string $d, string $h) use ($tipos, $kpi, $dimAg, $normas, &$nombres, $p): array {
        $cv = vtaConversor($p['moneda'], $d, $h);
        $res = ['cliente' => [], 'articulo' => [], 'vendedor' => [], 'area' => [], 'centro' => []];
        foreach ($tipos as $t => $signo) {
            $noLibro = vtaNoLibro($t, $d, $h);
            $ext = vtaExtras($t, $d, $h);
            foreach (vtaDocumentos($t, $d, $h) as $doc) $nombres['cliente'][(string)$doc['cliente']] = (string)($doc['nombre'] ?? '');
            if (($kpi === 'facturado' || $kpi === 'clientes') && $t !== 'fac') continue;
            if ($kpi === 'nc' && $t !== 'nc') continue;
            foreach (vtaLineas($t, $d, $h) as $l) {
                if (isset($noLibro[(string)($l['docentry'] ?? '')])) continue;
                $factor = (1 - (float)($l['descuento'] ?? 0) / 100) * $cv($l['fecha'] ?? '');
                $art = trim((string)($l['articulo'] ?? ''));
                if ($kpi === 'beneficio') {
                    $ben = vtaBeneficio($l, $factor, $art !== '');
                    if ($ben === null) continue;
                    $v = $signo * $ben;
                } else {
                    $v = (float)($l['importe'] ?? 0) * $factor * ($kpi === 'neto' ? $signo : 1);
                }
                if ($art !== '' && !isset($nombres['articulo'][$art])) $nombres['articulo'][$art] = (string)($l['descripcion'] ?? '');
                $area = (string)($ext[(string)($l['docentry'] ?? '')]['area'] ?? '');
                if ($area !== '') $nombres['area'][$area] = $ext[(string)$l['docentry']]['area_nombre'];
                foreach (['cliente' => (string)($l['cliente'] ?? ''), 'articulo' => $art, 'vendedor' => (string)($l['vendedor'] ?? '-1'), 'area' => $area] as $dim => $k) {
                    $res[$dim][$k] = ($res[$dim][$k] ?? 0) + $v;
                }
                if ($dimAg) {
                    foreach (vtaPartes($l, $dimAg, $normas) as [$centro, $frac]) $res['centro'][$centro] = ($res['centro'][$centro] ?? 0) + $v * $frac;
                }
            }
        }
        return $res;
    };
    $A = $armar($p['desde'], $p['hasta']);
    $B = $armar($rc['desde'], $rc['hasta']);
    $inv = $kpi === 'nc';
    $et = etiquetaRango($p['desde'], $p['hasta']);
    $titulos = ['cliente' => ['Por cliente', 'Cliente'], 'articulo' => ['Por artículo', 'Artículo'], 'vendedor' => ['Por empleado de ventas', 'Empleado'], 'area' => ['Por área de facturación', 'Área'],
        'centro' => $dimAg === '1' ? ['Por unidad de negocio', 'Unidad'] : ['Por ciudad', 'Ciudad']];

    if ($kpi === 'clientes') {
        $t = compTabla('comp_clientes', 'Clientes', 'Cliente', $A['cliente'], $B['cliente'], $nombres['cliente'], $rc, false, $et);
        $nuevos = array_values(array_filter($t['filas'], fn($f) => $f['estado'] === 'nuevo'));
        $perdidos = array_values(array_filter($t['filas'], fn($f) => $f['estado'] === 'sin'));
        $tablas = [
            array_merge($t, ['id' => 'comp_nuevos', 'titulo' => 'Clientes nuevos', 'subtitulo' => count($nuevos) . ' · facturados ahora y no en ' . $rc['etiqueta'], 'filas' => $nuevos]),
            array_merge($t, ['id' => 'comp_perdidos', 'titulo' => 'Clientes que no compraron', 'subtitulo' => count($perdidos) . ' · facturados en ' . $rc['etiqueta'] . ' y no ahora', 'filas' => $perdidos]),
            array_merge($t, ['id' => 'comp_todos', 'titulo' => 'Todos los clientes (facturado)']),
        ];
        $panel = compPanel('Clientes facturados', count(array_filter($A['cliente'], fn($v) => abs($v) > 0.005)), count(array_filter($B['cliente'], fn($v) => abs($v) > 0.005)),
            $rc, $p['desde'], $p['hasta'], [], false, 'numero');
        $panel['tablas'] = $tablas;
        return $panel;
    }

    // Primero la dimensión con la que se está analizando el informe.
    $orden = ['clientes' => ['cliente', 'area', 'articulo'], 'articulos' => ['articulo', 'cliente', 'area'], 'vendedores' => ['vendedor', 'cliente', 'articulo'], 'areas' => ['area', 'cliente', 'articulo'],
        'unidades' => ['centro', 'area', 'cliente', 'articulo'], 'ciudades' => ['centro', 'area', 'cliente', 'articulo']][$p['agrupar']];
    $tablas = [];
    foreach ($orden as $dim) {
        if ($dim === 'area' && count($A['area'] + $B['area']) <= 1 && isset(($A['area'] + $B['area'])[''])) continue;   // sin área en SAP
        $sinCod = ['articulo' => '(servicio)', 'area' => '(sin área)', 'centro' => $dimAg === '1' ? '(sin unidad)' : '(sin ciudad)'][$dim] ?? '(sin código)';
        $tablas[] = compTabla('comp_' . $dim, $titulos[$dim][0], $titulos[$dim][1], $A[$dim], $B[$dim], $nombres[$dim], $rc, $inv, $et, $sinCod);
    }
    $tit = ['neto' => $neto ? 'Ventas netas' : 'Ventas', 'facturado' => 'Facturado', 'nc' => 'Notas de crédito', 'beneficio' => 'Beneficio bruto'][$kpi];
    $panel = compPanel($tit, array_sum($A['cliente']), array_sum($B['cliente']), $rc, $p['desde'], $p['hasta'], $tablas, $inv);
    $panel['subtitulo'] .= ' · importes sin IVA';
    return $panel;
}

/**
 * Documento de SAP completo, consultado en el momento (no se guarda):
 * cabecera, líneas, impuestos, saldo pendiente, documentos de origen y
 * anexos. /Invoices(DocEntry) o /CreditNotes(DocEntry) del Service Layer.
 */
function vtaDocumentoSap(array $p): array {
    $tipo = $p['clave2'] === 'nc' ? 'nc' : 'fac';
    $de = (int)$p['clave'];
    if ($de <= 0) throw new InvalidArgumentException('Documento inválido.');
    $ent = $tipo === 'nc' ? 'CreditNotes' : 'Invoices';
    $r = sapRequestIntegraciones('GET', "/$ent($de)");
    if ($r['http_code'] !== 200 || !is_array($r['body'])) throw new RuntimeException('No se pudo traer el documento de SAP. ' . sapErrorDe($r));
    $d = $r['body'];
    $GLOBALS['rpt_forzar'] = false;
    $ext = vtaExtras($tipo, $p['desde'], $p['hasta'])[(string)$de] ?? [];
    $num = fn($k) => (float)($d[$k] ?? 0);
    $fecha = fn($k) => !empty($d[$k]) ? date('d/m/Y', strtotime((string)$d[$k])) : '';
    $esND = stripos((string)($d['DocumentSubType'] ?? ''), 'Debit') !== false;
    $nombreTipo = $tipo === 'nc' ? 'Nota de crédito' : ($esND ? 'Nota de débito' : 'Factura');
    $numero = ($ext['folio'] ?? '') !== '' ? $ext['folio'] : (string)($d['DocNum'] ?? $de);
    $cancelado = ($d['Cancelled'] ?? '') === 'tYES';
    $cerrado = ($d['DocumentStatus'] ?? '') === 'bost_Close';
    $total = $num('DocTotal');
    $pagado = $num('PaidToDate');
    $saldo = $total - $pagado;
    $moneda = (string)($d['DocCurrency'] ?? '');
    $local = in_array(strtoupper($moneda), ['ARS', '$', 'AR$', ''], true);

    $res = ['kpis' => [], 'avisos' => [], 'tablas' => []];
    $res['titulo'] = "$nombreTipo $numero";
    $res['subtitulo'] = trim((string)($d['CardCode'] ?? '') . ' · ' . (string)($d['CardName'] ?? '')) . ' · ' . $fecha('DocDate') . ' · consultado en SAP ahora';
    if ($cancelado) $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'Este documento está cancelado en SAP.'];
    if (!empty($ext['nolibro'])) $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'Marcado "No libro": no se cuenta en las ventas.'];
    $res['kpis'][] = ['titulo' => 'Total', 'valor' => round($total, 2), 'formato' => 'moneda', 'detalle' => 'con impuestos'];
    $res['kpis'][] = ['titulo' => 'Neto sin IVA', 'valor' => round($total - $num('VatSum'), 2), 'formato' => 'moneda', 'detalle' => 'IVA ' . number_format($num('VatSum'), 2, ',', '.')];
    $res['kpis'][] = ['titulo' => $tipo === 'nc' ? 'Pendiente de aplicar' : 'Saldo pendiente', 'valor' => round($saldo, 2), 'formato' => 'moneda',
        'detalle' => $cancelado ? 'cancelado' : ($cerrado || abs($saldo) < 0.005 ? ($tipo === 'nc' ? 'aplicada' : 'pagada') : 'abierto · vence ' . $fecha('DocDueDate'))];
    if (!$local) $res['kpis'][] = ['titulo' => "Total en $moneda", 'valor' => $moneda . ' ' . number_format($num('DocTotalFc'), 2, ',', '.'), 'formato' => 'texto',
        'detalle' => 'tipo de cambio ' . number_format($num('DocRate'), 2, ',', '.')];

    // Condición de pago (nombre) y área de facturación
    $condicion = (string)($d['PaymentGroupCode'] ?? '');
    try {
        $conds = cacheMaestro('condiciones_pago', 12 * 3600, function () {
            $res = [];
            foreach (sapGetTodo('/PaymentTermsTypes?$select=' . rawurlencode('GroupNumber,PaymentTermsGroupName')) as $c) $res[(string)$c['GroupNumber']] = (string)$c['PaymentTermsGroupName'];
            return $res;
        });
        $condicion = $conds[$condicion] ?? $condicion;
    } catch (Throwable $ex) {
    }
    $datos = [
        ['Tipo', $nombreTipo], ['Número de factura', $numero], ['Nº interno (SAP)', (string)($d['DocNum'] ?? '')],
        ['Cliente', trim((string)($d['CardCode'] ?? '') . ' · ' . (string)($d['CardName'] ?? ''))], ['CUIT', (string)($d['FederalTaxID'] ?? '')],
        ['Fecha de contabilización', $fecha('DocDate')], ['Fecha de vencimiento', $fecha('DocDueDate')], ['Fecha del documento', $fecha('TaxDate')],
        ['Condición de pago', $condicion], ['Referencia del cliente', (string)($d['NumAtCard'] ?? '')],
        ['Área de facturación', (string)($ext['area_nombre'] ?? '')],
        ['Moneda', $moneda . (!$local ? ' · tipo de cambio ' . number_format($num('DocRate'), 4, ',', '.') : '')],
        ['Descuento del documento', $num('DiscountPercent') ? number_format($num('DiscountPercent'), 2, ',', '.') . ' %' : ''],
        ['Estado', $cancelado ? 'Cancelado' : ($cerrado ? 'Cerrado' : 'Abierto')],
        ['Comentarios', trim((string)($d['Comments'] ?? ''))], ['Comentario del asiento', trim((string)($d['JournalMemo'] ?? ''))],
    ];
    $res['tablas'][] = ['id' => 'doc_datos', 'titulo' => 'Datos del documento', 'opciones' => ['paginar' => false, 'buscar' => false],
        'filas' => array_values(array_map(fn($x) => ['campo' => $x[0], 'valor' => $x[1]], array_filter($datos, fn($x) => trim((string)$x[1]) !== '' && trim((string)$x[1]) !== '·'))),
        'columnas' => [['clave' => 'campo', 'titulo' => 'Dato'], ['clave' => 'valor', 'titulo' => 'Valor']]];

    // Líneas
    $lineas = [];
    $origen = [];
    $nomBase = ['13' => 'Factura', '14' => 'Nota de crédito', '15' => 'Entrega', '16' => 'Devolución', '17' => 'Pedido', '23' => 'Oferta', '203' => 'Anticipo'];
    foreach ($d['DocumentLines'] ?? [] as $l) {
        $lineas[] = ['linea' => (int)($l['LineNum'] ?? 0) + 1, 'articulo' => (string)($l['ItemCode'] ?? ''), 'descripcion' => (string)($l['ItemDescription'] ?? ''),
            'cantidad' => (float)($l['Quantity'] ?? 0), 'precio' => round((float)($l['Price'] ?? 0), 2),
            'descuento' => (float)($l['DiscountPercent'] ?? 0) ? round((float)$l['DiscountPercent'], 2) : null,
            'importe' => round((float)($l['LineTotal'] ?? 0), 2), 'impuesto' => (string)($l['TaxCode'] ?? ''),
            'un' => (string)($l['CostingCode'] ?? ''), 'ciudad' => (string)($l['CostingCode2'] ?? ''), 'cuenta' => (string)($l['AccountCode'] ?? ''),
            'texto' => trim((string)($l['FreeText'] ?? ''))];
        $bt = (string)($l['BaseType'] ?? '');
        if ($bt !== '' && $bt !== '-1' && !empty($l['BaseEntry'])) $origen[$bt . '-' . $l['BaseEntry']] = ['tipo' => $nomBase[$bt] ?? "Tipo $bt", 'numero' => (string)($l['BaseRef'] ?? $l['BaseEntry'])];
    }
    $res['tablas'][] = ['id' => 'doc_lineas', 'titulo' => 'Líneas', 'filas' => $lineas, 'opciones' => ['paginar' => count($lineas) > 25], 'columnas' => [
        ['clave' => 'linea', 'titulo' => '#', 'tipo' => 'numero'],
        ['clave' => 'articulo', 'titulo' => 'Artículo', 'tipo' => 'codigo'],
        ['clave' => 'descripcion', 'titulo' => 'Descripción'],
        ['clave' => 'cantidad', 'titulo' => 'Cantidad', 'tipo' => 'numero'],
        ['clave' => 'precio', 'titulo' => 'Precio', 'tipo' => 'moneda'],
        ['clave' => 'descuento', 'titulo' => 'Desc. %', 'tipo' => 'porcentaje'],
        ['clave' => 'importe', 'titulo' => 'Importe sin IVA', 'tipo' => 'moneda', 'total' => true, 'destacar' => true],
        ['clave' => 'impuesto', 'titulo' => 'Impuesto', 'tipo' => 'codigo'],
        ['clave' => 'un', 'titulo' => 'Unidad de negocio', 'tipo' => 'codigo'],
        ['clave' => 'ciudad', 'titulo' => 'Ciudad', 'tipo' => 'codigo'],
        ['clave' => 'cuenta', 'titulo' => 'Cuenta', 'tipo' => 'codigo'],
        ['clave' => 'texto', 'titulo' => 'Texto libre'],
    ]];
    if ($origen) {
        $res['tablas'][] = ['id' => 'doc_origen', 'titulo' => 'Basado en', 'filas' => array_values($origen), 'opciones' => ['paginar' => false, 'buscar' => false],
            'columnas' => [['clave' => 'tipo', 'titulo' => 'Documento'], ['clave' => 'numero', 'titulo' => 'Número', 'tipo' => 'codigo']]];
    }

    // Anexos (por ejemplo, el PDF de la factura electrónica)
    $atc = (int)($d['AttachmentEntry'] ?? 0);
    if ($atc > 0) {
        try {
            $a = sapRequestIntegraciones('GET', "/Attachments2($atc)");
            $filas = [];
            foreach ($a['body']['Attachments2_Lines'] ?? [] as $i => $x) {
                $nombre = (string)($x['FileName'] ?? '') . (!empty($x['FileExtension']) ? '.' . $x['FileExtension'] : '');
                $filas[] = ['archivo' => $nombre, 'fecha' => !empty($x['AttachmentDate']) ? substr((string)$x['AttachmentDate'], 0, 10) : '',
                    'abrir' => 'documento_adjunto.php?id=' . $atc . '&linea=' . $i];
            }
            if ($filas) $res['tablas'][] = ['id' => 'doc_adjuntos', 'titulo' => 'Anexos', 'filas' => $filas, 'opciones' => ['paginar' => false, 'buscar' => false],
                'columnas' => [['clave' => 'archivo', 'titulo' => 'Archivo'], ['clave' => 'fecha', 'titulo' => 'Fecha', 'tipo' => 'fecha'], ['clave' => 'abrir', 'titulo' => '', 'tipo' => 'enlace', 'texto' => 'Abrir']]];
        } catch (Throwable $ex) {
            $res['avisos'][] = ['tipo' => 'info', 'texto' => 'El documento tiene anexos pero no se pudieron leer.', 'explicacion' => $ex->getMessage()];
        }
    } else {
        $res['avisos'][] = ['tipo' => 'info', 'texto' => 'El documento no tiene anexos en SAP.'];
    }
    return $res;
}
