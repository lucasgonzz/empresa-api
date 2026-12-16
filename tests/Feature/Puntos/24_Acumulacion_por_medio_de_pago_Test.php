<?php

namespace Tests\Feature\Puntos;

use App\Http\Controllers\Helpers\puntos\PuntosConfigHelper;
use Database\Seeders\testing\TestingFerreteriaSeeder;

/**
 * Archivo 24 — CA2: la venta de CONTADO con UN solo medio y el filtro por medio de pago prendido.
 *
 * Configuración de todo el archivo (la de Masquito): tramo de $1.000, 1 punto por tramo en el
 * programa, Efectivo con tasa propia 2, Transferencia y Mercado Pago con la tasa del programa y
 * Debito sin elegir. La venta es de $2.420 con IVA 21%, o sea $2.000 de base:
 *
 *   | Medio                  | Cuenta                       | Puntos |
 *   |------------------------|------------------------------|--------|
 *   | Efectivo (tasa 2)      | floor(2000 / 1000) x 2       | 4      |
 *   | Transferencia (general)| floor(2000 / 1000) x 1       | 2      |
 *   | Debito (no elegido)    | -                            | 0      |
 *   | lista de medios vacía  | -                            | 0      |
 *
 * El filtro de listas de precio del MVP sigue mandando: el medio y la lista se aplican juntos.
 */
class Acumulacion_por_medio_de_pago_Test extends PuntosPorMedioDePagoTestCase
{
    /**
     * Efectivo tiene tasa propia 2: $2.000 de base = 4 puntos, con el monto base guardado en el lote.
     *
     * @group puntos
     * @test
     */
    public function test_efectivo_con_tasa_propia_suma_4_puntos()
    {
        $this->dar_extencion();
        $sistema = $this->programa_de_masquito();

        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);

        $venta = $this->vender_de_contado([[self::EFECTIVO, self::TOTAL_VENTA]]);

        $lote = $this->lote_de_la_venta($venta);

        $this->assertEqualsWithDelta(4, (float) $lote->puntos, self::DELTA, 'Efectivo con tasa propia 2 sobre $2.000 tiene que dar 4 puntos.');
        $this->assertEqualsWithDelta(self::BASE_VENTA, (float) $lote->monto_base, self::DELTA);
        $this->assertEquals($sistema->id, (int) $lote->sistema_de_puntos_id);
        $this->assertEqualsWithDelta(4, $this->saldo_de_puntos($cliente), self::DELTA);
    }

    /**
     * Transferencia no tiene tasa propia: usa la del programa (1 por tramo) = 2 puntos.
     *
     * @group puntos
     * @test
     */
    public function test_medio_con_tasa_general_suma_2_puntos()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);

        $venta = $this->vender_de_contado([[self::TRANSFERENCIA, self::TOTAL_VENTA]]);

        $lote = $this->lote_de_la_venta($venta);

        $this->assertEqualsWithDelta(2, (float) $lote->puntos, self::DELTA, 'Transferencia con la tasa del programa sobre $2.000 tiene que dar 2 puntos.');
        $this->assertEqualsWithDelta(self::BASE_VENTA, (float) $lote->monto_base, self::DELTA);
        $this->assertEqualsWithDelta(2, $this->saldo_de_puntos($cliente), self::DELTA);
    }

    /**
     * Debito no está entre los medios elegidos: la venta no suma y ni siquiera queda un lote.
     *
     * @group puntos
     * @test
     */
    public function test_medio_no_elegido_no_suma()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();

        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);

        $venta = $this->vender_de_contado([[self::DEBITO, self::TOTAL_VENTA]]);

        $this->assertCount(
            0,
            $this->movimientos_de_la_venta($venta),
            'Con el filtro prendido, un medio que no está entre los elegidos no puede dejar ni un movimiento.'
        );
        $this->assertEqualsWithDelta(0, $this->saldo_de_puntos($cliente), self::DELTA);
    }

    /**
     * Filtro prendido y ningún medio elegido: ninguna venta acumula, cualquiera sea el medio.
     *
     * @group puntos
     * @test
     */
    public function test_filtro_activo_con_lista_vacia_no_acumula()
    {
        $this->dar_extencion();
        $this->crear_programa_por_el_abm(1, []);

        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);

        $con_efectivo      = $this->vender_de_contado([[self::EFECTIVO, self::TOTAL_VENTA]]);
        $con_transferencia = $this->vender_de_contado([[self::TRANSFERENCIA, self::TOTAL_VENTA]]);

        $this->assertCount(0, $this->movimientos_de_la_venta($con_efectivo), 'Lista vacía + Efectivo: no suma.');
        $this->assertCount(0, $this->movimientos_de_la_venta($con_transferencia), 'Lista vacía + Transferencia: no suma.');
        $this->assertEqualsWithDelta(0, $this->saldo_de_puntos($cliente), self::DELTA);
    }

    /**
     * El filtro por lista de precio sigue mandando: un renglón vendido con una lista que el programa
     * no habilita no suma aunque el medio esté elegido. El renglón de la lista habilitada, con el
     * mismo medio, sí suma (es el control que prueba que el medio y la lista se aplican juntos).
     *
     * @group puntos
     * @test
     */
    public function test_el_filtro_por_lista_de_precio_sigue_mandando()
    {
        $this->dar_extencion();

        $sistema = $this->programa_de_masquito();

        $mayorista    = $this->lista_de_precio('Mayorista');
        $minorista    = $this->lista_de_precio('Minorista');
        $distribuidor = $this->lista_de_precio('Distribuidor');

        // El programa sólo habilita la lista Mayorista (el pivot de listas es el del MVP).
        $sistema->price_types()->sync([$mayorista->id]);

        PuntosConfigHelper::limpiar_memo();

        $cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);

        // Renglón con la lista Minorista (no habilitada), pagado con Efectivo (elegido).
        $fuera_de_la_lista = $this->vender_de_contado([[self::EFECTIVO, self::TOTAL_VENTA]], [
            'price_type_id' => $distribuidor->id,
            'items'         => [[
                'is_article'                  => true,
                'id'                          => $this->articulo_de_puntos()->id,
                'price_vender'                => self::TOTAL_VENTA,
                'amount'                      => 1,
                'price_type_personalizado_id' => $minorista->id,
            ]],
        ]);

        $this->assertCount(
            0,
            $this->movimientos_de_la_venta($fuera_de_la_lista),
            'El medio está elegido, pero la lista del renglón no está habilitada: no suma.'
        );

        // Control: el mismo renglón y el mismo medio con la lista habilitada suman 4.
        $en_la_lista = $this->vender_de_contado([[self::EFECTIVO, self::TOTAL_VENTA]], [
            'price_type_id' => $distribuidor->id,
            'items'         => [[
                'is_article'                  => true,
                'id'                          => $this->articulo_de_puntos()->id,
                'price_vender'                => self::TOTAL_VENTA,
                'amount'                      => 1,
                'price_type_personalizado_id' => $mayorista->id,
            ]],
        ]);

        $lote = $this->lote_de_la_venta($en_la_lista);

        $this->assertEqualsWithDelta(4, (float) $lote->puntos, self::DELTA, 'Lista habilitada + Efectivo (tasa 2) tiene que dar 4.');
        $this->assertEquals($mayorista->id, (int) $lote->price_type_id, 'El lote conserva con qué lista se otorgó.');
        $this->assertEqualsWithDelta(4, $this->saldo_de_puntos($cliente), self::DELTA);
    }
}
