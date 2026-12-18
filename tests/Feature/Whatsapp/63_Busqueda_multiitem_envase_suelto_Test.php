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
 * Misión agente-pedido-varias-lineas (ronda 2) — una pieza que sólo tiene cantidad, unidad y envase
 * («lata», «6 latas», «2 botellas», «1 caja») NO es un ítem propio: se pega al producto anterior. Si no,
 * se buscaba «lata» o «caja» sola y traía ruido.
 *
 * @group whatsapp
 */
class Busqueda_multiitem_envase_suelto_Test extends TestCase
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
            'name'         => 'Almacen renglones',
            'company_name' => 'Almacen renglones',
            'email'        => 'renglones-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-renglones',
            'phone_number_id'          => '5491100000063',
            'webhook_secret'           => 'secreto-renglones',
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
     * Pedidos de UN producto con una pieza de sólo cantidad y envase: mensaje y artículo que tiene que llegar.
     *
     * @return array<string,array>
     */
    public function pedidos_con_envase_suelto()
    {
        return [
            'quilmes, lata'              => ['quilmes, lata', 'QUILMES LATA 473CC'],
            'cerveza quilmes, 6 latas'   => ['cerveza quilmes, 6 latas', 'CERVEZA QUILMES LATA 473CC'],
            'fernet branca, 2 botellas'  => ['fernet branca, 2 botellas', 'FERNET BRANCA 750ML'],
            'fernet, 1 caja'             => ['fernet, 1 caja', 'FERNET BRANCA 750ML'],
        ];
    }

    /**
     * Una pieza de sólo cantidad y envase se pega al producto: un solo ítem y el artículo pedido llega.
     *
     * @dataProvider pedidos_con_envase_suelto
     * @group whatsapp
     * @test
     *
     * @param string $mensaje  Texto del cliente.
     * @param string $esperado Artículo que tiene que llegar.
     * @return void
     */
    public function una_pieza_de_solo_envase_no_es_un_item_propio($mensaje, $esperado)
    {
        $this->sembrar([
            'QUILMES LATA 473CC', 'CERVEZA QUILMES LATA 473CC', 'CERVEZA BRAHMA LATA 473CC', 'ATUN LATA 170G',
            'DURAZNO EN LATA 820G', 'FERNET BRANCA 750ML', 'FERNET VITTONE 750ML', 'BOTELLA TERMICA 1L',
            'BOTELLA DE VIDRIO 500CC', 'CAJA DE HERRAMIENTAS', 'CAJA ORGANIZADORA 20L',
        ]);

        $items = WhatsappMultiItemSearchHelper::item_segments($mensaje, (int) $this->comercio->id);
        $this->assertCount(1, $items, 'Es un solo producto.');

        $resultado = $this->buscar($mensaje);
        $this->assertSame(1, $resultado['items']);
        $this->assertContains($esperado, $resultado['names']);
    }
}
