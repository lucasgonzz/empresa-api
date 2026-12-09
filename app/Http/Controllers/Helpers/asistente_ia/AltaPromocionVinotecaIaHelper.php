<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\Article;

/**
 * Alta de una promo de vinoteca desde el chat (misión asistente-diario-20261209, J4).
 *
 * 🔴 EL CASO REAL (Truvari, 👎): el dueño pidió «armá una promoción Mix Alta Gama» y el asistente contestó «no lo puedo armar»:
 * la promo de vinoteca (`PromocionVinoteca`, con las botellas que trae cada una) se crea desde la pantalla con
 * `POST api/promocion-vinoteca`, pero el asistente la trataba como una acción de pantalla genérica sin indicaciones y su prompt
 * sólo decía que las promos «se consultan». No hace falta un endpoint nuevo: este helper ordena el pedido del modelo
 * (el que escribe el modelo y lee la persona) y lo traduce al cuerpo que lee el controlador.
 *
 * El cuerpo que escribe el modelo:
 *   `{name, final_price, cantidad_de_promos (default 1), articulos: [{id, unidades_por_promo}], description?, address_id?}`.
 * El que lee `PromocionVinotecaController@store`:
 *   `{name, final_price, stock = cantidad_de_promos, articles: [{id, pivot: {amount = unidades_por_promo × cantidad, unidades_por_promo}}]}`.
 *
 * Dar de alta la promo DESCUENTA del stock de cada artículo las botellas que arma (`PromocionVinotecaHelper::attach_articles`):
 * por eso siempre pide confirmación. Igual que la pantalla, si el stock no alcanza avisa pero no lo bloquea.
 *
 * PHP 7.4: sin match, nullsafe ni funciones de PHP 8.
 */
class AltaPromocionVinotecaIaHelper
{
    /** El método y la ruta de la acción de pantalla que esta clase prepara. */
    const ACCION = 'PromocionVinotecaController@store';

    /** La extensión que tiene que tener el negocio. */
    const EXTENSION = 'vinoteca';

    /** Cuántos artículos distintos puede traer una promo como máximo. */
    const MAX_ARTICULOS = 20;

    /**
     * Valida el pedido del modelo contra el catálogo del dueño y lo deja normalizado.
     *
     * @param  int  $owner_id  Dueño (nunca Auth).
     * @param  array  $cuerpo  Lo que escribió el modelo.
     * @return array  RespuestaDeCargaIa::faltan() / ::error(), o ['ok' => true, 'nombre', 'precio', 'cantidad', 'descripcion',
     *                'address_id', 'renglones' => [{article, unidades_por_promo}], 'avisos' => [texto]].
     */
    public static function validar($owner_id, array $cuerpo)
    {
        $nombre = isset($cuerpo['name']) ? trim((string) $cuerpo['name']) : '';
        $precio = isset($cuerpo['final_price']) && is_numeric($cuerpo['final_price']) ? (float) $cuerpo['final_price'] : 0.0;
        $articulos = isset($cuerpo['articulos']) && is_array($cuerpo['articulos']) ? array_values($cuerpo['articulos']) : [];

        $faltan = [];

        if ($nombre === '') {

            $faltan[] = 'el nombre de la promo (name)';
        }

        if ($precio <= 0) {

            $faltan[] = 'el precio de venta de cada promo (final_price), mayor a cero';
        }

        if (!count($articulos)) {

            $faltan[] = 'los artículos que trae la promo y cuántas unidades de cada uno por promo (articulos, una lista de {id, unidades_por_promo})';
        }

        if (count($faltan)) {

            return RespuestaDeCargaIa::faltan($faltan);
        }

        $cantidad = isset($cuerpo['cantidad_de_promos']) && $cuerpo['cantidad_de_promos'] !== '' ? $cuerpo['cantidad_de_promos'] : 1;

        if (!is_numeric($cantidad) || (float) $cantidad < 1 || (float) $cantidad != floor((float) $cantidad)) {

            return RespuestaDeCargaIa::error('cantidad_de_promos tiene que ser un número entero de 1 en adelante (cuántas promos se arman ahora).');
        }

        $cantidad = (int) $cantidad;

        if (count($articulos) > self::MAX_ARTICULOS) {

            return RespuestaDeCargaIa::error('Una promo trae hasta ' . self::MAX_ARTICULOS . ' artículos distintos.');
        }

        $renglones = [];
        $vistos = [];
        $avisos = [];

        foreach ($articulos as $pedido) {

            $id = is_array($pedido) && isset($pedido['id']) && is_numeric($pedido['id']) ? (int) $pedido['id'] : 0;
            $unidades = is_array($pedido) && isset($pedido['unidades_por_promo']) && is_numeric($pedido['unidades_por_promo']) ? (float) $pedido['unidades_por_promo'] : 0.0;

            if ($id <= 0 || $unidades <= 0) {

                return RespuestaDeCargaIa::error('Cada artículo de la promo lleva su id y unidades_por_promo mayor a cero.');
            }

            if (isset($vistos[$id])) {

                return RespuestaDeCargaIa::error('El artículo ' . $id . ' está repetido en la promo: sumá sus unidades en un solo renglón.');
            }

            $vistos[$id] = true;

            // Sólo artículos activos del dueño (el SoftDeletes del modelo excluye los borrados).
            $articulo = Article::where('user_id', (int) $owner_id)->where('status', 'active')->where('id', $id)->first();

            if (is_null($articulo)) {

                return RespuestaDeCargaIa::error('El artículo ' . $id . ' no es un artículo activo de este negocio. Buscalo con las consultas de artículos y pasá su id tal cual.');
            }

            $renglones[] = ['article' => $articulo, 'unidades_por_promo' => $unidades];

            // Igual que la pantalla: si no alcanza el stock avisa, pero no lo bloquea.
            $necesarias = $unidades * $cantidad;

            if ((float) $articulo->stock < $necesarias) {

                $avisos[] = $articulo->name . ' tiene ' . self::numero((float) $articulo->stock) . ' y la promo necesita ' . self::numero($necesarias) . ': el stock va a quedar en negativo.';
            }
        }

        return [
            'ok'          => true,
            'nombre'      => $nombre,
            'precio'      => $precio,
            'cantidad'    => $cantidad,
            'descripcion' => isset($cuerpo['description']) ? (string) $cuerpo['description'] : null,
            // La pantalla manda online = 1: sin esto la promo queda NULL y no sale en la tienda. El dueño puede pedir que no salga (en_tienda: false).
            'online'      => self::sale_en_la_tienda($cuerpo),
            'address_id'  => isset($cuerpo['address_id']) && is_numeric($cuerpo['address_id']) ? (int) $cuerpo['address_id'] : null,
            'renglones'   => $renglones,
            'avisos'      => $avisos,
        ];
    }

    /**
     * El cuerpo que lee `PromocionVinotecaController@store`, a partir de lo ya validado.
     *
     * @param  array  $validado  Lo que devolvió validar() (ok).
     * @return array
     */
    public static function cuerpo_del_controlador(array $validado)
    {
        $articles = [];

        foreach ($validado['renglones'] as $renglon) {

            $articles[] = [
                'id'    => (int) $renglon['article']->id,
                'pivot' => [
                    // Las unidades que se descuentan del artículo en total: las de cada promo por las promos que se arman.
                    'amount'             => $renglon['unidades_por_promo'] * $validado['cantidad'],
                    'unidades_por_promo' => $renglon['unidades_por_promo'],
                ],
            ];
        }

        $cuerpo = [
            'name'        => $validado['nombre'],
            'final_price' => $validado['precio'],
            'stock'       => $validado['cantidad'],
            'articles'    => $articles,
        ];

        $cuerpo['online'] = $validado['online'] ? 1 : 0;

        if (!is_null($validado['descripcion'])) {

            $cuerpo['description'] = $validado['descripcion'];
        }

        if (!is_null($validado['address_id'])) {

            $cuerpo['address_id'] = $validado['address_id'];
        }

        return $cuerpo;
    }

    /**
     * Los renglones de la tarjeta: qué promo se arma, qué trae y cuánto stock descuenta de cada artículo.
     *
     * @param  array  $validado  Lo que devolvió validar() (ok).
     * @return array<int, array{etiqueta: string, valor: string}>
     */
    public static function resumen(array $validado)
    {
        $trae = [];
        $descuenta = [];

        foreach ($validado['renglones'] as $renglon) {

            $trae[] = self::numero($renglon['unidades_por_promo']) . '× ' . $renglon['article']->name;
            $descuenta[] = self::numero($renglon['unidades_por_promo'] * $validado['cantidad']) . ' de ' . $renglon['article']->name;
        }

        $renglones = [
            ['etiqueta' => 'Promo', 'valor' => $validado['nombre'] . ' a ' . FormatoIaHelper::monto($validado['precio']) . ' · arma ' . $validado['cantidad']],
            ['etiqueta' => 'Trae por promo', 'valor' => implode(', ', $trae)],
            ['etiqueta' => 'Stock', 'valor' => 'descuenta ' . self::unir($descuenta)],
            ['etiqueta' => 'Sale en la tienda', 'valor' => $validado['online'] ? 'sí' : 'no'],
        ];

        foreach ($validado['avisos'] as $aviso) {

            $renglones[] = ['etiqueta' => 'Atención', 'valor' => $aviso];
        }

        return $renglones;
    }

    /**
     * ¿La promo sale en la tienda? Sí, salvo que el dueño haya pedido que no (`en_tienda` false, «no», 0).
     *
     * @param  array  $cuerpo
     * @return bool
     */
    protected static function sale_en_la_tienda(array $cuerpo)
    {
        if (!array_key_exists('en_tienda', $cuerpo)) {

            return true;
        }

        $valor = $cuerpo['en_tienda'];

        if (is_string($valor)) {

            return !in_array(mb_strtolower(trim($valor)), ['0', 'no', 'false', 'falso'], true);
        }

        return (bool) $valor;
    }

    /**
     * Une una lista con comas y una «y» antes del último: «a», «a y b», «a, b y c».
     *
     * @param  array<int, string>  $partes
     * @return string
     */
    protected static function unir(array $partes)
    {
        if (count($partes) <= 1) {

            return implode('', $partes);
        }

        $ultimo = array_pop($partes);

        return implode(', ', $partes) . ' y ' . $ultimo;
    }

    /**
     * Un número sin ceros de más: 6 en vez de 6,00 y 1,5 en vez de 1,50.
     *
     * @param  float  $numero
     * @return string
     */
    protected static function numero($numero)
    {
        return rtrim(rtrim(number_format((float) $numero, 2, ',', '.'), '0'), ',');
    }
}
