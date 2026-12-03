<?php

namespace Tests\Feature\AvisoPrecioCompras;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aviso de precio en compras - umbral configurable (CA12).
 *
 * El dueño elige desde Configuracion el porcentaje que dispara el aviso (`users.umbral_aviso_precio_porcentaje`,
 * 10 por defecto). Lo guarda `PUT api/user/{id}` solo si es el dueño y solo si la clave viene; los
 * valores fuera de 0,01 a 1000 se ignoran.
 *
 * 🔴 Rojo esperado ANTES de construir: falta la columna `users.umbral_aviso_precio_porcentaje`.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Umbral_configurable_Test extends AvisoPrecioComprasTestCase
{
    /** Columna del umbral en el usuario dueño. */
    const COLUMNA = 'umbral_aviso_precio_porcentaje';

    /**
     * Falla con un mensaje claro si la migracion todavia no corrio.
     *
     * @return void
     */
    protected function assert_columna_del_umbral()
    {
        $this->assertTrue(
            Schema::hasColumn('users', self::COLUMNA),
            'Falta la columna users.' . self::COLUMNA . ' (la migracion de la mision no existe todavia).'
        );
    }

    /**
     * Umbral guardado del dueño, leido de la base.
     *
     * @return float
     */
    protected function umbral_en_base()
    {
        return (float) DB::table('users')->where('id', $this->owner->id)->value(self::COLUMNA);
    }

    /**
     * CA12: el dueño lo guarda (20 -> 20,00 y CA1 deja de superar el umbral), un empleado no lo cambia y
     * un guardado sin la clave no lo toca.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_umbral_dueno_empleado_y_sin_clave()
    {
        $this->assert_columna_del_umbral();

        $this->assertEqualsWithDelta(10.00, $this->umbral_en_base(), 0.001, 'El umbral por defecto es 10.');

        /* El dueño lo sube a 20. */
        $payload = $this->owner->fresh()->toArray();
        $payload[self::COLUMNA] = 20;

        $this->putJson('api/user/' . $this->owner->id, $payload)->assertStatus(200);

        $this->assertEqualsWithDelta(20.00, $this->umbral_en_base(), 0.001, 'El dueño guarda su umbral.');

        /* Con umbral 20, el +11,11 % del azucar ya no supera. */
        $azucar = $this->azucar();

        $respuesta = $this->pedir_avisos([$this->renglon($azucar, 1500)]);

        $respuesta->assertStatus(200);

        $this->assertEquals(20, (float) $respuesta->json('umbral'));

        $fila = $this->fila($respuesta, $azucar->id);

        $this->assertEqualsWithDelta(11.11, (float) $fila['variacion_porcentaje'], 0.001);
        $this->assertFalse($fila['supera_umbral'], '11,11 % no supera el 20 %.');

        /* Un empleado administrador guarda el formulario con otro valor: el del dueño no se mueve. */
        $empleado = $this->crear_empleado(1);

        /* El guard de Sanctum guarda al usuario de la peticion anterior: se lo olvida para que mande el empleado. */
        app('auth')->forgetGuards();

        $this->actingAs($empleado, 'web');

        $payload_empleado = $empleado->fresh()->toArray();
        $payload_empleado[self::COLUMNA] = 50;

        $this->putJson('api/user/' . $empleado->id, $payload_empleado)->assertStatus(200);

        $this->assertEqualsWithDelta(20.00, $this->umbral_en_base(), 0.001, 'Un empleado no cambia el umbral del comercio.');

        app('auth')->forgetGuards();

        $this->actingAs($this->owner->fresh(), 'web');

        /* Guardado del dueño SIN la clave: no se toca. */
        DB::table('users')->where('id', $this->owner->id)->update([self::COLUMNA => 15]);

        $sin_clave = $this->owner->fresh()->toArray();
        unset($sin_clave[self::COLUMNA]);

        $this->putJson('api/user/' . $this->owner->id, $sin_clave)->assertStatus(200);

        $this->assertEqualsWithDelta(15.00, $this->umbral_en_base(), 0.001, 'Sin la clave en el pedido el umbral queda como estaba.');
    }

    /**
     * CA12 (borde): los valores fuera de 0,01 a 1000 se ignoran.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_umbral_fuera_de_rango_se_ignora()
    {
        $this->assert_columna_del_umbral();

        DB::table('users')->where('id', $this->owner->id)->update([self::COLUMNA => 15]);

        foreach ([0, -3, 1001, 'abc'] as $invalido) {

            $payload = $this->owner->fresh()->toArray();
            $payload[self::COLUMNA] = $invalido;

            $this->putJson('api/user/' . $this->owner->id, $payload)->assertStatus(200);

            $this->assertEqualsWithDelta(
                15.00,
                $this->umbral_en_base(),
                0.001,
                'El valor ' . var_export($invalido, true) . ' esta fuera de rango y se ignora.'
            );
        }

        /* Los extremos validos si se guardan. */
        foreach ([0.01, 1000] as $valido) {

            $payload = $this->owner->fresh()->toArray();
            $payload[self::COLUMNA] = $valido;

            $this->putJson('api/user/' . $this->owner->id, $payload)->assertStatus(200);

            $this->assertEqualsWithDelta($valido, $this->umbral_en_base(), 0.001);
        }
    }
}
