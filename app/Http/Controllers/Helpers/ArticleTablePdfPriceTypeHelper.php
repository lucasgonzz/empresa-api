<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Models\PdfColumnProfile;
use App\Models\PriceType;

/**
 * Lista de precios fija de un diseño de PDF de "Lista de artículos" (misión pdf-articulos-listas-cc,
 * ticket #179 de Gol al Norte, 9/12/2026).
 *
 * Un diseño puede quedar atado a una lista (`pdf_column_profiles.price_type_id`): su PDF sale con el
 * precio de ESA lista y la columna de precio lo dice ("Precio Mayorista"). Con lista fija el PDF
 * nunca imprime `articles.final_price` (que en algunos negocios es costo + IVA) ni el precio de otra
 * lista: si el artículo no tiene precio en la lista, la celda queda vacía.
 *
 * Sin lista fija (diseños de siempre, negocio sin listas, lista borrada) todo se comporta como antes.
 */
class ArticleTablePdfPriceTypeHelper
{
    /** Resolvedor de la columna de precio final del catálogo de columnas de artículo. */
    const FINAL_PRICE_RESOLVER = 'article_final_price';

    /**
     * Normaliza el `price_type_id` que llega del formulario antes de guardarlo.
     *
     * Solo se guarda el id de una lista que existe y es del dueño, y solo en un diseño de artículo.
     * Vacío, 0, no numérico, inexistente, ajeno o de otro tipo de diseño devuelve null (sin error:
     * es un select, no hay texto que corregir).
     *
     * @param mixed       $value     Valor crudo del request.
     * @param int         $owner_id  Dueño del diseño (userId()).
     * @param string|null $model_name Tipo de diseño ('article', 'sale', ...).
     * @return int|null  Id de la lista del dueño o null.
     */
    public static function normalize_price_type_id($value, $owner_id, $model_name)
    {
        if ($model_name !== 'article') {
            return null;
        }

        /** Solo enteros positivos: 'abc', '', 0, arreglos y decimales se descartan. */
        if (is_bool($value) || (! is_int($value) && ! (is_string($value) && ctype_digit($value)))) {
            return null;
        }

        $price_type_id = (int) $value;

        if ($price_type_id <= 0) {
            return null;
        }

        $exists = PriceType::where('id', $price_type_id)
            ->where('user_id', $owner_id)
            ->exists();

        return $exists ? $price_type_id : null;
    }

    /**
     * La lista fija del diseño, o null si el diseño no tiene una vigente.
     *
     * Hay lista fija solo si: el diseño es de artículos, tiene `price_type_id`, el negocio usa listas
     * de precio y la lista existe y es del dueño. Si no (negocio sin listas, lista borrada) el diseño
     * se trata como un diseño sin lista.
     *
     * @param \App\Models\PdfColumnProfile $profile Diseño de PDF.
     * @param \App\Models\User|null        $user    Usuario autenticado (dueño o empleado).
     * @return \App\Models\PriceType|null
     */
    public static function fixed_price_type(PdfColumnProfile $profile, $user)
    {
        if ($profile->model_name !== 'article') {
            return null;
        }

        /** Atributo leído con tolerancia: la columna puede no existir todavía (código sin migrar). */
        $price_type_id = $profile->getAttribute('price_type_id');

        if (is_null($price_type_id) || (int) $price_type_id <= 0) {
            return null;
        }

        if (is_null($user) || ! UserHelper::uses_listas_de_precio($user)) {
            return null;
        }

        /** El dueño de las listas: el del diseño (un empleado imprime con los diseños de su dueño). */
        return PriceType::where('id', (int) $price_type_id)
            ->where('user_id', $profile->user_id)
            ->first();
    }

    /**
     * Id de la lista con la que hay que cargar y resolver los precios del PDF.
     *
     * Con lista fija manda el diseño aunque la URL traiga otra `price_type_id`; sin lista fija, la
     * del pedido, como hasta hoy.
     *
     * @param \App\Models\PdfColumnProfile $profile                   Diseño de PDF.
     * @param mixed                        $requested_price_type_id  `?price_type_id=` del pedido.
     * @param \App\Models\User|null        $user                     Usuario autenticado.
     * @return mixed  Id de la lista fija, o el del pedido tal como vino (puede ser null o '').
     */
    public static function effective_price_type_id(PdfColumnProfile $profile, $requested_price_type_id, $user)
    {
        $fixed_price_type = self::fixed_price_type($profile, $user);

        if (! is_null($fixed_price_type)) {
            return $fixed_price_type->id;
        }

        return $requested_price_type_id;
    }

    /**
     * Precio final de un artículo en la lista fija del diseño.
     *
     * Reutiliza el resolvedor único de precio de venta y solo acepta su resultado si salió de ESA
     * lista. Si el artículo no tiene la lista o su pivot no tiene precio, devuelve null (celda
     * vacía): nunca cae a `articles.final_price` ni a otra lista, así el costo + IVA no puede salir
     * bajo el rótulo de la lista.
     *
     * @param \App\Models\Article   $article    Artículo (con o sin `price_types` cargado).
     * @param \App\Models\User|null $user       Usuario autenticado.
     * @param \App\Models\PriceType $price_type Lista fija del diseño.
     * @return float|string|null  Precio de la lista o null si el artículo no lo tiene.
     */
    public static function final_price_for_fixed_list($article, $user, PriceType $price_type)
    {
        $resolved = ArticlePricesHelper::resolver_precio_de_venta($article, $user, $price_type->id);

        if (($resolved['origen'] ?? null) !== 'lista') {
            return null;
        }

        if ((int) ($resolved['price_type_id'] ?? 0) !== (int) $price_type->id) {
            return null;
        }

        return $resolved['final_price'];
    }

    /**
     * Rótulo del encabezado de una columna del PDF.
     *
     * Para la columna de precio final con lista fija suma el nombre de la lista ("Precio" pasa a
     * "Precio Mayorista"); cualquier otra columna, o un diseño sin lista, conserva su rótulo.
     *
     * @param string                    $label          Rótulo de la opción de columna.
     * @param string                    $value_resolver Resolvedor de la columna.
     * @param \App\Models\PriceType|null $price_type    Lista fija del diseño (null = sin lista).
     * @return string
     */
    public static function column_label($label, $value_resolver, $price_type)
    {
        if (is_null($price_type) || $value_resolver !== self::FINAL_PRICE_RESOLVER) {
            return $label;
        }

        return $label.' '.$price_type->name;
    }
}
