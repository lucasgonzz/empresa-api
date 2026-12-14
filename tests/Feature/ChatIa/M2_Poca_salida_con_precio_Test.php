<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ArticulosSinRotacionIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\FichaArticuloIaHelper;
use App\Models\Article;
use App\Models\PriceType;
use App\Models\Sale;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261213 — M2 (CA6): la lista de artículos de «poca salida» trae el PRECIO.
 *
 * EL CASO REAL (informe del 13/12, conversación 609): el dueño pidió los artículos de poca salida «para
 * armar ofertas»; la herramienta no devolvía el precio de venta y el modelo no podía armar la oferta.
 * `consultar_articulos_sin_rotacion` ya trae stock, días sin venta y valor a costo; falta `precio`, con
 * el MISMO criterio que la ficha del artículo (FichaArticuloIaHelper::precio): con listas de precio la
 * lista que se cobra, si no el final_price, si no el price.
 *
 * @group chat-ia
 */
class M2_Poca_salida_con_precio_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => null]);

        $this->comercio = User::create([
            'name'     => 'Comercio poca salida M2',
            'email'    => 'poca-salida-m2-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);
    }

    /**
     * Un artículo activo con stock, cargado hace 200 días.
     *
     * @param  string  $nombre
     * @param  float  $stock
     * @param  float|null  $precio_final
     * @return Article
     */
    protected function articulo($nombre, $stock, $precio_final)
    {
        $articulo = Article::create([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'stock'       => $stock,
            'cost'        => 100,
            'final_price' => $precio_final,
        ]);

        DB::table('articles')->where('id', $articulo->id)->update(['created_at' => now()->subDays(200)]);

        return $articulo->fresh();
    }

    /**
     * Una venta real de unas pocas unidades (lo que lo deja como «poco vendido»).
     *
     * @param  Article  $articulo
     * @param  float  $unidades
     * @param  int  $dias
     * @return void
     */
    protected function venta(Article $articulo, $unidades, $dias)
    {
        $venta = Sale::create(['user_id' => $this->comercio->id, 'total' => 100, 'terminada' => 1, 'moneda_id' => 1, 'created_at' => now()->subDays($dias)]);

        DB::table('article_purchases')->insert([
            'article_id' => $articulo->id,
            'sale_id'    => $venta->id,
            'amount'     => $unidades,
            'created_at' => now()->subDays($dias),
        ]);
    }

    /**
     * El precio que daría la ficha del artículo (el criterio oficial), llamado por reflexión porque hoy
     * el método es `protected`.
     *
     * @param  Article  $articulo
     * @return float
     */
    protected function precio_de_la_ficha(Article $articulo)
    {
        $articulo->load('price_types');

        $metodo = new \ReflectionMethod(FichaArticuloIaHelper::class, 'precio');
        $metodo->setAccessible(true);

        return $metodo->invoke(null, $articulo, $this->comercio->id);
    }

    /**
     * CA6 (a): cada fila de `articulos` (sin venta) y de `poco_vendidos` trae `precio` (el final_price).
     *
     * @test
     */
    public function ca6_cada_fila_trae_el_precio_de_venta()
    {
        $sin_venta = $this->articulo('zz-m2 PASTINA SIN VENTA', 10, 1000);
        $poco = $this->articulo('zz-m2 FIDEO POCO VENDIDO', 8, 2500);

        $this->venta($poco, 3, 10);

        $respuesta = ArticulosSinRotacionIaHelper::consultar($this->comercio->id, ['incluir_poco_vendidos' => true, 'limite' => 10]);

        $this->assertCount(1, $respuesta['articulos']);
        $this->assertCount(1, $respuesta['poco_vendidos']);

        $this->assertArrayHasKey('precio', $respuesta['articulos'][0], 'Los sin rotación tienen que traer el precio.');
        $this->assertEquals(1000.0, $respuesta['articulos'][0]['precio']);

        $this->assertArrayHasKey('precio', $respuesta['poco_vendidos'][0], 'Los poco vendidos tienen que traer el precio.');
        $this->assertEquals(2500.0, $respuesta['poco_vendidos'][0]['precio']);
    }

    /**
     * CA6 (b): con listas de precio, el precio es el de la lista que se cobra, igual al de la ficha.
     *
     * @test
     */
    public function ca6_con_listas_de_precio_trae_el_de_la_lista()
    {
        User::where('id', $this->comercio->id)->update(['listas_de_precio' => 1]);

        $this->comercio = User::find($this->comercio->id);

        $sin_venta = $this->articulo('zz-m2 PASTINA CON LISTA', 10, 1000);

        $lista = PriceType::create(['name' => 'zz-m2 Lista mayorista', 'user_id' => $this->comercio->id, 'position' => 1]);

        $sin_venta->price_types()->attach($lista->id, ['final_price' => 3800]);

        $esperado = $this->precio_de_la_ficha($sin_venta->fresh());

        $this->assertEquals(3800.0, $esperado, 'El fixture tiene que resolver a la lista (control del propio test).');

        $respuesta = ArticulosSinRotacionIaHelper::consultar($this->comercio->id, []);

        $this->assertCount(1, $respuesta['articulos']);
        $this->assertArrayHasKey('precio', $respuesta['articulos'][0]);
        $this->assertEquals($esperado, $respuesta['articulos'][0]['precio'], 'Con listas, el precio es el de la lista, no el final_price del artículo.');
    }

    /**
     * CA6 (c): la descripción de la herramienta enseña al modelo que sirve para «poca salida» y que trae
     * precio.
     *
     * @test
     */
    public function ca6_la_descripcion_de_la_herramienta_habla_de_poca_salida_y_precio()
    {
        $servicio = new AsistenteIaService();

        $registro = new \ReflectionMethod(AsistenteIaService::class, 'registro_de_lectura');
        $registro->setAccessible(true);

        $descripcion = null;

        foreach ($registro->invoke($servicio) as $herramienta) {

            if ($herramienta['name'] === 'consultar_articulos_sin_rotacion') {
                $descripcion = $herramienta['description'];
            }
        }

        $this->assertNotNull($descripcion, 'La herramienta tiene que estar en el registro de lectura.');
        $this->assertStringContainsStringIgnoringCase('poca salida', $descripcion);
        $this->assertStringContainsStringIgnoringCase('precio', $descripcion);
    }
}
