<?php

namespace Tests\Feature\Puntos;

use Database\Seeders\testing\TestingFerreteriaSeeder;
use Tests\Concerns\EscenariosDePlata;

/**
 * Misión venta-cobrada-cambiar-cliente, CA9 — los PUNTOS acompañan al cliente de la venta.
 *
 * Una venta de mostrador cobrada en caja genera un lote de puntos «ganados» a nombre de su cliente
 * (`movimiento_puntos.client_id`, escrito por `PuntosAcumulacionHelper::sincronizar_titular()`). Cuando
 * `PUT api/sale/{sale_id}/client` le cambia o le agrega el cliente a esa venta, el lote tiene que pasar
 * al cliente nuevo: si se quedara con el viejo, el cliente que ahora figura en la venta no recibiría lo
 * que compró y el anterior conservaría puntos de una compra que ya no es suya.
 *
 *  - A → B: el lote pasa de A a B (el saldo de A baja lo que ganó y el de B sube lo mismo) y no se
 *    duplica; repetir la llamada con B es un 422 `mismo_cliente` que no toca el libro de puntos;
 *  - sin cliente → B: B gana el lote que corresponde y nadie más aparece en el libro de esa venta.
 *
 * Los números se leen del LIBRO (`movimiento_puntos`) después de pegarle a la ruta real, y se comparan
 * por diferencia contra el estado de antes (el cliente del fixture puede traer puntos de otros tests).
 *
 * @group puntos
 */
class Cambio_de_cliente_de_venta_cobrada_Test extends PuntosTestCase
{
    use EscenariosDePlata;

    /** Total con IVA de la venta de la escena: neto al 21% $100.000 → 100 puntos con el programa por defecto. */
    const TOTAL_VENTA = 121000;

    /**
     * Libera lo que el trait EscenariosDePlata creó antes del rollback de DatabaseTransactions.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->limpiar_escenarios();

        parent::tearDown();
    }

    /**
     * Una venta de mostrador cobrada en la Caja Efectivo, por el endpoint real, con el artículo
     * centinela como renglón (la base de los puntos es el neto del renglón).
     *
     * @param  int|null  $client_id
     * @return \App\Models\Sale
     */
    protected function venta_de_mostrador_cobrada($client_id)
    {
        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            self::TOTAL_VENTA,
            [
                'client_id' => $client_id,
                'moneda_id' => 1,
                'caja_id'   => $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO)->id,
                'items'     => [[
                    'is_article'   => true,
                    'id'           => $this->articulo_de_puntos()->id,
                    'price_vender' => self::TOTAL_VENTA,
                    'amount'       => 1,
                ]],
            ]
        );

        $this->assertGreaterThan(0, (int) $venta->caja_id, 'La venta de la escena tiene que haber movido una caja.');

        return $venta;
    }

    /**
     * Pega contra la ruta nueva.
     *
     * @param  int  $sale_id
     * @param  int  $client_id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function cambiar_cliente($sale_id, $client_id)
    {
        return $this->putJson('api/sale/' . $sale_id . '/client', ['client_id' => $client_id]);
    }

    /**
     * 🔴 CA9.a: el lote ganado pasa de A a B sin duplicarse, y repetir con B se rechaza sin tocar el libro.
     *
     * @group puntos
     * @test
     */
    public function los_puntos_ganados_pasan_al_cliente_nuevo_sin_duplicarse()
    {
        $this->dar_extencion();
        $this->crear_programa();

        $cliente_a = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);
        $cliente_b = $this->cliente(TestingFerreteriaSeeder::CLIENTE_EXENTO);

        $saldo_a_inicial = $this->saldo_de_puntos($cliente_a);
        $saldo_b_inicial = $this->saldo_de_puntos($cliente_b);

        $venta = $this->venta_de_mostrador_cobrada($cliente_a->id);

        // Precondición: la venta de A generó su lote.
        $ganados = $this->movimientos_de_la_venta($venta, 'ganados');

        $this->assertCount(1, $ganados, 'Precondición: la venta de mostrador de A tiene que haber generado un lote.');

        $puntos = (float) $ganados->first()->puntos;

        $this->assertGreaterThan(0, $puntos, 'Precondición: el lote tiene puntos.');
        $this->assertSame($cliente_a->id, (int) $ganados->first()->client_id);
        $this->assertEqualsWithDelta($saldo_a_inicial + $puntos, $this->saldo_de_puntos($cliente_a), self::DELTA);

        // El cambio A → B.
        $this->cambiar_cliente($venta->id, $cliente_b->id)->assertStatus(200);

        $movimientos = $this->movimientos_de_la_venta($venta);

        $this->assertCount(1, $movimientos, 'El lote se muda de cliente: no nace uno nuevo ni queda el viejo.');
        $this->assertSame('ganados', $movimientos->first()->tipo);
        $this->assertSame($cliente_b->id, (int) $movimientos->first()->client_id, 'El lote tiene que quedar a nombre de B.');
        $this->assertEqualsWithDelta($puntos, (float) $movimientos->first()->puntos, self::DELTA);

        $this->assertEqualsWithDelta($saldo_a_inicial, $this->saldo_de_puntos($cliente_a), self::DELTA, 'A pierde lo que había ganado por esa venta.');
        $this->assertEqualsWithDelta($saldo_b_inicial + $puntos, $this->saldo_de_puntos($cliente_b), self::DELTA, 'B gana lo que la venta otorga.');

        // Repetir con B: no hay nada que cambiar, y el libro no se mueve.
        $repetida = $this->cambiar_cliente($venta->id, $cliente_b->id);

        $repetida->assertStatus(422);
        $repetida->assertJsonPath('motivo', 'mismo_cliente');

        $this->assertCount(1, $this->movimientos_de_la_venta($venta), 'Repetir la llamada no duplica el lote.');
        $this->assertEqualsWithDelta($saldo_b_inicial + $puntos, $this->saldo_de_puntos($cliente_b), self::DELTA);
    }

    /**
     * 🔴 CA9.b: agregarle un cliente a una venta cobrada que no tenía le da a ese cliente los puntos que
     * corresponden (antes no ganaba nadie: sin cliente no hay a quién acreditarle) y no aparece nadie más.
     *
     * @group puntos
     * @test
     */
    public function agregar_cliente_le_da_los_puntos()
    {
        $this->dar_extencion();
        $this->crear_programa();

        $cliente_b = $this->cliente(TestingFerreteriaSeeder::CLIENTE_EXENTO);

        $saldo_b_inicial = $this->saldo_de_puntos($cliente_b);

        $venta = $this->venta_de_mostrador_cobrada(null);

        $this->assertCount(0, $this->movimientos_de_la_venta($venta), 'Precondición: una venta sin cliente no genera puntos.');

        $this->cambiar_cliente($venta->id, $cliente_b->id)->assertStatus(200);

        $ganados = $this->movimientos_de_la_venta($venta, 'ganados');

        $this->assertCount(1, $ganados, 'El cliente agregado tiene que ganar el lote de la venta.');
        $this->assertSame($cliente_b->id, (int) $ganados->first()->client_id);
        $this->assertGreaterThan(0, (float) $ganados->first()->puntos);
        $this->assertCount(1, $this->movimientos_de_la_venta($venta), 'No aparece ningún otro movimiento para esa venta.');
        $this->assertEqualsWithDelta(
            $saldo_b_inicial + (float) $ganados->first()->puntos,
            $this->saldo_de_puntos($cliente_b),
            self::DELTA
        );
    }
}
