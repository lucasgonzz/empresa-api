<?php

namespace Tests\Feature\Lotes;

use App\Http\Controllers\Helpers\PermisosCatalogoHelper;
use App\Models\ConceptoStockMovement;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use Illuminate\Support\Facades\Artisan;

/**
 * Lotes y vencimientos (a1) - seeders (regla del repo: general + standalone, idempotentes).
 *
 * Cubre CA16: `ExtencionSeeder` incluye el slug; el seeder standalone de la extension, el del
 * permiso `lotes.index` y el del concepto "Baja de lote" corridos DOS veces dejan UNA sola fila.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promocion de constructor, readonly, enum ni #[...].
 */
class Seeders_de_lotes_Test extends LotesTestCase
{
    /** Parte de una base de produccion "vieja": ni extension ni concepto cargados. */
    protected $con_extension = false;

    /** El seeder del concepto es el que lo tiene que crear. */
    protected $con_concepto_baja = false;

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
     * CA16: general e idempotencia de los tres standalone.
     *
     * @group lotes
     * @test
     */
    public function test_seeders_idempotentes()
    {
        /* General: el catalogo de extensiones, el de descripciones, los conceptos y los permisos. */
        $this->assertStringContainsString(
            "'lotes_vencimientos'",
            file_get_contents(base_path('database/seeders/ExtencionSeeder.php')),
            'ExtencionSeeder tiene que incluir el slug lotes_vencimientos.'
        );

        $this->assertStringContainsString(
            "'lotes_vencimientos'",
            file_get_contents(base_path('database/seeders/ExtencionEmpresaDescriptionSeeder.php')),
            'ExtencionEmpresaDescriptionSeeder tiene que describir lotes_vencimientos.'
        );

        $this->assertStringContainsString(
            'Baja de lote',
            file_get_contents(base_path('database/seeders/ConceptoStockMovementSeeder.php')),
            'ConceptoStockMovementSeeder tiene que incluir "Baja de lote".'
        );

        $filas = PermisosCatalogoHelper::filas();

        $this->assertArrayHasKey('lotes.index', $filas, 'El catalogo de permisos tiene que incluir lotes.index.');
        $this->assertEquals('Stock y depósitos', $filas['lotes.index']['grupo']);

        /*
         * Armado de la precondicion "base vieja" dentro de la transaccion del test (se revierte sola):
         * una base sembrada con el ExtencionSeeder general (la de las particiones de la suite completa)
         * ya trae la extension; este test parte de una base de produccion anterior a lotes.
         */
        ExtencionEmpresa::where('slug', 'lotes_vencimientos')->delete();
        PermissionEmpresa::where('slug', 'lotes.index')->delete();
        ConceptoStockMovement::where('name', 'Baja de lote')->delete();

        /* Standalone de la extension: dos corridas, una fila, con name, modulo y description. */
        $this->assertEquals(0, ExtencionEmpresa::where('slug', 'lotes_vencimientos')->count(), 'Precondicion: la base no tiene la extension.');

        $this->sembrar('ExtencionLotesVencimientosSeeder');
        $this->sembrar('ExtencionLotesVencimientosSeeder');

        $extensiones = ExtencionEmpresa::where('slug', 'lotes_vencimientos')->get();

        $this->assertCount(1, $extensiones, 'Dos corridas dejan UNA extension.');
        $this->assertEquals('Lotes y vencimientos', $extensiones[0]->name);
        $this->assertEquals('Produccion y depositos', $extensiones[0]->modulo);
        $this->assertNotEmpty($extensiones[0]->description, 'La extension lleva descripcion.');

        /* Standalone del permiso. */
        $this->sembrar('PermissionLotesIndexSeeder');
        $this->sembrar('PermissionLotesIndexSeeder');

        $this->assertEquals(1, PermissionEmpresa::where('slug', 'lotes.index')->count(), 'Dos corridas dejan UN permiso lotes.index.');

        /* Standalone del concepto. */
        $this->assertEquals(0, ConceptoStockMovement::where('name', 'Baja de lote')->count(), 'Precondicion: la base no tiene el concepto.');

        $this->sembrar('ConceptoStockMovementBajaDeLoteSeeder');
        $this->sembrar('ConceptoStockMovementBajaDeLoteSeeder');

        $this->assertEquals(1, ConceptoStockMovement::where('name', 'Baja de lote')->count(), 'Dos corridas dejan UN concepto "Baja de lote".');
    }
}
