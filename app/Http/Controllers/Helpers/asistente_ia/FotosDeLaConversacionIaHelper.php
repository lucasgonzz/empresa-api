<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\AiMessageImagen;
use Carbon\Carbon;

/**
 * DÓNDE BUSCAN SU FOTO LAS HERRAMIENTAS QUE USAN LAS FOTOS DEL DUEÑO (misión
 * asistente-fotos-barras-y-compras, 24/9/2026). Un solo lugar para las cuatro que las usan: la foto
 * de un artículo, la de una sucursal, la compra con factura y el alta de un artículo con su foto.
 *
 * 🔴 POR QUÉ SE SACÓ LA VENTANA DE 6 MENSAJES. Hasta hoy cada herramienta miraba sólo los últimos
 * seis mensajes de la conversación, y eso rompió en demo3 (conv 10, 24/9/2026): el dueño mandó la
 * foto, hubo un ida y vuelta, dijo "Dale", y cuando el asistente volvió a armar la asignación la
 * foto ya estaba siete mensajes atrás — seguía sin gestionar (`gestionada_at` NULL) y el asistente
 * le pidió que la reenviara. Una foto que la persona YA MANDÓ no se le vuelve a pedir: el corte ahora
 * es por TIEMPO (las últimas HORAS horas, el mismo vencimiento que una tarjeta en AiMessageAction)
 * y no por cantidad de mensajes, que depende de cuánto se charló en el medio.
 *
 * 🔴 SÓLO FOTOS DE MENSAJES `rol = user`. Desde esta misma misión, la búsqueda por código de barras
 * guarda la foto que encuentra en internet como una fila más de `ai_message_imagenes`, colgada del
 * mensaje del ASISTENTE en curso. Sin este filtro, esa foto de internet se tomaría como "la que me
 * mandaste" y terminaría asignada a otro artículo, o como página de una factura. La foto de
 * internet se usa sólo cuando el modelo la pide explícita por su `imagen_id` (ver
 * AltaDeArticuloConFotoIaHelper). No sacar el filtro "para simplificar".
 *
 * 🔴 Y LA COMPRA NO TOMA "TODAS LAS DE 24 HORAS": toma la ÚLTIMA TANDA (ver ultima_tanda()). Es la
 * guarda del hallazgo B del chequeo de la misión asistente-por-whatsapp —la góndola que el dueño
 * mandó a la mañana preguntando un precio no puede entrar como página de la factura que manda a la
 * tarde—, que antes sostenía la ventana de mensajes y ahora sostiene la tanda.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class FotosDeLaConversacionIaHelper
{
    /**
     * Hasta cuántas horas hacia atrás se busca una foto del dueño. Es el mismo vencimiento que una
     * tarjeta (AiMessageAction::HORAS_VENCIMIENTO): lo que el dueño mandó ayer a la mañana ya no es
     * "la foto que te acabo de mandar", y una tarjeta de esa hora tampoco se podría confirmar.
     */
    const HORAS = AiMessageAction::HORAS_VENCIMIENTO;

    /**
     * La foto más nueva que el dueño mandó en esta conversación y todavía no se usó, o null.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant que está proponiendo.
     * @return \App\Models\AiMessageImagen|null
     */
    public static function la_mas_nueva(ContextoDeCargaIa $contexto, AiMessage $mensaje)
    {
        return self::sin_gestionar($contexto, $mensaje)
                    ->orderBy('ai_message_id', 'DESC')
                    ->orderBy('orden', 'DESC')
                    ->orderBy('id', 'DESC')
                    ->first();
    }

    /**
     * Las fotos de la ÚLTIMA TANDA que mandó el dueño, en el orden en que las mandó.
     *
     * Una tanda son los mensajes del dueño CON FOTOS seguidos, contando hacia atrás desde el ÚLTIMO
     * mensaje suyo que trajo fotos: se corta en el primer mensaje del dueño SIN fotos. Las respuestas
     * del asistente en el medio no cortan, porque el admin despacha un turno por cada mensaje que
     * entra y una factura de tres páginas mandada en tres fotos llega intercalada con las respuestas
     * de esos turnos. De esa tanda vuelven sólo las que todavía no se usaron.
     *
     * 🔴 Es lo que reemplaza a la ventana de mensajes para la compra con factura: la distancia ya no
     * importa (la factura puede estar diez mensajes atrás, tras una charla sobre el proveedor), pero
     * una foto de otro momento de la charla —separada de la factura por un mensaje de texto del
     * dueño, como la góndola del hallazgo B— no se suma como página.
     *
     * 🔴 Y ARRANCA EN EL ÚLTIMO MENSAJE CON FOTOS AUNQUE YA SE HAYAN USADO (correcciones del
     * 24/9/2026). Si arrancara en "la foto sin usar más nueva", después de cargar una factura una
     * foto vieja que quedó suelta de la mañana pasaba a ser "la última tanda", y la foto de una
     * sucursal —que en "resuelto" se asigna sola— se la llevaba sin que nadie la viera. Si la última
     * tanda ya se usó entera, no hay tanda: la herramienta dice que no tiene foto y se le pide.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant que está proponiendo.
     * @return array<int, \App\Models\AiMessageImagen>
     */
    public static function ultima_tanda(ContextoDeCargaIa $contexto, AiMessage $mensaje)
    {
        return self::tanda_de((int) $contexto->conversation->id, (int) $contexto->owner_id, (int) $mensaje->id);
    }

    /**
     * La última tanda (ver ultima_tanda()) con la conversación, el dueño y el tope por id, para quien
     * no tiene un ContextoDeCargaIa a mano: el armado del historial que viaja al modelo.
     *
     * @param  int  $conversation_id
     * @param  int  $owner_id
     * @param  int  $hasta_id  Se miran los mensajes con id menor o igual a éste.
     * @return array<int, \App\Models\AiMessageImagen>
     */
    public static function tanda_de($conversation_id, $owner_id, $hasta_id)
    {
        /*
         * Los mensajes del dueño de las últimas HORAS, del más nuevo al más viejo: se saltean los del
         * final que no tienen fotos (el "¿de quién es?" contestado después) hasta el primero con
         * fotos, y desde ahí se juntan hasta el primero sin fotos.
         */
        $mensajes_del_dueno = AiMessage::where('ai_conversation_id', (int) $conversation_id)
                                        ->where('rol', 'user')
                                        ->where('id', '<=', (int) $hasta_id)
                                        ->where('created_at', '>=', self::desde())
                                        ->orderBy('id', 'DESC')
                                        ->withCount('imagenes')
                                        ->get(['id']);

        $de_la_tanda = [];

        foreach ($mensajes_del_dueno as $del_dueno) {

            $con_fotos = (int) $del_dueno->imagenes_count > 0;

            if (!$con_fotos && !count($de_la_tanda)) {

                continue;
            }

            if (!$con_fotos) {

                break;
            }

            $de_la_tanda[] = (int) $del_dueno->id;
        }

        if (!count($de_la_tanda)) {

            return [];
        }

        return AiMessageImagen::where('user_id', (int) $owner_id)
                                ->sinGestionar()
                                ->where('created_at', '>=', self::desde())
                                ->whereIn('ai_message_id', $de_la_tanda)
                                ->orderBy('ai_message_id')
                                ->orderBy('orden')
                                ->orderBy('id')
                                ->get()
                                ->all();
    }

    /**
     * La más nueva de la última tanda, o null: la foto de una SUCURSAL, que en "resuelto" se asigna
     * sola y por eso no puede agarrar una foto suelta de otro momento (ver el segundo 🔴 de
     * ultima_tanda()).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje
     * @return \App\Models\AiMessageImagen|null
     */
    public static function la_mas_nueva_de_la_ultima_tanda(ContextoDeCargaIa $contexto, AiMessage $mensaje)
    {
        $tanda = self::ultima_tanda($contexto, $mensaje);

        return count($tanda) ? $tanda[count($tanda) - 1] : null;
    }

    /**
     * Una foto puntual por su id, si es de ESTA conversación, del dueño de la cuenta y todavía no se
     * usó. Sirve para la foto que devolvió otra herramienta (la búsqueda por código de barras la
     * cuelga del mensaje del asistente), así que acá NO se filtra por rol: lo que se exige es que
     * sea de esta conversación. El id lo manda el modelo, y un id suelto de otra conversación u
     * otro negocio no puede terminar publicado en este catálogo.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  mixed  $imagen_id
     * @return \App\Models\AiMessageImagen|null
     */
    public static function por_id(ContextoDeCargaIa $contexto, $imagen_id)
    {
        $imagen_id = is_numeric($imagen_id) ? (int) $imagen_id : 0;

        if ($imagen_id <= 0) {

            return null;
        }

        $conversation_id = (int) $contexto->conversation->id;

        return AiMessageImagen::where('id', $imagen_id)
                                ->where('user_id', $contexto->owner_id)
                                ->sinGestionar()
                                ->whereHas('message', function ($q) use ($conversation_id) {
                                    $q->where('ai_conversation_id', $conversation_id);
                                })
                                ->first();
    }

    /**
     * Una foto YA USADA que se puede volver a poner en otro artículo, por su id, o null (misión
     * agente-mejoras-uso-real, E1 punto 2, 29/10/2026).
     *
     * 🔴 EL CASO REAL (Ferre Total, CONV 15). Pablo mandó una foto para los clavos punta París, el agente
     * se la puso a uno y la foto quedó sellada (`gestionada_at`); a «la misma para los otros 8» le
     * contestó que la foto «ya quedó usada» y que la mandara de nuevo, ocho veces. Sellar la foto sigue
     * siendo correcto —es lo que impide que una factura termine en dos compras—, pero una foto de
     * PRODUCTO puesta en un artículo puede ir a otros.
     *
     * Las condiciones, todas juntas (es_reutilizable_para_articulo()):
     *   - del dueño de la cuenta, de un mensaje `rol = user` de ESTA conversación y de las últimas HORAS
     *     horas (las de internet cuelgan del asistente y se usan solo sin usar, por por_id());
     *   - que ya se haya puesto en un ARTÍCULO de esta conversación: una tarjeta confirmada de foto de
     *     artículo (`datos.imagen_id`) o de alta de artículo con su foto (`datos.extras.imagen_id`);
     *   - y que no haya entrado en ninguna compra con factura CONFIRMADA: la foto de una factura no se
     *     publica en la tienda (una tarjeta de compra cancelada, reemplazada o sin confirmar no cuenta).
     *     Una sellada a mano o por otra carga, sin haber ido a un artículo, tampoco sirve.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  mixed  $imagen_id
     * @return \App\Models\AiMessageImagen|null
     */
    public static function reutilizable_para_articulo(ContextoDeCargaIa $contexto, $imagen_id)
    {
        $imagen_id = is_numeric($imagen_id) ? (int) $imagen_id : 0;

        if ($imagen_id <= 0) {

            return null;
        }

        $imagen = AiMessageImagen::where('id', $imagen_id)
                                    ->where('user_id', $contexto->owner_id)
                                    ->whereNotNull('gestionada_at')
                                    ->first();

        if (is_null($imagen)) {

            return null;
        }

        return self::es_reutilizable_para_articulo($contexto, $imagen) ? $imagen : null;
    }

    /**
     * true si esta foto, ya usada, se puede volver a poner en un artículo. Ver las condiciones en
     * reutilizable_para_articulo(); acá se evalúan sobre una foto ya leída (la que ejecutar() tiene
     * bloqueada con lockForUpdate).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessageImagen  $imagen
     * @return bool
     */
    public static function es_reutilizable_para_articulo(ContextoDeCargaIa $contexto, AiMessageImagen $imagen)
    {
        if ((int) $imagen->user_id !== (int) $contexto->owner_id || is_null($contexto->conversation)) {

            return false;
        }

        if (!is_null($imagen->created_at) && Carbon::parse($imagen->created_at)->lt(self::desde())) {

            return false;
        }

        $mensaje = AiMessage::where('id', (int) $imagen->ai_message_id)->first(['id', 'rol', 'ai_conversation_id']);

        /*
         * De ESTA conversación o de una hermana: la misma persona, el mismo canal y las últimas HORAS
         * horas (revisión independiente, arreglo 11). Por WhatsApp la charla se parte en hilos por tema,
         * y «la misma para los otros 8» puede llegar en el hilo siguiente al de la foto.
         */
        $hermanas = self::conversaciones_del_mismo_canal($contexto);

        if (is_null($mensaje) || (string) $mensaje->rol !== 'user' || !in_array((int) $mensaje->ai_conversation_id, $hermanas, true)) {

            return false;
        }

        $acciones = AiMessageAction::whereIn('ai_conversation_id', $hermanas)
                                    ->whereIn('tipo', [AiMessageAction::TIPO_FOTO_ARTICULO, AiMessageAction::TIPO_ALTA, AiMessageAction::TIPO_COMPRA_CON_FACTURA])
                                    ->get(['id', 'tipo', 'estado', 'datos']);

        $en_un_articulo = false;

        foreach ($acciones as $accion) {

            $datos = is_array($accion->datos) ? $accion->datos : [];

            /*
             * 🔴 Si una compra con factura CONFIRMADA la tuvo entre sus fotos (miradas o páginas), nunca:
             * es una factura, y está en un escaneo. Solo la confirmada (revisión independiente, arreglo
             * 9, 30/10/2026): una tarjeta de compra cancelada, reemplazada, descartada o todavía sin
             * confirmar no se llevó la foto a ningún lado, y bloquearla dejaba sin foto al artículo por
             * una compra que no existe.
             */
            if ($accion->tipo === AiMessageAction::TIPO_COMPRA_CON_FACTURA) {

                if ($accion->estado !== AiMessageAction::ESTADO_CONFIRMADA) {

                    continue;
                }

                $de_la_compra = array_merge(
                    isset($datos['imagen_ids']) && is_array($datos['imagen_ids']) ? $datos['imagen_ids'] : [],
                    isset($datos['imagen_ids_miradas']) && is_array($datos['imagen_ids_miradas']) ? $datos['imagen_ids_miradas'] : []
                );

                if (in_array((int) $imagen->id, array_map('intval', $de_la_compra), true)) {

                    return false;
                }

                continue;
            }

            if ($accion->estado !== AiMessageAction::ESTADO_CONFIRMADA) {

                continue;
            }

            $usada = $accion->tipo === AiMessageAction::TIPO_FOTO_ARTICULO
                ? (isset($datos['imagen_id']) ? (int) $datos['imagen_id'] : 0)
                : (isset($datos['extras']['imagen_id']) ? (int) $datos['extras']['imagen_id'] : 0);

            if ($usada === (int) $imagen->id) {

                $en_un_articulo = true;
            }
        }

        return $en_un_articulo;
    }

    /**
     * La foto más nueva del dueño en esta conversación que ya se puso en un artículo y se puede volver a
     * usar (reutilizable_para_articulo()), o null. NO se usa sola: es la pista que proponer_foto_articulo
     * le da al MODELO cuando no hay ninguna foto nueva, para que vuelva a llamar con ese imagen_id si la
     * persona pidió «la misma».
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant que está proponiendo.
     * @return \App\Models\AiMessageImagen|null
     */
    public static function la_ultima_reutilizable_para_articulo(ContextoDeCargaIa $contexto, AiMessage $mensaje)
    {
        /* En esta conversación y en sus hermanas del mismo canal (arreglo 11: ver conversaciones_del_mismo_canal()). */
        $hermanas = self::conversaciones_del_mismo_canal($contexto);
        $hasta = (int) $mensaje->id;

        $usadas = AiMessageImagen::where('user_id', $contexto->owner_id)
                                    ->whereNotNull('gestionada_at')
                                    ->where('created_at', '>=', self::desde())
                                    ->whereHas('message', function ($q) use ($hermanas, $hasta) {
                                        $q->whereIn('ai_conversation_id', $hermanas)
                                          ->where('rol', 'user')
                                          ->where('id', '<=', $hasta);
                                    })
                                    ->orderBy('ai_message_id', 'DESC')
                                    ->orderBy('orden', 'DESC')
                                    ->limit(10)
                                    ->get();

        foreach ($usadas as $usada) {

            if (self::es_reutilizable_para_articulo($contexto, $usada)) {

                return $usada;
            }
        }

        return null;
    }

    /**
     * Los ids de las conversaciones HERMANAS de la actual (revisión independiente, arreglo 11,
     * 30/10/2026): las del mismo dueño, con la MISMA persona (`auth_user_id`) y el mismo canal
     * (`origen`), con algún mensaje en las últimas HORAS horas. La actual va siempre.
     *
     * 🔴 POR QUÉ. Por WhatsApp la charla se parte en hilos por tema (HiloPorTemaIaHelper): en Ferre Total
     * la CONV 19 y la CONV 20 eran dos hilos del mismo mediodía, y la compra que el agente cargó en uno
     * se quiso corregir en el otro. Lo que se busca «de recién» —la foto ya usada, la compra que creó el
     * agente, el escaneo que falló— se busca en estas, no solo en la actual. Nunca en las de otra
     * persona (un empleado tiene las suyas) ni de otro canal.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @return array<int, int>
     */
    public static function conversaciones_del_mismo_canal(ContextoDeCargaIa $contexto)
    {
        if (is_null($contexto->conversation)) {

            return [];
        }

        $actual = $contexto->conversation;

        $desde = self::desde();

        $consulta = AiConversation::where('user_id', (int) $contexto->owner_id)
                                    ->where('auth_user_id', (int) $actual->auth_user_id)
                                    ->sinHiloPrivadoDePrueba((int) $actual->id)
                                    ->whereExists(function ($q) use ($desde) {
                                        $q->selectRaw('1')
                                          ->from('ai_messages')
                                          ->whereColumn('ai_messages.ai_conversation_id', 'ai_conversations.id')
                                          ->where('ai_messages.created_at', '>=', $desde);
                                        AiMessage::excluir_cortados($q);
                                    });

        /*
         * El origen se lee de la base y no del modelo en memoria: una conversación recién creada con
         * create() no trae el default de la columna ('usuario') hasta que se la relee.
         */
        $origen = AiConversation::where('id', (int) $actual->id)->value('origen');

        if (is_null($origen)) {

            $consulta->whereNull('origen');

        } else {

            $consulta->where('origen', (string) $origen);
        }

        if ($origen === AiConversation::ORIGEN_WHATSAPP && $actual->sistema_exclusivo_at === null) {
            $consulta->whereNull('sistema_exclusivo_at');
        }

        $ids = array_map('intval', $consulta->orderBy('id', 'DESC')->limit(50)->pluck('id')->all());

        if (!in_array((int) $actual->id, $ids, true)) {

            $ids[] = (int) $actual->id;
        }

        return $ids;
    }

    /**
     * true si la foto la mandó el dueño (un mensaje `user`); false si la dejó el asistente (la
     * encontrada en internet por la búsqueda por código de barras). Es lo que la tarjeta dice para
     * que el dueño sepa qué foto va a quedar publicada.
     *
     * @param  \App\Models\AiMessageImagen  $imagen
     * @return bool
     */
    public static function la_mando_el_dueno(AiMessageImagen $imagen)
    {
        $rol = AiMessage::where('id', (int) $imagen->ai_message_id)->value('rol');

        return (string) $rol === 'user';
    }

    /**
     * "hoy a las 10:32" / "el 23/09 a las 18:05": cuándo llegó una foto, para la tarjeta. Con la
     * ventana de 24 horas la foto puede ser de hace un rato largo, y la persona tiene que poder
     * decir "esa no es" antes de confirmar.
     *
     * @param  \App\Models\AiMessageImagen  $imagen
     * @return string
     */
    public static function cuando_llego(AiMessageImagen $imagen)
    {
        $creada = $imagen->created_at;

        if (is_null($creada)) {

            return '';
        }

        $creada = Carbon::parse($creada);

        $dia = $creada->isToday() ? 'hoy' : 'el ' . $creada->format('d/m');

        return $dia . ' a las ' . $creada->format('H:i');
    }

    /**
     * Las fotos sin usar que el DUEÑO mandó en esta conversación en las últimas HORAS, hasta el
     * mensaje que está proponiendo. Ver los dos 🔴 del docblock de la clase.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected static function sin_gestionar(ContextoDeCargaIa $contexto, AiMessage $mensaje)
    {
        $conversation_id = (int) $contexto->conversation->id;
        $hasta = (int) $mensaje->id;

        return AiMessageImagen::where('user_id', $contexto->owner_id)
                                ->sinGestionar()
                                ->where('created_at', '>=', self::desde())
                                ->whereHas('message', function ($q) use ($conversation_id, $hasta) {
                                    $q->where('ai_conversation_id', $conversation_id)
                                      ->where('rol', 'user')
                                      ->where('id', '<=', $hasta);
                                });
    }

    /**
     * @return \Carbon\Carbon
     */
    protected static function desde()
    {
        return Carbon::now()->subHours(self::HORAS);
    }
}
