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
 * Misión agente-pedido-varias-lineas — un pedido con un producto por renglón que empieza con cantidad
 * («1 CAJA DE LUIGI BOSCA MALBEC», «2 BOTELLAS DE FERNET»...) tiene que partirse en un ítem por renglón.
 * Antes la fusión por co-ocurrencia del catálogo juntaba los renglones en un solo ítem (palabras compartidas
 * como «caja» o «malbec», o nombres que mezclan palabras de dos renglones), y la búsqueda única cortaba
 * en 8 palabras: se perdían Luigi Bosca Malbec, Salentein Brut Nature y el fernet.
 *
 * Todo sin red (embedding fingido) y con el catálogo real (nombres) del caso de Truvari.
 *
 * @group whatsapp
 */
class Busqueda_multiitem_pedido_por_renglones_Test extends TestCase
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
            'phone_number_id'          => '5491100000062',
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
     * Catálogo del caso de Truvari (nombres reales, todos con stock).
     *
     * @return array<int,string>
     */
    protected function catalogo_truvari()
    {
        return [
            'Luigi Bosca Malbec', 'LUIGI BOSCA APUNTES MALBEC ORGANICO', 'LUIGI BOSCA APUNTES CABERNET SAUV. VALLE DE CANOTA',
            'LUIGI BOSCA CABERNET SAUVIGNON', 'LUIGI BOSCA DE SANGRE CABERNET FRANC', 'Luigi Bosca Brut Nature',
            'Luigi Bosca de Sangre Malbec DOC', 'Rutini Cabernet Malbec', 'Rutini Malbec estuche x 1', 'Rutini Brut Nature',
            'ESTUCHE MADERA RUTINI COLECCION MIX 6', 'Rutini Encuentro Malbec', 'SALENTEIN BRUT NATURE', 'SALENTEIN EXTRA BRUT',
            'SALENTEIN RESERVE MALBEC', 'FERNET BRANCA 750ML',
        ];
    }

    /**
     * CA1: los cuatro renglones del mensaje de Truvari son cuatro ítems.
     *
     * @group whatsapp
     * @test
     * @return void
     */
    public function item_segments_devuelve_un_item_por_renglon_con_cantidad()
    {
        $this->sembrar($this->catalogo_truvari());

        $mensaje = "1 CAJA DE LUIGI BOSCA MALBEC\n1 CAJA DE RUTINI CABERNET MALBEC\n1 CAJA DE SALENTEIN BRUT NATURE\n2 BOTELLAS DE FERNET";

        $items = WhatsappMultiItemSearchHelper::item_segments($mensaje, (int) $this->comercio->id);

        $this->assertCount(4, $items);
    }

    /**
     * CA2: la búsqueda del mensaje de Truvari trae los cuatro productos pedidos.
     *
     * @group whatsapp
     * @test
     * @return void
     */
    public function search_articles_trae_los_cuatro_productos_pedidos()
    {
        $this->sembrar($this->catalogo_truvari());

        $mensaje = "1 CAJA DE LUIGI BOSCA MALBEC\n1 CAJA DE RUTINI CABERNET MALBEC\n1 CAJA DE SALENTEIN BRUT NATURE\n2 BOTELLAS DE FERNET";

        $resultado = $this->buscar($mensaje);

        $this->assertSame(4, $resultado['items'], 'Un ítem por renglón.');
        $this->assertContains('Luigi Bosca Malbec', $resultado['names']);
        $this->assertContains('Rutini Cabernet Malbec', $resultado['names']);
        $this->assertContains('SALENTEIN BRUT NATURE', $resultado['names']);
        $this->assertContains('FERNET BRANCA 750ML', $resultado['names']);
    }

    /**
     * CA4: la variante en una sola línea separada por comas también son tres ítems.
     *
     * @group whatsapp
     * @test
     * @return void
     */
    public function pedido_en_una_linea_con_comas_y_cantidades_son_tres_items()
    {
        $this->sembrar($this->catalogo_truvari());

        $mensaje = '1 caja de luigi bosca malbec, 1 caja de rutini cabernet malbec, 2 botellas de fernet';

        $items = WhatsappMultiItemSearchHelper::item_segments($mensaje, (int) $this->comercio->id);

        $this->assertCount(3, $items);
    }
}
