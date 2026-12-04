<?php

namespace Tests\Feature\UnidadesDeNegocio;

use App\Http\Controllers\Helpers\contabilidad\ContabilidadRepository;

/**
 * Unidades de negocio (c1), CA5 a CA9 - el tablero consolidado: ventas por unidad exactas, "sin unidad" que suma, el
 * consolidado de ventas brutas que coincide con ventas_brutas(), saldos de cajas por moneda, deuda de clientes consolidada y
 * validacion del periodo.
 *
 * Escenario base (plan §6): Fabrica 1.500.000 (05/11) + 490.000 (20/11) = 1.990.000; Local 530.000 (12/11); ruido que no
 * suma: venta del 31/10, venta no terminada y venta de otro dueño.
 *
 * @group unidades-de-negocio
 */
class Tablero_consolidado_Test extends UnidadesDeNegocioTestCase
{
    /** Tolerancia de un centavo. */
    const CENTAVO = 0.005;

    /**
     * CA5: ventas por unidad exactas, "sin unidad" en 0 y consolidado 2.520.000 igual a `ventas_brutas()` (lo que ve
     * ventas_brutas(); con notas de credito las netas son de 7_Ronda_2_Test); cada unidad leida por separado con el filtro de su sucursal da lo mismo.
     *
     * @test
     */
    public function test_tablero_exacto_2520000()
    {
        $e = $this->armar_escenario_base();

        $respuesta = $this->pedir_tablero();

        $respuesta->assertStatus(200);

        $tablero = $respuesta->json();

        $fabrica = $this->fila_de($tablero, 'Fábrica');
        $local = $this->fila_de($tablero, 'Local');

        $this->assertNotNull($fabrica, 'El tablero trae la unidad Fábrica.');
        $this->assertNotNull($local, 'El tablero trae la unidad Local.');

        $this->assertEqualsWithDelta(1990000, $fabrica['ventas'], self::CENTAVO);
        $this->assertEqualsWithDelta(530000, $local['ventas'], self::CENTAVO);
        $this->assertEqualsWithDelta(0, $tablero['sin_unidad']['ventas'], self::CENTAVO);
        $this->assertEqualsWithDelta(2520000, $tablero['consolidado']['ventas'], self::CENTAVO);

        $duenio = $this->usuario()->id;

        $this->assertEqualsWithDelta(
            ContabilidadRepository::ventas_brutas($duenio, self::NOV_DESDE, self::NOV_HASTA),
            $tablero['consolidado']['ventas'],
            self::CENTAVO,
            'El consolidado de ventas (brutas) es ventas_brutas() del mismo periodo; con notas de credito las "Ventas netas" se miden en 7_Ronda_2_Test.'
        );

        $this->assertEqualsWithDelta(1990000, ContabilidadRepository::ventas_brutas($duenio, self::NOV_DESDE, self::NOV_HASTA, ['address_id' => $e['fabrica']]), self::CENTAVO, 'Fábrica leída sola.');
        $this->assertEqualsWithDelta(530000, ContabilidadRepository::ventas_brutas($duenio, self::NOV_DESDE, self::NOV_HASTA, ['address_id' => $e['local']]), self::CENTAVO, 'Local leída sola.');
    }

    /**
     * CA6: una sucursal sin unidad ("Feria", 100.000) y una venta con `address_id` null (20.000) suman a "sin unidad"
     * (120.000) y al consolidado (2.640.000 = `ventas_brutas` sin filtro = suma de las filas). Tambien se mide el
     * metodo nuevo `ventas_brutas_por_sucursal()`: [address_id => total], con la clave 0 para las ventas sin sucursal.
     *
     * @test
     */
    public function test_sin_unidad_suma_2640000()
    {
        $e = $this->armar_escenario_base();

        $feria = $this->crear_sucursal('Feria');

        $this->insertar_venta($feria->id, 100000, '2026-11-18');
        $this->insertar_venta(null, 20000, '2026-11-19');

        $tablero = $this->pedir_tablero()->assertStatus(200)->json();

        $this->assertEqualsWithDelta(120000, $tablero['sin_unidad']['ventas'], self::CENTAVO);
        $this->assertEqualsWithDelta(2640000, $tablero['consolidado']['ventas'], self::CENTAVO);

        $suma = $tablero['sin_unidad']['ventas'];

        foreach ($tablero['unidades'] as $fila) {
            $suma += $fila['ventas'];
        }

        $this->assertEqualsWithDelta($suma, $tablero['consolidado']['ventas'], self::CENTAVO, 'El consolidado es la suma de las filas.');

        $duenio = $this->usuario()->id;

        $this->assertEqualsWithDelta(
            ContabilidadRepository::ventas_brutas($duenio, self::NOV_DESDE, self::NOV_HASTA),
            $tablero['consolidado']['ventas'],
            self::CENTAVO,
            'Y coincide con ventas_brutas sin filtro.'
        );

        $this->assertTrue(method_exists(ContabilidadRepository::class, 'ventas_brutas_por_sucursal'), 'Falta ContabilidadRepository::ventas_brutas_por_sucursal().');

        $por_sucursal = ContabilidadRepository::ventas_brutas_por_sucursal($duenio, self::NOV_DESDE, self::NOV_HASTA);

        $this->assertEqualsWithDelta(1990000, $por_sucursal[$e['fabrica']], self::CENTAVO);
        $this->assertEqualsWithDelta(530000, $por_sucursal[$e['local']], self::CENTAVO);
        $this->assertEqualsWithDelta(100000, $por_sucursal[$feria->id], self::CENTAVO);
        $this->assertEqualsWithDelta(20000, $por_sucursal[0], self::CENTAVO, 'La clave 0 junta las ventas sin sucursal.');
    }

    /**
     * CA7: saldos de cajas por unidad y moneda. Caja Fábrica (pesos) 350.000, Caja Dólares Fábrica (moneda 2) 1.000, Caja
     * Local 120.000 y una caja sin unidad 5.000 dan Fábrica 350000 / 1000, Local 120000 / 0, sin unidad 5000 / 0 y
     * consolidado 475000 / 1000.
     *
     * @test
     */
    public function test_saldos_de_cajas()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $caja_fabrica = $this->crear_caja_con_saldo('Caja Fábrica', 350000);
        $caja_dolares = $this->crear_caja_con_saldo('Caja Dólares Fábrica', 1000, 2);
        $caja_local = $this->crear_caja_con_saldo('Caja Local', 120000);
        $this->crear_caja_con_saldo('Caja sin unidad', 5000);

        $this->crear_unidad('Fábrica', [], [$caja_fabrica->id, $caja_dolares->id]);
        $this->crear_unidad('Local', [], [$caja_local->id]);

        $tablero = $this->pedir_tablero()->assertStatus(200)->json();

        $fabrica = $this->fila_de($tablero, 'Fábrica');
        $local = $this->fila_de($tablero, 'Local');

        $this->assertNotNull($fabrica);
        $this->assertNotNull($local);

        $this->assertEqualsWithDelta(350000, $fabrica['cajas_pesos'], self::CENTAVO);
        $this->assertEqualsWithDelta(1000, $fabrica['cajas_dolares'], self::CENTAVO);
        $this->assertEqualsWithDelta(120000, $local['cajas_pesos'], self::CENTAVO);
        $this->assertEqualsWithDelta(0, $local['cajas_dolares'], self::CENTAVO);
        $this->assertEqualsWithDelta(5000, $tablero['sin_unidad']['cajas_pesos'], self::CENTAVO);
        $this->assertEqualsWithDelta(0, $tablero['sin_unidad']['cajas_dolares'], self::CENTAVO);
        $this->assertEqualsWithDelta(475000, $tablero['consolidado']['cajas_pesos'], self::CENTAVO);
        $this->assertEqualsWithDelta(1000, $tablero['consolidado']['cajas_dolares'], self::CENTAVO);
    }

    /**
     * CA8: la deuda de clientes sale consolidada (dos clientes con 250.000 y 80.000 en pesos y uno con 300 en dolares;
     * la de otro dueño no entra); desde c3 las filas por unidad traen la deuda (aca 0: son saldos sin movimientos, 'Sin unidad').
     *
     * @test
     */
    public function test_deuda_consolidada()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $sucursal = $this->crear_sucursal('Depósito Fábrica');
        $this->crear_unidad('Fábrica', [$sucursal->id]);

        $this->crear_deuda_de_cliente(250000, 1);
        $this->crear_deuda_de_cliente(80000, 1);
        $this->crear_deuda_de_cliente(300, 2);

        $otro = $this->otro_duenio();
        $this->crear_deuda_de_cliente(999999, 1, $otro->id);

        $tablero = $this->pedir_tablero()->assertStatus(200)->json();

        $this->assertEqualsWithDelta(330000, $tablero['consolidado']['deuda_clientes_pesos'], self::CENTAVO);
        $this->assertEqualsWithDelta(300, $tablero['consolidado']['deuda_clientes_dolares'], self::CENTAVO);

        /*
         * CAMBIO DE ESPECIFICACION DE c3 (mision cuentas-por-unidad, CA13; declarado, no es ajustar para que pase): hasta c1 las
         * filas por unidad NO traian deuda ("llega en c3"). Ahora cada fila trae `deuda_clientes_pesos` y
         * `deuda_clientes_dolares`. Estos clientes tienen saldo sin movimientos (saldo anterior): no tienen unidad, asi que la
         * deuda cae toda en "Sin unidad", las filas de unidad dan 0 y el consolidado no cambia.
         */
        foreach ($tablero['unidades'] as $fila) {
            $this->assertArrayHasKey('deuda_clientes_pesos', $fila, 'Las filas por unidad traen la deuda de clientes (c3).');
            $this->assertArrayHasKey('deuda_clientes_dolares', $fila);
            $this->assertEqualsWithDelta(0, $fila['deuda_clientes_pesos'], self::CENTAVO, 'La deuda sin movimientos no es de ninguna unidad.');
            $this->assertEqualsWithDelta(0, $fila['deuda_clientes_dolares'], self::CENTAVO);
        }

        $this->assertEqualsWithDelta(330000, $tablero['sin_unidad']['deuda_clientes_pesos'], self::CENTAVO, 'Sin unidad: toda la deuda anterior.');
        $this->assertEqualsWithDelta(300, $tablero['sin_unidad']['deuda_clientes_dolares'], self::CENTAVO);
    }

    /**
     * CA9: periodo invalido. Desde posterior a hasta y mas de 366 dias dan 422 con el texto exacto.
     *
     * @test
     */
    public function test_periodo_invalido()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $invertido = $this->pedir_tablero('2026-12-01', '2026-11-01');

        $invertido->assertStatus(422);
        $this->assertSame(self::MSG_DESDE_MAYOR, $invertido->json('message'));

        $largo = $this->pedir_tablero('2025-01-01', '2026-11-30');

        $largo->assertStatus(422);
        $this->assertSame(self::MSG_MAS_DE_UN_ANIO, $largo->json('message'));

        /* Control: un año justo (366 dias) si se acepta. */
        $this->pedir_tablero('2026-01-01', '2026-12-31')->assertStatus(200);
    }
}
