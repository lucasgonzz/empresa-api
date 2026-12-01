<?php

namespace Tests\Unit;

use App\Http\Controllers\Helpers\asistente_ia\CifrasDeArticulosIaHelper;
use PHPUnit\Framework\TestCase;

/**
 * Misión asistente-diario-20261130 (P1, CA1 a CA3): la guarda determinista de cifras de artículos.
 *
 * 🔴 EL CASO REAL (Pescamayorista, conversación 37, WhatsApp): el asistente del dueño dijo «hay *10
 * unidades* … a $18.856 de venta» de un artículo que tenía 2 unidades y $31.282, y después explicó la
 * diferencia con «el sistema cambió entre una y otra». Los números no salían de ninguna consulta.
 *
 * El helper es una función pura (sin base ni estado): recibe el texto que se le iba a mandar a la
 * persona y las cifras que devolvieron las herramientas del turno, y dice qué afirmaciones de stock o
 * de precio de un artículo no tienen respaldo. Los fixtures son sintéticos.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class CifrasDeArticulosIaHelperTest extends TestCase
{
    /** Lo que devolvería la consulta de un artículo: stock 2 y precio 31282,35. */
    const CIFRAS_DEL_BOLSO = [2, 31282.35];

    /**
     * Resume una lista de afirmaciones como «tipo:valor» para compararla sin atarse a las otras claves.
     *
     * @param  array  $afirmaciones  Lo que devolvió `sin_respaldo()`.
     * @return array<int, string>
     */
    protected function resumen(array $afirmaciones)
    {
        $resumen = [];

        foreach ($afirmaciones as $afirmacion) {
            $resumen[] = $afirmacion['tipo'] . ':' . (0 + $afirmacion['valor']);
        }

        return $resumen;
    }

    /**
     * 🔴 CA1: el 10 y el $18.856 del bolso no salen de ninguna consulta; el 2 y el $31.282 sí.
     *
     * @test
     */
    public function las_cifras_inventadas_no_tienen_respaldo()
    {
        $inventado = 'Encontré el *Bolso Zeta ZT-QB109*: hay *10 unidades* en el depósito Principal, a $18.856 de venta.';

        $this->assertSame(['stock:10', 'precio:18856'], $this->resumen(
            CifrasDeArticulosIaHelper::sin_respaldo($inventado, self::CIFRAS_DEL_BOLSO)
        ));

        $verificado = 'Encontré el *Bolso Zeta ZT-QB109*: tiene *2 unidades* en el depósito Principal, a $31.282 de venta.';

        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo($verificado, self::CIFRAS_DEL_BOLSO));

        $solo_el_precio = 'El bolso tiene *1 unidad* en stock, a $46.023 de venta.';

        $this->assertSame(['precio:46023'], $this->resumen(
            CifrasDeArticulosIaHelper::sin_respaldo($solo_el_precio, [1, 35358])
        ));
    }

    /**
     * 🔴 CA2: lo derivado de una cifra de la consulta, lo dicho en pasado y lo que no es un artículo
     * (ventas, saldos) no dispara la guarda.
     *
     * @test
     */
    public function lo_derivado_lo_pasado_y_lo_ajeno_no_dispara()
    {
        // Cajas y botellas: 5 cajas = 30 botellas; el precio de la caja y el de la botella (63.000 / 6).
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo(
            'Tiene *5* en stock, o sea 5 cajas (30 botellas). El precio es $63.000 la caja y $10.500 la botella.',
            [5, 6, 63000, 10500]
        ));

        // Seis botellas a $17.000 son $102.000: el 6 viene de lo que pidió la persona (enteros de contexto).
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo(
            'Las 6 botellas salen $102.000, a $17.000 cada una.',
            [17000],
            [6]
        ));

        // Lo que se dijo antes y el sistema no encuentra: es una referencia al pasado, no una afirmación.
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo(
            'El de 3 unidades y $26.438 que te pasé antes no figura en ninguna consulta.',
            []
        ));

        // Ventas: no es el stock ni el precio de un artículo.
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Hoy vendiste $230.000 en 12 ventas.', []));

        // El texto del reporte a soporte, que cita importes de una consulta y de una venta.
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo(
            'Quedó reportado a soporte: la consulta te mostró $43.777,80 y la venta calculó $65.666,70.',
            []
        ));
    }

    /**
     * 🔴 CA3: el texto seguro saca la oración que no se pudo verificar y agrega el aviso aparte; si no
     * queda nada, va sólo el aviso. Y `cifras_de()` junta los números de una respuesta de herramienta.
     *
     * @test
     */
    public function texto_seguro_saca_la_oracion_y_avisa()
    {
        $texto = "Encontré el bolso.\nHay *10 unidades*, a \$18.856 de venta.\n¿Te armo la venta?";

        $sin_respaldo = CifrasDeArticulosIaHelper::sin_respaldo($texto, self::CIFRAS_DEL_BOLSO);

        $this->assertNotEmpty($sin_respaldo);

        $this->assertSame(
            "Encontré el bolso.\n¿Te armo la venta?\n\n" . CifrasDeArticulosIaHelper::AVISO_SIN_VERIFICAR,
            CifrasDeArticulosIaHelper::texto_seguro($texto, $sin_respaldo)
        );

        $solo_la_oracion = 'Hay *10 unidades*, a $18.856 de venta.';

        $this->assertSame(
            CifrasDeArticulosIaHelper::AVISO_SIN_VERIFICAR,
            CifrasDeArticulosIaHelper::texto_seguro($solo_la_oracion, CifrasDeArticulosIaHelper::sin_respaldo($solo_la_oracion, self::CIFRAS_DEL_BOLSO))
        );

        $this->assertSame(
            'No te paso ese stock ni ese precio porque no los pude verificar en el sistema en esta respuesta. Preguntame de nuevo por ese artículo y lo consulto.',
            CifrasDeArticulosIaHelper::AVISO_SIN_VERIFICAR
        );
    }

    /**
     * 🔴 CA3 (segunda parte): los números anidados, los que vienen como texto y los que van adentro de un
     * string («Stock: 0 → 5») se juntan todos.
     *
     * @test
     */
    public function cifras_de_junta_numeros_anidados_y_embebidos()
    {
        $cifras = CifrasDeArticulosIaHelper::cifras_de([
            'filas' => [
                ['stock' => 2, 'precio' => '31282.35', 'texto' => 'Stock: 0 → 5'],
            ],
        ]);

        foreach ([2, 31282.35, 0, 5] as $esperada) {

            $esta = false;

            foreach ($cifras as $cifra) {

                if (abs($cifra - $esperada) < 0.001) {
                    $esta = true;
                }
            }

            $this->assertTrue($esta, 'Faltó la cifra ' . $esperada . ' en ' . json_encode($cifras));
        }
    }

    /**
     * 🔴 R3.2 (decisión de Lucas 1/12, cambia el R2.3 de la ronda anterior): un precio suelto (sin stock en la oración) queda SIN
     * verificar; el que va junto a un stock sin respaldo sigue marcándose.
     *
     * @test
     */
    public function un_precio_suelto_queda_sin_verificar_y_el_que_va_con_un_stock_se_detecta()
    {
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('El Bolso Zeta ZT-QB109 sale $46.023.', [2, 31282.35]));
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('El precio de venta es $46.023 cada una.', []));

        $this->assertSame(['stock:10', 'precio:18856'], $this->resumen(
            CifrasDeArticulosIaHelper::sin_respaldo('Hay 10 unidades del bolso, a $18.856 de venta.', [2, 31282.35])
        ));

        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('El Bolso Zeta ZT-QB109 sale $31.282.', self::CIFRAS_DEL_BOLSO));
    }

    /**
     * 🔴 R2.4: el precio suelto derivado por presentación (caja de 6 a $63.000, botella a $10.500) tiene respaldo.
     *
     * @test
     */
    public function un_precio_suelto_derivado_por_presentacion_tiene_respaldo()
    {
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('La botella sale $10.500.', [6, 63000]));

        // R3: suelto no se verifica; junto a un stock (consultado, 5) sí.
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('La botella sale $10.600.', [6, 63000]));
        $this->assertSame(['precio:10600'], $this->resumen(
            CifrasDeArticulosIaHelper::sin_respaldo('Hay 5 unidades, la botella sale $10.600.', [5, 6, 63000])
        ));
    }

    /**
     * 🔴 R2.5: ventas, deudas, gastos y totales de comprobantes no son precios de artículos, aunque digan «sale» o «precio».
     *
     * @test
     */
    public function los_montos_que_no_son_de_articulos_no_se_verifican_como_precios()
    {
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Hoy vendiste $3.811.087 en total.', []));
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Te deben $112.666 en la cuenta corriente.', []));
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('El total de la venta N° 1234 es $55.000.', []));
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Pagaste $20.000 de gastos en la caja.', []));
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Los clientes que te deben suman $2.000.000 y la factura salió $15.000.', []));
    }

    /**
     * 🔴 R2 revisión: la caja de PLATA (entraron, hay, saldo, efectivo…) y los promedios no son precios de artículos.
     *
     * @test
     */
    public function la_caja_de_plata_y_los_promedios_no_se_verifican_como_precios()
    {
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Entre efectivo y transferencias entraron $80.000 a la caja.', [50000, 30000]));
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('En la caja hay $80.000 en total.', [50000, 30000]));
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Del cierre de la caja salieron $15.000.', []));
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('El precio promedio de venta del mes fue $1.200.', []));

        // R3.2: el precio de la caja de un artículo, suelto, tampoco se verifica.
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('La caja de 6 sale $46.023.', [6]));
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Sale $46.023 la caja.', [6]));

        // R3.3: el stock NUNCA se saltea, ni con «efectivo», «transferencia», «promedio» ni «la caja de 6 … hay».
        $this->assertSame(['stock:10', 'precio:18856'], $this->resumen(CifrasDeArticulosIaHelper::sin_respaldo('Hay 10 unidades del bolso, a $18.856 en efectivo.', [2, 31282.35])));
        $this->assertSame(['stock:10', 'precio:18856'], $this->resumen(CifrasDeArticulosIaHelper::sin_respaldo('En la caja de 6 hay 10 unidades a $18.856.', [2, 31282.35])));
        $this->assertSame(['stock:10', 'precio:18856'], $this->resumen(CifrasDeArticulosIaHelper::sin_respaldo('Con transferencia hay 10 unidades, a $18.856 de venta.', [2, 31282.35])));
        $this->assertSame(['stock:10', 'precio:18856'], $this->resumen(CifrasDeArticulosIaHelper::sin_respaldo('El precio promedio es $18.856 y hay 10 unidades.', [2, 31282.35])));
    }

    /**
     * 🔴 R2 revisión: un precio calculado con un porcentaje (IVA, descuento, recargo) sobre UNA cifra del turno, o la
     * diferencia o suma de dos cifras del turno (margen por unidad), tiene respaldo.
     *
     * @test
     */
    public function un_precio_calculado_desde_cifras_del_turno_tiene_respaldo()
    {
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Con el 21% de IVA el Bolso sale $12.100.', [10000, 21]));
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Con 10% de descuento la caja sale $9.000.', [10000, 10]));
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Si le aplicás un 20% de recargo sale $12.000.', [10000, 20]));
        // El IVA (21 o 10,5) vale aunque nadie lo haya dicho.
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Con IVA el Bolso sale $12.100.', [10000]));
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Con IVA reducido el Bolso sale $11.050.', [10000]));
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Margen: lo comprás a $8.000 y lo vendés a $10.000, te quedan $2.000 por unidad.', [8000, 10000]));
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('Los dos juntos salen $18.000.', [8000, 10000]));
    }

    /**
     * 🔴 R2 revisión: abrir el respaldo no tapa el caso real ni un precio sin relación con las cifras.
     *
     * @test
     */
    public function el_respaldo_por_calculo_no_tapa_el_caso_real()
    {
        $real = CifrasDeArticulosIaHelper::sin_respaldo('Hay *10 unidades*, a $18.856 de venta.', [2, 31282.35]);

        $this->assertSame(['stock:10', 'precio:18856'], $this->resumen($real));
        // R3.2: un precio suelto inventado queda sin verificar (decisión de Lucas, opción A).
        $this->assertSame([], CifrasDeArticulosIaHelper::sin_respaldo('El Bolso Zeta ZT-QB109 sale $46.023.', [2, 31282.35]));
    }

    /**
     * 🔴 R3 revisión: «deben/debés» no saltean un stock inventado (AJENAS vuelve a la de develop: sólo «debe»).
     *
     * @test
     */
    public function deben_y_debes_no_saltean_un_stock_sin_respaldo()
    {
        $this->assertSame(['stock:10'], $this->resumen(CifrasDeArticulosIaHelper::sin_respaldo('Tenés 10 unidades, debés reponer.', [2])));
        $this->assertSame(['stock:10'], $this->resumen(CifrasDeArticulosIaHelper::sin_respaldo('Hay 10 unidades del bolso y te deben 3 cajas.', [2, 3])));
    }
}
