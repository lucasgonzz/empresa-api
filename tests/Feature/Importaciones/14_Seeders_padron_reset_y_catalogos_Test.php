<?php

namespace Tests\Feature\Importaciones;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as CatalogoIa;
use App\Http\Controllers\Helpers\PermisosCatalogoHelper;
use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use Database\Seeders\ExtencionEmpresaDescriptionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Importaciones (d3), CA14 - la extension `importaciones` cumple la regla del repo (seeder general mas standalone
 * idempotentes, padron de descripciones de 107), los permisos nuevos estan en el catalogo y en un seeder standalone,
 * las cuatro tablas estan clasificadas en el reset de datos, `import_dispatches` esta excluida de la escritura del
 * asistente de IA y el esquema cumple las reglas de migraciones (sin foreign keys, indices cortos, sin unicos).
 *
 * Los 7 tests existentes que cuentan el padron (106 a 107) NO se tocan en este commit de tests: la implementacion los
 * sube a 107 junto con la extension (lo mide este archivo). Las dos listas de `Empleados/2` (permisos) y
 * `Migraciones/MigracionesIdempotentesTest` (las 5 migraciones) si se actualizan en este commit.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 *
 * Cambio de contrato (misión soporte-t250-m82): el padrón suma `nota_credito_proveedor_a_compra` y pasa de 108 a 109 filas.
 */
class Seeders_padron_reset_y_catalogos_Test extends ImportacionesTestCase
{
    /** Tablas de negocio que el reset vacia. */
    const TABLAS_A_VACIAR = ['import_dispatches', 'import_dispatch_items', 'import_dispatch_costs', 'import_dispatch_settlements'];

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
     * CA14: el seeder general y el padron incluyen la extension; el standalone corrido dos veces deja UNA fila con
     * nombre y descripcion, y no la asigna a ningun comercio.
     *
     * @group importaciones
     * @test
     */
    public function test_extension_idempotente_y_en_el_padron()
    {
        $this->assertStringContainsString(
            "'importaciones'",
            file_get_contents(base_path('database/seeders/ExtencionSeeder.php')),
            'ExtencionSeeder tiene que incluir el slug importaciones.'
        );

        $entrada = null;

        foreach (ExtencionEmpresaDescriptionSeeder::padron() as $fila) {

            if ($fila['slug'] === 'importaciones') {
                $entrada = $fila;
            }
        }

        $this->assertNotNull($entrada, 'El padron de descripciones tiene que traer importaciones.');
        $this->assertNotEmpty($entrada['description'], 'La extension lleva descripcion en el padron.');
        $this->assertNotEmpty($entrada['modulo'], 'Y modulo.');
        $this->assertFalse((bool) $entrada['en_desuso'], 'La extension esta vigente.');

        /* Precondicion armada dentro de la transaccion: una base de produccion vieja, sin la extension. */
        ExtencionEmpresa::where('slug', 'importaciones')->delete();

        $this->assertSame(0, ExtencionEmpresa::where('slug', 'importaciones')->count(), 'Precondicion: la base no tiene la extension.');

        $this->sembrar('ExtencionImportacionesSeeder');
        $this->sembrar('ExtencionImportacionesSeeder');

        $filas = ExtencionEmpresa::where('slug', 'importaciones')->get();

        $this->assertCount(1, $filas, 'Dos corridas dejan UNA extension.');
        $this->assertNotEmpty($filas[0]->name, 'La extension lleva nombre.');
        $this->assertNotEmpty($filas[0]->description, 'La extension lleva descripcion en la base.');
        $this->assertSame($entrada['modulo'], $filas[0]->modulo, 'El modulo del seeder es el del padron.');
        $this->assertSame(0, DB::table('extencion_empresa_user')->where('extencion_empresa_id', $filas[0]->id)->count(), 'El seeder crea la fila del catalogo, no la asigna a ningun comercio.');
    }

    /**
     * CA14: el padron suma esta extension: 107 en total, sin slugs repetidos.
     *
     * @group importaciones
     * @test
     */
    public function test_el_padron_tiene_107_sin_repetidos()
    {
        $padron = ExtencionEmpresaDescriptionSeeder::padron();

        $slugs = [];

        foreach ($padron as $fila) {
            $slugs[] = $fila['slug'];
        }

        $this->assertCount(109, $padron, 'El padron suma importaciones a las 106 anteriores y nota_credito_proveedor_a_compra (108 a 109).');
        $this->assertCount(109, array_unique($slugs), 'Hay slugs repetidos en el padron.');
        $this->assertContains('importaciones', $slugs);
    }

    /**
     * CA14: el catalogo de permisos trae `importaciones.index` e `importaciones.editar` en un mismo grupo, y el seeder
     * standalone los crea una sola vez con el nombre y el grupo del catalogo.
     *
     * @group importaciones
     * @test
     */
    public function test_permisos()
    {
        $filas = PermisosCatalogoHelper::filas();

        $this->assertArrayHasKey('importaciones.index', $filas, 'El catalogo de permisos tiene que incluir importaciones.index.');
        $this->assertArrayHasKey('importaciones.editar', $filas, 'El catalogo de permisos tiene que incluir importaciones.editar.');
        $this->assertNotEmpty($filas['importaciones.index']['grupo']);
        $this->assertSame($filas['importaciones.index']['grupo'], $filas['importaciones.editar']['grupo'], 'Los dos permisos van en el mismo grupo.');
        $this->assertNotSame($filas['importaciones.index']['nombre'], $filas['importaciones.editar']['nombre'], 'Y se llaman distinto.');

        PermissionEmpresa::whereIn('slug', ['importaciones.index', 'importaciones.editar'])->delete();

        $this->sembrar('PermissionImportacionesSeeder');
        $this->sembrar('PermissionImportacionesSeeder');

        foreach (['importaciones.index', 'importaciones.editar'] as $slug) {

            $permisos = PermissionEmpresa::where('slug', $slug)->get();

            $this->assertCount(1, $permisos, 'Dos corridas dejan UN permiso '.$slug.'.');
            $this->assertSame($filas[$slug]['nombre'], $permisos[0]->name, 'El seeder usa el nombre del catalogo.');
            $this->assertSame($filas[$slug]['grupo'], $permisos[0]->model_name, 'Y el grupo del catalogo.');
        }
    }

    /**
     * CA14: las cuatro tablas de negocio se vacian en el reset y ninguna esta en mas de una lista.
     *
     * @group importaciones
     * @test
     */
    public function test_tablas_clasificadas_en_el_reset()
    {
        $this->assert_esquema();

        foreach (self::TABLAS_A_VACIAR as $tabla) {

            $this->assertContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR, $tabla.' se vacia en el reset.');
            $this->assertNotContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION);
            $this->assertNotContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_DE_SISTEMA);
        }
    }

    /**
     * CA14: `import_dispatches` esta en las EXCLUIDAS del catalogo de escritura del asistente de IA, con un motivo, y
     * ninguna ruta de recurso queda sin revisar (con la ruta `POST api/import-dispatches` ya registrada).
     *
     * @group importaciones
     * @test
     */
    public function test_excluida_de_la_escritura_del_asistente()
    {
        $hay_ruta = false;

        foreach (Route::getRoutes() as $ruta) {

            if ($ruta->uri() === 'api/import-dispatches' && in_array('POST', $ruta->methods(), true) && substr($ruta->getActionName(), -6) === '@store') {
                $hay_ruta = true;
            }
        }

        $this->assertTrue($hay_ruta, 'Precondicion: existe POST api/import-dispatches (@store), la ruta que el catalogo de IA tiene que revisar.');
        $this->assertArrayHasKey('import_dispatches', CatalogoIa::EXCLUIDAS, 'import_dispatches tiene que estar en EXCLUIDAS.');
        $this->assertNotEmpty(CatalogoIa::EXCLUIDAS['import_dispatches'], 'La exclusion lleva su motivo.');
        $this->assertFalse(CatalogoIa::existe('import_dispatches'), 'El asistente no escribe despachos de importacion.');
        $this->assertArrayNotHasKey('import_dispatches', CatalogoIa::entidades());
        $this->assertSame([], CatalogoIa::entidades_sin_revisar(), 'Ninguna ruta de recurso queda sin revisar.');
    }

    /**
     * Plan §2: columnas de las cuatro tablas y de `provider_orders`, sin foreign keys, sin unicos, indices con el nombre
     * corto del plan y modelos con `scopeWithAll`.
     *
     * @group importaciones
     * @test
     */
    public function test_esquema_de_las_tablas_nuevas()
    {
        $this->assert_esquema();

        $this->assertTrue(Schema::hasColumns('import_dispatches', [
            'id', 'user_id', 'number', 'dispatch_date', 'provider_id', 'moneda_id', 'exchange_rate', 'allocation_method',
            'address_id', 'status', 'provider_order_id', 'notes', 'created_at', 'updated_at',
        ]), 'Columnas de import_dispatches segun el plan.');

        $this->assertTrue(Schema::hasColumns('import_dispatch_items', [
            'id', 'user_id', 'import_dispatch_id', 'article_id', 'amount', 'fob_unit', 'unit_weight', 'lot_code',
            'lot_expiration_date', 'update_cost', 'allocated_cost', 'unit_cost', 'created_at', 'updated_at',
        ]), 'Columnas de import_dispatch_items segun el plan.');

        $this->assertTrue(Schema::hasColumns('import_dispatch_costs', [
            'id', 'user_id', 'import_dispatch_id', 'type', 'description', 'provider_id', 'moneda_id', 'amount', 'vat',
            'vat_perception', 'income_tax_perception', 'iibb_perception', 'created_at', 'updated_at',
        ]), 'Columnas de import_dispatch_costs segun el plan.');

        $this->assertTrue(Schema::hasColumns('import_dispatch_settlements', [
            'id', 'user_id', 'import_dispatch_id', 'settled_at', 'total_cost', 'created_at', 'updated_at',
        ]), 'Columnas de import_dispatch_settlements segun el plan.');

        $tablas = ['import_dispatches', 'import_dispatch_items', 'import_dispatch_costs', 'import_dispatch_settlements'];

        $base = DB::connection()->getDatabaseName();

        $con_foreign_keys = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', $base)
            ->whereIn('TABLE_NAME', array_merge($tablas, ['provider_orders']))
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->where(function ($query) use ($tablas) {
                $query->whereIn('TABLE_NAME', $tablas)->orWhere('COLUMN_NAME', 'import_dispatch_id');
            })
            ->count();

        $this->assertSame(0, $con_foreign_keys, 'Las migraciones nuevas no llevan foreign keys.');

        $indices = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', $base)
            ->whereIn('TABLE_NAME', array_merge($tablas, ['provider_orders']))
            ->pluck('INDEX_NAME')
            ->unique()
            ->values()
            ->all();

        foreach (['idisp_user_date_idx', 'idisp_po_idx', 'idisp_item_disp_idx', 'idisp_cost_disp_idx', 'idisp_set_disp_idx', 'po_import_disp_idx'] as $indice) {
            $this->assertContains($indice, $indices, 'Falta el indice '.$indice.' del plan.');
        }

        $unicos = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', $base)
            ->whereIn('TABLE_NAME', $tablas)
            ->where('NON_UNIQUE', 0)
            ->where('INDEX_NAME', '<>', 'PRIMARY')
            ->count();

        $this->assertSame(0, $unicos, 'Sin indices unicos: la unicidad de la liquidacion la garantiza el candado.');

        $nombres_largos = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', $base)
            ->whereIn('TABLE_NAME', $tablas)
            ->whereRaw('CHAR_LENGTH(INDEX_NAME) > 20')
            ->count();

        $this->assertSame(0, $nombres_largos, 'Nombres de indice cortos.');

        foreach (['ImportDispatch', 'ImportDispatchItem', 'ImportDispatchCost', 'ImportDispatchSettlement'] as $modelo) {

            $clase = 'App\\Models\\'.$modelo;

            $this->assertTrue(class_exists($clase), 'Existe el modelo '.$clase.'.');
            $this->assertTrue(method_exists($clase, 'scopeWithAll'), $clase.' tiene scopeWithAll.');
        }
    }
}
