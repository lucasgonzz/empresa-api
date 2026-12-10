<?php

namespace Tests\Feature\FacturarATerceros;

use App\Models\AfipError;
use App\Models\AfipTicket;
use Tests\EmpresaTestCase;

/**
 * Misión facturar-a-terceros (CA9) — intento pendiente y botón Consultar con un tercero.
 *
 * ─── El riesgo ────────────────────────────────────────────────────────────────────────────────
 *
 * Una emisión a un tercero con respuesta incierta (error de red) deja un intento NUMERADO y sin resultado.
 * Después hay dos caminos que comparan el comprobante contra «el receptor de la venta»:
 *
 *  - el reintento (`MakeAfipTicket::emitir_con_candados()`), que concilia (consulta) en vez de emitir otra vez
 *    y compara el `cuit_cliente` del intento contra `get_doc_client($sale)`;
 *  - el botón Consultar (`AfipWsfeHelper::consultar_comprobante()` → `motivo_de_comprobante_ajeno()`), que
 *    rechaza como «de otro receptor» el comprobante cuyo `DocTipo/DocNro` no coincide con el de la venta.
 *
 * Con un tercero, «el receptor de la venta» ya no es Juan: sin cambios, Consultar rechazaría su PROPIO
 * comprobante como ajeno (riesgo R2 del plan). Lo que se exige (plan §2.3):
 *
 *  - El reintento SIN tercero sobre un intento pendiente a un tercero → 422 «La venta tiene un intento de factura
 *    pendiente con otro receptor. Consultá ese comprobante antes de emitir otro.» y no se emite ni se concilia.
 *  - El reintento CON el mismo tercero concilia (una consulta, ninguna emisión nueva, un solo ticket); lo mismo si
 *    el tercero se borró entre medio (el intento pendiente lo habilita).
 *  - Consultar adopta el CAE cuando ARCA informa el documento DEL TERCERO, y NO lo adopta cuando informa el de Juan
 *    (comprobante ajeno), aunque el tercero esté borrado.
 *
 * Patrón de `Facturacion/19_Seiscientos_...`: flujo real con un doble de SOAP que sólo reemplaza el WSFE.
 *
 * @group facturar-a-terceros
 * @group facturacion
 * @group afip
 */
class Intento_Pendiente_Y_Consulta_Test extends EmpresaTestCase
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
     * Deja un intento PENDIENTE a Empresa X: la emisión llega a ARCA pero la respuesta se pierde (error de red).
     *
     * @return array `juan`, `venta`, `tercero_id`, `ticket` (numerado, sin resultado ni CAE).
     */
    protected function intento_pendiente_a_empresa_x()
    {
        $juan = $this->fat_crear_juan();
        $tercero_id = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());
        $venta = $this->fat_crear_venta($juan->id);

        $this->fat_transporte->guiones_de_emision = [['fecae' => 'error_de_red']];

        $respuesta = $this->fat_facturar($venta, 1, $tercero_id);

        $this->assertSame(201, $respuesta->getStatusCode(), 'Cuerpo: '.$respuesta->getContent());
        $this->assertSame('pendiente_verificacion', $respuesta->json('estado'), 'Precondición: la respuesta incierta deja el intento pendiente.');

        $ticket = AfipTicket::where('sale_id', $venta->id)->firstOrFail();

        $this->assertNull($ticket->resultado, 'Precondición: sin resultado.');
        $this->assertSame(1, $this->fat_transporte->emisiones);

        return ['juan' => $juan, 'venta' => $venta, 'tercero_id' => $tercero_id, 'ticket' => $ticket];
    }

    /**
     * CA9 — Reintentar la misma venta SIN tercero mientras hay un intento pendiente a Empresa X: 422 con el
     * texto del plan; no se emite, no se concilia y no se crea otro ticket.
     *
     * @test
     */
    public function test_reintento_sin_tercero_rechazado()
    {
        $p = $this->intento_pendiente_a_empresa_x();

        $reintento = $this->fat_facturar($p['venta'], 1);

        $this->assertSame(422, $reintento->getStatusCode(), 'Cuerpo: '.$reintento->getContent());
        $this->assertSame('La venta tiene un intento de factura pendiente con otro receptor. Consultá ese comprobante antes de emitir otro.', $reintento->json('message'));
        $this->assertSame(1, $this->fat_transporte->emisiones, 'No se emite otra vez.');
        $this->assertSame(0, $this->fat_transporte->consultas, 'Ni siquiera se concilia: es otro receptor.');
        $this->assertSame(1, AfipTicket::withTrashed()->where('sale_id', $p['venta']->id)->count());
    }

    /**
     * CA9 — Reintentar CON Empresa X concilia: una consulta, ninguna emisión nueva y un solo ticket (el mismo).
     *
     * @test
     */
    public function test_reintento_con_tercero_concilia()
    {
        $p = $this->intento_pendiente_a_empresa_x();

        $reintento = $this->fat_facturar($p['venta'], 1, $p['tercero_id']);

        $this->assertSame(201, $reintento->getStatusCode(), 'Cuerpo: '.$reintento->getContent());
        $this->assertSame('pendiente_verificacion', $reintento->json('estado'), 'ARCA sigue sin informar el comprobante.');
        $this->assertSame(1, $this->fat_transporte->emisiones, 'Sólo se concilia: no se emite de nuevo.');
        $this->assertSame(1, $this->fat_transporte->consultas, 'Se consultó el comprobante pendiente una vez.');
        $this->assertSame(1, AfipTicket::withTrashed()->where('sale_id', $p['venta']->id)->count(), 'No se crea un segundo intento.');
        $this->assertSame($p['ticket']->id, (int) AfipTicket::where('sale_id', $p['venta']->id)->value('id'));
    }

    /**
     * CA9 — Con el tercero BORRADO entre medio, el reintento con ese mismo id igual concilia: el intento
     * pendiente es el que lo habilita (sin eso la venta quedaría trabada).
     *
     * @test
     */
    public function test_reintento_con_tercero_borrado_concilia()
    {
        $p = $this->intento_pendiente_a_empresa_x();

        $this->deleteJson('api/billing-third-parties/'.$p['tercero_id'])->assertStatus(200);

        $reintento = $this->fat_facturar($p['venta'], 1, $p['tercero_id']);

        $this->assertSame(201, $reintento->getStatusCode(), 'Cuerpo: '.$reintento->getContent());
        $this->assertSame(1, $this->fat_transporte->emisiones);
        $this->assertSame(1, $this->fat_transporte->consultas);
        $this->assertSame(1, AfipTicket::withTrashed()->where('sale_id', $p['venta']->id)->count());
    }

    /**
     * CA9 — Consultar adopta el comprobante cuando ARCA informa el documento del TERCERO (`DocTipo 80` /
     * `DocNro 30712345671`): el intento queda autorizado, con CAE y con la foto intacta.
     *
     * @test
     */
    public function test_consultar_adopta_con_doc_del_tercero()
    {
        $p = $this->intento_pendiente_a_empresa_x();

        $this->fat_transporte->guion_de_consulta = [
            'consulta' => 'con_cae',
            'importe'  => $this->fat_ultimo_precio,
            'doc_tipo' => 80,
            'doc_nro'  => $this->fat_cuit_empresa_x(),
        ];

        $this->getJson('api/afip-ticket/consultar-comprobante/'.$p['ticket']->id)->assertStatus(200);

        $ticket = AfipTicket::findOrFail($p['ticket']->id);

        $this->assertSame('A', $ticket->resultado, 'El comprobante del tercero es el esperado: se adopta.');
        $this->assertNotEmpty($ticket->cae);
        $this->assertSame('Empresa X SA', $ticket->receptor_name);
        $this->assertSame(0, AfipError::where('afip_ticket_id', $ticket->id)->where('code', 'Comprobante ajeno')->count());
    }

    /**
     * CA9 — Consultar NO adopta el comprobante cuando ARCA informa el documento de Juan (`DocTipo 96` /
     * `DocNro 30111222`): es de otro receptor. El ticket queda sin CAE y se registra el «Comprobante ajeno».
     *
     * @test
     */
    public function test_consultar_no_adopta_doc_de_juan()
    {
        $p = $this->intento_pendiente_a_empresa_x();

        $this->fat_transporte->guion_de_consulta = [
            'consulta' => 'con_cae',
            'importe'  => $this->fat_ultimo_precio,
            'doc_tipo' => 96,
            'doc_nro'  => '30111222',
        ];

        $this->getJson('api/afip-ticket/consultar-comprobante/'.$p['ticket']->id);

        $ticket = AfipTicket::findOrFail($p['ticket']->id);

        $this->assertEmpty($ticket->cae, 'El comprobante del cliente no es el del tercero: no se adopta.');
        $this->assertNull($ticket->resultado);
        $this->assertSame(1, AfipError::where('afip_ticket_id', $ticket->id)->where('code', 'Comprobante ajeno')->count());
    }

    /**
     * CA9 — Borrar a Empresa X entre medio NO impide Consultar: el comprobante con el documento del tercero se
     * adopta igual (la foto del ticket manda, no la tabla de terceros).
     *
     * @test
     */
    public function test_consultar_con_tercero_borrado()
    {
        $p = $this->intento_pendiente_a_empresa_x();

        $this->deleteJson('api/billing-third-parties/'.$p['tercero_id'])->assertStatus(200);

        $this->fat_transporte->guion_de_consulta = [
            'consulta' => 'con_cae',
            'importe'  => $this->fat_ultimo_precio,
            'doc_tipo' => 80,
            'doc_nro'  => $this->fat_cuit_empresa_x(),
        ];

        $this->getJson('api/afip-ticket/consultar-comprobante/'.$p['ticket']->id)->assertStatus(200);

        $ticket = AfipTicket::findOrFail($p['ticket']->id);

        $this->assertSame('A', $ticket->resultado);
        $this->assertNotEmpty($ticket->cae);
        $this->assertSame('Empresa X SA', $ticket->receptor_name);
    }
}
