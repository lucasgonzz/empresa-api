<?php

namespace Tests\Feature\TransferenciasEntreUnidades;

use App\Http\Controllers\Helpers\address\SucursalVigenteHelper;
use App\Models\Article;
use Illuminate\Support\Facades\DB;

/**
 * Transferencias entre unidades (c2), CA8 - cada regla de negocio contesta 422 con su texto exacto y sin escribir nada; todo id de
 * otro dueño es 404 "No se encontró la transferencia.".
 *
 * @group transferencias-entre-unidades
 */
class Validaciones_y_tenencia_Test extends TransferenciasTestCase
{
    /**
     * Verifica un 422 con su mensaje.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @param string $mensaje
     * @param string $contexto
     * @return void
     */
    protected function assert_422($respuesta, $mensaje, $contexto = '')
    {
        $this->assertSame(422, $respuesta->getStatusCode(), $contexto.' tiene que dar 422 (dio '.$respuesta->getStatusCode().').');
        $this->assertSame($mensaje, $respuesta->json('message'), $contexto.': texto del mensaje.');
    }

    /**
     * CA8: origen = destino.
     *
     * @test
     */
    public function test_origen_igual_destino()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $this->assert_422($this->pedir($e, null, ['to_address_id' => $e['id_a']]), self::MSG_ORIGEN_IGUAL_DESTINO, 'Crear con origen = destino');
    }

    /**
     * CA8: un depósito de otro dueño o eliminado (de origen o de destino) da el mismo texto.
     *
     * @test
     */
    public function test_deposito_ajeno_o_eliminado()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $otro = $this->otro_duenio();
        $ajeno = $this->crear_sucursal('Depósito de otro dueño', $otro->id);

        $this->assert_422($this->pedir($e, null, ['to_address_id' => $ajeno->id]), self::MSG_DEPOSITO_AJENO, 'Destino de otro dueño');
        $this->assert_422($this->pedir($e, null, ['from_address_id' => $ajeno->id]), self::MSG_DEPOSITO_AJENO, 'Origen de otro dueño');

        $borrada = $this->crear_sucursal('Depósito que se elimina');

        DB::table('addresses')->where('id', $borrada->id)->delete();
        SucursalVigenteHelper::olvidar();

        $this->assert_422($this->pedir($e, null, ['to_address_id' => $borrada->id]), self::MSG_DEPOSITO_AJENO, 'Destino eliminado');
        $this->assert_422($this->pedir($e, null, ['from_address_id' => $borrada->id]), self::MSG_DEPOSITO_AJENO, 'Origen eliminado');
    }

    /**
     * CA8: sin artículos, o todos con cantidad 0.
     *
     * @test
     */
    public function test_sin_articulos_o_todos_en_cero()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $this->assert_422($this->pedir($e, [], ['articles' => []]), self::MSG_SIN_ARTICULOS, 'Sin artículos');
        $this->assert_422($this->pedir($e, [[$e['chocolate'], 0], [$e['cucurucho'], 0]]), self::MSG_SIN_ARTICULOS, 'Todos en 0');
    }

    /**
     * CA8: un artículo de otro dueño.
     *
     * @test
     */
    public function test_articulo_de_otro_duenio()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $otro = $this->otro_duenio();
        $ajeno = Article::create(['name' => 'Articulo de otro dueño', 'user_id' => $otro->id, 'cost' => 10, 'stock' => 0]);

        $this->assert_422($this->pedir($e, [[$e['cucurucho'], 10], [$ajeno, 5]]), self::MSG_ARTICULO_AJENO, 'Artículo de otro dueño');
    }

    /**
     * CA8: enviar dos veces la misma transferencia.
     *
     * @test
     */
    public function test_enviar_dos_veces()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->assert_422($this->enviar($id, [[$e['cucurucho'], 10]]), self::MSG_YA_ENVIADA, 'Segundo envío');
    }

    /**
     * CA8: lotes que no suman lo que se va a enviar.
     *
     * @test
     */
    public function test_lotes_que_no_suman()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->crear_pedido($e);

        $this->assert_422(
            $this->enviar($id, [[$e['chocolate'], 100, [[$e['l1'], 90]]]]),
            'En «Base helado chocolate» los lotes suman 90 y vas a enviar 100.',
            'Lotes que suman 90 para 100'
        );
    }

    /**
     * CA8: un lote que no es del artículo (de otro artículo del mismo dueño, o de otro dueño) da el mismo texto.
     *
     * @test
     */
    public function test_lote_ajeno()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->crear_pedido($e);

        $mensaje = 'El lote elegido no es de «Base helado chocolate».';

        /* Un lote de otro artículo del mismo dueño. */
        $lote_de_otro_articulo = $this->sembrar_lote($e['cucurucho'], 'X1', '2027-06-01', [$e['id_a'] => 0]);

        $this->assert_422($this->enviar($id, [[$e['chocolate'], 100, [[$lote_de_otro_articulo, 100]]]]), $mensaje, 'Lote de otro artículo');

        /* Un lote de otro dueño (aunque apunte a un artículo del dueño: todo find se cruza con el dueño). */
        $otro = $this->otro_duenio();
        $lote_de_otro_duenio = $this->sembrar_lote($e['chocolate'], 'AJENO', '2027-06-01', [], $otro->id);

        $this->assert_422($this->enviar($id, [[$e['chocolate'], 100, [[$lote_de_otro_duenio, 100]]]]), $mensaje, 'Lote de otro dueño');
    }

    /**
     * CA8: un artículo que no estaba en el pedido.
     *
     * @test
     */
    public function test_articulo_que_no_estaba_en_el_pedido()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->crear_pedido($e, [[$e['chocolate'], 100]]);

        $this->assert_422(
            $this->enviar($id, [[$e['chocolate'], 10], [$e['cucurucho'], 5]]),
            '«Cucurucho» no está en el pedido.',
            'Artículo fuera del pedido'
        );
    }

    /**
     * CA8: recibir un pedido (sin enviar).
     *
     * @test
     */
    public function test_recibir_antes_de_enviar()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->crear_pedido($e);

        $this->assert_422($this->recibir($id), self::MSG_PRIMERO_ENVIAR, 'Recibir un pedido');
    }

    /**
     * CA8: falta una línea en el payload de la recepción.
     *
     * @test
     */
    public function test_falta_una_linea_en_la_recepcion()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $payload = $this->payload_recepcion($id);

        $payload['lines'] = array_values(array_filter($payload['lines'], function ($linea) use ($e, $id) {
            return (int) $linea['line_id'] === (int) $this->linea_de($id, $e['chocolate'], $e['l1'])->id;
        }));

        $this->assertCount(1, $payload['lines'], 'Precondición: el payload lleva sólo la línea de chocolate.');

        $this->assert_422($this->postJson('api/unit-transfers/'.$id.'/receive', $payload), 'Falta indicar cuánto llegó de «Cucurucho».', 'Falta la línea de cucurucho');
    }

    /**
     * CA8: cantidad recibida negativa.
     *
     * @test
     */
    public function test_recibido_negativo()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->assert_422($this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [-1, 'merma']]), self::MSG_NEGATIVA, 'Recibido -1');
    }

    /**
     * CA8: una diferencia sin destino, o con un destino inválido.
     *
     * @test
     */
    public function test_diferencia_sin_destino_valido()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $mensaje = 'Elegí qué pasa con la diferencia de «Base helado chocolate» (lote L1): queda como faltante, es merma o vuelve al origen.';

        $this->assert_422($this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95]]), $mensaje, 'Diferencia sin destino');
        $this->assert_422($this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95, 'regalo']]), $mensaje, 'Diferencia con destino inválido');
    }

    /**
     * CA8: un id de otro dueño es 404 en los seis endpoints que reciben id, y no se toca la transferencia ajena.
     *
     * @test
     */
    public function test_id_de_otro_duenio_es_404()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $ajena = $this->transferencia_de_otro_duenio();
        $id = $ajena['id'];

        $this->assertTrue(DB::table('deposit_movements')->where('id', $id)->exists(), 'Precondición: la transferencia ajena existe.');

        $pedidos = [
            ['GET', 'api/unit-transfers/'.$id, []],
            ['DELETE', 'api/unit-transfers/'.$id, []],
            ['POST', 'api/unit-transfers/'.$id.'/send', $this->payload_envio([[$ajena['articulo'], 5]])],
            ['POST', 'api/unit-transfers/'.$id.'/receive', ['notes' => '', 'lines' => []]],
            ['POST', 'api/unit-transfers/'.$id.'/reject', ['notes' => '']],
            ['POST', 'api/unit-transfers/'.$id.'/resolve-missing', ['line_id' => 1, 'kind' => 'llego', 'amount' => 1]],
        ];

        foreach ($pedidos as $pedido) {

            $respuesta = $this->json($pedido[0], $pedido[1], $pedido[2]);

            $this->assertSame(404, $respuesta->getStatusCode(), $pedido[0].' '.$pedido[1].' con id de otro dueño tiene que dar 404.');
            $this->assertSame(self::MSG_NO_ENCONTRADA, $respuesta->json('message'), $pedido[0].' '.$pedido[1].': texto del 404.');
        }

        $this->assertSame('pedido', $this->transferencia($id)->transfer_status, 'La transferencia ajena no se tocó.');
    }

    /**
     * CA8: el depósito de destino se eliminó después de enviar: `receive` da 422 con la salida explícita (rechazar), y rechazar
     * funciona: lo enviado vuelve al origen.
     *
     * @test
     */
    public function test_destino_eliminado_despues_de_enviar()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        DB::table('addresses')->where('id', $e['id_b'])->delete();
        SucursalVigenteHelper::olvidar();

        $foto = $this->foto_de_conteos();

        $this->assert_422($this->recibir($id), self::MSG_DESTINO_ELIMINADO, 'Recibir en un destino eliminado');
        $this->assertEquals($foto, $this->foto_de_conteos(), 'El 422 no escribe nada.');
        $this->assertSame('en_transito', $this->transferencia($id)->transfer_status);

        $this->postJson('api/unit-transfers/'.$id.'/reject', ['notes' => ''])->assertStatus(200);

        $this->assertSame('rechazado', $this->transferencia($id)->transfer_status);
        $this->assertEquals(170.0, $this->stock_o_cero($e['chocolate'], $e['id_a']), 'Rechazar devuelve lo enviado al origen.');
    }

    /**
     * CA8: ningún 422 escribe nada: misma cantidad de filas en `deposit_movements`, líneas, diferencias y `stock_movements` (y
     * mismo stock) antes y después de una tanda de pedidos inválidos.
     *
     * @test
     */
    public function test_no_escribe_nada()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $pedido = $this->crear_pedido($e, [[$e['chocolate'], 100]]);
        $otro = $this->otro_duenio();
        $ajeno = Article::create(['name' => 'Articulo ajeno de la tanda', 'user_id' => $otro->id, 'cost' => 10, 'stock' => 0]);

        $foto = $this->foto_de_conteos();

        $invalidos = [
            $this->pedir($e, null, ['to_address_id' => $e['id_a']]),
            $this->pedir($e, [], ['articles' => []]),
            $this->pedir($e, [[$e['cucurucho'], 10], [$ajeno, 5]]),
            $this->enviar($pedido, [[$e['chocolate'], 100, [[$e['l1'], 90]]]]),
            $this->enviar($pedido, [[$e['chocolate'], 10], [$e['cucurucho'], 5]]),
            $this->recibir($pedido),
        ];

        foreach ($invalidos as $indice => $respuesta) {
            $this->assertSame(422, $respuesta->getStatusCode(), 'El pedido inválido #'.$indice.' tiene que dar 422 (dio '.$respuesta->getStatusCode().').');
        }

        $this->assertEquals($foto, $this->foto_de_conteos(), 'Ningún 422 escribe filas ni mueve stock.');
        $this->assertEquals(170.0, $this->stock_o_cero($e['chocolate'], $e['id_a']));
        $this->assertSame('pedido', $this->transferencia($pedido)->transfer_status);
    }
}
