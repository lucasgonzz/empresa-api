<?php

namespace App\Http\Controllers\Helpers\sale;

use App\Http\Controllers\Helpers\PriceTypeHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\Article;
use App\Models\PriceType;

/**
 * Misión soporte-t205-m68 (ticket #205): cambio de lista de precios EN BLOQUE de una venta que viene
 * de un pedido web, con la acción «Recalcular precios» de «Actualizar venta».
 *
 * Es la regla ÚNICA del servidor, y la usan dos puertas:
 *  - el endpoint de la m62 (`articulos-para-recalcular-precios`), que con `price_type_id` marca cada
 *    fila con `precio_en_lista` para que la SPA muestre la vista previa;
 *  - la validación del `PUT api/sale/{id}` cuando llega `cambio_de_lista_de_precios`, que frena antes
 *    de abrir la transacción un cambio parcial de lista.
 *
 * Es de SÓLO LECTURA: no escribe nada ni abre transacciones.
 */
class SaleRepricingHelper
{
    /**
     * Valor de `motivo` de todos los rechazos del cambio de lista (código de error que la SPA lee).
     *
     * @var string
     */
    const MOTIVO_CAMBIO_DE_LISTA = 'cambio_de_lista';

    /**
     * Motivo de un renglón de artículo que no tiene precio comprobable en la lista elegida.
     *
     * @var string
     */
    const MOTIVO_SIN_PRECIO = 'sin_precio_en_la_lista';

    /**
     * Motivo de un renglón combo (los combos no se pasan de lista).
     *
     * @var string
     */
    const MOTIVO_COMBO = 'combo';

    /**
     * Motivo de un renglón cuyo artículo no existe o es de otro dueño.
     *
     * @var string
     */
    const MOTIVO_ARTICULO = 'articulo_no_encontrado';

    /**
     * Motivo de un renglón cuya variante no pertenece al artículo.
     *
     * @var string
     */
    const MOTIVO_VARIANTE = 'variante_no_encontrada';

    /**
     * Mensaje cuando la lista pedida no es una lista del negocio.
     *
     * @var string
     */
    const MENSAJE_LISTA_INEXISTENTE = 'La lista de precios elegida no existe en este negocio.';

    /**
     * Indica si un artículo tiene un precio COMPROBABLE en una lista.
     *
     * Es el espejo de `aplicar_tipos_de_precio` de la SPA (generals.js), con una diferencia: cuando el
     * dato falta, acá dice que NO, en vez de dejar pasar el precio anterior sin avisar.
     *  - Si el negocio vende en dólares y el artículo tiene alguna fila en `price_type_monedas`, tiene
     *    que existir la fila (lista, moneda) con `final_price` no nulo y mayor que 0.
     *  - Si no, tiene que existir la lista en `price_types` con `pivot.final_price` no nulo y > 0.
     * Las variantes no tienen precio por lista: se mira el artículo, igual que VENDER.
     *
     * @param  \App\Models\Article  $article        Artículo con `price_types` y `price_type_monedas` cargados.
     * @param  int                  $price_type_id  Lista elegida.
     * @param  int|null             $moneda_id      Moneda de la venta (nulo o 0 se lee como 1, pesos).
     * @param  \App\Models\User     $owner          Dueño del negocio (decide si vende en dólares).
     * @return bool
     */
    public static function has_price_in_list($article, $price_type_id, $moneda_id, $owner)
    {
        // Moneda de la venta; sin dato, pesos (igual que la SPA).
        $moneda_id = (int) $moneda_id > 0 ? (int) $moneda_id : 1;

        // Con ventas en dólares y filas por moneda en el artículo, manda la fila de la moneda.
        if (UserHelper::hasExtencion('ventas_en_dolares', $owner) && $article->price_type_monedas->count() > 0) {

            $moneda_row = $article->price_type_monedas
                                ->where('price_type_id', (int) $price_type_id)
                                ->where('moneda_id', $moneda_id)
                                ->first();

            return !is_null($moneda_row) && self::is_valid_price($moneda_row->final_price);
        }

        // En cualquier otro caso, el precio final del pivot de la lista.
        $price_type = $article->price_types->firstWhere('id', (int) $price_type_id);

        return !is_null($price_type) && self::is_valid_price($price_type->pivot->final_price);
    }

    /**
     * Un precio es comprobable si es numérico y mayor que 0 (nulo y 0 cuentan como «sin precio»).
     *
     * @param  mixed  $price
     * @return bool
     */
    protected static function is_valid_price($price)
    {
        return !is_null($price) && is_numeric($price) && (float) $price > 0;
    }

    /**
     * Devuelve la lista de precios del dueño, o null si no existe o es de otro negocio.
     *
     * @param  mixed  $price_type_id  Id tal como llega del request.
     * @param  int    $owner_id       Dueño del negocio.
     * @return \App\Models\PriceType|null
     */
    public static function owner_price_type($price_type_id, $owner_id)
    {
        $price_type_id = PriceTypeHelper::normalizar_price_type_id($price_type_id);

        if (is_null($price_type_id)) {
            return null;
        }

        return PriceType::where('id', $price_type_id)
                    ->where('user_id', $owner_id)
                    ->first();
    }

    /**
     * Indica si el usuario autenticado puede cambiar la lista de una venta: es administrador (dueño o
     * `admin_access`) o, siendo empleado, tiene `sale.update` y NO tiene la prohibición
     * `vender.prohibir_camibar_lista_de_precios`.
     *
     * @param  \App\Models\User  $auth_user  Usuario que hace el pedido (no el dueño).
     * @return bool
     */
    public static function user_can_change_list($auth_user)
    {
        if (is_null($auth_user->owner_id) || $auth_user->admin_access) {
            return true;
        }

        $permissions = $auth_user->permissions;

        return $permissions->contains('slug', 'sale.update')
            && !$permissions->contains('slug', 'vender.prohibir_camibar_lista_de_precios');
    }

    /**
     * Valida el cambio de lista en bloque de un `PUT api/sale/{id}` (antes de abrir la transacción).
     *
     * Orden: permiso (403), venta de pedido web (422), lista del negocio (422) y precio comprobable de
     * cada renglón (422 con el detalle). Servicios y promociones no se evalúan.
     *
     * @param  \Illuminate\Http\Request  $request     PUT de la venta.
     * @param  \App\Models\Sale          $sale        Venta a actualizar.
     * @param  \App\Models\User          $auth_user   Usuario que hace el pedido.
     * @param  \App\Models\User          $owner       Dueño del negocio.
     * @param  int|null                  $moneda_id   Moneda resuelta del request, o null para usar la de la venta.
     * @return array|null  null si todo está bien; si no, `['status' => int, 'body' => array]`.
     */
    public static function validate_list_change($request, $sale, $auth_user, $owner, $moneda_id)
    {
        // 1. Permiso.
        if (!self::user_can_change_list($auth_user)) {
            return [
                'status' => 403,
                'body'   => [
                    'message'     => 'No tenés permiso para cambiar la lista de precios de esta venta.',
                    'sin_permiso' => true,
                    'motivo'      => self::MOTIVO_CAMBIO_DE_LISTA,
                ],
            ];
        }

        // 2. Sólo ventas vinculadas a un pedido web.
        if ((int) $sale->order_id <= 0) {
            return self::rejection('El cambio de lista en bloque es sólo para ventas de pedidos web.');
        }

        // 3. La lista tiene que ser del negocio.
        $price_type = self::owner_price_type($request->input('price_type_id'), $owner->id);

        if (is_null($price_type)) {
            return self::rejection(self::MENSAJE_LISTA_INEXISTENTE);
        }

        // 4. Cada renglón de artículo (y los combos) con precio comprobable.
        $items = $request->input('items');
        $items = is_array($items) ? $items : [];

        // Moneda: la del request, si no la de la venta y si no pesos.
        $moneda_id = (int) $moneda_id > 0 ? (int) $moneda_id : ((int) $sale->moneda_id > 0 ? (int) $sale->moneda_id : 1);

        // Una sola consulta con todos los artículos de la venta (sin N+1).
        $article_ids = [];

        foreach ($items as $item) {
            if (is_array($item) && !empty($item['is_article']) && empty($item['is_combo'])) {
                $article_ids[] = (int) ($item['id'] ?? 0);
            }
        }

        $articles = collect();

        if (count($article_ids) > 0) {
            $articles = Article::where('user_id', $owner->id)
                            ->whereIn('id', array_values(array_unique($article_ids)))
                            ->with('price_types', 'price_type_monedas', 'article_variants')
                            ->get()
                            ->keyBy('id');
        }

        // Renglones que no se pueden pasar de lista, con su motivo.
        $blocked_rows = [];

        foreach ($items as $item) {

            if (!is_array($item)) {
                continue;
            }

            $name = (string) ($item['name'] ?? '');

            // Combos: no se pasan de lista, salvo el que se agregó DESPUÉS del cambio (ya viene preciado con la lista vigente).
            if (!empty($item['is_combo'])) {

                if (!self::is_combo_added_after_list_change($item)) {
                    $blocked_rows[] = self::blocked_row(0, 0, $name, self::MOTIVO_COMBO);
                }

                continue;
            }

            // Servicios, promociones y lo que no es artículo no tienen precio de lista.
            if (empty($item['is_article'])) {
                continue;
            }

            $article_id = (int) ($item['id'] ?? 0);
            $variant_id = (int) ($item['article_variant_id'] ?? 0);
            $article = $articles->get($article_id);

            if (is_null($article)) {
                $blocked_rows[] = self::blocked_row($article_id, $variant_id, $name, self::MOTIVO_ARTICULO);
                continue;
            }

            // La variante, si viene, tiene que ser del artículo.
            if ($variant_id > 0 && is_null($article->article_variants->firstWhere('id', $variant_id))) {
                $blocked_rows[] = self::blocked_row($article_id, $variant_id, $name, self::MOTIVO_VARIANTE);
                continue;
            }

            if (!self::has_price_in_list($article, $price_type->id, $moneda_id, $owner)) {
                $blocked_rows[] = self::blocked_row($article_id, $variant_id, $name, self::MOTIVO_SIN_PRECIO);
            }
        }

        if (count($blocked_rows) === 0) {
            return null;
        }

        // Nombres de los renglones para el mensaje, sin repetir.
        $names = [];

        foreach ($blocked_rows as $blocked_row) {
            if ($blocked_row['name'] !== '' && !in_array($blocked_row['name'], $names, true)) {
                $names[] = $blocked_row['name'];
            }
        }

        $rejection = self::rejection(
            'No se guardó el cambio de lista: estos renglones no tienen precio en «' . $price_type->name . '»: '
            . implode(', ', $names) . '. Cargales precio en esa lista o sacalos de la venta.'
        );

        $rejection['body']['renglones_sin_precio'] = $blocked_rows;

        return $rejection;
    }

    /**
     * Indica si un renglón combo lo agregó el vendedor DESPUÉS de aplicar el cambio de lista.
     *
     * La SPA lo marca con `added_after_list_change: true` (Vender ya lo precia con la lista vigente, que es
     * la nueva), por lo que no hay precio viejo que revalidar. Un combo sin la marca viene de la venta
     * guardada con la lista anterior y sigue bloqueando.
     *
     * @param  array  $item  Renglón del request.
     * @return bool
     */
    protected static function is_combo_added_after_list_change(array $item)
    {
        return !empty($item['added_after_list_change']) && filter_var($item['added_after_list_change'], FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Arma un rechazo 422 del cambio de lista.
     *
     * @param  string  $message  Texto legible para el comercio.
     * @return array  `['status' => 422, 'body' => [...]]`
     */
    protected static function rejection($message)
    {
        return [
            'status' => 422,
            'body'   => [
                'message' => $message,
                'motivo'  => self::MOTIVO_CAMBIO_DE_LISTA,
            ],
        ];
    }

    /**
     * Arma una fila del detalle `renglones_sin_precio`.
     *
     * @param  int     $article_id
     * @param  int     $variant_id
     * @param  string  $name
     * @param  string  $motivo
     * @return array
     */
    protected static function blocked_row($article_id, $variant_id, $name, $motivo)
    {
        return [
            'article_id'         => $article_id,
            'article_variant_id' => $variant_id,
            'name'               => $name,
            'motivo'             => $motivo,
        ];
    }
}
