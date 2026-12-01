<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\TarjetaPrometidaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261201, ronda 2 (revisión 1, hallazgo P1): «pasó de A a B» sólo cuenta como una carga
 * dada por hecha en el caso del plan (la respuesta a una aclaración de un pedido de carga de stock, por WhatsApp) o
 * cuando la oración además afirma la carga («Quedó cargado…», «Le sumé…»).
 *
 * 🔴 EL FALSO POSITIVO: en el chat de pantalla, «Necesito el historial de precios del fernet» → «El costo del Fernet
 * pasó de 8500 a 9200 con la última lista.» disparaba el reintento y el aviso/reemplazo, porque la regla nueva de
 * «pasó de A a B» valía en todos los canales y para cualquier pedido.
 *
 * Fixtures sintéticos (artículos «P224»). El modelo es un Http::fake con una secuencia que, agotada, contesta un
 * 500: una llamada de más queda grabada y el conteo la ve.
 *
 * IMPORTANTE (PHP 7.4): sin match, sin str_contains, sin nullsafe, sin argumentos nombrados, sin union types ni enum.
 *
 * @group chat-ia
 */
class U224_Pasado_de_A_a_B_solo_en_la_carga_Test extends EmpresaTestCase
{
    /** @var User */
    protected $dueno;

    /** @var string|null */
    protected $confianza_original = null;

    /** @var Article Artículo del caso real, stock 0. */
    protected $vermut;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u224',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u224',
            'services.deepseek.model'          => 'deepseek-general-u224',
            'services.deepseek.model_agil'     => 'deepseek-flash-u224',
            'services.deepseek.model_profundo' => 'deepseek-pro-u224',
            'services.deepseek.model_vision'   => 'deepseek-vision-u224',
            'broadcasting.default'             => 'null',
        ]);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        $this->confianza_original = $this->dueno->agente_confianza;

        $extencion = (ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']));
        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);

        /* El caso real: DeepSeek ágil y el dueño en un modo que ejecuta `stock_deposito` en el mismo turno. */
        User::where('id', $this->dueno->id)->update([
            'agente_proveedor'   => 'deepseek',
            'agente_pensamiento' => 'agil',
            'agente_confianza'   => 'directo',
        ]);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');

        $this->vermut = $this->crear_articulo('Desconfiado Vermut 750ml P224');
        $this->crear_articulo('Renacer P224');
        $this->crear_articulo('Ala Colorada P224');
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_original]);

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Artículo del dueño, sin stock.
     *
     * @param  string  $nombre
     * @return Article
     */
    protected function crear_articulo($nombre)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'cost'        => 100,
            'final_price' => 200,
            'stock'       => 0,
            'iva_id'      => 2,
        ]);
    }

    /**
     * Conversación de WhatsApp con las vueltas de antes ya contestadas, el pedido nuevo y el assistant pendiente.
     *
     * @param  array<int, array{0: string, 1: string}>  $antes  [pedido, respuesta]
     * @param  string  $pedido
     * @param  string|null  $canal  null = chat de pantalla.
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion(array $antes, $pedido, $canal = AiMessage::CANAL_WHATSAPP)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $extra = is_null($canal) ? [] : ['canal' => $canal];

        foreach ($antes as $par) {
            AiMessage::create(array_merge(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $par[0], 'estado' => 'listo'], $extra));
            AiMessage::create(array_merge(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'contenido' => $par[1], 'estado' => 'listo', 'acciones_habilitadas' => true], $extra));
        }

        AiMessage::create(array_merge(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo'], $extra));

        $assistant = AiMessage::create(array_merge([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ], $extra));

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

    protected function tool_use($nombre, array $input)
    {
        return $this->respuesta('tool_use', [[
            'type'  => 'tool_use',
            'id'    => 'toolu_u224_' . uniqid(),
            'name'  => $nombre,
            'input' => $input,
        ]]);
    }

    /**
     * El modelo contesta en secuencia; agotada, un 500 (una llamada de más queda grabada).
     *
     * @param  array  $respuestas
     * @return void
     */
    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U224)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake([
            'api.deepseek.com/*' => $secuencia,
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    /**
     * Los cuerpos que se le mandaron al modelo, en orden.
     *
     * @return array<int, array>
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
     * El texto del último turno de un pedido al modelo (strings, bloques `text` y `tool_result`).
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

    /**
     * El stock actual de un artículo, leído crudo de la base.
     *
     * @param  int  $id
     * @return float
     */
    protected function stock_de($id)
    {
        return (float) DB::table('articles')->where('id', $id)->value('stock');
    }

    // ---------------------------------------------------------------------
    // P1 — consultas en el chat de pantalla
    // ---------------------------------------------------------------------

    /**
     * Consultas de pantalla cuya respuesta correcta dice «pasó de A a B»: ni reintento ni cambio de texto.
     *
     * @return array<string, array{0: string, 1: string}>  [pedido, respuesta del modelo]
     */
    public function consultas_de_pantalla()
    {
        return [
            'historial de precios' => ['Necesito el historial de precios del fernet', 'El costo del Fernet pasó de 8500 a 9200 con la última lista.'],
            'ventas de diciembre'  => ['Analizá ventas de diciembre', 'El ticket promedio pasó de 3500 a 4200.'],
        ];
    }

    /**
     * 🔴 P1: en el chat de pantalla, «pasó de A a B» en una consulta no es una carga dada por hecha. Hoy dispara el
     * reintento y el aviso.
     *
     * @dataProvider consultas_de_pantalla
     * @test
     *
     * @param  string  $pedido
     * @param  string  $respuesta
     */
    public function en_pantalla_pasar_de_a_a_b_no_dispara($pedido, $respuesta)
    {
        $this->el_modelo_contesta([$this->end_turn($respuesta)]);

        list($conversation, $assistant) = $this->conversacion([], $pedido, null);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(1, $this->bodies_enviados(), 'Ningún reintento.');
        $this->assertSame($respuesta, $texto, 'El texto llega tal cual.');
    }

    /**
     * P1 (regresión): por WhatsApp, sin un pedido de carga previo, tampoco dispara (ni con un «Si» a una oferta de datos).
     *
     * @test
     */
    public function por_whatsapp_sin_pedido_de_carga_no_dispara()
    {
        $respuesta = 'El costo del Fernet pasó de 8500 a 9200 con la última lista.';

        $this->el_modelo_contesta([$this->end_turn($respuesta)]);

        list($conversation, $assistant) = $this->conversacion([
            ['Necesito el historial de precios del fernet', '¿Querés que te lo compare con la lista anterior?'],
        ], 'Si');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(1, $this->bodies_enviados(), 'Ningún reintento.');
        $this->assertSame($respuesta, $texto);
    }

    /**
     * 🔴 P1: el detector puro puede apagar la regla: con el segundo argumento en false, «pasó de A a B» solo no cuenta;
     * una oración que además afirma la carga («Quedó cargado: … pasó de 0 a 6») sigue contando. Sin el argumento, la
     * regla vale (es lo que fija CA5 de U220).
     *
     * @test
     */
    public function el_detector_acota_pasar_de_a_a_b()
    {
        $sola = 'El X pasó de 0 a 6 unidades.';

        $this->assertSame('quedo', TarjetaPrometidaIaHelper::afirma_una_carga_hecha($sola), 'Por defecto la regla vale (U220 CA5).');
        $this->assertSame('', TarjetaPrometidaIaHelper::afirma_una_carga_hecha($sola, false), 'Sin el contexto del plan, «pasó de A a B» solo no es una carga.');
        $this->assertSame('quedo', TarjetaPrometidaIaHelper::afirma_una_carga_hecha('Quedó cargado: X pasó de 0 a 6 unidades.', false), 'Si la oración afirma la carga, cuenta igual.');
    }

}
