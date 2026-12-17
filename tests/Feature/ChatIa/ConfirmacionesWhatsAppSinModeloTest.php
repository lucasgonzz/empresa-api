<?php

namespace Tests\Feature\ChatIa;

use App\Events\ChatIaMensajeActualizado;
use App\Http\Controllers\Helpers\asistente_ia\FormatoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\LinkDePdfIaHelper;
use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\AiTokenUsage;
use App\Models\Article;
use App\Models\Budget;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Tests\Fakes\HttpFactorySinSalida;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Reproduce confirmaciones de San Cayetano con artículos, clientes y sucursales de prueba.
 *
 * @group chat-ia
 */
class ConfirmacionesWhatsAppSinModeloTest extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** @var Address Sucursal de prueba de las operaciones. */
    protected $branch;

    /** @var Article Artículo de prueba con precio y stock. */
    protected $article;

    /** Prepara una ferretería ficticia, el modelo simulado y los eventos del trabajo de respuesta. */
    protected function setUp(): void
    {
        parent::setUp();

        // Se usa la ferretería de pruebas porque ya tiene las cuentas y ajustes necesarios para vender.
        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
        $this->dueno->forceFill([
            'agente_confianza' => 'cauteloso',
            'api_url' => 'https://ferreteria-confirmacion.test',
        ])->save();
        $this->dar_extension('agentes_ia');
        $this->dar_extension('budgets');
        Client::create(['name' => 'Consumidor Final', 'user_id' => $this->dueno->id]);
        $this->actuar_como($this->dueno);

        // Tanto la sucursal como el artículo son ficticios para todas las reproducciones.
        $this->branch = Address::create(['user_id' => $this->dueno->id, 'street' => 'Sucursal Confirmación']);
        $this->article = Article::create([
            'name' => 'Cable Taller Confirmación 2x1,5',
            'user_id' => $this->dueno->id,
            'status' => 'active',
            'final_price' => 350,
            'cost' => 175,
            'stock' => 10,
            'iva_id' => 2,
        ]);

        config([
            'broadcasting.default' => 'null',
            'services.deepseek.api_key' => 'confirmacion-whatsapp-test',
        ]);
        Event::fake([ChatIaMensajeActualizado::class]);

        // Si se llamó al modelo se puede distinguir de un texto armado a partir de la carga.
        Http::fake([
            '*' => Http::response([
                'model' => 'deepseek-test',
                'stop_reason' => 'end_turn',
                'content' => [['type' => 'text', 'text' => 'Respuesta simulada del modelo.']],
                'usage' => ['input_tokens' => 17, 'output_tokens' => 8],
            ]),
        ]);
    }

    /**
     * Prepara una propuesta por el camino de la herramienta que usa el asistente.
     *
     * @param  string  $kind  venta o presupuesto.
     * @param  string  $request  El texto que vio el asistente.
     * @param  string  $channel  Canal de la conversación.
     * @param  AiConversation|null  $conversation  Hilo existente si ya hubo una aclaración.
     * @return array  Conversación y tarjeta que acaba de ver la persona.
     */
    protected function propose(string $kind, string $request, string $channel = AiMessage::CANAL_WHATSAPP, ?AiConversation $conversation = null): array
    {
        // Turno de propuesta, previo a ejecutar.
        list($conversation, $assistant) = $this->vuelta($request, $conversation, $channel);
        $input = [
            'items' => [['articulo' => $this->article->name, 'cantidad' => 3]],
            'sucursal' => $this->branch->street,
            'cliente' => $kind === 'venta' ? TestingFerreteriaSeeder::CLIENTE_CC : 'consumidor final',
        ];

        if ($kind === 'venta') {
            $input['cobro'] = 'cuenta_corriente';
        }

        // La misma acción de carga y la misma tarjeta que se usan en producción.
        $result = $this->herramienta($conversation, $assistant, 'proponer_' . $kind, $input);
        $this->assertTrue($result['ok'], json_encode($result));
        $action = AiMessageAction::findOrFail($result['tarjeta_id']);
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $action->estado);
        $assistant->forceFill(['estado' => 'listo', 'contenido' => 'Ya preparé la propuesta. ¿La registro?'])->save();

        return [$conversation, $action];
    }

    /**
     * Ejecuta el trabajo normal que guarda y publica la respuesta del asistente.
     *
     * @param  \App\Models\AiConversation  $conversation
     * @param  string  $request  Texto de confirmación.
     * @param  string  $channel  Canal de recepción de la confirmación.
     * @return AiMessage  Respuesta guardada por el trabajo.
     */
    protected function confirm($conversation, string $request, string $channel = AiMessage::CANAL_WHATSAPP): AiMessage
    {
        // Se agrega el mensaje de la persona en su hilo y se procesa el siguiente turno.
        list(, $assistant) = $this->vuelta($request, $conversation, $channel);
        (new ResponderMensajeChatIaJob($assistant->id))->handle();

        return $assistant->fresh();
    }

    /** La venta a cuenta corriente se registra una sola vez, se comunica su importe y no hay IA. */
    public function test_whatsapp_si_confirma_venta_a_cuenta_corriente_sin_modelo(): void
    {
        // Variante sintética del pedido de una venta de cable a cuenta corriente.
        list($conversation, $action) = $this->propose('venta', 'Registrame tres cables taller a cuenta corriente.');
        $answer = $this->confirm($conversation, 'Sí');
        $action->refresh();

        $this->assertSame('listo', $answer->estado);
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $action->estado);

        // La venta se recupera de la ejecución, y su deuda tiene el mismo importe.
        $sale = Sale::findOrFail($action->resultado->venta_id);
        $this->assertSame(1, CurrentAcount::where('sale_id', $sale->id)->where('debe', $sale->total)->count());
        Http::assertNothingSent();
        $this->assertFalse(AiTokenUsage::where('referencia_id', $answer->id)->where('proceso', 'chat_mensaje')->exists());
        $this->assertStringContainsString('Venta N° ' . $sale->num, $answer->contenido);
        $this->assertStringContainsString(FormatoIaHelper::monto((float) $sale->total), $answer->contenido);
        $this->assertStringNotContainsString('/sale/pdf/', $answer->contenido);
        Event::assertDispatched(ChatIaMensajeActualizado::class);

        // Reintentar el mismo trabajo ya listo no vuelve a confirmar ni llama al modelo.
        (new ResponderMensajeChatIaJob($answer->id))->handle();
        $this->assertSame(1, CurrentAcount::where('sale_id', $sale->id)->where('debe', $sale->total)->count());
        Http::assertNothingSent();
    }

    /** Si el PDF era parte del pedido de presupuesto, sigue llegando al confirmar con un sí solo. */
    public function test_presupuesto_a_consumidor_final_con_pdf_pedido_antes_del_si(): void
    {
        // El archivo se pidió al hacer el presupuesto, no en el mensaje que confirma.
        list($conversation, $clarification) = $this->vuelta('Ponele consumidor final y pasame en PDF.');
        $clarification->forceFill(['estado' => 'listo', 'contenido' => '¿Querés el cable reforzado o normal?'])->save();
        list(, $action) = $this->propose('presupuesto', 'Normal está bien.', AiMessage::CANAL_WHATSAPP, $conversation);
        $answer = $this->confirm($conversation, 'Sí');
        $action->refresh();

        $this->assertSame('listo', $answer->estado);
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $action->estado);

        // El PDF es el del presupuesto confirmado y la URL abre con su token.
        $budget = Budget::findOrFail($action->resultado->presupuesto_id);
        Http::assertNothingSent();
        $this->assertStringContainsString('Presupuesto N° ' . $budget->num, $answer->contenido);
        $this->assertStringContainsString(FormatoIaHelper::monto((float) $budget->total), $answer->contenido);
        $this->assertMatchesRegularExpression('~/budget/pdf/' . $budget->id . '/1/0\?[^\s]*\bt=[^\s]+~', $answer->contenido);
    }

    /**
     * Un pedido adicional o un canal distinto conservan el flujo del modelo.
     *
     * @param  string  $channel
     * @param  string  $request
     * @param  bool  $expect_confirmed  Si el sí corresponde a una confirmación automática fuera de WhatsApp.
     * @dataProvider turnsWithModel
     */
    public function test_los_turnos_fuera_del_atajo_siguen_con_modelo(string $channel, string $request, bool $expect_confirmed): void
    {
        // Cada ejemplo parte de la misma propuesta para comparar el comportamiento del canal y del mensaje.
        list($conversation, $action) = $this->propose('presupuesto', 'Presupuesto a consumidor final.', $channel);
        $answer = $this->confirm($conversation, $request, $channel);

        $this->assertSame('listo', $answer->estado);
        Http::assertSent(static function ($http_request) {
            return strpos($http_request->url(), 'api.deepseek.com') !== false;
        });
        $this->assertTrue(AiTokenUsage::where('referencia_id', $answer->id)->where('proceso', 'chat_mensaje')->exists());
        $this->assertSame($expect_confirmed ? AiMessageAction::ESTADO_CONFIRMADA : AiMessageAction::ESTADO_PROPUESTA, $action->fresh()->estado);
    }

    /** @return array  Turnos que aún requieren el camino normal del modelo. */
    public function turnsWithModel(): array
    {
        return [
            'pide_pdf_en_el_si' => [AiMessage::CANAL_WHATSAPP, 'Sí, registralo y pasame el PDF.', false],
            'agrega_una_alarma' => [AiMessage::CANAL_WHATSAPP, 'Sí, registralo y poné una alarma para mañana.', false],
            'corrige_el_pedido' => [AiMessage::CANAL_WHATSAPP, 'Sí, pero cambiale la cantidad a 2.', false],
            'no_es_confirmacion' => [AiMessage::CANAL_WHATSAPP, '¿Dale?', false],
            'chat_del_sistema' => [AiMessage::CANAL_SISTEMA, 'Sí', true],
        ];
    }

    /** El modelo conserva sus herramientas si la confirmación agrega otro pedido de PDF. */
    public function test_whatsapp_si_y_pdf_confirmado_por_el_modelo_con_herramientas_reales(): void
    {
        // La oportunidad de armar el PDF es nueva: el dueño lo pide junto con el sí.
        list($conversation, $action) = $this->propose('presupuesto', 'Presupuesto a consumidor final.');
        $step = 0;

        // El proveedor es falso, pero el servicio ejecuta las dos herramientas de verdad.
        Http::swap(new HttpFactorySinSalida(app("events")));
        Http::fake(function () use (&$step, $action, $conversation) {
            $step++;
            if ($step === 1) {
                $block = ['type' => 'tool_use', 'id' => 'confirmar', 'name' => 'confirmar_carga_pendiente', 'input' => ['tarjeta_id' => $action->id]];
            } else {
                $number = $action->fresh()->resultado->numero;
                $block = $step === 2
                    ? ['type' => 'tool_use', 'id' => 'pdf', 'name' => 'consultar_link_de_pdf', 'input' => ['tipo' => 'presupuesto', 'numero' => $number]]
                    : ['type' => 'text', 'text' => 'Acá tenés el PDF: ' . LinkDePdfIaHelper::link($this->dueno->id, $conversation, 'presupuesto', $number)['link']];
            }

            return Http::response([
                'model' => 'deepseek-test',
                'stop_reason' => $step < 3 ? 'tool_use' : 'end_turn',
                'content' => [$block],
                'usage' => ['input_tokens' => 17, 'output_tokens' => 8],
            ]);
        });

        // Al guardar el turno, el modelo ya confirmó y entregó el comprobante solicitado.
        $answer = $this->confirm($conversation, 'Sí, registralo y pasame el PDF.');
        $action->refresh();

        $this->assertSame('listo', $answer->estado);
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $action->estado);
        $this->assertSame(3, $step);
        $this->assertStringContainsString('/budget/pdf/' . $action->resultado->presupuesto_id . '/1/0', $answer->contenido);
    }

    /** Si se pidió una factura junto con la venta, el modelo conserva ese pendiente aunque el sí sea corto. */
    public function test_whatsapp_si_con_factura_pedida_en_el_turno_anterior(): void
    {
        // El documento fiscal se prepara después de tener la venta registrada.
        list($conversation, $action) = $this->propose('venta', 'Registrame tres cables a cuenta corriente y facturalo.');
        $answer = $this->confirm($conversation, 'Sí');

        $this->assertSame('listo', $answer->estado);
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $action->fresh()->estado);
        Http::assertSent(static function ($http_request) {
            return strpos($http_request->url(), 'api.deepseek.com') !== false;
        });
    }

    /** Un PDF de la operación anterior no se reemplaza por el PDF de la venta recién hecha. */
    public function test_whatsapp_pdf_de_otra_operacion_se_interpreta_con_el_modelo(): void
    {
        // Los dos pedidos son distintos aunque llegaron en un mismo mensaje.
        list($conversation, $action) = $this->propose('venta', 'Registrame tres cables a cuenta corriente. Sobre la anterior, pasame el PDF.');
        $answer = $this->confirm($conversation, 'Sí');

        $this->assertSame('listo', $answer->estado);
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $action->fresh()->estado);
        Http::assertSent(static function ($http_request) {
            return strpos($http_request->url(), 'api.deepseek.com') !== false;
        });
        $this->assertStringNotContainsString('/sale/pdf/' . $action->fresh()->resultado->venta_id, $answer->contenido);
    }

    /**
     * Un presupuesto pasa a venta y conserva la factura pendiente del pedido original.
     *
     * @param  string  $invoice_request  Cómo pidió la persona seguir con la factura.
     * @dataProvider invoiceRequests
     */
    public function test_whatsapp_si_a_la_conversion_del_presupuesto_sigue_la_factura_pedida(string $invoice_request): void
    {
        // El presupuesto que está por pasar a venta tiene una cuenta corriente para registrar esa venta.
        $client = Client::where('user_id', $this->dueno->id)->where('name', 'Consumidor Final')->firstOrFail();
        CreditAccount::create([
            'user_id' => $this->dueno->id, 'model_name' => 'client', 'model_id' => $client->id, 'moneda_id' => 1, 'saldo' => 0,
        ]);
        list($budget_conversation, $budget_action) = $this->propose('presupuesto', 'Presupuesto a consumidor final.');
        $this->confirm($budget_conversation, 'Sí');

        // El sí de este nuevo turno confirma la conversión, y el pedido de facturación sigue pendiente.
        $budget = Budget::findOrFail($budget_action->fresh()->resultado->presupuesto_id);
        list($conversation, $proposal) = $this->vuelta('Confirmá el presupuesto ' . $budget->num . ' y ' . $invoice_request . '.');
        $tool_result = $this->herramienta($conversation, $proposal, 'proponer_accion_de_pantalla', [
            'metodo' => 'POST',
            'ruta' => 'api/budget/{id}/confirmar',
            'parametros' => ['id' => $budget->id],
            'descripcion' => 'Confirmar el presupuesto',
        ]);
        $this->assertTrue($tool_result['ok'], json_encode($tool_result));
        $proposal->forceFill(['estado' => 'listo', 'contenido' => '¿Confirmo ese presupuesto?'])->save();
        $answer = $this->confirm($conversation, 'Sí');

        $this->assertSame('listo', $answer->estado);
        $this->assertSame(1, Sale::where('budget_id', $budget->id)->count());
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, AiMessageAction::findOrFail($tool_result['tarjeta_id'])->estado);
        Http::assertSent(static function ($http_request) {
            return strpos($http_request->url(), 'api.deepseek.com') !== false;
        });
    }

    /** @return array Variantes del mismo pedido de facturar después de convertir el presupuesto. */
    public function invoiceRequests(): array
    {
        return [
            'facturalo' => ['facturalo'],
            'haceme_la_factura_a' => ['haceme la factura A'],
            'generame_la_factura' => ['generame la factura'],
        ];
    }

    /** Un pedido de PDF retirado durante la aclaración no reaparece por confirmar el presupuesto. */
    public function test_whatsapp_el_si_no_entrega_un_pdf_que_se_revoco(): void
    {
        // El pedido original incluye el PDF y la persona lo retira antes de ver la propuesta.
        list($conversation, $clarification) = $this->vuelta('Presupuesto a consumidor final y pasame el PDF.');
        $clarification->forceFill(['estado' => 'listo', 'contenido' => '¿Querés el cable reforzado o normal?'])->save();
        list(, $action) = $this->propose('presupuesto', 'Normal. No hace falta el PDF.', AiMessage::CANAL_WHATSAPP, $conversation);
        $answer = $this->confirm($conversation, 'Sí');

        $this->assertSame('listo', $answer->estado);
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $action->fresh()->estado);
        Http::assertNothingSent();
        $this->assertStringNotContainsString('/budget/pdf/', $answer->contenido);
    }

    /** Si la carga se rechaza después del sí, la respuesta conserva el motivo sin llamar al modelo. */
    public function test_whatsapp_un_rechazo_de_ejecucion_no_inventa_una_carga(): void
    {
        // El comercio tenía presupuestos al armar la propuesta, pero los pierde antes de ejecutarla.
        list($conversation, $action) = $this->propose('presupuesto', 'Presupuesto a consumidor final.');
        $this->sacar_extension('budgets');
        $before = Budget::where('user_id', $this->dueno->id)->count();

        // El trabajo devuelve el rechazo del ejecutor como respuesta del turno.
        $answer = $this->confirm($conversation, 'Sí');
        $action->refresh();

        $this->assertSame('listo', $answer->estado);
        $this->assertNotSame(AiMessageAction::ESTADO_CONFIRMADA, $action->estado);
        $this->assertSame($before, Budget::where('user_id', $this->dueno->id)->count());
        Http::assertNothingSent();
        $this->assertStringContainsString('Presupuestos', $answer->contenido);
    }

    /** Un «sí a todo» reconocido por el sistema cuenta cada alta de la cadena sin usar IA. */
    public function test_whatsapp_si_a_todo_responde_por_toda_la_cadena(): void
    {
        // Ambas propuestas son del último mensaje y de los tipos compatibles con la cadena.
        list($conversation, $assistant) = $this->vuelta('Dá de alta al cliente y al proveedor.');
        $client = $this->herramienta($conversation, $assistant, 'proponer_alta', [
            'entidad' => 'client', 'datos' => ['name' => 'Cliente prueba cadena'],
        ]);
        $supplier = $this->herramienta($conversation, $assistant, 'proponer_alta', [
            'entidad' => 'provider', 'datos' => ['name' => 'Proveedor prueba cadena'],
        ]);
        $this->assertTrue($client['ok'], json_encode($client));
        $this->assertTrue($supplier['ok'], json_encode($supplier));
        $assistant->forceFill(['estado' => 'listo', 'contenido' => 'Preparé las dos altas. ¿Las registro?'])->save();

        // El sí del usuario se procesa por el camino de la cadena existente.
        $answer = $this->confirm($conversation, 'Sí a todo');

        $this->assertSame('listo', $answer->estado);
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, AiMessageAction::findOrFail($client['tarjeta_id'])->estado);
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, AiMessageAction::findOrFail($supplier['tarjeta_id'])->estado);
        Http::assertNothingSent();
        $this->assertStringContainsString('Cliente prueba cadena', $answer->contenido);
        $this->assertStringContainsString('Proveedor prueba cadena', $answer->contenido);
    }
}
