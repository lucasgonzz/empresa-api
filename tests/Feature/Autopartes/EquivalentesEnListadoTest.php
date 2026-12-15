<?php

namespace Tests\Feature\Autopartes;

use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Misión servian-equivalentes-en-vender, ampliación al Listado — cuando el buscador general del Listado
 * busca artículos (sin `contexto`), la respuesta suma la clave top-level `equivalentes`: un mapa
 * `{ "<id del original>": [equivalente completo, …] }` en paralelo a `models`, que no cambia.
 *
 * Regla de Coordinación: se piden equivalentes sólo con el opt-in `con_equivalentes` Y un criterio del buscador
 * con valor (texto o filtros fijos elegidos en el buscador, atajos incluidos). Carga inicial, orden, paginado del
 * catálogo y filtros de columna por sí solos no los calculan. Vender conserva su regla (cualquier criterio).
 *
 * Tests escritos ANTES de la implementación: fallan porque la clave `equivalentes` todavía no existe. Los de
 * «no cambia nada» pasan hoy y quedan como red de regresión. IMPORTANTE: PHP 7.4 estricto.
 */
class EquivalentesEnListadoTest extends AutopartesTestCase
{
    /** Código de referencia que comparten A y B en el escenario base. */
    const SHARED_CODE = '5U0 413 031';

    /** @var \App\Models\Article «Amortiguador Monroe» (código de proveedor Fiat). */
    private $a;

    /** @var \App\Models\Article «Amortiguador Corven», equivalente de A con precio y stock propios. */
    private $b;

    /**
     * Escenario base: A y B comparten «5U0 413 031»; A trae el código de proveedor «FIAT-9001» y B su propio
     * precio y stock.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->enable_extension();
        $this->a = $this->make_article('Amortiguador Monroe', ['provider_code' => 'FIAT-9001', 'stock' => 5, 'final_price' => 1500]);
        $this->b = $this->make_article('Amortiguador Corven', ['stock' => 3, 'final_price' => 1200]);
        $this->add_code($this->a->id, self::SHARED_CODE);
        $this->add_code($this->b->id, '5U0413031');
    }

    /**
     * Búsqueda del Listado, igual a la del buscador general (sin `contexto`).
     *
     * @param string $query Texto libre.
     * @param array $overrides Claves que pisan el cuerpo.
     * @param string $url Ruta con la página.
     * @return TestResponse
     */
    private function search(string $query, array $overrides = [], string $url = '/api/global-search/article'): TestResponse
    {
        $payload = array_replace([
            'query_value' => $query,
            'props' => [['key' => 'name', 'keyword_mode' => 'todas'], ['key' => 'provider_code', 'keyword_mode' => 'todas']],
            'relation_props' => [], 'extra_filters' => [], 'filters' => [], 'conector' => 'or',
            'con_equivalentes' => true,
        ], $overrides);

        return $this->postJson($url, $payload)->assertOk();
    }

    /**
     * Ids de las filas directas, en el orden en que vienen.
     *
     * @param TestResponse $response
     * @return array
     */
    private function direct_ids(TestResponse $response): array
    {
        return array_map('intval', array_column($response->json('models.data'), 'id'));
    }

    /**
     * Ids de los equivalentes de un original dentro del mapa.
     *
     * @param TestResponse $response
     * @param int $origin_id
     * @return array
     */
    private function equivalent_ids_of(TestResponse $response, int $origin_id): array
    {
        $map = $response->json('equivalentes') ?: [];

        return array_map('intval', array_column($map[$origin_id] ?? [], 'id'));
    }

    /**
     * Todos los ids que aparecen en el mapa, de cualquier original.
     *
     * @param TestResponse $response
     * @return array
     */
    private function all_equivalent_ids(TestResponse $response): array
    {
        $ids = [];
        foreach (($response->json('equivalentes') ?: []) as $rows) {
            foreach ($rows as $row) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * Crea un equivalente de A (comparte el código).
     *
     * @param string $name
     * @param array $values
     * @return \App\Models\Article
     */
    private function make_equivalent(string $name, array $values = [])
    {
        $article = $this->make_article($name, $values);
        $this->add_code($article->id, self::SHARED_CODE);

        return $article;
    }

    /**
     * CA-L1 — buscar «monroe», o el código de proveedor de A, o un número de pieza parcial que sólo tiene A:
     * `models.data` = [A], total 1 y `equivalentes` = {A: [B]} con B completo (misma forma que una fila del
     * Listado), precio y stock propios, `equivalente_de` y `codigos_compartidos`.
     *
     * @return void
     */
    public function test_la_busqueda_de_texto_trae_equivalentes_en_mapa_paralelo(): void
    {
        $this->add_code($this->a->id, 'ZZ-777 PARCIAL');
        foreach (['monroe', 'FIAT-9001', 'zz777'] as $query) {
            $response = $this->search($query);

            $this->assertSame([$this->a->id], $this->direct_ids($response), "Criterio {$query}: sólo A es directo.");
            $this->assertSame(1, $response->json('models.total'));
            $this->assertSame([$this->b->id], $this->equivalent_ids_of($response, $this->a->id), "Criterio {$query}: B debajo de A.");
        }

        $response = $this->search('monroe');
        $equivalent = $response->json('equivalentes')[$this->a->id][0];
        $this->assertSame('Amortiguador Corven', $equivalent['name']);
        $this->assertEquals(1200, $equivalent['final_price']);
        $this->assertEquals(3, $equivalent['stock']);
        $this->assertSame($this->a->id, $equivalent['equivalente_de']['article_id']);
        $this->assertSame('Amortiguador Monroe', $equivalent['equivalente_de']['name']);
        $this->assertSame([self::SHARED_CODE], $equivalent['codigos_compartidos']);
        $missing = array_diff(array_keys($response->json('models.data')[0]), array_keys($equivalent));
        $this->assertSame([], array_values($missing), 'El equivalente trae las mismas claves que una fila del Listado (withAll), para abrir su ficha igual.');
    }

    /**
     * Filtros fijos elegidos en el buscador (sin texto): con `con_equivalentes` y `extra_filters` con valor sí
     * se piden equivalentes, y respetan esos filtros (categoría y «con stock»).
     *
     * @return void
     */
    public function test_con_filtros_fijos_del_buscador_sin_texto_tambien_trae_equivalentes(): void
    {
        $category = Category::forceCreate(['name' => 'Suspension', 'user_id' => $this->owner_id()]);
        $other_category = Category::forceCreate(['name' => 'Frenos', 'user_id' => $this->owner_id()]);
        $this->a->category_id = $category->id;
        $this->a->save();
        $this->b->category_id = $other_category->id;
        $this->b->save();
        $same_category = $this->make_equivalent('Equiv misma categoria', ['stock' => 4, 'category_id' => $category->id]);
        $no_stock = $this->make_equivalent('Equiv sin stock', ['stock' => 0, 'category_id' => $category->id]);

        $response = $this->search('', ['extra_filters' => [
            ['key' => 'category_id', 'operator' => 'category', 'value' => $category->id],
            ['key' => 'stock', 'operator' => 'stock_option', 'value' => 'con_stock'],
        ]]);

        $direct = $this->direct_ids($response);
        $this->assertContains($this->a->id, $direct);
        $this->assertContains($same_category->id, $direct, 'La misma categoría con stock es directo (cumple los filtros).');
        $this->assertNotContains($this->b->id, $this->all_equivalent_ids($response), 'Otra categoría: no cumple el filtro elegido.');
        $this->assertNotContains($no_stock->id, $this->all_equivalent_ids($response), 'Sin stock: no cumple «con stock».');
        $this->assertNotContains($this->b->id, $direct);
        $this->assertArrayHasKey('equivalentes', $response->json(), 'Con filtros fijos elegidos la clave existe aunque no haya texto.');
    }

    /**
     * CA-L2 (ajustado) — sin criterio del buscador no hay clave: carga inicial (sin texto ni filtros, con
     * orden) y filtros de columna por sí solos. Es red de regresión: pasa hoy.
     *
     * @return void
     */
    public function test_sin_criterio_del_buscador_no_hay_equivalentes_carga_inicial_y_columnas(): void
    {
        $initial = $this->search('', ['props' => [], 'order_by' => 'id']);
        $this->assertArrayNotHasKey('equivalentes', $initial->json());

        $by_column = $this->search('', ['filters' => [['key' => 'name', 'type' => 'text', 'igual_que' => 'Amortiguador Monroe']]]);
        $this->assertArrayNotHasKey('equivalentes', $by_column->json());
    }

    /**
     * CA-L3 — sin el opt-in, sin la extensión Autopartes o buscando otro modelo la respuesta no trae la clave
     * y `models` es el de siempre. Red de regresión: el control con opt-in es lo que falla hoy.
     *
     * @return void
     */
    public function test_sin_opt_in_o_sin_extension_la_respuesta_no_cambia(): void
    {
        $control = $this->search('monroe');
        $this->assertArrayHasKey('equivalentes', $control->json(), 'Control: con opt-in, texto y extensión la clave existe.');

        $without_flag = $this->search('monroe', ['con_equivalentes' => false]);
        $this->assertArrayNotHasKey('equivalentes', $without_flag->json());
        $this->assertSame($control->json('models'), $without_flag->json('models'), 'models no cambia con el opt-in.');

        $this->disable_extension();
        $without_extension = $this->search('monroe');
        $this->assertArrayNotHasKey('equivalentes', $without_extension->json());
        $this->assertSame($control->json('models.total'), $without_extension->json('models.total'));

        $this->enable_extension();
        $other_model = $this->postJson('/api/global-search/provider', [
            'query_value' => 'monroe', 'props' => [['key' => 'name']], 'con_equivalentes' => true,
        ])->assertOk();
        $this->assertArrayNotHasKey('equivalentes', $other_model->json());
    }

    /**
     * CA-L4 — manda el directo: buscando «amortiguador» A y B son directos y el mapa no tiene filas para
     * ellos (llega como objeto vacío). Un equivalente común a dos originales de la página va sólo bajo el
     * primero en el orden de `models.data`.
     *
     * @return void
     */
    public function test_manda_el_directo_y_el_comun_va_una_vez(): void
    {
        $response = $this->search('amortiguador');
        $this->assertSame($this->sorted_ids([$this->a->id, $this->b->id]), $this->sorted_ids($this->direct_ids($response)));
        $this->assertSame([], $this->all_equivalent_ids($response));
        $this->assertStringContainsString('"equivalentes":{}', $response->getContent(), 'Sin filas el mapa es un objeto JSON vacío.');

        $second = $this->make_article('Amortiguador Monroe segundo', ['stock' => 2]);
        $this->add_code($second->id, '5U0 413 031');
        $common = $this->make_equivalent('Repuesto comun', ['stock' => 2]);
        $this->add_code($common->id, '5U0413031');

        $response = $this->search('monroe', ['order_by' => 'name', 'order_direction' => 'ASC']);
        $direct = $this->direct_ids($response);
        $this->assertSame([$this->a->id, $second->id], $direct);
        $this->assertContains($common->id, $this->equivalent_ids_of($response, $this->a->id), 'Va bajo el primero.');
        $this->assertNotContains($common->id, $this->equivalent_ids_of($response, $second->id), 'No se repite bajo el segundo.');
        $this->assertNotContains($this->b->id, $direct, 'B no coincide con «monroe»: no es directo.');
    }

    /**
     * CA-L5 — sin tope: un original con 12 equivalentes los trae a los 12; y la carga es en lote: sin contar la
     * consulta de usuario que ya existe por fila, las consultas con 10 originales no superan a las de 1 original
     * más una constante, y los códigos se leen en una sola consulta.
     *
     * @return void
     */
    public function test_sin_tope_y_en_lote(): void
    {
        foreach (range(1, 12) as $n) {
            $this->make_equivalent('Equiv ' . str_pad((string) $n, 2, '0', STR_PAD_LEFT), ['stock' => 2]);
        }
        $response = $this->search('monroe');
        $this->assertCount(13, $this->equivalent_ids_of($response, $this->a->id), 'B + 12 equivalentes, ninguno recortado.');

        $with_one = $this->queries_of_search('monroe');
        foreach (range(1, 9) as $n) {
            $original = $this->make_article("Amortiguador Monroe {$n}", ['stock' => 2]);
            $equivalent = $this->make_article("Equivalente de {$n}", ['stock' => 2]);
            $this->add_code($original->id, "LOTE-{$n}");
            $this->add_code($equivalent->id, "LOTE{$n}");
        }
        $with_ten = $this->queries_of_search('monroe');

        $this->assertSame($this->count_on_table($with_one, 'article_reference_codes'), $this->count_on_table($with_ten, 'article_reference_codes'), 'Los códigos se leen en una consulta, sin importar la cantidad de originales.');
        $this->assertLessThanOrEqual(count($with_one) + 2, count($with_ten), 'Las consultas (sin las de usuario por fila) no crecen con la cantidad de originales.');
    }

    /**
     * Consultas de una búsqueda del Listado, sin las `select * from users where id` que se hacen por fila serializada.
     *
     * @param string $query
     * @return array SQL de cada consulta.
     */
    private function queries_of_search(string $query): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->search($query);
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return array_values(array_filter(array_column($log, 'query'), function ($sql) {
            return strpos($sql, 'from `users` where `users`.`id`') === false;
        }));
    }

    /**
     * Cantidad de consultas que leen una tabla.
     *
     * @param array $queries
     * @param string $table
     * @return int
     */
    private function count_on_table(array $queries, string $table): int
    {
        return count(array_filter($queries, function ($sql) use ($table) {
            return strpos($sql, 'from `' . $table . '`') !== false;
        }));
    }

    /**
     * CA-L6 — un equivalente inactivo, borrado, de otro comercio o que no cumple los `extra_filters` enviados no
     * aparece; un INSUMO equivalente sí (el Listado muestra insumos).
     *
     * @return void
     */
    public function test_respeta_filtros_estado_y_comercio_e_incluye_insumos(): void
    {
        $supply = $this->make_equivalent('Equiv insumo', ['es_insumo' => 1, 'stock' => 4]);
        $inactive = $this->make_equivalent('Equiv inactivo', ['status' => 'inactive', 'stock' => 4]);
        $deleted = $this->make_equivalent('Equiv borrado', ['stock' => 4]);
        $deleted->delete();
        $no_stock = $this->make_equivalent('Equiv sin stock', ['stock' => 0]);
        $other_owner = $this->make_other_owner();
        $foreign = $this->make_article('Equiv de otro comercio', ['user_id' => $other_owner->id, 'stock' => 4]);
        $this->add_code($foreign->id, self::SHARED_CODE, 'manual', $other_owner->id);

        $response = $this->search('monroe', ['extra_filters' => [['key' => 'stock', 'operator' => 'stock_option', 'value' => 'con_stock']]]);

        $this->assertSame($this->sorted_ids([$this->b->id, $supply->id]), $this->sorted_ids($this->equivalent_ids_of($response, $this->a->id)));
        foreach ([$inactive, $deleted, $no_stock, $foreign] as $discarded) {
            $this->assertNotContains($discarded->id, $this->all_equivalent_ids($response));
        }
    }

    /**
     * CA-L7 — la paginación y el total son de directos: 3 originales, `per_page = 2` → la página 1 tiene 2
     * directos, total 3, 2 páginas y el mapa trae los equivalentes de esos 2; la página 2 trae los del tercero.
     *
     * @return void
     */
    public function test_paginacion_y_total_solo_de_directos(): void
    {
        $originals = [];
        $equivalents = [];
        foreach ([1, 2, 3] as $n) {
            $originals[$n] = $this->make_article("Bujia {$n}", ['stock' => 5]);
            $equivalents[$n] = $this->make_article("Zeta repuesto {$n}", ['stock' => 5]);
            $this->add_code($originals[$n]->id, "BUJ-{$n}");
            $this->add_code($equivalents[$n]->id, "BUJ{$n}");
        }
        $order = ['per_page' => 2, 'order_by' => 'name', 'order_direction' => 'ASC'];

        $page_one = $this->search('bujia', $order, '/api/global-search/article?page=1');
        $this->assertSame([$originals[1]->id, $originals[2]->id], $this->direct_ids($page_one));
        $this->assertSame(3, $page_one->json('models.total'));
        $this->assertSame(2, $page_one->json('models.last_page'));
        $this->assertSame([$equivalents[1]->id, $equivalents[2]->id], $this->sorted_ids($this->all_equivalent_ids($page_one)));
        $this->assertSame([], $this->equivalent_ids_of($page_one, $originals[3]->id));

        $page_two = $this->search('bujia', $order, '/api/global-search/article?page=2');
        $this->assertSame([$originals[3]->id], $this->direct_ids($page_two));
        $this->assertSame([$equivalents[3]->id], $this->all_equivalent_ids($page_two));
    }
}
