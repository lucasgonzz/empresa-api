<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\DeleteModelsHelper;
use App\Http\Controllers\Helpers\masivas\EjecucionPorTandasHelper;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\InventoryLinkage;

/**
 * BORRADO MASIVO DE ARTÍCULOS PROPUESTO POR EL ASISTENTE (misión agente-borrado-masivo, 19/12/2026):
 * «eliminá todos los productos», «borrá los de tal categoría o proveedor».
 *
 * 🔴 EL CASO REAL (Cali Deco Home, 19/12/2026). El cliente, con el agente en modo «directo», pidió
 * «eliminá todos los productos» y el agente le pidió confirmar artículo por artículo: la única forma de
 * borrar que tenía era proponer_baja (UNA tarjeta por registro, que nunca se auto-confirma), así que
 * «todos» eran N tarjetas y N confirmaciones. Ahora hay UNA tarjeta para todo el conjunto y UNA sola
 * confirmación de la persona, también en modo directo.
 *
 * CÓMO SE ARMA EL CONJUNTO. Los artículos ACTIVOS del dueño (FiltroDeArticulosIaHelper::query(), siempre
 * `user_id = owner_id`) que cumplen los filtros opcionales (los mismos de la actualización masiva),
 * acotados si vinieron a los `articulo_ids` que devolvió otra herramienta. Hay que decir el alcance: o
 * `todos: true` (la marca explícita de «todo el catálogo»), o filtros, o ids. 🔴 Un filtro vacío por
 * error del modelo NUNCA alcanza el catálogo entero: es la versión del agente de la guarda de
 * DeleteController («No se permite eliminar todos los artículos»).
 *
 * CÓMO SE EJECUTA. Por el MISMO camino que la pantalla: DeleteModelsHelper::encolar_eliminacion_en_segundo_plano()
 * (proceso visible `eliminacion_masiva` + ProcessDeleteModelsJob), que por cada artículo llama a
 * ArticleController::destroy() (receta, Tienda Nube, comercios vinculados, combos) y deja el historial y
 * la notificación final. Los artículos van a la Papelera (SoftDeletes) y se restauran desde ahí; lo que
 * NO se deshace al restaurar es la baja en Tienda Nube y en los comercios vinculados, y la tarjeta lo dice.
 *
 * 🔴 NUNCA SE AUTO-CONFIRMA (HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES): borrar lo confirma siempre la
 * persona, en cualquier modo. Lo que cambia respecto de proponer_baja es que es UNA confirmación.
 *
 * 🔴 EN ejecutar() SOLO ENTRAN LOS QUE LA PERSONA VIO. La tarjeta guarda los ids alcanzados al proponer; al
 * confirmar se vuelve a armar el conjunto con el mismo criterio y se encolan solo los que están en los DOS
 * (un artículo que entró después no se borra sin que nadie lo haya visto). Si cambió más de un 10 % (y más
 * de 3) se corta y se pide de nuevo.
 *
 * PHP 7.4: sin match, sin str_contains, sin nullsafe, sin argumentos nombrados, sin union types.
 */
class PropuestaBorradoMasivoArticulosIaHelper
{
    /** El permiso de borrar artículos del listado. */
    const PERMISO = 'article.delete';

    /** Tope de artículos de una tarjeta: el techo del motor de masivas, sin repetir el número. */
    const TOPE = EjecucionPorTandasHelper::MAXIMO_ARTICULOS;

    /** Cuántos nombres de ejemplo van en la tarjeta y en la respuesta. */
    const MAX_EJEMPLOS = 5;

    const TITULO = 'Borrado de artículos';

    const AVISO = 'Van a la Papelera (menú Papelera → Artículos) y desde ahí se pueden restaurar. Desaparecen del listado, de Vender y de la tienda online. Corre en segundo plano y el sistema avisa al terminar. Al restaurar no vuelven solos a Tienda Nube ni a los comercios vinculados.';

    /**
     * Herramienta proponer_borrado_masivo_de_articulos.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input  todos, filtros, articulo_ids, reemplaza_a
     * @return array  La respuesta de la herramienta.
     */
    public static function proponer(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input)
    {
        if (!PermisosIaHelper::puede($contexto->persona, self::PERMISO)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_permiso('el borrado de artículos'));
        }

        $criterio = self::criterio_del_input($contexto, $input);

        if (RespuestaDeCargaIa::es_negativa($criterio)) {

            return $criterio;
        }

        $conjunto = self::conjunto($contexto->owner_id, $criterio);

        if (RespuestaDeCargaIa::es_negativa($conjunto)) {

            return $conjunto;
        }

        $total = count($conjunto['ids']);

        if ($total === 0) {

            return RespuestaDeCargaIa::error(
                'No hay artículos activos para borrar'
                . (count($criterio['legibles']) ? ' con esos filtros (' . implode('; ', $criterio['legibles']) . ')' : '')
                . '. Revisá con la persona qué quiere borrar; podés contar con contar_articulos_por_filtro.'
            );
        }

        // Cuántos activos tiene el dueño en total: si coincide, la persona tiene que ver que son TODOS.
        $total_activos = (int) FiltroDeArticulosIaHelper::query((int) $contexto->owner_id, [], null)->count();

        $renglones = [
            ['etiqueta' => 'Artículos alcanzados', 'valor' => (string) $total],
        ];

        if ($criterio['todos']) {

            $renglones[] = ['etiqueta' => 'Filtro', 'valor' => 'Todos los artículos activos'];

        } else {

            foreach ($criterio['legibles'] as $legible) {

                $renglones[] = ['etiqueta' => 'Filtro', 'valor' => $legible];
            }
        }

        foreach ($conjunto['muestra'] as $nombre) {

            $renglones[] = ['etiqueta' => 'Ejemplo', 'valor' => $nombre];
        }

        if ($total === $total_activos) {

            $renglones[] = ['etiqueta' => 'Atención', 'valor' => 'Son TODOS los artículos activos del negocio.'];
        }

        $comercios_vinculados = (int) InventoryLinkage::where('user_id', (int) $contexto->owner_id)->count();

        if ($comercios_vinculados > 0) {

            $renglones[] = ['etiqueta' => 'Atención', 'valor' => 'También se borran sus copias en los ' . $comercios_vinculados . ' comercios vinculados.'];
        }

        if (env('USA_TIENDA_NUBE', false) && $conjunto['en_tienda_nube'] > 0) {

            $renglones[] = ['etiqueta' => 'Atención', 'valor' => $conjunto['en_tienda_nube'] . ' están publicados en Tienda Nube y se sacan de ahí.'];
        }

        $datos = [
            // Los que vio la persona: en ejecutar() solo entran éstos (ver el 🔴 del docblock).
            'ids'            => $conjunto['ids'],
            'total_estimado' => $total,
            'todos'          => $criterio['todos'],
            'filtros'        => $criterio['filtros'],
            'filter_form'    => $criterio['filter_form'],
            'imagen'         => $criterio['imagen'],
            'articulo_ids'   => $criterio['articulo_ids'],
            'legibles'       => $criterio['legibles'],
            'muestra'        => $conjunto['muestra'],
        ];

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_BORRADO_MASIVO_ARTICULOS,
            self::clave($criterio),
            $datos,
            ['titulo' => self::TITULO, 'renglones' => $renglones, 'aviso' => self::AVISO],
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        return AccionesIaHelper::respuesta_de_propuesta(
            $creada,
            'Borrado de ' . $total . ' artículos',
            [
                'articulos_alcanzados' => $total,
                'filtros_legibles'     => $criterio['legibles'],
                'muestra'              => $conjunto['muestra'],
                'como_contarlo'        => 'Decile cuántos artículos alcanza, dos o tres nombres de la muestra y que es UNA sola confirmación para todos; van a la Papelera y se pueden restaurar. Nunca armes una tarjeta por artículo. No se hace sola en ningún modo: nunca digas que ya se borraron.',
            ]
        );
    }

    /**
     * Encola el borrado por el mismo camino que la pantalla. Corre en el request del clic (o con la
     * persona puesta por el canal de WhatsApp), adentro de la transacción de EjecutorAccionesIaHelper.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessageAction  $accion
     * @return array  resultado {texto, ruta}
     *
     * @throws AccionIaException  422 si ya no se puede hacer.
     */
    public static function ejecutar(ContextoDeCargaIa $contexto, AiMessageAction $accion)
    {
        if (!PermisosIaHelper::puede($contexto->persona, self::PERMISO)) {

            throw new AccionIaException(422, PermisosIaHelper::mensaje_sin_permiso('el borrado de artículos'));
        }

        $datos = is_array($accion->datos) ? $accion->datos : [];

        // Los ids que vio la persona al proponer.
        $vistos = isset($datos['ids']) && is_array($datos['ids']) ? array_map('intval', $datos['ids']) : [];

        if (!count($vistos)) {

            throw new AccionIaException(422, 'Esta tarjeta no tiene ningún artículo para borrar. Pedímelo de nuevo.');
        }

        $criterio = [
            'todos'        => !empty($datos['todos']),
            'filter_form'  => isset($datos['filter_form']) && is_array($datos['filter_form']) ? $datos['filter_form'] : [],
            'imagen'       => isset($datos['imagen']) ? $datos['imagen'] : null,
            'articulo_ids' => isset($datos['articulo_ids']) && is_array($datos['articulo_ids']) ? $datos['articulo_ids'] : [],
            'legibles'     => isset($datos['legibles']) && is_array($datos['legibles']) ? $datos['legibles'] : [],
        ];

        $fresco = self::conjunto($contexto->owner_id, $criterio);

        if (RespuestaDeCargaIa::es_negativa($fresco)) {

            throw new AccionIaException(422, (string) $fresco['error']);
        }

        // Solo los que vio la persona Y siguen siendo activos del dueño dentro del criterio.
        $ids = array_values(array_intersect($vistos, $fresco['ids']));

        $estimado = isset($datos['total_estimado']) ? (int) $datos['total_estimado'] : count($vistos);

        if (!count($ids)) {

            throw new AccionIaException(422, 'Ya no queda ninguno de esos artículos para borrar.');
        }

        if (abs($estimado - count($ids)) > max(3, (int) ceil($estimado * 0.10))) {

            throw new AccionIaException(422, 'Cambió la cantidad (eran ' . $estimado . ', ahora son ' . count($ids) . '): pedímelo de nuevo.');
        }

        $persona = $contexto->persona;

        $auth_user_id = !is_null($persona) ? (int) $persona->id : (int) $contexto->conversation->auth_user_id;

        // El criterio legible que queda en el historial de filtros del borrado.
        $criterio_legible = $criterio['todos'] ? 'todos los artículos' : implode('; ', $criterio['legibles']);

        $resultado = DeleteModelsHelper::encolar_eliminacion_en_segundo_plano(
            'article',
            $ids,
            (int) $contexto->owner_id,
            $auth_user_id,
            [['key' => 'Asistente: ' . $criterio_legible]]
        );

        return [
            'texto' => 'Borrado encolado: ' . $resultado['queued_count'] . ' artículos. Van a la Papelera; te aviso en el sistema cuando termine.',
            'ruta'  => [
                'name'   => 'papelera',
                'params' => ['view' => 'articulos'],
                'texto'  => 'Ver la papelera',
            ],
        ];
    }

    /**
     * Lee y valida el input de la IA: `todos`, los filtros (traducidos por FiltroDeArticulosIaHelper, los
     * mismos de la masiva) y los ids opcionales. Sin alcance no hay conjunto.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $input
     * @return array  El criterio, o la respuesta negativa.
     */
    protected static function criterio_del_input(ContextoDeCargaIa $contexto, array $input)
    {
        // `todos` es la marca explícita de «todo el catálogo».
        $todos = EntradaDeCargaIa::valor($input, 'todos') === true;

        $filtros = EntradaDeCargaIa::valor($input, 'filtros');
        $filtros = is_array($filtros) ? array_values($filtros) : [];

        $articulo_ids = self::ids_del_input(EntradaDeCargaIa::valor($input, 'articulo_ids'));

        if (!$todos && !count($filtros) && !count($articulo_ids)) {

            return RespuestaDeCargaIa::faltan(['qué artículos: todos (todos = true), los de un filtro o cuáles']);
        }

        if ($todos && (count($filtros) || count($articulo_ids))) {

            return RespuestaDeCargaIa::error('Elegí una: todos, o con filtros/ids. Con todos: true no se mandan filtros ni articulo_ids.');
        }

        $traducido = FiltroDeArticulosIaHelper::traducir($filtros, $contexto->owner_id);

        if (RespuestaDeCargaIa::es_negativa($traducido)) {

            return $traducido;
        }

        $legibles = $traducido['legibles'];

        if (count($articulo_ids)) {

            $legibles[] = 'Artículos elegidos: ' . count($articulo_ids);
        }

        return [
            'todos'        => $todos,
            'filtros'      => $filtros,
            'filter_form'  => $traducido['filter_form'],
            'imagen'       => $traducido['imagen'],
            'articulo_ids' => $articulo_ids,
            'legibles'     => $legibles,
        ];
    }

    /**
     * Los artículos que alcanza el criterio: ids (en orden), una muestra de nombres y cuántos están en
     * Tienda Nube. Siempre activos y del dueño (FiltroDeArticulosIaHelper::query()).
     *
     * @param  int  $owner_id
     * @param  array  $criterio  filter_form, imagen, articulo_ids
     * @return array  ['ids' => int[], 'muestra' => string[], 'en_tienda_nube' => int] o la respuesta negativa.
     */
    protected static function conjunto($owner_id, array $criterio)
    {
        $query = FiltroDeArticulosIaHelper::query((int) $owner_id, $criterio['filter_form'], $criterio['imagen']);

        if (count($criterio['articulo_ids'])) {

            $query->whereIn('articles.id', array_map('intval', $criterio['articulo_ids']));
        }

        $candidatos = (int) (clone $query)->count();

        if ($candidatos > self::TOPE) {

            return RespuestaDeCargaIa::error(
                'Son ' . number_format($candidatos, 0, ',', '.') . ' artículos y un borrado masivo alcanza hasta '
                . number_format(self::TOPE, 0, ',', '.') . '. Dividilo con un filtro más angosto (por ejemplo por categoría o por proveedor).'
            );
        }

        $ids = [];
        $muestra = [];
        $en_tienda_nube = 0;

        // Por tandas de 1000 ordenadas por id: no se cargan todos los modelos de una vez. reorder() descarta cualquier orden del filtro.
        $articulos_lazy = $query->reorder()->select(['articles.id', 'articles.name', 'articles.tiendanube_product_id'])->lazyById(1000, 'articles.id', 'id');

        foreach ($articulos_lazy as $articulo) {

            $ids[] = (int) $articulo->id;

            if (count($muestra) < self::MAX_EJEMPLOS) {

                $muestra[] = (string) $articulo->name;
            }

            if (!empty($articulo->tiendanube_product_id)) {

                $en_tienda_nube++;
            }
        }

        return ['ids' => $ids, 'muestra' => $muestra, 'en_tienda_nube' => $en_tienda_nube];
    }

    /**
     * La clave de la tarjeta: el mismo pedido arma la misma clave (una segunda llamada reemplaza a la
     * primera en lugar de dejar dos tarjetas vivas).
     *
     * @param  array  $criterio
     * @return string
     */
    public static function clave(array $criterio)
    {
        return 'borrado_masivo_articulos:' . sha1((string) json_encode([
            $criterio['todos'], $criterio['filtros'], $criterio['articulo_ids'],
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Los ids que mandó el modelo (enteros positivos, sin repetir), o [] si no mandó.
     *
     * @param  mixed  $valor
     * @return array<int, int>
     */
    protected static function ids_del_input($valor)
    {
        if (!is_array($valor)) {

            return [];
        }

        $ids = [];

        foreach ($valor as $id) {

            if ((is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0) {

                $ids[(int) $id] = (int) $id;
            }
        }

        return array_values($ids);
    }
}
