<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Article;
use App\Models\Category;
use App\Models\ExtencionEmpresa;
use App\Models\UnidadMedida;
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
 * Misión asistente-diario-20261217 (tanda B), unidad B2 / W13 — lo que queda de ella tras RETIRARSE la nota con la cuenta hecha (rechazada dos veces en revisión).
 *
 * 🔴 EL CASO REAL. Un cliente pidió «una bolsa de 100» precintos y preguntó «me confirmarías el precio»: el agente le había ofrecido el precinto a $23,59 c/u, pero
 * después contestó que el importe lo confirmaba el equipo. Con la marca `art<ID>x100` el sistema ya escribe «100 × … — $23,59 c/u = $2.359». Lo único que se
 * conserva de B2 es la oración de `ORDER_TOTAL_RULE`: si el producto se vende por unidad y piden «una bolsa» o «un paquete» de N que no existe como producto aparte,
 * va la marca con la cantidad N y no un «?». Se retiró `WhatsappAmountNoteHelper` (la cuenta hecha por el servidor en una nota del turno).
 *
 * Lo que se fija: la regla viaja en el prompt, y con la marca el cliente recibe «100 × … c/u = $2.359» (con algo sin cubrir el cierre es «Subtotal parcial»).
 * Sin red. PHP 7.4.
 *
 * @group whatsapp
 */
class Test176_Regla_de_la_bolsa_y_subtotal_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var string Lo que contesta el modelo. */
    protected $texto_de_la_ia = 'Listo.';

    /** @var array Los cuerpos que salieron hacia el modelo, en orden. */
    protected $payloads = [];

    /**
     * Dueño con la extensión de agentes, config con el filtro de cotizaciones apagado y la IA falsa (nada sale a la red).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 176',
            'company_name' => 'Ferretería 176',
            'email'        => 'whatsapp-176-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-176',
            'phone_number_id'          => '5491100000176',
            'webhook_secret'           => 'secreto-176',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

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

    /**
     * Crea un artículo activo con stock del comercio del test.
     *
     * @param  string  $nombre
     * @param  float   $precio
     * @param  array   $extra  Columnas que pisan las de por defecto.
     * @return \App\Models\Article
     */
    protected function articulo($nombre, $precio, array $extra = [])
    {
        return Article::create(array_merge([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => $precio,
            'stock'       => 500,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
        ], $extra));
    }

    /**
     * Le da al comercio una extensión (la crea si la base no la tiene).
     *
     * @param  string  $slug
     * @return void
     */
    protected function dar_extension($slug)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first() ?: ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);

        $this->comercio->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->comercio->load('extencions');
    }

    /**
     * Chat nuevo del comercio.
     *
     * @return \App\Models\WhatsappChat
     */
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

    /**
     * Agrega un mensaje al chat y bumpea el token de debounce.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @param  string  $direccion  'in' | 'out'
     * @param  string  $texto
     * @param  array   $extra  Columnas extra del mensaje (ai_catalog_article_ids, media_type...).
     * @return void
     */
    protected function mensaje(WhatsappChat $chat, $direccion, $texto, array $extra = [])
    {
        WhatsappChatMessage::create(array_merge([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => $direccion,
            'source'           => $direccion === 'in' ? 'cliente' : 'ia',
            'body'             => $texto,
        ], $extra));

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /**
     * Corre el job y devuelve la respuesta guardada (la saliente más nueva). Los pedidos al modelo quedan en `$this->payloads`.
     *
     * @param  \App\Models\WhatsappChat  $chat
     * @return \App\Models\WhatsappChatMessage
     */
    protected function correr_job(WhatsappChat $chat)
    {
        $this->payloads = [];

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
     * El último turno `user` del primer pedido que salió al modelo: el mensaje del cliente, el catálogo y las notas internas del turno.
     *
     * @return string
     */
    protected function ultimo_turno()
    {
        $this->assertNotEmpty($this->payloads, 'Tendría que haber salido un pedido al modelo.');

        $turnos = $this->payloads[0]['messages'];
        $ultimo = $turnos[count($turnos) - 1];

        $this->assertSame('user', $ultimo['role']);

        return is_string($ultimo['content']) ? $ultimo['content'] : json_encode($ultimo['content'], JSON_UNESCAPED_UNICODE);
    }

    /**
     * La línea del catálogo de un artículo en un turno (la que empieza con «- NOMBRE |»), o null si no está.
     *
     * @param  string  $turno
     * @param  \App\Models\Article  $articulo
     * @return string|null
     */
    protected function linea_de($turno, Article $articulo)
    {
        foreach (explode("\n", $turno) as $linea) {

            if (strpos($linea, '- ' . $articulo->name . ' |') === 0) {

                return $linea;
            }
        }

        return null;
    }

    /** Nombre del precinto del caso real (anonimizado: sin marcas ni personas). */
    const PRECINTO = 'PRECINTO PLASTICO COMUN 150MM';

    /** @var \App\Models\Article El precinto ofrecido a $23,59 c/u. */
    protected $precinto;

    /**
     * Arma un chat donde el agente ya ofreció el artículo (su nombre y su precio en el texto, y su id guardado) y el cliente escribió los mensajes dados sin que
     * nadie los haya contestado. Corre el job y devuelve el último turno que vio el modelo.
     *
     * @param  array<int,string>  $entrantes  Mensajes del cliente sin responder, en orden.
     * @param  \App\Models\Article|null  $ofrecido  El artículo ofrecido (el precinto si no se da).
     * @return string
     */
    protected function turno_con(array $entrantes, $ofrecido = null)
    {
        $ofrecido = is_null($ofrecido) ? $this->precinto() : $ofrecido;

        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'hola, necesito ' . strtolower($ofrecido->name));
        $this->mensaje($chat, 'out', 'Tenemos ' . $ofrecido->name . ' a $' . number_format((float) $ofrecido->final_price, 2, ',', '.') . ' c/u.', ['ai_catalog_article_ids' => [(int) $ofrecido->id]]);

        foreach ($entrantes as $texto) {

            $this->mensaje($chat, 'in', $texto);
        }

        $this->correr_job($chat);

        return $this->ultimo_turno();
    }

    /**
     * El precinto del caso (se crea una vez por test).
     *
     * @return \App\Models\Article
     */
    protected function precinto()
    {
        if (is_null($this->precinto)) {

            $this->precinto = $this->articulo(self::PRECINTO, 23.59);
        }

        return $this->precinto;
    }

    /**
     * 🔴 CA9 — Con la marca `art<ID>x100` el cliente recibe «100 × … — $23,59 c/u = $2.359» y el cierre «Subtotal de productos». Con otro producto pedido y
     * sin cubrir, el cierre es «Subtotal parcial», nunca «Subtotal de productos».
     *
     * @group whatsapp
     * @test
     */
    public function test_ca9_con_la_marca_el_cliente_recibe_la_cuenta_y_con_algo_sin_cubrir_el_subtotal_es_parcial()
    {
        $precinto = $this->precinto();

        $this->texto_de_la_ia = "Son 100 unidades.\n[TOTAL:art" . $precinto->id . 'x100]';

        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'hola, necesito precintos comunes de 150 mm');
        $this->mensaje($chat, 'out', 'Tenemos ' . self::PRECINTO . ' a $23,59 c/u.', ['ai_catalog_article_ids' => [(int) $precinto->id]]);
        $this->mensaje($chat, 'in', 'una bolsa de 100');
        $this->mensaje($chat, 'in', 'me confirmarías el precio?');

        $respuesta = $this->correr_job($chat);

        $this->assertStringContainsString('100 × ' . self::PRECINTO . ' — $23,59 c/u = $2.359', $respuesta->body);
        $this->assertStringContainsString('Subtotal de productos: $2.359', $respuesta->body);

        // Otro producto pedido y no cubierto por la marca: el subtotal no puede aparentar ser el del pedido.
        $this->articulo('CINTA AISLADORA NEGRA 20 MTS', 1800);

        $chat_2 = $this->chat();
        $this->mensaje($chat_2, 'in', 'necesito 100 precintos comunes de 150 mm y además 2 cintas aisladoras negras');
        $this->mensaje($chat_2, 'out', 'Tenemos ' . self::PRECINTO . ' a $23,59 c/u.', ['ai_catalog_article_ids' => [(int) $precinto->id]]);
        $this->mensaje($chat_2, 'in', 'me confirmarías el precio?');

        $parcial = $this->correr_job($chat_2);

        $this->assertStringContainsString('Falta confirmar', $parcial->body);
        $this->assertStringContainsString('Subtotal parcial', $parcial->body);
        $this->assertStringNotContainsString('Subtotal de productos', $parcial->body, 'Con algo sin cubrir nunca es «Subtotal de productos».');
    }

    /**
     * 🔴 CA10 — La regla nueva viaja en el prompt: si el producto se vende por unidad y piden «una bolsa» o «un paquete» de N que no existe como producto
     * aparte, va la marca con la cantidad N y no un «?».
     *
     * @group whatsapp
     * @test
     */
    public function test_ca10_la_regla_de_la_bolsa_viaja_en_el_prompt()
    {
        $this->turno_con(['una bolsa de 100', 'me confirmarías el precio?']);

        $prompt = json_encode($this->payloads[0]['system'], JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('una bolsa', $prompt);
        $this->assertStringContainsString('un paquete', $prompt);
    }
}
