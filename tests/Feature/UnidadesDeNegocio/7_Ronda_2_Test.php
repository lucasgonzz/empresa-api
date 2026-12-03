<?php

namespace Tests\Feature\UnidadesDeNegocio;

use App\Http\Controllers\Helpers\contabilidad\EstadoResultadosHelper;
use Illuminate\Support\Facades\DB;

/**
 * Unidades de negocio (c1), ronda 2 - dos hallazgos de la revision:
 *
 *  1. Una sucursal que pasa a una unidad se lleva sus cajas y puntos de venta (los que tienen `address_id` = la
 *     sucursal); lo que alguien asigno a una tercera unidad se respeta. Sin esto Vender quedaba sin cajas ni punto de
 *     venta para la sucursal movida.
 *  2. El total del tablero se explica contra Reportes: por unidad van "Ventas brutas"; el consolidado resta las notas de
 *     credito y sus `ventas_netas` son IGUALES al renglon "Ventas netas" del Estado de Resultados.
 *
 * Contrato nuevo del tablero: `consolidado.notas_credito` y `consolidado.ventas_netas` (`consolidado.ventas` sigue siendo
 * la suma de las ventas brutas de las filas).
 *
 * @group unidades-de-negocio
 */
class Ronda_2_Test extends UnidadesDeNegocioTestCase
{
    /** Tolerancia de un centavo. */
    const CENTAVO = 0.005;

    /**
     * Le pone una sucursal a una caja o a un punto de venta (las columnas `address_id` de los armadores no se cargan al crear).
     *
     * @param string $tabla  cajas | afip_information.
     * @param int $id
     * @param int $address_id
     * @return void
     */
    protected function asignar_sucursal($tabla, $id, $address_id)
    {
        DB::table($tabla)->where('id', $id)->update(['address_id' => $address_id]);
    }

    /**
     * Ronda 2 (1): tildar SOLA una sucursal al crear una unidad arrastra sus cajas y puntos de venta; una caja sin
     * sucursal (o de otra sucursal) no se mueve.
     *
     * @test
     */
    public function test_sucursal_tildada_sola_arrastra_sus_cajas_y_pv()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $sucursal = $this->crear_sucursal('Local Centro');
        $otra = $this->crear_sucursal('Otra sucursal');
        $caja = $this->crear_caja_con_saldo('Caja de Local Centro', 0);
        $caja_de_otra = $this->crear_caja_con_saldo('Caja de la otra', 0);
        $caja_suelta = $this->crear_caja_con_saldo('Caja sin sucursal', 0);
        $pv = $this->crear_punto_de_venta(3);

        $this->asignar_sucursal('cajas', $caja->id, $sucursal->id);
        $this->asignar_sucursal('cajas', $caja_de_otra->id, $otra->id);
        $this->asignar_sucursal('afip_information', $pv->id, $sucursal->id);

        $principal = (int) $this->getJson('api/business-units')->assertStatus(200)->json('models.0.id');

        $local = $this->postJson('api/business-units', $this->cuerpo_de_unidad('Local', [$sucursal->id]));

        $local->assertStatus(201);

        $id_local = (int) $local->json('model.id');

        $this->assertSame($id_local, $this->unidad_de('addresses', $sucursal->id));
        $this->assertSame($id_local, $this->unidad_de('cajas', $caja->id), 'La caja de la sucursal se mueve con ella.');
        $this->assertSame($id_local, $this->unidad_de('afip_information', $pv->id), 'El punto de venta de la sucursal se mueve con ella.');
        $this->assertSame([$caja->id], $this->ordenados($local->json('model.caja_ids')), 'La respuesta ya trae la caja arrastrada.');
        $this->assertSame($principal, $this->unidad_de('cajas', $caja_de_otra->id), 'La caja de otra sucursal no se mueve.');
        $this->assertSame($principal, $this->unidad_de('cajas', $caja_suelta->id), 'La caja sin sucursal no se mueve.');
    }

    /**
     * Ronda 2 (1): lo que alguien asigno explicitamente a OTRA unidad gana: una caja de la sucursal que ya esta en una
     * tercera unidad no se arrastra.
     *
     * @test
     */
    public function test_caja_explicita_a_otra_unidad_se_respeta()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $sucursal = $this->crear_sucursal('Local Centro');
        $caja = $this->crear_caja_con_saldo('Caja que acompaña', 0);
        $caja_elegida = $this->crear_caja_con_saldo('Caja de la Fábrica', 0);

        $this->asignar_sucursal('cajas', $caja->id, $sucursal->id);
        $this->asignar_sucursal('cajas', $caja_elegida->id, $sucursal->id);

        $this->getJson('api/business-units')->assertStatus(200);

        $fabrica = $this->crear_unidad('Fábrica', [], [$caja_elegida->id]);

        $local = $this->crear_unidad('Local', [$sucursal->id]);

        $this->assertSame((int) $local['id'], $this->unidad_de('cajas', $caja->id), 'La caja que estaba con la sucursal se mueve.');
        $this->assertSame((int) $fabrica['id'], $this->unidad_de('cajas', $caja_elegida->id), 'La caja asignada a otra unidad se respeta.');
    }

    /**
     * Ronda 2 (1): editar una unidad sin cambiar sus sucursales no arrastra nada de nuevo (sacar una caja a mano se respeta).
     *
     * @test
     */
    public function test_sacar_una_caja_a_mano_de_una_sucursal_que_se_queda_se_respeta()
    {
        $this->dar_extension_multiempresa();
        $this->assert_esquema();

        $sucursal = $this->crear_sucursal('Local Centro');
        $caja = $this->crear_caja_con_saldo('Caja de Local Centro', 0);

        $this->asignar_sucursal('cajas', $caja->id, $sucursal->id);

        $this->getJson('api/business-units')->assertStatus(200);

        $local = $this->crear_unidad('Local', [$sucursal->id]);

        $this->assertSame((int) $local['id'], $this->unidad_de('cajas', $caja->id), 'Precondicion: la caja se movio con la sucursal.');

        $this->putJson('api/business-units/'.$local['id'], $this->cuerpo_de_unidad('Local', [$sucursal->id]))->assertStatus(200);

        $this->assertNull($this->unidad_de('cajas', $caja->id), 'La sucursal no cambio de unidad: la caja que no viene en la lista queda sin unidad.');
    }

    /**
     * Ronda 2 (2): con una nota de credito de 50.000 en el periodo, las ventas brutas siguen en 2.520.000, las notas de
     * credito son 50.000 y las ventas netas 2.470.000, IGUALES al renglon "Ventas netas" del Estado de Resultados.
     *
     * @test
     */
    public function test_consolidado_con_nota_de_credito_es_las_ventas_netas_de_reportes()
    {
        $this->armar_escenario_base();

        DB::table('current_acounts')->insert([
            'user_id'    => $this->usuario()->id,
            'status'     => 'nota_credito',
            'haber'      => 50000,
            'moneda_id'  => 1,
            'created_at' => '2026-11-20 15:00:00',
            'updated_at' => '2026-11-20 15:00:00',
        ]);

        $tablero = $this->pedir_tablero()->assertStatus(200)->json();

        $this->assertEqualsWithDelta(2520000, $tablero['consolidado']['ventas'], self::CENTAVO, 'Las filas siguen siendo ventas brutas.');
        $this->assertEqualsWithDelta(50000, $tablero['consolidado']['notas_credito'], self::CENTAVO);
        $this->assertEqualsWithDelta(2470000, $tablero['consolidado']['ventas_netas'], self::CENTAVO);

        $estado = EstadoResultadosHelper::estado_resultados($this->usuario()->id, self::NOV_DESDE, self::NOV_HASTA, 'pesos');

        $this->assertEqualsWithDelta($estado['ventas_netas'], $tablero['consolidado']['ventas_netas'], self::CENTAVO, 'Es el mismo numero que "Ventas netas" del Estado de Resultados.');
    }
}
