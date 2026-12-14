<?php

namespace Tests\Feature\PdfNombreCuentaCorriente;

use App\Http\Controllers\Helpers\UserProfileChangeDescriptionHelper;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 1 — CA1 y CA2: la opción por negocio `users.current_acount_sale_pdf_name_with_client_and_num`.
 *
 * Apagada por defecto en todo usuario (existente y nuevo); la prende y apaga SOLO el dueño; un empleado que
 * guarda su formulario no la cambia; un request sin la clave no la toca; y el cambio queda en el registro de
 * cambios del perfil con la etiqueta «Incluir cliente y número de venta en el nombre del PDF de cuenta corriente».
 *
 * Antes de implementar, estos tests tienen que fallar por la clase inexistente del seam (setUp de la base) o por
 * la columna inexistente (`Unknown column 'current_acount_sale_pdf_name_with_client_and_num'`).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group sales
 * @group pdf_nombre_cuenta_corriente
 */
class Opcion_por_negocio_Test extends PdfNombreCuentaCorrienteTestCase
{
    /**
     * Crea un empleado administrador del comercio del fixture y lo deja logueado.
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
     * CA1 — todo usuario del fixture arranca con la opción apagada, y uno nuevo también.
     *
     * @test
     */
    public function test_apagada_por_defecto()
    {
        $prendidos = DB::table('users')->where(self::COLUMNA, '!=', 0)->count();

        $this->assertSame(0, $prendidos, 'Después de migrar, ningún usuario puede tener la opción prendida.');

        $nuevo = User::create([
            'name'     => 'zz Usuario nuevo del nombre de PDF',
            'email'    => 'zz-nombre-pdf-nuevo-'.uniqid().'@example.test',
            'password' => bcrypt('secreto-de-prueba'),
        ]);

        $this->assertSame(0, $this->valor_de_la_opcion($nuevo->id), 'Un usuario nuevo nace con la opción apagada.');
    }

    /**
     * CA2 — el dueño la prende (1 -> 1) y la apaga (0 -> 0) desde el formulario (PUT api/user/{id}).
     *
     * @test
     */
    public function test_el_dueno_la_prende_y_la_apaga()
    {
        $dueno = $this->comercio();

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno, [
            self::COLUMNA => 1,
        ]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'El dueño la prende.');

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno, [
            self::COLUMNA => 0,
        ]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion($dueno->id), 'Volver atrás es destildar.');
    }

    /**
     * CA2 — un empleado que guarda SU formulario (modelo entero, opción en false porque su columna vale 0) no
     * apaga la opción prendida del dueño; y tampoco la prende si manda 1. Su propia fila queda en 0.
     *
     * @test
     */
    public function test_el_empleado_no_la_cambia()
    {
        $dueno = $this->comercio();

        $this->opcion(true);

        $empleado = $this->empleado_logueado();

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [
            self::COLUMNA => false,
        ]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'La opción del dueño sigue prendida.');
        $this->assertSame(0, $this->valor_de_la_opcion($empleado->id), 'La fila del empleado no se toca.');

        // Y al revés: con la opción apagada, el empleado que manda 1 no la prende.
        $this->opcion(false);

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [
            self::COLUMNA => 1,
        ]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion($dueno->id), 'Un empleado no prende la opción del dueño.');
        $this->assertSame(0, $this->valor_de_la_opcion($empleado->id), 'La fila del empleado no se toca.');
    }

    /**
     * CA2 — un request sin la clave (API vieja o formulario de otro módulo) no cambia la opción.
     *
     * @test
     */
    public function test_sin_la_clave_no_cambia()
    {
        $dueno = $this->comercio();

        $this->opcion(true);

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'Sin la clave en el request la opción queda como estaba.');
    }

    /**
     * CA2 — el cambio queda descripto en el registro de cambios del perfil, con la etiqueta pedida y como
     * campo booleano («de no a sí»).
     *
     * @test
     */
    public function test_queda_en_el_registro_de_cambios()
    {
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
}
