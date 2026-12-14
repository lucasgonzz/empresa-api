<?php

namespace Tests\Feature\Remitos;

use App\Models\Address;
use App\Models\Client;
use App\Models\ConceptoStockMovement;
use App\Models\CreditAccount;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Escenarios y llamadas compartidas de los tests de "Remitos y entregas" (mision remitos-entregas,
 * bloque a3a).
 *
 * Se usa como trait porque los tests de contabilidad extienden `ContabilidadTestCase` y los demas
 * extienden `LotesTestCase` (a traves de `RemitosTestCase`): las dos familias comparten estos
 * metodos sin heredar una de la otra. Todo lo que pide al anfitrion existe en las dos bases
 * (`usuario`, `sucursal`, `crear_articulo`, `crear_venta`, `actualizar_venta`, `payload_venta`,
 * `stock_en_deposito`, `movimientos`).
 *
 * Todos los nombres propios llevan el prefijo `remito_` / `remitos_` para no chocar con los de
 * las bases.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
trait RemitosEscenarios
{
    /**
     * Slug de la extension que gatea todo el modulo.
     *
     * @return string
     */
    protected function remitos_slug()
    {
        return 'remitos_entregas';
    }

    /**
     * Mensajes exactos que fija el plan (criterios de aceptacion 5, 7, 10, 11, 13 y 20).
     *
     * @return array
     */
    protected function remitos_mensajes()
    {
        return [
            'venta_ya_descontada' => 'Esta venta ya descontó stock al venderse: no se le pueden hacer remitos',
            'sin_permiso_muestra' => 'No tenés permiso para emitir remitos de muestra',
            'muestra_sin_deposito' => 'Elegí el depósito de donde sale la muestra',
            'combos' => 'Una venta que se entrega por remitos no puede llevar combos ni promociones: cargalos en otra venta',
            'acopio' => 'Esta venta se entrega por remitos: usá Remitos',
        ];
    }

    // ------------------------------------------------------------------------------------------
    // Extension, conceptos y permiso
    // ------------------------------------------------------------------------------------------

    /**
     * Le da al dueño la extension `remitos_entregas` (la crea en el catalogo si falta).
     *
     * @return \App\Models\ExtencionEmpresa
     */
    protected function dar_extencion_remitos()
    {
        $extencion = ExtencionEmpresa::where('slug', $this->remitos_slug())->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate([
                'slug' => $this->remitos_slug(),
                'name' => 'Remitos y entregas',
            ]);
        }

        $this->usuario()->extencions()->syncWithoutDetaching([$extencion->id]);

        return $extencion;
    }

    /**
     * Le saca al dueño la extension `remitos_entregas`.
     *
     * @return void
     */
    protected function quitar_extencion_remitos()
    {
        $extencion = ExtencionEmpresa::where('slug', $this->remitos_slug())->first();

        if (!is_null($extencion)) {
            $this->usuario()->extencions()->detach($extencion->id);
        }
    }

    /**
     * Deja creados los tres conceptos de stock del modulo (en produccion los crea el seeder
     * standalone). Se arman dentro de la transaccion del test, sin suponer nada de la base.
     *
     * @return void
     */
    protected function asegurar_conceptos_remitos()
    {
        foreach (['Remito', 'Remito de muestra', 'Anulacion de remito'] as $nombre) {

            if (!ConceptoStockMovement::where('name', $nombre)->exists()) {
                ConceptoStockMovement::forceCreate(['name' => $nombre]);
            }
        }
    }

    /**
     * Deja creado el permiso `remitos.muestras` (en produccion lo crea el seeder del permiso).
     *
     * @return \App\Models\PermissionEmpresa
     */
    protected function asegurar_permiso_muestras()
    {
        $permiso = PermissionEmpresa::where('slug', 'remitos.muestras')->first();

        if (is_null($permiso)) {
            $permiso = PermissionEmpresa::forceCreate(['slug' => 'remitos.muestras', 'name' => 'Emitir remitos de muestra', 'model_name' => 'Remitos']);
        }

        return $permiso;
    }

    // ------------------------------------------------------------------------------------------
    // Escenarios
    // ------------------------------------------------------------------------------------------

    /**
     * Mueve el reloj 10 segundos hacia adelante: una venta identica creada hace menos de 5
     * segundos se descarta en silencio.
     *
     * @return void
     */
    protected function remitos_avanzar_reloj()
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
    }

    /**
     * Cliente propio con su cuenta corriente en pesos (un cliente que compra necesita CreditAccount).
     *
     * @param string $nombre
     * @return \App\Models\Client
     */
    protected function remitos_cliente($nombre)
    {
        $user_id = $this->usuario()->id;

        $cliente = Client::create(['name' => $nombre, 'user_id' => $user_id]);

        CreditAccount::create([
            'model_name' => 'client',
            'model_id'   => $cliente->id,
            'moneda_id'  => 1,
            'user_id'    => $user_id,
            'saldo'      => 0,
        ]);

        return $cliente;
    }

    /**
     * Articulo propio con costo y stock por deposito, cargado por el endpoint real ("Creacion de
     * deposito"), sin lotes.
     *
     * @param string $nombre
     * @param float $costo
     * @param array $stock_por_deposito  [address_id => cantidad]
     * @return \App\Models\Article
     */
    protected function remitos_articulo($nombre, $costo, $stock_por_deposito)
    {
        $articulo = $this->crear_articulo($nombre, ['cost' => $costo, 'stock' => 0]);

        foreach ($stock_por_deposito as $address_id => $cantidad) {

            if ($cantidad > 0) {
                $this->postJson('api/stock-movement', [
                    'model_id'                     => $articulo->id,
                    'amount'                       => $cantidad,
                    'to_address_id'                => $address_id,
                    'concepto_stock_movement_name' => 'Creacion de deposito',
                ])->assertStatus(201);
            }
        }

        return $articulo->fresh();
    }

    /**
     * Escenario base del plan: deposito D1; A ($100, costo 60, stock 50), B ($200, costo 120,
     * stock 30) y C ($50, costo 30, stock 20); cliente "Heladería Sur" a cuenta corriente.
     *
     * @return array  ['d1', 'a', 'b', 'c', 'cliente']
     */
    protected function escenario_remitos()
    {
        $d1 = $this->sucursal();

        return [
            'd1'      => $d1,
            'a'       => $this->remitos_articulo('zz Remito A', 60, [$d1->id => 50]),
            'b'       => $this->remitos_articulo('zz Remito B', 120, [$d1->id => 30]),
            'c'       => $this->remitos_articulo('zz Remito C', 30, [$d1->id => 20]),
            'cliente' => $this->remitos_cliente('Heladería Sur'),
        ];
    }

    /**
     * Vende "por remitos" por el endpoint real (`POST api/sale` con `uses_delivery_notes = 1`).
     *
     * @param array $renglones  [[Article, cantidad, precio], ...]
     * @param \App\Models\Client|null $cliente  null = el cliente del fixture.
     * @param array $extra  Claves del payload a pisar.
     * @return \App\Models\Sale
     */
    protected function venta_por_remitos($renglones, $cliente = null, $extra = [])
    {
        if (!is_null($cliente)) {
            $extra = array_merge(['client_id' => $cliente->id], $extra);
        }

        return $this->venta_con_marca(array_merge(['uses_delivery_notes' => 1], $extra), $renglones);
    }

    /**
     * Crea una venta por el endpoint real con renglones [[Article, cantidad, precio], ...] (con el
     * costo del articulo, como lo manda Vender) y las claves extra del payload.
     *
     * @param array $extra
     * @param array $renglones
     * @return \App\Models\Sale
     */
    protected function venta_con_marca($extra, $renglones)
    {
        $this->remitos_avanzar_reloj();

        return $this->crear_venta($this->remitos_items($renglones), $extra);
    }

    /**
     * Renglones de venta [[Article, cantidad, precio], ...] en la forma que espera `crear_venta`.
     *
     * @param array $renglones
     * @return array
     */
    protected function remitos_items($renglones)
    {
        $items = [];

        foreach ($renglones as $renglon) {
            $items[] = [
                'article' => $renglon[0],
                'amount'  => $renglon[1],
                'price'   => $renglon[2],
                'cost'    => (float) $renglon[0]->cost,
            ];
        }

        return $items;
    }

    // ------------------------------------------------------------------------------------------
    // Llamadas a los endpoints de remitos
    // ------------------------------------------------------------------------------------------

    /**
     * Arma los renglones del payload de un remito.
     *
     * @param array $renglones  [[Article, cantidad, lotes opcionales], ...]; los lotes son
     *                          [[article_lot_id, cantidad], ...].
     * @return array
     */
    protected function remitos_renglones_payload($renglones)
    {
        $items = [];

        foreach ($renglones as $renglon) {

            $item = ['article_id' => $renglon[0]->id, 'amount' => $renglon[1]];

            if (isset($renglon[2])) {

                $item['lots'] = [];

                foreach ($renglon[2] as $lote) {
                    $item['lots'][] = ['article_lot_id' => $lote[0], 'amount' => $lote[1]];
                }
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * Pide un remito de entrega de una venta (`POST api/delivery-notes`) y devuelve la respuesta.
     *
     * @param \App\Models\Sale $venta
     * @param array $renglones  [[Article, cantidad, lotes opcionales], ...]
     * @param array $extra  Claves del payload a pisar (with_prices, observations, client_token...).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function emitir_remito($venta, $renglones, $extra = [])
    {
        return $this->postJson('api/delivery-notes', array_merge([
            'sale_id'      => $venta->id,
            'type'         => 'delivery',
            'client_token' => 'zz-token-'.uniqid(),
            'items'        => $this->remitos_renglones_payload($renglones),
        ], $extra));
    }

    /**
     * Emite un remito de entrega que tiene que salir bien (201) y devuelve su `model`.
     *
     * @param \App\Models\Sale $venta
     * @param array $renglones
     * @param array $extra
     * @return array
     */
    protected function remito_ok($venta, $renglones, $extra = [])
    {
        $respuesta = $this->emitir_remito($venta, $renglones, $extra);

        $respuesta->assertStatus(201);

        $this->assertNotNull($respuesta->json('model.id'), 'El POST del remito no devolvio el model.');

        return $respuesta->json('model');
    }

    /**
     * Pide un remito de muestra (`POST api/delivery-notes` con type sample) y devuelve la respuesta.
     *
     * @param array $renglones  [[Article, cantidad, lotes opcionales], ...]
     * @param array $extra  Claves del payload (client_id, recipient_name, address_id...).
     * @return \Illuminate\Testing\TestResponse
     */
    protected function emitir_muestra($renglones, $extra = [])
    {
        return $this->postJson('api/delivery-notes', array_merge([
            'type'         => 'sample',
            'client_token' => 'zz-token-'.uniqid(),
            'items'        => $this->remitos_renglones_payload($renglones),
        ], $extra));
    }

    /**
     * Emite una muestra que tiene que salir bien (201) y devuelve su `model`.
     *
     * @param array $renglones
     * @param array $extra
     * @return array
     */
    protected function muestra_ok($renglones, $extra = [])
    {
        $respuesta = $this->emitir_muestra($renglones, $extra);

        $respuesta->assertStatus(201);

        $this->assertNotNull($respuesta->json('model.id'), 'El POST de la muestra no devolvio el model.');

        return $respuesta->json('model');
    }

    /**
     * Anula un remito por el endpoint real y devuelve la respuesta.
     *
     * @param int $remito_id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function anular_remito($remito_id)
    {
        return $this->postJson('api/delivery-notes/'.$remito_id.'/annul');
    }

    /**
     * Pedido / remitido / pendiente de una venta por articulo, leido del endpoint real.
     *
     * @param \App\Models\Sale $venta
     * @return array  [article_id => ['ordered' => x, 'delivered' => y, 'pending' => z]]
     */
    protected function pendiente_de($venta)
    {
        $respuesta = $this->getJson('api/delivery-notes/sale/'.$venta->id);

        $respuesta->assertStatus(200);

        $mapa = [];

        foreach ($respuesta->json('items') as $fila) {
            $mapa[(int) $fila['article_id']] = [
                'ordered'   => (float) $fila['ordered'],
                'delivered' => (float) $fila['delivered'],
                'pending'   => (float) $fila['pending'],
            ];
        }

        return $mapa;
    }

    // ------------------------------------------------------------------------------------------
    // Lecturas de la base
    // ------------------------------------------------------------------------------------------

    /**
     * Cantidad de remitos del dueño del fixture (0 si la tabla todavia no existe).
     *
     * @return int
     */
    protected function cantidad_de_remitos()
    {
        if (!Schema::hasTable('delivery_notes')) {
            return 0;
        }

        return (int) DB::table('delivery_notes')->where('user_id', $this->usuario()->id)->count();
    }

    /**
     * Fila de un remito leida de la base.
     *
     * @param int $remito_id
     * @return object|null
     */
    protected function remito_en_base($remito_id)
    {
        return DB::table('delivery_notes')->where('id', $remito_id)->first();
    }

    /**
     * Saldo de la cuenta corriente en pesos de un cliente.
     *
     * @param \App\Models\Client $cliente
     * @return float
     */
    protected function saldo_del_cliente($cliente)
    {
        return round((float) DB::table('credit_accounts')
            ->where('model_name', 'client')
            ->where('model_id', $cliente->id)
            ->where('moneda_id', 1)
            ->value('saldo'), 2);
    }

    /**
     * Cantidad de movimientos de cuenta corriente de un cliente.
     *
     * @param \App\Models\Client $cliente
     * @return int
     */
    protected function movimientos_de_cuenta_de($cliente)
    {
        return (int) DB::table('current_acounts')->where('client_id', $cliente->id)->count();
    }

    // ------------------------------------------------------------------------------------------
    // Otros usuarios
    // ------------------------------------------------------------------------------------------

    /**
     * Un comercio distinto (dueño sin owner_id), sembrado con SQL directo.
     *
     * @return int  Id del dueño nuevo.
     */
    protected function remitos_otro_duenio()
    {
        return DB::table('users')->insertGetId([
            'name'         => 'Otro comercio remitos',
            'company_name' => 'Otro comercio remitos',
            'email'        => 'remitos-otro-'.uniqid().'@test.local',
            'password'     => bcrypt('x'),
            'status'       => 'commerce',
            'api_url'      => 'https://api-otro-remitos.comerciocity.com',
            'created_at'   => Carbon::now(),
            'updated_at'   => Carbon::now(),
        ]);
    }

    /**
     * Siembra por SQL un remito de muestra de otro dueño (sin pasar por el endpoint).
     *
     * @param int $otro_user_id
     * @param int $num
     * @return int  Id del remito.
     */
    protected function remitos_sembrar_remito_ajeno($otro_user_id, $num)
    {
        return DB::table('delivery_notes')->insertGetId([
            'user_id'     => $otro_user_id,
            'num'         => $num,
            'type'        => 'sample',
            'with_prices' => 0,
            'created_at'  => Carbon::now(),
            'updated_at'  => Carbon::now(),
        ]);
    }

    /**
     * Empleado del dueño del fixture con los permisos indicados (los crea si la base no los tiene).
     *
     * @param array $slugs
     * @return \App\Models\User
     */
    protected function remitos_empleado($slugs)
    {
        $empleado = User::create([
            'name'         => 'Empleado remitos '.uniqid(),
            'company_name' => 'Ferreteria remitos',
            'email'        => 'remitos-'.uniqid().'@test.local',
            'password'     => bcrypt('x'),
            'owner_id'     => $this->usuario()->id,
        ]);

        $ids = [];

        foreach ($slugs as $slug) {

            $permiso = PermissionEmpresa::where('slug', $slug)->first();

            if (is_null($permiso)) {
                $permiso = PermissionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug, 'model_name' => 'Remitos']);
            }

            $ids[] = $permiso->id;
        }

        if (count($ids)) {
            $empleado->permissions()->sync($ids);
        }

        return $empleado->fresh();
    }

    /**
     * Cambia el usuario de la sesion (olvida los guards para que no quede el anterior cacheado).
     *
     * @param \App\Models\User $user
     * @return void
     */
    protected function remitos_actuar_como($user)
    {
        Auth::forgetGuards();

        $this->actingAs($user, 'web');
    }

    /**
     * Vuelve a la sesion del dueño del fixture.
     *
     * @return void
     */
    protected function remitos_volver_al_duenio()
    {
        $this->remitos_actuar_como($this->usuario());
    }

    // ------------------------------------------------------------------------------------------
    // Devoluciones
    // ------------------------------------------------------------------------------------------

    /**
     * Devolucion de unidades de una venta por el modulo de Devoluciones (`POST api/devoluciones`)
     * con vuelta de stock. Devuelve la respuesta (el que llama decide que status espera).
     *
     * @param \App\Models\Sale $venta
     * @param \App\Models\Article $articulo
     * @param float $cantidad_vendida
     * @param float $cantidad_devuelta
     * @param float $precio
     * @return \Illuminate\Testing\TestResponse
     */
    protected function devolver_de_venta($venta, $articulo, $cantidad_vendida, $cantidad_devuelta, $precio, $extra = [])
    {
        $this->remitos_avanzar_reloj();

        $renglon = [
            'is_article'         => true,
            'id'                 => $articulo->id,
            'name'               => $articulo->name,
            'price_vender'       => $precio,
            'amount'             => $cantidad_vendida,
            'returned_amount'    => $cantidad_devuelta,
            'unidades_devueltas' => $cantidad_devuelta,
            'discount'           => null,
            'costo_real'         => $articulo->costo_real,
            'stock'              => $this->stock($articulo),
        ];

        // `$extra` permite que un escenario pise claves del payload (p. ej. devolver sin cuenta corriente).
        return $this->postJson('api/devoluciones', array_merge([
            'sale_id'                   => $venta->id,
            'client_id'                 => $venta->client_id,
            'address_id'                => $venta->address_id,
            'generar_current_acount'    => true,
            'total_devolucion'          => $cantidad_devuelta * $precio,
            'observaciones'             => 'Devolucion de la suite de remitos',
            'items'                     => [$renglon],
            'descriptions'              => [],
            'discounts'                 => [],
            'surchages'                 => [],
            'regresar_stock'            => true,
            'update_unidades_devueltas' => false,
            'facturar_nota_credito'     => null,
        ], $extra));
    }
}
