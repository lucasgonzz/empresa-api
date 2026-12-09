<?php

namespace Tests\Feature\Remitos;

use App\Http\Controllers\Helpers\PermisosCatalogoHelper;
use App\Http\Controllers\Helpers\ResetDatosNegocio\CatalogoDeTablasDelResetHelper;
use App\Models\ConceptoStockMovement;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use Database\Seeders\ExtencionEmpresaDescriptionSeeder;
use Illuminate\Support\Facades\Artisan;

/**
 * Remitos y entregas (a3a) - seeders (regla del repo: general mas standalone, idempotentes), permiso
 * `remitos.muestras` y reset de datos de negocio.
 *
 * Cubre CA21: el seeder standalone de la extension, el de los tres conceptos de stock y el del
 * permiso corridos DOS veces dejan UNA sola fila; el seeder general y el padron incluyen la extension
 * (con modulo de ventas y descripcion); las dos tablas nuevas entran en las que el reset vacia.
 *
 * El conteo total del padron (101) lo fijan los tests de extensiones que actualiza la construccion;
 * aca se mide solo que la extension de remitos este en el padron.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Seeders_permiso_y_reset_Test extends RemitosTestCase
{
    /** Parte de una base de produccion "vieja": sin extension, sin conceptos y sin permiso. */
    protected $con_remitos = false;

    /** Los conceptos los tiene que crear el seeder. */
    protected $con_conceptos_remitos = false;

    /** El permiso lo tiene que crear el seeder. */
    protected $con_permiso_muestras = false;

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
     * CA21: la extension. General (catalogo y padron) y standalone idempotente.
     *
     * @group remitos
     * @test
     */
    public function test_extension_idempotente()
    {
        $this->assertStringContainsString(
            "'remitos_entregas'",
            file_get_contents(base_path('database/seeders/ExtencionSeeder.php')),
            'ExtencionSeeder tiene que incluir el slug remitos_entregas.'
        );

        $entrada = null;

        foreach (ExtencionEmpresaDescriptionSeeder::padron() as $fila) {

            if ($fila['slug'] === 'remitos_entregas') {
                $entrada = $fila;
            }
        }

        $this->assertNotNull($entrada, 'El padron de descripciones tiene que traer remitos_entregas.');
        $this->assertNotEmpty($entrada['description'], 'La extension lleva descripcion.');
        $this->assertStringContainsStringIgnoringCase('ventas', $entrada['modulo'], 'La extension va en el modulo de ventas.');
        $this->assertFalse((bool) $entrada['en_desuso'], 'La extension esta vigente.');

        /* Precondicion armada dentro de la transaccion: una base que todavia no la tiene. */
        ExtencionEmpresa::where('slug', 'remitos_entregas')->delete();

        $this->assertEquals(0, ExtencionEmpresa::where('slug', 'remitos_entregas')->count(), 'Precondicion: la base no tiene la extension.');

        $this->sembrar('ExtencionRemitosEntregasSeeder');
        $this->sembrar('ExtencionRemitosEntregasSeeder');

        $extensiones = ExtencionEmpresa::where('slug', 'remitos_entregas')->get();

        $this->assertCount(1, $extensiones, 'Dos corridas dejan UNA extension.');
        $this->assertNotEmpty($extensiones[0]->name, 'La extension lleva nombre.');
        $this->assertNotEmpty($extensiones[0]->description, 'La extension lleva descripcion en la base.');
        $this->assertStringContainsStringIgnoringCase('ventas', (string) $extensiones[0]->modulo, 'La extension va en el modulo de ventas.');
    }

    /**
     * CA21: los tres conceptos de stock, general y standalone idempotente.
     *
     * @group remitos
     * @test
     */
    public function test_conceptos_idempotentes()
    {
        $nombres = ['Remito', 'Remito de muestra', 'Anulacion de remito'];

        $general = file_get_contents(base_path('database/seeders/ConceptoStockMovementSeeder.php'));

        foreach ($nombres as $nombre) {
            $this->assertStringContainsString("'".$nombre."'", $general, 'ConceptoStockMovementSeeder tiene que incluir "'.$nombre.'".');
        }

        /* Precondicion armada dentro de la transaccion: una base que todavia no los tiene. */
        ConceptoStockMovement::whereIn('name', $nombres)->delete();

        $this->assertEquals(0, ConceptoStockMovement::whereIn('name', $nombres)->count(), 'Precondicion: la base no tiene los conceptos.');

        $this->sembrar('ConceptoStockMovementRemitosSeeder');
        $this->sembrar('ConceptoStockMovementRemitosSeeder');

        foreach ($nombres as $nombre) {
            $this->assertEquals(1, ConceptoStockMovement::where('name', $nombre)->count(), 'Dos corridas dejan UN concepto "'.$nombre.'".');
        }
    }

    /**
     * CA21: el permiso `remitos.muestras`, en el catalogo y con seeder standalone idempotente.
     *
     * @group remitos
     * @test
     */
    public function test_permiso_idempotente()
    {
        $filas = PermisosCatalogoHelper::filas();

        $this->assertArrayHasKey('remitos.muestras', $filas, 'El catalogo de permisos tiene que incluir remitos.muestras.');
        $this->assertNotEmpty($filas['remitos.muestras']['grupo'], 'El permiso lleva grupo.');
        $this->assertNotEmpty($filas['remitos.muestras']['nombre'], 'El permiso lleva nombre.');

        /* Precondicion armada dentro de la transaccion: una base que todavia no lo tiene. */
        PermissionEmpresa::where('slug', 'remitos.muestras')->delete();

        $this->assertEquals(0, PermissionEmpresa::where('slug', 'remitos.muestras')->count(), 'Precondicion: la base no tiene el permiso.');

        $this->sembrar('PermissionRemitosMuestrasSeeder');
        $this->sembrar('PermissionRemitosMuestrasSeeder');

        $this->assertEquals(1, PermissionEmpresa::where('slug', 'remitos.muestras')->count(), 'Dos corridas dejan UN permiso remitos.muestras.');
    }

    /**
     * CA21: las tablas de remitos son datos de negocio y el reset las vacia.
     *
     * @group remitos
     * @test
     */
    public function test_las_tablas_de_remitos_se_vacian_en_el_reset()
    {
        $this->assertContains('delivery_notes', CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR, 'delivery_notes se vacia en el reset.');
        $this->assertContains('delivery_note_items', CatalogoDeTablasDelResetHelper::TABLAS_A_VACIAR, 'delivery_note_items se vacia en el reset.');
    }
}
