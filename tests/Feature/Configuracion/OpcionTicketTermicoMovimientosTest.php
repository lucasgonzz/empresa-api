<?php

namespace Tests\Feature\Configuracion;

use App\Http\Controllers\Helpers\UserProfileChangeDescriptionHelper;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión soporte-t249-m80 (ticket #249) — la opción por negocio `users.deposit_movement_thermal_ticket`
 * (CA1 y CA3).
 *
 * Apagada por defecto en todo usuario (existente y nuevo); la prende y apaga SÓLO el dueño desde
 * Configuración (PUT user/{id}); un empleado nunca la cambia (el modelo entero que postea el
 * formulario trae la columna de su propia fila, que vale 0); un request sin la clave no la toca;
 * y el cambio queda en el registro de cambios del perfil.
 *
 * Antes de implementar, estos tests tienen que fallar por la columna inexistente
 * (`Unknown column 'deposit_movement_thermal_ticket'`), nunca por el fixture.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados,
 * union types, promoción de constructor, readonly, enum ni #[...].
 *
 * @group configuracion
 * @group ticket_termico_movimiento
 */
class OpcionTicketTermicoMovimientosTest extends EmpresaTestCase
{
    /** Clave de la opción. */
    const CLAVE = 'deposit_movement_thermal_ticket';

    /**
     * El dueño del fixture.
     *
     * @return \App\Models\User
     */
    protected function duenio()
    {
        $user = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->assertNotNull($user, 'Falta el usuario del fixture.');

        return $user;
    }

    /**
     * Lee la columna por query, sin pasar por el cast del modelo.
     *
     * @param int $user_id
     * @return int
     */
    protected function valor($user_id)
    {
        return (int) DB::table('users')->where('id', $user_id)->value(self::CLAVE);
    }

    /**
     * Fija la opción del dueño por query directa.
     *
     * @param bool $prendida
     * @return void
     */
    protected function fijar($prendida)
    {
        DB::table('users')->where('id', $this->duenio()->id)->update([self::CLAVE => $prendida ? 1 : 0]);
    }

    /**
     * Lo que postea el formulario de Configuración: el modelo entero más los cambios, sin la clave
     * de la opción (cada test decide qué manda).
     *
     * @param \App\Models\User $user
     * @param array $cambios
     * @return array
     */
    protected function payload_formulario($user, $cambios = [])
    {
        $payload = User::find($user->id)->toArray();

        unset($payload[self::CLAVE]);

        return array_merge($payload, $cambios);
    }

    /**
     * Un empleado del dueño, logueado.
     *
     * @return \App\Models\User
     */
    protected function empleado_logueado()
    {
        $empleado = User::create([
            'name'         => 'zz Empleado ticket termico',
            'email'        => 'zz-empleado-ticket-termico@example.test',
            'password'     => bcrypt('secreto-de-prueba'),
            'owner_id'     => $this->duenio()->id,
            'admin_access' => 1,
        ]);

        Auth::forgetGuards();
        $this->actingAs($empleado, 'web');

        return $empleado;
    }

    /**
     * CA1 — todo usuario existente nace con la opción apagada, y uno nuevo también.
     *
     * @test
     */
    public function la_columna_nace_en_cero_para_todos_los_duenios()
    {
        $prendidos = DB::table('users')->where(self::CLAVE, '!=', 0)->count();

        $this->assertSame(0, $prendidos, 'Después de migrar, ningún usuario puede tener la opción prendida.');

        $nuevo = User::create([
            'name'     => 'zz Usuario nuevo del ticket termico',
            'email'    => 'zz-ticket-termico-nuevo@example.test',
            'password' => bcrypt('secreto-de-prueba'),
        ]);

        $this->assertSame(0, $this->valor($nuevo->id), 'Un usuario nuevo nace con la opción apagada.');
    }

    /**
     * CA3 — el dueño la activa y la desactiva desde el formulario (PUT user/{id}).
     *
     * @test
     */
    public function el_duenio_la_activa_y_la_desactiva()
    {
        $duenio = $this->duenio();

        $this->putJson('api/user/'.$duenio->id, $this->payload_formulario($duenio, [self::CLAVE => 1]))->assertStatus(200);

        $this->assertSame(1, $this->valor($duenio->id));

        $this->putJson('api/user/'.$duenio->id, $this->payload_formulario($duenio, [self::CLAVE => 0]))->assertStatus(200);

        $this->assertSame(0, $this->valor($duenio->id), 'Volver atrás es destildar.');
    }

    /**
     * CA3 — un empleado que guarda su formulario (con la opción en 1 o en 0) no cambia la del dueño.
     *
     * @test
     */
    public function un_empleado_no_la_cambia()
    {
        $duenio = $this->duenio();

        $this->fijar(false);

        $empleado = $this->empleado_logueado();

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [self::CLAVE => 1]))->assertStatus(200);

        $this->assertSame(0, $this->valor($duenio->id), 'La opción del dueño no cambia.');
        $this->assertSame(0, $this->valor($empleado->id), 'La fila del empleado no se toca.');

        /** Y el caso inverso: con la opción prendida, un empleado que manda false no la apaga. */
        $this->fijar(true);

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [self::CLAVE => false]))->assertStatus(200);

        $this->assertSame(1, $this->valor($duenio->id), 'La opción del dueño sigue prendida.');
    }

    /**
     * CA3 — un request sin la clave (API vieja o formulario de otro módulo) no la cambia.
     *
     * @test
     */
    public function sin_la_clave_no_cambia()
    {
        $duenio = $this->duenio();

        $this->fijar(true);

        $this->putJson('api/user/'.$duenio->id, $this->payload_formulario($duenio))->assertStatus(200);

        $this->assertSame(1, $this->valor($duenio->id), 'Sin la clave en el request la opción queda como estaba.');
    }

    /**
     * El cambio queda descripto en el registro de cambios del perfil.
     *
     * @test
     */
    public function queda_en_el_registro_de_cambios()
    {
        $duenio = $this->duenio();

        $antes = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($duenio);

        $duenio->deposit_movement_thermal_ticket = 1;

        $despues = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($duenio);

        $lineas = UserProfileChangeDescriptionHelper::build_change_descriptions($antes, $despues, null, null);

        $texto = json_encode($lineas, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('Imprimir ticket de control en movimientos de depósito', $texto);
    }
}
