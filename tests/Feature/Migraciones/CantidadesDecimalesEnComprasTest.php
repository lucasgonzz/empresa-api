<?php

namespace Tests\Feature\Migraciones;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Misión `compras-cantidades-decimales` (3/12/2026) — criterio de aceptación CA1 (esquema).
 *
 * Las cantidades de una compra (`article_provider_order.amount`, `amount_pedida`, `received`) y la
 * del historial de proveedores (`article_provider.amount`) eran INT: una compra de 2,5 kg se
 * guardaba como 3. La migración `2026_12_03_170000_cantidades_decimales_en_compras` las pasa a
 * DECIMAL(12,2) NULL (misma precisión que el stock), conserva los datos enteros existentes
 * (10 -> 10.00, NULL -> NULL), es idempotente y su `down()` vuelve a entero.
 *
 * No usa DatabaseTransactions: el DDL de MySQL/MariaDB confirma solo. Mismo criterio que
 * `MigracionesIdempotentesTest`: cada caso que toca el esquema lo restaura en un `finally`
 * volviendo a correr `up()`.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados,
 * union types, promoción de constructor, readonly, enum ni #[...].
 */
class CantidadesDecimalesEnComprasTest extends TestCase
{
    /**
     * Nombre (sin extensión) del archivo de la migración que construye la misión.
     */
    const MIGRACION = '2026_12_03_170000_cantidades_decimales_en_compras';

    /**
     * Las cuatro columnas que pasan a decimal: [tabla, columna].
     *
     * @return array<int,array{0:string,1:string}>
     */
    protected function columnas()
    {
        return [
            ['article_provider_order', 'amount'],
            ['article_provider_order', 'amount_pedida'],
            ['article_provider_order', 'received'],
            ['article_provider', 'amount'],
        ];
    }

    /**
     * Foto de una columna según `information_schema` de la base de testing.
     *
     * @param string $tabla
     * @param string $columna
     * @return object|null
     */
    protected function foto_de_columna($tabla, $columna)
    {
        return DB::table('information_schema.COLUMNS')
                    ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
                    ->where('TABLE_NAME', $tabla)
                    ->where('COLUMN_NAME', $columna)
                    ->select('DATA_TYPE', 'NUMERIC_PRECISION', 'NUMERIC_SCALE', 'IS_NULLABLE', 'COLUMN_DEFAULT')
                    ->first();
    }

    /**
     * Foto de las cuatro columnas, para comparar antes/después.
     *
     * @return array<string,array<string,mixed>>
     */
    protected function foto_del_esquema()
    {
        $foto = [];

        foreach ($this->columnas() as $par) {
            $fila = $this->foto_de_columna($par[0], $par[1]);
            $foto[$par[0].'.'.$par[1]] = is_null($fila) ? null : (array) $fila;
        }

        return $foto;
    }

    /**
     * Carga el archivo de la migración y devuelve su instancia. Falla con mensaje claro si el
     * archivo todavía no existe (el test está en rojo hasta que se construya).
     *
     * @return \Illuminate\Database\Migrations\Migration
     */
    protected function migracion()
    {
        $ruta = database_path('migrations/'.self::MIGRACION.'.php');

        $this->assertFileExists($ruta, 'Falta la migración '.self::MIGRACION.'.php que pasa las cantidades de compras a decimal(12,2).');

        $migrador = app('migrator');
        $migrador->requireFiles([$ruta]);

        return $migrador->resolve(self::MIGRACION);
    }

    /**
     * CA1 — después de migrar, las cuatro columnas son DECIMAL(12,2) nullable; `received` sin
     * default (NULL = "no se completó").
     *
     * @group compras
     * @test
     */
    public function las_cantidades_de_compras_son_decimal_12_2()
    {
        foreach ($this->columnas() as $par) {
            $nombre = $par[0].'.'.$par[1];
            $fila = $this->foto_de_columna($par[0], $par[1]);

            $this->assertNotNull($fila, 'No existe la columna '.$nombre);
            $this->assertSame('decimal', strtolower($fila->DATA_TYPE), $nombre.' tiene que ser decimal (hoy es entero y redondea 2,5 a 3).');
            $this->assertSame(12, (int) $fila->NUMERIC_PRECISION, $nombre.' tiene que tener precisión 12.');
            $this->assertSame(2, (int) $fila->NUMERIC_SCALE, $nombre.' tiene que tener 2 decimales.');
            $this->assertSame('YES', $fila->IS_NULLABLE, $nombre.' tiene que aceptar NULL.');
        }

        // MariaDB informa el default de una columna nullable como el texto 'NULL'; MySQL 8 como null real.
        $this->assertTrue(
            in_array($this->foto_de_columna('article_provider_order', 'received')->COLUMN_DEFAULT, [null, 'NULL'], true),
            'received no puede tener default distinto de NULL: NULL significa "no se completó".'
        );
    }

    /**
     * CA1 — correr `up()` dos veces no falla ni cambia el esquema (idempotente, como pide el
     * camino de upgrade de `MigracionesIdempotentesTest`).
     *
     * @group compras
     * @test
     */
    public function up_dos_veces_no_cambia_el_esquema()
    {
        $migracion = $this->migracion();

        try {
            $migracion->up();
            $despues_de_uno = $this->foto_del_esquema();

            $migracion->up();
            $despues_de_dos = $this->foto_del_esquema();

            $this->assertSame($despues_de_uno, $despues_de_dos, 'Correr up() por segunda vez no tiene que cambiar el esquema.');

            foreach ($despues_de_dos as $nombre => $fila) {
                $this->assertSame('decimal', strtolower($fila['DATA_TYPE']), $nombre.' tiene que quedar decimal.');
            }
        } finally {
            $migracion->up();
        }
    }

    /**
     * CA1 — `down()` deja las cuatro columnas en `int`; y los datos enteros de antes
     * (amount 10, received 8, received NULL) sobreviven a un `up()` como 10.00 / 8.00 / NULL.
     *
     * @group compras
     * @test
     */
    public function down_vuelve_a_entero_y_up_conserva_los_datos()
    {
        $migracion = $this->migracion();

        // Ids de la compra y artículos de la prueba, lejos de cualquier dato real del fixture.
        $orden_id = 987654321;
        $articulo_con_recibida = 987654001;
        $articulo_sin_recibida = 987654002;

        try {
            $migracion->down();

            foreach ($this->columnas() as $par) {
                $fila = $this->foto_de_columna($par[0], $par[1]);
                $this->assertSame('int', strtolower($fila->DATA_TYPE), $par[0].'.'.$par[1].' tiene que volver a int tras down().');
            }

            DB::table('article_provider_order')->insert([
                ['provider_order_id' => $orden_id, 'article_id' => $articulo_con_recibida, 'amount' => 10, 'received' => 8],
                ['provider_order_id' => $orden_id, 'article_id' => $articulo_sin_recibida, 'amount' => 10, 'received' => null],
            ]);

            $migracion->up();

            $con_recibida = DB::table('article_provider_order')
                                ->where('provider_order_id', $orden_id)->where('article_id', $articulo_con_recibida)->first();
            $sin_recibida = DB::table('article_provider_order')
                                ->where('provider_order_id', $orden_id)->where('article_id', $articulo_sin_recibida)->first();

            $this->assertSame('10.00', (string) $con_recibida->amount, 'amount 10 tiene que quedar 10.00.');
            $this->assertSame('8.00', (string) $con_recibida->received, 'received 8 tiene que quedar 8.00.');
            $this->assertSame('10.00', (string) $sin_recibida->amount, 'amount 10 tiene que quedar 10.00.');
            $this->assertNull($sin_recibida->received, 'received NULL tiene que seguir NULL.');
        } finally {
            DB::table('article_provider_order')->where('provider_order_id', $orden_id)->delete();
            $migracion->up();
        }
    }
}
