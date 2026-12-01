<?php

namespace App\Events;

use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Avisa en tiempo real al módulo de WhatsApp de empresa-spa (grupo 137) que un chat
 * tiene novedades: mensaje entrante nuevo, respuesta de IA o manual enviada, o cambio
 * de estado de entrega de un mensaje ya enviado. Canal privado por dueño (`whatsapp.{owner_id}`)
 * para que solo el dueño y sus empleados puedan escucharlo (autorización en `routes/channels.php`).
 */
class WhatsappChatUpdated implements ShouldBroadcastNow
{
    use Dispatchable, SerializesModels;

    /** @var int Id del usuario dueño (owner) del chat; define el canal. */
    public $owner_id;

    /** @var WhatsappChat Chat afectado (se manda resumido en broadcastWith). */
    public $chat;

    /** @var WhatsappChatMessage|null Mensaje nuevo o actualizado; null si el evento es solo del chat. */
    public $message;

    /**
     * @param  int  $owner_id  Dueño de la cuenta (mismo criterio que `whatsapp_chats.user_id`).
     * @param  WhatsappChat  $chat  Chat que cambió.
     * @param  WhatsappChatMessage|null  $message  Mensaje nuevo o cuyo estado cambió, si aplica.
     */
    public function __construct(int $owner_id, WhatsappChat $chat, WhatsappChatMessage $message = null)
    {
        $this->owner_id = $owner_id;
        $this->chat = $chat;
        $this->message = $message;
    }

    /**
     * Canal privado por dueño: solo el owner y sus empleados pueden suscribirse
     * (ver autorización en `routes/channels.php`).
     *
     * @return PrivateChannel
     */
    public function broadcastOn()
    {
        return new PrivateChannel('whatsapp.'.$this->owner_id);
    }

    /**
     * Nombre corto del evento para `Echo.private('whatsapp.'+ownerId).listen('.WhatsappChatUpdated', ...)`.
     *
     * @return string
     */
    public function broadcastAs()
    {
        return 'WhatsappChatUpdated';
    }

    /**
     * Payload liviano: no se manda el chat completo con relaciones, solo lo que el
     * front necesita para actualizar la lista y la conversación abierta sin pedir
     * de nuevo el endpoint completo.
     *
     * `estado_pendiente` (misión whatsapp-tablero-clientes) viaja siempre acá: es lo que
     * mantiene el tablero y el resaltado de la fila al día EN VIVO ante cualquier cambio
     * (entrante nuevo, respuesta pendiente generada, confirmada, descartada o fallida),
     * sin depender de que el front vuelva a pedir el índice completo. `follow_up*` (misión
     * senal-pedidos-y-consultas-del-agente) cumple el mismo papel para el tablero de pedidos y consultas y
     * el número del menú.
     *
     * @return array
     */
    public function broadcastWith()
    {
        return [
            'chat_id' => $this->chat->id,
            'message' => $this->message,
            'chat' => [
                'id' => $this->chat->id,
                'is_test' => $this->chat->is_test,
                'ai_enabled' => $this->chat->ai_enabled,
                'ai_mode' => $this->chat->ai_mode,
                'unread_count' => $this->chat->unread_count,
                'last_message_at' => $this->chat->last_message_at,
                'estado_pendiente' => $this->chat->estado_pendiente(),
                // Seguimiento que el agente dejó para que una persona atienda (misión
                // senal-pedidos-y-consultas-del-agente): 'pedido' | 'consulta' | null. Viaja SIEMPRE, también
                // cuando es null: es la forma en que el front se entera de que una persona lo apagó.
                'follow_up' => $this->chat->follow_up,
                'follow_up_note' => $this->chat->follow_up_note,
                'follow_up_at' => $this->chat->follow_up_at,
                // Progreso de la respuesta del agente (misión whatsapp-progreso-modo-inicial): 'esperando' |
                // 'generando' | null, con los segundos que faltan (sólo en 'esperando', calculados en el servidor) y el
                // token del turno, para que el front descarte un aviso viejo que llega fuera de orden. Viajan SIEMPRE,
                // también en null: es la forma en que la viñeta se entera de que hay que apagarse.
                'ai_progress' => $this->chat->ai_progress,
                'ai_progress_remaining' => $this->chat->ai_progress_remaining,
                'ai_schedule_token' => (int) $this->chat->ai_schedule_token,
            ],
        ];
    }
}
