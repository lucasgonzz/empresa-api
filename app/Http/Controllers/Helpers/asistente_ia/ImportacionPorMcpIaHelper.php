<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\CommonLaravel\Helpers\ImportHelper;
use App\Http\Controllers\Helpers\import\article\ActualizarBBDD;
use App\Http\Controllers\Helpers\import\article\ArticleImportColumnsNormalizer;
use App\Http\Controllers\Helpers\import\article\InitExcelImport;
use App\Http\Controllers\Helpers\import\article\ProviderImportMappingHelper;
use App\Http\Controllers\Helpers\import\excel\ExcelWorkbookReader;
use App\Models\Address;
use App\Models\ImportConflict;
use App\Models\ImportHistory;
use App\Models\PriceType;
use App\Models\User;
use App\Services\AsistenteIa\Mcp\DescargadorDeExcelMcp;
use Illuminate\Support\Str;

/**
 * Importar la lista de un proveedor desde un cliente MCP y consultar cómo salió (misión mcp-listas-excel, 10/12/2026).
 *
 * La otra mitad del pedido de Servian: la automatización de Claude baja el Excel del proveedor, lo procesa y se lo manda de vuelta
 * al sistema para importarlo. `importar()` es `importar_articulos_excel`; `estado()` es `estado_importacion`.
 *
 * 🔴 NO ES OTRO IMPORTADOR. Llama a `InitExcelImport::importar()` con los MISMOS valores por defecto que
 * `AiExcelImportController::import` (la importación de la pantalla): mismas reglas de precio, mismo cruce de artículos, mismo
 * historial, misma cola. Lo único propio es cómo se arma el pedido: el archivo viene por base64 o por URL, las columnas salen del
 * encabezado del Excel (o las manda quien llama, o salen de la configuración que el sistema recuerda del proveedor) y la
 * importación se anota con su origen («MCP: clave de <persona>»).
 *
 * Lo que cuida, en un catálogo de 800.000 artículos y con una clave que escribe: sólo con el permiso de la clave, cupo por hora, un
 * archivo que es de verdad un .xlsx y no pasa del tope, el proveedor resuelto por nombre en ESTE negocio (nunca adivinado), por
 * defecto sólo ACTUALIZA, una importación a la vez (la de InitExcelImport, más un candado para que dos pedidos simultáneos no pasen
 * los dos) y que `estado()` nunca muestre las importaciones de otro negocio.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class ImportacionPorMcpIaHelper
{
    /** Cada cuánto conviene volver a preguntar mientras no terminó. */
    const VOLVER_A_CONSULTAR_EN = 60;

    /** Firma de un .xlsx (un zip): los primeros bytes de todo archivo de Excel moderno. */
    const FIRMA_XLSX = "PK\x03\x04";

    /** Cuántas filas con observaciones devuelve estado_importacion como mucho. */
    const MAX_OBSERVACIONES = 50;

    /** Largo máximo del origen que se guarda en import_histories.origen (columna de 120). */
    const LARGO_DEL_ORIGEN = 120;

    /**
     * Segundos extra del candado de «una importación a la vez» sobre el tope de la descarga: InitExcelImport::importar() convierte el
     * Excel (hasta 20 MB) a CSV antes de despachar, y eso puede tardar minutos. El candado siempre se suelta en el finally; el TTL es
     * sólo la red de seguridad si el proceso muere.
     */
    const SEGUNDOS_DE_CONVERSION_DEL_CANDADO = 600;

    /** Las claves que identifican un artículo: sin ninguna, el Excel no se sabe a qué artículos corresponde. */
    const CLAVES_DE_IDENTIFICACION = ['numero', 'codigo_de_barras', 'sku', 'codigo_de_proveedor', 'nombre'];

    /**
     * CLASIFICACIÓN de `permitir_valores_en_blanco` (misión mcp-listas-excel, ronda 5), leída del motor: ProcessRow::$props_to_add
     * (las columnas que lee la fila), la regla de la Misión 44 (un 0 en precio o margen se descarta), get_modified_fields (blanco forzado:
     * is_numeric(old) ? 0 : null) y los consumidores de permite_valores_en_blanco (stock_minimo, min_<depósito>, descuentos, recargos).
     * Cada columna del motor cae en UN conjunto; el test guardián (Importar_clasificacion_de_blancos_Test) falla si una columna nueva del
     * motor no está acá. Lo que no figura en ningún conjunto (marca, categoría, proveedor, iva, columnas de depósito que no son el mínimo,
     * etc.) no pasa por el flag: es el conjunto (5) implícito.
     */

    /** (1) Identifican al artículo: NUNCA van a blank_flags (un blanco dejaría un código numérico en 0 y rompería la identificación). */
    const CLAVES_QUE_IDENTIFICAN = ['numero', 'codigo_de_barras', 'sku', 'codigo_de_proveedor'];

    /** (2) Se vacían de verdad con el flag (min_<depósito> se suma por negocio). */
    const CLAVES_QUE_SE_VACIAN = ['stock_minimo', 'descuentos', 'descuentos_montos', 'recargos', 'recargos_montos'];

    /** (3) Con el flag quedan en 0, según «campos numéricos pasan a 0» de get_modified_fields. */
    const CLAVES_QUE_QUEDAN_EN_CERO = ['costo', 'u_individuales', 'medida'];

    /** (4) Llegan a get_modified_fields con el flag: un texto se conserva (el NULL se descarta) y un número queda en 0. */
    const CLAVES_TEXTO_O_CERO = ['nombre', 'descripcion', 'contenido'];

    /** (5) Columnas del motor que el flag NO toca (precio y margen: la Misión 44 descarta el cero y conservan el dato). */
    const CLAVES_SIN_EFECTO = ['precio', 'margen_de_ganancia'];

    /** Cómo se llama cada estado del historial en la respuesta del MCP. */
    const ESTADOS = [
        'en_preparacion' => 'pendiente',
        'en_proceso'     => 'en_proceso',
        'terminado'      => 'terminada',
        'fallo'          => 'fallo',
    ];

    /**
     * Importa el Excel que pidió la clave.
     *
     * Los rechazos van en este orden y NINGUNO escribe un archivo ni un historial: permiso, cupo por hora, archivo (uno de los dos,
     * base64 válido o URL permitida, tope de bytes, firma de .xlsx), proveedor, columnas. Después, el archivo se guarda y
     * InitExcelImport arranca la importación (y si ésta se rechaza —por ejemplo «Ya hay una importación en curso»— el archivo se borra).
     *
     * @param  \App\Models\User  $dueno  El negocio.
     * @param  \App\Models\User  $persona  Quien tiene la clave.
     * @param  array  $input  Los argumentos de la tool.
     * @param  bool  $permitido  true si la clave tiene el permiso «Puede importar Excel» (defensa en profundidad: el servidor ya lo filtra).
     * @return array  {ok, import_id, estado, siguiente_paso} o la respuesta negativa.
     */
    public static function importar(User $dueno, User $persona, array $input, $permitido)
    {
        // 1. Permiso (el servidor MCP ya lo comprobó; acá se vuelve a comprobar).
        if (!$permitido) {

            return RespuestaDeCargaIa::error('Esta clave no tiene el permiso «Puede importar Excel». Lo prende el dueño en Configuración del asistente → Conectá tu asistente a Claude.');
        }

        // 2. Cupo por hora de la clave (cuenta también un pedido que después se rechaza por el archivo: es lo que protege al servidor).
        $sin_cupo = CupoDeExcelIaHelper::consumir($persona->id, 'pesada');

        if (!is_null($sin_cupo)) {

            return $sin_cupo;
        }

        // 3. El archivo: exactamente uno de archivo_base64 o url.
        $archivo = self::leer_el_archivo($input, $dueno);

        if (RespuestaDeCargaIa::es_negativa($archivo)) {

            return $archivo;
        }

        $bytes = $archivo['bytes'];

        // 4. El proveedor, por nombre y de ESTE negocio (nunca adivinado).
        $provider_id = null;

        $nombre_del_proveedor = isset($input['proveedor']) ? trim((string) $input['proveedor']) : '';

        if ($nombre_del_proveedor !== '') {

            $proveedor = FiltroDeArticulosIaHelper::resolver_relacion($dueno->id, 'proveedor', $nombre_del_proveedor);

            if (RespuestaDeCargaIa::es_negativa($proveedor)) {

                return $proveedor;
            }

            $provider_id = (int) $proveedor->id;
        }

        $fila_inicio = isset($input['fila_inicio']) && is_numeric($input['fila_inicio']) && (int) $input['fila_inicio'] >= 1 ? (int) $input['fila_inicio'] : 2;

        $hoja = isset($input['hoja']) && is_numeric($input['hoja']) && (int) $input['hoja'] >= 1 ? (int) $input['hoja'] : 1;

        $usar_configuracion = !empty($input['usar_configuracion_del_proveedor']) && filter_var($input['usar_configuracion_del_proveedor'], FILTER_VALIDATE_BOOLEAN);

        if ($usar_configuracion && is_null($provider_id)) {

            return RespuestaDeCargaIa::error('Para usar la configuración guardada del proveedor tenés que decir cuál es el proveedor.');
        }

        // 5. Se guarda el archivo (hace falta en disco para leer los encabezados y para importar).
        $relativa = 'imported_files/import_mcp_' . time() . '_' . Str::random(8) . '.xlsx';

        $completa = storage_path('app/' . $relativa);

        if (!is_dir(dirname($completa))) {

            @mkdir(dirname($completa), 0775, true);
        }

        if (@file_put_contents($completa, $bytes) === false) {

            return RespuestaDeCargaIa::error('No pude guardar el archivo para importarlo. Probá de nuevo en unos minutos.');
        }

        try {

            // 6. Las columnas.
            $columnas_ignoradas = [];

            $columnas = self::armar_columnas($input, $dueno, $provider_id, $usar_configuracion, $completa, $hoja - 1, $fila_inicio, $columnas_ignoradas);

            if (RespuestaDeCargaIa::es_negativa($columnas)) {

                @unlink($completa);

                return $columnas;
            }

            // 7. Los valores en blanco permitidos: sólo de columnas que están mapeadas.
            $advertencias = [];

            $blank_flags = self::flags_de_valores_en_blanco($input, $columnas, $advertencias, $dueno->id);

            // 8. Una importación a la vez por negocio: InitExcelImport lo comprueba y el candado cierra la carrera de dos pedidos simultáneos.
            $candado = CupoDeExcelIaHelper::tomar_candado($dueno->id, 'importacion', (int) config('proteccion_asistente.mcp_excel.segundos_descarga', 60) + self::SEGUNDOS_DE_CONVERSION_DEL_CANDADO);

            if (is_null($candado)) {

                @unlink($completa);

                return CupoDeExcelIaHelper::rechazo_por_candado('una importación');
            }

            try {

                $resultado = (new InitExcelImport())->importar(self::pedido_de_importacion($input, $dueno, $persona, $provider_id, $columnas, $blank_flags, $completa, $relativa, $fila_inicio, $hoja));

            } finally {

                CupoDeExcelIaHelper::soltar_candado($candado);
            }

        } catch (\Throwable $e) {

            @unlink($completa);

            throw $e;
        }

        // 9. Lo que dijo InitExcelImport, tal cual: incluye «Ya hay una importación en curso…».
        if (!empty($resultado['hubo_un_error'])) {

            @unlink($completa);

            return RespuestaDeCargaIa::error(isset($resultado['message']) ? (string) $resultado['message'] : 'Ocurrió un error al preparar la importación.');
        }

        $respuesta = [
            'ok'             => true,
            'import_id'      => isset($resultado['import_history_id']) ? (int) $resultado['import_history_id'] : null,
            'estado'         => 'pendiente',
            'siguiente_paso' => 'La importación se hace en segundo plano. Consultá estado_importacion con este import_id cada 1 minuto o más hasta que diga "terminada" y revisá filas_con_observaciones.',
        ];

        // Lo que NO se aplicó de lo que pidió (o de lo que traía el Excel): se dice, no se calla.
        if (count($columnas_ignoradas)) {

            $respuesta['columnas_ignoradas'] = $columnas_ignoradas;
        }

        if (count($advertencias)) {

            $respuesta['advertencias'] = $advertencias;
        }

        return $respuesta;
    }

    /**
     * El estado de una importación de artículos del negocio.
     *
     * Una importación ajena o inexistente da el MISMO error. Cuesta tres consultas indexadas (la historia, cuántas observaciones y las
     * primeras 50) más el cupo por hora; no despacha nada ni toca el catálogo.
     *
     * @param  int  $owner_id
     * @param  int  $persona_id  La persona de la clave (para el cupo).
     * @param  array  $input  {import_id}
     * @return array
     */
    public static function estado($owner_id, $persona_id, array $input)
    {
        $sin_cupo = CupoDeExcelIaHelper::consumir($persona_id, 'estado');

        if (!is_null($sin_cupo)) {

            return $sin_cupo;
        }

        $import_id = isset($input['import_id']) && is_numeric($input['import_id']) ? (int) $input['import_id'] : 0;

        $historial = $import_id > 0
            ? ImportHistory::where('id', $import_id)->where('user_id', (int) $owner_id)->where('model_name', 'article')->first()
            : null;

        if (is_null($historial)) {

            return RespuestaDeCargaIa::error('No encontré esa importación en este negocio.');
        }

        $estado = isset(self::ESTADOS[$historial->status]) ? self::ESTADOS[$historial->status] : (string) $historial->status;

        $respuesta = [
            'ok'               => true,
            'import_id'        => (int) $historial->id,
            'estado'           => $estado,
            'creados'          => (int) $historial->created_models,
            'actualizados'     => (int) $historial->updated_models,
            'filas_procesadas' => (int) $historial->filas_procesadas,
            'coincidencias'    => (int) $historial->articles_match,
            'lotes'            => ['procesados' => (int) $historial->processed_chunks, 'total' => (int) $historial->total_chunks],
            'motivo'           => is_null($historial->error_message) ? null : (string) $historial->error_message,
            'origen'           => $historial->origen,
        ];

        $total_de_observaciones = (int) ImportConflict::where('import_history_id', $historial->id)->count();

        $observaciones = [];

        if ($total_de_observaciones > 0) {

            $filas = ImportConflict::where('import_history_id', $historial->id)
                ->orderBy('fila')
                ->orderBy('id')
                ->limit(self::MAX_OBSERVACIONES)
                ->get();

            foreach ($filas as $fila) {

                $observaciones[] = [
                    'fila'              => is_null($fila->fila) ? null : (int) $fila->fila,
                    'fila_ganadora'     => is_null($fila->fila_ganadora) ? null : (int) $fila->fila_ganadora,
                    'tipo'              => (string) $fila->tipo,
                    'campo'             => is_null($fila->campo) ? null : (string) $fila->campo,
                    'valor'             => is_null($fila->valor) ? null : (string) $fila->valor,
                    'cuenta_como_error' => !in_array($fila->tipo, ImportConflict::TIPOS_QUE_NO_CUENTAN, true),
                ];
            }
        }

        $respuesta['filas_con_observaciones'] = $observaciones;
        $respuesta['total_observaciones'] = $total_de_observaciones;

        if (in_array($estado, ['pendiente', 'en_proceso'], true)) {

            $respuesta['volver_a_consultar_en_segundos'] = self::VOLVER_A_CONSULTAR_EN;
        }

        return $respuesta;
    }

    /**
     * Los bytes del Excel, de archivo_base64 o de la url (exactamente uno de los dos), ya comprobados: tope de tamaño y firma de .xlsx.
     *
     * @param  array  $input
     * @param  \App\Models\User  $dueno
     * @return array  {bytes} o la respuesta negativa.
     */
    protected static function leer_el_archivo(array $input, User $dueno)
    {
        $base64 = isset($input['archivo_base64']) ? (string) $input['archivo_base64'] : '';

        $url = isset($input['url']) ? trim((string) $input['url']) : '';

        if ($base64 !== '' && $url !== '') {

            return RespuestaDeCargaIa::error('Mandá el Excel en archivo_base64 O en url, no los dos a la vez.');
        }

        if ($base64 === '' && $url === '') {

            return RespuestaDeCargaIa::error('Falta el Excel: mandalo en archivo_base64 (si pesa menos de unos 180 KB) o en url (https público).');
        }

        $tope = (int) config('proteccion_asistente.mcp_excel.max_bytes_archivo', 20971520);

        if ($base64 !== '') {

            $bytes = base64_decode($base64, true);

            if ($bytes === false || $bytes === '') {

                return RespuestaDeCargaIa::error('archivo_base64 no es base64 válido.');
            }

        } else {

            $descargador = app()->makeWith(DescargadorDeExcelMcp::class, ['owner' => $dueno]);

            $descarga = $descargador->bajar($url);

            if (isset($descarga['error'])) {

                return RespuestaDeCargaIa::error($descarga['error']);
            }

            $bytes = $descarga['bytes'];
        }

        if (strlen($bytes) > $tope) {

            return RespuestaDeCargaIa::error('El archivo pesa más del tope de ' . round($tope / 1048576, 1) . ' MB. Achicalo (por ejemplo, sólo las filas que cambiaron).');
        }

        if (strncmp($bytes, self::FIRMA_XLSX, 4) !== 0) {

            return RespuestaDeCargaIa::error('El archivo no es un Excel .xlsx. Si es un .xls o un .csv, guardalo como .xlsx; si venía de un link de Drive, usá el de descarga directa.');
        }

        return ['bytes' => $bytes];
    }

    /**
     * Qué columna del Excel es cada dato, por prioridad: las que mandó quien llama, la configuración que el sistema recuerda del
     * proveedor, o el encabezado de la fila anterior a la primera con datos.
     *
     * @param  array  $input
     * @param  \App\Models\User  $dueno
     * @param  int|null  $provider_id
     * @param  bool  $usar_configuracion
     * @param  string  $ruta_del_excel  Ruta absoluta del archivo ya guardado.
     * @param  int  $hoja  0-based.
     * @param  int  $fila_inicio  1-based.
     * @param  array  $ignoradas  (por referencia) Las columnas del Excel que NO se aplican y por qué: [{clave, motivo}].
     * @return array<string, int>|array  Mapa clave del sistema → índice 0-based, o la respuesta negativa.
     */
    protected static function armar_columnas(array $input, User $dueno, $provider_id, $usar_configuracion, $ruta_del_excel, $hoja, $fila_inicio, array &$ignoradas = [])
    {
        $columnas = [];

        if (isset($input['columnas']) && is_array($input['columnas']) && count($input['columnas'])) {

            // (a) Las explícitas: {clave: letra o número 1-based}.
            $columnas = self::columnas_explicitas($input['columnas']);

        } else {

            $encabezados = self::leer_encabezados($ruta_del_excel, $hoja, $fila_inicio - 1);

            if ($usar_configuracion) {

                // (b) La configuración guardada del proveedor.
                $columnas = self::columnas_por_configuracion($dueno->id, $provider_id, $encabezados);

            } else {

                // (c) Por encabezado (el Excel que exporta el sistema se reimporta solo).
                if ($fila_inicio < 2 || !count($encabezados)) {

                    return RespuestaDeCargaIa::error('No encontré una fila de encabezados antes de la fila ' . $fila_inicio . ': mandá columnas ({clave: letra}) o usá el Excel que exporta el sistema.');
                }

                $columnas = self::columnas_por_encabezado($encabezados);
            }
        }

        if (RespuestaDeCargaIa::es_negativa($columnas)) {

            return $columnas;
        }

        // Sólo las columnas que NO mandó quien llama (encabezado o configuración guardada): lo que pide en `columnas` se aplica siempre.
        if (!(isset($input['columnas']) && is_array($input['columnas']) && count($input['columnas']))) {

            $columnas = self::sin_el_stock_de_foto($columnas, $dueno->id, $ignoradas);
        }

        $normalizadas = ArticleImportColumnsNormalizer::normalize($columnas);

        if (!count(array_intersect(self::CLAVES_DE_IDENTIFICACION, array_keys($normalizadas)))) {

            return RespuestaDeCargaIa::error('No reconozco las columnas: mandá columnas o usá el Excel que exporta el sistema.');
        }

        return $columnas;
    }

    /**
     * Saca del mapa las columnas de stock que son una FOTO del momento de exportar: «Stock actual» (stock_actual) y la cantidad de cada
     * depósito (la columna con el nombre del depósito). Importarlas pisa el stock con el de la exportación y deshace las ventas hechas
     * entre exportar e importar (ProcessRow las trata como stock nuevo y registra el movimiento). El mínimo y el máximo son configuración y
     * se siguen aplicando. Quien quiera importar stock lo pide con `columnas` explícitas.
     *
     * @param  array<string, int>  $columnas
     * @param  int  $owner_id
     * @param  array  $ignoradas  (por referencia) Se le suman {clave, motivo} por cada columna salteada.
     * @return array<string, int>
     */
    protected static function sin_el_stock_de_foto(array $columnas, $owner_id, array &$ignoradas)
    {
        $motivo = 'Es el stock del momento en que se exportó el Excel: aplicarlo desharía las ventas y compras hechas desde entonces. '
            . 'Si de verdad querés importar stock, mandá esa columna en `columnas`.';

        // Las claves que ProcessRow lee como cantidad de un depósito: el nombre del depósito en minúsculas y con guiones bajos.
        $claves_de_foto = ['stock_actual'];

        foreach (Address::where('user_id', (int) $owner_id)->get() as $deposito) {

            $claves_de_foto[] = str_replace(' ', '_', strtolower((string) $deposito->street));
        }

        foreach ($claves_de_foto as $clave) {

            if (isset($columnas[$clave])) {

                unset($columnas[$clave]);

                $ignoradas[] = ['clave' => $clave, 'motivo' => $motivo];
            }
        }

        return $columnas;
    }

    /**
     * Las columnas que mandó quien llama: {clave: "C" | 3} → {clave: índice 0-based}.
     *
     * @param  array  $columnas
     * @return array<string, int>|array  El mapa o la respuesta negativa.
     */
    protected static function columnas_explicitas(array $columnas)
    {
        $mapa = [];

        foreach ($columnas as $clave => $columna) {

            $clave = strtolower(trim((string) $clave));

            $indice = self::indice_de_columna($columna);

            if ($clave === '' || is_null($indice)) {

                return RespuestaDeCargaIa::error('La columna de «' . $clave . '» tiene que ser una letra (A, B, … AA) o un número desde 1.');
            }

            $mapa[$clave] = $indice;
        }

        return $mapa;
    }

    /**
     * "C" o 3 → 2 (0-based). Null si no es ni una letra ni un número desde 1.
     *
     * @param  mixed  $columna
     * @return int|null
     */
    protected static function indice_de_columna($columna)
    {
        if (is_int($columna) || (is_string($columna) && preg_match('/^\s*\d+\s*$/', $columna))) {

            return (int) $columna >= 1 ? (int) $columna - 1 : null;
        }

        if (is_string($columna) && preg_match('/^\s*([A-Za-z]{1,3})\s*$/', $columna, $partes)) {

            $letras = strtoupper($partes[1]);

            $indice = 0;

            for ($i = 0; $i < strlen($letras); $i++) {

                $indice = $indice * 26 + (ord($letras[$i]) - 64);
            }

            return $indice - 1;
        }

        return null;
    }

    /**
     * Las columnas desde los encabezados del Excel: clave = minúsculas con los espacios, puntos y corchetes pasados a guion bajo
     * (la regla con la que PHP arma los nombres de campo del importador clásico, GeneralHelper::getImportColumns). Las celdas vacías se
     * saltean; si dos encabezados dan la misma clave, gana el primero.
     *
     * @param  array  $encabezados  Lista de textos, en orden de columna (0-based).
     * @return array<string, int>
     */
    protected static function columnas_por_encabezado(array $encabezados)
    {
        $mapa = [];

        foreach ($encabezados as $indice => $encabezado) {

            $clave = strtolower(preg_replace('/[ .\[]/', '_', trim((string) $encabezado)));

            if ($clave !== '' && !isset($mapa[$clave])) {

                $mapa[$clave] = (int) $indice;
            }
        }

        return $mapa;
    }

    /**
     * Las columnas desde la configuración que el sistema recuerda del proveedor (la de la importación con IA), con la misma traducción de
     * las propiedades codificadas de depósitos y listas de precio que hace la pantalla (ai-excel-import/Index.vue, build_columns()).
     *
     * @param  int  $owner_id
     * @param  int  $provider_id
     * @param  array  $encabezados
     * @return array<string, int>|array  El mapa o la respuesta negativa.
     */
    protected static function columnas_por_configuracion($owner_id, $provider_id, array $encabezados)
    {
        $mapeo = ProviderImportMappingHelper::buscar($owner_id, $provider_id);

        if (is_null($mapeo)) {

            return RespuestaDeCargaIa::error(
                'Este proveedor no tiene una configuración de columnas guardada (se guarda al importar una lista con la importación con IA de la pantalla). '
                . 'Mandá columnas ({clave: letra}) o usá el Excel que exporta el sistema.'
            );
        }

        $resueltas = ProviderImportMappingHelper::resolver_para_encabezados($mapeo, $encabezados);

        if (is_null($resueltas) || !count($resueltas)) {

            return RespuestaDeCargaIa::error('La configuración guardada del proveedor no coincide con los encabezados de este Excel. Mandá columnas ({clave: letra}) o corregí los encabezados.');
        }

        $mapa = [];

        foreach ($resueltas as $columna) {

            $clave = self::clave_de_propiedad($owner_id, (string) $columna['system_property']);

            if (!is_null($clave) && !isset($mapa[$clave])) {

                $mapa[$clave] = (int) $columna['excel_column_index'];
            }
        }

        return $mapa;
    }

    /**
     * Una propiedad de la configuración guardada → la clave plana que lee ProcessRow. Las planas pasan tal cual; las codificadas
     * `address_<id>_<amount|min|max>` y `price_type_<id>_<final_price|percentage|setear|visible_en_tienda>` se traducen con el nombre del
     * depósito o de la lista (minúsculas, espacios a guion bajo), como ProcessRow arma esos nombres. Null si el depósito o la lista ya no existen.
     *
     * @param  int  $owner_id
     * @param  string  $propiedad
     * @return string|null
     */
    protected static function clave_de_propiedad($owner_id, $propiedad)
    {
        if (preg_match('/^address_(\d+)_(amount|min|max)$/', $propiedad, $partes)) {

            $deposito = Address::where('user_id', (int) $owner_id)->where('id', (int) $partes[1])->first();

            if (is_null($deposito)) {

                return null;
            }

            $nombre = str_replace(' ', '_', strtolower((string) $deposito->street));

            return $partes[2] === 'amount' ? $nombre : $partes[2] . '_' . $nombre;
        }

        if (preg_match('/^price_type_(\d+)_(final_price|percentage|setear|visible_en_tienda)$/', $propiedad, $partes)) {

            $lista = PriceType::where('user_id', (int) $owner_id)->where('id', (int) $partes[1])->first();

            if (is_null($lista)) {

                return null;
            }

            $nombre = str_replace(' ', '_', strtolower((string) $lista->name));

            $prefijos = [
                'final_price'       => '$_final_',
                'percentage'        => '%_',
                'setear'            => 'setear_precio_final_',
                'visible_en_tienda' => 'visible_en_tienda_',
            ];

            return $prefijos[$partes[2]] . $nombre;
        }

        return $propiedad;
    }

    /**
     * Los textos de una fila del Excel (los encabezados), leídos en streaming sin cargar el libro entero.
     *
     * @param  string  $ruta  Ruta absoluta del .xlsx.
     * @param  int  $hoja  0-based.
     * @param  int  $numero_de_fila  1-based, número físico de la fila.
     * @return array<int, string>  Vacío si no hay esa fila o el archivo no se puede leer.
     */
    protected static function leer_encabezados($ruta, $hoja, $numero_de_fila)
    {
        if ($numero_de_fila < 1) {

            return [];
        }

        try {

            $lectura = ExcelWorkbookReader::abrir($ruta, $hoja, true);

            try {

                foreach ($lectura->filas() as $numero => $fila) {

                    if ((int) $numero < $numero_de_fila) {

                        continue;
                    }

                    $textos = [];

                    foreach ($fila->getCells() as $celda) {

                        $valor = $celda->getValue();

                        if ($valor instanceof \DateTimeInterface) {

                            $valor = $valor->format('Y-m-d');
                        }

                        $textos[] = trim((string) ($valor === null ? '' : $valor));
                    }

                    return $textos;
                }

            } finally {

                $lectura->cerrar();
            }

        } catch (\Throwable $e) {

            return [];
        }

        return [];
    }

    /**
     * Los flags de «permitir valores en blanco»: {clave: true} para cada clave pedida que esté mapeada, igual que
     * AiExcelImportController::resolver_blank_flags con la casilla de la pantalla (sólo las columnas que se leen del Excel; un flag
     * sobre una columna que no se lee quedaría esperando a otra importación). El motor decide después qué vacía de verdad.
     *
     * Avisos (nunca falsos):
     *  - una clave pedida que no está en el Excel (o no se mapeó): no hay nada que vaciar;
     *  - una clave mapeada que el motor NO vacía: ahí una celda vacía no borra el dato, como en la pantalla.
     *
     * @param  array  $input
     * @param  array  $columnas  Mapa clave → índice.
     * @param  array  $advertencias  (por referencia) Un aviso por cada clave pedida que no se pudo cumplir.
     * @param  int|null  $owner_id  El negocio (para los mínimos por depósito).
     * @return array<string, bool>
     */
    protected static function flags_de_valores_en_blanco(array $input, array $columnas, array &$advertencias = [], $owner_id = null)
    {
        $flags = [];

        if (!isset($input['permitir_valores_en_blanco']) || !is_array($input['permitir_valores_en_blanco'])) {

            return $flags;
        }

        $vaciables = self::claves_que_se_pueden_vaciar($owner_id);

        foreach ($input['permitir_valores_en_blanco'] as $clave) {

            $clave = strtolower(trim((string) $clave));

            if ($clave === '') {

                continue;
            }

            if (!isset($columnas[$clave])) {

                $advertencias[] = 'La columna «' . $clave . '» no está en el Excel (o no se mapeó): no hay nada que vaciar.';

                continue;
            }

            // (1) Identifican al artículo: nunca van a blank_flags.
            if (in_array($clave, self::CLAVES_QUE_IDENTIFICAN, true)) {

                $advertencias[] = 'La columna «' . $clave . '» identifica al artículo: por MCP una celda vacía no la borra.';

                continue;
            }

            // (2) y (3): se vacían o quedan en 0. Van al flag y no avisan (la descripción de la tool lo dice).
            if (in_array($clave, $vaciables, true)) {

                $flags[$clave] = true;

                continue;
            }

            // (4) Texto o cero: van al flag, como la pantalla; el aviso dice lo que hace el motor.
            if (in_array($clave, self::CLAVES_TEXTO_O_CERO, true)) {

                $flags[$clave] = true;

                $advertencias[] = 'En «' . $clave . '» una celda vacía no borra un texto; si el dato actual es un número, queda en 0 (igual que en la pantalla). '
                    . 'La columna «' . $clave . '» no se vacía del todo; las que sí se vacían (las numéricas pasan a 0) son: ' . implode(', ', self::etiquetas_de_vaciables($vaciables)) . '.';

                continue;
            }

            // (5a) Precio y margen: el flag las toca pero conservan el dato (la Misión 44 descarta el cero).
            if (in_array($clave, self::CLAVES_SIN_EFECTO, true)) {

                $advertencias[] = 'En «' . $clave . '» una celda vacía no borra el dato. '
                    . 'La columna «' . $clave . '» no se vacía; las que sí se vacían (las numéricas pasan a 0) son: ' . implode(', ', self::etiquetas_de_vaciables($vaciables)) . '.';

                continue;
            }

            // (5b) Todo lo demás (implícito): el flag no las toca. El importador trata la celda vacía igual que sin la opción; en iva,
            // aplicar_iva, moneda y las columnas sí/no esa celda toma el valor por defecto (ProcessRow:4744 y :1341-1360), como en la pantalla.
            $advertencias[] = 'En «' . $clave . '» la opción no cambia nada: el importador trata la celda vacía igual que sin la opción '
                . '(en iva, aplicar_iva, moneda y las columnas sí/no, una celda vacía toma el valor por defecto, como en la pantalla). '
                . 'La columna «' . $clave . '» no se vacía; las que sí se vacían (las numéricas pasan a 0) son: ' . implode(', ', self::etiquetas_de_vaciables($vaciables)) . '.';
        }

        return $flags;
    }

    /**
     * Las claves de columna cuya celda vacía, con el flag prendido, SÍ vacía el dato en el motor de importación. Lista auditada sobre
     * ProcessRow / ActualizarBBDD / StockEnLote (misión mcp-listas-excel, ronda 3):
     *  - stock_minimo: ActualizarBBDD::COLUMNAS_QUE_ACEPTAN_NULL ('stock_min') guarda el NULL (ProcessRow:1206 + get_modified_fields);
     *  - min_<depósito>: ProcessRow::debe_vaciar_minimo_de_sucursal (:3983, :4001, :4023) y el pivote del depósito;
     *  - descuentos, descuentos_montos: ProcessRow:6102, :6122 (vacían los descuentos del artículo) y :6289, :6322 (no los conservan);
     *  - recargos, recargos_montos: ProcessRow:6846, :6860;
     *  - costo, u_individuales, medida: las numéricas pasan a 0 (get_modified_fields, «Campos numéricos pasan a 0»; medido con el motor real).
     *    OJO: precio y margen_de_ganancia NO (Misión 44 descarta un cero ahí).
     * nombre, descripcion y contenido (conjunto «texto o cero») no figuran acá: un texto se conserva y un número queda en 0, y su aviso lo dice.
     * precio, margen_de_ganancia, marca, categoría, proveedor, iva, etc. no pasan por el flag.
     *
     * @param  int|null  $owner_id  El negocio (para los depósitos). Sin él, sólo las claves fijas.
     * @return array<int, string>
     */
    public static function claves_que_se_pueden_vaciar($owner_id = null)
    {
        // Los conjuntos (2) y (3) de la clasificación (ver las constantes); ActualizarBBDD::COLUMNAS_QUE_ACEPTAN_NULL es su base ('stock_min').
        $claves = array_merge(self::CLAVES_QUE_SE_VACIAN, self::CLAVES_QUE_QUEDAN_EN_CERO);

        if (!is_null($owner_id)) {

            foreach (Address::where('user_id', (int) $owner_id)->get() as $deposito) {

                $claves[] = 'min_' . str_replace(' ', '_', strtolower((string) $deposito->street));
            }
        }

        return $claves;
    }

    /**
     * Las claves de vaciables para el texto de un aviso (los mínimos por depósito se resumen en uno).
     *
     * @param  array<int, string>  $vaciables
     * @return array<int, string>
     */
    protected static function etiquetas_de_vaciables(array $vaciables)
    {
        $etiquetas = [];

        foreach ($vaciables as $clave) {

            if (strpos($clave, 'min_') === 0) {

                $etiquetas['min_deposito'] = 'min_<depósito>';

                continue;
            }

            $etiquetas[$clave] = $clave;
        }

        return array_values($etiquetas);
    }

    /**
     * El array que recibe InitExcelImport::importar(): los MISMOS valores por defecto que arma AiExcelImportController::import para la
     * importación de la pantalla, más lo propio del MCP (origen y el archivo guardado).
     *
     * @param  array  $input
     * @param  \App\Models\User  $dueno
     * @param  \App\Models\User  $persona
     * @param  int|null  $provider_id
     * @param  array  $columnas
     * @param  array  $blank_flags
     * @param  string  $completa  Ruta absoluta del Excel guardado.
     * @param  string  $relativa  Ruta relativa a storage/app.
     * @param  int  $fila_inicio  1-based.
     * @param  int  $hoja  1-based.
     * @return array
     */
    protected static function pedido_de_importacion(array $input, User $dueno, User $persona, $provider_id, array $columnas, array $blank_flags, $completa, $relativa, $fila_inicio, $hoja)
    {
        return [
            'import_uuid'                                        => (string) Str::uuid(),
            'archivo_excel'                                      => $completa,
            'columns'                                            => $columnas,
            'blank_flags'                                        => $blank_flags,
            'precios_incluyen_iva'                               => !empty($input['precios_incluyen_iva']) && filter_var($input['precios_incluyen_iva'], FILTER_VALIDATE_BOOLEAN),
            // Por defecto sólo actualiza: una automatización que se equivoca de columnas no llena el catálogo de altas.
            'create_and_edit'                                    => !empty($input['crear_nuevos']) && filter_var($input['crear_nuevos'], FILTER_VALIDATE_BOOLEAN),
            'hoja'                                               => $hoja - 1,
            'hoja_nombre'                                        => null,
            'start_row'                                          => $fila_inicio,
            // InitExcelImport recorta finish_row a la última fila real del archivo.
            'finish_row'                                         => 1000000,
            'provider_id'                                        => $provider_id,
            'user'                                               => $dueno,
            'auth_user_id'                                       => $persona->id,
            'archivo_excel_path'                                 => $relativa,
            'registrar_art_cre'                                  => true,
            'registrar_art_act'                                  => true,
            'permitir_provider_code_repetido'                    => false,
            'permitir_provider_code_repetido_en_multi_providers' => false,
            'actualizar_articulos_de_otro_proveedor'             => false,
            'actualizar_por_provider_code'                       => true,
            'actualizar_proveedor'                               => false,
            'interpretacion_punto'                               => ImportHelper::normalizarInterpretacionPunto(null),
            'desempatar_por_nombre'                              => false,
            'descuentos_negativos_descuentan'                    => false,
            'barras_repetidas_por_codigo_de_proveedor'           => false,
            'update_other_provider_by_provider_code'             => null,
            'update_other_provider_by_identification'            => null,
            'origen'                                             => mb_substr('MCP: clave de ' . trim((string) $persona->name), 0, self::LARGO_DEL_ORIGEN),
        ];
    }
}
