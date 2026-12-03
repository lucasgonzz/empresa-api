<?php

namespace Tests\Feature\CentrosDeCosto;

use Illuminate\Support\Facades\DB;

/**
 * Centros de costo (d1) - imputacion de una compra a uno o varios centros (CA6).
 *
 * Base imputable de la compra = su `total` (lo que muestra la pantalla como Total). La compra calcula su
 * total DESPUES de guardar, por eso la validacion de importes contra el total se hace tarde y, si falla,
 * la compra entera se revierte (compra, stock y cuenta corriente del proveedor).
 *
 * Escenario: un articulo al 21% de IVA, neto 10.000 en modo de facturacion automatico: IVA 2.100 y total 12.100.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Imputacion_de_compra_Test extends CentrosDeCostoTestCase
{
    /**
     * CA6: compra de total 12.100 con HEL 50 / POL 50 da 201, dos filas de distribucion y la bandera en 1;
     * el GET devuelve 6.050 por centro.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_porcentaje()
    {
        list($hel, $pol) = $this->escenario_base();

        $proveedor = $this->crear_proveedor_cc('zz Proveedor de centros');
        $articulo = $this->articulo_al_21();

        $compra = $this->compra_con_centros($proveedor, $articulo, [$this->imputacion($hel, 50), $this->imputacion($pol, 50)]);

        $filas = $this->filas_de_imputacion('provider_order', $compra->id);

        $this->assertCount(2, $filas);
        $this->assertEqualsWithDelta(50, (float) $filas[0]->percentage, 0.0001);
        $this->assertEqualsWithDelta(50, (float) $filas[1]->percentage, 0.0001);
        $this->assertEquals(1, (int) DB::table('provider_orders')->where('id', $compra->id)->value('cost_center_allocated'), 'La bandera de la compra queda en 1.');

        $modelos = $this->getJson('api/cost-center-allocations/provider_order/'.$compra->id)->assertStatus(200)->json('models');

        $this->assertCount(2, $modelos);
        $this->assertEqualsWithDelta(6050, (float) $modelos[0]['imputed_amount'], self::DELTA);
        $this->assertEqualsWithDelta(6050, (float) $modelos[1]['imputed_amount'], self::DELTA);
    }

    /**
     * CA6: importes 8.000 + 4.000 no suman el total (12.100): 422 con el mensaje exacto y NO queda compra,
     * ni stock movido, ni movimiento en la cuenta corriente del proveedor. Importes 8.000 + 4.100 dan 201.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_importe_que_no_suma_revierte_la_compra()
    {
        list($hel, $pol) = $this->escenario_base();

        $proveedor = $this->crear_proveedor_cc('zz Proveedor que revierte');
        $articulo = $this->articulo_al_21();

        /* La compra mueve stock (para que el rollback sea medible) y genera cuenta corriente. */
        $payload = $this->payload_de_compra($proveedor, $articulo, 10000, [$this->imputacion($hel, null, 8000), $this->imputacion($pol, null, 4000)]);
        $payload['update_stock'] = 1;

        $stock_antes = $this->stock($articulo);
        $antes = $this->foto_de_documentos();

        $this->avanzar_reloj();

        $respuesta = $this->postJson('api/provider-order', $payload);

        $respuesta->assertStatus(422);
        $this->assertSame('La distribución suma $ 12.000,00 y el total de la compra es $ 12.100,00: tienen que coincidir.', $respuesta->json('message'));

        $this->assertEquals($antes, $this->foto_de_documentos(), 'El 422 no deja compra, ni distribucion, ni movimiento de cuenta corriente.');
        $this->assertEqualsWithDelta($stock_antes, $this->stock($articulo), self::DELTA, 'El stock del articulo queda igual.');

        /* Los importes que suman el total (8.000 + 4.100) entran. */
        $compra = $this->compra_con_centros($proveedor, $articulo, [$this->imputacion($hel, null, 8000), $this->imputacion($pol, null, 4100)]);

        $filas = $this->filas_de_imputacion('provider_order', $compra->id);

        $this->assertCount(2, $filas);
        $this->assertEqualsWithDelta(8000, (float) $filas[0]->amount, self::DELTA);
        $this->assertEqualsWithDelta(4100, (float) $filas[1]->amount, self::DELTA);
    }

    /**
     * CA6: `PUT api/provider-order/{id}` con la clave cambia la distribucion; sin la clave no la toca.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_edicion_sin_clave_no_toca()
    {
        list($hel, $pol) = $this->escenario_base();

        $proveedor = $this->crear_proveedor_cc('zz Proveedor de edicion');
        $articulo = $this->articulo_al_21();

        $compra = $this->compra_con_centros($proveedor, $articulo, [$this->imputacion($hel, 50), $this->imputacion($pol, 50)]);

        /* Sin la clave: queda 50/50. */
        $this->avanzar_reloj();

        $this->putJson('api/provider-order/'.$compra->id, $this->payload_de_compra($proveedor, $articulo, 10000))->assertStatus(200);

        $filas = $this->filas_de_imputacion('provider_order', $compra->id);

        $this->assertCount(2, $filas, 'El PUT sin la clave no toca la distribucion.');
        $this->assertEqualsWithDelta(50, (float) $filas[0]->percentage, 0.0001);
        $this->assertEquals(1, (int) DB::table('provider_orders')->where('id', $compra->id)->value('cost_center_allocated'));

        /* Con la clave: cambia a 70/30. */
        $this->avanzar_reloj();

        $this->putJson('api/provider-order/'.$compra->id, $this->payload_de_compra($proveedor, $articulo, 10000, [$this->imputacion($hel, 70), $this->imputacion($pol, 30)]))->assertStatus(200);

        $filas = $this->filas_de_imputacion('provider_order', $compra->id);

        $this->assertCount(2, $filas, 'Las filas viejas se reemplazan.');
        $this->assertEqualsWithDelta(70, (float) $filas[0]->percentage, 0.0001);
        $this->assertEqualsWithDelta(30, (float) $filas[1]->percentage, 0.0001);

        /* Una distribucion invalida en el PUT: 422 y la guardada queda como estaba. */
        $this->avanzar_reloj();

        $invalido = $this->putJson('api/provider-order/'.$compra->id, $this->payload_de_compra($proveedor, $articulo, 10000, [$this->imputacion($hel, 70), $this->imputacion($pol, 20)]));

        $invalido->assertStatus(422);
        $this->assertSame('La distribución suma 90%, tiene que sumar 100%.', $invalido->json('message'));
        $this->assertEqualsWithDelta(70, (float) $this->filas_de_imputacion('provider_order', $compra->id)[0]->percentage, 0.0001);
    }
}
