<?php

namespace Tests\Feature\Autopartes;

use App\Models\ExtencionEmpresa;
use Database\Seeders\ExtencionAutopartesSeeder;
use Database\Seeders\ExtencionCompatibilidadVehiculosSeeder;
use Database\Seeders\ExtencionEmpresaDescriptionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * CA1 — Extensión «Autopartes»: renombre idempotente, desambiguación de la extensión vieja `autopartes`
 * y comportamiento sin la extensión (12 endpoints nuevos en 403, búsqueda por referencia apagada,
 * el guardado ignora la versión).
 *
 * Antes de implementar fallan por clase inexistente (ExtencionAutopartesSeeder), rutas inexistentes
 * (404 en lugar de 403) y tablas/columnas inexistentes (article_reference_codes, vehicle_versions).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
class AutopartesExtensionTest extends AutopartesTestCase
{
    /**
     * CA1 — el seeder standalone renombra la extensión a «Autopartes», no duplica filas, desambigua
     * la extensión vieja y no asigna nada a ningún comercio; el padrón sigue en 108.
     *
     * @return void
     */
    public function test_seeder_renombra_a_autopartes_y_es_idempotente(): void
    {
        // Estado previo de una instalación existente: nombre viejo y la otra extensión con el nombre plano.
        $this->put_extension_row(self::EXTENSION, 'Compatibilidad de vehículos');
        $this->put_extension_row('autopartes', 'autopartes');
        $assigned_before = DB::table('extencion_empresa_user')->count();

        $this->app->make(ExtencionAutopartesSeeder::class)->run();
        $this->app->make(ExtencionAutopartesSeeder::class)->run();

        $rows = ExtencionEmpresa::where('slug', self::EXTENSION)->get();
        $this->assertCount(1, $rows, 'Dos corridas seguidas no pueden duplicar la extensión.');
        $this->assertSame('Autopartes', $rows[0]->name);
        $this->assertSame('Autopartes', ExtencionAutopartesSeeder::NAME);

        $description = Str::lower(Str::ascii((string) $rows[0]->description));
        $this->assertStringContainsString('version', $description);
        $this->assertStringContainsString('equivalencia', $description);
        $this->assertStringContainsString('comprador', $description);
        $this->assertSame(ExtencionAutopartesSeeder::DESCRIPTION, $rows[0]->description);

        $old = ExtencionEmpresa::where('slug', 'autopartes')->get();
        $this->assertCount(1, $old);
        $this->assertSame('Autopartes: campos técnicos', $old[0]->name, 'La extensión vieja se desambigua sólo en su name.');

        $this->assertSame($assigned_before, DB::table('extencion_empresa_user')->count(), 'El seeder no asigna la extensión a nadie.');

        // El seeder viejo toma nombre y descripción del nuevo: una versión anterior que lo liste deja el nombre nuevo.
        $this->assertSame(ExtencionAutopartesSeeder::NAME, ExtencionCompatibilidadVehiculosSeeder::NAME);
        $this->assertSame(ExtencionAutopartesSeeder::DESCRIPTION, ExtencionCompatibilidadVehiculosSeeder::DESCRIPTION);
    }

    /**
     * CA1 — el padrón sigue en 109 extensiones (108 + nota_credito_proveedor_a_compra, misión soporte-t250-m82), con la descripción nueva y sin el nombre de grupo viejo,
     * y el seeder general (instalaciones nuevas) usa el nombre desambiguado.
     *
     * @return void
     */
    public function test_el_padron_y_el_seeder_general_usan_los_nombres_nuevos(): void
    {
        $padron = ExtencionEmpresaDescriptionSeeder::padron();
        $this->assertCount(109, $padron);

        $by_slug = [];
        foreach ($padron as $row) {
            $by_slug[$row['slug']] = $row;
        }
        $this->assertSame(ExtencionAutopartesSeeder::DESCRIPTION, $by_slug[self::EXTENSION]['description']);

        $old_description = Str::lower(Str::ascii($by_slug['autopartes']['description']));
        $this->assertStringContainsString("campos tecnicos de autopartes", $old_description);
        $this->assertStringNotContainsString("grupo de campos 'autopartes'", $old_description);

        // ExtencionSeeder crea las filas con ExtencionEmpresa::create al instalar: se lee el listado del archivo.
        $general = file_get_contents(base_path('database/seeders/ExtencionSeeder.php'));
        $this->assertSame(1, preg_match(
            "/'name'\s*=>\s*'Autopartes: campos técnicos',\s*'slug'\s*=>\s*'autopartes'/u",
            $general
        ), 'ExtencionSeeder tiene que listar la extensión autopartes como «Autopartes: campos técnicos».');
    }

    /**
     * CA1 — sin la extensión los 12 endpoints nuevos responden 403 (la ruta existe y el middleware corta).
     *
     * @return void
     */
    public function test_sin_extension_los_endpoints_nuevos_dan_403(): void
    {
        $this->disable_extension();
        $article = $this->make_article('Amortiguador de prueba');
        $id = $article->id;

        $calls = [
            ['getJson', "/api/article/{$id}/equivalences", []],
            ['postJson', "/api/article/{$id}/reference-codes", ['code' => '5U0 413 031']],
            ['deleteJson', "/api/article/{$id}/reference-codes/1", []],
            ['postJson', "/api/article/{$id}/equivalents", ['article_id' => $id + 1]],
            ['deleteJson', "/api/article/{$id}/equivalents/1", []],
            ['postJson', '/api/article-reference-code-imports', []],
            ['getJson', '/api/vehicle-catalog', []],
            ['getJson', '/api/vehicle-catalog/suggestions?brand=a&model=b', []],
            ['putJson', '/api/vehicle-catalog/brand/1', ['name' => 'Otro nombre']],
            ['postJson', '/api/vehicle-catalog/brand/1/merge', ['target_id' => 2]],
            ['deleteJson', '/api/vehicle-catalog/brand/1', []],
            ['getJson', '/api/buyer-vehicles/report', []],
        ];

        foreach ($calls as $call) {
            list($verb, $url, $body) = $call;
            $response = $this->{$verb}($url, $body);
            $this->assertSame(403, $response->getStatusCode(), "{$verb} {$url} tiene que dar 403 sin la extensión (dio {$response->getStatusCode()}).");
        }
        $this->assertCount(12, $calls);
    }

    /**
     * CA1 — sin la extensión la búsqueda por número de pieza no encuentra por referencia y el guardado
     * de la ficha ignora tanto las compatibilidades como la versión.
     *
     * @return void
     */
    public function test_sin_extension_no_busca_por_referencia_ni_guarda_version(): void
    {
        $this->disable_extension();
        $first = $this->make_article('Amortiguador Monroe');
        $second = $this->make_article('Amortiguador Corven');
        $this->add_code($first->id, '5U0 413 031');
        $this->add_code($second->id, '5U0413031');

        $found = $this->postJson('/api/global-search/article', [
            'query_value' => '5U0413031',
            'props' => [['key' => 'provider_code', 'keyword_mode' => 'todas']],
            'relation_props' => [], 'extra_filters' => [], 'filters' => [], 'conector' => 'or',
        ])->assertOk();
        $this->assertSame([], array_column($found->json('models.data'), 'id'));

        $payload = [
            'name' => 'Repuesto con versión sin extensión',
            'cost' => 100, 'iva_id' => 2, 'aplicar_iva' => 1,
            'apply_provider_percentage_gain' => 0, 'cost_in_dollars' => 0, 'provider_cost_in_dollars' => 0,
            'online' => 0, 'in_offer' => 0, 'precio_pausado' => 0, 'default_in_vender' => 0,
            'personalizar_price_en_vender' => 0, 'omitir_en_lista_pdf' => 0, 'mercado_libre' => 0,
            'disponible_tienda_nube' => 0, 'requires_shipping' => 0, 'free_shipping' => 0, 'es_insumo' => 0,
            'featured' => 0, 'price_types' => [], 'price_type_monedas' => [], 'tags' => [],
            'addresses' => [], 'childrens' => [],
            'vehicle_compatibilities' => [[
                'brand' => 'Volkswagen', 'model' => 'Gol', 'version' => '1.6 8V',
                'year_from' => 2008, 'year_to' => 2012, 'observation' => null,
            ]],
        ];
        $created = $this->postJson('/api/article', $payload)->assertCreated()->json('model.id');

        $this->assertSame(0, DB::table('article_vehicle_compatibilities')->where('article_id', $created)->count());
        $this->assertSame(0, DB::table('vehicle_versions')->where('user_id', $this->owner_id())->count());
    }

    /**
     * Crea o actualiza la fila de una extensión con el nombre indicado (estado previo a correr el seeder).
     *
     * @param string $slug
     * @param string $name
     * @return void
     */
    private function put_extension_row(string $slug, string $name): void
    {
        $extension = ExtencionEmpresa::where('slug', $slug)->first() ?? new ExtencionEmpresa();
        $extension->slug = $slug;
        $extension->name = $name;
        $extension->save();
    }
}
