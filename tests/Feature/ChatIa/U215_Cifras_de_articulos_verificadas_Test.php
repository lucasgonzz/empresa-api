<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CifrasDeArticulosIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261130 (P1, CA4 a CA7): el asistente no manda stock ni precios de artículos
 * que no salen de una consulta de ESTE turno.
 *
 * 🔴 EL CASO REAL (Pescamayorista, conversación 37, WhatsApp): «hay *10 unidades* … a $18.856 de venta»
 * de un artículo con 2 unidades y $31.282, sin consulta. Acá el modelo es un Http::fake con una secuencia
 * de respuestas (agotada, contesta 500: una llamada de más queda grabada y el conteo la ve). Artículo
 * sintético: «Bolso Zeta ZT-QB109», stock 2, precio 31282,35.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U215_Cifras_de_articulos_verificadas_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    /** @var Article */
    protected $bolso;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u215',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u215',
            'services.deepseek.model'          => 'deepseek-general-u215',
            'services.deepseek.model_agil'     => 'deepseek-flash-u215',
            'services.deepseek.model_profundo' => 'deepseek-pro-u215',
            'services.deepseek.model_vision'   => 'deepseek-vision-u215',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio cifras U215',
            'company_name' => 'Mayorista U215',
            'email'        => 'cifras-u215-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();

        $this->bolso = Article::create([
            'name'        => 'Bolso Zeta ZT-QB109',
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'price'       => 31282.35,
            'final_price' => 31282.35,
            'cost'        => 15000,
            'stock'       => 2,
            'iva_id'      => 2,
        ]);
    }

    // ---------------------------------------------------------------------
    // Utilidades (mismo molde que 107_Veracidad_del_turno_Test)
    // ---------------------------------------------------------------------

    /**
     * Conversación de WhatsApp con el pedido y el mensaje del asistente pendiente.
     *
     * @param  string  $pedido
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido)
    {
        $conversation = AiConversation::create([
            'user_id'      => $this->comercio->id,
            'auth_user_id' => $this->comercio->id,
        ]);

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

    protected function consulta_del_bolso()
    {
        return $this->respuesta('tool_use', [[
            'type'  => 'tool_use',
            'id'    => 'toolu_u215_' . uniqid(),
            'name'  => 'consultar_stock_de_articulos',
            'input' => ['busqueda' => 'ZT-QB109'],
        ]]);
    }

    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U215)']], 500));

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

    // ---------------------------------------------------------------------
    // CA4 a CA7
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA4: el modelo da stock y precio sin consultar → se reintenta una vez con la nota del sistema; el
     * reintento consulta y la persona lee los números de la consulta.
     *
     * @test
     */
    public function sin_consulta_reintenta_y_manda_lo_consultado()
    {
        $this->el_modelo_contesta([
            $this->end_turn('Hay *10 unidades* del Bolso Zeta ZT-QB109, a $18.856 de venta.'),
            $this->consulta_del_bolso(),
            $this->end_turn('El Bolso Zeta ZT-QB109 tiene *2 unidades*, a $31.282 de venta.'),
        ]);

        list($conversation, $assistant) = $this->conversacion('¿Cuánto hay del bolso ZT-QB109 y a cuánto está?');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertCount(3, $bodies, 'La respuesta inventada, la consulta del reintento y la respuesta final.');

        $this->assertStringStartsWith(
            '[El sistema detectó stock o precios de artículos que no salen de ninguna consulta de esta respuesta: ',
            $this->ultimo_turno_como_texto($bodies[1])
        );

        $this->assertSame('El Bolso Zeta ZT-QB109 tiene *2 unidades*, a $31.282 de venta.', $texto);
    }

    /**
     * 🔴 CA5: si el reintento vuelve a inventar sin consultar, la oración no llega: va el aviso.
     *
     * @test
     */
    public function si_el_reintento_tambien_inventa_va_el_aviso()
    {
        $this->el_modelo_contesta([
            $this->end_turn('Hay *10 unidades* del Bolso Zeta ZT-QB109, a $18.856 de venta.'),
            $this->end_turn('Hay *10 unidades*, a $18.856.'),
        ]);

        list($conversation, $assistant) = $this->conversacion('¿Cuánto hay del bolso ZT-QB109 y a cuánto está?');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertStringNotContainsString('10 unidades', $texto);
        $this->assertStringNotContainsString('18.856', $texto);
        $this->assertStringEndsWith(CifrasDeArticulosIaHelper::AVISO_SIN_VERIFICAR, $texto);
        $this->assertCount(2, $this->bodies_enviados(), 'La respuesta y un solo reintento.');
    }

    /**
     * 🔴 CA6: con la consulta hecha en el turno y los números de la herramienta no hay reintento; y un turno
     * sin cifras tampoco reintenta.
     *
     * @test
     */
    public function con_consulta_no_reintenta()
    {
        $this->el_modelo_contesta([
            $this->consulta_del_bolso(),
            $this->end_turn('El Bolso Zeta ZT-QB109 tiene *2 unidades*, a $31.282 de venta.'),
        ]);

        list($conversation, $assistant) = $this->conversacion('¿Cuánto hay del bolso ZT-QB109 y a cuánto está?');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados(), 'La consulta y la respuesta: sin reintento.');
        $this->assertSame('El Bolso Zeta ZT-QB109 tiene *2 unidades*, a $31.282 de venta.', $texto);
    }

    /**
     * 🔴 CA6 (segunda parte, guarda de regresión): un turno sin cifras de artículos no reintenta.
     *
     * @test
     */
    public function un_turno_sin_cifras_no_reintenta()
    {
        $this->el_modelo_contesta([$this->end_turn('¡Bien! ¿En qué te ayudo?')]);

        list($conversation, $assistant) = $this->conversacion('Hola, ¿cómo andás?');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(1, $this->bodies_enviados());
        $this->assertSame('¡Bien! ¿En qué te ayudo?', $texto);
    }

    /**
     * 🔴 CA7: el prompt le dice al modelo cómo corregir un dato anterior y le prohíbe inventar la causa.
     *
     * @test
     */
    public function el_prompt_pide_corregir_sin_inventar_causas()
    {
        list($conversation) = $this->conversacion('Hola');

        $prompt = (new AsistenteIaService())->build_system_prompt($conversation, $this->comercio, true, false, false);

        $this->assertStringContainsString('SOLO si ese otro número se lo diste en un mensaje anterior de esta conversación', $prompt);
        $this->assertStringContainsString('que el sistema cambió entre una consulta y otra', $prompt);
    }
}
