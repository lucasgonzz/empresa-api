<?php

namespace App\Services\AsistenteIa;

use App\Http\Controllers\Helpers\AgentesIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaGastoMetaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaListaDeClientesMetaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaVideoMetaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaPublicacionMetaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use App\Services\Meta\MetaAnunciosService;
use App\Services\Meta\MetaConexionService;
use App\Services\Meta\MetaEmbudoService;
use App\Services\Meta\MetaMetricasService;
use App\Services\Meta\MetaPublicacionService;
use App\Services\Meta\MetaPublicosService;
use App\Services\Meta\MetaRendimientoService;
use App\Services\Meta\MetaSegmentacionService;
use App\Http\Controllers\Helpers\MetaVideoHelper;
use App\Services\Meta\MetaVideosService;

/**
 * Las cuatro herramientas con las que el asistente trabaja con la cuenta de Meta del dueño (misión
 * meta-conexion-clientes, 10/12/2026): publicar o programar un posteo en Facebook e Instagram, ver el historial
 * de publicaciones, cancelar una programada y leer el rendimiento de los anuncios. Definición y despacho juntos,
 * igual que HerramientasDeTareasDelAsistente: una tool declarada en un solo lado es una tool que la IA llama y
 * recibe «Tool desconocida».
 *
 *   proponer_publicacion_en_redes        deja una TARJETA `publicacion_meta`; al confirmarla publica ya o programa.
 *   consultar_publicaciones_en_redes     las últimas 20 (estado, destino, fecha, error).
 *   cancelar_publicacion_programada      cancela una `pendiente` del dueño (no sale nada del sistema: sin tarjeta).
 *   consultar_rendimiento_de_anuncios    gasto, alcance, impresiones, clics y resultados por campaña.
 *
 * 🔴 SE OFRECEN SÓLO SI: el comercio tiene `agentes_ia`, la función está prendida (`services.meta.disponible`),
 * habla el DUEÑO y hay un conector `meta` con token. Una conexión vencida (estado «Reconectar») sigue ofreciéndolas:
 * fallan con un mensaje claro en vez de desaparecer sin explicación.
 *
 * 🔴 EN UN TURNO DESATENDIDO (lo despertó una tarea programada) sólo se ofrecen las dos lecturas; proponer y
 * cancelar se rechazan en AsistenteIaService (`escribe()`), igual que cargar o confirmar.
 *
 * 🔴 NADA DE ESTO GASTA PLATA: no hay herramienta para activar ni tocar presupuestos de campañas, y
 * `MetaGraphClient` corta mecánicamente cualquier escritura fuera de su lista blanca. La descripción del
 * rendimiento lo dice y deriva al Administrador de anuncios.
 *
 * MISIÓN meta-campanas-agente (14/12/2026, etapa E1): con el interruptor `services.meta.anuncios_disponibles`
 * (`META_ANUNCIOS_DISPONIBLE`, apagado por defecto) se suman, a continuación y en este orden, 14 herramientas más:
 * seis LECTURAS (buscar_intereses_en_meta, buscar_ubicaciones_en_meta, estimar_publico_en_meta,
 * consultar_campanas_en_meta, consultar_publicos_en_meta, consultar_metricas_de_anuncios), seis ESCRITURAS LIBRES que
 * dejan todo EN PAUSA (armar_embudo_en_meta, crear_publico_en_meta, editar_conjunto_en_meta, subir_video_a_meta,
 * crear_anuncio_en_meta, pausar_en_meta) y dos TARJETAS (proponer_gasto_en_meta, proponer_lista_de_clientes_en_meta).
 * Ninguna activa ni toca plata: eso es sólo de la tarjeta `gasto_meta`, que el dueño confirma. Apagado el interruptor,
 * todo es igual que antes (las cuatro de arriba).
 *
 * Van AL FINAL de build_tools() (después del soporte de la prueba) para no mover el prefijo del caché. El MCP no
 * las tiene (McpHerramientasHelper no cambia).
 *
 * ETAPA E3 (misma misión): con el mismo interruptor se suman, a continuación de las 14, tres herramientas más:
 * consultar_videos_de_redes (LECTURA del inventario de videos de la Página y de Instagram, con métricas y propuesta por
 * etapa), guardar_guion_de_video (guarda un guion en la base local, no sale a Meta; en un turno desatendido se rechaza) y
 * consultar_guiones_de_video (lectura).
 *
 * ETAPA E4 (misma misión): consultar_videos_para_anuncios (LECTURA de los videos que el dueño grabó y subió, con su estado de edición)
 * y proponer_publicacion_de_video (deja una TARJETA `publicacion_video_meta`; al confirmarla publica el reel editado en Facebook e
 * Instagram o lo programa; nunca se auto-confirma). `subir_video_a_meta` acepta además `video_uuid` (un video editado).
 *
 * IMPORTANTE (PHP 7.4): nada de nullsafe, match, str_contains ni argumentos nombrados.
 */
class HerramientasDeMeta
{
    const PROPONER = 'proponer_publicacion_en_redes';

    const PUBLICACIONES = 'consultar_publicaciones_en_redes';

    const CANCELAR = 'cancelar_publicacion_programada';

    const RENDIMIENTO = 'consultar_rendimiento_de_anuncios';

    // Misión meta-campanas-agente (14/12/2026): las 14 herramientas de anuncios, en el orden en que se ofrecen.
    const BUSCAR_INTERESES = 'buscar_intereses_en_meta';

    const BUSCAR_UBICACIONES = 'buscar_ubicaciones_en_meta';

    const ESTIMAR_PUBLICO = 'estimar_publico_en_meta';

    const CONSULTAR_CAMPANAS = 'consultar_campanas_en_meta';

    const CONSULTAR_PUBLICOS = 'consultar_publicos_en_meta';

    const METRICAS = 'consultar_metricas_de_anuncios';

    const ARMAR_EMBUDO = 'armar_embudo_en_meta';

    const CREAR_PUBLICO = 'crear_publico_en_meta';

    const EDITAR_CONJUNTO = 'editar_conjunto_en_meta';

    const SUBIR_VIDEO = 'subir_video_a_meta';

    const CREAR_ANUNCIO = 'crear_anuncio_en_meta';

    const PAUSAR = 'pausar_en_meta';

    const PROPONER_GASTO = 'proponer_gasto_en_meta';

    const PROPONER_LISTA = 'proponer_lista_de_clientes_en_meta';

    // Etapa E3: inventario de videos y guiones, a continuación de las 14 (en este orden).
    const VIDEOS_DE_REDES = 'consultar_videos_de_redes';

    const GUARDAR_GUION = 'guardar_guion_de_video';

    const CONSULTAR_GUIONES = 'consultar_guiones_de_video';

    // Etapa E4: los videos subidos por el dueño y publicar un reel.
    const VIDEOS_PARA_ANUNCIOS = 'consultar_videos_para_anuncios';

    const PROPONER_VIDEO = 'proponer_publicacion_de_video';

    /** Las herramientas de videos y guiones, en el orden en que se ofrecen después de las 14. */
    const DE_VIDEOS = [
        self::VIDEOS_DE_REDES, self::GUARDAR_GUION, self::CONSULTAR_GUIONES, self::VIDEOS_PARA_ANUNCIOS, self::PROPONER_VIDEO,
    ];

    /** Las de videos que escriben (un guion local y la tarjeta del reel); en un turno desatendido se rechazan. */
    const ESCRITURAS_DE_VIDEOS = [
        self::GUARDAR_GUION, self::PROPONER_VIDEO,
    ];

    /** Las lecturas de anuncios (sirven también en un turno desatendido). */
    const LECTURAS_DE_ANUNCIOS = [
        self::BUSCAR_INTERESES, self::BUSCAR_UBICACIONES, self::ESTIMAR_PUBLICO,
        self::CONSULTAR_CAMPANAS, self::CONSULTAR_PUBLICOS, self::METRICAS,
    ];

    /** Las escrituras libres de anuncios (todo en pausa) y las dos que dejan tarjeta: se rechazan en un turno desatendido. */
    const ESCRITURAS_DE_ANUNCIOS = [
        self::ARMAR_EMBUDO, self::CREAR_PUBLICO, self::EDITAR_CONJUNTO, self::SUBIR_VIDEO, self::CREAR_ANUNCIO, self::PAUSAR,
        self::PROPONER_GASTO, self::PROPONER_LISTA,
    ];

    /**
     * Las definiciones para la API (forma de Anthropic: name / description / input_schema), en el orden en que se
     * ofrecen.
     *
     * @param  bool  $solo_lecturas  true = sólo las dos que leen (turno desatendido, o mensaje sin tarjetas).
     * @return array<int, array<string, mixed>>
     */
    public static function definiciones($solo_lecturas = false)
    {
        $todas = [
            [
                'name'         => self::PROPONER,
                'description'  => 'Arma la tarjeta para PUBLICAR un posteo en la Página de Facebook y/o en la cuenta de Instagram del negocio, ahora o a una fecha y hora, para que el dueño la confirme: NO sale nada a Meta hasta que confirma (siempre, también si el dueño te dio confianza para actuar directo: es contenido público con la marca del negocio). Usala cuando pidan "publicá en Facebook", "subí esto a Instagram", "programá un posteo para el viernes". Pasá `destinos` (facebook, instagram o los dos), el `texto` (hasta 2200 caracteres) y, si hay foto, o `imagen_url` (una URL PÚBLICA https://: Meta la descarga) o la foto que el dueño te mandó por el chat o por WhatsApp (`con_foto: true` toma la más nueva que mandó y todavía no se usó; si mandó varias o quiere una ya usada, pasá su `imagen_id`, el de la línea «[imagen_id N]» del historial). Usá la foto del chat sólo si el dueño pidió publicar ESA foto, y nunca juntes `imagen_url` con la foto del chat. Si la foto no sirve (no es de esta conversación, es de una factura, pasó más de un día) la respuesta trae un error: contáselo y pedile que la mande de nuevo; NUNCA la reemplaces por otra foto. Al confirmar el sistema prepara la foto para Meta (JPEG, con fondo blanco si la proporción no entra en Instagram) y la tarjeta muestra cuál es. Sin imagen sólo se puede publicar en Facebook, Instagram siempre necesita una). Para programarla pasá `programar_para` (AAAA-MM-DD HH:MM, hora de Argentina; entre 10 minutos y 90 días desde ahora); sin eso se publica al confirmar. Si el resultado trae un error, contáselo al dueño tal cual y corregilo con él (falta la imagen, la URL no es https, la fecha ya pasó…). Después de armar la tarjeta decile que la revise y la confirme: todavía NO está publicado. Esto es lo único que publica: no crea ni activa anuncios ni campañas.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'destinos'       => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['facebook', 'instagram']], 'description' => 'Dónde publicar: ["facebook"], ["instagram"] o ["facebook","instagram"].'],
                        'texto'          => ['type' => 'string', 'description' => 'El texto del posteo (hasta 2200 caracteres). En Facebook es el mensaje; en Instagram, la leyenda.'],
                        'imagen_url'     => ['type' => 'string', 'description' => 'URL pública https:// de la foto. Obligatoria para Instagram salvo que uses la foto del chat; opcional para Facebook (sin ella va sólo texto). No se combina con con_foto ni imagen_id.'],
                        'con_foto'       => ['type' => 'boolean', 'description' => 'true para publicar la foto más nueva que el dueño mandó por el chat o por WhatsApp y todavía no se usó. Sólo si el dueño pidió publicar esa foto.'],
                        'imagen_id'      => ['type' => 'integer', 'description' => 'El imagen_id de una foto que el dueño mandó en ESTA conversación (línea «[imagen_id N]» del historial), para elegir una puntual o repetir una ya usada. Si no sirve, la respuesta es un error: no se usa otra foto.'],
                        'programar_para' => ['type' => 'string', 'description' => 'AAAA-MM-DD HH:MM en hora de Argentina, si hay que dejarla programada. Omitila para publicar al confirmar.'],
                        'reemplaza_a'    => ['type' => 'integer', 'description' => 'Id de una tarjeta anterior de publicación que ésta corrige (opcional).'],
                    ],
                    'required'   => ['destinos', 'texto'],
                ],
            ],
            [
                'name'         => self::PUBLICACIONES,
                'description'  => 'Lista las últimas 20 publicaciones en Facebook e Instagram que se hicieron o se programaron desde el sistema, con su id, estado (pendiente = programada que todavía no salió, publicada, parcial = salió en un destino y en el otro no, fallida, cancelada), destinos, hora programada y el error si lo hubo. Usala cuando el dueño pregunte qué se publicó, qué está programado, o antes de cancelar una programada para saber su id.',
                'input_schema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name'         => self::CANCELAR,
                'description'  => 'Cancela una publicación PROGRAMADA que todavía no salió (estado pendiente): no se publica. Mandá `publicacion_id` (lo ves con consultar_publicaciones_en_redes). Una ya publicada no se puede borrar desde acá: se borra desde Facebook o Instagram. Se hace directo, sin tarjeta (no sale nada del sistema).',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => ['publicacion_id' => ['type' => 'integer', 'description' => 'El id de la publicación programada.']],
                    'required'   => ['publicacion_id'],
                ],
            ],
            [
                'name'         => self::RENDIMIENTO,
                'description'  => 'Lee cómo vienen los anuncios de Meta del negocio, por campaña: gasto, alcance, impresiones, clics y resultados (por ejemplo conversaciones iniciadas), más los totales, de la cuenta publicitaria que el dueño eligió. Pasá `desde` y `hasta` (AAAA-MM-DD, hasta 90 días); sin fechas son los últimos 7 días. SÓLO LEE: todavía no se puede crear, activar, pausar ni cambiar el presupuesto de una campaña desde acá. Si el dueño te lo pide, decile que eso por ahora lo tiene que hacer desde el Administrador de anuncios de Meta (o pedírselo a ComercioCity); no lo intentes por otro camino. Mostrá los números tal cual, con la moneda de la cuenta.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'desde' => ['type' => 'string', 'description' => 'AAAA-MM-DD, primer día del período (opcional).'],
                        'hasta' => ['type' => 'string', 'description' => 'AAAA-MM-DD, último día del período (opcional).'],
                    ],
                ],
            ],
        ];

        // Con el interruptor de anuncios prendido: la descripción del rendimiento ya no deriva al Administrador de anuncios
        // y se suman las 14 herramientas nuevas, al final.
        if (self::anuncios_prendidos()) {

            $todas[3]['description'] = 'Lee cómo vienen los anuncios de Meta del negocio, por campaña: gasto, alcance, impresiones, clics y resultados (por ejemplo conversaciones iniciadas), más los totales, de la cuenta publicitaria que el dueño eligió. Pasá `desde` y `hasta` (AAAA-MM-DD, hasta 90 días); sin fechas son los últimos 7 días. SÓLO LEE. Para ver el detalle por conjunto o por anuncio, día por día y con recomendaciones, usá consultar_metricas_de_anuncios. Mostrá los números tal cual, con la moneda de la cuenta.';

            $todas = array_merge($todas, self::definiciones_de_anuncios(), self::definiciones_de_videos());
        }

        if (!$solo_lecturas) {

            return $todas;
        }

        $lecturas = [];

        foreach ($todas as $definicion) {

            if (!self::escribe($definicion['name'])) {

                $lecturas[] = $definicion;
            }
        }

        return $lecturas;
    }

    /**
     * Los nombres, en el mismo orden que definiciones().
     *
     * @return array<int, string>
     */
    public static function nombres()
    {
        $nombres = [self::PROPONER, self::PUBLICACIONES, self::CANCELAR, self::RENDIMIENTO];

        if (self::anuncios_prendidos()) {

            $nombres = array_merge($nombres, self::LECTURAS_DE_ANUNCIOS, self::ESCRITURAS_DE_ANUNCIOS, self::DE_VIDEOS);
        }

        return $nombres;
    }

    /**
     * true si el interruptor de anuncios (`META_ANUNCIOS_DISPONIBLE`) está prendido en esta instalación.
     *
     * @return bool
     */
    public static function anuncios_prendidos()
    {
        return (bool) config('services.meta.anuncios_disponibles');
    }

    /**
     * true si la tool es de este registro.
     *
     * @param  string  $tool_name
     * @return bool
     */
    public static function maneja($tool_name)
    {
        return in_array((string) $tool_name, self::nombres(), true);
    }

    /**
     * true si la tool ESCRIBE o saca algo del sistema (propone una publicación o cancela una): en un turno
     * desatendido se rechaza antes de ejecutar.
     *
     * @param  string  $tool_name
     * @return bool
     */
    public static function escribe($tool_name)
    {
        return in_array((string) $tool_name, array_merge([self::PROPONER, self::CANCELAR], self::ESCRITURAS_DE_ANUNCIOS, self::ESCRITURAS_DE_VIDEOS), true);
    }

    /**
     * true si en esta conversación hay que ofrecer las herramientas de Meta: la función está prendida, el comercio
     * tiene Agentes de IA, habla el dueño y hay un conector `meta` con token.
     *
     * @param  \App\Models\User|null  $owner
     * @param  \App\Models\AiConversation|null  $conversation
     * @return bool
     */
    public static function se_ofrecen($owner, $conversation)
    {
        if (!($owner instanceof User) || !($conversation instanceof AiConversation)) {

            return false;
        }

        if (!MetaConexionService::disponible() || !AgentesIaHelper::tiene($owner) || !self::habla_el_dueno($conversation)) {

            return false;
        }

        $servicio = new MetaConexionService();

        $conector = $servicio->conector($owner->id);

        return $conector && $servicio->tiene_token($conector);
    }

    /**
     * true si quien habla en la conversación es el dueño (sin persona, o la misma que el dueño).
     *
     * @param  \App\Models\AiConversation  $conversation
     * @return bool
     */
    public static function habla_el_dueno(AiConversation $conversation)
    {
        return HerramientasDeTareasDelAsistente::habla_el_dueno($conversation);
    }

    /**
     * Ejecuta una de las cuatro herramientas. Lo que no se pudo hacer (falta la imagen, la conexión venció, una
     * programada que no es del dueño…) viaja con `is_error` para que el modelo lo trate como un rechazo.
     *
     * @param  string  $tool_name
     * @param  array  $input
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage|null  $assistant_message  El mensaje donde se deja la tarjeta.
     * @return array{content: string, is_error: bool}
     */
    public static function ejecutar($tool_name, array $input, AiConversation $conversation, $assistant_message = null)
    {
        $owner = User::find((int) $conversation->user_id);

        if (is_null($owner) || !AgentesIaHelper::tiene($owner)) {

            return self::resultado(['error' => 'Facebook e Instagram son parte de Agentes de IA, y este negocio no los tiene activos.']);
        }

        if (!MetaConexionService::disponible()) {

            return self::resultado(['error' => 'Conectar Facebook e Instagram todavía no está disponible en este sistema.']);
        }

        if (!self::habla_el_dueno($conversation)) {

            return self::resultado(['error' => 'Sólo el dueño del negocio puede trabajar con la cuenta de Facebook, Instagram y anuncios.']);
        }

        $servicio = new MetaConexionService();

        $conector = $servicio->conector($owner->id);

        if (!$conector || !$servicio->tiene_token($conector)) {

            return self::resultado(['error' => 'El dueño todavía no conectó su cuenta de Meta: tiene que conectarla desde Integraciones → Facebook e Instagram.']);
        }

        // Las herramientas de anuncios y de videos (misión meta-campanas-agente): sólo con el interruptor prendido.
        if (in_array((string) $tool_name, array_merge(self::LECTURAS_DE_ANUNCIOS, self::ESCRITURAS_DE_ANUNCIOS, self::DE_VIDEOS), true)) {

            if (!self::anuncios_prendidos()) {

                return self::resultado(['error' => 'Los anuncios de Meta todavía no están disponibles en este sistema.']);
            }

            return self::ejecutar_de_anuncios((string) $tool_name, $input, $owner, $conversation, $assistant_message);
        }

        switch ((string) $tool_name) {

            case self::PROPONER:

                if (!($assistant_message instanceof AiMessage) || !$assistant_message->acciones_habilitadas) {

                    return self::resultado(['error' => 'Desde acá no puedo armar tarjetas de confirmación: pedile al dueño que lo haga desde el chat del sistema.']);
                }

                $datos = PropuestaPublicacionMetaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant_message, $input);

                return self::resultado($datos);

            case self::CANCELAR:

                $datos = (new MetaPublicacionService())->cancelar($owner->id, isset($input['publicacion_id']) ? (int) $input['publicacion_id'] : 0);

                return self::resultado($datos);

            case self::RENDIMIENTO:

                $datos = (new MetaRendimientoService())->consultar(
                    $owner->id,
                    isset($input['desde']) ? $input['desde'] : null,
                    isset($input['hasta']) ? $input['hasta'] : null
                );

                return self::resultado($datos);

            default:

                return self::resultado(['publicaciones' => (new MetaPublicacionService())->ultimas($owner->id, 20)]);
        }
    }

    /**
     * Ejecuta una de las 14 herramientas de anuncios o de las de videos y guiones (etapa E3).
     *
     * @param  string  $tool_name
     * @param  array  $input
     * @param  \App\Models\User  $owner  El dueño.
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage|null  $assistant_message  El mensaje donde se dejan las tarjetas.
     * @return array{content: string, is_error: bool}
     */
    protected static function ejecutar_de_anuncios($tool_name, array $input, User $owner, AiConversation $conversation, $assistant_message = null)
    {
        $mensaje_id = $assistant_message instanceof AiMessage ? (int) $assistant_message->id : null;

        switch ($tool_name) {

            case self::BUSCAR_INTERESES:

                return self::resultado((new MetaSegmentacionService())->buscar_intereses($owner->id, $input));

            case self::BUSCAR_UBICACIONES:

                return self::resultado((new MetaSegmentacionService())->buscar_ubicaciones($owner->id, $input));

            case self::ESTIMAR_PUBLICO:

                return self::resultado((new MetaSegmentacionService())->estimar($owner->id, $input));

            case self::CONSULTAR_CAMPANAS:

                return self::resultado((new MetaAnunciosService())->consultar_campanas($owner->id));

            case self::CONSULTAR_PUBLICOS:

                return self::resultado((new MetaPublicosService())->consultar_publicos($owner->id));

            case self::METRICAS:

                return self::resultado((new MetaMetricasService())->metricas($owner->id, $input));

            case self::ARMAR_EMBUDO:

                return self::resultado((new MetaEmbudoService())->armar($owner->id, $input, $mensaje_id));

            case self::CREAR_PUBLICO:

                return self::resultado((new MetaPublicosService())->crear_publico($owner->id, $input, $mensaje_id));

            case self::EDITAR_CONJUNTO:

                return self::resultado((new MetaAnunciosService())->editar_conjunto($owner->id, $input));

            case self::SUBIR_VIDEO:

                return self::resultado((new MetaAnunciosService())->subir_video($owner->id, $input));

            case self::CREAR_ANUNCIO:

                return self::resultado((new MetaAnunciosService())->crear_anuncio($owner->id, $input, $mensaje_id, $conversation));

            case self::PAUSAR:

                return self::resultado((new MetaAnunciosService())->pausar($owner->id, $input));

            case self::VIDEOS_DE_REDES:

                return self::resultado((new MetaVideosService())->consultar_videos($owner->id, $input));

            case self::GUARDAR_GUION:

                return self::resultado((new MetaVideosService())->guardar_guion($owner->id, $input));

            case self::CONSULTAR_GUIONES:

                return self::resultado((new MetaVideosService())->consultar_guiones($owner->id));

            case self::VIDEOS_PARA_ANUNCIOS:

                return self::resultado(['videos' => MetaVideoHelper::listar($owner->id)]);
        }

        // Las dos tarjetas: necesitan un mensaje donde dejarlas.
        if (!($assistant_message instanceof AiMessage) || !$assistant_message->acciones_habilitadas) {

            return self::resultado(['error' => 'Desde acá no puedo armar tarjetas de confirmación: pedile al dueño que lo haga desde el chat del sistema.']);
        }

        $contexto = ContextoDeCargaIa::de_la_conversacion($conversation);

        if ($tool_name === self::PROPONER_GASTO) {

            return self::resultado(PropuestaGastoMetaIaHelper::proponer($contexto, $assistant_message, $input));
        }

        if ($tool_name === self::PROPONER_VIDEO) {

            return self::resultado(PropuestaVideoMetaIaHelper::proponer($contexto, $assistant_message, $input));
        }

        return self::resultado(PropuestaListaDeClientesMetaIaHelper::proponer($contexto, $assistant_message, $input));
    }

    /**
     * Las definiciones de las 14 herramientas de anuncios, en el orden de LECTURAS_DE_ANUNCIOS + ESCRITURAS_DE_ANUNCIOS.
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function definiciones_de_anuncios()
    {
        $vacio = new \stdClass();

        return [
            [
                'name'         => self::BUSCAR_INTERESES,
                'description'  => 'Busca intereses de Meta (por ejemplo "ferretería", "bricolaje") para segmentar un anuncio y devuelve `[{id, nombre, tamano}]`. Pasá el `texto` a buscar. Los ids que devuelve son los que se pasan después a armar_embudo_en_meta. SÓLO LEE.',
                'input_schema' => ['type' => 'object', 'properties' => ['texto' => ['type' => 'string', 'description' => 'Qué buscar, por ejemplo "ferretería".']], 'required' => ['texto']],
            ],
            [
                'name'         => self::BUSCAR_UBICACIONES,
                'description'  => 'Busca lugares de Argentina (país, provincia o ciudad) para segmentar un anuncio y devuelve `[{key, nombre, tipo}]`. La `key` es la que se pasa en `ubicacion` de armar_embudo_en_meta. Pasá el `texto` y, si querés, `tipos` (pais, provincia, ciudad; por defecto los tres). SÓLO LEE.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'texto' => ['type' => 'string', 'description' => 'El lugar a buscar, por ejemplo "Rafaela".'],
                    'tipos' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['pais', 'provincia', 'ciudad']], 'description' => 'Qué tipos de lugar buscar (opcional).'],
                ], 'required' => ['texto']],
            ],
            [
                'name'         => self::ESTIMAR_PUBLICO,
                'description'  => 'Estima cuánta gente alcanza una segmentación (mínimo y máximo por mes) ANTES de gastar. Pasá `segmentacion` (la especificación de Meta: geo_locations, age_min, flexible_spec…) y, si querés, `objetivo` (por defecto CONVERSATIONS). SÓLO LEE.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'segmentacion' => ['type' => 'object', 'description' => 'La segmentación en el formato de Meta (targeting spec).'],
                    'objetivo'     => ['type' => 'string', 'description' => 'Objetivo de optimización (CONVERSATIONS, REACH, LINK_CLICKS…).'],
                ], 'required' => ['segmentacion']],
            ],
            [
                'name'         => self::CONSULTAR_CAMPANAS,
                'description'  => 'Lee la estructura de la cuenta publicitaria: campañas, conjuntos y anuncios con sus ids, estados, presupuestos y tope. Usala para conseguir los ids antes de pausar, editar o pedir una tarjeta de gasto. SÓLO LEE.',
                'input_schema' => ['type' => 'object', 'properties' => $vacio],
            ],
            [
                'name'         => self::CONSULTAR_PUBLICOS,
                'description'  => 'Lista los públicos personalizados de la cuenta publicitaria con su tamaño aproximado. SÓLO LEE.',
                'input_schema' => ['type' => 'object', 'properties' => $vacio],
            ],
            [
                'name'         => self::METRICAS,
                'description'  => 'Métricas de los anuncios POR CONJUNTO o POR ANUNCIO (gasto, impresiones, alcance, clics, CTR, frecuencia y resultados), opcionalmente día por día, con RECOMENDACIONES (cambiar el creativo, renovarlo, escalar o pausar). Pasá `nivel` (conjunto o anuncio), `campana_id` si es de una campaña, `desde` y `hasta` (AAAA-MM-DD, hasta 90 días) y `por_dia`. Las recomendaciones sólo recomiendan: pausar lo hacés con pausar_en_meta y subir plata es una tarjeta. SÓLO LEE.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'campana_id' => ['type' => 'string', 'description' => 'Id de la campaña (opcional).'],
                    'nivel'      => ['type' => 'string', 'enum' => ['conjunto', 'anuncio'], 'description' => 'Por conjunto o por anuncio.'],
                    'desde'      => ['type' => 'string', 'description' => 'AAAA-MM-DD (opcional).'],
                    'hasta'      => ['type' => 'string', 'description' => 'AAAA-MM-DD (opcional).'],
                    'por_dia'    => ['type' => 'boolean', 'description' => 'true = una fila por objeto y por día.'],
                ]],
            ],
            [
                'name'         => self::ARMAR_EMBUDO,
                'description'  => 'Arma EN PAUSA el embudo de anuncios. Si el comercio NO tiene tienda con el píxel de Meta prendido, lleva a WhatsApp: una campaña, los públicos de interacción y de video, y dos conjuntos (80 % frío con intereses y 20 % remarketing; si un público tiene menos de 1.000 personas arma sólo el frío). Si la tienda tiene el píxel cargado y prendido, arma la campaña de VENTAS de la tienda: los públicos de interacción, video, visitas, carrito y compras, y tres conjuntos (70 % frío que optimiza agregar al carrito, 20 % remarketing y 10 % carrito abandonado, que optimizan compra), con las exclusiones entre ellos; un público de menos de 1.000 personas (o un píxel que nunca disparó, para el carrito) saca su conjunto y el presupuesto se reparte entre los que quedan. NO ACTIVA NADA ni gasta: queda todo pausado. Antes de llamarla necesitás del dueño: `presupuesto_diario_total` (pesos por día), `tope_total` (pesos: lo máximo que puede gastar en total, OBLIGATORIO), la `ubicacion` ({tipo: pais|provincia|ciudad|sucursal, key de buscar_ubicaciones_en_meta, radio_km: 17 a 80 en una ciudad}), edad, géneros e `intereses` ([{id, nombre}] de buscar_intereses_en_meta). `fecha_fin` (AAAA-MM-DD) queda anotada para la tarjeta de activación. Después hacen falta los anuncios (crear_anuncio_en_meta) y, para activar, proponer_gasto_en_meta.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'presupuesto_diario_total' => ['type' => 'number', 'description' => 'Pesos por día entre todos los conjuntos.'],
                    'tope_total'               => ['type' => 'number', 'description' => 'Pesos: tope total de gasto de la campaña. Obligatorio.'],
                    'fecha_fin'                => ['type' => 'string', 'description' => 'AAAA-MM-DD, si la campaña tiene que terminar un día (opcional).'],
                    'ubicacion'                => ['type' => 'object', 'description' => '{tipo: pais|provincia|ciudad|sucursal, key, radio_km, nombre}.'],
                    'edad_min'                 => ['type' => 'integer', 'description' => 'Edad mínima (opcional).'],
                    'edad_max'                 => ['type' => 'integer', 'description' => 'Edad máxima (opcional).'],
                    'generos'                  => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['hombres', 'mujeres']], 'description' => 'Sólo si se quiere uno solo (opcional).'],
                    'intereses'                => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => '[{id, nombre}] de buscar_intereses_en_meta.'],
                    'publico_ampliado'         => ['type' => 'boolean', 'description' => 'true (por defecto) deja que Meta amplíe el público frío.'],
                ], 'required' => ['presupuesto_diario_total', 'tope_total', 'ubicacion']],
            ],
            [
                'name'         => self::CREAR_PUBLICO,
                'description'  => 'Crea un público personalizado (no gasta plata): `tipo` interaccion (gente que interactuó con la Página o Instagram), video (gente que miró el 50 % de los videos de la Página) y `dias` de retención (1 a 730); o, sólo si la tienda tiene el píxel de Meta cargado y prendido, del sitio: visitas (vieron la tienda o un producto), carrito (agregaron al carrito) o compras, con `dias` de 1 a 180.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'tipo' => ['type' => 'string', 'enum' => ['interaccion', 'video', 'visitas', 'carrito', 'compras']],
                    'dias' => ['type' => 'integer', 'description' => 'Días de retención, de 1 a 730 (de 1 a 180 en visitas, carrito y compras).'],
                ], 'required' => ['tipo', 'dias']],
            ],
            [
                'name'         => self::EDITAR_CONJUNTO,
                'description'  => 'Cambia el NOMBRE o la SEGMENTACIÓN de un conjunto que armó el asistente (`conjunto_id`, `nombre`, `segmentacion` en el formato de Meta). No toca el estado ni la plata: el presupuesto se cambia con proponer_gasto_en_meta.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'conjunto_id'  => ['type' => 'string'],
                    'nombre'       => ['type' => 'string'],
                    'segmentacion' => ['type' => 'object'],
                ], 'required' => ['conjunto_id']],
            ],
            [
                'name'         => self::SUBIR_VIDEO,
                'description'  => 'Sube un video a la cuenta publicitaria con un `nombre` y espera a que Meta lo procese. Pasá UNO de estos: `video_uuid` (un video editado por ComercioCity, el que devuelve consultar_videos_para_anuncios con estado "editado") o `video_url` (una dirección pública https://). Devuelve el `video_id` para crear_anuncio_en_meta. Si tarda, devuelve el id y no hay que volver a subirlo.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'video_uuid' => ['type' => 'string', 'description' => 'uuid de un video editado del negocio.'],
                    'video_url'  => ['type' => 'string', 'description' => 'URL pública https:// del video.'],
                    'nombre'     => ['type' => 'string'],
                ], 'required' => ['nombre']],
            ],
            [
                'name'         => self::CREAR_ANUNCIO,
                'description'  => 'Crea un anuncio EN PAUSA dentro de un conjunto que armó el asistente (`conjunto_id`), con `nombre`, `texto`, `titulo` opcional y UN material: `video_id` (de subir_video_a_meta; con `imagen_url` de portada opcional), `imagen_url` (https://), la foto que el dueño mandó por el chat o por WhatsApp (`imagen_id`: el número de la marca «[imagen_id N]» de ESA foto en el historial, la que el dueño señaló; no existe «la más nueva» para anuncios, porque acá no hay tarjeta que el dueño revise) o `publicacion_id` (un posteo ya publicado). Usá `imagen_id` sólo si el dueño pidió el anuncio con ESA foto; si no estás seguro de cuál es, preguntale antes de crear nada. La respuesta trae `foto_usada` (imagen_id y cuándo llegó): decile siempre al dueño qué foto usaste. Si la foto no sirve la respuesta es un error y NUNCA se usa otra en su lugar. El botón lleva a WhatsApp. No gasta hasta que se active con proponer_gasto_en_meta.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'conjunto_id'    => ['type' => 'string'],
                    'nombre'         => ['type' => 'string'],
                    'texto'          => ['type' => 'string'],
                    'titulo'         => ['type' => 'string'],
                    'video_id'       => ['type' => 'string'],
                    'imagen_url'     => ['type' => 'string'],
                    'imagen_id'      => ['type' => 'integer', 'description' => 'El imagen_id de la foto que el dueño señaló, de la marca «[imagen_id N]» de esa foto en el historial de ESTA conversación. Sólo si pidió el anuncio con esa foto; ante la duda, preguntale cuál.'],
                    'publicacion_id' => ['type' => 'string'],
                ], 'required' => ['conjunto_id', 'nombre', 'texto']],
            ],
            [
                'name'         => self::PAUSAR,
                'description'  => 'Pausa una campaña, un conjunto o un anuncio (`objeto_id`) y anota el `motivo`. Pausar nunca gasta: se hace directo, sin tarjeta, y sirve para frenar lo que sea de la cuenta.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'objeto_id' => ['type' => 'string'],
                    'motivo'    => ['type' => 'string'],
                ], 'required' => ['objeto_id']],
            ],
            [
                'name'         => self::PROPONER_GASTO,
                'description'  => 'Arma la TARJETA para ACTIVAR anuncios o cambiar su presupuesto diario o su tope de gasto: es la ÚNICA forma de gastar plata, y no sale nada a Meta hasta que el dueño confirma (siempre, también en modo directo; por WhatsApp sólo con un sí claro después de leer el bloque). `operacion`: activar, presupuesto o tope. `objeto_ids`: los ids de la campaña, conjuntos y anuncios que armó el asistente (en un presupuesto, los conjuntos; en un tope, la campaña). Con `presupuesto` pasá `presupuesto_diario` y con `tope`, `tope_total` (pesos). En activar podés pasar `fecha_fin` (AAAA-MM-DD). Después de armarla pegá en tu mensaje el bloque que devuelve, tal cual, y pedile el sí.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'operacion'          => ['type' => 'string', 'enum' => ['activar', 'presupuesto', 'tope']],
                    'objeto_ids'         => ['type' => 'array', 'items' => ['type' => 'string']],
                    'presupuesto_diario' => ['type' => 'number', 'description' => 'Pesos por día (operacion presupuesto).'],
                    'tope_total'         => ['type' => 'number', 'description' => 'Pesos (operacion tope).'],
                    'fecha_fin'          => ['type' => 'string', 'description' => 'AAAA-MM-DD (operacion activar, opcional).'],
                    'reemplaza_a'        => ['type' => 'integer', 'description' => 'Id de una tarjeta anterior que ésta corrige (opcional).'],
                ], 'required' => ['operacion', 'objeto_ids']],
            ],
            [
                'name'         => self::PROPONER_LISTA,
                'description'  => 'Arma la TARJETA para subir la lista de clientes del sistema (email y teléfono, cifrados con SHA-256) a Meta como público personalizado. Requiere que el dueño haya aceptado las condiciones de públicos personalizados de Meta: si no, devuelve el enlace para aceptarlas. No sale nada hasta que el dueño confirma (siempre, también en modo directo; por WhatsApp sólo con un sí claro después de leer el bloque). Después de armarla pegá en tu mensaje el bloque que devuelve, tal cual, y pedile el sí.',
                'input_schema' => ['type' => 'object', 'properties' => ['reemplaza_a' => ['type' => 'integer', 'description' => 'Id de una tarjeta anterior que ésta corrige (opcional).']]],
            ],
        ];
    }

    /**
     * Las definiciones de las herramientas de videos y guiones (etapa E3), en el orden de DE_VIDEOS.
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function definiciones_de_videos()
    {
        $vacio = new \stdClass();

        return [
            [
                'name'         => self::VIDEOS_DE_REDES,
                'description'  => 'Lee los videos que el negocio YA tiene publicados en su Página de Facebook y en Instagram (reels) con sus métricas: enlace, duración, reproducciones, retención (qué porcentaje del video se mira, en promedio; sólo en Facebook: Instagram no informa la duración de los reels, así que sus reels traen el tiempo promedio de visualización y un `criterio` que lo explica), me gusta, comentarios, compartidos y guardados. Devuelve además una `propuesta` por etapa del embudo: `frio` (los 3 de mayor retención con 100 reproducciones o más en Facebook; si sobra cupo, los reels de Instagram que se miran 3 segundos o más en promedio, por reproducciones), `remarketing` (los que hablan de testimonios, envíos, cuotas, garantía o cómo comprar) y `carrito` (los que nombran un artículo de los más vendidos). Pasá `desde` (AAAA-MM-DD) y `limite` (hasta 50, 25 por defecto) si hace falta acotar. Si el resultado trae una `nota` sobre permisos, contásela al dueño tal cual: hay que volver a conectar la cuenta para ver reproducciones y retención. Explicale la propuesta con los números y dejale la decisión. SÓLO LEE: no publica ni gasta nada.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'desde'  => ['type' => 'string', 'description' => 'AAAA-MM-DD: sólo los videos publicados desde ese día (opcional).'],
                    'limite' => ['type' => 'integer', 'description' => 'Cuántos videos traer por plataforma, de 1 a 50 (opcional, 25 por defecto).'],
                ]],
            ],
            [
                'name'         => self::GUARDAR_GUION,
                'description'  => 'Guarda el GUION de un video que el dueño tiene que grabar (`etapa`: frio, remarketing, carrito o contenido; `titulo` de hasta 150 caracteres; `texto`: lo que tiene que decir, de corrido y en primera persona, para leerlo mirando a cámara). Queda pendiente de grabar. La respuesta trae las instrucciones de grabación de ComercioCity (una sola toma, «voy de vuelta» si se equivoca, celular vertical, luz de frente): pasáselas al dueño junto con el guion. Esto sólo guarda el guion: no publica nada.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'etapa'  => ['type' => 'string', 'enum' => ['frio', 'remarketing', 'carrito', 'contenido']],
                    'titulo' => ['type' => 'string', 'description' => 'Título corto del video (hasta 150 caracteres).'],
                    'texto'  => ['type' => 'string', 'description' => 'El guion completo, tal cual se lee.'],
                ], 'required' => ['etapa', 'titulo', 'texto']],
            ],
            [
                'name'         => self::CONSULTAR_GUIONES,
                'description'  => 'Lista los guiones de video que se guardaron para el negocio (los últimos 50, el más nuevo primero) con su etapa, título, texto y si ya se grabó, más las instrucciones de grabación. SÓLO LEE.',
                'input_schema' => ['type' => 'object', 'properties' => $vacio],
            ],
            [
                'name'         => self::VIDEOS_PARA_ANUNCIOS,
                'description'  => 'Lista los videos que el dueño grabó y subió para que ComercioCity los edite (los más nuevos primero), con su `uuid`, nombre de archivo, `estado` (subiendo, en_cola, editando, editado, rechazado o abandonado), etapa, la `nota` si Lucas lo rechazó y la duración del editado. Un video "editado" se puede anunciar (subir_video_a_meta con su `video_uuid`) o publicar como reel (proponer_publicacion_de_video). SÓLO LEE.',
                'input_schema' => ['type' => 'object', 'properties' => $vacio],
            ],
            [
                'name'         => self::PROPONER_VIDEO,
                'description'  => 'Propone PUBLICAR (o programar) un REEL con un video editado del negocio (`video_uuid`, estado "editado") en Facebook y/o Instagram (`destinos`: lista con facebook, instagram o los dos), con su `texto` (hasta 2200 caracteres). Con `programar_para` (AAAA-MM-DD HH:MM, hora de Argentina, entre 10 minutos y 90 días) queda programado. Deja una TARJETA que el dueño tiene que confirmar: hasta su sí no sale nada a Meta. Pegá el bloque tal cual en tu mensaje y pedile el sí.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'video_uuid'     => ['type' => 'string'],
                    'destinos'       => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['facebook', 'instagram']]],
                    'texto'          => ['type' => 'string'],
                    'programar_para' => ['type' => 'string', 'description' => 'AAAA-MM-DD HH:MM, hora de Argentina (opcional).'],
                    'reemplaza_a'    => ['type' => 'integer', 'description' => 'Id de una tarjeta anterior que esta reemplaza (opcional).'],
                ], 'required' => ['video_uuid', 'destinos', 'texto']],
            ],
        ];
    }

    /**
     * El tool_result: JSON con el mismo fallback que el resto del asistente. Es error si trae un `error` con texto.
     *
     * @param  array  $datos
     * @return array{content: string, is_error: bool}
     */
    protected static function resultado(array $datos)
    {
        return [
            'content'  => json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
            'is_error' => !empty($datos['error']),
        ];
    }
}
