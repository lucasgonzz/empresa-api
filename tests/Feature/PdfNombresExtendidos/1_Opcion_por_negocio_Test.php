<?php

namespace Tests\Feature\PdfNombresExtendidos;

use App\Http\Controllers\Helpers\sale\SalePdfFileNameHelper;
use App\Http\Controllers\Helpers\UserProfileChangeDescriptionHelper;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Archivo 1 — CA1 y CA2: la opción NUEVA por negocio `users.pdf_name_extended_with_client_and_num`.
 *
 * Apagada por defecto en todo usuario (existente y nuevo); la prende y apaga SOLO el dueño; un empleado que guarda
 * su formulario no la cambia; un request sin la clave no la toca; prenderla o apagarla no mueve la opción previa de
 * cuenta corriente; y el cambio queda en el registro de cambios del perfil con la etiqueta nueva.
 *
 * Antes de implementar, estos tests tienen que fallar por la columna inexistente
 * (`Unknown column 'pdf_name_extended_with_client_and_num'`) o por el método inexistente
 * (`SalePdfFileNameHelper::extended_names_enabled`).
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group sales
 * @group pdf_nombres_extendidos
 */
class Opcion_por_negocio_Test extends PdfNombresExtendidosTestCase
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
     * CA1 — la columna existe como booleana con default 0; ningún usuario existente la tiene prendida; un dueño
     * nuevo (sin tocar la columna) nace en 0; y la decisión del helper da false para el dueño y para un empleado.
     *
     * @test
     */
    public function test_columna_apagada_por_defecto_y_dueno_nuevo()
    {
        $columna = DB::selectOne(
            "SELECT COLUMN_DEFAULT AS por_defecto, DATA_TYPE AS tipo, IS_NULLABLE AS nulable FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = ?",
            [self::COLUMNA_EXTENDIDA]
        );

        $this->assertNotNull($columna, 'La migración tiene que crear users.'.self::COLUMNA_EXTENDIDA.'.');
        $this->assertSame('tinyint', strtolower($columna->tipo), 'Es booleana.');
        $this->assertSame('0', (string) $columna->por_defecto, 'Default false.');

        $prendidos = DB::table('users')->where(self::COLUMNA_EXTENDIDA, '!=', 0)->count();

        $this->assertSame(0, $prendidos, 'Después de migrar, ningún usuario puede tener la opción nueva prendida.');

        $nuevo = $this->crear_otro_dueno();

        $this->assertSame(0, $this->valor_de_la_opcion_extendida($nuevo->id), 'Un dueño nuevo nace con la opción apagada.');

        $empleado = $this->crear_empleado();

        $this->assertFalse(SalePdfFileNameHelper::extended_names_enabled($this->comercio()->id), 'Dueño del fixture, apagada.');
        $this->assertFalse(SalePdfFileNameHelper::extended_names_enabled($nuevo->id), 'Dueño nuevo, apagada.');
        $this->assertFalse(SalePdfFileNameHelper::extended_names_enabled($empleado->id), 'Empleado del fixture, apagada.');
    }

    /**
     * CA2 — el dueño la prende y la apaga desde el formulario (PUT api/user/{id}); y con la opción prendida el
     * helper lo ve, tanto para el dueño como para un empleado suyo (manda la fila del dueño).
     *
     * @test
     */
    public function test_solo_el_dueno_la_cambia()
    {
        $dueno = $this->comercio();

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario_extendido($dueno, [
            self::COLUMNA_EXTENDIDA => 1,
        ]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion_extendida($dueno->id), 'El dueño la prende.');

        $empleado = $this->crear_empleado();

        $this->assertTrue(SalePdfFileNameHelper::extended_names_enabled($dueno->id), 'Prendida: la decisión la ve.');
        $this->assertTrue(SalePdfFileNameHelper::extended_names_enabled($empleado->id), 'Un empleado hereda la opción de su dueño.');

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario_extendido($dueno, [
            self::COLUMNA_EXTENDIDA => 0,
        ]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion_extendida($dueno->id), 'Volver atrás es destildar.');
        $this->assertFalse(SalePdfFileNameHelper::extended_names_enabled($dueno->id), 'Apagada: la decisión la ve.');

        // El cambio queda descripto en el registro de cambios del perfil, como campo booleano («de no a sí»).
        $antes = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($dueno);

        $dueno->{self::COLUMNA_EXTENDIDA} = 1;

        $despues = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($dueno);

        $lineas = UserProfileChangeDescriptionHelper::build_change_descriptions($antes, $despues, null, null);

        $encontrada = null;

        foreach ($lineas as $linea) {
            if (strpos($linea, self::ETIQUETA_EXTENDIDA) !== false) {
                $encontrada = $linea;
            }
        }

        $this->assertNotNull($encontrada, 'El cambio de la opción tiene que figurar en el registro de cambios. Líneas: '.json_encode($lineas));
        $this->assertStringContainsString('de no a sí', $encontrada, 'Es un campo booleano: se muestra como no/sí.');
    }

    /**
     * CA2 — un empleado que guarda SU formulario (modelo entero, opción en false porque su columna vale 0) no apaga
     * la opción prendida del dueño; y si manda 1 con la opción apagada, tampoco la prende. Su propia fila queda en 0.
     *
     * @test
     */
    public function test_empleado_no_la_pisa()
    {
        $dueno = $this->comercio();

        $this->opcion_extendida(true);

        $empleado = $this->empleado_logueado();

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario_extendido($empleado, [
            self::COLUMNA_EXTENDIDA => false,
        ]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion_extendida($dueno->id), 'La opción del dueño sigue prendida.');
        $this->assertSame(0, $this->valor_de_la_opcion_extendida($empleado->id), 'La fila del empleado no se toca.');

        $this->opcion_extendida(false);

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario_extendido($empleado, [
            self::COLUMNA_EXTENDIDA => 1,
        ]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion_extendida($dueno->id), 'Un empleado no prende la opción del dueño.');
        $this->assertSame(0, $this->valor_de_la_opcion_extendida($empleado->id), 'La fila del empleado no se toca.');
    }

    /**
     * CA2 — un request sin la clave (API vieja o formulario de otro módulo) no cambia la opción nueva.
     *
     * @test
     */
    public function test_sin_clave_no_cambia()
    {
        $dueno = $this->comercio();

        $this->opcion_extendida(true);

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario_extendido($dueno))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion_extendida($dueno->id), 'Sin la clave en el request la opción queda como estaba.');
    }

    /**
     * CA2 — prender o apagar la opción nueva no cambia la opción previa de cuenta corriente, y al revés (la previa
     * conserva su guard, su columna y su comportamiento).
     *
     * @test
     */
    public function test_no_toca_la_opcion_previa()
    {
        $dueno = $this->comercio();

        $this->opcion(true);

        // Prender y apagar la nueva por el formulario (sin la clave de la previa en el request).
        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario_extendido($dueno, [self::COLUMNA_EXTENDIDA => 1]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion_extendida($dueno->id), 'La nueva quedó prendida.');
        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'La previa sigue prendida.');

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario_extendido($dueno, [self::COLUMNA_EXTENDIDA => 0]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion_extendida($dueno->id), 'La nueva quedó apagada.');
        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'La previa sigue prendida.');

        // Y al revés: apagar la previa por el formulario no mueve la nueva.
        $this->opcion_extendida(true);

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario_extendido($dueno, [self::COLUMNA => 0]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion($dueno->id), 'La previa quedó apagada.');
        $this->assertSame(1, $this->valor_de_la_opcion_extendida($dueno->id), 'La nueva sigue prendida.');
    }
}
