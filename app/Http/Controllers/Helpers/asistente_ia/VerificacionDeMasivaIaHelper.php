<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\MasiveUpdateHelper;
use App\Models\AiConversation;
use App\Models\AiMessageAction;
use App\Models\MasiveUpdate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Herramienta de lectura `consultar_actualizacion_masiva` (misión asistente-diario-20261209, J3).
 *
 * 🔴 EL CASO REAL (Pesca, conversación 98): el dueño subió precios con una actualización masiva y pidió «revisalos vos». El
 * asistente no tenía cómo: ninguna herramienta decía si la masiva terminó ni comparaba el antes y el después de TODOS los
 * artículos (`consultar_historial_de_articulo` es por artículo), y terminó mandándole un Excel para que lo comparara él.
 *
 * Qué devuelve: el `estado` de la masiva (pendiente | procesando | terminada | falló | revertida), cuántos `articulos` alcanzó
 * y, SOLO si terminó, por cada campo tocado (costo, precio final, margen…):
 *  - `variaciones`: grupos por porcentaje de cambio redondeado a 0,01 (`[{porcentaje: 10, articulos: 43}]`);
 *  - `sin_cambio`: cuántos y cuáles quedaron igual (antes == después), con nombre y valor;
 *  - `distintos`: hasta MAX_DISTINTOS artículos cuyo cambio no es el de la mayoría, con nombre, antes, después y %.
 *
 * Reglas: sólo masivas del dueño (tenencia, con el id de otro dueño es «no encontré esa actualización»); sólo lectura; los
 * campos de costo y margen sólo los ve quien tiene `article.cost` (y un artículo cuyo único cambio es de costo no aparece).
 *
 * PHP 7.4: sin match, nullsafe ni funciones de PHP 8.
 */
class VerificacionDeMasivaIaHelper
{
    /** Cuántas horas hacia atrás se busca «la última masiva» cuando no se pasa un id. */
    const HORAS_DE_LA_ULTIMA = 24;

    /** Cuántos artículos «distintos» (y cuántos «sin cambio») se devuelven por campo como máximo. */
    const MAX_DISTINTOS = 20;

    /** Los estados de la tabla y cómo se los cuenta a la persona. */
    const ESTADOS = [
        'pending'    => 'pendiente',
        'processing' => 'procesando',
        'completed'  => 'terminada',
        'failed'     => 'falló',
        'reverted'   => 'revertida',
    ];

    /**
     * La herramienta: el estado de una actualización masiva y, si terminó, cómo quedó cada campo.
     *
     * @param  int  $owner_id  Dueño (nunca Auth).
     * @param  AiConversation|null  $conversation  Para saber quién pregunta (permiso de costo) y cuál fue la masiva de esta charla.
     * @param  array  $input  masiva_id (opcional).
     * @return array<string, mixed>
     */
    public static function verificar($owner_id, $conversation, array $input): array
    {
        $owner_id = (int) $owner_id;

        $persona = ValorizacionDeStockIaHelper::persona($conversation);

        $ve_costo = PermisosIaHelper::puede($persona, HistorialDeArticuloIaHelper::PERMISO_COSTO);

        $masiva = self::buscar_la_masiva($owner_id, $conversation, $input);

        if (is_null($masiva)) {

            return RespuestaDeCargaIa::error(
                isset($input['masiva_id']) && (int) $input['masiva_id'] > 0
                    ? 'No encontré esa actualización masiva en este negocio. Decíselo tal cual.'
                    : 'No encontré ninguna actualización masiva de las últimas ' . self::HORAS_DE_LA_ULTIMA . ' horas. Decíselo tal cual.'
            );
        }

        $estado = isset(self::ESTADOS[$masiva->status]) ? self::ESTADOS[$masiva->status] : (string) $masiva->status;

        $articulos = (int) DB::table('masive_update_article')->where('masive_update_id', $masiva->id)->count();

        $respuesta = [
            'ok'         => true,
            'masiva_id'  => (int) $masiva->id,
            'estado'     => $estado,
            'creada'     => (string) $masiva->created_at,
            'articulos'  => $articulos,
        ];

        // Sólo una masiva terminada tiene un «después» que comparar con el «antes».
        if ($masiva->status !== 'completed') {

            $respuesta['nota'] = $masiva->status === 'reverted'
                ? 'La actualización se revirtió: los artículos volvieron a los valores de antes. No hay nada que comparar.'
                : 'La actualización todavía no terminó (o no se aplicó): no hay variaciones para contar. Decíselo a la persona y no afirmes cómo quedaron los artículos.';

            return $respuesta;
        }

        // Lo que la corrida salteó (mismos textos que el modal «Resultado»); sin avisos no va la clave.
        $no_aplicado = MasiveUpdateHelper::parrafos_de_avisos($masiva);

        if (count($no_aplicado)) {

            $respuesta['no_aplicado'] = $no_aplicado;
        }

        $campos = self::comparar_campos($masiva, $ve_costo);

        $respuesta['variaciones'] = $campos['variaciones'];
        $respuesta['sin_cambio'] = $campos['sin_cambio'];
        $respuesta['distintos'] = $campos['distintos'];
        $respuesta['nota'] = 'variaciones agrupa los artículos por el % que cambió cada campo (la mayoría debería coincidir con lo pedido); sin_cambio son los que quedaron igual y distintos los que cambiaron distinto del resto. Contestá con estos números («43 de 43 subieron 10 %») o nombrá los que no; nunca mandes un Excel para que la persona compare.';

        if (!$ve_costo) {

            $respuesta['sin_costos'] = 'Quien pregunta no tiene permiso para ver costos: los campos de costo y margen no se muestran.';
        }

        return $respuesta;
    }

    /**
     * La masiva del dueño que se pidió: la del `masiva_id`; si no hay, la que confirmó el asistente en esta conversación y, si no,
     * la última del dueño de las últimas HORAS_DE_LA_ULTIMA horas.
     *
     * @param  int  $owner_id
     * @param  AiConversation|null  $conversation
     * @param  array  $input
     * @return MasiveUpdate|null
     */
    protected static function buscar_la_masiva($owner_id, $conversation, array $input)
    {
        $consulta = MasiveUpdate::where('user_id', $owner_id)->where('model_name', 'article');

        if (isset($input['masiva_id']) && (int) $input['masiva_id'] > 0) {

            return $consulta->where('id', (int) $input['masiva_id'])->first();
        }

        // La que se confirmó en esta misma charla: la tarjeta guarda su id en el resultado.
        if ($conversation instanceof AiConversation) {

            $tarjetas = AiMessageAction::where('ai_conversation_id', $conversation->id)
                ->where('estado', AiMessageAction::ESTADO_CONFIRMADA)
                ->orderByDesc('id')
                ->limit(20)
                ->get();

            foreach ($tarjetas as $tarjeta) {

                if (isset($tarjeta->resultado->masive_update_id)) {

                    $de_la_charla = (clone $consulta)->where('id', (int) $tarjeta->resultado->masive_update_id)->first();

                    if (!is_null($de_la_charla)) {

                        return $de_la_charla;
                    }
                }
            }
        }

        return $consulta
            ->where('created_at', '>=', Carbon::now()->subHours(self::HORAS_DE_LA_ULTIMA))
            ->orderByDesc('id')
            ->first();
    }

    /**
     * El antes→después de cada artículo de la masiva, agrupado por campo.
     *
     * @param  MasiveUpdate  $masiva
     * @param  bool  $ve_costo
     * @return array{variaciones: array, sin_cambio: array, distintos: array}
     */
    protected static function comparar_campos(MasiveUpdate $masiva, $ve_costo)
    {
        // Por campo (etiqueta): los grupos por % y las listas de sin cambio y de distintos.
        $por_campo = [];

        $filas = DB::table('masive_update_article as mua')
            ->join('articles', 'articles.id', '=', 'mua.article_id')
            ->where('mua.masive_update_id', $masiva->id)
            ->orderBy('mua.id')
            ->get(['mua.article_id', 'mua.changes_json', 'articles.name as nombre']);

        foreach ($filas as $fila) {

            $json = json_decode((string) $fila->changes_json, true);

            if (!is_array($json)) {

                continue;
            }

            foreach ($json as $propiedad => $cambio) {

                if (!is_array($cambio) || !array_key_exists('old', $cambio) || !array_key_exists('new', $cambio)) {

                    continue;
                }

                $definicion = isset(HistorialDeArticuloIaHelper::CAMPOS[$propiedad]) ? HistorialDeArticuloIaHelper::CAMPOS[$propiedad] : [$propiedad, 'numero', false];

                // Los campos de costo y margen son sólo de quien tiene el permiso.
                if ($definicion[2] && !$ve_costo) {

                    continue;
                }

                $etiqueta = $definicion[0];

                $antes = $cambio['old'];
                $despues = $cambio['new'];

                $item = [
                    'articulo' => (string) $fila->nombre,
                    'antes'    => $antes,
                    'despues'  => $despues,
                ];

                if (!isset($por_campo[$etiqueta])) {

                    $por_campo[$etiqueta] = ['grupos' => [], 'sin_cambio' => [], 'con_cambio' => []];
                }

                if (self::son_iguales($antes, $despues)) {

                    $por_campo[$etiqueta]['sin_cambio'][] = $item;

                    continue;
                }

                $porcentaje = self::porcentaje_de_cambio($antes, $despues);

                $item['porcentaje'] = $porcentaje;

                $por_campo[$etiqueta]['con_cambio'][] = $item;

                $clave = is_null($porcentaje) ? 'sin_porcentaje' : (string) $porcentaje;

                $por_campo[$etiqueta]['grupos'][$clave] = isset($por_campo[$etiqueta]['grupos'][$clave]) ? $por_campo[$etiqueta]['grupos'][$clave] + 1 : 1;
            }
        }

        $variaciones = [];
        $sin_cambio = [];
        $distintos = [];

        foreach ($por_campo as $etiqueta => $datos) {

            arsort($datos['grupos']);

            $grupos = [];

            foreach ($datos['grupos'] as $clave => $cantidad) {

                $grupos[] = ['porcentaje' => $clave === 'sin_porcentaje' ? null : (float) $clave, 'articulos' => $cantidad];
            }

            $variaciones[$etiqueta] = $grupos;

            if (count($datos['sin_cambio'])) {

                $sin_cambio[$etiqueta] = [
                    'cantidad' => count($datos['sin_cambio']),
                    'detalle'  => array_slice($datos['sin_cambio'], 0, self::MAX_DISTINTOS),
                ];
            }

            // Los «distintos» son los que no tienen el % de la mayoría (el primer grupo): sólo si hay más de un grupo.
            if (count($grupos) > 1) {

                $de_la_mayoria = $grupos[0]['porcentaje'];

                $fuera = array_values(array_filter($datos['con_cambio'], function ($item) use ($de_la_mayoria) {
                    return $item['porcentaje'] !== $de_la_mayoria;
                }));

                $distintos[$etiqueta] = [
                    'cantidad' => count($fuera),
                    'detalle'  => array_slice($fuera, 0, self::MAX_DISTINTOS),
                ];
            }
        }

        return ['variaciones' => $variaciones, 'sin_cambio' => $sin_cambio, 'distintos' => $distintos];
    }

    /**
     * ¿El valor de antes y el de después son el mismo? Compara como número si los dos lo son (50 y 50.00 son iguales).
     *
     * @param  mixed  $antes
     * @param  mixed  $despues
     * @return bool
     */
    protected static function son_iguales($antes, $despues)
    {
        if (is_numeric($antes) && is_numeric($despues)) {

            return abs((float) $antes - (float) $despues) < 0.005;
        }

        return (string) $antes === (string) $despues;
    }

    /**
     * El % que cambió un valor, redondeado a 0,01; null si no se puede calcular (no numérico o de antes en cero).
     *
     * @param  mixed  $antes
     * @param  mixed  $despues
     * @return float|null
     */
    protected static function porcentaje_de_cambio($antes, $despues)
    {
        if (!is_numeric($antes) || !is_numeric($despues) || (float) $antes == 0.0) {

            return null;
        }

        return round(((float) $despues - (float) $antes) / abs((float) $antes) * 100, 2);
    }
}
