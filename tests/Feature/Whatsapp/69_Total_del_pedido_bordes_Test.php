<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\PromocionVinoteca;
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
 * Misión asistente-diario-20261210 (K1, ronda 2: bordes) — el total o subtotal de un presupuesto/pedido del agente de clientes lo
 * calcula el SISTEMA a partir de renglones estructurados (marca [TOTAL:art<ID>x<cant>, ...]), no el modelo.
 *
 * Caso real (Truvari, vinoteca): el modelo dio «subtotal $351.000» con 3 de 6 vinos, después «$315.000», y por último
 * listó los 6 renglones sin total porque el filtro de cotizaciones borró la oración con «total». El bloque del sistema
 * se agrega DESPUÉS del filtro, con precios del catálogo del comercio.
 *
 * PHP 7.4.
 */
class Total_del_pedido_bordes_Test extends TestCase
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
     * Cuerpos de los requests que salieron al modelo, en orden.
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
     * Corre un turno completo: entrante del cliente, el modelo contesta `$texto` y devuelve la saliente.
     *
     * @param  string  $pedido_del_cliente
     * @param  string  $texto
     * @return \App\Models\WhatsappChatMessage
     */
    protected function turno($pedido_del_cliente, $texto)
    {
        $chat = $this->chat();
        $this->mensaje($chat, 'in', $pedido_del_cliente);
        $this->texto_de_la_ia = $texto;

        return $this->correr_job($chat);
    }

    /**
     * 🔴 Hallazgo 1a — una marca vacía no puede dar «Subtotal de productos: $0»: queda la línea de «no pude cotizar».
     *
     * @group whatsapp
     * @test
     */
    public function test_una_marca_vacia_no_da_subtotal_cero()
    {
        foreach (['[TOTAL:]', '[TOTAL: ]', '[TOTAL: foo]'] as $marca) {
            $mensaje = $this->turno('me pasas el total del pedido?', "Le paso el detalle.\n" . $marca);

            $this->assertStringNotContainsString('Subtotal de productos', $mensaje->body, 'Marca ' . $marca);
            $this->assertStringNotContainsString('$0', $mensaje->body, 'Marca ' . $marca);
            $this->assertStringContainsString('Hay un producto que no pude cotizar', $mensaje->body, 'Marca ' . $marca);
            WhatsappChatMessage::query()->update(['ai_status' => null]);
        }
    }

    /**
     * 🔴 Hallazgo 1b — más de 40 renglones: se recortan, y recortar es incompleto (sin subtotal).
     *
     * @group whatsapp
     * @test
     */
    public function test_mas_de_cuarenta_renglones_no_dan_subtotal()
    {
        $piezas = [];
        for ($i = 1; $i <= 41; $i++) {
            $piezas[] = 'art' . $this->articulo('PRODUCTO BORDE ' . $i, 1000)->id . 'x1';
        }

        $mensaje = $this->turno('me pasas el total del pedido?', "Le paso el detalle.\n[TOTAL:" . implode(', ', $piezas) . ']');

        $this->assertStringNotContainsString('Subtotal de productos', $mensaje->body);
        $this->assertStringContainsString('Hay un producto que no pude cotizar', $mensaje->body);
    }

    /**
     * 🔴 Hallazgo 2 — artículo por caja (vinoteca + presentación 6): el renglón del bloque dice la caja, con el mismo precio que
     * el catálogo, y la regla del prompt aclara que la cantidad va en cajas y que lo suelto no entra en la marca.
     *
     * @group whatsapp
     * @test
     */
    public function test_un_articulo_por_caja_dice_la_caja_en_el_renglon()
    {
        $this->dar_extension('vinoteca');
        $caja = Article::create([
            'name' => 'LUIGI BOSCA CAJA TEST', 'user_id' => $this->comercio->id, 'status' => 'active', 'cost' => 1000,
            'percentage_gain' => 50, 'final_price' => 9000, 'stock' => 10, 'presentacion' => 6,
            'slug' => 'luigi-caja-' . uniqid(),
        ]);

        $mensaje = $this->turno('quiero 2 cajas, me pasas el total?', "Va el detalle.\n[TOTAL:art" . $caja->id . 'x2, art' . $this->articulos['F']->id . 'x1]');

        $this->assertStringContainsString('• 2 cajas de 6 × LUIGI BOSCA CAJA TEST — $9.000 c/u = $18.000', $mensaje->body);
        $this->assertStringContainsString('• 1 × FERNET BRANCA 750 — $18.000', $mensaje->body);
        $this->assertStringContainsString('Subtotal de productos: $36.000', $mensaje->body);

        $requests = $this->requests_al_modelo();
        $system   = is_string($requests[0]['system']) ? $requests[0]['system'] : json_encode($requests[0]['system'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Precio por: caja de N', $system, 'La regla aclara que en esos artículos la cantidad va en cajas.');
    }

    /**
     * 🔴 Hallazgo 3 — un pedido que menciona una promo o combo no puede salir con un subtotal «completo» sin la promo: el bloque
     * queda incompleto y el chat con la consulta para el equipo.
     *
     * @group whatsapp
     * @test
     */
    public function test_un_pedido_con_promo_no_da_subtotal()
    {
        $this->dar_extension('vinoteca');
        PromocionVinoteca::create([
            'name' => 'PROMO CATENA TEST', 'slug' => 'promo-catena-' . uniqid(), 'final_price' => 50000, 'stock' => 5,
            'online' => 0, 'user_id' => $this->comercio->id,
        ]);

        $mensaje = $this->turno('quiero la promo catena y 1 fernet, me pasas el total?', "Va el detalle.\n[TOTAL:art" . $this->articulos['F']->id . 'x1]');

        $this->assertStringContainsString('• 1 × FERNET BRANCA 750 — $18.000', $mensaje->body);
        $this->assertStringNotContainsString('Subtotal de productos', $mensaje->body, 'Sin la promo el subtotal estaría incompleto.');
        $this->assertStringContainsString('Hay un producto que no pude cotizar', $mensaje->body);
        $this->assertStringContainsString('Cotizar renglón del pedido', (string) $mensaje->ai_follow_up_note);
    }
}
