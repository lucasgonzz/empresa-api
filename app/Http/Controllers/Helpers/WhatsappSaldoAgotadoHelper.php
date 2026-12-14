<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\asistente_ia\TopeDeTokensHelper;
use App\Models\User;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Corte del agente de WhatsApp para clientes cuando se agota el saldo mensual del plan de Agentes
 * (misión whatsapp-corte-saldo-agotado, 14/12/2026).
 *
 * Los tokens del agente suman al gasto del mes (`TopeDeTokensHelper::gasto_del_mes`), pero hasta esta
 * misión el agente seguía contestando con el saldo en cero, mientras que el asistente personal, Serper
 * y las imágenes ya se cortaban. Acá vive toda la regla; el job de respuesta y el controlador sólo la
 * llaman:
 *   - corta si el saldo del DUEÑO está agotado (un empleado se resuelve a su dueño; sin tope efectivo
 *     nunca corta);
 *   - no corta el modo demostración ni los chats de prueba;
 *   - si la consulta del saldo falla, el agente sigue (falla hacia abierto) y queda un warning;
 *   - no hay estado persistido de «cortado»: se evalúa en cada turno, así que al reponerse el saldo
 *     el agente vuelve solo.
 */
class WhatsappSaldoAgotadoHelper
{
    /** La nota que queda en el chat (consulta) para que la persona sepa que le toca contestar. */
    const NOTA_DEL_CHAT = 'El saldo de IA del mes se agotó: contestá vos.';

    /** El mensaje de «Sugerir respuesta» cuando el saldo está agotado. */
    const MENSAJE_SUGERENCIA = 'Se agotó el saldo de IA de este mes de tu plan: no se pueden generar sugerencias. Podés escribirle vos al cliente.';

    /** El mensaje de «Resumen» cuando el saldo está agotado. */
    const MENSAJE_RESUMEN = 'Se agotó el saldo de IA de este mes de tu plan: no se puede generar el resumen.';

    /** Código estable que el frontend puede usar para distinguir este 422 de otros. */
    const CODIGO = 'saldo_agotado';

    /**
     * Dice si hay que cortar la generación con modelo para este chat.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @param  \App\Models\WhatsappBotConfig|null  $config  Configuración del bot (null si no se pudo resolver).
     * @return bool  true si el saldo del dueño está agotado y el chat no está exento.
     */
    public static function corta(WhatsappChat $chat, $config): bool
    {
        // Los chats de prueba (simulación) nunca se cortan.
        if ($chat->is_test) {
            return false;
        }

        // El modo demostración tampoco: no gasta saldo real de nadie.
        if (!is_null($config) && $config->esta_en_modo_demostracion()) {
            return false;
        }

        return self::saldo_agotado_del_dueno((int) $chat->user_id);
    }

    /**
     * Consulta si el saldo del plan está agotado para el dueño de ese usuario (un empleado se resuelve a su dueño).
     * Si la consulta falla devuelve false (el agente sigue) y deja un warning.
     *
     * @param  int|string  $user_id  Id del usuario dueño del chat (puede ser un empleado).
     * @return bool
     */
    public static function saldo_agotado_del_dueno($user_id): bool
    {
        try {

            $usuario = User::find((int) $user_id);

            if (is_null($usuario)) {

                return false;
            }

            // El plan vive en el dueño: si es un empleado se sube a su dueño.
            $dueno = $usuario;

            if (!empty($usuario->owner_id)) {

                $dueno = User::find((int) $usuario->owner_id);

                if (is_null($dueno)) {

                    return false;
                }
            }

            return (bool) TopeDeTokensHelper::saldo_agotado($dueno);

        } catch (\Throwable $e) {

            Log::warning('WhatsappSaldoAgotadoHelper: no se pudo consultar el saldo, el agente sigue.', [
                'user_id' => $user_id,
                'error'   => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Deja el chat marcado como consulta con la nota del saldo agotado, para que lo atienda una persona.
     * No crea mensajes ni toca el entrante. Sólo actúa si el token sigue vigente y hay un entrante sin responder.
     * Nunca lanza.
     *
     * @param  int  $chat_id  Id del chat.
     * @param  int  $schedule_token  Token del turno que corre el job.
     * @return bool  true si se guardó la marca.
     */
    public static function dejar_para_atencion_humana(int $chat_id, int $schedule_token): bool
    {
        try {

            // Último chat guardado dentro de la transacción (para difundir afuera).
            $guardado = null;

            DB::transaction(function () use ($chat_id, $schedule_token, &$guardado) {

                $chat = WhatsappChat::whereKey($chat_id)->lockForUpdate()->first();

                // Si el cliente escribió de nuevo (token distinto) este turno ya no manda.
                if (is_null($chat) || (int) $chat->ai_schedule_token !== $schedule_token) {

                    return;
                }

                if (!self::tiene_entrante_sin_responder($chat)) {

                    return;
                }

                // mark_follow_up modifica en memoria y no degrada un pedido a consulta.
                if ($chat->mark_follow_up(WhatsappChat::FOLLOW_UP_CONSULTA, self::NOTA_DEL_CHAT)) {

                    $chat->save();
                    $guardado = $chat;
                }
            });

            if (!is_null($guardado)) {

                WhatsappChatHelper::broadcast_update((int) $guardado->user_id, $guardado);

                return true;
            }

            return false;

        } catch (\Throwable $e) {

            Log::warning('WhatsappSaldoAgotadoHelper: no se pudo dejar el chat para atención humana.', [
                'chat_id' => $chat_id,
                'error'   => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Dice si lo último del chat (sin contar borradores a confirmar ni historial importado) es un entrante.
     * Misma regla que `has_unanswered_inbound` del job.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return bool
     */
    protected static function tiene_entrante_sin_responder(WhatsappChat $chat): bool
    {
        $ultimo = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)
            ->where(function ($query) {
                $query->whereNull('ai_status')->orWhere('ai_status', '!=', 'a_confirmar');
            })
            ->where(function ($query) {
                $query->whereNull('source')->orWhere('source', '!=', 'historial');
            })
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->first();

        return !is_null($ultimo) && $ultimo->direction === 'in';
    }
}
