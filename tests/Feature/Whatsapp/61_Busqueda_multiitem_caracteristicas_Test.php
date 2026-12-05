<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappMultiItemSearchHelper;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Services\ArticleEmbeddingService;
use App\Services\WhatsappBotAiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use ReflectionClassConstant;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Misión agente-whatsapp-busqueda-multiitem (corrección de la revisión) — un pedido de UN solo producto con
 * una característica separada por coma o «y» («coca cola, zero», «remera blanca y negra») NO puede partirse
 * en dos ítems: la característica aparece siempre en algún nombre del catálogo, así que el portón por
 * catálogo validaba cada pieza por separado y se perdía el artículo que nombra las dos cosas
 * (COCA COLA ZERO 1.5L). La regla: si algún artículo del catálogo contiene palabras de dos piezas
 * adyacentes, son un solo producto y se hace la misma búsqueda única de siempre.
 *
 * Todo sin red (embedding fingido) y con catálogo FICTICIO.
 *
 * @group whatsapp
 */
class Busqueda_multiitem_caracteristicas_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    /**
     * Cantidad de embeddings pedidos al proveedor (uno por búsqueda).
     *
     * @var int
     */
    protected $embeddings = 0;

    /**
     * Prepara el dueño ficticio, su configuración de bot y la extensión del módulo.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => null,
            'services.openai.api_key'          => 'clave-openai-de-prueba',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba',
            'services.deepseek.model_agil'     => 'deepseek-flash-test',
            'services.deepseek.model_profundo' => 'deepseek-pro-test',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Almacen caracteristicas',
            'company_name' => 'Almacen caracteristicas',
            'email'        => 'caracteristicas-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-caracteristicas',
            'phone_number_id'          => '5491100000061',
            'webhook_secret'           => 'secreto-caracteristicas',
            'is_active'                => false,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
        ]);

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();
        if (! $extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']);
        }
        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');
    }

    /**
     * Crea los artículos activos del catálogo ficticio (sin vector: la búsqueda léxica decide).
     *
     * @param array<int,string> $names Nombres de artículo.
     * @return void
     */
    protected function sembrar(array $names)
    {
        foreach ($names as $name) {
            Article::create([
                'name'        => $name,
                'user_id'     => $this->comercio->id,
                'status'      => 'active',
                'final_price' => 1000,
                'stock'       => 10,
                'slug'        => Str::slug($name) . '-' . uniqid(),
            ]);
        }
    }

    /**
     * Finge la red: embedding de consulta [1,0,0], IA con respuesta fija; guarda los payloads de chat.
     *
     * @return void
     */
    protected function fingir_red()
    {
        Http::fake([
            'api.openai.com/*'    => Http::response([
                'model' => 'text-embedding-3-small',
                'data'  => [['embedding' => [1.0, 0.0, 0.0]]],
                'usage' => ['prompt_tokens' => 7, 'total_tokens' => 7],
            ], 200),
            'api.deepseek.com/*'  => Http::response([
                'model'   => 'modelo-de-prueba',
                'content' => [['type' => 'text', 'text' => 'Respuesta del agente.']],
                'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
            ], 200),
            'api.anthropic.com/*' => Http::response([
                'model'   => 'modelo-de-prueba',
                'content' => [['type' => 'text', 'text' => 'Respuesta del agente.']],
                'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
            ], 200),
            '*'                   => Http::response([], 200),
        ]);
    }

    /**
     * Cuenta los requests de embedding hechos desde el último `Http::fake`.
     *
     * @return int
     */
    protected function embeddings_pedidos()
    {
        $cantidad = 0;
        foreach (Http::recorded() as $par) {
            $url = $par[0]->url();
            if (strpos($url, 'api.openai.com') !== false && strpos($url, '/embeddings') !== false) {
                $cantidad++;
            }
        }

        return $cantidad;
    }

    /**
     * Nombres de artículo de la unión que devuelve `search_articles` para el mensaje, en orden, y la
     * cantidad de búsquedas (embeddings) que hizo.
     *
     * @param string $mensaje Texto del cliente.
     * @return array{names:array<int,string>,embeddings:int,items:int}
     */
    protected function buscar($mensaje)
    {
        $this->fingir_red();

        $resultado = WhatsappMultiItemSearchHelper::search_articles(
            new ArticleEmbeddingService(),
            $mensaje,
            (int) $this->comercio->id,
            (int) (new ReflectionClassConstant(WhatsappBotAiService::class, 'RAG_LIMIT'))->getValue()
        );

        return [
            'names'      => array_map(function ($article) {
                return is_array($article) ? $article['name'] : $article->name;
            }, $resultado['articles']),
            'embeddings' => $this->embeddings_pedidos(),
            'items'      => $resultado['items'],
        ];
    }

    /**
     * Nombres que devolvería HOY la búsqueda única con el texto completo (referencia).
     *
     * @param string $mensaje Texto del cliente.
     * @return array<int,string>
     */
    protected function nombres_de_hoy($mensaje)
    {
        $limit = (int) (new ReflectionClassConstant(WhatsappBotAiService::class, 'RAG_LIMIT'))->getValue();

        return array_map(function ($article) {
            return is_array($article) ? $article['name'] : $article->name;
        }, (new ArticleEmbeddingService())->search_hybrid_articles($mensaje, (int) $this->comercio->id, $limit)->all());
    }

    /**
     * Pedidos de UN producto con una característica separada: mensaje, catálogo y artículo que tiene que
     * llegar (el que nombra las dos cosas).
     *
     * @return array<string,array>
     */
    public function pedidos_de_un_solo_producto()
    {
        $coca = ['COCA COLA 500CC', 'COCA COLA 1L', 'COCA COLA 1.5L', 'COCA COLA 2L', 'COCA COLA 2.25L', 'COCA COLA 3L',
            'COCA COLA LIGHT 1.5L', 'COCA COLA VIDRIO 1L', 'COCA COLA ZERO 1.5L',
            'PEPSI ZERO 1.5L', 'FANTA ZERO 1.5L', 'SPRITE ZERO 1.5L', 'SEVEN UP ZERO 1.5L', 'MIRINDA ZERO 1.5L', 'PASO ZERO 1.5L'];

        return [
            'coca cola, zero'  => ['Tenés coca cola, zero?', $coca, 'COCA COLA ZERO 1.5L'],
            'vino tinto, malbec' => ['vino tinto, malbec', [
                'VINO TINTO MALBEC 750CC', 'VINO TINTO CABERNET 750CC', 'VINO TINTO BONARDA 750CC', 'VINO BLANCO TORRONTES 750CC',
                'VINO ROSADO MALBEC 750CC', 'MALBEC RESERVA 750CC',
            ], 'VINO TINTO MALBEC 750CC'],
            'pintura latex, blanca, 20 litros' => ['pintura latex, blanca, 20 litros', [
                'PINTURA LATEX BLANCA 20L', 'PINTURA LATEX COLOR 20L', 'PINTURA ESMALTE BLANCA 4L', 'ENDUIDO BLANCA 20L',
                'PINTURA LATEX BLANCA 4L',
            ], 'PINTURA LATEX BLANCA 20L'],
            'remera blanca y negra' => ['remera blanca y negra', [
                'REMERA BLANCA LISA', 'REMERA NEGRA LISA', 'REMERA BLANCA Y NEGRA RAYADA', 'PANTALON NEGRO', 'CAMISA BLANCA',
            ], 'REMERA BLANCA Y NEGRA RAYADA'],
        ];
    }

    /**
     * Un solo producto con característica separada: UNA sola búsqueda, el artículo que nombra las dos cosas
     * llega y el resultado es idéntico a la búsqueda única de hoy.
     *
     * @dataProvider pedidos_de_un_solo_producto
     * @group whatsapp
     * @test
     *
     * @param string            $mensaje  Texto del cliente.
     * @param array<int,string> $catalogo Nombres de artículo.
     * @param string            $esperado Artículo que nombra las dos cosas.
     * @return void
     */
    public function un_producto_con_caracteristica_es_una_sola_busqueda($mensaje, array $catalogo, $esperado)
    {
        $this->sembrar($catalogo);

        $resultado = $this->buscar($mensaje);

        $this->assertSame(1, $resultado['items'], 'Es un solo producto.');
        $this->assertSame(1, $resultado['embeddings'], 'Una sola búsqueda (un embedding).');
        $this->assertContains($esperado, $resultado['names']);
        $this->assertSame($this->nombres_de_hoy($mensaje), $resultado['names'], 'Idéntico a la búsqueda única de hoy.');
    }

    /**
     * La segmentación pura del helper devuelve una sola pieza para el pedido de un producto.
     *
     * @group whatsapp
     * @test
     * @return void
     */
    public function item_segments_fusiona_piezas_que_comparten_un_articulo()
    {
        $this->sembrar(['COCA COLA 1.5L', 'COCA COLA ZERO 1.5L', 'PEPSI ZERO 1.5L']);

        $items = WhatsappMultiItemSearchHelper::item_segments('Tenés coca cola, zero?', (int) $this->comercio->id);

        $this->assertCount(1, $items);
    }

    /**
     * Verdaderos multi-ítem siguen separados aunque existan artículos que contengan cada palabra por
     * separado: ningún artículo mezcla MARTILLO con PALA.
     *
     * @group whatsapp
     * @test
     * @return void
     */
    public function martillo_y_pala_siguen_yendo_por_item()
    {
        $this->sembrar(['MARTILLO CARPINTERO 500G', 'MARTILLO GALPONERO 750G', 'PALA ANCHA MANGO LARGO', 'PALA PUNTA CORAZON']);

        $resultado = $this->buscar('martillo, pala');

        $this->assertSame(2, $resultado['items']);
        $this->assertSame(2, $resultado['embeddings'], 'Una búsqueda por ítem.');
        $this->assertContains('MARTILLO CARPINTERO 500G', $resultado['names']);
        $this->assertContains('PALA ANCHA MANGO LARGO', $resultado['names']);
    }
}
