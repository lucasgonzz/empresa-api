<?php

namespace App\Services\Meta;

use App\Http\Controllers\Helpers\MetaVideoHelper;
use App\Models\MetaPublicacion;
use App\Models\MetaVideo;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Publicar un REEL armado con un video editado del admin, en la Página de Facebook y/o en Instagram (misión meta-campanas-agente,
 * 14/12/2026, etapa E4).
 *
 * Hereda de `MetaPublicacionService` para reutilizar su manera de escribir en Graph, de verificar si algo ya salió y de cerrar una fila,
 * pero NO cambia nada de la publicación de imágenes: `MetaPublicacionService::publicar()` sólo delega acá cuando la fila es de tipo `reel`.
 *
 * Cómo sale un reel:
 *   1. Se pide al admin una URL firmada y de vida corta del editado (V5) EN EL MOMENTO de publicar (una programada no la guarda: vencería).
 *   2. Facebook: `POST {pagina}/videos {file_url, description}` con el token de la Página (el único secreto guardado es el del comercio).
 *   3. Instagram: `POST {ig}/media {media_type: REELS, video_url, caption}`, se espera a que el contenedor esté `FINISHED`
 *      (`services.meta.reel_intentos` × `services.meta.reel_espera_ms`) y recién entonces `POST {ig}/media_publish`.
 *   4. Si el contenedor sigue procesándose al agotar la espera NO se falla: la fila vuelve a `pendiente` unos minutos más tarde.
 *
 * 🔴 Lo escrito a Meta pasa por la lista blanca de `MetaGraphClient` (`^[0-9]+/videos$` con sólo `file_url` y `description`). Una
 * escritura sin respuesta NUNCA se reintenta sola (se duplicaría el reel): la fila queda `fallida` y se le dice al dueño que revise.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaVideoPublicacionService extends MetaPublicacionService
{
    /** Minutos que se espera para volver a intentar un reel cuyo contenedor seguía procesándose. */
    const MINUTOS_PARA_REINTENTAR_UN_REEL = 2;

    /** Una imagen cualquiera, sólo para que `validar_pedido()` (que exige imagen para Instagram) valide lo demás. */
    const IMAGEN_DE_RELLENO = 'https://reel.invalid/relleno.jpg';

    /* ─────────────────────────────── validar lo que pide el agente ─────────────────────────────── */

    /**
     * Valida el pedido de publicar un reel: el video tiene que ser del dueño y estar editado; destinos, texto y fecha se validan
     * igual que en una publicación común. No toca Graph ni el admin.
     *
     * @param  int  $owner_id
     * @param  array  $input  `video_uuid`, `destinos`, `texto`, `programar_para?`.
     * @param  array  $extra_config  `extra_config` del conector.
     * @return array  `['video' => MetaVideo, 'destinos', 'texto', 'programada_para' => Carbon|null]` o `['error' => texto]`.
     */
    public function validar_pedido_de_video($owner_id, array $input, array $extra_config)
    {
        $uuid = isset($input['video_uuid']) ? strtolower(trim((string) $input['video_uuid'])) : '';

        $video = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid) === 1
            ? MetaVideoHelper::del_dueno($owner_id, $uuid)
            : null;

        if (!$video) {

            return ['error' => 'No encontré ese video entre los de este negocio (video_uuid). Consultalos con consultar_videos_para_anuncios.'];
        }

        if ($video->estado !== MetaVideo::ESTADO_EDITADO) {

            return ['error' => 'Ese video todavía no está editado (estado: ' . $video->estado . '): sólo se puede publicar uno editado.'];
        }

        $pedido = $this->validar_pedido([
            'destinos'       => isset($input['destinos']) ? $input['destinos'] : null,
            'texto'          => isset($input['texto']) ? $input['texto'] : '',
            'imagen_url'     => self::IMAGEN_DE_RELLENO,
            'programar_para' => isset($input['programar_para']) ? $input['programar_para'] : null,
        ], $extra_config);

        if (isset($pedido['error'])) {

            return $pedido;
        }

        return [
            'video'           => $video,
            'destinos'        => $pedido['destinos'],
            'texto'           => $pedido['texto'],
            'programada_para' => $pedido['programada_para'],
        ];
    }

    /* ─────────────────────────────── publicar ─────────────────────────────── */

    /**
     * Publica una fila de tipo `reel` que ya está en `publicando` (la tomó esta corrida) y deja su estado final.
     *
     * @param  \App\Models\MetaPublicacion  $fila
     * @param  bool  $verificar_antes  true = la fila ya tuvo un intento: se mira en Meta si el reel ya salió antes de escribir.
     * @return \App\Models\MetaPublicacion
     */
    public function publicar_reel(MetaPublicacion $fila, $verificar_antes = false)
    {
        $conexion = new MetaConexionService();

        $conector = $conexion->conector($fila->user_id);

        $falla = $conexion->falla_si_no_usable($conector);

        if ($falla) {

            return $this->cerrar_fallida($fila, $falla['message']);
        }

        $extra = is_array($conector->extra_config) ? $conector->extra_config : [];

        // El video tiene que seguir siendo del dueño y estar editado; la URL firmada se pide recién ahora.
        $video = MetaVideoHelper::del_dueno($fila->user_id, (string) $fila->meta_video_uuid);

        if (!$video || $video->estado !== MetaVideo::ESTADO_EDITADO) {

            return $this->cerrar_fallida($fila, 'El video ya no está disponible o dejó de estar editado: pedime la publicación de nuevo.', MetaPublicacion::MAX_INTENTOS);
        }

        $enlace = MetaVideoHelper::enlace($video);

        if ($enlace['status'] !== 200) {

            $reintentable = in_array((int) $enlace['status'], [502, 503], true) && !empty($enlace['body']['retomable']);

            return $this->fallo_sin_salir_a_meta($fila, 'No pude pedir el video editado: ' . (isset($enlace['body']['error']) ? (string) $enlace['body']['error'] : 'sin respuesta'), $reintentable);
        }

        $url = (string) $enlace['body']['url'];

        $destinos = $fila->destinos_como_lista();
        $verificar = $verificar_antes || (int) $fila->intentos > 0;

        $errores = [];

        try {

            $cliente = new MetaGraphClient((string) $conector->access_token);

            if (in_array('facebook', $destinos, true) && empty($fila->facebook_post_id)) {

                try {

                    $fila->facebook_post_id = $this->publicar_reel_en_facebook($cliente, $fila, $extra, $url, $verificar);
                    $fila->save();

                } catch (MetaGraphException $e) {

                    $errores['facebook'] = $e;
                }
            }

            if (in_array('instagram', $destinos, true) && empty($fila->instagram_media_id) && !isset($errores['facebook'])) {

                try {

                    $fila->instagram_media_id = $this->publicar_reel_en_instagram($cliente, $fila, $extra, $url, $verificar);
                    $fila->save();

                } catch (MetaGraphException $e) {

                    $errores['instagram'] = $e;
                }
            }

        } catch (MetaOperacionNoPermitidaException $e) {

            Log::error('[META_PUBLICACION] ' . $e->getMessage());

            return $this->cerrar_fallida($fila, 'No se pudo publicar por un error interno. Avisá a soporte.');
        }

        return $this->cerrar_reel($fila, $conexion, $conector, $errores);
    }

    /**
     * Deja el estado final de un reel según lo que salió y lo que falló.
     *
     * @param  \App\Models\MetaPublicacion  $fila
     * @param  \App\Services\Meta\MetaConexionService  $conexion
     * @param  \App\Models\PlatformConnector  $conector
     * @param  array<string, \App\Services\Meta\MetaGraphException>  $errores  Por destino.
     * @return \App\Models\MetaPublicacion
     */
    protected function cerrar_reel(MetaPublicacion $fila, MetaConexionService $conexion, $conector, array $errores)
    {
        $destinos = $fila->destinos_como_lista();

        $hizo_facebook = !empty($fila->facebook_post_id);
        $hizo_instagram = !empty($fila->instagram_media_id);

        $completo = (!in_array('facebook', $destinos, true) || $hizo_facebook) && (!in_array('instagram', $destinos, true) || $hizo_instagram);

        if ($completo) {

            $fila->estado = MetaPublicacion::ESTADO_PUBLICADA;
            $fila->error = null;
            $fila->publicada_at = Carbon::now();
            $fila->save();

            return $fila;
        }

        $token_invalido = false;
        $sin_respuesta = false;

        foreach ($errores as $e) {

            $token_invalido = $token_invalido || $e->es_token_invalido();
            $sin_respuesta = $sin_respuesta || $e instanceof MetaEscrituraSinRespuestaException;
        }

        if ($token_invalido) {

            $conexion->marcar_para_reconectar($conector);
        }

        $texto = $this->describir_errores($errores);

        $no_listo = isset($errores['instagram']) && $errores['instagram']->meta_code() === self::CODIGO_CONTENEDOR_NO_LISTO;

        // El reel sigue procesándose en Instagram: no es un fallo, se vuelve a intentar en unos minutos (sólo lo que falta).
        if ($no_listo && !$token_invalido && (int) $fila->intentos + 1 < MetaPublicacion::MAX_INTENTOS) {

            $fila->intentos = (int) $fila->intentos + 1;
            $fila->estado = MetaPublicacion::ESTADO_PENDIENTE;
            $fila->programada_para = Carbon::now()->addMinutes(self::MINUTOS_PARA_REINTENTAR_UN_REEL);
            $fila->error = 'Instagram todavía está procesando el video: se vuelve a intentar en unos minutos.';
            $fila->save();

            return $fila;
        }

        if ($hizo_facebook || $hizo_instagram) {

            $fila->estado = MetaPublicacion::ESTADO_PARCIAL;
            $fila->error = $texto;
            $fila->publicada_at = Carbon::now();
            $fila->save();

            return $fila;
        }

        if ($sin_respuesta) {

            return $this->cerrar_fallida($fila, $texto, MetaPublicacion::MAX_INTENTOS);
        }

        return $this->fallo_sin_salir_a_meta($fila, $texto, !$token_invalido);
    }

    /**
     * Una falla antes de publicar (o sin que saliera nada): una programada reintentable suma un intento y vuelve a `pendiente`
     * (a los 3 queda `fallida`); lo demás queda `fallida` en el acto.
     *
     * @param  \App\Models\MetaPublicacion  $fila
     * @param  string  $motivo
     * @param  bool  $reintentable
     * @return \App\Models\MetaPublicacion
     */
    protected function fallo_sin_salir_a_meta(MetaPublicacion $fila, $motivo, $reintentable)
    {
        if (!$reintentable || is_null($fila->programada_para)) {

            return $this->cerrar_fallida($fila, $motivo, 1);
        }

        $fila->intentos = (int) $fila->intentos + 1;
        $fila->error = mb_substr((string) $motivo, 0, 500);
        $fila->estado = $fila->intentos >= MetaPublicacion::MAX_INTENTOS ? MetaPublicacion::ESTADO_FALLIDA : MetaPublicacion::ESTADO_PENDIENTE;
        $fila->save();

        return $fila;
    }

    /**
     * Publica el video en la Página de Facebook y devuelve el id.
     *
     * @param  \App\Services\Meta\MetaGraphClient  $cliente  Con el token del comercio.
     * @param  \App\Models\MetaPublicacion  $fila
     * @param  array  $extra  `extra_config` del conector.
     * @param  string  $url  La URL firmada del editado.
     * @param  bool  $verificar  true = antes de escribir se mira si el video ya salió.
     * @return string
     *
     * @throws MetaGraphException
     */
    protected function publicar_reel_en_facebook(MetaGraphClient $cliente, MetaPublicacion $fila, array $extra, $url, $verificar)
    {
        $pagina_id = (string) $extra['pagina_id'];

        $pagina = $cliente->get($pagina_id, ['fields' => 'access_token']);

        if (empty($pagina['access_token']) || !is_string($pagina['access_token'])) {

            throw new MetaGraphException('Meta no entregó el acceso a la Página para publicar.', 0);
        }

        $de_pagina = new MetaGraphClient($pagina['access_token']);

        if ($verificar) {

            $ya_publicado = $this->buscar_posteo_ya_publicado($de_pagina, $fila, $pagina_id . '/videos', 'id,description,created_time', 'description', 'created_time', 'Facebook', 'Página de Facebook');

            if (!is_null($ya_publicado)) {

                return $ya_publicado;
            }
        }

        $respuesta = $this->escribir($de_pagina, $pagina_id . '/videos', ['file_url' => $url, 'description' => $fila->texto]);

        return $this->id_de_la_respuesta(isset($respuesta['id']) ? $respuesta['id'] : '', 'Facebook');
    }

    /**
     * Publica el reel en Instagram (contenedor REELS, espera y publicación) y devuelve el id.
     *
     * @param  \App\Services\Meta\MetaGraphClient  $cliente  Con el token del comercio.
     * @param  \App\Models\MetaPublicacion  $fila
     * @param  array  $extra  `extra_config` del conector.
     * @param  string  $url  La URL firmada del editado.
     * @param  bool  $verificar  true = antes de armar nada se mira si el reel ya salió.
     * @return string
     *
     * @throws MetaGraphException
     */
    protected function publicar_reel_en_instagram(MetaGraphClient $cliente, MetaPublicacion $fila, array $extra, $url, $verificar)
    {
        $instagram_id = (string) $extra['instagram_id'];

        if ($verificar) {

            $ya_publicado = $this->buscar_posteo_ya_publicado($cliente, $fila, $instagram_id . '/media', 'id,caption,timestamp', 'caption', 'timestamp', 'Instagram', 'cuenta de Instagram');

            if (!is_null($ya_publicado)) {

                return $ya_publicado;
            }
        }

        $contenedor = $this->escribir($cliente, $instagram_id . '/media', ['media_type' => 'REELS', 'video_url' => $url, 'caption' => $fila->texto]);

        if (empty($contenedor['id'])) {

            throw new MetaGraphException('Instagram no armó la publicación del reel.', 0);
        }

        $this->esperar_reel($cliente, (string) $contenedor['id']);

        $publicado = $this->escribir($cliente, $instagram_id . '/media_publish', ['creation_id' => (string) $contenedor['id']]);

        return $this->id_de_la_respuesta(isset($publicado['id']) ? $publicado['id'] : '', 'Instagram');
    }

    /**
     * Espera a que Instagram termine de procesar el video del contenedor (`status_code` FINISHED).
     *
     * Tope: `services.meta.reel_intentos` lecturas (18) con `services.meta.reel_espera_ms` entre una y otra (5000): un video tarda
     * bastante más que una foto. ERROR o EXPIRED es un fallo claro; si se agotan las lecturas sin FINISHED se lanza el código 9007
     * (contenedor no listo) y NO se publica: el llamador reintenta más tarde.
     *
     * @param  \App\Services\Meta\MetaGraphClient  $cliente
     * @param  string  $contenedor_id
     * @return void
     *
     * @throws MetaGraphException
     */
    protected function esperar_reel(MetaGraphClient $cliente, $contenedor_id)
    {
        $intentos = max(1, (int) config('services.meta.reel_intentos', 18));
        $espera_ms = max(0, (int) config('services.meta.reel_espera_ms', 5000));

        for ($i = 1; $i <= $intentos; $i++) {

            try {

                $estado = $cliente->get($contenedor_id, ['fields' => 'status_code']);

            } catch (MetaGraphException $e) {

                if ($e->es_token_invalido()) {

                    throw $e;
                }

                $estado = [];
            }

            $codigo = isset($estado['status_code']) ? strtoupper((string) $estado['status_code']) : '';

            if ($codigo === 'FINISHED' || $codigo === 'PUBLISHED') {

                return;
            }

            if ($codigo === 'ERROR' || $codigo === 'EXPIRED') {

                throw new MetaGraphException('Instagram no pudo procesar el video (' . $codigo . '): revisá que sea un MP4 vertical de hasta 90 segundos y probá de nuevo.', 0, 0);
            }

            if ($i < $intentos && $espera_ms > 0) {

                usleep($espera_ms * 1000);
            }
        }

        throw new MetaGraphException('Instagram todavía está procesando el video.', 0, self::CODIGO_CONTENEDOR_NO_LISTO);
    }
}
