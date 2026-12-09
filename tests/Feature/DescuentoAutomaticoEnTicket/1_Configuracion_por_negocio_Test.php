<?php

namespace Tests\Feature\DescuentoAutomaticoEnTicket;

use App\Http\Controllers\Helpers\UserProfileChangeDescriptionHelper;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 1 — CA1: la opcion por negocio `users.sale_ticket_show_payment_discount`.
 *
 * Apagada por defecto en todo usuario (existente y nuevo), la prende el DUEÑO desde Configuracion
 * -> "Configuracion del ticket de venta", un empleado que guarda el formulario la escribe en el
 * DUEÑO (no en su propia fila), un request que no trae la clave no la toca, y el cambio queda en el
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
     * CA1 — un empleado administrador que guarda el formulario con la opcion en true la escribe en
     * el DUEÑO y no en su propia fila (que nadie lee).
     *
     * @test
     */
    public function test_el_empleado_la_guarda_en_el_dueno()
    {
        $dueno = $this->comercio();

        $empleado = User::create([
            'name'         => 'zz Empleado del descuento automatico',
            'email'        => 'zz-empleado-descuento-automatico@example.test',
            'password'     => bcrypt('secreto-de-prueba'),
            'owner_id'     => $dueno->id,
            'admin_access' => 1,
        ]);

        $this->actingAs($empleado, 'web');

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [
            'sale_ticket_show_payment_discount' => 1,
        ]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'La opcion se guarda en el dueño.');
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
