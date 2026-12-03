<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingGate;
use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingReconciler;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Concilia los asientos contables contra los documentos (mision contabilidad-nucleo, b1): reencola
 * lo reciente y lo que ya no existe y regenera lo que haya cambiado. Idempotente (se compara por
 * hash). Itera SOLO los dueños (owner_id null) con la extension `contabilidad`, de a 200. Se agenda
 * todas las noches a las 04:20 en `Kernel`; a mano: `php artisan contabilidad:conciliar --desde=2030-06-01`.
 */
class accounting_reconcile extends Command
{
    /**
     * Nombre y opciones del comando.
     *
     * @var string
     */
    protected $signature = 'contabilidad:conciliar {--owner= : Id del dueño (por defecto, todos los que tienen la extension)} {--desde= : Fecha Y-m-d desde la que revisar (por defecto, 45 dias)}';

    /**
     * Descripcion del comando.
     *
     * @var string
     */
    protected $description = 'Concilia y regenera los asientos contables contra los comprobantes';

    /**
     * Concilia a cada dueño con la extension.
     *
     * @return int
     */
    public function handle()
    {
        $since = $this->option('desde') ? (string) $this->option('desde') : null;
        $only_owner = $this->option('owner') ? (int) $this->option('owner') : null;
        $queued = 0;

        User::whereNull('owner_id')->chunkById(200, function ($owners) use (&$queued, $since, $only_owner) {

            foreach ($owners as $owner) {

                if (!is_null($only_owner) && (int) $owner->id !== $only_owner) {
                    continue;
                }

                if (AccountingGate::owner_enabled($owner->id)) {
                    $queued += AccountingReconciler::reconcile($owner->id, $since);
                }
            }
        });

        $this->info('contabilidad:conciliar: '.$queued.' documento(s) revisados');

        return 0;
    }
}
