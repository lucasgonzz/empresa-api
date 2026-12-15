<?php

namespace Tests\Feature\VistaFiscalFacturaA;

use App\Http\Controllers\Helpers\UserProfileChangeDescriptionHelper;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * CA1, CA2 y CA3 de la misión soporte-t205-m75: la opción por negocio `users.vender_factura_a_iva_summary`.
 *
 *  - Nace apagada (default de la columna) para instalaciones nuevas y existentes.
 *  - La cambia sólo el dueño (guard de `UserController`, igual que la opción de la m70 del mismo ticket).
 *  - Queda en el registro de cambios del perfil con su etiqueta.
 *  - Apagada: el endpoint responde 403 `opcion_apagada` y la creación normal de una venta no cambia.
 */
class Opcion_por_negocio_Test extends VistaFiscalFacturaATestCase
{
    /**
     * Payload de `PUT api/user/{id}`: el formulario completo del usuario SIN la clave de la opción (cada test
     * agrega la que quiere probar).
     *
     * @param  \App\Models\User  $user
     * @param  array             $cambios
     * @return array
     */
    protected function payload_formulario($user, $cambios = [])
    {
        $payload = User::find($user->id)->toArray();

        unset($payload[self::COLUMNA]);

        return array_merge($payload, $cambios);
    }

    /**
     * Loguea a un empleado del dueño y lo devuelve.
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
     * CA1: después de migrar, ningún usuario tiene la opción prendida y un usuario nuevo nace apagado.
     *
     * @return void
     */
    public function test_apagada_por_defecto()
    {
        // La escena común prendió la opción del dueño del fixture: se la apaga para medir sólo la migración.
        $this->opcion(false);

        $prendidos = DB::table('users')->where(self::COLUMNA, '!=', 0)->count();

        $this->assertSame(0, $prendidos, 'Después de migrar, ningún usuario puede tener la opción prendida.');

        $nuevo = User::create([
            'name'     => 'Usuario nuevo de la vista fiscal',
            'email'    => 'nuevo-vista-fiscal-'.uniqid().'@example.test',
            'password' => bcrypt('secreto-de-prueba'),
        ]);

        $this->assertSame(0, $this->valor_de_la_opcion($nuevo->id), 'Un usuario nuevo nace con la opción apagada.');
    }

    /**
     * CA2: el dueño la prende y la apaga con `PUT api/user/{dueño}`.
     *
     * @return void
     */
    public function test_el_dueno_la_prende_y_la_apaga()
    {
        $this->opcion(false);

        $dueno = $this->comercio();

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno, [self::COLUMNA => 1]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'El dueño la prende.');

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno, [self::COLUMNA => 0]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion($dueno->id), 'Volver atrás es destildar.');
    }

    /**
     * CA2: un empleado que guarda su formulario con la clave no cambia la opción del dueño ni la suya.
     *
     * @return void
     */
    public function test_el_empleado_no_la_cambia()
    {
        $dueno = $this->comercio();

        $this->opcion(true);

        $empleado = $this->empleado_logueado();

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [self::COLUMNA => 0]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'La opción del dueño sigue prendida.');
        $this->assertSame(0, $this->valor_de_la_opcion($empleado->id), 'La fila del empleado no se toca.');

        // Al revés: con la opción apagada, el empleado que manda 1 no la prende.
        $this->opcion(false);

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [self::COLUMNA => 1]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion($dueno->id), 'Un empleado no prende la opción del dueño.');
        $this->assertSame(0, $this->valor_de_la_opcion($empleado->id), 'La fila del empleado no se toca.');
    }

    /**
     * CA2: un request sin la clave no toca la opción.
     *
     * @return void
     */
    public function test_sin_la_clave_no_cambia()
    {
        $dueno = $this->comercio();

        $this->opcion(true);

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'Sin la clave en el request la opción queda como estaba.');
    }

    /**
     * CA2: el cambio queda en el registro de cambios del perfil con la etiqueta del plan.
     *
     * @return void
     */
    public function test_queda_en_el_registro_de_cambios()
    {
        $this->opcion(false);

        $dueno = $this->comercio();

        $antes = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($dueno);

        $dueno->{self::COLUMNA} = 1;

        $despues = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($dueno);

        $lineas = UserProfileChangeDescriptionHelper::build_change_descriptions($antes, $despues, null, null);

        $encontrada = null;

        foreach ($lineas as $linea) {
            if (strpos($linea, self::ETIQUETA) !== false) {
                $encontrada = $linea;
            }
        }

        $this->assertNotNull($encontrada, 'El cambio de la opción tiene que figurar en el registro de cambios. Líneas: '.json_encode($lineas));
        $this->assertStringContainsString('de no a sí', $encontrada, 'Es un campo booleano: se muestra como no/sí.');
    }

    /**
     * CA3: con la opción apagada el endpoint responde 403 `opcion_apagada` (eco de la secuencia) y no calcula nada.
     *
     * @return void
     */
    public function test_apagada_el_endpoint_responde_403()
    {
        $this->opcion(false);

        $filas_antes = $this->conteo_de_filas();

        $response = $this->previsualizar($this->payload($this->items_e1()));

        $response->assertStatus(403);
        $response->assertJson(['estado' => 'opcion_apagada', 'secuencia' => 1]);

        $this->assertArrayNotHasKey('importes', json_decode($response->getContent(), true), 'Apagada no se calcula ni se devuelve ningún importe.');
        $this->assertSame($filas_antes, $this->conteo_de_filas(), 'Apagada tampoco escribe nada.');
    }

    /**
     * CA3: con la opción apagada, `POST api/sale` guarda la misma venta con el mismo `total_a_facturar` que con
     * la opción prendida (la creación normal no cambia).
     *
     * @return void
     */
    public function test_apagada_la_venta_se_guarda_igual()
    {
        $payload = $this->payload($this->items_e1());

        // Prendida.
        $this->opcion(true);
        $venta_prendida = $this->guardar_venta($payload);

        // Apagada: mismo payload, otro instante (la guarda anti-duplicados lo exige, ver guardar_venta()).
        $this->opcion(false);
        $venta_apagada = $this->guardar_venta($payload);

        $this->assertEqualsWithDelta(4104.00, (float) $venta_apagada->total_a_facturar, self::DELTA, 'El total a facturar de E1 con la opción apagada.');
        $this->assertEqualsWithDelta((float) $venta_prendida->total_a_facturar, (float) $venta_apagada->total_a_facturar, self::DELTA);
        $this->assertEqualsWithDelta((float) $venta_prendida->total, (float) $venta_apagada->total, self::DELTA);
        $this->assertSame(
            $venta_prendida->articles()->count(),
            $venta_apagada->articles()->count(),
            'Los mismos renglones se guardan con la opción apagada.'
        );
    }
}
