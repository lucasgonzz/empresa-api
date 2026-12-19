<?php

namespace Tests\Feature\CambioDeListaEnVentaDePedido;

use App\Models\Article;
use App\Models\ArticleVariant;
use App\Models\OnlineConfiguration;
use App\Models\Order;
use App\Models\PermissionEmpresa;
use App\Models\PriceType;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\PedidosDePrueba;
use Tests\Feature\EdicionCompletaVenta\EdicionCompletaVentaTestCase;

/**
 * Base de los tests de la misión soporte-t205-m68 (ticket #205, Doblep Herrajes): cambiar en bloque
 * la lista de precios de una VENTA de pedido web, reutilizando el endpoint de la m62
 * (`POST api/vender/articulos-para-recalcular-precios`) y el PUT habitual de la venta con la clave
 * nueva y opcional `cambio_de_lista_de_precios`.
 *
 * FIXTURE COMÚN (PLAN §6):
 *  - el dueño 500 con `listas_de_precio = 1` y tres listas propias del test: `zz LISTA 1` (10),
 *    `zz MAYORISTA` (9) y `zz PARCIAL` (8);
 *  - artículo A `zz Bisagra`, sin variantes: L1 1.000, MAY 800, PARCIAL 900, stock 50;
 *  - artículo B `zz Manija` con la variante `Negra` (stock 30): L1 500, MAY 400, SIN fila en PARCIAL;
 *  - el cliente de cuenta corriente del fixture, con su lista en L1;
 *  - un pedido web REAL con A × 2 y B (Negra) × 3, confirmado por `PUT api/order/{id}` con
 *    `save_sale_after_finish_order` prendido (el mismo camino de `Pedidos/8`): queda UNA venta con
 *    `order_id` y `price_type_id` L1;
 *  - la venta se prepara con un PUT HABITUAL (sin la clave nueva) como la manda la SPA: A con
 *    descuento de renglón 10 %, precios de L1 y total 3.300 = 1.000 × 2 × 0,9 + 500 × 3.
 *
 * 🔴 Nada de esto escribe una venta con `Model::create()`: la venta sale de confirmar el pedido y se
 * edita por el endpoint real. Las únicas escrituras directas son SETUP (listas, artículos, pedido,
 * permisos de empleados y las marcas de bloqueo de CA6).
 *
 * PHP 7.4 estricto: sin sintaxis de PHP 8 (match, nullsafe, argumentos nombrados, union types) ni propiedades tipadas.
 */
abstract class CambioDeListaTestCase extends EdicionCompletaVentaTestCase
{
    use PedidosDePrueba;

    /** Ruta del endpoint de la m62 que se generaliza. */
    const RUTA_RECALCULO = 'api/vender/articulos-para-recalcular-precios';

    /** Precio de A en cada lista del fixture. */
    const A_EN_L1 = 1000;
    const A_EN_MAY = 800;
    const A_EN_PARCIAL = 900;

    /** Precio de B en cada lista del fixture (B no tiene fila en PARCIAL). */
    const B_EN_L1 = 500;
    const B_EN_MAY = 400;

    /** Total de la venta preparada con L1: 1.000 × 2 × 0,9 + 500 × 3. */
    const TOTAL_EN_L1 = 3300;

    /** Total con MAYORISTA: 800 × 2 × 0,9 + 400 × 3. */
    const TOTAL_EN_MAY = 2640;

    /** @var \App\Models\PriceType Lista 1. */
    protected $lista_1;

    /** @var \App\Models\PriceType Mayorista. */
    protected $mayorista;

    /** @var \App\Models\PriceType Lista sin precio para B. */
    protected $parcial;

    /** @var \App\Models\Article Artículo A, sin variantes. */
    protected $article_a;

    /** @var \App\Models\Article Artículo B, con la variante Negra. */
    protected $article_b;

    /** @var \App\Models\ArticleVariant Variante Negra de B. */
    protected $negra;

    /** @var \App\Models\Client Cliente del pedido, con su lista en L1. */
    protected $cliente;

    /** @var \App\Models\Order El pedido web confirmado. */
    protected $pedido;

    /** @var \App\Models\Sale La venta que nació de confirmar el pedido. */
    protected $venta;

    /** @var array Foto de referencia tomada con la venta ya preparada en L1. */
    protected $foto_inicial;

    /** @var float Saldo crudo del cliente con la venta preparada en L1. */
    protected $saldo_inicial;

    /**
     * Arma el fixture completo dentro de la transacción del test.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        // El dueño trabaja con listas de precio (el fixture base las apaga).
        $this->usuario->listas_de_precio = 1;
        $this->usuario->save();

        $this->lista_1   = $this->crear_lista('zz LISTA 1', 10);
        $this->mayorista = $this->crear_lista('zz MAYORISTA', 9);
        $this->parcial   = $this->crear_lista('zz PARCIAL', 8);

        // A: sin variantes, con precio en las tres listas.
        $this->article_a = $this->crear_articulo('zz Bisagra', 50, [
            $this->lista_1->id => self::A_EN_L1,
            $this->mayorista->id => self::A_EN_MAY,
            $this->parcial->id => self::A_EN_PARCIAL,
        ]);

        // B: con la variante Negra y SIN fila en PARCIAL.
        $this->article_b = $this->crear_articulo('zz Manija', 30, [
            $this->lista_1->id => self::B_EN_L1,
            $this->mayorista->id => self::B_EN_MAY,
        ]);

        $this->negra = ArticleVariant::create([
            'article_id'          => $this->article_b->id,
            'variant_description' => 'Negra',
            'stock'               => 30,
        ]);

        $this->cliente = $this->cliente_cc();
        $this->cliente->price_type_id = $this->lista_1->id;
        $this->cliente->save();

        $this->pedido = $this->crear_pedido_web_confirmado();

        $this->venta = Sale::where('order_id', $this->pedido->id)->first();

        $this->assertNotNull($this->venta, 'Confirmar el pedido web tenía que crear la venta vinculada.');

        $this->preparar_venta_en_lista_1();

        $this->foto_inicial  = $this->foto_de_referencia();
        $this->saldo_inicial = $this->saldo_crudo();
    }

    // ------------------------------------------------------------------------------------------
    // Fixture
    // ------------------------------------------------------------------------------------------

    /**
     * Crea una lista de precios propia del dueño.
     *
     * @param  string  $nombre
     * @param  int  $posicion
     * @return \App\Models\PriceType
     */
    protected function crear_lista($nombre, $posicion)
    {
        return PriceType::create([
            'name'     => $nombre,
            'user_id'  => $this->usuario->id,
            'position' => $posicion,
        ]);
    }

    /**
     * Crea un artículo del dueño con su precio en las listas indicadas.
     *
     * @param  string  $nombre
     * @param  float  $stock
     * @param  array  $precios  [price_type_id => final_price].
     * @return \App\Models\Article
     */
    protected function crear_articulo($nombre, $stock, $precios)
    {
        $article = Article::create([
            'name'        => $nombre,
            'user_id'     => $this->usuario->id,
            'final_price' => 1,
            'costo_real'  => 100,
            'cost'        => 100,
            'status'      => 'active',
            'stock'       => $stock,
        ]);

        foreach ($precios as $lista_id => $precio) {
            $article->price_types()->attach($lista_id, ['final_price' => $precio]);
        }

        return $article;
    }

    /**
     * Crea el pedido web con A × 2 y B (Negra) × 3 y lo confirma por el endpoint real, con la
     * opción de guardar la venta al confirmar prendida (como `Pedidos/8`).
     *
     * @return \App\Models\Order
     */
    protected function crear_pedido_web_confirmado()
    {
        $this->sembrar_estados_de_pedido();

        // El stock vive en el depósito del pedido, como en Pedidos/8.
        $deposito = $this->deposito();

        $this->article_a->addresses()->detach();
        $this->article_a->addresses()->attach($deposito->id, ['amount' => 50]);

        $comprador = $this->crear_comprador($this->cliente->id);

        $pedido = Order::create([
            'status'          => 'unconfirmed',
            'deliver'         => 0,
            'buyer_id'        => $comprador->id,
            'order_status_id' => $this->estado('Sin confirmar')->id,
            'user_id'         => $this->usuario->id,
            'address_id'      => $deposito->id,
            'total'           => 0,
        ]);

        $pedido->articles()->attach($this->article_a->id, ['price' => self::A_EN_L1, 'amount' => 2]);
        $pedido->articles()->attach($this->article_b->id, ['price' => self::B_EN_L1, 'amount' => 3, 'variant_id' => $this->negra->id]);

        $pedido->total = self::A_EN_L1 * 2 + self::B_EN_L1 * 3;
        $pedido->save();

        OnlineConfiguration::where('user_id', $this->usuario->id)->orderBy('id')->firstOrFail()
            ->update(['save_sale_after_finish_order' => true]);

        $this->putJson('api/order/'.$pedido->id, $this->payload_de_estado('Confirmado'))->assertOk();

        return $pedido->fresh();
    }

    /**
     * Deja la venta como la tiene el vendedor al abrirla: precios de L1, descuento de renglón 10 % en
     * A y total 3.300. Es un PUT HABITUAL (sin la clave nueva).
     *
     * @return void
     */
    protected function preparar_venta_en_lista_1()
    {
        $this->editar_ok($this->venta, $this->payload_de_cambio(
            $this->lista_1,
            self::A_EN_L1,
            self::B_EN_L1,
            self::TOTAL_EN_L1,
            [],
            false
        ));

        $this->venta = Sale::find($this->venta->id);
    }

    // ------------------------------------------------------------------------------------------
    // Payloads
    // ------------------------------------------------------------------------------------------

    /**
     * Los renglones de artículo de la venta tal como los arma la SPA después de «Recalcular
     * precios»: SIN `pivot` (el renglón repreciado pierde lo derivado), con la variante, la cantidad,
     * el descuento de A y el precio de la lista.
     *
     * @param  float  $precio_a
     * @param  float  $precio_b
     * @return array
     */
    protected function renglones_de_la_venta($precio_a, $precio_b)
    {
        return [
            [
                'is_article'   => true,
                'id'           => $this->article_a->id,
                'name'         => $this->article_a->name,
                'price_vender' => (float) $precio_a,
                'amount'       => 2,
                'discount'     => 10,
                'article_variant_id' => 0,
            ],
            [
                'is_article'   => true,
                'id'           => $this->article_b->id,
                'name'         => $this->article_b->name,
                'price_vender' => (float) $precio_b,
                'amount'       => 3,
                'discount'     => null,
                'article_variant_id' => $this->negra->id,
            ],
        ];
    }

    /**
     * Payload de `PUT api/sale/{id}` con una lista y precios dados.
     *
     * @param  \App\Models\PriceType  $lista
     * @param  float  $precio_a
     * @param  float  $precio_b
     * @param  float  $total
     * @param  array  $overrides  Claves del payload a pisar.
     * @param  bool  $con_clave  true agrega `cambio_de_lista_de_precios` (la acción nueva).
     * @return array
     */
    protected function payload_de_cambio($lista, $precio_a, $precio_b, $total, $overrides = [], $con_clave = true)
    {
        $payload = $this->payload_de_edicion($this->venta, array_merge([
            'items'         => $this->renglones_de_la_venta($precio_a, $precio_b),
            'price_type_id' => $lista->id,
            'sub_total'     => (float) $total,
            'total'         => (float) $total,
        ], $overrides));

        if ($con_clave) {
            $payload['cambio_de_lista_de_precios'] = true;
        }

        return $payload;
    }

    /**
     * El precio de un artículo en una lista, leído de la fila `articulo` que devuelve el endpoint.
     *
     * @param  array  $fila  Una fila de `renglones` de la respuesta.
     * @param  int  $lista_id
     * @return float|null  null si la fila no trae esa lista.
     */
    protected function precio_de_la_respuesta($fila, $lista_id)
    {
        if (empty($fila['articulo']) || empty($fila['articulo']['price_types'])) {
            return null;
        }

        foreach ($fila['articulo']['price_types'] as $price_type) {

            if ((int) $price_type['id'] === (int) $lista_id) {
                return (float) $price_type['pivot']['final_price'];
            }
        }

        return null;
    }

    /**
     * Pide al endpoint de la m62 los dos renglones de la venta con una lista.
     *
     * @param  \App\Models\PriceType|null  $lista  null = el pedido sin `price_type_id` (contrato de siempre).
     * @param  array  $extra  Claves del body a pisar.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedir_precios_de_lista($lista, $extra = [])
    {
        $body = [
            'renglones' => [
                ['article_id' => $this->article_a->id, 'article_variant_id' => 0],
                ['article_id' => $this->article_b->id, 'article_variant_id' => $this->negra->id],
            ],
        ];

        if (!is_null($lista)) {
            $body['price_type_id'] = $lista->id;
        }

        return $this->postJson(self::RUTA_RECALCULO, array_merge($body, $extra));
    }

    /**
     * Los renglones guardados de la venta (`article_sale`), indexados por `a` (artículo A) y `b`
     * (artículo B), con precio, cantidad, descuento y variante. Se indexan porque el orden de las
     * filas cambia cada vez que se edita la venta.
     *
     * @return array
     */
    protected function renglones_guardados()
    {
        $resultado = [];

        $filas = DB::table('article_sale')->where('sale_id', $this->venta->id)->orderBy('id')->get();

        foreach ($filas as $fila) {

            $clave = ((int) $fila->article_id === (int) $this->article_a->id) ? 'a' : 'b';

            $resultado[$clave] = [
                'price'    => (float) $fila->price,
                'amount'   => (float) $fila->amount,
                'discount' => (float) $fila->discount,
                'variant'  => (int) $fila->article_variant_id,
            ];
        }

        return $resultado;
    }

    // ------------------------------------------------------------------------------------------
    // Fotos y saldos
    // ------------------------------------------------------------------------------------------

    /**
     * Foto de todo lo que la acción puede tocar o NO debe tocar: la foto cruda de la venta y sus
     * cuentas, más el pedido (total y renglones), la lista del cliente, el stock de A y de la variante
     * y la cantidad de movimientos de stock.
     *
     * @return array
     */
    protected function foto_de_referencia()
    {
        $foto = $this->foto_cruda($this->venta, [$this->cliente]);

        $foto['order_total']        = (string) DB::table('orders')->where('id', $this->pedido->id)->value('total');
        $foto['article_order']      = DB::table('article_order')->where('order_id', $this->pedido->id)->orderBy('id')->get()->map(function ($f) { return (array) $f; })->all();
        $foto['client_price_type']  = DB::table('clients')->where('id', $this->cliente->id)->value('price_type_id');
        $foto['stock_a']            = (float) DB::table('articles')->where('id', $this->article_a->id)->value('stock');
        $foto['stock_negra']        = (float) DB::table('article_variants')->where('id', $this->negra->id)->value('stock');
        $foto['stock_movements']    = StockMovement::count();

        return $foto;
    }

    /**
     * Σ debe − Σ haber crudo del cliente en pesos (sin usar ninguna función del sistema).
     *
     * @return float
     */
    protected function saldo_crudo()
    {
        $cuenta = $this->cuenta($this->cliente, self::PESOS);

        $suma = 0.0;

        $filas = DB::table('current_acounts')
                    ->where('credit_account_id', $cuenta->id)
                    ->where('is_provisorio', 0)
                    ->get();

        foreach ($filas as $fila) {
            $suma += (float) $fila->debe - (float) $fila->haber;
        }

        return $suma;
    }

    /**
     * Afirma que NADA cambió respecto de la foto de referencia (un rechazo no deja rastros).
     *
     * @param  string  $contexto
     * @return void
     */
    protected function assert_sin_cambios($contexto)
    {
        $this->assertEquals($this->foto_inicial, $this->foto_de_referencia(), $contexto.': el rechazo dejó cambios en la venta, el pedido, la cuenta corriente o el stock.');
    }

    // ------------------------------------------------------------------------------------------
    // Empleados
    // ------------------------------------------------------------------------------------------

    /**
     * Crea un empleado del dueño con los permisos dados y autentica la sesión con él.
     *
     * @param  array  $slugs  Permisos que se le asignan.
     * @param  int  $admin_access  1 = empleado administrador.
     * @return \App\Models\User
     */
    protected function actuar_como_empleado($slugs, $admin_access = 0)
    {
        $empleado = User::create([
            'name'         => 'zz Empleado cambio de lista',
            'email'        => 'zz-cambio-de-lista-'.uniqid().'@test.local',
            'password'     => Hash::make('secret'),
            'status'       => 'commerce',
            'owner_id'     => $this->usuario->id,
            'admin_access' => $admin_access,
        ]);

        foreach ($slugs as $slug) {

            $permiso = PermissionEmpresa::unguarded(function () use ($slug) {
                return PermissionEmpresa::firstOrCreate(['slug' => $slug], ['name' => $slug]);
            });

            $empleado->permissions()->attach($permiso->id);
        }

        $this->app['auth']->forgetGuards();
        $this->actingAs($empleado->fresh(), 'web');

        return $empleado;
    }

    /**
     * Vuelve a autenticar al dueño del fixture.
     *
     * @return void
     */
    protected function actuar_como_dueno()
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->usuario->fresh(), 'web');
    }
}
