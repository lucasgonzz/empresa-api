<?php
namespace Tests\Feature\StockMinimoAlertas;

use App\Exports\ArticleStockMinimoExport;
use App\Http\Controllers\Helpers\inventoryPerformance\InventoryPerformanceHelper;
use App\Models\InventoryPerformance;
use App\Models\PermissionEmpresa;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Feature\Sucursales\SucursalesTestCase;

/**
 * Misión stock-minimo-alertas-e-import (cliente 17): edición EN LÍNEA desde la solapa de stock mínimo
 * (`PUT api/inventory-performance/articles-stock-minimo/{article}`): apagar/prender «Avisar» y cambiar
 * el stock mínimo que la alerta está usando. Incluye autorización y aislamiento entre empresas.
 *
 * EN ROJO a propósito (commit «test: …»), sin tocar después. El contrato que se mide es el de la API:
 *  - payload: `alertar_stock_minimo` (bool, opcional), `stock_min` (entero >= 0 o null; clave ausente =
 *    no se toca), `address_id` (null = mínimo general `articles.stock_min`; número = mínimo de esa
 *    sucursal `address_article.stock_min`). Es el ORIGEN explícito del mínimo que se edita.
 *  - respuesta 200: `{ model, en_alerta }`.
 * Lo guardado se lee DIRECTO de las tablas. No se fija el diseño interno.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promoción de constructor, readonly, enum ni #[...].
 */
class Edicion_desde_la_alerta_Test extends SucursalesTestCase
{
    /** @var \App\Models\Address */
    protected $a;
    /** @var \App\Models\Address */
    protected $b;
    /** @var \App\Models\Article  General: stock 3, mínimo 5 (alerta general). Sin depósitos. */
    protected $general;
    /** @var \App\Models\Article  General sano (stock 999 > 20) y dos sucursales bajo su propio mínimo: A (2 <= 5) y B (1 <= 3). */
    protected $reparto;
    /** @var \App\Models\Article  Un tercer artículo en alerta general, para contar listas de varios. */
    protected $otro;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->nueva_sucursal('zz Edita A');
        $this->b = $this->nueva_sucursal('zz Edita B');

        InventoryPerformance::where('user_id', $this->comercio()->id)->delete();

        $this->general = $this->nuevo_articulo('zz Edita general', ['stock' => 3, 'stock_min' => 5, 'cost' => 10, 'status' => 'active']);
        $this->reparto = $this->nuevo_articulo('zz Edita reparto', ['stock' => 999, 'stock_min' => 20, 'cost' => 10, 'status' => 'active']);
        $this->otro = $this->nuevo_articulo('zz Edita otro', ['stock' => 1, 'stock_min' => 2, 'cost' => 10, 'status' => 'active']);

        DB::table('address_article')->insert(['article_id' => $this->reparto->id, 'address_id' => $this->a->id, 'amount' => 2, 'stock_min' => 5]);
        DB::table('address_article')->insert(['article_id' => $this->reparto->id, 'address_id' => $this->b->id, 'amount' => 1, 'stock_min' => 3]);

        // El reporte sembrado es el que generaría el helper real para estos tres artículos.
        $reporte = InventoryPerformance::create(['user_id' => $this->comercio()->id, 'stock_minimo' => 4, 'cantidad_articulos' => 3]);
        foreach ([
            [$this->general, null, 3, 5], [$this->otro, null, 1, 2],
            [$this->reparto, $this->a->id, 2, 5], [$this->reparto, $this->b->id, 1, 3],
        ] as $f) {
            DB::table('article_inventory_performance')->insert([
                'article_id' => $f[0]->id, 'inventory_performance_id' => $reporte->id,
                'address_id' => $f[1], 'stock_address' => $f[2], 'stock_min_address' => $f[3],
            ]);
        }
    }

    protected function editar($articulo, $payload)
    {
        return $this->putJson('/api/inventory-performance/articles-stock-minimo/'.(is_object($articulo) ? $articulo->id : $articulo), $payload);
    }

    protected function listado($params = [])
    {
        return $this->getJson('/api/inventory-performance/articles-stock-minimo?'.http_build_query(array_merge(['search' => 'zz Edita', 'per_page' => 200], $params)));
    }

    /** Filas del listado como ['<article_id>|<address_id o null>'] ordenadas. */
    protected function filas($params = [])
    {
        return collect($this->listado($params)->assertOk()->json('models.data'))->map(function ($f) {
            return $f['id'].'|'.(is_null($f['pivot']['address_id']) ? 'null' : $f['pivot']['address_id']);
        })->sort()->values()->all();
    }

    protected function ids_del_excel()
    {
        Excel::fake();
        $this->get('/articles-stock-minimo/excel?search=zz%20Edita')->assertOk();
        $ids = null;
        Excel::assertDownloaded('articulos_stock_minimo'.date('d-m-y').'.xlsx', function (ArticleStockMinimoExport $export) use (&$ids) {
            $ids = $export->collection()->pluck('id')->sort()->values()->all();
            return true;
        });

        return $ids;
    }

    protected function articulo_crudo($articulo)
    {
        return (array) DB::table('articles')->where('id', $articulo->id)->first();
    }

    protected function pivots_crudos($articulo)
    {
        return DB::table('address_article')->where('article_id', $articulo->id)->orderBy('address_id')->get()->map(function ($f) { return (array) $f; })->all();
    }

    /** Un empleado del dueño con los permisos dados (slugs). */
    protected function empleado_con($address_id, array $slugs)
    {
        $persona = $this->nuevo_empleado('zz Edita empleado', $address_id);
        foreach ($slugs as $slug) {
            $permiso = PermissionEmpresa::unguarded(function () use ($slug) { return PermissionEmpresa::firstOrCreate(['slug' => $slug], ['name' => $slug]); });
            $persona->permissions()->attach($permiso->id);
        }
        $this->app['auth']->forgetGuards();
        $this->actingAs($persona->fresh(), 'web');

        return $persona;
    }

    // ==========================================================================================
    //  CA2 — apagar saca de la lista al instante
    // ==========================================================================================

    /** T8: apagar saca al artículo de listado, chips, campana y Excel en el mismo momento, y no vuelve al regenerar. */
    public function test_T8_apagar_saca_de_la_lista_al_instante_y_no_vuelve_al_regenerar()
    {
        $this->assertCount(4, $this->filas(), 'Precondición: 4 filas de alerta.');
        $this->assertSame(4, (int) $this->getJson('/api/inventory-performance')->json('models.0.stock_minimo'));

        $res = $this->editar($this->reparto, ['alertar_stock_minimo' => false])->assertOk();
        $this->assertFalse((bool) $res->json('en_alerta'));
        $this->assertNotNull($res->json('model.id'), 'La respuesta trae el modelo completo (fullModel).');
        $this->assertSame(0, (int) DB::table('articles')->where('id', $this->reparto->id)->value('alertar_stock_minimo'));

        $this->assertSame([$this->general->id.'|null', $this->otro->id.'|null'], $this->filas());
        $this->assertSame(2, (int) $this->listado()->json('models.total'));
        $this->assertSame(2, (int) $this->listado()->json('summary.stock_minimo'));
        $this->assertSame(2, (int) $this->getJson('/api/inventory-performance')->json('models.0.stock_minimo'), 'La campana no se actualizó.');
        $this->assertSame([$this->general->id, $this->otro->id], $this->ids_del_excel());
        // El resto del artículo no se tocó: el mínimo sigue donde estaba.
        $this->assertEquals(20, DB::table('articles')->where('id', $this->reparto->id)->value('stock_min'));

        // Se regenera con el helper real: sigue sin estar.
        (new InventoryPerformanceHelper($this->comercio()->id))->create();
        $this->assertNotContains($this->reparto->id.'|'.$this->a->id, $this->filas());
        $this->assertNotContains($this->reparto->id.'|'.$this->b->id, $this->filas());
        $this->assertContains($this->general->id.'|null', $this->filas());
    }

    // ==========================================================================================
    //  CA3 — cambiar el mínimo que la alerta usa
    // ==========================================================================================

    /** T9: el mínimo general actualiza la lista y los chips; null lo deja en blanco; nada más se mueve. */
    public function test_T9_cambiar_el_minimo_general_actualiza_la_lista_y_los_chips()
    {
        $pivots = $this->pivots_crudos($this->reparto);

        // 5 -> 2 con stock 3: deja de estar bajo el mínimo y sale.
        $res = $this->editar($this->general, ['stock_min' => 2, 'address_id' => null])->assertOk();
        $this->assertFalse((bool) $res->json('en_alerta'));
        $this->assertEquals(2, DB::table('articles')->where('id', $this->general->id)->value('stock_min'));
        $this->assertNotContains($this->general->id.'|null', $this->filas());
        $this->assertSame(3, (int) $this->listado()->json('summary.stock_minimo'), 'El chip tiene que bajar de 4 a 3.');
        $this->assertSame(3, (int) $this->getJson('/api/inventory-performance')->json('models.0.stock_minimo'));

        // 2 -> 10: vuelve, con el stock de hoy y el mínimo nuevo.
        $res = $this->editar($this->general, ['stock_min' => 10, 'address_id' => null])->assertOk();
        $this->assertTrue((bool) $res->json('en_alerta'));
        $this->assertContains($this->general->id.'|null', $this->filas());
        $fila = collect($this->listado(['search' => 'zz Edita general'])->json('models.data'))->first();
        $this->assertEquals(3, $fila['stock']);
        $this->assertEquals(10, $fila['stock_min']);
        $this->assertSame(4, (int) $this->listado()->json('summary.stock_minimo'));

        // null explícito: en blanco, y sale (sin mínimo no hay alerta).
        $this->editar($this->general, ['stock_min' => null, 'address_id' => null])->assertOk();
        $this->assertNull(DB::table('articles')->where('id', $this->general->id)->value('stock_min'));
        $this->assertNotContains($this->general->id.'|null', $this->filas());

        // 0 es un mínimo válido (stock 3 > 0: no alerta) y no es lo mismo que en blanco.
        $this->editar($this->general, ['stock_min' => 0, 'address_id' => null])->assertOk();
        $this->assertSame(0, (int) DB::table('articles')->where('id', $this->general->id)->value('stock_min'));
        $this->assertNotNull(DB::table('articles')->where('id', $this->general->id)->value('stock_min'));

        // Los depósitos y el resto de los artículos quedaron como estaban; la propiedad también.
        $this->assertSame($pivots, $this->pivots_crudos($this->reparto));
        $this->assertSame(1, (int) DB::table('articles')->where('id', $this->general->id)->value('alertar_stock_minimo'));
        $this->assertEquals(20, DB::table('articles')->where('id', $this->reparto->id)->value('stock_min'));
    }

    /** T10: el mínimo de una sucursal sólo toca address_article de ESA sucursal (no el general ni las otras). */
    public function test_T10_cambiar_el_minimo_de_una_sucursal_no_toca_el_general_ni_otras_sucursales()
    {
        $this->assertContains($this->reparto->id.'|'.$this->a->id, $this->filas());

        // A: stock 2, mínimo 5 -> 1: ya no está bajo el mínimo (1 < 2) y sale; B queda.
        $res = $this->editar($this->reparto, ['stock_min' => 1, 'address_id' => $this->a->id])->assertOk();
        // El artículo sigue en alerta por la fila de la sucursal B, aunque A haya salido.
        $this->assertTrue((bool) $res->json('en_alerta'));
        $this->assertEquals(1, DB::table('address_article')->where('article_id', $this->reparto->id)->where('address_id', $this->a->id)->value('stock_min'));
        $this->assertEquals(3, DB::table('address_article')->where('article_id', $this->reparto->id)->where('address_id', $this->b->id)->value('stock_min'));
        $this->assertEquals(20, DB::table('articles')->where('id', $this->reparto->id)->value('stock_min'), 'El mínimo general no se toca al editar el de una sucursal.');
        $this->assertEquals(999, DB::table('articles')->where('id', $this->reparto->id)->value('stock'));
        $this->assertNotContains($this->reparto->id.'|'.$this->a->id, $this->filas());
        $this->assertContains($this->reparto->id.'|'.$this->b->id, $this->filas());
        $this->assertSame([], $this->filas(['address_id' => $this->a->id]));
        $this->assertCount(1, $this->filas(['address_id' => $this->b->id]));

        // Vuelve a subir: la fila reaparece con el stock de la sucursal, no el global.
        $this->editar($this->reparto, ['stock_min' => 8, 'address_id' => $this->a->id])->assertOk();
        $fila = collect($this->listado(['address_id' => $this->a->id])->json('models.data'))->first();
        $this->assertEquals(2, $fila['stock']);
        $this->assertEquals(8, $fila['stock_min']);

        // La edición de la sucursal en blanco la saca de la alerta (null explícito) sin tocar nada más.
        $this->editar($this->reparto, ['stock_min' => null, 'address_id' => $this->a->id])->assertOk();
        $this->assertNull(DB::table('address_article')->where('article_id', $this->reparto->id)->where('address_id', $this->a->id)->value('stock_min'));
        $this->assertEquals(2, DB::table('address_article')->where('article_id', $this->reparto->id)->where('address_id', $this->a->id)->value('amount'));
        $this->assertNotContains($this->reparto->id.'|'.$this->a->id, $this->filas());
    }

    /** T13: el guardado en línea no modifica otros campos del artículo ni sus depósitos. */
    public function test_T13_el_guardado_en_linea_no_modifica_otros_campos_del_articulo()
    {
        foreach ([[$this->general, ['stock_min' => 9, 'address_id' => null]], [$this->general, ['alertar_stock_minimo' => false]], [$this->reparto, ['stock_min' => 7, 'address_id' => $this->b->id]]] as $caso) {
            $antes = $this->articulo_crudo($caso[0]);
            $pivots_antes = $this->pivots_crudos($caso[0]);
            $this->editar($caso[0], $caso[1])->assertOk();
            $despues = $this->articulo_crudo($caso[0]);

            foreach (['stock_min', 'alertar_stock_minimo', 'updated_at'] as $permitido) {
                unset($antes[$permitido], $despues[$permitido]);
            }
            $this->assertSame($antes, $despues, 'El guardado en línea modificó campos que no son el mínimo ni «Avisar».');
            if (!array_key_exists('address_id', $caso[1]) || is_null($caso[1]['address_id'])) {
                $this->assertSame($pivots_antes, $this->pivots_crudos($caso[0]), 'Editar el general o «Avisar» no puede tocar los depósitos.');
            }
        }
        $this->assertEquals(9, DB::table('articles')->where('id', $this->general->id)->value('stock_min'), 'Apagar «Avisar» no puede pisar el mínimo.');
    }

    // ==========================================================================================
    //  CA8 — autorización y aislamiento
    // ==========================================================================================

    /** T11: sin permiso, restringido a una sucursal y sucursal ajena; el admin puede todo. Los 403 no escriben. */
    public function test_T11_autorizacion_sin_permiso_restringido_y_sucursal_ajena()
    {
        $base = [$this->articulo_crudo($this->general), $this->articulo_crudo($this->reparto), $this->pivots_crudos($this->reparto)];
        $sin_cambios = function () use ($base) {
            $this->assertSame($base[0], $this->articulo_crudo($this->general));
            $this->assertSame($base[1], $this->articulo_crudo($this->reparto));
            $this->assertSame($base[2], $this->pivots_crudos($this->reparto));
        };

        // Sin article.stock_min_max: 403 en todo.
        $this->empleado_con($this->a->id, []);
        $this->editar($this->general, ['stock_min' => 1, 'address_id' => null])->assertForbidden();
        $this->editar($this->general, ['alertar_stock_minimo' => false])->assertForbidden();
        $this->editar($this->reparto, ['stock_min' => 1, 'address_id' => $this->a->id])->assertForbidden();
        $sin_cambios();

        // Sólo ver su sucursal + permiso de mínimos: puede el mínimo de A, nada más.
        $this->empleado_con($this->a->id, ['article.stock_min_max', 'article.stock_only_sucursal']);
        $this->editar($this->reparto, ['stock_min' => 1, 'address_id' => $this->b->id])->assertForbidden();
        $this->editar($this->reparto, ['stock_min' => 1, 'address_id' => null])->assertForbidden();
        $this->editar($this->general, ['stock_min' => 1, 'address_id' => null])->assertForbidden();
        $this->editar($this->reparto, ['alertar_stock_minimo' => false])->assertForbidden();
        $sin_cambios();
        $this->editar($this->reparto, ['stock_min' => 1, 'address_id' => $this->a->id])->assertOk();
        $this->assertEquals(1, DB::table('address_article')->where('article_id', $this->reparto->id)->where('address_id', $this->a->id)->value('stock_min'));
        $this->assertEquals(3, DB::table('address_article')->where('article_id', $this->reparto->id)->where('address_id', $this->b->id)->value('stock_min'));

        // Con permiso de mínimos y sin restricción de sucursal: puede general, sucursal y «Avisar».
        $this->empleado_con($this->a->id, ['article.stock_min_max']);
        $this->editar($this->general, ['stock_min' => 4, 'address_id' => null])->assertOk();
        $this->editar($this->reparto, ['stock_min' => 6, 'address_id' => $this->b->id])->assertOk();
        $this->editar($this->otro, ['alertar_stock_minimo' => false])->assertOk();

        // Admin (admin_access) sin permisos sueltos: todo.
        $admin = $this->nuevo_empleado('zz Edita admin', $this->a->id);
        $admin->admin_access = 1;
        $admin->save();
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin->fresh(), 'web');
        $this->editar($this->general, ['stock_min' => 5, 'address_id' => null])->assertOk();
        $this->editar($this->otro, ['alertar_stock_minimo' => true])->assertOk();
        $this->editar($this->reparto, ['stock_min' => 5, 'address_id' => $this->a->id])->assertOk();
    }

    /** T12: aislamiento entre empresas: artículo ajeno 404 sin cambios; sucursal ajena 403; sin sesión 401. */
    public function test_T12_aislamiento_por_empresa_articulo_y_sucursal_de_otra_empresa()
    {
        $ajena = $this->otro_comercio();
        $sucursal_ajena = $this->nueva_sucursal('zz Edita sucursal ajena', ['user_id' => $ajena->id]);
        $articulo_ajeno = $this->nuevo_articulo('zz Edita articulo ajeno', ['user_id' => $ajena->id, 'stock' => 1, 'stock_min' => 5, 'status' => 'active']);
        $antes_ajeno = $this->articulo_crudo($articulo_ajeno);
        $antes_propio = $this->articulo_crudo($this->general);

        // El dueño NO puede tocar el artículo de otra empresa, y responde como un id inexistente (404).
        $this->editar($articulo_ajeno, ['stock_min' => 1, 'address_id' => null])->assertNotFound();
        $this->editar($articulo_ajeno, ['alertar_stock_minimo' => false])->assertNotFound();
        $this->editar(999999999, ['alertar_stock_minimo' => false])->assertNotFound();
        $this->assertSame($antes_ajeno, $this->articulo_crudo($articulo_ajeno));

        // Una sucursal de otra empresa para un artículo propio: 403 y nada cambia.
        $this->editar($this->general, ['stock_min' => 1, 'address_id' => $sucursal_ajena->id])->assertForbidden();
        $this->assertSame($antes_propio, $this->articulo_crudo($this->general));
        $this->assertSame(0, DB::table('address_article')->where('address_id', $sucursal_ajena->id)->count());

        // La otra empresa, a su vez, no puede tocar nada de ésta.
        $this->app['auth']->forgetGuards();
        $this->actingAs($ajena, 'web');
        $this->editar($this->general, ['stock_min' => 1, 'address_id' => null])->assertNotFound();
        $this->editar($this->reparto, ['alertar_stock_minimo' => false])->assertNotFound();
        $this->assertSame($antes_propio, $this->articulo_crudo($this->general));
        $this->assertSame(1, (int) DB::table('articles')->where('id', $this->reparto->id)->value('alertar_stock_minimo'));

        // «Ver los que no avisan» de la otra empresa no filtra datos de ésta.
        $this->editar($articulo_ajeno, ['alertar_stock_minimo' => false])->assertOk();
        $apagados = collect($this->listado(['solo_apagados' => 1])->assertOk()->json('models.data'))->pluck('id')->all();
        $this->assertSame([$articulo_ajeno->id], $apagados);

        // Sin sesión: 401 y sin cambios.
        $this->app['auth']->forgetGuards();
        $this->putJson('/api/inventory-performance/articles-stock-minimo/'.$this->general->id, ['stock_min' => 1, 'address_id' => null])->assertUnauthorized();
        $this->assertSame($antes_propio, $this->articulo_crudo($this->general));
    }

    // ==========================================================================================
    //  CA9 — valores inválidos
    // ==========================================================================================

    /** T14: valores inválidos responden 422 y no escriben nada. */
    public function test_T14_valores_invalidos_responden_422_y_no_escriben()
    {
        $antes = [$this->articulo_crudo($this->general), $this->pivots_crudos($this->reparto), $this->articulo_crudo($this->reparto)];

        $invalidos = [
            ['stock_min' => -1, 'address_id' => null],
            ['stock_min' => 'abc', 'address_id' => null],
            ['stock_min' => 1.5, 'address_id' => null],
            ['stock_min' => '1,5', 'address_id' => null],
            ['stock_min' => 3, 'address_id' => 'x'],
            ['stock_min' => 3, 'address_id' => 0],
            ['alertar_stock_minimo' => 'quizás'],
            ['alertar_stock_minimo' => ['a']],
        ];
        foreach ($invalidos as $payload) {
            $this->editar($this->general, $payload)->assertStatus(422);
            $this->editar($this->reparto, array_merge($payload, ['address_id' => isset($payload['address_id']) ? $payload['address_id'] : $this->a->id]))->assertStatus(422);
        }

        $this->assertSame($antes[0], $this->articulo_crudo($this->general));
        $this->assertSame($antes[1], $this->pivots_crudos($this->reparto));
        $this->assertSame($antes[2], $this->articulo_crudo($this->reparto));

        // Las formas válidas equivalentes sí pasan: entero en texto y booleano en texto.
        $this->editar($this->general, ['stock_min' => '4', 'address_id' => null])->assertOk();
        $this->assertEquals(4, DB::table('articles')->where('id', $this->general->id)->value('stock_min'));
        $this->editar($this->general, ['alertar_stock_minimo' => '0'])->assertOk();
        $this->assertSame(0, (int) DB::table('articles')->where('id', $this->general->id)->value('alertar_stock_minimo'));
    }
}
