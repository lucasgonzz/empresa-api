<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Cepa;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\ProductFacts\ArticleWebFactsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261204, ronda 2 (nota de la revisión sobre U5/P3) — un plato sólo cuenta si la oración de su cita nombra la cepa pedida.
 *
 * 🔴 EL CASO REAL (Truvari, conversación 84, mensajes 989-1000): la dueña pidió agregar el maridaje a la ficha de un
 * vino. La ficha verificada (`buscar_ficha_de_articulo`) sólo publica citas literales de la página DEL VINO y nunca
 * una sección «Maridaje» (a propósito: no inventa), así que el asistente dijo que no se podía. El maridaje por cepa es
 * una sugerencia general («el Malbec va con carnes rojas»): se arma por el mismo camino de búsqueda, pero el texto lo
 * compone el SISTEMA a partir de platos cuya cita literal está en la página, con título fijo, `ai_confidence = low`
 * y el aviso de que es una sugerencia para la cepa y no un dato de la bodega.
 *
 * Fixture (PLAN §6): página fake con «El Malbec acompaña muy bien carnes rojas a la parrilla, cordero patagónico y
 * pastas con salsa de tomate.»; la extracción fake devuelve esos 3 platos con esa cita y un cuarto, «sushi», con una
 * cita que NO está en la página. Todo por `Http::fake` (Anthropic con búsqueda web, la página y Serper): ningún
 * test sale a la red. La extracción fake NO aserta el formato del pedido (eso lo define la implementación).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U239_Maridaje_con_la_cepa_en_la_cita_Test extends TestCase
{
    use DatabaseTransactions;

    /** Página fake de la que sale la sugerencia. */
    const URL = 'https://maridajes.test/malbec';

    /** Texto de la página fake. */
    const TEXTO = 'El Malbec acompaña muy bien carnes rojas a la parrilla, cordero patagónico y pastas con salsa de tomate. El Chardonnay va con pescados blancos grillados y mariscos al limón.';

    /** Contenido exacto que tiene que componer el sistema. */
    const CONTENIDO = 'Maridaje sugerido para Malbec: carnes rojas a la parrilla, cordero patagónico y pastas con salsa de tomate.';

    /** @var User */
    protected $owner;

    /** @var AiConversation */
    protected $conversation;

    /** @var AiMessage */
    protected $message;

    /** @var Article El vino del fixture. */
    protected $article;

    /** @var array Lo que «devuelve» el modelo de extracción fake (se puede cambiar dentro de cada test). */
    protected $extraction;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->owner = User::create(['name' => 'Maridaje vinos', 'email' => uniqid('maridaje') . '@test.local', 'password' => 'sin-uso']);

        config(['app.USER_ID' => $this->owner->id, 'services.deepseek.api_key' => 'falsa',
            'services.deepseek.base_url' => 'https://api.deepseek.com/anthropic', 'services.serper.api_key' => '',
            'services.asistente_ia.busqueda_codigo_barras.tope_diario_defecto' => 30]);

        $extension = ExtencionEmpresa::where('slug', 'agentes_ia')->first();
        if (!$extension) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }
        $this->owner->extencions()->attach($extension->id);

        $this->actingAs($this->owner, 'web');

        $this->conversation = AiConversation::create(['user_id' => $this->owner->id, 'auth_user_id' => $this->owner->id]);
        $this->message = AiMessage::create(['ai_conversation_id' => $this->conversation->id, 'rol' => 'assistant', 'estado' => 'listo', 'acciones_habilitadas' => true]);

        $this->article = Article::create(['user_id' => $this->owner->id, 'name' => 'La Mascota Malbec', 'bar_code' => '7791234567898']);

        $this->extraction = ['sugerencias' => [
            ['plato' => 'carnes rojas a la parrilla', 'evidence' => 'carnes rojas a la parrilla', 'source_url' => self::URL],
            ['plato' => 'cordero patagónico', 'evidence' => 'cordero patagónico', 'source_url' => self::URL],
            // Citas verdaderas, pero de la oración del Chardonnay: no son maridaje del Malbec.
            ['plato' => 'pescados blancos grillados', 'evidence' => 'pescados blancos grillados', 'source_url' => self::URL],
            ['plato' => 'mariscos al limón', 'evidence' => 'mariscos al limón', 'source_url' => self::URL],
        ]];

        // El resolvedor de DNS de prueba (host público) como en Fichas_web_de_articulos_Test.
        $this->app->bind(ArticleWebFactsService::class, function ($app, $parameters) {
            return new MaridajeCitaWebConDnsDePrueba($parameters['owner'], isset($parameters['person']) ? $parameters['person'] : null);
        });

        $this->http();
    }

    // ---------------------------------------------------------------------
    // Utilidades
    // ---------------------------------------------------------------------

    /**
     * El `Http::fake` del test: búsqueda web de Anthropic (devuelve la página), la página y la extracción (lo que haya
     * en `$this->extraction` al momento de la llamada). No aserta cómo está armado el pedido de extracción.
     *
     * @return void
     */
    protected function http()
    {
        Http::fake(function ($request) {
            if ($request->url() === 'https://api.deepseek.com/anthropic/v1/messages') {
                if (isset($request['tools'])) {
                    return Http::response(['model' => 'haiku-test', 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 20, 'output_tokens' => 10],
                        'content' => [['type' => 'web_search_tool_result', 'content' => [['type' => 'web_search_result', 'url' => self::URL]]],
                            ['type' => 'text', 'text' => 'https://inventada.test/fuente-no-buscada']]]);
                }

                return Http::response(['model' => 'haiku-test', 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 30, 'output_tokens' => 40],
                    'content' => [['type' => 'text', 'text' => json_encode($this->extraction)]]]);
            }

            if ($request->url() === self::URL) {
                return Http::response('<html><p>' . self::TEXTO . '</p></html>', 200, ['Content-Type' => 'text/html']);
            }

            if ($request->url() === 'https://google.serper.dev/search') {
                return Http::response(['organic' => [['link' => self::URL, 'title' => 'Maridajes']], 'credits' => 1]);
            }

            throw new \RuntimeException('Solicitud inesperada: ' . $request->url());
        });
    }

    /**
     * Llama a `buscar_ficha_de_articulo` por el despacho real del bucle y devuelve lo que ve el modelo.
     *
     * @param  array  $input  Se suma al pedido base (artículo, preparar_descripcion).
     * @return array
     */
    protected function buscar(array $input = [])
    {
        $resultados = app(AsistenteIaService::class)->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'maridaje-' . uniqid(),
            'name'  => 'buscar_ficha_de_articulo',
            'input' => array_merge(['articulo_id' => $this->article->id, 'preparar_descripcion' => true], $input),
        ]], $this->conversation, $this->message);

        $cuerpo = json_decode($resultados[0]['content'], true);

        return is_array($cuerpo) ? $cuerpo : ['_crudo' => (string) $resultados[0]['content']];
    }

    /**
     * Confirma la tarjeta por el endpoint real.
     *
     * @param  int  $tarjeta_id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function confirmar($tarjeta_id)
    {
        return $this->postJson('/api/ai-conversations/' . $this->conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    // ---------------------------------------------------------------------
    // Ronda 2
    // ---------------------------------------------------------------------

    /**
     * La oración del Chardonnay no aporta platos al maridaje del Malbec: sólo quedan los dos de la oración que nombra al Malbec.
     *
     * @test
     */
    public function un_plato_de_otra_cepa_no_cuenta()
    {
        $resultados = app(AsistenteIaService::class)->execute_tool_calls([[
            'type' => 'tool_use', 'id' => 'maridaje-' . uniqid(), 'name' => 'buscar_ficha_de_articulo',
            'input' => ['articulo_id' => $this->article->id, 'preparar_descripcion' => false, 'seccion' => 'maridaje', 'cepa' => 'Malbec'],
        ]], $this->conversation, $this->message);

        $r = json_decode($resultados[0]['content'], true);
        $texto = json_encode($r, JSON_UNESCAPED_UNICODE);

        $this->assertTrue(!empty($r['found']), $texto);
        $this->assertStringContainsString('Maridaje sugerido para Malbec: carnes rojas a la parrilla y cordero patagónico.', $texto);
        $this->assertStringNotContainsString('pescados', $texto);
        $this->assertStringNotContainsString('mariscos', $texto);
    }
}

/** DNS de prueba: todo host es público salvo `interno.test` (mismo criterio que FichasWebConDnsDePrueba). */
class MaridajeCitaWebConDnsDePrueba extends ArticleWebFactsService
{
    protected function resolver_host($host)
    {
        return $host === 'interno.test' ? ['10.0.0.5'] : ['93.184.216.34'];
    }
}
