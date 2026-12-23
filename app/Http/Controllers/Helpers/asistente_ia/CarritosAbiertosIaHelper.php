<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\cart\CartStockAdjustmentHelper;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los carritos abiertos de la tienda online para el asistente (misión asistente-diario-20261223, AB2).
 *
 * EL CASO REAL (Pesca Mayorista, conv 169): el dueño preguntó por los carritos abiertos y el asistente miró las cajas y después los
 * pedidos, porque ninguna herramienta leía `carts`.
 *
 * «Abierto» es lo mismo que en la tienda (tienda-api, `CartController::lastCart`): del negocio, sin `order_id` (al confirmar el pedido
 * queda con él) y con al menos un renglón (la tienda borra el carrito que se queda vacío). La tabla es compartida con la tienda: acá
 * SÓLO se lee.
 *
 * PHP 7.4: sin match, str_contains, operador nullsafe, argumentos nombrados ni union types.
 */
class CarritosAbiertosIaHelper
{
    /** Cuántos carritos se listan si no piden otra cantidad. */
    const LIMITE_POR_DEFECTO = 10;

    /** El máximo de carritos de una lista. */
    const LIMITE_MAXIMO = 50;

    /** El máximo de renglones que se muestran de cada carrito. */
    const RENGLONES_POR_CARRITO = 20;

    /**
     * Las tablas de renglones: tipo que ve el modelo => [tabla pivot, columna del ítem, tabla del ítem, nombre si falta]. Las de combos
     * y promos pueden no existir en bases viejas.
     */
    const TABLAS_DE_RENGLONES = [
        'articulo' => ['article_cart', 'article_id', 'articles', 'Artículo borrado'],
        'combo'    => ['cart_combo', 'combo_id', 'combos', 'Combo borrado'],
        'promo'    => ['cart_promocion_vinoteca', 'promocion_vinoteca_id', 'promocion_vinotecas', 'Promo borrada'],
    ];

    /**
     * Los carritos abiertos del negocio, del más nuevo al más viejo, con los totales de TODOS los que cumplen (no sólo de los listados).
     *
     * @param  int  $owner_id  El negocio dueño de la conversación.
     * @param  array  $input  `limite` (1 a 50, por defecto 10) y `dias` (sólo con actividad en los últimos N días).
     * @return array<string, mixed>
     */
    public static function consultar($owner_id, array $input): array
    {
        /* Cuántos se listan, acotado. */
        $limite = isset($input['limite']) ? (int) $input['limite'] : self::LIMITE_POR_DEFECTO;
        $limite = max(1, min(self::LIMITE_MAXIMO, $limite));

        /* Sólo las tablas de renglones que esta base tiene. */
        $tablas = array_filter(self::TABLAS_DE_RENGLONES, function ($tabla) {
            return Schema::hasTable($tabla[0]);
        });

        $abiertos = self::abiertos((int) $owner_id, $tablas);

        /* Con `dias`, sólo los que se tocaron en ese plazo. */
        if (isset($input['dias']) && (int) $input['dias'] > 0) {

            $abiertos->where('c.updated_at', '>=', Carbon::now()->subDays((int) $input['dias']));
        }

        $cantidad = (clone $abiertos)->count();

        /* La plata de todos: el total guardado del carrito o, si está en null, la suma de sus renglones. */
        $total = (float) (clone $abiertos)->selectRaw('COALESCE(SUM(' . self::sql_del_total($tablas) . '), 0) as total')->value('total');

        /* Los que la tienda todavía considera vivos para ajustar por stock. */
        $recientes = (clone $abiertos)
            ->where('c.updated_at', '>=', Carbon::now()->subDays(CartStockAdjustmentHelper::ACTIVE_CART_DAYS))
            ->count();

        $filas = (clone $abiertos)
            ->leftJoin('buyers as b', 'b.id', '=', 'c.buyer_id')
            ->orderByDesc('c.updated_at')
            ->orderByDesc('c.id')
            ->limit($limite)
            ->select('c.id', 'c.total', 'c.payment_id', 'c.updated_at', 'c.created_at', 'b.id as buyer', 'b.name', 'b.surname', 'b.phone', 'b.email')
            ->get();

        $renglones = self::renglones($filas->pluck('id')->all(), $tablas);

        $carritos = [];

        foreach ($filas as $fila) {

            $del_carrito = isset($renglones[$fila->id]) ? $renglones[$fila->id] : [];

            $comprador = is_null($fila->buyer) ? '' : trim($fila->name . ' ' . $fila->surname);

            /* El total calculado usa TODOS los renglones, también los que no entran en la lista. */
            $total_del_carrito = $fila->total;

            if (is_null($total_del_carrito)) {

                $total_del_carrito = 0;

                foreach ($del_carrito as $renglon) {
                    $total_del_carrito += $renglon['cantidad'] * $renglon['precio'];
                }
            }

            $carritos[] = [
                'carrito_id'          => (int) $fila->id,
                'comprador'           => $comprador !== '' ? $comprador : 'Sin identificar (visitante)',
                'telefono'            => $fila->phone ?: null,
                'email'               => $fila->email ?: null,
                'renglones'           => array_slice($del_carrito, 0, self::RENGLONES_POR_CARRITO),
                'renglones_en_total'  => count($del_carrito),
                'total'               => round((float) $total_del_carrito, 2),
                'pago_iniciado'       => !is_null($fila->payment_id),
                'ultima_actividad'    => self::fecha($fila->updated_at),
                'creado'              => self::fecha($fila->created_at),
            ];
        }

        return [
            'ok'                       => true,
            'carritos_abiertos'        => $cantidad,
            'total_en_pesos'           => round($total, 2),
            'con_actividad_en_15_dias' => $recientes,
            'carritos_en_esta_lista'   => count($carritos),
            'hay_mas'                  => $cantidad > count($carritos),
            'carritos'                 => $carritos,
            'nota'                     => $cantidad === 0
                ? 'No hay carritos abiertos en la tienda online: los carritos que terminaron en pedido están en los pedidos de la tienda.'
                : 'Son los carritos de la tienda online que los compradores armaron y no terminaron en pedido (no son las cajas ni los pedidos).',
        ];
    }

    /**
     * La consulta base: carritos del negocio sin pedido y con al menos un renglón en alguna de las tablas.
     *
     * @param  int  $owner_id
     * @param  array  $tablas  Las de TABLAS_DE_RENGLONES que existen.
     * @return \Illuminate\Database\Query\Builder
     */
    protected static function abiertos($owner_id, array $tablas)
    {
        return DB::table('carts as c')
            ->where('c.user_id', $owner_id)
            ->whereNull('c.order_id')
            ->where(function ($algun_renglon) use ($tablas) {

                foreach ($tablas as $tabla) {

                    $algun_renglon->orWhereExists(function ($existe) use ($tabla) {
                        $existe->select(DB::raw(1))->from($tabla[0])->whereColumn($tabla[0] . '.cart_id', 'c.id');
                    });
                }
            });
    }

    /**
     * La expresión SQL del total de un carrito (alias `c`): su `total` o la suma de cantidad por precio de sus renglones. Los nombres de
     * tabla salen de la constante, nunca de la entrada.
     *
     * @param  array  $tablas
     * @return string
     */
    protected static function sql_del_total(array $tablas): string
    {
        $sumas = [];

        foreach ($tablas as $tabla) {
            $sumas[] = 'COALESCE((SELECT SUM(r.amount * r.price) FROM ' . $tabla[0] . ' r WHERE r.cart_id = c.id), 0)';
        }

        return 'COALESCE(c.total, ' . implode(' + ', $sumas) . ')';
    }

    /**
     * Los renglones de los carritos listados, en una consulta por tabla (sin N+1). El nombre sale aunque el ítem esté borrado.
     *
     * @param  array<int, int>  $carritos
     * @param  array  $tablas
     * @return array<int, array<int, array<string, mixed>>>  Por id de carrito.
     */
    protected static function renglones(array $carritos, array $tablas): array
    {
        $renglones = [];

        if (!count($carritos)) {

            return $renglones;
        }

        foreach ($tablas as $tipo => $tabla) {

            list($pivot, $columna, $items, $si_falta) = $tabla;

            $filas = DB::table($pivot . ' as r')
                ->leftJoin($items . ' as i', 'i.id', '=', 'r.' . $columna)
                ->whereIn('r.cart_id', $carritos)
                ->orderBy('r.id')
                ->select('r.cart_id', 'r.amount', 'r.price', 'i.name')
                ->get();

            foreach ($filas as $fila) {

                $renglones[$fila->cart_id][] = [
                    'tipo'     => $tipo,
                    'nombre'   => !is_null($fila->name) && $fila->name !== '' ? $fila->name : $si_falta,
                    'cantidad' => (float) $fila->amount,
                    'precio'   => (float) $fila->price,
                ];
            }
        }

        return $renglones;
    }

    /**
     * Una fecha de la base como «AAAA-MM-DD HH:MM», o null.
     *
     * @param  string|null  $fecha
     * @return string|null
     */
    protected static function fecha($fecha)
    {
        return is_null($fecha) ? null : Carbon::parse($fecha)->format('Y-m-d H:i');
    }
}
