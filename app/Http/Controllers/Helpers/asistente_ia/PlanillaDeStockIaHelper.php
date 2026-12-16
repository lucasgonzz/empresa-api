<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\import\excel\OpenSpoutCompatible;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * LA PLANILLA DE STOCK: lee una planilla adjunta (xlsx, xls o csv) con un código y una cantidad por fila, ubica cada código
 * entre los artículos del negocio y separa lo que se puede ajustar de lo que queda afuera, con su motivo (misión
 * asistente-diario-20261216, tanda T1, S1).
 *
 * 🔴 EL CASO REAL (Servian, 15/12/2026). Nicolás quería cargar el conteo de todo su inventario desde un Excel. El asistente
 * lee de una planilla 3 hojas × 200 filas y la tarjeta de lote admite 60 renglones: el modelo habría tenido que escribir
 * miles de renglones a mano. Esta clase lee la planilla ENTERA en el servidor y el modelo no ve ni una fila.
 *
 * Reglas que no se negocian (el revisor las va a apretar):
 *   - NADA SE ADIVINA. Las columnas se reconocen por su encabezado (o las nombra la persona); si hay más de una candidata o
 *     ninguna, se pregunta con los encabezados y tres filas de muestra. El modo y la hoja los decide quien llama. Un código
 *     que cae en más de un artículo es ambiguo y queda afuera con sus candidatos. Una cantidad que puede leerse de dos
 *     formas («1.500») queda afuera.
 *   - NADA SE CORTA EN SILENCIO. Con más de TOPE_FILAS filas con datos se rechaza la planilla entera diciendo el tope.
 *   - UN CÓDIGO ES TEXTO. Se lee como texto y se compara como texto: «007891234» no es «7891234», y un número grande de una
 *     celda numérica de Excel se escribe entero, nunca en notación científica.
 *   - NUNCA OTRO COMERCIO. Toda consulta lleva el dueño y excluye los artículos borrados.
 *
 * Se lee en streaming (openspout para xlsx, fgetcsv para csv): una planilla de 20.000 filas cuesta décimas de segundo y unos
 * 44 MB. Un .xls (65.536 filas como máximo) se lee con PhpSpreadsheet filtrando las columnas que se usan.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types, sin el operador nullsafe.
 */
class PlanillaDeStockIaHelper
{
    /** Filas con datos que admite una planilla. Con más se rechaza entera: nunca se corta en silencio. */
    const TOPE_FILAS = 20000;

    /** Filas que se RECORREN como mucho (con o sin datos): una planilla con cientos de miles de renglones vacíos no se lee hasta el final. */
    const FILAS_RECORRIDAS_MAXIMAS = 120000;

    /** Cuántas filas con algo se miran para encontrar el encabezado. */
    const FILAS_DE_ENCABEZADO = 10;

    /** Filas de muestra que se devuelven cuando hay que preguntar cuáles son las columnas. */
    const FILAS_DE_MUESTRA = 3;

    /** Columnas que se leen de cada fila. */
    const MAX_COLUMNAS = 60;

    /** Cuántos artículos candidatos se muestran de un código ambiguo. */
    const MAX_CANDIDATOS = 5;

    /** Cuántos códigos se buscan por consulta con el IN exacto (usa los índices por comercio). */
    const LOTE_EXACTO = 500;

    /** Cuántos códigos se buscan por consulta con la comparación sin espacios ni guiones (barre los artículos del dueño). */
    const LOTE_NORMALIZADO = 1000;

    /** Cantidad máxima que se acepta en una fila (la columna es decimal(12,2)). */
    const CANTIDAD_MAXIMA = 999999999;

    /** Formatos de planilla que se aceptan. */
    const FORMATOS = ['xlsx', 'xls', 'csv'];

    /** El disco privado donde viven los adjuntos (ArchivosAdjuntosIaHelper). */
    const DISCO = 'local';

    /** Los modos. */
    const MODO_FIJAR = 'fijar';

    const MODO_SUMAR = 'sumar';

    /** Los tipos de código que se pueden pedir para acotar la búsqueda. */
    const TIPO_BARRAS = 'codigo_de_barras';

    const TIPO_PROVEEDOR = 'codigo_de_proveedor';

    const TIPO_SKU = 'sku';

    /** Los motivos por los que una fila queda afuera. Son los textos que ve la persona (y el Excel de lo que quedó afuera). */
    const MOTIVO_SIN_CODIGO = 'sin código';

    const MOTIVO_SIN_CANTIDAD = 'sin cantidad';

    const MOTIVO_NO_ES_NUMERO = 'la cantidad no es un número';

    const MOTIVO_NEGATIVA = 'cantidad negativa';

    const MOTIVO_AMBIGUA = 'cantidad ambigua: con un punto y tres cifras puede ser un millar o un decimal (escribila con coma)';

    const MOTIVO_DECIMALES = 'la cantidad tiene más de 2 decimales';

    const MOTIVO_GRANDE = 'cantidad demasiado grande';

    const MOTIVO_CERO_AL_SUMAR = 'cantidad 0: no hay nada que sumar';

    const MOTIVO_NO_ENCONTRADO = 'no encontrado';

    const MOTIVO_AMBIGUO = 'ambiguo: el código está en más de un artículo';

    const MOTIVO_VARIANTES = 'artículo con variantes: su stock se carga variante por variante desde el Listado';

    const MOTIVO_REPARTIDO = 'artículo con el stock repartido por depósitos: se ajusta en su depósito';

    const MOTIVO_REPETIDO = 'repetido con cantidades distintas';

    const MOTIVO_APROXIMADO_REPETIDO = 'código aproximado (sin espacios ni guiones) que cae en un artículo que otro código de la planilla ya tomó exacto: no se suma';

    /** El grupo con el que se cuentan juntos los «tiene X y sumando Y sigue en negativo» (cada uno lleva sus números en su motivo). */
    const MOTIVO_NEGATIVO_AL_SUMAR = 'sumando, el stock sigue en negativo: corregilo aparte';

    // =====================================================================
    // 1. Qué planilla
    // =====================================================================

    /**
     * Las planillas que la persona mandó en ESTA conversación, la más nueva primero: [{mensaje_id, orden, nombre, tipo, path}].
     *
     * Sólo mira los mensajes de la persona de esta conversación (nunca los de otra) y sólo los archivos xlsx, xls o csv que
     * siguen guardados. Una planilla mandada hace varios mensajes se encuentra igual.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @return array<int, array<string, mixed>>
     */
    public static function adjuntas(AiConversation $conversation): array
    {
        $mensajes = AiMessage::where('ai_conversation_id', $conversation->id)
            ->where('rol', 'user')
            ->whereNotNull('archivos')
            ->orderBy('id', 'DESC')
            ->limit(60)
            ->get();

        $carpeta = 'asistente_archivos/' . (int) $conversation->user_id . '/';

        $adjuntas = [];

        foreach ($mensajes as $mensaje) {

            // Dentro de un mismo mensaje, el último archivo es el más nuevo.
            foreach (array_reverse(ArchivosAdjuntosIaHelper::datos($mensaje)) as $entrada) {

                $tipo = strtolower((string) ($entrada['tipo'] ?? ''));
                $path = (string) ($entrada['path'] ?? '');

                if (!in_array($tipo, self::FORMATOS, true) || $path === '') {
                    continue;
                }

                // La ruta tiene que ser de la carpeta del dueño de la conversación, sin «..»: nunca un archivo ajeno.
                if (strpos($path, $carpeta) !== 0 || strpos($path, '..') !== false) {
                    continue;
                }

                if (!Storage::disk(self::DISCO)->exists($path)) {
                    continue;
                }

                $adjuntas[] = [
                    'mensaje_id' => (int) $mensaje->id,
                    'orden'      => (int) ($entrada['orden'] ?? 0),
                    'nombre'     => (string) ($entrada['nombre'] ?? 'planilla'),
                    'tipo'       => $tipo,
                    'path'       => $path,
                ];
            }
        }

        return $adjuntas;
    }

    /**
     * La planilla que pidió la persona: por nombre (igual o que lo contenga) o por número (1 = la más nueva). Sin pedido, la más nueva.
     *
     * @param  array  $adjuntas  Lo que devolvió adjuntas().
     * @param  mixed  $pedido
     * @return array|null  null si no hay ninguna con ese nombre.
     */
    public static function elegir(array $adjuntas, $pedido)
    {
        $pedido = is_scalar($pedido) ? trim((string) $pedido) : '';

        if ($pedido === '') {

            return count($adjuntas) ? $adjuntas[0] : null;
        }

        $buscado = self::normalizar($pedido);

        foreach ($adjuntas as $adjunta) {

            if (self::normalizar($adjunta['nombre']) === $buscado) {
                return $adjunta;
            }
        }

        foreach ($adjuntas as $adjunta) {

            if ($buscado !== '' && strpos(self::normalizar($adjunta['nombre']), $buscado) !== false) {
                return $adjunta;
            }
        }

        if (ctype_digit($pedido) && (int) $pedido >= 1 && (int) $pedido <= count($adjuntas)) {

            return $adjuntas[(int) $pedido - 1];
        }

        return null;
    }

    // =====================================================================
    // 2. Leer: hoja, columnas y filas
    // =====================================================================

    /**
     * Lee la planilla entera: elige la hoja, reconoce las columnas y junta las filas con datos.
     *
     * Devuelve las filas como [[numero_de_fila, codigo (texto), cantidad (el valor de la celda)], …] con los datos de lo que se leyó, o
     * la respuesta de negocio: `faltan` (qué hoja, qué columnas) con los encabezados y la muestra, o `error` (se pasa del tope, no se
     * puede abrir).
     *
     * @param  string  $ruta  Ruta del archivo en el disco.
     * @param  string  $tipo  xlsx | xls | csv
     * @param  mixed  $hoja  La que pidió el modelo (nombre o número desde 1) o null.
     * @param  mixed  $columna_codigo  Encabezado o letra, o null para reconocerla.
     * @param  mixed  $columna_cantidad  Encabezado o letra, o null para reconocerla.
     * @return array
     */
    public static function leer($ruta, $tipo, $hoja = null, $columna_codigo = null, $columna_cantidad = null): array
    {
        try {

            $hojas = self::hojas($ruta, $tipo);

        } catch (\Throwable $e) {

            return RespuestaDeCargaIa::error('No pude abrir la planilla (puede estar dañada o con contraseña). Pedile que la guarde de nuevo como .xlsx.');
        }

        $elegida = self::elegir_hoja($hojas, $hoja);

        if (RespuestaDeCargaIa::es_negativa($elegida)) {

            return $elegida;
        }

        try {

            $primeras = self::primeras_filas($ruta, $tipo, $elegida, self::FILAS_DE_ENCABEZADO);

            if (!count($primeras)) {

                return RespuestaDeCargaIa::error('La hoja «' . $elegida . '» no tiene ninguna fila con datos.');
            }

            $columnas = self::reconocer_columnas($primeras, $columna_codigo, $columna_cantidad);

            if (RespuestaDeCargaIa::es_negativa($columnas)) {

                return $columnas;
            }

            return self::leer_filas($ruta, $tipo, $elegida, $columnas);

        } catch (\Throwable $e) {

            \Illuminate\Support\Facades\Log::warning('PlanillaDeStockIaHelper: no se pudo leer la planilla', ['error' => $e->getMessage()]);

            return RespuestaDeCargaIa::error('No pude leer la planilla (puede estar dañada). Pedile que la guarde de nuevo como .xlsx.');
        }
    }

    /**
     * Las hojas de la planilla y si tienen datos: [{nombre, con_datos}]. Un csv es una sola hoja.
     *
     * @param  string  $ruta
     * @param  string  $tipo
     * @return array<int, array<string, mixed>>
     */
    protected static function hojas($ruta, $tipo): array
    {
        $ruta = self::ruta_en_disco($ruta);

        if ($tipo === 'csv') {

            return [['nombre' => 'csv', 'con_datos' => true]];
        }

        if ($tipo === 'xls') {

            $lector = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xls');

            $hojas = [];

            foreach ($lector->listWorksheetInfo($ruta) as $info) {

                $hojas[] = ['nombre' => (string) $info['worksheetName'], 'con_datos' => (int) $info['totalRows'] > 0];
            }

            return $hojas;
        }

        $lector = OpenSpoutCompatible::createXLSXReader(true);
        $lector->open($ruta);

        $hojas = [];

        try {

            foreach ($lector->getSheetIterator() as $hoja) {

                $con_datos = false;
                $vistas = 0;

                // Con las primeras 200 filas alcanza para saber si la hoja tiene algo.
                foreach ($hoja->getRowIterator() as $fila) {

                    $fila = OpenSpoutCompatible::normalizar_fila($fila);

                    foreach (array_slice($fila->getCells(), 0, self::MAX_COLUMNAS) as $celda) {

                        if (self::texto_de_celda($celda->getValue()) !== '') {
                            $con_datos = true;
                            break;
                        }
                    }

                    if ($con_datos || ++$vistas >= 200) {
                        break;
                    }
                }

                OpenSpoutCompatible::cerrar_hoja($hoja);

                $hojas[] = ['nombre' => (string) $hoja->getName(), 'con_datos' => $con_datos];
            }

        } finally {

            $lector->close();
        }

        return $hojas;
    }

    /**
     * La hoja que se lee: la pedida (por nombre o por número desde 1) o, si no se pidió ninguna, la única con datos. Con varias con
     * datos se pregunta cuál: no se adivina.
     *
     * @param  array  $hojas
     * @param  mixed  $pedida
     * @return string|array  El nombre de la hoja o la respuesta de negocio.
     */
    protected static function elegir_hoja(array $hojas, $pedida)
    {
        $nombres = [];

        foreach ($hojas as $hoja) {
            $nombres[] = $hoja['nombre'];
        }

        if (!count($nombres)) {

            return RespuestaDeCargaIa::error('La planilla no tiene ninguna hoja.');
        }

        $pedida = is_scalar($pedida) ? trim((string) $pedida) : '';

        if ($pedida !== '') {

            foreach ($nombres as $nombre) {

                if (self::normalizar($nombre) === self::normalizar($pedida)) {
                    return $nombre;
                }
            }

            if (ctype_digit($pedida) && (int) $pedida >= 1 && (int) $pedida <= count($nombres)) {

                return $nombres[(int) $pedida - 1];
            }

            return RespuestaDeCargaIa::faltan(['cuál de las hojas de la planilla (no encontré una que se llame «' . $pedida . '»)'], ['hojas' => $nombres]);
        }

        $con_datos = [];

        foreach ($hojas as $hoja) {

            if ($hoja['con_datos']) {
                $con_datos[] = $hoja['nombre'];
            }
        }

        if (count($con_datos) === 1) {

            return $con_datos[0];
        }

        if (!count($con_datos)) {

            return RespuestaDeCargaIa::error('La planilla no tiene ninguna fila con datos.');
        }

        return RespuestaDeCargaIa::faltan(['de cuál hoja de la planilla se toma el conteo (hay ' . count($con_datos) . ' con datos)'], ['hojas' => $con_datos]);
    }

    /**
     * Las primeras filas con algo de una hoja: [[numero_de_fila, [celdas]], …], hasta `$cantidad`.
     *
     * @param  string  $ruta
     * @param  string  $tipo
     * @param  string  $hoja
     * @param  int  $cantidad
     * @return array
     */
    protected static function primeras_filas($ruta, $tipo, $hoja, $cantidad): array
    {
        $ruta = self::ruta_en_disco($ruta);

        $filas = [];

        if ($tipo === 'xls') {

            foreach (self::filas_de_xls($ruta, $hoja, null, 200) as $fila) {

                if (self::fila_con_algo($fila[1])) {

                    $filas[] = $fila;

                    if (count($filas) >= $cantidad) {
                        break;
                    }
                }
            }

            return $filas;
        }

        $generador = $tipo === 'csv' ? self::filas_de_csv($ruta) : self::filas_de_xlsx($ruta, $hoja);

        $recorridas = 0;

        foreach ($generador as $fila) {

            if (self::fila_con_algo($fila[1])) {

                $filas[] = $fila;

                if (count($filas) >= $cantidad) {
                    break;
                }
            }

            if (++$recorridas > self::FILAS_RECORRIDAS_MAXIMAS) {
                break;
            }
        }

        return $filas;
    }

    /**
     * Reconoce la columna del código y la de la cantidad.
     *
     * 🔴 LOS DOS SALEN DE LA MISMA FILA DE ENCABEZADO (ronda 2, hallazgo 1). Se prueba fila por fila (las primeras con algo) y se toma la PRIMERA donde se
     * resuelven los dos: un título como «STOCK» arriba de «N° | Código | Stock» no es el encabezado, porque ahí no hay código. Por encabezado se
     * reconocen «código», «cod», «código de barras», «ean», «sku», «código proveedor»… y «cantidad», «cant», «stock», «unidades», «conteo»…, o el texto
     * que nombró la persona. Con más de una columna candidata en esa fila (dos «Cantidad») se pregunta: NUNCA se elige la primera.
     *
     * 🔴 CON LETRAS NO SE BUSCAN SINÓNIMOS (hallazgo 2). Si la persona dio las dos columnas por letra («A» y «B») no hay encabezado que reconocer: ninguna
     * fila se toma por encabezado ni se descarta, y la que no sirva queda afuera con su motivo. Una letra sólo vale como letra si ninguna fila tiene ese
     * texto como encabezado.
     *
     * @param  array  $primeras  Las primeras filas con algo.
     * @param  mixed  $pedida_codigo
     * @param  mixed  $pedida_cantidad
     * @return array  {codigo, cantidad, fila_del_encabezado, nombre_*, letra_*} o la respuesta de negocio.
     */
    protected static function reconocer_columnas(array $primeras, $pedida_codigo, $pedida_cantidad)
    {
        $pedidas = [
            'codigo'   => is_scalar($pedida_codigo) ? trim((string) $pedida_codigo) : '',
            'cantidad' => is_scalar($pedida_cantidad) ? trim((string) $pedida_cantidad) : '',
        ];

        // Cómo se resuelve cada una: por letra, por el texto de un encabezado o por sinónimos.
        $como = [];
        $letras = [];

        foreach ($pedidas as $cual => $texto) {

            if ($texto === '') {

                $como[$cual] = 'sinonimo';

            } elseif (!is_null(self::buscar_encabezado($primeras, $texto))) {

                $como[$cual] = 'nombre';

            } elseif (!is_null(self::indice_de_letra($texto))) {

                $como[$cual] = 'letra';
                $letras[$cual] = self::indice_de_letra($texto);

            } else {

                return self::preguntar_columnas($primeras, null, ['no encontré una columna que se llame «' . $texto . '» (decime el encabezado tal cual o la letra de la columna)']);
            }
        }

        // 🔴 Las columnas se piden las DOS por letra o NINGUNA (ronda 3): con una sola letra, venga o no la otra por nombre, se pregunta por las dos
        // letras (mezclar una letra con un encabezado cargaba la columna equivocada). La pregunta muestra las candidatas reales, no el título.
        if (count($letras) === 1) {

            return self::preguntar_columnas(
                $primeras,
                self::fila_de_candidatas($primeras),
                ['las dos columnas por letra juntas (la del código y la de la cantidad, por ejemplo «B» y «D»), o ninguna por letra para que las reconozca por su encabezado']
            );
        }

        // Las dos por letra: no hay encabezado. Todas las filas son datos.
        if ($como['codigo'] === 'letra' && $como['cantidad'] === 'letra') {

            if ($letras['codigo'] === $letras['cantidad']) {

                return self::preguntar_columnas($primeras, null, ['el código y la cantidad no pueden ser la misma columna']);
            }

            return self::resultado_de_columnas($letras['codigo'], $letras['cantidad'], [], 0);
        }

        $parcial = null;

        foreach ($primeras as $posicion => $fila) {

            $r = self::resolver_en_fila($fila[1], $pedidas, $como, $letras);

            if (!is_null($r['codigo']) && !is_null($r['cantidad']) && $r['codigo'] !== $r['cantidad']) {

                return self::resultado_de_columnas($r['codigo'], $r['cantidad'], $fila[1], (int) $fila[0]);
            }

            // Para preguntar se muestra la fila con MÁS candidatas (el encabezado real), no la primera con alguna (un título «STOCK»).
            if ($r['coincidencias'] > 0 && (is_null($parcial) || $r['coincidencias'] > $parcial[1]['coincidencias'])) {

                $parcial = [$posicion, $r];
            }
        }

        $faltan = [];

        if (!is_null($parcial)) {

            $r = $parcial[1];

            foreach (['codigo' => 'el código del artículo', 'cantidad' => 'la cantidad contada'] as $cual => $que) {

                if (in_array($cual, $r['ambiguas'], true)) {

                    $faltan[] = 'cuál de las columnas con ' . $que . ' (hay más de una candidata)';

                } elseif (is_null($r[$cual]) || $r['codigo'] === $r['cantidad']) {

                    $faltan[] = 'cuál columna tiene ' . $que;
                }
            }
        }

        if (!count($faltan)) {

            $faltan = ['cuál columna tiene el código del artículo', 'cuál columna tiene la cantidad contada'];
        }

        return self::preguntar_columnas($primeras, is_null($parcial) ? null : $parcial[0], $faltan);
    }

    /**
     * La posición de la fila con más celdas que parecen encabezados de código o de cantidad (la primera si empatan), o null si ninguna.
     *
     * @param  array  $primeras
     * @return int|null
     */
    protected static function fila_de_candidatas(array $primeras)
    {
        $mejor = null;
        $max = 0;

        foreach ($primeras as $posicion => $fila) {

            $cuantas = 0;

            foreach ($fila[1] as $celda) {

                $texto = self::normalizar(self::texto_de_celda($celda));

                if (in_array($texto, self::sinonimos_de_codigo(), true) || in_array($texto, self::sinonimos_de_cantidad(), true)) {
                    $cuantas++;
                }
            }

            if ($cuantas > $max) {
                $max = $cuantas;
                $mejor = $posicion;
            }
        }

        return $mejor;
    }

    /**
     * Qué columna es el código y cuál la cantidad EN UNA FILA: {codigo, cantidad, ambiguas, coincidencias}. Una columna por letra siempre vale; por nombre o
     * por sinónimo tiene que haber UNA sola candidata en la fila (con más, queda en `ambiguas`).
     *
     * @param  array  $celdas
     * @param  array  $pedidas  Lo que pidió la persona (texto).
     * @param  array  $como  letra | nombre | sinonimo, por cada una.
     * @param  array  $letras  Los índices de las que se pidieron por letra.
     * @return array
     */
    protected static function resolver_en_fila(array $celdas, array $pedidas, array $como, array $letras): array
    {
        $r = ['codigo' => null, 'cantidad' => null, 'ambiguas' => [], 'coincidencias' => 0];

        foreach (['codigo', 'cantidad'] as $cual) {

            if ($como[$cual] === 'letra') {

                $r[$cual] = $letras[$cual];
                continue;
            }

            $buscados = $como[$cual] === 'nombre'
                ? [self::normalizar($pedidas[$cual])]
                : ($cual === 'codigo' ? self::sinonimos_de_codigo() : self::sinonimos_de_cantidad());

            $candidatas = [];

            foreach ($celdas as $columna => $celda) {

                if (in_array(self::normalizar(self::texto_de_celda($celda)), $buscados, true)) {
                    $candidatas[] = $columna;
                }
            }

            $r['coincidencias'] += count($candidatas);

            if (count($candidatas) === 1) {

                $r[$cual] = $candidatas[0];

            } elseif (count($candidatas) > 1) {

                $r['ambiguas'][] = $cual;
            }
        }

        return $r;
    }

    /**
     * El resultado de reconocer las columnas, con cómo se llama cada una y su letra (la tarjeta lo muestra).
     *
     * @param  int  $codigo
     * @param  int  $cantidad
     * @param  array  $encabezado  Las celdas de la fila de encabezados (vacío si no hay).
     * @param  int  $fila  Número de la fila de encabezados (0 = no hay).
     * @return array
     */
    protected static function resultado_de_columnas($codigo, $cantidad, array $encabezado, $fila): array
    {
        return [
            'codigo'              => $codigo,
            'cantidad'            => $cantidad,
            // 0 = sin encabezado: todas las filas son datos.
            'fila_del_encabezado' => (int) $fila,
            'nombre_codigo'       => self::nombre_de_columna($encabezado, $codigo),
            'nombre_cantidad'     => self::nombre_de_columna($encabezado, $cantidad),
            'letra_codigo'        => self::letra_de_indice($codigo),
            'letra_cantidad'      => self::letra_de_indice($cantidad),
        ];
    }

    /**
     * Un número como lo escribe una persona: sin ceros de más y con coma decimal («-10», «5», «2,5»).
     *
     * @param  mixed  $numero
     * @return string
     */
    public static function texto_de_numero($numero): string
    {
        $texto = rtrim(rtrim(number_format((float) $numero, 2, ',', ''), '0'), ',');

        return $texto === '' || $texto === '-0' ? '0' : $texto;
    }

    /**
     * La letra de una columna desde su índice (0 = A, 26 = AA).
     *
     * @param  int  $indice
     * @return string
     */
    public static function letra_de_indice($indice): string
    {
        $letra = '';
        $n = (int) $indice + 1;

        while ($n > 0) {
            $resto = ($n - 1) % 26;
            $letra = chr(65 + $resto) . $letra;
            $n = intdiv($n - 1, 26);
        }

        return $letra;
    }

    /**
     * La respuesta que pregunta cuáles son las columnas: los encabezados y tres filas de muestra.
     *
     * @param  array  $primeras
     * @param  int|null  $fila_encabezado  Posición en `$primeras` de la fila de encabezados, si se encontró.
     * @param  array  $faltan
     * @return array
     */
    protected static function preguntar_columnas(array $primeras, $fila_encabezado, array $faltan)
    {
        $posicion = is_null($fila_encabezado) ? 0 : $fila_encabezado;

        $encabezados = self::celdas_como_texto($primeras[$posicion][1]);

        $muestra = [];

        foreach (array_slice($primeras, $posicion + 1, self::FILAS_DE_MUESTRA) as $fila) {
            $muestra[] = self::celdas_como_texto($fila[1]);
        }

        $letras = [];

        foreach (array_keys($encabezados) as $indice) {
            $letras[] = self::letra_de_indice($indice);
        }

        return RespuestaDeCargaIa::faltan($faltan, ['encabezados' => $encabezados, 'letras' => $letras, 'muestra' => $muestra]);
    }

    /**
     * La fila como textos, sin las celdas vacías del final.
     *
     * @param  array  $celdas
     * @return array<int, string>
     */
    protected static function celdas_como_texto(array $celdas): array
    {
        $textos = [];

        foreach ($celdas as $celda) {
            $textos[] = self::texto_de_celda($celda);
        }

        while (count($textos) && end($textos) === '') {
            array_pop($textos);
        }

        return $textos;
    }

    /**
     * En qué columna y fila (posición en `$primeras`) está un encabezado con ese texto.
     *
     * @param  array  $primeras
     * @param  string  $pedido
     * @return array|null  [columna, posición de la fila] o null.
     */
    protected static function buscar_encabezado(array $primeras, $pedido)
    {
        $buscado = self::normalizar($pedido);

        if ($buscado === '') {
            return null;
        }

        foreach ($primeras as $posicion => $fila) {

            foreach ($fila[1] as $columna => $celda) {

                if (self::normalizar(self::texto_de_celda($celda)) === $buscado) {

                    return [$columna, $posicion];
                }
            }
        }

        return null;
    }

    /**
     * El índice (desde 0) de una columna escrita como letra («A», «B», «AA»), o null si no es una letra.
     *
     * @param  string  $texto
     * @return int|null
     */
    protected static function indice_de_letra($texto)
    {
        if (!preg_match('/^[A-Za-z]{1,2}$/', $texto)) {

            return null;
        }

        $indice = 0;

        foreach (str_split(strtoupper($texto)) as $letra) {
            $indice = $indice * 26 + (ord($letra) - 64);
        }

        $indice--;

        return $indice < self::MAX_COLUMNAS ? $indice : null;
    }

    /**
     * Cómo se nombra una columna: su encabezado o, si no hay, «columna B».
     *
     * @param  array  $encabezado
     * @param  int  $indice
     * @return string
     */
    protected static function nombre_de_columna(array $encabezado, $indice): string
    {
        $texto = isset($encabezado[$indice]) ? self::texto_de_celda($encabezado[$indice]) : '';

        if ($texto !== '') {
            return $texto;
        }

        $letra = self::letra_de_indice($indice);

        return 'columna ' . $letra;
    }

    /**
     * Los encabezados que se toman por «código» (ya normalizados).
     *
     * @return array<int, string>
     */
    protected static function sinonimos_de_codigo(): array
    {
        return [
            'codigo', 'cod', 'codigo de barras', 'codigo barras', 'cod barras', 'cod de barras', 'codigo de barra', 'codigo barra', 'ean', 'ean13', 'sku',
            'codigo proveedor', 'codigo de proveedor', 'cod proveedor', 'cod de proveedor', 'cod prov', 'codigo prov',
            'codigo articulo', 'codigo de articulo', 'cod articulo', 'cod de articulo', 'codigo producto', 'codigo de producto', 'cod producto',
            'codigo interno', 'cod interno',
        ];
    }

    /**
     * Los encabezados que se toman por «cantidad» (ya normalizados).
     *
     * @return array<int, string>
     */
    protected static function sinonimos_de_cantidad(): array
    {
        return [
            'cantidad', 'cant', 'stock', 'unidades', 'uni', 'conteo', 'contado', 'existencia', 'existencias', 'stock fisico', 'fisico',
            'cantidad contada', 'stock contado', 'stock actual', 'qty',
        ];
    }

    /**
     * Junta todas las filas con datos de la hoja con las columnas ya reconocidas.
     *
     * @param  string  $ruta
     * @param  string  $tipo
     * @param  string  $hoja
     * @param  array  $columnas  Lo que devolvió reconocer_columnas().
     * @return array
     */
    protected static function leer_filas($ruta, $tipo, $hoja, array $columnas): array
    {
        $ruta = self::ruta_en_disco($ruta);

        $indices = [$columnas['codigo'], $columnas['cantidad']];

        if ($tipo === 'xls') {

            $generador = self::filas_de_xls($ruta, $hoja, $indices, null);

        } elseif ($tipo === 'csv') {

            $generador = self::filas_de_csv($ruta);

        } else {

            $generador = self::filas_de_xlsx($ruta, $hoja);
        }

        $filas = [];
        $recorridas = 0;

        foreach ($generador as $fila) {

            if ((int) $fila[0] <= (int) $columnas['fila_del_encabezado']) {
                continue;
            }

            if (++$recorridas > self::FILAS_RECORRIDAS_MAXIMAS) {

                return RespuestaDeCargaIa::error(
                    'La planilla tiene más de ' . number_format(self::FILAS_RECORRIDAS_MAXIMAS, 0, ',', '.') . ' filas (muchas vacías). Guardala sólo con las filas del conteo.'
                );
            }

            $codigo = self::texto_de_celda(isset($fila[1][$columnas['codigo']]) ? $fila[1][$columnas['codigo']] : null);
            $cantidad = isset($fila[1][$columnas['cantidad']]) ? $fila[1][$columnas['cantidad']] : null;

            if ($codigo === '' && self::celda_vacia($cantidad)) {
                continue;
            }

            if (count($filas) >= self::TOPE_FILAS) {

                return RespuestaDeCargaIa::error(
                    'La planilla tiene más de ' . number_format(self::TOPE_FILAS, 0, ',', '.') . ' filas con datos y ése es el tope de una carga: no leí nada. '
                    . 'Partila en planillas de hasta ' . number_format(self::TOPE_FILAS, 0, ',', '.') . ' filas y mandalas una por una.'
                );
            }

            $filas[] = [(int) $fila[0], $codigo, $cantidad];
        }

        return [
            'ok'               => true,
            'hoja'             => $hoja,
            'columna_codigo'   => $columnas['nombre_codigo'],
            'columna_cantidad' => $columnas['nombre_cantidad'],
            'letra_codigo'     => $columnas['letra_codigo'],
            'letra_cantidad'   => $columnas['letra_cantidad'],
            'filas'            => $filas,
        ];
    }

    // =====================================================================
    // 3. Los tres lectores (en streaming)
    // =====================================================================

    /**
     * Las filas de una hoja de un .xlsx, una por una: [numero_de_fila, [celdas]]. Incluye las filas vacías (para que el número sea el de
     * Excel) y se corta en FILAS_RECORRIDAS_MAXIMAS.
     *
     * @param  string  $ruta
     * @param  string  $nombre_de_la_hoja
     * @return \Generator
     */
    protected static function filas_de_xlsx($ruta, $nombre_de_la_hoja): \Generator
    {
        $lector = OpenSpoutCompatible::createXLSXReader(true);
        $lector->open($ruta);

        try {

            foreach ($lector->getSheetIterator() as $hoja) {

                if ((string) $hoja->getName() !== (string) $nombre_de_la_hoja) {
                    continue;
                }

                $numero = 0;

                foreach ($hoja->getRowIterator() as $fila) {

                    $numero++;

                    $fila = OpenSpoutCompatible::normalizar_fila($fila);

                    $celdas = [];

                    foreach (array_slice($fila->getCells(), 0, self::MAX_COLUMNAS) as $celda) {
                        $celdas[] = $celda->getValue();
                    }

                    yield [$numero, $celdas];

                    if ($numero >= self::FILAS_RECORRIDAS_MAXIMAS + self::FILAS_DE_ENCABEZADO + 1) {

                        OpenSpoutCompatible::cerrar_hoja($hoja);
                        break;
                    }
                }

                break;
            }

        } finally {

            $lector->close();
        }
    }

    /**
     * Las filas de un CSV, una por una: [numero_de_fila, [celdas]]. Detecta el separador («;», «,» o tabulador, el que más aparezca en las
     * primeras líneas) y pasa a UTF-8 lo que viene en Latin-1 (el Excel en español guarda así el CSV).
     *
     * @param  string  $ruta
     * @return \Generator
     */
    protected static function filas_de_csv($ruta): \Generator
    {
        $flujo = @fopen($ruta, 'rb');

        if ($flujo === false) {

            throw new \RuntimeException('no se pudo abrir el archivo');
        }

        try {

            $bom = fread($flujo, 3) === "\xEF\xBB\xBF";

            fseek($flujo, $bom ? 3 : 0);

            // El separador, con el mismo criterio que ArchivosAdjuntosIaHelper::texto_de_csv: el que más aparece en la PRIMERA línea (el encabezado).
            // Las comas de una descripción de las filas de abajo no cuentan.
            $primera = (string) fgets($flujo, 65536);

            $separador = ',';
            $mas = -1;

            foreach ([';', ',', "\t"] as $candidato) {

                $veces = substr_count($primera, $candidato);

                if ($veces > $mas) {
                    $mas = $veces;
                    $separador = $candidato;
                }
            }

            fseek($flujo, $bom ? 3 : 0);

            $numero = 0;

            while (($fila = fgetcsv($flujo, 0, $separador)) !== false) {

                $numero++;

                if ($fila === [null]) {

                    yield [$numero, []];

                    continue;
                }

                $celdas = [];

                foreach (array_slice($fila, 0, self::MAX_COLUMNAS) as $celda) {

                    $celda = (string) $celda;

                    if (!mb_check_encoding($celda, 'UTF-8')) {
                        $celda = mb_convert_encoding($celda, 'UTF-8', 'ISO-8859-1');
                    }

                    $celdas[] = $celda;
                }

                yield [$numero, $celdas];

                if ($numero >= self::FILAS_RECORRIDAS_MAXIMAS + self::FILAS_DE_ENCABEZADO + 1) {
                    break;
                }
            }

        } finally {

            fclose($flujo);
        }
    }

    /**
     * Las filas de una hoja de un .xls: [numero_de_fila, [celdas]]. Con `$solo_columnas` sólo se CARGAN esas columnas (el .xls llega a 65.536
     * filas: cargarlas todas con 60 columnas se come la memoria); las demás posiciones quedan vacías. Con `$hasta_fila` sólo las primeras.
     *
     * @param  string  $ruta
     * @param  string  $nombre_de_la_hoja
     * @param  array|null  $solo_columnas  Índices desde 0, o null para las primeras MAX_COLUMNAS.
     * @param  int|null  $hasta_fila
     * @return \Generator
     */
    protected static function filas_de_xls($ruta, $nombre_de_la_hoja, $solo_columnas, $hasta_fila): \Generator
    {
        $lector = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xls');

        // Con los formatos: sin ellos una fecha sale como el número de serie.
        $lector->setReadDataOnly(false);
        $lector->setLoadSheetsOnly([(string) $nombre_de_la_hoja]);

        $lector->setReadFilter(new class($solo_columnas, $hasta_fila) implements \PhpOffice\PhpSpreadsheet\Reader\IReadFilter {
            /** @var array|null */
            private $columnas;

            /** @var int|null */
            private $filas;

            public function __construct($columnas, $filas)
            {
                $this->columnas = $columnas;
                $this->filas = is_null($filas) ? null : (int) $filas;
            }

            public function readCell($columnAddress, $row, $worksheetName = '')
            {
                if (!is_null($this->filas) && (int) $row > $this->filas) {
                    return false;
                }

                $indice = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($columnAddress) - 1;

                if (is_null($this->columnas)) {
                    return $indice < PlanillaDeStockIaHelper::MAX_COLUMNAS;
                }

                return in_array($indice, $this->columnas, true);
            }
        });

        $planilla = $lector->load($ruta);

        try {

            $hoja = $planilla->getSheet(0);

            $ultima_fila = (int) $hoja->getHighestDataRow();

            if (!is_null($hasta_fila)) {
                $ultima_fila = min($ultima_fila, (int) $hasta_fila);
            }

            $indices = is_null($solo_columnas) ? range(0, self::MAX_COLUMNAS - 1) : $solo_columnas;

            for ($numero = 1; $numero <= $ultima_fila; $numero++) {

                $celdas = [];

                foreach ($indices as $indice) {

                    // cellExists antes de getCell: getCell CREA la celda que no existe y gasta memoria.
                    if (!$hoja->cellExistsByColumnAndRow($indice + 1, $numero)) {
                        continue;
                    }

                    $celda = $hoja->getCellByColumnAndRow($indice + 1, $numero);

                    $celdas[$indice] = self::valor_de_celda_xls($celda);
                }

                if (is_null($solo_columnas) && count($celdas)) {

                    // Sin huecos para el que lee por posición: las vacías de en medio quedan como null.
                    $completas = [];

                    for ($i = 0; $i <= max(array_keys($celdas)); $i++) {
                        $completas[$i] = array_key_exists($i, $celdas) ? $celdas[$i] : null;
                    }

                    $celdas = $completas;
                }

                yield [$numero, $celdas];
            }

        } finally {

            $planilla->disconnectWorksheets();
        }
    }

    /**
     * El valor de una celda de un .xls: el número como número, lo demás como texto. Una fórmula, con el valor que dejó guardado Excel.
     *
     * @param  \PhpOffice\PhpSpreadsheet\Cell\Cell  $celda
     * @return mixed
     */
    protected static function valor_de_celda_xls($celda)
    {
        try {

            $valor = $celda->isFormula() ? $celda->getOldCalculatedValue() : $celda->getValue();

            if (is_null($valor) && $celda->isFormula()) {
                $valor = $celda->getCalculatedValue();
            }

            // Una fecha viene como el número de serie de Excel (46.086): se devuelve como fecha, igual que en un .xlsx.
            if ((is_int($valor) || is_float($valor)) && \PhpOffice\PhpSpreadsheet\Shared\Date::isDateTime($celda)) {

                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($valor);
            }

            if (is_int($valor) || is_float($valor)) {

                return $valor;
            }

            return is_scalar($valor) ? (string) $valor : null;

        } catch (\Throwable $e) {

            return null;
        }
    }

    // =====================================================================
    // 4. Códigos y cantidades como texto
    // =====================================================================

    /**
     * El texto de una celda. Un número se escribe ENTERO (nunca «7.79E+12»), una fecha como dd/mm/aaaa, y el resto recortado.
     *
     * @param  mixed  $valor
     * @return string
     */
    public static function texto_de_celda($valor): string
    {
        if (is_null($valor)) {

            return '';
        }

        if ($valor instanceof \DateTimeInterface) {

            return $valor->format('d/m/Y');
        }

        if (is_bool($valor)) {

            return $valor ? 'sí' : 'no';
        }

        if (is_int($valor)) {

            return (string) $valor;
        }

        if (is_float($valor)) {

            if (!is_finite($valor)) {
                return '';
            }

            // Un entero escrito como flotante («7791234567890.0»): sin notación científica ni decimales.
            if (floor($valor) === $valor) {
                return number_format($valor, 0, '', '');
            }

            return rtrim(rtrim(sprintf('%.10F', $valor), '0'), '.');
        }

        if (!is_scalar($valor)) {

            return '';
        }

        // Sin espacios de los costados, tampoco los duros ni los de ancho cero que deja un copiar y pegar.
        return trim((string) preg_replace('/^[\s\x{00A0}\x{200B}\x{FEFF}]+|[\s\x{00A0}\x{200B}\x{FEFF}]+$/u', '', (string) $valor));
    }

    /**
     * ¿La celda está vacía (nada, o sólo espacios)?
     *
     * @param  mixed  $valor
     * @return bool
     */
    public static function celda_vacia($valor): bool
    {
        return is_null($valor) || (is_string($valor) && self::texto_de_celda($valor) === '');
    }

    /**
     * ¿La fila tiene algo en alguna celda?
     *
     * @param  array  $celdas
     * @return bool
     */
    protected static function fila_con_algo(array $celdas): bool
    {
        foreach ($celdas as $celda) {

            if (self::texto_de_celda($celda) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * La cantidad de una celda: [float, null] o [null, motivo].
     *
     * Acepta un número de Excel, o un texto como lo escribe una persona: «12», «2,5» y «3.5» (decimales), «1.500,5» (mil quinientos y medio).
     * Lo que se puede leer de dos formas —«1.500» (¿mil quinientos o uno y medio?)— no se adivina: queda afuera. Tampoco se redondea en
     * silencio lo que trae más de 2 decimales.
     *
     * @param  mixed  $valor
     * @return array  [float|null, string|null]
     */
    public static function cantidad($valor): array
    {
        if (self::celda_vacia($valor)) {

            return [null, self::MOTIVO_SIN_CANTIDAD];
        }

        if (is_int($valor) || is_float($valor)) {

            return self::validar_cantidad((float) $valor);
        }

        if (!is_string($valor)) {

            return [null, self::MOTIVO_NO_ES_NUMERO];
        }

        $texto = mb_strtolower(self::texto_de_celda($valor));

        // «15 unidades», «3 u.»: la unidad se saca.
        $texto = trim((string) preg_replace('/\s*(unidades|unidad|uds\.?|u\.?|un\.?)$/u', '', $texto));

        if ($texto === '') {

            return [null, self::MOTIVO_NO_ES_NUMERO];
        }

        $signo = 1;

        if (substr($texto, 0, 1) === '-') {

            $signo = -1;
            $texto = substr($texto, 1);
        }

        // Un punto seguido de grupos de EXACTAMENTE tres cifras y nada más: ¿miles o decimales? No se adivina. Con coma, «1,500» o «2,250» (tres cifras
        // que terminan en 0) se leerían callados como 1,5 o 2,25 cuando en un csv separado por coma pueden ser mil quinientos: tampoco.
        if (preg_match('/^\d{1,3}(\.\d{3})+$/', $texto) || preg_match('/^[1-9]\d{0,2},\d{2}0$/', $texto)) {

            return [null, self::MOTIVO_AMBIGUA];
        }

        // Miles con punto y decimales con coma: «1.500,5».
        if (preg_match('/^\d{1,3}(\.\d{3})+,\d+$/', $texto)) {

            $texto = str_replace(',', '.', str_replace('.', '', $texto));

        } elseif (preg_match('/^\d+([.,]\d+)?$/', $texto)) {

            $texto = str_replace(',', '.', $texto);

        } else {

            return [null, self::MOTIVO_NO_ES_NUMERO];
        }

        return self::validar_cantidad($signo * (float) $texto);
    }

    /**
     * Revisa un número ya leído: que no sea infinito, que no sea negativo, que no sea gigante y que no traiga más de 2 decimales.
     *
     * @param  float  $numero
     * @return array  [float|null, string|null]
     */
    protected static function validar_cantidad($numero): array
    {
        if (!is_finite($numero)) {

            return [null, self::MOTIVO_NO_ES_NUMERO];
        }

        if ($numero < 0) {

            return [null, self::MOTIVO_NEGATIVA];
        }

        if ($numero > self::CANTIDAD_MAXIMA) {

            return [null, self::MOTIVO_GRANDE];
        }

        // La columna guarda 2 decimales: con más, redondear sería cambiar el dato sin avisar (el margen cubre el error de punto flotante).
        if (abs($numero - round($numero, 2)) > 0.000001) {

            return [null, self::MOTIVO_DECIMALES];
        }

        // Un «-0» o «0,00» queda en 0 a secas.
        $redondeado = round($numero, 2);

        return [$redondeado == 0 ? 0.0 : $redondeado, null];
    }

    // =====================================================================
    // 5. Ubicar los códigos entre los artículos del negocio
    // =====================================================================

    /**
     * La clave con la que se comparan los códigos en PHP: minúsculas y sin espacios de los costados (la base compara sin distinguir
     * mayúsculas ni espacios finales).
     *
     * @param  string  $codigo
     * @return string
     */
    public static function clave_de_codigo($codigo): string
    {
        return mb_strtolower(trim((string) $codigo));
    }

    /**
     * El código sin espacios ni guiones («316 270» y «316-270» son el mismo).
     *
     * @param  string  $codigo
     * @return string
     */
    public static function codigo_sin_separadores($codigo): string
    {
        return self::clave_de_codigo((string) preg_replace('/[\s\-]+/u', '', (string) $codigo));
    }

    /**
     * Busca cada código entre los artículos del dueño y devuelve [clave del código => [ids de artículo]].
     *
     * Primero por coincidencia exacta con `bar_code`, `provider_code`, `sku` y el `provider_code` de `article_provider` (por lotes de
     * LOTE_EXACTO, con los índices por comercio); lo que no se encontró se busca de nuevo sin espacios ni guiones (por lotes de
     * LOTE_NORMALIZADO). Con `$tipo_codigo` sólo esa columna; con `$proveedor_id` sólo los artículos de ese proveedor. Siempre con el dueño
     * y sin los borrados. Un código sin resultados no figura en el mapa.
     *
     * @param  array  $codigos  Los códigos tal como vinieron.
     * @param  int  $owner_id
     * @param  string|null  $tipo_codigo
     * @param  int|null  $proveedor_id
     * @param  array  $aproximados  (por referencia) clave del código => el código de la base con el que coincidió sin espacios ni guiones.
     * @return array<string, array<int, int>>
     */
    public static function ubicar(array $codigos, $owner_id, $tipo_codigo = null, $proveedor_id = null, &$aproximados = []): array
    {
        $por_clave = [];

        foreach ($codigos as $codigo) {

            $clave = self::clave_de_codigo($codigo);

            if ($clave !== '') {
                $por_clave[$clave] = trim((string) $codigo);
            }
        }

        $ubicados = [];
        $aproximados = [];

        // 1. Exactos.
        foreach (array_chunk(array_values($por_clave), self::LOTE_EXACTO) as $lote) {

            foreach (self::consultas($owner_id, $tipo_codigo, $proveedor_id, $lote, false) as $fila) {

                $clave = self::clave_de_codigo($fila->codigo);

                if (isset($por_clave[$clave])) {
                    $ubicados[$clave][(int) $fila->id] = (int) $fila->id;
                }
            }
        }

        // 2. Lo que falta, sin espacios ni guiones: «316 270» encuentra «316-270».
        $pendientes = [];

        foreach ($por_clave as $clave => $codigo) {

            if (isset($ubicados[$clave])) {
                continue;
            }

            $sin = self::codigo_sin_separadores($codigo);

            if ($sin !== '') {
                $pendientes[$sin][] = $clave;
            }
        }

        foreach (array_chunk(array_keys($pendientes), self::LOTE_NORMALIZADO) as $lote) {

            foreach (self::consultas($owner_id, $tipo_codigo, $proveedor_id, $lote, true) as $fila) {

                $sin = self::codigo_sin_separadores($fila->codigo);

                if (!isset($pendientes[$sin])) {
                    continue;
                }

                foreach ($pendientes[$sin] as $clave) {

                    $ubicados[$clave][(int) $fila->id] = (int) $fila->id;

                    if (!isset($aproximados[$clave])) {
                        $aproximados[$clave] = (string) $fila->codigo;
                    }
                }
            }
        }

        foreach ($ubicados as $clave => $ids) {
            $ubicados[$clave] = array_values($ids);
        }

        return $ubicados;
    }

    /**
     * Las filas {id, codigo} de los artículos del dueño cuyo código está en el lote, por cada columna de código que corresponda.
     *
     * @param  int  $owner_id
     * @param  string|null  $tipo_codigo
     * @param  int|null  $proveedor_id
     * @param  array  $lote  Los códigos (o los códigos sin separadores).
     * @param  bool  $sin_separadores  true para comparar contra el valor de la base sin espacios ni guiones.
     * @return array<int, object>
     */
    protected static function consultas($owner_id, $tipo_codigo, $proveedor_id, array $lote, $sin_separadores): array
    {
        $columnas = [];

        if (is_null($tipo_codigo) || $tipo_codigo === self::TIPO_BARRAS) {
            $columnas[] = 'bar_code';
        }

        if (is_null($tipo_codigo) || $tipo_codigo === self::TIPO_PROVEEDOR) {
            $columnas[] = 'provider_code';
        }

        if (is_null($tipo_codigo) || $tipo_codigo === self::TIPO_SKU) {
            $columnas[] = 'sku';
        }

        $filas = [];

        foreach ($columnas as $columna) {

            $consulta = DB::table('articles')
                ->where('articles.user_id', (int) $owner_id)
                ->whereNull('articles.deleted_at');

            self::acotar_por_proveedor($consulta, $proveedor_id);

            self::comparar($consulta, 'articles.' . $columna, $lote, $sin_separadores);

            foreach ($consulta->get(['articles.id as id', 'articles.' . $columna . ' as codigo']) as $fila) {
                $filas[] = $fila;
            }
        }

        // El código del proveedor de cada artículo (un artículo puede tener uno por proveedor).
        if (is_null($tipo_codigo) || $tipo_codigo === self::TIPO_PROVEEDOR) {

            $consulta = DB::table('article_provider')
                ->join('articles', 'articles.id', '=', 'article_provider.article_id')
                ->where('articles.user_id', (int) $owner_id)
                ->whereNull('articles.deleted_at');

            if (!is_null($proveedor_id)) {
                $consulta->where('article_provider.provider_id', (int) $proveedor_id);
            }

            self::comparar($consulta, 'article_provider.provider_code', $lote, $sin_separadores);

            foreach ($consulta->get(['articles.id as id', 'article_provider.provider_code as codigo']) as $fila) {
                $filas[] = $fila;
            }
        }

        return $filas;
    }

    /**
     * Agrega a la consulta la comparación del código contra el lote: IN exacto, o IN sobre el valor sin espacios ni guiones.
     *
     * @param  \Illuminate\Database\Query\Builder  $consulta
     * @param  string  $columna
     * @param  array  $lote
     * @param  bool  $sin_separadores
     * @return void
     */
    protected static function comparar($consulta, $columna, array $lote, $sin_separadores)
    {
        // Siempre como TEXTO: un código que parece número no puede compararse como número («007» no es «7»).
        $texto = array_map('strval', $lote);

        if (!$sin_separadores) {

            $consulta->whereIn($columna, $texto);

            return;
        }

        $consulta->whereIn(DB::raw("REPLACE(REPLACE(" . $columna . ", ' ', ''), '-', '')"), $texto);
    }

    /**
     * Deja sólo los artículos de ese proveedor (el de su ficha o uno de los de `article_provider`).
     *
     * @param  \Illuminate\Database\Query\Builder  $consulta
     * @param  int|null  $proveedor_id
     * @return void
     */
    protected static function acotar_por_proveedor($consulta, $proveedor_id)
    {
        if (is_null($proveedor_id)) {
            return;
        }

        $consulta->where(function ($q) use ($proveedor_id) {

            $q->where('articles.provider_id', (int) $proveedor_id)
                ->orWhereIn('articles.id', function ($sub) use ($proveedor_id) {
                    $sub->select('article_id')->from('article_provider')->where('provider_id', (int) $proveedor_id);
                });
        });
    }

    // =====================================================================
    // 6. Clasificar: qué se ajusta y qué queda afuera
    // =====================================================================

    /**
     * Pasa las filas leídas a: lo que se ajusta y lo que queda afuera con su motivo.
     *
     * Orden de los filtros de cada fila: sin código → cantidad inválida → no encontrado / ambiguo → artículo con variantes (o repartido por
     * depósitos, cuando el ajuste es sobre el total) → repetido. Los repetidos se resuelven por ARTÍCULO: en «sumar» se suman; en «fijar» con la
     * misma cantidad cuentan uno y con cantidades distintas quedan TODOS afuera. Lo que ya está en ese número (en «fijar») no se ajusta: se
     * cuenta como «sin cambio».
     *
     * @param  array  $filas  [[fila, codigo, cantidad], …] de leer().
     * @param  string  $modo  fijar | sumar
     * @param  int  $owner_id
     * @param  int  $deposito_id  0 = el ajuste es sobre el total del artículo (negocio sin depósitos o con una sola sucursal).
     * @param  string|null  $tipo_codigo
     * @param  int|null  $proveedor_id
     * @return array  {ajustes: [[article_id, cantidad, fila]], suben, bajan, sin_cambio, unidades_antes, unidades_despues, afuera: [{fila, codigo, cantidad, motivo, candidatos}]}
     */
    public static function clasificar(array $filas, $modo, $owner_id, $deposito_id, $tipo_codigo = null, $proveedor_id = null): array
    {
        $afuera = [];

        // 1. Sin código y con la cantidad mal: afuera antes de buscar nada.
        $validas = [];

        foreach ($filas as $fila) {

            list($numero, $codigo, $crudo) = $fila;

            if ($codigo === '') {

                $afuera[] = self::fila_afuera($numero, $codigo, $crudo, self::MOTIVO_SIN_CODIGO);
                continue;
            }

            list($cantidad, $motivo) = self::cantidad($crudo);

            if (is_null($motivo) && $modo === self::MODO_SUMAR && $cantidad <= 0) {
                $motivo = self::MOTIVO_CERO_AL_SUMAR;
            }

            if (!is_null($motivo)) {

                $afuera[] = self::fila_afuera($numero, $codigo, $crudo, $motivo);
                continue;
            }

            $validas[] = [$numero, $codigo, $crudo, $cantidad];
        }

        // 2. Ubicar.
        $codigos = [];

        foreach ($validas as $fila) {
            $codigos[] = $fila[1];
        }

        $aproximados = [];

        $ubicados = self::ubicar($codigos, $owner_id, $tipo_codigo, $proveedor_id, $aproximados);

        // Los artículos que alguna fila tomó por su código EXACTO: un código aproximado que cae en uno de ésos no se suma (hallazgo 5).
        $tomados_exactos = [];

        foreach ($validas as $fila) {

            $clave = self::clave_de_codigo($fila[1]);

            if (isset($ubicados[$clave]) && count($ubicados[$clave]) === 1 && !isset($aproximados[$clave])) {
                $tomados_exactos[$ubicados[$clave][0]] = true;
            }
        }

        $por_articulo = [];
        $ids_candidatos = [];
        $lista_de_aproximados = [];

        foreach ($validas as $fila) {

            list($numero, $codigo, $crudo, $cantidad) = $fila;

            $ids = isset($ubicados[self::clave_de_codigo($codigo)]) ? $ubicados[self::clave_de_codigo($codigo)] : [];

            $es_aproximado = isset($aproximados[self::clave_de_codigo($codigo)]);

            if ($es_aproximado && count($ids) === 1 && isset($tomados_exactos[$ids[0]])) {

                $afuera[] = self::fila_afuera($numero, $codigo, $crudo, self::MOTIVO_APROXIMADO_REPETIDO);
                continue;
            }

            if (!count($ids)) {

                $afuera[] = self::fila_afuera($numero, $codigo, $crudo, self::MOTIVO_NO_ENCONTRADO);
                continue;
            }

            if (count($ids) > 1) {

                sort($ids);

                $candidatos = array_slice($ids, 0, self::MAX_CANDIDATOS);

                $ids_candidatos = array_merge($ids_candidatos, $candidatos);

                $afuera[] = self::fila_afuera($numero, $codigo, $crudo, self::MOTIVO_AMBIGUO, $candidatos);
                continue;
            }

            if ($es_aproximado) {
                $lista_de_aproximados[] = ['fila' => (int) $numero, 'codigo' => (string) $codigo, 'encontrado' => $aproximados[self::clave_de_codigo($codigo)]];
            }

            $por_articulo[$ids[0]][] = [$numero, $codigo, $crudo, $cantidad];
        }

        // 3. Variantes y, en el ajuste sobre el total, el stock repartido por depósitos.
        $ids_ubicados = array_keys($por_articulo);

        $con_variantes = self::con_variantes($ids_ubicados);

        $repartidos = [];

        if ((int) $deposito_id === 0 && is_null(Address::unica_sucursal_de($owner_id))) {
            $repartidos = self::con_deposito($ids_ubicados);
        }

        $ajustes = [];
        $juntadas_de = [];

        foreach ($por_articulo as $article_id => $renglones) {

            $motivo_del_articulo = null;

            if (isset($con_variantes[$article_id])) {
                $motivo_del_articulo = self::MOTIVO_VARIANTES;
            } elseif (isset($repartidos[$article_id])) {
                $motivo_del_articulo = self::MOTIVO_REPARTIDO;
            }

            if (!is_null($motivo_del_articulo)) {

                foreach ($renglones as $renglon) {
                    $afuera[] = self::fila_afuera($renglon[0], $renglon[1], $renglon[2], $motivo_del_articulo);
                }

                continue;
            }

            // 4. Repetidos: el mismo artículo en más de una fila (el mismo código, o dos códigos del mismo artículo).
            $juntadas_de[$article_id] = count($renglones) - 1;

            if (count($renglones) === 1) {

                $ajustes[$article_id] = [$renglones[0][3], $renglones[0][0]];
                continue;
            }

            if ($modo === self::MODO_SUMAR) {

                $suma = 0.0;

                foreach ($renglones as $renglon) {
                    $suma += $renglon[3];
                }

                $suma = round($suma, 2);

                if ($suma > self::CANTIDAD_MAXIMA) {

                    unset($juntadas_de[$article_id]);

                    foreach ($renglones as $renglon) {
                        $afuera[] = self::fila_afuera($renglon[0], $renglon[1], $renglon[2], self::MOTIVO_GRANDE);
                    }

                    continue;
                }

                $ajustes[$article_id] = [$suma, $renglones[0][0]];
                continue;
            }

            $distintas = false;

            foreach ($renglones as $renglon) {

                if (abs($renglon[3] - $renglones[0][3]) > 0.0001) {
                    $distintas = true;
                }
            }

            if (!$distintas) {

                $ajustes[$article_id] = [$renglones[0][3], $renglones[0][0]];
                continue;
            }

            unset($juntadas_de[$article_id]);

            foreach ($renglones as $renglon) {
                $afuera[] = self::fila_afuera($renglon[0], $renglon[1], $renglon[2], self::MOTIVO_REPETIDO);
            }
        }

        // 5. Lo que hay hoy: cuántos suben, bajan o ya están en ese número.
        $actuales = self::stock_actual(array_keys($ajustes), $deposito_id);

        $resultado = [
            'ajustes'          => [],
            'suben'            => 0,
            'bajan'            => 0,
            'sin_cambio'       => 0,
            'unidades_antes'   => 0.0,
            'unidades_despues' => 0.0,
            'articulos'        => 0,
            'juntadas'         => 0,
            'aproximados'      => $lista_de_aproximados,
            'afuera'           => [],
        ];

        foreach ($ajustes as $article_id => $ajuste) {

            list($cantidad, $numero_de_fila) = $ajuste;

            $antes = $actuales[$article_id]['actual'];
            $despues = $modo === self::MODO_SUMAR ? round($antes + $cantidad, 2) : $cantidad;

            // Sumar a un stock negativo que sigue negativo no se puede ejecutar (el sistema no deja negativos): queda afuera con el motivo real.
            if ($modo === self::MODO_SUMAR && $despues < 0) {

                $motivo = 'tiene ' . self::texto_de_numero($antes) . ' y sumando ' . self::texto_de_numero($cantidad) . ' sigue en negativo: corregilo aparte';

                foreach ($por_articulo[$article_id] as $renglon) {
                    $afuera[] = self::fila_afuera($renglon[0], $renglon[1], $renglon[2], $motivo, [], self::MOTIVO_NEGATIVO_AL_SUMAR);
                }

                continue;
            }

            $resultado['articulos']++;
            $resultado['juntadas'] += isset($juntadas_de[$article_id]) ? $juntadas_de[$article_id] : 0;

            $resultado['unidades_antes'] += $antes;
            $resultado['unidades_despues'] += $despues;

            // Ya está en ese número (y el artículo llevaba stock cargado): no hay nada que ajustar.
            if ($modo === self::MODO_FIJAR && !$actuales[$article_id]['sin_cargar'] && abs($despues - $antes) < 0.01) {

                $resultado['sin_cambio']++;
                continue;
            }

            if ($despues > $antes + 0.001) {
                $resultado['suben']++;
            } elseif ($despues < $antes - 0.001) {
                $resultado['bajan']++;
            }

            $resultado['ajustes'][] = [(int) $article_id, $cantidad, (int) $numero_de_fila];
        }

        $resultado['unidades_antes'] = round($resultado['unidades_antes'], 2);
        $resultado['unidades_despues'] = round($resultado['unidades_despues'], 2);

        // En el orden de la planilla.
        usort($resultado['ajustes'], function ($a, $b) {
            return $a[2] <=> $b[2];
        });

        usort($afuera, function ($a, $b) {
            return $a['fila'] <=> $b['fila'];
        });

        // Los nombres de los candidatos de los ambiguos.
        $nombres = self::nombres_de($ids_candidatos);

        foreach ($afuera as $i => $fila) {

            foreach ($fila['candidatos'] as $j => $candidato) {

                $afuera[$i]['candidatos'][$j]['nombre'] = isset($nombres[$candidato['articulo_id']]) ? $nombres[$candidato['articulo_id']] : '';
            }
        }

        $resultado['afuera'] = $afuera;

        return $resultado;
    }

    /**
     * Una fila que queda afuera.
     *
     * @param  int  $numero
     * @param  string  $codigo
     * @param  mixed  $crudo  El valor de la celda de la cantidad.
     * @param  string  $motivo
     * @param  array  $candidatos  Ids de los artículos entre los que no se pudo elegir.
     * @return array
     */
    protected static function fila_afuera($numero, $codigo, $crudo, $motivo, array $candidatos = [], $grupo = null): array
    {
        $lista = [];

        foreach ($candidatos as $id) {
            $lista[] = ['articulo_id' => (int) $id, 'nombre' => ''];
        }

        return [
            'fila'       => (int) $numero,
            'codigo'     => (string) $codigo,
            'cantidad'   => self::texto_de_celda($crudo),
            'motivo'     => $motivo,
            // Con qué se cuenta junto en el resumen (por defecto, el propio motivo).
            'grupo'      => is_null($grupo) ? $motivo : $grupo,
            'candidatos' => $lista,
        ];
    }

    /**
     * Los artículos de la lista que tienen variantes: [article_id => true].
     *
     * @param  array  $ids
     * @return array<int, bool>
     */
    public static function con_variantes(array $ids): array
    {
        $con = [];

        foreach (array_chunk($ids, self::LOTE_NORMALIZADO) as $lote) {

            foreach (DB::table('article_variants')->whereIn('article_id', $lote)->distinct()->pluck('article_id') as $id) {
                $con[(int) $id] = true;
            }
        }

        return $con;
    }

    /**
     * Los artículos de la lista que tienen alguna fila de depósito: [article_id => true].
     *
     * @param  array  $ids
     * @return array<int, bool>
     */
    protected static function con_deposito(array $ids): array
    {
        $con = [];

        foreach (array_chunk($ids, self::LOTE_NORMALIZADO) as $lote) {

            foreach (DB::table('address_article')->whereIn('article_id', $lote)->distinct()->pluck('article_id') as $id) {
                $con[(int) $id] = true;
            }
        }

        return $con;
    }

    /**
     * Lo que hay hoy de cada artículo: [article_id => {actual, sin_cargar}]. Sobre un depósito, su fila (0 si no tiene); sobre el total, `articles.stock`
     * (null = sin stock cargado).
     *
     * @param  array  $ids
     * @param  int  $deposito_id  0 = el total del artículo.
     * @return array<int, array<string, mixed>>
     */
    protected static function stock_actual(array $ids, $deposito_id): array
    {
        $actuales = [];

        foreach ($ids as $id) {
            $actuales[(int) $id] = ['actual' => 0.0, 'sin_cargar' => (int) $deposito_id === 0];
        }

        foreach (array_chunk($ids, self::LOTE_NORMALIZADO) as $lote) {

            if ((int) $deposito_id === 0) {

                foreach (DB::table('articles')->whereIn('id', $lote)->get(['id', 'stock']) as $fila) {

                    $actuales[(int) $fila->id] = [
                        'actual'     => is_null($fila->stock) ? 0.0 : (float) $fila->stock,
                        'sin_cargar' => is_null($fila->stock),
                    ];
                }

                continue;
            }

            $sumas = DB::table('address_article')
                ->where('address_id', (int) $deposito_id)
                ->whereIn('article_id', $lote)
                ->groupBy('article_id')
                ->selectRaw('article_id, SUM(amount) as cantidad')
                ->get();

            foreach ($sumas as $fila) {

                $actuales[(int) $fila->article_id] = ['actual' => (float) $fila->cantidad, 'sin_cargar' => false];
            }
        }

        return $actuales;
    }

    /**
     * El nombre de cada artículo: [article_id => nombre].
     *
     * @param  array  $ids
     * @return array<int, string>
     */
    protected static function nombres_de(array $ids): array
    {
        $nombres = [];

        foreach (array_chunk(array_values(array_unique($ids)), self::LOTE_NORMALIZADO) as $lote) {

            foreach (DB::table('articles')->whereIn('id', $lote)->get(['id', 'name']) as $fila) {
                $nombres[(int) $fila->id] = (string) $fila->name;
            }
        }

        return $nombres;
    }

    // =====================================================================
    // 7. Utilidades
    // =====================================================================

    /**
     * El texto en minúsculas, sin tildes y con todo lo que no es letra ni número hecho un solo espacio: «Cód. Barras» → «cod barras».
     *
     * @param  string  $texto
     * @return string
     */
    public static function normalizar($texto): string
    {
        $texto = mb_strtolower(trim((string) $texto));

        $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $texto));
    }

    /**
     * La ruta absoluta de un archivo del disco privado (o la misma ruta si ya es absoluta).
     *
     * @param  string  $ruta
     * @return string
     */
    protected static function ruta_en_disco($ruta): string
    {
        if (strpos($ruta, DIRECTORY_SEPARATOR) === 0 && file_exists($ruta)) {

            return $ruta;
        }

        return Storage::disk(self::DISCO)->path($ruta);
    }
}
