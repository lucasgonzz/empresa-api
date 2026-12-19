<?php

namespace App\Http\Controllers\Helpers;

use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\SupportTour;
use App\Services\SupportAgentesSync;
use App\Services\SupportTourService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class SupportSyncHelper
{
    /**
     * Headers para llamadas a admin-api /api/inbound/*.
     * Si hay ADMIN_API_OUTBOUND_KEY configurada, se envía X-Admin-Api-Key (útil al reactivar auth en ambos lados).
     *
     * @return array<string, string>
     */
    private static function admin_inbound_request_headers(): array
    {
        $headers = ['Accept' => 'application/json'];
        $outbound_key = config('services.admin_api.inbound_key');
        if (! empty($outbound_key)) {
            $headers['X-Admin-Api-Key'] = $outbound_key;
        }

        return $headers;
    }

    /**
     * Nombres de las variables de entorno que faltan para mandar un mensaje de soporte al admin.
     *
     * Sin efectos secundarios ni logs, y NUNCA devuelve valores (sólo nombres de variable), así que se puede
     * loguear sin filtrar secretos. Orden fijo: ADMIN_API_URL, ADMIN_API_CLIENT_UUID y, sólo si el cliente exige
     * clave (`require_api_key`), ADMIN_API_OUTBOUND_KEY.
     *
     * @return array<int, string>
     */
    public static function claves_faltantes(): array
    {
        // Lista que se va armando con lo que falta.
        $faltantes = [];

        if (empty(config('services.admin_api.url'))) {
            $faltantes[] = 'ADMIN_API_URL';
        }

        if (empty(config('services.admin_api.client_uuid'))) {
            $faltantes[] = 'ADMIN_API_CLIENT_UUID';
        }

        // Con autenticación por clave activada, la clave es obligatoria.
        if ((bool) config('services.admin_api.require_api_key', false) && empty(config('services.admin_api.inbound_key'))) {
            $faltantes[] = 'ADMIN_API_OUTBOUND_KEY';
        }

        return $faltantes;
    }

    /**
     * true si este sistema tiene toda la configuración para hablar con admin-api (si no, ningún mensaje de soporte sale nunca).
     *
     * @return bool
     */
    public static function configuracion_completa(): bool
    {
        return self::claves_faltantes() === [];
    }

    /**
     * Deja UN Log::error con la causa cuando un mensaje de soporte no se puede mandar por configuración faltante.
     *
     * Se llama sólo al crear el mensaje (asistente y chat de Ayuda), no desde el reintento de cada 5 minutos: así queda
     * un error por mensaje y el comando no inunda el log. El contexto lleva nombres de variable, nunca valores.
     *
     * @param  SupportMessage  $mensaje  El mensaje que no salió.
     * @param  string  $origen  De dónde vino: 'asistente' o 'chat_de_ayuda'.
     * @return void
     */
    public static function registrar_configuracion_faltante(SupportMessage $mensaje, string $origen): void
    {
        if (self::configuracion_completa()) {
            return;
        }

        Log::error('SupportSyncHelper: el mensaje de soporte no se pudo mandar al admin porque falta configuración.', [
            'support_message_id' => (int) $mensaje->id,
            'origen'             => $origen,
            'claves_faltantes'   => self::claves_faltantes(),
        ]);
    }

    /**
     * Envía un mensaje local a admin-api para mantener bandeja central sincronizada.
     *
     * @param SupportMessage $message
     * @return bool
     */
    public static function sync_message_to_admin(SupportMessage $message): bool
    {
        // Claves de entorno que faltan para hablar con admin-api (misma lógica que usa el aviso de «no llegó»).
        $claves_faltantes = self::claves_faltantes();

        // Si falta configuración, evita romper el flujo del usuario (mismos dos avisos de siempre).
        if (in_array('ADMIN_API_URL', $claves_faltantes, true) || in_array('ADMIN_API_CLIENT_UUID', $claves_faltantes, true)) {
            Log::warning('SupportSyncHelper: configuración incompleta para sync de soporte.');
            return false;
        }
        if (in_array('ADMIN_API_OUTBOUND_KEY', $claves_faltantes, true)) {
            Log::warning('SupportSyncHelper: falta inbound_key con ADMIN_SYNC_REQUIRE_API_KEY activo.');
            return false;
        }

        // Lee configuración compartida de integración con admin-api.
        $admin_url = config('services.admin_api.url');
        $outbound_key = config('services.admin_api.inbound_key');
        $client_uuid = config('services.admin_api.client_uuid');

        // Carga relaciones mínimas para construir payload robusto.
        $message->loadMissing('ticket', 'attachments', 'sender_user');

        $traspaso = $message->ticket && $message->ticket->origen === SupportTicket::ORIGEN_WHATSAPP;
        $identidad = $message->sender_user && (int) $message->agentes_version === SupportAgentesSync::VERSION
            ? SupportAgentesSync::identidad($message->sender_user)
            : null;
        if ($traspaso && $identidad === null) {
            return false;
        }

        // Metadata de adjuntos (sin binarios).
        $attachments_meta = $message->attachments->map(function ($attachment) {
            $meta = [
                'disk' => $attachment->disk,
                'path' => $attachment->path,
                'mime' => $attachment->mime,
                'size' => $attachment->size,
            ];
            /*
             * El nombre con el que el usuario subió el archivo (misión prueba-e2e-campana-imperio,
             * 11/11/2026). Clave nueva y opcional: solo viaja si se conoce; los cuatro campos de siempre no
             * cambian, y el binario sigue saliendo como `attachments_files[]` con el nombre de su ruta.
             */
            if (!empty($attachment->original_name)) {
                $meta['original_name'] = $attachment->original_name;
            }

            return $meta;
        })->values()->all();

        // Arma payload compatible con el endpoint inbound de admin-api (campos escalares).
        $payload = [
            'client_uuid' => $client_uuid,
            'ticket_uuid' => optional($message->ticket)->uuid,
            'ticket_status' => optional($message->ticket)->status,
            'ticket_name' => optional($message->ticket)->name,
            'client_user_id' => optional($message->ticket)->user_id,
            'message_uuid' => $message->uuid,
            'sender_type' => $message->sender_type,
            'sender_user_id' => $message->sender_user_id,
            'sender_user_name' => optional($message->sender_user)->name,
            'sender_user_email' => optional($message->sender_user)->email,
            'kind' => $message->kind,
            'body' => $message->body,
            'sent_at' => optional($message->created_at)->toIso8601String(),
        ];
        if ($message->sender_type === 'user' && $message->robotito_support_version !== null) {
            $payload['robotito_support_version'] = (int) $message->robotito_support_version;
            if ($outbound_key && $message->kind === 'text' && $message->ticket
                && (int) $message->robotito_support_version === SupportTourService::VERSION_SOPORTE_WEB
                && (int) $message->sender_user_id === (int) $message->ticket->user_id) {
                // El vínculo persistido distingue la pregunta del tour de un texto escrito en el chat.
                $pregunta = SupportTour::where('question_message_id', $message->id)
                    ->where('recipient_id', $message->sender_user_id)
                    ->where('question_ticket_uuid', $message->ticket->uuid)->value('question');
                if ($pregunta !== null) {
                    $payload['robotito_followup'] = true;
                    $payload['robotito_question'] = $pregunta;
                }
            }
        }
        if ($identidad !== null) {
            $payload['agentes_version'] = SupportAgentesSync::VERSION;
            $payload['es_dueno'] = $identidad['es_dueno'];
        }
        if ($traspaso) {
            $payload['traspasar_a_sistema'] = 1;
        }

        try {
            // Crea request hacia admin-api (header de clave opcional según config).
            $request = Http::withHeaders(self::admin_inbound_request_headers())
                ->timeout(10);

            // Adjunta archivos binarios para replicar recursos en admin-api.
            $files_attached = false;
            foreach ($message->attachments as $attachment) {
                $disk = $attachment->disk ?: 'public';
                if (! Storage::disk($disk)->exists($attachment->path)) {
                    Log::warning('SupportSyncHelper: adjunto no encontrado en disco ' . $attachment->path);
                    continue;
                }
                $file_content = Storage::disk($disk)->get($attachment->path);
                if ($file_content === false || $file_content === '') {
                    Log::warning('SupportSyncHelper: adjunto vacío o ilegible ' . $attachment->path);
                    continue;
                }
                $request = $request->attach(
                    'attachments_files[]',
                    $file_content,
                    basename($attachment->path) ?: ('attachment_' . $message->id),
                    ['Content-Type' => $attachment->mime ?: 'application/octet-stream']
                );
                $files_attached = true;
            }

            /**
             * Multipart + array anidado "attachments" rompe el cliente HTTP de Laravel (Guzzle).
             */
            if ($files_attached) {
                if (count($attachments_meta) > 0) {
                    $payload['attachments'] = json_encode($attachments_meta);
                }
            } else {
                $payload['attachments'] = $attachments_meta;
            }

            // Ejecuta envío HTTP hacia admin-api con payload + adjuntos.
            $response = $request->post(rtrim($admin_url, '/') . '/api/inbound/support/messages', $payload);

            // Si fue exitoso, marca timestamp de sincronización y limpia fallo previo.
            if ($response->successful()) {
                if ($traspaso) {
                    $sistema_exclusivo_at = SupportAgentesSync::fecha_en_bd($response->json('sistema_exclusivo_at'));
                    if (!$sistema_exclusivo_at) {
                        return false;
                    }
                    SupportTicket::whereKey($message->ticket->id)->whereNull('sistema_exclusivo_at')
                        ->update(['sistema_exclusivo_at' => $sistema_exclusivo_at]);
                }
                $message->synced_to_admin_at = now();
                $message->remote_delivery_status = null;
                $message->save();
                return true;
            }

            Log::warning('SupportSyncHelper: status ' . $response->status() . ' body ' . $response->body());
            return false;
        } catch (\Throwable $e) {
            // Registra excepción y mantiene mensaje como pendiente de sync.
            Log::warning('SupportSyncHelper exception: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Reporta lectura de mensaje al admin-api para sincronizar read_at.
     */
    public static function sync_read_to_admin(SupportMessage $message): bool
    {
        $admin_url = config('services.admin_api.url');
        $outbound_key = config('services.admin_api.inbound_key');
        $require_api_key = (bool) config('services.admin_api.require_api_key', false);
        if (empty($admin_url)) {
            return false;
        }
        if ($require_api_key && empty($outbound_key)) {
            return false;
        }

        try {
            $response = Http::withHeaders(self::admin_inbound_request_headers())
                ->timeout(10)
                ->post(rtrim($admin_url, '/') . '/api/inbound/support/messages/read', [
                    'message_uuid' => $message->uuid,
                    'read_at' => optional($message->read_at)->toIso8601String(),
                    'client_uuid' => config('services.admin_api.client_uuid'),
                ]);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning('SupportSyncHelper sync_read exception: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Reporta typing state al admin-api para reflejar "está escribiendo".
     */
    public static function sync_typing_to_admin($ticket_uuid, $actor_id): bool
    {
        $admin_url = config('services.admin_api.url');
        $outbound_key = config('services.admin_api.inbound_key');
        $require_api_key = (bool) config('services.admin_api.require_api_key', false);
        if (empty($admin_url)) {
            return false;
        }
        if ($require_api_key && empty($outbound_key)) {
            return false;
        }

        try {
            $response = Http::withHeaders(self::admin_inbound_request_headers())
                ->timeout(10)
                ->post(rtrim($admin_url, '/') . '/api/inbound/support/typing', [
                    'ticket_uuid' => $ticket_uuid,
                    'actor_type' => 'user',
                    'actor_id' => $actor_id,
                    'client_uuid' => config('services.admin_api.client_uuid'),
                ]);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning('SupportSyncHelper sync_typing exception: ' . $e->getMessage());
            return false;
        }
    }
}

