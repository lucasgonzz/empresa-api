<?php

namespace Tests\Import;

use App\Http\Controllers\Helpers\import\excel\OpenSpoutCompatible;
use App\Models\Address;
use App\Models\Article;
use App\Models\ImportHistory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Misión stock-minimo-alertas-e-import: «la última fila gana» con el stock mínimo cuando el MISMO artículo
 * aparece dos veces en el Excel y una de las filas trae la celda del mínimo en blanco.
 *
 * El defecto (compuerta de importación): con la opción «dejar en blanco los valores cuya celda esté en blanco»
 * ENCENDIDA, el orden «número y después blanco» dejaba el número, porque el blanco se escribía al instante y el
 * UPDATE en bloque con el número (de la primera fila) pasaba después y lo pisaba. Y con el mínimo previo en NULL,
 * «número y después blanco» ni siquiera registraba el blanco (no hay diferencia contra NULL), así que quedaba el número.
 *
 * Regla que se mide: gana SIEMPRE la última fila del artículo en el lote, sea número o blanco, tenga el mínimo
 * previo un número o NULL, en el general (`articles.stock_min`) y en el de la sucursal (`address_article.stock_min`).
 * Además, un blanco sobre un mínimo que ya era NULL y sin cambio previo no crea una diferencia falsa en el historial.
 *
 * Mismo patrón que StockMinimoEnBlancoTest y RepetidosEnElArchivoTest: Excel real escrito con OpenSpout, importado
 * por los dos endpoints reales de la SPA (clásico y modal con IA), y lo guardado se lee directo de las tablas.
 * Sin mocks de código.
 *
 * Requiere el tenant 900 de ImportTestCase: se corre con
 *   DB_DATABASE=empresa_testing_s4971 DB_USERNAME=empresa_testing_s4971 cc-pesado cc-php 7.4 vendor/bin/phpunit --filter StockMinimoUltimaFilaTest
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promoción de constructor, readonly, enum ni #[...].
 */
class StockMinimoUltimaFilaTest extends ImportTestCase
{
    const CALLE_A = 'zz Ult Dep A';
    const COLUMNA_MIN_A = 'min_zz_ult_dep_a';

    /** @var \App\Models\Address */
    protected $dep_a;
    /** @var \App\Models\Article  Mínimo general 5 y de la sucursal 3. */
    protected $con_minimo;
    /** @var \App\Models\Article  Mínimo general NULL y de la sucursal NULL. */
    protected $sin_minimo;
    /** @var string */
    protected $carpeta;
    /** @var array */
    protected $copias_en_storage = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->carpeta = sys_get_temp_dir().'/stockult_'.uniqid();
        mkdir($this->carpeta, 0777, true);

        $this->dep_a = Address::create(['street' => self::CALLE_A, 'user_id' => $this->tenant->id]);

        $this->con_minimo = $this->articulo('zz Ult con', 'zz-ult-1', 5);
        $this->sin_minimo = $this->articulo('zz Ult sin', 'zz-ult-2', null);

        DB::table('address_article')->insert(['article_id' => $this->con_minimo->id, 'address_id' => $this->dep_a->id, 'amount' => 4, 'stock_min' => 3, 'stock_max' => 20]);
        DB::table('address_article')->insert(['article_id' => $this->sin_minimo->id, 'address_id' => $this->dep_a->id, 'amount' => 4, 'stock_min' => null, 'stock_max' => 20]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->carpeta.'/*') ?: [] as $archivo) {
            @unlink($archivo);
        }
        @rmdir($this->carpeta);
        foreach ($this->copias_en_storage as $copia) {
            @unlink($copia);
        }

        parent::tearDown();
    }

    protected function articulo($nombre, $codigo_de_barras, $stock_min)
    {
        $article = new Article();
        $article->user_id = $this->tenant->id;
        $article->name = $nombre;
        $article->bar_code = $codigo_de_barras;
        $article->cost = 100;
        $article->stock_min = $stock_min;
        $article->status = 'active';
        $article->iva_id = 2;
        $article->save();

        return Article::find($article->id);
    }

    protected function xlsx(array $columnas, array $filas)
    {
        $ruta = $this->carpeta.'/'.uniqid('ult_').'.xlsx';
        $writer = OpenSpoutCompatible::createXLSXWriter();
        $writer->openToFile($ruta);
        $writer->addRow(OpenSpoutCompatible::createRowFromArray($columnas));
        foreach ($filas as $fila) {
            $writer->addRow(OpenSpoutCompatible::createRowFromArray($fila));
        }
        $writer->close();

        return $ruta;
    }

    /**
     * Importa por el endpoint real del flujo elegido (opción de blanco encendida) y devuelve el ImportHistory.
     *
     * @param  string $flujo     'clasico' | 'modal'
     * @param  string $ruta      Ruta del .xlsx.
     * @param  array  $columnas  Propiedad => posición 1-based.
     * @return \App\Models\ImportHistory
     */
    protected function importar_xlsx($flujo, $ruta, array $columnas)
    {
        if ($flujo === 'clasico') {
            $copia = $this->carpeta.'/'.uniqid('copia_').'.xlsx';
            copy($ruta, $copia);
            $data = array_merge(
                ['models' => new UploadedFile($copia, basename($ruta), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                 'start_row' => 2, 'finish_row' => 99999, 'provider_id' => null],
                self::config_por_defecto()
            );
            foreach ($columnas as $propiedad => $posicion) {
                $data['prop_'.$propiedad] = $posicion;
                $data['blank_'.$propiedad] = 1;
            }
            $this->postJson('/api/article/excel/import', $data)->assertStatus(200);
        } else {
            $carpeta = storage_path('app/imported_files');
            if (!is_dir($carpeta)) {
                mkdir($carpeta, 0777, true);
            }
            $nombre = uniqid('stockult_modal_').'.xlsx';
            copy($ruta, $carpeta.'/'.$nombre);
            $this->copias_en_storage[] = $carpeta.'/'.$nombre;
            $columns = [];
            foreach ($columnas as $propiedad => $posicion) {
                $columns[$propiedad] = $posicion - 1;
            }
            $this->postJson('/api/ai-excel-import/import', [
                'excel_path' => 'imported_files/'.$nombre, 'model' => 'article', 'columns' => $columns,
                'start_row' => 2, 'finish_row' => 99999, 'provider_id' => null, 'create_and_edit' => true,
                'registrar_art_cre' => true, 'registrar_art_act' => true,
                'actualizar_por_provider_code' => true, 'actualizar_proveedor' => true,
                'permitir_provider_code_repetido' => true, 'permitir_provider_code_repetido_en_multi_providers' => true,
                'actualizar_articulos_de_otro_proveedor' => false, 'filas_repetidas_del_archivo' => 'productos_distintos',
                'vaciar_valores_en_blanco' => true,
            ])->assertStatus(200);
        }

        $import = ImportHistory::where('user_id', $this->tenant->id)->orderBy('id', 'DESC')->first();
        $this->assertNotNull($import, 'La importación no dejó ImportHistory.');
        $this->assertInvariantesDeConteo($import);

        return $import;
    }

    protected function minimo($articulo)
    {
        $valor = DB::table('articles')->where('id', $articulo->id)->value('stock_min');

        return is_null($valor) ? null : (int) $valor;
    }

    protected function minimo_de_sucursal($articulo)
    {
        $valor = DB::table('address_article')->where('article_id', $articulo->id)->where('address_id', $this->dep_a->id)->value('stock_min');

        return is_null($valor) ? null : (int) $valor;
    }

    /**
     * updated_props de cada entrada del historial de la importación para el artículo, en orden (el historial guarda una
     * fila por fila repetida del Excel; el rollback lee el `old` de cada una). Lista vacía si no fue actualizado.
     *
     * @return array
     */
    protected function filas_del_historial($import, $article_id)
    {
        $filas = [];

        foreach ($import->chunks()->orderBy('chunk_number')->get() as $chunk) {
            $props = DB::table('article_actualizados_article_import_result')
                ->where('article_import_result_id', $chunk->id)->where('article_id', $article_id)
                ->orderBy('id')->pluck('updated_props')->all();
            foreach ($props as $json) {
                $filas[] = json_decode($json, true);
            }
        }

        return $filas;
    }

    /**
     * Casos de «última fila gana» para el mínimo. Cada uno: flujo, artículo ('con'|'sin'), valores de las dos filas
     * (null = celda en blanco) y lo que tiene que quedar.
     *
     * @return array
     */
    public function casos()
    {
        $casos = [];
        foreach (['clasico', 'modal'] as $flujo) {
            foreach (['con', 'sin'] as $previo) {
                $casos[$flujo.' / previo '.$previo.' / número y después blanco'] = [$flujo, $previo, 7, null, null];
                $casos[$flujo.' / previo '.$previo.' / blanco y después número'] = [$flujo, $previo, null, 7, 7];
            }
        }

        return $casos;
    }

    protected function articulo_de($previo)
    {
        return $previo === 'con' ? $this->con_minimo : $this->sin_minimo;
    }

    /**
     * @dataProvider casos
     */
    public function test_minimo_general_gana_la_ultima_fila($flujo, $previo, $primera, $segunda, $esperado)
    {
        $articulo = $this->articulo_de($previo);
        $codigo = $articulo->bar_code;
        $ruta = $this->xlsx(['codigo_de_barras', 'stock_minimo'], [[$codigo, $primera], [$codigo, $segunda]]);

        $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, 'stock_minimo' => 2]);

        $this->assertSame($esperado, $this->minimo($articulo), 'Tiene que quedar el valor de la última fila del artículo.');
    }

    /**
     * @dataProvider casos
     */
    public function test_minimo_de_sucursal_gana_la_ultima_fila($flujo, $previo, $primera, $segunda, $esperado)
    {
        $articulo = $this->articulo_de($previo);
        $codigo = $articulo->bar_code;
        $ruta = $this->xlsx(['codigo_de_barras', self::COLUMNA_MIN_A], [[$codigo, $primera], [$codigo, $segunda]]);

        $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, self::COLUMNA_MIN_A => 2]);

        $this->assertSame($esperado, $this->minimo_de_sucursal($articulo), 'Tiene que quedar el valor de la última fila del artículo en la sucursal.');
    }

    /**
     * Historial y rollback: «número y después blanco» sobre un mínimo previo numérico deja UN diff 5 → NULL (no 5 → 7).
     *
     * @dataProvider flujos
     */
    public function test_el_historial_describe_el_cambio_neto_de_la_ultima_fila($flujo)
    {
        $codigo = $this->con_minimo->bar_code;
        $ruta = $this->xlsx(['codigo_de_barras', 'stock_minimo'], [[$codigo, 7], [$codigo, null]]);

        $import = $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, 'stock_minimo' => 2]);

        $filas = $this->filas_del_historial($import, $this->con_minimo->id);
        $this->assertNotEmpty($filas, 'El artículo cambió (5 → NULL): tiene que figurar como actualizado.');
        foreach ($filas as $props) {
            $this->assertEquals(5, $props['__diff__stock_min']['old'], 'Todas las filas del historial parten del 5 original (el rollback restaura 5).');
        }
        $ultima = end($filas);
        $this->assertNull($ultima['__diff__stock_min']['new'], 'La última fila del historial describe el estado final: 5 → NULL, no 5 → 7.');
    }

    /**
     * Mínimo que ya era NULL: un número y después un blanco termina en NULL, o sea SIN cambio neto. El historial no
     * puede decir que el mínimo pasó de NULL a 7 ni de NULL a NULL.
     *
     * @dataProvider flujos
     */
    public function test_blanco_sobre_null_pisa_el_numero_pendiente_sin_diferencia_falsa($flujo)
    {
        $codigo = $this->sin_minimo->bar_code;
        $ruta = $this->xlsx(['codigo_de_barras', 'stock_minimo'], [[$codigo, 7], [$codigo, null]]);

        $import = $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, 'stock_minimo' => 2]);

        $this->assertNull($this->minimo($this->sin_minimo));
        $filas = $this->filas_del_historial($import, $this->sin_minimo->id);
        $this->assertNotEmpty($filas);
        $ultima = end($filas);
        $this->assertArrayNotHasKey('__diff__stock_min', $ultima, 'El estado final es NULL, igual al original: la última fila no puede describir un cambio de mínimo.');
        $this->assertNull($ultima['stock_min'], 'La última fila lleva el NULL explícito que pisa el número pendiente.');
    }

    /**
     * Un blanco solo, sobre un mínimo que ya era NULL y sin cambio previo: no crea una diferencia falsa.
     *
     * @dataProvider flujos
     */
    public function test_blanco_solo_sobre_null_no_crea_un_cambio_falso($flujo)
    {
        $codigo = $this->sin_minimo->bar_code;
        $ruta = $this->xlsx(['codigo_de_barras', 'stock_minimo'], [[$codigo, null]]);

        $import = $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, 'stock_minimo' => 2]);

        $this->assertNull($this->minimo($this->sin_minimo));
        $this->assertSame([], $this->filas_del_historial($import, $this->sin_minimo->id), 'Sin cambio real el artículo no tiene que figurar como actualizado.');
    }

    /** @return array */
    public function flujos()
    {
        return [['clasico'], ['modal']];
    }
}
