<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\MetaPublicacion;
use App\Services\Meta\MetaConexionService;
use App\Services\Meta\MetaVideoPublicacionService;

/**
 * Publicar (o programar) un REEL con un video editado en la Página de Facebook y/o en Instagram del negocio, con tarjeta de
 * confirmación (misión meta-campanas-agente, 14/12/2026, etapa E4). Es la hermana de `PropuestaPublicacionMetaIaHelper` para videos.
 *
 * 🔴 Reglas:
 *  - NUNCA se auto-confirma, tampoco en modo directo (HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES) y va por dos etapas
 *    (EjecutorAccionesIaHelper::TIPOS_DE_DOS_ETAPAS): hasta el sí del dueño no sale NADA a Meta ni se pide ningún enlace al admin.
 *  - Se valida TODO al proponer (video del dueño y editado, destinos, texto, fecha entre 10 minutos y 90 días, Página e Instagram
 *    elegidos): lo inválido no deja tarjeta y el agente recibe el motivo.
 *  - Al confirmar se vuelve a validar y recién entonces se publica o se programa. Confirmar dos veces la misma tarjeta no publica dos veces.
 *  - La URL firmada del editado se pide al admin al PUBLICAR (no al confirmar una programada): vence en minutos.
 *
 * PHP 7.4: sin match, sin propiedades tipadas, sin str_contains, sin nullsafe, sin argumentos nombrados.
 */
class PropuestaVideoMetaIaHelper
{
    const TITULO_PUBLICAR = 'Publicar un reel';

    const TITULO_PROGRAMAR = 'Programar un reel';

    const AVISO_PUBLICO = 'Es contenido público: lo va a ver cualquiera que siga la cuenta. Mirá el video y revisá el texto antes de confirmar.';

    /**
     * Herramienta proponer_publicacion_de_video.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input  video_uuid, destinos, texto, programar_para, reemplaza_a
     * @return array  La respuesta de la herramienta.
     */
    public static function proponer(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input)
    {
        $conexion = new MetaConexionService();

        $falla = $conexion->falla_si_no_usable($conexion->conector($contexto->owner_id));

        if ($falla) {

            return RespuestaDeCargaIa::error($falla['message']);
        }

        $extra = self::extra($contexto->owner_id, $conexion);

        $pedido = (new MetaVideoPublicacionService())->validar_pedido_de_video($contexto->owner_id, $input, $extra);

        if (isset($pedido['error'])) {

            return RespuestaDeCargaIa::error($pedido['error']);
        }

        $video = $pedido['video'];
        $programada = $pedido['programada_para'];

        $renglones = [
            ['etiqueta' => 'Dónde', 'valor' => self::nombre_de_destinos($pedido['destinos'])],
        ];

        if (in_array('facebook', $pedido['destinos'], true)) {

            $renglones[] = ['etiqueta' => 'Página de Facebook', 'valor' => isset($extra['pagina_nombre']) ? (string) $extra['pagina_nombre'] : (string) $extra['pagina_id']];
        }

        if (in_array('instagram', $pedido['destinos'], true)) {

            $renglones[] = ['etiqueta' => 'Instagram', 'valor' => '@' . (isset($extra['instagram_usuario']) ? (string) $extra['instagram_usuario'] : (string) $extra['instagram_id'])];
        }

        $renglones[] = ['etiqueta' => 'Video', 'valor' => (string) $video->nombre_archivo . ($video->editado_duracion_segundos ? ' (' . (int) $video->editado_duracion_segundos . ' s)' : '')];
        $renglones[] = ['etiqueta' => 'Texto', 'valor' => $pedido['texto']];
        $renglones[] = ['etiqueta' => 'Cuándo', 'valor' => $programada ? $programada->format('d/m/Y H:i') . ' (hora de Argentina)' : 'Apenas confirmes'];

        $datos = [
            'video_uuid'      => (string) $video->uuid,
            'destinos'        => $pedido['destinos'],
            'texto'           => $pedido['texto'],
            'programada_para' => $programada ? $programada->format('Y-m-d H:i:s') : null,
            'pagina_id'       => isset($extra['pagina_id']) ? (string) $extra['pagina_id'] : null,
            'instagram_id'    => isset($extra['instagram_id']) ? (string) $extra['instagram_id'] : null,
        ];

        $presentacion = [
            'titulo'    => $programada ? self::TITULO_PROGRAMAR : self::TITULO_PUBLICAR,
            'renglones' => $renglones,
            'aviso'     => self::AVISO_PUBLICO,
        ];

        // La clave de duplicado se calcula antes de sumar el bloque: no cambia con la redacción.
        $clave = 'publicacion_video_meta:' . md5(json_encode($datos));

        // El bloque queda guardado: el sí por WhatsApp sólo vale si el dueño lo tenía a la vista (ConfirmacionPorTextoIaHelper::rechazo()).
        $datos['bloque'] = PropuestaGastoMetaIaHelper::bloque($presentacion);

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_PUBLICACION_VIDEO_META,
            $clave,
            $datos,
            $presentacion,
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        return AccionesIaHelper::respuesta_de_propuesta(
            $creada,
            ($programada ? 'Programar para el ' . $programada->format('d/m/Y H:i') . ' un reel en ' : 'Publicar ahora un reel en ') . self::nombre_de_destinos($pedido['destinos']) . '.',
            ['video_uuid' => (string) $video->uuid, 'destinos' => $pedido['destinos'], 'programada_para' => $programada ? $programada->format('Y-m-d H:i') : null, 'bloque' => $datos['bloque'], 'nota_del_bloque' => PropuestaGastoMetaIaHelper::NOTA_DEL_BLOQUE]
        );
    }

    /**
     * Publica o programa al confirmar la tarjeta (corre con la transacción del ejecutor ya cerrada: sale a Meta).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessageAction  $accion
     * @return array  resultado {texto}
     *
     * @throws AccionIaException  422 si ya no se puede hacer o si no salió nada (la tarjeta sigue confirmable).
     */
    public static function ejecutar(ContextoDeCargaIa $contexto, AiMessageAction $accion)
    {
        $datos = is_array($accion->datos) ? $accion->datos : [];

        if (empty($datos['video_uuid']) || empty($datos['destinos']) || !is_array($datos['destinos']) || !isset($datos['texto'])) {

            throw new AccionIaException(422, 'Esta tarjeta no tiene ningún reel para publicar. Pedímela de nuevo.');
        }

        $conexion = new MetaConexionService();

        $falla = $conexion->falla_si_no_usable($conexion->conector($contexto->owner_id));

        if ($falla) {

            throw new AccionIaException(422, $falla['message']);
        }

        $extra = self::extra($contexto->owner_id, $conexion);

        // Si el dueño cambió de Página mientras la tarjeta esperaba, no se publica en una que no vio.
        if ((isset($datos['pagina_id']) ? (string) $datos['pagina_id'] : '') !== (isset($extra['pagina_id']) ? (string) $extra['pagina_id'] : '')
            || (isset($datos['instagram_id']) ? (string) $datos['instagram_id'] : '') !== (isset($extra['instagram_id']) ? (string) $extra['instagram_id'] : '')) {

            throw new AccionIaException(422, 'Cambió la Página o la cuenta de Instagram elegida desde que armé esta tarjeta. Pedime la publicación de nuevo.');
        }

        $servicio = new MetaVideoPublicacionService();

        $pedido = $servicio->validar_pedido_de_video($contexto->owner_id, [
            'video_uuid'     => $datos['video_uuid'],
            'destinos'       => $datos['destinos'],
            'texto'          => $datos['texto'],
            'programar_para' => isset($datos['programada_para']) ? $datos['programada_para'] : null,
        ], $extra);

        if (isset($pedido['error'])) {

            throw new AccionIaException(422, $pedido['error'] . ' Pedime la publicación de nuevo.');
        }

        $fila = $servicio->registrar_y_publicar($contexto->owner_id, $accion->id, [
            'destinos'        => $pedido['destinos'],
            'texto'           => $pedido['texto'],
            'imagen_url'      => null,
            'programada_para' => $pedido['programada_para'] ? $pedido['programada_para']->format('Y-m-d H:i:s') : null,
            'tipo_contenido'  => MetaPublicacion::TIPO_REEL,
            'meta_video_uuid' => (string) $pedido['video']->uuid,
        ]);

        $donde = self::nombre_de_destinos($fila->destinos_como_lista());

        switch ($fila->estado) {

            case MetaPublicacion::ESTADO_PENDIENTE:

                if (empty($datos['programada_para'])) {

                    return ['texto' => 'Instagram todavía está procesando el video: lo voy a publicar en ' . $donde . ' solo en unos minutos. Podés ver cómo va con consultar_publicaciones_en_redes.'];
                }

                return ['texto' => 'Listo: dejé programado el reel en ' . $donde . ' para el ' . $fila->programada_para->format('d/m/Y H:i') . '. Si querés cambiarlo, pedime que lo cancele.'];

            case MetaPublicacion::ESTADO_PUBLICADA:

                return ['texto' => 'Listo: publiqué el reel en ' . $donde . '.'];

            case MetaPublicacion::ESTADO_PARCIAL:

                return ['texto' => 'Se publicó en parte: salió en ' . (!empty($fila->facebook_post_id) ? 'Facebook, pero en Instagram no' : 'Instagram, pero en Facebook no') . ' (' . (string) $fila->error . '). Esta tarjeta no se vuelve a ejecutar: si querés completar el otro destino, pedime una publicación nueva sólo para ese.'];

            case MetaPublicacion::ESTADO_PUBLICANDO:

                return ['texto' => 'El reel en ' . $donde . ' se está enviando en este momento.'];

            default:

                throw new AccionIaException(422, 'No se pudo publicar el reel: ' . (string) $fila->error);
        }
    }

    /**
     * El `extra_config` del conector del dueño.
     *
     * @param  int  $owner_id
     * @param  \App\Services\Meta\MetaConexionService  $conexion
     * @return array
     */
    protected static function extra($owner_id, MetaConexionService $conexion)
    {
        $conector = $conexion->conector($owner_id);

        return $conector && is_array($conector->extra_config) ? $conector->extra_config : [];
    }

    /**
     * «Facebook», «Instagram» o «Facebook e Instagram».
     *
     * @param  array<int, string>  $destinos
     * @return string
     */
    protected static function nombre_de_destinos(array $destinos)
    {
        $nombres = [];

        foreach ($destinos as $destino) {

            $nombres[] = $destino === 'instagram' ? 'Instagram' : 'Facebook';
        }

        return implode(' e ', $nombres);
    }
}
