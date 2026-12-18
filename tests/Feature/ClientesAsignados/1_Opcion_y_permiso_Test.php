<?php

namespace Tests\Feature\ClientesAsignados;

use App\Http\Controllers\Helpers\PermisosCatalogoHelper;
use App\Http\Controllers\Helpers\UserProfileChangeDescriptionHelper;
use App\Models\PermissionEmpresa;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Archivo 1 — CA1 y CA2: la opción NUEVA por negocio `users.assigned_clients_scope_enabled` y el permiso NUEVO
 * `client.index.only_assigned`.
 *
 * La opción nace apagada en todo usuario; la prende y apaga SOLO el dueño; un empleado que guarda su formulario no
 * la cambia; un request sin la clave no la toca; y el cambio queda en el registro de cambios del perfil. El permiso
 * está en el catálogo (grupo «Clientes», justo después de «Ver clientes»), los dos seeders lo crean una sola vez sin
 * asignarlo a nadie, y la pantalla de Empleados lo muestra sólo con la opción prendida.
 *
 * Antes de implementar, estos tests tienen que fallar por la columna inexistente
 * (`Unknown column 'assigned_clients_scope_enabled'`) o por el permiso que el catálogo todavía no tiene.
 *
 * IMPORTANTE: PHP 7.4 estricto (nada de sintaxis de PHP 8).
 *
 * @group clientes_asignados
 */
class Opcion_y_permiso_Test extends ClientesAsignadosTestCase
{
    /** Seeder standalone del plan §2.2 (para bases de producción existentes). */
    const SEEDER_STANDALONE = 'Database\\Seeders\\PermissionClientIndexOnlyAssignedSeeder';

    /**
     * Cuántos pivots de permisos hay en total (para comprobar que los seeders no asignan nada).
     *
     * @return int
     */
    protected function cantidad_de_pivots()
    {
        return DB::table('permission_empresa_user')->count();
    }

    /**
     * Simula una base vieja: borra el permiso nuevo (si existiera) y sus pivots.
     *
     * @return void
     */
    protected function simular_base_sin_el_permiso()
    {
        $ids = PermissionEmpresa::where('slug', self::SLUG_LIMITADO)->pluck('id');

        DB::table('permission_empresa_user')->whereIn('permission_empresa_id', $ids)->delete();
        PermissionEmpresa::whereIn('id', $ids)->delete();
    }

    /**
     * CA1 — la columna existe como booleana con default 0; ningún usuario la tiene prendida; un dueño nuevo nace en
     * 0; el modelo la expone como `false`.
     *
     * @test
     */
    public function test_la_opcion_nace_apagada_y_solo_la_cambia_el_dueno()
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

        $this->assertSame(0, DB::table('users')->where(self::COLUMNA, '!=', 0)->count(), 'Ningún usuario nace con la opción prendida.');

        $this->assertSame(0, $this->valor_de_la_opcion($this->dueno->id), 'El dueño del fixture la tiene apagada.');
        $this->assertSame(0, $this->valor_de_la_opcion($this->otro_dueno->id), 'Un dueño nuevo nace con la opción apagada.');

        $modelo = User::find($this->dueno->id)->toArray();

        $this->assertArrayHasKey(self::COLUMNA, $modelo, 'El modelo del usuario expone la opción.');
        $this->assertFalse($modelo[self::COLUMNA], 'El modelo la expone como false (cast boolean).');

        // El dueño la prende y la apaga desde el formulario de configuración.
        $this->como($this->dueno);

        $this->putJson('api/user/'.$this->dueno->id, $this->payload_formulario($this->dueno, [self::COLUMNA => 1]))->assertStatus(200);
        $this->assertSame(1, $this->valor_de_la_opcion($this->dueno->id), 'El dueño la prende.');

        // Un PUT del dueño SIN la clave no la toca.
        $this->putJson('api/user/'.$this->dueno->id, $this->payload_formulario($this->dueno))->assertStatus(200);
        $this->assertSame(1, $this->valor_de_la_opcion($this->dueno->id), 'Sin la clave en el request la opción queda como estaba.');

        // Un empleado administrador que guarda su propio formulario (opción en false) no apaga la del dueño.
        $admin = $this->crear_empleado('Admin', null, [], ['admin_access' => 1]);
        $this->como($admin);

        $this->putJson('api/user/'.$admin->id, $this->payload_formulario($admin, [self::COLUMNA => false]))->assertStatus(200);
        $this->assertSame(1, $this->valor_de_la_opcion($this->dueno->id), 'Un empleado no apaga la opción del dueño.');
        $this->assertSame(0, $this->valor_de_la_opcion($admin->id), 'La fila del empleado no se toca.');

        // Y con la opción apagada, un empleado que manda 1 tampoco la prende.
        $this->prender_opcion(false);

        $this->putJson('api/user/'.$admin->id, $this->payload_formulario($admin, [self::COLUMNA => 1]))->assertStatus(200);
        $this->assertSame(0, $this->valor_de_la_opcion($this->dueno->id), 'Un empleado no prende la opción del dueño.');
        $this->assertSame(0, $this->valor_de_la_opcion($admin->id), 'La fila del empleado sigue en 0.');

        // Volver atrás es destildar.
        $this->como($this->dueno);
        $this->putJson('api/user/'.$this->dueno->id, $this->payload_formulario($this->dueno, [self::COLUMNA => 1]))->assertStatus(200);
        $this->putJson('api/user/'.$this->dueno->id, $this->payload_formulario($this->dueno, [self::COLUMNA => 0]))->assertStatus(200);
        $this->assertSame(0, $this->valor_de_la_opcion($this->dueno->id), 'El dueño la apaga.');
    }

    /**
     * CA1 — el cambio queda descripto en el registro de cambios del perfil, con la etiqueta pedida y como campo
     * booleano («de no a sí»).
     *
     * @test
     */
    public function test_el_cambio_de_la_opcion_queda_auditado_con_su_texto()
    {
        $dueno = User::find($this->dueno->id);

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
     * CA2 — el permiso está en el catálogo, en «Clientes» y justo después de `client.index`, con sus palabras clave;
     * el seeder general y el standalone lo crean una vez, no asignan a nadie y no cambian ids ni pivots.
     *
     * @test
     */
    public function test_el_permiso_esta_en_el_catalogo_y_los_seeders_son_idempotentes()
    {
        $filas = PermisosCatalogoHelper::filas();

        $this->assertArrayHasKey(self::SLUG_LIMITADO, $filas, 'El catálogo tiene que traer el permiso nuevo.');
        $this->assertSame('Clientes', $filas[self::SLUG_LIMITADO]['grupo']);

        $slugs_de_clientes = [];

        foreach ($filas as $slug => $fila) {
            if ($fila['grupo'] === 'Clientes') {
                $slugs_de_clientes[] = $slug;
            }
        }

        $posicion = array_search('client.index', $slugs_de_clientes, true);

        $this->assertNotFalse($posicion, 'El catálogo sigue teniendo «Ver clientes».');
        $this->assertSame(self::SLUG_LIMITADO, $slugs_de_clientes[$posicion + 1], 'Va justo después de «Ver clientes».');

        // Base vieja: sin el permiso. Corre el seeder general (el que usan UserSetup y Demo).
        $this->simular_base_sin_el_permiso();
        $pivots = $this->cantidad_de_pivots();

        $this->seed(PermissionSeeder::class);

        $permiso = PermissionEmpresa::where('slug', self::SLUG_LIMITADO)->get();

        $this->assertCount(1, $permiso, 'El seeder general lo crea una vez.');
        $this->assertSame('Clientes', $permiso[0]->model_name);
        $this->assertSame($pivots, $this->cantidad_de_pivots(), 'No se lo asigna a nadie.');
        $this->assertSame(0, DB::table('permission_empresa_user')->where('permission_empresa_id', $permiso[0]->id)->count());

        // Seeder standalone para las bases de producción existentes: existe y es idempotente.
        $this->assertTrue(class_exists(self::SEEDER_STANDALONE), 'Falta el seeder standalone '.self::SEEDER_STANDALONE.'.');

        $id = $permiso[0]->id;

        $this->seed(self::SEEDER_STANDALONE);
        $this->seed(self::SEEDER_STANDALONE);
        $this->seed(PermissionSeeder::class);

        $this->assertSame(1, PermissionEmpresa::where('slug', self::SLUG_LIMITADO)->count(), 'Correrlos otra vez no duplica.');
        $this->assertSame($id, (int) PermissionEmpresa::where('slug', self::SLUG_LIMITADO)->value('id'), 'El id no cambia.');
        $this->assertSame($pivots, $this->cantidad_de_pivots(), 'Los pivots no cambian.');

        // Base vieja otra vez, ahora sólo con el standalone.
        $this->simular_base_sin_el_permiso();
        $this->seed(self::SEEDER_STANDALONE);

        $this->assertSame(1, PermissionEmpresa::where('slug', self::SLUG_LIMITADO)->count(), 'El standalone solo también lo crea.');
    }

    /**
     * CA2 — `GET api/permission` (la pantalla de Empleados) NO trae el permiso con la opción apagada y SÍ con la
     * opción prendida.
     *
     * @test
     */
    public function test_la_pantalla_de_empleados_lo_muestra_solo_con_la_opcion()
    {
        $slugs = function () {
            $respuesta = $this->getJson('api/permission')->assertStatus(200);

            return array_column($respuesta->json('models'), 'slug');
        };

        // La base de testing puede no traer el catálogo sembrado: se deja alineada (idempotente, no asigna a nadie).
        PermisosCatalogoHelper::aplicar();

        $this->como($this->dueno);

        // Opción apagada: la pantalla es la de hoy, sin el permiso nuevo.
        $this->assertNotContains(self::SLUG_LIMITADO, $slugs(), 'Con la opción apagada el permiso no aparece.');
        $this->assertContains('client.index', $slugs(), 'Los demás permisos siguen.');

        $this->prender_opcion(true);

        $respuesta = $this->getJson('api/permission')->assertStatus(200);
        $lista = array_column($respuesta->json('models'), 'slug');

        $this->assertContains(self::SLUG_LIMITADO, $lista, 'Con la opción prendida el permiso aparece.');
        $this->assertSame(
            array_search('client.index', $lista, true) + 1,
            array_search(self::SLUG_LIMITADO, $lista, true),
            'Aparece debajo de «Ver clientes».'
        );

        $this->prender_opcion(false);

        $this->assertNotContains(self::SLUG_LIMITADO, $slugs(), 'Al apagarla vuelve a ocultarse.');
    }
}
