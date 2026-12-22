<?php

namespace Tests\Feature\CobrosPorEntregar;

use App\Models\Address;
use App\Models\Caja;
use App\Models\CurrentAcount;
use App\Models\MovimientoCaja;
use App\Models\Sale;
use App\Models\User;
use App\Http\Controllers\Helpers\caja\CajaAperturaHelper;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 5 — CA5: medios de pago, cajas, sucursal, moneda, anulación y aislamiento entre comercios,
 * con la opción PRENDIDA.
 *
 * Reutiliza los medios y cajas existentes (Efectivo, Transferencia, Caja Efectivo, Caja Mercado
 * Pago): no hay modelo nuevo de caja ni de medio. Todo con el reloj en el lunes 14/12/2026.
 *
 * Los casos (a) a (g) del criterio CA5 son un método cada uno. Fallan HOY por la columna de la
 * opción inexistente y, los de cobro al vender, porque `CobroAlVenderHelper::validar()` exige un
 * programa de puntos.
 *
 * @group cobros_por_entregar
 */
class Medios_cajas_moneda_y_anulacion_Test extends CobrosPorEntregarTestCase
{
    /**
     * Antes de cada test de este archivo se prende la opción: es el escenario de CA5.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_opcion(1);
        $this->en_lunes();
    }

    /**
     * (a) Anticipo con dos medios: Efectivo $300.000 a la Caja Efectivo y Transferencia $100.000 a
     * la Caja Mercado Pago. Un movimiento por caja con su importe y el desglose caja/medio del
     * Flujo de caja con esas dos filas.
     *
     * @test
     */
    public function test_dos_medios_dos_cajas()
    {
        $caja_efectivo = $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO);
        $caja_mp = $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_MP);
        $efectivo = $this->resolver_metodo_pago_por_nombre(TestingFerreteriaSeeder::PAGO_EFECTIVO);
        $transferencia = $this->resolver_metodo_pago_por_nombre('Transferencia');

        $marca = $this->max_id_movimiento_caja();

        $venta = $this->vender_cc_pendiente([
            $this->fila_de_cobro(TestingFerreteriaSeeder::PAGO_EFECTIVO, 300000, TestingFerreteriaSeeder::CAJA_EFECTIVO),
            $this->fila_de_cobro('Transferencia', 100000, TestingFerreteriaSeeder::CAJA_MP),
        ]);

        // Un solo pago por 400.000 marcado con la venta.
        $this->assertCount(1, $this->pagos_al_vender_de($venta));
        $this->assertEqualsWithDelta(self::ANTICIPO, (float) $this->pagos_al_vender_de($venta)->first()->haber, self::DELTA);

        // Un movimiento por caja, con su importe y del lunes.
        $movimientos = MovimientoCaja::where('id', '>', $marca)->orderBy('id')->get();

        $this->assertCount(2, $movimientos, 'Un movimiento por caja.');

        $por_caja = [];

        foreach ($movimientos as $movimiento) {
            $por_caja[(int) $movimiento->caja_id] = round((float) $movimiento->ingreso, 2);
            $this->assertEquals(self::LUNES, $movimiento->created_at->toDateString());
        }

        $this->assertEqualsWithDelta(300000, $por_caja[$caja_efectivo->id], self::DELTA, 'Caja Efectivo: $300.000.');
        $this->assertEqualsWithDelta(100000, $por_caja[$caja_mp->id], self::DELTA, 'Caja Mercado Pago: $100.000.');

        // Desglose del Flujo de caja: una fila por caja y medio, con esos importes.
        $flujo = $this->flujo(self::LUNES);

        $desglose = [];

        foreach ($flujo['ingresos_por_caja_metodo'] as $fila) {
            $desglose[(int) $fila['current_acount_payment_method_id'].'-'.(int) $fila['caja_id']] = round((float) $fila['total'], 2);
        }

        $this->assertCount(2, $desglose, 'El desglose del lunes tiene exactamente dos filas.');
        $this->assertEqualsWithDelta(300000, $desglose[$efectivo->id.'-'.$caja_efectivo->id], self::DELTA, 'Efectivo en Caja Efectivo.');
        $this->assertEqualsWithDelta(100000, $desglose[$transferencia->id.'-'.$caja_mp->id], self::DELTA, 'Transferencia en Caja Mercado Pago.');
        $this->assertEqualsWithDelta(self::ANTICIPO, (float) $flujo['cobranzas_cuenta_corriente'], self::DELTA);
    }

    /**
     * (b) Caja cerrada en el anticipo: 422 "Abrí la caja X antes de registrar el cobro al vender." y
     * no queda venta, débito, pago ni movimiento.
     *
     * @test
     */
    public function test_caja_cerrada_rechaza_sin_crear_venta()
    {
        $caja = $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO);

        $fila = $this->fila_de_cobro(TestingFerreteriaSeeder::PAGO_EFECTIVO, self::ANTICIPO, TestingFerreteriaSeeder::CAJA_EFECTIVO);

        // Se cierra el turno después de armar la fila (que abre la caja si hacía falta).
        $this->putJson('api/cerrar-caja/'.$caja->id)->assertStatus(200);

        $antes = $this->foto_de_plata();
        $marca = $this->max_id_movimiento_caja();

        $respuesta = $this->postear_venta_cc([$fila]);

        $respuesta->assertStatus(422);
        $this->assertSame(
            'Abrí la caja '.$caja->name.' antes de registrar el cobro al vender.',
            $respuesta->json('message')
        );
        $this->assertTrue((bool) $respuesta->json('cobro_al_vender_invalido'), 'El 422 trae cobro_al_vender_invalido:true.');

        $this->assertEquals($antes, $this->foto_de_plata(), 'No queda venta, débito, pago ni movimiento.');
        $this->assertEquals($marca, $this->max_id_movimiento_caja());
    }

    /**
     * (c) Caja de otra moneda: 422 "La caja debe estar en la misma moneda que la venta." y nada escrito.
     *
     * @test
     */
    public function test_caja_de_otra_moneda_rechaza()
    {
        // Una caja en dólares, abierta por el helper de apertura (setup de la caja, no lo medido).
        $caja_dolares = Caja::create([
            'name'      => 'zz Caja en dolares de cobros por entregar',
            'num'       => 990021,
            'user_id'   => $this->dueno->id,
            'saldo'     => 0,
            'moneda_id' => 2,
        ]);

        (new CajaAperturaHelper($caja_dolares->id))->abrir_caja();

        $fila = [
            'current_acount_payment_method_id' => $this->resolver_metodo_pago_por_nombre(TestingFerreteriaSeeder::PAGO_EFECTIVO)->id,
            'amount'                           => self::ANTICIPO,
            'caja_id'                          => $caja_dolares->id,
        ];

        $antes = $this->foto_de_plata();
        $marca = $this->max_id_movimiento_caja();

        $respuesta = $this->postear_venta_cc([$fila]);

        $respuesta->assertStatus(422);
        $this->assertSame('La caja debe estar en la misma moneda que la venta.', $respuesta->json('message'));

        $this->assertEquals($antes, $this->foto_de_plata(), 'No queda venta, débito, pago ni movimiento.');
        $this->assertEquals($marca, $this->max_id_movimiento_caja());
    }

    /**
     * (d) Los filtros no se rompen: con la venta de contado pendiente en una sucursal y a cargo de un
     * empleado, excluyen la venta los filtros de OTRA sucursal (Flujo de caja), de OTRO empleado
     * (caja vieja) y de OTRA moneda (dólares); y la incluyen los filtros que sí le corresponden.
     *
     * @test
     */
    public function test_filtros_de_sucursal_empleado_y_moneda()
    {
        $sucursal = Address::create(['street' => 'Belgrano', 'street_number' => '450', 'city' => 'Rosario', 'user_id' => $this->dueno->id]);
        $otra_sucursal = Address::create(['street' => 'Mitre', 'street_number' => '120', 'city' => 'Rosario', 'user_id' => $this->dueno->id]);

        $empleado = $this->crear_empleado('A');
        $otro_empleado = $this->crear_empleado('B');

        $venta = $this->vender_contado_pendiente(self::TOTAL, [
            'address_id'  => $sucursal->id,
            'employee_id' => $empleado->id,
        ]);

        $this->assertEquals($sucursal->id, (int) $venta->address_id);
        $this->assertEquals($empleado->id, (int) $venta->employee_id);

        // Sucursal: la propia la cuenta, la otra no.
        $this->assertEqualsWithDelta(
            self::TOTAL,
            (float) $this->flujo(self::LUNES, null, 'pesos', ['address_id' => $sucursal->id])['cobros_mostrador'],
            self::DELTA,
            'Con el filtro de su sucursal la venta pendiente cuenta.'
        );
        $this->assertEqualsWithDelta(
            0,
            (float) $this->flujo(self::LUNES, null, 'pesos', ['address_id' => $otra_sucursal->id])['cobros_mostrador'],
            self::DELTA,
            'Con el filtro de otra sucursal la venta pendiente no cuenta.'
        );

        // Empleado (caja vieja): el propio la cuenta, otro no, "todos" sí.
        $this->assertEqualsWithDelta(self::TOTAL, $this->caja_vieja(self::LUNES, $empleado->id), self::DELTA, 'Con el filtro de su empleado cuenta.');
        $this->assertEqualsWithDelta(0, $this->caja_vieja(self::LUNES, $otro_empleado->id), self::DELTA, 'Con el filtro de otro empleado no cuenta.');
        $this->assertEqualsWithDelta(self::TOTAL, $this->caja_vieja(self::LUNES, 'todos'), self::DELTA);

        // Moneda: es una venta en pesos, no suma en dólares.
        $this->assertEqualsWithDelta(
            0,
            (float) $this->flujo(self::LUNES, null, 'dolares')['cobros_mostrador'],
            self::DELTA,
            'La venta en pesos no cuenta en el Flujo de caja en dólares.'
        );
        $this->assertEqualsWithDelta(self::TOTAL, $this->cobros_mostrador(self::LUNES), self::DELTA, 'En pesos sí.');
    }

    /**
     * (e) Anular la venta de contado pendiente con caja: se compensa la caja con un egreso atado a la
     * venta por $1.000.000 y el lunes deja de contarla en todas las superficies.
     *
     * @test
     */
    public function test_anular_venta_de_contado_compensa_y_sale_del_dia()
    {
        $venta = $this->vender_contado_pendiente(self::TOTAL);

        $this->assertEqualsWithDelta(self::TOTAL, $this->cobros_mostrador(self::LUNES), self::DELTA, 'Antes de anular, el lunes cuenta el millón.');

        $marca = $this->max_id_movimiento_caja();

        $respuesta = $this->deleteJson('api/sale/'.$venta->id);

        $this->registrar_movimientos_caja_nuevos($marca);

        $this->assertEquals(200, $respuesta->getStatusCode(), 'DELETE api/sale devolvió '.$respuesta->getStatusCode().'. Cuerpo: '.$respuesta->getContent());

        // Compensación: un egreso de $1.000.000 atado a la venta.
        $compensatorios = MovimientoCaja::where('sale_id', $venta->id)
                                        ->where('concepto_movimiento_caja_id', MovimientoCaja::CONCEPTO_ELIMINACION_VENTA)
                                        ->get();

        $this->assertCount(1, $compensatorios, 'Un solo movimiento de compensación.');
        $this->assertEqualsWithDelta(self::TOTAL, (float) $compensatorios->first()->egreso, self::DELTA);
        $this->assertNull($compensatorios->first()->ingreso);

        // Y el lunes deja de contarla.
        $this->assertEqualsWithDelta(0, $this->cobros_mostrador(self::LUNES), self::DELTA, 'Anulada, el lunes ya no cuenta el millón.');
        $this->assertNotContains($venta->id, $this->ids_de_ventas_del(self::LUNES), 'Ventas del lunes ya no la muestra.');
        $this->assertEqualsWithDelta(0, $this->caja_vieja(self::LUNES), self::DELTA);
        $this->assertNotContains($venta->id, $this->ids_por_entregar(), 'Ya no está en Por entregar.');
    }

    /**
     * (f) Anular la venta a cuenta corriente con anticipo: se borra el débito, el pago de $400.000
     * queda (el cliente queda con saldo a favor de $400.000) y no se crea ningún movimiento de caja.
     *
     * @test
     */
    public function test_anular_venta_cc_deja_el_anticipo_a_favor()
    {
        $venta = $this->vender_con_anticipo();

        $this->assertEqualsWithDelta(self::SALDO, $this->saldo_del_escenario(), self::DELTA);

        $pago_id = (int) $this->pagos_al_vender_de($venta)->first()->id;

        $marca = $this->max_id_movimiento_caja();

        $respuesta = $this->deleteJson('api/sale/'.$venta->id);

        $this->registrar_movimientos_caja_nuevos($marca);

        $this->assertEquals(200, $respuesta->getStatusCode(), 'DELETE api/sale devolvió '.$respuesta->getStatusCode().'. Cuerpo: '.$respuesta->getContent());

        // El débito desaparece; el pago queda.
        $this->assertEquals(0, CurrentAcount::where('sale_id', $venta->id)->whereNull('haber')->count(), 'El débito se borra.');

        $pago = CurrentAcount::find($pago_id);

        $this->assertNotNull($pago, 'El pago de $400.000 queda.');
        $this->assertEqualsWithDelta(self::ANTICIPO, (float) $pago->haber, self::DELTA);
        $this->assertEqualsWithDelta(-self::ANTICIPO, $this->saldo_del_escenario(), self::DELTA, 'El cliente queda con $400.000 a favor.');

        // Ningún movimiento de caja nuevo: lo cobrado no sale de la caja al anular.
        $this->assertEquals($marca, $this->max_id_movimiento_caja(), 'No se crea ningún movimiento de caja.');

        // El anticipo sigue siendo plata recibida el lunes.
        $this->assertEqualsWithDelta(self::ANTICIPO, $this->cobranzas_cc(self::LUNES), self::DELTA);
    }

    /**
     * (g) Otro dueño en la misma base con la opción apagada: su venta pendiente no aparece en su
     * lunes, y la opción del primer comercio no hace que se vea la venta del otro.
     *
     * @test
     */
    public function test_otro_negocio_no_cambia()
    {
        $otro_dueno = User::create([
            'name'     => 'zz Otro comercio de cobros por entregar',
            'email'    => 'zz-otro-comercio-cobros-'.uniqid().'@example.test',
            'password' => bcrypt('secreto-de-prueba'),
        ]);

        // La venta pendiente del otro comercio (contado, entrega el miércoles), cargada el lunes.
        $venta_ajena = Sale::forceCreate([
            'user_id'                    => $otro_dueno->id,
            'num'                        => 1,
            'total'                      => self::TOTAL,
            'sub_total'                  => self::TOTAL,
            'terminada'                  => 0,
            'fecha_entrega'              => self::MIERCOLES,
            'save_current_acount'        => 0,
            'omitir_en_cuenta_corriente' => 1,
            'moneda_id'                  => 1,
            'created_at'                 => self::LUNES.' 10:00:00',
            'updated_at'                 => self::LUNES.' 10:00:00',
        ]);

        // Su opción sigue apagada (la del primer comercio es la que se prendió en setUp).
        $this->assertSame(0, $this->valor_de_la_opcion($otro_dueno->id), 'El otro comercio tiene la opción apagada.');

        // Visto como el otro comercio: su lunes no cuenta la venta pendiente.
        $this->actuar_como($otro_dueno);

        $this->assertEqualsWithDelta(0, $this->cobros_mostrador(self::LUNES), self::DELTA, 'Con la opción apagada, su venta pendiente no cuenta.');
        $this->assertNotContains($venta_ajena->id, $this->ids_de_ventas_del(self::LUNES));
        $this->assertEqualsWithDelta(0, $this->caja_vieja(self::LUNES), self::DELTA);

        // Visto como el primer comercio (opción prendida): cuenta lo suyo y NO la venta ajena.
        $this->actuar_como($this->dueno);

        $propia = $this->vender_contado_pendiente(self::TOTAL);

        $this->assertEqualsWithDelta(self::TOTAL, $this->cobros_mostrador(self::LUNES), self::DELTA, 'Sólo su propio millón, no el del otro comercio.');

        $ids = $this->ids_de_ventas_del(self::LUNES);

        $this->assertContains($propia->id, $ids);
        $this->assertNotContains($venta_ajena->id, $ids, 'La venta del otro comercio no se mezcla.');

        // Y la opción del otro comercio sigue apagada: nada de lo anterior la tocó.
        $this->assertSame(0, $this->valor_de_la_opcion($otro_dueno->id));
        $this->assertSame(1, DB::table('sales')->where('id', $venta_ajena->id)->where('terminada', 0)->count(), 'Su venta sigue pendiente.');
    }

    /**
     * Crea un empleado del comercio (sin permisos especiales): sólo hace falta su id para fechar
     * ventas a su nombre.
     *
     * @param  string  $etiqueta
     * @return \App\Models\User
     */
    protected function crear_empleado($etiqueta)
    {
        return User::create([
            'name'     => 'zz Empleado '.$etiqueta.' de cobros por entregar',
            'email'    => 'zz-empleado-'.strtolower($etiqueta).'-cobros-'.uniqid().'@example.test',
            'password' => bcrypt('secreto-de-prueba'),
            'owner_id' => $this->dueno->id,
        ]);
    }
}
