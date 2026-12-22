<?php

namespace App\Services\MercadoLibre;

use App\Http\Controllers\Helpers\UserHelper;
use App\Models\User;
use App\Notifications\GlobalNotification;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * Notificaciones globales (broadcast) por errores de integración con Mercado Libre.
 */
class ErrorHandler
{
    /** Mensaje cuando Mercado Libre no informa una causa que el comercio pueda resolver. */
    private const MARCA_MENSAJE = '[aviso-ml-v1] ';

    public const ERROR_SIN_DETALLE = 'No se pudo completar la operación con Mercado Libre. Volvé a intentar. Si el problema sigue, contactá a soporte de ComercioCity.';

    /**
     * Botones por defecto del modal de notificación.
     *
     * @return array<int, array<string, string>>
     */
    public static function default_functions_to_execute(): array
    {
        return [
            [
                'btn_text'    => 'Entendido',
                'btn_variant' => 'primary',
            ],
        ];
    }

    /**
     * Envía GlobalNotification al usuario del tenant.
     *
     * @param int $user_id Usuario dueño de la operación.
     * @param string $message_text Título breve del modal.
     * @param array<int, array<string, mixed>> $info_to_show Bloques con title y parrafos.
     * @param string $color_variant Variante bootstrap (danger, warning, success, ...).
     * @param array<int, array<string, string>>|null $functions_to_execute Botones del modal.
     * @return void
     */
    public static function notify(
        int $user_id,
        string $message_text,
        array $info_to_show = [],
        string $color_variant = 'danger',
        ?array $functions_to_execute = null
    ): void {
        $user = User::find($user_id);
        if (!$user) {
            Log::warning('ErrorHandler::notify sin usuario id='.$user_id);

            return;
        }

        if ($functions_to_execute === null) {
            $functions_to_execute = self::default_functions_to_execute();
        }

        $user->notify(new GlobalNotification([
            'message_text'          => $message_text,
            'color_variant'         => $color_variant,
            'functions_to_execute'  => $functions_to_execute,
            'info_to_show'          => $info_to_show,
            'owner_id'              => $user->id,
            'is_only_for_auth_user' => false,
        ]));
    }

    /**
     * Notifica error parseado desde respuesta HTTP de la API de Mercado Libre.
     *
     * @param Response|object $response Respuesta de Http:: client.
     * @param int|null $user_id Usuario a notificar; si es null usa UserHelper::userId().
     * @param string $message_text Título del modal.
     * @return void
     */
    public static function send_notification($response, ?int $user_id = null, string $message_text = 'Error al sincronizar con Mercado Libre'): void
    {
        $user_id = self::resolve_user_id($user_id);
        if (!$user_id) {
            return;
        }

        $body = method_exists($response, 'body') ? $response->body() : (string) $response;
        $status = method_exists($response, 'status') ? $response->status() : null;
        $errores = self::parse_meli_error($body, $status);
        $info_to_show = [];

        foreach ($errores as $error) {
            $info_to_show[] = [
                'title'    => $error['titulo'],
                'parrafos' => [$error['mensaje']],
            ];
        }

        self::notify($user_id, $message_text, $info_to_show, 'danger');
    }

    /**
     * Notifica una excepción genérica (evita duplicar si ya vino de error API ML).
     *
     * @param int|null $user_id Usuario a notificar.
     * @param \Throwable $exception Excepción capturada.
     * @param string $message_text Título del modal.
     * @param bool $skip_if_meli_api Si true, no notifica cuando el mensaje es de make_request.
     * @return void
     */
    public static function notify_exception(
        ?int $user_id,
        \Throwable $exception,
        string $message_text = 'Error en Mercado Libre',
        bool $skip_if_meli_api = true
    ): void {
        $user_id = self::resolve_user_id($user_id);
        if (!$user_id) {
            return;
        }

        if ($skip_if_meli_api && $exception instanceof MercadoLibreOperacionException && $exception->notificada()) {
            return;
        }

        $detail = self::mensaje_de_excepcion($exception);

        self::notify($user_id, $message_text, [
            [
                'title'    => 'Detalle',
                'parrafos' => [$detail],
            ],
        ], 'danger');
    }

    /**
     * Notifica un mensaje de error simple sin payload de API.
     *
     * @param int|null $user_id Usuario a notificar.
     * @param string $message_text Título del modal.
     * @param string $detail Texto descriptivo opcional.
     * @return void
     */
    public static function notify_plain_message(
        ?int $user_id,
        string $message_text,
        string $detail = ''
    ): void {
        $user_id = self::resolve_user_id($user_id);
        if (!$user_id) {
            return;
        }

        $info_to_show = [];
        if ($detail !== '') {
            $info_to_show[] = [
                'title'    => 'Detalle',
                'parrafos' => [$detail],
            ];
        }

        self::notify($user_id, $message_text, $info_to_show, 'danger');
    }

    /**
     * Resuelve user_id efectivo para notificar.
     *
     * @param int|null $user_id
     * @return int|null
     */
    protected static function resolve_user_id(?int $user_id): ?int
    {
        if ($user_id) {
            return (int) $user_id;
        }

        $from_helper = UserHelper::userId();

        return $from_helper ? (int) $from_helper : null;
    }

    /**
     * Convierte una excepción en una indicación apta para la interfaz.
     * Solo las excepciones que declaran un texto visible pueden aportar el mensaje directamente.
     */
    public static function mensaje_de_excepcion(\Throwable $excepcion): string
    {
        if ($excepcion instanceof MercadoLibreOperacionException) {
            return $excepcion->mensaje_visible();
        }

        if ($excepcion instanceof MercadoLibreLimiteException || $excepcion instanceof \Illuminate\Http\Client\ConnectionException) {
            return self::error_por_estado(503)['mensaje'];
        }

        return self::ERROR_SIN_DETALLE;
    }

    /**
     * Marca que el otro campo del registro ya está preparado para el comercio y limita el
     * diagnóstico al tamaño de la columna TEXT sin cortar una secuencia UTF-8.
     */
    public static function diagnostico_registrado(string $diagnostico): string
    {
        return self::MARCA_MENSAJE.mb_strcut(mb_scrub($diagnostico, 'UTF-8'), 0, 60000, 'UTF-8');
    }

    /** Marca avisos guardados en tablas que tienen un único campo de mensaje. */
    public static function marcar_mensaje_seguro(string $mensaje): string
    {
        return self::MARCA_MENSAJE.$mensaje;
    }

    /**
     * Recupera una indicación de un registro de sincronización, incluso si es anterior al cambio.
     * Un diagnóstico de un registro histórico puede ser el cuerpo de la API o una traza.
     */
    public static function mensaje_del_historial(?string $visible, ?string $diagnostico = null): ?string
    {
        if ($visible === null || $visible === '') {
            return null;
        }
        if (strpos($visible, self::MARCA_MENSAJE) === 0) {
            return substr($visible, strlen(self::MARCA_MENSAJE));
        }
        if ($diagnostico !== null && strpos($diagnostico, self::MARCA_MENSAJE) === 0) {
            return $visible;
        }

        if (strpos($visible, 'Aviso:') === 0) {
            return 'Aviso: Revisá el estado de la publicación en Mercado Libre.';
        }

        $historico = $diagnostico ?: $visible;
        foreach (['Mercado Libre API error: ', 'Mercado Libre API error al actualizar stock user_product: '] as $prefijo) {
            if (strpos($historico, $prefijo) === 0) {
                return self::detalle_de_respuesta(substr($historico, strlen($prefijo)));
            }
        }

        if ($historico[0] === '{') {
            return self::detalle_de_respuesta($historico);
        }

        preg_match_all('/\(Código: ([a-zA-Z0-9_.]+)\)/', $historico, $codigos);
        if (!empty($codigos[1])) {
            $causas = array_map(function ($codigo) {
                return ['code' => $codigo];
            }, $codigos[1]);

            return self::detalle_de_respuesta(['cause' => $causas]);
        }

        $avisos_conocidos = [
            'Mercado Libre pidió esperar; se reintenta solo.',
            'El artículo ya no existe en el sistema.',
            MercadoLibreService::MENSAJE_CONEXION_CORTADA,
        ];
        return in_array($visible, $avisos_conocidos, true) ? $visible : self::ERROR_SIN_DETALLE;
    }

    /**
     * Prepara una excepción a partir de una respuesta de producto, stock, descripción o pedidos.
     * El diagnóstico se conserva para el registro y los reintentos, nunca para el usuario.
     */
    public static function excepcion_de_respuesta(Response $respuesta, bool $notificada = false): MercadoLibreOperacionException
    {
        return new MercadoLibreOperacionException(
            self::detalle_de_respuesta($respuesta->json(), $respuesta->status()),
            'Mercado Libre API error: '.$respuesta->body(),
            $notificada
        );
    }

    /** Une las indicaciones de una respuesta para usar el mismo texto en el modal y el historial. */
    public static function detalle_de_respuesta($cuerpo, ?int $status = null, array $indicaciones = []): string
    {
        $lineas = array_map(function ($aviso) {
            return $aviso['titulo'] ? $aviso['titulo'].'. '.$aviso['mensaje'] : $aviso['mensaje'];
        }, self::parse_meli_error($cuerpo, $status, $indicaciones));

        return implode("\n", $lineas);
    }

    /**
     * Una línea con "•" y punto final por cada causa (sin repetir), con las indicaciones locales.
     * A diferencia de `parse_meli_error`, no descarta las advertencias: el llamador ya separó qué
     * frena y qué no.
     *
     * @param array<int, mixed> $causas Causas de la respuesta de Mercado Libre.
     * @param int|null $status Estado HTTP.
     * @param array<string, string> $indicaciones Mensajes locales para códigos particulares.
     * @return array<int, string>
     */
    public static function lineas_de_causas(array $causas, ?int $status = null, array $indicaciones = []): array
    {
        $lineas = [];
        foreach ($causas as $causa) {
            $texto = self::detalle_de_respuesta(['cause' => [$causa]], $status, $indicaciones);
            $lineas['• '.rtrim($texto, '.').'.'] = true;
        }

        return array_keys($lineas);
    }

    /**
     * Convierte códigos y estados conocidos en indicaciones locales. Nunca concatena el texto
     * del proveedor. Las advertencias se muestran solo cuando no llegaron errores bloqueantes.
     *
     * @param array|string|null $error_body Respuesta de Mercado Libre.
     * @param int|null $status Estado HTTP, también si el cuerpo está vacío o no contiene JSON.
     * @param array<string, string> $indicaciones Mensajes locales con más contexto para códigos particulares.
     * @return array<int, array{titulo: string, mensaje: string}>
     */
    public static function parse_meli_error($error_body, ?int $status = null, array $indicaciones = []): array
    {
        if (is_string($error_body)) {
            $error_body = json_decode($error_body, true);
        }
        $error_body = is_array($error_body) ? $error_body : [];
        $status = $status ?? (is_int($error_body['status'] ?? null) ? $error_body['status'] : null);

        $errores = [];
        $advertencias = [];
        foreach (is_array($error_body['cause'] ?? null) ? $error_body['cause'] : [] as $causa) {
            if (!is_array($causa)) {
                $causa = [];
            }

            $codigo = $causa['code'] ?? null;
            $aviso = is_string($codigo) && isset($indicaciones[$codigo])
                ? ['titulo' => '', 'mensaje' => $indicaciones[$codigo]]
                : (self::error_por_codigo($causa) ?? self::error_por_estado($status));
            if (($causa['type'] ?? null) === 'warning') {
                $advertencias[$aviso['mensaje']] = $aviso;
            } else {
                $errores[$aviso['mensaje']] = $aviso;
            }
        }

        if ($errores || $advertencias) {
            return array_values($errores ?: $advertencias);
        }

        $codigo = is_string($error_body['code'] ?? null) ? $error_body['code'] : ($error_body['error'] ?? null);
        return [self::error_por_codigo(['code' => $codigo, 'message' => $error_body['message'] ?? null]) ?? self::error_por_estado($status)];
    }

    /** Identifica los motivos que corresponden a una acción comprobable en el sistema o el canal. */
    protected static function error_por_codigo(array $causa): ?array
    {
        $codigo = $causa['code'] ?? null;
        $codigos = [
            'invalid_grant' => ['Conexión vencida', 'En Mercado Libre → Cuenta, elegí Reconectar e ingresá con la cuenta titular.'],
            'invalid_client' => ['Conexión sin configurar', 'Contactá a soporte de ComercioCity para revisar la configuración de la integración.'],
            'unauthorized_application' => ['Integración sin acceso', 'Contactá a soporte de ComercioCity para revisar la autorización de la integración.'],
            'item.price.invalid' => ['Precio fuera de rango', 'Revisá el importe de la lista marcada Se usa en Mercado Libre y el precio permitido para esa categoría.'],
            'item.price.not_modifiable' => ['Precio administrado en Mercado Libre', 'Revisá el precio y la automatización de precios desde la publicación en Mercado Libre.'],
            'price_automation' => ['Precio administrado en Mercado Libre', 'Revisá el precio y la automatización de precios desde la publicación en Mercado Libre.'],
            'item.pictures.invalid' => ['Fotos rechazadas', 'Revisá las fotos del artículo y reemplazá las que no abren o no cumplen los requisitos de Mercado Libre.'],
            'item.pictures.max' => ['Demasiadas fotos', 'Quitá fotos del artículo hasta respetar el límite de la categoría.'],
            'item.title.length' => ['Título demasiado largo', 'Acortá el nombre del artículo y guardalo para volver a sincronizar.'],
            'item.available_quantity.invalid' => ['Stock no válido', 'Revisá las unidades disponibles y el tipo de publicación antes de reintentar.'],
            'item.category_id.invalid' => ['Categoría no válida', 'Elegí la categoría de Mercado Libre más específica en la ficha del artículo y revisá los atributos que pide.'],
            'item.category_id.not_movable' => ['Categoría bloqueada', 'La categoría de esta publicación ya no se puede editar. Revisala en Mercado Libre antes de crear otra publicación.'],
            'item.shipping.mandatory_free_shipping' => ['Envío gratis obligatorio', 'Mercado Libre exige envío gratis obligatorio. Revisá el precio, el peso y las medidas del paquete.'],
            'shipping.dimensions.invalid' => ['Medidas del paquete no válidas', 'Revisá en la ficha el peso en kg y el alto, ancho y largo en cm del paquete que vas a despachar. Guardá y volvé a sincronizar.'],
            'shipping.free_shipping.cost_exceeded' => ['Costo de envío mayor que el precio', 'Revisá el peso y las medidas del paquete en la ficha del artículo y el precio para Mercado Libre antes de reintentar.'],
            'shipping.me2_adoption_mandatory' => ['Mercado Envíos requerido', 'Activá Mercado Envíos desde tu cuenta de Mercado Libre y revisá las opciones de envío de la publicación.'],
            'shipping.lost_me1_by_user' => ['Forma de envío no habilitada', 'Revisá las formas de envío disponibles en tu cuenta de Mercado Libre.'],
            'item.attributes.ignored' => ['Atributo bloqueado', 'Mercado Libre avisó que un dato de la publicación no se puede cambiar. Revisá los atributos editables desde la publicación.'],
            'item.attribute.product_identifier.invalid' => ['Código de barras no válido', 'Corregí el código de barras del artículo en su ficha y volvé a sincronizar.'],
            'item.attribute.product_identifier.invalid_format' => ['Código de barras no válido', 'Revisá que el código de barras corresponda al artículo y tenga el formato que exige Mercado Libre.'],
            'item.attribute.product_identifier.not_found' => ['Código de barras no encontrado', 'Verificá el código de barras impreso en el producto y corregilo en su ficha.'],
            'item.attribute.product_identifier.missing' => ['Falta el código de barras', 'Cargá el código de barras del artículo. Si no tiene uno y la categoría lo permite, indicá el motivo en el grupo Mercado Libre.'],
            'moderations.seller.not_authorized' => ['Marca o categoría restringida', 'Revisá las acreditaciones en las preferencias de venta de tu cuenta de Mercado Libre.'],
        ];

        if (is_string($codigo) && isset($codigos[$codigo])) {
            [$titulo, $mensaje] = $codigos[$codigo];
            return ['titulo' => $titulo, 'mensaje' => $mensaje];
        }

        $campos = self::nombres_de_atributos($causa['message'] ?? null);
        $nombres = $campos ? ' ('.implode(', ', $campos).')' : '';
        if (in_array($codigo, ['item.attribute.missing_required', 'item.attributes.missing_required', 'item.attribute.missing_conditional_required', 'item.attribute.missing_catalog_required'], true)) {
            return [
                'titulo' => 'Faltan datos obligatorios',
                'mensaje' => 'Hay datos'.$nombres.' que son obligatorios para la categoría. Completalos en el grupo Mercado Libre de la ficha del artículo.',
            ];
        }
        if (in_array($codigo, ['item.attribute.invalid', 'item.attribute.values.invalid', 'item.attributes.invalid'], true)) {
            return [
                'titulo' => 'Datos del artículo no aceptados',
                'mensaje' => 'Revisá los atributos'.$nombres.' en el grupo Mercado Libre de la ficha y elegí valores válidos para la categoría.',
            ];
        }

        return null;
    }

    /** Usa únicamente nombres locales para identificadores de atributos reconocidos. */
    protected static function nombres_de_atributos($mensaje): array
    {
        $etiquetas = ['BRAND' => 'Marca', 'MODEL' => 'Modelo', 'GTIN' => 'Código de barras', 'EMPTY_GTIN_REASON' => 'Motivo por el que no tiene código de barras', 'COLOR' => 'Color', 'SIZE' => 'Talle', 'PART_NUMBER' => 'Número de pieza', 'MATERIAL' => 'Material', 'PRODUCT_TYPE' => 'Tipo de producto', 'SELLER_SKU' => 'SKU'];
        if (!is_string($mensaje) || !preg_match('/\[([A-Z_, ]+)\]/', $mensaje, $matches)) {
            return [];
        }

        $ids = array_map('trim', explode(',', $matches[1]));
        return array_values(array_intersect_key($etiquetas, array_flip($ids)));
    }

    /** Orientación cuando el código no alcanza para identificar una corrección específica. */
    protected static function error_por_estado(?int $status): array
    {
        switch ($status) {
            case 401:
                return ['titulo' => 'Sesión de Mercado Libre vencida', 'mensaje' => 'En Mercado Libre → Cuenta, elegí Reconectar e ingresá con la cuenta titular.'];
            case 403:
                return ['titulo' => 'Operación no autorizada', 'mensaje' => 'Revisá los permisos y restricciones de tu cuenta en Mercado Libre. Si el acceso está habilitado y sigue fallando, contactá a soporte.'];
            case 404:
                return ['titulo' => 'No se encontró el registro en Mercado Libre', 'mensaje' => 'Comprobá que exista y pertenezca a la cuenta conectada.'];
            case 409:
                return ['titulo' => 'Otra actualización está en curso', 'mensaje' => 'Esperá unos minutos y volvé a intentar.'];
            case 429:
                return ['titulo' => 'Mercado Libre pidió esperar', 'mensaje' => 'Esperá unos minutos antes de volver a intentar.'];
        }

        if ($status !== null && $status >= 500) {
            return ['titulo' => 'Mercado Libre no está disponible', 'mensaje' => 'Esperá unos minutos y volvé a intentar. Si el problema sigue, contactá a soporte de ComercioCity.'];
        }

        return ['titulo' => 'Error de sincronización', 'mensaje' => self::ERROR_SIN_DETALLE];
    }

    /**
     * Traduce o adapta al español mensajes comunes de errores de Mercado Libre.
     *
     * @param string $mensaje Mensaje original de ML.
     * @return string
     */
    public static function translate_meli_message(string $mensaje): string
    {
        $traducciones = [
            'does not support titles greater than' => 'no permite títulos de más de',
            'are required for category'           => 'son obligatorios para la categoría',
            'User has not mode me1'               => 'El usuario no tiene habilitado el modo Mercado Envíos 1',
            'ME2 adoption is mandatory for the user' => 'Mercado Libre exige que la cuenta use Mercado Envíos',
            // Envío gratis obligatorio: ML lo agrega solo a la publicación; el costo del envío lo paga el vendedor
            'Mandatory free shipping added'       => 'Mercado Libre agregó envío gratis obligatorio a la publicación: el costo del envío lo pagás vos, revisá que entre en el precio',
            'The field family name is invalid'    => 'Mercado Libre no aceptó el nombre de la publicación',
            'Free shipping costs exceeds sale'    => 'El costo de envío gratis supera el precio de venta',
            'Validation error'                    => 'Error de validación',
            'missing_required'                    => 'faltan atributos obligatorios',
            'not authorized'                      => 'No autorizado',
            'forbidden'                           => 'Acceso denegado',
            'invalid'                             => 'inválido',
        ];

        // Palabras enteras: con un reemplazo pelado, "BODY_INVALID_FIELDS" salía "BODY_inválido_FIELDS"
        // (visto en la prueba real del 28/10/2026). El guion bajo cuenta como parte de la palabra.
        foreach ($traducciones as $ing => $esp) {
            $patron = '/(?<![\w])'.preg_quote($ing, '/').'(?![\w])/iu';
            if (preg_match($patron, $mensaje)) {
                return preg_replace($patron, $esp, $mensaje);
            }
        }

        return $mensaje;
    }
}
