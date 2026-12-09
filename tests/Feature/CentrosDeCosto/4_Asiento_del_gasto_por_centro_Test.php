<?php

namespace Tests\Feature\CentrosDeCosto;

use Illuminate\Support\Facades\DB;

/**
 * Centros de costo (d1) - el asiento de un gasto abre la linea de gasto por centro (CA7 y CA8).
 *
 * El gasto de 12.100 con IVA 2.100 repartido 60/40 entre HEL y POL asienta: D Luz 6.000 (HEL), D Luz 4.000
 * (POL), D IVA credito fiscal 2.100 y H Mostrador 12.100, estas dos sin centro. Cambiar SOLO la distribucion
 * (mismo importe) tiene que re-asentar: contraasiento con los centros copiados y version nueva.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Asiento_del_gasto_por_centro_Test extends CentrosDeCostoTestCase
{
    /**
     * Compara los renglones de un asiento con los esperados, sin importar el orden.
     *
     * @param array $esperado  [[nombre de cuenta, codigo de centro|null, debe, haber], ...]
     * @param int $asiento_id
     * @param string $contexto
     * @return void
     */
    protected function assert_renglones($esperado, $asiento_id, $contexto)
    {
        $reales = [];

        foreach ($this->lineas_con_centro($asiento_id) as $linea) {
            $reales[] = $linea['name'].'|'.(is_null($linea['centro']) ? '-' : $linea['centro']).'|'.number_format($linea['debit'], 2, '.', '').'|'.number_format($linea['credit'], 2, '.', '');
        }

        $esperados = [];

        foreach ($esperado as $fila) {
            $esperados[] = $fila[0].'|'.(is_null($fila[1]) ? '-' : $fila[1]).'|'.number_format($fila[2], 2, '.', '').'|'.number_format($fila[3], 2, '.', '');
        }

        sort($reales);
        sort($esperados);

        $this->assertEquals($esperados, $reales, $contexto.': renglones (cuenta|centro|debe|haber) distintos a los esperados.');
    }

    /**
     * Arma el escenario: gasto 12.100 / IVA 2.100 al 60/40 ya asentado.
     *
     * @return array  [hel, pol, luz, caja, gasto]
     */
    protected function gasto_repartido()
    {
        list($hel, $pol, $luz, $caja) = $this->escenario_base();

        $gasto = $this->gasto_con_centros($luz, 12100, 2100, $caja, [$this->imputacion($hel, 60), $this->imputacion($pol, 40)]);

        $this->procesar();

        return [$hel, $pol, $luz, $caja, $gasto];
    }

    /**
     * CA7: un unico asiento activo con la linea de Luz abierta por centro (6.000 HEL y 4.000 POL), el IVA y
     * la caja sin centro, y que balancea.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_lineas_por_centro()
    {
        list($hel, $pol, $luz, $caja, $gasto) = $this->gasto_repartido();

        $asientos = $this->activos_de('expenses', $gasto->id);

        $this->assertCount(1, $asientos, 'El gasto tiene un unico asiento activo.');

        $this->assert_renglones([
            ['Luz', 'HEL', 6000, 0],
            ['Luz', 'POL', 4000, 0],
            ['IVA crédito fiscal', null, 2100, 0],
            ['Mostrador', null, 0, 12100],
        ], $asientos[0]->id, 'Asiento del gasto');

        $this->assert_balancea($asientos[0]->id);
    }

    /**
     * CA8: cambiar solo la distribucion a 50/50 (mismo importe) deja un evento pendiente del gasto; al
     * procesar, el asiento v1 queda `reversed`, su contraasiento trae H Luz 6.000 HEL y H Luz 4.000 POL
     * (centros copiados) y la v2 trae D 5.000 HEL y D 5.000 POL. Procesar otra vez no cambia la cantidad.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_cambio_de_distribucion_reasienta_y_es_idempotente()
    {
        list($hel, $pol, $luz, $caja, $gasto) = $this->gasto_repartido();

        $this->assertEquals(0, $this->eventos_pendientes_de('expenses', $gasto->id), 'Precondicion: no queda nada pendiente.');

        $this->editar_gasto($gasto, $luz, 12100, 2100, $caja, [$this->imputacion($hel, 50), $this->imputacion($pol, 50)])->assertStatus(200);

        $this->assertGreaterThanOrEqual(1, $this->eventos_pendientes_de('expenses', $gasto->id), 'Cambiar la distribucion anota un evento contable del gasto.');

        $this->procesar();

        $asientos = $this->asientos_de('expenses', $gasto->id);

        $this->assertEquals(['reversed', 'reversal', 'active'], $asientos->pluck('status')->all(), 'Original revertido, contraasiento y version nueva.');
        $this->assertEquals(2, (int) $asientos[2]->version, 'El asiento nuevo es la version 2.');

        $this->assert_renglones([
            ['Luz', 'HEL', 0, 6000],
            ['Luz', 'POL', 0, 4000],
            ['IVA crédito fiscal', null, 0, 2100],
            ['Mostrador', null, 12100, 0],
        ], $asientos[1]->id, 'Contraasiento (los centros se copian invertidos)');

        $this->assert_renglones([
            ['Luz', 'HEL', 5000, 0],
            ['Luz', 'POL', 5000, 0],
            ['IVA crédito fiscal', null, 2100, 0],
            ['Mostrador', null, 0, 12100],
        ], $asientos[2]->id, 'Asiento nuevo');

        $cantidad = DB::table('journal_entries')->where('user_id', $this->usuario()->id)->count();

        $this->procesar();
        $this->conciliar();

        $this->assertEquals($cantidad, DB::table('journal_entries')->where('user_id', $this->usuario()->id)->count(), 'Procesar y conciliar de nuevo no agregan asientos.');
        $this->assertCount(3, $this->asientos_de('expenses', $gasto->id));
    }

    /**
     * CA8: dejar el gasto sin distribucion (`[]`) tambien re-asienta: la version nueva trae la linea de Luz
     * entera y sin centro.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_vaciar_la_distribucion_reasienta_sin_centros()
    {
        list($hel, $pol, $luz, $caja, $gasto) = $this->gasto_repartido();

        $this->editar_gasto($gasto, $luz, 12100, 2100, $caja, [])->assertStatus(200);

        $this->procesar();

        $asientos = $this->asientos_de('expenses', $gasto->id);

        $this->assertEquals(['reversed', 'reversal', 'active'], $asientos->pluck('status')->all());

        $this->assert_renglones([
            ['Luz', null, 10000, 0],
            ['IVA crédito fiscal', null, 2100, 0],
            ['Mostrador', null, 0, 12100],
        ], $asientos[2]->id, 'Asiento nuevo sin centros');
    }

    /**
     * CA8: borrar el gasto deja solo el contraasiento (con los centros copiados) y el saldo de Luz por
     * centro vuelve a 0.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_borrar_gasto_contraasiento_con_centros()
    {
        list($hel, $pol, $luz, $caja, $gasto) = $this->gasto_repartido();

        $this->avanzar_reloj();

        $this->deleteJson('api/expense/'.$gasto->id.'?compensar_caja=1')->assertStatus(200);

        $this->procesar();

        $asientos = $this->asientos_de('expenses', $gasto->id);

        $this->assertEquals(['reversed', 'reversal'], $asientos->pluck('status')->all(), 'Original revertido y su contraasiento, sin asiento nuevo.');

        $this->assert_renglones([
            ['Luz', 'HEL', 0, 6000],
            ['Luz', 'POL', 0, 4000],
            ['IVA crédito fiscal', null, 0, 2100],
            ['Mostrador', null, 12100, 0],
        ], $asientos[1]->id, 'Contraasiento del gasto borrado');

        $cuenta_luz = $this->cuenta_id_por_nombre('Luz');

        $this->assertEqualsWithDelta(0, $this->saldo_de_cuenta_por_centro($cuenta_luz, $hel->id), self::DELTA, 'Saldo de Luz en HEL');
        $this->assertEqualsWithDelta(0, $this->saldo_de_cuenta_por_centro($cuenta_luz, $pol->id), self::DELTA, 'Saldo de Luz en POL');
        $this->assertEqualsWithDelta(0, $this->saldo_de_cuenta_por_centro($cuenta_luz, null), self::DELTA, 'Saldo de Luz sin centro');
    }
}
