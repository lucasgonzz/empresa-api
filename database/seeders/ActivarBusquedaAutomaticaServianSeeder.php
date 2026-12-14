<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ActivarBusquedaAutomaticaServianSeeder extends Seeder
{
    /** Activa la opción en la actualización de Servian, en cualquiera de sus dos frentes. */
    public function run(): void
    {
        /** Host de la API, aun cuando la URL termine en /public. */
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (!in_array($host, ['api-servian.comerciocity.com', 'api-servian2.comerciocity.com'], true)) {
            return;
        }

        /** ID que Admin pasa en USER_ID para el cliente de este despliegue. */
        $configured_id = config('app.USER_ID');
        if (!is_int($configured_id) && !is_string($configured_id)) {
            return;
        }

        /** ID validado antes de escribir en una base que puede tener varios comercios. */
        $owner_id = filter_var($configured_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($owner_id === false) {
            return;
        }

        // Cada empleado usa la opción del dueño y conserva su propia fila.
        DB::table('users')
            ->where('id', $owner_id)
            ->whereNull('owner_id')
            ->where('global_search_auto_enabled', false)
            ->update(['global_search_auto_enabled' => true]);
    }
}
