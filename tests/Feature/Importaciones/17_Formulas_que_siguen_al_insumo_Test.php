<?php

namespace Tests\Feature\Importaciones;

use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Models\ExtencionEmpresa;
use App\Models\Provider;
use Illuminate\Support\Facades\DB;
use Tests\Feature\FormulasProduccion\ProduccionDesdePedidosTestCase;

/**
 * Importaciones (d3) con Produccion desde pedidos (a2b) - al liquidar un despacho, el costo nuevo del insumo importado
 * recalcula los productos cuya formula sigue al costo del insumo (`cost_follows_formula`, extension
 * `formulas_produccion`); sin esa extension no cambia nada.
 *
 * Escenario de a2b: Balde con Azucar (800 g por tanda, rinde 2, fijos 10 %): con Azucar a 1.500 el Balde cuesta
 * 2.659,25. El despacho importa 10 kg de Azucar a 2 u$s (TC 1.000): el costo del Azucar pasa a 2.000 y el Balde a
 * 2.659,25 + 500 x 0,8 x 1,1 / 2 = 2.879,25.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Formulas_que_siguen_al_insumo_Test extends ProduccionDesdePedidosTestCase
{
    /** Este archivo no usa pedidos: no hace falta la extension de remitos. */
    protected $con_remitos = false;

    /**
     * Da la extension `importaciones` al dueño.
     *
     * @return void
     */
    protected function dar_importaciones()
    {
        $extension = ExtencionEmpresa::where('slug', 'importaciones')->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => 'importaciones', 'name' => 'Importaciones']);
        }

        $this->usuario()->extencions()->syncWithoutDetaching([$extension->id]);

        if (auth()->user()) {
            auth()->user()->load('extencions');
        }

        \App\Http\Controllers\Helpers\import_dispatches\ImportDispatchGate::forget();
    }

    /**
     * Despacho de 10 kg de Azucar a 2 u$s (TC 1.000), liquidado.
     *
     * @param array $e  Escenario de `escenario_base`.
     * @return void
     */
    protected function importar_y_liquidar_azucar($e)
    {
        $proveedor = Provider::create(['name' => 'Proveedor del exterior', 'user_id' => $this->usuario()->id, 'status' => 'active']);

        CreditAccountHelper::crear_credit_accounts('provider', $proveedor->id, $this->usuario()->id);

        $alta = $this->postJson('api/import-dispatches', [
            'number'            => 'FORM-0001',
            'dispatch_date'     => '2027-01-02',
            'provider_id'       => $proveedor->id,
            'moneda_id'         => 2,
            'exchange_rate'     => 1000,
            'allocation_method' => 'value',
            'address_id'        => $e['a']->id,
            'items'             => [[
                'article_id' => $e['azucar']->id, 'amount' => 10, 'fob_unit' => 2, 'unit_weight' => null,
                'lot_code' => null, 'lot_expiration_date' => null, 'update_cost' => 1,
            ]],
            'costs'             => [],
        ]);

        $alta->assertStatus(201);

        $this->postJson('api/import-dispatches/'.$alta->json('model.id').'/settle', ['settled_at' => '2027-01-03'])->assertStatus(200);
    }

    /**
     * Con `formulas_produccion`: liquidar el despacho deja el Azucar en 2.000 y recalcula el Balde con el costo puesto.
     *
     * @group importaciones
     * @test
     */
    public function test_liquidar_recalcula_el_producto_cuya_formula_sigue_al_insumo()
    {
        $this->assert_hay_tablas();

        $e = $this->escenario_base();

        $this->dar_importaciones();

        $this->guardar_formula_con_costo_automatico($e);

        $antes = $this->costo_de($e['producto']);

        $this->assertEqualsWithDelta(2659.25, $antes, 0.005, 'Precondicion: el Balde cuesta 2.659,25 con el Azucar a 1.500.');

        $this->importar_y_liquidar_azucar($e);

        $this->assertEqualsWithDelta(2000, $this->costo_de($e['azucar']), 0.005, 'El Azucar toma el FOB en pesos.');
        $this->assertEqualsWithDelta(2879.25, $this->costo_de($e['producto']), 0.005, 'El Balde se recalcula con el costo puesto del insumo.');
    }

    /**
     * Sin `formulas_produccion`: el insumo cambia de costo y el producto no se toca.
     *
     * @group importaciones
     * @test
     */
    public function test_sin_formulas_produccion_el_producto_no_cambia()
    {
        $this->assert_hay_tablas();

        $e = $this->escenario_base();

        $this->dar_importaciones();

        $this->guardar_formula_con_costo_automatico($e);

        $antes = $this->costo_de($e['producto']);

        $this->quitar_extencion_formulas();

        $this->importar_y_liquidar_azucar($e);

        $this->assertEqualsWithDelta(2000, $this->costo_de($e['azucar']), 0.005, 'El Azucar igual toma el costo del despacho.');
        $this->assertEqualsWithDelta($antes, $this->costo_de($e['producto']), 0.005, 'Sin la extension el producto no se recalcula.');
    }

    /**
     * Precondicion de esquema: las tablas de importaciones existen (el test falla en rojo si falta la funcionalidad).
     *
     * @return void
     */
    protected function assert_hay_tablas()
    {
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('import_dispatches'), 'Falta la tabla import_dispatches.');
    }
}
