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
 * Misión soporte-t190-m64, ronda 2 (tests 72) — hallazgos de la revisión 1 sobre `merge_with_previous`:
 *
 *  - Cambio de variante nombrando SÓLO la variante («la de malbec», «no, mejor la malbec»): el detalle anterior trae NICASIA RED
 *    BLEND, la marca trae NICASIA MALBEC. Es un reemplazo decidido en la conversación: la Red Blend NO se re-agrega.
 *  - Una mención del producto que no es quitar ni cambiar («el fernet es branca?») NO es una orden de quitarlo: si la marca lo
 *    omite, el sistema lo re-agrega con su cantidad anterior. Sólo se respeta la omisión con señal de quitar o cambiar.
 *  - No regresión: «sacá el fernet» sigue quitándolo.
 *
 * Mismo fixture que 70_ (precios de 68_). PHP 7.4.
 */
class Pedido_cambio_de_variante_y_menciones_Test extends TestCase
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
            'name'         => 'Comercio whatsapp 72',
            'company_name' => 'Vinoteca 72',
            'email'        => 'whatsapp-f72-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-f72',
            'phone_number_id'          => '5491100000072',
            'webhook_secret'           => 'secreto-f72',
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

    /** Los seis renglones del detalle anterior (con la Red Blend) y su cierre. */
    protected function seis_con_red_blend()
    {
        return ['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2];
    }

    /**
     * 🔴 (i) y (ii) Cambio de variante nombrando sólo la variante. El detalle anterior de seis renglones trae NICASIA RED BLEND; el
     * cliente dice «la de malbec» (o «no, mejor la malbec») y la marca trae NICASIA MALBEC. Debe quedar sólo NICASIA MALBEC
     * ($421.000). Hoy FALLA: la Red Blend se re-agrega (7 renglones, $464.000).
     *
     * @group whatsapp
     * @test
     */
    public function test_cambio_de_variante_nombrando_solo_la_variante_reemplaza_el_renglon()
    {
        $claves = ['R', 'E', 'N', 'L', 'F', 'G'];
        $previo = $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal de productos: $419.000');

        foreach (['la de malbec', 'no, mejor la malbec'] as $entrante) {
            $chat = $this->chat_con_detalle_previo($previo, $claves, $entrante);
            $this->texto_de_la_ia = "Listo, la Malbec.\n" . $this->marca(['R' => 1, 'E' => 1, 'NM' => 1, 'L' => 1, 'F' => 2, 'G' => 2]);
            $mensaje = $this->correr_job($chat);

            $this->assertSame(6, substr_count($mensaje->body, '×'), '«' . $entrante . '»: seis renglones.');
            $this->assertStringContainsString('• 1 × NICASIA MALBEC 750 — $45.000', $mensaje->body, '«' . $entrante . '»');
            $this->assertStringNotContainsString('NICASIA RED BLEND', $mensaje->body, '«' . $entrante . '»: la Red Blend fue reemplazada.');
            $this->assertStringContainsString('Subtotal de productos: $421.000', $mensaje->body, '«' . $entrante . '»');
            $this->liberar_estado();
        }
    }

    /**
     * 🔴 (iii) Una pregunta que nombra el producto no es una orden de quitarlo: «el fernet es branca?» con una marca sin Fernet
     * re-agrega Fernet x2 y el subtotal es $419.000 (con la Red Blend del detalle). Hoy FALLA: Fernet se pierde ($383.000).
     *
     * @group whatsapp
     * @test
     */
    public function test_una_pregunta_sobre_el_producto_no_quita_el_renglon()
    {
        $claves = ['R', 'E', 'N', 'L', 'F', 'G'];
        $previo = $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal de productos: $419.000');

        $chat = $this->chat_con_detalle_previo($previo, $claves, 'el fernet es branca?');
        $this->texto_de_la_ia = "Sí, es Fernet Branca.\n" . $this->marca(['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'G' => 2]);
        $mensaje = $this->correr_job($chat);

        $this->assertStringContainsString('• 2 × FERNET BRANCA 750 — $18.000 c/u = $36.000', $mensaje->body, 'Fernet vuelve con su cantidad anterior.');
        $this->assertSame(6, substr_count($mensaje->body, '×'), 'Seis renglones.');
        $this->assertStringContainsString('Subtotal de productos: $419.000', $mensaje->body);
    }

    /**
     * (iv) No regresión: «sacá el fernet» (orden de quitar) con una marca sin Fernet lo deja afuera ($383.000).
     *
     * @group whatsapp
     * @test
     */
    public function test_sacar_el_fernet_sigue_quitandolo()
    {
        $claves = ['R', 'E', 'N', 'L', 'F', 'G'];
        $previo = $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal de productos: $419.000');

        $chat = $this->chat_con_detalle_previo($previo, $claves, 'sacá el fernet');
        $this->texto_de_la_ia = "Listo, sin el Fernet.\n" . $this->marca(['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'G' => 2]);
        $mensaje = $this->correr_job($chat);

        $this->assertStringNotContainsString('FERNET', $mensaje->body, 'El cliente pidió sacarlo.');
        $this->assertSame(5, substr_count($mensaje->body, '×'), 'Cinco renglones.');
        $this->assertStringContainsString('Subtotal de productos: $383.000', $mensaje->body);
    }
}
