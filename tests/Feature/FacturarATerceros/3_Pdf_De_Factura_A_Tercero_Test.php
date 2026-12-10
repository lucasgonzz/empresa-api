<?php

namespace Tests\Feature\FacturarATerceros;

use App\Http\Controllers\Helpers\Afip\InvoiceRecipientHelper;
use App\Http\Controllers\Pdf\Afip\AfipPdfHelper;
use App\Http\Controllers\Pdf\SaleAfipTicketPdf;
use App\Http\Controllers\Pdf\SaleTicketPdf;
use App\Http\Controllers\Pdf\Ticket\BloquesFiscalesDeTicket;
use App\Models\AfipTicket;
use App\Models\Sale;
use ReflectionMethod;
use Tests\EmpresaTestCase;

/**
 * Misión facturar-a-terceros (CA2 y CA7) — lo que imprime cada formato de la factura emitida a un tercero.
 *
 * ─── Qué se pide ──────────────────────────────────────────────────────────────────────────────
 *
 * «El PDF muestra a Empresa X como receptor» y «Editar o borrar el tercero de la lista no cambia el PDF de una
 * factura ya emitida». El receptor sale de la FOTO que guarda el ticket (`receptor_*`, `cuit_cliente`,
 * `iva_cliente`), nunca de `$sale->client` ni de la tabla de terceros. Contrato del plan §2.2 y §2.7:
 *
 *  - `InvoiceRecipientHelper::printable_client($afip_ticket, $sale)` devuelve, con tercero, un `Client` SIN
 *    guardar con nombre, domicilio, `cuit` (80/86) o `dni` (96) y condición IVA de la foto; sin tercero, el
 *    MISMO `$sale->client` de hoy.
 *  - `AfipPdfHelper::receptor_fiscal($pdf, $sale, $alto_minimo = null, $afip_ticket = null)` y
 *    `print_receptor_block($pdf, $sale, $alto_minimo = null, $afip_ticket = null)` suman el ticket como último
 *    parámetro opcional (las llamadas existentes siguen valiendo). Con ticket con tercero dibujan al tercero.
 *  - `SaleTicketPdf::clientInfo()` (80 mm), `BloquesFiscalesDeTicket::receptor()` (comandera) y
 *    `SaleAfipTicketPdf::printClientInfo()` (A4 viejo) dibujan al tercero cuando su ticket tiene foto.
 *
 * El 80 mm hoy no imprime el documento del receptor (sólo nombre, domicilio, teléfono e IVA): no se exige que lo
 * imprima, sí que NO aparezcan los datos de Juan.
 *
 * ─── Cómo se prueba ───────────────────────────────────────────────────────────────────────────
 *
 * Con espías de FPDF (patrón de `tests/Unit/Pdf/ReceptorFiscalDniSinCuitTest.php` y de
 * `DescuentosEnPrecios/14_...`): el PDF compilado va comprimido y no se puede leer, así que se captura el texto
 * que cada método manda a dibujar. Las clases anónimas se declaran ADENTRO de los métodos para no cargar `fpdf.php`
 * al levantar el archivo (ver `FacturarATercerosEscenarios`).
 *
 * Qué NO se prueba acá y por qué: `AfipPdfHelper::header()` (arma el bloque del emisor completo, con logo y
 * cajas, y no se puede espiar sin FPDF real) y la ruta `GET sale/pdf/{id}` (las clases de PDF terminan en
 * `Output(); exit;`, que mataría el proceso de phpunit). El bloque que `header()` delega en
 * `print_receptor_block()` sí está cubierto.
 *
 * @group facturar-a-terceros
 * @group pdf-estructura
 */
class Pdf_De_Factura_A_Tercero_Test extends EmpresaTestCase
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
     * Venta y ticket recargados con lo que los PDF leen (cliente con su condición IVA).
     *
     * @param  int $venta_id
     * @param  int $ticket_id
     * @return array `venta`, `ticket`.
     */
    protected function recargar($venta_id, $ticket_id)
    {
        return [
            'venta'  => Sale::with('client.iva_condition')->findOrFail($venta_id),
            'ticket' => AfipTicket::findOrFail($ticket_id),
        ];
    }

    /**
     * Texto que dibuja `AfipPdfHelper::receptor_fiscal()` (la puerta pública del bloque fijo `afip_receptor`).
     *
     * @param  \App\Models\Sale       $venta
     * @param  \App\Models\AfipTicket $ticket
     * @return string
     */
    protected function texto_de_receptor_fiscal($venta, $ticket)
    {
        $espia = new EspiaDeBloqueReceptorATerceros();

        AfipPdfHelper::receptor_fiscal($espia, $venta, null, $ticket);

        return $this->fat_texto_dibujado($espia->renglones);
    }

    /**
     * Texto que dibuja `AfipPdfHelper::print_receptor_block()` (el que usa `header()` de la factura A4).
     *
     * @param  \App\Models\Sale       $venta
     * @param  \App\Models\AfipTicket $ticket
     * @return string
     */
    protected function texto_de_print_receptor_block($venta, $ticket)
    {
        $espia = new EspiaDeBloqueReceptorATerceros();

        $metodo = new ReflectionMethod(AfipPdfHelper::class, 'print_receptor_block');
        $metodo->setAccessible(true);
        $metodo->invoke(null, $espia, $venta, null, $ticket);

        return $this->fat_texto_dibujado($espia->renglones);
    }

    /**
     * Texto que dibuja `SaleTicketPdf::clientInfo()` (ticket de 80 mm).
     *
     * @param  \App\Models\Sale       $venta
     * @param  \App\Models\AfipTicket $ticket
     * @return string
     */
    protected function texto_de_ticket_80mm($venta, $ticket)
    {
        $espia = new class($venta, $ticket) extends SaleTicketPdf {

            use RegistraTextoDePdf;

            public function __construct($venta, $ticket)
            {
                $this->sale = $venta;
                $this->afip_ticket = $ticket;
                $this->x_incial = 4;
                $this->cell_ancho = 72;
                $this->b = 0;
                $this->x = 0;
                $this->y = 0;
            }
        };

        $espia->clientInfo();

        return $this->fat_texto_dibujado($espia->textos);
    }

    /**
     * Texto que dibuja `BloquesFiscalesDeTicket::receptor()` (comandera): las piezas se aplanan a JSON.
     *
     * @param  \App\Models\Sale       $venta
     * @param  \App\Models\AfipTicket $ticket
     * @return string
     */
    protected function texto_de_comandera($venta, $ticket)
    {
        $bloque = new BloquesFiscalesDeTicket($venta, $ticket, null, 42);

        return json_encode($bloque->receptor(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Texto que dibuja `SaleAfipTicketPdf::printClientInfo()` (A4 viejo, ruta `sale/afip-ticket-a4-pdf/{id}`).
     *
     * @param  \App\Models\Sale       $venta
     * @param  \App\Models\AfipTicket $ticket
     * @return string
     */
    protected function texto_de_a4_viejo($venta, $ticket)
    {
        $espia = new class($venta, $ticket) extends SaleAfipTicketPdf {

            use RegistraTextoDePdf;

            public function __construct($venta, $ticket)
            {
                $this->sale = $venta;
                $this->afip_ticket = $ticket;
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

        return $this->fat_texto_dibujado($espia->textos);
    }

    /**
     * Asierta que el texto trae al tercero (Empresa X SA) y NADA de Juan (nombre, DNI ni domicilio).
     *
     * @param  string $texto
     * @param  array  $esperados Fragmentos que tienen que estar.
     * @param  string $formato   Nombre del formato (para el mensaje).
     * @return void
     */
    protected function assertDibujaAlTercero($texto, array $esperados, $formato)
    {
        foreach ($esperados as $fragmento) {
            $this->assertStringContainsString($fragmento, $texto, $formato.': tiene que dibujar «'.$fragmento.'». Dibujó: '.$texto);
        }

        foreach (['Juan', '30111222', 'Calle Falsa'] as $de_juan) {
            $this->assertStringNotContainsString($de_juan, $texto, $formato.': no puede dibujar «'.$de_juan.'» (es el cliente, no el receptor). Dibujó: '.$texto);
        }
    }

    /**
     * CA2 — El bloque del receptor de la factura A4 (por `receptor_fiscal` y por `print_receptor_block`, los dos
     * caminos que usan el diseño con cajas y `header()`) dibuja a Empresa X: razón social, CUIT, condición IVA y
     * domicilio de la foto; nada de Juan.
     *
     * @test
     */
    public function test_bloque_receptor_a4_dibuja_al_tercero()
    {
        $e = $this->fat_factura_a_empresa_x();
        $f = $this->recargar($e['venta']->id, $e['ticket']->id);

        $esperados = ['Empresa X SA', $this->fat_cuit_empresa_x(), 'Responsable inscripto', 'Av. Siempre Viva 742, Rosario'];

        $this->assertDibujaAlTercero($this->texto_de_receptor_fiscal($f['venta'], $f['ticket']), $esperados, 'A4 por receptor_fiscal');
        $this->assertDibujaAlTercero($this->texto_de_print_receptor_block($f['venta'], $f['ticket']), $esperados, 'A4 por print_receptor_block');
    }

    /**
     * CA2 — El ticket de 80 mm dibuja a Empresa X (razón social, domicilio y «IVA Responsable inscripto» de la
     * foto) y nada de Juan.
     *
     * @test
     */
    public function test_ticket_80mm_dibuja_al_tercero()
    {
        $e = $this->fat_factura_a_empresa_x();
        $f = $this->recargar($e['venta']->id, $e['ticket']->id);

        $this->assertDibujaAlTercero(
            $this->texto_de_ticket_80mm($f['venta'], $f['ticket']),
            ['Empresa X SA', 'Av. Siempre Viva 742, Rosario', 'Responsable inscripto'],
            'ticket 80 mm'
        );
    }

    /**
     * CA2 — El bloque `afip_receptor` de la comandera dibuja a Empresa X (nombre, CUIT, condición IVA y
     * domicilio) y nada de Juan.
     *
     * @test
     */
    public function test_comandera_dibuja_al_tercero()
    {
        $e = $this->fat_factura_a_empresa_x();
        $f = $this->recargar($e['venta']->id, $e['ticket']->id);

        $this->assertDibujaAlTercero(
            $this->texto_de_comandera($f['venta'], $f['ticket']),
            ['Empresa X SA', $this->fat_cuit_empresa_x(), 'Responsable inscripto', 'Av. Siempre Viva 742, Rosario'],
            'comandera'
        );
    }

    /**
     * CA2 — El A4 viejo (`SaleAfipTicketPdf::printClientInfo`) dibuja a Empresa X (CUIT, condición IVA, razón
     * social y domicilio) y nada de Juan.
     *
     * @test
     */
    public function test_a4_viejo_dibuja_al_tercero()
    {
        $e = $this->fat_factura_a_empresa_x();
        $f = $this->recargar($e['venta']->id, $e['ticket']->id);

        $this->assertDibujaAlTercero(
            $this->texto_de_a4_viejo($f['venta'], $f['ticket']),
            ['Empresa X SA', $this->fat_cuit_empresa_x(), 'Responsable inscripto', 'Av. Siempre Viva 742, Rosario'],
            'A4 viejo'
        );
    }

    /**
     * CA2 — El receptor imprimible de `InvoiceRecipientHelper` (la pieza que los PDF comparten): con tercero es un
     * `Client` sin guardar con los datos de la foto (CUIT en `cuit`, condición IVA con su nombre); sin tercero es
     * EL MISMO `$sale->client` de hoy. (Reemplaza al «responde 200» del plan: la ruta del PDF termina en `exit`.)
     *
     * @test
     */
    public function test_receptor_imprimible_viene_de_la_foto_del_ticket()
    {
        $e = $this->fat_factura_a_empresa_x();
        $f = $this->recargar($e['venta']->id, $e['ticket']->id);

        $imprimible = InvoiceRecipientHelper::printable_client($f['ticket'], $f['venta']);

        $this->assertFalse($imprimible->exists, 'Es un modelo en memoria: no se guarda ni pisa al cliente.');
        $this->assertSame('Empresa X SA', $imprimible->name);
        $this->assertSame('Av. Siempre Viva 742, Rosario', $imprimible->address);
        $this->assertSame($this->fat_cuit_empresa_x(), (string) $imprimible->cuit);
        $this->assertSame('Responsable inscripto', $imprimible->iva_condition->name);

        // Juan sigue siendo Juan en la base.
        $this->assertSame('Juan Perez', $f['venta']->client->name);
        $this->assertSame('30111222', (string) $f['venta']->client->dni);
    }

    /**
     * CA7 — Editar y después borrar el tercero NO cambia lo emitido: el ticket conserva la razón social y el
     * domicilio originales y los formatos A4 y 80 mm siguen dibujando los datos de la foto.
     *
     * @test
     */
    public function test_editar_y_borrar_no_cambia_lo_emitido()
    {
        $e = $this->fat_factura_a_empresa_x();

        $this->putJson('api/billing-third-parties/'.$e['tercero_id'], $this->fat_datos_empresa_x([
            'name'    => 'Empresa X SA (nueva)',
            'address' => 'Otro domicilio 999, Córdoba',
        ]))->assertStatus(200);
        $this->deleteJson('api/billing-third-parties/'.$e['tercero_id'])->assertStatus(200);

        $f = $this->recargar($e['venta']->id, $e['ticket']->id);

        $this->assertSame('Empresa X SA', $f['ticket']->receptor_name, 'La foto del ticket no cambia.');
        $this->assertSame('Av. Siempre Viva 742, Rosario', $f['ticket']->receptor_address);

        $esperados = ['Empresa X SA', 'Av. Siempre Viva 742, Rosario'];

        foreach ([
            'A4'     => $this->texto_de_receptor_fiscal($f['venta'], $f['ticket']),
            '80 mm'  => $this->texto_de_ticket_80mm($f['venta'], $f['ticket']),
        ] as $formato => $texto) {

            $this->assertDibujaAlTercero($texto, $esperados, $formato.' después de editar y borrar');
            $this->assertStringNotContainsString('(nueva)', $texto, $formato.': no puede mostrar el nombre editado.');
            $this->assertStringNotContainsString('Otro domicilio 999', $texto, $formato.': no puede mostrar el domicilio editado.');
        }
    }

    /**
     * No regresión (CA6) — Sin tercero, los cuatro formatos siguen dibujando al cliente de la venta (Juan, con su
     * DNI y su domicilio) aunque se les pase el ticket. Hoy pasa en verde y tiene que seguir así.
     *
     * @test
     */
    public function test_sin_tercero_los_formatos_siguen_dibujando_al_cliente()
    {
        $juan = $this->fat_crear_juan();
        $venta = $this->fat_crear_venta($juan->id);
        $ticket = $this->fat_facturar_ok($venta, 6);

        $f = $this->recargar($venta->id, $ticket->id);

        $textos = [
            'A4 receptor_fiscal'       => $this->texto_de_receptor_fiscal($f['venta'], $f['ticket']),
            'A4 print_receptor_block'  => $this->texto_de_print_receptor_block($f['venta'], $f['ticket']),
            'ticket 80 mm'             => $this->texto_de_ticket_80mm($f['venta'], $f['ticket']),
            'comandera'                => $this->texto_de_comandera($f['venta'], $f['ticket']),
            'A4 viejo'                 => $this->texto_de_a4_viejo($f['venta'], $f['ticket']),
        ];

        foreach ($textos as $formato => $texto) {
            $this->assertStringContainsString('Juan Perez', $texto, $formato.': dibuja al cliente. Dibujó: '.$texto);
            $this->assertStringNotContainsString('Empresa X', $texto, $formato);
        }

        $this->assertStringContainsString('30111222', $textos['A4 receptor_fiscal'], 'El A4 muestra el DNI de Juan (no tiene CUIT).');
    }
}
