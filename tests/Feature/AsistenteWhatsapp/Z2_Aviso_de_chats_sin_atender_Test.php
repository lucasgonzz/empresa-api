<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Http\Controllers\Helpers\asistente_ia\RecordatoriosDelAsistenteHelper;
use App\Models\AiAvisoDelAsistente;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiTokenUsage;
use App\Models\BusinessHoursConfig;
use App\Models\Client;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

/**
 * Misión asistente-diario-20261219 (Z2) — aviso proactivo «tenés clientes esperando que les contestes».
 *
 * El agente de WhatsApp deja un chat con seguimiento (`follow_up` = pedido|consulta, desde `follow_up_at`) cuando le
 * dice al cliente «lo consulto y te confirmo». Si nadie del negocio lo atiende, el chat esperaba días sin que nadie
 * se enterara. El comando `whatsapp:avisar-chats-sin-atender` (cada hora) registra UN aviso por dueño con los chats que
 * esperan hace más de 2 horas, y viaja por el canal de recordatorios del asistente (el mismo del saldo agotado).
 *
 * Contrato que fija este archivo:
 *   - fila `ai_avisos_del_asistente` tipo `chats_sin_atender`, uuid `YYYY-MM-DD-HH` (nace sin sellar);
 *   - `GET admin-sync/asistente/recordatorios-pendientes` ofrece el ítem `recordatorio:chats_sin_atender:<uuid>`;
 *   - `POST recordatorios/avisado` lo sella (idempotente) y deja el texto en la conversación de WhatsApp del dueño;
 *   - tope: una vez por chat y por día (`whatsapp_chats.follow_up_avisado_at`), sólo en horario comercial, no con el
 *     saldo de IA agotado, ni sin agente de clientes activo, ni sin extensión, ni sin canal del asistente vivo.
 *
 * Reloj fijo (RecordatoriosTestCase): viernes 16/10/2026 10:30. PHP 7.4.
 *
 * @group whatsapp
 */
class Z2_Aviso_de_chats_sin_atender_Test extends RecordatoriosTestCase
{
    /** Tipo de la fila (`AiAvisoDelAsistente::TIPO_CHATS_SIN_ATENDER`). */
    const TIPO = 'chats_sin_atender';

    /** Prefijo del id del ítem del contrato. */
    const PREFIJO = 'recordatorio:chats_sin_atender:';

    /** Tarifas del modelo del fixture de saldo (el mismo de 54_Aviso_de_saldo_agotado). */
    const PRECIOS = [
        'claude-opus-5' => ['input' => 5.00, 'output' => 25.00, 'cache_write' => 6.25, 'cache_read' => 0.50],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Base sin horarios previos: cada test arranca de «no hay horario cargado».
        BusinessHoursConfig::query()->delete();

        // El agente de clientes del comercio, activo.
        WhatsappBotConfig::create([
            'user_id'         => $this->comercio->id,
            'kapso_api_key'   => 'kapso-z2',
            'phone_number_id' => '5491100000902',
            'webhook_secret'  => 'secreto-z2',
            'is_active'       => true,
        ]);

        // El canal del asistente vivo: el admin consultó los recordatorios hace poco.
        RecordatoriosDelAsistenteHelper::anunciar($this->comercio->id, '1');
    }

    // ------------------------------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------------------------------

    /**
     * Mueve el reloj a otro momento Y vuelve a anunciar el canal del asistente: el anuncio del admin vence a las 2 horas
     * del reloj, así que al saltar de día u hora el canal tendría que seguir vivo (como lo está en producción, donde el
     * admin consulta cada 5 minutos). Sin esto los casos de horario y de «al día siguiente» no medirían lo que dicen medir.
     *
     * @param  string  $momento  AAAA-MM-DD HH:MM:SS
     * @return void
     */
    protected function ir_a($momento)
    {
        Carbon::setTestNow(Carbon::parse($momento));

        RecordatoriosDelAsistenteHelper::anunciar($this->comercio->id, '1');
    }

    /**
     * Un chat con seguimiento.
     *
     * @param  string  $telefono
     * @param  string|null  $nombre  display_name.
     * @param  string|null  $tipo  consulta|pedido, o null (sin marca).
     * @param  string|null  $desde  follow_up_at.
     * @param  string|null  $nota  follow_up_note.
     * @param  array  $extra  Columnas a pisar.
     * @return \App\Models\WhatsappChat
     */
    protected function chat($telefono, $nombre, $tipo, $desde, $nota = null, array $extra = [])
    {
        return WhatsappChat::create(array_merge([
            'user_id'        => $this->comercio->id,
            'phone'          => $telefono,
            'display_name'   => $nombre,
            'ai_enabled'     => true,
            'follow_up'      => $tipo,
            'follow_up_note' => $nota,
            'follow_up_at'   => $desde,
        ], $extra));
    }

    /**
     * La escena del CA7: A y B entran; C (1 h 30), D (de prueba) y E (sin marca) no.
     *
     * @return array  [A, B, C, D, E]
     */
    protected function escena()
    {
        $a = $this->chat('5493416000001', 'Topasol', 'consulta', '2026-10-15 09:10:00', 'fecha de pago de la factura 0001-00012345');
        $b = $this->chat('5493416000002', 'Eduardo Barbieri', 'pedido', '2026-10-16 08:00:00');

        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $b->id,
            'direction'        => 'in',
            'source'           => 'cliente',
            'body'             => 'Paso el sábado a retirar',
        ]);

        $c = $this->chat('5493416000003', 'Cliente reciente', 'consulta', '2026-10-16 09:00:00', 'pregunta reciente');
        $d = $this->chat('test-0001', 'Chat de prueba', 'consulta', '2026-10-14 09:00:00', 'prueba interna');
        $e = $this->chat('5493416000005', 'Cliente sin marca', null, null);

        return [$a, $b, $c, $d, $e];
    }

    /**
     * Corre el comando del aviso y afirma que termina bien.
     *
     * @return void
     */
    protected function correr_el_comando()
    {
        $this->assertSame(0, Artisan::call('whatsapp:avisar-chats-sin-atender'));
    }

    /**
     * Las filas de aviso de chats sin atender del dueño.
     *
     * @return \Illuminate\Support\Collection
     */
    protected function filas()
    {
        return AiAvisoDelAsistente::where('owner_id', $this->comercio->id)->where('tipo', self::TIPO)->orderBy('id')->get();
    }

    /**
     * Los ítems de chats sin atender que ofrece el GET.
     *
     * @return array
     */
    protected function items()
    {
        $respuesta = $this->pendientes();

        $respuesta->assertStatus(200);

        return array_values(array_filter($respuesta->json('recordatorios'), function ($item) {
            return strpos((string) $item['id'], self::PREFIJO) === 0;
        }));
    }

    /**
     * Agota el saldo de IA del mes (mismo fixture que 54_Aviso_de_saldo_agotado).
     *
     * @return void
     */
    protected function agotar_el_saldo()
    {
        $this->comercio->plan_ia_tope_gasto_usd_mensual = 10;
        $this->comercio->plan_ia_precios = json_encode(self::PRECIOS);
        $this->comercio->save();

        AiTokenUsage::create([
            'user_id'                     => $this->comercio->id,
            'auth_user_id'                => $this->comercio->id,
            'proceso'                     => 'chat_mensaje',
            'proveedor'                   => 'anthropic',
            'modelo'                      => 'claude-opus-5',
            'input_tokens'                => 0,
            'output_tokens'               => 400000,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
            'created_at'                  => Carbon::now(),
            'updated_at'                  => Carbon::now(),
        ]);
    }

    /**
     * Carga el horario del comercio con el mismo rango de lunes a domingo.
     *
     * @param  string  $desde  HH:MM
     * @param  string  $hasta  HH:MM
     * @param  array  $cerrados  Índices de día (0 = domingo) que quedan cerrados.
     * @return void
     */
    protected function cargar_horario($desde, $hasta, array $cerrados = [])
    {
        $dias = ['domingo', 'lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado'];
        $semana = [];

        for ($dow = 0; $dow < 7; $dow++) {
            $cerrado = in_array($dow, $cerrados, true);
            $semana[] = [
                'dia_semana' => $dow,
                'dia'        => $dias[$dow],
                'dia_label'  => ucfirst($dias[$dow]),
                'abierto'    => !$cerrado,
                'estado'     => $cerrado ? 'cerrado' : 'con_horario',
                'origen'     => 'todos_los_dias',
                'rangos'     => $cerrado ? [] : [['desde' => $desde, 'hasta' => $hasta]],
                'cierre'     => $cerrado ? null : $hasta,
            ];
        }

        BusinessHoursConfig::updateOrCreate(['user_id' => $this->comercio->id], [
            'timezone'       => 'America/Argentina/Buenos_Aires',
            'actualizado_en' => '2026-10-01T10:00:00-03:00',
            'configurado'    => true,
            'semana'         => $semana,
            'dias_crudos'    => [],
            'recibido_at'    => Carbon::now(),
        ]);
    }

    /**
     * Afirma que el comando corrió y no dejó ninguna fila ni tocó la marca de los chats.
     *
     * @param  array  $chats  Los chats elegibles que tienen que seguir sin `follow_up_avisado_at`.
     * @return void
     */
    protected function afirmar_que_no_avisa(array $chats)
    {
        $this->correr_el_comando();

        $this->assertCount(0, $this->filas(), 'No se crea el aviso.');

        foreach ($chats as $chat) {
            $this->assertNull(WhatsappChat::find($chat->id)->follow_up_avisado_at, 'No se toca la marca del chat.');
        }
    }

    // ------------------------------------------------------------------------------------------
    // CA7 — el aviso
    // ------------------------------------------------------------------------------------------

    /**
     * CA7 — Una fila sin sellar con A y B (A primero), el ítem del GET con el texto y el detalle pedidos, y las marcas puestas.
     *
     * @test
     */
    public function avisa_de_los_chats_que_esperan_hace_mas_de_dos_horas()
    {
        list($a, $b, $c, $d, $e) = $this->escena();

        $this->correr_el_comando();

        $filas = $this->filas();

        $this->assertCount(1, $filas, 'Una sola fila por dueño.');
        $this->assertSame('2026-10-16-10', $filas[0]->uuid);
        $this->assertNull($filas[0]->avisado_por_whatsapp_at, 'Nace sin sellar: el admin todavía no lo mandó.');

        $items = $this->items();

        $this->assertCount(1, $items);

        $item = $items[0];

        $this->assertSame(self::PREFIJO . '2026-10-16-10', $item['id']);
        $this->assertNull($item['tarea_id']);
        $this->assertSame('/whatsapp', $item['ruta']);
        $this->assertStringNotContainsString("\n", $item['detalle'], 'El detalle es la variable de la plantilla: una línea.');
        $this->assertStringNotContainsString("\t", $item['detalle']);
        $this->assertLessThanOrEqual(200, mb_strlen($item['detalle']));
        $this->assertStringContainsString('Topasol', $item['detalle']);
        $this->assertStringContainsString('Eduardo Barbieri', $item['detalle']);

        $texto = $item['texto'];

        $this->assertStringContainsString('Topasol', $texto);
        $this->assertStringContainsString('Eduardo Barbieri', $texto);
        $this->assertLessThan(strpos($texto, 'Eduardo Barbieri'), strpos($texto, 'Topasol'), 'El que espera hace más va primero.');
        $this->assertStringContainsString('consulta', $texto);
        $this->assertStringContainsString('pedido', $texto);
        $this->assertStringContainsString('desde el jueves 15/10 09:10', $texto);
        $this->assertStringContainsString('desde hoy 08:00', $texto);
        $this->assertStringContainsString('fecha de pago de la factura 0001-00012345', $texto, 'La nota del agente, para A.');
        $this->assertStringContainsString('Paso el sábado a retirar', $texto, 'Sin nota, el último mensaje del cliente, para B.');
        $this->assertStringContainsString('Ya lo atendí', $texto);

        $this->assertStringNotContainsString('Cliente reciente', $texto, 'C espera hace 1 h 30: todavía no.');
        $this->assertStringNotContainsString('Chat de prueba', $texto, 'D es de prueba.');
        $this->assertStringNotContainsString('Cliente sin marca', $texto, 'E no tiene seguimiento.');

        foreach (['5493416000001', '5493416000002', '5493416000003', '5493416000005'] as $telefono) {
            $this->assertStringNotContainsString($telefono, $texto, 'Nunca el teléfono completo.');
            $this->assertStringNotContainsString($telefono, $item['detalle']);
        }

        $this->assertSame('2026-10-16 10:30:00', WhatsappChat::find($a->id)->follow_up_avisado_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-16 10:30:00', WhatsappChat::find($b->id)->follow_up_avisado_at->format('Y-m-d H:i:s'));
        $this->assertNull(WhatsappChat::find($c->id)->follow_up_avisado_at);
        $this->assertNull(WhatsappChat::find($d->id)->follow_up_avisado_at);
        $this->assertNull(WhatsappChat::find($e->id)->follow_up_avisado_at);
    }

    /**
     * CA7 — Sin nombre ni cliente, «el contacto que termina en NNNN» (nunca el teléfono entero); con cliente, el nombre del cliente.
     *
     * @test
     */
    public function nombra_al_contacto_sin_mostrar_el_telefono()
    {
        $cliente = Client::create(['name' => 'Ferretería Don Aníbal', 'user_id' => $this->comercio->id, 'saldo_pesos' => 0]);

        $this->chat('5493416007777', null, 'consulta', '2026-10-16 07:00:00', 'precio de la pintura', ['client_id' => $cliente->id, 'display_name' => 'Aníbal W']);
        $this->chat('5493416004321', null, 'pedido', '2026-10-16 07:30:00', 'dos cajas de clavos');

        $this->correr_el_comando();

        $texto = $this->items()[0]['texto'];

        $this->assertStringContainsString('Ferretería Don Aníbal', $texto, 'Con cliente vinculado va su nombre.');
        $this->assertStringContainsString('termina en 4321', $texto);
        $this->assertStringNotContainsString('5493416004321', $texto);
        $this->assertStringNotContainsString('5493416007777', $texto);
    }

    // ------------------------------------------------------------------------------------------
    // CA8 — una vez por día
    // ------------------------------------------------------------------------------------------

    /**
     * CA8 — A la hora siguiente sólo entra C; dos corridas en la misma hora dejan una fila; al día siguiente A vuelve a entrar.
     *
     * @test
     */
    public function avisa_una_vez_por_dia_por_chat()
    {
        list($a, $b, $c) = $this->escena();

        $this->correr_el_comando();
        $this->correr_el_comando();

        $this->assertCount(1, $this->filas(), 'Dos corridas en la misma hora: una sola fila.');

        // 11:30: C ya lleva 2 h 30; A y B ya se avisaron hoy.
        $this->ir_a('2026-10-16 11:30:00');

        $this->correr_el_comando();

        $filas = $this->filas();

        $this->assertCount(2, $filas);
        $this->assertSame('2026-10-16-11', $filas[1]->uuid);
        $this->assertStringContainsString('Cliente reciente', $filas[1]->texto);
        $this->assertStringNotContainsString('Topasol', $filas[1]->texto, 'A ya se avisó hoy.');
        $this->assertStringNotContainsString('Eduardo Barbieri', $filas[1]->texto, 'B ya se avisó hoy.');

        // Sábado 17/10 10:30: un día después, A (que sigue sin atender) vuelve a entrar.
        $this->ir_a('2026-10-17 10:30:00');

        $this->correr_el_comando();

        $filas = $this->filas();

        $this->assertCount(3, $filas);
        $this->assertSame('2026-10-17-10', $filas[2]->uuid);
        $this->assertStringContainsString('Topasol', $filas[2]->texto);
    }

    // ------------------------------------------------------------------------------------------
    // CA9 — cuándo NO se manda
    // ------------------------------------------------------------------------------------------

    /**
     * CA9 — Con el saldo de IA del mes agotado no se avisa.
     *
     * @test
     */
    public function con_el_saldo_agotado_no_avisa()
    {
        list($a, $b) = $this->escena();

        $this->agotar_el_saldo();

        $this->afirmar_que_no_avisa([$a, $b]);
    }

    /**
     * CA9 — Con el agente de clientes apagado no se avisa.
     *
     * @test
     */
    public function sin_agente_de_clientes_activo_no_avisa()
    {
        list($a, $b) = $this->escena();

        WhatsappBotConfig::where('user_id', $this->comercio->id)->update(['is_active' => false]);

        $this->afirmar_que_no_avisa([$a, $b]);
    }

    /**
     * CA9 — Sin la extensión de agentes de IA no se avisa.
     *
     * @test
     */
    public function sin_la_extension_no_avisa()
    {
        list($a, $b) = $this->escena();

        $this->comercio->extencions()->detach();
        $this->comercio->load('extencions');

        $this->afirmar_que_no_avisa([$a, $b]);
    }

    /**
     * CA9 — Sin el canal del asistente vivo (el admin no consultó los recordatorios) no se gasta la marca del día.
     *
     * @test
     */
    public function sin_canal_del_asistente_no_avisa()
    {
        list($a, $b) = $this->escena();

        Cache::forget(RecordatoriosDelAsistenteHelper::CLAVE_ANUNCIO . $this->comercio->id);

        $this->afirmar_que_no_avisa([$a, $b]);
    }

    /**
     * CA9 — Domingo sin horario cargado: el respaldo es de lunes a sábado.
     *
     * @test
     */
    public function el_domingo_sin_horario_no_avisa()
    {
        list($a, $b) = $this->escena();

        $this->ir_a('2026-10-18 10:30:00');

        $this->afirmar_que_no_avisa([$a, $b]);
    }

    /**
     * CA9 — Viernes 21:00 sin horario cargado: fuera de 9 a 20.
     *
     * @test
     */
    public function de_noche_sin_horario_no_avisa()
    {
        list($a, $b) = $this->escena();

        $this->ir_a('2026-10-16 21:00:00');

        $this->afirmar_que_no_avisa([$a, $b]);
    }

    /**
     * CA9 — Con el horario cargado y hoy cerrado no se avisa.
     *
     * @test
     */
    public function con_hoy_cerrado_en_el_horario_no_avisa()
    {
        list($a, $b) = $this->escena();

        $this->cargar_horario('09:00', '18:00', [5]);

        $this->afirmar_que_no_avisa([$a, $b]);
    }

    /**
     * CA9 — Con el horario cargado de 8 a 13 y la hora en 14:00 no se avisa.
     *
     * @test
     */
    public function fuera_del_horario_del_comercio_no_avisa()
    {
        list($a, $b) = $this->escena();

        $this->cargar_horario('08:00', '13:00');

        $this->ir_a('2026-10-16 14:00:00');

        $this->afirmar_que_no_avisa([$a, $b]);
    }

    /**
     * CA9 — Con el horario cargado de 16 a 21 y la hora en 20:30 SÍ avisa: el dato del comercio gana sobre el respaldo (9 a 20).
     *
     * @test
     */
    public function el_horario_del_comercio_gana_sobre_el_respaldo()
    {
        list($a, $b) = $this->escena();

        $this->cargar_horario('16:00', '21:00');

        $this->ir_a('2026-10-16 20:30:00');

        $this->correr_el_comando();

        $this->assertCount(1, $this->filas());
        $this->assertSame('2026-10-16-20', $this->filas()[0]->uuid);
    }

    // ------------------------------------------------------------------------------------------
    // CA10 — el sello
    // ------------------------------------------------------------------------------------------

    /**
     * CA10 — El POST de «avisado» sella la fila, deja el texto en la conversación de WhatsApp del dueño (una vez) y un id mal formado da 404.
     *
     * @test
     */
    public function el_sello_es_unico_e_idempotente()
    {
        $this->escena();

        $this->correr_el_comando();

        $texto = $this->items()[0]['texto'];
        $id = self::PREFIJO . '2026-10-16-10';

        $conversacion = AiConversation::create([
            'user_id'         => $this->comercio->id,
            'auth_user_id'    => $this->comercio->id,
            'origen'          => AiConversation::ORIGEN_WHATSAPP,
            'last_message_at' => Carbon::now()->subHour(),
        ]);

        $this->avisado($id, 'wamid.Z2')->assertStatus(200);

        $filas = $this->filas();

        $this->assertNotNull($filas[0]->avisado_por_whatsapp_at, 'La fila queda sellada.');
        $this->assertSame('wamid.Z2', (string) $filas[0]->whatsapp_message_id);

        $mensajes = AiMessage::where('rol', 'assistant')->where('contenido', $texto)->get();

        $this->assertCount(1, $mensajes);
        $this->assertSame((int) $conversacion->id, (int) $mensajes[0]->ai_conversation_id);
        $this->assertSame(AiMessage::CANAL_WHATSAPP, $mensajes[0]->canal);

        $this->avisado($id, 'wamid.Z2')->assertStatus(200);

        $this->assertSame(1, AiMessage::where('rol', 'assistant')->where('contenido', $texto)->count(), 'Idempotente.');
        $this->assertSame([], $this->items(), 'Ya sellado, el GET no lo trae.');

        $this->avisado(self::PREFIJO . 'x')->assertStatus(404);
        $this->avisado(self::PREFIJO . '2026-10-15-10')->assertStatus(404);
    }

    /**
     * CA10 — Con el saldo agotado después de registrar, el GET ya no ofrece el ítem.
     *
     * @test
     */
    public function con_el_saldo_agotado_despues_de_registrar_no_se_ofrece()
    {
        $this->escena();

        $this->correr_el_comando();

        $this->assertCount(1, $this->items(), 'Escenario: antes de agotar el saldo se ofrece.');

        $this->agotar_el_saldo();

        $this->assertSame([], $this->items());
    }

    // ------------------------------------------------------------------------------------------
    // CA11 — sólo owners, y más de 8
    // ------------------------------------------------------------------------------------------

    /**
     * CA11 — Un empleado con chats propios no genera fila propia.
     *
     * @test
     */
    public function un_empleado_no_genera_su_propio_aviso()
    {
        WhatsappChat::create([
            'user_id'        => $this->empleado->id,
            'phone'          => '5493416009999',
            'display_name'   => 'Chat del empleado',
            'follow_up'      => 'consulta',
            'follow_up_note' => 'algo',
            'follow_up_at'   => '2026-10-15 09:00:00',
        ]);

        $this->escena();

        $this->correr_el_comando();

        $this->assertSame(0, AiAvisoDelAsistente::where('owner_id', $this->empleado->id)->where('tipo', self::TIPO)->count());
        $this->assertCount(1, $this->filas(), 'Una sola fila, la del dueño.');
    }

    /**
     * CA11 — Con 10 chats elegibles el texto nombra 8 y dice «y 2 clientes más»; los 10 quedan marcados.
     *
     * @test
     */
    public function con_mas_de_ocho_nombra_ocho_y_cuenta_el_resto()
    {
        $chats = [];

        for ($i = 1; $i <= 10; $i++) {
            $chats[] = $this->chat('54934160' . sprintf('%05d', $i), 'Cliente Nro ' . sprintf('%02d', $i), 'consulta', '2026-10-15 ' . sprintf('%02d', $i) . ':00:00', 'consulta ' . $i);
        }

        $this->correr_el_comando();

        $texto = $this->filas()[0]->texto;

        $this->assertStringContainsString('Cliente Nro 08', $texto);
        $this->assertStringNotContainsString('Cliente Nro 09', $texto);
        $this->assertStringContainsString('y 2 clientes más', $texto);
        $this->assertStringContainsString('10 clientes', $texto);

        foreach ($chats as $chat) {
            $this->assertNotNull(WhatsappChat::find($chat->id)->follow_up_avisado_at, 'Los 10 quedan marcados.');
        }
    }

    // ------------------------------------------------------------------------------------------
    // CA12 — schedule
    // ------------------------------------------------------------------------------------------

    /**
     * CA12 — El comando está en el scheduler, al minuto 5 de cada hora (el dueño de la instancia tiene agentes_ia).
     *
     * @test
     */
    public function programado_cada_hora()
    {
        $this->assertSame('chats_sin_atender', AiAvisoDelAsistente::TIPO_CHATS_SIN_ATENDER);

        // Reconstruye el programador con el estado actual de las extensiones (como 9_Sin_contabilidad…).
        $kernel = app(\Illuminate\Contracts\Console\Kernel::class);
        $metodo = new \ReflectionMethod($kernel, 'defineConsoleSchedule');
        $metodo->setAccessible(true);
        $metodo->invoke($kernel);

        $eventos = array_values(array_filter(app(Schedule::class)->events(), function ($evento) {
            return strpos((string) $evento->command, 'whatsapp:avisar-chats-sin-atender') !== false;
        }));

        $this->assertNotEmpty($eventos, 'whatsapp:avisar-chats-sin-atender tiene que estar en el scheduler.');

        foreach ($eventos as $evento) {
            $this->assertSame('5 * * * *', $evento->expression);
        }
    }
}
