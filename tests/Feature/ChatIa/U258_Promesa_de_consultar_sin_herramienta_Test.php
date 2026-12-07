<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\PromesaDeAccionFuturaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261207, unidad U4 (H4, media) — «Dejame consultarlo…» y «Esperá que lo verifico ahora…» sin herramienta.
 *
 * 🔴 EL CASO REAL (Pesca Mayorista, msj 748 y 750): el asistente cerró dos turnos con «Dejame consultarlo y te paso solo esos…» y
 * «Esperá que lo verifico ahora y te digo…» sin llamar a ninguna herramienta; no existe un «después». La guarda `promesa`
 * (`PromesaDeAccionFuturaIaHelper`) no las detectaba: `consultarlo` es infinitivo, `dejame` y `esperá que` no abrían la
 * cláusula y `lo verifico` iba detrás de `que`.
 *
 * Contrato (CA9, CA10): las tres frases reales prometen y el turno reintenta con la nota de siempre; las frases que no son una
 * promesa de acción siguen sin disparar. El molde de turno es el del test 107 (veracidad del turno).
 *
 * 🔴 Nada sale a la red: el modelo es un Http::fake con una secuencia que, agotada, contesta un 500.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U258_Promesa_de_consultar_sin_herramienta_Test extends TestCase
{
    use DatabaseTransactions;

    /** Las frases reales de Pesca. */
    const DEJAME_CONSULTARLO = 'Tenés razón: dije "igual o por debajo". Dejame consultarlo y te paso solo esos, sin los de precio igual al costo.';

    const ESPERA_QUE_LO_VERIFICO = 'No puedo confirmarlo sin consultarlo. Esperá que lo verifico ahora y te digo si hay alguno estrictamente por debajo del costo y cuáles son.';

    const DEJAME_CONSULTARLO_AHORA = 'Dejame consultarlo ahora y te paso cuáles son.';

    /** @var User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u258',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u258',
            'services.deepseek.model'          => 'deepseek-general-u258',
            'services.deepseek.model_agil'     => 'deepseek-flash-u258',
            'services.deepseek.model_profundo' => 'deepseek-pro-u258',
            'services.deepseek.model_vision'   => 'deepseek-vision-u258',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio promesa U258',
            'company_name' => 'Pesca U258',
            'email'        => 'promesa-u258-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();
    }

    /**
     * Una respuesta de fin de turno del proveedor simulado, con su texto.
     *
     * @param  string  $texto
     * @return array
     */
    protected function end_turn($texto)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => 'end_turn',
            'content'     => [['type' => 'text', 'text' => $texto]],
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    /**
     * El proveedor simulado: contesta las respuestas en orden; agotadas, un 500 (así una llamada de más queda grabada).
     *
     * @param  array  $respuestas
     * @return void
     */
    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U258)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake([
            'api.deepseek.com/*' => $secuencia,
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    /**
     * Los cuerpos de los pedidos que salieron hacia DeepSeek, en orden.
     *
     * @return array
     */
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

    /**
     * El texto del último mensaje de un cuerpo enviado.
     *
     * @param  array  $body
     * @return string
     */
    protected function ultimo_turno_como_texto(array $body)
    {
        $ultimo = $body['messages'][count($body['messages']) - 1];

        if (is_string($ultimo['content'])) {
            return $ultimo['content'];
        }

        $textos = [];

        foreach ($ultimo['content'] as $bloque) {
            if (($bloque['type'] ?? '') === 'text') {
                $textos[] = $bloque['text'];
            }
        }

        return implode("\n", $textos);
    }

    /**
     * Una conversación por WhatsApp, sin acciones, con el pedido y el assistant pendiente.
     *
     * @param  string  $pedido
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => false,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * 🔴 CA9 (reproduce H4): el detector da true para las tres frases reales (hoy da false), y por el turno completo la segunda
     * (sin ninguna herramienta) reintenta: hay dos pedidos al modelo y el último lleva la nota «este mensaje es tu ÚNICA respuesta».
     *
     * @test
     */
    public function test_las_tres_frases_reales_prometen_y_el_turno_reintenta()
    {
        foreach ([self::DEJAME_CONSULTARLO, self::ESPERA_QUE_LO_VERIFICO, self::DEJAME_CONSULTARLO_AHORA] as $texto) {
            $this->assertTrue(PromesaDeAccionFuturaIaHelper::promete_una_accion_futura($texto), 'Tendría que prometer: ' . $texto);
        }

        $this->el_modelo_contesta([
            $this->end_turn(self::ESPERA_QUE_LO_VERIFICO),
            $this->end_turn('Hay 1 artículo estrictamente por debajo del costo: la Caña de prueba.'),
        ]);

        list($conversation, $assistant) = $this->conversacion('¿Cuáles están por debajo del costo?');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame('Hay 1 artículo estrictamente por debajo del costo: la Caña de prueba.', $texto);

        $bodies = $this->bodies_enviados();

        $this->assertCount(2, $bodies, 'La promesa sin herramienta reintenta una vez.');
        $this->assertStringContainsString('este mensaje es tu ÚNICA respuesta', $this->ultimo_turno_como_texto($bodies[1]));
        $this->assertSame(self::ESPERA_QUE_LO_VERIFICO, $bodies[1]['messages'][count($bodies[1]['messages']) - 2]['content']);
    }

    /**
     * CA10: las frases que no son una promesa de acción siguen sin disparar (el test 107 completo se corre aparte).
     *
     * @test
     */
    public function test_falsos_positivos_siguen_sin_disparar()
    {
        $no_prometen = [
            'Dejame saber si querés el Excel.',
            'Esperá a que termine la actualización y pedímelo de nuevo.',
            'Si querés, dejame consultarlo con el proveedor.',
        ];

        foreach ($no_prometen as $texto) {
            $this->assertFalse(PromesaDeAccionFuturaIaHelper::promete_una_accion_futura($texto), 'No tendría que prometer: ' . $texto);
        }

        // Y la guarda no se pasa de largo con las nuevas: una frase que entrega no promete.
        $this->assertFalse(PromesaDeAccionFuturaIaHelper::promete_una_accion_futura('Lo consulté: hay 1 artículo por debajo del costo.'));
        $this->assertFalse(PromesaDeAccionFuturaIaHelper::promete_una_accion_futura(PromesaDeAccionFuturaIaHelper::TEXTO_HONESTO));
    }
}
