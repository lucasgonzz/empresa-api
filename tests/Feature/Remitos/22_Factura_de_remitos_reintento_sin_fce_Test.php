<?php

namespace Tests\Feature\Remitos;

use App\Models\AfipTipoComprobante;
use Illuminate\Support\Facades\DB;

/**
 * Factura de remitos (a3b) - el reintento desde Ventas tampoco emite FCE.
 *
 * Si ARCA falla despues de crear la contenedora, la factura se reintenta desde Ventas con
 * `POST api/afip-ticket` (la contenedora pasa a proposito). Ese camino toma el tipo de comprobante tal
 * cual, asi que alli se podia emitir una FCE de remitos (que el seguimiento de FCE no sabe seguir). Ahora
 * una contenedora de remitos con un tipo FCE es 422 con el mismo texto que la factura de remitos, sin
 * comprobante nuevo y sin pedido a ARCA; con Factura A sale; y una venta comun (o una consolidacion de
 * ventas) con FCE sigue pudiendo emitir.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Factura_de_remitos_reintento_sin_fce_Test extends RemitosTestCase
{
    use FacturaDeRemitosEscenarios;

    /**
     * Texto del rechazo (el mismo que al facturar remitos con FCE).
     */
    const MENSAJE = 'La factura de remitos todavía no puede ser una Factura de Crédito Electrónica MiPyME. Elegí Factura A o B.';

    /**
     * Tipo FCE A (codigo 201); lo crea si el catalogo de la base no lo tiene.
     *
     * @return \App\Models\AfipTipoComprobante
     */
    protected function tipo_fce()
    {
        $tipo = AfipTipoComprobante::where('codigo', 201)->first();

        if (is_null($tipo)) {
            $tipo = AfipTipoComprobante::forceCreate(['codigo' => 201, 'name' => 'Factura de Credito Electronica A']);
        }

        return $tipo;
    }

    /**
     * Emite (o reintenta) el comprobante de una venta con `POST api/afip-ticket`.
     *
     * @param \App\Models\Sale|int $venta
     * @param \App\Models\AfipTipoComprobante $tipo
     * @return \Illuminate\Testing\TestResponse
     */
    protected function emitir_comprobante($venta, $tipo)
    {
        return $this->postJson('api/afip-ticket', [
            'sale_id'                    => is_object($venta) ? $venta->id : $venta,
            'ventas_afip_information_id' => $this->emisor_fiscal->id,
            'afip_tipo_comprobante_id'   => $tipo->id,
            'afip_fecha_emision'         => date('Y-m-d'),
        ]);
    }

    /**
     * Contenedora de remitos con el comprobante rechazado por ARCA: el reintento con FCE es 422 sin
     * comprobante nuevo ni pedido a ARCA; el mismo reintento con Factura A sale.
     *
     * @group remitos
     * @test
     */
    public function test_reintento_de_contenedora_de_remitos_con_fce_es_422()
    {
        $e = $this->escenario_factura_de_remitos();

        $this->emisor_fiscal->update(['cbu' => '0170099220000067797370']);

        $this->arca->modo = 'rechazo';

        $factura = $this->factura_ok($e['cliente'], [$e['r1']['id']]);

        $this->assertEquals('R', DB::table('afip_tickets')->where('sale_id', $factura['id'])->value('resultado'), 'Precondicion: la contenedora quedo con el comprobante rechazado.');

        $this->arca->modo = 'ok';

        $comprobantes = $this->cantidad_de_comprobantes();
        $emisiones = $this->arca->emisiones;

        $respuesta = $this->emitir_comprobante($factura['id'], $this->tipo_fce());

        $respuesta->assertStatus(422);

        $this->assertStringContainsString(self::MENSAJE, (string) $respuesta->getContent());
        $this->assertEquals($comprobantes, $this->cantidad_de_comprobantes(), 'No se creo ningun comprobante.');
        $this->assertEquals($emisiones, $this->arca->emisiones, 'No se le pidio nada a ARCA.');

        /* Con Factura A el reintento sale. */
        $this->emitir_comprobante($factura['id'], $this->tipo_factura_a)->assertSuccessful();

        $this->assertEquals($emisiones + 1, $this->arca->emisiones, 'El reintento con Factura A le pidio el CAE a ARCA.');
        $this->assertEquals(1, DB::table('afip_tickets')->where('sale_id', $factura['id'])->where('resultado', 'A')->count(), 'La contenedora quedo autorizada.');
    }

    /**
     * Control: una venta comun (y una consolidacion de ventas comunes) puede emitir FCE; el rechazo es
     * solo para las contenedoras de remitos.
     *
     * @group remitos
     * @test
     */
    public function test_una_venta_comun_sigue_pudiendo_emitir_fce()
    {
        $e = $this->escenario_factura_sin_ventas();

        $this->emisor_fiscal->update(['cbu' => '0170099220000067797370']);

        $comun = $this->venta_con_marca(['client_id' => $e['cliente']->id], [[$e['a'], 2, 100]]);

        $respuesta = $this->emitir_comprobante($comun, $this->tipo_fce());

        $this->assertStringNotContainsString(self::MENSAJE, (string) $respuesta->getContent(), 'La guarda de remitos no alcanza a una venta comun. Cuerpo: '.substr($respuesta->getContent(), 0, 300));
        $respuesta->assertSuccessful();
        $this->assertEquals(1, $this->arca->emisiones, 'La venta comun emitio la FCE.');
    }
}
