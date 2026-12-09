<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\unit_transfers\UnitTransferHelper;
use App\Http\Controllers\Helpers\unit_transfers\UnitTransferNoteData;
use App\Http\Controllers\Helpers\unit_transfers\UnitTransferReceivingHelper;
use App\Http\Controllers\Helpers\unit_transfers\UnitTransferShippingHelper;
use App\Http\Controllers\Pdf\UnitTransferNotePdf;
use App\Models\DepositMovement;
use Illuminate\Http\Request;

/**
 * Transferencias entre unidades (mision transferencias-entre-unidades, c2). Todo va bajo `auth:sanctum` +
 * `check_extencion_empresa:multiempresa`. Permisos: leer pide `unidades_transferencias.index`; pedir, borrar un pedido y enviar
 * piden `unidades_transferencias.enviar`; recibir, rechazar y resolver faltantes piden `unidades_transferencias.recibir`. El
 * dueño y los empleados con `admin_access` pueden todo. Sin logica de negocio: vive en `Helpers/unit_transfers`.
 *
 * (Extiende `Controller`, como todos los controladores reales del proyecto; `__base_controller` es solo una plantilla.)
 */
class UnitTransferController extends Controller
{
    /**
     * Listado de transferencias.
     *
     * @param \Illuminate\Http\Request $request  estado ('abiertas'|'cerradas'), desde y hasta (solo cerradas).
     * @return \Illuminate\Http\JsonResponse  ['models'].
     */
    public function index(Request $request)
    {
        if (!$this->tiene_permiso('unidades_transferencias.index')) {
            return $this->sin_permiso('ver las transferencias entre unidades');
        }

        return response()->json(['models' => UnitTransferHelper::listar($this->userId(), $request->only(['estado', 'desde', 'hasta']))], 200);
    }

    /**
     * Lo que esta "en camino" por articulo, variante y lote.
     *
     * @return \Illuminate\Http\JsonResponse  ['models'].
     */
    public function in_transit()
    {
        if (!$this->tiene_permiso('unidades_transferencias.index')) {
            return $this->sin_permiso('ver las transferencias entre unidades');
        }

        return response()->json(['models' => UnitTransferHelper::en_camino($this->userId())], 200);
    }

    /**
     * Detalle de una transferencia, con sus renglones.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model'].
     */
    public function show($id)
    {
        if (!$this->tiene_permiso('unidades_transferencias.index')) {
            return $this->sin_permiso('ver las transferencias entre unidades');
        }

        try {
            $model = UnitTransferHelper::detalle($this->userId(), $id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $model], 200);
    }

    /**
     * Crea un pedido (no mueve stock).
     *
     * @param \Illuminate\Http\Request $request  from_address_id, to_address_id, notes, articles.
     * @return \Illuminate\Http\JsonResponse  ['model'] (201).
     */
    public function store(Request $request)
    {
        if (!$this->tiene_permiso('unidades_transferencias.enviar')) {
            return $this->sin_permiso('pedir transferencias entre unidades');
        }

        try {
            $movement = UnitTransferHelper::crear($this->userId(), $this->userId(false), $request->all());
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $this->fullModel('DepositMovement', $movement->id)], 201);
    }

    /**
     * Borra un pedido que todavia no se envio.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy($id)
    {
        if (!$this->tiene_permiso('unidades_transferencias.enviar')) {
            return $this->sin_permiso('borrar transferencias entre unidades');
        }

        try {
            UnitTransferHelper::borrar($this->userId(), $id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['message' => 'Transferencia eliminada'], 200);
    }

    /**
     * Envia el total o una parte del pedido (saca el stock del origen).
     *
     * @param \Illuminate\Http\Request $request  notes y articles.
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model'].
     */
    public function send(Request $request, $id)
    {
        if (!$this->tiene_permiso('unidades_transferencias.enviar')) {
            return $this->sin_permiso('enviar transferencias entre unidades');
        }

        return $this->accion(function () use ($request, $id) {
            UnitTransferShippingHelper::enviar($this->userId(), $this->userId(false), $id, $request->all());
        }, $id);
    }

    /**
     * Confirma lo recibido por renglon.
     *
     * @param \Illuminate\Http\Request $request  notes y lines.
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model'].
     */
    public function receive(Request $request, $id)
    {
        if (!$this->tiene_permiso('unidades_transferencias.recibir')) {
            return $this->sin_permiso('recibir transferencias entre unidades');
        }

        return $this->accion(function () use ($request, $id) {
            UnitTransferReceivingHelper::recibir($this->userId(), $this->userId(false), $id, $request->all());
        }, $id);
    }

    /**
     * Rechaza todo: lo enviado vuelve al origen.
     *
     * @param \Illuminate\Http\Request $request  notes.
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model'].
     */
    public function reject(Request $request, $id)
    {
        if (!$this->tiene_permiso('unidades_transferencias.recibir')) {
            return $this->sin_permiso('rechazar transferencias entre unidades');
        }

        return $this->accion(function () use ($request, $id) {
            UnitTransferReceivingHelper::rechazar($this->userId(), $this->userId(false), $id, $request->all());
        }, $id);
    }

    /**
     * Resuelve (de a partes) un faltante pendiente.
     *
     * @param \Illuminate\Http\Request $request  line_id, kind ('llego'|'merma'|'devolucion'), amount.
     * @param int $id
     * @return \Illuminate\Http\JsonResponse  ['model'].
     */
    public function resolve_missing(Request $request, $id)
    {
        if (!$this->tiene_permiso('unidades_transferencias.recibir')) {
            return $this->sin_permiso('resolver faltantes de transferencias entre unidades');
        }

        return $this->accion(function () use ($request, $id) {
            UnitTransferReceivingHelper::resolver_faltante(
                $this->userId(), $this->userId(false), $id, $request->input('line_id'), $request->input('kind'), $request->input('amount')
            );
        }, $id);
    }

    /**
     * PDF del remito (`GET unit-transfer/pdf/{id}?note=salida|recepcion`). La ruta web pasa por `descarga.comercio`, que ya
     * verifico que la transferencia es del comercio de la sesion.
     *
     * @param \Illuminate\Http\Request $request  note.
     * @param int $id
     * @return void  El PDF termina el pedido.
     */
    public function pdf(Request $request, $id)
    {
        $movement = DepositMovement::where('id', $id)->whereNotNull('transfer_status')->first();

        if (is_null($movement)) {
            abort(404);
        }

        $es_recepcion = $request->input('note') === 'recepcion';

        try {
            $note = UnitTransferNoteData::build($movement, $es_recepcion ? 'recepcion' : 'salida');
        } catch (\DomainException $e) {
            abort(404, $e->getMessage());
        }

        new UnitTransferNotePdf($note, $es_recepcion);
    }

    /**
     * Corre una accion del helper y devuelve el detalle de la transferencia (o el error de negocio).
     *
     * @param callable $accion
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    protected function accion($accion, $id)
    {
        try {
            $accion();

            $model = UnitTransferHelper::detalle($this->userId(), $id);
        } catch (\DomainException $e) {
            return $this->error_de_negocio($e);
        }

        return response()->json(['model' => $model], 200);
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
     * 403 de falta de permiso.
     *
     * @param string $que  Lo que no puede hacer ("enviar transferencias entre unidades").
     * @return \Illuminate\Http\JsonResponse
     */
    protected function sin_permiso($que)
    {
        return response()->json(['message' => 'No tenés permiso para '.$que], 403);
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
