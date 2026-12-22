<?php

namespace Tests\Feature\UnidadesDeMedida;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\EmpresaTestCase;

/**
 * Misión unidades-medida-familias (CA1, CA2 y CA17): siembra de unidades y la migración de user_id.
 *
 * La tabla se vacía con DELETE dentro de la transacción del test (nunca TRUNCATE, que la confirma).
 * Como DELETE no reinicia el autoincremental, se verifica el ORDEN de siembra y no los ids.
 */
class Seeders_de_unidades_Test extends EmpresaTestCase
{
    /**
     * Corre un seeder como en producción.
     *
     * @param string $clase
     * @return void
     */
    protected function sembrar($clase)
    {
        Artisan::call('db:seed', ['--class' => $clase, '--force' => true]);
    }

    /**
     * Las unidades en orden de id: [nombre, magnitude, base_factor, user_id].
     *
     * @return array
     */
    protected function filas()
    {
        $filas = [];

        foreach (DB::table('unidad_medidas')->orderBy('id')->get() as $fila) {
            $filas[] = [
                $fila->name,
                $fila->magnitude,
                is_null($fila->base_factor) ? null : (float) $fila->base_factor,
                $fila->user_id,
            ];
        }

        return $filas;
    }

    /** @test CA1: base vacía. */
    public function sembrar_en_una_base_vacia_deja_las_14_unidades_en_orden()
    {
        DB::table('unidad_medidas')->delete();

        $this->sembrar('UnidadMedidaSeeder');

        $esperado = [
            ['Unidad', 'unit', 1.0, null],
            ['Gramo', 'mass', 1.0, null],
            ['Kilo', 'mass', 1000.0, null],
            ['Litro', 'volume', 1000.0, null],
            ['Centimetro', 'length', 1.0, null],
            ['Metro', 'length', 100.0, null],
            ['Rollo', null, null, null],
            ['Par', 'unit', 2.0, null],
            ['Miligramo', 'mass', 0.001, null],
            ['Tonelada', 'mass', 1000000.0, null],
            ['Mililitro', 'volume', 1.0, null],
            ['Milimetro', 'length', 0.1, null],
            ['Kilometro', 'length', 100000.0, null],
            ['Docena', 'unit', 12.0, null],
        ];

        $this->assertSame($esperado, $this->filas());

        // Idempotente.
        $this->sembrar('UnidadMedidaSeeder');

        $this->assertSame($esperado, $this->filas());
    }

    /** @test CA2: base vieja con unidades cargadas a mano. */
    public function el_seeder_de_familias_completa_una_base_vieja_sin_duplicar()
    {
        DB::table('unidad_medidas')->delete();

        foreach (['Unidad', 'Gramo', 'Kilo', 'Litro', 'Centimetro', 'Metro', 'Rollo', 'Par', 'Kg', 'TONELADAS', 'Milímetro', 'Bolsón'] as $nombre) {
            DB::table('unidad_medidas')->insert(['name' => $nombre]);
        }

        $this->sembrar('UnidadMedidaFamiliasSeeder');
        $this->sembrar('UnidadMedidaFamiliasSeeder');

        $por_nombre = [];

        foreach ($this->filas() as $fila) {
            $por_nombre[$fila[0]] = [$fila[1], $fila[2]];
        }

        $this->assertCount(16, $this->filas(), 'Las 12 que había más Miligramo, Mililitro, Kilometro y Docena.');

        foreach (['Miligramo', 'Mililitro', 'Kilometro', 'Docena'] as $nombre) {
            $this->assertArrayHasKey($nombre, $por_nombre);
        }

        $this->assertArrayNotHasKey('Tonelada', $por_nombre);
        $this->assertArrayNotHasKey('Milimetro', $por_nombre);
        $this->assertSame(['mass', 1000000.0], $por_nombre['TONELADAS']);
        $this->assertSame(['length', 0.1], $por_nombre['Milímetro']);
        $this->assertSame(['mass', 1000.0], $por_nombre['Kg']);
        $this->assertSame(['unit', 2.0], $por_nombre['Par']);
        $this->assertSame([null, null], $por_nombre['Rollo']);
        $this->assertSame([null, null], $por_nombre['Bolsón']);
    }

    /** @test CA17: la migración corre dos veces sin error y no modifica filas. */
    public function la_migracion_de_user_id_es_idempotente()
    {
        $archivo = base_path('database/migrations/2026_12_31_100000_add_user_id_to_unidad_medidas_table.php');

        $this->assertFileExists($archivo);

        require_once $archivo;

        DB::table('unidad_medidas')->insert(['name' => 'zz migracion']);

        $antes = $this->filas();

        $migracion = new \AddUserIdToUnidadMedidasTable();
        $migracion->up();
        $migracion->up();

        $this->assertTrue(Schema::hasColumn('unidad_medidas', 'user_id'));
        $this->assertSame($antes, $this->filas());
    }
}
