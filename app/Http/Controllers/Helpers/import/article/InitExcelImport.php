<?php

namespace App\Http\Controllers\Helpers\import\article;

use App\Http\Controllers\CommonLaravel\Helpers\ImportHelper;
use App\Http\Controllers\Helpers\ArticleImportHelper;
use App\Http\Controllers\Helpers\PruebaHelper;
use App\Http\Controllers\Helpers\SemillaRegistroHelper;
use App\Jobs\BorrarSemillaDePruebaJob;
use App\Http\Controllers\Helpers\BackgroundProcessHelper;
use App\Http\Controllers\Helpers\import\excel\CsvDeHoja;
use App\Http\Controllers\Helpers\import\excel\EncabezadosRepetidos;
use App\Http\Controllers\Helpers\import\excel\ExcelWorkbookReader;
use App\Http\Controllers\Helpers\import\relaciones\EquivalenciasResolver;
use App\Jobs\FinalizeArticleImport;
use App\Jobs\ProcessArticleChunk;
use App\Models\ImportHistory;
use App\Models\ImportacionDePrueba;
use App\Models\ImportStatus;
use App\Models\Provider;
use App\Services\Importacion\PlanillaDePrueba;
use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Throwable;

class InitExcelImport
{
    /**
     * Almacena los offsets de inicio por chunk para lectura eficiente del CSV.
     */
    protected $chunk_offsets = [];

    protected ?array $planilla_de_prueba = null;

    /**
     * Decisiones del paso 3 sobre nombres parecidos (`equivalencias` del POST). Ver importar() y
     * guardar_equivalencias_en_archivo(): saneadas son un array; a los lotes les llega la ruta del
     * archivo donde se guardaron (o el array, si no se pudo escribir).
     *
     * @var array|string
     */
    protected $equivalencias = [];

    /** Misión importacion-formula-precio: «-25» descuenta en vez de sumar. */
    protected $descuentos_negativos_descuentan = false;

    /** Misión importacion-formula-precio: barras repetidas → identificar por código de proveedor. */
    protected $barras_repetidas_por_codigo_de_proveedor = false;

    /** Ruta del mapa de códigos de barras a omitir (ver guardar_codigos_de_barra_a_omitir()). */
    protected $archivo_de_barras_a_omitir = null;

    /**
     * Quién disparó la importación cuando no fue la pantalla (ej. "MCP: clave de Ana"). Misión mcp-listas-excel:
     * clave OPCIONAL de $data, default null (= pantalla); se guarda en import_histories.origen.
     */
    protected $origen = null;

    function importar($data)
    {
        $this->origen                   = isset($data['origen']) ? $data['origen'] : null;
        $this->import_uuid              = $data['import_uuid'];
        $this->archivo_excel            = $data['archivo_excel'];
        $this->planilla_de_prueba        = $data['planilla_de_prueba'] ?? null;
        /*
         * Normalizamos claves del mapeo (p. ej. importación con IA: codigo_proveedor → codigo_de_proveedor).
         */
        $this->columns                  = ArticleImportColumnsNormalizer::normalize(
            is_array($data['columns'] ?? null) ? $data['columns'] : []
        );
        if ($this->planilla_de_prueba === null) {
            unset($this->columns[PlanillaDePrueba::DESCUENTOS_LATERALES]);
        }
        /*
         * Prompt 310: flags "permitir_valores_en_blanco" por columna mapeada, normalizados con
         * los mismos alias que $this->columns para que ProcessRow los pueda cruzar por clave.
         */
        $this->blank_flags              = ArticleImportColumnsNormalizer::normalize_blank_flags(
            is_array($data['blank_flags'] ?? null) ? $data['blank_flags'] : []
        );
        $this->create_and_edit          = $data['create_and_edit'];

        /*
         * Hoja del libro a importar, 0-based. Default 0 = primera hoja, que es lo que este
         * importador hizo siempre (el `break` del foreach de hojas en armar_archivo_csv()).
         *
         * Clave OPCIONAL: AdminSync\AiExcelImportController arma su propio array y no la manda,
         * y tampoco la manda una SPA sin desplegar. Los dos tienen que seguir importando la
         * primera hoja, sin un ArgumentCountError ni un índice raro de por medio.
         */
        $this->hoja                     = is_numeric($data['hoja'] ?? null) && (int) $data['hoja'] >= 0
                                            ? (int) $data['hoja']
                                            : 0;

        /*
         * Nombre de la hoja elegida. Clave OPCIONAL, default null = "usá el índice".
         *
         * Es la mitigación que ya estaba construida y no se usaba en este camino:
         * ExcelWorkbookReader::resolver_indice() existe porque el índice lo calcula
         * SheetJS en el navegador y quien lee después es OpenSpout, y los dos pueden
         * discrepar. El camino con IA queda tapado por accidente (la SPA se pisa el índice
         * con el que le devuelve el backend); acá, en el import clásico, no hay ida y
         * vuelta: el índice del navegador llega derecho a armar_archivo_csv().
         *
         * Si el nombre no viene —que es TODO lo que pasa hoy: ni la SPA ni AdminSync lo
         * mandan— no se resuelve nada y se usa el índice crudo, exactamente como antes.
         */
        $this->hoja_nombre              = (isset($data['hoja_nombre'])
                                            && is_string($data['hoja_nombre'])
                                            && trim($data['hoja_nombre']) !== '')
                                            ? trim($data['hoja_nombre'])
                                            : null;
        $this->start_row                = $data['start_row'];
        $this->finish_row               = $data['finish_row'];
        $this->provider_id              = $data['provider_id'];
        $this->user                     = $data['user'];
        $this->auth_user_id             = $data['auth_user_id'];
        $this->archivo_excel_path       = $data['archivo_excel_path'];
        // De dónde viene esta importación para la prueba gratuita (excel | pdf | martin); opcional.
        $this->prueba_origen            = isset($data['prueba_origen']) ? $data['prueba_origen'] : null;
        $this->registrar_art_cre        = $data['registrar_art_cre'];
        $this->registrar_art_act        = $data['registrar_art_act'];

        $this->permitir_provider_code_repetido                      = $data['permitir_provider_code_repetido'];
        $this->permitir_provider_code_repetido_en_multi_providers   = $data['permitir_provider_code_repetido_en_multi_providers'];
        $this->actualizar_articulos_de_otro_proveedor               = $data['actualizar_articulos_de_otro_proveedor'];
        $this->actualizar_por_provider_code                         = $data['actualizar_por_provider_code'];
        $this->actualizar_proveedor                                 = $data['actualizar_proveedor'];

        /*
         * Modo elegido por el usuario para interpretar el punto en columnas numéricas
         * ambiguas (grupo 239, prompt 04). El controller ya lo normalizó, pero se
         * vuelve a resolver el default acá por si algún llamador viejo no manda la clave.
         */
        $this->interpretacion_punto                                 = $data['interpretacion_punto'] ?? 'auto';

        /*
         * Desempate por nombre cuando el provider_code matchea más de un artículo
         * (misión `desempate-por-nombre-codigo-repetido`, 9/9/2026). Los dos controllers
         * ya lo normalizan con filter_var, pero se vuelve a resolver el default acá por
         * si algún llamador viejo (AdminSync, tests) no manda la clave.
         */
        $this->desempatar_por_nombre = filter_var(
            isset($data['desempatar_por_nombre']) ? $data['desempatar_por_nombre'] : false,
            FILTER_VALIDATE_BOOLEAN
        );

        /*
         * Misión `historial-precios-proveedor`: bandera propia del cruce por código de proveedor.
         * null (clave ausente) = vale lo mismo que `actualizar_articulos_de_otro_proveedor`:
         * el clásico, AdminSync, la importación de prueba y la SPA vieja no la mandan.
         */
        $this->update_other_provider_by_provider_code = (isset($data['update_other_provider_by_provider_code']) && $data['update_other_provider_by_provider_code'] !== null)
            ? filter_var($data['update_other_provider_by_provider_code'], FILTER_VALIDATE_BOOLEAN)
            : null;

        /*
         * Misión `historial-precios-proveedor` (ADENDA 1): bandera propia del cruce por identificación
         * (número interno, barras, SKU, nombre) con artículos de otros proveedores. null (clave ausente)
         * = vale lo mismo que `actualizar_articulos_de_otro_proveedor`.
         */
        $this->update_other_provider_by_identification = (isset($data['update_other_provider_by_identification']) && $data['update_other_provider_by_identification'] !== null)
            ? filter_var($data['update_other_provider_by_identification'], FILTER_VALIDATE_BOOLEAN)
            : null;

        /*
         * Misión importacion-formula-precio (20/11/2026): dos opciones de lectura del Excel que
         * ofrece el paso 3 del modal a partir del análisis algorítmico (AnalisisDePrecioDelExcel).
         * Default false: un llamador que no las manda importa exactamente igual que antes.
         *  - descuentos_negativos_descuentan: «-25» descuenta 25 % (y un «5» suma 5 %).
         *  - barras_repetidas_por_codigo_de_proveedor: con código de barras repetido y código de
         *    proveedor distinto, identificar por código de proveedor y no cargar el de barras.
         */
        $this->descuentos_negativos_descuentan = filter_var(
            isset($data['descuentos_negativos_descuentan']) ? $data['descuentos_negativos_descuentan'] : false,
            FILTER_VALIDATE_BOOLEAN
        );
        $this->barras_repetidas_por_codigo_de_proveedor = filter_var(
            isset($data['barras_repetidas_por_codigo_de_proveedor']) ? $data['barras_repetidas_por_codigo_de_proveedor'] : false,
            FILTER_VALIDATE_BOOLEAN
        );

        /*
         * Flag opcional que separa la decisión "repetido dentro del propio archivo"
         * de "repetido contra la base" (prompt 04, grupo 265). Antes de ese prompt,
         * ambas decisiones compartían permitir_provider_code_repetido. Cualquier valor
         * que no sea exactamente uno de los dos reconocidos (incluido null, si no
         * viene el parámetro) cae al default 'ultima_gana'.
         *
         * 🔴 Ese default YA NO es "el comportamiento histórico" para un llamador que
         * además mande permitir_provider_code_repetido = 1. Hasta el 2/9/2026 la
         * separación estaba a medias: ProcessRow::esta_repetido() seguía apagando la
         * detección intra-archivo con el flag viejo, así que un llamador con permitir=1
         * y sin esta clave creaba un artículo por fila repetida. Desde el fix de ese día
         * fusiona con "última gana", que es lo que el default siempre dijo que hacía.
         *
         * A quién afecta ese cambio, medido el 2/9/2026 y no supuesto:
         *   - `AiExcelImportController` (el modal con IA) manda las dos claves siempre.
         *     Es el caso que el fix vino a arreglar.
         *   - `ArticleController@import` SÍ pasa esta clave, pero la toma del request, y
         *     ningún cliente de la SPA la manda: la importación clásica de artículos salió
         *     de Listado/Clientes/Proveedores y hoy sólo queda la de compras, que va por
         *     otro pipeline (`ProviderOrderController@import_excel_articles`). O sea que el
         *     cambio ahí es teórico salvo que alguien pegue al endpoint desde afuera.
         *   - `AdminSync\AiExcelImportController` NO manda esta clave, pero tampoco manda
         *     `permitir_provider_code_repetido` (queda en false), así que su escalón 4 ya
         *     corría antes: para el admin no cambia nada. Verificado contra su único
         *     consumidor, `admin-api ImplementationImportService`.
         */
        /*
         * Misión `importacion-relaciones-parecidas` (8/10/2026): las decisiones del paso 3 sobre
         * nombres parecidos. Clave OPCIONAL (ni el import clásico ni AdminSync la mandan).
         *
         * Se acotan (tope de EquivalenciasResolver::TOPE_DECISIONES) y se sanean UNA vez acá, antes
         * de armar la cadena: solo queda lo válido (tipos de artículos, ids vivos del comercio,
         * unir con destino). Se guardan una vez en un archivo y cada lote recibe solo la ruta (ver
         * guardar_equivalencias_en_archivo()). ProcessRow las vuelve a validar contra la base en
         * cada lote por si algún modelo se borró en el medio, pero ya sobre una lista limpia y
         * acotada.
         */
        $this->equivalencias = (isset($data['equivalencias']) && !is_null($this->user))
            ? EquivalenciasResolver::sanear($this->user->id, $data['equivalencias'], EquivalenciasResolver::TIPOS_ARTICULOS)
            : [];

        $this->filas_repetidas_del_archivo = $this->normalizar_filas_repetidas_del_archivo(
            $data['filas_repetidas_del_archivo'] ?? null
        );

        /*
         * Misión `costo-bruto-por-condicion-fiscal` (20/8/2026): la planilla declara si sus costos
         * vienen con el IVA adentro. Es la ÚNICA fuente de esa decisión para el import — no hay
         * fallback por condición fiscal ni por configuración de la cuenta —, igual que la compra la
         * declara con `provider_orders.precios_incluyen_iva` y el ABM con el input en el que se
         * tipeó. Default false (= netos), que es el comportamiento histórico del import.
         */
        $this->precios_incluyen_iva = filter_var(
            $data['precios_incluyen_iva'] ?? false,
            FILTER_VALIDATE_BOOLEAN
        );

        $this->chunkSize    = config('app.ARTICLE_EXCEL_CHUNK_SIZE');
        $this->start        = $this->start_row;
        $this->jobs         = [];

        /*
         * Antes de preparar archivos y crear estados, validamos que el usuario
         * no tenga otra importación activa para evitar procesos solapados.
         */
        $importacion_en_curso = $this->tiene_importacion_en_curso();
        if ($importacion_en_curso) {
            return [
                'hubo_un_error' => true,
                'message' => 'Ya hay una importación en curso. Esperá a que termine para iniciar una nueva.',
                // 'info_to_show' => [],
                // 'functions_to_execute' => [],
            ];
        }

        $csv_ok = $this->armar_archivo_csv();

        if (!$csv_ok) {
            $link_tutorial = 'https://drive.google.com/drive/folders/1yMNfiJ57tXjtw_lSrnfTBzml-4-M0wWA?usp=drive_link';

            return [
                'hubo_un_error' => true,
                'message' => 'Error al abrir Excel',
                'info_to_show' => [
                    [
                        'title' => 'Formato de archivo invalido',
                        'parrafos' => [
                            'Copie el contenido de su archivo excel, en un nuevo archivo para no tener este problema.',
                            'Vea el siguiente video de referencia:',
                        ],
                    ],
                ],
                'functions_to_execute' => [
                    [
                        'btn_text' => 'Ver Tutorial (menos de 2min)',
                        'btn_variant' => 'primary',
                        'link' => $link_tutorial,
                    ],
                ],
            ];
        }

        $this->calcular_chunck();
        $this->chunk_offsets = $this->build_csv_chunk_offsets();
        $this->crear_import_status();
        $this->crear_import_history();
        if ($this->planilla_de_prueba !== null) {
            ImportacionDePrueba::whereKey($this->planilla_de_prueba['id'])->update([
                'import_history_id' => $this->import_history->id,
                'estado' => 'importando',
            ]);
        }
        $this->guardar_equivalencias_en_archivo();
        $this->guardar_codigos_de_barra_a_omitir();
        $this->armar_jobs_de_chunks();

        /*
         * Siempre procesamiento secuencial (Bus::chain), independientemente del entorno.
         *
         * El modo paralelo (mandar_batch) causaba una condición de carrera: el índice
         * anti-duplicados (ArticleIndexCache) vive en RAM estática por proceso, por lo
         * que workers concurrentes no comparten estado y pueden crear el mismo artículo
         * dos veces cuando un artículo no existía al inicio del batch.
         *
         * La pérdida de velocidad es aceptable dado el tamaño típico de los archivos
         * importados (~5.000 filas) y el chunk size de 50 filas.
         */
        $this->mandar_chain();

        return [
            'hubo_un_error' => false,
            // Misión mcp-listas-excel: el id del historial, para que quien importó (el MCP) pueda preguntar cómo va.
            'import_history_id' => $this->import_history->id,
        ];
    }

    /**
     * Verifica si el usuario ya tiene una importación activa.
     *
     * @return bool true si existe una importación en preparación o en proceso.
     */
    function tiene_importacion_en_curso()
    {
        /*
         * Filtra por usuario y por estados activos para bloquear el inicio
         * de nuevas importaciones mientras haya una ejecución vigente.
         */
        return ImportHistory::where('user_id', $this->user->id)
            ->whereIn('status', ['en_preparacion', 'en_proceso'])
            ->exists();
    }

    /**
     * Despacha todos los chunks como un batch paralelo usando la conexión configurada en QUEUE_CONNECTION.
     * Requiere Redis (o database con tabla job_batches) y workers persistentes (Supervisor).
     * Al completarse el batch, dispara FinalizeArticleImport.
     */
    function mandar_batch()
    {
        // Usa la conexión configurada en el entorno (redis en VPS, database en hosting)
        $queue_connection = config('queue.default');

        Bus::batch($this->jobs)
            ->name('import_history_' . $this->import_history->id)
            ->onConnection($queue_connection)
            /*
             * No se puede hardcodear 'default' acá: pisaría el aislamiento por
             * instalación (QUEUE_NAME) definido en config/queue.php. Se resuelve
             * dinámicamente el nombre de cola configurado para la conexión activa
             * ($queue_connection), para que el batch quede en la misma cola que
             * escucha el worker de esta instalación.
             */
            ->onQueue(config("queue.connections.{$queue_connection}.queue"))
            ->then(function (Batch $batch) {

                Log::info('BATCH THEN ejecutado', [
                    'batch_id' => $batch->id,
                    'total_jobs' => $batch->totalJobs,
                    'pending_jobs' => $batch->pendingJobs,
                    'failed_jobs' => $batch->failedJobs,
                ]);

                FinalizeArticleImport::dispatch(
                    $this->user->id,
                    $this->import_history->id,
                    $this->import_status->id
                );
            })
            ->catch(function (Batch $batch, Throwable $e) {
                Log::error("Falló batch {$batch->id}: " . $e->getMessage());

                ArticleImportHelper::error_notification(
                    $this->user,
                    $e->getLine().'. Archivo: '.$e->getFile(),
                    $e->getMessage(),
                );
            })
            ->dispatch();
    }

    /**
     * Despacha los chunks como una cadena secuencial (Bus::chain).
     * Compatible con driver database y cron-based queue workers.
     * Agrega FinalizeArticleImport al final de la cadena para que se ejecute
     * una vez que todos los chunks hayan sido procesados.
     */
    function mandar_chain()
    {
        // Agrega el job de finalización al final de la cadena secuencial
        $jobs = $this->jobs;
        $jobs[] = new FinalizeArticleImport(
            $this->user->id,
            $this->import_history->id,
            $this->import_status->id
        );

        /*
         * Prueba gratuita (misión prueba-experiencia-empresa, 3/11/2026): el PRIMER import de artículos de
         * un negocio en prueba borra todos sus datos de ejemplo. Va al FRENTE de la cadena, antes de los
         * chunks: con los artículos de ejemplo todavía en la base, un código repetido actualizaría el de
         * ejemplo en vez de crear el real. Este es el punto único por el que pasan el importador clásico,
         * Importar con IA y el import remoto del admin. Solo en modo prueba y solo mientras haya semilla;
         * en una demo o en un cliente real no agrega nada.
         */
        if (empty($this->planilla_de_prueba['modo_soporte']) && PruebaHelper::activa($this->user->id)
            && SemillaRegistroHelper::semilla_presente($this->user->id)) {
            array_unshift($jobs, new BorrarSemillaDePruebaJob(
                $this->user->id,
                $this->import_history->id,
                $this->import_status->id,
                $this->prueba_origen
            ));
        }

        if ($this->planilla_de_prueba !== null) {
            $jobs[0]->afterCommit();
        }
        Bus::chain($jobs)->dispatch();
    }

    function calcular_chunck()
    {
        $this->total_rows = $this->finish_row - $this->start_row + 1;
        if ($this->total_rows < 1) {
            $this->total_rows = 1;
        }
        $this->total_chunks = (int) ceil($this->total_rows / $this->chunkSize);
    }

    /**
     * Valida el valor crudo recibido del request para filas_repetidas_del_archivo
     * (prompt 04, grupo 265) contra los dos valores permitidos. Cualquier otra cosa,
     * incluido null o un string vacío, cae al default 'ultima_gana': no confiamos en
     * que el frontend siempre mande un valor válido (mismo criterio que
     * ImportHelper::normalizarInterpretacionPunto para interpretacion_punto).
     *
     * @param  mixed $valor
     * @return string 'ultima_gana' | 'productos_distintos'
     */
    protected function normalizar_filas_repetidas_del_archivo($valor): string
    {
        $valores_validos = ['ultima_gana', 'productos_distintos'];

        if (is_string($valor) && in_array($valor, $valores_validos, true)) {
            return $valor;
        }

        return 'ultima_gana';
    }

    /**
     * Reduce finish_row cuando el cliente envió un tope mayor que las filas reales del Excel.
     *
     * @param  int $ultima_fila_con_contenido  Última fila 1-based con al menos una celda no vacía
     * @return void
     */
    protected function ajustar_finish_row_segun_excel_real(int $ultima_fila_con_contenido): void
    {
        $finish_row_original = (int) $this->finish_row;

        if ($finish_row_original <= $ultima_fila_con_contenido) {
            return;
        }

        $this->finish_row = max($ultima_fila_con_contenido, (int) $this->start_row);

        Log::info('InitExcelImport: finish_row ajustado al tamaño real del Excel', [
            'finish_row_original'       => $finish_row_original,
            'finish_row'                => $this->finish_row,
            'ultima_fila_con_contenido' => $ultima_fila_con_contenido,
            'chunk_size'                => $this->chunkSize,
        ]);
    }

    function armar_archivo_csv()
    {
        $csv_relative_path = 'imported_files/' . pathinfo($this->archivo_excel_path, PATHINFO_FILENAME) . '_' . time() . '.csv';
        $this->csv_full_path = storage_path('app/' . $csv_relative_path);

        try {
            if ($this->planilla_de_prueba !== null) {
                if (!copy($this->planilla_de_prueba['ruta'], $this->csv_full_path)) {
                    throw new \RuntimeException('No se pudo copiar la planilla de la prueba.');
                }

                $this->ajustar_finish_row_segun_excel_real($this->planilla_de_prueba['filas'] + 1);
                return true;
            }

            $conversion_inicio = microtime(true);

            Log::info('Iniciando conversión de XLSX a CSV. Origen: ' . $this->archivo_excel);

            /*
             * La hoja elegida, no "la primera y listo".
             *
             * Antes acá había un `foreach ($reader->getSheetIterator() as $sheet) { ...; break; }`:
             * ese break es "siempre la hoja 0", y como nadie lo elegía ni lo veía, un libro con
             * la lista de precios en la hoja 2 se volcaba a un CSV con la hoja de notas y se
             * importaba cualquier cosa sin un solo error en pantalla.
             *
             * Todo lo demás del volcado queda igual: preservar_filas_vacias en true, un REGISTRO
             * CSV por cada fila del Excel. Eso es lo que hace que registro N del CSV = fila N del
             * Excel, y de eso dependen build_csv_chunk_offsets() y armar_jobs_de_chunks(), que
             * navegan el archivo por número de registro. Si esto dejara de ser 1:1, start_row y
             * finish_row pasarían a apuntar a filas equivocadas.
             *
             * Registro, no línea: una celda con salto de línea (Alt+Enter) sale entrecomillada y
             * ocupa varias líneas físicas del archivo. Quien cuente filas tiene que contarlas con
             * fgetcsv() (misión importacion-celda-multilinea, 4/10/2026: los offsets contaban
             * líneas con fgets() y los lotes se corrían).
             */
            /*
             * Si vino el nombre de la hoja, manda el nombre.
             *
             * resolver_indice() prioriza nombre exacto -> índice en rango -> 0, y nunca
             * devuelve un índice fuera de rango. Sólo se llama cuando hay nombre: cuesta un
             * listado completo del libro (un Reader::open() que parsea sharedStrings.xml
             * entero, ~200ms en un xlsx de 20.000 filas), y no se le paga ese peaje a las
             * importaciones que hoy andan bien sin él.
             */
            $indice_de_hoja = $this->hoja;

            if (!is_null($this->hoja_nombre)) {
                $indice_de_hoja = ExcelWorkbookReader::resolver_indice(
                    $this->archivo_excel,
                    $this->hoja,
                    $this->hoja_nombre
                );
            }

            /*
             * El volcado XLSX -> CSV vive en CsvDeHoja::volcar() (misión
             * importacion-excel-motor-rapido, 24/9/2026), con el mismo código y las mismas
             * reglas que tenía este método. asegurar_csv() lo hace UNA sola vez por hoja y
             * lo deja al lado del XLSX: si el análisis con IA ya pasó por acá, el sidecar ya
             * existe y esto no vuelve a leer el XLSX (medido: 25 s por cada 30.000 filas,
             * adentro del request HTTP). Si no existe —importación clásica, AdminSync— lo
             * genera ahora y de paso queda para la próxima.
             *
             * El CSV de la importación es una COPIA del sidecar con el nombre de siempre
             * (imported_files/<nombre>_<time>.csv): los lotes lo navegan por número de registro
             * y HojaElegidaEnImportacionTest lo lee, así que ni el nombre ni el contenido
             * cambian respecto de antes.
             */
            $meta = ExcelWorkbookReader::asegurar_csv($this->archivo_excel, $indice_de_hoja);

            $sidecar_csv = CsvDeHoja::ruta_csv($this->archivo_excel, (int) $meta['indice']);

            if (!@copy($sidecar_csv, $this->csv_full_path)) {
                throw new \RuntimeException('No se pudo copiar el CSV de la hoja a imported_files.');
            }

            /*
             * Los encabezados repetidos que marcó el análisis se vacían en la COPIA, antes de que
             * nadie junte claves u offsets. Así ninguna parte del motor los ve como artículos. Si
             * no se pudieron vaciar se corta: importar esas filas crearía artículos basura.
             * La importación clásica no pasa por el análisis, no tiene regla y no cambia.
             */
            if (!EncabezadosRepetidos::vaciar_en_csv(
                $this->csv_full_path,
                EncabezadosRepetidos::leer($this->archivo_excel, (int) $meta['indice'])
            )) {
                throw new \RuntimeException('No se pudieron quitar los encabezados repetidos del CSV.');
            }

            /*
             * Misión importacion-formula-precio (20/11/2026): las celdas NUMÉRICAS con decimales de
             * las columnas numéricas mapeadas se reescriben con coma decimal, para que el parseo no
             * lea un costo 74,984 del Excel como 74984 (ver NumerosDelCsv). Si no se puede, la
             * importación sigue como antes y queda en el log: no es motivo para no importar.
             */
            if (!NumerosDelCsv::reescribir(
                $this->csv_full_path,
                CsvDeHoja::ruta_tipos($this->archivo_excel, (int) $meta['indice']),
                NumerosDelCsv::indices_numericos(is_array($this->columns) ? $this->columns : [])
            )) {
                Log::warning('InitExcelImport: no se pudieron reescribir los números con decimales del CSV', [
                    'csv' => $this->csv_full_path,
                ]);
            }

            $ultima_fila_con_contenido = (int) $meta['ultima_fila_con_contenido'];
            $nombre_de_hoja            = (string) $meta['nombre_hoja'];

            /*
             * Si el frontend envió finish_row muy alto (p. ej. 99999 en importación con IA),
             * limitamos al rango real del archivo para no crear miles de chunks vacíos.
             */
            $this->ajustar_finish_row_segun_excel_real($ultima_fila_con_contenido);

            /*
             * 🔴 Este log existe para diagnosticar "se importó de menos y nadie se dio cuenta".
             *
             * ajustar_finish_row_segun_excel_real() protege por ARRIBA (recorta un finish_row
             * más grande que el archivo) pero NO por abajo: si finish_row quedó demasiado chico
             * —porque el navegador lo calculó sobre otra hoja y después el usuario cambió de
             * hoja— se importan menos filas de las que el archivo tiene, sin error, sin
             * advertencia y sin nada raro en pantalla. Es el mismo síntoma que el histórico del
             * proyecto conoce como "me faltan artículos y no sé por qué".
             *
             * Con estos cuatro números en el log, ese caso se responde en un minuto: si
             * finish_row < ultima_fila_con_contenido, se importó de menos y ya sabemos sobre qué
             * hoja se calculó el rango.
             */
            Log::info('InitExcelImport: hoja volcada al CSV', [
                'hoja'                      => $indice_de_hoja,
                'hoja_pedida'               => $this->hoja,
                'hoja_nombre_pedido'        => $this->hoja_nombre,
                'hoja_nombre'               => $nombre_de_hoja,
                'start_row'                 => (int) $this->start_row,
                'finish_row'                => (int) $this->finish_row,
                'ultima_fila_con_contenido' => $ultima_fila_con_contenido,
            ]);

            $conversion_fin = microtime(true);
            $conversion_duracion = $conversion_fin - $conversion_inicio;

            Log::info('Conversión a CSV completada en ' . number_format($conversion_duracion, 3) . ' segundos. Nuevo archivo: ' . $this->csv_full_path);

            return true;
        } catch (\Exception $e) {
            Log::error('Error al convertir XLSX a CSV: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Byte de inicio, dentro del CSV, de la primera fila de cada lote: [fila del Excel => byte].
     * ProcessArticleChunk::get_row_from_csv() hace fseek() a ese byte y desde ahí lee registros
     * con fgetcsv() hasta su finish_row.
     *
     * 🔴 Se cuenta por REGISTRO CSV, no por línea física (misión importacion-celda-multilinea,
     * 4/10/2026). El volcado (CsvDeHoja::volcar()) escribe un registro por fila del Excel, pero
     * una celda con salto de línea (Alt+Enter) sale entrecomillada y ocupa varias líneas del
     * archivo. Hasta ese día esto contaba líneas con fgets() mientras el lote cuenta registros:
     * con N saltos de línea antes de un lote, el lote arrancaba N filas antes, leía filas dos
     * veces y las últimas N del archivo no las leía nadie. Con un encabezado multilínea —lo más
     * común en una lista de proveedor— se rompía hasta el lote 1, cuyo offset caía en el medio
     * del encabezado.
     *
     * Por eso se recorre con fgetcsv() y el MISMO escape vacío que get_row_from_csv() (el del
     * writer CSV de OpenSpout): si los dos parsearan distinto, volverían a contar distinto.
     *
     * El BOM UTF-8 del principio se saltea ANTES de parsear, y la fila 1 se anota DESPUÉS del
     * BOM (byte 3), no en el byte 0. Pegado a una primera celda entrecomillada, fgetcsv() no
     * reconoce la comilla de apertura (la ve en el medio del campo) y corta el registro en el
     * primer salto de línea de esa celda: acá el encabezado contaría como dos registros, y un lote
     * que arrancara en la fila 1 (start_row = 1, sin encabezado) partiría A1 en dos y no leería
     * su última fila. Lo que se importa de la fila 1 no cambia: ImportHelper::getColumnValue()
     * ya le sacaba el BOM a cada celda.
     *
     * El resto del contrato no cambia: clave = fila del Excel (= número de registro 1-based) y
     * se corta pasando finish_row.
     *
     * @return array [fila => byte]
     */
    function build_csv_chunk_offsets(): array
    {
        $offsets = [];

        $target_rows = [];
        $row = $this->start_row;

        while ($row <= $this->finish_row) {
            $target_rows[$row] = true;
            $row += $this->chunkSize;
        }

        $handle = fopen($this->csv_full_path, 'r');

        if ($handle === false) {
            Log::error('No se pudo abrir el CSV para generar offsets: ' . $this->csv_full_path);
            return $offsets;
        }

        if (fread($handle, 3) !== CsvDeHoja::BOM_UTF8) {
            rewind($handle);
        }

        $current_row = 1;

        while (!feof($handle)) {
            $pos = ftell($handle);
            $registro = fgetcsv($handle, 0, ',', '"', '');

            if ($registro === false) {
                break;
            }

            if (isset($target_rows[$current_row])) {
                $offsets[$current_row] = $pos;
            }

            if ($current_row > $this->finish_row) {
                break;
            }

            $current_row++;
        }

        fclose($handle);

        Log::info('Offsets de chunks generados: ' . count($offsets));

        $this->escribir_claves_del_archivo();

        return $offsets;
    }

    /**
     * Junta los conjuntos de claves del archivo y los deja en <csv>.claves, para que
     * ArticleIndexCache::build() arme el índice de identificación SÓLO con lo que el archivo
     * puede matchear (misión importacion-excel-motor-rapido, 24/9/2026), en vez de indexar y
     * serializar el catálogo entero del comercio en cada lote (568.000 artículos en Servian:
     * ~100 MB serializados por operación, 300-400 MB en RAM, 5-10 s por lote).
     *
     * 🔴 Con los MISMOS normalizadores que usa el índice y que usa ProcessRow al buscar:
     * IdentifierNormalizer::normalize() para numero/bar_code/sku/provider_code (casteo literal,
     * trim, placeholders "S/N", "-" a null) y ArticleIndexCache::normalize_name_for_match() para
     * el nombre. Si acá se normalizara distinto, una clave del archivo no entraría al índice y
     * la fila crearía un duplicado en silencio.
     *
     * Se leen con fgetcsv() todos los registros desde start_row hasta el final del CSV (no hasta
     * finish_row): es un superconjunto barato. Nació así para esquivar la desalineación entre los
     * offsets, que contaban líneas físicas con fgets(), y los lotes, que cuentan registros con
     * fgetcsv(), cuando una celda traía un salto de línea; desde la misión
     * importacion-celda-multilinea (4/10/2026) build_csv_chunk_offsets() también cuenta registros
     * y esa desalineación ya no existe, pero leer hasta el final sigue siendo lo seguro: una clave
     * de más en el índice no cambia ningún resultado; una de menos, sí. Los registros anteriores a
     * start_row (el encabezado) quedan afuera: sus textos no son identificadores de nada.
     *
     * Serializado con serialize() (no JSON): las claves numéricas del archivo ("123") tienen que
     * volver como llegaron, y json_encode/json_decode de un array con esas claves las mezcla con
     * las de texto. Se escribe a un temporal y se renombra al final. Si no se puede escribir, se
     * avisa y la importación sigue con el índice completo de siempre: el archivo de claves es
     * una optimización, no un requisito.
     *
     * @return void
     */
    protected function escribir_claves_del_archivo()
    {
        $ruta_claves = $this->csv_full_path . '.claves';

        $claves = [
            'ids'            => [],
            'bar_codes'      => [],
            'skus'           => [],
            'provider_codes' => [],
            'names'          => [],
        ];

        /* Columna del archivo => sección del índice; mismo mapeo que $props_to_add de ProcessRow::procesar(). */
        $identificadores = [
            'numero'              => 'ids',
            'codigo_de_barras'    => 'bar_codes',
            'sku'                 => 'skus',
            'codigo_de_proveedor' => 'provider_codes',
        ];

        $handle = @fopen($this->csv_full_path, 'r');

        if ($handle === false) {
            Log::warning('InitExcelImport: no se pudo abrir el CSV para juntar las claves del archivo; el índice será el completo', [
                'csv' => $this->csv_full_path,
            ]);

            return;
        }

        /* El writer de OpenSpout arranca el CSV con un BOM UTF-8: se saltea antes de parsear. */
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $filas = 0;

        /*
         * Escape VACÍO, el del writer CSV de OpenSpout que escribió este archivo. Con el de
         * PHP por defecto (la barra invertida) una celda que termina en barra no cierra, el
         * .claves se corta en esa fila y las claves de las filas siguientes quedan fuera del
         * índice acotado: sus artículos se crearían duplicados. Ver LecturaDeHojaCsv::filas().
         */
        while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            $filas++;

            if ($filas < (int) $this->start_row) {
                continue;
            }

            foreach ($identificadores as $columna => $seccion) {
                $normalizado = IdentifierNormalizer::normalize(ImportHelper::getColumnValue($row, $columna, $this->columns));

                if (!is_null($normalizado)) {
                    $claves[$seccion][$normalizado] = true;
                }
            }

            $nombre = ImportHelper::getColumnValue($row, 'nombre', $this->columns, true);

            if (!is_null($nombre)) {
                $clave_nombre = ArticleIndexCache::normalize_name_for_match($nombre);

                if ($clave_nombre !== '') {
                    $claves['names'][$clave_nombre] = true;
                }
            }
        }

        fclose($handle);

        $temporal = $ruta_claves . '.tmp' . getmypid();

        if (@file_put_contents($temporal, serialize($claves)) === false || !@rename($temporal, $ruta_claves)) {
            @unlink($temporal);

            Log::warning('InitExcelImport: no se pudo escribir el archivo de claves; el índice será el completo', [
                'claves' => $ruta_claves,
            ]);

            return;
        }

        Log::info('InitExcelImport: claves del archivo para el índice acotado', [
            'filas'          => $filas,
            'ids'            => count($claves['ids']),
            'bar_codes'      => count($claves['bar_codes']),
            'skus'           => count($claves['skus']),
            'provider_codes' => count($claves['provider_codes']),
            'names'          => count($claves['names']),
        ]);
    }

    /**
     * Las decisiones saneadas se escriben UNA vez en un archivo de esta importación (ver
     * EquivalenciasResolver::ruta_del_archivo_de_decisiones(), que explica el nombre y quién lo
     * borra) y a cada lote le llega solo la ruta. Antes viajaban copiadas en cada
     * ProcessArticleChunk: con 3000 decisiones y lotes de 50 filas, un Excel de 5000 filas
     * encolaba cien copias. Va después de crear_import_history(): el nombre lleva su id.
     *
     * Si no se puede escribir, los lotes siguen llevando el array: pesa más que las decisiones del
     * usuario se apliquen que el tamaño de la cola.
     *
     * @return void
     */
    protected function guardar_equivalencias_en_archivo()
    {
        if (!is_array($this->equivalencias) || count($this->equivalencias) === 0) {
            return;
        }

        $ruta = EquivalenciasResolver::ruta_del_archivo_de_decisiones($this->archivo_excel, $this->import_history->id);

        if (EquivalenciasResolver::guardar_archivo_de_decisiones($ruta, $this->equivalencias)) {
            Log::info('InitExcelImport: decisiones sobre nombres parecidos guardadas para los lotes', [
                'archivo'    => $ruta,
                'decisiones' => count($this->equivalencias),
            ]);

            $this->equivalencias = $ruta;
        }
    }

    /**
     * Opciones de lectura del Excel que viajan a cada lote (misión importacion-formula-precio).
     * Van juntas en un array para no sumar un parámetro posicional por cada opción nueva en
     * ProcessArticleChunk y ArticleImport.
     *
     * @return array{descuentos_negativos_descuentan: bool, barras_repetidas_por_codigo_de_proveedor: bool, archivo_de_barras_a_omitir: string|null}
     */
    protected function opciones_de_lectura()
    {
        return [
            'descuentos_negativos_descuentan'          => (bool) ($this->descuentos_negativos_descuentan ?? false),
            'barras_repetidas_por_codigo_de_proveedor' => (bool) ($this->barras_repetidas_por_codigo_de_proveedor ?? false),
            'archivo_de_barras_a_omitir'               => $this->archivo_de_barras_a_omitir ?? null,
        ];
    }

    /**
     * Con la opción «identificar por código de proveedor cuando el código de barras se repite»,
     * recorre el CSV completo (todas las filas que se importan, no un lote) y escribe al lado el
     * mapa de las filas que no cargan el código de barras (ver CodigosDeBarraRepetidos).
     *
     * Se calcula sobre el archivo entero porque los repetidos pueden caer en lotes distintos, y
     * cada lote solo ve sus filas. Como con las equivalencias, a cada lote le llega la ruta y no
     * el mapa: no se encola una copia por lote.
     *
     * Si no se puede escribir, la importación sigue sin la opción (identifica por código de
     * barras, como siempre) y queda en el log.
     *
     * @return void
     */
    protected function guardar_codigos_de_barra_a_omitir()
    {
        $this->archivo_de_barras_a_omitir = null;

        if (
            !($this->barras_repetidas_por_codigo_de_proveedor ?? false)
            || ImportHelper::isIgnoredColumn('codigo_de_barras', $this->columns)
            || ImportHelper::isIgnoredColumn('codigo_de_proveedor', $this->columns)
        ) {
            return;
        }

        $handle = @fopen($this->csv_full_path, 'r');
        if ($handle === false) {
            Log::warning('InitExcelImport: no se pudo abrir el CSV para los códigos de barras repetidos', [
                'csv' => $this->csv_full_path,
            ]);
            return;
        }

        // Mismo BOM y mismo escape vacío que escribir_claves_del_archivo().
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $repetidos = new CodigosDeBarraRepetidos();
        $fila = 0;

        while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            $fila++;

            if ($fila < (int) $this->start_row || $fila > (int) $this->finish_row) {
                continue;
            }

            $repetidos->agregar(
                ImportHelper::getColumnValue($row, 'codigo_de_barras', $this->columns),
                ImportHelper::getColumnValue($row, 'codigo_de_proveedor', $this->columns)
            );
        }

        fclose($handle);

        $ruta = $this->csv_full_path . '.barras_a_omitir';

        if (@file_put_contents($ruta, serialize($repetidos->mapa_de_omision())) === false) {
            Log::warning('InitExcelImport: no se pudo escribir el archivo de códigos de barras a omitir', [
                'ruta' => $ruta,
            ]);
            return;
        }

        $this->archivo_de_barras_a_omitir = $ruta;
    }

    function armar_jobs_de_chunks()
    {
        $this->chunk_number = 1;

        while ($this->start <= $this->finish_row) {
            $this->end = min($this->start + $this->chunkSize - 1, $this->finish_row);

            Log::info("Se mandó chunk desde {$this->start} hasta {$this->end}");

            $this->jobs[] = new ProcessArticleChunk(
                $this->csv_full_path,
                $this->columns,
                $this->blank_flags,
                $this->create_and_edit,
                $this->start,
                $this->end,
                $this->provider_id,
                $this->user->id,
                $this->auth_user_id,
                $this->import_status->id,
                $this->import_history->id,
                $this->chunk_number,
                $this->chunk_offsets[$this->start] ?? null,
                
                $this->actualizar_articulos_de_otro_proveedor,
                $this->actualizar_proveedor,
                $this->permitir_provider_code_repetido,
                $this->permitir_provider_code_repetido_en_multi_providers,
                $this->actualizar_por_provider_code,
                $this->interpretacion_punto,
                $this->filas_repetidas_del_archivo,
                $this->precios_incluyen_iva,
                $this->desempatar_por_nombre,
                $this->equivalencias,
                $this->opciones_de_lectura(),
                $this->update_other_provider_by_provider_code,
                $this->update_other_provider_by_identification
            );

            $this->chunk_number++;
            $this->start = $this->end + 1;
        }
    }

    function crear_import_status()
    {
        $this->import_status = ImportStatus::create([
            'user_id' => $this->user->id,
            'total_chunks' => $this->total_chunks,
            'processed_chunks' => 0,
            'articles_match' => 0,
            'created_models' => 0,
            'updated_models' => 0,
            'status' => 'pendiente',
            'provider_id' => $this->provider_id,
        ]);

        /*
         * Registro visible del proceso (misión procesos-en-segundo-plano, 18/9/2026): la fila que
         * la SPA muestra en la píldora de arriba a la derecha y en el modal de procesos.
         *
         * Nace en `pendiente` y no en `en_proceso` porque acá solo se ENCOLAN los lotes: hasta que
         * un worker levante el primero, nadie está trabajando en esta importación (en el shared
         * hosting eso puede tardar minutos). El primer chunk la pasa a `en_proceso`.
         *
         * El id de esta fila no viaja por los jobs a propósito: cada chunk la recupera con
         * `BackgroundProcessHelper::por_referencia($import_status)`, que es lo que permite que un
         * job encolado antes de este cambio (sin la fila) siga corriendo igual. Y el helper nunca
         * tira: si el registro falla, el usuario pierde una barrita, no la importación.
         */
        BackgroundProcessHelper::iniciar($this->user->id, 'importacion_articulos', 'Importación de artículos', [
            'auth_user_id' => $this->auth_user_id,
            'referencia'   => $this->import_status,
            'total'        => $this->total_chunks,
            'unidad'       => 'lotes',
            'status'       => 'pendiente',
            'etapa'        => 'En espera del procesador',
            'detalle'      => $this->armar_detalle_del_proceso(),
        ]);
    }

    /**
     * Texto corto que acompaña al título en la píldora y en el modal de procesos:
     * "Proveedor Bulonera · 4.500 filas", o solo "4.500 filas" si la importación no eligió
     * proveedor. Las filas son las del rango pedido (finish_row - start_row + 1), que a esta
     * altura ya está recortado al tamaño real del archivo.
     *
     * Nunca tira: es presentación, y una excepción acá tumbaría la importación entera antes de
     * arrancar por un nombre de proveedor que no se pudo leer.
     *
     * @return string|null
     */
    protected function armar_detalle_del_proceso()
    {
        try {
            $partes = [];

            /*
             * provider_id llega crudo del request: puede ser un id, null, '' o el string 'null'
             * (el mismo caso que ya contempla crear_import_history()). Solo se busca el nombre
             * cuando es un entero positivo.
             */
            if (is_numeric($this->provider_id) && (int) $this->provider_id > 0) {
                $provider = Provider::find((int) $this->provider_id);

                if (!is_null($provider) && trim((string) $provider->name) !== '') {
                    $partes[] = 'Proveedor ' . trim((string) $provider->name);
                }
            }

            $filas = max(1, (int) $this->finish_row - (int) $this->start_row + 1);

            $partes[] = $filas === 1
                ? '1 fila'
                : number_format($filas, 0, ',', '.') . ' filas';

            return implode(' · ', $partes);
        } catch (\Throwable $e) {
            Log::warning('InitExcelImport: no se pudo armar el detalle del proceso en segundo plano.', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    function crear_import_history()
    {
        $this->import_history = ImportHistory::create([
            'created_models'        => 0,
            'updated_models'        => 0,
            'articles_match'        => 0,
            'status'                => 'en_preparacion',
            'operacion_a_realizar'  => $this->create_and_edit ? 'Crear y actualizar' : 'Solo actualizar',
            // 'no_actualizar_otro_proveedor' => (bool) $this->actualizar_articulos_de_otro_proveedor,
            'user_id'               => $this->user ? $this->user->id : null,
            'employee_id'           => $this->auth_user_id,
            'origen'                => $this->origen,
            'model_name'            => 'article',
            'provider_id'           => $this->provider_id && $this->provider_id !== 'null' ? (int) $this->provider_id : null,
            'columnas'              => json_encode(ArticleImportHelper::convertirPosicionesAColumnas($this->columns), JSON_PRETTY_PRINT),
            'excel_url'             => $this->archivo_excel_path,
            'registrar_art_cre'     => $this->registrar_art_cre,
            'registrar_art_act'     => $this->registrar_art_act,
            // 'permitir_provider_code_repetido'    => $this->permitir_provider_code_repetido,
            'total_chunks'          => $this->total_chunks,
            'processed_chunks'      => 0,
            'operaciones'           => json_encode($this->get_operaciones()),
            /* Link al ImportStatus para que el watchdog pueda marcar ambos si el import queda colgado. */
            'import_status_id'      => $this->import_status->id,
        ]);
    }

    function get_operaciones() {

        return [
            [
                'name'  => 'Operaciones',
                'value' => (bool)$this->create_and_edit ? 'Crear y actualizar' : 'Solo actualizar',
            ],
            [
                'name'  => 'Fila inicio',
                'value' => $this->start_row,
            ],
            [
                'name'  => 'Fila fin',
                'value' => $this->finish_row,
            ],
            [
                'name'  => 'Permitir codigos de proveedor repetidos',
                'value' => $this->permitir_provider_code_repetido ? 'Si' : 'No',
            ],
            [
                'name'  => 'Permitir codigos de proveedor repetidos en multiples proveedores',
                'value' => $this->permitir_provider_code_repetido_en_multi_providers ? 'Si' : 'No',
            ],
            [
                'name'  => 'Actualizar articulos de otro proveedor',
                'value' => $this->actualizar_articulos_de_otro_proveedor ? 'Si' : 'No',
            ],
            [
                'name'  => 'Actualizar por codigos de proveedor',
                'value' => $this->actualizar_por_provider_code ? 'Si' : 'No',
            ],
            [
                'name'  => 'Actualizar proveedor',
                'value' => $this->actualizar_proveedor ? 'Si' : 'No',
            ],
            [
                /*
                 * Deja registrado con qué modo se importó (grupo 239, prompt 04), para poder
                 * responder si un cliente reclama por un costo raro dentro de unos meses.
                 */
                'name'  => 'Interpretacion del punto',
                'value' => $this->interpretacion_punto,
            ],
            [
                /*
                 * Deja registrado con qué criterio se resolvieron las filas repetidas del
                 * propio archivo (prompt 04, grupo 265), separado del criterio "repetido
                 * contra la base" (permitir_provider_code_repetido, arriba). Se persiste
                 * dentro del JSON de 'operaciones' que ya existe: no se agrega columna
                 * nueva a import_histories. build_import_options_for_notification() lo
                 * toma de acá automáticamente para mostrarlo en el historial.
                 */
                'name'  => 'Filas repetidas del archivo',
                'value' => $this->filas_repetidas_del_archivo,
            ],
            [
                /*
                 * Deja registrado si se pidió desempatar por nombre los artículos que
                 * comparten provider_code (misión 9/9/2026). Mismo motivo que las dos de
                 * arriba: dentro de unos meses, cuando alguien pregunte por qué un artículo
                 * quedó con el precio del pack, esto es lo que responde con qué opciones se
                 * corrió esa importación. Va dentro del JSON de 'operaciones' que ya existe;
                 * no se agrega columna nueva a import_histories.
                 */
                'name'  => 'Desempatar por nombre',
                'value' => $this->desempatar_por_nombre ? 'Si' : 'No',
            ],
            [
                // Misión importacion-formula-precio: con qué lectura de descuentos y de códigos
                // de barras repetidos se corrió la importación.
                'name'  => 'Descuentos negativos descuentan',
                'value' => ($this->descuentos_negativos_descuentan ?? false) ? 'Si' : 'No',
            ],
            [
                'name'  => 'Código de barras repetido: identificar por código de proveedor',
                'value' => ($this->barras_repetidas_por_codigo_de_proveedor ?? false) ? 'Si' : 'No',
            ],
        ];
    }
}
