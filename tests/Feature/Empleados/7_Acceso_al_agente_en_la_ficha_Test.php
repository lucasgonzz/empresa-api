<?php

namespace Tests\Feature\Empleados;

use App\Http\Controllers\Helpers\asistente_ia\PropuestaPermisoEmpleadoIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión agente-empleados-horario-laboral (22/12/2026) — CA2: las dos tildes del agente en la ficha del empleado.
 *
 * Se escriben sólo si la clave vino con valor: ausente o null no las toca (en el alta rige el default 1/0).
 * No siguen la regla «ausente = 0» de las demás tildes. PHP 7.4.
 *
 * @group empleados
 * @group agente-horario-laboral
 */
class Acceso_al_agente_en_la_ficha_Test extends EmpresaTestCase
{
    /** @var \App\Models\User */
    protected $owner;

    /** @var array<int, ExtencionEmpresa> */
    protected $extensiones_enganchadas = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();

        /* El asistente necesita una clave; este test no sale a la red. */
        config(['services.deepseek.api_key' => 'clave-de-prueba-ficha-agente']);
    }

    protected function tearDown(): void
    {
        foreach ($this->extensiones_enganchadas as $extencion) {
            $this->owner->extencions()->detach($extencion->id);
        }

        parent::tearDown();
    }

    /**
     * CA2: alta, edición, duplicado y cambio de permisos por el asistente.
     *
     * @return void
     */
    public function test_alta_edicion_duplicado_y_asistente()
    {
        /* Alta sin las claves: 1/0. */
        $sin_claves = $this->alta();
        $this->assert_tildes($sin_claves, 1, 0, 'alta sin las claves');

        /* Alta con las claves en null: también el default. */
        $con_null = $this->alta(['agent_chat_enabled' => null, 'agent_chat_only_business_hours' => null]);
        $this->assert_tildes($con_null, 1, 0, 'alta con null');

        /* Alta con 0/1. */
        $empleado = $this->alta(['agent_chat_enabled' => 0, 'agent_chat_only_business_hours' => 1]);
        $this->assert_tildes($empleado, 0, 1, 'alta con 0/1');

        /* Editar sin las claves (pestaña vieja) no las toca. */
        $this->editar($empleado);
        $this->assert_tildes($empleado, 0, 1, 'edición sin las claves');

        $this->editar($empleado, ['agent_chat_enabled' => null, 'agent_chat_only_business_hours' => null]);
        $this->assert_tildes($empleado, 0, 1, 'edición con null');

        /* Editar con valor sí las escribe. */
        $this->editar($empleado, ['agent_chat_enabled' => 1, 'agent_chat_only_business_hours' => 0]);
        $this->assert_tildes($empleado, 1, 0, 'edición con 1/0');

        $this->editar($empleado, ['agent_chat_enabled' => 0, 'agent_chat_only_business_hours' => 1]);
        $this->assert_tildes($empleado, 0, 1, 'edición con 0/1');

        /* Duplicar las copia. */
        $copia = $this->postJson('api/employee/' . $empleado->id . '/duplicate', [
            'name'             => 'Copia',
            'doc_number'       => 'DOC-HL-COPIA-' . uniqid(),
            'visible_password' => 'clave-copia',
        ])->assertStatus(201);

        $this->assert_tildes(User::find($copia->json('model.id')), 0, 1, 'duplicado');

        /* Cambiar permisos por el asistente no las modifica. */
        $this->sacar_un_permiso_por_el_asistente($empleado);
        $this->assert_tildes($empleado, 0, 1, 'cambio de permisos por el asistente');
    }

    /**
     * Alta por la ruta real.
     *
     * @param  array  $cambios
     * @return \App\Models\User
     */
    protected function alta(array $cambios = [])
    {
        $this->como_el_dueno();

        $datos = array_merge([
            'name'             => 'Empleado HL',
            'doc_number'       => 'DOC-HL-' . uniqid(),
            'visible_password' => 'clave-hl',
        ], $cambios);

        $this->postJson('api/employee', $datos)->assertStatus(201);

        return User::where('doc_number', $datos['doc_number'])->firstOrFail();
    }

    /**
     * Edición por la ruta real, con el modelo como lo manda la SPA vieja (sin las tildes nuevas) más los cambios.
     *
     * @param  \App\Models\User  $empleado
     * @param  array  $cambios
     * @return void
     */
    protected function editar(User $empleado, array $cambios = [])
    {
        $this->como_el_dueno();

        $this->putJson('api/employee/' . $empleado->id, array_merge([
            'id'               => $empleado->id,
            'name'             => $empleado->name,
            'doc_number'       => $empleado->doc_number,
            'visible_password' => 'clave-hl',
        ], $cambios))->assertStatus(200);
    }

    /**
     * Vuelve a autenticar al dueño: después de una request queda sanctum como guard por defecto.
     *
     * @return void
     */
    protected function como_el_dueno()
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');

        $this->actingAs($this->owner, 'web');
    }

    /**
     * @param  \App\Models\User  $empleado
     * @param  int  $habilitado
     * @param  int  $solo_en_horario
     * @param  string  $caso
     * @return void
     */
    protected function assert_tildes(User $empleado, $habilitado, $solo_en_horario, $caso)
    {
        $recargado = User::find($empleado->id);

        $this->assertNotNull($recargado->agent_chat_enabled, $caso . ': falta agent_chat_enabled.');
        $this->assertSame($habilitado, (int) $recargado->agent_chat_enabled, $caso . ' (agent_chat_enabled)');
        $this->assertNotNull($recargado->agent_chat_only_business_hours, $caso . ': falta agent_chat_only_business_hours.');
        $this->assertSame($solo_en_horario, (int) $recargado->agent_chat_only_business_hours, $caso . ' (agent_chat_only_business_hours)');
    }

    /**
     * Propone y confirma, como el chat, sacarle un permiso al empleado.
     *
     * @param  \App\Models\User  $empleado
     * @return void
     */
    protected function sacar_un_permiso_por_el_asistente(User $empleado)
    {
        foreach (['agentes_ia', PropuestaPermisoEmpleadoIaHelper::EXTENSION] as $slug) {
            $extencion = ExtencionEmpresa::where('slug', $slug)->first();

            if (is_null($extencion)) {
                $extencion = ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
            }

            $this->owner->extencions()->syncWithoutDetaching([$extencion->id]);
            $this->extensiones_enganchadas[] = $extencion;
        }

        $this->owner->load('extencions');
        $this->como_el_dueno();

        $permiso = PermissionEmpresa::forceCreate(['name' => 'Permiso HL', 'model_name' => 'Cajas', 'slug' => 'zz_hl.' . uniqid()]);

        /* Nombre único para que la herramienta lo encuentre sin ambigüedad. */
        $empleado->forceFill(['name' => 'zz-hl Brisa ' . uniqid(), 'password' => Hash::make('clave-hl')])->save();
        $empleado->permissions()->sync([$permiso->id]);

        $conversation = AiConversation::create(['user_id' => $this->owner->id, 'auth_user_id' => $this->owner->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Sacale el permiso', 'estado' => 'listo']);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        $resultado = HerramientasDeCarga::ejecutar('proponer_permiso_de_empleado', [
            'empleado' => $empleado->name,
            'permiso'  => $permiso->slug,
            'accion'   => 'sacar',
        ], $conversation, $assistant);

        $respuesta = json_decode($resultado['content'], true);

        $this->assertTrue(!empty($respuesta['ok']), $resultado['content']);

        $assistant->forceFill(['estado' => 'listo', 'contenido' => 'Te dejé la tarjeta para confirmar.'])->save();

        $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $respuesta['tarjeta_id'] . '/confirmar')
            ->assertStatus(200);

        $this->assertCount(0, User::find($empleado->id)->permissions, 'El asistente tenía que sacar el permiso.');
    }
}
