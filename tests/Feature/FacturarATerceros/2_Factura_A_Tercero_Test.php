<?php

namespace Tests\Feature\FacturarATerceros;

use App\Models\AfipTicket;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión facturar-a-terceros (CA1, CA3 y CA8) — emitir la factura de una venta de Juan a nombre de un tercero.
 *
 * ─── Qué se pide ──────────────────────────────────────────────────────────────────────────────
 *
 * «En una venta del cliente Juan, "Facturar a terceros" → cargar "Empresa X SA, CUIT …, Responsable
 * inscripto" → sale factura A a Empresa X». Contrato del plan §2.3 y §2.6:
 *
 *  - `POST api/afip-ticket` acepta `billing_third_party_id` (opcional). Con un tercero válido el `$invoice`
 *    que viaja a ARCA lleva el documento y la condición IVA del TERCERO, y el ticket guarda la foto del
 *    receptor (`billing_third_party_id`, `receptor_doc_type`, `receptor_name`, `receptor_address`, más
 *    `cuit_cliente` e `iva_cliente`). El tercero queda con `last_used_at`.
 *  - La segunda venta del mismo cliente se factura «con un clic»: sólo con el id del tercero.
 *  - Las guardas (CA8) responden 422 con el texto literal del plan y NO llegan a ARCA (`emisiones === 0`).
 *    Los rechazos propios del tercero tienen que ir ANTES de las demás validaciones de `preparar()`
 *    (CUIT del cliente, CBU de la FCE, país de exportación): Juan no tiene CUIT ni país y el mensaje que se
 *    espera es el del tercero.
 *
 * Todo el flujo es el real (controlador, `FacturaDeVentaHelper`, `MakeAfipTicket`, `AfipWsfeHelper`); sólo el
 * transporte a ARCA es un doble (ver `FacturarATercerosEscenarios`). La homologación real es la corrida
 * manual del plan §9.
 *
 * @group facturar-a-terceros
 * @group facturacion
 * @group afip
 */
class Factura_A_Tercero_Test extends EmpresaTestCase
{
    use FacturarATercerosEscenarios;

    /**
     * Prepara el transporte simulado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->fat_preparar();
    }

    /**
     * Limpia lo que creó el test antes del rollback.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->fat_limpiar();

        parent::tearDown();
    }

    /**
     * Asierta un rechazo de la factura: 422, el texto literal y NINGUNA emisión a ARCA.
     *
     * @param  \Illuminate\Testing\TestResponse $respuesta
     * @param  string $mensaje
     * @return void
     */
    protected function assertRechazoSinArca($respuesta, $mensaje)
    {
        $this->assertSame(422, $respuesta->getStatusCode(), 'Cuerpo: '.$respuesta->getContent());
        $this->assertSame($mensaje, $respuesta->json('message'));
        $this->assertSame(0, $this->fat_transporte->emisiones, 'Un rechazo de las guardas no puede llegar a ARCA.');
    }

    /**
     * CA1 — Factura A (código 1) a Empresa X sobre una venta de Juan: 201 `emitida`; el `$invoice` lleva
     * `CbteTipo 1`, `DocTipo 80`, `DocNro 30712345671`, `CondicionIVAReceptorId 1` e `ImpTotal 12100`; el ticket
     * guarda la foto del receptor y `last_used_at` de Empresa X deja de ser null. Nada del cliente (Juan, su DNI
     * ni su condición Consumidor final) viaja a ARCA.
     *
     * @test
     */
    public function test_factura_a_a_empresa_x_manda_su_cuit_y_guarda_la_foto()
    {
        $e = $this->fat_factura_a_empresa_x();

        $this->assertSame(1, $this->fat_transporte->emisiones);

        $invoice = end($this->fat_transporte->invoices);
        $detalle = $invoice['FeCAEReq']['FeDetReq']['FECAEDetRequest'];

        $this->assertSame(1, (int) $invoice['FeCAEReq']['FeCabReq']['CbteTipo'], 'Factura A.');
        $this->assertSame(80, (int) $detalle['DocTipo'], 'Documento del tercero: CUIT.');
        $this->assertSame($this->fat_cuit_empresa_x(), (string) $detalle['DocNro'], 'El número es el CUIT de Empresa X, no el DNI de Juan.');
        $this->assertSame(1, (int) $detalle['CondicionIVAReceptorId'], 'Responsable inscripto.');
        $this->assertEquals(12100, $detalle['ImpTotal']);

        $ticket = AfipTicket::findOrFail($e['ticket']->id);

        $this->assertSame($e['tercero_id'], (int) $ticket->billing_third_party_id);
        $this->assertSame('80', (string) $ticket->receptor_doc_type);
        $this->assertSame('Empresa X SA', $ticket->receptor_name);
        $this->assertSame('Av. Siempre Viva 742, Rosario', $ticket->receptor_address);
        $this->assertSame('Responsable inscripto', $ticket->iva_cliente);
        $this->assertSame($this->fat_cuit_empresa_x(), (string) $ticket->cuit_cliente);

        $this->assertNotNull($this->fat_fila_de_tercero($e['tercero_id'])->last_used_at, 'Empresa X queda como el último tercero usado.');
    }

    /**
     * CA1 — Sin tercero, la misma venta de Juan con Factura A sigue rechazada con el texto de hoy (Juan tiene
     * sólo DNI): es la guarda de no regresión de «Factura A necesita CUIT». Hoy pasa en verde y tiene que seguir
     * así.
     *
     * @test
     */
    public function test_sin_tercero_la_factura_a_a_juan_dni_sigue_rechazada()
    {
        $juan = $this->fat_crear_juan();
        $venta = $this->fat_crear_venta($juan->id);

        $respuesta = $this->fat_facturar($venta, 1);

        $this->assertRechazoSinArca($respuesta, 'Este tipo de comprobante necesita un cliente con CUIT válido. Revisá el cliente o elegí el tipo que corresponda.');
    }

    /**
     * Encargo 4 — El tercero define también el documento cuando no es un CUIT: Factura B a un tercero con DNI
     * manda `DocTipo 96` y su DNI, con condición IVA Consumidor final (id 5); no viaja el DNI de Juan.
     *
     * @test
     */
    public function test_factura_b_a_un_tercero_con_dni_manda_su_dni()
    {
        $juan = $this->fat_crear_juan();
        $tercero_id = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x([
            'doc_type'         => 96,
            'doc_number'       => '27333444',
            'name'             => 'Maria Gomez',
            'iva_condition_id' => $this->fat_condicion('Consumidor final')->id,
            'address'          => 'Mitre 55, Rosario',
        ]));
        $venta = $this->fat_crear_venta($juan->id);

        $ticket = $this->fat_facturar_ok($venta, 6, $tercero_id);

        $detalle = $this->fat_detalle_enviado();

        $this->assertSame(96, (int) $detalle['DocTipo']);
        $this->assertSame('27333444', (string) $detalle['DocNro']);
        $this->assertSame(5, (int) $detalle['CondicionIVAReceptorId']);

        $ticket = AfipTicket::findOrFail($ticket->id);
        $this->assertSame('96', (string) $ticket->receptor_doc_type);
        $this->assertSame('Maria Gomez', $ticket->receptor_name);
    }

    /**
     * CA3 — La próxima venta de Juan se factura «con un clic»: la lista de terceros ofrece a Empresa X primero
     * (el último usado) y la segunda venta, facturada SÓLO con `billing_third_party_id`, sale con la misma foto
     * y el mismo `DocNro`.
     *
     * @test
     */
    public function test_segunda_venta_con_un_clic()
    {
        $e = $this->fat_factura_a_empresa_x();

        // Otro tercero cargado DESPUÉS (más nuevo, pero nunca usado): Empresa X tiene que seguir primera.
        $id_y = $this->fat_crear_tercero($e['juan']->id, $this->fat_datos_empresa_y());

        $lista = $this->getJson('api/client/'.$e['juan']->id.'/billing-third-parties')->assertStatus(200)->json('models');

        $this->assertSame([$e['tercero_id'], $id_y], array_map('intval', array_column($lista, 'id')), 'Empresa X (usado) antes que Empresa Y (nunca usado).');

        $segunda_venta = $this->fat_crear_venta($e['juan']->id);
        $segundo_ticket = $this->fat_facturar_ok($segunda_venta, 1, $e['tercero_id']);

        $detalle = $this->fat_detalle_enviado();

        $this->assertSame(2, $this->fat_transporte->emisiones);
        $this->assertSame($this->fat_cuit_empresa_x(), (string) $detalle['DocNro']);
        $this->assertSame(1, (int) $detalle['CondicionIVAReceptorId']);
        $this->assertSame($e['tercero_id'], (int) $segundo_ticket->billing_third_party_id);
        $this->assertSame('Empresa X SA', $segundo_ticket->receptor_name);
        $this->assertSame('Av. Siempre Viva 742, Rosario', $segundo_ticket->receptor_address);
    }

    /**
     * CA8 — Venta SIN cliente + tercero (de cualquier cliente): 422 «la venta tiene que tener un cliente».
     *
     * @test
     */
    public function test_guardas_venta_sin_cliente_con_tercero()
    {
        $juan = $this->fat_crear_juan();
        $tercero_id = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());
        $venta_sin_cliente = $this->fat_crear_venta(null);

        $respuesta = $this->fat_facturar($venta_sin_cliente, 6, $tercero_id);

        $this->assertRechazoSinArca($respuesta, 'Para facturar a un tercero la venta tiene que tener un cliente.');
    }

    /**
     * CA8 — Tercero que pertenece a OTRO cliente del mismo comercio: 422 «no existe o no pertenece al cliente».
     *
     * @test
     */
    public function test_guardas_tercero_de_otro_cliente()
    {
        $juan = $this->fat_crear_juan();
        $otro = $this->fat_crear_cliente(['name' => 'Otro cliente del mismo comercio']);
        $tercero_del_otro = $this->fat_crear_tercero($otro->id, $this->fat_datos_empresa_x());
        $venta = $this->fat_crear_venta($juan->id);

        $respuesta = $this->fat_facturar($venta, 6, $tercero_del_otro);

        $this->assertRechazoSinArca($respuesta, 'El tercero no existe o no pertenece al cliente de esta venta.');
    }

    /**
     * CA8 — Tercero de OTRO comercio (misma tabla, otro `user_id`) colgado del cliente de la venta: el mismo 422.
     *
     * @test
     */
    public function test_guardas_tercero_de_otro_comercio()
    {
        $juan = $this->fat_crear_juan();

        $id_ajeno = (int) DB::table('billing_third_parties')->insertGetId([
            'user_id'          => $this->fat_otro_comercio_id(),
            'client_id'        => $juan->id,
            'doc_type'         => 80,
            'doc_number'       => $this->fat_cuit_empresa_x(),
            'name'             => 'Tercero de otro comercio',
            'iva_condition_id' => $this->fat_condicion('Responsable inscripto')->id,
            'created_at'       => date('Y-m-d H:i:s'),
            'updated_at'       => date('Y-m-d H:i:s'),
        ]);
        $venta = $this->fat_crear_venta($juan->id);

        $respuesta = $this->fat_facturar($venta, 6, $id_ajeno);

        $this->assertRechazoSinArca($respuesta, 'El tercero no existe o no pertenece al cliente de esta venta.');
    }

    /**
     * CA8 — Id de tercero inexistente: el mismo 422.
     *
     * @test
     */
    public function test_guardas_tercero_inexistente()
    {
        $juan = $this->fat_crear_juan();
        $venta = $this->fat_crear_venta($juan->id);

        $respuesta = $this->fat_facturar($venta, 6, 99999999);

        $this->assertRechazoSinArca($respuesta, 'El tercero no existe o no pertenece al cliente de esta venta.');
    }

    /**
     * CA8 — Tercero borrado (y sin ningún intento pendiente de la venta que lo use): el mismo 422.
     *
     * @test
     */
    public function test_guardas_tercero_borrado_sin_intento_pendiente()
    {
        $juan = $this->fat_crear_juan();
        $tercero_id = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());
        $this->deleteJson('api/billing-third-parties/'.$tercero_id)->assertStatus(200);
        $venta = $this->fat_crear_venta($juan->id);

        $respuesta = $this->fat_facturar($venta, 6, $tercero_id);

        $this->assertRechazoSinArca($respuesta, 'El tercero no existe o no pertenece al cliente de esta venta.');
    }

    /**
     * CA8 — Factura de exportación (código 19) con tercero: 422 propio. El rechazo del tercero va antes de las
     * demás validaciones de la exportación (Juan no tiene país ni CUIT).
     *
     * @test
     */
    public function test_guardas_exportacion_con_tercero()
    {
        $juan = $this->fat_crear_juan();
        $tercero_id = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());
        $venta = $this->fat_crear_venta($juan->id);

        $respuesta = $this->fat_facturar($venta, 19, $tercero_id);

        $this->assertRechazoSinArca($respuesta, 'La factura de exportación no se puede emitir a un tercero.');
    }

    /**
     * CA8 — Factura de crédito electrónica (código 201) con tercero: 422 propio, antes de pedir el CBU del
     * emisor o el CUIT del cliente.
     *
     * @test
     */
    public function test_guardas_fce_con_tercero()
    {
        $juan = $this->fat_crear_juan();
        $tercero_id = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());
        $venta = $this->fat_crear_venta($juan->id);

        $respuesta = $this->fat_facturar($venta, 201, $tercero_id);

        $this->assertRechazoSinArca($respuesta, 'La factura de crédito electrónica no se puede emitir a un tercero.');
    }

    /**
     * CA8 — Factura A a un tercero con DNI: 422 «necesita un receptor con CUIT válido» (la regla de hoy, pero
     * evaluada con el documento del tercero y con el texto que habla del tercero).
     *
     * @test
     */
    public function test_guardas_factura_a_con_tercero_dni()
    {
        $juan = $this->fat_crear_juan();
        $tercero_id = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x([
            'doc_type'         => 96,
            'doc_number'       => '27333444',
            'name'             => 'Maria Gomez',
            'iva_condition_id' => $this->fat_condicion('Consumidor final')->id,
        ]));
        $venta = $this->fat_crear_venta($juan->id);

        $respuesta = $this->fat_facturar($venta, 1, $tercero_id);

        $this->assertRechazoSinArca($respuesta, 'Este tipo de comprobante necesita un receptor con CUIT válido. Revisá el tercero o elegí el tipo que corresponda.');
    }
}
