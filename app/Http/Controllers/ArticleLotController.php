<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\lotes\ActivarLotesHelper;
use App\Http\Controllers\Helpers\lotes\BajaDeLoteHelper;
use App\Http\Controllers\Helpers\lotes\LoteFefoHelper;
use App\Http\Controllers\Helpers\lotes\TrazabilidadLoteHelper;
use App\Models\Article;
use App\Models\ArticleLot;
use Illuminate\Http\Request;

/**
 * Endpoints de "Lotes y vencimientos" (mision lotes-formulas-remitos, a1). Todos van bajo
 * `auth:sanctum` + `check_extencion_empresa:lotes_vencimientos`. La logica vive en
 * `App\Http\Controllers\Helpers\lotes\*`; el controlador solo traduce request y respuesta.
 *
 * (Extiende `Controller`: `CommonLaravel\__base_controller` es solo la plantilla de copiar y
 * pegar del proyecto, no una clase; todos los controladores reales extienden `Controller`.)
 */
class ArticleLotController extends Controller
{
    /**
     * Listado paginado de lotes con filtros de vencimiento.
     *
     * @param \Illuminate\Http\Request $request  estado, article_id, address_id, con_saldo, per_page.
     * @return \Illuminate\Http\JsonResponse  ['models' => paginador de Laravel].
     */
    public function index(Request $request)
    {
        return response()->json(['models' => LoteFefoHelper::listar($request, $this->userId())], 200);
    }

    /**
     * Un lote con su articulo y sus saldos.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function show($id)
    {
        $lote = $this->lote_del_dueno($id);

        if (is_null($lote)) {
            return response()->json(['message' => 'No encontramos el lote'], 404);
        }

        return response()->json(['model' => $this->fullModel('ArticleLot', $lote->id)], 200);
    }

    /**
     * Edita los datos del lote (codigo, vencimiento, notas). No cambia saldos.
     *
     * @param \Illuminate\Http\Request $request
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function update(Request $request, $id)
    {
        $lote = $this->lote_del_dueno($id);

        if (is_null($lote)) {
            return response()->json(['message' => 'No encontramos el lote'], 404);
        }

        if ($request->has('code') && !$lote->is_unidentified) {
            $lote->code = $request->code;
        }

        if ($request->has('expiration_date')) {
            $lote->expiration_date = $request->expiration_date ? $request->expiration_date : null;
        }

        if ($request->has('notes')) {
            $lote->notes = $request->notes;
        }

        $lote->save();

        return response()->json(['model' => $this->fullModel('ArticleLot', $lote->id)], 200);
    }

    /**
     * Trazabilidad del lote: de donde vino y a donde fue.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['de_donde_vino' => [...], 'a_donde_fue' => [...]].
     */
    public function trazabilidad($id)
    {
        $lote = $this->lote_del_dueno($id);

        if (is_null($lote)) {
            return response()->json(['message' => 'No encontramos el lote'], 404);
        }

        return response()->json(TrazabilidadLoteHelper::de_lote($lote), 200);
    }

    /**
     * Vista previa del reparto FEFO de una cantidad en un deposito.
     *
     * @param \Illuminate\Http\Request $request  article_id, address_id (opcional), amount.
     * @return \Illuminate\Http\JsonResponse  ['partes' => [...con codigo y vencimiento], 'faltante' => float].
     */
    public function fefo(Request $request)
    {
        $article = Article::where('id', $request->article_id)->where('user_id', $this->userId())->first();

        if (is_null($article)) {
            return response()->json(['message' => 'No encontramos el artículo'], 404);
        }

        $address_id = $request->filled('address_id') && $request->address_id != 0 ? $request->address_id : null;

        $propuesta = LoteFefoHelper::proponer($article->id, $address_id, (float) $request->amount);

        // Cada parte con el codigo y vencimiento del lote, para mostrarla en pantalla.
        foreach ($propuesta['partes'] as $indice => $parte) {

            $lote = ArticleLot::find($parte['article_lot_id']);

            $propuesta['partes'][$indice]['code'] = is_null($lote) ? null : $lote->code;
            $propuesta['partes'][$indice]['expiration_date'] = is_null($lote) ? null : $lote->expiration_date;
        }

        return response()->json($propuesta, 200);
    }

    /**
     * Da de baja el saldo de un lote (un movimiento "Baja de lote" por deposito).
     *
     * @param \Illuminate\Http\Request $request  address_id (opcional), observations.
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function baja(Request $request, $id)
    {
        $resultado = BajaDeLoteHelper::dar_de_baja($id, $request->address_id, $request->observations, $this->userId());

        if ($resultado['status'] == 200) {
            $resultado['body']['model'] = $this->fullModel('ArticleLot', $id);
        }

        return response()->json($resultado['body'], $resultado['status']);
    }

    /**
     * Prende o apaga "Controla lotes y vencimientos" en un articulo.
     *
     * @param \Illuminate\Http\Request $request  usa_lotes: 1 | 0 (opcional: sin el, no cambia el estado de los lotes), vida_util_dias (opcional).
     * @param int $article_id
     * @return \Illuminate\Http\JsonResponse
     */
    public function usa_lotes(Request $request, $article_id)
    {
        $article = Article::where('id', $article_id)->where('user_id', $this->userId())->first();

        if (is_null($article)) {
            return response()->json(['message' => 'No encontramos el artículo'], 404);
        }

        // Sin `usa_lotes` en el pedido el estado de los lotes no se toca: solo se guarda la vida util.
        if ($request->has('usa_lotes')) {
            $resultado = ActivarLotesHelper::cambiar($article, (bool) $request->usa_lotes, $this->userId());
        } else {
            $resultado = ['status' => 200, 'body' => ['model' => $article]];
        }

        // La vida util se guarda recien cuando lo anterior salio bien: un 422 no deja nada escrito.
        // En a1 solo se guarda (la usa a2); no depende de prender o apagar.
        if ($resultado['status'] == 200 && $request->has('vida_util_dias')) {

            Article::where('id', $article->id)->update([
                'vida_util_dias' => $request->vida_util_dias ? (int) $request->vida_util_dias : null,
            ]);

            $resultado['body'] = ['model' => Article::find($article->id)];
        }

        return response()->json($resultado['body'], $resultado['status']);
    }

    /**
     * Lote del dueño actual (null si no existe o es de otro).
     *
     * @param int $id
     * @return \App\Models\ArticleLot|null
     */
    protected function lote_del_dueno($id)
    {
        return ArticleLot::where('id', $id)->where('user_id', $this->userId())->first();
    }
}
