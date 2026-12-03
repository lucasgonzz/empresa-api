<?php

namespace Tests\Feature\AvisoPrecioCompras;

use App\Models\ExtencionEmpresa;
use Database\Seeders\ExtencionEmpresaDescriptionSeeder;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Compras\ComprasTestCase;

/**
 * Aviso de precio en compras - extension doble (regla del repo: seeder general mas standalone,
 * idempotentes) y padron de descripciones (CA15).
 *
 * El conteo total del padron lo fijan los tests de extensiones que actualiza la construccion
 * (102 con esta mision); aca se mide solo que la extension este en el padron.
 *
 * 🔴 Rojo esperado ANTES de construir: el seeder standalone no existe y la extension no esta en el
 * seeder general ni en el padron.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Seeders_y_padron_Test extends ComprasTestCase
{
    /** Slug de la extension. */
    const SLUG = 'aviso_precio_compras';

    /**
     * CA15: el seeder general y el padron incluyen la extension; el standalone, corrido dos veces, deja
     * UNA fila con nombre, modulo y descripcion.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_seeder_idempotente_y_padron()
    {
        $this->assertStringContainsString(
            "'" . self::SLUG . "'",
            file_get_contents(base_path('database/seeders/ExtencionSeeder.php')),
            'ExtencionSeeder tiene que incluir el slug ' . self::SLUG . '.'
        );

        $entrada = null;

        foreach (ExtencionEmpresaDescriptionSeeder::padron() as $fila) {

            if ($fila['slug'] === self::SLUG) {
                $entrada = $fila;
            }
        }

        $this->assertNotNull($entrada, 'El padron de descripciones tiene que traer ' . self::SLUG . '.');
        $this->assertNotEmpty($entrada['description'], 'La extension lleva descripcion en el padron.');
        $this->assertNotEmpty($entrada['modulo'], 'La extension lleva modulo en el padron.');
        $this->assertFalse((bool) $entrada['en_desuso'], 'La extension esta vigente.');

        /* Precondicion armada dentro de la transaccion: una base que todavia no la tiene. */
        ExtencionEmpresa::where('slug', self::SLUG)->delete();

        $this->assertEquals(0, ExtencionEmpresa::where('slug', self::SLUG)->count(), 'Precondicion: la base no tiene la extension.');

        Artisan::call('db:seed', ['--class' => 'ExtencionAvisoPrecioComprasSeeder']);
        Artisan::call('db:seed', ['--class' => 'ExtencionAvisoPrecioComprasSeeder']);

        $extensiones = ExtencionEmpresa::where('slug', self::SLUG)->get();

        $this->assertCount(1, $extensiones, 'Dos corridas dejan UNA extension.');
        $this->assertNotEmpty($extensiones[0]->name, 'La extension lleva nombre.');
        $this->assertNotEmpty($extensiones[0]->description, 'La extension lleva descripcion en la base.');
        $this->assertNotEmpty($extensiones[0]->modulo, 'La extension lleva modulo en la base.');
    }
}
