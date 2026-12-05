<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;

/**
 * Conserva entre turnos los renglones de un presupuesto en armado que ya quedaron resueltos (misión
 * asistente-diario-20261205, unidad U6, problema F5).
 *
 * 🔴 EL CASO REAL (San Blas, conv 55-56). Un presupuesto largo con una rejilla ambigua: `proponer_presupuesto` salió con
 * `faltan` (cuál de las dos rejillas) y el `tool_result` no viaja al historial, así que en el turno siguiente el modelo
 * volvió a mandar TODOS los renglones por nombre: «rejilla pvc 10x10» coincide exacto con otro artículo, repreguntó lo ya
 * contestado y cambió de rejilla. Ahora los renglones que sí se resolvieron se guardan en el mensaje del asistente
 * (`ai_messages.renglones_resueltos`) y el historial del turno siguiente se los muestra, con su `articulo_id`, para que
 * los mande por id.
 *
 * Sigue el molde de ContextoDeBusquedaDeProductoIaHelper: se guarda junto al mensaje que lo generó, nunca global.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class RenglonesResueltosIaHelper
{
    /** Cuántos renglones se conservan como máximo por mensaje. */
    const MAX_RENGLONES = 60;

    /**
     * Guarda en el mensaje del asistente los renglones ya resueltos de un presupuesto que salió con `faltan`.
     *
     * Sólo conserva artículos del dueño (un id ajeno nunca queda guardado) y reemplaza lo que el mismo mensaje tuviera:
     * vale la última llamada. Nunca lanza: si algo no cuadra (conversación ajena, mensaje sin guardar, lista vacía) no
     * guarda nada.
     *
     * @param  int  $owner_id  Dueño del negocio.
     * @param  mixed  $conversacion  AiConversation en curso.
     * @param  mixed  $mensaje  AiMessage del asistente que se está generando.
     * @param  array<int, array<string, mixed>>  $ya_resueltos  [{renglon, articulo_id, articulo, cantidad}].
     * @return void
     */
    public static function guardar($owner_id, $conversacion, $mensaje, array $ya_resueltos)
    {
        if (!($conversacion instanceof AiConversation) || !($mensaje instanceof AiMessage)
            || (int) $conversacion->user_id !== (int) $owner_id
            || (int) $mensaje->ai_conversation_id !== (int) $conversacion->id
            || $mensaje->rol !== 'assistant' || !$mensaje->exists || !count($ya_resueltos)) {
            return;
        }

        $normalizados = [];

        foreach (array_slice($ya_resueltos, 0, self::MAX_RENGLONES) as $renglon) {

            $normalizado = is_array($renglon) ? self::normalizar($renglon) : null;

            if (!is_null($normalizado)) {
                $normalizados[] = $normalizado;
            }
        }

        if (!count($normalizados)) {
            return;
        }

        // Sólo artículos del dueño: un id de otro negocio no se conserva.
        $ids = array_column($normalizados, 'articulo_id');
        $del_dueno = Article::where('user_id', (int) $owner_id)->whereIn('id', $ids)->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();

        $conservados = [];

        foreach ($normalizados as $normalizado) {
            if (in_array($normalizado['articulo_id'], $del_dueno, true)) {
                $conservados[] = $normalizado;
            }
        }

        if (!count($conservados)) {
            return;
        }

        $mensaje->renglones_resueltos = $conservados;
        $mensaje->save();
    }

    /**
     * La nota que se agrega al mensaje del asistente en el historial: los renglones ya resueltos, con su `articulo_id`.
     *
     * @param  AiMessage  $mensaje
     * @return string  '' si el mensaje no es del asistente o no tiene renglones guardados.
     */
    public static function para_historial(AiMessage $mensaje)
    {
        if ($mensaje->rol !== 'assistant') {
            return '';
        }

        $renglones = [];

        foreach ((array) $mensaje->renglones_resueltos as $renglon) {

            $normalizado = is_array($renglon) ? self::normalizar($renglon) : null;

            if (!is_null($normalizado)) {
                $renglones[] = $normalizado;
            }
        }

        if (!count($renglones)) {
            return '';
        }

        return "\n[Renglones del presupuesto en armado YA resueltos en este mensaje (datos del sistema): mandalos con su articulo_id y no los vuelvas a preguntar] "
            . json_encode($renglones, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Un renglón con sólo las claves y los tipos que se guardan, o null si no sirve.
     *
     * @param  array<string, mixed>  $renglon
     * @return array<string, mixed>|null
     */
    protected static function normalizar(array $renglon)
    {
        $articulo_id = isset($renglon['articulo_id']) && is_numeric($renglon['articulo_id']) ? (int) $renglon['articulo_id'] : 0;

        if ($articulo_id <= 0) {
            return null;
        }

        return [
            'renglon'     => isset($renglon['renglon']) && is_scalar($renglon['renglon']) ? mb_substr(trim((string) $renglon['renglon']), 0, 150) : '',
            'articulo_id' => $articulo_id,
            'articulo'    => isset($renglon['articulo']) && is_scalar($renglon['articulo']) ? mb_substr(trim((string) $renglon['articulo']), 0, 150) : '',
            'cantidad'    => isset($renglon['cantidad']) && is_numeric($renglon['cantidad']) ? round((float) $renglon['cantidad'], 2) : 1,
        ];
    }
}
