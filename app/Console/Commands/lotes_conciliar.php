<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\lotes\ConciliarLotesHelper;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Concilia el stock de los articulos con lotes contra la suma de sus lotes (mision
 * lotes-formulas-remitos, a1). Ver `ConciliarLotesHelper`.
 *
 * Itera SOLO los dueños (owner_id null) que tienen la extension `lotes_vencimientos`, de a 200.
 * Idempotente. Programado todos los dias a las 04:10 en `Kernel`, y se puede correr a mano:
 * `php artisan lotes:conciliar`.
 */
class lotes_conciliar extends Command
{
    /**
     * Nombre del comando.
     *
     * @var string
     */
    protected $signature = 'lotes:conciliar';

    /**
     * Descripcion del comando.
     *
     * @var string
     */
    protected $description = 'Manda al lote "Sin identificar" la diferencia entre el stock y la suma de lotes de los articulos con lotes';

    /**
     * Ejecuta la conciliacion de cada dueño con la extension.
     *
     * @return int
     */
    public function handle()
    {
        // Ajustes hechos en total.
        $ajustes = 0;

        User::whereNull('owner_id')->chunkById(200, function ($duenos) use (&$ajustes) {

            foreach ($duenos as $dueno) {

                $tiene_extension = $dueno->extencions()->where('slug', 'lotes_vencimientos')->exists();

                if ($tiene_extension) {
                    $ajustes += ConciliarLotesHelper::conciliar_dueno($dueno->id);
                }
            }
        });

        $this->info('lotes:conciliar: '.$ajustes.' ajuste(s)');

        return 0;
    }
}
