<?php

namespace Tests\Feature\Contabilidad;

use App\Models\AfipTicket;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b2), ronda 2 (revision A): factura E en dolares en el libro y el TXT de ventas, reapertura cuando el
 * periodo ya estaba cerrado hasta el fin del ejercicio y revaluacion de una cuenta que ya quedo en cero en moneda.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Ronda_2_libros_y_cierre_Test extends LibrosYCierreTestCase
{
    /**
     * Una factura E (tipo 19) de u$s100 a 1.000 sin la foto de importes de WSFE (la factura de exportacion no la
     * guarda): el libro la informa en pesos, exenta, sin marcarla incompleta, y el TXT se baja con los largos
     * correctos, codigo de operacion X y una alicuota 0% sin importes.
     *
     * @group contabilidad
     * @test
     */
    public function test_factura_e_en_dolares_se_informa_en_pesos_sin_bloquear_el_txt()
    {
        $this->assert_sin_comprobantes_en_el_rango('2030-06-01', '2030-06-30');
        $this->activar_contabilidad();

        $cliente = $this->crear_cliente_cc('Exportadora Sur');
        DB::table('clients')->where('id', $cliente->id)->update(['cuit' => self::CUIT_CLIENTE]);

        $articulo = $this->articulo_con_costo('zz Articulo de exportacion', 0);
        $venta = $this->venta_a_cuenta_corriente($articulo, 1, 605, $cliente);

        $ticket = AfipTicket::create([
            'sale_id' => $venta->id, 'resultado' => 'A', 'importe_iva' => 0, 'importe_total' => 100, 'moneda_cotizacion' => 1000,
            'afip_fecha_emision' => '2030-06-10', 'cbte_numero' => '7', 'cbte_letra' => 'E', 'cbte_tipo' => 19, 'punto_venta' => '2',
            'cuit_negocio' => '20000000000', 'cuit_cliente' => self::CUIT_CLIENTE, 'cae' => '70000000000001',
        ]);

        $this->assertNull($ticket->fresh()->imp_total_enviado, 'Precondicion: la factura E no tiene la foto de WSFE.');

        $libro = $this->getJson('api/contabilidad/libro-iva/ventas?mes=2030-06')->assertStatus(200)->json();

        $renglon = $this->renglon_por_origen($libro['models'], 'afip_tickets', $ticket->id);

        $this->assertNotNull($renglon);
        $this->assertFalse((bool) $renglon['incompleto'], 'La factura E no es incompleta.');
        $this->assertEqualsWithDelta(100000, (float) $renglon['total'], self::DELTA, 'Total en pesos.');
        $this->assertEqualsWithDelta(100000, (float) $renglon['exento'], self::DELTA, 'Todo exento.');
        $this->assertEqualsWithDelta(0, (float) $renglon['iva'], self::DELTA);
        $this->assertCount(1, $renglon['alicuotas']);
        $this->assertSame('0003', (string) $renglon['alicuotas'][0]['codigo']);

        $comprobantes = $this->registros_del_txt('ventas', '2030-06', 'comprobantes');

        $this->assertCount(1, $comprobantes);
        $this->assertSame(266, strlen($comprobantes[0]));
        $this->assertSame('019', substr($comprobantes[0], 8, 3));
        $this->assertSame($this->imp(100000), substr($comprobantes[0], 108, 15), 'Total en pesos en 109-123.');
        $this->assertSame($this->imp(100000), substr($comprobantes[0], 153, 15), 'Exento en 154-168.');
        $this->assertSame('1', substr($comprobantes[0], 241, 1), 'Una alicuota.');
        $this->assertSame('X', substr($comprobantes[0], 242, 1), 'Codigo de operacion X.');

        $alicuotas = $this->registros_del_txt('ventas', '2030-06', 'alicuotas');

        $this->assertCount(1, $alicuotas);
        $this->assertSame(62, strlen($alicuotas[0]));
        $this->assertSame('0003', substr($alicuotas[0], 43, 4));
        $this->assertSame($this->imp(0), substr($alicuotas[0], 28, 15));
    }

    /**
     * Reapertura cuando el periodo YA estaba cerrado hasta el fin del ejercicio antes de cerrarlo: los
     * contraasientos van con su fecha original, los estados vuelven a los previos y el recierre repite el
     * resultado con la revaluacion rehecha.
     *
     * @group contabilidad
     * @test
     */
    public function test_reabrir_con_el_periodo_ya_cerrado_hasta_el_fin_del_ejercicio()
    {
        $this->escenario_de_estados(true);
        $this->registrar_cotizacion(1200, '2030-12-31 09:00:00');

        $id = (int) $this->ejercicio_que_empieza('2030-06-01')['id'];

        $estado = $this->estado_de_resultados('2030-06-01', '2030-12-31');
        $balance = $this->balance('2030-12-31');

        $this->mover_reloj('2031-01-05');

        $this->putJson('api/contabilidad/configuracion', ['locked_until' => '2030-12-31'])->assertStatus(200);
        $this->cerrar_ejercicio($id)->assertStatus(200);
        $this->reabrir_ejercicio($id, 'Correccion')->assertStatus(200);

        foreach (['fx_revaluation', 'fiscal_year_result', 'fiscal_year_closing', 'fiscal_year_opening', 'fiscal_year_result_assignment'] as $tipo) {

            $asientos = $this->asientos_del_cierre($tipo, $id);
            $original = $asientos->where('status', 'reversed')->first();
            $contra = $asientos->where('status', 'reversal')->first();

            $this->assertNotNull($original, $tipo);
            $this->assertNotNull($contra, $tipo);
            $this->assertSame(substr((string) $original->date, 0, 10), substr((string) $contra->date, 0, 10), $tipo.': fecha original.');
        }

        $this->assertSame('2030-12-31', substr((string) DB::table('accounting_settings')->where('user_id', $this->usuario()->id)->value('locked_until'), 0, 10));

        $estado_despues = $this->estado_de_resultados('2030-06-01', '2030-12-31');
        $balance_despues = $this->balance('2030-12-31');

        $this->assertEqualsWithDelta((float) $estado['resultado'], (float) $estado_despues['resultado'], self::DELTA);
        $this->assertEqualsWithDelta((float) $balance['resultado_sin_cerrar'], (float) $balance_despues['resultado_sin_cerrar'], self::DELTA);
        $this->assertEqualsWithDelta((float) $balance['activo']['total'], (float) $balance_despues['activo']['total'], self::DELTA);

        $recierre = $this->cerrar_ejercicio($id);

        $recierre->assertStatus(200);
        $this->assertEqualsWithDelta(3000, (float) $recierre->json('model.result_amount'), self::DELTA, 'El recierre repite el resultado.');

        $revaluacion = $this->asientos_del_cierre('fx_revaluation', $id)->where('status', 'active');

        $this->assertCount(1, $revaluacion, 'La revaluacion se rehizo.');
        $this->assertSame(2, (int) $revaluacion->first()->version);
    }

    /**
     * Un pago en dolares asentado ANTES del cierre deja la cuenta del proveedor en cero en moneda y en pesos: la
     * revaluacion no le suma nada (ni se crea un asiento de revaluacion para esa cuenta).
     *
     * @group contabilidad
     * @test
     */
    public function test_cuenta_ya_cancelada_antes_del_cierre_no_se_revalua()
    {
        $this->assert_sin_comprobantes_en_el_rango('2030-06-01', '2031-12-31');
        $this->activar_contabilidad();

        $caja = $this->crear_caja_abierta('Banco Nación');

        $this->registrar_cotizacion(1000, '2030-06-30 09:00:00');

        $this->mover_reloj('2030-07-01');
        $proveedor_usd = $this->compra_en_dolares_a_proveedor(1000);

        $this->mover_reloj('2030-10-01');
        $this->pago_en_dolares_a_proveedor($proveedor_usd, $caja, 1000, 1250);

        $this->procesar();

        $this->registrar_cotizacion(1200, '2030-12-31 09:00:00');
        $this->mover_reloj('2031-01-05');

        $id = (int) $this->ejercicio_que_empieza('2030-06-01')['id'];

        $this->cerrar_ejercicio($id)->assertStatus(200);

        $saldo = DB::table('journal_entry_lines')
            ->where('accounting_account_id', $this->cuenta_id('2.1.01'))
            ->where('reference_type', 'credit_account')
            ->where('reference_id', $proveedor_usd['cuenta']->id)
            ->selectRaw('COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as saldo')
            ->value('saldo');

        $this->assertEqualsWithDelta(0, (float) $saldo, self::DELTA, 'La cuenta cancelada queda en cero en pesos despues del cierre.');
        $this->assertCount(0, $this->asientos_del_cierre('fx_revaluation', $id), 'No hay nada que revaluar.');
    }
}
