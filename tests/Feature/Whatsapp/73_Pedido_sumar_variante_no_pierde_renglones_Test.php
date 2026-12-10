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
 * Misión soporte-t190-m64, ronda 3 (tests 73) — sumar un producto parecido NO pierde renglones del detalle anterior.
 *
 * Hallazgo de la revisión 2: la regla de reemplazo de `merge_with_previous` daba por reemplazado un renglón que el modelo omite
 * cuando la marca trae un artículo NUEVO que comparte cualquier palabra identificadora, sin mirar si el cliente CAMBIÓ o SUMÓ.
 * Regla decidida (ante la duda el renglón viejo nunca se pierde en silencio), mirando cada mensaje del cliente posterior al detalle:
 *   1. señal de cambio o de quitar (que nombre el producto) -> reemplazo;
 *   2. si no, señal de agregar (sumame, también, otro, «y un»...) -> el viejo se re-agrega con su cantidad;
 *   3. si no hay ni cantidad ni verbo («la de malbec») -> reemplazo (72_);
 *   4. cualquier otro caso (cantidad sin verbo: «una rutini malbec») -> el viejo va a PENDIENTES, subtotal parcial.
 *
 * Mismo fixture que 72_ más RUTINI MALBEC, LUIGI BOSCA CABERNET SAUVIGNON y FERNET BRANCA MENTA. PHP 7.4.
 */
class Pedido_sumar_variante_no_pierde_renglones_Test extends TestCase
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
            'name'         => 'Comercio whatsapp 73',
            'company_name' => 'Vinoteca 73',
            'email'        => 'whatsapp-f73-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-f73',
            'phone_number_id'          => '5491100000073',
            'webhook_secret'           => 'secreto-f73',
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
     * 🔴 S1: «sumame también un Rutini Malbec» y el modelo omite la caja de RUTINI CABERNET MALBEC. El cliente SUMÓ: la caja
     * vuelve con su cantidad (7 renglones) y el subtotal es 419.000 + 85.000 = $504.000. Hoy FALLA: la caja se pierde (queda $415.000).
     *
     * @group whatsapp
     * @test
     */
    public function test_sumar_un_rutini_malbec_conserva_la_caja_de_rutini_cabernet_malbec()
    {
        $previo = $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal de productos: $419.000');
        $chat   = $this->chat_con_detalle_previo($previo, $this->claves_previas(), 'sumame también un Rutini Malbec');

        $this->texto_de_la_ia = "Listo.\n" . $this->marca(['E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2, 'RM' => 1]);
        $mensaje = $this->correr_job($chat);

        $this->assertSame(7, substr_count($mensaje->body, '×'), 'Siete renglones.');
        $this->assertStringContainsString('• 1 caja de 6 × RUTINI CABERNET MALBEC 750 — $89.000', $mensaje->body, 'La caja anterior se conserva.');
        $this->assertStringContainsString('• 1 × RUTINI MALBEC 750 — $85.000', $mensaje->body);
        $this->assertStringContainsString('Subtotal de productos: $504.000', $mensaje->body);
        $this->assertStringNotContainsString('Falta confirmar', $mensaje->body);
    }

    /**
     * 🔴 S2: «agregame un Luigi Bosca Cabernet» (artículo nuevo que comparte «cabernet» con la caja de Rutini) y el modelo omite
     * la caja. Se conserva: 7 renglones, 419.000 + 90.000 = $509.000.
     *
     * @group whatsapp
     * @test
     */
    public function test_agregar_un_luigi_bosca_cabernet_conserva_la_caja_de_rutini()
    {
        $previo = $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal de productos: $419.000');
        $chat   = $this->chat_con_detalle_previo($previo, $this->claves_previas(), 'agregame un Luigi Bosca Cabernet');

        $this->texto_de_la_ia = "Listo.\n" . $this->marca(['E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2, 'LC' => 1]);
        $mensaje = $this->correr_job($chat);

        $this->assertSame(7, substr_count($mensaje->body, '×'), 'Siete renglones.');
        $this->assertStringContainsString('RUTINI CABERNET MALBEC 750', $mensaje->body, 'La caja anterior se conserva.');
        $this->assertStringContainsString('LUIGI BOSCA CABERNET SAUVIGNON 750', $mensaje->body);
        $this->assertStringContainsString('Subtotal de productos: $509.000', $mensaje->body);
    }

    /**
     * 🔴 S3: «y sumame un fernet branca menta» y el modelo omite FERNET BRANCA (x2). El cliente sumó la Menta: los dos Fernet se
     * conservan y se suma la Menta: 7 renglones, 419.000 + 20.000 = $439.000.
     *
     * @group whatsapp
     * @test
     */
    public function test_sumar_un_fernet_menta_conserva_los_dos_fernet()
    {
        $previo = $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal de productos: $419.000');
        $chat   = $this->chat_con_detalle_previo($previo, $this->claves_previas(), 'y sumame un fernet branca menta');

        $this->texto_de_la_ia = "Listo.\n" . $this->marca(['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'G' => 2, 'FM' => 1]);
        $mensaje = $this->correr_job($chat);

        $this->assertSame(7, substr_count($mensaje->body, '×'), 'Siete renglones.');
        $this->assertStringContainsString('• 2 × FERNET BRANCA 750 — $18.000 c/u = $36.000', $mensaje->body, 'Los dos Fernet se conservan.');
        $this->assertStringContainsString('• 1 × FERNET BRANCA MENTA 750 — $20.000', $mensaje->body);
        $this->assertStringContainsString('Subtotal de productos: $439.000', $mensaje->body);
    }

    /**
     * 🔴 S4: caso dudoso, «una rutini malbec» (cantidad sin verbo de agregar ni de cambiar) y el modelo omite la caja. No se sabe
     * si va además o en lugar: la caja vieja va a «Falta confirmar» y el subtotal es parcial, nunca «Subtotal de productos».
     * El texto del pendiente tiene como máximo 60 caracteres (el nombre se recorta).
     *
     * @group whatsapp
     * @test
     */
    public function test_caso_dudoso_manda_la_caja_vieja_a_pendientes_con_subtotal_parcial()
    {
        $previo = $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal de productos: $419.000');
        $chat   = $this->chat_con_detalle_previo($previo, $this->claves_previas(), 'una rutini malbec');

        $this->texto_de_la_ia = "Listo.\n" . $this->marca(['E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2, 'RM' => 1]);
        $mensaje = $this->correr_job($chat);

        $this->assertStringContainsString('Falta confirmar:', $mensaje->body);
        $this->assertStringContainsString('• RUTINI CABERNET (confirmá si va además o en lugar del nuevo)', $mensaje->body);
        $this->assertStringContainsString('Subtotal parcial, sin lo que falta confirmar: $415.000', $mensaje->body, '330.000 + 85.000: sin la caja.');
        $this->assertStringNotContainsString('Subtotal de productos', $mensaje->body);
        $this->assertSame(6, substr_count($mensaje->body, '×'), 'Seis renglones: la caja vieja no está.');
        $this->assertLessThanOrEqual(60, mb_strlen('RUTINI CABERNET (confirmá si va además o en lugar del nuevo)'));
    }

    /**
     * Cambio explícito: «cambiame la nicasia por la malbec» sigue reemplazando (regla 1); y «no, mejor la rutini malbec» reemplaza
     * la caja de Rutini Cabernet Malbec por la Malbec.
     *
     * @group whatsapp
     * @test
     */
    public function test_con_senal_de_cambio_el_renglon_se_reemplaza()
    {
        $previo = $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal de productos: $419.000');

        $chat = $this->chat_con_detalle_previo($previo, $this->claves_previas(), 'cambiame la nicasia por la malbec');
        $this->texto_de_la_ia = "Listo.\n" . $this->marca(['R' => 1, 'E' => 1, 'NM' => 1, 'L' => 1, 'F' => 2, 'G' => 2]);
        $mensaje = $this->correr_job($chat);
        $this->assertStringNotContainsString('NICASIA RED BLEND', $mensaje->body);
        $this->assertStringContainsString('Subtotal de productos: $421.000', $mensaje->body);
        $this->liberar_estado();

        $chat = $this->chat_con_detalle_previo($previo, $this->claves_previas(), 'no, mejor la rutini malbec');
        $this->texto_de_la_ia = "Listo.\n" . $this->marca(['E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2, 'RM' => 1]);
        $mensaje = $this->correr_job($chat);
        $this->assertStringNotContainsString('RUTINI CABERNET MALBEC', $mensaje->body, 'La caja fue reemplazada.');
        $this->assertStringContainsString('Subtotal de productos: $415.000', $mensaje->body, '419.000 - 89.000 + 85.000.');
    }

    /**
     * «la de malbec» (sin cantidad ni verbo) sigue siendo un reemplazo (regla 3): no se manda a pendientes.
     *
     * @group whatsapp
     * @test
     */
    public function test_respuesta_corta_de_variante_sigue_reemplazando()
    {
        $previo = $this->detalle_previo($this->seis_con_red_blend(), 'Subtotal de productos: $419.000');
        $chat   = $this->chat_con_detalle_previo($previo, $this->claves_previas(), 'la de malbec');

        $this->texto_de_la_ia = "Listo.\n" . $this->marca(['R' => 1, 'E' => 1, 'NM' => 1, 'L' => 1, 'F' => 2, 'G' => 2]);
        $mensaje = $this->correr_job($chat);

        $this->assertStringNotContainsString('Falta confirmar', $mensaje->body);
        $this->assertStringNotContainsString('NICASIA RED BLEND', $mensaje->body);
        $this->assertStringContainsString('Subtotal de productos: $421.000', $mensaje->body);
    }
}
