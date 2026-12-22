<?php

namespace App\Console\Commands;

use App\Services\BusinessHoursAdminSync;
use Illuminate\Console\Command;

/**
 * `horarios:enviar-al-admin`: manda al admin el horario que el negocio editó en su sistema, si quedó pendiente.
 */
class EnviarHorariosAlAdmin extends Command
{
    /** @var string */
    protected $signature = 'horarios:enviar-al-admin';

    /** @var string */
    protected $description = 'Envía al admin el horario comercial editado en el sistema que todavía no confirmó';

    /**
     * Corre un intento de envío. Sin URL, clave, columna o pendiente no hace nada y sale bien.
     *
     * @param  \App\Services\BusinessHoursAdminSync  $sync
     * @return int
     */
    public function handle(BusinessHoursAdminSync $sync)
    {
        $sync->enviar();

        return 0;
    }
}
