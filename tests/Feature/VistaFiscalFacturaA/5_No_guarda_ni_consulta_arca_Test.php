<?php

namespace Tests\Feature\VistaFiscalFacturaA;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * CA13 de la misión soporte-t205-m75: revisar los montos antes de guardar NO crea ventas ni comprobantes, no
 * escribe nada y no sale a internet ni a ARCA.
 *
 * Se mide de cuatro formas independientes:
 *   1. La cantidad de filas de las tablas que una venta o una emisión escribirían, antes y después de tres
 *      previsualizaciones (ok, faltan datos y 422).
 *   2. Que durante el request no corra ningún INSERT, UPDATE ni DELETE sobre esas tablas (`DB::listen`).
 *   3. Que no salga ninguna petición HTTP (`Http::fake()` + `Http::assertNothingSent()`).
 *   4. Un escaneo del código fuente nuevo de la API: nada que guarde, emita o hable con ARCA, y sí el cálculo
 *      de la emisión (`getImportes`).
 */
class No_guarda_ni_consulta_arca_Test extends VistaFiscalFacturaATestCase
{
    /**
     * Tres consultas de resultados distintos: un cálculo ok, uno con datos faltantes y uno inválido (422).
     *
     * @return array  Lista de payloads con su estado HTTP esperado: [[payload, http], ...].
     */
    protected function tres_consultas()
    {
        $con_alicuota_desconocida = $this->items_e1();
        $con_alicuota_desconocida[] = $this->renglon($this->articulo_al_50(), 100, 1);

        return [
            [$this->payload($this->items_e1()), 200],
            [$this->payload($con_alicuota_desconocida), 200],
            [$this->payload($this->items_e1(), ['afip_information_id' => 99999999]), 422],
        ];
    }

    /**
     * La cantidad de filas de las tablas de venta y emisión no cambia, ni el stock de los artículos.
     *
     * @return void
     */
    public function test_no_cambia_filas()
    {
        $consultas = $this->tres_consultas();

        $filas_antes = $this->conteo_de_filas();
        $stock_antes = $this->martillo()->fresh()->stock;

        foreach ($consultas as $consulta) {
            $this->previsualizar($consulta[0])->assertStatus($consulta[1]);
        }

        $this->assertSame($filas_antes, $this->conteo_de_filas(), 'La previsualización no crea ventas, comprobantes ni movimientos.');
        $this->assertEquals($stock_antes, $this->martillo()->fresh()->stock, 'Ni descuenta stock.');
    }

    /**
     * Durante el request no corre ningún INSERT, UPDATE ni DELETE sobre las tablas de venta y emisión.
     *
     * El filtro es por tabla (no por `users` ni `personal_access_tokens`, que el middleware de sesión puede
     * tocar). Se exige además que el endpoint responda y consulte la base: un 404 sin queries daría verde en falso.
     *
     * @return void
     */
    public function test_no_escribe_durante_el_request()
    {
        $tablas = $this->tablas_que_no_se_tocan();

        // Escrituras vistas sobre las tablas vigiladas y cantidad total de queries (para no pasar en vacío).
        $escrituras = [];
        $queries = 0;

        DB::listen(function ($query) use (&$escrituras, &$queries, $tablas) {

            $queries++;

            if (preg_match('/^\s*(insert\s+into|update|delete\s+from)\s+[`"]?(\w+)[`"]?/i', $query->sql, $partes)) {

                if (in_array(strtolower($partes[2]), $tablas, true)) {
                    $escrituras[] = $query->sql;
                }
            }
        });

        foreach ($this->tres_consultas() as $consulta) {
            $this->previsualizar($consulta[0])->assertStatus($consulta[1]);
        }

        $this->assertGreaterThan(0, $queries, 'El endpoint tiene que haber leído de la base.');
        $this->assertSame([], $escrituras, 'Escrituras sobre tablas de venta o emisión: '.json_encode($escrituras));
    }

    /**
     * No sale ninguna petición HTTP durante la previsualización (ni a ARCA ni a otro servicio).
     *
     * @return void
     */
    public function test_no_hace_http_saliente()
    {
        Http::fake();

        foreach ($this->tres_consultas() as $consulta) {
            $this->previsualizar($consulta[0])->assertStatus($consulta[1]);
        }

        Http::assertNothingSent();
    }

    /**
     * El código nuevo de la API no referencia nada que guarde, emita o consulte a ARCA, y sí reutiliza el
     * cálculo de la emisión. Se escanea sin comentarios ni docblocks (que pueden nombrar lo prohibido para
     * explicar que NO se usa).
     *
     * @return void
     */
    public function test_el_codigo_no_llama_a_arca_ni_escribe()
    {
        $base = dirname(__DIR__, 3).'/app/Http/Controllers/';

        $archivos = [
            $base.'SaleFiscalPreviewController.php',
            $base.'Helpers/sale/SaleFiscalPreviewHelper.php',
            $base.'Helpers/sale/DraftSaleForFiscalPreview.php',
        ];

        $prohibidos = [
            'AfipWsfeHelper', 'AfipWSAAHelper', 'AfipWsHelper', 'MakeAfipTicket', 'SoapClient',
            '->save(', '::create(', '->attach(', '->update(',
        ];

        $codigo_completo = '';

        foreach ($archivos as $archivo) {

            $this->assertFileExists($archivo, 'Falta un archivo del endpoint.');

            $codigo = $this->codigo_sin_comentarios(file_get_contents($archivo));

            foreach ($prohibidos as $texto) {
                $this->assertFalse(strpos($codigo, $texto) !== false, basename($archivo).' no puede contener "'.$texto.'".');
            }

            $codigo_completo .= $codigo;
        }

        $this->assertTrue(strpos($codigo_completo, 'getImportes') !== false, 'Tiene que reutilizar AfipHelper::getImportes() de la emisión.');
    }

    /**
     * Devuelve el código PHP sin comentarios ni docblocks.
     *
     * @param  string  $fuente
     * @return string
     */
    protected function codigo_sin_comentarios($fuente)
    {
        $resultado = '';

        foreach (token_get_all($fuente) as $token) {

            if (is_array($token)) {

                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }

                $resultado .= $token[1];

            } else {
                $resultado .= $token;
            }
        }

        return $resultado;
    }
}
