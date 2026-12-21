<?php

namespace Tests\Feature\UnidadesDeNegocio;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as CatalogoIa;
use App\Http\Controllers\Helpers\PermisosCatalogoHelper;
use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use App\Models\BusinessUnit;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use Database\Seeders\ExtencionEmpresaDescriptionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Unidades de negocio (c1), CA13 - la extension `multiempresa` cumple la regla del repo (seeder general mas standalone
 * idempotentes, padron de descripciones de 107), los dos permisos estan en el catalogo y en un seeder standalone, la tabla
 * `business_units` es configuracion que el reset conserva, la ruta nueva esta en las EXCLUIDAS del asistente de IA y el
 * esquema cumple las reglas de migraciones (sin foreign keys, indices cortos, columnas nulas).
 *
 * Los siete tests que hoy cuentan 106 en el padron NO se tocan aca: los sube la construccion. Este cuenta 107 por su cuenta.
 * Las listas cerradas de `Empleados/2_Catalogo_de_permisos_Test` y `Migraciones/MigracionesIdempotentesTest` se amplian en el
 * mismo commit de aceptacion.
 *
 * @group unidades-de-negocio
 *
 * Cambio de contrato (misión soporte-t250-m82): el padrón suma `nota_credito_proveedor_a_compra` y pasa de 108 a 109 filas.
 */
class Seeders_permisos_reset_y_catalogo_ia_Test extends UnidadesDeNegocioTestCase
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
     * CA13: el seeder general y el padron incluyen la extension; el standalone corrido dos veces deja UNA fila con nombre,
     * modulo "General" y descripcion, y no la asigna a ningun comercio.
     *
     * @test
     */
    public function test_extension_idempotente_y_en_el_padron()
    {
        $this->assertStringContainsString(
            "'multiempresa'",
            file_get_contents(base_path('database/seeders/ExtencionSeeder.php')),
            'ExtencionSeeder tiene que incluir el slug multiempresa.'
        );

        $entrada = null;

        foreach (ExtencionEmpresaDescriptionSeeder::padron() as $fila) {

            if ($fila['slug'] === 'multiempresa') {
                $entrada = $fila;
            }
        }

        $this->assertNotNull($entrada, 'El padron de descripciones tiene que traer multiempresa.');
        $this->assertNotEmpty($entrada['description'], 'La extension lleva descripcion en el padron.');
        $this->assertSame('General', $entrada['modulo']);
        $this->assertFalse((bool) $entrada['en_desuso'], 'La extension esta vigente.');

        /* Precondicion armada dentro de la transaccion: una base de produccion vieja, sin la extension. */
        ExtencionEmpresa::where('slug', 'multiempresa')->delete();

        $this->assertSame(0, ExtencionEmpresa::where('slug', 'multiempresa')->count(), 'Precondicion: la base no tiene la extension.');

        $this->sembrar('ExtencionMultiempresaSeeder');
        $this->sembrar('ExtencionMultiempresaSeeder');

        $filas = ExtencionEmpresa::where('slug', 'multiempresa')->get();

        $this->assertCount(1, $filas, 'Dos corridas dejan UNA extension.');
        $this->assertSame('Unidades de negocio (multiempresa)', $filas[0]->name);
        $this->assertSame('General', $filas[0]->modulo);
        $this->assertNotEmpty($filas[0]->description, 'La extension lleva descripcion en la base.');
        $this->assertSame(0, DB::table('extencion_empresa_user')->where('extencion_empresa_id', $filas[0]->id)->count(), 'El seeder crea la fila del catalogo, no la asigna a ningun comercio.');
    }

    /**
     * CA13: el padron suma esta extension: 107 en total, sin slugs repetidos.
     *
     * @test
     */
    public function test_el_padron_tiene_107_sin_repetidos()
    {
        $padron = ExtencionEmpresaDescriptionSeeder::padron();

        $slugs = [];

        foreach ($padron as $fila) {
            $slugs[] = $fila['slug'];
        }

        $this->assertCount(109, $padron, 'El padron suma multiempresa a las 106 anteriores y nota_credito_proveedor_a_compra (108 a 109).');
        $this->assertCount(109, array_unique($slugs), 'Hay slugs repetidos en el padron.');
        $this->assertContains('multiempresa', $slugs);
    }

    /**
     * CA13: el catalogo de permisos trae `unidades_negocio.index` y `unidades_negocio.editar` en el grupo "Unidades de negocio"
     * con los nombres del plan, y el seeder standalone los crea una sola vez.
     *
     * @test
     */
    public function test_permisos()
    {
        $filas = PermisosCatalogoHelper::filas();

        $this->assertArrayHasKey('unidades_negocio.index', $filas, 'El catalogo de permisos tiene que incluir unidades_negocio.index.');
        $this->assertArrayHasKey('unidades_negocio.editar', $filas, 'El catalogo de permisos tiene que incluir unidades_negocio.editar.');
        $this->assertSame('Unidades de negocio', $filas['unidades_negocio.index']['grupo']);
        $this->assertSame('Unidades de negocio', $filas['unidades_negocio.editar']['grupo']);
        $this->assertSame('Entrar a Unidades de negocio (tablero y unidades)', $filas['unidades_negocio.index']['nombre']);
        $this->assertSame('Unidades de negocio: crear, editar y borrar unidades y asignar sucursales, cajas y puntos de venta', $filas['unidades_negocio.editar']['nombre']);

        PermissionEmpresa::whereIn('slug', ['unidades_negocio.index', 'unidades_negocio.editar'])->delete();

        $this->sembrar('PermissionUnidadesNegocioSeeder');
        $this->sembrar('PermissionUnidadesNegocioSeeder');

        foreach (['unidades_negocio.index', 'unidades_negocio.editar'] as $slug) {

            $permisos = PermissionEmpresa::where('slug', $slug)->get();

            $this->assertCount(1, $permisos, 'Dos corridas dejan UN permiso '.$slug.'.');
            $this->assertSame($filas[$slug]['nombre'], $permisos[0]->name, 'El seeder usa el nombre del catalogo.');
            $this->assertSame('Unidades de negocio', $permisos[0]->model_name, 'Y el grupo del catalogo.');
        }

        $this->assertSame(2, PermissionEmpresa::whereIn('slug', ['unidades_negocio.index', 'unidades_negocio.editar'])->count(), 'En total, dos permisos sin duplicados.');
    }

    /**
     * CA13: `business_units` es configuracion que el reset de datos conserva (no se vacia) y no esta en mas de una lista.
     *
     * @test
     */
    public function test_tabla_clasificada_en_el_reset()
    {
        $this->assert_esquema();

        $this->assertContains('business_units', CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION, 'business_units es configuracion y el reset la conserva.');
        $this->assertNotContains('business_units', CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR);
        $this->assertNotContains('business_units', CatalogoDeTablasDelResetHelper::TABLAS_DE_SISTEMA);
    }

    /**
     * CA13: la ruta de recurso nueva (`POST api/business-units`) esta en las EXCLUIDAS del catalogo de escritura del asistente
     * de IA con un motivo, y ninguna ruta de recurso queda sin revisar.
     *
     * @test
     */
    public function test_excluida_de_la_escritura_del_asistente()
    {
        $hay_ruta = false;

        foreach (Route::getRoutes() as $ruta) {

            if ($ruta->uri() === 'api/business-units' && in_array('POST', $ruta->methods(), true) && substr($ruta->getActionName(), -6) === '@store') {
                $hay_ruta = true;
            }
        }

        $this->assertTrue($hay_ruta, 'Precondicion: existe POST api/business-units (@store), la ruta que el catalogo de IA tiene que revisar.');
        $this->assertArrayHasKey('business_units', CatalogoIa::EXCLUIDAS, 'business_units tiene que estar en EXCLUIDAS.');
        $this->assertNotEmpty(CatalogoIa::EXCLUIDAS['business_units'], 'La exclusion lleva su motivo.');
        $this->assertFalse(CatalogoIa::existe('business_units'), 'El asistente no escribe unidades de negocio.');
        $this->assertArrayNotHasKey('business_units', CatalogoIa::entidades());
        $this->assertSame([], CatalogoIa::entidades_sin_revisar(), 'Ninguna ruta de recurso queda sin revisar.');
    }

    /**
     * CA13 / plan §2: tabla `business_units` y columna `business_unit_id` (null, con indice corto) en las tres tablas de
     * configuracion, sin foreign keys y con `scopeWithAll` en el modelo.
     *
     * @test
     */
    public function test_esquema_de_las_tablas()
    {
        $this->assert_esquema();

        $this->assertTrue(Schema::hasColumns('business_units', ['id', 'user_id', 'name', 'color', 'created_at', 'updated_at']), 'Columnas de business_units segun el plan.');

        $base = DB::connection()->getDatabaseName();

        foreach (['addresses' => 'addr_bu_idx', 'cajas' => 'caja_bu_idx', 'afip_information' => 'afip_bu_idx'] as $tabla => $indice) {

            $columna = DB::table('information_schema.COLUMNS')
                ->where('TABLE_SCHEMA', $base)->where('TABLE_NAME', $tabla)->where('COLUMN_NAME', 'business_unit_id')
                ->first();

            $this->assertSame('YES', $columna->IS_NULLABLE, $tabla.'.business_unit_id admite null (null = sin unidad).');
            /* MariaDB informa el default nulo como el texto 'NULL'; MySQL como null. */
            $this->assertTrue(is_null($columna->COLUMN_DEFAULT) || strtoupper((string) $columna->COLUMN_DEFAULT) === 'NULL', $tabla.'.business_unit_id sin default.');

            $this->assertSame(1, DB::table('information_schema.STATISTICS')
                ->where('TABLE_SCHEMA', $base)->where('TABLE_NAME', $tabla)->where('INDEX_NAME', $indice)->where('COLUMN_NAME', 'business_unit_id')
                ->count(), $tabla.' lleva el indice corto '.$indice.'.');
        }

        $con_foreign_keys = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', $base)
            ->where('TABLE_NAME', 'business_units')
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->count();

        $this->assertSame(0, $con_foreign_keys, 'Las migraciones nuevas no llevan foreign keys.');

        $columnas_con_fk = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', $base)
            ->whereIn('TABLE_NAME', ['addresses', 'cajas', 'afip_information'])
            ->where('COLUMN_NAME', 'business_unit_id')
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->count();

        $this->assertSame(0, $columnas_con_fk, 'business_unit_id no es foreign key.');

        $this->assertTrue(method_exists(BusinessUnit::class, 'scopeWithAll'), 'BusinessUnit tiene scopeWithAll.');
    }
}
