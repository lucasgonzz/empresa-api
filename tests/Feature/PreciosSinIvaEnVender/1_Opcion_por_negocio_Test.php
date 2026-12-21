<?php

namespace Tests\Feature\PreciosSinIvaEnVender;

use App\Http\Controllers\Helpers\UserProfileChangeDescriptionHelper;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CA1 y CA2 de la misión soporte-t251-m83: la opción por negocio `users.vender_net_unit_prices`.
 *
 * Es el mismo patrón de la opción del resumen de Factura A (m75): columna boolean apagada por defecto en la
 * fila del dueño, guard en `PUT api/user/{id}` (sólo el dueño, sólo si viene la clave) y registro de cambios del
 * perfil. Estos tests FALLAN hoy porque la columna no existe.
 */
class Opcion_por_negocio_Test extends PreciosSinIvaEnVenderTestCase
{
    /**
     * Arma el cuerpo del formulario del perfil con lo que ya tiene el usuario, sin la clave de la opción nueva
     * (para controlar a mano si viaja o no).
     *
     * @param  \App\Models\User  $user     Usuario cuyo perfil se manda.
     * @param  array             $cambios  Claves a pisar o agregar.
     * @return array
     */
    protected function payload_formulario($user, $cambios = [])
    {
        $payload = User::find($user->id)->toArray();

        unset($payload[self::COLUMNA_NETA]);

        return array_merge($payload, $cambios);
    }

    /**
     * Loguea a un empleado del dueño del fixture y lo devuelve.
     *
     * @return \App\Models\User
     */
    protected function empleado_logueado()
    {
        $empleado = $this->crear_empleado();

        $this->actingAs($empleado, 'web');

        return $empleado;
    }

    /**
     * CA1: la columna existe, es boolean y nadie la tiene prendida; un usuario nuevo nace apagado y
     * `GET api/user` la expone como false.
     *
     * @return void
     */
    public function test_la_columna_existe_y_viene_apagada()
    {
        $this->assertTrue(
            Schema::hasColumn('users', self::COLUMNA_NETA),
            'Falta la columna users.'.self::COLUMNA_NETA.' (la crea la migración de la misión).'
        );

        $prendidos = DB::table('users')->where(self::COLUMNA_NETA, '!=', 0)->count();

        $this->assertSame(0, $prendidos, 'Después de migrar, ningún usuario puede tener la opción prendida.');

        $nuevo = User::create([
            'name'     => 'Usuario nuevo de precios sin IVA',
            'email'    => 'nuevo-precios-sin-iva-'.uniqid().'@example.test',
            'password' => bcrypt('secreto-de-prueba'),
        ]);

        $this->assertSame(0, $this->valor_de_la_opcion_neta($nuevo->id), 'Un usuario nuevo nace con la opción apagada.');

        // El usuario que la SPA recibe al cargar la sesión trae el atributo, en false (cast boolean).
        $respuesta = $this->getJson('api/user');

        $respuesta->assertStatus(200);

        $usuario = $respuesta->json('user');

        $this->assertIsArray($usuario, 'GET api/user tiene que devolver la clave "user".');
        $this->assertArrayHasKey(self::COLUMNA_NETA, $usuario, 'GET api/user tiene que exponer la opción.');
        $this->assertFalse($usuario[self::COLUMNA_NETA], 'Expuesta como false (boolean), no como 0 ni null.');
    }

    /**
     * CA2: el dueño la prende y la apaga con PUT api/user/{id}; la base queda en 1 y en 0.
     *
     * @return void
     */
    public function test_el_dueno_la_prende_y_la_apaga()
    {
        $this->prender_opcion_neta(false);

        $dueno = $this->comercio();

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno, [self::COLUMNA_NETA => true]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion_neta($dueno->id), 'El dueño la prende.');

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno, [self::COLUMNA_NETA => false]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion_neta($dueno->id), 'Volver atrás es destildar.');
    }

    /**
     * CA2: un PUT sin la clave no cambia la opción (la SPA vieja nunca la manda).
     *
     * @return void
     */
    public function test_sin_la_clave_no_cambia()
    {
        $dueno = $this->comercio();

        $this->prender_opcion_neta(true);

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion_neta($dueno->id), 'Sin la clave en el request la opción queda como estaba.');

        $this->prender_opcion_neta(false);

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion_neta($dueno->id), 'Sin la clave tampoco se prende sola.');
    }

    /**
     * CA2: un empleado que manda `true` no cambia la fila del dueño ni la suya (y tampoco la apaga si manda false).
     *
     * @return void
     */
    public function test_el_empleado_no_la_cambia()
    {
        $dueno = $this->comercio();

        // Dueño prendido: el empleado manda false y la opción del dueño tiene que seguir prendida.
        $this->prender_opcion_neta(true);

        $empleado = $this->empleado_logueado();

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [self::COLUMNA_NETA => false]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion_neta($dueno->id), 'La opción del dueño sigue prendida.');
        $this->assertSame(0, $this->valor_de_la_opcion_neta($empleado->id), 'La fila del empleado no se toca.');

        // Dueño apagado: el empleado manda true y no puede prenderla.
        $this->prender_opcion_neta(false);

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [self::COLUMNA_NETA => true]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion_neta($dueno->id), 'Un empleado no prende la opción del dueño.');
        $this->assertSame(0, $this->valor_de_la_opcion_neta($empleado->id), 'La fila del empleado no se toca.');
    }

    /**
     * CA2: el cambio queda en el registro de cambios del perfil con la etiqueta nueva, como booleano no/sí.
     *
     * @return void
     */
    public function test_queda_en_el_registro_de_cambios()
    {
        $this->prender_opcion_neta(false);

        $dueno = $this->comercio();

        $antes = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($dueno);

        $dueno->{self::COLUMNA_NETA} = 1;

        $despues = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($dueno);

        $lineas = UserProfileChangeDescriptionHelper::build_change_descriptions($antes, $despues, null, null);

        $encontrada = null;

        foreach ($lineas as $linea) {
            if (strpos($linea, self::ETIQUETA_NETA) !== false) {
                $encontrada = $linea;
            }
        }

        $this->assertNotNull($encontrada, 'El cambio de la opción tiene que figurar en el registro de cambios. Líneas: '.json_encode($lineas));
        $this->assertStringContainsString('de no a sí', $encontrada, 'Es un campo booleano: se muestra como no/sí.');
    }
}
