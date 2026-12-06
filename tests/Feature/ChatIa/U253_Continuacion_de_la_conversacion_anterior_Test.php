<?php

namespace Tests\Feature\ChatIa;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261206, unidad U6 (G8, media) — lo último de la conversación anterior inmediata viaja con la nueva.
 *
 * 🔴 EL CASO REAL (San Cayetano, conv. 31 → 36, 08:29-08:32): en la conversación 31 el dueño aclaró «El perfil C 120-50 es media
 * unidad»; a los tres minutos entró una conversación NUEVA (36) con la lista y la tarjeta salió con 1 unidad; el dueño lo repitió.
 * Cada conversación arma sólo su historial: lo único que viaja de las anteriores es la lista de títulos «Tus últimas conversaciones…»,
 * sin contenido (`ConversacionesAnterioresIaHelper::bloque_para_prompt()`).
 *
 * Contrato: si la conversación actual tiene COMO MUCHO 2 mensajes de la persona y la conversación más reciente de la misma persona
 * tuvo actividad hasta 15 minutos antes del primer mensaje de la actual, el bloque de conversaciones anteriores suma al final
 * «La conversación #<id> terminó hace <N> minutos y puede ser la misma charla. Sus últimos mensajes:» con hasta 6 mensajes y la
 * instrucción de usar lo ya aclarado sin volver a preguntarlo (o ignorarlo si es otro tema).
 *
 * El system se mide como lo arma el servicio para el turno (`build_system_payload`, WhatsApp con acciones), que es lo que se manda al
 * modelo. Nada sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U253_Continuacion_de_la_conversacion_anterior_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** La aclaración que se perdía en el caso real. */
    const ACLARACION = 'El perfil C 120-50 es media unidad';

    /** @var AsistenteIaService */
    protected $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio(['agente_proveedor' => 'deepseek']);

        config(['services.deepseek.api_key' => 'clave-de-prueba-u253']);

        $this->service = new AsistenteIaService();
    }

    /**
     * Una conversación con sus mensajes, el primero en `$cuando` y cada siguiente un minuto después.
     *
     * @param  string  $titulo
     * @param  array  $mensajes  Cada uno: [rol, contenido, estado opcional].
     * @param  Carbon  $cuando
     * @param  User|null  $persona  Quién habla (por defecto el dueño).
     * @return AiConversation
     */
    protected function charla_de($titulo, array $mensajes, Carbon $cuando, $persona = null)
    {
        $persona = is_null($persona) ? $this->dueno : $persona;

        $conversation = AiConversation::create([
            'user_id'         => $this->dueno->id,
            'auth_user_id'    => $persona->id,
            'titulo'          => $titulo,
            'origen'          => 'whatsapp',
            'created_at'      => $cuando->copy(),
            'updated_at'      => $cuando->copy(),
            'last_message_at' => $cuando->copy()->addMinutes(max(0, count($mensajes) - 1)),
        ]);

        foreach ($mensajes as $i => $mensaje) {
            $momento = $cuando->copy()->addMinutes($i);

            AiMessage::create([
                'ai_conversation_id' => $conversation->id,
                'rol'                => $mensaje[0],
                'contenido'          => $mensaje[1],
                'estado'             => isset($mensaje[2]) ? $mensaje[2] : 'listo',
                'canal'              => AiMessage::CANAL_WHATSAPP,
                'created_at'         => $momento,
                'updated_at'         => $momento,
            ]);
        }

        return $conversation;
    }

    /**
     * La conversación A del caso real: la aclaración es el ÚLTIMO mensaje, a las `$cuando` + 2 minutos.
     *
     * @param  Carbon  $cuando  El primer mensaje de A.
     * @param  User|null  $persona
     * @return AiConversation
     */
    protected function conversacion_a(Carbon $cuando, $persona = null)
    {
        return $this->charla_de('Presupuesto de perfiles', [
            ['user', 'Armame un presupuesto para Juan Pérez con perfil C 120-50'],
            ['assistant', '¿Cuántas unidades del perfil C 120-50?'],
            ['user', self::ACLARACION],
        ], $cuando, $persona);
    }

    /**
     * El system que se manda al modelo en el turno de la conversación, todo junto.
     *
     * @param  AiConversation  $conversation
     * @return string
     */
    protected function system_del_turno(AiConversation $conversation)
    {
        return implode("\n", array_column($this->service->build_system_payload($conversation, $this->dueno, true, true), 'text'));
    }

    /**
     * 🔴 CA18 (reproduce G8): A termina a las T (su último mensaje: «es media unidad»); B (nueva) tiene su primer mensaje a T + 1
     * minuto. El system del turno de B trae «La conversación #A terminó hace 1 minuto(s)», el texto de la aclaración y la instrucción
     * de usar lo ya aclarado. Hoy no lo trae.
     *
     * @test
     */
    public function test_lo_aclarado_un_minuto_antes_viaja_con_la_conversacion_nueva()
    {
        $primero_de_a = Carbon::now()->subMinutes(10);
        $a            = $this->conversacion_a($primero_de_a);

        // El último mensaje de A es a las T = primero + 2 minutos; B arranca un minuto después.
        $primero_de_b = $primero_de_a->copy()->addMinutes(3);

        $b = $this->charla_de('Presupuesto de perfiles (nueva)', [
            ['user', 'Presupuesto para Juan Pérez: perfil C 120-50'],
            ['assistant', '', 'pendiente'],
        ], $primero_de_b);

        $system = $this->system_del_turno($b);

        // Precondición (hoy ya pasa): la lista de títulos de siempre trae a A.
        $this->assertEnElTexto('- #' . $a->id . ' · ', $system, 'Precondición: la lista de conversaciones anteriores trae a A.');

        $this->assertSame(1, preg_match('/La conversación #' . $a->id . ' terminó hace 1 minutos?/u', $system), 'El bloque de continuación de A no figura en el system.');
        $this->assertEnElTexto(self::ACLARACION, $system, 'Lo que el dueño aclaró viaja con la conversación nueva.');
        $this->assertEnElTexto('usá lo que ya quedó aclarado', $system);
        $this->assertEnElTexto('sin volver a preguntarlo', $system);
        $this->assertEnElTexto('si es otro tema, ignoralo', $system);
    }

    /**
     * CA19: NO viaja el bloque de continuación (la lista de títulos de siempre sí) si A terminó hace 2 horas, si B ya tiene 3 mensajes
     * de la persona, o si A es de otra persona (otro `auth_user_id`).
     *
     * @test
     */
    public function test_no_viaja_si_paso_mucho_tiempo_ya_hay_charla_o_es_otra_persona()
    {
        // 1) A terminó hace más de 2 horas: pasó mucho tiempo.
        $vieja = $this->conversacion_a(Carbon::now()->subHours(3));

        $b_reciente = $this->charla_de('Otro presupuesto', [
            ['user', 'Presupuesto para Ana López'],
            ['assistant', '', 'pendiente'],
        ], Carbon::now()->subMinutes(1));

        $system = $this->system_del_turno($b_reciente);

        $this->assertEnElTexto('- #' . $vieja->id . ' · ', $system, 'La lista de títulos de siempre sí va.');
        $this->assertNoEnElTexto('terminó hace', $system, 'Con A de hace 2 horas no hay bloque de continuación.');
        $this->assertNoEnElTexto(self::ACLARACION, $system);

        $this->control_positivo();
    }

    /**
     * CA19 (segunda parte): B ya tiene 3 mensajes de la persona (la charla ya está en marcha) y A es de otra persona.
     *
     * @test
     */
    public function test_con_la_charla_en_marcha_o_de_otra_persona_no_viaja()
    {
        // 2) A reciente, pero B ya tiene 3 mensajes de la persona.
        $primero_de_a = Carbon::now()->subMinutes(10);
        $a            = $this->conversacion_a($primero_de_a);

        $b_en_marcha = $this->charla_de('Presupuesto en marcha', [
            ['user', 'Presupuesto para Juan Pérez'],
            ['assistant', '¿Qué artículos?'],
            ['user', 'perfil C 120-50'],
            ['assistant', '¿Cuántas unidades?'],
            ['user', 'una'],
            ['assistant', '', 'pendiente'],
        ], $primero_de_a->copy()->addMinutes(3));

        $system = $this->system_del_turno($b_en_marcha);

        $this->assertEnElTexto('- #' . $a->id . ' · ', $system, 'La lista de títulos de siempre sí va.');
        $this->assertNoEnElTexto('terminó hace', $system, 'Con 3 mensajes de la persona la charla ya está en marcha.');

        // 3) A es de OTRA persona (un empleado): no se mezcla ni la lista ni la continuación.
        $empleado = User::create([
            'name'     => 'Empleado U253',
            'email'    => 'continuacion-u253-emp-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id,
        ]);

        $otro_inicio = Carbon::now()->subMinutes(30);
        $de_otro     = $this->conversacion_a($otro_inicio, $empleado);

        $b_del_dueno = $this->charla_de('Presupuesto del dueño', [
            ['user', 'Presupuesto para Luis Gómez'],
            ['assistant', '', 'pendiente'],
        ], $otro_inicio->copy()->addMinutes(3));

        $system_del_dueno = $this->system_del_turno($b_del_dueno);

        $this->assertNoEnElTexto('#' . $de_otro->id . ' ', $system_del_dueno, 'La conversación del empleado no es de esta persona.');
        $this->assertNoEnElTexto('terminó hace', $system_del_dueno);
        $this->assertNoEnElTexto(self::ACLARACION, $system_del_dueno);

        $this->control_positivo();
    }

    /**
     * Control positivo de los casos negativos: con una persona NUEVA (un empleado propio) cuya conversación A terminó hace un minuto,
     * el bloque de continuación SÍ viaja. Así lo que no viaja en los otros casos lo explica la condición que se prueba (el tiempo, la
     * charla en marcha, la otra persona) y no que el bloque nunca exista.
     *
     * @return void
     */
    protected function control_positivo()
    {
        $persona = User::create([
            'name'     => 'Empleado de control U253',
            'email'    => 'continuacion-u253-ctl-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id,
        ]);

        $inicio = Carbon::now()->subMinutes(10);
        $a      = $this->conversacion_a($inicio, $persona);
        $b      = $this->charla_de('Control', [['user', 'Presupuesto de control'], ['assistant', '', 'pendiente']], $inicio->copy()->addMinutes(3), $persona);

        $this->assertSame(1, preg_match('/La conversación #' . $a->id . ' terminó hace 1 minutos?/u', $this->system_del_turno($b)), 'Control positivo: con A de hace un minuto el bloque sí viaja.');
    }

    /**
     * Afirma que el texto grande (el system del turno) contiene lo buscado, sin volcar el texto entero si falla.
     *
     * @param  string  $buscado
     * @param  string  $texto
     * @param  string  $mensaje
     * @return void
     */
    protected function assertEnElTexto($buscado, $texto, $mensaje = '')
    {
        $this->assertTrue(strpos($texto, $buscado) !== false, ($mensaje !== '' ? $mensaje . ' — ' : '') . 'No figura en el system: «' . $buscado . '»');
    }

    /**
     * Afirma que el texto grande (el system del turno) NO contiene lo buscado, sin volcar el texto entero si falla.
     *
     * @param  string  $buscado
     * @param  string  $texto
     * @param  string  $mensaje
     * @return void
     */
    protected function assertNoEnElTexto($buscado, $texto, $mensaje = '')
    {
        $this->assertTrue(strpos($texto, $buscado) === false, ($mensaje !== '' ? $mensaje . ' — ' : '') . 'No tendría que figurar en el system: «' . $buscado . '»');
    }
}
