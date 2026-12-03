<?php

namespace App\Http\Controllers\Helpers\article\precios;

use App\Http\Controllers\Helpers\PriceTypeHelper;
use App\Http\Controllers\Helpers\article\ArticlePriceTypeHelper;
use App\Http\Controllers\Helpers\asistente_ia\MargenesPorListaIaHelper;
use App\Models\Article;
use App\Models\PriceType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Margen de ganancia y precio manual POR LISTA DE PRECIOS en la actualización masiva de artículos
 * (misión precios-masivos-listas, 1/12/2026), y el texto del aviso final de la masiva.
 *
 * POR QUÉ EXISTE. Un comercio que trabaja con listas de precios carga el margen y el precio manual
 * de cada artículo en el pivote `article_price_type` (una fila por artículo y lista), no en
 * `articles.percentage_gain` / `articles.price`. La masiva sólo sabía cambiar las columnas de
 * `articles`, y con listas el modal ni siquiera ofrecía esas tarjetas. Ahora la SPA manda, por cada
 * lista, claves nuevas del `update_form` (compatibles hacia atrás: nada se renombra):
 *
 *     {increment|decrement|set}_{percentage_gain|price}_lista_{id de la lista}
 *
 * Una clave así NO es una columna: sin una rama propia caería en las genéricas de
 * MasiveUpdateHelper::apply_form_change() y la masiva terminaría en "Unknown column".
 *
 * SEMÁNTICA (la misma que la ficha del artículo; el precio manual de la lista manda sobre su margen):
 *  - Margen, "Setear X": el margen de la lista pasa a X y el artículo vuelve a calcular con margen
 *    (setear_precio_final 0, final_price null: lo recalcula el motor).
 *  - Margen, "Aumentar / Disminuir %": multiplicativo sobre el margen efectivo (el del pivote, o el
 *    de la lista si el pivote no lo tiene). Sólo en los artículos que calculan con margen en esa
 *    lista: los de precio manual en esa lista no cambian.
 *  - Precio manual, "Setear X" (X > 0): setear_precio_final 1 y final_price X, sin redondear (igual
 *    que la ficha).
 *  - Precio manual, "Aumentar / Disminuir %": sólo artículos con precio manual > 0 en esa lista;
 *    un resultado <= 0 no se escribe.
 *  - "Redondear": entero en lugar de dos decimales.
 *
 * DÓNDE NO APLICA (se ignora la clave, sin escribir y sin romper la masiva, con UN aviso en el log por
 * corrida): negocio que no carga el margen por lista en el artículo (MargenesPorListaIaHelper::aplica():
 * sin listas, sólo la «Precio final», listas por categoría o ventas en dólares), lista de otro
 * comercio o inexistente, y la lista «Precio final» (su margen y su precio viven en el ARTÍCULO y se
 * cambian con las claves globales de siempre).
 *
 * 🔴 ESTE HELPER NO CALCULA PRECIOS. Escribe sólo el margen / precio manual en el pivote; el artículo
 * queda en `pendientes_de_precio` de la masiva y lo recalcula el motor de siempre en su tanda. No toca
 * el motor (ArticlePricesHelper & co).
 *
 * La reversión restaura el `pivot_anterior` que cada cambio dejó en el historial (changes_json).
 *
 * LA LISTA «PRECIO FINAL» CON OTRAS LISTAS (ronda 2 de la misión). Esa lista no usa las claves por
 * lista: sus tarjetas mandan las globales `set_price`, `increment_price` y `decrement_price`. Para que
 * el «Precio manual» de esa lista haga lo mismo que la ficha (que al fijarlo VACÍA el margen del
 * artículo, ArticlePriceTypeHelper::write_through_precio_final()), este helper también atiende esas
 * tres claves, SÓLO cuando el negocio carga el precio por lista Y tiene la lista «Precio final»
 * (ver es_precio_global_con_precio_final()). Fuera de ese contexto no interviene.
 *
 * Además arma las secciones "Qué cambió", "Artículos actualizados" y "Qué se pidió" del aviso final
 * de toda masiva de artículos (MasiveUpdateHelper::notify_result()), que se agregan después de la
 * sección "Resultado" sin tocarla.
 *
 * IMPORTANTE: el código es de PHP 7.4 (nada de la sintaxis nueva de PHP 8).
 */
class PrecioPorListaEnMasivaHelper
{
    /** Clave del `update_form`: operación, propiedad e id de lista. */
    const REGEX_CLAVE_DE_MASIVA = '/^(decrement|increment|set)_(percentage_gain|price)_lista_(\d+)$/';

    /** `prop_key` que queda en el historial (changes_json). */
    const REGEX_PROP_KEY = '/^(percentage_gain|price)_lista_(\d+)$/';

    /** Tolerancia para decir que dos números son el mismo (el pivote guarda dos decimales). */
    const TOLERANCIA = 0.005;

    /** Claves globales del precio manual del artículo, que son las tarjetas de la lista «Precio final». */
    const CLAVES_DE_PRECIO_GLOBAL = ['set_price', 'increment_price', 'decrement_price'];

    /** Cuántos artículos se listan por nombre en el aviso. */
    const ARTICULOS_EN_EL_AVISO = 10;

    // =========================================================================================
    // Claves
    // =========================================================================================

    /**
     * Si una clave del `update_form` es de esta operación.
     *
     * @param  mixed $clave
     * @return bool
     */
    public static function es_clave_de_masiva($clave)
    {
        return is_string($clave) && preg_match(self::REGEX_CLAVE_DE_MASIVA, $clave) === 1;
    }

    /**
     * Si un `prop_key` del historial de una masiva es de esta operación.
     *
     * @param  mixed $prop_key
     * @return bool
     */
    public static function es_prop_key($prop_key)
    {
        return is_string($prop_key) && preg_match(self::REGEX_PROP_KEY, $prop_key) === 1;
    }

    /**
     * El id de lista de un `prop_key` del historial (`percentage_gain_lista_7` -> 7), o null.
     *
     * @param  mixed $prop_key
     * @return int|null
     */
    public static function lista_del_prop_key($prop_key)
    {
        if (!is_string($prop_key) || preg_match(self::REGEX_PROP_KEY, $prop_key, $m) !== 1) {
            return null;
        }

        return (int) $m[2];
    }

    // =========================================================================================
    // Aplicar
    // =========================================================================================

    /**
     * Aplica una clave por lista a UN artículo y devuelve el cambio con la forma de siempre de
     * MasiveUpdateHelper::apply_form_change() más `pivot_anterior` (o null si no cambió o no aplica).
     *
     * @param  mixed                  $model    El artículo.
     * @param  array                  $form     ['type', 'key', 'value', 'round'?] como lo manda la SPA.
     * @param  \App\Models\User|null  $owner    Dueño de la masiva (en la cola no hay sesión).
     * @param  \ArrayObject|null      $memoria  Memoria de ESTA corrida (CatalogoPorListaHelper::nueva_memoria_de_corrida()).
     * @return array|null ['prop_key', 'old_value', 'new_value', 'operation', 'form_key', 'pivot_anterior']
     */
    public static function aplicar_en_masiva($model, array $form, $owner = null, $memoria = null)
    {
        $clave = isset($form['key']) ? $form['key'] : null;

        if (!self::es_clave_de_masiva($clave) || !($model instanceof Article)) {
            return null;
        }

        preg_match(self::REGEX_CLAVE_DE_MASIVA, $clave, $m);

        $operacion    = $m[1];
        $propiedad    = $m[2];
        $price_type_id = (int) $m[3];

        // Un valor vacío ("No modificar") no es un pedido.
        if (!isset($form['value']) || !is_numeric($form['value'])) {
            return null;
        }

        $valor    = (float) $form['value'];
        $redondea = !empty($form['round']);

        // El dueño de la masiva; sin él se toma el del artículo.
        $owner_id = !is_null($owner) ? (int) $owner->id : (int) $model->user_id;

        if ((int) $model->user_id !== $owner_id) {
            self::avisar_una_vez($memoria, 'articulo-ajeno:' . $owner_id, 'PrecioPorListaEnMasivaHelper: masiva sobre un artículo de otro dueño (' . $model->id . '); no se toca su precio por lista.');
            return null;
        }

        $lista = self::lista_aplicable($price_type_id, $owner_id, !is_null($owner) ? $owner : $model->user_id, $memoria);

        if (is_null($lista)) {
            return null;
        }

        $fila = self::fila_del_pivote($model->id, $price_type_id);

        $margen_lista  = (float) $lista->percentage;
        $margen_actual = (!is_null($fila) && !is_null($fila->percentage)) ? (float) $fila->percentage : $margen_lista;
        $precio_manual = self::precio_manual_de($fila);

        $pivot_anterior = self::foto_del_pivote($fila);

        if ($propiedad === 'percentage_gain') {
            if ((int) ($fila->use_provider_margin ?? 0) === 1
                && !is_null(ArticlePriceTypeHelper::provider_margin_percentage($model))) {
                // La lista toma el porcentaje del proveedor. Ajustar el margen latente no cambiaría el precio.
                return null;
            }

            if ($operacion === 'set') {
                $nuevo = round($valor, 2);

                // Ya calculaba con ese margen: nada que cambiar.
                if (!is_null($fila) && is_null($precio_manual) && abs($margen_actual - $nuevo) < self::TOLERANCIA) {
                    return null;
                }

                if (is_null($fila) && abs($margen_lista - $nuevo) < self::TOLERANCIA) {
                    return null;
                }

                self::escribir($model, $price_type_id, $lista, [
                    'percentage'          => $nuevo,
                    'setear_precio_final' => 0,
                    'final_price'         => null,
                ]);

                return self::cambio($clave, 'percentage_gain_lista_' . $price_type_id, $margen_actual, $nuevo, $operacion, $pivot_anterior);
            }

            // Aumentar / disminuir: sólo donde el margen es lo que calcula el precio de la lista.
            if (!is_null($precio_manual)) {
                return null;
            }

            $nuevo = self::variar($margen_actual, $valor, $operacion, $redondea);

            if ($nuevo < 0 || abs($nuevo - $margen_actual) < self::TOLERANCIA) {
                return null;
            }

            self::escribir($model, $price_type_id, $lista, [
                'percentage'          => $nuevo,
                'setear_precio_final' => 0,
            ]);

            return self::cambio($clave, 'percentage_gain_lista_' . $price_type_id, $margen_actual, $nuevo, $operacion, $pivot_anterior);
        }

        // Precio manual de la lista.
        if ($operacion === 'set') {
            // Cero o negativo no es un precio.
            if ($valor <= 0) {
                return null;
            }

            $nuevo = round($valor, 2);

            if (!is_null($precio_manual) && abs($precio_manual - $nuevo) < self::TOLERANCIA) {
                return null;
            }
        } else {
            // Un porcentaje de un precio que no existe no hace nada.
            if (is_null($precio_manual)) {
                return null;
            }

            $nuevo = self::variar($precio_manual, $valor, $operacion, $redondea);

            if ($nuevo <= 0 || abs($nuevo - $precio_manual) < self::TOLERANCIA) {
                return null;
            }
        }

        self::escribir($model, $price_type_id, $lista, [
            'final_price'         => $nuevo,
            'setear_precio_final' => 1,
        ]);

        return self::cambio($clave, 'price_lista_' . $price_type_id, $precio_manual, $nuevo, $operacion, $pivot_anterior);
    }

    // =========================================================================================
    // «Precio manual» de la lista «Precio final» (claves globales) cuando hay otras listas
    // =========================================================================================

    /**
     * Si esta clave del `update_form` es el «Precio manual» de la lista «Precio final» de un negocio
     * con otras listas: una de las tres claves globales del precio, con un valor utilizable, sobre un
     * artículo, y el dueño carga el precio por lista en el artículo (MargenesPorListaIaHelper::aplica())
     * y tiene la lista «Precio final». Un "Setear" con valor cero o negativo no entra: sigue por la
     * rama de siempre. Tampoco entra el ítem marcado `por_asistente` (lo arma el asistente de IA).
     *
     * Se resuelve una vez por dueño y corrida (memoria de la corrida).
     *
     * @param  mixed                  $model    El modelo de la masiva (sólo un artículo entra).
     * @param  array                  $form     Un ítem del `update_form`.
     * @param  \App\Models\User|null  $owner    Dueño de la masiva (en la cola no hay sesión).
     * @param  \ArrayObject|null      $memoria  Memoria de ESTA corrida.
     * @return bool
     */
    public static function es_precio_global_con_precio_final($model, array $form, $owner = null, $memoria = null)
    {
        if (!($model instanceof Article) || !isset($form['key']) || !in_array($form['key'], self::CLAVES_DE_PRECIO_GLOBAL, true)) {
            return false;
        }

        /*
         * Las masivas que arma el asistente de IA no entran (revisión 2A, H2): su tarjeta le promete al
         * dueño que a los artículos que calculan con margen el cambio "no les mueve el precio", y esta rama
         * les vaciaría el margen. El asistente marca sus ítems con `por_asistente` (ver
         * PropuestaActualizacionMasivaIaHelper::marcar_precio_global_del_asistente) y siguen por la rama
         * de siempre, coherentes con su tarjeta.
         */
        if (!empty($form['por_asistente'])) {
            return false;
        }

        if (!isset($form['value']) || !is_numeric($form['value'])) {
            return false;
        }

        if ($form['key'] === 'set_price' && (float) $form['value'] <= 0) {
            return false;
        }

        $owner_id = !is_null($owner) ? (int) $owner->id : (int) $model->user_id;

        return self::es_cuenta_con_precio_final_y_listas($owner_id, $owner, $memoria);
    }

    /**
     * Si la cuenta del dueño trabaja con listas por artículo Y tiene la lista «Precio final»: el contexto
     * en el que el precio manual global se comporta como el de la ficha. Se resuelve una vez por dueño
     * y corrida (memoria de la corrida).
     *
     * @param  int                    $owner_id
     * @param  \App\Models\User|null  $owner
     * @param  \ArrayObject|null      $memoria  Memoria de ESTA corrida.
     * @return bool
     */
    protected static function es_cuenta_con_precio_final_y_listas($owner_id, $owner = null, $memoria = null)
    {
        $clave = 'precio-final-con-listas:' . (int) $owner_id;

        if (!is_null($memoria) && $memoria->offsetExists($clave)) {
            return (bool) $memoria[$clave];
        }

        $usuario = $owner instanceof User ? $owner : User::find((int) $owner_id);

        $es_el_contexto = !is_null($usuario)
            && MargenesPorListaIaHelper::aplica($usuario)
            && PriceTypeHelper::tiene_lista_precio_final($usuario);

        if (!is_null($memoria)) {
            $memoria[$clave] = $es_el_contexto;
        }

        return $es_el_contexto;
    }

    /**
     * Ordena el formulario de la masiva para el contexto de «Precio final» con otras listas: los ítems
     * del precio global (`set_price`, `increment_price`, `decrement_price`) van DESPUÉS de los del margen
     * del artículo (`*_percentage_gain`), respetando el orden relativo del resto. Así, cargado el margen
     * y el precio manual de la lista, gana el precio manual como promete la ayuda de la pantalla y el
     * resultado no depende del orden en que se mandaron las tarjetas (mismo patrón que el costo bruto,
     * MasiveUpdateHelper::ordenar_formulario_para_costo_bruto). Sin ambos tipos de ítem, o fuera del
     * contexto, devuelve el formulario tal cual.
     *
     * @param  array                  $update_form  Ítems del `update_form`.
     * @param  \App\Models\User|null  $owner        Dueño de la masiva.
     * @param  \ArrayObject|null      $memoria      Memoria de ESTA corrida.
     * @return array
     */
    public static function ordenar_formulario($update_form, $owner = null, $memoria = null)
    {
        if (!is_array($update_form) || is_null($owner)) {
            return $update_form;
        }

        $de_precio = [];
        $resto     = [];
        $hay_margen = false;

        foreach ($update_form as $form) {
            $clave = is_array($form) && isset($form['key']) ? $form['key'] : null;

            if (in_array($clave, self::CLAVES_DE_PRECIO_GLOBAL, true) && empty($form['por_asistente'])) {
                $de_precio[] = $form;
            } else {
                $resto[] = $form;
                $hay_margen = $hay_margen || (is_string($clave) && in_array($clave, ['set_percentage_gain', 'increment_percentage_gain', 'decrement_percentage_gain'], true));
            }
        }

        if (!count($de_precio) || !$hay_margen || !self::es_cuenta_con_precio_final_y_listas((int) $owner->id, $owner, $memoria)) {
            return $update_form;
        }

        return array_merge($resto, $de_precio);
    }

    /**
     * El margen del artículo ANTES de la masiva, para el cambio de precio que lo vacía: si la misma
     * corrida ya registró un cambio de `percentage_gain` en este artículo, vale su `old` (el estado de
     * antes de la masiva) y no el valor intermedio que dejó esa tarjeta. Sin ese cambio, el cambio queda
     * como vino.
     *
     * @param  array $change           El cambio que acaba de devolver apply_form_change().
     * @param  array $cambios_previos  Los cambios del artículo ya registrados en esta corrida, por prop_key.
     * @return array
     */
    public static function con_margen_de_antes_de_la_masiva(array $change, array $cambios_previos)
    {
        if (array_key_exists('margen_anterior', $change) && isset($cambios_previos['percentage_gain']) && array_key_exists('old', $cambios_previos['percentage_gain'])) {
            $change['margen_anterior'] = $cambios_previos['percentage_gain']['old'];
        }

        return $change;
    }

    /**
     * Aplica el «Precio manual» global a UN artículo en el contexto de es_precio_global_con_precio_final().
     *
     *  - "Setear X": `price` = X y `percentage_gain` queda vacío, como la ficha al fijar el precio
     *    manual de «Precio final». El cambio es sobre `price` (para el historial, los contadores y la
     *    conciliación) y trae `margen_anterior` para que la reversión devuelva también el margen.
     *    Si el margen igual lo seguiría mandando (el proveedor tiene el suyo), no se escribe nada acá
     *    y sigue la rama de siempre, que lo descarta y lo avisa.
     *  - "Aumentar / Disminuir %": sólo en los artículos que ya tienen precio manual (precio > 0 y el
     *    margen no manda), como el precio manual de las otras listas; los demás no cambian y no se
     *    les vacía nada.
     *
     * @param  \App\Models\Article  $model
     * @param  array                $form     Ítem del `update_form` ya validado por es_precio_global_con_precio_final().
     * @param  \ArrayObject|null    $memoria  Memoria de ESTA corrida.
     * @return array|null|false El cambio con la forma de siempre más `margen_anterior`; null si no hay
     *                          nada que cambiar; false si la resuelve la rama genérica de siempre.
     */
    public static function aplicar_precio_global_con_precio_final($model, array $form, $memoria = null)
    {
        $provider_margin_preference = PrecioFinalEnMasivaHelper::explicit_provider_margin_preference($model, $memoria);
        $preserve_margin = !is_null($provider_margin_preference);

        if ($form['key'] !== 'set_price') {
            // Aumentar / disminuir: sólo sobre un precio manual que existe y que el margen no anula.
            if (is_null($model->price) || (float) $model->price <= 0 || PrecioFinalEnMasivaHelper::manda_el_margen($model, $memoria, $provider_margin_preference)) {
                return null;
            }

            return false;
        }

        $nuevo         = (float) $form['value'];
        $precio_antes  = $model->price;
        $margen_antes  = $model->percentage_gain;
        $sin_margen    = is_null($margen_antes) || (float) $margen_antes == 0.0;

        // Ya tenía ese precio manual y ningún margen: nada que cambiar.
        if (!is_null($precio_antes) && ($sin_margen || $preserve_margin)
            && abs((float) $precio_antes - $nuevo) < self::TOLERANCIA) {
            return null;
        }

        // Sin margen propio, ¿lo seguiría mandando el del proveedor? Entonces el precio no persistiría.
        if (!$preserve_margin) {
            $model->percentage_gain = null;
        }

        if (PrecioFinalEnMasivaHelper::manda_el_margen($model, $memoria, $provider_margin_preference)) {
            $model->percentage_gain = $margen_antes;

            return false;
        }

        $model->price = $nuevo;
        $model->save();

        $change = [
            'prop_key'  => 'price',
            'old_value' => $precio_antes,
            'new_value' => $model->price,
            'operation' => 'set',
            'form_key'  => $form['key'],
        ];

        if (!$preserve_margin) {
            $change['margen_anterior'] = $margen_antes;
        }

        return $change;
    }

    /**
     * Contraparte de la reversión: si el cambio de `price` vació el margen (trae `margen_anterior`),
     * lo devuelve al artículo (sin guardar: lo guarda quien revierte). No hace nada en otro caso.
     *
     * @param  \App\Models\Article $model
     * @param  string               $prop_key  La propiedad que se está revirtiendo.
     * @param  array                $change    El cambio guardado en el historial.
     * @return void
     */
    public static function restaurar_margen_anterior($model, $prop_key, array $change)
    {
        if ($prop_key === 'price' && array_key_exists('margen_anterior', $change)) {
            $model->percentage_gain = $change['margen_anterior'];
        }
    }

    // =========================================================================================
    // Revertir
    // =========================================================================================

    /**
     * Restaura el pivote de UN artículo y lista a como estaba antes de la masiva (`pivot_anterior`
     * del historial). Si el cambio no trae `pivot_anterior` (no pasa con los de esta clase) no toca
     * nada. El precio lo recalcula el motor en la tanda de la reversión.
     *
     * @param  \App\Models\Article    $model     El artículo, ya acotado al dueño de la masiva.
     * @param  string                 $prop_key  `percentage_gain_lista_{id}` | `price_lista_{id}`.
     * @param  array                  $change    El cambio guardado: ['old', 'new', 'pivot_anterior', ...].
     * @param  \App\Models\User|null  $owner     Dueño de la masiva.
     * @param  \ArrayObject|null      $memoria   Memoria de ESTA reversión.
     * @return array|null ['old', 'new', 'operation' => 'revert'] para el historial, o null.
     */
    public static function revertir_en_masiva($model, $prop_key, array $change, $owner = null, $memoria = null)
    {
        $price_type_id = self::lista_del_prop_key($prop_key);

        if (is_null($price_type_id) || !($model instanceof Article) || !isset($change['pivot_anterior']) || !is_array($change['pivot_anterior'])) {
            return null;
        }

        $owner_id = !is_null($owner) ? (int) $owner->id : (int) $model->user_id;

        // La lista tiene que seguir siendo del dueño (si se borró, se borraron sus filas).
        if (is_null(self::lista_del_dueno($price_type_id, $owner_id, $memoria))) {
            self::avisar_una_vez($memoria, 'reversion-lista:' . $owner_id . ':' . $price_type_id, 'PrecioPorListaEnMasivaHelper: no se revierte la lista ' . $price_type_id . ': ya no existe o no es del dueño ' . $owner_id . '.');
            return null;
        }

        $fila = self::fila_del_pivote($model->id, $price_type_id);

        // Sin fila no hay nada que restaurar (se quitó la lista del artículo después de la masiva).
        if (is_null($fila)) {
            return null;
        }

        $anterior = $change['pivot_anterior'];
        $existia  = !empty($anterior['existia']);

        $model->price_types()->updateExistingPivot($price_type_id, [
            'percentage'          => $existia && isset($anterior['percentage']) ? $anterior['percentage'] : null,
            'final_price'         => $existia && isset($anterior['final_price']) ? $anterior['final_price'] : null,
            'setear_precio_final' => $existia && !empty($anterior['setear_precio_final']) ? 1 : 0,
        ]);

        $es_margen = strpos($prop_key, 'percentage_gain_') === 0;

        return [
            'old'       => $es_margen ? $fila->percentage : $fila->final_price,
            'new'       => array_key_exists('old', $change) ? $change['old'] : null,
            'operation' => 'revert',
        ];
    }

    // =========================================================================================
    // Aviso final de la masiva
    // =========================================================================================

    /**
     * Las secciones que se suman a "Resultado" en el aviso de una masiva de artículos que cambió algo:
     * "Qué cambió" (una línea por acción con cuántos artículos cambió) y "Artículos actualizados" (los
     * primeros 10 por número, y "y N artículos más: tocá «Ver historial» para verlos todos.").
     *
     * @param  \App\Models\MasiveUpdate $masive_update
     * @return array Lista de ['title', 'parrafos']; vacía si no hay datos que mostrar.
     */
    public static function secciones_de_lo_que_cambio($masive_update)
    {
        $items = self::items_del_formulario($masive_update);

        // Cuántos artículos cambió cada acción (por su `form_key` en el historial) y cuántos en total.
        $cuentas = [];
        $total   = 0;

        $filas = DB::table('masive_update_article')
                    ->where('masive_update_id', $masive_update->id)
                    ->select('changes_json')
                    ->cursor();

        foreach ($filas as $fila) {
            $cambios = json_decode($fila->changes_json, true);

            if (!is_array($cambios)) {
                continue;
            }

            $total++;
            $vistas = [];

            foreach ($cambios as $cambio) {
                if (is_array($cambio) && isset($cambio['form_key']) && !isset($vistas[$cambio['form_key']])) {
                    $vistas[$cambio['form_key']] = true;
                    $cuentas[$cambio['form_key']] = (isset($cuentas[$cambio['form_key']]) ? $cuentas[$cambio['form_key']] : 0) + 1;
                }
            }
        }

        $lineas = [];

        foreach ($items as $item) {
            $cantidad = isset($cuentas[$item['key']]) ? $cuentas[$item['key']] : 0;

            if ($cantidad > 0) {
                $lineas[] = self::texto_de_la_accion($item) . ': ' . $cantidad . ($cantidad === 1 ? ' artículo' : ' artículos');
            }
        }

        if (empty($lineas) || $total === 0) {
            return [];
        }

        // Los primeros 10 (orden determinístico): primero los que tienen número, de menor a mayor,
        // y después los que no lo tienen (la columna admite null), desempatando siempre por id.
        // Con número el renglón es "#número nombre"; sin número, sólo el nombre.
        $articulos = DB::table('masive_update_article as m')
                        ->join('articles as a', 'a.id', '=', 'm.article_id')
                        ->where('m.masive_update_id', $masive_update->id)
                        ->orderByRaw('a.num IS NULL')
                        ->orderBy('a.num')
                        ->orderBy('a.id')
                        ->limit(self::ARTICULOS_EN_EL_AVISO)
                        ->get(['a.num', 'a.name']);

        $renglones = [];

        foreach ($articulos as $articulo) {
            // Sin número (null o vacío) no se arma el "# " con el numeral vacío.
            $tiene_numero = $articulo->num !== null && trim((string) $articulo->num) !== '';

            $renglones[] = $tiene_numero ? '#' . $articulo->num . ' ' . $articulo->name : $articulo->name;
        }

        if ($total > self::ARTICULOS_EN_EL_AVISO) {
            $resto = $total - self::ARTICULOS_EN_EL_AVISO;
            $renglones[] = 'y ' . $resto . ($resto === 1 ? ' artículo' : ' artículos') . ' más: tocá «Ver historial» para verlos todos.';
        }

        return [
            ['title' => 'Qué cambió', 'parrafos' => $lineas],
            ['title' => 'Artículos actualizados', 'parrafos' => $renglones],
        ];
    }

    /**
     * La sección "Qué se pidió" de una masiva que terminó sin cambiar ningún artículo: repite cada
     * acción pedida y dice que no cambió nada (con la razón, cuando se sabe).
     *
     * @param  \App\Models\MasiveUpdate $masive_update
     * @return array Lista con a lo sumo una sección ['title', 'parrafos'].
     */
    public static function seccion_de_lo_que_se_pidio($masive_update)
    {
        $lineas = [];

        foreach (self::items_del_formulario($masive_update) as $item) {
            $linea = self::texto_de_la_accion($item) . ': no cambió ningún artículo.';

            // Un % sobre el precio manual de una lista sólo toca a los que ya lo tienen.
            if (preg_match('/^(increment|decrement)_price_lista_\d+$/', $item['key']) === 1) {
                $linea .= ' Solo cambia los que ya tienen precio manual en esa lista.';
            }

            $lineas[] = $linea;
        }

        return empty($lineas) ? [] : [['title' => 'Qué se pidió', 'parrafos' => $lineas]];
    }

    /**
     * Los ítems con valor del `update_form` que se pidió, en el orden del formulario.
     *
     * @param  \App\Models\MasiveUpdate $masive_update
     * @return array Lista de ['key', 'label', 'value', 'round'].
     */
    protected static function items_del_formulario($masive_update)
    {
        $criteria = json_decode($masive_update->criteria_json, true);
        $form     = (is_array($criteria) && isset($criteria['update_form']) && is_array($criteria['update_form'])) ? $criteria['update_form'] : [];

        $items = [];

        foreach ($form as $item) {
            if (!is_array($item) || empty($item['key']) || !isset($item['value']) || $item['value'] === '') {
                continue;
            }

            $items[] = [
                'key'   => (string) $item['key'],
                'label' => isset($item['label']) ? (string) $item['label'] : '',
                'value' => $item['value'],
                'round' => !empty($item['round']),
            ];
        }

        return $items;
    }

    /**
     * El texto de una acción: "<label> 10 %" (aumentar / disminuir), "<label> en 25" (setear). Sin
     * `label` (asistente, registros viejos) se arma uno legible con la clave.
     *
     * @param  array $item Ítem de items_del_formulario().
     * @return string
     */
    protected static function texto_de_la_accion(array $item)
    {
        $key   = $item['key'];
        $label = $item['label'];

        if ($label === '') {
            $label = str_replace('_', ' ', preg_replace(['/^increment_/', '/^decrement_/', '/^set_/'], ['Aumentar ', 'Disminuir ', 'Setear '], $key));
        }

        if (!is_numeric($item['value'])) {
            return $label;
        }

        if (preg_match('/^(increment|decrement)_/', $key) === 1) {
            return $label . ' ' . self::numero_legible($item['value']) . ' %' . ($item['round'] ? ' (redondeado)' : '');
        }

        if (strpos($key, 'set_') === 0) {
            return $label . ' en ' . self::numero_legible($item['value']);
        }

        return $label;
    }

    /**
     * Un número con coma decimal y sin ceros de más (10 -> "10", 2.5 -> "2,5").
     *
     * @param  mixed $numero
     * @return string
     */
    protected static function numero_legible($numero)
    {
        $texto = number_format((float) $numero, 2, ',', '');

        return rtrim(rtrim($texto, '0'), ',');
    }

    // =========================================================================================
    // Piezas internas
    // =========================================================================================

    /**
     * La lista sobre la que se puede escribir, o null (con un aviso en el log por corrida). Exige:
     * que el negocio cargue el margen por lista en el artículo, que la lista sea del dueño y que no
     * sea la «Precio final».
     *
     * @param  int                        $price_type_id
     * @param  int                        $owner_id
     * @param  \App\Models\User|int|null  $owner  Usuario (o su id) para preguntar por el modo de precios.
     * @param  \ArrayObject|null          $memoria
     * @return \App\Models\PriceType|null
     */
    protected static function lista_aplicable($price_type_id, $owner_id, $owner, $memoria)
    {
        $clave_negocio = 'negocio:' . $owner_id;

        if (!is_null($memoria) && $memoria->offsetExists($clave_negocio)) {
            $aplica = (bool) $memoria[$clave_negocio];
        } else {
            $usuario = $owner instanceof User ? $owner : User::find($owner_id);
            $aplica  = !is_null($usuario) && MargenesPorListaIaHelper::aplica($usuario);

            if (!is_null($memoria)) {
                $memoria[$clave_negocio] = $aplica;
            }
        }

        if (!$aplica) {
            self::avisar_una_vez($memoria, 'no-aplica:' . $owner_id, 'PrecioPorListaEnMasivaHelper: el comercio ' . $owner_id . ' no carga el margen por lista en el artículo; se ignoran las claves por lista de la masiva.');
            return null;
        }

        $lista = self::lista_del_dueno($price_type_id, $owner_id, $memoria);

        if (is_null($lista)) {
            self::avisar_una_vez($memoria, 'lista-invalida:' . $owner_id . ':' . $price_type_id, 'PrecioPorListaEnMasivaHelper: la lista ' . $price_type_id . ' no existe o no es del dueño ' . $owner_id . '; se ignora en toda la corrida.');
            return null;
        }

        if (PriceTypeHelper::es_lista_precio_final($lista)) {
            self::avisar_una_vez($memoria, 'precio-final:' . $owner_id . ':' . $price_type_id, 'PrecioPorListaEnMasivaHelper: la lista ' . $price_type_id . ' es la «Precio final»: su margen y su precio se cambian con las claves globales; se ignora.');
            return null;
        }

        return $lista;
    }

    /**
     * La lista si es del dueño, o null. Una consulta por (dueño, lista) y corrida.
     *
     * @param  int               $price_type_id
     * @param  int               $owner_id
     * @param  \ArrayObject|null $memoria
     * @return \App\Models\PriceType|null
     */
    protected static function lista_del_dueno($price_type_id, $owner_id, $memoria = null)
    {
        $clave = 'lista:' . $owner_id . ':' . $price_type_id;

        if (!is_null($memoria) && $memoria->offsetExists($clave)) {
            return $memoria[$clave] ?: null;
        }

        $lista = PriceType::where('id', $price_type_id)->where('user_id', $owner_id)->first();

        if (!is_null($memoria)) {
            $memoria[$clave] = $lista ?: false;
        }

        return $lista;
    }

    /**
     * La fila del pivote del par artículo / lista (la primera, si estuviera repetida), o null.
     *
     * @param  int $article_id
     * @param  int $price_type_id
     * @return object|null
     */
    protected static function fila_del_pivote($article_id, $price_type_id)
    {
        return DB::table('article_price_type')
                    ->where('article_id', $article_id)
                    ->where('price_type_id', $price_type_id)
                    ->orderBy('id')
                    ->first();
    }

    /**
     * El precio manual de la lista: `final_price` cuando la fila tiene `setear_precio_final` = 1 y un
     * precio > 0 (si no, el artículo calcula con el margen), o null.
     *
     * @param  object|null $fila
     * @return float|null
     */
    protected static function precio_manual_de($fila)
    {
        if (is_null($fila) || (int) $fila->setear_precio_final !== 1 || is_null($fila->final_price) || (float) $fila->final_price <= 0) {
            return null;
        }

        return (float) $fila->final_price;
    }

    /**
     * Cómo estaba la fila antes de tocarla, para que la reversión la deje igual.
     *
     * @param  object|null $fila
     * @return array ['existia', 'percentage', 'final_price', 'setear_precio_final']
     */
    protected static function foto_del_pivote($fila)
    {
        if (is_null($fila)) {
            return ['existia' => false, 'percentage' => null, 'final_price' => null, 'setear_precio_final' => 0];
        }

        return [
            'existia'             => true,
            'percentage'          => is_null($fila->percentage) ? null : (float) $fila->percentage,
            'final_price'         => is_null($fila->final_price) ? null : (float) $fila->final_price,
            'setear_precio_final' => (int) $fila->setear_precio_final,
        ];
    }

    /**
     * Multiplica `$base` por (1 +/- porcentaje/100); con `$redondea`, a entero; si no, a dos decimales
     * (lo que guarda el pivote).
     *
     * @param  float  $base
     * @param  float  $porcentaje
     * @param  string $operacion  'increment' | 'decrement'
     * @param  bool   $redondea
     * @return float
     */
    protected static function variar($base, $porcentaje, $operacion, $redondea)
    {
        $delta = $base * $porcentaje / 100;
        $nuevo = $operacion === 'increment' ? $base + $delta : $base - $delta;

        return $redondea ? round($nuevo, 0, PHP_ROUND_HALF_UP) : round($nuevo, 2);
    }

    /**
     * Escribe las columnas en la fila del pivote; si el artículo no tenía la lista atada, la ata (con
     * `incluir_en_excel_para_clientes` de la lista, como la ficha).
     *
     * @param  \App\Models\Article   $model
     * @param  int                   $price_type_id
     * @param  \App\Models\PriceType $lista
     * @param  array                 $columnas
     * @return void
     */
    protected static function escribir($model, $price_type_id, $lista, array $columnas)
    {
        if (is_null(self::fila_del_pivote($model->id, $price_type_id))) {
            $model->price_types()->syncWithoutDetaching([
                $price_type_id => ['incluir_en_excel_para_clientes' => $lista->incluir_en_lista_de_precios_de_excel],
            ]);
        }

        $model->price_types()->updateExistingPivot($price_type_id, $columnas);
    }

    /**
     * El cambio con la forma de apply_form_change() más `pivot_anterior`.
     *
     * @param  string     $form_key
     * @param  string     $prop_key
     * @param  float|null $viejo
     * @param  float      $nuevo
     * @param  string     $operacion
     * @param  array      $pivot_anterior
     * @return array
     */
    protected static function cambio($form_key, $prop_key, $viejo, $nuevo, $operacion, array $pivot_anterior)
    {
        return [
            'prop_key'       => $prop_key,
            'old_value'      => $viejo,
            'new_value'      => $nuevo,
            'operation'      => $operacion,
            'form_key'       => $form_key,
            'pivot_anterior' => $pivot_anterior,
        ];
    }

    /**
     * Deja un aviso en el log UNA vez por corrida y por `$clave` (sin memoria, en cada llamada).
     *
     * @param  \ArrayObject|null $memoria
     * @param  string            $clave
     * @param  string            $mensaje
     * @return void
     */
    protected static function avisar_una_vez($memoria, $clave, $mensaje)
    {
        if (!is_null($memoria)) {
            $clave_del_aviso = 'aviso:' . $clave;

            if ($memoria->offsetExists($clave_del_aviso)) {
                return;
            }

            $memoria[$clave_del_aviso] = true;
        }

        Log::warning($mensaje);
    }
}
