<?php

namespace Tests\Feature\TransferenciasEntreUnidades;

use App\Http\Controllers\Helpers\unit_transfers\UnitTransferNoteData;
use App\Models\DepositMovement;
use Illuminate\Support\Facades\DB;

/**
 * Transferencias entre unidades (c2), ronda 2 - lo que encontraron los revisores:
 *  - un lote sin saldo en el origen no se envia (ni se descuenta como sobrante): 422 con el texto de los remitos;
 *  - un envio no repite el mismo articulo en dos renglones;
 *  - la conciliacion contable no consulta la tabla de diferencias a quien no tiene `multiempresa`;
 *  - un articulo con variantes se pide siempre por variante (el payload que manda la SPA);
 *  - el remito de recepcion muestra lo recibido al recibir y no cambia al resolver un faltante.
 *
 * @group transferencias-entre-unidades
 */
class Ronda_2_Test extends TransferenciasTestCase
{
    /**
     * C1: enviar mas de lo que el lote elegido tiene en el origen da 422 con el texto de los remitos y no mueve nada.
     *
     * @test
     */
    public function test_lote_sin_saldo_al_enviar()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->crear_pedido($e, [[$e['chocolate'], 130]]);
        $foto = $this->foto_de_conteos();

        $respuesta = $this->enviar($id, [[$e['chocolate'], 130, [[$e['l1'], 130]]]]);

        $this->assertSame(422, $respuesta->getStatusCode());
        $this->assertSame('El lote L1 tiene 120 en el depósito y el renglón pide 130.', $respuesta->json('message'));
        $this->assertEquals($foto, $this->foto_de_conteos(), 'El 422 no mueve ni escribe nada.');
        $this->assertSame('pedido', $this->transferencia($id)->transfer_status);
        $this->assertEquals(0.0, $this->saldo($e['l1'], $e['id_a']) - 120.0, 'L1 sigue con 120.');
    }

    /**
     * C1: un sobrante en la recepcion se descuenta del lote del renglon; si el origen no tiene tanto en ese lote, 422 y nada
     * cambia. Con saldo alcanza (L1 queda con 20 tras enviar 100: un sobrante de 15 pasa y deja 5).
     *
     * @test
     */
    public function test_sobrante_sin_saldo_de_lote()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->assertEquals(20.0, $this->saldo($e['l1'], $e['id_a']), 'Precondición: L1 tiene 20 en el origen.');

        $foto = $this->foto_de_conteos();

        $respuesta = $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [150]]);

        $this->assertSame(422, $respuesta->getStatusCode());
        $this->assertSame('El lote L1 tiene 20 en el depósito y el renglón pide 50.', $respuesta->json('message'));
        $this->assertEquals($foto, $this->foto_de_conteos(), 'El 422 no escribe nada.');
        $this->assertSame('en_transito', $this->transferencia($id)->transfer_status);

        $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [115]])->assertStatus(200);

        $this->assertEquals(5.0, $this->saldo($e['l1'], $e['id_a']), 'Con saldo, el sobrante de 15 sale de L1.');
        $this->assertEquals(115.0, $this->stock_o_cero($e['chocolate'], $e['id_b']));
    }

    /**
     * C2: el mismo artículo en dos renglones del envío es un 422 (los repetidos esquivaban el control de saldo).
     *
     * @test
     */
    public function test_renglones_repetidos_en_el_envio()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->crear_pedido($e, [[$e['cucurucho'], 200]]);
        $foto = $this->foto_de_conteos();

        $respuesta = $this->enviar($id, [[$e['cucurucho'], 100], [$e['cucurucho'], 100]]);

        $this->assertSame(422, $respuesta->getStatusCode());
        $this->assertSame('«Cucurucho» está repetido en el envío: dejá un solo renglón.', $respuesta->json('message'));
        $this->assertEquals($foto, $this->foto_de_conteos(), 'El 422 no escribe nada.');
    }

    /**
     * Sentencias SQL que corre la conciliacion contable de un dueño.
     *
     * @return array
     */
    protected function sql_de_la_conciliacion()
    {
        return $this->sql_de(function () {
            $this->conciliar('2027-01-01');
        });
    }

    /**
     * B1: un dueño con contabilidad y SIN `multiempresa` no consulta la tabla de diferencias al conciliar; con `multiempresa` sí
     * (control positivo, para que lo primero no pase por vacío).
     *
     * @test
     */
    public function test_conciliacion_sin_multiempresa_no_consulta_la_tabla()
    {
        $this->assert_esquema_transferencias();

        $this->quitar_extension_multiempresa();
        $this->activar_contabilidad();

        $sin = $this->sql_de_la_conciliacion();

        $this->assertGreaterThan(5, count($sin), 'El listener tiene que haber visto las consultas de la conciliación.');
        $this->assertCount(0, $this->sentencias_que_tocan($sin, 'deposit_movement_differences'), 'Sin multiempresa, la conciliación no toca la tabla.');

        $this->dar_extension_multiempresa();

        $con = $this->sql_de_la_conciliacion();

        $this->assertGreaterThan(0, count($this->sentencias_que_tocan($con, 'deposit_movement_differences')), 'Con multiempresa, la conciliación sí consulta la tabla.');
    }

    /**
     * A1: un artículo con variantes sin variante en el pedido (el payload de la SPA) es 422; con variante, el envío y la recepción
     * mueven el stock de la variante.
     *
     * @test
     */
    public function test_articulo_con_variantes_se_pide_por_variante()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        list($remera, $variante) = $this->articulo_con_variante('Remera con talles', $e['id_a'], 10);

        $foto = $this->foto_de_conteos();

        $sin_variante = $this->postJson('api/unit-transfers', $this->payload_pedido($e['a'], $e['b'], [[$remera, 4]]));

        $this->assertSame(422, $sin_variante->getStatusCode());
        $this->assertSame('Elegí la variante de «Remera con talles».', $sin_variante->json('message'));
        $this->assertEquals($foto, $this->foto_de_conteos(), 'El 422 no escribe nada.');

        $id = $this->crear_pedido($e, [[$remera, 4, $variante->id]]);

        $this->enviar($id, [[$remera, 4, [], $variante->id]])->assertStatus(200);

        $this->assertEquals(6.0, $this->stock_de_variante($variante, $e['id_a']), 'Salió de la variante en el origen.');

        $this->recibir($id)->assertStatus(200);

        $this->assertEquals(4.0, $this->stock_de_variante($variante, $e['id_b']), 'Entró a la variante en el destino.');
    }

    /**
     * A2: el remito de recepción muestra lo recibido AL RECIBIR: recibir 95 de 100 (faltante) y resolver 3 como "llegó" no lo cambia
     * (sigue 95 / diferencia 5); la resolución se ve en el detalle.
     *
     * @test
     */
    public function test_remito_de_recepcion_no_cambia_al_resolver_un_faltante()
    {
        $e = $this->escenario();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95, 'faltante']])->assertStatus(200);

        $antes = UnitTransferNoteData::build(DepositMovement::find($id), 'recepcion');

        $linea = $this->linea_de($id, $e['chocolate'], $e['l1']);

        $this->resolver($id, $linea->id, 'llego', 3)->assertStatus(200);

        $this->assertEquals(98.0, (float) $this->linea_de($id, $e['chocolate'], $e['l1'])->received_amount, 'La línea sí suma lo que llegó después.');

        $despues = UnitTransferNoteData::build(DepositMovement::find($id), 'recepcion');

        $this->assertEquals($antes, $despues, 'Reimprimir el remito después de resolver devuelve lo mismo.');

        $chocolate = null;

        foreach ($despues['lines'] as $renglon) {

            if ($renglon['article'] === 'Base helado chocolate') {
                $chocolate = $renglon;
            }
        }

        $this->assertEquals(95.0, (float) $chocolate['received'], 'Sigue 95.');
        $this->assertEquals(5.0, (float) $chocolate['difference'], 'Sigue la diferencia de 5.');
        $this->assertSame('Faltante', $chocolate['destination']);

        /* La resolución se ve en el detalle, no en el remito. */
        $detalle = $this->getJson('api/unit-transfers/'.$id);

        $detalle->assertStatus(200);

        $tipos = [];

        foreach ($detalle->json('model.differences') as $diferencia) {
            $tipos[] = $diferencia['kind'];
        }

        sort($tipos);

        $this->assertSame(['faltante', 'llego'], $tipos, 'El detalle trae la bitácora con la resolución.');
    }
}
