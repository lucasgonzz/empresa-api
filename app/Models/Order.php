<?php

namespace App\Models;

use App\Http\Controllers\Helpers\AjustesDeClienteEsquemaHelper;
use App\Http\Controllers\Helpers\Order\ComboEsquemaHelper;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class Order extends Model
{
    protected $guarded = [];

    /**
     * Misión meta-campanas-agente (E2, enmienda 17): IP, user agent y cookies de Meta del comprador, guardados por
     * tienda-api para el Purchase del servidor. Nunca viajan en una respuesta.
     */
    protected $hidden = ['meta_datos_navegador'];

    /**
     * Los tres json del envío por correo (misión zipnova-envios, 14/9/2026): la cotización que hizo
     * el servidor de la tienda, la opción que eligió el comprador y el destinatario con su dirección.
     * Los escribe `tienda-api` al crear el pedido (copiados del carrito); el ERP los lee para
     * generar el envío en Zipnova y para mostrarlos en el modal del pedido. `envio_precio` y
     * `envio_proveedor` son columnas planas y no necesitan cast.
     *
     * `envio_direccion` (misión formas-envio-direcciones-maps, 19/10/2026): la copia de la
     * dirección de entrega que eligió el comprador, con sus coordenadas, clavada en el pedido para
     * que no cambie si el comprador después edita o borra la dirección guardada
     * (`buyer_addresses`). Se llena cuando `deliver == 1`, sea cual sea la forma de envío. Claves,
     * todas opcionales: `buyer_address_id`, `formatted_address`, `street`, `street_number`,
     * `apartment`, `city`, `province`, `zip_code`, `reference`, `lat`, `lng`, `place_id`. La
     * escribe `tienda-api`; el ERP la lee para la dirección clickeable y el mapa del modal de
     * envío. Viaja en `withAll` por ser columna; un pedido de una tienda vieja la trae en null y
     * el ERP cae a `envio_destino` o a `address` (texto).
     *
     * @var array<string, string>
     */
    protected $casts = [
        'envio_cotizacion' => 'array',
        'envio_opcion'     => 'array',
        'envio_destino'    => 'array',
        'envio_direccion'  => 'array',
        'reserva_stock_web' => 'boolean',
        'reserva_stock_web_consumida' => 'boolean',
        'reserva_stock_web_liberada' => 'boolean',
        'reserva_stock_web_egreso' => 'array',
    ];

    /**
     * `envio` va en el withAll porque el listado de pedidos y el modal lo muestran en cada fila
     * (estado del envío, número de seguimiento). Es un hasOne al más nuevo, así que cuesta una
     * sola consulta para todo el listado.
     *
     * 🔴 `combos.articles` entra por `ComboEsquemaHelper::relaciones_de_combos()` y no como una
     * cadena mas de la lista: en un cliente que todavia no corrio la migracion de `order_combo`,
     * pedirlo a secas tira `Base table or view not found` y el LISTADO DE PEDIDOS deja de abrir.
     * La lista se arma en un array justamente para poder agregarlo condicionalmente.
     */
    function scopeWithAll($query) {

        // `buyer.comercio_city_client` (misión vincular-comprador-desde-pedidos, 24/9/2026): la tabla
        // de Pedidos marca "Sin vincular" al comprador que no tiene un cliente del sistema vivo, y
        // para eso necesita el cliente cargado. Va la relación COMPLETA, sin restringir columnas:
        // `ProcessArchivoDeIntercambioPedidos` lee `->num` y `->price_type_id` de ese cliente. Un
        // cliente borrado (SoftDeletes) llega como null, igual que en `CreateSaleOrderHelper`.
        $relaciones = ['order_status', 'articles.images', 'articles.colors', 'articles.sizes', 'cupon', 'buyer', 'buyer.comercio_city_client', 'payment_method.payment_method_type', 'delivery_zone', 'payment_card_info', 'promocion_vinotecas.images', 'envio'];
        if (Schema::hasTable('medidas_envio_paquetes')) {
            $relaciones[] = 'promocion_vinotecas.medidas_envio';
            if (ComboEsquemaHelper::hay_tabla()) {
                $relaciones[] = 'combos.medidas_envio';
            }
        }

        $query->with(array_merge(
            $relaciones,
            ComboEsquemaHelper::relaciones_de_combos(),
            AjustesDeClienteEsquemaHelper::relaciones_de_pedido()
        ));
    }

    /**
     * Descuentos del cliente con los que la tienda priceó este pedido (misión
     * descuentos-recargos-por-cliente, 23/9/2026), tabla `discount_order`. Los escribe `tienda-api`
     * al crear el pedido; el ERP los muestra en el pedido y se los pasa a la venta al confirmar.
     *
     * `withTrashed()` y `percentage` en el pivot van juntos: si el dueño borra o cambia el
     * descuento después de que entró el pedido, el pedido tiene que seguir mostrando —y la venta
     * recibiendo— el porcentaje con el que se calcularon sus precios, no el de hoy. Sin el
     * `withTrashed()` el descuento borrado desaparecería de la relación y la venta nacería con los
     * renglones mal (ver `CreateSaleOrderHelper::ajustes_del_pedido()`).
     *
     * Leela por `CreateSaleOrderHelper::ajustes_del_pedido()` o con la guarda de
     * `AjustesDeClienteEsquemaHelper`: en una base sin la tabla, acceder a la relación revienta.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    function discounts() {
        return $this->belongsToMany(Discount::class)->withTrashed()->withPivot('percentage');
    }

    /**
     * Recargos del cliente con los que la tienda priceó este pedido, tabla `order_surchage`.
     * Mismo criterio que `discounts()`.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    function surchages() {
        return $this->belongsToMany(Surchage::class)->withTrashed()->withPivot('percentage');
    }

    function promocion_vinotecas() {
        return $this->belongsToMany(PromocionVinoteca::class)->withTrashed()->withPivot('cost', 'price', 'amount', 'notes');
    }

    /**
     * Combos comprados en el pedido (mision combos-y-rangos-de-precio, 16/9/2026).
     *
     * 🔴 LA TABLA VA EXPLICITA. La convencion de Laravel arma el nombre del pivote ordenando los dos
     * modelos alfabeticamente, o sea `combo_order`, y esa tabla NO existe: la migracion de esta
     * mision crea `order_combo`, para que sea gemela de `cart_combo` y quede en la misma familia
     * que `order_promocion_vinoteca`. Sin el segundo argumento, cualquier acceso a esta relacion
     * consulta una tabla inexistente.
     *
     * Las cuatro columnas del pivote son las mismas que declara `articles()` para `article_order` y
     * `promocion_vinotecas()` para `order_promocion_vinoteca`. `cost` hace falta de verdad: es el
     * costo CONGELADO al momento de la compra, y `CreateSaleOrderHelper` lo pasa a la venta para que
     * el margen no se recalcule con el costo de hoy.
     *
     * `withTrashed()` por el mismo motivo que en `Budget::combos()`: `Combo` usa SoftDeletes, y un
     * combo dado de baja despues de vendido tiene que seguir apareciendo en el pedido viejo y en su
     * total. Si desapareciera de la relacion pero siguiera contando en `orders.total`, el pedido
     * quedaria descuadrado sin que nada lo explique.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    function combos() {
        return $this->belongsToMany(Combo::class, 'order_combo')->withTrashed()->withPivot('amount', 'price', 'cost', 'notes');
    }

    function articles() {
        $articulos = $this->belongsToMany(Article::class)
            ->withTrashed()
            ->withPivot('id', 'cost', 'price', 'amount', 'variant_id', 'color_id', 'size_id', 'with_dolar', 'address_id', 'notes');

        if ($this->getConnection()->getSchemaBuilder()->hasColumn('article_order', 'stock_a_consultar')) {
            $articulos->withPivot('stock_a_consultar');
        }

        return $articulos;
    }

    function cart() {
        return $this->hasOne(Cart::class);
    }

    function payment_card_info() {
        return $this->belongsTo('App\Models\PaymentCardInfo');
    }

    function order_status() {
        return $this->belongsTo('App\Models\OrderStatus');
    }

    function cupon() {
        return $this->belongsTo('App\Models\Cupon');
    }

    function buyer() {
        return $this->belongsTo('App\Models\Buyer');
    }

    function payment_method() {
        return $this->belongsTo('App\Models\PaymentMethod');
    }

    function delivery_zone() {
        return $this->belongsTo('App\Models\DeliveryZone');
    }

    function user() {
        return $this->belongsTo('App\Models\User');
    }

    function payment() {
        return $this->hasOne('App\Models\Payment');
    }

    /**
     * El envío generado en Zipnova para este pedido: el MÁS NUEVO, porque un pedido puede tener
     * un envío cancelado (o uno que nunca se pudo crear) y después otro que sí viajó. `latestOfMany()`
     * (Laravel >= 8.42, acá 8.83) resuelve el eager load en una sola consulta, igual que
     * `Buyer::last_message()`.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    function envio() {
        return $this->hasOne(Envio::class)->latestOfMany();
    }

    /**
     * Si el envío de este pedido sale por Zipnova (misión formas-envio-direcciones-maps,
     * 19/10/2026).
     *
     * Hacen falta las DOS cosas:
     *  - `envio_opcion` con algo adentro: el comprador eligió un correo de Zipnova en la tienda.
     *    Todo el ERP decide "es Zipnova" por esta columna; una forma de envío propia (una
     *    `delivery_zone`, por ejemplo "Acordar con el vendedor") NO la escribe nunca.
     *  - `envio_proveedor` vacío o `'zipnova'`. Vacío es el pedido de una tienda que todavía no
     *    escribía el proveedor (compatibilidad del 14/8/2026); cualquier otro valor es un envío
     *    de otro proveedor que no tiene que salir a Zipnova aunque arrastre una `envio_opcion`.
     *
     * Es la única pregunta que se hacen `OrderController::gestionar_envio_zipnova()` (al
     * confirmar y al cancelar) y `EnvioController@generar` (el botón del modal): si dijeran cosas
     * distintas, un pedido podría salir a Zipnova —y cobrarse— por un camino y no por el otro.
     *
     * @return bool
     */
    function envio_va_por_zipnova() {

        if (!is_array($this->envio_opcion) || count($this->envio_opcion) === 0) {
            return false;
        }

        $proveedor = is_null($this->envio_proveedor) ? '' : trim((string) $this->envio_proveedor);

        return $proveedor === '' || strtolower($proveedor) === Envio::PROVEEDOR_ZIPNOVA;
    }

    /**
     * True si el pedido va por Andreani directo (misión envios-andreani, 25/11/2026): el comprador eligió una
     * opción de Andreani en la tienda (`envio_opcion` con algo adentro) y el proveedor guardado es `andreani`.
     *
     * En esta etapa el ERP NO genera la orden ni la etiqueta por la API de Andreani: el pedido queda «A despachar
     * en Andreani» y el comercio lo carga a mano en el portal. Es el complemento de `envio_va_por_zipnova()`, que
     * ya deja afuera cualquier proveedor que no sea Zipnova: un pedido es de uno u otro, nunca de los dos.
     *
     * @return bool
     */
    function envio_va_por_andreani() {

        if (!is_array($this->envio_opcion) || count($this->envio_opcion) === 0) {
            return false;
        }

        $proveedor = is_null($this->envio_proveedor) ? '' : trim((string) $this->envio_proveedor);

        return strtolower($proveedor) === Platform::SLUG_ANDREANI;
    }
}
