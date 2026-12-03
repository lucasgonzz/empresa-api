<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\contabilidad\asientos\OpeningBalanceHelper;
use App\Http\Controllers\Helpers\contabilidad\libros\VatBookTxtWriter;
use App\Http\Controllers\Helpers\contabilidad\libros\VatPositionHelper;
use App\Http\Controllers\Helpers\contabilidad\libros\VatPurchasesBookHelper;
use App\Http\Controllers\Helpers\contabilidad\libros\VatSalesBookHelper;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Libros de IVA ventas y compras, TXT del Libro IVA Digital de ARCA y posicion de IVA (mision
 * contabilidad-libros-cierre, b2). Todo va bajo `auth:sanctum` + `check_extencion_empresa:contabilidad`; las
 * lecturas piden `contabilidad.index` y completar o excluir datos fiscales, `contabilidad.editar`. Sin logica de
 * negocio: vive en los helpers de `Helpers/contabilidad/libros`.
 *
 * (Extiende `Controller`, como todos los controladores reales del proyecto.)
 */
class AccountingVatBookController extends Controller
{
    /**
     * Libro IVA ventas del mes, con su cuadre contra el mayor.
     *
     * @param \Illuminate\Http\Request $request  mes ('AAAA-MM').
     * @return \Illuminate\Http\JsonResponse
     */
    public function sales(Request $request)
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        OpeningBalanceHelper::ensure_activated($this->userId());

        return response()->json(VatSalesBookHelper::book($this->userId(), $this->mes($request)), 200);
    }

    /**
     * Libro IVA compras del mes, con su cuadre contra el mayor.
     *
     * @param \Illuminate\Http\Request $request  mes ('AAAA-MM').
     * @return \Illuminate\Http\JsonResponse
     */
    public function purchases(Request $request)
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        OpeningBalanceHelper::ensure_activated($this->userId());

        return response()->json(VatPurchasesBookHelper::book($this->userId(), $this->mes($request)), 200);
    }

    /**
     * Baja uno de los dos TXT del Libro IVA Digital del mes. Si algun comprobante esta incompleto contesta 422
     * con la lista; un descuadre contra el mayor NO lo bloquea (el libro lo avisa).
     *
     * @param \Illuminate\Http\Request $request  mes ('AAAA-MM') y archivo ('comprobantes' | 'alicuotas').
     * @param string $libro  'ventas' | 'compras'.
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function txt(Request $request, $libro)
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        $archivo = $request->input('archivo') === 'alicuotas' ? 'alicuotas' : 'comprobantes';

        if (!in_array($libro, ['ventas', 'compras'], true)) {
            return response()->json(['message' => 'Elegí el libro de ventas o el de compras.'], 422);
        }

        OpeningBalanceHelper::ensure_activated($this->userId());

        $mes = $this->mes($request);

        list($from, $to) = VatSalesBookHelper::month_range($mes);

        if ($libro === 'ventas') {
            $rows = VatSalesBookHelper::rows($this->userId(), $from, $to);
        } else {

            $rows = [];

            foreach (VatPurchasesBookHelper::rows($this->userId(), $from, $to) as $row) {

                // Lo que el usuario saco del libro tampoco va al TXT.
                if (!$row['excluded']) {
                    $rows[] = $row;
                }
            }
        }

        $incompletos = [];

        foreach ($rows as $row) {

            if ($row['incompleto']) {
                $incompletos[] = ['source_type' => $row['source_type'], 'source_id' => $row['source_id'], 'motivo' => $row['motivo_incompleto']];
            }
        }

        if (count($incompletos) > 0) {
            return response()->json([
                'message'     => 'Completá los datos de '.count($incompletos).' comprobantes antes de bajar el TXT',
                'incompletos' => $incompletos,
            ], 422);
        }

        $records = [];

        try {

            foreach ($rows as $row) {

                if ($libro === 'ventas') {
                    $list = $archivo === 'alicuotas' ? VatBookTxtWriter::sales_rates($row) : [VatBookTxtWriter::sales_voucher($row)];
                } else {
                    $list = $archivo === 'alicuotas' ? VatBookTxtWriter::purchases_rates($row) : [VatBookTxtWriter::purchases_voucher($row)];
                }

                // El diseño de registro no admite mas de 9 alicuotas por comprobante.
                if ($archivo === 'comprobantes' || count($row['alicuotas']) > 0) {
                    VatBookTxtWriter::rates_count(count($row['alicuotas']));
                }

                foreach ($list as $record) {
                    $records[] = $record;
                }
            }

        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response(VatBookTxtWriter::join_records($records), 200, [
            'Content-Type'        => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.VatBookTxtWriter::file_name($libro, $archivo, $mes).'"',
        ]);
    }

    /**
     * Completa los datos fiscales de un comprobante del libro de compras, o lo saca del libro.
     *
     * @param \Illuminate\Http\Request $request  source_type, source_id y los datos a guardar.
     * @return \Illuminate\Http\JsonResponse  ['model' => datos fiscales guardados].
     */
    public function update_document(Request $request)
    {
        if (!$this->tiene_permiso('contabilidad.editar')) {
            return $this->sin_permiso();
        }

        try {
            $document = VatPurchasesBookHelper::save_document($this->userId(), $this->userId(false), $request->all());
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() === 404 ? 404 : 422);
        }

        return response()->json(['model' => $this->fullModel('AccountingVatBookDocument', $document->id)], 200);
    }

    /**
     * Posicion de IVA mes a mes hasta el mes pedido.
     *
     * @param \Illuminate\Http\Request $request  mes ('AAAA-MM').
     * @return \Illuminate\Http\JsonResponse
     */
    public function position(Request $request)
    {
        if (!$this->tiene_permiso('contabilidad.index')) {
            return $this->sin_permiso();
        }

        return response()->json(VatPositionHelper::position($this->userId(), $this->mes($request)), 200);
    }

    /**
     * Mes pedido ('AAAA-MM'); si no viene o no es valido, el mes en curso.
     *
     * @param \Illuminate\Http\Request $request
     * @return string
     */
    protected function mes(Request $request)
    {
        if ($request->filled('mes') && preg_match('/^\d{4}-(0[1-9]|1[0-2])/', (string) $request->mes)) {
            return substr((string) $request->mes, 0, 7);
        }

        return Carbon::now()->format('Y-m');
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
