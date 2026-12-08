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
 * Misión asistente-diario-20261204, unidad U5 (problema P3, alta) — «Maridaje sugerido» por cepa en la ficha.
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
class U234_Maridaje_sugerido_por_cepa_Test extends TestCase
{
    use DatabaseTransactions;

    /** Página fake de la que sale la sugerencia. */
    const URL = 'https://maridajes.test/malbec';

    /** Texto de la página fake. */
    const TEXTO = 'El Malbec acompaña muy bien carnes rojas a la parrilla, cordero patagónico y pastas con salsa de tomate.';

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
            ['plato' => 'pastas con salsa de tomate', 'evidence' => 'pastas con salsa de tomate', 'source_url' => self::URL],
            // La cita no está en la página: el sistema la descarta.
            ['plato' => 'sushi', 'evidence' => 'sushi con un Malbec joven y frutal', 'source_url' => self::URL],
        ]];

        // El resolvedor de DNS de prueba (host público) como en Fichas_web_de_articulos_Test.
        $this->app->bind(ArticleWebFactsService::class, function ($app, $parameters) {
            return new MaridajeWebConDnsDePrueba($parameters['owner'], isset($parameters['person']) ? $parameters['person'] : null);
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
    // CA20-CA22
    // ---------------------------------------------------------------------

    /**
     * CA20: la tarjeta lleva la sección «Maridaje sugerido» con el contenido EXACTO que compone el sistema (sin el
     * «sushi» no verificado, sin «Fuente» ni «http» en el contenido), el renglón «Fuente» con la URL y el aviso.
     *
     * @test
     */
    public function maridaje_con_platos_verificados()
    {
        $r = $this->buscar(['seccion' => 'maridaje', 'cepa' => 'Malbec']);

        $this->assertTrue(!empty($r['found']), 'El maridaje por cepa se arma: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertTrue(!empty($r['propuesta']['ok']), 'Con preparar_descripcion se crea la tarjeta: ' . json_encode($r, JSON_UNESCAPED_UNICODE));

        $presentacion = AiMessageAction::find($r['propuesta']['tarjeta_id'])->presentacion;

        $por_etiqueta = [];
        foreach ($presentacion['renglones'] as $renglon) {
            $por_etiqueta[$renglon['etiqueta']][] = $renglon['valor'];
        }

        $this->assertArrayHasKey('Maridaje sugerido', $por_etiqueta, 'Título fijo de la sección.');
        $this->assertSame(self::CONTENIDO, $por_etiqueta['Maridaje sugerido'][0]);
        $this->assertStringNotContainsString('sushi', json_encode($presentacion, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('Fuente', $por_etiqueta['Maridaje sugerido'][0]);
        $this->assertStringNotContainsString('http', $por_etiqueta['Maridaje sugerido'][0]);
        $this->assertSame([self::URL], $por_etiqueta['Fuente'], 'La fuente va en su propio renglón.');
        $this->assertStringContainsString('Sugerencia general para la cepa Malbec', (string) $presentacion['aviso']);
    }

    /**
     * CA21: al confirmar se guarda el título y el contenido, con confianza baja y la URL en las fuentes.
     *
     * @test
     */
    public function confirmar_guarda_la_seccion()
    {
        $r = $this->buscar(['seccion' => 'maridaje', 'cepa' => 'Malbec']);

        $this->assertTrue(!empty($r['propuesta']['ok']), json_encode($r, JSON_UNESCAPED_UNICODE));

        $this->confirmar($r['propuesta']['tarjeta_id'])->assertOk();

        $guardada = $this->article->descriptions()->where('title', 'Maridaje sugerido')->first();

        $this->assertNotNull($guardada, 'Quedó la descripción «Maridaje sugerido».');
        $this->assertSame(self::CONTENIDO, $guardada->content);
        $this->assertSame('low', $guardada->ai_confidence);
        $this->assertStringContainsString(self::URL, json_encode($guardada->ai_sources, JSON_UNESCAPED_SLASHES));
        $this->assertTrue((bool) $guardada->ai_generated);
    }

    /**
     * CA22: con una sola sugerencia verificada no alcanza (found en false, sin tarjeta); sin cepa en el pedido ni en el
     * artículo, error que la pide; y con la cepa del artículo (`cepa_id`) alcanza sin que el pedido la traiga.
     *
     * @test
     */
    public function sin_evidencia_suficiente_o_sin_cepa()
    {
        // 1) Sólo una sugerencia con cita verdadera.
        $this->extraction['sugerencias'] = [
            ['plato' => 'carnes rojas a la parrilla', 'evidence' => 'carnes rojas a la parrilla', 'source_url' => self::URL],
            ['plato' => 'sushi', 'evidence' => 'sushi con un Malbec joven y frutal', 'source_url' => self::URL],
        ];

        $r = $this->buscar(['seccion' => 'maridaje', 'cepa' => 'Malbec']);

        $this->assertArrayHasKey('found', $r, 'La sección maridaje se reconoce: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertFalse($r['found']);
        $this->assertArrayNotHasKey('consulta_id', $r);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $this->conversation->id)->count(), 'Sin tarjeta.');
        $this->assertStringContainsString('No encontré sugerencias de maridaje verificables para Malbec', json_encode($r, JSON_UNESCAPED_UNICODE));

        // 2) Sin cepa en el pedido ni en el artículo.
        $r = $this->buscar(['seccion' => 'maridaje']);

        $this->assertArrayHasKey('error', $r, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Decime la cepa', $r['error']);

        // 3) La cepa sale de la ficha del artículo (`articles.cepa_id`).
        $this->extraction['sugerencias'] = [
            ['plato' => 'carnes rojas a la parrilla', 'evidence' => 'carnes rojas a la parrilla', 'source_url' => self::URL],
            ['plato' => 'cordero patagónico', 'evidence' => 'cordero patagónico', 'source_url' => self::URL],
        ];

        $cepa = Cepa::create(['name' => 'Malbec', 'user_id' => $this->owner->id]);
        DB::table('articles')->where('id', $this->article->id)->update(['cepa_id' => $cepa->id]);

        $r = $this->buscar(['seccion' => 'maridaje']);

        $this->assertTrue(!empty($r['found']), 'Con la cepa del artículo alcanza: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Maridaje sugerido para Malbec: carnes rojas a la parrilla y cordero patagónico.', json_encode($r, JSON_UNESCAPED_UNICODE));
    }
}

/** DNS de prueba: todo host es público salvo `interno.test` (mismo criterio que FichasWebConDnsDePrueba). */
class MaridajeWebConDnsDePrueba extends ArticleWebFactsService
{
    protected function resolver_host($host)
    {
        return $host === 'interno.test' ? ['10.0.0.5'] : ['93.184.216.34'];
    }
}
