<?php

namespace App\Http\Controllers;

use App\Exports\PosicionFiscalExport;
use App\Http\Controllers\Helpers\contabilidad\ContabilidadRepository;
use App\Http\Controllers\Helpers\contabilidad\PosicionFiscalExcelHelper;
use App\Http\Controllers\Helpers\contabilidad\PosicionFiscalHelper;
use App\Http\Controllers\Helpers\RangoFechasReporteHelper;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Controller de la Posición Fiscal (Grupo 225, Prompt 02): IVA, IIBB y pagos a cuenta de Ganancias.
 *
 * Es aditivo: no reemplaza ningún reporte existente. Toda la lógica de negocio vive en
 * `PosicionFiscalHelper` (que a su vez consume EXCLUSIVAMENTE `ContabilidadRepository`). Este
 * controller solo resuelve el usuario autenticado y los parámetros del request — es el único punto
 * del flujo HTTP que puede leer la sesión, justamente para pasarle el `user_id` explícito al
 * helper, que no puede depender de `auth()` porque también puede terminar corriendo sin sesión
 * (mismo motivo que `EstadoResultadosController`/`EstadoResultadosHelper`, prompt 01).
 *
 * Misión iva-posicion-fiscal-pv: la posición de IVA acepta `moneda` (pesos | dolares | consolidado, filtra
 * las operaciones por su moneda, sin cotización), `punto_venta` y `cuit` (ver PHPDoc de clase de
 * `PosicionFiscalHelper`); además hay una lista de puntos de venta para la barra de la pantalla y una
 * exportación a Excel con los mismos parámetros. IIBB, Ganancias y otras retenciones no se filtran.
 */
class PosicionFiscalController extends Controller
{
    /** Tope de días del rango que se puede exportar a Excel (un año calendario, incluso bisiesto). */
    const MAX_DIAS_EXPORTACION = 366;

    /**
     * Tope de filas de detalle (las cinco hojas sumadas) que se exportan a Excel. Lo da la memoria:
     * PhpSpreadsheet guarda cada celda en RAM, y con este número el libro entra con holgura en
     * `memory_limit=128M` (medición en `.mision/` y en el informe de la misión). Se puede cambiar con
     * `config('reportes.posicion_fiscal_max_filas_excel')`, que el test del 422 baja para no sembrar miles de filas.
     */
    const MAX_FILAS_EXCEL = 4000;

    /**
     * GET api/reportes/posicion-fiscal
     *
     * Devuelve las tres posiciones fiscales del período pedido, con todos sus renglones
     * desglosados (nunca pre-neteados): posición de IVA, posición de IIBB y pagos a cuenta de
     * Ganancias.
     *
     * @param  Request $request Query params: `desde`, `hasta` (Y-m-d, ambos inclusive) y, opcionales,
     *                           `moneda` (pesos | dolares | consolidado; ausente = consolidado),
     *                           `punto_venta` (int) y `cuit` (11 dígitos del emisor).
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        // Usuario autenticado (owner dueño del reporte): único punto de este flujo que puede leer
        // la sesión, se lo pasa explícito al helper.
        $user_id = $this->userId();

        $desde = $request->input('desde');
        $hasta = $request->input('hasta');

        // Soporte t177: rango inválido → 422 en castellano (antes era 500 o una fecha corrida).
        $rango_invalido = RangoFechasReporteHelper::validar($desde, $hasta);

        if (!is_null($rango_invalido)) {
            return $rango_invalido;
        }

        // Moneda y punto de venta pedidos: parámetro inválido → 422 en castellano (antes se ignoraban).
        $resolucion = PosicionFiscalHelper::resolver_filtros_fiscales(
            $request->input('moneda'),
            $request->input('punto_venta'),
            $request->input('cuit')
        );

        if (!is_null($resolucion['error'])) {
            return $this->respuesta_422($resolucion['error']['campo'], $resolucion['error']['mensaje']);
        }

        $posicion_fiscal = [
            'posicion_iva'             => PosicionFiscalHelper::posicion_iva($user_id, $desde, $hasta, $resolucion['filtros_fiscales']),
            'posicion_iibb'            => PosicionFiscalHelper::posicion_iibb($user_id, $desde, $hasta),
            'pagos_a_cuenta_ganancias' => PosicionFiscalHelper::pagos_a_cuenta_ganancias($user_id, $desde, $hasta),
            // Retenciones de impuestos propios del comercio (misión retenciones-abm-impuestos): un
            // renglón informativo por impuesto, que NO resta en ningún saldo. Vacío si no hay.
            'otras_retenciones'        => PosicionFiscalHelper::otras_retenciones($user_id, $desde, $hasta),
            'desde'                    => $desde,
            'hasta'                    => $hasta,
            // Los filtros que se aplicaron, para que la pantalla (y el Excel) muestren lo que miden.
            'filtros'                  => $resolucion['filtros'],
        ];

        return response()->json(['posicion_fiscal' => $posicion_fiscal], 200);
    }

    /**
     * GET api/reportes/posicion-fiscal/puntos-de-venta
     *
     * Lista los puntos de venta de ARCA del negocio (los configurados y los que solo aparecen en
     * comprobantes viejos) para la barra de la pantalla. La clave de cada uno es `CUIT-número`.
     *
     * @return \Illuminate\Http\JsonResponse `{puntos_de_venta: [{clave, cuit, punto_venta, nombre, etiqueta, configurado}]}`
     */
    public function puntos_de_venta()
    {
        return response()->json([
            'puntos_de_venta' => PosicionFiscalHelper::puntos_de_venta($this->userId()),
        ], 200);
    }

    /**
     * GET api/reportes/posicion-fiscal/exportar
     *
     * Baja un libro de Excel con la posición de IVA del período y el detalle de cada comprobante
     * (factura, nota de crédito, compra, percepción y retención), con los mismos parámetros que la
     * pantalla (rango, moneda y punto de venta). Tope de 366 días.
     *
     * @param  Request $request Los mismos query params que `index()`.
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse|\Illuminate\Http\JsonResponse
     *         El .xlsx como adjunto, o 422 en castellano si el rango o un parámetro no son válidos.
     */
    public function exportar(Request $request)
    {
        $user_id = $this->userId();

        $desde = $request->input('desde');
        $hasta = $request->input('hasta');

        $rango_invalido = RangoFechasReporteHelper::validar($desde, $hasta);

        if (!is_null($rango_invalido)) {
            return $rango_invalido;
        }

        // Tope de días propio: el mensaje de `RangoFechasReporteHelper::validar($d, $h, $max)` habla de
        // "gráficos" y acá se exporta una planilla. El rango ya está validado: las fechas existen.
        $dias_del_rango = Carbon::createFromFormat('Y-m-d', $desde)->startOfDay()
            ->diffInDays(Carbon::createFromFormat('Y-m-d', $hasta)->startOfDay()) + 1;

        if ($dias_del_rango > self::MAX_DIAS_EXPORTACION) {
            return $this->respuesta_422('rango', 'El Excel se puede generar hasta para 12 meses (366 días). Elegí un rango más corto y volvé a exportar.');
        }

        $resolucion = PosicionFiscalHelper::resolver_filtros_fiscales(
            $request->input('moneda'),
            $request->input('punto_venta'),
            $request->input('cuit')
        );

        if (!is_null($resolucion['error'])) {
            return $this->respuesta_422($resolucion['error']['campo'], $resolucion['error']['mensaje']);
        }

        // Tope por cantidad de filas: se cuentan con las mismas queries que arman las hojas, ANTES de
        // leer nada, y si el período es demasiado grande se rechaza en lugar de agotar la memoria.
        $maximo_filas = (int) config('reportes.posicion_fiscal_max_filas_excel', self::MAX_FILAS_EXCEL);
        $cantidad_filas = ContabilidadRepository::contar_filas_detalle_iva($user_id, $desde, $hasta, $resolucion['filtros_fiscales']);

        if ($cantidad_filas > $maximo_filas) {
            return $this->respuesta_422('rango', 'El período tiene '.$cantidad_filas.' operaciones: achicá el rango para exportarlo a Excel (máximo '.$maximo_filas.').');
        }

        $libro = PosicionFiscalExcelHelper::armar($user_id, $desde, $hasta, $resolucion['filtros_fiscales'], $resolucion['filtros']);

        return Excel::download(new PosicionFiscalExport($libro), 'posicion-fiscal_'.$desde.'_'.$hasta.'.xlsx');
    }

    /**
     * Respuesta 422 con `message` y `errors` (el mismo formato que `RangoFechasReporteHelper`, que la
     * SPA ya reconoce como error de validación).
     *
     * @param  string $campo   Clave dentro de `errors`.
     * @param  string $mensaje Texto en castellano para el usuario.
     * @return \Illuminate\Http\JsonResponse
     */
    private function respuesta_422($campo, $mensaje)
    {
        return response()->json([
            'message' => $mensaje,
            'errors'  => [$campo => [$mensaje]],
        ], 422);
    }
}
