<?php

namespace Tests\Feature\Reportes;

use Illuminate\Support\Facades\Auth;
use Tests\Concerns\EscenariosPosicionFiscalPv;
use Tests\EmpresaTestCase;

/**
 * Misión iva-posicion-fiscal-pv — CA4 a CA7 y CA12: la Posición Fiscal por punto de venta de ARCA y
 * por moneda de la operación.
 *
 * Hoy `GET api/reportes/posicion-fiscal` no lee `moneda`, `punto_venta` ni `cuit`; no existe la lista
 * de puntos de venta; y el drill-down (`api/reportes/detalle`) ignora el punto de venta. Pesos,
 * Dólares y Consolidado muestran exactamente lo mismo.
 *
 * Períodos propios de 2031 (junio y julio): ningún otro test de `Reportes/`, `Iva/` ni `Contabilidad/`
 * siembra ahí. Cada test crea lo que usa; el rollback de `DatabaseTransactions` limpia.
 *
 * @group reportes
 * @group iva-posicion-fiscal-pv
 */
class Posicion_Fiscal_Punto_De_Venta_Y_Moneda_Test extends EmpresaTestCase
{
    use EscenariosPosicionFiscalPv;

    /** Tolerancia para comparar importes. */
    const DELTA = 0.01;

    /** Rango del escenario de junio. */
    const JUNIO = ['desde' => '2031-06-01', 'hasta' => '2031-06-30'];

    /** Rango del escenario de julio. */
    const JULIO = ['desde' => '2031-07-01', 'hasta' => '2031-07-31'];

    // =========================================================================================
    // CA4 — la lista de puntos de venta
    // =========================================================================================

    /**
     * CA4 — El dueño tiene emisores PV 3 y PV 7 (CUIT 20111111112), un ticket `A` viejo por el PV 9
     * sin emisor configurado y hay un emisor PV 5 de otro dueño: la lista trae exactamente
     * `20111111112-3`, `-7` y `-9`, en ese orden, con el 9 como `configurado: false`, y nunca el PV 5
     * ajeno. Hoy la ruta no existe (404).
     *
     * @test
     */
    public function test_lista_de_puntos_de_venta_del_negocio()
    {
        $dueno = $this->dueno_pv();
        $otro = $this->otro_dueno_pv();

        $this->sacar_emisor_del_fixture();
        $this->emisor_pv($dueno->id, $this->cuit_pv, 3);
        $this->emisor_pv($dueno->id, $this->cuit_pv, 7);
        $this->emisor_pv($otro->id, '27222222223', 5);

        // Ticket viejo por un punto de venta que ya no está configurado (PV 9).
        $venta_vieja = $this->venta_pv($dueno->id, '2031-06-05');
        $this->factura_pv($venta_vieja, 9, 100, 600, '2031-06-05');

        // Y un ticket del otro dueño por su propio PV: tampoco puede aparecer.
        $venta_ajena = $this->venta_pv($otro->id, '2031-06-05');
        $this->factura_pv($venta_ajena, 5, 100, 600, '2031-06-05', ['cuit_negocio' => '27222222223']);

        $respuesta = $this->getJson('api/reportes/posicion-fiscal/puntos-de-venta');

        $this->assertSame(200, $respuesta->getStatusCode(), 'GET api/reportes/posicion-fiscal/puntos-de-venta tiene que existir y responder 200. Cuerpo: '.substr($respuesta->getContent(), 0, 300));

        $lista = $respuesta->json('puntos_de_venta');
        $claves = [];
        foreach ($lista as $punto) {
            $claves[] = $punto['clave'];
        }

        $this->assertSame(['20111111112-3', '20111111112-7', '20111111112-9'], $claves, 'Sólo los puntos de venta del dueño, ordenados por punto de venta; nunca el PV 5 ajeno.');

        $this->assertSame(3, (int) $lista[0]['punto_venta']);
        $this->assertSame('20111111112', (string) $lista[0]['cuit']);
        $this->assertTrue($lista[0]['configurado'], 'El PV 3 existe en afip_information.');
        $this->assertSame('Punto de venta 0003', $lista[0]['etiqueta'], 'Con un solo CUIT la etiqueta no agrega nombre.');
        $this->assertFalse($lista[2]['configurado'], 'El PV 9 sólo se vio en tickets viejos: no está configurado.');
    }

    /**
     * CA4 — Sin sesión la lista responde 401 (hoy 404 porque la ruta no existe).
     *
     * @test
     */
    public function test_sin_sesion_la_lista_de_puntos_de_venta_da_401()
    {
        Auth::forgetGuards();

        $this->getJson('api/reportes/posicion-fiscal/puntos-de-venta')->assertStatus(401);
    }

    // =========================================================================================
    // CA5 — filtro por punto de venta
    // =========================================================================================

    /**
     * CA5 — Con `punto_venta=7&cuit=20111111112` el IVA débito y el de notas de crédito son los del
     * punto de venta 7; crédito, percepción y retención son del negocio entero; el saldo no se
     * calcula (mezclaría un punto de venta con todo el negocio) y el `alcance` lo dice.
     *
     * @test
     */
    public function test_filtro_por_punto_de_venta()
    {
        $this->sembrar_escenario_pv_junio();

        $posicion = $this->posicion_pv(self::JUNIO + ['punto_venta' => 7, 'cuit' => $this->cuit_pv]);
        $iva = $posicion['posicion_iva'];

        $this->assertEqualsWithDelta(420, (float) $iva['iva_debito'], self::DELTA, 'Sólo la venta del PV 7.');
        $this->assertEqualsWithDelta(105, (float) $iva['iva_notas_credito'], self::DELTA, 'Sólo la NC del PV 7.');
        $this->assertArrayHasKey('debito_neto_punto_venta', $iva);
        $this->assertEqualsWithDelta(315, (float) $iva['debito_neto_punto_venta'], self::DELTA, 'Débito 420 - NC 105.');
        $this->assertNull($iva['saldo'], 'Con un punto de venta no hay saldo: sería débito de un PV contra crédito de todo el negocio.');
        $this->assertNull($iva['tipo']);
        $this->assertEqualsWithDelta(630, (float) $iva['iva_credito'], self::DELTA, 'Las compras no tienen punto de venta: son del negocio.');
        $this->assertEqualsWithDelta(50, (float) $iva['percepcion_iva_sufrida'], self::DELTA);
        $this->assertEqualsWithDelta(30, (float) $iva['retencion_iva_sufrida'], self::DELTA);

        $this->assertSame('punto_venta', $iva['alcance']['iva_debito']);
        $this->assertSame('punto_venta', $iva['alcance']['iva_notas_credito']);
        $this->assertSame('negocio', $iva['alcance']['iva_credito']);
        $this->assertSame('negocio', $iva['alcance']['percepcion_iva_sufrida']);
        $this->assertSame('negocio', $iva['alcance']['retencion_iva_sufrida']);

        $this->assertSame(7, (int) $posicion['filtros']['punto_venta']);
        $this->assertSame($this->cuit_pv, (string) $posicion['filtros']['cuit']);
    }

    /**
     * CA5 — "Todos" (sin punto de venta): débito 2520, NC 105, saldo 1705 a pagar y
     * `debito_neto_punto_venta` null.
     *
     * @test
     */
    public function test_todos_los_puntos_de_venta_suman_el_negocio()
    {
        $this->sembrar_escenario_pv_junio();

        $iva = $this->posicion_pv(self::JUNIO + ['moneda' => 'consolidado'])['posicion_iva'];

        $this->assertEqualsWithDelta(2520, (float) $iva['iva_debito'], self::DELTA, 'PV 3 (2100) + PV 7 (420).');
        $this->assertEqualsWithDelta(105, (float) $iva['iva_notas_credito'], self::DELTA);
        $this->assertEqualsWithDelta(1705, (float) $iva['saldo'], self::DELTA, '2520 - 105 - 630 - 50 - 30.');
        $this->assertSame('a_pagar', $iva['tipo']);
        $this->assertArrayHasKey('debito_neto_punto_venta', $iva);
        $this->assertNull($iva['debito_neto_punto_venta'], 'Sin punto de venta no hay débito neto por punto de venta.');
    }

    /**
     * CA5 — Compatibilidad: sin ningún parámetro nuevo la respuesta es igual a Todos + Consolidado y
     * conserva todas las claves de hoy (la SPA vieja sigue andando).
     *
     * @test
     */
    public function test_sin_parametros_nuevos_es_igual_que_hoy()
    {
        $this->sembrar_escenario_pv_junio();

        $sin_parametros = $this->posicion_pv(self::JUNIO);
        $consolidado = $this->posicion_pv(self::JUNIO + ['moneda' => 'consolidado']);

        foreach (['iva_debito', 'iva_notas_credito', 'notas_credito_sin_medir', 'iva_credito', 'percepcion_iva_sufrida', 'retencion_iva_sufrida', 'saldo', 'tipo'] as $clave) {
            $this->assertArrayHasKey($clave, $sin_parametros['posicion_iva'], 'Se conserva la clave de hoy: '.$clave);
        }
        foreach (['posicion_iibb', 'pagos_a_cuenta_ganancias', 'otras_retenciones', 'desde', 'hasta'] as $clave) {
            $this->assertArrayHasKey($clave, $sin_parametros, 'Se conserva la clave de hoy: '.$clave);
        }

        $this->assertEqualsWithDelta(2520, (float) $sin_parametros['posicion_iva']['iva_debito'], self::DELTA);
        $this->assertEqualsWithDelta(1705, (float) $sin_parametros['posicion_iva']['saldo'], self::DELTA);
        $this->assertEquals($consolidado['posicion_iva'], $sin_parametros['posicion_iva'], 'Sin parámetros nuevos = Todos + Consolidado.');
        $this->assertArrayHasKey('filtros', $sin_parametros, 'La respuesta informa los filtros aplicados.');
        $this->assertSame('consolidado', $sin_parametros['filtros']['moneda'], 'Ausente la moneda se informa consolidado, que es lo que se ve hoy.');
    }

    /**
     * CA5 — Parámetros inválidos dan 422 con mensaje en castellano y el campo en `errors`
     * (`punto_venta=abc`, `cuit` que no son 11 dígitos, `moneda` desconocida). Hoy se ignoran y dan 200.
     *
     * @test
     */
    public function test_punto_venta_invalido_da_422()
    {
        $casos = [
            'punto_venta' => ['punto_venta' => 'abc'],
            'cuit'        => ['punto_venta' => 7, 'cuit' => '123'],
            'moneda'      => ['moneda' => 'euros'],
        ];

        foreach ($casos as $campo => $parametros) {

            $respuesta = $this->pedir_posicion_pv(self::JUNIO + $parametros);

            $this->assertSame(422, $respuesta->getStatusCode(), 'El parámetro inválido "'.$campo.'" tiene que dar 422. Cuerpo: '.substr($respuesta->getContent(), 0, 300));
            $this->assertNotEmpty($respuesta->json('message'), 'El 422 trae un mensaje en castellano.');
            $this->assertArrayHasKey($campo, $respuesta->json('errors'), 'El error nombra el campo "'.$campo.'".');
        }
    }

    // =========================================================================================
    // CA6 — moneda por operación
    // =========================================================================================

    /**
     * CA6 — Julio de 2031: venta en pesos (IVA 420), venta en USD (IVA 2100) y gasto en pesos (IVA 63).
     * Pesos → débito 420 / crédito 63; Dólares → 2100 / 0; Consolidado → 2520 / 63. `filtros.moneda`
     * refleja lo pedido. Hoy los tres dan lo mismo.
     *
     * @test
     */
    public function test_moneda_por_operacion()
    {
        $this->sembrar_escenario_pv_julio();

        $pesos = $this->posicion_pv(self::JULIO + ['moneda' => 'pesos']);
        $dolares = $this->posicion_pv(self::JULIO + ['moneda' => 'dolares']);
        $consolidado = $this->posicion_pv(self::JULIO + ['moneda' => 'consolidado']);

        $this->assertEqualsWithDelta(420, (float) $pesos['posicion_iva']['iva_debito'], self::DELTA, 'Pesos: sólo la venta en pesos.');
        $this->assertEqualsWithDelta(63, (float) $pesos['posicion_iva']['iva_credito'], self::DELTA);

        $this->assertEqualsWithDelta(2100, (float) $dolares['posicion_iva']['iva_debito'], self::DELTA, 'Dólares: sólo la venta en dólares.');
        $this->assertEqualsWithDelta(0, (float) $dolares['posicion_iva']['iva_credito'], self::DELTA, 'El gasto es en pesos.');

        $this->assertEqualsWithDelta(2520, (float) $consolidado['posicion_iva']['iva_debito'], self::DELTA);
        $this->assertEqualsWithDelta(63, (float) $consolidado['posicion_iva']['iva_credito'], self::DELTA);

        $this->assertSame('pesos', $pesos['filtros']['moneda']);
        $this->assertSame('dolares', $dolares['filtros']['moneda']);
        $this->assertSame('consolidado', $consolidado['filtros']['moneda']);
    }

    // =========================================================================================
    // CA7 — el drill-down cierra con la pantalla
    // =========================================================================================

    /**
     * CA7 — Con el escenario de CA5 el detalle de `iva_debito` con `punto_venta=7` totaliza 420 y la
     * suma de sus filas es 420; el de `iva_notas_credito`, 105. Hoy el punto de venta se ignora (2520).
     *
     * @test
     */
    public function test_el_detalle_respeta_el_punto_de_venta()
    {
        $this->sembrar_escenario_pv_junio();

        foreach ([['iva_debito', 420], ['iva_notas_credito', 105]] as $caso) {

            list($concepto, $esperado) = $caso;

            $respuesta = $this->getJson('api/reportes/detalle?'.http_build_query(self::JUNIO + [
                'concepto'    => $concepto,
                'punto_venta' => 7,
                'cuit'        => $this->cuit_pv,
                'moneda'      => 'consolidado',
            ]));
            $respuesta->assertStatus(200);

            $suma = 0.0;
            foreach ($respuesta->json('registros') as $registro) {
                $suma += (float) $registro['monto'];
            }

            $this->assertEqualsWithDelta($esperado, (float) $respuesta->json('total'), self::DELTA, $concepto.': el total del detalle es el del punto de venta 7.');
            $this->assertEqualsWithDelta($esperado, $suma, self::DELTA, $concepto.': la suma de las filas cierra con el total.');
        }
    }

    /**
     * CA7 — Con el escenario de CA6 el detalle de `iva_credito` en dólares no trae filas: el único
     * gasto es en pesos. Hoy el concepto ignora la moneda y lista el gasto.
     *
     * @test
     */
    public function test_el_detalle_de_credito_respeta_la_moneda()
    {
        $this->sembrar_escenario_pv_julio();

        $respuesta = $this->getJson('api/reportes/detalle?'.http_build_query(self::JULIO + [
            'concepto' => 'iva_credito',
            'moneda'   => 'dolares',
        ]));
        $respuesta->assertStatus(200);

        $this->assertCount(0, $respuesta->json('registros'), 'En dólares no hay compras ni gastos con IVA.');
        $this->assertEqualsWithDelta(0, (float) $respuesta->json('total'), self::DELTA);
    }

    // =========================================================================================
    // CA12 — lo facturado por punto de venta y por moneda
    // =========================================================================================

    /**
     * CA12 — Junio de 2031 con `importe_total`: PV 3 vende 12100 (IVA 2100), PV 7 vende 2420 (IVA 420)
     * y emite una NC de 605 (IVA 105). Con `punto_venta=7`: facturado 2420, NC 605, neto 1815. Con
     * Todos: 14520 / 605 / 13915. En julio, `moneda=pesos` sólo suma la venta en pesos (2420) y
     * `dolares` sólo la de USD (12100, ya en pesos como se declaró).
     *
     * @test
     */
    public function test_total_facturado_por_punto_de_venta_y_moneda()
    {
        $this->sembrar_escenario_pv_junio();
        $this->sembrar_escenario_pv_julio();

        $punto_7 = $this->posicion_pv(self::JUNIO + ['punto_venta' => 7, 'cuit' => $this->cuit_pv])['posicion_iva'];
        $todos = $this->posicion_pv(self::JUNIO)['posicion_iva'];
        $pesos = $this->posicion_pv(self::JULIO + ['moneda' => 'pesos'])['posicion_iva'];
        $dolares = $this->posicion_pv(self::JULIO + ['moneda' => 'dolares'])['posicion_iva'];

        foreach (['total_facturado', 'total_notas_credito', 'facturado_neto'] as $clave) {
            $this->assertArrayHasKey($clave, $punto_7, 'La posición de IVA tiene que informar '.$clave.'.');
        }

        $this->assertEqualsWithDelta(2420, (float) $punto_7['total_facturado'], self::DELTA);
        $this->assertEqualsWithDelta(605, (float) $punto_7['total_notas_credito'], self::DELTA);
        $this->assertEqualsWithDelta(1815, (float) $punto_7['facturado_neto'], self::DELTA);

        $this->assertEqualsWithDelta(14520, (float) $todos['total_facturado'], self::DELTA);
        $this->assertEqualsWithDelta(605, (float) $todos['total_notas_credito'], self::DELTA);
        $this->assertEqualsWithDelta(13915, (float) $todos['facturado_neto'], self::DELTA);

        $this->assertEqualsWithDelta(2420, (float) $pesos['total_facturado'], self::DELTA, 'Pesos: sólo la venta en pesos.');
        $this->assertEqualsWithDelta(12100, (float) $dolares['total_facturado'], self::DELTA, 'Dólares: sólo la venta en dólares.');
    }
}
