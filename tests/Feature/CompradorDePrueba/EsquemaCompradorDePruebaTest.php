<?php

namespace Tests\Feature\CompradorDePrueba;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * CA1 de la misión tiendas-comprador-prueba: esquema de las dos tablas del comprador de prueba
 * (`test_buyer_grants` y `test_buyer_audit_events`), que consume tienda-api.
 *
 * Se verifica contra la base de testing ya migrada: columnas (tipo, largo, nulabilidad), índices con
 * nombre corto, ausencia total de claves foráneas e idempotencia de `up()` de cada migración.
 * Estos tests no escriben datos: sólo leen `information_schema`.
 */
class EsquemaCompradorDePruebaTest extends TestCase
{
    /** Ruta (bajo database/migrations) de la migración de autorizaciones. */
    const MIGRACION_GRANTS = 'migrations/2026_11_26_160000_create_test_buyer_grants_table.php';

    /** Ruta (bajo database/migrations) de la migración de auditoría. */
    const MIGRACION_AUDITORIA = 'migrations/2026_11_26_160100_create_test_buyer_audit_events_table.php';

    /**
     * Esquema esperado por tabla: columna => [tipo de MySQL, nulable, largo máximo o null].
     * Los timestamps de Laravel (created_at/updated_at) son nulables en MySQL.
     *
     * @return array
     */
    private function esquemaEsperado()
    {
        return [
            'test_buyer_grants' => [
                'id'            => ['bigint', 'NO', null],
                'owner_id'      => ['bigint', 'NO', null],
                'buyer_id'      => ['bigint', 'NO', null],
                'authorized_by' => ['varchar', 'NO', 80],
                'reason'        => ['varchar', 'NO', 255],
                'expires_at'    => ['timestamp', 'YES', null],
                'revoked_at'    => ['timestamp', 'YES', null],
                'revoked_by'    => ['varchar', 'YES', 80],
                'revoke_reason' => ['varchar', 'YES', 255],
                'last_used_at'  => ['timestamp', 'YES', null],
                'created_at'    => ['timestamp', 'YES', null],
                'updated_at'    => ['timestamp', 'YES', null],
            ],
            'test_buyer_audit_events' => [
                'id'         => ['bigint', 'NO', null],
                'grant_id'   => ['bigint', 'YES', null],
                'owner_id'   => ['bigint', 'YES', null],
                'buyer_id'   => ['bigint', 'YES', null],
                'event'      => ['varchar', 'NO', 40],
                'detail'     => ['varchar', 'YES', 255],
                'ip'         => ['varchar', 'YES', 45],
                'user_agent' => ['varchar', 'YES', 255],
                'created_at' => ['timestamp', 'YES', null],
            ],
        ];
    }

    /**
     * Índices esperados: nombre => [tabla, columna única indexada].
     *
     * @return array
     */
    private function indicesEsperados()
    {
        return [
            'tbg_owner_idx'  => ['test_buyer_grants', 'owner_id'],
            'tbg_buyer_idx'  => ['test_buyer_grants', 'buyer_id'],
            'tbae_grant_idx' => ['test_buyer_audit_events', 'grant_id'],
            'tbae_owner_idx' => ['test_buyer_audit_events', 'owner_id'],
        ];
    }

    /**
     * Salta el test si la base no es MySQL/MariaDB (se inspecciona information_schema).
     *
     * @return void
     */
    private function exigirMysql()
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('La inspección de esquema requiere MySQL o MariaDB.');
        }
    }

    /**
     * Ambas tablas existen con las columnas, tipos, nulabilidad y largos del plan, con los índices
     * nombrados, sin updated_at en la auditoría y sin índices unique.
     *
     * @test
     * @return void
     */
    public function test_tablas_columnas_e_indices()
    {
        $this->exigirMysql();
        $base = DB::connection()->getDatabaseName();

        foreach ($this->esquemaEsperado() as $tabla => $columnas_esperadas) {
            $this->assertTrue(Schema::hasTable($tabla), "Falta la tabla $tabla");

            // Columnas reales de la tabla, indexadas por nombre.
            $filas = DB::select(
                'SELECT COLUMN_NAME AS nombre, DATA_TYPE AS tipo, IS_NULLABLE AS nulable, '
                . 'CHARACTER_MAXIMUM_LENGTH AS largo '
                . 'FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [$base, $tabla]
            );
            $reales = [];
            foreach ($filas as $fila) {
                $reales[$fila->nombre] = $fila;
            }

            // Ni columnas de más ni de menos.
            $this->assertEquals(
                array_keys($columnas_esperadas),
                array_values(array_intersect(array_keys($columnas_esperadas), array_keys($reales))),
                "Columnas faltantes en $tabla"
            );
            $this->assertCount(count($columnas_esperadas), $reales, "Columnas de más o de menos en $tabla");

            foreach ($columnas_esperadas as $nombre => $esperado) {
                $real = $reales[$nombre];
                $this->assertSame($esperado[0], strtolower($real->tipo), "Tipo de $tabla.$nombre");
                $this->assertSame($esperado[1], $real->nulable, "Nulabilidad de $tabla.$nombre");
                if ($esperado[2] !== null) {
                    $this->assertSame($esperado[2], (int) $real->largo, "Largo de $tabla.$nombre");
                }
            }
        }

        // La auditoría es de sólo-inserción: no lleva updated_at.
        $this->assertFalse(Schema::hasColumn('test_buyer_audit_events', 'updated_at'));

        // Índices con nombre corto, de una sola columna y no únicos.
        foreach ($this->indicesEsperados() as $indice => $datos) {
            $filas = DB::select(
                'SELECT COLUMN_NAME AS columna, NON_UNIQUE AS no_unico FROM information_schema.STATISTICS '
                . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?',
                [$base, $datos[0], $indice]
            );
            $this->assertCount(1, $filas, "Falta el índice $indice en {$datos[0]}");
            $this->assertSame($datos[1], $filas[0]->columna, "Columna del índice $indice");
            $this->assertEquals(1, $filas[0]->no_unico, "El índice $indice no debe ser unique");
        }

        // Ningún índice unique más allá de la clave primaria.
        foreach (array_keys($this->esquemaEsperado()) as $tabla) {
            $unicos = DB::select(
                'SELECT DISTINCT INDEX_NAME AS nombre FROM information_schema.STATISTICS '
                . "WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY'",
                [$base, $tabla]
            );
            $this->assertCount(0, $unicos, "$tabla no debe tener índices unique");
        }
    }

    /**
     * Ninguna de las dos tablas declara claves foráneas, ni como origen ni como destino.
     *
     * @test
     * @return void
     */
    public function test_sin_claves_foraneas()
    {
        $this->exigirMysql();
        $base = DB::connection()->getDatabaseName();
        $tablas = array_keys($this->esquemaEsperado());

        // Primero que existan: si no, "cero FK" sería una verdad vacía.
        foreach ($tablas as $tabla) {
            $this->assertTrue(Schema::hasTable($tabla), "Falta la tabla $tabla");
        }

        $marcadores = implode(',', array_fill(0, count($tablas), '?'));
        // FK que salen de estas tablas.
        $salientes = DB::select(
            'SELECT TABLE_NAME AS tabla, CONSTRAINT_NAME AS nombre FROM information_schema.KEY_COLUMN_USAGE '
            . "WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL AND TABLE_NAME IN ($marcadores)",
            array_merge([$base], $tablas)
        );
        $this->assertCount(0, $salientes, 'Hay claves foráneas salientes');

        // FK de otras tablas que apunten a estas.
        $entrantes = DB::select(
            'SELECT TABLE_NAME AS tabla, CONSTRAINT_NAME AS nombre FROM information_schema.KEY_COLUMN_USAGE '
            . "WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IN ($marcadores)",
            array_merge([$base], $tablas)
        );
        $this->assertCount(0, $entrantes, 'Hay claves foráneas entrantes');
    }

    /**
     * Volver a correr `up()` de cada migración (la tabla ya existe) no falla ni altera el esquema.
     * Se carga el archivo por ruta; si todavía no existe el test falla por eso.
     *
     * @test
     * @return void
     */
    public function test_migraciones_idempotentes()
    {
        $migraciones = [
            [self::MIGRACION_GRANTS, 'CreateTestBuyerGrantsTable', 'test_buyer_grants'],
            [self::MIGRACION_AUDITORIA, 'CreateTestBuyerAuditEventsTable', 'test_buyer_audit_events'],
        ];

        foreach ($migraciones as $datos) {
            list($relativa, $clase, $tabla) = $datos;
            $ruta = database_path($relativa);
            $this->assertFileExists($ruta, "Falta la migración $relativa");

            require_once $ruta;
            $this->assertTrue(class_exists($clase), "La migración $relativa debe declarar la clase $clase");

            // Columnas antes de volver a correr up().
            $antes = Schema::getColumnListing($tabla);

            $migracion = new $clase();
            $migracion->up();
            $migracion->up();

            $this->assertTrue(Schema::hasTable($tabla));
            $this->assertSame($antes, Schema::getColumnListing($tabla), "up() repetido alteró $tabla");
        }
    }
}
