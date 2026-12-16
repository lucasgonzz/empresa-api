<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiMessage;
use App\Models\AiMessageAction;
use Illuminate\Support\Facades\Log;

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
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types, sin `?->`.
 */
class PropuestaAjusteDeStockPorPlanillaIaHelper extends PropuestaAjusteDeStockPorLoteIaHelper
{
    /** Título de la tarjeta. */
    const TITULO = 'Ajuste de stock desde una planilla';

    /** El `tipo` del proceso en segundo plano que ve la persona. */
    const TIPO_DEL_PROCESO = 'ajuste_stock_planilla';

    /** Cuántos ejemplos de lo que quedó afuera se muestran en la tarjeta y en la respuesta (el resto va en el Excel). */
    const EJEMPLOS = 5;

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

            $por_motivo[$fila['motivo']] = (isset($por_motivo[$fila['motivo']]) ? $por_motivo[$fila['motivo']] : 0) + 1;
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
}
