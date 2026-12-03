<?php

namespace Tests\Feature\ApiDatos;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Acceso a datos para tableros externos (mision api-datos-tableros, f2) - CA15: rendimiento.
 *
 * Lo que protege este archivo: que las tres consultas que hoy hacen escaneo completo (compras por dueño, renglones
 * de una compra y movimientos por caja) tengan su indice con el nombre del plan; que armar una pagina NO haga una
 * consulta por fila (N+1) y que el costo en consultas no crezca con la cantidad de filas; y que el CSV se arme por
 * bloques (cada SELECT de la tabla que manda con `limit` <= 1000) en vez de cargar el historial entero en memoria.
 *
 * Como se cuentan las consultas: se escuchan con `DB::listen` todas las del request. Las de "contabilidad" propia
 * de la API (la clave, la extension del dueño y el registro de uso: tablas `data_api_*` y `extencion_*`) son un costo
 * fijo y se cuentan aparte; el tope de 8 del plan es sobre las consultas que LEEN el dataset, que es donde vive el
 * N+1. Ademas se exige que el total de consultas sea el MISMO con 10 filas que con 100.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Rendimiento_Test extends ApiDatosTestCase
{
    /** @var array Consultas capturadas por el listener mientras `$capturando` es verdadero. */
    protected $capturadas = [];

    /** @var bool Si el listener esta anotando las consultas que pasan. */
    protected $capturando = false;

    /** @var bool Si el listener ya se registro (se registra una sola vez por test: no se puede quitar). */
    protected $listener_puesto = false;

    /**
     * Escucha las consultas SQL que se ejecutan mientras corre `$accion`. Un solo listener por test, con una
     * bandera: registrar uno nuevo en cada llamada dejaria a los anteriores anotando en sus propios arreglos.
     *
     * @param callable $accion
     * @return array  Textos SQL, en orden.
     */
    protected function consultas_de(callable $accion)
    {
        if (!$this->listener_puesto) {
            DB::listen(function ($consulta) {
                if ($this->capturando) {
                    $this->capturadas[] = $consulta->sql;
                }
            });

            $this->listener_puesto = true;
        }

        $this->capturadas = [];
        $this->capturando = true;

        $accion();

        $this->capturando = false;

        return $this->capturadas;
    }

    /**
     * De una lista de consultas, las que NO son de la contabilidad propia de la API (clave, extension, uso).
     *
     * @param array $consultas
     * @return array
     */
    protected function consultas_del_dataset(array $consultas)
    {
        $propias = [];

        foreach ($consultas as $sql) {
            if (preg_match('/data_api_|extencion_empresa|extencion_empresas/i', $sql) !== 1) {
                $propias[] = $sql;
            }
        }

        return $propias;
    }

    /**
     * Siembra `$cantidad_de_ventas` ventas del dueño A, cada una con un renglon de CADA tipo (articulo, servicio,
     * combo y promocion).
     *
     * @param int $cantidad_de_ventas
     * @return void
     */
    protected function sembrar_ventas_con_cuatro_tipos($cantidad_de_ventas)
    {
        $articulo = $this->nuevo_articulo($this->dueno_a, 'Articulo de rendimiento');

        $servicio = (int) DB::table('services')->insertGetId(['name' => 'Servicio perf', 'price' => 50, 'user_id' => $this->dueno_a->id, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);
        $combo = (int) DB::table('combos')->insertGetId(['name' => 'Combo perf', 'num' => 1, 'price' => 70, 'user_id' => $this->dueno_a->id, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);
        $promocion = (int) DB::table('promocion_vinotecas')->insertGetId(['name' => 'Promo perf', 'user_id' => $this->dueno_a->id, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()]);

        $ventas = $this->ventas_en_lote($this->dueno_a, $cantidad_de_ventas);

        $this->un_renglon_por_venta($ventas, $articulo);

        $servicios = [];
        $combos = [];
        $promociones = [];

        foreach ($ventas as $venta) {
            $servicios[] = ['sale_id' => $venta, 'service_id' => $servicio, 'price' => 50, 'amount' => 1];
            $combos[] = ['sale_id' => $venta, 'combo_id' => $combo, 'price' => 70, 'amount' => 1, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()];
            $promociones[] = ['sale_id' => $venta, 'promocion_vinoteca_id' => $promocion, 'price' => 30, 'amount' => 1, 'created_at' => $this->ahora(), 'updated_at' => $this->ahora()];
        }

        DB::table('sale_service')->insert($servicios);
        DB::table('combo_sale')->insert($combos);
        DB::table('promocion_vinoteca_sale')->insert($promociones);
    }

    /**
     * CA15: una pagina de 100 `ventas_renglones` con los 4 tipos de renglon hace <= 8 consultas de lectura del
     * dataset (no N+1), y el costo en consultas no cambia entre una pagina de 8 filas y una de 100.
     *
     * @group api_datos
     * @test
     */
    public function test_pagina_sin_n_mas_1()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas_renglones'])['clave'];

        $this->sembrar_ventas_con_cuatro_tipos(30);

        /* Calentamiento: la primera request paga cosas de una sola vez (cache de configuracion, extensiones). */
        $this->datos('ventas_renglones', ['limite' => 4], $clave)->assertStatus(200);

        $chica = null;

        $consultas_chica = $this->consultas_de(function () use ($clave, &$chica) {
            $chica = $this->datos('ventas_renglones', ['limite' => 8], $clave);
        });

        $chica->assertStatus(200);
        $this->assertSame(8, $chica->json('cantidad'), 'Dos ventas completas = 8 renglones.');

        $grande = null;

        $consultas_grande = $this->consultas_de(function () use ($clave, &$grande) {
            $grande = $this->datos('ventas_renglones', ['limite' => 100], $clave);
        });

        $grande->assertStatus(200);
        $this->assertSame(100, $grande->json('cantidad'), '25 ventas completas = 100 renglones.');
        $this->assertEqualsCanonicalizing(['articulo', 'servicio', 'combo', 'promocion'], $this->valores_de($grande->json('filas'), 'tipo'));

        $del_dataset = $this->consultas_del_dataset($consultas_grande);

        $this->assertLessThanOrEqual(8, count($del_dataset), 'Consultas que leen el dataset (no puede haber una por fila): ' . json_encode($del_dataset));
        $this->assertGreaterThan(0, count($del_dataset), 'Precondicion: el listener vio las consultas del dataset.');

        $this->assertSame(
            count($consultas_chica),
            count($consultas_grande),
            'El total de consultas no puede crecer con las filas (N+1): 8 filas = ' . count($consultas_chica) . ', 100 filas = ' . count($consultas_grande) . '.'
        );
    }

    /**
     * CA15: el CSV de 2.500 ventas devuelve las 2.500 filas y arma el dataset por BLOQUES: todos los SELECT de la
     * tabla que manda (`sales`) llevan `limit` <= 1000 (ninguno sin `limit`) y hay al menos tres bloques.
     *
     * @group api_datos
     * @test
     */
    public function test_csv_por_bloques()
    {
        $clave = $this->crear_clave($this->dueno_a, ['ventas'])['clave'];

        $this->ventas_en_lote($this->dueno_a, 2500);

        $cuerpo = '';

        $consultas = $this->consultas_de(function () use ($clave, &$cuerpo) {
            $respuesta = $this->datos('ventas', ['formato' => 'csv'], $clave);

            $respuesta->assertStatus(200);

            $cuerpo = $this->cuerpo_de($respuesta);
        });

        $this->assertSame(2501, count($this->parsear_csv($cuerpo)), 'Encabezado + 2500 ventas.');

        $de_la_tabla_que_manda = [];

        foreach ($consultas as $sql) {
            if (preg_match('/^\s*select\b.*\bfrom\s+`?sales`?(\s|$)/is', $sql) === 1) {
                $de_la_tabla_que_manda[] = $sql;
            }
        }

        $this->assertGreaterThanOrEqual(3, count($de_la_tabla_que_manda), '2500 filas en bloques de hasta 1000 son al menos 3 consultas a sales.');

        foreach ($de_la_tabla_que_manda as $sql) {
            $this->assertSame(1, preg_match('/\blimit\s+(\d+)/i', $sql, $limite), 'Toda consulta a sales lleva limit: ' . $sql);
            $this->assertLessThanOrEqual(1000, (int) $limite[1], 'El bloque no supera 1000 filas: ' . $sql);
            $this->assertSame(0, preg_match('/\bselect\s+\*/i', $sql), 'Nunca select *: ' . $sql);
        }
    }

    /**
     * CA15: las tres consultas lentas de hoy tienen su indice (nombre del plan, primera columna correcta) en la
     * base migrada.
     *
     * @group api_datos
     * @test
     */
    public function test_los_indices_nuevos_existen()
    {
        $base = DB::connection()->getDatabaseName();

        foreach ([
            ['provider_orders', 'po_user_idx', ['user_id']],
            ['article_provider_order', 'apo_po_idx', ['provider_order_id']],
            ['movimiento_cajas', 'mvc_caja_idx', ['caja_id']],
        ] as $esperado) {
            $columnas = DB::table('information_schema.STATISTICS')
                ->where('TABLE_SCHEMA', $base)
                ->where('TABLE_NAME', $esperado[0])
                ->where('INDEX_NAME', $esperado[1])
                ->orderBy('SEQ_IN_INDEX')
                ->pluck('COLUMN_NAME')
                ->all();

            $this->assertSame($esperado[2], $columnas, 'Falta el indice ' . $esperado[1] . ' en ' . $esperado[0] . '(' . implode(',', $esperado[2]) . ').');
        }
    }
}

/**
 * CA15 (migracion): la migracion de los indices corre dos veces sin fallar y sin cambiar el esquema.
 *
 * Va en su propia clase y SIN transacciones: el DDL de MySQL confirma solo, y una transaccion de prueba no puede
 * aislar un `ALTER TABLE`. El esquema se compara antes y despues de cada corrida y la fila de `migrations` se
 * restaura al final (mismo recorrido que `Tests\Feature\Migraciones\MigracionesIdempotentesTest`, que ademas lista
 * estas tres migraciones).
 */
class Indices_Rendimiento_Test extends TestCase
{
    /** Las tablas cuyos indices toca la migracion. */
    const TABLAS = ['provider_orders', 'article_provider_order', 'movimiento_cajas'];

    /** La migracion de los indices (PLAN §2.4). */
    const MIGRACION = '2026_12_07_100200_add_data_api_indexes';

    /**
     * Foto del esquema de las tres tablas (SHOW CREATE TABLE).
     *
     * @return array
     */
    protected function foto()
    {
        $foto = [];

        foreach (self::TABLAS as $tabla) {
            $fila = (array) DB::selectOne('SHOW CREATE TABLE `' . $tabla . '`');
            $foto[$tabla] = array_values($fila)[1];
        }

        return $foto;
    }

    /**
     * Borra la fila de `migrations` y corre el migrador real sobre ese unico archivo (como el upgrade).
     *
     * @return int  Codigo de salida del comando.
     */
    protected function migrar()
    {
        DB::table('migrations')->where('migration', self::MIGRACION)->delete();

        return Artisan::call('migrate', [
            '--path'     => database_path('migrations/' . self::MIGRACION . '.php'),
            '--realpath' => true,
            '--force'    => true,
        ]);
    }

    /**
     * CA15: la migracion existe, esta aplicada y reintentarla DOS veces termina bien y deja el esquema identico.
     *
     * @group api_datos
     * @test
     */
    public function test_indices_y_migracion_idempotente()
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());

        $archivo = database_path('migrations/' . self::MIGRACION . '.php');

        $this->assertFileExists($archivo, 'Falta la migracion de los indices.');

        $fuente = file_get_contents($archivo);

        $this->assertStringNotContainsString('->foreign(', $fuente, 'Sin foreign keys.');
        $this->assertStringNotContainsString('constrained(', $fuente, 'Sin foreign keys.');
        $this->assertMatchesRegularExpression('/hasTable|hasColumn/', $fuente, 'La migracion pregunta si la tabla y las columnas existen antes de crear el indice.');

        $this->assertTrue(
            DB::table('migrations')->where('migration', self::MIGRACION)->exists(),
            'La base de testing deberia tener aplicada ' . self::MIGRACION
        );

        foreach (['po_user_idx', 'apo_po_idx', 'mvc_caja_idx'] as $indice) {
            $this->assertStringContainsString($indice, $fuente, 'La migracion crea ' . $indice);
        }

        $antes = $this->foto();

        try {
            $this->assertSame(0, $this->migrar(), 'Primer reintento: termina bien.');
            $this->assertEquals($antes, $this->foto(), 'Primer reintento: el esquema queda identico.');

            $this->assertSame(0, $this->migrar(), 'Segundo reintento: termina bien.');
            $this->assertEquals($antes, $this->foto(), 'Segundo reintento: el esquema queda identico.');

            $this->assertTrue(DB::table('migrations')->where('migration', self::MIGRACION)->exists(), 'El migrador la deja registrada.');
        } finally {
            if (!DB::table('migrations')->where('migration', self::MIGRACION)->exists()) {
                DB::table('migrations')->insert(['migration' => self::MIGRACION, 'batch' => 1]);
            }
        }

        $this->assertTrue(Schema::hasTable('provider_orders'));
    }
}
