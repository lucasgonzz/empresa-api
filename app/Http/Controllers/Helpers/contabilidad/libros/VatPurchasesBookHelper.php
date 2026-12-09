<?php

namespace App\Http\Controllers\Helpers\contabilidad\libros;

use App\Http\Controllers\Helpers\contabilidad\asientos\PaymentRowsResolver;
use App\Models\AccountingVatBookDocument;
use Illuminate\Support\Facades\DB;

/**
 * Libro IVA Compras del mes (mision contabilidad-libros-cierre, b2).
 *
 * Lista las facturas de compra (con IVA cargado) y los gastos con IVA del mes, con la misma fecha que usa su
 * asiento. Una factura de compra guarda su numero como texto libre y un gasto no guarda ningun dato del
 * comprobante: lo que falta se PROPONE (letra, punto de venta y numero salen del texto; el vendedor, de la
 * factura o del proveedor) y se completa en `accounting_vat_book_documents`. Un comprobante al que le falta
 * algun dato queda `incompleto`: el libro lo muestra y el TXT se bloquea hasta completarlo.
 *
 * Una factura B o C no da credito fiscal: lleva cero alicuotas y su IVA cargado NO cuenta en el libro (si el
 * mayor lo asento, el cuadre lo avisa).
 */
class VatPurchasesBookHelper
{
    /** Tipo de comprobante de ARCA por letra de factura. */
    const TYPE_OF_LETTER = ['A' => 1, 'B' => 6, 'C' => 11, 'M' => 51];

    /** Letra de cada tipo de comprobante de ARCA (facturas, notas de debito y de credito). */
    const LETTER_OF_TYPE = [1 => 'A', 2 => 'A', 3 => 'A', 6 => 'B', 7 => 'B', 8 => 'B', 11 => 'C', 12 => 'C', 13 => 'C', 51 => 'M', 52 => 'M', 53 => 'M'];

    /** Id de alicuota de ARCA por porcentaje de la tabla `ivas`. */
    const RATE_ID_OF_PERCENTAGE = ['27' => 6, '21' => 5, '10.5' => 4, '5' => 8, '2.5' => 9, '0' => 3];

    /** Alicuota con la que se deduce el neto de un gasto cuando el usuario no lo carga (21%). */
    const DEFAULT_EXPENSE_RATE_ID = 5;

    /** Alicuotas validas para el neto de un gasto, por id de ARCA, con su porcentaje. */
    const PERCENTAGE_OF_RATE_ID = [3 => 0.0, 4 => 10.5, 5 => 21.0, 6 => 27.0, 8 => 5.0, 9 => 2.5];

    /** Origenes que admite el libro. */
    const SOURCE_TYPES = ['provider_order_afip_tickets', 'expenses'];

    /**
     * Libro completo del mes: renglones, excluidos, totales y cuadre contra el mayor.
     *
     * @param int $owner_id
     * @param string $month  'AAAA-MM'.
     * @return array  mes, models, totals, iva_libro, iva_mayor, percepciones, diferencia, cuadra, detalle.
     */
    public static function book($owner_id, $month)
    {
        list($from, $to) = VatSalesBookHelper::month_range($month);

        $all = self::rows($owner_id, $from, $to);

        $rows = [];
        $excluded = [];

        foreach ($all as $row) {

            if ($row['excluded']) {
                $excluded[] = $row;
            } else {
                $rows[] = $row;
            }
        }

        $reconciliation = VatBookReconciliationHelper::purchases($owner_id, $from, $to, $rows, $excluded);

        return array_merge([
            'mes'    => substr($from, 0, 7),
            'models' => $rows,
            'totals' => self::totals($rows),
        ], $reconciliation);
    }

    /**
     * Renglones del mes (incluidos los excluidos, marcados), ordenados por fecha, tipo, punto de venta y numero.
     *
     * @param int $owner_id
     * @param string $from
     * @param string $to
     * @return array
     */
    public static function rows($owner_id, $from, $to)
    {
        $documents = [];

        foreach (AccountingVatBookDocument::where('user_id', $owner_id)->get() as $document) {
            $documents[$document->source_type.':'.$document->source_id] = $document;
        }

        $rows = array_merge(
            self::ticket_rows($owner_id, $from, $to, $documents),
            self::expense_rows($owner_id, $from, $to, $documents)
        );

        usort($rows, function ($a, $b) {
            return strcmp(
                $a['fecha'].sprintf('%05d%05d%012d', $a['cbte_tipo'], $a['punto_venta'], $a['cbte_numero']).$a['source_type'].sprintf('%012d', $a['source_id']),
                $b['fecha'].sprintf('%05d%05d%012d', $b['cbte_tipo'], $b['punto_venta'], $b['cbte_numero']).$b['source_type'].sprintf('%012d', $b['source_id'])
            );
        });

        return $rows;
    }

    /**
     * Renglones de las facturas de compra del mes.
     *
     * @param int $owner_id
     * @param string $from
     * @param string $to
     * @param array $documents  Datos fiscales cargados, por 'tipo:id'.
     * @return array
     */
    protected static function ticket_rows($owner_id, $from, $to, array $documents)
    {
        // La fecha de la factura es la del asiento: la de emision y, si falta, la de creacion.
        $date_sql = "CASE WHEN LENGTH(t.issued_at) >= 10 THEN LEFT(t.issued_at, 10) ELSE LEFT(t.created_at, 10) END";

        $tickets = DB::table('provider_order_afip_tickets as t')
            ->join('provider_orders as o', 'o.id', '=', 't.provider_order_id')
            ->where('o.user_id', $owner_id)
            ->whereNotNull('t.total_iva')
            ->whereRaw($date_sql.' >= ?', [$from])
            ->whereRaw($date_sql.' <= ?', [$to])
            ->get(['t.*', 'o.provider_id as order_provider_id', 'o.moneda_id as order_moneda_id']);

        if ($tickets->count() === 0) {
            return [];
        }

        $ids = $tickets->pluck('id')->all();

        // Filas de IVA de cada factura, con el porcentaje de la tabla `ivas`.
        $rate_rows = [];

        foreach (DB::table('provider_order_afip_ticket_ivas as r')
            ->leftJoin('ivas as i', 'i.id', '=', 'r.iva_id')
            ->whereIn('r.provider_order_afip_ticket_id', $ids)
            ->orderBy('r.id')
            ->get(['r.provider_order_afip_ticket_id', 'r.neto', 'r.iva_importe', 'i.percentage']) as $rate_row) {
            $rate_rows[(int) $rate_row->provider_order_afip_ticket_id][] = $rate_row;
        }

        $providers = self::providers($tickets->pluck('order_provider_id')->all());
        $rows = [];

        foreach ($tickets as $ticket) {

            $date = PaymentRowsResolver::date_of($ticket->issued_at, $ticket->created_at);
            $rate = PaymentRowsResolver::document_rate($ticket->order_moneda_id, null, $owner_id, $date);
            $document = isset($documents['provider_order_afip_tickets:'.$ticket->id]) ? $documents['provider_order_afip_tickets:'.$ticket->id] : null;
            $provider = isset($providers[(int) $ticket->order_provider_id]) ? $providers[(int) $ticket->order_provider_id] : null;

            $rows[] = self::ticket_row($ticket, $date, $rate, isset($rate_rows[(int) $ticket->id]) ? $rate_rows[(int) $ticket->id] : [], $document, $provider);
        }

        return $rows;
    }

    /**
     * Renglon de una factura de compra.
     *
     * @param object $ticket
     * @param string $date
     * @param float|null $rate  Cotizacion a pesos (null si esta en dolares y no hay ninguna registrada).
     * @param array $rate_rows  Filas de IVA de la factura.
     * @param \App\Models\AccountingVatBookDocument|null $document
     * @param object|null $provider  Proveedor de la compra con su condicion de IVA.
     * @return array
     */
    protected static function ticket_row($ticket, $date, $rate, array $rate_rows, $document, $provider)
    {
        $problems = [];

        if (is_null($rate)) {
            $problems[] = 'La factura está en dólares y no hay una cotización del dólar registrada a su fecha';
            $rate = 1.0;
        }

        // Importes por alicuota, en pesos.
        $rates = [];
        $taxed_net = 0.0;
        $exempt = 0.0;
        $not_taxed = 0.0;
        $iva_rows = 0.0;

        foreach ($rate_rows as $rate_row) {

            $net = round((float) $rate_row->neto * $rate, 2);
            $vat = round((float) $rate_row->iva_importe * $rate, 2);
            $percentage = (string) $rate_row->percentage;

            if ($percentage === 'Exento') {
                $exempt += $net;
            } elseif ($percentage === 'No Gravado') {
                $not_taxed += $net;
            } elseif (is_numeric($percentage) && isset(self::RATE_ID_OF_PERCENTAGE[(string) (float) $percentage])) {

                $code = VatBookTxtWriter::rate_code(self::RATE_ID_OF_PERCENTAGE[(string) (float) $percentage]);

                if (!isset($rates[$code])) {
                    $rates[$code] = ['codigo' => $code, 'neto' => 0.0, 'iva' => 0.0];
                }

                $rates[$code]['neto'] += $net;
                $rates[$code]['iva'] += $vat;
                $taxed_net += $net;
                $iva_rows += $vat;

            } else {
                $problems[] = 'La alícuota '.($percentage === '' ? 'sin definir' : $percentage.'%').' no existe en ARCA';
            }
        }

        $total = round((float) $ticket->total * $rate, 2);
        $iva = round((float) $ticket->total_iva * $rate, 2);
        $perception_iva = round((float) $ticket->percepcion_iva * $rate, 2);
        $perception_iibb = round((float) $ticket->percepcion_iibb * $rate, 2);

        if (abs($iva_rows - $iva) >= 0.01) {
            $problems[] = 'El desglose por alícuota no suma el IVA total';
        }

        // Lo que sobra del total una vez descontado todo lo informado: sin alicuotas, es importe no gravado; con
        // alicuotas, son otros tributos.
        $remainder = round($total - ($taxed_net + $iva_rows + $exempt + $not_taxed + $perception_iva + $perception_iibb), 2);
        $other_taxes = 0.0;

        if ($remainder >= 0.01) {

            if (count($rates) === 0 && $exempt < 0.005 && $not_taxed < 0.005) {
                $not_taxed = $remainder;
            } else {
                $other_taxes = $remainder;
            }

        } elseif ($remainder <= -0.01) {
            $problems[] = 'Los importes no suman el total';
        }

        // Comprobante: lo que cargo el usuario manda sobre lo que se deduce del texto de la factura.
        $parsed = PurchaseDocumentParser::parse($ticket->code);
        $type = !is_null($document) && !empty($document->cbte_tipo) ? (int) $document->cbte_tipo : null;
        $letter = is_null($type) ? (is_null($parsed) ? null : $parsed['letter']) : (isset(self::LETTER_OF_TYPE[$type]) ? self::LETTER_OF_TYPE[$type] : null);

        if (is_null($type) && is_null($letter) && !is_null($provider)) {
            $letter = self::letter_of_condition($provider->condition_name);
        }

        if (is_null($type) && !is_null($letter)) {
            $type = self::TYPE_OF_LETTER[$letter];
        }

        $point_of_sale = !is_null($document) && !is_null($document->punto_venta) ? (int) $document->punto_venta : (is_null($parsed) ? null : $parsed['point_of_sale']);
        $number = !is_null($document) && !is_null($document->cbte_numero) ? (int) $document->cbte_numero : (is_null($parsed) ? null : $parsed['number']);

        $doc_number = !is_null($document) && !empty($document->doc_numero) ? $document->doc_numero : (!empty($ticket->emisor_cuit) ? $ticket->emisor_cuit : (is_null($provider) ? '' : $provider->cuit));
        $name = !is_null($document) && !empty($document->denominacion) ? $document->denominacion : (!empty($ticket->emisor_razon_social) ? $ticket->emisor_razon_social : (is_null($provider) ? '' : $provider->name));

        if (is_null($type)) {
            $problems[] = 'Falta el tipo de comprobante (la letra de la factura)';
        }

        if (is_null($point_of_sale) || is_null($number)) {
            $problems[] = 'Falta el punto de venta y el número del comprobante';
        }

        list($doc_type, $doc_digits) = self::document_of($doc_number, !is_null($document) && !empty($document->doc_tipo) ? (int) $document->doc_tipo : null);

        if (is_null($doc_type)) {
            $problems[] = 'Falta el CUIT del proveedor';
        }

        if (trim((string) $name) === '') {
            $problems[] = 'Falta la denominación del proveedor';
        }

        return self::build_row([
            'source_type' => 'provider_order_afip_tickets',
            'source_id'   => (int) $ticket->id,
            'date'        => $date,
            'type'        => $type,
            'letter'      => $letter,
            'pos'         => $point_of_sale,
            'number'      => $number,
            'doc_type'    => $doc_type,
            'doc_number'  => $doc_digits,
            'name'        => trim((string) $name),
            'rates'       => $rates,
            'exempt'      => $exempt,
            'not_taxed'   => $not_taxed,
            'perception_iva'  => $perception_iva,
            'perception_iibb' => $perception_iibb,
            'other_taxes' => $other_taxes,
            'total'       => $total,
            'iva'         => $iva,
            'excluded'    => !is_null($document) && (int) $document->excluded === 1,
            'problems'    => $problems,
        ]);
    }

    /**
     * Renglones de los gastos con IVA del mes.
     *
     * @param int $owner_id
     * @param string $from
     * @param string $to
     * @param array $documents
     * @return array
     */
    protected static function expense_rows($owner_id, $from, $to, array $documents)
    {
        $expenses = DB::table('expenses')
            ->where('user_id', $owner_id)
            ->where('importe_iva', '>', 0)
            ->whereRaw('LEFT(created_at, 10) >= ?', [$from])
            ->whereRaw('LEFT(created_at, 10) <= ?', [$to])
            ->get();

        $rows = [];

        foreach ($expenses as $expense) {

            $date = PaymentRowsResolver::date_of($expense->created_at);
            $rate = PaymentRowsResolver::document_rate($expense->moneda_id, null, $owner_id, $date);
            $document = isset($documents['expenses:'.$expense->id]) ? $documents['expenses:'.$expense->id] : null;
            $problems = [];

            if (is_null($rate)) {
                $problems[] = 'El gasto está en dólares y no hay una cotización del dólar registrada a su fecha';
                $rate = 1.0;
            }

            $total = round((float) $expense->amount * $rate, 2);
            $iva = round((float) $expense->importe_iva * $rate, 2);

            // Desglose: el que cargo el usuario o, si no, el neto que sale de dividir el IVA por el 21%.
            $rate_id = !is_null($document) && !empty($document->vat_rate_code) ? (int) $document->vat_rate_code : self::DEFAULT_EXPENSE_RATE_ID;

            if (!isset(self::PERCENTAGE_OF_RATE_ID[$rate_id])) {
                $problems[] = 'La alícuota '.$rate_id.' no existe en ARCA';
                $rate_id = self::DEFAULT_EXPENSE_RATE_ID;
            }

            $percentage = self::PERCENTAGE_OF_RATE_ID[$rate_id];

            if (!is_null($document) && !is_null($document->net_amount)) {
                $net = round((float) $document->net_amount * $rate, 2);
            } else {
                $net = $percentage > 0 ? round($iva / ($percentage / 100), 2) : round($total - $iva, 2);
            }

            $remainder = round($total - $net - $iva, 2);
            $not_taxed = 0.0;

            if ($remainder >= 0.01) {
                $not_taxed = $remainder;
            } elseif ($remainder <= -0.01) {
                $problems[] = 'Los importes no suman el total';
            }

            $type = !is_null($document) && !empty($document->cbte_tipo) ? (int) $document->cbte_tipo : null;
            $letter = is_null($type) ? null : (isset(self::LETTER_OF_TYPE[$type]) ? self::LETTER_OF_TYPE[$type] : null);

            list($doc_type, $doc_digits) = self::document_of(is_null($document) ? '' : $document->doc_numero, !is_null($document) && !empty($document->doc_tipo) ? (int) $document->doc_tipo : null);

            $name = is_null($document) ? '' : trim((string) $document->denominacion);
            $point_of_sale = is_null($document) || is_null($document->punto_venta) ? null : (int) $document->punto_venta;
            $number = is_null($document) || is_null($document->cbte_numero) ? null : (int) $document->cbte_numero;

            if (is_null($type) || is_null($point_of_sale) || is_null($number) || is_null($doc_type) || $name === '') {
                $problems[] = 'Faltan los datos del comprobante del gasto (tipo, punto de venta, número, CUIT y nombre del vendedor)';
            }

            $rows[] = self::build_row([
                'source_type' => 'expenses',
                'source_id'   => (int) $expense->id,
                'date'        => $date,
                'type'        => $type,
                'letter'      => $letter,
                'pos'         => $point_of_sale,
                'number'      => $number,
                'doc_type'    => $doc_type,
                'doc_number'  => $doc_digits,
                'name'        => $name,
                'rates'       => [['codigo' => VatBookTxtWriter::rate_code($rate_id), 'neto' => $net, 'iva' => $iva]],
                'exempt'      => 0.0,
                'not_taxed'   => $not_taxed,
                'perception_iva'  => 0.0,
                'perception_iibb' => 0.0,
                'other_taxes' => 0.0,
                'total'       => $total,
                'iva'         => $iva,
                'excluded'    => !is_null($document) && (int) $document->excluded === 1,
                'problems'    => $problems,
            ]);
        }

        return $rows;
    }

    /**
     * Arma el renglon final del libro: una B o C no informa alicuotas ni da credito fiscal; una A o M si.
     *
     * @param array $data  Datos ya resueltos del comprobante.
     * @return array
     */
    protected static function build_row(array $data)
    {
        $gives_credit = in_array($data['letter'], ['A', 'M'], true);

        $rates = [];

        foreach ($data['rates'] as $rate) {
            $rates[] = ['codigo' => $rate['codigo'], 'neto' => round($rate['neto'], 2), 'iva' => round($rate['iva'], 2)];
        }

        usort($rates, function ($a, $b) {
            return strcmp($a['codigo'], $b['codigo']);
        });

        // Los problemas de un comprobante excluido no importan: no va al libro ni al TXT.
        $problems = $data['excluded'] ? [] : array_values(array_unique($data['problems']));

        $credit = 0.0;

        foreach ($rates as $rate) {
            $credit += $rate['iva'];
        }

        return [
            'source_type'       => $data['source_type'],
            'source_id'         => $data['source_id'],
            'fecha'             => $data['date'],
            'letra'             => $data['letter'],
            'cbte_tipo'         => is_null($data['type']) ? 0 : (int) $data['type'],
            'punto_venta'       => is_null($data['pos']) ? 0 : (int) $data['pos'],
            'cbte_numero'       => is_null($data['number']) ? 0 : (int) $data['number'],
            'doc_tipo'          => is_null($data['doc_type']) ? 80 : (int) $data['doc_type'],
            'doc_numero'        => (string) $data['doc_number'],
            'denominacion'      => $data['name'],
            'alicuotas'         => $gives_credit ? $rates : [],
            'exento'            => round($data['exempt'], 2),
            'no_gravado'        => round($data['not_taxed'], 2),
            'percepcion_iva'    => round($data['perception_iva'], 2),
            'percepcion_iibb'   => round($data['perception_iibb'], 2),
            'otros_tributos'    => round($data['other_taxes'], 2),
            'total'             => round($data['total'], 2),
            'iva'               => round($data['iva'], 2),
            'credito_fiscal'    => $gives_credit ? round($credit, 2) : 0.0,
            'excluded'          => (bool) $data['excluded'],
            'incompleto'        => count($problems) > 0,
            'motivo_incompleto' => count($problems) > 0 ? implode('. ', $problems) : null,
        ];
    }

    /**
     * Tipo y numero de documento del vendedor: CUIT de 11 digitos (80) o DNI de 7 u 8 (96).
     *
     * @param string|null $value  Lo que esta cargado (con o sin guiones).
     * @param int|null $forced_type  Tipo que eligio el usuario, si lo eligio.
     * @return array  [tipo|null, digitos].
     */
    protected static function document_of($value, $forced_type)
    {
        $digits = preg_replace('/\D+/', '', (string) $value);

        if (strlen($digits) === 11) {
            return [!is_null($forced_type) ? $forced_type : 80, $digits];
        }

        if (strlen($digits) === 7 || strlen($digits) === 8) {
            return [96, $digits];
        }

        return [null, $digits];
    }

    /**
     * Letra que emite un proveedor segun su condicion frente al IVA: A para el responsable inscripto, C para el
     * monotributista y el exento. Si no se sabe, null.
     *
     * @param string|null $condition_name
     * @return string|null
     */
    protected static function letter_of_condition($condition_name)
    {
        $name = mb_strtolower(trim((string) $condition_name));

        if ($name === 'responsable inscripto') {
            return 'A';
        }

        if ($name === 'monotributista' || $name === 'exento') {
            return 'C';
        }

        return null;
    }

    /**
     * Proveedores de las facturas con su CUIT, nombre y condicion de IVA.
     *
     * @param array $ids
     * @return array  id => objeto (cuit, name, condition_name).
     */
    protected static function providers(array $ids)
    {
        $ids = array_values(array_unique(array_filter($ids)));

        if (count($ids) === 0) {
            return [];
        }

        $map = [];

        foreach (DB::table('providers as p')
            ->leftJoin('iva_conditions as c', 'c.id', '=', 'p.iva_condition_id')
            ->whereIn('p.id', $ids)
            ->get(['p.id', 'p.cuit', 'p.name', 'c.name as condition_name']) as $provider) {
            $map[(int) $provider->id] = $provider;
        }

        return $map;
    }

    /**
     * Totales del libro (con los comprobantes que van al libro).
     *
     * @param array $rows
     * @return array
     */
    public static function totals(array $rows)
    {
        $by_code = [];
        $totals = ['exento' => 0.0, 'no_gravado' => 0.0, 'total' => 0.0, 'iva' => 0.0, 'credito_fiscal' => 0.0, 'percepcion_iva' => 0.0, 'percepcion_iibb' => 0.0, 'otros_tributos' => 0.0];

        foreach ($rows as $row) {

            foreach ($row['alicuotas'] as $rate) {

                if (!isset($by_code[$rate['codigo']])) {
                    $by_code[$rate['codigo']] = ['codigo' => $rate['codigo'], 'neto' => 0.0, 'iva' => 0.0];
                }

                $by_code[$rate['codigo']]['neto'] += $rate['neto'];
                $by_code[$rate['codigo']]['iva'] += $rate['iva'];
            }

            foreach (array_keys($totals) as $key) {
                $totals[$key] += $row[$key];
            }
        }

        ksort($by_code);

        $rates = [];

        foreach ($by_code as $rate) {
            $rates[] = ['codigo' => $rate['codigo'], 'neto' => round($rate['neto'], 2), 'iva' => round($rate['iva'], 2)];
        }

        return array_merge(['alicuotas' => $rates], array_map(function ($value) {
            return round($value, 2);
        }, $totals));
    }

    /**
     * Guarda los datos fiscales de un comprobante (o lo saca del libro). Solo se pisan las claves que vienen en
     * `$data`; el resto de la fila queda como estaba.
     *
     * @param int $owner_id
     * @param int|null $employee_id  Quien lo carga.
     * @param array $data  source_type, source_id y, opcionales, cbte_tipo, punto_venta, cbte_numero, doc_tipo, doc_numero,
     *                     denominacion, net_amount, vat_rate_code, excluded.
     * @return \App\Models\AccountingVatBookDocument
     *
     * @throws \DomainException  422 si el origen no es valido; 404 si el comprobante no es del dueño.
     */
    public static function save_document($owner_id, $employee_id, array $data)
    {
        $source_type = isset($data['source_type']) ? (string) $data['source_type'] : '';
        $source_id = isset($data['source_id']) ? (int) $data['source_id'] : 0;

        if (!in_array($source_type, self::SOURCE_TYPES, true) || $source_id <= 0) {
            throw new \DomainException('Elegí el comprobante del libro de compras.', 422);
        }

        if ($source_type === 'expenses') {
            $exists = DB::table('expenses')->where('id', $source_id)->where('user_id', $owner_id)->exists();
        } else {
            $exists = DB::table('provider_order_afip_tickets as t')
                ->join('provider_orders as o', 'o.id', '=', 't.provider_order_id')
                ->where('t.id', $source_id)
                ->where('o.user_id', $owner_id)
                ->exists();
        }

        if (!$exists) {
            throw new \DomainException('No encontramos el comprobante.', 404);
        }

        $document = AccountingVatBookDocument::firstOrNew(['user_id' => $owner_id, 'source_type' => $source_type, 'source_id' => $source_id]);

        $numeric = ['cbte_tipo', 'punto_venta', 'cbte_numero', 'doc_tipo', 'vat_rate_code'];

        foreach ($numeric as $field) {

            if (array_key_exists($field, $data)) {
                $document->{$field} = (is_null($data[$field]) || $data[$field] === '') ? null : (int) $data[$field];
            }
        }

        if (array_key_exists('doc_numero', $data)) {
            $digits = preg_replace('/\D+/', '', (string) $data['doc_numero']);
            $document->doc_numero = $digits === '' ? null : substr($digits, 0, 20);
        }

        if (array_key_exists('denominacion', $data)) {
            $name = trim((string) $data['denominacion']);
            $document->denominacion = $name === '' ? null : mb_substr($name, 0, 120);
        }

        if (array_key_exists('net_amount', $data)) {
            $document->net_amount = (is_null($data['net_amount']) || $data['net_amount'] === '') ? null : round((float) $data['net_amount'], 2);
        }

        if (array_key_exists('excluded', $data)) {
            $document->excluded = $data['excluded'] ? 1 : 0;
        }

        $document->employee_id = $employee_id;
        $document->save();

        return $document;
    }
}
