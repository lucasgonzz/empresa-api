<?php

namespace App\Services\TiendaNube;

use App\Http\Controllers\Helpers\ArticleChannelDescriptionHelper;
use App\Http\Controllers\Helpers\DescriptionHtmlHelper;
use App\Services\TiendaNube\BaseTiendaNubeService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

class TiendaNubeProductDescriptionService extends BaseTiendaNubeService
{
    /**
     * Cantidad de intentos del pedido de descripción (1 inicial + reintentos transitorios).
     */
    const INTENTOS = 3;

    /**
     * Largo máximo del extracto del cuerpo de error de Tienda Nube que se guarda en logs y mensajes.
     */
    const LARGO_EXTRACTO = 200;

    /**
     * @param int|null $user_id Usuario dueño del conector TN.
     */
    public function __construct($user_id = null)
    {
        parent::__construct($user_id);
    }

    /**
     * Resuelve el HTML de descripción que se publica en Tienda Nube para un artículo.
     *
     * Precedencia:
     *  1. Fuente 'manual': la descripción general saneada; si queda vacía NO se resucitan filas ni el
     *     texto plano (el usuario la vació a propósito).
     *  2. Cualquier otra fuente ('rows' o legado null): la descripción general saneada; si no hay,
     *     todas las filas de `descriptions` con sus títulos; si no hay, el texto plano escapado.
     * No se usa la descripción de otros canales (tienda propia, Mercado Libre).
     *
     * @param \App\Models\Article $article Artículo con sus campos de descripción cargados.
     * @return string|null HTML saneado, o null si no hay nada para enviar.
     */
    public static function html_para_tienda_nube($article)
    {
        // Se re-sanea siempre (idempotente): el campo pudo escribirse sin pasar por el saneado del formulario.
        $general = DescriptionHtmlHelper::sanitize($article->general_description);

        if ($article->general_description_source === ArticleChannelDescriptionHelper::SOURCE_MANUAL) {
            return $general;
        }

        if (!is_null($general)) {
            return $general;
        }

        // Legado: todas las filas, con títulos y en el orden de la ficha.
        $filas_html = ArticleChannelDescriptionHelper::rows_to_html(
            ArticleChannelDescriptionHelper::rows_of_article($article->id)
        );

        if (!is_null($filas_html)) {
            return $filas_html;
        }

        // Último recurso: la copia plana, escapada y con párrafos.
        return DescriptionHtmlHelper::from_plain_text($article->descripcion);
    }

    /**
     * Actualiza la descripción (con su formato HTML) de un producto ya vinculado en Tienda Nube.
     *
     * Si no hay descripción para enviar no hace ningún pedido (no pisa la remota con vacío). Ante un
     * rechazo o una caída lanza RuntimeException con un motivo claro y deja un log sin el contenido.
     *
     * @param \App\Models\Article $article Artículo con `tiendanube_product_id`.
     * @return array|null Respuesta de Tienda Nube, o null si no había nada para enviar.
     * @throws \RuntimeException Si Tienda Nube rechaza la descripción o no responde.
     */
    public function update_descriptions($article)
    {
        $html = self::html_para_tienda_nube($article);

        if (is_null($html)) {
            return null;
        }

        // Único dato del pedido: ni stock, ni precio, ni variantes, ni nombre.
        $payload = [
            'description' => ['es' => $html],
        ];

        $endpoint = "/{$this->store_id}/products/{$article->tiendanube_product_id}";

        try {
            // Se pisa el retry del cliente base: sólo se reintenta lo transitorio (5xx, 429, conexión).
            $response = $this->http()
                ->retry(self::INTENTOS, 500, function ($exception) {
                    return self::es_error_transitorio($exception);
                })
                ->put($endpoint, $payload);
        } catch (RequestException $e) {
            $status = $e->response->status();
            $this->fallar_descripcion($article, $html, $status, $e->response->body());
        } catch (ConnectionException $e) {
            $this->fallar_descripcion($article, $html, null, '');
        }

        // Por si algún día el cliente no lanza ante 4xx/5xx.
        if ($response->failed()) {
            $this->fallar_descripcion($article, $html, $response->status(), $response->body());
        }

        Log::info('tienda_nube_descripcion_enviada', [
            'article_id'    => $article->id,
            'product_id'    => $article->tiendanube_product_id,
            'longitud_html' => strlen($html),
        ]);

        return $response->json();
    }

    /**
     * Indica si un error del pedido justifica reintentar: caída de conexión, 5xx o 429.
     *
     * @param \Throwable $exception Excepción que dejó el intento.
     * @return bool
     */
    public static function es_error_transitorio($exception)
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        if ($exception instanceof RequestException) {
            $status = $exception->response->status();

            return $status >= 500 || $status == 429;
        }

        return false;
    }

    /**
     * Registra el error (sin el contenido íntegro) y lanza la RuntimeException con el motivo para el usuario.
     * No encadena la excepción original: su mensaje trae un resumen del cuerpo de Tienda Nube.
     *
     * @param \App\Models\Article $article Artículo que se estaba sincronizando.
     * @param string              $html    HTML que se intentó enviar (sólo se usa su longitud).
     * @param int|null            $status  Código HTTP, o null si fue un error de conexión.
     * @param string              $body    Cuerpo de la respuesta de Tienda Nube (sólo se usa un extracto).
     * @return void
     * @throws \RuntimeException Siempre.
     */
    protected function fallar_descripcion($article, $html, $status, $body)
    {
        $extracto = self::extracto_de_cuerpo($body);

        Log::error('tienda_nube_descripcion_error', [
            'article_id'    => $article->id,
            'product_id'    => $article->tiendanube_product_id,
            'store_id'      => $this->store_id,
            'status'        => $status,
            'intentos'      => self::es_transitorio_por_status($status) ? self::INTENTOS : 1,
            'longitud_html' => strlen($html),
            'extracto'      => $extracto,
        ]);

        $nombre = $article->name;

        if (is_null($status)) {
            $mensaje = "No se pudo conectar con Tienda Nube para actualizar la descripción de «{$nombre}» después de "
                . self::INTENTOS . " intentos. La publicación conserva la descripción anterior. "
                . "Volvé a guardar el artículo más tarde para reintentar.";
        } elseif (self::es_transitorio_por_status($status)) {
            $mensaje = "Tienda Nube no respondió al actualizar la descripción de «{$nombre}» (código {$status}) después de "
                . self::INTENTOS . " intentos. La publicación conserva la descripción anterior. "
                . "Volvé a guardar el artículo más tarde para reintentar.";
        } else {
            $detalle = $extracto === '' ? "código {$status}" : "código {$status}: {$extracto}";
            $mensaje = "Tienda Nube rechazó la descripción de «{$nombre}» ({$detalle}). "
                . "La publicación conserva la descripción anterior. "
                . "Revisá el texto y volvé a guardar el artículo para reintentar.";
        }

        throw new \RuntimeException($mensaje);
    }

    /**
     * Indica si un código HTTP corresponde a un error transitorio (5xx o 429).
     *
     * @param int|null $status Código HTTP.
     * @return bool
     */
    protected static function es_transitorio_por_status($status)
    {
        return !is_null($status) && ($status >= 500 || $status == 429);
    }

    /**
     * Arma un extracto corto y legible del cuerpo de error: sin etiquetas, espacios colapsados y
     * recortado a LARGO_EXTRACTO caracteres (con "…" si se cortó).
     *
     * @param string $body Cuerpo de la respuesta.
     * @return string Extracto (vacío si no hay cuerpo).
     */
    protected static function extracto_de_cuerpo($body)
    {
        $texto = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $body)));

        if (mb_strlen($texto) > self::LARGO_EXTRACTO) {
            return mb_substr($texto, 0, self::LARGO_EXTRACTO) . '…';
        }

        return $texto;
    }
}
