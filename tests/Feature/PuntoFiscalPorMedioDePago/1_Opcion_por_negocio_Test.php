<?php

namespace Tests\Feature\PuntoFiscalPorMedioDePago;

use App\Http\Controllers\Helpers\UserProfileChangeDescriptionHelper;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 1 — CA1 y CA2: la opcion por negocio `users.auto_afip_information_by_payment_method`.
 *
 * Apagada por defecto en todo usuario (existente y nuevo), la prende y apaga SOLO el dueño, un
 * empleado que guarda su formulario no la cambia, un request sin la clave no la toca, y el cambio
 * queda en el registro de cambios del perfil con la etiqueta "Elegir el punto de venta segun el
 * medio de pago".
 *
 * Antes de implementar, estos tests tienen que fallar por la columna inexistente
 * (`Unknown column 'auto_afip_information_by_payment_method'`) o por la etiqueta ausente.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 * @group sales
 * @group punto_fiscal_por_medio_de_pago
 */
class Opcion_por_negocio_Test extends PuntoFiscalPorMedioDePagoTestCase
{
    /** Etiqueta con la que tiene que quedar en el registro de cambios. */
    const ETIQUETA = 'Elegir el punto de venta según el medio de pago';

    /**
     * Payload que postea el formulario de configuracion: el modelo entero mas los cambios.
     *
     * @param  \App\Models\User  $user
     * @param  array             $cambios
     * @return array
     */
    protected function payload_formulario($user, $cambios = [])
    {
        $payload = User::find($user->id)->toArray();

        unset($payload['auto_afip_information_by_payment_method']);

        return array_merge($payload, $cambios);
    }

    /**
     * Crea un empleado administrador del comercio del fixture y lo deja logueado.
     *
     * @return \App\Models\User
     */
    protected function empleado_logueado()
    {
        $empleado = User::create([
            'name'         => 'zz Empleado del punto fiscal',
            'email'        => 'zz-empleado-punto-fiscal@example.test',
            'password'     => bcrypt('secreto-de-prueba'),
            'owner_id'     => $this->comercio()->id,
            'admin_access' => 1,
        ]);

        $this->actingAs($empleado, 'web');

        return $empleado;
    }

    /**
     * CA1 — todo usuario del fixture arranca con la opcion apagada, y uno nuevo tambien.
     *
     * @test
     */
    public function test_apagada_por_defecto()
    {
        $prendidos = DB::table('users')->where('auto_afip_information_by_payment_method', '!=', 0)->count();

        $this->assertSame(0, $prendidos, 'Despues de migrar, ningun usuario puede tener la opcion prendida.');

        $nuevo = User::create([
            'name'     => 'zz Usuario nuevo del punto fiscal',
            'email'    => 'zz-punto-fiscal-nuevo@example.test',
            'password' => bcrypt('secreto-de-prueba'),
        ]);

        $this->assertSame(0, $this->valor_de_la_opcion($nuevo->id), 'Un usuario nuevo nace con la opcion apagada.');
    }

    /**
     * CA2 — el dueño la prende (1 -> 1) y la apaga (0 -> 0) desde el formulario (PUT user/{id}).
     *
     * @test
     */
    public function test_el_dueno_la_prende_y_la_apaga()
    {
        $dueno = $this->comercio();

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno, [
            'auto_afip_information_by_payment_method' => 1,
        ]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'El dueño la prende.');

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno, [
            'auto_afip_information_by_payment_method' => 0,
        ]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion($dueno->id), 'Volver atras es destildar.');
    }

    /**
     * CA2 — un empleado que guarda SU formulario (modelo entero, opcion en false porque su
     * columna propia vale 0) no apaga la opcion prendida del dueño; y tampoco la prende si manda true.
     *
     * @test
     */
    public function test_el_empleado_no_la_apaga()
    {
        $dueno = $this->comercio();

        $this->opcion(true);

        $empleado = $this->empleado_logueado();

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [
            'auto_afip_information_by_payment_method' => false,
        ]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'La opcion del dueño sigue prendida.');
        $this->assertSame(0, $this->valor_de_la_opcion($empleado->id), 'La fila del empleado no se toca.');

        // Y al reves: con la opcion apagada, el empleado que manda true no la prende.
        $this->opcion(false);

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [
            'auto_afip_information_by_payment_method' => 1,
        ]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion($dueno->id), 'Un empleado no prende la opcion del dueño.');
        $this->assertSame(0, $this->valor_de_la_opcion($empleado->id), 'La fila del empleado no se toca.');
    }

    /**
     * CA2 — un request sin la clave (API vieja o formulario de otro modulo) no cambia la opcion.
     *
     * @test
     */
    public function test_sin_la_clave_no_cambia()
    {
        $dueno = $this->comercio();

        $this->opcion(true);

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'Sin la clave en el request la opcion queda como estaba.');
    }

    /**
     * CA2 — el cambio queda descripto en el registro de cambios del perfil, con la etiqueta pedida.
     *
     * @test
     */
    public function test_queda_en_el_registro_de_cambios()
    {
        $dueno = $this->comercio();

        $antes = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($dueno);

        $dueno->auto_afip_information_by_payment_method = 1;

        $despues = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($dueno);

        $lineas = UserProfileChangeDescriptionHelper::build_change_descriptions($antes, $despues, null, null);

        $encontrada = null;

        foreach ($lineas as $linea) {
            if (strpos($linea, self::ETIQUETA) !== false) {
                $encontrada = $linea;
            }
        }

        $this->assertNotNull($encontrada, 'El cambio de la opcion tiene que figurar en el registro de cambios. Lineas: '.json_encode($lineas));
        $this->assertStringContainsString('de no a sí', $encontrada, 'Es un campo booleano: se muestra como no/sí.');
    }
}
