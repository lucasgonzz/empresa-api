<?php

namespace Tests\Feature\ApiDatos;

use Illuminate\Support\Facades\DB;

/**
 * Acceso a datos para tableros externos (mision api-datos-tableros, f2), ronda 2 de la revision.
 *
 * 1. `region=ar` en el CSV: separador `;`, coma decimal, sin separador de miles y UTF-8 con BOM, para que Excel,
 *    Power BI y Google Sheets con configuracion Argentina lean `270,00` como 270 y no como 27000. Sin el parametro el
 *    CSV queda como siempre (coma y punto).
 * 2. Tope de filas del CSV: sin `despues_de`, un CSV que supera el tope NO se corta en silencio (se perderian los
 *    datos mas nuevos): es un 422 con un mensaje que dice que hacer. Con `despues_de` (paginacion programatica) o con
 *    un `limite` menor sigue como siempre, con el cursor en `X-Datos-Siguiente`.
 * 3. Produccion: el estado de la orden sale aunque la fila de `production_batch_statuses` no tenga el `user_id` del
 *    dueño (los estados son un catalogo que se siembra con otro usuario y se busca por slug).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Region_tope_y_estados_Test extends ApiDatosTestCase
{
    /**
     * Parsea un CSV con separador `;`.
     *
     * @param string $texto
     * @return array  Filas (arreglos de strings).
     */
    protected function parsear_csv_con_punto_y_coma($texto)
    {
        $lector = fopen('php://memory', 'r+');
        fwrite($lector, $texto);
        rewind($lector);

        $filas = [];

        while (($fila = fgetcsv($lector, 0, ';', '"', '')) !== false) {
            if ($fila !== [null]) {
                $filas[] = $fila;
            }
        }

        fclose($lector);

        return $filas;
    }

    /**
     * Region argentina: formato exacto de una fila con decimales, importes grandes, negativos y fechas.
     *
     * @group api_datos
     * @test
     */
    public function test_csv_region_ar_formato_exacto()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas'])['clave'];

        $cliente = $this->nuevo_cliente($this->dueno_a, 'Perez', '20-1-1');

        $venta = $this->nueva_venta($this->dueno_a, '2026-11-10 12:30:00', [
            'client_id' => $cliente, 'num' => 7, 'employee_id' => 7, 'seller_id' => 8, 'moneda_id' => 1, 'valor_dolar' => 1050.5,
            'sub_total' => 1000, 'descuento' => 5, 'total' => 1234.5, 'total_cost' => 600, 'ganancia' => 400, 'total_facturado' => 0,
        ]);

        $grande = $this->nueva_venta($this->dueno_a, '2026-11-11 08:00:00', ['num' => 8, 'total' => 1234567.89, 'sub_total' => -50]);

        $r = $this->datos('ventas', ['formato' => 'csv', 'region' => 'ar'], $clave);

        $r->assertStatus(200);

        $cuerpo = $this->cuerpo_de($r);

        $this->assertStringStartsWith("\xEF\xBB\xBF", $cuerpo, 'Region ar: UTF-8 con BOM (Excel lo necesita para leer los acentos).');
        $this->assertStringContainsString('text/csv', (string) $r->headers->get('Content-Type'));

        $filas = $this->parsear_csv_con_punto_y_coma(substr($cuerpo, 3));

        $this->assertCount(3, $filas, 'Encabezado y dos ventas.');
        $this->assertSame(self::COLUMNAS['ventas'], $filas[0], 'Encabezado separado por punto y coma.');

        $this->assertSame([
            (string) $venta, '7', '2026-11-10 12:30:00', (string) $cliente, 'Perez', '20-1-1', '7', '8', '1', '1050,5000',
            '1000,00', '5,00', '1234,50', '600,00', '400,00', '0,00', '1', '', '', '',
        ], $filas[1], 'Coma decimal, dos decimales en plata, cuatro en cotizacion, vacio donde no hay dato.');

        $this->assertSame('1234567,89', $filas[2][12], 'Sin separador de miles.');
        $this->assertSame('-50,00', $filas[2][10], 'Un negativo sale con coma y sin comilla.');

        $this->assertStringNotContainsString('1234.50', $cuerpo, 'Ningun numero lleva punto decimal.');
    }

    /**
     * Sin `region` el CSV queda como siempre: coma como separador, punto decimal y sin BOM. Una region desconocida
     * es un error de pedido.
     *
     * @group api_datos
     * @test
     */
    public function test_csv_por_defecto_no_cambia_y_region_invalida_422()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas'])['clave'];

        $this->nueva_venta($this->dueno_a, '2026-11-10 12:30:00', ['total' => 1234.5]);

        $cuerpo = $this->cuerpo_de($this->datos('ventas', ['formato' => 'csv'], $clave)->assertStatus(200));

        $this->assertStringStartsNotWith("\xEF\xBB\xBF", $cuerpo, 'Por defecto, sin BOM.');
        $this->assertStringStartsWith('venta_id,numero,fecha,', $cuerpo, 'Por defecto, separado por comas.');
        $this->assertStringContainsString('1234.50', $cuerpo, 'Por defecto, punto decimal.');

        $r = $this->datos('ventas', ['formato' => 'csv', 'region' => 'xx'], $clave);

        $r->assertStatus(422);
        $this->assertSame('parametro_invalido', $r->json('code'));

        /* El JSON ignora la region: los numeros son numeros. */
        $json = $this->datos('ventas', ['region' => 'ar'], $clave);

        $json->assertStatus(200);
        $this->assertEqualsWithDelta(1234.5, $json->json('filas.0.total'), 0.001);
    }

    /**
     * Tope del CSV (bajado a 1.000 por configuracion): sin `despues_de`, 1.001 filas son un 422 con el mensaje; con
     * `desde` y `hasta` que lo acotan, un `limite` menor o `despues_de`, sigue como siempre; y con justo 1.000 filas
     * no hay error.
     *
     * @group api_datos
     * @test
     */
    public function test_csv_que_supera_el_tope_es_422_y_no_se_corta_en_silencio()
    {
        config(['api_datos.limite_csv' => 1000]);

        $clave = $this->crear_clave($this->dueno_a, ['ventas'])['clave'];

        $this->ventas_en_lote($this->dueno_a, 500, '2026-10-01 00:00:00');
        $this->ventas_en_lote($this->dueno_a, 501, '2026-10-05 00:00:00');

        $r = $this->datos('ventas', ['formato' => 'csv'], $clave);

        $r->assertStatus(422);
        $this->assertStringContainsString('application/json', (string) $r->headers->get('Content-Type'));
        $this->assertStringContainsString('Son más de 1.000 filas: acotá con desde y hasta (o usá la conexión paginada)', $this->texto_de_error($r));
        $this->assertNull($r->headers->get('X-Datos-Siguiente'));

        /* Acotado con fechas (los 501 del 5 de octubre): entra todo y sin cursor. */
        $acotado = $this->datos('ventas', ['formato' => 'csv', 'desde' => '2026-10-05', 'hasta' => '2026-10-05'], $clave);

        $acotado->assertStatus(200);
        $this->assertSame(502, count($this->parsear_csv($this->cuerpo_de($acotado))), 'Encabezado y 501 filas.');
        $this->assertNull($acotado->headers->get('X-Datos-Siguiente'));
    }

    /**
     * Lo que NO es un tope silencioso: `despues_de` (paginacion programatica) y un `limite` explicito menor siguen con
     * el cursor en el header; y justo el tope no es error.
     *
     * @group api_datos
     * @test
     */
    public function test_csv_con_cursor_o_limite_menor_sigue_con_el_header()
    {
        config(['api_datos.limite_csv' => 1000]);

        $clave = $this->crear_clave($this->dueno_a, ['ventas'])['clave'];

        $ids = $this->ventas_en_lote($this->dueno_a, 1001, '2026-10-01 00:00:00');

        /* Con despues_de: como siempre, 1.000 filas y el cursor. */
        $con_cursor = $this->datos('ventas', ['formato' => 'csv', 'despues_de' => 0], $clave);

        $con_cursor->assertStatus(200);
        $this->assertSame(1001, count($this->parsear_csv($this->cuerpo_de($con_cursor))), 'Encabezado y 1.000 filas.');
        $this->assertSame((string) $ids[999], (string) $con_cursor->headers->get('X-Datos-Siguiente'));

        /* Con un limite explicito menor al tope: tampoco es error. */
        $con_limite = $this->datos('ventas', ['formato' => 'csv', 'limite' => 100], $clave);

        $con_limite->assertStatus(200);
        $this->assertSame((string) $ids[99], (string) $con_limite->headers->get('X-Datos-Siguiente'));

        /* Justo el tope: sin error y sin cursor. */
        DB::table('sales')->where('id', $ids[1000])->delete();

        $justo = $this->datos('ventas', ['formato' => 'csv'], $clave);

        $justo->assertStatus(200);
        $this->assertSame(1001, count($this->parsear_csv($this->cuerpo_de($justo))), 'Encabezado y 1.000 filas.');
        $this->assertNull($justo->headers->get('X-Datos-Siguiente'));
    }

    /**
     * Produccion: el estado se resuelve aunque el estado lo haya sembrado otro usuario (catalogo), para cualquier
     * dueño; y cada dueño sigue viendo solo sus ordenes.
     *
     * @group api_datos
     * @test
     */
    public function test_produccion_resuelve_el_estado_de_un_catalogo_sembrado_por_otro_usuario()
    {
        $semilla = $this->crear_dueno('Semilla');

        $estado = (int) DB::table('production_batch_statuses')->insertGetId([
            'name' => 'En proceso', 'slug' => 'en-proceso-' . uniqid(), 'user_id' => $semilla->id,
            'created_at' => $this->ahora(), 'updated_at' => $this->ahora(),
        ]);

        $clave_a = $this->crear_clave($this->dueno_a, ['produccion'])['clave'];
        $clave_b = $this->crear_clave($this->dueno_b, ['produccion'])['clave'];

        $ordenes = [];

        foreach ([$this->dueno_a, $this->dueno_b] as $dueno) {
            $articulo = $this->nuevo_articulo($dueno, 'Pan de ' . $dueno->id);

            $ordenes[$dueno->id] = (int) DB::table('production_batches')->insertGetId([
                'user_id' => $dueno->id, 'article_id' => $articulo, 'production_batch_status_id' => $estado,
                'is_production_run' => 1, 'run_number' => 1, 'total_cost' => 100,
                'created_at' => '2026-11-14 08:00:00', 'updated_at' => '2026-11-14 08:00:00',
            ]);
        }

        foreach ([[$clave_a, $this->dueno_a, $this->dueno_b], [$clave_b, $this->dueno_b, $this->dueno_a]] as $caso) {
            $r = $this->datos('produccion', [], $caso[0]);

            $r->assertStatus(200);
            $this->assertCount(1, $r->json('filas'), 'Cada dueño ve solo su orden.');
            $this->assertSame($ordenes[$caso[1]->id], (int) $r->json('filas.0.orden_id'));
            $this->assertSame($estado, (int) $r->json('filas.0.estado_id'));
            $this->assertSame('En proceso', $r->json('filas.0.estado'), 'El estado no sale vacio aunque lo haya sembrado otro usuario.');
            $this->assertStringNotContainsString('Pan de ' . $caso[2]->id, $this->cuerpo_de($r), 'Ni un dato de la orden del otro dueño.');
        }
    }
}
