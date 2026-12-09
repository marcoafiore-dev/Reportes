<?php
/* ==============================================================
   saldos_clientes_ajax.php — Antigüedad de saldos de clientes.

   Réplica del informe de SAP (Ventas - Clientes › Informes de ventas ›
   Antigüedad de saldos de clientes), en vivo, como lo arma Maxi a mano:
   por cliente, saldo no vencido y vencido por tramos de días según la
   fecha de vencimiento de cada documento, y el total.

   Fuente: las partidas ABIERTAS de los clientes en la contabilidad
   (JDT1 con saldo pendiente BalDueDeb / BalDueCred en las cuentas
   asociadas de los clientes). Es lo mismo que usa SAP: facturas y notas
   de débito impagas, notas de crédito sin aplicar, pagos a cuenta,
   saldos iniciales y asientos contra el cliente.
     Saldo = BalDueDeb − BalDueCred (positivo: el cliente debe; negativo: saldo a favor)
     Días vencido = fecha "Vencimiento al" − fecha de vencimiento del documento
   Moneda: en pesos (moneda local, como hace Maxi) o con los documentos en
   dólares aparte, en dólares (BalFcDeb − BalFcCred).
   Unidad de negocio: la de las líneas de la factura o nota de crédito
   (dimensión 1); si tiene varias, el saldo se reparte en proporción a sus
   importes (y las normas que reparten, con sus porcentajes). Pagos a
   cuenta y asientos no tienen unidad.

   Pasos: clientes · maestros · campos · abiertos · docs_fac · docs_nc · antiguedad
   detalle: clic en una fila → los documentos abiertos del cliente / unidad.
============================================================== */
require_once __DIR__ . '/funciones.php';
$usuario = ajaxReporteInicio('ventas_saldos');

$bloque = (string)($_POST['bloque'] ?? '');
$ver    = (string)($_POST['ver'] ?? 'clientes');
$tramos = (string)($_POST['tramos'] ?? 'cortos');
$moneda = (string)($_POST['moneda'] ?? 'local');
$fecha  = (string)($_POST['fecha'] ?? '');
$clave  = (string)($_POST['clave'] ?? '');
$clave2 = (string)($_POST['clave2'] ?? '');
$tabla  = (string)($_POST['tabla'] ?? '');
if (!in_array($bloque, ['clientes', 'maestros', 'campos', 'abiertos', 'docs_fac', 'docs_nc', 'antiguedad', 'detalle'], true)
    || !in_array($ver, ['clientes', 'cliente_un', 'unidades'], true)
    || !in_array($tramos, ['cortos', 'largos'], true) || !in_array($moneda, ['local', 'separada'], true)
    || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || !strtotime($fecha)
    || ($bloque === 'detalle' && (!preg_match('/^[A-Za-z0-9_.\-() ]{1,50}$/', $clave) || !preg_match('/^[A-Za-z0-9_.\-() ]{0,50}$/', $clave2)))) {
    responderJson(['ok' => false, 'error' => 'Parámetros inválidos.'], 422);
}
$forzar = ($_POST['forzar'] ?? '0') === '1';
$final = in_array($bloque, ['antiguedad', 'detalle'], true);
$params = $final ? ['fecha' => $fecha, 'ver' => $ver, 'tramos' => $tramos, 'moneda' => $moneda, 'bloque' => $bloque, 'dia' => date('Y-m-d')] : ['bloque' => $bloque, 'dia' => date('Y-m-d')];
if ($bloque === 'detalle') { $params['clave'] = $clave; $params['clave2'] = $clave2; $params['tabla'] = $tabla; }

const SAL_TTL = 15 * 60;   // los saldos cambian con cada cobro: 15 minutos
const SAL_SIN_UN = '(sin unidad)';
const SAL_TIPOS = ['13' => 'Factura', '14' => 'Nota de crédito', '24' => 'Pago recibido', '46' => 'Pago efectuado', '30' => 'Asiento', '-2' => 'Saldo inicial',
    '203' => 'Anticipo', '321' => 'Reconciliación', '-3' => 'Cierre'];

/** Clientes (entidad /BusinessPartners): nombres y cuentas asociadas (donde quedan sus saldos). */
function salClientes(): array {
    return cacheMaestro('sal_clientes', 6 * 3600, function () {
        $filas = sapGetTodo('/BusinessPartners?$select=' . rawurlencode('CardCode,CardName,DebitorAccount') . '&$filter=' . rawurlencode("CardType eq 'cCustomer'"));
        $res = ['nombres' => [], 'cuentas' => []];
        foreach ($filas as $c) {
            $res['nombres'][(string)($c['CardCode'] ?? '')] = (string)($c['CardName'] ?? '');
            $cta = trim((string)($c['DebitorAccount'] ?? ''));
            if ($cta !== '' && preg_match('/^[A-Za-z0-9_.\-]+$/', $cta)) $res['cuentas'][$cta] = true;
        }
        $res['cuentas'] = array_keys($res['cuentas']);
        sort($res['cuentas']);
        return $res;
    });
}

/** Partidas abiertas de clientes (JDT1 con saldo pendiente en sus cuentas asociadas), al momento. */
function salAbiertos(): array {
    return cacheMaestro('sal_abiertos|' . date('Y-m-d'), SAL_TTL, function () {
        $cuentas = salClientes()['cuentas'];
        if (!$cuentas) throw new RuntimeException('No se encontraron las cuentas asociadas de los clientes (DebitorAccount) en SAP.');
        $in = implode(', ', array_map(fn($c) => "'$c'", $cuentas));
        return sapConsulta('RPT_SAL_ABIERTOS', 'Reportes - Saldos de clientes: partidas abiertas',
            'select T1.TransId as asiento, T1.Line_ID as linea, T1.ShortName as cliente, T1.TransType as tipo, T1.CreatedBy as docentry, T1.BaseRef as numero, '
            . 'T1.RefDate as fecha, T1.DueDate as vence, T1.BalDueDeb as deb, T1.BalDueCred as cred, T1.BalFcDeb as fdeb, T1.BalFcCred as fcred, T1.FCCurrency as moneda, T1.LineMemo as memo '
            . "from JDT1 T1 where T1.Account in ($in) and (T1.BalDueDeb <> 0 or T1.BalDueCred <> 0)");
    });
}

/**
 * Facturas ('fac') o notas de crédito ('nc') abiertas: número de factura y
 * cómo se reparte su importe entre unidades de negocio.
 * ['folio' => [docentry => 'A 00015-00000283'], 'un' => [docentry => [[un, importe], ...]], 'error' => ?string]
 */
function salDocs(string $tipo): array {
    return cacheMaestro("sal_docs_$tipo|" . date('Y-m-d'), SAL_TTL, function () use ($tipo) {
        [$cab, $lin] = VTA_TABLAS[$tipo];
        $T = strtoupper($tipo);
        $res = ['folio' => [], 'un' => [], 'error' => null];
        foreach (sapConsulta("RPT_SAL_UN_$T", "Reportes - Saldos de clientes: unidades de negocio ($cab abiertas)",
            "select T0.DocEntry as docentry, T1.OcrCode as un, sum(T1.LineTotal) as importe from $cab T0 inner join $lin T1 on T0.DocEntry = T1.DocEntry "
            . "where T0.DocStatus = 'O' group by T0.DocEntry, T1.OcrCode") as $f) {
            $res['un'][(string)$f['docentry']][] = [trim((string)($f['un'] ?? '')), (float)($f['importe'] ?? 0)];
        }
        $cols = vtaCampos(false)['folio'] ?? null;
        if ($cols) {
            try {
                $sel = implode(', ', array_map(fn($alias, $col) => "T0.$col as $alias", array_keys($cols), $cols));
                foreach (sapConsulta("RPT_SAL_FOL_$T", "Reportes - Saldos de clientes: número de factura ($cab abiertas)",
                    "select T0.DocEntry as docentry, $sel from $cab T0 where T0.DocStatus = 'O'") as $f) {
                    $res['folio'][(string)$f['docentry']] = vtaFormatoFolio($f);
                }
            } catch (Throwable $ex) {
                $res['error'] = mb_substr($ex->getMessage(), 0, 300);
            }
        }
        return $res;
    });
}

/** Tramos de antigüedad: [clave => etiqueta] y la función que ubica los días vencidos. */
function salTramos(string $tipo): array {
    $lim = $tipo === 'largos' ? [30, 60, 90, 120] : [7, 30, 60, 90];
    $et = ['nv' => 'No vencido'];
    $prev = 0;
    foreach ($lim as $i => $l) { $et['t' . $i] = ($prev + 1) . '–' . $l . ' días'; $prev = $l; }
    $et['t' . count($lim)] = '+' . end($lim) . ' días';
    $donde = function (int $dias) use ($lim): string {
        if ($dias <= 0) return 'nv';
        foreach ($lim as $i => $l) if ($dias <= $l) return 't' . $i;
        return 't' . count($lim);
    };
    return [$et, $donde];
}

/**
 * Partidas abiertas listas para agrupar: una por documento y unidad de
 * negocio (con la fracción del saldo que le toca). Cada una con cliente,
 * tipo, número, fechas, días vencidos, tramo, saldo en pesos y en moneda
 * extranjera.
 */
function salPartidas(string $fecha, string $tramos): array {
    $GLOBALS['rpt_forzar'] = false;
    $cli = salClientes()['nombres'];
    $docs = ['13' => salDocs('fac'), '14' => salDocs('nc')];
    $normas = ccNormasDim('1', date('Y-m-d', strtotime('-1 year')), date('Y-m-d'));
    [, $donde] = salTramos($tramos);
    $ref = new DateTimeImmutable($fecha);
    $ymd = fn($f) => preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', (string)$f, $m) ? "$m[1]-$m[2]-$m[3]" : '';
    $res = [];
    foreach (salAbiertos() as $l) {
        $c = (string)($l['cliente'] ?? '');
        if (!isset($cli[$c])) continue;   // línea de la cuenta sin socio de negocio
        $saldo = (float)($l['deb'] ?? 0) - (float)($l['cred'] ?? 0);
        $mon = strtoupper(trim((string)($l['moneda'] ?? '')));
        $fsaldo = (float)($l['fdeb'] ?? 0) - (float)($l['fcred'] ?? 0);
        $usd = $mon !== '' && !in_array($mon, ['ARS', '$', 'AR$'], true) && abs($fsaldo) > 0.005;
        if (abs($saldo) < 0.005 && !$usd) continue;
        $tipo = (string)($l['tipo'] ?? '');
        $de = (string)($l['docentry'] ?? '');
        $vence = $ymd($l['vence'] ?? '') ?: $ymd($l['fecha'] ?? '');
        $dias = $vence !== '' ? (int)$ref->diff(new DateTimeImmutable($vence))->format('%r%a') * -1 : 0;
        $numero = (string)($l['numero'] ?? '');
        if (isset($docs[$tipo]['folio'][$de]) && $docs[$tipo]['folio'][$de] !== '') $numero = $docs[$tipo]['folio'][$de];
        // Reparto por unidad de negocio según las líneas del documento.
        $partes = [];
        $lineas = $docs[$tipo]['un'][$de] ?? [];
        $totLin = array_sum(array_map(fn($x) => abs($x[1]), $lineas));
        if ($lineas && $totLin > 0.005) {
            foreach ($lineas as [$un, $imp]) {
                foreach (vtaPartes(['un' => $un], '1', $normas) as [$centro, $frac]) {
                    $k = $centro !== '' ? $centro : SAL_SIN_UN;
                    $partes[$k] = ($partes[$k] ?? 0) + abs($imp) / $totLin * $frac;
                }
            }
        } else {
            $partes[SAL_SIN_UN] = 1.0;
        }
        foreach ($partes as $un => $frac) {
            $res[] = [
                'cliente' => $c, 'nombre' => $cli[$c], 'un' => $un, 'frac' => $frac,
                'tipo' => SAL_TIPOS[$tipo] ?? ('Tipo ' . $tipo), 'numero' => $numero, 'interno' => (string)($l['numero'] ?? ''), 'asiento' => (string)($l['asiento'] ?? ''),
                'fecha' => $ymd($l['fecha'] ?? ''), 'vence' => $vence, 'dias' => $dias, 'tramo' => $donde($dias),
                'saldo' => $saldo * $frac, 'usd' => $usd, 'moneda' => $usd ? $mon : 'ARS', 'fsaldo' => $usd ? $fsaldo * $frac : 0.0,
                'memo' => trim((string)($l['memo'] ?? '')),
            ];
        }
    }
    return $res;
}

reporteEjecutar('ventas_saldos', $params, $usuario, $forzar, $final ? SAL_TTL : 0, function (array $p) {
    $res = ['kpis' => [], 'avisos' => [], 'graficos' => [], 'tablas' => []];
    $nf = fn($n) => number_format($n, 0, ',', '.');
    switch ($p['bloque']) {
        case 'clientes':
            $c = salClientes();
            $res['avisos'][] = ['tipo' => 'info', 'texto' => $nf(count($c['nombres'])) . ' clientes · ' . count($c['cuentas']) . ' cuenta' . (count($c['cuentas']) === 1 ? '' : 's') . ' asociada' . (count($c['cuentas']) === 1 ? '' : 's')];
            return $res;
        case 'maestros':
            $res['avisos'][] = ['tipo' => 'info', 'texto' => count(sapCentrosCosto()) . ' centros de costo · ' . count(sapNormasReparto()) . ' normas'];
            return $res;
        case 'campos':
            $c = vtaCampos();
            $res['avisos'][] = ['tipo' => 'info', 'texto' => 'Nº de factura: ' . ($c['folio'] ? $c['folio_txt'] : 'número interno')];
            return $res;
        case 'abiertos':
            $res['avisos'][] = ['tipo' => 'info', 'texto' => $nf(count(salAbiertos())) . ' partidas abiertas'];
            return $res;
        case 'docs_fac':
            $res['avisos'][] = ['tipo' => 'info', 'texto' => $nf(count(salDocs('fac')['un'])) . ' facturas abiertas'];
            return $res;
        case 'docs_nc':
            $res['avisos'][] = ['tipo' => 'info', 'texto' => $nf(count(salDocs('nc')['un'])) . ' notas de crédito abiertas'];
            return $res;
        case 'detalle':
            return salPanelDetalle($p);
    }

    // ---- Armado del informe (todo de la caché que dejaron los pasos) ----
    [$tramosEt, ] = salTramos($p['tramos']);
    $partidas = salPartidas($p['fecha'], $p['tramos']);
    $separada = $p['moneda'] === 'separada';
    $nombresUN = ccNombresCentros('1');
    $ver = $p['ver'];
    $grupoDe = fn($x) => $ver === 'clientes' ? $x['cliente'] : ($ver === 'unidades' ? $x['un'] : $x['cliente'] . '|' . $x['un']);

    // [grupo => [tramo => importe], total, docs, cliente, nombre, un]
    $agrupar = function (array $lista, string $campo) use ($grupoDe, $tramosEt, $nombresUN, $ver): array {
        $g = [];
        foreach ($lista as $x) {
            $k = $grupoDe($x);
            if (!isset($g[$k])) {
                $g[$k] = ['cliente' => $ver === 'unidades' ? '' : $x['cliente'], 'nombre' => $ver === 'unidades' ? '' : $x['nombre'],
                    'un' => $ver === 'clientes' ? '' : $x['un'], 'un_nombre' => $ver === 'clientes' ? '' : ($x['un'] === SAL_SIN_UN ? 'Sin unidad de negocio' : ($nombresUN[$x['un']] ?? '')),
                    'total' => 0.0, 'docs' => []] + array_fill_keys(array_keys($tramosEt), 0.0);
            }
            $g[$k][$x['tramo']] += $x[$campo];
            $g[$k]['total'] += $x[$campo];
            $g[$k]['docs'][$x['asiento']] = true;
        }
        uasort($g, fn($a, $b) => ($b['total'] - $b['nv']) <=> ($a['total'] - $a['nv']) ?: $b['total'] <=> $a['total']);
        return $g;
    };
    $locales = $separada ? array_values(array_filter($partidas, fn($x) => !$x['usd'])) : $partidas;
    $enUsd = $separada ? array_values(array_filter($partidas, fn($x) => $x['usd'])) : [];
    $grupos = $agrupar($locales, 'saldo');

    // ---- KPIs ----
    $tot = array_fill_keys(array_keys($tramosEt), 0.0);
    foreach ($locales as $x) $tot[$x['tramo']] += $x['saldo'];
    $total = array_sum($tot);
    $vencido = $total - $tot['nv'];
    $ultimo = array_key_last($tramosEt);
    $deudores = [];
    foreach ($locales as $x) if ($x['tramo'] !== 'nv') $deudores[$x['cliente']] = ($deudores[$x['cliente']] ?? 0) + $x['saldo'];
    $deudores = array_filter($deudores, fn($v) => $v > 0.005);
    $res['kpis'][] = ['titulo' => 'Saldo de clientes', 'valor' => round($total, 2), 'formato' => 'moneda',
        'detalle' => ($separada ? 'documentos en pesos' : 'todo en pesos') . ' · al ' . date('d/m/Y'),
        'ayuda' => 'Lo que deben los clientes en este momento: facturas y notas de débito impagas, menos notas de crédito sin aplicar y pagos a cuenta.' . ($separada ? '' : ' Los documentos en dólares, pasados a pesos.')];
    $res['kpis'][] = ['titulo' => 'Vencido', 'valor' => round($vencido, 2), 'formato' => 'moneda', 'inverso' => true,
        'detalle' => $total > 0.005 ? number_format($vencido * 100 / $total, 1, ',', '.') . ' % del saldo' : '',
        'ayuda' => 'Saldo de documentos con fecha de vencimiento anterior a "Vencimiento al".'];
    $res['kpis'][] = ['titulo' => 'No vencido', 'valor' => round($tot['nv'], 2), 'formato' => 'moneda', 'detalle' => 'vence después del ' . date('d/m/Y', strtotime($p['fecha']))];
    $res['kpis'][] = ['titulo' => 'Vencido ' . $tramosEt[$ultimo], 'valor' => round($tot[$ultimo], 2), 'formato' => 'moneda',
        'detalle' => $total > 0.005 ? number_format($tot[$ultimo] * 100 / $total, 1, ',', '.') . ' % del saldo' : '', 'ayuda' => 'La deuda más vieja: la más difícil de cobrar.'];
    $res['kpis'][] = ['titulo' => 'Clientes con deuda vencida', 'valor' => count($deudores), 'formato' => 'numero',
        'detalle' => 'de ' . count(array_unique(array_column($locales, 'cliente'))) . ' con saldo'];
    if ($enUsd) {
        $res['kpis'][] = ['titulo' => 'Deuda en dólares', 'valor' => 'US$ ' . number_format(array_sum(array_column($enUsd, 'fsaldo')), 2, ',', '.'), 'formato' => 'texto',
            'detalle' => count(array_unique(array_column($enUsd, 'asiento'))) . ' documentos · en la tabla "Deuda en dólares"'];
    }

    // ---- Avisos ----
    $aFavor = array_filter($grupos, fn($g) => $g['total'] < -0.005);
    if ($aFavor && $ver !== 'unidades') {
        $res['avisos'][] = ['tipo' => 'info', 'texto' => count($aFavor) . ' ' . (count($aFavor) === 1 ? 'fila tiene' : 'filas tienen') . ' saldo a favor del cliente (' . fmtCorto(abs(array_sum(array_column($aFavor, 'total')))) . '): pagos a cuenta o notas de crédito sin aplicar.'];
    }
    if ($ver !== 'clientes') {
        $sinUn = array_sum(array_map(fn($x) => $x['saldo'], array_filter($locales, fn($x) => $x['un'] === SAL_SIN_UN)));
        if (abs($sinUn) > 0.005) $res['avisos'][] = ['tipo' => 'info', 'texto' => fmtCorto($sinUn) . ' sin unidad de negocio: pagos a cuenta, asientos o documentos sin centro de costo en sus líneas.'];
    }
    foreach (['fac', 'nc'] as $t) {
        $e = salDocs($t)['error'];
        if ($e) $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No se pudo leer el número de factura de los documentos abiertos: se muestra el número interno.', 'explicacion' => $e];
    }
    if (!$locales && !$enUsd) {
        $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No hay saldos abiertos de clientes.'];
        return $res;
    }

    // ---- En resumen ----
    $items = [];
    $items[] = ['tipo' => 'info', 'texto' => 'Los clientes deben **' . fmtCorto($total) . '**' . ($total > 0.005 ? ', de los que **' . fmtCorto($vencido) . '** (' . fmtPct($vencido * 100 / $total) . ') ya están vencidos.' : '.')];
    if ($deudores) {
        arsort($deudores);
        $top = array_slice($deudores, 0, 3, true);
        $items[] = ['tipo' => $vencido > 0.005 && array_sum($top) * 100 / $vencido >= 60 ? 'alerta' : 'info', 'texto' => 'Mayor deuda vencida: '
            . implode(', ', array_map(fn($c, $v) => '**' . salNombreCliente($partidas, $c) . '** (' . fmtCorto($v) . ')', array_keys($top), $top))
            . ($vencido > 0.005 ? ' — el ' . fmtPct(array_sum($top) * 100 / $vencido) . ' de lo vencido.' : '.')];
    }
    if ($total > 0.005 && $tot[$ultimo] > 0.005) {
        $items[] = ['tipo' => $tot[$ultimo] * 100 / $total >= 10 ? 'alerta' : 'info', 'texto' => 'Hay **' . fmtCorto($tot[$ultimo]) . '** vencidos hace ' . mb_strtolower($tramosEt[$ultimo]) . ' (' . fmtPct($tot[$ultimo] * 100 / $total) . ' del saldo).'];
    }
    $res['resumen'] = resumenBloque($items, null, $p['fecha'], $p['fecha']);
    $res['resumen']['subtitulo'] = 'al ' . date('d/m/Y') . ' · vencimientos al ' . date('d/m/Y', strtotime($p['fecha'])) . ' · armado con los números de este informe';

    // ---- Gráficos ----
    $coloresTramo = ['nv' => '#059669', 't0' => '#eab308', 't1' => '#f59e0b', 't2' => '#ea580c', 't3' => '#dc2626', 't4' => '#991b1b'];
    $res['graficos'][] = ['id' => 'tramos', 'titulo' => 'Saldo por antigüedad', 'subtitulo' => 'en pesos', 'tipo' => 'bar', 'formato' => 'moneda', 'ancho' => 6,
        'labels' => array_values($tramosEt),
        'series' => [['nombre' => 'Saldo', 'datos' => array_map(fn($k) => round($tot[$k], 2), array_keys($tramosEt)), 'colores' => array_map(fn($k) => $coloresTramo[$k], array_keys($tramosEt))]]];
    $topG = array_slice(array_filter($grupos, fn($g) => $g['total'] - $g['nv'] > 0.005), 0, 10, true);
    if ($topG) {
        $etq = fn($g) => mb_strimwidth($ver === 'unidades' ? ($g['un_nombre'] ?: $g['un']) : $g['nombre'] . ($ver === 'cliente_un' ? ' · ' . ($g['un_nombre'] ?: $g['un']) : ''), 0, 34, '…');
        $res['graficos'][] = ['id' => 'top', 'titulo' => 'Mayor deuda vencida', 'subtitulo' => 'por tramo', 'tipo' => 'horizontalBar', 'formato' => 'moneda', 'ancho' => 6, 'apilado' => true,
            'labels' => array_map($etq, array_values($topG)),
            'series' => array_values(array_map(fn($k) => ['nombre' => $tramosEt[$k], 'datos' => array_map(fn($g) => round($g[$k], 2), array_values($topG)), 'color' => $coloresTramo[$k]],
                array_filter(array_keys($tramosEt), fn($k) => $k !== 'nv')))];
    }

    // ---- Tablas ----
    $res['tablas'][] = salTabla('saldos', ['clientes' => 'Saldos por cliente', 'cliente_un' => 'Saldos por cliente y unidad de negocio', 'unidades' => 'Saldos por unidad de negocio'][$ver],
        $grupos, $tramosEt, $ver, 'moneda', $total);
    if ($enUsd) {
        $gUsd = $agrupar($enUsd, 'fsaldo');
        $t = salTabla('saldos_usd', 'Deuda en dólares', $gUsd, $tramosEt, $ver, 'numero', array_sum(array_column($enUsd, 'fsaldo')));
        $t['subtitulo'] = 'documentos emitidos en dólares · importes en US$';
        $res['tablas'][] = $t;
    }
    return $res;
});

function salNombreCliente(array $partidas, string $c): string {
    foreach ($partidas as $x) if ($x['cliente'] === $c) return $x['nombre'] !== '' ? $x['nombre'] : $c;
    return $c;
}

/** Tabla de saldos por tramo (en pesos: formato moneda; en dólares: número con 2 decimales). */
function salTabla(string $id, string $titulo, array $grupos, array $tramosEt, string $ver, string $formato, float $total): array {
    $filas = [];
    foreach ($grupos as $g) {
        $f = [];
        if ($ver !== 'unidades') { $f['codigo'] = $g['cliente']; $f['nombre'] = $g['nombre']; }
        if ($ver !== 'clientes') { $f['un'] = $g['un']; $f['un_nombre'] = $g['un_nombre']; }
        if ($ver === 'unidades') $f['codigo'] = $g['un'];
        foreach (array_keys($tramosEt) as $k) $f[$k] = round($g[$k], 2);
        $f['vencido'] = round($g['total'] - $g['nv'], 2);
        $f['total'] = round($g['total'], 2);
        $f['pct_venc'] = $g['total'] > 0.005 ? round(max(0, $g['total'] - $g['nv']) * 100 / $g['total'], 1) : null;
        $f['docs'] = count($g['docs']);
        $filas[] = $f;
    }
    $cols = [];
    if ($ver !== 'unidades') { $cols[] = ['clave' => 'codigo', 'titulo' => 'Cliente', 'tipo' => 'codigo']; $cols[] = ['clave' => 'nombre', 'titulo' => 'Nombre']; }
    if ($ver !== 'clientes') { $cols[] = ['clave' => 'un', 'titulo' => 'Unidad', 'tipo' => 'codigo']; $cols[] = ['clave' => 'un_nombre', 'titulo' => 'Unidad de negocio']; }
    $cols[] = ['clave' => 'docs', 'titulo' => 'Docs.', 'tipo' => 'numero', 'ayuda' => 'Documentos abiertos'];
    foreach ($tramosEt as $k => $et) $cols[] = ['clave' => $k, 'titulo' => $et, 'tipo' => $formato, 'total' => true, 'ayuda' => $k === 'nv' ? 'Todavía no venció' : 'Vencido hace ' . mb_strtolower($et)];
    $cols[] = ['clave' => 'vencido', 'titulo' => 'Total vencido', 'tipo' => $formato, 'total' => true, 'destacar' => true];
    $cols[] = ['clave' => 'total', 'titulo' => 'Saldo total', 'tipo' => $formato, 'total' => true, 'destacar' => true, 'ayuda' => 'Negativo: saldo a favor del cliente'];
    $cols[] = ['clave' => 'pct_venc', 'titulo' => '% vencido', 'tipo' => 'porcentaje', 'estilo' => 'barra'];
    $det = $ver === 'cliente_un' ? ['clave' => 'codigo', 'clave2' => 'un', 'titulo' => 'Ver los documentos abiertos'] : ['clave' => 'codigo', 'titulo' => 'Ver los documentos abiertos'];
    return ['id' => $id, 'titulo' => $titulo, 'subtitulo' => count($filas) . ' fila' . (count($filas) === 1 ? '' : 's') . ' · ordenado por deuda vencida',
        'filas' => $filas, 'columnas' => $cols, 'detalle' => $det, 'opciones' => ['paginar' => count($filas) > 25]];
}

/** Panel: documentos abiertos de un cliente, de un cliente en una unidad o de una unidad. */
function salPanelDetalle(array $p): array {
    [$tramosEt, ] = salTramos($p['tramos']);
    $separada = $p['moneda'] === 'separada';
    $usd = $p['tabla'] === 'saldos_usd';
    $ver = $p['ver'];
    $sel = array_values(array_filter(salPartidas($p['fecha'], $p['tramos']), function ($x) use ($p, $ver, $separada, $usd) {
        if ($separada && $x['usd'] !== $usd) return false;
        if ($ver === 'unidades') return $x['un'] === $p['clave'];
        if ($x['cliente'] !== $p['clave']) return false;
        return $ver !== 'cliente_un' || $x['un'] === $p['clave2'];
    }));
    usort($sel, fn($a, $b) => [$a['vence'], $a['numero']] <=> [$b['vence'], $b['numero']]);
    $campo = $usd ? 'fsaldo' : 'saldo';
    $nombresUN = ccNombresCentros('1');
    $res = ['kpis' => [], 'avisos' => [], 'tablas' => []];
    $nomUn = fn($u) => $u === SAL_SIN_UN ? 'Sin unidad de negocio' : ($nombresUN[$u] ?? $u);
    $res['titulo'] = $ver === 'unidades' ? $p['clave'] . ' · ' . $nomUn($p['clave'])
        : $p['clave'] . ' · ' . ($sel[0]['nombre'] ?? '') . ($ver === 'cliente_un' ? ' · ' . $nomUn($p['clave2']) : '');
    $res['subtitulo'] = 'Documentos abiertos al ' . date('d/m/Y') . ' · vencimientos al ' . date('d/m/Y', strtotime($p['fecha'])) . ($usd ? ' · en dólares' : ' · en pesos');
    $tot = array_sum(array_column($sel, $campo));
    $venc = array_sum(array_map(fn($x) => $x[$campo], array_filter($sel, fn($x) => $x['tramo'] !== 'nv')));
    $fmt = fn($v) => $usd ? 'US$ ' . number_format($v, 2, ',', '.') : $v;
    $res['kpis'][] = ['titulo' => 'Saldo', 'valor' => $usd ? $fmt($tot) : round($tot, 2), 'formato' => $usd ? 'texto' : 'moneda', 'detalle' => count(array_unique(array_column($sel, 'asiento'))) . ' documentos abiertos'];
    $res['kpis'][] = ['titulo' => 'Vencido', 'valor' => $usd ? $fmt($venc) : round($venc, 2), 'formato' => $usd ? 'texto' : 'moneda', 'detalle' => abs($tot) > 0.005 ? number_format($venc * 100 / $tot, 1, ',', '.') . ' % del saldo' : ''];
    $maxDias = $sel ? max(array_column($sel, 'dias')) : 0;
    if ($maxDias > 0) $res['kpis'][] = ['titulo' => 'Más antiguo', 'valor' => $maxDias . ' días', 'formato' => 'texto', 'detalle' => 'vencido'];
    if ($ver !== 'clientes' && array_filter($sel, fn($x) => $x['frac'] < 0.999)) {
        $res['avisos'][] = ['tipo' => 'info', 'texto' => 'Algunos documentos tienen líneas de varias unidades de negocio: acá se muestra solo la parte que le corresponde a esta unidad.'];
    }
    $filas = array_map(fn($x) => [
        'tipo' => $x['tipo'], 'numero' => $x['numero'], 'interno' => $x['interno'], 'fecha' => $x['fecha'], 'vence' => $x['vence'],
        'dias' => $x['dias'] > 0 ? $x['dias'] : null, 'tramo' => $tramosEt[$x['tramo']], 'cliente' => $x['cliente'], 'nombre' => $x['nombre'], 'un' => $x['un'],
        'moneda' => $x['moneda'], 'saldo' => round($x[$campo], 2), 'usd' => $x['usd'] && !$usd ? round($x['fsaldo'], 2) : null, 'memo' => $x['memo'],
    ], $sel);
    $cols = [
        ['clave' => 'tipo', 'titulo' => 'Tipo'],
        ['clave' => 'numero', 'titulo' => 'Número', 'tipo' => 'codigo', 'ayuda' => 'Número de factura: letra + punto de venta + número'],
        ['clave' => 'interno', 'titulo' => 'Nº interno', 'tipo' => 'codigo'],
        ['clave' => 'fecha', 'titulo' => 'Fecha', 'tipo' => 'fecha'],
        ['clave' => 'vence', 'titulo' => 'Vencimiento', 'tipo' => 'fecha'],
        ['clave' => 'dias', 'titulo' => 'Días vencido', 'tipo' => 'numero'],
        ['clave' => 'tramo', 'titulo' => 'Tramo'],
    ];
    if ($ver === 'unidades') { $cols[] = ['clave' => 'cliente', 'titulo' => 'Cliente', 'tipo' => 'codigo']; $cols[] = ['clave' => 'nombre', 'titulo' => 'Nombre']; }
    if ($ver === 'clientes') $cols[] = ['clave' => 'un', 'titulo' => 'Unidad', 'tipo' => 'codigo'];
    $cols[] = ['clave' => 'saldo', 'titulo' => $usd ? 'Saldo US$' : 'Saldo', 'tipo' => $usd ? 'numero' : 'moneda', 'total' => true, 'destacar' => true];
    if (!$usd && array_filter($filas, fn($f) => $f['usd'] !== null)) {
        $cols[] = ['clave' => 'moneda', 'titulo' => 'Moneda'];
        $cols[] = ['clave' => 'usd', 'titulo' => 'Saldo en moneda del documento', 'tipo' => 'numero'];
    }
    $cols[] = ['clave' => 'memo', 'titulo' => 'Comentario'];
    $res['tablas'][] = ['id' => 'det_docs', 'titulo' => 'Documentos abiertos', 'filas' => $filas, 'columnas' => $cols, 'opciones' => ['paginar' => count($filas) > 25]];
    if (!$filas) $res['avisos'][] = ['tipo' => 'warning', 'texto' => 'No hay documentos abiertos para esta selección.'];
    return $res;
}
