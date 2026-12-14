<?php

namespace Tests\Feature\PdfNombreCuentaCorriente;

use App\Http\Controllers\Helpers\PdfLinkHelper;
use App\Http\Controllers\Pdf\NewSalePdf;
use App\Http\Controllers\Pdf\SaleLayoutPdf;
use App\Models\CurrentAcount;
use App\Services\PdfColumnService;
use App\Models\Sale;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 2 — CA3 a CA8 y CA11: con la opción prendida, el PDF de una venta a cuenta corriente sugiere
 * «Nombre del cliente - Venta N.pdf» (cabecera `Content-Disposition` con respaldo ASCII y `filename*=UTF-8''`),
 * sin tocar el contenido del PDF ni lo guardado.
 *
 * Todo se pide por el controlador real (`GET sale/pdf/{id}`) y se lee lo que emitió por el seam
 * `SalePdfFileNameHelper::$emission_capture`. Sólo hay casos con nombre NUEVO acá: el camino de siempre hace
 * `exit` (los casos «sin cambio» están en el archivo 3, sobre `suggested_file_name()`).
 *
 * Antes de implementar, estos tests tienen que fallar por la clase inexistente del seam
 * (`Class "App\Http\Controllers\Helpers\sale\SalePdfFileNameHelper" not found`) o por la columna inexistente.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group sales
 * @group pdf_nombre_cuenta_corriente
 */
class Nombre_con_cliente_y_numero_Test extends PdfNombreCuentaCorrienteTestCase
{
    /**
     * CA3 — prendida: las cuatro cabeceras exactas, en ese orden, con el nombre del cliente y el número.
     *
     * @test
     */
    public function test_prendida_nombre_con_cliente_y_numero()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());

        $this->opcion(true);

        $emitido = $this->emitir('sale/pdf/'.$venta->id);

        $n = $venta->num;

        $this->assertSame([
            'Content-Type: application/pdf',
            'Content-Disposition: inline; filename="Cliente Cuenta Corriente - Venta '.$n.'.pdf"; filename*=UTF-8\'\'Cliente%20Cuenta%20Corriente%20-%20Venta%20'.$n.'.pdf',
            'Cache-Control: private, max-age=0, must-revalidate',
            'Pragma: public',
        ], $emitido['headers']);

        $this->assertStringStartsWith('%PDF', $emitido['body'], 'El cuerpo emitido es el PDF.');
    }

    /**
     * CA4 — dos ventas del mismo cliente dan nombres distintos, cada uno con su número.
     *
     * @test
     */
    public function test_dos_ventas_del_mismo_cliente()
    {
        $cliente = $this->cliente_cc();

        $primera = $this->venta_a_cuenta_corriente($cliente);
        $segunda = $this->venta_a_cuenta_corriente($cliente, ['total' => self::MONTO + 1, 'sub_total' => self::MONTO + 1]);

        $this->assertNotSame((int) $primera->num, (int) $segunda->num, 'Las dos ventas de la escena tienen números distintos.');

        $this->opcion(true);

        $emitido_1 = $this->emitir('sale/pdf/'.$primera->id);
        $emitido_2 = $this->emitir('sale/pdf/'.$segunda->id);

        $this->assert_nombre_del_cliente_cc($emitido_1, $primera);
        $this->assert_nombre_del_cliente_cc($emitido_2, $segunda);
        $this->assertNotSame($emitido_1['headers'][1], $emitido_2['headers'][1], 'Los nombres sugeridos son distintos.');
    }

    /**
     * CA5 (por el controlador) — un cliente real con tildes y caracteres inválidos: `José Peña / "Ñandú"`.
     *
     * @test
     */
    public function test_cliente_con_tildes_y_caracteres_invalidos()
    {
        $cliente = $this->cliente_cc();

        $venta = $this->venta_a_cuenta_corriente($cliente);

        DB::table('clients')->where('id', $cliente->id)->update(['name' => 'José Peña / "Ñandú"']);

        $this->opcion(true);

        $emitido = $this->emitir('sale/pdf/'.$venta->id);

        $n = $venta->num;

        $this->assertSame(
            'Content-Disposition: inline; filename="Jose Pena Nandu - Venta '.$n.'.pdf"; filename*=UTF-8\'\'Jos%C3%A9%20Pe%C3%B1a%20%C3%91and%C3%BA%20-%20Venta%20'.$n.'.pdf',
            $emitido['headers'][1]
        );
    }

    /**
     * CA6 (por el controlador) — un cliente sin nombre utilizable (`///`) da «Venta N.pdf».
     *
     * @test
     */
    public function test_cliente_sin_nombre_utilizable()
    {
        $cliente = $this->cliente_cc();

        $venta = $this->venta_a_cuenta_corriente($cliente);

        DB::table('clients')->where('id', $cliente->id)->update(['name' => '///']);

        $this->opcion(true);

        $emitido = $this->emitir('sale/pdf/'.$venta->id);

        $n = $venta->num;

        $this->assertSame(
            'Content-Disposition: inline; filename="Venta '.$n.'.pdf"; filename*=UTF-8\'\'Venta%20'.$n.'.pdf',
            $emitido['headers'][1]
        );
    }

    /**
     * CA7 — una venta a cuenta corriente ya cobrada (el débito queda, pagado) sigue saliendo con el nombre
     * nuevo: la regla no depende del saldo pendiente.
     *
     * @test
     */
    public function test_venta_ya_pagada_sigue_con_nombre()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());

        $this->cobrar_cuenta_corriente(
            TestingFerreteriaSeeder::CLIENTE_CC,
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            self::MONTO
        );

        // Guarda del escenario: el débito de la venta tiene que seguir estando y ya no puede estar «sin_pagar».
        $debito = CurrentAcount::where('sale_id', $venta->id)->whereNull('haber')->first();

        $this->assertNotNull($debito, 'El débito de la venta sigue en la cuenta corriente aunque esté pagado.');
        $this->assertNotSame('sin_pagar', $debito->status, 'La escena tiene que dejar la venta ya pagada.');

        $this->opcion(true);

        $this->assert_nombre_del_cliente_cc($this->emitir('sale/pdf/'.$venta->id), $venta);
    }

    /**
     * CA8a — con sesión de un empleado del dueño, manda la opción del dueño.
     *
     * @test
     */
    public function test_sesion_de_empleado()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());

        $this->opcion(true);

        $empleado = $this->crear_empleado();

        $this->actingAs($empleado, 'web');

        $this->assert_nombre_del_cliente_cc($this->emitir('sale/pdf/'.$venta->id), $venta);
    }

    /**
     * CA8b — sin sesión, con el `?t=` del link que sale por WhatsApp: nombre nuevo, sin el nombre en la URL.
     *
     * @test
     */
    public function test_link_con_token_sin_sesion()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());

        $this->opcion(true);

        $token = PdfLinkHelper::token_para('sale', $venta->id, $this->comercio()->id);

        $this->sin_sesion();

        $url = 'sale/pdf/'.$venta->id.'?t='.$token;

        $this->assertStringNotContainsString('Cliente', $url, 'El nombre del cliente no viaja en la URL.');

        $this->assert_nombre_del_cliente_cc($this->emitir($url), $venta);
    }

    /**
     * CA8c — con la sesión de OTRO dueño (con su opción apagada) y un `?t=` válido: manda la preferencia del
     * dueño de la venta, no la de la sesión.
     *
     * @test
     */
    public function test_sesion_de_otro_negocio_con_token()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());

        $this->opcion(true);

        $otro = $this->crear_otro_dueno();

        $this->opcion(false, $otro->id);

        $token = PdfLinkHelper::token_para('sale', $venta->id, $this->comercio()->id);

        $this->actingAs($otro, 'web');

        $this->assert_nombre_del_cliente_cc($this->emitir('sale/pdf/'.$venta->id.'?t='.$token), $venta);
    }

    /**
     * CA8d — `origin=tienda` con el token de un solo uso y la venta SIN CAE: sigue siendo el comprobante
     * interno y lleva el nombre nuevo.
     *
     * @test
     */
    public function test_tienda_sin_cae()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());

        $this->assertSame(0, $venta->afip_tickets()->count(), 'Guarda: la venta de la escena no tiene factura.');

        $this->opcion(true);

        DB::table('sale_pdf_access_tokens')->insert([
            'sale_id'    => $venta->id,
            'token'      => 'token-tienda-nombre-pdf',
            'expires_at' => Carbon::now()->addMinutes(10),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        $this->sin_sesion();

        $this->assert_nombre_del_cliente_cc(
            $this->emitir('sale/pdf/'.$venta->id.'?origin=tienda&token=token-tienda-nombre-pdf'),
            $venta
        );
    }

    /**
     * CA11 — el cuerpo emitido es el mismo PDF de siempre (con la fecha de creación normalizada), y la fila de
     * `sales`, las de `current_acounts` de la venta y los totales de ambas tablas no cambian con el GET.
     *
     * @test
     */
    public function test_cuerpo_y_estado_identicos()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());

        $this->opcion(true);

        $foto_venta = $this->foto_de_la_venta($venta->id);
        $foto_cuenta = $this->foto_de_lo_que_cuelga($venta->id);
        $ventas_antes = DB::table('sales')->count();
        $cuentas_antes = DB::table('current_acounts')->count();

        $emitido = $this->emitir('sale/pdf/'.$venta->id);

        // El PDF de siempre, armado sin emitir (el seam `$emitir = false` de NewSalePdf).
        $esperado = (new NewSalePdf(Sale::find($venta->id), null, null, null, false))->Output('S');

        $this->assertNotSame('', $esperado, 'Guarda: el PDF de referencia no está vacío.');
        $this->assertSame($this->sin_fecha_de_creacion($esperado), $this->sin_fecha_de_creacion($emitido['body']), 'El contenido del PDF no cambia.');

        $this->assert_nombre_del_cliente_cc($emitido, $venta);

        $this->assertSame($foto_venta, $this->foto_de_la_venta($venta->id), 'La fila de sales no cambia.');
        $this->assertSame($foto_cuenta, $this->foto_de_lo_que_cuelga($venta->id), 'Las filas de cuenta corriente de la venta no cambian.');
        $this->assertSame($ventas_antes, DB::table('sales')->count(), 'No se crean ni borran ventas.');
        $this->assertSame($cuentas_antes, DB::table('current_acounts')->count(), 'No se crean ni borran filas de cuenta corriente.');
    }

    /**
     * CA11 — con un perfil de venta con diseño de página por defecto, el cuerpo es el del render con diseño
     * (`SaleLayoutPdf::try_render`) y el nombre también es el nuevo en ese camino.
     *
     * @test
     */
    public function test_con_diseno_de_pagina()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());

        // La base de testing sembrada no trae el catálogo de columnas de venta (`pdf_column_options`): se sincroniza
        // acá, dentro de la transacción del test, que lo revierte al terminar.
        PdfColumnService::sync_catalog_options('sale');

        $perfil = $this->perfil_de_venta(['is_default' => true], $this->diseno_de_remito_completo());

        $this->opcion(true);

        $emitido = $this->emitir('sale/pdf/'.$venta->id.'?pdf_column_profile_id='.$perfil->id);

        $con_diseno = SaleLayoutPdf::try_render(Sale::find($venta->id), $perfil, null);

        $this->assertNotNull($con_diseno, 'Guarda: el diseño de la escena se dibuja.');
        $this->assertSame(
            $this->sin_fecha_de_creacion($con_diseno->Output('S')),
            $this->sin_fecha_de_creacion($emitido['body']),
            'El contenido del PDF con diseño no cambia.'
        );

        $this->assert_nombre_del_cliente_cc($emitido, $venta);
    }
}
