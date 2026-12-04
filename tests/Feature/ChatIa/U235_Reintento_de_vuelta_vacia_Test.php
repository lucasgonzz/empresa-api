<?php

namespace Tests\Feature\ChatIa;

use App\Exceptions\AsistenteIaException;
use App\Events\ChatIaMensajeActualizado;
use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261204, unidad U6 (problema P4, media) — reintento silencioso de la vuelta vacía.
 *
 * 🔴 EL CASO REAL (Ferre Total, conversación 100, mensajes 982-985): el modelo contestó un saludo con una primera
 * vuelta vacía (`end_turn` sin ningún bloque de texto) y SIN herramientas; el bucle tiró «el loop terminó sin texto
 * final» y la persona vio el error de «la IA no llegó a generar una respuesta», cuando repetir la misma llamada una
 * vez habría dado la respuesta. El rescate que ya existe sólo corre después de rondas de herramientas.
 *
 * Reglas fijadas acá: una vuelta vacía sin herramientas, SIN cierre en curso, se repite UNA vez con la misma llamada
 * (sin agregar mensajes); si vuelve vacía otra vez, el error de siempre (`sin_respuesta`), con exactamente 2 llamadas.
 *
 * El modelo es un `Http::fake` con una secuencia (agotada, contesta 500: una llamada de más queda grabada y el conteo
 * la ve). Ningún test sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U235_Reintento_de_vuelta_vacia_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u235',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u235',
            'services.deepseek.model'          => 'deepseek-general-u235',
            'services.deepseek.model_agil'     => 'deepseek-flash-u235',
            'services.deepseek.model_profundo' => 'deepseek-pro-u235',
            'services.deepseek.model_vision'   => 'deepseek-vision-u235',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio vuelta vacía U235',
            'company_name' => 'Ferretería U235',
            'email'        => 'vacia-u235-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();

        // El job exige la extensión del asistente (si no, deja el mensaje en error sin llamar al modelo).
        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Asistente IA']);
        }

        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');

        // El evento del canal es ShouldBroadcastNow: no sale a ningún Pusher.
        Event::fake([ChatIaMensajeActualizado::class]);
    }

    // ---------------------------------------------------------------------
    // Utilidades (mismo molde que U219)
    // ---------------------------------------------------------------------

    /**
     * Conversación con el pedido y el mensaje del asistente pendiente.
     *
     * @param  string  $pedido
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente']);

        return [$conversation, $assistant];
    }

    protected function respuesta($stop_reason, array $bloques)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => $stop_reason,
            'content'     => $bloques,
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    protected function end_turn($texto)
    {
        return $this->respuesta('end_turn', [['type' => 'text', 'text' => $texto]]);
    }

    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U235)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake([
            'api.deepseek.com/*' => $secuencia,
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    protected function bodies_enviados()
    {
        $bodies = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $bodies[] = json_decode($par[0]->body(), true);
            }
        }

        return $bodies;
    }

    // ---------------------------------------------------------------------
    // CA24-CA25
    // ---------------------------------------------------------------------

    /**
     * CA24: primera vuelta vacía → se repite la misma llamada una vez → texto. 2 llamadas, la persona recibe el texto y
     * el mensaje queda `listo` (por el job, como en producción). La segunda llamada no agrega mensajes a la primera.
     *
     * @test
     */
    public function la_vuelta_vacia_se_repite_una_vez()
    {
        $this->el_modelo_contesta([$this->respuesta('end_turn', []), $this->end_turn('Hola, ¿en qué te ayudo?')]);

        list(, $assistant) = $this->conversacion('Hola');

        (new ResponderMensajeChatIaJob($assistant->id))->handle();

        $assistant = $assistant->fresh();

        $bodies = $this->bodies_enviados();

        $this->assertCount(2, $bodies, 'Vuelta vacía + el reintento silencioso.');
        $this->assertSame('listo', $assistant->estado, (string) $assistant->contenido);
        $this->assertSame('Hola, ¿en qué te ayudo?', $assistant->contenido);
        $this->assertCount(count($bodies[0]['messages']), $bodies[1]['messages'], 'Misma llamada: no se le agregan mensajes.');
    }

    /**
     * CA25: dos vueltas vacías seguidas → el error de siempre (`sin_respuesta`) y exactamente 2 llamadas.
     *
     * @test
     */
    public function dos_vacias_dan_el_error_de_siempre()
    {
        $this->el_modelo_contesta([$this->respuesta('end_turn', []), $this->respuesta('end_turn', []), $this->end_turn('Esto no tiene que leerse nunca.')]);

        list($conversation, $assistant) = $this->conversacion('Hola');

        $motivo = null;

        try {
            (new AsistenteIaService())->responder($conversation, $assistant);
        } catch (AsistenteIaException $e) {
            $motivo = $e->motivo();
        }

        $this->assertSame(AsistenteIaException::MOTIVO_SIN_RESPUESTA, $motivo, 'Tiene que tirar sin_respuesta, no seguir ni contestar otra cosa.');
        $this->assertCount(2, $this->bodies_enviados(), 'Exactamente 2 llamadas: un solo reintento.');
    }
}
