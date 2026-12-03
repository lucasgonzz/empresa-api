<?php

namespace Tests\Feature\Contabilidad;

/**
 * Contabilidad (b2), CA3 y CA4 - TXT del Libro IVA Digital de VENTAS (diseno de registro oficial de ARCA, RG
 * 4597): comprobantes de 266 caracteres y alicuotas de 62, verificados posicion por posicion y por largo.
 *
 * Los importes van en pesos con 15 posiciones (13 enteros y 2 decimales, sin separador), las fechas AAAAMMDD,
 * los alfanumericos en ASCII rellenos con espacios a la derecha, los registros separados por CRLF (tambien
 * el ultimo) y siempre en positivo (las notas de credito llevan su tipo, no el signo).
 *
 * Mismo escenario que 26: FA 1 (10/06), FB 2 consumidor final (12/06), NC 1 (15/06) y FA 3 (20/06).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Txt_libro_iva_ventas_Test extends LibrosYCierreTestCase
{
    /**
     * Campos de un registro de comprobante de ventas (266): todas las posiciones del diseno oficial.
     *
     * @param string $fecha  AAAAMMDD
     * @param string $tipo  3 digitos.
     * @param string $punto_venta  5 digitos.
     * @param string $numero  20 digitos (desde y hasta valen lo mismo: un solo comprobante).
     * @param string $doc_tipo  2 digitos.
     * @param string $doc_numero  20 digitos.
     * @param string $denominacion  30 caracteres ya rellenos.
     * @param string $total  15 digitos.
     * @param string $exento  15 digitos.
     * @param string $no_integra_neto  15 digitos.
     * @param string $cantidad_alicuotas  1 digito.
     * @param string $codigo_operacion  1 caracter.
     * @return array
     */
    protected function campos_de_venta($fecha, $tipo, $punto_venta, $numero, $doc_tipo, $doc_numero, $denominacion, $total, $exento, $no_integra_neto, $cantidad_alicuotas, $codigo_operacion)
    {
        $cero = $this->n(0, 15);

        return [
            [1, 8, $fecha, 'fecha del comprobante'],
            [9, 11, $tipo, 'tipo de comprobante'],
            [12, 16, $punto_venta, 'punto de venta'],
            [17, 36, $numero, 'numero de comprobante'],
            [37, 56, $numero, 'numero de comprobante hasta'],
            [57, 58, $doc_tipo, 'codigo de documento del comprador'],
            [59, 78, $doc_numero, 'numero de identificacion del comprador'],
            [79, 108, $denominacion, 'apellido y nombre o denominacion del comprador'],
            [109, 123, $total, 'importe total de la operacion'],
            [124, 138, $no_integra_neto, 'importe total de conceptos que no integran el precio neto gravado'],
            [139, 153, $cero, 'percepcion a no categorizados'],
            [154, 168, $exento, 'importe de operaciones exentas'],
            [169, 183, $cero, 'importe de percepciones o pagos a cuenta de impuestos nacionales'],
            [184, 198, $cero, 'importe de percepciones de ingresos brutos'],
            [199, 213, $cero, 'importe de percepciones de impuestos municipales'],
            [214, 228, $cero, 'importe de impuestos internos'],
            [229, 231, 'PES', 'moneda'],
            [232, 241, '0001000000', 'tipo de cambio'],
            [242, 242, $cantidad_alicuotas, 'cantidad de alicuotas de IVA'],
            [243, 243, $codigo_operacion, 'codigo de operacion'],
            [244, 258, $cero, 'otros tributos'],
            [259, 266, '00000000', 'fecha de vencimiento o pago'],
        ];
    }

    /**
     * Campos de un registro de alicuota de ventas (62).
     *
     * @param string $tipo
     * @param string $punto_venta
     * @param string $numero
     * @param string $neto  15 digitos.
     * @param string $codigo  4 digitos de la alicuota ARCA.
     * @param string $iva  15 digitos.
     * @return array
     */
    protected function campos_de_alicuota_de_venta($tipo, $punto_venta, $numero, $neto, $codigo, $iva)
    {
        return [
            [1, 3, $tipo, 'tipo de comprobante'],
            [4, 8, $punto_venta, 'punto de venta'],
            [9, 28, $numero, 'numero de comprobante'],
            [29, 43, $neto, 'importe neto gravado'],
            [44, 47, $codigo, 'alicuota de IVA'],
            [48, 62, $iva, 'impuesto liquidado'],
        ];
    }

    /**
     * CA3: cuatro registros de 266 caracteres; la FA 1 se verifica campo por campo (y el registro completo
     * escrito a mano), con la cabecera de la descarga.
     *
     * @group contabilidad
     * @test
     */
    public function test_comprobantes_registro_266_posicion_por_posicion()
    {
        $this->escenario_de_ventas_de_junio();

        $respuesta = $this->get('api/contabilidad/libro-iva/ventas/txt?mes=2030-06&archivo=comprobantes');

        $respuesta->assertStatus(200);

        $this->assertStringContainsString('text/plain', (string) $respuesta->headers->get('Content-Type'), 'El TXT se baja como text/plain.');
        $this->assertStringContainsString('attachment', (string) $respuesta->headers->get('Content-Disposition'), 'Se baja como adjunto.');
        $this->assertStringContainsString('LIBRO_IVA_DIGITAL_VENTAS_CBTE_203006.txt', (string) $respuesta->headers->get('Content-Disposition'), 'Nombre del archivo.');

        $cuerpo = $this->cuerpo_de_descarga($respuesta);

        $this->assertSame(4 * (266 + 2), strlen($cuerpo), 'Cuatro registros de 266 mas el CRLF de cada uno.');

        $registros = $this->registros_del_txt('ventas', '2030-06', 'comprobantes');

        $this->assertCount(4, $registros, 'Cuatro comprobantes.');

        /* FA 1, registro completo escrito a mano posicion por posicion. */
        $literal = '20300610'.'001'.'00001'.'00000000000000000001'.'00000000000000000001'.'80'.'00000000030712345671'
            .'Heladeria Sur SRL'.str_repeat(' ', 13).'000000001431000'.str_repeat('000000000000000', 7).'PES'.'0001000000'.'2'.'0'
            .'000000000000000'.'00000000';

        $this->assertSame(266, strlen($literal), 'El registro escrito a mano mide 266.');
        $this->assertSame($literal, $registros[0], 'FA 1: registro completo.');

        $this->assert_registro($registros[0], 266, $this->campos_de_venta(
            '20300610', '001', '00001', $this->n(1, 20), '80', $this->n(self::CUIT_CLIENTE, 20),
            $this->t('Heladeria Sur SRL', 30), $this->imp(14310), $this->imp(0), $this->imp(0), '2', '0'
        ), 'FA 1');
    }

    /**
     * CA3: la factura B de consumidor final (documento 99, numero 0, "CONSUMIDOR FINAL") y la nota de
     * credito (su tipo, importes positivos), y la FA 3 con operaciones exentas.
     *
     * @group contabilidad
     * @test
     */
    public function test_consumidor_final_y_nota_de_credito()
    {
        $this->escenario_de_ventas_de_junio();

        $registros = $this->registros_del_txt('ventas', '2030-06', 'comprobantes');

        $this->assertCount(4, $registros);

        /* FB: consumidor final. */
        $this->assert_registro($registros[1], 266, $this->campos_de_venta(
            '20300612', '006', '00001', $this->n(2, 20), '99', $this->n(0, 20),
            $this->t('CONSUMIDOR FINAL', 30), $this->imp(1210), $this->imp(0), $this->imp(0), '1', '0'
        ), 'FB 2');

        /* NC: el tipo la identifica; el importe va en positivo. */
        $this->assert_registro($registros[2], 266, $this->campos_de_venta(
            '20300615', '003', '00001', $this->n(1, 20), '80', $this->n(self::CUIT_CLIENTE, 20),
            $this->t('Heladeria Sur SRL', 30), '000000000121000', $this->imp(0), $this->imp(0), '1', '0'
        ), 'NC 1');

        /* FA 3: exento 300 en 154-168, total 905 y una alicuota. */
        $this->assert_registro($registros[3], 266, $this->campos_de_venta(
            '20300620', '001', '00001', $this->n(3, 20), '80', $this->n(self::CUIT_CLIENTE, 20),
            $this->t('Heladeria Sur SRL', 30), '000000000090500', '000000000030000', $this->imp(0), '1', '0'
        ), 'FA 3');

        $this->assertSame('000000000030000', substr($registros[3], 153, 15), 'FA 3: operaciones exentas en 154-168.');
        $this->assertSame('000000000090500', substr($registros[3], 108, 15), 'FA 3: total en 109-123.');
    }

    /**
     * CA4: cinco registros de 62 caracteres (FA 1: dos, FB: uno, NC: uno, FA 3: uno), en el orden de los
     * comprobantes y con el codigo de alicuota ascendente dentro de cada uno.
     *
     * @group contabilidad
     * @test
     */
    public function test_alicuotas_registro_62_y_orden()
    {
        $this->escenario_de_ventas_de_junio();

        $registros = $this->registros_del_txt('ventas', '2030-06', 'alicuotas');

        $this->assertCount(5, $registros, 'Cinco alicuotas en total.');

        $this->assert_registro($registros[0], 62, $this->campos_de_alicuota_de_venta(
            '001', '00001', $this->n(1, 20), '000000000200000', '0004', '000000000021000'
        ), 'FA 1, alicuota 10,5%');

        $this->assert_registro($registros[1], 62, $this->campos_de_alicuota_de_venta(
            '001', '00001', $this->n(1, 20), '000000001000000', '0005', '000000000210000'
        ), 'FA 1, alicuota 21%');

        $this->assert_registro($registros[2], 62, $this->campos_de_alicuota_de_venta(
            '006', '00001', $this->n(2, 20), '000000000100000', '0005', '000000000021000'
        ), 'FB 2');

        $this->assert_registro($registros[3], 62, $this->campos_de_alicuota_de_venta(
            '003', '00001', $this->n(1, 20), '000000000100000', '0005', '000000000021000'
        ), 'NC 1 (positiva)');

        $this->assert_registro($registros[4], 62, $this->campos_de_alicuota_de_venta(
            '001', '00001', $this->n(3, 20), '000000000050000', '0005', '000000000010500'
        ), 'FA 3');
    }

    /**
     * CA4: un comprobante del mes sin el detalle de alicuotas enviado a ARCA bloquea el TXT con 422 y sale
     * listado en `incompletos`; el libro lo muestra como incompleto.
     *
     * @group contabilidad
     * @test
     */
    public function test_ticket_sin_detalle_bloquea_el_txt_con_422()
    {
        $escenario = $this->escenario_de_ventas_de_junio();

        $articulo = $this->articulo_con_costo('zz Articulo sin detalle de alicuotas', 0);
        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 605, $escenario['cliente']);
        $ticket = $this->facturar_venta($venta, 105, '2030-06-25');

        $this->procesar();

        $this->assertNull($ticket->fresh()->imp_total_enviado, 'Precondicion: el ticket no tiene el snapshot de ARCA.');

        foreach (['comprobantes', 'alicuotas'] as $archivo) {

            $respuesta = $this->get('api/contabilidad/libro-iva/ventas/txt?mes=2030-06&archivo='.$archivo, ['Accept' => 'application/json']);

            $respuesta->assertStatus(422);

            $this->assertSame('Completá los datos de 1 comprobantes antes de bajar el TXT', $respuesta->json('message'), 'Mensaje del bloqueo ('.$archivo.').');
            $this->assertCount(1, $respuesta->json('incompletos'), 'Un solo incompleto ('.$archivo.').');
            $this->assertSame('afip_tickets', $respuesta->json('incompletos.0.source_type'));
            $this->assertSame($ticket->id, (int) $respuesta->json('incompletos.0.source_id'));
        }

        $libro = $this->getJson('api/contabilidad/libro-iva/ventas?mes=2030-06')->assertStatus(200)->json();

        $renglon = $this->renglon_por_origen($libro['models'], 'afip_tickets', $ticket->id);

        $this->assertNotNull($renglon, 'El comprobante incompleto esta listado en el libro.');
        $this->assertTrue((bool) $renglon['incompleto']);
        $this->assertSame('Sin detalle de alícuotas enviado a ARCA', $renglon['motivo_incompleto']);
    }
}
