<?php

namespace Tests\Feature\CentrosDeCosto;

use App\Http\Controllers\Helpers\PermisosCatalogoHelper;
use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as CatalogoIa;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use Database\Seeders\ExtencionEmpresaDescriptionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Centros de costo (d1) - extension, permiso, reset, catalogo del asistente de IA y esquema (CA17).
 *
 * Reglas del repo para una extension y un permiso nuevos: van al seeder general Y a un seeder standalone
 * idempotente para las bases de produccion existentes. Las tablas nuevas se clasifican en el reset de datos
 * (`cost_centers` es configuracion, `cost_center_allocations` se vacia) y la entidad nueva queda en las
 * EXCLUIDAS del asistente de IA con su motivo. Las tres migraciones estan ademas en la lista de
 * `MigracionesIdempotentesTest` (corren dos veces sin error).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Seeders_permiso_reset_y_catalogo_ia_Test extends CentrosDeCostoTestCase
{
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
     * CA17: `ExtencionSeeder` incluye el slug, el padron lo describe vigente (104 en total) y el seeder
     * standalone corrido dos veces deja UNA fila con nombre, modulo y descripcion, sin asignarla a nadie.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_seeder_idempotente_y_padron()
    {
        $this->assertStringContainsString(
            "'centros_de_costo'",
            file_get_contents(base_path('database/seeders/ExtencionSeeder.php')),
            'ExtencionSeeder tiene que incluir el slug centros_de_costo.'
        );

        $padron = ExtencionEmpresaDescriptionSeeder::padron();

        $this->assertCount(109, $padron, 'El padron suma centros_de_costo, bienes_de_uso y api_datos e importaciones y multiempresa a las 103 anteriores y nota_credito_proveedor_a_compra (108 a 109).');

        $entrada = null;

        foreach ($padron as $fila) {

            if ($fila['slug'] === 'centros_de_costo') {
                $entrada = $fila;
            }
        }

        $this->assertNotNull($entrada, 'El padron describe centros_de_costo.');
        $this->assertNotEmpty($entrada['description'], 'La extension lleva descripcion en el padron.');
        $this->assertSame('Contabilidad', $entrada['modulo']);
        $this->assertFalse((bool) $entrada['en_desuso'], 'La extension esta vigente.');

        /* Precondicion "base de produccion vieja", armada dentro de la transaccion del test. */
        ExtencionEmpresa::where('slug', 'centros_de_costo')->delete();

        $this->assertSame(0, ExtencionEmpresa::where('slug', 'centros_de_costo')->count(), 'Precondicion: la base no tiene la extension.');

        $this->sembrar('ExtencionCentrosDeCostoSeeder');
        $this->sembrar('ExtencionCentrosDeCostoSeeder');

        $extensiones = ExtencionEmpresa::where('slug', 'centros_de_costo')->get();

        $this->assertCount(1, $extensiones, 'Dos corridas dejan UNA extension.');
        $this->assertSame('Centros de costo', $extensiones[0]->name);
        $this->assertSame('Contabilidad', $extensiones[0]->modulo);
        $this->assertNotEmpty($extensiones[0]->description, 'La extension lleva descripcion en la base.');
        $this->assertSame(0, DB::table('extencion_empresa_user')->where('extencion_empresa_id', $extensiones[0]->id)->count(), 'El seeder crea la fila del catalogo, no la asigna a ningun comercio.');
    }

    /**
     * CA17: el catalogo de permisos trae `centros_de_costo.index` y el seeder standalone lo crea una sola vez.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_permiso()
    {
        $filas = PermisosCatalogoHelper::filas();

        $this->assertArrayHasKey('centros_de_costo.index', $filas, 'El catalogo de permisos tiene que incluir centros_de_costo.index.');
        $this->assertNotEmpty($filas['centros_de_costo.index']['grupo'], 'El permiso lleva grupo.');

        PermissionEmpresa::where('slug', 'centros_de_costo.index')->delete();

        $this->sembrar('PermissionCentrosDeCostoSeeder');
        $this->sembrar('PermissionCentrosDeCostoSeeder');

        $this->assertSame(1, PermissionEmpresa::where('slug', 'centros_de_costo.index')->count(), 'Dos corridas dejan UN permiso centros_de_costo.index.');
    }

    /**
     * CA17: `cost_centers` es configuracion (el reset la conserva), `cost_center_allocations` se vacia, y no
     * queda ninguna tabla sin clasificar.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_tablas_clasificadas_en_el_reset()
    {
        $this->assertTrue(Schema::hasTable('cost_centers'), 'Falta la tabla cost_centers (migracion).');
        $this->assertTrue(Schema::hasTable('cost_center_allocations'), 'Falta la tabla cost_center_allocations (migracion).');

        $this->assertContains('cost_centers', CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION, 'cost_centers es configuracion y el reset la conserva.');
        $this->assertNotContains('cost_centers', CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR);
        $this->assertNotContains('cost_centers', CatalogoDeTablasDelResetHelper::TABLAS_DE_SISTEMA);

        $this->assertContains('cost_center_allocations', CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR, 'cost_center_allocations se vacia en el reset.');
        $this->assertNotContains('cost_center_allocations', CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION);
        $this->assertNotContains('cost_center_allocations', CatalogoDeTablasDelResetHelper::TABLAS_DE_SISTEMA);

        $this->assertSame([], array_values(CatalogoDeTablasDelResetHelper::tablas_sin_clasificar()), 'Ninguna tabla queda sin clasificar.');
    }

    /**
     * CA17: `cost_center` esta en las EXCLUIDAS del catalogo de escritura del asistente de IA, con motivo, y
     * ninguna ruta de recurso queda sin revisar.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_el_centro_esta_excluido_de_la_escritura_del_asistente()
    {
        $this->assertArrayHasKey('cost_center', CatalogoIa::EXCLUIDAS, 'cost_center tiene que estar en EXCLUIDAS.');
        $this->assertNotEmpty(CatalogoIa::EXCLUIDAS['cost_center'], 'La exclusion lleva su motivo.');
        $this->assertFalse(CatalogoIa::existe('cost_center'), 'El asistente no escribe centros de costo.');
        $this->assertArrayNotHasKey('cost_center', CatalogoIa::entidades());
        $this->assertSame([], CatalogoIa::entidades_sin_revisar(), 'Ninguna ruta de recurso queda sin revisar.');
    }

    /**
     * Esquema (plan 2.2): columnas, indices de nombre corto, sin foreign keys, bandera por documento con default
     * 0 y modelos con `scopeWithAll`.
     *
     * @group centros_de_costo
     * @test
     */
    public function test_esquema_de_las_tablas_nuevas()
    {
        $this->assertTrue(Schema::hasColumns('cost_centers', [
            'id', 'user_id', 'business_unit_id', 'code', 'name', 'is_active', 'created_at', 'updated_at',
        ]), 'Columnas de cost_centers segun el plan.');

        $this->assertTrue(Schema::hasColumns('cost_center_allocations', [
            'id', 'user_id', 'allocatable_type', 'allocatable_id', 'cost_center_id', 'percentage', 'amount', 'created_at', 'updated_at',
        ]), 'Columnas de cost_center_allocations segun el plan.');

        $base = DB::connection()->getDatabaseName();

        $indices = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', $base)
            ->whereIn('TABLE_NAME', ['cost_centers', 'cost_center_allocations'])
            ->get();

        $por_nombre = [];

        foreach ($indices as $indice) {
            $por_nombre[$indice->TABLE_NAME.'.'.$indice->INDEX_NAME][] = $indice->COLUMN_NAME;
        }

        $this->assertSame(['user_id', 'code'], isset($por_nombre['cost_centers.cc_user_code_idx']) ? $por_nombre['cost_centers.cc_user_code_idx'] : null, 'Indice por dueño y codigo (no unique: la regla lo prohibe).');
        $this->assertSame(['allocatable_type', 'allocatable_id'], isset($por_nombre['cost_center_allocations.cca_alloc_idx']) ? $por_nombre['cost_center_allocations.cca_alloc_idx'] : null, 'Indice por documento.');
        $this->assertSame(['cost_center_id'], isset($por_nombre['cost_center_allocations.cca_center_idx']) ? $por_nombre['cost_center_allocations.cca_center_idx'] : null, 'Indice por centro.');

        $claves = DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', $base)
            ->whereIn('TABLE_NAME', ['cost_centers', 'cost_center_allocations'])
            ->count();

        $this->assertSame(0, $claves, 'Las tablas no llevan foreign keys.');

        foreach (['expenses', 'provider_orders'] as $tabla) {

            $columna = DB::table('information_schema.COLUMNS')
                ->where('TABLE_SCHEMA', $base)
                ->where('TABLE_NAME', $tabla)
                ->where('COLUMN_NAME', 'cost_center_allocated')
                ->first();

            $this->assertNotNull($columna, $tabla.' tiene la bandera cost_center_allocated.');
            $this->assertSame('tinyint', $columna->DATA_TYPE);
            $this->assertEquals(0, (int) $columna->COLUMN_DEFAULT, 'La bandera nace en 0 (nada se vuelve obligatorio de golpe).');
        }

        foreach (['2026_12_07_100000_create_cost_centers_table.php', '2026_12_07_100100_create_cost_center_allocations_table.php', '2026_12_07_100200_add_cost_center_allocated_to_expenses_and_provider_orders.php'] as $archivo) {

            $ruta = database_path('migrations/'.$archivo);

            $this->assertFileExists($ruta);

            $this->assertDoesNotMatchRegularExpression('/->foreign\(|foreignId|constrained\(|->references\(/', file_get_contents($ruta), $archivo.' no usa claves foraneas.');
        }

        $this->assertTrue(class_exists(\App\Models\CostCenter::class), 'Existe el modelo CostCenter.');
        $this->assertTrue(class_exists(\App\Models\CostCenterAllocation::class), 'Existe el modelo CostCenterAllocation.');
        $this->assertTrue(method_exists(\App\Models\CostCenter::class, 'scopeWithAll'), 'CostCenter declara scopeWithAll.');
        $this->assertTrue(method_exists(\App\Models\CostCenterAllocation::class, 'scopeWithAll'), 'CostCenterAllocation declara scopeWithAll.');
    }
}
