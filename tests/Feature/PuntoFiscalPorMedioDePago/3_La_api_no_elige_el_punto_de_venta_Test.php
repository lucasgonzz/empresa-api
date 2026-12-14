<?php

namespace Tests\Feature\PuntoFiscalPorMedioDePago;

use Illuminate\Support\Facades\DB;

/**
 * Archivo 3 — CA4: la API nunca elige el punto de venta de una venta.
 *
 * La eleccion automatica vive en el SPA (Vender). `POST api/sale` sigue recibiendo el emisor
 * explicito: con la opcion PRENDIDA y el medio asignado a un punto del dueño, una venta que llega
 * con `afip_information_id = 0` se guarda SIN emisor y SIN comprobantes (`afip_tickets`); con un
 * emisor explicito se guarda ese. Con la opcion apagada, igual (apagada = hoy).
 *
 * Antes de implementar:
 *  - los tests que prenden la opcion o asignan el punto al medio fallan por columna inexistente;
 *  - `test_sin_configurar_igual_que_hoy` NO toca ninguna columna nueva y pasa hoy: es la linea
 *    base ("igual que hoy") que tiene que seguir en verde despues.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 * @group sales
 * @group punto_fiscal_por_medio_de_pago
 */
/*
 * Nota: la 2da venta de un test usa otro total (200) porque la guarda de 5 segundos de
 * `SaleController@store` descarta (200 vacio) una venta identica a la anterior.
 */
class La_api_no_elige_el_punto_de_venta_Test extends PuntoFiscalPorMedioDePagoTestCase
{
    /** Punto de venta del comercio asignado al medio Credito (se crea en setUp). */
    protected $punto_del_medio = null;

    /** Otro punto de venta del mismo comercio, para el emisor explicito (se crea en setUp). */
    protected $otro_punto = null;

    /**
     * Crea los dos puntos de venta del comercio antes de cada test.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->punto_del_medio = $this->crear_punto_de_venta($this->comercio()->id, 3);
        $this->otro_punto      = $this->crear_punto_de_venta($this->comercio()->id, 4);
    }

    /**
     * `sales.afip_information_id` de una venta, leido por query: null o 0 se normalizan a 0
     * (el SPA manda 0 para "no facturar"; "el mismo valor que hoy" es cualquiera de los dos).
     *
     * @param  int  $sale_id
     * @return int
     */
    protected function emisor_guardado($sale_id)
    {
        return (int) DB::table('sales')->where('id', $sale_id)->value('afip_information_id');
    }

    /**
     * CA4 — opcion PRENDIDA, medio Credito con punto asignado, venta de contado con ese medio y
     * `afip_information_id = 0`: se guarda sin emisor y sin comprobantes.
     *
     * @test
     */
    public function test_venta_sin_punto_no_se_factura_con_la_opcion_prendida()
    {
        $this->opcion(true);
        $this->asignar_punto_al_medio(self::METODO_CREDITO, $this->punto_del_medio->id);

        $venta = $this->crear_venta_por_endpoint($this->payload_de_venta(100, self::METODO_CREDITO, 0));

        $this->assertSame(0, $this->emisor_guardado($venta->id), 'La API no elige el emisor: queda vacio igual que hoy.');
        $this->assertSame(0, $this->cantidad_de_comprobantes($venta->id), 'La venta no genera ningun comprobante fiscal.');
    }

    /**
     * CA4 — opcion PRENDIDA y medio asignado, pero con un emisor explicito (otro punto del
     * dueño): se guarda ese otro punto, no el del medio.
     *
     * @test
     */
    public function test_venta_con_punto_explicito_respeta_el_enviado()
    {
        $this->opcion(true);
        $this->asignar_punto_al_medio(self::METODO_CREDITO, $this->punto_del_medio->id);

        $venta = $this->crear_venta_por_endpoint($this->payload_de_venta(200, self::METODO_CREDITO, $this->otro_punto->id));

        $this->assertSame($this->otro_punto->id, $this->emisor_guardado($venta->id), 'Se guarda el emisor que mando el SPA, no el del medio.');
    }

    /**
     * CA4 — opcion APAGADA (con el medio asignado igual): mismo resultado que prendida, o sea que hoy.
     *
     * @test
     */
    public function test_apagada_igual()
    {
        $this->opcion(false);
        $this->asignar_punto_al_medio(self::METODO_CREDITO, $this->punto_del_medio->id);

        $sin_punto = $this->crear_venta_por_endpoint($this->payload_de_venta(100, self::METODO_CREDITO, 0));

        $this->assertSame(0, $this->emisor_guardado($sin_punto->id), 'Apagada: sin emisor.');
        $this->assertSame(0, $this->cantidad_de_comprobantes($sin_punto->id), 'Apagada: sin comprobantes.');

        $con_punto = $this->crear_venta_por_endpoint($this->payload_de_venta(200, self::METODO_CREDITO, $this->otro_punto->id));

        $this->assertSame($this->otro_punto->id, $this->emisor_guardado($con_punto->id), 'Apagada: se respeta el emisor enviado.');
    }

    /**
     * CA4 — linea base: sin tocar ninguna columna nueva, la venta de contado con emisor 0 se
     * guarda sin emisor y sin comprobantes, y con emisor explicito se guarda ese. Es el
     * comportamiento de hoy y tiene que seguir igual despues de implementar.
     *
     * @test
     */
    public function test_sin_configurar_igual_que_hoy()
    {
        $sin_punto = $this->crear_venta_por_endpoint($this->payload_de_venta(100, self::METODO_CREDITO, 0));

        $this->assertSame(0, $this->emisor_guardado($sin_punto->id));
        $this->assertSame(0, $this->cantidad_de_comprobantes($sin_punto->id));

        $con_punto = $this->crear_venta_por_endpoint($this->payload_de_venta(200, self::METODO_CREDITO, $this->otro_punto->id));

        $this->assertSame($this->otro_punto->id, $this->emisor_guardado($con_punto->id));
    }
}
