<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiConversation;
use App\Models\AiMessageAction;
use App\Models\Article;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * «El mismo costo que…» (misión asistente-diario-20261217, unidad A7, W4).
 *
 * 🔴 EL CASO REAL. Un dueño dio de alta un vino en una conversación y, en la siguiente (el hilo se partió por tema),
 * dijo «Exactamente igual que el malbec» y «Es el mismo costo». El asistente le volvió a preguntar el costo de un
 * artículo que acababa de crear él mismo: el dato estaba en la base y en la tarjeta confirmada, pero nada se lo acercaba
 * al modelo.
 *
 * Si el mensaje dice «(exactamente) igual que», «el mismo costo / precio / margen / bodega…» o «ídem», se agrega una
 * nota con los datos, RELEÍDOS DE LA BASE, de los últimos 5 artículos que el asistente dio de alta o editó con ESA
 * persona en las últimas 24 horas (en esta conversación y en las hermanas: mismo dueño, misma persona, mismo canal).
 * El costo sólo si quien pregunta tiene el permiso `article.cost`. Sin artículos recientes no hay nota. La tarjeta
 * sigue esperando su sí: esto sólo le da al modelo el dato que ya existe.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class IgualQueOtroIaHelper
{
    /** Cuántos artículos recientes se traen como máximo. */
    const MAXIMO_DE_ARTICULOS = 5;

    /** Cuántas horas hacia atrás se miran las altas y ediciones. */
    const HORAS = 24;

    /** Permiso para ver el costo de los artículos. */
    const PERMISO_DE_COSTO = 'article.cost';

    /**
     * true si el texto dice «igual que», «el mismo costo / precio / margen…» o «ídem».
     *
     * @param  string|null  $texto
     * @return bool
     */
    public static function dice_igual_que_otro($texto)
    {
        $n = strtr(mb_strtolower(trim((string) $texto)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);

        return (bool) preg_match('/\bigual (?:que|al|a la|a los|a las)\b|\bel mismo (?:costo|precio|margen|proveedor|bodega|cepa|valor|descuento|iva)\b|\bidem\b/', $n);
    }

    /**
     * La nota para el modelo con los datos de los artículos recientes de esta persona, o '' si no corresponde.
     * Nunca lanza.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  string  $texto  Lo que escribió la persona.
     * @return string
     */
    public static function nota(AiConversation $conversation, $texto)
    {
        try {

            if (!self::dice_igual_que_otro($texto)) {

                return '';
            }

            $ids = self::ids_de_articulos_recientes($conversation);

            if (!count($ids)) {

                return '';
            }

            $contexto = ContextoDeCargaIa::de_la_conversacion($conversation);

            $con_costo = PermisosIaHelper::puede($contexto->persona, self::PERMISO_DE_COSTO);

            $articulos = Article::where('user_id', (int) $conversation->user_id)
                                ->whereIn('id', $ids)
                                ->get(['id', 'name', 'cost', 'percentage_gain', 'presentacion', 'provider_id', 'bodega_id', 'cepa_id']);

            $lineas = [];

            foreach ($ids as $id) {

                $articulo = $articulos->firstWhere('id', $id);

                if (!is_null($articulo)) {

                    $lineas[] = '- ' . self::linea_de($articulo, $con_costo, (int) $conversation->user_id);
                }
            }

            if (!count($lineas)) {

                return '';
            }

            return '[El sistema: la persona se refiere a «igual que» o «el mismo…» de otro artículo. Éstos son los últimos que dieron de alta o editaron con ella '
                . '(datos releídos de la base, no de la charla):' . "\n" . implode("\n", $lineas) . "\n"
                . 'Si es uno de ésos, tomá el dato de ahí y no se lo pidas; si no, buscalo con consultar_stock_de_articulos.]';

        } catch (\Throwable $e) {

            return '';
        }
    }

    /**
     * Los ids de los últimos artículos que el asistente dio de alta o editó con esta persona (tarjetas confirmadas de las
     * últimas 24 horas), del más nuevo al más viejo y sin repetir.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @return array<int, int>
     */
    protected static function ids_de_articulos_recientes(AiConversation $conversation)
    {
        $conversaciones = [(int) $conversation->id];

        foreach (FotosDeLaConversacionIaHelper::conversaciones_del_mismo_canal(ContextoDeCargaIa::de_la_conversacion($conversation)) as $id) {

            $conversaciones[] = (int) $id;
        }

        $tarjetas = AiMessageAction::where('user_id', (int) $conversation->user_id)
                                    ->where('auth_user_id', (int) $conversation->auth_user_id)
                                    ->whereIn('ai_conversation_id', array_unique($conversaciones))
                                    ->whereIn('tipo', [AiMessageAction::TIPO_ALTA, AiMessageAction::TIPO_EDICION])
                                    ->where('estado', AiMessageAction::ESTADO_CONFIRMADA)
                                    ->where('updated_at', '>=', Carbon::now()->subHours(self::HORAS))
                                    ->orderBy('id', 'DESC')
                                    ->limit(20)
                                    ->get();

        $ids = [];

        foreach ($tarjetas as $tarjeta) {

            $datos = is_array($tarjeta->datos) ? $tarjeta->datos : [];

            if (!isset($datos['entidad']) || $datos['entidad'] !== 'article') {

                continue;
            }

            $id = 0;

            if (is_object($tarjeta->resultado) && isset($tarjeta->resultado->id)) {

                $id = (int) $tarjeta->resultado->id;

            } elseif (isset($datos['id'])) {

                $id = (int) $datos['id'];
            }

            if ($id > 0 && !in_array($id, $ids, true)) {

                $ids[] = $id;
            }

            if (count($ids) >= self::MAXIMO_DE_ARTICULOS) {

                break;
            }
        }

        return $ids;
    }

    /**
     * Una línea con los datos del artículo: nombre, costo (si corresponde), margen, presentación, proveedor, bodega y cepa.
     *
     * @param  \App\Models\Article  $articulo
     * @param  bool  $con_costo
     * @param  int  $owner_id
     * @return string
     */
    protected static function linea_de(Article $articulo, $con_costo, $owner_id)
    {
        $partes = [];

        if ($con_costo && !is_null($articulo->cost)) {

            $partes[] = 'costo ' . FormatoIaHelper::monto((float) $articulo->cost);
        }

        if (!is_null($articulo->percentage_gain)) {

            $partes[] = 'margen ' . rtrim(rtrim(number_format((float) $articulo->percentage_gain, 2, ',', ''), '0'), ',') . ' %';
        }

        if (!is_null($articulo->presentacion)) {

            $partes[] = 'presentación ' . rtrim(rtrim(number_format((float) $articulo->presentacion, 2, ',', ''), '0'), ',');
        }

        foreach (['provider_id' => ['providers', 'proveedor'], 'bodega_id' => ['bodegas', 'bodega'], 'cepa_id' => ['cepas', 'cepa']] as $columna => $destino) {

            if (!empty($articulo->{$columna})) {

                $nombre = DB::table($destino[0])->where('id', (int) $articulo->{$columna})->where('user_id', $owner_id)->value('name');

                if (!is_null($nombre)) {

                    $partes[] = $destino[1] . ' ' . $nombre;
                }
            }
        }

        return $articulo->name . (count($partes) ? ': ' . implode(', ', $partes) : '');
    }
}
