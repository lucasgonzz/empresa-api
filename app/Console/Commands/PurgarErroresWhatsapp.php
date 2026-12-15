<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\WhatsappErrorEventHelper;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Retención de los errores de WhatsApp (misión errores-whatsapp-resumen): borra los errores ya RESUELTOS hace más de
 * N días (60 por defecto). Los errores sin resolver no vencen nunca: siguen mostrándose hasta que alguien los atienda.
 *
 * Itera sólo los dueños (`owner_id IS NULL`) con `chunkById`, sin recorrer todos los usuarios. Sale en una línea si la tabla
 * todavía no existe (el código puede llegar antes que la migración).
 */
class PurgarErroresWhatsapp extends Command
{
    /**
     * Nombre y firma del comando.
     *
     * @var string
     */
    protected $signature = 'whatsapp:purgar-errores {--dias=60 : Días que se conserva un error resuelto}';

    /**
     * Descripción para `php artisan list`.
     *
     * @var string
     */
    protected $description = 'Borra los errores de WhatsApp resueltos hace más de N días (60 por defecto)';

    /**
     * Ejecuta la purga.
     *
     * @return int  0 siempre que corra (también si no hay tabla).
     */
    public function handle()
    {
        if (! Schema::hasTable('whatsapp_error_events')) {
            $this->line('whatsapp_error_events no existe todavía: nada que purgar.');

            return 0;
        }

        // Días de retención: un valor inválido o menor a 1 cae al valor por defecto.
        $dias = (int) $this->option('dias');
        if ($dias < 1) {
            $dias = WhatsappErrorEventHelper::DIAS_RETENCION_RESUELTOS;
        }

        // Total de filas borradas entre todos los dueños.
        $total = 0;

        User::query()->whereNull('owner_id')->chunkById(200, function ($users) use ($dias, &$total) {
            foreach ($users as $user) {
                $total += WhatsappErrorEventHelper::purgar_resueltos($user->id, $dias);
            }
        });

        $this->info('Errores de WhatsApp resueltos purgados (más de ' . $dias . ' días): ' . $total);

        return 0;
    }
}
