<?php

namespace Tests\Feature\Contabilidad;

use App\Http\Controllers\Helpers\PermisosCatalogoHelper;
use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use Database\Seeders\ExtencionEmpresaDescriptionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad (b1) - seeders (general + standalone, idempotentes), padron de extensiones, permisos,
 * clasificacion de las tablas nuevas en el reset de datos y `business_unit_id` preparado (CA23 y CA25).
 *
 * El conteo del padron de extensiones (98 -> 99) y la lista fija de permisos del catalogo se
 * actualizan en los tests existentes cuando se construye la funcionalidad; este archivo fija lo
 * nuevo por si solo.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Seeders_permisos_y_reset_Test extends ContabilidadTestCase
{
    /** Las seis tablas nuevas que crean las migraciones. */
    const TABLAS_A_VACIAR = ['journal_entries', 'journal_entry_lines', 'accounting_events', 'accounting_settings'];

    /** Las dos tablas de configuracion (el reset las conserva). */
    const TABLAS_DE_CONFIGURACION = ['accounting_accounts', 'accounting_account_roles'];

    /**
     * Corre un seeder por Artisan, como en produccion (`php artisan db:seed --class=...`).
     *
     * @param string $clase
     * @return void
     */
    protected function sembrar($clase)
    {
        Artisan::call('db:seed', ['--class' => $clase]);
    }

    /**
     * CA23: el seeder general y el padron incluyen la extension (99 en total), el standalone corrido
     * dos veces deja UNA fila con nombre, modulo y descripcion.
     *
     * @group contabilidad
     * @test
     */
    public function test_seeder_idempotente()
    {
        $this->assertStringContainsString(
            "'contabilidad'",
            file_get_contents(base_path('database/seeders/ExtencionSeeder.php')),
            'ExtencionSeeder tiene que incluir el slug contabilidad.'
        );

        $padron = ExtencionEmpresaDescriptionSeeder::padron();

        // Union de siete misiones: el padron suma formulas_produccion, contabilidad, remitos_entregas, fce_mipyme, aviso_precio_compras y bienes_de_uso y centros_de_costo e importaciones y multiempresa (108) y nota_credito_proveedor_a_compra (109).
        $this->assertCount(109, $padron, 'El padron suma formulas_produccion, contabilidad, remitos_entregas, fce_mipyme, aviso_precio_compras y bienes_de_uso y centros_de_costo e importaciones y multiempresa a las 98 anteriores y nota_credito_proveedor_a_compra (108 a 109).');

        $entrada = null;

        foreach ($padron as $fila) {

            if ($fila['slug'] === 'contabilidad') {
                $entrada = $fila;
            }
        }

        $this->assertNotNull($entrada, 'El padron describe contabilidad.');
        $this->assertNotEmpty($entrada['description']);
        $this->assertNotEmpty($entrada['modulo']);
        $this->assertFalse((bool) $entrada['en_desuso'], 'Contabilidad es una extension vigente.');

        /* Armado de la precondicion "base de produccion vieja" dentro de la transaccion del test. */
        ExtencionEmpresa::where('slug', 'contabilidad')->delete();

        $this->assertEquals(0, ExtencionEmpresa::where('slug', 'contabilidad')->count(), 'Precondicion: la base no tiene la extension.');

        $this->sembrar('ExtencionContabilidadSeeder');
        $this->sembrar('ExtencionContabilidadSeeder');

        $filas = ExtencionEmpresa::where('slug', 'contabilidad')->get();

        $this->assertCount(1, $filas, 'Dos corridas dejan UNA extension.');
        $this->assertEquals('Contabilidad', $filas[0]->name);
        $this->assertNotEmpty($filas[0]->modulo, 'La extension lleva modulo.');
        $this->assertNotEmpty($filas[0]->description, 'La extension lleva descripcion.');
    }

    /**
     * CA23: el catalogo de permisos incluye `contabilidad.index` y `contabilidad.editar` y el seeder
     * standalone los crea una sola vez.
     *
     * @group contabilidad
     * @test
     */
    public function test_permisos()
    {
        $filas = PermisosCatalogoHelper::filas();

        $this->assertArrayHasKey('contabilidad.index', $filas, 'El catalogo de permisos tiene que incluir contabilidad.index.');
        $this->assertArrayHasKey('contabilidad.editar', $filas, 'El catalogo de permisos tiene que incluir contabilidad.editar.');
        $this->assertEquals('Contabilidad', $filas['contabilidad.index']['grupo']);
        $this->assertEquals('Contabilidad', $filas['contabilidad.editar']['grupo']);

        PermissionEmpresa::whereIn('slug', ['contabilidad.index', 'contabilidad.editar'])->delete();

        $this->sembrar('PermissionContabilidadSeeder');
        $this->sembrar('PermissionContabilidadSeeder');

        $this->assertEquals(1, PermissionEmpresa::where('slug', 'contabilidad.index')->count(), 'Dos corridas dejan UN permiso contabilidad.index.');
        $this->assertEquals(1, PermissionEmpresa::where('slug', 'contabilidad.editar')->count(), 'Dos corridas dejan UN permiso contabilidad.editar.');
    }

    /**
     * CA23: las seis tablas nuevas existen y estan clasificadas en el reset de datos: cuatro se vacian,
     * dos son de configuracion, y ninguna esta en mas de una lista.
     *
     * @group contabilidad
     * @test
     */
    public function test_tablas_clasificadas_en_el_reset()
    {
        foreach (array_merge(self::TABLAS_A_VACIAR, self::TABLAS_DE_CONFIGURACION) as $tabla) {
            $this->assertTrue(Schema::hasTable($tabla), 'Falta la tabla '.$tabla.' (migracion).');
        }

        foreach (self::TABLAS_A_VACIAR as $tabla) {

            $this->assertContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR, $tabla.' se vacia en el reset.');
            $this->assertNotContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION);
            $this->assertNotContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_DE_SISTEMA);
        }

        foreach (self::TABLAS_DE_CONFIGURACION as $tabla) {

            $this->assertContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION, $tabla.' es configuracion y el reset la conserva.');
            $this->assertNotContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR);
            $this->assertNotContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_DE_SISTEMA);
        }
    }

    /**
     * CA25: `accounting_accounts`, `accounting_account_roles`, `journal_entries` y `accounting_settings`
     * tienen `business_unit_id` nullable, y todo lo generado en b1 lo deja en null.
     *
     * @group contabilidad
     * @test
     */
    public function test_business_unit_nullable()
    {
        $tablas = ['accounting_accounts', 'accounting_account_roles', 'journal_entries', 'accounting_settings'];

        foreach ($tablas as $tabla) {

            $columna = DB::table('information_schema.COLUMNS')
                ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
                ->where('TABLE_NAME', $tabla)
                ->where('COLUMN_NAME', 'business_unit_id')
                ->first();

            $this->assertNotNull($columna, 'La tabla '.$tabla.' tiene business_unit_id.');
            $this->assertEquals('YES', $columna->IS_NULLABLE, 'business_unit_id de '.$tabla.' es nullable.');
        }

        /* Con datos generados: todo en null. */
        $this->activar_contabilidad();

        $articulo = $this->articulo_con_costo('zz Articulo unidad de negocio', 600);

        $this->venta_a_cuenta_corriente($articulo, 1, 1210);

        $this->procesar();

        $duenio = $this->usuario()->id;

        $this->assertGreaterThan(0, DB::table('journal_entries')->where('user_id', $duenio)->count(), 'Precondicion: hay asientos.');

        foreach ($tablas as $tabla) {

            $this->assertEquals(
                0,
                DB::table($tabla)->where('user_id', $duenio)->whereNotNull('business_unit_id')->count(),
                'Todo lo generado en b1 deja business_unit_id en null ('.$tabla.').'
            );
        }
    }
}
