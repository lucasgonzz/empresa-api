<?php

namespace Tests\Import;

use App\Http\Controllers\Helpers\import\excel\OpenSpoutCompatible;
use App\Models\Address;
use App\Models\Article;
use App\Models\ImportHistory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Misión stock-minimo-alertas-e-import, corrección del hallazgo del Revisor (.mision/revision-import.log):
 * el vaciado del mínimo de una sucursal con la opción «dejar en blanco los valores cuya celda esté en blanco» no
 * puede desplazar al stock global, ni crear una fila de depósito vacía, ni romper «la última fila gana».
 *
 * Reglas que se miden (Excel real escrito con OpenSpout, importado por los dos endpoints reales de la SPA, y lo
 * guardado se lee directo de las tablas; sin mocks de código):
 *
 *   1. Con `stock_actual` numérico y el mínimo de la sucursal vacío (opción encendida), se aplican las dos cosas en
 *      el mismo flujo: el stock global se actualiza y el mínimo de la sucursal queda en NULL. Vale al actualizar un
 *      artículo y al crearlo.
 *   2. Vaciar un mínimo en blanco no crea una fila `address_article` vacía: ni para un artículo nuevo ni para uno
 *      que no tenía ese depósito.
 *   3. La prioridad previa se conserva: si la fila trae datos efectivos del depósito (cantidad, mínimo o máximo con
 *      valor), esos desplazan al stock global.
 *   4. Una fila que deja el mínimo en blanco y otra posterior del mismo artículo que vuelve EXPLÍCITAMENTE al valor
 *      original (general y de sucursal): gana la última, o sea el valor original.
 *
 * Requiere el tenant 900 de ImportTestCase: se corre con
 *   DB_DATABASE=empresa_testing_s4971 DB_USERNAME=empresa_testing_s4971 cc-pesado cc-php 7.4 vendor/bin/phpunit --filter StockMinimoYStockGlobalTest
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promoción de constructor, readonly, enum ni #[...].
 */
class StockMinimoYStockGlobalTest extends ImportTestCase
{
    const CALLE_A = 'zz Glo Dep A';
    const COLUMNA_MIN_A = 'min_zz_glo_dep_a';
    const COLUMNA_A = 'zz_glo_dep_a';

    /** @var \App\Models\Address */
    protected $dep_a;
    /** @var \App\Models\Article  Stock 4 repartido en el depósito A (cantidad 4, mínimo 3, sin máximo). Mínimo general 5. */
    protected $con_deposito;
    /** @var \App\Models\Article  Stock 4 global, sin ningún depósito. Mínimo general 5. */
    protected $sin_deposito;
    /** @var string */
    protected $carpeta;
    /** @var array */
    protected $copias_en_storage = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->carpeta = sys_get_temp_dir().'/stockglo_'.uniqid();
        mkdir($this->carpeta, 0777, true);

        $this->dep_a = Address::create(['street' => self::CALLE_A, 'user_id' => $this->tenant->id]);

        $this->con_deposito = $this->articulo('zz Glo con', 'zz-glo-1', 5, 4);
        $this->sin_deposito = $this->articulo('zz Glo sin', 'zz-glo-2', 5, 4);

        DB::table('address_article')->insert(['article_id' => $this->con_deposito->id, 'address_id' => $this->dep_a->id, 'amount' => 4, 'stock_min' => 3, 'stock_max' => null]);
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

    protected function articulo($nombre, $codigo_de_barras, $stock_min, $stock)
    {
        $article = new Article();
        $article->user_id = $this->tenant->id;
        $article->name = $nombre;
        $article->bar_code = $codigo_de_barras;
        $article->cost = 100;
        $article->stock_min = $stock_min;
        $article->stock = $stock;
        $article->status = 'active';
        $article->iva_id = 2;
        $article->save();

        return Article::find($article->id);
    }

    protected function xlsx(array $columnas, array $filas)
    {
        $ruta = $this->carpeta.'/'.uniqid('glo_').'.xlsx';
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
     * Importa por el endpoint real del flujo elegido (opción de blanco encendida en todas las columnas) y devuelve el ImportHistory.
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
            $nombre = uniqid('stockglo_modal_').'.xlsx';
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

    protected function stock_de($codigo_de_barras)
    {
        $valor = DB::table('articles')->where('user_id', $this->tenant->id)->where('bar_code', $codigo_de_barras)->value('stock');

        return is_null($valor) ? null : (float) $valor;
    }

    protected function id_de($codigo_de_barras)
    {
        return DB::table('articles')->where('user_id', $this->tenant->id)->where('bar_code', $codigo_de_barras)->value('id');
    }

    protected function pivots_de($codigo_de_barras)
    {
        return DB::table('address_article')->where('article_id', $this->id_de($codigo_de_barras))->where('address_id', $this->dep_a->id)->get();
    }

    protected function minimo_general($codigo_de_barras)
    {
        $valor = DB::table('articles')->where('user_id', $this->tenant->id)->where('bar_code', $codigo_de_barras)->value('stock_min');

        return is_null($valor) ? null : (int) $valor;
    }

    protected function minimo_de_sucursal($codigo_de_barras)
    {
        $valor = DB::table('address_article')->where('article_id', $this->id_de($codigo_de_barras))->where('address_id', $this->dep_a->id)->value('stock_min');

        return is_null($valor) ? null : (int) $valor;
    }

    /** @return array */
    public function flujos()
    {
        return [['clasico'], ['modal']];
    }

    /**
     * Regla 1, artículo que reparte por depósitos: el stock global del Excel se aplica y el mínimo de la sucursal vacío queda en NULL.
     *
     * @dataProvider flujos
     */
    public function test_stock_actual_y_minimo_de_sucursal_vacio_se_aplican_juntos_en_un_articulo_con_deposito($flujo)
    {
        $codigo = $this->con_deposito->bar_code;
        $ruta = $this->xlsx(['codigo_de_barras', 'stock_actual', self::COLUMNA_MIN_A], [[$codigo, 10, null]]);

        $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, 'stock_actual' => 2, self::COLUMNA_MIN_A => 3]);

        $this->assertNull($this->minimo_de_sucursal($codigo), 'El mínimo de la sucursal en blanco tiene que quedar en NULL.');
        $this->assertEquals(10.0, $this->stock_de($codigo), 'El stock_actual de la fila no puede descartarse porque el mínimo de la sucursal viene vacío.');
    }

    /**
     * Regla 1, artículo sin depósitos: el stock global se aplica y no nace ninguna fila de depósito.
     *
     * @dataProvider flujos
     */
    public function test_stock_actual_y_minimo_de_sucursal_vacio_en_un_articulo_sin_deposito_no_crean_pivote($flujo)
    {
        $codigo = $this->sin_deposito->bar_code;
        $ruta = $this->xlsx(['codigo_de_barras', 'stock_actual', self::COLUMNA_MIN_A], [[$codigo, 10, null]]);

        $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, 'stock_actual' => 2, self::COLUMNA_MIN_A => 3]);

        $this->assertEquals(10.0, $this->stock_de($codigo), 'El stock_actual de la fila se aplica.');
        $this->assertCount(0, $this->pivots_de($codigo), 'Vaciar un mínimo en blanco no puede crear una fila de depósito vacía.');
    }

    /**
     * Regla 1 y 2, artículo NUEVO: se crea con el stock global del Excel y sin fila de depósito.
     *
     * @dataProvider flujos
     */
    public function test_articulo_nuevo_con_stock_actual_y_minimo_de_sucursal_vacio_queda_con_stock_y_sin_pivote($flujo)
    {
        $ruta = $this->xlsx(['codigo_de_barras', 'nombre', 'costo', 'stock_actual', self::COLUMNA_MIN_A], [['zz-glo-nuevo', 'zz Glo nuevo', 50, 10, null]]);

        $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, 'nombre' => 2, 'costo' => 3, 'stock_actual' => 4, self::COLUMNA_MIN_A => 5]);

        $this->assertNotNull($this->id_de('zz-glo-nuevo'), 'El artículo nuevo se crea.');
        $this->assertEquals(10.0, $this->stock_de('zz-glo-nuevo'), 'El stock_actual del artículo nuevo se aplica.');
        $this->assertCount(0, $this->pivots_de('zz-glo-nuevo'), 'Un mínimo en blanco no crea una fila de depósito para un artículo nuevo.');
    }

    /**
     * Regla 2, sólo la columna del mínimo de la sucursal (sin stock_actual): ni un artículo nuevo ni uno sin ese depósito
     * reciben una fila de depósito vacía.
     *
     * @dataProvider flujos
     */
    public function test_minimo_de_sucursal_vacio_solo_no_crea_pivote_vacio($flujo)
    {
        $codigo = $this->sin_deposito->bar_code;
        $ruta = $this->xlsx(
            ['codigo_de_barras', 'nombre', 'costo', self::COLUMNA_MIN_A],
            [[$codigo, 'zz Glo sin', 100, null], ['zz-glo-nuevo-2', 'zz Glo nuevo 2', 50, null]]
        );

        $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, 'nombre' => 2, 'costo' => 3, self::COLUMNA_MIN_A => 4]);

        $this->assertNotNull($this->id_de('zz-glo-nuevo-2'), 'El artículo nuevo se crea.');
        $this->assertCount(0, $this->pivots_de($codigo), 'El artículo que no tenía el depósito no recibe una fila vacía.');
        $this->assertCount(0, $this->pivots_de('zz-glo-nuevo-2'), 'El artículo nuevo no recibe una fila de depósito vacía.');
    }

    /**
     * Regla 3 (verde a propósito): con datos efectivos del depósito (un mínimo con valor) en la misma fila, el stock
     * global del Excel sigue sin aplicarse, como siempre.
     *
     * @dataProvider flujos
     */
    public function test_los_datos_efectivos_del_deposito_siguen_desplazando_al_stock_global($flujo)
    {
        $codigo = $this->con_deposito->bar_code;
        $ruta = $this->xlsx(['codigo_de_barras', 'stock_actual', self::COLUMNA_MIN_A], [[$codigo, 10, 8]]);

        $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, 'stock_actual' => 2, self::COLUMNA_MIN_A => 3]);

        $this->assertSame(8, $this->minimo_de_sucursal($codigo), 'El mínimo con valor de la sucursal se escribe.');
        $this->assertEquals(4.0, $this->stock_de($codigo), 'Con datos del depósito en la fila, el stock global se ignora (prioridad previa).');
    }

    /**
     * Regla 4, mínimo general: blanco y después el valor original explícito. Gana la última fila: el 5 original.
     *
     * @dataProvider flujos
     */
    public function test_minimo_general_vuelve_al_valor_original_despues_de_un_blanco($flujo)
    {
        $codigo = $this->sin_deposito->bar_code;
        $ruta = $this->xlsx(['codigo_de_barras', 'stock_minimo'], [[$codigo, null], [$codigo, 5]]);

        $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, 'stock_minimo' => 2]);

        $this->assertSame(5, $this->minimo_general($codigo), 'La última fila vuelve al 5 original: tiene que ganar.');
    }

    /**
     * Regla 4, mínimo de la sucursal: blanco y después el valor original explícito. Gana el 3 original.
     *
     * @dataProvider flujos
     */
    public function test_minimo_de_sucursal_vuelve_al_valor_original_despues_de_un_blanco($flujo)
    {
        $codigo = $this->con_deposito->bar_code;
        $ruta = $this->xlsx(['codigo_de_barras', self::COLUMNA_MIN_A], [[$codigo, null], [$codigo, 3]]);

        $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, self::COLUMNA_MIN_A => 2]);

        $this->assertSame(3, $this->minimo_de_sucursal($codigo), 'La última fila vuelve al 3 original: tiene que ganar.');
    }
}
