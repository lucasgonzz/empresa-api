<?php

namespace App\Services\Meta;

use App\Http\Controllers\Helpers\ApiUrlHelper;
use App\Http\Controllers\Helpers\asistente_ia\AsistenteImagenHelper;
use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\FotosDeLaConversacionIaHelper;
use App\Http\Controllers\Helpers\StoragePathHelper;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\AiMessageImagen;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;

/**
 * Las fotos que Meta tiene que poder bajar (misión meta-fotos-del-chat, 15/12/2026).
 *
 * El problema: la foto que el dueño manda por el chat o por WhatsApp vive en el disco PRIVADO (`ai_message_imagenes`) y su URL
 * pide sesión, así que Meta no la puede descargar; y las fotos del chat y de los artículos se guardan en WebP, que Instagram no
 * documenta (sólo JPEG). Este servicio resuelve las dos cosas:
 *
 *   - `foto_del_chat()`: decide QUÉ foto del chat se usa y si se puede usar (del dueño, de ESTA conversación, que la mandó él,
 *     reciente y que no sea de una factura de compra ya cargada). Un `imagen_id` inválido es un error: NUNCA se usa otra foto.
 *   - `publicar_copia()`: crea una COPIA pública en JPEG con lo que documenta Meta para `image_url` (JPEG, lado mayor ≤ 1440,
 *     proporción entre 4:5 y 1.91:1, menos de 8 MB, sRGB, sin EXIF), en `storage/app/public/meta/<40 caracteres>.jpg`. Sólo se
 *     crea al CONFIRMAR: proponer no hace pública ninguna foto.
 *   - `adaptar_url_propia()`: una `imagen_url` de NUESTRO storage público (la foto de un artículo, en WebP) sale como copia JPEG;
 *     la de otro host sale igual. Nunca descarga nada ni lee fuera de `storage/app/public`.
 *   - `limpiar()`: borra las copias viejas (el comando diario `meta:limpiar-fotos-publicas`).
 *
 * 🔴 La URL de la copia es larga y aleatoria (40 caracteres), no adivinable; vive el tiempo de la programada más larga (90 días)
 * más un margen. No se loguea contenido ni rutas privadas.
 *
 * Los métodos que pueden fallar por una regla de negocio devuelven `['error' => texto]` en lugar de lanzar.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaFotoPublicaService
{
    /** Disco donde viven las copias (el público: Meta las baja por `/storage/...`). */
    const DISCO = 'public';

    /** Carpeta de las copias dentro del disco público. */
    const CARPETA = 'meta';

    /** Ancho máximo que documenta Meta para `image_url` de Instagram. */
    const LADO_MAXIMO = 1440;

    /** Calidad JPEG de la copia. */
    const CALIDAD = 90;

    /** Peso máximo que acepta Meta (8 MB). */
    const BYTES_MAXIMOS = 8388608;

    /** Proporción mínima (ancho / alto) que acepta Instagram: 4:5. */
    const PROPORCION_MINIMA = 0.8;

    /** Proporción máxima (ancho / alto) que acepta Instagram: 1.91:1. */
    const PROPORCION_MAXIMA = 1.91;

    /** Margen para que el redondeo a píxeles enteros nunca deje la copia pegada al límite. */
    const MARGEN_DE_PROPORCION = 0.005;

    /** A qué proporción mínima se completa una foto demasiado alta (un poco adentro de 4:5). */
    const PROPORCION_MINIMA_DE_SALIDA = 0.81;

    /** A qué proporción máxima se completa una foto demasiado ancha (un poco adentro de 1.91:1). */
    const PROPORCION_MAXIMA_DE_SALIDA = 1.90;

    /** Días que vive una copia antes de que la limpieza diaria la borre (una programada puede esperar 90). */
    const DIAS_DE_VIDA = 100;

    /* ─────────────────────────────── qué foto del chat se usa ─────────────────────────────── */

    /**
     * true si el pedido del modelo quiere usar una foto del chat: `con_foto` verdadero o un `imagen_id`.
     *
     * @param  array  $input  Lo que mandó el modelo.
     * @return bool
     */
    public static function pide_foto_del_chat(array $input)
    {
        if (self::hay_imagen_id($input)) {

            return true;
        }

        if (!isset($input['con_foto'])) {

            return false;
        }

        return filter_var($input['con_foto'], FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * true si el modelo mandó un `imagen_id` (aunque sea inválido: eso se resuelve después con un error, no con otra foto).
     *
     * @param  array  $input
     * @return bool
     */
    public static function hay_imagen_id(array $input)
    {
        return isset($input['imagen_id']) && $input['imagen_id'] !== '' && $input['imagen_id'] !== false;
    }

    /**
     * La foto del chat que se va a usar, ya validada.
     *
     * Con `$imagen_id` es ESA foto (aunque ya esté gestionada: un posteo y después un anuncio con la misma foto). Sin id es la más
     * nueva que el dueño mandó en esta conversación y todavía no se usó. Se exige: del dueño, de ESTA conversación, de un mensaje
     * `rol = user` (no la que dejó el asistente), de las últimas HORAS y que no haya entrado en una compra con factura confirmada.
     *
     * 🔴 Un id que no cumple es un ERROR claro: nunca se cae en «la última foto».
     *
     * @param  \App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa  $contexto  La conversación y el dueño.
     * @param  \App\Models\AiMessage|null  $mensaje  El assistant que propone (sólo hace falta sin `$imagen_id`).
     * @param  mixed  $imagen_id  El id que mandó el modelo, o null para «la más nueva sin usar».
     * @param  \Carbon\Carbon|null  $referencia  Desde cuándo se cuentan las HORAS (null = ahora). Al confirmar se pasa la fecha de la
     *                                           tarjeta, para que una tarjeta confirmada tarde no pierda la foto que ya había elegido.
     * @return array  `['foto' => AiMessageImagen]` o `['error' => texto para el modelo]`.
     */
    public function foto_del_chat(ContextoDeCargaIa $contexto, $mensaje = null, $imagen_id = null, $referencia = null)
    {
        if (is_null($contexto->conversation)) {

            return ['error' => 'La foto del chat sólo se puede usar desde una conversación con el dueño.'];
        }

        $hay_id = !is_null($imagen_id) && $imagen_id !== '' && $imagen_id !== false;

        if (!$hay_id) {

            if (!($mensaje instanceof AiMessage)) {

                return ['error' => 'No pude ver qué foto mandó el dueño en esta conversación: pedile que la mande de nuevo por acá.'];
            }

            $foto = FotosDeLaConversacionIaHelper::la_mas_nueva($contexto, $mensaje);

            if (is_null($foto)) {

                return ['error' => 'El dueño no mandó ninguna foto nueva en esta conversación (en las últimas ' . FotosDeLaConversacionIaHelper::HORAS . ' horas). Pedile que la mande por acá; si es una foto que ya usaste, pasá su imagen_id (el de la línea «[imagen_id N]» del historial).'];
            }

            return $this->sin_factura_confirmada($contexto, $foto);
        }

        $id = is_numeric($imagen_id) ? (int) $imagen_id : 0;

        // El mismo texto para «no existe», «es de otro» y «es de otra conversación»: no se cuenta qué hay en cuentas ajenas.
        $no_sirve = ['error' => 'La foto imagen_id ' . (is_scalar($imagen_id) ? (string) $imagen_id : '?') . ' no es una de las que el dueño mandó en esta conversación (o ya pasaron más de ' . FotosDeLaConversacionIaHelper::HORAS . ' horas): no usé ninguna otra. Pedile que la mande de nuevo por acá.'];

        if ($id <= 0) {

            return $no_sirve;
        }

        $foto = AiMessageImagen::where('id', $id)->where('user_id', (int) $contexto->owner_id)->first();

        if (is_null($foto)) {

            return $no_sirve;
        }

        $desde = ($referencia instanceof Carbon ? $referencia->copy() : Carbon::now())->subHours(FotosDeLaConversacionIaHelper::HORAS);

        if (is_null($foto->created_at) || Carbon::parse($foto->created_at)->lt($desde)) {

            return $no_sirve;
        }

        $del_mensaje = AiMessage::where('id', (int) $foto->ai_message_id)->first(['id', 'rol', 'ai_conversation_id']);

        if (is_null($del_mensaje) || (string) $del_mensaje->rol !== 'user' || (int) $del_mensaje->ai_conversation_id !== (int) $contexto->conversation->id) {

            return $no_sirve;
        }

        return $this->sin_factura_confirmada($contexto, $foto);
    }

    /**
     * Descarta la foto si entró en una compra con factura CONFIRMADA (miradas o páginas): es una factura, no un producto, y no
     * se publica. Una tarjeta de compra cancelada, reemplazada o sin confirmar no cuenta (mismo criterio que
     * `FotosDeLaConversacionIaHelper::es_reutilizable_para_articulo`).
     *
     * @param  \App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessageImagen  $foto
     * @return array  `['foto' => AiMessageImagen]` o `['error' => texto]`.
     */
    protected function sin_factura_confirmada(ContextoDeCargaIa $contexto, AiMessageImagen $foto)
    {
        $hermanas = FotosDeLaConversacionIaHelper::conversaciones_del_mismo_canal($contexto);

        $compras = AiMessageAction::whereIn('ai_conversation_id', $hermanas)
                                    ->where('tipo', AiMessageAction::TIPO_COMPRA_CON_FACTURA)
                                    ->where('estado', AiMessageAction::ESTADO_CONFIRMADA)
                                    ->get(['id', 'datos']);

        foreach ($compras as $compra) {

            $datos = is_array($compra->datos) ? $compra->datos : [];

            $de_la_compra = array_merge(
                isset($datos['imagen_ids']) && is_array($datos['imagen_ids']) ? $datos['imagen_ids'] : [],
                isset($datos['imagen_ids_miradas']) && is_array($datos['imagen_ids_miradas']) ? $datos['imagen_ids_miradas'] : []
            );

            if (in_array((int) $foto->id, array_map('intval', $de_la_compra), true)) {

                return ['error' => 'Esa foto (imagen_id ' . (int) $foto->id . ') es de una factura de compra que ya se cargó: no se publica. No usé ninguna otra; pedile al dueño la foto del producto.'];
            }
        }

        return ['foto' => $foto];
    }

    /**
     * Sella la foto como usada (`gestionada_at`) si todavía no lo estaba. No pisa la fecha de una ya sellada.
     *
     * @param  int  $imagen_id
     * @param  int  $owner_id
     * @return void
     */
    public function sellar($imagen_id, $owner_id)
    {
        AiMessageImagen::where('id', (int) $imagen_id)
                        ->where('user_id', (int) $owner_id)
                        ->whereNull('gestionada_at')
                        ->update(['gestionada_at' => Carbon::now()]);
    }

    /* ─────────────────────────────── la copia pública ─────────────────────────────── */

    /**
     * La copia pública (JPEG) de una foto del chat: lee el binario del disco privado y lo pasa por `publicar_copia()`.
     *
     * @param  \App\Models\AiMessageImagen  $foto
     * @return array  `['url' => https, 'nombre' => 'meta/…jpg']` o `['error' => texto]`.
     */
    public function copia_de_la_foto(AiMessageImagen $foto)
    {
        $binario = AsistenteImagenHelper::binario($foto);

        if (is_null($binario)) {

            return ['error' => 'No encuentro el archivo de la foto en este sistema: pedile al dueño que la mande de nuevo por acá.'];
        }

        return $this->publicar_copia($binario);
    }

    /**
     * Crea la copia pública de un binario: JPEG calidad 90, orientación aplicada, sin EXIF, lado mayor ≤ 1440, proporción dentro
     * de 4:5–1.91:1 (si queda afuera se completa con fondo blanco: nunca se recorta el producto), transparencia sobre blanco y
     * menos de 8 MB. Se guarda en el disco público como `meta/<40 caracteres aleatorios>.jpg`.
     *
     * @param  string  $binario  La imagen original (cualquier formato que lea Intervention: WebP, PNG, JPEG…).
     * @return array  `['url' => https, 'nombre' => 'meta/…jpg']` o `['error' => texto]`.
     */
    public function publicar_copia($binario)
    {
        $jpeg = $this->a_jpeg_para_meta((string) $binario);

        if (is_null($jpeg)) {

            return ['error' => 'No pude preparar la foto para Meta (no es una imagen que pueda leer o es demasiado pesada). Pedile al dueño que mande otra.'];
        }

        $nombre = self::CARPETA . '/' . Str::random(40) . '.jpg';

        try {

            Storage::disk(self::DISCO)->put($nombre, $jpeg);

        } catch (\Throwable $e) {

            // Sin contenido ni rutas: sólo el motivo técnico.
            Log::warning('MetaFotoPublicaService: no se pudo guardar la copia pública', ['error' => $e->getMessage()]);

            return ['error' => 'No pude guardar la foto para publicarla. Probá de nuevo en un rato.'];
        }

        $url = ApiUrlHelper::storage($nombre);

        if (strpos($url, 'https://') !== 0) {

            // Meta sólo baja de https: una copia en http no sirve y no se deja guardada.
            Storage::disk(self::DISCO)->delete($nombre);

            return ['error' => 'Esta instalación no tiene una dirección https pública para su storage, así que Meta no podría bajar la foto. Avisá a soporte.'];
        }

        return ['url' => $url, 'nombre' => $nombre];
    }

    /**
     * El binario como JPEG que Meta acepta, o null si no se pudo.
     *
     * @param  string  $binario
     * @return string|null
     */
    protected function a_jpeg_para_meta($binario)
    {
        try {

            $manager = new ImageManager();
            $imagen = $manager->make($binario);

            try {

                // Aplica la orientación del EXIF (el JPEG nuevo ya no lo lleva).
                $imagen->orientate();

            } catch (\Throwable $e) {

                // Sin EXIF legible se sigue con la imagen tal cual.
            }

            if (max($imagen->width(), $imagen->height()) > self::LADO_MAXIMO) {

                $imagen->resize(self::LADO_MAXIMO, self::LADO_MAXIMO, function ($restriccion) {

                    $restriccion->aspectRatio();
                    $restriccion->upsize();
                });
            }

            $medidas = $this->lienzo($imagen->width(), $imagen->height());

            // Todo se compone sobre blanco: completa la proporción y de paso resuelve la transparencia.
            $lienzo = $manager->canvas($medidas['ancho'], $medidas['alto'], '#ffffff');
            $lienzo->insert($imagen, 'center');

            foreach ([self::CALIDAD, 80, 70, 60] as $calidad) {

                $jpeg = (string) $lienzo->encode('jpg', $calidad);

                if (strlen($jpeg) <= self::BYTES_MAXIMOS) {

                    return $jpeg;
                }
            }

        } catch (\Throwable $e) {

            Log::warning('MetaFotoPublicaService: no se pudo convertir la foto a JPEG', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * El tamaño del lienzo final: el de la imagen si ya está dentro de 4:5–1.91:1 (con un margen para el redondeo) o, si no,
     * el que la completa hasta una proporción un poco adentro del límite. Nunca agranda el lado mayor.
     *
     * @param  int  $ancho  Ancho de la imagen ya achicada.
     * @param  int  $alto  Alto de la imagen ya achicada.
     * @return array{ancho: int, alto: int}
     */
    protected function lienzo($ancho, $alto)
    {
        $ancho = max(1, (int) $ancho);
        $alto = max(1, (int) $alto);

        $proporcion = $ancho / $alto;

        if ($proporcion < self::PROPORCION_MINIMA + self::MARGEN_DE_PROPORCION) {

            // Demasiado alta (9:16…): se ensancha con blanco a los costados.
            return ['ancho' => (int) ceil($alto * self::PROPORCION_MINIMA_DE_SALIDA), 'alto' => $alto];
        }

        if ($proporcion > self::PROPORCION_MAXIMA - self::MARGEN_DE_PROPORCION) {

            // Demasiado ancha (panorámica): se alarga con blanco arriba y abajo.
            return ['ancho' => $ancho, 'alto' => (int) ceil($ancho / self::PROPORCION_MAXIMA_DE_SALIDA)];
        }

        return ['ancho' => $ancho, 'alto' => $alto];
    }

    /* ─────────────────────────────── imagen_url propias ─────────────────────────────── */

    /**
     * Adapta una `imagen_url` que el modelo mandó: si es de NUESTRO storage público (la foto de un artículo, en WebP) sale como
     * copia JPEG; si es de otro host sale igual. Una copia que ya es nuestra (`meta/<40>.jpg`) no se vuelve a convertir.
     *
     * 🔴 Sin descargas salientes: sólo se lee el disco público local, y la ruta se confina con `StoragePathHelper::inspeccionar()`
     * (realpath, sin `..`, sin symlinks que salgan).
     *
     * @param  string  $url  Una URL https.
     * @return array  `['url' => la que va a Meta]` o `['error' => texto]` (la URL es de acá pero el archivo no está o no sirve).
     */
    public function adaptar_url_propia($url)
    {
        $nombre = $this->nombre_en_nuestro_storage($url);

        if (is_null($nombre)) {

            return ['url' => (string) $url];
        }

        if ($this->es_copia_nuestra($nombre) && Storage::disk(self::DISCO)->exists($nombre)) {

            return ['url' => (string) $url];
        }

        $binario = $this->leer_del_storage_publico($nombre);

        if (is_null($binario)) {

            return ['error' => 'La imagen ya no está en este sistema (o no se puede usar): pasame otra o pedile al dueño que mande la foto por acá.'];
        }

        $copia = $this->publicar_copia($binario);

        return isset($copia['error']) ? $copia : ['url' => $copia['url']];
    }

    /**
     * true si la URL es una copia nuestra (`meta/<40>.jpg`) que todavía existe en el disco: la que una publicación fallida ya
     * tiene y se reutiliza al reconfirmar, en lugar de acumular otra.
     *
     * @param  string|null  $url
     * @return bool
     */
    public function copia_vigente($url)
    {
        $nombre = $this->nombre_en_nuestro_storage((string) $url);

        return !is_null($nombre)
            && $this->es_copia_nuestra($nombre)
            && Storage::disk(self::DISCO)->exists($nombre);
    }

    /**
     * El nombre (relativo al disco público) al que apunta una URL si es de ESTA instalación, o null si es de otro host.
     *
     * @param  string  $url
     * @return string|null
     */
    protected function nombre_en_nuestro_storage($url)
    {
        $publica = ApiUrlHelper::url_publica_de_imagen($url);

        $prefijo = ApiUrlHelper::storage() . '/';

        if (is_null($publica) || strpos($publica, $prefijo) !== 0) {

            return null;
        }

        // Sin query ni fragmento y sin el escapado de la URL.
        return rawurldecode((string) parse_url(substr($publica, strlen($prefijo)), PHP_URL_PATH));
    }

    /**
     * true si el nombre tiene la forma de una copia nuestra.
     *
     * @param  string  $nombre
     * @return bool
     */
    protected function es_copia_nuestra($nombre)
    {
        return preg_match('#^' . self::CARPETA . '/[A-Za-z0-9]{40}\.jpg$#', (string) $nombre) === 1;
    }

    /**
     * El binario de un archivo del disco público, confinado adentro de su carpeta, o null si no existe o se sale.
     *
     * @param  string  $nombre  Relativo al disco público.
     * @return string|null
     */
    protected function leer_del_storage_publico($nombre)
    {
        try {

            $raiz = Storage::disk(self::DISCO)->path('');

            $inspeccion = StoragePathHelper::inspeccionar($raiz, $nombre);

            if (is_null($inspeccion['path'])) {

                return null;
            }

            $binario = @file_get_contents($inspeccion['path']);

        } catch (\Throwable $e) {

            return null;
        }

        return ($binario === false || $binario === '') ? null : (string) $binario;
    }

    /* ─────────────────────────────── limpieza ─────────────────────────────── */

    /**
     * Borra las copias `meta/*.jpg` de más de `$dias` días. No toca otra carpeta ni otra extensión.
     *
     * @param  int  $dias  Antigüedad mínima (por omisión DIAS_DE_VIDA).
     * @return int  Cuántas borró.
     */
    public function limpiar($dias = self::DIAS_DE_VIDA)
    {
        $corte = Carbon::now()->subDays((int) $dias)->timestamp;

        $borradas = 0;

        $disco = Storage::disk(self::DISCO);

        foreach ($disco->files(self::CARPETA) as $archivo) {

            if (!preg_match('/\.jpg$/i', $archivo)) {

                continue;
            }

            if ($disco->lastModified($archivo) < $corte) {

                $disco->delete($archivo);

                $borradas++;
            }
        }

        return $borradas;
    }
}
