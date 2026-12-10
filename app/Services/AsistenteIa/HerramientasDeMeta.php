<?php

namespace App\Services\AsistenteIa;

use App\Http\Controllers\Helpers\AgentesIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaPublicacionMetaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use App\Services\Meta\MetaConexionService;
use App\Services\Meta\MetaPublicacionService;
use App\Services\Meta\MetaRendimientoService;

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
 * 🔴 NADA DE ESTO GASTA PLATA: no hay herramienta para crear, activar, pausar ni tocar presupuestos de campañas, y
 * `MetaGraphClient` corta mecánicamente cualquier escritura fuera de su lista blanca. La descripción del
 * rendimiento lo dice y deriva al Administrador de anuncios.
 *
 * Van AL FINAL de build_tools() (después del soporte de la prueba) para no mover el prefijo del caché. El MCP no
 * las tiene (McpHerramientasHelper no cambia).
 *
 * IMPORTANTE (PHP 7.4): nada de nullsafe, match, str_contains ni argumentos nombrados.
 */
class HerramientasDeMeta
{
    const PROPONER = 'proponer_publicacion_en_redes';

    const PUBLICACIONES = 'consultar_publicaciones_en_redes';

    const CANCELAR = 'cancelar_publicacion_programada';

    const RENDIMIENTO = 'consultar_rendimiento_de_anuncios';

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
                'description'  => 'Arma la tarjeta para PUBLICAR un posteo en la Página de Facebook y/o en la cuenta de Instagram del negocio, ahora o a una fecha y hora, para que el dueño la confirme: NO sale nada a Meta hasta que confirma (siempre, también si el dueño te dio confianza para actuar directo: es contenido público con la marca del negocio). Usala cuando pidan "publicá en Facebook", "subí esto a Instagram", "programá un posteo para el viernes". Pasá `destinos` (facebook, instagram o los dos), el `texto` (hasta 2200 caracteres) y, si hay foto, `imagen_url`: una URL PÚBLICA https:// (Meta la descarga; sin imagen sólo se puede publicar en Facebook, Instagram siempre necesita una). Para programarla pasá `programar_para` (AAAA-MM-DD HH:MM, hora de Argentina; entre 10 minutos y 90 días desde ahora); sin eso se publica al confirmar. Si el resultado trae un error, contáselo al dueño tal cual y corregilo con él (falta la imagen, la URL no es https, la fecha ya pasó…). Después de armar la tarjeta decile que la revise y la confirme: todavía NO está publicado. Esto es lo único que publica: no crea ni activa anuncios ni campañas.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'destinos'       => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['facebook', 'instagram']], 'description' => 'Dónde publicar: ["facebook"], ["instagram"] o ["facebook","instagram"].'],
                        'texto'          => ['type' => 'string', 'description' => 'El texto del posteo (hasta 2200 caracteres). En Facebook es el mensaje; en Instagram, la leyenda.'],
                        'imagen_url'     => ['type' => 'string', 'description' => 'URL pública https:// de la foto. Obligatoria para Instagram; opcional para Facebook (sin ella va sólo texto).'],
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
        return [self::PROPONER, self::PUBLICACIONES, self::CANCELAR, self::RENDIMIENTO];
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
        return in_array((string) $tool_name, [self::PROPONER, self::CANCELAR], true);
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
     * El tool_result: JSON con el mismo fallback que el resto del asistente. Es error si trae un `error` con texto.
     *
     * @param  array  $datos
     * @return array{content: string, is_error: bool}
     */
    protected static function resultado(array $datos)
    {
        return [
            'content'  => json_encode($datos, JSON_UNESCAPED_UNICODE) ?: '[]',
            'is_error' => !empty($datos['error']),
        ];
    }
}
