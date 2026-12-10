<?php

namespace Tests\Feature\Autopartes;

use App\Http\Controllers\Helpers\VehicleFitmentHelper;
use Illuminate\Support\Facades\DB;

/**
 * CA12 — contrato con la tienda, verificado contra la base: columnas, tipos, nulabilidad, defaults e índices de
 * PLAN §2.1 leídos de information_schema, y la consulta R3 de §2.3 en SQL crudo (la misma que tiene que escribir
 * tienda-api) con los mismos ids que `VehicleFitmentHelper::article_ids`.
 *
 * Antes de implementar fallan porque las tablas, columnas e índices no existen y la clase del helper tampoco.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
class AutopartesSchemaContractTest extends AutopartesTestCase
{
    /**
     * Lee una columna de information_schema (null si no existe).
     *
     * @param string $table
     * @param string $column
     * @return object|null
     */
    private function column(string $table, string $column)
    {
        $rows = DB::select(
            'SELECT DATA_TYPE AS data_type, COLUMN_TYPE AS column_type, IS_NULLABLE AS is_nullable, COLUMN_DEFAULT AS column_default, '
            . 'CHARACTER_MAXIMUM_LENGTH AS max_length, COLLATION_NAME AS collation_name, ORDINAL_POSITION AS position, EXTRA AS extra '
            . 'FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [DB::connection()->getDatabaseName(), $table, $column]
        );

        return $rows[0] ?? null;
    }

    /**
     * Verifica una columna del contrato.
     *
     * @param string $table
     * @param string $column
     * @param array $expected Claves: type, unsigned, nullable, default (sólo si se exige), length, collation.
     * @return void
     */
    private function assert_column(string $table, string $column, array $expected): void
    {
        $actual = $this->column($table, $column);
        $label = "{$table}.{$column}";
        $this->assertNotNull($actual, "Falta la columna {$label}.");
        $this->assertSame($expected['type'], strtolower($actual->data_type), "{$label}: tipo.");
        $this->assertSame(
            !empty($expected['unsigned']),
            strpos(strtolower($actual->column_type), 'unsigned') !== false,
            "{$label}: unsigned."
        );
        $this->assertSame(!empty($expected['nullable']) ? 'YES' : 'NO', $actual->is_nullable, "{$label}: nulabilidad.");
        if (array_key_exists('default', $expected)) {
            $this->assertSame((string) $expected['default'], trim((string) $actual->column_default, "'"), "{$label}: default.");
        }
        if (isset($expected['length'])) {
            $this->assertSame($expected['length'], (int) $actual->max_length, "{$label}: longitud.");
        }
        if (isset($expected['collation'])) {
            $this->assertSame($expected['collation'], $actual->collation_name, "{$label}: colación.");
        }
    }

    /**
     * Índices de una tabla: nombre => [unique, columnas en orden].
     *
     * @param string $table
     * @return array
     */
    private function indexes(string $table): array
    {
        $rows = DB::select(
            'SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique, SEQ_IN_INDEX AS seq, COLUMN_NAME AS col '
            . 'FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [DB::connection()->getDatabaseName(), $table]
        );
        $indexes = [];
        foreach ($rows as $row) {
            $indexes[$row->name]['unique'] = (int) $row->non_unique === 0;
            $indexes[$row->name]['columns'][] = $row->col;
        }

        return $indexes;
    }

    /**
     * Verifica que un índice exista con su unicidad y sus columnas, en ese orden.
     *
     * @param string $table
     * @param string $name
     * @param bool $unique
     * @param array $columns
     * @return void
     */
    private function assert_index(string $table, string $name, bool $unique, array $columns): void
    {
        $indexes = $this->indexes($table);
        $this->assertArrayHasKey($name, $indexes, "Falta el índice {$table}.{$name}.");
        $this->assertSame($unique, $indexes[$name]['unique'], "{$table}.{$name}: unicidad.");
        $this->assertSame($columns, $indexes[$name]['columns'], "{$table}.{$name}: columnas.");
    }

    /**
     * CA12 — el esquema coincide con el contrato de PLAN §2.1.
     *
     * @return void
     */
    public function test_esquema_coincide_con_el_contrato(): void
    {
        $big = ['type' => 'bigint', 'unsigned' => true];

        // vehicle_versions
        $this->assert_column('vehicle_versions', 'id', $big);
        $this->assertStringContainsString('auto_increment', strtolower($this->column('vehicle_versions', 'id')->extra));
        $this->assert_column('vehicle_versions', 'user_id', $big);
        $this->assert_column('vehicle_versions', 'vehicle_model_id', $big);
        $this->assert_column('vehicle_versions', 'name', ['type' => 'varchar', 'length' => 80]);
        $this->assert_column('vehicle_versions', 'normalized_name', ['type' => 'varchar', 'length' => 80, 'collation' => 'utf8mb4_bin']);
        $this->assert_column('vehicle_versions', 'created_at', ['type' => 'timestamp', 'nullable' => true]);
        $this->assert_column('vehicle_versions', 'updated_at', ['type' => 'timestamp', 'nullable' => true]);
        $this->assert_index('vehicle_versions', 'vv_model_name_uq', true, ['user_id', 'vehicle_model_id', 'normalized_name']);

        // article_vehicle_compatibilities.vehicle_version_id: NOT NULL DEFAULT 0, justo después del modelo.
        $this->assert_column('article_vehicle_compatibilities', 'vehicle_version_id', $big + ['default' => 0]);
        $this->assertSame(
            (int) $this->column('article_vehicle_compatibilities', 'vehicle_model_id')->position + 1,
            (int) $this->column('article_vehicle_compatibilities', 'vehicle_version_id')->position,
            'vehicle_version_id va después de vehicle_model_id.'
        );
        $this->assert_index('article_vehicle_compatibilities', 'avc_article_ver_range_uq', true, [
            'user_id', 'article_id', 'vehicle_model_id', 'vehicle_version_id', 'year_from', 'year_to',
        ]);
        $this->assert_index('article_vehicle_compatibilities', 'avc_version_idx', false, ['user_id', 'vehicle_version_id']);
        $this->assert_index('article_vehicle_compatibilities', 'avc_model_year_idx', false, ['user_id', 'vehicle_model_id', 'year_from', 'year_to']);
        $this->assertArrayNotHasKey('avc_article_range_uq', $this->indexes('article_vehicle_compatibilities'), 'El único viejo sin versión se reemplaza.');

        // article_reference_codes
        $this->assert_column('article_reference_codes', 'id', $big);
        $this->assert_column('article_reference_codes', 'user_id', $big);
        $this->assert_column('article_reference_codes', 'article_id', $big);
        $this->assert_column('article_reference_codes', 'code', ['type' => 'varchar', 'length' => 80]);
        $this->assert_column('article_reference_codes', 'normalized_code', ['type' => 'varchar', 'length' => 80, 'collation' => 'utf8mb4_bin']);
        $this->assert_column('article_reference_codes', 'source', ['type' => 'varchar', 'length' => 10, 'default' => 'manual']);
        $this->assert_column('article_reference_codes', 'created_at', ['type' => 'timestamp', 'nullable' => true]);
        $this->assert_index('article_reference_codes', 'arc_article_code_uq', true, ['user_id', 'article_id', 'normalized_code']);
        $this->assert_index('article_reference_codes', 'arc_owner_code_idx', false, ['user_id', 'normalized_code']);

        // buyer_vehicles
        $this->assert_column('buyer_vehicles', 'id', $big);
        $this->assert_column('buyer_vehicles', 'user_id', $big);
        $this->assert_column('buyer_vehicles', 'buyer_id', $big);
        foreach (['vehicle_brand_id', 'vehicle_model_id', 'vehicle_version_id'] as $nullable_id) {
            $this->assert_column('buyer_vehicles', $nullable_id, $big + ['nullable' => true]);
        }
        $this->assert_column('buyer_vehicles', 'brand_text', ['type' => 'varchar', 'length' => 80]);
        $this->assert_column('buyer_vehicles', 'model_text', ['type' => 'varchar', 'length' => 80]);
        $this->assert_column('buyer_vehicles', 'version_text', ['type' => 'varchar', 'length' => 80, 'nullable' => true]);
        $this->assert_column('buyer_vehicles', 'year', ['type' => 'smallint', 'unsigned' => true, 'nullable' => true]);
        $this->assert_column('buyer_vehicles', 'plate', ['type' => 'varchar', 'length' => 12, 'nullable' => true]);
        $this->assert_column('buyer_vehicles', 'alias', ['type' => 'varchar', 'length' => 60, 'nullable' => true]);
        $this->assert_column('buyer_vehicles', 'is_default', ['type' => 'tinyint', 'default' => 0]);
        $this->assert_index('buyer_vehicles', 'bv_owner_buyer_idx', false, ['user_id', 'buyer_id']);
        $this->assert_index('buyer_vehicles', 'bv_owner_model_idx', false, ['user_id', 'vehicle_model_id']);

        // users.equivalences_share_vehicles: boolean, encendida por defecto.
        $this->assert_column('users', 'equivalences_share_vehicles', ['type' => 'tinyint', 'default' => 1]);

        // vehicle_compatibility_imports: tipo y modo de la importación.
        $this->assert_column('vehicle_compatibility_imports', 'kind', ['type' => 'varchar', 'length' => 20, 'default' => 'compatibilities']);
        $this->assert_column('vehicle_compatibility_imports', 'mode', ['type' => 'varchar', 'length' => 10, 'default' => 'add']);
    }

    /**
     * Las tablas nuevas son InnoDB y ninguna tabla del contrato tiene claves foráneas (regla de migraciones).
     *
     * @return void
     */
    public function test_tablas_innodb_y_sin_claves_foraneas(): void
    {
        $database = DB::connection()->getDatabaseName();
        $tables = ['vehicle_versions', 'article_reference_codes', 'buyer_vehicles', 'article_vehicle_compatibilities'];

        foreach (['vehicle_versions', 'article_reference_codes', 'buyer_vehicles'] as $table) {
            $engine = DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', $database)->where('TABLE_NAME', $table)->value('ENGINE');
            $this->assertSame('InnoDB', $engine, "{$table} tiene que ser InnoDB.");
        }

        $foreign_keys = DB::table('information_schema.KEY_COLUMN_USAGE')->where('TABLE_SCHEMA', $database)
            ->whereIn('TABLE_NAME', $tables)->whereNotNull('REFERENCED_TABLE_NAME')->count();
        $this->assertSame(0, $foreign_keys, 'Sin foreign keys en las tablas de autopartes.');

        $migration = base_path('database/migrations/2026_12_15_100000_add_autopartes_versions_equivalences_and_buyer_vehicles.php');
        $this->assertFileExists($migration);
        $source = file_get_contents($migration);
        $this->assertSame(0, preg_match('/->foreign\(|constrained\(|->references\(/', $source), 'La migración no usa foreign keys.');
        $this->assertStringContainsString('hasTable', $source, 'La migración es reanudable: cada paso con su guarda.');
    }

    /**
     * Escenario de herencia del contrato: A (5U0, Gol 2008–2012), B (5U0 y Z9, sin propias), C (5U0, Palio),
     * D (Z9, sin propias), E (E77, Gol 2008–2012 sólo versión 1.6 8V) y F (E77, sin propias).
     *
     * @return array [articles, gol_id, palio_id, version_16_id, version_14_id]
     */
    private function contract_scenario(): array
    {
        $gol = $this->make_model($this->make_brand('Volkswagen'), 'Gol');
        $palio = $this->make_model($this->make_brand('Fiat'), 'Palio');
        $version_16 = $this->make_version($gol, '1.6 8V');
        $version_14 = $this->make_version($gol, '1.4');
        $articles = [];
        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $letter) {
            $articles[$letter] = $this->make_article("Artículo {$letter}");
        }
        $this->add_code($articles['A']->id, '5U0 413 031');
        $this->add_code($articles['B']->id, '5U0413031');
        $this->add_code($articles['B']->id, 'Z9');
        $this->add_code($articles['C']->id, '5U0413031');
        $this->add_code($articles['D']->id, 'Z9');
        $this->add_code($articles['E']->id, 'E77');
        $this->add_code($articles['F']->id, 'E-77');
        $this->add_fitment($articles['A']->id, $gol, 2008, 2012);
        $this->add_fitment($articles['C']->id, $palio, 2000, 2005);
        $this->add_fitment($articles['E']->id, $gol, 2008, 2012, $version_16);

        return [$articles, $gol, $palio, $version_16, $version_14];
    }

    /**
     * La consulta R3 de PLAN §2.3 tal cual la escribiría la tienda (SQL crudo, ids enteros interpolados).
     *
     * @param int $owner_id
     * @param int $model_id
     * @param int $year
     * @param int|null $version_id
     * @param int $share 1 = herencia encendida
     * @return array ids ordenados
     */
    private function reference_ids(int $owner_id, int $model_id, int $year, ?int $version_id, int $share): array
    {
        $v = $version_id === null ? 'NULL' : (string) (int) $version_id;
        $sql = "SELECT articles.id FROM articles
            WHERE articles.user_id = {$owner_id} AND articles.deleted_at IS NULL AND (
              EXISTS (SELECT 1 FROM article_vehicle_compatibilities f
                      JOIN vehicle_models m ON m.id = f.vehicle_model_id AND m.user_id = f.user_id
                      JOIN vehicle_brands b ON b.id = m.vehicle_brand_id AND b.user_id = m.user_id
                      WHERE f.user_id = {$owner_id} AND f.vehicle_model_id = {$model_id}
                        AND f.year_from <= {$year} AND f.year_to >= {$year}
                        AND ({$v} IS NULL OR f.vehicle_version_id IN (0, {$v}))
                        AND f.article_id = articles.id)
              OR ( {$share} = 1
                   AND NOT EXISTS (SELECT 1 FROM article_vehicle_compatibilities own
                                   WHERE own.user_id = {$owner_id} AND own.article_id = articles.id)
                   AND EXISTS (SELECT 1 FROM article_reference_codes mine
                               JOIN article_reference_codes other ON other.user_id = mine.user_id
                                    AND other.normalized_code = mine.normalized_code AND other.article_id <> mine.article_id
                               JOIN articles eq ON eq.id = other.article_id AND eq.user_id = {$owner_id} AND eq.deleted_at IS NULL
                               JOIN article_vehicle_compatibilities f ON f.user_id = {$owner_id} AND f.article_id = other.article_id
                               JOIN vehicle_models m ON m.id = f.vehicle_model_id AND m.user_id = f.user_id
                               JOIN vehicle_brands b ON b.id = m.vehicle_brand_id AND b.user_id = m.user_id
                               WHERE mine.user_id = {$owner_id} AND mine.article_id = articles.id
                                 AND f.vehicle_model_id = {$model_id} AND f.year_from <= {$year} AND f.year_to >= {$year}
                                 AND ({$v} IS NULL OR f.vehicle_version_id IN (0, {$v}))) )
            ) ORDER BY articles.id";

        return array_map(function ($row) {
            return (int) $row->id;
        }, DB::select($sql));
    }

    /**
     * CA12 — la consulta de referencia de la tienda da lo mismo que el helper para los datos de CA9 (más una
     * pieza con versión), con la herencia encendida y apagada, con y sin versión.
     *
     * @return void
     */
    public function test_consulta_de_referencia_de_la_tienda_da_lo_mismo_que_el_helper(): void
    {
        list($articles, $gol, $palio, $version_16, $version_14) = $this->contract_scenario();
        $owner = $this->owner_id();
        $ids = function (array $letters) use ($articles) {
            return array_map(function ($letter) use ($articles) {
                return (int) $articles[$letter]->id;
            }, $letters);
        };

        // Anclas explícitas (CA9): Gol 2010 → [A, B, E, F] con herencia, [A, E] sin ella.
        DB::table('users')->where('id', $owner)->update(['equivalences_share_vehicles' => 1]);
        $this->assertSame($ids(['A', 'B', 'E', 'F']), $this->reference_ids($owner, $gol, 2010, null, 1));
        $this->assertSame($ids(['A', 'E']), $this->reference_ids($owner, $gol, 2010, null, 0));
        $this->assertSame($ids(['A', 'B', 'E', 'F']), array_map('intval', VehicleFitmentHelper::article_ids($owner, $gol, 2010)));

        $cases = [
            [$gol, 2010, null], [$gol, 2010, $version_16], [$gol, 2010, $version_14],
            [$gol, 2007, null], [$gol, 2012, $version_14], [$palio, 2003, null],
        ];
        foreach ([1, 0] as $share) {
            DB::table('users')->where('id', $owner)->update(['equivalences_share_vehicles' => $share]);
            foreach ($cases as $case) {
                list($model_id, $year, $version_id) = $case;
                $this->assertSame(
                    $this->reference_ids($owner, $model_id, $year, $version_id, $share),
                    array_map('intval', VehicleFitmentHelper::article_ids($owner, $model_id, $year, $version_id)),
                    "SQL de referencia vs helper (modelo {$model_id}, año {$year}, versión " . var_export($version_id, true) . ", herencia {$share})."
                );
            }
        }

        // La versión también filtra lo heredado: con la 1.4 ni E ni F (su compatibilidad es sólo de la 1.6 8V);
        // A y B (que hereda de A, de todas las versiones) siguen; con la 1.6 8V entran los cuatro.
        DB::table('users')->where('id', $owner)->update(['equivalences_share_vehicles' => 1]);
        $this->assertSame($ids(['A', 'B']), $this->reference_ids($owner, $gol, 2010, $version_14, 1));
        $this->assertSame($ids(['A', 'B', 'E', 'F']), $this->reference_ids($owner, $gol, 2010, $version_16, 1));
        $this->assertSame($ids(['A', 'B']), array_map('intval', VehicleFitmentHelper::article_ids($owner, $gol, 2010, $version_14)));
    }
}
