<?php

namespace Tests\Feature\TransferenciasEntreUnidades;

use Illuminate\Support\Facades\DB;

/**
 * Transferencias entre unidades (c2), CA11 - sin la extensión `multiempresa` los nueve endpoints dan 403; los permisos separan
 * lectura, envío y recepción; y los clientes que no usan transferencias no pagan una sola consulta de más: ni el movimiento de
 * depósito de siempre ni Vender tocan las tablas ni la columna nuevas (con la extensión apagada y prendida), con control positivo.
 *
 * @group transferencias-entre-unidades
 */
class Sin_extension_permisos_y_rendimiento_Test extends TransferenciasTestCase
{
    /** Lo que ninguna sentencia de los flujos de siempre puede mencionar. */
    const PATRON_PROHIBIDO = 'deposit_movement_lines|deposit_movement_differences|transfer_status';

    /**
     * Los nueve endpoints del módulo para una transferencia dada.
     *
     * @param int $id
     * @param array $e  Escenario.
     * @return array  [[metodo, url, cuerpo], ...]
     */
    protected function los_nueve_endpoints($id, $e)
    {
        return [
            ['GET', 'api/unit-transfers', []],
            ['GET', 'api/unit-transfers/in-transit', []],
            ['POST', 'api/unit-transfers', $this->payload_pedido($e['a'], $e['b'], [[$e['cucurucho'], 10]])],
            ['GET', 'api/unit-transfers/'.$id, []],
            ['DELETE', 'api/unit-transfers/'.$id, []],
            ['POST', 'api/unit-transfers/'.$id.'/send', $this->payload_envio([[$e['cucurucho'], 10]])],
            ['POST', 'api/unit-transfers/'.$id.'/receive', ['notes' => '', 'lines' => []]],
            ['POST', 'api/unit-transfers/'.$id.'/reject', ['notes' => '']],
            ['POST', 'api/unit-transfers/'.$id.'/resolve-missing', ['line_id' => 1, 'kind' => 'llego', 'amount' => 1]],
        ];
    }

    /**
     * CA11: sin la extensión, los nueve endpoints contestan 403 (con un id que existe, para que el 403 no sea un 404) y no escriben.
     *
     * @test
     */
    public function test_403_sin_extension()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->crear_pedido($e, [[$e['cucurucho'], 10]]);

        $this->quitar_extension_multiempresa();

        $foto = $this->foto_de_conteos();

        $endpoints = $this->los_nueve_endpoints($id, $e);

        $this->assertCount(9, $endpoints);

        foreach ($endpoints as $endpoint) {

            $respuesta = $this->json($endpoint[0], $endpoint[1], $endpoint[2]);

            $this->assertSame(403, $respuesta->getStatusCode(), $endpoint[0].' '.$endpoint[1].' sin la extensión tiene que dar 403 (dio '.$respuesta->getStatusCode().').');
        }

        $this->assertEquals($foto, $this->foto_de_conteos(), 'Los 403 no escriben nada.');
        $this->assertSame('pedido', $this->transferencia($id)->transfer_status);
    }

    /**
     * CA11: con la extensión, un empleado sin permisos recibe 403 en la lectura; con `unidades_transferencias.index` lee (200) pero
     * crear, enviar y recibir son 403; con `.enviar` y sin `.recibir` crea (201) y envía (200) pero recibir, rechazar y resolver son 403.
     *
     * @test
     */
    public function test_permisos_de_empleado()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $pedido = $this->crear_pedido($e, [[$e['cucurucho'], 10]]);

        /* Sin ningún permiso. */
        $this->actuar_como($this->crear_empleado([]));

        $this->assertSame(403, $this->getJson('api/unit-transfers')->getStatusCode(), 'Sin permisos, el listado es 403.');

        /* Sólo lectura. */
        $this->actuar_como($this->crear_empleado(['unidades_transferencias.index']));

        $this->getJson('api/unit-transfers')->assertStatus(200);

        $foto = $this->foto_de_conteos();

        $escrituras = [
            ['POST', 'api/unit-transfers', $this->payload_pedido($e['a'], $e['b'], [[$e['cucurucho'], 10]])],
            ['POST', 'api/unit-transfers/'.$pedido.'/send', $this->payload_envio([[$e['cucurucho'], 10]])],
            ['POST', 'api/unit-transfers/'.$pedido.'/receive', ['notes' => '', 'lines' => []]],
        ];

        foreach ($escrituras as $escritura) {

            $respuesta = $this->json($escritura[0], $escritura[1], $escritura[2]);

            $this->assertSame(403, $respuesta->getStatusCode(), $escritura[0].' '.$escritura[1].' sin `.enviar` ni `.recibir` tiene que dar 403 (dio '.$respuesta->getStatusCode().').');
        }

        $this->assertEquals($foto, $this->foto_de_conteos(), 'Los 403 no escriben.');

        /* Puede enviar, no recibir. */
        $this->actuar_como($this->crear_empleado(['unidades_transferencias.index', 'unidades_transferencias.enviar']));

        $creada = $this->postJson('api/unit-transfers', $this->payload_pedido($e['a'], $e['b'], [[$e['cucurucho'], 10]]));
        $creada->assertStatus(201);

        $id = (int) $creada->json('model.id');

        $this->enviar($id, [[$e['cucurucho'], 10]])->assertStatus(200);

        $recibir = [
            ['POST', 'api/unit-transfers/'.$id.'/receive', $this->payload_recepcion($id)],
            ['POST', 'api/unit-transfers/'.$id.'/reject', ['notes' => '']],
            ['POST', 'api/unit-transfers/'.$id.'/resolve-missing', ['line_id' => $this->lineas_de($id)[0]->id, 'kind' => 'llego', 'amount' => 1]],
        ];

        foreach ($recibir as $accion) {

            $respuesta = $this->json($accion[0], $accion[1], $accion[2]);

            $this->assertSame(403, $respuesta->getStatusCode(), $accion[0].' '.$accion[1].' sin `.recibir` tiene que dar 403 (dio '.$respuesta->getStatusCode().').');
        }

        $this->assertSame('en_transito', $this->transferencia($id)->transfer_status, 'Sin `.recibir` la transferencia sigue en camino.');

        /* Con `.recibir` recibe. */
        $this->actuar_como($this->crear_empleado(['unidades_transferencias.index', 'unidades_transferencias.recibir']));

        $this->recibir($id)->assertStatus(200);

        $this->assertSame('recibido', $this->transferencia($id)->transfer_status);
    }

    /**
     * Una pasada de lo que hacen los clientes sin transferencias: crear un movimiento de depósito, moverlo y vender de contado.
     * Devuelve las sentencias SQL ejecutadas.
     *
     * @param array $e  Escenario (sólo se usan los depósitos).
     * @return array
     */
    protected function sql_de_movimiento_y_venta($e)
    {
        $articulo = $this->articulo_con_stock('zz Articulo del movimiento', [$e['id_a'] => 50]);
        $caja = $this->crear_caja_abierta('Mostrador sin transferencias');

        return $this->sql_de(function () use ($e, $articulo, $caja) {

            $creado = $this->postJson('api/deposit-movement', [
                'from_address_id'            => $e['id_a'],
                'to_address_id'              => $e['id_b'],
                'deposit_movement_status_id' => DB::table('deposit_movement_statuses')->whereNull('user_id')->where('name', 'En proceso')->value('id'),
                'employee_id'                => null,
                'recibido_at'                => null,
                'notes'                      => 'zz movimiento sin transferencias',
                'articles'                   => [['id' => $articulo->id, 'pivot' => ['amount' => 5, 'article_variant_id' => null]]],
            ]);

            $creado->assertStatus(201);

            $this->postJson('api/deposit-movement/'.$creado->json('model.id').'/move-stock')->assertStatus(200);

            $this->venta_de_contado($articulo, 1, 100, $caja);
        });
    }

    /**
     * CA11 (extensión apagada): ni el movimiento de depósito ni la venta ejecutan una sentencia con las tablas o la columna nuevas.
     *
     * @test
     */
    public function test_cero_sql_sin_extension()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $this->quitar_extension_multiempresa();

        $consultas = $this->sql_de_movimiento_y_venta($e);

        $this->assertGreaterThan(20, count($consultas), 'El listener tiene que haber visto las consultas del movimiento y de la venta.');
        $this->assertCount(0, $this->sentencias_que_tocan($consultas, self::PATRON_PROHIBIDO), 'Sin la extensión, ni el movimiento ni Vender tocan lo de transferencias.');
    }

    /**
     * CA11 (extensión prendida): tampoco. Un movimiento común no consulta nada de transferencias.
     *
     * @test
     */
    public function test_cero_sql_con_extension()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $consultas = $this->sql_de_movimiento_y_venta($e);

        $this->assertGreaterThan(20, count($consultas));
        $this->assertCount(0, $this->sentencias_que_tocan($consultas, self::PATRON_PROHIBIDO), 'Con la extensión prendida, el movimiento común y Vender tampoco tocan lo de transferencias.');
    }

    /**
     * CA11 (control positivo): el mismo listener SÍ ve las tablas nuevas en `POST …/send`; sin esto los dos tests anteriores podrían
     * pasar por vacío.
     *
     * @test
     */
    public function test_control_positivo()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->crear_pedido($e);

        $consultas = $this->sql_de(function () use ($id, $e) {
            $this->enviar($id, [[$e['chocolate'], 100, [[$e['l1'], 100]]], [$e['cucurucho'], 150]], 'Se enviaron 150')->assertStatus(200);
        });

        $this->assertGreaterThan(0, count($this->sentencias_que_tocan($consultas, 'deposit_movement_lines')), 'El envío SÍ ejecuta SQL de deposit_movement_lines.');
        $this->assertGreaterThan(0, count($this->sentencias_que_tocan($consultas, 'transfer_status')), 'Y de transfer_status.');
    }
}
