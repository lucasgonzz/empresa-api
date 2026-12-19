<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\asistente_ia\AvisoDeChatsSinAtenderIaHelper;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Misión asistente-diario-20261219 (Z2): registra el aviso «tenés clientes esperando que les contestes» para cada dueño.
 *
 * Corre cada hora (Kernel). Por cada dueño (sólo owners, nunca empleados) deja, si corresponde, UNA fila de aviso con los chats
 * que tienen un seguimiento sin atender hace más de 2 horas; el admin la manda por el canal de recordatorios del asistente.
 * Todas las condiciones (extensión, agente de clientes activo, saldo de IA, canal vivo, horario comercial) las valida el helper.
 */
class AvisarChatsSinAtender extends Command
{
    /**
     * Firma del comando.
     *
     * @var string
     */
    protected $signature = 'whatsapp:avisar-chats-sin-atender';

    /**
     * Descripción para el listado de artisan.
     *
     * @var string
     */
    protected $description = 'Registra el aviso al dueño con los chats de WhatsApp que esperan respuesta hace más de 2 horas';

    /**
     * Recorre los dueños y registra el aviso de cada uno.
     *
     * @return int
     */
    public function handle()
    {
        // El código puede llegar antes que la migración: sin tabla o columna no hay nada que hacer.
        if (!Schema::hasTable('ai_avisos_del_asistente') || !Schema::hasTable('whatsapp_chats') || !Schema::hasColumn('whatsapp_chats', 'follow_up_avisado_at')) {

            $this->info('whatsapp:avisar-chats-sin-atender: falta la tabla de avisos o la columna follow_up_avisado_at. Se omite.');

            return 0;
        }

        // Cuántos dueños recibieron un aviso nuevo en esta corrida.
        $avisados = 0;

        // Sólo owners (owner_id null): los empleados no tienen avisos propios.
        User::query()->whereNull('owner_id')->chunkById(200, function ($duenos) use (&$avisados) {

            foreach ($duenos as $dueno) {

                try {

                    if (!is_null(AvisoDeChatsSinAtenderIaHelper::registrar($dueno))) {

                        $avisados++;
                    }

                } catch (\Throwable $e) {

                    // Un dueño con problemas no frena a los demás; el log no lleva datos del cliente.
                    Log::warning('whatsapp:avisar-chats-sin-atender: falló un dueño.', [
                        'owner_id' => $dueno->id,
                        'error'    => $e->getMessage(),
                    ]);
                }
            }
        });

        $this->info('whatsapp:avisar-chats-sin-atender: dueños avisados: ' . $avisados);

        return 0;
    }
}
