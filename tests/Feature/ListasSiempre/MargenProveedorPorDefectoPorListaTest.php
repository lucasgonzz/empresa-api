<?php

namespace Tests\Feature\ListasSiempre;

use App\Models\Article;
use App\Models\PermissionEmpresa;
use App\Models\PriceType;
use App\Models\Provider;
use Illuminate\Support\Facades\Queue;

class MargenProveedorPorDefectoPorListaTest extends ListasSiempreTestCase
{
    /** El alta y el PUT de listas guardan la preferencia independientemente, incluso Precio final. */
    public function test_configuracion_independiente_y_compatibilidad(): void
    {
        Queue::fake();
        [$owner, $final] = $this->con_precio_final($this->dueno_nuevo());
        $this->actingAs($owner, 'web');

        // Las listas anteriores y las altas que no envían el campo nacen apagadas.
        $this->assertFalse($final->fresh()->default_use_provider_margin);
        $response = $this->postJson('api/price-type', $this->list_payload('Mayorista', 30))
            ->assertCreated()
            ->assertJsonPath('model.default_use_provider_margin', false);
        $wholesale = PriceType::findOrFail($response->json('model.id'));

        $response = $this->postJson('api/price-type', array_merge($this->list_payload('Distribuidor', 40), [
            'default_use_provider_margin' => true,
        ]))->assertCreated()->assertJsonPath('model.default_use_provider_margin', true);
        $distributor = PriceType::findOrFail($response->json('model.id'));

        $this->put_list($final, ['default_use_provider_margin' => '1'])
            ->assertOk()->assertJsonPath('model.default_use_provider_margin', true);
        foreach ([[], ['default_use_provider_margin' => null], ['default_use_provider_margin' => 'inválido']] as $fields) {
            $this->put_list($final, $fields)->assertOk()->assertJsonPath('model.default_use_provider_margin', true);
        }

        $models = collect($this->getJson('api/price-type')->assertOk()->json('models'))->keyBy('id');
        $this->assertTrue($models[$final->id]['default_use_provider_margin']);
        $this->assertFalse($models[$wholesale->id]['default_use_provider_margin']);
        $this->assertTrue($models[$distributor->id]['default_use_provider_margin']);

        $this->put_list($final, ['default_use_provider_margin' => 0])
            ->assertOk()->assertJsonPath('model.default_use_provider_margin', false);
        $this->assertFalse($final->fresh()->default_use_provider_margin);
        $this->assertTrue($distributor->fresh()->default_use_provider_margin);
        $this->assertFalse($wholesale->fresh()->default_use_provider_margin);
    }

    /** El permiso ABM y el de nueva lista en la ficha operan sobre el dueño autenticado. */
    public function test_acceso_dueno_empleado_y_aislamiento(): void
    {
        Queue::fake();
        [$owner, $final] = $this->con_precio_final($this->dueno_nuevo());
        $foreign = $this->otra_lista($this->dueno_nuevo('otro-comercio'), 'Ajena');
        $this->actingAs($owner, 'web');

        $this->put_list($foreign, ['default_use_provider_margin' => true, 'name' => 'Cambio ajeno'])
            ->assertNotFound();
        $this->assertFalse($foreign->fresh()->default_use_provider_margin);
        $this->assertSame('Ajena', $foreign->fresh()->name);
        $ids = collect($this->getJson('api/price-type')->assertOk()->json('models'))->pluck('id');
        $this->assertFalse($ids->contains($foreign->id));

        $employee = $this->dueno_nuevo('empleado', ['owner_id' => $owner->id, 'admin_access' => 0]);
        // Sanctum cachea la identidad entre requests del mismo test; simular otra sesión.
        $this->app['auth']->forgetGuards();
        $this->actingAs($employee, 'web');
        $this->put_list($final, ['default_use_provider_margin' => true])->assertForbidden();
        $this->postJson('api/price-type', array_merge($this->list_payload('Sin permiso'), [
            'default_use_provider_margin' => true,
        ]))->assertForbidden();
        $this->assertFalse($final->fresh()->default_use_provider_margin);

        // Un eco idéntico de la preferencia no es un pedido de modificarla.
        $this->put_list($final, ['default_use_provider_margin' => false])
            ->assertOk()->assertJsonPath('model.default_use_provider_margin', false);
        $employee->permissions()->attach($this->permission_id('abm'));
        $this->app['auth']->forgetGuards();
        $this->actingAs($employee->fresh(), 'web');
        $this->put_list($final, ['default_use_provider_margin' => true])
            ->assertOk()->assertJsonPath('model.default_use_provider_margin', true);

        // El permiso de alta desde la ficha no concede edición de configuración por ABM.
        $employee->permissions()->sync([$this->permission_id('price_type.store')]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($employee->fresh(), 'web');
        $this->put_list($final, ['default_use_provider_margin' => false])->assertForbidden();
        $this->postJson('api/price-type', array_merge($this->list_payload('Desde ficha'), [
            'default_use_provider_margin' => true,
        ]))->assertCreated()->assertJsonPath('model.default_use_provider_margin', true);
        $this->assertTrue($final->fresh()->default_use_provider_margin);
    }

    /** La ficha envía el pivote explícito de cada lista y el motor conserva el cálculo vigente. */
    public function test_guardar_alta_y_releer_tres_listas_independientes(): void
    {
        Queue::fake();
        [$owner, $final] = $this->con_precio_final($this->dueno_nuevo());
        $distributor = $this->otra_lista($owner, 'Distribuidor', 40);
        $wholesale = $this->otra_lista($owner, 'Mayorista', 30);
        $provider = Provider::create(['user_id' => $owner->id, 'name' => 'Proveedor', 'percentage_gain' => 70]);
        $this->actingAs($owner, 'web');
        foreach ([$final, $distributor] as $list) {
            $this->put_list($list, ['default_use_provider_margin' => true])->assertOk();
        }
        $this->assertTrue($final->fresh()->default_use_provider_margin);
        $this->assertTrue($distributor->fresh()->default_use_provider_margin);
        $this->assertFalse($wholesale->fresh()->default_use_provider_margin);

        $payload = $this->article_payload($provider, [
            ['id' => $final->id, 'pivot' => ['use_provider_margin' => true]],
            ['id' => $distributor->id, 'pivot' => ['use_provider_margin' => true]],
            ['id' => $wholesale->id, 'pivot' => ['percentage' => 30, 'use_provider_margin' => false]],
        ]);
        $response = $this->postJson('api/article', $payload)->assertCreated();
        $id = $response->json('model.id');
        $models = collect($this->getJson('api/article/'.$id)->assertOk()->json('model.price_types'))->keyBy('id');

        foreach ([[$final, 1, 170], [$distributor, 1, 170], [$wholesale, 0, 130]] as [$list, $uses_provider, $price]) {
            $this->assertSame($uses_provider, (int) $models[$list->id]['pivot']['use_provider_margin']);
            $this->assertMismoPrecio($price, $models[$list->id]['pivot']['final_price']);
            $this->assertSame($uses_provider, (int) $this->pivote($id, $list)->use_provider_margin);
        }

        // Un cliente antiguo que no manda la preferencia conserva el cálculo histórico.
        $legacy = $this->postJson('api/article', $this->article_payload($provider, []))->assertCreated();
        $legacy_id = $legacy->json('model.id');
        $this->assertMismoPrecio(120, $this->final_price_de($legacy_id));
        $this->assertMismoPrecio(140, $this->pivote($legacy_id, $distributor)->final_price);
        $this->assertNull($this->pivote($legacy_id, $final)->use_provider_margin);
        $this->assertNull($this->pivote($legacy_id, $distributor)->use_provider_margin);
    }

    /** Cambiar la configuración o crear una lista en una ficha existente no cambia sus preferencias. */
    public function test_preservar_precio_manual_edicion_y_lista_creada_desde_ficha(): void
    {
        Queue::fake();
        [$owner, $final] = $this->con_precio_final($this->dueno_nuevo());
        $distributor = $this->otra_lista($owner, 'Distribuidor', 40);
        $wholesale = $this->otra_lista($owner, 'Mayorista', 30);
        $provider = Provider::create(['user_id' => $owner->id, 'name' => 'Proveedor', 'percentage_gain' => 70]);
        $this->actingAs($owner, 'web');
        $this->put_list($final, ['default_use_provider_margin' => true])->assertOk();
        $this->put_list($distributor, ['default_use_provider_margin' => true])->assertOk();

        $payload = $this->article_payload($provider, [
            ['id' => $final->id, 'pivot' => ['use_provider_margin' => true, 'setear_precio_final' => 1, 'final_price' => 880]],
            ['id' => $distributor->id, 'pivot' => ['use_provider_margin' => false, 'setear_precio_final' => 1, 'final_price' => 990]],
            ['id' => $wholesale->id, 'pivot' => ['percentage' => 30]],
        ]);
        $response = $this->postJson('api/article', $payload)->assertCreated();
        $article = Article::findOrFail($response->json('model.id'));

        $this->put_list($final, ['default_use_provider_margin' => false])->assertOk();
        $this->put_list($wholesale, ['default_use_provider_margin' => true])->assertOk();

        // Edición sin la clave del pivote: preserva true, false y null que ya se guardaron.
        foreach ($payload['price_types'] as &$row) {
            unset($row['pivot']['use_provider_margin']);
        }
        unset($row);
        $this->putJson('api/article/'.$article->id, array_merge($payload, $article->getAttributes()))
            ->assertOk();

        $response = $this->postJson('api/price-type', array_merge($this->list_payload('Nueva lista', 25), [
            'articulo_abierto_id' => $article->id,
            'default_use_provider_margin' => true,
        ]))->assertCreated();
        $new_list_id = $response->json('model.id');
        $this->assertTrue($response->json('model.default_use_provider_margin'));

        $this->assertMismoPrecio(880, $this->final_price_de($article));
        $this->assertMismoPrecio(990, $this->pivote($article, $distributor)->final_price);
        $this->assertSame(1, (int) $this->pivote($article, $final)->use_provider_margin);
        $this->assertSame(0, (int) $this->pivote($article, $distributor)->use_provider_margin);
        $this->assertNull($this->pivote($article, $wholesale)->use_provider_margin);
        $this->assertNull($this->pivote($article, $new_list_id)->use_provider_margin);
        $this->assertMismoPrecio(125, $this->pivote($article, $new_list_id)->final_price);
    }

    /** Datos de alta de lista, sin la preferencia opcional. */
    protected function list_payload($name, $percentage = 20): array
    {
        return [
            'name' => $name,
            'percentage' => $percentage,
            'position' => 1,
            'setear_precio_final' => 0,
            'categories' => [],
            'sub_categories' => [],
        ];
    }

    /** Envía los datos habituales de una edición, añadiendo únicamente los cambios bajo prueba. */
    protected function put_list(PriceType $list, array $fields)
    {
        $payload = $this->list_payload($list->name, $list->percentage);
        $payload['position'] = $list->position;

        return $this->putJson('api/price-type/'.$list->id, array_merge($payload, $fields));
    }

    /** Devuelve el id del permiso habitual incluso en una base de testing sin catálogo sembrado. */
    protected function permission_id($slug): int
    {
        $permission = PermissionEmpresa::where('slug', $slug)->first();

        if (is_null($permission)) {
            $permission = PermissionEmpresa::forceCreate([
                'name' => $slug,
                'slug' => $slug,
                'model_name' => explode('.', $slug)[0],
            ]);
        }

        return $permission->id;
    }

    /** Payload del alta manual, con costo sin IVA y los pivotes enviados por la ficha. */
    protected function article_payload(Provider $provider, array $lists): array
    {
        return [
            'name' => 'Artículo '.uniqid(),
            'cost' => 100,
            'cost_incluye_iva' => 0,
            'provider_id' => $provider->id,
            'price' => null,
            'percentage_gain' => 20,
            'apply_provider_percentage_gain' => 0,
            'iva_id' => 2,
            'aplicar_iva' => 0,
            'online' => 0,
            'precio_pausado' => 0,
            'in_offer' => 0,
            'default_in_vender' => 0,
            'status' => 'active',
            'price_types' => $lists,
            'price_type_monedas' => [],
            'tags' => [],
            'addresses' => [],
        ];
    }
}
