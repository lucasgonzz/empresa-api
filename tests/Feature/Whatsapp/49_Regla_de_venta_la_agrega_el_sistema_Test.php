<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión agente-regla-de-venta — la regla de venta la agrega el SISTEMA, literal, cuando el modelo marca
 * [CONSULTA:regla de venta] (CA4 a CA9).
 *
 * El sistema saca esa marca del texto ANTES de procesar las marcas de seguimiento (por eso NO deriva ni deja «Consulta
 * pendiente») y agrega al final el bloque «Nuestra regla de venta:\n<regla tal cual>», separado por una línea en
 * blanco del texto del modelo, después del filtro de cotizaciones y del bloque de envío.
 *
 * 🔴 Estado esperado en el commit de tests (sin la columna ni el código):
 *   - ROJOS por la columna ausente (`Unknown column 'sales_rule'`) al armar el fixture: todos los casos que cargan
 *     la regla de venta (CA4, CA5, CA6, CA7 y CA9).
 *   - GUARDA que ya pasa hoy y queda explícita: CA8 (sin regla la marca se comporta como en develop; ni siquiera
 *     toca la columna nueva).
 *
 * El armado es el de `46_Regla_de_envio_la_agrega_el_sistema_Test` (job real con la IA falsa). `Queue::fake()` por la
 * misma razón que 45 y 46.
 *
 * PHP 7.4.
 */
class Regla_de_venta_la_agrega_el_sistema_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Regla literal del dueño de Truvari (chat 73, 30/11/2026). */
    const REGLA = 'En todo lo que se refiere vinos y espumantes, los comercializamos por caja cerrada únicamente.';

    /** Regla en dos renglones (fija los saltos de línea byte a byte). */
    const REGLA_RENGLONES = "Vinos y espumantes: por caja cerrada únicamente.\nEl resto de los productos, por unidad.";

    /** Regla de envío de prueba (la de 46_). */
    const REGLA_ENVIO = "Envío sin cargo en Córdoba capital con compras desde \$80.000.\nEn Córdoba capital, para compras de menos de \$80.000, el envío cuesta \$7.000.\nA La Calera, Villa Allende y Carlos Paz se suma el peaje.";

    /** Encabezado fijo del bloque de venta. */
    const ENCABEZADO = 'Nuestra regla de venta:';

    /** Encabezado fijo del bloque de envío. */
    const ENCABEZADO_ENVIO = 'Nuestra regla de envío:';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var string Lo que contesta el modelo. */
    protected $texto_de_la_ia = 'Claro, te cuento.';

    /**
     * Dueño con la extensión de agentes, config sin reglas (filtro de envío apagado) y la IA falsa.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp F49',
            'company_name' => 'Vinoteca F49',
            'email'        => 'whatsapp-f49-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-f49',
            'phone_number_id'          => '5491100000049',
            'webhook_secret'           => 'secreto-f49',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'    => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.anthropic.com/*' => function ($request) {
                return Http::response([
                    'model'   => 'claude-de-prueba',
                    'content' => [['type' => 'text', 'text' => $this->texto_de_la_ia]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /**
     * Carga la regla de venta directo en la base (null = sin regla). Falla con «Unknown column 'sales_rule'» mientras
     * la migración no exista: es el motivo esperado del rojo.
     *
     * @param  string|null  $regla
     * @return void
     */
    protected function cargar_regla_de_venta($regla)
    {
        WhatsappBotConfig::where('id', $this->config->id)->update(['sales_rule' => $regla]);
    }

    /**
     * Carga la regla de envío y el flag del filtro de cotizaciones.
     *
     * @param  string|null  $regla
     * @param  bool  $flag
     * @return void
     */
    protected function cargar_regla_de_envio($regla, $flag = false)
    {
        $this->config->shipping_rule            = $regla;
        $this->config->derivar_cotizacion_envio = $flag;
        $this->config->save();
    }

    /**
     * El bloque de venta que agrega el sistema: encabezado fijo más la regla tal cual.
     *
     * @param  string  $regla
     * @return string
     */
    protected function bloque($regla = self::REGLA)
    {
        return self::ENCABEZADO . "\n" . $regla;
    }

    /**
     * El bloque de envío que agrega el sistema.
     *
     * @return string
     */
    protected function bloque_envio()
    {
        return self::ENCABEZADO_ENVIO . "\n" . self::REGLA_ENVIO;
    }

    /**
     * Chat nuevo con una lista de mensajes entrantes sin responder.
     *
     * @param  array<int, string>  $textos
     * @return \App\Models\WhatsappChat
     */
    protected function chat_con($textos)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        foreach ($textos as $texto) {
            $this->mensaje($chat, 'in', $texto);
        }

        return $chat;
    }

    /**
     * Agrega un mensaje al chat y bumpea el token de debounce.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @param  string  $direccion  'in' | 'out'
     * @param  string  $texto
     * @return void
     */
    protected function mensaje(WhatsappChat $chat, $direccion, $texto)
    {
        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => $direccion,
            'source'           => $direccion === 'in' ? 'cliente' : 'ia',
            'body'             => $texto,
        ]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /**
     * Corre el job y devuelve la respuesta guardada (la saliente más nueva).
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return \App\Models\WhatsappChatMessage
     */
    protected function correr_job(WhatsappChat $chat)
    {
        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)
            ->where('direction', 'out')
            ->orderBy('id', 'DESC')
            ->first();

        $this->assertNotNull($mensaje, 'El job tenía que dejar una respuesta.');

        return $mensaje;
    }

    /**
     * Charla nueva donde el cliente pregunta por la forma de venta, la corre con el texto dado del modelo y devuelve la
     * respuesta. Antes da por enviada la respuesta anterior (el job se omite si hay una esperando).
     *
     * @param  string  $texto_del_modelo
     * @return \App\Models\WhatsappChatMessage
     */
    protected function responder_con($texto_del_modelo)
    {
        WhatsappChatMessage::query()->update(['ai_status' => null]);
        $this->texto_de_la_ia = $texto_del_modelo;

        return $this->correr_job($this->chat_con(['¿Sí o sí es por caja o me pueden vender 2 botellas?']));
    }

    /**
     * Charla donde el bloque de venta ya salió: el cliente preguntó, el agente contestó con el bloque, y después hubo
     * `$salientes_despues` salientes más y un entrante nuevo sin responder.
     *
     * @param  int  $salientes_despues  Cuántos salientes comunes siguieron al que lleva el bloque.
     * @return \App\Models\WhatsappChat
     */
    protected function chat_con_bloque_ya_enviado($salientes_despues)
    {
        $chat = $this->chat_con(['¿Sí o sí es por caja?']);
        $this->mensaje($chat, 'out', "Te cuento.\n\n" . $this->bloque());

        for ($i = 1; $i <= $salientes_despues; $i++) {
            $this->mensaje($chat, 'out', 'Respuesta común ' . $i);
        }

        $this->mensaje($chat, 'in', 'Gracias, ¿y el Malbec 2021?');

        return $chat;
    }

    /* ------------------------------------------------------------------------------------------------
     | CA4 · el sistema agrega la regla literal
     | ------------------------------------------------------------------------------------------------ */

    /**
     * 🔴 CA4 — Con la regla cargada y la marca del modelo, el mensaje es el bloque literal (si el modelo sólo marcó) o
     * el texto del modelo, una línea en blanco y el bloque. Con la regla en dos renglones salen byte a byte.
     *
     * @group whatsapp
     * @test
     */
    public function test_la_marca_agrega_la_regla_literal()
    {
        $this->cargar_regla_de_venta(self::REGLA);

        $solo_marca = $this->responder_con('[CONSULTA:regla de venta]');
        $this->assertSame($this->bloque(), $solo_marca->body, 'Sólo marca: el cuerpo es el bloque.');

        $con_texto = $this->responder_con("Sí, tenemos Malbec.\n[CONSULTA:regla de venta]");
        $this->assertSame("Sí, tenemos Malbec.\n\n" . $this->bloque(), $con_texto->body);

        // La regla en dos renglones sale con sus saltos de línea intactos.
        $this->cargar_regla_de_venta(self::REGLA_RENGLONES);
        $renglones = $this->responder_con("Sí, tenemos Malbec.\n[CONSULTA:regla de venta]");
        $this->assertSame("Sí, tenemos Malbec.\n\n" . $this->bloque(self::REGLA_RENGLONES), $renglones->body);
    }

    /**
     * 🔴 CA4 — Variantes de la marca (mayúsculas/minúsculas, markdown alrededor, detalle extra, en medio del texto,
     * sin el corchete de cierre): ninguna queda a la vista y el cuerpo termina en el bloque, una sola vez.
     * Sin marca no hay bloque, aunque el cliente pregunte por la forma de venta.
     *
     * @group whatsapp
     * @test
     */
    public function test_variantes_de_la_marca_no_quedan_a_la_vista()
    {
        $this->cargar_regla_de_venta(self::REGLA);

        $variantes = [
            "Sí, tenemos Malbec.\n[consulta: Regla de venta]",
            "Sí, tenemos Malbec.\n*[CONSULTA:regla de venta de vinos]*",
            "Sí, tenemos Malbec.\n[CONSULTA:regla de venta]\nAvisame si querés algo más.",
            'Sí, tenemos Malbec. [CONSULTA:regla de venta',
        ];

        foreach ($variantes as $texto_del_modelo) {
            $mensaje = $this->responder_con($texto_del_modelo);

            $this->assertStringEndsWith($this->bloque(), $mensaje->body, 'Termina en el bloque: ' . $texto_del_modelo);
            $this->assertSame(1, substr_count($mensaje->body, self::ENCABEZADO), 'Un solo bloque: ' . $texto_del_modelo);
            $this->assertStringNotContainsString('CONSULTA', $mensaje->body, 'La marca no queda a la vista: ' . $texto_del_modelo);
            $this->assertStringNotContainsString('[', $mensaje->body, 'Sin corchetes sueltos: ' . $texto_del_modelo);
            $this->assertStringStartsWith('Sí, tenemos Malbec.', $mensaje->body, 'El texto del modelo se conserva: ' . $texto_del_modelo);
        }

        // Sin marca: el cliente pregunta por la forma de venta pero el modelo no marcó. Sin bloque.
        $sin_marca = $this->responder_con('Sí, tenemos Malbec.');
        $this->assertSame('Sí, tenemos Malbec.', $sin_marca->body, 'Sin marca no hay bloque.');
    }

    /**
     * 🔴 CA4 — Sin marca no hay bloque (con la regla cargada). Fija también que un cliente que NO pregunta por la forma
     * de venta no recibe la regla.
     *
     * @group whatsapp
     * @test
     */
    public function test_sin_marca_no_hay_bloque()
    {
        $this->cargar_regla_de_venta(self::REGLA);

        $mensaje = $this->responder_con('Sí, tenemos Malbec.');

        $this->assertSame('Sí, tenemos Malbec.', $mensaje->body);
        $this->assertNull($mensaje->ai_follow_up);
    }

    /* ------------------------------------------------------------------------------------------------
     | CA5 · no deriva ni avisa de más
     | ------------------------------------------------------------------------------------------------ */

    /**
     * 🔴 CA5 — La marca de venta NO deriva: el mensaje queda sin seguimiento (ni «Consulta pendiente» ni nota) en
     * todos los casos de CA4.
     *
     * @group whatsapp
     * @test
     */
    public function test_la_marca_de_venta_no_deriva()
    {
        $this->cargar_regla_de_venta(self::REGLA);

        $textos = [
            '[CONSULTA:regla de venta]',
            "Sí, tenemos Malbec.\n[CONSULTA:regla de venta]",
            "Sí, tenemos Malbec.\n*[CONSULTA:regla de venta de vinos]*",
            'Sí, tenemos Malbec. [CONSULTA:regla de venta',
        ];

        foreach ($textos as $texto_del_modelo) {
            $mensaje = $this->responder_con($texto_del_modelo);

            $this->assertStringEndsWith($this->bloque(), $mensaje->body, $texto_del_modelo);
            $this->assertNull($mensaje->ai_follow_up, 'No deriva: ' . $texto_del_modelo);
            $this->assertNull($mensaje->ai_follow_up_note, 'Sin nota: ' . $texto_del_modelo);
        }
    }

    /**
     * 🔴 CA5 — Si el modelo marca ADEMÁS un pedido o otra consulta, esa marca se conserva (la de venta no ocupa el único
     * lugar de seguimiento) y el bloque va igual, en cualquier orden.
     *
     * @group whatsapp
     * @test
     */
    public function test_pedido_y_otra_consulta_se_conservan()
    {
        $this->cargar_regla_de_venta(self::REGLA);

        // Pedido + marca de venta.
        $pedido = $this->responder_con("Anoto 2 cajas de Malbec.\n[PEDIDO:2 cajas de Malbec]\n[CONSULTA:regla de venta]");
        $this->assertSame('pedido', $pedido->ai_follow_up);
        $this->assertSame('2 cajas de Malbec', $pedido->ai_follow_up_note);
        $this->assertStringEndsWith($this->bloque(), $pedido->body);

        // Otra consulta + marca de venta, en los dos órdenes.
        $ordenes = [
            "[CONSULTA:regla de venta]\n[CONSULTA:si hay stock del Rosé]",
            "[CONSULTA:si hay stock del Rosé]\n[CONSULTA:regla de venta]",
        ];

        foreach ($ordenes as $texto_del_modelo) {
            $mensaje = $this->responder_con($texto_del_modelo);

            $this->assertSame('consulta', $mensaje->ai_follow_up, $texto_del_modelo);
            $this->assertSame('si hay stock del Rosé', $mensaje->ai_follow_up_note, $texto_del_modelo);
            $this->assertStringEndsWith($this->bloque(), $mensaje->body, $texto_del_modelo);
            $this->assertStringNotContainsString('CONSULTA', $mensaje->body, $texto_del_modelo);
        }
    }

    /* ------------------------------------------------------------------------------------------------
     | CA6 · «lo consulto» con regla
     | ------------------------------------------------------------------------------------------------ */

    /**
     * 🔴 CA6 — El modelo escribe «lo consulto y te confirmo» junto a la marca de venta. Si el bloque sale en esa
     * respuesta, la consulta de la red de seguridad se descarta (el bloque ya contesta). Si el bloque NO sale porque
     * ya había salido en los últimos 10 salientes, la consulta queda (ante la duda, derivar).
     *
     * @group whatsapp
     * @test
     */
    public function test_lo_consulto_con_bloque_no_deriva_y_sin_bloque_si()
    {
        $this->cargar_regla_de_venta(self::REGLA);

        // Con bloque: texto del modelo intacto + bloque, sin derivación.
        $con_bloque = $this->responder_con("Lo consulto y te confirmo.\n[CONSULTA:regla de venta]");
        $this->assertSame("Lo consulto y te confirmo.\n\n" . $this->bloque(), $con_bloque->body);
        $this->assertNull($con_bloque->ai_follow_up, 'El bloque ya contesta: no se deriva.');

        // Sin bloque (ya salió en los últimos 10): el texto queda y la consulta también.
        WhatsappChatMessage::query()->update(['ai_status' => null]);
        $this->texto_de_la_ia = "Lo consulto y te confirmo.\n[CONSULTA:regla de venta]";
        $sin_bloque = $this->correr_job($this->chat_con_bloque_ya_enviado(0));
        $this->assertSame('Lo consulto y te confirmo.', $sin_bloque->body, 'Ya salió: no se repite.');
        $this->assertSame('consulta', $sin_bloque->ai_follow_up, 'Sin bloque, el «lo consulto» sigue derivando.');
    }

    /* ------------------------------------------------------------------------------------------------
     | CA7 · no se repite
     | ------------------------------------------------------------------------------------------------ */

    /**
     * 🔴 CA7 — Con el bloque en uno de los últimos 10 salientes no se repite si el modelo escribió algo más; si el
     * modelo sólo marcó, se agrega igual (nunca silencio: el job no manda nada con cuerpo vacío). Con el bloque 11
     * salientes atrás se agrega de nuevo.
     *
     * @group whatsapp
     * @test
     */
    public function test_no_se_repite_en_los_ultimos_diez_salvo_cuerpo_vacio()
    {
        $this->cargar_regla_de_venta(self::REGLA);

        // El bloque es el décimo saliente contando desde el más nuevo (lo siguen 9): sigue dentro de los últimos 10.
        $this->texto_de_la_ia = "Sí, tenemos Malbec.\n[CONSULTA:regla de venta]";
        $con_texto = $this->correr_job($this->chat_con_bloque_ya_enviado(9));
        $this->assertSame('Sí, tenemos Malbec.', $con_texto->body, 'Ya salió en los últimos 10: no se repite.');
        $this->assertNull($con_texto->ai_follow_up, 'Sin otra marca ni «lo consulto»: sin seguimiento.');

        // Sólo la marca: el cuerpo quedaría vacío, así que el bloque sale igual (nunca silencio).
        WhatsappChatMessage::query()->update(['ai_status' => null]);
        $this->texto_de_la_ia = '[CONSULTA:regla de venta]';
        $solo_marca = $this->correr_job($this->chat_con_bloque_ya_enviado(9));
        $this->assertSame($this->bloque(), $solo_marca->body, 'Cuerpo vacío: se agrega aunque ya haya salido.');

        // Once salientes atrás: fuera de la ventana, se agrega de nuevo.
        WhatsappChatMessage::query()->update(['ai_status' => null]);
        $this->texto_de_la_ia = "Sí, tenemos Malbec.\n[CONSULTA:regla de venta]";
        $fuera = $this->correr_job($this->chat_con_bloque_ya_enviado(10));
        $this->assertSame("Sí, tenemos Malbec.\n\n" . $this->bloque(), $fuera->body, 'Fuera de los últimos 10: vuelve a salir.');
    }

    /**
     * 🔴 CA7 — Dos marcas de venta en la misma respuesta agregan UN solo bloque.
     *
     * @group whatsapp
     * @test
     */
    public function test_dos_marcas_un_bloque()
    {
        $this->cargar_regla_de_venta(self::REGLA);

        $mensaje = $this->responder_con("Te cuento.\n[CONSULTA:regla de venta]\n[CONSULTA:regla de venta]");

        $this->assertSame(1, substr_count($mensaje->body, self::ENCABEZADO), 'Un solo bloque aunque haya dos marcas.');
        $this->assertSame("Te cuento.\n\n" . $this->bloque(), $mensaje->body);
        $this->assertNull($mensaje->ai_follow_up);
    }

    /* ------------------------------------------------------------------------------------------------
     | CA8 · regla vacía = hoy (GUARDA: ya pasa en develop)
     | ------------------------------------------------------------------------------------------------ */

    /**
     * Guarda CA8 — Sin regla de venta la marca se comporta como en develop: «lo consulto» + marca deriva con la nota
     * «regla de venta», un texto común sale tal cual y ningún cuerpo trae el encabezado del bloque. No toca la
     * columna nueva, por eso ya pasa hoy y queda como guarda de «vacío = comportamiento actual».
     *
     * @group whatsapp
     * @test
     */
    public function test_sin_regla_la_marca_se_comporta_como_hoy()
    {
        $consulta = $this->responder_con("Lo consulto y te confirmo.\n[CONSULTA:regla de venta]");
        $this->assertSame('Lo consulto y te confirmo.', $consulta->body);
        $this->assertSame('consulta', $consulta->ai_follow_up);
        $this->assertSame('regla de venta', $consulta->ai_follow_up_note, 'La nota es la que escribió el modelo, como en develop.');
        $this->assertStringNotContainsString(self::ENCABEZADO, $consulta->body);

        $comun = $this->responder_con('Sí, tenemos Malbec.');
        $this->assertSame('Sí, tenemos Malbec.', $comun->body);
        $this->assertNull($comun->ai_follow_up);
        $this->assertStringNotContainsString(self::ENCABEZADO, $comun->body);
    }

    /* ------------------------------------------------------------------------------------------------
     | CA9 · convive con la regla de envío
     | ------------------------------------------------------------------------------------------------ */

    /**
     * 🔴 CA9 — Con las dos reglas cargadas (flag apagado): las dos marcas, en cualquier orden, dan el bloque de envío y
     * después el de venta; el seguimiento es el de hoy para el envío (consulta «cotizar envío y total»). Sólo la de
     * venta da su bloque y no deriva; sólo la de envío da su bloque y deriva, como fija 46_.
     *
     * @group whatsapp
     * @test
     */
    public function test_convive_con_la_regla_de_envio()
    {
        $this->cargar_regla_de_envio(self::REGLA_ENVIO, false);
        $this->cargar_regla_de_venta(self::REGLA);

        $ordenes = [
            "[CONSULTA:cotizar envío y total]\n[CONSULTA:regla de venta]",
            "[CONSULTA:regla de venta]\n[CONSULTA:cotizar envío y total]",
        ];

        foreach ($ordenes as $texto_del_modelo) {
            $mensaje = $this->responder_con($texto_del_modelo);

            $this->assertSame($this->bloque_envio() . "\n\n" . $this->bloque(), $mensaje->body, $texto_del_modelo);
            $this->assertSame('consulta', $mensaje->ai_follow_up, $texto_del_modelo);
            $this->assertSame('cotizar envío y total', $mensaje->ai_follow_up_note, $texto_del_modelo);
        }

        // Sólo la marca de venta: su bloque, sin derivar.
        $solo_venta = $this->responder_con('[CONSULTA:regla de venta]');
        $this->assertSame($this->bloque(), $solo_venta->body);
        $this->assertNull($solo_venta->ai_follow_up);

        // Sólo la marca de envío: su bloque y deriva, como hoy.
        $solo_envio = $this->responder_con('[CONSULTA:cotizar envío y total]');
        $this->assertSame($this->bloque_envio(), $solo_envio->body);
        $this->assertSame('consulta', $solo_envio->ai_follow_up);
    }

    /**
     * 🔴 CA9 — El bloque de venta no pasa por el filtro de cotizaciones: con el flag prendido y una regla que habla de
     * un monto y de envío sin cargo, sale tal cual (se agrega después del filtro).
     *
     * @group whatsapp
     * @test
     */
    public function test_el_bloque_de_venta_no_pasa_por_el_filtro()
    {
        $regla = 'Compra mínima $50.000 con envío sin cargo.';
        $this->cargar_regla_de_envio(null, true);
        $this->cargar_regla_de_venta($regla);

        $mensaje = $this->responder_con('[CONSULTA:regla de venta]');

        $this->assertSame("Nuestra regla de venta:\nCompra mínima \$50.000 con envío sin cargo.", $mensaje->body, 'El bloque no se filtra aunque traiga importes.');
    }
}
