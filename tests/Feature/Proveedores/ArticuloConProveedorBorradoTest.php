<?php

namespace Tests\Feature\Proveedores;

use App\Http\Controllers\Helpers\providerOrder\NewProviderOrderHelper;
use App\Http\Controllers\Stock\SetProvider;
use App\Models\Article;
use App\Models\Provider;
use App\Models\ProviderOrder;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Un articulo cuyo proveedor fue borrado (soft delete) se puede seguir guardando.
 *
 * Causa medida: `Provider` usa SoftDeletes, asi que `$article->providers()->where(...)`
 * no ve al proveedor borrado, decide "no existe el vinculo" y hace `attach()` sobre una fila
 * `article_provider` que SI existe -> `Duplicate entry` contra el indice `uniq_article_provider`
 * (error 500 al guardar la ficha). El arreglo es que la verificacion de existencia incluya
 * a los proveedores borrados y actualice el pivot existente.
 *
 * Escenario base de cada test: usuario 500, proveedor P, articulo A con provider_id = P,
 * fila pivot (A, P) y despues P->delete() (soft delete).
 *
 * DatabaseTransactions (no RefreshDatabase): la base de testing esta sembrada de antes.
 *
 * IMPORTANTE: el codigo del test tiene que ser compatible con PHP 7.4 (sintaxis
 * de PHP 7.4 solamente, sin recursos de versiones posteriores).
 */
class ArticuloConProveedorBorradoTest extends TestCase
{
    use DatabaseTransactions;

    /** @var \App\Models\User Dueno de la base de testing (usuario 500). */
    protected $user;

    /** @var \App\Models\Provider Proveedor que se borra con soft delete. */
    protected $provider;

    /** @var \App\Models\Article Articulo cuyo proveedor esta borrado. */
    protected $article;

    /**
     * Autentica al usuario 500 (se saltea el test si la base no lo tiene sembrado).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::find(500);

        if (is_null($this->user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        $this->actingAs($this->user, 'web');
    }

    /**
     * Crea un proveedor del usuario de prueba.
     *
     * @param  string $name
     * @return \App\Models\Provider
     */
    protected function crear_proveedor($name)
    {
        $provider = new Provider();

        $provider->name    = $name;
        $provider->user_id = $this->user->id;
        $provider->status  = 'active';

        $provider->save();

        return $provider;
    }

    /**
     * Arma el escenario base: proveedor P, articulo A (provider_id = P, 'COD-VIEJO', costo 100)
     * y la fila pivot (A, P). Si $borrar_proveedor, P queda borrado con soft delete.
     *
     * @param  bool $borrar_proveedor
     * @return void
     */
    protected function armar_escenario($borrar_proveedor = true)
    {
        $this->provider = $this->crear_proveedor('ZZ Proveedor borrado');

        $this->article = new Article();

        $this->article->user_id       = $this->user->id;
        $this->article->name          = 'ZZ Articulo con proveedor borrado';
        $this->article->status        = 'active';
        $this->article->iva_id        = 2;
        $this->article->provider_id   = $this->provider->id;
        $this->article->provider_code = 'COD-VIEJO';
        $this->article->cost          = 100;
        $this->article->save();

        DB::table('article_provider')->insert([
            'article_id'    => $this->article->id,
            'provider_id'   => $this->provider->id,
            'cost'          => 100,
            'provider_code' => 'COD-VIEJO',
        ]);

        if ($borrar_proveedor) {
            $this->provider->delete();
        }
    }

    /**
     * Payload minimo que acepta ArticleController (mismo molde que MargenCeroTest): varias
     * columnas de `articles` son NOT NULL sin default y el controlador las asigna tal cual.
     *
     * @param  array $props
     * @return array
     */
    protected function payload(array $props = [])
    {
        return array_merge([
            /* El controlador toma el articulo de $request->id, no de la ruta. */
            'id'                             => $this->article->id,
            'name'                           => 'ZZ Articulo con proveedor borrado',
            'cost'                           => 100,
            'iva_id'                         => 2,
            'aplicar_iva'                    => 1,
            'apply_provider_percentage_gain' => 0,
            'cost_in_dollars'                => 0,
            'provider_cost_in_dollars'       => 0,
            'online'                         => 0,
            'in_offer'                       => 0,
            'precio_pausado'                 => 0,
            'default_in_vender'              => 0,
            'personalizar_price_en_vender'   => 0,
            'omitir_en_lista_pdf'            => 0,
            'mercado_libre'                  => 0,
            'disponible_tienda_nube'         => 0,
            'requires_shipping'              => 0,
            'free_shipping'                  => 0,
            'es_insumo'                      => 0,
            'featured'                       => 0,
            'price_types'                    => [],
            'price_type_monedas'             => [],
            'tags'                           => [],
            'addresses'                      => [],
            'childrens'                      => [],
        ], $props);
    }

    /**
     * Cuenta las filas pivot (A, P) directo en la tabla, sin pasar por el scope de soft delete.
     *
     * @return int
     */
    protected function contar_pivot()
    {
        return DB::table('article_provider')
            ->where('article_id', $this->article->id)
            ->where('provider_id', $this->provider->id)
            ->count();
    }

    /**
     * CA1, CA2 y CA3: guardar la ficha con el proveedor borrado responde 200, actualiza el
     * pivot existente (sin duplicarlo) y no revive al proveedor ni cambia el de la ficha.
     *
     * @return void
     */
    public function test_guardar_ficha_con_proveedor_borrado_actualiza_el_pivot_existente()
    {
        $this->armar_escenario();

        $filas_antes = DB::table('article_provider')->where('article_id', $this->article->id)->count();

        $response = $this->putJson('/api/article/' . $this->article->id, $this->payload([
            'provider_id'   => $this->provider->id,
            'cost'          => 150,
            'provider_code' => 'COD-NUEVO',
        ]));

        // CA1: hoy responde 500 (Duplicate entry en uniq_article_provider).
        $response->assertStatus(200);

        // CA2: una sola fila (A, P) con los datos nuevos y price = final_price del articulo.
        $this->assertSame(1, $this->contar_pivot());

        $fila = DB::table('article_provider')
            ->where('article_id', $this->article->id)
            ->where('provider_id', $this->provider->id)
            ->first();

        $article = Article::find($this->article->id);

        $this->assertEquals(150, (float) $fila->cost);
        $this->assertSame('COD-NUEVO', $fila->provider_code);
        // La columna article_provider.price es integer: se compara el precio redondeado.
        $this->assertEquals(round((float) $article->final_price), (float) $fila->price);

        // CA3: el proveedor de la ficha sigue siendo P, P sigue borrado y no hay filas de mas.
        $this->assertEquals($this->provider->id, $article->provider_id);
        $this->assertNotNull(DB::table('providers')->where('id', $this->provider->id)->value('deleted_at'));
        $this->assertSame(
            $filas_antes,
            DB::table('article_provider')->where('article_id', $this->article->id)->count()
        );
    }

    /**
     * CA4: cambiar al proveedor borrado por `PUT article/change-provider` responde 200 y deja
     * una sola fila (A, P). Si el helper de cambio de proveedor rechazara al borrado por diseno
     * con otro codigo, hay que avisar antes de tocar esta asercion.
     *
     * @return void
     */
    public function test_cambiar_al_proveedor_borrado_no_duplica_el_pivot()
    {
        $this->armar_escenario();

        $response = $this->putJson('/api/article/change-provider', [
            'id'          => $this->article->id,
            'provider_id' => $this->provider->id,
        ]);

        $response->assertStatus(200);

        $this->assertSame(1, $this->contar_pivot());
    }

    /**
     * CA5: una compra a un proveedor que se borro antes de recibirla actualiza el pivot
     * existente con el costo y el codigo de la compra, sin lanzar excepcion.
     *
     * @return void
     */
    public function test_compra_de_proveedor_borrado_actualiza_el_pivot_existente()
    {
        $this->armar_escenario();

        $orden = ProviderOrder::create([
            'num'                      => mt_rand(9000000, 9999999),
            'provider_id'              => $this->provider->id,
            'provider_order_status_id' => 1,
            'update_stock'             => 0,
            'update_prices'            => 0,
            'generate_current_acount'  => 0,
            'precios_incluyen_iva'     => false,
            'moneda_id'                => 1,
            'user_id'                  => $this->user->id,
        ]);

        $helper = new NewProviderOrderHelper($orden, []);

        $helper->catalogar_costo_proveedor(
            Article::find($this->article->id),
            ['provider_code' => 'COD-COMPRA', 'pivot' => ['cost' => 80]]
        );

        $this->assertSame(1, $this->contar_pivot());

        $fila = DB::table('article_provider')
            ->where('article_id', $this->article->id)
            ->where('provider_id', $this->provider->id)
            ->first();

        $this->assertEquals(80, (float) $fila->cost);
        $this->assertSame('COD-COMPRA', $fila->provider_code);
    }

    /**
     * CA6: un movimiento de stock cuyo proveedor esta borrado (relacion forzada, porque
     * `StockMovement::provider()` normalmente lo excluye) no duplica el pivot. Es un blindaje:
     * puede pasar hoy; lo que fija es que no se rompa.
     *
     * @return void
     */
    public function test_movimiento_de_stock_con_proveedor_borrado_no_duplica_el_pivot()
    {
        $this->armar_escenario();

        $movimiento = new StockMovement();
        $movimiento->provider_id = $this->provider->id;
        $movimiento->amount      = 5;
        $movimiento->setRelation('provider', Provider::withTrashed()->find($this->provider->id));

        SetProvider::set_provider($movimiento, Article::find($this->article->id), []);

        $this->assertSame(1, $this->contar_pivot());
    }

    /**
     * CA7: el comando set_article_provider_codes sobre un articulo cuyo unico pivot es de un
     * proveedor borrado termina con codigo 0 y deja una sola fila (A, P) con el codigo del
     * articulo. Se vacia el codigo del pivot para que el comando lo tome como candidato.
     *
     * @return void
     */
    public function test_comando_de_codigos_con_proveedor_borrado_no_duplica_el_pivot()
    {
        $this->armar_escenario();

        DB::table('article_provider')
            ->where('article_id', $this->article->id)
            ->where('provider_id', $this->provider->id)
            ->update(['provider_code' => null]);

        // El comando lee el usuario de config('app.USER_ID').
        config(['app.USER_ID' => $this->user->id]);

        // Filtra id > article_id: recorre solo A y lo creado despues.
        $codigo = Artisan::call('set_article_provider_codes', ['article_id' => $this->article->id - 1]);

        $this->assertSame(0, $codigo);
        $this->assertSame(1, $this->contar_pivot());

        $fila = DB::table('article_provider')
            ->where('article_id', $this->article->id)
            ->where('provider_id', $this->provider->id)
            ->first();

        $this->assertSame('COD-VIEJO', $fila->provider_code);
    }

    /**
     * CA8 (no regresion): con proveedor vigente (no borrado), guardar la ficha crea la fila si
     * no existia y la actualiza sin duplicar si ya existia.
     *
     * @return void
     */
    public function test_guardar_ficha_con_proveedor_vigente_sigue_creando_y_actualizando_el_pivot()
    {
        $this->armar_escenario(false);

        // Sin fila pivot: la ficha la crea.
        DB::table('article_provider')
            ->where('article_id', $this->article->id)
            ->where('provider_id', $this->provider->id)
            ->delete();

        $this->putJson('/api/article/' . $this->article->id, $this->payload([
            'provider_id'   => $this->provider->id,
            'cost'          => 120,
            'provider_code' => 'COD-A',
        ]))->assertStatus(200);

        $this->assertSame(1, $this->contar_pivot());
        $this->assertEquals(120, (float) DB::table('article_provider')
            ->where('article_id', $this->article->id)
            ->where('provider_id', $this->provider->id)
            ->value('cost'));

        // Con fila existente: la actualiza sin duplicar.
        $this->putJson('/api/article/' . $this->article->id, $this->payload([
            'provider_id'   => $this->provider->id,
            'cost'          => 130,
            'provider_code' => 'COD-B',
        ]))->assertStatus(200);

        $this->assertSame(1, $this->contar_pivot());

        $fila = DB::table('article_provider')
            ->where('article_id', $this->article->id)
            ->where('provider_id', $this->provider->id)
            ->first();

        $this->assertEquals(130, (float) $fila->cost);
        $this->assertSame('COD-B', $fila->provider_code);
    }
}
