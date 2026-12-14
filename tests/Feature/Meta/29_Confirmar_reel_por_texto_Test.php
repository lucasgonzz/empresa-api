<?php

namespace Tests\Feature\Meta;

use App\Http\Controllers\Helpers\asistente_ia\ConfirmacionPorTextoIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Misión meta-campanas-agente (14/12/2026), ronda 1 de E3/E4, hallazgo 1: publicar un reel es contenido PÚBLICO con la marca
 * del cliente, así que la tarjeta `publicacion_video_meta` lleva las MISMAS guardas que el gasto en Meta al confirmar por texto
 * (ConfirmacionPorTextoIaHelper::rechazo()):
 *   - por MCP no se confirma nunca (el error lo dice);
 *   - por WhatsApp sólo con un sí explícito («gracias» no alcanza);
 *   - y sólo si el dueño tenía el bloque de la tarjeta a la vista (la tarjeta guarda `datos.bloque`).
 *
 * 🔴 Todo con `fake_meta()`: ningún test sale a Meta ni al admin.
 *
 * @group meta
 */
class Confirmar_reel_por_texto_Test extends MetaTestCase
{
    /** El uuid del video editado de la escena. */
    const UUID = '3f0c7d52-8a3e-4c1e-9d2b-1b7e5c0a6f11';

    /** La URL firmada que devuelve el admin. */
    const URL_FIRMADA = 'https://api-admin.comerciocity.com/meta-videos/7/editado?signature=abc';

    /**
     * La escena: anuncios prendidos, la espera del reel sin dormir, un video editado del dueño y los stubs de Meta y del admin.
     *
     * @return void
     */
    protected function escena()
    {
        $this->conector_con_anuncios();

        config(['services.meta.reel_intentos' => 3, 'services.meta.reel_espera_ms' => 0]);

        DB::table('meta_videos')->insert([
            'owner_id' => $this->dueno->id, 'uuid' => self::UUID, 'nombre_archivo' => 'crudo-frio.mp4', 'mime' => 'video/mp4',
            'bytes' => 12582912, 'parte_bytes' => 5242880, 'partes_totales' => 3, 'estado' => 'editado', 'etapa' => 'frio',
            'editado_bytes' => 9000000, 'editado_duracion_segundos' => 42,
            'created_at' => '2026-12-17 11:00:00', 'updated_at' => '2026-12-17 11:00:00',
        ]);

        $this->fake_meta([
            'api-admin.comerciocity.com/api/inbound/meta-videos/' . self::UUID . '/enlace' => Http::response(['url' => self::URL_FIRMADA, 'vence_at' => '2026-12-17T18:00:00-03:00'], 200),
            $this->patron_graph('101?*')             => Http::response(['access_token' => self::TOKEN_DE_PAGINA, 'id' => '101'], 200),
            $this->patron_graph('101/videos')        => Http::response(['id' => 'v77'], 200),
            $this->patron_graph('201/media')         => Http::response(['id' => 'c1'], 200),
            $this->patron_graph('c1?*')              => Http::response(['id' => 'c1', 'status_code' => 'FINISHED'], 200),
            $this->patron_graph('201/media_publish') => Http::response(['id' => 'r1'], 200),
        ]);
    }

    /**
     * El dueño dice `$respuesta` en `$canal` después de que el asistente propuso el reel, y se intenta confirmar por texto.
     *
     * @param  string  $canal  AiMessage::CANAL_*.
     * @param  string  $respuesta  Lo que dice el dueño.
     * @param  bool  $con_bloque  true = el mensaje del asistente que propuso lleva el bloque de la tarjeta (el dueño lo vio).
     * @return array{intento: array, tarjeta: \App\Models\AiMessageAction}
     */
    protected function proponer_y_confirmar($canal, $respuesta, $con_bloque)
    {
        $conversacion = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);
        $propuso = AiMessage::create([
            'ai_conversation_id' => $conversacion->id, 'rol' => 'assistant', 'estado' => 'listo',
            'contenido' => 'Listo.', 'acciones_habilitadas' => true, 'canal' => $canal,
        ]);

        $resultado = $this->herramienta('proponer_publicacion_de_video', [
            'video_uuid' => self::UUID, 'destinos' => ['facebook', 'instagram'], 'texto' => 'Mirá cómo corta la amoladora',
        ], ['conversacion' => $conversacion, 'assistant' => $propuso]);

        $tarjeta = AiMessageAction::where('ai_message_id', $propuso->id)->where('tipo', 'publicacion_video_meta')->orderByDesc('id')->first();

        $this->assertNotNull($tarjeta, $resultado['texto']);

        if ($con_bloque) {

            $this->assertNotEmpty($tarjeta->datos['bloque'], 'La tarjeta del reel guarda su bloque para que el dueño lo vea.');

            $propuso->update(['contenido' => "Armé esto:\n" . $tarjeta->datos['bloque']]);
        }

        AiMessage::create(['ai_conversation_id' => $conversacion->id, 'rol' => 'user', 'estado' => 'listo', 'contenido' => $respuesta, 'canal' => $canal]);
        $siguiente = AiMessage::create([
            'ai_conversation_id' => $conversacion->id, 'rol' => 'assistant', 'estado' => 'pendiente',
            'contenido' => '', 'acciones_habilitadas' => true, 'canal' => $canal,
        ]);

        return ['intento' => ConfirmacionPorTextoIaHelper::confirmar($conversacion, $siguiente, $tarjeta->id), 'tarjeta' => $tarjeta];
    }

    /**
     * 🔴 Un «gracias» por WhatsApp no publica el reel, ni un «sí» si el bloque no estaba a la vista; por MCP no se confirma nunca.
     *
     * @group meta
     * @test
     */
    public function gracias_sin_bloque_y_mcp_no_publican()
    {
        $this->escena();

        foreach ([[AiMessage::CANAL_WHATSAPP, 'gracias', true, null], [AiMessage::CANAL_WHATSAPP, 'sí', false, null], [AiMessage::CANAL_MCP, 'sí', true, 'MCP']] as $caso) {

            list($canal, $respuesta, $con_bloque, $menciona) = $caso;

            $r = $this->proponer_y_confirmar($canal, $respuesta, $con_bloque);

            $this->assertTrue(empty($r['intento']['ok']), $canal . ' «' . $respuesta . '» no publica el reel: ' . json_encode($r['intento']));
            $this->assertNotEmpty($r['intento']['error']);

            if (!is_null($menciona)) {
                $this->assertStringContainsString($menciona, $r['intento']['error']);
            }

            $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $r['tarjeta']->fresh()->estado_guardado());
        }

        $this->assertSame([], $this->escrituras_a_graph(), 'Ningún intento por texto escribió en Meta.');
        $this->assertSame(0, DB::table('meta_publicaciones')->where('user_id', $this->dueno->id)->count());
    }

    /**
     * Con el sí explícito y el bloque a la vista, el reel se publica por WhatsApp.
     *
     * @group meta
     * @test
     */
    public function el_si_explicito_con_el_bloque_visto_lo_publica()
    {
        $this->escena();

        $r = $this->proponer_y_confirmar(AiMessage::CANAL_WHATSAPP, 'sí, confirmo', true);

        $this->assertTrue(!empty($r['intento']['ok']), json_encode($r['intento']));
        $this->assertSame(1, DB::table('meta_publicaciones')->where('user_id', $this->dueno->id)->where('estado', 'publicada')->count());
        $this->assertCount(3, $this->escrituras_a_graph(), 'Facebook, contenedor y publicación.');
    }
}
