<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Helpers\inventoryPerformance\StockMinimoAlertaHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\Article;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Preferencia opcional «alertar stock mínimo» en la ficha del artículo (misión
 * stock-minimo-alertas-e-import, cliente 17). Sólo en `article.store` y `article.update`
 * (ver routes/api.php): el ArticleController no se toca, así sus nombres, verbos, middleware previo y
 * contrato de respuesta quedan como estaban.
 *
 * - Ausencia de la clave (o null): no hace nada. Un cliente viejo mantiene el comportamiento anterior
 *   y el valor guardado no se pisa; en el alta queda el default de la base (prendido).
 * - Con la clave: se interpreta como booleano (JSON `true`/`false` o formulario "true"/"false"/"1"/"0").
 *   Un entero 0/1 (valor crudo de la fila) se ignora como si faltara la clave.
 *   Un valor que no es booleano responde 422 antes de cualquier efecto.
 * - Un valor igual al guardado no escribe ni pide permiso (la SPA puede mandar siempre la clave).
 *   Cambiarlo exige poder editar mínimos a nivel comercio (`article.stock_min_max` o admin) y no estar
 *   acotado a una sucursal, porque afecta a todas.
 * - Update: el id llega por la ruta y por el cuerpo; si la clave viene, los dos tienen que coincidir y el
 *   artículo ser del comercio ANTES de cualquier efecto (si no, 404). La preferencia se escribe antes del
 *   controlador, así su `fullModel` ya devuelve el valor real.
 * - Store: la preferencia se escribe después de crear, con el id generado, y se refleja en la respuesta
 *   sin tocar otras claves.
 * - Todo va en una transacción junto con la acción del controlador: si el controlador falla (excepción o
 *   respuesta que no es 2xx) se revierte también la preferencia. Con el commit hecho se parchea la fila del
 *   artículo en el último reporte (StockMinimoAlertaHelper, bajo su candado corto) para que «Avisar» se
 *   vea en la solapa sin esperar al reporte; si eso falla no se rompe la respuesta de un guardado ya
 *   confirmado (el filtro de lectura cubre al apagar, y el próximo reporte cubre al prender).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promoción de constructor, readonly, enum ni #[...].
 */
class ApplyArticleStockMinimoPreference
{
    /** Clave de la preferencia en el cuerpo del request. */
    const CLAVE = 'alertar_stock_minimo';

    /**
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure                   $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $crudo = $request->input(self::CLAVE);

        // Ausencia (o null): flujo anterior intacto.
        if (!$request->has(self::CLAVE) || is_null($crudo)) {
            return $next($request);
        }

        // Un entero 0/1 es el valor crudo de la fila (PDO) que el modelo de la SPA copia entero al enviar:
        // no es un envío deliberado y se ignora. La SPA manda un booleano explícito.
        if (is_int($crudo) && ($crudo === 0 || $crudo === 1)) {
            return $next($request);
        }

        $valor = StockMinimoAlertaHelper::interpretar_booleano($crudo);
        if (is_null($valor)) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors'  => [self::CLAVE => ['El valor de alertar stock mínimo no es válido.']],
            ], 422);
        }

        $persona = $request->user();
        if (is_null($persona)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        $owner_id = UserHelper::userId();

        $es_alta = $request->isMethod('POST');
        $article_id = null;
        $actual = null;

        if (!$es_alta) {
            // El recurso acepta el id por la ruta y por el cuerpo: los dos deben ser el mismo número
            // positivo y el artículo del comercio, antes de escribir nada.
            $de_ruta = $this->id_valido($request->route('article'));
            $de_cuerpo = $this->id_valido($request->input('id'));
            if (is_null($de_ruta) || is_null($de_cuerpo) || $de_ruta !== $de_cuerpo) {
                return response()->json(['message' => 'No se encontró el artículo.'], 404);
            }
            $article_id = $de_ruta;
            $actual = Article::where('user_id', $owner_id)->where('id', $article_id)->first(['id', 'alertar_stock_minimo']);
            if (is_null($actual)) {
                return response()->json(['message' => 'No se encontró el artículo.'], 404);
            }
        }

        // Alta: nace prendido (default de la base); update: lo guardado. Sólo un cambio real pide permiso.
        $guardado = $es_alta ? true : (bool) $actual->alertar_stock_minimo;
        $cambia = $valor !== $guardado;

        if ($cambia && !StockMinimoAlertaHelper::puede_cambiar_aviso($persona)) {
            return response()->json(['message' => 'No tenés permiso para cambiar el aviso de stock mínimo.'], 403);
        }

        if (!$cambia) {
            return $next($request);
        }

        // Nivel previo: si el controlador deja transacciones sin cerrar, se vuelve exactamente acá.
        $nivel = DB::transactionLevel();
        DB::beginTransaction();
        try {
            if (!$es_alta) {
                // Antes de que corra el controlador: su fullModel ya devuelve el valor real.
                Article::where('user_id', $owner_id)->where('id', $article_id)->update([self::CLAVE => $valor]);
            }

            $response = $next($request);

            if (!$this->es_exitosa($response)) {
                DB::rollBack($nivel);
                return $response;
            }

            if ($es_alta) {
                $article_id = $this->id_creado($response);
                if (is_null($article_id)) {
                    // Sin el id del artículo creado no se puede aplicar la preferencia: se revierte todo.
                    DB::rollBack($nivel);
                    Log::error('ApplyArticleStockMinimoPreference: la respuesta del alta no trae model.id.');
                    return response()->json(['message' => 'No se pudo guardar el artículo.'], 500);
                }
                Article::where('user_id', $owner_id)->where('id', $article_id)->update([self::CLAVE => $valor]);
                $response = $this->reflejar_en_respuesta($response, $valor);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack($nivel);
            throw $e;
        }

        // Con el guardado confirmado, la fila del artículo en el último reporte.
        try {
            StockMinimoAlertaHelper::refrescar_articulo($owner_id, $article_id);
        } catch (\Throwable $e) {
            Log::warning('ApplyArticleStockMinimoPreference: no se pudo parchear el reporte de stock mínimo.', [
                'article_id' => $article_id,
                'mensaje'    => $e->getMessage(),
            ]);
        }

        return $response;
    }

    /**
     * Id positivo escrito como número (entero o texto de dígitos), como string; null si no lo es.
     *
     * @param  mixed  $valor
     * @return string|null
     */
    protected function id_valido($valor)
    {
        if (is_int($valor)) {
            $valor = (string) $valor;
        }
        if (!is_string($valor) || !ctype_digit($valor) || (int) $valor < 1) {
            return null;
        }

        return (string) (int) $valor;
    }

    /**
     * ¿El controlador respondió con éxito (2xx)?
     *
     * @param  mixed  $response
     * @return bool
     */
    protected function es_exitosa($response)
    {
        return method_exists($response, 'getStatusCode')
            && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
    }

    /**
     * Id del artículo recién creado, leído de `model.id` de la respuesta JSON del alta.
     *
     * @param  mixed  $response
     * @return int|null
     */
    protected function id_creado($response)
    {
        if (!($response instanceof JsonResponse)) {
            return null;
        }
        $datos = $response->getData();

        return isset($datos->model->id) ? (int) $datos->model->id : null;
    }

    /**
     * Refleja el booleano en `model.alertar_stock_minimo` de la respuesta del alta, sin tocar otras claves.
     *
     * @param  \Illuminate\Http\JsonResponse  $response
     * @param  bool                            $valor
     * @return \Illuminate\Http\JsonResponse
     */
    protected function reflejar_en_respuesta($response, $valor)
    {
        // Como objeto (no como array): conserva la diferencia entre {} y [] del resto de la respuesta.
        $datos = $response->getData();
        $datos->model->{self::CLAVE} = $valor;
        $response->setData($datos);

        return $response;
    }
}
