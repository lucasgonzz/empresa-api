<?php

namespace App\Http\Controllers\Helpers\Afip;

use Carbon\Carbon;

/**
 * Un único criterio de "fecha fiscal" de un comprobante electrónico (misión iva-posicion-fiscal-pv).
 *
 * La fecha fiscal de un `afip_tickets` es su `afip_fecha_emision` (la `CbteFch` que se le mandó a
 * ARCA) y, si esa columna está en NULL, el día de `created_at` del ticket.
 *
 * 🔴 POR QUÉ EXISTE. Convivían tres criterios para el mismo comprobante: la Posición Fiscal
 * filtraba SOLO por `afip_fecha_emision` (un ticket con la columna NULL quedaba fuera de cualquier
 * período), el libro IVA y los TXT para ARCA por `created_at`, y los asientos contables por
 * `COALESCE` en PHP (`PaymentRowsResolver::date_of`). Una factura con fecha elegida hacia atrás caía
 * en un mes en la pantalla y en otro en el TXT que se le presenta a ARCA. Ahora todos usan este.
 *
 * 🔴 POR QUÉ COALESCE Y NO UN BACKFILL. No escribe datos de producción de ningún cliente, es el
 * mismo criterio que ya usan los asientos y un ticket NULL siempre se creó el día en que se mandó a
 * ARCA (el `CbteFch` por defecto es `date('Ymd')`). No lo cambies a "solo afip_fecha_emision": el
 * histórico anterior al 21/12/2025 y los tickets de caminos legados o importados quedan en cero.
 *
 * Solo arma expresiones y fechas: no consulta ni escribe nada (cron-safe, sin sesión).
 */
class FechaFiscalDeComprobanteHelper
{
    /**
     * Expresión SQL de la fecha fiscal (tipo DATE) de la tabla de tickets indicada.
     *
     * @param  string $tabla Nombre o alias de la tabla de tickets (por defecto `afip_tickets`).
     * @return string `COALESCE(<tabla>.afip_fecha_emision, DATE(<tabla>.created_at))`
     */
    public static function expresion_sql($tabla = 'afip_tickets')
    {
        return 'COALESCE('.$tabla.'.afip_fecha_emision, DATE('.$tabla.'.created_at))';
    }

    /**
     * Acota una query al rango de fechas fiscales, ambos extremos inclusive.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query
     * @param  string|\Carbon\Carbon $desde Primer día (se usa solo la parte de fecha).
     * @param  string|\Carbon\Carbon $hasta Último día (se usa solo la parte de fecha).
     * @param  string $tabla Nombre o alias de la tabla de tickets.
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     */
    public static function aplicar_rango($query, $desde, $hasta, $tabla = 'afip_tickets')
    {
        $expresion = self::expresion_sql($tabla);

        return $query
            ->whereRaw($expresion.' >= ?', [Carbon::parse($desde)->toDateString()])
            ->whereRaw($expresion.' <= ?', [Carbon::parse($hasta)->toDateString()]);
    }

    /**
     * Fecha fiscal (Y-m-d) de un ticket ya cargado en memoria: misma regla que la expresión SQL.
     * Es el equivalente en PHP de `PaymentRowsResolver::date_of($ticket->afip_fecha_emision,
     * $ticket->created_at)`, que se deja como está.
     *
     * @param  \App\Models\AfipTicket $ticket
     * @return string|null Y-m-d, o null si el ticket no tiene ni emisión ni creación.
     */
    public static function de($ticket)
    {
        if (!is_null($ticket->afip_fecha_emision) && (string) $ticket->afip_fecha_emision !== '') {
            return Carbon::parse($ticket->afip_fecha_emision)->toDateString();
        }

        if (!is_null($ticket->created_at)) {
            return Carbon::parse($ticket->created_at)->toDateString();
        }

        return null;
    }
}
