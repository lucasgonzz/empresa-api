<?php

namespace Tests\Feature\VistaFiscalFacturaA;

use App\Models\AfipInformation;
use App\Models\AfipSelectedPaymentMethod;
use App\Models\CurrentAcountPaymentMethod;
use App\Models\IvaCondition;

/**
 * CA11 y CA12 de la misión soporte-t205-m75: cuando no se puede calcular, el endpoint lo dice con un estado
 * claro, nunca muestra importes y nunca responde 500.
 *
 * Estados (todos HTTP 200 salvo el 422 de datos inválidos): `faltan_datos`, `no_disponible` y `vacio`, con
 * `importes` en null y la lista `motivos` (`codigo` + `mensaje`).
 */
class Faltan_datos_Test extends VistaFiscalFacturaATestCase
{
    /**
     * Afirma que la respuesta es un 200 sin importes con el estado y el primer motivo esperados.
     *
     * @param  array   $cuerpo
     * @param  string  $estado
     * @param  string  $codigo  Código esperado del primer motivo ('' si no hay motivos).
     * @return void
     */
    protected function assert_sin_importes($cuerpo, $estado, $codigo)
    {
        $this->assertSame($estado, $cuerpo['estado'], json_encode($cuerpo));
        $this->assertNull($cuerpo['importes'], 'Sin cálculo no se devuelven importes.');

        if ($codigo !== '') {
            $this->assertNotEmpty($cuerpo['motivos'], 'Tiene que explicar por qué.');
            $this->assertSame($codigo, $cuerpo['motivos'][0]['codigo']);
            $this->assertNotSame('', trim($cuerpo['motivos'][0]['mensaje']), 'El motivo trae un texto para la pantalla.');
        }
    }

    /**
     * CA11: un artículo con alícuota que ARCA no reconoce ('50') frena el cálculo y se nombra en el mensaje.
     *
     * @return void
     */
    public function test_alicuota_desconocida_no_muestra_importes()
    {
        $items = $this->items_e1();
        $items[] = $this->renglon($this->articulo_al_50(), 100, 1);

        $cuerpo = $this->previsualizar_ok($this->payload($items));

        $this->assert_sin_importes($cuerpo, 'faltan_datos', 'alicuota_desconocida');

        $mensaje = $cuerpo['motivos'][0]['mensaje'];

        $this->assertStringContainsString('Articulo al 50', $mensaje, 'El mensaje nombra el artículo.');
        $this->assertStringContainsString('50', $mensaje, 'El mensaje nombra la alícuota.');
    }

    /**
     * CA12: el punto de venta no tiene condición de IVA cargada.
     *
     * @return void
     */
    public function test_punto_de_venta_sin_condicion_iva()
    {
        $sin_condicion = AfipInformation::create([
            'user_id'                => $this->dueno->id,
            'punto_venta'            => 9,
            'iva_condition_id'       => null,
            'description'            => 'Punto de venta sin condición de IVA',
            'razon_social'           => 'Sin Condicion SA',
            'domicilio_comercial'    => 'Calle Falsa 123',
            'cuit'                   => '20333333334',
            'ingresos_brutos'        => '20333333334',
            'inicio_actividades'     => '2020-01-01',
            'afip_ticket_production' => 0,
        ]);

        $cuerpo = $this->previsualizar_ok($this->payload($this->items_e1(), ['afip_information_id' => $sin_condicion->id]));

        $this->assert_sin_importes($cuerpo, 'faltan_datos', 'emisor_sin_condicion_iva');
    }

    /**
     * CA12: un emisor Monotributista no discrimina IVA: con tipo Factura A no hay desglose que mostrar.
     *
     * @return void
     */
    public function test_emisor_monotributista()
    {
        $monotributista = IvaCondition::where('name', 'Monotributista')->first();

        $punto_de_venta = AfipInformation::create([
            'user_id'                => $this->dueno->id,
            'punto_venta'            => 8,
            'iva_condition_id'       => $monotributista->id,
            'description'            => 'Punto de venta monotributista',
            'razon_social'           => 'Mono SA',
            'domicilio_comercial'    => 'Calle Falsa 123',
            'cuit'                   => '20444444445',
            'ingresos_brutos'        => '20444444445',
            'inicio_actividades'     => '2020-01-01',
            'afip_ticket_production' => 0,
        ]);

        $cuerpo = $this->previsualizar_ok($this->payload($this->items_e1(), ['afip_information_id' => $punto_de_venta->id]));

        $this->assert_sin_importes($cuerpo, 'faltan_datos', 'emisor_no_responsable_inscripto');
    }

    /**
     * CA12: venta en dólares sin cotización.
     *
     * @return void
     */
    public function test_dolares_sin_cotizacion()
    {
        $cuerpo = $this->previsualizar_ok($this->payload($this->items_e1(), [
            'moneda_id'   => 2,
            'valor_dolar' => null,
        ]));

        $this->assert_sin_importes($cuerpo, 'faltan_datos', 'cotizacion_dolar');
    }

    /**
     * CA12: sin renglones con importe el estado es `vacio` (no es un error).
     *
     * @return void
     */
    public function test_sin_renglones()
    {
        $cuerpo = $this->previsualizar_ok($this->payload([], ['total' => 0]));

        $this->assert_sin_importes($cuerpo, 'vacio', '');

        // Un renglón con cantidad cero tampoco cuenta como renglón.
        $cuerpo = $this->previsualizar_ok($this->payload([$this->renglon($this->martillo(), 1210, 0)], ['total' => 0]));

        $this->assert_sin_importes($cuerpo, 'vacio', '');
    }

    /**
     * CA12: con Factura B (u otro comprobante que no sea A) el resumen no corresponde.
     *
     * @return void
     */
    public function test_factura_b_no_disponible()
    {
        $cuerpo = $this->previsualizar_ok($this->payload($this->items_e1(), [
            'afip_tipo_comprobante_id' => $this->tipo_comprobante_id(6),
        ]));

        $this->assert_sin_importes($cuerpo, 'no_disponible', 'no_es_factura_a');

        $cuerpo = $this->previsualizar_ok($this->payload($this->items_e1(), [
            'afip_tipo_comprobante_id' => $this->tipo_comprobante_id(11),
        ]));

        $this->assert_sin_importes($cuerpo, 'no_disponible', 'no_es_factura_a');
    }

    /**
     * CA12: el comercio que factura sólo algunos métodos de pago (el IVA depende del reparto de pagos) recibe
     * `no_disponible` en vez de un número dudoso.
     *
     * @return void
     */
    public function test_factura_por_metodos_de_pago_no_disponible()
    {
        $metodo = CurrentAcountPaymentMethod::first();

        $this->assertNotNull($metodo, 'Falta un método de pago en el fixture.');

        AfipSelectedPaymentMethod::create([
            'user_id'                          => $this->dueno->id,
            'current_acount_payment_method_id' => $metodo->id,
        ]);

        $cuerpo = $this->previsualizar_ok($this->payload($this->items_e1()));

        $this->assert_sin_importes($cuerpo, 'no_disponible', 'factura_por_metodos_de_pago');
    }

    /**
     * Sin facturación (punto de venta 0 o ausente) no hay nada que calcular: 422 `punto_de_venta_no_encontrado`
     * con el mismo texto que un punto de venta inexistente, nunca un 500.
     *
     * @return void
     */
    public function test_sin_facturacion()
    {
        foreach ([0, null] as $afip_information_id) {

            $response = $this->previsualizar($this->payload($this->items_e1(), ['afip_information_id' => $afip_information_id]));

            $response->assertStatus(422);
            $response->assertJson(['estado' => 'datos_invalidos']);
            $this->assertSame(
                'punto_de_venta_no_encontrado',
                json_decode($response->getContent(), true)['motivos'][0]['codigo']
            );
        }
    }

    /**
     * Una consulta con basura en el borrador (renglón sin id, cantidad como texto) no rompe con un 500.
     *
     * @return void
     */
    public function test_borrador_incompleto_no_da_500()
    {
        $response = $this->previsualizar($this->payload([['is_article' => true, 'amount' => 'dos']], ['total' => 0]));

        $this->assertContains($response->getStatusCode(), [200, 422], 'Un borrador roto responde un estado del contrato, nunca un 500: '.$response->getContent());
        $this->assertNull(json_decode($response->getContent(), true)['importes'] ?? null, 'Sin datos no hay importes.');
    }
}
