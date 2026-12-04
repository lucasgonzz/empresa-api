<?php

namespace Tests\Feature\TransferenciasEntreUnidades;

use App\Http\Controllers\Helpers\PermisosCatalogoHelper;
use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use App\Models\ConceptoStockMovement;
use App\Models\DepositMovementDifference;
use App\Models\DepositMovementLine;
use App\Models\PermissionEmpresa;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Transferencias entre unidades (c2), CA13 - la regla del repo: conceptos y permisos nuevos van en el seeder general Y en uno
 * standalone idempotente; las dos tablas nuevas son datos del negocio para el reset; el esquema cumple las reglas de migraciones
 * (sin foreign keys, índices cortos, columnas nulas o con default) y los modelos nuevos llevan `scopeWithAll`.
 *
 * Las listas cerradas de `Empleados/2_Catalogo_de_permisos_Test`, `Migraciones/MigracionesIdempotentesTest` y de
 * `PdfDeVentaPublico/2_Descarga_rutas_protegidas_Test` se amplían en el mismo commit de aceptación.
 *
 * @group transferencias-entre-unidades
 */
class Seeders_permisos_y_reset_Test extends TransferenciasTestCase
{
    /** Los tres conceptos de stock de la transferencia. */
    const CONCEPTOS = ['Envio a otra unidad', 'Recepcion de otra unidad', 'Devolucion de envio a otra unidad'];

    /** Los tres permisos de la transferencia. */
    const PERMISOS = ['unidades_transferencias.index', 'unidades_transferencias.enviar', 'unidades_transferencias.recibir'];

    /**
     * Corre un seeder por Artisan, como en producción (`php artisan db:seed --class=...`).
     *
     * @param string $clase
     * @return void
     */
    protected function sembrar($clase)
    {
        Artisan::call('db:seed', ['--class' => $clase]);
    }

    /**
     * CA13: el standalone de conceptos corrido dos veces deja UN concepto de cada uno; el seeder general los incluye y en una base
     * vacía los crea.
     *
     * @test
     */
    public function test_seeders_de_conceptos()
    {
        $general = file_get_contents(base_path('database/seeders/ConceptoStockMovementSeeder.php'));

        foreach (self::CONCEPTOS as $nombre) {
            $this->assertStringContainsString("'".$nombre."'", $general, 'ConceptoStockMovementSeeder tiene que incluir "'.$nombre.'".');
        }

        /* Standalone sobre una base de producción "vieja": sin los conceptos. */
        ConceptoStockMovement::whereIn('name', self::CONCEPTOS)->delete();

        $this->assertSame(0, ConceptoStockMovement::whereIn('name', self::CONCEPTOS)->count(), 'Precondición: la base no tiene los conceptos.');

        $this->sembrar('ConceptoStockMovementTransferenciasSeeder');
        $this->sembrar('ConceptoStockMovementTransferenciasSeeder');

        foreach (self::CONCEPTOS as $nombre) {
            $this->assertSame(1, ConceptoStockMovement::where('name', $nombre)->count(), 'Dos corridas dejan UN concepto "'.$nombre.'".');
        }

        /* General sobre una base vacía (dentro de la transacción del test). */
        DB::table('concepto_stock_movements')->delete();

        $this->sembrar('ConceptoStockMovementSeeder');

        foreach (self::CONCEPTOS as $nombre) {
            $this->assertSame(1, ConceptoStockMovement::where('name', $nombre)->count(), 'El seeder general crea "'.$nombre.'".');
        }
    }

    /**
     * CA13: el catálogo de permisos trae los tres slugs en el grupo "Unidades de negocio" y el standalone los crea una sola vez.
     *
     * @test
     */
    public function test_permisos()
    {
        $filas = PermisosCatalogoHelper::filas();

        foreach (self::PERMISOS as $slug) {
            $this->assertArrayHasKey($slug, $filas, 'El catálogo de permisos tiene que incluir '.$slug.'.');
            $this->assertSame('Unidades de negocio', $filas[$slug]['grupo'], $slug.' va en el grupo "Unidades de negocio".');
            $this->assertNotEmpty($filas[$slug]['nombre'], $slug.' lleva nombre.');
        }

        PermissionEmpresa::whereIn('slug', self::PERMISOS)->delete();

        $this->sembrar('PermissionTransferenciasUnidadesSeeder');
        $this->sembrar('PermissionTransferenciasUnidadesSeeder');

        foreach (self::PERMISOS as $slug) {

            $permisos = PermissionEmpresa::where('slug', $slug)->get();

            $this->assertCount(1, $permisos, 'Dos corridas dejan UN permiso '.$slug.'.');
            $this->assertSame($filas[$slug]['nombre'], $permisos[0]->name, 'El seeder usa el nombre del catálogo.');
            $this->assertSame('Unidades de negocio', $permisos[0]->model_name, 'Y el grupo del catálogo.');
        }

        $this->assertSame(3, PermissionEmpresa::whereIn('slug', self::PERMISOS)->count(), 'En total, tres permisos sin duplicados.');
    }

    /**
     * CA13: las dos tablas nuevas son datos del negocio (el reset las vacía) y no están en más de una lista.
     *
     * @test
     */
    public function test_tablas_clasificadas_en_el_reset()
    {
        foreach (['deposit_movement_lines', 'deposit_movement_differences'] as $tabla) {

            $this->assertContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR, $tabla.' es dato del negocio: el reset la vacía (junto a deposit_movements).');
            $this->assertNotContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_DE_CONFIGURACION);
            $this->assertNotContains($tabla, CatalogoDeTablasDelResetHelper::TABLAS_DE_SISTEMA);
        }
    }

    /**
     * Columna de una tabla desde `information_schema` (null si no existe).
     *
     * @param string $tabla
     * @param string $columna
     * @return object|null
     */
    protected function columna($tabla, $columna)
    {
        return DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())->where('TABLE_NAME', $tabla)->where('COLUMN_NAME', $columna)
            ->first();
    }

    /**
     * Índices de una tabla: `[nombre => [columnas en orden]]`.
     *
     * @param string $tabla
     * @return array
     */
    protected function indices($tabla)
    {
        $indices = [];

        $filas = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())->where('TABLE_NAME', $tabla)
            ->orderBy('INDEX_NAME')->orderBy('SEQ_IN_INDEX')->get();

        foreach ($filas as $fila) {
            $indices[$fila->INDEX_NAME][] = $fila->COLUMN_NAME;
        }

        return $indices;
    }

    /**
     * CA13 / plan §2: columnas, índices cortos, defaults y nulos de las tres migraciones; sin foreign keys; `scopeWithAll` en los
     * modelos nuevos.
     *
     * @test
     */
    public function test_esquema_de_las_tablas()
    {
        $this->assert_esquema_transferencias();

        /* deposit_movements: columnas nuevas, todas nulas. */
        foreach (['transfer_status', 'from_business_unit_id', 'to_business_unit_id', 'shipping_note_number', 'receipt_note_number', 'sent_at', 'sent_user_id', 'transfer_received_at', 'received_user_id', 'shipping_notes', 'receipt_notes'] as $nombre) {

            $columna = $this->columna('deposit_movements', $nombre);

            $this->assertNotNull($columna, 'Falta deposit_movements.'.$nombre.'.');
            $this->assertSame('YES', $columna->IS_NULLABLE, 'deposit_movements.'.$nombre.' admite null (los movimientos de siempre no la llenan).');
            $this->assertTrue(is_null($columna->COLUMN_DEFAULT) || strtoupper((string) $columna->COLUMN_DEFAULT) === 'NULL', 'deposit_movements.'.$nombre.' sin default.');
        }

        $this->assertSame('30', (string) $this->columna('deposit_movements', 'transfer_status')->CHARACTER_MAXIMUM_LENGTH, 'transfer_status es string(30).');
        $this->assertSame(['user_id', 'transfer_status'], $this->indices('deposit_movements')['dm_user_tstat_idx'], 'Índice dm_user_tstat_idx(user_id, transfer_status).');

        /* deposit_movement_lines. */
        foreach (['id', 'user_id', 'deposit_movement_id', 'article_id', 'article_variant_id', 'article_lot_id', 'sent_amount', 'received_amount', 'missing_amount', 'unit_cost', 'created_at', 'updated_at'] as $nombre) {
            $this->assertNotNull($this->columna('deposit_movement_lines', $nombre), 'Falta deposit_movement_lines.'.$nombre.'.');
        }

        $this->assertSame('0.00', number_format((float) $this->columna('deposit_movement_lines', 'sent_amount')->COLUMN_DEFAULT, 2, '.', ''), 'sent_amount default 0.');
        $this->assertSame('0.00', number_format((float) $this->columna('deposit_movement_lines', 'missing_amount')->COLUMN_DEFAULT, 2, '.', ''), 'missing_amount default 0.');
        $this->assertSame('YES', $this->columna('deposit_movement_lines', 'received_amount')->IS_NULLABLE, 'received_amount es null hasta que se recibe.');
        $this->assertSame('YES', $this->columna('deposit_movement_lines', 'article_lot_id')->IS_NULLABLE, 'article_lot_id es null en un artículo sin lotes.');
        $this->assertSame('YES', $this->columna('deposit_movement_lines', 'unit_cost')->IS_NULLABLE);

        $indices_lineas = $this->indices('deposit_movement_lines');

        $this->assertSame(['deposit_movement_id'], $indices_lineas['dml_dm_idx'], 'Índice dml_dm_idx.');
        $this->assertSame(['user_id'], $indices_lineas['dml_user_idx'], 'Índice dml_user_idx.');

        /* deposit_movement_differences. */
        foreach (['id', 'user_id', 'deposit_movement_id', 'deposit_movement_line_id', 'kind', 'amount', 'unit_cost', 'from_missing', 'stock_movement_id', 'notes', 'created_by_user_id', 'created_at', 'updated_at'] as $nombre) {
            $this->assertNotNull($this->columna('deposit_movement_differences', $nombre), 'Falta deposit_movement_differences.'.$nombre.'.');
        }

        $this->assertSame('20', (string) $this->columna('deposit_movement_differences', 'kind')->CHARACTER_MAXIMUM_LENGTH, 'kind es string(20).');

        $indices_diferencias = $this->indices('deposit_movement_differences');

        $this->assertSame(['deposit_movement_id'], $indices_diferencias['dmd_dm_idx'], 'Índice dmd_dm_idx.');
        $this->assertSame(['user_id', 'kind'], $indices_diferencias['dmd_user_kind_idx'], 'Índice dmd_user_kind_idx(user_id, kind).');

        /* Sin foreign keys en ninguna de las tres. */
        foreach (['deposit_movements', 'deposit_movement_lines', 'deposit_movement_differences'] as $tabla) {

            $con_fk = DB::table('information_schema.KEY_COLUMN_USAGE')
                ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())->where('TABLE_NAME', $tabla)
                ->whereNotNull('REFERENCED_TABLE_NAME')->count();

            $this->assertSame(0, $con_fk, $tabla.' no lleva foreign keys.');
        }

        /* Modelos nuevos con scopeWithAll. */
        $this->assertTrue(method_exists(DepositMovementLine::class, 'scopeWithAll'), 'DepositMovementLine tiene scopeWithAll.');
        $this->assertTrue(method_exists(DepositMovementDifference::class, 'scopeWithAll'), 'DepositMovementDifference tiene scopeWithAll.');
    }
}
