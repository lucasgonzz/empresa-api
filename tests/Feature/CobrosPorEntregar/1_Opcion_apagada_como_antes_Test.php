<?php

namespace Tests\Feature\CobrosPorEntregar;

use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Archivo 1 — CA1: con la opción APAGADA (estado de fábrica) todo se comporta como antes.
 *
 * Es la red de seguridad de "como antes": estos tests fijan el comportamiento que HOY tiene el
 * sistema y tienen que seguir pasando después de implementar la misión. Por eso pasan HOY, salvo
 * `test_la_opcion_nace_apagada`, que mira la columna nueva y falla porque todavía no existe.
 *
 * El comportamiento fijado, medido en la causa del ticket #211 (San Cayetano):
 *   - una venta con fecha de entrega queda `terminada = 0` y NO cuenta en Ventas del día, Flujo de
 *     caja ni caja vieja hasta que se marca entregada;
 *   - al marcarla entregada "vuelve al día de ayer": cuenta en el día en que se CARGÓ (`created_at`);
 *   - "Cobrar una parte ahora" sigue exigiendo un programa de puntos que filtre por medio de pago.
 *
 * @group cobros_por_entregar
 */
class Opcion_apagada_como_antes_Test extends CobrosPorEntregarTestCase
{
    /**
     * Venta de contado de $1.000.000 en efectivo con entrega el miércoles, cargada el lunes: el lunes
     * no cuenta nada en las tres superficies hasta que se entrega; tras entregarla el miércoles el
     * millón aparece en el LUNES (fecha de carga) y el miércoles sigue en cero.
     *
     * @test
     */
    public function test_venta_de_contado_pendiente_aparece_recien_al_entregar_como_hoy()
    {
        $this->en_lunes();

        $venta = $this->vender_contado_pendiente(self::TOTAL);

        // Cargada y pendiente: el lunes no ve nada de plata.
        $this->assertEqualsWithDelta(0, $this->cobros_mostrador(self::LUNES), self::DELTA, 'Flujo de caja del lunes: la venta pendiente no cuenta.');
        $this->assertEqualsWithDelta(0, $this->total_ingresos(self::LUNES), self::DELTA);
        $this->assertNotContains($venta->id, $this->ids_de_ventas_del(self::LUNES), 'Ventas del lunes: la venta pendiente no aparece.');
        $this->assertEqualsWithDelta(0, $this->caja_vieja(self::LUNES), self::DELTA, 'Caja vieja del lunes: la venta pendiente no cuenta.');

        // Sí sigue en Por entregar y en la ruta del miércoles.
        $this->assertContains($venta->id, $this->ids_por_entregar());
        $this->assertContains($venta->id, $this->ids_de_la_ruta_del_miercoles());

        // El miércoles se entrega.
        $this->en_miercoles();
        $this->marcar_entregada($venta);

        $this->assertEquals(1, (int) $venta->fresh()->terminada);

        // Comportamiento previo fijado: el millón "vuelve" al día de la carga.
        $this->assertEqualsWithDelta(self::TOTAL, $this->cobros_mostrador(self::LUNES), self::DELTA, 'Tras entregar, el millón aparece en el lunes (día de carga).');
        $this->assertContains($venta->id, $this->ids_de_ventas_del(self::LUNES), 'Tras entregar, Ventas del lunes la incluye.');
        $this->assertEqualsWithDelta(self::TOTAL, $this->caja_vieja(self::LUNES), self::DELTA, 'Tras entregar, la caja vieja del lunes suma el millón.');

        // Y el día de la entrega no suma nada.
        $this->assertEqualsWithDelta(0, $this->cobros_mostrador(self::MIERCOLES), self::DELTA);
        $this->assertEqualsWithDelta(0, $this->caja_vieja(self::MIERCOLES), self::DELTA);
    }

    /**
     * Una venta sin fecha de entrega nace terminada y cuenta el día de carga, igual que hoy.
     *
     * @test
     */
    public function test_venta_sin_fecha_de_entrega_cuenta_el_dia_de_carga()
    {
        $this->en_lunes();

        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            self::TOTAL
        );

        $this->assertEquals(1, (int) $venta->terminada, 'Sin fecha de entrega la venta nace terminada.');

        $this->assertEqualsWithDelta(self::TOTAL, $this->cobros_mostrador(self::LUNES), self::DELTA);
        $this->assertContains($venta->id, $this->ids_de_ventas_del(self::LUNES));
        $this->assertEqualsWithDelta(self::TOTAL, $this->caja_vieja(self::LUNES), self::DELTA);

        // Un día distinto no la ve.
        $this->assertEqualsWithDelta(0, $this->cobros_mostrador(self::MIERCOLES), self::DELTA);
    }

    /**
     * Sin programa de puntos que filtre por medio de pago, "Cobrar una parte ahora" sigue rechazado
     * con el 422 de hoy: `cobro_al_vender_invalido`, el mensaje de siempre y NADA escrito.
     *
     * @test
     */
    public function test_cobro_al_vender_sin_puntos_sigue_rechazado()
    {
        $this->en_lunes();

        $fila = $this->fila_de_cobro(TestingFerreteriaSeeder::PAGO_EFECTIVO, self::ANTICIPO);

        $antes = $this->foto_de_plata();
        $marca = $this->max_id_movimiento_caja();

        $respuesta = $this->postear_venta_cc([$fila]);

        $respuesta->assertStatus(422);

        $cuerpo = json_decode($respuesta->getContent(), true);

        $this->assertTrue((bool) ($cuerpo['cobro_al_vender_invalido'] ?? false), 'El 422 trae cobro_al_vender_invalido:true. Cuerpo: '.$respuesta->getContent());
        $this->assertSame(self::MENSAJE_SIN_PROGRAMA, $cuerpo['message']);

        $this->assertEquals($antes, $this->foto_de_plata(), 'El 422 no puede dejar venta, débito, pago ni movimiento.');
        $this->assertEquals($marca, $this->max_id_movimiento_caja());
    }

    /**
     * CA1 — la columna existe como booleana NOT NULL con default 0; ningún usuario la tiene
     * prendida; el dueño del fixture y un dueño dado de alta ahora nacen con la opción apagada.
     *
     * Falla HOY porque la columna `users.cobros_por_entregar_en_fecha_de_cobro` todavía no existe.
     *
     * @test
     */
    public function test_la_opcion_nace_apagada()
    {
        $this->assertTrue(
            Schema::hasColumn('users', self::COLUMNA),
            'La migración tiene que crear users.'.self::COLUMNA.'.'
        );

        $columna = DB::selectOne(
            "SELECT COLUMN_DEFAULT AS por_defecto, DATA_TYPE AS tipo, IS_NULLABLE AS nulable FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = ?",
            [self::COLUMNA]
        );

        $this->assertNotNull($columna, 'La columna tiene que existir en la base.');
        $this->assertSame('tinyint', strtolower($columna->tipo), 'Es booleana.');
        $this->assertSame('0', (string) $columna->por_defecto, 'Default apagada.');
        $this->assertSame('NO', strtoupper($columna->nulable), 'No admite null: apagada es 0, no "sin definir".');

        $this->assertSame(0, DB::table('users')->where(self::COLUMNA, '!=', 0)->count(), 'Ningún comercio existente nace con la opción prendida.');
        $this->assertSame(0, $this->valor_de_la_opcion($this->dueno->id), 'El dueño del fixture la tiene apagada.');

        // Un dueño dado de alta ahora (sin owner_id) también nace apagado.
        $nuevo = User::create([
            'name'     => 'zz Comercio nuevo de cobros por entregar',
            'email'    => 'zz-cobros-por-entregar-'.uniqid().'@example.test',
            'password' => bcrypt('secreto-de-prueba'),
        ]);

        $this->assertSame(0, $this->valor_de_la_opcion($nuevo->id), 'Un dueño nuevo nace con la opción apagada.');

        // El modelo la expone como booleano apagado.
        $modelo = User::find($this->dueno->id)->toArray();

        $this->assertArrayHasKey(self::COLUMNA, $modelo, 'El modelo del usuario expone la opción.');
        $this->assertEquals(0, (int) $modelo[self::COLUMNA]);
    }
}
