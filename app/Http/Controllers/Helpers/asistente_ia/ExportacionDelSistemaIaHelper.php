<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\ExportHistoryHelper;
use App\Jobs\ProcessArticleExportJob;
use App\Models\AiConversation;
use App\Models\BackgroundProcess;
use App\Models\ExportHistory;

/**
 * Exportar «el Excel del sistema» de artículos y consultar cómo va (misión mcp-listas-excel, 10/12/2026).
 *
 * El pedido de Servian: su cuenta de Claude le pide al sistema «el Excel de tal proveedor» —EL MISMO que sale del
 * botón Exportar del Listado, con las mismas columnas, que se puede modificar y volver a importar—, el sistema lo
 * prepara en segundo plano y, cuando termina, Claude lo baja.
 *
 *  - pedir(): `exportar_articulos_excel` con `formato: "sistema"`. NO arma nada acá: crea la `ExportHistory` y
 *    despacha EL MISMO `ProcessArticleExportJob` con los MISMOS argumentos que `ArticleController::export` cuando la
 *    pantalla exporta con filtros (sin ids, con el filter_form). Otro camino sería otra memoria y otras columnas.
 *  - estado(): `estado_exportacion`. Lee la fila de la exportación (una consulta por clave primaria) y, mientras
 *    corre, el proceso de fondo para el avance. No despacha nada y no toca el catálogo.
 *
 * 🔴 LO QUE CUIDA, en un catálogo de 800.000 artículos: una exportación a la vez por negocio (candado + consulta),
 * un tope de artículos por pedido, el cupo por hora de la clave, que el Excel con costos no lo pida quien no ve
 * costos, y que `estado_exportacion` nunca le muestre a un negocio las exportaciones de otro.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class ExportacionDelSistemaIaHelper
{
    /** Cada cuánto conviene volver a preguntar mientras no terminó. */
    const VOLVER_A_CONSULTAR_EN = 60;

    /** Las opciones del Excel de informe que el Excel del sistema (columnas fijas) no admite. */
    const OPCIONES_DE_RESUMEN = ['solo', 'deposito', 'columnas', 'titulo', 'nombre_archivo'];

    /** Segundos que dura como mucho el candado de "una exportación a la vez" mientras se crea la historia. */
    const SEGUNDOS_DEL_CANDADO = 30;

    /**
     * Pide la exportación de artículos en el formato del sistema.
     *
     * Los rechazos van en este orden y ninguno crea nada: opciones de informe, permiso de costos, filtros que no son
     * columnas del Listado, cupo por hora, exportación ya en curso, artículos (ninguno / demasiados).
     *
     * @param  int  $owner_id
     * @param  \App\Models\AiConversation|null  $conversation
     * @param  array  $input  filtros (y las opciones de informe, que acá se rechazan).
     * @return array  La respuesta de la tool: {ok, export_id, estado, articulos, siguiente_paso, aviso} o la negativa.
     */
    public static function pedir($owner_id, $conversation, array $input)
    {
        $owner_id = (int) $owner_id;

        // 1. El Excel del sistema tiene sus columnas fijas: las opciones del Excel de informe no corren.
        $sobran = [];

        foreach (self::OPCIONES_DE_RESUMEN as $opcion) {

            if (!isset($input[$opcion])) {

                continue;
            }

            // Una opción vacía ([] o "") es como no mandarla.
            $valor = $input[$opcion];

            $vacia = is_array($valor) ? count($valor) === 0 : trim((string) $valor) === '';

            if (!$vacia) {

                $sobran[] = $opcion;
            }
        }

        if (count($sobran)) {

            return RespuestaDeCargaIa::error(
                'El formato sistema no admite ' . implode(', ', $sobran) . ': ese Excel tiene siempre las columnas del botón Exportar del Listado. '
                . 'Para "solo con stock" usá el filtro stock mayor a 0; si querés columnas a medida o un resumen, no mandes formato (sale el Excel de informe).'
            );
        }

        // 2. El Excel del sistema trae costos: sólo quien los puede ver.
        if (!ValorizacionDeStockIaHelper::puede_ver_costo($conversation)) {

            return RespuestaDeCargaIa::error(
                'El Excel del sistema trae los costos de los artículos y quien lo pide no tiene permiso para ver costos. '
                . 'Sin formato sale el Excel de informe, sin costos.'
            );
        }

        // 3. Los filtros, en el mismo filter_form que arma la pantalla.
        $filtros = isset($input['filtros']) ? $input['filtros'] : [];

        if (!is_array($filtros)) {

            return RespuestaDeCargaIa::error('filtros tiene que ser una lista de {campo, operador, valor}.');
        }

        $traducido = FiltroDeArticulosIaHelper::traducir(array_values($filtros), $owner_id, false);

        if (RespuestaDeCargaIa::es_negativa($traducido)) {

            return $traducido;
        }

        if (!empty($traducido['imagen']) || (isset($traducido['por_lista']) && count($traducido['por_lista']))) {

            return RespuestaDeCargaIa::error(
                'Con formato sistema no se puede filtrar por imagen ni por margen o precio fijo de una lista: no son filtros de columna del Listado. '
                . 'Sacá ese filtro (o no mandes formato para el Excel de informe).'
            );
        }

        $filter_form = $traducido['filter_form'];

        $persona_id = self::persona_id($conversation, $owner_id);

        // 4. El cupo por hora de la clave.
        $sin_cupo = CupoDeExcelIaHelper::consumir($persona_id, 'pesada');

        if (!is_null($sin_cupo)) {

            return $sin_cupo;
        }

        // 5. Una exportación a la vez por negocio: consulta + candado (para que dos pedidos simultáneos no pasen los dos).
        $candado = CupoDeExcelIaHelper::tomar_candado($owner_id, 'exportacion', self::SEGUNDOS_DEL_CANDADO);

        if (is_null($candado)) {

            return CupoDeExcelIaHelper::rechazo_por_candado('una exportación');
        }

        try {

            $en_curso = ExportHistory::where('user_id', $owner_id)
                ->where('model_name', 'article')
                ->whereIn('status', ['pending', 'processing'])
                ->orderBy('id', 'DESC')
                ->first();

            if (!is_null($en_curso)) {

                $rechazo = RespuestaDeCargaIa::error(
                    'Ya hay una exportación de artículos en curso (#' . $en_curso->id . '). Esperá a que termine: consultala con estado_exportacion.'
                );

                $rechazo['export_id'] = (int) $en_curso->id;

                return $rechazo;
            }

            // 6. Cuántos son: ninguno no arma nada y demasiados se piden acotar (nunca se corta callado).
            $cantidad = FiltroDeArticulosIaHelper::contar($owner_id, $filter_form);

            if ($cantidad === 0) {

                return RespuestaDeCargaIa::error('No hay artículos que coincidan con el filtro para exportar.');
            }

            $maximo = (int) config('proteccion_asistente.mcp_excel.max_articulos_exportacion', 100000);

            if ($cantidad > $maximo) {

                return RespuestaDeCargaIa::error(
                    'Son ' . $cantidad . ' artículos y por este canal se exportan hasta ' . $maximo . ' por pedido. '
                    . 'Acotá el filtro (por proveedor, categoría o marca) y volvé a pedirlo.'
                );
            }

            // 7. EL MISMO job y los mismos argumentos que ArticleController::export con filtros.
            $historial = ExportHistoryHelper::create_pending($owner_id, $persona_id, 'article');

            ProcessArticleExportJob::dispatch($owner_id, $persona_id, [], $historial->id, $filter_form);

        } finally {

            CupoDeExcelIaHelper::soltar_candado($candado);
        }

        // estado_exportacion existe sólo en el canal MCP: en el chat y en WhatsApp la entrega es la notificación con el botón Descargar.
        $es_mcp = !is_null($conversation) && $conversation->origen === AiConversation::ORIGEN_MCP;

        return [
            'ok'             => true,
            'export_id'      => (int) $historial->id,
            'estado'         => 'pendiente',
            'articulos'      => $cantidad,
            'siguiente_paso' => $es_mcp
                ? 'La exportación se prepara en segundo plano. Consultá estado_exportacion con este export_id cada 1 minuto o más hasta que diga "lista": ahí trae el link para bajar el Excel.'
                : 'La exportación se prepara en segundo plano. Cuando termina, a la persona le llega la notificación "El excel de artículos ya está listo" con el botón Descargar: avisale que la espere ahí.',
            'aviso'          => 'Cuando termina, el sistema también le deja a la persona la notificación "El excel de artículos ya está listo".',
        ];
    }

    /**
     * El estado de una exportación de artículos del negocio.
     *
     * Una exportación ajena o inexistente da el MISMO error: no se revela que existe en otro negocio. Cuesta a lo sumo dos
     * consultas por clave primaria o índice (la historia y, si corre, su proceso de fondo), más el cupo por hora.
     *
     * @param  int  $owner_id
     * @param  int  $persona_id  La persona de la clave (para el cupo).
     * @param  array  $input  {export_id}
     * @return array  {ok, export_id, estado, ...} o la negativa.
     */
    public static function estado($owner_id, $persona_id, array $input)
    {
        $sin_cupo = CupoDeExcelIaHelper::consumir($persona_id, 'estado');

        if (!is_null($sin_cupo)) {

            return $sin_cupo;
        }

        $export_id = isset($input['export_id']) && is_numeric($input['export_id']) ? (int) $input['export_id'] : 0;

        $historial = $export_id > 0
            ? ExportHistory::where('id', $export_id)->where('user_id', (int) $owner_id)->where('model_name', 'article')->first()
            : null;

        if (is_null($historial)) {

            return RespuestaDeCargaIa::error('No encontré esa exportación en este negocio.');
        }

        $respuesta = ['ok' => true, 'export_id' => (int) $historial->id];

        if ($historial->status === 'completed') {

            $respuesta['estado'] = 'lista';
            $respuesta['articulos'] = is_null($historial->exported_count) ? null : (int) $historial->exported_count;
            $respuesta['link'] = (string) $historial->excel_url;

            return $respuesta;
        }

        if ($historial->status === 'failed') {

            $respuesta['estado'] = 'fallo';
            $respuesta['motivo'] = (string) $historial->error_message;

            return $respuesta;
        }

        // pending / processing: en espera del procesador o ya corriendo (el avance lo dice el proceso de fondo).
        $respuesta['estado'] = 'pendiente';

        $proceso = \App\Http\Controllers\Helpers\BackgroundProcessHelper::por_referencia($historial);

        if (!is_null($proceso) && $proceso->status === BackgroundProcess::STATUS_EN_PROCESO) {

            $respuesta['estado'] = 'en_proceso';
            $respuesta['procesados'] = (int) $proceso->procesados;
            $respuesta['total'] = is_null($proceso->total) ? null : (int) $proceso->total;
        }

        $respuesta['volver_a_consultar_en_segundos'] = self::VOLVER_A_CONSULTAR_EN;

        return $respuesta;
    }

    /**
     * La persona en cuyo nombre se pide: la de la conversación, o el dueño si no hay.
     *
     * @param  \App\Models\AiConversation|null  $conversation
     * @param  int  $owner_id
     * @return int
     */
    protected static function persona_id($conversation, $owner_id)
    {
        if ($conversation instanceof AiConversation && !empty($conversation->auth_user_id)) {

            return (int) $conversation->auth_user_id;
        }

        return (int) $owner_id;
    }
}
