<?php

namespace App\Http\Controllers\Helpers;

use App\Models\MetaGuion;
use App\Models\MetaVideo;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * El circuito del video crudo (misión meta-campanas-agente, 14/12/2026, etapa E4): el dueño graba, sube el crudo por partes y Lucas
 * lo edita. El ERP es un RELÉ: las partes de 5 MiB van derecho al admin (`/api/inbound/meta-videos…`, contrato V1 a V5) y el editado
 * se queda allá. Acá sólo vive la fila `meta_videos` con el uuid, el estado y lo que hace falta para anunciarlo.
 *
 * 🔴 Reglas:
 *  - Nada del video se guarda en `storage/` del ERP: la parte pasa del archivo temporal de PHP al pedido al admin y se descarta.
 *  - Se llama al admin con la clave saliente (`services.admin_api.inbound_key`) en `X-Admin-Api-Key`, igual que `MetaConexionService`.
 *  - Un error del admin vuelve con la forma del contrato con la SPA: 5xx o sin conexión → 502 `{error, retomable:true}`; 404 en el alta
 *    (admin sin la ruta) → 503 `{error:'La subida de videos todavía no está disponible'}`; los 4xx pasan con su status, su `code`,
 *    su `campo` y sus `faltan`.
 *  - Todo método que llama al admin devuelve `['status' => int, 'body' => array]`; el controlador sólo lo manda al navegador.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaVideoHelper
{
    /** Tope del crudo que acepta el admin: 1,5 GB. */
    const BYTES_MAXIMOS = 1610612736;

    /** Segundos de espera de las llamadas chicas al admin y de una parte de 5 MiB. */
    const TIMEOUT_DE_LLAMADA = 15;
    const TIMEOUT_DE_PARTE = 60;

    /** Cuántos videos que esperan se refrescan contra el admin al listar. */
    const TOPE_DE_REFRESCOS = 10;

    /** El texto del 503 cuando el admin todavía no tiene la subida de videos. */
    const TEXTO_SIN_SUBIDA = 'La subida de videos todavía no está disponible';

    /* ─────────────────────────────── lectura de la fila ─────────────────────────────── */

    /**
     * Un video del dueño por su uuid, o null si no existe o es de otro negocio.
     *
     * @param  int  $owner_id
     * @param  string  $uuid
     * @return \App\Models\MetaVideo|null
     */
    public static function del_dueno($owner_id, $uuid)
    {
        return MetaVideo::where('owner_id', (int) $owner_id)->where('uuid', (string) $uuid)->first();
    }

    /**
     * El video como lo ve la SPA (y el agente): el recurso del contrato.
     *
     * @param  \App\Models\MetaVideo  $video
     * @return array<string, mixed>
     */
    public static function resumen(MetaVideo $video)
    {
        $guion = $video->guion();

        return [
            'id'                        => (int) $video->id,
            'uuid'                      => (string) $video->uuid,
            'nombre_archivo'            => (string) $video->nombre_archivo,
            'mime'                      => $video->mime,
            'bytes'                     => (int) $video->bytes,
            'estado'                    => (string) $video->estado,
            'etapa'                     => $video->etapa,
            'nota'                      => $video->nota,
            'meta_guion_id'             => $video->meta_guion_id ? (int) $video->meta_guion_id : null,
            'guion'                     => $guion ? ['id' => (int) $guion->id, 'titulo' => (string) $guion->titulo, 'texto' => (string) $guion->texto, 'etapa' => (string) $guion->etapa] : null,
            'parte_bytes'               => (int) $video->parte_bytes,
            'partes_totales'            => (int) $video->partes_totales,
            'editado_bytes'             => is_null($video->editado_bytes) ? null : (int) $video->editado_bytes,
            'editado_duracion_segundos' => is_null($video->editado_duracion_segundos) ? null : (int) $video->editado_duracion_segundos,
            'meta_ad_video_id'          => $video->meta_ad_video_id,
            'created_at'                => $video->created_at ? $video->created_at->toDateTimeString() : null,
            'updated_at'                => $video->updated_at ? $video->updated_at->toDateTimeString() : null,
        ];
    }

    /**
     * Los videos del dueño, el más nuevo primero. Los que esperan novedades (subiendo, en cola, editando) se refrescan contra el admin
     * (hasta 10); si el admin no contesta se devuelve lo que había.
     *
     * @param  int  $owner_id
     * @return array<int, array<string, mixed>>
     */
    public static function listar($owner_id)
    {
        $filas = MetaVideo::where('owner_id', (int) $owner_id)->orderByDesc('created_at')->orderByDesc('id')->get();

        $refrescados = 0;

        foreach ($filas as $fila) {

            if ($refrescados >= self::TOPE_DE_REFRESCOS || !in_array($fila->estado, MetaVideo::ESTADOS_QUE_ESPERAN, true)) {

                continue;
            }

            $refrescados++;

            self::refrescar($fila);
        }

        $videos = [];

        foreach ($filas as $fila) {

            $videos[] = self::resumen($fila);
        }

        return $videos;
    }

    /**
     * Le pregunta al admin (V4) cómo va un video y guarda el estado. Si el admin no contesta no cambia nada.
     *
     * @param  \App\Models\MetaVideo  $video
     * @return array|null  El cuerpo de V4, o null si no se pudo leer.
     */
    public static function refrescar(MetaVideo $video)
    {
        $respuesta = self::llamar('GET', '/' . $video->uuid);

        if ($respuesta['status'] !== 200) {

            return null;
        }

        self::aplicar_estado($video, $respuesta['body']);

        return $respuesta['body'];
    }

    /**
     * Guarda en la fila lo que dijo el admin (V4 o el aviso V6): estado, nota y datos del editado.
     *
     * @param  \App\Models\MetaVideo  $video
     * @param  array  $datos  `estado`, `nota`, `editado {bytes, duracion_segundos}` o `bytes` y `duracion_segundos` sueltos.
     * @return void
     */
    public static function aplicar_estado(MetaVideo $video, array $datos)
    {
        if (isset($datos['estado']) && in_array((string) $datos['estado'], MetaVideo::ESTADOS, true)) {

            $video->estado = (string) $datos['estado'];
        }

        if (array_key_exists('nota', $datos) && (is_null($datos['nota']) || is_string($datos['nota']))) {

            $video->nota = is_null($datos['nota']) ? null : mb_substr($datos['nota'], 0, 2000);
        }

        $editado = isset($datos['editado']) && is_array($datos['editado']) ? $datos['editado'] : [];

        $bytes = isset($editado['bytes']) ? $editado['bytes'] : (isset($datos['bytes']) ? $datos['bytes'] : null);
        $duracion = isset($editado['duracion_segundos']) ? $editado['duracion_segundos'] : (isset($datos['duracion_segundos']) ? $datos['duracion_segundos'] : null);

        if (is_numeric($bytes)) {

            $video->editado_bytes = (int) $bytes;
        }

        if (is_numeric($duracion)) {

            $video->editado_duracion_segundos = (int) round((float) $duracion);
        }

        if ($video->isDirty()) {

            $video->save();
        }
    }

    /* ─────────────────────────────── alta (V1) ─────────────────────────────── */

    /**
     * Da de alta el video en el admin (V1) y deja la fila. Idempotente por uuid: repetirla devuelve el estado actual (200).
     *
     * @param  int  $owner_id
     * @param  array  $input  `uuid`, `nombre_archivo`, `bytes`, `mime`, `etapa?`, `guion?`, `meta_guion_id?`.
     * @return array  `['status', 'body']` (201/200 `{video, parte_bytes, partes_totales, partes_recibidas}` o un error del contrato).
     */
    public static function alta($owner_id, array $input)
    {
        $uuid = isset($input['uuid']) ? strtolower(trim((string) $input['uuid'])) : '';
        $nombre = isset($input['nombre_archivo']) ? trim((string) $input['nombre_archivo']) : '';
        $mime = isset($input['mime']) ? strtolower(trim((string) $input['mime'])) : '';
        $bytes = isset($input['bytes']) && is_numeric($input['bytes']) ? (int) $input['bytes'] : 0;
        $etapa = isset($input['etapa']) && trim((string) $input['etapa']) !== '' ? strtolower(trim((string) $input['etapa'])) : null;
        $texto_del_guion = isset($input['guion']) && is_string($input['guion']) ? trim($input['guion']) : '';

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid) !== 1) {

            return self::error(422, 'El identificador del video (uuid) no es válido.', 'uuid');
        }

        if ($nombre === '' || mb_strlen($nombre) > 200) {

            return self::error(422, $nombre === '' ? 'Falta el nombre del archivo.' : 'El nombre del archivo es demasiado largo.', 'nombre_archivo');
        }

        if (strpos($mime, 'video/') !== 0) {

            return self::error(422, 'El archivo tiene que ser un video (MP4 o MOV).', 'mime');
        }

        if ($bytes < 1) {

            return self::error(422, 'El video está vacío.', 'bytes');
        }

        if ($bytes > self::BYTES_MAXIMOS) {

            return self::error(413, 'El video supera el tamaño máximo permitido (1,5 GB).', 'bytes', 'demasiado_grande');
        }

        if (!is_null($etapa) && !in_array($etapa, MetaGuion::ETAPAS, true)) {

            return self::error(422, 'La etapa tiene que ser una de estas: ' . implode(', ', MetaGuion::ETAPAS) . '.', 'etapa');
        }

        // El guion con el que se grabó: tiene que ser del dueño; de él salen la etapa y el texto.
        $guion = null;

        if (!empty($input['meta_guion_id'])) {

            $guion = MetaGuion::where('owner_id', (int) $owner_id)->where('id', (int) $input['meta_guion_id'])->first();

            if (!$guion) {

                return self::error(422, 'No encontré ese guion.', 'meta_guion_id');
            }

            $etapa = (string) $guion->etapa;
            $texto_del_guion = (string) $guion->texto;
        }

        $cuerpo = ['uuid' => $uuid, 'nombre_archivo' => $nombre, 'bytes' => $bytes, 'mime' => $mime];

        if (!is_null($etapa)) {

            $cuerpo['etapa'] = $etapa;
        }

        if ($texto_del_guion !== '') {

            $cuerpo['guion'] = $texto_del_guion;
        }

        $respuesta = self::llamar('POST', '', $cuerpo);

        if (!in_array($respuesta['status'], [200, 201], true)) {

            return self::traducir($respuesta, true);
        }

        $plan = $respuesta['body'];

        $video = MetaVideo::where('owner_id', (int) $owner_id)->where('uuid', $uuid)->first();

        if (!$video) {

            $video = new MetaVideo(['owner_id' => (int) $owner_id, 'uuid' => $uuid]);
        }

        $video->nombre_archivo = $nombre;
        $video->mime = $mime;
        $video->bytes = $bytes;
        $video->etapa = $etapa;
        $video->meta_guion_id = $guion ? (int) $guion->id : $video->meta_guion_id;
        $video->parte_bytes = isset($plan['parte_bytes']) ? (int) $plan['parte_bytes'] : (int) $video->parte_bytes;
        $video->partes_totales = isset($plan['partes_totales']) ? (int) $plan['partes_totales'] : (int) $video->partes_totales;
        $video->estado = isset($plan['estado']) && in_array((string) $plan['estado'], MetaVideo::ESTADOS, true) ? (string) $plan['estado'] : MetaVideo::ESTADO_SUBIENDO;
        $video->save();

        if ($guion && $guion->estado !== MetaGuion::ESTADO_GRABADO) {

            $guion->estado = MetaGuion::ESTADO_GRABADO;
            $guion->save();
        }

        return [
            'status' => $respuesta['status'],
            'body'   => [
                'video'            => self::resumen($video->fresh()),
                'parte_bytes'      => (int) $video->parte_bytes,
                'partes_totales'   => (int) $video->partes_totales,
                'partes_recibidas' => isset($plan['partes_recibidas']) && is_array($plan['partes_recibidas']) ? array_values($plan['partes_recibidas']) : [],
            ],
        ];
    }

    /* ─────────────────────────────── partes (V2) ─────────────────────────────── */

    /**
     * Reenvía una parte al admin (V2) sin guardarla en el ERP.
     *
     * @param  \App\Models\MetaVideo  $video
     * @param  mixed  $indice  Número de parte (desde 0).
     * @param  mixed  $sha256  Hash de la parte, en hexadecimal.
     * @param  \Illuminate\Http\UploadedFile|null  $archivo  La parte tal como llegó.
     * @return array  `['status', 'body']`.
     */
    public static function parte(MetaVideo $video, $indice, $sha256, $archivo)
    {
        if (!is_numeric($indice) || (int) $indice < 0 || ((int) $video->partes_totales > 0 && (int) $indice >= (int) $video->partes_totales)) {

            return self::error(422, 'El número de parte no es válido.', 'indice');
        }

        if (!is_string($sha256) || preg_match('/^[0-9a-fA-F]{64}$/', $sha256) !== 1) {

            return self::error(422, 'El hash de la parte (sha256) no es válido.', 'sha256');
        }

        if (!$archivo || !$archivo->isValid()) {

            return self::error(422, 'Falta la parte del video.', 'parte');
        }

        $contenido = file_get_contents($archivo->getRealPath());

        $respuesta = self::llamar('POST', '/' . $video->uuid . '/partes', ['indice' => (int) $indice, 'sha256' => strtolower($sha256)], self::TIMEOUT_DE_PARTE, $contenido);

        unset($contenido);

        if ($respuesta['status'] !== 200) {

            return self::traducir($respuesta);
        }

        return ['status' => 200, 'body' => [
            'indice'    => isset($respuesta['body']['indice']) ? (int) $respuesta['body']['indice'] : (int) $indice,
            'recibidas' => isset($respuesta['body']['recibidas']) ? (int) $respuesta['body']['recibidas'] : null,
        ]];
    }

    /* ─────────────────────────────── completar (V3), estado (V4), enlace (V5) ─────────────────────────────── */

    /**
     * Le dice al admin que ya están todas las partes (V3): las une y deja el video en cola de edición.
     *
     * @param  \App\Models\MetaVideo  $video
     * @return array  `['status', 'body']` (200 `{video, estado, sha256}`; 409 `{error, faltan, code}` si falta alguna parte).
     */
    public static function completar(MetaVideo $video)
    {
        $respuesta = self::llamar('POST', '/' . $video->uuid . '/completar');

        if ($respuesta['status'] !== 200) {

            return self::traducir($respuesta);
        }

        $estado = isset($respuesta['body']['estado']) ? (string) $respuesta['body']['estado'] : MetaVideo::ESTADO_EN_COLA;

        self::aplicar_estado($video, ['estado' => $estado]);

        return ['status' => 200, 'body' => [
            'video'  => self::resumen($video->fresh()),
            'estado' => $estado,
            'sha256' => isset($respuesta['body']['sha256']) ? (string) $respuesta['body']['sha256'] : null,
        ]];
    }

    /**
     * El estado del video según el admin (V4): qué partes ya tiene (para retomar) y, si ya está editado, sus datos.
     *
     * @param  \App\Models\MetaVideo  $video
     * @return array  `['status', 'body']` (200 `{video, parte_bytes, partes_totales, partes_recibidas, editado, nota}`).
     */
    public static function detalle(MetaVideo $video)
    {
        $respuesta = self::llamar('GET', '/' . $video->uuid);

        if ($respuesta['status'] !== 200) {

            return self::traducir($respuesta);
        }

        self::aplicar_estado($video, $respuesta['body']);

        $video = $video->fresh();

        $editado = isset($respuesta['body']['editado']) && is_array($respuesta['body']['editado']) ? $respuesta['body']['editado'] : null;

        return ['status' => 200, 'body' => [
            'video'            => self::resumen($video),
            'parte_bytes'      => (int) $video->parte_bytes,
            'partes_totales'   => (int) $video->partes_totales,
            'partes_recibidas' => isset($respuesta['body']['partes_recibidas']) && is_array($respuesta['body']['partes_recibidas']) ? array_values($respuesta['body']['partes_recibidas']) : [],
            'editado'          => $editado,
            'nota'             => $video->nota,
        ]];
    }

    /**
     * Pide al admin una URL firmada y de vida corta del video editado (V5), para la vista previa o para que Meta lo descargue.
     *
     * @param  \App\Models\MetaVideo  $video
     * @return array  `['status', 'body']` (200 `{url, vence_at}`; 409 `no_editado` si todavía no está).
     */
    public static function enlace(MetaVideo $video)
    {
        $respuesta = self::llamar('POST', '/' . $video->uuid . '/enlace');

        if ($respuesta['status'] !== 200 || empty($respuesta['body']['url']) || !is_string($respuesta['body']['url'])) {

            return $respuesta['status'] === 200 ? self::error(502, 'El admin no devolvió el enlace del video.', null, null, true) : self::traducir($respuesta);
        }

        return ['status' => 200, 'body' => [
            'url'      => $respuesta['body']['url'],
            'vence_at' => isset($respuesta['body']['vence_at']) ? $respuesta['body']['vence_at'] : null,
        ]];
    }

    /* ─────────────────────────────── el cliente del admin ─────────────────────────────── */

    /**
     * Hace un pedido al admin con la clave saliente. Nunca lanza: un corte de conexión vuelve como status 0.
     *
     * @param  string  $metodo  GET o POST.
     * @param  string  $ruta  Lo que va después de `/api/inbound/meta-videos` (`''`, `'/{uuid}/partes'`…).
     * @param  array  $datos  Cuerpo JSON (o campos del multipart si hay `$archivo`).
     * @param  int  $timeout  Segundos de espera.
     * @param  string|null  $archivo  Bytes de la parte (arma un multipart con el campo `parte`).
     * @return array  `['status' => int, 'body' => array]`; status 0 = sin conexión, -1 = falta la clave.
     */
    protected static function llamar($metodo, $ruta, array $datos = [], $timeout = self::TIMEOUT_DE_LLAMADA, $archivo = null)
    {
        $clave = trim((string) config('services.admin_api.inbound_key'));
        $base = rtrim((string) config('services.meta.admin_url'), '/');

        if ($clave === '' || $base === '') {

            return ['status' => -1, 'body' => []];
        }

        try {

            $pedido = Http::withHeaders(['X-Admin-Api-Key' => $clave])->acceptJson()->timeout((int) $timeout);

            $url = $base . '/api/inbound/meta-videos' . $ruta;

            if (!is_null($archivo)) {

                $respuesta = $pedido->attach('parte', $archivo, 'parte.bin')->post($url, $datos);

            } elseif ($metodo === 'GET') {

                $respuesta = $pedido->get($url);

            } else {

                $respuesta = $pedido->post($url, $datos);
            }

        } catch (ConnectionException $e) {

            return ['status' => 0, 'body' => []];

        } catch (\Throwable $e) {

            return ['status' => 0, 'body' => []];
        }

        $cuerpo = $respuesta->json();

        return ['status' => (int) $respuesta->status(), 'body' => is_array($cuerpo) ? $cuerpo : []];
    }

    /**
     * Traduce un error del admin a la forma que espera la SPA.
     *
     * @param  array  $respuesta  Lo que devolvió `llamar()`.
     * @param  bool  $es_el_alta  true en V1: un 404 ahí es un admin que todavía no tiene la subida de videos.
     * @return array  `['status', 'body']`.
     */
    protected static function traducir(array $respuesta, $es_el_alta = false)
    {
        $status = (int) $respuesta['status'];
        $cuerpo = $respuesta['body'];

        if ($status === -1) {

            return self::error(409, 'Falta configurar la conexión con ComercioCity para subir videos. Escribinos y lo resolvemos.');
        }

        if ($status === 0 || $status >= 500) {

            return self::error(502, 'No pudimos comunicarnos con ComercioCity. Probá de nuevo en un momento: lo que ya subiste no se pierde.', null, null, true);
        }

        if ($status === 401 || $status === 403) {

            return self::error(502, 'ComercioCity no aceptó la conexión de este negocio. Escribinos y lo resolvemos.', null, null, false);
        }

        if ($es_el_alta && $status === 404) {

            return ['status' => 503, 'body' => ['error' => self::TEXTO_SIN_SUBIDA]];
        }

        $texto = isset($cuerpo['error']) && is_string($cuerpo['error']) ? $cuerpo['error'] : (isset($cuerpo['message']) && is_string($cuerpo['message']) ? $cuerpo['message'] : 'ComercioCity rechazó el pedido.');

        $salida = ['error' => $texto];

        foreach (['campo', 'code', 'faltan'] as $clave) {

            if (isset($cuerpo[$clave])) {

                $salida[$clave] = $cuerpo[$clave];
            }
        }

        return ['status' => $status >= 400 ? $status : 502, 'body' => $salida];
    }

    /**
     * Un error con la forma del contrato.
     *
     * @param  int  $status
     * @param  string  $texto
     * @param  string|null  $campo
     * @param  string|null  $codigo
     * @param  bool|null  $retomable  Sólo para los 502.
     * @return array
     */
    protected static function error($status, $texto, $campo = null, $codigo = null, $retomable = null)
    {
        $cuerpo = ['error' => $texto];

        if (!is_null($campo)) {

            $cuerpo['campo'] = $campo;
        }

        if (!is_null($codigo)) {

            $cuerpo['code'] = $codigo;
        }

        if (!is_null($retomable)) {

            $cuerpo['retomable'] = (bool) $retomable;
        }

        return ['status' => $status, 'body' => $cuerpo];
    }
}
