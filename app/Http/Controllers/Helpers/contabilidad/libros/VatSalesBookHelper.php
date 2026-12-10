<?php

namespace App\Http\Controllers\Helpers\contabilidad\libros;

use App\Http\Controllers\Helpers\Afip\AfipImportesResolver;
use App\Http\Controllers\Helpers\Afip\InvoiceRecipientHelper;
use App\Models\AfipTicket;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Libro IVA Ventas del mes (mision contabilidad-libros-cierre, b2).
 *
 * Lista los comprobantes autorizados por ARCA (facturas y notas de credito) con la misma fecha que usa su
 * asiento (`afip_fecha_emision`, o la de creacion si falta) y, para cada uno, lo que ARCA aprobo (snapshot de
 * importes enviados). El libro NO se arma desde el mayor (el asiento no tiene alicuota ni documento), pero
 * cuadra contra el: `VatBookReconciliationHelper` compara el IVA del libro con el de la cuenta de IVA debito
 * fiscal y explica cada diferencia.
 */
class VatSalesBookHelper
{
    /**
     * Tipos de comprobante que son notas de credito (A, B, C, M, y las de factura de credito electronica).
     *
     * @var array
     */
    const CREDIT_NOTE_TYPES = [3, 8, 13, 53, 203, 208, 213];

    /**
     * Tipos de factura de exportacion (E): importes en moneda extranjera que el libro informa en pesos.
     *
     * @var array
     */
    const EXPORT_TYPES = [19, 20, 21];

    /** Motivo por el que un comprobante no tiene el detalle que pide el TXT. */
    const MESSAGE_NO_SNAPSHOT = 'Sin detalle de alícuotas enviado a ARCA';

    /**
     * Libro completo del mes: renglones, totales y cuadre contra el mayor.
     *
     * @param int $owner_id
     * @param string $month  'AAAA-MM'.
     * @return array  mes, models, totals, iva_libro, iva_mayor, diferencia, cuadra, detalle, incompletos.
     */
    public static function book($owner_id, $month)
    {
        list($from, $to) = self::month_range($month);

        $rows = self::rows($owner_id, $from, $to);
        $reconciliation = VatBookReconciliationHelper::sales($owner_id, $from, $to, $rows);

        return array_merge([
            'mes'    => substr($from, 0, 7),
            'models' => $rows,
            'totals' => self::totals($rows),
        ], $reconciliation);
    }

    /**
     * Primer y ultimo dia de un mes.
     *
     * @param string $month  'AAAA-MM' (si es invalido, el mes en curso).
     * @return array  [desde, hasta] 'Y-m-d'.
     */
    public static function month_range($month)
    {
        try {
            $start = Carbon::createFromFormat('Y-m-d', substr((string) $month, 0, 7).'-01')->startOfMonth();
        } catch (\Throwable $e) {
            $start = Carbon::now()->startOfMonth();
        }

        return [$start->format('Y-m-d'), $start->copy()->endOfMonth()->format('Y-m-d')];
    }

    /**
     * Renglones del libro: un comprobante autorizado del dueño por renglon, ordenados por fecha, tipo, punto de
     * venta y numero.
     *
     * @param int $owner_id
     * @param string $from  'Y-m-d'
     * @param string $to  'Y-m-d'
     * @return array
     */
    public static function rows($owner_id, $from, $to)
    {
        // La fecha del comprobante es la del asiento: la de emision de ARCA y, si falta, la de creacion.
        $date_sql = "CASE WHEN LENGTH(t.afip_fecha_emision) >= 10 THEN LEFT(t.afip_fecha_emision, 10) ELSE LEFT(t.created_at, 10) END";

        $found = DB::table('afip_tickets as t')
            ->leftJoin('sales as s', 's.id', '=', 't.sale_id')
            ->leftJoin('current_acounts as n', 'n.id', '=', 't.nota_credito_id')
            ->leftJoin('sales as sn', 'sn.id', '=', 't.sale_nota_credito_id')
            ->whereNull('t.deleted_at')
            ->where('t.resultado', 'A')
            ->where('t.cae', '<>', '')
            ->where(function ($query) use ($owner_id) {
                $query->where('s.user_id', $owner_id)->orWhere('n.user_id', $owner_id);
            })
            ->whereRaw($date_sql.' >= ?', [$from])
            ->whereRaw($date_sql.' <= ?', [$to])
            ->get(['t.id', 's.client_id as sale_client_id', 'sn.client_id as credit_sale_client_id', 'n.client_id as credit_note_client_id']);

        if ($found->count() === 0) {
            return [];
        }

        $client_of = [];
        $client_ids = [];

        foreach ($found as $item) {

            $client_id = !empty($item->sale_client_id) ? $item->sale_client_id : (!empty($item->credit_sale_client_id) ? $item->credit_sale_client_id : $item->credit_note_client_id);

            $client_of[(int) $item->id] = empty($client_id) ? null : (int) $client_id;

            if (!empty($client_id)) {
                $client_ids[] = (int) $client_id;
            }
        }

        $names = count($client_ids) > 0 ? DB::table('clients')->whereIn('id', array_unique($client_ids))->pluck('name', 'id')->all() : [];

        $rows = [];

        foreach (AfipTicket::whereIn('id', array_keys($client_of))->get() as $ticket) {

            $client_id = $client_of[(int) $ticket->id];

            // Nombre del comprador: el del cliente de la venta o, si el comprobante es a un tercero (misión
            // facturar-a-terceros), la razón social de la foto del ticket.
            $buyer_name = is_null($client_id) || !isset($names[$client_id]) ? null : (string) $names[$client_id];

            if (InvoiceRecipientHelper::has_third_party($ticket)) {
                $buyer_name = $ticket->receptor_name;
            }

            $rows[] = self::row($ticket, $buyer_name);
        }

        usort($rows, function ($a, $b) {
            return strcmp(
                $a['fecha'].sprintf('%05d%05d%012d%012d', $a['cbte_tipo'], $a['punto_venta'], $a['cbte_numero'], $a['source_id']),
                $b['fecha'].sprintf('%05d%05d%012d%012d', $b['cbte_tipo'], $b['punto_venta'], $b['cbte_numero'], $b['source_id'])
            );
        });

        return $rows;
    }

    /**
     * Renglon de un comprobante. Las notas de credito llevan TODOS los importes en negativo.
     *
     * @param \App\Models\AfipTicket $ticket
     * @param string|null $client_name  Nombre del cliente de la venta, si lo hay.
     * @return array
     */
    protected static function row(AfipTicket $ticket, $client_name)
    {
        $type = (int) $ticket->cbte_tipo;
        $is_credit_note = in_array($type, self::CREDIT_NOTE_TYPES, true) || (!is_null($ticket->nota_credito_id) && (int) $ticket->nota_credito_id > 0);
        $is_export = in_array($type, self::EXPORT_TYPES, true);
        $sign = $is_credit_note ? -1 : 1;

        // Documento del comprador: lo que ARCA asento (CUIT de 11 digitos, DNI de 7 u 8) o consumidor final.
        $digits = preg_replace('/\D+/', '', (string) $ticket->cuit_cliente);

        if (strlen($digits) === 11) {
            $doc_type = 80;
        } elseif (strlen($digits) === 7 || strlen($digits) === 8) {
            $doc_type = 96;
        } else {
            $doc_type = 99;
            $digits = '0';
        }

        // Comprobante a un tercero: el tipo de documento es el de la foto (CUIT, CUIL o DNI), no el adivinado por el largo.
        if ($doc_type !== 99 && InvoiceRecipientHelper::has_third_party($ticket)) {
            $doc_type = (int) $ticket->receptor_doc_type;
        }

        if ($doc_type === 99) {
            $name = 'CONSUMIDOR FINAL';
        } else {
            $name = !is_null($client_name) && trim($client_name) !== '' ? trim($client_name) : 'CLIENTE '.$digits;
        }

        $rates = [];
        $exempt = 0.0;
        $not_taxed = 0.0;
        $iva = 0.0;
        $total = 0.0;
        $incomplete = false;
        $reason = null;

        $amounts = AfipImportesResolver::resolve_from_snapshot($ticket);

        if ($is_export) {

            // La factura de exportacion (E) no guarda la foto de importes de WSFE: se informa sin ella, en pesos
            // (total por la cotizacion del comprobante; en pesos, cotizacion 1), toda exenta y con la alicuota 0%.
            $rate = (float) $ticket->moneda_cotizacion > 0 ? (float) $ticket->moneda_cotizacion : 1.0;

            $total = round((float) $ticket->importe_total * $rate, 2);
            $exempt = $total;
            $rates = [['codigo' => '0003', 'neto' => 0.0, 'iva' => 0.0]];

        } elseif (is_null($amounts)) {

            // Sin el snapshot de lo que se mando a ARCA no hay alicuotas: el libro lo muestra y el TXT se bloquea.
            $incomplete = true;
            $reason = self::MESSAGE_NO_SNAPSHOT;
            $iva = (float) $ticket->importe_iva;
            $total = (float) $ticket->importe_total;

        } else {

            foreach ($amounts['ivas'] as $rate) {
                $rates[] = [
                    'codigo' => VatBookTxtWriter::rate_code($rate['Id']),
                    'neto'   => round($sign * (float) $rate['BaseImp'], 2),
                    'iva'    => round($sign * (float) $rate['Importe'], 2),
                ];
                $iva += (float) $rate['Importe'];
            }

            $exempt = (float) $amounts['exento'];
            $not_taxed = (float) $amounts['neto_no_gravado'];
            $total = (float) $amounts['total'];
        }

        usort($rates, function ($a, $b) {
            return strcmp($a['codigo'], $b['codigo']);
        });

        return [
            'source_type'      => 'afip_tickets',
            'source_id'        => (int) $ticket->id,
            'fecha'            => substr((string) (strlen((string) $ticket->afip_fecha_emision) >= 10 ? $ticket->afip_fecha_emision : $ticket->created_at), 0, 10),
            'cbte_tipo'        => $type,
            'cbte_letra'       => (string) $ticket->cbte_letra,
            'punto_venta'      => (int) $ticket->punto_venta,
            'cbte_numero'      => (int) $ticket->cbte_numero,
            'doc_tipo'         => $doc_type,
            'doc_numero'       => (string) $digits,
            'denominacion'     => $name,
            'alicuotas'        => $rates,
            'exento'           => round($sign * $exempt, 2),
            'no_gravado'       => round($sign * $not_taxed, 2),
            'total'            => round($sign * $total, 2),
            'iva'              => round($sign * $iva, 2),
            'es_nota_de_credito' => $is_credit_note,
            'export'           => $is_export,
            'incompleto'       => $incomplete,
            'motivo_incompleto' => $reason,
        ];
    }

    /**
     * Totales del libro: por alicuota, exento, no gravado, total e IVA (con el signo de cada comprobante).
     *
     * @param array $rows
     * @return array  alicuotas [{codigo, neto, iva}], exento, no_gravado, total, iva.
     */
    public static function totals(array $rows)
    {
        $by_code = [];
        $totals = ['exento' => 0.0, 'no_gravado' => 0.0, 'total' => 0.0, 'iva' => 0.0];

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
}
