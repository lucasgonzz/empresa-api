<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiMessage;
use Illuminate\Support\Facades\Log;

/**
 * La línea de progreso de una respuesta que se está generando (misión app-ia-y-memoria, 29/10/2026,
 * §4 E1.5 del plan): «Buscando las ventas…», «Revisando el stock…», «Armando el gráfico…».
 *
 * Mientras corre el loop de herramientas, antes de cada una se escribe en `ai_messages.progreso` una
 * etiqueta humana de lo que está haciendo; la app la muestra en el globo de "pensando" mientras
 * consulta el mensaje. Al terminar (listo o error) el job la vuelve a null.
 *
 * 🔴 ES UN UPDATE BARATO Y NADA MÁS: sin eventos, sin broadcast, sin tocar el resto de la fila. Y
 * nunca lanza: un progreso que no se pudo escribir no puede voltear una respuesta.
 */
class ProgresoIaHelper
{
    /** Lo que se muestra para una herramienta sin etiqueta propia. */
    const POR_DEFECTO = 'Consultando el sistema…';

    /** Techo de la columna. */
    const MAX = 120;

    const REINTENTO_CONEXION = 'Reintentando la conexión…';
    const REINTENTO_PROVEEDOR = 'Reintentando la respuesta…';
    const DETALLES_REINTENTO = [
        self::REINTENTO_CONEXION => 'Se cortó la conexión con el proveedor de IA.',
        self::REINTENTO_PROVEEDOR => 'El proveedor de IA devolvió un error temporal.',
    ];

    /**
     * Etiqueta por herramienta. Las que no están caen en las reglas por prefijo de etiqueta() y, si
     * no, en POR_DEFECTO.
     */
    const ETIQUETAS = [
        'consultar_stock_de_articulos'              => 'Revisando el stock…',
        'consultar_stock_por_deposito'              => 'Revisando el stock por depósito…',
        'consultar_faltantes'                       => 'Buscando lo que falta…',
        'consultar_historial_de_articulo'           => 'Revisando el historial del artículo…',
        'consultar_movimientos_de_stock'            => 'Revisando los movimientos del stock…',
        'consultar_actualizacion_masiva'            => 'Revisando cómo quedó la actualización masiva…',
        'consultar_equivalentes_y_vehiculos'        => 'Buscando equivalentes y vehículos…',
        // Misión asistente-diario-20261223 (AB2): los carritos abiertos de la tienda.
        'consultar_carritos_abiertos'               => 'Revisando los carritos de la tienda…',
        'exportar_ventas_excel'                     => 'Armando el Excel de ventas…',
        'exportar_pedido_de_reposicion'             => 'Armando los pedidos por proveedor…',
        'exportar_compras_excel'                    => 'Armando el Excel de compras…',
        'consultar_permisos_de_empleados'           => 'Revisando los permisos de los empleados…',
        'proponer_cambios_en_presupuesto'           => 'Armando los cambios del presupuesto…',
        // Misión asistente-diario-20261217 (B1): el pedido a un proveedor.
        'proponer_compra_con_articulos'             => 'Armando el pedido al proveedor…',
        // Misión asistente-diario-20261217 (B5): las equivalencias.
        'proponer_equivalencia'                     => 'Armando las equivalencias…',
        // Misión asistente-diario-20261218 (X1): los proveedores borrados.
        'consultar_proveedores_borrados'            => 'Buscando proveedores borrados…',
        'proponer_restaurar_proveedor'              => 'Armando la restauración…',
        'consultar_clientes'                        => 'Buscando los clientes…',
        'consultar_movimientos_de_cuenta_corriente' => 'Revisando la cuenta corriente…',
        'consultar_cuentas_corrientes'              => 'Revisando las cuentas corrientes…',
        'consultar_articulos_mas_vendidos'          => 'Buscando lo más vendido…',
        'consultar_precios_de_proveedores'          => 'Comparando precios de proveedores…',
        'consultar_ofertas_activas'                 => 'Revisando las ofertas…',
        'consultar_actividad_de_un_cliente'         => 'Mirando la actividad del cliente…',
        'consultar_interesados_en_un_articulo'      => 'Buscando interesados…',
        'consultar_ventas_impagas_de_un_cliente'    => 'Buscando lo que debe…',
        'consultar_ventas_sin_cobrar'               => 'Buscando las ventas sin cobrar…',
        'consultar_quien_compro_un_articulo'        => 'Buscando quién lo compró…',
        'consultar_compras_de_un_articulo'          => 'Buscando las compras…',
        'consultar_compras_a_un_proveedor'          => 'Buscando las compras al proveedor…',
        'consultar_proveedores'                     => 'Buscando los proveedores…',
        'consultar_resumen_de_ventas'               => 'Buscando las ventas…',
        // Misión asistente-diario-20261116 (30/10 #11): el cruce de compras con ventas y stock.
        'consultar_rendimiento_de_compras'          => 'Cruzando compras, ventas y stock…',
        // Misión asistente-diario-20261117 (parte B, A2): lo que el asistente ejecutó de verdad.
        'consultar_lo_que_hizo_el_asistente'        => 'Revisando lo que hice…',
        'consultar_reporte_contable'                => 'Armando el reporte…',
        'consultar_datos'                           => 'Consultando los datos…',
        'resumir_datos'                             => 'Haciendo las cuentas…',
        'que_puedo_consultar'                       => 'Viendo qué puedo consultar…',
        'mostrar_imagenes_de_articulos'             => 'Buscando las fotos…',
        'buscar_producto_por_codigo_de_barras'      => 'Buscando el código en internet…',
        'consultar_link_de_pdf'                     => 'Preparando el PDF…',
        'consultar_escaneo_de_factura'              => 'Revisando la factura…',
        'consultar_tareas'                          => 'Revisando las tareas…',
        'mostrar_grafico'                           => 'Armando el gráfico…',
        'mostrar_tabla'                             => 'Armando la tabla…',
        'pedir_imagen'                              => 'Pidiendo la imagen…',
        'leer_contexto'                             => 'Repasando lo que sé del negocio…',
        'guardar_en_contexto'                       => 'Anotándolo…',
        'conocimiento_del_negocio'                  => 'Repasando lo que sé de tu negocio…',
        'confirmar_carga_pendiente'                 => 'Registrando…',
        'cancelar_carga_pendiente'                  => 'Cancelando…',
        // Misión agente-mejoras-uso-real (29/10/2026, §4 E3): el Excel y el pedido a soporte.
        'exportar_excel'                            => 'Armando el Excel…',
        'pedir_ayuda_a_soporte'                     => 'Escribiéndole a soporte…',
        // Misión agente-memoria-y-sin-techo (30/10/2026, ronda de arreglos R7): las conversaciones anteriores.
        'buscar_conversaciones_anteriores'          => 'Buscando en conversaciones anteriores…',
        'leer_conversacion_anterior'                => 'Leyendo una conversación anterior…',
        // Misión agente-mejoras-diario-30-10 (B2, 31/10/2026): el texto de la promo para que la persona lo reenvíe.
        'armar_texto_de_promocion'                  => 'Armando el texto de la promo…',
        // Misión asistente-diario-20261119 (rama C, A4 y M3): el renombre masivo y la foto a medida.
        'proponer_renombre_masivo'                  => 'Armando el renombre…',
        'ajustar_foto_a_medida'                     => 'Ajustando la foto…',
        // Misión agente-borrado-masivo (19/12/2026): el borrado masivo de artículos.
        'proponer_borrado_masivo_de_articulos'      => 'Armando el borrado…',
        // Misión asistente-diario-20261121 (M1): destacar un artículo en la tienda.
        'proponer_destacado_articulo'               => 'Armando el destacado…',
        // Misión asistente-diario-20261216 (tanda T1, S1): el stock de todo el inventario desde una planilla.
        'proponer_ajuste_de_stock_por_planilla'     => 'Leyendo la planilla…',
        // Misión meta-conexion-clientes (10/12/2026): publicar en redes, historial y rendimiento de anuncios.
        'proponer_publicacion_en_redes'             => 'Armando la publicación…',
        'consultar_publicaciones_en_redes'          => 'Mirando las publicaciones…',
        'consultar_rendimiento_de_anuncios'         => 'Mirando cómo vienen los anuncios…',
    ];

    /**
     * La etiqueta de una herramienta.
     *
     * @param  string  $tool_name
     * @return string
     */
    public static function etiqueta($tool_name): string
    {
        $tool_name = (string) $tool_name;

        if (isset(self::ETIQUETAS[$tool_name])) {

            return self::ETIQUETAS[$tool_name];
        }

        if (strpos($tool_name, 'proponer_') === 0) {

            return 'Preparando la carga…';
        }

        return self::POR_DEFECTO;
    }

    /**
     * Escribe la etiqueta de la herramienta en el mensaje que se está generando.
     *
     * @param  \App\Models\AiMessage|null  $assistant_message
     * @param  string  $tool_name
     * @return void
     */
    public static function marcar($assistant_message, $tool_name)
    {
        self::escribir($assistant_message, mb_substr(self::etiqueta($tool_name), 0, self::MAX));
    }

    /**
     * Vuelve el progreso a null (lo llama el job al terminar, también en error).
     *
     * @param  \App\Models\AiMessage|null  $assistant_message
     * @return void
     */
    public static function limpiar($assistant_message)
    {
        self::escribir($assistant_message, null);
    }

    /** Muestra el reintento mientras dura la llamada, sin cambiar su resultado ni sus excepciones. */
    public static function durante_reintento(AiMessage $message, string $etiqueta, callable $reintentar)
    {
        if ($message->canal !== AiMessage::CANAL_SISTEMA) {
            return $reintentar();
        }

        $anterior = $message->progreso;
        self::escribir($message, $etiqueta);

        try {
            return $reintentar();
        } finally {
            self::escribir($message, $anterior);
        }
    }

    /**
     * El UPDATE de la columna, y el mismo valor en el modelo en memoria como ORIGINAL (para que un
     * save() posterior del job con `progreso = null` sí lo escriba, y uno que no lo toca no lo pise).
     *
     * @param  \App\Models\AiMessage|null  $assistant_message
     * @param  string|null  $valor
     * @return void
     */
    protected static function escribir($assistant_message, $valor)
    {
        if (!($assistant_message instanceof AiMessage) || (int) $assistant_message->id <= 0) {

            return;
        }

        /* Sin la migración no hay dónde escribirlo (y es el camino del chat del sistema y de WhatsApp). */
        if (!ColumnasDeLaAppIaHelper::hay_columna('ai_messages', 'progreso')) {

            return;
        }

        try {

            AiMessage::where('id', (int) $assistant_message->id)
                ->where('estado', 'pendiente')
                ->update(['progreso' => $valor]);

            $assistant_message->progreso = $valor;
            $assistant_message->syncOriginalAttribute('progreso');

        } catch (\Throwable $e) {

            Log::info('ProgresoIaHelper: no se pudo escribir el progreso -- ' . $e->getMessage());
        }
    }
}
