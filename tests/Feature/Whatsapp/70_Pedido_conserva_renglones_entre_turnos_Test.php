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
 * Misión soporte-t190-m64 (tests 70) — el pedido del agente de clientes por WhatsApp CONSERVA los renglones entre turnos: el último
 * «Detalle del pedido» que escribió el sistema es el estado; el modelo propone cambios y el sistema fusiona, cruza lo que pidió el
 * cliente y nunca muestra un subtotal «completo» si falta un renglón.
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
class Pedido_conserva_renglones_entre_turnos_Test extends TestCase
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
            'name'         => 'Comercio whatsapp 70',
            'company_name' => 'Vinoteca 70',
            'email'        => 'whatsapp-f70-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-f70',
            'phone_number_id'          => '5491100000070',
            'webhook_secret'           => 'secreto-f70',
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
     * 🔴 CA1 — Causa del caso real: tras aclarar la variante («la de malbec») el modelo omite Rutini y Fernet, que ya estaban en el
     * detalle anterior. El sistema los re-agrega con sus cantidades originales (caja y botellas), resuelve el pendiente de Nicasia
     * con NICASIA MALBEC y da el subtotal completo $421.000 (89.000 + 102.000 + 45.000 + 81.000 + 36.000 + 68.000).
     * Hoy FALLA: el bloque sale con 4 renglones y un subtotal «completo» sin Rutini ni Fernet.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca1_tras_aclarar_la_variante_no_se_pierden_rutini_ni_fernet()
    {
        $previo = $this->detalle_previo(
            ['R' => 1, 'E' => 1, 'L' => 1, 'F' => 2, 'G' => 2],
            'Subtotal parcial, sin lo que falta confirmar: $376.000',
            ['Nicasia (falta elegir la variante)']
        );
        $chat = $this->chat_con_detalle_previo($previo, ['R', 'E', 'L', 'F', 'G'], 'la de malbec');

        // El modelo olvida Rutini y Fernet.
        $this->texto_de_la_ia = "Perfecto, la Nicasia Malbec.\n" . $this->marca(['E' => 1, 'NM' => 1, 'L' => 1, 'G' => 2]);
        $mensaje = $this->correr_job($chat);

        $bloque = "Detalle del pedido:\n"
            . "• 1 caja de 6 × RUTINI CABERNET MALBEC 750 — \$89.000\n"
            . "• 1 × EL ENEMIGO MALBEC 750 — \$102.000\n"
            . "• 1 × LUIGI BOSCA MALBEC 750 — \$81.000\n"
            . "• 2 × FERNET BRANCA 750 — \$18.000 c/u = \$36.000\n"
            . "• 2 × GIN BOMBAY 700 — \$34.000 c/u = \$68.000\n"
            . "• 1 × NICASIA MALBEC 750 — \$45.000\n"
            . "Subtotal de productos: \$421.000\n"
            . 'El envío no está incluido: te lo confirmamos aparte.';

        $this->assertSame("Perfecto, la Nicasia Malbec.\n\n" . $bloque, $mensaje->body, 'Seis renglones: los del detalle anterior más Nicasia Malbec, con las cantidades originales.');
        $this->assertStringNotContainsString('RED BLEND', $mensaje->body, 'La variante elegida es Malbec.');
        $this->assertStringNotContainsString('Falta confirmar', $mensaje->body, 'El pendiente de Nicasia quedó resuelto.');

        $recordados = array_map('intval', (array) $mensaje->ai_catalog_article_ids);
        foreach ($this->ids_de(['R', 'E', 'NM', 'L', 'F', 'G']) as $id) {
            $this->assertContains($id, $recordados, 'ai_catalog_article_ids tiene que recordar el artículo ' . $id . '.');
        }
    }

    /**
     * 🔴 CA2 — «te faltó el rutini» con un modelo que acusa recibo y repite los mismos 5 renglones (como pasó en el caso real).
     * El sistema no muestra un subtotal que parezca completo: lista el renglón faltante en «Falta confirmar» con la cantidad
     * original del cliente («una caja de Rutini»), da un subtotal PARCIAL de $330.000 (102.000 + 43.000 + 81.000 + 36.000 + 68.000)
     * y deja el chat en consulta para una persona. Hoy FALLA: sale «Subtotal de productos: $330.000» sin Rutini.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca2_te_falto_el_rutini_con_modelo_que_lo_vuelve_a_omitir()
    {
        $previo = $this->detalle_previo(
            ['E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2],
            'Subtotal de productos: $330.000'
        );
        $chat = $this->chat_con_detalle_previo($previo, ['E', 'N', 'L', 'F', 'G'], 'te faltó el rutini');

        $this->texto_de_la_ia = "Tenés razón, lo reviso.\n" . $this->marca(['E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2]);
        $mensaje = $this->correr_job($chat);

        $this->assertSame(5, substr_count($mensaje->body, '×'), 'Cinco renglones cotizados.');
        $this->assertStringContainsString("Falta confirmar:\n• una caja de Rutini", $mensaje->body, 'El renglón faltante se lista con la cantidad original del cliente.');
        $this->assertStringContainsString('Subtotal parcial, sin lo que falta confirmar: $330.000', $mensaje->body);
        $this->assertStringNotContainsString('Subtotal de productos', $mensaje->body, 'Con un renglón pendiente el subtotal nunca es el completo.');
        $this->assertSame('consulta', $mensaje->ai_follow_up, 'Algo que el modelo no declaró abre consulta para una persona.');
        $this->assertStringContainsString('Confirmar renglón del pedido', (string) $mensaje->ai_follow_up_note);
    }

    /**
     * 🔴 CA3 — Caso original: primer total, sin detalle previo. El cliente pidió seis cosas, el modelo sólo marca cuatro (omite
     * Rutini y Fernet). El sistema cruza el historial contra la marca, lista lo que falta en «Falta confirmar» con las cantidades
     * del cliente (caja vs botellas) y da el subtotal parcial $296.000 (102.000 + 45.000 + 81.000 + 68.000), sin el de «completo».
     * Hoy FALLA: sale «Subtotal de productos: $296.000» como si fuera el total.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca3_caso_original_primer_total_marca_lo_que_falta()
    {
        $chat = $this->chat_sin_detalle_previo(['me pasás el total?']);

        $this->texto_de_la_ia = "Te paso el detalle.\n" . $this->marca(['E' => 1, 'NM' => 1, 'L' => 1, 'G' => 2]);
        $mensaje = $this->correr_job($chat);

        $this->assertSame(4, substr_count($mensaje->body, '×'), 'Cuatro renglones cotizados.');
        $this->assertStringContainsString('Falta confirmar:', $mensaje->body);
        $this->assertStringContainsString('• una caja de Rutini', $mensaje->body, 'La caja de Rutini conserva la cantidad original.');
        $this->assertStringContainsString('• dos botellas de Fernet', $mensaje->body, 'Las botellas de Fernet conservan la cantidad original.');
        $this->assertStringContainsString('Subtotal parcial, sin lo que falta confirmar: $296.000', $mensaje->body);
        $this->assertStringNotContainsString('Subtotal de productos', $mensaje->body);
        $this->assertSame('consulta', $mensaje->ai_follow_up);
        $this->assertStringContainsString('Confirmar renglón del pedido', (string) $mensaje->ai_follow_up_note);
    }

    /**
     * 🔴 CA4 (no regresión, puede estar verde hoy) — Camino feliz: mismo historial que CA3, pero el modelo marca los seis renglones
     * (con Nicasia Malbec). Sale el detalle completo, subtotal $421.000, sin «Falta confirmar» y sin seguimiento nuevo.
     * Una implementación que marque pendientes de más rompe este caso.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca4_seis_renglones_completos_y_68_69_intactos()
    {
        $chat = $this->chat_sin_detalle_previo(['me pasás el total?']);

        $this->texto_de_la_ia = "Te paso el detalle.\n" . $this->marca(['R' => 1, 'E' => 1, 'NM' => 1, 'L' => 1, 'F' => 2, 'G' => 2]);
        $mensaje = $this->correr_job($chat);

        $bloque = "Detalle del pedido:\n"
            . "• 1 caja de 6 × RUTINI CABERNET MALBEC 750 — \$89.000\n"
            . "• 1 × EL ENEMIGO MALBEC 750 — \$102.000\n"
            . "• 1 × NICASIA MALBEC 750 — \$45.000\n"
            . "• 1 × LUIGI BOSCA MALBEC 750 — \$81.000\n"
            . "• 2 × FERNET BRANCA 750 — \$18.000 c/u = \$36.000\n"
            . "• 2 × GIN BOMBAY 700 — \$34.000 c/u = \$68.000\n"
            . "Subtotal de productos: \$421.000\n"
            . 'El envío no está incluido: te lo confirmamos aparte.';

        $this->assertSame("Te paso el detalle.\n\n" . $bloque, $mensaje->body);
        $this->assertStringNotContainsString('Falta confirmar', $mensaje->body);
        $this->assertNotSame('consulta', $mensaje->ai_follow_up, 'Un pedido completo no abre consulta.');
    }

    /**
     * 🔴 CA5 — El cliente manda: quitar, cambiar cantidad y cambiar variante. Tres sub-casos con detalle previo de seis renglones
     * (Nicasia Red Blend, $419.000).
     *  (a) «sacá el fernet», marca sin Fernet: Fernet no vuelve, subtotal $383.000 (419.000 - 36.000). [no regresión, verde hoy]
     *  (b) «mejor que sean 3 fernet», marca con Fernet x3 pero SIN El Enemigo (desliz del modelo): El Enemigo se re-agrega x1 y el
     *      subtotal es $437.000 (89.000 + 102.000 + 43.000 + 81.000 + 54.000 + 68.000). [rojo hoy]
     *  (c) «cambiame la nicasia por la malbec», marca con Nicasia Malbec en vez de Red Blend: sólo NICASIA MALBEC, $421.000.
     *      [puede estar verde hoy: la marca ya viene bien]
     * El método falla si falla cualquier sub-caso.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca5_quitar_cambiar_cantidad_y_cambiar_variante()
    {
        $seis = ['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2];
        $previo = $this->detalle_previo($seis, 'Subtotal de productos: $419.000');
        $claves = ['R', 'E', 'N', 'L', 'F', 'G'];

        // (a) Quitar el Fernet: el modelo lo saca y el sistema no lo vuelve a poner.
        $chat = $this->chat_con_detalle_previo($previo, $claves, 'sacá el fernet');
        $this->texto_de_la_ia = "Listo, sin el Fernet.\n" . $this->marca(['R' => 1, 'E' => 1, 'N' => 1, 'L' => 1, 'G' => 2]);
        $mensaje = $this->correr_job($chat);
        $this->assertSame(5, substr_count($mensaje->body, '×'), '(a) Cinco renglones.');
        $this->assertStringNotContainsString('FERNET', $mensaje->body, '(a) El cliente pidió sacarlo: no vuelve.');
        $this->assertStringContainsString('Subtotal de productos: $383.000', $mensaje->body, '(a)');
        $this->liberar_estado();

        // (b) Cambiar la cantidad de Fernet y que el modelo se deje caer El Enemigo.
        $chat = $this->chat_con_detalle_previo($previo, $claves, 'mejor que sean 3 fernet');
        $this->texto_de_la_ia = "Anotado, 3 Fernet.\n" . $this->marca(['R' => 1, 'N' => 1, 'L' => 1, 'F' => 3, 'G' => 2]);
        $mensaje = $this->correr_job($chat);
        $this->assertStringContainsString('• 1 × EL ENEMIGO MALBEC 750 — $102.000', $mensaje->body, '(b) El Enemigo se re-agrega con su cantidad anterior.');
        $this->assertStringContainsString('• 3 × FERNET BRANCA 750 — $18.000 c/u = $54.000', $mensaje->body, '(b) Gana la cantidad nueva del cliente.');
        $this->assertSame(6, substr_count($mensaje->body, '×'), '(b) Seis renglones.');
        $this->assertStringContainsString('Subtotal de productos: $437.000', $mensaje->body, '(b)');
        $this->liberar_estado();

        // (c) Cambiar la variante: la Red Blend no vuelve porque el cliente nombró la Nicasia.
        $chat = $this->chat_con_detalle_previo($previo, $claves, 'cambiame la nicasia por la malbec');
        $this->texto_de_la_ia = "Hecho, la Malbec.\n" . $this->marca(['R' => 1, 'E' => 1, 'NM' => 1, 'L' => 1, 'F' => 2, 'G' => 2]);
        $mensaje = $this->correr_job($chat);
        $this->assertStringContainsString('• 1 × NICASIA MALBEC 750 — $45.000', $mensaje->body, '(c)');
        $this->assertStringNotContainsString('RED BLEND', $mensaje->body, '(c) El cliente cambió la variante: la Red Blend no vuelve.');
        $this->assertSame(6, substr_count($mensaje->body, '×'), '(c) Seis renglones.');
        $this->assertStringContainsString('Subtotal de productos: $421.000', $mensaje->body, '(c)');
    }

    /**
     * 🔴 CA10 — La nota interna que viaja al modelo lleva el estado del pedido: los renglones del detalle previo con su Ref y
     * cantidad, y el pendiente declarado («pendiente: Nicasia (falta elegir la variante)»). Y la regla ORDER_TOTAL_RULE del prompt
     * enseña la sintaxis «?<lo que pidió el cliente>» para un producto sin definir. Hoy FALLA: la nota no trae pendientes y la
     * regla no menciona «?<».
     *
     * @group whatsapp
     * @test
     */
    public function test_ca10_la_nota_al_modelo_lleva_renglones_y_pendientes()
    {
        $previo = $this->detalle_previo(
            ['R' => 1, 'E' => 1, 'L' => 1, 'F' => 2, 'G' => 2],
            'Subtotal parcial, sin lo que falta confirmar: $376.000',
            ['Nicasia (falta elegir la variante)']
        );
        $chat = $this->chat_con_detalle_previo($previo, ['R', 'E', 'L', 'F', 'G'], 'la de malbec');

        $this->texto_de_la_ia = "Perfecto.\n" . $this->marca(['R' => 1, 'E' => 1, 'NM' => 1, 'L' => 1, 'F' => 2, 'G' => 2]);
        $this->correr_job($chat);

        $requests = $this->requests_al_modelo();
        $this->assertNotEmpty($requests, 'Tenía que haber una llamada al modelo.');
        $enviado = json_encode($requests[0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $inicio = strpos($enviado, 'Pedido que armó el sistema en tu último detalle:');
        $this->assertNotFalse($inicio, 'Falta la nota interna con el pedido previo.');
        $nota = substr($enviado, $inicio, 1200);

        $this->assertStringContainsString('art' . $this->articulos['R']->id . 'x1', $nota, 'La nota trae Rutini x1.');
        $this->assertStringContainsString('art' . $this->articulos['F']->id . 'x2', $nota, 'La nota trae Fernet x2.');
        $this->assertStringContainsString('pendiente: Nicasia (falta elegir la variante)', $nota, 'La nota trae el pendiente.');

        $system = is_string($requests[0]['system']) ? $requests[0]['system'] : json_encode($requests[0]['system'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('ponelo en la marca como ?<', $system, 'La regla de la marca tiene que enseñar el pendiente «?<...>».');
    }
}
