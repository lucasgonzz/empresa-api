<?php

namespace Tests\Feature\VinculacionDeInventario;

use App\Models\Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ticket #222 (Galván Mayorista, misión soporte-t222-m61): CA1, CA2, CA3, CA5 y CA10.
 *
 * Cuando el proveedor (Fénix) repone o agota un artículo por el motor de stock, la copia vinculada del
 * cliente (Galván) sin inventario propio tiene que pasar a "disponible sin cantidad" (stock NULL) o a
 * "agotada" (stock 0). Hoy no pasa nada: la propagación quedó comentada en `CheckGlobalStock` y el
 * controlador viejo que la llamaba se borró. Los tests reponen por el carril REAL de un movimiento
 * (`POST api/stock-movement` → `StockMovementController::store` → `crear()` → `SetArticleStock`).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types,
 * promoción de constructor, propiedades de sólo lectura, enum ni atributos.
 *
 * @group vinculacion-disponibilidad
 */
class Disponibilidad_por_movimiento_de_stock_Test extends DisponibilidadDeCopiasTestCase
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
     * CA1 — el caso original del ticket. Origen agotado, copia en 0 sin historial, se repone el origen
     * por depósito: la copia pasa a NULL y conserva todo lo demás.
     *
     * @test
     */
    public function test_reponer_el_origen_por_deposito_deja_la_copia_disponible_sin_tocar_nada_mas()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);
        $antes = $this->foto_de_copia($copia->id);

        $this->reponer($origen, 10)->assertStatus(201);

        // Carril confirmado: un movimiento del origen, "Ingreso manual", con destino al depósito de Fénix.
        $movimientos = DB::table('stock_movements')->where('article_id', $origen->id)->get();
        $this->assertCount(1, $movimientos, 'El carril usado es un stock_movement del origen (endpoint del motor).');
        $this->assertEquals($this->sucursal_fenix->id, $movimientos[0]->to_address_id, 'El movimiento repone al depósito de Fénix.');
        $this->assertEquals('Ingreso manual', DB::table('concepto_stock_movements')->where('id', $movimientos[0]->concepto_stock_movement_id)->value('name'));
        $this->assertEquals(10.0, $this->deposito_de($origen->id, $this->sucursal_fenix->id), 'El depósito del origen quedó en 10.');
        $this->assertEquals(10.0, $this->stock_de($origen->id), 'El origen quedó en 10.');

        // El bug: hoy la copia sigue en 0.
        $this->assertNull($this->stock_de($copia->id), 'La copia sin inventario propio pasa a disponible (stock NULL).');
        $this->assertTrue($this->visible_en_tienda($copia->id), 'La copia vuelve a ser visible en la tienda.');

        // Todo lo demás de la copia queda como estaba.
        $this->assertEquals($antes, $this->foto_de_copia($copia->id), 'Depósito, movimientos, publicación, imagen y fechas no se tocan.');
        $this->assertEquals(0.0, $this->deposito_de($copia->id, $this->sucursal_galvan->id), 'La fila de depósito de la copia sigue en 0.');
    }

    /**
     * CA2 — positivo → 0: la copia disponible vuelve a agotada cuando el origen se agota.
     *
     * @test
     */
    public function test_agotar_el_origen_deja_la_copia_agotada()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);
        $antes = $this->foto_de_copia($copia->id);

        $this->reponer($origen, 10)->assertStatus(201);
        $this->assertNull($this->stock_de($copia->id), 'Con el origen repuesto la copia está disponible.');

        $this->sacar($origen, 10)->assertStatus(201);

        $this->assertEquals(0.0, $this->stock_de($origen->id), 'El origen quedó agotado.');
        $this->assertEquals(0.0, $this->stock_de($copia->id), 'La copia vuelve a agotada (stock 0).');
        $this->assertFalse($this->visible_en_tienda($copia->id), 'La copia agotada no se muestra en la tienda.');
        $this->assertEquals($antes, $this->foto_de_copia($copia->id), 'El resto de la copia no se toca.');
        $this->assertEquals(0, $this->movimientos_de($copia->id), 'La copia sigue sin movimientos propios.');
    }

    /**
     * CA3 — nunca se vuelcan las cantidades del proveedor: reponer 37 deja NULL, no 37.
     *
     * @test
     */
    public function test_nunca_copia_la_cantidad_del_proveedor()
    {
        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);

        $this->reponer($origen, 37)->assertStatus(201);

        $this->assertEquals(37.0, $this->stock_de($origen->id), 'El origen tiene 37.');
        $this->assertNull($this->stock_de($copia->id), 'La copia queda sin cantidad (NULL), nunca 37.');
        $this->assertEquals(0, $this->movimientos_de($copia->id), 'No se generan movimientos en la copia.');
        $this->assertEquals(0.0, $this->deposito_de($copia->id, $this->sucursal_galvan->id), 'El depósito de la copia sigue en 0.');
    }

    /**
     * CA5a — negocio sin vínculo: un artículo de otro usuario que apunta al origen por
     * `provider_article_id` pero sin vinculación de inventario no se toca.
     *
     * @test
     */
    public function test_negocio_sin_vinculo_no_toca_articulos_ajenos()
    {
        $dueno_x = $this->crear_dueno();
        $dueno_y = $this->crear_dueno();
        $this->actingAs(\App\Models\User::find($dueno_x->id), 'web');

        $direccion_x = \App\Models\Address::create(['street' => 'zz Deposito X', 'user_id' => $dueno_x->id, 'default_address' => 1]);
        $articulo = $this->crear_articulo($dueno_x, ['name' => 'zz Articulo sin vinculos']);
        DB::table('articles')->where('id', $articulo->id)->update(['stock' => 0]);
        DB::table('address_article')->insert(['article_id' => $articulo->id, 'address_id' => $direccion_x->id, 'amount' => 0]);

        $ajeno = $this->copia_manual($articulo, $dueno_y, 0);

        $this->postJson('api/stock-movement', [
            'model_id'                     => $articulo->id,
            'amount'                       => 10,
            'to_address_id'                => $direccion_x->id,
            'concepto_stock_movement_name' => 'Ingreso manual',
        ])->assertStatus(201);

        $this->assertEquals(10.0, $this->stock_de($articulo->id), 'El artículo del negocio sin vínculo se repone normal.');
        $this->assertEquals(0.0, $this->stock_de($ajeno->id), 'El artículo de otro usuario no vinculado sigue en 0.');
    }

    /**
     * CA5b — una vinculación a un cliente en la papelera o sin cuenta (`comercio_city_user_id` NULL) no
     * rompe el movimiento (201) y no toca nada de esos clientes.
     *
     * @test
     */
    public function test_vinculacion_con_cliente_en_papelera_no_rompe()
    {
        $origen = $this->origen_en_cero_con_deposito();

        // Cliente en la papelera, con una copia a su nombre.
        $cuenta_borrada = $this->crear_dueno();
        $cliente_borrado = Client::create([
            'user_id'               => $this->fenix->id,
            'name'                  => 'zz Cliente en papelera',
            'comercio_city_user_id' => $cuenta_borrada->id,
        ]);
        $this->crear_vinculacion($cliente_borrado, true);
        $cliente_borrado->delete();
        $copia_del_borrado = $this->copia_manual($origen, $cuenta_borrada, 0);

        // Cliente sin cuenta (no es usuario de ComercioCity).
        $cliente_sin_cuenta = Client::create([
            'user_id'               => $this->fenix->id,
            'name'                  => 'zz Cliente sin cuenta',
            'comercio_city_user_id' => null,
        ]);
        $this->crear_vinculacion($cliente_sin_cuenta, true);

        $this->reponer($origen, 10)->assertStatus(201);

        $this->assertEquals(10.0, $this->stock_de($origen->id), 'El movimiento del proveedor se guarda.');
        $this->assertEquals(0.0, $this->stock_de($copia_del_borrado->id), 'La copia de un cliente en la papelera no se toca.');
    }

    /**
     * CA10 — si la propagación falla, el movimiento del proveedor igual se guarda (201, nunca 500) y
     * queda un aviso con el texto exacto del plan.
     *
     * @test
     */
    public function test_si_la_propagacion_falla_el_movimiento_igual_se_guarda_y_queda_el_aviso()
    {
        $this->exigir_helper();

        $origen = $this->origen_en_cero_con_deposito();
        $copia = $this->copia_afectada($origen);

        // Helper sustituido en el contenedor por uno que siempre falla.
        $clase = self::HELPER_DISPONIBILIDAD;
        $this->app->instance($clase, new class extends \App\Http\Controllers\Helpers\InventoryLinkageAvailabilityHelper {
            /**
             * Falla siempre, como una caída de la base en medio de la propagación.
             *
             * @param  \App\Models\Article $article
             * @return int
             */
            public function propagate_from_origin($article)
            {
                throw new \RuntimeException('falla simulada');
            }
        });

        Log::spy();

        $this->reponer($origen, 10)->assertStatus(201);

        $this->assertEquals(10.0, $this->stock_de($origen->id), 'El origen se repuso igual.');
        $this->assertEquals(1, $this->movimientos_de($origen->id), 'El movimiento del proveedor quedó guardado.');

        $texto = 'No se pudo actualizar la disponibilidad de las copias vinculadas del artículo ' . $origen->id
            . ': falla simulada. El movimiento de stock quedó guardado; el reconciliador horario (check_inventory_linkages) lo vuelve a intentar.';

        Log::shouldHaveReceived('warning')->withArgs(function ($mensaje) use ($texto) {
            return $mensaje === $texto;
        })->once();
    }
}
