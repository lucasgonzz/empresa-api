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
 * Misión asistente-diario-20261217 (tanda B), unidad B2 / W13 — el importe de un renglón lo calcula el servidor, no el modelo.
 *
 * 🔴 EL CASO REAL. Un cliente pidió «una bolsa de 100» precintos y preguntó «me confirmarías el precio»: el agente le había ofrecido el precinto a $23,59 c/u,
 * pero después contestó que el importe lo confirmaba el equipo (y en otros mensajes ni marcó el pedido). Con la marca `art<ID>x100` el sistema ya escribe
 * «100 × … — $23,59 c/u = $2.359»; lo que faltaba era que el modelo recibiera la cuenta hecha y supiera que el producto, vendido por unidad, no necesita un
 * «?» por la bolsa. No se repite R4 (15/12): no hay reintento ni se agrega un total; el número que ve el cliente sale de `[TOTAL]`, que pasa por la
 * reconciliación (si falta un producto, «Subtotal parcial»).
 *
 * Contrato (PLAN §2 B2 y §6 CA8 a CA10):
 *  - si en los mensajes sin responder el cliente pregunta un precio o un importe, el turno lleva una nota con la cuenta hecha:
 *    «100 × <nombre> (Ref art12) = $2.359» (hasta 3 artículos ya ofrecidos y con stock, con precio, que no se vendan por caja; hasta 2 cantidades de los
 *    últimos 8 mensajes del cliente, enteros de 2 a 9999). Se excluyen medidas (mm, cm, m, pulgadas, kg, litros), decimales, fracciones, horas, «3x50» y lo
 *    seguido de «mil» o «pesos» o precedido por «$». «150 mm x 100» da 100;
 *  - la nota dice que es el importe de ESE producto y no del pedido, y que para darlo hay que mandar `[TOTAL:…]` con TODO el pedido;
 *  - la regla del prompt suma: si el producto se vende por unidad y piden «una bolsa» o «un paquete» de N que no existe como producto aparte, va la marca
 *    con la cantidad N y no un «?».
 *
 * Sin pregunta de precio, sin cantidad, con sólo medidas, con un artículo por caja o agotado: no hay nota (no regresión, ya verde). Que el modelo use la cuenta
 * es una indicación, no una garantía. Sin red. PHP 7.4.
 *
 * @group whatsapp
 */
class Test176_Importe_de_un_renglon_Test extends TestCase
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
     * 🔴 CA8 — La charla de los precintos (ofrecido a $23,59; «una bolsa de 100»; «me confirmarías el precio»): el pedido al modelo lleva la cuenta hecha
     * «100 × … (Ref art<ID>) = $2.359» y le indica que es el importe de ese producto y que el pedido va en `[TOTAL:…]`.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca8_el_pedido_al_modelo_lleva_la_cuenta_hecha()
    {
        $turno = $this->turno_con(['una bolsa de 100', 'me confirmarías el precio?']);

        $this->assertStringContainsString('100 × ' . self::PRECINTO . ' (Ref art' . $this->precinto->id . ') = $2.359', $turno, 'La nota trae la cuenta hecha por el servidor.');
        $this->assertStringContainsString('[TOTAL:', $turno, 'La nota dice que, para dar el importe, va la marca con TODO el pedido.');
    }

    /**
     * 🔴 CA8 (no de más) — Con «24 mil pesos» en el mensaje no aparece ninguna cuenta con 24; y esa frase no le quita la cuenta de la bolsa de 100 cuando
     * viene junto.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca8_veinticuatro_mil_pesos_no_es_una_cantidad()
    {
        $solo_plata = $this->turno_con(['tengo 24 mil pesos para gastar, ¿cuánto me sale el precinto?']);

        $this->assertStringNotContainsString('(Ref art', $solo_plata, 'Sin cantidad no hay cuenta.');
        $this->assertDoesNotMatchRegularExpression('/\b24 ×/u', $solo_plata);

        $this->precinto = null;

        $con_bolsa = $this->turno_con(['una bolsa de 100, tengo 24 mil pesos', '¿cuánto sale?']);

        $this->assertStringContainsString('100 × ' . self::PRECINTO, $con_bolsa);
        $this->assertDoesNotMatchRegularExpression('/\b24 ×/u', $con_bolsa, 'Los «24 mil» no son una cantidad.');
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
     * CA10 (no regresión, ya verde) — Sin nota si el cliente no pregunta un precio, si no hay cantidad, o si los únicos números son medidas («150 mm»,
     * «3x50», «2,5»), fracciones, horas o plata.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca10_sin_pregunta_cantidad_o_con_solo_medidas_no_hay_cuenta()
    {
        $casos = [
            'sin preguntar el precio'      => ['una bolsa de 100'],
            'sin cantidad'                 => ['me confirmarías el precio de los precintos?'],
            'solo la medida en mm'         => ['los precintos de 150 mm, ¿cuánto sale?'],
            'solo ancho por largo'         => ['precinto de 3x50, ¿cuánto sale?'],
            'solo un decimal'              => ['precinto de 2,5, ¿cuánto sale?'],
            'solo centímetros'             => ['precinto de 20 cm, ¿cuánto sale?'],
            'solo una fracción'            => ['precinto de 3/4, ¿cuánto sale?'],
            'solo una hora'                => ['paso a las 18 por los precintos, ¿cuánto sale?'],
            'solo plata con signo'         => ['tengo $5000, ¿cuánto sale el precinto?'],
            'solo kilos'                   => ['precinto para 25 kg, ¿cuánto sale?'],
        ];

        foreach ($casos as $caso => $entrantes) {

            $turno = $this->turno_con($entrantes);

            $this->assertStringNotContainsString('(Ref art', $turno, $caso . ': no hay cuenta hecha.');
        }
    }

    /**
     * CA10 (no regresión, ya verde) — Tampoco hay cuenta con un artículo que se vende por caja ni con uno agotado: el primero cambia la unidad del precio y el
     * segundo no se ofrece.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca10_ni_por_caja_ni_agotado()
    {
        // Por caja: vinoteca + presentación + precio calculado (el Rutini del test 78).
        $this->dar_extension('vinoteca');

        $por_caja = $this->articulo('PRECINTO CAJA CERRADA 150MM', 89000, ['cost' => 1000, 'percentage_gain' => 50, 'presentacion' => 6]);

        $turno_caja = $this->turno_con(['quiero 3, ¿cuánto sale?'], $por_caja);

        $this->assertStringContainsString('Precio por: caja de 6', $turno_caja, 'El fixture: se vende por caja.');
        $this->assertStringNotContainsString('(Ref art', $turno_caja, 'Un artículo por caja no lleva cuenta.');

        // Agotado.
        $agotado = $this->articulo('PRECINTO AGOTADO 150MM', 23.59, ['stock' => 0]);

        $turno_agotado = $this->turno_con(['quiero 100, ¿cuánto sale?'], $agotado);

        $this->assertStringNotContainsString('(Ref art', $turno_agotado, 'Un artículo agotado no lleva cuenta.');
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

    // ---------------------------------------------------------------------
    // Ronda 2 de la revisión: lista de ADMISIÓN
    // ---------------------------------------------------------------------

    /**
     * 🔴 R2 — Sólo hay cuenta con UN artículo ofrecido y UNA cantidad escrita de forma inequívoca. Cualquier otro número que no sea una medida con unidad (o plata)
     * o dos lecturas posibles → sin cuenta. Estas frases nunca dan una cantidad de precintos.
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_lo_que_no_es_una_cantidad_inequivoca_no_da_cuenta()
    {
        $frases = [
            '60 x 60 cm', '3 x 50 metros', 'Av. San Martin 123', 'lo necesito para el del 8', 'precintos de 60 dientes', 'con 30% de descuento', 'en 3 cuotas',
            'me lo dejas en 5000', 'codigo 4521', 'mi telefono es 341 555 1234', 'puedo pasar entre las 9 y las 13', 'para un disco de 115', 'somos 10 personas',
            '3" y media', 'una bolsa de 100, me lo dejas en 5000', 'quiero 100 unidades o 200',
        ];

        foreach ($frases as $frase) {

            $this->precinto = null;

            $turno = $this->turno_con([$frase, '¿cuánto sale?']);

            $this->assertStringNotContainsString('(Ref art', $turno, '«' . $frase . '»: no es una cantidad inequívoca, sin cuenta.');
        }
    }

    /**
     * 🔴 R2 — Las formas que SÍ se admiten: «bolsa|paquete|caja|blister|pack de N», «N unidades|u|uds», «N <palabra del artículo>» pegadas y «<medida con unidad> x N».
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_las_formas_inequivocas_dan_la_cuenta()
    {
        $frases = ['una bolsa de 100', 'un paquete de 100 unidades', 'quiero 100 unidades', 'necesito 100 u', 'quiero 100 precintos', 'los de 150 mm x 100', 'un pack de 100'];

        foreach ($frases as $frase) {

            $this->precinto = null;

            $turno = $this->turno_con([$frase, '¿cuánto sale?']);

            $this->assertStringContainsString('100 × ' . self::PRECINTO . ' (Ref art', $turno, '«' . $frase . '»: cantidad inequívoca, con cuenta.');
            $this->assertStringContainsString('= $2.359', $turno);
        }
    }

    /**
     * 🔴 R2 — Con dos artículos posibles tampoco hay cuenta, y la nota dice lo que corresponde: es la cuenta de ese producto SI el cliente pide esa cantidad; no
     * manda corregir al cliente y el «lo confirma el equipo» es sólo del total con envío.
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_con_dos_articulos_no_hay_cuenta_y_el_texto_de_la_nota_es_el_correcto()
    {
        $uno = $this->precinto();
        $dos = $this->articulo('PRECINTO PLASTICO NEGRO 150MM', 31.5);

        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'hola, necesito precintos');
        $this->mensaje($chat, 'out', 'Tenemos ' . $uno->name . ' a $23,59 y ' . $dos->name . ' a $31,50.', ['ai_catalog_article_ids' => [(int) $uno->id, (int) $dos->id]]);
        $this->mensaje($chat, 'in', 'una bolsa de 100, ¿cuánto sale?');

        $this->correr_job($chat);

        $this->assertStringNotContainsString('(Ref art', $this->ultimo_turno(), 'Dos artículos posibles: sin cuenta.');

        $this->precinto = null;

        $turno = $this->turno_con(['una bolsa de 100', '¿cuánto sale?']);

        $this->assertStringContainsString('si el cliente pide esa cantidad', $turno);
        $this->assertStringNotContainsString('corregilo con estos números', $turno);
        $this->assertStringContainsString('el total con envío lo confirma el equipo', $turno);
    }
}
