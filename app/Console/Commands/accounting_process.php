<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingProcessor;
use Illuminate\Console\Command;

/**
 * Procesa la bandeja de eventos contables (mision contabilidad-nucleo, b1): genera, revierte o
 * rehace los asientos de los comprobantes que cambiaron. Descarta los eventos de dueños sin la
 * extension `contabilidad`. Se agenda cada minuto en `Kernel` (solo si el comercio tiene la
 * extension y hay eventos pendientes) y se puede correr a mano: `php artisan contabilidad:procesar`.
 */
class accounting_process extends Command
{
    /**
     * Nombre del comando.
     *
     * @var string
     */
    protected $signature = 'contabilidad:procesar';

    /**
     * Descripcion del comando.
     *
     * @var string
     */
    protected $description = 'Genera los asientos contables de los comprobantes que cambiaron';

    /**
     * Procesa lotes de 500 hasta vaciar lo pendiente (con tope de pasadas por corrida).
     *
     * @return int
     */
    public function handle()
    {
        $total = 0;
        $passes = 0;

        do {
            $taken = AccountingProcessor::process_pending(null, 500);
            $total += $taken;
            $passes++;
        } while ($taken >= 500 && $passes < 40);

        $this->info('contabilidad:procesar: '.$total.' evento(s)');

        return 0;
    }
}
