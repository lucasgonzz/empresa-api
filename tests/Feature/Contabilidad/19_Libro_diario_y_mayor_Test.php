<?php

namespace Tests\Feature\Contabilidad;

use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1) - libro diario y mayor (CA24): el diario ordena por fecha y numero, pagina de a
 * 50 y trae las lineas con codigo y nombre de cuenta; el mayor trae saldo anterior y saldo corrido y
 * solo funciona con cuentas imputables; y los reportes procesan lo pendiente antes de leer.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Libro_diario_y_mayor_Test extends ContabilidadTestCase
{
    /**
     * CA24: con 56 asientos en junio (el de saldos iniciales y 55 manuales con fechas desordenadas),
     * `GET contabilidad/diario` trae 50 por pagina, ordenados por fecha y numero, con las lineas.
     *
     * @group contabilidad
     * @test
     */
    public function test_diario_paginado_y_ordenado()
    {
        $this->activar_contabilidad();

        /* 55 manuales: la fecha no sigue al numero, para que el orden se note. */
        for ($i = 1; $i <= 55; $i++) {

            $dia = 2 + (($i * 7) % 27);

            $this->alta_manual('2030-06-'.str_pad((string) $dia, 2, '0', STR_PAD_LEFT), 'Manual '.$i, [['1.1.01.01', 10, 0], ['3.1', 0, 10]])->assertStatus(201);
        }

        $total = DB::table('journal_entries')->where('user_id', $this->usuario()->id)->count();

        $this->assertEquals(56, $total, 'Precondicion: el asiento de saldos iniciales y 55 manuales.');

        /* El orden esperado sale de la base: fecha y despues numero. */
        $esperado = DB::table('journal_entries')
            ->where('user_id', $this->usuario()->id)
            ->orderBy('date')
            ->orderBy('num')
            ->pluck('id')
            ->all();

        $pagina_1 = $this->getJson('api/contabilidad/diario?desde=2030-06-01&hasta=2030-06-30&page=1')->assertStatus(200);
        $pagina_2 = $this->getJson('api/contabilidad/diario?desde=2030-06-01&hasta=2030-06-30&page=2')->assertStatus(200);

        $this->assertCount(50, $pagina_1->json('models'), 'Primera pagina: 50 asientos.');
        $this->assertCount(6, $pagina_2->json('models'), 'Segunda pagina: los 6 que faltan.');
        $this->assertEquals(56, (int) $pagina_1->json('total'));
        $this->assertEquals(50, (int) $pagina_1->json('per_page'));
        $this->assertEquals(2, (int) $pagina_1->json('last_page'));

        $ids = [];

        foreach (array_merge($pagina_1->json('models'), $pagina_2->json('models')) as $asiento) {
            $ids[] = (int) $asiento['id'];
        }

        $this->assertEquals($esperado, $ids, 'El diario ordena por fecha y numero.');

        /* Cada asiento trae sus lineas con el codigo y el nombre de la cuenta. */
        $manual = null;

        foreach ($pagina_1->json('models') as $asiento) {

            if (strpos((string) $asiento['description'], 'Manual ') === 0) {
                $manual = $asiento;
                break;
            }
        }

        $this->assertNotNull($manual, 'La pagina trae asientos manuales.');
        $this->assertCount(2, $manual['lines'], 'El asiento trae sus dos lineas.');

        $texto_de_lineas = json_encode($manual['lines'], JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('1.1.01.01', $texto_de_lineas, 'La linea trae el codigo de la cuenta.');
        $this->assertStringContainsString('Caja', $texto_de_lineas, 'La linea trae el nombre de la cuenta.');
        $this->assertStringContainsString('Capital', $texto_de_lineas);
    }

    /**
     * CA24: `GET contabilidad/mayor?cuenta_id=...&desde=2030-06-10` trae el saldo anterior (lo asentado
     * antes del 10/6) y el saldo corrido de cada linea.
     *
     * @group contabilidad
     * @test
     */
    public function test_mayor_con_saldo_anterior()
    {
        $this->activar_contabilidad();

        $caja_id = $this->cuenta_id('1.1.01.01');

        $this->alta_manual('2030-06-05', 'Antes del rango', [['1.1.01.01', 100, 0], ['3.1', 0, 100]])->assertStatus(201);
        $this->alta_manual('2030-06-12', 'Dentro del rango uno', [['1.1.01.01', 50, 0], ['3.1', 0, 50]])->assertStatus(201);
        $this->alta_manual('2030-06-20', 'Dentro del rango dos', [['1.1.01.01', 0, 30], ['3.1', 30, 0]])->assertStatus(201);

        $anterior = $this->saldo_de_cuenta_id($caja_id, null, '2030-06-09');

        $this->assertEqualsWithDelta(100, $anterior - $this->delta_antes_de_la_foto($caja_id), self::DELTA, 'Precondicion: el saldo anterior incluye los 100 del 5/6.');

        $respuesta = $this->getJson('api/contabilidad/mayor?cuenta_id='.$caja_id.'&desde=2030-06-10&hasta=2030-06-30');

        $respuesta->assertStatus(200);

        $this->assertEqualsWithDelta($anterior, (float) $respuesta->json('opening_balance'), self::DELTA, 'Saldo anterior al desde.');

        $lineas = $respuesta->json('models');

        $this->assertCount(2, $lineas, 'Solo las dos lineas del rango.');

        $this->assertEqualsWithDelta($anterior + 50, (float) $lineas[0]['balance'], self::DELTA, 'Saldo corrido de la primera linea.');
        $this->assertEqualsWithDelta($anterior + 50 - 30, (float) $lineas[1]['balance'], self::DELTA, 'Saldo corrido de la segunda linea.');
        $this->assertEqualsWithDelta(50, (float) $lineas[0]['debit'], self::DELTA);
        $this->assertEqualsWithDelta(30, (float) $lineas[1]['credit'], self::DELTA);
    }

    /**
     * Lo que tenia la cuenta antes de la foto de activacion (saldo de arranque del fixture).
     *
     * @param int $cuenta_id
     * @return float
     */
    protected function delta_antes_de_la_foto($cuenta_id)
    {
        return isset($this->saldos_base[$cuenta_id]) ? $this->saldos_base[$cuenta_id] : 0.0;
    }

    /**
     * CA24: una venta creada sin correr el comando aparece igual en el diario: el reporte procesa los
     * pendientes antes de leer.
     *
     * @group contabilidad
     * @test
     */
    public function test_reporte_procesa_pendientes()
    {
        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo reporte procesa', 600);

        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 1210);

        $this->assertCount(0, $this->asientos_de('sales', $venta->id), 'Precondicion: nadie proceso todavia.');

        $respuesta = $this->getJson('api/contabilidad/diario?desde=2030-06-01&hasta=2030-06-30')->assertStatus(200);

        $this->assertCount(1, $this->activos_de('sales', $venta->id), 'Pedir el diario genero el asiento pendiente.');

        $descripciones = [];

        foreach ($respuesta->json('models') as $asiento) {
            $descripciones[] = (string) $asiento['description'];
        }

        $hay_venta = false;

        foreach ($descripciones as $descripcion) {

            if (strpos($descripcion, 'Venta N° ') === 0) {
                $hay_venta = true;
            }
        }

        $this->assertTrue($hay_venta, 'El diario muestra el asiento de la venta. Descripciones: '.implode(' | ', $descripciones));
    }

    /**
     * CA24: el mayor de una cuenta padre es 422 (solo se mayoriza lo imputable).
     *
     * @group contabilidad
     * @test
     */
    public function test_mayor_de_padre_422()
    {
        $this->activar_contabilidad();

        $this->getJson('api/contabilidad/mayor?cuenta_id='.$this->cuenta_id('1.1.01').'&desde=2030-06-01&hasta=2030-06-30')->assertStatus(422);
    }
}
