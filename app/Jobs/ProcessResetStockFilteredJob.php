<?php

namespace App\Jobs;

use App\Http\Controllers\Helpers\BackgroundProcessHelper;
use App\Http\Controllers\Helpers\article\ResetStockFilteredHelper;
use App\Models\User;
use App\Notifications\GlobalNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Misión stock-compras-y-reset-filtrados: pone en cero el stock de los artículos de un filtro del listado,
 * UNA tanda por job. Si la tanda vino llena se vuelve a despachar con el último id; si no, cierra el proceso en
 * segundo plano y avisa al dueño. Por tandas y no un solo job largo: en shared hosting el worker corre
 * `--stop-when-empty` cada minuto y cada job tiene que ser corto; un corte deja hecho lo hecho.
 */
class ProcessResetStockFilteredJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Segundos máximos de una tanda.
     *
     * @var int
     */
    public $timeout = 300;

    /**
     * Sin reintentos: reintentar una tanda a medias duplicaría movimientos de reseteo.
     *
     * @var int
     */
    public $tries = 1;

    /** @var int Dueño de los artículos. */
    protected $owner_user_id;

    /** @var int Usuario que pidió el reseteo (recibe el aviso). */
    protected $auth_user_id;

    /** @var array Filtros del listado. */
    protected $filters;

    /** @var int Tope de id fijado al arrancar. */
    protected $id_limit;

    /** @var int Último id procesado por la tanda anterior. */
    protected $last_id;

    /** @var int Id del proceso en segundo plano. */
    protected $process_id;

    /** @var int Artículos procesados hasta antes de esta tanda. */
    protected $processed_before;

    /** @var int Artículos que fallaron hasta antes de esta tanda. */
    protected $errors_before;

    /**
     * @param int $owner_user_id Dueño de los artículos.
     * @param int $auth_user_id Usuario que lo pidió.
     * @param array $filters Filtros del listado.
     * @param int $id_limit Tope de id fijado al arrancar.
     * @param int $last_id Último id procesado (0 la primera vez).
     * @param int $process_id Id del proceso en segundo plano.
     * @param int $processed_before Procesados acumulados.
     * @param int $errors_before Fallidos acumulados.
     */
    public function __construct($owner_user_id, $auth_user_id, array $filters, $id_limit, $last_id, $process_id, $processed_before, $errors_before)
    {
        $this->owner_user_id    = (int) $owner_user_id;
        $this->auth_user_id     = (int) $auth_user_id;
        $this->filters          = $filters;
        $this->id_limit         = (int) $id_limit;
        $this->last_id          = (int) $last_id;
        $this->process_id       = (int) $process_id;
        $this->processed_before = (int) $processed_before;
        $this->errors_before    = (int) $errors_before;
    }

    /**
     * Procesa la tanda, avanza el proceso y encadena la siguiente o cierra.
     *
     * @return void
     */
    public function handle()
    {
        $batch = ResetStockFilteredHelper::process_batch(
            $this->owner_user_id,
            $this->auth_user_id,
            $this->filters,
            $this->id_limit,
            $this->last_id
        );

        /** Acumulados hasta esta tanda inclusive. */
        $processed = $this->processed_before + $batch['count'];
        $errors = $this->errors_before + $batch['errors'];

        if ($batch['count'] == ResetStockFilteredHelper::BATCH_SIZE) {

            BackgroundProcessHelper::avanzar($this->process_id, $processed, [
                'etapa'     => 'Poniendo el stock en cero',
                'resultado' => ['con_error' => $errors],
            ]);

            self::dispatch(
                $this->owner_user_id,
                $this->auth_user_id,
                $this->filters,
                $this->id_limit,
                $batch['last_id'],
                $this->process_id,
                $processed,
                $errors
            );

            return;
        }

        // Tanda corta: no queda nada. Se cierra el proceso y se avisa una sola vez.
        BackgroundProcessHelper::completar($this->process_id, ['con_error' => $errors], 'Terminado');

        $text = 'Se puso en cero el stock de ' . $processed . ' artículos';

        if ($errors > 0) {
            $text .= ' (' . $errors . ' no se pudieron procesar)';
        }

        $this->notify_owner($text, $errors > 0 ? 'warning' : 'success');
    }

    /**
     * Red de seguridad: si el job muere (timeout, OOM, worker reiniciado) el proceso queda como fallido y se avisa.
     * Idempotente: `fallar()` no pisa un proceso ya cerrado.
     *
     * @param \Throwable|null $e
     * @return void
     */
    public function failed($e)
    {
        Log::error('ProcessResetStockFilteredJob: falló el reseteo de stock del dueño ' . $this->owner_user_id . ': ' . (!is_null($e) ? $e->getMessage() : 'sin detalle'));

        BackgroundProcessHelper::fallar($this->process_id, 'No se pudo terminar de poner el stock en cero: ' . (!is_null($e) ? $e->getMessage() : 'el proceso se interrumpió'));

        $this->notify_owner('No se pudo terminar de poner el stock en cero. Revisá qué artículos quedaron con stock y volvé a probar.', 'danger');
    }

    /**
     * Aviso al dueño (sólo para quien lo pidió). Nunca tira: un aviso perdido no puede voltear el job.
     *
     * @param string $text Mensaje.
     * @param string $color Variante de color (success | warning | danger).
     * @return void
     */
    protected function notify_owner($text, $color)
    {
        try {
            $owner = User::find($this->owner_user_id);

            if (is_null($owner)) {
                return;
            }

            $owner->notify(new GlobalNotification([
                'message_text'          => $text,
                'color_variant'         => $color,
                'functions_to_execute'  => [['btn_text' => 'Entendido', 'btn_variant' => 'primary']],
                'info_to_show'          => [],
                'owner_id'              => $owner->id,
                'is_only_for_auth_user' => $this->auth_user_id,
            ]));
        } catch (\Throwable $e) {
            Log::warning('ProcessResetStockFilteredJob: no se pudo avisar al dueño: ' . $e->getMessage());
        }
    }
}
