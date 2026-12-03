<?php

namespace Tests\Feature\Remitos;

use Illuminate\Support\Facades\DB;

/**
 * Factura de remitos (a3b) - un comercio SIN la extension, o con la extension pero sin ventas por
 * remitos, no ve ni sufre cambios.
 *
 * Cubre CA15: sin `remitos_entregas` los tres endpoints nuevos contestan 403 y no graban nada; y las
 * operaciones de siempre (facturar una venta suelta con `POST api/afip-ticket`, consolidar ventas
 * comunes y borrar una venta comun) no ejecutan ni una SQL que mencione remitos, ni sin la extension ni con
 * la extension prendida pero con ventas sin la marca `uses_delivery_notes` (las guardas nuevas miran el
 * atributo ya cargado). Un control prueba que la guarda SI consulta remitos cuando la venta esta marcada
 * (si no, el "cero SQL" podria pasar por no tener la guarda). Los tests existentes de Remitos 1 a 14,
 * ConsolidarFacturacion y Facturacion tienen que seguir en verde sin tocarlos (los corre el Coordinador).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Factura_de_remitos_sin_extension_Test extends RemitosTestCase
{
    use FacturaDeRemitosEscenarios;

    /** Este dueño NO tiene la extension de remitos ni la de lotes. */
    protected $con_remitos = false;

    /** Tampoco la de lotes (la base de lotes la daria por defecto). */
    protected $con_extension = false;

    /**
     * Las SQL que mencionan remitos (tablas, columnas o modelo).
     *
     * @param array $consultas
     * @return array
     */
    protected function sql_de_remitos($consultas)
    {
        $halladas = [];

        foreach ($consultas as $sql) {

            if (stripos($sql, 'delivery_note') !== false) {
                $halladas[] = $sql;
            }
        }

        return $halladas;
    }

    /**
     * Arma ventas comunes (sin la marca de remitos) y corre las tres operaciones de siempre sobre el
     * comprobante, escuchando las SQL: facturar una venta suelta, consolidar dos ventas comunes y borrar
     * una venta comun.
     *
     * @param array $e  Escenario (`escenario_factura_sin_ventas`).
     * @return array  Las SQL ejecutadas.
     */
    protected function sql_de_las_operaciones_de_facturacion($e)
    {
        $suelta = $this->venta_con_marca(['client_id' => $e['cliente']->id], [[$e['a'], 2, 100]]);
        $uno = $this->venta_con_marca(['client_id' => $e['cliente']->id], [[$e['b'], 1, 200]]);
        $dos = $this->venta_con_marca(['client_id' => $e['cliente']->id], [[$e['c'], 3, 50]]);
        $borrable = $this->venta_con_marca(['client_id' => $e['cliente']->id], [[$e['c'], 1, 50]]);

        $consultas = [];

        DB::listen(function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        });

        $this->postJson('api/afip-ticket', [
            'sale_id'                    => $suelta->id,
            'ventas_afip_information_id' => $this->emisor_fiscal->id,
            'afip_tipo_comprobante_id'   => $this->tipo_factura_a->id,
            'afip_fecha_emision'         => date('Y-m-d'),
        ])->assertSuccessful();

        $this->postJson('api/sales/consolidar-facturacion', [
            'sale_ids'                 => [$uno->id, $dos->id],
            'client_id'                => $e['cliente']->id,
            'afip_information_id'      => $this->emisor_fiscal->id,
            'afip_tipo_comprobante_id' => $this->tipo_factura_a->id,
        ])->assertStatus(201);

        $this->deleteJson('api/sale/'.$borrable->id)->assertStatus(200);

        return $consultas;
    }

    /**
     * CA15: sin la extension los tres endpoints nuevos son 403 y no se graba nada.
     *
     * @group remitos
     * @test
     */
    public function test_endpoints_403_sin_extension()
    {
        $e = $this->escenario_factura_sin_ventas();

        $contenedoras = $this->cantidad_de_contenedoras();
        $comprobantes = $this->cantidad_de_comprobantes();

        $this->getJson('api/delivery-notes/invoiceable')->assertStatus(403);
        $this->postJson('api/delivery-notes/invoice/preview', ['client_id' => $e['cliente']->id, 'delivery_note_ids' => [1]])->assertStatus(403);
        $this->facturar_remitos($e['cliente'], [1])->assertStatus(403);

        $this->assertEquals($contenedoras, $this->cantidad_de_contenedoras(), 'No se creo ninguna contenedora.');
        $this->assertEquals($comprobantes, $this->cantidad_de_comprobantes(), 'No se creo ningun comprobante.');
        $this->assertEquals(0, $this->arca->emisiones, 'No se le pidio nada a ARCA.');
    }

    /**
     * CA15: sin la extension, facturar suelta, consolidar y borrar ventas comunes no ejecutan ni una
     * SQL que mencione remitos.
     *
     * @group remitos
     * @test
     */
    public function test_cero_sql_de_remitos_sin_extension()
    {
        $e = $this->escenario_factura_sin_ventas();

        $this->assertTrue($this->tiene_columnas_de_factura(), 'Precondicion: la migracion de a3b existe (el cero SQL se mide con el esquema nuevo).');

        $consultas = $this->sql_de_las_operaciones_de_facturacion($e);

        $this->assertGreaterThan(0, count($consultas), 'El listener tiene que haber visto las consultas de las operaciones.');

        $halladas = $this->sql_de_remitos($consultas);

        $this->assertCount(0, $halladas, 'Sin la extension no puede haber SQL de remitos. Primera: '.(isset($halladas[0]) ? $halladas[0] : ''));
    }

    /**
     * CA15: con la extension prendida pero con ventas sin la marca, las mismas operaciones tampoco
     * ejecutan SQL de remitos.
     *
     * @group remitos
     * @test
     */
    public function test_cero_sql_de_remitos_con_extension_y_ventas_sin_marca()
    {
        $e = $this->escenario_factura_sin_ventas();

        $this->dar_extencion_remitos();

        $this->assertTrue($this->tiene_columnas_de_factura(), 'Precondicion: la migracion de a3b existe (el cero SQL se mide con el esquema nuevo).');

        $consultas = $this->sql_de_las_operaciones_de_facturacion($e);

        $this->assertGreaterThan(0, count($consultas), 'El listener tiene que haber visto las consultas de las operaciones.');

        $halladas = $this->sql_de_remitos($consultas);

        $this->assertCount(0, $halladas, 'Una venta comun no puede ejecutar SQL de remitos. Primera: '.(isset($halladas[0]) ? $halladas[0] : ''));
    }

    /**
     * Control de los dos tests anteriores: con la extension y una venta SI marcada por remitos, facturarla
     * suelta ejecuta la guarda, que consulta los remitos de la venta (sin eso, el "cero SQL" podria
     * cumplirse por no tener la guarda).
     *
     * @group remitos
     * @test
     */
    public function test_control_con_la_marca_la_guarda_si_consulta_remitos()
    {
        $e = $this->escenario_factura_sin_ventas();

        $this->dar_extencion_remitos();

        $marcada = $this->venta_por_remitos([[$e['a'], 4, 100]], $e['cliente']);

        $consultas = [];

        DB::listen(function ($consulta) use (&$consultas) {
            $consultas[] = $consulta->sql;
        });

        $this->postJson('api/afip-ticket', [
            'sale_id'                    => $marcada->id,
            'ventas_afip_information_id' => $this->emisor_fiscal->id,
            'afip_tipo_comprobante_id'   => $this->tipo_factura_a->id,
            'afip_fecha_emision'         => date('Y-m-d'),
        ])->assertSuccessful();

        $this->assertGreaterThan(0, count($this->sql_de_remitos($consultas)), 'La guarda de una venta marcada consulta los remitos facturados.');
    }
}
