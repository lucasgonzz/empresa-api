<?php

namespace App\Services\AsistenteIa\Mcp;

use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use App\Services\AsistenteIa\HerramientasDeContexto;

/**
 * El registro de tools del servidor MCP (misión asistente-mcp, 22/9/2026): las mismas herramientas
 * que usa el asistente de la casa, traducidas a la forma que pide el protocolo.
 *
 * 🔴 NO SE ESCRIBE NINGUNA TOOL ACÁ. La lista sale de las dos puntas que ya existen —
 * AsistenteIaService::herramientas_de_lectura() (las consultas) y HerramientasDeCarga::definiciones(true)
 * (las cargas, con las del canal sin botones: confirmar_ y cancelar_carga_pendiente)— y lo único
 * que hace este helper es cambiar `input_schema` por `inputSchema`, sumar `title` y `annotations`,
 * y sacar `proponer_compra_con_factura`, que necesita las fotos que llegan por WhatsApp y acá no
 * hay ninguna. Una tool que se sume a cualquiera de las dos listas entra al MCP sola: si otra misión
 * agrega cuatro al final de HerramientasDeCarga, tools/list las gana en ese momento sin tocar nada.
 *
 * 🔴 NO REORDENA NADA. El orden de las dos listas es parte del caché de prompt del loop interno
 * (ver AsistenteIaService::build_tools()), y acá se respeta el mismo para que el test que compara
 * tools/list contra nombres_de_lectura() + nombres(true) sea una igualdad y no un "contiene".
 *
 * Las `annotations` son pistas para el cliente MCP (la spec las declara no confiables para
 * seguridad, son para la interfaz: qué pedir confirmar, qué marcar como lectura): `readOnlyHint`
 * para lo que solo consulta, `destructiveHint` para lo que borra o reescribe de a muchos, y
 * `openWorldHint: false` en todas salvo las de SALEN_A_INTERNET (desde el 24/9/2026, la búsqueda
 * por código de barras), que son las únicas que salen del negocio de este dueño.
 */
class McpHerramientasHelper
{
    /**
     * Las tools de HerramientasDeCarga::definiciones(true) que el MCP NO declara, con el motivo:
     * proponer_compra_con_factura arma la compra con las fotos que el dueño mandó por WhatsApp en
     * esa conversación; un cliente MCP no manda fotos, así que solo podría contestar "no tengo
     * ninguna foto".
     *
     * 🔴 Y LOS TRES ENVÍOS A CLIENTES (misión asistente-envios-a-clientes, corrección 3 del chequeo del
     * 16/10/2026): proponer_envio_de_comprobante, proponer_recordatorios_de_cobro y
     * proponer_promocion_por_whatsapp. Un agente externo autónomo podría proponer y confirmar 250
     * WhatsApps a clientes reales sin que una persona lea la tarjeta: eso lo manda una persona, desde
     * el sistema o por WhatsApp. Como cinturón, ConfirmacionPorTextoIaHelper::rechazo() tampoco confirma
     * un envío propuesto por MCP.
     *
     * 🔴 Y EL PEDIDO A SOPORTE (misión agente-mejoras-uso-real, 29/10/2026): pedir_ayuda_a_soporte le
     * escribe al chat de soporte de ComercioCity en nombre de la persona, sin tarjeta. Desde el sistema o
     * por WhatsApp lo pide la persona misma; un agente externo no tiene por qué abrirle pedidos a soporte
     * en nombre del dueño.
     */
    const EXCLUIDAS = [
        'proponer_compra_con_factura',
        'proponer_envio_de_comprobante',
        'proponer_recordatorios_de_cobro',
        'proponer_promocion_por_whatsapp',
        'pedir_ayuda_a_soporte',
        /*
         * Misión asistente-diario-20261119 (rama C, M3): la foto a medida trabaja sobre una foto que la
         * persona mandó en la conversación (WhatsApp o la app). Por MCP no hay fotos de la conversación:
         * solo podría contestar "no encontré esa foto".
         */
        'ajustar_foto_a_medida',
        /*
         * Misión asistente-diario-20261213 (M4, M5 y M6): mismo motivo, trabajan sobre fotos de la conversación
         * (por MCP no hay) y dejan un link con token del cliente.
         */
        'mostrar_foto_de_la_conversacion',
        'recortar_foto',
        'poner_marca_de_agua',
        /*
         * Misión asistente-diario-20261216 (tanda T1, S1): el stock desde una planilla trabaja sobre un adjunto de la charla (la planilla que la
         * persona mandó desde el sistema o la app); por MCP no hay adjuntos y sólo podría contestar «no tengo ninguna planilla».
         */
        'proponer_ajuste_de_stock_por_planilla',
    ];

    /** Prefijos de las tools que solo leen: van con readOnlyHint = true. */
    const PREFIJOS_DE_LECTURA = ['consultar_', 'que_puedo_', 'resumir_', 'mostrar_', 'contar_'];

    /**
     * Las de lectura cuyo nombre no empieza con un prefijo de lectura: readOnlyHint = true.
     *
     * La búsqueda por código de barras (misión asistente-fotos-barras-y-compras, 24/9/2026) no toca
     * nada del negocio: devuelve datos y, como mucho, deja guardada una foto candidata que nadie usa
     * hasta que se confirme un alta. Va por nombre y no sumando `buscar_` a los prefijos a propósito:
     * un prefijo marcaría como lectura a cualquier `buscar_` que venga después, lea o no.
     */
    const LECTURAS_POR_NOMBRE = [
        'buscar_producto_por_codigo_de_barras',
        // Misión app-ia-y-memoria (E2): abrir un archivo de la memoria del negocio no escribe nada.
        'leer_contexto',
        /*
         * Misión agente-mejoras-diario-30-10 (B2, 31/10/2026): armar el texto de una promo para que la persona lo
         * reenvíe ella no manda nada ni escribe en el negocio (no crea tarjeta): devuelve un texto con links.
         */
        'armar_texto_de_promocion',
        // Misión mcp-listas-excel (10/12/2026): preguntar cómo va una exportación o una importación no escribe nada.
        'estado_exportacion',
        'estado_importacion',
    ];

    /**
     * Las tools que salen a internet: openWorldHint = true. La búsqueda por código de barras
     * (misión asistente-fotos-barras-y-compras, 24/9/2026) consulta Open Food Facts y la búsqueda
     * web de Anthropic: es la única que no se queda adentro del negocio del dueño.
     */
    const SALEN_A_INTERNET = [
        'buscar_producto_por_codigo_de_barras',
        // Misión mcp-listas-excel: baja el Excel de la URL https pública que le pasan (con la guarda SSRF).
        'importar_articulos_excel',
    ];

    /**
     * Las tools que borran o reescriben de a muchos: destructiveHint = true. Un nombre que todavía
     * no exista en las listas (proponer_borrado_por_pantalla lo suma otra misión) no molesta: la
     * pista se aplica solo a las que están.
     */
    const DESTRUCTIVAS = [
        'proponer_baja',
        'proponer_actualizacion_masiva',
        'proponer_unificar_bancos_de_cheques',
        'proponer_borrado_por_pantalla',
        // Misión asistente-diario-20261119 (rama C, A4): reescribe el nombre de muchos artículos.
        'proponer_renombre_masivo',
        // Misión agente-borrado-masivo (19/12/2026): borra de a muchos artículos (van a la Papelera).
        'proponer_borrado_masivo_de_articulos',
        // Misión mcp-listas-excel (10/12/2026): reescribe de a muchos los artículos de una lista de proveedor.
        'importar_articulos_excel',
    ];

    /**
     * Las definiciones en la forma MCP, en el orden de origen: lectura primero, carga después.
     *
     * @param  bool  $puede_importar  true si la clave tiene el permiso «Puede importar Excel»: suma `importar_articulos_excel`
     *                                como ÚLTIMA tool. Sin permiso la lista es un prefijo exacto de la que lo tiene.
     * @return array<int, array<string, mixed>>
     */
    public static function definiciones($puede_importar = false): array
    {
        $definiciones = [];

        foreach (self::definiciones_de_origen($puede_importar) as $definicion) {

            $definiciones[] = self::traducir($definicion);
        }

        return $definiciones;
    }

    /**
     * Los nombres de las tools que declara el MCP, en el mismo orden que definiciones().
     *
     * @param  bool  $puede_importar  Ver definiciones().
     * @return array<int, string>
     */
    public static function nombres($puede_importar = false): array
    {
        return array_column(self::definiciones_de_origen($puede_importar), 'name');
    }

    /**
     * true si el MCP declara esa tool. Es lo que tools/call mira ANTES de despachar: una tool que
     * existe en HerramientasDeCarga pero está en EXCLUIDAS tampoco se puede llamar.
     *
     * @param  string  $name
     * @param  bool  $puede_importar  Ver definiciones().
     * @return bool
     */
    public static function existe($name, $puede_importar = false): bool
    {
        return in_array((string) $name, self::nombres($puede_importar), true);
    }

    /**
     * Las definiciones tal como viven en el asistente (forma de la API de Anthropic), ya filtradas
     * por EXCLUIDAS y sin reordenar.
     *
     * Misión app-ia-y-memoria (E2, 29/10/2026): al final, las dos de la memoria del negocio
     * (HerramientasDeContexto), en el mismo orden que el loop interno: lectura, carga, memoria. El
     * servidor MCP vive detrás de `check_extencion_empresa:agentes_ia`, así que acá van siempre.
     *
     * Misión mcp-listas-excel (10/12/2026): AL FINAL de todo, las de Excel que son sólo del MCP (McpHerramientasDeExcel):
     * estado_exportacion y estado_importacion para cualquier clave e importar_articulos_excel sólo si la clave tiene el permiso.
     *
     * @param  bool  $puede_importar
     * @return array<int, array<string, mixed>>
     */
    protected static function definiciones_de_origen($puede_importar = false): array
    {
        $servicio = new AsistenteIaService();

        $definiciones = $servicio->herramientas_de_lectura();

        foreach (HerramientasDeCarga::definiciones(true) as $definicion) {

            if (in_array((string) $definicion['name'], self::EXCLUIDAS, true)) {

                continue;
            }

            $definiciones[] = $definicion;
        }

        foreach (HerramientasDeContexto::definiciones() as $definicion) {

            $definiciones[] = $definicion;
        }

        foreach (McpHerramientasDeExcel::definiciones($puede_importar) as $definicion) {

            $definiciones[] = $definicion;
        }

        return $definiciones;
    }

    /**
     * Una definición de la API de Anthropic → una tool MCP.
     *
     * @param  array<string, mixed>  $definicion  {name, description, input_schema}
     * @return array<string, mixed>  {name, title, description, inputSchema, annotations}
     */
    protected static function traducir(array $definicion): array
    {
        $name = (string) $definicion['name'];

        $input_schema = isset($definicion['input_schema']) && is_array($definicion['input_schema'])
            ? $definicion['input_schema']
            : ['type' => 'object'];

        return [
            'name'        => $name,
            'title'       => self::titulo($name),
            'description' => (string) ($definicion['description'] ?? ''),
            'inputSchema' => self::con_properties_como_objeto($input_schema),
            'annotations' => [
                'readOnlyHint'    => self::es_de_lectura($name),
                'destructiveHint' => in_array($name, self::DESTRUCTIVAS, true),
                'openWorldHint'   => in_array($name, self::SALEN_A_INTERNET, true),
            ],
        ];
    }

    /**
     * "consultar_stock_de_articulos" → "Consultar stock de articulos": el name con espacios y la
     * primera en mayúscula, que es lo que un cliente MCP muestra en su lista.
     *
     * @param  string  $name
     * @return string
     */
    protected static function titulo($name): string
    {
        return ucfirst(str_replace('_', ' ', (string) $name));
    }

    /**
     * true si el nombre empieza con alguno de los prefijos de lectura.
     *
     * @param  string  $name
     * @return bool
     */
    protected static function es_de_lectura($name): bool
    {
        if (in_array((string) $name, self::LECTURAS_POR_NOMBRE, true)) {

            return true;
        }

        foreach (self::PREFIJOS_DE_LECTURA as $prefijo) {

            if (strpos((string) $name, $prefijo) === 0) {

                return true;
            }
        }

        return false;
    }

    /**
     * 🔴 `properties` vacío tiene que viajar como `{}` y nunca como `[]`. En JSON Schema
     * `properties` es SIEMPRE un objeto, y json_encode de un array PHP vacío da `[]`: un cliente
     * MCP que valide el esquema (Claude Desktop lo hace) rechaza la tool entera. Es el mismo
     * cuidado que AsistenteIaService::normalize_assistant_content_for_api() tiene con `input:{}`.
     *
     * Se recorre en profundidad y no solo el nivel de arriba porque un argumento de tipo object sin
     * campos declarados tiene el mismo problema un nivel más abajo. Solo se toca la clave
     * `properties`: `required` vacío es una lista y está bien como `[]`.
     *
     * @param  array<string, mixed>  $esquema
     * @return array<string, mixed>
     */
    protected static function con_properties_como_objeto(array $esquema): array
    {
        foreach ($esquema as $clave => $valor) {

            if ($clave === 'properties' && is_array($valor) && count($valor) === 0) {

                $esquema[$clave] = new \stdClass();

                continue;
            }

            if (is_array($valor)) {

                $esquema[$clave] = self::con_properties_como_objeto($valor);
            }
        }

        return $esquema;
    }
}
