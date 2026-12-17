<?php

namespace Tests\Feature\PdfPrecioConDescuento;

use App\Http\Controllers\Helpers\PdfDocument\LineDiscountUnitPriceHelper;
use App\Http\Controllers\Helpers\UserProfileChangeDescriptionHelper;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Archivo 1 — CA1 y CA2: la opción NUEVA por negocio `users.pdf_unit_price_with_line_discount`.
 *
 * Apagada por defecto en todo usuario (existente y nuevo); la prende y apaga SOLO el dueño; un empleado que guarda
 * su formulario no la cambia; un request sin la clave no la toca; y el cambio queda en el registro de cambios del
 * perfil con la etiqueta pedida.
 *
 * Antes de implementar, estos tests tienen que fallar por la columna inexistente
 * (`Unknown column 'pdf_unit_price_with_line_discount'`) o por la clase inexistente
 * (`LineDiscountUnitPriceHelper`), nunca por el armado del test.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group sales
 * @group pdf_precio_con_descuento
 */
class Opcion_por_negocio_Test extends PdfPrecioConDescuentoTestCase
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
     * nuevo (sin tocar la columna) nace en 0; el modelo la expone como `false`; y la decisión del helper da false
     * para el dueño del fixture, para el dueño nuevo y para un empleado.
     *
     * @test
     */
    public function test_la_opcion_nace_apagada_para_negocios_existentes_y_nuevos()
    {
        $this->assertTrue(Schema::hasColumn('users', self::COLUMNA), 'La migración tiene que crear users.'.self::COLUMNA.'.');

        $columna = DB::selectOne(
            "SELECT COLUMN_DEFAULT AS por_defecto, DATA_TYPE AS tipo, IS_NULLABLE AS nulable FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = ?",
            [self::COLUMNA]
        );

        $this->assertNotNull($columna, 'La columna tiene que existir en la base.');
        $this->assertSame('tinyint', strtolower($columna->tipo), 'Es booleana.');
        $this->assertSame('0', (string) $columna->por_defecto, 'Default false.');
        $this->assertSame('NO', strtoupper($columna->nulable), 'No admite null: apagada es false, no «sin definir».');

        $prendidos = DB::table('users')->where(self::COLUMNA, '!=', 0)->count();

        $this->assertSame(0, $prendidos, 'Después de migrar, ningún usuario puede tener la opción prendida.');

        $nuevo = $this->crear_otro_dueno();
        $empleado = $this->crear_empleado();

        $this->assertSame(0, $this->valor_de_la_opcion($nuevo->id), 'Un dueño nuevo nace con la opción apagada.');

        // El formulario de configuración lee el modelo entero: la opción viaja como booleano false.
        $modelo = User::find($this->comercio()->id)->toArray();

        $this->assertArrayHasKey(self::COLUMNA, $modelo, 'El modelo del usuario expone la opción.');
        $this->assertFalse($modelo[self::COLUMNA], 'El modelo la expone como false (cast boolean).');

        $this->assertFalse(LineDiscountUnitPriceHelper::enabled_for_user($this->comercio()->id), 'Dueño del fixture, apagada.');
        $this->assertFalse(LineDiscountUnitPriceHelper::enabled_for_user($nuevo->id), 'Dueño nuevo, apagada.');
        $this->assertFalse(LineDiscountUnitPriceHelper::enabled_for_user($empleado->id), 'Empleado del fixture, apagada.');
    }

    /**
     * CA2 — el dueño la prende y la apaga desde el formulario (PUT api/user/{id}); con la opción prendida el helper
     * la ve, tanto para el dueño como para un empleado suyo (manda la fila del dueño).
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

        $empleado = $this->crear_empleado();

        $this->assertTrue(LineDiscountUnitPriceHelper::enabled_for_user($dueno->id), 'Prendida: la decisión la ve.');
        $this->assertTrue(LineDiscountUnitPriceHelper::enabled_for_user($empleado->id), 'Un empleado hereda la opción de su dueño.');

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno, [
            self::COLUMNA => 0,
        ]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion($dueno->id), 'Volver atrás es destildar.');
        $this->assertFalse(LineDiscountUnitPriceHelper::enabled_for_user($dueno->id), 'Apagada: la decisión la ve.');
        $this->assertFalse(LineDiscountUnitPriceHelper::enabled_for_user($empleado->id), 'Apagada: el empleado también.');
    }

    /**
     * CA2 — un empleado que guarda SU formulario (modelo entero, opción en false porque su columna vale 0) no apaga
     * la opción prendida del dueño; y si manda 1 con la opción apagada, tampoco la prende. Su propia fila queda en 0.
     *
     * @test
     */
    public function test_un_empleado_no_la_cambia_y_sin_clave_no_cambia()
    {
        $dueno = $this->comercio();

        $this->prender_opcion(true);

        $empleado = $this->empleado_logueado();

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [
            self::COLUMNA => false,
        ]))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'La opción del dueño sigue prendida.');
        $this->assertSame(0, $this->valor_de_la_opcion($empleado->id), 'La fila del empleado no se toca.');

        $this->prender_opcion(false);

        $this->putJson('api/user/'.$empleado->id, $this->payload_formulario($empleado, [
            self::COLUMNA => 1,
        ]))->assertStatus(200);

        $this->assertSame(0, $this->valor_de_la_opcion($dueno->id), 'Un empleado no prende la opción del dueño.');
        $this->assertSame(0, $this->valor_de_la_opcion($empleado->id), 'La fila del empleado no se toca.');

        // Un PUT del dueño SIN la clave (API vieja o formulario de otro módulo) no cambia la opción prendida.
        $this->actingAs($dueno, 'web');
        $this->prender_opcion(true);

        $this->putJson('api/user/'.$dueno->id, $this->payload_formulario($dueno))->assertStatus(200);

        $this->assertSame(1, $this->valor_de_la_opcion($dueno->id), 'Sin la clave en el request la opción queda como estaba.');
    }

    /**
     * CA2 — el cambio queda descripto en el registro de cambios del perfil, con la etiqueta pedida y como campo
     * booleano («de no a sí»).
     *
     * @test
     */
    public function test_el_cambio_queda_auditado_con_su_texto()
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
