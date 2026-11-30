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
 * Misión asistente-diario-20261130, revisión 1 (P1): un TOTAL que suma los stocks que devolvió la consulta del turno
 * («Tenés 6 unidades entre los tres bolsos») tiene respaldo: no se reintenta ni se cambia por el aviso.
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
class U218_Totales_de_stock_respaldados_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;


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
            'name'         => 'Comercio cifras U218',
            'company_name' => 'Mayorista U218',
            'email'        => 'cifras-u215-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();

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
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U218)']], 500));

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
    // Totales
    // ---------------------------------------------------------------------

    /**
     * Crea artículos del comercio con su stock.
     *
     * @param  array<string, int|float>  $stocks  nombre => stock
     * @return void
     */
    protected function articulos(array $stocks)
    {
        foreach ($stocks as $nombre => $stock) {
            Article::create(['name' => $nombre, 'user_id' => $this->comercio->id, 'status' => 'active', 'price' => 1000, 'final_price' => 1000, 'cost' => 500, 'stock' => $stock, 'iva_id' => 2]);
        }
    }

    /**
     * Una consulta de stock y la respuesta final con un total: tiene que llegar tal cual, en 2 requests.
     *
     * @param  string  $busqueda
     * @param  string  $respuesta
     * @return void
     */
    protected function afirmar_total_sin_reintento($busqueda, $respuesta)
    {
        $consulta = $this->respuesta('tool_use', [[
            'type' => 'tool_use', 'id' => 'toolu_u218_' . uniqid(), 'name' => 'consultar_stock_de_articulos', 'input' => ['busqueda' => $busqueda],
        ]]);

        $this->el_modelo_contesta([$consulta, $this->end_turn($respuesta)]);

        list($conversation, $assistant) = $this->conversacion('¿Cuántos ' . $busqueda . ' tengo en total?');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(2, $this->bodies_enviados(), 'La consulta y la respuesta: sin reintento.');
        $this->assertSame($respuesta, $texto);
    }

    /**
     * 🔴 Revisión 1: 2 + 2 + 2 = 6 unidades entre tres bolsos consultados en el turno.
     *
     * @test
     */
    public function el_total_de_tres_bolsos_de_stock_2_tiene_respaldo()
    {
        $this->articulos(['Bolso Caster Pechera' => 2, 'Bolso Caster Chico' => 2, 'Bolso Caster Grande' => 2]);

        $this->afirmar_total_sin_reintento('Caster', 'Tenés 6 unidades entre los tres bolsos Caster: 2 del Pechera, 2 del Chico y 2 del Grande.');
    }

    /**
     * 🔴 Revisión 1: 7 + 11 + 13 = 31 unidades entre tres presentaciones.
     *
     * @test
     */
    public function el_total_de_tres_presentaciones_de_fernet_tiene_respaldo()
    {
        $this->articulos(['Fernet Zeta 450 ml' => 7, 'Fernet Zeta 750 ml' => 11, 'Fernet Zeta 1 litro' => 13]);

        $this->afirmar_total_sin_reintento('Fernet Zeta', 'Tenés 31 unidades entre las tres presentaciones de Fernet Zeta.');
    }

    /**
     * 🔴 La suma de una parte de lo consultado también sirve (7 + 13 = 20), y el caso real sigue detectándose:
     * 10 unidades con una consulta que dio 2 no salen de ninguna suma.
     *
     * @test
     */
    public function una_suma_parcial_sirve_y_el_inventado_se_sigue_detectando()
    {
        $stocks = CifrasDeArticulosIaHelper::cifras_de_stock(['filas' => [['stock' => 7], ['stock' => 11], ['stock' => 13]]]);

        $this->assertCount(3, $stocks);
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Tenés 20 unidades entre el de 450 y el de 1 litro.', $stocks, [], $stocks));
        $this->assertNotEmpty(CifrasDeArticulosIaHelper::sin_respaldo('Tenés 21 unidades entre las tres presentaciones.', $stocks, [], $stocks));

        $real = CifrasDeArticulosIaHelper::sin_respaldo('Hay *10 unidades*, a $18.856 de venta.', [2, 31282.35], [], [2]);

        $this->assertSame(['stock', 'precio'], array_column($real, 'tipo'));
    }
}
