<?php

namespace App\Http\Controllers\Helpers\article;

use App\Http\Controllers\Helpers\asistente_ia\FiltroDeArticulosIaHelper;
use App\Services\Compras\CodigosDeProveedor;
use Illuminate\Support\Facades\DB;

/**
 * EL CÓDIGO DE PROVEEDOR DE MUCHOS ARTÍCULOS EN UNA ACTUALIZACIÓN MASIVA (misión asistente-diario-20261202, P2).
 *
 * 🔴 EL CASO REAL (Ferre Total, conversaciones 100 y 101). Pablo pidió «a todos los códigos del proveedor ROMBOIDAL
 * sacales el cero de adelante» para poder cruzar la lista de precios del proveedor. El asistente dijo que no había
 * edición masiva del código de proveedor y, al recortar los códigos a mano con el modelo, propuso cambios erróneos
 * («020721 → 721», «0130110 → 30110», «040110 → 1010»): el modelo de lenguaje no calcula códigos, el sistema sí.
 *
 * Esta clase es la rama del update_form que cambia el código de proveedor de todos los artículos de un proveedor con
 * UNA de tres operaciones, calculada por el sistema:
 *
 *   - `quitar_ceros_a_la_izquierda`: «0130110» → «130110» (todos los ceros del principio).
 *   - `quitar_prefijo`: saca un prefijo literal («RB-12» con «rb-» → «12»), sin distinguir mayúsculas.
 *   - `agregar_prefijo`: suma un prefijo literal («123» con «R-» → «R-123»), si no lo tiene ya.
 *
 * La forma del ítem del update_form (lo arma la propuesta del asistente con los ids que vio la persona):
 *
 *     ['type' => 'codigo_de_proveedor', 'key' => 'provider_code', 'operacion' => 'quitar_ceros_a_la_izquierda',
 *      'prefijo' => '', 'ids' => [12, 13, …]]
 *
 * 🔴 DÓNDE VIVE EL CÓDIGO. Hay dos copias, que la ficha del artículo mantiene iguales para el proveedor actual:
 * `articles.provider_code` (el legado, string 128) y `article_provider.provider_code` (por par artículo/proveedor,
 * string 191). Tienda y la importación leen las dos (`CodigosDeProveedor::codigo_para()` toma el del pivote y, si
 * está vacío, el legado). Esta rama cambia las dos, sólo la fila del proveedor actual del artículo, y sólo de los
 * artículos del dueño de la masiva: la fila del mismo artículo con OTRO proveedor no se toca nunca.
 *
 * 🔴 NUNCA DEJAR REPETIDOS NI VACÍOS. Dos artículos del mismo proveedor con el mismo código rompen el cruce con la
 * lista del proveedor. Un código que quedaría vacío o más largo que la columna no se cambia. La vista previa
 * (vista_previa()) lo calcula y la tarjeta lo avisa; al aplicar, aplicar() lo vuelve a chequear contra la base,
 * porque entre la tarjeta y la cola pudo cambiar. Comparación normalizada como el buscador
 * (`CodigosDeProveedor::normalize_code()`: minúscula, sin espacios ni guiones).
 *
 * 🔴 LA REVERSIÓN. El cambio queda en el historial con `prop_key` = `provider_code`, `old_value` / `new_value` del
 * legado, `operation` = `codigo_de_proveedor` y `pivot_anterior` con lo que había en la fila del pivote antes y
 * después. revertir() devuelve las dos copias y sólo toca el pivote si hoy sigue valiendo lo que dejó la masiva
 * (no pisa una edición posterior).
 *
 * El permiso NO se mira acá: en la cola no hay sesión. Lo miran la propuesta y la ejecución de la tarjeta.
 *
 * PHP 7.4: sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 */
class CodigoDeProveedorEnMasivaHelper
{
    /** `type` del ítem del update_form: no lo lee ninguna rama genérica de apply_form_change(). */
    const TIPO = 'codigo_de_proveedor';

    /** La columna de `articles` que se cambia (y la del pivote, que se llama igual). */
    const CLAVE = 'provider_code';

    /** La `operation` que queda en el historial (las genéricas dejan set / increment / decrement). */
    const OPERACION = 'codigo_de_proveedor';

    /** El `form_key` que queda en el historial. */
    const FORM_KEY = 'codigo_de_proveedor';

    const OPERACION_QUITAR_CEROS = 'quitar_ceros_a_la_izquierda';
    const OPERACION_QUITAR_PREFIJO = 'quitar_prefijo';
    const OPERACION_AGREGAR_PREFIJO = 'agregar_prefijo';

    /** Largo máximo del código en `articles.provider_code`. */
    const LARGO_MAXIMO = 128;

    /** Largo máximo del prefijo que puede pedir la persona. */
    const LARGO_MAXIMO_DEL_PREFIJO = 20;

    /** Prefijo de las claves de la memoria de la corrida (ver mapa_de_codigos()). */
    const MEMORIA = 'codigos_de_proveedor:';

    /**
     * Las operaciones válidas.
     *
     * @return array<int, string>
     */
    public static function operaciones()
    {
        return [self::OPERACION_QUITAR_CEROS, self::OPERACION_QUITAR_PREFIJO, self::OPERACION_AGREGAR_PREFIJO];
    }

    // -------------------------------------------------------------------------------------------
    // La cuenta
    // -------------------------------------------------------------------------------------------

    /**
     * El código nuevo. Es la ÚNICA cuenta: la usan la vista previa de la tarjeta y la cola al aplicar.
     *
     *   - quitar_ceros_a_la_izquierda: `ltrim(código, '0')`; «000» queda vacío; un código con letras («R100») no cambia.
     *   - quitar_prefijo: si el código empieza con el prefijo (sin distinguir mayúsculas) lo saca UNA vez; si no, igual.
     *   - agregar_prefijo: si el código no está vacío y no empieza ya con el prefijo, lo suma adelante.
     *
     * Siempre sobre `trim($codigo)`; un código null o vacío queda vacío.
     *
     * @param  string|null  $codigo
     * @param  string  $operacion  quitar_ceros_a_la_izquierda | quitar_prefijo | agregar_prefijo
     * @param  string|null  $prefijo  El prefijo literal (sólo con quitar_prefijo y agregar_prefijo).
     * @return string
     */
    public static function transformar($codigo, $operacion, $prefijo = '')
    {
        $codigo = trim((string) $codigo);
        $prefijo = (string) $prefijo;

        if ($codigo === '') {

            return '';
        }

        if ($operacion === self::OPERACION_QUITAR_CEROS) {

            // Se recortan los espacios de después: «0 123» no queda como « 123».
            return trim(ltrim($codigo, '0'));
        }

        if ($prefijo === '') {

            return $codigo;
        }

        // Si el código ya empieza con el prefijo, sin distinguir mayúsculas.
        $largo = mb_strlen($prefijo, 'UTF-8');
        $empieza_igual = mb_strtolower(mb_substr($codigo, 0, $largo, 'UTF-8'), 'UTF-8') === mb_strtolower($prefijo, 'UTF-8');

        if ($operacion === self::OPERACION_QUITAR_PREFIJO) {

            return $empieza_igual ? trim(mb_substr($codigo, $largo, null, 'UTF-8')) : $codigo;
        }

        if ($operacion === self::OPERACION_AGREGAR_PREFIJO) {

            return $empieza_igual ? $codigo : $prefijo . $codigo;
        }

        return $codigo;
    }

    /**
     * El código con el que se cruza hoy un artículo con SU proveedor: el de la fila del pivote si no está vacío y, si
     * no, el legado (el mismo criterio de CodigosDeProveedor::codigo_para()).
     *
     * @param  string|null  $legado  `articles.provider_code`.
     * @param  string|null  $pivote  `article_provider.provider_code` de su proveedor (null si no hay fila).
     * @return string
     */
    public static function codigo_efectivo($legado, $pivote)
    {
        $del_pivote = trim((string) $pivote);

        return $del_pivote !== '' ? $del_pivote : trim((string) $legado);
    }

    /**
     * La clave con la que se comparan dos códigos para saber si son el mismo (minúscula, sin espacios ni guiones).
     *
     * @param  string|null  $codigo
     * @return string
     */
    public static function clave_normalizada($codigo)
    {
        return CodigosDeProveedor::normalize_code(trim((string) $codigo));
    }

    // -------------------------------------------------------------------------------------------
    // La vista previa (la propuesta del asistente)
    // -------------------------------------------------------------------------------------------

    /**
     * Calcula, para los artículos del filtro, qué código quedaría y cuáles no se pueden cambiar. No toca la base.
     *
     * Clasifica cada artículo (del dueño y activos, en orden de id):
     *   - `iguales`: el código nuevo es igual al de hoy (o el artículo no tiene código);
     *   - `excluidos`: no se cambia, con su motivo — `vacio` (quedaría sin código), `largo` (más de 128), `repetido`
     *     (el código nuevo, normalizado, es igual al ACTUAL de otro artículo del mismo dueño y proveedor —incluidos
     *     los que no entran en el filtro y las filas del pivote de ese proveedor— o al NUEVO de otro de los que
     *     cambian: conservador y determinista, ninguno de los dos cambia) y `sin_proveedor`;
     *   - `cambian`: el resto.
     *
     * @param  int  $owner_id
     * @param  array  $filter_form  El filtro traducido (FiltroDeArticulosIaHelper::traducir()).
     * @param  string|null  $imagen  El filtro de imagen traducido.
     * @param  string  $operacion
     * @param  string  $prefijo
     * @return array  ['ids' => int[] (los que cambian, por id), 'ejemplos' => [{article_id, nombre, antes, despues}] (todos
     *                los que cambian), 'iguales' => int, 'excluidos' => [{article_id, nombre, antes, despues, motivo, con}]]
     */
    public static function vista_previa($owner_id, array $filter_form, $imagen, $operacion, $prefijo = '')
    {
        $articulos = FiltroDeArticulosIaHelper::query($owner_id, $filter_form, $imagen)
            ->orderBy('articles.id')
            ->get(['articles.id', 'articles.name', 'articles.provider_id', 'articles.provider_code']);

        // La fila del pivote del PROVEEDOR ACTUAL de cada artículo: [article_id => código].
        $pivotes = self::pivotes_de_los_articulos($articulos);

        $iguales = 0;
        $excluidos = [];

        // Los que podrían cambiar: [article_id => {nombre, antes, despues, provider_id}].
        $candidatos = [];

        foreach ($articulos as $articulo) {

            $id = (int) $articulo->id;
            /*
             * Lo que la persona ve en la ficha es el código del ARTÍCULO: si lo tiene, ése es el «antes» (aunque la
             * fila de article_provider difiera; aplicar() cambia las dos por separado). Sin código en el artículo,
             * el de la fila del proveedor.
             */
            $antes = trim((string) $articulo->provider_code) !== ''
                ? trim((string) $articulo->provider_code)
                : self::codigo_efectivo('', isset($pivotes[$id]) ? $pivotes[$id] : null);
            $despues = self::transformar($antes, $operacion, $prefijo);

            if ($despues === $antes) {

                $iguales++;
                continue;
            }

            if (is_null($articulo->provider_id)) {

                $excluidos[] = self::excluido($id, $articulo->name, $antes, $despues, 'sin_proveedor', '');
                continue;
            }

            if ($despues === '') {

                $excluidos[] = self::excluido($id, $articulo->name, $antes, $despues, 'vacio', '');
                continue;
            }

            if (mb_strlen($despues, 'UTF-8') > self::LARGO_MAXIMO) {

                $excluidos[] = self::excluido($id, $articulo->name, $antes, $despues, 'largo', '');
                continue;
            }

            $candidatos[$id] = ['nombre' => (string) $articulo->name, 'antes' => $antes, 'despues' => $despues, 'provider_id' => (int) $articulo->provider_id];
        }

        // Los códigos que ya existen en cada proveedor involucrado: [provider_id => [clave => [article_id => true]]].
        $existentes = [];

        // Los códigos nuevos entre los propios candidatos: ['provider:clave' => [article_id, …]].
        $nuevos = [];

        foreach ($candidatos as $id => $candidato) {

            $proveedor = $candidato['provider_id'];

            if (!isset($existentes[$proveedor])) {

                $existentes[$proveedor] = self::codigos_existentes($owner_id, $proveedor);
            }

            $nuevos[$proveedor . ':' . self::clave_normalizada($candidato['despues'])][] = $id;
        }

        $cambian = [];

        foreach ($candidatos as $id => $candidato) {

            $proveedor = $candidato['provider_id'];
            $clave = self::clave_normalizada($candidato['despues']);

            $con = '';

            // El código nuevo ya lo tiene OTRO artículo del proveedor.
            if (isset($existentes[$proveedor][$clave])) {

                foreach ($existentes[$proveedor][$clave] as $otro_id => $verdadero) {

                    if ((int) $otro_id !== (int) $id) {

                        $con = self::nombre_del_articulo($otro_id, $candidatos);
                        break;
                    }
                }
            }

            // O lo tomaría otro de los que cambian.
            if ($con === '' && count($nuevos[$proveedor . ':' . $clave]) > 1) {

                foreach ($nuevos[$proveedor . ':' . $clave] as $otro_id) {

                    if ((int) $otro_id !== (int) $id) {

                        $con = $candidatos[$otro_id]['nombre'];
                        break;
                    }
                }
            }

            if ($con !== '') {

                $excluidos[] = self::excluido($id, $candidato['nombre'], $candidato['antes'], $candidato['despues'], 'repetido', $con);
                continue;
            }

            $cambian[$id] = $candidato;
        }

        // Los excluidos en el orden de los artículos (por id), no en el de cada chequeo.
        usort($excluidos, function ($a, $b) {

            return $a['article_id'] - $b['article_id'];
        });

        $ids = [];
        $ejemplos = [];

        foreach ($cambian as $id => $candidato) {

            $ids[] = (int) $id;
            $ejemplos[] = ['article_id' => (int) $id, 'nombre' => $candidato['nombre'], 'antes' => $candidato['antes'], 'despues' => $candidato['despues']];
        }

        return ['ids' => $ids, 'ejemplos' => $ejemplos, 'iguales' => $iguales, 'excluidos' => $excluidos];
    }

    /**
     * La fila de un artículo que no se cambia.
     *
     * @param  int  $id
     * @param  string  $nombre
     * @param  string  $antes
     * @param  string  $despues
     * @param  string  $motivo
     * @param  string  $con  Con quién se repite (vacío si no es por repetido).
     * @return array
     */
    protected static function excluido($id, $nombre, $antes, $despues, $motivo, $con)
    {
        return ['article_id' => (int) $id, 'nombre' => (string) $nombre, 'antes' => $antes, 'despues' => $despues, 'motivo' => $motivo, 'con' => $con];
    }

    /**
     * El nombre de un artículo ya visto entre los candidatos o, si no, leído de la base.
     *
     * @param  int  $id
     * @param  array  $candidatos
     * @return string
     */
    protected static function nombre_del_articulo($id, array $candidatos)
    {
        if (isset($candidatos[$id])) {

            return $candidatos[$id]['nombre'];
        }

        return (string) DB::table('articles')->where('id', (int) $id)->value('name');
    }

    /**
     * El código de la fila del pivote del PROVEEDOR ACTUAL de cada artículo.
     *
     * @param  \Illuminate\Support\Collection  $articulos  Con `id` y `provider_id`.
     * @return array<int, string>  [article_id => provider_code]
     */
    protected static function pivotes_de_los_articulos($articulos)
    {
        $proveedor_de = [];

        foreach ($articulos as $articulo) {

            if (!is_null($articulo->provider_id)) {

                $proveedor_de[(int) $articulo->id] = (int) $articulo->provider_id;
            }
        }

        $pivotes = [];

        foreach (array_chunk(array_keys($proveedor_de), 500) as $tanda) {

            $filas = DB::table('article_provider')->whereIn('article_id', $tanda)->get(['article_id', 'provider_id', 'provider_code']);

            foreach ($filas as $fila) {

                if (isset($proveedor_de[(int) $fila->article_id]) && $proveedor_de[(int) $fila->article_id] === (int) $fila->provider_id) {

                    $pivotes[(int) $fila->article_id] = (string) $fila->provider_code;
                }
            }
        }

        return $pivotes;
    }

    /**
     * Los códigos que hoy tienen los artículos del dueño con un proveedor: el legado de los artículos cuyo proveedor
     * es ese y las filas del pivote de ese proveedor (de artículos del dueño), normalizados.
     *
     * @param  int  $owner_id
     * @param  int  $provider_id
     * @return array<string, array<int, bool>>  [clave normalizada => [article_id => true]]
     */
    public static function codigos_existentes($owner_id, $provider_id)
    {
        $mapa = [];

        $legados = DB::table('articles')
            ->where('user_id', (int) $owner_id)
            ->where('provider_id', (int) $provider_id)
            ->whereNotNull('provider_code')
            ->where('provider_code', '<>', '')
            ->get(['id', 'provider_code']);

        foreach ($legados as $fila) {

            $clave = self::clave_normalizada($fila->provider_code);

            if ($clave !== '') {

                $mapa[$clave][(int) $fila->id] = true;
            }
        }

        $pivotes = DB::table('article_provider')
            ->join('articles', 'articles.id', '=', 'article_provider.article_id')
            ->where('articles.user_id', (int) $owner_id)
            ->where('article_provider.provider_id', (int) $provider_id)
            ->whereNotNull('article_provider.provider_code')
            ->where('article_provider.provider_code', '<>', '')
            ->get(['article_provider.article_id', 'article_provider.provider_code']);

        foreach ($pivotes as $fila) {

            $clave = self::clave_normalizada($fila->provider_code);

            if ($clave !== '') {

                $mapa[$clave][(int) $fila->article_id] = true;
            }
        }

        return $mapa;
    }

    // -------------------------------------------------------------------------------------------
    // El ítem del update_form y la cola
    // -------------------------------------------------------------------------------------------

    /**
     * El ítem del update_form de un cambio de código de proveedor.
     *
     * @param  string  $operacion
     * @param  string  $prefijo
     * @param  array<int, int>  $ids  Los artículos que vio la persona (los únicos que se tocan).
     * @return array
     */
    public static function item_del_formulario($operacion, $prefijo, array $ids)
    {
        return [
            'type'      => self::TIPO,
            'key'       => self::CLAVE,
            'operacion' => (string) $operacion,
            'prefijo'   => (string) $prefijo,
            'ids'       => array_values(array_map('intval', $ids)),
        ];
    }

    /**
     * true si el ítem del update_form es un cambio de código de proveedor.
     *
     * @param  mixed  $form
     * @return bool
     */
    public static function es_de_la_masiva($form)
    {
        return is_array($form)
            && isset($form['type'])
            && $form['type'] === self::TIPO;
    }

    /**
     * true si el cambio del historial (el `changes_json` de un artículo) es de esta rama.
     *
     * @param  mixed  $change
     * @return bool
     */
    public static function es_cambio_de_la_masiva($change)
    {
        return is_array($change)
            && isset($change['operation'])
            && $change['operation'] === self::OPERACION;
    }

    /**
     * Aplica el cambio a un artículo y devuelve el cambio con la forma de siempre, o null si no cambió nada.
     *
     * Sólo si el artículo es del dueño de la masiva y su id está en `ids` (lo que vio la persona). Recalcula con
     * transformar() sobre el legado y sobre la fila del pivote de su proveedor, por separado, y vuelve a chequear
     * contra la base que ningún OTRO artículo del dueño con ese proveedor (legado o pivote) tenga ya el código nuevo:
     * si lo tiene, no toca ese campo. Escribe el legado con save() y el pivote con un update de la fila.
     *
     * @param  \App\Models\Article  $model
     * @param  array  $form  El ítem del update_form.
     * @param  \App\Models\User|null  $owner  El dueño de la masiva (en la cola no hay sesión).
     * @param  \ArrayObject|null  $memoria  Memoria de la corrida (el mapa de códigos del proveedor se arma una vez).
     * @return array|null
     */
    public static function aplicar($model, array $form, $owner = null, $memoria = null)
    {
        if (!$model || !isset($model->id)) {

            return null;
        }

        // 🔴 El artículo tiene que ser del dueño de la masiva: un id ajeno no se toca.
        if (!is_null($owner) && (int) $model->user_id !== (int) $owner->id) {

            return null;
        }

        // 🔴 Sólo lo que vio la persona en la tarjeta: un artículo que entró después no se toca.
        $ids = isset($form['ids']) && is_array($form['ids']) ? array_map('intval', $form['ids']) : [];

        if (!in_array((int) $model->id, $ids, true) || is_null($model->provider_id)) {

            return null;
        }

        $operacion = isset($form['operacion']) ? (string) $form['operacion'] : '';
        $prefijo = isset($form['prefijo']) ? (string) $form['prefijo'] : '';

        if (!in_array($operacion, self::operaciones(), true)) {

            return null;
        }

        $dueno_id = (int) $model->user_id;
        $proveedor_id = (int) $model->provider_id;

        $legado_antes = $model->provider_code;
        $legado_despues = self::transformar($legado_antes, $operacion, $prefijo);

        $fila = DB::table('article_provider')->where('article_id', (int) $model->id)->where('provider_id', $proveedor_id)->first();
        $pivote_antes = $fila ? $fila->provider_code : null;
        $pivote_despues = $fila ? self::transformar($pivote_antes, $operacion, $prefijo) : null;

        $mapa = self::mapa_de_codigos($dueno_id, $proveedor_id, $memoria);

        $cambia_legado = self::se_puede_escribir($legado_antes, $legado_despues, (int) $model->id, $mapa);
        $cambia_pivote = $fila ? self::se_puede_escribir($pivote_antes, $pivote_despues, (int) $model->id, $mapa) : false;

        if (!$cambia_legado && !$cambia_pivote) {

            return null;
        }

        if ($cambia_legado) {

            $model->provider_code = $legado_despues;
            $model->save();
        }

        if ($cambia_pivote) {

            DB::table('article_provider')
                ->where('article_id', (int) $model->id)
                ->where('provider_id', $proveedor_id)
                ->update(['provider_code' => $pivote_despues, 'updated_at' => now()]);
        }

        // El mapa de la corrida sigue al día: lo que acaba de tomar este artículo ya no está libre.
        self::actualizar_mapa(
            $dueno_id,
            $proveedor_id,
            $memoria,
            (int) $model->id,
            [$cambia_legado ? $legado_antes : null, $cambia_pivote ? $pivote_antes : null],
            [$cambia_legado ? $legado_despues : null, $cambia_pivote ? $pivote_despues : null]
        );

        return [
            'prop_key'       => self::CLAVE,
            'old_value'      => $legado_antes,
            'new_value'      => $cambia_legado ? $legado_despues : $legado_antes,
            'operation'      => self::OPERACION,
            'form_key'       => self::FORM_KEY,
            'pivot_anterior' => [
                'provider_id' => $proveedor_id,
                'antes'       => $pivote_antes,
                'despues'     => $cambia_pivote ? $pivote_despues : $pivote_antes,
            ],
        ];
    }

    /**
     * true si un campo (legado o pivote) se puede escribir: el código nuevo es distinto, no queda vacío, entra en la
     * columna y ningún OTRO artículo del proveedor lo tiene.
     *
     * @param  string|null  $antes
     * @param  string|null  $despues
     * @param  int  $article_id
     * @param  array<string, array<int, bool>>  $mapa  codigos_existentes() del proveedor.
     * @return bool
     */
    protected static function se_puede_escribir($antes, $despues, $article_id, array $mapa)
    {
        if (is_null($despues) || $despues === trim((string) $antes) || trim((string) $antes) === '') {

            return false;
        }

        if ($despues === '' || mb_strlen($despues, 'UTF-8') > self::LARGO_MAXIMO) {

            return false;
        }

        $clave = self::clave_normalizada($despues);

        if (isset($mapa[$clave])) {

            foreach ($mapa[$clave] as $otro_id => $verdadero) {

                if ((int) $otro_id !== $article_id) {

                    return false;
                }
            }
        }

        return true;
    }

    /**
     * El mapa de códigos del proveedor: de la memoria de la corrida si está (se arma una sola vez), o recién leído.
     *
     * @param  int  $owner_id
     * @param  int  $provider_id
     * @param  \ArrayObject|null  $memoria
     * @return array<string, array<int, bool>>
     */
    protected static function mapa_de_codigos($owner_id, $provider_id, $memoria)
    {
        if (!($memoria instanceof \ArrayObject)) {

            return self::codigos_existentes($owner_id, $provider_id);
        }

        $clave = self::MEMORIA . $owner_id . ':' . $provider_id;

        if (!isset($memoria[$clave])) {

            $memoria[$clave] = self::codigos_existentes($owner_id, $provider_id);
        }

        return $memoria[$clave];
    }

    /**
     * Sigue el mapa de la corrida después de escribir un artículo: saca sus códigos de antes y suma los de después.
     *
     * @param  int  $owner_id
     * @param  int  $provider_id
     * @param  \ArrayObject|null  $memoria
     * @param  int  $article_id
     * @param  array<int, string|null>  $antes
     * @param  array<int, string|null>  $despues
     * @return void
     */
    protected static function actualizar_mapa($owner_id, $provider_id, $memoria, $article_id, array $antes, array $despues)
    {
        if (!($memoria instanceof \ArrayObject)) {

            return;
        }

        $mapa = self::mapa_de_codigos($owner_id, $provider_id, $memoria);

        foreach ($antes as $codigo) {

            if (!is_null($codigo) && self::clave_normalizada($codigo) !== '') {

                unset($mapa[self::clave_normalizada($codigo)][$article_id]);
            }
        }

        foreach ($despues as $codigo) {

            if (!is_null($codigo) && self::clave_normalizada($codigo) !== '') {

                $mapa[self::clave_normalizada($codigo)][$article_id] = true;
            }
        }

        $memoria[self::MEMORIA . $owner_id . ':' . $provider_id] = $mapa;
    }

    /**
     * Revierte el cambio de un artículo: el legado vuelve a su `old` y la fila del pivote a `pivot_anterior.antes`,
     * esta última sólo si hoy vale `pivot_anterior.despues` (no pisa una edición posterior).
     *
     * @param  \App\Models\Article  $model
     * @param  array  $change  El cambio del historial (`old`, `new`, `operation`, `pivot_anterior`).
     * @return array|null  El cambio de la reversión (`old`, `new`, `operation` = revert) o null si no hubo nada que devolver.
     */
    public static function revertir($model, array $change)
    {
        $hubo_cambio = false;
        $legado_antes_de_revertir = $model->provider_code;

        $viejo = array_key_exists('old', $change) ? $change['old'] : null;
        $nuevo = array_key_exists('new', $change) ? $change['new'] : null;

        // El legado: sólo si la masiva lo cambió.
        if ($viejo !== $nuevo && $legado_antes_de_revertir !== $viejo) {

            $model->provider_code = $viejo;
            $model->save();
            $hubo_cambio = true;
        }

        $pivote = isset($change['pivot_anterior']) && is_array($change['pivot_anterior']) ? $change['pivot_anterior'] : null;

        if (!is_null($pivote) && isset($pivote['provider_id']) && array_key_exists('antes', $pivote) && array_key_exists('despues', $pivote) && $pivote['antes'] !== $pivote['despues']) {

            $actualizadas = DB::table('article_provider')
                ->where('article_id', (int) $model->id)
                ->where('provider_id', (int) $pivote['provider_id'])
                ->where('provider_code', $pivote['despues'])
                ->update(['provider_code' => $pivote['antes'], 'updated_at' => now()]);

            if ($actualizadas > 0) {

                $hubo_cambio = true;
            }
        }

        if (!$hubo_cambio) {

            return null;
        }

        return [
            'old'       => $legado_antes_de_revertir,
            'new'       => $viejo,
            'operation' => 'revert',
        ];
    }
}
