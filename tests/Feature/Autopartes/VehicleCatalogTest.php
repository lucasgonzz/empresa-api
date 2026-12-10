<?php

namespace Tests\Feature\Autopartes;

use Illuminate\Support\Facades\DB;

/**
 * CA10 — ABM de vehículos: árbol con conteos, sugerencias, renombrar, unificar (marca, modelo y versión) y
 * borrar respetando el uso. Endpoints de PLAN §2.7: GET vehicle-catalog, GET vehicle-catalog/suggestions,
 * PUT/DELETE vehicle-catalog/{level}/{id} y POST vehicle-catalog/{level}/{id}/merge.
 *
 * Antes de implementar fallan por ruta inexistente (404) y tablas inexistentes (vehicle_versions, buyer_vehicles).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 */
class VehicleCatalogTest extends AutopartesTestCase
{
    /**
     * Habilita la extensión: los endpoints viven en el grupo protegido por ella.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->enable_extension();
    }

    /**
     * Busca un ítem por nombre en una lista del árbol.
     *
     * @param array $items
     * @param string $name
     * @return array
     */
    private function find_by_name(array $items, string $name): array
    {
        foreach ($items as $item) {
            if ($item['name'] === $name) {
                return $item;
            }
        }
        $this->fail("No se encontró «{$name}» en: " . json_encode(array_column($items, 'name'), JSON_UNESCAPED_UNICODE));

        return [];
    }

    /**
     * Nombres de los modelos de una marca, ordenados.
     *
     * @param int $brand_id
     * @return array
     */
    private function model_names(int $brand_id): array
    {
        $names = DB::table('vehicle_models')->where('user_id', $this->owner_id())->where('vehicle_brand_id', $brand_id)->pluck('name')->all();
        sort($names);

        return $names;
    }

    /**
     * CA10 — «VW» (Gol con la compatibilidad de X y un vehículo de comprador, y Amarok) se unifica en
     * «Volkswagen» (Gol con la compatibilidad de Y, y Vento): «VW» no existe, Volkswagen queda con Gol, Amarok y
     * Vento; X conserva una sola fila Gol 2010–2012; el vehículo del comprador apunta a Volkswagen / Gol.
     *
     * @return void
     */
    public function test_unificar_marcas_mueve_modelos_compatibilidades_y_vehiculos(): void
    {
        $vw = $this->make_brand('VW');
        $volkswagen = $this->make_brand('Volkswagen');
        $vw_gol = $this->make_model($vw, 'Gol');
        $amarok = $this->make_model($vw, 'Amarok');
        $volkswagen_gol = $this->make_model($volkswagen, 'Gol');
        $this->make_model($volkswagen, 'Vento');
        $x = $this->make_article('Artículo X');
        $y = $this->make_article('Artículo Y');
        $this->add_fitment($x->id, $vw_gol, 2010, 2012, 0, 'Motor 1.6');
        $this->add_fitment($x->id, $volkswagen_gol, 2010, 2012);
        $this->add_fitment($y->id, $volkswagen_gol, 2013, 2015);
        $buyer_vehicle = $this->add_buyer_vehicle($this->make_buyer('Comprador de VW'), [
            'vehicle_brand_id' => $vw, 'vehicle_model_id' => $vw_gol,
            'brand_text' => 'VW', 'model_text' => 'Gol', 'year' => 2010,
        ]);

        $response = $this->postJson("/api/vehicle-catalog/brand/{$vw}/merge", ['target_id' => $volkswagen])->assertOk();

        $moved = $response->json('moved');
        $this->assertEqualsCanonicalizing(['models', 'versions', 'compatibilities', 'buyer_vehicles'], array_keys($moved));
        $this->assertSame(2, $moved['models'], 'Los dos modelos de «VW» se unifican o se mueven.');
        $this->assertSame(0, $moved['versions']);
        $this->assertSame(1, $moved['buyer_vehicles']);
        $this->assertIsInt($moved['compatibilities']);

        $this->assertSame(0, DB::table('vehicle_brands')->where('user_id', $this->owner_id())->where('normalized_name', 'vw')->count());
        $this->assertSame(['Amarok', 'Gol', 'Vento'], $this->model_names($volkswagen));
        $this->assertSame(0, DB::table('vehicle_models')->where('id', $vw_gol)->count(), 'El Gol de «VW» se unificó con el de Volkswagen.');
        $this->assertSame($volkswagen, (int) DB::table('vehicle_models')->where('id', $amarok)->value('vehicle_brand_id'), 'El Amarok se movió con su id.');

        $x_rows = DB::table('article_vehicle_compatibilities')->where('article_id', $x->id)->get();
        $this->assertCount(1, $x_rows, 'X queda con una sola fila Gol 2010–2012.');
        $this->assertSame($volkswagen_gol, (int) $x_rows[0]->vehicle_model_id);
        $this->assertSame([2010, 2012], [(int) $x_rows[0]->year_from, (int) $x_rows[0]->year_to]);
        $this->assertSame('Motor 1.6', $x_rows[0]->observation, 'La observación del origen se conserva si el destino no tenía.');
        $this->assertSame(1, DB::table('article_vehicle_compatibilities')->where('article_id', $y->id)->count());

        $vehicle = DB::table('buyer_vehicles')->where('id', $buyer_vehicle)->first();
        $this->assertSame($volkswagen, (int) $vehicle->vehicle_brand_id);
        $this->assertSame($volkswagen_gol, (int) $vehicle->vehicle_model_id);
        $this->assertSame('VW', $vehicle->brand_text, 'Empresa nunca toca los textos que escribió la tienda.');
        $this->assertSame('Gol', $vehicle->model_text);
    }

    /**
     * Unificar modelos (el destino puede ser de otra marca) une las versiones homónimas y mueve las demás;
     * compatibilidades y vehículos de compradores pasan al destino.
     *
     * @return void
     */
    public function test_unificar_modelos_une_versiones_homonimas_y_mueve_las_otras(): void
    {
        $ford = $this->make_brand('Ford');
        $ford_argentina = $this->make_brand('Ford Argentina');
        $source = $this->make_model($ford, 'Focus');
        $target = $this->make_model($ford_argentina, 'Focus');
        $source_16 = $this->make_version($source, '1.6');
        $source_20 = $this->make_version($source, '2.0');
        $target_16 = $this->make_version($target, '1.6');
        $p = $this->make_article('Pieza P');
        $q = $this->make_article('Pieza Q');
        $r = $this->make_article('Pieza R');
        $this->add_fitment($p->id, $source, 2010, 2012, $source_16);
        $this->add_fitment($q->id, $target, 2010, 2012, $target_16);
        $this->add_fitment($r->id, $source, 2010, 2012, $source_20);
        $buyer_vehicle = $this->add_buyer_vehicle($this->make_buyer('Comprador Focus'), [
            'vehicle_brand_id' => $ford, 'vehicle_model_id' => $source, 'vehicle_version_id' => $source_16,
            'brand_text' => 'Ford', 'model_text' => 'Focus', 'version_text' => '1.6', 'year' => 2011,
        ]);

        $response = $this->postJson("/api/vehicle-catalog/model/{$source}/merge", ['target_id' => $target])->assertOk();

        $this->assertEqualsCanonicalizing(['models', 'versions', 'compatibilities', 'buyer_vehicles'], array_keys($response->json('moved')));
        $this->assertSame(1, $response->json('moved.buyer_vehicles'));
        $this->assertSame(0, DB::table('vehicle_models')->where('id', $source)->count());
        $this->assertSame(0, DB::table('vehicle_versions')->where('id', $source_16)->count(), 'La 1.6 de origen se unificó con la del destino.');
        $this->assertSame($target, (int) DB::table('vehicle_versions')->where('id', $source_20)->value('vehicle_model_id'), 'La 2.0 se movió al destino.');

        $this->assertSame([$target, $target_16], $this->fitment_target($p->id));
        $this->assertSame([$target, $target_16], $this->fitment_target($q->id));
        $this->assertSame([$target, $source_20], $this->fitment_target($r->id));
        $vehicle = DB::table('buyer_vehicles')->where('id', $buyer_vehicle)->first();
        $this->assertSame([$target, $target_16], [(int) $vehicle->vehicle_model_id, (int) $vehicle->vehicle_version_id]);
        $this->assertSame($ford_argentina, (int) $vehicle->vehicle_brand_id);
        $this->assertSame('1.6', $vehicle->version_text);
    }

    /**
     * Modelo y versión de la única compatibilidad de un artículo.
     *
     * @param int $article_id
     * @return array [vehicle_model_id, vehicle_version_id]
     */
    private function fitment_target(int $article_id): array
    {
        $rows = DB::table('article_vehicle_compatibilities')->where('article_id', $article_id)->get();
        $this->assertCount(1, $rows);

        return [(int) $rows[0]->vehicle_model_id, (int) $rows[0]->vehicle_version_id];
    }

    /**
     * Unificar versiones sólo vale dentro del mismo modelo; mismo id, versión de otro modelo o ítem de otro
     * comercio no se pueden unificar.
     *
     * @return void
     */
    public function test_unificar_versiones_solo_dentro_del_mismo_modelo(): void
    {
        $brand = $this->make_brand('Renault');
        $clio = $this->make_model($brand, 'Clio');
        $kangoo = $this->make_model($brand, 'Kangoo');
        $first = $this->make_version($clio, '1.2');
        $second = $this->make_version($clio, '1.2 16V');
        $other_model_version = $this->make_version($kangoo, '1.6');
        $article = $this->make_article('Pieza Clio');
        $this->add_fitment($article->id, $clio, 2005, 2010, $first);

        $this->postJson("/api/vehicle-catalog/version/{$first}/merge", ['target_id' => $first])->assertStatus(422);
        $this->postJson("/api/vehicle-catalog/version/{$first}/merge", ['target_id' => $other_model_version])->assertStatus(422);
        $this->assertSame(1, DB::table('vehicle_versions')->where('id', $first)->count());

        $other_owner = $this->make_other_owner();
        $foreign_brand = $this->make_brand('Marca ajena', $other_owner->id);
        $foreign_model = $this->make_model($foreign_brand, 'Modelo ajeno', $other_owner->id);
        $foreign_version = $this->make_version($foreign_model, '1.0', $other_owner->id);
        $this->postJson("/api/vehicle-catalog/version/{$foreign_version}/merge", ['target_id' => $first])->assertNotFound();

        $response = $this->postJson("/api/vehicle-catalog/version/{$first}/merge", ['target_id' => $second])->assertOk();
        $this->assertEqualsCanonicalizing(['models', 'versions', 'compatibilities', 'buyer_vehicles'], array_keys($response->json('moved')));
        $this->assertSame(0, DB::table('vehicle_versions')->where('id', $first)->count());
        $this->assertSame([$clio, $second], $this->fitment_target($article->id));
    }

    /**
     * CA10 — renombrar a un nombre existente (aunque difiera en caso, tildes o espacios) es 422; renombrar a uno
     * libre es 200 y guarda el normalizado; un nombre inválido es 422; renombrar a una variante de sí mismo vale.
     *
     * @return void
     */
    public function test_renombrar_respeta_hermanos_y_nombres_validos(): void
    {
        $vw = $this->make_brand('VW');
        $volkswagen = $this->make_brand('Volkswagen');
        $gol = $this->make_model($vw, 'Gol');
        $amarok = $this->make_model($vw, 'Amarok');
        $version_a = $this->make_version($gol, '1.6');
        $this->make_version($gol, '1.4');

        $duplicate = $this->putJson("/api/vehicle-catalog/brand/{$vw}", ['name' => ' volkswagen '])->assertStatus(422);
        $this->assertStringContainsString('Ya existe', json_encode($duplicate->json(), JSON_UNESCAPED_UNICODE));
        $this->assertSame('VW', DB::table('vehicle_brands')->where('id', $vw)->value('name'));

        $renamed = $this->putJson("/api/vehicle-catalog/brand/{$vw}", ['name' => '  Wagen   Group '])->assertOk();
        $renamed->assertJsonPath('item.id', $vw);
        $renamed->assertJsonPath('item.name', 'Wagen Group');
        $this->assertSame('wagen group', DB::table('vehicle_brands')->where('id', $vw)->value('normalized_name'));

        // Una variante de sí mismo no es un hermano.
        $this->putJson("/api/vehicle-catalog/brand/{$volkswagen}", ['name' => 'VOLKSWAGEN'])->assertOk();
        $this->assertSame('VOLKSWAGEN', DB::table('vehicle_brands')->where('id', $volkswagen)->value('name'));
        $this->assertSame('volkswagen', DB::table('vehicle_brands')->where('id', $volkswagen)->value('normalized_name'));

        $this->putJson("/api/vehicle-catalog/model/{$amarok}", ['name' => 'GOL'])->assertStatus(422);
        $this->putJson("/api/vehicle-catalog/model/{$amarok}", ['name' => 'Amarok V6'])->assertOk()->assertJsonPath('item.name', 'Amarok V6');
        $this->putJson("/api/vehicle-catalog/version/{$version_a}", ['name' => '1.4'])->assertStatus(422);
        $this->putJson("/api/vehicle-catalog/version/{$version_a}", ['name' => '1.6 8V'])->assertOk();
        $this->assertSame('1.6 8v', DB::table('vehicle_versions')->where('id', $version_a)->value('normalized_name'));

        $this->putJson("/api/vehicle-catalog/brand/{$volkswagen}", ['name' => '   '])->assertStatus(422);
        $this->putJson("/api/vehicle-catalog/brand/{$volkswagen}", ['name' => str_repeat('V', 81)])->assertStatus(422);
        $this->assertSame('VOLKSWAGEN', DB::table('vehicle_brands')->where('id', $volkswagen)->value('name'));

        $other_owner = $this->make_other_owner();
        $foreign_brand = $this->make_brand('Marca ajena', $other_owner->id);
        $this->putJson("/api/vehicle-catalog/brand/{$foreign_brand}", ['name' => 'Robada'])->assertNotFound();
    }

    /**
     * CA10 — borrar un modelo usado es 409 con el detalle del uso; uno sin uso es 200 y se lleva sus versiones sin
     * uso; lo mismo con marcas (con modelos o con vehículos de compradores es 409) y versiones.
     *
     * @return void
     */
    public function test_borrar_respeta_el_uso(): void
    {
        $brand = $this->make_brand('Peugeot');
        $used_model = $this->make_model($brand, '206');
        $unused_model = $this->make_model($brand, '207');
        $unused_version_a = $this->make_version($unused_model, '1.4');
        $unused_version_b = $this->make_version($unused_model, '1.6');
        $used_version = $this->make_version($used_model, '1.6 16V');
        $article = $this->make_article('Pieza 206');
        $this->add_fitment($article->id, $used_model, 2003, 2009, $used_version);
        $this->add_buyer_vehicle($this->make_buyer('Comprador 206'), [
            'vehicle_brand_id' => $brand, 'vehicle_model_id' => $used_model, 'brand_text' => 'Peugeot', 'model_text' => '206',
        ]);

        // Modelo usado: 409 con el detalle y todo sigue en pie.
        $conflict = $this->deleteJson("/api/vehicle-catalog/model/{$used_model}")->assertStatus(409);
        $this->assertStringContainsString(
            'Está en uso en 1 compatibilidades y 1 vehículos de compradores',
            json_encode($conflict->json(), JSON_UNESCAPED_UNICODE)
        );
        $this->assertSame(1, DB::table('vehicle_models')->where('id', $used_model)->count());

        // Versión usada: 409; sin uso: 200.
        $this->deleteJson("/api/vehicle-catalog/version/{$used_version}")->assertStatus(409);
        $this->deleteJson("/api/vehicle-catalog/version/{$unused_version_a}")->assertOk();
        $this->assertSame(0, DB::table('vehicle_versions')->where('id', $unused_version_a)->count());

        // Modelo sin uso: 200 y se lleva sus versiones sin uso.
        $this->deleteJson("/api/vehicle-catalog/model/{$unused_model}")->assertOk();
        $this->assertSame(0, DB::table('vehicle_models')->where('id', $unused_model)->count());
        $this->assertSame(0, DB::table('vehicle_versions')->where('id', $unused_version_b)->count());

        // Marca con modelos: 409.
        $this->deleteJson("/api/vehicle-catalog/brand/{$brand}")->assertStatus(409);
        $this->assertSame(1, DB::table('vehicle_brands')->where('id', $brand)->count());

        // Marca sin modelos pero con un vehículo de comprador: 409. Sin nada: 200.
        $buyer_only = $this->make_brand('Marca de un comprador');
        $this->add_buyer_vehicle($this->make_buyer('Comprador sin modelo'), [
            'vehicle_brand_id' => $buyer_only, 'brand_text' => 'Marca de un comprador', 'model_text' => 'Modelo escrito',
        ]);
        $this->deleteJson("/api/vehicle-catalog/brand/{$buyer_only}")->assertStatus(409);
        $empty = $this->make_brand('Marca vacía');
        $this->deleteJson("/api/vehicle-catalog/brand/{$empty}")->assertOk();
        $this->assertSame(0, DB::table('vehicle_brands')->where('id', $empty)->count());

        // De otro comercio: 404.
        $other_owner = $this->make_other_owner();
        $foreign_brand = $this->make_brand('Marca ajena', $other_owner->id);
        $this->deleteJson("/api/vehicle-catalog/brand/{$foreign_brand}")->assertNotFound();
    }

    /**
     * El árbol trae marcas → modelos → versiones con los conteos de compatibilidades y de vehículos de
     * compradores de cada nivel, sólo del comercio.
     *
     * @return void
     */
    public function test_el_arbol_trae_conteos_por_nivel(): void
    {
        $ford = $this->make_brand('Ford');
        $this->make_brand('Fiat');
        $focus = $this->make_model($ford, 'Focus');
        $version_16 = $this->make_version($focus, '1.6');
        $this->make_version($focus, '2.0');
        $first = $this->make_article('Pieza uno');
        $second = $this->make_article('Pieza dos');
        $third = $this->make_article('Pieza tres');
        $this->add_fitment($first->id, $focus, 2010, 2012, $version_16);
        $this->add_fitment($second->id, $focus, 2010, 2012, $version_16);
        $this->add_fitment($third->id, $focus, 2010, 2012);
        $buyer = $this->make_buyer('Comprador Focus');
        $this->add_buyer_vehicle($buyer, ['vehicle_brand_id' => $ford, 'vehicle_model_id' => $focus, 'vehicle_version_id' => $version_16, 'brand_text' => 'Ford', 'model_text' => 'Focus']);
        $this->add_buyer_vehicle($buyer, ['vehicle_brand_id' => $ford, 'vehicle_model_id' => $focus, 'brand_text' => 'Ford', 'model_text' => 'Focus']);
        $other_owner = $this->make_other_owner();
        $this->make_brand('Marca ajena', $other_owner->id);

        $tree = $this->getJson('/api/vehicle-catalog')->assertOk()->json('brands');

        $names = array_column($tree, 'name');
        $this->assertContains('Ford', $names);
        $this->assertContains('Fiat', $names);
        $this->assertNotContains('Marca ajena', $names);

        $ford_node = $this->find_by_name($tree, 'Ford');
        $this->assertSame($ford, (int) $ford_node['id']);
        $this->assertSame(2, $ford_node['buyer_vehicles_count']);
        $this->assertSame([], $this->find_by_name($tree, 'Fiat')['models']);
        $this->assertSame(0, $this->find_by_name($tree, 'Fiat')['buyer_vehicles_count']);

        $this->assertCount(1, $ford_node['models']);
        $focus_node = $ford_node['models'][0];
        $this->assertSame('Focus', $focus_node['name']);
        $this->assertSame(3, $focus_node['compatibilities_count']);
        $this->assertSame(2, $focus_node['buyer_vehicles_count']);

        $version_node = $this->find_by_name($focus_node['versions'], '1.6');
        $this->assertSame(2, $version_node['compatibilities_count']);
        $this->assertSame(1, $version_node['buyer_vehicles_count']);
        $other_version = $this->find_by_name($focus_node['versions'], '2.0');
        $this->assertSame(0, $other_version['compatibilities_count']);
        $this->assertSame(0, $other_version['buyer_vehicles_count']);
    }

    /**
     * Las sugerencias del editor de la ficha: marcas del comercio, modelos de la marca indicada y versiones de
     * esa marca y modelo (resueltos sin importar caso, tildes ni espacios).
     *
     * @return void
     */
    public function test_sugerencias_por_marca_y_modelo(): void
    {
        $volkswagen = $this->make_brand('Volkswagen');
        $ford = $this->make_brand('Ford');
        $gol = $this->make_model($volkswagen, 'Gol');
        $this->make_model($volkswagen, 'Vento');
        $this->make_model($ford, 'Focus');
        $this->make_version($gol, '1.6 8V');
        $this->make_version($gol, '1.4');
        $other_owner = $this->make_other_owner();
        $this->make_brand('Marca ajena', $other_owner->id);

        $all = $this->getJson('/api/vehicle-catalog/suggestions?brand=volkswagen&model=GOL')->assertOk();
        $this->assertEqualsCanonicalizing(['Ford', 'Volkswagen'], $all->json('brands'), 'Sólo las marcas del comercio.');
        $this->assertEqualsCanonicalizing(['Gol', 'Vento'], $all->json('models'));
        $this->assertEqualsCanonicalizing(['1.4', '1.6 8V'], $all->json('versions'));

        $unknown = $this->getJson('/api/vehicle-catalog/suggestions?brand=Marca%20inexistente&model=Gol')->assertOk();
        $this->assertSame([], $unknown->json('models'));
        $this->assertSame([], $unknown->json('versions'));
    }
}
