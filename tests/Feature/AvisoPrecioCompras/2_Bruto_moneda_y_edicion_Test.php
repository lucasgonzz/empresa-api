<?php

namespace Tests\Feature\AvisoPrecioCompras;

use App\Http\Controllers\Helpers\article\ArticlePricesHelper;

/**
 * Aviso de precio en compras - costos con IVA, monotributo, dolares y edicion de una compra guardada.
 *
 * Cubre CA4 (costos con IVA, RRII y Monotributo), CA5 (dolares y sin cotizacion) y CA6 (edicion de una
 * compra ya guardada: el costo actual a comparar es el que el articulo tenia ANTES de esa compra).
 *
 * 🔴 Rojo esperado ANTES de construir: la ruta no existe (405 en vez de 200).
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Bruto_moneda_y_edicion_Test extends AvisoPrecioComprasTestCase
{
    /**
     * CA4 (RRII): con "precios incluyen IVA" el 1.815 cargado es bruto; el aviso compara el neto que
     * grabaria `update_cost` (1.815 / 1,21 = 1.500).
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_precios_con_iva_ri()
    {
        $azucar = $this->azucar();

        $fila = $this->aviso_de($azucar, 1815, ['precios_incluyen_iva' => 1]);

        $this->assertEqualsWithDelta(1500.00, (float) $fila['costo_nuevo'], 0.01, 'El costo nuevo es el neto: 1815 / 1,21.');
        $this->assertEqualsWithDelta(11.11, (float) $fila['variacion_porcentaje'], 0.001);
        $this->assertTrue($fila['supera_umbral']);

        /* Sin la tilde, el mismo numero se toma tal cual. */
        $sin_tilde = $this->aviso_de($azucar, 1815, ['precios_incluyen_iva' => 0]);

        $this->assertEqualsWithDelta(1815.00, (float) $sin_tilde['costo_nuevo'], 0.01);
        $this->assertEqualsWithDelta(34.44, (float) $sin_tilde['variacion_porcentaje'], 0.001);
    }

    /**
     * CA4 (Monotributo): se compara el neto que grabaria `update_cost`, que sale de la misma resolucion
     * que usa la compra (`el_costo_cargado_es_bruto` + `back_out_iva`): el test calcula el esperado con
     * ellas, para no repetir la regla.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_monotributo()
    {
        $azucar = $this->azucar();

        $this->set_condicion_iva('MT');

        /* Cuenta MT legacy (no usa la condicion fiscal en el costeo): el MT carga bruto y se descompone. */
        $this->owner->usar_condicion_fiscal_en_costeo = 0;
        $this->owner->save();

        $usuario = $this->owner->fresh();

        $this->assertTrue(
            ArticlePricesHelper::el_costo_cargado_es_bruto($usuario, 0),
            'Premisa: en una cuenta MT legacy el costo cargado es bruto.'
        );

        $esperado = round(ArticlePricesHelper::back_out_iva($azucar, 1500), 2);

        $fila = $this->aviso_de($azucar, 1500, ['precios_incluyen_iva' => 0]);

        $this->assertEqualsWithDelta($esperado, (float) $fila['costo_nuevo'], 0.01, 'MT legacy: el costo nuevo es el neto que grabaria update_cost.');
        $this->assertEqualsWithDelta(
            round(($esperado - 1350) / 1350 * 100, 2),
            (float) $fila['variacion_porcentaje'],
            0.011
        );

        /* Cuenta MT que usa la condicion fiscal en el costeo: el costo cargado es el que paga, no se descompone. */
        $this->owner->usar_condicion_fiscal_en_costeo = 1;
        $this->owner->save();

        $this->assertFalse(
            ArticlePricesHelper::el_costo_cargado_es_bruto($this->owner->fresh(), 1),
            'Premisa: con la condicion fiscal en el costeo el MT no descompone nunca.'
        );

        $fila = $this->aviso_de($azucar, 1500, ['precios_incluyen_iva' => 1]);

        $this->assertEqualsWithDelta(1500.00, (float) $fila['costo_nuevo'], 0.01, 'MT con costeo fiscal: el costo se toma tal cual.');
        $this->assertEqualsWithDelta(11.11, (float) $fila['variacion_porcentaje'], 0.001);
    }

    /**
     * CA5: la comparacion es en pesos. Articulo en dolares, renglon en dolares o compra en dolares; y
     * sin cotizacion no hay variacion.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_dolares_y_sin_cotizacion()
    {
        /* Articulo cargado en dolares (10 USD = 10.000 pesos con dollar 1000), renglon en pesos. */
        $en_dolares = $this->crear_articulo('Insumo en dolares aviso', 10, ['cost_in_dollars' => 1]);

        $fila = $this->aviso_de($en_dolares, 11500);

        $this->assertEqualsWithDelta(15.00, (float) $fila['variacion_porcentaje'], 0.001, '11.500 pesos contra 10 USD a 1000 = +15 %.');
        $this->assertNull($fila['motivo_sin_variacion']);

        /* Articulo en pesos, renglon en dolares (11 USD = 11.000 pesos contra 10.000). */
        $en_pesos = $this->crear_articulo('Insumo en pesos aviso', 10000);

        $fila = $this->aviso_de($en_pesos, 11, [], 1);

        $this->assertEqualsWithDelta(10.00, (float) $fila['variacion_porcentaje'], 0.001, 'Renglon en dolares: 11 USD a 1000 contra 10.000.');

        /* Compra en dolares (moneda 2): todos los renglones vienen en dolares. */
        $fila = $this->aviso_de($en_pesos, 11, ['moneda_id' => 2]);

        $this->assertEqualsWithDelta(10.00, (float) $fila['variacion_porcentaje'], 0.001, 'Compra en dolares: 11 USD a 1000 contra 10.000.');

        /* Sin cotizacion del dolar no se puede comparar. */
        $this->owner->dollar = 0;
        $this->owner->save();

        $fila = $this->aviso_de($en_dolares, 11500);

        $this->assertNull($fila['variacion_porcentaje'], 'Con dolar 0 no hay variacion.');
        $this->assertSame('sin_cotizacion', $fila['motivo_sin_variacion']);
        $this->assertFalse($fila['supera_umbral']);

        /* En pesos contra pesos no hace falta la cotizacion: sigue comparando. */
        $solo_pesos = $this->crear_articulo('Insumo solo pesos aviso', 1000);

        $fila = $this->aviso_de($solo_pesos, 1100);

        $this->assertEqualsWithDelta(10.00, (float) $fila['variacion_porcentaje'], 0.001);
    }

    /**
     * CA6: una compra guardada que llevo el azucar de 1.350 a 1.500. Al reabrirla, el costo actual a
     * comparar es el de ANTES de esa compra (si no todo daria 0 %), y el ultimo costo del proveedor
     * excluye a esta misma compra.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_edicion_compara_contra_el_costo_previo()
    {
        $azucar = $this->azucar();

        $compra_id = $this->comprar([$this->item('Azucar aviso', 1500, 10, ['update_provider' => 0])], ['update_prices' => 1]);

        $this->assertEqualsWithDelta(1500, (float) $azucar->fresh()->cost, 0.01, 'Premisa: la compra llevo el costo del azucar a 1.500.');

        $respuesta = $this->pedir_avisos([$this->renglon($azucar, 1500)], ['provider_order_id' => $compra_id]);

        $respuesta->assertStatus(200);

        $this->assertTrue((bool) $respuesta->json('update_prices'), 'La cabecera toma el "actualizar precios" de la compra.');

        $fila = $this->fila($respuesta, $azucar->id);

        $this->assertNotNull($fila);

        $this->assertEqualsWithDelta(1350, (float) $fila['costo_actual'], 0.01, 'El costo actual es el previo a esta compra, no 1.500.');
        $this->assertEqualsWithDelta(11.11, (float) $fila['variacion_porcentaje'], 0.001, 'No da 0 al reabrir la compra.');
        $this->assertEqualsWithDelta(1300, (float) $fila['ultimo_costo_proveedor'], 0.01, 'El ultimo costo del proveedor excluye a esta compra (1.500).');
        $this->assertStringStartsWith('2026-11-20', (string) $fila['ultima_compra_fecha']);

        /* Una compra guardada SIN actualizar precios no cambio el costo: se compara contra el costo vigente. */
        $harina = $this->crear_articulo('Harina edicion aviso', 1000);

        $compra_sin_precios = $this->comprar(
            [$this->item('Harina edicion aviso', 1100, 5, ['update_provider' => 0])],
            ['update_prices' => 0]
        );

        $this->assertEqualsWithDelta(1000, (float) $harina->fresh()->cost, 0.01, 'Premisa: sin actualizar precios el costo no se movio.');

        $fila = $this->aviso_de($harina, 1100, ['provider_order_id' => $compra_sin_precios]);

        $this->assertEqualsWithDelta(1000, (float) $fila['costo_actual'], 0.01);
        $this->assertEqualsWithDelta(10.00, (float) $fila['variacion_porcentaje'], 0.001);
    }
}
