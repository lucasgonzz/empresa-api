<?php

namespace App\Http\Controllers\Helpers\unit_transfers;

use App\Http\Controllers\Helpers\address\SucursalVigenteHelper;
use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingEventRecorder;
use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingGate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Recepcion de una transferencia entre unidades (mision transferencias-entre-unidades, c2): recibir (con cantidad por renglon y
 * destino explicito de cada diferencia), rechazar todo y resolver un faltante.
 *
 * Reglas de stock:
 *  - Lo recibido entra al destino con el mismo lote que salio.
 *  - Una diferencia (recibido menor que enviado) exige destino: `faltante` (queda "en camino", sin stock ni asiento), `merma`
 *    (se pierde: sin movimiento de stock porque ya salio del origen, con asiento si hay Contabilidad) o `devolucion` (vuelve al
 *    origen con el mismo lote).
 *  - Un sobrante (recibido mayor que enviado) se descuenta ademas del origen, con el mismo lote: el stock total no cambia.
 * Todo corre en una transaccion con la fila de la transferencia bloqueada (candado contra el doble clic).
 */
class UnitTransferReceivingHelper
{
    /** Destinos validos de una diferencia al recibir. */
    const DESTINOS = ['faltante', 'merma', 'devolucion'];

    /** Textos de los 422. */
    const MSG_YA_RECIBIDA = 'Esta transferencia ya se recibió.';
    const MSG_PRIMERO_ENVIAR = 'Primero hay que enviar la transferencia.';
    const MSG_DESTINO_ELIMINADO = 'El depósito de destino ya no existe (se eliminó la sucursal). Podés rechazar la transferencia para que vuelva al origen.';

    /**
     * Confirma lo recibido renglon por renglon.
     *
     * @param int $owner_id
     * @param int $user_id  Usuario que recibe.
     * @param int $id
     * @param array $data  notes y lines: [{line_id, received_amount, difference_destination}].
     * @return \App\Models\DepositMovement
     * @throws \DomainException
     */
    public static function recibir($owner_id, $user_id, $id, $data)
    {
        return DB::transaction(function () use ($owner_id, $user_id, $id, $data) {

            $movement = self::buscar_en_transito($owner_id, $id);

            if (!SucursalVigenteHelper::existe_para_stock($movement->to_address_id, $owner_id)) {
                throw new \DomainException(self::MSG_DESTINO_ELIMINADO, 422);
            }

            $lines = DB::table('deposit_movement_lines')->where('deposit_movement_id', $movement->id)->orderBy('id')->get();

            $plan = self::validar($lines, isset($data['lines']) ? $data['lines'] : []);

            $con_diferencias = false;

            foreach ($lines as $line) {

                $recibido = $plan[$line->id]['received'];
                $destino = $plan[$line->id]['destination'];
                $enviado = round((float) $line->sent_amount, 2);

                // Lo recibido entra al destino con el mismo lote.
                if ($recibido > 0) {
                    UnitTransferHelper::mover_stock(
                        $movement, $line->article_id, $line->article_variant_id, $recibido, $movement->to_address_id,
                        UnitTransferHelper::CONCEPTO_RECEPCION, UnitTransferHelper::lotes_del_renglon($line, $recibido),
                        'Recepción de la transferencia N° '.$movement->num
                    );
                }

                $faltante = 0;

                if ($recibido < $enviado) {

                    $con_diferencias = true;
                    $diferencia = round($enviado - $recibido, 2);

                    if ($destino === 'faltante') {

                        $faltante = $diferencia;
                        self::anotar($owner_id, $user_id, $movement, $line, 'faltante', $diferencia, false, null);

                    } elseif ($destino === 'merma') {

                        self::anotar($owner_id, $user_id, $movement, $line, 'merma', $diferencia, false, null);

                    } else {

                        $stock_movement = self::volver_al_origen($owner_id, $movement, $line, $diferencia);
                        self::anotar($owner_id, $user_id, $movement, $line, 'devolucion', $diferencia, false, $stock_movement->id);
                    }

                } elseif ($recibido > $enviado) {

                    $con_diferencias = true;
                    $sobrante = round($recibido - $enviado, 2);

                    // Salio del origen aunque no se anoto: se descuenta ahora, con el mismo lote.
                    self::exigir_origen($owner_id, $movement);

                    // El lote del que se descuenta tiene que tener el sobrante en el origen (mismo control que al enviar).
                    if (!empty($line->article_lot_id)) {
                        UnitTransferHelper::exigir_saldo_de_lote($line->article_lot_id, $movement->from_address_id, $sobrante);
                    }

                    $stock_movement = UnitTransferHelper::mover_stock(
                        $movement, $line->article_id, $line->article_variant_id, -$sobrante, $movement->from_address_id,
                        UnitTransferHelper::CONCEPTO_ENVIO, UnitTransferHelper::lotes_del_renglon($line, $sobrante),
                        'Sobrante recibido en la transferencia N° '.$movement->num
                    );

                    self::anotar($owner_id, $user_id, $movement, $line, 'sobrante', $sobrante, false, $stock_movement->id);
                }

                DB::table('deposit_movement_lines')->where('id', $line->id)->update([
                    'received_amount' => $recibido,
                    'missing_amount'  => $faltante,
                    'updated_at'      => Carbon::now(),
                ]);
            }

            self::cerrar($owner_id, $user_id, $movement, $con_diferencias ? UnitTransferHelper::RECIBIDO_CON_DIFERENCIAS : UnitTransferHelper::RECIBIDO, $data);

            return $movement;
        });
    }

    /**
     * Rechaza todo lo enviado: vuelve al origen, con los mismos lotes.
     *
     * @param int $owner_id
     * @param int $user_id
     * @param int $id
     * @param array $data  notes.
     * @return \App\Models\DepositMovement
     * @throws \DomainException
     */
    public static function rechazar($owner_id, $user_id, $id, $data)
    {
        return DB::transaction(function () use ($owner_id, $user_id, $id, $data) {

            $movement = self::buscar_en_transito($owner_id, $id);

            self::exigir_origen($owner_id, $movement);

            foreach (DB::table('deposit_movement_lines')->where('deposit_movement_id', $movement->id)->orderBy('id')->get() as $line) {

                $enviado = round((float) $line->sent_amount, 2);

                $stock_movement = self::volver_al_origen($owner_id, $movement, $line, $enviado);

                self::anotar($owner_id, $user_id, $movement, $line, 'devolucion', $enviado, false, $stock_movement->id);

                DB::table('deposit_movement_lines')->where('id', $line->id)->update([
                    'received_amount' => 0,
                    'missing_amount'  => 0,
                    'updated_at'      => Carbon::now(),
                ]);
            }

            self::cerrar($owner_id, $user_id, $movement, UnitTransferHelper::RECHAZADO, $data);

            return $movement;
        });
    }

    /**
     * Resuelve (de a partes) un faltante pendiente: llego (entra al destino), vuelve al origen o es merma.
     *
     * @param int $owner_id
     * @param int $user_id
     * @param int $id  Transferencia.
     * @param int $line_id  Renglon con el faltante.
     * @param string $kind  'llego' | 'merma' | 'devolucion'.
     * @param float $amount  Cantidad a resolver (no mas que lo pendiente).
     * @return \App\Models\DepositMovement
     * @throws \DomainException
     */
    public static function resolver_faltante($owner_id, $user_id, $id, $line_id, $kind, $amount)
    {
        return DB::transaction(function () use ($owner_id, $user_id, $id, $line_id, $kind, $amount) {

            $movement = UnitTransferHelper::buscar($owner_id, $id, true);

            if ($movement->transfer_status === UnitTransferHelper::PEDIDO || $movement->transfer_status === UnitTransferHelper::EN_TRANSITO) {
                throw new \DomainException('Primero hay que recibir la transferencia.', 422);
            }

            // El renglon se cruza con la transferencia (que ya es del dueño) y se bloquea.
            $line = DB::table('deposit_movement_lines')->where('id', (int) $line_id)->where('deposit_movement_id', $movement->id)->lockForUpdate()->first();

            if (is_null($line)) {
                throw new \DomainException('No se encontró el renglón de la transferencia.', 404);
            }

            if (!in_array($kind, ['llego', 'merma', 'devolucion'], true)) {
                throw new \DomainException('Elegí qué pasó con el faltante: llegó, es merma o vuelve al origen.', 422);
            }

            $amount = round((float) $amount, 2);
            $pendiente = round((float) $line->missing_amount, 2);

            if ($amount <= 0) {
                throw new \DomainException('La cantidad a resolver tiene que ser mayor a cero.', 422);
            }

            if ($amount > $pendiente) {
                throw new \DomainException(self::texto_de_renglon($line, 'En').' quedan '.UnitTransferHelper::formatear_cantidad($pendiente).' pendientes: no podés resolver '.UnitTransferHelper::formatear_cantidad($amount).'.', 422);
            }

            $stock_movement_id = null;

            if ($kind === 'llego') {

                if (!SucursalVigenteHelper::existe_para_stock($movement->to_address_id, $owner_id)) {
                    throw new \DomainException(self::MSG_DESTINO_ELIMINADO, 422);
                }

                $stock_movement_id = UnitTransferHelper::mover_stock(
                    $movement, $line->article_id, $line->article_variant_id, $amount, $movement->to_address_id,
                    UnitTransferHelper::CONCEPTO_RECEPCION, UnitTransferHelper::lotes_del_renglon($line, $amount),
                    'Faltante que llegó de la transferencia N° '.$movement->num
                )->id;

            } elseif ($kind === 'devolucion') {

                self::exigir_origen($owner_id, $movement);

                $stock_movement_id = self::volver_al_origen($owner_id, $movement, $line, $amount)->id;
            }

            self::anotar($owner_id, $user_id, $movement, $line, $kind, $amount, true, $stock_movement_id);

            $cambios = ['missing_amount' => round($pendiente - $amount, 2), 'updated_at' => Carbon::now()];

            if ($kind === 'llego') {
                $cambios['received_amount'] = round((float) $line->received_amount + $amount, 2);
            }

            DB::table('deposit_movement_lines')->where('id', $line->id)->update($cambios);

            return $movement;
        });
    }

    /**
     * Busca y bloquea la transferencia y exige que este en transito.
     *
     * @param int $owner_id
     * @param int $id
     * @return \App\Models\DepositMovement
     * @throws \DomainException
     */
    protected static function buscar_en_transito($owner_id, $id)
    {
        $movement = UnitTransferHelper::buscar($owner_id, $id, true);

        if ($movement->transfer_status === UnitTransferHelper::PEDIDO) {
            throw new \DomainException(self::MSG_PRIMERO_ENVIAR, 422);
        }

        if ($movement->transfer_status === UnitTransferHelper::RECHAZADO) {
            throw new \DomainException('Esta transferencia ya se rechazó.', 422);
        }

        if ($movement->transfer_status !== UnitTransferHelper::EN_TRANSITO) {
            throw new \DomainException(self::MSG_YA_RECIBIDA, 422);
        }

        return $movement;
    }

    /**
     * Valida TODAS las lineas de la recepcion antes de mover nada.
     *
     * @param \Illuminate\Support\Collection $lines  Renglones de la transferencia.
     * @param array $payload  Lineas que manda la pantalla.
     * @return array  [line_id => ['received' => float, 'destination' => string|null]].
     * @throws \DomainException
     */
    protected static function validar($lines, $payload)
    {
        $por_renglon = [];

        foreach ((array) $payload as $item) {

            if (isset($item['line_id'])) {
                $por_renglon[(int) $item['line_id']] = $item;
            }
        }

        $plan = [];

        foreach ($lines as $line) {

            if (!isset($por_renglon[$line->id]) || !isset($por_renglon[$line->id]['received_amount']) || $por_renglon[$line->id]['received_amount'] === '') {
                throw new \DomainException('Falta indicar cuánto llegó de «'.UnitTransferHelper::nombre_de_articulo($line->article_id).'».', 422);
            }

            $item = $por_renglon[$line->id];
            $recibido = round((float) $item['received_amount'], 2);

            if ($recibido < 0) {
                throw new \DomainException('La cantidad recibida no puede ser negativa.', 422);
            }

            $destino = isset($item['difference_destination']) ? $item['difference_destination'] : null;

            if ($recibido < round((float) $line->sent_amount, 2) && !in_array($destino, self::DESTINOS, true)) {
                throw new \DomainException(
                    'Elegí qué pasa con la diferencia de '.substr(self::texto_de_renglon($line, ''), 1).': queda como faltante, es merma o vuelve al origen.',
                    422
                );
            }

            $plan[$line->id] = ['received' => $recibido, 'destination' => $destino];
        }

        return $plan;
    }

    /**
     * Texto "{prefijo} «Articulo» (lote L1)" de un renglon para los mensajes (el lote solo si tiene).
     *
     * @param object $line
     * @param string $prefijo
     * @return string
     */
    protected static function texto_de_renglon($line, $prefijo)
    {
        $texto = $prefijo.' «'.UnitTransferHelper::nombre_de_articulo($line->article_id).'»';

        if (!empty($line->article_lot_id)) {
            $texto .= ' (lote '.DB::table('article_lots')->where('id', $line->article_lot_id)->value('code').')';
        }

        return $texto;
    }

    /**
     * Exige que el deposito de origen exista (para devoluciones y sobrantes).
     *
     * @param int $owner_id
     * @param \App\Models\DepositMovement $movement
     * @return void
     * @throws \DomainException
     */
    protected static function exigir_origen($owner_id, $movement)
    {
        if (!SucursalVigenteHelper::existe_para_stock($movement->from_address_id, $owner_id)) {
            throw new \DomainException(UnitTransferHelper::MSG_ORIGEN_ELIMINADO, 422);
        }
    }

    /**
     * Devuelve una cantidad de un renglon al deposito de origen, con el mismo lote.
     *
     * @param int $owner_id
     * @param \App\Models\DepositMovement $movement
     * @param object $line
     * @param float $amount
     * @return \App\Models\StockMovement
     * @throws \DomainException
     */
    protected static function volver_al_origen($owner_id, $movement, $line, $amount)
    {
        self::exigir_origen($owner_id, $movement);

        return UnitTransferHelper::mover_stock(
            $movement, $line->article_id, $line->article_variant_id, $amount, $movement->from_address_id,
            UnitTransferHelper::CONCEPTO_DEVOLUCION, UnitTransferHelper::lotes_del_renglon($line, $amount),
            'Devolución al origen de la transferencia N° '.$movement->num
        );
    }

    /**
     * Anota una fila en la bitacora de diferencias. Una merma avisa a Contabilidad (solo si el dueño la tiene activada: sin la
     * extension no se escribe ni una fila en la bandeja).
     *
     * @param int $owner_id
     * @param int $user_id
     * @param \App\Models\DepositMovement $movement
     * @param object $line
     * @param string $kind  faltante | merma | devolucion | llego | sobrante.
     * @param float $amount
     * @param bool $from_missing  true si resuelve un faltante anterior.
     * @param int|null $stock_movement_id
     * @return void
     */
    protected static function anotar($owner_id, $user_id, $movement, $line, $kind, $amount, $from_missing, $stock_movement_id)
    {
        $id = DB::table('deposit_movement_differences')->insertGetId([
            'user_id'                  => $owner_id,
            'deposit_movement_id'      => $movement->id,
            'deposit_movement_line_id' => $line->id,
            'kind'                     => $kind,
            'amount'                   => $amount,
            'unit_cost'                => $line->unit_cost,
            'from_missing'             => $from_missing ? 1 : 0,
            'stock_movement_id'        => $stock_movement_id,
            'created_by_user_id'       => $user_id,
            'created_at'               => Carbon::now(),
            'updated_at'               => Carbon::now(),
        ]);

        if ($kind === 'merma' && AccountingGate::owner_enabled($owner_id)) {
            AccountingEventRecorder::record('deposit_movement_differences', $id, $owner_id, 'created');
        }
    }

    /**
     * Cierra la recepcion: estado, numero del remito de recepcion, quien y cuando, y el estado fijo "Recibido" si la base lo tiene.
     *
     * @param int $owner_id
     * @param int $user_id
     * @param \App\Models\DepositMovement $movement
     * @param string $estado
     * @param array $data  notes.
     * @return void
     */
    protected static function cerrar($owner_id, $user_id, $movement, $estado, $data)
    {
        $movement->transfer_status = $estado;
        $movement->receipt_note_number = UnitTransferHelper::siguiente_numero($owner_id, 'receipt_note_number');
        $movement->transfer_received_at = Carbon::now();
        $movement->received_user_id = $user_id;
        $movement->receipt_notes = isset($data['notes']) ? $data['notes'] : null;

        $recibido_id = UnitTransferHelper::id_de_estado_fijo('Recibido');

        if ($recibido_id > 0) {
            $movement->deposit_movement_status_id = $recibido_id;
        }

        $movement->save();
    }
}
