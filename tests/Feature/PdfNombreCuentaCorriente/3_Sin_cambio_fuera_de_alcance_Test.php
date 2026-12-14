<?php

namespace Tests\Feature\PdfNombreCuentaCorriente;

use App\Http\Controllers\Helpers\sale\SalePdfFileNameHelper;
use App\Models\Client;
use App\Models\Sale;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 3 — CA9: fuera de alcance el PDF conserva el nombre de siempre.
 *
 * El camino de siempre termina en `exit`, así que no se pide por el controlador: se prueba la DECISIÓN,
 * `SalePdfFileNameHelper::suggested_file_name($sale, $afip_ticket_id)`, que devuelve null cuando corresponde
 * «el nombre de siempre», con ventas y usuarios reales de la base. Cada caso trae su control positivo: con la
 * opción prendida, una venta común a cuenta corriente SÍ recibe el nombre nuevo (así un helper que siempre
 * devuelve null no pasa por casualidad).
 *
 * Antes de implementar, estos tests tienen que fallar por la clase inexistente
 * (`Class "App\Http\Controllers\Helpers\sale\SalePdfFileNameHelper" not found`) o por la columna inexistente.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group sales
 * @group pdf_nombre_cuenta_corriente
 */
class Sin_cambio_fuera_de_alcance_Test extends PdfNombreCuentaCorrienteTestCase
{
    /**
     * El nombre nuevo esperado para una venta del cliente de cuenta corriente del fixture.
     *
     * @param  \App\Models\Sale  $venta
     * @return string
     */
    protected function nombre_nuevo($venta)
    {
        return TestingFerreteriaSeeder::CLIENTE_CC.' - Venta '.$venta->num.'.pdf';
    }

    /**
     * Control positivo: con la opción del dueño del fixture prendida, una venta común a cuenta corriente recibe
     * el nombre nuevo. Deja la opción prendida.
     *
     * @return \App\Models\Sale  La venta de control.
     */
    protected function control_positivo()
    {
        $control = $this->venta_a_cuenta_corriente($this->cliente_cc());

        $this->opcion(true);

        $this->assertSame(
            $this->nombre_nuevo($control),
            SalePdfFileNameHelper::suggested_file_name(Sale::find($control->id), null),
            'Control: prendida, una venta común a cuenta corriente lleva el nombre nuevo.'
        );

        return $control;
    }

    /**
     * CA9a — opción apagada en el dueño del fixture, venta a cuenta corriente: nombre de siempre. Y al
     * prenderla, la misma venta pasa a tener el nombre nuevo.
     *
     * @test
     */
    public function test_apagada()
    {
        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());

        $this->opcion(false);

        $this->assertNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($venta->id), null));

        $this->opcion(true);

        $this->assertSame($this->nombre_nuevo($venta), SalePdfFileNameHelper::suggested_file_name(Sale::find($venta->id), null));
    }

    /**
     * CA9b — un dueño recién creado (opción por defecto) con una venta a cuenta corriente propia: de siempre,
     * aunque el dueño del fixture la tenga prendida.
     *
     * @test
     */
    public function test_dueno_nuevo()
    {
        $this->control_positivo();

        $nuevo = $this->crear_otro_dueno();

        $this->assertSame(0, $this->valor_de_la_opcion($nuevo->id), 'Un dueño nuevo nace con la opción apagada.');

        $venta = $this->venta_directa_a_cuenta_corriente_de($nuevo->id);

        $this->assertNull(SalePdfFileNameHelper::suggested_file_name($venta, null));
    }

    /**
     * CA9c — venta de contado sin cliente (`crear_venta_cobrada`): de siempre.
     *
     * @test
     */
    public function test_contado_sin_cliente()
    {
        $this->control_positivo();

        $contado = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            self::MONTO
        );

        $this->assertNull($contado->client_id, 'Guarda: la venta de contado de la escena no tiene cliente.');

        $this->assertNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($contado->id), null));
    }

    /**
     * CA9d — venta con cliente pero sin débito en la cuenta corriente (`omitir_en_cuenta_corriente = 1` o
     * `save_current_acount = 0`): de siempre.
     *
     * @test
     */
    public function test_con_cliente_sin_debito()
    {
        $this->control_positivo();

        $cliente = $this->cliente_cc();

        $omitida = $this->venta_a_cuenta_corriente($cliente, ['omitir_en_cuenta_corriente' => 1], false);
        $sin_guardar = $this->venta_a_cuenta_corriente($cliente, ['save_current_acount' => 0, 'total' => self::MONTO + 1, 'sub_total' => self::MONTO + 1], false);

        $this->assertNotNull($omitida->client_id, 'Guarda: la venta omitida tiene cliente.');
        $this->assertNotNull($sin_guardar->client_id, 'Guarda: la venta sin guardar en cuenta tiene cliente.');

        $this->assertNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($omitida->id), null), 'omitir_en_cuenta_corriente = 1');
        $this->assertNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($sin_guardar->id), null), 'save_current_acount = 0');
    }

    /**
     * CA9e — con factura (`afip_ticket_id` no vacío, explícito o detectado en la tienda) aunque la venta sea de
     * cuenta corriente: el nombre de la factura no cambia.
     *
     * @test
     */
    public function test_con_factura()
    {
        $venta = $this->control_positivo();

        $this->assertNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($venta->id), 123), 'afip_ticket_id numérico');
        $this->assertNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($venta->id), '45'), 'afip_ticket_id como llega por query');
        $this->assertNotNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($venta->id), ''), 'Un afip_ticket_id vacío no es factura.');
    }

    /**
     * CA9f — venta a cuenta corriente de OTRO dueño con su opción en 0, mientras la del fixture está en 1:
     * manda la opción del dueño de la venta.
     *
     * @test
     */
    public function test_otro_negocio()
    {
        $this->control_positivo();

        $otro = $this->crear_otro_dueno();

        $this->opcion(false, $otro->id);

        $venta = $this->venta_directa_a_cuenta_corriente_de($otro->id);

        $this->assertNull(SalePdfFileNameHelper::suggested_file_name($venta, null));
    }

    /**
     * CA9g — prendida y apagada de nuevo por `PUT api/user`: vuelve a ser el nombre de siempre.
     *
     * @test
     */
    public function test_apagar_de_nuevo()
    {
        $dueno = $this->comercio();

        $venta = $this->venta_a_cuenta_corriente($this->cliente_cc());

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno, [self::COLUMNA => 1]))->assertStatus(200);

        $this->assertSame($this->nombre_nuevo($venta), SalePdfFileNameHelper::suggested_file_name(Sale::find($venta->id), null), 'Prendida por el formulario.');

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno, [self::COLUMNA => 0]))->assertStatus(200);

        $this->assertNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($venta->id), null), 'Apagada de nuevo por el formulario.');
    }

    /**
     * CA9h — una venta sin número (`num` 0 o null) no puede armar «Venta N»: de siempre.
     *
     * @test
     */
    public function test_sin_numero()
    {
        $venta = $this->control_positivo();

        DB::table('sales')->where('id', $venta->id)->update(['num' => 0]);

        $this->assertNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($venta->id), null), 'num = 0');

        // `sales.num` puede ser nullable: si lo es, se prueba también el null.
        $nullable = DB::selectOne(
            "SELECT IS_NULLABLE AS nullable FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'sales' AND column_name = 'num'"
        );

        if ($nullable && $nullable->nullable === 'YES') {
            DB::table('sales')->where('id', $venta->id)->update(['num' => null]);

            $this->assertNull(SalePdfFileNameHelper::suggested_file_name(Sale::find($venta->id), null), 'num = null');
        }
    }

    /**
     * CA9 (cierre) — el helper no lanza con un cliente borrado (`withTrashed`: usa su nombre) ni con un
     * cliente inexistente (cae a «Venta N.pdf»): el link lo abre el cliente final y nunca puede dar 500.
     *
     * @test
     */
    public function test_no_lanza_con_cliente_borrado_ni_inexistente()
    {
        $cliente = $this->cliente_cc();

        $venta = $this->venta_a_cuenta_corriente($cliente);

        $this->opcion(true);

        // Cliente borrado (soft delete): el nombre se sigue usando.
        Client::find($cliente->id)->delete();

        $this->assertSame($this->nombre_nuevo($venta), SalePdfFileNameHelper::suggested_file_name(Sale::find($venta->id), null), 'Cliente borrado.');

        // Cliente inexistente (fila borrada de verdad): «Venta N.pdf».
        // Ajuste de fixture: la base de testing tiene la FK sales_client_id_foreign; se la suspende sólo para
        // este delete y se restaura siempre (aun si el delete falla).
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            DB::table('clients')->where('id', $cliente->id)->delete();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $this->assertSame('Venta '.$venta->num.'.pdf', SalePdfFileNameHelper::suggested_file_name(Sale::find($venta->id), null), 'Cliente inexistente.');
    }
}
