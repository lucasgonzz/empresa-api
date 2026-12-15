<?php

namespace App\Services\AsistenteIa;

use App\Http\Controllers\Helpers\asistente_ia\BloquesIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\PedidosDeImagenIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaFotoArticuloIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;

/**
 * Las herramientas que el agente tiene SOLO en la app «ComercioCity IA» (misión app-ia-y-memoria,
 * 29/10/2026, §4 E1.6 del plan): mostrar_grafico, mostrar_tabla y pedir_imagen.
 *
 * Las tres dejan un BLOQUE en la respuesta (`ai_messages.bloques`), que la app dibuja debajo del texto.
 * En WhatsApp no hay dónde dibujar un gráfico y la pantalla del sistema todavía no los pinta, así que
 * ahí no se declaran ni se despachan (AsistenteIaService::build_tools() y execute_tool_calls() miran el
 * canal del mensaje).
 *
 * Mismo molde que HerramientasDeCarga: definición y despacho en un solo lugar, en orden fijo (las tools
 * son el prefijo del caché de prompt). El servicio junta los bloques que devuelve ejecutar() y el job
 * los guarda con el mensaje, igual que las menciones y los adjuntos.
 */
class HerramientasDeLaApp
{
    const MOSTRAR_GRAFICO = 'mostrar_grafico';

    const MOSTRAR_TABLA = 'mostrar_tabla';

    const PEDIR_IMAGEN = 'pedir_imagen';

    const PROPONER_PUBLICAR_IMAGEN = 'proponer_publicar_imagen';

    /**
     * Las definiciones para la API, en orden fijo.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function definiciones($con_acciones = false): array
    {
        $herramientas = [
            [
                'name'         => self::MOSTRAR_GRAFICO,
                'description'  => 'Muestra un GRÁFICO debajo de tu respuesta en la app. Usalo cuando un gráfico se entiende mejor que los números sueltos: '
                    . 'una evolución en el tiempo (lineas o area), una comparación entre varios (barras, barras_horizontales si los nombres son largos, barras_apiladas para partes que suman), '
                    . 'la participación de cada parte en un total (torta o dona, una sola serie y hasta 8 porciones), o la relación entre dos medidas (dispersion, con puntos [x, y]). '
                    . 'Los números salen SIEMPRE de las herramientas de consulta: primero consultás, después graficás. Los datos van como NÚMEROS sin formato (1234.5, no "$ 1.234,50"); un porcentaje va en puntos (15 = 15 %, no 0.15) con eje_y.formato porcentaje, '
                    . 'un dato por categoría y en el mismo orden (null si falta uno). Hasta 8 series y 500 datos por serie. Si te contesta un error, corregí lo que dice y volvé a llamarla. '
                    . 'Después de mostrarlo, comentá en el texto lo importante en una o dos oraciones; no repitas todos los números.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'tipo'       => [
                            'type' => 'string',
                            'enum' => BloquesIaHelper::TIPOS_DE_GRAFICO,
                        ],
                        'titulo'     => ['type' => 'string', 'description' => 'Título corto (hasta 120 caracteres).'],
                        'subtitulo'  => ['type' => 'string', 'description' => 'Opcional: el período o la aclaración (hasta 200).'],
                        'categorias' => [
                            'type'        => 'array',
                            'items'       => ['type' => 'string'],
                            'description' => 'El eje X (días, meses, artículos) o las etiquetas de cada porción de la torta. No va en dispersion.',
                        ],
                        'series'     => [
                            'type'  => 'array',
                            'items' => [
                                'type'       => 'object',
                                'properties' => [
                                    'nombre' => ['type' => 'string', 'description' => 'Qué mide la serie (hasta 60).'],
                                    'datos'  => [
                                        'type'        => 'array',
                                        'items'       => ['type' => 'number'],
                                        'description' => 'Un número por categoría, en el mismo orden (null donde no hay dato).',
                                    ],
                                    'puntos' => [
                                        'type'        => 'array',
                                        'items'       => ['type' => 'array', 'items' => ['type' => 'number']],
                                        'description' => 'Solo en dispersion: [[x, y], …].',
                                    ],
                                ],
                                'required'   => ['nombre'],
                            ],
                        ],
                        'eje_x'      => [
                            'type'       => 'object',
                            'properties' => ['titulo' => ['type' => 'string']],
                        ],
                        'eje_y'      => [
                            'type'       => 'object',
                            'properties' => [
                                'titulo'  => ['type' => 'string'],
                                'formato' => ['type' => 'string', 'enum' => BloquesIaHelper::FORMATOS_DE_EJE],
                            ],
                        ],
                        'moneda'     => ['type' => 'string', 'enum' => BloquesIaHelper::MONEDAS, 'description' => 'Con eje_y.formato = moneda: ARS (por defecto) o USD.'],
                    ],
                    'required'   => ['tipo', 'titulo', 'series'],
                ],
            ],
            [
                'name'         => self::MOSTRAR_TABLA,
                'description'  => 'Muestra una TABLA debajo de tu respuesta en la app, con scroll y un botón para bajarla a Excel. Usala cuando la persona va a querer ver fila por fila '
                    . '(un listado de clientes con su deuda, los artículos a reponer, las ventas de un día). Nunca armes una tabla en el texto con | o guiones: para eso está esta herramienta. '
                    . 'Cada columna tiene una clave corta (letras, números o _), su etiqueta y su formato (texto, numero, moneda, porcentaje o fecha). Cada fila es un objeto con esas claves; '
                    . 'en las columnas numéricas el valor va como NÚMERO sin formato; en una columna porcentaje, en puntos (15 = 15 %, no 0.15). Hasta 12 columnas y 300 filas. Los datos salen de las herramientas de consulta. '
                    . 'Después, en el texto, contá lo importante en una o dos oraciones.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'titulo'   => ['type' => 'string', 'description' => 'Título corto (hasta 120 caracteres).'],
                        'columnas' => [
                            'type'  => 'array',
                            'items' => [
                                'type'       => 'object',
                                'properties' => [
                                    'clave'    => ['type' => 'string'],
                                    'etiqueta' => ['type' => 'string'],
                                    'formato'  => ['type' => 'string', 'enum' => BloquesIaHelper::FORMATOS_DE_COLUMNA],
                                ],
                                'required'   => ['clave', 'etiqueta'],
                            ],
                        ],
                        'filas'    => [
                            'type'  => 'array',
                            'items' => ['type' => 'object'],
                        ],
                    ],
                    'required'   => ['titulo', 'columnas', 'filas'],
                ],
            ],
            [
                'name'         => self::PEDIR_IMAGEN,
                'description'  => 'Pide que se GENERE una imagen nueva (una placa para redes, un cartel para el local, una foto de producto ilustrativa, el fondo de una promo). '
                    . 'Usala solo cuando la persona pide una imagen. Escribí el prompt en español, detallado: qué se ve, el texto que tiene que llevar escrito (entre comillas y tal cual), '
                    . 'los colores, el estilo y para qué es. Si es para el negocio, usá su nombre. La imagen aparece sola en este mismo mensaje cuando esté lista: '
                    . 'después de llamarla decí en una línea «la pedí; aparece acá cuando esté lista», sin prometer tiempos ni decir que ya está; si la respuesta dice que no se pudo, contalo tal cual. '
                    . 'Pedir una imagen NO autoriza a preparar promociones, envíos ni mensajes a clientes: si te parece útil, ofrecelo en una línea y no armes la tarjeta hasta que la persona lo pida. '
                    . 'Para editar una foto adjunta usá su imagen_id. Para generar otra imagen de un artículo basándote en su foto actual, usá su articulo_id real. '
                    . 'Para un lote, consultá primero los filtros del catálogo, identificá cada artículo y pedí una imagen por artículo. Si hay más de tres, proponé revisar hasta tres muestras antes de seguir. '
                    . 'Si el dueño pidió usar la cantidad de la presentación de cada artículo, mandá usar_presentacion. '
                    . 'Si pide usar el logo del negocio («agarrá el logo de la tienda»), mandá usar_logo en true. '
                    . 'No publiques la imagen en el mismo turno: primero mostrá la vista previa y esperá que el dueño te pida agregarla o ponerla como principal.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'prompt' => ['type' => 'string', 'description' => 'La descripción completa de la imagen (hasta 4000 caracteres).'],
                        'tamano' => [
                            'type'        => 'string',
                            'enum'        => BloquesIaHelper::TAMANOS,
                            'description' => 'cuadrada (posteo de Instagram), vertical (historia o estado de WhatsApp) u horizontal (portada, banner).',
                        ],
                        'estilo' => ['type' => 'string', 'description' => 'Opcional: fotografía, ilustración, minimalista, etc. (hasta 200).'],
                        'imagen_id' => ['type' => 'integer', 'description' => 'Foto que mandó el dueño en esta conversación. Excluye articulo_id.'],
                        'articulo_id' => ['type' => 'integer', 'description' => 'ID real del artículo del negocio cuya foto principal se usa como referencia. Excluye imagen_id.'],
                        'usar_presentacion' => ['type' => 'boolean', 'description' => 'Con articulo_id, agregá la cantidad del pack registrada en el artículo. Usalo si el dueño pidió esa cantidad y no indicó un número.'],
                        // Misión asistente-diario-20261215 (U6, R7): AL FINAL, por el prefijo del caché.
                        'usar_logo' => ['type' => 'boolean', 'description' => 'true para usar de referencia el LOGO del negocio (el de la tienda online o, si no hay, el de la empresa): "agarrá el logo de la tienda", "poné nuestro logo". false si pide un logo nuevo o sin el cargado. Excluye imagen_id y articulo_id. Si el mensaje nombra el logo y no mandás esta clave, no se genera nada: la respuesta te pide que elijas.'],
                    ],
                    'required'   => ['prompt', 'tamano'],
                ],
            ],
        ];

        if ($con_acciones) {
            $herramientas[] = [
                'name' => self::PROPONER_PUBLICAR_IMAGEN,
                'description' => 'Prepara una tarjeta para que el dueño confirme publicar una imagen generada. '
                    . 'Usala solamente después de mostrar la imagen lista y cuando la persona pidió aplicarla. '
                    . 'La imagen queda asociada al artículo para el que se generó.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'pedido_imagen_uuid' => ['type' => 'string', 'description' => 'UUID de la imagen lista en esta conversación.'],
                        'como_principal' => ['type' => 'boolean', 'description' => 'True la pone como principal y conserva la anterior. False la agrega a la galería.'],
                        'articulo_id' => ['type' => 'integer', 'description' => 'Opcional. ID del artículo para el que se generó la imagen.'],
                        // Misión asistente-mejoras-4-dias (revisión de P6, 16/11/2026), al final por el prefijo del caché.
                        'reemplazar_fotos' => ['type' => 'boolean', 'description' => 'True si la persona pidió REEMPLAZAR las fotos del artículo por esta: queda como principal y las que tiene hoy se sacan al confirmar (también de la tienda).'],
                    ],
                    'required' => ['pedido_imagen_uuid'],
                ],
            ];
        }

        return $herramientas;
    }

    /**
     * pedir_imagen para WhatsApp (misión asistente-truvari-pedidos-fallidos, C1, 13/11/2026): la misma
     * herramienta y el mismo esquema que en la app, con la descripción del canal. Ahí la imagen no aparece en
     * el mensaje: vuelve después como un aviso por el mismo chat, con el link (ImagenPorWhatsappIaHelper). La
     * suma AsistenteIaService::build_tools() solo cuando ImagenPorWhatsappIaHelper::disponible().
     *
     * @return array<string, mixed>
     */
    public static function definicion_de_pedir_imagen_por_whatsapp(): array
    {
        $definicion = null;

        foreach (self::definiciones(false) as $candidata) {
            if ($candidata['name'] === self::PEDIR_IMAGEN) {
                $definicion = $candidata;
            }
        }

        $definicion['description'] = 'Pide que se GENERE una imagen nueva (una placa para redes, un cartel para el local, una foto de producto ilustrativa, el fondo de una promo, '
            . 'la foto de una caja de 6 botellas de un vino). Usala cuando la persona pide una imagen: no la mandes a otra app ni digas que no se puede. '
            . 'Escribí el prompt en español, detallado: qué se ve, el texto que tiene que llevar escrito (entre comillas y tal cual), los colores, el estilo y para qué es. '
            . 'Si es para el negocio, usá su nombre. Por WhatsApp la imagen NO aparece en este mensaje: cuando esté lista le llega a la persona en otro mensaje por este mismo chat, con el link para verla. '
            . 'Después de llamarla decí en una línea «la pedí; te la mando por acá cuando esté lista», sin prometer tiempos ni decir que ya está; si la respuesta dice que no se pudo, contalo tal cual. '
            . 'Pedir una imagen NO autoriza a preparar promociones, envíos ni mensajes a clientes: si te parece útil, ofrecelo en una línea y no lo armes hasta que la persona lo pida. '
            . 'Para editar una foto que la persona mandó por acá usá su imagen_id. Para generar otra imagen de un artículo basándote en su foto actual, usá su articulo_id real (buscalo antes por nombre o código). '
            . 'Si la persona pidió la cantidad de la presentación del artículo («una caja de 6») y no dio otro número, mandá usar_presentacion. '
            . 'Si pide usar el logo del negocio («agarrá el logo de la tienda»), mandá usar_logo en true. '
            . 'Por acá no se publica la imagen en el artículo: si la quiere en la ficha, decile que la cargue desde el sistema o desde la app ComercioCity IA.';

        return $definicion;
    }

    /**
     * Los nombres de las herramientas de la app.
     *
     * @return array<int, string>
     */
    public static function nombres(): array
    {
        return [self::MOSTRAR_GRAFICO, self::MOSTRAR_TABLA, self::PEDIR_IMAGEN, self::PROPONER_PUBLICAR_IMAGEN];
    }

    /**
     * true si la herramienta es de la app.
     *
     * @param  string  $tool_name
     * @return bool
     */
    public static function maneja($tool_name): bool
    {
        return in_array((string) $tool_name, self::nombres(), true);
    }

    /**
     * Ejecuta una herramienta de la app. Devuelve `['content' => string, 'is_error' => bool,
     * 'bloque' => array|null, 'pedido_id' => int|null]`: el servicio suma el bloque a la respuesta y el
     * job despacha el envío del pedido de imagen después de guardar el mensaje.
     *
     * @param  string  $tool_name
     * @param  array  $input
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage|null  $assistant_message
     * @param  int  $bloques_ya_puestos  Cuántos bloques lleva ya esta respuesta (techo: MAX_BLOQUES).
     * @return array{content: string, is_error: bool, bloque: array|null, pedido_id: int|null}
     */
    public static function ejecutar($tool_name, array $input, AiConversation $conversation, $assistant_message, $bloques_ya_puestos): array
    {
        if ($tool_name === self::PROPONER_PUBLICAR_IMAGEN) {
            if (!($assistant_message instanceof AiMessage) || !$assistant_message->es_de_la_app() || !$assistant_message->acciones_habilitadas) {
                return self::resultado('No están habilitadas las acciones para publicar imágenes en esta conversación.', true);
            }

            $contexto = ContextoDeCargaIa::de_la_conversacion($conversation);
            $respuesta = PropuestaFotoArticuloIaHelper::proponer_generada($contexto, $assistant_message, $input);

            return ['content' => self::json($respuesta), 'is_error' => false, 'bloque' => null, 'pedido_id' => null];
        }

        if ((int) $bloques_ya_puestos >= BloquesIaHelper::MAX_BLOQUES) {

            return self::resultado(
                'Ya pusiste ' . BloquesIaHelper::MAX_BLOQUES . ' gráficos, tablas o imágenes en esta respuesta, que es el máximo. Seguí con el texto.',
                true
            );
        }

        if ($tool_name === self::PEDIR_IMAGEN) {

            $pedido = PedidosDeImagenIaHelper::pedir((int) $conversation->user_id, $assistant_message, $input);

            return [
                'content'   => self::json(['resultado' => $pedido['texto']]),
                'is_error'  => (bool) $pedido['es_error'],
                'bloque'    => $pedido['bloque'],
                'pedido_id' => is_null($pedido['pedido']) ? null : (int) $pedido['pedido']->id,
            ];
        }

        $validado = $tool_name === self::MOSTRAR_TABLA
            ? BloquesIaHelper::tabla($input)
            : BloquesIaHelper::grafico($input);

        if (is_null($validado['bloque'])) {

            return self::resultado('No se pudo mostrar: ' . $validado['error'] . '. Corregilo y volvé a llamar.', true);
        }

        $que = $tool_name === self::MOSTRAR_TABLA ? 'La tabla' : 'El gráfico';

        return [
            'content'   => self::json(['resultado' => $que . ' se muestra debajo de tu texto. No repitas todos los números: comentá lo importante.']),
            'is_error'  => false,
            'bloque'    => $validado['bloque'],
            'pedido_id' => null,
        ];
    }

    /**
     * @param  string  $texto
     * @param  bool  $es_error
     * @return array{content: string, is_error: bool, bloque: null, pedido_id: null}
     */
    protected static function resultado($texto, $es_error): array
    {
        return [
            'content'   => self::json(['resultado' => $texto]),
            'is_error'  => (bool) $es_error,
            'bloque'    => null,
            'pedido_id' => null,
        ];
    }

    /**
     * @param  array  $datos
     * @return string
     */
    protected static function json(array $datos): string
    {
        return json_encode($datos, JSON_UNESCAPED_UNICODE) ?: '{}';
    }
}
