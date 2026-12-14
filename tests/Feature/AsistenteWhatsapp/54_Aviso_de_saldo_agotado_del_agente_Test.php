<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Models\AiAvisoDelAsistente;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiTokenUsage;
use Carbon\Carbon;

/**
 * Misión whatsapp-corte-saldo-agotado (14/12/2026), CA10 a CA13 — el contrato con el admin del aviso «se te agotó el saldo de IA
 * y tu agente de WhatsApp dejó de contestar solo», que viaja por el canal de recordatorios del asistente.
 *
 * Contrato (el admin trata el `id` como opaco; la forma del ítem es la de siempre):
 *   - `GET admin-sync/asistente/recordatorios-pendientes` ofrece UN ítem `recordatorio:saldo_agotado_whatsapp:YYYY-MM` por dueño
 *     y mes, mientras la fila esté sin sellar Y el saldo siga agotado. Un dueño sin fila no cambia nada.
 *   - `POST admin-sync/asistente/recordatorios/avisado` lo sella una sola vez (idempotente), deja el texto en la conversación de
 *     WhatsApp del dueño, y da 404 si el período no tiene fila o el id está mal formado.
 *   - El mes que viene se avisa de nuevo; una fila vieja sin sellar no se ofrece. Con el saldo repuesto no se ofrece.
 *
 * La preparación usa `AvisoDeSaldoAgotadoIaHelper::registrar()` (la clase nueva): antes de construirla estos tests fallan por
 * «clase no encontrada», que es el motivo esperado del rojo. El enlace job -> registrar lo cubre CA9 en
 * `Whatsapp/85_Corte_por_saldo_agotado_Test`.
 *
 * Fixture: hoy = 15/12/2026 12:00, tope US$ 10, claude-opus-5 a US$ 25 el millón de salida (400.000 de salida = saldo agotado).
 * PHP 7.4.
 *
 * @group whatsapp
 */
class Aviso_de_saldo_agotado_del_agente_Test extends RecordatoriosTestCase
{
    /** El detalle exacto del ítem (la variable de la plantilla). */
    const DETALLE = 'Se agotó el saldo de IA del mes: tu agente de WhatsApp dejó de contestar solo y los chats quedan para que los atiendas vos';

    /** El texto exacto que queda en la conversación del dueño. */
    const TEXTO = '⚠️ Se agotó el saldo de IA de este mes de tu plan de Agentes, así que tu agente de WhatsApp dejó de contestarles solo a tus clientes. Los mensajes nuevos te quedan en WhatsApp como consultas para que los contestes vos. Vuelve a contestar solo cuando se renueve el saldo el mes que viene o si ampliás tu plan: si querés ampliarlo, escribinos.';

    /** El id del ítem de diciembre. */
    const ID_DICIEMBRE = 'recordatorio:saldo_agotado_whatsapp:2026-12';

    /** Tarifas del modelo del fixture. */
    const PRECIOS = [
        'claude-opus-5' => ['input' => 5.00, 'output' => 25.00, 'cache_write' => 6.25, 'cache_read' => 0.50],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00'));

        $this->comercio->plan_ia_tope_gasto_usd_mensual = 10;
        $this->comercio->plan_ia_precios = json_encode(self::PRECIOS);
        $this->comercio->save();
    }

    // ------------------------------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------------------------------

    /** Una fila de consumo del dueño en el momento actual: 400.000 de salida = US$ 10,00 (saldo agotado). */
    protected function agotar_el_saldo()
    {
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

    /** Registra el aviso del mes en curso con el helper nuevo (por nombre completo: la clase todavía no existe). */
    protected function registrar_el_aviso()
    {
        $clase = '\\App\\Http\\Controllers\\Helpers\\asistente_ia\\AvisoDeSaldoAgotadoIaHelper';

        $clase::registrar((int) $this->comercio->id);
    }

    /** Las filas de aviso de saldo del dueño. */
    protected function filas_de_aviso()
    {
        return AiAvisoDelAsistente::where('owner_id', $this->comercio->id)->where('tipo', 'saldo_agotado_whatsapp')->orderBy('id')->get();
    }

    /** Los ítems de saldo agotado que ofrece el GET. */
    protected function items_de_saldo()
    {
        $respuesta = $this->pendientes();

        $respuesta->assertStatus(200);

        return array_values(array_filter($respuesta->json('recordatorios'), function ($item) {
            return strpos((string) $item['id'], 'recordatorio:saldo_agotado_whatsapp:') === 0;
        }));
    }

    // ------------------------------------------------------------------------------------------
    // CA10 — el admin recibe el aviso por los recordatorios
    // ------------------------------------------------------------------------------------------

    /**
     * 🔴 CA10 — Con la fila registrada y el saldo agotado, el GET ofrece UN ítem con el id del período, sin tarea, la fecha de hoy,
     * el detalle y el texto exactos y la ruta `/whatsapp`.
     *
     * @test
     */
    public function el_admin_recibe_el_aviso_por_los_recordatorios()
    {
        $this->agotar_el_saldo();
        $this->registrar_el_aviso();

        $items = $this->items_de_saldo();

        $this->assertCount(1, $items, 'Un solo ítem de saldo agotado.');

        $item = $items[0];

        $this->assertSame(self::ID_DICIEMBRE, $item['id']);
        $this->assertNull($item['tarea_id']);
        $this->assertSame('2026-12-15', $item['fecha']);
        $this->assertStringStartsWith('12:00', (string) $item['hora'], 'La hora es la de la fila.');
        $this->assertSame(self::DETALLE, $item['detalle']);
        $this->assertSame(self::TEXTO, $item['texto']);
        $this->assertSame('/whatsapp', $item['ruta']);
    }

    /**
     * CA10 (invariante, verde hoy y después) — un dueño sin fila de aviso: `recordatorios-pendientes` no cambia, es `[]`.
     *
     * @test
     */
    public function sin_fila_los_recordatorios_no_cambian()
    {
        $this->agotar_el_saldo();

        $respuesta = $this->pendientes();

        $respuesta->assertStatus(200);
        $this->assertSame([], $respuesta->json('recordatorios'), 'Sin tareas ni avisos no hay nada que ofrecer, aunque el saldo esté agotado.');
    }

    // ------------------------------------------------------------------------------------------
    // CA11 — se sella una vez
    // ------------------------------------------------------------------------------------------

    /**
     * 🔴 CA11 — El POST de «avisado» sella la fila, deja UN mensaje del asistente con el texto en la conversación de WhatsApp del
     * dueño y es idempotente; el GET siguiente ya no lo trae; un nuevo corte de diciembre no crea fila ni ítem.
     *
     * @test
     */
    public function el_sello_es_unico_e_idempotente()
    {
        $this->agotar_el_saldo();
        $this->registrar_el_aviso();

        $conversacion = AiConversation::create([
            'user_id'         => $this->comercio->id,
            'auth_user_id'    => $this->comercio->id,
            'origen'          => AiConversation::ORIGEN_WHATSAPP,
            'last_message_at' => Carbon::now()->subHour(),
        ]);

        $this->avisado(self::ID_DICIEMBRE, 'wamid.S1')->assertStatus(200);

        $filas = $this->filas_de_aviso();

        $this->assertCount(1, $filas);
        $this->assertNotNull($filas[0]->avisado_por_whatsapp_at, 'La fila queda sellada.');
        $this->assertSame('wamid.S1', (string) $filas[0]->whatsapp_message_id);

        $mensajes = AiMessage::where('rol', 'assistant')->where('contenido', self::TEXTO)->get();

        $this->assertCount(1, $mensajes, 'El texto queda una vez en la conversación.');
        $this->assertSame((int) $conversacion->id, (int) $mensajes[0]->ai_conversation_id, 'En la conversación de WhatsApp vigente del dueño.');
        $this->assertSame(AiMessage::CANAL_WHATSAPP, $mensajes[0]->canal);

        // Un segundo POST igual: 200 sin un segundo mensaje.
        $this->avisado(self::ID_DICIEMBRE, 'wamid.S1')->assertStatus(200);

        $this->assertSame(1, AiMessage::where('rol', 'assistant')->where('contenido', self::TEXTO)->count(), 'Idempotente: no duplica el mensaje.');

        $this->assertSame([], $this->items_de_saldo(), 'Ya sellado, el GET no lo trae.');

        // Otro corte en diciembre: ni fila nueva ni ítem.
        $this->registrar_el_aviso();

        $this->assertCount(1, $this->filas_de_aviso(), 'Una vez por dueño y mes: no se crea otra fila.');
        $this->assertSame([], $this->items_de_saldo());
    }

    /**
     * 🔴 CA11 — Un id con un período sin fila (`…:2026-11`) o mal formado (`…:diciembre`) da 404.
     *
     * @test
     */
    public function un_id_desconocido_da_404()
    {
        $this->agotar_el_saldo();
        $this->registrar_el_aviso();

        $this->avisado('recordatorio:saldo_agotado_whatsapp:2026-11')->assertStatus(404);
        $this->avisado('recordatorio:saldo_agotado_whatsapp:diciembre')->assertStatus(404);

        $filas = $this->filas_de_aviso();

        $this->assertCount(1, $filas, 'No se creó ninguna fila por los 404.');
        $this->assertNull($filas[0]->avisado_por_whatsapp_at, 'La de diciembre sigue sin sellar.');
    }

    // ------------------------------------------------------------------------------------------
    // CA12 — el mes que viene se avisa de nuevo; lo viejo no
    // ------------------------------------------------------------------------------------------

    /**
     * 🔴 CA12 — Una fila de diciembre sin sellar no se ofrece en enero; en enero con el saldo agotado `registrar` crea la fila
     * `2027-01` y el GET ofrece `…:2027-01`.
     *
     * @test
     */
    public function el_mes_siguiente_se_avisa_de_nuevo_y_el_anterior_no()
    {
        $this->agotar_el_saldo();
        $this->registrar_el_aviso();

        $this->assertCount(1, $this->filas_de_aviso(), 'Escenario: la fila de diciembre existe y está sin sellar.');

        Carbon::setTestNow(Carbon::parse('2027-01-03 10:00:00'));

        // El saldo de enero también está agotado.
        $this->agotar_el_saldo();

        $this->assertSame([], $this->items_de_saldo(), 'Una fila vieja sin sellar nunca se ofrece.');

        $this->registrar_el_aviso();

        $filas = $this->filas_de_aviso();

        $this->assertCount(2, $filas, 'Enero tiene su propia fila.');
        $this->assertSame('2027-01', (string) $filas[1]->uuid);

        $items = $this->items_de_saldo();

        $this->assertCount(1, $items);
        $this->assertSame('recordatorio:saldo_agotado_whatsapp:2027-01', $items[0]['id']);
    }

    // ------------------------------------------------------------------------------------------
    // CA13 — saldo repuesto no avisa
    // ------------------------------------------------------------------------------------------

    /**
     * 🔴 CA13 — Con la fila sin sellar pero el tope subido a 20 (saldo disponible) el GET no trae el ítem y la fila sigue sin sellar.
     *
     * @test
     */
    public function con_el_saldo_repuesto_no_se_ofrece()
    {
        $this->agotar_el_saldo();
        $this->registrar_el_aviso();

        $this->assertCount(1, $this->items_de_saldo(), 'Escenario: con el saldo agotado el ítem se ofrece.');

        $this->comercio->plan_ia_tope_gasto_usd_mensual = 20;
        $this->comercio->save();

        $this->assertSame([], $this->items_de_saldo(), 'Con el saldo repuesto no se avisa.');

        $filas = $this->filas_de_aviso();

        $this->assertCount(1, $filas);
        $this->assertNull($filas[0]->avisado_por_whatsapp_at, 'La fila sigue sin sellar.');
    }
}
