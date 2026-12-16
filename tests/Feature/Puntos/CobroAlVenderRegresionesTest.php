<?php

namespace Tests\Feature\Puntos;

use App\Models\CurrentAcount;
use App\Models\PuntosReglaDeVenta;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Str;

class CobroAlVenderRegresionesTest extends PuntosPorMedioDePagoTestCase
{
    public function test_la_fecha_retroactiva_de_una_venta_nueva_no_desactiva_el_filtro()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();
        $cliente = $this->cliente_de_cuenta_corriente();
        $fila = $this->cobro_al_vender(self::TRANSFERENCIA, self::MITAD_VENTA, $this->caja_abierta()->id);

        $venta = $this->vender_a_cuenta_corriente([$fila], [
            'created_at' => Carbon::now()->subDay()->toDateString(),
        ]);

        $this->assertEqualsWithDelta(1, $this->puntos_de_la_venta($venta), self::DELTA);
        $this->pagar($cliente, self::MITAD_VENTA)->assertStatus(201);
        $this->assertEqualsWithDelta(1, $this->puntos_de_la_venta($venta), self::DELTA);
    }

    public function test_editar_la_fecha_historica_no_activa_retroactivamente_el_filtro()
    {
        $this->dar_extencion();
        $programa = $this->crear_programa_por_el_abm(0, self::MEDIOS_DE_MASQUITO);
        $cliente = $this->cliente_de_cuenta_corriente();
        $venta = $this->vender_a_cuenta_corriente();
        Carbon::setTestNow(Carbon::now()->addDay());
        $this->editar_programa_por_el_abm($programa, 1, self::MEDIOS_DE_MASQUITO)->assertStatus(200);

        $this->actualizar_venta($venta, $this->payload_actualizar($venta, self::TOTAL_VENTA, [
            'created_at' => Carbon::now()->toDateString(),
        ]))->assertStatus(200);

        $this->assertEquals(Carbon::now()->toDateString(), $venta->fresh()->created_at->toDateString());
        $this->assertEquals(0, $this->reglas_de_la_venta($venta->id));
        $this->pagar($cliente, self::TOTAL_VENTA)->assertStatus(201);
        $this->assertEqualsWithDelta(2, $this->puntos_de_la_venta($venta), self::DELTA);
    }

    public function test_rehacer_el_debito_no_paga_otra_venta_anterior()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();
        $anterior = $this->vender_a_cuenta_corriente();
        $venta = $this->vender_mixta();
        $cobro_id = PuntosReglaDeVenta::where('sale_id', $venta->id)->value('cobro_current_acount_id');

        $this->actualizar_venta($venta, $this->payload_actualizar($venta, 2 * self::TOTAL_VENTA))
            ->assertStatus(200);

        $debito = $this->debito_de_la_venta($venta);
        $this->assertEquals($debito->id, CurrentAcount::findOrFail($cobro_id)->to_pay_id);
        $this->assertEquals('sin_pagar', $this->debito_de_la_venta($anterior)->status);
        $this->assertEquals('pagandose', $debito->status);
        $this->assertEqualsWithDelta(1, $this->puntos_de_la_venta($venta), self::DELTA);
    }

    public function test_reintentar_el_mismo_cobro_al_vender_no_registra_un_segundo_haber()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();
        $cliente = $this->cliente_de_cuenta_corriente();
        $caja = $this->caja_abierta();
        $payload = $this->payload_de_cuenta_corriente([
            $this->cobro_al_vender(self::TRANSFERENCIA, self::MITAD_VENTA, $caja->id),
        ], ['offline_uuid' => (string) Str::uuid()]);
        $cantidad_anterior = $this->haberes_de_la_cuenta($cliente)->count();
        $venta = $this->crear_venta($payload);

        $reintento = $this->postear_venta($payload)->assertStatus(201);

        $reintento->assertJsonPath('model.id', $venta->id);
        $this->assertCount($cantidad_anterior + 1, $this->haberes_de_la_cuenta($cliente));
        $this->assertCount(1, $this->movimientos_de_la_venta($venta, 'ganados'));
    }

    public function test_dos_medios_inmediatos_y_cuenta_corriente_suman_solo_por_lo_cobrado()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();
        $caja = $this->caja_abierta();
        $venta = $this->vender_a_cuenta_corriente([
            $this->cobro_al_vender(self::TRANSFERENCIA, self::MITAD_VENTA, $caja->id),
            $this->cobro_al_vender(self::EFECTIVO, self::MITAD_VENTA, $caja->id),
        ], [], 2 * self::TOTAL_VENTA);

        $this->assertEqualsWithDelta(3, $this->puntos_de_la_venta($venta), self::DELTA);
        $this->assertEquals('pagandose', $this->debito_de_la_venta($venta)->status);
        $this->pagar($this->cliente_de_cuenta_corriente(), self::TOTAL_VENTA)->assertStatus(201);
        $this->assertEqualsWithDelta(3, $this->puntos_de_la_venta($venta), self::DELTA);
    }

    public function test_no_se_mueve_el_cobro_inmediato_al_editar_el_cliente()
    {
        $this->dar_extencion();
        $this->programa_de_masquito();
        $venta = $this->vender_mixta();
        $deuda = $this->debito_de_la_venta($venta);
        $otro_cliente = $this->cliente(TestingFerreteriaSeeder::CLIENTE_CONTADO);
        $this->asegurar_cuenta_corriente($otro_cliente);

        $this->actualizar_venta($venta, $this->payload_actualizar($venta, self::TOTAL_VENTA, [
            'client_id' => $otro_cliente->id,
        ]))->assertStatus(422)->assertJsonPath('cobro_al_vender_invalido', true);

        $this->assertEquals($venta->client_id, $venta->fresh()->client_id);
        $this->assertEquals($deuda->id, $this->debito_de_la_venta($venta)->id);
        $this->assertEqualsWithDelta(1, $this->puntos_de_la_venta($venta), self::DELTA);
    }

    public function test_borrar_y_reemplazar_el_programa_no_hace_sumar_un_saldo_financiado()
    {
        $this->dar_extencion();
        $programa = $this->programa_de_masquito();
        $cliente = $this->cliente_de_cuenta_corriente();
        $venta = $this->vender_mixta();

        $this->deleteJson('api/sistema-de-puntos/'.$programa->id)->assertStatus(200);
        $this->crear_programa_por_el_abm(0, []);

        $this->pagar($cliente, self::MITAD_VENTA)->assertStatus(201);
        $this->assertEquals('pagado', $this->debito_de_la_venta($venta)->status);
        $this->assertEqualsWithDelta(1, $this->puntos_de_la_venta($venta), self::DELTA);
    }

    public function test_el_cobro_confirmado_suma_aunque_la_entrega_este_programada()
    {
        $this->dar_extencion();
        $this->dar_otra_extencion('ventas_con_fecha_de_entrega', 'Ventas con fecha de entrega');
        $this->programa_de_masquito();
        $fila = $this->cobro_al_vender(self::TRANSFERENCIA, self::MITAD_VENTA, $this->caja_abierta()->id);

        $venta = $this->vender_a_cuenta_corriente([$fila], ['fecha_entrega' => Carbon::now()->addDay()->toDateString()]);

        $this->assertFalse((bool) $venta->terminada);
        $this->assertEqualsWithDelta(1, $this->puntos_de_la_venta($venta), self::DELTA);
    }
}
