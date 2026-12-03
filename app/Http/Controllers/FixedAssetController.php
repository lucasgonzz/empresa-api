<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\fixed_assets\FixedAssetDepreciationHelper;
use App\Http\Controllers\Helpers\fixed_assets\FixedAssetHelper;
use Illuminate\Http\Request;

/**
 * Bienes de uso y amortizaciones (mision bienes-de-uso, d2). Todo va bajo `auth:sanctum` +
 * `check_extencion_empresa:bienes_de_uso`: leer pide `bienes_uso.index`; cargar, editar, dar de baja, amortizar y
 * configurar piden `bienes_uso.editar`. Sin logica de negocio: vive en `Helpers/fixed_assets`.
 *
 * (Extiende `Controller`, como todos los controladores reales del proyecto.)
 */
class FixedAssetController extends Controller
{
    /**
     * Listado de bienes con su valor residual contable a una fecha.
     *
     * @param \Illuminate\Http\Request $request  date, status, category_id.
     * @return \Illuminate\Http\JsonResponse  ['models', 'totals', 'date'].
     */
    public function index(Request $request)
    {
        if (!$this->tiene_permiso('bienes_uso.index')) {
            return $this->sin_permiso_de_lectura();
        }

        return response()->json(FixedAssetHelper::listing($this->userId(), $request->input('date'), $request->input('status'), $request->input('category_id')), 200);
    }

    /**
     * Alta de un bien.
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
            $asset = FixedAssetHelper::store_asset($this->userId(), $request->all());
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->fullModel('FixedAsset', $asset->id)], 201);
    }

    /**
     * Detalle de un bien con sus cuotas registradas.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model' => bien con `depreciations`].
     */
    public function show($id)
    {
        if (!$this->tiene_permiso('bienes_uso.index')) {
            return $this->sin_permiso_de_lectura();
        }

        try {
            $asset = FixedAssetHelper::own_asset($this->userId(), $id);
            $depreciations = FixedAssetHelper::depreciations_of($this->userId(), $id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        $model = $this->fullModel('FixedAsset', $asset->id);
        $model->setAttribute('depreciations', $depreciations);

        return response()->json(['model' => $model], 200);
    }

    /**
     * Edicion de un bien.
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
            $asset = FixedAssetHelper::update_asset($this->userId(), $id, $request->all());
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->fullModel('FixedAsset', $asset->id)], 200);
    }

    /**
     * Borra un bien con sus cuotas.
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
            FixedAssetHelper::destroy_asset($this->userId(), $id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['message' => 'Bien borrado'], 200);
    }

    /**
     * Vista previa de la baja o venta de un bien (no escribe nada).
     *
     * @param \Illuminate\Http\Request $request  date, type, price.
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['accumulated', 'book_value', 'result'].
     */
    public function disposal_preview(Request $request, $id)
    {
        if (!$this->tiene_permiso('bienes_uso.index')) {
            return $this->sin_permiso_de_lectura();
        }

        try {
            $preview = FixedAssetHelper::disposal_preview($this->userId(), $id, $request->only(['date', 'type', 'price']));
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json($preview, 200);
    }

    /**
     * Da de baja o vende un bien.
     *
     * @param \Illuminate\Http\Request $request  date, type, price, notes.
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model'].
     */
    public function dispose(Request $request, $id)
    {
        if (!$this->tiene_permiso('bienes_uso.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            $asset = FixedAssetHelper::dispose($this->userId(), $id, $request->only(['date', 'type', 'price', 'notes']));
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->fullModel('FixedAsset', $asset->id)], 200);
    }

    /**
     * Anula la baja de un bien.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model'].
     */
    public function undo_disposal($id)
    {
        if (!$this->tiene_permiso('bienes_uso.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            $asset = FixedAssetHelper::undo_disposal($this->userId(), $id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->fullModel('FixedAsset', $asset->id)], 200);
    }

    /**
     * Amortiza hasta un mes (el boton "Amortizar hasta..."): crea las cuotas que faltan, sin duplicar.
     *
     * @param \Illuminate\Http\Request $request  period 'AAAA-MM'.
     * @return \Illuminate\Http\JsonResponse  ['created' => cuotas nuevas, 'period'].
     */
    public function depreciate(Request $request)
    {
        if (!$this->tiene_permiso('bienes_uso.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            $period = (string) $request->input('period');

            FixedAssetDepreciationHelper::assert_period_allowed($period);

            $created = FixedAssetDepreciationHelper::depreciate_until($this->userId(), $period);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['created' => $created, 'period' => $period], 200);
    }

    /**
     * Configuracion de bienes de uso (frecuencia de los asientos).
     *
     * @return \Illuminate\Http\JsonResponse  ['model' => ['frequency']].
     */
    public function settings()
    {
        if (!$this->tiene_permiso('bienes_uso.index')) {
            return $this->sin_permiso_de_lectura();
        }

        return response()->json(['model' => ['frequency' => FixedAssetDepreciationHelper::frequency($this->userId())]], 200);
    }

    /**
     * Cambia la frecuencia de los asientos.
     *
     * @param \Illuminate\Http\Request $request  frequency 'monthly' | 'annual'.
     * @return \Illuminate\Http\JsonResponse  ['model' => ['frequency']].
     */
    public function update_settings(Request $request)
    {
        if (!$this->tiene_permiso('bienes_uso.editar')) {
            return $this->sin_permiso_de_escritura();
        }

        try {
            $frequency = FixedAssetHelper::set_frequency($this->userId(), (string) $request->input('frequency'));
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => ['frequency' => $frequency]], 200);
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
        return response()->json(['message' => 'No tenés permiso para ver los bienes de uso'], 403);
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
