<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\MetaPublicacion;
use App\Services\Meta\MetaConexionService;
use App\Services\Meta\MetaFotoPublicaService;
use App\Services\Meta\MetaPublicacionService;
use Carbon\Carbon;

/**
 * Publicar (o programar) un posteo en la Página de Facebook y/o en Instagram del negocio, con tarjeta de
 * confirmación (misión meta-conexion-clientes, 10/12/2026).
 *
 * 🔴 Reglas:
 *  - NUNCA se auto-confirma, tampoco en modo directo (HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES): es contenido
 *    público con la marca del cliente. Hasta el sí del dueño no sale NADA a Meta.
 *  - Se valida TODO al proponer (destinos, texto, imagen https, Instagram con imagen, fecha entre 10 minutos y 90
 *    días, Página e Instagram elegidos): lo inválido no deja tarjeta y el agente recibe el motivo.
 *  - Al confirmar se vuelve a validar (la fecha puede haber vencido mientras la tarjeta esperaba, la conexión
 *    puede haber caído, el dueño pudo cambiar de Página) y recién entonces se publica o se programa.
 *  - Confirmar dos veces la misma tarjeta no publica dos veces (la fila de `meta_publicaciones` es única por tarjeta).
 *  - Sin sí no hay publicación: el rechazo de la herramienta en un turno desatendido vive en AsistenteIaService.
 *
 * Fotos del chat (misión meta-fotos-del-chat, 15/12/2026): la herramienta acepta `con_foto` / `imagen_id` para usar una foto que el
 * dueño mandó por el chat o por WhatsApp (vive en el disco privado y Meta no la puede bajar). 🔴 AL PROPONER NO SE HACE PÚBLICA NINGUNA
 * FOTO: la tarjeta guarda `datos.imagen_id` y muestra la miniatura privada. AL CONFIRMAR se revalida la foto, se crea la copia JPEG pública
 * (MetaFotoPublicaService) y sigue el camino de siempre con esa URL. Un `imagen_id` inválido es un error: nunca se usa otra foto en
 * silencio. La foto se sella (`gestionada_at`) si la publicación queda publicada, parcial, publicando o pendiente.
 *
 * PHP 7.4: sin match, sin propiedades tipadas, sin str_contains, sin nullsafe, sin argumentos nombrados.
 */
class PropuestaPublicacionMetaIaHelper
{
    const TITULO_PUBLICAR = 'Publicar en redes';

    const TITULO_PROGRAMAR = 'Programar una publicación en redes';

    /**
     * Estados de una fila en los que la publicación ya está hecha o en camino: confirmar de nuevo la tarjeta no publica ni crea
     * copias, y la foto del chat queda sellada como usada.
     */
    const ESTADOS_EN_CAMINO = [
        MetaPublicacion::ESTADO_PUBLICADA,
        MetaPublicacion::ESTADO_PARCIAL,
        MetaPublicacion::ESTADO_PUBLICANDO,
        MetaPublicacion::ESTADO_PENDIENTE,
    ];

    const AVISO_PUBLICO = 'Es contenido público: lo va a ver cualquiera que siga la cuenta. Revisá el texto y la imagen antes de confirmar.';

    /**
     * Herramienta proponer_publicacion_en_redes.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input  destinos, texto, imagen_url, con_foto, imagen_id, programar_para, reemplaza_a
     * @return array  La respuesta de la herramienta.
     */
    public static function proponer(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input)
    {
        $conexion = new MetaConexionService();

        $conector = $conexion->conector($contexto->owner_id);

        $falla = $conexion->falla_si_no_usable($conector);

        if ($falla) {

            return RespuestaDeCargaIa::error($falla['message']);
        }

        $extra = is_array($conector->extra_config) ? $conector->extra_config : [];

        // La foto del chat, si la pidió: se resuelve y se valida ACÁ (sin hacer pública ninguna), y su id viaja en la tarjeta.
        $foto = null;

        if (MetaFotoPublicaService::pide_foto_del_chat($input)) {

            if (trim((string) (isset($input['imagen_url']) ? $input['imagen_url'] : '')) !== '') {

                return RespuestaDeCargaIa::error('Elegí una sola imagen: la URL (imagen_url) o la foto que mandó el dueño por el chat (con_foto / imagen_id), no las dos.');
            }

            $resolucion = (new MetaFotoPublicaService())->foto_del_chat(
                $contexto,
                $mensaje,
                MetaFotoPublicaService::hay_imagen_id($input) ? $input['imagen_id'] : null
            );

            if (isset($resolucion['error'])) {

                return RespuestaDeCargaIa::error($resolucion['error']);
            }

            $foto = $resolucion['foto'];

            $input['imagen_id'] = (int) $foto->id;
        }

        $pedido = (new MetaPublicacionService())->validar_pedido($input, $extra);

        if (isset($pedido['error'])) {

            return RespuestaDeCargaIa::error($pedido['error']);
        }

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

        $renglones[] = ['etiqueta' => 'Texto', 'valor' => $pedido['texto']];
        if ($foto) {

            $imagen_del_renglon = 'La que mandaste (' . FotosDeLaConversacionIaHelper::cuando_llego($foto) . ')';

        } else {

            $imagen_del_renglon = !is_null($pedido['imagen_url']) ? $pedido['imagen_url'] : 'Sin imagen';
        }

        $renglones[] = ['etiqueta' => 'Imagen', 'valor' => $imagen_del_renglon];
        $renglones[] = ['etiqueta' => 'Cuándo', 'valor' => $programada ? $programada->format('d/m/Y H:i') . ' (hora de Argentina)' : 'Apenas confirmes'];

        $datos = [
            'destinos'        => $pedido['destinos'],
            'texto'           => $pedido['texto'],
            'imagen_url'      => $pedido['imagen_url'],
            'programada_para' => $programada ? $programada->format('Y-m-d H:i:s') : null,
            'pagina_id'       => isset($extra['pagina_id']) ? (string) $extra['pagina_id'] : null,
            'instagram_id'    => isset($extra['instagram_id']) ? (string) $extra['instagram_id'] : null,
        ];

        // Sólo con foto del chat (las tarjetas de siempre quedan idénticas): su id; la copia pública se crea al confirmar.
        if ($foto) {

            $datos['imagen_id'] = (int) $foto->id;
        }

        $clave = 'publicacion_meta:' . md5(json_encode($datos));

        $presentacion = [
            'titulo'    => $programada ? self::TITULO_PROGRAMAR : self::TITULO_PUBLICAR,
            'renglones' => $renglones,
            'aviso'     => self::AVISO_PUBLICO,
        ];

        // La miniatura privada de la foto elegida (la sirve el chat con la sesión del dueño; Meta no la ve).
        if ($foto) {

            $presentacion['imagen_url'] = FotosDelMensajeIaHelper::url($foto->ai_message_id, $foto->orden);
            $presentacion['imagen_mensaje'] = ['ai_message_id' => (int) $foto->ai_message_id, 'orden' => (int) $foto->orden];
        }

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_PUBLICACION_META,
            $clave,
            $datos,
            $presentacion,
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        return AccionesIaHelper::respuesta_de_propuesta(
            $creada,
            ($programada ? 'Programar para el ' . $programada->format('d/m/Y H:i') . ' una publicación en ' : 'Publicar ahora en ') . self::nombre_de_destinos($pedido['destinos']) . '.',
            ['destinos' => $pedido['destinos'], 'programada_para' => $programada ? $programada->format('Y-m-d H:i') : null]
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

        if (empty($datos['destinos']) || !is_array($datos['destinos']) || !isset($datos['texto'])) {

            throw new AccionIaException(422, 'Esta tarjeta no tiene ninguna publicación para hacer. Pedímela de nuevo.');
        }

        $conexion = new MetaConexionService();

        $conector = $conexion->conector($contexto->owner_id);

        $falla = $conexion->falla_si_no_usable($conector);

        if ($falla) {

            throw new AccionIaException(422, $falla['message']);
        }

        $extra = is_array($conector->extra_config) ? $conector->extra_config : [];

        // Si el dueño cambió de Página mientras la tarjeta esperaba, no se publica en una que no vio.
        if ((isset($datos['pagina_id']) ? (string) $datos['pagina_id'] : '') !== (isset($extra['pagina_id']) ? (string) $extra['pagina_id'] : '')
            || (isset($datos['instagram_id']) ? (string) $datos['instagram_id'] : '') !== (isset($extra['instagram_id']) ? (string) $extra['instagram_id'] : '')) {

            throw new AccionIaException(422, 'Cambió la Página o la cuenta de Instagram elegida desde que armé esta tarjeta. Pedime la publicación de nuevo.');
        }

        $servicio = new MetaPublicacionService();

        $pedido = $servicio->validar_pedido([
            'destinos'       => $datos['destinos'],
            'texto'          => $datos['texto'],
            'imagen_url'     => isset($datos['imagen_url']) ? $datos['imagen_url'] : null,
            'imagen_id'      => isset($datos['imagen_id']) ? $datos['imagen_id'] : null,
            'programar_para' => isset($datos['programada_para']) ? $datos['programada_para'] : null,
        ], $extra);

        if (isset($pedido['error'])) {

            throw new AccionIaException(422, $pedido['error'] . ' Pedime la publicación de nuevo.');
        }

        // La fila de un intento anterior de esta misma tarjeta (confirmada dos veces o fallida que se reconfirma), si hay.
        $fila_previa = MetaPublicacion::where('ai_message_action_id', (int) $accion->id)->first();

        $ya_procesada = $fila_previa && in_array($fila_previa->estado, self::ESTADOS_EN_CAMINO, true);

        // Una tarjeta ya procesada no crea copias nuevas: registrar_y_publicar() la devuelve tal cual.
        $imagen_url = $ya_procesada ? $pedido['imagen_url'] : self::url_para_meta($contexto, $accion, $pedido, $fila_previa);

        $fila = $servicio->registrar_y_publicar($contexto->owner_id, $accion->id, [
            'destinos'        => $pedido['destinos'],
            'texto'           => $pedido['texto'],
            'imagen_url'      => $imagen_url,
            'programada_para' => $pedido['programada_para'] ? $pedido['programada_para']->format('Y-m-d H:i:s') : null,
        ]);

        // Con la foto del chat: si la publicación quedó hecha (o en camino), la foto queda usada.
        if (!empty($pedido['imagen_id']) && in_array($fila->estado, self::ESTADOS_EN_CAMINO, true)) {

            (new MetaFotoPublicaService())->sellar($pedido['imagen_id'], $contexto->owner_id);
        }

        $donde = self::nombre_de_destinos($fila->destinos_como_lista());

        switch ($fila->estado) {

            case MetaPublicacion::ESTADO_PENDIENTE:

                return ['texto' => 'Listo: dejé programada la publicación en ' . $donde . ' para el ' . $fila->programada_para->format('d/m/Y H:i') . '. Si querés cambiarla, pedime que la cancele.'];

            case MetaPublicacion::ESTADO_PUBLICADA:

                return ['texto' => 'Listo: publiqué en ' . $donde . '.'];

            case MetaPublicacion::ESTADO_PARCIAL:

                return ['texto' => 'Se publicó en parte: salió en ' . (!empty($fila->facebook_post_id) ? 'Facebook, pero en Instagram no' : 'Instagram, pero en Facebook no') . ' (' . (string) $fila->error . '). Esta tarjeta no se vuelve a ejecutar: si querés completar el otro destino, pedime una publicación nueva sólo para ese.'];

            case MetaPublicacion::ESTADO_PUBLICANDO:

                return ['texto' => 'La publicación en ' . $donde . ' se está enviando en este momento.'];

            default:

                throw new AccionIaException(422, 'No se pudo publicar: ' . (string) $fila->error);
        }
    }

    /**
     * La URL con la que sale la imagen a Meta, al confirmar: la copia JPEG pública de la foto del chat (revalidada), la copia
     * adaptada de una imagen propia (WebP del storage) o la URL de otro host tal cual. Sin imagen devuelve null.
     *
     * Reutiliza la copia de un intento anterior de la misma tarjeta si todavía existe: reconfirmar una fallida no acumula copias.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessageAction  $accion  La tarjeta que se confirma.
     * @param  array  $pedido  Lo validado por `validar_pedido()`.
     * @param  MetaPublicacion|null  $fila_previa  La fila de un intento anterior de esta tarjeta, si hay.
     * @return string|null
     *
     * @throws AccionIaException  422 si la foto ya no sirve o no se pudo preparar (la tarjeta sigue confirmable).
     */
    protected static function url_para_meta(ContextoDeCargaIa $contexto, AiMessageAction $accion, array $pedido, $fila_previa)
    {
        $fotos = new MetaFotoPublicaService();

        // Reutiliza la copia del intento anterior, salvo que la foto ya no se pueda usar (eso se revalida igual abajo).
        $copia_anterior = ($fila_previa && $fotos->copia_vigente($fila_previa->imagen_url)) ? (string) $fila_previa->imagen_url : null;

        if (!empty($pedido['imagen_id'])) {

            // Se revalida con la fecha de la tarjeta: una confirmada tarde no pierde la foto que el dueño ya había elegido.
            $resolucion = $fotos->foto_del_chat($contexto, null, $pedido['imagen_id'], $accion->created_at ? Carbon::parse($accion->created_at) : null);

            if (isset($resolucion['error'])) {

                throw new AccionIaException(422, $resolucion['error'] . ' Pedime la publicación de nuevo.');
            }

            if (!is_null($copia_anterior)) {

                return $copia_anterior;
            }

            $copia = $fotos->copia_de_la_foto($resolucion['foto']);

            if (isset($copia['error'])) {

                throw new AccionIaException(422, $copia['error']);
            }

            return $copia['url'];
        }

        if (is_null($pedido['imagen_url'])) {

            return null;
        }

        if (!is_null($copia_anterior)) {

            return $copia_anterior;
        }

        $adaptada = $fotos->adaptar_url_propia($pedido['imagen_url']);

        if (isset($adaptada['error'])) {

            throw new AccionIaException(422, $adaptada['error']);
        }

        return $adaptada['url'];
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
