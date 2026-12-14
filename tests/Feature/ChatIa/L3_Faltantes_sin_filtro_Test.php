<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\Provider;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261211 (L3) — «faltantes» sin proveedor ni depósito da el resumen general.
 *
 * 🔴 EL CASO REAL (San Blas, conversación 140, mensajes 571-572): el dueño escribió «faltantes» / «artículos en falta» y el asistente
 * le exigió un proveedor o un depósito («Decime de qué proveedor o de qué depósito querés saber…»). Lo que corresponde es dar el
 * resumen general (cuántos artículos faltan en total, los principales y cuántos por proveedor) y ofrecer filtrar.
 *
 * Fixture: 12 artículos de LEKONS sin stock (faltan 5 cada uno) y 1 artículo sin proveedor con stock 1 y mínimo 4 (faltan 3); más uno
 * de OTRO con stock de sobra (no falta nada). En total faltan 13 artículos: LEKONS 12 y «Sin proveedor» 1.
 *
 * Ningún test sale a la red. PHP 7.4.
 *
 * @group chat-ia
 */
class L3_Faltantes_sin_filtro_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-l3',
            'services.deepseek.model'          => 'deepseek-general-l3',
            'services.deepseek.model_agil'     => 'deepseek-flash-l3',
            'services.deepseek.model_profundo' => 'deepseek-pro-l3',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio faltantes L3',
            'company_name' => 'Mayorista L3',
            'email'        => 'faltantes-l3-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();

        $lekons = Provider::create(['name' => 'LEKONS', 'user_id' => $this->comercio->id]);
        $otro   = Provider::create(['name' => 'OTRO', 'user_id' => $this->comercio->id]);

        for ($i = 1; $i <= 12; $i++) {
            $this->articulo('Lekons L3 N' . $i, $lekons, 0, 5);
        }

        $this->articulo('Suelto L3 sin proveedor', null, 1, 4);
        $this->articulo('Otro L3 con stock', $otro, 10, 3);
    }

    /**
     * Un artículo activo del comercio.
     *
     * @param  string  $nombre
     * @param  Provider|null  $proveedor
     * @param  int|float  $stock
     * @param  int|float  $minimo
     * @return Article
     */
    protected function articulo($nombre, $proveedor, $stock, $minimo)
    {
        $articulo = Article::create([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 1000,
            'cost'        => 500,
            'stock'       => $stock,
            'iva_id'      => 2,
            'provider_id' => is_null($proveedor) ? null : $proveedor->id,
        ]);

        DB::table('articles')->where('id', $articulo->id)->update(['stock_min' => $minimo]);

        return $articulo->fresh();
    }

    /** Conversación de WhatsApp con el pedido y el assistant pendiente. */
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

    /** Corre `consultar_faltantes` por el despacho real y devuelve el cuerpo decodificado. */
    protected function faltantes(array $input)
    {
        list($conversation, $assistant) = $this->conversacion('faltantes');

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_l3_' . uniqid(),
            'name'  => 'consultar_faltantes',
            'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        return is_array($cuerpo) ? $cuerpo : ['_crudo' => (string) $resultados[0]['content']];
    }

    /**
     * 🔴 CA10 — Sin proveedor ni depósito es un resumen general (no un error): el total de artículos que faltan, las filas (10 por
     * defecto), el conteo exacto por proveedor y una nota que dice «resumen general» y «ofrecé filtrar». Con `limite: 30` respeta 30.
     *
     * @test
     */
    public function ca10_sin_filtros_da_el_resumen_general_con_el_conteo_por_proveedor()
    {
        $cuerpo = $this->faltantes([]);

        $this->assertTrue(!empty($cuerpo['ok']), 'Sin filtros no es un error: ' . json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
        $this->assertSame(13, (int) $cuerpo['articulos'], 'Faltan 13 artículos en total.');
        $this->assertEquals(12 * 5 + 3, $cuerpo['total_faltante']);
        $this->assertArrayHasKey('articulos_considerados', $cuerpo);
        $this->assertCount(10, $cuerpo['faltantes'], 'Por defecto trae 10 renglones.');

        $this->assertArrayHasKey('por_proveedor', $cuerpo);
        $por_proveedor = [];
        foreach ($cuerpo['por_proveedor'] as $fila) {
            $por_proveedor[$fila['proveedor']] = (int) $fila['articulos'];
        }
        $this->assertSame(['LEKONS' => 12, 'Sin proveedor' => 1], $por_proveedor);

        $this->assertStringContainsString('resumen general', $cuerpo['nota']);
        $this->assertStringContainsString('ofrecé filtrar', $cuerpo['nota']);

        $con_limite = $this->faltantes(['limite' => 30]);

        $this->assertCount(13, $con_limite['faltantes'], 'Con limite 30 trae los 13 que hay.');
    }

    /**
     * CA10 (contraste, hoy ya pasa) — Con un proveedor la respuesta no trae `por_proveedor`: el resumen general es sólo del caso sin filtros.
     *
     * @test
     */
    public function ca10_con_filtros_no_trae_el_conteo_por_proveedor()
    {
        $cuerpo = $this->faltantes(['proveedor' => 'Lekons']);

        $this->assertTrue(!empty($cuerpo['ok']), json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('por_proveedor', $cuerpo);
        $this->assertSame(12, (int) $cuerpo['articulos']);
    }

    /**
     * 🔴 CA11 — La descripción de la herramienta que ve el modelo ya no dice que hace falta un proveedor o un depósito.
     *
     * @test
     */
    public function ca11_la_descripcion_de_la_herramienta_no_exige_filtro()
    {
        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'model'       => 'lo-que-diga-el-proveedor',
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => 'Hola, ¿en qué te ayudo?']],
                'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
            ], 200),
            '*' => Http::response(['error' => 'host sin stub'], 500),
        ]);

        list($conversation, $assistant) = $this->conversacion('hola');

        (new AsistenteIaService())->responder($conversation, $assistant);

        $cuerpo = null;

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $cuerpo = json_decode($par[0]->body(), true);
                break;
            }
        }

        $this->assertNotNull($cuerpo);

        $descripcion = null;
        foreach ($cuerpo['tools'] as $herramienta) {
            if ($herramienta['name'] === 'consultar_faltantes') {
                $descripcion = $herramienta['description'];
            }
        }

        $this->assertNotNull($descripcion, 'La herramienta se le ofrece al modelo.');
        $this->assertStringNotContainsString('Hace falta al menos un proveedor o un depósito', $descripcion);
    }
}
