<?php

namespace Tests\Feature\VinculacionDeInventario;

use App\Http\Controllers\Stock\SetArticleStock\SetArticleStock;
use App\Models\Article;
use App\Models\ConceptoStockMovement;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Ticket #222 (misión soporte-t222-m61): los conceptos "Creacion de deposito", "Actualizacion de deposito" e
 * "Importacion de excel" abren el PRIMER depósito de un artículo con stock global, y
 * `setArticleStockFromAddresses` pisa el stock con la suma de depósitos. El total puede cambiar más que
 * |amount| (global 10, depósito creado con 0 -> el origen queda en 0 con A = 0), así que la condición de la
 * base (P - A <= 0 < P + A) no ve el cruce y la copia quedaba disponible con el origen agotado. El gancho
 * tiene que sumar el cruce según el "antes" en memoria.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types,
 * promoción de constructor, propiedades de sólo lectura, enum ni atributos.
 *
 * @group vinculacion-disponibilidad
 */
class Disponibilidad_primer_deposito_Test extends DisponibilidadDeCopiasTestCase
{
    /**
     * Arma Fénix → Galván con sus sucursales.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->escenario();
        $this->armar_sucursales();
    }

    /**
     * Corre el gancho real con un movimiento "Creacion de deposito" hacia la sucursal de Fénix.
     *
     * @param  \App\Models\Article $origen
     * @param  float               $monto  Cantidad con la que nace el primer depósito.
     * @return void
     */
    protected function abrir_primer_deposito($origen, $monto)
    {
        // Concepto real del carril que reparte el stock global en depósitos.
        $concepto = ConceptoStockMovement::firstOrCreate(['name' => 'Creacion de deposito']);

        $movimiento = StockMovement::create([
            'article_id'                  => $origen->id,
            'amount'                      => $monto,
            'to_address_id'               => $this->sucursal_fenix->id,
            'user_id'                     => $this->fenix->id,
            'concepto_stock_movement_id'  => $concepto->id,
        ]);

        SetArticleStock::set_article_stock($movimiento, Article::find($origen->id), false, $this->fenix->id);
    }

    /**
     * Origen de Fénix con stock global y SIN ningún depósito.
     *
     * @param  float $stock
     * @return \App\Models\Article
     */
    protected function origen_global($stock)
    {
        $origen = $this->crear_fuente();
        DB::table('articles')->where('id', $origen->id)->update(['stock' => $stock]);
        DB::table('address_article')->where('article_id', $origen->id)->delete();

        return Article::find($origen->id);
    }

    /**
     * Global 10, depósito creado con 0: el origen pasa a 0 (agotado) y la copia (disponible, NULL) tiene
     * que quedar agotada.
     *
     * @test
     */
    public function test_primer_deposito_con_cero_agota_la_copia()
    {
        $origen = $this->origen_global(10);
        $copia = $this->crear_copia($origen);
        DB::table('articles')->where('id', $copia->id)->update(['stock' => null]);

        $this->abrir_primer_deposito($origen, 0);

        $this->assertSame(0.0, $this->stock_de($origen->id));
        $this->assertSame(0.0, $this->stock_de($copia->id), 'El origen quedó agotado: la copia tiene que quedar agotada.');
    }

    /**
     * Inverso: global 0 con la copia agotada y el primer depósito nace con 5: la copia vuelve a disponible.
     *
     * @test
     */
    public function test_primer_deposito_con_stock_repone_la_copia()
    {
        $origen = $this->origen_global(0);
        $copia = $this->crear_copia($origen);
        DB::table('articles')->where('id', $copia->id)->update(['stock' => 0]);

        $this->abrir_primer_deposito($origen, 5);

        $this->assertSame(5.0, $this->stock_de($origen->id));
        $this->assertNull($this->stock_de($copia->id), 'El origen tiene stock: la copia vuelve a disponible (NULL).');
    }
}
