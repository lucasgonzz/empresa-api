<?php

namespace App\Services\AsistenteIa\Mcp;

use App\Http\Controllers\Helpers\asistente_ia\ExportacionDelSistemaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ImportacionPorMcpIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\RespuestaDeCargaIa;
use App\Models\User;

/**
 * Las tres tools de listas en Excel que son SÓLO del servidor MCP (misión mcp-listas-excel, 10/12/2026).
 *
 * El pedido de Servian: su cuenta de Claude baja todos los días la lista de un proveedor (el Excel del sistema, igual que el
 * botón Exportar), la procesa y la sube de vuelta para importarla. Las dos puntas ya existen en la pantalla; acá se les da forma
 * de tool:
 *
 *  - `estado_exportacion` (de lectura): cómo va la exportación que pidió `exportar_articulos_excel` con `formato: "sistema"`.
 *  - `estado_importacion` (de lectura): cómo salió una importación (creados, actualizados y las filas con observaciones).
 *  - `importar_articulos_excel` (escribe): sube un Excel por `archivo_base64` o por `url` https. SÓLO la ofrece y la ejecuta una
 *    clave con el permiso «Puede importar Excel» (una habilidad del token que prende el dueño desde la pantalla).
 *
 * 🔴 NO VIVEN EN EL REGISTRO DEL ASISTENTE INTERNO a propósito: agregarlas ahí cambiaría la lista de herramientas de todos los
 * canales (y su caché de prompt) sin necesidad; el chat y el WhatsApp ya reciben la notificación del job de exportar. Por eso
 * McpHerramientasHelper las suma AL FINAL de tools/list y McpServidor las despacha acá, sin pasar por execute_tool_calls.
 *
 * Esta clase sólo declara y despacha: la lógica está en ExportacionDelSistemaIaHelper e ImportacionPorMcpIaHelper.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class McpHerramientasDeExcel
{
    /** El nombre de la tool que escribe y necesita el permiso. */
    const IMPORTAR = 'importar_articulos_excel';

    /** Las dos tools de estado, de sólo lectura. */
    const DE_ESTADO = ['estado_exportacion', 'estado_importacion'];

    /**
     * Las definiciones en la forma de la API de Anthropic (McpHerramientasHelper las traduce a MCP): las dos de estado y, si
     * la clave tiene el permiso, la de importar al final.
     *
     * @param  bool  $puede_importar
     * @return array<int, array<string, mixed>>
     */
    public static function definiciones($puede_importar = false): array
    {
        $definiciones = [
            [
                'name'         => 'estado_exportacion',
                'description'  => 'Dice cómo va una exportación de artículos que pediste con exportar_articulos_excel y formato "sistema". Pasale el export_id que te devolvió. '
                    . 'Estados: pendiente (esperando al procesador), en_proceso (con procesados y total), lista (trae el link para bajar el Excel, que es el mismo que el botón Exportar del Listado, y la cantidad de artículos) y fallo (trae el motivo). '
                    . 'Mientras no termina trae volver_a_consultar_en_segundos: volvé a preguntar cada 1 minuto o más, no más seguido (hay un tope de consultas por hora). No arma nada: sólo lee.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'export_id' => [
                            'type'        => 'integer',
                            'description' => 'El export_id que devolvió exportar_articulos_excel con formato "sistema".',
                        ],
                    ],
                    'required'   => ['export_id'],
                ],
            ],
            [
                'name'         => 'estado_importacion',
                'description'  => 'Dice cómo salió una importación que pediste con importar_articulos_excel. Pasale el import_id que te devolvió. '
                    . 'Estados: pendiente, en_proceso (con lotes procesados y total), terminada y fallo (con el motivo). Trae creados, actualizados, filas_procesadas, coincidencias, el origen y, si el sistema anotó algo de filas puntuales '
                    . '(un código repetido en el Excel, una columna ignorada, un identificador ambiguo), filas_con_observaciones: hasta 50 con {fila, fila_ganadora, tipo, campo, valor, cuenta_como_error} y total_observaciones. '
                    . 'Mientras no termina trae volver_a_consultar_en_segundos: volvé a preguntar cada 1 minuto o más. No importa nada: sólo lee.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'import_id' => [
                            'type'        => 'integer',
                            'description' => 'El import_id que devolvió importar_articulos_excel.',
                        ],
                    ],
                    'required'   => ['import_id'],
                ],
            ],
        ];

        if ($puede_importar) {

            $definiciones[] = self::definicion_de_importar();
        }

        return $definiciones;
    }

    /**
     * Ejecuta una de las tres tools y devuelve un tool_result (la misma forma que execute_tool_calls, para que
     * McpServidor::resultado_de_tool() lo traduzca igual que a cualquier otra).
     *
     * @param  string  $name
     * @param  array  $arguments
     * @param  \App\Models\User  $persona  Quien tiene la clave.
     * @param  \App\Models\User  $dueno  El negocio.
     * @param  \App\Models\AiConversation|null  $conversation  La de la sesión (para el permiso de costos de una exportación).
     * @param  array  $clave  {id, puede_importar_excel}
     * @return array<int, array<string, mixed>>  Una lista con UN tool_result.
     */
    public static function ejecutar($name, array $arguments, User $persona, User $dueno, $conversation, array $clave): array
    {
        switch ((string) $name) {

            case 'estado_exportacion':
                $resultado = ExportacionDelSistemaIaHelper::estado($dueno->id, $persona->id, $arguments);
                break;

            case 'estado_importacion':
                $resultado = ImportacionPorMcpIaHelper::estado($dueno->id, $persona->id, $arguments);
                break;

            case self::IMPORTAR:
                $resultado = ImportacionPorMcpIaHelper::importar($dueno, $persona, $arguments, !empty($clave['puede_importar_excel']));
                break;

            default:
                $resultado = RespuestaDeCargaIa::error('Tool desconocida: ' . (string) $name);
        }

        return [[
            'type'        => 'tool_result',
            'tool_use_id' => 'mcp-' . uniqid(),
            'is_error'    => RespuestaDeCargaIa::es_negativa($resultado),
            'content'     => (string) json_encode($resultado, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]];
    }

    /**
     * true si el nombre es una de las tres tools de este archivo (las que McpServidor despacha acá).
     *
     * @param  string  $name
     * @return bool
     */
    public static function maneja($name): bool
    {
        return (string) $name === self::IMPORTAR || in_array((string) $name, self::DE_ESTADO, true);
    }

    /**
     * La definición de importar_articulos_excel.
     *
     * @return array<string, mixed>
     */
    protected static function definicion_de_importar(): array
    {
        return [
            'name'         => self::IMPORTAR,
            'description'  => 'Importa un Excel (.xlsx) de artículos —la lista de un proveedor— con el MISMO importador de la pantalla: actualiza costos y precios de los artículos que ya existen y, si lo pedís, crea los nuevos. '
                . 'Escribe en el catálogo: sólo usala cuando la persona pidió importar esa lista. Se hace en segundo plano y devuelve import_id: seguilo con estado_importacion cada 1 minuto o más. '
                . 'Pasá el archivo en archivo_base64 (sólo si pesa menos de unos 180 KB: el pedido entero tiene tope) o, mejor, en url (https público; no sirven direcciones internas, ni http, ni puertos raros). Exactamente UNO de los dos. Hasta 20 MB. '
                . 'Columnas: por defecto se reconocen por el ENCABEZADO de la fila anterior a fila_inicio, así que el Excel que exporta el sistema (exportar_articulos_excel con formato "sistema") se vuelve a importar sin mapear nada, '
                . 'PERO sin las columnas de stock que son una foto del momento de exportar («Stock actual» y la cantidad de cada depósito): se ignoran para no deshacer las ventas hechas desde entonces, y la respuesta las lista en columnas_ignoradas. Para importar stock, pedilo en columnas. '
                . 'Con otro formato mandá columnas ({clave del sistema: letra o número de columna}, por ejemplo {"codigo_de_proveedor": "A", "costo": "C"}) o usar_configuracion_del_proveedor (la configuración de columnas que el sistema recuerda de ese proveedor). '
                . 'Por defecto SÓLO ACTUALIZA: crear_nuevos true crea los artículos que no encuentra. Una celda vacía no borra lo que el artículo ya tiene; con permitir_valores_en_blanco, una celda vacía VACÍA stock_minimo, min_<depósito>, descuentos, descuentos_montos, recargos y recargos_montos, y deja en 0 costo, u_individuales y medida; en nombre, descripcion y contenido no borra un texto pero deja en 0 un dato que era un número; numero, codigo_de_barras, sku y codigo_de_proveedor (identifican al artículo) nunca se vacían por MCP; precio y margen_de_ganancia se conservan; en las demás columnas la opción no cambia nada, y en iva, aplicar_iva, moneda y las columnas sí/no una celda vacía toma el valor por defecto (con o sin la opción, igual que la pantalla). La respuesta avisa en advertencias lo que no se vacía. '
                . 'Se hace una importación a la vez por negocio y hay un tope de pedidos pesados por hora por clave: si responde "Ya hay una importación en curso" o "Llegaste al tope", esperá, no reintentes en paralelo. Queda en el Historial de importaciones, con la opción de revertirla.',
            'input_schema' => [
                'type'       => 'object',
                'properties' => [
                    'archivo_base64' => [
                        'type'        => 'string',
                        'description' => 'El .xlsx en base64. Sólo para archivos chicos (menos de unos 180 KB); para más, usá url. Excluyente con url.',
                    ],
                    'url' => [
                        'type'        => 'string',
                        'description' => 'URL https pública de donde bajar el .xlsx (por ejemplo un link de descarga directa). Excluyente con archivo_base64.',
                    ],
                    'proveedor' => [
                        'type'        => 'string',
                        'description' => 'El proveedor de la lista, por su nombre. Opcional si el Excel trae el proveedor por fila; obligatorio con usar_configuracion_del_proveedor.',
                    ],
                    'crear_nuevos' => [
                        'type'        => 'boolean',
                        'description' => 'true crea los artículos que no existen; false (por defecto) sólo actualiza los que ya están.',
                    ],
                    'columnas' => [
                        'type'                 => 'object',
                        'description'          => 'Opcional. Qué columna del Excel es cada dato: {clave: letra ("A", "C") o número 1-based}. Claves habituales: codigo_de_proveedor, codigo_de_barras, nombre, costo, precio, descripcion, stock_actual (el stock se aplica sólo si lo pedís acá), categoria, marca.',
                        'additionalProperties' => ['type' => ['string', 'integer']],
                    ],
                    'usar_configuracion_del_proveedor' => [
                        'type'        => 'boolean',
                        'description' => 'true usa la configuración de columnas que el sistema recuerda de este proveedor (la de la importación con IA). Requiere proveedor.',
                    ],
                    'permitir_valores_en_blanco' => [
                        'type'        => 'array',
                        'items'       => ['type' => 'string'],
                        'description' => 'Claves de columnas (de las que están en el Excel) cuya celda vacía vacía el dato. SE VACÍAN: stock_minimo, min_<depósito> (por ejemplo "min_deposito_central"), descuentos, descuentos_montos, recargos, recargos_montos. QUEDAN EN 0: costo, u_individuales, medida. nombre, descripcion y contenido: un texto se conserva y un número queda en 0. numero, codigo_de_barras, sku y codigo_de_proveedor (identifican al artículo) nunca se vacían por MCP. precio y margen_de_ganancia se conservan; en cualquier otra columna la opción no cambia nada, y en iva, aplicar_iva, moneda y las columnas sí/no una celda vacía toma el valor por defecto (con o sin la opción, igual que la pantalla). La respuesta avisa en advertencias lo que no se vacía. Sin esto, una celda vacía se ignora.',
                    ],
                    'fila_inicio' => [
                        'type'        => 'integer',
                        'description' => 'Primera fila con datos, 1-based. Por defecto 2 (la 1 son los encabezados).',
                    ],
                    'hoja' => [
                        'type'        => 'integer',
                        'description' => 'Número de hoja del libro, 1-based. Por defecto 1.',
                    ],
                    'precios_incluyen_iva' => [
                        'type'        => 'boolean',
                        'description' => 'true si los costos del Excel ya traen el IVA adentro. Por defecto false (netos).',
                    ],
                ],
                'required'   => [],
            ],
        ];
    }
}
