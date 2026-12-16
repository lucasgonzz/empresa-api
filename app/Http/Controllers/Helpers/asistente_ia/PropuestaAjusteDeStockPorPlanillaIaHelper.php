<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\BackgroundProcessHelper;
use App\Jobs\ProcessAjusteDeStockPorPlanillaJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\BackgroundProcess;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Queue\NullQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/**
 * AJUSTE DE STOCK DESDE UNA PLANILLA: el conteo de TODO el inventario en una planilla adjunta (xlsx, xls o csv) con un código y una cantidad por fila,
 * en UNA sola tarjeta y con UNA sola confirmación (misión asistente-diario-20261216, tanda T1, S1).
 *
 * 🔴 EL CASO REAL (Servian, 15/12/2026). Nicolás quería cargar el conteo de todo su inventario desde un Excel. El asistente lee de una planilla 3 hojas ×
 * 200 filas y la tarjeta de lote (PropuestaAjusteDeStockPorLoteIaHelper) admite 60 renglones: el modelo habría tenido que escribir miles de renglones a mano.
 * Acá el modelo NO ve las filas: llama a la herramienta con la hoja, las columnas, el modo y el depósito, y el SERVIDOR lee la planilla adjunta entera
 * (PlanillaDeStockIaHelper), ubica cada código entre los artículos del negocio y arma la tarjeta con totales (cuántos suben, bajan o ya están en ese número,
 * y las unidades antes y después). Lo que no se puede ubicar o validar queda afuera con su motivo, en un Excel que la persona baja.
 *
 * Por qué hereda del lote: para usar SUS resoluciones (depósito, permisos, stock total) y su ejecución renglón por renglón, la misma que la tarjeta de un solo
 * artículo (`ejecutar_stock_en_deposito`), sin copiar esas reglas (la clase «el mismo invariante con dos criterios» de APRENDER_NO_PARCHEAR.md).
 *
 * 🔴 NUNCA se auto-confirma (está en NUNCA_AUTO_CONFIRMABLES): toca el stock de miles de artículos de un saque.
 *
 * Esta herramienta sólo trabaja con una planilla que esté en la conversación: por WhatsApp los archivos Excel no llegan (el admin sólo reenvía texto, audios e
 * imágenes), y la respuesta lo dice con todas las letras para que el modelo no prometa lo que no puede.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types, sin el operador nullsafe.
 */
class PropuestaAjusteDeStockPorPlanillaIaHelper extends PropuestaAjusteDeStockPorLoteIaHelper
{
    /** Título de la tarjeta. */
    const TITULO = 'Ajuste de stock desde una planilla';

    /** El `tipo` del proceso en segundo plano que ve la persona. */
    const TIPO_DEL_PROCESO = 'ajuste_stock_planilla';

    /** Cuántos ejemplos de lo que quedó afuera se muestran en la tarjeta y en la respuesta (el resto va en el Excel). */
    const EJEMPLOS = 5;

    /** Artículos que se ajustan por sub-lote: UNA transacción por sub-lote, con el stock y el cursor adentro. */
    const SUBLOTE = 100;

    /** Segundos que espera la continuación antes de correr (deja respirar a la cola y a los demás clientes del servidor). */
    const DEMORA_ENTRE_TURNOS = 5;

    /**
     * Segundos que trabaja un job antes de volver a encolarse con el cursor nuevo (el techo del job es de 120). Es público a propósito: los tests lo bajan a 0 para
     * medir qué pasa cuando el tiempo se agota en el primer sub-lote.
     *
     * @var int
     */
    public static $segundos_por_turno = 40;

    /** Lo que se le dice al modelo cuando no hay ninguna planilla en la charla. */
    const SIN_PLANILLA = 'No tengo ninguna planilla en esta charla. Mandala desde el chat del sistema o la app ComercioCity IA: por WhatsApp los Excel no me llegan.';

    /**
     * Herramienta proponer_ajuste_de_stock_por_planilla.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input  archivo, hoja, columna_codigo, columna_cantidad, tipo_codigo, modo, deposito, proveedor, reemplaza_a (todos opcionales).
     * @return array  La propuesta (con lo que quedó afuera) o la respuesta de negocio.
     */
    public static function proponer(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input): array
    {
        if (!PermisosIaHelper::puede($contexto->persona, self::PERMISO)
            && !PermisosIaHelper::puede($contexto->persona, self::PERMISO_SOLO_SU_SUCURSAL)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_permiso('el stock de los depósitos'));
        }

        // 1. La planilla: la que pidió la persona o la más nueva de esta charla.
        $adjuntas = PlanillaDeStockIaHelper::adjuntas($contexto->conversation);

        if (!count($adjuntas)) {

            return RespuestaDeCargaIa::error(self::SIN_PLANILLA);
        }

        $planilla = PlanillaDeStockIaHelper::elegir($adjuntas, EntradaDeCargaIa::valor($input, 'archivo'));

        if (is_null($planilla)) {

            $nombres = [];

            foreach ($adjuntas as $adjunta) {
                $nombres[] = $adjunta['nombre'];
            }

            return RespuestaDeCargaIa::error(
                'No encontré en esta charla una planilla que se llame «' . EntradaDeCargaIa::texto($input, 'archivo') . '». Las que tengo: ' . implode(', ', $nombres) . '.',
                ['planillas' => $nombres]
            );
        }

        // 2. El modo: acá NO se asume. Son miles de artículos: «lo que hay» y «lo que se suma» dan stocks muy distintos.
        $modo = mb_strtolower(EntradaDeCargaIa::texto($input, 'modo'));

        if (!in_array($modo, [PlanillaDeStockIaHelper::MODO_FIJAR, PlanillaDeStockIaHelper::MODO_SUMAR], true)) {

            return RespuestaDeCargaIa::faltan(['si la cantidad de la planilla es lo que hay (el stock queda en ese número) o se suma a lo que hay (todavía no se tocó nada)']);
        }

        // 3. Dónde se ajusta: el mismo criterio que el lote (depósito, permiso por sucursal, negocio sin depósitos).
        $lugar = self::lugar_del_ajuste($contexto, EntradaDeCargaIa::texto($input, 'deposito'));

        if (RespuestaDeCargaIa::es_negativa($lugar)) {

            return $lugar;
        }

        list($deposito, $sin_depositos) = $lugar;

        $deposito_id = is_null($deposito) ? 0 : (int) $deposito->id;

        // 4. Cómo se buscan los códigos.
        $tipo_codigo = self::tipo_de_codigo(EntradaDeCargaIa::texto($input, 'tipo_codigo'));

        if (is_array($tipo_codigo)) {

            return $tipo_codigo;
        }

        $proveedor_id = null;
        $proveedor_nombre = null;

        $proveedor_dicho = EntradaDeCargaIa::texto($input, 'proveedor');

        if ($proveedor_dicho !== '') {

            $proveedor = RendimientoDeComprasIaHelper::resolver_proveedor($contexto->owner_id, $proveedor_dicho);

            if (RespuestaDeCargaIa::es_negativa($proveedor)) {

                return $proveedor;
            }

            $proveedor_id = (int) $proveedor['id'];
            $proveedor_nombre = (string) $proveedor['nombre'];
        }

        // 5. Leer la planilla entera: hoja, columnas y filas (con el tope).
        $lectura = PlanillaDeStockIaHelper::leer(
            $planilla['path'],
            $planilla['tipo'],
            EntradaDeCargaIa::valor($input, 'hoja'),
            EntradaDeCargaIa::valor($input, 'columna_codigo'),
            EntradaDeCargaIa::valor($input, 'columna_cantidad')
        );

        if (RespuestaDeCargaIa::es_negativa($lectura)) {

            return $lectura;
        }

        if (!count($lectura['filas'])) {

            return self::rechazo('la planilla no tiene ninguna fila con datos debajo del encabezado.');
        }

        // 6. Ubicar y clasificar.
        $clasificado = PlanillaDeStockIaHelper::clasificar($lectura['filas'], $modo, $contexto->owner_id, $deposito_id, $tipo_codigo, $proveedor_id);

        $quedan_afuera = self::resumen_de_lo_que_queda_afuera($clasificado['afuera']);

        // El Excel con TODO lo que quedó afuera, y su motivo.
        if (count($clasificado['afuera'])) {

            $quedan_afuera['excel'] = self::excel_de_lo_que_queda_afuera($contexto, $mensaje, $clasificado['afuera']);
        }

        if (!count($clasificado['ajustes'])) {

            return self::nada_para_ajustar($planilla, $lectura, $clasificado, $quedan_afuera);
        }

        // 7. La tarjeta.
        $articulos = count($clasificado['ajustes']);

        $renglones = self::renglones_de_la_tarjeta($planilla, $lectura, $modo, $deposito, $clasificado, $quedan_afuera);

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_AJUSTE_STOCK_PLANILLA,
            self::clave($deposito_id),
            /*
             * Lo único que hace falta para ejecutar: el depósito (0 = el total del artículo), el modo y, por cada artículo, [article_id, cantidad, fila de la
             * planilla]. No se guarda nada más del archivo: al confirmar NO se vuelve a leer (puede haber cambiado de servidor), y la tarjeta ya tiene los
             * renglones resueltos que la persona vio. Lo que cambie entre la tarjeta y el sí se resuelve renglón por renglón al ejecutar.
             */
            [
                'deposito_id'   => $deposito_id,
                'modo'          => $modo,
                'filas'         => $clasificado['ajustes'],
                'planilla'      => [
                    'archivo'      => $planilla['nombre'],
                    'hoja'         => $lectura['hoja'],
                    'filas_leidas' => count($lectura['filas']),
                ],
                'afuera_total'  => count($clasificado['afuera']),
                'excel_afuera'  => isset($quedan_afuera['excel']) ? $quedan_afuera['excel'] : null,
            ],
            [
                'titulo'    => self::TITULO,
                'renglones' => $renglones,
                'aviso'     => self::aviso_de_la_planilla($quedan_afuera),
            ],
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        $resumen = 'Ajuste de stock de ' . number_format($articulos, 0, ',', '.') . ($articulos === 1 ? ' artículo' : ' artículos')
            . ' desde «' . $planilla['nombre'] . '»' . (is_null($deposito) ? '' : ' en ' . self::nombre_de_deposito($deposito));

        $extra = [
            'planilla'            => [
                'archivo'          => $planilla['nombre'],
                'hoja'             => $lectura['hoja'],
                'filas_leidas'     => count($lectura['filas']),
                'columna_codigo'   => $lectura['columna_codigo'],
                'columna_cantidad' => $lectura['columna_cantidad'],
                'letra_codigo'     => $lectura['letra_codigo'],
                'letra_cantidad'   => $lectura['letra_cantidad'],
            ],
            // La cuenta cierra: filas leídas = artículos + repetidas que se juntaron + filas que quedaron afuera.
            'cuenta'              => [
                'filas_leidas' => count($lectura['filas']),
                'articulos'    => $clasificado['articulos'],
                'juntadas'     => $clasificado['juntadas'],
                'afuera'       => count($clasificado['afuera']),
            ],
            'aproximados'         => [
                'total'    => count($clasificado['aproximados']),
                'ejemplos' => array_slice($clasificado['aproximados'], 0, self::EJEMPLOS),
            ],
            'modo'                => $modo,
            'deposito'            => is_null($deposito) ? null : self::nombre_de_deposito($deposito),
            'proveedor'           => $proveedor_nombre,
            'articulos_a_ajustar' => $articulos,
            'suben'               => $clasificado['suben'],
            'bajan'               => $clasificado['bajan'],
            'sin_cambio'          => $clasificado['sin_cambio'],
            'unidades_antes'      => $clasificado['unidades_antes'],
            'unidades_despues'    => $clasificado['unidades_despues'],
            'quedaron_afuera'     => $quedan_afuera,
            'nota_de_la_planilla' => 'La tarjeta lleva TODOS los artículos que se pudieron ubicar (articulos_a_ajustar); vos no tenés que mandar ni copiar renglones. '
                . 'Contale a la persona: de qué planilla y hoja, en qué columnas leíste el código y la cantidad, cuántos artículos se ajustan (cuántos suben, bajan o ya estaban bien), '
                . 'cuántas filas quedaron afuera y por qué (quedaron_afuera.por_motivo) con el link del Excel (quedaron_afuera.excel) tal cual, sin cambiarlo. '
                . 'Confirma UNA sola vez y corre en segundo plano: al terminar le aviso en esta misma charla. Todavía no se cambió nada: no digas que ya quedó hecho.',
        ];

        return AccionesIaHelper::respuesta_de_propuesta($creada, $resumen, $extra);
    }

    /**
     * Identidad de la tarjeta para el reemplazo: una planilla corregida para el mismo depósito reemplaza la tarjeta anterior.
     *
     * @param  int  $address_id  0 = sobre el total del artículo.
     * @return string
     */
    public static function clave($address_id): string
    {
        return 'ajuste_stock_planilla:' . (int) $address_id;
    }

    /**
     * El tipo de código que pidió el modelo (acota la búsqueda a esa columna): null si no pidió ninguno, o la respuesta de negocio si no se entiende.
     *
     * @param  string  $texto
     * @return string|array|null
     */
    protected static function tipo_de_codigo($texto)
    {
        if ($texto === '') {

            return null;
        }

        $normalizado = PlanillaDeStockIaHelper::normalizar($texto);

        $equivalencias = [
            'codigo de barras'    => PlanillaDeStockIaHelper::TIPO_BARRAS,
            'barras'              => PlanillaDeStockIaHelper::TIPO_BARRAS,
            'ean'                 => PlanillaDeStockIaHelper::TIPO_BARRAS,
            'codigo de proveedor' => PlanillaDeStockIaHelper::TIPO_PROVEEDOR,
            'proveedor'           => PlanillaDeStockIaHelper::TIPO_PROVEEDOR,
            'sku'                 => PlanillaDeStockIaHelper::TIPO_SKU,
        ];

        foreach ($equivalencias as $frase => $tipo) {

            if ($normalizado === $frase || $normalizado === PlanillaDeStockIaHelper::normalizar($tipo)) {

                return $tipo;
            }
        }

        return RespuestaDeCargaIa::error('El tipo de código tiene que ser codigo_de_barras, codigo_de_proveedor o sku (o no lo mandes para buscar en todos).');
    }

    /**
     * Lo que quedó afuera, resumido para el modelo: el total, cuántas filas por motivo y hasta EJEMPLOS ejemplos (el detalle va en el Excel).
     *
     * @param  array  $afuera  Las filas de PlanillaDeStockIaHelper::clasificar().
     * @return array
     */
    protected static function resumen_de_lo_que_queda_afuera(array $afuera): array
    {
        $por_motivo = [];

        foreach ($afuera as $fila) {

            $por_motivo[$fila['grupo']] = (isset($por_motivo[$fila['grupo']]) ? $por_motivo[$fila['grupo']] : 0) + 1;
        }

        arsort($por_motivo);

        return [
            'total'      => count($afuera),
            'por_motivo' => count($por_motivo) ? $por_motivo : new \stdClass(),
            'ejemplos'   => array_slice($afuera, 0, self::EJEMPLOS),
            'excel'      => null,
        ];
    }

    /**
     * El Excel con todo lo que quedó afuera (fila, código, cantidad, motivo y candidatos), por el mismo camino que los demás Excel del agente. Devuelve
     * el link, o null si no se pudo armar (la respuesta sigue valiendo: el motivo de cada fila viaja igual).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage|null  $mensaje
     * @param  array  $afuera
     * @return string|null
     */
    protected static function excel_de_lo_que_queda_afuera(ContextoDeCargaIa $contexto, $mensaje, array $afuera)
    {
        $filas = [];

        foreach ($afuera as $fila) {

            $candidatos = [];

            foreach ($fila['candidatos'] as $candidato) {
                $candidatos[] = 'id ' . $candidato['articulo_id'] . ' · ' . $candidato['nombre'];
            }

            $filas[] = [
                'fila'       => (int) $fila['fila'],
                'codigo'     => (string) $fila['codigo'],
                'cantidad'   => (string) $fila['cantidad'],
                'motivo'     => (string) $fila['motivo'],
                'candidatos' => implode(' | ', $candidatos),
            ];
        }

        return self::guardar_excel($contexto, $mensaje, [
            'titulo'   => 'Filas que quedaron afuera',
            'columnas' => [
                ['clave' => 'fila', 'etiqueta' => 'Fila', 'formato' => 'numero'],
                ['clave' => 'codigo', 'etiqueta' => 'Código', 'formato' => 'texto'],
                ['clave' => 'cantidad', 'etiqueta' => 'Cantidad', 'formato' => 'texto'],
                ['clave' => 'motivo', 'etiqueta' => 'Motivo', 'formato' => 'texto'],
                ['clave' => 'candidatos', 'etiqueta' => 'Candidatos', 'formato' => 'texto'],
            ],
            'filas'    => $filas,
        ], 'planilla-filas-que-quedaron-afuera');
    }

    /**
     * Guarda una tabla como Excel del agente y devuelve su link (null si no se pudo).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage|null  $mensaje
     * @param  array  $tabla
     * @param  string  $nombre
     * @return string|null
     */
    protected static function guardar_excel(ContextoDeCargaIa $contexto, $mensaje, array $tabla, $nombre)
    {
        try {

            $respuesta = ArchivosDelAgenteIaHelper::guardar_tabla_en_excel($contexto->owner_id, $contexto->conversation, $mensaje, $tabla, $nombre);

            return !empty($respuesta['ok']) && !empty($respuesta['link']) ? (string) $respuesta['link'] : null;

        } catch (\Throwable $e) {

            Log::warning('PropuestaAjusteDeStockPorPlanillaIaHelper: no se pudo armar el Excel', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * La respuesta cuando ninguna fila entra al ajuste: se dice por qué (con el Excel) y no queda ninguna tarjeta. Empieza con «No se cargó nada».
     *
     * @param  array  $planilla
     * @param  array  $lectura
     * @param  array  $clasificado
     * @param  array  $quedan_afuera
     * @return array
     */
    protected static function nada_para_ajustar(array $planilla, array $lectura, array $clasificado, array $quedan_afuera): array
    {
        if (!count($clasificado['afuera'])) {

            return self::rechazo(
                'todos los artículos de la planilla ya tienen ese stock (' . $clasificado['sin_cambio'] . '), así que no hay nada para ajustar.',
                ['sin_cambio' => $clasificado['sin_cambio']]
            );
        }

        return self::rechazo(
            'ninguna de las ' . number_format(count($lectura['filas']), 0, ',', '.') . ' filas de «' . $planilla['nombre'] . '» se pudo ajustar'
            . ($clasificado['sin_cambio'] ? ' (' . $clasificado['sin_cambio'] . ' ya tenían ese stock)' : '')
            . '. Contale a la persona los motivos (quedaron_afuera.por_motivo) y pasale el Excel con el detalle.',
            ['quedaron_afuera' => $quedan_afuera]
        );
    }

    /**
     * Los renglones de la tarjeta: la planilla, el depósito, el modo, cuántos artículos y cuántos suben, bajan o están igual, las unidades antes y
     * después, lo que queda afuera por motivo y hasta EJEMPLOS ejemplos.
     *
     * @param  array  $planilla
     * @param  array  $lectura
     * @param  string  $modo
     * @param  \App\Models\Address|null  $deposito
     * @param  array  $clasificado
     * @param  array  $quedan_afuera
     * @return array<int, array<string, string>>
     */
    protected static function renglones_de_la_tarjeta(array $planilla, array $lectura, $modo, $deposito, array $clasificado, array $quedan_afuera): array
    {
        $renglones = [];

        $renglones[] = [
            'etiqueta' => 'Planilla',
            'valor'    => $planilla['nombre'] . ' · hoja «' . $lectura['hoja'] . '» · ' . number_format(count($lectura['filas']), 0, ',', '.') . ' filas con datos',
        ];

        if (!is_null($deposito)) {

            $renglones[] = ['etiqueta' => 'Depósito', 'valor' => self::nombre_de_deposito($deposito)];
        }

        $renglones[] = [
            'etiqueta' => 'Columnas',
            'valor'    => 'Código: «' . $lectura['columna_codigo'] . '» (columna ' . $lectura['letra_codigo'] . ') · Cantidad: «' . $lectura['columna_cantidad']
                . '» (columna ' . $lectura['letra_cantidad'] . ')',
        ];

        $renglones[] = [
            'etiqueta' => 'Modo',
            'valor'    => $modo === PlanillaDeStockIaHelper::MODO_SUMAR
                ? 'La cantidad de la planilla se SUMA al stock que hay'
                : 'La cantidad de la planilla es lo que hay: el stock queda en ese número',
        ];

        $renglones[] = ['etiqueta' => 'Artículos a ajustar', 'valor' => number_format(count($clasificado['ajustes']), 0, ',', '.')];

        if ($clasificado['suben']) {
            $renglones[] = ['etiqueta' => 'Suben', 'valor' => number_format($clasificado['suben'], 0, ',', '.')];
        }

        if ($clasificado['bajan']) {
            $renglones[] = ['etiqueta' => 'Bajan', 'valor' => number_format($clasificado['bajan'], 0, ',', '.')];
        }

        if ($clasificado['sin_cambio']) {
            $renglones[] = ['etiqueta' => 'Ya estaban en ese número', 'valor' => number_format($clasificado['sin_cambio'], 0, ',', '.') . ' (no se tocan)'];
        }

        if ($clasificado['juntadas']) {
            $renglones[] = ['etiqueta' => 'Repetidas juntadas', 'valor' => number_format($clasificado['juntadas'], 0, ',', '.') . ' (el mismo artículo en más de una fila)'];
        }

        if (count($clasificado['aproximados'])) {

            $renglones[] = ['etiqueta' => 'Ubicados por aproximación', 'valor' => (string) count($clasificado['aproximados'])];

            foreach (array_slice($clasificado['aproximados'], 0, self::EJEMPLOS) as $aprox) {
                $renglones[] = ['etiqueta' => 'Aproximado', 'valor' => 'fila ' . $aprox['fila'] . ' · ' . $aprox['codigo'] . ' → ' . $aprox['encontrado']];
            }
        }

        $renglones[] = ['etiqueta' => 'Unidades antes', 'valor' => self::numero($clasificado['unidades_antes'])];
        $renglones[] = ['etiqueta' => 'Unidades después', 'valor' => self::numero($clasificado['unidades_despues'])];

        if ($quedan_afuera['total']) {

            $partes = [];

            foreach ((array) $quedan_afuera['por_motivo'] as $motivo => $cantidad) {
                $partes[] = $motivo . ': ' . $cantidad;
            }

            $renglones[] = ['etiqueta' => 'Quedan afuera', 'valor' => number_format($quedan_afuera['total'], 0, ',', '.') . ' (' . implode('; ', $partes) . ')'];

            foreach ($quedan_afuera['ejemplos'] as $ejemplo) {

                $renglones[] = [
                    'etiqueta' => 'Ejemplo',
                    'valor'    => 'fila ' . $ejemplo['fila'] . ' · ' . ($ejemplo['codigo'] === '' ? '(sin código)' : $ejemplo['codigo']) . ' · ' . $ejemplo['motivo'],
                ];
            }
        }

        return $renglones;
    }

    /**
     * El aviso de la tarjeta: lo que la persona tiene que saber ANTES de confirmar. null si no queda nada afuera.
     *
     * @param  array  $quedan_afuera
     * @return string|null
     */
    protected static function aviso_de_la_planilla(array $quedan_afuera)
    {
        if (!$quedan_afuera['total']) {

            return null;
        }

        return 'Quedan afuera ' . number_format($quedan_afuera['total'], 0, ',', '.') . ' filas de la planilla: no se tocan.'
            . (empty($quedan_afuera['excel']) ? '' : ' Están en este Excel, con el motivo de cada una: ' . $quedan_afuera['excel']);
    }

    // =====================================================================
    // Confirmar: el sí abre el proceso y encola el job. NO cambia stock.
    // =====================================================================

    /**
     * Confirma la tarjeta: revisa permiso, depósito y que haya un worker de cola, abre el proceso en segundo plano y encola el job con el cursor en 0. Es
     * todo lo que pasa «en el acto»: el stock lo cambia el job (correr_tanda).
     *
     * Corre adentro de la transacción del ejecutor (el candado contra el segundo clic): si algo falla, la tarjeta sigue esperando y no queda ni proceso
     * ni job. El job sale con `afterCommit()` EXPLÍCITO: aunque la conexión no lo traiga en su configuración, jamás llega antes de que la tarjeta esté
     * confirmada (si llegara, la vería sin confirmar y saldría sin hacer nada: el ajuste no arrancaría nunca).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessageAction  $accion
     * @return array  resultado {texto, ruta, planilla}
     *
     * @throws AccionIaException
     */
    public static function ejecutar(ContextoDeCargaIa $contexto, AiMessageAction $accion): array
    {
        $datos = is_array($accion->datos) ? $accion->datos : [];

        $filas = isset($datos['filas']) && is_array($datos['filas']) ? $datos['filas'] : [];

        if (!count($filas)) {

            throw new AccionIaException(422, 'La tarjeta del ajuste está vacía. Pedímela de nuevo.');
        }

        $persona = self::persona_autenticada($contexto, 'El ajuste de stock');

        $deposito_id = isset($datos['deposito_id']) ? (int) $datos['deposito_id'] : 0;

        // Permiso y depósito, revisados de nuevo: entre la tarjeta y el sí pudo cambiar cualquiera de los dos.
        if ($deposito_id > 0) {

            self::verificar_depositos($contexto, [$deposito_id]);
            self::verificar_permiso_de_ejecucion($contexto, [$deposito_id]);

        } elseif (!self::puede_tocar_el_total($contexto)) {

            throw new AccionIaException(422, self::NO_SE_CARGO . 'tu usuario no tiene permiso para editar el stock de los artículos.');
        }

        self::verificar_cola();

        self::verificar_que_no_haya_otro_en_curso($contexto, $accion);

        $total = count($filas);

        $archivo = isset($datos['planilla']['archivo']) ? (string) $datos['planilla']['archivo'] : 'la planilla';

        // El proceso que ve la persona en la píldora de procesos: nace «pendiente» y pasa a «en proceso» con el primer avance del job.
        BackgroundProcessHelper::iniciar($contexto->owner_id, self::TIPO_DEL_PROCESO, self::TITULO, [
            'auth_user_id' => (int) $persona->id,
            'detalle'      => $archivo,
            'total'        => $total,
            'procesados'   => 0,
            'unidad'       => 'artículos',
            'etapa'        => 'En cola',
            'referencia'   => $accion,
            'status'       => BackgroundProcess::STATUS_PENDIENTE,
        ]);

        dispatch(new ProcessAjusteDeStockPorPlanillaJob((int) $accion->id, 0))->afterCommit();

        return [
            'texto'    => 'Arrancó el ajuste de ' . number_format($total, 0, ',', '.') . ($total === 1 ? ' artículo' : ' artículos')
                . ' desde «' . $archivo . '». Te aviso en esta charla cuando termine.',
            'ruta'     => [
                'name'   => self::RUTA_LISTADO,
                'params' => new \stdClass(),
                'texto'  => 'Ver en el Listado',
            ],
            /*
             * El progreso, chico a propósito: este `resultado` viaja entero a la pantalla en cada carga de la charla. Lo que no cabe acá (el detalle de
             * lo que no se pudo hacer) se guarda en `datos`, que la pantalla no ve.
             */
            'planilla' => [
                'cursor'     => 0,
                'total'      => $total,
                'hechos'     => 0,
                'no_hechos'  => 0,
                'terminada'  => false,
                'fallo'      => false,
                'ultimo_job' => null,
            ],
        ];
    }

    /**
     * 🔴 UN AJUSTE DE PLANILLA A LA VEZ POR DUEÑO (ronda 2, hallazgo 6). Dos ajustes corriendo juntos se intercalan sub-lote por sub-lote y el más viejo
     * pisa lo del nuevo. Mientras haya otro del mismo dueño sin terminar (confirmado y con `terminada` en falso, sin vencimiento por
     * tiempo) la confirmación da un 422 (con cuántos van y el aviso a soporte) y la tarjeta sigue pendiente, para confirmarla después. Uno
     * terminado o fallido no cuenta. Un vencimiento a los N minutos se retiró en la ronda 3: la tarjeta vieja dejaba de bloquear y después revivía y pisaba a la
     * nueva.
     *
     * El candado es la fila del dueño en `users` (`lockForUpdate`, igual que EjecucionPorTandasHelper::encolar): esta comprobación corre adentro de la transacción del
     * ejecutor, así que dos confirmaciones simultáneas se turnan: la segunda espera el commit de la primera y ya la ve en curso.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessageAction  $accion  La que se está confirmando.
     * @return void
     *
     * @throws AccionIaException
     */
    protected static function verificar_que_no_haya_otro_en_curso(ContextoDeCargaIa $contexto, AiMessageAction $accion)
    {
        DB::table('users')->where('id', (int) $contexto->owner_id)->lockForUpdate()->first(['id']);

        $en_curso = AiMessageAction::where('user_id', (int) $contexto->owner_id)
            ->where('tipo', AiMessageAction::TIPO_AJUSTE_STOCK_PLANILLA)
            ->where('estado', AiMessageAction::ESTADO_CONFIRMADA)
            ->where('id', '!=', (int) $accion->id)
            ->where('resultado', 'like', '%"terminada":false%')
            ->orderBy('id')
            ->first(['id', 'resultado']);

        if (!is_null($en_curso)) {

            $van = is_object($en_curso->resultado) && isset($en_curso->resultado->planilla)
                ? 'van ' . (int) $en_curso->resultado->planilla->hechos . ' de ' . (int) $en_curso->resultado->planilla->total . ' artículos'
                : 'todavía no se sabe cuántos van';

            throw new AccionIaException(
                422,
                'Ya hay un ajuste de stock desde una planilla en curso (tarjeta ' . (int) $en_curso->id . ': ' . $van . '): esperá a que termine para confirmar éste, así no se pisan. '
                . 'Esta tarjeta sigue pendiente y no se cambió ningún stock. Si el ajuste en curso no avanza, avisale a soporte de ComercioCity.'
            );
        }
    }

    /**
     * Sin un worker de cola asíncrono (`sync` o `null`) el ajuste no puede correr: `sync` haría los miles de artículos adentro del pedido del clic. Se avisa
     * ANTES de cambiar nada y la tarjeta sigue esperando.
     *
     * @return void
     *
     * @throws AccionIaException
     */
    protected static function verificar_cola()
    {
        try {

            $conexion = Queue::connection();

            $sin_worker = $conexion instanceof SyncQueue || $conexion instanceof NullQueue;

        } catch (\Throwable $e) {

            $sin_worker = true;
        }

        if ($sin_worker) {

            throw new AccionIaException(
                422,
                'No se puede procesar ahora: este sistema no tiene activo el proceso en segundo plano que hace falta para ajustar tantos artículos. '
                . 'No se cambió ningún stock. Avisá a soporte de ComercioCity para que lo activen.'
            );
        }
    }

    // =====================================================================
    // El job: por sub-lotes, con el cursor guardado junto con el stock
    // =====================================================================

    /**
     * Trabaja un turno del ajuste: sub-lotes de SUBLOTE artículos hasta que se acaba la planilla o el tiempo del turno, y en ese caso deja la continuación encolada.
     *
     * 🔴 LO QUE GARANTIZA, que es lo que el revisor aprieta:
     *   - UNA TRANSACCIÓN POR SUB-LOTE, y adentro todo junto: el stock de sus artículos, el cursor, los contadores y, en el último, el aviso final. O queda
     *     el sub-lote entero con su cursor, o no queda nada. Reintentar nunca duplica ni deja un sub-lote a medias.
     *   - EL CANDADO Y EL CURSOR. Cada sub-lote bloquea la fila de la tarjeta y exige `confirmada` y `cursor == cursor esperado`: una entrega repetida del mismo
     *     job, o un despacho que se adelantó, ven otro cursor y salen sin hacer nada. Dos workers a la vez se turnan por el candado.
     *   - LA CONTINUACIÓN SALE ADENTRO de la transacción del último sub-lote del turno y con `beforeCommit()`: `config/queue.php` trae `after_commit`, y con eso un corte
     *     entre el commit y el despacho dejaría el ajuste a medias para siempre. Si la transacción no llega a comitear, la continuación (que ya salió) ve el cursor
     *     de antes, no coincide con el suyo y sale.
     *   - SI EL ERROR LLEGA DESPUÉS DE UN SUB-LOTE YA GUARDADO, el reintento de la cola traería el cursor de antes y saldría sin hacer nada: acá se deja encolada la
     *     continuación con el cursor actual. Un error en el PRIMER sub-lote del turno se relanza (la cola reintenta con el mismo cursor y, agotados los reintentos,
     *     `failed()` cierra el proceso diciendo cuántos alcanzó).
     *   - UN REINTENTO DE LA COLA (el worker murió y no dejó continuación) SIGUE DESDE EL CURSOR GUARDADO de la tarjeta, en vez de salir por el cursor viejo.
     *
     * @param  int  $accion_id
     * @param  int  $cursor_esperado  El cursor con el que se encoló este job.
     * @param  bool  $es_reintento  true si la cola ya lo entregó antes (el intento anterior murió).
     * @param  string|null  $token  La identidad de este job (para que failed() sepa si todavía es el de la punta).
     * @return void
     *
     * @throws \Throwable  Un error del primer sub-lote del turno, para que la cola lo reintente.
     */
    public static function correr_tanda($accion_id, $cursor_esperado, $es_reintento = false, $token = null)
    {
        $accion_id = (int) $accion_id;
        $cursor = (int) $cursor_esperado;

        // Cuándo empezó este turno: la continuación sale cuando se acaba el tiempo.
        $inicio = microtime(true);

        // true cuando este turno ya guardó algún sub-lote.
        $avanzo = false;

        while (true) {

            $adoptar = $es_reintento && !$avanzo;

            try {

                $paso = DB::transaction(function () use ($accion_id, $cursor, $adoptar, $inicio, $token) {

                    return static::correr_sublote($accion_id, $cursor, $adoptar, $inicio, $token);
                });

            } catch (\Throwable $e) {

                /*
                 * 🔴 La excepción pudo llegar DESPUÉS del commit del sub-lote (un listener de after_commit): lo que importa es lo que quedó guardado, no el
                 * cursor con el que se entró. Se vuelve a leer: si avanzó, ese avance cuenta y la continuación sale desde ahí; si la tarjeta ya terminó, no hay nada
                 * más que hacer.
                 */
                list($guardado, $terminada) = static::progreso_guardado($accion_id);

                if ($terminada) {

                    Log::warning('Ajuste de stock desde una planilla: falló algo después de terminar', ['ai_message_action_id' => $accion_id, 'error' => $e->getMessage()]);

                    return;
                }

                if (!is_null($guardado) && $guardado > $cursor) {

                    $cursor = $guardado;
                    $avanzo = true;
                }

                if (!$avanzo) {

                    throw $e;
                }

                // Ya hay un sub-lote guardado en este turno: se deja la continuación desde ahí y se sigue por otro job.
                Log::warning('Ajuste de stock desde una planilla: falló un sub-lote; sigue la continuación', [
                    'ai_message_action_id' => $accion_id,
                    'cursor'               => $cursor,
                    'error'                => $e->getMessage(),
                ]);

                try {

                    static::ceder_a_una_continuacion($accion_id, $cursor);

                } catch (\Throwable $sin_continuacion) {

                    // Sin poder encolarla no hay quien siga: se relanza el error original y la cola decide.
                    throw $e;
                }

                return;
            }

            if ($paso['estado'] !== 'sigue') {

                return;
            }

            $cursor = (int) $paso['cursor'];

            $avanzo = true;
        }
    }

    /**
     * Hasta dónde está guardado el ajuste y si terminó, leído sin candado (null si no se puede leer).
     *
     * @param  int  $accion_id
     * @return array  [cursor|null, terminada]
     */
    protected static function progreso_guardado($accion_id): array
    {
        try {

            $accion = AiMessageAction::where('id', (int) $accion_id)->first(['id', 'resultado']);

            if (is_null($accion) || !is_object($accion->resultado) || !isset($accion->resultado->planilla)) {

                return [null, false];
            }

            return [(int) $accion->resultado->planilla->cursor, !empty($accion->resultado->planilla->terminada)];

        } catch (\Throwable $e) {

            return [null, false];
        }
    }

    /**
     * UN sub-lote, adentro de la transacción de correr_tanda().
     *
     * @param  int  $accion_id
     * @param  int  $cursor_esperado
     * @param  bool  $adoptar  true para seguir desde el cursor guardado aunque sea mayor que el esperado (el primer sub-lote de un reintento).
     * @param  float  $inicio  microtime del comienzo del turno.
     * @param  string|null  $token
     * @return array  {estado: saltado | sigue | encolada | terminada, cursor}
     */
    protected static function correr_sublote($accion_id, $cursor_esperado, $adoptar, $inicio, $token): array
    {
        $accion = AiMessageAction::where('id', (int) $accion_id)->lockForUpdate()->first();

        if (is_null($accion)
            || $accion->tipo !== AiMessageAction::TIPO_AJUSTE_STOCK_PLANILLA
            || $accion->estado_guardado() !== AiMessageAction::ESTADO_CONFIRMADA) {

            // Una tarjeta que nadie confirmó (propuesta, cancelada, reemplazada…) nunca se ejecuta.
            return ['estado' => 'saltado', 'cursor' => (int) $cursor_esperado];
        }

        $resultado = is_object($accion->resultado) ? $accion->resultado : null;

        if (is_null($resultado) || !isset($resultado->planilla) || !is_object($resultado->planilla) || !empty($resultado->planilla->terminada)) {

            return ['estado' => 'saltado', 'cursor' => (int) $cursor_esperado];
        }

        $plan = $resultado->planilla;

        $cursor_guardado = (int) $plan->cursor;

        if ($cursor_guardado !== (int) $cursor_esperado) {

            // Otro job ya avanzó (entrega repetida, o uno que se adelantó): este sale sin tocar nada. Salvo un reintento, que sigue desde donde quedó.
            if (!($adoptar && $cursor_guardado > (int) $cursor_esperado)) {

                return ['estado' => 'saltado', 'cursor' => $cursor_guardado];
            }
        }

        $cursor = $cursor_guardado;

        $datos = is_array($accion->datos) ? $accion->datos : [];

        $filas = isset($datos['filas']) && is_array($datos['filas']) ? $datos['filas'] : [];

        $total = count($filas);

        $conversation = AiConversation::find($accion->ai_conversation_id);

        $persona = User::find($accion->auth_user_id);

        if (is_null($conversation) || is_null($persona) || (int) $conversation->user_id !== (int) $accion->user_id) {

            return static::frenar($accion, $resultado, $datos, $conversation, 'la persona o la conversación de la tarjeta ya no existen');
        }

        $contexto = ContextoDeCargaIa::de_la_conversacion($conversation, $persona);

        $deposito_id = isset($datos['deposito_id']) ? (int) $datos['deposito_id'] : 0;

        // El permiso se mira en CADA sub-lote: si se lo sacaron mientras corría, se frena sin tocar más stock.
        if (!static::puede_ejecutar($contexto, $deposito_id)) {

            return static::frenar($accion, $resultado, $datos, $conversation, 'tu usuario ya no tiene permiso para editar el stock de ese depósito');
        }

        $modo = isset($datos['modo']) && $datos['modo'] === PlanillaDeStockIaHelper::MODO_SUMAR ? self::MODO_SUMAR : self::MODO_FIJAR;

        $lote = array_slice($filas, $cursor, self::SUBLOTE);

        $hechos = 0;
        $no_hechos = [];

        // 🔴 Los artículos que recibieron variantes entre la tarjeta y ahora: no se ajustan (por depósito quedarían incoherentes).
        $ids_del_lote = [];

        foreach ($lote as $fila) {
            $ids_del_lote[] = (int) $fila[0];
        }

        $con_variantes = PlanillaDeStockIaHelper::con_variantes($ids_del_lote);

        self::con_la_persona($persona, function () use ($contexto, $lote, $modo, $deposito_id, $con_variantes, &$hechos, &$no_hechos) {

            foreach ($lote as $fila) {

                $article_id = (int) $fila[0];

                if (isset($con_variantes[$article_id])) {

                    $no_hechos[] = [$article_id, (int) $fila[2], PlanillaDeStockIaHelper::MOTIVO_VARIANTES];
                    continue;
                }

                // 🔴 «Sumar» sobre un stock que SIGUE negativo: el sistema lo rechazaría con un motivo de «restar»; se dice el real.
                if ($modo === self::MODO_SUMAR) {

                    $ahora = $deposito_id > 0 ? self::amount_de(self::pivots_del_articulo($article_id), $deposito_id) : self::stock_total($article_id);

                    if ($ahora + (float) $fila[1] < 0) {

                        $no_hechos[] = [
                            $article_id,
                            (int) $fila[2],
                            'tiene ' . PlanillaDeStockIaHelper::texto_de_numero($ahora) . ' y sumando ' . PlanillaDeStockIaHelper::texto_de_numero($fila[1]) . ' sigue en negativo: corregilo aparte',
                        ];

                        continue;
                    }
                }

                $una = new AiMessageAction();
                $una->tipo = AiMessageAction::TIPO_STOCK_DEPOSITO;
                $una->datos = ['esperado' => self::esperado_de_la_fila($article_id, $fila[1], $modo, $deposito_id)];

                /* El nivel de transacción ANTES del renglón: ver el 🔴 del catch. */
                $nivel = DB::transactionLevel();

                try {

                    /* UN punto de guardado por renglón: si falla después de escribir, se revierte SOLO ése y el resto del sub-lote sigue. */
                    DB::transaction(function () use ($contexto, $una) {

                        /* `static::` y no `self::`: deja que un test reemplace el renglón por un doble. */
                        static::ejecutar_stock_en_deposito($contexto, $una);
                    });

                    $hechos++;

                } catch (\Exception $e) {

                    /*
                     * 🔴 Seguir con el próximo renglón sólo es seguro si la transacción del sub-lote sigue entera. Si el nivel bajó (un deadlock adentro de una
                     * transacción anidada hace que Laravel la descuente y relance) o el error es de concurrencia, el sub-lote entero se revierte y la cola lo reintenta.
                     */
                    if (DB::transactionLevel() < $nivel || self::es_de_concurrencia($e)) {

                        throw $e;
                    }

                    if ($e instanceof AccionIaException) {

                        $motivo = trim((string) preg_replace('/^' . preg_quote(self::NO_SE_CARGO, '/') . '/u', '', $e->getMessage()));

                    } else {

                        // Un error técnico de UN artículo no voltea al resto: se registra y se cuenta como no hecho.
                        Log::warning('Ajuste de stock desde una planilla: falló un artículo', ['article_id' => $article_id, 'error' => $e->getMessage()]);

                        $motivo = 'falló al guardarlo; probá de nuevo con ese artículo solo';
                    }

                    $no_hechos[] = [$article_id, (int) $fila[2], $motivo];
                }
            }
        });

        // El cursor, los contadores y el detalle de lo que no se pudo: en la MISMA transacción que el stock.
        $nuevo_cursor = $cursor + count($lote);

        $plan->cursor = $nuevo_cursor;
        $plan->hechos = (int) $plan->hechos + $hechos;
        $plan->no_hechos = (int) $plan->no_hechos + count($no_hechos);
        $plan->ultimo_job = is_null($token) ? null : (string) $token;

        if (count($no_hechos)) {

            $datos['no_hechos'] = array_merge(isset($datos['no_hechos']) && is_array($datos['no_hechos']) ? $datos['no_hechos'] : [], $no_hechos);

            $accion->datos = $datos;
        }

        $proceso = BackgroundProcessHelper::por_referencia($accion);

        if ($nuevo_cursor >= $total) {

            static::terminar($accion, $resultado, $datos, $conversation, $contexto, $proceso);

            return ['estado' => 'terminada', 'cursor' => $nuevo_cursor];
        }

        $sin_tiempo = (microtime(true) - $inicio) >= static::$segundos_por_turno;

        if ($sin_tiempo) {

            // Se le entrega el relevo a la continuación: este job ya no es el de la punta.
            $plan->ultimo_job = null;
        }

        $accion->resultado = $resultado;
        $accion->save();

        BackgroundProcessHelper::avanzar($proceso, $nuevo_cursor, [
            'etapa'     => 'Ajustando el stock',
            'resultado' => ['hechos' => (int) $plan->hechos, 'no_hechos' => (int) $plan->no_hechos],
        ]);

        if ($sin_tiempo) {

            static::encolar_continuacion($accion_id, $nuevo_cursor);

            return ['estado' => 'encolada', 'cursor' => $nuevo_cursor];
        }

        return ['estado' => 'sigue', 'cursor' => $nuevo_cursor];
    }

    /**
     * Encola la continuación con el cursor nuevo: `beforeCommit()` (sale AHORA, adentro de la transacción en curso, no cuando comitee: ver correr_tanda()) y con unos
     * segundos de demora.
     *
     * @param  int  $accion_id
     * @param  int  $cursor
     * @return void
     */
    protected static function encolar_continuacion($accion_id, $cursor)
    {
        dispatch(new ProcessAjusteDeStockPorPlanillaJob((int) $accion_id, (int) $cursor))
            ->delay(self::DEMORA_ENTRE_TURNOS)
            ->beforeCommit();
    }

    /**
     * Después de un error con un sub-lote ya guardado: deja la continuación encolada desde el cursor actual y suelta la punta (el job que falló ya no es el vigente).
     *
     * @param  int  $accion_id
     * @param  int  $cursor  Hasta donde está guardado.
     * @return void
     */
    protected static function ceder_a_una_continuacion($accion_id, $cursor)
    {
        DB::transaction(function () use ($accion_id, $cursor) {

            $accion = AiMessageAction::where('id', (int) $accion_id)->lockForUpdate()->first();

            if (is_null($accion) || !is_object($accion->resultado) || !isset($accion->resultado->planilla)) {

                return;
            }

            $resultado = $accion->resultado;

            if (!empty($resultado->planilla->terminada) || (int) $resultado->planilla->cursor !== (int) $cursor) {

                return;
            }

            $resultado->planilla->ultimo_job = null;

            $accion->resultado = $resultado;
            $accion->save();

            static::encolar_continuacion($accion_id, $cursor);
        });
    }

    /**
     * El `esperado` de un renglón, con la forma de la tarjeta de un solo artículo: lo que recibe ejecutar_stock_en_deposito(). En «sumar» el final se
     * calcula ahí, sobre el stock del momento; en «fijar» es la cantidad.
     *
     * @param  int  $article_id
     * @param  mixed  $cantidad
     * @param  string  $modo
     * @param  int  $deposito_id  0 = el total del artículo.
     * @return array
     */
    protected static function esperado_de_la_fila($article_id, $cantidad, $modo, $deposito_id): array
    {
        $esperado = [
            'article_id' => (int) $article_id,
            'address_id' => (int) $deposito_id,
            'modo'       => $modo,
            'cantidad'   => (float) $cantidad,
            'final'      => (float) $cantidad,
        ];

        if ((int) $deposito_id === 0) {

            $esperado['sin_depositos'] = true;
        }

        return $esperado;
    }

    /**
     * ¿La persona puede ajustar ese depósito (o el total, con 0)? Las mismas reglas que al proponer y que al ejecutar cada renglón.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  int  $deposito_id
     * @return bool
     */
    protected static function puede_ejecutar(ContextoDeCargaIa $contexto, $deposito_id): bool
    {
        if ((int) $deposito_id > 0) {

            return self::puede_en_deposito($contexto->persona, (int) $deposito_id);
        }

        return self::puede_tocar_el_total($contexto);
    }

    /**
     * Corre la carga con la persona autenticada y deja la autenticación como estaba. Un worker es compartido: el usuario de este dueño no se puede quedar
     * puesto para el próximo job (ver ConfirmacionPorTextoIaHelper::autenticado_como()).
     *
     * @param  \App\Models\User  $persona
     * @param  callable  $accion
     * @return mixed
     */
    protected static function con_la_persona($persona, $accion)
    {
        $previo = null;

        try {

            $previo = Auth::user();

        } catch (\Throwable $e) {

            // Sin sesión de la que leer (el caso normal en un worker): no había nadie.
            $previo = null;
        }

        Auth::setUser($persona);

        try {

            return call_user_func($accion);

        } finally {

            if (is_null($previo)) {

                Auth::forgetGuards();

            } else {

                Auth::setUser($previo);
            }
        }
    }

    // =====================================================================
    // El final: terminar, frenar o fallar. Siempre adentro de la transacción, una sola vez.
    // =====================================================================

    /**
     * Cierra el ajuste que llegó al final: texto final en el resultado, proceso completado, el Excel de lo que no se pudo hacer (si hubo) y UN mensaje del
     * asistente en la charla. Todo en la transacción del último sub-lote: o queda con el último stock, o no queda nada y el reintento lo vuelve a hacer.
     *
     * @param  \App\Models\AiMessageAction  $accion
     * @param  \stdClass  $resultado
     * @param  array  $datos
     * @param  \App\Models\AiConversation  $conversation
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\BackgroundProcess|null  $proceso
     * @return void
     */
    protected static function terminar(AiMessageAction $accion, $resultado, array $datos, $conversation, ContextoDeCargaIa $contexto, $proceso)
    {
        $plan = $resultado->planilla;

        $archivo = isset($datos['planilla']['archivo']) ? (string) $datos['planilla']['archivo'] : 'la planilla';

        $texto = 'Terminó el ajuste de stock desde «' . $archivo . '»: se ajustaron ' . number_format((int) $plan->hechos, 0, ',', '.')
            . ' de ' . number_format((int) $plan->total, 0, ',', '.') . ($plan->total === 1 ? ' artículo' : ' artículos') . '.';

        $texto .= static::frase_de_lo_que_no_se_hizo($contexto, $datos);

        if (!empty($datos['excel_afuera']) && !empty($datos['afuera_total'])) {

            $texto .= ' Las ' . number_format((int) $datos['afuera_total'], 0, ',', '.') . ' filas de la planilla que habían quedado afuera de la tarjeta, con su motivo: ' . $datos['excel_afuera'];
        }

        $plan->terminada = true;
        $plan->ultimo_job = null;

        $resultado->texto = $texto;

        $accion->resultado = $resultado;
        $accion->save();

        BackgroundProcessHelper::completar($proceso, ['hechos' => (int) $plan->hechos, 'no_hechos' => (int) $plan->no_hechos]);

        static::avisar_en_la_charla($accion, $conversation, $texto);
    }

    /**
     * La frase de lo que NO se ajustó (y el Excel con el detalle): '' si se hizo todo.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $datos
     * @return string
     */
    protected static function frase_de_lo_que_no_se_hizo(ContextoDeCargaIa $contexto, array $datos): string
    {
        $no_hechos = isset($datos['no_hechos']) && is_array($datos['no_hechos']) ? $datos['no_hechos'] : [];

        if (!count($no_hechos)) {

            return '';
        }

        $ids = [];

        foreach ($no_hechos as $fila) {
            $ids[] = (int) $fila[0];
        }

        $nombres = [];

        foreach (DB::table('articles')->whereIn('id', array_values(array_unique($ids)))->get(['id', 'name']) as $articulo) {
            $nombres[(int) $articulo->id] = (string) $articulo->name;
        }

        $por_motivo = [];
        $filas = [];

        foreach ($no_hechos as $fila) {

            $por_motivo[$fila[2]] = (isset($por_motivo[$fila[2]]) ? $por_motivo[$fila[2]] : 0) + 1;

            $filas[] = [
                'fila'     => (int) $fila[1],
                'articulo' => isset($nombres[(int) $fila[0]]) ? $nombres[(int) $fila[0]] : 'artículo id ' . (int) $fila[0],
                'motivo'   => (string) $fila[2],
            ];
        }

        $partes = [];

        foreach (array_slice($por_motivo, 0, 3, true) as $motivo => $cantidad) {
            $partes[] = $motivo . ' (' . $cantidad . ')';
        }

        $link = static::guardar_excel($contexto, null, [
            'titulo'   => 'Artículos que no se ajustaron',
            'columnas' => [
                ['clave' => 'fila', 'etiqueta' => 'Fila de la planilla', 'formato' => 'numero'],
                ['clave' => 'articulo', 'etiqueta' => 'Artículo', 'formato' => 'texto'],
                ['clave' => 'motivo', 'etiqueta' => 'Motivo', 'formato' => 'texto'],
            ],
            'filas'    => $filas,
        ], 'planilla-articulos-que-no-se-ajustaron');

        return ' NO se ajustaron ' . count($no_hechos) . ': ' . implode('; ', $partes) . '.'
            . (is_null($link) ? '' : ' El detalle, en este Excel: ' . $link);
    }

    /**
     * Frena el ajuste en el medio (la persona ya no puede, o ya no existe): no se toca más stock, el proceso queda fallido y se avisa en la charla cuántos se
     * alcanzaron a ajustar. Se confirma (no es una excepción): el stock de los sub-lotes anteriores ya está guardado y tiene que quedar dicho.
     *
     * @param  \App\Models\AiMessageAction  $accion
     * @param  \stdClass  $resultado
     * @param  array  $datos
     * @param  \App\Models\AiConversation|null  $conversation
     * @param  string  $motivo
     * @return array
     */
    protected static function frenar(AiMessageAction $accion, $resultado, array $datos, $conversation, $motivo): array
    {
        static::cerrar_con_fallo($accion, $resultado, $conversation, 'El ajuste se frenó: ' . $motivo . '.');

        return ['estado' => 'terminada', 'cursor' => (int) $resultado->planilla->cursor];
    }

    /**
     * Cierra el ajuste como fallido: el texto dice cuántos artículos se alcanzaron a ajustar, el proceso queda `fallo` y la charla recibe UN aviso. Idempotente.
     *
     * @param  \App\Models\AiMessageAction  $accion
     * @param  \stdClass  $resultado
     * @param  \App\Models\AiConversation|null  $conversation
     * @param  string  $encabezado  Por qué se corta («El ajuste se interrumpió: …»).
     * @return void
     */
    protected static function cerrar_con_fallo(AiMessageAction $accion, $resultado, $conversation, $encabezado)
    {
        $plan = $resultado->planilla;

        if (!empty($plan->terminada)) {

            return;
        }

        $texto = $encabezado . ' Se ajustaron ' . number_format((int) $plan->hechos, 0, ',', '.') . ' de ' . number_format((int) $plan->total, 0, ',', '.')
            . ' artículos antes del corte (los primeros ' . number_format((int) $plan->cursor, 0, ',', '.') . ' renglones de la tarjeta ya se aplicaron); el resto no se tocó. '
            . 'No repitas el mismo pedido sin avisarme: si era «sumar», se volverían a sumar los primeros.';

        $plan->terminada = true;
        $plan->fallo = true;
        $plan->ultimo_job = null;

        $resultado->texto = $texto;

        $accion->resultado = $resultado;
        $accion->save();

        BackgroundProcessHelper::fallar(BackgroundProcessHelper::por_referencia($accion), $texto, ['hechos' => (int) $plan->hechos, 'no_hechos' => (int) $plan->no_hechos]);

        if (!is_null($conversation)) {

            static::avisar_en_la_charla($accion, $conversation, $texto);
        }
    }

    /**
     * Cierra como fallido el ajuste de un job que se quedó sin reintentos (failed()), pero SÓLO si ese job sigue siendo el de la punta: el cursor de la tarjeta es el suyo
     * o fue el último en avanzarla. Si la cola ya siguió con otro job (la continuación), no se cierra nada.
     *
     * @param  int  $accion_id
     * @param  int  $cursor_esperado
     * @param  string|null  $token
     * @param  string  $motivo
     * @return void
     */
    public static function fallar_si_vigente($accion_id, $cursor_esperado, $token, $motivo)
    {
        DB::transaction(function () use ($accion_id, $cursor_esperado, $token, $motivo) {

            $accion = AiMessageAction::where('id', (int) $accion_id)->lockForUpdate()->first();

            if (is_null($accion) || $accion->tipo !== AiMessageAction::TIPO_AJUSTE_STOCK_PLANILLA || !is_object($accion->resultado) || !isset($accion->resultado->planilla)) {

                return;
            }

            $resultado = $accion->resultado;

            $plan = $resultado->planilla;

            if (!empty($plan->terminada)) {

                return;
            }

            $es_de_la_punta = (int) $plan->cursor === (int) $cursor_esperado
                || (!is_null($token) && isset($plan->ultimo_job) && (string) $plan->ultimo_job === (string) $token);

            if (!$es_de_la_punta) {

                return;
            }

            $motivo = trim((string) $motivo);

            static::cerrar_con_fallo(
                $accion,
                $resultado,
                AiConversation::find($accion->ai_conversation_id),
                'El ajuste se interrumpió' . ($motivo === '' ? '' : ' (' . mb_substr($motivo, 0, 200) . ')') . '.'
            );
        });
    }

    /**
     * UN mensaje del asistente en la charla (el mismo canal en que se propuso) y la conversación sube a lo último.
     *
     * @param  \App\Models\AiMessageAction  $accion
     * @param  \App\Models\AiConversation  $conversation
     * @param  string  $texto
     * @return void
     */
    protected static function avisar_en_la_charla(AiMessageAction $accion, $conversation, $texto)
    {
        $propuso = AiMessage::find($accion->ai_message_id);

        AiMessage::create([
            'ai_conversation_id' => (int) $conversation->id,
            'rol'                => 'assistant',
            'contenido'          => $texto,
            'estado'             => 'listo',
            'canal'              => is_null($propuso) || (string) $propuso->canal === '' ? AiMessage::CANAL_SISTEMA : (string) $propuso->canal,
        ]);

        $conversation->last_message_at = Carbon::now();
        $conversation->save();
    }
}
