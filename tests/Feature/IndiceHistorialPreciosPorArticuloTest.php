<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IndiceHistorialPreciosPorArticuloTest extends TestCase
{
    const MIGRACION = 'migrations/2026_12_03_150000_add_article_id_lookup_index_to_price_changes.php';
    const INDICE = 'price_changes_article_id_lookup_index';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('mysql', DB::connection()->getDriverName());
        require_once database_path(self::MIGRACION);

        // La tabla temporal sombrea el historial real solo en esta conexión.
        DB::statement('CREATE TEMPORARY TABLE price_changes (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            article_id BIGINT UNSIGNED NOT NULL,
            operacion_uuid CHAR(36) NULL,
            INDEX price_changes_operacion_uuid_index (operacion_uuid)
        ) ENGINE=InnoDB');
        DB::table('price_changes')->insert([
            ['article_id' => 937001, 'operacion_uuid' => null],
            ['article_id' => 937001, 'operacion_uuid' => null],
        ]);
    }

    protected function tearDown(): void
    {
        try {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS price_changes');
        } finally {
            parent::tearDown();
        }
    }

    public function test_buscar_historial_por_articulo_usa_el_indice_y_conserva_las_filas()
    {
        for ($inicio = 1; $inicio <= 4000; $inicio += 500) {
            $filas = [];
            for ($articulo = $inicio; $articulo < $inicio + 500; $articulo++) {
                $filas[] = ['article_id' => $articulo, 'operacion_uuid' => null];
            }
            DB::table('price_changes')->insert($filas);
        }

        $consulta = 'SELECT * FROM price_changes WHERE article_id = 937001 ORDER BY id ASC';
        $filasAntes = DB::select($consulta);
        $planAntes = DB::select('EXPLAIN ' . $consulta)[0];
        $this->assertGreaterThan(1000, (int) $planAntes->rows);

        (new \AddArticleIdLookupIndexToPriceChanges())->up();

        $planDespues = DB::select('EXPLAIN ' . $consulta)[0];
        $this->assertSame(self::INDICE, $planDespues->key);
        $this->assertSame('ref', $planDespues->type);
        $this->assertLessThan(10, (int) $planDespues->rows);
        $this->assertEquals($filasAntes, DB::select($consulta));
        $this->assertCount(2, $filasAntes);
    }

    public function test_subir_y_bajar_dos_veces_conserva_el_indice_preexistente_de_operacion()
    {
        $antes = DB::select('SHOW INDEX FROM price_changes');
        $migracion = new \AddArticleIdLookupIndexToPriceChanges();
        $migracion->up();
        $migracion->up();
        $indices = DB::select('SHOW INDEX FROM price_changes WHERE Key_name = ?', [self::INDICE]);
        $this->assertCount(1, $indices);
        $this->assertSame(1, (int) $indices[0]->Non_unique);

        $migracion->down();
        $migracion->down();
        $this->assertEquals($antes, DB::select('SHOW INDEX FROM price_changes'));
        $this->assertSame(2, DB::table('price_changes')->count());
    }

    /** @dataProvider indices_utiles_preexistentes */
    public function test_conserva_un_indice_util_instalado_fuera_de_la_migracion($nombre, $columnas)
    {
        DB::statement("ALTER TABLE price_changes ADD INDEX $nombre ($columnas)");
        $antes = DB::select('SHOW INDEX FROM price_changes');

        $migracion = new \AddArticleIdLookupIndexToPriceChanges();
        $migracion->up();
        $migracion->down();

        $this->assertEquals($antes, DB::select('SHOW INDEX FROM price_changes'));
    }

    public function indices_utiles_preexistentes()
    {
        return [
            'el índice instalado en Servian' => [self::INDICE, 'article_id'],
            'un compuesto con prefijo útil' => ['historial_articulo_operacion', 'article_id, operacion_uuid'],
        ];
    }

    public function test_un_indice_con_article_id_segundo_no_sustituye_el_indice_nuevo()
    {
        DB::statement('ALTER TABLE price_changes ADD INDEX historial_operacion_articulo (operacion_uuid, article_id)');
        $migracion = new \AddArticleIdLookupIndexToPriceChanges();
        $migracion->up();

        $this->assertCount(1, DB::select('SHOW INDEX FROM price_changes WHERE Key_name = ?', [self::INDICE]));
        $migracion->down();
        $this->assertCount(2, DB::select('SHOW INDEX FROM price_changes WHERE Key_name = ?', ['historial_operacion_articulo']));
    }
}
