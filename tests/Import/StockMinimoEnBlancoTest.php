<?php

namespace Tests\Import;

use App\Http\Controllers\Helpers\import\excel\OpenSpoutCompatible;
use App\Models\Address;
use App\Models\Article;
use App\Models\ImportHistory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Misión stock-minimo-alertas-e-import (cliente 17, puntos 10 y 11 del presupuesto de Servian):
 * importar un Excel con la columna de stock mínimo con TODAS las celdas en blanco.
 *
 * QUÉ SE PIDE (CA5/CA6/CA7). Con la opción «dejar en blanco los valores cuya celda esté en blanco»
 * ENCENDIDA, el mínimo (general `articles.stock_min` y por sucursal `address_article.stock_min`) tiene
 * que quedar en NULL —en blanco, no en 0— tenga o no valor antes. Con la opción APAGADA, la celda vacía
 * no toca el valor. Las demás columnas numéricas (costo, etc.) conservan la regla de siempre.
 *
 * Los dos caminos reales que usa la SPA se miden con el MISMO Excel (data provider `flujos`):
 *   - clásico: `POST /api/article/excel/import` con `prop_<columna>` y `blank_<columna>` por columna;
 *   - modal con IA: `POST /api/ai-excel-import/import` con `columns` y `vaciar_valores_en_blanco`.
 *
 * El Excel se escribe en el test, con datos ficticios, en un directorio temporal propio que se borra en
 * tearDown. Lo guardado se lee DIRECTO de las tablas. EN ROJO a propósito (commit «test: …»), salvo
 * T19 (y los casos «opción apagada» que ya andan), que caracterizan lo que hoy anda y NO se debe romper.
 *
 * Requiere el tenant 900 de ImportTestCase: se corre con
 *   DB_DATABASE=empresa_testing_s4971 DB_USERNAME=empresa_testing_s4971 cc-pesado cc-php 7.4 vendor/bin/phpunit --filter StockMinimoEnBlancoTest
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promoción de constructor, readonly, enum ni #[...].
 */
class StockMinimoEnBlancoTest extends ImportTestCase
{
    /** Calle de los depósitos del tenant (la columna del Excel es `min_<calle en minúsculas con _>`). */
    const CALLE_A = 'zz Min Dep A';
    const CALLE_B = 'zz Min Dep B';
    const COLUMNA_MIN_A = 'min_zz_min_dep_a';
    const COLUMNA_MAX_A = 'max_zz_min_dep_a';
    const COLUMNA_STOCK_A = 'zz_min_dep_a';

    /** @var \App\Models\Address */
    protected $dep_a;
    /** @var \App\Models\Address */
    protected $dep_b;
    /** @var \App\Models\Article  Mínimo 5, con depósitos A y B (mínimo 3 / máximo 20 / stock 4 y 2). */
    protected $art1;
    /** @var \App\Models\Article  Igual que art1. */
    protected $art2;
    /** @var \App\Models\Article  Sin mínimo general (null) y depósito A con mínimo 3. */
    protected $art3;
    /** @var string  Carpeta temporal propia de este test. */
    protected $carpeta;
    /** @var array  Archivos que se copiaron a storage/app para el modal. */
    protected $copias_en_storage = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->carpeta = sys_get_temp_dir().'/stockmin_'.uniqid();
        mkdir($this->carpeta, 0777, true);

        $this->dep_a = Address::create(['street' => self::CALLE_A, 'user_id' => $this->tenant->id]);
        $this->dep_b = Address::create(['street' => self::CALLE_B, 'user_id' => $this->tenant->id]);

        $this->art1 = $this->articulo('zz Min uno', 'zz-min-1', 5);
        $this->art2 = $this->articulo('zz Min dos', 'zz-min-2', 5);
        $this->art3 = $this->articulo('zz Min tres', 'zz-min-3', null);

        foreach ([$this->art1, $this->art2, $this->art3] as $articulo) {
            DB::table('address_article')->insert(['article_id' => $articulo->id, 'address_id' => $this->dep_a->id, 'amount' => 4, 'stock_min' => 3, 'stock_max' => 20]);
        }
        foreach ([$this->art1, $this->art2] as $articulo) {
            DB::table('address_article')->insert(['article_id' => $articulo->id, 'address_id' => $this->dep_b->id, 'amount' => 2, 'stock_min' => 3, 'stock_max' => 20]);
        }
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

    /** Artículo del tenant con costo 100, identificado por código de barras. */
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

    /**
     * Escribe el .xlsx de prueba con OpenSpout (mismo escritor que usan los fixtures).
     *
     * @param  array $columnas  Nombres de columna en orden (la posición es el índice + 1).
     * @param  array $filas     Listas de celdas en el mismo orden; null = celda en blanco.
     * @return string  Ruta absoluta.
     */
    protected function xlsx(array $columnas, array $filas)
    {
        $ruta = $this->carpeta.'/'.uniqid('min_').'.xlsx';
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
     * Importa por el endpoint real del flujo elegido y devuelve el ImportHistory.
     *
     * @param  string $flujo    'clasico' | 'modal'
     * @param  string $ruta     Ruta del .xlsx.
     * @param  array  $columnas Propiedad => posición 1-based (clave de columna de ProcessRow, ej. 'stock_minimo', 'min_zz_min_dep_a').
     * @param  bool   $vaciar   Opción «dejar en blanco los valores cuya celda esté en blanco» (todas las columnas mapeadas).
     * @return \App\Models\ImportHistory
     */
    protected function importar_xlsx($flujo, $ruta, array $columnas, $vaciar)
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
                if ($vaciar) {
                    $data['blank_'.$propiedad] = 1;
                }
            }
            $this->postJson('/api/article/excel/import', $data)->assertStatus(200);
        } else {
            $carpeta = storage_path('app/imported_files');
            if (!is_dir($carpeta)) {
                mkdir($carpeta, 0777, true);
            }
            $nombre = uniqid('stockmin_modal_').'.xlsx';
            copy($ruta, $carpeta.'/'.$nombre);
            $this->copias_en_storage[] = $carpeta.'/'.$nombre;
            $columns = [];
            foreach ($columnas as $propiedad => $posicion) {
                $columns[$propiedad] = $posicion - 1;
            }
            $this->postJson('/api/ai-excel-import/import', array_merge([
                'excel_path' => 'imported_files/'.$nombre, 'model' => 'article', 'columns' => $columns,
                'start_row' => 2, 'finish_row' => 99999, 'provider_id' => null, 'create_and_edit' => true,
                'registrar_art_cre' => true, 'registrar_art_act' => true,
                'actualizar_por_provider_code' => true, 'actualizar_proveedor' => true,
                'permitir_provider_code_repetido' => true, 'permitir_provider_code_repetido_en_multi_providers' => true,
                'actualizar_articulos_de_otro_proveedor' => false, 'filas_repetidas_del_archivo' => 'productos_distintos',
            ], $vaciar ? ['vaciar_valores_en_blanco' => true] : []))->assertStatus(200);
        }

        $import = ImportHistory::where('user_id', $this->tenant->id)->orderBy('id', 'DESC')->first();
        $this->assertNotNull($import, 'La importación no dejó ImportHistory.');
        $this->assertInvariantesDeConteo($import);

        return $import;
    }

    /** `articles.stock_min` crudo (null = en blanco, 0 = cero). */
    protected function minimo($articulo)
    {
        $valor = DB::table('articles')->where('id', $articulo->id)->value('stock_min');

        return is_null($valor) ? null : (int) $valor;
    }

    /** `address_article.stock_min` / `stock_max` crudos del artículo en un depósito. */
    protected function pivot_de($articulo, $deposito)
    {
        $fila = DB::table('address_article')->where('article_id', $articulo->id)->where('address_id', $deposito->id)->first();
        $this->assertNotNull($fila, 'Falta la fila de depósito del artículo.');

        return $fila;
    }

    /** @return array [[flujo]] — los dos caminos reales de la SPA. */
    public function flujos()
    {
        return [['clasico'], ['modal']];
    }

    // ==========================================================================================
    //  CA5 / CA6 — mínimo general
    // ==========================================================================================

    /**
     * T15: columna «stock mínimo» presente con TODAS las celdas vacías y la opción encendida: los que tenían 5
     * quedan en blanco (NULL), no en 0. El que ya estaba en blanco sigue en blanco. El costo no se toca.
     *
     * @dataProvider flujos
     */
    public function test_T15_minimo_general_vacio_con_la_opcion_encendida_queda_null_y_no_cero($flujo)
    {
        $ruta = $this->xlsx(['codigo_de_barras', 'stock_minimo'], [['zz-min-1', null], ['zz-min-2', null], ['zz-min-3', null]]);

        $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, 'stock_minimo' => 2], true);

        $this->assertNull($this->minimo($this->art1), 'Tenía 5: tiene que quedar en blanco (NULL), no en 0.');
        $this->assertNull($this->minimo($this->art2), 'Tenía 5: tiene que quedar en blanco (NULL), no en 0.');
        $this->assertNull($this->minimo($this->art3), 'Ya estaba en blanco: sigue en blanco, no pasa a 0.');
        $this->assertDecimal(100, DB::table('articles')->where('id', $this->art1->id)->value('cost'), 'La importación no tiene que tocar el costo.');
    }

    /**
     * T16: el mismo Excel con la opción APAGADA: los mínimos quedan como estaban.
     *
     * @dataProvider flujos
     */
    public function test_T16_minimo_general_vacio_con_la_opcion_apagada_no_toca_el_valor($flujo)
    {
        $ruta = $this->xlsx(['codigo_de_barras', 'stock_minimo'], [['zz-min-1', null], ['zz-min-2', null], ['zz-min-3', null]]);

        $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, 'stock_minimo' => 2], false);

        $this->assertSame(5, $this->minimo($this->art1));
        $this->assertSame(5, $this->minimo($this->art2));
        $this->assertNull($this->minimo($this->art3));
    }

    // ==========================================================================================
    //  CA5 / CA6 — mínimo por sucursal
    // ==========================================================================================

    /** Excel con la columna del mínimo del depósito A vacía y tres variantes de las demás celdas. */
    protected function xlsx_de_sucursal_con_minimo_vacio()
    {
        return $this->xlsx(
            ['codigo_de_barras', self::COLUMNA_STOCK_A, self::COLUMNA_MIN_A, self::COLUMNA_MAX_A],
            [
                // art1: stock y máximo con valor, mínimo vacío (el mínimo NO puede borrarse con la opción apagada).
                ['zz-min-1', 4, null, 9],
                // art2: las tres celdas del depósito vacías (con la opción encendida hay que vaciar igual el mínimo).
                ['zz-min-2', null, null, null],
                // art3: mínimo y máximo vacíos, sólo el stock con valor.
                ['zz-min-3', 4, null, null],
            ]
        );
    }

    protected function columnas_de_sucursal()
    {
        return ['codigo_de_barras' => 1, self::COLUMNA_STOCK_A => 2, self::COLUMNA_MIN_A => 3, self::COLUMNA_MAX_A => 4];
    }

    /**
     * T17: mínimo de sucursal vacío con la opción encendida queda NULL en los tres casos (con stock y máximo
     * con valor; con todas las celdas vacías; con sólo el stock con valor). El otro depósito no se toca.
     *
     * @dataProvider flujos
     */
    public function test_T17_minimo_de_sucursal_vacio_con_la_opcion_encendida_queda_null_con_las_demas_celdas_vacias_y_con_valor($flujo)
    {
        $this->importar_xlsx($flujo, $this->xlsx_de_sucursal_con_minimo_vacio(), $this->columnas_de_sucursal(), true);

        foreach ([$this->art1, $this->art2, $this->art3] as $articulo) {
            $this->assertNull($this->pivot_de($articulo, $this->dep_a)->stock_min, 'El mínimo de la sucursal tiene que quedar en blanco (NULL), no en 0 ni conservado.');
        }
        // El máximo con valor se escribe igual.
        $this->assertEquals(9, $this->pivot_de($this->art1, $this->dep_a)->stock_max);
        // La otra sucursal no estaba en el Excel: no se toca.
        $this->assertEquals(3, $this->pivot_de($this->art1, $this->dep_b)->stock_min);
        $this->assertEquals(3, $this->pivot_de($this->art2, $this->dep_b)->stock_min);
        // Y el mínimo general, que no está mapeado, tampoco.
        $this->assertSame(5, $this->minimo($this->art1));
    }

    /**
     * T17b: un Excel con SÓLO la columna del mínimo de la sucursal y todas sus celdas vacías (el pedido del
     * cliente, tal cual) con la opción encendida deja todos esos mínimos en blanco.
     *
     * @dataProvider flujos
     */
    public function test_T17b_solo_la_columna_del_minimo_de_sucursal_toda_vacia_con_la_opcion_encendida($flujo)
    {
        $ruta = $this->xlsx(['codigo_de_barras', self::COLUMNA_MIN_A], [['zz-min-1', null], ['zz-min-2', null], ['zz-min-3', null]]);

        $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, self::COLUMNA_MIN_A => 2], true);

        foreach ([$this->art1, $this->art2, $this->art3] as $articulo) {
            $this->assertNull($this->pivot_de($articulo, $this->dep_a)->stock_min);
        }
        $this->assertEquals(20, $this->pivot_de($this->art1, $this->dep_a)->stock_max, 'El máximo no estaba en el Excel: no se toca.');
        $this->assertEquals(3, $this->pivot_de($this->art1, $this->dep_b)->stock_min);
    }

    /**
     * T18: con la opción APAGADA el mínimo de sucursal vacío se conserva aunque el máximo o el stock traigan valor
     * (hoy un máximo con valor lo borra: la celda vacía se escribe como NULL).
     *
     * @dataProvider flujos
     */
    public function test_T18_minimo_de_sucursal_vacio_con_la_opcion_apagada_se_conserva_aunque_el_maximo_traiga_valor($flujo)
    {
        $this->importar_xlsx($flujo, $this->xlsx_de_sucursal_con_minimo_vacio(), $this->columnas_de_sucursal(), false);

        foreach ([$this->art1, $this->art2, $this->art3] as $articulo) {
            $this->assertEquals(3, $this->pivot_de($articulo, $this->dep_a)->stock_min, 'Con la opción apagada, la celda vacía no puede tocar el mínimo de la sucursal.');
        }
        $this->assertEquals(9, $this->pivot_de($this->art1, $this->dep_a)->stock_max, 'El máximo con valor se escribe.');
        $this->assertEquals(3, $this->pivot_de($this->art1, $this->dep_b)->stock_min);
    }

    // ==========================================================================================
    //  CA7 — no regresión
    // ==========================================================================================

    /**
     * T19 (verde a propósito): las demás columnas numéricas conservan la regla de siempre con la opción encendida:
     * una celda vacía de costo sobre un costo con número lo deja en 0 (no en NULL). Sólo los mínimos cambian de regla.
     *
     * @dataProvider flujos
     */
    public function test_T19_otras_columnas_numericas_conservan_la_regla_vieja_con_la_opcion_encendida($flujo)
    {
        $ruta = $this->xlsx(['codigo_de_barras', 'costo'], [['zz-min-1', null], ['zz-min-2', null]]);

        $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, 'costo' => 2], true);

        foreach ([$this->art1, $this->art2] as $articulo) {
            $costo = DB::table('articles')->where('id', $articulo->id)->value('cost');
            $this->assertNotNull($costo, 'El costo vacío con la opción encendida sigue pasando a 0 (regla vieja), no a NULL.');
            $this->assertDecimal(0, $costo);
        }
        // Y sin mapear el mínimo, el mínimo no se toca.
        $this->assertSame(5, $this->minimo($this->art1));
    }

    /**
     * T20: un número en la celda del mínimo se escribe (general y de sucursal), y un NULL contra NULL sigue en NULL
     * (no se vuelve 0), con la opción encendida.
     *
     * @dataProvider flujos
     */
    public function test_T20_un_numero_en_el_minimo_se_escribe_y_un_null_contra_null_no_genera_diferencia($flujo)
    {
        $ruta = $this->xlsx(
            ['codigo_de_barras', 'stock_minimo', self::COLUMNA_MIN_A],
            [['zz-min-1', 7, 6], ['zz-min-2', null, null], ['zz-min-3', null, 8]]
        );

        $this->importar_xlsx($flujo, $ruta, ['codigo_de_barras' => 1, 'stock_minimo' => 2, self::COLUMNA_MIN_A => 3], true);

        $this->assertSame(7, $this->minimo($this->art1), 'Un número en la celda se escribe.');
        $this->assertNull($this->minimo($this->art2), 'Vacío con opción encendida: en blanco.');
        $this->assertNull($this->minimo($this->art3), 'Ya era NULL y la celda está vacía: sigue NULL, no 0.');
        $this->assertEquals(6, $this->pivot_de($this->art1, $this->dep_a)->stock_min);
        $this->assertNull($this->pivot_de($this->art2, $this->dep_a)->stock_min);
        $this->assertEquals(8, $this->pivot_de($this->art3, $this->dep_a)->stock_min);
    }
}
