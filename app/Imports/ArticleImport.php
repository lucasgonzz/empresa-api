<?php

namespace App\Imports;

use App\Http\Controllers\CommonLaravel\Helpers\ImportHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\ArticleImportHelper;
use App\Http\Controllers\Helpers\ArticlesPreImportHelper;
use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\IvaHelper;
use App\Http\Controllers\Helpers\LocalImportHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\article\ArticlePriceTypeHelper;
use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Http\Controllers\Helpers\getIva;
use App\Http\Controllers\Helpers\import\article\ActualizarBBDD;
use App\Http\Controllers\Helpers\import\article\ArticleIndexCache;
use App\Http\Controllers\Helpers\import\article\IsArticleUpdated;
use App\Http\Controllers\Helpers\import\article\ProcessRow;
use App\Http\Controllers\Stock\StockMovementController;
use App\Http\Controllers\update;
use App\Models\Address;
use App\Models\Article;
use App\Models\CreditAccount;
use App\Models\ImportHistory;
use App\Models\PriceType;
use App\Models\Provider;
use App\Services\Compras\OfertasDeProveedorService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Illuminate\Support\Str;

class ArticleImport implements ToCollection
{

    
    public function __construct(
        $columns,
        $blank_flags,
        $create_and_edit,
        $start_row,
        $finish_row, 
        $provider_id, 
        $user, 
        $auth_user_id, 
        $archivo_excel_path, 
        $chunk_number, 
        $registrar_articulos_creados, 
        $registrar_articulos_actualizados, 
        $import_result_id, 
        $import_history_id,

        $actualizar_articulos_de_otro_proveedor,
        $actualizar_proveedor,
        $permitir_provider_code_repetido,
        $permitir_provider_code_repetido_en_multi_providers,
        $actualizar_por_provider_code,

        /*
         * Modo elegido por el usuario para interpretar el punto en columnas numéricas
         * ambiguas (grupo 239, prompt 04): 'auto' | 'siempre_miles' | 'siempre_decimal'.
         * Default 'auto' para no romper otros llamadores que aún no lo mandan.
         */
        $interpretacion_punto = 'auto',

        /*
         * Decisión del usuario para filas repetidas DENTRO del propio archivo (prompt
         * 04, grupo 265): 'ultima_gana' | 'productos_distintos'. Default 'ultima_gana'
         * para no romper llamadores viejos que todavía no lo mandan (cambio aditivo).
         */
        $filas_repetidas_del_archivo = 'ultima_gana',

        /*
         * Misión `costo-bruto-por-condicion-fiscal` (20/8/2026): si los costos de la planilla vienen
         * con IVA adentro. Va último y con default por la misma razón que en ProcessArticleChunk.
         */
        $precios_incluyen_iva = false,

        /*
         * Misión `desempate-por-nombre-codigo-repetido` (9/9/2026): con provider_code
         * repetido, quedarse con el artículo que además coincide en nombre. Va último y
         * con default por la misma razón que los dos de arriba (cambio aditivo).
         */
        $desempatar_por_nombre = false,

        /*
         * Misión `importacion-relaciones-parecidas` (8/10/2026): las decisiones del paso 3 sobre
         * nombres parecidos (proveedor, categoría, subcategoría, marca). Va último y con default
         * por la misma razón que los de arriba: el import clásico y AdminSync no lo mandan. Es la
         * ruta del archivo de decisiones o el array (ver ProcessArticleChunk::$equivalencias).
         */
        $equivalencias = [],

        // Misión importacion-formula-precio: opciones de lectura del Excel (ver InitExcelImport::opciones_de_lectura()).
        $opciones_de_lectura = [],

        /*
         * Misión `historial-precios-proveedor`: bandera propia del cruce por código de proveedor
         * (bool|null). Va último y con default null por la misma razón que los de arriba.
         */
        $update_other_provider_by_provider_code = null,

        /*
         * Misión `historial-precios-proveedor` (ADENDA 1): bandera propia del cruce por identificación
         * (bool|null). Va último y con default null por la misma razón que la anterior.
         */
        $update_other_provider_by_identification = null
    ) {

        $this->log_activado = false;

        $this->observations = [];

        $this->user                             = $user;
        $this->auth_user_id                     = $auth_user_id;
        $this->archivo_excel_path               = $archivo_excel_path;
        $this->chunk_number                     = $chunk_number;
        $this->registrar_articulos_creados      = $registrar_articulos_creados;
        $this->registrar_articulos_actualizados = $registrar_articulos_actualizados;
        $this->import_result_id                 = $import_result_id;
        $this->import_history_id                = $import_history_id;



        $this->actualizar_articulos_de_otro_proveedor               = $actualizar_articulos_de_otro_proveedor;
        $this->actualizar_proveedor                                 = $actualizar_proveedor;
        $this->permitir_provider_code_repetido                      = $permitir_provider_code_repetido;
        $this->permitir_provider_code_repetido_en_multi_providers   = $permitir_provider_code_repetido_en_multi_providers;
        $this->actualizar_por_provider_code                         = $actualizar_por_provider_code;
        $this->interpretacion_punto                                 = $interpretacion_punto;
        $this->filas_repetidas_del_archivo                          = $filas_repetidas_del_archivo;
        $this->precios_incluyen_iva                                 = $precios_incluyen_iva;
        $this->desempatar_por_nombre                                = $desempatar_por_nombre;


        $this->columns = $columns;
        // Prompt 310: flags "permitir_valores_en_blanco" por columna, propagados hasta ProcessRow.
        $this->blank_flags = $blank_flags;
        $this->create_and_edit = $create_and_edit;
        $this->start_row = $start_row;
        $this->finish_row = $finish_row;
        $this->ct = new Controller();
        $this->provider_id = $provider_id;
        $this->provider = null;
        

        $this->created_models = 0;
        $this->updated_models = 0;

        $this->articulos_creados = [];
        $this->articulos_actualizados = [];
        $this->updated_props = [];


        $this->log('');
        $this->log('Empieza ArticleImport');
        $this->log('');



        $this->process_row = new ProcessRow([
            'ct'                                            => $this->ct,
            'columns'                                       => $this->columns,
            'blank_flags'                                   => $this->blank_flags,
            'user'                                          => $this->user,
            'provider_id'                                   => $this->provider_id,
            'create_and_edit'                               => $this->create_and_edit,
            /*
             * Faltaba (grupo 294, incidente Servian): sin esto, ProcessRow::$import_history_id
             * quedaba SIEMPRE null (el constructor solo lee $data['import_history_id']), asi que
             * find_with_index() nunca podia distinguir un articulo creado por esta misma
             * importacion de uno preexistente -- la cascada de deduplicacion entre lotes no
             * tenia forma de activarse nunca.
             */
            'import_history_id'                            => $this->import_history_id,
            /*
             * Faltaba tambien (grupo 294, incidente Servian): sin esto, ProcessRow::$fila_actual
             * arrancaba en 0 en CADA chunk (una instancia de ProcessRow nueva por chunk), asi que
             * los conflictos de un chunk que no fuera el primero quedaban numerados relativos al
             * chunk (ej. "fila 6") en vez de la fila real del Excel (ej. "fila 47") -- el
             * usuario no podia ubicar la fila real en su archivo. $this->start_row ya es la fila
             * de Excel absoluta donde arranca ESTE chunk (ver InitExcelImport::iniciar_procesamiento()).
             */
            'fila_inicial'                                  => $this->start_row,

            'actualizar_articulos_de_otro_proveedor'                => $this->actualizar_articulos_de_otro_proveedor,
            'actualizar_proveedor'                                  => $this->actualizar_proveedor,
            'permitir_provider_code_repetido'                       => $this->permitir_provider_code_repetido,
            'permitir_provider_code_repetido_en_multi_providers'    => $this->permitir_provider_code_repetido_en_multi_providers,
            'actualizar_por_provider_code'                          => $this->actualizar_por_provider_code,
            'interpretacion_punto'                                  => $this->interpretacion_punto,
            'filas_repetidas_del_archivo'                           => $this->filas_repetidas_del_archivo,
            'precios_incluyen_iva'                                  => $this->precios_incluyen_iva,
            'desempatar_por_nombre'                                 => $this->desempatar_por_nombre,
            'equivalencias'                                         => (is_array($equivalencias) || is_string($equivalencias)) ? $equivalencias : [],
            'opciones_de_lectura'                                   => is_array($opciones_de_lectura) ? $opciones_de_lectura : [],
            'update_other_provider_by_provider_code'                => $update_other_provider_by_provider_code,
            'update_other_provider_by_identification'               => $update_other_provider_by_identification,
        ]);

        $this->nombres_proveedores = [];

        $this->import_history_chequeado = false;

        if (UserHelper::hasExtencion('articles_pre_import', $this->user)) {
            $this->articles_pre_import_helper = new ArticlesPreImportHelper($this->provider_id, $this->pre_import_id, $this->user);
        }

        $this->trabajo_terminado = false;
    }


    /**
     * Tamaño de cada consulta de slugs tomados: bases por consulta.
     *
     * Por debajo de `eq_range_index_dive_limit` (200 en MySQL 8), igual que
     * ExcelDuplicateStats::DB_CHUNK_SIZE y por el mismo motivo: con menos rangos que ese
     * límite MySQL estima bajando por el índice (index dives) y elige
     * `articles_user_slug_idx`; cada base son dos rangos (`= base` y `LIKE 'base-%'`), así
     * que 100 bases son 200 rangos... y por eso son 100 y no 150.
     */
    const SLUGS_POR_CONSULTA = 100;

    /**
     * Prefetch por lote de los slugs que ya existen en la cuenta para los nombres de estas
     * filas, para que ProcessRow::unique_slug() resuelva base / base-1 / base-2 en RAM sin
     * una consulta por fila (decisión de Lucas, 24/9/2026: la importación SÍ genera slug,
     * al crear y al renombrar).
     *
     * Una base por nombre distinto, sólo de las filas que traen nombre, y consultas de a
     * SLUGS_POR_CONSULTA bases sobre `articles (user_id, slug(191))`
     * (`articles_user_slug_idx`, migración 2026_09_24_100003). Todos los valores como STRING:
     * un nombre "123" da la base "123", que como clave de array PHP pasa a int, y un int
     * comparado contra la columna `slug` hace que MySQL compare numéricamente y no pueda usar
     * el índice (la misma clase de error del corte de Servian del 23/9/2026).
     *
     * @param  iterable $rows
     * @return void
     */
    function slugs($rows) {
        $slug_bases = [];
        foreach ($rows as $row) {
            $name = ImportHelper::getColumnValue($row, 'nombre', $this->columns);
            if (!is_null($name) && trim((string)$name) !== '') {
                $base = Str::slug((string)$name);
                /* Mismo fallback que ProcessRow::unique_slug(): un nombre sin letras ni números da 'articulo'. */
                if ($base === '') {
                    $base = 'articulo';
                }
                $slug_bases[$base] = true;
            }
        }
        $slug_bases = array_map('strval', array_keys($slug_bases));

        $taken_slugs = [];

        foreach (array_chunk($slug_bases, self::SLUGS_POR_CONSULTA) as $tanda) {
            $tomados = Article::where('user_id', $this->user->id)
                ->where(function ($q) use ($tanda) {
                    foreach ($tanda as $base) {
                        $q->orWhere('slug', $base)
                          ->orWhere('slug', 'like', $base . '-%');
                    }
                })
                ->pluck('slug')
                ->toArray();

            foreach ($tomados as $slug) {
                $taken_slugs[] = (string) $slug;
            }
        }

        $this->process_row->set_taken_slugs($taken_slugs);
    }


    function setAddresses() {
        $this->addresses = Address::where('user_id', $this->user->id)
                                    ->get();
        $this->stock_movement_ct = new StockMovementController();
    }

    function checkRow($row) {
        return !is_null(ImportHelper::getColumnValueByAliases($row, ['nombre', 'descripcion'], $this->columns))
            || !is_null(ImportHelper::getColumnValueByAliases($row, ['codigo_de_proveedor', 'codigo_proveedor'], $this->columns))
            || !is_null(ImportHelper::getColumnValueByAliases($row, ['codigo_de_barras', 'codigo_barras'], $this->columns))
            || !is_null(ImportHelper::getColumnValue($row, 'numero', $this->columns));
    }

    function log($text) {
        if (config('app.APP_ENV') == 'local' || $this->log_activado) {
            Log::info($text);
        }
    }

    public function collection(Collection $rows) {
        // $this->log('entro a collection, rows:');
        // $this->log($rows);


        $rows_observations = [];

        
        $this->iniciar();

        $article_index = ArticleIndexCache::get_index(
            $this->user->id,
            $this->provider_id ? (int)$this->provider_id : null,
            (bool)$this->actualizar_articulos_de_otro_proveedor
        );
        $this->terminar('Obtener cacheo de articulos');

        $this->process_row->set_article_index($article_index);


        $this->iniciar();
        $this->slugs($rows);
        $this->terminar('seteando slugs');

        $this->set_finish_row($rows);

        $this->set_providers($rows);

        /*
         * Modelos precargados por lote (misión importacion-excel-motor-rapido, 24/9/2026):
         * ANTES del loop se calculan, con los mismos normalizadores del índice, los ids que
         * las filas de este lote pueden matchear, y se cargan en tandas de 500 con las
         * relaciones que ProcessRow lee por fila (listas, depósitos, proveedores, descuentos,
         * recargos). find_with_index() los sirve desde ese mapa: cuatro consultas por fila con
         * match pasan a una por cada 500 candidatos. Si algún id no está en el mapa (borrado
         * entre el índice y el lote), se consulta como siempre.
         */
        $this->iniciar();
        ArticleIndexCache::precargar_modelos(
            (int) $this->user->id,
            ArticleIndexCache::ids_candidatos_de_filas($rows, $this->columns, $article_index),
            ArticleIndexCache::relaciones_de_precarga()
        );
        $this->terminar('precargar modelos del lote');

        $error_message = null;

        /*
         * Fila del Excel de la fila que se está recorriendo. Avanza por CADA fila del lote,
         * también por las vacías que checkRow() saltea: get_row_from_csv() trae una fila por
         * REGISTRO del CSV y el CSV tiene un registro por fila del Excel (filas vacías incluidas,
         * ver InitExcelImport::armar_archivo_csv()). Registro, no línea: una celda con salto de
         * línea ocupa varias líneas físicas (misión importacion-celda-multilinea, 4/10/2026; ver
         * InitExcelImport::build_csv_chunk_offsets()). Antes avanzaba solo con las procesadas, así
         * que cada fila vacía corría un lugar los números de todo lo que venía después (misión
         * fila-sobrescrita-corrida, 4/10/2026).
         */
        $fila_excel = (int) $this->start_row;
        $this->filas_procesadas = 0;

        // $this->log('rows:');
        // $this->log($rows);

        // $this->log('filas_procesadas: '.$this->filas_procesadas);
        // $this->log('start_row: '.$this->start_row);
        // $this->log('finish_row: '.$this->finish_row);
        
        $this->iniciar();
        foreach ($rows as $row) {

            // if ($this->esta_en_el_rango_de_filas()) {
    
                // $this->log('');
                // $this->log('');
                $this->log('');
                $this->log('Va por fila '.$fila_excel);

                if ($this->checkRow($row)) {

                    // $this->articulo_existente = ArticleImportHelper::get_articulo_encontrado($this->user, $row, $this->columns);

                    try {

                        $row_observations = $this->process_row->procesar($row, $this->nombres_proveedores, $fila_excel);

                        $row_observations['fila'] = $fila_excel;

                        $rows_observations[] = $row_observations;

                        $this->filas_procesadas++;


                        // $obs_row = ' Info fila N° '.$this->filas_procesadas.': '.$observations.' ';
                        // $this->observations .= $obs_row;

                    } catch (\Throwable $e) {

                        $error_message = 'Error en la fila '.$fila_excel.' del Excel';


                        Log::error('Error al importar, se capturó una excepción.');
                        Log::error('error_message: '.$error_message);
                        Log::error('Mensaje: ' . $e->getMessage());
                        Log::error('Archivo: ' . $e->getFile());
                        Log::error('Línea: ' . $e->getLine());
                        // Log::error('Trace: ' . $e->getTraceAsString());


                        // Registra el progreso y errores en Import History
                        // ArticleImportHelper::create_import_history($this->user, $this->auth_user_id, $this->provider_id, $this->created_models, $this->updated_models, $this->columns, $this->archivo_excel_path, $error_message, $this->articulos_creados, $this->articulos_actualizados, $this->updated_props);

                        // ArticleImportHelper::error_notification($this->user, $this->filas_procesadas, $e->getMessage());
                        
                        throw $e;

                    } 


                } else {
                    // $this->log('Se omitio una fila N° '.$this->filas_procesadas.' con nombre '.ImportHelper::getColumnValue($row, 'nombre', $this->columns));
                }

                $fila_excel++;

            // } else if ($this->filas_procesadas > $this->finish_row) {

            //     break;
            // }
        }

        $this->terminar('Procesar todas las filas');


        if (!$this->trabajo_terminado) {


            $this->iniciar();
            $articulos_creados = $this->guardar_articulos();

            $this->terminar('ActualizarBBDD desde ArticleImport');


            // $articulos_creados = $this->process_row->getArticulosParaCrear();
            $articulos_actualizados = $this->process_row->getArticulosParaActualizar();

            $articles_match = $this->process_row->get_articles_match();
            $articles_repetidos = $this->process_row->get_articles_repetidos();

            /*
             * Contadores nuevos (grupo 229): filas salteadas por match ambiguo y
             * cantidad de identificadores descartados por ser placeholders (ej. "-", "S/N").
             * Por ahora solo viajan en el array de resultado del chunk; el prompt 02
             * agrega la migración/columnas para persistirlos en ArticleImportResult.
             */
            $filas_ambiguas = $this->process_row->get_filas_ambiguas();
            $identificadores_descartados = $this->process_row->get_identificadores_descartados();

            /*
             * Conteo por escalon de matching de este chunk (grupo 232, prompt 02).
             * Invariante: la suma de get_conteo_matching() tiene que dar exactamente
             * get_filas_contadas(). Por ahora solo viaja en el array de resultado del
             * chunk y se loguea; la persistencia en BD la agrega el prompt 03 de este
             * grupo (migracion/columnas todavia no existen).
             */
            $conteo_matching = $this->process_row->get_conteo_matching();

            $this->log('Trabajo terminado en ArticleImport');
            $this->log('articulos_creados: '.count($articulos_creados));
            $this->log('articulos_actualizados: '.count($articulos_actualizados));
            $this->log('articles_match: '.$articles_match);
            $this->log('articles_repetidos: '.$articles_repetidos);
            $this->log('filas_procesadas: '.$this->filas_procesadas);
            $this->log('conteo_matching: '.json_encode($conteo_matching));
            $this->log('suma conteo_matching: '.array_sum($conteo_matching).' / filas contadas: '.$this->process_row->get_filas_contadas());



            $this->iniciar();
            ArticleImportHelper::update_article_import_result([
                'import_result_id'                              => $this->import_result_id,
                'articulos_creados'                             => $articulos_creados,
                'articulos_actualizados'                        => $articulos_actualizados,
                'articles_match'                                => $articles_match,
                'articles_repetidos'                            => $articles_repetidos,
                /* Conteos informativos (el detalle real de cada conflicto se persiste en import_conflicts). */
                'filas_ambiguas'                                => $filas_ambiguas,
                'identificadores_descartados'                   => $identificadores_descartados,
                /* Conteo por escalon de matching del chunk (solo viaja en el array por ahora, ver arriba). */
                'conteo_matching'                               => $conteo_matching,
                'filas_procesadas'                              => $this->filas_procesadas,
                'provider_id'                                   => $this->provider_id,
                'registrar_articulos_creados'                   => $this->registrar_articulos_creados,
                'registrar_articulos_actualizados'              => $this->registrar_articulos_actualizados,
                /* IDs de artículos creados con código repetido en BD (puede ser array vacío). */
                'articulos_creados_con_codigo_repetido_ids'     => $this->articulos_creados_con_codigo_repetido_ids ?? [],
            ]);
            $this->terminar('Update article_import_result');
            
            $this->trabajo_terminado = true;
        }

        // $this->log('retornando observations: '.$this->observations);

        return [
            'article_import_observations'   => $this->observations,
            'rows_observations'             => $rows_observations,
        ];

        // return $this->observations;

    }

    function iniciar() {
        $this->inicio = microtime(true);
    }

    function terminar($text) {

        $this->fin = microtime(true);
        $dur = $this->fin - $this->inicio;

        if ($dur > 0) {
            $proceso = [
                'name'          => $text,
                'duration'      => number_format($dur, 2, '.', ''),
            ];

            $this->observations['procesos'][] = $proceso;
        }
    }

    /**
     * Misión historial-precios-proveedor: arma las ofertas de los artículos que CREÓ este chunk.
     * El costo del artículo nació con esa oferta: queda marcada como usada, sin costo anterior ni
     * titular anterior. Sólo artículos con proveedor y costo > 0. Nunca lanza.
     *
     * @param mixed $articulos_creados_models Colección/array de App\Models\Article recién creados
     * @return array [article_id => [provider_id => oferta]]
     */
    protected function ofertas_de_articulos_creados($articulos_creados_models)
    {
        $ofertas = [];

        try {
            if (empty($articulos_creados_models)) {
                return $ofertas;
            }

            foreach ($articulos_creados_models as $articulo) {
                if (empty($articulo->id) || empty($articulo->provider_id) || !isset($articulo->cost) || (float) $articulo->cost <= 0) {
                    continue;
                }

                $ofertas[(int) $articulo->id][(int) $articulo->provider_id] = [
                    'provider_code' => isset($articulo->provider_code) ? $articulo->provider_code : null,
                    'cost' => $articulo->cost,
                    'moneda_id' => !empty($articulo->cost_in_dollars) ? 2 : 1,
                    'origen' => 'importacion',
                    'updated_article_cost' => 1,
                    'previous_article_cost' => null,
                    'changed_article_provider' => 0,
                    'previous_article_provider_id' => null,
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('ArticleImport: no se pudieron armar las ofertas de los artículos creados', [
                'message' => $e->getMessage(),
            ]);
        }

        return $ofertas;
    }

    function guardar_articulos() {


        $articulosParaCrear = $this->process_row->getArticulosParaCrear();
        $articulosParaActualizar = $this->process_row->getArticulosParaActualizar();
        $provider_buffer  = $this->process_row->get_provider_relations_buffer();


        try {

            $this->iniciar();
            $actualizar_bbdd = new ActualizarBBDD(
                $articulosParaCrear,
                $articulosParaActualizar,
                $this->user,
                $this->auth_user_id,
                $this->permitir_provider_code_repetido,
                $this->chunk_number,
                $provider_buffer,
                $this->import_history_id,
                /* process_row e import_result_id: para que persista los conflictos del chunk (prompt 02, grupo 229). */
                $this->process_row,
                $this->import_result_id
            );
            $observations = $actualizar_bbdd->get_observations();

            // Artículos creados por este chunk (con su id real ya asignado), para registrar sus ofertas.
            $articulos_creados_models = $actualizar_bbdd->get_articulos_creados_models();

            foreach ($observations as $observation) {
                $observation['name'] = 'BBDD -> '.$observation['name'];
                $this->observations['procesos'][] = $observation;
            }

            /* Capturar IDs de artículos creados con código repetido para reportarlos. */
            $this->articulos_creados_con_codigo_repetido_ids = $actualizar_bbdd->get_articulos_creados_con_codigo_repetido_ids();

            try {
                // Vacía el buffer de ofertas de precio (histórico, misión sugerencias de
                // compra) en UNA sola llamada por chunk. Propio try/catch, separado del de
                // ActualizarBBDD de arriba: el histórico es un extra y su falla nunca puede
                // voltear la importación, que es lo que el usuario vino a hacer.
                // Misión historial-precios-proveedor: a las ofertas de las filas se suman las de los
                // artículos CREADOS por este chunk (el costo nació con la oferta) y se manda el mapa
                // [article_id => price_change_id] de los eventos que produjo la operación.
                $buffer_de_ofertas = $this->process_row->get_ofertas_de_precio_buffer();

                foreach ($this->ofertas_de_articulos_creados($articulos_creados_models) as $article_id => $ofertas_del_articulo) {
                    foreach ($ofertas_del_articulo as $provider_id => $oferta) {
                        $buffer_de_ofertas[$article_id][$provider_id] = $oferta;
                    }
                }

                OfertasDeProveedorService::registrar_lote(
                    $buffer_de_ofertas,
                    (int) $this->user->id,
                    'importacion',
                    $this->import_history_id ? (int) $this->import_history_id : null,
                    \App\Services\HistorialPreciosService::last_events()
                );
            } catch (\Throwable $e) {
                Log::warning('ArticleImport: no se pudo registrar el histórico de precios ofertados', [
                    'message' => $e->getMessage(),
                ]);
            } finally {
                // Arreglo A15 post-chequeo: se limpia SIEMPRE, haya salido bien o mal el
                // registro de arriba. Si no se limpiara acá, un chunk siguiente que reuse
                // esta misma instancia de ProcessRow volvería a mandar todo lo ya
                // consumido (o lo que falló) además de lo nuevo, pagando una lectura
                // whereIn() cada vez más grande dentro de registrar_lote().
                $this->process_row->limpiar_ofertas_de_precio_buffer();
            }

            return $actualizar_bbdd->get_articulos_creados_models();

        } catch (\Throwable $e) {

            $error_message = 'Error al guardar cambios';

            Log::error('Error al importar, se capturó una excepción. Intentando llamar a ActualizarBBDD');
            Log::error('Mensaje: ' . $e->getMessage());
            Log::error('Archivo: ' . $e->getFile());
            Log::error('Línea: ' . $e->getLine());
            // Log::error('Trace: ' . $e->getTraceAsString());


            // Registra el progreso y errores en Import History
            // ArticleImportHelper::create_import_history($this->user, $this->auth_user_id, $this->provider_id, $this->columns, $this->archivo_excel_path, $error_message, $this->created_models, $this->updated_models);

            // ArticleImportHelper::error_notification($this->user, null, $e->getMessage());

            throw $e;
        } 
    }

    function set_finish_row($rows) {
        if (is_null($this->finish_row) || $this->finish_row == '') {
            $this->finish_row = count($rows);
        } 
    }

    function esta_en_el_rango_de_filas() {
        return $this->check_fila_inicio() && $this->check_fila_fin();
    }

    function check_fila_inicio() {
        return $this->filas_procesadas >= $this->start_row;
    }

    /**
     * Asegura las dos cuentas corrientes (pesos y dólares) de cada proveedor de la columna
     * "proveedor" de este lote. Lo llama set_providers() al final.
     *
     * set_providers() crea los proveedores que no existen con un `Provider::create()` pelado: sin
     * cuentas. Ese proveedor no aceptaba una compra en cuenta corriente (500 en
     * NewProviderOrderHelper::crear_current_acount()) ni un saldo inicial importado (misión
     * importacion-proveedores-saldo-inicial, 8/10/2026). Va acá y no en el modelo `Provider` a
     * propósito: un hook cambiaría lo que hoy responde a "proveedor sin cuenta" en otros lados
     * (endosar un cheque a un proveedor sin cuenta da 422).
     *
     * Cubre los proveedores nuevos del lote y también los viejos que hayan quedado sin cuenta y
     * aparezcan en la columna. Idempotente: a quien ya tiene las dos no le crea nada.
     *
     * Una sola consulta de cuentas por lote, y crear_credit_accounts() solo para los que les falta
     * alguna moneda. 🔴 El `user_id` va SIEMPRE explícito: esto corre en el job del lote, sin
     * sesión, y sin él crear_credit_accounts() lo sacaría de UserHelper::userId().
     *
     * `nombres_proveedores` es un mapa nombre => Provider: una Collection o un array según el
     * camino que lo armó; se recorre con foreach, que anda con los dos.
     *
     * @return void
     */
    private function asegurar_cuentas_de_proveedores() {

        $ids = [];

        foreach ($this->nombres_proveedores as $proveedor) {
            if (!is_null($proveedor)) {
                $ids[] = (int) $proveedor->id;
            }
        }

        if (count($ids) == 0) {
            return;
        }

        $monedas_por_proveedor = [];

        $cuentas = CreditAccount::where('model_name', 'provider')
                                ->whereIn('model_id', $ids)
                                ->get(['model_id', 'moneda_id']);

        foreach ($cuentas as $cuenta) {
            $monedas_por_proveedor[(int) $cuenta->model_id][(int) $cuenta->moneda_id] = true;
        }

        foreach (array_unique($ids) as $provider_id) {

            $tiene_pesos   = isset($monedas_por_proveedor[$provider_id][1]);
            $tiene_dolares = isset($monedas_por_proveedor[$provider_id][2]);

            if ($tiene_pesos && $tiene_dolares) {
                continue;
            }

            CreditAccountHelper::crear_credit_accounts('provider', $provider_id, $this->user->id);
        }
    }

    function check_fila_fin() {
        return $this->filas_procesadas <= $this->finish_row;
    }

    function set_providers($rows) {

        if ($this->provider_id != 0) return;

        $this->nombres_proveedores = [];

        if (isset($this->columns['proveedor'])) {

            /*
             * Los nombres se leen con getColumnValue(), el MISMO lector que usa después
             * ProcessRow::get_provider_id() para buscarlos acá: si se leyeran distinto (antes era
             * un pluck() con trim, sin sacar el BOM ni las comillas), un nombre resuelto acá no
             * se encontraría allá y la fila quedaría sin proveedor.
             */
            $nombres = [];

            foreach ($rows as $row) {
                $nombre = ImportHelper::getColumnValue($row, 'proveedor', $this->columns);

                if (!is_null($nombre) && trim($nombre) !== '') {
                    $nombres[trim($nombre)] = true;
                }
            }

            /*
             * La resolución (decisión del usuario → equivalencia recordada → nombre exacto →
             * clave sin mayúsculas, la más vieja → crear) vive en ProcessRow, con las otras tres
             * relaciones. Ver ProcessRow::resolver_proveedores() para el duplicado por mayúsculas
             * que tenía el whereIn + diff de acá.
             */
            $this->nombres_proveedores = $this->process_row->resolver_proveedores(array_map('strval', array_keys($nombres)));
        }

        $this->asegurar_cuentas_de_proveedores();
    }

    // function guardar_proveedor($row) {

    //     $nombreProveedor = ImportHelper::getColumnValue($row, 'proveedor', $this->columns);

    //     if ($nombreProveedor && isset($this->nombres_proveedores[$nombreProveedor])) {
    //         $proveedor = $this->nombres_proveedores[$nombreProveedor];
    //         return $provider->id;
    //     }
    // }

    function saveArticle($row) {

        // $this->log('saveArticle para row N° '.$this->filas_procesadas);
        
        $data = [];

        $this->save_stock_movement = false;

        $this->row = $row;
        
        foreach ($this->props_to_set as $key => $value) {
            $column_value = ImportHelper::getColumnValue($row, $value, $this->columns);
            
            if (ImportHelper::usa_columna($column_value)) {
                $data[$key] = $column_value;
                // $this->log($key.': '.$column_value); 
            } else {
                // $this->log('No usa '.$key);
            }
        }

        $data = ArticleImportHelper::get_unidad_medida($data, $this->columns, $row, $this->user->id);

        ArticleImportHelper::guardar_proveedor($this->columns, $row, $this->ct, $this->user);

        $data = ArticleImportHelper::get_iva_id($data, $this->columns, $row, $this->articulo_existente);


        $category_excel = ImportHelper::getColumnValue($row, 'categoria', $this->columns);
        
        if (ImportHelper::usa_columna($category_excel)) {
            $data['category_id'] = LocalImportHelper::getCategoryId($category_excel, $this->ct, $this->user);

            $sub_category_excel = ImportHelper::getColumnValue($row, 'sub_categoria', $this->columns);
            $data['sub_category_id'] = LocalImportHelper::getSubcategoryId($category_excel, $sub_category_excel, $this->ct, $this->user);

        }

        $article = null;
        
        if (
            !is_null($this->articulo_existente) 
        ) {

            $res = IsArticleUpdated::check($this->articulo_existente, $data, $this->updated_props);

            if ($res['is_data_updated']) {

                $this->updated_props = $res['updated_props'];

                $data['slug'] = ArticleHelper::slug(ImportHelper::getColumnValue($row, 'nombre', $this->columns), $this->articulo_existente->id, $this->user->id);

                if (UserHelper::hasExtencion('articles_pre_import', $this->user)) {
                    
                    $this->articles_pre_import_helper->add_article($this->articulo_existente, $data);

                } else {

                    $article = Article::find($this->articulo_existente->id);

                    $article->update($data);

                    $this->articulo_existente = $article;

                    $this->updated_models++;
                    $this->articulos_actualizados[] = $article;
                }
            } else {
                // $this->log('No ubo cambios');
            }
            

        } else if (is_null($this->articulo_existente) && $this->create_and_edit) {

           
            if (!is_null(ImportHelper::getColumnValue($row, 'nombre', $this->columns))) {
                $data['slug'] = ArticleHelper::slug(ImportHelper::getColumnValue($row, 'nombre', $this->columns), null, $this->user->id);
            }
            $data['user_id'] = $this->user->id;
            $data['created_at'] = Carbon::now()->subSeconds($this->finish_row - $this->filas_procesadas);
            $data['apply_provider_percentage_gain'] = 1;

            $data['num'] = $this->ct->num('articles', null, 'user_id', $this->user->id);


            $article = Article::create($data);

            $this->articulo_existente = $article;

            // $this->log('Se creo');

            $this->created_models++;
            $this->articulos_creados[] = $article;

        } else {
            // $this->log('No entro a ningun lado la N° '.$this->filas_procesadas);
        }

        if (!is_null($this->articulo_existente)) {
            
            // $this->log('$article no es null:');

            $this->aplicar_price_types($row);

            $this->aplicar_descuentos($row);
            $this->aplicar_recargos($row);

            $this->set_propiedades_de_distribuidora();

            $this->setProvider($row);

            $this->setStockAddresses($row);
            $this->setStockMovement($row);

            ArticleHelper::setFinalPrice($this->articulo_existente, null, $this->user, $this->auth_user_id);
        }
    }

    function set_propiedades_de_distribuidora() {

        // $this->log('set_propiedades_de_distribuidora');

        if (UserHelper::hasExtencion('articulos_con_propiedades_de_distribuidora', $this->user)) {

            // $this->log('SI ENTRO en set_propiedades_de_distribuidora');

            ArticleImportHelper::set_tipo_de_envase(
                        $this->articulo_existente, 
                        $this->columns,
                        $this->row,
                        $this->ct,
                        $this->user,
                    );

            ArticleImportHelper::set_contenido(
                        $this->articulo_existente, 
                        $this->columns,
                        $this->row,
                    );

            ArticleImportHelper::set_unidades_por_bulto(
                        $this->articulo_existente, 
                        $this->columns,
                        $this->row,
                    );
        } else {
            // $this->log('NO ENTRO en set_propiedades_de_distribuidora');
        }
    }

    function aplicar_price_types($row) {

        if (UserHelper::uses_listas_de_precio($this->user)) {

            $price_types = [];

            foreach ($this->price_types as $price_type) {

                $row_name = '%_'.str_replace(' ', '_', strtolower($price_type->name));

                $percentage = ImportHelper::getColumnValue($row, $row_name, $this->columns);

                // $this->log('ArticleImport percentage row :');
                // $this->log($percentage);

                $price_types[] = [
                    'id'            => $price_type->id,
                    'pivot'         => [
                        'percentage'    => $percentage,
                    ]
                ];

            }
            ArticlePriceTypeHelper::attach_price_types($this->articulo_existente, $price_types);
        }
    }

    function set_price_types() {
        $this->price_types = PriceType::where('user_id', $this->user->id)
                                        ->orderBy('position', 'ASC')
                                        ->get();
    }

    function sobre_escribir() {
        return env('SOBRE_ESCRIBIR_ARTICULOS_AL_IMPORTAR', false);
    }

    // function isDataUpdated($row, $data) {
    //     $epsilon = 0.00001;

    //     $new_price = null;
    //     if (isset($data['price'])) {
    //         $new_price = (float)$data['price'];
    //     }

    //     $updated_props = [];

    //     $actual_pricel = (float)$this->articulo_existente->price;

    //             if (
    //                 isset($data['name']) 
    //                 && $data['name']                        != $this->articulo_existente->name
    //             ) {
    //                 $updated_props[]
    //             }
                
    //             if (
    //                 isset($data['bar_code']) 
    //                 && $data['bar_code']                != $this->articulo_existente->bar_code
    //             ) {
    //             }
                
    //             if (
    //                 isset($data['provider_code']) 
    //                 && $data['provider_code']      != $this->articulo_existente->provider_code
    //             ) {
    //             }
                
    //             if (
    //                 isset($data['stock_min']) 
    //                 && $data['stock_min']              != $this->articulo_existente->stock_min
    //             ) {
    //             }
                
    //             if (
    //                 isset($data['iva_id']) 
    //                 && $data['iva_id']                    != $this->articulo_existente->iva_id
    //             ) {
    //             }
                
    //             if (
    //                 isset($data['cost']) 
    //                 && $data['cost']                        != $this->articulo_existente->cost
    //             ) {
    //             }
                
    //             if (
    //                 isset($data['cost_in_dollars']) 
    //                 && $data['cost_in_dollars']  != $this->articulo_existente->cost_in_dollars
    //             ) {
    //             }
                
    //             if (
    //                 isset($data['percentage_gain']) 
    //                 && $data['percentage_gain']  != $this->articulo_existente->percentage_gain
    //             ) {
    //             }
                
    //             if (!is_null($new_price) && abs($actual_price - $new_price) > $epsilon) {

    //             } 

    //             if (
    //                 isset($data['category_id']) 
    //                 && $data['category_id']          != $this->articulo_existente->category_id) 
    //             {
    //             }
                
    //             if (
    //                 isset($data['sub_category_id']) 
    //                 && $data['sub_category_id']  != $this->articulo_existente->sub_category_id) 
    //             {
    //             }
                
    //             if (
    //                 isset($data['percentage_gain_blanco']) 
    //                 && $data['percentage_gain_blanco']    != $this->articulo_existente->percentage_gain_blanco) 
    //             {
    //             }
                



    //     return  (isset($data['name']) && $data['name']                          != $this->articulo_existente->name) ||
    //             (isset($data['bar_code']) && $data['bar_code']                  != $this->articulo_existente->bar_code) ||
    //             (isset($data['provider_code']) && $data['provider_code']        != $this->articulo_existente->provider_code) ||
    //             (isset($data['stock_min']) && $data['stock_min']                != $this->articulo_existente->stock_min) ||
    //             (isset($data['iva_id']) && $data['iva_id']                      != $this->articulo_existente->iva_id) ||
    //             (isset($data['cost']) && $data['cost']                          != $this->articulo_existente->cost) ||
    //             (isset($data['cost_in_dollars']) && $data['cost_in_dollars']    != $this->articulo_existente->cost_in_dollars) ||
    //             (isset($data['percentage_gain']) && $data['percentage_gain']    != $this->articulo_existente->percentage_gain) ||
    //             (!is_null($new_price) && abs($actual_price - $new_price) > $epsilon) ||
    //             (isset($data['category_id']) && $data['category_id']            != $this->articulo_existente->category_id) ||
    //             (isset($data['sub_category_id']) && $data['sub_category_id']    != $this->articulo_existente->sub_category_id) ||
    //             (isset($data['percentage_gain_blanco']) && $data['percentage_gain_blanco']    != $this->articulo_existente->percentage_gain_blanco);
    // }

    // function cambio_el_stock_por_direccion($row, $data) {
        
    //     $cambio = false;

    //     foreach ($this->addresses as $address)  {

    //         $address_excel = (float)ImportHelper::getColumnValue($row, $address->street, $this->columns);

    //         foreach ($this->articulo_existente->addresses as $article_address) {

    //             if ($article_address->id == $address->id) {

    //                 if ((float)$address_excel != (float)$article_address->pivot->amount) {
    //                     $cambio = true;
    //                 }

    //             }

    //         }
    //     }

    //     return $cambio;
    // }

    function isFirstRow($row) {
        return ImportHelper::getColumnValue($row, 'nombre', $this->columns) == 'Nombre';
    }

    function getCostInDollars($row) {
        if (ImportHelper::getColumnValue($row, 'moneda', $this->columns) == 'USD') {
            return 1;
        }
        return 0;
    }

    function setStockAddresses($row) {
        $set_stock_from_addresses = false;

        $segundos_para_agregar = 5;

        foreach ($this->addresses as $address) {
            $nombre_columna = str_replace(' ', '_', strtolower($address->street));
            // $this->log('----------------------- ');
            // $this->log('nombre_columna: '.$nombre_columna);

            $address_excel = ImportHelper::getColumnValue($row, $nombre_columna, $this->columns);
            // $this->log('se llamo getColumnValue');
            // $this->log($address_excel);


            // $this->log('address_excel de '.$nombre_columna.' para '.$this->articulo_existente->name.': '.$address_excel);
            
            if (!is_null($address_excel)) {

                $address_excel = (float)$address_excel;

                $this->log('Columna '.$address->street.' para articulo '.$this->articulo_existente->name.' vino con '.$address_excel);
                $data['model_id'] = $this->articulo_existente->id;
                $data['to_address_id'] = $address->id;
                $data['concepto_stock_movement_name'] = 'Importacion de excel';

                $finded_address = null;
                foreach ($this->articulo_existente->addresses as $article_address) {
                    if ($article_address->id == $address->id) {
                        $finded_address = $article_address;
                    }
                }

                if (is_null($finded_address)) {

                    // Esta la comente el 22 de enero del 2025 
                    // $this->articulo_existente->addresses()->attach($address->id);

                    $data['amount'] = $address_excel;
                    $set_stock_from_addresses = true;
                    $this->stock_movement_ct->crear($data, true, $this->user, $this->auth_user_id, $segundos_para_agregar);
                    // $this->log('Se mandaron '.$address_excel.' a '.$address->street);

                } else {
                    // $this->log('Ya tenia la direccion '.$finded_address->street);
                    
                    $cantidad_anterior = $finded_address->pivot->amount;
                    // $this->log('cantidad_anterior: '.$cantidad_anterior);

                    // $this->log('address_excel: '.$address_excel);
                    if ($address_excel != $cantidad_anterior) {
                        $set_stock_from_addresses = true;
                        $new_amount = $address_excel - $cantidad_anterior;
                        $data['amount'] = $new_amount;
                        $this->stock_movement_ct->crear($data, true, $this->user, $this->auth_user_id, $segundos_para_agregar);
                        // $this->log('Se mandaron '.$new_amount.' a '.$address->street);
                    } else {
                        // $this->log('No se actualizo porque no hubo ningun cambio');
                    }
                }

                $segundos_para_agregar += 5;
                // $this->log('---------------------------------');
            }
        }
        if ($set_stock_from_addresses) {
            ArticleHelper::setArticleStockFromAddresses($this->articulo_existente, false);
        }
    }

    function setStockMovement($row) {
        $stock_actual = ImportHelper::getColumnValue($row, 'stock_actual', $this->columns);

        // Aca tengo que chequear que stock_actual no sea null
        // Probar cuando importo excel de bellini y ni siquiera marco la columna
        if (!is_null($stock_actual)
            && is_numeric($stock_actual)
            && count($this->articulo_existente->addresses) == 0
            && $this->articulo_existente->stock != $stock_actual) {

            $data = [];

            $data['concepto_stock_movement_name'] = 'Importacion de excel';

            $data['model_id'] = $this->articulo_existente->id;
            $data['amount'] = $stock_actual - $this->articulo_existente->stock;

            $this->stock_movement_ct->crear($data, true, $this->user, $this->auth_user_id);
            // $this->log('se mando a guardar stock_movement de '.$this->articulo_existente->name.' con amount = '.$data['amount']);
        } 
    }

    function aplicar_descuentos($row) {

        // $this->log('descuentos:');
        // $this->log(ImportHelper::getColumnValue($row, 'descuentos', $this->columns));

        if (!is_null(ImportHelper::getColumnValue($row, 'descuentos', $this->columns))) {

            $_discounts = explode('_', ImportHelper::getColumnValue($row, 'descuentos', $this->columns));
            
            $discounts = [];
            
            foreach ($_discounts as $_discount) {
                $discount = new \stdClass;
                $discount->percentage = $_discount;
                $discounts[] = $discount;
            } 
            
            ArticlePricesHelper::adjuntar_descuentos($this->articulo_existente, $discounts);

            if (UserHelper::hasExtencion('articulos_precios_en_blanco', $this->user)) {

                // $this->log('Tiene extencion para descuentos en blanco');

                $this->aplicar_descuentos_en_blanco($row);
            }
        }
    }

    function aplicar_descuentos_en_blanco($row) {

        if (!is_null(ImportHelper::getColumnValue($row, 'descuentos_en_blanco', $this->columns))) {
            
            // $this->log('Aplicando descuentos en blanco');

            $_discounts = explode('_', ImportHelper::getColumnValue($row, 'descuentos_en_blanco', $this->columns));
            
            // $this->log('_discounts:');
            // $this->log($_discounts);

            $discounts = [];
            
            foreach ($_discounts as $_discount) {
                $discount = new \stdClass;
                $discount->percentage = $_discount;
                $discounts[] = $discount;
            } 
            
            ArticlePricesHelper::adjuntar_descuentos_en_blanco($this->articulo_existente, $discounts);
        }

    }

    function aplicar_recargos($row) {

        if (!is_null(ImportHelper::getColumnValue($row, 'recargos', $this->columns))) {

            $_surchages = explode('_', ImportHelper::getColumnValue($row, 'recargos', $this->columns));
            
            $surchages = [];
            
            foreach ($_surchages as $_surchage) {
                $surchage = new \stdClass;
                $surchage->percentage = $_surchage;
                $surchages[] = $surchage;
            } 
            
            ArticlePricesHelper::adjuntar_recargos($this->articulo_existente, $surchages);

            if (UserHelper::hasExtencion('articulos_precios_en_blanco', $this->user)) {

                $this->aplicar_recargos_en_blanco($row);
            }
        }
    }

    function aplicar_recargos_en_blanco($row) {

        if (!is_null(ImportHelper::getColumnValue($row, 'recargos_en_blanco', $this->columns))) {

            $_surchages = explode('_', ImportHelper::getColumnValue($row, 'recargos_en_blanco', $this->columns));
            
            $surchages = [];
            
            foreach ($_surchages as $_surchage) {
                $surchage = new \stdClass;
                $surchage->percentage = $_surchage;
                $surchages[] = $surchage;
            } 
            
            ArticlePricesHelper::adjuntar_recargos_en_blanco($this->articulo_existente, $surchages);
        }

    }

    function setProvider($row) {
        if ($this->provider_id != 0 || !is_null(ImportHelper::getColumnValue($row, 'proveedor', $this->columns))) {
            $provider_id = null;
            if ($this->provider_id != 0) {
                $provider_id = $this->provider_id;
            } else {
                $provider_id = $this->ct->getModelBy('providers', 'name', ImportHelper::getColumnValue($row, 'proveedor', $this->columns), true, 'id', false, $this->user->id);
            }

            if (!is_null($provider_id)) {
                $this->articulo_existente->provider_id = $provider_id;
                $this->articulo_existente->save();
            }
        }
    }
}
