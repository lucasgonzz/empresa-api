<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\fixed_assets\FixedAssetDepreciationHelper;
use App\Http\Controllers\Helpers\fixed_assets\FixedAssetGate;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Amortiza los bienes de uso (mision bienes-de-uso, d2): crea las cuotas que faltan de cada bien desde su alta
 * hasta un mes (por defecto el anterior al actual) y, si el dueño usa contabilidad, avisa al motor para que genere
 * el asiento de cada corrida.
 *
 * Idempotente: correrlo dos veces en el mismo mes crea una sola cuota por bien. Itera SOLO los dueños (owner_id
 * null) que tienen la extension `bienes_de_uso`, de a 200. Nunca amortiza el mes en curso ni futuros. Agendado
 * el dia 1 de cada mes a las 04:40 en `Kernel` (solo con la extension); tambien se corre a mano:
 * `php artisan bienes-uso:amortizar --periodo=2027-03 --user_id=12`.
 */
class fixed_assets_depreciate extends Command
{
    /**
     * Nombre y opciones del comando.
     *
     * @var string
     */
    protected $signature = 'bienes-uso:amortizar {--periodo= : AAAA-MM hasta el que se amortiza (por defecto, el mes anterior al actual)} {--user_id= : Solo este dueño}';

    /**
     * Descripcion del comando.
     *
     * @var string
     */
    protected $description = 'Crea las cuotas de amortizacion de bienes de uso que faltan (idempotente, solo dueños con la extension bienes_de_uso)';

    /**
     * Amortiza a cada dueño con la extension.
     *
     * @return int  0 si anduvo, 1 si el periodo no es valido.
     */
    public function handle()
    {
        $period = $this->option('periodo');
        $period = ($period === null || $period === '') ? FixedAssetDepreciationHelper::last_allowed_period() : (string) $period;

        try {
            FixedAssetDepreciationHelper::assert_period_allowed($period);
        } catch (\DomainException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $only_user = $this->option('user_id');
        $enabled = FixedAssetGate::owner_ids();

        User::whereNull('owner_id')->whereIn('id', count($enabled) ? $enabled : [0])->chunkById(200, function ($owners) use ($period, $only_user) {

            foreach ($owners as $owner) {

                if ($only_user !== null && $only_user !== '' && (int) $only_user !== (int) $owner->id) {
                    continue;
                }

                $created = FixedAssetDepreciationHelper::depreciate_until($owner->id, $period);

                // Las corridas cuya fecha ya paso y siguen sin asiento (p. ej. la anual) se vuelven a pedir.
                FixedAssetDepreciationHelper::renotify_runs_without_entry($owner->id);

                $this->line('BIENES_USO_AMORTIZADOS owner='.$owner->id.' periodo='.$period.' cuotas='.$created);
            }
        });

        return 0;
    }
}
