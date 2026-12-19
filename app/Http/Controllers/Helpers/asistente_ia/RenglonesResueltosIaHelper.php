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
 * 🔴 Misión asistente-diario-20261215 (U4, R3; San Cayetano, conv 110, msgs 287–300): además de los resueltos se guardan los renglones LEÍDOS Y TODAVÍA SIN
 * RESOLVER (texto, cantidad y estado, sin `articulo_id`), en la misma columna JSON y sin migración. La foto de la lista deja de viajar a los pocos
 * mensajes (S:201, ≤ 3 mensajes del dueño) y con ella se perdía la lectura: «desde "De TUBONOR", el cuarto mensaje, el modelo ya no tenía la foto». Así
 * la lectura sobrevive en el historial aunque la foto ya no esté; también se guarda cuando no se encontró ninguno.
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
     * @param  array<int, array<string, mixed>>  $lectura  Opcional (U4 de asistente-diario-20261215): los renglones leídos de una lista, con su
     *                                                      estado; los que no son `seguro` se guardan sin resolver.
     * @return void
     */
    public static function guardar($owner_id, $conversacion, $mensaje, array $ya_resueltos, array $lectura = [])
    {
        $sin_resolver = self::sin_resolver_de_la_lectura($lectura);

        if (!($conversacion instanceof AiConversation) || !($mensaje instanceof AiMessage)
            || (int) $conversacion->user_id !== (int) $owner_id
            || (int) $mensaje->ai_conversation_id !== (int) $conversacion->id
            || $mensaje->rol !== 'assistant' || !$mensaje->exists || (!count($ya_resueltos) && !count($sin_resolver))) {
            return;
        }

        $normalizados = [];

        foreach (array_slice($ya_resueltos, 0, self::MAX_RENGLONES) as $renglon) {

            $normalizado = is_array($renglon) ? self::normalizar($renglon) : null;

            if (!is_null($normalizado)) {
                $normalizados[] = $normalizado;
            }
        }

        if (!count($normalizados) && !count($sin_resolver)) {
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

        $conservados = array_merge($conservados, $sin_resolver);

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
        $sin_resolver = [];

        foreach ((array) $mensaje->renglones_resueltos as $renglon) {

            $normalizado = is_array($renglon) ? self::normalizar($renglon) : null;

            if (!is_null($normalizado)) {
                $renglones[] = $normalizado;
                continue;
            }

            $leido = is_array($renglon) ? self::normalizar_sin_resolver($renglon) : null;

            if (!is_null($leido)) {
                $sin_resolver[] = $leido;
            }
        }

        $nota = '';

        if (count($renglones)) {

            $nota .= "\n[Renglones del presupuesto o de la compra en armado YA resueltos en este mensaje (datos del sistema): mandalos con su articulo_id y no los vuelvas a preguntar] "
                . json_encode(array_map([self::class, 'para_la_nota'], $renglones), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        // U4 de asistente-diario-20261215: la lectura de la lista que todavía espera una respuesta de la persona.
        if (count($sin_resolver)) {

            $nota .= "\n[Renglones leídos y todavía sin resolver (datos del sistema; son lo que se leyó de la lista de la persona, aunque la foto ya no viaje): "
                . "cuando conteste, mandalos de nuevo con la aclaración] " . json_encode(array_map([self::class, 'para_la_nota'], $sin_resolver), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $nota;
    }

    /**
     * Los renglones de una lectura que NO quedaron seguros, normalizados para guardar.
     *
     * @param  array<int, array<string, mixed>>  $lectura  [{n, pedido, cantidad, estado, ...}]
     * @return array<int, array<string, mixed>>
     */
    protected static function sin_resolver_de_la_lectura(array $lectura): array
    {
        $guardados = [];

        foreach (array_slice($lectura, 0, self::MAX_RENGLONES) as $renglon) {

            if (!is_array($renglon) || (isset($renglon['estado']) && $renglon['estado'] === 'seguro')) {
                continue;
            }

            $leido = self::normalizar_sin_resolver([
                'renglon'  => isset($renglon['pedido']) ? $renglon['pedido'] : '',
                'cantidad' => isset($renglon['cantidad']) ? $renglon['cantidad'] : null,
                'estado'   => isset($renglon['estado']) ? $renglon['estado'] : 'no_encontrado',
            ]);

            if (!is_null($leido)) {
                $guardados[] = $leido;
            }
        }

        return $guardados;
    }

    /**
     * Un renglón leído y sin resolver con sólo las claves y los tipos que se guardan, o null si no sirve (sin texto, o ya resuelto).
     *
     * @param  array<string, mixed>  $renglon
     * @return array<string, mixed>|null
     */
    protected static function normalizar_sin_resolver(array $renglon)
    {
        $texto = isset($renglon['renglon']) && is_scalar($renglon['renglon']) ? mb_substr(trim((string) $renglon['renglon']), 0, 150) : '';

        if ($texto === '' || (isset($renglon['articulo_id']) && (int) $renglon['articulo_id'] > 0)) {
            return null;
        }

        return [
            'renglon'  => $texto,
            'cantidad' => self::cantidad_legible(isset($renglon['cantidad']) ? $renglon['cantidad'] : null),
            'estado'   => isset($renglon['estado']) && in_array($renglon['estado'], ['dudoso', 'no_encontrado', 'con_problema'], true) ? $renglon['estado'] : 'no_encontrado',
        ];
    }

    /**
     * La cantidad de un renglón leído: el número si es legible y mayor a 0; null si está vacía, es ilegible o es 0 (revisión 2 de U4: nunca un 1 callado).
     *
     * @param  mixed  $cantidad
     * @return float|null
     */
    protected static function cantidad_legible($cantidad)
    {
        return (is_numeric($cantidad) && (float) $cantidad > 0) ? round((float) $cantidad, 2) : null;
    }

    /**
     * El renglón para el JSON de la nota del historial: una cantidad sin leer sale como «sin cantidad».
     *
     * @param  array<string, mixed>  $renglon
     * @return array<string, mixed>
     */
    protected static function para_la_nota(array $renglon): array
    {
        if (array_key_exists('cantidad', $renglon) && is_null($renglon['cantidad'])) {

            $renglon['cantidad'] = 'sin cantidad';
        }

        return $renglon;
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
            'cantidad'    => self::cantidad_legible(isset($renglon['cantidad']) ? $renglon['cantidad'] : null),
        ];
    }
}
