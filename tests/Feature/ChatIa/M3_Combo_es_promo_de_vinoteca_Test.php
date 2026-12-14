<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261213 — M3 (CA7 y CA8): en una vinoteca «combo» es una promo de vinoteca.
 *
 * EL CASO REAL (informe del 13/12, conversación 1201, Truvari): el dueño pidió «habilitá el combo X» y el
 * asistente contestó «No tengo el módulo de Combos activo… eso se activa desde ComercioCity» sin buscar.
 * El prompt listaba «Combos (no podés armar combos)» entre los módulos que el negocio NO tiene y el modelo
 * lo leyó literal. En una vinoteca lo que el dueño llama combo, mix o promo es una `promocion_vinoteca`.
 *
 *  - CA7: con vinoteca y sin Combos, el prompt ya no dice «Combos (no podés armar combos)» y sí manda a
 *    buscar la promo; sin vinoteca queda igual que siempre.
 *  - CA8: si igual contesta «no tengo el módulo de Combos», una guarda de veracidad reintenta UNA vez con
 *    una nota que manda a buscar con consultar_datos / promocion_vinoteca.
 *
 * El modelo es un `Http::fake` con secuencia (si se agota contesta 500 y una llamada de más queda grabada).
 * Ningún test sale a la red. PHP 7.4.
 *
 * @group chat-ia
 */
class M3_Combo_es_promo_de_vinoteca_Test extends TestCase
{
    use DatabaseTransactions;

    /** La respuesta del caso real. */
    const NO_TENGO_COMBOS = 'No tengo el módulo de Combos activo en este negocio, así que no puedo habilitarlo.';

    /** @var User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-m3',
            'services.deepseek.model'          => 'deepseek-general-m3',
            'services.deepseek.model_agil'     => 'deepseek-flash-m3',
            'services.deepseek.model_profundo' => 'deepseek-pro-m3',
            'services.deepseek.model_vision'   => 'deepseek-vision-m3',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Vinoteca M3',
            'company_name' => 'Vinoteca M3',
            'email'        => 'combo-m3-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();

        $this->dar_extension('agentes_ia');
    }

    /**
     * Engancha una extensión al comercio (creando la fila si la base no la tiene) y recarga la relación.
     *
     * @param  string  $slug
     * @return void
     */
    protected function dar_extension($slug)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
        }

        $this->comercio->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->comercio->load('extencions');
    }

    /**
     * Conversación de WhatsApp con el pedido y el assistant pendiente (con las herramientas de carga).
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
            'acciones_habilitadas' => true,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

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

    /**
     * El modelo busca la promo con consultar_datos (lo que la guarda quiere que haga).
     *
     * @return array
     */
    protected function busca_la_promo()
    {
        return $this->respuesta('tool_use', [[
            'type' => 'tool_use', 'id' => 'toolu_m3_' . uniqid(), 'name' => 'consultar_datos', 'input' => ['entidad' => 'promocion_vinoteca'],
        ]]);
    }

    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (M3)']], 500));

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

    /**
     * Lo último que se le dijo al modelo en un pedido, como texto.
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

            if (($bloque['type'] ?? '') === 'tool_result') {
                $textos[] = is_string($bloque['content']) ? $bloque['content'] : json_encode($bloque['content']);
            }
        }

        return implode("\n", $textos);
    }

    // ---------------------------------------------------------------------
    // CA7 — el prompt
    // ---------------------------------------------------------------------

    /**
     * CA7: vinoteca sin Combos → el prompt no lista «Combos» como módulo apagado y manda a buscar la
     * promo; sin vinoteca queda como siempre (el test 71 lo sigue fijando).
     *
     * @test
     */
    public function ca7_en_una_vinoteca_combos_no_figura_como_modulo_apagado()
    {
        list($conversation) = $this->conversacion('habilitá el combo');

        $servicio = new AsistenteIaService();

        // Sin vinoteca: igual que hoy.
        $sin_vinoteca = $servicio->build_system_prompt($conversation, $this->comercio->fresh(), true, true);

        $this->assertStringContainsString('Combos (no podés armar combos)', $sin_vinoteca);
        $this->assertStringNotContainsString('Nunca contestes que no tenés el módulo de Combos', $sin_vinoteca);

        // Con vinoteca y sin Combos.
        $this->dar_extension('vinoteca');

        $con_vinoteca = $servicio->build_system_prompt($conversation, $this->comercio->fresh(), true, true);

        $this->assertStringNotContainsString('Combos (no podés armar combos)', $con_vinoteca, 'En una vinoteca «combo» no es un módulo apagado.');
        $this->assertStringContainsString('Nunca contestes que no tenés el módulo de Combos', $con_vinoteca);
    }

    // ---------------------------------------------------------------------
    // CA8 — la guarda de veracidad
    // ---------------------------------------------------------------------

    /**
     * CA8 (a): vinoteca sin Combos; la 1.ª respuesta niega el módulo sin buscar → un 2.º pedido cuyo último
     * mensaje manda a `promocion_vinoteca`; el texto final es el de la 2.ª respuesta.
     *
     * @test
     */
    public function ca8_negar_el_modulo_de_combos_en_una_vinoteca_reintenta_con_la_nota()
    {
        $this->dar_extension('vinoteca');

        $this->el_modelo_contesta([
            $this->end_turn(self::NO_TENGO_COMBOS),
            $this->end_turn('Encontré la promo «Combo Malbec x6»: ¿la habilito?'),
        ]);

        list($conversation, $assistant) = $this->conversacion('Habilitá el combo Malbec x6');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertCount(2, $bodies, 'La respuesta que niega el módulo y el único reintento.');
        $this->assertStringContainsString('promocion_vinoteca', $this->ultimo_turno_como_texto($bodies[1]), 'El reintento lleva la nota que manda a buscar la promo.');
        $this->assertSame('Encontré la promo «Combo Malbec x6»: ¿la habilito?', $texto);
    }

    /**
     * CA8 (b): control — si el turno ya llamó a consultar_datos, la guarda no dispara (2 llamadas: la
     * herramienta y el cierre).
     *
     * @test
     */
    public function ca8_si_el_turno_ya_busco_con_consultar_datos_no_hay_reintento()
    {
        $this->dar_extension('vinoteca');

        $this->el_modelo_contesta([
            $this->busca_la_promo(),
            $this->end_turn(self::NO_TENGO_COMBOS),
        ]);

        list($conversation, $assistant) = $this->conversacion('Habilitá el combo Malbec x6');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados(), 'La herramienta y el cierre: sin reintento.');
        $this->assertSame(self::NO_TENGO_COMBOS, $texto);
    }

    /**
     * CA8 (c): control — sin vinoteca el módulo de Combos de verdad no está: la negación es cierta y no se
     * reintenta (1 llamada).
     *
     * @test
     */
    public function ca8_sin_vinoteca_no_hay_reintento()
    {
        $this->el_modelo_contesta([
            $this->end_turn(self::NO_TENGO_COMBOS),
        ]);

        list($conversation, $assistant) = $this->conversacion('Habilitá el combo Malbec x6');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(1, $this->bodies_enviados());
        $this->assertSame(self::NO_TENGO_COMBOS, $texto);
    }
}
