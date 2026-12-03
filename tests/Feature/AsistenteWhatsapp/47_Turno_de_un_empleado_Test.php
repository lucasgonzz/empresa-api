<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;

/**
 * Misión asistente-empleados (3/12/2026) — CA5, CA6 y CA7: el turno del asistente por WhatsApp
 * corrido como un EMPLEADO del comercio, por la ruta nueva
 * `POST api/admin-sync/asistente/empleados/mensajes`.
 *
 * 🔴 QUÉ PROTEGE ESTE ARCHIVO. La identidad de quien habla es lo que decide qué puede ver y cargar.
 * El motor del turno ya separa al negocio (`ai_conversations.user_id` = dueño) de la persona
 * (`auth_user_id` = quien escribe): acá se fija que la ruta nueva corra el turno con el EMPLEADO como
 * persona, que cada empleado tenga su propio hilo, que un id inválido (inexistente, el dueño o un
 * empleado de otro comercio) NUNCA cree una conversación, y que la ruta del dueño siga igual.
 *
 * 🔴 POR QUÉ UNA RUTA NUEVA Y NO UN CAMPO OPCIONAL EN `asistente/mensajes`: un empresa viejo ignoraría
 * el campo y correría el turno como el dueño, abriéndole todo el negocio al empleado. Con una ruta
 * nueva, el empresa viejo contesta 404 y nunca corre el turno.
 *
 * Los tests de esta clase que tocan la ruta nueva están en ROJO hasta que se implemente (404 de la ruta);
 * `test_la_ruta_del_dueno_sigue_igual` fija comportamiento que ya existe y debe seguir en verde.
 *
 * IMPORTANTE: código compatible con PHP 7.4 (el de empresa-api).
 *
 * @group asistente-whatsapp
 * @group asistente-empleados
 */
class Turno_de_un_empleado_Test extends AsistenteWhatsappTestCase
{
    /** Ruta nueva del contrato (§12.2 del plan). */
    const RUTA_EMPLEADO = 'api/admin-sync/asistente/empleados/mensajes';

    protected function setUp(): void
    {
        parent::setUp();

        $this->dar_extension();

        Queue::fake();
    }

    /**
     * POST del mensaje de un empleado, tal como lo manda el admin nuevo.
     *
     * @param  array  $datos  Campos a pisar (o a sumar) del cuerpo.
     * @param  bool  $con_clave  false = sin el header de la clave del admin.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function mandar_como_empleado(array $datos = [], $con_clave = true)
    {
        $cuerpo = array_merge([
            'texto'               => 'Hola, ¿qué precio tiene el martillo?',
            'tipo'                => 'texto',
            'empresa_user_id'     => $this->empleado->id,
            'whatsapp_message_id' => 'wamid.EMPLEADO' . uniqid(),
        ], $datos);

        return $this->postJson(self::RUTA_EMPLEADO, $cuerpo, $this->headers($con_clave));
    }

    /**
     * Cuántas conversaciones de WhatsApp tiene un comercio (cualquier persona).
     *
     * @param  \App\Models\User|null  $duenio
     * @return int
     */
    protected function conversaciones_del_comercio($duenio = null)
    {
        $duenio = is_null($duenio) ? $this->comercio : $duenio;

        return AiConversation::where('user_id', $duenio->id)->count();
    }

    /**
     * CA5 — el camino completo: 202 con la forma del contrato, la conversación a nombre del empleado
     * dentro del negocio del dueño, el job de siempre despachado, el segundo mensaje en el MISMO hilo
     * del empleado y el mensaje del dueño en OTRO hilo con él como persona.
     *
     * @test
     */
    public function test_el_turno_del_empleado_corre_con_su_persona_y_su_hilo()
    {
        $primero = $this->mandar_como_empleado(['texto' => 'hola'])->assertStatus(202);

        $primero->assertJsonStructure([
            'ai_conversation_id', 'ai_message_id', 'estado', 'admite_avisos', 'empresa_user_id',
        ]);

        $this->assertSame((int) $this->empleado->id, (int) $primero->json('empresa_user_id'));
        $this->assertSame('pendiente', $primero->json('estado'));

        $conversacion = AiConversation::find($primero->json('ai_conversation_id'));

        // El negocio es el del dueño; la persona, el empleado; el canal, WhatsApp.
        $this->assertSame((int) $this->comercio->id, (int) $conversacion->user_id, 'Los datos, el plan y el tope son del dueño.');
        $this->assertSame((int) $this->empleado->id, (int) $conversacion->auth_user_id, 'Quien habla (y con qué permisos) es el empleado.');
        $this->assertSame(AiConversation::ORIGEN_WHATSAPP, $conversacion->origen);

        // El assistant pendiente y el mensaje del empleado quedaron en el canal de WhatsApp.
        $assistant = AiMessage::find($primero->json('ai_message_id'));
        $this->assertSame('assistant', $assistant->rol);
        $this->assertSame(AiMessage::CANAL_WHATSAPP, $assistant->canal);

        // Se despachó el MISMO job de respuesta que usa el dueño.
        Queue::assertPushed(ResponderMensajeChatIaJob::class);

        // Un segundo mensaje del empleado cae en LA MISMA conversación (su hilo propio).
        $segundo = $this->mandar_como_empleado(['texto' => 'y el de goma'])->assertStatus(202);

        $this->assertSame(
            (int) $primero->json('ai_conversation_id'),
            (int) $segundo->json('ai_conversation_id'),
            'Pasaron segundos, no seis horas: el empleado sigue en su hilo.'
        );

        // Un mensaje del DUEÑO por la ruta de siempre cae en OTRA conversación, con él como persona.
        $del_dueno = $this->mandar(['texto' => 'hola, soy el dueño'])->assertStatus(202);

        $this->assertNotSame(
            (int) $primero->json('ai_conversation_id'),
            (int) $del_dueno->json('ai_conversation_id'),
            'Cada persona tiene su hilo: el del dueño no es el del empleado.'
        );

        $conversacion_del_dueno = AiConversation::find($del_dueno->json('ai_conversation_id'));

        $this->assertSame((int) $this->comercio->id, (int) $conversacion_del_dueno->auth_user_id);

        // Y el empleado no se cuela en el hilo del dueño cuando vuelve a escribir.
        $tercero = $this->mandar_como_empleado(['texto' => 'otra más'])->assertStatus(202);

        $this->assertSame((int) $primero->json('ai_conversation_id'), (int) $tercero->json('ai_conversation_id'));
    }

    /**
     * CA5 — el admin hace polling del mensaje de un empleado con el mismo `GET asistente/mensajes/{id}`
     * de siempre, y reserva y libera la entrega igual que con el dueño. Hoy responde 404 porque el
     * mensaje se busca con `auth_user_id = dueño`.
     *
     * La conversación se arma directo (sin pasar por la ruta nueva) para medir SÓLO el polling.
     *
     * @test
     */
    public function test_el_polling_devuelve_el_mensaje_del_empleado()
    {
        $conversacion = AiConversation::create([
            'user_id'         => $this->comercio->id,
            'auth_user_id'    => $this->empleado->id,
            'origen'          => AiConversation::ORIGEN_WHATSAPP,
            'last_message_at' => now(),
        ]);

        $this->mensaje($conversacion, 'user', 'listo', ['contenido' => 'Hola']);

        $assistant = $this->mensaje($conversacion, 'assistant', 'listo', ['contenido' => 'Hola, te cuento.']);

        $respuesta = $this->getJson('api/admin-sync/asistente/mensajes/' . $assistant->id, $this->headers())
            ->assertStatus(200);

        $this->assertSame('listo', $respuesta->json('estado'));
        $this->assertSame('Hola, te cuento.', $respuesta->json('contenido'));

        // La reserva de entrega y su liberación también funcionan con el mensaje de un empleado.
        $reservado = $this->getJson(
            'api/admin-sync/asistente/mensajes/' . $assistant->id,
            array_merge($this->headers(), ['X-Reservar-Entrega-Whatsapp' => '1'])
        )->assertStatus(200);

        $token = $reservado->json('entrega_token');

        $this->assertNotEmpty($token, 'La reserva de entrega devuelve su token.');

        $this->postJson(
            'api/admin-sync/asistente/mensajes/' . $assistant->id . '/liberar-entrega',
            ['entrega_token' => $token],
            $this->headers()
        )->assertStatus(200);

        // Sigue acotado al negocio: el mensaje de la conversación de OTRO comercio da 404.
        $otro = $this->otro_dueno();

        $conversacion_ajena = AiConversation::create([
            'user_id'         => $otro->id,
            'auth_user_id'    => $otro->id,
            'origen'          => AiConversation::ORIGEN_WHATSAPP,
            'last_message_at' => now(),
        ]);

        $ajeno = $this->mensaje($conversacion_ajena, 'assistant', 'listo', ['contenido' => 'Del otro negocio.']);

        $this->getJson('api/admin-sync/asistente/mensajes/' . $ajeno->id, $this->headers())->assertStatus(404);
    }

    /**
     * CA5 — el admin reintenta el mismo POST (timeout, 5xx) con el MISMO wamid: se devuelven los
     * mismos ids y no se crea otro mensaje ni otro job.
     *
     * @test
     */
    public function test_reintento_con_el_mismo_wamid_es_idempotente()
    {
        $wamid = 'wamid.REINTENTO-EMPLEADO';

        $primero = $this->mandar_como_empleado(['whatsapp_message_id' => $wamid])->assertStatus(202);

        $mensajes_antes = AiMessage::where('ai_conversation_id', $primero->json('ai_conversation_id'))->count();

        $reintento = $this->mandar_como_empleado(['whatsapp_message_id' => $wamid])->assertStatus(202);

        $this->assertSame((int) $primero->json('ai_message_id'), (int) $reintento->json('ai_message_id'));
        $this->assertSame((int) $primero->json('ai_conversation_id'), (int) $reintento->json('ai_conversation_id'));

        $this->assertSame(
            $mensajes_antes,
            AiMessage::where('ai_conversation_id', $primero->json('ai_conversation_id'))->count(),
            'El reintento no crea otro AiMessage.'
        );

        Queue::assertPushed(ResponderMensajeChatIaJob::class, 1);

        // El mismo wamid de OTRA persona (el dueño) no es un reintento del empleado: es un mensaje nuevo.
        $del_dueno = $this->mandar(['whatsapp_message_id' => $wamid . '-dueno'])->assertStatus(202);

        $this->assertNotSame((int) $primero->json('ai_conversation_id'), (int) $del_dueno->json('ai_conversation_id'));
    }

    /**
     * Los cinco `empresa_user_id` inválidos del CA6.
     *
     * Un data provider corre ANTES del setUp, así que devuelve CLAVES de caso y el test arma el
     * `empresa_user_id` con la fixture ya creada.
     *
     * @return array<string, array<int, string>>
     */
    public function empleados_invalidos()
    {
        return [
            'ausente'                => ['ausente'],
            'cero'                   => ['cero'],
            'inexistente'            => ['inexistente'],
            'el_dueno'               => ['el_dueno'],
            'empleado_de_otro_dueno' => ['empleado_de_otro_dueno'],
        ];
    }

    /**
     * CA6 — cada caso inválido responde 422 `empleado_invalido` y NO crea conversación.
     *
     * @dataProvider empleados_invalidos
     * @test
     *
     * @param  string  $caso
     * @return void
     */
    public function test_empleado_invalido_devuelve_422_sin_crear_conversacion($caso)
    {
        // Base con DOS dueños (USER_ID fijo en el primero), cada uno con su empleado.
        $otro_dueno = $this->otro_dueno();

        $empleado_ajeno = User::create([
            'name'     => 'Empleado del otro comercio',
            'email'    => 'wsp-empleado-ajeno-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $otro_dueno->id,
        ]);

        $cuerpo = [];

        if ($caso === 'cero') {
            $cuerpo['empresa_user_id'] = 0;
        } elseif ($caso === 'inexistente') {
            $cuerpo['empresa_user_id'] = 999999999;
        } elseif ($caso === 'el_dueno') {
            $cuerpo['empresa_user_id'] = $this->comercio->id;
        } elseif ($caso === 'empleado_de_otro_dueno') {
            $cuerpo['empresa_user_id'] = $empleado_ajeno->id;
        }

        $conversaciones_antes = AiConversation::count();
        $mensajes_antes = AiMessage::count();

        if ($caso === 'ausente') {
            // Sin la clave `empresa_user_id` en el cuerpo (no sólo vacía).
            $respuesta = $this->postJson(self::RUTA_EMPLEADO, [
                'texto'               => 'Hola',
                'tipo'                => 'texto',
                'whatsapp_message_id' => 'wamid.AUSENTE' . uniqid(),
            ], $this->headers());
        } else {
            $respuesta = $this->mandar_como_empleado($cuerpo);
        }

        $respuesta->assertStatus(422);

        $this->assertSame('empleado_invalido', $respuesta->json('code'), 'Caso ' . $caso . ': el código del contrato.');

        $this->assertSame($conversaciones_antes, AiConversation::count(), 'Caso ' . $caso . ': no se crea ninguna conversación.');
        $this->assertSame($mensajes_antes, AiMessage::count(), 'Caso ' . $caso . ': no se crea ningún mensaje.');

        Queue::assertNotPushed(ResponderMensajeChatIaJob::class);
    }

    /**
     * CA6 — la ruta nueva valida la clave del admin (401) y la extensión del dueño (403), igual que
     * la ruta del dueño.
     *
     * @test
     */
    public function test_sin_clave_401_y_sin_extension_403()
    {
        // Sin el header de la clave: 401, y nada se crea.
        $this->mandar_como_empleado([], false)
            ->assertStatus(401)
            ->assertJson(['error' => 'unauthorized']);

        $this->assertSame(0, $this->conversaciones_del_comercio());

        // Con clave pero sin la extensión: 403 (la saco del dueño).
        $this->comercio->extencions()->detach();
        $this->comercio->load('extencions');

        $this->mandar_como_empleado()->assertStatus(403);

        $this->assertSame(0, $this->conversaciones_del_comercio());

        Queue::assertNotPushed(ResponderMensajeChatIaJob::class);
    }

    /**
     * CA7 — la ruta del dueño no cambia: `asistente/mensajes` sigue creando la conversación con
     * `user_id = auth_user_id = dueño` y NO acepta que un `empresa_user_id` le cambie la persona
     * (un campo suelto en la ruta vieja se ignora: el turno sigue siendo del dueño).
     *
     * COMPORTAMIENTO PREEXISTENTE: este test pasa en verde antes de implementar y tiene que seguir así.
     *
     * @test
     */
    public function test_la_ruta_del_dueno_sigue_igual()
    {
        $respuesta = $this->mandar(['texto' => 'Hola, soy el dueño'])->assertStatus(202);

        $respuesta->assertJsonStructure(['ai_conversation_id', 'ai_message_id', 'estado', 'admite_avisos']);

        $conversacion = AiConversation::find($respuesta->json('ai_conversation_id'));

        $this->assertSame((int) $this->comercio->id, (int) $conversacion->user_id);
        $this->assertSame((int) $this->comercio->id, (int) $conversacion->auth_user_id);
        $this->assertSame(AiConversation::ORIGEN_WHATSAPP, $conversacion->origen);

        Queue::assertPushed(ResponderMensajeChatIaJob::class);

        // Un `empresa_user_id` mandado a la ruta VIEJA no cambia la persona: sigue siendo el dueño.
        $con_campo = $this->mandar(['texto' => 'Otro', 'empresa_user_id' => $this->empleado->id])->assertStatus(202);

        $this->assertSame(
            (int) $this->comercio->id,
            (int) AiConversation::find($con_campo->json('ai_conversation_id'))->auth_user_id,
            'La ruta vieja siempre corre como el dueño, mande lo que mande.'
        );

        // El gate de la ruta vieja sigue igual: sin clave, 401.
        $this->mandar([], false)->assertStatus(401);
    }
}
