<?php

namespace Tests\Feature\CurrentAcount;

use App\Models\ExtencionEmpresa;
use Database\Seeders\ExtencionEmpresaDescriptionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión soporte-t250-m82 (ticket 250, Arfren) — CA1: la extensión `nota_credito_proveedor_a_compra` cumple la regla del
 * repo (seeder general + seeder standalone para producción), nace APAGADA para todos y no se otorga a un sistema nuevo.
 *
 * El padrón de descripciones pasa de 108 a 109 filas: lo miden estos tests y los cinco que ya cuentan el padrón
 * (cambio de contrato previsto en el plan, §3).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 *
 * @group extenciones
 */
class Extension_nota_credito_a_compra_seeders_Test extends EmpresaTestCase
{
    /** Slug de la extensión. */
    const SLUG = 'nota_credito_proveedor_a_compra';

    /** Seeder standalone para las bases de producción existentes. */
    const SEEDER = 'ExtencionNotaCreditoProveedorACompraSeeder';

    /**
     * El seeder standalone existe, crea UNA fila con nombre, módulo y descripción, no la asigna a nadie y una segunda corrida
     * no duplica.
     *
     * @test
     */
    public function el_seeder_crea_la_fila_apagada_e_idempotente()
    {
        $this->assertTrue(class_exists('\\Database\\Seeders\\'.self::SEEDER), 'Falta el seeder standalone '.self::SEEDER.' para producción.');

        // Precondición armada dentro de la transacción: una base de producción vieja, sin la extensión.
        $existente = ExtencionEmpresa::where('slug', self::SLUG)->first();

        if (!is_null($existente)) {
            DB::table('extencion_empresa_user')->where('extencion_empresa_id', $existente->id)->delete();
            $existente->delete();
        }

        $this->assertSame(0, ExtencionEmpresa::where('slug', self::SLUG)->count(), 'Precondición: la base no tiene la extensión.');

        Artisan::call('db:seed', ['--class' => self::SEEDER, '--force' => true]);
        Artisan::call('db:seed', ['--class' => self::SEEDER, '--force' => true]);

        $filas = ExtencionEmpresa::where('slug', self::SLUG)->get();

        $this->assertCount(1, $filas, 'Dos corridas dejan UNA extensión.');
        $this->assertNotEmpty($filas[0]->name);
        $this->assertSame('Compras y proveedores', $filas[0]->modulo);
        $this->assertNotEmpty($filas[0]->description, 'La extensión lleva descripción en la base.');
        $this->assertSame(0, DB::table('extencion_empresa_user')->where('extencion_empresa_id', $filas[0]->id)->count(), 'El seeder crea la fila del catálogo, no la asigna a ningún comercio.');
    }

    /**
     * El seeder general (ExtencionSeeder) nombra el slug y el padrón de descripciones la trae, con 109 filas sin repetidos.
     *
     * @test
     */
    public function el_seeder_general_y_el_padron_la_incluyen()
    {
        $this->assertTrue(
            strpos(file_get_contents(base_path('database/seeders/ExtencionSeeder.php')), "'".self::SLUG."'") !== false,
            'ExtencionSeeder tiene que incluir el slug '.self::SLUG.'.'
        );

        $padron = ExtencionEmpresaDescriptionSeeder::padron();

        $slugs = [];
        $entrada = null;

        foreach ($padron as $fila) {
            $slugs[] = $fila['slug'];

            if ($fila['slug'] === self::SLUG) {
                $entrada = $fila;
            }
        }

        $this->assertNotNull($entrada, 'El padrón de descripciones tiene que traer '.self::SLUG.'.');
        $this->assertNotEmpty($entrada['description']);
        $this->assertSame('Compras y proveedores', $entrada['modulo']);
        $this->assertFalse((bool) $entrada['en_desuso'], 'La extensión está vigente.');
        $this->assertCount(109, $padron, 'El padrón suma '.self::SLUG.' a las 108 anteriores.');
        $this->assertCount(109, array_unique($slugs), 'Hay slugs repetidos en el padrón.');
    }

    /**
     * Un sistema nuevo no la trae: no está entre las extensiones base de UserSetupHelper ni de DemoSetupHelper (se prende
     * por comercio desde el configurador).
     *
     * @test
     */
    public function un_sistema_nuevo_no_la_trae()
    {
        foreach (['\\App\\Http\\Controllers\\Helpers\\UserSetupHelper', '\\App\\Http\\Controllers\\Helpers\\DemoSetupHelper'] as $clase) {

            $metodo = new \ReflectionMethod($clase, 'base_extencions');
            $metodo->setAccessible(true);

            $this->assertNotContains(self::SLUG, $metodo->invoke(null), $clase.'::base_extencions() no puede otorgar la extensión.');
        }
    }
}
