<?php

namespace Tests\Feature\DescuentoAutomaticoEnTicket;

use App\Http\Controllers\CommonLaravel\Helpers\Numbers;
use App\Models\MovimientoCaja;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 2 — CA4, CA5 y CA6 (mixto): el reparto de un pago mixto CONSERVA el descuento de cada fila
 * en las columnas informativas `auto_discount_amount` / `auto_discount_percentage` del pivot.
 *
 * Hoy, en un pago mixto, la API ignora el `discount_amount` que viaja en cada fila de
 * `selected_payment_methods` (`PaymentMethodHelper::attach_payment_methods()` solo guarda amount,
 * caja, cotizacion, moneda y cuota): no queda NADA persistido del descuento. La mision lo conserva
 * en dos columnas nuevas que nadie suma ni resta.
 *
 * Todo se afirma leyendo la BASE despues de pegarle al endpoint real. Los montos esperados estan
 * escritos a mano. Antes de implementar fallan por `Unknown column 'auto_discount_amount'` o porque
 * la linea informativa no existe; el resto de las aserciones (montos, caja, total) es lo que se
 * guarda hoy y tiene que seguir igual.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 * @group sales
 * @group descuento_automatico_ticket
 */
class El_reparto_conserva_el_descuento_Test extends DescuentoAutomaticoEnTicketTestCase
{
    /**
     * Mixto del ticket: bruto 100 = Efectivo 50 (5 %) + Credito 50. El SPA manda Efectivo con el
     * descuento ya calculado (2,50) y el monto neto (47,50); el total queda en 97,50.
     *
     * @param  array  $filas_extra  Filas a agregar/reemplazar (null = las del caso base).
     * @param  int    $caja_id      Caja a la que va el efectivo (null = sin caja).
     * @return \App\Models\Sale
     */
    protected function crear_mixto_base($caja_id = null)
    {
        return $this->crear_venta_por_endpoint($this->payload_mixto(100, 97.50, [
            $this->fila_reparto(self::METODO_EFECTIVO, 47.50, 2.5, $caja_id),
            $this->fila_reparto(self::METODO_CREDITO, 50, null, null),
        ]));
    }

    /**
     * Mixto con dos elegibles: bruto 100 = Efectivo 60 (10 %) + Transferencia 40 (5 %), total 92.
     *
     * @return \App\Models\Sale
     */
    protected function crear_mixto_dos_elegibles()
    {
        $this->fijar_regla(self::METODO_EFECTIVO, 10);
        $this->fijar_regla(self::METODO_TRANSFERENCIA, 5);

        return $this->crear_venta_por_endpoint($this->payload_mixto(100, 92, [
            $this->fila_reparto(self::METODO_EFECTIVO, 54, 6),
            $this->fila_reparto(self::METODO_TRANSFERENCIA, 38, 2),
        ]));
    }

    /**
     * El pivote de un metodo dentro de la venta (el primero, por id).
     *
     * @param  int  $sale_id
     * @param  int  $metodo_id
     * @return object|null
     */
    protected function pivote_de($sale_id, $metodo_id)
    {
        foreach ($this->pivotes($sale_id) as $pivote) {
            if ((int) $pivote->current_acount_payment_method_id === (int) $metodo_id) {
                return $pivote;
            }
        }

        return null;
    }

    /**
     * CA4 — solo la parte elegible queda conservada: Efectivo 2,50 al 5 %; Credito sin nada. Los
     * campos de siempre (amount, discount_amount, discount_percentage) quedan como hoy.
     *
     * @test
     */
    public function test_mixto_conserva_solo_la_parte_elegible()
    {
        $sale = $this->crear_mixto_base();

        $this->assertEqualsWithDelta(97.50, (float) $sale->total, self::DELTA);

        $efectivo = $this->pivote_de($sale->id, self::METODO_EFECTIVO);
        $credito  = $this->pivote_de($sale->id, self::METODO_CREDITO);

        $this->assertNotNull($efectivo, 'Falta el pivote de Efectivo.');
        $this->assertNotNull($credito, 'Falta el pivote de Credito.');

        $this->assertEqualsWithDelta(2.50, (float) $efectivo->auto_discount_amount, self::DELTA);
        $this->assertEqualsWithDelta(5.00, (float) $efectivo->auto_discount_percentage, self::DELTA);

        $this->assertEqualsWithDelta(47.50, (float) $efectivo->amount, self::DELTA);
        $this->assertNull($efectivo->discount_amount, 'discount_amount del pivote no se escribe: lo leen caja y facturacion.');
        $this->assertNull($efectivo->discount_percentage, 'discount_percentage del pivote no se escribe en un mixto.');

        $this->assertNull($credito->auto_discount_amount);
        $this->assertNull($credito->auto_discount_percentage);
        $this->assertEqualsWithDelta(50.00, (float) $credito->amount, self::DELTA);
    }

    /**
     * CA4 — dos elegibles: Efectivo 6,00 al 10 % y Transferencia 2,00 al 5 %, total 92.
     *
     * @test
     */
    public function test_dos_elegibles()
    {
        $sale = $this->crear_mixto_dos_elegibles();

        $this->assertEqualsWithDelta(92.00, (float) $sale->total, self::DELTA);

        $efectivo      = $this->pivote_de($sale->id, self::METODO_EFECTIVO);
        $transferencia = $this->pivote_de($sale->id, self::METODO_TRANSFERENCIA);

        $this->assertEqualsWithDelta(6.00, (float) $efectivo->auto_discount_amount, self::DELTA);
        $this->assertEqualsWithDelta(10.00, (float) $efectivo->auto_discount_percentage, self::DELTA);
        $this->assertEqualsWithDelta(2.00, (float) $transferencia->auto_discount_amount, self::DELTA);
        $this->assertEqualsWithDelta(5.00, (float) $transferencia->auto_discount_percentage, self::DELTA);
    }

    /**
     * CA4 — si el reparto repite el metodo (dos filas de Efectivo con 1 y 1,5), solo la PRIMERA
     * fila del pivote de Efectivo lleva la suma 2,50: no se duplica.
     *
     * @test
     */
    public function test_metodo_repetido()
    {
        $sale = $this->crear_venta_por_endpoint($this->payload_mixto(100, 97.50, [
            $this->fila_reparto(self::METODO_EFECTIVO, 19, 1),
            $this->fila_reparto(self::METODO_EFECTIVO, 28.50, 1.5),
            $this->fila_reparto(self::METODO_CREDITO, 50, null),
        ]));

        $filas = [];

        foreach ($this->pivotes($sale->id) as $pivote) {
            if ((int) $pivote->current_acount_payment_method_id === self::METODO_EFECTIVO) {
                $filas[] = $pivote;
            }
        }

        $this->assertCount(2, $filas, 'El reparto repetido deja dos pivotes de Efectivo.');

        $this->assertEqualsWithDelta(2.50, (float) $filas[0]->auto_discount_amount, self::DELTA);
        $this->assertNull($filas[1]->auto_discount_amount, 'La segunda fila del mismo metodo no repite el descuento.');
    }

    /**
     * CA4 — caja y montos son los de siempre: el movimiento de caja de Efectivo es de 47,50 (el
     * neto cobrado), la caja sube 47,50 y la columna nueva no mueve nada.
     *
     * @test
     */
    public function test_caja_y_montos_sin_cambios()
    {
        $caja = $this->crear_caja_abierta();

        $saldo_antes = (float) DB::table('cajas')->where('id', $caja->id)->value('saldo');

        $sale = $this->crear_mixto_base($caja->id);

        $movimientos = MovimientoCaja::where('sale_id', $sale->id)->orderBy('id')->get();

        $this->assertCount(1, $movimientos, 'Un movimiento de caja: solo Efectivo tiene caja.');
        $this->assertEqualsWithDelta(47.50, (float) $movimientos[0]->ingreso, self::DELTA);

        $saldo_despues = (float) DB::table('cajas')->where('id', $caja->id)->value('saldo');

        $this->assertEqualsWithDelta(47.50, $saldo_despues - $saldo_antes, self::DELTA);

        $efectivo = $this->pivote_de($sale->id, self::METODO_EFECTIVO);

        $this->assertEqualsWithDelta(47.50, (float) $efectivo->amount, self::DELTA);
        $this->assertEqualsWithDelta(2.50, (float) $efectivo->auto_discount_amount, self::DELTA,
            'Y el descuento esta conservado aparte, sin tocar el monto cobrado.');
    }

    /**
     * CA5 — la linea del mixto: una sola, de Efectivo, "Incluye descuento por pago en Efectivo
     * (5%): $2,50"; ninguna de Credito; el TOTAL sigue en 97,50 y la linea va despues.
     *
     * @test
     */
    public function test_linea_del_mixto()
    {
        $this->opcion(true);

        $sale = $this->crear_mixto_base();

        $renglones = $this->renglones_del_ticket($this->venta_releida($sale->id));

        $lineas = $this->lineas_incluye($renglones);

        $this->assertCount(1, $lineas, 'Una sola linea: solo Efectivo es elegible. Renglones: '.json_encode($renglones));
        $this->assertSame($this->texto_esperado('Efectivo', '5', 2.50), $lineas[0]);
        $this->assertStringNotContainsString('Credito', $lineas[0]);

        $posicion_total = $this->posicion_de($renglones, 'TOTAL: $'.Numbers::price(97.50));

        $this->assertNotNull($posicion_total, 'El TOTAL sigue en 97,50.');
        $this->assertGreaterThan($posicion_total, $this->posicion_de($renglones, 'Incluye descuento'),
            'La linea informativa va despues del TOTAL.');

        /* Dos elegibles: dos lineas, en el orden del pivote. */
        $dos = $this->crear_mixto_dos_elegibles();

        $renglones_dos = $this->renglones_del_ticket($this->venta_releida($dos->id));
        $lineas_dos    = $this->lineas_incluye($renglones_dos);

        $this->assertCount(2, $lineas_dos);
        $this->assertSame($this->texto_esperado('Efectivo', '10', 6), $lineas_dos[0]);
        $this->assertSame($this->texto_esperado('Transferencia', '5', 2), $lineas_dos[1]);
        $this->assertNotNull($this->posicion_de($renglones_dos, 'TOTAL: $'.Numbers::price(92)), 'El TOTAL sigue en 92.');
    }

    /**
     * CA6 — reimpresion con datos guardados: se cambia la regla de Efectivo a 20 % (y despues se
     * borra) y la venta, releida de la base, sigue diciendo 5 % y $2,50, las dos veces.
     *
     * @test
     */
    public function test_reimpresion_del_mixto()
    {
        $this->opcion(true);

        $sale = $this->crear_mixto_base();

        $esperada = $this->texto_esperado('Efectivo', '5', 2.50);

        $this->fijar_regla(self::METODO_EFECTIVO, 20);

        $primera = $this->lineas_incluye($this->renglones_del_ticket($this->venta_releida($sale->id)));
        $this->assertSame([$esperada], $primera, 'Con la regla cambiada a 20 % la linea sigue diciendo 5 %.');

        $this->fijar_regla(self::METODO_EFECTIVO, null);

        $segunda = $this->lineas_incluye($this->renglones_del_ticket($this->venta_releida($sale->id)));
        $this->assertSame([$esperada], $segunda, 'Con la regla borrada la linea sigue igual: sale de lo guardado.');
    }
}
