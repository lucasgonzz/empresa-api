<?php

namespace Tests\Feature\Reportes;

use Tests\Concerns\EscenariosPosicionFiscalPv;
use Tests\EmpresaTestCase;

/**
 * Misión iva-posicion-fiscal-pv — CA1, CA9 y la parte "facturas sin IVA" de CA12.
 *
 * Un único criterio de "fecha fiscal" del comprobante: `afip_fecha_emision` y, si es NULL (histórico,
 * caminos legados o importados), el día de `created_at` del ticket. Hoy `query_iva_debito()` y
 * `query_iva_notas_credito()` filtran SOLO por `afip_fecha_emision`: un ticket con esa columna NULL
 * queda fuera de cualquier período y la Posición Fiscal da todo en cero.
 *
 * Períodos propios de 2031 (enero, febrero, agosto y octubre): ningún otro test de `Reportes/`,
 * `Iva/` ni `Contabilidad/` siembra ahí. Cada test crea lo que usa; el rollback de
 * `DatabaseTransactions` limpia.
 *
 * @group reportes
 * @group iva-posicion-fiscal-pv
 */
class Posicion_Fiscal_Fecha_Fiscal_Test extends EmpresaTestCase
{
    use EscenariosPosicionFiscalPv;

    /** Tolerancia para comparar importes. */
    const DELTA = 0.01;

    /**
     * CA1 — Un comprobante sin `afip_fecha_emision` cuenta en el período de su creación.
     *
     * Factura (IVA 2100, fecha NULL, creada el 15/1) y nota de crédito (IVA 210, fecha NULL, creada
     * el 20/1): enero tiene que dar débito 2100, NC 210 y saldo 1890 a pagar. Hoy da 0/0/0.
     *
     * @test
     */
    public function test_tickets_sin_fecha_de_emision_cuentan_por_su_creacion()
    {
        $dueno = $this->dueno_pv();

        $venta = $this->venta_pv($dueno->id, '2031-01-15');
        $this->factura_pv($venta, 3, 2100, 12100, '2031-01-15', ['afip_fecha_emision' => null]);
        $this->nota_credito_pv($venta, 3, 210, 1210, '2031-01-20', ['afip_fecha_emision' => null]);

        $iva = $this->posicion_pv(['desde' => '2031-01-01', 'hasta' => '2031-01-31'])['posicion_iva'];

        $this->assertEqualsWithDelta(2100, (float) $iva['iva_debito'], self::DELTA, 'La factura sin afip_fecha_emision (creada el 15/1) tiene que contar en enero.');
        $this->assertEqualsWithDelta(210, (float) $iva['iva_notas_credito'], self::DELTA, 'La nota de crédito sin afip_fecha_emision (creada el 20/1) tiene que contar en enero.');
        $this->assertEqualsWithDelta(1890, (float) $iva['saldo'], self::DELTA);
        $this->assertSame('a_pagar', $iva['tipo']);
    }

    /**
     * CA1 — Cuando el comprobante SÍ tiene `afip_fecha_emision`, esa fecha manda sobre la creación.
     *
     * Factura con fecha de emisión 31/1 y creada el 2/2 (IVA 500): cuenta en enero y NO en febrero.
     * Hoy, además, el criterio de "NULL afuera" convive con este; el test fija que el dato elegido
     * por el usuario gana.
     *
     * @test
     */
    public function test_la_fecha_de_emision_manda_sobre_la_creacion()
    {
        $dueno = $this->dueno_pv();

        $venta = $this->venta_pv($dueno->id, '2031-02-02');
        $this->factura_pv($venta, 3, 500, 3000, '2031-01-31', ['created_at' => '2031-02-02 09:00:00']);

        $enero = $this->posicion_pv(['desde' => '2031-01-01', 'hasta' => '2031-01-31'])['posicion_iva'];
        $febrero = $this->posicion_pv(['desde' => '2031-02-01', 'hasta' => '2031-02-28'])['posicion_iva'];

        $this->assertEqualsWithDelta(500, (float) $enero['iva_debito'], self::DELTA, 'Emitida el 31/1: cuenta en enero.');
        $this->assertEqualsWithDelta(0, (float) $febrero['iva_debito'], self::DELTA, 'Creada el 2/2 pero emitida el 31/1: no cuenta en febrero.');
    }

    /**
     * CA1 — El drill-down `iva_debito` de enero usa la misma fecha que la pantalla.
     *
     * Dos filas: la factura sin fecha (creada el 15/1, IVA 2100) y la emitida el 31/1 (IVA 500). El
     * total del detalle es 2600 y las filas traen `fecha` 2031-01-15 y 2031-01-31.
     *
     * @test
     */
    public function test_el_detalle_usa_la_misma_fecha()
    {
        $dueno = $this->dueno_pv();

        $venta_a = $this->venta_pv($dueno->id, '2031-01-15');
        $this->factura_pv($venta_a, 3, 2100, 12100, '2031-01-15', ['afip_fecha_emision' => null]);

        $venta_b = $this->venta_pv($dueno->id, '2031-02-02');
        $this->factura_pv($venta_b, 3, 500, 3000, '2031-01-31', ['created_at' => '2031-02-02 09:00:00']);

        $respuesta = $this->getJson('api/reportes/detalle?'.http_build_query([
            'concepto' => 'iva_debito',
            'desde'    => '2031-01-01',
            'hasta'    => '2031-01-31',
        ]));
        $respuesta->assertStatus(200);

        $this->assertEqualsWithDelta(2600, (float) $respuesta->json('total'), self::DELTA, 'El detalle de enero tiene que sumar las dos facturas (2100 + 500).');

        $fechas = [];
        foreach ($respuesta->json('registros') as $registro) {
            $fechas[] = substr((string) $registro['fecha'], 0, 10);
        }
        sort($fechas);

        $this->assertSame(['2031-01-15', '2031-01-31'], $fechas, 'Las dos filas del detalle llevan su fecha fiscal (la sin fecha, la de creación).');
    }

    /**
     * CA9 — Un cero de comprobantes sin IVA discriminado se explica.
     *
     * Agosto de 2031: dos facturas C autorizadas con `importe_iva` 0 → `iva_debito` 0 y
     * `comprobantes_sin_iva` 2. Octubre, sin comprobantes → 0 y 0 (la clave existe).
     *
     * @test
     */
    public function test_facturas_sin_iva_se_cuentan_aparte()
    {
        $dueno = $this->dueno_pv();

        foreach ([1, 2] as $orden) {
            $venta = $this->venta_pv($dueno->id, '2031-08-0'.$orden, 1, null, 5000);
            $this->factura_pv($venta, 3, 0, 5000, '2031-08-0'.$orden, ['cbte_tipo' => 11, 'cbte_letra' => 'C']);
        }

        $con_facturas = $this->posicion_pv(['desde' => '2031-08-01', 'hasta' => '2031-08-31'])['posicion_iva'];
        $vacio = $this->posicion_pv(['desde' => '2031-10-01', 'hasta' => '2031-10-31'])['posicion_iva'];

        $this->assertEqualsWithDelta(0, (float) $con_facturas['iva_debito'], self::DELTA);
        $this->assertArrayHasKey('comprobantes_sin_iva', $con_facturas, 'La posición de IVA tiene que informar cuántos comprobantes no discriminan IVA.');
        $this->assertSame(2, (int) $con_facturas['comprobantes_sin_iva']);

        $this->assertArrayHasKey('comprobantes_sin_iva', $vacio);
        $this->assertSame(0, (int) $vacio['comprobantes_sin_iva'], 'Sin comprobantes en el período no hay nada que explicar.');
    }

    /**
     * CA12 — Lo facturado cuenta aunque el IVA sea cero: dos facturas C de 5000 → `total_facturado`
     * 10000 con `iva_debito` 0 (es lo que Lucas quería ver de Únicas, monotributista).
     *
     * @test
     */
    public function test_facturas_sin_iva_suman_total_facturado()
    {
        $dueno = $this->dueno_pv();

        foreach ([1, 2] as $orden) {
            $venta = $this->venta_pv($dueno->id, '2031-08-1'.$orden, 1, null, 5000);
            $this->factura_pv($venta, 3, 0, 5000, '2031-08-1'.$orden, ['cbte_tipo' => 11, 'cbte_letra' => 'C']);
        }

        $iva = $this->posicion_pv(['desde' => '2031-08-01', 'hasta' => '2031-08-31'])['posicion_iva'];

        $this->assertEqualsWithDelta(0, (float) $iva['iva_debito'], self::DELTA);
        $this->assertArrayHasKey('total_facturado', $iva, 'La posición de IVA tiene que informar el total facturado del período.');
        $this->assertEqualsWithDelta(10000, (float) $iva['total_facturado'], self::DELTA);
    }
}
