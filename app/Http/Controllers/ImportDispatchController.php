<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\import_dispatches\ImportDispatchHelper;
use App\Http\Controllers\Helpers\import_dispatches\ImportDispatchSettlementHelper;
use Illuminate\Http\Request;

/**
 * Importaciones: despachos con costo puesto (mision importaciones-despachos, d3). Todo va bajo `auth:sanctum` +
 * `check_extencion_empresa:importaciones`: leer (y pedir la vista previa) pide `importaciones.index`; cargar, editar,
 * liquidar, deshacer y borrar piden `importaciones.editar`. Sin logica de negocio: vive en `Helpers/import_dispatches`.
 *
 * (Extiende `Controller`, como todos los controladores reales del proyecto: `CommonLaravel\__base_controller` es solo la
 * plantilla de copiar y pegar.)
 */
class ImportDispatchController extends Controller
{
    /**
     * Listado de despachos del dueño.
     *
     * @param \Illuminate\Http\Request $request  status, desde, hasta.
     * @return \Illuminate\Http\JsonResponse  ['models'].
     */
    public function index(Request $request)
    {
        if (!$this->tiene_permiso('importaciones.index')) {
            return $this->sin_permiso_de_lectura();
        }

        return response()->json(ImportDispatchHelper::listing($this->userId(), $request->input('status'), $request->input('desde'), $request->input('hasta')), 200);
    }

    /**
     * Alta de un despacho (y de la compra al proveedor del exterior que genera).
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse  ['model'] (201).
     */
    public function store(Request $request)
    {
        if (!$this->tiene_permiso('importaciones.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            $dispatch = ImportDispatchHelper::store($this->userId(), $request->all());
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->fullModel('ImportDispatch', $dispatch->id)], 201);
    }

    /**
     * Detalle de un despacho con sus renglones y gastos.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model'].
     */
    public function show($id)
    {
        if (!$this->tiene_permiso('importaciones.index')) {
            return $this->sin_permiso_de_lectura();
        }

        try {
            $dispatch = ImportDispatchHelper::own_dispatch($this->userId(), $id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->fullModel('ImportDispatch', $dispatch->id)], 200);
    }

    /**
     * Edicion de un despacho en transito.
     *
     * @param \Illuminate\Http\Request $request
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model'].
     */
    public function update(Request $request, $id)
    {
        if (!$this->tiene_permiso('importaciones.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            $dispatch = ImportDispatchHelper::update($this->userId(), $id, $request->all());
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->fullModel('ImportDispatch', $dispatch->id)], 200);
    }

    /**
     * Borra un despacho en transito con su compra.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy($id)
    {
        if (!$this->tiene_permiso('importaciones.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            ImportDispatchHelper::destroy($this->userId(), $id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['message' => 'Despacho borrado'], 200);
    }

    /**
     * Vista previa del reparto (solo lectura).
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['rows', 'totals', 'credits', 'price_warnings'].
     */
    public function preview($id)
    {
        if (!$this->tiene_permiso('importaciones.index')) {
            return $this->sin_permiso_de_lectura();
        }

        try {
            $preview = ImportDispatchHelper::preview($this->userId(), $id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json($preview, 200);
    }

    /**
     * Liquida el despacho.
     *
     * @param \Illuminate\Http\Request $request  settled_at (opcional, por defecto hoy).
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model'].
     */
    public function settle(Request $request, $id)
    {
        if (!$this->tiene_permiso('importaciones.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            $dispatch = ImportDispatchSettlementHelper::settle($this->userId(), $id, $request->input('settled_at'));
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->fullModel('ImportDispatch', $dispatch->id)], 200);
    }

    /**
     * Deshace la liquidacion del despacho.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model'].
     */
    public function undo_settlement($id)
    {
        if (!$this->tiene_permiso('importaciones.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            $dispatch = ImportDispatchSettlementHelper::undo($this->userId(), $id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->fullModel('ImportDispatch', $dispatch->id)], 200);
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
     * 403 de falta de permiso de lectura.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function sin_permiso_de_lectura()
    {
        return response()->json(['message' => 'No tenés permiso para ver las importaciones'], 403);
    }

    /**
     * 403 de falta de permiso de escritura.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function sin_permiso_de_escritura()
    {
        return response()->json(['message' => 'No tenés permiso para cambiar las importaciones'], 403);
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
