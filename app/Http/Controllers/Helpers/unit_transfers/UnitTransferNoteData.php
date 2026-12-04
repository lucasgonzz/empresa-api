<?php

namespace App\Http\Controllers\Helpers\unit_transfers;

use App\Models\BusinessUnit;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Datos de los remitos de una transferencia entre unidades (mision transferencias-entre-unidades, c2): el remito de salida y el
 * de recepcion. Es puro sobre datos (no dibuja nada): lo imprime `UnitTransferNotePdf` y lo prueba phpunit.
 */
class UnitTransferNoteData
{
    /** Destino de una diferencia en palabras (para el remito de recepcion). */
    const DESTINOS = [
        'faltante'   => 'Faltante',
        'merma'      => 'Merma',
        'devolucion' => 'Vuelve al origen',
        'sobrante'   => 'Sobrante',
    ];

    /**
     * Arma los datos del remito.
     *
     * @param \App\Models\DepositMovement $movement  Transferencia.
     * @param string $tipo  'salida' o 'recepcion'.
     * @return array  {title, date, from, to, notes, lines: [{article, lot, expires, sent, received, difference, destination}]}.
     * @throws \DomainException  Si el remito todavia no existe (no se envio / no se recibio).
     */
    public static function build($movement, $tipo)
    {
        $es_recepcion = $tipo === 'recepcion';

        if ($es_recepcion && is_null($movement->receipt_note_number)) {
            throw new \DomainException('La transferencia todavía no se recibió: no hay remito de recepción.', 422);
        }

        if (!$es_recepcion && is_null($movement->shipping_note_number)) {
            throw new \DomainException('La transferencia todavía no se envió: no hay remito de salida.', 422);
        }

        $numero = $es_recepcion ? $movement->receipt_note_number : $movement->shipping_note_number;
        $fecha = $es_recepcion ? $movement->transfer_received_at : $movement->sent_at;

        return [
            'title' => ($es_recepcion ? 'Remito de recepción N° ' : 'Remito de salida N° ').str_pad((string) $numero, 8, '0', STR_PAD_LEFT),
            'date'  => is_null($fecha) ? '' : Carbon::parse($fecha)->format('d/m/Y'),
            'from'  => self::lugar($movement->from_business_unit_id, $movement->from_address_id),
            'to'    => self::lugar($movement->to_business_unit_id, $movement->to_address_id),
            'notes' => (string) ($es_recepcion ? $movement->receipt_notes : $movement->shipping_notes),
            'lines' => self::renglones($movement, $es_recepcion),
        ];
    }

    /**
     * "Unidad · Sucursal" (o solo la sucursal si no tiene unidad).
     *
     * @param int|null $unit_id
     * @param int|null $address_id
     * @return string
     */
    protected static function lugar($unit_id, $address_id)
    {
        $sucursal = (string) DB::table('addresses')->where('id', $address_id)->value('street');
        $unidad = empty($unit_id) ? null : BusinessUnit::where('id', $unit_id)->value('name');

        return is_null($unidad) ? $sucursal : $unidad.' · '.$sucursal;
    }

    /**
     * Renglones del remito.
     *
     * @param \App\Models\DepositMovement $movement
     * @param bool $es_recepcion  Suma lo recibido, la diferencia y su destino.
     * @return array
     */
    protected static function renglones($movement, $es_recepcion)
    {
        $filas = DB::table('deposit_movement_lines')
            ->leftJoin('articles', 'articles.id', '=', 'deposit_movement_lines.article_id')
            ->leftJoin('article_lots', 'article_lots.id', '=', 'deposit_movement_lines.article_lot_id')
            ->where('deposit_movement_lines.deposit_movement_id', $movement->id)
            ->orderBy('deposit_movement_lines.id')
            ->select('deposit_movement_lines.*', 'articles.name as article_name', 'article_lots.code as lot_code', 'article_lots.expiration_date as expiration_date')
            ->get();

        $renglones = [];

        foreach ($filas as $fila) {

            $renglon = [
                'article' => (string) $fila->article_name,
                'lot'     => (string) $fila->lot_code,
                'expires' => empty($fila->expiration_date) ? '' : Carbon::parse($fila->expiration_date)->format('d/m/Y'),
                'sent'    => (float) $fila->sent_amount,
            ];

            if ($es_recepcion) {

                // Lo recibido AL MOMENTO de la recepcion: `received_amount` suma despues lo que llega al resolver un faltante
                // ('llego'), asi que se restan esas llegadas posteriores de la bitacora. El remito no cambia al resolver.
                $llegadas_posteriores = (float) DB::table('deposit_movement_differences')
                    ->where('deposit_movement_line_id', $fila->id)
                    ->where('from_missing', 1)
                    ->where('kind', 'llego')
                    ->sum('amount');

                $recibido_al_recibir = round((float) $fila->received_amount - $llegadas_posteriores, 2);

                $renglon['received'] = $recibido_al_recibir;
                $renglon['difference'] = round((float) $fila->sent_amount - $recibido_al_recibir, 2);

                // Destino de la diferencia que se anoto al recibir (sin las resoluciones posteriores: se ven en el detalle, no en el remito).
                $tipo = DB::table('deposit_movement_differences')
                    ->where('deposit_movement_line_id', $fila->id)
                    ->where('from_missing', 0)
                    ->orderBy('id')
                    ->value('kind');

                $renglon['destination'] = isset(self::DESTINOS[$tipo]) ? self::DESTINOS[$tipo] : '';
            }

            $renglones[] = $renglon;
        }

        return $renglones;
    }
}
