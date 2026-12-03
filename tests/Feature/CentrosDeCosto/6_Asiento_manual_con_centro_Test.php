<?php

namespace Tests\Feature\CentrosDeCosto;

use Illuminate\Support\Facades\DB;

/**
 * Centros de costo (d1) - asiento manual con centro por renglon (CA10).
 *
 * Cada renglon del asiento manual acepta `cost_center_id` opcional: se guarda en la linea, lo devuelve el
 * asiento y el libro diario. Un centro ajeno o inexistente, un centro desactivado y un centro mandado por un
 * dueño que tiene contabilidad pero NO la extension de centros dan 422 con el mensaje exacto y no escriben.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Asiento_manual_con_centro_Test extends CentrosDeCostoTestCase
{
    /**
     * Payload de un asiento manual "Gastos generales debe / Caja haber" con centro opcional en el debe.
     *
     * @param int|null $centro_id
     * @param string $fecha
     * @return array
     */
    protected function payload_manual($centro_id, $fecha = '2030-06-05')
    {
        $debe = ['accounting_account_id' => $this->cuenta_id('5.2.01'), 'debit' => 1000, 'credit' => 0];

        if (!is_null($centro_id)) {
            $debe['cost_center_id'] = $centro_id;
        }

        return [
            'date'        => $fecha,
            'description' => 'Manual con centro',
            'lines'       => [
                $debe,
                ['accounting_account_id' => $this->cuenta_id('1.1.01.01'), 'debit' => 0, 'credit' => 1000],
            ],
        ];
    }

    /**
     * CA10: D Gastos generales 1.000 con HEL / H Caja 1.000 sin centro da 201 y la linea guarda el centro; el
     * GET del asiento y el libro diario devuelven `cost_center_id` en ese renglon; el PUT puede cambiarlo.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_renglon_con_centro()
    {
        list($hel, $pol) = $this->escenario_base();

        $alta = $this->postJson('api/contabilidad/asientos', $this->payload_manual($hel->id));

        $alta->assertStatus(201);

        $asiento_id = (int) $alta->json('model.id');

        $lineas = DB::table('journal_entry_lines')->where('journal_entry_id', $asiento_id)->orderBy('id')->get();

        $this->assertCount(2, $lineas);
        $this->assertEquals($hel->id, (int) $lineas[0]->cost_center_id, 'El renglon del debe guarda su centro.');
        $this->assertNull($lineas[1]->cost_center_id, 'El renglon sin centro queda en null.');

        /* El asiento completo lo devuelve. */
        $mostrado = $this->getJson('api/contabilidad/asientos/'.$asiento_id)->assertStatus(200);

        $centros = collect($mostrado->json('model.lines'))->pluck('cost_center_id')->map(function ($id) {
            return is_null($id) ? null : (int) $id;
        })->all();

        $this->assertEquals([$hel->id, null], $centros, 'GET asientos/{id} trae el centro de cada renglon.');

        /* El libro diario tambien. */
        $diario = $this->getJson('api/contabilidad/diario?desde=2030-06-01&hasta=2030-06-30')->assertStatus(200)->json('models');

        $del_diario = null;

        foreach ($diario as $entrada) {
            if ((int) $entrada['id'] === $asiento_id) {
                $del_diario = $entrada;
            }
        }

        $this->assertNotNull($del_diario, 'El diario trae el asiento manual.');
        $this->assertEquals($hel->id, (int) $del_diario['lines'][0]['cost_center_id'], 'El diario trae el centro del renglon.');
        $this->assertArrayHasKey('cost_center_id', $del_diario['lines'][1], 'Todos los renglones del diario llevan la clave.');
        $this->assertNull($del_diario['lines'][1]['cost_center_id']);

        /* La edicion puede cambiar el centro. */
        $this->putJson('api/contabilidad/asientos/'.$asiento_id, $this->payload_manual($pol->id))->assertStatus(200);

        $this->assertEquals(
            $pol->id,
            (int) DB::table('journal_entry_lines')->where('journal_entry_id', $asiento_id)->whereNotNull('cost_center_id')->value('cost_center_id'),
            'El PUT reemplaza el centro del renglon.'
        );
    }

    /**
     * CA10: centro de otro dueño, desactivado y dueño con contabilidad sin la extension de centros: 422 con el
     * mensaje exacto, sin escribir asientos ni lineas.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_centro_ajeno_inactivo_y_sin_extension()
    {
        list($hel, $pol) = $this->escenario_base();

        $ajeno = $this->crear_centro('AJE', 'Ajeno', 1, $this->otro_duenio()->id);
        $inactivo = $this->crear_centro('DES', 'Desactivado', 0);

        $antes = $this->foto_de_asientos();

        $respuesta = $this->postJson('api/contabilidad/asientos', $this->payload_manual($ajeno->id));

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_CENTRO_INVALIDO, $respuesta->json('message'));

        $respuesta = $this->postJson('api/contabilidad/asientos', $this->payload_manual(99999999));

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_CENTRO_INVALIDO, $respuesta->json('message'), 'Un centro inexistente da el mismo mensaje.');

        $respuesta = $this->postJson('api/contabilidad/asientos', $this->payload_manual($inactivo->id));

        $respuesta->assertStatus(422);
        $this->assertSame('El centro de costo Desactivado está desactivado.', $respuesta->json('message'));

        $this->assertEquals($antes, $this->foto_de_asientos(), 'Los 422 no escriben.');

        /* Sin la extension de centros (aunque tenga contabilidad): no se acepta ningun centro. */
        $this->quitar_extension_centros();

        $respuesta = $this->postJson('api/contabilidad/asientos', $this->payload_manual($hel->id));

        $respuesta->assertStatus(422);
        $this->assertSame(self::MENSAJE_NO_HABILITADO, $respuesta->json('message'));
        $this->assertEquals($antes, $this->foto_de_asientos(), 'El 422 sin extension no escribe.');

        /* Y sin mandar centro el asiento manual sigue andando como siempre. */
        $this->postJson('api/contabilidad/asientos', $this->payload_manual(null))->assertStatus(201);
    }
}
