<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Models\Article;
use App\Models\PdfColumnProfile;
use App\Models\PriceType;
use App\Models\User;
use Illuminate\Support\Facades\DB;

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

    /** Extensión de precios por categoría (cuenta tipo Gol al Norte, flag `listas_de_precio` apagado). */
    const EXTENSION_BY_CATEGORY = 'lista_de_precios_por_categoria';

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
     * Con el flag `listas_de_precio` prendido hay lista fija solo si: el diseño es de artículos,
     * tiene `price_type_id` y la lista existe y es del dueño (si el negocio no usa listas o la lista
     * se borró, el diseño se trata como uno sin lista).
     *
     * En el "modo listas por extensión" (flag apagado + precios por categoría/rango, ver
     * `uses_list_mode_by_extension()`; misión soporte-t179-m47) la lista efectiva es la del diseño si
     * tiene una vigente y, si no, la de `$requested_price_type_id` (`?price_type_id=` de la URL) cuando
     * es una lista del dueño. Una lista pedida que no es del dueño no se resuelve acá: el controlador
     * la rechaza antes con `requested_price_type_is_invalid()`.
     *
     * @param \App\Models\PdfColumnProfile $profile                  Diseño de PDF.
     * @param \App\Models\User|null        $user                     Usuario autenticado (dueño o empleado).
     * @param mixed                          $requested_price_type_id  `?price_type_id=` del pedido (solo cuenta en modo por extensión).
     * @return \App\Models\PriceType|null
     */
    public static function fixed_price_type(PdfColumnProfile $profile, $user, $requested_price_type_id = null)
    {
        if ($profile->model_name !== 'article') {
            return null;
        }

        if (is_null($user)) {
            return null;
        }

        /** Atributo leído con tolerancia: la columna puede no existir todavía (código sin migrar). */
        $price_type_id = $profile->getAttribute('price_type_id');

        $has_profile_list = ! is_null($price_type_id) && (int) $price_type_id > 0;

        if (UserHelper::uses_listas_de_precio($user)) {
            if (! $has_profile_list) {
                return null;
            }

            /** El dueño de las listas: el del diseño (un empleado imprime con los diseños de su dueño). */
            return PriceType::where('id', (int) $price_type_id)
                ->where('user_id', $profile->user_id)
                ->first();
        }

        /** Flag apagado: solo hay lista fija en el modo por extensión. */
        if (! self::uses_list_mode_by_extension($user)) {
            return null;
        }

        if ($has_profile_list) {
            $profile_list = PriceType::where('id', (int) $price_type_id)
                ->where('user_id', $profile->user_id)
                ->first();

            if (! is_null($profile_list)) {
                return $profile_list;
            }
        }

        return self::requested_price_type($requested_price_type_id, $user);
    }

    /**
     * El dueño de la cuenta a partir de cualquier usuario (un empleado usa la configuración de su dueño).
     *
     * @param \App\Models\User|null $user Dueño o empleado.
     * @return \App\Models\User|null
     */
    protected static function owner_of($user)
    {
        if (is_null($user)) {
            return null;
        }

        if ($user->owner_id) {
            $owner = $user->owner ?? User::find($user->owner_id);

            return $owner ? $owner : null;
        }

        return $user;
    }

    /**
     * ¿La cuenta está en el "modo listas por extensión"?: flag `listas_de_precio` apagado + la
     * extensión de precios por categoría o por rango de cantidad vendida + alguna lista que no sea la
     * «Precio final» sola (misión soporte-t179-m47; es el criterio de "otro modo de listas" de
     * MigrarAListaPrecioFinal, caso Gol al Norte). Siempre se resuelve contra el DUEÑO.
     *
     * @param \App\Models\User|null $user Dueño o empleado.
     * @return bool
     */
    public static function uses_list_mode_by_extension($user)
    {
        $owner = self::owner_of($user);

        if (is_null($owner) || (bool) $owner->listas_de_precio) {
            return false;
        }

        if (
            ! UserHelper::hasExtencion(self::EXTENSION_BY_CATEGORY, $owner)
            && ! UserHelper::hasExtencion(PriceTypeHelper::EXTENCION_RANGOS, $owner)
        ) {
            return false;
        }

        return ! PriceTypeHelper::solo_lista_precio_final($owner);
    }

    /**
     * La lista del dueño que corresponde al `?price_type_id=` pedido, o null (vacío, basura, de otro
     * dueño o inexistente).
     *
     * @param mixed                    $requested_price_type_id Valor crudo de la URL.
     * @param \App\Models\User|null  $user                    Dueño o empleado.
     * @return \App\Models\PriceType|null
     */
    protected static function requested_price_type($requested_price_type_id, $user)
    {
        $owner = self::owner_of($user);

        if (is_null($owner)) {
            return null;
        }

        /** Solo enteros positivos: 'abc', '', '0', '-1' y decimales no son una lista. */
        if (is_bool($requested_price_type_id) || (! is_int($requested_price_type_id) && ! (is_string($requested_price_type_id) && ctype_digit($requested_price_type_id)))) {
            return null;
        }

        if ((int) $requested_price_type_id <= 0) {
            return null;
        }

        return PriceType::where('id', (int) $requested_price_type_id)
            ->where('user_id', $owner->id)
            ->first();
    }

    /**
     * ¿El `?price_type_id=` pedido hay que rechazarlo (404)? Solo en el modo por extensión: si trae
     * algo (distinto de vacío) que no es una lista del dueño, no se imprime en silencio el precio
     * general. Con el flag prendido o sin la extensión no se valida nada (idéntico a hoy).
     *
     * @param mixed                   $requested_price_type_id `?price_type_id=` del pedido.
     * @param \App\Models\User|null $user                    Dueño o empleado.
     * @return bool
     */
    public static function requested_price_type_is_invalid($requested_price_type_id, $user)
    {
        if (is_null($requested_price_type_id) || $requested_price_type_id === '') {
            return false;
        }

        if (! self::uses_list_mode_by_extension($user)) {
            return false;
        }

        return is_null(self::requested_price_type($requested_price_type_id, $user));
    }

    /**
     * Resumen para el aviso de artículos sin precio en la lista (endpoint `sin-precio-de-lista`).
     *
     * Una sola consulta cuenta, entre los artículos del dueño de `$ids`, cuántos hay y cuántos no
     * tienen pivote de la lista en juego o lo tienen con `final_price` null (los que el PDF imprime
     * con la celda vacía). Sin lista en juego (diseño sin lista y sin `?price_type_id=`, o negocio sin
     * listas) devuelve `sin_precio` 0 y `lista` null. No carga modelos ni imágenes.
     *
     * @param \App\Models\PdfColumnProfile $profile                  Diseño de PDF.
     * @param \App\Models\User|null        $user                     Dueño o empleado autenticado.
     * @param mixed                          $requested_price_type_id  `?price_type_id=` del pedido.
     * @param int[]                          $ids                      Ids de artículos a imprimir.
     * @param int                            $owner_id                 Dueño de los artículos.
     * @return array {sin_precio:int, total:int, lista:string|null}
     */
    public static function missing_price_summary(PdfColumnProfile $profile, $user, $requested_price_type_id, array $ids, $owner_id)
    {
        $price_type = self::fixed_price_type($profile, $user, $requested_price_type_id);

        $pivot_table = (new Article())->price_types()->getTable();

        $total = 0;
        $without_price = 0;

        /** En tandas para que un filtrado enorme no arme un IN gigante. */
        foreach (array_chunk($ids, 2000) as $chunk) {
            $query = Article::where('user_id', $owner_id)->whereIn('id', $chunk);

            if (is_null($price_type)) {
                $total += $query->count();
                continue;
            }

            $row = $query->selectRaw(
                'COUNT(*) as total, SUM(CASE WHEN EXISTS (SELECT 1 FROM '.$pivot_table.' pt WHERE pt.article_id = articles.id AND pt.price_type_id = ? AND pt.final_price IS NOT NULL) THEN 0 ELSE 1 END) as without_price',
                [(int) $price_type->id]
            )->toBase()->first();

            $total += (int) $row->total;
            $without_price += (int) $row->without_price;
        }

        return [
            'sin_precio' => $without_price,
            'total'      => $total,
            'lista'      => is_null($price_type) ? null : $price_type->name,
        ];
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
        $fixed_price_type = self::fixed_price_type($profile, $user, $requested_price_type_id);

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
        /**
         * Modo por extensión (flag apagado): `resolver_precio_de_venta` devuelve `final_price`, así
         * que se lee directo el pivote de ESA lista, el mismo que usa el Excel. Sin pivote o con
         * `final_price` null devuelve null (celda vacía).
         */
        if (! UserHelper::uses_listas_de_precio($user)) {
            $pivot_price_type = $article->relationLoaded('price_types')
                ? $article->price_types->firstWhere('id', (int) $price_type->id)
                : $article->price_types()->where('price_type_id', $price_type->id)->first();

            if (is_null($pivot_price_type) || is_null($pivot_price_type->pivot->final_price)) {
                return null;
            }

            return $pivot_price_type->pivot->final_price;
        }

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
