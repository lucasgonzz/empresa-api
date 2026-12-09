<?php

namespace Tests\Feature\AvisoPrecioCompras;

use App\Models\ExtencionEmpresa;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderScan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Aviso de precio en compras - confirmacion del escaneo de una factura (CA11).
 *
 * Al confirmar la revision, un item con `update_cost = false` deja el costo del articulo como estaba
 * aunque la compra actualice precios, y graba la decision en el pivot (`update_cost = 0`,
 * `update_cost_explicit = 1`). Un item SIN la clave se comporta como hoy.
 *
 * 🔴 En el setUp van Notification::fake(), Queue::fake() y la clave de Anthropic en null: ningun camino
 * de este archivo puede salir a la API real.
 *
 * 🔴 Rojo esperado ANTES de construir: el costo se actualiza igual (1.500 en vez de 1.350) y falta la
 * columna `update_cost_explicit`.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Escaneo_confirmacion_Test extends AvisoPrecioComprasTestCase
{
    /** Slug de la extension que gatea los endpoints del escaneo. */
    const SLUG_ESCANEO = 'agentes_ia';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Queue::fake();

        config(['services.anthropic.api_key' => null]);

        /* El escaneo exige su propia extension. */
        $extencion = ExtencionEmpresa::where('slug', self::SLUG_ESCANEO)->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate([
                'slug' => self::SLUG_ESCANEO,
                'name' => 'Escaneo de facturas con IA',
            ]);
        }

        $this->owner->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->owner->load('extencions');
        auth()->user()->load('extencions');
    }

    /**
     * Crea una compra a P que actualiza precios (sin stock ni cuenta corriente: no es lo que se mide).
     *
     * @return \App\Models\ProviderOrder
     */
    protected function crear_compra_que_actualiza_precios()
    {
        return ProviderOrder::create([
            'num'                      => mt_rand(9000000, 9999999),
            'provider_id'              => $this->proveedor_p->id,
            'provider_order_status_id' => 1,
            'modo_facturacion'         => 'manual',
            'update_stock'             => 0,
            'update_prices'            => 1,
            'generate_current_acount'  => 0,
            'precios_incluyen_iva'     => false,
            'moneda_id'                => 1,
            'user_id'                  => $this->owner->id,
        ]);
    }

    /**
     * Crea un escaneo ya terminado para la compra.
     *
     * @param \App\Models\ProviderOrder $compra
     * @return \App\Models\ProviderOrderScan
     */
    protected function crear_escaneo($compra)
    {
        return ProviderOrderScan::create([
            'uuid'              => Str::uuid()->toString(),
            'user_id'           => $this->owner->id,
            'auth_user_id'      => $this->owner->id,
            'provider_order_id' => $compra->id,
            'estado'            => 'listo',
            'progreso'          => 100,
            'resultado'         => [
                'version'             => 1,
                'paginas_procesadas'  => 1,
                'columnas_detectadas' => [],
                'articulos'           => [],
                'factura'             => ['es_factura_afip' => true],
                'avisos'              => [],
            ],
        ]);
    }

    /**
     * Item de confirmacion de un articulo existente.
     *
     * @param \App\Models\Article $articulo
     * @param float $cantidad
     * @param float $costo
     * @param array $extra  Claves a sumar (ej. `update_cost`).
     * @return array
     */
    protected function item_de_escaneo($articulo, $cantidad, $costo, $extra = [])
    {
        return array_merge([
            'article_id'        => $articulo->id,
            'crear_en_catalogo' => false,
            'bar_code'          => $articulo->bar_code,
            'codigo_proveedor'  => $articulo->provider_code,
            'nombre'            => $articulo->name,
            'cantidad'          => $cantidad,
            'costo_unitario'    => $costo,
            'notas'             => null,
        ], $extra);
    }

    /**
     * CA11: con `update_cost = false` el costo no se toca y la decision queda en el pivot; sin la clave
     * se actualiza como hoy.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_escaneo_con_y_sin_update_cost()
    {
        $this->assertTrue(
            Schema::hasColumn('article_provider_order', 'update_cost_explicit'),
            'Falta la columna article_provider_order.update_cost_explicit (la migracion de la mision no existe todavia).'
        );

        $azucar = $this->crear_articulo('Azucar escaneo sin actualizar', 1350);
        $harina = $this->crear_articulo('Harina escaneo sin clave', 1000);

        /* Con la decision: el azucar viene con update_cost = false; la harina, sin la clave. */
        $compra = $this->crear_compra_que_actualiza_precios();
        $scan   = $this->crear_escaneo($compra);

        $this->postJson('api/provider-order-scan/' . $scan->uuid . '/confirmar', [
            'articulos' => [
                $this->item_de_escaneo($azucar, 4, 1500, ['update_cost' => false]),
                $this->item_de_escaneo($harina, 3, 1100),
            ],
            'factura' => ['guardar' => false],
        ])->assertStatus(200);

        $this->assertEqualsWithDelta(1350, (float) $azucar->fresh()->cost, 0.01, 'update_cost = false: el costo del azucar no se toca.');

        $pivot_azucar = $this->pivot($compra->id, $azucar->id);

        $this->assertNotNull($pivot_azucar, 'El renglon entra a la compra igual.');
        $this->assertEqualsWithDelta(4, (float) $pivot_azucar->amount, 0.001, 'Con su cantidad.');
        $this->assertEqualsWithDelta(1500, (float) $pivot_azucar->cost, 0.01, 'Y con el costo de la factura.');
        $this->assertSame(0, (int) $pivot_azucar->update_cost);
        $this->assertSame(1, (int) $pivot_azucar->update_cost_explicit);

        /* Sin la clave: como hoy, la compra actualiza el costo y no deja decision explicita. */
        $this->assertEqualsWithDelta(1100, (float) $harina->fresh()->cost, 0.01, 'Sin la clave update_cost el costo se actualiza como hoy.');

        $pivot_harina = $this->pivot($compra->id, $harina->id);

        $this->assertSame(0, (int) $pivot_harina->update_cost_explicit, 'Sin la clave no se graba decision explicita.');
    }

    /**
     * CA11 (la otra cara): `update_cost = true` explicito actualiza el costo y lo deja asentado.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_escaneo_con_update_cost_verdadero_actualiza()
    {
        $this->assertTrue(
            Schema::hasColumn('article_provider_order', 'update_cost_explicit'),
            'Falta la columna article_provider_order.update_cost_explicit (la migracion de la mision no existe todavia).'
        );

        $azucar = $this->crear_articulo('Azucar escaneo actualizar', 1350);

        $compra = $this->crear_compra_que_actualiza_precios();
        $scan   = $this->crear_escaneo($compra);

        $this->postJson('api/provider-order-scan/' . $scan->uuid . '/confirmar', [
            'articulos' => [$this->item_de_escaneo($azucar, 4, 1500, ['update_cost' => true])],
            'factura'   => ['guardar' => false],
        ])->assertStatus(200);

        $this->assertEqualsWithDelta(1500, (float) $azucar->fresh()->cost, 0.01);

        $pivot = $this->pivot($compra->id, $azucar->id);

        $this->assertSame(1, (int) $pivot->update_cost);
        $this->assertSame(1, (int) $pivot->update_cost_explicit);
    }
}
