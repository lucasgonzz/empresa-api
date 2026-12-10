<?php

namespace Tests\Feature\FacturarATerceros;

use App\Models\AfipTicket;
use App\Models\CurrentAcount;
use Tests\EmpresaTestCase;

/**
 * Misión facturar-a-terceros (CA5) — la nota de crédito de una factura emitida a un tercero sale AL MISMO tercero.
 *
 * ─── Qué se pide ──────────────────────────────────────────────────────────────────────────────
 *
 * «Una nota de crédito de una factura emitida a un tercero sale al mismo tercero (ARCA lo exige).» El receptor
 * de la NC sale de la FOTO de la factura que se anula (plan §2.5), no del cliente de la venta ni de la tabla de
 * terceros (que pudo editarse o borrarse):
 *
 *  - `$invoice` de la NC: `CbteTipo 3` (la NC de la Factura A), `DocTipo 80`, `DocNro` = CUIT de Empresa X,
 *    `CondicionIVAReceptorId 1` y `CbtesAsoc[0]` con el tipo y el número de la factura.
 *  - El ticket de la NC copia la foto (`billing_third_party_id`, `receptor_doc_type`, `receptor_name`,
 *    `receptor_address`, `cuit_cliente`, `iva_cliente`) para que el PDF de la NC, el libro IVA y la reimpresión
 *    muestren al tercero.
 *  - Los dos caminos reales pasan por `AfipNotaCreditoHelper`: `POST api/nota-credito/{id}/facturar` (NC ya
 *    guardada) y `POST api/devoluciones` con `facturar_nota_credito` (devolución facturada en el acto).
 *
 * ─── Cómo se prueba ───────────────────────────────────────────────────────────────────────────
 *
 * `interno()` crea WSAA y WSFE adentro: no hay forma de capturar el `$invoice` sin tocar producción. El plan
 * (§2.5) fija el punto de inyección: el método protegido `wsfe_para_nota_de_credito($cuit_negocio)`, que
 * devuelve el WSFE. Estos tests enlazan en el contenedor una subclase (`EmisorDeNcAlTercero`) que sólo
 * redefine ese método con un doble. Si el método no existe, `fat_enlazar_nota_de_credito()` hace fallar el
 * test ANTES de emitir (sin él la NC saldría a ARCA real).
 *
 * El PDF de la NC (`AfipTicketPdf`) hace `require` pelado de `fpdf.php`: no puede convivir con otra clase de PDF
 * en el mismo proceso, por eso ese test corre en un proceso aparte.
 *
 * @group facturar-a-terceros
 * @group facturacion
 * @group afip
 */
class Nota_De_Credito_Al_Tercero_Test extends EmpresaTestCase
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
     * Asierta que el `$invoice` de la NC lleva a Empresa X como receptor y asocia la factura.
     *
     * @param  array                  $detalle `FECAEDetRequest` de la NC.
     * @param  \App\Models\AfipTicket $factura La factura que se anula.
     * @return void
     */
    protected function assertNcDeEmpresaX(array $detalle, AfipTicket $factura)
    {
        $invoice = end(EmisorDeNcAlTercero::$invoices);

        $this->assertSame(3, (int) $invoice['FeCAEReq']['FeCabReq']['CbteTipo'], 'Nota de crédito A.');
        $this->assertSame(80, (int) $detalle['DocTipo']);
        $this->assertSame($this->fat_cuit_empresa_x(), (string) $detalle['DocNro'], 'La NC sale al CUIT de Empresa X, no al DNI de Juan.');
        $this->assertSame(1, (int) $detalle['CondicionIVAReceptorId']);
        $this->assertSame((int) $factura->cbte_numero, (int) $detalle['CbtesAsoc'][0]['Nro'], 'Asocia la factura emitida a Empresa X.');
        $this->assertSame(1, (int) $detalle['CbtesAsoc'][0]['Tipo']);
    }

    /**
     * Asierta que el ticket de la NC copió la foto del receptor de la factura.
     *
     * @param  int $nota_credito_id
     * @param  int $tercero_id
     * @return \App\Models\AfipTicket El ticket de la NC.
     */
    protected function assertTicketDeNcConLaFoto($nota_credito_id, $tercero_id)
    {
        $ticket_nc = AfipTicket::where('nota_credito_id', $nota_credito_id)->firstOrFail();

        $this->assertNotEmpty($ticket_nc->cae, 'Precondición: la NC salió autorizada.');
        $this->assertSame($tercero_id, (int) $ticket_nc->billing_third_party_id);
        $this->assertSame('80', (string) $ticket_nc->receptor_doc_type);
        $this->assertSame('Empresa X SA', $ticket_nc->receptor_name);
        $this->assertSame('Av. Siempre Viva 742, Rosario', $ticket_nc->receptor_address);
        $this->assertSame('Responsable inscripto', $ticket_nc->iva_cliente);
        $this->assertSame($this->fat_cuit_empresa_x(), (string) $ticket_nc->cuit_cliente);

        return $ticket_nc;
    }

    /**
     * CA5 (a) — Una NC ya guardada sin facturar se factura con `POST api/nota-credito/{id}/facturar`: sale a
     * Empresa X (CbteTipo 3, DocTipo 80, su CUIT, condición RI, factura asociada) y el ticket de la NC copia la foto.
     *
     * @test
     */
    public function test_facturar_nc_existente_sale_a_empresa_x()
    {
        $e = $this->fat_factura_a_empresa_x();

        $this->fat_devolver_la_venta($e['venta'])->assertStatus(201);
        $nota = $this->fat_nota_de_credito_de($e['venta']);

        $this->fat_enlazar_nota_de_credito();

        $respuesta = $this->postJson('api/nota-credito/'.$nota->id.'/facturar', []);

        $this->assertSame(200, $respuesta->getStatusCode(), 'Cuerpo: '.$respuesta->getContent());

        $this->assertNcDeEmpresaX($this->fat_detalle_de_la_nota_de_credito(), $e['ticket']);
        $this->assertTicketDeNcConLaFoto($nota->id, $e['tercero_id']);
    }

    /**
     * CA5 (b) — La devolución facturada en el acto (`POST api/devoluciones` con `facturar_nota_credito` = id de
     * la factura) sale a Empresa X, con la misma foto en el ticket de la NC.
     *
     * @test
     */
    public function test_devolucion_facturada_sale_a_empresa_x()
    {
        $e = $this->fat_factura_a_empresa_x();

        $this->fat_enlazar_nota_de_credito();

        $respuesta = $this->fat_devolver_la_venta($e['venta'], $e['ticket']);

        $this->assertSame(201, $respuesta->getStatusCode(), 'Cuerpo: '.$respuesta->getContent());

        $nota = $this->fat_nota_de_credito_de($e['venta']);

        $this->assertNcDeEmpresaX($this->fat_detalle_de_la_nota_de_credito(), $e['ticket']);
        $this->assertTicketDeNcConLaFoto($nota->id, $e['tercero_id']);
    }

    /**
     * CA5 — Si Empresa X se editó o se borró antes de la NC, manda la FOTO de la factura: la NC sale al mismo
     * CUIT y con el mismo nombre y domicilio originales.
     *
     * @test
     */
    public function test_nc_usa_la_foto_aunque_el_tercero_se_edite_o_borre()
    {
        $e = $this->fat_factura_a_empresa_x();

        $this->putJson('api/billing-third-parties/'.$e['tercero_id'], $this->fat_datos_empresa_x([
            'doc_number' => $this->fat_cuit_empresa_y(),
            'name'       => 'Empresa X SA (nueva)',
            'address'    => 'Otro domicilio 999, Córdoba',
        ]))->assertStatus(200);
        $this->deleteJson('api/billing-third-parties/'.$e['tercero_id'])->assertStatus(200);

        $this->fat_devolver_la_venta($e['venta'])->assertStatus(201);
        $nota = $this->fat_nota_de_credito_de($e['venta']);

        $this->fat_enlazar_nota_de_credito();

        $this->postJson('api/nota-credito/'.$nota->id.'/facturar', [])->assertStatus(200);

        $this->assertNcDeEmpresaX($this->fat_detalle_de_la_nota_de_credito(), $e['ticket']);

        $ticket_nc = $this->assertTicketDeNcConLaFoto($nota->id, $e['tercero_id']);
        $this->assertStringNotContainsString('(nueva)', (string) $ticket_nc->receptor_name);
    }

    /**
     * CA5 — El PDF de la NC (`AfipTicketPdf::printClientInfo`) dibuja a Empresa X (documento, condición IVA,
     * razón social y domicilio de la foto) y no a Juan. Corre en un proceso aparte: `AfipTicketPdf` hace `require`
     * pelado de `fpdf.php` y no puede convivir con las demás clases de PDF.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @test
     */
    public function test_pdf_de_la_nc_muestra_al_tercero()
    {
        // Primero la clase del PDF de la NC: así el `require` pelado de fpdf.php corre antes que cualquier otro.
        $this->assertTrue(class_exists(\App\Http\Controllers\Pdf\AfipTicketPdf::class), 'Precondición: se carga la clase del PDF de la NC.');

        $e = $this->fat_factura_a_empresa_x();

        $this->fat_devolver_la_venta($e['venta'])->assertStatus(201);
        $nota = $this->fat_nota_de_credito_de($e['venta']);

        $this->fat_enlazar_nota_de_credito();

        $this->postJson('api/nota-credito/'.$nota->id.'/facturar', [])->assertStatus(200);

        $nota = CurrentAcount::with(['afip_ticket', 'client'])->findOrFail($nota->id);

        $this->assertNotNull($nota->afip_ticket, 'Precondición: la NC tiene su comprobante.');
        $this->assertSame('Juan Perez', $nota->client->name, 'Precondición: el cliente de la NC es Juan.');

        $espia = new class($nota) extends \App\Http\Controllers\Pdf\AfipTicketPdf {

            use RegistraTextoDePdf;

            public function __construct($nota)
            {
                $this->model = $nota;
                $this->x = 0;
                $this->y = 0;
            }

            public function getPaymentMethod()
            {
                return 'Contado';
            }

            public function printClientLines()
            {
            }
        };

        $espia->printClientInfo();

        $texto = $this->fat_texto_dibujado($espia->textos);

        foreach (['Empresa X SA', $this->fat_cuit_empresa_x(), 'Responsable inscripto', 'Av. Siempre Viva 742, Rosario'] as $esperado) {
            $this->assertStringContainsString($esperado, $texto, 'El PDF de la NC tiene que dibujar «'.$esperado.'». Dibujó: '.$texto);
        }

        foreach (['Juan', '30111222', 'Calle Falsa'] as $de_juan) {
            $this->assertStringNotContainsString($de_juan, $texto, 'El PDF de la NC no puede dibujar «'.$de_juan.'». Dibujó: '.$texto);
        }
    }

    /**
     * No regresión (CA6) — La NC de una factura emitida SIN tercero sigue saliendo al cliente de la venta
     * (Factura B a Juan → NC B: DocTipo 96, su DNI, condición Consumidor final) y su ticket no lleva foto de
     * tercero (las cuatro columnas nuevas, NULL).
     *
     * @test
     */
    public function test_nota_de_credito_sin_tercero_sale_al_cliente()
    {
        $juan = $this->fat_crear_juan();
        $venta = $this->fat_crear_venta($juan->id);
        $factura = $this->fat_facturar_ok($venta, 6);

        $this->fat_devolver_la_venta($venta)->assertStatus(201);
        $nota = $this->fat_nota_de_credito_de($venta);

        $this->fat_enlazar_nota_de_credito();

        $this->postJson('api/nota-credito/'.$nota->id.'/facturar', [])->assertStatus(200);

        $invoice = end(EmisorDeNcAlTercero::$invoices);
        $detalle = $this->fat_detalle_de_la_nota_de_credito();

        $this->assertSame(8, (int) $invoice['FeCAEReq']['FeCabReq']['CbteTipo'], 'Nota de crédito B.');
        $this->assertSame(96, (int) $detalle['DocTipo']);
        $this->assertSame('30111222', (string) $detalle['DocNro']);
        $this->assertSame(5, (int) $detalle['CondicionIVAReceptorId']);
        $this->assertSame((int) $factura->cbte_numero, (int) $detalle['CbtesAsoc'][0]['Nro']);

        $ticket_nc = AfipTicket::where('nota_credito_id', $nota->id)->firstOrFail();

        foreach (['billing_third_party_id', 'receptor_doc_type', 'receptor_name', 'receptor_address'] as $columna) {
            $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('afip_tickets', $columna), 'Falta la columna afip_tickets.'.$columna);
            $this->assertNull($ticket_nc->{$columna}, 'Sin tercero la NC no guarda foto: '.$columna.' queda NULL.');
        }
    }
}
