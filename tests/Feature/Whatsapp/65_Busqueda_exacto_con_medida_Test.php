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
 * Misión agente-pedido-varias-lineas, ronda 3 — un nombre con la medida EQUIVOCADA no es «exacto»:
 * para «pintura latex blanca 20 litros», «PINTURA LATEX BLANCA 4 LITROS» no pasa adelante de la lata
 * de 20 (que tiene más similitud) sólo porque no trae palabras de más.
 *
 * Sin red (embedding fingido [1,0,0]); los artículos llevan vector propio por SQL crudo.
 *
 * @group whatsapp
 */
class Busqueda_exacto_con_medida_Test extends TestCase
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
     * La medida que no coincide saca al nombre de «exacto»: el primero es el de 20 litros.
     *
     * @group whatsapp
     * @test
     * @return void
     */
    public function un_nombre_con_otra_medida_no_pasa_adelante()
    {
        $this->articulo('PINTURA LATEX BLANCA 4 LITROS', 0.60);
        $this->articulo('PINTURA LATEX BLANCA ALBA 20 LTS', 0.90);
        $this->articulo('PINTURA LATEX NEGRA 20 LITROS', 0.70);

        $resultado = $this->buscar('pintura latex blanca 20 litros');

        $this->assertNotSame('PINTURA LATEX BLANCA 4 LITROS', $resultado['names'][0]);
        $this->assertSame('PINTURA LATEX BLANCA ALBA 20 LTS', $resultado['names'][0]);
    }
}
