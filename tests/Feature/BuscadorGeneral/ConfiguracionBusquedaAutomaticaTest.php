<?php

namespace Tests\Feature\BuscadorGeneral;

use App\Http\Controllers\Helpers\UserProfileChangeDescriptionHelper;
use App\Models\User;
use Database\Seeders\ActivarBusquedaAutomaticaServianSeeder;
use Tests\EmpresaTestCase;

class ConfiguracionBusquedaAutomaticaTest extends EmpresaTestCase
{
    /**
     * La búsqueda automática arranca apagada tanto en un comercio existente como en uno nuevo.
     */
    public function test_arranca_apagada_en_comercios_existentes_y_nuevos(): void
    {
        $this->getJson('api/user')->assertOk()
            ->assertJsonPath('user.global_search_auto_enabled', false);

        /** Comercio nuevo, sin pasar ninguna preferencia al crearlo. */
        $new_owner = User::create([
            'name' => 'Comercio nuevo de prueba',
            'email' => 'comercio-busqueda-nuevo@example.test',
            'password' => bcrypt('clave-de-prueba'),
        ]);

        $this->assertFalse($new_owner->fresh()->global_search_auto_enabled);
    }

    /**
     * El dueño puede prenderla y apagarla. Guardar desde un formulario sin esa clave la conserva.
     */
    public function test_el_dueno_puede_cambiar_la_opcion_desde_su_perfil(): void
    {
        /** Dueño del comercio de prueba. */
        $owner = auth()->user();

        $this->save_profile($owner, ['global_search_auto_enabled' => true])->assertOk();
        $this->assertTrue($owner->fresh()->global_search_auto_enabled);

        $this->save_profile($owner)->assertOk();
        $this->assertTrue($owner->fresh()->global_search_auto_enabled);

        $this->save_profile($owner, ['global_search_auto_enabled' => false])->assertOk();
        $this->assertFalse($owner->fresh()->global_search_auto_enabled);
    }

    /**
     * El empleado usa el valor del dueño y guardar su propio perfil no modifica el del comercio.
     */
    public function test_el_empleado_usa_la_opcion_del_dueno_y_no_puede_cambiarla(): void
    {
        /** Dueño del comercio de prueba. */
        $owner = auth()->user();
        $this->save_profile($owner, ['global_search_auto_enabled' => true])->assertOk();

        /** Empleado administrador del mismo comercio. */
        $employee = User::create([
            'name' => 'Empleado de prueba',
            'email' => 'empleado-busqueda@example.test',
            'password' => bcrypt('clave-de-prueba'),
            'owner_id' => $owner->id,
            'admin_access' => 1,
        ]);

        $this->app['auth']->forgetGuards();
        $this->app['session']->flush();
        $this->actingAs($employee, 'web');

        $this->getJson('api/user')->assertOk()
            ->assertJsonPath('user.owner.global_search_auto_enabled', true);

        $this->save_profile($employee, ['global_search_auto_enabled' => false])->assertOk();
        $this->assertTrue($owner->fresh()->global_search_auto_enabled);
        $this->assertFalse($employee->fresh()->global_search_auto_enabled);
    }

    /**
     * El cambio de la opción aparece en el detalle de cambios de perfil.
     */
    public function test_el_cambio_queda_en_el_registro_del_perfil(): void
    {
        /** Dueño del comercio de prueba y estado previo de sus preferencias. */
        $owner = auth()->user();
        $before = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($owner);

        $this->save_profile($owner, ['global_search_auto_enabled' => true])->assertOk();

        /** Estado persistido y descripción que se comunica a las demás sesiones. */
        $after = UserProfileChangeDescriptionHelper::snapshot_tracked_attributes($owner->fresh());
        $descriptions = UserProfileChangeDescriptionHelper::build_change_descriptions($before, $after, null, null);

        $this->assertStringContainsString('Buscar automáticamente', implode("\n", $descriptions));
    }

    /**
     * El seeder de despliegue sólo prende la opción de los dueños en los frentes de Servian.
     *
     * @dataProvider urls_del_despliegue
     */
    public function test_el_seeder_respeta_el_comercio_y_solo_toca_duenos(string $url, bool $enabled): void
    {
        config(['app.url' => $url]);

        /** Cuentas de prueba que comparten el esquema, una de ellas empleada. */
        $owner = auth()->user();
        $employee = User::create([
            'name' => 'Empleado de despliegue',
            'email' => 'empleado-despliegue-busqueda@example.test',
            'password' => bcrypt('clave-de-prueba'),
            'owner_id' => $owner->id,
        ]);

        $this->seed(ActivarBusquedaAutomaticaServianSeeder::class);
        $this->seed(ActivarBusquedaAutomaticaServianSeeder::class);

        $this->assertSame($enabled, $owner->fresh()->global_search_auto_enabled);
        $this->assertFalse($employee->fresh()->global_search_auto_enabled);
    }

    /**
     * URLs oficiales de los dos frentes, una URL de otro cliente y un dominio parecido.
     *
     * @return array<string, array{string, bool}>
     */
    public function urls_del_despliegue(): array
    {
        return [
            'principal de Servian' => ['https://api-servian.comerciocity.com/public', true],
            'rotación de Servian' => ['https://api-servian2.comerciocity.com/public', true],
            'otro cliente' => ['https://api-otro.comerciocity.com/public', false],
            'host parecido' => ['https://api-servian.comerciocity.com.example.test/public', false],
        ];
    }

    /**
     * Replica el PUT del formulario General, omitiendo la opción si el cliente no la manda.
     *
     * @param User $user Usuario autenticado cuyo perfil se guarda.
     * @param array $changes Campos editados explícitamente.
     * @return \Illuminate\Testing\TestResponse
     */
    private function save_profile(User $user, array $changes = [])
    {
        /** Valores actuales que carga el formulario de perfil. */
        $payload = $user->fresh()->toArray();
        unset($payload['global_search_auto_enabled']);

        return $this->putJson('api/user/'.$user->id, array_merge($payload, $changes));
    }
}
