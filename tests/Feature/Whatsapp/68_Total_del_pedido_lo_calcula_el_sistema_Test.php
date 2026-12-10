<?php

namespace Tests\Feature\Whatsapp;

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
 * Misión asistente-diario-20261210 (K1) — el total o subtotal de un presupuesto/pedido del agente de clientes lo
 * calcula el SISTEMA a partir de renglones estructurados (marca [TOTAL:art<ID>x<cant>, ...]), no el modelo.
 *
 * Caso real (Truvari, vinoteca): el modelo dio «subtotal $351.000» con 3 de 6 vinos, después «$315.000», y por último
 * listó los 6 renglones sin total porque el filtro de cotizaciones borró la oración con «total». El bloque del sistema
 * se agrega DESPUÉS del filtro, con precios del catálogo del comercio.
 *
 * PHP 7.4.
 */
class Total_del_pedido_lo_calcula_el_sistema_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Texto que reemplaza al total cuando el filtro de cotizaciones deriva. */
    const FRASE_FIJA = 'El costo de envío y el total final los confirma el equipo en breve.';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var string Lo que contesta el modelo. */
    protected $texto_de_la_ia = 'Le paso el detalle.';

    /** @var array<string,\App\Models\Article> Artículos del caso, por clave corta. */
    protected $articulos = [];

    /**
     * Dueño con la extensión de agentes, config con el filtro apagado, los seis vinos/bebidas del caso y la IA falsa.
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
            'name'         => 'Comercio whatsapp F68',
            'company_name' => 'Vinoteca F68',
            'email'        => 'whatsapp-f68-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-f68',
            'phone_number_id'          => '5491100000068',
            'webhook_secret'           => 'secreto-f68',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        $this->articulos = [
            'R' => $this->articulo('RUTINI CABERNET MALBEC 750', 89000),
            'E' => $this->articulo('EL ENEMIGO MALBEC 750', 102000),
            'N' => $this->articulo('NICASIA RED BLEND 750', 43000),
            'L' => $this->articulo('LUIGI BOSCA MALBEC 750', 81000),
            'F' => $this->articulo('FERNET BRANCA 750', 18000),
            'G' => $this->articulo('GIN BOMBAY 700', 34000),
        ];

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
     * @param  int|null  $dueno_id  Dueño del artículo (por defecto el comercio del test).
     * @return \App\Models\Article
     */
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
     * La marca con los seis renglones del caso real: 1 de cada vino, 2 fernet y 2 gin.
     *
     * @return string
     */
    protected function marca_de_seis()
    {
        $a = $this->articulos;

        return '[TOTAL:art' . $a['R']->id . 'x1, art' . $a['E']->id . 'x1, art' . $a['N']->id . 'x1, art' . $a['L']->id . 'x1, art' . $a['F']->id . 'x2, art' . $a['G']->id . 'x2]';
    }

    /**
     * Cuerpo del bloque con los cinco renglones SIN Rutini (el que armó el sistema en el turno anterior del caso real).
     *
     * @return string
     */
    protected function bloque_de_cinco()
    {
        return "Detalle del pedido:\n"
            . "• 1 × EL ENEMIGO MALBEC 750 — \$102.000\n"
            . "• 1 × NICASIA RED BLEND 750 — \$43.000\n"
            . "• 1 × LUIGI BOSCA MALBEC 750 — \$81.000\n"
            . "• 2 × FERNET BRANCA 750 — \$18.000 c/u = \$36.000\n"
            . "• 2 × GIN BOMBAY 700 — \$34.000 c/u = \$68.000\n"
            . "Subtotal de productos: \$330.000\n"
            . 'El envío no está incluido: te lo confirmamos aparte.';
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
            $request = $par[0];
            if (strpos($request->url(), 'api.deepseek.com') !== false) {
                $salida[] = $request->data();
            }
        }

        return $salida;
    }

    /**
     * 🔴 CA1 — El cliente pide «me pasas el total del pedido?» y el modelo contesta con la marca de los seis renglones:
     * la saliente lleva el bloque literal del sistema, con el subtotal $419.000, y ya no lleva la marca.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca1_el_subtotal_de_seis_renglones_lo_calcula_el_sistema()
    {
        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'me pasas el total del pedido?');

        $this->texto_de_la_ia = "Le paso el detalle.\n" . $this->marca_de_seis();
        $mensaje = $this->correr_job($chat);

        $bloque = "Detalle del pedido:\n"
            . "• 1 × RUTINI CABERNET MALBEC 750 — \$89.000\n"
            . "• 1 × EL ENEMIGO MALBEC 750 — \$102.000\n"
            . "• 1 × NICASIA RED BLEND 750 — \$43.000\n"
            . "• 1 × LUIGI BOSCA MALBEC 750 — \$81.000\n"
            . "• 2 × FERNET BRANCA 750 — \$18.000 c/u = \$36.000\n"
            . "• 2 × GIN BOMBAY 700 — \$34.000 c/u = \$68.000\n"
            . "Subtotal de productos: \$419.000\n"
            . 'El envío no está incluido: te lo confirmamos aparte.';

        $this->assertStringNotContainsString('[TOTAL', $mensaje->body, 'La marca es interna: no le llega al cliente.');
        $this->assertSame("Le paso el detalle.\n\n" . $bloque, $mensaje->body, 'Texto del modelo, línea en blanco y el bloque literal del sistema.');
    }

    /**
     * 🔴 CA2 — Si además el modelo escribe «El total es $315.000.» (de memoria, mal sumado), ese número se saca y el del
     * sistema sobrevive al filtro de cotizaciones, con el filtro prendido y apagado.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca2_el_total_del_modelo_se_saca_y_el_del_sistema_sobrevive_al_filtro()
    {
        foreach ([false, true] as $flag) {
            $this->config->derivar_cotizacion_envio = $flag;
            $this->config->save();

            $chat = $this->chat();
            $this->mensaje($chat, 'in', 'me pasas el total del pedido?');

            $this->texto_de_la_ia = "Le paso el detalle. El total es \$315.000.\n" . $this->marca_de_seis();
            $mensaje = $this->correr_job($chat);

            $etiqueta = 'Filtro ' . ($flag ? 'prendido' : 'apagado');
            $this->assertStringNotContainsString('$315.000', $mensaje->body, $etiqueta . ': el total que escribió el modelo no sale.');
            $this->assertSame(1, substr_count($mensaje->body, 'Subtotal de productos: $419.000'), $etiqueta . ': el subtotal del sistema sale una sola vez.');
            $this->assertStringNotContainsString(self::FRASE_FIJA, $mensaje->body, $etiqueta . ': el bloque del sistema no pasa por el filtro ni lo reemplaza la frase fija.');
        }
    }

    /**
     * 🔴 CA3 — «te faltó el rutini»: el turno siguiente se rearma desde los renglones. El modelo recibe una nota interna
     * con el pedido estructurado del último detalle (5 renglones, sin Rutini) y, al devolver la marca de seis, la
     * saliente tiene los 6 renglones, $419.000 y recuerda los 6 ids.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca3_te_falto_el_rutini_se_rearma_desde_los_renglones()
    {
        $a  = $this->articulos;
        $ids = [$a['R']->id, $a['E']->id, $a['N']->id, $a['L']->id, $a['F']->id, $a['G']->id];

        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'me pasas el total del pedido?');
        $this->mensaje($chat, 'out', "Le paso el detalle.\n\n" . $this->bloque_de_cinco(), ['ai_catalog_article_ids' => $ids]);
        $this->mensaje($chat, 'in', 'te faltó el rutini');

        $this->texto_de_la_ia = "Tenés razón, te lo sumo.\n" . $this->marca_de_seis();
        $mensaje = $this->correr_job($chat);

        // La nota interna que viajó al modelo trae el pedido estructurado del último detalle, sin Rutini.
        $requests = $this->requests_al_modelo();
        $this->assertNotEmpty($requests, 'Tenía que haber una llamada al modelo.');
        $texto_enviado = json_encode($requests[0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertSame(1, preg_match('/Pedido que armó el sistema en tu último detalle:([^\\\\]*)/u', $texto_enviado, $coincidencia), 'Falta la nota interna con el pedido previo.');
        $nota = $coincidencia[1];
        foreach (['E' => 1, 'N' => 1, 'L' => 1, 'F' => 2, 'G' => 2] as $clave => $cantidad) {
            $this->assertStringContainsString('art' . $a[$clave]->id . 'x' . $cantidad, $nota, 'La nota tiene que traer el renglón ' . $clave . '.');
        }
        $this->assertStringNotContainsString('art' . $a['R']->id . 'x', $nota, 'Rutini no estaba en el último detalle.');

        // La saliente rearmada tiene los seis renglones, el subtotal correcto y recuerda los seis ids.
        $this->assertStringContainsString('• 1 × RUTINI CABERNET MALBEC 750 — $89.000', $mensaje->body);
        $this->assertSame(6, substr_count($mensaje->body, '•'), 'Seis renglones.');
        $this->assertStringContainsString('Subtotal de productos: $419.000', $mensaje->body);
        foreach ($ids as $id) {
            $this->assertContains($id, array_map('intval', (array) $mensaje->ai_catalog_article_ids), 'ai_catalog_article_ids tiene que recordar el artículo ' . $id . '.');
        }
    }

    /**
     * 🔴 CA4 — Un renglón que no se puede cotizar (artículo de otro dueño o inexistente) no inventa subtotal: el bloque
     * lista sólo lo cotizable, no trae la línea de subtotal, lo dice y el chat queda con seguimiento «Cotizar renglón del pedido».
     *
     * @group whatsapp
     * @test
     */
    public function test_ca4_un_renglon_que_no_se_puede_cotizar_no_inventa_subtotal()
    {
        $otro = User::create([
            'name'         => 'Otro comercio F68',
            'company_name' => 'Otro F68',
            'email'        => 'whatsapp-f68-otro-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);
        $ajeno = $this->articulo('ARTICULO AJENO 1', 5000, $otro->id);

        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'me pasas el total del pedido?');

        $this->texto_de_la_ia = "Le paso el detalle.\n[TOTAL:art" . $this->articulos['R']->id . 'x1, art' . $ajeno->id . 'x1, art999999999x1]';
        $mensaje = $this->correr_job($chat);

        $this->assertStringContainsString('• 1 × RUTINI CABERNET MALBEC 750 — $89.000', $mensaje->body);
        $this->assertStringNotContainsString('ARTICULO AJENO', $mensaje->body, 'Un artículo de otro dueño nunca se cotiza.');
        $this->assertStringNotContainsString('Subtotal de productos', $mensaje->body, 'Sin todos los renglones no hay subtotal.');
        $this->assertStringContainsString('Hay un producto que no pude cotizar: el subtotal te lo confirma el equipo.', $mensaje->body);
        $this->assertContains($mensaje->ai_follow_up, ['consulta', 'pedido'], 'El chat queda con seguimiento.');
        $this->assertStringContainsString('Cotizar renglón del pedido', (string) $mensaje->ai_follow_up_note);
    }

    /**
     * 🔴 CA5 — Sin marca la respuesta es idéntica a la de hoy (el texto del modelo, sin bloque) y la regla de la marca
     * viaja en el prompt fijo, también en «Las únicas marcas que existen».
     *
     * @group whatsapp
     * @test
     */
    public function test_ca5_sin_marca_la_respuesta_no_cambia_y_la_regla_viaja()
    {
        $chat = $this->chat();
        $this->mensaje($chat, 'in', '¿Tienen Fernet Branca de 750?');

        $this->texto_de_la_ia = 'Sí, tenemos Fernet Branca 750 a $18.000.';
        $mensaje = $this->correr_job($chat);

        $this->assertSame('Sí, tenemos Fernet Branca 750 a $18.000.', $mensaje->body, 'Sin marca no hay bloque ni cambios.');

        $requests = $this->requests_al_modelo();
        $this->assertNotEmpty($requests);
        $system = is_string($requests[0]['system']) ? $requests[0]['system'] : json_encode($requests[0]['system'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('[TOTAL:art', $system, 'La regla de la marca tiene que viajar en el prompt.');
        $this->assertSame(1, preg_match('/Las únicas marcas que existen[^\n]*\[TOTAL:\.\.\.\]/u', $system), '«Las únicas marcas que existen» tiene que incluir [TOTAL:...].');
    }
}
