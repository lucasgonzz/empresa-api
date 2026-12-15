<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappChatHelper;
use App\Models\User;
use App\Models\WhatsappChat;
use App\Models\WhatsappErrorEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión errores-whatsapp-resumen — los ENDPOINTS del grupo «Errores» del Resumen de WhatsApp y su retención.
 *
 * Qué protege (PLAN §2.1 y §2.3, CA13, CA14, CA15):
 *  - `GET api/whatsapp-chats/resumen` suma `errores_disponible`, `errores_sin_ver` y `errores_por_tipo` (sólo tipos con
 *    pendientes, en el orden fijo, sólo del dueño autenticado) SIN tocar los cinco campos de siempre.
 *  - `GET api/whatsapp-errors?type=…`, `PUT api/whatsapp-errors/seen` y `PUT api/whatsapp-errors/resolve`: lista por
 *    tipo, marcar visto, resolver; nunca tocan filas de otro dueño; sin selección es 422 `sin_seleccion`; sin la
 *    extensión `agentes_ia` es 403 (mismo gate que el resumen).
 *  - `php artisan whatsapp:purgar-errores`: borra los resueltos de hace más de 60 días y conserva el resto; está en el
 *    schedule diario a las 04:50 para un dueño con `agentes_ia`.
 *
 * 🔴 PHP 7.4: sin `?->`, `match`, `str_contains`, argumentos nombrados.
 */
class Errores_endpoints_y_retencion_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Orden fijo de los tipos (es el orden de las tarjetas del Resumen). */
    const TIPOS_EN_ORDEN = [
        'mensaje_no_guardado',
        'envio_fallido',
        'entrega_fallida',
        'agente_fallo',
        'adjunto_no_descargado',
        'conexion_webhook',
    ];

    /** @var User Dueño del comercio de prueba. */
    protected $comercio;

    /** @var User Empleado del comercio (el que usa la pantalla). */
    protected $empleado;

    /** @var User Otro dueño, para probar que no se mezclan. */
    protected $otro_comercio;

    protected function setUp(): void
    {
        parent::setUp();

        // WhatsappChatUpdated es ShouldBroadcastNow: sin esto los tests pegan en Pusher de verdad.
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio errores endpoints',
            'company_name' => 'Ferreteria errores endpoints',
            'email'        => 'errores-endpoints-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->empleado = User::create([
            'name'     => 'Empleado errores endpoints',
            'email'    => 'errores-endpoints-empleado-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->comercio->id,
        ]);

        $this->otro_comercio = User::create([
            'name'         => 'Otro comercio errores endpoints',
            'company_name' => 'Otra ferreteria errores endpoints',
            'email'        => 'errores-endpoints-otro-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->otorgar_agentes_ia($this->comercio);
        $this->otorgar_agentes_ia($this->otro_comercio);
    }

    // ───────────────────────────────── helpers ─────────────────────────────────

    /**
     * Crea una fila de error directamente (sin pasar por el helper de registro) con los valores que pida el test.
     *
     * @param  array  $pisar  Columnas a fijar. Por defecto: del comercio de prueba, `envio_fallido`, sin ver ni resolver.
     * @return WhatsappErrorEvent
     */
    protected function error(array $pisar = [])
    {
        return WhatsappErrorEvent::create(array_merge([
            'user_id'           => $this->comercio->id,
            'type'              => 'envio_fallido',
            'message'           => 'Kapso rechazó el envío',
            'phone'             => '5493416017501',
            'occurrences'       => 1,
            'first_occurred_at' => now(),
            'last_occurred_at'  => now(),
        ], $pisar));
    }

    /**
     * Entra como el empleado del comercio (la pantalla la usa el equipo, no sólo el dueño).
     *
     * @return void
     */
    protected function entrar()
    {
        $this->actingAs($this->empleado, 'web');
    }

    /**
     * El resumen que ve la pantalla.
     *
     * @return array
     */
    protected function resumen()
    {
        $respuesta = $this->getJson('api/whatsapp-chats/resumen');
        $respuesta->assertStatus(200);

        return $respuesta->json();
    }

    // ───────────────────────── CA13: el resumen ─────────────────────────

    /**
     * 🔴 CA13. El resumen trae los errores del dueño autenticado: sólo los tipos con pendientes, en el orden fijo, con
     * `sin_ver` (no vistos ni resueltos) y `sin_resolver` (no resueltos). Los resueltos no cuentan y lo de otro dueño no
     * suma.
     *
     * @group whatsapp
     * @test
     */
    public function el_resumen_trae_los_errores_del_dueno()
    {
        // Dos de «no guardados» (uno sin ver, uno ya visto), uno de envío sin ver y uno de entrega ya resuelto.
        $this->error(['type' => 'envio_fallido', 'phone' => '5493416017501']);
        $this->error(['type' => 'mensaje_no_guardado', 'phone' => '5493416017502']);
        $this->error(['type' => 'mensaje_no_guardado', 'phone' => '5493416017503', 'seen_at' => now()]);
        $this->error(['type' => 'entrega_fallida', 'phone' => '5493416017504', 'seen_at' => now(), 'resolved_at' => now()]);
        // Otro dueño con dos errores: no pueden aparecer.
        $this->error(['user_id' => $this->otro_comercio->id, 'type' => 'agente_fallo', 'phone' => '5493416017505']);
        $this->error(['user_id' => $this->otro_comercio->id, 'type' => 'envio_fallido', 'phone' => '5493416017506']);

        $this->entrar();
        $resumen = $this->resumen();

        $this->assertTrue($resumen['errores_disponible']);
        $this->assertSame(2, $resumen['errores_sin_ver'], 'Sin ver: el de envío y el «no guardado» sin ver.');

        $por_tipo = $resumen['errores_por_tipo'];
        $this->assertSame(['mensaje_no_guardado', 'envio_fallido'], array_column($por_tipo, 'type'), 'Orden fijo y sólo los tipos con pendientes.');

        $this->assertSame('Mensajes que no se guardaron', $por_tipo[0]['label']);
        $this->assertSame(1, $por_tipo[0]['sin_ver']);
        $this->assertSame(2, $por_tipo[0]['sin_resolver']);

        $this->assertSame('Mensajes que no se pudieron enviar', $por_tipo[1]['label']);
        $this->assertSame(1, $por_tipo[1]['sin_ver']);
        $this->assertSame(1, $por_tipo[1]['sin_resolver']);
    }

    /**
     * 🔴 CA13. Un comercio SIN ningún chat igual cuenta sus errores de conexión: un webhook caído o con la firma mal
     * puesta es justo lo que deja al comercio sin chats.
     *
     * @group whatsapp
     * @test
     */
    public function sin_chats_cuenta_conexion()
    {
        $this->assertSame(0, WhatsappChat::where('user_id', $this->comercio->id)->count());

        $this->error(['type' => 'conexion_webhook', 'phone' => null, 'message' => 'Llegó un aviso de WhatsApp con firma inválida']);

        $this->entrar();
        $resumen = $this->resumen();

        $this->assertTrue($resumen['errores_disponible']);
        $this->assertSame(1, $resumen['errores_sin_ver']);
        $this->assertCount(1, $resumen['errores_por_tipo']);
        $this->assertSame('conexion_webhook', $resumen['errores_por_tipo'][0]['type']);
        $this->assertSame('Problemas de conexión con WhatsApp', $resumen['errores_por_tipo'][0]['label']);
        $this->assertSame(0, $resumen['mensajes_por_aprobar'], 'Los campos de siempre siguen ahí, en cero.');
    }

    /**
     * 🔴 CA13. Los cinco campos de siempre conservan su significado y valor, con o sin errores. Sin errores:
     * `errores_disponible` es true, `errores_sin_ver` es 0 y `errores_por_tipo` es `[]`.
     *
     * @group whatsapp
     * @test
     */
    public function los_campos_de_siempre_no_cambian()
    {
        // Un chat con una respuesta del agente esperando aprobación.
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '5493416017510',
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);
        WhatsappChatHelper::store_pending_ai_message($chat, 'Sí, tenemos tornillos.');

        $this->entrar();

        // Sin errores.
        $sin_errores = $this->resumen();
        $this->assertSame(1, $sin_errores['mensajes_por_aprobar']);
        $this->assertSame(1, $sin_errores['chats_esperando_aprobacion']);
        $this->assertSame(0, $sin_errores['chats_con_seguimiento']);
        $this->assertSame(0, $sin_errores['pedidos_para_confirmar']);
        $this->assertSame(0, $sin_errores['consultas_pendientes']);
        $this->assertTrue($sin_errores['errores_disponible']);
        $this->assertSame(0, $sin_errores['errores_sin_ver']);
        $this->assertSame([], $sin_errores['errores_por_tipo']);

        // Con errores: los cinco de siempre valen lo mismo.
        $this->error();
        $con_errores = $this->resumen();
        foreach (['mensajes_por_aprobar', 'chats_esperando_aprobacion', 'chats_con_seguimiento', 'pedidos_para_confirmar', 'consultas_pendientes'] as $campo) {
            $this->assertSame($sin_errores[$campo], $con_errores[$campo], 'El campo ' . $campo . ' no cambia por haber errores.');
        }
        $this->assertSame(1, $con_errores['errores_sin_ver']);
    }

    // ───────────────────────── CA14: listar y marcar ─────────────────────────

    /**
     * 🔴 CA14. `GET api/whatsapp-errors?type=envio_fallido` trae sólo los de ese tipo del dueño, con el chat (nombre y
     * teléfono), el último primero; los resueltos sólo con `incluir_resueltos=1`.
     *
     * @group whatsapp
     * @test
     */
    public function lista_por_tipo()
    {
        $chat = WhatsappChat::create([
            'user_id'      => $this->comercio->id,
            'phone'        => '5493416017501',
            'display_name' => 'Marcos del corralón',
            'unread_count' => 0,
        ]);

        $viejo = $this->error(['phone' => '5493416017501', 'whatsapp_chat_id' => $chat->id, 'last_occurred_at' => now()->subHours(3)]);
        $nuevo = $this->error(['phone' => '5493416017502', 'last_occurred_at' => now()->subMinutes(5), 'occurrences' => 4]);
        $resuelto = $this->error(['phone' => '5493416017503', 'resolved_at' => now(), 'seen_at' => now()]);
        $otro_tipo = $this->error(['type' => 'mensaje_no_guardado', 'phone' => '5493416017504']);
        $ajeno = $this->error(['user_id' => $this->otro_comercio->id, 'phone' => '5493416017505']);

        $this->entrar();

        $respuesta = $this->getJson('api/whatsapp-errors?type=envio_fallido');
        $respuesta->assertStatus(200);

        $ids = array_column($respuesta->json('models'), 'id');
        $this->assertSame([(int) $nuevo->id, (int) $viejo->id], array_map('intval', $ids), 'Sólo ese tipo, sin resueltos, el último primero.');
        $this->assertNotContains((int) $ajeno->id, array_map('intval', $ids));
        $this->assertNotContains((int) $otro_tipo->id, array_map('intval', $ids));

        $modelos = $respuesta->json('models');
        $this->assertSame('envio_fallido', $modelos[0]['type']);
        $this->assertSame('Mensajes que no se pudieron enviar', $modelos[0]['type_label']);
        $this->assertSame(4, (int) $modelos[0]['occurrences']);
        $this->assertNull($modelos[0]['whatsapp_chat'], 'Sin chat vinculado viaja null.');
        $this->assertSame((int) $chat->id, (int) $modelos[1]['whatsapp_chat']['id']);
        $this->assertSame('Marcos del corralón', $modelos[1]['whatsapp_chat']['display_name']);
        $this->assertSame('5493416017501', $modelos[1]['whatsapp_chat']['phone']);

        // Con los resueltos incluidos aparece también el resuelto.
        $todos = $this->getJson('api/whatsapp-errors?type=envio_fallido&incluir_resueltos=1');
        $todos->assertStatus(200);
        $this->assertContains((int) $resuelto->id, array_map('intval', array_column($todos->json('models'), 'id')));
    }

    /**
     * 🔴 CA14. `PUT api/whatsapp-errors/seen {type}` marca como vistos todos los del tipo (sólo del dueño) y devuelve el
     * `resumen` ya actualizado: `errores_sin_ver` baja, lo no visto de otros tipos sigue igual, y la fila no se
     * resuelve.
     *
     * @group whatsapp
     * @test
     */
    public function marca_vistos_por_tipo()
    {
        $a = $this->error(['phone' => '5493416017501']);
        $b = $this->error(['phone' => '5493416017502']);
        $otro_tipo = $this->error(['type' => 'mensaje_no_guardado', 'phone' => '5493416017503']);
        $ajeno = $this->error(['user_id' => $this->otro_comercio->id, 'phone' => '5493416017504']);

        $this->entrar();
        $this->assertSame(3, $this->resumen()['errores_sin_ver']);

        $respuesta = $this->putJson('api/whatsapp-errors/seen', ['type' => 'envio_fallido']);
        $respuesta->assertStatus(200);

        $this->assertSame(2, (int) $respuesta->json('updated'));
        $this->assertSame(1, $respuesta->json('resumen.errores_sin_ver'), 'Queda sin ver el de otro tipo.');
        $this->assertTrue((bool) $respuesta->json('resumen.errores_disponible'));

        $this->assertNotNull($a->fresh()->seen_at);
        $this->assertNotNull($b->fresh()->seen_at);
        $this->assertNull($a->fresh()->resolved_at, 'Verlo no es resolverlo.');
        $this->assertNull($otro_tipo->fresh()->seen_at, 'Otro tipo: intacto.');
        $this->assertNull($ajeno->fresh()->seen_at, 'Otro dueño: intacto.');

        // Sigue contando como pendiente aunque ya esté visto.
        $por_tipo = $respuesta->json('resumen.errores_por_tipo');
        $tipos = array_column($por_tipo, 'sin_resolver', 'type');
        $this->assertSame(2, (int) $tipos['envio_fallido']);
    }

    /**
     * 🔴 CA14. `PUT api/whatsapp-errors/resolve {ids:[x]}` resuelve sólo esa fila: pone `resolved_at`, deja
     * `resolved_by_user_id` con quien lo resolvió, completa `seen_at` si faltaba, y el `resumen` devuelto ya no la
     * cuenta.
     *
     * @group whatsapp
     * @test
     */
    public function resuelve_por_id()
    {
        $a = $this->error(['phone' => '5493416017501']);
        $b = $this->error(['phone' => '5493416017502']);

        $this->entrar();

        $respuesta = $this->putJson('api/whatsapp-errors/resolve', ['ids' => [$a->id]]);
        $respuesta->assertStatus(200);

        $this->assertSame(1, (int) $respuesta->json('updated'));

        $a = $a->fresh();
        $this->assertNotNull($a->resolved_at);
        $this->assertNotNull($a->seen_at, 'Resolver también lo da por visto.');
        $this->assertSame((int) $this->empleado->id, (int) $a->resolved_by_user_id);

        $this->assertNull($b->fresh()->resolved_at, 'La otra fila no se toca.');
        $this->assertSame(1, $respuesta->json('resumen.errores_sin_ver'));
        $this->assertSame(1, (int) array_column($respuesta->json('resumen.errores_por_tipo'), 'sin_resolver', 'type')['envio_fallido']);

        // Resolver por tipo limpia el resto.
        $por_tipo = $this->putJson('api/whatsapp-errors/resolve', ['type' => 'envio_fallido']);
        $por_tipo->assertStatus(200);
        $this->assertNotNull($b->fresh()->resolved_at);
        $this->assertSame([], $por_tipo->json('resumen.errores_por_tipo'));
        $this->assertSame(0, $por_tipo->json('resumen.errores_sin_ver'));
    }

    /**
     * 🔴 CA14. Nunca se toca una fila de otro dueño: ids ajenos se ignoran (`updated` cuenta sólo los propios) y un
     * `type` sólo alcanza a las filas propias de ese tipo.
     *
     * @group whatsapp
     * @test
     */
    public function no_toca_otro_dueno()
    {
        $ajeno = $this->error(['user_id' => $this->otro_comercio->id, 'phone' => '5493416017501']);
        $propio = $this->error(['phone' => '5493416017502']);

        $this->entrar();

        $ver_ajeno = $this->putJson('api/whatsapp-errors/seen', ['ids' => [$ajeno->id]]);
        $ver_ajeno->assertStatus(200);
        $this->assertSame(0, (int) $ver_ajeno->json('updated'));
        $this->assertNull($ajeno->fresh()->seen_at);

        $resolver_ajeno = $this->putJson('api/whatsapp-errors/resolve', ['ids' => [$ajeno->id]]);
        $resolver_ajeno->assertStatus(200);
        $this->assertSame(0, (int) $resolver_ajeno->json('updated'));
        $this->assertNull($ajeno->fresh()->resolved_at);
        $this->assertNull($ajeno->fresh()->resolved_by_user_id);

        // Mezclando un id propio y uno ajeno: se cuenta sólo el propio.
        $mezcla = $this->putJson('api/whatsapp-errors/seen', ['ids' => [$propio->id, $ajeno->id]]);
        $this->assertSame(1, (int) $mezcla->json('updated'));
        $this->assertNotNull($propio->fresh()->seen_at);
        $this->assertNull($ajeno->fresh()->seen_at);

        // Por tipo: el mismo tipo del otro dueño queda intacto.
        $this->putJson('api/whatsapp-errors/resolve', ['type' => 'envio_fallido'])->assertStatus(200);
        $this->assertNotNull($propio->fresh()->resolved_at);
        $this->assertNull($ajeno->fresh()->resolved_at);

        // La lista tampoco muestra lo ajeno.
        $lista = $this->getJson('api/whatsapp-errors?type=envio_fallido&incluir_resueltos=1');
        $this->assertNotContains((int) $ajeno->id, array_map('intval', array_column($lista->json('models'), 'id')));
    }

    /**
     * 🔴 CA14. Sin `ids` ni `type` no hay qué marcar: 422 con `code = sin_seleccion` y el mensaje pactado. No toca nada.
     *
     * @group whatsapp
     * @test
     */
    public function sin_seleccion_422()
    {
        $fila = $this->error();

        $this->entrar();

        foreach (['seen', 'resolve'] as $accion) {
            $respuesta = $this->putJson('api/whatsapp-errors/' . $accion, []);
            $respuesta->assertStatus(422);
            $this->assertSame('sin_seleccion', $respuesta->json('code'));
            $this->assertSame('Elegí qué errores marcar.', $respuesta->json('message'));
        }

        $fila = $fila->fresh();
        $this->assertNull($fila->seen_at);
        $this->assertNull($fila->resolved_at);
    }

    /**
     * 🔴 CA14. Mismo gate que el resumen: sin sesión 401 y sin la extensión `agentes_ia` 403, en los tres endpoints.
     *
     * @group whatsapp
     * @test
     */
    public function sin_extension_403()
    {
        $fila = $this->error();

        $this->getJson('api/whatsapp-errors?type=envio_fallido')->assertStatus(401);

        $sin_extension = User::create([
            'name'     => 'Comercio sin WhatsApp errores',
            'email'    => 'errores-endpoints-sin-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);
        $this->actingAs($sin_extension, 'web');

        $this->getJson('api/whatsapp-errors?type=envio_fallido')->assertStatus(403);
        $this->putJson('api/whatsapp-errors/seen', ['type' => 'envio_fallido'])->assertStatus(403);
        $this->putJson('api/whatsapp-errors/resolve', ['type' => 'envio_fallido'])->assertStatus(403);

        $this->assertNull($fila->fresh()->seen_at, 'El 403 no tocó nada.');
    }

    /**
     * Contrato de la lista fija: el helper expone los seis tipos en el orden de las tarjetas. La SPA arma las
     * tarjetas de ese orden, así que cambiarlo es un cambio de contrato.
     *
     * @group whatsapp
     * @test
     */
    public function el_resumen_respeta_el_orden_fijo_con_los_seis_tipos()
    {
        // Se cargan en orden inverso a propósito: el orden lo pone el helper, no la inserción.
        foreach (array_reverse(self::TIPOS_EN_ORDEN) as $indice => $tipo) {
            $this->error(['type' => $tipo, 'phone' => '549341601760' . $indice]);
        }

        $this->entrar();
        $resumen = $this->resumen();

        $this->assertSame(self::TIPOS_EN_ORDEN, array_column($resumen['errores_por_tipo'], 'type'));
        $this->assertSame(6, $resumen['errores_sin_ver']);
    }

    // ───────────────────────── CA15: la retención ─────────────────────────

    /**
     * 🔴 CA15. `php artisan whatsapp:purgar-errores` borra los resueltos de hace 61 días y conserva los resueltos de
     * hace 59 y los NO resueltos de hace 200 (un error sin resolver no vence nunca). `--dias=30` mueve el corte.
     *
     * @group whatsapp
     * @test
     */
    public function purga_resueltos_de_mas_de_60_dias()
    {
        $resuelto_61 = $this->error(['phone' => '5493416017561', 'last_occurred_at' => now()->subDays(61), 'seen_at' => now()->subDays(61), 'resolved_at' => now()->subDays(61)]);
        $resuelto_59 = $this->error(['phone' => '5493416017559', 'last_occurred_at' => now()->subDays(59), 'seen_at' => now()->subDays(59), 'resolved_at' => now()->subDays(59)]);
        $sin_resolver_200 = $this->error(['phone' => '5493416017500', 'first_occurred_at' => now()->subDays(200), 'last_occurred_at' => now()->subDays(200)]);

        $this->assertSame(0, Artisan::call('whatsapp:purgar-errores'));

        $this->assertNull(WhatsappErrorEvent::find($resuelto_61->id), 'El resuelto de hace 61 días se borra.');
        $this->assertNotNull(WhatsappErrorEvent::find($resuelto_59->id), 'El resuelto de hace 59 días se conserva.');
        $this->assertNotNull(WhatsappErrorEvent::find($sin_resolver_200->id), 'Un error sin resolver nunca se purga.');

        // Con `--dias=30` el de hace 59 también vence; el sin resolver sigue.
        $this->assertSame(0, Artisan::call('whatsapp:purgar-errores', ['--dias' => 30]));

        $this->assertNull(WhatsappErrorEvent::find($resuelto_59->id));
        $this->assertNotNull(WhatsappErrorEvent::find($sin_resolver_200->id));
    }

    /**
     * 🔴 CA15 (schedule). El comando entra por el schedule una vez por día a las 04:50 cuando el dueño de la instancia
     * tiene `agentes_ia`; sin la extensión no se agenda. Se lee el Kernel por reflexión (mismo mecanismo que
     * Meta/31_Fotos_del_chat_Test).
     *
     * @group whatsapp
     * @test
     */
    public function esta_en_el_schedule_diario()
    {
        // La instancia es la de este comercio (la base de testing tiene varios dueños).
        config(['app.USER_ID' => $this->comercio->id]);

        $evento = $this->evento_del_schedule();

        $this->assertNotNull($evento, 'whatsapp:purgar-errores tiene que estar en el schedule.');
        $this->assertSame('50 4 * * *', $evento->expression, 'Una vez por día a las 04:50.');
        $this->assertTrue($evento->withoutOverlapping, 'No se pisa con una corrida anterior.');
        $this->assertTrue($evento->filtersPass($this->app), 'Con la tabla creada el gate deja correr el comando.');

        // Sin Agentes de IA no se agenda.
        $this->comercio->extencions()->detach();
        $this->assertNull($this->evento_del_schedule(), 'Sin agentes_ia el comando no se agenda.');
    }

    /**
     * El evento de `whatsapp:purgar-errores` del schedule del Kernel, o null. Por reflexión, porque `schedule()` es
     * protected y el schedule de la aplicación se armó antes de que el test fijara el dueño de la instancia.
     *
     * @return \Illuminate\Console\Scheduling\Event|null
     */
    protected function evento_del_schedule()
    {
        $schedule = new Schedule();
        $kernel = $this->app->make(\App\Console\Kernel::class);
        $metodo = new \ReflectionMethod($kernel, 'schedule');
        $metodo->setAccessible(true);
        $metodo->invoke($kernel, $schedule);

        foreach ($schedule->events() as $evento) {
            if (strpos((string) $evento->command, 'whatsapp:purgar-errores') !== false) {
                return $evento;
            }
        }

        return null;
    }
}
