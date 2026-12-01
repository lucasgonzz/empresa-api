<?php

namespace Tests\Feature\Busqueda;

use App\Models\Address;
use App\Models\Article;
use App\Models\ArticleVariant;
use App\Models\Category;
use App\Models\Client;
use App\Models\ExtencionEmpresa;
use App\Models\Iva;
use App\Models\Provider;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

/** Compara las respuestas reales del catálogo, Vender y preferencias con datos aislados. */
class ProviderCodeAndFixedFilterShortcutsTest extends BusquedaTestCase
{
    private const GLOBAL_SEARCH = '/api/global-search/article';
    private const LEGACY_MODAL = '/api/search-from-modal/article';
    private const VENDER_SEARCH = '/api/vender/buscar-articulo-por-nombre/0';
    private const PREFERENCES = '/api/table-column-preference/article/global_search_filters';

    /** @var User Comercio ficticio autenticado en cada prueba. */
    private $owner;

    /** Crea un catálogo vacío propio para que los resultados sean exactos. */
    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
        $this->owner = $this->make_user('Dueño búsqueda');
        $this->actingAs($this->owner, 'web');
    }

    /** Crea un usuario ficticio y, si corresponde, lo vincula con su dueño. */
    private function make_user(string $name, ?User $owner = null): User
    {
        return User::forceCreate([
            'name' => $name,
            'email' => uniqid('busqueda-', true).'@test.local',
            'password' => 'fixture local',
            'owner_id' => $owner ? $owner->id : null,
        ]);
    }

    /** Persiste un artículo activo con el conjunto mínimo de datos del catálogo. */
    private function make_article(string $name, array $values = []): Article
    {
        return Article::forceCreate($values + [
            'name' => $name,
            'user_id' => $this->owner->id,
            'status' => 'active',
            'final_price' => 100,
        ]);
    }

    /** Persiste un proveedor del catálogo de pruebas o de un segundo comercio. */
    private function make_provider(string $name, ?User $owner = null): Provider
    {
        return Provider::create([
            'name' => $name,
            'user_id' => ($owner ?? $this->owner)->id,
        ]);
    }

    /** Persiste una categoría de la cuenta de pruebas. */
    private function make_category(string $name): Category
    {
        return Category::create(['name' => $name, 'user_id' => $this->owner->id]);
    }

    /** Habilita una extensión existente sin depender de la configuración del fixture global. */
    private function enable_extension(string $slug): void
    {
        $extension = ExtencionEmpresa::where('slug', $slug)->first()
            ?? ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
        $this->owner->extencions()->syncWithoutDetaching([$extension->id]);
        $this->owner->load('extencions');
    }

    /** Ejecuta el contrato real de cada superficie con el criterio correspondiente. */
    private function search(string $surface, string $query, array $overrides = [], int $page = 1): TestResponse
    {
        if ($surface === 'modal-legado') {
            return $this->postJson(self::LEGACY_MODAL.'?page='.$page, $overrides + [
                'query_value' => $query,
                'props_to_filter' => ['provider_code'],
            ])->assertOk();
        }

        if ($surface === 'vender') {
            return $this->postJson(self::VENDER_SEARCH.'?page='.$page, $overrides + [
                'query_value' => $query,
            ])->assertOk();
        }

        $payload = $overrides + [
            'query_value' => $query,
            'props' => [['key' => 'provider_code', 'keyword_mode' => 'todas']],
        ];

        if ($surface === 'modal-vender' || $surface === 'compras') {
            $payload['contexto'] = $surface === 'modal-vender' ? 'vender' : 'provider_order';
        }

        return $this->postJson(self::GLOBAL_SEARCH.'?page='.$page, $this->payload_global_search($payload))->assertOk();
    }

    /** Lee los IDs de la página con la forma de respuesta de cada endpoint. */
    private function ids(TestResponse $response, string $surface = 'listado'): array
    {
        return array_column($response->json($surface === 'vender' ? 'data' : 'models.data'), 'id');
    }

    /** Matriz de superficies y formatos para que cada regresión quede identificada. */
    public function provider_code_formats(): array
    {
        $cases = [];
        foreach (['listado', 'modal-vender', 'vender', 'compras', 'modal-legado'] as $surface) {
            foreach (['B_TH7490', 'B_TH-7490', 'b_th 7490'] as $query) {
                $cases[$surface.' / '.$query] = [$surface, $query];
            }
        }

        return $cases;
    }

    /**
     * Encuentra el mismo código con espacios, guiones y combinación de mayúsculas.
     *
     * @dataProvider provider_code_formats
     */
    public function test_provider_code_formats_match_through_search_endpoints(string $surface, string $query): void
    {
        $provider = $this->make_provider('Proveedor principal');
        $article = $this->make_article('Filtro de aceite', [
            'provider_code' => 'B_TH 7490',
            'provider_id' => $provider->id,
        ]);
        $overrides = $surface === 'compras' ? ['provider_id' => $provider->id] : [];

        $this->assertSame([$article->id], $this->ids($this->search($surface, $query, $overrides), $surface));
    }

    /** Busca en ambos sentidos y comprueba que sólo se ignoran los dos separadores acordados. */
    public function test_provider_code_normalization_respects_literals_and_empty_values(): void
    {
        $compact = $this->make_article('Código compacto', ['provider_code' => 'B_TH7490']);
        $dashed = $this->make_article('Código con guion', ['provider_code' => 'SERIE-ABC-1-FINAL']);
        $plain = $this->make_article('Código sin guion', ['provider_code' => 'ABC1']);
        $literal = $this->make_article('Código con signos', ['provider_code' => 'B_%É 49']);
        $this->make_article('Otro carácter separador', ['provider_code' => 'B_XÉ 49']);
        $this->make_article('Otro guion bajo', ['provider_code' => 'BY%É 49']);
        $this->make_article('Acento distinto', ['provider_code' => 'B_%E 49']);
        $this->make_article('Sin código', ['provider_code' => null]);

        $this->assertSame([$compact->id], $this->ids($this->search('listado', 'B_TH 7490')));
        $this->assertSame([$compact->id], $this->ids($this->search('listado', 'B_TH-7490')));
        $this->assertEqualsCanonicalizing([$dashed->id, $plain->id], $this->ids($this->search('listado', 'ABC1')));
        $this->assertEqualsCanonicalizing([$dashed->id, $plain->id], $this->ids($this->search('listado', 'ABC-1')));
        $this->assertSame([$literal->id], $this->ids($this->search('listado', 'b_%é49')));
        // El LIKE anterior sigue encontrando un guion literal. El criterio normalizado vacío no suma otros artículos.
        $this->assertSame([$dashed->id], $this->ids($this->search('listado', ' - - ')));
    }

    /** El pivot comparte el alcance de dueño, proveedor, stock, categoría y borrado. */
    public function test_pivot_scope_filters_and_variant_pagination_are_preserved(): void
    {
        $provider = $this->make_provider('Proveedor correcto');
        $other_provider = $this->make_provider('Proveedor alternativo');
        $deleted_provider = $this->make_provider('Proveedor eliminado');
        $foreign_owner = $this->make_user('Comercio ajeno');
        $foreign_provider = $this->make_provider('Proveedor de otra cuenta', $foreign_owner);
        $category = $this->make_category('Categoría elegida');
        $other_category = $this->make_category('Otra categoría');

        $match = $this->make_article('A coincidencia', ['category_id' => $category->id, 'stock' => 2]);
        $match->providers()->attach($provider->id, ['provider_code' => 'PIV OT-81']);
        $match->providers()->attach($other_provider->id, ['provider_code' => 'PIV-OT81']);

        $no_stock = $this->make_article('B sin stock', ['category_id' => $category->id, 'stock' => 0]);
        $no_stock->providers()->attach($provider->id, ['provider_code' => 'PIV OT-81']);

        $wrong_category = $this->make_article('C otra categoría', ['category_id' => $other_category->id, 'stock' => 10]);
        $wrong_category->providers()->attach($other_provider->id, ['provider_code' => 'PIV OT-81']);

        $deleted = $this->make_article('D borrado');
        $deleted->providers()->attach($provider->id, ['provider_code' => 'PIV OT-81']);
        $deleted->delete();

        $inactive = $this->make_article('E inactivo', ['status' => 'inactive']);
        $inactive->providers()->attach($provider->id, ['provider_code' => 'PIV OT-81']);

        $deleted_provider_match = $this->make_article('F proveedor borrado');
        $deleted_provider_match->providers()->attach($deleted_provider->id, ['provider_code' => 'PIV OT-81']);
        $deleted_provider->delete();

        $foreign = $this->make_article('G artículo ajeno', ['user_id' => $foreign_owner->id]);
        $foreign->providers()->attach($foreign_provider->id, ['provider_code' => 'PIV OT-81']);
        $foreign_pivot = $this->make_article('H relación ajena');
        $foreign_pivot->providers()->attach($foreign_provider->id, ['provider_code' => 'PIV OT-81']);

        $purchase = $this->search('compras', 'PIVOT81', [
            'provider_id' => $provider->id,
            'order_by' => 'id',
            'order_direction' => 'ASC',
            'per_page' => 1,
        ]);
        $purchase->assertJsonPath('models.total', 2);
        $this->assertSame([$match->id], $this->ids($purchase));
        $purchase_next = $this->search('compras', 'PIVOT81', [
            'provider_id' => $provider->id,
            'order_by' => 'id',
            'order_direction' => 'ASC',
            'per_page' => 1,
        ], 2);
        $this->assertSame([$no_stock->id], $this->ids($purchase_next));
        $this->assertSame([$match->id], $this->ids($this->search('vender', 'PIVOT81', [
            'category_id' => $category->id,
            'stock_option' => 'con_stock',
        ]), 'vender'));
        $this->assertEqualsCanonicalizing(
            [$match->id, $no_stock->id, $wrong_category->id],
            $this->ids($this->search('listado', 'PIVOT81', ['extra_filters' => [
                ['key' => 'status', 'operator' => '=', 'value' => 'active'],
            ]]))
        );

        $this->enable_extension('article_variants');
        $visible = ArticleVariant::create([
            'article_id' => $match->id, 'variant_description' => 'Visible', 'oculta' => false, 'stock' => 2,
        ]);
        $other_visible = ArticleVariant::create([
            'article_id' => $match->id, 'variant_description' => 'Otra visible', 'oculta' => false, 'stock' => 2,
        ]);
        ArticleVariant::create([
            'article_id' => $match->id, 'variant_description' => 'Oculta', 'oculta' => true, 'stock' => 2,
        ]);

        $modal_filters = [
            'per_page' => 1,
            'extra_filters' => [
                ['key' => 'category_id', 'operator' => '=', 'value' => $category->id],
                ['key' => 'stock', 'operator' => '>', 'value' => 0],
            ],
        ];
        $modal = $this->search('modal-vender', 'PIVOT81', $modal_filters)
            ->assertJsonPath('models.total', 2)->assertJsonCount(1, 'models.data');
        $next_modal = $this->search('modal-vender', 'PIVOT81', $modal_filters, 2)
            ->assertJsonPath('models.total', 2)->assertJsonCount(1, 'models.data');
        $this->assertEqualsCanonicalizing(
            [$visible->id, $other_visible->id],
            [$modal->json('models.data.0.variant_id'), $next_modal->json('models.data.0.variant_id')]
        );
        $direct = $this->search('vender', 'PIVOT81', ['category_id' => $category->id, 'stock_option' => 'con_stock']);
        $direct->assertJsonPath('total', 2);
        $this->assertEqualsCanonicalizing([$visible->id, $other_visible->id], array_column($direct->json('data'), 'variant_id'));
    }

    /** Comprueba el comportamiento previo de nombre, descripción, barras y modelos sin códigos de proveedor. */
    public function test_plain_names_and_unselected_code_criteria_are_unchanged(): void
    {
        $first = $this->make_article('A taladro percutor', ['bar_code' => '2012938371921']);
        $second = $this->make_article('B herramienta', ['descripcion' => 'Taladro percutor industrial']);
        $this->make_article('C taladro', ['provider_code' => 'PC-41']);
        $this->make_article('D percutor');

        $this->assertSame([$first->id, $second->id], $this->ids($this->search('listado', 'taladro percutor', [
            'props' => [
                ['key' => 'name', 'keyword_mode' => 'todas'],
                ['key' => 'descripcion', 'keyword_mode' => 'todas'],
                ['key' => 'provider_code', 'keyword_mode' => 'todas'],
            ],
            'order_by' => 'name',
            'order_direction' => 'ASC',
        ])));
        $this->assertSame([], $this->ids($this->search('listado', 'PC41', ['props' => ['name', 'descripcion']])));
        $this->assertSame([$first->id], $this->ids($this->search('modal-legado', '2012938371921', ['props_to_filter' => ['bar_code']])));
        $this->assertSame([], $this->ids($this->search('modal-legado', '20129-38371921', ['props_to_filter' => ['bar_code']])));

        $named_provider = $this->make_provider('Proveedor Herramientas');
        $this->make_provider('Proveedor Pinturas');
        $provider_response = $this->postJson('/api/global-search/provider', $this->payload_global_search([
            'query_value' => 'proveedor herramientas',
            'props' => [['key' => 'name', 'keyword_mode' => 'todas']],
        ]))->assertOk();
        $this->assertSame([$named_provider->id], $this->ids($provider_response));
    }

    /** Filtra por subcadenas en las relaciones, junto con el texto y el filtro fijo existente. */
    public function test_shortcut_filters_combine_relation_names_with_text_and_existing_filters(): void
    {
        $fertotal = $this->make_provider('Distribuidora Fertotal Sur');
        $other_provider = $this->make_provider('Otra distribuidora');
        $tools = $this->make_category('Herramientas eléctricas');
        $other_category = $this->make_category('Accesorios');
        $common = ['provider_id' => $fertotal->id, 'category_id' => $tools->id, 'stock' => 12];

        $match = $this->make_article('Taladro percutor', $common);
        $without_text = $this->make_article('Pinza chica', $common);
        $this->make_article('Taladro proveedor alternativo', ['provider_id' => $other_provider->id] + $common);
        $this->make_article('Taladro otra categoría', ['category_id' => $other_category->id] + $common);
        $low_stock = $this->make_article('Taladro stock insuficiente', ['stock' => 2] + $common);
        $other_stock = $this->make_article('Taladro stock distinto', ['stock' => 13] + $common);

        $relation_filters = [
            ['key' => 'provider_id', 'operator' => 'relation_contains', 'value' => 'fertotal'],
            ['key' => 'category_id', 'operator' => 'relation_contains', 'value' => 'herra'],
        ];
        $filters = array_merge($relation_filters, [
            ['key' => 'stock', 'operator' => 'contains', 'value' => '2'],
            ['key' => 'stock', 'operator' => '>', 'value' => 10],
        ]);

        foreach (['listado', 'modal-vender'] as $surface) {
            $this->assertEqualsCanonicalizing(
                [$match->id, $low_stock->id, $other_stock->id],
                $this->ids($this->search($surface, 'taladro', ['props' => ['name'], 'extra_filters' => $relation_filters])),
                $surface.' debe buscar taladro y cruzar Fertotal y Herramientas'
            );
            $this->assertSame([$match->id], $this->ids($this->search($surface, 'taladro', [
                'props' => ['name'],
                'extra_filters' => $filters,
            ])), $surface.' debe cruzar texto, dos relaciones, subcadena escalar y comparación de stock');
            $this->assertEqualsCanonicalizing([$match->id, $without_text->id], $this->ids($this->search($surface, '', [
                'props' => ['name'],
                'extra_filters' => $filters,
            ])));
        }
    }

    /** Un atajo de IVA toma el porcentaje visible, incluso en rutas directas de Vender y Receta. */
    public function test_shortcuts_match_visible_iva_label_in_catalog_and_direct_search(): void
    {
        // El catálogo queda aislado aunque las etiquetas de IVA sean globales.
        $target_iva = Iva::create(['percentage' => '29.11']);
        $other_iva = Iva::create(['percentage' => '51.17']);
        $target = $this->make_article('Taladro atajo directo', ['iva_id' => $target_iva->id]);
        $this->make_article('Taladro IVA distinto', ['iva_id' => $other_iva->id]);
        $filters = [['key' => 'iva_id', 'operator' => 'relation_contains', 'value' => '29.']];

        $listed = $this->search('listado', '', ['props' => ['name'], 'extra_filters' => $filters]);
        $this->assertSame([$target->id], $this->ids($listed));

        foreach ([self::VENDER_SEARCH, '/api/vender/buscar-articulo-por-nombre/1'] as $route) {
            $response = $this->postJson($route, ['query_value' => '', 'extra_filters' => $filters])->assertOk();
            $this->assertSame([$target->id], $this->ids($response, 'vender'));
        }
    }

    /** El atajo de sucursal busca por la etiqueta que muestra Vender al elegir un cliente. */
    public function test_branch_shortcut_filters_clients_by_visible_street_label(): void
    {
        // Las dos sucursales y sus clientes pertenecen al mismo comercio.
        $center = Address::create(['street' => 'Belgrano Centro', 'user_id' => $this->owner->id]);
        $north = Address::create(['street' => 'Belgrano Norte', 'user_id' => $this->owner->id]);
        $client = Client::create([
            'name' => 'Cliente del centro',
            'address_id' => $center->id,
            'user_id' => $this->owner->id,
        ]);
        Client::create([
            'name' => 'Cliente del norte',
            'address_id' => $north->id,
            'user_id' => $this->owner->id,
        ]);

        $response = $this->postJson('/api/global-search/client', $this->payload_global_search([
            'query_value' => 'cliente',
            'props' => ['name'],
            'extra_filters' => [['key' => 'address_id', 'operator' => 'relation_contains', 'value' => 'CENTRO']],
        ]))->assertOk()->assertJsonPath('models.total', 1);

        $this->assertSame([$client->id], $this->ids($response));
    }

    /** Devuelve la configuración regular de un filtro fijo con un atajo opcional. */
    private function fixed_filter(string $key, int $order, ?string $shortcut = null): array
    {
        return [
            'key' => $key,
            'visible' => true,
            'order' => $order,
            'filter_kind' => 'relation',
            'shortcut' => $shortcut,
        ];
    }

    /** Verifica el mismo símbolo en preferencias independientes e invalidación de duplicados. */
    public function test_shortcuts_persist_and_are_unique_per_model_and_user(): void
    {
        $provider = $this->fixed_filter('provider_id', 0, '*');
        $category = $this->fixed_filter('category_id', 1, '!');
        $initial = ['columns' => [$provider, $category]];

        $this->putJson(self::PREFERENCES, $initial)->assertOk();
        $this->getJson(self::PREFERENCES)->assertOk()
            ->assertJsonPath('model.columns.0.shortcut', '*')
            ->assertJsonPath('model.columns.1.shortcut', '!');

        $repeated = ['columns' => [$provider, $this->fixed_filter('category_id', 1, '*')]];
        $this->putJson(self::PREFERENCES, $repeated)->assertUnprocessable();
        foreach (['A', '2', '*!', "a\u{0301}"] as $invalid) {
            $this->putJson(self::PREFERENCES, ['columns' => [$this->fixed_filter('provider_id', 0, $invalid)]])
                ->assertUnprocessable();
        }
        $this->getJson(self::PREFERENCES)->assertOk()
            ->assertJsonPath('model.columns.0.shortcut', '*')
            ->assertJsonPath('model.columns.1.shortcut', '!');

        $other_model = '/api/table-column-preference/client/global_search_filters';
        $this->putJson($other_model, ['columns' => [$this->fixed_filter('location_id', 0, '*')]])->assertOk();
        $this->getJson($other_model)->assertOk()->assertJsonPath('model.columns.0.shortcut', '*');

        $employee = $this->make_user('Empleado búsqueda', $this->owner);
        $this->app['auth']->forgetGuards();
        $this->actingAs($employee, 'web');
        $this->getJson(self::PREFERENCES)->assertOk()->assertJsonPath('model.columns.0.shortcut', '*');
        $this->putJson(self::PREFERENCES, ['columns' => [$this->fixed_filter('category_id', 0, '*')]])->assertOk();
        $this->getJson(self::PREFERENCES)->assertOk()
            ->assertJsonPath('model.columns.0.key', 'category_id')
            ->assertJsonPath('model.columns.0.shortcut', '*');

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->owner, 'web');
        $this->getJson(self::PREFERENCES)->assertOk()
            ->assertJsonPath('model.columns.0.key', 'provider_id')
            ->assertJsonPath('model.columns.1.shortcut', '!');
        $this->putJson(self::PREFERENCES, ['columns' => [$this->fixed_filter('provider_id', 0), $category]])->assertOk();
        $cleared = $this->getJson(self::PREFERENCES)->assertOk();
        $this->assertNull($cleared->json('model.columns.0.shortcut'));
        $cleared->assertJsonPath('model.columns.1.shortcut', '!');
    }
}
