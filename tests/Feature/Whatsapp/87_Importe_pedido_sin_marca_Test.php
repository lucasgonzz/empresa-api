<?php

namespace Tests\Feature\Whatsapp;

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
 * Misión asistente-diario-20261215-b (R4b, D2) — si el cliente pidió el importe y la respuesta del modelo salió sin la marca [TOTAL:…], el
 * sistema le pide UNA vez más la misma respuesta con la marca.
 *
 * 🔴 EL CASO REAL (Ferre Total, chat 139): la clienta pidió «me informen el importe así solicito la transferencia» y los cuerpos 734, 745 y 749
 * no traen ningún bloque: el modelo no escribió la marca y nada se lo volvió a pedir. El bloque «Detalle del pedido:» lo arma el sistema SÓLO si
 * la marca está.
 *
 * Contrato: con un pedido de importe abierto (entrante posterior al último detalle, hasta 6 salientes después) y sin marca, hay un reintento
 * (respetando el tope de 3 llamadas al modelo). Se acepta sólo si trae la marca con al menos un renglón `art` activo del dueño; si no, sale la
 * respuesta original. Los renglones los arma el código de siempre: con `?` sale «Falta confirmar:» y el subtotal parcial.
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 *
 * @group whatsapp
 */
class Test87_Importe_pedido_sin_marca_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var array Lo que contesta el modelo en cada llamada, en orden (la última se repite). */
    protected $respuestas = ['Perfecto, el pedido queda así.'];

    /** @var array Los cuerpos que salieron hacia el modelo, en orden. */
    protected $payloads = [];

    /** @var Article Bulón de 3 ($175,85). */
    protected $bulon_3;

    /** @var Article Bulón de 3 1/2 ($199,27). */
    protected $bulon_3_y_medio;

    /** @var Article Tuerca ($32,40). */
    protected $tuerca;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = $this->crear_comercio('87');

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-87',
            'phone_number_id'          => '5491100000087',
            'webhook_secret'           => 'secreto-87',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        $this->bulon_3         = $this->articulo('BULON CABEZA REDONDA 1/4 X 3', 175.85);
        $this->bulon_3_y_medio = $this->articulo('BULON CABEZA REDONDA 1/4 X 3 1/2', 199.27);
        $this->tuerca          = $this->articulo('TUERCA HEXAGONAL 1/4', 32.40);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
                $indice = count($this->payloads);
                $this->payloads[] = $request->data();

                $texto = isset($this->respuestas[$indice]) ? $this->respuestas[$indice] : end($this->respuestas);

                return Http::response([
                    'model'   => 'deepseek-de-prueba',
                    'content' => [['type' => 'text', 'text' => $texto]],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /** Un comercio nuevo. */
    protected function crear_comercio($sufijo)
    {
        return User::create([
            'name'         => 'Comercio whatsapp ' . $sufijo,
            'company_name' => 'Ferretería ' . $sufijo,
            'email'        => 'whatsapp-' . $sufijo . '-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);
    }

    /** Crea un artículo activo con stock del dueño dado (por defecto el comercio del test). */
    protected function articulo($nombre, $precio, $dueno_id = null)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $dueno_id ?: $this->comercio->id,
            'status'      => 'active',
            'final_price' => $precio,
            'stock'       => 10,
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
     * El pedido real: bulones y tuercas ofrecidos con su precio, y la clienta pidió el importe. El último entrante todavía no tiene respuesta.
     *
     * @return WhatsappChat
     */
    protected function chat_que_pidio_el_importe()
    {
        $chat = $this->chat();

        $this->mensaje($chat, 'in', 'quiero 10 bulones de 3, 10 de 3 1/2 y 20 tuercas', 300);
        $this->mensaje($chat, 'out', 'Tengo el bulón 1/4 x 3 a $175,85, el de 3 1/2 a $199,27 y la tuerca 1/4 a $32,40.', 290, [
            'ai_catalog_article_ids' => [(int) $this->bulon_3->id, (int) $this->bulon_3_y_medio->id, (int) $this->tuerca->id],
        ]);
        $this->mensaje($chat, 'in', 'me informan el importe así solicito la transferencia', 280);
        $this->mensaje($chat, 'out', 'Anotado.', 270);
        $this->mensaje($chat, 'in', 'si, las tuercas son 20, pedido correcto', 0);

        return $chat;
    }

    /**
     * 🔴 CA3 — Importe pedido en un turno anterior; la primera respuesta del modelo sale sin marca y la segunda trae [TOTAL:] con 10 × $175,85,
     * 10 × $199,27 y 20 × $32,40: el mensaje lleva «Subtotal de productos: $4.399,20» y hubo exactamente 2 llamadas al modelo. Hoy sale sin bloque.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca3_el_importe_pedido_antes_sale_con_subtotal()
    {
        $this->respuestas = [
            'Perfecto, el pedido queda así.',
            "Texto del reintento que no tiene que salir.\n[CONSULTA:algo que tampoco]\n[TOTAL:art" . $this->bulon_3->id . 'x10, art' . $this->bulon_3_y_medio->id . 'x10, art' . $this->tuerca->id . 'x20]',
        ];

        $mensaje = $this->correr_job($this->chat_que_pidio_el_importe());

        $this->assertCount(2, $this->payloads, 'Una llamada original y UN reintento pidiendo la marca.');
        $this->assertStringContainsString('Subtotal de productos: $4.399,20', (string) $mensaje->body, 'Salió: «' . $mensaje->body . '»');
        $this->assertStringContainsString('• 10 × BULON CABEZA REDONDA 1/4 X 3 1/2 — $199,27 c/u = $1.992,70', (string) $mensaje->body);
        $this->assertStringNotContainsString('[TOTAL', (string) $mensaje->body, 'La marca es interna: no le llega al cliente.');
        // Ronda 2 (punto 8): del reintento se toma ÚNICAMENTE la marca; el texto y las demás marcas son los de la respuesta original.
        $this->assertStringStartsWith('Perfecto, el pedido queda así.', (string) $mensaje->body);
        $this->assertStringNotContainsString('Texto del reintento', (string) $mensaje->body);
        $this->assertNotSame(WhatsappChat::FOLLOW_UP_CONSULTA, (string) $mensaje->ai_follow_up, 'La marca [CONSULTA] del reintento no se toma.');

        $ultimo = json_encode($this->payloads[1]['messages'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('El cliente pidió el importe del pedido', $ultimo, 'El reintento le explica por qué se lo vuelve a pedir.');
    }

    /**
     * 🔴 CA4 — Con el 3 1/2 sin definir (`?bulón 1/4 x 3 1/2`) el reintento da el bloque parcial: «Falta confirmar:» con ese renglón y «Subtotal
     * parcial, sin lo que falta confirmar: $2.406,50» (10 × $175,85 + 20 × $32,40).
     *
     * @group whatsapp
     * @test
     */
    public function test_ca4_el_importe_parcial_dice_que_falta()
    {
        $this->respuestas = [
            'Perfecto, el pedido queda así.',
            "Texto del reintento que no tiene que salir.\n[TOTAL:art" . $this->bulon_3->id . 'x10, art' . $this->tuerca->id . 'x20, ?bulón 1/4 x 3 1/2]',
        ];

        $mensaje = $this->correr_job($this->chat_que_pidio_el_importe());

        $this->assertCount(2, $this->payloads);
        $this->assertStringContainsString("Falta confirmar:\n• bulón 1/4 x 3 1/2", (string) $mensaje->body, 'Salió: «' . $mensaje->body . '»');
        $this->assertStringStartsWith('Perfecto, el pedido queda así.', (string) $mensaje->body, 'El texto es el de la respuesta original.');
        $this->assertStringNotContainsString('Texto del reintento', (string) $mensaje->body);
        $this->assertStringContainsString('Subtotal parcial, sin lo que falta confirmar: $2.406,50', (string) $mensaje->body);
    }

    /**
     * 🔴 CA5 — Si el reintento tampoco trae la marca, o la trae con refs que no sirven (de otro dueño o inexistente), sale la primera respuesta
     * IDÉNTICA (sin bloque). El reintento se hizo: 2 llamadas.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca5_sin_marca_en_el_reintento_sale_la_respuesta_original()
    {
        $otro_dueno = $this->crear_comercio('87-ajeno');
        $ajeno      = $this->articulo('BULON AJENO', 10, $otro_dueno->id);

        $casos = [
            'sin marca'        => 'Perfecto, queda como te dije.',
            'sólo refs ajenas' => 'Perfecto, queda como te dije. [TOTAL:art' . $ajeno->id . 'x2, art99999999x1]',
        ];

        foreach ($casos as $nombre => $segunda_respuesta) {
            $this->respuestas = ['Perfecto, el pedido queda así.', $segunda_respuesta];

            $mensaje = $this->correr_job($this->chat_que_pidio_el_importe());

            $this->assertCount(2, $this->payloads, $nombre . ': hubo el reintento.');
            $this->assertSame('Perfecto, el pedido queda así.', (string) $mensaje->body, $nombre . ': sale la respuesta original, sin bloque ni nada nuevo.');
        }
    }

    /**
     * 🔴 CA5 (no de más) — «¿cuánto sale el fernet?» y «Soplador Total 20V» no son un pedido de importe: una sola llamada al modelo, aunque el chat
     * tenga un artículo ofrecido (lo que sí habilitaría un reintento).
     *
     * @group whatsapp
     * @test
     */
    public function test_ca5_las_preguntas_de_precio_no_reintentan()
    {
        $fernet    = $this->articulo('FERNET BRANCA 750', 18000);
        $soplador  = $this->articulo('SOPLADOR TOTAL 20V', 90000);

        $casos = [
            '¿cuánto sale el fernet?'       => [$fernet, 'Sí, el FERNET BRANCA 750 sale $18.000.'],
            'tienen el Soplador Total 20V?' => [$soplador, 'Sí, el SOPLADOR TOTAL 20V sale $90.000.'],
        ];

        foreach ($casos as $pregunta => $datos) {
            $chat = $this->chat();
            $this->mensaje($chat, 'in', 'hola, tenés ' . substr($pregunta, 0, 6) . '?', 100);
            $this->mensaje($chat, 'out', $datos[1], 90, ['ai_catalog_article_ids' => [(int) $datos[0]->id]]);
            $this->mensaje($chat, 'in', $pregunta, 0);

            $this->respuestas = ['Te lo cuento enseguida.'];

            $this->correr_job($chat);

            $this->assertCount(1, $this->payloads, $pregunta . ': no es un pedido de importe, una sola llamada.');
        }
    }

    /**
     * 🔴 CA5 (tope) — Nunca más de 3 llamadas al modelo por turno: con una búsqueda y un reintento por promesa ya hechos, el reintento de la marca
     * no corre aunque el importe esté pedido.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca5_nunca_mas_de_tres_llamadas()
    {
        $this->respuestas = [
            '[BUSCAR:tuerca hexagonal]',
            'Lo consulto y te confirmo.',
            'Perfecto, el pedido queda así.',
            "Perfecto.\n[TOTAL:art" . $this->tuerca->id . 'x20]',
        ];

        $this->correr_job($this->chat_que_pidio_el_importe());

        $this->assertCount(3, $this->payloads, 'El tope es 3 llamadas por turno.');
    }

    /**
     * 🔴 CA5 (detector) — `amount_request_is_open()`: sí con «importe», «presupuesto», «el total», «cuánto es todo», «cuánto te transfiero»; no con
     * «Soplador Total 20V», una pregunta de precio, un pedido ya contestado con el detalle, ni con más de 6 salientes después.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca5_el_detector_del_pedido_de_importe()
    {
        $abiertos = [
            'me informan el importe así solicito la transferencia',
            'necesito un presupuesto',
            'me pasas el total del pedido?',
            'y el total?',
            'cuánto es todo?',
            'cuanto seria todo',
            'cuánto te transfiero?',
        ];

        foreach ($abiertos as $texto) {
            $this->assertTrue(WhatsappOrderTotalHelper::amount_request_is_open($this->historial([['in', $texto]])), 'Pide el importe: «' . $texto . '»');
        }

        $no_abiertos = ['Soplador Total 20V', '¿cuánto sale el fernet?', 'hola buenas tardes', 'tienen total 20v?', 'cuanto cuesta el bulón de 3'];

        foreach ($no_abiertos as $texto) {
            $this->assertFalse(WhatsappOrderTotalHelper::amount_request_is_open($this->historial([['in', $texto]])), 'No pide el importe: «' . $texto . '»');
        }

        // Ya se contestó con el detalle: lo que pidió antes del último «Detalle del pedido:» no cuenta.
        $this->assertFalse(WhatsappOrderTotalHelper::amount_request_is_open($this->historial([
            ['in', 'me pasas el importe?'],
            ['out', "Listo.\n\nDetalle del pedido:\n• 1 × TUERCA — \$32,40\nSubtotal de productos: \$32,40"],
            ['in', 'ok gracias'],
        ])), 'El detalle ya salió.');

        // Pidió el importe hace más de 6 salientes: el pedido ya no está abierto.
        $viejo = [['in', 'me pasas el importe?']];
        for ($i = 0; $i < 7; $i++) {
            $viejo[] = ['out', 'Respuesta ' . $i];
            $viejo[] = ['in', 'Consulta ' . $i];
        }
        $this->assertFalse(WhatsappOrderTotalHelper::amount_request_is_open($this->historial($viejo)), 'Pasaron más de 6 salientes.');

        // Con 6 salientes todavía está abierto.
        $reciente = [['in', 'me pasas el importe?']];
        for ($i = 0; $i < 6; $i++) {
            $reciente[] = ['out', 'Respuesta ' . $i];
            $reciente[] = ['in', 'Consulta ' . $i];
        }
        $this->assertTrue(WhatsappOrderTotalHelper::amount_request_is_open($this->historial($reciente)), 'Con 6 salientes sigue abierto.');
    }

    /**
     * Arma un historial en memoria a partir de pares [dirección, texto].
     *
     * @param  array<int, array{0: string, 1: string}>  $pares
     * @return \Illuminate\Support\Collection
     */
    protected function historial(array $pares)
    {
        return collect(array_map(function ($par) {
            return new WhatsappChatMessage(['direction' => $par[0], 'source' => $par[0] === 'in' ? 'cliente' : 'ia', 'body' => $par[1]]);
        }, $pares));
    }

    /**
     * 🔴 RONDA 2 (punto 8) — Al reintento se le manda el texto original COMPLETO (no 300 caracteres) y de la respuesta se toma sólo la marca.
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_el_reintento_recibe_el_texto_original_completo()
    {
        $largo = 'Perfecto, el pedido queda así. ' . str_repeat('Tomo nota de todo lo que pidió. ', 20) . 'FIN-DEL-TEXTO.';

        $this->respuestas = [$largo, "Otro texto.\n[TOTAL:art" . $this->tuerca->id . 'x20]'];

        $mensaje = $this->correr_job($this->chat_que_pidio_el_importe());

        $this->assertCount(2, $this->payloads);
        $this->assertStringContainsString('FIN-DEL-TEXTO.', json_encode($this->payloads[1]['messages'], JSON_UNESCAPED_UNICODE), 'El reintento ve el texto original entero.');
        $this->assertStringStartsWith('Perfecto, el pedido queda así.', (string) $mensaje->body);
        $this->assertStringContainsString('FIN-DEL-TEXTO.', (string) $mensaje->body);
        $this->assertStringNotContainsString('Otro texto.', (string) $mensaje->body);
    }

    /**
     * 🔴 RONDA 3 — Si la marca del reintento trae algún renglón ilegible (`tuerca 1/4 x 10` sin `art<Ref>`), se descarta el reintento y sale la respuesta
     * original: nunca un subtotal completo al que le falta algo.
     *
     * @group whatsapp
     * @test
     */
    public function test_r3_un_renglon_ilegible_en_el_reintento_lo_descarta()
    {
        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'quiero bulones y tuercas', 300);
        $this->mensaje($chat, 'out', 'Tengo el bulón 1/4 x 3 a $175,85 y la tuerca 1/4 a $32,40.', 290, [
            'ai_catalog_article_ids' => [(int) $this->bulon_3->id, (int) $this->tuerca->id],
        ]);
        $this->mensaje($chat, 'in', 'dale, 10 de cada uno. me pasas el importe?', 0);

        $this->respuestas = [
            'Perfecto, el pedido queda así.',
            "Perfecto.\n[TOTAL:art" . $this->bulon_3->id . 'x10, tuerca 1/4 x 10]',
        ];

        $mensaje = $this->correr_job($chat);

        $this->assertCount(2, $this->payloads, 'Hubo el reintento.');
        $this->assertStringNotContainsString('Subtotal de productos', (string) $mensaje->body, 'Salió: «' . $mensaje->body . '»');
        $this->assertSame('Perfecto, el pedido queda así.', (string) $mensaje->body, 'Sale la respuesta original.');
    }
}
