<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiMessage;
use App\Models\AiMessageImagen;
use App\Models\Article;
use App\Models\IaImagenPedido;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Las imágenes que el agente pide para el dueño desde la app (misión app-ia-y-memoria, 29/10/2026,
 * §4 E1.7 del plan): el pedido, el tope diario, la llegada del resultado y el bloque `imagen_generada`
 * del mensaje que la muestra.
 *
 * El circuito: pedir_imagen (herramienta del agente en la app y, desde el 13/11/2026, por WhatsApp con
 * ImagenPorWhatsappIaHelper::disponible()) → pedir() deja el pedido
 * `pendiente` y el bloque → el job de respuesta guarda el mensaje y despacha
 * EnviarPedidoDeImagenAlAdminJob (C2.1) → el admin la genera por API de OpenAI y la devuelve por
 * admin-sync/ia-imagenes/{uuid}/resultado (C1.4) → recibir_resultado() la guarda y el bloque pasa a
 * `lista` con su `url` → la app, que está consultando el mensaje cada 8 s, la muestra.
 *
 * 🔴 EL BLOQUE SE ACTUALIZA EN LA BASE, CON LA FILA DEL MENSAJE TOMADA (lockForUpdate): lo pueden
 * tocar el job del envío (no_disponible) y el resultado del admin, y un leer-modificar-escribir sin
 * candado pisaría uno con el otro.
 */
class PedidosDeImagenIaHelper
{
    /** Tope por defecto de pedidos por día y por dueño (config `services.ia_imagenes.tope_diario`). */
    const TOPE_DIARIO_POR_DEFECTO = 20;

    /** Peso máximo de una imagen que devuelve el admin (contrato C1.4). */
    const MAX_MB_DEL_RESULTADO = 15;

    /** Los formatos que se aceptan del admin, por los bytes. */
    const MIMES_DEL_RESULTADO = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    const MAX_BYTES_REFERENCIA = 2 * 1024 * 1024;

    /** Lo que ve el dueño en el bloque cuando la imagen no se pudo generar. */
    const ERROR_PARA_EL_DUENO = 'No se pudo generar la imagen. Probá pedírmela de nuevo en un rato.';

    /** Lo que ve el dueño cuando el admin rechazó el pedido por el tope de imágenes del día (C2.1, 429 `tope_diario`). */
    const TOPE_PARA_EL_DUENO = 'Llegaste al tope de imágenes de hoy; probá mañana.';

    /**
     * Horas después de las cuales una imagen que sigue `pendiente` o `generando` se da por perdida: la PC
     * quedó sin terminar en la cola o sin entregar. Sin esto el bloque queda girando para siempre.
     */
    const HORAS_PARA_DARLA_POR_PERDIDA = 8;

    /** Lo que ve el dueño en el bloque de una imagen que se dio por perdida. */
    const PERDIDA_PARA_EL_DUENO = 'No pude terminar la imagen. Pedímela de nuevo.';

    /** Los estados del bloque que todavía esperan la imagen. */
    const ESTADOS_EN_CURSO = ['pendiente', 'generando'];

    /**
     * El aviso del log cuando a esta instalación le falta alguna de las variables para mandarle pedidos
     * al admin. La clave de salida se sumó en la misión agente-mejoras-diario (ver
     * falta_la_conexion_con_el_admin()); va al final para que el texto de antes siga siendo su comienzo.
     */
    const AVISO_SIN_CONEXION = 'esta instalación no tiene la conexión con el admin: ADMIN_API_URL / ADMIN_API_CLIENT_UUID / ADMIN_API_OUTBOUND_KEY';

    /** Lo que ve el dueño cuando su sistema no tiene todavía el circuito de imágenes del otro lado. */
    const NO_DISPONIBLE_PARA_EL_DUENO = 'La generación de imágenes todavía no está disponible para tu sistema.';

    /**
     * Lo que se le dice al modelo cuando el saldo de IA del mes se agotó y no se pidió la imagen (misión
     * saldo-mensual-agentes, 14/12/2026). Sin plata, sin números: el agente se lo cuenta al dueño con sus palabras.
     */
    const SALDO_AGOTADO_PARA_EL_MODELO = 'No se pidió la imagen: se usó todo el saldo de IA del mes. Las imágenes vuelven el mes que viene; si la persona necesita más, que le escriba a soporte para ampliarlo. Contáselo en una línea, sin prometer otra cosa.';

    /** Tope de un consumo informado por el admin: una imagen cuesta centavos; más que esto es un dato roto. */
    const MAX_COSTO_USD_DEL_CONSUMO = 5;

    /** Tope de tokens de un consumo informado (una imagen usa unos miles). */
    const MAX_TOKENS_DEL_CONSUMO = 10000000;

    /** Los contadores de tokens que puede traer el consumo del admin (todos opcionales). */
    const TOKENS_DEL_CONSUMO = ['input_tokens', 'output_tokens', 'input_text_tokens', 'input_image_tokens', 'output_image_tokens'];

    /**
     * El tope diario configurado.
     *
     * @return int
     */
    public static function tope_diario(): int
    {
        $tope = (int) config('services.ia_imagenes.tope_diario', self::TOPE_DIARIO_POR_DEFECTO);

        return $tope > 0 ? $tope : self::TOPE_DIARIO_POR_DEFECTO;
    }

    /**
     * Cuántos pedidos hizo hoy el dueño (los que no llegaron al admin no cuentan).
     *
     * @param  int  $owner_id
     * @return int
     */
    public static function pedidos_de_hoy($owner_id): int
    {
        return IaImagenPedido::where('user_id', (int) $owner_id)
            ->where('created_at', '>=', Carbon::today())
            ->where('estado', '<>', IaImagenPedido::ESTADO_NO_DISPONIBLE)
            ->count();
    }

    /**
     * Crea el pedido (lo que hace la herramienta pedir_imagen). Devuelve
     * `['pedido' => IaImagenPedido|null, 'bloque' => array|null, 'texto' => string]`: con pedido, el
     * texto es lo que se le contesta al modelo; sin él (tope, datos que faltan), el texto explica por qué
     * para que el agente se lo cuente al dueño.
     *
     * @param  int  $owner_id
     * @param  \App\Models\AiMessage|null  $assistant_message  El mensaje que va a mostrar la imagen.
     * @param  array  $input  `prompt`, `tamano`, `estilo` (lo que mandó el modelo).
     * @return array{pedido: \App\Models\IaImagenPedido|null, bloque: array|null, texto: string, es_error: bool}
     */
    public static function pedir($owner_id, $assistant_message, array $input): array
    {
        $prompt = trim((string) ($input['prompt'] ?? ''));

        if ($prompt === '') {

            return self::sin_pedido('Falta `prompt`: describí la imagen que querés que se genere.', true);
        }

        if (!($assistant_message instanceof AiMessage) || (int) $assistant_message->id <= 0) {

            return self::sin_pedido('No hay un mensaje donde mostrar la imagen.', true);
        }

        /*
         * Misión saldo-mensual-agentes: el saldo del mes también lo consumen las imágenes (su costo real llega con
         * la entrega). Con el saldo agotado no se deja ni el pedido: se corta ANTES del tope diario, porque ese
         * se renueva mañana y éste el mes que viene. Sin tope de gasto efectivo, saldo_agotado() es false.
         */
        if (TopeDeTokensHelper::saldo_agotado(User::find((int) $owner_id))) {

            return self::sin_pedido(self::SALDO_AGOTADO_PARA_EL_MODELO, false);
        }

        /*
         * 🔴 Misión asistente-diario-20261215 (U6, R7; Truvari, conv 164): «agarrá el logo de Truvari de la tienda». Si el mensaje de la persona nombra el
         * logo, el negocio tiene uno utilizable y la llamada no trae ninguna referencia ni la clave `usar_logo`, NO se gasta una generación ni se adivina
         * si quería el logo o uno nuevo: se le contesta al modelo que repita con `usar_logo` true o false.
         */
        if (!array_key_exists('usar_logo', $input) && !isset($input['imagen_id']) && !isset($input['articulo_id'])
            && self::el_mensaje_nombra_el_logo($assistant_message) && !is_null(self::logo_del_negocio($owner_id))) {

            return self::sin_pedido(
                'No se pidió la imagen todavía: la persona nombró el logo y el negocio tiene uno cargado (el de la tienda o el de la empresa). '
                . 'Volvé a llamar a pedir_imagen con usar_logo en true si quiere esa imagen como referencia, o con usar_logo en false si pide un logo nuevo o sin el cargado. '
                . 'No gastes otra pregunta con la persona: decidilo vos con lo que dijo.',
                false
            );
        }

        $tope = self::tope_diario();

        if (self::pedidos_de_hoy($owner_id) >= $tope) {

            return self::sin_pedido(
                'No se pidió la imagen: el negocio ya llegó al tope de ' . $tope . ' imágenes por día. '
                . 'Contale a la persona que mañana puede pedir más, sin prometer otra cosa.',
                false
            );
        }

        $tamano = (string) ($input['tamano'] ?? 'cuadrada');

        if (!in_array($tamano, BloquesIaHelper::TAMANOS, true)) {
            $tamano = 'cuadrada';
        }

        $estilo = trim((string) ($input['estilo'] ?? ''));

        /*
         * Misión app-ia-imagen-prometida: sin la conexión con el admin no hay a quién mandarle el pedido,
         * y eso se sabe YA, en este turno. El pedido nace `no_disponible` (queda el rastro y no cuenta para
         * el tope) y la herramienta se lo dice al modelo, para que el texto no diga «se está generando».
         */
        $sin_conexion = self::falta_la_conexion_con_el_admin();

        if ($sin_conexion) {
            Log::warning('PedidosDeImagenIaHelper: ' . self::AVISO_SIN_CONEXION . '; la imagen queda no_disponible.', [
                'owner_id' => (int) $owner_id,
            ]);
        }

        $uuid = (string) Str::uuid();
        $referencia = self::preparar_referencia($owner_id, $assistant_message, $input);
        if (isset($referencia['error'])) {
            return self::sin_pedido($referencia['error'], true);
        }
        if (isset($referencia['unidades'])) {
            $prompt = 'Cantidad exacta de unidades a mostrar: ' . $referencia['unidades'] . ".\n" . $prompt;
        }

        $datos = [
            'uuid'          => $uuid,
            'user_id'       => (int) $owner_id,
            'ai_message_id' => (int) $assistant_message->id,
            'prompt'        => mb_substr($prompt, 0, BloquesIaHelper::MAX_PROMPT),
            'tamano'        => $tamano,
            'estilo'        => $estilo === '' ? null : mb_substr($estilo, 0, 200),
            'estado'        => $sin_conexion ? IaImagenPedido::ESTADO_NO_DISPONIBLE : IaImagenPedido::ESTADO_PENDIENTE,
            'error'         => $sin_conexion ? self::AVISO_SIN_CONEXION : null,
        ];

        if (!$sin_conexion && isset($referencia['binario'])) {
            $path = 'ia_imagenes/referencias/' . (int) $owner_id . '/' . $uuid;
            if (!Storage::disk('local')->put($path, $referencia['binario'])) {
                return self::sin_pedido('No pude guardar la foto de referencia. Probá de nuevo en un momento.', false);
            }
            $datos['referencia_path'] = $path;
            $datos['article_id'] = $referencia['article_id'] ?? null;
            $datos['referencia_imagen_id'] = $referencia['imagen_id'] ?? null;
            $datos['referencia_sha256'] = hash('sha256', $referencia['binario']);
            $datos['referencia_articulo_sha256'] = $referencia['articulo_sha256'] ?? null;
        }

        try {
            $pedido = IaImagenPedido::create($datos);
        } catch (\Throwable $e) {
            if (isset($datos['referencia_path'])) {
                Storage::disk('local')->delete($datos['referencia_path']);
            }
            throw $e;
        }

        if ($sin_conexion) {

            return [
                'pedido'   => $pedido,
                'bloque'   => self::bloque_del_pedido($pedido),
                'texto'    => 'No se pudo pedir la imagen: la generación de imágenes no está disponible en este sistema. '
                    . 'Decíselo a la persona en una línea, sin prometer que se va a generar.',
                'es_error' => false,
            ];
        }

        /*
         * Misión asistente-truvari-pedidos-fallidos (C1, 13/11/2026): por WhatsApp no hay bloque que la
         * muestre. La imagen vuelve como un aviso por el mismo chat (ImagenPorWhatsappIaHelper), así que
         * la frase que se le dicta al modelo es otra: «te la mando por acá», nunca «aparece acá».
         */
        if ($assistant_message->es_de_whatsapp()) {

            return [
                'pedido'   => $pedido,
                'bloque'   => self::bloque_del_pedido($pedido),
                'texto'    => 'Listo: la imagen quedó pedida. Por WhatsApp no aparece en este mensaje: cuando esté lista le llega a la persona en otro mensaje por este mismo chat, con el link para verla. '
                    . 'Decile en una línea «' . ImagenPorWhatsappIaHelper::FRASE_PARA_EL_DUENO . '»: no prometas tiempos, no digas que ya está ni pongas un link.'
                    . (isset($referencia['nombre']) ? ' Artículo: ' . $referencia['nombre'] . '.' : '') . self::AVISO_DEL_LOGO[!empty($referencia['logo']) ? 1 : 0],
                'es_error' => false,
            ];
        }

        return [
            'pedido'   => $pedido,
            'bloque'   => self::bloque_del_pedido($pedido),
            'texto'    => 'Listo: la imagen quedó pedida y aparece sola en este mismo mensaje cuando esté lista. '
                . 'Decile a la persona en una línea «la pedí; aparece acá cuando esté lista»: no prometas tiempos, no digas que ya está ni pongas un link.'
                . (isset($referencia['nombre']) ? ' Artículo: ' . $referencia['nombre'] . '. El pedido es '
                    . $pedido->uuid . '. Después de ver la imagen, la persona puede pedirte que la agregues a la galería o la pongas como principal.' : '')
                . self::AVISO_DEL_LOGO[!empty($referencia['logo']) ? 1 : 0],
            'es_error' => false,
        ];
    }

    public static function referencia_valida($binario): bool
    {
        return is_string($binario)
            && strlen($binario) <= self::MAX_BYTES_REFERENCIA
            && isset(self::MIMES_DEL_RESULTADO[AsistenteImagenHelper::media_type($binario)]);
    }

    protected static function borrar_referencia_temporal(IaImagenPedido $pedido): void
    {
        if ($pedido->referencia_path !== null) {
            Storage::disk('local')->delete($pedido->referencia_path);
        }
    }

    /** Lo que se agrega al texto que lee el modelo según se haya usado o no el logo como referencia (índice 1 = se usó). */
    const AVISO_DEL_LOGO = ['', ' Se usó el logo del negocio como referencia de la imagen.'];

    /**
     * El logo del negocio listo para usar como referencia: el de la tienda (`online_configurations.logo_url`) y, si no sirve, el de la empresa
     * (`users.image_url`). Sólo archivos del propio almacenamiento (una URL de otro dominio nunca se descarga), de hasta 2 MB y en un formato válido.
     *
     * @param  int  $owner_id
     * @return string|null  El binario, o null si ninguno de los dos sirve.
     */
    protected static function logo_del_negocio($owner_id)
    {
        $candidatos = [
            DB::table('online_configurations')->where('user_id', (int) $owner_id)->value('logo_url'),
            DB::table('users')->where('id', (int) $owner_id)->value('image_url'),
        ];

        foreach ($candidatos as $url) {

            if (is_null($url) || trim((string) $url) === '') {

                continue;
            }

            $archivo = PropuestaFotoArticuloIaHelper::archivo_de_la_url($url);

            if (is_null($archivo['ruta'])) {

                continue;
            }

            $binario = @file_get_contents($archivo['ruta'], false, null, 0, self::MAX_BYTES_REFERENCIA + 1);

            if (self::referencia_valida($binario)) {

                return $binario;
            }
        }

        return null;
    }

    /**
     * true si el último mensaje de la persona (el que este turno contesta) nombra el logo.
     *
     * @param  AiMessage  $mensaje  El mensaje del asistente que se está generando.
     * @return bool
     */
    protected static function el_mensaje_nombra_el_logo(AiMessage $mensaje): bool
    {
        $pedido = AiMessage::where('ai_conversation_id', $mensaje->ai_conversation_id)
            ->where('rol', 'user')
            ->where('id', '<', $mensaje->id)
            ->orderBy('id', 'DESC')
            ->value('contenido');

        return preg_match('/\blogo(?:tipo)?s?\b/', mb_strtolower(Str::ascii((string) $pedido))) === 1;
    }

    /**
     * Sólo admite archivos propios y de la conversación o del artículo identificado.
     * Una referencia inválida corta el pedido para evitar cobrar una generación sin la foto.
     */
    protected static function preparar_referencia($owner_id, AiMessage $mensaje, array $input): array
    {
        // U6 de asistente-diario-20261215: el logo del negocio como referencia (excluyente con una foto de la charla y con un artículo).
        $usar_logo = isset($input['usar_logo']) && filter_var($input['usar_logo'], FILTER_VALIDATE_BOOLEAN);

        if ($usar_logo) {

            if (isset($input['imagen_id']) || isset($input['articulo_id'])) {

                return ['error' => 'usar_logo no se combina con imagen_id ni con articulo_id: elegí una sola referencia.'];
            }

            $logo = self::logo_del_negocio($owner_id);

            if (is_null($logo)) {

                return ['error' => 'El negocio no tiene un logo que pueda usar como referencia (el de la tienda o el de la empresa, propio y de hasta 2 MB). Pedile a la persona que mande la imagen del logo en este chat y usá su imagen_id.'];
            }

            return ['binario' => $logo, 'logo' => true];
        }

        $adjunto_id = filter_var($input['imagen_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $articulo_id = filter_var($input['articulo_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ((isset($input['imagen_id']) && $adjunto_id === false)
            || (isset($input['articulo_id']) && $articulo_id === false)
            || ($adjunto_id && $articulo_id)) {
            return ['error' => 'Indicá una sola referencia válida: una foto de este chat o un artículo del negocio.'];
        }

        if ($adjunto_id) {
            $imagen = AiMessageImagen::whereKey($adjunto_id)
                ->where('user_id', (int) $owner_id)
                ->whereHas('message', function ($query) use ($mensaje) {
                    $query->where('ai_conversation_id', $mensaje->ai_conversation_id)->where('rol', 'user');
                })->first();
            $binario = $imagen && $imagen->bytes <= self::MAX_BYTES_REFERENCIA ? AsistenteImagenHelper::binario($imagen) : null;

            return self::referencia_valida($binario)
                ? ['binario' => $binario]
                : ['error' => 'No puedo usar esa foto como referencia. Adjuntá una imagen JPG, PNG o WebP de hasta 2 MB en este chat.'];
        }

        if (!$articulo_id) {
            return [];
        }

        $articulo = Article::where('user_id', (int) $owner_id)->find($articulo_id);
        if ($articulo === null) {
            return ['error' => 'Ese artículo no existe entre los tuyos. Buscalo por nombre o código antes de pedir la imagen.'];
        }

        $portada = PropuestaFotoArticuloIaHelper::portada_del_articulo($articulo_id);
        $ruta = $portada ? PropuestaFotoArticuloIaHelper::archivo_de_la_imagen($portada)['ruta'] : null;
        $binario = $ruta ? @file_get_contents($ruta, false, null, 0, self::MAX_BYTES_REFERENCIA + 1) : null;
        if (!self::referencia_valida($binario)) {
            return ['error' => 'El artículo ' . $articulo->name . ' no tiene una foto propia accesible de hasta 2 MB para usar como referencia.'];
        }

        $referencia = [
            'article_id' => (int) $articulo->id,
            'imagen_id' => (int) $portada->id,
            'binario' => $binario,
            'nombre' => (string) $articulo->name,
            'articulo_sha256' => PropuestaFotoArticuloIaHelper::huella_del_articulo($articulo),
        ];
        if (($input['usar_presentacion'] ?? false) === true) {
            $unidades = self::unidades_del_articulo($articulo);
            if ($unidades === null) {
                return ['error' => 'El artículo ' . $articulo->name . ' no tiene una cantidad de unidades inequívoca. Confirmala antes de pedir la imagen.'];
            }
            $referencia['unidades'] = $unidades;
        }

        return $referencia;
    }

    protected static function unidades_del_articulo(Article $articulo): ?int
    {
        $cantidades = [(int) $articulo->presentacion, (int) $articulo->unidades_por_bulto];
        $descripcion = strip_tags((string) $articulo->descripcion);

        // Las medidas como «20 x 6 cm» no cuentan como un pack.
        preg_match_all('/\b(\d{1,3})\s*(?:botellas?|unidades?|unid\.?)\b/iu',
            $articulo->name . ' ' . $descripcion, $explicitas);
        preg_match_all('/\b(?:caja|pack|estuche|bulto)\s*(?:de\s*|x\s*)?(\d{1,3})(?!\s*(?:cm|mm|ml|litros?|kg)\b)\b/iu',
            $articulo->name . ' ' . $descripcion, $packs);
        $cantidades = array_merge($cantidades, array_map('intval', $explicitas[1]), array_map('intval', $packs[1]));
        $cantidades = array_values(array_unique(array_filter($cantidades, function ($cantidad) {
            return $cantidad > 1;
        })));

        return count($cantidades) === 1 ? $cantidades[0] : null;
    }

    /**
     * true si a esta instalación le falta lo que hace falta para mandarle un pedido al admin
     * (`services.admin_api.url`, `services.admin_api.client_uuid` o `services.admin_api.inbound_key`).
     *
     * 🔴 LA CLAVE DE SALIDA TAMBIÉN (misión agente-mejoras-diario, análisis del 30/10/2026, #6). Sin
     * `ADMIN_API_OUTBOUND_KEY` (config `services.admin_api.inbound_key`) EnviarPedidoDeImagenAlAdminJob
     * manda el pedido sin el header X-Admin-Api-Key, el admin contesta 401 y la imagen queda `fallida`
     * DESPUÉS del turno, con el texto ya prometiéndola («la pedí; aparece acá»). Mirándola acá, el
     * pedido nace `no_disponible` en el mismo turno y el texto sale honesto.
     *
     * @return bool
     */
    public static function falta_la_conexion_con_el_admin(): bool
    {
        return trim((string) config('services.admin_api.url')) === ''
            || trim((string) config('services.admin_api.client_uuid')) === ''
            || trim((string) config('services.admin_api.inbound_key')) === '';
    }

    /**
     * @param  string  $texto
     * @param  bool  $es_error
     * @return array{pedido: null, bloque: null, texto: string, es_error: bool}
     */
    protected static function sin_pedido($texto, $es_error): array
    {
        return ['pedido' => null, 'bloque' => null, 'texto' => $texto, 'es_error' => (bool) $es_error];
    }

    /**
     * El bloque `imagen_generada` de un pedido, con su estado de hoy.
     *
     * `error` es SIEMPRE un texto para el dueño, nunca el detalle técnico (ese queda en
     * ia_imagen_pedidos.error). Con `$error_para_el_dueno` se elige otro texto que el genérico (el del tope
     * diario, por ejemplo).
     *
     * @param  \App\Models\IaImagenPedido  $pedido
     * @param  string|null  $error_para_el_dueno
     * @return array<string, mixed>
     */
    public static function bloque_del_pedido(IaImagenPedido $pedido, $error_para_el_dueno = null): array
    {
        $error = null;

        if ($pedido->estado === IaImagenPedido::ESTADO_FALLIDA) {
            $error = is_null($error_para_el_dueno) ? self::ERROR_PARA_EL_DUENO : (string) $error_para_el_dueno;
        } elseif ($pedido->estado === IaImagenPedido::ESTADO_NO_DISPONIBLE) {
            $error = self::NO_DISPONIBLE_PARA_EL_DUENO;
        }

        return BloquesIaHelper::imagen([
            'uuid'   => $pedido->uuid,
            'estado' => $pedido->estado,
            'prompt' => $pedido->prompt,
            'tamano' => $pedido->tamano,
            'articulo_id' => $pedido->article_id,
            'error'  => $error,
        ]);
    }

    /**
     * Reescribe en el mensaje el bloque de este pedido con su estado actual. Con la fila del mensaje
     * tomada (ver el 🔴 del docblock de la clase). Si el mensaje no tiene el bloque (todavía no se
     * guardó, o se borró la conversación), no hace nada.
     *
     * @param  \App\Models\IaImagenPedido  $pedido
     * @param  string|null  $error_para_el_dueno  Ver bloque_del_pedido().
     * @return void
     */
    public static function actualizar_bloque(IaImagenPedido $pedido, $error_para_el_dueno = null)
    {
        if (empty($pedido->ai_message_id)) {

            return;
        }

        DB::transaction(function () use ($pedido, $error_para_el_dueno) {

            $mensaje = AiMessage::where('id', (int) $pedido->ai_message_id)->lockForUpdate()->first();

            if (is_null($mensaje)) {

                return;
            }

            $bloques = is_array($mensaje->bloques) ? $mensaje->bloques : [];
            $tocado  = false;

            foreach ($bloques as $i => $bloque) {

                if (is_array($bloque)
                    && ($bloque['tipo'] ?? '') === BloquesIaHelper::TIPO_IMAGEN
                    && (string) ($bloque['uuid'] ?? '') === (string) $pedido->uuid) {

                    $bloques[$i] = self::bloque_del_pedido($pedido, $error_para_el_dueno);
                    $tocado      = true;
                }
            }

            if ($tocado) {
                $mensaje->bloques = $bloques;
                $mensaje->save();
            }
        });
    }

    /**
     * Marca un pedido como no disponible (el admin no tiene la cola) y actualiza su bloque.
     *
     * @param  \App\Models\IaImagenPedido  $pedido
     * @param  string  $motivo
     * @return void
     */
    public static function marcar_no_disponible(IaImagenPedido $pedido, $motivo)
    {
        // Una entrega puede llegar mientras otro intento del job está consultando al admin.
        $afectadas = IaImagenPedido::whereKey($pedido->id)
            ->where('estado', IaImagenPedido::ESTADO_PENDIENTE)
            ->whereNull('enviado_al_admin_en')
            ->update([
                'estado' => IaImagenPedido::ESTADO_NO_DISPONIBLE,
                'error' => mb_substr((string) $motivo, 0, 500),
            ]);
        if (!$afectadas) {
            return;
        }

        self::borrar_referencia_temporal($pedido);
        self::actualizar_bloque($pedido->refresh());

        /* Pedida por WhatsApp: el turno prometió «te la mando por acá»; el aviso dice que no se pudo. */
        ImagenPorWhatsappIaHelper::avisar($pedido);
    }

    /**
     * Marca un pedido como fallido y actualiza su bloque. No pisa uno que ya está `lista`.
     *
     * @param  \App\Models\IaImagenPedido  $pedido
     * @param  string  $motivo  El detalle técnico (queda en el pedido, no lo ve el dueño).
     * @param  string|null  $para_el_dueno  Lo que ve el dueño en el bloque; null = el texto genérico.
     * @return void
     */
    public static function marcar_fallido(IaImagenPedido $pedido, $motivo, $para_el_dueno = null)
    {
        $afectadas = IaImagenPedido::whereKey($pedido->id)
            ->where('estado', '<>', IaImagenPedido::ESTADO_LISTA)
            ->update([
                'estado' => IaImagenPedido::ESTADO_FALLIDA,
                'error' => mb_substr((string) $motivo, 0, 500),
            ]);
        if (!$afectadas) {
            return;
        }

        self::borrar_referencia_temporal($pedido);
        self::actualizar_bloque($pedido->refresh(), $para_el_dueno);

        /* Pedida por WhatsApp: el aviso con el motivo (C1, 13/11/2026). */
        ImagenPorWhatsappIaHelper::avisar($pedido, $para_el_dueno);
    }

    /**
     * Da por fallidas las imágenes que llevan más de HORAS_PARA_DARLA_POR_PERDIDA horas `pendiente` o
     * `generando`, en los mensajes que se están por servir (lo llama el listado de mensajes y el mensaje
     * puntual). Queda PERSISTIDO: el pedido pasa a `fallida` y el bloque del mensaje a `fallida` con
     * PERDIDA_PARA_EL_DUENO, y el mensaje en memoria se refresca para que la respuesta ya lo muestre así.
     *
     * Si la imagen llega igual después (el admin la entrega tarde), recibir_resultado() la acepta y el
     * bloque pasa a `lista`.
     *
     * Barato cuando no hay nada que hacer: solo mira los mensajes que tienen un bloque de imagen en curso
     * y son más viejos que el tope. Nunca lanza: servir los mensajes es más importante.
     *
     * @param  iterable  $mensajes  AiMessage[]
     * @return void
     */
    public static function vencer_las_colgadas($mensajes)
    {
        $limite = Carbon::now()->subHours(self::HORAS_PARA_DARLA_POR_PERDIDA);

        foreach ($mensajes as $mensaje) {

            if (!($mensaje instanceof AiMessage) || is_null($mensaje->created_at) || $mensaje->created_at->gt($limite)) {
                continue;
            }

            $bloques = $mensaje->bloques;

            if (!is_array($bloques)) {
                continue;
            }

            $uuids = [];

            foreach ($bloques as $bloque) {

                if (is_array($bloque)
                    && ($bloque['tipo'] ?? '') === BloquesIaHelper::TIPO_IMAGEN
                    && in_array((string) ($bloque['estado'] ?? ''), self::ESTADOS_EN_CURSO, true)) {

                    $uuids[] = (string) ($bloque['uuid'] ?? '');
                }
            }

            if (!count($uuids)) {
                continue;
            }

            try {

                self::vencer_las_del_mensaje($mensaje, $uuids);

            } catch (\Throwable $e) {

                Log::warning('PedidosDeImagenIaHelper: no se pudieron dar por perdidas las imágenes colgadas', [
                    'ai_message_id' => $mensaje->id,
                    'error'         => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Los pedidos y los bloques de un mensaje, a `fallida` (ver vencer_las_colgadas()).
     *
     * @param  \App\Models\AiMessage  $mensaje
     * @param  array<int, string>  $uuids
     * @return void
     */
    protected static function vencer_las_del_mensaje(AiMessage $mensaje, array $uuids)
    {
        if (ColumnasDeLaAppIaHelper::hay_tabla('ia_imagen_pedidos')) {

            IaImagenPedido::whereIn('uuid', $uuids)
                ->where('ai_message_id', (int) $mensaje->id)
                ->whereIn('estado', [IaImagenPedido::ESTADO_PENDIENTE])
                ->update([
                    'estado' => IaImagenPedido::ESTADO_FALLIDA,
                    'error'  => 'se dio por perdida: más de ' . self::HORAS_PARA_DARLA_POR_PERDIDA . ' h sin resultado',
                ]);
        }

        DB::transaction(function () use ($mensaje, $uuids) {

            $fila = AiMessage::where('id', (int) $mensaje->id)->lockForUpdate()->first();

            if (is_null($fila) || !is_array($fila->bloques)) {

                return;
            }

            $bloques = $fila->bloques;
            $tocado  = false;

            foreach ($bloques as $i => $bloque) {

                if (is_array($bloque)
                    && ($bloque['tipo'] ?? '') === BloquesIaHelper::TIPO_IMAGEN
                    && in_array((string) ($bloque['uuid'] ?? ''), $uuids, true)
                    && in_array((string) ($bloque['estado'] ?? ''), self::ESTADOS_EN_CURSO, true)) {

                    $bloque['estado'] = 'fallida';
                    $bloque['url']    = null;
                    $bloque['error']  = self::PERDIDA_PARA_EL_DUENO;
                    $bloques[$i]      = $bloque;
                    $tocado           = true;
                }
            }

            if ($tocado) {
                $fila->bloques = $bloques;
                $fila->save();
            }

            /* El mensaje que se va a servir, con lo que quedó en la base (sin dejarlo "sucio"). */
            $atributos = $mensaje->getAttributes();
            $atributos['bloques'] = $fila->getAttributes()['bloques'] ?? null;
            $mensaje->setRawAttributes($atributos, true);
        });
    }

    /**
     * Cierra como fallidos los pedidos de un mensaje cuya respuesta falló: nunca se van a mostrar, y
     * así no cuentan como "en curso" ni quedan esperando para siempre.
     *
     * @param  int  $ai_message_id
     * @return void
     */
    public static function cerrar_los_del_mensaje($ai_message_id)
    {
        /* Lo llama el job en CUALQUIER respuesta que falla, también en el sistema y en WhatsApp. */
        if (!ColumnasDeLaAppIaHelper::hay_tabla('ia_imagen_pedidos')) {

            return;
        }

        try {

            IaImagenPedido::where('ai_message_id', (int) $ai_message_id)
                ->where('estado', IaImagenPedido::ESTADO_PENDIENTE)
                ->whereNull('enviado_al_admin_en')
                ->update([
                    'estado' => IaImagenPedido::ESTADO_FALLIDA,
                    'error'  => 'la respuesta del asistente falló antes de mandar el pedido',
                ]);

        } catch (\Throwable $e) {

            Log::warning('PedidosDeImagenIaHelper: no se pudieron cerrar los pedidos del mensaje', [
                'ai_message_id' => $ai_message_id,
                'error'         => $e->getMessage(),
            ]);
        }
    }

    /**
     * El motivo de rechazo de la imagen que manda el admin (texto para el 422), o null. Por los BYTES,
     * nunca por la extensión.
     *
     * @param  mixed  $imagen  UploadedFile
     * @return string|null
     */
    public static function motivo_de_rechazo_del_resultado($imagen)
    {
        if (is_null($imagen) || is_array($imagen) || !is_object($imagen) || !method_exists($imagen, 'isValid') || !$imagen->isValid()) {

            return 'Falta la imagen o no llegó completa.';
        }

        if ($imagen->getSize() > self::MAX_MB_DEL_RESULTADO * 1024 * 1024) {

            return 'La imagen pesa más de ' . self::MAX_MB_DEL_RESULTADO . ' MB.';
        }

        $mime = AsistenteImagenHelper::media_type((string) file_get_contents($imagen->getRealPath()));

        if (is_null($mime) || !isset(self::MIMES_DEL_RESULTADO[$mime])) {

            return 'La imagen tiene que ser png, jpg o webp.';
        }

        return null;
    }

    /**
     * Registra el costo real de una imagen que informó el admin en la entrega (`consumo`, contrato §12.1 de la
     * misión saldo-mensual-agentes), UNA sola vez por pedido.
     *
     * `$consumo` es un string JSON escalar (el multipart no lleva objetos); por si algún día llega ya armado, un
     * array se acepta igual. Es válido si trae `costo_usd` numérico entre 0 y MAX_COSTO_USD_DEL_CONSUMO y, de los
     * tokens (`input_tokens`, `output_tokens`, `input_text_tokens`, `input_image_tokens`, `output_image_tokens`),
     * los que vengan son enteros entre 0 y MAX_TOKENS_DEL_CONSUMO. Un consumo inválido NO bloquea la entrega: se
     * ignora con un warning que no vuelca el cuerpo (ni valores del consumo).
     *
     * El período al que cuenta es el `periodo` (YYYY-MM) que informó el admin si viene bien formado; si no, el
     * mes (zona de la app, Argentina) en que se creó el pedido. Así una imagen cobrada en un mes consume ese
     * saldo aunque la entrega llegue tarde.
     *
     * La escritura es atómica y condicional (`consumo_registrado_en` null): un reintento de la entrega, una `lista`
     * tardía de un pedido que venció o un consumo distinto en otra entrega no pisan ni duplican lo ya registrado.
     * Una base sin migrar (sin las columnas) no rompe: warning y sigue.
     *
     * @param  \App\Models\IaImagenPedido  $pedido
     * @param  mixed  $consumo  El string JSON del campo `consumo` (o null si el admin no lo mandó).
     * @return bool  true si ESTA llamada lo registró.
     */
    public static function registrar_consumo(IaImagenPedido $pedido, $consumo): bool
    {
        if (is_null($consumo) || $consumo === '' || $consumo === []) {

            return false;
        }

        $datos = is_array($consumo) ? $consumo : json_decode((string) $consumo, true);

        $motivo = self::motivo_de_consumo_invalido($datos);

        if (!is_null($motivo)) {
            Log::warning('PedidosDeImagenIaHelper: se ignora el consumo de la imagen (' . $motivo . ').', [
                'uuid' => (string) $pedido->uuid,
            ]);

            return false;
        }

        $periodo = isset($datos['periodo']) && is_string($datos['periodo']) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $datos['periodo'])
            ? $datos['periodo']
            : (is_null($pedido->created_at) ? TopeDeTokensHelper::periodo_actual() : $pedido->created_at->copy()->timezone(config('app.timezone'))->format('Y-m'));

        /* Lo que se guarda para auditar: sólo los campos conocidos, nunca el cuerpo tal cual llegó. */
        $uso = ['version' => isset($datos['version']) ? (int) $datos['version'] : 1];

        if (isset($datos['modelo']) && is_string($datos['modelo'])) {
            $uso['modelo'] = mb_substr($datos['modelo'], 0, 50);
        }

        $uso['costo_usd'] = round((float) $datos['costo_usd'], 6);

        foreach (self::TOKENS_DEL_CONSUMO as $campo) {
            if (isset($datos[$campo])) {
                $uso[$campo] = (int) $datos[$campo];
            }
        }

        try {
            $afectadas = IaImagenPedido::whereKey($pedido->id)
                ->whereNull('consumo_registrado_en')
                ->update([
                    'costo_usd'             => round((float) $datos['costo_usd'], 6),
                    'uso_openai'            => json_encode($uso),
                    'consumo_registrado_en' => now(),
                    'consumo_periodo'       => $periodo,
                ]);
        } catch (\Throwable $e) {
            Log::warning('PedidosDeImagenIaHelper: no se pudo registrar el consumo de la imagen (¿falta migrar?).', [
                'uuid'  => (string) $pedido->uuid,
                'error' => get_class($e),
            ]);

            return false;
        }

        return $afectadas > 0;
    }

    /**
     * Por qué un consumo no es válido, o null si lo es. El texto nunca incluye valores del consumo.
     *
     * @param  mixed  $datos  El consumo ya decodificado.
     * @return string|null
     */
    protected static function motivo_de_consumo_invalido($datos)
    {
        if (!is_array($datos)) {

            return 'no es un JSON de objeto';
        }

        if (!isset($datos['costo_usd']) || !is_numeric($datos['costo_usd'])) {

            return 'falta el costo o no es numérico';
        }

        $costo = (float) $datos['costo_usd'];

        if (!is_finite($costo) || $costo < 0 || $costo > self::MAX_COSTO_USD_DEL_CONSUMO) {

            return 'el costo está fuera de rango';
        }

        foreach (self::TOKENS_DEL_CONSUMO as $campo) {

            if (!isset($datos[$campo])) {
                continue;
            }

            $valor = $datos[$campo];

            if (is_string($valor) && ctype_digit($valor)) {
                $valor = (int) $valor;
            }

            if (!is_int($valor) || $valor < 0 || $valor > self::MAX_TOKENS_DEL_CONSUMO) {

                return 'los tokens no son enteros entre 0 y el tope';
            }
        }

        return null;
    }

    /**
     * Guarda el resultado que mandó el admin (C1.4). Idempotente: un pedido que ya está `lista` no se
     * toca (un segundo `lista` del mismo uuid es un reintento del admin) y un `fallida` no pisa una
     * imagen que ya llegó. Devuelve el estado con que queda el pedido.
     *
     * @param  \App\Models\IaImagenPedido  $pedido
     * @param  string  $estado  lista | fallida
     * @param  mixed  $imagen  UploadedFile (con `lista`)
     * @param  string|null  $error
     * @return string
     */
    public static function recibir_resultado(IaImagenPedido $pedido, $estado, $imagen, $error)
    {
        if ($pedido->estado === IaImagenPedido::ESTADO_LISTA) {

            return IaImagenPedido::ESTADO_LISTA;
        }

        if ($estado !== IaImagenPedido::ESTADO_LISTA) {

            self::marcar_fallido($pedido, trim((string) $error) === '' ? 'el admin informó que no se pudo generar' : (string) $error);

            return IaImagenPedido::ESTADO_FALLIDA;
        }

        $binario = (string) file_get_contents($imagen->getRealPath());
        $mime    = AsistenteImagenHelper::media_type($binario);
        $ext     = self::MIMES_DEL_RESULTADO[$mime];
        $path    = 'ia_imagenes/' . (int) $pedido->user_id . '/' . $pedido->uuid . '.' . $ext;

        /* Disco `local` (privado): la imagen es del negocio y se sirve solo al dueño, por GET ia-imagenes/{uuid}. */
        Storage::disk('local')->put($path, $binario);

        $pedido->estado = IaImagenPedido::ESTADO_LISTA;
        $pedido->path   = $path;
        $pedido->error  = null;
        $pedido->save();

        self::borrar_referencia_temporal($pedido);
        self::actualizar_bloque($pedido);

        /*
         * Misión asistente-truvari-pedidos-fallidos (C1): si la pidió por WhatsApp, la imagen le vuelve por
         * ahí como un aviso con el link público (ImagenPorWhatsappIaHelper). En la app no hace nada.
         */
        ImagenPorWhatsappIaHelper::avisar($pedido);

        return IaImagenPedido::ESTADO_LISTA;
    }
}
