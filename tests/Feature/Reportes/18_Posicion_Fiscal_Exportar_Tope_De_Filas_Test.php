<?php

namespace Tests\Feature\Reportes;

use App\Http\Controllers\Helpers\contabilidad\ContabilidadRepository;
use App\Http\Controllers\PosicionFiscalController;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Concerns\EscenariosPosicionFiscalPv;
use Tests\EmpresaTestCase;

/**
 * Misión iva-posicion-fiscal-pv, ronda 2 — el Excel de la posición fiscal no se genera si el período
 * trae demasiadas filas de detalle (el libro vive entero en memoria): responde 422 en castellano con
 * la cantidad real y el máximo, ANTES de leer una sola fila.
 *
 * Archivo aparte de los de aceptación (`Reportes/17`), que no se tocan.
 *
 * @group reportes
 * @group iva-posicion-fiscal-pv
 */
class Posicion_Fiscal_Exportar_Tope_De_Filas_Test extends EmpresaTestCase
{
    use EscenariosPosicionFiscalPv;

    /** Rango del escenario de junio de 2031. */
    const JUNIO = ['desde' => '2031-06-01', 'hasta' => '2031-06-30'];

    /**
     * El conteo previo coincide con las filas que arman las hojas (misma universo de queries) y el
     * tope baja el máximo por config: con `total - 1` da 422 con la cantidad y el máximo en el
     * mensaje; con `total` el libro se genera.
     *
     * @test
     */
    public function test_el_tope_por_cantidad_de_filas_da_422_y_en_el_limite_exacto_exporta()
    {
        $this->sembrar_escenario_pv_junio();

        $user_id = $this->dueno_pv()->id;
        $filtros = ['moneda_operacion' => 'consolidado'];

        $cantidad_de_filas = count(ContabilidadRepository::iva_debito_filas($user_id, self::JUNIO['desde'], self::JUNIO['hasta'], $filtros))
            + count(ContabilidadRepository::iva_notas_credito_filas($user_id, self::JUNIO['desde'], self::JUNIO['hasta'], $filtros))
            + count(ContabilidadRepository::iva_credito_filas($user_id, self::JUNIO['desde'], self::JUNIO['hasta'], $filtros))
            + count(ContabilidadRepository::percepciones_iva_filas($user_id, self::JUNIO['desde'], self::JUNIO['hasta'], $filtros))
            + count(ContabilidadRepository::retenciones_iva_filas($user_id, self::JUNIO['desde'], self::JUNIO['hasta'], $filtros));

        $this->assertGreaterThan(4, $cantidad_de_filas, 'El escenario tiene filas en varias hojas.');
        $this->assertSame(
            $cantidad_de_filas,
            ContabilidadRepository::contar_filas_detalle_iva($user_id, self::JUNIO['desde'], self::JUNIO['hasta'], $filtros),
            'El conteo previo tiene que ser exactamente la suma de las filas de las cinco hojas.'
        );

        $url = 'api/reportes/posicion-fiscal/exportar?'.http_build_query(self::JUNIO + ['moneda' => 'consolidado']);

        // Un máximo una fila por debajo: 422 en castellano, con la cantidad y el tope.
        config(['reportes.posicion_fiscal_max_filas_excel' => $cantidad_de_filas - 1]);

        $rechazada = $this->getJson($url);

        $this->assertSame(422, $rechazada->getStatusCode(), 'Con una fila de más que el máximo no se exporta. Cuerpo: '.substr($rechazada->getContent(), 0, 300));
        $this->assertSame(
            'El período tiene '.$cantidad_de_filas.' operaciones: achicá el rango para exportarlo a Excel (máximo '.($cantidad_de_filas - 1).').',
            $rechazada->json('message')
        );
        $this->assertNotEmpty($rechazada->json('errors.rango'), 'El 422 lleva `errors` para que la pantalla lo muestre.');

        // Justo en el máximo: se genera el archivo.
        config(['reportes.posicion_fiscal_max_filas_excel' => $cantidad_de_filas]);

        $aceptada = $this->get($url);

        $this->assertSame(200, $aceptada->getStatusCode(), 'Con exactamente el máximo de filas se exporta.');
        $this->assertInstanceOf(BinaryFileResponse::class, $aceptada->baseResponse);
    }

    /**
     * Con el máximo real (sin tocar la config) un período con una fila de más da 422: se siembran
     * `MAX_FILAS_EXCEL + 1` facturas con inserts en bloque y se pide el Excel.
     *
     * @test
     */
    public function test_con_una_fila_mas_que_el_maximo_real_da_422()
    {
        $maximo = PosicionFiscalController::MAX_FILAS_EXCEL;
        $user_id = $this->dueno_pv()->id;
        $ahora = '2032-03-10 10:00:00';

        // Ventas en bloque y después sus facturas autorizadas (una factura por venta).
        for ($i = 0; $i < $maximo + 1; $i += 1000) {

            $lote = [];

            for ($j = $i; $j < min($i + 1000, $maximo + 1); $j++) {
                $lote[] = ['user_id' => $user_id, 'moneda_id' => 1, 'total' => 1210, 'terminada' => 1, 'created_at' => $ahora, 'updated_at' => $ahora];
            }

            DB::table('sales')->insert($lote);
        }

        $ids = DB::table('sales')->where('user_id', $user_id)->where('created_at', $ahora)->pluck('id')->all();

        $this->assertCount($maximo + 1, $ids);

        foreach (array_chunk($ids, 1000) as $lote_de_ids) {

            $lote = [];

            foreach ($lote_de_ids as $sale_id) {
                $lote[] = [
                    'sale_id' => $sale_id, 'resultado' => 'A', 'importe_iva' => 210, 'importe_total' => 1210,
                    'afip_fecha_emision' => '2032-03-10', 'punto_venta' => '3', 'cuit_negocio' => $this->cuit_pv,
                    'cbte_numero' => (string) $sale_id, 'cbte_letra' => 'A', 'cbte_tipo' => 1, 'cae' => '71279049124261',
                    'created_at' => $ahora, 'updated_at' => $ahora,
                ];
            }

            DB::table('afip_tickets')->insert($lote);
        }

        $respuesta = $this->getJson('api/reportes/posicion-fiscal/exportar?'.http_build_query(['desde' => '2032-03-01', 'hasta' => '2032-03-31', 'moneda' => 'consolidado']));

        $this->assertSame(422, $respuesta->getStatusCode(), 'Cuerpo: '.substr($respuesta->getContent(), 0, 300));
        $this->assertSame(
            'El período tiene '.($maximo + 1).' operaciones: achicá el rango para exportarlo a Excel (máximo '.$maximo.').',
            $respuesta->json('message')
        );
    }
}
