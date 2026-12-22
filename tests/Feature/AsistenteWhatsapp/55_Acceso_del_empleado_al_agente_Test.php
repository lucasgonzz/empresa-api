<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Http\Controllers\Helpers\asistente_ia\ConversacionesAnterioresIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\FotosDeLaConversacionIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ReferenciaALoAnteriorIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\TopeDeTokensHelper;
use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\AiTokenUsage;
use App\Models\Article;
use App\Models\BusinessHoursConfig;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\ConsolidacionDeMemoriaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * Misión agente-empleados-horario-laboral (22/12/2026) — CA1 y CA3 a CA10: el corte del turno de un empleado por
 * WhatsApp según las dos tildes de su ficha (`agent_chat_enabled` y `agent_chat_only_business_hours`).
 *
 * Todo por la ruta real del admin. El reloj está fijo: la semana del 4/1/2027 (lunes) al 10/1/2027 (domingo).
 * Semana base: lunes a viernes 08:00–13:00 y 16:00–20:00, sábado 08:00–13:00, domingo cerrado.
 *
 * Los textos del corte se comparan exactos contra §2.2 del plan. Nada sale a la red ni a la cola. PHP 7.4.
 *
 * @group asistente-whatsapp
 * @group agente-horario-laboral
 */
class Acceso_del_empleado_al_agente_Test extends AsistenteWhatsappTestCase
{
    /** Zona horaria del negocio. */
    const TZ = 'America/Argentina/Buenos_Aires';

    /** Ruta del turno de un empleado. */
    const RUTA_EMPLEADO = 'api/admin-sync/asistente/empleados/mensajes';

    /** Texto exacto de «sin habilitar». */
    const SIN_HABILITAR = 'Tu usuario no tiene habilitado hablar con el agente. Si lo necesitás, pedíselo al dueño del negocio.';

    /** Texto exacto de «fuera de horario», sin la frase de la próxima apertura. */
    const FUERA_DE_HORARIO = 'Ahora estás fuera del horario laboral, así que no puedo responderte. Escribime de nuevo cuando estés en horario laboral.';

    /** Marca (`error_mensaje`) de los dos mensajes de un turno cortado. */
    const MARCA = 'turno_cortado_por_acceso';

    /** Texto real de un contestador automático de otra empresa. */
    const CONTESTADOR = "Gracias por contactarte con Lookout Tecnología & Seguridad.\n\nNuestro horario de atención es de Lunes a Viernes de  8:00 a 18:00 hrs \n\nEn cuanto volvamos a estar disponibles, nos pondremos en contacto a la brevedad.\n\nMuchas gracias.";

    /** Lo que contesta el modelo doblado. */
    const RESPUESTA_DEL_MODELO = 'Dale, acá estoy.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->reloj('2027-01-04 10:00:00');
        $this->dar_extension();

        /* Con clave de IA cargada, para que «cero llamadas» signifique algo: el modelo está doblado. */
        config(['services.deepseek.api_key' => 'clave-de-prueba-horario-laboral']);

        Http::fake(['*' => Http::response([
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => 'end_turn',
            'content'     => [['type' => 'text', 'text' => self::RESPUESTA_DEL_MODELO]],
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ], 200)]);

        Queue::fake();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------------------- CA1

    /**
     * CA1 (nace en verde): sin tocar ninguna tilde, el empleado sigue hablando, también un domingo.
     *
     * @test
     */
    public function test_por_defecto_el_empleado_sigue_hablando()
    {
        $this->cargar_semana();

        foreach (['2027-01-04 10:00:00', '2027-01-10 11:00:00'] as $momento) {
            $this->reloj($momento);

            $this->pasa_al_modelo($this->mandar_como_empleado(), $momento);
        }

        Queue::assertPushed(ResponderMensajeChatIaJob::class, 2);
    }

    /**
     * CA1: tras migrar, un empleado que ya existía (creado sin las columnas) queda 1/0.
     *
     * @test
     */
    public function test_por_defecto_las_columnas_quedan_en_uno_y_cero()
    {
        $empleado = User::find($this->empleado->id);

        $this->assertNotNull($empleado->agent_chat_enabled, 'Falta la columna agent_chat_enabled.');
        $this->assertSame(1, (int) $empleado->agent_chat_enabled);
        $this->assertNotNull($empleado->agent_chat_only_business_hours, 'Falta la columna agent_chat_only_business_hours.');
        $this->assertSame(0, (int) $empleado->agent_chat_only_business_hours);
    }

    // ---------------------------------------------------------------------------------- CA3

    /**
     * CA3: sin habilitar contesta el texto fijo, sin job y sin llamar a la IA, dentro y fuera de horario.
     *
     * Hay una conversación vigente con título y el mensaje pide otra cosa: sin el corte, la elección del hilo
     * llamaría a la IA.
     *
     * @test
     */
    public function test_sin_habilitar_contesta_fijo_sin_ia()
    {
        $this->cargar_semana();
        $this->tildes($this->empleado, 0, 0);

        foreach (['2027-01-04 10:00:00', '2027-01-04 14:00:00'] as $momento) {
            $this->reloj($momento);
            $this->hilo_con_una_charla($this->empleado);

            $this->cortado($this->mandar_como_empleado(['texto' => 'Necesito armar un presupuesto para Tucumana']), self::SIN_HABILITAR, $momento);
        }

        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    // ---------------------------------------------------------------------------------- CA4

    /**
     * CA4: con «sólo en horario», dentro pasa y fuera se corta diciendo cuándo abre.
     *
     * @test
     */
    public function test_solo_en_horario_corta_y_dice_cuando_abre()
    {
        $this->cargar_semana();
        $this->tildes($this->empleado, 1, 1);

        $this->pasa_al_modelo($this->mandar_como_empleado(), 'lunes 10:00');
        Queue::assertPushed(ResponderMensajeChatIaJob::class, 1);

        $casos = [
            '2027-01-04 14:00:00' => ' El negocio abre hoy a las 16:00.',
            '2027-01-04 20:00:00' => ' El negocio abre mañana a las 08:00.',
            '2027-01-09 15:00:00' => ' El negocio abre el lunes a las 08:00.',
        ];

        foreach ($casos as $momento => $apertura) {
            $this->reloj($momento);
            Queue::fake();
            $this->hilo_con_una_charla($this->empleado);

            $this->cortado(
                $this->mandar_como_empleado(['texto' => 'Necesito armar un presupuesto para Tucumana']),
                self::FUERA_DE_HORARIO . $apertura,
                $momento
            );

            Queue::assertNothingPushed();
        }

        Http::assertNothingSent();
    }

    // ---------------------------------------------------------------------------------- CA5

    /**
     * CA5 (§12, E2): sin horario o con `configurado: false` no se bloquea; con horarios cargados, un día sin
     * configurar cuenta como cerrado para el empleado y se saltea al anunciar la próxima apertura.
     *
     * @test
     */
    public function test_sin_dato_no_bloquea()
    {
        $this->tildes($this->empleado, 1, 1);
        $this->reloj('2027-01-04 14:00:00');

        /* Sin fila de horarios. */
        $this->pasa_al_modelo($this->mandar_como_empleado(), 'sin horario cargado');

        /* `configurado: false`. */
        $this->cargar_semana([], false);
        $this->pasa_al_modelo($this->mandar_como_empleado(), 'configurado false');

        Queue::assertPushed(ResponderMensajeChatIaJob::class, 2);
        Queue::fake();

        /* El lunes sin configurar, con el resto de la semana cargado: es cerrado. */
        $this->cargar_semana([1 => null]);
        $this->cortado($this->mandar_como_empleado(), self::FUERA_DE_HORARIO . ' El negocio abre mañana a las 08:00.', 'lunes sin configurar');

        /* El martes sin configurar: el lunes a las 20:00 se saltea hasta el miércoles. */
        $this->cargar_semana([2 => null]);
        $this->reloj('2027-01-04 20:00:00');
        $this->cortado($this->mandar_como_empleado(), self::FUERA_DE_HORARIO . ' El negocio abre el miércoles a las 08:00.', 'martes sin configurar');

        /* Sólo lunes a viernes cargados, la carga natural. */
        $this->cargar_semana([0 => null, 6 => null]);

        $this->reloj('2027-01-10 23:00:00');
        $this->cortado($this->mandar_como_empleado(), self::FUERA_DE_HORARIO . ' El negocio abre mañana a las 08:00.', 'domingo 23:00');

        $this->reloj('2027-01-09 10:00:00');
        $this->cortado($this->mandar_como_empleado(), self::FUERA_DE_HORARIO . ' El negocio abre el lunes a las 08:00.', 'sábado');

        Queue::assertNothingPushed();
    }

    // ---------------------------------------------------------------------------------- CA6

    /**
     * CA6: el dueño no se corta nunca, ni con las columnas en 0/1; un empleado con `admin_access` sí.
     *
     * @test
     */
    public function test_el_dueno_nunca_y_el_administrador_si()
    {
        $this->cargar_semana();
        $this->reloj('2027-01-04 14:00:00');
        $this->tildes($this->comercio, 0, 1);

        $this->pasa_al_modelo($this->mandar(['whatsapp_message_id' => 'wamid.hl.dueno.' . uniqid()]), 'dueño');
        Queue::assertPushed(ResponderMensajeChatIaJob::class, 1);

        $this->empleado->forceFill(['admin_access' => 1])->save();
        $this->tildes($this->empleado, 1, 1);
        Queue::fake();

        $this->cortado($this->mandar_como_empleado(), self::FUERA_DE_HORARIO . ' El negocio abre hoy a las 16:00.', 'admin_access');

        Queue::assertNothingPushed();
    }

    // ---------------------------------------------------------------------------------- CA7

    /**
     * CA7: el reintento del mismo wamid devuelve la primera respuesta aunque el horario haya cambiado; foto y audio
     * sin transcribir fuera de hora dan el texto de fuera de horario, también con el tope superado; y un turno
     * aceptado en horario se contesta aunque el negocio cierre mientras se procesa.
     *
     * @test
     */
    public function test_reintento_fotos_audio_tope_y_turno_en_curso()
    {
        $this->cargar_semana();
        $this->tildes($this->empleado, 1, 1);

        $aviso = self::FUERA_DE_HORARIO . ' El negocio abre hoy a las 16:00.';
        $wamid = 'wamid.hl.reintento.' . uniqid();

        $this->reloj('2027-01-04 14:00:00');
        $primero = $this->mandar_como_empleado(['whatsapp_message_id' => $wamid]);
        $this->cortado($primero, $aviso, 'primer envío');

        $this->reloj('2027-01-04 16:30:00');
        $reintento = $this->mandar_como_empleado(['whatsapp_message_id' => $wamid])->assertStatus(202);

        $this->assertSame((int) $primero->json('ai_message_id'), (int) $reintento->json('ai_message_id'));
        $this->assertSame(2, AiMessage::withoutGlobalScopes()->where('whatsapp_message_id', $wamid)->count(), 'Un solo turno (user y assistant).');

        /* Foto y audio sin transcribir fuera de hora. */
        $this->reloj('2027-01-04 14:00:00');
        $this->cortado(
            $this->mandar_como_empleado(['texto' => '', 'tipo' => 'imagen', 'imagenes' => [UploadedFile::fake()->image('foto.jpg', 400, 400)]]),
            $aviso,
            'foto'
        );
        $this->cortado($this->mandar_como_empleado(['texto' => '', 'tipo' => 'audio']), $aviso, 'audio sin transcribir');

        /* Con el tope superado gana el aviso de horario. */
        $this->superar_el_tope($this->comercio);
        $this->cortado($this->mandar_como_empleado(), $aviso, 'tope superado');

        Queue::assertNothingPushed();
        Http::assertNothingSent();

        /* Aceptado a las 12:59, contestado a las 13:01. */
        $this->comercio->forceFill(['plan_ia_tope_tokens_mensual' => null])->save();
        $this->reloj('2027-01-04 12:59:00');

        $en_curso = $this->mandar_como_empleado(['texto' => 'hola']);
        $this->pasa_al_modelo($en_curso, '12:59');

        $this->reloj('2027-01-04 13:01:00');
        (new ResponderMensajeChatIaJob((int) $en_curso->json('ai_message_id')))->handle();

        $assistant = AiMessage::find($en_curso->json('ai_message_id'));

        $this->assertSame('listo', (string) $assistant->estado);
        $this->assertSame(self::RESPUESTA_DEL_MODELO, (string) $assistant->contenido);
    }

    // ---------------------------------------------------------------------------------- CA8

    /**
     * CA8: un «sí» a una tarjeta propuesta, fuera de hora, no confirma nada (ni con el tope superado, que es el
     * camino que hoy ejecuta el «sí» sin IA).
     *
     * @test
     */
    public function test_un_si_fuera_de_hora_no_confirma()
    {
        /* La ferretería de pruebas como dueña: un comercio vacío no puede dar de alta un artículo. */
        $this->comercio = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
        $this->comercio->forceFill(['agente_confianza' => 'cauteloso'])->save();
        config(['app.USER_ID' => $this->comercio->id]);
        $this->dar_extension();

        $this->empleado = User::create([
            'name'         => 'Encargado horario',
            'email'        => 'hl-encargado-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
            'owner_id'     => $this->comercio->id,
            'admin_access' => 1,
        ]);

        $this->cargar_semana();
        $this->tildes($this->empleado, 1, 1);
        $this->reloj('2027-01-04 13:58:00');

        $conversation = $this->hilo_con_una_charla($this->empleado);
        $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Dame de alta la Manguera HL a 3500']);
        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente', ['acciones_habilitadas' => true]);

        $resultado = HerramientasDeCarga::ejecutar('proponer_alta', ['entidad' => 'article', 'datos' => ['name' => 'Manguera HL', 'price' => 3500]], $conversation, $assistant);
        $this->assertFalse($resultado['is_error'], $resultado['content']);

        $assistant->forceFill(['estado' => 'listo', 'contenido' => 'Armé el alta. ¿La confirmo?'])->save();

        $this->reloj('2027-01-04 14:00:00');
        $this->superar_el_tope($this->comercio);

        $this->cortado($this->mandar_como_empleado(['texto' => 'Si']), self::FUERA_DE_HORARIO . ' El negocio abre hoy a las 16:00.', 'si');

        $tarjeta = AiMessageAction::where('ai_conversation_id', $conversation->id)->firstOrFail();

        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tarjeta->estado_guardado());
        $this->assertSame(0, Article::where('user_id', $this->comercio->id)->where('name', 'Manguera HL')->count());
        Queue::assertNothingPushed();
    }

    // ---------------------------------------------------------------------------------- CA9

    /**
     * CA9: a un contestador automático fuera de hora no se le contesta: 409 y el admin no manda nada.
     *
     * @test
     */
    public function test_no_le_contesta_a_un_contestador()
    {
        $this->cargar_semana();
        $this->tildes($this->empleado, 1, 1);
        $this->reloj('2027-01-04 14:00:00');

        $wamid = 'wamid.hl.contestador.' . uniqid();
        $mensaje = ['texto' => self::CONTESTADOR, 'whatsapp_message_id' => $wamid];

        $primero = $this->mandar_como_empleado($mensaje)
            ->assertStatus(409)
            ->assertJson(['code' => 'conversacion_solo_sistema']);

        $this->assertNull($primero->json('contenido'));
        $this->mandar_como_empleado($mensaje)->assertStatus(409);

        $assistant = AiMessage::withoutGlobalScopes()->where('whatsapp_message_id', $wamid)->where('rol', 'assistant')->firstOrFail();

        $this->getJson('api/admin-sync/asistente/mensajes/' . $assistant->id, $this->headers())
            ->assertStatus(200)
            ->assertExactJson(['estado' => 'solo_sistema', 'contenido' => null, 'adjuntos' => []]);

        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    // ---------------------------------------------------------------------------------- CA10

    /**
     * CA10: en el turno siguiente, ya en horario, al modelo no le llegan ni el pedido cortado ni el aviso, y sí el
     * resto del hilo. En la base los dos quedan con la marca.
     *
     * @test
     */
    public function test_lo_cortado_no_viaja_al_modelo()
    {
        $this->cargar_semana();
        $this->tildes($this->empleado, 1, 1);
        $this->reloj('2027-01-04 14:00:00');

        $conversation = $this->hilo_con_una_charla($this->empleado);
        $wamid = 'wamid.hl.historial.' . uniqid();

        $this->cortado(
            $this->mandar_como_empleado(['texto' => 'Anotá un gasto de 5000 de flete', 'whatsapp_message_id' => $wamid]),
            self::FUERA_DE_HORARIO . ' El negocio abre hoy a las 16:00.',
            'pedido cortado'
        );

        $this->assertSame(
            [self::MARCA, self::MARCA],
            AiMessage::withoutGlobalScopes()->where('whatsapp_message_id', $wamid)->orderBy('id')->pluck('error_mensaje')->all()
        );

        $this->reloj('2027-01-04 16:30:00');
        $siguiente = $this->mandar_como_empleado(['texto' => 'Hola de nuevo']);
        $this->pasa_al_modelo($siguiente, '16:30');

        $this->assertSame((int) $conversation->id, (int) $siguiente->json('ai_conversation_id'));

        $payload = json_encode(
            (new AsistenteIaService())->build_messages_payload($conversation->fresh(), $siguiente->json('ai_message_id')),
            JSON_UNESCAPED_UNICODE
        );

        $this->assertNotFalse(strpos($payload, 'martillo'), 'El resto del hilo sigue viajando.');
        $this->assertNotFalse(strpos($payload, 'Hola de nuevo'));
        $this->assertFalse(strpos($payload, 'flete'), 'El pedido hecho fuera de hora no viaja al modelo.');
        $this->assertFalse(strpos($payload, 'fuera del horario'), 'El aviso tampoco viaja al modelo.');
    }

    // ---------------------------------------------------------------------------------- CA21

    /**
     * CA21: una foto mandada fuera de horario no viaja después, ni en el mismo hilo ni como «última tanda».
     *
     * @test
     */
    public function test_la_foto_cortada_no_viaja_despues()
    {
        $this->cargar_semana();
        $this->tildes($this->empleado, 1, 1);
        $this->reloj('2027-01-04 15:50:00');

        $conversation = $this->hilo_con_una_charla($this->empleado);

        $cortado = $this->mandar_como_empleado([
            'texto'    => '',
            'tipo'     => 'imagen',
            'imagenes' => [UploadedFile::fake()->image('factura.jpg', 400, 400)],
        ]);
        $this->cortado($cortado, self::FUERA_DE_HORARIO . ' El negocio abre hoy a las 16:00.', 'foto');

        $this->reloj('2027-01-04 16:05:00');
        $siguiente = $this->mandar_como_empleado(['texto' => 'Hola']);
        $this->pasa_al_modelo($siguiente, '16:05');
        $this->assertSame((int) $conversation->id, (int) $siguiente->json('ai_conversation_id'));

        $this->assertSame(
            [],
            FotosDeLaConversacionIaHelper::tanda_de($conversation->id, $this->comercio->id, $siguiente->json('ai_message_id')),
            'La foto cortada no es la última tanda.'
        );

        $payload = json_encode(
            (new AsistenteIaService())->build_messages_payload($conversation->fresh(), $siguiente->json('ai_message_id')),
            JSON_UNESCAPED_UNICODE
        );

        $this->assertFalse(strpos($payload, '"type":"image"'), 'No viaja ningún bloque de imagen.');
    }

    /**
     * CA21: un hilo nuevo, a minutos de un turno cortado, no lo lleva en el prompt de sistema.
     *
     * @test
     */
    public function test_lo_cortado_no_pasa_a_un_hilo_nuevo()
    {
        $this->cargar_semana();
        $this->tildes($this->empleado, 1, 1);
        $this->reloj('2027-01-04 15:55:00');

        $this->hilo_con_una_charla($this->empleado);
        $this->cortado(
            $this->mandar_como_empleado(['texto' => 'Anotá un gasto de 5000 de flete']),
            self::FUERA_DE_HORARIO . ' El negocio abre hoy a las 16:00.',
            'pedido cortado'
        );

        $this->reloj('2027-01-04 16:05:00');

        $nueva = AiConversation::create([
            'user_id'         => $this->comercio->id,
            'auth_user_id'    => $this->empleado->id,
            'origen'          => AiConversation::ORIGEN_WHATSAPP,
            'last_message_at' => now(),
        ]);
        $this->mensaje($nueva, 'user', 'listo', ['contenido' => 'Seguimos']);

        $prompt = ConversacionesAnterioresIaHelper::bloque_para_prompt($nueva->fresh(), true);

        $this->assertNotFalse(strpos($prompt, 'martillo'), 'Fixture: el hilo anterior está en el prompt.');
        $this->assertFalse(strpos($prompt, 'flete'), 'El pedido cortado no está.');
        $this->assertFalse(strpos($prompt, 'fuera del horario'), 'El aviso tampoco.');
    }

    /**
     * CA21: «esos» sigue apuntando al último mensaje real del agente, no al aviso de fuera de horario.
     *
     * @test
     */
    public function test_la_nota_de_esos_saltea_lo_cortado()
    {
        $this->cargar_semana();
        $this->tildes($this->empleado, 1, 1);
        $this->reloj('2027-01-04 15:55:00');

        Article::create(['user_id' => $this->comercio->id, 'name' => 'Amoladora Horario Laboral', 'status' => 'active']);

        $conversation = $this->hilo_con_una_charla($this->empleado);
        $this->mensaje($conversation, 'user', 'listo', ['contenido' => '¿Qué quedó sin stock?']);
        $this->mensaje($conversation, 'assistant', 'listo', ['contenido' => 'Sin stock: Amoladora Horario Laboral.']);

        $this->cortado(
            $this->mandar_como_empleado(['texto' => 'Anotá un gasto de flete', 'ai_conversation_id' => $conversation->id]),
            self::FUERA_DE_HORARIO . ' El negocio abre hoy a las 16:00.',
            'pedido cortado'
        );

        $this->reloj('2027-01-04 16:05:00');
        $this->mensaje($conversation, 'user', 'listo', ['contenido' => 'Poné esos en stock 0']);
        $assistant = $this->mensaje($conversation, 'assistant', 'pendiente');

        $this->assertStringContainsString(
            'Amoladora Horario Laboral',
            (string) ReferenciaALoAnteriorIaHelper::nota($conversation->fresh(), $assistant)
        );
    }

    /**
     * CA21: el repaso nocturno de la memoria no recibe lo que un administrador pidió fuera de horario.
     *
     * @test
     */
    public function test_la_memoria_nocturna_no_recibe_lo_cortado()
    {
        $this->cargar_semana();
        $this->empleado->forceFill(['admin_access' => 1])->save();
        $this->tildes($this->empleado, 1, 1);
        $this->reloj('2027-01-04 14:00:00');

        $this->hilo_con_una_charla($this->empleado);
        $this->cortado(
            $this->mandar_como_empleado(['texto' => 'Anotá un gasto de 5000 de flete']),
            self::FUERA_DE_HORARIO . ' El negocio abre hoy a las 16:00.',
            'pedido cortado'
        );

        $this->reloj('2027-01-05 03:00:00');
        app(ConsolidacionDeMemoriaService::class)->repasar($this->comercio->fresh(), '2027-01-04');

        $enviado = '';

        foreach (Http::recorded() as $par) {
            $enviado .= json_encode($par[0]->data(), JSON_UNESCAPED_UNICODE);
        }

        $this->assertNotFalse(strpos($enviado, 'martillo'), 'Fixture: el repaso mandó el hilo.');
        $this->assertFalse(strpos($enviado, 'flete'));
        $this->assertFalse(strpos($enviado, 'fuera del horario'));
    }

    // ---------------------------------------------------------------------------------- CA22

    /**
     * CA22 (nace en verde: es la guarda de E1): lo cortado se sigue viendo en el chat con su foto, lo encuentra el
     * polling y el reintento, y se borra con la conversación.
     *
     * @test
     */
    public function test_lo_cortado_se_sigue_viendo_y_se_borra()
    {
        $this->cargar_semana();
        $this->empleado->forceFill(['admin_access' => 1])->save();
        $this->tildes($this->empleado, 1, 1);
        $this->reloj('2027-01-04 14:00:00');

        $aviso = self::FUERA_DE_HORARIO . ' El negocio abre hoy a las 16:00.';
        $conversation = $this->hilo_con_una_charla($this->empleado);
        $wamid = 'wamid.hl.visible.' . uniqid();
        $datos = [
            'texto'               => 'Mirá esta factura de flete',
            'tipo'                => 'imagen',
            'imagenes'            => [UploadedFile::fake()->image('factura.jpg', 400, 400)],
            'whatsapp_message_id' => $wamid,
        ];

        /* cortado() ya mira el polling del admin por id. */
        $primero = $this->mandar_como_empleado($datos);
        $this->cortado($primero, $aviso, 'foto');

        $reintento = $this->mandar_como_empleado($datos)->assertStatus(202);
        $this->assertSame((int) $primero->json('ai_message_id'), (int) $reintento->json('ai_message_id'));

        $this->actingAs($this->empleado, 'web');
        $ruta = 'api/ai-conversations/' . $conversation->id;

        $mensajes = collect($this->getJson($ruta . '/messages')->assertStatus(200)->json('models.data'));
        $pedido = $mensajes->firstWhere('contenido', 'Mirá esta factura de flete');

        $this->assertNotNull($pedido, 'El pedido cortado está en el listado.');
        $this->assertNotNull($mensajes->firstWhere('contenido', $aviso), 'El aviso también.');
        $this->assertCount(1, $pedido['imagenes'], 'Con su foto.');

        $this->getJson($ruta . '/messages/' . $pedido['id'])->assertStatus(200);
        /* El endpoint de la foto lee storage_path() y no el disco doblado: se deja el archivo ahí y se borra. */
        $ruta_del_disco = DB::table('ai_message_imagenes')->where('ai_message_id', $pedido['id'])->value('path');
        $archivo = storage_path('app/' . $ruta_del_disco);
        @mkdir(dirname($archivo), 0775, true);
        file_put_contents($archivo, Storage::disk('local')->get($ruta_del_disco));

        try {
            $this->get('api/ai-mensajes/' . $pedido['id'] . '/imagen/1')->assertStatus(200);
        } finally {
            unlink($archivo);
            @rmdir(dirname($archivo));
        }

        $this->deleteJson($ruta)->assertStatus(200);
        $this->assertSame(0, DB::table('ai_messages')->where('ai_conversation_id', $conversation->id)->count());
    }

    // ---------------------------------------------------------------------------------- notas de la revisión 2

    /**
     * Un contestador automático que además cayó fuera de horario tampoco existe para el agente: conserva la marca del
     * corte y el admin sigue sin mandar nada.
     *
     * @test
     */
    public function test_el_contestador_cortado_no_vuelve_al_agente()
    {
        $this->cargar_semana();
        $this->tildes($this->empleado, 1, 1);
        $this->reloj('2027-01-04 14:00:00');

        $conversation = $this->hilo_con_una_charla($this->empleado);
        $wamid = 'wamid.hl.contestador.oculto.' . uniqid();
        $mensaje = ['texto' => self::CONTESTADOR, 'whatsapp_message_id' => $wamid, 'ai_conversation_id' => $conversation->id];

        $this->mandar_como_empleado($mensaje)->assertStatus(409);
        $this->mandar_como_empleado($mensaje)->assertStatus(409);

        $filas = DB::table('ai_messages')->where('whatsapp_message_id', $wamid)->orderBy('id')->get();

        $this->assertSame([self::MARCA, self::MARCA], $filas->pluck('error_mensaje')->all(), 'Los dos conservan la marca del corte.');

        $this->getJson('api/admin-sync/asistente/mensajes/' . $filas->last()->id, $this->headers())
            ->assertStatus(200)
            ->assertExactJson(['estado' => 'solo_sistema', 'contenido' => null, 'adjuntos' => []]);

        $this->reloj('2027-01-04 16:30:00');
        $siguiente = $this->mandar_como_empleado(['texto' => 'Hola de nuevo', 'ai_conversation_id' => $conversation->id]);
        $this->pasa_al_modelo($siguiente, '16:30');

        $payload = json_encode(
            (new AsistenteIaService())->build_messages_payload($conversation->fresh(), $siguiente->json('ai_message_id')),
            JSON_UNESCAPED_UNICODE
        );

        $this->assertNotFalse(strpos($payload, 'martillo'), 'El resto del hilo sigue viajando.');
        $this->assertFalse(strpos($payload, 'No se contestó'), 'La nota del contestador cortado no viaja.');
    }

    /**
     * «Terminó hace N minutos» y su ventana salen del último mensaje que el agente ve: un turno cortado no rejuvenece
     * la conversación.
     *
     * @test
     */
    public function test_un_corte_no_rejuvenece_la_conversacion_anterior()
    {
        $this->cargar_semana();
        $this->tildes($this->empleado, 1, 1);

        /* Último mensaje real a las 15:00; el corte es a las 15:55 y la charla nueva a las 16:05. */
        $this->assertStringNotContainsString('terminó hace', $this->prompt_tras_un_corte('2027-01-04 15:00:00'));

        /* Último mensaje real a las 15:52: son 13 minutos reales, no 10 desde el corte. */
        AiConversation::where('auth_user_id', $this->empleado->id)->delete();

        $this->assertStringContainsString('terminó hace 13 minuto', $this->prompt_tras_un_corte('2027-01-04 15:52:00'));
    }

    /**
     * Arma un hilo con charla real en `$ultimo_real`, le manda un turno cortado a las 15:55 y devuelve el bloque de
     * conversaciones anteriores de una charla abierta a las 16:05.
     *
     * @param  string  $ultimo_real  'Y-m-d H:i:s'
     * @return string
     */
    protected function prompt_tras_un_corte($ultimo_real)
    {
        $this->reloj($ultimo_real);
        $anterior = $this->hilo_con_una_charla($this->empleado);

        $this->reloj('2027-01-04 15:55:00');
        $cortado = $this->mandar_como_empleado(['texto' => 'Anotá un gasto de flete', 'ai_conversation_id' => $anterior->id]);
        $this->cortado($cortado, self::FUERA_DE_HORARIO . ' El negocio abre hoy a las 16:00.', 'pedido cortado');
        $this->assertSame((int) $anterior->id, (int) $cortado->json('ai_conversation_id'));

        $this->reloj('2027-01-04 16:05:00');
        $nueva = AiConversation::create([
            'user_id'         => $this->comercio->id,
            'auth_user_id'    => $this->empleado->id,
            'origen'          => AiConversation::ORIGEN_WHATSAPP,
            'last_message_at' => now(),
        ]);
        $this->mensaje($nueva, 'user', 'listo', ['contenido' => 'Seguimos']);

        return ConversacionesAnterioresIaHelper::bloque_para_prompt($nueva->fresh(), true);
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * Fija el reloj en un momento de la zona del negocio.
     *
     * @param  string  $momento  'Y-m-d H:i:s'
     * @return void
     */
    protected function reloj($momento)
    {
        Carbon::setTestNow(Carbon::parse($momento, self::TZ));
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
     * Guarda (o pisa) la semana base del comercio.
     *
     * @param  array  $sin_configurar  Las claves (0 = domingo) son los días que quedan sin configurar.
     * @param  bool  $configurado
     * @return void
     */
    protected function cargar_semana(array $sin_configurar = [], $configurado = true)
    {
        $nombres = ['domingo', 'lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado'];
        $labels = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
        $partido = [['desde' => '08:00', 'hasta' => '13:00'], ['desde' => '16:00', 'hasta' => '20:00']];
        $semana = [];

        for ($dow = 0; $dow < 7; $dow++) {
            $rangos = $dow === 0 ? [] : ($dow === 6 ? [$partido[0]] : $partido);
            $abierto = count($rangos) > 0;

            if (array_key_exists($dow, $sin_configurar)) {
                $rangos = [];
                $abierto = null;
            }

            $semana[] = [
                'dia_semana' => $dow,
                'dia'        => $nombres[$dow],
                'dia_label'  => $labels[$dow],
                'abierto'    => $abierto,
                'estado'     => $abierto === null ? 'sin_configurar' : ($abierto ? 'con_horario' : 'cerrado'),
                'origen'     => $abierto === null ? 'sin_configurar' : 'dia_propio',
                'rangos'     => $rangos,
                'cierre'     => count($rangos) ? $rangos[count($rangos) - 1]['hasta'] : null,
            ];
        }

        BusinessHoursConfig::updateOrCreate(['user_id' => $this->comercio->id], [
            'timezone'    => self::TZ,
            'configurado' => $configurado,
            'semana'      => $configurado ? $semana : [],
            'dias_crudos' => [],
        ]);
    }

    /**
     * POST del mensaje de un empleado, como lo manda el admin.
     *
     * @param  array  $datos
     * @return \Illuminate\Testing\TestResponse
     */
    protected function mandar_como_empleado(array $datos = [])
    {
        return $this->postJson(self::RUTA_EMPLEADO, array_merge([
            'texto'               => 'Hola, ¿qué precio tiene el martillo?',
            'tipo'                => 'texto',
            'empresa_user_id'     => $this->empleado->id,
            'whatsapp_message_id' => 'wamid.hl.' . uniqid(),
        ], $datos), $this->headers());
    }

    /**
     * Una conversación vigente de la persona, con título y un turno ya contestado.
     *
     * @param  \App\Models\User  $persona
     * @return \App\Models\AiConversation
     */
    protected function hilo_con_una_charla(User $persona)
    {
        $conversation = AiConversation::create([
            'user_id'         => $this->comercio->id,
            'auth_user_id'    => $persona->id,
            'origen'          => AiConversation::ORIGEN_WHATSAPP,
            'titulo'          => 'Precio del martillo',
            'last_message_at' => now(),
        ]);

        $this->mensaje($conversation, 'user', 'listo', ['contenido' => '¿Cuánto sale el martillo?']);
        $this->mensaje($conversation, 'assistant', 'listo', ['contenido' => 'El martillo vale $ 100.']);

        return $conversation;
    }

    /**
     * El turno entró como siempre: 202 'pendiente'.
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @param  string  $caso
     * @return void
     */
    protected function pasa_al_modelo($respuesta, $caso)
    {
        $respuesta->assertStatus(202);

        $this->assertSame('pendiente', $respuesta->json('estado'), $caso);
    }

    /**
     * El turno se cortó: 202 'listo', el texto exacto en la base y en el polling del admin.
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @param  string  $texto
     * @param  string  $caso
     * @return void
     */
    protected function cortado($respuesta, $texto, $caso)
    {
        $respuesta->assertStatus(202);

        $this->assertSame('listo', $respuesta->json('estado'), $caso);
        $this->assertSame($texto, (string) AiMessage::withoutGlobalScopes()->find($respuesta->json('ai_message_id'))->contenido, $caso);

        $polling = $this->getJson('api/admin-sync/asistente/mensajes/' . $respuesta->json('ai_message_id'), $this->headers())
            ->assertStatus(200);

        $this->assertSame($texto, $polling->json('contenido'), $caso);
    }

    /**
     * Deja superado el tope mensual de tokens del comercio.
     *
     * @param  \App\Models\User  $duenio
     * @return void
     */
    protected function superar_el_tope(User $duenio)
    {
        $duenio->forceFill(['plan_ia_tope_tokens_mensual' => 1000])->save();

        AiTokenUsage::create([
            'user_id'                     => $duenio->id,
            'auth_user_id'                => $duenio->id,
            'proceso'                     => TopeDeTokensHelper::PROCESO_CHAT,
            'proveedor'                   => 'deepseek',
            'modelo'                      => 'deepseek-flash',
            'input_tokens'                => 5000,
            'output_tokens'               => 100,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
            'created_at'                  => Carbon::now(),
            'updated_at'                  => Carbon::now(),
        ]);

        $this->assertTrue(TopeDeTokensHelper::estado(User::find($duenio->id))['supero'], 'Fixture: el tope tiene que estar superado.');
    }
}
