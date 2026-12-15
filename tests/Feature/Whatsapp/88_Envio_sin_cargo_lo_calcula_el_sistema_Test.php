<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappFreeShippingHelper;
use App\Http\Controllers\Helpers\WhatsappOrderTotalHelper;
use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Article;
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
use Illuminate\Support\Str;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261215-b (R9, D3) — lo que le falta a un pedido para el envío sin cargo lo calcula el SISTEMA.
 *
 * 🔴 EL CASO REAL (Truvari, chat 81, prueba de Fernando): con un pedido de $75.000 y la regla «Envío sin cargo: Pedidos que superen los $80.000»,
 * el cliente preguntó tres veces «qué artículo puedo sumar para llegar al monto sin costo de envío» y el agente ofreció productos de $22.000 a
 * $134.000: el modelo no calcula lo que falta ni busca por precio, y si dijera «te faltan $5.000» el filtro de cotizaciones podría borrarlo.
 *
 * Contrato: si el cliente pregunta qué sumar para llegar al envío sin cargo y la regla trae un monto claro, el sistema agrega (después del filtro y
 * antes de «Detalle del pedido:») cuánto falta, la regla literal, hasta 4 artículos con stock que lo cubren (los más baratos) y, si el cliente nombró
 * una zona especial, su renglón de la regla. Ante la menor duda de lectura NO calcula y el turno sigue como siempre.
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 *
 * @group whatsapp
 */
class Test88_Envio_sin_cargo_lo_calcula_el_sistema_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** La regla real de Truvari, con los espacios invisibles (U+200B) que trae la que se pegó del celular. */
    const REGLA_TRUVARI = "🚚 INFORMACION SOBRE ENVIOS \n\n\u{200B}1. Entregas en Ciudad de Córdoba y Alrededores:\n\u{200B}Días: Miércoles y viernes por la tarde; sábados de 10:00 a 14:00 hrs.\n\u{200B}Costo: \$7.000 pesos para pedidos que no superen los \$80.000 pesos.\n\u{200B}Envío sin cargo: Pedidos que superen los \$80.000 pesos en Ciudad de Córdoba y alrededores.\n\u{200B}Zonas especiales (Villa Allende, Carlos Paz, Intercountry, La Calera): Se cobra el costo de peaje vigente.\n\u{200B}2. Envíos al Interior y Resto del País:\n\u{200B}Servicio: Gestionados a través de Andreani.\n\u{200B}Costo: Se calcula una vez definido el pedido con el cliente.\n\u{200B}3. Retiro por Depósito:\n\u{200B}Modalidad: Disponible para clientes con inconvenientes de horario o recepción.\n\u{200B}Coordinación: Requiere definir el pedido con anticipación y coordinar día y horario de retiro.";

    /** El renglón de la regla con el monto, tal como sale (sin el espacio invisible). */
    const RENGLON_DEL_MONTO = 'Envío sin cargo: Pedidos que superen los $80.000 pesos en Ciudad de Córdoba y alrededores.';

    /** El renglón de las zonas especiales, tal como sale. */
    const RENGLON_DE_ZONAS = 'Zonas especiales (Villa Allende, Carlos Paz, Intercountry, La Calera): Se cobra el costo de peaje vigente.';

    /** Los tres textos reales del cliente (mensajes 538, 540 y 547 del chat 81). */
    const PREGUNTAS_REALES = [
        'QUE ARTICULO PUEDO SUMAR PARA LLEGAR AL MONTO SIN COSTO DE ENVIO',
        'que productor puedo sumar para llegar al monto minimo de envio sin costo',
        'que producto puedo sumar para llegar al monto minimo de compra',
    ];

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var string Lo que contesta el modelo. */
    protected $texto_de_la_ia = '';

    /** @var array Los cuerpos que salieron hacia el modelo, en orden. */
    protected $payloads = [];

    /** @var array<string,Article> Los artículos del caso por clave. */
    protected $a = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->texto_de_la_ia = "Con gusto te paso opciones para sumar:\nSACACORCHO ELECTRICO CON BASE A BATERIA — \$35.000\nhttps://truvaribebidas.com.ar/articulos/sacacorcho-electrico/1000\n¿Cuál preferís?";

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 88',
            'company_name' => 'Vinoteca 88',
            'email'        => 'whatsapp-88-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-88',
            'phone_number_id'          => '5491100000088',
            'webhook_secret'           => 'secreto-88',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
            'shipping_rule'            => self::REGLA_TRUVARI,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        // El pedido del caso y los candidatos a sumar: precios alrededor del faltante de $5.000.
        $this->a['corona']     = $this->articulo('CERVEZA CORONA PORRON PACK X 24 330ML', 75000, 10);
        $this->a['pack']       = $this->articulo('PACK ESPECIAL DE LA CASA', 85000, 10);
        $this->a['abrelatas']  = $this->articulo('ABRELATAS DE ACERO', 4000, 10);
        $this->a['sacacorcho'] = $this->articulo('SACACORCHO COMUN DE ACERO', 5000, 10);
        $this->a['sin_stock']  = $this->articulo('ESTUCHE REGALO SIN STOCK', 5100, 0);
        $this->a['portavasos'] = $this->articulo('PORTAVASOS DE CORCHO X 4', 5500, 10);
        $this->a['llavero']    = $this->articulo('LLAVERO DESTAPADOR', 6000, 10);
        $this->a['cortador']   = $this->articulo('CORTADOR DE CAPSULAS', 7000, 10);
        $this->a['decantador'] = $this->articulo('DECANTADOR DE VIDRIO', 9000, 10);
        $this->a['bitburger']  = $this->articulo('CERVEZA BITBURGER LATA 500ML', 22000, 10);

        // Un artículo barato de OTRO dueño: nunca se ofrece.
        $otro = User::create(['name' => 'Otro comercio 88', 'company_name' => 'Otro 88', 'email' => 'whatsapp-88-otro-' . uniqid() . '@test.local', 'password' => Hash::make('secret')]);
        $this->a['ajeno'] = $this->articulo('ARTICULO AJENO BARATO', 5200, 10, $otro->id);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
                $this->payloads[] = $request->data();

                return Http::response([
                    'model'   => 'deepseek-de-prueba',
                    'content' => [['type' => 'text', 'text' => $this->texto_de_la_ia]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /** Crea un artículo activo del dueño dado (por defecto el comercio del test). */
    protected function articulo($nombre, $precio, $stock, $dueno_id = null)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $dueno_id ?: $this->comercio->id,
            'status'      => 'active',
            'final_price' => $precio,
            'stock'       => $stock,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
        ]);
    }

    /** Chat nuevo. */
    protected function chat()
    {
        return WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);
    }

    /** Agrega un mensaje con la antigüedad dada (en minutos). */
    protected function mensaje(WhatsappChat $chat, $direccion, $texto, $hace_minutos = 0, array $extra = [])
    {
        WhatsappChatMessage::create(array_merge([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => $direccion,
            'source'           => $direccion === 'in' ? 'cliente' : 'ia',
            'body'             => $texto,
            'created_at'       => now()->subMinutes($hace_minutos),
            'updated_at'       => now()->subMinutes($hace_minutos),
        ], $extra));

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /** Corre el job y devuelve la saliente más nueva. */
    protected function correr_job(WhatsappChat $chat)
    {
        $this->payloads = [];

        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderBy('id', 'DESC')->first();

        $this->assertNotNull($mensaje, 'El job tenía que dejar una respuesta.');

        return $mensaje;
    }

    /**
     * Un chat con el detalle del pedido que armó el sistema antes (un renglón) y la pregunta del cliente sin responder.
     *
     * @param  string  $pregunta
     * @param  Article|null  $renglon  El artículo del pedido (por defecto la cerveza Corona de $75.000).
     * @param  string|null  $detalle  El cuerpo completo del detalle, si no es el de un solo renglón.
     */
    protected function chat_con_pedido($pregunta, $renglon = null, $detalle = null)
    {
        $renglon = $renglon ?: $this->a['corona'];
        $precio  = '$' . number_format((float) $renglon->final_price, 0, ',', '.');

        $chat = $this->chat();

        $this->mensaje($chat, 'in', 'QUIERO EL PACK DE CORONA', 60);
        $this->mensaje($chat, 'out', $detalle ?: ("Perfecto, anotado.\n\nDetalle del pedido:\n• 1 × " . $renglon->name . ' — ' . $precio . "\nSubtotal de productos: " . $precio . "\nEl envío no está incluido: te lo confirmamos aparte."), 50, [
            'ai_catalog_article_ids' => [(int) $renglon->id],
        ]);
        $this->mensaje($chat, 'in', $pregunta, 0);

        return $chat;
    }

    /** Todo lo que viajó al modelo en la primera llamada (system y turnos) como un solo texto. */
    protected function texto_del_payload()
    {
        $texto = '';

        foreach ($this->payloads[0]['messages'] as $turno) {
            if (is_string($turno['content'])) {
                $texto .= $turno['content'] . "\n";
                continue;
            }

            foreach ((array) $turno['content'] as $bloque) {
                $texto .= (isset($bloque['text']) ? $bloque['text'] : '') . "\n";
            }
        }

        return $texto;
    }

    /** El bloque del caso: pedido de $75.000, regla de Truvari y los cuatro artículos más baratos que superan los $5.000 que faltan. */
    protected function bloque_esperado_de_75000()
    {
        return "El pedido suma \$75.000: para el envío sin cargo faltan más de \$5.000 en productos.\n"
            . 'La regla del comercio: «' . self::RENGLON_DEL_MONTO . "»\n"
            . "Lo más económico con stock que lo cubre:\n"
            . "- PORTAVASOS DE CORCHO X 4 — \$5.500\n"
            . "- LLAVERO DESTAPADOR — \$6.000\n"
            . "- CORTADOR DE CAPSULAS — \$7.000\n"
            . '- DECANTADOR DE VIDRIO — $9.000';
    }

    /**
     * 🔴 CA6 — Regla real de Truvari, pedido de $75.000 y los tres textos reales del cliente: «faltan más de $5.000» y la lista de los 4 más baratos
     * que lo cubren, en orden de precio. No aparecen uno de $4.000, uno de $5.000 justos (el mínimo es estricto), uno de $5.100 sin stock ni uno de otro
     * dueño. Las líneas con precio o enlace que escribió el modelo no salen. El modelo recibe la nota de no nombrar productos ni montos.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca6_calcula_lo_que_falta_y_ofrece_lo_mas_barato()
    {
        foreach (self::PREGUNTAS_REALES as $pregunta) {
            $mensaje = $this->correr_job($this->chat_con_pedido($pregunta));
            $cuerpo  = (string) $mensaje->body;

            $this->assertStringEndsWith($this->bloque_esperado_de_75000(), $cuerpo, '«' . $pregunta . '». Salió: «' . $cuerpo . '»');

            foreach (['ABRELATAS', 'SACACORCHO COMUN', 'ESTUCHE REGALO', 'ARTICULO AJENO', 'BITBURGER'] as $no_va) {
                $this->assertStringNotContainsString($no_va, $cuerpo, $pregunta . ': «' . $no_va . '» no tiene que estar.');
            }

            $this->assertStringContainsString('Con gusto te paso opciones para sumar:', $cuerpo, 'La frase del modelo queda.');
            $this->assertStringNotContainsString('$35.000', $cuerpo, 'La línea con precio del modelo no sale.');
            $this->assertStringNotContainsString('https://', $cuerpo, 'El enlace del modelo no sale.');
            $this->assertStringNotContainsString('Para su zona', $cuerpo, 'El cliente no nombró ninguna zona.');

            $this->assertStringContainsString('no nombres productos, precios ni montos', $this->texto_del_payload(), 'El modelo recibe la nota de que el sistema pone la lista.');

            // Los sugeridos entran al catálogo recordado después de los del pedido (para que «sumame el primero» funcione).
            $ids = array_map('intval', (array) $mensaje->ai_catalog_article_ids);
            $this->assertSame(
                [(int) $this->a['corona']->id, (int) $this->a['portavasos']->id, (int) $this->a['llavero']->id, (int) $this->a['cortador']->id, (int) $this->a['decantador']->id],
                array_slice($ids, 0, 5)
            );
        }
    }

    /**
     * 🔴 CA7 — Zona especial: si el cliente nombró La Calera (aunque sea 25 mensajes antes de la pregunta) sale literal el renglón del peaje. Si no
     * nombró ninguna zona, o dijo «Carlos» como nombre propio, o la nombró hace más de 30 días, no sale.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca7_la_zona_especial_muestra_su_renglon()
    {
        $pregunta = self::PREGUNTAS_REALES[0];

        // La Calera, dicha 25 mensajes antes (y hace 3 días): fuera de los 20 del historial.
        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'hola hacen envios a la calera', 4320);
        $this->mensaje($chat, 'out', 'Sí, hacemos envíos a esa zona.', 4310);
        for ($i = 1; $i <= 12; $i++) {
            $this->mensaje($chat, 'in', 'Consulta número ' . $i . ' sobre otra cosa', 400 - $i * 10);
            $this->mensaje($chat, 'out', 'Respuesta número ' . $i . ' sobre otra cosa.', 395 - $i * 10);
        }
        $this->mensaje($chat, 'in', 'QUIERO EL PACK DE CORONA', 60);
        $this->mensaje($chat, 'out', "Perfecto, anotado.\n\nDetalle del pedido:\n• 1 × CERVEZA CORONA PORRON PACK X 24 330ML — \$75.000\nSubtotal de productos: \$75.000\nEl envío no está incluido: te lo confirmamos aparte.", 50, [
            'ai_catalog_article_ids' => [(int) $this->a['corona']->id],
        ]);
        $this->mensaje($chat, 'in', $pregunta, 0);

        $cuerpo = (string) $this->correr_job($chat)->body;

        $this->assertStringEndsWith($this->bloque_esperado_de_75000() . "\nPara su zona: «" . self::RENGLON_DE_ZONAS . '»', $cuerpo, 'Salió: «' . $cuerpo . '»');

        // «Carlos Paz» completo también es una zona del renglón.
        $chat = $this->chat_con_pedido($pregunta);
        $this->mensaje($chat, 'in', 'es para carlos paz', 5);
        $this->assertStringContainsString('Para su zona: «' . self::RENGLON_DE_ZONAS . '»', (string) $this->correr_job($chat)->body);

        // Sin zona nombrada, con «Carlos» como nombre propio, o con la zona dicha hace 31 días: no sale el renglón.
        $chat = $this->chat_con_pedido($pregunta);
        $this->assertStringNotContainsString('Para su zona', (string) $this->correr_job($chat)->body, 'No nombró ninguna zona.');

        $chat = $this->chat_con_pedido($pregunta);
        $this->mensaje($chat, 'in', 'soy Carlos, de la zona norte', 5);
        $this->assertStringNotContainsString('Para su zona', (string) $this->correr_job($chat)->body, '«Carlos» es un nombre, no «Carlos Paz».');

        $chat = $this->chat_con_pedido($pregunta);
        $this->mensaje($chat, 'in', 'hacen envios a la calera?', 31 * 24 * 60);
        $this->assertStringNotContainsString('Para su zona', (string) $this->correr_job($chat)->body, 'La zona se dijo hace más de 30 días.');
    }

    /**
     * 🔴 CA8 — Lectura segura de la regla. Con «desde $80.000» el mínimo es inclusive («faltan $5.000» y el de $5.000 justos sirve). Devuelven null
     * (el turno queda como hoy, sin bloque ni nota al modelo): «$7.000 hasta $80.000, después gratis», «sin cargo desde 80 mil», dos montos gratis
     * distintos, una regla sin monto y una regla vacía.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca8_una_regla_dudosa_no_calcula()
    {
        // La lectura de la regla real: estricto, $80.000, el renglón sin el espacio invisible.
        $real = WhatsappFreeShippingHelper::threshold(self::REGLA_TRUVARI);
        $this->assertNotNull($real);
        $this->assertEquals(80000, $real['amount']);
        $this->assertTrue($real['strict']);
        $this->assertSame(self::RENGLON_DEL_MONTO, $real['line']);

        // Inclusive.
        $desde = WhatsappFreeShippingHelper::threshold('Envío sin cargo en pedidos desde $80.000.');
        $this->assertNotNull($desde);
        $this->assertEquals(80000, $desde['amount']);
        $this->assertFalse($desde['strict'], '«desde» incluye el monto.');
        $this->assertSame('Envío sin cargo en pedidos desde $80.000.', $desde['line']);

        $dos_renglones_iguales = WhatsappFreeShippingHelper::threshold("Envío sin cargo para pedidos que superen los \$80.000 en la ciudad.\nEnvío gratis en compras de más de \$80.000 en Villa Allende.");
        $this->assertNotNull($dos_renglones_iguales, 'Dos renglones con el mismo monto no son una duda.');

        $dudosas = [
            'dos importes y sin palabra de gratuidad en el mismo renglón' => 'Costo $7.000 hasta $80.000, después gratis.',
            'monto no legible'                                            => 'Envío sin cargo en pedidos desde 80 mil.',
            'comparador hacia abajo'                                      => 'Envío sin cargo: pedidos de hasta $80.000.',
            'dos montos gratis distintos'                                 => "Envío sin cargo para pedidos que superen los \$80.000.\nEnvío gratis en la zona norte para pedidos que superen los \$100.000.",
            'sin monto'                                                   => 'Envío sin cargo en toda la ciudad.',
            'sin gratuidad'                                               => 'El envío cuesta $7.000 para pedidos que no superen los $80.000.',
            'vacía'                                                       => '',
        ];

        foreach ($dudosas as $caso => $regla) {
            $this->assertNull(WhatsappFreeShippingHelper::threshold($regla), 'Tiene que dar null: ' . $caso);
        }

        // Con el mínimo inclusive el job dice «faltan $5.000» y el de $5.000 justos entra a la lista.
        WhatsappBotConfig::where('id', $this->config->id)->update(['shipping_rule' => 'Envío sin cargo en pedidos desde $80.000.']);

        $cuerpo = (string) $this->correr_job($this->chat_con_pedido(self::PREGUNTAS_REALES[0]))->body;

        $this->assertStringContainsString("El pedido suma \$75.000: para el envío sin cargo faltan \$5.000 en productos.\nLa regla del comercio: «Envío sin cargo en pedidos desde \$80.000.»\nLo más económico con stock que lo cubre:\n- SACACORCHO COMUN DE ACERO — \$5.000\n- PORTAVASOS DE CORCHO X 4 — \$5.500\n- LLAVERO DESTAPADOR — \$6.000\n- CORTADOR DE CAPSULAS — \$7.000", $cuerpo, 'Salió: «' . $cuerpo . '»');
        $this->assertStringNotContainsString('ABRELATAS', $cuerpo);
        $this->assertStringNotContainsString('DECANTADOR', $cuerpo, 'Son 4 como mucho.');

        // Con una regla dudosa el turno queda como hoy: sin bloque y sin la nota al modelo.
        foreach (['Costo $7.000 hasta $80.000, después gratis.', 'Envío sin cargo en pedidos desde 80 mil.', ''] as $regla) {
            WhatsappBotConfig::where('id', $this->config->id)->update(['shipping_rule' => $regla]);

            $cuerpo = (string) $this->correr_job($this->chat_con_pedido(self::PREGUNTAS_REALES[0]))->body;

            $this->assertStringNotContainsString('La regla del comercio', $cuerpo, 'Regla «' . $regla . '»: sin bloque.');
            $this->assertStringNotContainsString('faltan', $cuerpo);
            $this->assertStringNotContainsString('no nombres productos, precios ni montos', $this->texto_del_payload(), 'Regla «' . $regla . '»: el modelo no recibe la nota nueva.');
        }
    }

    /**
     * 🔴 CA8 (detector) — `asks_to_reach_minimum()` pide un verbo y un objetivo juntos. «Mínimo de compra» sin «envío» sólo vale si la regla de venta
     * del comercio no habla de mínimos.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca8_el_detector_de_la_pregunta()
    {
        foreach (self::PREGUNTAS_REALES as $pregunta) {
            $this->assertTrue(WhatsappFreeShippingHelper::asks_to_reach_minimum($pregunta), $pregunta);
        }

        $si = [
            'que puedo agregar para el envio gratis',
            'cuánto me falta para llegar al mínimo de envío?',
            'me falta algo para el envío sin cargo',
            'quiero completar para tener el envío sin costo',
        ];

        foreach ($si as $texto) {
            $this->assertTrue(WhatsappFreeShippingHelper::asks_to_reach_minimum($texto), $texto);
        }

        $no = [
            'hacen envios a la calera',
            'cuánto cuesta el envío?',
            'envío gratis?',
            'quiero sumar el fernet',
            'cuánto sale el envío sin costo en Córdoba',
            '',
        ];

        foreach ($no as $texto) {
            $this->assertFalse(WhatsappFreeShippingHelper::asks_to_reach_minimum($texto), '«' . $texto . '» no pregunta qué sumar para el mínimo.');
        }

        // «Mínimo de compra» solo: vale sin regla de venta y no vale si la regla de venta habla de mínimos.
        $this->assertTrue(WhatsappFreeShippingHelper::asks_to_reach_minimum('que puedo sumar para llegar al minimo de compra'));
        $this->assertFalse(WhatsappFreeShippingHelper::asks_to_reach_minimum('que puedo sumar para llegar al minimo de compra', 'Vendemos por caja de 6; compra mínima de una caja.'));
    }

    /**
     * 🔴 CA9 — Bordes. Pedido de $85.000: «ya llega al mínimo» y sin lista. Pedido sin detalle previo o con pendientes: sin bloque ni nota. Con la
     * marca [TOTAL] en la misma respuesta el bloque va ANTES de «Detalle del pedido:» y el turno siguiente sigue leyendo bien los renglones.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca9_bordes_del_pedido()
    {
        $pregunta = self::PREGUNTAS_REALES[0];

        // Ya llega: $85.000 supera los $80.000.
        $cuerpo = (string) $this->correr_job($this->chat_con_pedido($pregunta, $this->a['pack']))->body;
        $this->assertStringEndsWith("El pedido suma \$85.000 y ya llega al mínimo para el envío sin cargo.\nLa regla del comercio: «" . self::RENGLON_DEL_MONTO . '»', $cuerpo, 'Salió: «' . $cuerpo . '»');
        $this->assertStringNotContainsString('Lo más económico', $cuerpo, 'Si ya llega no hay nada que sumar.');

        // Sin detalle previo: no hay con qué calcular.
        $chat = $this->chat();
        $this->mensaje($chat, 'in', $pregunta, 0);
        $cuerpo = (string) $this->correr_job($chat)->body;
        $this->assertStringNotContainsString('La regla del comercio', $cuerpo);
        $this->assertStringNotContainsString('no nombres productos, precios ni montos', $this->texto_del_payload());

        // Con un pendiente por confirmar el subtotal es parcial: no se calcula.
        $detalle = "Perfecto.\n\nDetalle del pedido:\n• 1 × CERVEZA CORONA PORRON PACK X 24 330ML — \$75.000\nFalta confirmar:\n• vino tinto\nSubtotal parcial, sin lo que falta confirmar: \$75.000\nEl envío no está incluido: te lo confirmamos aparte.";
        $cuerpo  = (string) $this->correr_job($this->chat_con_pedido($pregunta, null, $detalle))->body;
        $this->assertStringNotContainsString('La regla del comercio', $cuerpo, 'Con pendientes no se calcula.');
        $this->assertStringNotContainsString('no nombres productos, precios ni montos', $this->texto_del_payload());

        // Con la marca en la misma respuesta: el bloque va antes del detalle.
        $this->texto_de_la_ia = "Con gusto, te paso opciones.\n[TOTAL:art" . $this->a['corona']->id . 'x1]';

        $chat    = $this->chat_con_pedido($pregunta);
        $mensaje = $this->correr_job($chat);
        $cuerpo  = (string) $mensaje->body;

        $posicion_del_bloque  = strpos($cuerpo, 'La regla del comercio');
        $posicion_del_detalle = strpos($cuerpo, 'Detalle del pedido:');

        $this->assertNotFalse($posicion_del_bloque, 'Salió: «' . $cuerpo . '»');
        $this->assertNotFalse($posicion_del_detalle);
        $this->assertLessThan($posicion_del_detalle, $posicion_del_bloque, 'El bloque va antes de «Detalle del pedido:».');
        $this->assertStringContainsString('faltan más de $5.000 en productos', $cuerpo);
        $this->assertStringEndsWith("Subtotal de productos: \$75.000\nEl envío no está incluido: te lo confirmamos aparte.", $cuerpo);

        // El turno siguiente lee bien los renglones del detalle de esa respuesta.
        $historial = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->orderBy('created_at')->orderBy('id')->get();
        $leido     = WhatsappOrderTotalHelper::previous_order_lines($historial, (int) $this->comercio->id);

        $this->assertCount(1, $leido['lines']);
        $this->assertSame((int) $this->a['corona']->id, (int) $leido['lines'][0]['id']);
        $this->assertSame(1, (int) $leido['lines'][0]['cantidad']);
        $this->assertSame([], $leido['pending']);
    }

    /**
     * 🔴 RONDA 2 (punto 1) — Lista blanca estricta de `threshold()`: un segmento vale sólo si dice ENVÍO gratuito, nombra pedido/compra/monto, el
     * comparador va pegado al importe con «$» y no hay otro número. Con retiro, costo, hasta, menos o millón/mil → null. La regla real de Truvari sigue
     * dando $80.000 estricto.
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_umbral_con_lista_blanca_estricta()
    {
        $real = WhatsappFreeShippingHelper::threshold(self::REGLA_TRUVARI);
        $this->assertNotNull($real);
        $this->assertEquals(80000, $real['amount']);
        $this->assertTrue($real['strict']);

        $citadas = [
            'Retiro en el local sin cargo, envíos a domicilio desde $3.500.',
            'Envío $5.000, sin cargo a partir de 80.000.',
            'gratis dentro de Córdoba, al interior desde $6.000',
            'gratis desde $1 millón',
        ];

        foreach ($citadas as $regla) {
            $this->assertNull(WhatsappFreeShippingHelper::threshold($regla), 'Tiene que dar null: ' . $regla);
        }

        // Dos números en el segmento (aunque uno lleve «$» y el otro no) o un «mil» en letras: null.
        $this->assertNull(WhatsappFreeShippingHelper::threshold('Envío sin cargo en pedidos desde $80.000 en 24 horas.'));
        $this->assertNull(WhatsappFreeShippingHelper::threshold('Envío sin cargo en pedidos desde $80 mil.'));

        // Un renglón de gratuidad que NO pasa la lista blanca invalida la lectura aunque otro renglón sí pase.
        $this->assertNull(WhatsappFreeShippingHelper::threshold("Envío sin cargo en pedidos que superen los \$80.000.\nAl interior sin cargo desde \$150.000."));
    }

    /**
     * 🔴 RONDA 2 (punto 6) — No se calcula si el último detalle cerró incompleto, ni (sin marca en este turno) si el mensaje pendiente trae un número o
     * un pedido concreto de sumar algo («agregame», «sumame», «poneme», «quiero», «mandame»). Con marca en el turno se usan sus renglones.
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_no_calcula_con_detalle_incompleto_o_pedido_concreto()
    {
        $incompleto = "Perfecto.\n\nDetalle del pedido:\n• 1 × CERVEZA CORONA PORRON PACK X 24 330ML — \$75.000\nHay un producto que no pude cotizar: el subtotal te lo confirma el equipo.";
        $cuerpo = (string) $this->correr_job($this->chat_con_pedido(self::PREGUNTAS_REALES[0], null, $incompleto))->body;
        $this->assertStringNotContainsString('La regla del comercio', $cuerpo, 'Detalle incompleto: no se calcula.');

        $concretas = [
            'que puedo sumar para el envio gratis? agregame 2 fernet',
            'sumame algo para el envio sin costo',
            'poneme lo que falta para el envio gratis',
            'quiero sumar algo para el envio gratis',
            'mandame algo para llegar al monto minimo de envio',
            'que puedo sumar para el envio gratis, tengo 20 cajas',
        ];

        foreach ($concretas as $pregunta) {
            $cuerpo = (string) $this->correr_job($this->chat_con_pedido($pregunta))->body;
            $this->assertStringNotContainsString('La regla del comercio', $cuerpo, '«' . $pregunta . '»: pedido concreto, no se calcula.');
            $this->assertStringNotContainsString('no nombres productos, precios ni montos', $this->texto_del_payload());
        }

        // Con la marca en el turno se usan sus renglones aunque el mensaje traiga un número.
        $this->texto_de_la_ia = "Con gusto.\n[TOTAL:art" . $this->a['corona']->id . 'x1]';
        $cuerpo = (string) $this->correr_job($this->chat_con_pedido('que puedo sumar para el envio gratis, tengo 20 cajas'))->body;
        $this->assertStringContainsString('faltan más de $5.000 en productos', $cuerpo, 'Salió: «' . $cuerpo . '»');
    }

    /**
     * 🔴 RONDA 2 (punto 7) — `strip_prices_and_links()` corre sólo sobre el texto del modelo, ANTES de los bloques del sistema: el bloque de la regla de
     * venta sale literal (con su «$»), y si ya va el bloque nuevo con la regla de envío no se repite «Nuestra regla de envío:».
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_los_bloques_del_sistema_salen_literales()
    {
        WhatsappBotConfig::where('id', $this->config->id)->update(['sales_rule' => "Compra mínima de \$5.000 por pedido."]);

        $this->texto_de_la_ia = "Con gusto.\n[CONSULTA:regla de venta]";
        $cuerpo = (string) $this->correr_job($this->chat_con_pedido(self::PREGUNTAS_REALES[0]))->body;

        $this->assertStringContainsString("Nuestra regla de venta:\nCompra mínima de \$5.000 por pedido.", $cuerpo, 'Salió: «' . $cuerpo . '»');
        $this->assertStringContainsString('La regla del comercio', $cuerpo);

        WhatsappBotConfig::where('id', $this->config->id)->update(['sales_rule' => null]);

        $this->texto_de_la_ia = "Con gusto.\n[CONSULTA:cotizar envío y total]";
        $cuerpo = (string) $this->correr_job($this->chat_con_pedido(self::PREGUNTAS_REALES[0]))->body;

        $this->assertStringContainsString('La regla del comercio', $cuerpo);
        $this->assertSame(0, substr_count($cuerpo, 'Nuestra regla de envío:'), 'La regla ya va en el bloque nuevo: no se repite. Salió: «' . $cuerpo . '»');
    }
}
