<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\contabilidad\asientos\ManualJournalEntryHelper;
use App\Http\Controllers\Helpers\contabilidad\asientos\OpeningBalanceHelper;
use App\Models\JournalEntry;
use Illuminate\Http\Request;

/**
 * Asientos (mision contabilidad-nucleo, b1): detalle y alta, edicion y baja de los MANUALES. Los
 * automaticos se corrigen desde el comprobante que los genero (422). La logica vive en
 * `ManualJournalEntryHelper`. Todo bajo `auth:sanctum` + `check_extencion_empresa:contabilidad`.
 */
class JournalEntryController extends Controller
{
    /**
     * Un asiento con sus renglones.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function show($id)
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        $entry = JournalEntry::where('user_id', $this->userId())->where('id', $id)->first();

        if (is_null($entry)) {
            return response()->json(['message' => 'No encontramos el asiento.'], 404);
        }

        return response()->json(['model' => $this->fullModel('JournalEntry', $entry->id)], 200);
    }

    /**
     * Alta de un asiento manual.
     *
     * @param \Illuminate\Http\Request $request  date, description, lines[{accounting_account_id, debit, credit}].
     * @return \Illuminate\Http\JsonResponse  201 con el asiento, o 422 con `message`.
     */
    public function store(Request $request)
    {
        if (!$this->tiene_permiso('contabilidad.editar')) {
            return $this->sin_permiso();
        }

        try {
            $entry = ManualJournalEntryHelper::create($this->userId(), $this->userId(false), $request->only(['date', 'description', 'lines']));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['model' => $this->fullModel('JournalEntry', $entry->id)], 201);
    }

    /**
     * Edicion de un asiento manual.
     *
     * @param \Illuminate\Http\Request $request
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function update(Request $request, $id)
    {
        if (!$this->tiene_permiso('contabilidad.editar')) {
            return $this->sin_permiso();
        }

        try {
            $entry = ManualJournalEntryHelper::update($this->userId(), $id, $request->only(['date', 'description', 'lines']));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['model' => $this->fullModel('JournalEntry', $entry->id)], 200);
    }

    /**
     * Baja de un asiento manual.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy($id)
    {
        if (!$this->tiene_permiso('contabilidad.editar')) {
            return $this->sin_permiso();
        }

        try {
            ManualJournalEntryHelper::delete($this->userId(), $id);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Asiento borrado'], 200);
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
     * Respuesta 403 de falta de permiso.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function sin_permiso()
    {
        return response()->json(['message' => 'No tenés permiso para esta acción de Contabilidad.'], 403);
    }
}
