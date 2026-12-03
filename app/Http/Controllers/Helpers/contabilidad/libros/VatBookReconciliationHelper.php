<?php

namespace App\Http\Controllers\Helpers\contabilidad\libros;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingProcessor;
use App\Http\Controllers\Helpers\contabilidad\asientos\ChartOfAccountsHelper;
use App\Http\Controllers\Helpers\contabilidad\estados\LedgerBalanceQuery;
use Illuminate\Support\Facades\DB;

/**
 * Cuadre de los libros de IVA contra el mayor (mision contabilidad-libros-cierre, b2). UNA SOLA FUENTE: el IVA
 * del libro (que sale de los comprobantes) se compara con el movimiento del mes de la cuenta de IVA debito o
 * credito fiscal. Si no coincide al centavo la respuesta trae `cuadra = false` y el `detalle` que explica la
 * diferencia comprobante por comprobante, para que la pantalla lo muestre.
 *
 * Motivos del detalle: `asientos_manuales` (renglones de asientos cargados a mano), `sin_asiento` (el
 * comprobante no tiene asiento: es anterior a la activacion o todavia no se proceso), `importe_distinto` (el
 * asiento no tiene el mismo IVA que el libro), `excluido` (el usuario lo saco del libro de compras),
 * `ajuste_periodo_cerrado` (un asiento de un comprobante que cayo en este mes por una edicion de un periodo
 * cerrado) y `asiento_sin_comprobante` (hay un asiento y el libro no tiene su comprobante).
 */
class VatBookReconciliationHelper
{
    /** Tolerancia de comparacion de importes (medio centavo). */
    const EPSILON = 0.005;

    /**
     * Cuadre del libro de ventas con la cuenta de IVA debito fiscal.
     *
     * @param int $owner_id
     * @param string $from  'Y-m-d'
     * @param string $to  'Y-m-d'
     * @param array $rows  Renglones del libro de ventas.
     * @return array  iva_libro, iva_mayor, diferencia, cuadra, detalle.
     */
    public static function sales($owner_id, $from, $to, array $rows)
    {
        AccountingProcessor::process_pending($owner_id);

        $account_id = ChartOfAccountsHelper::account_for($owner_id, 'vat_output');

        // Movimiento del mes de IVA debito fiscal: haber menos debe.
        $nets = self::nets_by_document($owner_id, $from, $to, [$account_id], -1);

        $iva_libro = 0.0;
        $documents = [];

        foreach ($rows as $row) {
            $iva_libro += $row['iva'];
            $documents[] = ['source_type' => $row['source_type'], 'source_id' => $row['source_id'], 'libro' => $row['iva'], 'excluded' => false];
        }

        $detail = self::detail($owner_id, $documents, $nets[$account_id], 'ventas');

        $iva_mayor = self::total_of($nets[$account_id]);

        return self::result($iva_libro, $iva_mayor, $detail);
    }

    /**
     * Cuadre del libro de compras con IVA credito fiscal y con las percepciones de IVA e IIBB.
     *
     * @param int $owner_id
     * @param string $from
     * @param string $to
     * @param array $rows  Renglones del libro de compras (los que van al libro).
     * @param array $excluded_rows  Renglones que el usuario saco del libro.
     * @return array  iva_libro, iva_mayor, percepcion_iva_libro/mayor, percepcion_iibb_libro/mayor, diferencia, cuadra, detalle.
     */
    public static function purchases($owner_id, $from, $to, array $rows, array $excluded_rows)
    {
        AccountingProcessor::process_pending($owner_id);

        $vat = ChartOfAccountsHelper::account_for($owner_id, 'vat_input');
        $vat_perceptions = ChartOfAccountsHelper::account_for($owner_id, 'vat_perceptions');
        $iibb_perceptions = ChartOfAccountsHelper::account_for($owner_id, 'iibb_perceptions');

        // Movimiento del mes: debe menos haber.
        $nets = self::nets_by_document($owner_id, $from, $to, [$vat, $vat_perceptions, $iibb_perceptions], 1);

        $iva_libro = 0.0;
        $perception_iva_libro = 0.0;
        $perception_iibb_libro = 0.0;
        $documents = [];

        foreach ($rows as $row) {
            $iva_libro += $row['credito_fiscal'];
            $perception_iva_libro += $row['percepcion_iva'];
            $perception_iibb_libro += $row['percepcion_iibb'];
            $documents[] = ['source_type' => $row['source_type'], 'source_id' => $row['source_id'], 'libro' => $row['credito_fiscal'], 'excluded' => false];
        }

        foreach ($excluded_rows as $row) {
            $documents[] = ['source_type' => $row['source_type'], 'source_id' => $row['source_id'], 'libro' => 0.0, 'excluded' => true];
        }

        $detail = self::detail($owner_id, $documents, $nets[$vat], 'compras');

        // Percepciones: se comparan por comprobante y en total.
        $iva_mayor = self::total_of($nets[$vat]);
        $perception_iva_mayor = self::total_of($nets[$vat_perceptions]);
        $perception_iibb_mayor = self::total_of($nets[$iibb_perceptions]);

        foreach ($rows as $row) {

            foreach ([['percepcion_iva', $vat_perceptions], ['percepcion_iibb', $iibb_perceptions]] as $pair) {

                $key = $row['source_type'].':'.$row['source_id'];
                $in_ledger = $row[$pair[0]];
                $in_books = isset($nets[$pair[1]]['documents'][$key]) ? $nets[$pair[1]]['documents'][$key] : 0.0;

                if (abs($in_ledger - $in_books) >= self::EPSILON) {
                    $detail[] = [
                        'motivo'      => 'percepciones_distintas',
                        'campo'       => $pair[0],
                        'source_type' => $row['source_type'],
                        'source_id'   => $row['source_id'],
                        'libro'       => round($in_ledger, 2),
                        'mayor'       => round($in_books, 2),
                    ];
                }
            }
        }

        $result = self::result($iva_libro, $iva_mayor, $detail);

        $result['percepcion_iva_libro'] = round($perception_iva_libro, 2);
        $result['percepcion_iva_mayor'] = round($perception_iva_mayor, 2);
        $result['percepcion_iibb_libro'] = round($perception_iibb_libro, 2);
        $result['percepcion_iibb_mayor'] = round($perception_iibb_mayor, 2);

        // El libro cuadra si el IVA y las dos percepciones coinciden con el mayor.
        $result['cuadra'] = $result['cuadra']
            && abs($perception_iva_libro - $perception_iva_mayor) < self::EPSILON
            && abs($perception_iibb_libro - $perception_iibb_mayor) < self::EPSILON;

        return $result;
    }

    /**
     * Respuesta comun del cuadre.
     *
     * @param float $iva_libro
     * @param float $iva_mayor
     * @param array $detail
     * @return array
     */
    protected static function result($iva_libro, $iva_mayor, array $detail)
    {
        $difference = round($iva_mayor - $iva_libro, 2);

        return [
            'iva_libro'  => round($iva_libro, 2),
            'iva_mayor'  => round($iva_mayor, 2),
            'diferencia' => $difference,
            'cuadra'     => abs($difference) < self::EPSILON,
            'detalle'    => $detail,
        ];
    }

    /**
     * Movimiento del mes de cada cuenta, por documento de origen y por tipo de asiento (manual o automatico).
     * Lleva el signo pedido: 1 = debe menos haber, -1 = haber menos debe. Excluye cierre y apertura.
     *
     * @param int $owner_id
     * @param string $from
     * @param string $to
     * @param array $account_ids
     * @param int $sign
     * @return array  id de cuenta => ['documents' => ['tipo:id' => importe], 'manual' => importe, 'total' => importe].
     */
    protected static function nets_by_document($owner_id, $from, $to, array $account_ids, $sign)
    {
        $nets = [];

        foreach ($account_ids as $account_id) {
            $nets[$account_id] = ['documents' => [], 'manual' => 0.0, 'total' => 0.0];
        }

        $records = LedgerBalanceQuery::lines($owner_id)
            ->whereIn('l.accounting_account_id', $account_ids)
            ->where('e.date', '>=', $from)
            ->where('e.date', '<=', $to)
            ->groupBy('l.accounting_account_id', 'e.source_type', 'e.source_id', 'e.is_manual')
            ->selectRaw('l.accounting_account_id as account_id, e.source_type, e.source_id, e.is_manual, SUM(l.debit) as debit, SUM(l.credit) as credit')
            ->get();

        foreach ($records as $record) {

            $net = $sign * ((float) $record->debit - (float) $record->credit);
            $account_id = (int) $record->account_id;

            $nets[$account_id]['total'] += $net;

            if ((int) $record->is_manual === 1) {
                $nets[$account_id]['manual'] += $net;
                continue;
            }

            $key = (is_null($record->source_type) ? '' : $record->source_type).':'.(is_null($record->source_id) ? 0 : $record->source_id);

            $nets[$account_id]['documents'][$key] = (isset($nets[$account_id]['documents'][$key]) ? $nets[$account_id]['documents'][$key] : 0.0) + $net;
        }

        return $nets;
    }

    /**
     * Total del mes de una cuenta.
     *
     * @param array $net  Elemento de `nets_by_document`.
     * @return float
     */
    protected static function total_of(array $net)
    {
        return round($net['total'], 2);
    }

    /**
     * Detalle de las diferencias: manuales, comprobantes sin asiento, con importe distinto, excluidos y
     * asientos que no tienen su comprobante en el libro.
     *
     * @param int $owner_id
     * @param array $documents  [{source_type, source_id, libro, excluded}]
     * @param array $net  Movimiento del mes de la cuenta de IVA (de `nets_by_document`).
     * @param string $book  'ventas' | 'compras'
     * @return array
     */
    protected static function detail($owner_id, array $documents, array $net, $book)
    {
        $detail = [];

        if (abs($net['manual']) >= self::EPSILON) {
            $detail[] = ['motivo' => 'asientos_manuales', 'importe' => round($net['manual'], 2)];
        }

        // Documentos que tienen algun asiento (en cualquier fecha): los demas son "sin asiento".
        $with_entries = self::documents_with_entries($owner_id, $documents);
        $seen = [];

        foreach ($documents as $document) {

            $key = $document['source_type'].':'.$document['source_id'];
            $seen[$key] = true;
            $in_books = isset($net['documents'][$key]) ? round($net['documents'][$key], 2) : 0.0;
            $in_ledger = round($document['libro'], 2);

            $item = [
                'source_type' => $document['source_type'],
                'source_id'   => $document['source_id'],
                'libro'       => $in_ledger,
                'mayor'       => $in_books,
            ];

            if ($document['excluded']) {
                $detail[] = array_merge(['motivo' => 'excluido'], $item);
            } elseif (!isset($with_entries[$key])) {

                // Sin asiento y sin IVA que explicar no es un descuadre: solo se avisa si el libro tiene IVA.
                if (abs($in_ledger) >= self::EPSILON) {
                    $detail[] = array_merge(['motivo' => 'sin_asiento'], $item);
                }

            } elseif (abs($in_ledger - $in_books) >= self::EPSILON) {
                $detail[] = array_merge(['motivo' => 'importe_distinto'], $item);
            }
        }

        // Asientos automaticos del mes de un comprobante que el libro no tiene.
        foreach ($net['documents'] as $key => $amount) {

            if (isset($seen[$key]) || abs($amount) < self::EPSILON) {
                continue;
            }

            list($source_type, $source_id) = explode(':', $key, 2);

            $detail[] = [
                'motivo'      => ($source_type === 'afip_tickets' && $book === 'ventas') || ($source_type === 'provider_order_afip_tickets' && $book === 'compras') ? 'ajuste_periodo_cerrado' : 'asiento_sin_comprobante',
                'source_type' => $source_type,
                'source_id'   => (int) $source_id,
                'libro'       => 0.0,
                'mayor'       => round($amount, 2),
            ];
        }

        return $detail;
    }

    /**
     * Cuales de los documentos tienen al menos un asiento (vigente, anulado o contraasiento).
     *
     * @param int $owner_id
     * @param array $documents
     * @return array  Mapa 'tipo:id' => true.
     */
    protected static function documents_with_entries($owner_id, array $documents)
    {
        $by_type = [];

        foreach ($documents as $document) {
            $by_type[$document['source_type']][] = $document['source_id'];
        }

        $found = [];

        foreach ($by_type as $type => $ids) {

            foreach (array_chunk($ids, 500) as $chunk) {

                $matches = DB::table('journal_entries')
                    ->where('user_id', $owner_id)
                    ->where('source_type', $type)
                    ->whereIn('source_id', $chunk)
                    ->distinct()
                    ->pluck('source_id');

                foreach ($matches as $id) {
                    $found[$type.':'.$id] = true;
                }
            }
        }

        return $found;
    }
}
