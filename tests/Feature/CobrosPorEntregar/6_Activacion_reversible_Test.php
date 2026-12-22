<?php

namespace Tests\Feature\CobrosPorEntregar;

use App\Models\CurrentAcount;
use App\Models\User;

/**
 * Archivo 6 — CA6: la activación es del DUEÑO y es reversible.
 *
 *   - La opción se prende y se apaga con `PUT api/user/{id}` (el formulario de Configuración): sólo
 *     la cambia el dueño; un empleado que guarda su propio formulario no la toca; un PUT sin la clave
 *     (la SPA anterior, o cualquier otro guardado) no la apaga.
 *   - Prender es sólo lectura: una venta pendiente cargada ANTES de prender aparece en su día de
 *     carga sin reimputar ni crear una sola fila de plata.
 *   - Apagar no borra ni reescribe nada: los pagos y movimientos registrados con la opción prendida
 *     quedan idénticos y los reportes vuelven al comportamiento de CA1.
 *
 * Fallan HOY porque la columna de la opción no existe.
 *
 * @group cobros_por_entregar
 */
class Activacion_reversible_Test extends CobrosPorEntregarTestCase
{
    /**
     * El cuerpo que manda el formulario de Configuración: el modelo del usuario entero. Por defecto
     * SIN la clave de la opción (equivale a un guardado de otro campo o a una SPA anterior).
     *
     * @param  \App\Models\User  $user
     * @param  array             $cambios  Claves a pisar o agregar (ej. la opción).
     * @return array
     */
    protected function payload_formulario($user, $cambios = [])
    {
        $payload = User::find($user->id)->toArray();

        unset($payload[self::COLUMNA]);

        return array_merge($payload, $cambios);
    }

    /**
     * Prende o apaga la opción como la haría el dueño en Configuración (endpoint real) y exige el
     * 200. Deja al dueño como usuario autenticado.
     *
     * @param  int  $valor
     * @return void
     */
    protected function configurar_como_dueno($valor)
    {
        $this->actuar_como($this->dueno);

        $this->putJson('api/user/'.$this->dueno->id, $this->payload_formulario($this->dueno, [self::COLUMNA => $valor]))
             ->assertStatus(200);

        $this->actuar_como($this->dueno);
    }

    /**
     * El dueño prende y apaga la opción; un PUT sin la clave no la apaga; un empleado no la prende
     * ni la apaga (ni siquiera guardando su propio formulario con el valor contrario).
     *
     * @test
     */
    public function test_solo_el_duenio_prende_y_un_put_sin_clave_no_apaga()
    {
        $this->assertSame(0, $this->valor_de_la_opcion($this->dueno->id), 'Parte apagada.');

        // El dueño la prende desde Configuración.
        $this->configurar_como_dueno(1);
        $this->assertSame(1, $this->valor_de_la_opcion($this->dueno->id), 'El dueño la prende.');

        // Un PUT del dueño SIN la clave no la toca.
        $this->putJson('api/user/'.$this->dueno->id, $this->payload_formulario($this->dueno))->assertStatus(200);
        $this->assertSame(1, $this->valor_de_la_opcion($this->dueno->id), 'Un PUT sin la clave no la apaga.');

        // Un empleado administrador que guarda SU formulario con la opción en 0 no apaga la del dueño.
        $empleado = User::create([
            'name'         => 'zz Empleado admin de cobros por entregar',
            'email'        => 'zz-empleado-cobros-'.uniqid().'@example.test',
            'password'     => bcrypt('secreto-de-prueba'),
            'owner_id'     => $this->dueno->id,
            'admin_access' => 1,
        ]);

        $this->actuar_como($empleado);

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [self::COLUMNA => 0]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($this->dueno->id), 'Un empleado no apaga la opción del dueño.');
        $this->assertSame(0, $this->valor_de_la_opcion($empleado->id), 'La fila del empleado no se toca.');

        // Con la opción apagada, un empleado que manda 1 tampoco la prende.
        $this->prender_opcion(0);

        $this->actuar_como($empleado);

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [self::COLUMNA => 1]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion($this->dueno->id), 'Un empleado no prende la opción del dueño.');
        $this->assertSame(0, $this->valor_de_la_opcion($empleado->id), 'La fila del empleado sigue en 0.');

        // Volver atrás es destildar: el dueño la prende y la apaga.
        $this->configurar_como_dueno(1);
        $this->assertSame(1, $this->valor_de_la_opcion($this->dueno->id));

        $this->configurar_como_dueno(0);
        $this->assertSame(0, $this->valor_de_la_opcion($this->dueno->id), 'El dueño la apaga.');
    }

    /**
     * Una venta pendiente cargada ANTES de prender: con la opción apagada no cuenta; al prenderla
     * aparece en su día de carga sin crear ni modificar una sola fila de plata (es lectura, no
     * reimputa nada); al apagarla vuelve a no contar.
     *
     * @test
     */
    public function test_venta_previa_a_prender_no_genera_filas()
    {
        $this->assertSame(0, $this->valor_de_la_opcion($this->dueno->id), 'Parte apagada.');

        $this->en_lunes();

        $contado = $this->vender_contado_pendiente(self::TOTAL);
        $a_credito = $this->vender_cc_pendiente(null, [], 500000);

        // Apagada: el lunes no cuenta nada.
        $this->assertEqualsWithDelta(0, $this->cobros_mostrador(self::LUNES), self::DELTA, 'Apagada, la venta previa no cuenta.');

        $plata_antes = $this->foto_de_plata();
        $movimientos_antes = $this->movimientos_de($contado)->toArray();
        $debito_antes = $this->debito_de($a_credito)->toArray();

        // El dueño prende la opción.
        $this->configurar_como_dueno(1);

        // Prender no creó ni cambió ninguna fila de plata.
        $this->assertEquals($plata_antes, $this->foto_de_plata(), 'Prender la opción no crea ni modifica plata (0 filas nuevas).');
        $this->assertEquals($movimientos_antes, $this->movimientos_de($contado)->toArray(), 'Sus movimientos quedan idénticos.');
        $this->assertEquals($debito_antes, $this->debito_de($a_credito)->toArray(), 'El débito de la venta a crédito queda idéntico.');

        // Prendida: la venta de contado previa aparece en su día de carga; la de crédito no es cobro.
        $this->assertEqualsWithDelta(self::TOTAL, $this->cobros_mostrador(self::LUNES), self::DELTA, 'Prendida, la venta previa cuenta el lunes.');
        $this->assertContains($contado->id, $this->ids_de_ventas_del(self::LUNES));
        $this->assertEqualsWithDelta(0, $this->cobranzas_cc(self::LUNES), self::DELTA, 'La venta a crédito sin anticipo no es una cobranza.');
        $this->assertEqualsWithDelta(self::TOTAL, $this->caja_vieja(self::LUNES), self::DELTA);

        // Se apaga: vuelve a no contar, y siguen sin tocarse las filas.
        $this->configurar_como_dueno(0);

        $this->assertEqualsWithDelta(0, $this->cobros_mostrador(self::LUNES), self::DELTA, 'Apagada otra vez, no cuenta.');
        $this->assertNotContains($contado->id, $this->ids_de_ventas_del(self::LUNES));
        $this->assertEquals($plata_antes, $this->foto_de_plata(), 'Apagar tampoco toca la plata.');
    }

    /**
     * Se apaga con cobros ya registrados bajo la opción prendida: los pagos y movimientos quedan
     * exactamente igual (mismas filas, mismos `created_at`, marca `cobro_al_vender_sale_id` intacta)
     * y los reportes vuelven al comportamiento de CA1: la venta de contado pendiente deja de contar
     * hasta que se entrega (y entonces "vuelve" al día de carga), el anticipo de cuenta corriente
     * sigue siendo plata recibida el lunes porque es un pago real.
     *
     * @test
     */
    public function test_apagar_conserva_los_cobros_y_vuelve_al_comportamiento_previo()
    {
        $this->configurar_como_dueno(1);
        $this->en_lunes();

        $contado = $this->vender_contado_pendiente(self::TOTAL);
        $con_anticipo = $this->vender_cc_pendiente(
            [$this->fila_de_cobro('Efectivo', self::ANTICIPO)],
            [],
            self::TOTAL
        );

        // Con la opción prendida el lunes tiene el millón de contado y el anticipo.
        $this->assertEqualsWithDelta(self::TOTAL, $this->cobros_mostrador(self::LUNES), self::DELTA, 'Prendida: el millón de contado.');
        $this->assertEqualsWithDelta(self::ANTICIPO, $this->cobranzas_cc(self::LUNES), self::DELTA, 'Prendida: el anticipo.');

        // Foto de las filas registradas con la opción prendida.
        $pago_antes = $this->pagos_al_vender_de($con_anticipo)->first();
        $fila_del_pago_antes = CurrentAcount::find($pago_antes->id)->toArray();
        $movimientos_contado_antes = $this->movimientos_de($contado)->toArray();
        $movimientos_anticipo_antes = \App\Models\MovimientoCaja::where('id', '>', 0)
                                        ->where('created_at', '>=', self::LUNES.' 00:00:00')
                                        ->where('created_at', '<=', self::LUNES.' 23:59:59')
                                        ->orderBy('id')->get()->toArray();
        $plata_antes = $this->foto_de_plata();

        // El dueño apaga la opción.
        $this->configurar_como_dueno(0);

        // Las filas siguen idénticas: mismo id, mismos created_at, misma marca.
        $fila_del_pago_despues = CurrentAcount::find($pago_antes->id)->toArray();

        $this->assertEquals($fila_del_pago_antes, $fila_del_pago_despues, 'El pago registrado con la opción prendida queda idéntico.');
        $this->assertEquals($con_anticipo->id, (int) $fila_del_pago_despues['cobro_al_vender_sale_id'], 'La marca del cobro al vender sigue intacta.');
        $this->assertEquals($movimientos_contado_antes, $this->movimientos_de($contado)->toArray(), 'Los movimientos de la venta de contado quedan idénticos.');
        $this->assertEquals(
            $movimientos_anticipo_antes,
            \App\Models\MovimientoCaja::where('id', '>', 0)
                ->where('created_at', '>=', self::LUNES.' 00:00:00')
                ->where('created_at', '<=', self::LUNES.' 23:59:59')
                ->orderBy('id')->get()->toArray(),
            'Todos los movimientos de caja del lunes quedan idénticos.'
        );
        $this->assertEquals($plata_antes, $this->foto_de_plata(), 'Apagar no crea, borra ni modifica plata.');

        // Los reportes vuelven a CA1: la venta de contado pendiente no cuenta, el pago real sí.
        $this->assertEqualsWithDelta(0, $this->cobros_mostrador(self::LUNES), self::DELTA, 'Apagada, la venta de contado pendiente no cuenta.');
        $this->assertNotContains($contado->id, $this->ids_de_ventas_del(self::LUNES));
        $this->assertEqualsWithDelta(self::ANTICIPO, $this->cobranzas_cc(self::LUNES), self::DELTA, 'El anticipo es un pago real: sigue contando el lunes.');
        $this->assertEqualsWithDelta(self::ANTICIPO, $this->caja_vieja(self::LUNES), self::DELTA, 'Caja vieja: sólo el pago real.');

        // Comportamiento previo: al entregar, la venta de contado "vuelve" al día de carga.
        $this->en_miercoles();
        $this->marcar_entregada($contado);

        $this->assertEqualsWithDelta(self::TOTAL, $this->cobros_mostrador(self::LUNES), self::DELTA, 'Entregada, vuelve al lunes como antes.');
        $this->assertEqualsWithDelta(0, $this->cobros_mostrador(self::MIERCOLES), self::DELTA);
    }
}
