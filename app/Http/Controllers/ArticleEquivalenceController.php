<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\ArticleEquivalenceHelper;
use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Equivalencias por códigos de referencia (extensión Autopartes). La lógica vive en ArticleEquivalenceHelper;
 * cada acción autoriza, bloquea el artículo y devuelve el detalle actualizado. Los errores de datos son 422 con
 * el texto en `message`.
 */
class ArticleEquivalenceController extends Controller
{
    /**
     * Detalle de códigos y equivalentes del artículo.
     *
     * @param int $id
     * @return JsonResponse
     */
    public function show(int $id): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.index');
        VehicleCompatibilityHelper::owned_article($id, $this->userId());

        return response()->json(ArticleEquivalenceHelper::detail($this->userId(), $id));
    }

    /**
     * Agrega un código de referencia al artículo.
     *
     * @param Request $request
     * @param int $id
     * @return JsonResponse 201 con el detalle.
     */
    public function add_code(Request $request, int $id): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.update');
        $owner_id = $this->userId();
        $this->guard(function () use ($request, $id, $owner_id) {
            $article = VehicleCompatibilityHelper::owned_article($id, $owner_id, true);
            ArticleEquivalenceHelper::add_code($article, $request->input('code'), 'manual');
        });

        return response()->json(ArticleEquivalenceHelper::detail($owner_id, $id), 201);
    }

    /**
     * Quita un código del artículo.
     *
     * @param int $id
     * @param int $code_id
     * @return JsonResponse
     */
    public function remove_code(int $id, int $code_id): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.update');
        $owner_id = $this->userId();
        DB::transaction(function () use ($id, $code_id, $owner_id) {
            $article = VehicleCompatibilityHelper::owned_article($id, $owner_id, true);
            ArticleEquivalenceHelper::remove_code($article, $code_id);
        });

        return response()->json(ArticleEquivalenceHelper::detail($owner_id, $id));
    }

    /**
     * Vincula el artículo con otro a mano.
     *
     * @param Request $request
     * @param int $id
     * @return JsonResponse
     */
    public function link(Request $request, int $id): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.update');
        $owner_id = $this->userId();
        $other_id = (int) $request->input('article_id');
        $code_id = $request->filled('reference_code_id') ? (int) $request->input('reference_code_id') : null;
        $this->guard(function () use ($id, $other_id, $code_id, $owner_id) {
            if ($other_id === $id) {
                throw new InvalidArgumentException('No podés vincular un artículo consigo mismo.');
            }
            // Siempre en orden de id para no bloquearse entre dos fichas que se vinculan a la vez.
            $locked = [];
            foreach ([$id, $other_id] as $article_id) {
                $locked[$article_id] = null;
            }
            $ids = array_keys($locked);
            sort($ids);
            foreach ($ids as $article_id) {
                $locked[$article_id] = VehicleCompatibilityHelper::owned_article((int) $article_id, $owner_id, true);
            }
            ArticleEquivalenceHelper::link($locked[$id], $locked[$other_id], $code_id);
        });

        return response()->json(ArticleEquivalenceHelper::detail($owner_id, $id));
    }

    /**
     * Quita el vínculo con otro artículo.
     *
     * @param int $id
     * @param int $other_id
     * @return JsonResponse
     */
    public function unlink(int $id, int $other_id): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.update');
        $owner_id = $this->userId();
        $this->guard(function () use ($id, $other_id, $owner_id) {
            $ids = [$id, $other_id];
            sort($ids);
            $locked = [];
            foreach ($ids as $article_id) {
                $locked[$article_id] = VehicleCompatibilityHelper::owned_article((int) $article_id, $owner_id, true);
            }
            ArticleEquivalenceHelper::unlink($locked[$id], $locked[$other_id]);
        });

        return response()->json(ArticleEquivalenceHelper::detail($owner_id, $id));
    }

    /**
     * Recibe la planilla de equivalencias (campos `file` y `mode`).
     *
     * @param Request $request
     * @return JsonResponse 202 con el id de la importación.
     */
    public function create_import(Request $request): JsonResponse
    {
        VehicleCompatibilityHelper::authorize('article.update');
        $import = VehicleCompatibilityHelper::queue_import($request, $this->userId(), $this->userId(false), 'reference_codes');

        return response()->json(['id' => $import->id, 'status' => $import->status], 202);
    }

    /**
     * Ejecuta una acción en transacción y convierte los errores de datos en 422 con `message`.
     *
     * @param callable $action
     * @return void
     */
    private function guard(callable $action): void
    {
        try {
            DB::transaction($action);
        } catch (InvalidArgumentException $error) {
            abort(422, $error->getMessage());
        }
    }
}
