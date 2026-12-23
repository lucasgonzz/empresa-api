<?php

namespace App\Http\Controllers\Helpers\remitos;

use App\Http\Controllers\Helpers\UserHelper;
use App\Models\Article;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Guardas de la venta que se entrega por remitos (mision remitos-entregas, a3a).
 *
 * Todo lo que las pantallas de venta (alta, edicion, acopio) necesitan saber de los remitos pasa
 * por aca, para que `SaleController` agregue pocas lineas. REGLA DE COSTO CERO: sin la marca
 * `uses_delivery_notes` en la venta (o sin el flag en el request del alta) ninguna de estas
 * funciones ejecuta una sola consulta de remitos; la marca ya viene cargada con la fila de la venta.
 */
class DeliveryNoteSaleGuardHelper
{
    /** Slug de la extension que gatea el modulo. */
    const EXTENSION = 'remitos_entregas';

    /** Texto del 422 cuando una venta por remitos lleva combos o promociones. */
    const MENSAJE_COMBOS = 'Una venta que se entrega por remitos no puede llevar combos ni promociones: cargalos en otra venta';

    /** Texto del 422 cuando se intenta usar el acopio en una venta por remitos. */
    const MENSAJE_ACOPIO = 'Esta venta se entrega por remitos: usá Remitos';

    /**
     * ¿La venta que se esta creando se entrega por remitos?
     *
     * Sin el flag `uses_delivery_notes` en el request no consulta nada. Con el flag pero sin la
     * extension (o con la columna todavia sin migrar, ventana del deploy) lo ignora: la venta
     * descuenta stock como siempre. Con todo en regla valida que no lleve combos ni promociones.
     *
     * @param \Illuminate\Http\Request $request
     * @return bool
     *
     * @throws \Illuminate\Validation\ValidationException  Si la venta lleva combos o promociones.
     */
    public static function es_venta_por_remitos($request)
    {
        if (!filter_var($request->uses_delivery_notes, FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        if (!UserHelper::hasExtencion(self::EXTENSION)) {
            return false;
        }

        if (!Schema::hasColumn('sales', 'uses_delivery_notes')) {
            return false;
        }

        self::validar_sin_combos($request->items);

        return true;
    }

    /**
     * Marca la venta recien creada como "se entrega por remitos".
     *
     * @param \App\Models\Sale $sale
     * @return void
     */
    public static function marcar_venta($sale)
    {
        $sale->uses_delivery_notes = 1;
        $sale->saveQuietly();
    }

    /**
     * Valida la edicion de una venta por remitos: sin combos ni promociones y ningun articulo por
     * debajo de lo ya remitido. Una venta comun (sin la marca) vuelve null sin consultar nada.
     *
     * @param \App\Models\Sale $sale  La venta ya bloqueada, con sus atributos cargados.
     * @param \Illuminate\Http\Request $request
     * @return string|null  Mensaje del 422, o null si se puede editar.
     */
    public static function motivo_por_el_que_no_se_puede_editar($sale, $request)
    {
        if (empty($sale->uses_delivery_notes)) {
            return null;
        }

        $items = is_array($request->items) ? $request->items : [];

        if (self::lleva_combos($items)) {
            return self::MENSAJE_COMBOS;
        }

        // Nuevo pedido por (articulo, variante) segun lo que manda la SPA.
        $nuevo = [];

        foreach ($items as $item) {

            if (!isset($item['is_article']) || !isset($item['id'])) {
                continue;
            }

            $variante = isset($item['article_variant_id']) ? $item['article_variant_id'] : null;
            $clave = DeliveryNotePendingHelper::key($item['id'], $variante);
            $nuevo[$clave] = (isset($nuevo[$clave]) ? $nuevo[$clave] : 0.0) + (float) (isset($item['amount']) ? $item['amount'] : 0);
        }

        foreach (DeliveryNotePendingHelper::items_de_venta($sale->id) as $renglon) {

            if ($renglon['delivered'] <= 0) {
                continue;
            }

            $clave = DeliveryNotePendingHelper::key($renglon['article_id'], $renglon['article_variant_id']);
            $queda = isset($nuevo[$clave]) ? round($nuevo[$clave], 2) : 0.0;

            if ($queda >= $renglon['delivered']) {
                continue;
            }

            $nombre = self::nombre_de_articulo($renglon['article_id']);

            if (!isset($nuevo[$clave])) {
                return 'Del artículo '.$nombre.' ya se remitieron '.DeliveryNoteHelper::cantidad_corta($renglon['delivered']).': no podés quitarlo de la venta';
            }

            return 'Del artículo '.$nombre.' ya se remitieron '.DeliveryNoteHelper::cantidad_corta($renglon['delivered']).': no podés dejarlo en '.DeliveryNoteHelper::cantidad_corta($queda);
        }

        return self::motivo_por_servicios_remitidos($sale, $items);
    }

    /**
     * Misma guarda que la de los articulos, para los SERVICIOS ya remitidos de la venta (mision
     * soporte-t251-m88): un servicio con remitos vigentes no se puede quitar de la venta ni dejar por debajo de
     * lo remitido. No depende de la opcion del dueño (aunque la apague, lo ya remitido sigue protegido) y sólo
     * corre en ventas por remitos (el que llama ya descarto las demas).
     *
     * @param \App\Models\Sale $sale  La venta ya bloqueada.
     * @param array $items  Renglones que manda la SPA (los de servicio traen `is_service`, `id` y `amount`).
     * @return string|null  Mensaje del 422, o null si se puede editar.
     */
    protected static function motivo_por_servicios_remitidos($sale, $items)
    {
        // Nuevo pedido por servicio segun lo que manda la SPA (un servicio puede venir en dos renglones).
        $nuevo = [];

        foreach ($items as $item) {

            if (!isset($item['is_service']) || !isset($item['id'])) {
                continue;
            }

            $clave = (int) $item['id'];
            $nuevo[$clave] = (isset($nuevo[$clave]) ? $nuevo[$clave] : 0.0) + (float) (isset($item['amount']) ? $item['amount'] : 0);
        }

        foreach (DeliveryNotePendingHelper::servicios_de_venta($sale->id) as $servicio) {

            if ($servicio['delivered'] <= 0) {
                continue;
            }

            $queda = isset($nuevo[$servicio['service_id']]) ? round($nuevo[$servicio['service_id']], 2) : 0.0;

            if ($queda >= $servicio['delivered']) {
                continue;
            }

            if (!isset($nuevo[$servicio['service_id']])) {
                return 'Del servicio '.$servicio['service_name'].' ya se remitieron '.DeliveryNoteHelper::cantidad_corta($servicio['delivered']).': no podés quitarlo de la venta';
            }

            return 'Del servicio '.$servicio['service_name'].' ya se remitieron '.DeliveryNoteHelper::cantidad_corta($servicio['delivered']).': no podés dejarlo en '.DeliveryNoteHelper::cantidad_corta($queda);
        }

        return null;
    }

    /**
     * Mensaje de rechazo del acopio ("unidades entregadas") si la venta se entrega por remitos.
     *
     * @param \App\Models\Sale|null $sale
     * @return string|null  null = el acopio sigue como siempre.
     */
    public static function motivo_por_el_que_no_hay_acopio($sale)
    {
        return (!is_null($sale) && !empty($sale->uses_delivery_notes)) ? self::MENSAJE_ACOPIO : null;
    }

    /**
     * Lanza el 422 de combos si los renglones del alta llevan combos o promociones.
     *
     * @param mixed $items
     * @return void
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    protected static function validar_sin_combos($items)
    {
        if (self::lleva_combos(is_array($items) ? $items : [])) {
            throw ValidationException::withMessages(['uses_delivery_notes' => [self::MENSAJE_COMBOS]]);
        }
    }

    /**
     * ¿Algun renglon es un combo o una promocion?
     *
     * @param array $items  Renglones tal cual los manda la SPA.
     * @return bool
     */
    protected static function lleva_combos($items)
    {
        foreach ($items as $item) {
            if (isset($item['is_combo']) || isset($item['is_promocion_vinoteca'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Nombre de un articulo para los mensajes (con los borrados incluidos).
     *
     * @param int $article_id
     * @return string
     */
    protected static function nombre_de_articulo($article_id)
    {
        $nombre = Article::withTrashed()->where('id', $article_id)->value('name');

        return is_null($nombre) ? 'N° '.$article_id : $nombre;
    }
}
