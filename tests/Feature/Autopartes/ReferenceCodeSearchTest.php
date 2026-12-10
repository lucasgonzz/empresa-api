<?php

namespace Tests\Feature\Autopartes;

use App\Models\ArticleVariant;
use Illuminate\Testing\TestResponse;

/**
 * CA7 — buscar por número de pieza: el Listado, el modal de Vender, el buscador directo de Vender y el modal
 * legado encuentran todos los artículos que comparten el código de referencia (normalizado), también con la
 * extensión de variantes, y nada de eso funciona sin la extensión de autopartes.
 *
 * Antes de implementar fallan por tabla inexistente (article_reference_codes) o porque la búsqueda no mira
 * los códigos de referencia.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
class ReferenceCodeSearchTest extends AutopartesTestCase
{
    /** @var array Artículos del escenario: a, b (comparten el código), d (sin relación). */
    private $articles = [];

    /**
     * Arma A («5U0 413 031» y otro código que también contiene la búsqueda), B («5U0413031») y D sin relación.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->enable_extension();
        $a = $this->make_article('Amortiguador Monroe');
        $b = $this->make_article('Amortiguador Corven');
        $d = $this->make_article('Amortiguador sin relación', ['provider_code' => 'OTRO-77']);
        $this->add_code($a->id, '5U0 413 031');
        $this->add_code($a->id, '5U0 413 031 B');
        $this->add_code($b->id, '5U0413031');
        $this->add_code($d->id, '5U0 999 999');
        $this->articles = ['a' => $a, 'b' => $b, 'd' => $d];
    }

    /**
     * Combinaciones de superficie y formato de búsqueda (con y sin separadores y mayúsculas).
     *
     * @return array
     */
    public function search_cases(): array
    {
        $cases = [];
        foreach (['listado', 'modal-vender', 'vender', 'modal-legado'] as $surface) {
            foreach (['5U0413031', '5u0-413-031'] as $query) {
                $cases[$surface . ' / ' . $query] = [$surface, $query];
            }
        }

        return $cases;
    }

    /**
     * Ejecuta la búsqueda real de cada superficie y devuelve los ids de artículo (ordenados y sin repetir).
     *
     * @param string $surface listado | modal-vender | vender | modal-legado
     * @param string $query
     * @return array
     */
    private function search_ids(string $surface, string $query): array
    {
        $response = $this->search($surface, $query);
        $rows = $surface === 'vender' ? $response->json('data') : $response->json('models.data');
        $this->assertCount(count(array_unique(array_column($rows, 'id'))), $rows, 'Ningún artículo puede repetirse en la página.');

        return $this->sorted_ids(array_column($rows, 'id'));
    }

    /**
     * Llama al endpoint real de la superficie.
     *
     * @param string $surface
     * @param string $query
     * @return TestResponse
     */
    private function search(string $surface, string $query): TestResponse
    {
        if ($surface === 'vender') {
            return $this->postJson('/api/vender/buscar-articulo-por-nombre/0', ['query_value' => $query])->assertOk();
        }
        if ($surface === 'modal-legado') {
            return $this->postJson('/api/search-from-modal/article', [
                'query_value' => $query, 'props_to_filter' => ['provider_code'],
            ])->assertOk();
        }
        $payload = [
            'query_value' => $query,
            'props' => [['key' => 'provider_code', 'keyword_mode' => 'todas']],
            'relation_props' => [], 'extra_filters' => [], 'filters' => [], 'conector' => 'or',
        ];
        if ($surface === 'modal-vender') {
            $payload['contexto'] = 'vender';
        }

        return $this->postJson('/api/global-search/article', $payload)->assertOk();
    }

    /**
     * CA7 — buscar «5U0413031» o «5u0-413-031» devuelve exactamente {A, B} en el Listado, en el modal de Vender,
     * en el buscador directo de Vender y en el modal legado. D (otro código) no aparece.
     *
     * @dataProvider search_cases
     * @param string $surface
     * @param string $query
     * @return void
     */
    public function test_listado_y_vender_encuentran_por_codigo_de_referencia(string $surface, string $query): void
    {
        $expected = $this->sorted_ids([$this->articles['a']->id, $this->articles['b']->id]);

        $this->assertSame($expected, $this->search_ids($surface, $query));
    }

    /**
     * CA7 — con la extensión de variantes prendida los artículos que entraron sólo por una referencia no se
     * descartan: cada uno aparece con su variante visible (Vender y modal) o como artículo (Listado).
     *
     * @return void
     */
    public function test_con_variantes_no_se_descartan(): void
    {
        $this->enable_extension('article_variants');
        $variant_a = ArticleVariant::create([
            'article_id' => $this->articles['a']->id, 'variant_description' => 'Delantero', 'oculta' => false, 'stock' => 2,
        ]);
        $variant_b = ArticleVariant::create([
            'article_id' => $this->articles['b']->id, 'variant_description' => 'Trasero', 'oculta' => false, 'stock' => 2,
        ]);
        $expected_variants = $this->sorted_ids([$variant_a->id, $variant_b->id]);

        foreach (['5U0413031', '5u0-413-031'] as $query) {
            $modal = $this->search('modal-vender', $query);
            $this->assertSame($expected_variants, $this->sorted_ids(array_column($modal->json('models.data'), 'variant_id')));

            $direct = $this->search('vender', $query);
            $this->assertSame($expected_variants, $this->sorted_ids(array_column($direct->json('data'), 'variant_id')));
        }

        $this->assertSame(
            $this->sorted_ids([$this->articles['a']->id, $this->articles['b']->id]),
            $this->search_ids('listado', '5U0413031')
        );
    }

    /**
     * CA7 — sin la extensión de autopartes la búsqueda no mira los códigos de referencia: sólo se encuentra lo que
     * coincide por otro campo (acá, un artículo que tiene ese mismo número como código de proveedor). Al
     * encenderla aparecen A y B además de él.
     *
     * @return void
     */
    public function test_sin_extension_no_encuentra(): void
    {
        $by_provider_code = $this->make_article('Artículo con el número como código de proveedor', ['provider_code' => '5U0413031']);
        $this->disable_extension();

        foreach (['listado', 'modal-vender', 'vender', 'modal-legado'] as $surface) {
            $this->assertSame([$by_provider_code->id], $this->search_ids($surface, '5U0413031'), "Sin extensión ({$surface}) sólo cuenta el código de proveedor.");
        }

        $this->enable_extension();
        $with_extension = $this->sorted_ids([$this->articles['a']->id, $this->articles['b']->id, $by_provider_code->id]);
        $this->assertSame($with_extension, $this->search_ids('listado', '5U0413031'));
    }

    /**
     * Un código de referencia de otro comercio o de un artículo borrado no hace aparecer nada.
     *
     * @return void
     */
    public function test_la_busqueda_respeta_comercio_y_borrados(): void
    {
        $other_owner = $this->make_other_owner();
        $foreign = $this->make_article('Artículo de otro comercio', ['user_id' => $other_owner->id]);
        $this->add_code($foreign->id, '5U0413031', 'manual', $other_owner->id);
        $deleted = $this->make_article('Artículo borrado');
        $this->add_code($deleted->id, '5U0413031');
        $deleted->delete();

        $expected = $this->sorted_ids([$this->articles['a']->id, $this->articles['b']->id]);
        $this->assertSame($expected, $this->search_ids('listado', '5U0413031'));
        $this->assertSame($expected, $this->search_ids('vender', '5U0413031'));
    }
}
