<?php

namespace Tests\Feature\Caja;

use App\Models\MovimientoEntreCaja;
use Illuminate\Support\Facades\DB;

/**
 * Misión soporte-t249-m84 — lo que la caja receptora NO permite aunque la opción esté encendida:
 * pedidos manipulados, cajas ajenas o cerradas, gastos, movimientos manuales, consultas y edición del envío.
 *
 * Cubre CA7, CA8, CA9 y CA10. Cada rechazo se prueba contra `foto()`: no se escribe nada.
 *
 * @group caja
 */
class Caja_receptora_rechazos_Test extends CajaReceptoraTestCase
{
    /**
     * CA7: con la opción encendida, Brisa sigue sin poder usar cajas ajenas como origen, la receptora como origen,
     * un destino que no es receptor, cajas de otra cuenta ni cajas cerradas; en todos los casos no se escribe nada.
     *
     * @test
     * @return void
     */
    public function test_origen_destino_cuenta_y_cierre_invalidos_no_escriben()
    {
        $this->encender_receptora();

        $this->actuar_como($this->brisa);

        $ajena = $this->caja_otro_dueno->id;

        $casos = [
            'origen ajeno (Caja B)'                  => [$this->caja_b->id, $this->caja_principal->id, 'no_operable', [$this->caja_b]],
            'origen = la receptora'                  => [$this->caja_principal->id, $this->caja_a->id, 'no_operable', [$this->caja_principal]],
            'destino ajeno que no es receptor'       => [$this->caja_a->id, $this->caja_b->id, 'no_operable', [$this->caja_b]],
            'destino de otro dueño'                  => [$this->caja_a->id, $ajena, 'inexistente', $ajena],
            'origen de otro dueño'                   => [$ajena, $this->caja_principal->id, 'inexistente', $ajena],
        ];

        foreach ($casos as $nombre => $caso) {

            list($origen_id, $destino_id, $tipo, $esperado) = $caso;

            $antes = $this->foto();

            $response = $this->post_transferencia($origen_id, $destino_id, self::MONTO_A_PRINCIPAL);

            if ($tipo === 'no_operable') {
                $this->assert_403_no_operable($response, $esperado, $nombre);
            } else {
                $this->assert_422_inexistente($response, $esperado, $nombre);
            }

            $this->assertSame($antes, $this->foto(), $nombre . ': no puede escribir nada.');
        }

        // Receptora cerrada: 422 «cerrada o sin apertura vigente».
        $this->actuar_como($this->owner);
        $this->putJson('api/cerrar-caja/' . $this->caja_principal->id)->assertStatus(200);

        $this->actuar_como($this->brisa);
        $antes = $this->foto();

        $response = $this->post_transferencia($this->caja_a->id, $this->caja_principal->id, self::MONTO_A_PRINCIPAL);

        $response->assertStatus(422);
        $this->assertStringContainsString('está cerrada o no tiene una apertura vigente', (string) $response->json('message'));
        $this->assertStringContainsString($this->caja_principal->name, (string) $response->json('message'));
        $this->assertSame($antes, $this->foto(), 'Receptora cerrada: no escribe nada.');

        // Origen cerrado (con la receptora abierta de nuevo): mismo 422.
        $this->actuar_como($this->owner);
        $this->putJson('api/abrir-caja/' . $this->caja_principal->id)->assertStatus(200);
        $this->putJson('api/cerrar-caja/' . $this->caja_a->id)->assertStatus(200);

        $this->actuar_como($this->brisa);
        $antes = $this->foto();

        $response = $this->post_transferencia($this->caja_a->id, $this->caja_principal->id, self::MONTO_A_PRINCIPAL);

        $response->assertStatus(422);
        $this->assertStringContainsString('está cerrada o no tiene una apertura vigente', (string) $response->json('message'));
        $this->assertSame($antes, $this->foto(), 'Origen cerrado: no escribe nada.');
    }

    /**
     * CA7 (bis): un empleado sin el permiso `movimiento_entre_caja.store` recibe 403 aunque la opción esté encendida.
     *
     * @test
     * @return void
     */
    public function test_sin_permiso_da_403()
    {
        $this->encender_receptora();

        $sin_permiso = $this->crear_empleado('Sinpermiso', $this->direccion_a->id, 0);
        $this->caja_a->treasury_users()->attach($sin_permiso->id);

        $this->actuar_como($sin_permiso);
        $antes = $this->foto();

        $response = $this->post_transferencia($this->caja_a->id, $this->caja_principal->id, self::MONTO_A_PRINCIPAL);

        $response->assertStatus(403);
        $this->assertSame('No tenés permiso para crear movimientos entre cajas. Pedíselo al dueño.', $response->json('message'));
        $this->assertSame($antes, $this->foto(), 'Sin permiso no se escribe nada.');
    }

    /**
     * CA8: importes inválidos, ids mal formados y monedas distintas dan 422 con mensaje claro y sin escribir.
     *
     * @test
     * @return void
     */
    public function test_importe_ids_y_moneda_manipulados_dan_422()
    {
        $this->encender_receptora();

        $this->actuar_como($this->brisa);

        // Importes: cero, negativo, texto y ausente.
        foreach ([0, -300, 'abc', null] as $importe) {

            $antes = $this->foto();

            $cuerpo = [
                'from_caja_id' => $this->caja_a->id,
                'to_caja_id'   => $this->caja_principal->id,
            ];

            if (!is_null($importe)) {
                $cuerpo['amount'] = $importe;
            }

            $response = $this->postJson('api/movimiento-entre-caja', $cuerpo);

            $response->assertStatus(422);
            $this->assertSame(self::MENSAJE_IMPORTE_INVALIDO, $response->json('message'), 'Importe ' . var_export($importe, true) . '.');
            $this->assertSame($antes, $this->foto(), 'Importe ' . var_export($importe, true) . ': no escribe nada.');
        }

        // Ids mal formados en el destino: «{id}abc» y [id].
        foreach (['"{id}abc"' => $this->caja_principal->id . 'abc', '[id]' => [$this->caja_principal->id]] as $nombre => $destino) {

            $antes = $this->foto();

            $response = $this->postJson('api/movimiento-entre-caja', [
                'from_caja_id' => $this->caja_a->id,
                'to_caja_id'   => $destino,
                'amount'       => self::MONTO_A_PRINCIPAL,
            ]);

            $response->assertStatus(422);
            $this->assertSame(self::MENSAJE_CAJAS_DE_TRANSFERENCIA, $response->json('message'), 'Destino ' . $nombre . '.');
            $this->assertSame($antes, $this->foto(), 'Destino ' . $nombre . ': no escribe nada.');
        }

        // Monedas distintas: la Principal pasa a moneda 2.
        DB::table('cajas')->where('id', $this->caja_principal->id)->update(['moneda_id' => 2]);

        $antes = $this->foto();

        $response = $this->post_transferencia($this->caja_a->id, $this->caja_principal->id, self::MONTO_A_PRINCIPAL);

        $response->assertStatus(422);
        $this->assertSame($this->mensaje_monedas_distintas($this->caja_a, $this->caja_principal), $response->json('message'));
        $this->assertSame($antes, $this->foto(), 'Monedas distintas: no escribe nada.');
    }

    /**
     * CA8 (bis): los campos que el cliente no manda a mano (`employee_id`, `user_id`, `num`) se ignoran: el servidor guarda
     * al empleado real, la cuenta real y un número propio.
     *
     * @test
     * @return void
     */
    public function test_campos_inyectados_se_ignoran()
    {
        $this->encender_receptora();

        $this->actuar_como($this->brisa);

        // Nota: el plan manda `num = 1`; se usa un número improbable para que no coincida con el que asigna el servidor por casualidad.
        $num_inyectado = 987654;

        $response = $this->postJson('api/movimiento-entre-caja', [
            'from_caja_id' => $this->caja_a->id,
            'to_caja_id'   => $this->caja_principal->id,
            'amount'       => self::MONTO_A_PRINCIPAL,
            'employee_id'  => $this->beto->id,
            'user_id'      => $this->otro_dueno->id,
            'num'          => $num_inyectado,
        ]);

        $response->assertStatus(201);

        $guardada = MovimientoEntreCaja::findOrFail($response->json('model.id'));

        $this->assertEquals($this->brisa->id, $guardada->employee_id, 'Se guarda el empleado real, no el inyectado.');
        $this->assertEquals($this->owner->id, $guardada->user_id, 'Se guarda la cuenta real, no la inyectada.');
        $this->assertNotEquals($num_inyectado, $guardada->num, 'El número lo asigna el servidor.');
    }

    /**
     * CA9: la receptora sólo sirve de DESTINO de transferencias: Brisa no puede usarla en gastos ni movimientos manuales,
     * ni consultar sus aperturas, movimientos, liquidaciones, ni abrirla o cerrarla. Nada se escribe.
     *
     * @test
     * @return void
     */
    public function test_receptora_no_sirve_para_gastos_movimientos_ni_consultas()
    {
        $this->encender_receptora();

        $apertura_id = $this->caja_principal->current_apertura_caja_id;

        $this->actuar_como($this->brisa);
        $antes = $this->foto();

        $this->post_gasto([$this->fila_de_pago($this->caja_principal, 10)])->assertStatus(403);

        $this->postJson('api/movimiento-caja', [
            'concepto_movimiento_caja_id' => \App\Models\MovimientoCaja::CONCEPTO_VARIOS,
            'egreso'                      => 10,
            'notas'                       => 'retiro de Brisa de la receptora',
            'caja_id'                     => $this->caja_principal->id,
        ])->assertStatus(403);

        $this->getJson('api/apertura-caja/' . $this->caja_principal->id)->assertStatus(403);
        $this->getJson('api/movimiento-caja/' . $apertura_id)->assertStatus(403);
        $this->getJson('api/caja/' . $this->caja_principal->id . '/liquidaciones-pendientes')->assertStatus(403);
        $this->putJson('api/abrir-caja/' . $this->caja_principal->id)->assertStatus(403);
        $this->putJson('api/cerrar-caja/' . $this->caja_principal->id)->assertStatus(403);

        $this->assertSame($antes, $this->foto(), 'Ningún intento escribe nada ni mueve saldos.');
        $this->assertEquals(self::SALDO_PRINCIPAL, $this->saldo_de($this->caja_principal));
    }

    /**
     * CA10: Brisa no edita ni borra su envío (403 porque no ve el destino): la fila, los 2 movimientos y los saldos siguen.
     *
     * @test
     * @return void
     */
    public function test_no_edita_ni_borra_su_envio()
    {
        $this->encender_receptora();

        $transferencia = $this->transferencia_de_brisa_a_principal();

        $this->putJson('api/movimiento-entre-caja/' . $transferencia->id, ['amount' => 9])->assertStatus(403);
        $this->deleteJson('api/movimiento-entre-caja/' . $transferencia->id)->assertStatus(403);

        $this->assertNotNull(MovimientoEntreCaja::find($transferencia->id), 'La fila sigue.');
        $this->assertCount(2, $this->movimientos_de_la_transferencia($transferencia->id), 'Los dos movimientos siguen.');
        $this->assertEquals(700, $this->saldo_de($this->caja_a));
        $this->assertEquals(50300, $this->saldo_de($this->caja_principal));
    }
}
