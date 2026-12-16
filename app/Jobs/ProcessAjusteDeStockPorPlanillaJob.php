<?php

namespace App\Jobs;

use App\Http\Controllers\Helpers\asistente_ia\PropuestaAjusteDeStockPorPlanillaIaHelper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Un TURNO del ajuste de stock desde una planilla (misión asistente-diario-20261216, tanda T1, S1): el job que se encola al confirmar la tarjeta
 * `ajuste_stock_planilla` y que, mientras quede planilla por ajustar, se vuelve a encolar con el cursor nuevo.
 *
 * Toda la lógica vive en PropuestaAjusteDeStockPorPlanillaIaHelper::correr_tanda(): acá sólo están el pedido a la cola (techo de 120 segundos, 3 intentos)
 * y los dos datos que hacen falta para no duplicar nada:
 *   - `cursor_esperado`: hasta dónde estaba guardado el ajuste cuando se encoló este job. Si la tarjeta ya está en otro cursor (una entrega repetida, un
 *     despacho que se adelantó), el job sale sin tocar nada.
 *   - `token`: la identidad de ESTE job, para que failed() sepa si todavía es el de la punta o la cola ya siguió con una continuación.
 *
 * 🔴 NO lleva SerializesModels a propósito: viaja el id de la tarjeta, nunca el modelo, así que el job siempre lee la tarjeta de ese momento (con el
 * candado) y no la que había cuando se encoló.
 *
 * Con `QUEUE_CONNECTION=sync` este job no puede correr (haría los miles de artículos adentro del pedido): confirmar la tarjeta da un 422 antes de encolarlo.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types, sin el operador nullsafe.
 */
class ProcessAjusteDeStockPorPlanillaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * Techo de un turno: el job trabaja hasta PropuestaAjusteDeStockPorPlanillaIaHelper::$segundos_por_turno (40) y un sub-lote de 100 artículos tarda segundos,
     * así que 120 deja un margen amplio incluso en un servidor compartido lento.
     *
     * @var int
     */
    public $timeout = 120;

    /**
     * Intentos. Un error de concurrencia (un deadlock) se relanza y la cola lo reintenta; agotados, failed() cierra el proceso diciendo cuántos alcanzó.
     *
     * @var int
     */
    public $tries = 3;

    /**
     * El id de la tarjeta (`ai_message_actions.id`).
     *
     * @var int
     */
    public $accion_id;

    /**
     * El cursor con el que se encoló este job (cuántos artículos de la tarjeta ya estaban ajustados).
     *
     * @var int
     */
    public $cursor_esperado;

    /**
     * La identidad de este job.
     *
     * @var string
     */
    public $token;

    /**
     * @param  int  $accion_id
     * @param  int  $cursor_esperado
     */
    public function __construct($accion_id, $cursor_esperado = 0)
    {
        $this->accion_id = (int) $accion_id;
        $this->cursor_esperado = (int) $cursor_esperado;
        $this->token = bin2hex(random_bytes(8));
    }

    /**
     * Trabaja un turno. Un reintento de la cola (`attempts() > 1`: el intento anterior murió o falló) sigue desde el cursor guardado en la tarjeta.
     *
     * @return void
     */
    public function handle()
    {
        PropuestaAjusteDeStockPorPlanillaIaHelper::correr_tanda(
            $this->accion_id,
            $this->cursor_esperado,
            $this->attempts() > 1,
            $this->token
        );
    }

    /**
     * Se agotaron los intentos (o el worker murió sin atrapar nada): cierra el ajuste como fallido y deja dicho en la charla cuántos artículos alcanzó. Sólo si este
     * job sigue siendo el de la punta; si la cola ya siguió con otro, no toca nada.
     *
     * @param  \Throwable|null  $e
     * @return void
     */
    public function failed($e = null)
    {
        try {

            PropuestaAjusteDeStockPorPlanillaIaHelper::fallar_si_vigente(
                $this->accion_id,
                $this->cursor_esperado,
                $this->token,
                is_null($e) ? '' : $e->getMessage()
            );

        } catch (\Throwable $falla) {

            Log::error('ProcessAjusteDeStockPorPlanillaJob: no se pudo cerrar el ajuste fallido', [
                'ai_message_action_id' => $this->accion_id,
                'error'                => $falla->getMessage(),
            ]);
        }
    }
}
