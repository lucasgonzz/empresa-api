<?php

namespace App\Http\Controllers\Helpers\contabilidad;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Arma el contenido del Excel de la Posición Fiscal (misión iva-posicion-fiscal-pv): qué filas y qué
 * columnas lleva cada hoja. El dibujo del archivo es de `App\Exports\PosicionFiscalExport`.
 *
 * 🔴 Cero queries propias: este helper consume EXCLUSIVAMENTE `PosicionFiscalHelper` (los renglones
 * del Resumen, que son EL MISMO número que muestra la pantalla) y `ContabilidadRepository` (las filas
 * de detalle, que salen de los mismos `query_*` que esos renglones). Por eso el total de cada hoja es,
 * por construcción, el renglón del Resumen: no se recalcula nada, solo se suman las filas que trae la
 * query. Mismo contrato que `PosicionFiscalHelper`: cero `auth()`/sesión, recibe el `$user_id`.
 *
 * Hojas, en orden: Resumen, IVA débito, NC emitidas, IVA crédito, Percepciones IVA y Retenciones IVA.
 * Los importes salen como NÚMERO (nunca texto) para que el contador los pueda sumar.
 */
class PosicionFiscalExcelHelper
{
    /**
     * Nombre de la moneda para una fila: solo `moneda_id = 2` es dólares (convención de
     * `ContabilidadRepository`), todo lo demás es pesos.
     */
    const MONEDA_DOLARES = 2;

    /**
     * Arma las seis hojas del libro.
     *
     * @param  int $user_id Owner dueño del reporte.
     * @param  string $desde Y-m-d, inclusive.
     * @param  string $hasta Y-m-d, inclusive.
     * @param  array $filtros_fiscales Los que entiende `ContabilidadRepository` (`moneda_operacion`, `punto_venta`, `cuit`).
     * @param  array $filtros_info Los que se informan en el Resumen (`moneda`, `punto_venta`, `cuit`).
     * @return array<int, array> Hojas con `titulo`, `filas`, `negrita`, `columnas_importe`, `identificadores` y `fusionar`.
     */
    public static function armar($user_id, $desde, $hasta, $filtros_fiscales, $filtros_info)
    {
        $posicion_iva = PosicionFiscalHelper::posicion_iva($user_id, $desde, $hasta, $filtros_fiscales);

        $debito = ContabilidadRepository::iva_debito_filas($user_id, $desde, $hasta, $filtros_fiscales);
        $notas = ContabilidadRepository::iva_notas_credito_filas($user_id, $desde, $hasta, $filtros_fiscales);
        $credito = ContabilidadRepository::iva_credito_filas($user_id, $desde, $hasta, $filtros_fiscales);
        $percepciones = ContabilidadRepository::percepciones_iva_filas($user_id, $desde, $hasta, $filtros_fiscales);
        $retenciones = ContabilidadRepository::retenciones_iva_filas($user_id, $desde, $hasta, $filtros_fiscales);

        // Con un punto de venta elegido la tabla "por punto de venta" no aparece (sería una sola fila).
        $por_punto_de_venta = isset($filtros_fiscales['punto_venta'])
            ? []
            : ContabilidadRepository::facturado_por_punto_de_venta($user_id, $desde, $hasta, $filtros_fiscales);

        $hay_credito_en_dolares = false;

        foreach ($credito as $fila) {
            if ((int) $fila['moneda_id'] === self::MONEDA_DOLARES) {
                $hay_credito_en_dolares = true;
            }
        }

        return [
            self::hoja_resumen($user_id, $desde, $hasta, $filtros_info, $posicion_iva, $por_punto_de_venta, $hay_credito_en_dolares),
            self::hoja_iva_debito($debito, $desde, $hasta, $filtros_info),
            self::hoja_notas_credito($notas, $desde, $hasta, $filtros_info),
            self::hoja_iva_credito($credito, $desde, $hasta, $filtros_info),
            self::hoja_percepciones($percepciones, $desde, $hasta, $filtros_info),
            self::hoja_retenciones($retenciones, $desde, $hasta, $filtros_info),
        ];
    }

    // =========================================================================================
    // Hojas
    // =========================================================================================

    /**
     * Hoja "Resumen": parámetros elegidos, los renglones de IVA (los mismos de la pantalla), lo
     * facturado, la tabla por punto de venta (solo con "Todos"), avisos y el bloque de IIBB/Ganancias.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_info
     * @param  array $iva Resultado de `PosicionFiscalHelper::posicion_iva()`.
     * @param  array $por_punto_de_venta Resultado de `ContabilidadRepository::facturado_por_punto_de_venta()` (vacío si no corresponde).
     * @param  bool $hay_credito_en_dolares Si alguna compra o gasto del IVA crédito es en dólares.
     * @return array
     */
    private static function hoja_resumen($user_id, $desde, $hasta, $filtros_info, $iva, $por_punto_de_venta, $hay_credito_en_dolares)
    {
        $hoja = self::hoja_vacia('Resumen');

        $hay_punto_de_venta = !is_null($filtros_info['punto_venta']);

        self::fila($hoja, ['Posición fiscal — IVA'], true, [], true);
        self::fila($hoja, ['Desde', $desde]);
        self::fila($hoja, ['Hasta', $hasta]);
        self::fila($hoja, ['Moneda', self::texto_de_moneda($filtros_info['moneda'])]);
        self::fila($hoja, ['Punto de venta', self::texto_de_punto_de_venta($filtros_info)]);
        self::fila($hoja, ['Generado', date('Y-m-d H:i')]);
        self::fila($hoja, []);

        // Renglones de IVA: cada uno con su alcance (de qué universo sale el número).
        self::fila($hoja, ['Renglón', 'Importe', 'Alcance'], true);

        $alcance_pv = 'Del punto de venta elegido';
        $alcance_negocio = $hay_punto_de_venta ? 'De todo el negocio (no depende del punto de venta)' : 'De todo el negocio';

        self::fila($hoja, ['IVA débito', (float) $iva['iva_debito'], $hay_punto_de_venta ? $alcance_pv : $alcance_negocio], false, [1]);
        self::fila($hoja, ['IVA de notas de crédito emitidas', (float) $iva['iva_notas_credito'], $hay_punto_de_venta ? $alcance_pv : $alcance_negocio], false, [1]);
        self::fila($hoja, ['IVA crédito', (float) $iva['iva_credito'], $alcance_negocio], false, [1]);
        self::fila($hoja, ['Percepciones de IVA sufridas', (float) $iva['percepcion_iva_sufrida'], $alcance_negocio], false, [1]);
        self::fila($hoja, ['Retenciones de IVA sufridas', (float) $iva['retencion_iva_sufrida'], $alcance_negocio], false, [1]);

        if ($hay_punto_de_venta) {

            // Con un punto de venta no hay saldo (ver `PosicionFiscalHelper::posicion_iva()`).
            self::fila($hoja, ['IVA débito neto del punto de venta', (float) $iva['debito_neto_punto_venta'], 'IVA débito menos notas de crédito del punto de venta'], true, [1]);

        } else {

            $rotulo_saldo = $iva['tipo'] === 'a_favor' ? 'Saldo a favor' : 'Saldo a pagar';

            self::fila($hoja, [$rotulo_saldo, (float) $iva['saldo'], 'Débito − notas de crédito − crédito − percepciones − retenciones'], true, [1]);
        }

        self::fila($hoja, []);

        // Lo facturado, con o sin IVA.
        self::fila($hoja, ['Total facturado', (float) $iva['total_facturado'], 'Facturas autorizadas, con o sin IVA'], false, [1]);
        self::fila($hoja, ['Total de notas de crédito emitidas', (float) $iva['total_notas_credito'], 'Notas de crédito autorizadas'], false, [1]);
        self::fila($hoja, ['Facturado neto', (float) $iva['facturado_neto'], 'Facturado menos notas de crédito'], true, [1]);
        self::fila($hoja, []);

        // Avisos: solo si corresponden.
        if ((int) $iva['notas_credito_sin_medir'] > 0) {
            self::fila($hoja, ['Aviso: hay '.(int) $iva['notas_credito_sin_medir'].' nota(s) de crédito emitida(s) cuyo IVA todavía no está medido; el IVA de notas de crédito de arriba no las incluye.'], false, [], true);
        }

        if ((int) $iva['comprobantes_sin_iva'] > 0) {
            self::fila($hoja, ['Aviso: hay '.(int) $iva['comprobantes_sin_iva'].' comprobante(s) sin IVA discriminado (por ejemplo facturas C): no suman IVA débito, pero sí están en el total facturado.'], false, [], true);
        }

        if ($filtros_info['moneda'] !== 'consolidado') {
            self::fila($hoja, ['Aviso: se muestran solo las operaciones de la moneda elegida. Lo que se declara es Consolidado.'], false, [], true);
        }

        if ($hay_credito_en_dolares) {
            self::fila($hoja, ['Aviso: hay compras o gastos en dólares; su IVA se informa tal como está cargado, sin convertir a pesos (ver la columna Moneda de la hoja IVA crédito).'], false, [], true);
        }

        // Tabla "Por punto de venta": solo con Todos los puntos de venta.
        if (!$hay_punto_de_venta) {

            self::fila($hoja, []);
            self::fila($hoja, ['Por punto de venta'], true, [], true);
            self::fila($hoja, ['CUIT', 'Punto de venta', 'Comprobantes', 'Total facturado', 'IVA débito', 'Notas de crédito', 'Facturado neto'], true);

            $total_comprobantes = 0;
            $total_facturado = 0.0;
            $total_iva = 0.0;
            $total_notas = 0.0;

            foreach ($por_punto_de_venta as $punto) {

                self::fila($hoja, [
                    self::cuit_con_guiones($punto['cuit']),
                    str_pad((string) $punto['punto_venta'], 4, '0', STR_PAD_LEFT),
                    (int) $punto['comprobantes'],
                    (float) $punto['total_facturado'],
                    (float) $punto['iva_debito'],
                    (float) $punto['total_notas_credito'],
                    (float) $punto['total_facturado'] - (float) $punto['total_notas_credito'],
                ], false, [3, 4, 5, 6]);

                $total_comprobantes += (int) $punto['comprobantes'];
                $total_facturado += (float) $punto['total_facturado'];
                $total_iva += (float) $punto['iva_debito'];
                $total_notas += (float) $punto['total_notas_credito'];
            }

            self::fila($hoja, ['Total', '', $total_comprobantes, $total_facturado, $total_iva, $total_notas, $total_facturado - $total_notas], true, [3, 4, 5, 6]);
        }

        // IIBB y Ganancias: no se filtran ni por moneda ni por punto de venta (el pedido era el IVA).
        $iibb = PosicionFiscalHelper::posicion_iibb($user_id, $desde, $hasta);
        $ganancias = PosicionFiscalHelper::pagos_a_cuenta_ganancias($user_id, $desde, $hasta);

        self::fila($hoja, []);
        self::fila($hoja, ['IIBB y Ganancias del período (no se filtran por moneda ni punto de venta)'], true, [], true);
        self::fila($hoja, ['IIBB determinado', (float) $iibb['iibb_determinado']], false, [1]);
        self::fila($hoja, ['Percepciones de IIBB sufridas', (float) $iibb['percepcion_iibb_sufrida']], false, [1]);
        self::fila($hoja, ['Retenciones de IIBB sufridas', (float) $iibb['retencion_iibb_sufrida']], false, [1]);
        self::fila($hoja, [$iibb['tipo'] === 'a_favor' ? 'Saldo IIBB a favor' : 'Saldo IIBB a pagar', (float) $iibb['saldo']], true, [1]);
        self::fila($hoja, ['Retenciones de Ganancias sufridas (pagos a cuenta)', (float) $ganancias['retencion_ganancias_sufrida']], false, [1]);

        return $hoja;
    }

    /**
     * Hoja "IVA débito": una fila por factura de venta autorizada del período y una fila Total.
     *
     * @param  array $filas De `ContabilidadRepository::iva_debito_filas()`.
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_info
     * @return array
     */
    private static function hoja_iva_debito($filas, $desde, $hasta, $filtros_info)
    {
        $hoja = self::hoja_vacia('IVA débito');
        // CAE y CUIT/DNI del cliente: números largos que tienen que verse completos.
        $hoja['identificadores'] = [6, 9];

        self::fila($hoja, [self::titulo_de_hoja('IVA débito — facturas de venta', $desde, $hasta, $filtros_info)], true, [], true);
        self::fila($hoja, []);
        self::fila($hoja, [
            'Fecha de emisión', 'Tipo', 'Letra', 'Punto de venta', 'Número', 'Comprobante', 'CAE', 'Venta N°', 'Cliente',
            'CUIT/DNI cliente', 'Condición IVA cliente', 'Neto gravado', 'No gravado', 'Exento', 'IVA', 'Total',
            'Moneda de la operación', 'Cotización',
        ], true);

        $neto = 0.0;
        $iva = 0.0;
        $total = 0.0;

        foreach ($filas as $fila) {

            self::fila($hoja, [
                $fila['fecha'],
                (string) $fila['cbte_tipo'],
                (string) $fila['cbte_letra'],
                self::punto_de_venta_texto($fila['punto_venta']),
                (string) $fila['cbte_numero'],
                self::comprobante_texto($fila['punto_venta'], $fila['cbte_numero']),
                (string) $fila['cae'],
                !empty($fila['venta_num']) ? (string) $fila['venta_num'] : (string) $fila['venta_id'],
                self::cliente_texto($fila['cliente']),
                (string) $fila['cuit_cliente'],
                (string) $fila['iva_cliente'],
                $fila['neto_gravado'],
                $fila['no_gravado'],
                $fila['exento'],
                $fila['iva'],
                $fila['total'],
                self::moneda_texto($fila['moneda_id']),
                self::cotizacion($fila['moneda_id'], $fila['cotizacion']),
            ], false, [11, 12, 13, 14, 15, 17]);

            $neto += (float) $fila['neto_gravado'];
            $iva += $fila['iva'];
            $total += $fila['total'];
        }

        self::fila($hoja, ['Total', '', '', '', '', '', '', '', '', '', '', round($neto, 2), '', '', round($iva, 2), round($total, 2)], true, [11, 14, 15]);

        return $hoja;
    }

    /**
     * Hoja "NC emitidas": una fila por nota de crédito autorizada del período y una fila Total.
     *
     * @param  array $filas De `ContabilidadRepository::iva_notas_credito_filas()`.
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_info
     * @return array
     */
    private static function hoja_notas_credito($filas, $desde, $hasta, $filtros_info)
    {
        $hoja = self::hoja_vacia('NC emitidas');
        $hoja['identificadores'] = [6, 10];

        self::fila($hoja, [self::titulo_de_hoja('Notas de crédito emitidas', $desde, $hasta, $filtros_info)], true, [], true);
        self::fila($hoja, []);
        self::fila($hoja, [
            'Fecha de emisión', 'Tipo', 'Letra', 'Punto de venta', 'Número', 'Comprobante', 'CAE', 'Nota de crédito N°',
            'Venta original N°', 'Cliente', 'CUIT/DNI cliente', 'Condición IVA cliente', 'Neto gravado', 'No gravado',
            'Exento', 'IVA', 'Total', 'Moneda de la operación', 'Cotización',
        ], true);

        $neto = 0.0;
        $iva = 0.0;
        $total = 0.0;

        foreach ($filas as $fila) {

            self::fila($hoja, [
                $fila['fecha'],
                (string) $fila['cbte_tipo'],
                (string) $fila['cbte_letra'],
                self::punto_de_venta_texto($fila['punto_venta']),
                (string) $fila['cbte_numero'],
                self::comprobante_texto($fila['punto_venta'], $fila['cbte_numero']),
                (string) $fila['cae'],
                (string) $fila['nota_credito_num'],
                !empty($fila['venta_num']) ? (string) $fila['venta_num'] : (string) $fila['venta_id'],
                self::cliente_texto($fila['cliente']),
                (string) $fila['cuit_cliente'],
                (string) $fila['iva_cliente'],
                $fila['neto_gravado'],
                $fila['no_gravado'],
                $fila['exento'],
                $fila['iva'],
                $fila['total'],
                self::moneda_texto($fila['moneda_id']),
                self::cotizacion($fila['moneda_id'], $fila['cotizacion']),
            ], false, [12, 13, 14, 15, 16, 18]);

            $neto += (float) $fila['neto_gravado'];
            $iva += $fila['iva'];
            $total += $fila['total'];
        }

        self::fila($hoja, ['Total', '', '', '', '', '', '', '', '', '', '', '', round($neto, 2), '', '', round($iva, 2), round($total, 2)], true, [12, 15, 16]);

        return $hoja;
    }

    /**
     * Hoja "IVA crédito": facturas de compra y gastos con IVA, y una fila Total.
     *
     * @param  array $filas De `ContabilidadRepository::iva_credito_filas()`.
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_info
     * @return array
     */
    private static function hoja_iva_credito($filas, $desde, $hasta, $filtros_info)
    {
        $hoja = self::hoja_vacia('IVA crédito');
        $hoja['identificadores'] = [4];

        self::fila($hoja, [self::titulo_de_hoja('IVA crédito — compras y gastos (de todo el negocio, no dependen del punto de venta)', $desde, $hasta, $filtros_info)], true, [], true);
        self::fila($hoja, []);
        self::fila($hoja, ['Origen', 'Fecha', 'Comprobante', 'Proveedor o concepto', 'CUIT', 'Compra/Gasto N°', 'Neto gravado', 'IVA', 'Total', 'Moneda'], true);

        $neto = 0.0;
        $iva = 0.0;
        $total = 0.0;

        foreach ($filas as $fila) {

            self::fila($hoja, [
                $fila['origen'],
                $fila['fecha'],
                (string) $fila['comprobante'],
                (string) $fila['proveedor'],
                (string) $fila['cuit'],
                (string) $fila['numero'],
                $fila['neto'],
                $fila['iva'],
                $fila['total'],
                self::moneda_texto($fila['moneda_id']),
            ], false, [6, 7, 8]);

            $neto += (float) $fila['neto'];
            $iva += $fila['iva'];
            $total += (float) $fila['total'];
        }

        self::fila($hoja, ['Total', '', '', '', '', '', round($neto, 2), round($iva, 2), round($total, 2)], true, [6, 7, 8]);

        return $hoja;
    }

    /**
     * Hoja "Percepciones IVA": una fila por factura de compra con percepción de IVA y una fila Total.
     *
     * @param  array $filas De `ContabilidadRepository::percepciones_iva_filas()`.
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_info
     * @return array
     */
    private static function hoja_percepciones($filas, $desde, $hasta, $filtros_info)
    {
        $hoja = self::hoja_vacia('Percepciones IVA');
        $hoja['identificadores'] = [3];

        self::fila($hoja, [self::titulo_de_hoja('Percepciones de IVA sufridas (de todo el negocio, no dependen del punto de venta)', $desde, $hasta, $filtros_info)], true, [], true);
        self::fila($hoja, []);
        self::fila($hoja, ['Fecha', 'Comprobante', 'Proveedor', 'CUIT', 'Compra N°', 'Percepción IVA', 'Total factura', 'Moneda'], true);

        $percepcion = 0.0;

        foreach ($filas as $fila) {

            self::fila($hoja, [
                $fila['fecha'],
                (string) $fila['comprobante'],
                (string) $fila['proveedor'],
                (string) $fila['cuit'],
                (string) $fila['numero'],
                $fila['percepcion'],
                $fila['total'],
                self::moneda_texto($fila['moneda_id']),
            ], false, [5, 6]);

            $percepcion += $fila['percepcion'];
        }

        self::fila($hoja, ['Total', '', '', '', '', round($percepcion, 2)], true, [5]);

        return $hoja;
    }

    /**
     * Hoja "Retenciones IVA": una fila por certificado de retención de IVA y una fila Total.
     *
     * @param  array $filas De `ContabilidadRepository::retenciones_iva_filas()`.
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_info
     * @return array
     */
    private static function hoja_retenciones($filas, $desde, $hasta, $filtros_info)
    {
        $hoja = self::hoja_vacia('Retenciones IVA');
        $hoja['identificadores'] = [3];

        self::fila($hoja, [self::titulo_de_hoja('Retenciones de IVA sufridas (de todo el negocio, no dependen del punto de venta)', $desde, $hasta, $filtros_info)], true, [], true);
        self::fila($hoja, []);
        self::fila($hoja, ['Fecha', 'Certificado', 'Cliente', 'CUIT cliente', 'Régimen', 'Base imponible', 'Alícuota', 'Importe', 'Moneda'], true);

        $importe = 0.0;

        foreach ($filas as $fila) {

            self::fila($hoja, [
                $fila['fecha'],
                (string) $fila['certificado'],
                (string) $fila['cliente'],
                (string) $fila['cuit_cliente'],
                (string) $fila['regimen'],
                $fila['base_imponible'],
                $fila['alicuota'],
                $fila['importe'],
                self::moneda_texto($fila['moneda_id']),
            ], false, [5, 7]);

            $importe += $fila['importe'];
        }

        self::fila($hoja, ['Total', '', '', '', '', '', '', round($importe, 2)], true, [7]);

        return $hoja;
    }

    // =========================================================================================
    // Construcción de filas y textos
    // =========================================================================================

    /**
     * Hoja nueva, sin filas.
     *
     * @param  string $titulo Nombre de la pestaña.
     * @return array
     */
    private static function hoja_vacia($titulo)
    {
        return ['titulo' => $titulo, 'filas' => [], 'negrita' => [], 'columnas_importe' => [], 'fusionar' => [], 'identificadores' => []];
    }

    /**
     * Agrega una fila a la hoja y registra su formato.
     *
     * @param  array $hoja Hoja que se está armando (por referencia).
     * @param  array $celdas Valores de la fila (string, int, float o null).
     * @param  bool $negrita La fila va en negrita.
     * @param  int[] $columnas_importe Columnas (desde 0) con formato de importe `#,##0.00` (se aplica a la columna entera de la hoja).
     * @param  bool $fusionar El texto de la primera celda se fusiona a lo ancho (títulos y avisos).
     * @return void
     */
    private static function fila(&$hoja, $celdas, $negrita = false, $columnas_importe = [], $fusionar = false)
    {
        $hoja['filas'][] = $celdas;

        $numero_fila = count($hoja['filas']);

        if ($negrita) {
            $hoja['negrita'][] = $numero_fila;
        }

        if ($fusionar) {
            $hoja['fusionar'][] = $numero_fila;
        }

        // El formato de importe es de la COLUMNA entera (no de cada celda): se anota la letra una vez.
        foreach ($columnas_importe as $columna) {
            $hoja['columnas_importe'][Coordinate::stringFromColumnIndex($columna + 1)] = Coordinate::stringFromColumnIndex($columna + 1);
        }
    }

    /**
     * Título de una hoja de detalle: qué es, el rango, la moneda y el punto de venta.
     *
     * @param  string $nombre
     * @param  string $desde
     * @param  string $hasta
     * @param  array $filtros_info
     * @return string
     */
    private static function titulo_de_hoja($nombre, $desde, $hasta, $filtros_info)
    {
        return $nombre.' · del '.$desde.' al '.$hasta.' · '.self::texto_de_moneda($filtros_info['moneda']).' · Punto de venta: '.self::texto_de_punto_de_venta($filtros_info);
    }

    /**
     * Texto de la moneda elegida, con su alcance.
     *
     * @param  string $moneda `pesos` | `dolares` | `consolidado`.
     * @return string
     */
    private static function texto_de_moneda($moneda)
    {
        if ($moneda === 'pesos') {
            return 'Pesos — sólo operaciones en pesos';
        }

        if ($moneda === 'dolares') {
            return 'Dólares — sólo operaciones en dólares, importes en pesos como se declararon';
        }

        return 'Consolidado — todas las operaciones';
    }

    /**
     * Texto del punto de venta elegido: `Todos` o `0007 — CUIT 20-11111111-2`.
     *
     * @param  array $filtros_info
     * @return string
     */
    private static function texto_de_punto_de_venta($filtros_info)
    {
        if (is_null($filtros_info['punto_venta'])) {
            return 'Todos';
        }

        $texto = str_pad((string) $filtros_info['punto_venta'], 4, '0', STR_PAD_LEFT);

        if (!is_null($filtros_info['cuit'])) {
            $texto .= ' — CUIT '.self::cuit_con_guiones($filtros_info['cuit']);
        }

        return $texto;
    }

    /**
     * CUIT de 11 dígitos con guiones (`20-11111111-2`). Si no tiene 11 dígitos lo deja como viene.
     *
     * @param  string|null $cuit
     * @return string
     */
    private static function cuit_con_guiones($cuit)
    {
        $digitos = preg_replace('/\D/', '', (string) $cuit);

        if (strlen($digitos) !== 11) {
            return (string) $cuit;
        }

        return substr($digitos, 0, 2).'-'.substr($digitos, 2, 8).'-'.substr($digitos, 10, 1);
    }

    /**
     * Punto de venta con ceros a la izquierda (`0007`).
     *
     * @param  mixed $punto_venta
     * @return string
     */
    private static function punto_de_venta_texto($punto_venta)
    {
        return str_pad((string) (int) $punto_venta, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Número de comprobante en el formato de ARCA (`0007-00000123`).
     *
     * @param  mixed $punto_venta
     * @param  mixed $numero
     * @return string
     */
    private static function comprobante_texto($punto_venta, $numero)
    {
        return self::punto_de_venta_texto($punto_venta).'-'.str_pad((string) (int) $numero, 8, '0', STR_PAD_LEFT);
    }

    /**
     * Nombre del cliente de la fila, o "Consumidor final" si la venta no tenía cliente.
     *
     * @param  string|null $cliente
     * @return string
     */
    private static function cliente_texto($cliente)
    {
        return (is_null($cliente) || trim((string) $cliente) === '') ? 'Consumidor final' : (string) $cliente;
    }

    /**
     * Nombre de la moneda de una fila: solo `moneda_id = 2` es dólares.
     *
     * @param  mixed $moneda_id
     * @return string
     */
    private static function moneda_texto($moneda_id)
    {
        return (int) $moneda_id === self::MONEDA_DOLARES ? 'Dólares' : 'Pesos';
    }

    /**
     * Cotización de la operación: solo se informa en las operaciones en dólares.
     *
     * @param  mixed $moneda_id
     * @param  mixed $valor_dolar
     * @return float|null
     */
    private static function cotizacion($moneda_id, $valor_dolar)
    {
        if ((int) $moneda_id !== self::MONEDA_DOLARES || is_null($valor_dolar)) {
            return null;
        }

        return (float) $valor_dolar;
    }
}
