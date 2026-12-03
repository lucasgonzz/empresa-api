<?php

namespace Tests\Feature\Contabilidad;

use App\Http\Controllers\Helpers\contabilidad\ContabilidadRepository;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b2), CA5, CA6, CA7 y CA9 - Libro IVA Compras (facturas de compra y gastos con IVA),
 * completado de los datos fiscales que el sistema no guarda, TXT de compras (comprobantes de 325 caracteres y
 * alicuotas de 84) y exclusion de comprobantes.
 *
 * Escenario (junio de 2030, proveedor "Lacteos del Oeste SA", CUIT 30700000008, responsable inscripto):
 * C1 "A 0003-00001234" (21% neto 20.000, 10,5% neto 4.000, percepcion de IVA 600, de IIBB 500), C2
 * "0002-00000077" sin letra (21% neto 5.000 y no gravado 200) y el gasto G1 de 1.210 con IVA 210, que no
 * trae tipo, numero ni CUIT hasta que el usuario los completa.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Libro_iva_compras_y_txt_Test extends LibrosYCierreTestCase
{
    /** CUIT del emisor del gasto G1 cuando el usuario lo completa. */
    const CUIT_GASTO = '20123456786';

    /**
     * Completa por el endpoint los datos fiscales del gasto G1 (factura A 0005-00000099, "Juan Perez").
     *
     * @param \App\Models\Expense $gasto
     * @return \Illuminate\Testing\TestResponse
     */
    protected function completar_gasto($gasto)
    {
        return $this->putJson('api/contabilidad/libro-iva/compras/documento', [
            'source_type'  => 'expenses',
            'source_id'    => $gasto->id,
            'cbte_tipo'    => 1,
            'punto_venta'  => 5,
            'cbte_numero'  => 99,
            'doc_tipo'     => 80,
            'doc_numero'   => self::CUIT_GASTO,
            'denominacion' => 'Juan Perez',
            'excluded'     => 0,
        ]);
    }

    /**
     * Campos de un registro de comprobante de compras (325).
     *
     * @param string $fecha  AAAAMMDD
     * @param string $tipo
     * @param string $punto_venta
     * @param string $numero  20 digitos.
     * @param string $doc_numero  20 digitos (CUIT del vendedor).
     * @param string $denominacion  30 caracteres.
     * @param string $total
     * @param string $no_gravado
     * @param string $percepcion_iva
     * @param string $percepcion_iibb
     * @param string $cantidad_alicuotas
     * @param string $credito_fiscal
     * @return array
     */
    protected function campos_de_compra($fecha, $tipo, $punto_venta, $numero, $doc_numero, $denominacion, $total, $no_gravado, $percepcion_iva, $percepcion_iibb, $cantidad_alicuotas, $credito_fiscal)
    {
        $cero = $this->n(0, 15);

        return [
            [1, 8, $fecha, 'fecha del comprobante'],
            [9, 11, $tipo, 'tipo de comprobante'],
            [12, 16, $punto_venta, 'punto de venta'],
            [17, 36, $numero, 'numero de comprobante'],
            [37, 52, $this->n(0, 16), 'despacho de importacion'],
            [53, 54, '80', 'codigo de documento del vendedor'],
            [55, 74, $doc_numero, 'numero de identificacion del vendedor'],
            [75, 104, $denominacion, 'apellido y nombre o denominacion del vendedor'],
            [105, 119, $total, 'importe total de la operacion'],
            [120, 134, $no_gravado, 'importe total de conceptos que no integran el precio neto gravado'],
            [135, 149, $cero, 'importe de operaciones exentas'],
            [150, 164, $percepcion_iva, 'importe de percepciones o pagos a cuenta del IVA'],
            [165, 179, $cero, 'importe de percepciones o pagos a cuenta de otros impuestos nacionales'],
            [180, 194, $percepcion_iibb, 'importe de percepciones de ingresos brutos'],
            [195, 209, $cero, 'importe de percepciones de impuestos municipales'],
            [210, 224, $cero, 'importe de impuestos internos'],
            [225, 227, 'PES', 'moneda'],
            [228, 237, '0001000000', 'tipo de cambio'],
            [238, 238, $cantidad_alicuotas, 'cantidad de alicuotas de IVA'],
            [239, 239, '0', 'codigo de operacion'],
            [240, 254, $credito_fiscal, 'credito fiscal computable'],
            [255, 269, $cero, 'otros tributos'],
            [270, 280, $this->n(0, 11), 'CUIT del emisor o corredor'],
            [281, 310, $this->t('', 30), 'denominacion del emisor o corredor'],
            [311, 325, $cero, 'IVA comision'],
        ];
    }

    /**
     * Campos de un registro de alicuota de compras (84).
     *
     * @param string $tipo
     * @param string $punto_venta
     * @param string $numero
     * @param string $doc_numero
     * @param string $neto
     * @param string $codigo
     * @param string $iva
     * @return array
     */
    protected function campos_de_alicuota_de_compra($tipo, $punto_venta, $numero, $doc_numero, $neto, $codigo, $iva)
    {
        return [
            [1, 3, $tipo, 'tipo de comprobante'],
            [4, 8, $punto_venta, 'punto de venta'],
            [9, 28, $numero, 'numero de comprobante'],
            [29, 30, '80', 'codigo de documento del vendedor'],
            [31, 50, $doc_numero, 'numero de identificacion del vendedor'],
            [51, 65, $neto, 'importe neto gravado'],
            [66, 69, $codigo, 'alicuota de IVA'],
            [70, 84, $iva, 'impuesto liquidado'],
        ];
    }

    /**
     * CA5: con el gasto completado el libro de junio tiene tres renglones, el IVA credito (5.880) y las
     * percepciones (600 y 500) coinciden con el mayor y con el reporte operativo, y cuadra. Los datos que el
     * sistema propone (letra, punto de venta, numero y proveedor) salen del codigo escrito por el usuario.
     *
     * @group contabilidad
     * @test
     */
    public function test_libro_de_compras_con_percepciones_cuadra()
    {
        $escenario = $this->escenario_de_compras_de_junio();

        $this->completar_gasto($escenario['g1'])->assertStatus(200);

        $libro = $this->getJson('api/contabilidad/libro-iva/compras?mes=2030-06')->assertStatus(200)->json();

        $this->assertCount(3, $libro['models'], 'C1, G1 y C2.');

        $this->assertEqualsWithDelta(5880, (float) $libro['iva_libro'], self::DELTA, 'IVA credito del libro: 4.620 + 210 + 1.050');
        $this->assertEqualsWithDelta(5880, (float) $libro['iva_mayor'], self::DELTA, 'IVA credito del mayor');
        $this->assertEqualsWithDelta(
            5880,
            $this->saldo_de_cuenta_id($this->cuenta_id('1.1.05.01'), '2030-06-01', '2030-06-30'),
            self::DELTA,
            'El mayor de 1.1.05.01 leido de la base.'
        );
        $this->assertEqualsWithDelta(
            5880,
            ContabilidadRepository::iva_credito($this->usuario()->id, '2030-06-01', '2030-06-30'),
            self::DELTA,
            'El reporte operativo da lo mismo.'
        );

        $percepciones = ContabilidadRepository::percepciones_sufridas($this->usuario()->id, '2030-06-01', '2030-06-30');

        $this->assertEqualsWithDelta(600, (float) $percepciones['iva'], self::DELTA, 'Precondicion: percepciones de IVA del reporte operativo.');
        $this->assertEqualsWithDelta(600, (float) $libro['percepcion_iva_libro'], self::DELTA, 'Percepciones de IVA del libro.');
        $this->assertEqualsWithDelta(600, (float) $libro['percepcion_iva_mayor'], self::DELTA, 'Percepciones de IVA del mayor (1.1.05.02).');
        $this->assertEqualsWithDelta(500, (float) $libro['percepcion_iibb_libro'], self::DELTA, 'Percepciones de IIBB del libro.');
        $this->assertEqualsWithDelta(500, (float) $libro['percepcion_iibb_mayor'], self::DELTA, 'Percepciones de IIBB del mayor (1.1.05.03).');
        $this->assertTrue($libro['cuadra'], 'El libro de compras cuadra con el mayor.');
        $this->assertNotNull($libro['diferencia']);
        $this->assertEqualsWithDelta(0, (float) $libro['diferencia'], self::DELTA);

        $this->assertEqualsWithDelta(5880, (float) $libro['totals']['credito_fiscal'], self::DELTA);
        $this->assertEqualsWithDelta(600, (float) $libro['totals']['percepcion_iva'], self::DELTA);
        $this->assertEqualsWithDelta(500, (float) $libro['totals']['percepcion_iibb'], self::DELTA);

        /* C1: la letra, el punto de venta y el numero salen de "A 0003-00001234". */
        $c1 = $this->renglon_por_origen($libro['models'], 'provider_order_afip_tickets', $escenario['c1']);

        $this->assertNotNull($c1, 'C1 esta en el libro.');
        $this->assertSame('2030-06-05', substr((string) $c1['fecha'], 0, 10));
        $this->assertSame('A', $c1['letra']);
        $this->assertSame(1, (int) $c1['cbte_tipo']);
        $this->assertSame(3, (int) $c1['punto_venta']);
        $this->assertSame(1234, (int) $c1['cbte_numero']);
        $this->assertSame('30700000008', (string) $c1['doc_numero']);
        $this->assertSame('Lacteos del Oeste SA', $c1['denominacion']);
        $this->assertEqualsWithDelta(29720, (float) $c1['total'], self::DELTA);
        $this->assertEqualsWithDelta(4620, (float) $c1['credito_fiscal'], self::DELTA);
        $this->assertEqualsWithDelta(600, (float) $c1['percepcion_iva'], self::DELTA);
        $this->assertEqualsWithDelta(500, (float) $c1['percepcion_iibb'], self::DELTA);
        $this->assertEqualsWithDelta(4000, (float) $this->alicuota_de($c1, '0004')['neto'], self::DELTA, 'C1: neto al 10,5%');
        $this->assertEqualsWithDelta(4200, (float) $this->alicuota_de($c1, '0005')['iva'], self::DELTA, 'C1: IVA al 21%');
        $this->assertFalse((bool) $c1['incompleto']);

        /* C2: sin letra escrita, el proveedor es responsable inscripto: letra A. */
        $c2 = $this->renglon_por_origen($libro['models'], 'provider_order_afip_tickets', $escenario['c2']);

        $this->assertSame('A', $c2['letra'], 'Sin letra, un proveedor responsable inscripto emite A.');
        $this->assertSame(2, (int) $c2['punto_venta']);
        $this->assertSame(77, (int) $c2['cbte_numero']);
        $this->assertEqualsWithDelta(200, (float) $c2['no_gravado'], self::DELTA, 'C2: no gravado');
        $this->assertEqualsWithDelta(1050, (float) $c2['credito_fiscal'], self::DELTA);
        $this->assertNotNull($c2['otros_tributos']);
        $this->assertEqualsWithDelta(0, (float) $c2['otros_tributos'], self::DELTA, 'C2: los importes suman el total, no hay otros tributos.');

        /* G1: con los datos que completo el usuario y el neto deducido del IVA (210 / 21%). */
        $g1 = $this->renglon_por_origen($libro['models'], 'expenses', $escenario['g1']->id);

        $this->assertSame(5, (int) $g1['punto_venta']);
        $this->assertSame(99, (int) $g1['cbte_numero']);
        $this->assertSame(self::CUIT_GASTO, (string) $g1['doc_numero']);
        $this->assertSame('Juan Perez', $g1['denominacion']);
        $this->assertEqualsWithDelta(1000, (float) $this->alicuota_de($g1, '0005')['neto'], self::DELTA, 'G1: neto = 210 / 0,21');
        $this->assertEqualsWithDelta(210, (float) $g1['credito_fiscal'], self::DELTA);
    }

    /**
     * CA5: el gasto sin datos de comprobante figura como incompleto y bloquea el TXT con 422 (los dos
     * archivos) hasta que se completa; despues los TXT se bajan.
     *
     * @group contabilidad
     * @test
     */
    public function test_gasto_incompleto_bloquea_txt_hasta_completar()
    {
        $escenario = $this->escenario_de_compras_de_junio();
        $gasto = $escenario['g1'];

        $libro = $this->getJson('api/contabilidad/libro-iva/compras?mes=2030-06')->assertStatus(200)->json();

        $renglon = $this->renglon_por_origen($libro['models'], 'expenses', $gasto->id);

        $this->assertNotNull($renglon, 'El gasto esta listado aunque este incompleto.');
        $this->assertTrue((bool) $renglon['incompleto'], 'El gasto no trae tipo, numero ni CUIT: incompleto.');
        $this->assertNotEmpty($renglon['motivo_incompleto']);

        foreach (['comprobantes', 'alicuotas'] as $archivo) {

            $respuesta = $this->get('api/contabilidad/libro-iva/compras/txt?mes=2030-06&archivo='.$archivo, ['Accept' => 'application/json']);

            $respuesta->assertStatus(422);

            $this->assertSame('Completá los datos de 1 comprobantes antes de bajar el TXT', $respuesta->json('message'), 'Mensaje ('.$archivo.').');
            $this->assertCount(1, $respuesta->json('incompletos'));
            $this->assertSame('expenses', $respuesta->json('incompletos.0.source_type'));
            $this->assertSame($gasto->id, (int) $respuesta->json('incompletos.0.source_id'));
        }

        $this->completar_gasto($gasto)->assertStatus(200);

        $this->assertCount(3, $this->registros_del_txt('compras', '2030-06', 'comprobantes'), 'Completado el gasto, el TXT se baja.');
        $this->assertCount(4, $this->registros_del_txt('compras', '2030-06', 'alicuotas'));

        $libro = $this->getJson('api/contabilidad/libro-iva/compras?mes=2030-06')->assertStatus(200)->json();

        $this->assertFalse((bool) $this->renglon_por_origen($libro['models'], 'expenses', $gasto->id)['incompleto'], 'Ya no esta incompleto.');
    }

    /**
     * CA6: TXT de compras. Tres registros de 325 caracteres (C1, G1 y C2 en orden de fecha) campo por campo y
     * cuatro registros de alicuota de 84 (C1 con dos, G1 y C2 con una), con el codigo ascendente.
     *
     * @group contabilidad
     * @test
     */
    public function test_txt_compras_registro_325_y_alicuotas_84()
    {
        $escenario = $this->escenario_de_compras_de_junio();

        $this->completar_gasto($escenario['g1'])->assertStatus(200);

        $respuesta = $this->get('api/contabilidad/libro-iva/compras/txt?mes=2030-06&archivo=comprobantes');

        $respuesta->assertStatus(200);

        $this->assertStringContainsString('LIBRO_IVA_DIGITAL_COMPRAS_CBTE_203006.txt', (string) $respuesta->headers->get('Content-Disposition'), 'Nombre del archivo.');

        $registros = $this->registros_del_txt('compras', '2030-06', 'comprobantes');

        $this->assertCount(3, $registros);

        /* C1 escrito a mano posicion por posicion (plan, CA6). */
        $literal = '20300605'.'001'.'00003'.'00000000000000001234'.str_repeat('0', 16).'80'.'00000000030700000008'
            .'Lacteos del Oeste SA'.str_repeat(' ', 10).'000000002972000'.'000000000000000'.'000000000000000'.'000000000060000'
            .'000000000000000'.'000000000050000'.'000000000000000'.'000000000000000'.'PES'.'0001000000'.'2'.'0'
            .'000000000462000'.'000000000000000'.str_repeat('0', 11).str_repeat(' ', 30).'000000000000000';

        $this->assertSame(325, strlen($literal), 'El registro escrito a mano mide 325.');
        $this->assertSame($literal, $registros[0], 'C1: registro completo.');

        $this->assert_registro($registros[0], 325, $this->campos_de_compra(
            '20300605', '001', '00003', $this->n(1234, 20), $this->n('30700000008', 20), $this->t('Lacteos del Oeste SA', 30),
            $this->imp(29720), $this->imp(0), $this->imp(600), $this->imp(500), '2', $this->imp(4620)
        ), 'C1');

        $this->assert_registro($registros[1], 325, $this->campos_de_compra(
            '20300612', '001', '00005', $this->n(99, 20), $this->n(self::CUIT_GASTO, 20), $this->t('Juan Perez', 30),
            $this->imp(1210), $this->imp(0), $this->imp(0), $this->imp(0), '1', $this->imp(210)
        ), 'G1');

        $this->assert_registro($registros[2], 325, $this->campos_de_compra(
            '20300620', '001', '00002', $this->n(77, 20), $this->n('30700000008', 20), $this->t('Lacteos del Oeste SA', 30),
            $this->imp(6250), $this->imp(200), $this->imp(0), $this->imp(0), '1', $this->imp(1050)
        ), 'C2');

        /* Alicuotas. */
        $alicuotas = $this->registros_del_txt('compras', '2030-06', 'alicuotas');

        $this->assertCount(4, $alicuotas, 'Cuatro alicuotas: C1 (2), G1 y C2.');

        $this->assert_registro($alicuotas[0], 84, $this->campos_de_alicuota_de_compra(
            '001', '00003', $this->n(1234, 20), $this->n('30700000008', 20), '000000000400000', '0004', '000000000042000'
        ), 'C1, alicuota 10,5%');

        $this->assert_registro($alicuotas[1], 84, $this->campos_de_alicuota_de_compra(
            '001', '00003', $this->n(1234, 20), $this->n('30700000008', 20), '000000002000000', '0005', '000000000420000'
        ), 'C1, alicuota 21%');

        $this->assert_registro($alicuotas[2], 84, $this->campos_de_alicuota_de_compra(
            '001', '00005', $this->n(99, 20), $this->n(self::CUIT_GASTO, 20), '000000000100000', '0005', '000000000021000'
        ), 'G1');

        $this->assert_registro($alicuotas[3], 84, $this->campos_de_alicuota_de_compra(
            '001', '00002', $this->n(77, 20), $this->n('30700000008', 20), '000000000500000', '0005', '000000000105000'
        ), 'C2');
    }

    /**
     * Arma el escenario de CA7: una factura C de un proveedor monotributista cargada por error con IVA
     * (total 1.000: neto 900 + IVA 100).
     *
     * @return int  Id de la factura de compra.
     */
    protected function escenario_de_factura_c()
    {
        $this->assert_sin_comprobantes_en_el_rango('2030-06-01', '2030-06-30');
        $this->activar_contabilidad();

        $proveedor = $this->proveedor_con_cuit('Panaderia Chica', '20111111112', 'Monotributista');

        $this->mover_reloj('2030-06-08');
        $c3 = $this->compra_con_alicuotas($proveedor, 'C 0001-00000010', [['21', 900, 100]], 0, 0, '2030-06-08');

        $this->procesar();

        $this->assertEqualsWithDelta(100, (float) DB::table('provider_order_afip_tickets')->where('id', $c3['ticket_id'])->value('total_iva'), self::DELTA, 'Precondicion: la factura quedo con IVA 100.');
        $this->assertEqualsWithDelta(1000, (float) DB::table('provider_order_afip_tickets')->where('id', $c3['ticket_id'])->value('total'), self::DELTA, 'Precondicion: total 1.000.');

        return $c3['ticket_id'];
    }

    /**
     * CA7: una factura C no da credito fiscal. En el libro lleva cero alicuotas, credito 0 y no tiene
     * registro de alicuota en el TXT; el mayor si asento los 100 de IVA, asi que el libro avisa el
     * descuadre con el comprobante y los dos importes.
     *
     * @group contabilidad
     * @test
     */
    public function test_comprobante_c_no_computa_credito_y_avisa_descuadre()
    {
        $c3 = $this->escenario_de_factura_c();

        $libro = $this->getJson('api/contabilidad/libro-iva/compras?mes=2030-06')->assertStatus(200)->json();

        $this->assertCount(1, $libro['models']);

        $renglon = $this->renglon_por_origen($libro['models'], 'provider_order_afip_tickets', $c3);

        $this->assertSame('C', $renglon['letra']);
        $this->assertSame(11, (int) $renglon['cbte_tipo']);
        $this->assertCount(0, $renglon['alicuotas'], 'Una C no informa alicuotas.');
        $this->assertNotNull($renglon['credito_fiscal']);
        $this->assertEqualsWithDelta(0, (float) $renglon['credito_fiscal'], self::DELTA, 'Una C no da credito fiscal.');
        $this->assertEqualsWithDelta(1000, (float) $renglon['total'], self::DELTA);

        $this->assertEqualsWithDelta(0, (float) $libro['iva_libro'], self::DELTA);
        $this->assertEqualsWithDelta(100, (float) $libro['iva_mayor'], self::DELTA, 'El mayor asiento el IVA cargado por error.');
        $this->assertFalse($libro['cuadra'], 'El libro no cuadra con el mayor.');
        $this->assertEqualsWithDelta(100, (float) $libro['diferencia'], self::DELTA);

        $item = $this->detalle_con_motivo($libro['detalle'], 'importe_distinto', $c3);

        $this->assertNotNull($item, 'El detalle senala el comprobante con importe distinto.');
        $this->assertSame('provider_order_afip_tickets', $item['source_type']);
        $this->assertNotNull($item['libro']);
        $this->assertEqualsWithDelta(0, (float) $item['libro'], self::DELTA);
        $this->assertEqualsWithDelta(100, (float) $item['mayor'], self::DELTA);

        /* TXT: un comprobante tipo 011 con cantidad de alicuotas 0 y credito fiscal 0, y ningun registro de alicuota. */
        $registros = $this->registros_del_txt('compras', '2030-06', 'comprobantes');

        $this->assertCount(1, $registros);
        $this->assertSame(325, strlen($registros[0]));
        $this->assertSame('011', substr($registros[0], 8, 3), 'Tipo 011 (factura C).');
        $this->assertSame('000000000100000', substr($registros[0], 104, 15), 'Importe total 1.000.');
        $this->assertSame('0', substr($registros[0], 237, 1), 'Cantidad de alicuotas 0.');
        $this->assertSame($this->imp(0), substr($registros[0], 239, 15), 'Credito fiscal computable 0.');

        $this->assertCount(0, $this->registros_del_txt('compras', '2030-06', 'alicuotas'), 'Sin registro de alicuota para la C.');
    }

    /**
     * CA9: excluir un comprobante lo saca del libro y del TXT y queda en el cuadre con el motivo "excluido".
     *
     * @group contabilidad
     * @test
     */
    public function test_excluir_comprobante()
    {
        $c3 = $this->escenario_de_factura_c();

        $proveedor = $this->proveedor_con_cuit('Lacteos del Oeste SA', '30700000008', 'Responsable inscripto');

        $this->mover_reloj('2030-06-05');
        $c1 = $this->compra_con_alicuotas($proveedor, 'A 0003-00001234', [['21', 20000, 4200]], 0, 0, '2030-06-05');
        $this->procesar();

        $this->assertCount(2, $this->getJson('api/contabilidad/libro-iva/compras?mes=2030-06')->assertStatus(200)->json('models'), 'Precondicion: dos comprobantes en el libro.');

        $this->putJson('api/contabilidad/libro-iva/compras/documento', [
            'source_type' => 'provider_order_afip_tickets',
            'source_id'   => $c3,
            'excluded'    => 1,
        ])->assertStatus(200);

        $libro = $this->getJson('api/contabilidad/libro-iva/compras?mes=2030-06')->assertStatus(200)->json();

        $this->assertCount(1, $libro['models'], 'El excluido sale del libro.');
        $this->assertNull($this->renglon_por_origen($libro['models'], 'provider_order_afip_tickets', $c3));
        $this->assertNotNull($this->renglon_por_origen($libro['models'], 'provider_order_afip_tickets', $c1['ticket_id']));

        $item = $this->detalle_con_motivo($libro['detalle'], 'excluido', $c3);

        $this->assertNotNull($item, 'El cuadre lista al excluido con su motivo.');
        $this->assertEqualsWithDelta(100, (float) $item['mayor'], self::DELTA, 'El mayor sigue teniendo su IVA.');

        $this->assertCount(1, $this->registros_del_txt('compras', '2030-06', 'comprobantes'), 'El excluido tampoco va al TXT.');
        $this->assertCount(1, $this->registros_del_txt('compras', '2030-06', 'alicuotas'));
    }

    /**
     * CA9: completar o excluir datos fiscales exige `contabilidad.editar`: un empleado con solo
     * `contabilidad.index` recibe 403 y no se guarda nada; uno con `editar` si puede.
     *
     * @group contabilidad
     * @test
     */
    public function test_empleado_sin_editar_no_completa_datos()
    {
        $escenario = $this->escenario_de_compras_de_junio();

        $solo_lectura = $this->crear_empleado(['contabilidad.index']);

        $this->actuar_como($solo_lectura);

        $this->completar_gasto($escenario['g1'])->assertStatus(403);

        $this->getJson('api/contabilidad/libro-iva/compras?mes=2030-06')->assertStatus(200);

        $this->volver_al_duenio();

        $this->assertSame(
            0,
            DB::table('accounting_vat_book_documents')->where('user_id', $this->usuario()->id)->count(),
            'El 403 no guardo ningun dato fiscal.'
        );

        $con_editar = $this->crear_empleado(['contabilidad.index', 'contabilidad.editar']);

        $this->actuar_como($con_editar);

        $this->completar_gasto($escenario['g1'])->assertStatus(200);

        $this->volver_al_duenio();

        $this->assertSame(
            1,
            DB::table('accounting_vat_book_documents')->where('user_id', $this->usuario()->id)->count(),
            'El empleado con editar guardo los datos en el dueño.'
        );
    }
}
