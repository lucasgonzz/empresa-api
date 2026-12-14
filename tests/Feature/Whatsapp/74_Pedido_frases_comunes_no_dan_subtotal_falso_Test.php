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
 * Misión soporte-t190-m64, ronda 4 (tests 74) — las frases comunes de un cliente nunca dan un «Subtotal de productos» falso.
 *
 * Principio rector: una omisión del modelo sobre un renglón del detalle anterior se resuelve de UNA de tres formas:
 *  (A) se re-agrega con su cantidad anterior, SÓLO si el cliente no tocó ese producto y ningún renglón nuevo se le parece;
 *  (B) se respeta (quitar o reemplazar), SÓLO con señal explícita de quitar o cambiar en el MISMO segmento del mensaje que lo
 *      nombra (o, para reemplazo, que nombra una palabra del renglón nuevo con el que comparte palabra);
 *  (C) todo lo demás va a «Falta confirmar» con subtotal parcial. Nunca un «Subtotal de productos» con un renglón de más o de menos.
 * Hallazgos de la revisión 3: los verbos de pedido (quiero, dame, mandame) NO son señal de sumar; los nombres de 3 letras (gin, ron)
 * también se reconocen para quitar; las señales se miran por segmento («sacá el gin y sumame un rutini»); y un «dale» sin nombrar
 * productos no es un reemplazo.
 *
 * Mismo fixture que 73_. PHP 7.4.
 */
class Pedido_frases_comunes_no_dan_subtotal_falso_Test extends TestCase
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
            'name'         => 'Comercio whatsapp 74',
            'company_name' => 'Vinoteca 74',
            'email'        => 'whatsapp-f74-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-f74',
            'phone_number_id'          => '5491100000074',
            'webhook_secret'           => 'secreto-f74',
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
            'RM' => $this->articulo('RUTINI MALBEC 750', 85000),
            'LC' => $this->articulo('LUIGI BOSCA CABERNET SAUVIGNON 750', 90000),
            'FM' => $this->articulo('FERNET BRANCA MENTA 750', 20000),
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

    /** Los seis renglones del detalle anterior (con la Red Blend) y su cierre ($419.000). */
    protected function seis_con_red_blend()
    {
        return ['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2];
    }

    /** Claves de los seis renglones del detalle anterior. */
    protected function claves_previas()
    {
        return ['R', 'E', 'N', 'L', 'F', 'G'];
    }


    /**
     * Afirma el invariante del principio rector: si el cuerpo dice «Subtotal de productos» entonces la cuenta de renglones y el
     * importe son exactamente los correctos; si no, tiene que ser un subtotal parcial con «Falta confirmar».
     *
     * @param  \App\Models\WhatsappChatMessage  $mensaje
     * @param  int     $renglones  Cantidad correcta de renglones si el subtotal es completo.
     * @param  string  $importe    Importe correcto si el subtotal es completo (ej. '$421.000').
     * @param  string  $contexto   Frase del caso, para el mensaje de falla.
     * @return bool  true si el subtotal salió completo.
     */
    protected function afirmar_sin_subtotal_falso($mensaje, $renglones, $importe, $contexto)
    {
        if (strpos($mensaje->body, 'Subtotal de productos') !== false) {
            $this->assertSame($renglones, substr_count($mensaje->body, '×'), $contexto . ': cantidad de renglones del subtotal completo.');
            $this->assertStringContainsString('Subtotal de productos: ' . $importe, $mensaje->body, $contexto . ': importe del subtotal completo.');

            return true;
        }

        $this->assertStringContainsString('Falta confirmar', $mensaje->body, $contexto . ': si no es completo, tiene que avisar lo pendiente.');
        $this->assertStringContainsString('Subtotal parcial', $mensaje->body, $contexto);

        return false;
    }

    /**
     * Corre un turno: chat con el detalle de los seis renglones, el entrante y la marca del modelo; devuelve la respuesta.
     *
     * @param  string  $entrante  Mensaje del cliente.
     * @param  array<string,int>  $marca  Renglones de la marca del modelo.
     * @return \App\Models\WhatsappChatMessage
     */
    protected function turno($entrante, array $marca)
    {
        $this->liberar_estado();
        $previo = $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal de productos: $419.000');
        $chat   = $this->chat_con_detalle_previo($previo, $this->claves_previas(), $entrante);

        $this->texto_de_la_ia = "Listo.\n" . $this->marca($marca);

        return $this->correr_job($chat);
    }

    /**
     * 🔴 H1: «quiero / dame / mandame» NO son señal de sumar. La marca trae la Nicasia Malbec y omite la Red Blend: o es un
     * reemplazo ($421.000, seis renglones) o va a pendientes; jamás siete renglones con subtotal completo ($464.000).
     *
     * @group whatsapp
     * @test
     */
    public function test_los_verbos_de_pedido_no_re_agregan_la_variante_vieja()
    {
        $marca = ['R' => 1, 'E' => 1, 'NM' => 1, 'L' => 1, 'F' => 2, 'G' => 2];

        foreach (['quiero la de malbec', 'dame la nicasia malbec', 'mandame la malbec mejor'] as $frase) {
            $mensaje = $this->turno($frase, $marca);
            $this->assertStringContainsString('NICASIA MALBEC 750', $mensaje->body, $frase);
            $completo = $this->afirmar_sin_subtotal_falso($mensaje, 6, '$421.000', $frase);
            if ($completo) {
                $this->assertStringNotContainsString('NICASIA RED BLEND', $mensaje->body, $frase . ': la Red Blend fue reemplazada.');
            }
        }
    }

    /**
     * 🔴 H2a: «gin» tiene 3 letras. «sacá el gin» y «mejor sin el gin» quitan el renglón de Gin: $351.000 completo, cinco renglones.
     *
     * @group whatsapp
     * @test
     */
    public function test_sacar_el_gin_de_tres_letras_se_respeta()
    {
        $marca = ['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'F' => 2];

        foreach (['sacá el gin', 'mejor sin el gin'] as $frase) {
            $mensaje = $this->turno($frase, $marca);
            $this->assertStringNotContainsString('GIN BOMBAY', $mensaje->body, $frase);
            $this->assertStringContainsString('Subtotal de productos: $351.000', $mensaje->body, $frase);
            $this->assertSame(5, substr_count($mensaje->body, '×'), $frase);
        }
    }

    /**
     * 🔴 H2b: las señales se evalúan por segmento. «sacá el gin y sumame un rutini malbec»: el gin se quita (segmento 1) y el Rutini
     * Malbec se suma (segmento 2). Con la caja de Rutini conservada por el modelo, o con la caja omitida (se re-agrega porque el
     * segmento 2 es de sumar): $436.000 completo en los dos casos.
     *
     * @group whatsapp
     * @test
     */
    public function test_sacar_el_gin_y_sumar_un_rutini_malbec_se_evalua_por_segmento()
    {
        $frase = 'sacá el gin y sumame un rutini malbec';

        $mensaje = $this->turno($frase, ['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'RM' => 1]);
        $this->assertStringNotContainsString('GIN BOMBAY', $mensaje->body);
        $this->assertStringContainsString('Subtotal de productos: $436.000', $mensaje->body);
        $this->assertSame(6, substr_count($mensaje->body, '×'));

        // El modelo omitió además la caja de Rutini: el segmento «sumame un rutini malbec» es de sumar, la caja se queda.
        $mensaje = $this->turno($frase, ['E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'RM' => 1]);
        $this->assertStringNotContainsString('GIN BOMBAY', $mensaje->body);
        $this->assertStringContainsString('RUTINI CABERNET MALBEC 750', $mensaje->body);
        $this->assertStringContainsString('Subtotal de productos: $436.000', $mensaje->body, 'La caja vuelve: mismo total que si el modelo la hubiera conservado.');
        $this->assertSame(6, substr_count($mensaje->body, '×'));
    }

    /**
     * 🔴 H3: la intención de sumar quedó ANTES del último detalle (el agente preguntó «¿te confirmo el Rutini Malbec?» y el detalle
     * lo trae en «Falta confirmar»). El cliente responde «dale» o «si, ese» sin nombrar productos y la marca trae el Rutini Malbec
     * sin la caja de Rutini Cabernet: eso NO es un reemplazo. La caja nunca se pierde en silencio: o se re-agrega ($504.000 completo,
     * siete renglones) o queda en «Falta confirmar» con subtotal parcial ($415.000).
     *
     * @group whatsapp
     * @test
     */
    public function test_dale_sin_nombrar_productos_no_pierde_la_caja_de_rutini()
    {
        foreach (['dale', 'si, ese'] as $respuesta) {
            $this->liberar_estado();

            $chat = $this->chat();
            $this->mensaje($chat, 'in', self::PEDIDO_ORIGINAL);
            $this->mensaje($chat, 'out', "Le paso el detalle.\n\n" . $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal de productos: $419.000'), ['ai_catalog_article_ids' => $this->ids_de($this->claves_previas())]);
            $this->mensaje($chat, 'in', 'sumame también un Rutini Malbec');
            $this->mensaje($chat, 'out', "¿Te confirmo el Rutini Malbec 750 a \$85.000?\n\n" . $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal parcial, sin lo que falta confirmar: $419.000', ['Rutini Malbec']), ['ai_catalog_article_ids' => $this->ids_de(array_merge($this->claves_previas(), ['RM']))]);
            $this->mensaje($chat, 'in', $respuesta);

            $this->texto_de_la_ia = "Listo.\n" . $this->marca(['E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2, 'RM' => 1]);
            $mensaje = $this->correr_job($chat);

            $this->assertStringContainsString('RUTINI MALBEC 750', $mensaje->body, $respuesta);
            if (strpos($mensaje->body, 'Subtotal de productos') !== false) {
                $this->assertStringContainsString('RUTINI CABERNET MALBEC 750', $mensaje->body, $respuesta . ': la caja no se pierde.');
                $this->assertSame(7, substr_count($mensaje->body, '×'), $respuesta);
                $this->assertStringContainsString('Subtotal de productos: $504.000', $mensaje->body, $respuesta);
            } else {
                $this->assertStringContainsString('Falta confirmar', $mensaje->body, $respuesta);
                $this->assertStringContainsString('RUTINI CABERNET', $mensaje->body, $respuesta . ': la caja queda como pendiente.');
                $this->assertStringContainsString('Subtotal parcial, sin lo que falta confirmar: $415.000', $mensaje->body, $respuesta);
            }
        }
    }

    /**
     * Control: las respuestas cortas de variante y los cambios explícitos siguen reemplazando ($421.000, seis renglones).
     *
     * @group whatsapp
     * @test
     */
    public function test_controles_de_reemplazo_siguen_igual()
    {
        $marca = ['R' => 1, 'E' => 1, 'NM' => 1, 'L' => 1, 'F' => 2, 'G' => 2];

        foreach (['la de malbec', 'no, mejor la malbec'] as $frase) {
            $mensaje = $this->turno($frase, $marca);
            $this->assertStringNotContainsString('NICASIA RED BLEND', $mensaje->body, $frase);
            $this->assertStringContainsString('Subtotal de productos: $421.000', $mensaje->body, $frase);
            $this->assertSame(6, substr_count($mensaje->body, '×'), $frase);
        }
    }

    /**
     * Control: «no quiero la nicasia» quita el renglón: $376.000 completo, cinco renglones.
     *
     * @group whatsapp
     * @test
     */
    public function test_no_quiero_la_nicasia_quita_el_renglon()
    {
        $mensaje = $this->turno('no quiero la nicasia', ['R' => 1, 'E' => 1, 'L' => 1, 'F' => 2, 'G' => 2]);

        $this->assertStringNotContainsString('NICASIA', $mensaje->body);
        $this->assertStringContainsString('Subtotal de productos: $376.000', $mensaje->body);
        $this->assertSame(5, substr_count($mensaje->body, '×'));
    }

    /**
     * Control: una pregunta que nombra el Fernet no es una orden de quitarlo. El modelo omite el Fernet: nunca un total completo sin
     * él (se re-agrega: $419.000 con los dos Fernet).
     *
     * @group whatsapp
     * @test
     */
    public function test_una_pregunta_sobre_el_fernet_no_lo_quita()
    {
        $mensaje = $this->turno('el fernet es branca?', ['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'G' => 2]);

        $this->assertStringContainsString('FERNET BRANCA 750', $mensaje->body, 'El Fernet no se pierde.');
        $this->afirmar_sin_subtotal_falso($mensaje, 6, '$419.000', 'el fernet es branca?');
    }

    /**
     * Control: «dale» sin renglón nuevo y con la caja de Rutini omitida: se re-agrega ($419.000, seis renglones).
     *
     * @group whatsapp
     * @test
     */
    public function test_dale_sin_renglon_nuevo_re_agrega_la_caja()
    {
        $mensaje = $this->turno('dale', ['E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2]);

        $this->assertStringContainsString('• 1 caja de 6 × RUTINI CABERNET MALBEC 750 — $89.000', $mensaje->body);
        $this->assertStringContainsString('Subtotal de productos: $419.000', $mensaje->body);
        $this->assertSame(6, substr_count($mensaje->body, '×'));
    }

    /**
     * Control: «me pasás el total?» con el Fernet omitido: el Fernet se re-agrega ($419.000, seis renglones).
     *
     * @group whatsapp
     * @test
     */
    public function test_me_pasas_el_total_re_agrega_lo_omitido()
    {
        $mensaje = $this->turno('me pasás el total?', ['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'G' => 2]);

        $this->assertStringContainsString('• 2 × FERNET BRANCA 750', $mensaje->body);
        $this->assertStringContainsString('Subtotal de productos: $419.000', $mensaje->body);
        $this->assertSame(6, substr_count($mensaje->body, '×'));
    }
}
