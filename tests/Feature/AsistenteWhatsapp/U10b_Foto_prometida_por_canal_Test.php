<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Http\Controllers\Helpers\asistente_ia\AvisosDelAsistenteHelper;
use App\Models\AiMessage;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Misión asistente-diario-20261205, unidad U10, ronda 2 — la guarda de «Ahí va la foto» sin adjunto (FotoPrometidaIaHelper)
 * se acota al canal WhatsApp y no dispara cuando el turno pidió una imagen.
 *
 *   (a) El mismo texto «Ahí va la foto…» por el canal de la app no dispara nada (el caso real fue por WhatsApp; la
 *       app y el sistema muestran la foto de otra manera y 10_Imagen_prometida_Test lo protege).
 *   (b) Por WhatsApp, tras un `pedir_imagen` ok, «te mando la imagen por acá cuando esté lista» no dispara: la imagen se
 *       genera en segundo plano y `adjuntos` queda vacío a propósito.
 *
 * Nada sale a la red: el modelo está falso.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 *
 * @group asistente-whatsapp
 */
class U10b_Foto_prometida_por_canal_Test extends AsistenteWhatsappTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->dar_extension(self::SLUG_ASISTENTE);

        Storage::fake('local');
        Storage::fake('public');

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u10b',
            'services.deepseek.model'          => 'deepseek-general-u10b',
            'services.deepseek.model_agil'     => 'deepseek-agil-u10b',
            'services.deepseek.model_profundo' => 'deepseek-profundo-u10b',
            'services.deepseek.model_vision'   => 'deepseek-vision-u10b',
            'services.admin_api.url'           => 'https://admin.u10b.test',
            'services.admin_api.inbound_key'   => 'clave-inbound-u10b',
            'services.admin_api.client_uuid'   => 'uuid-del-cliente-u10b',
            'app.APP_URL'                      => 'https://api-u10b.test',
            'app.VPS'                          => true,
        ]);

        User::where('id', $this->comercio->id)->update(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil', 'agente_confianza' => 'cauteloso']);
    }

    /**
     * Un respuesta de texto del modelo.
     *
     * @param  string  $texto
     * @return array
     */
    protected function end_turn($texto)
    {
        return [
            'stop_reason' => 'end_turn',
            'content'     => [['type' => 'text', 'text' => $texto]],
            'usage'       => ['input_tokens' => 10, 'output_tokens' => 5],
        ];
    }

    /**
     * El modelo llama a pedir_imagen.
     *
     * @return array
     */
    protected function pide_la_imagen()
    {
        return [
            'stop_reason' => 'tool_use',
            'content'     => [[
                'type'  => 'tool_use',
                'id'    => 'toolu_' . Str::random(8),
                'name'  => 'pedir_imagen',
                'input' => ['prompt' => 'Caja de 6 botellas sobre una mesa de madera, fondo claro', 'tamano' => 'cuadrada'],
            ]],
            'usage'       => ['input_tokens' => 10, 'output_tokens' => 5],
        ];
    }

    /**
     * Un turno con el canal dado y el modelo contestando la secuencia; devuelve el texto y la cantidad de llamadas al modelo.
     *
     * @param  string  $canal
     * @param  array  $respuestas
     * @return array{0: string, 1: int}
     */
    protected function turno_por_canal($canal, array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U10b)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake([
            'api.deepseek.com/*' => $secuencia,
            '*'                   => Http::response(['error' => 'host sin stub'], 500),
        ]);

        $conversation = $this->conversacion_whatsapp();
        $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Pasame la foto del Nataclor', 'canal' => $canal]);
        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true, 'canal' => $canal]);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $llamadas = 0;

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $llamadas++;
            }
        }

        return [$texto, $llamadas];
    }

    /**
     * (a) «Ahí va la foto del Nataclor.» por el canal de la app no dispara la guarda: una sola llamada, texto intacto.
     *
     * @test
     */
    public function por_el_canal_de_la_app_ahi_va_la_foto_no_dispara()
    {
        list($texto, $llamadas) = $this->turno_por_canal(AiMessage::CANAL_APP, [
            $this->end_turn('Ahí va la foto del Nataclor.'),
        ]);

        $this->assertSame('Ahí va la foto del Nataclor.', $texto);
        $this->assertSame(1, $llamadas, 'Sin reintento por el canal de la app.');
    }

    /**
     * (b) Por WhatsApp, tras un pedir_imagen ok, «te mando la imagen por acá cuando esté lista» no dispara: la imagen se
     * genera en segundo plano y no hay adjunto todavía. Dos llamadas (la herramienta y el cierre), texto intacto.
     *
     * @test
     */
    public function por_whatsapp_tras_pedir_imagen_te_mando_la_imagen_no_dispara()
    {
        AvisosDelAsistenteHelper::anunciar($this->comercio->id, '1', 'https://u10b.comerciocity.com');

        list($texto, $llamadas) = $this->turno_por_canal(AiMessage::CANAL_WHATSAPP, [
            $this->pide_la_imagen(),
            $this->end_turn('La pedí; te mando la imagen por acá cuando esté lista.'),
        ]);

        $this->assertSame('La pedí; te mando la imagen por acá cuando esté lista.', $texto);
        $this->assertSame(2, $llamadas, 'La herramienta y el cierre: sin reintento por la guarda de la foto.');
    }
}
