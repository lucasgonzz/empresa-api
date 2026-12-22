<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\CommonLaravel\Helpers\ImportHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\import\ArticleImportHistoryHelper;
use App\Models\Address;
use App\Models\Article;
use App\Models\ArticleImportResult;
use App\Models\ImportConflict;
use App\Models\ImportHistory;
use App\Models\PriceType;
use App\Models\Provider;
use App\Models\UnidadMedida;
use App\Notifications\GlobalNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ArticleImportHelper {

    /**
     * Buckets reconocidos del conteo por escalón de matching (ver
     * ProcessRow::$conteo_matching, grupo 232 prompt 02). Se usa para inicializar en 0 el
     * agregado de import_histories y para ignorar claves que no reconocemos (un chunk de
     * una versión anterior o futura no rompe la suma). Si ProcessRow agrega o renombra un
     * bucket, hay que reflejarlo acá también.
     */
    const MATCHING_COUNT_BUCKETS = [
        'id', 'bar_code', 'sku', 'provider_code', 'name',
        'creado_nuevo', 'sin_match_no_creado',
        'variante_de_fila_previa', 'merge_fila_repetida', 'fila_repetida_en_excel',
        'bloqueado_otro_proveedor', 'ambiguo',
        'sin_clasificar',

        /*
         * Bucket legado (grupo 265, prompt 03): antes de generalizar "última fila
         * gana" a sku/provider_code, este bucket se llamaba 'merge_bar_code_repetido'
         * y solo cubria bar_code. Se deja en la lista SOLO para que los
         * matching_counts_json ya guardados en producción (imports viejos) sigan
         * sumando bien en el histórico agregado. Código nuevo ya no escribe acá.
         */
        'merge_bar_code_repetido',
    ];

	static function enviar_notificacion($user, $import_history) {

	    $functions_to_execute = [];
	    
        $functions_to_execute = [
        	[
        		'btn_text'		=> 'Aceptar',
        		'function_name'	=> 'update_articles_after_import',
        		'btn_variant'	=> 'primary',
        	],
        ];

        /*
         * Compatibilidad con global-notification y modal dedicado article_import_result.
         *
         * ⚠️ Cada párrafo tiene que seguir empezando con el número pelado, SIN separador de
         * miles: el modal del SPA, cuando no le llegan import_stats, saca las tarjetas de acá
         * con /^(\d+)\s+(.+)$/ (ArticleImportResultModal::parse_stats_from_info_to_show()), y
         * un "1.234" ya no matchea.
         */
        $info_to_show = [
        	[
        		'title'		=> 'Resultado de la operación',
        		'parrafos'	=> [
        			Self::cantidad_y_texto($import_history->filas_procesadas, 'fila procesada', 'filas procesadas'),
        			Self::cantidad_y_texto($import_history->created_models, 'artículo creado', 'artículos creados'),
        			Self::cantidad_y_texto($import_history->articles_match, 'artículo macheado', 'artículos macheados'),
        			Self::cantidad_y_texto($import_history->updated_models, 'artículo actualizado', 'artículos actualizados'),
        		],
        	],
        ];

        $import_stats = [
            'filas_procesadas'                      => (int) $import_history->filas_procesadas,
            'articulos_creados'                     => (int) $import_history->created_models,
            'articulos_macheados'                   => (int) $import_history->articles_match,
            'articulos_actualizados'                => (int) $import_history->updated_models,
            /* Artículos creados cuyo bar_code o provider_code ya existía en BD. */
            'articulos_creados_con_codigo_repetido' => (int) $import_history->created_with_repeated_code_count,
            /* ID del historial para que el frontend pueda pedir la lista expandible. */
            'import_history_id'                     => (int) $import_history->id,
            /*
             * Problemas para revisar: todos los tipos de import_conflicts menos los
             * informativos (ImportConflict::TIPOS_QUE_NO_CUENTAN). Cuenta problemas, no
             * filas, y NO son filas que no se pudieron procesar: ver ImportConflict.
             */
            'conflicts_count'                       => (int) $import_history->conflicts_count,
        ];

        /* Opciones del paso 3 y rango de filas para el modal de resultado. */
        $import_options = Self::build_import_options_for_notification($import_history);

        /*
         * El mensaje cuenta FILAS y separa las que no se importaron de las que tienen datos
         * para revisar (misión importacion-mensaje-de-problemas, 4/10/2026). Hasta esa misión
         * decía "N filas que no se pudieron procesar" con N = conflicts_count, y era falso dos
         * veces: conflicts_count cuenta problemas y no filas, y de todos los tipos el único que
         * seguro deja la fila afuera es 'ambiguo'. De las filas con datos para revisar el
         * mensaje NO afirma que se importaron: el dato se descartó y la fila siguió, pero que
         * después se haya creado o actualizado algo depende del resto de la importación
         * ("Solo actualizar" sin match, otro proveedor, repetida por nombre o id) y eso no
         * queda registrado en import_conflicts.
         *
         * El conteo es una consulta sobre import_conflicts, una sola vez por importación. Si
         * falla, el aviso sale igual: con los dos conteos en 0, mensaje_de_resultado() cae en
         * la red de seguridad de conflicts_count. Una importación que ya terminó no se queda
         * sin aviso (ni se reintenta entera) por un problema de presentación.
         */
        $filas_con_problemas = ['no_importadas' => 0, 'para_revisar' => 0];

        try {
            $filas_con_problemas = Self::contar_filas_con_problemas($import_history->id);
        } catch (\Throwable $e) {
            Log::warning('ArticleImportHelper::enviar_notificacion: no se pudieron contar las filas con problemas, el aviso sale con conflicts_count.', [
                'import_history_id' => $import_history->id,
                'error'             => $e->getMessage(),
            ]);
        }

        $message_text = Self::mensaje_de_resultado(
            $import_history->conflicts_count,
            $filas_con_problemas['no_importadas'],
            $filas_con_problemas['para_revisar']
        );

        $user->notify(new GlobalNotification([
        	'message_text'				=> $message_text,
        	'color_variant'				=> 'success',
        	'functions_to_execute'		=> $functions_to_execute,
        	'info_to_show'				=> $info_to_show,
        	'owner_id'					=> $user->id,
        	'is_only_for_auth_user'		=> false,
        	'notification_modal'		=> 'article_import_result',
        	'import_stats'				=> $import_stats,
        	'import_options'			=> $import_options,
        	])
    	);

        Log::info('Se ejecuto ArticleImportHelper enviar_notificacion');

	}

    /**
     * Cuenta las FILAS del Excel (no los problemas) que dejaron algo en import_conflicts,
     * separadas en las dos situaciones que el mensaje del resultado distingue (misión
     * importacion-mensaje-de-problemas, 4/10/2026):
     *
     *   - no_importadas: filas con algún tipo de ImportConflict::TIPOS_QUE_SALTEAN_LA_FILA
     *     y las sin_identificador sin nombre: ProcessRow corta antes de crear o actualizar.
     *     Es lo único que seguro dejó la fila afuera.
     *   - para_revisar: filas con algún tipo que no está en TIPOS_QUE_NO_CUENTAN ni en
     *     TIPOS_QUE_SALTEAN_LA_FILA (un número inválido o un código descartado).
     *     sin_identificador con nombre válido es informativo y no cuenta.
     *     El dato con problema se descartó y la fila siguió; si después se
     *     creó, se actualizó o no depende del resto de la importación ("Solo actualizar"
     *     sin match, otro proveedor, repetida por nombre o id) y eso NO queda registrado,
     *     así que esta cuenta no dice que se hayan importado. Una fila que ya cuenta como
     *     no importada NO se cuenta acá aunque traiga otro problema. Un tipo que esta
     *     versión no conoce cae acá, igual que en conflicts_count.
     *
     * Los conflictos con `fila` null no se cuentan. Es UNA consulta agregada (un GROUP BY
     * por fila adentro de una subconsulta), así que un Excel con miles de conflictos no
     * trae miles de filas a PHP.
     *
     * @param  int  $import_history_id
     * @return array  ['no_importadas' => int, 'para_revisar' => int]
     */
    static function contar_filas_con_problemas($import_history_id) {

        $tipos_que_saltean = ImportConflict::TIPOS_QUE_SALTEAN_LA_FILA;
        $tipos_que_no_son_para_revisar = array_merge(
            ImportConflict::TIPOS_QUE_SALTEAN_LA_FILA,
            ImportConflict::TIPOS_QUE_NO_CUENTAN,
            ['sin_identificador']
        );

        // Antes se registraba sin_identificador también con nombre válido. Esos registros
        // históricos son informativos; sin nombre la fila realmente quedó afuera.
        $saltea = "MAX(CASE WHEN tipo = 'sin_identificador' AND COALESCE(nombre_excel, '') REGEXP '^[[:space:]]*$' THEN 1 ELSE 0 END)";
        if (count($tipos_que_saltean) > 0) {
            $saltea = 'MAX(CASE WHEN tipo IN (' . implode(',', array_fill(0, count($tipos_que_saltean), '?')) . ') '
                . "OR (tipo = 'sin_identificador' AND COALESCE(nombre_excel, '') REGEXP '^[[:space:]]*$') THEN 1 ELSE 0 END)";
        }

        $para_revisar = 'MAX(1)';
        if (count($tipos_que_no_son_para_revisar) > 0) {
            $para_revisar = 'MAX(CASE WHEN tipo NOT IN (' . implode(',', array_fill(0, count($tipos_que_no_son_para_revisar), '?')) . ') THEN 1 ELSE 0 END)';
        }

        /* Una fila por fila del Excel: ¿tiene algún tipo que la saltea? ¿alguno para revisar? */
        $por_fila = DB::table('import_conflicts')
            ->selectRaw(
                'fila, ' . $saltea . ' AS saltea, ' . $para_revisar . ' AS para_revisar',
                array_merge($tipos_que_saltean, $tipos_que_no_son_para_revisar)
            )
            ->where('import_history_id', $import_history_id)
            ->whereNotNull('fila')
            ->groupBy('fila');

        $totales = DB::query()
            ->fromSub($por_fila, 'por_fila')
            ->selectRaw(
                'COALESCE(SUM(saltea), 0) AS no_importadas, '
                . 'COALESCE(SUM(CASE WHEN saltea = 0 AND para_revisar = 1 THEN 1 ELSE 0 END), 0) AS para_revisar'
            )
            ->first();

        return [
            'no_importadas' => is_null($totales) ? 0 : (int) $totales->no_importadas,
            'para_revisar'  => is_null($totales) ? 0 : (int) $totales->para_revisar,
        ];
    }

    /**
     * Arma el texto del aviso de resultado de la importación. Función pura: no consulta
     * nada (los conteos los trae contar_filas_con_problemas()).
     *
     *   - Base: "Importación de Excel finalizada correctamente", sin punto final si no hay
     *     nada más que decir (como siempre).
     *   - Filas que no se importaron porque no se pudo saber a qué artículo corresponden.
     *     No dice "porque su código coincide con más de un artículo": 'ambiguo' también
     *     sale por nombre en una fila sin código, y cuando la fila coincide con UN artículo
     *     que creó esta misma importación en otro lote (ver ImportConflict).
     *   - Filas que tienen datos para revisar. A propósito NO dice que "se importaron": de
     *     esas filas solo se sabe que un dato se descartó (ver contar_filas_con_problemas()).
     *   - Red de seguridad: si las dos cuentas por fila dan 0 pero conflicts_count no (los
     *     conflictos sin fila, o el conteo falló), se dice cuántos PROBLEMAS quedaron, para
     *     no callar algo que el historial sí va a mostrar.
     *   - Si se agregó algo, cierra mandando al historial.
     *
     * Los números van con separador de miles a la argentina (1.234).
     *
     * @param  int  $conflicts_count       problemas para revisar del historial.
     * @param  int  $filas_no_importadas   ver contar_filas_con_problemas().
     * @param  int  $filas_para_revisar    ver contar_filas_con_problemas().
     * @return string
     */
    static function mensaje_de_resultado($conflicts_count, $filas_no_importadas, $filas_para_revisar) {

        $conflicts_count     = (int) $conflicts_count;
        $filas_no_importadas = (int) $filas_no_importadas;
        $filas_para_revisar  = (int) $filas_para_revisar;

        $mensaje = 'Importación de Excel finalizada correctamente';

        $agregados = [];

        if ($filas_no_importadas > 0) {
            if ($filas_no_importadas === 1) {
                $agregados[] = '1 fila no se importó porque no se pudo saber a qué artículo corresponde';
            } else {
                $agregados[] = Self::numero_es_ar($filas_no_importadas) . ' filas no se importaron porque no se pudo saber a qué artículo corresponden';
            }
        }

        if ($filas_para_revisar > 0) {
            if ($filas_para_revisar === 1) {
                $agregados[] = '1 fila tiene datos para revisar';
            } else {
                $agregados[] = Self::numero_es_ar($filas_para_revisar) . ' filas tienen datos para revisar';
            }
        }

        if (count($agregados) === 0 && $conflicts_count > 0) {
            if ($conflicts_count === 1) {
                $agregados[] = 'Quedó 1 problema para revisar';
            } else {
                $agregados[] = 'Quedaron ' . Self::numero_es_ar($conflicts_count) . ' problemas para revisar';
            }
        }

        if (count($agregados) === 0) {
            return $mensaje;
        }

        return $mensaje . '. ' . implode('. ', $agregados) . '. Revisá el detalle en Historial de importaciones.';
    }

    /**
     * Entero con separador de miles a la argentina: 1234 -> "1.234".
     *
     * @param  int  $numero
     * @return string
     */
    protected static function numero_es_ar($numero) {
        return number_format((int) $numero, 0, ',', '.');
    }

    /**
     * "1 fila procesada" / "N filas procesadas": el número pelado (SIN separador de miles,
     * ver el comentario de $info_to_show en enviar_notificacion()) y el texto en singular
     * o en plural.
     *
     * @param  int     $cantidad
     * @param  string  $singular
     * @param  string  $plural
     * @return string
     */
    protected static function cantidad_y_texto($cantidad, $singular, $plural) {
        $cantidad = (int) $cantidad;

        return $cantidad . ' ' . ($cantidad === 1 ? $singular : $plural);
    }

    /**
     * Arma el payload de configuración de importación para el modal del SPA.
     * Usa operacion_a_realizar, operaciones (JSON) y proveedor del ImportHistory.
     *
     * @param  ImportHistory  $import_history
     * @return array|null
     */
    static function build_import_options_for_notification($import_history) {
        if (!$import_history) {
            return null;
        }

        $operacion_a_realizar = $import_history->operacion_a_realizar;

        if (empty($operacion_a_realizar)) {
            $operacion_a_realizar = 'Solo actualizar';
        }

        $start_row = null;
        $finish_row = null;
        $advanced_options = [];

        if (!empty($import_history->operaciones)) {
            $operaciones = json_decode($import_history->operaciones, true);

            if (is_array($operaciones)) {
                foreach ($operaciones as $operacion) {
                    if (!is_array($operacion)) {
                        continue;
                    }

                    $name = isset($operacion['name']) ? (string) $operacion['name'] : '';
                    $value = isset($operacion['value']) ? $operacion['value'] : '';

                    if ($name === 'Fila inicio') {
                        $start_row = $value;
                        continue;
                    }

                    if ($name === 'Fila fin') {
                        $finish_row = $value;
                        continue;
                    }

                    /* "Operaciones" duplica operacion_a_realizar. */
                    if ($name === 'Operaciones') {
                        continue;
                    }

                    $advanced_options[] = [
                        'label' => Self::format_import_option_label($name),
                        'value' => Self::format_import_option_value($value),
                    ];
                }
            }
        }

        $provider_name = null;

        if (!empty($import_history->provider_id)) {
            $provider = Provider::find($import_history->provider_id);

            if ($provider) {
                $provider_name = $provider->name;
            }
        }

        return [
            'operacion_a_realizar' => $operacion_a_realizar,
            'start_row'            => $start_row,
            'finish_row'           => $finish_row,
            'provider_name'        => $provider_name,
            'advanced_options'     => $advanced_options,
        ];
    }

    /**
     * Etiqueta legible para una opción guardada en operaciones (JSON).
     *
     * @param  string  $name
     * @return string
     */
    static function format_import_option_label($name) {
        $labels = [
            'Permitir codigos de proveedor repetidos' => 'Permitir códigos de proveedor repetidos',
            'Permitir codigos de proveedor repetidos en multiples proveedores' => 'Permitir códigos repetidos en múltiples proveedores',
            'Actualizar articulos de otro proveedor' => 'Actualizar artículos de otro proveedor',
            'Actualizar por codigos de proveedor' => 'Actualizar por código de proveedor',
            'Actualizar proveedor' => 'Actualizar proveedor del artículo',
        ];

        if (isset($labels[$name])) {
            return $labels[$name];
        }

        return $name;
    }

    /**
     * Normaliza Si/No para mostrar en el modal.
     *
     * @param  mixed  $value
     * @return string
     */
    static function format_import_option_value($value) {
        if ($value === true || $value === 1 || $value === '1') {
            return 'Sí';
        }

        if ($value === false || $value === 0 || $value === '0') {
            return 'No';
        }

        if ($value === 'Si') {
            return 'Sí';
        }

        return (string) $value;
    }

	static function error_notification($user, $linea_error, $detalle_error) {

		Log::info('Enviando notificacion de error');

        $functions_to_execute = [
            [
                'btn_text'      => 'Entendido',
                // 'function_name' => 'close_notification_modal',
                'btn_variant'   => 'primary',
            ],
        ];

        $info_to_show = [];

        $info_to_show = [
        	[
        		'title'	=> 'Detalle del error',
        		'value'	=> $detalle_error,
        	],
        ];

        if (!is_null($linea_error)) {
        	$info_to_show[] = [
        		'title'	=> 'Linea error',
        		'value'	=> $linea_error,
        	];
        }

        $user->notify(new GlobalNotification([
        	'message_text'				=> 'Hubo un error durante la importación de artículos',
        	'color_variant'				=> 'danger',
        	'functions_to_execute'		=> $functions_to_execute,
        	'info_to_show'				=> $info_to_show,
        	'owner_id'					=> $user->id,
        	'is_only_for_auth_user'		=> false,
        	'notification_modal'		=> 'article_import_result',
        	'import_stats'				=> null,
        	])
    	);
    	Log::info('SE ENVIO NOTIFICACION DE ERROR');
	}

    static function set_unidades_por_bulto($article, $columns, $row) {

    	$unidades_x_bulto = ImportHelper::getColumnValue($row, 'u_x_bulto', $columns);

    	if (!is_null($unidades_x_bulto)) {
    		
    		$article->unidades_por_bulto = $unidades_x_bulto;
    		$article->save();
    	}

    }

    static function set_contenido($article, $columns, $row) {

    	$contenido = ImportHelper::getColumnValue($row, 'contenido', $columns);

    	if (!is_null($contenido)) {
    		
    		$article->contenido = $contenido;
    		$article->save();
    	}

    }

    static function set_tipo_de_envase($article, $columns, $row, $ct, $user) {

    	$tipo_de_envase = ImportHelper::getColumnValue($row, 'tipo_de_envase', $columns);

        if (!is_null($tipo_de_envase)) {

        	$data = [
                'name'      => $tipo_de_envase,
                'user_id'   => $user->id,
            ];

	        $ct->createIfNotExist('tipo_envases', 'name', $tipo_de_envase, $data, true, $user->id);

            $tipo_envase_id = $ct->getModelBy('tipo_envases', 'name', $tipo_de_envase, true, 'id', false, $user->id);

            $article->tipo_envase_id = $tipo_envase_id;
        	
        	$article->save();
        }
    }

    static function update_article_import_result($data) {

        $import_result = ArticleImportResult::find($data['import_result_id']);

        /* IDs de artículos creados con código repetido en BD (array, puede estar vacío). */
        $repeated_ids = $data['articulos_creados_con_codigo_repetido_ids'] ?? [];

        /*
         * Contadores del chunk (grupo 232, prompt 03). Los isset() no son decorativos:
         * este método se llama desde más de un lugar y no todos los llamadores mandan
         * estas claves; sin la guarda, un llamador viejo tira "Undefined index".
         */
        $filas_ambiguas_chunk = isset($data['filas_ambiguas']) ? (int) $data['filas_ambiguas'] : 0;
        $identificadores_descartados_chunk = isset($data['identificadores_descartados']) ? (int) $data['identificadores_descartados'] : 0;

        $import_result->update([
		    'created_count'  		                => count($data['articulos_creados']),
		    'updated_count'  		                => count($data['articulos_actualizados']),
		    'articles_match' 		                => $data['articles_match'],
		    'articles_repetidos'	                => $data['articles_repetidos'],
		    'filas_procesadas'		                => $data['filas_procesadas'],
		    'provider_id'			                => $data['provider_id'],
            /* Contador e IDs de artículos creados con código repetido. */
            'created_with_repeated_code_count'  => count($repeated_ids),
            'created_with_repeated_code_ids'    => count($repeated_ids) > 0 ? json_encode($repeated_ids) : null,
            /* Filas salteadas por match ambiguo e identificadores descartados por placeholder. */
            'filas_ambiguas'                     => $filas_ambiguas_chunk,
            'identificadores_descartados'        => $identificadores_descartados_chunk,
            /* Conteo por escalón de matching de este chunk, serializado como JSON en texto. */
            'matching_counts_json'               => isset($data['conteo_matching']) && count($data['conteo_matching']) > 0
                                                        ? json_encode($data['conteo_matching'])
                                                        : null,
        ]);

        /*
         * Acumula filas_ambiguas / identificadores_descartados en el ImportHistory total
         * con increment() (nunca lectura-escritura): los chunks de un mismo import se
         * procesan en paralelo y una lectura-escritura pierde conteos entre workers
         * (mismo riesgo que conflicts_count, ver
         * ActualizarBBDD::persistir_conflictos(), grupo 229 prompt 03).
         * matching_counts_json NO se acumula acá: se calcula una sola vez al cerrar la
         * importación (ArticleImportHelper::calcular_matching_counts_total(), llamado
         * desde FinalizeArticleImport) para evitar que un JSON se pise entre workers.
         */
        if (!is_null($import_result->import_history_id)) {

            if ($filas_ambiguas_chunk > 0) {
                ImportHistory::where('id', $import_result->import_history_id)
                    ->increment('filas_ambiguas', $filas_ambiguas_chunk);
            }

            if ($identificadores_descartados_chunk > 0) {
                ImportHistory::where('id', $import_result->import_history_id)
                    ->increment('identificadores_descartados', $identificadores_descartados_chunk);
            }
        }


		// 2) Adjuntar articulos_creados (IDs únicos)
        if ($data['registrar_articulos_creados']) {
			$created_ids = [];
			foreach ($data['articulos_creados'] as $article) {
			    if (!empty($article['id'])) {
			        $created_ids[] = (int)$article['id'];
			    }
			}
			$created_ids = array_values(array_unique($created_ids));

			if (!empty($created_ids)) {
			    $import_result->articulos_creados()->attach($created_ids);
			}
        }

		// 3) Adjuntar articulos_actualizados con updated_props en pivot
        if ($data['registrar_articulos_actualizados']) {
            /*
             * Antes era un attach() por artículo (un INSERT cada uno, con el JSON entero).
             * Ahora es UN INSERT multi-fila por tandas, con exactamente la misma fila: el array
             * del artículo sin 'id', serializado tal cual viene (con los __diff__ incluidos), una
             * fila por entrada. Misión importacion-excel-motor-rapido (24/9/2026).
             */
            \App\Http\Controllers\Helpers\import\article\motor\RelacionesEnLote::registrar_actualizados_en_el_chunk(
                $import_result->id,
                $data['articulos_actualizados']
            );
        }

        Log::info('Se creo ArticleImportResult con '.count($data['articulos_creados']).' creados y '.count($data['articulos_actualizados']).' actualizados con import_uuid: ');

        // Log::info('create_article_import_result:');
        // Log::info('');
        // Log::info('');
        
        // Log::info('articulos_creados:');
        // Log::info($articulos_creados);
        
        // Log::info('');
        // Log::info('');
        // Log::info('articulos_actualizados:');
        // Log::info($articulos_actualizados);
    	
    }

    /**
     * Calcula el agregado de matching_counts_json de un ImportHistory sumando los
     * matching_counts_json de todos sus chunks (article_import_results). Se llama una
     * sola vez, al cerrar la importación (FinalizeArticleImport), cuando ya no hay chunks
     * corriendo en paralelo: si se calculara por chunk (como conflicts_count) el JSON de
     * un worker se pisaría con el de otro, porque no es un valor que se pueda acumular
     * con increment() (grupo 232, prompt 03).
     *
     * Solo setea el atributo en memoria del modelo recibido: quien llama es responsable
     * de hacer save().
     *
     * @param  ImportHistory  $import_history
     * @return void
     */
    static function calcular_matching_counts_total($import_history) {

        /*
         * Arranca en 0 para todos los buckets reconocidos, así una importación sin
         * chunks (o con chunks de una versión anterior sin este campo) no rompe la suma
         * y siempre queda un JSON con todos los buckets presentes.
         */
        $total = array_fill_keys(self::MATCHING_COUNT_BUCKETS, 0);

        $matching_counts_por_chunk = ArticleImportResult::where('import_history_id', $import_history->id)
                                        ->whereNotNull('matching_counts_json')
                                        ->pluck('matching_counts_json');

        foreach ($matching_counts_por_chunk as $matching_counts_json) {

            $conteo_chunk = json_decode($matching_counts_json, true);

            if (!is_array($conteo_chunk)) {
                continue;
            }

            foreach ($conteo_chunk as $bucket => $cantidad) {
                /* Ignora claves que no reconocemos (chunk de una versión anterior o futura). */
                if (array_key_exists($bucket, $total)) {
                    $total[$bucket] += (int) $cantidad;
                }
            }
        }

        $import_history->matching_counts_json = json_encode($total);
    }

    static function create_import_history($user, $auth_user_id, $provider_id, $columns, $archivo_excel_path, $error_message, $articulos_creados, $articulos_actualizados) {

    	Log::info('create_import_history, columns:');

    	$columns = Self::convertirPosicionesAColumnas($columns);
    	Log::info($columns);
    	
        $import_history = ImportHistory::create([
            'user_id'           => $user->id,
            'articles_match'	=> 0,
            'employee_id'       => $auth_user_id,
            'model_name'        => 'article',
            'provider_id'       => $provider_id,
            'created_models'    => $articulos_creados,
            'updated_models'    => $articulos_actualizados,
            'observations'      => Self::get_observations($columns),
            'excel_url'			=> $archivo_excel_path,
            'error_message'		=> $error_message,
        ]);

        // ArticleImportHistoryHelper::attach_articulos_creados($import_history, $articulos_creados);

        // ArticleImportHistoryHelper::attach_articulos_actualizados($import_history, $articulos_actualizados, $updated_props);

        Log::info('Se creo ImportHistory con '.$articulos_creados.' creados y '.$articulos_actualizados.' actualizados con provider_id: '.$provider_id);
    }

    static function convertirPosicionesAColumnas(array $posiciones)
	{
	    $resultado = [];

	    foreach ($posiciones as $campo => $posicion) {
	        if ($posicion < 0) {
	            $resultado[$campo] = null; // Por si alguna posición no está definida
	        } else {
	            $resultado[$campo] = Self::numeroAColumnaExcel($posicion);
	        }
	    }

	    return $resultado;
	}

	static function numeroAColumnaExcel(int $num)
	{
	    $columna = '';
	    $num++; // porque A es la posición 0

	    while ($num > 0) {
	        $resto = ($num - 1) % 26;
	        $columna = chr(65 + $resto) . $columna;
	        $num = intval(($num - 1) / 26);
	    }

	    return $columna;
	}

    static function guardar_proveedor($columns, $row, $ct, $user) {

        if (!ImportHelper::isIgnoredColumn('proveedor', $columns)) {
            LocalImportHelper::saveProvider(ImportHelper::getColumnValue($row, 'proveedor', $columns), $ct, $user);
        }
    }

    /**
     * Suma a `$data` la unidad de la fila, si la columna se usa.
     *
     * @param int|null $owner_id Dueño del comercio; sin dueño se busca solo entre las del sistema.
     */
    static function get_unidad_medida($data, $columns, $row, $owner_id = null) {
    	$column_value = ImportHelper::getColumnValue($row, 'unidad_medida', $columns);

        if (ImportHelper::usa_columna($column_value)) {
            $data['unidad_medida_id'] = Self::get_unidad_medida_id($column_value, $owner_id);
        }

        return $data;
    }

    static function get_iva_id($data, $columns, $row, $articulo_existente) {

        if (!ImportHelper::isIgnoredColumn('iva', $columns)) {
            $data['iva_id'] = LocalImportHelper::getIvaId(ImportHelper::getColumnValue($row, 'iva', $columns));

        } else if (is_null($articulo_existente)) {
            $data['iva_id'] = 2;
        }

        return $data;
    }

    static function get_observations($columns) {
    	
    	$columns = Self::convertirPosicionesAColumnas($columns);

        $observations = 'Columnas para importar: ';
        foreach ($columns as $nombre_columna => $key) {
            $observations .= $nombre_columna . ' ' . ' => '. $key . '. ';
        }
        return $observations;
    }

	static function set_articles_num($user, $ct) {
		$articles = Article::where('user_id', $user->id)
							->whereNull('num')
							->orderBy('id', 'ASC')
							->get();

		foreach ($articles as $article) {
			$article->num = $ct->num('articles', null, 'user_id', $user->id);
			$article->save();
		}
	}

	static function get_articulo_encontrado($user, $row, $columns) {

        $num 			= ImportHelper::getColumnValue($row, 'numero', $columns);
        $bar_code 		= ImportHelper::getColumnValue($row, 'codigo_de_barras', $columns);
        $provider_code 	= ImportHelper::getColumnValue($row, 'codigo_de_proveedor', $columns);
        $name 			= ImportHelper::getColumnValue($row, 'nombre', $columns);

        $article = Article::where('user_id', $user->id)
                            ->where('status', 'active');

        if (!is_null($num)) {

            $article = $article->where('num', $num);
        	// Log::info('-> Filtrando por num');

        } else if (!is_null($provider_code) && env('FILTRAR_CON_PROVIDER_CODE_EN_IMPORTACION', true)) {

        	// Log::info('-> Filtrando por provider_code');
                
            $article = $article->where('provider_code', $provider_code);

        } else if (!is_null($bar_code)) {

        	// Log::info('-> Filtrando por bar_code');
            $article = $article->where('bar_code', $bar_code);

        } else if (!is_null($name)) {

        	// Log::info('-> Filtrando por name');
            $article = $article->where('name', $name);
            
        }

        $article = $article->first();

        return $article;

	}

    static function set_existing_articles($user, $props_para_actualizar, $provider_id) {
        $_existing_articles = Article::where('user_id', $user->id)
                                            ->where('status', 'active');

		if (!is_null($provider_id) && $provider_id != 0) {
			$_existing_articles = $_existing_articles->where('provider_id', $provider_id);
			Log::info('Filtrando por provider_id de '.$provider_id);
		}

		$_existing_articles = $_existing_articles->get($props_para_actualizar);

		Log::info(count($_existing_articles).' filtrados');

        return $_existing_articles;

        // $existing_articles = [];
        // foreach ($_existing_articles as $existing_article) {
        //     $existing_articles[$existing_article->num] = $existing_article->toArray();
        // }
        // return $existing_articles;
    }
	
	static function add_columns($columns) {
		$column_position = count($columns);

		// Le sumo 3 por las 2 columnas de creado y actualizado y 1 de precio final
		$column_position += 3;


		if (UserHelper::hasExtencion('articulos_con_propiedades_de_distribuidora')) {

			$columns['tipo_de_envase'] = $column_position;
			$column_position++;

			$columns['contenido'] = $column_position;
			$column_position++;

			$columns['u_x_bulto'] = $column_position;
			$column_position++;
		}


		$addresses = Address::where('user_id', UserHelper::userId())
							->orderBy('created_at', 'ASC')
							->get();

		foreach ($addresses as $address) {
			$columns[$address->street] = $column_position;
			$column_position++;
		}

		if (UserHelper::uses_listas_de_precio()) {

			$price_types = PriceType::where('user_id', UserHelper::userId())
									->orderBy('position', 'ASC')
									->get();


			foreach ($price_types as $price_type) {
				$columns['% '.$price_type->name] = $column_position;
				$column_position += 3;
				// Sumo de a 3, porque una columna tiene el % y otra el precio calculado y despues el precio final con iva
			}
		}


		if (UserHelper::hasExtencion('articulos_precios_en_blanco')) {

			$columns['descuentos_en_blanco'] = $column_position;
			$column_position++;

			$columns['recargos_en_blanco'] = $column_position;
			$column_position++;
			
			$columns['margen_de_ganancia_en_blanco'] = $column_position;
			$column_position++;
			
			$columns['precio_final_en_blanco'] = $column_position;
			$column_position++;
		}

		return $columns;
	}
	
	static function get_unidad_medida_id($unidad_medida_excel, $owner_id = null) {
		$unidad_medida = null;

		if ($unidad_medida_excel == 'Rol') {
			$unidad_medida = 'Rollo';
		} else if ($unidad_medida_excel == 'UN') {
			$unidad_medida = 'Unidad';
		} else if ($unidad_medida_excel == 'C/U') {
			$unidad_medida = 'Unidad';
		} else if ($unidad_medida_excel == 'Mts') {
			$unidad_medida = 'Metro';
		}

		if (is_null($unidad_medida)) {
			$unidad_medida = $unidad_medida_excel;
		}
		
		$unidad_medida_store = UnidadMedida::delDuenoConGlobales($owner_id)
											->where('name', $unidad_medida)
											->orderBy('id')
											->first();

		if (!is_null($unidad_medida_store)) {
			return $unidad_medida_store->id;
		}

		return 1;

	}
}
