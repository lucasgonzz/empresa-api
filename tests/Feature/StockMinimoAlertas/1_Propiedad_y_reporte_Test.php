<?php
namespace Tests\Feature\StockMinimoAlertas;

use App\Exports\ArticleStockMinimoExport;
use App\Http\Controllers\Helpers\inventoryPerformance\InventoryPerformanceHelper;
use App\Models\Article;
use App\Models\InventoryPerformance;
use App\Models\PermissionEmpresa;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Feature\Sucursales\SucursalesTestCase;

/**
 * Misión stock-minimo-alertas-e-import (cliente 17): la propiedad «alertar stock mínimo» de los
 * artículos y su efecto en el reporte y en todo lo que lo lee (listado paginado, chips, campana,
 * Excel, «Ver los que no avisan»).
 *
 * Estos tests están EN ROJO a propósito (commit «test: …») y no se tocan después. Miden el contrato
 * observable por los endpoints reales: lo guardado se lee DIRECTO de las tablas. No fijan el diseño
 * interno (cómo se sincroniza el reporte, ni qué estructura de cache o candado se usa).
 *
 * Vocabulario del fixture: «A» = artículo prendido bajo el mínimo; «B» y «C» = artículos que luego
 * se apagan. El reporte se genera con el helper real (el mismo que usa el job), y se compara por
 * id de artículo porque el fixture del comercio trae su propio catálogo.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promoción de constructor, readonly, enum ni #[...].
 */
class Propiedad_y_reporte_Test extends SucursalesTestCase
{
    /** @var \App\Models\Address */
    protected $a;
    /** @var \App\Models\Address */
    protected $b;
    /** @var \App\Models\Article  Prendido, bajo el mínimo en general (3 <= 5). */
    protected $art_a;
    /** @var \App\Models\Article  Se apaga en los tests. Bajo el mínimo general (2 <= 4) y en la sucursal A (0 <= 2). */
    protected $art_b;
    /** @var \App\Models\Article  Se apaga en los tests. Sin faltante general (50 > 4), bajo el mínimo en A y en B. */
    protected $art_c;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->nueva_sucursal('zz Alerta A');
        $this->b = $this->nueva_sucursal('zz Alerta B');

        InventoryPerformance::where('user_id', $this->comercio()->id)->delete();

        $this->art_a = $this->nuevo_articulo('zz Alerta uno prendido', ['stock' => 3, 'stock_min' => 5, 'cost' => 10, 'status' => 'active']);
        $this->art_b = $this->nuevo_articulo('zz Alerta dos', ['stock' => -1, 'stock_min' => 4, 'cost' => 10, 'status' => 'active']);
        $this->art_c = $this->nuevo_articulo('zz Alerta tres', ['stock' => 50, 'stock_min' => 4, 'cost' => 10, 'status' => 'active']);

        $this->pivot($this->art_b, $this->a, 0, 2);
        $this->pivot($this->art_c, $this->a, 1, 3);
        $this->pivot($this->art_c, $this->b, 0, 5);
    }

    /** Fila de address_article (depósito del artículo con su mínimo propio). */
    protected function pivot($articulo, $address, $cantidad, $minimo)
    {
        DB::table('address_article')->insert([
            'article_id' => $articulo->id, 'address_id' => $address->id, 'amount' => $cantidad, 'stock_min' => $minimo,
        ]);
    }

    /** Apaga o prende la propiedad escribiendo directo en la tabla (no es lo que se prueba acá). */
    protected function poner_alerta($articulo, $valor)
    {
        DB::table('articles')->where('id', $articulo->id)->update(['alertar_stock_minimo' => $valor ? 1 : 0]);
    }

    /** Genera el reporte con el helper real, el mismo del job, y devuelve el InventoryPerformance. */
    protected function regenerar()
    {
        $reporte = (new InventoryPerformanceHelper($this->comercio()->id))->create();
        $this->assertNotNull($reporte, 'El helper no generó un reporte: el fixture no tiene artículos activos.');

        return $reporte->fresh();
    }

    /** Filas del pivot del reporte para los artículos dados, como [article_id|address_id|stock|min]. */
    protected function filas_del_reporte($reporte, array $articulos)
    {
        $ids = array_map(function ($a) { return $a->id; }, $articulos);

        return DB::table('article_inventory_performance')
            ->where('inventory_performance_id', $reporte->id)->whereIn('article_id', $ids)
            ->orderBy('article_id')->orderBy('address_id')->get()
            ->map(function ($f) {
                return $f->article_id.'|'.(is_null($f->address_id) ? 'null' : $f->address_id).'|'.(float) $f->stock_address.'|'.(float) $f->stock_min_address;
            })->all();
    }

    /** Listado paginado del mismo endpoint que usa la solapa y el aviso al iniciar. */
    protected function listado($params = [])
    {
        return $this->getJson('/api/inventory-performance/articles-stock-minimo?'.http_build_query($params));
    }

    /** Ids de artículo del listado (una entrada por fila, con repetidos si hay varias sucursales). */
    protected function ids_del_listado($params = [])
    {
        $params = array_merge(['search' => 'zz Alerta', 'per_page' => 200], $params);

        return collect($this->listado($params)->assertOk()->json('models.data'))->pluck('id')->sort()->values()->all();
    }

    /** Ids que baja el Excel, con el mismo query string que la solapa. */
    protected function ids_del_excel($query = '')
    {
        Excel::fake();
        $this->get('/articles-stock-minimo/excel?search=zz%20Alerta'.$query)->assertOk();
        $ids = null;
        Excel::assertDownloaded('articulos_stock_minimo'.date('d-m-y').'.xlsx', function (ArticleStockMinimoExport $export) use (&$ids) {
            $ids = $export->collection()->pluck('id')->sort()->values()->all();
            return true;
        });

        return $ids;
    }

    /** Siembra a mano un reporte viejo con filas de los tres artículos (como el que había antes del despliegue). */
    protected function reporte_viejo_con_los_tres()
    {
        $reporte = InventoryPerformance::create(['user_id' => $this->comercio()->id, 'stock_minimo' => 5, 'cantidad_articulos' => 3]);
        $filas = [
            [$this->art_a, null, 3, 5],
            [$this->art_b, null, -1, 4], [$this->art_b, $this->a->id, 0, 2],
            [$this->art_c, $this->a->id, 1, 3], [$this->art_c, $this->b->id, 0, 5],
        ];
        foreach ($filas as $f) {
            DB::table('article_inventory_performance')->insert([
                'article_id' => $f[0]->id, 'inventory_performance_id' => $reporte->id,
                'address_id' => $f[1], 'stock_address' => $f[2], 'stock_min_address' => $f[3],
            ]);
        }

        return $reporte;
    }

    /** Payload de alta del formulario del artículo (el mismo molde que el resto de la suite). */
    protected function payload_de_alta($extra = [])
    {
        return array_merge([
            'name' => 'zz Alerta alta '.uniqid(), 'cost' => 100, 'online' => 1, 'precio_pausado' => 0,
            'aplicar_iva' => 1, 'apply_provider_percentage_gain' => 0, 'status' => 'active', 'in_offer' => 0,
            'default_in_vender' => 0, 'cost_incluye_iva' => 0, 'iva_id' => 2,
            'price_types' => [], 'price_type_monedas' => [], 'tags' => [], 'addresses' => [],
        ], $extra);
    }

    /** Payload de edición: las columnas reales del artículo, SIN la clave nueva salvo que el test la pida. */
    protected function payload_de_edicion($articulo, $extra = [])
    {
        $payload = array_merge(Article::find($articulo->id)->getAttributes(), [
            'id' => $articulo->id, 'cost_incluye_iva' => 0, 'price_types' => [], 'price_type_monedas' => [], 'tags' => [],
        ]);
        unset($payload['alertar_stock_minimo']);

        return array_merge($payload, $extra);
    }

    /** `PUT api/inventory-performance/articles-stock-minimo/{article}` (el endpoint restringido de la alerta). */
    protected function editar_desde_alerta($articulo, $payload)
    {
        return $this->putJson('/api/inventory-performance/articles-stock-minimo/'.$articulo->id, $payload);
    }

    // ==========================================================================================
    //  CA1 — la propiedad y el formulario del artículo
    // ==========================================================================================

    /** T1: la columna existe, nace prendida y los artículos que ya había quedan prendidos. */
    public function test_T1_la_columna_existe_y_nace_prendida()
    {
        $this->assertTrue(Schema::hasColumn('articles', 'alertar_stock_minimo'), 'Falta la columna articles.alertar_stock_minimo (migración).');

        $nuevo = $this->nuevo_articulo('zz Alerta default', []);
        $this->assertSame(1, (int) DB::table('articles')->where('id', $nuevo->id)->value('alertar_stock_minimo'), 'Un artículo nuevo tiene que nacer con el aviso prendido.');

        $this->assertGreaterThan(0, DB::table('articles')->count());
        $this->assertSame(0, DB::table('articles')->where('alertar_stock_minimo', 0)->orWhereNull('alertar_stock_minimo')->count(), 'Ningún artículo existente puede quedar apagado ni null.');
    }

    /** T2: store y update respetan la clave; sin la clave (cliente viejo) no la pisan. Por los endpoints reales. */
    public function test_T2_store_y_update_respetan_la_clave_y_sin_clave_no_la_pisan()
    {
        // Alta sin la clave (SPA vieja): nace prendido.
        $id_sin_clave = $this->postJson('api/article', $this->payload_de_alta())->assertStatus(201)->json('model.id');
        $this->assertSame(1, (int) DB::table('articles')->where('id', $id_sin_clave)->value('alertar_stock_minimo'));

        // Alta con false: nace apagado.
        $id_apagado = $this->postJson('api/article', $this->payload_de_alta(['alertar_stock_minimo' => false]))->assertStatus(201)->json('model.id');
        $this->assertSame(0, (int) DB::table('articles')->where('id', $id_apagado)->value('alertar_stock_minimo'));

        // Alta con true: prendido.
        $id_prendido = $this->postJson('api/article', $this->payload_de_alta(['alertar_stock_minimo' => true]))->assertStatus(201)->json('model.id');
        $this->assertSame(1, (int) DB::table('articles')->where('id', $id_prendido)->value('alertar_stock_minimo'));

        // Edición SIN la clave sobre un artículo apagado: sigue apagado, y el resto se guarda igual.
        $apagado = Article::find($id_apagado);
        $this->putJson('api/article/'.$id_apagado, $this->payload_de_edicion($apagado, ['name' => 'zz Alerta renombrado']))->assertOk();
        $this->assertSame(0, (int) DB::table('articles')->where('id', $id_apagado)->value('alertar_stock_minimo'), 'Un guardado sin la clave no puede prender el aviso.');
        $this->assertSame('zz Alerta renombrado', DB::table('articles')->where('id', $id_apagado)->value('name'));

        // Edición CON la clave: se escribe, hacia los dos lados.
        $this->putJson('api/article/'.$id_apagado, $this->payload_de_edicion(Article::find($id_apagado), ['alertar_stock_minimo' => true]))->assertOk();
        $this->assertSame(1, (int) DB::table('articles')->where('id', $id_apagado)->value('alertar_stock_minimo'));
        $this->putJson('api/article/'.$id_apagado, $this->payload_de_edicion(Article::find($id_apagado), ['alertar_stock_minimo' => false]))->assertOk();
        $this->assertSame(0, (int) DB::table('articles')->where('id', $id_apagado)->value('alertar_stock_minimo'));

        // Edición sin la clave sobre un artículo prendido: sigue prendido.
        $this->putJson('api/article/'.$id_prendido, $this->payload_de_edicion(Article::find($id_prendido), ['name' => 'zz Alerta otro']))->assertOk();
        $this->assertSame(1, (int) DB::table('articles')->where('id', $id_prendido)->value('alertar_stock_minimo'));
    }

    /** T2b: la respuesta de show/store devuelve la propiedad (fullModel), para que el formulario la muestre. */
    public function test_T2b_la_ficha_devuelve_la_propiedad()
    {
        $id = $this->postJson('api/article', $this->payload_de_alta(['alertar_stock_minimo' => false]))->assertStatus(201)
            ->assertJsonPath('model.alertar_stock_minimo', false)->json('model.id');
        $this->getJson('api/article/'.$id)->assertOk()->assertJsonPath('model.alertar_stock_minimo', false);
    }

    // ==========================================================================================
    //  CA2 — el reporte y los lectores
    // ==========================================================================================

    /** T3: el reporte no alerta a los apagados pero los sigue contando en todo lo que no es alerta. */
    public function test_T3_el_reporte_no_alerta_a_los_apagados_pero_los_cuenta_en_lo_demas()
    {
        $todos = [$this->art_a, $this->art_b, $this->art_c];

        // Con todos prendidos el reporte alerta exactamente lo que dice la regla de siempre (equivalencia).
        $antes = $this->regenerar();
        $this->assertSame([
            $this->art_a->id.'|null|3|5',
            $this->art_b->id.'|null|-1|4',
            $this->art_b->id.'|'.$this->a->id.'|0|2',
            $this->art_c->id.'|'.$this->a->id.'|1|3',
            $this->art_c->id.'|'.$this->b->id.'|0|5',
        ], $this->filas_del_reporte($antes, $todos));

        // Se apagan B y C: sólo queda A.
        $this->poner_alerta($this->art_b, false);
        $this->poner_alerta($this->art_c, false);
        $despues = $this->regenerar();

        $this->assertSame([$this->art_a->id.'|null|3|5'], $this->filas_del_reporte($despues, $todos), 'El reporte alertó a un artículo apagado.');
        $this->assertSame((int) $antes->stock_minimo - 4, (int) $despues->stock_minimo, 'El contador stock_minimo debe bajar por las 4 filas de B y C.');

        // Lo que no es alerta sigue contando a los apagados.
        foreach (['cantidad_articulos', 'sin_stock', 'stock_negativo', 'stockeados', 'articulos_con_costos'] as $campo) {
            $this->assertEquals($antes->$campo, $despues->$campo, 'Apagar el aviso no puede cambiar «'.$campo.'».');
        }
        $this->assertEquals((float) $antes->valor_inventario_en_costos, (float) $despues->valor_inventario_en_costos, 0.01);
    }

    /** T4: un reporte viejo que todavía tiene filas de un apagado no las muestra en listado, chips, campana ni Excel. */
    public function test_T4_un_reporte_viejo_con_filas_de_un_apagado_no_las_muestra_en_listado_resumen_campana_ni_excel()
    {
        $this->reporte_viejo_con_los_tres();
        $this->assertCount(5, $this->ids_del_listado(), 'Precondición: con todo prendido el listado trae las 5 filas.');

        $this->poner_alerta($this->art_b, false);
        $this->poner_alerta($this->art_c, false);

        $res = $this->listado(['search' => 'zz Alerta', 'per_page' => 200])->assertOk();
        $this->assertSame([$this->art_a->id], $this->ids_del_listado());
        $this->assertSame(1, (int) $res->json('models.total'));
        $this->assertSame(1, (int) $res->json('summary.stock_minimo'), 'El resumen (chips) no puede contar a los apagados.');
        $this->assertSame(1, (int) $this->getJson('/api/inventory-performance')->assertOk()->json('models.0.stock_minimo'), 'La campana no puede contar a los apagados.');
        $this->assertSame([$this->art_a->id], $this->ids_del_excel());

        // Por sucursal también: A y B ya no ven nada de C ni de B.
        $this->assertSame([], $this->ids_del_listado(['address_id' => $this->a->id]));
        $this->assertSame([], $this->ids_del_listado(['address_id' => $this->b->id]));
    }

    /** T4b: «solo_apagados» es sólo para listar: el Excel, la campana y el resumen normal siguen sin apagados. */
    public function test_T4b_solo_apagados_no_cambia_el_excel_ni_la_campana()
    {
        $this->reporte_viejo_con_los_tres();
        $this->poner_alerta($this->art_b, false);

        $this->assertSame([$this->art_a->id, $this->art_c->id, $this->art_c->id], $this->ids_del_excel(), 'Precondición: el Excel normal.');
        $this->assertSame([$this->art_a->id, $this->art_c->id, $this->art_c->id], $this->ids_del_excel('&solo_apagados=1'), 'El Excel siempre excluye apagados, aunque le manden solo_apagados.');
        $this->assertSame(3, (int) $this->getJson('/api/inventory-performance?solo_apagados=1')->assertOk()->json('models.0.stock_minimo'));
        $this->assertSame(3, (int) $this->listado(['search' => 'zz Alerta'])->assertOk()->json('summary.stock_minimo'));
    }

    // ==========================================================================================
    //  CA4 — «Ver los que no avisan»
    // ==========================================================================================

    /** T5: lista en vivo con el recorte de sucursal, sin otras empresas, paginada y con la misma forma de fila. */
    public function test_T5_ver_los_que_no_avisan_lista_en_vivo_con_el_recorte_de_sucursal_y_sin_otras_empresas()
    {
        $this->poner_alerta($this->art_b, false);
        $this->poner_alerta($this->art_c, false);
        // Un apagado de otra empresa no se mezcla.
        $ajeno = $this->nuevo_articulo('zz Alerta ajeno apagado', ['user_id' => $this->otro_comercio()->id, 'stock' => 1, 'stock_min' => 5, 'status' => 'active']);
        $this->poner_alerta($ajeno, false);
        // No hay ningún reporte: la lista de apagados sale de la base en vivo, no del reporte.
        $this->assertSame(0, InventoryPerformance::where('user_id', $this->comercio()->id)->count());

        $res = $this->listado(['solo_apagados' => 1, 'search' => 'zz Alerta', 'per_page' => 200])->assertOk();
        $this->assertSame([$this->art_b->id, $this->art_c->id], collect($res->json('models.data'))->pluck('id')->sort()->values()->all());
        foreach ($res->json('models.data') as $fila) {
            $this->assertFalse((bool) $fila['alertar_stock_minimo'], 'Cada fila de «no avisan» trae la propiedad en false.');
            $this->assertArrayHasKey('pivot', $fila, 'Misma forma de fila que el reporte: con pivot.');
            $this->assertNull($fila['pivot']['address_id']);
        }

        // Con una sucursal elegida trae el mínimo de ESA sucursal, y sólo los apagados que tienen depósito ahí.
        $res = $this->listado(['solo_apagados' => 1, 'search' => 'zz Alerta', 'address_id' => $this->a->id])->assertOk();
        $this->assertSame([$this->art_b->id, $this->art_c->id], collect($res->json('models.data'))->pluck('id')->sort()->values()->all());
        $fila_b = collect($res->json('models.data'))->firstWhere('id', $this->art_b->id);
        $this->assertEquals($this->a->id, $fila_b['pivot']['address_id']);
        $this->assertEquals(2, $fila_b['pivot']['stock_min_address']);
        $this->assertEquals(0, $fila_b['pivot']['stock_address']);
        $res = $this->listado(['solo_apagados' => 1, 'search' => 'zz Alerta', 'address_id' => $this->b->id])->assertOk();
        $this->assertSame([$this->art_c->id], collect($res->json('models.data'))->pluck('id')->all());

        // Paginado: dos páginas de una fila.
        $pagina = $this->listado(['solo_apagados' => 1, 'search' => 'zz Alerta', 'per_page' => 1, 'page' => 2])->assertOk();
        $this->assertSame(2, (int) $pagina->json('models.total'));
        $this->assertCount(1, $pagina->json('models.data'));
        $this->assertSame(2, (int) $pagina->json('models.current_page'));

        // Un empleado restringido a la sucursal B sólo ve lo apagado de B.
        $persona = $this->nuevo_empleado('zz Alerta restringido', $this->b->id);
        $slug = PermissionEmpresa::unguarded(function () { return PermissionEmpresa::firstOrCreate(['slug' => 'article.stock_only_sucursal'], ['name' => 'Ver solo su sucursal']); });
        $persona->permissions()->attach($slug->id);
        $this->app['auth']->forgetGuards();
        $this->actingAs($persona->fresh(), 'web');
        $res = $this->listado(['solo_apagados' => 1, 'search' => 'zz Alerta'])->assertOk();
        $this->assertSame([$this->art_c->id], collect($res->json('models.data'))->pluck('id')->all());
        $this->listado(['solo_apagados' => 1, 'address_id' => $this->a->id])->assertForbidden();

        // Otra empresa no ve los apagados de ésta (sólo los suyos).
        $this->app['auth']->forgetGuards();
        $this->actingAs(\App\Models\User::find($ajeno->user_id), 'web');
        $this->assertSame([$ajeno->id], collect($this->listado(['solo_apagados' => 1, 'search' => 'zz Alerta'])->assertOk()->json('models.data'))->pluck('id')->all());
    }

    /** T6: reactivar un artículo que el reporte omitió lo devuelve a la lista sin regenerar, sin duplicar, y sobrevive a regenerar. */
    public function test_T6_reactivar_un_articulo_que_el_reporte_omitio_lo_devuelve_a_la_lista_sin_duplicar()
    {
        $this->poner_alerta($this->art_b, false);
        $this->regenerar();
        $this->assertNotContains($this->art_b->id, $this->ids_del_listado(), 'Precondición: el reporte omitió a B.');

        $res = $this->editar_desde_alerta($this->art_b, ['alertar_stock_minimo' => true])->assertOk();
        $this->assertTrue((bool) $res->json('en_alerta'));
        $this->assertSame(1, (int) DB::table('articles')->where('id', $this->art_b->id)->value('alertar_stock_minimo'));

        // Aparece en el acto, una vez por fila: la general y la de la sucursal A.
        $ids = $this->ids_del_listado();
        $this->assertSame(2, count(array_keys($ids, $this->art_b->id)), 'B tiene que estar una vez en general y una vez en A, sin duplicar.');

        // Un segundo «prender» no duplica.
        $this->editar_desde_alerta($this->art_b, ['alertar_stock_minimo' => true])->assertOk();
        $this->assertSame(2, count(array_keys($this->ids_del_listado(), $this->art_b->id)));

        // Después de regenerar con el helper real sigue estando, igual de a una.
        $this->regenerar();
        $this->assertSame(2, count(array_keys($this->ids_del_listado(), $this->art_b->id)));

        // Si no está bajo el mínimo no aparece: C apagado, sin faltante general y sin sucursal bajo mínimo tras subir el stock.
        DB::table('address_article')->where('article_id', $this->art_c->id)->update(['amount' => 99]);
        $this->poner_alerta($this->art_c, false);
        $this->regenerar();
        $res = $this->editar_desde_alerta($this->art_c, ['alertar_stock_minimo' => true])->assertOk();
        $this->assertFalse((bool) $res->json('en_alerta'));
        $this->assertNotContains($this->art_c->id, $this->ids_del_listado());
        $this->assertSame(1, (int) DB::table('articles')->where('id', $this->art_c->id)->value('alertar_stock_minimo'), 'Quedó prendido aunque no esté en alerta.');
    }

    /**
     * T7: carrera con la generación del reporte, medida por lo observable. El helper del job se parte en
     * sus dos pasos reales (recorrer el catálogo y publicar) con la edición en el medio y el candado de
     * generación tomado, como pasa en producción. El reporte publicado tiene que reflejar la edición.
     */
    public function test_T7_reactivar_o_apagar_mientras_el_reporte_se_genera_se_aplica_al_reporte_nuevo()
    {
        $owner_id = $this->comercio()->id;
        $candado = InventoryPerformanceHelper::llave_generando($owner_id);

        // (a) Se REACTIVA mientras el job recorre: el recorrido ya lo omitió, el reporte publicado igual lo tiene.
        $this->poner_alerta($this->art_b, false);
        $this->regenerar();
        $this->assertTrue(Cache::add($candado, true, now()->addMinutes(60)));
        $helper = new InventoryPerformanceHelper($owner_id);
        $helper->procesar_articulos();
        $this->editar_desde_alerta($this->art_b, ['alertar_stock_minimo' => true])->assertOk();
        $helper->promocion_vinotecas();
        $helper->crear_inventory_performance();
        Cache::forget($candado);
        $this->assertSame(2, count(array_keys($this->ids_del_listado(), $this->art_b->id)), 'El reporte publicado perdió la reactivación hecha durante la generación.');

        // (b) Se APAGA mientras el job recorre: el recorrido ya lo incluyó, el reporte publicado no lo muestra.
        $this->assertTrue(Cache::add($candado, true, now()->addMinutes(60)));
        $helper = new InventoryPerformanceHelper($owner_id);
        $helper->procesar_articulos();
        $this->editar_desde_alerta($this->art_a, ['alertar_stock_minimo' => false])->assertOk();
        $helper->promocion_vinotecas();
        $helper->crear_inventory_performance();
        Cache::forget($candado);
        $this->assertNotContains($this->art_a->id, $this->ids_del_listado(), 'El reporte publicado volvió a mostrar un apagado durante la generación.');

        // (c) Se CAMBIA el mínimo mientras el job recorre: A (stock 3) tenía mínimo 5; pasa a 1, sale.
        $this->editar_desde_alerta($this->art_a, ['alertar_stock_minimo' => true, 'stock_min' => 5])->assertOk();
        $this->assertContains($this->art_a->id, $this->ids_del_listado());
        $this->assertTrue(Cache::add($candado, true, now()->addMinutes(60)));
        $helper = new InventoryPerformanceHelper($owner_id);
        $helper->procesar_articulos();
        $this->editar_desde_alerta($this->art_a, ['stock_min' => 1, 'address_id' => null])->assertOk();
        $helper->promocion_vinotecas();
        $helper->crear_inventory_performance();
        Cache::forget($candado);
        $this->assertNotContains($this->art_a->id, $this->ids_del_listado(), 'El reporte publicado volvió al mínimo viejo.');
        $this->assertSame(1, (int) DB::table('articles')->where('id', $this->art_a->id)->value('stock_min'));
    }
}
