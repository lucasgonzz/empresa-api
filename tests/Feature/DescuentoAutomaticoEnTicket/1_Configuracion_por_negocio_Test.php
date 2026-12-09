<?php

namespace Tests\Feature\DescuentoAutomaticoEnTicket;

use App\Http\Controllers\Helpers\UserProfileChangeDescriptionHelper;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 1 — CA1: la opcion por negocio `users.sale_ticket_show_payment_discount`.
 *
 * Apagada por defecto en todo usuario (existente y nuevo), la prende el DUEÑO desde Configuracion
 * -> "Configuracion del ticket de venta", un empleado NUNCA la cambia (corregido por hallazgo de revision:
 * antes se le permitia escribirla en el DUEÑO y apagaba la opcion sin querer), un request que no trae la clave no la toca, y el cambio queda en el
 * registro de cambios del perfil con la etiqueta "Mostrar en el ticket el descuento por medio de pago".
 *
 * Antes de implementar, estos tests tienen que fallar por la columna inexistente
 * (`Unknown column 'sale_ticket_show_payment_discount'`) o por la ausencia de la etiqueta, nunca
 * por el fixture.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 * @group sales
 * @group descuento_automatico_ticket
 */
class Configuracion_por_negocio_Test extends DescuentoAutomaticoEnTicketTestCase
{
    /** Etiqueta con la que tiene que quedar en el registro de cambios. */
    const ETIQUETA = 'Mostrar en el ticket el descuento por medio de pago';

    /**
     * Lee la columna por query, sin pasar por el cast del modelo (si la columna no existe, el
     * test falla aca con "columna inexistente").
     *
     * @param  int  $user_id
     * @return int
     */
    protected function valor_de_la_opcion($user_id)
    {
        return (int) DB::table('users')->where('id', $user_id)->value('sale_ticket_show_payment_discount');
    }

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

        unset($payload['sale_ticket_show_payment_discount']);

        return array_merge($payload, $cambios);
    }

    /**
     * CA1 — todo usuario del fixture arranca con la opcion apagada, y uno nuevo tambien.
     *
     * @test
     */
    public function test_apagada_por_defecto()
    {
        $prendidos = DB::table('users')->where('sale_ticket_show_payment_discount', '!=', 0)->count();

        $this->assertSame(0, $prendidos, 'Despues de migrar, ningun usuario puede tener la opcion prendida.');

        $nuevo = User::create([
            'name'     => 'zz Usuario nuevo del descuento automatico',
            'email'    => 'zz-descuento-automatico@example.test',
            'password' => bcrypt('secreto-de-prueba'),
        ]);

        $this->assertSame(0, $this->valor_de_la_opcion($nuevo->id), 'Un usuario nuevo nace con la opcion apagada.');
    }

    /**
     * CA1 — el dueño la prende desde el formulario (PUT user/{id}).
     *
     * @test
     */
    public function test_el_dueno_la_prende()
    {
        $dueno = $this->comercio();

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno, [
            'sale_ticket_show_payment_discount' => 1,
        ]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id));

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno, [
            'sale_ticket_show_payment_discount' => 0,
        ]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion($dueno->id), 'Volver atras es destildar.');
    }

    /**
     * Crea un empleado administrador del comercio del fixture y lo deja logueado.
     *
     * @return \App\Models\User
     */
    protected function empleado_logueado()
    {
        $empleado = User::create([
            'name'         => 'zz Empleado del descuento automatico',
            'email'        => 'zz-empleado-descuento-automatico@example.test',
            'password'     => bcrypt('secreto-de-prueba'),
            'owner_id'     => $this->comercio()->id,
            'admin_access' => 1,
        ]);

        $this->actingAs($empleado, 'web');

        return $empleado;
    }

    /**
     * CA1 (corregido por hallazgo de revision) — un empleado que guarda SU formulario (el modelo
     * entero, con la opcion en false porque su columna propia vale 0) NO apaga la opcion prendida
     * del dueño.
     *
     * @test
     */
    public function test_el_empleado_que_guarda_con_false_no_apaga_la_del_dueno()
    {
        $dueno = $this->comercio();

        $this->opcion(true);

        $empleado = $this->empleado_logueado();

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [
            'sale_ticket_show_payment_discount' => false,
        ]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'La opcion del dueño sigue prendida.');
        $this->assertSame(0, $this->valor_de_la_opcion($empleado->id), 'La fila del empleado no se toca.');
    }

    /**
     * CA1 (corregido por hallazgo de revision) — un empleado nunca cambia la opcion del negocio,
     * tampoco para prenderla: la opcion es del dueño.
     *
     * @test
     */
    public function test_el_empleado_que_manda_true_tampoco_la_cambia()
    {
        $dueno = $this->comercio();

        $this->opcion(false);

        $empleado = $this->empleado_logueado();

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [
            'sale_ticket_show_payment_discount' => 1,
        ]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion($dueno->id), 'La opcion del dueño no cambia.');
        $this->assertSame(0, $this->valor_de_la_opcion($empleado->id), 'La fila del empleado no se toca.');
    }

    /**
     * CA1 — un request sin la clave (API vieja o formulario de otro modulo) no cambia la opcion.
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
     * CA1 — el cambio queda descripto en el registro de cambios del perfil, con la etiqueta pedida.
     *
     * @test
     */
    public function test_queda_en_el_registro_de_cambios()
    {
        $dueno = $this->comercio();

        $antes = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($dueno);

        $dueno->sale_ticket_show_payment_discount = 1;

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
