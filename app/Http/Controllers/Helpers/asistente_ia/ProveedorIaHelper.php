<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Exceptions\BaseUrlDeIaInvalidaException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * El único lugar del repo que sabe CÓMO se le habla al proveedor de IA: DeepSeek.
 *
 * 🔴 MISIÓN producto-sin-anthropic (8/12/2026, pedido de Lucas: "que ningún componente de ComercioCity llame a
 * la API de Claude/Anthropic"). Desde esa misión DeepSeek es el ÚNICO proveedor de IA: se borró la constante del
 * otro proveedor, la visión con Haiku, los headers `anthropic-*` y el fallback por falta de clave. Sin clave de
 * DeepSeek, cada flujo hace lo que ya hacía "sin configurar" (mensaje claro): nunca llama a otro proveedor.
 *
 * Lo siguen el chat del dueño (AsistenteIaService, en el sistema y por WhatsApp), el título de conversación
 * (InferirTituloConversacionIaJob), el bot de WhatsApp a los clientes, la verificación de imágenes y la
 * importación de Excel (estos tres eligen su modelo por cliente, ver ModelosIaHelper). Ninguno sabe cómo se le
 * habla al proveedor: le piden a este helper el cliente HTTP, la URL y el payload, y registran el gasto con el
 * `proveedor` que este helper les devolvió.
 *
 * 🔴 POR QUÉ NO HAY UN TRADUCTOR DE FORMATOS. DeepSeek publica un endpoint COMPATIBLE CON EL FORMATO DE MENSAJES
 * (`https://api.deepseek.com/anthropic`, `POST /v1/messages`; documentado en
 * api-docs.deepseek.com/guides/anthropic_api, leído el 8/12/2026) que acepta —system, tools con input_schema,
 * bloques tool_use / tool_result, imágenes base64— y contesta con la misma forma (content[], stop_reason, usage).
 * Acepta la clave por `Authorization: Bearer` (es lo que se manda) e ignora `cache_control` y los headers de
 * versión. Lo único que cambia por flujo es el id del modelo y el parámetro `thinking` (DeepSeek lo trae
 * prendido por defecto y hay que decirle explícitamente si se apaga). Un traductor al formato OpenAI sería
 * código nuevo para un problema que el proveedor ya resolvió.
 *
 * PHP 7.4: sin match, sin str_starts_with, sin argumentos nombrados, sin union types.
 */
class ProveedorIaHelper
{
    /** DeepSeek: el único proveedor de IA del producto (misión producto-sin-anthropic, 8/12/2026). */
    const DEEPSEEK = 'deepseek';

    /** Los proveedores válidos: sólo DeepSeek. */
    const PROVEEDORES = [self::DEEPSEEK];

    /**
     * Valores de `proveedor` que un cliente VIEJO (ia-spa sin actualizar) todavía puede mandar por
     * `PUT user/asistente-config`: se aceptan (200) y se IGNORAN; el asistente corre DeepSeek igual.
     */
    const PROVEEDORES_LEGADOS = ['anthropic'];

    /** Default del proveedor (coincide con el default de la columna `users.agente_proveedor`). */
    const PROVEEDOR_POR_DEFECTO = self::DEEPSEEK;

    /** Default del pensamiento (coincide con el default de la columna `users.agente_pensamiento`). */
    const PENSAMIENTO_POR_DEFECTO = 'agil';

    /**
     * Qué variantes de "cómo piensa" tiene cada proveedor. DeepSeek tiene dos (Flash = agil, Pro = profundo) y
     * NO tiene equilibrado: un `equilibrado` guardado de antes corre como `agil`.
     */
    const PENSAMIENTOS_POR_PROVEEDOR = [
        self::DEEPSEEK => ['agil', 'profundo'],
    ];

    /**
     * El selector de modelo de la app «ComercioCity IA» (misión app-ia-y-memoria, 29/10/2026): el dueño
     * elige, para UN turno, entre Rápido (DeepSeek ágil, el default de la app) y Pensamiento (DeepSeek
     * profundo). Viaja en el mensaje del asistente (`ai_messages.modelo_pedido`) y no toca la
     * configuración guardada del dueño. Sin clave de DeepSeek no aplica: va la configuración del dueño.
     */
    const MODELO_PEDIDO_RAPIDO = 'rapido';

    const MODELO_PEDIDO_PENSAMIENTO = 'pensamiento';

    const MODELOS_PEDIDOS = [self::MODELO_PEDIDO_RAPIDO, self::MODELO_PEDIDO_PENSAMIENTO];

    /** Ruta del endpoint de mensajes de DeepSeek. */
    const RUTA_MESSAGES = '/v1/messages';

    /**
     * Tipos de error que la API declara transitorios (el proveedor saturado): el llamador le
     * dice a la persona que el servicio está sobrecargado y que pruebe en unos segundos, no que
     * hubo una falla técnica. Nadie reintenta solo: el job de respuesta tiene $tries = 1.
     */
    const TIPOS_DE_ERROR_TRANSITORIO = ['overloaded_error', 'api_error'];

    /**
     * Códigos HTTP que se tratan como transitorios: 429, 500, 502 y 503 son lo que devuelve DeepSeek
     * saturado (y cualquier proxy o balanceador caído); 529 se conserva por los proxies que lo usan.
     */
    const CODIGOS_HTTP_TRANSITORIOS = [429, 500, 502, 503, 529];

    /**
     * El nombre del proveedor tal como lo lee una persona: "DeepSeek". Un id desconocido se devuelve tal cual
     * (nunca se lo disfraza de otro proveedor).
     *
     * @param  string  $proveedor
     * @return string
     */
    public static function nombre_de($proveedor): string
    {
        return (string) $proveedor === self::DEEPSEEK ? 'DeepSeek' : (string) $proveedor;
    }

    /**
     * true si la instalación tiene clave cargada para ese proveedor.
     *
     * @param  string  $proveedor
     * @return bool
     */
    public static function hay_credenciales($proveedor): bool
    {
        return (string) config('services.' . (string) $proveedor . '.api_key') !== '';
    }

    /**
     * Los proveedores que tienen clave en esta instalación, en el orden de PROVEEDORES.
     *
     * @return array<int, string>
     */
    public static function proveedores_disponibles(): array
    {
        $disponibles = [];

        foreach (self::PROVEEDORES as $proveedor) {

            if (self::hay_credenciales($proveedor)) {

                $disponibles[] = $proveedor;
            }
        }

        return $disponibles;
    }

    /**
     * Las variantes de "cómo piensa" válidas para un proveedor (vacío si el proveedor no existe).
     *
     * @param  string  $proveedor
     * @return array<int, string>
     */
    public static function pensamientos_de($proveedor): array
    {
        return isset(self::PENSAMIENTOS_POR_PROVEEDOR[(string) $proveedor])
            ? self::PENSAMIENTOS_POR_PROVEEDOR[(string) $proveedor]
            : [];
    }

    /** El proveedor de texto del asistente, incluso para configuraciones anteriores. */
    public static function proveedor_elegido($owner): string
    {
        return self::DEEPSEEK;
    }

    /** El asistente necesita la clave de DeepSeek para responder. */
    public static function proveedor_de($owner): string
    {
        return self::proveedor_elegido($owner);
    }

    /**
     * La variante de "cómo piensa" del dueño, válida para ESE proveedor: `users.agente_pensamiento`
     * si el proveedor la tiene; si no, el default. Así un `equilibrado` guardado de antes cae a
     * `agil` cuando el asistente corre con DeepSeek, que no tiene equilibrado.
     *
     * @param  \App\Models\User|null  $owner
     * @param  string  $proveedor
     * @return string
     */
    public static function pensamiento_de($owner, $proveedor): string
    {
        $valor = is_null($owner) ? '' : (string) $owner->agente_pensamiento;

        return in_array($valor, self::pensamientos_de($proveedor), true) ? $valor : self::PENSAMIENTO_POR_DEFECTO;
    }

    /**
     * Modelo del asistente. Con una foto en el turno corre el modelo de visión de DeepSeek (Flash, thinking
     * apagado); sin foto, la variante que eligió el dueño (Flash o Pro). Los modos elegidos desde la app se
     * aplican solo al turno actual.
     */
    public static function modelo_del_asistente($owner, $necesita_vision = false, $forzar_profundo = false, $modelo_pedido = null): array
    {
        if ($necesita_vision) {
            return [
                'proveedor'   => self::DEEPSEEK,
                'pensamiento' => 'agil',
                'modelo'      => self::modelo_de_vision_de_deepseek(),
                'thinking'    => self::thinking_de_deepseek(false),
            ];
        }

        $pensamiento = self::pensamiento_de($owner, self::DEEPSEEK);
        if (self::modelo_pedido_aplica($modelo_pedido)) {
            $pensamiento = (string) $modelo_pedido === self::MODELO_PEDIDO_PENSAMIENTO ? 'profundo' : 'agil';
        }
        if ($forzar_profundo) {
            $pensamiento = 'profundo';
        }

        $es_profundo = $pensamiento === 'profundo';
        $modelo = (string) config($es_profundo ? 'services.deepseek.model_profundo' : 'services.deepseek.model_agil');

        return [
            'proveedor'   => self::DEEPSEEK,
            'pensamiento' => $pensamiento,
            'modelo'      => self::modelo_o_general($modelo, self::DEEPSEEK),
            'thinking'    => self::thinking_de_deepseek($es_profundo),
        ];
    }

    /**
     * true si el modelo que pidió el dueño desde la app vale para este turno: es uno de los dos del
     * selector y hay clave de DeepSeek. Sin clave, el turno corre con la configuración del dueño (la app
     * no puede pedir un proveedor que esta instalación no tiene).
     *
     * @param  string|null  $modelo_pedido
     * @return bool
     */
    public static function modelo_pedido_aplica($modelo_pedido): bool
    {
        return in_array((string) $modelo_pedido, self::MODELOS_PEDIDOS, true) && self::hay_credenciales(self::DEEPSEEK);
    }

    /**
     * El proveedor con el que corre ESTE turno: DeepSeek si el dueño eligió un modelo desde la app (y
     * hay clave), si no el de siempre (proveedor_de()).
     *
     * @param  \App\Models\User|null  $owner
     * @param  string|null  $modelo_pedido
     * @return string
     */
    public static function proveedor_del_turno($owner, $modelo_pedido = null): string
    {
        return self::proveedor_de($owner);
    }

    /**
     * El id del modelo de DeepSeek que VE imágenes: `services.deepseek.model_vision` (Flash) y, si
     * viene vacío, `model_agil`; si también, el general. Lo usan dos caminos que tienen que coincidir:
     * la guarda de visión de modelo_del_asistente() y la transcripción de fotos de un turno que corre
     * en Pro (TranscripcionDeFotosIaHelper, misión asistente-deepseek-pro-razona, 24/9/2026).
     *
     * @return string
     */
    public static function modelo_de_vision_de_deepseek(): string
    {
        $modelo = (string) config('services.deepseek.model_vision');

        if ($modelo === '') {
            $modelo = (string) config('services.deepseek.model_agil');
        }

        return self::modelo_o_general($modelo, self::DEEPSEEK);
    }

    /**
     * Con qué corren las llamadas "generales" del asistente —el bot de WhatsApp a los clientes del
     * negocio y el título de conversación—, que no distinguen variante de pensamiento: el modelo
     * general de DeepSeek (`services.deepseek.model`) con el thinking apagado (son respuestas cortas y
     * baratas, el análogo de Ágil).
     *
     * Misión modelos-ia-por-cliente (30/9/2026): el bot de WhatsApp YA NO pasa por acá. Tiene su
     * propio modelo elegible por cliente (`users.ia_modelo_whatsapp`, ver ModelosIaHelper), separado
     * del asistente, por decisión de Lucas. Lo que sigue usando este método es el título de
     * conversación (InferirTituloConversacionIaJob), que el plan de esa misión deja como estaba.
     *
     * @param  \App\Models\User|null  $owner
     * @return array{proveedor:string, modelo:string, thinking:array|null}
     */
    public static function modelo_general($owner): array
    {
        $proveedor = self::proveedor_de($owner);

        return [
            'proveedor' => $proveedor,
            'modelo'    => (string) config('services.' . $proveedor . '.model'),
            'thinking'  => self::thinking_de_deepseek(false),
        ];
    }

    /**
     * La URL del endpoint de mensajes del proveedor: `{base_url}/v1/messages`.
     *
     * La base se valida antes de armar nada: si apunta a Anthropic (o no se puede interpretar) se lanza
     * BaseUrlDeIaInvalidaException y no sale ningún pedido.
     *
     * @param  string  $proveedor
     * @return string
     * @throws BaseUrlDeIaInvalidaException
     */
    public static function url_messages($proveedor): string
    {
        $variable = strtoupper((string) $proveedor) . '_BASE_URL';
        $base_url = self::validar_base_url((string) config('services.' . (string) $proveedor . '.base_url'), $variable);

        return rtrim($base_url, '/') . self::RUTA_MESSAGES;
    }

    /**
     * Valida la URL base de la IA con una lista cerrada propia (regex sobre la URL completa, sin parse_url): sólo
     * `http(s)://host[:puerto][/path]` con host ASCII; el host (en minúsculas y sin punto final) no puede ser
     * `anthropic.com` ni `*.anthropic.com`. Rechaza userinfo, query, fragmento, espacios, `%`, `@`, IPv6, doble
     * puerto (`http://api.anthropic.com:80:80`), esquemas relativos y `https:/host`. Una URL vacía pasa (no sale
     * ningún pedido).
     *
     * @param  string  $url       La URL base tal como está en la configuración.
     * @param  string  $variable  Nombre de la variable de entorno, para el mensaje (ej. DEEPSEEK_BASE_URL).
     * @return string  La misma URL, si es válida.
     * @throws BaseUrlDeIaInvalidaException
     */
    public static function validar_base_url($url, $variable = 'DEEPSEEK_BASE_URL'): string
    {
        $url = (string) $url;

        if ($url === '') {
            return $url;
        }

        // Sin trim: un espacio al principio o al final también es un carácter no permitido.
        $motivo = null;

        // Lista cerrada propia (ronda 4): NO se usa parse_url para decidir el host, porque ve `api.anthropic.com:80`
        // como host en `http://api.anthropic.com:80:80` mientras cURL conecta a api.anthropic.com. La URL completa tiene
        // que cumplir este patrón: esquema http(s)://, host ASCII (alfanumérico, guiones y puntos; IPv4 entra como host;
        // IPv6 entre corchetes no), puerto opcional de dígitos y path sólo con [A-Za-z0-9._~/-]. Sin userinfo, query,
        // fragmento, espacios, `%` ni `@`.
        $patron = '#^(https?)://([A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)*)(:([0-9]{1,5}))?(/[A-Za-z0-9._~/-]*)?$#Di';

        if (! preg_match($patron, $url, $partes)) {
            $motivo = 'tiene que ser http:// o https:// seguido de un host ASCII, un puerto opcional y un path simple (sin usuario, query, espacios ni caracteres especiales)';
        } elseif (isset($partes[7]) && $partes[7] !== '' && ((int) $partes[7] < 1 || (int) $partes[7] > 65535)) {
            $motivo = 'tiene un puerto fuera de rango (' . $partes[7] . ')';
        } else {
            // El host capturado por el mismo patrón que valida toda la URL (no por parse_url).
            $host = strtolower(rtrim($partes[2], '.'));

            if ($host === 'anthropic.com' || substr($host, -14) === '.anthropic.com') {
                $motivo = 'apunta a Anthropic (' . $host . '), que este producto no usa';
            }
        }

        if ($motivo !== null) {
            throw new BaseUrlDeIaInvalidaException('La variable ' . $variable . ' está mal configurada: ' . $motivo . '. No se hace ningún pedido.');
        }

        return $url;
    }

    /**
     * Cliente HTTP hacia el proveedor: la clave por `Authorization: Bearer` (DeepSeek la acepta así; no se
     * manda ningún header `anthropic-*`), el timeout que pide el llamador y el bloque TLS del proveedor
     * (WAMP/Windows suele requerir ca_bundle o verify_ssl=false). Es la misma lógica que tenían
     * AsistenteIaService::build_http_client() y sus dos copias, movida acá.
     *
     * @param  string  $proveedor
     * @param  int  $timeout_segundos
     * @return \Illuminate\Http\Client\PendingRequest
     */
    public static function cliente_http($proveedor, $timeout_segundos)
    {
        $proveedor = (string) $proveedor;

        // allow_redirects=false: un 307/302 hacia otro host (p. ej. Anthropic) no se sigue, porque la clave viajaría
        // en el header del segundo salto y la validación de la URL base sólo mira el primero.
        $http = Http::withHeaders([
            'Authorization' => 'Bearer ' . (string) config('services.' . $proveedor . '.api_key'),
            'content-type'  => 'application/json',
        ])->withOptions(['allow_redirects' => false])->timeout((int) $timeout_segundos);

        $verify_ssl = (bool) config('services.' . $proveedor . '.verify_ssl', true);
        $ca_bundle  = config('services.' . $proveedor . '.ca_bundle');

        if (! $verify_ssl) {
            $http = $http->withoutVerifying();
        } elseif (is_string($ca_bundle) && $ca_bundle !== '' && is_file($ca_bundle)) {
            $http = $http->withOptions(['verify' => $ca_bundle]);
        }

        return $http;
    }

    /**
     * Llama al modelo resuelto y devuelve [respuesta, modelo enviado]. Para pedidos compatibles,
     * reserva parte del timeout original para un único respaldo sin cambiar el contrato del pedido.
     * El llamador recibe una sola respuesta y recién ahí interpreta texto o ejecuta herramientas.
     */
    public static function pedir_mensaje($proveedor, int $timeout, array $payload, bool $permitir_respaldo = true, ?callable $durante_respaldo = null): array
    {
        $modelo = (string) $payload['model'];
        $alternativo = self::variante_de_respaldo($proveedor, $timeout, $payload, $permitir_respaldo);
        $url = self::url_messages($proveedor);

        if ($alternativo === null) {
            return [self::cliente_http($proveedor, $timeout)->post($url, $payload), $modelo];
        }

        $inicio = hrtime(true);
        $respuesta = null;
        $error_inicial = null;
        $timeout_inicial = $timeout - max(1, (int) floor($timeout / 4));

        try {
            $respuesta = self::cliente_http($proveedor, $timeout_inicial)->post($url, $payload);
            if (! in_array($respuesta->status(), [408, 429, 500, 502, 503, 504, 529], true)) {
                return [$respuesta, $modelo];
            }
        } catch (ConnectionException $e) {
            if (! self::es_conexion_transitoria($e)) {
                throw $e;
            }
            $error_inicial = $e;
        }

        $respaldar = function () use ($proveedor, $url, $payload, $modelo, $alternativo, $respuesta, $timeout, $inicio) {
            // El aviso de progreso también consume tiempo del presupuesto del llamador.
            $segundos_restantes = self::segundos_restantes($inicio, $timeout);
            if ($segundos_restantes < 1) {
                return null;
            }

            $datos = [
                'modelo_inicial' => $modelo,
                'modelo_de_respaldo' => $alternativo,
                'motivo' => $respuesta === null ? 'conexion' : 'http',
                'http' => $respuesta === null ? null : $respuesta->status(),
            ];

            $payload['model'] = $alternativo;
            try {
                $respaldo = self::cliente_http($proveedor, $segundos_restantes)->post($url, $payload);
            } catch (ConnectionException $e) {
                Log::warning('DeepSeek: falló la conexión con la variante de respaldo.', $datos);
                throw $e;
            }
            Log::info('DeepSeek: respondió la variante de respaldo.', $datos + ['http_de_respaldo' => $respaldo->status()]);
            return $respaldo;
        };

        try {
            $respaldo = $durante_respaldo === null
                ? $respaldar()
                : $durante_respaldo($respaldar, $respuesta === null);
        } catch (ConnectionException $e) {
            $respaldo = null;
        }

        if ($respaldo !== null && $respaldo->successful()) {
            return [$respaldo, $alternativo];
        }
        if ($error_inicial !== null) {
            throw $error_inicial;
        }
        return [$respuesta, $modelo];
    }

    /**
     * true si pedir_mensaje() mandaría este pedido a una variante alternativa cuando el modelo falla.
     * Los llamadores que ya tienen su propio reintento del MISMO modelo (el asistente, con su presupuesto
     * de tiempo y su aviso de progreso) lo usan para decidir: con variante alternativa usan el respaldo;
     * sin ella, conservan su camino de siempre. Es la misma decisión que toma pedir_mensaje().
     */
    public static function tiene_respaldo($proveedor, int $timeout, array $payload, bool $permitir_respaldo = true): bool
    {
        return self::variante_de_respaldo($proveedor, $timeout, $payload, $permitir_respaldo) !== null;
    }

    private static function variante_de_respaldo($proveedor, int $timeout, array $payload, bool $permitir_respaldo): ?string
    {
        if ($proveedor !== self::DEEPSEEK || ! $permitir_respaldo || $timeout < 2 || ! isset($payload['model'])) {
            return null;
        }
        return self::alternativo_de_deepseek((string) $payload['model'], $payload);
    }

    public static function segundos_restantes($inicio, int $timeout): int
    {
        return max(0, $timeout - (int) ceil((hrtime(true) - $inicio) / 1e9));
    }

    private static function alternativo_de_deepseek(string $modelo, array $payload): ?string
    {
        if (! empty($payload['stream'])) {
            return null;
        }
        foreach ($payload['tools'] ?? [] as $herramienta) {
            if (! is_array($herramienta) || array_key_exists('type', $herramienta) || ! isset($herramienta['input_schema'])) {
                return null;
            }
        }
        if ($modelo === 'deepseek-v4-pro') {
            return 'deepseek-flash';
        }
        if (in_array($modelo, ['deepseek-flash', 'deepseek-v4-flash', 'deepseek-v4-flash-vision-exp'], true)
            && ! self::requiere_vision($payload['messages'] ?? [])) {
            return 'deepseek-v4-pro';
        }
        return null;
    }

    private static function requiere_vision(array $bloques): bool
    {
        foreach ($bloques as $bloque) {
            if (! is_array($bloque)) {
                continue;
            }
            if (in_array($bloque['type'] ?? null, ['image', 'image_url', 'document'], true) || self::requiere_vision($bloque)) {
                return true;
            }
        }
        return false;
    }

    private static function es_conexion_transitoria(ConnectionException $e): bool
    {
        $causa = $e->getPrevious();
        $errno = null;
        if ($causa instanceof \GuzzleHttp\Exception\ConnectException) {
            $errno = $causa->getHandlerContext()['errno'] ?? null;
        }
        if ($errno === null && preg_match('/cURL error (\d+)\b/i', $e->getMessage(), $coincide)) {
            $errno = $coincide[1];
        }
        if ($errno !== null) {
            return in_array((int) $errno, [5, 6, 7, 18, 28, 52, 55, 56, 92], true);
        }
        return preg_match('/\b(?:timed?\s*out|timeout|connection (?:reset|refused))\b/i', $e->getMessage()) === 1;
    }

    /**
     * Le suma la clave `thinking` al payload SOLO si hay un bloque que mandar: con null el payload vuelve
     * tal cual.
     *
     * 🔴 Y CON EL THINKING PRENDIDO SUBE `max_tokens` AL TECHO DE PROFUNDO. No está documentado si
     * el endpoint compatible de DeepSeek cuenta los tokens de razonamiento contra
     * `max_tokens` (en el formato OpenAI no los cuenta; en el de Anthropic sí): con los 1500 del
     * asistente, un razonamiento largo podría agotar el techo antes de escribir una sola palabra
     * de respuesta, y Profundo cortaría "sin texto". Por eso, cuando el `thinking` que se agrega es
     * `enabled`, el techo del payload se sube a `services.deepseek.max_tokens_profundo` si el que
     * trae es menor — nunca se baja. Es inocuo para el costo: la salida se paga por token
     * GENERADO, no por el techo declarado.
     *
     * @param  array  $payload
     * @param  array|null  $thinking
     * @return array
     */
    public static function agregar_thinking(array $payload, $thinking): array
    {
        if (is_null($thinking)) {

            return $payload;
        }

        $payload['thinking'] = $thinking;

        if (isset($thinking['type']) && (string) $thinking['type'] === 'enabled') {

            $techo_profundo = (int) config('services.deepseek.max_tokens_profundo');
            $techo_actual   = isset($payload['max_tokens']) ? (int) $payload['max_tokens'] : 0;

            if ($techo_profundo > $techo_actual) {
                $payload['max_tokens'] = $techo_profundo;
            }
        }

        return $payload;
    }

    /**
     * 🔴 UN TURNO NO PUEDE PASAR DE THINKING APAGADO A PRENDIDO A MITAD DE CAMINO (medido contra la
     * API real de DeepSeek en demo3, 23/9/2026: HTTP 400 "The `content[].thinking` in the thinking
     * mode must be passed back to the API").
     *
     * Con `thinking: enabled` DeepSeek exige que cada turno del assistant que trae un `tool_use`
     * lleve también su bloque `thinking`, devuelto tal cual. Un turno que arrancó con el thinking
     * apagado (Ágil) y ya dio una vuelta de tool_use NO tiene esos bloques —el modelo no pensó—, y
     * no se pueden inventar. Si el loop escala a Profundo después de esa vuelta y prende el
     * thinking, DeepSeek rechaza el pedido entero y la persona ve "se me cortó la conexión" en cada
     * reintento (le pasó a un dueño en Ágil pidiendo crear un proveedor desde una factura: el
     * `tool_use` de `proponer_*` dispara el escalado y la vuelta siguiente moría).
     *
     * Por eso, si el thinking que se quiere mandar es `enabled` y el historial ya tiene un turno
     * assistant con `tool_use` sin bloque `thinking`, esa llamada va con el thinking apagado: el
     * MODELO sigue siendo el escalado (Pro), solo que sin razonamiento explícito, que es lo único
     * que DeepSeek acepta con ese historial. Un turno que arranca con el thinking prendido
     * (dueño en Profundo) guarda los bloques que devolvió el modelo y no se toca. Sin `thinking`
     * (null) y con `disabled` el resultado es el mismo que entró.
     *
     * @param  array|null  $thinking  El bloque que eligió modelo_del_asistente().
     * @param  array  $messages  Los mensajes que van en este pedido.
     * @return array|null
     */
    public static function thinking_apto_para_historial($thinking, array $messages)
    {
        if (! is_array($thinking) || ! isset($thinking['type']) || (string) $thinking['type'] !== 'enabled') {

            return $thinking;
        }

        foreach ($messages as $mensaje) {

            if (! is_array($mensaje) || ($mensaje['role'] ?? '') !== 'assistant' || ! isset($mensaje['content']) || ! is_array($mensaje['content'])) {
                continue;
            }

            $tiene_tool_use = false;
            $tiene_thinking = false;

            foreach ($mensaje['content'] as $bloque) {

                $tipo = is_array($bloque) && isset($bloque['type']) ? (string) $bloque['type'] : '';

                if ($tipo === 'tool_use') {
                    $tiene_tool_use = true;
                }

                if ($tipo === 'thinking' || $tipo === 'redacted_thinking') {
                    $tiene_thinking = true;
                }
            }

            if ($tiene_tool_use && ! $tiene_thinking) {

                return ['type' => 'disabled'];
            }
        }

        return $thinking;
    }

    /**
     * true si la respuesta fallida es un error transitorio (el proveedor saturado), que se le cuenta
     * a la persona como "sobrecargado, probá en unos segundos" y no como una falla técnica.
     *
     * @param  \Illuminate\Http\Client\Response  $response
     * @return bool
     */
    public static function es_error_transitorio($response): bool
    {
        $error_body = $response->json();
        $error_type = is_array($error_body) && isset($error_body['error']['type']) ? $error_body['error']['type'] : null;

        if (! is_null($error_type) && in_array((string) $error_type, self::TIPOS_DE_ERROR_TRANSITORIO, true)) {

            return true;
        }

        return in_array((int) $response->status(), self::CODIGOS_HTTP_TRANSITORIOS, true);
    }

    /**
     * true si la respuesta fallida es un rechazo por FALTA DE SALDO o de facturación del proveedor
     * (misión asistente-diario-20261118, M1): HTTP 402 (DeepSeek: «Insufficient Balance»), tipo de error
     * `billing_error` / `insufficient_*` o un mensaje de saldo insuficiente. NO es transitorio: reintentar no sirve hasta que alguien cargue saldo, así que
     * no se le dice a la persona «probá en unos segundos».
     *
     * @param  \Illuminate\Http\Client\Response  $response
     * @return bool
     */
    public static function es_error_de_saldo($response): bool
    {
        if ((int) $response->status() === 402) {

            return true;
        }

        $error_body = $response->json();
        $error      = is_array($error_body) && isset($error_body['error']) ? $error_body['error'] : null;
        $tipo       = is_array($error) && isset($error['type']) ? strtolower((string) $error['type']) : '';
        $mensaje    = is_array($error) && isset($error['message']) ? strtolower((string) $error['message']) : '';

        if ($tipo === 'billing_error' || strpos($tipo, 'insufficient') === 0) {

            return true;
        }

        return strpos($mensaje, 'insufficient balance') !== false;
    }

    /**
     * El id del modelo, o el general del proveedor si el preferido vino vacío (config mal armada):
     * un negocio nunca queda sin modelo.
     *
     * @param  string  $modelo
     * @param  string  $proveedor
     * @return string
     */
    protected static function modelo_o_general($modelo, $proveedor): string
    {
        if ((string) $modelo !== '') {

            return (string) $modelo;
        }

        return (string) config('services.' . (string) $proveedor . '.model');
    }

    /**
     * El bloque `thinking` que se le manda a DeepSeek: `{type: enabled}` para profundo y
     * `{type: disabled}` para el resto, con el valor de config por si hay que moverlo por .env.
     *
     * Con `enabled` viaja también `budget_tokens`, y no porque DeepSeek lo use: su doc dice que lo
     * ignora. Va porque el esquema de Anthropic —que es el que este endpoint imita— lo exige junto
     * con `enabled` (y menor que `max_tokens`), y si la validación de DeepSeek copia ese esquema, un
     * `enabled` pelado rebota con 400 en el primer uso real de Profundo. Mandarlo no cuesta nada;
     * omitirlo puede costar la funcionalidad entera. Queda por debajo de `max_tokens_profundo`.
     *
     * Es PUBLIC desde la misión modelos-ia-por-cliente (30/9/2026): ModelosIaHelper la usa para el
     * bloque `thinking` de las opciones de DeepSeek de las tareas que no son el asistente (WhatsApp,
     * imágenes, Excel). Solo cambió la visibilidad; el comportamiento es el mismo de siempre.
     *
     * @param  bool  $es_profundo
     * @return array{type:string, budget_tokens?:int}
     */
    public static function thinking_de_deepseek($es_profundo): array
    {
        $tipo = (string) config($es_profundo ? 'services.deepseek.thinking_profundo' : 'services.deepseek.thinking_agil');

        if ($tipo === '') {
            $tipo = $es_profundo ? 'enabled' : 'disabled';
        }

        if ($tipo !== 'enabled') {

            return ['type' => $tipo];
        }

        $techo  = (int) config('services.deepseek.max_tokens_profundo', 8000);
        $budget = (int) config('services.deepseek.thinking_budget_tokens', 4000);

        if ($budget >= $techo) {
            $budget = (int) floor($techo / 2);
        }

        return ['type' => 'enabled', 'budget_tokens' => max(1024, $budget)];
    }
}
