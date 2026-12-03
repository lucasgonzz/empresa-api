<?php

namespace Tests\Unit\FceMipyme;

use App\Http\Controllers\Helpers\fce\FceTrackingStatusResolver as Resolver;
use Tests\TestCase;

/**
 * FCE MiPyME con seguimiento (mision fce-mipyme) - reglas de calculo puras (CA2, CA3, CA9 y CA10), sin base ni
 * peticiones: `FceTrackingStatusResolver` es la unica fuente de las constantes (30 dias para aceptar, 7 de aviso) y
 * de las cuentas de fechas, anulacion y alertas.
 *
 * CONTRATO DE LA CLASE (estatica, PHP 7.4):
 *  - constantes `DIAS_PARA_ACEPTAR` = 30 y `DIAS_DE_AVISO` = 7;
 *  - `read_payment_due_date($request_xml)` -> 'Y-m-d' o null;
 *  - `acceptance_deadline($issue_date)` -> 'Y-m-d' (emision + 30 dias corridos);
 *  - `effective_acceptance($saved_status, $acceptance_deadline, $today)` -> pending|accepted|rejected|tacit;
 *  - `is_cancelled_by_credit_note($invoice_total, $credit_notes_total)` -> bool (tolerancia de 0,01);
 *  - `days_to_due($payment_due_date, $today)` -> int (negativo si ya vencio);
 *  - `alerts($fila, $today)` -> lista de alertas, con $fila: payment_due_date, acceptance_deadline, acceptance
 *    (efectivo), collection (efectivo) y cancelled_by_credit_note.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class FceTrackingStatusResolverTest extends TestCase
{
    /**
     * Fila base sin alertas: pendiente de aceptar con plazo lejano, sin cobrar, vence lejos.
     *
     * @param array $pisar
     * @return array
     */
    protected function fila($pisar = [])
    {
        return array_merge([
            'payment_due_date'         => '2027-02-01',
            'acceptance_deadline'      => '2027-02-01',
            'acceptance'               => 'pending',
            'collection'               => 'uncollected',
            'cancelled_by_credit_note' => false,
        ], $pisar);
    }

    /**
     * Alertas ordenadas para comparar sin depender del orden.
     *
     * @param array $fila
     * @param string $hoy
     * @return array
     */
    protected function alertas($fila, $hoy = '2026-12-03')
    {
        $alertas = Resolver::alerts($fila, $hoy);

        sort($alertas);

        return $alertas;
    }

    /**
     * Las constantes del plan (R2: si el contador pide otro plazo, es solo esta constante).
     *
     * @test
     */
    public function test_constantes_del_plan()
    {
        $this->assertSame(30, Resolver::DIAS_PARA_ACEPTAR);
        $this->assertSame(7, Resolver::DIAS_DE_AVISO);
    }

    /**
     * CA2: el parser de `FchVtoPago` lee la etiqueta con y sin prefijo de namespace y devuelve null si no hay
     * etiqueta, la fecha es imposible o el pedido esta vacio.
     *
     * @test
     */
    public function test_parser_de_fch_vto_pago_con_y_sin_prefijo()
    {
        $this->assertSame('2026-12-01', Resolver::read_payment_due_date('<a><ns1:FchVtoPago>20261201</ns1:FchVtoPago></a>'));
        $this->assertSame('2026-12-20', Resolver::read_payment_due_date('<a><FchVtoPago>20261220</FchVtoPago></a>'));
        $this->assertSame('2026-12-31', Resolver::read_payment_due_date('<x:FchVtoPago>20261231</x:FchVtoPago><ns1:MonId>PES</ns1:MonId>'));
        $this->assertNull(Resolver::read_payment_due_date('<a><ns1:MonId>PES</ns1:MonId></a>'));
        $this->assertNull(Resolver::read_payment_due_date(''));
        $this->assertNull(Resolver::read_payment_due_date(null));
        $this->assertNull(Resolver::read_payment_due_date('<ns1:FchVtoPago>20261399</ns1:FchVtoPago>'), 'Una fecha imposible no se usa.');
        $this->assertNull(Resolver::read_payment_due_date('<ns1:FchVtoPago>2026</ns1:FchVtoPago>'), 'Una fecha incompleta no se usa.');
    }

    /**
     * El plazo de aceptacion es la emision mas 30 dias corridos, tambien cruzando meses y años.
     *
     * @test
     */
    public function test_plazo_de_aceptacion_son_30_dias_corridos()
    {
        $this->assertSame('2026-12-01', Resolver::acceptance_deadline('2026-11-01'));
        $this->assertSame('2026-12-20', Resolver::acceptance_deadline('2026-11-20'));
        $this->assertSame('2027-01-14', Resolver::acceptance_deadline('2026-12-15'));
        $this->assertSame('2026-03-31', Resolver::acceptance_deadline('2026-03-01'));
    }

    /**
     * CA3: el dia 30 todavia esta en plazo (pendiente) y el dia 31 pasa a aceptacion tacita. Lo registrado manda.
     *
     * @test
     */
    public function test_tacita_en_el_dia_30_contra_el_31()
    {
        $limite = Resolver::acceptance_deadline('2026-11-01');

        $this->assertSame('2026-12-01', $limite);
        $this->assertSame('pending', Resolver::effective_acceptance('pending', $limite, '2026-11-30'), 'Antes del limite.');
        $this->assertSame('pending', Resolver::effective_acceptance('pending', $limite, '2026-12-01'), 'El dia 30 todavia esta en plazo.');
        $this->assertSame('tacit', Resolver::effective_acceptance('pending', $limite, '2026-12-02'), 'El dia 31 ya es aceptacion tacita.');
        $this->assertSame('accepted', Resolver::effective_acceptance('accepted', $limite, '2026-12-20'));
        $this->assertSame('rejected', Resolver::effective_acceptance('rejected', $limite, '2026-12-20'), 'Rechazada pasado el plazo sigue rechazada.');
    }

    /**
     * CA9: una nota (o varias) por el total anula la factura con tolerancia de 0,01; de menos, no; de mas, si.
     *
     * @test
     */
    public function test_anulada_con_tolerancia_de_un_centavo()
    {
        $this->assertTrue(Resolver::is_cancelled_by_credit_note(1000, 1000));
        $this->assertTrue(Resolver::is_cancelled_by_credit_note(1000, 999.99), 'Un centavo de diferencia se tolera.');
        $this->assertTrue(Resolver::is_cancelled_by_credit_note('1000.00', '1000.00'), 'Los importes de afip_tickets vienen como texto.');
        $this->assertFalse(Resolver::is_cancelled_by_credit_note(1000, 999.98), 'Dos centavos de menos ya no anula.');
        $this->assertFalse(Resolver::is_cancelled_by_credit_note(1000, 500));
        $this->assertFalse(Resolver::is_cancelled_by_credit_note(1000, 0), 'Sin notas no esta anulada.');
        $this->assertTrue(Resolver::is_cancelled_by_credit_note(1000, 1200), 'Notas por mas del total tambien la anulan.');
    }

    /**
     * CA10: dias hasta el vencimiento: positivo si falta, 0 el mismo dia, negativo si ya vencio.
     *
     * @test
     */
    public function test_dias_hasta_el_vencimiento()
    {
        $this->assertSame(17, Resolver::days_to_due('2026-12-20', '2026-12-03'));
        $this->assertSame(0, Resolver::days_to_due('2026-12-03', '2026-12-03'));
        $this->assertSame(-2, Resolver::days_to_due('2026-12-01', '2026-12-03'));
    }

    /**
     * CA10: la ventana de 7 dias incluye los dos bordes (hoy y hoy + 7) y excluye hoy + 8; vencida es estrictamente
     * antes de hoy.
     *
     * @test
     */
    public function test_ventana_de_7_dias_incluye_los_bordes()
    {
        $this->assertSame(['due_soon'], $this->alertas($this->fila(['payment_due_date' => '2026-12-03'])), 'Vence hoy.');
        $this->assertSame(['due_soon'], $this->alertas($this->fila(['payment_due_date' => '2026-12-10'])), 'Vence en 7 dias: borde incluido.');
        $this->assertSame([], $this->alertas($this->fila(['payment_due_date' => '2026-12-11'])), 'Vence en 8 dias: fuera.');
        $this->assertSame(['overdue'], $this->alertas($this->fila(['payment_due_date' => '2026-12-02'])), 'Vencio ayer.');

        $this->assertSame(['acceptance_soon'], $this->alertas($this->fila(['acceptance_deadline' => '2026-12-03'])), 'El plazo de aceptacion vence hoy.');
        $this->assertSame(['acceptance_soon'], $this->alertas($this->fila(['acceptance_deadline' => '2026-12-10'])), 'Plazo en 7 dias: borde incluido.');
        $this->assertSame([], $this->alertas($this->fila(['acceptance_deadline' => '2026-12-11'])), 'Plazo en 8 dias: fuera.');
    }

    /**
     * CA10: reglas de cada alerta segun el estado.
     *
     * @test
     */
    public function test_reglas_de_cada_alerta()
    {
        /* Cobrada del todo: ninguna alerta de cobro; vencida y cobrada no alerta. */
        $this->assertSame([], $this->alertas($this->fila(['payment_due_date' => '2026-12-01', 'collection' => 'collected'])));

        /* Cobro parcial y sin cuenta corriente siguen siendo "sin cobrar" para el aviso. */
        $this->assertSame(['overdue'], $this->alertas($this->fila(['payment_due_date' => '2026-12-01', 'collection' => 'partial'])));
        $this->assertSame(['overdue'], $this->alertas($this->fila(['payment_due_date' => '2026-12-01', 'collection' => 'no_account'])));

        /* Anulada por nota de credito: sin ninguna alerta. */
        $this->assertSame([], $this->alertas($this->fila(['payment_due_date' => '2026-12-01', 'cancelled_by_credit_note' => true])));
        $this->assertSame([], $this->alertas($this->fila(['acceptance' => 'rejected', 'cancelled_by_credit_note' => true])));

        /* Rechazada sin nota de credito. */
        $this->assertSame(['rejected_without_credit_note'], $this->alertas($this->fila(['acceptance' => 'rejected'])));

        /* El plazo de aceptacion solo avisa mientras esta pendiente. */
        $this->assertSame([], $this->alertas($this->fila(['acceptance' => 'accepted', 'acceptance_deadline' => '2026-12-05'])));
        $this->assertSame([], $this->alertas($this->fila(['acceptance' => 'tacit', 'acceptance_deadline' => '2026-12-01'])));
        $this->assertSame(['rejected_without_credit_note'], $this->alertas($this->fila(['acceptance' => 'rejected', 'acceptance_deadline' => '2026-12-05'])), 'Rechazada: avisa la nota de credito, no el plazo.');

        /* Varias a la vez. */
        $this->assertSame(
            ['acceptance_soon', 'due_soon'],
            $this->alertas($this->fila(['payment_due_date' => '2026-12-05', 'acceptance_deadline' => '2026-12-05']))
        );
    }
}
