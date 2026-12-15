<?php

namespace Tests\Feature\Autopartes;

use App\Models\ArticleVariant;
use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Misión servian-equivalentes-en-vender — al buscar en Vender (modal, contexto «vender») con la extensión
 * Autopartes y el opt-in `con_equivalentes`, debajo de cada resultado directo aparecen sus equivalentes
 * (artículos del mismo comercio que comparten un código de referencia), marcados con `equivalente_de` y
 * `codigos_compartidos`, con su propio id, nombre, precio y stock.
 *
 * Tests de aceptación escritos ANTES de la implementación: tienen que fallar porque la API todavía no
 * devuelve filas de equivalentes, nunca por un fixture roto. Corren contra la base de testing real y el
 * endpoint real `global-search/article`.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
class EquivalentesEnVenderTest extends AutopartesTestCase
{
    /** Código de referencia que comparten A y B en el escenario base. */
    const SHARED_CODE = '5U0 413 031';

    /** @var \App\Models\Article «Amortiguador Monroe» (código de proveedor Fiat). */
    private $a;

    /** @var \App\Models\Article «Amortiguador Corven» (equivalente de A). */
    private $b;

    /** @var \App\Models\Article «Filtro de aceite» sin códigos. */
    private $c;

    /**
     * Escenario base: A y B comparten «5U0 413 031»; C no tiene códigos. A trae el código de proveedor
     * «FIAT-9001» y stock 5; B stock 3 y precio propio, para comprobar que el equivalente trae lo suyo.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->enable_extension();
        $this->a = $this->make_article('Amortiguador Monroe', ['provider_code' => 'FIAT-9001', 'stock' => 5, 'final_price' => 1500]);
        $this->b = $this->make_article('Amortiguador Corven', ['stock' => 3, 'final_price' => 1200]);
        $this->c = $this->make_article('Filtro de aceite', ['stock' => 9]);
        $this->add_code($this->a->id, self::SHARED_CODE);
        $this->add_code($this->b->id, '5U0413031');
    }

    /**
     * Búsqueda del modal de Vender, igual a la que manda la SPA.
     *
     * @param string $query Criterio de texto.
     * @param array $overrides Claves que pisan el cuerpo (con_equivalentes, contexto, extra_filters, per_page…).
     * @param string $url Ruta con el número de página.
     * @return TestResponse
     */
    private function search(string $query, array $overrides = [], string $url = '/api/global-search/article'): TestResponse
    {
        $payload = array_replace([
            'query_value' => $query,
            'props' => [['key' => 'name', 'keyword_mode' => 'todas'], ['key' => 'provider_code', 'keyword_mode' => 'todas']],
            'relation_props' => [], 'extra_filters' => [], 'filters' => [], 'conector' => 'or',
            'contexto' => 'vender', 'con_equivalentes' => true,
        ], $overrides);

        return $this->postJson($url, $payload)->assertOk();
    }

    /**
     * Ids de las filas de la página, en el orden en que vienen.
     *
     * @param TestResponse $response
     * @return array
     */
    private function row_ids(TestResponse $response): array
    {
        return array_map('intval', array_column($response->json('models.data'), 'id'));
    }

    /**
     * Fila de la página con ese id de artículo.
     *
     * @param TestResponse $response
     * @param int $article_id
     * @return array|null
     */
    private function row_of(TestResponse $response, int $article_id): ?array
    {
        foreach ($response->json('models.data') as $row) {
            if ((int) $row['id'] === $article_id) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Ids de las filas que vienen marcadas como equivalentes.
     *
     * @param TestResponse $response
     * @return array
     */
    private function equivalent_ids(TestResponse $response): array
    {
        $ids = [];
        foreach ($response->json('models.data') as $row) {
            if (!empty($row['equivalente_de'])) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * Crea un equivalente de A (comparte el código) con el nombre y los valores indicados.
     *
     * @param string $name
     * @param array $values Pisa los campos del artículo.
     * @return \App\Models\Article
     */
    private function make_equivalent(string $name, array $values = [])
    {
        $article = $this->make_article($name, $values);
        $this->add_code($article->id, self::SHARED_CODE);

        return $article;
    }

    /**
     * CA1 — buscar «monroe»: A es directo y B (que no matchea) aparece justo debajo, marcado como
     * equivalente de A con el código compartido y con su propio nombre, precio y stock. `total` cuenta sólo
     * originales. C no aparece.
     *
     * @return void
     */
    public function test_el_equivalente_aparece_debajo_marcado(): void
    {
        $response = $this->search('monroe');

        $this->assertSame([$this->a->id, $this->b->id], $this->row_ids($response));
        $this->assertSame(1, $response->json('models.total'));

        $direct = $this->row_of($response, $this->a->id);
        $this->assertArrayNotHasKey('equivalente_de', $direct, 'El resultado directo no se marca.');

        $equivalent = $this->row_of($response, $this->b->id);
        $this->assertSame($this->a->id, $equivalent['equivalente_de']['article_id']);
        $this->assertSame('Amortiguador Monroe', $equivalent['equivalente_de']['name']);
        $this->assertSame([self::SHARED_CODE], $equivalent['codigos_compartidos']);
        $this->assertSame('Amortiguador Corven', $equivalent['name']);
        $this->assertEquals(1200, $equivalent['final_price']);
        $this->assertEquals(3, $equivalent['stock']);
        $this->assertFalse((bool) ($equivalent['is_variant'] ?? false));
    }

    /**
     * CA1 — buscar por el código de proveedor de un solo artículo (el «código Fiat» de A): A es el único
     * resultado directo y su equivalente B aparece debajo, aunque B no tenga ese código de proveedor.
     *
     * @return void
     */
    public function test_buscar_por_codigo_de_proveedor_trae_los_equivalentes_del_unico_resultado(): void
    {
        $response = $this->search('FIAT-9001');

        $this->assertSame([$this->a->id, $this->b->id], $this->row_ids($response));
        $this->assertSame([$this->b->id], $this->equivalent_ids($response));
        $this->assertSame(1, $response->json('models.total'));
        $this->assertSame($this->a->id, $this->row_of($response, $this->b->id)['equivalente_de']['article_id']);
    }

    /**
     * CA2 — si el equivalente ya es resultado directo en la página manda el directo: buscando por nombre
     * («amortiguador») o por número de pieza («5U0413031») A y B salen una sola vez, sin marca.
     *
     * @return void
     */
    public function test_el_resultado_directo_manda_y_no_se_duplica(): void
    {
        foreach (['amortiguador', '5U0413031'] as $query) {
            $response = $this->search($query);

            $ids = $this->row_ids($response);
            $this->assertSame($this->sorted_ids([$this->a->id, $this->b->id]), $this->sorted_ids($ids), "Criterio {$query}: cada artículo una sola vez.");
            $this->assertSame([], $this->equivalent_ids($response), "Criterio {$query}: ninguna fila marcada como equivalente.");
            $this->assertSame(2, $response->json('models.total'), "Criterio {$query}: total de originales.");
        }
    }

    /**
     * El equivalente va debajo de SU original aunque alfabéticamente le quede antes: el original manda el
     * orden y el equivalente se reinserta pegado a él (A «Zapata» con equivalente «Amortiguador»).
     *
     * @return void
     */
    public function test_un_equivalente_con_nombre_anterior_queda_debajo_de_su_original(): void
    {
        $original = $this->make_article('Zapata Monroe', ['stock' => 4]);
        $earlier = $this->make_article('Abrazadera Corven', ['stock' => 4]);
        $this->add_code($original->id, 'ZAP-1');
        $this->add_code($earlier->id, 'zap1');

        $response = $this->search('zapata');

        $this->assertSame([$original->id, $earlier->id], $this->row_ids($response));
        $this->assertSame([$earlier->id], $this->equivalent_ids($response));
    }

    /**
     * CA3 — sin el opt-in, sin la extensión Autopartes o con otro contexto (compras) la respuesta es la de
     * siempre: sólo el directo y ninguna clave de equivalentes.
     *
     * @return void
     */
    public function test_sin_opt_in_sin_extension_o_en_compras_no_cambia_nada(): void
    {
        $con_opt_in = $this->search('monroe');
        $this->assertSame([$this->a->id, $this->b->id], $this->row_ids($con_opt_in), 'Control: con opt-in y extensión sí hay equivalentes.');

        $sin_opt_in = $this->search('monroe', ['con_equivalentes' => false]);
        $this->assertSame([$this->a->id], $this->row_ids($sin_opt_in));
        $this->assertSame([], $this->equivalent_ids($sin_opt_in));

        $sin_flag = $this->postJson('/api/global-search/article', [
            'query_value' => 'monroe', 'props' => [['key' => 'name', 'keyword_mode' => 'todas']], 'contexto' => 'vender',
        ])->assertOk();
        $this->assertSame([$this->a->id], $this->row_ids($sin_flag));
        $this->assertSame($sin_opt_in->json('models.total'), $sin_flag->json('models.total'));

        $compras = $this->search('monroe', ['contexto' => 'provider_order']);
        $this->assertSame([$this->a->id], $this->row_ids($compras));

        $this->disable_extension();
        $sin_extension = $this->search('monroe');
        $this->assertSame([$this->a->id], $this->row_ids($sin_extension));
        $this->assertSame([], $this->equivalent_ids($sin_extension));
    }

    /**
     * CA4 — la paginación cuenta sólo originales: tres originales «Bujia», uno con su equivalente que no
     * matchea, `per_page = 2` → la página 1 trae 4 filas (2 originales + 2 equivalentes), total 3, 2 páginas.
     *
     * @return void
     */
    public function test_la_paginacion_cuenta_solo_originales(): void
    {
        $originals = [];
        $equivalents = [];
        foreach ([1, 2, 3] as $n) {
            $originals[$n] = $this->make_article("Bujia {$n}", ['stock' => 5]);
            $equivalents[$n] = $this->make_article("Zeta repuesto {$n}", ['stock' => 5]);
            $this->add_code($originals[$n]->id, "BUJ-{$n}");
            $this->add_code($equivalents[$n]->id, "BUJ{$n}");
        }

        $page_one = $this->search('bujia', ['per_page' => 2, 'order_by' => 'name', 'order_direction' => 'ASC'], '/api/global-search/article?page=1');

        $this->assertSame([$originals[1]->id, $equivalents[1]->id, $originals[2]->id, $equivalents[2]->id], $this->row_ids($page_one));
        $this->assertSame(3, $page_one->json('models.total'));
        $this->assertSame(2, $page_one->json('models.last_page'));

        $page_two = $this->search('bujia', ['per_page' => 2, 'order_by' => 'name', 'order_direction' => 'ASC'], '/api/global-search/article?page=2');
        $this->assertSame([$originals[3]->id, $equivalents[3]->id], $this->row_ids($page_two));
    }

    /**
     * CA5 — un equivalente insumo, inactivo, borrado, sin stock con el filtro «con stock» o de otro comercio
     * no aparece; el que cumple todo, sí.
     *
     * @return void
     */
    public function test_los_equivalentes_respetan_filtros_estado_insumo_y_comercio(): void
    {
        $supply = $this->make_equivalent('Equiv insumo', ['es_insumo' => 1, 'stock' => 4]);
        $inactive = $this->make_equivalent('Equiv inactivo', ['status' => 'inactive', 'stock' => 4]);
        $deleted = $this->make_equivalent('Equiv borrado', ['stock' => 4]);
        $deleted->delete();
        $no_stock = $this->make_equivalent('Equiv sin stock', ['stock' => 0]);
        $valid = $this->make_equivalent('Equiv valido', ['stock' => 4]);
        $other_owner = $this->make_other_owner();
        $foreign = $this->make_article('Equiv de otro comercio', ['user_id' => $other_owner->id, 'stock' => 4]);
        $this->add_code($foreign->id, self::SHARED_CODE, 'manual', $other_owner->id);

        $response = $this->search('monroe', ['extra_filters' => [['key' => 'stock', 'operator' => 'stock_option', 'value' => 'con_stock']]]);

        $equivalent_ids = $this->sorted_ids($this->equivalent_ids($response));
        $this->assertSame($this->sorted_ids([$this->b->id, $valid->id]), $equivalent_ids);
        foreach ([$supply, $inactive, $deleted, $no_stock, $foreign] as $discarded) {
            $this->assertNotContains($discarded->id, $this->row_ids($response));
        }
    }

    /**
     * Búsqueda con filtros de categoría y stock: los equivalentes de los resultados respetan la categoría y la
     * regla «con stock» del filtro igual que un resultado directo.
     *
     * @return void
     */
    public function test_busqueda_con_filtros_aplica_categoria_y_stock_a_los_equivalentes(): void
    {
        $category = Category::forceCreate(['name' => 'Suspension', 'user_id' => $this->owner_id()]);
        $other_category = Category::forceCreate(['name' => 'Frenos', 'user_id' => $this->owner_id()]);
        $this->a->category_id = $category->id;
        $this->a->save();
        $this->b->category_id = $category->id;
        $this->b->save();
        $wrong_category = $this->make_equivalent('Equiv otra categoria', ['stock' => 4, 'category_id' => $other_category->id]);
        $no_stock = $this->make_equivalent('Equiv misma categoria sin stock', ['stock' => 0, 'category_id' => $category->id]);

        $response = $this->search('monroe', ['extra_filters' => [
            ['key' => 'category_id', 'operator' => 'category', 'value' => $category->id],
            ['key' => 'stock', 'operator' => 'stock_option', 'value' => 'con_stock'],
        ]]);

        $this->assertSame([$this->a->id, $this->b->id], $this->row_ids($response), 'Sólo B cumple categoría y stock: va debajo de A.');
        $this->assertSame([$this->b->id], $this->equivalent_ids($response));
        $this->assertNotContains($wrong_category->id, $this->row_ids($response));
        $this->assertNotContains($no_stock->id, $this->row_ids($response));
    }

    /**
     * CA6 (ajustado) — sin tope: un original con 12 equivalentes los muestra TODOS, y uno compartido por dos
     * originales de la página va sólo debajo del primero.
     *
     * @return void
     */
    public function test_todos_los_equivalentes_y_el_comun_una_sola_vez(): void
    {
        $many = [];
        foreach (range(1, 12) as $n) {
            $many[$n] = $this->make_equivalent('Equiv ' . str_pad((string) $n, 2, '0', STR_PAD_LEFT), ['stock' => 2]);
        }

        $response = $this->search('monroe');
        $this->assertSame(13, count($this->equivalent_ids($response)), 'B + 12 equivalentes, ninguno recortado.');
        $this->assertContains($many[12]->id, $this->equivalent_ids($response), 'Incluso el equivalente número 12.');

        $second = $this->make_article('Amortiguador Monroe segundo', ['stock' => 2]);
        $this->add_code($second->id, '5U0 413 031');
        $both = $this->search('monroe');
        $ids = $this->row_ids($both);
        $this->assertSame(1, count(array_keys($ids, $this->b->id)), 'B aparece una sola vez.');
        $this->assertSame(count($ids), count(array_unique($ids)), 'Ningún artículo repetido en la página.');
        $this->assertContains($second->id, $ids, 'El segundo original también es resultado.');
        $this->assertSame($this->a->id, $this->row_of($both, $this->b->id)['equivalente_de']['article_id'], 'Va debajo del primero.');
    }

    /**
     * CA7 — variantes (extensión article_variants): un equivalente con 2 variantes visibles y 1 oculta sale
     * como 2 filas `is_variant` con `equivalente_de` y su identidad de variante; si el original sale en 2
     * variantes, el grupo de equivalentes se agrega UNA vez, después de la última variante del original.
     *
     * @return void
     */
    public function test_equivalente_con_variantes_y_original_con_variantes(): void
    {
        $this->enable_extension('article_variants');
        $original_front = ArticleVariant::create(['article_id' => $this->a->id, 'variant_description' => 'Delantero', 'oculta' => false, 'stock' => 2]);
        $original_rear = ArticleVariant::create(['article_id' => $this->a->id, 'variant_description' => 'Trasero', 'oculta' => false, 'stock' => 2]);
        $left = ArticleVariant::create(['article_id' => $this->b->id, 'variant_description' => 'Izquierdo', 'oculta' => false, 'stock' => 1]);
        $right = ArticleVariant::create(['article_id' => $this->b->id, 'variant_description' => 'Derecho', 'oculta' => false, 'stock' => 1]);
        ArticleVariant::create(['article_id' => $this->b->id, 'variant_description' => 'Oculto', 'oculta' => true, 'stock' => 1]);

        $response = $this->search('monroe');
        $rows = $response->json('models.data');

        $variant_ids = array_column($rows, 'variant_id');
        $variant_ids = array_map('intval', $variant_ids);
        $this->assertSame($this->sorted_ids([$original_front->id, $original_rear->id]), $this->sorted_ids(array_slice($variant_ids, 0, 2)), 'Primero las variantes del original.');
        $this->assertSame($this->sorted_ids([$left->id, $right->id]), $this->sorted_ids(array_slice($variant_ids, 2)), 'Después las dos variantes visibles del equivalente (la oculta no).');
        $marked = [];
        foreach ($rows as $row) {
            $marked[] = !empty($row['equivalente_de']);
        }
        $this->assertSame([false, false, true, true], $marked, 'El grupo de equivalentes va una vez, tras la última variante del original.');
        foreach (array_slice($rows, 2) as $row) {
            $this->assertTrue((bool) $row['is_variant']);
            $this->assertSame($this->b->id, (int) $row['id']);
            $this->assertSame($this->a->id, $row['equivalente_de']['article_id']);
        }
    }

    /**
     * CA8 — carga en lote: la cantidad de consultas con 10 originales con equivalentes no crece con la
     * cantidad de originales (a lo sumo las de 1 original más una constante).
     *
     * @return void
     */
    public function test_la_carga_es_en_lote(): void
    {
        DB::enableQueryLog();
        $this->search('monroe');
        $with_one = count(DB::getQueryLog());
        DB::flushQueryLog();

        foreach (range(1, 9) as $n) {
            $original = $this->make_article("Amortiguador Monroe {$n}", ['stock' => 2]);
            $equivalent = $this->make_article("Equivalente de {$n}", ['stock' => 2]);
            $this->add_code($original->id, "LOTE-{$n}");
            $this->add_code($equivalent->id, "LOTE{$n}");
        }
        DB::flushQueryLog();
        $response = $this->search('monroe');
        $with_ten = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(10, $response->json('models.total'));
        $this->assertCount(10, $this->equivalent_ids($response), 'Cada original trajo su equivalente.');
        $this->assertLessThanOrEqual($with_one + 2, $with_ten, 'Las consultas no crecen con la cantidad de originales.');
    }
}
