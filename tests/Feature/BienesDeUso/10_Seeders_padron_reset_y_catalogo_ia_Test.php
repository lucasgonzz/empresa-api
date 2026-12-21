<?php

namespace Tests\Feature\BienesDeUso;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as CatalogoIa;
use App\Http\Controllers\Helpers\PermisosCatalogoHelper;
use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use App\Models\ExtencionEmpresa;
use App\Models\FixedAsset;
use App\Models\FixedAssetCategory;
use App\Models\FixedAssetDepreciation;
use App\Models\FixedAssetDepreciationRun;
use App\Models\PermissionEmpresa;
use Database\Seeders\ExtencionEmpresaDescriptionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Bienes de uso (d2), CA16 - la extension `bienes_de_uso` cumple la regla del repo (seeder general mas standalone
 * idempotentes, padron de descripciones de 104), los permisos nuevos estan en el catalogo y en un seeder
 * standalone, las tablas estan clasificadas en el reset de datos, `fixed_assets` esta excluida de la escritura del
 * asistente de IA y el esquema cumple las reglas de migraciones (sin foreign keys, indices cortos, unicos de
 * columnas cortas).
 *
 * Los cuatro tests de conteo del padron (103 a 104) se actualizan en este mismo commit: `Extenciones/2_...`,
 * `Contabilidad/18_...`, `FceMipyme/8_...` y `FormulasProduccion/9_...`. Las misiones paralelas (`centros-de-costo`,
 * `api-datos-tableros`) suman cada una la suya: quien mergee despues ajusta el numero.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 *
 * Cambio de contrato (misión soporte-t250-m82): el padrón suma `nota_credito_proveedor_a_compra` y pasa de 108 a 109 filas.
 */
class Seeders_padron_reset_y_catalogo_ia_Test extends BienesDeUsoTestCase
{
    /** Tablas de negocio que el reset vacia. */
    const TABLAS_A_VACIAR = ['fixed_assets', 'fixed_asset_depreciations', 'fixed_asset_depreciation_runs'];

    /** Tabla de configuracion que el reset conserva (como el plan de cuentas). */
    const TABLAS_DE_CONFIGURACION = ['fixed_asset_categories'];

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
     * CA16: el seeder general y el padron incluyen la extension; el standalone corrido dos veces deja UNA fila con
     * nombre, modulo "Contabilidad" y descripcion, y no la asigna a ningun comercio.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_extension_idempotente_y_en_el_padron()
    {
        $this->assertStringContainsString(
            "'bienes_de_uso'",
            file_get_contents(base_path('database/seeders/ExtencionSeeder.php')),
            'ExtencionSeeder tiene que incluir el slug bienes_de_uso.'
        );

        $entrada = null;

        foreach (ExtencionEmpresaDescriptionSeeder::padron() as $fila) {

            if ($fila['slug'] === 'bienes_de_uso') {
                $entrada = $fila;
            }
        }

        $this->assertNotNull($entrada, 'El padron de descripciones tiene que traer bienes_de_uso.');
        $this->assertNotEmpty($entrada['description'], 'La extension lleva descripcion en el padron.');
        $this->assertSame('Contabilidad', $entrada['modulo']);
        $this->assertFalse((bool) $entrada['en_desuso'], 'La extension esta vigente.');

        /* Precondicion armada dentro de la transaccion: una base de produccion vieja, sin la extension. */
        ExtencionEmpresa::where('slug', 'bienes_de_uso')->delete();

        $this->assertSame(0, ExtencionEmpresa::where('slug', 'bienes_de_uso')->count(), 'Precondicion: la base no tiene la extension.');

        $this->sembrar('ExtencionBienesDeUsoSeeder');
        $this->sembrar('ExtencionBienesDeUsoSeeder');

        $filas = ExtencionEmpresa::where('slug', 'bienes_de_uso')->get();

        $this->assertCount(1, $filas, 'Dos corridas dejan UNA extension.');
        $this->assertSame('Bienes de uso y amortizaciones', $filas[0]->name);
        $this->assertSame('Contabilidad', $filas[0]->modulo);
        $this->assertNotEmpty($filas[0]->description, 'La extension lleva descripcion en la base.');
        $this->assertSame(0, DB::table('extencion_empresa_user')->where('extencion_empresa_id', $filas[0]->id)->count(), 'El seeder crea la fila del catalogo, no la asigna a ningun comercio.');
    }

    /**
     * CA16: el padron suma esta extension: 104 en total, sin slugs repetidos.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_el_padron_tiene_104_sin_repetidos()
    {
        $padron = ExtencionEmpresaDescriptionSeeder::padron();

        $slugs = [];

        foreach ($padron as $fila) {
            $slugs[] = $fila['slug'];
        }

        $this->assertCount(109, $padron, 'El padron suma bienes_de_uso, centros_de_costo y api_datos e importaciones y multiempresa a las 103 anteriores y nota_credito_proveedor_a_compra (108 a 109).');
        $this->assertCount(109, array_unique($slugs), 'Hay slugs repetidos en el padron.');
        $this->assertContains('bienes_de_uso', $slugs);
    }

    /**
     * CA16: el catalogo de permisos trae `bienes_uso.index` y `bienes_uso.editar` en el grupo "Bienes de uso" con
     * los nombres del plan, y el seeder standalone los crea una sola vez.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_permisos()
    {
        $filas = PermisosCatalogoHelper::filas();

        $this->assertArrayHasKey('bienes_uso.index', $filas, 'El catalogo de permisos tiene que incluir bienes_uso.index.');
        $this->assertArrayHasKey('bienes_uso.editar', $filas, 'El catalogo de permisos tiene que incluir bienes_uso.editar.');
        $this->assertSame('Bienes de uso', $filas['bienes_uso.index']['grupo']);
        $this->assertSame('Bienes de uso', $filas['bienes_uso.editar']['grupo']);
        $this->assertSame('Entrar a Bienes de uso (listado y amortizaciones)', $filas['bienes_uso.index']['nombre']);
        $this->assertSame('Bienes de uso: cargar, editar, dar de baja y amortizar', $filas['bienes_uso.editar']['nombre']);

        PermissionEmpresa::whereIn('slug', ['bienes_uso.index', 'bienes_uso.editar'])->delete();

        $this->sembrar('PermissionBienesUsoSeeder');
        $this->sembrar('PermissionBienesUsoSeeder');

        foreach (['bienes_uso.index', 'bienes_uso.editar'] as $slug) {

            $permisos = PermissionEmpresa::where('slug', $slug)->get();

            $this->assertCount(1, $permisos, 'Dos corridas dejan UN permiso '.$slug.'.');
            $this->assertSame($filas[$slug]['nombre'], $permisos[0]->name, 'El seeder usa el nombre del catalogo.');
            $this->assertSame('Bienes de uso', $permisos[0]->model_name, 'Y el grupo del catalogo.');
        }
    }

    /**
     * CA16: las tres tablas de negocio se vacian en el reset, la de rubros es configuracion y se conserva, y
     * ninguna esta en mas de una lista.
     *
     * @group bienes-de-uso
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

        foreach (self::TABLAS_DE_CONFIGURACION as $tabla) {

            $this->assertContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION, $tabla.' es configuracion y el reset la conserva.');
            $this->assertNotContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR);
            $this->assertNotContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_DE_SISTEMA);
        }
    }

    /**
     * CA16: `fixed_assets` esta en las EXCLUIDAS del catalogo de escritura del asistente de IA, con un motivo, y
     * ninguna ruta de recurso queda sin revisar (con la ruta `POST api/fixed-assets` ya registrada).
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_excluida_de_la_escritura_del_asistente()
    {
        $hay_ruta = false;

        foreach (Route::getRoutes() as $ruta) {

            if ($ruta->uri() === 'api/fixed-assets' && in_array('POST', $ruta->methods(), true) && substr($ruta->getActionName(), -6) === '@store') {
                $hay_ruta = true;
            }
        }

        $this->assertTrue($hay_ruta, 'Precondicion: existe POST api/fixed-assets (@store), la ruta que el catalogo de IA tiene que revisar.');
        $this->assertArrayHasKey('fixed_assets', CatalogoIa::EXCLUIDAS, 'fixed_assets tiene que estar en EXCLUIDAS.');
        $this->assertNotEmpty(CatalogoIa::EXCLUIDAS['fixed_assets'], 'La exclusion lleva su motivo.');
        $this->assertFalse(CatalogoIa::existe('fixed_assets'), 'El asistente no escribe bienes de uso.');
        $this->assertArrayNotHasKey('fixed_assets', CatalogoIa::entidades());
        $this->assertSame([], CatalogoIa::entidades_sin_revisar(), 'Ninguna ruta de recurso queda sin revisar.');
    }

    /**
     * Plan §2.2: columnas de las cuatro tablas y de `users`, sin foreign keys, unicos de (int, char(7)) con nombre
     * corto y modelos con `scopeWithAll`.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_esquema_de_las_tablas_nuevas()
    {
        $this->assert_esquema();

        $this->assertTrue(Schema::hasColumns('fixed_asset_categories', ['id', 'user_id', 'name', 'default_useful_life_months', 'created_at', 'updated_at']));

        $this->assertTrue(Schema::hasColumns('fixed_assets', [
            'id', 'user_id', 'business_unit_id', 'fixed_asset_category_id', 'name', 'identification', 'acquired_at',
            'origin_value', 'useful_life_months', 'residual_value', 'method', 'disposed_at', 'disposal_type',
            'disposal_price', 'disposal_notes', 'notes', 'created_at', 'updated_at',
        ]), 'Columnas de fixed_assets segun el plan.');

        $this->assertTrue(Schema::hasColumns('fixed_asset_depreciation_runs', ['id', 'user_id', 'period', 'entry_date', 'frequency', 'created_at', 'updated_at']));

        $this->assertTrue(Schema::hasColumns('fixed_asset_depreciations', [
            'id', 'user_id', 'fixed_asset_id', 'fixed_asset_depreciation_run_id', 'period', 'amount', 'created_at', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumn('users', 'fixed_asset_entry_frequency'), 'users.fixed_asset_entry_frequency.');

        $base = DB::connection()->getDatabaseName();

        $con_foreign_keys = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', $base)
            ->whereIn('TABLE_NAME', ['fixed_asset_categories', 'fixed_assets', 'fixed_asset_depreciation_runs', 'fixed_asset_depreciations'])
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->count();

        $this->assertSame(0, $con_foreign_keys, 'Las migraciones nuevas no llevan foreign keys.');

        /* Los dos unicos son la garantia real contra el doble clic y el comando mas el boton a la vez. */
        $unicos = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', $base)
            ->whereIn('TABLE_NAME', ['fixed_asset_depreciation_runs', 'fixed_asset_depreciations'])
            ->where('NON_UNIQUE', 0)
            ->where('INDEX_NAME', '<>', 'PRIMARY')
            ->pluck('INDEX_NAME')
            ->unique()
            ->values()
            ->all();

        sort($unicos);

        $this->assertSame(['fad_asset_per_uq', 'fadr_user_per_uq'], $unicos, 'Un unico por (dueño, periodo) en las corridas y otro por (bien, periodo) en las cuotas.');

        $nombres_largos = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', $base)
            ->whereIn('TABLE_NAME', ['fixed_asset_categories', 'fixed_assets', 'fixed_asset_depreciation_runs', 'fixed_asset_depreciations'])
            ->whereRaw('CHAR_LENGTH(INDEX_NAME) > 20')
            ->count();

        $this->assertSame(0, $nombres_largos, 'Nombres de indice cortos.');

        foreach ([FixedAsset::class, FixedAssetCategory::class, FixedAssetDepreciation::class, FixedAssetDepreciationRun::class] as $modelo) {
            $this->assertTrue(method_exists($modelo, 'scopeWithAll'), $modelo.' tiene scopeWithAll.');
        }
    }

    /**
     * Plan §2.2: el duplicado de (bien, periodo) o de (dueño, periodo) lo rechaza la base, no solo el codigo.
     *
     * @group bienes-de-uso
     * @test
     */
    public function test_los_unicos_rechazan_duplicados()
    {
        $this->dar_extension_bienes();

        $bien = $this->crear_bien();

        $ahora = \Carbon\Carbon::now();

        $corrida = DB::table('fixed_asset_depreciation_runs')->insertGetId([
            'user_id' => $this->usuario()->id, 'period' => '2027-01', 'entry_date' => '2027-01-31', 'frequency' => 'monthly', 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);

        $cuota = [
            'user_id' => $this->usuario()->id, 'fixed_asset_id' => $bien['id'], 'fixed_asset_depreciation_run_id' => $corrida,
            'period' => '2027-01', 'amount' => 20000, 'created_at' => $ahora, 'updated_at' => $ahora,
        ];

        DB::table('fixed_asset_depreciations')->insert($cuota);

        $rechazadas = 0;

        foreach (['fixed_asset_depreciations' => $cuota, 'fixed_asset_depreciation_runs' => ['user_id' => $this->usuario()->id, 'period' => '2027-01', 'entry_date' => '2027-01-31', 'frequency' => 'monthly', 'created_at' => $ahora, 'updated_at' => $ahora]] as $tabla => $fila) {

            DB::beginTransaction();

            try {
                DB::table($tabla)->insert($fila);
            } catch (\Illuminate\Database\QueryException $e) {
                $rechazadas++;
            }

            DB::rollBack();
        }

        $this->assertSame(2, $rechazadas, 'La base rechaza la cuota y la corrida duplicadas.');
    }
}
