<?php

namespace App\Services\Meta;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Cliente mínimo de Graph (la API de Meta) para UN token, misión meta-conexion-clientes (10/12/2026).
 *
 * Lo que garantiza:
 *  - Versión fija (`services.meta.graph_version`) y timeout (`services.meta.timeout`).
 *  - El token viaja en `Authorization: Bearer`, nunca en la URL (Guzzle copia la URI en sus excepciones).
 *  - Sin redirecciones, y los errores de Graph salen como `MetaGraphException` (sin token, con `code` y
 *    `subcode` de Meta) para que el que llama decida (reconectar, reintentar, informar).
 *  - 🔴 LISTA BLANCA DE ESCRITURAS (decisión 6 del plan): lo único que se puede escribir es publicar un posteo
 *    (`POST {page}/feed`, `POST {page}/photos`, `POST {ig}/media`, `POST {ig}/media_publish`) y revocar los
 *    permisos (`DELETE me/permissions`). Con `services.meta.anuncios_disponibles` prendido (misión
 *    meta-campanas-agente) se suma la lista precisa de `MetaReglasDeEscritura` (crear siempre en pausa, con tope) y
 *    lo que cubra una `AutorizacionDeGastoMeta`. Cualquier otro método distinto de GET lanza
 *    `MetaOperacionNoPermitidaException` ANTES de que salga el pedido: crear campañas, activar, pausar o tocar
 *    presupuestos no es alcanzable desde acá, ni siquiera por un error del agente.
 *
 * Las rutas son relativas a la versión (`101/photos`, `me/accounts`, `act_301/insights`).
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaGraphClient
{
    /** Base de Graph (sin versión). */
    const BASE = 'https://graph.facebook.com';

    /**
     * POST permitidos: `<id numérico>/<recurso>`. Los ids de Página y de cuenta de Instagram son numéricos; un
     * id con `act_` (cuenta publicitaria) o cualquier otro objeto no entra.
     */
    const PATRON_DE_POST_PERMITIDO = '#^[0-9]+/(feed|photos|media|media_publish)$#';

    /** Único DELETE permitido: revocar los permisos de la app (desconectar). */
    const RUTA_DE_DELETE_PERMITIDA = 'me/permissions';

    /** Token con el que se firman los pedidos (se manda en `Authorization: Bearer`). */
    protected $token;

    /**
     * Permiso de gasto de una tarjeta confirmada (misión meta-campanas-agente). Null en el cliente normal: sólo lo
     * lleva el CLON que devuelve `con_autorizacion()`.
     *
     * @var \App\Services\Meta\AutorizacionDeGastoMeta|null
     */
    protected $autorizacion = null;

    /**
     * @param  string  $token  Token de acceso (de usuario o de Página) con el que salen los pedidos.
     */
    public function __construct($token)
    {
        $this->token = (string) $token;
    }

    /**
     * Devuelve un CLON de este cliente que, además de lo de siempre, deja pasar las escrituras de gasto que cubre la
     * autorización (activar, presupuesto, tope, fecha de fin de objetos que ya existen). El cliente original no cambia.
     *
     * @param  \App\Services\Meta\AutorizacionDeGastoMeta  $autorizacion  Sale de una tarjeta `gasto_meta` en curso.
     * @return \App\Services\Meta\MetaGraphClient
     */
    public function con_autorizacion(AutorizacionDeGastoMeta $autorizacion)
    {
        $clon = clone $this;
        $clon->autorizacion = $autorizacion;

        return $clon;
    }

    /**
     * Lectura (GET). Los valores de `$query` que sean arrays se mandan tal cual (http_build_query).
     *
     * @param  string  $ruta  Ruta relativa a la versión (`me/accounts`).
     * @param  array  $query  Parámetros de la query (`fields`, `limit`, ...).
     * @return array  El JSON de la respuesta.
     *
     * @throws MetaGraphException
     */
    public function get($ruta, array $query = [])
    {
        return $this->enviar('GET', $ruta, $query);
    }

    /**
     * Escritura (POST). Sólo las rutas de la lista blanca.
     *
     * @param  string  $ruta  Ruta relativa a la versión (`101/photos`).
     * @param  array  $datos  Cuerpo del pedido.
     * @return array  El JSON de la respuesta.
     *
     * @throws MetaOperacionNoPermitidaException  Si la ruta no está en la lista blanca (no sale ningún pedido).
     * @throws MetaGraphException
     */
    public function post($ruta, array $datos = [])
    {
        $ruta = $this->normalizar($ruta);

        // Publicar un posteo (lo de la misión meta-conexion-clientes) sigue igual que siempre.
        if (preg_match(self::PATRON_DE_POST_PERMITIDO, $ruta) !== 1) {

            // Lo demás (anuncios) lo decide la lista blanca precisa; apagado el interruptor, nada de eso pasa.
            $motivo = MetaReglasDeEscritura::motivo_de_rechazo_del_post($ruta, $datos, $this->autorizacion);

            if (!is_null($motivo)) {

                throw new MetaOperacionNoPermitidaException('Operación de escritura no permitida en Meta: POST ' . $ruta . ' (' . $motivo . ')');
            }
        }

        return $this->enviar('POST', $ruta, $datos);
    }

    /**
     * Borrado (DELETE). Sólo revocar los permisos de la app.
     *
     * @param  string  $ruta  Ruta relativa a la versión (`me/permissions`).
     * @param  array  $datos  Cuerpo del pedido.
     * @return array  El JSON de la respuesta.
     *
     * @throws MetaOperacionNoPermitidaException  Si la ruta no está en la lista blanca (no sale ningún pedido).
     * @throws MetaGraphException
     */
    public function delete($ruta, array $datos = [])
    {
        $ruta = $this->normalizar($ruta);

        if ($ruta !== self::RUTA_DE_DELETE_PERMITIDA) {

            throw new MetaOperacionNoPermitidaException('Operación de borrado no permitida en Meta: DELETE ' . $ruta);
        }

        return $this->enviar('DELETE', $ruta, $datos);
    }

    /**
     * La URL base con la versión configurada.
     *
     * @return string
     */
    public static function base_url()
    {
        $version = trim((string) config('services.meta.graph_version'));

        return self::BASE . '/' . ($version !== '' ? $version : 'v24.0');
    }

    /**
     * Saca las barras de los bordes y los espacios: lo que se compara contra la lista blanca es la ruta limpia.
     *
     * @param  string  $ruta
     * @return string
     */
    protected function normalizar($ruta)
    {
        return trim((string) $ruta, "/ \t\n\r");
    }

    /**
     * Manda el pedido y traduce la respuesta.
     *
     * @param  string  $metodo  GET, POST o DELETE.
     * @param  string  $ruta  Ruta ya normalizada.
     * @param  array  $datos  Query (GET) o cuerpo JSON (POST y DELETE).
     * @return array
     *
     * @throws MetaGraphException
     */
    protected function enviar($metodo, $ruta, array $datos)
    {
        $ruta = $this->normalizar($ruta);

        $pedido = Http::withToken($this->token)
            ->acceptJson()
            ->timeout((int) config('services.meta.timeout', 20))
            ->withOptions(['allow_redirects' => false]);

        $url = self::base_url() . '/' . $ruta;

        try {

            if ($metodo === 'GET') {

                $respuesta = $pedido->get($url, $datos);

            } elseif ($metodo === 'POST') {

                $respuesta = $pedido->asJson()->post($url, $datos);

            } else {

                $respuesta = $pedido->asJson()->delete($url, $datos);
            }

        } catch (ConnectionException $e) {

            // El mensaje de Guzzle trae la URL, que acá no tiene credenciales, pero igual no se repite.
            throw new MetaGraphException('Meta no respondió (sin conexión o demoró demasiado).', 0);
        }

        if ($respuesta->failed()) {

            $cuerpo = $respuesta->json();
            $error = is_array($cuerpo) && isset($cuerpo['error']) && is_array($cuerpo['error']) ? $cuerpo['error'] : [];

            $mensaje = isset($error['message']) && is_string($error['message']) && $error['message'] !== ''
                ? $error['message']
                : 'Meta contestó con el estado ' . $respuesta->status() . '.';

            throw new MetaGraphException(
                $mensaje,
                $respuesta->status(),
                isset($error['code']) ? (int) $error['code'] : null,
                isset($error['error_subcode']) ? (int) $error['error_subcode'] : null
            );
        }

        $json = $respuesta->json();

        return is_array($json) ? $json : [];
    }
}
