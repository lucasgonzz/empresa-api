<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\asistente_ia\AsistenteCanalHelper;
use App\Services\Meta\MetaPublicacionService;
use Illuminate\Console\Command;

/**
 * Publica en Facebook e Instagram las publicaciones programadas del dueño cuya hora ya llegó (misión
 * meta-conexion-clientes, 10/12/2026).
 *
 * El Kernel lo agenda cada minuto dentro del bloque de Agentes de IA, y sólo si hay una programada vencida (cero
 * procesos nuevos cuando no hay nada que hacer). Cada fila se toma con `lockForUpdate` y pasa a `publicando`
 * antes de hablar con Meta: dos corridas a la vez no publican dos veces. Los fallos se reintentan hasta 3 veces
 * y un token vencido deja la conexión en «Reconectar». Toda la lógica vive en `MetaPublicacionService`.
 *
 * Sólo trabaja para el dueño de esta instancia (`config('app.USER_ID')`): hay bases compartidas entre comercios.
 */
class PublicarPublicacionesMetaProgramadas extends Command
{
    protected $signature = 'meta:publicar-programadas';

    protected $description = 'Publica en Facebook e Instagram las publicaciones programadas cuya hora ya llegó.';

    /**
     * @param  \App\Services\Meta\MetaPublicacionService  $servicio
     * @return int
     */
    public function handle(MetaPublicacionService $servicio)
    {
        $dueno = AsistenteCanalHelper::dueno();

        if (!$dueno) {

            $this->line('No se pudo decidir de qué comercio son las publicaciones (falta el dueño de la instancia): no se publica nada.');

            return 0;
        }

        $procesadas = $servicio->publicar_vencidas((int) $dueno->id);

        $this->info('Publicaciones programadas procesadas: ' . $procesadas . '.');

        return 0;
    }
}
