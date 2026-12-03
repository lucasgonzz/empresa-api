<?php

namespace Tests\Feature\CentrosDeCosto;

use Illuminate\Support\Facades\DB;

/**
 * Centros de costo (d1) - imputacion de un gasto a uno o varios centros (CA3, CA4 y CA5).
 *
 * Base imputable del gasto = `amount - importe_iva` (el neto que va a la cuenta de gasto). La distribucion
 * se guarda como la cargo el usuario (porcentaje O importe por centro) y se reparte por participacion:
 * si el gasto cambia de monto sin mandar la distribucion, queda proporcional.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Imputacion_de_gasto_Test extends CentrosDeCostoTestCase
{
    /**
     * Lo que le toca hoy a cada centro de un documento, por codigo de centro, leido del endpoint.
     *
     * @param string $tipo
     * @param int $id
     * @return array  [codigo => imputed_amount]
     */
    protected function imputado_por_centro($tipo, $id)
    {
        $modelos = $this->getJson('api/cost-center-allocations/'.$tipo.'/'.$id)->assertStatus(200)->json('models');

        $resultado = [];

        foreach ($modelos as $modelo) {
            $codigo = DB::table('cost_centers')->where('id', $modelo['cost_center_id'])->value('code');
            $resultado[$codigo] = round((float) $modelo['imputed_amount'], 2);
        }

        return $resultado;
    }

    /**
     * CA3: gasto 12.100 con IVA 2.100 en efectivo de Mostrador con HEL 60 / POL 40: 201, dos filas de
     * distribucion (60 y 40), `cost_center_allocated` = 1 y el GET devuelve 6.000 y 4.000.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_por_porcentaje()
    {
        list($hel, $pol, $luz, $caja) = $this->escenario_base();

        $gasto = $this->gasto_con_centros($luz, 12100, 2100, $caja, [$this->imputacion($hel, 60), $this->imputacion($pol, 40)]);

        $filas = $this->filas_de_imputacion('expense', $gasto->id);

        $this->assertCount(2, $filas, 'Una fila de distribucion por centro.');
        $this->assertEquals([$hel->id, $pol->id], $filas->pluck('cost_center_id')->map(function ($id) { return (int) $id; })->all());
        $this->assertEqualsWithDelta(60, (float) $filas[0]->percentage, 0.0001);
        $this->assertEqualsWithDelta(40, (float) $filas[1]->percentage, 0.0001);
        $this->assertNull($filas[0]->amount, 'Distribucion por porcentaje: el importe queda en null.');
        $this->assertEquals($this->usuario()->id, (int) $filas[0]->user_id, 'La fila es del dueño.');
        $this->assertEquals(1, (int) DB::table('expenses')->where('id', $gasto->id)->value('cost_center_allocated'), 'La bandera del documento queda en 1.');

        $this->assertEquals(['HEL' => 6000.0, 'POL' => 4000.0], $this->imputado_por_centro('expense', $gasto->id));
    }

    /**
     * CA4: cada validacion da 422 con el mensaje exacto y NO escribe nada (gastos, movimientos de caja y
     * distribuciones quedan con las mismas filas). Un reparto por importe que suma el neto da 201.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_validaciones_no_escriben()
    {
        list($hel, $pol, $luz, $caja) = $this->escenario_base();

        $ajeno = $this->crear_centro('AJE', 'Ajeno', 1, $this->otro_duenio()->id);

        $casos = [
            'porcentajes que no suman' => [
                [$this->imputacion($hel, 60), $this->imputacion($pol, 30)],
                'La distribución suma 90%, tiene que sumar 100%.',
            ],
            'importes que no suman el neto' => [
                [$this->imputacion($hel, null, 7000), $this->imputacion($pol, null, 2000)],
                'La distribución suma $ 9.000,00 y el neto del gasto es $ 10.000,00: tienen que coincidir.',
            ],
            'mezcla de porcentaje e importe' => [
                [$this->imputacion($hel, 60), $this->imputacion($pol, null, 4000)],
                'Usá porcentajes o importes en todos los renglones, no los dos.',
            ],
            'centro repetido' => [
                [$this->imputacion($hel, 50), $this->imputacion($hel, 50)],
                'El centro de costo Helados está repetido en la distribución.',
            ],
            'centro de otro dueño' => [
                [$this->imputacion($hel, 50), $this->imputacion($ajeno, 50)],
                self::MENSAJE_CENTRO_INVALIDO,
            ],
            'centro inexistente' => [
                [['cost_center_id' => 99999999, 'percentage' => 100]],
                self::MENSAJE_CENTRO_INVALIDO,
            ],
            'cero por ciento' => [
                [$this->imputacion($hel, 100), $this->imputacion($pol, 0)],
                'Cada centro tiene que llevar un porcentaje o un importe mayor que cero.',
            ],
        ];

        foreach ($casos as $nombre => $caso) {

            $antes = $this->foto_de_documentos();

            $respuesta = $this->postear_gasto($luz, 12100, 2100, $caja, $caso[0]);

            $respuesta->assertStatus(422);
            $this->assertSame($caso[1], $respuesta->json('message'), $nombre.': mensaje exacto.');
            $this->assertEquals($antes, $this->foto_de_documentos(), $nombre.': el 422 no escribe nada (gastos, movimientos de caja, distribuciones).');
        }
    }

    /**
     * CA4: importes 7.000 + 3.000 sobre un neto de 10.000 dan 201 y quedan como importes (porcentaje en null).
     *
     * @group centros_de_costo
     * @test
     */
    public function test_importes_que_suman()
    {
        list($hel, $pol, $luz, $caja) = $this->escenario_base();

        $gasto = $this->gasto_con_centros($luz, 12100, 2100, $caja, [$this->imputacion($hel, null, 7000), $this->imputacion($pol, null, 3000)]);

        $filas = $this->filas_de_imputacion('expense', $gasto->id);

        $this->assertCount(2, $filas);
        $this->assertEqualsWithDelta(7000, (float) $filas[0]->amount, self::DELTA);
        $this->assertEqualsWithDelta(3000, (float) $filas[1]->amount, self::DELTA);
        $this->assertNull($filas[0]->percentage, 'Distribucion por importe: el porcentaje queda en null.');

        $this->assertEquals(['HEL' => 7000.0, 'POL' => 3000.0], $this->imputado_por_centro('expense', $gasto->id));
    }

    /**
     * CA5: neto 100 con tres centros al 33,3333% imputa 33,33 / 33,33 / 33,34 (suma 100, el ultimo se
     * lleva los centavos); 33,33 x 3 = 99,99% se acepta (tolerancia 0,01).
     *
     * @group centros_de_costo
     * @test
     */
    public function test_tercios_y_tolerancia()
    {
        list($hel, $pol, $luz, $caja) = $this->escenario_base();

        $env = $this->crear_centro('ENV', 'Envases');

        $gasto = $this->gasto_con_centros($luz, 121, 21, $caja, [
            $this->imputacion($hel, 33.3333),
            $this->imputacion($pol, 33.3333),
            $this->imputacion($env, 33.3333),
        ]);

        $imputado = $this->imputado_por_centro('expense', $gasto->id);

        $this->assertEquals(['HEL' => 33.33, 'POL' => 33.33, 'ENV' => 33.34], $imputado, 'Los centavos de redondeo van al ultimo renglon.');
        $this->assertEqualsWithDelta(100, array_sum($imputado), 0.0001, 'Lo imputado suma el neto.');

        $tolerado = $this->gasto_con_centros($luz, 121, 21, $caja, [
            $this->imputacion($hel, 33.33),
            $this->imputacion($pol, 33.33),
            $this->imputacion($env, 33.33),
        ]);

        $this->assertEquals(1, (int) DB::table('expenses')->where('id', $tolerado->id)->value('cost_center_allocated'), '99,99% entra en la tolerancia de 0,01.');
        $this->assertCount(3, $this->filas_de_imputacion('expense', $tolerado->id));
    }

    /**
     * CA5: `PUT` con otra distribucion reemplaza las filas; `PUT` sin la clave y con otro monto conserva la
     * distribucion proporcional (60/40 sobre 20.000 = 12.000 / 8.000); `PUT` con `[]` borra las filas y baja
     * la bandera a 0.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_edicion_con_y_sin_clave_y_vaciar()
    {
        list($hel, $pol, $luz, $caja) = $this->escenario_base();

        /* Sin la clave: la distribucion se conserva y se reparte sobre el neto nuevo. */
        $gasto = $this->gasto_con_centros($luz, 12100, 2100, $caja, [$this->imputacion($hel, 60), $this->imputacion($pol, 40)]);

        $this->editar_gasto($gasto, $luz, 24200, 4200, $caja)->assertStatus(200);

        $filas = $this->filas_de_imputacion('expense', $gasto->id);

        $this->assertCount(2, $filas, 'El PUT sin la clave no toca las filas.');
        $this->assertEqualsWithDelta(60, (float) $filas[0]->percentage, 0.0001);
        $this->assertEqualsWithDelta(40, (float) $filas[1]->percentage, 0.0001);
        $this->assertEquals(['HEL' => 12000.0, 'POL' => 8000.0], $this->imputado_por_centro('expense', $gasto->id));

        /* Con otra distribucion: reemplaza. */
        $otro = $this->gasto_con_centros($luz, 12100, 2100, $caja, [$this->imputacion($hel, 60), $this->imputacion($pol, 40)]);

        $this->editar_gasto($otro, $luz, 12100, 2100, $caja, [$this->imputacion($hel, 50), $this->imputacion($pol, 50)])->assertStatus(200);

        $filas = $this->filas_de_imputacion('expense', $otro->id);

        $this->assertCount(2, $filas, 'Las filas viejas se reemplazan, no se acumulan.');
        $this->assertEqualsWithDelta(50, (float) $filas[0]->percentage, 0.0001);
        $this->assertEqualsWithDelta(50, (float) $filas[1]->percentage, 0.0001);
        $this->assertEquals(['HEL' => 5000.0, 'POL' => 5000.0], $this->imputado_por_centro('expense', $otro->id));

        /* Con []: se borra todo y la bandera vuelve a 0. */
        $this->editar_gasto($otro, $luz, 12100, 2100, $caja, [])->assertStatus(200);

        $this->assertCount(0, $this->filas_de_imputacion('expense', $otro->id), 'El [] borra la distribucion.');
        $this->assertEquals(0, (int) DB::table('expenses')->where('id', $otro->id)->value('cost_center_allocated'), 'La bandera vuelve a 0.');

        /* Un PUT con una distribucion invalida no toca lo guardado. */
        $antes = $this->foto_de_documentos();

        $invalido = $this->editar_gasto($gasto, $luz, 24200, 4200, $caja, [$this->imputacion($hel, 60), $this->imputacion($pol, 30)]);

        $invalido->assertStatus(422);
        $this->assertSame('La distribución suma 90%, tiene que sumar 100%.', $invalido->json('message'));
        $this->assertEquals($antes, $this->foto_de_documentos(), 'El 422 del PUT no escribe nada.');
        $this->assertEquals(['HEL' => 12000.0, 'POL' => 8000.0], $this->imputado_por_centro('expense', $gasto->id));
    }
}
