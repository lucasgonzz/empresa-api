<?php

namespace Tests\Feature\ChatIa;

use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\BusinessHoursConfig;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Misión agente-empleados-horario-laboral (22/12/2026) — CA11: el mismo corte en el chat del panel.
 *
 * Al panel sólo llega el dueño o un empleado con `admin_access`. Reloj fijo: lunes 4/1/2027. PHP 7.4.
 *
 * @group chat-ia
 * @group agente-horario-laboral
 */
class Acceso_del_empleado_al_agente_en_el_panel_Test extends TestCase
{
    use DatabaseTransactions;

    /** Zona horaria del negocio. */
    const TZ = 'America/Argentina/Buenos_Aires';

    /** Texto exacto de «sin habilitar». */
    const SIN_HABILITAR = 'Tu usuario no tiene habilitado hablar con el agente. Si lo necesitás, pedíselo al dueño del negocio.';

    /** Texto exacto de «fuera de horario» del lunes a las 14:00. */
    const FUERA_DE_HORARIO = 'Ahora estás fuera del horario laboral, así que no puedo responderte. Escribime de nuevo cuando estés en horario laboral. El negocio abre hoy a las 16:00.';

    /** Marca (`error_mensaje`) de los dos mensajes de un turno cortado. */
    const MARCA = 'turno_cortado_por_acceso';

    /** @var User */
    protected $comercio;

    /** @var User Empleado con acceso de administrador. */
    protected $encargado;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-01-04 14:00:00', self::TZ));

        config(['services.deepseek.api_key' => 'clave-de-prueba-horario-laboral-panel']);
        Http::fake(['*' => Http::response(['error' => 'sin red en los tests'], 500)]);

        $this->comercio = User::create([
            'name'         => 'Comercio panel horario',
            'company_name' => 'Ferreteria panel',
            'email'        => 'hl-panel-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->encargado = User::create([
            'name'         => 'Encargado panel',
            'email'        => 'hl-panel-encargado-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
            'owner_id'     => $this->comercio->id,
            'admin_access' => 1,
        ]);

        config(['app.USER_ID' => $this->comercio->id]);

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Asistente IA']);
        }

        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');

        /* Lunes partido: 08:00–13:00 y 16:00–20:00; el reloj (14:00) cae en el medio. */
        BusinessHoursConfig::create([
            'user_id'     => $this->comercio->id,
            'timezone'    => self::TZ,
            'configurado' => true,
            'semana'      => [[
                'dia_semana' => 1,
                'dia'        => 'lunes',
                'dia_label'  => 'Lunes',
                'abierto'    => true,
                'estado'     => 'con_horario',
                'origen'     => 'dia_propio',
                'rangos'     => [['desde' => '08:00', 'hasta' => '13:00'], ['desde' => '16:00', 'hasta' => '20:00']],
                'cierre'     => '20:00',
            ]],
            'dias_crudos' => [],
        ]);

        Queue::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * CA11: el empleado con `admin_access` cortado recibe 201 con el assistant 'listo' y el texto, sin job, sin IA y
     * sin que el hilo de WhatsApp pase a ser exclusivo del sistema.
     *
     * @test
     */
    public function test_corte_en_el_panel()
    {
        $casos = [
            'fuera de horario' => [1, 1, self::FUERA_DE_HORARIO],
            'sin habilitar'    => [0, 0, self::SIN_HABILITAR],
        ];

        $this->actingAs($this->encargado, 'web');

        foreach ($casos as $caso => $datos) {
            list($habilitado, $solo_en_horario, $texto) = $datos;

            $this->tildes($this->encargado, $habilitado, $solo_en_horario);
            $conversation = $this->hilo_de_whatsapp($this->encargado);

            $respuesta = $this->postJson('api/ai-conversations/' . $conversation->id . '/messages', [
                'contenido' => 'Anotá un gasto de 5000 de flete',
                'acciones'  => true,
            ])->assertStatus(201);

            $this->assertSame('listo', $respuesta->json('assistant_message.estado'), $caso);
            $this->assertSame($texto, $respuesta->json('assistant_message.contenido'), $caso);

            $assistant = AiMessage::withoutGlobalScopes()->find($respuesta->json('assistant_message.id'));
            $user_message = AiMessage::withoutGlobalScopes()->find($respuesta->json('user_message.id'));

            $this->assertSame(self::MARCA, (string) $assistant->error_mensaje, $caso);
            $this->assertSame(self::MARCA, (string) $user_message->error_mensaje, $caso);
            $this->assertNull($conversation->fresh()->sistema_exclusivo_at, $caso . ': el hilo sigue también en WhatsApp.');
        }

        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    /**
     * CA11 (nace en verde): el dueño, aun con las columnas sin tocar, y el encargado sin ninguna restricción
     * siguen con el job de siempre.
     *
     * @test
     */
    public function test_sin_restriccion_el_turno_del_panel_sigue_igual()
    {
        foreach ([$this->comercio, $this->encargado] as $persona) {
            app('auth')->forgetGuards();
            $this->actingAs($persona, 'web');

            $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $persona->id]);

            $this->postJson('api/ai-conversations/' . $conversation->id . '/messages', ['contenido' => 'hola'])
                ->assertStatus(201)
                ->assertJsonPath('assistant_message.estado', 'pendiente');
        }

        Queue::assertPushed(ResponderMensajeChatIaJob::class, 2);
    }

    /**
     * CA11 (nace en verde): un empleado sin `admin_access` sigue sin llegar al panel.
     *
     * @test
     */
    public function test_el_empleado_sin_admin_access_sigue_afuera()
    {
        $this->encargado->forceFill(['admin_access' => 0])->save();
        $this->actingAs($this->encargado, 'web');

        $conversation = $this->hilo_de_whatsapp($this->encargado);

        $this->postJson('api/ai-conversations/' . $conversation->id . '/messages', ['contenido' => 'hola'])
            ->assertStatus(403);

        Queue::assertNothingPushed();
    }

    /**
     * Guarda las dos tildes de una persona.
     *
     * @param  \App\Models\User  $persona
     * @param  int  $habilitado
     * @param  int  $solo_en_horario
     * @return void
     */
    protected function tildes(User $persona, $habilitado, $solo_en_horario)
    {
        $persona->forceFill([
            'agent_chat_enabled'             => $habilitado,
            'agent_chat_only_business_hours' => $solo_en_horario,
        ])->save();
    }

    /**
     * Un hilo que nació por WhatsApp y todavía no es exclusivo del sistema.
     *
     * @param  \App\Models\User  $persona
     * @return \App\Models\AiConversation
     */
    protected function hilo_de_whatsapp(User $persona)
    {
        $conversation = AiConversation::create([
            'user_id'         => $this->comercio->id,
            'auth_user_id'    => $persona->id,
            'origen'          => AiConversation::ORIGEN_WHATSAPP,
            'last_message_at' => now(),
        ]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'hola',
            'estado'             => 'listo',
            'canal'              => AiMessage::CANAL_WHATSAPP,
        ]);

        $this->assertSame(AiMessage::CANAL_WHATSAPP, $conversation->fresh()->origen_canal, 'Fixture: es un hilo de WhatsApp.');

        return $conversation;
    }
}
