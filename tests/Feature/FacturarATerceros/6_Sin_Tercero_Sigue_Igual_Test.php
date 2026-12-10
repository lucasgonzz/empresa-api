<?php

namespace Tests\Feature\FacturarATerceros;

use App\Http\Controllers\Helpers\Afip\FacturaDeVentaHelper;
use App\Models\AfipTicket;
use Illuminate\Support\Facades\Schema;
use Tests\EmpresaTestCase;

/**
 * Misión facturar-a-terceros (CA6) — facturar SIN tercero sigue exactamente como hoy.
 *
 * ─── Qué se pide ──────────────────────────────────────────────────────────────────────────────
 *
 * «Facturar sin tercero sigue exactamente como hoy (no regresión de `get_doc_client` y de la condición IVA).» Es
 * la guarda que protege el camino por defecto de ARCA: la misma venta, el mismo pedido y los mismos datos al
 * webservice que antes de la misión. Se fija:
 *
 *  - (i) El receptor que viaja a ARCA: Juan con CUIT y «Responsable inscripto» + Factura A → `DocTipo 80`,
 *    su CUIT, `CondicionIVAReceptorId 1`; Juan con DNI y «Consumidor final» + Factura B → `DocTipo 96`, su DNI,
 *    `CondicionIVAReceptorId 5`; venta sin cliente + Factura B → `DocTipo '99'` y `DocNro 'NR'` tal cual los
 *    devuelve `get_doc_client()` (el `$invoice` los lleva sin conversión).
 *  - (ii) Las cuatro columnas nuevas de `afip_tickets` existen y quedan NULL.
 *  - (iii) `FacturaDeVentaHelper::preparar()` sin tercero devuelve `data` con exactamente las claves de hoy (sin
 *    `billing_third_party_id`), y un cuerpo con `billing_third_party_id` en `null`, `''`, `0` o `'0'` produce la misma
 *    `firma_contenido` que el cuerpo sin la clave (si la firma cambiara, quedarían inválidos los intentos
 *    pendientes firmados antes del deploy: riesgo R1 del plan).
 *
 * Los tests que sólo miran el receptor ya pasan hoy (son de no regresión, tienen que seguir en verde); los que
 * exigen las columnas nuevas fallan hasta que exista la migración.
 *
 * @group facturar-a-terceros
 * @group facturacion
 * @group afip
 */
class Sin_Tercero_Sigue_Igual_Test extends EmpresaTestCase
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
     * Claves que `preparar()` devuelve hoy en `data` (ya ordenadas con `ksort`): las 9 de la lista blanca más sus
     * defaults. Si la misión suma una, `test_preparar_no_suma_claves` se pone rojo.
     *
     * @return array<int,string>
     */
    protected function claves_de_data_de_hoy()
    {
        return [
            'afip_fecha_emision',
            'afip_information_id',
            'afip_tipo_comprobante_id',
            'facturar_importe_personalizado',
            'forma_de_pago',
            'importe_personalizado_ivas',
            'incoterms',
            'permiso_existente',
            'sale_id',
        ];
    }

    /**
     * Cuerpo de `preparar()` para la venta, con el punto de venta y el tipo del fixture.
     *
     * @param  \App\Models\Sale $venta
     * @param  int              $codigo
     * @param  array            $extra Claves a sumar (por ejemplo `billing_third_party_id => null`).
     * @return array
     */
    protected function cuerpo_de_preparar($venta, $codigo, array $extra = [])
    {
        return $extra + [
            'sale_id'                  => $venta->id,
            'afip_information_id'      => $this->fat_punto_venta()->id,
            'afip_tipo_comprobante_id' => $this->fat_tipo($codigo)->id,
            'afip_fecha_emision'       => date('Y-m-d'),
        ];
    }

    /**
     * CA6 (i) — Juan con CUIT y «Responsable inscripto», Factura A sin tercero: `DocTipo 80`, `DocNro` su CUIT,
     * `CondicionIVAReceptorId 1` e `ImpTotal 12100` (el fixture factura como se espera).
     *
     * @test
     */
    public function test_receptor_a_ri_con_cuit()
    {
        $juan = $this->fat_crear_juan([
            'cuit'             => '20175018841',
            'dni'              => null,
            'iva_condition_id' => $this->fat_condicion('Responsable inscripto')->id,
        ]);
        $venta = $this->fat_crear_venta($juan->id);

        $this->fat_facturar_ok($venta, 1);

        $detalle = $this->fat_detalle_enviado();

        $this->assertSame(80, (int) $detalle['DocTipo']);
        $this->assertSame('20175018841', (string) $detalle['DocNro']);
        $this->assertSame(1, (int) $detalle['CondicionIVAReceptorId']);
        $this->assertEquals(12100, $detalle['ImpTotal']);
    }

    /**
     * CA6 (i) — Juan con DNI y «Consumidor final», Factura B sin tercero: `DocTipo 96`, `DocNro` su DNI,
     * `CondicionIVAReceptorId 5`.
     *
     * @test
     */
    public function test_receptor_b_consumidor_final_dni()
    {
        $juan = $this->fat_crear_juan();
        $venta = $this->fat_crear_venta($juan->id);

        $this->fat_facturar_ok($venta, 6);

        $detalle = $this->fat_detalle_enviado();

        $this->assertSame(96, (int) $detalle['DocTipo']);
        $this->assertSame('30111222', (string) $detalle['DocNro']);
        $this->assertSame(5, (int) $detalle['CondicionIVAReceptorId']);
    }

    /**
     * CA6 (i) — Venta sin cliente, Factura B: lo que devuelve hoy `get_doc_client()` viaja tal cual
     * (`DocTipo '99'`, `DocNro 'NR'`), sin conversión.
     *
     * @test
     */
    public function test_receptor_sin_cliente()
    {
        $venta = $this->fat_crear_venta(null);

        $this->fat_facturar_ok($venta, 6);

        $detalle = $this->fat_detalle_enviado();

        $this->assertSame('99', $detalle['DocTipo']);
        $this->assertSame('NR', $detalle['DocNro']);
        $this->assertSame(5, (int) $detalle['CondicionIVAReceptorId']);
    }

    /**
     * CA6 (ii) — Sin tercero, las cuatro columnas nuevas de `afip_tickets` existen y quedan NULL (la foto del
     * receptor sólo se guarda con tercero). Falla hasta que exista la migración.
     *
     * @test
     */
    public function test_ticket_sin_foto()
    {
        $juan = $this->fat_crear_juan();
        $venta = $this->fat_crear_venta($juan->id);

        $ticket = $this->fat_facturar_ok($venta, 6);

        foreach (['billing_third_party_id', 'receptor_doc_type', 'receptor_name', 'receptor_address'] as $columna) {
            $this->assertTrue(Schema::hasColumn('afip_tickets', $columna), 'Falta la columna afip_tickets.'.$columna);
        }

        $ticket = AfipTicket::findOrFail($ticket->id);

        foreach (['billing_third_party_id', 'receptor_doc_type', 'receptor_name', 'receptor_address'] as $columna) {
            $this->assertNull($ticket->{$columna}, 'Sin tercero '.$columna.' queda NULL.');
        }
    }

    /**
     * CA6 (iii) — `preparar()` sin tercero devuelve `data` con EXACTAMENTE las claves de hoy: ni
     * `billing_third_party_id` ni ninguna otra. Con la clave en `null`, `''`, `0` o `'0'` pasa lo mismo (se
     * descarta). Hoy pasa en verde.
     *
     * @test
     */
    public function test_preparar_no_suma_claves()
    {
        $juan = $this->fat_crear_juan();
        $venta = $this->fat_crear_venta($juan->id);

        $sin_clave = FacturaDeVentaHelper::preparar($this->cuerpo_de_preparar($venta, 6), $this->fat_user_id());

        $this->assertSame($this->claves_de_data_de_hoy(), array_keys($sin_clave['data']), 'Las claves de `data` de hoy, ordenadas.');
        $this->assertArrayNotHasKey('billing_third_party_id', $sin_clave['data']);

        foreach ([null, '', 0, '0'] as $ausente) {
            $preparada = FacturaDeVentaHelper::preparar($this->cuerpo_de_preparar($venta, 6, ['billing_third_party_id' => $ausente]), $this->fat_user_id());

            $this->assertSame(
                $this->claves_de_data_de_hoy(),
                array_keys($preparada['data']),
                'Con billing_third_party_id = '.var_export($ausente, true).' la clave no puede quedar en `data`.'
            );
        }
    }

    /**
     * CA6 (iii) — La firma del intento no cambia: un cuerpo con `billing_third_party_id` en `null`, `''`, `0` o
     * `'0'` produce la MISMA `huella` y la MISMA `firma_contenido` que el cuerpo sin la clave. Si la firma de las
     * facturas sin tercero cambiara, los intentos pendientes firmados antes del deploy dejarían de conciliar.
     *
     * @test
     */
    public function test_firma_igual_con_null()
    {
        $juan = $this->fat_crear_juan();
        $venta = $this->fat_crear_venta($juan->id);

        $base = FacturaDeVentaHelper::preparar($this->cuerpo_de_preparar($venta, 6), $this->fat_user_id());

        $this->assertNotEmpty($base['firma_contenido']);

        foreach ([null, '', 0, '0'] as $ausente) {
            $preparada = FacturaDeVentaHelper::preparar($this->cuerpo_de_preparar($venta, 6, ['billing_third_party_id' => $ausente]), $this->fat_user_id());

            $this->assertSame($base['firma_contenido'], $preparada['firma_contenido'], 'firma_contenido con '.var_export($ausente, true));
            $this->assertSame($base['huella'], $preparada['huella'], 'huella con '.var_export($ausente, true));
        }
    }

    /**
     * CA6 (iii) — Con tercero SÍ cambia la firma (el id del tercero viaja dentro de `data`): dos terceros distintos
     * para la misma venta no pueden compartir firma, o un intento pendiente a Empresa X se confundiría con uno a
     * Empresa Y. Falla hasta que `preparar()` acepte `billing_third_party_id`.
     *
     * @test
     */
    public function test_la_firma_distingue_un_tercero_de_otro_y_del_cliente()
    {
        $juan = $this->fat_crear_juan();
        $id_x = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_x());
        $id_y = $this->fat_crear_tercero($juan->id, $this->fat_datos_empresa_y());
        $venta = $this->fat_crear_venta($juan->id);

        $al_cliente = FacturaDeVentaHelper::preparar($this->cuerpo_de_preparar($venta, 6), $this->fat_user_id());
        $a_x = FacturaDeVentaHelper::preparar($this->cuerpo_de_preparar($venta, 6, ['billing_third_party_id' => $id_x]), $this->fat_user_id());
        $a_y = FacturaDeVentaHelper::preparar($this->cuerpo_de_preparar($venta, 6, ['billing_third_party_id' => $id_y]), $this->fat_user_id());

        $this->assertSame($id_x, (int) $a_x['data']['billing_third_party_id'], 'Con tercero la clave viaja en `data`.');
        $this->assertNotSame($al_cliente['firma_contenido'], $a_x['firma_contenido']);
        $this->assertNotSame($a_x['firma_contenido'], $a_y['firma_contenido']);
        $this->assertSame($id_x, (int) $a_x['tercero']->id, '`preparar()` devuelve el tercero resuelto.');
    }
}
