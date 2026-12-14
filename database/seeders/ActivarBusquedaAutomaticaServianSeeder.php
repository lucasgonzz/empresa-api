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

        // Cada empleado usa el valor de su dueño y no necesita un cambio en su fila.
        DB::table('users')
            ->whereNull('owner_id')
            ->where('global_search_auto_enabled', false)
            ->update(['global_search_auto_enabled' => true]);
    }
}
