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
 * Misión agente-pedido-varias-lineas, ronda 3 — dentro del grupo combinado de la búsqueda, el artículo cuyo
 * nombre coincide ENTERO con lo pedido («Luigi Bosca Malbec» para «1 CAJA DE LUIGI BOSCA MALBEC») va antes
 * que los que tienen palabras de más («LUIGI BOSCA FINCA LOS NOBLES MALBEC DOC»), aunque estos tengan más
 * similitud vectorial. Antes decidía sólo la similitud y el agente le preguntaba al cliente «¿cuál?».
 *
 * Sin red (embedding fingido [1,0,0]); los artículos llevan vector propio guardado por SQL crudo.
 *
 * @group whatsapp
 */
class Busqueda_nombre_exacto_primero_Test extends TestCase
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
     * Artículo del catálogo con su vector guardado por SQL crudo (similitud `$s` con la consulta [1,0,0]).
     *
     * @param string $nombre
     * @param float  $s
     * @return Article
     */
    protected function articulo($nombre, $s)
    {
        $article = Article::create([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 1000,
            'stock'       => 10,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
        ]);

        DB::table('articles')->where('id', $article->id)->update([
            'embedding' => json_encode([$s, sqrt(max(0.0, 1 - $s * $s)), 0.0]),
        ]);

        return $article;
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
            'LUIGI BOSCA FINCA LOS NOBLES MALBEC DOC', 'Luigi Bosca de Sangre Malbec Valle de UCO',
        ];
    }

    /**
     * Siembra el catálogo de Truvari: el exacto «Luigi Bosca Malbec» con similitud BAJA (0.50) y los que
     * tienen palabras de más con similitud ALTA (Finca Los Nobles 0.90, el resto de Luigi 0.60); lo demás 0.10.
     *
     * @return void
     */
    protected function sembrar_con_vectores()
    {
        $altas = [
            'LUIGI BOSCA FINCA LOS NOBLES MALBEC DOC' => 0.90,
            'Luigi Bosca de Sangre Malbec Valle de UCO' => 0.80,
            'LUIGI BOSCA APUNTES MALBEC ORGANICO' => 0.70,
            'Luigi Bosca de Sangre Malbec DOC' => 0.60,
            'Luigi Bosca Malbec' => 0.50,
        ];

        foreach ($this->catalogo_truvari() as $nombre) {
            $this->articulo($nombre, isset($altas[$nombre]) ? $altas[$nombre] : 0.10);
        }
    }

    /**
     * El nombre que coincide entero con el renglón es el primer artículo de su ítem y de la lista total,
     * aunque Finca Los Nobles tenga más similitud vectorial. Los otros Luigi Malbec siguen apareciendo.
     *
     * @group whatsapp
     * @test
     * @return void
     */
    public function el_nombre_exacto_va_primero_aunque_tenga_menos_similitud()
    {
        $this->sembrar_con_vectores();

        $mensaje = "1 CAJA DE LUIGI BOSCA MALBEC\n1 CAJA DE RUTINI CABERNET MALBEC\n1 CAJA DE SALENTEIN BRUT NATURE\n2 BOTELLAS DE FERNET";

        $resultado = $this->buscar($mensaje);

        $this->assertSame(4, $resultado['items'], 'Un ítem por renglón.');
        $this->assertSame('Luigi Bosca Malbec', $resultado['names'][0], 'El exacto es el primero de la lista total.');
        $this->assertContains('LUIGI BOSCA FINCA LOS NOBLES MALBEC DOC', $resultado['names'], 'Los parecidos siguen ofreciéndose.');
    }
}
