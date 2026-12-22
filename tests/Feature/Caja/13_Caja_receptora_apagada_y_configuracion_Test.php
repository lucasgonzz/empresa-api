<?php

namespace Tests\Feature\Caja;

use App\Models\Caja;

/**
 * Misión soporte-t249-m84 — la opción «recibe transferencias de empleados» apagada y su configuración.
 *
 * Cubre CA1 (apagada = idéntico a hoy), CA2 (valor inicial), CA3 (sólo dueño/administrador la cambian)
 * y CA14 (el detalle de una caja de otro dueño ya no se filtra).
 *
 * @group caja
 */
class Caja_receptora_apagada_y_configuracion_Test extends CajaReceptoraTestCase
{
    /**
     * CA1: con la opción apagada en todas las cajas nada cambia: Brisa no puede mandar a la Principal (403 nombrándola),
     * la Principal le llega sin saldo y con `recibe_transferencias_de_empleados = false`, y el dueño sí transfiere.
     *
     * @test
     * @return void
     */
    public function test_apagada_rechaza_como_siempre_y_no_cambia_el_catalogo()
    {
        $this->actuar_como($this->brisa);
        $antes = $this->foto();

        $response = $this->post_transferencia($this->caja_a->id, $this->caja_principal->id, self::MONTO_A_PRINCIPAL);

        $this->assert_403_no_operable($response, [$this->caja_principal], 'Brisa A→Principal con la opción apagada');
        $this->assertSame($antes, $this->foto(), 'El rechazo no escribe nada.');

        // El catálogo de cajas de Brisa: la Principal viene sin saldos, sin verla en Tesorería y con la opción en false.
        $fila = $this->fila_de_caja_en_listado($this->caja_principal);

        $this->assertNotNull($fila, 'La Principal sigue en el catálogo de cajas de Brisa.');
        $this->assertFalse($fila['ve_en_tesoreria']);
        $this->assertNull($fila['saldo_contable']);
        $this->assertNull($fila['saldo']);
        $this->assertArrayHasKey('recibe_transferencias_de_empleados', $fila, 'El catálogo expone la opción nueva.');
        $this->assertSame(false, $fila['recibe_transferencias_de_empleados']);

        // El dueño transfiere como siempre.
        $this->actuar_como($this->owner);

        $this->post_transferencia($this->caja_a->id, $this->caja_principal->id, self::MONTO_A_PRINCIPAL)->assertStatus(201);
    }

    /**
     * CA2: una caja creada «antes» (sin tocar la columna) y una creada por POST api/caja sin la clave arrancan apagadas,
     * y la migración declara `default(false)` con la guarda `Schema::hasColumn`.
     *
     * @test
     * @return void
     */
    public function test_cajas_viejas_y_nuevas_arrancan_apagadas()
    {
        // Caja «vieja»: se crea como en m81, sin mencionar la columna.
        $vieja = $this->crear_caja_sin_apertura('Caja vieja', null, 0);

        $this->assertSame(false, $vieja->fresh()->recibe_transferencias_de_empleados, 'Una caja creada sin la clave queda apagada.');

        // Caja nueva por la API del dueño, sin la clave.
        $this->actuar_como($this->owner);

        $response = $this->postJson('api/caja', [
            'name'      => 'Caja nueva ' . $this->sufijo,
            'moneda_id' => 1,
        ])->assertStatus(201);

        $this->assertSame(false, $response->json('model.recibe_transferencias_de_empleados'), 'La respuesta del alta trae la opción apagada.');
        $this->assertSame(false, Caja::find($response->json('model.id'))->recibe_transferencias_de_empleados);

        // La migración: archivo con el nombre acordado, default false y guarda hasColumn.
        $ruta = base_path('database/migrations/2026_12_31_120000_add_recibe_transferencias_de_empleados_to_cajas_table.php');

        $this->assertFileExists($ruta, 'Falta la migración de la opción.');

        $contenido = file_get_contents($ruta);

        $this->assertStringContainsString("boolean('recibe_transferencias_de_empleados')->default(false)", $contenido);
        $this->assertStringContainsString('Schema::hasColumn', $contenido);
        $this->assertStringNotContainsString('foreign', $contenido, 'Sin foreign keys.');
    }

    /**
     * CA3: sólo el dueño o un administrador cambian la opción; un empleado no, ni al editar ni al crear.
     *
     * @test
     * @return void
     */
    public function test_solo_dueno_o_admin_cambia_la_opcion()
    {
        // El dueño la enciende.
        $this->actuar_como($this->owner);

        $this->putJson('api/caja/' . $this->caja_principal->id, $this->cuerpo_de_edicion($this->caja_principal, true))->assertStatus(200);
        $this->assertSame(1, $this->flag_de($this->caja_principal), 'El dueño la enciende.');

        // Un administrador (admin_access) la apaga.
        $this->actuar_como($this->admin_empleada);

        $this->putJson('api/caja/' . $this->caja_principal->id, $this->cuerpo_de_edicion($this->caja_principal, false))->assertStatus(200);
        $this->assertSame(0, $this->flag_de($this->caja_principal), 'El administrador la apaga.');

        // Brisa no puede encenderla: 403 con el mensaje de siempre y la columna no cambia.
        $this->actuar_como($this->brisa);

        $response = $this->putJson('api/caja/' . $this->caja_principal->id, $this->cuerpo_de_edicion($this->caja_principal, true));

        $response->assertStatus(403);
        $this->assertStringContainsString('Sólo el dueño o un administrador puede editar o eliminar cajas', $response->json('message'));
        $this->assertSame(0, $this->flag_de($this->caja_principal), 'Brisa no cambia la opción.');

        // Brisa tampoco puede crear una caja ya encendida: la caja se crea (o no) pero queda apagada.
        $creada = $this->postJson('api/caja', [
            'name'                               => 'Caja de Brisa ' . $this->sufijo,
            'moneda_id'                          => 1,
            'recibe_transferencias_de_empleados' => true,
        ]);

        if ($creada->getStatusCode() === 201) {
            $this->assertSame(0, $this->flag_de(Caja::find($creada->json('model.id'))), 'Una caja creada por un empleado queda apagada.');
        }

    }

    /**
     * CA3 (bis): un PUT del dueño SIN la clave no cambia la opción (una SPA vieja no la apaga).
     *
     * @test
     * @return void
     */
    public function test_put_sin_la_clave_no_la_apaga()
    {
        $this->encender_receptora();

        $this->actuar_como($this->owner);

        $this->putJson('api/caja/' . $this->caja_principal->id, $this->cuerpo_de_edicion($this->caja_principal, null))->assertStatus(200);

        $this->assertSame(1, $this->flag_de($this->caja_principal), 'Sin la clave en el pedido la opción queda como estaba.');
    }

    /**
     * CA14: el detalle de una caja de OTRO dueño da 404 (hoy 200 con su saldo); el de una caja propia sigue igual.
     *
     * @test
     * @return void
     */
    public function test_detalle_de_caja_de_otro_dueno_da_404()
    {
        $this->actuar_como($this->owner);

        $response = $this->getJson('api/caja/' . $this->caja_otro_dueno->id);

        $response->assertStatus(404);
        $this->assertSame(self::MENSAJE_CAJA_FUERA_DE_CUENTA, $response->json('message'));
        $this->assertNull($response->json('model.saldo'), 'No se filtra el saldo de la caja ajena.');

        $propia = $this->getJson('api/caja/' . $this->caja_a->id)->assertStatus(200);

        $this->assertEquals(self::SALDO_CAJA_A, $propia->json('model.saldo'), 'El dueño sigue viendo el detalle de su caja.');
    }

    /**
     * CA3 (ter): la actualización masiva genérica (`PUT api/update/caja`) no es una puerta trasera: un empleado no
     * administrador no puede encender la opción por ahí (422, nada encolado, columna intacta) y el dueño conserva
     * el comportamiento de siempre (200 y la actualización queda encolada).
     *
     * @test
     * @return void
     */
    public function test_actualizacion_masiva_de_cajas_solo_dueno_o_admin()
    {
        $cuerpo = [
            'from_filter' => false,
            'models_id'   => [$this->caja_principal->id],
            'update_form' => [
                ['type' => 'checkbox', 'key' => 'recibe_transferencias_de_empleados', 'value' => 1],
            ],
        ];

        $antes = \App\Models\MasiveUpdate::count();

        // Brisa (empleada no administradora): rechazada antes de buscar o encolar nada.
        $this->actuar_como($this->brisa);

        $response = $this->putJson('api/update/caja', $cuerpo);

        $response->assertStatus(422);
        $this->assertSame('Sólo el dueño o un administrador puede modificar cajas.', $response->json('message'));
        $this->assertSame(0, $this->flag_de($this->caja_principal), 'La opción no cambia.');
        $this->assertSame($antes, \App\Models\MasiveUpdate::count(), 'No se encola ninguna actualización masiva.');

        // El dueño sigue pudiendo: se acepta y se encola como hoy.
        $this->actuar_como($this->owner);

        $this->putJson('api/update/caja', $cuerpo)->assertStatus(200);
        $this->assertSame($antes + 1, \App\Models\MasiveUpdate::count(), 'El dueño encola su actualización.');
    }
}
