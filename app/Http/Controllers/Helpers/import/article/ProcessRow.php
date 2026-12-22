<?php

namespace App\Http\Controllers\Helpers\import\article;

use App\Http\Controllers\CommonLaravel\Helpers\ImportHelper;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\CatalogoPorListaHelper;
use App\Http\Controllers\Helpers\CriterioDePrecioHelper;
use App\Http\Controllers\Helpers\LocalImportHelper;
use App\Http\Controllers\Helpers\PriceTypeHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Http\Controllers\Helpers\article\ArticleProviderDiscountHelper;
use App\Http\Controllers\Helpers\category\SetPriceTypesHelper;
use App\Http\Controllers\Helpers\import\article\ArticleIndexCache;
use App\Http\Controllers\Helpers\import\article\ImportChangeRecorder;
use App\Http\Controllers\Helpers\import\relaciones\EquivalenciasResolver;
use App\Http\Controllers\Helpers\import\relaciones\RelacionesParecidasDetector;
use App\Models\Address;
use App\Models\Article;
use App\Models\ArticleDiscount;
use App\Models\ArticlePropertyType;
use App\Models\ArticlePropertyValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ImportHistory;
use App\Models\Iva;
use App\Models\PriceType;
use App\Models\Provider;
use App\Models\SubCategory;
use App\Models\UnidadMedida;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProcessRow {

    /**
     * Alícuota con la que se descompone el costo importado cuando no hay ninguna otra pista: ni la
     * columna del Excel, ni el `iva_id` del artículo existente.
     *
     * Es 21% (`ivas.id = 2`), el mismo default que ya devuelve `get_iva_id()` cuando la celda viene
     * vacía y el que documenta `LocalImportHelper::getIvaId()`. Decisión de Lucas del 20/8/2026,
     * que confirma la convención que el sistema ya tenía.
     */
    const IVA_ID_POR_DEFECTO = 2;

    /**
     * Prefijo de la columna "visible en la tienda para la lista X" (misión catalogo-por-lista-tienda,
     * 5/10/2026): `visible_en_tienda_<nombre de la lista normalizado>`, con el MISMO normalizado
     * que `%_`, `$_final_` y `setear_precio_final_` (get_price_type_row_name(): minúsculas y
     * espacios a `_`). Es el contrato con empresa-spa (ai-excel-import arma la columna así).
     *
     * @var string
     */
    const PREFIJO_COLUMNA_VISIBLE_EN_TIENDA = 'visible_en_tienda_';

    protected $columns;
    protected $user;
    protected $ct;
    protected $provider_id;

    /**
     * Modo elegido por el usuario para interpretar el punto en columnas numéricas
     * ambiguas (grupo 239, prompt 04): 'auto' | 'siempre_miles' | 'siempre_decimal'.
     * Solo afecta al caso "solo punto, sin coma" dentro de ImportHelper::parseNumericValue().
     */
    protected $interpretacion_punto = 'auto';

    /**
     * Misión `desempate-por-nombre-codigo-repetido` (9/9/2026). Cuando el escalón
     * provider_code deja MÁS DE UN artículo (el proveedor usa el mismo código para el
     * producto suelto y para su pack), se filtra por nombre para quedarse con el que
     * corresponde a esta fila. Default false = comportamiento de siempre.
     *
     * @var bool
     */
    protected $desempatar_por_nombre = false;

    /**
     * Misión `historial-precios-proveedor`: bandera PROPIA del escalón provider_code de la
     * cascada (cruzar con artículos de otros proveedores por código de proveedor). null =
     * vale lo mismo que `actualizar_articulos_de_otro_proveedor` (clásico, AdminSync, prueba,
     * SPA vieja, jobs ya encolados: idéntico a antes). Sólo el importador de 4 pasos la manda.
     *
     * @var bool|null
     */
    protected $update_other_provider_by_provider_code = null;

    /**
     * Misión `historial-precios-proveedor` (ADENDA 1): bandera propia del cruce por IDENTIFICACIÓN
     * (número interno, código de barras, SKU o nombre) con artículos de otros proveedores: la que mira
     * omitir_por_pertencer_a_otro_proveedor(). null = vale lo mismo que
     * `actualizar_articulos_de_otro_proveedor` (clásico, AdminSync, prueba, SPA vieja, jobs encolados).
     * El cruce por código de proveedor sigue gobernado por `update_other_provider_by_provider_code`.
     *
     * @var bool|null
     */
    protected $update_other_provider_by_identification = null;

    /**
     * Misión importacion-formula-precio (20/11/2026): opciones de lectura del Excel.
     *  - descuentos_negativos_descuentan (bool): «-25» descuenta 25 % y «5» suma 5 %.
     *  - barras_repetidas_por_codigo_de_proveedor (bool): ver CodigosDeBarraRepetidos.
     *  - archivo_de_barras_a_omitir (string|null): mapa calculado por InitExcelImport.
     * @var array
     */
    protected $opciones_de_lectura = [];

    /**
     * Mapa [código de barras => [código de proveedor => true]] de las filas que se identifican
     * por código de proveedor y no cargan el código de barras. null = todavía no se leyó.
     * @var array|null
     */
    protected $barras_a_omitir = null;

    /**
     * Código de barras que la opción de barras repetidas le sacó a la fila actual (null si no le
     * sacó nada). Se resetea por fila. Ver procesar(): si el código de proveedor no encuentra
     * ningún artículo, se busca uno que ya existiera con este código de barras.
     * @var string|null
     */
    protected $bar_code_omitido = null;

    /**
     * Ids de artículos existentes que ya tomó una fila por ese camino en este lote: dos filas del
     * mismo grupo repetido no pueden caer sobre el mismo artículo (se pisarían entre sí, que es
     * justo lo que la opción evita). Entre lotes lo cuida el código de proveedor que la primera
     * fila le dejó escrito al artículo.
     * @var array<int, bool>
     */
    protected $existentes_tomados_por_barras = [];

    /**
     * Ya se registró, en este chunk, el aviso de "pediste desempatar por nombre pero la
     * columna de nombre no está mapeada". Ver registrar_desempate_sin_resolver().
     *
     * @var bool
     */
    protected $aviso_desempate_sin_columna_de_nombre = false;

    protected $articles_match = 0;
    protected $articulos_repetidos = 0;

    protected $articles_repetidos = 0;

    /** Cantidad de filas salteadas por matchear de forma ambigua (bar_code/sku/provider_code repetidos). */
    protected $filas_ambiguas = 0;

    /** Cantidad de identificadores (bar_code/sku/provider_code/id) descartados por ser placeholders (ej. "-", "S/N"). */
    protected $identificadores_descartados = 0;

    /**
     * Conflictos detectados en este chunk (ambiguos, placeholders descartados y filas sin
     * identificador), unificados en un solo formato para persistirse en `import_conflicts`
     * al cerrar el lote (ActualizarBBDD::persistir_conflictos(), prompt 02 del grupo 229).
     * Cada entrada: ['fila' => int, 'tipo' => string, 'campo' => ?string, 'valor' => ?string,
     * 'article_ids' => ?array, 'nombre_excel' => ?string].
     */
    protected $conflictos = [];

    /**
     * Número de fila DEL EXCEL de la fila que se está procesando (absoluto sobre
     * todo el archivo, no relativo al chunk): el mismo número que el usuario ve
     * en su planilla y en el paso 3 del asistente ("Filas en el Excel"). Lo fija
     * procesar() en cada fila (ver ahí).
     *
     * Hasta el 4/10/2026 era el "índice de fila de datos" (fila de Excel − 1,
     * pensado para un encabezado en la fila 1) y además no contaba las filas
     * vacías que ArticleImport saltea: con el encabezado en la fila 7 el modal
     * de resultado decía "La fila 8 fue sobrescrita por la fila 15" para las
     * filas 9 y 16 del Excel (misión fila-sobrescrita-corrida).
     *
     * Antes de esto (grupo 294, incidente Servian) arrancaba siempre en 0 y
     * quedaba relativo AL CHUNK: cada ProcessRow es una instancia nueva por
     * chunk (ver ArticleImport::__construct()), asi que la primera fila de
     * CUALQUIER chunk se reportaba como "fila 1" en los conflictos, sin
     * importar que en realidad fuera, por ejemplo, la fila de datos 41 del
     * archivo. El usuario tiene que poder ubicar la fila real en su archivo
     * (es el proposito completo de ImportConflict), asi que el constructor lo
     * inicializa segun donde arranca este chunk (ver 'fila_inicial' abajo).
     */
    protected $fila_actual = 0;

    /**
     * Escalon de la cadena de identificacion (esta_repetido()) que detecto que esta
     * fila ya estaba en el Excel: 'id'|'bar_code'|'sku'|'provider_code'|'name'|null.
     * Lo setea esta_repetido() inmediatamente antes de cada `return true`, y queda
     * disponible para el llamador de ya_estaba_en_el_excel(). Se resetea a null al
     * inicio de cada fila (ver procesar()) para que una fila sin repeticion no
     * arrastre el valor de la fila anterior (prompt 03, grupo 265).
     *
     * @var string|null
     */
    protected $escalon_repeticion = null;

    /**
     * Decisión del usuario para filas repetidas DENTRO del propio archivo (prompt 04,
     * grupo 265): 'ultima_gana' (default, comportamiento histórico: la última fila
     * prevalece y se reporta la sobrescritura) | 'productos_distintos' (cada fila
     * repetida se procesa por su cuenta, como si no hubiera repetición).
     *
     * Solo tiene efecto cuando el escalón que detectó la repetición
     * ($escalon_repeticion) es 'provider_code': id/bar_code/sku no pueden repetirse
     * legítimamente dentro de un mismo Excel (regla de jerarquía del prompt 02) y
     * siempre se resuelven con 'ultima_gana', sin importar este valor.
     *
     * @var string
     */
    protected $filas_repetidas_del_archivo = 'ultima_gana';

    /**
     * Conteo por resultado de la fila. Cada fila procesada incrementa EXACTAMENTE UN
     * bucket: la suma de todos tiene que dar el total de filas procesadas del chunk.
     *
     * Los primeros cinco son los escalones de la cadena de identificacion (la fila
     * matcheo contra un articulo existente por esa via).
     */
    protected $conteo_matching = [
        'id'                       => 0,
        'bar_code'                 => 0,
        'sku'                      => 0,
        'provider_code'            => 0,
        'name'                     => 0,

        /* No matcheo por ninguna via: se encola para crear. */
        'creado_nuevo'             => 0,
        /* No matcheo y create_and_edit = false: no se crea ni se actualiza nada. */
        'sin_match_no_creado'      => 0,

        /* Salidas tempranas por repeticion DENTRO del mismo Excel (no llegan a find_with_index). */
        'variante_de_fila_previa'  => 0,
        'merge_fila_repetida'      => 0,
        'fila_repetida_en_excel'   => 0,

        /* Salteadas a proposito. */
        'bloqueado_otro_proveedor' => 0,
        'ambiguo'                  => 0,

        /* Red de seguridad: fila que salio por un camino no contemplado. Tiene que dar 0. */
        'sin_clasificar'           => 0,
    ];

    /** @var string|null Bucket ya asignado a la fila que se esta procesando. */
    protected $bucket_fila_actual = null;

    /** @var int Filas que entraron a procesar() en este chunk. */
    protected $filas_contadas = 0;

    /** @var bool Hay una fila abierta pendiente de cerrar. */
    protected $fila_abierta = false;
    protected $articulosParaActualizar = [];
    protected $articulosParaCrear = [];
    protected $price_types = [];
    protected $property_types = [];
    protected $unidad_medidas = [];
    protected $se_importaron_price_types = false;

    /**
     * El precio de esta fila vino de la columna `$_final_<lista>` de la lista «Precio final», y si la
     * fila dice «Setear: Sí» (misión prueba-listas-siempre, 3/11/2026). Ver
     * sacar_precio_de_la_lista_si_no_cambio().
     *
     * @var array|null  ['fijado' => bool], o null si el precio de la fila vino de otro lado.
     */
    protected $precio_de_la_lista_precio_final = null;

    /**
     * Si el mapeo trae alguna columna de PRECIO de lista (`%_<lista>`, `$_final_<lista>` o
     * `setear_precio_final_<lista>`).
     *
     * Hasta la misión catalogo-por-lista-tienda (5/10/2026) era lo mismo que
     * $se_importaron_price_types. Desde entonces aquél se prende TAMBIÉN con una columna
     * `visible_en_tienda_<lista>` (sin eso, un Excel que solo trae esa columna nunca llegaría a
     * los artículos que ya existen), y éste sigue mirando solo las de precio.
     *
     * 🔴 No unificarlos: este es el que decide la marca `sin_datos_de_lista_en_el_excel` de
     * add_price_type_data(). Si un Excel que solo habla de la tienda contara como "habla de
     * precios", a los artículos que crea se les propagaría el `setear_precio_final` de la lista y
     * el precio de esa lista quedaría CONGELADO (el defecto medido el 24/8/2026, ver ahí).
     *
     * @var bool
     */
    protected $se_importaron_precios_de_listas = false;

    /**
     * Resolución de las cuatro relaciones de la fila (proveedor, categoría, subcategoría y marca)
     * con las decisiones del usuario sobre nombres parecidos y las equivalencias recordadas del
     * comercio (misión importacion-relaciones-parecidas, 8/10/2026). Tiene los índices en memoria
     * de los modelos existentes: reemplaza a los viejos $brand_cache / $category_cache /
     * $sub_category_cache, que se quedaban con la ÚLTIMA de dos con la misma clave.
     *
     * Las equivalencias recordadas se aplican SIEMPRE, también en los caminos que no mandan
     * decisiones (AdminSync, import clásico): son decisiones que el comercio ya tomó.
     *
     * @var EquivalenciasResolver
     */
    protected $equivalencias;

    /**
     * Proveedores del comercio cargados en el índice de $equivalencias (una vez por lote).
     *
     * @var array [id => Provider]
     */
    protected $proveedores_por_id = null;

    /**
     * Proveedores ya resueltos en este chunk, por provider_id (mision 44). Solo se usa
     * para saber si el proveedor tiene margen de ganancia cargado, que es una de las
     * tres condiciones del criterio de precio.
     *
     * Existe para no hacer una query por fila: find_with_index() trae la relacion
     * 'providers' (la de muchos a muchos, y solo con el id), no 'provider', asi que
     * leer $articulo_ya_creado->provider dispararia un SELECT en cada fila del Excel.
     * El valor null (proveedor inexistente) tambien se cachea, por eso se pregunta con
     * array_key_exists y no con isset.
     *
     * @var array [provider_id => Provider|null]
     */
    protected $provider_cache_criterio = [];

    /**
     * Margen, precio y costo con los que va a quedar cada articulo despues de aplicar las
     * filas de este chunk que ya se procesaron (mision 44), indexado por article_id.
     *
     * Existe porque dos filas del mismo Excel pueden apuntar al mismo articulo y el
     * criterio de precio tiene que verlas como una sola: la segunda fila relee el articulo
     * de la BASE (merge_fila_duplicada() hace Article::find()), que a esa altura todavia no
     * tiene lo que encolo la primera. Sin esto, una fila con margen y otra con precio sobre
     * el mismo articulo pasaban las dos, el merge por id de ActualizarBBDD fusionaba las
     * claves y se escribian las dos columnas.
     *
     * @var array [article_id => ['percentage_gain' => mixed, 'price' => mixed, 'cost' => mixed]]
     */
    protected $criterio_pendiente_por_articulo = [];

    protected $iva_cache = [];
    protected $article_index = [];

    protected $observations = [];
    protected $inicio = '';
    protected $fin = '';
    protected $taken_slugs = [];
    protected $slug_next_index = [];

    /**
     * Slug generado en este lote para cada artículo EXISTENTE que se renombró
     * (article_id => slug). Si el mismo artículo vuelve a aparecer más abajo en el lote
     * (fila repetida, "última fila gana"), el slug anterior se libera antes de generar el
     * nuevo: si no, dos filas con el mismo nombre nuevo le dejarían "x-1" en vez de "x".
     *
     * @var array
     */
    protected $slugs_asignados_en_chunk = [];

    protected $provider_relations_buffer = []; // [article_id][provider_id] => pivot_data

    /**
     * Buffer paralelo a $provider_relations_buffer (mismo molde): ofertas de OTROS
     * proveedores que la importación descarta o saltea sin tocar el pivot con ellas.
     * No decide nada del importador; ArticleImport::guardar_articulos() lo vacía al
     * histórico de precios ofertados (misión sugerencias de compra).
     * [article_id][provider_id] => ['provider_code'=>..., 'cost'=>..., 'origen'=>'importacion'] — última fila gana
     * @var array
     */
    protected $ofertas_de_precio_buffer = [];

    /**
     * Misión `historial-precios-proveedor` (rondas 2 y 3): memo [article_id => cost_in_dollars (0|1)] de la
     * moneda de los artículos que no están a mano como modelo (sólo el camino "bloqueado por código de
     * proveedor en otro proveedor") cuando el Excel no trae columna de moneda. Se llena con UNA consulta
     * por chunk (resolver_monedas_pendientes_del_buffer()), nunca con una por fila.
     *
     * @var array
     */
    protected $moneda_de_articulos_memo = [];

    /**
     * Cache en memoria de los descuentos estándar (ProviderDiscount) de cada proveedor,
     * indexado por provider_id, para no repetir la consulta fila a fila del Excel.
     * Se llena de forma perezosa en get_provider_standard_discount_percentages().
     */
    protected $provider_standard_discounts_cache = [];

    /**
     * Mision `descuentos-proveedor-en-import` (5/9/2026): preferencia
     * `users.aplicar_descuentos_proveedor_al_asignar` del comercio, resuelta una sola vez por
     * chunk. Null = todavia no se consulto.
     *
     * Se memoiza por el mismo motivo que $provider_standard_discounts_cache: se pregunta en CADA
     * fila del Excel, y si el que importa es un empleado la resolucion al usuario dueño es un
     * User::find() — uno por fila sobre un archivo de 20.000 filas.
     *
     * @var bool|null
     */
    protected $debe_aplicar_descuentos_al_asignar = null;

    /**
     * Mision `descuentos-proveedor-en-import` (5/9/2026): por cada proveedor en juego, el set de
     * `article_id` que YA tienen algun descuento tagueado a el, como [article_id => true].
     *
     * Se llena de forma perezosa, una consulta por proveedor y por chunk, en
     * get_articulos_con_tagueados_del_proveedor(). Ver ahi por que no puede ser una query por fila.
     *
     * @var array [provider_id => [article_id => true]]
     */
    protected $articulos_con_tagueados_por_proveedor = [];

    /**
     * Prompt 310: flag "permitir valores en blanco" configurado por columna mapeada.
     * Mapa columna_del_import (misma clave que $this->columns, ej. 'costo', 'descuentos')
     * => bool. Default (columna ausente del mapa) = false: celda vacía NO pisa el valor
     * actual del artículo. Con el flag en true, celda vacía sobrescribe con blanco/cero.
     */
    protected $blank_flags = [];

    /**
     * Prompt 310: claves de $data (prop_key, ej. 'cost', 'stock_min') detectadas en la fila
     * actual como "forzar blanco/cero" porque la celda vino vacía y el flag de esa columna
     * está en true. Se resetea al inicio de cada fila (ver procesar(), justo antes del loop
     * de props_to_add) y lo consume get_modified_fields() para no omitir el campo pese a
     * venir null.
     */
    protected $forced_blank_props = [];

    /**
     * Prompt 514: hook preparado (sin fuente en la UI aún, ver comentario en el constructor) para
     * el mismo criterio "precios incluyen IVA" de la compra manual. Default false = comportamiento
     * idéntico al de siempre (no se toca ningún costo).
     */
    protected $precios_incluyen_iva = false;


    /**
     * Identificadores unicos (bar_code/sku) asignados por herencia de escalones
     * superiores durante este chunk (regla de Lucas, 30/7/2026, prompt 08 grupo 265;
     * ver procesar_articulo_ya_creado()). ['bar_code' => ['7799100' => 41], ...] --
     * valor normalizado => id (o fake_id) del articulo al que se le asigno.
     *
     * Red de seguridad extra sobre el invariante de unicidad, no la unica defensa:
     * dos filas que traen el MISMO bar_code/sku *literal* ya se detectan y mergean
     * antes de llegar aca (esta_repetido(), prompt 02/03). Esto cubre el hueco que
     * esa comparacion por igualdad estricta (===) deja: dos valores que DIFIEREN en
     * su forma cruda pero normalizan igual (espacios, "0123" vs 123 numerico, etc.)
     * -- normalize_value_for_comparison() los compara donde esta_repetido() no lo
     * haria. ArticleIndexCache tampoco lo ve: son UPDATEs, no ArticleIndexCache::add().
     *
     * @var array
     */
    protected $identificadores_asignados_en_chunk = ['bar_code' => [], 'sku' => []];


    /**
     * Constructor: recibe los datos necesarios para procesar las filas
     */
    function __construct($data) {
        $this->columns                  = $data['columns'];
        $this->user                     = $data['user'];
        $this->ct                       = $data['ct'];
        $this->provider_id              = $data['provider_id'];
        $this->create_and_edit          = $data['create_and_edit'];
        
        $this->actualizar_articulos_de_otro_proveedor               = $data['actualizar_articulos_de_otro_proveedor'];
        $this->actualizar_proveedor                                 = $data['actualizar_proveedor'];
        $this->permitir_provider_code_repetido                      = $data['permitir_provider_code_repetido'];
        $this->permitir_provider_code_repetido_en_multi_providers   = $data['permitir_provider_code_repetido_en_multi_providers'];
        $this->actualizar_por_provider_code                         = $data['actualizar_por_provider_code'];

        /*
         * Modo elegido por el usuario para interpretar el punto en columnas numéricas
         * ambiguas (grupo 239, prompt 04). Default 'auto' si no llega, para no romper
         * llamadores viejos (no debería pasar, ArticleImport ya lo manda siempre).
         */
        $this->interpretacion_punto = $data['interpretacion_punto'] ?? 'auto';

        /*
         * Desempate por nombre cuando el provider_code matchea más de un artículo
         * (misión `desempate-por-nombre-codigo-repetido`, 9/9/2026). Default false si
         * no llega la clave, para no cambiarle el resultado a ningún llamador viejo.
         *
         * filter_var y no cast a (bool): `(bool) 'false'` en PHP da TRUE, así que un
         * cliente que mandara el string "false" activaría justo lo que no pidió. Mismo
         * criterio que `precios_incluyen_iva`.
         */
        $this->desempatar_por_nombre = filter_var(
            isset($data['desempatar_por_nombre']) ? $data['desempatar_por_nombre'] : false,
            FILTER_VALIDATE_BOOLEAN
        );

        // Misión historial-precios-proveedor: bandera propia del cruce por código de proveedor (null = la principal).
        $this->update_other_provider_by_provider_code = (isset($data['update_other_provider_by_provider_code']) && $data['update_other_provider_by_provider_code'] !== null)
            ? (bool) $data['update_other_provider_by_provider_code']
            : null;

        // Misión historial-precios-proveedor (ADENDA 1): bandera propia del cruce por identificación (null = la principal).
        $this->update_other_provider_by_identification = (isset($data['update_other_provider_by_identification']) && $data['update_other_provider_by_identification'] !== null)
            ? (bool) $data['update_other_provider_by_identification']
            : null;

        // Misión importacion-formula-precio: opciones de lectura del Excel (ver la propiedad).
        $this->opciones_de_lectura = isset($data['opciones_de_lectura']) && is_array($data['opciones_de_lectura'])
            ? $data['opciones_de_lectura']
            : [];

        /*
         * Decisión para filas repetidas dentro del propio archivo (prompt 04, grupo
         * 265). Default 'ultima_gana' si no llega o llega un valor no reconocido: la
         * validación "fuerte" contra los dos valores permitidos ya la hizo
         * InitExcelImport antes de llegar acá, pero se vuelve a defender el default
         * por si algún llamador (tests, futuros callers) instancia ProcessRow directo.
         */
        $this->filas_repetidas_del_archivo = (
            isset($data['filas_repetidas_del_archivo'])
            && $data['filas_repetidas_del_archivo'] === 'productos_distintos'
        ) ? 'productos_distintos' : 'ultima_gana';

        $this->import_history_id = $data['import_history_id'] ?? null;
        $this->import_uuid = $data['import_uuid'] ?? null;

        // Prompt 310: flags "permitir valores en blanco" por columna mapeada (default vacío = todas en false).
        $this->blank_flags = isset($data['blank_flags']) && is_array($data['blank_flags']) ? $data['blank_flags'] : [];

        /*
         * Misión `costo-bruto-por-condicion-fiscal` (20/8/2026): si los costos de la planilla vienen
         * con el IVA adentro. Lo declara la pantalla de importación, y es la ÚNICA fuente de esa
         * decisión: no hay fallback por condición fiscal de la cuenta ni por configuración.
         *
         * 🔴 Que no haya fallback es deliberado, y una versión anterior de esta misma misión lo tuvo
         * y salió mal: cuando el criterio se deduce de la cuenta en vez de declararse por carga, el
         * mismo número termina costeando distinto según por dónde entre —el ABM lo descomponía y el
         * import no—, y ninguna pantalla lo denuncia. Ahora las tres vías declaran: el ABM con el
         * input en el que se tipeó, la compra con `provider_orders.precios_incluyen_iva`, y el
         * import con esta clave.
         *
         * Viaja desde ArticleController::import() por el mismo carril que `blank_flags`:
         * InitExcelImport -> ProcessArticleChunk -> ArticleImport -> acá.
         *
         * Default false (= los costos de la planilla son netos), que es el comportamiento histórico
         * del import: una importación que hoy anda no cambia de resultado.
         */
        $this->precios_incluyen_iva = ArticlePricesHelper::el_costo_cargado_es_bruto(
            $this->user,
            $data['precios_incluyen_iva'] ?? false
        );

        /*
         * 'fila_inicial' (grupo 294, incidente Servian): numero de fila ABSOLUTO del
         * Excel donde arranca el chunk que va a procesar esta instancia (ver
         * ArticleImport::$start_row, que ya lo calcula bien por chunk -- ver
         * InitExcelImport::iniciar_procesamiento()).
         *
         * Arranca en la fila ANTERIOR a la primera del lote: ArticleImport le pasa a
         * procesar() la fila de Excel de cada fila, y para un llamador que no la pase
         * (los tests que usan ProcessRow suelto) el ++ de procesar() deja la primera
         * fila en fila_inicial. Antes restaba 2 y no 1, a proposito, para sostener la
         * convencion de "indice de fila de datos" que asertaban los tests de
         * tests/Import (fila de datos 1 = fila 2 de Excel). Esa convencion era el
         * defecto: el usuario lee "fila" como la fila de su planilla (4/10/2026, misión
         * fila-sobrescrita-corrida). Default 2 = encabezado en la fila 1.
         */
        $this->fila_actual = (int) ($data['fila_inicial'] ?? 2) - 1;

        $this->set_price_types();
        $this->set_addresses();
        $this->set_property_types();
        $this->set_unidad_medidas();
        $this->set_se_importaron_price_types();

        /*
         * Decisiones del paso 3 sobre nombres parecidos (misión importacion-relaciones-parecidas).
         * Clave OPCIONAL: AdminSync y el import clásico no la mandan, y sin ella todo resuelve como
         * antes (más las equivalencias recordadas y el arreglo de mayúsculas). El saneado —ids
         * ajenos o borrados, tipos de otra importación— lo hace el resolver.
         *
         * Llega la ruta del archivo de decisiones (o el array, en un job viejo) y se lee UNA vez,
         * acá: un ProcessRow por lote. Sin archivo, el lote sigue sin decisiones (y lo loguea).
         */
        $this->equivalencias = new EquivalenciasResolver(
            $this->user->id,
            EquivalenciasResolver::decisiones_del_lote(isset($data['equivalencias']) ? $data['equivalencias'] : []),
            EquivalenciasResolver::TIPOS_ARTICULOS
        );

        $this->set_brand_cache();
        $this->set_category_cache();
        $this->set_sub_category_cache();
        $this->set_iva_cache();
    }

    /**
     * Prompt 310: indica si la columna del import (misma clave que $this->columns, ej.
     * 'costo', 'descuentos') tiene habilitado "permitir valores en blanco".
     *
     * @param  string $column_key  Clave de la columna en el mapeo de importación.
     * @return bool                true si una celda vacía debe sobrescribir (borrar/cero) el
     *                               valor actual; false (default) si debe omitirse sin tocarlo.
     */
    protected function permite_valores_en_blanco(string $column_key): bool
    {
        return !empty($this->blank_flags[$column_key]);
    }

    public function set_taken_slugs(array $slugs): void
    {
        // set estilo "hash" para lookup O(1)
        $this->taken_slugs = [];
        foreach ($slugs as $s) {
            $this->taken_slugs[$s] = true;
        }
    }

    protected function unique_slug(string $name): string
    {
        $base = Str::slug($name);
        if ($base === '') {
            $base = 'articulo';
        }

        if (!isset($this->slug_next_index[$base])) {
            $this->slug_next_index[$base] = 1;
        }

        $slug = $base;

        if (isset($this->taken_slugs[$slug])) {
            $i = $this->slug_next_index[$base];
            do {
                $slug = $base . '-' . $i;
                $i++;
            } while (isset($this->taken_slugs[$slug]));
            $this->slug_next_index[$base] = $i;
        }

        $this->taken_slugs[$slug] = true;
        return $slug;
    }

    /**
     * Deja de considerar tomado un slug: el que tenía un artículo que se renombra en este
     * lote, o el que se le había generado a una entrada pendiente de crear cuyo nombre
     * cambió al fusionar otra fila. Ningún artículo va a quedar con ese slug, así que otra
     * fila del lote puede usarlo (y, sobre todo, el mismo artículo puede conservarlo si su
     * nombre nuevo da el mismo slug).
     *
     * @param  string $slug
     * @return void
     */
    protected function liberar_slug(string $slug): void
    {
        unset($this->taken_slugs[$slug]);
    }

    /**
     * Alícuotas de IVA por id, cacheadas para todo el proceso (misión
     * importacion-excel-motor-rapido, 24/9/2026): `ivas` es una tabla global de nueve filas y
     * el back-out de IVA la consultaba con un Iva::find() por cada fila con costo.
     *
     * Estático a propósito: el worker es un proceso largo y las alícuotas no cambian entre
     * lotes. Sólo se cachean las encontradas; un id inexistente se vuelve a consultar (nunca
     * pasa: el id sale de set_iva_cache() o de un Iva::create() de este mismo chunk).
     *
     * @var array [iva_id => Iva]
     */
    protected static $ivas_por_id = [];

    /**
     * Olvida las alícuotas cacheadas. Lo llama ProcessArticleChunk al arrancar cada lote: el
     * worker es un proceso largo, y si el dueño edita el porcentaje de una alícuota entre dos
     * importaciones, el lote siguiente no puede descomponer el IVA con el valor viejo. Cuesta
     * como mucho nueve consultas por lote. Chequeo 3 de la misión, 24/9/2026.
     *
     * @return void
     */
    public static function olvidar_alicuotas_cacheadas()
    {
        self::$ivas_por_id = [];
    }

    /**
     * @param  int|string $iva_id
     * @return \App\Models\Iva|null
     */
    protected static function iva_por_id($iva_id)
    {
        $clave = (int) $iva_id;

        if (!isset(self::$ivas_por_id[$clave])) {
            $iva = Iva::find($iva_id);

            if (is_null($iva)) {
                return null;
            }

            self::$ivas_por_id[$clave] = $iva;
        }

        return self::$ivas_por_id[$clave];
    }

    /**
     * El depósito $address_id del artículo con su pivot (amount, stock_min, stock_max), o null
     * si el artículo no tiene stock en ese depósito.
     *
     * Si la relación `addresses` ya está cargada (find_with_index() la trae siempre, y
     * procesar_articulo_ya_creado() hace loadMissing antes de llegar acá), se lee de ahí: es
     * la misma fila del pivot que devolvía la consulta por depósito, sin la consulta. Si no
     * está cargada (un Article armado en memoria como baseline de un merge), se consulta como
     * siempre: el resultado es el mismo en los dos caminos.
     *
     * @param  \App\Models\Article $article
     * @param  int                 $address_id
     * @return \App\Models\Address|null
     */
    protected function pivot_de_deposito($article, $address_id)
    {
        if ($article->relationLoaded('addresses')) {
            return $article->addresses->firstWhere('id', (int) $address_id);
        }

        return $article->addresses()->where('address_id', $address_id)->first();
    }

    public function set_article_index(array $article_index): void
    {
        $this->article_index = $article_index;
    }

    /**
     * Clave de cache de un nombre de relación. Es RelacionesParecidasDetector::clave_cache():
     * mb_strtolower (no strtolower, que no baja la Ñ ni las vocales con tilde en mayúscula y
     * duplicaba "CAÑERÍA" contra "cañería") y espacios internos colapsados.
     *
     * @param  mixed $value
     * @return string
     */
    protected function normalize_cache_key($value): string
    {
        return RelacionesParecidasDetector::clave_cache($value);
    }

    /**
     * Índice en memoria de las marcas del comercio, una vez por lote. Ordenadas por id: con dos
     * marcas de la misma clave gana la más vieja (ver EquivalenciasResolver::agregar_al_indice()).
     *
     * @return void
     */
    protected function set_brand_cache(): void
    {
        $this->equivalencias->cargar_indice(
            'marca',
            Brand::where('user_id', $this->user->id)->select('id', 'name')->orderBy('id')->get()
        );
    }

    /**
     * Índice en memoria de las categorías del comercio, una vez por lote.
     *
     * @return void
     */
    protected function set_category_cache(): void
    {
        $this->equivalencias->cargar_indice(
            'categoria',
            Category::where('user_id', $this->user->id)->select('id', 'name')->orderBy('id')->get()
        );
    }

    /**
     * Índice en memoria de las subcategorías, cada una en el contexto de SU categoría: una
     * subcategoría solo se busca dentro de la categoría que resolvió la fila.
     *
     * @return void
     */
    protected function set_sub_category_cache(): void
    {
        $this->equivalencias->cargar_indice(
            'sub_categoria',
            SubCategory::where('user_id', $this->user->id)->select('id', 'name', 'category_id')->orderBy('id')->get(),
            function ($sub) {
                return (int) $sub->category_id;
            }
        );
    }

    /**
     * Resuelve los proveedores de los nombres de la columna "proveedor" de un lote, con el mismo
     * orden que las otras relaciones (decisión → recordada → exacto → clave, la más vieja →
     * crear). Lo llama ArticleImport::set_providers() una vez por lote.
     *
     * 🔴 Reemplaza al whereIn('name') + keyBy('name') + diff() de antes, que creaba duplicados:
     * el whereIn de MySQL encontraba "Acme" para "ACME" (la collation ignora mayúsculas), pero el
     * diff() en PHP sí las distingue, así que "ACME" figuraba como faltante y se creaba otro
     * proveedor "ACME" al lado del "Acme" existente.
     *
     * @param  array $nombres  nombres distintos del lote, ya con trim
     * @return array [nombre => Provider] — el formato que espera get_provider_id()
     */
    public function resolver_proveedores(array $nombres)
    {
        if (is_null($this->proveedores_por_id)) {
            $proveedores = Provider::where('user_id', $this->user->id)->select('id', 'name')->orderBy('id')->get();

            $this->proveedores_por_id = [];

            foreach ($proveedores as $proveedor) {
                $this->proveedores_por_id[(int) $proveedor->id] = $proveedor;
            }

            $this->equivalencias->cargar_indice('proveedor', $proveedores);
        }

        $resueltos = [];
        $user_id = $this->user->id;
        $creados = [];

        foreach ($nombres as $nombre) {
            $nombre = trim((string) $nombre);

            if ($nombre === '') {
                continue;
            }

            $id = $this->equivalencias->resolver('proveedor', $nombre, 0, null, function ($nuevo) use ($user_id, &$creados) {
                /* Los mismos campos que creaba set_providers() hasta hoy. */
                $proveedor = Provider::create([
                    'name'    => $nuevo,
                    'user_id' => $user_id,
                ]);

                $creados[(int) $proveedor->id] = $proveedor;

                return (int) $proveedor->id;
            });

            foreach ($creados as $id_creado => $creado) {
                $this->proveedores_por_id[$id_creado] = $creado;
            }

            if (!isset($this->proveedores_por_id[$id])) {
                /* Un `usar` válido apunta a un proveedor vivo del comercio: está en el índice. */
                $this->proveedores_por_id[$id] = Provider::find($id);
            }

            if (!is_null($this->proveedores_por_id[$id])) {
                $resueltos[$nombre] = $this->proveedores_por_id[$id];
            }
        }

        return $resueltos;
    }

    protected function set_iva_cache(): void
    {
        $this->iva_cache = Iva::select('id', 'percentage')
            ->get()
            ->mapWithKeys(fn ($i) => [trim((string)$i->percentage) => (int)$i->id])
            ->toArray();
    }

    /**
     * Prompt 514 — Hook de back-out de IVA para el import (ver comentario detallado en el
     * constructor y en el punto donde se llama, dentro de procesar()).
     *
     * Mismo criterio y misma fórmula que ArticlePricesHelper::back_out_iva() (usado por la compra
     * manual en NewProviderOrderHelper): neto = bruto / (1 + alicuota/100), usando la alícuota
     * PROPIA del artículo/fila (por `iva_id`), nunca una alícuota global. No usa
     * ArticlePricesHelper::back_out_iva() directamente porque ese método espera una instancia de
     * Article (con su relación `iva`) y acá, en el momento en que se arma $data, todavía no existe
     * necesariamente un Article persistido — solo tenemos el `iva_id` de la fila del Excel.
     *
     * Con $this->precios_incluyen_iva en false es un no-op: la planilla declaró que sus costos ya
     * vienen netos.
     *
     * @param  mixed    $cost    Costo tal cual lo devolvió get_number() (string numérico o null).
     * @param  int|null $iva_id  Id de la alícuota de IVA de la fila (columna 'iva' del Excel).
     * @return mixed             Costo neto (string numérico, mismo formato que get_number()) si
     *                           corresponde hacer el back-out; si no, $cost sin modificar.
     */
    private function back_out_iva_import($cost, $iva_id)
    {
        if (!$this->precios_incluyen_iva || is_null($cost) || $cost === '') {
            return $cost;
        }

        // Sin alícuota conocida para esta fila no se puede hacer el back-out: se deja el costo
        // tal cual vino (conservador, evita restar IVA "a ciegas"). El llamador
        // (aplicar_back_out_de_iva) resuelve el id ANTES de llegar acá, así que este guard es una
        // red y no el camino normal.
        if (is_null($iva_id)) {
            return $cost;
        }

        $iva = self::iva_por_id($iva_id);

        // Mismo criterio que ArticlePricesHelper::hasIva(): sin alícuota real (0/Exento/No
        // Gravado) no hay IVA que sacar.
        if (is_null($iva) || in_array((string)$iva->percentage, ['0', 'Exento', 'No Gravado'], true)) {
            return $cost;
        }

        $neto = (float)$cost / (1 + ((float)$iva->percentage / 100));

        // Seis decimales, la escala real de `articles.cost` desde la migración del 30/7/2026
        // (decimal(22,6), declarada en $numeric_precision como 'cost' => [16, 6]). Estuvo en
        // number_format(..., 2) desde el prompt 514, cuando era código muerto: al activarse el
        // back-out, truncar acá le comería precisión justo al costo del que salen todos los precios.
        return number_format($neto, 6, '.', '');
    }

    /**
     * Deja `cost` en NETO cuando la planilla declaró que sus costos vienen con IVA.
     *
     * Misión `costo-bruto-por-condicion-fiscal` (20/8/2026). `articles.cost` es neto por convención
     * del sistema; si la importación declara que la columna de costo trae el IVA adentro, hay que
     * sacárselo ANTES de escribir. Sin esto, un costo bruto entraba tal cual en una columna neta y
     * el pipeline de precios le volvía a sumar el IVA encima: el costo real quedaba ~21% inflado, y
     * un proveedor entrado por importación competía más caro que el mismo proveedor entrado por una
     * compra real (hallazgo 4 de `informes/20260815-motor-de-ofertas-por-cliente.md`).
     *
     * 🔴 NO mira `articles.aplicar_iva` ni la condición fiscal de la cuenta, igual que
     * ArticlePricesHelper::back_out_iva(). `aplicar_iva` es una decisión sobre la VENTA y es
     * ortogonal a si el número de la planilla trae el IVA adentro. Que las tres vías compartan este
     * criterio es el punto entero de la misión: si divergen, el mismo importe cuesta distinto según
     * por dónde entre.
     *
     * 🔴 Es IDEMPOTENTE, y tiene que serlo: hay cuatro puntos del flujo que escriben costo y llaman
     * acá (el alta, la actualización, el merge de filas repetidas y el histórico de ofertas de
     * proveedor). Cuando el bloque vivía en un solo lugar, dos de esos caminos lo salteaban: el
     * merge de duplicadas dejaba el bug original vivo sólo para las filas repetidas, y el histórico
     * de ofertas quedaba mezclando bruto por un call site y neto por los otros dos — y de ahí salen
     * las sugerencias de compra, donde un 21% decide qué proveedor gana. Lo encontró un checker de
     * la Fase 5.
     *
     * @param  array $data                 Fila ya mapeada.
     * @param  \App\Models\Article|null $articulo_ya_creado Artículo existente, si lo hay: se usa
     *                                     sólo para heredar su `iva_id` cuando la planilla no trae
     *                                     la columna.
     * @return array                       $data con `cost` en neto.
     */
    private function aplicar_back_out_de_iva($data, $articulo_ya_creado)
    {
        // Guard de idempotencia: si ya se aplicó sobre esta fila, no se vuelve a aplicar.
        if (isset($data['__back_out_aplicado'])) {
            return $data;
        }

        if (!isset($data['cost']) || !$this->precios_incluyen_iva) {
            return $data;
        }

        $data['__back_out_aplicado'] = true;

        /*
         * Con qué alícuota descomponer, por prioridad. Decisión de Lucas (20/8/2026): *"si no se
         * indica el IVA de un artículo o directamente no se indica la columna, hay que asignarle el
         * IVA del veintiún por ciento"*. Implementado por prioridad y no a ciegas, porque asignar
         * 21% derecho rompía un caso: un Excel sin columna de IVA le hundía el costo a un artículo
         * Exento.
         *
         * 🔴 NO escribe `iva_id` en el artículo: sólo elige con qué descomponer. Pisar el IVA de un
         * artículo desde un Excel que ni siquiera trae esa columna sería destruir un dato que nadie
         * pidió tocar.
         */
        $iva_id = isset($data['iva_id']) ? $data['iva_id'] : null;

        if (is_null($iva_id)
            && $articulo_ya_creado instanceof \App\Models\Article
            && !is_null($articulo_ya_creado->iva_id)
        ) {
            $iva_id = $articulo_ya_creado->iva_id;
        }

        if (is_null($iva_id)) {
            $iva_id = self::IVA_ID_POR_DEFECTO;
        }

        $data['cost'] = $this->back_out_iva_import($data['cost'], $iva_id);

        return $data;
    }

    /*
     * Desde la mision `listas-de-precio-por-defecto-al-importar` (24/8/2026) este flag YA NO es
     * el interruptor global de las listas: gobierna solo el camino de ACTUALIZACION de un
     * articulo que ya existe. Para los articulos que la importacion crea, el criterio es
     * "siempre, si la cuenta usa listas" (ver obtener_price_types()).
     */
    function set_se_importaron_price_types() {

        foreach ($this->price_types as $price_type) {

            $row_setear_name = $this->get_price_type_row_name('setear_precio_final_', $price_type);

            $row_percentage_name = $this->get_price_type_row_name('%_', $price_type);
        
            $row_final_price_name = $this->get_price_type_row_name('$_final_', $price_type);
            
            if (
                !ImportHelper::isIgnoredColumn($row_setear_name, $this->columns)
                || !ImportHelper::isIgnoredColumn($row_percentage_name, $this->columns)
                || !ImportHelper::isIgnoredColumn($row_final_price_name, $this->columns)
            ) {
                $this->se_importaron_price_types = true;
                $this->se_importaron_precios_de_listas = true;
            }

            /*
             * La columna `visible_en_tienda_<lista>` (misión catalogo-por-lista-tienda, 5/10/2026)
             * también cuenta como "el Excel habla de listas": sin esto, un Excel que solo trae esa
             * columna no le llegaría a ningún artículo que ya existe (obtener_price_types() corta
             * antes). Pero NO prende $se_importaron_precios_de_listas: ver su comentario.
             */
            $row_visible_name = $this->get_price_type_row_name(self::PREFIJO_COLUMNA_VISIBLE_EN_TIENDA, $price_type);

            if (!ImportHelper::isIgnoredColumn($row_visible_name, $this->columns)) {
                $this->se_importaron_price_types = true;
            }
        }
            

    }



    /**
     * Procesa una fila del Excel: busca si el artículo ya existe, y lo actualiza o lo agrega.
     *
     * @param  mixed    $row
     * @param  mixed    $nombres_proveedores
     * @param  int|null $fila_excel  número de fila del Excel de esta fila. ArticleImport lo
     *                               pasa siempre, porque es el único que ve las filas vacías
     *                               que se saltean sin llegar acá; sin él se cuenta desde
     *                               'fila_inicial' (ver constructor).
     */
    function procesar($row, $nombres_proveedores, $fila_excel = null) {

        $this->observations = [
            'procesos'  => [],
        ];

        // Fila del Excel, absoluta sobre todo el archivo (ver $fila_actual); es la que se reporta en los conflictos.
        if (!is_null($fila_excel)) {
            $this->fila_actual = (int) $fila_excel;
        } else {
            $this->fila_actual++;
        }

        // Reset por fila: si esta fila no repite nada, no puede quedar el escalon de la anterior.
        $this->escalon_repeticion = null;

        // Abre el conteo de esta fila (cierra la anterior si quedo sin clasificar) y
        // suma al total de filas contadas del chunk (ver get_conteo_matching()/get_filas_contadas()).
        $this->abrir_conteo_fila();

        $this->nombres_proveedores = $nombres_proveedores;

        $props_to_add = [
            [
                'excel_column'  => 'numero',
                'prop_key'      => 'id',
            ],
            [
                'excel_column'  => 'codigo_de_barras',
                'prop_key'      => 'bar_code',
            ],
            [
                'excel_column'  => 'sku',
                'prop_key'      => 'sku',
            ],
            [
                'excel_column'  => 'codigo_de_proveedor',
                'prop_key'      => 'provider_code',
            ],
            [
                'excel_column'  => 'nombre',
                'prop_key'      => 'name',
            ],
            [
                'excel_column'  => 'stock_minimo',
                'prop_key'      => 'stock_min',
                'is_number'     => true,
            ],
            [
                'excel_column'  => 'costo',
                'prop_key'      => 'cost',
                'is_number'     => true,
            ],
            [
                'excel_column'  => 'margen_de_ganancia',
                'prop_key'      => 'percentage_gain',
                'is_number'     => true,
            ],
            [
                'excel_column'  => 'precio',
                'prop_key'      => 'price',
                'is_number'     => true,
            ],
            [
                'excel_column'  => 'u_individuales',
                'prop_key'      => 'unidades_individuales',
                'is_number'     => true,
            ],
            [
                'excel_column'  => 'descripcion',
                'prop_key'      => 'descripcion',
            ],
            // Magnitud del contenido del artículo (ej. 2.5 para "2.5 litros"); se parsea como número.
            [
                'excel_column'  => 'medida',
                'prop_key'      => 'medida',
                'is_number'     => true,
            ],
            // Descripción del contenido o empaque del artículo (texto general, no exclusivo de autopartes).
            [
                'excel_column'  => 'contenido',
                'prop_key'      => 'contenido',
            ],
        ];

        // Descuentos y recargos al formato del sistema antes de que nadie los lea (ver el método).
        $row = $this->normalizar_celdas_de_descuentos_y_recargos($row);

        $props_to_add = $this->props_de_la_lista_precio_final($props_to_add, $row);

        $this->iniciar();

        $provider_id = $this->get_provider_id($row);

        // Construir array de datos del artículo usando los valores extraídos del Excel
        $data = [
            'provider_id'          => $provider_id,
            'user_id'              => $this->user->id,
        ];

        $this->terminar('get_provider_id');


        // Prompt 310: se resetea por fila; get_modified_fields() lo consulta para saber qué
        // props deben forzarse a blanco/cero pese a que la celda haya venido vacía.
        $this->forced_blank_props = [];

        $this->iniciar();
        foreach ($props_to_add as $prop_to_add) {

            if (!ImportHelper::isIgnoredColumn($prop_to_add['excel_column'], $this->columns)) {

                // CSV/PhpSpreadsheet ya quitan las comillas de formato; en un nombre pueden indicar pulgadas.
                $excel_value = ImportHelper::getColumnValue(
                    $row, $prop_to_add['excel_column'], $this->columns, $prop_to_add['prop_key'] === 'name'
                );

                if (isset($prop_to_add['is_number'])) {

                    /*
                     * get_number_for_field() (grupo 229, prompt 07) valida contra la
                     * precision REAL de la columna destino (cost admite 6 decimales,
                     * percentage_gain solo 8 digitos enteros, etc.) y nunca falla en
                     * silencio: si el valor no es numerico o no entra en la columna,
                     * se registra como conflicto y la fila no pisa el valor existente.
                     */
                    $resultado_numero = Self::get_number_for_field($excel_value, $prop_to_add['prop_key'], $this->interpretacion_punto);

                    if (!$resultado_numero['ok']) {

                        $this->registrar_conflicto_numerico(
                            $this->fila_actual,
                            $prop_to_add['prop_key'],
                            $resultado_numero['original'],
                            $resultado_numero['motivo'],
                            $data['name'] ?? null
                        );

                        // No se pisa el valor existente con basura: se deja el campo sin tocar.
                        continue;
                    }

                    $excel_value = $resultado_numero['value'];

                    /*
                     * Mision 44: un precio o un margen en CERO no es un valor, es el estado
                     * sucio que traba la ficha del articulo (los dos inputs deshabilitados y
                     * sin salida). parse_number_core() devuelve "0.00" y el UPDATE masivo de
                     * ActualizarBBDD solo saltea null y cadena vacia, asi que ese cero llegaba
                     * a la base tanto actualizando como CREANDO articulos.
                     *
                     * Se descarta el campo, o sea que la fila no lo toca -- misma semantica
                     * que una celda vacia. NO se registra conflicto: no es un salteo por
                     * criterio, es un valor que no significa nada. Los negativos no entran:
                     * normalizar() solo anula el cero.
                     */
                    if (
                        in_array($prop_to_add['prop_key'], ['price', 'percentage_gain'], true)
                        && is_null(CriterioDePrecioHelper::normalizar($excel_value))
                    ) {
                        continue;
                    }
                }

                /*
                 * Prompt 310: celda vacía (excel_value null) + columna mapeada.
                 * - Flag OFF (default): se deja $data[prop_key] = null; get_modified_fields()
                 *   omite los valores null y por lo tanto NO pisa el valor actual del artículo.
                 * - Flag ON: se marca el prop_key para que get_modified_fields() fuerce la
                 *   sobreescritura en blanco/cero en vez de omitirlo.
                 */
                if (is_null($excel_value) && $this->permite_valores_en_blanco($prop_to_add['excel_column'])) {
                    $this->forced_blank_props[$prop_to_add['prop_key']] = true;
                }

                $data[$prop_to_add['prop_key']] = $excel_value;

            } else {
                // $this->log('Columna ignorada '.$prop_to_add['excel_column']);
            }

        }
        $this->terminar('set props_to_add');


        /*
         * Normalizar los identificadores que llegan del Excel (id, bar_code, sku, provider_code)
         * ANTES de cualquier uso posterior (ya_estaba_en_el_excel, find_with_index, etc.).
         * Los proveedores usan placeholders como "-" o "S/N" para indicar "sin código"; si se
         * tratan como identificadores reales, todas esas filas matchean contra el mismo artículo
         * y se sobreescriben entre sí. Solo se normalizan los 4 campos identificadores: el
         * nombre, la descripción, el precio y el stock quedan intactos.
         */
        $this->iniciar();
        foreach (['id', 'bar_code', 'sku', 'provider_code'] as $campo_identificador) {

            if (!array_key_exists($campo_identificador, $data)) {
                continue;
            }

            // Valor tal cual vino del Excel, para poder registrar el descarte si corresponde.
            $original = $data[$campo_identificador];
            $data[$campo_identificador] = IdentifierNormalizer::normalize($original);

            // Si el valor original no era vacío pero la normalización lo convirtió en null,
            // significa que era un placeholder ("-", "S/N", etc): se registra para el reporte.
            if (!is_null($original) && trim((string) $original) !== '' && is_null($data[$campo_identificador])) {
                $this->registrar_placeholder_descartado($this->fila_actual, $campo_identificador, $original, $data['name'] ?? null);
            }
        }
        $this->terminar('normalizar identificadores (IdentifierNormalizer)');

        // Códigos de barras repetidos con código de proveedor distinto (opción del usuario).
        $this->bar_code_omitido = null;
        $this->aplicar_barras_repetidas_por_codigo_de_proveedor($data);

        /*
         * Si tras normalizar los 4 identificadores la fila quedó sin ninguno utilizable
         * (id, bar_code, sku ni provider_code), se comprueba también el nombre.
         * Un nombre válido alcanza para identificar la fila: no requiere inventar códigos.
         * Solo se informa y omite si tampoco hay nombre utilizable (ticket 107).
         */
        if (
            empty($data['id'])
            && empty($data['bar_code'])
            && empty($data['sku'])
            && empty($data['provider_code'])
        ) {
            /*
             * Sin ningún código y sin nombre, la fila no se puede identificar ni nombrar: es, por
             * ejemplo, el título de una sección con el código en espacios, que pasa checkRow() y
             * queda sin código recién al normalizar. Seguir de largo encolaba un artículo vacío
             * (misión importacion-fila-sin-identificador, 10/11/2026). El conflicto
             * sin_identificador registrado arriba es lo que la deja a la vista del usuario.
             *
             * Se usa \s con /u y no trim() para que un nombre de espacios duros (NBSP) cuente como
             * vacío. Con UTF-8 inválido preg_replace() devuelve null, que no es '': ante la duda
             * la fila NO se saltea.
             */
            if (preg_replace('/\s+/u', '', (string) ($data['name'] ?? '')) === '') {
                $this->registrar_sin_identificador($this->fila_actual, $data['name'] ?? null);
                $this->contar_fila('sin_match_no_creado');
                $this->sumar_durations();
                return $this->observations;
            }
        }


        if (!ImportHelper::isIgnoredColumn('iva', $this->columns)) {
            $this->iniciar();
            $iva_id = $this->get_iva_id($row);
            $data['iva_id'] = $iva_id;
            $this->terminar('set iva_id');
        }

        /*
         * Prompt 514 — El back-out de IVA del costo importado NO va acá.
         *
         * 🔴 Estuvo en este punto hasta el 20/8/2026 y era un bug: acá `$data['iva_id']` sólo
         * existe si el Excel MAPEA una columna de IVA (ver el `if (!ImportHelper::isIgnoredColumn(
         * 'iva', ...))` de arriba), y la forma más común de lista de proveedor es código + costo,
         * sin esa columna. Sin `iva_id` el back-out devolvía el costo intacto, así que para un
         * Monotributista el Excel seguía escribiendo BRUTO en una columna que es NETA por
         * convención, y `aplicar_iva()` le volvía a sumar el 21%.
         *
         * Se movió a `aplicar_back_out_de_iva()`, que corre más abajo, una vez resuelto
         * `$articulo_ya_creado`: ahí se puede caer al `iva_id` que el artículo YA tiene antes de
         * usar el default, que es lo que evita descomponerle 21% a un artículo Exento.
         */



        // Categoria y Sub categoria
        $this->iniciar();
        $res = $this->get_category_id($row);

        $category_id = $res['category_id'];
        $sub_category_id = $res['sub_category_id'];

        if (!ImportHelper::isIgnoredColumn('categoria', $this->columns)) {
            $data['category_id'] = $category_id;
        }
        if (!ImportHelper::isIgnoredColumn('sub_categoria', $this->columns)) {
            $data['sub_category_id'] = $sub_category_id;
        }
        $this->terminar('categoria y sub categoria');





        if (!ImportHelper::isIgnoredColumn('moneda', $this->columns)) {
            $this->iniciar();
            $data['cost_in_dollars'] = $this->get_cost_in_dollars($row);
            $this->terminar('moneda');
        }

        if (!ImportHelper::isIgnoredColumn('aplicar_iva', $this->columns)) {
            $this->iniciar();
            $data['aplicar_iva'] = $this->get_aplicar_iva($row);
            $this->terminar('aplicar_iva');
        }

        // Indica si el artículo está en oferta. Default 0 (no en oferta) si no viene la columna.
        if (!ImportHelper::isIgnoredColumn('in_offer', $this->columns)) {
            $this->iniciar();
            $data['in_offer'] = $this->get_boolean_column($row, 'in_offer', 0);
            $this->terminar('in_offer');
        }

        // Indica si el artículo está activo/disponible para la venta. Default 1 para no desactivar por error.
        if (!ImportHelper::isIgnoredColumn('online', $this->columns)) {
            $this->iniciar();
            $data['online'] = $this->get_boolean_column($row, 'online', 1);
            $this->terminar('online');
        }

        // Indica si el precio se muestra como "Consultar" en la tienda. Default 0 (precio visible).
        if (!ImportHelper::isIgnoredColumn('precio_pausado', $this->columns)) {
            $this->iniciar();
            $data['precio_pausado'] = $this->get_boolean_column($row, 'precio_pausado', 0);
            $this->terminar('precio_pausado');
        }

        // Indica si el artículo está disponible en Tienda Nube. Default 0 (no disponible).
        if (!ImportHelper::isIgnoredColumn('disponible_tienda_nube', $this->columns)) {
            $this->iniciar();
            $data['disponible_tienda_nube'] = $this->get_boolean_column($row, 'disponible_tienda_nube', 0);
            $this->terminar('disponible_tienda_nube');
        }

        if (!ImportHelper::isIgnoredColumn('marca', $this->columns)) {
            $this->iniciar();
            $brand_id = ImportHelper::getColumnValue($row, 'marca', $this->columns);
            $data['brand_id'] = $this->get_brand_id($row);
            $this->terminar('brand_id');
        }

        if (!ImportHelper::isIgnoredColumn('unidad_medida', $this->columns)) {
            $this->iniciar();
            $data['unidad_medida_id'] = $this->get_unidad_medida_id($row);
            $this->terminar('unidad_medida_id');
        }


        $this->iniciar();
        if (UserHelper::hasExtencion('autopartes', $this->user)) {
            $data_autopartes = [
                'espesor'               => ImportHelper::getColumnValue($row, 'espesor', $this->columns),
                'modelo'                => ImportHelper::getColumnValue($row, 'modelo', $this->columns),
                'pastilla'              => ImportHelper::getColumnValue($row, 'pastilla', $this->columns),
                'diametro'              => ImportHelper::getColumnValue($row, 'diametro', $this->columns),
                'litros'                => ImportHelper::getColumnValue($row, 'litros', $this->columns),
                // 'contenido' se procesa ahora como campo general dentro de props_to_add.
                'cm3'                   => ImportHelper::getColumnValue($row, 'cm3', $this->columns),
                'calipers'              => ImportHelper::getColumnValue($row, 'calipers', $this->columns),
                'juego'                 => ImportHelper::getColumnValue($row, 'juego', $this->columns),
            ];

            $data = array_merge($data, $data_autopartes);
        }
        $this->terminar('autopartes');



        /* 
            Si el articulo ya estaba previamente en una fila del excel, 
            se omite para no sobreescribirlo
        */
        $this->iniciar();
        $fila_nombre_previa = null;
        if (empty($data['id']) && empty($data['bar_code']) && empty($data['sku'])
            && empty($data['provider_code']) && !empty($data['name']) && $this->import_history_id) {
            $clave_nombre = ArticleIndexCache::normalize_name_for_match($data['name']);
            $candidatos_nombre = ArticleIndexCache::index_entry_to_ids($this->article_index['names'][$clave_nombre] ?? null);
            // Con varios candidatos la cascada debe informar la ambigüedad, sin elegir un fake arbitrario.
            if (count(array_unique($candidatos_nombre)) <= 1) {
                $fila_nombre_previa = ArticleIndexCache::registrar_fila_por_nombre(
                    (int) $this->user->id, (int) $this->import_history_id, $clave_nombre, (int) $this->fila_actual
                );
            }
        }
        $ya_estaba_en_excel = $this->ya_estaba_en_el_excel($data);
        $columna_de_prueba = \App\Services\Importacion\PlanillaDePrueba::SEPARAR_CODIGO;
        $separar_codigo_en_prueba = ImportHelper::getColumnValue($row, $columna_de_prueba, $this->columns) === '1';

        /*
         * 'productos_distintos' (prompt 04, grupo 265): el usuario pidió tratar las
         * filas repetidas del propio archivo, cuando la repetición la detectó el
         * escalón provider_code, como productos separados. En ese caso el bloque de
         * merge/descarte de más abajo NO aplica: la fila sigue el flujo normal como
         * si esta_repetido() hubiera devuelto false (find_with_index, etc.), y no se
         * registra ningún conflicto de sobrescritura (no hubo ninguna).
         *
         * Para id/bar_code/sku (y para 'ultima_gana') el comportamiento es exactamente
         * el del prompt 03: esos tres identificadores no pueden repetirse legítimamente
         * dentro de un mismo Excel (regla de jerarquía del prompt 02).
         */
        $tratar_repeticion_como_producto_distinto = (
            $ya_estaba_en_excel
            && $this->escalon_repeticion === 'provider_code'
            && ($separar_codigo_en_prueba || $this->filas_repetidas_del_archivo === 'productos_distintos')
        );

        if ($ya_estaba_en_excel && !$tratar_repeticion_como_producto_distinto) {

            // 👇 Nuevo: si esta fila forma parte del mismo producto y tiene propiedades -> agregar como variante
            $variant_payload = $this->build_variant_payload($row);

            if (!is_null($variant_payload)) {

                // Fila repetida dentro del mismo Excel, tratada como variante del articulo base.
                $this->contar_fila('variante_de_fila_previa');
                $this->attach_variant_to_existing_article($data, $variant_payload);
                // $this->log('Fila repetida tratada como VARIANTE del artículo base');
                return;
            }

            /*
             * "La última fila gana" siempre, sea cual sea el identificador que detectó
             * la repetición (bar_code, sku, provider_code, id o name), y cada
             * sobrescritura se reporta con las dos filas involucradas (decision de
             * Lucas, 29/7/2026, prompt 03 grupo 265).
             *
             * $campo es el escalon que esta_repetido() dejo asentado en
             * escalon_repeticion durante ya_estaba_en_el_excel(). fila_origen_anterior
             * es la fila que HASTA AHORA figuraba como "ganadora" en la cola (la que
             * esta fila va a pisar); se busca ANTES de mergear porque el merge
             * actualiza esa marca a la fila actual.
             */
            $campo = $this->escalon_repeticion;
            $valor = (!is_null($campo) && isset($data[$campo])) ? $data[$campo] : null;

            $fila_origen_anterior = $this->buscar_fila_origen_repetida($campo, $valor, $data);

            $this->registrar_fila_sobrescrita($fila_origen_anterior, $this->fila_actual, $campo, $valor, $data['name'] ?? null);

            if (in_array($campo, ['bar_code', 'sku', 'provider_code', 'name'], true)) {
                // También sin código: la última fila por nombre actualiza la entrada ya encolada.
                $this->contar_fila('merge_fila_repetida');

                /*
                 * El merge escribe el costo y sale de procesar() por el return de abajo, sin pasar
                 * por el back-out del final. Sin esta llamada, una fila repetida guardaba el BRUTO
                 * en una columna neta mientras la fila normal de al lado guardaba el neto: el bug
                 * original de la mision, vivo solo para las duplicadas. Todavia no hay articulo
                 * resuelto en este punto, asi que la alicuota sale de la columna del Excel o del
                 * default; la llamada es idempotente, no vuelve a descomponer mas adelante.
                 */
                $data = $this->aplicar_back_out_de_iva($data, null);

                $this->merge_fila_duplicada($data, $row, $campo);
                $this->sumar_durations();
                return $this->observations;
            }

            // Fila repetida por id (o sin escalon detectado): se descarta sin mas, pero ya quedo reportada arriba.
            $this->contar_fila('fila_repetida_en_excel');
            $this->articles_repetidos++;
            $this->log('SE OMITIO EN PROCES ROW (fila repetida sin propiedades de variante)');
            return;
        } else {
            // $this->log('No esta aun en el excel');
            // (o 'productos_distintos' pidió tratarla como si no lo estuviera: ver arriba)
        }
        $this->terminar('Chequear si estaba repetida la fila');



        // $articulo_ya_creado = ArticleIndexCache::find($data, $this->user->id, $provider_id, $this->no_actualizar_articulos_de_otro_proveedor);

        $this->iniciar();
        $articulo_ya_creado = ArticleIndexCache::find_with_index(
            $data,
            $this->article_index,
            $this->user->id,
            isset($this->columns[$columna_de_prueba]) ? $provider_id : $this->provider_id,
            
            $this->permitir_provider_code_repetido,
            $this->permitir_provider_code_repetido_en_multi_providers,
            // Misión historial-precios-proveedor: el cruce por código de proveedor tiene su bandera;
            // sin ella (null) vale la principal, como siempre.
            $this->update_other_provider_by_provider_code !== null
                ? $this->update_other_provider_by_provider_code
                : $this->actualizar_articulos_de_otro_proveedor,
            $this->actualizar_por_provider_code,
            $this->actualizar_proveedor,
            /*
             * 'productos_distintos' (prompt 09, grupo 265): los matches contra articulos
             * fake de este mismo chunk no cuentan para el escalon provider_code -- el
             * archivo habla de si mismo, no de la base.
             */
            $separar_codigo_en_prueba || $this->filas_repetidas_del_archivo === 'productos_distintos',
            /*
             * Incidente Servian (grupo 294): para que la cascada pueda distinguir un
             * match contra un articulo que YA EXISTIA antes de esta importacion de uno
             * que esta misma importacion creo hace unos chunks.
             */
            $this->import_history_id,
            /*
             * Mision `desempate-por-nombre-codigo-repetido` (9/9/2026): cuando el escalon
             * provider_code deja mas de un candidato, filtrarlos por nombre para quedarse
             * con el que corresponde a ESTA fila.
             */
            $this->desempatar_por_nombre,
            $separar_codigo_en_prueba,
        );
        /*
         * Escalon de la cadena que produjo la coincidencia (o null si no hubo
         * coincidencia / hubo ambiguedad). Se lee INMEDIATAMENTE despues de find_with_index(), antes de
         * cualquier otra llamada que pueda volver a tocar ArticleIndexCache (ver
         * ArticleIndexCache::ultimo_escalon()).
         */
        $escalon_de_match = ArticleIndexCache::ultimo_escalon();

        /*
         * Identificadores (bar_code y/o sku) que la fila traia y que la cascada de
         * find_with_index() salto porque no matchearon nada, antes de encontrar match
         * en un escalon mas abajo (regla de Lucas, 30/7/2026, prompt 08 grupo 265).
         * Se leen aca por el mismo motivo que $escalon_de_match: solo valen
         * inmediatamente despues de find_with_index().
         */
        $identificadores_pendientes = ArticleIndexCache::ultimos_identificadores_pendientes();

        /*
         * Misión importacion-formula-precio (decisión de Lucas, 20/11/2026): la fila perdió su
         * código de barras por la opción de barras repetidas y el código de proveedor no encontró
         * nada. Si ese código de barras es de un único artículo que ya estaba en la base, cargado
         * antes por código de barras y SIN código de proveedor, se actualiza ese —y le queda el
         * código de proveedor de la fila— en vez de crear un duplicado. Un artículo que ya tiene
         * otro código de proveedor es otro producto: no se toca.
         */
        if (is_null($articulo_ya_creado) && !is_null($this->bar_code_omitido)) {
            $existente = ArticleIndexCache::existente_por_codigo_de_barras(
                $this->bar_code_omitido,
                is_array($this->article_index) ? $this->article_index : [],
                $this->user->id,
                is_null($this->import_history_id) ? null : (int) $this->import_history_id
            );

            if (
                !is_null($existente)
                && trim((string) $existente->provider_code) === ''
                && !isset($this->existentes_tomados_por_barras[(int) $existente->id])
            ) {
                $this->existentes_tomados_por_barras[(int) $existente->id] = true;
                $articulo_ya_creado = $existente;
                $escalon_de_match = 'bar_code';
            }
        }

        /*
         * Desempate por nombre pedido que NO alcanzó (misión
         * `desempate-por-nombre-codigo-repetido`, 9/9/2026). Se lee acá por el mismo
         * motivo que las dos de arriba: sólo vale inmediatamente después de
         * find_with_index().
         *
         * 🔴 La fila NO se saltea: sigue de largo con el comportamiento de siempre (la
         * Collection completa, o sea "actualizar todos los que tengan ese código"). Lo
         * único que se agrega es el registro, para que el usuario vea en el historial de
         * la importación qué códigos quedaron sin resolver y pueda arreglarlos a mano.
         * Crear un artículo nuevo "porque no encontré a ninguno" sería peor: duplica el
         * catálogo de a poco y no lo detecta nadie.
         */
        $desempate_sin_resolver = ArticleIndexCache::ultimo_desempate_sin_resolver();

        if (!empty($desempate_sin_resolver)) {

            $this->registrar_desempate_sin_resolver(
                $this->fila_actual,
                $desempate_sin_resolver['provider_code'],
                isset($desempate_sin_resolver['article_ids']) ? $desempate_sin_resolver['article_ids'] : [],
                $desempate_sin_resolver['nombre_excel'],
                $desempate_sin_resolver['motivo']
            );
        }

        $this->terminar('find en cache');

        $this->log('articulo encontrado:');

        /**
         * Marcador especial devuelto por ArticleIndexCache cuando el provider_code
         * existe en otro proveedor y la configuración impide actualizarlo.
         * En este caso no se debe crear ni actualizar.
         */
        $provider_code_bloqueado_en_otro_proveedor = (
            is_array($articulo_ya_creado)
            && !empty($articulo_ya_creado['__provider_code_blocked_by_other_provider'])
        );

        if ($provider_code_bloqueado_en_otro_proveedor) {
            $this->contar_fila('bloqueado_otro_proveedor');
            $this->log('No hubo mach (bloqueado por provider_code existente en otro proveedor)');
            $this->articles_repetidos++;

            // La fila se sigue descartando igual que siempre; lo único nuevo es que antes
            // de tirarla queda registrado que ESTE proveedor ofrecía ese artículo a ese
            // precio (misión sugerencias de compra).
            /*
             * Este call site corre ANTES del back-out normal, y los otros dos (mas abajo) despues.
             * Sin esta linea, el historico de ofertas guardaba BRUTO por un camino y NETO por los
             * otros dos, y de ahi salen las sugerencias de compra: un 21% decide que proveedor
             * gana. Idempotente, no descompone dos veces.
             */
            $data = $this->aplicar_back_out_de_iva($data, null);

            $this->registrar_oferta_de_otro_proveedor(
                isset($articulo_ya_creado['matched_other_provider_ids']) ? $articulo_ya_creado['matched_other_provider_ids'] : [],
                $provider_id,
                $data
            );

            $this->sumar_durations();
            return $this->observations;
        }

        /*
         * ArticleIndexCache::find_with_index() devuelve un AmbiguousMatch cuando el
         * identificador de la fila (bar_code/sku/provider_code) resuelve a más de un
         * artículo y la configuración no permite repetidos. Es deliberado: se prefiere
         * saltear la fila y reportarla a adivinar (->first()) y corromper un artículo.
         * No se crea ni se actualiza nada con esta fila.
         */
        if ($articulo_ya_creado instanceof AmbiguousMatch) {
            $this->contar_fila('ambiguo');
            $this->registrar_conflicto_ambiguo($this->fila_actual, $articulo_ya_creado, $data['name'] ?? null);
            $this->sumar_durations();
            return $this->observations;
        }

        if ($articulo_ya_creado instanceof \App\Models\Article) {

            $this->log($articulo_ya_creado->name);
        } else if ($this->son_varios_articulos($articulo_ya_creado)) {

            $this->log('Macheo con '.count($articulo_ya_creado).' articulos:');

            foreach ($articulo_ya_creado as $article) {
                $this->log($article->name);
            }
        } else {
            $this->log('No hubo mach');
        }

        // if (!is_null($articulo_ya_creado)) {
        //     $this->log('No es null');
        // } else {
        //     $this->log('Es null');

        // }

        if (
            !$this->son_varios_articulos($articulo_ya_creado)
            && !($articulo_ya_creado instanceof \App\Models\Article)
        ) {
            $articulo_ya_creado = null;
        }

        // if ($articulo_ya_creado instanceof \App\Models\Article) {
        //     $this->log('Es instancia de Artlce');
        // }

        /*
         * Back-out de IVA del costo importado (misión `costo-bruto-por-condicion-fiscal`, 20/8/2026).
         *
         * Corre EN ESTE PUNTO y no antes: recién acá está resuelto `$articulo_ya_creado`, que es lo
         * que permite usar la alícuota que el artículo ya tiene en vez del default. Ver la nota
         * larga donde estaba antes, arriba.
         */
        $data = $this->aplicar_back_out_de_iva($data, $articulo_ya_creado);

        if (!is_null($fila_nombre_previa) && $escalon_de_match === 'name' && $articulo_ya_creado instanceof Article) {
            $this->registrar_fila_sobrescrita($fila_nombre_previa, $this->fila_actual, 'name', $data['name'], $data['name']);
        }

        // Marca si esta fila ya quedo resuelta (match, fake pendiente o creacion encolada);
        // si llega al final sin pasar por ninguna de esas ramas, cuenta 'sin_match_no_creado'.
        $fila_resuelta = false;

        if (
            (!is_null($articulo_ya_creado) && $articulo_ya_creado instanceof \App\Models\Article)
            || $this->son_varios_articulos($articulo_ya_creado)
        ) {

            /*
                Artículo aún no persistido en BD: el índice devolvió el modelo fake registrado en RAM.
                No debe pasar por attach_provider ni procesar_articulo_ya_creado (id null / pivot).
            */
            if (
                !$this->son_varios_articulos($articulo_ya_creado)
                && $articulo_ya_creado instanceof Article
                && $this->is_pending_create_fake_article($articulo_ya_creado)
            ) {

                // Hubo coincidencia (contra un articulo fake pendiente de crear); se cuenta por el
                // escalon que produjo esa coincidencia, leido inmediatamente tras find_with_index().
                $fila_resuelta = true;
                $this->contar_fila($escalon_de_match);

                $this->add_article_match();

                $this->iniciar();
                $this->merge_fila_en_articulo_para_crear_pendiente($articulo_ya_creado, $data, $row);
                $this->terminar('actualizar articulo pendiente de creacion (fake_id)');

                $this->sumar_durations();

                return $this->observations;
            }

            // Hubo match real (articulo existente o coleccion de articulos): se cuenta una
            // sola vez para esta fila, por el escalon que produjo el match.
            $fila_resuelta = true;
            $this->contar_fila($escalon_de_match);

            $this->log('Articulo ya creado');

            $this->iniciar();
            $this->attach_provider($articulo_ya_creado, $data, $provider_id);
            $this->terminar('attach_provider a articulo creado');


            if ($this->son_varios_articulos($articulo_ya_creado)) {

                /*
                 * Invariante duro (regla de Lucas, 30/7/2026, prompt 08 grupo 265): la
                 * importacion NUNCA puede asignar un identificador UNICO (bar_code o
                 * sku) a mas de un articulo. Si la fila trae alguno pendiente -- llego
                 * hasta un match multiple (provider_code repetido permitido) porque su
                 * propio escalon no matcheo nada -- no se le puede aplicar a ninguno de
                 * los articulos de la coleccion: se descarta antes de procesar cada uno
                 * y se deja un import_conflict en su lugar, para que el usuario lo
                 * resuelva a mano.
                 */
                if (!empty($identificadores_pendientes)) {

                    $article_ids_matcheados = $articulo_ya_creado->pluck('id')->filter()->values()->all();

                    foreach ($identificadores_pendientes as $campo_pendiente => $valor_pendiente) {
                        $this->registrar_identificador_sin_asignar(
                            $this->fila_actual,
                            $campo_pendiente,
                            $valor_pendiente,
                            $article_ids_matcheados,
                            $data['name'] ?? null
                        );
                    }

                    $data = array_diff_key($data, $identificadores_pendientes);
                }

                foreach ($articulo_ya_creado as $_articulo_ya_creado) {

                    if ($this->is_pending_create_fake_article($_articulo_ya_creado)) {

                        $this->add_article_match();

                        $this->iniciar();
                        $this->merge_fila_en_articulo_para_crear_pendiente($_articulo_ya_creado, $data, $row);
                        $this->terminar('actualizar articulo pendiente de creacion (fake_id), coleccion');

                        continue;
                    }

                    $this->add_article_match();

                    $this->articulos_repetidos++;

                    if (!$this->omitir_por_pertencer_a_otro_proveedor($_articulo_ya_creado, $provider_id, $escalon_de_match)) {

                        $this->iniciar();

                        $this->procesar_articulo_ya_creado($_articulo_ya_creado, $data, $row);

                        $this->terminar('procesar_articulo_ya_creado con provider_code repetido');
                    } else {
                        // El artículo pertenece a otro proveedor y se sigue salteando igual que
                        // siempre (attach_provider ya corrió en :1092 y el pivot se pisa como
                        // antes): lo único nuevo es que la oferta queda con fecha en el histórico.
                        $this->registrar_oferta_de_otro_proveedor([$_articulo_ya_creado->id], $provider_id, $data, [(int) $_articulo_ya_creado->id => $_articulo_ya_creado]);
                    }

                }
            } else {

                $this->add_article_match();

                if (!$this->omitir_por_pertencer_a_otro_proveedor($articulo_ya_creado, $provider_id, $escalon_de_match)) {

                    $this->iniciar();

                    $this->procesar_articulo_ya_creado($articulo_ya_creado, $data, $row, $identificadores_pendientes);

                    $this->terminar('procesar_articulo_ya_creado');
                } else {
                    // El artículo pertenece a otro proveedor y se sigue salteando igual que
                    // siempre (attach_provider ya corrió en :1092 y el pivot se pisa como
                    // antes): lo único nuevo es que la oferta queda con fecha en el histórico.
                    $this->registrar_oferta_de_otro_proveedor([$articulo_ya_creado->id], $provider_id, $data, [(int) $articulo_ya_creado->id => $articulo_ya_creado]);
                }
            }


        } else if ($this->create_and_edit) {

            // No hubo match por ningun escalon: la fila se encola para crear un articulo nuevo.
            $fila_resuelta = true;
            $this->contar_fila('creado_nuevo');

            $this->log('El articulo NO existia');

            $data = $this->precio_de_la_lista_en_la_moneda_del_articulo($data);

            // Si no existe, lo agregamos a los artículos para crear
            
            /* 
                * Agrego siempre price_types_data, porque si el articulo no esta creado le agrego todos
                    los price_types.
                * Cuando termino de procesar el Excel y actualizo la bbdd, 
                    le adjunto todos estos price_types,
                * Y desde el ArticleHelper veo si le pongo el % que viene en el excel o 
                    el % por defecto del price_type 
            */
            $this->iniciar();
            /* El true final es "esta fila crea un articulo": pide las listas por defecto aunque
               el Excel no traiga ninguna columna de lista. Ver obtener_price_types(). */
            $price_types_data = $this->obtener_price_types($row, null, true);
            $data['price_types_data'] = $price_types_data;
            $this->terminar('crear: obtener_price_types');

            
            $this->iniciar();
            /* Prompt 307 + mision `descuentos-proveedor-en-import`: la decision completa (tagueado
               al proveedor o descuentos globales legados) vive en set_discounts_de_la_fila().
               `$articulo_ya_creado` es null en esta rama —se llego aca justamente porque no hubo
               match— y se pasa igual para no depender de eso. */
            $this->set_discounts_de_la_fila($data, $row, $provider_id, $articulo_ya_creado);
            $this->terminar('crear: discounts_diff');

            $this->iniciar();
            $surchages_diff = $this->get_surchages_diff($articulo_ya_creado, $row);
            if (!empty($surchages_diff)) {
                $data['surchages'] = $surchages_diff;
            }
            $this->terminar('crear: surchages_diff');


            $this->iniciar();
            $stock = $this->obtener_stock($row);
            $this->terminar('crear: obtener_stock');

            $this->iniciar();
            if (!is_null($stock['stock_global'])) {
                $data['stock_global'] = $stock['stock_global'];
            }
            if (count($stock['stock_addresses']) > 0) {
                $data['stock_addresses'] = $stock['stock_addresses'];
            }
            $this->terminar('crear: stock_global');

            $this->iniciar();
            /*
             * Slug del artículo nuevo (decisión de Lucas, 24/9/2026, misión
             * importacion-excel-motor-rapido): "una importación no puede crear artículos sin
             * slug". Hasta hoy esto estaba guardado por un `isset($data['slug'])` que nunca era
             * verdadero (nada escribía esa clave), así que todo artículo importado nacía con
             * slug NULL y la tienda no lo podía abrir por URL hasta que alguien lo editara a
             * mano. Misma regla que ArticleHelper::slug() del ABM: Str::slug(nombre), y si ya
             * está tomado en la cuenta, base-1, base-2... — contra la base (ArticleImport::slugs()
             * trae por lote los que ya existen) y contra lo generado en este mismo lote
             * ($taken_slugs en RAM). Sin nombre no hay slug, igual que en el ABM.
             */
            if (isset($data['name']) && trim((string) $data['name']) !== '') {
                $data['slug'] = $this->unique_slug((string) $data['name']);
            }
            $this->terminar('crear: article slug');

            $data['variants_data'] = []; // 👈 espacio para variantes

            $data['fake_id'] = 'fake_' . uniqid(); // ID temporal único

            /*
             * Detectar si el bar_code o provider_code de este artículo nuevo ya existe
             * en la BD (en el índice real, no en fakes). Se guarda en el array para que
             * ActualizarBBDD pueda identificar los IDs al persistir y reportarlos al usuario.
             */
            $data['has_repeated_code_in_db'] = $this->bar_code_or_provider_code_already_in_bd($data);

            /*
             * Numero de fila que genero esta entrada (prompt 03, grupo 265): la usa
             * buscar_fila_origen_repetida() para reportar contra que fila hay que
             * encadenar la PROXIMA repeticion de este mismo identificador. Se
             * actualiza tambien en merge_fila_en_articulo_para_crear_pendiente()
             * cuando una fila posterior mergea sobre esta entrada.
             */
            $data['__fila_origen'] = $this->fila_actual;

            $this->articulosParaCrear[] = $data;

            $this->iniciar();
            // Lo agregamos al índice para evitar procesarlo duplicado en siguientes filas
            $fakeArticle = new \App\Models\Article($data);
            // $num = $this->ct->num('articles', $this->user->id);


            // $fakeArticle->fake_id = $data['id'];

            ArticleIndexCache::add($fakeArticle);

            /*
                IMPORTANTE:
                - `ArticleIndexCache::add()` actualiza el índice memoizado en RAM (static runtime_*),
                  pero `ProcessRow` busca usando el snapshot `$this->article_index`.
                - Si no refrescamos este snapshot, la siguiente fila puede NO detectar el artículo "fake"
                  recién agregado.
                - Esto NO impacta en rendimiento porque `get_index()` retorna desde RAM (no Redis)
                  cuando ya está cargado para este user.
            */
            // provider_id puede ser null dependiendo del flujo de importación.
            $provider_id_for_index = !is_null($this->provider_id) ? (int)$this->provider_id : null;
            $this->article_index = ArticleIndexCache::get_index(
                (int)$this->user->id,
                $provider_id_for_index,
                $this->actualizar_articulos_de_otro_proveedor
            );
            $this->terminar('crear: add cache');
        }

        // No hubo match y create_and_edit = false: no se crea ni se actualiza nada con esta fila.
        if (!$fila_resuelta) {
            $this->contar_fila('sin_match_no_creado');
        }

        $this->sumar_durations();

        return $this->observations;
    }

    function sumar_durations() {
        $duration = 0;
        foreach ($this->observations['procesos'] as $observation) {
            
            $duration += $observation['duration'];
        }
        $this->observations['duration'] = $duration;
    }

    function iniciar() {
        $this->inicio = microtime(true);
    }

    function terminar($title) {
        $this->fin = microtime(true);
        $dur = $this->fin - $this->inicio;
        if ($dur > 0) {
            $proceso = [
                'name'          => $title,
                'duration'      => number_format($dur, 2, '.', ''),
            ];

            $this->observations['procesos'][] = $proceso;
            // $this->observations .= $title.' '. number_format($dur, 2, '.', '') .' seg. ';
        }
    }

    /**
     * ¿La fila se saltea (sólo se registra la oferta) porque el artículo hallado es de OTRO proveedor y
     * el usuario no pidió actualizarlo?
     *
     * Misión `historial-precios-proveedor` (ADENDA 1): cada pregunta del importador decide SU caso. Si
     * el artículo se halló por código de proveedor (escalón `provider_code`), manda
     * `update_other_provider_by_provider_code`; si se halló por número interno, código de barras, SKU o
     * nombre, manda `update_other_provider_by_identification`. Una bandera ausente (null) vale lo que
     * la principal `actualizar_articulos_de_otro_proveedor`, o sea el comportamiento de siempre
     * (clásico, AdminSync, prueba gratuita, SPA vieja, jobs encolados). Antes una sola bandera
     * gobernaba también barras/SKU/nombre y un "No" a esa pregunta no se respetaba si la otra decía "Sí".
     *
     * @param mixed $articulo_ya_creado artículo hallado por la cascada
     * @param int|null $provider_id proveedor de la fila
     * @param string|null $escalon_de_match escalón que produjo la coincidencia, según ArticleIndexCache::ultimo_escalon()
     * @return bool true = omitir la actualización del artículo
     */
    function omitir_por_pertencer_a_otro_proveedor($articulo_ya_creado, $provider_id, $escalon_de_match = null) {

        // Bandera del caso: código de proveedor vs. el resto de los escalones; null = la principal.
        $bandera_propia = $escalon_de_match === 'provider_code'
            ? $this->update_other_provider_by_provider_code
            : $this->update_other_provider_by_identification;

        $actualizar_otro_proveedor = $bandera_propia !== null
            ? $bandera_propia
            : $this->actualizar_articulos_de_otro_proveedor;

        if (
            !is_null($articulo_ya_creado->provider_id)
            && !is_null($provider_id)
            && !$actualizar_otro_proveedor
            && $articulo_ya_creado->provider_id != $provider_id
        ) {
            return true;
        }
        return false;
    }

    function add_article_match() {
        $this->articles_match++;
        // $this->log('articles_match: '.$this->articles_match);
    }

    /**
     * Indica si el modelo es un artículo pendiente de INSERT (fake_id) en la cola de creación.
     *
     * @param mixed $articulo instancia evaluada
     * @return bool
     */
    protected function is_pending_create_fake_article($articulo): bool
    {
        if (!($articulo instanceof Article)) {
            return false;
        }

        $fake_id = $articulo->getAttribute('fake_id');

        return is_string($fake_id) && strncmp($fake_id, 'fake_', strlen('fake_')) === 0;
    }

    /**
     * Combina datos de la fila actual sobre la entrada ya encolada en articulosParaCrear (mismo fake_id).
     * Actualiza índice en RAM: remueve claves viejas del fake y vuelve a registrar el modelo.
     *
     * @param Article $articulo_fake modelo devuelto por el índice (MISMO proceso)
     * @param array $data datos armados desde la fila actual
     * @param array $row fila CSV/Excel
     */
    protected function merge_fila_en_articulo_para_crear_pendiente(Article $articulo_fake, array $data, $row): void
    {
        $data = $this->precio_de_la_lista_en_la_moneda_del_articulo($data, $articulo_fake);

        $fake_id = $articulo_fake->getAttribute('fake_id');

        if (!is_string($fake_id) || $fake_id === '') {
            return;
        }

        $idx_en_cola = null;

        foreach ($this->articulosParaCrear as $idx => $art_en_cola) {

            if (!empty($art_en_cola['fake_id']) && $art_en_cola['fake_id'] === $fake_id) {
                $idx_en_cola = $idx;
                break;
            }
        }

        if ($idx_en_cola === null) {

            $this->log('merge_fila_en_articulo_para_crear_pendiente: no se encontro fake_id en articulosParaCrear');

            return;
        }

        $merged = $this->articulosParaCrear[$idx_en_cola];

        foreach ($data as $key => $value) {
            $merged[$key] = $value;
        }

        $merged['fake_id'] = $fake_id;

        /*
            Base coherente con lo ya acumulado en cola + fila actual, para difs de precios/desc/stock.
        */
        $baseline_para_diffs = new Article($merged);

        $this->iniciar();
        /* $baseline_para_diffs es un Article NO persistido: esta fila tambien termina creando.
           Sin el true, obtener_price_types() devolveria [] y ese [] se pisa entero abajo, o sea
           que esta fila le borraria al articulo las listas que la fila anterior le consiguio. */
        $price_types_data = $this->obtener_price_types($row, $baseline_para_diffs, true);
        $merged['price_types_data'] = $price_types_data;
        $this->terminar('merge pendiente: obtener_price_types');


        $this->iniciar();
        // Prompt 307: misma bifurcación que en la creación (ver más arriba en procesar()).
        $provider_id_para_discounts = isset($merged['provider_id']) ? $merged['provider_id'] : null;

        $this->set_discounts_de_la_fila($merged, $row, $provider_id_para_discounts, $baseline_para_diffs);

        $this->terminar('merge pendiente: discounts_diff');


        $this->iniciar();
        $surchages_diff = $this->get_surchages_diff($baseline_para_diffs, $row);

        if (!empty($surchages_diff)) {
            $merged['surchages'] = $surchages_diff;
        } else {
            unset($merged['surchages']);
        }

        $this->terminar('merge pendiente: surchages_diff');


        $this->iniciar();
        $stock = $this->obtener_stock($row, $baseline_para_diffs);
        $this->terminar('merge pendiente: obtener_stock');


        $this->iniciar();

        unset($merged['stock_global']);
        unset($merged['stock_addresses']);

        if (!is_null($stock['stock_global'])) {
            $merged['stock_global'] = $stock['stock_global'];
        }
        if (count($stock['stock_addresses']) > 0) {
            $merged['stock_addresses'] = $stock['stock_addresses'];
        }

        $this->terminar('merge pendiente: stock');


        $this->iniciar();

        /*
         * Slug del artículo pendiente de crear, después de fusionar la fila (misión
         * importacion-excel-motor-rapido, 24/9/2026). Sólo se regenera si el nombre
         * fusionado CAMBIÓ respecto del que tenía la entrada (o si la entrada no tenía slug
         * porque su primera fila vino sin nombre): regenerarlo siempre le daría "base-1" a
         * un artículo cuyo nombre no cambió, porque su propio slug ya figura como tomado. El
         * slug viejo se libera antes: ningún artículo lo va a llevar.
         */
        $nombre_anterior  = isset($this->articulosParaCrear[$idx_en_cola]['name'])
                                ? trim((string) $this->articulosParaCrear[$idx_en_cola]['name'])
                                : '';
        $nombre_fusionado = isset($merged['name']) ? trim((string) $merged['name']) : '';

        if ($nombre_fusionado !== '' && (!isset($merged['slug']) || $nombre_fusionado !== $nombre_anterior)) {
            if (isset($merged['slug'])) {
                $this->liberar_slug((string) $merged['slug']);
            }

            $merged['slug'] = $this->unique_slug($nombre_fusionado);
        }

        $this->terminar('merge pendiente: slug');


        if (!isset($merged['variants_data']) || !is_array($merged['variants_data'])) {
            $merged['variants_data'] = [];
        }

        /*
         * Esta fila pasa a ser la nueva "ganadora" de esta entrada (prompt 03,
         * grupo 265): si el mismo identificador vuelve a aparecer mas adelante en
         * el Excel, tiene que reportarse contra ESTA fila, no contra la que
         * originalmente encolo la entrada.
         */
        $merged['__fila_origen'] = $this->fila_actual;

        $this->articulosParaCrear[$idx_en_cola] = $merged;

        ArticleIndexCache::remove_fake_from_runtime_index((int) $this->user->id, $fake_id);

        $nuevo_fake_article = new Article($merged);

        ArticleIndexCache::add($nuevo_fake_article);

        $provider_id_for_index = !is_null($this->provider_id) ? (int) $this->provider_id : null;

        $this->article_index = ArticleIndexCache::get_index(
            (int) $this->user->id,
            $provider_id_for_index,
            $this->actualizar_articulos_de_otro_proveedor
        );
    }

    function attach_provider($articulo_ya_creado, $data, $provider_id) {

        // $this->log('attach_provider');

        if (!$provider_id) {
            // $this->log('no entro a attach_provider');
            return;
        }

        // $this->log('attach_provider');
        
        if (
            $this->son_varios_articulos($articulo_ya_creado)
        ) {

            foreach ($articulo_ya_creado as $article) {

                if ($this->is_pending_create_fake_article($article)) {
                    continue;
                }

                $this->update_provider_relation($article, $data, $provider_id);
            }
        } else {

            if ($this->is_pending_create_fake_article($articulo_ya_creado)) {
                return;
            }

            $this->update_provider_relation($articulo_ya_creado, $data, $provider_id);
        }

        // $this->log('articulo_ya_creado: ');
        // $this->log($articulo_ya_creado->toArray());
    }

    /**
     * Indica si el resultado de find_with_index() representa MÁS DE UN artículo.
     *
     * Depende de un invariante duro de ArticleIndexCache::find_with_index() (grupo 285,
     * prompt 01): ese método devuelve Collection ÚNICAMENTE cuando hay dos o más artículos.
     * Un match único siempre llega como Article suelto, nunca como Collection de un elemento.
     * Por eso alcanza con `> 1` y no con `>= 1`: si alguna vez esta función empieza a devolver
     * true para una Collection de un solo elemento, es señal de que ese invariante se rompió
     * en el origen, no de que haya que tocar acá. "Arreglarlo" acá (por ejemplo volviendo a
     * `>= 1`) hace que la fila caiga en la anulación de la línea ~795
     * (!instanceof Article) y cree un artículo duplicado — ver el prompt 01 de este grupo.
     *
     * @param  mixed $articulo_ya_creado
     * @return bool
     */
    function son_varios_articulos($articulo_ya_creado) {
        if ($articulo_ya_creado instanceof Collection) {
            if (count($articulo_ya_creado) > 1) {
                return true;
            }
        }
        return false;
    }


    function update_provider_relation($articulo_ya_creado, $data, $provider_id) {
        $codigo = isset($data['provider_code']) && trim((string) $data['provider_code']) !== ''
            ? (string) $data['provider_code'] : null;
        if (!isset($data['cost']) && is_null($codigo)) {
            return;
        }
        // Una columna ausente no borra el dato que dejó otra lista del mismo proveedor.
        $relacion = $articulo_ya_creado->providers->firstWhere('id', (int) $provider_id);
        $previo = $this->provider_relations_buffer[$articulo_ya_creado->id][$provider_id] ?? [
            'provider_code' => $relacion ? $relacion->pivot->provider_code : null,
            'cost' => $relacion ? $relacion->pivot->cost : null,
        ];
        $pivot_data = [
            'provider_code' => is_null($codigo) ? $previo['provider_code'] : $codigo,
            'cost' => isset($data['cost']) ? $data['cost'] : $previo['cost'],
        ];
        $relacion_anterior = $articulo_ya_creado->providers->firstWhere('id', (int) $articulo_ya_creado->provider_id);
        if ($articulo_ya_creado->provider_id && (int) $articulo_ya_creado->provider_id !== (int) $provider_id
            && !is_null($articulo_ya_creado->provider_code) && trim((string) $articulo_ya_creado->provider_code) !== ''
            && (!$relacion_anterior || is_null($relacion_anterior->pivot->provider_code) || trim((string) $relacion_anterior->pivot->provider_code) === '')) {
            // Conservar también el proveedor legado, sin una escritura por fila durante la importación.
            $this->buffer_provider_relation((int) $articulo_ya_creado->id, (int) $articulo_ya_creado->provider_id, [
                'provider_code' => $articulo_ya_creado->provider_code,
                'cost' => $relacion_anterior ? $relacion_anterior->pivot->cost : $articulo_ya_creado->cost,
            ]);
        }
        $this->buffer_provider_relation((int) $articulo_ya_creado->id, (int) $provider_id, $pivot_data);
        ArticleIndexCache::agregar_referencia_proveedor($articulo_ya_creado->user_id, $articulo_ya_creado->id, $provider_id, $pivot_data['provider_code']);
        // La próxima fila usa esta copia del índice; actualizar sólo la RAM estática no la refresca.
        $this->article_index = ArticleIndexCache::get_index((int) $articulo_ya_creado->user_id);
    }

    

    function procesar_articulo_ya_creado($articulo_ya_creado, $data, $row, $identificadores_pendientes = []) {
        $this->iniciar();
        $articulo_ya_creado->loadMissing(['price_types', 'addresses']);
        $this->terminar('precargar price_types y addresses para procesar articulo ya creado');

        $data = $this->precio_de_la_lista_en_la_moneda_del_articulo($data, $articulo_ya_creado);

        // Comparar propiedades y obtener las que cambiaron
        $this->iniciar();
        $cambios = $this->get_modified_fields($articulo_ya_creado, $data);
        $this->terminar('get_modified_fields');

        /*
         * Mision 44: en la importacion gana la columna de precio que el articulo YA
         * tenia en el sistema. Va aca, despues de get_modified_fields() y antes de que
         * $cambios entre a la cola de actualizacion, porque saltear tiene que ser
         * saltear de verdad -- si el campo entrara y despues setFinalPrice() lo
         * revirtiera, el updated_props del historial diria que ese campo cambio cuando
         * no cambio, y el rollback lo querria restaurar desde un diff que no describe
         * nada real.
         */
        $this->iniciar();
        $cambios = $this->sacar_precio_de_la_lista_si_no_cambio($articulo_ya_creado, $cambios);
        $cambios = $this->aplicar_criterio_de_precio($articulo_ya_creado, $data, $cambios);
        $this->terminar('criterio de precio manual vs margen');

        // Misión historial-precios-proveedor: el precio de esta fila queda registrado SIEMPRE
        // (propio proveedor u otro con bandera), diga o no que se usó para actualizar el costo.
        $this->buffer_row_offer($articulo_ya_creado, $data, $cambios);

        /*
         * Slug al renombrar (decisión de Lucas, 24/9/2026, misión importacion-excel-motor-rapido):
         * "una importación no puede actualizar el nombre de artículos y no actualizarles el
         * slug". Si get_modified_fields() dejó `name` en $cambios, el slug se regenera con la
         * misma regla que al crear y viaja con su `__diff__slug`, que es lo que el rollback
         * restaura. Si el nombre no cambia, el slug no se toca, aunque hoy sea NULL.
         *
         * Antes de calcularlo se libera el slug que el artículo ya tiene (y el que esta misma
         * fila o una anterior del lote ya le hubiera asignado): un artículo que se renombra a un
         * nombre cuyo slug coincide con el suyo conserva su slug en vez de pasar a "x-1".
         */
        $this->iniciar();
        if (array_key_exists('name', $cambios) && trim((string) $cambios['name']) !== '' && !empty($articulo_ya_creado->id)) {

            if (!empty($articulo_ya_creado->slug)) {
                $this->liberar_slug((string) $articulo_ya_creado->slug);
            }

            if (isset($this->slugs_asignados_en_chunk[(int) $articulo_ya_creado->id])) {
                $this->liberar_slug($this->slugs_asignados_en_chunk[(int) $articulo_ya_creado->id]);
            }

            $slug_nuevo = $this->unique_slug((string) $cambios['name']);

            $this->slugs_asignados_en_chunk[(int) $articulo_ya_creado->id] = $slug_nuevo;

            /*
             * Sólo viaja si de verdad cambia: un diff old == new no describe ningún cambio
             * real y el historial diría que el slug cambió cuando no cambió.
             */
            if ($slug_nuevo !== (string) $articulo_ya_creado->slug) {
                $cambios['slug'] = $slug_nuevo;
                $cambios['__diff__slug'] = [
                    'old' => $articulo_ya_creado->slug,
                    'new' => $slug_nuevo,
                ];
            }
        }
        $this->terminar('slug al renombrar');

        /*
         * Identificadores (bar_code y/o sku) que la fila traia, no matchearon su propio
         * escalon, y matchearon un UNICO articulo mas abajo en la cascada (regla de
         * Lucas, 30/7/2026, prompt 08 grupo 265): "codigo de barras nuevo + SKU
         * existente -> actualiza el del SKU y le asigna el codigo de barras". sku ya
         * pasa por get_modified_fields() sin guardas especiales, asi que normalmente ya
         * quedo en $cambios; esto solo hace falta para bar_code, que get_modified_fields()
         * ignora si no vino un id explicito en la fila (bar_code_identity guard, ver ahi).
         * Fuera de esta asignacion diferida esa guarda sigue aplicando igual que siempre.
         *
         * Invariante duro antes de asignar: este valor no puede pertenecer YA a otro
         * articulo. find_with_index() ya lo garantiza contra la BD/indice en el momento
         * en que corrio (si hubiera matcheado, no seria "pendiente"), pero no contra
         * OTRA fila de este mismo chunk que tambien quiera heredarle el mismo valor
         * nuevo a un articulo distinto -- ArticleIndexCache no se entera de estas
         * asignaciones porque son UPDATEs, no ArticleIndexCache::add(). Por eso se
         * valida tambien contra $identificadores_asignados_en_chunk.
         */
        $this->iniciar();

        $id_articulo_actual = $articulo_ya_creado->id ?? $articulo_ya_creado->fake_id ?? null;

        foreach ($identificadores_pendientes as $campo_pendiente => $valor_pendiente) {

            if (array_key_exists($campo_pendiente, $cambios)) {
                continue;
            }

            $nuevo = $this->normalize_value_for_comparison($valor_pendiente);
            $actual = $this->normalize_value_for_comparison($articulo_ya_creado->{$campo_pendiente} ?? null);

            if (is_null($nuevo) || $actual == $nuevo) {
                continue;
            }

            $clave_valor = (string) $nuevo;
            $id_ya_asignado = $this->identificadores_asignados_en_chunk[$campo_pendiente][$clave_valor] ?? null;

            if (!is_null($id_ya_asignado) && $id_ya_asignado !== $id_articulo_actual) {

                $this->registrar_identificador_sin_asignar(
                    $this->fila_actual,
                    $campo_pendiente,
                    $valor_pendiente,
                    array_filter([$id_ya_asignado, $id_articulo_actual]),
                    $data['name'] ?? null
                );

                continue;
            }

            $this->identificadores_asignados_en_chunk[$campo_pendiente][$clave_valor] = $id_articulo_actual;

            $cambios[$campo_pendiente] = $nuevo;
            $cambios['__diff__' . $campo_pendiente] = [
                'old' => $articulo_ya_creado->{$campo_pendiente} ?? null,
                'new' => $valor_pendiente,
            ];
        }
        $this->terminar('asignar identificadores pendientes de la cascada');


        $this->iniciar();
        /* Sin el tercer argumento a proposito: este es el UNICO call site de un articulo
           persistido de verdad (los fakes de la cola de creacion se desvian antes, al merge), y
           el alcance que fijo Lucas es solo lo que la importacion crea. */
        $price_types_data = $this->obtener_price_types($row, $articulo_ya_creado);
        $price_types_data = $this->filter_only_changed_price_types($articulo_ya_creado, $price_types_data);
        if (!empty($price_types_data)) {
            $cambios['price_types_data'] = $price_types_data;
        }
        $this->terminar('price_types_data');

        
        $this->iniciar();
        // Prompt 307: misma bifurcación que en la creación (ver procesar()).
        $provider_id_de_la_fila = isset($data['provider_id']) ? $data['provider_id'] : null;

        $this->set_discounts_de_la_fila($cambios, $row, $provider_id_de_la_fila, $articulo_ya_creado);

        $this->terminar('discounts_diff');

        $this->iniciar();
        $surchages_diff = $this->get_surchages_diff($articulo_ya_creado, $row);
        if (!empty($surchages_diff)) {
            $cambios['surchages'] = $surchages_diff;
        }
        $this->terminar('surchages_diff');
        

        // if (count($price_types_data) > 0) {
        //     $cambios['price_types_data'] = $price_types_data;
        // }

        $this->iniciar();
        $stock_data = $this->obtener_stock($row, $articulo_ya_creado);
        $this->terminar('obtener_stock');


        // 🔎 Chequeamos si vino stock global y si cambió realmente
        $this->iniciar();
        if (isset($stock_data['stock_global'])) {

            /*
             * obtener_stock() devuelve el DELTA (excel_stock_parsed - stock actual),
             * no el stock final del Excel. Antes se guardaba ese delta directamente
             * en 'new' y se mostraba en el detalle del lote como si fuera el stock
             * resultante ("2 → -1" en vez de "2 → 1 (-1)"). Ahora separamos las tres
             * cifras (old, resultante y delta) para que el frontend pueda mostrar el
             * resultado real (prompt 04, grupo 229).
             */
            $delta = (float)$this->normalize_scalar($stock_data['stock_global']);
            $actual_stock = (float)$this->normalize_scalar($articulo_ya_creado->stock ?? 0);
            $resultante = $actual_stock + $delta;

            /*
             * Comparamos el delta contra cero, NO el resultante contra el stock actual.
             * La comparación vieja ($excel_stock !== $actual_stock) comparaba un delta
             * contra un valor absoluto: si el Excel pedía exactamente el doble del
             * stock actual (delta == stock actual), el cambio se descartaba en
             * silencio y el stock nunca se actualizaba. Usamos != (no !==) porque
             * normalize_scalar puede devolver 0 int o 0.0 float según el origen, y
             * 0 !== 0.0 es true en PHP.
             */
            if ($delta != 0.0) {
                $cambios['stock_global'] = [
                    '__diff__stock' => [
                        'old'   => $actual_stock,
                        'new'   => $resultante,
                        'delta' => $delta,
                    ],
                ];
            }
        }
        $this->terminar('stock_global');


        // 🏬 Si vino stock por direcciones, limpiamos las diferencias cero
        $this->iniciar();
        if (isset($stock_data['stock_addresses']) && is_array($stock_data['stock_addresses'])) {
            $stock_changes = $this->purge_zero_stock_diffs($stock_data['stock_addresses'], $articulo_ya_creado);

            if (!empty($stock_changes)) {
                $cambios['stock_addresses'] = $stock_changes;
            }
        }
        $this->terminar('stock_addresses');


        if (!empty($cambios)) {

            // $this->log('SI Hubo Cambios');

            $cambios['id'] = $articulo_ya_creado->id;

            /*
             * BUG encontrado al implementar este prompt (grupo 296, prompt 01): tanto
             * __bar_code como __match_key se armaban mirando que campo estuviera
             * PRESENTE en $data, sin descartar los que son identificadores PENDIENTES
             * (heredados via la cascada, ver el bloque de mas arriba) -- que la fila
             * "traiga" un bar_code no significa que ese bar_code haya identificado a
             * este articulo; puede ser exactamente lo opuesto (el articulo se
             * identifico por sku/provider_code, y el bar_code se le esta ASIGNANDO).
             * Si dos filas del mismo lote comparten el MISMO bar_code pendiente para
             * DOS articulos distintos (F5 -> A3 via sku, F6 -> A4 via sku, ambas con
             * bar_code pendiente '7799204'), la entrada de F5 quedaba marcada
             * __match_key='bar_code|7799204' aunque su verdadero escalon fue sku. F6
             * entonces "encontraba" esa entrada en esta_repetido() (coincidencia de
             * bar_code) y se fusionaba con ella via merge_fila_duplicada() -- sin pasar
             * nunca por find_with_index() ni por la guarda
             * identificadores_asignados_en_chunk, aplicandole los datos de F6 a A3 en
             * vez de a A4. Excluir los campos pendientes de estas dos marcas hace que
             * reflejen el escalon que REALMENTE identifico la fila.
             */
            $campos_pendientes = array_keys($identificadores_pendientes);

            // Guardar bar_code para identificar este artículo si el mismo bar_code
            // vuelve a aparecer en el Excel (última fila gana).
            if (!empty($data['bar_code']) && !in_array('bar_code', $campos_pendientes, true)) {
                $cambios['__bar_code'] = $data['bar_code'];
            }

            /*
             * Marcador generico de "por que campo se identifico esta fila" (prompt 03,
             * grupo 265; escalon 'name' agregado en grupo 294, prompt 03, incidente
             * Servian): a diferencia de __bar_code (solo bar_code), __match_key cubre
             * tambien sku, provider_code y name, para que una repeticion posterior del
             * mismo identificador en el Excel (merge_fila_duplicada, o la guarda de
             * esta_repetido() para no reprocesar la fila) encuentre esta entrada sin
             * importar cual de los cuatro escalones la identifico. Misma prioridad que
             * esta_repetido(): bar_code, despues sku, despues provider_code, despues name.
             *
             * Por que hacia falta el escalon 'name': get_modified_fields() SOLO incluye
             * un campo en $cambios cuando CAMBIA respecto del valor ya guardado (linea
             * ~2064 de este archivo). Si dos filas del Excel actualizan el MISMO articulo
             * (no lo crean) y comparten un name que YA es el que tiene el articulo en
             * base, 'name' nunca entra a $cambios -- $art['name'] queda ausente en la
             * entrada encolada, y la comparacion literal de esta_repetido() (linea
             * ~1981, "!empty($art['name']) && $art['name'] === $data['name']") no tiene
             * con que comparar. La segunda fila no se detecta como repetida, procesa de
             * nuevo contra el MISMO articulo por su cuenta, y puede dejar un
             * StockMovement fantasma si su delta de stock no calza justo con 0 en ese
             * instante (bug real: reimportar dos veces el mismo Excel con un par de
             * nombres identicos en el mismo chunk generaba un movimiento de stock que no
             * correspondia a ningun cambio real).
             */
            $match_field = null;
            $match_value = null;

            if (!empty($data['bar_code']) && !in_array('bar_code', $campos_pendientes, true)) {
                $match_field = 'bar_code';
                $match_value = $data['bar_code'];
            } elseif (!empty($data['sku']) && !in_array('sku', $campos_pendientes, true)) {
                $match_field = 'sku';
                $match_value = $data['sku'];
            } elseif (!empty($data['provider_code']) && !in_array('provider_code', $campos_pendientes, true)) {
                $match_field = 'provider_code';
                $match_value = $data['provider_code'];
            } elseif (!empty($data['name'])) {
                $match_field = 'name';
                $match_value = ArticleIndexCache::normalize_name_for_match($data['name']);
            }

            if (!is_null($match_field)) {
                $cambios['__match_key'] = $match_field . '|' . $match_value;
            }

            /*
             * Numero de fila que dejo esta entrada en la cola vigente para este
             * articulo (prompt 03, grupo 265): la usa buscar_fila_origen_repetida()
             * para saber contra que fila reportar la PROXIMA repeticion.
             */
            $cambios['__fila_origen'] = $this->fila_actual;

            // $cambios['variants_data'] = []; // 👈

            $this->articulosParaActualizar[] = $cambios;

            // if (!empty($cambios) && $this->import_history_id && isset($articulo_ya_creado->id)) {
            //     ImportChangeRecorder::logUpdated($this->import_history_id, $articulo_ya_creado->id, $cambios);
            // }
        }  else {
            // $this->log('');
            // $this->log('NO HUBO CAMBIOS');
        }

        // return $cambios;
    }

    /**
     * Indica si una fila anterior del MISMO lote dejó un mínimo con valor pendiente de escribir para este
     * artículo (y, si se pasa `$address_id`, para esa sucursal). Mira la última entrada encolada del artículo
     * que trae el dato, que es la que gana al consolidar en ActualizarBBDD («última fila gana»).
     *
     * Sirve para que un blanco sobre un mínimo que ya era NULL pise el número pendiente de la fila anterior
     * sin inventar un cambio cuando no hay nada pendiente: contra NULL no hay diferencia, pero ese número sí
     * se iba a escribir.
     *
     * @param  int      $article_id
     * @param  int|null $address_id  null = mínimo general (`articles.stock_min`).
     * @return bool
     */
    protected function hay_minimo_pendiente_en_el_lote($article_id, $address_id = null)
    {
        return $this->minimo_pendiente_en_el_lote($article_id, $address_id) === 'numero';
    }

    /**
     * Contraparte de `hay_minimo_pendiente_en_el_lote()`: una fila anterior del MISMO lote dejó un blanco (vaciado
     * del mínimo) pendiente de escribir y es la que gana hasta ahora. Una fila posterior que vuelve al valor que el
     * artículo ya tiene en la base necesita viajar igual, porque contra la base no hay diferencia pero el blanco
     * pendiente lo dejaría en NULL.
     *
     * @param  int      $article_id
     * @param  int|null $address_id  null = mínimo general (`articles.stock_min`).
     * @return bool
     */
    protected function hay_minimo_vaciado_pendiente_en_el_lote($article_id, $address_id = null)
    {
        return $this->minimo_pendiente_en_el_lote($article_id, $address_id) === 'blanco';
    }

    /**
     * Qué dejó pendiente la última entrada encolada del artículo (y de la sucursal, si se pasa `$address_id`) que trae
     * el mínimo: 'numero', 'blanco' (vaciado) o null si ninguna lo trae.
     *
     * @param  int      $article_id
     * @param  int|null $address_id  null = mínimo general (`articles.stock_min`).
     * @return string|null
     */
    protected function minimo_pendiente_en_el_lote($article_id, $address_id = null)
    {
        $pendiente = null;

        foreach ($this->articulosParaActualizar as $entrada) {
            if (!isset($entrada['id']) || (int) $entrada['id'] !== (int) $article_id) {
                continue;
            }

            if (is_null($address_id)) {
                if (array_key_exists('stock_min', $entrada)) {
                    $pendiente = is_null($entrada['stock_min']) ? 'blanco' : 'numero';
                }
                continue;
            }

            if (!isset($entrada['stock_addresses']) || !is_array($entrada['stock_addresses'])) {
                continue;
            }
            foreach ($entrada['stock_addresses'] as $sa) {
                if (isset($sa['address_id']) && (int) $sa['address_id'] === (int) $address_id) {
                    if (!is_null($sa['stock_min'])) {
                        $pendiente = 'numero';
                    } else {
                        $pendiente = !empty($sa['limpiar_min']) ? 'blanco' : null;
                    }
                }
            }
        }

        return $pendiente;
    }

    /**
     * Aplica el criterio de precio de la mision 44 sobre los cambios de una fila que
     * actualiza un articulo YA EXISTENTE: gana la columna que el articulo ya tenia en
     * el sistema, y la que trae el Excel se saltea.
     *
     * Regla de Lucas (12/8/2026): "que en la importacion de Excel gane la columna que
     * ya estaba antes. Si ya tenia indicado un margen de ganancia el articulo en el
     * sistema y en el Excel viene seteado el precio manual, se saltea el precio manual.
     * Y viceversa."
     *
     * | El articulo en el sistema           | El Excel trae    | Que pasa                          |
     * |-------------------------------------|------------------|-----------------------------------|
     * | Margen propio (> 0)                 | price            | se saltea price, se registra      |
     * | Precio manual (> 0)                 | percentage_gain  | se saltea el margen, se registra  |
     * | Margen del proveedor (con costo)    | price            | se saltea price, se registra      |
     * | Ninguno de los dos                  | los dos a la vez | gana el margen, se saltea price   |
     *
     * El COSTO se evalua post-importacion, no pre: si la misma fila trae cost, el
     * articulo va a tener costo cuando la importacion termine, asi que el margen del
     * proveedor si va a ser aplicable. Mismo criterio para provider_id y para
     * apply_provider_percentage_gain, por si la fila los cambia.
     *
     * El margen y el precio del ARTICULO, en cambio, se leen de la base tal cual estan:
     * son justamente "lo que ya estaba", que es lo que la regla protege.
     *
     * @param  \App\Models\Article $articulo_ya_creado modelo completo traido por find_with_index()
     * @param  array               $data               datos crudos de la fila (para el valor a reportar)
     * @param  array               $cambios            salida de get_modified_fields()
     * @return array               los mismos cambios, sin las columnas salteadas
     */
    protected function aplicar_criterio_de_precio($articulo_ya_creado, array $data, array $cambios)
    {
        /*
         * Red de seguridad del cero. La normalizacion principal esta arriba, en el armado
         * de $data (ver procesar()), asi que en el camino normal esto no encuentra nada;
         * queda por si algun llamador arma $data por su cuenta. Un cero del Excel no es
         * "traer un valor": es el estado sucio que esta mision elimina.
         */
        foreach (['price', 'percentage_gain'] as $campo_numerico) {

            if (
                array_key_exists($campo_numerico, $cambios)
                && is_null(CriterioDePrecioHelper::normalizar($cambios[$campo_numerico]))
            ) {
                $cambios = $this->descartar_campo_de_cambios($cambios, $campo_numerico);
            }
        }

        $trae_price           = array_key_exists('price', $cambios);
        $trae_percentage_gain = array_key_exists('percentage_gain', $cambios);

        if (!$trae_price && !$trae_percentage_gain) {
            return $cambios;
        }

        $id_articulo = isset($articulo_ya_creado->id) ? $articulo_ya_creado->id : null;

        /*
         * Lo que ya dejo encolado OTRA fila de este mismo Excel para este mismo articulo.
         *
         * Sin esto, dos filas que apuntan al mismo articulo (mismo bar_code, o el merge de
         * "ultima fila gana") evaluaban las dos contra la base: la primera encolaba el
         * margen, la segunda releia el articulo TODAVIA sin margen -- merge_fila_duplicada()
         * hace Article::find(), que no ve la cola -- y encolaba el precio. El merge por id
         * de ActualizarBBDD fusiona las claves de las dos entradas, asi que se escribian las
         * DOS columnas y setFinalPrice() despues borraba el precio: el updated_props del
         * historial quedaba diciendo que el precio cambio cuando termino en null, que es
         * justo lo que este bloque existe para impedir.
         */
        $pendiente = ($id_articulo && isset($this->criterio_pendiente_por_articulo[$id_articulo]))
                        ? $this->criterio_pendiente_por_articulo[$id_articulo]
                        : [];

        $percentage_gain_actual = array_key_exists('percentage_gain', $pendiente)
                                    ? $pendiente['percentage_gain']
                                    : $articulo_ya_creado->percentage_gain;

        $price_actual = array_key_exists('price', $pendiente)
                            ? $pendiente['price']
                            : $articulo_ya_creado->price;

        /* Valores que van a quedar DESPUES de aplicar esta fila (y las anteriores del chunk). */
        $cost_resultante = array_key_exists('cost', $cambios)
                            ? $cambios['cost']
                            : (array_key_exists('cost', $pendiente) ? $pendiente['cost'] : $articulo_ya_creado->cost);

        $provider_id_resultante = array_key_exists('provider_id', $cambios)
                                    ? $cambios['provider_id']
                                    : $articulo_ya_creado->provider_id;

        $apply_provider_resultante = array_key_exists('apply_provider_percentage_gain', $cambios)
                                        ? $cambios['apply_provider_percentage_gain']
                                        : $articulo_ya_creado->apply_provider_percentage_gain;

        $provider = $this->provider_para_criterio($provider_id_resultante);

        $modo = CriterioDePrecioHelper::resolver(
            $percentage_gain_actual,
            $price_actual,
            $cost_resultante,
            $apply_provider_resultante,
            is_null($provider) ? null : $provider->percentage_gain
        );

        /* El articulo ya se maneja por margen: el precio del Excel no se aplica. */
        if (CriterioDePrecioHelper::es_margen($modo) && $trae_price) {
            $cambios = $this->saltear_columna_de_precio($cambios, $data, 'price');
            return $this->recordar_criterio_pendiente($id_articulo, $cambios, $percentage_gain_actual, $price_actual, $cost_resultante);
        }

        /* El articulo ya se maneja por precio manual: el margen del Excel no se aplica. */
        if ($modo === CriterioDePrecioHelper::PRECIO_MANUAL && $trae_percentage_gain) {
            $cambios = $this->saltear_columna_de_precio($cambios, $data, 'percentage_gain');
            return $this->recordar_criterio_pendiente($id_articulo, $cambios, $percentage_gain_actual, $price_actual, $cost_resultante);
        }

        /*
         * El articulo no tenia ninguno de los dos y el Excel trae los dos. No hay "lo
         * que ya estaba", asi que la desempata una decision: gana el margen, porque es
         * lo que setFinalPrice() va a hacer igual (pone price en null cuando hay margen
         * propio). Registrar lo contrario seria avisarle al usuario algo que el sistema
         * despues no cumple.
         */
        if ($modo === CriterioDePrecioHelper::NINGUNO && $trae_price && $trae_percentage_gain) {
            $cambios = $this->saltear_columna_de_precio($cambios, $data, 'price');
            return $this->recordar_criterio_pendiente($id_articulo, $cambios, $percentage_gain_actual, $price_actual, $cost_resultante);
        }

        return $this->recordar_criterio_pendiente($id_articulo, $cambios, $percentage_gain_actual, $price_actual, $cost_resultante);
    }

    /**
     * Guarda con que margen, precio y costo va a quedar este articulo despues de aplicar
     * la fila, para que otra fila del mismo chunk que apunte al MISMO articulo decida con
     * ese estado y no con el de la base, que a esa altura ya quedo viejo.
     *
     * @param  mixed $id_articulo
     * @param  array $cambios
     * @param  mixed $percentage_gain_actual margen vigente antes de esta fila
     * @param  mixed $price_actual           precio vigente antes de esta fila
     * @param  mixed $cost_resultante        costo que va a quedar
     * @return array los mismos cambios, sin tocar
     */
    protected function recordar_criterio_pendiente($id_articulo, array $cambios, $percentage_gain_actual, $price_actual, $cost_resultante)
    {
        if (is_null($id_articulo)) {
            return $cambios;
        }

        $this->criterio_pendiente_por_articulo[$id_articulo] = [
            'percentage_gain' => array_key_exists('percentage_gain', $cambios) ? $cambios['percentage_gain'] : $percentage_gain_actual,
            'price'           => array_key_exists('price', $cambios) ? $cambios['price'] : $price_actual,
            'cost'            => $cost_resultante,
        ];

        return $cambios;
    }

    /**
     * Saca del cambio la columna de precio salteada y deja constancia de la fila.
     *
     * @param  array  $cambios
     * @param  array  $data   datos crudos de la fila, de donde sale el valor a reportar
     * @param  string $campo  'price' | 'percentage_gain'
     * @return array
     */
    protected function saltear_columna_de_precio(array $cambios, array $data, $campo)
    {
        $valor_del_excel = array_key_exists($campo, $data)
                            ? $data[$campo]
                            : (array_key_exists($campo, $cambios) ? $cambios[$campo] : null);

        $this->registrar_columna_de_precio_ignorada(
            $this->fila_actual,
            $campo,
            $valor_del_excel,
            isset($data['name']) ? $data['name'] : null
        );

        return $this->descartar_campo_de_cambios($cambios, $campo);
    }

    /**
     * Saca un campo de $cambios junto con su __diff__.
     *
     * Los dos tienen que irse juntos: la entrada de $cambios se serializa tal cual en el
     * updated_props del historial (ArticleImportHelper::guardar_articulos_actualizados()) y
     * de ahi lo lee el rollback (RollbackArticleImportHistory). Sacar uno sin el otro deja
     * el historial describiendo un cambio que no ocurrio.
     *
     * @param  array  $cambios
     * @param  string $campo
     * @return array
     */
    protected function descartar_campo_de_cambios(array $cambios, $campo)
    {
        unset($cambios[$campo]);
        unset($cambios['__diff__' . $campo]);

        return $cambios;
    }

    /**
     * Proveedor de un articulo, cacheado por provider_id dentro del chunk.
     *
     * @param  mixed $provider_id
     * @return \App\Models\Provider|null
     */
    protected function provider_para_criterio($provider_id)
    {
        if (is_null($provider_id) || $provider_id === '' || (int) $provider_id === 0) {
            return null;
        }

        $key = (int) $provider_id;

        if (!array_key_exists($key, $this->provider_cache_criterio)) {
            $this->provider_cache_criterio[$key] = Provider::select('id', 'percentage_gain')->find($key);
        }

        return $this->provider_cache_criterio[$key];
    }

    /**
     * Busca la fila que HASTA AHORA figura como "ganadora" para el identificador
     * ($campo, $valor) de esta repetición, para poder reportar contra ella el
     * conflicto de sobrescritura (prompt 03, grupo 265).
     *
     * Recorre articulosParaCrear y articulosParaActualizar con la MISMA regla de
     * igualdad que esta_repetido() (no una comparación distinta), y se queda con el
     * __fila_origen de la ÚLTIMA entrada que matchea, no la primera: si esta es ya
     * la tercera-o-más repetición del mismo identificador, la entrada vigente en la
     * cola es la que dejó la repetición anterior, no la fila original del Excel.
     *
     * @param  string|null $campo escalon detectado por esta_repetido() ('id'|'bar_code'|'sku'|'provider_code'|'name'|null)
     * @param  mixed        $valor valor de ese campo en la fila actual
     * @param  array        $data  datos completos de la fila actual (para esta_repetido())
     * @return int|null
     */
    protected function buscar_fila_origen_repetida($campo, $valor, array $data)
    {
        $fila_origen = null;

        foreach ($this->articulosParaCrear as $art) {
            if ($this->esta_repetido($data, $art) && isset($art['__fila_origen'])) {
                $fila_origen = $art['__fila_origen'];
            }
        }

        if (!is_null($fila_origen)) {
            return $fila_origen;
        }

        foreach ($this->articulosParaActualizar as $art) {
            if ($this->esta_repetido($data, $art) && isset($art['__fila_origen'])) {
                $fila_origen = $art['__fila_origen'];
            }
        }

        return $fila_origen;
    }

    /**
     * Cuando el identificador (bar_code, sku, provider_code o name) de la fila actual ya fue
     * procesado en una fila anterior del mismo Excel, actualiza el artículo ya encolado
     * con los datos de esta fila (última fila gana, generalizado a los tres escalones
     * que soportan merge — prompt 03, grupo 265; antes solo bar_code).
     *
     * Si el artículo es nuevo (pendiente de INSERT), reutiliza merge_fila_en_articulo_para_crear_pendiente.
     * Si el artículo ya existía en BD, recarga el Article REAL desde la base y delega en
     * procesar_articulo_ya_creado() (no un merge superficial de arrays): así no se pierde
     * el cálculo de diffs de stock/price_types que ese método ya hace.
     *
     * @param  array  $data  datos de la fila actual
     * @param  mixed  $row   fila cruda del Excel
     * @param  string $campo 'bar_code'|'sku'|'provider_code'|'name'
     * @return void
     */
    protected function merge_fila_duplicada(array $data, $row, string $campo): void
    {
        $valor = isset($data[$campo]) ? $data[$campo] : null;
        if ($campo === 'name') {
            $valor = ArticleIndexCache::normalize_name_for_match($valor);
        }

        if (empty($valor)) {
            $this->log('merge_fila_duplicada: valor vacio para campo ' . $campo . ', se omite');
            return;
        }

        /*
         * $index['bar_codes']/['skus']/['provider_codes'] guardan una LISTA de
         * article_ids (no un escalar) para poder detectar duplicados ambiguos en
         * find_with_index(). Acá solo nos interesa encontrar el id "fake" (artículo
         * nuevo de este mismo import) si está presente entre los ids que matchean;
         * ArticleIndexCache::index_entry_to_ids soporta tanto el formato viejo
         * (escalar) como el nuevo (lista). provider_codes está anidado por
         * provider_id (ver ArticleIndexCache::purgar_fake_del_indice()).
         */
        $ids_en_indice = [];

        if ($campo === 'bar_code') {
            $ids_en_indice = ArticleIndexCache::index_entry_to_ids($this->article_index['bar_codes'][$valor] ?? null);
        } elseif ($campo === 'sku') {
            $ids_en_indice = ArticleIndexCache::index_entry_to_ids($this->article_index['skus'][$valor] ?? null);
        } elseif ($campo === 'name') {
            $ids_en_indice = ArticleIndexCache::index_entry_to_ids($this->article_index['names'][$valor] ?? null);
        } elseif ($campo === 'provider_code') {
            $provider_id_idx = !is_null($data['provider_id'] ?? null)
                ? (int) $data['provider_id']
                : (!is_null($this->provider_id) ? (int) $this->provider_id : null);

            $ids_en_indice = ArticleIndexCache::index_entry_to_ids(
                $this->article_index['provider_codes'][$provider_id_idx][$valor] ?? null
            );
        }

        $fake_id_en_indice = null;
        foreach ($ids_en_indice as $id_val) {
            if (strncmp((string) $id_val, 'fake_', strlen('fake_')) === 0) {
                $fake_id_en_indice = (string) $id_val;
                break;
            }
        }

        // --- 1. Es un fake (artículo nuevo pendiente de INSERT en este import) ---
        if (!is_null($fake_id_en_indice)) {

            $fake_article = ArticleIndexCache::get_runtime_fake_article((int) $this->user->id, $fake_id_en_indice);

            if ($fake_article instanceof \App\Models\Article) {
                $this->merge_fila_en_articulo_para_crear_pendiente($fake_article, $data, $row);
                $this->log('merge_fila_duplicada: ' . $campo . '=' . $valor . ' actualizado via merge_fila_en_articulo_para_crear_pendiente (fake_id=' . $fake_id_en_indice . ')');
                return;
            }

            $this->log('merge_fila_duplicada: WARNING — fake_id=' . $fake_id_en_indice . ' no encontrado en runtime para ' . $campo . '=' . $valor);
            return;
        }

        // --- 2. Es un artículo real de BD, ya encolado en articulosParaActualizar ---
        $match_key_buscado = $campo . '|' . $valor;

        /*
         * TODOS los articulos que esa clave dejo encolados, no uno solo.
         *
         * 🔴 Hasta el 2/9/2026 esto se quedaba con la ULTIMA entrada que matcheaba y
         * reprocesaba UN articulo. Con un provider_code que en la base pertenece a VARIOS
         * articulos y la opcion "Actualizar todos los articulos que tengan ese codigo"
         * (permitir_provider_code_repetido = 1), la primera fila del Excel encola una
         * entrada por cada articulo matcheado -- y la segunda fila repetida le aplicaba sus
         * datos a uno solo. Resultado: la mitad de los articulos quedaba con la fila vieja,
         * mientras el reporte de sobrescritura le decia al usuario que la ultima habia
         * ganado. Las dos opciones prometen lo contrario: "actualiza TODOS los que tengan
         * ese codigo" + "queda la informacion de la ULTIMA aparicion".
         *
         * Se deduplica por article_id porque procesar_articulo_ya_creado() APPENDEA una
         * entrada nueva por fila en vez de pisar la anterior (ver el comentario de abajo):
         * el mismo articulo aparece varias veces en la cola y no hay que reprocesarlo dos
         * veces por eso.
         *
         * Lo encontro el chequeo independiente de la mision fix-ultima-gana-con-actualizar-todos,
         * y era una regresion introducida por esa misma mision: antes del arreglo del escalon 4,
         * la segunda fila ni siquiera se detectaba como repetida y volvia a pasar por
         * find_with_index(), que si actualizaba a los dos. Lo cubre
         * RepetidosConPermitirRepetidoTest::test_repetido_en_archivo_y_en_base_actualiza_los_dos_con_la_ultima_fila.
         */
        $ids_encontrados = [];

        foreach ($this->articulosParaActualizar as $art) {

            $coincide = false;

            if ($campo === 'bar_code' && isset($art['__bar_code']) && $art['__bar_code'] === $valor) {
                $coincide = true;
            } elseif (isset($art['__match_key']) && $art['__match_key'] === $match_key_buscado) {
                $coincide = true;
            }

            if ($coincide && !empty($art['id'])) {
                $ids_encontrados[(int) $art['id']] = true;
            }
        }

        if (empty($ids_encontrados)) {
            $this->log('merge_fila_duplicada: WARNING — ' . $campo . '=' . $valor . ' no encontrado en ninguna cola');
            return;
        }

        foreach (array_keys($ids_encontrados) as $article_id) {

            /*
             * Recargar el Article REAL desde BD (no un array_merge superficial) para no
             * perder el calculo de diffs de stock/price_types de procesar_articulo_ya_creado().
             * Ese método hace un push() de una entrada NUEVA a articulosParaActualizar (no
             * pisa la entrada anterior in-place): es intencional, ActualizarBBDD::
             * merge_articulos_para_actualizar_ultima_fila_gana() ya fusiona por id con
             * "última fila gana" antes de armar el UPDATE. Lo que hay que garantizar acá
             * es que la entrada vigente para este id quede marcada con __match_key y
             * __fila_origen correctos, para que buscar_fila_origen_repetida() encadene
             * bien la PRÓXIMA repetición (ver bloque de abajo).
             */
            $articulo_real = \App\Models\Article::find($article_id);

            if (is_null($articulo_real)) {
                $this->log('merge_fila_duplicada: WARNING — articulo id=' . $article_id . ' no encontrado en BD para ' . $campo . '=' . $valor);
                continue;
            }

            $this->procesar_articulo_ya_creado($articulo_real, $data, $row);

            /*
             * FIX (prompt 03, grupo 265, corrección de checker): procesar_articulo_ya_creado()
             * ya deja __match_key/__fila_origen en la entrada que appendea SI hubo cambios
             * (get_modified_fields no vacío). Si no hubo cambios, no se appendeó nada nuevo
             * y la entrada vigente sigue siendo la anterior con su __fila_origen viejo: se
             * re-marca acá explícitamente para que la fila actual quede como origen vigente
             * de todas formas (esta fila "ganó" la repetición aunque no haya cambiado ningún
             * valor concreto).
             */
            $idx_final = null;
            foreach ($this->articulosParaActualizar as $idx => $art) {
                if ((int) ($art['id'] ?? 0) === (int) $article_id) {
                    // Última entrada con este id: la recién appendeada, o la única si no hubo cambios.
                    $idx_final = $idx;
                }
            }

            if (!is_null($idx_final)) {
                $this->articulosParaActualizar[$idx_final]['__match_key'] = $match_key_buscado;
                $this->articulosParaActualizar[$idx_final]['__fila_origen'] = $this->fila_actual;
            }

            $this->log('merge_fila_duplicada: ' . $campo . '=' . $valor . ' reprocesado via procesar_articulo_ya_creado (id=' . $article_id . ')');
        }
    }

    /**
     * Convierte el valor de una columna del Excel a un booleano entero (1 o 0).
     *
     * Acepta variantes habituales de "sí" y "no" (Si/Sí/S/1/yes/true/verdadero y No/N/0/false/falso).
     * Si la celda está vacía o el valor no coincide con ninguna variante conocida, retorna el default.
     *
     * @param  array  $row          Fila del Excel en proceso.
     * @param  string $column_name  Clave de la columna en el mapeo de importación.
     * @param  int    $default      Valor por defecto (0 o 1) cuando no hay dato reconocible.
     * @return int                  1 (verdadero) o 0 (falso).
     */
    private function get_boolean_column($row, string $column_name, int $default = 0): int
    {
        // Valor crudo de la celda según el mapeo de columnas.
        $value = ImportHelper::getColumnValue($row, $column_name, $this->columns);

        if (is_null($value)) {
            return $default;
        }

        // Normalizamos a minúsculas y sin espacios para comparar contra los conjuntos aceptados.
        $normalized = strtolower(trim((string)$value));

        if (in_array($normalized, ['si', 'sí', 's', '1', 'yes', 'y', 'true', 'verdadero'], true)) {
            return 1;
        }

        if (in_array($normalized, ['no', 'n', '0', 'false', 'falso'], true)) {
            return 0;
        }

        return $default;
    }

    function get_cost_in_dollars($row) {
        $cost_in_dollars = 0;

        $moneda = ImportHelper::getColumnValue($row, 'moneda', $this->columns);

        if (is_null($moneda)) {
            return $cost_in_dollars;
        }

        $valor = strtolower(trim((string) $moneda));

        /*
         * Valores reconocidos como "costo en dólares = verdadero":
         * USD, u$s, dolar, dólar, dolares, dólares, dollar, dollars, 1, true, si, sí, s, yes, y
         * Todo lo demás (peso, pesos, ars, 0, no, false, etc.) se toma como falso.
         */
        $valores_dolar = [
            'usd', 'u$s',
            'dolar', 'dólar', 'dolares', 'dólares', 'dollar', 'dollars',
            '1', 'true', 'si', 'sí', 's', 'yes', 'y',
        ];

        if (in_array($valor, $valores_dolar, true)) {
            $this->log('Costo en dolares');
            $cost_in_dollars = 1;
        }

        return $cost_in_dollars;
    }


    function ya_estaba_en_el_excel($data) {

        // Verificamos si ya existe un artículo con este identificador en el mismo archivo
        // Mismo orden que esta_repetido(). El nombre también puede faltar: el mapeo puede no traer esa columna.
        $key = $data['id'] ?? $data['bar_code'] ?? $data['sku'] ?? $data['provider_code'] ?? $data['name'] ?? null;


        if ($key) {

            $ya_en_para_crear = false;
            $ya_en_para_actualizar = false;

            foreach ($this->articulosParaCrear as $index => $art) {

                if ($this->esta_repetido($data, $art)) {
                    $ya_en_para_crear = true;
                    break;
                }
            }

            if (!$ya_en_para_crear) {
                // $this->log('Se va a chequear si ya esta para actualizar dentro de '.count($this->articulosParaActualizar).' articulosParaActualizar');
                foreach ($this->articulosParaActualizar as $index => $art) {

                    if ($this->esta_repetido($data, $art)) {
                        
                        $ya_en_para_actualizar = true;
                        break;
                    }
                }
            }

            // Si ya lo teníamos en memoria, evitamos reprocesar
            if ($ya_en_para_crear || $ya_en_para_actualizar) {
                return true;
            }
            return false;
        }
    }

    /**
     * Decide si dos filas del MISMO Excel representan al mismo producto.
     *
     * Cadena de escalones, igual en espiritu a la de referencia del lado de la base
     * (ArticleIndexCache::find_with_index()): cada escalon, si el campo tiene valor
     * en $data, decide y devuelve sin caer al siguiente.
     *
     *   1) id            -> compara. return.
     *   2) bar_code      -> compara. return.
     *   3) sku           -> compara. return.
     *   4) provider_code -> compara. return.
     *   5) name          -> solo se alcanza si la fila NO trae provider_code.
     *
     * 🔴 NINGUN escalon mira aca la configuracion. Este metodo DETECTA que dos filas
     * son el mismo producto; QUE HACER con esa deteccion se decide una capa mas
     * arriba, en procesar() (ver $tratar_repeticion_como_producto_distinto, que lee
     * filas_repetidas_del_archivo). Hasta el 2/9/2026 el escalon 4 estaba condicionado
     * por permitir_provider_code_repetido y ese era un defecto: ese flag responde otra
     * pregunta -- "el codigo puede estar repetido entre articulos que YA EXISTEN en la
     * base" -- y apagaba la deteccion DENTRO del archivo. Detalle abajo, en el escalon 4.
     *
     * Comparacion con === (no ==): los codigos vienen como string desde el Excel y
     * un == haria que '0012' y '12' matcheen.
     */
    function esta_repetido($data, $art) {

        $repetido = false;

        // Aseguramos boolean real por si el .env viene como string
        $codigos_repetidos = $this->permitir_provider_code_repetido;

        // 1) Coincidencia por ID
        if (!empty($data['id'])) {

            if (isset($art['id']) && $art['id'] === $data['id']) {
                // $this->log('Ya esta para crear, id: '.$art['id'].' = '.$data['id']);
                $this->escalon_repeticion = 'id';
                return true;
            }
            return false;
        }

        // 2) Coincidencia por bar_code
        if (!empty($data['bar_code'])) {

            /*
             * $art['bar_code'] no siempre está presente: get_modified_fields() salta
             * bar_code de $cambios cuando no hay columna 'numero' (id) en el Excel
             * (es la regla de "bar_code solo se edita si vino un id explícito"), así
             * que un artículo YA EXISTENTE encolado para actualizar puede no tener esa
             * clave aunque su bar_code no haya cambiado. __match_key es el marcador
             * genérico que procesar_articulo_ya_creado() deja SIEMPRE (prompt 03,
             * grupo 265) y no depende de si el campo se considera "modificado".
             *
             * BUG encontrado al implementar el prompt 01 del grupo 296: el fallback
             * de abajo (comparar contra $art['bar_code'] crudo) se usaba SIEMPRE, aun
             * cuando $art SÍ tenía __match_key con un valor DISTINTO. Eso hacía que un
             * bar_code asignado a otro artículo por herencia de la cascada (pendiente,
             * no la identidad real de esa fila -- ver procesar_articulo_ya_creado())
             * disparara un falso "repetido" contra una fila que en realidad matcheaba
             * por sku a un artículo distinto. Ahora, si __match_key está presente, es
             * la única fuente de verdad: el fallback crudo queda reservado para
             * cuando __match_key ni siquiera existe.
             */
            if (isset($art['__match_key'])) {
                if ($art['__match_key'] === ('bar_code|' . $data['bar_code'])) {
                    $this->escalon_repeticion = 'bar_code';
                    return true;
                }
                return false;
            }

            if (isset($art['bar_code']) && $art['bar_code'] === $data['bar_code']) {
                // $this->log('Ya esta para crear, bar_code: '.$data['bar_code']);
                $this->escalon_repeticion = 'bar_code';
                return true;
            }
            return false;
        }

        // 3) Coincidencia por sku
        if (!empty($data['sku'])) {

            // Ver comentario del escalón bar_code: mismo motivo y misma prioridad de __match_key.
            if (isset($art['__match_key'])) {
                if ($art['__match_key'] === ('sku|' . $data['sku'])) {
                    $this->escalon_repeticion = 'sku';
                    return true;
                }
                return false;
            }

            if (isset($art['sku']) && $art['sku'] === $data['sku']) {
                // $this->log('Ya esta para crear, sku: '.$data['sku']);
                $this->escalon_repeticion = 'sku';
                return true;
            }
            return false;
        }

        /*
         * 4) Coincidencia por provider_code dentro del MISMO archivo.
         *
         * 🔴 NO volver a colgar este escalon de permitir_provider_code_repetido. Lo estuvo hasta
         * el 2/9/2026 y ese era el defecto: elegir "Es el mismo producto, cargado mas de una vez"
         * (filas_repetidas_del_archivo = ultima_gana) junto con "Actualizar todos los articulos
         * que tengan ese codigo" (que viaja como permitir_provider_code_repetido = 1) NO fusionaba
         * las filas repetidas -- creaba una por fila, al reves de lo que la pantalla promete.
         * Son dos preguntas distintas: ese flag habla de la BASE (¿el codigo puede estar repetido
         * entre articulos que ya existen?) y este metodo decide sobre el ARCHIVO (¿estas dos filas
         * son el mismo producto?). La pregunta del archivo la contesta filas_repetidas_del_archivo
         * y se aplica en procesar(), no aca.
         *
         * 🔴 Y tampoco condicionarlo por filas_repetidas_del_archivo === 'ultima_gana', que es la
         * simplificacion tentadora y parece la correccion natural: apagar el escalon con
         * 'productos_distintos' NO devuelve la fila al camino "no repetida", la hace caer al
         * escalon 5 (name), donde dos filas con el mismo nombre se marcan repetidas y procesar()
         * las DESCARTA (bucket fila_repetida_en_excel, gana la primera) -- exactamente lo contrario
         * de lo que el usuario pidio. Con la deteccion siempre prendida, las cuatro combinaciones
         * de (permitir_provider_code_repetido x filas_repetidas_del_archivo) dan bien.
         *
         * Medido el 2/9/2026: 07_repetidos_en_el_archivo.xlsx NO alcanza para cubrir esto (sus
         * filas repetidas tienen nombres DISTINTOS, asi que la variante equivocada quedaria verde
         * por suerte del fixture). Lo cubre 18_pc_repetido_mismo_nombre.xlsx, en
         * RepetidosConPermitirRepetidoTest.
         */
        if (!empty($data['provider_code'])) {

            // Ver comentario del escalón bar_code: mismo motivo y misma prioridad de __match_key.
            if (isset($art['__match_key'])) {
                if ($art['__match_key'] === ('provider_code|' . $data['provider_code'])) {
                    $this->escalon_repeticion = 'provider_code';
                    return true;
                }
                return false;
            }

            if (!empty($art['provider_code']) && $art['provider_code'] === $data['provider_code']) {
                // $this->log('Ya esta para crear, provider_code: '.$data['provider_code']);
                $this->escalon_repeticion = 'provider_code';
                return true;
            }
            return false;
        }

        // Sin códigos, el nombre usa el mismo criterio que el índice (conserva pulgadas y signos).
        if (!empty($data['name'])) {
            $nombre = ArticleIndexCache::normalize_name_for_match($data['name']);
            $ids = ArticleIndexCache::index_entry_to_ids($this->article_index['names'][$nombre] ?? null);
            if (count(array_unique($ids)) > 1) {
                return false;
            }
            $coincide = isset($art['__match_key'])
                ? $art['__match_key'] === 'name|' . $nombre
                : (!empty($art['name']) && ArticleIndexCache::normalize_name_for_match($art['name']) === $nombre);
            if ($coincide) {
                $this->escalon_repeticion = 'name';
                return true;
            }
        }

        return $repetido;
    }

    /**
     * Campos de texto que get_modified_fields() guarda tal cual vinieron (ver ahí): códigos y
     * textos que pueden ser numéricos con ceros a la izquierda o con puntos.
     */
    const CAMPOS_DE_TEXTO_SIN_NORMALIZAR = ['provider_code', 'sku', 'bar_code', 'name', 'descripcion', 'contenido'];

    private function get_modified_fields($existing, array $data): array
    {
        $modified = [];

        foreach ($data as $key => $value) {
            // ignorar campos que no queremos comparar
            if (in_array($key, ['id', 'created_at', 'updated_at'])) continue;

            /*
             * bar_code es la clave de identidad natural del artículo.
             * Solo se permite actualizarlo si la columna 'numero' (ID) estaba
             * presente en el Excel — es decir, si el artículo fue identificado
             * por su ID y el usuario quiso cambiar explícitamente el código de barras.
             * Si no hay ID en $data, el bar_code fue usado para IDENTIFICAR el
             * artículo (no para modificarlo) y debe quedar intacto.
             */
            if ($key === 'bar_code' && empty($data['id'])) continue;

            if (
                $key == 'provider_id'
                && !$this->actualizar_proveedor
            ) {
                // $this->log('No se agrego provider_id porque actualizar_proveedor: '.$this->actualizar_proveedor);
                continue;
            }

            /*
             * Misión historial-precios-proveedor (P6): si el titular NO cambia (actualizar_proveedor
             * apagado) y la fila es de otro proveedor, el código de proveedor del artículo conserva el
             * del titular. El de este proveedor queda en el pivot article_provider, que se escribe igual.
             * Antes `articles.provider_code` pasaba a ser el de la fila aunque el titular siguiera siendo otro.
             */
            if (
                $key == 'provider_code'
                && !$this->actualizar_proveedor
                && !is_null($existing->provider_id)
                && !empty($data['provider_id'])
                && $existing->provider_id != $data['provider_id']
            ) {
                continue;
            }

            // Valor nuevo normalizado
            $new = $this->normalize_value_for_comparison($value);

            /*
             * Prompt 310: celda vacía (normalize_value_for_comparison la deja en null) pero la
             * columna tiene el flag "permitir_valores_en_blanco" activo para este prop_key.
             * En ese caso NO se omite: se fuerza blanco/cero explícito.
             */
            $forzar_blanco = isset($this->forced_blank_props[$key]);

            // Si el modelo no tiene esa propiedad, lo tratamos como virtual

            if (!array_key_exists($key, $existing->getAttributes())) {
                if (!is_null($new)) {
                    $modified[$key] = $new;
                    $this->log('Agregando a la fuerza '.$key.' con el valor: '.$new);
                }
                continue;
            }

            // Valor viejo normalizado
            $old = $this->normalize_value_for_comparison($existing->$key);

            if (is_null($new) && $forzar_blanco && $key === 'stock_min') {
                // Misión stock-minimo-alertas-e-import: el mínimo general vacío con la opción encendida queda
                // en blanco (NULL), no en 0. Comparación estricta: un 0 existente también pasa a blanco.
                if (is_null($existing->$key)) {
                    // Ya era NULL: no hay cambio, salvo que una fila anterior del lote deje un número pendiente.
                    // Entonces viaja un NULL explícito, sin diff, para que la última fila gane al consolidar.
                    if (!empty($existing->id) && $this->hay_minimo_pendiente_en_el_lote($existing->id)) {
                        $modified[$key] = null;
                    }
                    continue;
                }

                $modified[$key] = null;
                $modified["__diff__{$key}"] = [
                    'old' => $existing->$key,
                    'new' => null,
                ];
                continue;
            }

            if (is_null($new) && $forzar_blanco) {
                // Campos numéricos pasan a 0; el resto (texto) queda en blanco (null).
                $new = is_numeric($old) ? 0 : null;

                if ($old == $new) continue; // ya estaba en blanco/cero, no hay cambio real

                $modified[$key] = $new;
                $modified["__diff__{$key}"] = [
                    'old' => $existing->$key,
                    'new' => $new,
                ];
                continue;
            }


            // Mínimo general que vuelve EXPLÍCITAMENTE al valor original después de un blanco de una fila anterior del
            // lote: contra la base no hay diferencia, pero el blanco pendiente lo dejaría en NULL. Viaja el valor, sin
            // diff, para que la última fila gane (ActualizarBBDD descarta el diff del blanco al consolidar).
            if (
                $key === 'stock_min'
                && !is_null($new)
                && $old == $new
                && !empty($existing->id)
                && $this->hay_minimo_vaciado_pendiente_en_el_lote($existing->id)
            ) {
                $modified[$key] = $new;
                continue;
            }

            // Si son iguales (tras normalizar), no hay cambio
            if ($old == $new || is_null($new)) continue;

            /*
             * Si llegaron hasta acá, es porque realmente cambió.
             *
             * Misión importacion-formula-precio (20/11/2026): en los campos de TEXTO se guarda el
             * valor tal cual vino, no el normalizado para comparar. normalize_value_for_comparison()
             * pasa todo lo numérico a float, y un código de proveedor «0054» se guardaba «54» al
             * actualizar un artículo (al crear no pasaba: el alta usa $data directo).
             */
            $modified[$key] = in_array($key, self::CAMPOS_DE_TEXTO_SIN_NORMALIZAR, true)
                ? trim((string) $value)
                : $new;
            $modified["__diff__{$key}"] = [
                'old' => $existing->$key,
                'new' => $value,
            ];
        }

        // Evitamos forzar update por provider_id
        // unset($modified['provider_id'], $modified['__diff__provider_id']);

        return $modified;
    }

    /**
     * Normaliza valores para comparación (números, booleanos, strings, etc.)
     */
    private function normalize_value_for_comparison($v)
    {
        // Nulls
        if (is_null($v)) return null;

        // Booleanos (de Excel o BD)
        if (in_array($v, [true, false, 1, 0, '1', '0', 'true', 'false', 'TRUE', 'FALSE'], true)) {
            return filter_var($v, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        }

        // Numéricos
        if (is_numeric($v)) {
            return (float)$v;
        }

        // Strings vacíos → null
        if (is_string($v)) {
            $v = trim($v);
            return $v === '' ? null : $v;
        }

        return $v;
    }

    /**
     * Precision real de las columnas numericas de `articles` (grupo 229, prompt 07).
     * Formato: campo => [digitos_enteros_maximos, decimales].
     *
     * Los enteros maximos salen de (precision - scale) de la definicion DECIMAL real
     * de cada columna, verificada en produccion. Si se toca una migracion que cambie
     * estas columnas, hay que actualizar este mapa.
     */
    protected static $numeric_precision = [
        'cost'                   => [16, 6],   // decimal(22,6)
        'costo_real'             => [16, 6],   // decimal(22,6)
        'costo_mano_de_obra'     => [16, 6],   // decimal(22,6)
        'price'                  => [20, 2],   // decimal(22,2)
        'final_price'            => [20, 2],   // decimal(22,2)
        'percentage_gain'        => [6,  2],   // decimal(8,2)
        'percentage_gain_blanco' => [14, 2],   // decimal(16,2)
        'final_price_blanco'     => [28, 2],   // decimal(30,2)
        'stock'                  => [10, 2],   // decimal(12,2)
        'medida'                 => [8,  4],   // decimal(12,4)
        'stock_min'              => [10, 0],   // int
        'unidades_individuales'  => [10, 0],   // int
        'unidades_por_bulto'     => [10, 0],   // int
    ];

    /**
     * Nucleo compartido del parseo numerico robusto: castea con parseNumericValue()
     * (que ya resuelve la ambiguedad punto/coma), redondea a los decimales admitidos
     * y valida el rango real de la columna. Nunca lanza excepcion y nunca devuelve
     * null en silencio: el resultado siempre indica si fue ok o por que fallo.
     *
     * Usado tanto por get_number_for_field() (precision real por columna) como por
     * get_number() (wrapper legacy, precision fija recibida por parametro).
     *
     * @param  mixed  $number               Valor crudo de la celda.
     * @param  int    $max_enteros          Cantidad maxima de digitos enteros permitidos.
     * @param  int    $decimales            Cantidad de decimales a los que se redondea.
     * @param  string $interpretacion_punto Modo de interpretacion del punto ambiguo
     *   (grupo 239, prompt 04): 'auto' | 'siempre_miles' | 'siempre_decimal'. Se
     *   propaga tal cual a ImportHelper::parseNumericValue().
     * @return array ['ok' => bool, 'value' => ?string, 'motivo' => ?string, 'original' => ?string]
     */
    private static function parse_number_core($number, $max_enteros, $decimales, $interpretacion_punto = 'auto') {

        if (is_null($number) || (is_string($number) && trim($number) === '')) {
            return ['ok' => true, 'value' => null];
        }

        try {
            $parsed = ImportHelper::parseNumericValue($number, null, null, $interpretacion_punto);
        } catch (\InvalidArgumentException $exception) {
            // Defecto (1) corregido: ya no se traga la excepcion en silencio.
            return [
                'ok'       => false,
                'motivo'   => 'no_numerico',
                'original' => (string) $number,
            ];
        }

        if (is_null($parsed)) {
            return ['ok' => true, 'value' => null];
        }

        // Redondeo (no truncado) a los decimales que admite la columna real.
        $redondeado = round((float) $parsed, $decimales);

        /*
         * Defecto (2) corregido: NO se usa (string) sobre el float para medir la
         * parte entera (eso da notacion cientifica sobre floats grandes y hace que
         * el control de rango mida mal). Se calcula la parte entera con aritmetica.
         */
        $entero_abs = abs($redondeado) - fmod(abs($redondeado), 1);
        $digitos    = ($entero_abs < 1) ? 1 : ((int) floor(log10($entero_abs)) + 1);

        // Defecto (3) corregido: el limite viene de la columna real, no de un fijo de 10.
        if ($digitos > $max_enteros) {
            return [
                'ok'       => false,
                'motivo'   => 'fuera_de_rango',
                'original' => (string) $number,
            ];
        }

        return [
            'ok'    => true,
            // Separador de miles vacio: MySQL rechaza "123,123.34".
            'value' => number_format($redondeado, $decimales, '.', ''),
        ];
    }

    /**
     * Normaliza un valor numerico del Excel para una columna concreta de `articles`,
     * usando la precision real de esa columna (self::$numeric_precision). Reemplaza
     * el comportamiento legacy de get_number() de devolver null en silencio: quien
     * llama decide si registra un conflicto o corta (grupo 229, prompt 07).
     *
     * @param  mixed  $number               Valor crudo de la celda.
     * @param  string $campo                Nombre de la columna destino (cost, price, medida, etc.).
     * @param  string $interpretacion_punto Modo de interpretacion del punto ambiguo
     *   (grupo 239, prompt 04): 'auto' | 'siempre_miles' | 'siempre_decimal'.
     * @return array ['ok' => bool, 'value' => ?string, 'motivo' => ?string, 'original' => ?string]
     */
    static function get_number_for_field($number, $campo, $interpretacion_punto = 'auto') {

        $config = isset(self::$numeric_precision[$campo])
                    ? self::$numeric_precision[$campo]
                    : [10, 2];

        return self::parse_number_core($number, $config[0], $config[1], $interpretacion_punto);
    }

    /**
     * Normaliza un valor numérico del Excel usando el parser compartido de importaciones.
     *
     * @deprecated Usar get_number_for_field() pasando el campo real de la columna
     * destino, para que la validacion de rango use la precision de esa columna en
     * vez de un limite generico. Se mantiene como envoltorio de compatibilidad para
     * los puntos que aun la llaman directamente sin un campo de `articles` asociado
     * (obtener_stock, variantes, depositos, descuentos, price_types) — migrar uno
     * por uno a get_number_for_field() cuando corresponda a una columna real.
     *
     * @param mixed  $number               Valor crudo de la celda.
     * @param int    $decimales            Cantidad de decimales del resultado formateado.
     * @param string $interpretacion_punto Modo de interpretacion del punto ambiguo
     *   (grupo 239, prompt 04): 'auto' | 'siempre_miles' | 'siempre_decimal'.
     * @return string|null Número formateado como string, o null si está vacío o no es válido
     *                      (incluye el caso "no es un número": este wrapper legacy no
     *                      expone el motivo del fallo, a diferencia de get_number_for_field()).
     */
    static function get_number($number, $decimales = 2, $interpretacion_punto = 'auto') {

        /*
         * Limite generico de 15 digitos enteros (no ligado a ninguna columna real):
         * evita la notacion cientifica/perdida de precision del bug original sin
         * rechazar valores validos por el tope fijo de 10 que tenia antes. 15 es el
         * limite de digitos significativos que un float de PHP representa de forma
         * confiable.
         */
        $resultado = self::parse_number_core($number, 15, $decimales, $interpretacion_punto);

        return $resultado['ok'] ? $resultado['value'] : null;
    }

    /**
     * Reescribe las celdas de descuentos y recargos de la fila al formato del sistema
     * (misión importacion-formula-precio, 20/11/2026):
     *  - separador «_»: también se aceptan «+» y «;» («-25+-30+-17» → «-25_-30_-17»);
     *  - sin «%» ni la comilla de texto de Excel;
     *  - con la opción «descuentos negativos descuentan», se invierte el signo de cada descuento
     *    (ver DescuentosDelExcel). Los recargos no se invierten: un recargo siempre suma.
     *
     * Se hace sobre la fila y no en cada lector porque la celda se lee en varios lugares
     * (obtener_descuentos_*, get_discounts_diff, get_provider_discounts_to_tag): así todos ven
     * el mismo valor. Una celda vacía queda como vino, para no cambiar la semántica de blancos.
     *
     * @param  mixed $row  Fila del CSV (array indexado por columna).
     * @return mixed       La fila con las celdas normalizadas.
     */
    protected function normalizar_celdas_de_descuentos_y_recargos($row)
    {
        if (!is_array($row)) {
            return $row;
        }

        $negativos_descuentan = !empty($this->opciones_de_lectura['descuentos_negativos_descuentan']);

        $columnas = [
            'descuentos'        => $negativos_descuentan,
            'descuentos_montos' => $negativos_descuentan,
            'recargos'          => false,
            'recargos_montos'   => false,
        ];

        foreach ($columnas as $columna => $invertir_signo) {
            if (ImportHelper::isIgnoredColumn($columna, $this->columns)) {
                continue;
            }

            $indice = $this->columns[$columna];
            if (!isset($row[$indice]) || trim((string) $row[$indice]) === '') {
                continue;
            }

            /*
             * Sin la opción de invertir el signo, la celda solo se reescribe si encadena con «+» o
             * «;». Cualquier otra celda llega como siempre a los lectores de descuentos: una
             * importación que hoy anda no cambia de resultado.
             */
            if (!$invertir_signo && !preg_match('/[+;]/', (string) $row[$indice])) {
                continue;
            }

            $normalizada = DescuentosDelExcel::normalizar_celda($row[$indice], $invertir_signo);

            // Solo se reemplaza si quedó algo: una celda con solo «%» se deja como vino.
            if (!is_null($normalizada)) {
                $row[$indice] = $normalizada;
            }
        }

        return $row;
    }

    /**
     * Con la opción «identificar por código de proveedor cuando el código de barras se repite»
     * (misión importacion-formula-precio), saca el código de barras de la fila cuando está
     * repetido en el archivo y esta fila tiene un código de proveedor que no se repite en ese
     * grupo (ver CodigosDeBarraRepetidos::mapa_de_omision()). La fila se identifica entonces por
     * el siguiente identificador (código de proveedor) y el código de barras no se carga ni se
     * borra del artículo. Las demás filas siguen identificándose por código de barras, como
     * siempre: las de código único, y las repetidas sin un código de proveedor que las distinga
     * (la última pisa a las anteriores). Es la regla de tres casos que fijó Lucas, sin excepciones
     * para códigos «de relleno» como «111111111».
     *
     * @param  array $data  Datos de la fila ya normalizados (se modifica).
     * @return void
     */
    protected function aplicar_barras_repetidas_por_codigo_de_proveedor(array &$data)
    {
        if (empty($this->opciones_de_lectura['barras_repetidas_por_codigo_de_proveedor'])) {
            return;
        }

        if (!array_key_exists('bar_code', $data) || is_null($data['bar_code'])) {
            return;
        }

        $omitir = CodigosDeBarraRepetidos::se_omite(
            $this->barras_a_omitir(),
            $data['bar_code'],
            $data['provider_code'] ?? null
        );

        if (!$omitir) {
            return;
        }

        // Fuera de $data (no null): así get_modified_fields() no toca el código del artículo.
        $this->bar_code_omitido = (string) $data['bar_code'];
        unset($data['bar_code']);
        unset($this->forced_blank_props['bar_code']);
    }

    /**
     * Mapa de códigos de barras a omitir, leído una vez por lote del archivo que escribió
     * InitExcelImport::guardar_codigos_de_barra_a_omitir().
     *
     * @return array
     */
    protected function barras_a_omitir()
    {
        if (!is_null($this->barras_a_omitir)) {
            return $this->barras_a_omitir;
        }

        $this->barras_a_omitir = [];
        $ruta = $this->opciones_de_lectura['archivo_de_barras_a_omitir'] ?? null;

        if ($ruta && is_file($ruta)) {
            $mapa = @unserialize(file_get_contents($ruta), ['allowed_classes' => false]);
            if (is_array($mapa)) {
                $this->barras_a_omitir = $mapa;
            }
        }

        return $this->barras_a_omitir;
    }


    /**
     * Igual que get_number() pero pensado para chunks individuales de descuentos/recargos
     * (ej: "12,5" dentro de "12,5_20,3"). Nunca lanza excepción: si el chunk no es un
     * número válido devuelve 0.0, igual que hacía antes floatval()/(float) sobre el string.
     *
     * @param mixed  $chunk                Chunk individual ya separado por "_".
     * @param string $interpretacion_punto Modo de interpretacion del punto ambiguo
     *   (grupo 239, prompt 04): 'auto' | 'siempre_miles' | 'siempre_decimal'.
     * @return float
     */
    static function get_number_forgiving($chunk, $interpretacion_punto = 'auto') {
        try {
            $parsed = ImportHelper::parseNumericValue($chunk, null, null, $interpretacion_punto);
        } catch (\InvalidArgumentException $exception) {
            return 0.0;
        }

        return is_null($parsed) ? 0.0 : (float) $parsed;
    }


    private function obtener_stock($row, $articulo_ya_creado = null) {

        $excel_stock = ImportHelper::getColumnValue($row, 'stock_actual', $this->columns);
        // Normaliza stock tolerando separadores locales (ej: "1.000" → 1000).
        $excel_stock_parsed = self::get_number($excel_stock, 0, $this->interpretacion_punto);

        $stock_global = null;
        $stock_addresses = [];

        // Puede ser columna de stock, min o max
        $indico_stock_en_addresses = Self::hay_stock_indicado_en_columnas_addresses($row);

        // Mínimo de sucursal vacío con la opción de blanco encendida: no es un dato del depósito, no desplaza al stock global.
        $vacia_minimo_de_sucursal = !$indico_stock_en_addresses && $this->hay_minimo_de_sucursal_a_vaciar($row);

        if (
            (
                !is_null($excel_stock_parsed)
            )
            || $indico_stock_en_addresses
            || $vacia_minimo_de_sucursal
        ) {

            if ($articulo_ya_creado) {

                if ($indico_stock_en_addresses) {

                    $stock_addresses = $this->obtener_stock_addresses($row, $articulo_ya_creado);

                } else {
                    if (!is_null($excel_stock_parsed)) {
                        $this->log('comparando stock existente de '.$articulo_ya_creado->stock.' con excel de '.$excel_stock_parsed);
                        if ($articulo_ya_creado->stock != $excel_stock_parsed) {
                            $stock_global = $excel_stock_parsed - $articulo_ya_creado->stock;
                            $this->log('nuevo stock_global: '.$stock_global);
                        }
                    }

                    // Los dos cambios van en el mismo flujo: el stock global y el vaciado del mínimo.
                    if ($vacia_minimo_de_sucursal) {
                        $stock_addresses = $this->obtener_stock_addresses($row, $articulo_ya_creado);
                    }
                }

            } else {

                if ($indico_stock_en_addresses) {
                    $stock_addresses = $this->obtener_stock_addresses($row);
                } else {
                    if (!is_null($excel_stock_parsed)) {
                        $stock_global = $excel_stock_parsed;
                    }

                    if ($vacia_minimo_de_sucursal) {
                        $stock_addresses = $this->obtener_stock_addresses($row);
                    }
                }
            }

        }

        return [
            'stock_global'      => $stock_global,
            'stock_addresses'   => $stock_addresses,
        ];
    }

    function hay_stock_indicado_en_columnas_addresses($row) {

        foreach ($this->addresses as $address) {
            $nombre_columna = str_replace(' ', '_', strtolower($address->street));

            $address_excel = ImportHelper::getColumnValue($row, $nombre_columna, $this->columns);

            if (!is_null($address_excel)) {
                return true;
            }



            $column_min = 'min_'.str_replace(' ', '_', strtolower($address->street));
            $min_excel = ImportHelper::getColumnValue($row, $column_min, $this->columns);

            if (!is_null($min_excel)) {
                return true;
            }


            $column_max = 'max_'.str_replace(' ', '_', strtolower($address->street));
            $max_excel = ImportHelper::getColumnValue($row, $column_max, $this->columns);
            
            if (!is_null($max_excel)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Indica si la fila tiene el mínimo de alguna sucursal vacío con la opción de blanco encendida (hay que
     * vaciarlo). Se pregunta aparte de `hay_stock_indicado_en_columnas_addresses()` porque un blanco no es un dato
     * del depósito: no puede desplazar al stock global de la fila.
     *
     * @param  array $row
     * @return bool
     */
    protected function hay_minimo_de_sucursal_a_vaciar($row)
    {
        foreach ($this->addresses as $address) {
            $column_min = 'min_'.str_replace(' ', '_', strtolower($address->street));

            if (is_null(ImportHelper::getColumnValue($row, $column_min, $this->columns)) && $this->debe_vaciar_minimo_de_sucursal($column_min)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Indica si el mínimo de una sucursal tiene que quedar en blanco: su columna está mapeada y
     * tiene encendida la opción «dejar en blanco los valores cuya celda esté en blanco». El llamador
     * ya comprobó que la celda viene vacía.
     *
     * @param  string $column_min  Clave de columna `min_<sucursal>` (minúsculas, espacios en `_`).
     * @return bool
     */
    protected function debe_vaciar_minimo_de_sucursal($column_min)
    {
        return isset($this->columns[$column_min]) && $this->permite_valores_en_blanco($column_min);
    }

    private function obtener_stock_addresses($row, $articulo_ya_creado = null) {
        $set_stock_from_addresses = false;

        $stock_addresses = [];

        foreach ($this->addresses as $address) {

            $column_amount = str_replace(' ', '_', strtolower($address->street));
            $amount_excel = ImportHelper::getColumnValue($row, $column_amount, $this->columns);

            $column_min = 'min_'.str_replace(' ', '_', strtolower($address->street));
            $min_excel = ImportHelper::getColumnValue($row, $column_min, $this->columns);

            $column_max = 'max_'.str_replace(' ', '_', strtolower($address->street));
            $max_excel = ImportHelper::getColumnValue($row, $column_max, $this->columns);

            // Mínimo vacío con la opción de blanco encendida: se escribe NULL. Con la opción apagada se conserva.
            // En un artículo que todavía no existe no hay nada que vaciar (y no tiene que nacer un pivote vacío).
            $limpiar_min = is_null($min_excel)
                && $this->debe_vaciar_minimo_de_sucursal($column_min)
                && !is_null($articulo_ya_creado)
                && !empty($articulo_ya_creado->id);

            if (
                !is_null($amount_excel)
                || !is_null($min_excel)
                || !is_null($max_excel)
                || $limpiar_min
            ) {

                $this->log('Hay info en la columna '.$address->street);

                // Normaliza cantidades y límites de stock por sucursal.
                $min_excel_parsed = self::get_number($min_excel, 0, $this->interpretacion_punto);
                $max_excel_parsed = self::get_number($max_excel, 0, $this->interpretacion_punto);
                $amount_excel_parsed = self::get_number($amount_excel, 0, $this->interpretacion_punto);

                $address_article = [
                    'address_id'    => $address->id,
                    'stock_min'     => $min_excel_parsed,
                    'stock_max'     => $max_excel_parsed,
                    'limpiar_min'   => $limpiar_min,
                    'amount'        => null,
                ];

                $this->log($address->street.' min: '.$min_excel_parsed);
                $this->log($address->street.' max: '.$max_excel_parsed);

                if (!is_null($articulo_ya_creado) && $articulo_ya_creado instanceof \App\Models\Article) {

                    $article_address = $this->pivot_de_deposito($articulo_ya_creado, $address->id);
                    if ($article_address) {
                        $stock_actual_en_address = $article_address->pivot->amount;
                    } else {
                        $stock_actual_en_address = 0;
                    }
                
                } else {
                    $stock_actual_en_address = 0;
                }

                // Ojo aca
                if (!is_null($amount_excel_parsed)) {

                    $this->log('Agregando '.$amount_excel_parsed.' a la direccion '.$address->street);

                    $address_article['amount'] = (float) $amount_excel_parsed;
                    // $diferencia = $amount_excel - $stock_actual_en_address;

                    // if ($diferencia != 0) {
                    //     $this->log('Hay una diferencia de '.$diferencia);
                    //     // $stock_addresses[] = [
                    //     //     'address_id'    => $address->id,
                    //     //     'amount'        => $diferencia,
                    //     // ];

                    //     $address_article['amount'] = $diferencia;
                    // }
                } else {
                    $this->log('No se agrego amount a la direccion '.$address->street);
                }

                $stock_addresses[] = $address_article;
            } else {
                $this->log('No hay nada en '.$address->street);
                $this->log($column_min.' min: '.$min_excel);
                $this->log($column_max.' max: '.$max_excel);
            }
        }

        // $this->log('stock_addresses:');
        // $this->log($stock_addresses);

        return $stock_addresses;
        // if ($set_stock_from_addresses) {
        //     ArticleHelper::setArticleStockFromAddresses($this->articulo_existente, false);
        // }
    }


    private function obtener_descuentos_percentage($row) {

        $discounts_data = [];
        
        $excel_descuentos = ImportHelper::getColumnValue($row, 'descuentos', $this->columns);
        
        if (ImportHelper::usa_columna($excel_descuentos)) {

            $_discounts = explode('_', $excel_descuentos);
            
            foreach ($_discounts as $_discount) {
                $discount = new \stdClass;
                $discount->percentage = $_discount;
                $discounts_data[] = $discount;
            } 

        }

        return $discounts_data;
    }


    private function obtener_descuentos_amount($row) {

        $discounts_data = [];
        
        $excel_descuentos = ImportHelper::getColumnValue($row, 'descuentos_montos', $this->columns);
        
        if (ImportHelper::usa_columna($excel_descuentos)) {

            $_discounts = explode('_', $excel_descuentos);
            
            foreach ($_discounts as $_discount) {
                $discount = new \stdClass;
                $discount->amount = $_discount;
                $discounts_data[] = $discount;
            } 

        }

        return $discounts_data;
    }


    private function obtener_recargos_percentage($row) {

        $surchages_data = [];
        
        $excel_recargos = ImportHelper::getColumnValue($row, 'recargos', $this->columns);
        
        if (ImportHelper::usa_columna($excel_recargos)) {

            $_surchages = explode('_', $excel_recargos);
            
            foreach ($_surchages as $_surchage) {
                $surchage = new \stdClass;

                $surchage->luego_del_precio_final = 0;
                if (substr($_surchage, 0, 1) == 'F') {
                    $_surchage = substr($_surchage, 1);
                    $surchage->luego_del_precio_final = 1;
                }

                $surchage->percentage = $_surchage;
                $surchages_data[] = $surchage;
            } 

        }

        return $surchages_data;
    }


    private function obtener_recargos_amount($row) {

        $surchages_data = [];
        
        $excel_recargos = ImportHelper::getColumnValue($row, 'recargos_montos', $this->columns);
        
        if (ImportHelper::usa_columna($excel_recargos)) {

            $_surchages = explode('_', $excel_recargos);
            
            foreach ($_surchages as $_surchage) {
                $surchage = new \stdClass;

                $surchage->luego_del_precio_final = 0;
                
                if (substr($_surchage, 0, 1) == 'F') {
                    $_surchage = substr($_surchage, 1);
                    $surchage->luego_del_precio_final = 1;
                } 

                $surchage->amount = $_surchage;
                $surchages_data[] = $surchage;
            } 

        }

        return $surchages_data;
    }

    function get_price_type_row_name($str, $price_type) {
            
        $row_name = $str. str_replace(' ', '_', strtolower($price_type->name));

        return $row_name;
    }


    /**
     * Las columnas de la lista «Precio final» se importan como el margen y el precio manual del
     * ARTÍCULO (misión prueba-listas-siempre, 3/11/2026, decisión D2 del plan): esa lista es un espejo
     * de `articles.final_price`, así que escribir solo su pivote se perdía en silencio con el primer
     * recálculo. Un Excel exportado con dos o más listas trae `%_<lista>`, `$_final_<lista>` y
     * `setear_precio_final_<lista>`; también puede mapearlas a mano una persona o la IA.
     *
     *  - `setear_precio_final_<lista>` = Sí: manda `$_final_<lista>` (precio manual), y el margen de esa
     *    fila no se toma.
     *  - `setear_precio_final_<lista>` = No: manda `%_<lista>` (margen), y el precio no se toma: es el
     *    que el sistema calculó, no uno fijado.
     *  - Sin esa columna: las dos, si están mapeadas.
     *
     * Se suman a las columnas de siempre para pasar por lo mismo: validación del número, el cero que no
     * es un valor, y el criterio de ArticleHelper de "no se pasa de margen a manual desde un Excel"
     * (aplicar_criterio_de_precio()). Si la misma fila mapea también «Margen de ganancia» o «Precio»,
     * ganan esas, que son las del artículo.
     *
     * 🔴 `$_final_<lista>` es el precio YA ARMADO, con los recargos adentro, y `articles.price` es de donde
     * setFinalPrice() parte para volver a aplicarlos. Ver sacar_precio_de_la_lista_si_no_cambio().
     *
     * @param  array  $props_to_add
     * @param  array  $row
     * @return array
     */
    private function props_de_la_lista_precio_final(array $props_to_add, $row)
    {
        $this->precio_de_la_lista_precio_final = null;

        $lista = null;

        foreach ($this->price_types as $price_type) {
            if (PriceTypeHelper::es_lista_precio_final($price_type)) {
                $lista = $price_type;
                break;
            }
        }

        if (is_null($lista)) {
            return $props_to_add;
        }

        $columna_margen = $this->get_price_type_row_name('%_', $lista);
        $columna_precio = $this->get_price_type_row_name('$_final_', $lista);
        $columna_setear = $this->get_price_type_row_name('setear_precio_final_', $lista);

        $hay_setear = !ImportHelper::isIgnoredColumn($columna_setear, $this->columns);

        $fijado = $hay_setear && in_array(
            mb_strtolower((string) ImportHelper::getColumnValue($row, $columna_setear, $this->columns)),
            array('si', 'sí', 's'),
            true
        );

        if (
            !$fijado
            && !ImportHelper::isIgnoredColumn($columna_margen, $this->columns)
            && ImportHelper::isIgnoredColumn('margen_de_ganancia', $this->columns)
        ) {
            $props_to_add[] = array('excel_column' => $columna_margen, 'prop_key' => 'percentage_gain', 'is_number' => true);
        }

        if (
            (!$hay_setear || $fijado)
            && !ImportHelper::isIgnoredColumn($columna_precio, $this->columns)
            && ImportHelper::isIgnoredColumn('precio', $this->columns)
        ) {
            $props_to_add[] = array('excel_column' => $columna_precio, 'prop_key' => 'price', 'is_number' => true);

            $this->precio_de_la_lista_precio_final = array('fijado' => $fijado);
        }

        return $props_to_add;
    }

    /**
     * Lleva la columna `$_final_<lista>` de la lista «Precio final» a la moneda de `articles.price`, en una
     * cuenta con precios por moneda (`ventas_en_dolares`). Ahí el Excel exporta la fila en PESOS
     * (ExportHelper::get_price_types_values_in_order()), y un artículo con el costo en dólares de un dueño
     * que no cotiza tiene el precio en dólares: 15000 pesos se guardaban como USD 15000.
     *
     *  - Si trae lo que la fila en pesos ya tiene, es el precio del artículo tal cual, sin pasar por el dólar
     *    de hoy: si `users.dollar` cambió desde el último recálculo, dividir daría otro número sin que nadie
     *    haya tocado la planilla.
     *  - Si trae otro número, se convierte con el dólar de la cuenta, como la tarjeta de la ficha
     *    (ArticlePriceTypeMonedaHelper::write_through_precio_final()). Sin dólar no se inventa una
     *    cotización: la columna se saltea y se reporta.
     *
     * @param  array                     $data
     * @param  \App\Models\Article|null  $articulo  El que ya existe; null si la fila lo crea.
     * @return array
     */
    private function precio_de_la_lista_en_la_moneda_del_articulo(array $data, $articulo = null)
    {
        if (
            is_null($this->precio_de_la_lista_precio_final)
            || !array_key_exists('price', $data)
            || is_null($data['price'])
            || !UserHelper::hasExtencion('ventas_en_dolares', $this->user)
        ) {
            return $data;
        }

        $cost_in_dollars = array_key_exists('cost_in_dollars', $data)
                            ? $data['cost_in_dollars']
                            : (is_null($articulo) ? 0 : $articulo->cost_in_dollars);

        $nativa = PriceTypeHelper::moneda_nativa_del_precio((object) array('cost_in_dollars' => $cost_in_dollars), $this->user);

        if (!is_null($articulo) && !empty($articulo->id)) {

            $lista = PriceTypeHelper::lista_precio_final($this->user);

            $filas = is_null($lista)
                        ? collect()
                        : $articulo->price_type_monedas()->where('price_type_id', $lista->id)->get();

            $en_pesos = $filas->firstWhere('moneda_id', 1);
            $en_nativa = $filas->firstWhere('moneda_id', $nativa);

            if (
                !is_null($en_pesos) && !is_null($en_nativa)
                && !is_null($en_pesos->final_price) && !is_null($en_nativa->final_price)
                && abs((float) $en_pesos->final_price - (float) $data['price']) <= 0.005
            ) {
                $data['price'] = round((float) $en_nativa->final_price, 2);

                return $data;
            }
        }

        $convertido = PriceTypeHelper::precio_en_moneda($data['price'], 1, $nativa, $this->user->dollar);

        if (is_null($convertido)) {

            $this->registrar_columna_de_precio_ignorada($this->fila_actual, 'price', $data['price'], isset($data['name']) ? $data['name'] : null);

            unset($data['price']);

            return $data;
        }

        $data['price'] = round($convertido, 2);

        return $data;
    }

    /**
     * Saca el precio de los cambios si la columna de la lista «Precio final» trae lo que el pivote ya
     * tiene: la misma regla de la ficha (ArticlePriceTypeHelper::write_through_precio_final()), que solo
     * toma un valor que difiere del guardado.
     *
     * Sin esto, reimportar la misma planilla subía los precios en cada vuelta: la columna trae el precio
     * con los recargos adentro, y setFinalPrice() los vuelve a aplicar sobre `articles.price` (manual 500 +
     * recargo 10 %: 550 → 605 → 665,50). «Setear: Sí» sobre un artículo que no tenía el precio fijado sí es
     * un cambio aunque el número sea el mismo: es fijarlo, igual que tildarlo en la tarjeta.
     *
     * @param  \App\Models\Article  $articulo_ya_creado
     * @param  array                  $cambios
     * @return array
     */
    private function sacar_precio_de_la_lista_si_no_cambio($articulo_ya_creado, array $cambios)
    {
        if (is_null($this->precio_de_la_lista_precio_final) || !array_key_exists('price', $cambios)) {
            return $cambios;
        }

        foreach ($articulo_ya_creado->price_types as $lista) {

            if (!PriceTypeHelper::es_lista_precio_final($lista)) {
                continue;
            }

            $igual = !is_null($lista->pivot->final_price)
                && abs((float) $lista->pivot->final_price - (float) $cambios['price']) <= 0.005;

            $fijar = $this->precio_de_la_lista_precio_final['fijado'] && (int) $lista->pivot->setear_precio_final !== 1;

            return ($igual && !$fijar) ? $this->descartar_campo_de_cambios($cambios, 'price') : $cambios;
        }

        return $cambios;
    }

    /**
     * Arma las filas de `article_price_type` que le corresponden a esta fila del Excel.
     *
     * @param  array                    $row                  Fila del Excel.
     * @param  \App\Models\Article|null $articulo_ya_creado   Base contra la que se diffean los
     *                                                        valores. OJO: puede ser un modelo
     *                                                        NO persistido (ver el call site del
     *                                                        merge, ~1547).
     * @param  bool                     $es_articulo_a_crear  true si esta fila termina en un
     *                                                        articulo NUEVO, aunque venga con
     *                                                        $articulo_ya_creado cargado.
     * @return array
     */
    private function obtener_price_types($row, $articulo_ya_creado = null, $es_articulo_a_crear = false) {
        // $this->log('obtener_price_types: '.UserHelper::uses_listas_de_precio($this->user));
        $price_types_data = [];

        /*
         * Mision `listas-de-precio-por-defecto-al-importar` (24/8/2026), pedido de Lucas: un
         * articulo que la importacion CREA tiene que quedar relacionado con TODAS las listas de
         * la cuenta aunque el Excel no traiga ni una sola columna de lista, con el margen por
         * defecto de cada lista. Los tres valores del pivot viajan en null y los defaults los
         * resuelve la capa de abajo: ActualizarBBDD::get_price_type_percetange(),
         * get_setear_precio_final() y get_incluir_en_excel_para_clientes().
         *
         * Antes de esto el `&& $this->se_importaron_price_types` mandaba solo, y ese flag se
         * prende unicamente si el mapeo trae alguna columna %_<lista>, $_final_<lista> o
         * setear_precio_final_<lista>. O sea: importar sin hablar de listas dejaba al articulo
         * nuevo sin ninguna fila en article_price_type. Con la extension `ventas_en_dolares`
         * eso se veia completo -- CERO listas --, porque el otro camino que relaciona
         * (ArticlePricesHelper::aplicar_precios_segun_listas_de_precios(), via
         * ActualizarBBDD::set_precios_finales()) no corre para esas cuentas: setFinalPrice
         * rutea a ArticlePriceTypeMonedaHelper, que no toca article_price_type en ningun lado.
         *
         * 🔴 Ojo con "simplificar" esto de las dos maneras obvias, porque las dos estan mal:
         *
         * 1) Sacar $this->se_importaron_price_types y dejar solo uses_listas_de_precio(). Eso le
         *    mete price_types_data tambien a los articulos YA EXISTENTES, que terminan en el
         *    UPDATE masivo de ActualizarBBDD::asignar_price_types() y en los diffs de
         *    track_price_type_relation_diff(). Una importacion que no habla de listas pasaria a
         *    reescribir los pivots de miles de articulos y a llenar el historial de cambios que
         *    nadie pidio. El alcance que fijo Lucas es SOLO lo que se crea.
         *    Lo cubre ListasDePrecioPorDefectoTest::test_los_articulos_que_ya_existian_no_cambian_de_listas.
         *
         * 2) Deducir el flag de $articulo_ya_creado (un `if (!$articulo_ya_creado)`) en vez de
         *    recibirlo. El call site del merge (~1547) le pasa un `new Article($merged)` que NO
         *    esta persistido: es la base para diffear la fila actual contra lo que ya quedo en
         *    la cola de creacion. Con la deduccion, esa fila se trataria como articulo existente,
         *    devolveria [] y ese [] se pisa ENTERO sobre $merged['price_types_data'] -- o sea que
         *    una segunda fila del mismo codigo le BORRARIA las listas que la primera le habia
         *    conseguido. Por eso el flag es un parametro explicito.
         *    Lo cubre ListasDePrecioPorDefectoTest::test_dos_filas_que_crean_el_mismo_articulo_no_duplican_las_listas.
         *
         * Y esto no inventa un criterio nuevo: si el usuario mapea UNA sola columna de UNA sola
         * lista, el foreach de abajo ya recorre TODAS las listas y las que no tienen columna
         * quedan con los tres valores en null, o sea con el default. El cambio es que "cero
         * columnas" se comporte igual que "una columna".
         */
        if (
            UserHelper::uses_listas_de_precio($this->user)
            && (
                $this->se_importaron_price_types
                || $es_articulo_a_crear
            )
        ) {

            foreach ($this->price_types as $price_type) {
                
                $row_setear_name = $this->get_price_type_row_name('setear_precio_final_', $price_type);

                if (!ImportHelper::isIgnoredColumn($row_setear_name, $this->columns)) {

                    $setear = ImportHelper::getColumnValue($row, $row_setear_name, $this->columns);

                    if (
                        !is_null($setear)
                        && (
                            $setear == 'Si'
                            || $setear == 'si'
                            || $setear == 'SI'
                            || $setear == 'S'
                            || $setear == 's'
                        )
                    ) {

                        $setear = 1;

                    } else {
                        $setear = 0;
                    }
                } else {
                    $setear = null;
                }
            
                $row_percentage_name = $this->get_price_type_row_name('%_', $price_type);
                $percentage = self::get_number(ImportHelper::getColumnValue($row, $row_percentage_name, $this->columns), 2, $this->interpretacion_punto);

                $row_final_price_name = $this->get_price_type_row_name('$_final_', $price_type);
                $final_price = self::get_number(ImportHelper::getColumnValue($row, $row_final_price_name, $this->columns), 2, $this->interpretacion_punto);

                /*
                 * La lista «Precio final» (misión prueba-listas-siempre, 3/11/2026): sus columnas ya se
                 * tomaron como margen y precio del ARTÍCULO (props_de_la_lista_precio_final()), y su
                 * pivote lo escribe el espejo de setFinalPrice(). Acá viaja vacía: un artículo nuevo
                 * queda relacionado con la lista y uno existente no reescribe nada.
                 */
                if (PriceTypeHelper::es_lista_precio_final($price_type)) {
                    $setear = null;
                    $percentage = null;
                    $final_price = null;
                }

                // "Visible en la tienda para esta lista": 1, 0 o null = no informado (misión
                // catalogo-por-lista-tienda, 5/10/2026). Ver leer_visible_en_tienda().
                $visible_en_tienda = $this->leer_visible_en_tienda($row, $price_type);

                $this->log('setear: '.$setear);
                $this->log('percentage: '.$percentage);
                $this->log('final_price: '.$final_price);


                /*
                    * Si es de un articulo ya creado, busco dentro de sus price_types
                    * Si ya esta relacionado con ese price_type, chequeo si cambio el %
                        si cambio lo agrego, sino no.
                    * Si aun no esta relacionado, lo agrego 
                */

                if ($articulo_ya_creado) {

                    $price_type_ya_relacionado = null;

                    foreach ($articulo_ya_creado->price_types as $article_price_type) {

                        if ($article_price_type->id == $price_type->id) {

                            $price_type_ya_relacionado = $article_price_type;
                        }
                    }

                    if ($price_type_ya_relacionado) {

                        $this->log('YA estaba relacionado con price_type');
                        
                        if (
                            $price_type_ya_relacionado->pivot->percentage != $percentage
                            && !$setear
                        ) {
                            $this->log('Entro con percentage');    
                            $price_types_data = $this->add_price_type_data($price_types_data, $price_type, $setear, $percentage, null, $visible_en_tienda);

                        } else if (
                            $price_type_ya_relacionado->pivot->final_price != $final_price
                            && $setear
                        ) {

                            $this->log('Entro con final_price');    
                            $price_types_data = $this->add_price_type_data($price_types_data, $price_type, $setear, null, $final_price, $visible_en_tienda);

                        } else {

                            $this->log('No entro con ninguno');

                            /*
                             * Misión catalogo-por-lista-tienda (5/10/2026): ni el margen ni el
                             * precio cambiaron, pero la visibilidad en la tienda sí. Sin esta rama
                             * un Excel que solo cambia "visible en la tienda" no le llegaba a
                             * ningún artículo que ya existía. La fila viaja con el resto de los
                             * valores tal como vinieron (iguales a los guardados) y
                             * filter_only_changed_price_types() la marca como "solo visibilidad",
                             * para que ActualizarBBDD no reescriba margen ni precio.
                             */
                            if ($this->visible_en_tienda_cambia($price_type_ya_relacionado->pivot->visible_en_tienda, $visible_en_tienda)) {
                                $price_types_data = $this->add_price_type_data($price_types_data, $price_type, $setear, $percentage, $final_price, $visible_en_tienda);
                            }
                        }

                    } else {

                        $this->log('No estaba relacionado con price_type');

                        $price_types_data = $this->add_price_type_data($price_types_data, $price_type, $setear, $percentage, $final_price, $visible_en_tienda);

                    }

                } else {

                    $price_types_data = $this->add_price_type_data($price_types_data, $price_type, $setear, $percentage, $final_price, $visible_en_tienda);
                }

            }
        } else {
            // $this->log('Se omitieron price_types');
        }

        return $price_types_data;
    }

    /**
     * Agrega a `$price_types_data` la fila de una lista para esta fila del Excel.
     *
     * @param  array    $price_types_data
     * @param  mixed    $price_type
     * @param  int|null $setear
     * @param  mixed    $percentage
     * @param  mixed    $final_price
     * @param  int|null $visible_en_tienda  1, 0 o null = el Excel no lo informó (misión
     *                                      catalogo-por-lista-tienda, 5/10/2026).
     * @return array
     */
    function add_price_type_data($price_types_data, $price_type, $setear, $percentage, $final_price = null, $visible_en_tienda = null) {

        $price_types_data[] = [
            'id'            => $price_type->id,
            'pivot'         => [
                'setear_precio_final'   => !is_null($setear) ? $setear : null,
                'percentage'            => !is_null($percentage) ? $percentage : null,
                'final_price'           => !is_null($final_price) ? $final_price : null,

                /*
                 * Visible en la tienda para esta lista (misión catalogo-por-lista-tienda,
                 * 5/10/2026). null = no informado: ActualizarBBDD inserta NULL en un artículo
                 * nuevo y NO toca el valor guardado de uno que ya existía.
                 */
                'visible_en_tienda'     => !is_null($visible_en_tienda) ? (int) $visible_en_tienda : null,

                /*
                 * Mision `listas-de-precio-por-defecto-al-importar` (24/8/2026). Marca las filas
                 * que salen del camino nuevo: articulo que se crea y Excel que NO trae ninguna
                 * columna de lista. Con el flag prendido, ActualizarBBDD::get_setear_precio_final()
                 * NO propaga el `setear_precio_final` de la lista.
                 *
                 * 🔴 Por que, medido el 24/8/2026 y no razonado: propagarlo dejaba el precio de
                 * esa lista CONGELADO. La secuencia es asignar_price_types() inserta el pivot con
                 * setear=1 y final_price NULL, despues set_precios_finales() calcula el precio por
                 * margen y lo escribe en final_price, y a partir de ahi
                 * ArticlePricesHelper::aplicar_precios_segun_listas_de_precios() (linea ~386) lo
                 * lee como "precio fijado a mano" y deriva el margen al reves. Al duplicar el
                 * costo de un articulo importado, la lista con setear=1 quedaba clavada en 169.40
                 * con margen -30%, mientras la lista sin la bandera pasaba de 157.30 a 314.60.
                 *
                 * El punto es que ese precio NO lo fijo nadie a mano: lo calculo el sistema con el
                 * margen por defecto. Un Excel que no habla de listas no puede estar fijando un
                 * precio final. Cuando el Excel SI trae columnas de lista, el flag queda en false
                 * y se propaga el default de la lista, exactamente como antes.
                 */
                'sin_datos_de_lista_en_el_excel' => !$this->se_importaron_precios_de_listas,
            ]
        ];
        return $price_types_data;
    }

    /**
     * Lee la columna `visible_en_tienda_<lista>` de una fila del Excel (misión
     * catalogo-por-lista-tienda, 5/10/2026).
     *
     *  - Columna sin mapear, o celda vacía → null = no informado: el artículo nuevo nace en NULL
     *    (no habilitado) y el que ya existía conserva lo que tenía.
     *  - Un sí reconocible (Si, Sí, S, 1, yes, y, true, verdadero; sin importar mayúsculas) → 1.
     *  - Un no reconocible (No, N, 0, false, falso) → 0.
     *  - 🔴 Cualquier OTRO texto ("Sii", una "x", el contenido de una columna mal mapeada) → null,
     *    igual que la celda vacía: no se escribe nada. Antes valía 0, y reimportar una planilla con
     *    un typo deshabilitaba artículos de la tienda sin avisar (B1 de la revisión independiente,
     *    6/10/2026). Lo decide CatalogoPorListaHelper::interpretar_si_no(), con el porqué.
     *
     * ⚠️ Ni la celda vacía ni un texto raro son "No" (a diferencia de setear_precio_final_<lista>,
     * donde todo lo que no es un sí es 0): así se puede reimportar una planilla parcial, o con
     * errores de tipeo, sin sacarle de la tienda a los mayoristas los artículos que no vinieron
     * marcados. Para un artículo nuevo da igual: NULL y 0 son los dos "no habilitado".
     *
     * @param  array $row
     * @param  mixed $price_type
     * @return int|null
     */
    private function leer_visible_en_tienda($row, $price_type)
    {
        $columna = $this->get_price_type_row_name(self::PREFIJO_COLUMNA_VISIBLE_EN_TIENDA, $price_type);

        if (ImportHelper::isIgnoredColumn($columna, $this->columns)) {
            return null;
        }

        $valor = ImportHelper::getColumnValue($row, $columna, $this->columns);

        return CatalogoPorListaHelper::interpretar_si_no($valor);
    }

    /**
     * Si la visibilidad en la tienda que trae el Excel CAMBIA la guardada (misión
     * catalogo-por-lista-tienda, 5/10/2026).
     *
     * Se mide en visibilidad y no en el valor crudo: NULL y 0 son los dos "no habilitado" (la
     * tienda compara con `= 1`), así que un "No" sobre un artículo que nunca se habilitó no es un
     * cambio — si lo fuera, reimportar una planilla con "No" en miles de filas dejaría miles de
     * artículos "actualizados" sin que nada cambie. Mismo criterio que la masiva
     * (CatalogoPorListaHelper::aplicar_en_masiva()).
     *
     * @param  mixed    $guardado  El `visible_en_tienda` del pivote (null, 0, 1, '0', '1').
     * @param  int|null $nuevo     El de la fila del Excel (null = no informado).
     * @return bool
     */
    private function visible_en_tienda_cambia($guardado, $nuevo)
    {
        if (is_null($nuevo)) {
            return false;
        }

        $guardado_habilitado = !is_null($guardado) && (int) $guardado === 1;

        return $guardado_habilitado !== ((int) $nuevo === 1);
    }


    /**
     * Devuelve el ID del proveedor.
     * Si se especificó uno globalmente, lo devuelve; si no, lo busca por nombre desde la fila.
     */
    function get_provider_id($row) {

        if ($this->provider_id != 0) {
            return $this->provider_id;
        }

        $nombreProveedor = ImportHelper::getColumnValue($row, 'proveedor', $this->columns);

        if ($nombreProveedor && isset($this->nombres_proveedores[$nombreProveedor])) {
            $proveedor = $this->nombres_proveedores[$nombreProveedor];
            return $proveedor->id;
        }

        return null;
    }

    /**
     * Devuelve el ID del IVA a partir del valor textual en la columna "iva"
     */
    // function get_iva_id($row) {
    //     $iva_excel = ImportHelper::getColumnValue($row, 'iva', $this->columns);
    //     $iva_id = LocalImportHelper::getIvaId($iva_excel);
    //     return $iva_id;
    // }
    function get_iva_id($row)
    {
        $iva_excel = ImportHelper::getColumnValue($row, 'iva', $this->columns);

        if (is_null($iva_excel)) {
            return 2; // mismo default que LocalImportHelper
        }

        /*
         * «10,5» o «10,5%» (coma decimal, como lo escribe un comerciante) es el 10.5 de la tabla de IVAs. Sin
         * esto cada importación creaba un Iva nuevo «10,5» que no es ninguno de los de AFIP (misión
         * prueba-e2e-campana-imperio, ronda 6, «stock corralon noviembre», E8.1). La misma normalización que
         * LocalImportHelper::getIvaId() (el motor de ArticleImport).
         */
        $iva = LocalImportHelper::normalizar_porcentaje_de_iva($iva_excel);

        if ($iva === '' && $iva !== '0') {
            return 2;
        }

        if (isset($this->iva_cache[$iva])) {
            return $this->iva_cache[$iva];
        }

        $model = Iva::create(['percentage' => $iva]);
        $this->iva_cache[$iva] = (int)$model->id;

        return $model->id;
    }


    function get_aplicar_iva($row) {
        $aplicar_iva = 1;

        $iva_excel = ImportHelper::getColumnValue($row, 'aplicar_iva', $this->columns);
        // $this->log('get_aplicar_iva: '.$iva_excel);
        if (
            $iva_excel == 'No'
            || $iva_excel == 'no'
            || $iva_excel == 'N'
            || $iva_excel == 'n'
        ) {
            $aplicar_iva = 0;
        }
        return $aplicar_iva;
    }


    /**
     * Devuelve el ID del IVA a partir del valor textual en la columna "iva"
     */
    // function get_brand_id($row) {
    //     $brand_excel = ImportHelper::getColumnValue($row, 'marca', $this->columns);

    //     $brand_id = LocalImportHelper::get_bran_id($brand_excel, $this->ct, $this->user);

    //     // $this->log('brand_id para article num: '.$row[0].' = '.$brand_id);

    //     return $brand_id;
    // }
    function get_brand_id($row)
    {
        $brand_excel = ImportHelper::getColumnValue($row, 'marca', $this->columns);

        if (!$brand_excel || trim($brand_excel) === '') {
            return null;
        }

        $user_id = $this->user->id;

        return $this->equivalencias->resolver('marca', trim((string) $brand_excel), 0, null, function ($nombre) use ($user_id) {
            $brand = Brand::create([
                'name'    => $nombre,
                'user_id' => $user_id,
            ]);

            return (int) $brand->id;
        });
    }

    function get_unidad_medida_id($row) {
        $valor = ImportHelper::getColumnValue($row, 'unidad_medida', $this->columns);
        if ($valor === null || $valor === '') {
            return null;
        }

        // El nombre cargado en el sistema manda, incluso si coincide con una abreviatura.
        $unidad_medida = $this->unidad_medidas->where('name', $valor)->first();
        if ($unidad_medida) {
            return $unidad_medida->id;
        }

        // Sin mayúsculas, tildes ni espacios dobles: "Milímetro" encuentra "Milimetro".
        $normalizar = function ($nombre) {
            $nombre = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $nombre)));

            return strtr($nombre, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
        };
        $nombre = $normalizar($valor);
        $unidad_medida = $this->unidad_medidas->first(function ($unidad) use ($normalizar, $nombre) {
            return $normalizar($unidad->name) === $nombre;
        });
        if ($unidad_medida) {
            return $unidad_medida->id;
        }

        // Alias cerrados: UN del Excel de prueba es Unidad, nunca una unidad nueva.
        $aliases = ['un' => 'unidad', 'und' => 'unidad', 'u' => 'unidad'];
        if (!isset($aliases[$nombre])) {
            return null;
        }
        $destino = $aliases[$nombre];
        $unidad_medida = $this->unidad_medidas->first(function ($unidad) use ($normalizar, $destino) {
            return $normalizar($unidad->name) === $destino;
        });

        return $unidad_medida ? $unidad_medida->id : null;
    }

    /**
     * Devuelve el ID de la Categoria a partir del valor textual en la columna "Categoria"
     */
    // function get_category_id($row) {

    //     $category_excel = ImportHelper::getColumnValue($row, 'categoria', $this->columns);

    //     $category_id = null;
    //     $sub_category_id = null;

    //     // Si hay valor en la columna categoría, se obtiene el ID de categoría y subcategoría
    //     if (ImportHelper::usa_columna($category_excel)) {
    //         $category_id = LocalImportHelper::getCategoryId($category_excel, $this->ct, $this->user);

    //         $sub_category_excel = ImportHelper::getColumnValue($row, 'sub_categoria', $this->columns);

    //         $sub_category_id = LocalImportHelper::getSubcategoryId($category_excel, $sub_category_excel, $this->ct, $this->user);
    //     }

    //     return [
    //         'category_id'       => $category_id,
    //         'sub_category_id'   => $sub_category_id,
    //     ];

    // }
    function get_category_id($row)
    {
        $category_excel = ImportHelper::getColumnValue($row, 'categoria', $this->columns);

        $category_id = null;
        $sub_category_id = null;

        if (!ImportHelper::usa_columna($category_excel)) {
            return [
                'category_id' => null,
                'sub_category_id' => null,
            ];
        }

        $category_name = trim((string)$category_excel);

        $ct   = $this->ct;
        $user = $this->user;

        // 1) Categoria
        $category_id = $this->equivalencias->resolver('categoria', $category_name, 0, null, function ($nombre) use ($ct, $user) {
            $category = Category::create([
                'num' => $ct->num('categories', $user->id, 'user_id', $user->id),
                'name' => $nombre,
                'user_id' => $user->id,
            ]);

            SetPriceTypesHelper::set_price_types($category, $user);
            SetPriceTypesHelper::set_rangos($category, $user);

            return (int)$category->id;
        });

        // 2) Subcategoria: se busca DENTRO de la categoría que resolvió la fila (contexto), y la
        //    decisión del usuario se busca con la categoría tal como vino en el Excel (padre).
        $sub_category_excel = ImportHelper::getColumnValue($row, 'sub_categoria', $this->columns);
        if (ImportHelper::usa_columna($sub_category_excel)) {

            $sub_name = trim((string)$sub_category_excel);

            $sub_category_id = $this->equivalencias->resolver('sub_categoria', $sub_name, $category_id, $category_name, function ($nombre) use ($ct, $user, $category_id) {
                $sub = SubCategory::create([
                    'num' => $ct->num('sub_categories', $user->id, 'user_id', $user->id),
                    'name' => $nombre,
                    'category_id' => $category_id,
                    'user_id' => $user->id,
                ]);

                if (UserHelper::hasExtencion('lista_de_precios_por_categoria', $user)) {
                    SetPriceTypesHelper::set_price_types($sub, $user);
                }

                return (int)$sub->id;
            });
        }

        return [
            'category_id' => $category_id,
            'sub_category_id' => $sub_category_id,
        ];
    }

    /**
     * Devuelve los artículos detectados para actualizar
     */
    function getArticulosParaActualizar() {
        return $this->articulosParaActualizar;
    }

    function get_articles_match() {
        return $this->articles_match;
    }

    function get_articles_repetidos() {
        return $this->articles_repetidos;
    }

    /**
     * Registra que un valor de identificador (bar_code/sku/provider_code/id) fue
     * descartado por ser un placeholder (ej. "-", "S/N") y no un código real.
     * Acumula en memoria (para el conteo del chunk) y agrega la entrada unificada
     * a $conflictos, que ActualizarBBDD::persistir_conflictos() inserta en bloque
     * en `import_conflicts` al cerrar el lote (prompt 02, grupo 229).
     *
     * @param int    $fila         fila del Excel donde se detectó (ver $fila_actual).
     * @param string $campo        campo identificador afectado (bar_code/sku/provider_code/id).
     * @param mixed  $original     valor original tal cual vino del Excel, antes de normalizar.
     * @param string|null $nombre_excel nombre del producto en esa fila, para ubicarla en el Excel.
     * @return void
     */
    function registrar_placeholder_descartado($fila, $campo, $original, $nombre_excel = null): void
    {
        $this->identificadores_descartados++;

        $this->conflictos[] = [
            'fila'          => $fila,
            'fila_ganadora' => null,
            'tipo'          => 'placeholder_descartado',
            'campo'         => $campo,
            'valor'         => (string) $original,
            'article_ids'   => null,
            'nombre_excel'  => $nombre_excel,
        ];

        $this->log('Placeholder descartado en fila ' . $fila . ', campo ' . $campo . ': "' . $original . '"');
    }

    /**
     * Registra una fila salteada por matchear de forma ambigua (más de un artículo
     * candidato para el mismo bar_code/sku/provider_code, sin permitir repetidos).
     * Acumula en memoria (para el conteo del chunk) y agrega la entrada unificada
     * a $conflictos, que ActualizarBBDD::persistir_conflictos() inserta en bloque
     * en `import_conflicts` al cerrar el lote (prompt 02, grupo 229).
     *
     * @param int             $fila         fila del Excel donde se detectó (ver $fila_actual).
     * @param AmbiguousMatch  $ambiguo      marcador devuelto por ArticleIndexCache::find_with_index().
     * @param string|null     $nombre_excel nombre del producto en esa fila, para ubicarla en el Excel.
     * @return void
     */
    function registrar_conflicto_ambiguo($fila, AmbiguousMatch $ambiguo, $nombre_excel = null): void
    {
        $this->filas_ambiguas++;

        $this->conflictos[] = [
            'fila'          => $fila,
            'fila_ganadora' => null,
            'tipo'          => 'ambiguo',
            'campo'         => $ambiguo->campo,
            'valor'         => $ambiguo->valor,
            'article_ids'   => $ambiguo->article_ids,
            'nombre_excel'  => $nombre_excel,
        ];

        $this->log('Fila ' . $fila . ' salteada por match ambiguo en ' . $ambiguo->campo . ' = "' . $ambiguo->valor . '" (' . count($ambiguo->article_ids) . ' articulos candidatos)');
    }

    /**
     * Registra que un identificador único (bar_code o sku) que la fila traía no se
     * pudo asignar a ningún artículo porque el escalón que sí matcheó (más abajo en
     * la cascada, típicamente provider_code con repetidos permitidos) devolvió MÁS DE
     * UN artículo. Asignarle un identificador único a varios artículos violaría el
     * invariante de unicidad, así que se descarta de la fila y se deja este conflicto
     * para que el usuario lo resuelva a mano (regla de Lucas, 30/7/2026, prompt 08
     * grupo 265).
     *
     * @param int         $fila         fila del Excel donde se detectó (ver $fila_actual).
     * @param string      $campo        identificador que no se pudo asignar ('bar_code'|'sku').
     * @param mixed       $valor        valor de ese identificador tal cual vino del Excel.
     * @param array       $article_ids  ids de los artículos con los que matcheó el escalón inferior.
     * @param string|null $nombre_excel nombre del producto en esa fila, para ubicarla en el Excel.
     * @return void
     */
    function registrar_identificador_sin_asignar($fila, $campo, $valor, array $article_ids, $nombre_excel = null): void
    {
        $this->conflictos[] = [
            'fila'          => $fila,
            'fila_ganadora' => null,
            'tipo'          => 'identificador_sin_asignar',
            'campo'         => $campo,
            'valor'         => (string) $valor,
            'article_ids'   => $article_ids,
            'nombre_excel'  => $nombre_excel,
        ];

        $this->log('Fila ' . $fila . ': ' . $campo . ' = "' . $valor . '" no se pudo asignar, matcheo con ' . count($article_ids) . ' articulos (provider_code repetido permitido)');
    }

    /**
     * Registra que el usuario pidió desempatar por nombre los artículos que comparten
     * `provider_code`, y que para ESTA fila el nombre no alcanzó (misión
     * `desempate-por-nombre-codigo-repetido`, 9/9/2026).
     *
     * Pasa en tres situaciones reales:
     *   - 'ninguno_coincide': el proveedor cambió la redacción entre listas
     *     ("SILICONA NEUTRA 280 ML NEGRO" -> "SILICONA NEUTRA NEGRA 280ML").
     *   - 'varios_coinciden': dos artículos con el mismo código Y el mismo nombre; ahí
     *     el nombre no distingue nada.
     *   - 'fila_sin_nombre': la celda de nombre de esa fila vino vacía.
     *
     * 🔴 La fila NO se saltea y NO se crea nada nuevo: se cae al comportamiento de
     * siempre (se actualizan todos los candidatos) y queda esta marca en el historial.
     * Es la única forma de que un desempate que no funciona sea visible: sin esto, el
     * usuario prende la opción, la mitad de sus códigos siguen pisándose entre sí y la
     * pantalla no le dice nada.
     *
     * 🔴 EXCEPCIÓN: LA COLUMNA DE NOMBRE NO MAPEADA NO ES UN CONFLICTO POR FILA. Si el
     * import no mapeó la columna de nombre, el desempate no puede aplicar en NINGUNA fila
     * — no es un problema de datos, es una configuración, y la misma para todo el
     * archivo. Registrarlo fila por fila llenaría el historial con cientos de conflictos
     * idénticos: una actualización de precios que no mapea el nombre (el caso común)
     * sobre una base con códigos duplicados es exactamente eso. Se registra UNA sola vez
     * por chunk, con motivo 'columna_nombre_sin_mapear', para que el usuario se entere de
     * que la opción que prendió no se pudo aplicar sin que el aviso lo tape todo.
     *
     * ⚠️ Es una vez POR CHUNK, no por importación: cada chunk arma su propio ProcessRow y
     * no hay estado compartido entre ellos. Con el chunk de 300 filas (config
     * `ARTICLE_EXCEL_CHUNK_SIZE`), un archivo de 5.000 filas deja hasta 17 avisos en vez
     * de 5.000. Alcanza para que no tape el historial; bajarlo a uno solo obligaría a
     * consultar `import_conflicts` en cada chunk y hoy la fila persistida no guarda el
     * motivo, así que no habría con qué distinguirla del 'fila_sin_nombre' por fila.
     *
     * Cuenta como conflicto para `conflicts_count` (no está en la lista de
     * `$tipos_que_no_cuentan` de ActualizarBBDD::persistir_conflictos()): es
     * deliberado, porque la fila efectivamente no se pudo aplicar como el usuario pidió.
     *
     * ⚠️ Con la política "saltear esas filas y avisarme" y el desempate sin resolver, una
     * misma fila deja DOS conflictos: éste y el `ambiguo`. No es un descuido — dicen cosas
     * distintas ("la fila se salteó" y "la opción que prendiste no alcanzó") — pero suma
     * 2 a `conflicts_count` por una sola fila. Si algún día molesta, la decisión es de
     * Lucas: sacarlo de la cuenta lo volvería invisible también en el camino donde la fila
     * SÍ se aplicó (a todos los candidatos), que es donde más importa que se vea.
     *
     * @param int         $fila          fila del Excel donde se detectó (ver $fila_actual).
     * @param string      $provider_code código por el que matchearon los candidatos.
     * @param array       $article_ids   ids de los artículos que quedaron empatados.
     * @param string|null $nombre_excel  nombre del producto en esa fila, tal cual vino.
     * @param string      $motivo        ninguno_coincide | varios_coinciden | fila_sin_nombre.
     * @return void
     */
    function registrar_desempate_sin_resolver($fila, $provider_code, array $article_ids, $nombre_excel = null, $motivo = ''): void
    {
        if ($motivo === 'fila_sin_nombre' && !$this->columna_de_nombre_mapeada()) {

            if ($this->aviso_desempate_sin_columna_de_nombre) {
                return;
            }

            $this->aviso_desempate_sin_columna_de_nombre = true;

            $motivo = 'columna_nombre_sin_mapear';
        }

        $this->conflictos[] = [
            'fila'          => $fila,
            'fila_ganadora' => null,
            'tipo'          => 'desempate_por_nombre_sin_resolver',
            'campo'         => 'provider_code',
            'valor'         => (string) $provider_code,
            'article_ids'   => $article_ids,
            'nombre_excel'  => $nombre_excel,
        ];

        $this->log(
            'Fila ' . $fila . ': provider_code = "' . $provider_code . '" matcheo con '
            . count($article_ids) . ' articulos y el desempate por nombre no resolvio (' . $motivo . ')'
        );
    }

    /**
     * ¿El import mapeó la columna de nombre? (misión `desempate-por-nombre-codigo-repetido`,
     * 9/9/2026).
     *
     * Sin ella el desempate por nombre no puede aplicar en ninguna fila, y eso se reporta
     * una sola vez y no fila por fila — ver registrar_desempate_sin_resolver().
     *
     * @return bool
     */
    protected function columna_de_nombre_mapeada()
    {
        return !ImportHelper::isIgnoredColumn('nombre', $this->columns);
    }

    /**
     * Registra una fila que, tras normalizar los 4 identificadores (id, bar_code, sku,
     * provider_code), quedó sin ninguno utilizable. Estas filas son las que hoy caen al
     * fallback por nombre en ya_estaba_en_el_excel()/esta_repetido(), o terminan creando
     * artículos duplicados, sin que nadie se entere (prompt 02, grupo 229).
     *
     * No cuenta para $filas_ambiguas ni $identificadores_descartados: es un tipo de
     * conflicto distinto, solo se acumula en $conflictos.
     *
     * @param int         $fila         fila del Excel donde se detectó (ver $fila_actual).
     * @param string|null $nombre_excel nombre del producto en esa fila, para ubicarla en el Excel.
     * @return void
     */
    function registrar_sin_identificador($fila, $nombre_excel = null): void
    {
        $this->conflictos[] = [
            'fila'          => $fila,
            'fila_ganadora' => null,
            'tipo'          => 'sin_identificador',
            'campo'         => null,
            'valor'         => null,
            'article_ids'   => null,
            'nombre_excel'  => $nombre_excel,
        ];

        $this->log('Fila ' . $fila . ' sin identificador utilizable (id/bar_code/sku/provider_code)');
    }

    /**
     * Registra que un valor numerico de una columna (cost, price, percentage_gain,
     * stock_min, unidades_individuales, medida, etc.) no se pudo procesar de forma
     * segura: o no se pudo interpretar como numero, o se interpreto pero no entra
     * en la columna destino. Reemplaza el comportamiento anterior de get_number(),
     * que devolvia null en silencio y dejaba al usuario sin enterarse de que ese
     * costo (por ejemplo) no se importo (grupo 229, prompt 07).
     *
     * Acumula la entrada unificada en $conflictos, que
     * ActualizarBBDD::persistir_conflictos() inserta en bloque en
     * `import_conflicts` al cerrar el lote.
     *
     * @param int         $fila         fila del Excel donde se detectó (ver $fila_actual).
     * @param string      $campo        campo numérico afectado (cost, price, medida, etc.).
     * @param string      $original     valor original tal cual vino del Excel, sin parsear.
     * @param string      $motivo       'no_numerico' | 'fuera_de_rango'.
     * @param string|null $nombre_excel nombre del producto en esa fila, para ubicarla en el Excel.
     * @return void
     */
    function registrar_conflicto_numerico($fila, $campo, $original, $motivo, $nombre_excel = null): void
    {
        $this->conflictos[] = [
            'fila'          => $fila,
            'fila_ganadora' => null,
            'tipo'          => $motivo === 'fuera_de_rango' ? 'numero_fuera_de_rango' : 'numero_invalido',
            'campo'         => $campo,
            'valor'         => (string) $original,
            'article_ids'   => null,
            'nombre_excel'  => $nombre_excel,
        ];

        $this->log('Conflicto numerico en fila ' . $fila . ', campo ' . $campo . ' (' . $motivo . '): "' . $original . '"');
    }

    /**
     * Registra que una fila de este Excel fue sobrescrita por otra posterior con el
     * mismo identificador ("última fila gana" — decisión de Lucas, 29/7/2026, prompt
     * 03 grupo 265). ESTE tipo es informativo: no hay nada que corregir, se resolvió
     * bien (la fila ganadora prevalece). Por eso NO suma a conflicts_count (está en
     * ImportConflict::TIPOS_QUE_NO_CUENTAN; ver ActualizarBBDD::persistir_conflictos()).
     * Eso no quiere decir que los demás tipos sean filas que no se procesaron: el único
     * que seguro deja la fila afuera es 'ambiguo'. Con el resto el dato se descarta y la
     * fila sigue; que después se cree, se actualice o no depende del resto de la
     * importación y no queda registrado (ver el docblock de ImportConflict).
     *
     * IMPORTANTE sobre los nombres: $fila es la fila que PIERDE (la que ya estaba
     * encolada), $fila_ganadora es la fila que se está procesando AHORA mismo
     * ($this->fila_actual en el llamador). Suena al revés pero no lo es: en el
     * momento en que se detecta la sobrescritura, la fila ganadora es la actual y
     * la perdedora es la que ya estaba en la cola de antes.
     *
     * @param  int|null    $fila          fila del Excel que PIERDE.
     * @param  int         $fila_ganadora fila del Excel que GANA (la que se está procesando).
     * @param  string|null $campo         escalón que detectó la repetición ('bar_code'|'sku'|'provider_code'|'id'|'name').
     * @param  mixed       $valor         valor del identificador que se repitió.
     * @param  string|null $nombre_excel  nombre del producto en la fila ganadora, para ubicarla en el Excel.
     * @return void
     */
    function registrar_fila_sobrescrita($fila, $fila_ganadora, $campo, $valor, $nombre_excel = null): void
    {
        $this->conflictos[] = [
            'fila'          => $fila,
            'fila_ganadora' => $fila_ganadora,
            'tipo'          => 'fila_sobrescrita',
            'campo'         => $campo,
            'valor'         => is_null($valor) ? null : (string) $valor,
            'article_ids'   => null,
            'nombre_excel'  => $nombre_excel,
        ];

        $this->log('Fila ' . $fila . ' sobrescrita por fila ' . $fila_ganadora . ' (campo ' . $campo . ' = "' . $valor . '")');
    }

    /**
     * Registra que una columna de precio del Excel NO se aplico porque el articulo ya se
     * maneja por la otra (mision 44, regla de Lucas del 12/8/2026: en la importacion gana
     * la columna que ya estaba).
     *
     * Igual que 'fila_sobrescrita', ESTE tipo es informativo: la fila se proceso bien y se
     * aplico todo menos esa columna, no hay nada que corregir. Por eso NO suma a
     * conflicts_count (esta en ImportConflict::TIPOS_QUE_NO_CUENTAN; ver
     * ActualizarBBDD::persistir_conflictos()); si sumara, cualquier Excel con una columna
     * de precio de mas mostraria "problemas para revisar" que no lo son.
     *
     * @param  int         $fila         numero de fila (absoluto sobre el archivo) donde se salteo.
     * @param  string      $campo        'price' o 'percentage_gain': la columna que NO se aplico.
     * @param  mixed       $valor        valor que traia el Excel en esa columna.
     * @param  string|null $nombre_excel nombre del producto en esa fila, para ubicarla en el Excel.
     * @return void
     */
    function registrar_columna_de_precio_ignorada($fila, $campo, $valor, $nombre_excel = null): void
    {
        /*
         * Una sola fila del Excel puede pasar por procesar_articulo_ya_creado() VARIAS veces
         * cuando su provider_code matchea a mas de un articulo (ver el camino de match
         * multiple), y ahi dejaria N conflictos identicos -- misma fila, misma columna, mismo
         * valor -- que en el modal se leen como N filas salteadas cuando fue una sola.
         */
        foreach ($this->conflictos as $ya_registrado) {

            if (
                $ya_registrado['tipo'] === 'columna_de_precio_ignorada'
                && $ya_registrado['fila'] === $fila
                && $ya_registrado['campo'] === $campo
            ) {
                return;
            }
        }

        $this->conflictos[] = [
            'fila'          => $fila,
            'fila_ganadora' => null,
            'tipo'          => 'columna_de_precio_ignorada',
            'campo'         => $campo,
            'valor'         => is_null($valor) ? null : (string) $valor,
            'article_ids'   => null,
            'nombre_excel'  => $nombre_excel,
        ];

        $this->log('Fila ' . $fila . ': se ignoro la columna ' . $campo . ' ("' . $valor . '") porque el articulo se maneja por la otra');
    }

    /**
     * Cantidad de filas salteadas por match ambiguo en este chunk.
     */
    function get_filas_ambiguas() {
        return $this->filas_ambiguas;
    }

    /**
     * Cantidad de identificadores descartados por ser placeholders en este chunk.
     */
    function get_identificadores_descartados() {
        return $this->identificadores_descartados;
    }

    /**
     * Asigna el resultado de la fila actual. El primer llamado gana: si por algun camino
     * se llama dos veces para la misma fila, el segundo se ignora en vez de duplicar.
     *
     * @param  string $bucket
     * @return void
     */
    protected function contar_fila($bucket)
    {
        if (!is_null($this->bucket_fila_actual)) {
            return;
        }

        if (!array_key_exists($bucket, $this->conteo_matching)) {
            $bucket = 'sin_clasificar';
        }

        $this->bucket_fila_actual = $bucket;
        $this->conteo_matching[$bucket]++;
    }

    /**
     * Cierra la fila anterior y abre la nueva. Si la fila anterior salio por un camino
     * que no llama a contar_fila(), cae en sin_clasificar en vez de desbalancear el total.
     *
     * @return void
     */
    protected function abrir_conteo_fila()
    {
        $this->cerrar_conteo_fila();

        $this->bucket_fila_actual = null;
        $this->filas_contadas++;
        $this->fila_abierta = true;
    }

    /**
     * Cierra la fila en curso, si hay alguna abierta sin clasificar. Es idempotente:
     * se puede llamar tanto al abrir la fila siguiente como al leer los contadores.
     *
     * @return void
     */
    protected function cerrar_conteo_fila()
    {
        if (!$this->fila_abierta) {
            return;
        }

        if (is_null($this->bucket_fila_actual)) {
            $this->conteo_matching['sin_clasificar']++;
            $this->bucket_fila_actual = 'sin_clasificar';
        }

        $this->fila_abierta = false;
    }

    /**
     * Conteo por resultado de fila de este chunk. Cierra la ultima fila antes de devolver,
     * para que el invariante valga tambien para la fila final del chunk.
     *
     * @return array
     */
    function get_conteo_matching()
    {
        $this->cerrar_conteo_fila();

        return $this->conteo_matching;
    }

    /**
     * Filas que entraron a procesar() en este chunk. Es el total contra el que tiene que
     * cerrar la suma de get_conteo_matching().
     *
     * @return int
     */
    function get_filas_contadas()
    {
        return $this->filas_contadas;
    }

    /**
     * Detalle unificado de todos los conflictos detectados en este chunk (ambiguos,
     * placeholders descartados y filas sin identificador), listo para que
     * ActualizarBBDD::persistir_conflictos() lo inserte en bloque en `import_conflicts`.
     *
     * @return array
     */
    function get_conflictos(): array
    {
        return $this->conflictos;
    }

    public function buffer_provider_relation(int $article_id, int $provider_id, array $pivot_data): void
    {
        if (!isset($this->provider_relations_buffer[$article_id])) {
            $this->provider_relations_buffer[$article_id] = [];
        }

        // última fila gana (si viene repetido en el excel)
        $this->provider_relations_buffer[$article_id][$provider_id] = $pivot_data;
        $this->log('Se agregao al buffer');
    }

    public function get_provider_relations_buffer(): array
    {
        return $this->provider_relations_buffer;
    }

    public function buffer_oferta_de_precio(int $article_id, int $provider_id, array $oferta): void
    {
        if (!isset($this->ofertas_de_precio_buffer[$article_id])) {
            $this->ofertas_de_precio_buffer[$article_id] = [];
        }

        // Última fila gana (mismo criterio que buffer_provider_relation()).
        $this->ofertas_de_precio_buffer[$article_id][$provider_id] = $oferta;
    }

    /**
     * Devuelve el buffer de ofertas de precio listo para volcar al histórico. Antes de devolverlo
     * resuelve (con UNA consulta por chunk) la moneda de las ofertas que quedaron pendientes porque la
     * fila no la traía y no había modelo del artículo a mano (ronda 3, A2-1).
     *
     * @return array [article_id => [provider_id => oferta]]
     */
    public function get_ofertas_de_precio_buffer(): array
    {
        $this->resolver_monedas_pendientes_del_buffer();

        return $this->ofertas_de_precio_buffer;
    }

    /**
     * Misión `historial-precios-proveedor` (ronda 3, A2-1): completa `moneda_id` de las ofertas del
     * buffer que quedaron en null ("moneda pendiente"), leyendo `articles.cost_in_dollars` de todos esos
     * artículos juntos (whereIn por tandas de 1000: un chunk del importador trae como mucho 1000 filas,
     * así que en la práctica es UNA consulta) en vez de un SELECT por fila. Alimenta el memo para que
     * un artículo ya resuelto no se vuelva a consultar. Un artículo que ya no existe cuenta como pesos,
     * igual que antes (value() devolvía null y (int) null = 0).
     *
     * @return void
     */
    protected function resolver_monedas_pendientes_del_buffer(): void
    {
        // Ids de los artículos con alguna oferta de moneda pendiente y sin memo.
        $ids_a_consultar = [];

        foreach ($this->ofertas_de_precio_buffer as $article_id => $ofertas_por_proveedor) {
            foreach ($ofertas_por_proveedor as $oferta) {
                if (array_key_exists('moneda_id', $oferta) && is_null($oferta['moneda_id'])
                    && !array_key_exists($article_id, $this->moneda_de_articulos_memo)) {
                    $ids_a_consultar[$article_id] = (int) $article_id;
                }
            }
        }

        // Una consulta por tanda de 1000 ids (nunca una por artículo ni por fila).
        foreach (array_chunk(array_values($ids_a_consultar), 1000) as $tanda_de_ids) {
            $monedas = Article::whereIn('id', $tanda_de_ids)->pluck('cost_in_dollars', 'id')->all();

            foreach ($tanda_de_ids as $id_de_la_tanda) {
                $this->moneda_de_articulos_memo[$id_de_la_tanda] = isset($monedas[$id_de_la_tanda]) ? (int) $monedas[$id_de_la_tanda] : 0;
            }
        }

        // Completa la moneda de cada oferta pendiente con la del memo.
        foreach ($this->ofertas_de_precio_buffer as $article_id => $ofertas_por_proveedor) {
            foreach ($ofertas_por_proveedor as $provider_id => $oferta) {
                if (array_key_exists('moneda_id', $oferta) && is_null($oferta['moneda_id'])) {
                    $this->ofertas_de_precio_buffer[$article_id][$provider_id]['moneda_id'] = !empty($this->moneda_de_articulos_memo[$article_id]) ? 2 : 1;
                }
            }
        }
    }

    /**
     * Vacía el buffer de ofertas de precio (arreglo A15 post-chequeo).
     *
     * ArticleImport::guardar_articulos() llama a get_ofertas_de_precio_buffer()
     * UNA vez por chunk para volcarlo a OfertasDeProveedorService::registrar_lote(),
     * pero antes de este arreglo nada lo vaciaba después: el buffer seguía creciendo
     * y, si esta misma instancia procesa más de un chunk, el chunk N termina
     * re-mandando TODO lo acumulado desde el chunk 1. La deduplicación de
     * registrar_lote() lo vuelve inocuo a nivel de filas escritas, pero cada chunk
     * paga una lectura whereIn() cada vez más grande — en una importación de
     * decenas de miles de filas eso degrada de verdad. Mismo patrón preexistente
     * de $provider_relations_buffer (tampoco se limpia), pero fuera del alcance de
     * este arreglo: acá solo se resuelve el buffer que esta misión introdujo.
     *
     * @return void
     */
    public function limpiar_ofertas_de_precio_buffer(): void
    {
        $this->ofertas_de_precio_buffer = [];
    }

    /**
     * Registra que ESTE proveedor ofrecía el/los artículo(s) a $data['cost'], en los dos
     * puntos donde el importador descarta o saltea la fila sin tocar el pivot con ella
     * (sugerencias de compra). Captura de solo lectura: no decide nada del importador.
     * Guardas duras: sin provider_id sale; sin cost o cost<=0 sale -- a propósito MÁS
     * estricta que update_provider_relation() (:1582), que solo chequea
     * isset($data['cost']) y NO descarta un costo <= 0 (arreglo A10 post-chequeo: el
     * comentario original citaba :1560 y decía "misma condición", y ninguna de las dos
     * cosas era cierta); cada id tiene que ser entero > 0, nunca un fake_id; y nunca
     * lanza (try/catch con Log::warning).
     *
     * @param array $article_ids ids reales (int) o strings 'fake_...' a descartar
     * @param int|null $provider_id
     * @param array $data fila armada por procesar(): se leen 'cost', 'provider_code' y 'cost_in_dollars'
     * @param array $articulos modelos ya cargados de esos ids (opcional): evitan consultar la moneda del
     *                         artículo cuando el Excel no trae columna de moneda
     */
    protected function registrar_oferta_de_otro_proveedor($article_ids, $provider_id, array $data, array $articulos = []): void
    {
        try {
            // Guardas 1 y 2: sin provider_id, o sin cost / cost <= 0, no hay nada que registrar.
            if (empty($provider_id) || !isset($data['cost']) || (float) $data['cost'] <= 0 || empty($article_ids)) {
                return;
            }

            // Arreglo de bloqueante de merge (15/8/2026): moneda REAL de esta fila, para
            // que el histórico no la asuma "en pesos" por default. $data['cost_in_dollars']
            // ya está resuelto acá (se arma en procesar(), antes de los tres call sites de este
            // método) y sale de la columna "moneda" del
            // Excel (get_cost_in_dollars(): usd/u$s/dolar/dólar/... = 1, cualquier otra cosa
            // = 0). Ronda 2 de la misión historial-precios-proveedor: si el Excel NO mapea la
            // columna, la clave no existe y la moneda es la del artículo (moneda_id_de_la_oferta()).
            // Sin esta clave, registrar_lote() completaba con
            // MONEDA_POR_DEFECTO (1 = Peso) -- el mismo bug que A1 ya había arreglado del
            // lado de la compra (NewProviderOrderHelper::catalogar_costo_proveedor()), pero
            // acá sin tocar: una oferta en dólares mal etiquetada como pesos compite en
            // mejores_ofertas_para() (que solo deja competir moneda_id=1) y le gana a todo
            // el resto por ~1000x, con el ahorro estimado, el total y la orden de compra
            // generada arrastrando el mismo desvío.
            foreach ($article_ids as $article_id) {
                // Guarda 3: nunca un fake_id (artículo todavía sin INSERT en este chunk).
                if (is_string($article_id) && strncmp($article_id, 'fake_', strlen('fake_')) === 0) {
                    continue;
                }
                $article_id_int = (int) $article_id;
                if ($article_id_int > 0) {
                    $oferta = [
                        'provider_code' => isset($data['provider_code']) ? $data['provider_code'] : null,
                        'cost'          => $data['cost'],
                        // Ronda 2: la moneda de la fila si el Excel la trae; si no, la del artículo.
                        'moneda_id'     => $this->moneda_id_de_la_oferta($data, $article_id_int, isset($articulos[$article_id_int]) ? $articulos[$article_id_int] : null),
                        'origen'        => 'importacion',
                    ];
                    $this->buffer_oferta_de_precio($article_id_int, (int) $provider_id, $oferta);
                }
            }
        } catch (\Throwable $e) {
            // Guarda 4: nunca lanza. Un histórico de precios que revienta la importación
            // sería peor que no tener histórico.
            Log::warning('ProcessRow: no se pudo registrar oferta de otro proveedor', [
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Misión `historial-precios-proveedor` (ronda 2): moneda con la que se registra la oferta de una fila.
     * Regla: la de la fila si el Excel mapea la columna "moneda" (clave `cost_in_dollars` en $data, aunque
     * valga 0); si no, la moneda del artículo (`articles.cost_in_dollars`), igual que
     * precio_de_la_lista_en_la_moneda_del_articulo(). Sin esto, un Excel sin columna de moneda registraba
     * en pesos el costo de un artículo en dólares y la oferta competía mal en mejores_ofertas_para().
     *
     * @param array $data fila armada por procesar()
     * @param int $article_id id real del artículo de la oferta
     * @param \App\Models\Article|null $articulo modelo del artículo si ya está cargado (evita la consulta)
     * @return int|null 1 = Peso, 2 = Dólar, null = pendiente (se resuelve en bloque al vaciar el buffer, ronda 3)
     */
    protected function moneda_id_de_la_oferta(array $data, int $article_id, $articulo = null): ?int
    {
        // La columna de moneda vino en el Excel: manda la fila.
        if (array_key_exists('cost_in_dollars', $data)) {
            return !empty($data['cost_in_dollars']) ? 2 : 1;
        }

        // Sin columna de moneda: la del modelo del artículo si está a mano (aunque su cost_in_dollars sea
        // NULL, que cuenta como pesos: no hace falta consultar nada).
        if ($articulo instanceof Article && array_key_exists('cost_in_dollars', $articulo->getAttributes())) {
            return !empty($articulo->cost_in_dollars) ? 2 : 1;
        }

        // Ya resuelta antes en este chunk (memo).
        if (array_key_exists($article_id, $this->moneda_de_articulos_memo)) {
            return !empty($this->moneda_de_articulos_memo[$article_id]) ? 2 : 1;
        }

        // Pendiente: se resuelve en bloque al vaciar el buffer (resolver_monedas_pendientes_del_buffer()).
        return null;
    }

    /**
     * Misión historial-precios-proveedor: registra SIEMPRE el precio que trae la fila para el
     * proveedor de la fila (el propio titular u otro proveedor cuyo artículo se actualiza), con la
     * marca de si se usó para actualizar `articles.cost`, el costo anterior, si cambió el titular y
     * quién lo era. Reusa el buffer de ofertas (`buffer_oferta_de_precio`) y sus guardas: sin
     * proveedor, sin costo > 0 o con id fake no registra; nunca lanza (el histórico no puede
     * voltear la importación).
     *
     * @param \App\Models\Article $articulo_ya_creado artículo matcheado (antes de guardar los cambios)
     * @param array $data fila armada por procesar(): 'provider_id', 'cost', 'provider_code', 'cost_in_dollars'
     * @param array $cambios salida de get_modified_fields() ya filtrada por el criterio de precio
     * @return void
     */
    protected function buffer_row_offer($articulo_ya_creado, array $data, array $cambios): void
    {
        try {
            $article_id = isset($articulo_ya_creado->id) ? $articulo_ya_creado->id : null;
            $provider_id = isset($data['provider_id']) ? (int) $data['provider_id'] : 0;

            // Sin proveedor, sin costo > 0 o artículo fake (todavía sin INSERT): nada que registrar.
            if (
                $provider_id <= 0
                || !isset($data['cost'])
                || (float) $data['cost'] <= 0
                || !is_numeric($article_id)
                || (int) $article_id <= 0
            ) {
                return;
            }

            // ¿Esta oferta actualizó el costo del artículo? Sólo si 'cost' sobrevivió en $cambios.
            $uso_el_costo = array_key_exists('cost', $cambios);

            $this->buffer_oferta_de_precio((int) $article_id, $provider_id, [
                'provider_code' => isset($data['provider_code']) ? $data['provider_code'] : null,
                'cost' => $data['cost'],
                // Ronda 2: moneda de la fila si el Excel la trae; si no, la del artículo.
                'moneda_id' => $this->moneda_id_de_la_oferta($data, (int) $article_id, $articulo_ya_creado),
                'origen' => 'importacion',
                'updated_article_cost' => $uso_el_costo ? 1 : 0,
                'previous_article_cost' => $uso_el_costo && isset($articulo_ya_creado->cost) ? $articulo_ya_creado->cost : null,
                'changed_article_provider' => array_key_exists('provider_id', $cambios) ? 1 : 0,
                // Titular ANTES de esta operación (null = no tenía): la clave siempre viaja para que el servicio no lo resuelva
                'previous_article_provider_id' => !empty($articulo_ya_creado->provider_id) ? (int) $articulo_ya_creado->provider_id : null,
            ]);
        } catch (\Throwable $e) {
            Log::warning('ProcessRow: no se pudo registrar la oferta de la fila', [
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Devuelve los artículos detectados para crear
     */
    function getArticulosParaCrear() {
        return $this->articulosParaCrear;
    }

    function set_price_types() {
        $this->price_types = PriceType::where('user_id', $this->user->id)
                                        ->orderBy('position', 'ASC')
                                        ->get();
    }

    function set_addresses() {
        $this->addresses = Address::where('user_id', $this->user->id)
                                        ->get();
    }



    // Variantes de los productos

    function set_property_types() {
        // Globales (no por user), según tus migrations actuales
        $this->property_types = ArticlePropertyType::orderBy('id', 'ASC')->get();
    }

    function set_unidad_medidas() {

        // Las del sistema más las propias del dueño: nunca las de otro comercio.
        $this->unidad_medidas = UnidadMedida::delDuenoConGlobales($this->user->id)->orderBy('id', 'ASC')->get();
    }

    function row_property_values($row) : array {
        $props = [];
        foreach ($this->property_types as $type) {
            $key = mb_strtolower(trim($type->name));
            $val = ImportHelper::getColumnValue($row, $key, $this->columns);
            if (!is_null($val) && trim((string)$val) !== '') {
                $props[$key] = trim((string)$val);
            }
        }
        return $props; // ej: ['color' => 'Rojo', 'talle' => '42']
    }

    /**
     * Devuelve null si la fila NO tiene propiedades; si tiene, arma el payload de variante
     */
    function build_variant_payload($row) : ?array {
        $props = $this->row_property_values($row);
        if (count($props) === 0) return null;

        // Campos de variante opcionales si vienen en la fila

        $variant_price = self::get_number(ImportHelper::getColumnValue($row, 'precio', $this->columns), 2, $this->interpretacion_punto);
        $variant_stock_parsed = self::get_number(ImportHelper::getColumnValue($row, 'stock_actual', $this->columns), 0, $this->interpretacion_punto);
        $image_url     = ImportHelper::getColumnValue($row, 'imagen', $this->columns); // si mapeás una columna 'imagen'
        $sku           = ImportHelper::getColumnValue($row, 'sku', $this->columns);
        
        // 👇 NUEVO: extraer stocks por address desde columnas stock_*
        $address_stocks = $this->extract_address_stocks($row);
        $address_display = $this->extract_address_display_by_street($row);
        
        return [
            'properties' => $props,                  // ['color'=>'Rojo','talle'=>'42', ...]
            'price'      => $variant_price ?? null,  // num o null
            'stock'      => is_null($variant_stock_parsed) ? null : (int) $variant_stock_parsed,
            'image_url'  => $image_url ?? null,
            'sku'        => $sku ?? null,
            'address_stocks' => $address_stocks, 
            'address_display'=> $address_display,  
        ];
    }

    protected function extract_address_display_by_street($row): array
    {
        // Devuelve [address_id => bool]
        $display = [];

        foreach ($this->addresses as $address) {

            $nombre_columna = str_replace(' ', '_', strtolower('Exhibicion '.$address->street));

            $exhibicion_excel = ImportHelper::getColumnValue($row, $nombre_columna, $this->columns);

            if (!is_null($exhibicion_excel)) {


                $truthy = ['si','sí','true','1','x','ok','s','y','yes'];
                $on_display = in_array($exhibicion_excel, $truthy, true);

                $display[$address->id] = $on_display;
            }
        }

        return $display;
    }


    /**
     * Lee todas las columnas que empiecen con stock_ y arma:
     *   ['address_key' => amount, ...]
     * address_key puede ser id (número), code, o nombre normalizado.
     */
    function extract_address_stocks($row) : array {
        $stocks = [];

        foreach ($this->addresses as $address) {


            $nombre_columna = str_replace(' ', '_', strtolower($address->street));

            $address_excel = ImportHelper::getColumnValue($row, $nombre_columna, $this->columns);

            if (!is_null($address_excel)) {

                // Normalizamos cantidad a entero >= 0 tolerando formatos locales y símbolos de moneda.
                $amount_parsed = self::get_number($address_excel, 0, $this->interpretacion_punto);
                $amount = is_null($amount_parsed) ? 0 : (int) round((float) $amount_parsed);
                if ($amount < 0) $amount = 0;

                $stocks[$address->id] = $amount;

            }

        }

        return $stocks;
    }

    function attach_variant_to_existing_article($data, $variant_payload) : void {
        // Buscamos el artículo correspondiente en los arrays cacheados
        // Reutilizamos tu lógica de comparación con esta_repetido()
        foreach (['articulosParaCrear', 'articulosParaActualizar'] as $bucket) {

            foreach ($this->{$bucket} as $i => $art) {

                if ($this->esta_repetido($data, $art)) {

                    if (!isset($this->{$bucket}[$i]['variants_data']) || !is_array($this->{$bucket}[$i]['variants_data'])) {
                        $this->{$bucket}[$i]['variants_data'] = [];
                    }

                    $this->{$bucket}[$i]['variants_data'][] = $variant_payload;

                    return;
                }
            }
        }
        // Si no lo encontramos (raro), no rompemos el flujo
        Log::warning('No se encontró artículo base para adjuntar variante en cache');
    }

    private function normalize_scalar($v)
    {
        if (is_null($v)) return null;
        if (is_string($v)) {
            $t = trim($v);
            if (is_numeric($t)) return 0 + $t;
            return $t === '' ? null : $t;
        }
        if (is_bool($v)) return (int)$v;
        if (is_numeric($v)) return 0 + $v;
        return $v;
    }

    // private function purge_zero_stock_diffs(array $stock_addresses): array
    // {
    //     $this->log('purge_zero_stock_diffs:');
    //     $this->log($stock_addresses);
    //     $out = [];
    //     foreach ($stock_addresses as $sa) {

    //         if ($sa['amount']) {
    //             $out[] = $sa;
    //         }
    //         // $diff = (float)($sa['amount'] ?? 0);
    //         // if ($diff !== 0.0) $out[] = $sa;
    //     }
    //     return $out;
    // }

    private function purge_zero_stock_diffs($stock_addresses, $article = null)
    {
        $out = [];

        // $this->log('stock addresses:');
        foreach ($stock_addresses as $sa) {

            $address_id = isset($sa['address_id']) ? $sa['address_id'] : null;
            if (!$address_id) {
                continue;
            }

            // Buscar dirección existente en la relación 'addresses' (ya cargada: sin consulta por depósito)
            $existing = $this->pivot_de_deposito($article, $address_id);
           

            // Valores actuales (en base de datos)
            $old_amount = $existing && isset($existing->pivot->amount) ? (float)$existing->pivot->amount : null;
            $old_min = $existing && isset($existing->pivot->stock_min) ? (float)$existing->pivot->stock_min : null;
            $old_max = $existing && isset($existing->pivot->stock_max) ? (float)$existing->pivot->stock_max : null;

            // En el Excel puede venir un delta o un valor absoluto.
            $new_amount = !is_null($sa['amount']) ? (float)$sa['amount'] : null;
            $new_min = !is_null($sa['stock_min']) ? (float)$sa['stock_min'] : null;
            $new_max = !is_null($sa['stock_max']) ? (float)$sa['stock_max'] : null;

            // Detectar diferencias individuales
            $diff_amount = 0;
            if (!is_null($new_amount)) {
                $diff_amount = $old_amount !== $new_amount;
            }

            // Mínimo vacío: con la opción encendida se vacía (diff si tenía valor); con la apagada se conserva (sin diff).
            $limpiar_min = !empty($sa['limpiar_min']);
            $diff_min = ($limpiar_min || !is_null($new_min)) && $old_min !== $new_min;
            // El máximo sólo se escribe si trae valor o si el mínimo trae valor (ver StockEnLote).
            $diff_max = (!is_null($new_max) || !is_null($new_min)) && $old_max !== $new_max;

            // $this->log('');
            // $this->log('');
            if ($existing) {
                // $this->log($existing->street.':');
            }

            // $this->log('actual:');
            // $this->log('stock: '.$old_amount);
            // $this->log('min: '.$old_min);
            // $this->log('max: '.$old_max);

            // $this->log('');
            // $this->log('nuevo:');
            // $this->log('stock: '.$new_amount);
            // $this->log('min: '.$new_min);
            // $this->log('max: '.$new_max);

            // $this->log('');
            // $this->log('diff:');
            // $this->log('stock: '.$diff_amount);
            // $this->log('min: '.$diff_min);
            // $this->log('max: '.$diff_max);

            // Mínimo vacío sobre uno que ya era NULL, pero una fila anterior del lote dejó un número pendiente:
            // se emite el pedido (sin diff) para que la última fila gane. Sin nada pendiente no hay cambio.
            $pisa_pendiente = $limpiar_min && is_null($old_min) && $article && !empty($article->id)
                && $this->hay_minimo_pendiente_en_el_lote($article->id, $address_id);

            // Mínimo que vuelve explícitamente al valor original después de un blanco de una fila anterior del lote:
            // contra la base no hay diferencia, pero el blanco pendiente lo dejaría en NULL. Viaja sin diff.
            $restaura_pendiente = !is_null($new_min) && $old_min === $new_min && $article && !empty($article->id)
                && $this->hay_minimo_vaciado_pendiente_en_el_lote($article->id, $address_id);

            // Si no hay cambios, continuar
            if (!$diff_amount && !$diff_min && !$diff_max && !$pisa_pendiente && !$restaura_pendiente) {
                continue;
            }

            // Construimos la estructura de salida
            $stock_a_agregar = null;
            if ($diff_amount) {
                $stock_a_agregar = $new_amount - $old_amount;
            }

            $sa_out = [
                'address_id' => $address_id,
                'amount'     => $stock_a_agregar,
                'stock_min'  => $new_min,
                'stock_max'  => $new_max,
                'limpiar_min' => $limpiar_min,
            ];

            // Si hay diffs, agregamos las claves separadas
            if ($diff_amount) {
                $sa_out['__diff__amount'] = [
                    'old' => $old_amount,
                    'new' => $new_amount,
                ];
            }
            if ($diff_min) {
                $sa_out['__diff__min'] = [
                    'old' => $old_min,
                    'new' => $new_min,
                ];
            }
            if ($diff_max) {
                $sa_out['__diff__max'] = [
                    'old' => $old_max,
                    'new' => $new_max,
                ];
            }

            // (Opcional) incluir nombre del depósito si existe
            if ($existing && isset($existing->name)) {
                $sa_out['address_name'] = $existing->name;
            }

            $out[] = $sa_out;
        }

        // $this->log('Out:');
        // $this->log($out);

        return $out;
    }

    private function filter_only_changed_price_types($article, array $price_types_data): array
    {
        if (!$article || empty($price_types_data)) return [];

        // $this->log('filter_only_changed_price_types, price_types_data:');
        // $this->log($price_types_data);

        $current = [];
        foreach ($article->price_types as $pt) {
            $current[$pt->id] = [
                'id'    => $pt->id,
                'pivot' => [
                    'percentage'      => $pt->pivot->percentage ?? null,
                    'final_price'           => $pt->pivot->final_price ?? null,
                    'setear_precio_final' => $pt->pivot->setear_precio_final ?? null,
                    // Misión catalogo-por-lista-tienda (5/10/2026): llega por el withPivot de Article::price_types().
                    'visible_en_tienda'   => $pt->pivot->visible_en_tienda ?? null,
                ],
            ];
        }

        // $this->log('current:');
        // $this->log($current);

        $only_changed = [];
        foreach ($price_types_data as $row_pt) {
            $id = $row_pt['id'] ?? null;
            if (is_null($id)) continue;

            $prev = $current[$id] ?? [];
            $changed = false;
            $diff = [];

            foreach (['percentage','final_price','setear_precio_final'] as $f) {
                $old = $this->normalize_scalar($prev['pivot'][$f] ?? null);
                $new = $this->normalize_scalar($row_pt['pivot'][$f] ?? null);
                if (
                    !is_null($new)
                    && $old !== $new
                ) {
                    $changed = true;
                    $diff["__diff__{$f}"] = ['old' => $prev['pivot'][$f] ?? null, 'new' => $row_pt['pivot'][$f] ?? null];
                }
            }

            /*
             * Visible en la tienda (misión catalogo-por-lista-tienda, 5/10/2026). Hasta acá una
             * lista sin cambio de margen, precio ni "setear" se descartaba: sin este bloque la
             * columna nueva nunca llegaba a los artículos que ya existen. El cambio se mide en
             * visibilidad (NULL y 0 son lo mismo, ver visible_en_tienda_cambia()).
             */
            $visible_guardado = $prev['pivot']['visible_en_tienda'] ?? null;
            $visible_nuevo    = $row_pt['pivot']['visible_en_tienda'] ?? null;
            $cambia_visible   = $this->visible_en_tienda_cambia($visible_guardado, $visible_nuevo);

            if ($cambia_visible) {
                $diff['__diff__visible_en_tienda'] = ['old' => $visible_guardado, 'new' => $visible_nuevo];
            } else if (isset($row_pt['pivot'])) {
                // Informado pero igual al guardado: que ActualizarBBDD no lo reescriba.
                $row_pt['pivot']['visible_en_tienda'] = null;
            }

            if ($changed) {
                $only_changed[] = array_merge($row_pt, $diff);
            } else if ($cambia_visible) {
                /*
                 * 🔴 SOLO cambió la visibilidad: la marca le dice a ActualizarBBDD que NO pase esta
                 * fila por el UPDATE de margen/precio. Ese UPDATE escribe percentage, final_price,
                 * setear_precio_final e incluir_en_excel_para_clientes con lo que trae la fila, y
                 * con los tres primeros en null le pondría al artículo el margen POR DEFECTO de la
                 * lista, borrándole un margen propio o un precio fijado a mano que nadie pidió tocar.
                 */
                $only_changed[] = array_merge($row_pt, $diff, ['__solo_visible_en_tienda' => true]);
            } else {
                // $this->log('No cambio el precio');
            }
        }

        return $only_changed;
    }



    private function get_discounts_diff($article, $row)
    {
        $discounts_percent_str = ImportHelper::getColumnValue($row, 'descuentos', $this->columns);
        $discounts_amount_str = ImportHelper::getColumnValue($row, 'descuentos_montos', $this->columns);

        $diffs = [];


        // Si se ignoraron ambos columnas de descuentos, se turna empty para que no modifique en la bbdd
        if (
            ImportHelper::isIgnoredColumn('descuentos', $this->columns)
            && ImportHelper::isIgnoredColumn('descuentos_montos', $this->columns)
        ) {
            return $diffs;
        }

        // Parsear las cadenas del Excel
        $new_percents = [];
        if ($discounts_percent_str) {
            $new_percents = array_filter(array_map(fn($chunk) => self::get_number_forgiving($chunk, $this->interpretacion_punto), explode('_', $discounts_percent_str)));
        }

        $new_amounts = [];
        if ($discounts_amount_str) {
            $new_amounts = array_filter(array_map(fn($chunk) => self::get_number_forgiving($chunk, $this->interpretacion_punto), explode('_', $discounts_amount_str)));
        }

        // Obtener los valores actuales desde BD
        $old_percents = [];
        $old_amounts = [];


        if ($article) {
            /* loadMissing: si vino precargado por lote (ArticleIndexCache::precargar_modelos), no consulta. */
            $article->loadMissing('article_discounts');
        }

        if ($article && $article->article_discounts) {
            foreach ($article->article_discounts as $disc) {
                if ($disc->percentage !== null) {
                    $old_percents[] = (float)$disc->percentage;
                } elseif ($disc->amount !== null) {
                    $old_amounts[] = (float)$disc->amount;
                }
            }
        }

        /*
         * Prompt 310: Comparar porcentajes solo si corresponde.
         * - Columna mapeada + celda CON valor: siempre se compara (el Excel manda).
         * - Columna mapeada + celda VACÍA + flag "permitir_valores_en_blanco" OFF (default):
         *   se omite la comparación para NO pisar/borrar los descuentos existentes (corrige
         *   el bug donde una celda vacía borraba los descuentos del artículo).
         * - Columna mapeada + celda VACÍA + flag ON: se mantiene el comportamiento legado
         *   (diff con new:[] → dispara el borrado del descuento %, ahora explícito y opcional).
         * - Columna ignorada: se omite para no tocar datos existentes.
         */
        if (
            !ImportHelper::isIgnoredColumn('descuentos', $this->columns)
            && (
                !is_null($discounts_percent_str)
                || $this->permite_valores_en_blanco('descuentos')
            )
        ) {

            if ($old_percents != $new_percents) {
                $diffs[] = [
                    'type' => '%',
                    '__diff__discounts_percent' => [
                        'old' => $old_percents,
                        'new' => $new_percents,
                    ]
                ];
            }
        }

        // Comparar montos: misma lógica que porcentajes (ver comentario arriba).
        if (
            !ImportHelper::isIgnoredColumn('descuentos_montos', $this->columns)
            && (
                !is_null($discounts_amount_str)
                || $this->permite_valores_en_blanco('descuentos_montos')
            )
        ) {

            if ($old_amounts != $new_amounts) {
                $diffs[] = [
                    'type' => 'amount',
                    '__diff__discounts_amount' => [
                        'old' => $old_amounts,
                        'new' => $new_amounts,
                    ]
                ];
            }
        }

        return $diffs;
    }

    /**
     * Prompt 307: contraparte de ArticleProviderDiscountHelper::sync_provider_discounts()
     * (prompt 306) para el import de Excel. En lugar de calcular un diff contra TODOS los
     * article_discounts (que mezclaría descuentos manuales, tagueados de otros proveedores,
     * etc.), calcula directamente la lista final de descuentos a "tagear" (overwrite total)
     * con el `provider_id` de esta fila, para pasarla tal cual a `sync_provider_discounts()`.
     *
     * Reglas (ver prompt 307):
     *  - Sin `provider_id` no se puede tagear nada: se devuelve null y el caller conserva el
     *    comportamiento legado (descuentos globales, sin proveedor) vía get_discounts_diff().
     *  - Columna "descuentos" (porcentaje) MAPEADA: manda el valor del Excel (aunque venga
     *    vacío, lo que intencionalmente limpia los descuentos porcentuales tagueados).
     *  - Columna "descuentos" NO mapeada: si el proveedor tiene descuentos estándar
     *    (ProviderDiscount.percentage) se materializan esos, tagueados.
     *  - Columna "descuentos_montos" solo tiene equivalente en el Excel: no existe un monto
     *    "estándar" de proveedor (ProviderDiscount no tiene columna amount), así que si esa
     *    columna no está mapeada simplemente no se agregan montos.
     *  - Si no hay nada que aportar (ninguna columna mapeada y el proveedor no tiene estándar),
     *    se devuelve null: no se toca lo que ya estuviera tagueado para este artículo.
     *  - Prompt 310: columna mapeada + celda VACÍA + flag "permitir_valores_en_blanco" OFF
     *    (default): en lugar de limpiar, se preservan los items ya tagueados (percentage o
     *    amount, según corresponda) leídos de `$existing_article`. Con el flag ON se mantiene
     *    el comportamiento legado (celda vacía → sin items → borrado).
     *
     * Mision `descuentos-proveedor-en-import` (5/9/2026): el estandar del proveedor pasa a estar
     * gateado por la preferencia del comercio `users.aplicar_descuentos_proveedor_al_asignar`, y el
     * caso "ninguna columna de descuentos mapeada" se separa en una rama propia
     * (get_estandar_del_proveedor_para_tagear) con barrido ACOTADO al proveedor anterior. Ver ahi
     * el detalle de las reglas que fijo Lucas.
     *
     * @param  array                     $row              Fila del Excel en proceso.
     * @param  int|null                  $provider_id      Proveedor de esta fila (columna o el fijo del import).
     * @param  \App\Models\Article|null  $existing_article Artículo ya persistido (si existe) para
     *                                                      preservar sus descuentos tagueados cuando
     *                                                      corresponda. Null si el artículo es nuevo.
     * @return array|null  Descriptor de lo que hay que materializar, o null si no corresponde tocar
     *                     nada:
     *                       'items'                => lista ['percentage'=>x] / ['amount'=>x]
     *                       'origen'               => ArticleDiscount::ORIGEN_*
     *                       'barrido'              => 'total' | 'acotado'
     *                       'provider_id'          => proveedor al que se taguea (int)
     *                       'provider_id_anterior' => proveedor a barrer si el barrido es acotado
     */
    private function get_provider_discounts_to_tag($row, $provider_id, $existing_article = null)
    {
        $provider_id = $this->normalizar_provider_id($provider_id);
        $columna_lateral = \App\Services\Importacion\PlanillaDePrueba::DESCUENTOS_LATERALES;
        $porcentajes_laterales = ImportHelper::getColumnValue($row, $columna_lateral, $this->columns);
        if ($provider_id !== null && $porcentajes_laterales !== null
            && $provider_id === $this->provider_id_efectivo_del_caso_a($provider_id, $existing_article)) {
            // El bloque solo informa porcentajes de este proveedor para los artículos alcanzados.
            return [
                'items' => array_map(function ($porcentaje) {
                    return ['percentage' => (float) $porcentaje];
                }, explode('_', $porcentajes_laterales)),
                'origen' => ArticleDiscount::ORIGEN_IMPORT,
                'barrido' => 'porcentajes_del_proveedor',
                'provider_id' => $provider_id,
                'provider_id_anterior' => null,
            ];
        }
        $col_percent_ignorada = ImportHelper::isIgnoredColumn('descuentos', $this->columns);
        $col_amount_ignorada  = ImportHelper::isIgnoredColumn('descuentos_montos', $this->columns);

        /*
         * CASO A (ninguna columna de descuentos mapeada): el proveedor que manda es el que va a
         * quedar ESCRITO en el articulo, no el que trae la fila. Ver
         * provider_id_efectivo_del_caso_a(): resuelve el fallback al proveedor del articulo y el
         * tilde "actualizar proveedor" apagado.
         *
         * 🔴 Con alguna columna mapeada se mantiene el camino legado (descuentos globales, sin tag)
         * que ya existia para las filas sin proveedor. Cambiarlo convertiria en tagueados
         * descuentos que hoy son globales, en importaciones que ya andan.
         */
        if ($col_percent_ignorada && $col_amount_ignorada) {
            $provider_id = $this->provider_id_efectivo_del_caso_a($provider_id, $existing_article);
        }

        // Nunca se tagea un descuento sin proveedor conocido (misma regla que
        // ArticleProviderDiscountHelper::sync_provider_discounts).
        if (is_null($provider_id)) {
            return null;
        }

        // El estandar del proveedor solo aplica cuando la columna de % NO esta mapeada: la columna
        // del Excel siempre manda por sobre el estandar (regla 1 de Lucas). Igual que en develop.
        $estandar_percentages = $col_percent_ignorada
            ? $this->get_provider_standard_discount_percentages($provider_id)
            : [];

        /*
         * CASO A — ninguna columna de descuentos mapeada. Lo unico que se puede materializar es el
         * estandar del proveedor, y con sus propias reglas de cuando corresponde tocarlo.
         *
         * 🔴 EL GATE DE LA PREFERENCIA VIVE ACA, Y SOLO ACA. Ver la nota larga del CASO B, abajo,
         * antes de mudarlo a ningun lado.
         *
         * 🔴 El usuario va EXPLICITO. El import corre en ProcessArticleChunk, que es ShouldQueue:
         * en el worker no hay sesion ni Auth::user(), asi que dejar que el helper resuelva por su
         * cuenta daria false SIEMPRE y la preferencia quedaria muerta aca, sin ningun error que lo
         * delate. Es el mismo pozo que documenta MasiveUpdateHelper.
         */
        if ($col_percent_ignorada && $col_amount_ignorada) {

            // Preferencia apagada: no se materializa ningun estandar y no se toca NADA de lo que el
            // articulo ya tenga.
            if (!$this->debe_aplicar_descuentos_al_asignar()) {
                return null;
            }

            return $this->get_estandar_del_proveedor_para_tagear($provider_id, $estandar_percentages, $existing_article);
        }

        /*
         * CASO B — al menos una columna de descuentos mapeada. De aca para abajo es EXACTAMENTE
         * develop: la planilla manda, el estandar del proveedor se vuelca sin consultar la
         * preferencia, el barrido es total y el origen es `import`.
         *
         * 🔴 POR QUE EL GATE DE LA PREFERENCIA NO ESTA ACA, y por que no hay que "unificarlo" con
         * el del CASO A dentro de seis meses:
         *
         * El unico caso que quedaria gateado es el MIXTO (montos mapeados, porcentajes no) con la
         * preferencia apagada. Ahi el estandar quedaria en [], no se volcaria ningun porcentaje, y
         * el barrido total de sync_provider_discounts() —que borra los tagueados de CUALQUIER
         * proveedor— se llevaria puestos los porcentajes que el articulo ya tenia sin reponer nada:
         * el costo SUBE en silencio. Se intento tapar ese agujero preservando lo existente con
         * get_tagged_discount_percentages(), y salio PEOR: ese helper trae los porcentajes de
         * cualquier proveedor y se re-crean tagueados al proveedor de la fila, con origen `import`.
         * Un articulo del proveedor A con un 12% tagueado a A y origen `compra` (una bonificacion
         * negociada de verdad), importado con proveedor fijo B, terminaba con ese 12% tagueado a B
         * y con origen `import` — B nunca negocio ese 12%, y el origen es justo el campo que mira
         * ArticleProviderDiscountHelper::clasificar_articulo(), asi que la propagacion desde la
         * ficha despues lo pisaba como si fuera cualquier cosa. Ademas se perdia `editado_a_mano`.
         *
         * Las dos salidas eran migrar descuentos entre proveedores (destructivo e irreversible) o
         * dejar el CASO B como viene funcionando hace meses. Se eligio lo segundo: el mixto es un
         * caso de borde raro (mapear montos y no porcentajes) y cero regresion le gana a cumplir el
         * criterio literal ahi. Es coherente con la regla que fijo Lucas: si hay alguna columna de
         * descuentos mapeada, manda el Excel y esta rama se gobierna como siempre.
         */

        $items = [];

        if (!$col_percent_ignorada) {

            $discounts_percent_str = ImportHelper::getColumnValue($row, 'descuentos', $this->columns);

            if (
                is_null($discounts_percent_str)
                && !$this->permite_valores_en_blanco('descuentos')
            ) {
                // Prompt 310: celda vacía + flag OFF -> se preserva lo tagueado existente
                // (sync_provider_discounts sobreescribe TODO, por eso hay que traerlo explícito).
                foreach ($this->get_tagged_discount_percentages($existing_article) as $percentage) {
                    $items[] = ['percentage' => $percentage];
                }
            } else if ($discounts_percent_str) {

                $new_percents = array_filter(array_map(function ($chunk) {
                    return self::get_number_forgiving($chunk);
                }, explode('_', $discounts_percent_str)));

                foreach ($new_percents as $percentage) {
                    $items[] = ['percentage' => $percentage];
                }
            }
            // discounts_percent_str vacío + flag ON -> no agrega nada -> borra (comportamiento legado).

        } else {

            // Columna no mapeada: se materializa el estándar del proveedor (si tiene).
            foreach ($estandar_percentages as $percentage) {
                $items[] = ['percentage' => $percentage];
            }
        }

        if (!$col_amount_ignorada) {

            $discounts_amount_str = ImportHelper::getColumnValue($row, 'descuentos_montos', $this->columns);

            if (
                is_null($discounts_amount_str)
                && !$this->permite_valores_en_blanco('descuentos_montos')
            ) {
                foreach ($this->get_tagged_discount_amounts($existing_article) as $amount) {
                    $items[] = ['amount' => $amount];
                }
            } else if ($discounts_amount_str) {

                $new_amounts = array_filter(array_map(function ($chunk) {
                    return self::get_number_forgiving($chunk);
                }, explode('_', $discounts_amount_str)));

                foreach ($new_amounts as $amount) {
                    $items[] = ['amount' => $amount];
                }
            }
        }

        return [
            'items'                => $items,
            'origen'               => ArticleDiscount::ORIGEN_IMPORT,
            /* La planilla es la fuente completa de los descuentos de la fila: barrido total, como
               desde el prompt 307. */
            'barrido'              => 'total',
            'provider_id'          => $provider_id,
            'provider_id_anterior' => null,
        ];
    }

    /**
     * Mision `descuentos-proveedor-en-import` (5/9/2026): rama del CASO A, o sea cuando el Excel no
     * trae NINGUNA columna de descuentos y lo unico que se puede materializar es el estandar del
     * proveedor (`provider_discounts`).
     *
     * Las reglas que fijo Lucas y que decide este metodo:
     *
     *   - Reimportar la misma lista con el mismo proveedor NO rehace los descuentos: el disparador
     *     es asignar o cambiar el proveedor, no cada corrida. Rehacerlos en cada import le borraria
     *     al comercio las ediciones que le haya hecho a los descuentos tagueados desde entonces.
     *   - Excepcion aprobada: si el articulo tiene proveedor P y NO tiene ningun descuento tagueado
     *     a P, se le materializan igual aunque P no haya cambiado. Es el catalogo anterior a la
     *     preferencia: no pisa nada porque no hay nada que pisar, y se pone al dia solo a medida
     *     que el comercio importa.
     *
     * 🔴 El barrido es ACOTADO, nunca el barrido total ciego de `sync_provider_discounts()`: aca la
     * planilla no trajo descuentos, asi que no es la fuente de verdad de nada. Los tagueados de
     * OTROS proveedores —que pueden ser la bonificacion negociada de una compra real— no son de
     * esta operacion para borrarlos. Y es asimetrico entre el proveedor anterior y el nuevo: ver la
     * nota de ActualizarBBDD::materializar_discounts_tagueados(), que es donde se ejecuta.
     *
     * @param  int                       $provider_id           Proveedor al que se taguea.
     * @param  array                     $estandar_percentages  Bonificaciones estandar del proveedor.
     * @param  \App\Models\Article|null  $existing_article      Articulo persistido, si lo hay.
     * @return array|null
     */
    private function get_estandar_del_proveedor_para_tagear($provider_id, $estandar_percentages, $existing_article)
    {
        // Sin estandar utilizable no hay nada que tagear: se deja intacto lo que el articulo ya
        // tuviera.
        if (empty($estandar_percentages)) {
            return null;
        }

        $provider_id_anterior = $this->provider_id_del_articulo_persistido($existing_article);

        $es_asignacion_o_cambio = ($provider_id_anterior !== $provider_id);

        if (
            !$es_asignacion_o_cambio
            && !$this->sin_descuentos_tagueados_del_proveedor($existing_article, $provider_id)
        ) {
            return null;
        }

        $items = [];

        foreach ($estandar_percentages as $percentage) {
            $items[] = ['percentage' => $percentage];
        }

        return [
            'items'                => $items,
            'origen'               => ArticleDiscount::ORIGEN_FICHA_PROVEEDOR,
            'barrido'              => 'acotado',
            'provider_id'          => $provider_id,
            'provider_id_anterior' => $provider_id_anterior,
        ];
    }

    /**
     * Preferencia del comercio, memoizada por chunk (ver $debe_aplicar_descuentos_al_asignar).
     *
     * @return bool
     */
    private function debe_aplicar_descuentos_al_asignar()
    {
        if (is_null($this->debe_aplicar_descuentos_al_asignar)) {

            $this->debe_aplicar_descuentos_al_asignar = ArticleProviderDiscountHelper::debe_aplicar_al_asignar($this->user);
        }

        return $this->debe_aplicar_descuentos_al_asignar;
    }

    /**
     * Normaliza un provider_id a int-o-null.
     *
     * 🔴 Existe para poder comparar los dos lados con `===`. El de la fila puede venir del Excel
     * como string y el del articulo sale de la base como int; en PHP 7.4 `5 == ''` es FALSE, asi
     * que una comparacion floja manda la fila por la rama equivocada y le barre los descuentos a un
     * articulo que no cambio de proveedor. Es el mismo cuidado que ya esta escrito en
     * ArticleProviderDiscountHelper::aplicar_al_asignar_proveedor().
     *
     * @param  mixed $provider_id
     * @return int|null
     */
    private function normalizar_provider_id($provider_id)
    {
        if (is_null($provider_id) || $provider_id === '' || (int) $provider_id === 0) {
            return null;
        }

        return (int) $provider_id;
    }

    /**
     * Proveedor del articulo YA PERSISTIDO, normalizado.
     *
     * Un articulo sin `id` es uno que esta naciendo en esta misma importacion (el fake de la cola
     * de creacion): su proveedor "anterior" es null, porque antes de esta corrida no existia. Sin
     * esta distincion, una fila que mergea sobre un fake con proveedor P veria old === new y no le
     * materializaria nunca los descuentos al articulo nuevo.
     *
     * @param  \App\Models\Article|null $article
     * @return int|null
     */
    private function provider_id_del_articulo_persistido($article)
    {
        if (is_null($article) || !($article instanceof Article) || empty($article->id)) {
            return null;
        }

        return $this->normalizar_provider_id($article->provider_id);
    }

    /**
     * Proveedor EFECTIVO del CASO A: el que el articulo va a tener despues de esta importacion.
     *
     * 🔴 No es el de la fila. Para un articulo YA PERSISTIDO hay dos razones por las que el
     * proveedor de la fila NO es el que va a quedar escrito, y las dos terminan tagueandole al
     * articulo los descuentos de un proveedor que no es el suyo:
     *
     *   1. La fila no trae proveedor (ni columna ni proveedor fijo del import) pero el articulo si
     *      tiene uno. Es el fallback que hace que la regla 3 (articulo con proveedor P y sin ningun
     *      descuento tagueado a P) tenga efecto sobre el Excel mas comun de todos, el de
     *      actualizacion de costos a secas.
     *
     *   2. El tilde "actualizar proveedor" esta APAGADO. Eso significa literalmente "actualizame
     *      los costos aunque el articulo sea de otro proveedor, pero no me cambies el proveedor":
     *      get_modified_fields() saca `provider_id` de los cambios, asi que el articulo se queda
     *      con el suyo. Tomando el de la fila, un import con proveedor fijo P sobre un articulo del
     *      proveedor A le borraba a A sus descuentos tagueados y le materializaba los de P, con
     *      `article_discounts.provider_id = P` colgando de un `articles.provider_id = A` y el
     *      costo_real recalculado con los descuentos equivocados. Y como old !== new seguia siendo
     *      cierto, se repetia en CADA corrida.
     *
     * Con el efectivo = el del articulo, old === new y la fila cae donde corresponde: en la regla
     * 3, que le materializa los suyos solo si todavia no los tiene.
     *
     * @param  int|null                 $provider_id_de_la_fila  Ya normalizado.
     * @param  \App\Models\Article|null $existing_article
     * @return int|null
     */
    private function provider_id_efectivo_del_caso_a($provider_id_de_la_fila, $existing_article)
    {
        $provider_id_del_articulo = $this->provider_id_del_articulo_persistido($existing_article);

        // Articulo naciendo en esta importacion (o fila con proveedor y sin articulo previo): el
        // proveedor de la fila es el que se va a escribir, no hay nada anterior que lo pise.
        if (is_null($existing_article) || !($existing_article instanceof Article) || empty($existing_article->id)) {
            return $provider_id_de_la_fila;
        }

        if (is_null($provider_id_de_la_fila)) {
            return $provider_id_del_articulo;
        }

        // Ver el punto 2 del bloque de arriba: con el tilde apagado el proveedor del articulo no se
        // toca, asi que el efectivo es el suyo (incluso si es null: un articulo que se queda sin
        // proveedor no puede recibir descuentos tagueados a ninguno).
        if (!$this->actualizar_proveedor) {
            return $provider_id_del_articulo;
        }

        return $provider_id_de_la_fila;
    }

    /**
     * Si el articulo NO tiene ningun `article_discount` tagueado a ese proveedor. Es la excepcion
     * que aprobo Lucas a la regla de "reimportar no rehace nada" (ver
     * get_estandar_del_proveedor_para_tagear).
     *
     * @param  \App\Models\Article|null $article
     * @param  int                      $provider_id
     * @return bool
     */
    private function sin_descuentos_tagueados_del_proveedor($article, $provider_id)
    {
        if (is_null($article) || !($article instanceof Article) || empty($article->id)) {
            return true;
        }

        $articulos_con_tagueados = $this->get_articulos_con_tagueados_del_proveedor($provider_id);

        return !isset($articulos_con_tagueados[(int) $article->id]);
    }

    /**
     * Set de `article_id` que YA tienen algun descuento tagueado a ese proveedor, como mapa
     * [article_id => true] para preguntar con isset().
     *
     * 🔴 Existe por rendimiento, y no es un detalle: sin esto se dispara un `SELECT EXISTS` POR
     * FILA del Excel, justo en el caso mas comun de todos (planilla de costos sin columnas de
     * descuentos, preferencia prendida, mismo proveedor) — 10.000 a 20.000 queries extra en una
     * importacion, para una respuesta que es siempre la misma. Es el mismo idiom que ya usan la
     * preferencia del comercio ($debe_aplicar_descuentos_al_asignar) y el estandar del proveedor
     * ($provider_standard_discounts_cache): una consulta por chunk, memoizada.
     *
     * La foto se saca una sola vez por chunk y eso es correcto: los descuentos de esta importacion
     * los escribe ActualizarBBDD DESPUES de procesar todas las filas, asi que la base no cambia
     * mientras se recorre el Excel.
     *
     * No hace falta filtrar por usuario: un `provider` pertenece a un solo comercio, asi que sus
     * descuentos tagueados solo pueden colgar de articulos de ese comercio.
     *
     * @param  int $provider_id
     * @return array [article_id => true]
     */
    private function get_articulos_con_tagueados_del_proveedor($provider_id)
    {
        $provider_id = (int) $provider_id;

        if (isset($this->articulos_con_tagueados_por_proveedor[$provider_id])) {
            return $this->articulos_con_tagueados_por_proveedor[$provider_id];
        }

        $ids = ArticleDiscount::where('provider_id', $provider_id)
                                    ->distinct()
                                    ->pluck('article_id')
                                    ->map(function ($id) {
                                        return (int) $id;
                                    })
                                    ->all();

        $this->articulos_con_tagueados_por_proveedor[$provider_id] = array_fill_keys($ids, true);

        return $this->articulos_con_tagueados_por_proveedor[$provider_id];
    }

    /**
     * Mision `descuentos-proveedor-en-import` (5/9/2026): unico lugar donde se decide que hace el
     * import con los descuentos de una fila, para los tres call sites (crear, mergear sobre un
     * articulo pendiente de crear, actualizar uno existente).
     *
     * Estaba triplicado —la misma bifurcacion `if (empty($provider_id)) { legado } else
     * { tagueado }` copiada en tres lugares— y esta mision le agregaba una cuarta rama a cada
     * copia. Se unifica aca: las claves del cache se escriben en un solo lado y la decision vive en
     * un solo lugar.
     *
     * 🔴 TODA la decision —items, origen, barrido, proveedor y proveedor anterior— viaja ADENTRO de
     * UNA sola clave, y esa clave lleva el prefijo `__` de los marcadores internos. Las dos cosas
     * son por lo mismo, y no es cosmetico: el array de articulos actualizados se serializa ENTERO
     * al pivot `updated_props` del chunk (ArticleImportHelper::update_article_import_result()), que
     * es lo que la pantalla "detalle del lote" le muestra al comercio (ArticulosCreados.vue).
     *
     * Esa pantalla imprime una linea por cada clave de primer nivel cuyo valor NO sea un objeto,
     * asi que `provider_discounts_to_tag_provider_id` —un int suelto— venia imprimiendo
     * "Provider Discounts To Tag Provider Id: 7" en la pantalla del cliente desde el prompt 307.
     * Anidado desaparece, sin tocar la SPA.
     *
     * Y el prefijo `__` es el que deja la decision del lado de los marcadores internos de
     * ProcessRow (`__match_key`, `__bar_code`, `__back_out_aplicado`): ActualizarBBDD los descarta
     * POR PREFIJO en los dos caminos de guardar_articulos(), asi que no pueden llegar al
     * INSERT/UPDATE y tumbar el lote entero con un "Unknown column" — que es exactamente lo que
     * pasa cuando una clave nueva depende de acordarse de agregarla a una lista. Ver la nota larga
     * en ActualizarBBDD::guardar_articulos().
     *
     * Los nombres viejos (`provider_discounts_to_tag` y `provider_discounts_to_tag_provider_id`)
     * siguen en esas listas de descarte y los sigue leyendo
     * ActualizarBBDD::materializar_discounts_tagueados(), pero como GUARDA DEFENSIVA: hoy no los
     * escribe nadie —este mismo metodo los borra unas lineas mas abajo y nunca los vuelve a poner—
     * y solo llegarian desde otro camino que instanciara estas clases con un cache armado a la
     * vieja.
     *
     * 🔴 NO es compatibilidad con chunks encolados antes del deploy, como decia este comentario
     * hasta el 5/9/2026. Esa premisa es falsa y esta medida: ProcessArticleChunk::__construct()
     * recibe el path del CSV y escalares, ninguna fila procesada, y su handle() instancia
     * ArticleImport, que crea ProcessRow y ActualizarBBDD en la MISMA ejecucion. El cache vive
     * adentro de una corrida y no cruza la cola nunca.
     *
     * @param  array                    $destino           $data / $merged / $cambios, por referencia.
     * @param  array                    $row               Fila del Excel.
     * @param  mixed                    $provider_id       Proveedor de la fila (columna o fijo del import).
     * @param  \App\Models\Article|null $existing_article  Articulo contra el que se compara.
     * @return void
     */
    private function set_discounts_de_la_fila(&$destino, $row, $provider_id, $existing_article = null)
    {
        /*
         * Se limpian siempre las claves antes de decidir: en el merge de la cola de creacion, una
         * fila posterior tiene que poder DEJAR SIN descuentos lo que dejo una anterior, y no
         * arrastrar la decision vieja.
         */
        unset(
            $destino['discounts'],
            $destino['__provider_discounts_to_tag'],
            /* Nombres del prompt 307: pueden venir en un $merged armado por una fila anterior. */
            $destino['provider_discounts_to_tag'],
            $destino['provider_discounts_to_tag_provider_id']
        );

        $tagueados = $this->get_provider_discounts_to_tag($row, $provider_id, $existing_article);

        if (!is_null($tagueados)) {

            $destino['__provider_discounts_to_tag'] = [
                'items'                => $tagueados['items'],
                'origen'               => $tagueados['origen'],
                'barrido'              => $tagueados['barrido'],
                'provider_id'          => $tagueados['provider_id'],
                'provider_id_anterior' => $tagueados['provider_id_anterior'],
            ];
        }

        /*
         * Camino legado (descuentos globales, sin tag) para las filas que NO traen proveedor: es el
         * comportamiento de siempre y se conserva tal cual. Cuando el fallback de arriba resolvio
         * un proveedor, esto es un no-op: get_discounts_diff() devuelve vacio si ninguna de las dos
         * columnas de descuentos esta mapeada, que es la unica condicion en la que el fallback
         * actua.
         */
        if (empty($provider_id)) {

            $discounts_diff = $this->get_discounts_diff($existing_article, $row);

            if (!empty($discounts_diff)) {
                $destino['discounts'] = $discounts_diff;
            }
        }
    }

    /**
     * Prompt 310: porcentajes de descuentos ya "tagueados" (con provider_id, de cualquier
     * proveedor) para un artículo persistido. Se usa para preservarlos cuando la celda de
     * "descuentos" vino vacía y el flag "permitir_valores_en_blanco" está en false.
     *
     * @param  \App\Models\Article|null $article  Artículo a consultar; null o sin id -> sin datos.
     * @return array<float>
     */
    private function get_tagged_discount_percentages($article): array
    {
        if (is_null($article) || !($article instanceof Article) || empty($article->id)) {
            return [];
        }

        return \App\Models\ArticleDiscount::where('article_id', $article->id)
            ->whereNotNull('provider_id')
            ->whereNotNull('percentage')
            ->pluck('percentage')
            ->map(function ($p) {
                return (float) $p;
            })
            ->all();
    }

    /**
     * Prompt 310: montos de descuentos ya "tagueados" para un artículo persistido.
     * Misma finalidad que get_tagged_discount_percentages() pero para la columna "descuentos_montos".
     *
     * @param  \App\Models\Article|null $article  Artículo a consultar; null o sin id -> sin datos.
     * @return array<float>
     */
    private function get_tagged_discount_amounts($article): array
    {
        if (is_null($article) || !($article instanceof Article) || empty($article->id)) {
            return [];
        }

        return \App\Models\ArticleDiscount::where('article_id', $article->id)
            ->whereNotNull('provider_id')
            ->whereNotNull('amount')
            ->pluck('amount')
            ->map(function ($a) {
                return (float) $a;
            })
            ->all();
    }

    /**
     * Devuelve los porcentajes estándar (ProviderDiscount.percentage) de un proveedor,
     * cacheados en memoria por provider_id para no repetir la consulta en cada fila del Excel.
     *
     * @param  int $provider_id
     * @return array<float>
     */
    private function get_provider_standard_discount_percentages($provider_id)
    {
        if (isset($this->provider_standard_discounts_cache[$provider_id])) {
            return $this->provider_standard_discounts_cache[$provider_id];
        }

        $percentages = \App\Models\ProviderDiscount::where('provider_id', $provider_id)
            ->whereNotNull('percentage')
            ->pluck('percentage')
            ->map(function ($p) {
                return (float) $p;
            })
            ->filter(function ($p) {
                return $p != 0;
            })
            ->values()
            ->all();

        $this->provider_standard_discounts_cache[$provider_id] = $percentages;

        return $percentages;
    }

    private function get_surchages_diff($article, $row)
    {
        $surchages_percent_str = ImportHelper::getColumnValue($row, 'recargos', $this->columns);
        $surchages_amount_str = ImportHelper::getColumnValue($row, 'recargos_montos', $this->columns);

        $diffs = [];


        // Si se ignoraron ambos columnas de recargos, se retorna empty para que no modifique en la bbdd
        if (
            ImportHelper::isIgnoredColumn('recargos', $this->columns)
            && ImportHelper::isIgnoredColumn('recargos_montos', $this->columns)
        ) {
            return $diffs;
        }

        // 🔹 1. Parsear nuevos valores del Excel
        $new_percents = [];
        if ($surchages_percent_str) {
            $chunks = explode('_', $surchages_percent_str);
            foreach ($chunks as $chunk) {
                $chunk = trim($chunk);
                if ($chunk === '') {
                    continue;
                }

                $final_flag = false;
                if (substr($chunk, -1) === 'F' || substr($chunk, -1) === 'f') {
                    $final_flag = true;
                    $chunk = substr($chunk, 0, -1);
                }

                $value = self::get_number_forgiving($chunk, $this->interpretacion_punto);
                $new_percents[] = [
                    'value' => $value,
                    'final' => $final_flag,
                ];
            }
        }

        $new_amounts = [];
        if ($surchages_amount_str) {
            $chunks = explode('_', $surchages_amount_str);
            foreach ($chunks as $chunk) {
                $chunk = trim($chunk);
                if ($chunk === '') {
                    continue;
                }

                $final_flag = false;
                if (substr($chunk, -1) === 'F' || substr($chunk, -1) === 'f') {
                    $final_flag = true;
                    $chunk = substr($chunk, 0, -1);
                }

                $value = self::get_number_forgiving($chunk, $this->interpretacion_punto);
                $new_amounts[] = [
                    'value' => $value,
                    'final' => $final_flag,
                ];
            }
        }

        // 🔹 2. Obtener los valores actuales de BD
        $old_percents = [];
        $old_amounts = [];

        if ($article) {
            /* loadMissing: si vino precargado por lote (ArticleIndexCache::precargar_modelos), no consulta. */
            $article->loadMissing('article_surchages');
            // $this->log('article_surchages:');
            // $this->log($article->article_surchages);
        }

        if ($article && $article->article_surchages) {
            foreach ($article->article_surchages as $sur) {
                if (!is_null($sur->percentage)) {
                    $old_percents[] = [
                        'value' => (float)$sur->percentage,
                        'final' => (bool)$sur->luego_del_precio_final,
                    ];
                } elseif (!is_null($sur->amount)) {
                    $old_amounts[] = [
                        'value' => (float)$sur->amount,
                        'final' => (bool)$sur->luego_del_precio_final,
                    ];
                }
            }
        }

        /*
         * Prompt 310: mismo criterio que get_discounts_diff(). Columna mapeada + celda vacía +
         * flag "permitir_valores_en_blanco" OFF (default) -> se omite la comparación para no
         * borrar los recargos existentes. Flag ON -> comportamiento legado (borra).
         */
        // 🔹 3. Comparar porcentajes
        if (
            (!is_null($surchages_percent_str) || $this->permite_valores_en_blanco('recargos'))
            && !$this->compare_surchages_arrays($old_percents, $new_percents)
        ) {
            $diffs[] = [
                'type' => '%',
                '__diff__surchages_percent' => [
                    'old' => $old_percents,
                    'new' => $new_percents,
                ],
            ];
        }

        // 🔹 4. Comparar montos
        if (
            (!is_null($surchages_amount_str) || $this->permite_valores_en_blanco('recargos_montos'))
            && !$this->compare_surchages_arrays($old_amounts, $new_amounts)
        ) {
            $diffs[] = [
                'type' => 'amount',
                '__diff__surchages_amount' => [
                    'old' => $old_amounts,
                    'new' => $new_amounts,
                ],
            ];
        }

        return $diffs;
    }

    /**
     * Compara dos arrays de recargos (considerando valor y flag "final")
     */
    private function compare_surchages_arrays($old, $new)
    {
        if (count($old) !== count($new)) {
            return false;
        }

        foreach ($old as $index => $item) {
            $old_val = isset($item['value']) ? (float)$item['value'] : 0.0;
            $new_val = isset($new[$index]['value']) ? (float)$new[$index]['value'] : 0.0;

            $old_final = !empty($item['final']);
            $new_final = !empty($new[$index]['final']);

            if ($old_val !== $new_val || $old_final !== $new_final) {
                return false;
            }
        }

        return true;
    }

    /**
     * Verifica si el bar_code o el provider_code del artículo a crear ya existe en la BD.
     * Usa el snapshot $this->article_index para evitar queries adicionales.
     * Solo considera IDs reales (no fakes), ya que los fakes son artículos del mismo chunk.
     *
     * @param array $data Datos del artículo a crear.
     * @return bool True si alguno de los códigos ya existe en un artículo real de la BD.
     */
    protected function bar_code_or_provider_code_already_in_bd(array $data): bool
    {
        /*
         * Chequear bar_code contra el índice de bar_codes.
         * La entrada es una LISTA de ids (formato nuevo) o un escalar (índice viejo
         * cacheado); index_entry_to_ids soporta ambos. Alcanza con que UNO de los ids
         * sea real (no fake) para considerar que el código ya existe en BD.
         */
        if (!empty($data['bar_code'])) {
            $ids_bc = ArticleIndexCache::index_entry_to_ids($this->article_index['bar_codes'][(string)$data['bar_code']] ?? null);
            foreach ($ids_bc as $id_val) {
                if (strncmp((string)$id_val, 'fake_', strlen('fake_')) !== 0) {
                    return true;
                }
            }
        }

        /* Chequear provider_code contra el índice de provider_codes por proveedor. */
        if (!empty($data['provider_code']) && !empty($data['provider_id'])) {
            $pc_index = $this->article_index['provider_codes'][(int)$data['provider_id']]
                [(string)$data['provider_code']] ?? null;

            if (is_array($pc_index)) {
                foreach ($pc_index as $id) {
                    if (strncmp((string)$id, 'fake_', strlen('fake_')) !== 0) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    function log($text) {
        if (config('app.APP_ENV') == 'local') {
            Log::info($text);
        }
    }

}
