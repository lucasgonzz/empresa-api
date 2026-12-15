<?php

namespace App\Console\Commands;

use App\Models\MetaObjetoPublicitario;
use App\Models\User;
use App\Services\Meta\MetaVigilanciaService;
use Illuminate\Console\Command;

/**
 * Vigila cada hora las campañas de Meta que armó el asistente (misión meta-campanas-agente, 14/12/2026): pausa solo lo
 * rechazado o lo que gasta sin rendir, y avisa cuando una campaña se acerca a su tope. NUNCA activa nada.
 *
 * El Kernel lo agenda con `->hourly()` y sólo si el interruptor de anuncios está prendido y hay algún objeto ACTIVE en el
 * registro; igual el comando lo vuelve a comprobar. Sólo recorre dueños (`owner_id IS NULL`) con objetos ACTIVE, en lotes.
 * Toda la lógica vive en `MetaVigilanciaService`.
 */
class VigilarCampanasMeta extends Command
{
    protected $signature = 'meta:vigilar-campanas';

    protected $description = 'Pausa los anuncios rechazados o que gastan sin rendir y avisa de las campañas cerca de su tope.';

    /**
     * @param  \App\Services\Meta\MetaVigilanciaService  $servicio
     * @return int
     */
    public function handle(MetaVigilanciaService $servicio)
    {
        if (!config('services.meta.anuncios_disponibles') || !MetaVigilanciaService::hay_activos()) {

            return 0;
        }

        $avisos = 0;

        // Sólo los dueños que tienen algo ACTIVE en el registro.
        $con_activos = MetaObjetoPublicitario::where('estado_meta', 'ACTIVE')->select('owner_id');

        User::query()->whereNull('owner_id')->whereIn('id', $con_activos)->chunkById(200, function ($duenos) use ($servicio, &$avisos) {

            foreach ($duenos as $dueno) {

                try {

                    $avisos += $servicio->vigilar($dueno);

                } catch (\Throwable $e) {

                    // Un dueño con problemas no frena a los demás.
                    $this->warn('No se pudo vigilar al dueño ' . $dueno->id . ': ' . $e->getMessage());
                }
            }
        });

        $this->info('Avisos de vigilancia de Meta: ' . $avisos . '.');

        return 0;
    }
}
