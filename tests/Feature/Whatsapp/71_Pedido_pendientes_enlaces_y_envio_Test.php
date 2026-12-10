<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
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
 * Misión soporte-t190-m64 (tests 71) — renglones pendientes declarados («?...»), y sin bloques ajenos mientras se arma un pedido: no
 * se mandan enlaces ni la regla de envío si el cliente no los pidió; un artículo dado de baja o una marca inválida dan texto claro.
 *
 * Caso real (ticket #190, Truvari, vinoteca): pedido de «una caja de Rutini, El Enemigo, Nicasia y Luigi Bosca, dos botellas de
 * Fernet y dos gin Bombay». Tras aclarar la variante de Nicasia, el total omitió Rutini y Fernet con un subtotal que parecía
 * completo; «te faltó el rutini» acusó recibo y lo volvió a omitir. K1 (68_/69_) calcula el subtotal desde la marca [TOTAL:...]
 * pero confía en que el modelo repita TODOS los renglones. Estos tests fijan que el SISTEMA conserva el pedido entre turnos.
 *
 * Fixture (precios de 68_): RUTINI CABERNET MALBEC 750 $89.000 por caja de 6 (extensión vinoteca), EL ENEMIGO MALBEC 750 $102.000,
 * NICASIA RED BLEND 750 $43.000, NICASIA MALBEC 750 $45.000, LUIGI BOSCA MALBEC 750 $81.000, FERNET BRANCA 750 $18.000, GIN BOMBAY 700
 * $34.000, y tres malbecs de relleno para que «malbec» no sea una palabra distintiva.
 *
 * PHP 7.4.
 */
class Pedido_pendientes_enlaces_y_envio_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Pedido original del cliente en el caso real. */
    const PEDIDO_ORIGINAL = 'quiero una caja de Rutini, El Enemigo, Nicasia y Luigi Bosca, dos botellas de Fernet y dos gin Bombay';

    /** Frase fija que el filtro de cotizaciones pone cuando deriva. */
    const FRASE_FIJA = 'El costo de envío y el total final los confirma el equipo en breve.';

    /** Regla de envío de Truvari en tres renglones. */
    const REGLA_DE_ENVIO = "Envío sin cargo en Córdoba capital con compras desde \$80.000.\nEn Córdoba capital, para compras de menos de \$80.000, el envío cuesta \$7.000.\nA La Calera, Villa Allende y Carlos Paz se suma el peaje.";

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var string Lo que contesta el modelo. */
    protected $texto_de_la_ia = 'Le paso el detalle.';

    /** @var array<string,\App\Models\Article> Artículos del caso, por clave corta (R, E, N, NM, L, F, G). */
    protected $articulos = [];

    /**
     * Dueño con la extensión de agentes y vinoteca, config con el filtro apagado, los artículos del caso y la IA falsa.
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
            'name'         => 'Comercio whatsapp 71',
            'company_name' => 'Vinoteca 71',
            'email'        => 'whatsapp-f71-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-f71',
            'phone_number_id'          => '5491100000071',
            'webhook_secret'           => 'secreto-f71',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);
        $this->dar_extension('vinoteca');

        // Rutini se vende por caja de 6 (presentación 6): su renglón dice «1 caja de 6 × ...».
        $rutini = Article::create([
            'name' => 'RUTINI CABERNET MALBEC 750', 'user_id' => $this->comercio->id, 'status' => 'active', 'cost' => 1000,
            'percentage_gain' => 50, 'final_price' => 89000, 'stock' => 10, 'presentacion' => 6,
            'slug' => 'rutini-cabernet-' . uniqid(),
        ]);

        $this->articulos = [
            'R'  => $rutini,
            'E'  => $this->articulo('EL ENEMIGO MALBEC 750', 102000),
            'N'  => $this->articulo('NICASIA RED BLEND 750', 43000),
            'NM' => $this->articulo('NICASIA MALBEC 750', 45000),
            'L'  => $this->articulo('LUIGI BOSCA MALBEC 750', 81000),
            'F'  => $this->articulo('FERNET BRANCA 750', 18000),
            'G'  => $this->articulo('GIN BOMBAY 700', 34000),
        ];

        // Malbecs de relleno: hacen que «malbec» esté en muchos nombres y no sirva para identificar un renglón.
        foreach (['CATENA ZAPATA MALBEC 750', 'TRAPICHE MALBEC 750', 'ALMA NEGRA MALBEC 750'] as $nombre) {
            $this->articulo($nombre, 30000);
        }

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'    => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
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
     * @return \App\Models\Article
     */
    protected function articulo($nombre, $precio)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => $precio,
            'stock'       => 10,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
        ]);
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
     * Chat nuevo.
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
     * @param  array   $extra  Columnas extra del mensaje (ai_catalog_article_ids...).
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
     * Cuerpos (JSON) de los requests que salieron al modelo, en orden.
     *
     * @return array<int,array>
     */
    protected function requests_al_modelo()
    {
        $salida = [];
        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $salida[] = $par[0]->data();
            }
        }

        return $salida;
    }

    /**
     * Arma una marca [TOTAL:...] desde pares clave => cantidad (en ese orden) y pendientes opcionales.
     *
     * @param  array<string,int>  $renglones  Clave corta del artículo => cantidad.
     * @param  array<int,string>  $pendientes  Piezas «?texto» ya escritas.
     * @return string
     */
    protected function marca(array $renglones, array $pendientes = [])
    {
        $piezas = [];
        foreach ($renglones as $clave => $cantidad) {
            $piezas[] = 'art' . $this->articulos[$clave]->id . 'x' . $cantidad;
        }
        foreach ($pendientes as $pendiente) {
            $piezas[] = $pendiente;
        }

        return '[TOTAL:' . implode(', ', $piezas) . ']';
    }

    /**
     * Línea de detalle como la escribe el sistema (precio por unidad y total del renglón si la cantidad es mayor a 1).
     *
     * @param  string  $clave     Clave corta del artículo.
     * @param  int     $cantidad
     * @return string
     */
    protected function renglon($clave, $cantidad)
    {
        $articulo = $this->articulos[$clave];
        $precio   = (float) $articulo->final_price;
        $unidad   = $clave === 'R' ? ($cantidad === 1 ? '1 caja de 6' : $cantidad . ' cajas de 6') : (string) $cantidad;
        $linea    = '• ' . $unidad . ' × ' . $articulo->name . ' — $' . number_format($precio, 0, ',', '.');
        if ($cantidad > 1) {
            $linea .= ' c/u = $' . number_format($precio * $cantidad, 0, ',', '.');
        }

        return $linea;
    }

    /**
     * Cuerpo de un «Detalle del pedido» tal como lo deja el sistema en un turno anterior.
     *
     * @param  array<string,int>  $renglones  Clave corta => cantidad.
     * @param  string             $cierre     Línea de subtotal (con su importe), tal cual.
     * @param  array<int,string>  $pendientes  Textos de «Falta confirmar».
     * @return string
     */
    protected function detalle_previo(array $renglones, $cierre, array $pendientes = [])
    {
        $lineas = ['Detalle del pedido:'];
        foreach ($renglones as $clave => $cantidad) {
            $lineas[] = $this->renglon($clave, $cantidad);
        }
        if (! empty($pendientes)) {
            $lineas[] = 'Falta confirmar:';
            foreach ($pendientes as $pendiente) {
                $lineas[] = '• ' . $pendiente;
            }
        }
        $lineas[] = $cierre;
        $lineas[] = 'El envío no está incluido: te lo confirmamos aparte.';

        return implode("\n", $lineas);
    }

    /**
     * Ids de los artículos de las claves dadas (lo que el sistema recuerda en ai_catalog_article_ids del detalle).
     *
     * @param  array<int,string>  $claves
     * @return array<int,int>
     */
    protected function ids_de(array $claves)
    {
        $ids = [];
        foreach ($claves as $clave) {
            $ids[] = (int) $this->articulos[$clave]->id;
        }

        return $ids;
    }

    /**
     * Chat con el pedido original, un detalle previo del sistema y el entrante que sigue.
     *
     * @param  string  $detalle    Cuerpo del detalle previo (con o sin texto del modelo delante).
     * @param  array<int,string>  $claves_del_detalle  Claves de los artículos que recuerda el detalle.
     * @param  string  $entrante   Mensaje nuevo del cliente (sin responder).
     * @return \App\Models\WhatsappChat
     */
    protected function chat_con_detalle_previo($detalle, array $claves_del_detalle, $entrante)
    {
        $chat = $this->chat();
        $this->mensaje($chat, 'in', self::PEDIDO_ORIGINAL);
        $this->mensaje($chat, 'out', "Le paso el detalle.\n\n" . $detalle, ['ai_catalog_article_ids' => $this->ids_de($claves_del_detalle)]);
        $this->mensaje($chat, 'in', $entrante);

        return $chat;
    }

    /**
     * Chat del caso real SIN detalle previo: pedido original, el agente pregunta la variante de Nicasia y el cliente la aclara.
     *
     * @param  array<int,string>  $entrantes_extra  Entrantes que siguen a «la de malbec».
     * @return \App\Models\WhatsappChat
     */
    protected function chat_sin_detalle_previo(array $entrantes_extra)
    {
        $chat = $this->chat();
        $this->mensaje($chat, 'in', self::PEDIDO_ORIGINAL);
        $this->mensaje($chat, 'out', '¿Qué Nicasia querés, Red Blend o Malbec?');
        $this->mensaje($chat, 'in', 'la de malbec');
        foreach ($entrantes_extra as $texto) {
            $this->mensaje($chat, 'in', $texto);
        }

        return $chat;
    }

    /**
     * Pone en null el ai_status de todo para poder correr otro turno en el mismo método de test.
     *
     * @return void
     */
    protected function liberar_estado()
    {
        WhatsappChatMessage::query()->update(['ai_status' => null]);
    }

    /**
     * Carga la regla de envío y el flag del filtro de cotizaciones.
     *
     * @param  bool  $filtro_prendido
     * @return void
     */
    protected function cargar_envio($filtro_prendido)
    {
        $this->config->shipping_rule            = self::REGLA_DE_ENVIO;
        $this->config->derivar_cotizacion_envio = $filtro_prendido;
        $this->config->save();
    }

    /**
     * 🔴 CA6 — Variante pendiente declarada por el modelo, sin bloques ajenos. El cliente hace el pedido original; el modelo
     * pregunta la variante de Nicasia, se le escapa un link y marca el resto con «?Nicasia (falta elegir la variante)». Con regla
     * de envío cargada y filtro prendido, la saliente: empieza con la pregunta, no trae https://, lista 5 renglones, «Falta
     * confirmar» con Nicasia, subtotal PARCIAL $376.000 (89.000 + 102.000 + 81.000 + 36.000 + 68.000), no dice «no pude cotizar»
     * (sí se puede: falta elegir), no agrega la regla de envío y no abre consulta (el agente ya le está preguntando al cliente).
     * Hoy FALLA: la pieza «?...» es ilegible («no pude cotizar», sin subtotal) y el link sale.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca6_variante_pendiente_sin_link_ni_envio()
    {
        $this->cargar_envio(true);

        $chat = $this->chat();
        $this->mensaje($chat, 'in', self::PEDIDO_ORIGINAL);

        $this->texto_de_la_ia = "¿Qué Nicasia querés: Red Blend o Malbec? Mirala acá: https://tienda.test/nicasia\n"
            . $this->marca(['R' => 1, 'E' => 1, 'L' => 1, 'F' => 2, 'G' => 2], ['?Nicasia (falta elegir la variante)']);
        $mensaje = $this->correr_job($chat);

        $this->assertStringStartsWith('¿Qué Nicasia querés: Red Blend o Malbec?', $mensaje->body);
        $this->assertStringNotContainsString('https://', $mensaje->body, 'Armando el pedido no se mandan links que el cliente no pidió.');
        $this->assertSame(5, substr_count($mensaje->body, '×'), 'Cinco renglones cotizados.');
        $this->assertStringContainsString("Falta confirmar:\n• Nicasia (falta elegir la variante)", $mensaje->body);
        $this->assertStringContainsString('Subtotal parcial, sin lo que falta confirmar: $376.000', $mensaje->body);
        $this->assertStringNotContainsString('Subtotal de productos', $mensaje->body);
        $this->assertStringNotContainsString('Hay un producto que no pude cotizar', $mensaje->body, 'Es una variante a elegir, no un producto imposible de cotizar.');
        $this->assertStringNotContainsString('Nuestra regla de envío:', $mensaje->body, 'Nadie habló de envío.');
        $this->assertNotSame('consulta', $mensaje->ai_follow_up, 'Un pendiente declarado por el modelo no abre consulta.');
    }

    /**
     * 🔴 CA7 — El bloque «Nuestra regla de envío:» sólo sale si se habló de envío (regla cargada, filtro prendido, sin marca).
     *  (a) El cliente aclara la variante y el modelo escribe «Con eso el total te queda $421.000.»: el filtro deriva esa frase
     *      (frase fija) pero NO se agrega la regla de envío, porque nadie preguntó por envío. [rojo hoy]
     *  (b) Igual, pero el cliente pregunta «¿y cuánto sale el envío a La Calera?»: el bloque sí sale. [no regresión, verde hoy]
     *
     * @group whatsapp
     * @test
     */
    public function test_ca7_bloque_de_envio_solo_si_se_hablo_de_envio()
    {
        $this->cargar_envio(true);

        // (a) Sin hablar de envío.
        $chat = $this->chat();
        $this->mensaje($chat, 'in', self::PEDIDO_ORIGINAL);
        $this->mensaje($chat, 'in', 'la de malbec');
        $this->texto_de_la_ia = 'Perfecto, la Nicasia Malbec. Con eso el total te queda $421.000.';
        $mensaje = $this->correr_job($chat);
        $this->assertStringNotContainsString('Nuestra regla de envío:', $mensaje->body, '(a) Nadie habló de envío: no sale la regla.');
        $this->assertStringContainsString(self::FRASE_FIJA, $mensaje->body, '(a) La derivación de la frase del total sigue como hoy.');
        $this->liberar_estado();

        // (b) El cliente pregunta por el envío a La Calera.
        $chat = $this->chat();
        $this->mensaje($chat, 'in', self::PEDIDO_ORIGINAL);
        $this->mensaje($chat, 'in', 'la de malbec, ¿y cuánto sale el envío a La Calera?');
        $this->texto_de_la_ia = 'Perfecto, la Nicasia Malbec. Con eso el total te queda $421.000.';
        $mensaje = $this->correr_job($chat);
        $this->assertStringContainsString('Nuestra regla de envío:', $mensaje->body, '(b) El cliente preguntó por envío: la regla sale.');
        $this->assertStringContainsString('A La Calera, Villa Allende y Carlos Paz se suma el peaje.', $mensaje->body, '(b) La regla va literal.');
    }

    /**
     * 🔴 CA8 — Los enlaces sólo salen si el cliente los pide, en un turno con marca [TOTAL].
     *  (a) «me pasás el total?»: el link que el modelo escribió se saca y el texto sigue empezando con «Te paso el detalle.».
     *      [rojo hoy]
     *  (b) «me pasás el total y el link del rutini?»: el link queda. [no regresión, verde hoy]
     * Además el prompt fijo tiene la regla nueva («Pasalo sólo si el cliente pide el link») y conserva intacta la oración del
     * link que fija 7_. [rojo hoy por la regla nueva]
     *
     * @group whatsapp
     * @test
     */
    public function test_ca8_enlaces_solo_si_los_pide()
    {
        $marca = $this->marca(['R' => 1, 'E' => 1, 'NM' => 1, 'L' => 1, 'F' => 2, 'G' => 2]);

        // (a) No pidió links.
        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'me pasás el total?');
        $this->texto_de_la_ia = "Te paso el detalle. Podés verlo acá: https://tienda.test/rutini\n" . $marca;
        $mensaje = $this->correr_job($chat);
        $this->assertStringNotContainsString('https://', $mensaje->body, '(a) El cliente no pidió links.');
        $this->assertStringStartsWith('Te paso el detalle.', $mensaje->body, '(a)');
        $this->assertStringContainsString('Subtotal de productos: $421.000', $mensaje->body, '(a) El bloque del sistema no se toca.');
        $this->liberar_estado();

        // (b) Pidió el link.
        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'me pasás el total y el link del rutini?');
        $this->texto_de_la_ia = "Te paso el detalle. Podés verlo acá: https://tienda.test/rutini\n" . $marca;
        $mensaje = $this->correr_job($chat);
        $this->assertStringContainsString('https://tienda.test/rutini', $mensaje->body, '(b) El cliente pidió el link: queda.');

        // El prompt fijo: regla nueva y oración original del link (la fija 7_).
        $requests = $this->requests_al_modelo();
        $this->assertNotEmpty($requests);
        $system = is_string($requests[0]['system']) ? $requests[0]['system'] : json_encode($requests[0]['system'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Pasalo sólo si el cliente pide el link', $system, 'La regla nueva del link tiene que viajar en el prompt.');
        $this->assertStringContainsString('Si un producto del catálogo de abajo trae un Link, podés pasárselo al cliente tal cual, sin modificarlo.', $system, 'La oración que fija 7_ queda intacta.');
    }

    /**
     * 🔴 CA9 — Dato inválido o conflicto recuperable: texto claro, nunca respuesta vacía ni excepción.
     *  (a) El Fernet se dio de baja entre turnos (detalle previo de seis; el cliente dice «dale»; el modelo marca los otros cinco):
     *      lista 5 renglones, «Falta confirmar: • FERNET BRANCA 750 (no está disponible ahora)» y subtotal parcial $383.000
     *      (419.000 - 36.000). [rojo hoy: el renglón se descarta en silencio y el subtotal sale como completo]
     *  (b) Marca con una referencia repetida y un «?» vacío: Fernet se suma (x2) como en K1 y sale «no pude cotizar» sin
     *      subtotal. [no regresión, verde hoy]
     *  (c) En ambos la saliente tiene cuerpo no vacío.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca9_articulo_dado_de_baja_y_marca_invalida_dan_texto_claro()
    {
        // (a) Fernet dado de baja.
        $previo = $this->detalle_previo(
            ['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2],
            'Subtotal de productos: $419.000'
        );
        $chat = $this->chat_con_detalle_previo($previo, ['R', 'E', 'N', 'L', 'F', 'G'], 'dale');
        $this->articulos['F']->status = 'inactive';
        $this->articulos['F']->save();

        $this->texto_de_la_ia = "Perfecto, te lo armo.\n" . $this->marca(['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'G' => 2]);
        $mensaje = $this->correr_job($chat);

        $this->assertNotSame('', trim((string) $mensaje->body), '(a)(c) La respuesta no puede quedar vacía.');
        $this->assertSame(5, substr_count($mensaje->body, '×'), '(a) Cinco renglones cotizados.');
        $this->assertStringContainsString("Falta confirmar:\n• FERNET BRANCA 750 (no está disponible ahora)", $mensaje->body, '(a)');
        $this->assertStringContainsString('Subtotal parcial, sin lo que falta confirmar: $383.000', $mensaje->body, '(a)');
        $this->assertStringNotContainsString('Subtotal de productos', $mensaje->body, '(a)');
        $this->liberar_estado();

        // El Fernet vuelve a estar activo: la parte (b) prueba la Ref repetida de un artículo vendible, no la baja de (a).
        $this->articulos['F']->status = 'active';
        $this->articulos['F']->save();

        // (b) Marca inválida: Ref repetida y «?» vacío (sin detalle previo ni pedido original, para aislar el caso).
        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'me pasás el total?');
        $fernet = $this->articulos['F']->id;
        $this->texto_de_la_ia = "Le paso el detalle.\n[TOTAL:art" . $fernet . 'x1, art' . $fernet . 'x1, ?]';
        $mensaje = $this->correr_job($chat);

        $this->assertNotSame('', trim((string) $mensaje->body), '(b)(c) La respuesta no puede quedar vacía.');
        $this->assertStringContainsString('• 2 × FERNET BRANCA 750 — $18.000 c/u = $36.000', $mensaje->body, '(b) La Ref repetida se suma.');
        $this->assertStringContainsString('Hay un producto que no pude cotizar', $mensaje->body, '(b) El «?» vacío es ilegible.');
        $this->assertStringNotContainsString('Subtotal de productos', $mensaje->body, '(b)');
    }
}
