<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\fixed_assets\FixedAssetHelper;
use Illuminate\Http\Request;

/**
 * Rubros de bienes de uso (mision bienes-de-uso, d2): ABM y cuentas contables propias de cada rubro. Leer pide
 * `bienes_uso.index`; escribir pide `bienes_uso.editar`. La logica vive en `FixedAssetHelper`.
 */
class FixedAssetCategoryController extends Controller
{
    /**
     * Rubros del dueño (el primer pedido siembra los seis por defecto).
     *
     * @return \Illuminate\Http\JsonResponse  ['models'].
     */
    public function index()
    {
        if (!$this->tiene_permiso('bienes_uso.index')) {
            return response()->json(['message' => 'No tenés permiso para ver los bienes de uso'], 403);
        }

        return response()->json(['models' => FixedAssetHelper::categories($this->userId())], 200);
    }

    /**
     * Alta de un rubro.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse  ['model'] (201).
     */
    public function store(Request $request)
    {
        if (!$this->tiene_permiso('bienes_uso.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            $category = FixedAssetHelper::store_category($this->userId(), $request->all());
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => FixedAssetHelper::category_to_array($this->userId(), $category)], 201);
    }

    /**
     * Edicion de un rubro y de sus cuentas.
     *
     * @param \Illuminate\Http\Request $request
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model'].
     */
    public function update(Request $request, $id)
    {
        if (!$this->tiene_permiso('bienes_uso.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            $category = FixedAssetHelper::update_category($this->userId(), $id, $request->all());
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => FixedAssetHelper::category_to_array($this->userId(), $category)], 200);
    }

    /**
     * Borra un rubro sin bienes.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy($id)
    {
        if (!$this->tiene_permiso('bienes_uso.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            FixedAssetHelper::destroy_category($this->userId(), $id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['message' => 'Rubro borrado'], 200);
    }

    /**
     * ¿El usuario tiene el permiso? El dueño y los empleados con admin_access pueden todo.
     *
     * @param string $slug
     * @return bool
     */
    protected function tiene_permiso($slug)
    {
        if ($this->is_admin()) {
            return true;
        }

        return $this->user(false)->permissions->contains('slug', $slug);
    }

    /**
     * 403 de falta de permiso de escritura.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function sin_permiso_de_escritura()
    {
        return response()->json(['message' => 'No tenés permiso para cambiar los bienes de uso'], 403);
    }

    /**
     * Respuesta de un error de negocio: 404 si no existe, 422 con el texto exacto en el resto.
     *
     * @param \DomainException $e
     * @return \Illuminate\Http\JsonResponse
     */
    protected function error_de_negocio(\DomainException $e)
    {
        $status = in_array($e->getCode(), [403, 404], true) ? $e->getCode() : 422;

        return response()->json(['message' => $e->getMessage()], $status);
    }
}
