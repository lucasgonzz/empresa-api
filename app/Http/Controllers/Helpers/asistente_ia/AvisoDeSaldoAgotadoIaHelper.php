<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiAvisoDelAsistente;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Aviso al dueño «se agotó el saldo de IA y tu agente de WhatsApp dejó de contestar solo»
 * (misión whatsapp-corte-saldo-agotado, 14/12/2026).
 *
 * Viaja por el canal de recordatorios del asistente (`recordatorios-pendientes` / `recordatorios/avisado`),
 * que el admin ya consume: para el admin el `id` es opaco, así que no hace falta cambio allá. Una fila de
 * `ai_avisos_del_asistente` por dueño y mes (`tipo = saldo_agotado_whatsapp`, `uuid = YYYY-MM`) es a la
 * vez la marca de «hay que avisar» (nace sin sellar) y el sello (se completa `avisado_por_whatsapp_at`).
 * «Una vez» es una vez por dueño y por mes, aunque el saldo se reponga y se vuelva a agotar.
 */
class AvisoDeSaldoAgotadoIaHelper
{
    /** Prefijo del id del ítem; el id completo es el prefijo más el período `YYYY-MM`. */
    const PREFIJO_ID = 'recordatorio:saldo_agotado_whatsapp:';

    /** Ruta de la app a la que lleva el aviso. */
    const RUTA = '/whatsapp';

    /** Detalle de una sola línea (es la variable de la plantilla del admin). */
    const DETALLE = 'Se agotó el saldo de IA del mes: tu agente de WhatsApp dejó de contestar solo y los chats quedan para que los atiendas vos';

    /** Texto que se manda y que queda en la conversación del dueño. */
    const TEXTO = "⚠️ Se agotó el saldo de IA de este mes de tu plan de Agentes, así que tu agente de WhatsApp dejó de contestarles solo a tus clientes. Los mensajes nuevos te quedan en WhatsApp como consultas para que los contestes vos. Vuelve a contestar solo cuando se renueve el saldo el mes que viene o si ampliás tu plan: si querés ampliarlo, escribinos.";

    /**
     * El período en curso con la forma `YYYY-MM`.
     *
     * @return string
     */
    protected static function periodo_actual(): string
    {
        return Carbon::now()->format('Y-m');
    }

    /**
     * Resuelve al dueño del plan a partir de un usuario (un empleado sube a su dueño).
     *
     * @param  int|string  $user_id
     * @return \App\Models\User|null
     */
    protected static function resolver_dueno($user_id)
    {
        $usuario = User::find((int) $user_id);

        if (!is_null($usuario) && !empty($usuario->owner_id)) {

            return User::find((int) $usuario->owner_id);
        }

        return $usuario;
    }

    /**
     * Registra el aviso del período en curso si el dueño todavía no tiene uno (sellado o no).
     * Dos jobs simultáneos se serializan con el lock del dueño. Nunca lanza.
     *
     * @param  int|string  $user_id  Dueño o empleado del chat cortado.
     * @return void
     */
    public static function registrar($user_id): void
    {
        try {

            $dueno = self::resolver_dueno($user_id);

            if (is_null($dueno)) {

                return;
            }

            DB::transaction(function () use ($dueno) {

                // Serializa dos cortes casi juntos del mismo dueño.
                User::whereKey($dueno->id)->lockForUpdate()->first();

                $periodo = self::periodo_actual();

                $existe = AiAvisoDelAsistente::where('owner_id', (int) $dueno->id)
                    ->where('tipo', AiAvisoDelAsistente::TIPO_SALDO_AGOTADO_WHATSAPP)
                    ->where('uuid', $periodo)
                    ->exists();

                if ($existe) {

                    return;
                }

                AiAvisoDelAsistente::create([
                    'uuid'                    => $periodo,
                    'owner_id'                => (int) $dueno->id,
                    'tipo'                    => AiAvisoDelAsistente::TIPO_SALDO_AGOTADO_WHATSAPP,
                    'texto'                   => self::TEXTO,
                    'avisado_por_whatsapp_at' => null,
                ]);
            });

        } catch (\Throwable $e) {

            Log::warning('AvisoDeSaldoAgotadoIaHelper: no se pudo registrar el aviso.', [
                'user_id' => $user_id,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * El ítem a ofrecer al admin: la fila sin sellar del período actual, sólo si el saldo sigue agotado.
     * Nunca lanza.
     *
     * @param  \App\Models\User  $dueno
     * @return array<int, array{momento: \Carbon\Carbon, item: array}>
     */
    public static function pendientes(User $dueno): array
    {
        try {

            $fila = AiAvisoDelAsistente::where('owner_id', (int) $dueno->id)
                ->where('tipo', AiAvisoDelAsistente::TIPO_SALDO_AGOTADO_WHATSAPP)
                ->where('uuid', self::periodo_actual())
                ->whereNull('avisado_por_whatsapp_at')
                ->first();

            if (is_null($fila)) {

                return [];
            }

            // Con el saldo repuesto ya no hay nada que avisar.
            if (!TopeDeTokensHelper::saldo_agotado($dueno)) {

                return [];
            }

            $momento = Carbon::parse($fila->created_at);
            $conversacion = AsistenteCanalHelper::conversacion_vigente($dueno);

            return [[
                'momento' => $momento,
                'item'    => [
                    'id'                 => self::PREFIJO_ID . $fila->uuid,
                    'tarea_id'           => null,
                    'fecha'              => $momento->format('Y-m-d'),
                    'hora'               => $momento->format('H:i'),
                    'detalle'            => self::DETALLE,
                    'texto'              => self::TEXTO,
                    'ai_conversation_id' => is_null($conversacion) ? null : (int) $conversacion->id,
                    'ruta'               => self::RUTA,
                ],
            ]];

        } catch (\Throwable $e) {

            Log::warning('AvisoDeSaldoAgotadoIaHelper: no se pudo armar el aviso pendiente.', [
                'owner_id' => $dueno->id,
                'error'    => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Dice si el id es de este canal.
     *
     * @param  mixed  $id
     * @return bool
     */
    public static function es_id_propio($id): bool
    {
        return strpos((string) $id, self::PREFIJO_ID) === 0;
    }

    /**
     * Sella el aviso como mandado y deja el texto en la conversación de WhatsApp del dueño, una sola vez.
     *
     * @param  \App\Models\User  $dueno
     * @param  mixed  $id  El id del contrato (`recordatorio:saldo_agotado_whatsapp:YYYY-MM`).
     * @param  mixed  $whatsapp_message_id  El wamid que salió, o null.
     * @return bool  false (el 404 del contrato) si el id está mal formado o ese período no tiene fila.
     */
    public static function marcar(User $dueno, $id, $whatsapp_message_id = null): bool
    {
        if (!self::es_id_propio($id)) {

            return false;
        }

        $periodo = substr((string) $id, strlen(self::PREFIJO_ID));

        if (!preg_match('/^\d{4}-\d{2}$/', $periodo)) {

            return false;
        }

        return DB::transaction(function () use ($dueno, $periodo, $whatsapp_message_id) {

            // El dueño bloqueado serializa dos sellos casi juntos (un reintento del admin).
            User::whereKey($dueno->id)->lockForUpdate()->first();

            $fila = AiAvisoDelAsistente::where('owner_id', (int) $dueno->id)
                ->where('tipo', AiAvisoDelAsistente::TIPO_SALDO_AGOTADO_WHATSAPP)
                ->where('uuid', $periodo)
                ->first();

            if (is_null($fila)) {

                return false;
            }

            // Ya sellado: idempotente.
            if (!is_null($fila->avisado_por_whatsapp_at)) {

                return true;
            }

            $conversacion = AsistenteCanalHelper::conversacion_vigente($dueno, true);

            if (is_null($conversacion)) {

                $conversacion = AiConversation::create([
                    'user_id'      => $dueno->id,
                    'auth_user_id' => $dueno->id,
                    'origen'       => AiConversation::ORIGEN_WHATSAPP,
                    'titulo'       => 'Saldo de IA del mes',
                ]);
            }

            $wamid = trim((string) $whatsapp_message_id);
            $wamid = $wamid === '' ? null : mb_substr($wamid, 0, 128);
            $ahora = Carbon::now();

            $fila->avisado_por_whatsapp_at = $ahora;
            $fila->whatsapp_message_id = $wamid;
            $fila->ai_conversation_id = (int) $conversacion->id;
            $fila->save();

            AiMessage::create([
                'ai_conversation_id'  => $conversacion->id,
                'rol'                 => 'assistant',
                'contenido'           => self::TEXTO,
                'estado'              => 'listo',
                'canal'               => AiMessage::CANAL_WHATSAPP,
                'whatsapp_message_id' => $wamid,
            ]);

            $conversacion->last_message_at = $ahora;
            $conversacion->save();

            return true;
        });
    }
}
