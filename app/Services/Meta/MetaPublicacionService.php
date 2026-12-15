<?php

namespace App\Services\Meta;

use App\Models\MetaPublicacion;
use App\Models\PlatformConnector;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Publicar, programar y cancelar posteos en la Página de Facebook y en Instagram del comercio (misión
 * meta-conexion-clientes, 10/12/2026), y llevar el historial en `meta_publicaciones`.
 *
 * Cómo se publica (contrato C7, siempre con `MetaGraphClient` y su lista blanca de escrituras):
 *   - Se pide el token de la PÁGINA con el token guardado (`GET {page}?fields=access_token`): no se guarda.
 *   - Facebook, con imagen: `POST {page}/photos` (`url`, `message`); sólo texto: `POST {page}/feed` (`message`).
 *   - Instagram (siempre con imagen): `POST {ig}/media` (`image_url`, `caption`) arma el contenedor y
 *     `POST {ig}/media_publish` (`creation_id`) lo publica.
 *   Facebook va primero. Si Facebook sale y Instagram falla queda `parcial` con el id de Facebook guardado (no
 *   se vuelve a publicar en Facebook).
 *
 * Las programadas se publican con `publicar_vencidas()` (comando `meta:publicar-programadas`, cada minuto):
 * una corrida toma la fila con `lockForUpdate` y la pasa a `publicando`, así dos corridas a la vez no publican
 * dos veces. Un fallo suma un intento (a los 3 queda `fallida`); un token vencido (190) no se reintenta y deja
 * el conector en «Reconectar».
 *
 * Contra los duplicados (ronda 3): ANTES de escribir en un destino que ya tuvo un intento previo (una fila con
 * `intentos > 0`, o una `fallida` que el dueño reconfirma) se LEE en Meta si el posteo ya salió
 * (`published_posts` de la Página, `media` de Instagram). Si salió se guarda su id y no se escribe; si la lectura
 * falla tampoco se escribe (cuenta como un intento fallido). Una respuesta 2xx sin id no se da por publicada ni
 * por no publicada: se trata como un fallo que pasa por esa verificación en el intento siguiente.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaPublicacionService
{
    /** Destinos posibles de una publicación. */
    const DESTINOS = ['facebook', 'instagram'];

    /** Largo máximo del texto (el tope de la leyenda de Instagram). */
    const MAX_TEXTO = 2200;

    /** Una programada tiene que estar al menos a tantos minutos de ahora… */
    const MINUTOS_MINIMOS = 10;

    /** …y a lo sumo a tantos días. */
    const DIAS_MAXIMOS = 90;

    /** Cuántas vencidas toma una corrida del comando (el resto sale en la corrida del minuto siguiente). */
    const TOPE_POR_CORRIDA = 20;

    /** Minutos que una fila puede estar `publicando` antes de darla por interrumpida. */
    const MINUTOS_PARA_DAR_POR_INTERRUMPIDA = 30;

    /** Código de Meta de «el contenedor de Instagram todavía se está procesando». */
    const CODIGO_CONTENEDOR_NO_LISTO = 9007;

    /** Minutos de tolerancia hacia atrás al buscar el posteo ya publicado (relojes de Meta y de acá no coinciden al segundo). */
    const MINUTOS_DE_TOLERANCIA_AL_VERIFICAR = 2;

    /** Cuántos posteos recientes se piden a Meta al verificar si ya salió. */
    const LIMITE_AL_VERIFICAR = 25;

    /* ─────────────────────────────── validar lo que pide el agente ─────────────────────────────── */

    /**
     * Valida y normaliza lo que pidió el agente para publicar o programar. No toca Graph ni la base.
     *
     * @param  array  $input  `destinos` (lista o texto), `texto`, `imagen_url`, `imagen_id`, `programar_para`. Un `imagen_id` es la
     *                        foto del chat ya resuelta por quien llama (misión meta-fotos-del-chat): cuenta como imagen para Instagram,
     *                        pero acá no se hace pública ninguna; la copia se crea al confirmar la tarjeta.
     * @param  array  $extra_config  `extra_config` del conector (Página e Instagram elegidos).
     * @return array  `['destinos' => string[], 'texto', 'imagen_url' => string|null, 'imagen_id' => int|null, 'programada_para' => Carbon|null]`
     *                o `['error' => texto para contarle al dueño]`.
     */
    public function validar_pedido(array $input, array $extra_config)
    {
        $destinos = $this->normalizar_destinos(isset($input['destinos']) ? $input['destinos'] : null);

        if (!count($destinos)) {

            return ['error' => 'Decime dónde publicar: Facebook, Instagram o los dos.'];
        }

        $texto = trim((string) (isset($input['texto']) ? $input['texto'] : ''));

        if ($texto === '') {

            return ['error' => 'Falta el texto de la publicación.'];
        }

        if (mb_strlen($texto) > self::MAX_TEXTO) {

            return ['error' => 'El texto es demasiado largo (' . mb_strlen($texto) . ' caracteres): el máximo es ' . self::MAX_TEXTO . '. Acortalo.'];
        }

        $imagen = trim((string) (isset($input['imagen_url']) ? $input['imagen_url'] : ''));

        // La foto del chat que el dueño mandó (misión meta-fotos-del-chat): su id, ya validado por quien llama.
        $imagen_id = isset($input['imagen_id']) && is_numeric($input['imagen_id']) ? (int) $input['imagen_id'] : 0;

        if ($imagen !== '' && $imagen_id > 0) {

            return ['error' => 'Elegí una sola imagen: la URL (imagen_url) o la foto que mandó el dueño por el chat (con_foto / imagen_id), no las dos.'];
        }

        if ($imagen === '' && $imagen_id <= 0 && in_array('instagram', $destinos, true)) {

            return ['error' => 'Instagram necesita una imagen: pasame la URL pública (https://) de la foto, usá la foto que el dueño mandó por el chat (con_foto: true; si no la mandó, pedile que la mande por acá), o publicá sólo en Facebook.'];
        }

        if ($imagen !== '' && !$this->es_url_https($imagen)) {

            return ['error' => 'La imagen tiene que ser una URL pública que empiece con https:// (Meta la descarga desde ahí). Esa no sirve.'];
        }

        if (in_array('facebook', $destinos, true) && empty($extra_config['pagina_id'])) {

            return ['error' => 'No hay una Página de Facebook elegida: el dueño tiene que elegirla en Integraciones → Facebook e Instagram.'];
        }

        if (in_array('instagram', $destinos, true) && empty($extra_config['instagram_id'])) {

            return ['error' => 'La Página elegida no tiene una cuenta de Instagram vinculada: vinculala en Meta o elegí otra Página en Integraciones → Facebook e Instagram.'];
        }

        $cuando = null;

        if (isset($input['programar_para']) && trim((string) $input['programar_para']) !== '') {

            $cuando = $this->interpretar_fecha($input['programar_para']);

            if (is_null($cuando)) {

                return ['error' => 'No entendí la fecha para programar: usá AAAA-MM-DD HH:MM (hora de Argentina).'];
            }

            $ahora = Carbon::now();

            if ($cuando->lt($ahora->copy()->addMinutes(self::MINUTOS_MINIMOS))) {

                return ['error' => 'La fecha para programar ya pasó o está a menos de ' . self::MINUTOS_MINIMOS . ' minutos de ahora (son las ' . $ahora->format('d/m/Y H:i') . '). Elegí un momento más adelante, o publicala ahora.'];
            }

            if ($cuando->gt($ahora->copy()->addDays(self::DIAS_MAXIMOS))) {

                return ['error' => 'Sólo se puede programar hasta ' . self::DIAS_MAXIMOS . ' días hacia adelante. Elegí una fecha más cercana.'];
            }
        }

        return [
            'destinos'        => $destinos,
            'texto'           => $texto,
            'imagen_url'      => $imagen !== '' ? $imagen : null,
            'imagen_id'       => $imagen_id > 0 ? $imagen_id : null,
            'programada_para' => $cuando,
        ];
    }

    /**
     * Los destinos pedidos como lista limpia, sin repetir y siempre en el orden facebook, instagram.
     *
     * @param  mixed  $crudo  Lista (`['facebook','instagram']`) o texto (`facebook,instagram`).
     * @return array<int, string>
     */
    public function normalizar_destinos($crudo)
    {
        if (is_string($crudo)) {

            $crudo = preg_split('/[\s,;y]+/u', mb_strtolower($crudo));
        }

        if (!is_array($crudo)) {

            return [];
        }

        $pedidos = [];

        foreach ($crudo as $destino) {

            $pedidos[] = mb_strtolower(trim((string) $destino));
        }

        $lista = [];

        foreach (self::DESTINOS as $destino) {

            if (in_array($destino, $pedidos, true)) {

                $lista[] = $destino;
            }
        }

        return $lista;
    }

    /**
     * La fecha dicha por el agente, en la hora de la app (Buenos Aires), o null si no se entiende.
     *
     * @param  mixed  $valor
     * @return \Carbon\Carbon|null
     */
    protected function interpretar_fecha($valor)
    {
        try {

            return Carbon::parse((string) $valor)->setTimezone((string) config('app.timezone'));

        } catch (\Throwable $e) {

            return null;
        }
    }

    /**
     * true si es una URL https:// con host (lo único que Meta puede descargar).
     *
     * @param  string  $url
     * @return bool
     */
    protected function es_url_https($url)
    {
        $partes = parse_url($url);

        return is_array($partes)
            && isset($partes['scheme'], $partes['host'])
            && strtolower($partes['scheme']) === 'https'
            && $partes['host'] !== ''
            && strlen($url) <= 2000;
    }

    /* ─────────────────────────────── crear y publicar (al confirmar la tarjeta) ─────────────────────────────── */

    /**
     * Registra lo que el dueño confirmó y, si no es una programada, lo publica en el acto.
     *
     * Idempotente por tarjeta (`ai_message_action_id` es único): confirmar dos veces la misma tarjeta no
     * publica dos veces; si el intento anterior había fallado del todo se reintenta con la misma fila.
     *
     * @param  int  $owner_id  Dueño del comercio.
     * @param  int|null  $accion_id  La tarjeta confirmada.
     * @param  array  $datos  Lo validado por `validar_pedido()` con `programada_para` como texto o null.
     * @return \App\Models\MetaPublicacion  La fila ya procesada (publicada, parcial, fallida o pendiente si es programada).
     */
    public function registrar_y_publicar($owner_id, $accion_id, array $datos)
    {
        $fila = $accion_id ? MetaPublicacion::where('ai_message_action_id', (int) $accion_id)->first() : null;

        if ($fila && in_array($fila->estado, [MetaPublicacion::ESTADO_PUBLICADA, MetaPublicacion::ESTADO_PARCIAL, MetaPublicacion::ESTADO_PUBLICANDO, MetaPublicacion::ESTADO_PENDIENTE], true)) {

            return $fila;
        }

        // Una `fallida` que el dueño reconfirma ya tuvo un intento (pudo haber salido aunque figure fallida, p. ej.
        // tras un timeout): antes de escribir se verifica en Meta.
        $verificar_antes = (bool) $fila;

        if (!$fila) {

            $fila = new MetaPublicacion();
            $fila->user_id = (int) $owner_id;
            $fila->ai_message_action_id = $accion_id ? (int) $accion_id : null;
        }

        $fila->destinos = implode(',', $datos['destinos']);
        $fila->texto = $datos['texto'];
        $fila->imagen_url = $datos['imagen_url'];
        // Un reel (misión meta-campanas-agente, etapa E4) trae su tipo y el uuid del video; una imagen queda como siempre.
        $fila->tipo_contenido = isset($datos['tipo_contenido']) ? (string) $datos['tipo_contenido'] : MetaPublicacion::TIPO_IMAGEN;
        $fila->meta_video_uuid = isset($datos['meta_video_uuid']) ? (string) $datos['meta_video_uuid'] : null;
        $fila->programada_para = !empty($datos['programada_para']) ? Carbon::parse($datos['programada_para']) : null;
        $fila->intentos = 0;
        $fila->error = null;

        if ($fila->programada_para) {

            // Programada: no se habla con Meta hasta su hora (la toma el comando de cada minuto).
            $fila->estado = MetaPublicacion::ESTADO_PENDIENTE;
            $fila->save();

            return $fila;
        }

        $fila->estado = MetaPublicacion::ESTADO_PUBLICANDO;
        $fila->save();

        return $this->publicar($fila, true, $verificar_antes);
    }

    /**
     * Publica una fila que ya está en `publicando` (la tomó esta corrida) y deja su estado final.
     *
     * Resultados:
     *   - todo lo pedido salió → `publicada`;
     *   - salió Facebook y falló Instagram → `parcial` (con el error de Instagram); con el contenedor de Instagram
     *     «no listo» (9007) en una programada vuelve a `pendiente` para el próximo minuto, sólo para Instagram;
     *   - no salió nada → una programada suma un intento y vuelve a `pendiente` (a los 3 queda `fallida`); una
     *     publicación inmediata queda `fallida`;
     *   - token vencido (190) → `fallida` y el conector pasa a «Reconectar».
     *
     * @param  \App\Models\MetaPublicacion  $fila
     * @param  bool  $visible  false = Facebook queda sin publicar (`published=false`): sólo para la prueba real, nunca lo pide el agente.
     * @param  bool  $verificar_antes  true = la fila ya tuvo un intento aunque `intentos` valga 0 (una fallida que se reconfirma):
     *                                  se mira en Meta si el posteo ya salió antes de escribir. Con `intentos > 0` se verifica siempre.
     * @return \App\Models\MetaPublicacion
     */
    public function publicar(MetaPublicacion $fila, $visible = true, $verificar_antes = false)
    {
        // Un reel va por su propio servicio (misión meta-campanas-agente, etapa E4); lo de las imágenes no cambia.
        if ($fila->tipo_contenido === MetaPublicacion::TIPO_REEL) {

            return (new MetaVideoPublicacionService())->publicar_reel($fila, $verificar_antes);
        }

        $conexion = new MetaConexionService();

        $conector = $conexion->conector($fila->user_id);

        $falla = $conexion->falla_si_no_usable($conector);

        if ($falla) {

            return $this->cerrar_fallida($fila, $falla['message']);
        }

        $extra = is_array($conector->extra_config) ? $conector->extra_config : [];
        $destinos = $fila->destinos_como_lista();
        $es_programada = !is_null($fila->programada_para);

        // ¿Hubo un intento antes? Entonces el posteo pudo haber salido aunque acá figure como no publicado.
        $verificar = $verificar_antes || (int) $fila->intentos > 0;

        $errores = [];
        $token_invalido = false;
        $contenedor_no_listo = false;
        $sin_respuesta = false;

        try {

            $cliente = new MetaGraphClient((string) $conector->access_token);

            if (in_array('facebook', $destinos, true) && empty($fila->facebook_post_id)) {

                try {

                    $fila->facebook_post_id = $this->publicar_en_facebook($cliente, $fila, $extra, $visible, $verificar);
                    $fila->save();

                } catch (MetaGraphException $e) {

                    $errores['facebook'] = $e;
                }
            }

            if (in_array('instagram', $destinos, true) && empty($fila->instagram_media_id) && !isset($errores['facebook'])) {

                try {

                    $fila->instagram_media_id = $this->publicar_en_instagram($cliente, $fila, $extra, $verificar);
                    $fila->save();

                } catch (MetaGraphException $e) {

                    $errores['instagram'] = $e;
                }
            }

        } catch (MetaOperacionNoPermitidaException $e) {

            // No debería pasar nunca (las rutas son las de la lista blanca): se corta y se avisa.
            Log::error('[META_PUBLICACION] ' . $e->getMessage());

            return $this->cerrar_fallida($fila, 'No se pudo publicar por un error interno. Avisá a soporte.');
        }

        foreach ($errores as $e) {

            if ($e->es_token_invalido()) {

                $token_invalido = true;
            }
        }

        foreach ($errores as $e) {

            if ($e instanceof MetaEscrituraSinRespuestaException) {

                $sin_respuesta = true;
            }
        }

        if (isset($errores['instagram']) && $errores['instagram']->meta_code() === self::CODIGO_CONTENEDOR_NO_LISTO) {

            $contenedor_no_listo = true;
        }

        $hizo_facebook = !empty($fila->facebook_post_id);
        $hizo_instagram = !empty($fila->instagram_media_id);
        $pidio_facebook = in_array('facebook', $destinos, true);
        $pidio_instagram = in_array('instagram', $destinos, true);

        $completo = (!$pidio_facebook || $hizo_facebook) && (!$pidio_instagram || $hizo_instagram);

        if ($completo) {

            $fila->estado = MetaPublicacion::ESTADO_PUBLICADA;
            $fila->error = null;
            $fila->publicada_at = Carbon::now();
            $fila->save();

            return $fila;
        }

        if ($token_invalido) {

            $conexion->marcar_para_reconectar($conector);
        }

        $texto_del_error = $this->describir_errores($errores);

        if ($hizo_facebook || $hizo_instagram) {

            // Parcial: lo que salió queda registrado y no se repite. Con el contenedor de Instagram sin procesar
            // y una programada, se vuelve a intentar sólo Instagram en la corrida siguiente.
            if ($contenedor_no_listo && $es_programada && $fila->intentos + 1 < MetaPublicacion::MAX_INTENTOS) {

                $fila->intentos = $fila->intentos + 1;
                $fila->estado = MetaPublicacion::ESTADO_PENDIENTE;
                $fila->error = $texto_del_error;
                $fila->save();

                return $fila;
            }

            $fila->estado = MetaPublicacion::ESTADO_PARCIAL;
            $fila->error = $texto_del_error;
            $fila->publicada_at = Carbon::now();
            $fila->save();

            return $fila;
        }

        // No salió nada.
        if ($sin_respuesta) {

            // Pudo haber salido igual: se cierra sin reintento automático (se duplicaría el posteo).
            return $this->cerrar_fallida($fila, $texto_del_error, MetaPublicacion::MAX_INTENTOS);
        }

        if ($token_invalido || !$es_programada) {

            return $this->cerrar_fallida($fila, $texto_del_error, 1);
        }

        $fila->intentos = $fila->intentos + 1;
        $fila->error = $texto_del_error;
        $fila->estado = $fila->intentos >= MetaPublicacion::MAX_INTENTOS ? MetaPublicacion::ESTADO_FALLIDA : MetaPublicacion::ESTADO_PENDIENTE;
        $fila->save();

        return $fila;
    }

    /**
     * Publica en la Página de Facebook (con imagen por `photos`, sólo texto por `feed`) y devuelve el id del posteo.
     *
     * @param  \App\Services\Meta\MetaGraphClient  $cliente  Con el token del comercio.
     * @param  \App\Models\MetaPublicacion  $fila
     * @param  array  $extra  `extra_config` del conector.
     * @param  bool  $visible
     * @param  bool  $verificar  true = antes de escribir se mira en la Página si el posteo ya salió (y si salió se devuelve su id).
     * @return string
     *
     * @throws MetaGraphException  Incluye no poder verificar y una respuesta sin id.
     */
    protected function publicar_en_facebook(MetaGraphClient $cliente, MetaPublicacion $fila, array $extra, $visible, $verificar = false)
    {
        $pagina_id = (string) $extra['pagina_id'];

        // El token de la Página se pide en el momento: un solo secreto guardado por comercio.
        $pagina = $cliente->get($pagina_id, ['fields' => 'access_token']);

        if (empty($pagina['access_token']) || !is_string($pagina['access_token'])) {

            throw new MetaGraphException('Meta no entregó el acceso a la Página para publicar.', 0);
        }

        $de_pagina = new MetaGraphClient($pagina['access_token']);

        if ($verificar) {

            $ya_publicado = $this->buscar_posteo_ya_publicado($de_pagina, $fila, $pagina_id . '/published_posts', 'id,message,created_time', 'message', 'created_time', 'Facebook', 'Página de Facebook');

            if (!is_null($ya_publicado)) {

                return $ya_publicado;
            }
        }

        if (!empty($fila->imagen_url)) {

            $datos = ['url' => $fila->imagen_url, 'message' => $fila->texto];

            if (!$visible) {

                $datos['published'] = false;
            }

            $respuesta = $this->escribir($de_pagina, $pagina_id . '/photos', $datos);

            // `post_id` es el id del posteo en el muro (`<página>_<n>`); `id` es el de la foto.
            return $this->id_de_la_respuesta(!empty($respuesta['post_id']) ? $respuesta['post_id'] : (isset($respuesta['id']) ? $respuesta['id'] : ''), 'Facebook');
        }

        $datos = ['message' => $fila->texto];

        if (!$visible) {

            $datos['published'] = false;
        }

        $respuesta = $this->escribir($de_pagina, $pagina_id . '/feed', $datos);

        return $this->id_de_la_respuesta(isset($respuesta['id']) ? $respuesta['id'] : '', 'Facebook');
    }

    /**
     * Publica en Instagram (contenedor y publicación) y devuelve el id del medio publicado.
     *
     * @param  \App\Services\Meta\MetaGraphClient  $cliente  Con el token del comercio.
     * @param  \App\Models\MetaPublicacion  $fila
     * @param  array  $extra  `extra_config` del conector.
     * @param  bool  $verificar  true = antes de armar nada se mira en Instagram si el medio ya salió (y si salió se devuelve su id).
     * @return string
     *
     * @throws MetaGraphException  Incluye no poder verificar y una respuesta sin id.
     */
    protected function publicar_en_instagram(MetaGraphClient $cliente, MetaPublicacion $fila, array $extra, $verificar = false)
    {
        $instagram_id = (string) $extra['instagram_id'];

        if ($verificar) {

            $ya_publicado = $this->buscar_posteo_ya_publicado($cliente, $fila, $instagram_id . '/media', 'id,caption,timestamp', 'caption', 'timestamp', 'Instagram', 'cuenta de Instagram');

            if (!is_null($ya_publicado)) {

                return $ya_publicado;
            }
        }

        $contenedor = $cliente->post($instagram_id . '/media', ['image_url' => $fila->imagen_url, 'caption' => $fila->texto]);

        if (empty($contenedor['id'])) {

            throw new MetaGraphException('Instagram no armó la publicación.', 0);
        }

        // Instagram procesa la imagen del contenedor aparte: publicarlo antes de que termine falla o sale a medias.
        $this->esperar_contenedor($cliente, (string) $contenedor['id']);

        $publicado = $this->escribir($cliente, $instagram_id . '/media_publish', ['creation_id' => (string) $contenedor['id']]);

        return $this->id_de_la_respuesta(isset($publicado['id']) ? $publicado['id'] : '', 'Instagram');
    }

    /**
     * El id que devolvió Meta al publicar, o un error si no vino.
     *
     * Una respuesta 2xx sin id es ambigua: Meta pudo haber publicado igual. Guardar '' como si fuera un resultado
     * dejaba la fila como «no publicada» y el reintento siguiente duplicaba el posteo; ahora se corta con un error
     * común (suma un intento) y el intento siguiente VERIFICA en Meta antes de escribir.
     *
     * @param  mixed  $id  Lo que trajo la respuesta (puede ser vacío).
     * @param  string  $destino  «Facebook» o «Instagram», para el mensaje.
     * @return string
     *
     * @throws MetaGraphException  Si no hay id.
     */
    protected function id_de_la_respuesta($id, $destino)
    {
        $id = trim((string) $id);

        if ($id === '') {

            throw new MetaGraphException('Meta respondió sin confirmar la publicación en ' . $destino . ': revisá en tu '
                . ($destino === 'Instagram' ? 'cuenta de Instagram' : 'Página de Facebook') . ' si salió antes de pedir otra.', 200);
        }

        return $id;
    }

    /**
     * Mira en Meta si un posteo con el mismo texto ya salió (la verificación antes de reintentar).
     *
     * Pide los últimos posteos (`GET <ruta>?fields=…&limit=25`) y devuelve el id del primero cuyo texto (sin
     * espacios en los bordes) es el de la fila y que se creó desde 2 minutos antes de la referencia: la hora
     * programada o, si no es una programada, la de creación de la fila. Un posteo igual pero más viejo (de otra vez)
     * no cuenta.
     *
     * Si la lectura falla NO se sigue (no se sabe si salió): se lanza un error claro que cuenta como un intento
     * fallido. El token vencido (190) se deja pasar tal cual para que el flujo pida reconectar.
     *
     * @param  \App\Services\Meta\MetaGraphClient  $cliente  Con el token que puede leer esa ruta.
     * @param  \App\Models\MetaPublicacion  $fila
     * @param  string  $ruta  `<página>/published_posts` o `<instagram>/media`.
     * @param  string  $campos  Campos que se piden (`id,message,created_time`).
     * @param  string  $campo_texto  Campo con el texto (`message` o `caption`).
     * @param  string  $campo_fecha  Campo con la fecha de creación (`created_time` o `timestamp`).
     * @param  string  $destino  «Facebook» o «Instagram», para el mensaje.
     * @param  string  $lugar  Dónde tiene que mirar el dueño («Página de Facebook»), para el mensaje.
     * @return string|null  Id del posteo que ya estaba, o null si no está.
     *
     * @throws MetaGraphException  Si no se pudo consultar.
     */
    protected function buscar_posteo_ya_publicado(MetaGraphClient $cliente, MetaPublicacion $fila, $ruta, $campos, $campo_texto, $campo_fecha, $destino, $lugar)
    {
        try {

            $respuesta = $cliente->get($ruta, ['fields' => $campos, 'limit' => self::LIMITE_AL_VERIFICAR]);

        } catch (MetaGraphException $e) {

            if ($e->es_token_invalido()) {

                throw $e;
            }

            throw new MetaGraphException('No se pudo confirmar si la publicación ya salió en ' . $destino . ': revisá en tu ' . $lugar
                . ' antes de pedir otra. No se publicó nada nuevo para no duplicarlo.', $e->status(), $e->meta_code(), $e->meta_subcode());
        }

        // Referencia: la hora programada o, si salió «ya», cuándo se creó la fila; con la tolerancia hacia atrás.
        $referencia = $fila->programada_para ? $fila->programada_para : $fila->created_at;
        $desde = $referencia ? Carbon::parse($referencia)->subMinutes(self::MINUTOS_DE_TOLERANCIA_AL_VERIFICAR) : null;

        $texto_buscado = trim((string) $fila->texto);

        $posteos = isset($respuesta['data']) && is_array($respuesta['data']) ? $respuesta['data'] : [];

        foreach ($posteos as $posteo) {

            if (!is_array($posteo) || empty($posteo['id']) || !isset($posteo[$campo_texto]) || !isset($posteo[$campo_fecha])) {

                continue;
            }

            if (trim((string) $posteo[$campo_texto]) !== $texto_buscado) {

                continue;
            }

            try {

                $creado = Carbon::parse((string) $posteo[$campo_fecha]);

            } catch (\Throwable $e) {

                continue;
            }

            if (is_null($desde) || $creado->gte($desde)) {

                return (string) $posteo['id'];
            }
        }

        return null;
    }

    /**
     * Hace una escritura a Graph. Si no hubo respuesta (timeout o conexión cortada) NO se sabe si Meta la procesó:
     * se la distingue con una excepción propia para que nadie la reintente a ciegas.
     *
     * @param  \App\Services\Meta\MetaGraphClient  $cliente
     * @param  string  $ruta
     * @param  array  $datos
     * @return array
     *
     * @throws MetaEscrituraSinRespuestaException  Sin respuesta de Meta.
     * @throws MetaGraphException  Con respuesta de error de Graph.
     */
    protected function escribir(MetaGraphClient $cliente, $ruta, array $datos)
    {
        try {

            return $cliente->post($ruta, $datos);

        } catch (MetaEscrituraSinRespuestaException $e) {

            throw $e;

        } catch (MetaGraphException $e) {

            if ($e->status() === 0 && is_null($e->meta_code())) {

                throw new MetaEscrituraSinRespuestaException($e->getMessage(), 0);
            }

            throw $e;
        }
    }

    /**
     * Espera a que Instagram termine de procesar el contenedor (`GET {contenedor}?fields=status_code` hasta FINISHED).
     *
     * Tope: `services.meta.contenedor_intentos` consultas (5) con `services.meta.contenedor_espera_ms` entre una y
     * otra (2000). ERROR o EXPIRED es un fallo claro; si se agotan los intentos sin FINISHED se lanza el código 9007
     * (contenedor no listo) y NO se publica: la programada vuelve a pendiente, la inmediata avisa con honestidad.
     * Si la consulta de estado misma falla (no es un token vencido) se sigue: Meta rechaza la publicación con 9007
     * si de verdad no estaba listo, y eso ya se maneja igual.
     *
     * @param  \App\Services\Meta\MetaGraphClient  $cliente
     * @param  string  $contenedor_id
     * @return void
     *
     * @throws MetaGraphException
     */
    protected function esperar_contenedor(MetaGraphClient $cliente, $contenedor_id)
    {
        $intentos = max(1, (int) config('services.meta.contenedor_intentos', 5));
        $espera_ms = max(0, (int) config('services.meta.contenedor_espera_ms', 2000));

        for ($i = 1; $i <= $intentos; $i++) {

            try {

                $estado = $cliente->get($contenedor_id, ['fields' => 'status_code']);

            } catch (MetaGraphException $e) {

                if ($e->es_token_invalido()) {

                    throw $e;
                }

                return;
            }

            $codigo = isset($estado['status_code']) ? strtoupper((string) $estado['status_code']) : '';

            if ($codigo === 'FINISHED' || $codigo === 'PUBLISHED' || $codigo === '') {

                return;
            }

            if ($codigo === 'ERROR' || $codigo === 'EXPIRED') {

                throw new MetaGraphException('Instagram no pudo procesar la imagen (' . $codigo . '): revisá que sea una foto https pública en JPG y probá de nuevo.', 0, 0);
            }

            if ($i < $intentos && $espera_ms > 0) {

                usleep($espera_ms * 1000);
            }
        }

        throw new MetaGraphException('Instagram todavía está procesando la imagen.', 0, self::CODIGO_CONTENEDOR_NO_LISTO);
    }

    /**
     * Texto corto para el dueño con lo que falló, sin secretos: «Facebook: …. Instagram: ….».
     *
     * @param  array<string, MetaGraphException>  $errores  Por destino.
     * @return string
     */
    protected function describir_errores(array $errores)
    {
        $partes = [];

        foreach ($errores as $destino => $e) {

            $motivo = $e->es_token_invalido()
                ? 'la conexión con Meta venció, hay que volver a conectar'
                : ($e instanceof MetaEscrituraSinRespuestaException
                    ? 'Meta no respondió: revisá en tu ' . ($destino === 'instagram' ? 'cuenta de Instagram' : 'Página de Facebook') . ' si salió antes de volver a intentar'
                    : ($e->meta_code() === self::CODIGO_CONTENEDOR_NO_LISTO
                        ? 'todavía estaba procesando la imagen y no se publicó; volvé a pedirlo en un minuto'
                        : $e->getMessage()));

            $partes[] = ($destino === 'instagram' ? 'Instagram' : 'Facebook') . ': ' . $motivo;
        }

        return mb_substr(implode('. ', $partes), 0, 500);
    }

    /**
     * Deja la fila `fallida` con el motivo.
     *
     * @param  \App\Models\MetaPublicacion  $fila
     * @param  string  $motivo
     * @param  int|null  $intentos  Si viene, se fija esa cantidad (si no, se deja la que tenía).
     * @return \App\Models\MetaPublicacion
     */
    protected function cerrar_fallida(MetaPublicacion $fila, $motivo, $intentos = null)
    {
        $fila->estado = MetaPublicacion::ESTADO_FALLIDA;
        $fila->error = mb_substr((string) $motivo, 0, 500);

        if (!is_null($intentos)) {

            $fila->intentos = max((int) $fila->intentos, (int) $intentos);
        }

        $fila->save();

        return $fila;
    }

    /* ─────────────────────────────── programadas (comando por minuto) ─────────────────────────────── */

    /**
     * true si hay al menos una programada vencida esperando (el gate del Kernel: sin trabajo no arranca otro PHP).
     *
     * @param  int|null  $owner_id  Dueño de la instancia (hay bases compartidas entre comercios); null = cualquiera.
     * @return bool
     */
    public static function hay_vencidas($owner_id = null)
    {
        return MetaPublicacion::where('estado', MetaPublicacion::ESTADO_PENDIENTE)
            ->when(!is_null($owner_id), function ($consulta) use ($owner_id) {
                return $consulta->where('user_id', (int) $owner_id);
            })
            ->whereNotNull('programada_para')
            ->where('programada_para', '<=', Carbon::now()->toDateTimeString())
            ->exists();
    }

    /**
     * Publica las programadas cuya hora ya llegó (ni un minuto antes).
     *
     * Cada fila se TOMA con `lockForUpdate` dentro de una transacción corta y se pasa a `publicando`: otra corrida
     * que llegue al mismo tiempo ya no la ve `pendiente` y no la repite. Recién después, sin transacción abierta,
     * se habla con Meta. Una fila que quedó `publicando` más de media hora (el proceso murió) se da por
     * interrumpida: NO se repite sola (podría estar ya publicada), se avisa para que el dueño lo revise.
     *
     * @param  int|null  $owner_id  Dueño de la instancia (hay bases compartidas entre comercios); null = cualquiera.
     * @return int  Cuántas filas se procesaron.
     */
    public function publicar_vencidas($owner_id = null)
    {
        $this->cerrar_interrumpidas($owner_id);

        $ids = MetaPublicacion::where('estado', MetaPublicacion::ESTADO_PENDIENTE)
            ->when(!is_null($owner_id), function ($consulta) use ($owner_id) {
                return $consulta->where('user_id', (int) $owner_id);
            })
            ->whereNotNull('programada_para')
            ->where('programada_para', '<=', Carbon::now()->toDateTimeString())
            ->orderBy('programada_para')
            ->limit(self::TOPE_POR_CORRIDA)
            ->pluck('id');

        $procesadas = 0;

        foreach ($ids as $id) {

            $fila = DB::transaction(function () use ($id) {

                $candidata = MetaPublicacion::where('id', (int) $id)->lockForUpdate()->first();

                if (!$candidata || $candidata->estado !== MetaPublicacion::ESTADO_PENDIENTE) {

                    return null;
                }

                $candidata->estado = MetaPublicacion::ESTADO_PUBLICANDO;
                $candidata->save();

                return $candidata;
            });

            if (!$fila) {

                continue;
            }

            try {

                $this->publicar($fila);

            } catch (\Throwable $e) {

                // Que una fila rara no frene a las demás ni la deje trabada en `publicando`.
                Log::error('[META_PUBLICACION] falló una programada: ' . get_class($e) . ' ' . $e->getMessage());

                $this->cerrar_fallida($fila, 'No se pudo publicar por un error interno. Avisá a soporte.');
            }

            $procesadas++;
        }

        return $procesadas;
    }

    /**
     * Pasa a `fallida` las que llevan demasiado tiempo en `publicando` (el proceso que las tomó murió).
     *
     * @param  int|null  $owner_id  Dueño de la instancia; null = cualquiera.
     * @return void
     */
    protected function cerrar_interrumpidas($owner_id = null)
    {
        MetaPublicacion::where('estado', MetaPublicacion::ESTADO_PUBLICANDO)
            ->when(!is_null($owner_id), function ($consulta) use ($owner_id) {
                return $consulta->where('user_id', (int) $owner_id);
            })
            ->where('updated_at', '<', Carbon::now()->subMinutes(self::MINUTOS_PARA_DAR_POR_INTERRUMPIDA)->toDateTimeString())
            ->update([
                'estado'     => MetaPublicacion::ESTADO_FALLIDA,
                'error'      => 'La publicación se interrumpió: revisá en Facebook o Instagram si salió antes de volver a pedirla.',
                'updated_at' => Carbon::now(),
            ]);
    }

    /* ─────────────────────────────── cancelar y listar ─────────────────────────────── */

    /**
     * Cancela una publicación programada (`pendiente`) del dueño. No habla con Meta: todavía no se había enviado.
     *
     * @param  int  $owner_id  Dueño del comercio.
     * @param  int  $publicacion_id
     * @return array  `['ok' => true, 'publicacion' => ...]` o `['error' => texto]`.
     */
    public function cancelar($owner_id, $publicacion_id)
    {
        $fila = MetaPublicacion::where('user_id', (int) $owner_id)->where('id', (int) $publicacion_id)->first();

        if (!$fila) {

            return ['error' => 'No encontré esa publicación entre las de este negocio. Mirá la lista con consultar_publicaciones_en_redes.'];
        }

        $cancelada = MetaPublicacion::where('id', $fila->id)
            ->where('estado', MetaPublicacion::ESTADO_PENDIENTE)
            ->update(['estado' => MetaPublicacion::ESTADO_CANCELADA, 'updated_at' => Carbon::now()]);

        if (!$cancelada) {

            return ['error' => 'Esa publicación está "' . $fila->estado . '": sólo se pueden cancelar las programadas que todavía no salieron.'];
        }

        return ['ok' => true, 'publicacion' => $this->resumen($fila->fresh())];
    }

    /**
     * Las últimas publicaciones del dueño (las más nuevas primero).
     *
     * @param  int  $owner_id  Dueño del comercio.
     * @param  int  $limite
     * @return array<int, array<string, mixed>>
     */
    public function ultimas($owner_id, $limite = 20)
    {
        $filas = MetaPublicacion::where('user_id', (int) $owner_id)
            ->orderByDesc('id')
            ->limit((int) $limite)
            ->get();

        $lista = [];

        foreach ($filas as $fila) {

            $lista[] = $this->resumen($fila);
        }

        return $lista;
    }

    /**
     * Una publicación como la ve el agente (sin ids internos de Meta que no le sirven).
     *
     * @param  \App\Models\MetaPublicacion  $fila
     * @return array<string, mixed>
     */
    public function resumen(MetaPublicacion $fila)
    {
        return [
            'id'              => (int) $fila->id,
            'estado'          => (string) $fila->estado,
            'destinos'        => $fila->destinos_como_lista(),
            'texto'           => mb_substr((string) $fila->texto, 0, 200),
            'tiene_imagen'    => !empty($fila->imagen_url),
            'tipo'            => $fila->tipo_contenido === MetaPublicacion::TIPO_REEL ? 'reel' : 'imagen',
            'programada_para' => $fila->programada_para ? $fila->programada_para->format('Y-m-d H:i') : null,
            'publicada_at'    => $fila->publicada_at ? $fila->publicada_at->format('Y-m-d H:i') : null,
            'error'           => $fila->error,
        ];
    }
}
