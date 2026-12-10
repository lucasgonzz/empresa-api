<?php

namespace Tests\Feature\FacturarATerceros;

use App\Http\Controllers\AfipController;
use App\Http\Controllers\Helpers\contabilidad\ContabilidadRepository;
use App\Http\Controllers\Helpers\contabilidad\libros\VatSalesBookHelper;
use App\Models\IvaCondition;
use Carbon\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\EmpresaTestCase;

/**
 * Misión facturar-a-terceros (CA10) — los libros IVA muestran al receptor real del comprobante.
 *
 * ─── Qué se pide ──────────────────────────────────────────────────────────────────────────────
 *
 * Decisión P2 del plan: el libro IVA es fiscal; si siguiera mostrando a Juan, el TXT declararía un DNI que no
 * coincide con lo que ARCA autorizó. Con la factura a Empresa X (CA1) y su NC (CA5) en el mes, cada salida lee
 * la FOTO del ticket (`receptor_*`, `cuit_cliente`, `iva_cliente`) y no el cliente de la venta:
 *
 *  - TXT del régimen de información (`GET afip-txt/{mes}/{mes}`, `AfipController::exportVentas`): `codigo_doc` 80,
 *    número = CUIT de Empresa X rellenado a 20 y denominación «Empresa X SA» (30 posiciones).
 *  - Libro IVA ventas en PDF (`AfipController::comprobantes_del_libro_iva_ventas`): fila con `cliente` «Empresa X
 *    SA», `cuit` del tercero y la condición IVA del tercero.
 *  - Libro IVA ventas de Contabilidad (`VatSalesBookHelper::rows`, lo que sirve `GET api/contabilidad/libro-iva/ventas`):
 *    `doc_tipo` 80, `doc_numero` y `denominacion` del tercero.
 *  - Posición fiscal (`ContabilidadRepository::iva_debito_filas` e `iva_notas_credito_filas`): `cliente` «Empresa X SA».
 *
 * Una factura SIN tercero del mismo período sigue saliendo con Juan y su DNI (no regresión). Hoy pasa en verde.
 *
 * Los comprobantes se emiten por el flujo real (factura por `POST api/afip-ticket`, NC por `POST
 * api/nota-credito/{id}/facturar`) con los dobles de WSFE; el período es el mes en curso.
 *
 * @group facturar-a-terceros
 * @group iva
 */
class Libros_Iva_Con_Tercero_Test extends EmpresaTestCase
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
     * El escenario del período: Factura A a Empresa X, su NC y, aparte, una Factura B de otra venta de Juan SIN
     * tercero.
     *
     * @return array `juan`, `venta`, `tercero_id`, `factura_x`, `nota_credito` (movimiento), `ticket_nc`,
     *               `factura_juan`.
     */
    protected function escenario_del_periodo()
    {
        $e = $this->fat_factura_a_empresa_x();

        $this->fat_devolver_la_venta($e['venta'])->assertStatus(201);
        $nota = $this->fat_nota_de_credito_de($e['venta']);

        $this->fat_enlazar_nota_de_credito();
        $this->postJson('api/nota-credito/'.$nota->id.'/facturar', [])->assertStatus(200);

        $ticket_nc = \App\Models\AfipTicket::where('nota_credito_id', $nota->id)->firstOrFail();

        $venta_de_juan = $this->fat_crear_venta($e['juan']->id);
        $factura_juan = $this->fat_facturar_ok($venta_de_juan, 6);

        return [
            'juan'         => $e['juan'],
            'venta'        => $e['venta'],
            'tercero_id'   => $e['tercero_id'],
            'factura_x'    => $e['ticket'],
            'nota_credito' => $nota,
            'ticket_nc'    => $ticket_nc,
            'factura_juan' => $factura_juan,
        ];
    }

    /**
     * Mes en curso como `AAAA-MM`.
     *
     * @return string
     */
    protected function mes()
    {
        return date('Y-m');
    }

    /**
     * Renglón del TXT de comprobantes de un tipo y número, o null. Posiciones del diseño de ARCA: tipo 9-11,
     * número 17-36.
     *
     * @param  array  $renglones
     * @param  string $tipo   3 dígitos (`001`, `003`, `006`).
     * @param  int    $numero Número de comprobante.
     * @return string|null
     */
    protected function renglon_del_txt(array $renglones, $tipo, $numero)
    {
        foreach ($renglones as $renglon) {
            if (substr($renglon, 8, 3) === $tipo && (int) substr($renglon, 16, 20) === (int) $numero) {
                return $renglon;
            }
        }

        return null;
    }

    /**
     * CA10 — TXT del régimen de información: la factura y la NC a Empresa X salen con documento `80`, su CUIT
     * rellenado a 20 y su razón social; la factura de Juan sin tercero sigue con documento `96` y su DNI.
     *
     * @test
     */
    public function test_txt()
    {
        $e = $this->escenario_del_periodo();

        $respuesta = $this->get('afip-txt/'.$this->mes().'/'.$this->mes());

        $respuesta->assertStatus(200);
        $this->assertInstanceOf(BinaryFileResponse::class, $respuesta->baseResponse, 'El TXT se descarga como archivo.');

        $contenido = file_get_contents($respuesta->baseResponse->getFile()->getPathname());
        $renglones = array_values(array_filter(explode("\r\n", $contenido), function ($renglon) {
            return $renglon !== '';
        }));

        $cuit_de_x = str_pad($this->fat_cuit_empresa_x(), 20, '0', STR_PAD_LEFT);

        foreach ([['001', $e['factura_x']->cbte_numero, 'factura A'], ['003', $e['ticket_nc']->cbte_numero, 'nota de crédito A']] as $caso) {

            $renglon = $this->renglon_del_txt($renglones, $caso[0], $caso[1]);

            $this->assertNotNull($renglon, 'El TXT trae la '.$caso[2].' a Empresa X.');
            $this->assertSame('80', substr($renglon, 56, 2), $caso[2].': documento del comprador = CUIT.');
            $this->assertSame($cuit_de_x, substr($renglon, 58, 20), $caso[2].': número de documento = CUIT de Empresa X.');
            $this->assertSame('EMPRESA X SA', strtoupper(trim(substr($renglon, 78, 30))), $caso[2].': denominación del comprador.');
            $this->assertStringNotContainsString('Juan', $renglon);
            $this->assertStringNotContainsString('30111222', $renglon);
        }

        $de_juan = $this->renglon_del_txt($renglones, '006', $e['factura_juan']->cbte_numero);

        $this->assertNotNull($de_juan, 'El TXT trae la factura B de Juan sin tercero.');
        $this->assertSame('96', substr($de_juan, 56, 2));
        $this->assertSame(str_pad('30111222', 20, '0', STR_PAD_LEFT), substr($de_juan, 58, 20));
        $this->assertSame('JUAN PEREZ', strtoupper(trim(substr($de_juan, 78, 30))));
    }

    /**
     * CA10 — Libro IVA ventas en PDF: las filas de la factura y la NC a Empresa X traen su razón social, su CUIT
     * y su condición IVA (la del tercero, no la «Consumidor final» de Juan).
     *
     * @test
     */
    public function test_libro_iva_pdf()
    {
        $e = $this->escenario_del_periodo();

        $inicio = Carbon::now()->startOfMonth();
        $fin = Carbon::now()->endOfMonth();

        $filas = (new AfipController())->comprobantes_del_libro_iva_ventas($inicio, $fin);

        $del_tercero = array_values(array_filter($filas, function ($fila) {
            return (string) $fila['cuit'] === $this->fat_cuit_empresa_x();
        }));

        $this->assertCount(2, $del_tercero, 'La factura y la NC a Empresa X salen con el CUIT del tercero.');

        $slug_ri = IvaCondition::where('name', 'Responsable inscripto')->value('slug');

        foreach ($del_tercero as $fila) {
            $this->assertSame('Empresa X SA', $fila['cliente']);
            $this->assertContains($fila['iva'], [$slug_ri, 'Responsable inscripto'], 'La condición IVA es la del tercero.');
        }

        $de_juan = array_values(array_filter($filas, function ($fila) {
            return (string) $fila['cuit'] === '30111222';
        }));

        $this->assertCount(1, $de_juan, 'La factura sin tercero sigue saliendo con el DNI de Juan.');
        $this->assertSame('Juan Perez', $de_juan[0]['cliente']);
    }

    /**
     * CA10 — Libro IVA ventas de Contabilidad (`VatSalesBookHelper::rows`): la factura y la NC a Empresa X traen
     * `doc_tipo` 80, el CUIT en `doc_numero` y la razón social en `denominacion`; la de Juan, el DNI (96) y «Juan
     * Perez».
     *
     * @test
     */
    public function test_libro_iva_contabilidad()
    {
        $e = $this->escenario_del_periodo();

        list($desde, $hasta) = VatSalesBookHelper::month_range($this->mes());

        $filas = VatSalesBookHelper::rows($this->fat_user_id(), $desde, $hasta);

        $por_ticket = [];
        foreach ($filas as $fila) {
            $por_ticket[(int) $fila['source_id']] = $fila;
        }

        foreach ([$e['factura_x']->id, $e['ticket_nc']->id] as $ticket_id) {
            $this->assertArrayHasKey($ticket_id, $por_ticket, 'El libro trae el comprobante '.$ticket_id.'.');
            $this->assertSame(80, $por_ticket[$ticket_id]['doc_tipo']);
            $this->assertSame($this->fat_cuit_empresa_x(), $por_ticket[$ticket_id]['doc_numero']);
            $this->assertSame('Empresa X SA', $por_ticket[$ticket_id]['denominacion']);
        }

        $this->assertTrue($por_ticket[$e['ticket_nc']->id]['es_nota_de_credito']);

        $this->assertArrayHasKey($e['factura_juan']->id, $por_ticket);
        $this->assertSame(96, $por_ticket[$e['factura_juan']->id]['doc_tipo']);
        $this->assertSame('30111222', $por_ticket[$e['factura_juan']->id]['doc_numero']);
        $this->assertSame('Juan Perez', $por_ticket[$e['factura_juan']->id]['denominacion']);
    }

    /**
     * CA10 — Posición fiscal: las filas de IVA débito y de notas de crédito emitidas que consume el Excel traen
     * `cliente` «Empresa X SA» y el CUIT y la condición IVA de la foto; la factura sin tercero, a Juan.
     *
     * @test
     */
    public function test_posicion_fiscal()
    {
        $e = $this->escenario_del_periodo();

        $desde = Carbon::now()->startOfMonth()->format('Y-m-d');
        $hasta = Carbon::now()->endOfMonth()->format('Y-m-d');

        $debito = [];
        foreach (ContabilidadRepository::iva_debito_filas($this->fat_user_id(), $desde, $hasta) as $fila) {
            $debito[(int) $fila['id']] = $fila;
        }

        $notas = [];
        foreach (ContabilidadRepository::iva_notas_credito_filas($this->fat_user_id(), $desde, $hasta) as $fila) {
            $notas[(int) $fila['id']] = $fila;
        }

        $this->assertArrayHasKey($e['factura_x']->id, $debito, 'IVA débito trae la factura a Empresa X.');
        $this->assertSame('Empresa X SA', $debito[$e['factura_x']->id]['cliente']);
        $this->assertSame($this->fat_cuit_empresa_x(), (string) $debito[$e['factura_x']->id]['cuit_cliente']);
        $this->assertSame('Responsable inscripto', $debito[$e['factura_x']->id]['iva_cliente']);

        $this->assertArrayHasKey($e['ticket_nc']->id, $notas, 'Las NC emitidas traen la NC a Empresa X.');
        $this->assertSame('Empresa X SA', $notas[$e['ticket_nc']->id]['cliente']);
        $this->assertSame($this->fat_cuit_empresa_x(), (string) $notas[$e['ticket_nc']->id]['cuit_cliente']);

        $this->assertArrayHasKey($e['factura_juan']->id, $debito);
        $this->assertSame('Juan Perez', $debito[$e['factura_juan']->id]['cliente']);
    }

    /**
     * CA10 — Una factura sin tercero del mismo período sigue saliendo con Juan y su DNI en las cuatro salidas.
     * Es la guarda de no regresión de los libros (el escenario de arriba, sin ninguna factura a tercero): hoy
     * pasa en verde.
     *
     * @test
     */
    public function test_factura_sin_tercero_sigue_con_juan()
    {
        $juan = $this->fat_crear_juan();
        $venta = $this->fat_crear_venta($juan->id);
        $factura = $this->fat_facturar_ok($venta, 6);

        $desde = Carbon::now()->startOfMonth()->format('Y-m-d');
        $hasta = Carbon::now()->endOfMonth()->format('Y-m-d');

        // TXT.
        $respuesta = $this->get('afip-txt/'.$this->mes().'/'.$this->mes());
        $respuesta->assertStatus(200);
        $renglones = array_values(array_filter(explode("\r\n", file_get_contents($respuesta->baseResponse->getFile()->getPathname())), function ($renglon) {
            return $renglon !== '';
        }));
        $renglon = $this->renglon_del_txt($renglones, '006', $factura->cbte_numero);
        $this->assertNotNull($renglon);
        $this->assertSame('96', substr($renglon, 56, 2));
        $this->assertSame(str_pad('30111222', 20, '0', STR_PAD_LEFT), substr($renglon, 58, 20));
        $this->assertSame('JUAN PEREZ', strtoupper(trim(substr($renglon, 78, 30))));

        // Libro IVA ventas en PDF.
        $filas_pdf = (new AfipController())->comprobantes_del_libro_iva_ventas(Carbon::now()->startOfMonth(), Carbon::now()->endOfMonth());
        $de_juan = array_values(array_filter($filas_pdf, function ($fila) {
            return (string) $fila['cuit'] === '30111222';
        }));
        $this->assertCount(1, $de_juan);
        $this->assertSame('Juan Perez', $de_juan[0]['cliente']);

        // Libro IVA de Contabilidad.
        $filas_libro = VatSalesBookHelper::rows($this->fat_user_id(), $desde, $hasta);
        $fila_libro = null;
        foreach ($filas_libro as $fila) {
            if ((int) $fila['source_id'] === (int) $factura->id) {
                $fila_libro = $fila;
            }
        }
        $this->assertNotNull($fila_libro);
        $this->assertSame(96, $fila_libro['doc_tipo']);
        $this->assertSame('Juan Perez', $fila_libro['denominacion']);

        // Posición fiscal.
        $debito = ContabilidadRepository::iva_debito_filas($this->fat_user_id(), $desde, $hasta);
        $fila_debito = null;
        foreach ($debito as $fila) {
            if ((int) $fila['id'] === (int) $factura->id) {
                $fila_debito = $fila;
            }
        }
        $this->assertNotNull($fila_debito);
        $this->assertSame('Juan Perez', $fila_debito['cliente']);
    }
}
