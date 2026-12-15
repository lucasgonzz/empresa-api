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
 * Misión asistente-diario-20261215-b (R10, D4) — el detalle del pedido sólo se marca incompleto por una promo o combo que está EN EL PEDIDO.
 *
 * 🔴 EL CASO REAL (Truvari, chat 81, mensajes 541 y 548): con un pedido de un solo producto ya cotizado en $75.000, el agente sugirió «ESTUCHE
 * MADERA MIX PREMIUM X 3» y el detalle dijo «Hay un producto que no pude cotizar». `has_promo` buscaba `promo|combo|mix` en el bloque de promos del
 * turno, en lo que escribió el cliente y en el TEXTO DEL MODELO: los artículos sugeridos (con «MIX» en el nombre) disparaban el aviso.
 *
 * Contrato: no cuenta el bloque de promos del turno (es lo que se puede ofrecer, no lo pedido); del texto del modelo se borran antes los nombres de
 * los artículos del catálogo del turno; y en lo que escribió el cliente una palabra mix/combo/promo no cuenta si está en el nombre de un renglón del
 * pedido (hasta tantas veces como renglones la tengan). Sigue incompleto con «quiero la promo catena y 1 fernet» y con «Anotado el combo Catena»
 * dicho por el modelo.
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 *
 * @group whatsapp
 */
class Test89_Promo_solo_si_esta_en_el_pedido_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** La línea que sale cuando algún renglón no se pudo cotizar. */
    const INCOMPLETO = 'Hay un producto que no pude cotizar';

    /** @var User */
    protected $comercio;

    /** @var string Lo que contesta el modelo. */
    protected $texto_de_la_ia = '';

    /** @var array<string,Article> */
    protected $a = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 89',
            'company_name' => 'Vinoteca 89',
            'email'        => 'whatsapp-89-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-89',
            'phone_number_id'          => '5491100000089',
            'webhook_secret'           => 'secreto-89',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        $this->a['corona'] = $this->articulo('CERVEZA CORONA PORRON PACK X 24 330ML', 75000);
        $this->a['estuche'] = $this->articulo('ESTUCHE MADERA MIX PREMIUM X 3', 69000);
        $this->a['fernet'] = $this->articulo('FERNET BRANCA 750', 18000);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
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

    /** Crea un artículo activo con stock del comercio. */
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
        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderBy('id', 'DESC')->first();

        $this->assertNotNull($mensaje, 'El job tenía que dejar una respuesta.');

        return $mensaje;
    }

    /**
     * Chat del caso real: un pedido de un renglón ya cotizado (la Corona de $75.000) y el catálogo recordado con el estuche que se sugiere.
     *
     * @param  string  $pregunta  Lo último que escribió el cliente.
     */
    protected function chat_con_la_corona_pedida($pregunta)
    {
        $chat = $this->chat();

        $this->mensaje($chat, 'in', 'QUIERO EL PACK DE CORONA DE $75.000', 60);
        $this->mensaje($chat, 'out', "Perfecto, anotado.\n\nDetalle del pedido:\n• 1 × CERVEZA CORONA PORRON PACK X 24 330ML — \$75.000\nSubtotal de productos: \$75.000\nEl envío no está incluido: te lo confirmamos aparte.", 50, [
            'ai_catalog_article_ids' => [(int) $this->a['corona']->id, (int) $this->a['estuche']->id],
        ]);
        $this->mensaje($chat, 'in', $pregunta, 0);

        return $chat;
    }

    /**
     * 🔴 CA10 — Con un renglón de $75.000 y el modelo sugiriendo «ESTUCHE MADERA MIX PREMIUM X 3» en el texto: el detalle dice «Subtotal de productos:
     * $75.000», sin «no pude cotizar» ni consulta de cotizar renglón. Hoy la palabra «MIX» del nombre sugerido lo marca incompleto.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca10_un_articulo_mix_sugerido_no_marca_incompleto()
    {
        $this->texto_de_la_ia = "Con gusto, algunas opciones para sumar:\nESTUCHE MADERA MIX PREMIUM X 3 — \$69.000\n¿Cuál preferís?\n[TOTAL:art" . $this->a['corona']->id . 'x1]';

        $mensaje = $this->correr_job($this->chat_con_la_corona_pedida('que producto puedo sumar para llegar al monto minimo'));
        $cuerpo  = (string) $mensaje->body;

        $this->assertStringContainsString('Subtotal de productos: $75.000', $cuerpo, 'Salió: «' . $cuerpo . '»');
        $this->assertStringNotContainsString(self::INCOMPLETO, $cuerpo);
        $this->assertStringNotContainsString('Cotizar renglón del pedido', (string) $mensaje->ai_follow_up_note, 'No hay consulta de cotizar renglón.');
    }

    /**
     * 🔴 CA11 — No de menos: «quiero la promo catena y 1 fernet» (una promo que no tiene Ref), un «Anotado el combo Catena» dicho por el modelo y un
     * «mix» que no es parte de ningún renglón siguen dando un detalle incompleto, sin subtotal.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca11_una_promo_pedida_sigue_incompleta()
    {
        $casos = [
            'la promo la pidió el cliente'  => ['quiero la promo catena y 1 fernet', "Anotado.\n[TOTAL:art" . $this->a['fernet']->id . 'x1]'],
            'el modelo anotó un combo'      => ['quiero un fernet', "Anotado el combo Catena.\n[TOTAL:art" . $this->a['fernet']->id . 'x1]'],
            'un mix que no es un renglón'   => ['quiero un fernet y un mix', "Anotado.\n[TOTAL:art" . $this->a['fernet']->id . 'x1]'],
        ];

        foreach ($casos as $nombre => $caso) {
            $chat = $this->chat();
            $this->mensaje($chat, 'in', 'tienen fernet?', 60);
            $this->mensaje($chat, 'out', 'Tengo el FERNET BRANCA 750 a $18.000.', 50, ['ai_catalog_article_ids' => [(int) $this->a['fernet']->id]]);
            $this->mensaje($chat, 'in', $caso[0], 0);

            $this->texto_de_la_ia = $caso[1];

            $cuerpo = (string) $this->correr_job($chat)->body;

            $this->assertStringContainsString(self::INCOMPLETO, $cuerpo, $nombre . '. Salió: «' . $cuerpo . '»');
            $this->assertStringNotContainsString('Subtotal de productos', $cuerpo, $nombre . ': sin subtotal.');
        }
    }

    /**
     * 🔴 CA10/CA11 (detector, ronda 2) — `order_mentions_promo($cliente, $modelo, $bloque_de_promos, $nombres_del_catalogo)`: como en develop (cuentan el
     * bloque de promos del turno y lo que escribió el cliente), salvo que del texto del MODELO se sacan antes los nombres de los artículos del catálogo.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca10_el_detector_de_promo_en_el_pedido()
    {
        $estuche = 'ESTUCHE MADERA MIX PREMIUM X 3';

        // Un artículo del catálogo con «MIX» en el nombre, sugerido por el modelo: no es el pedido.
        $this->assertFalse(WhatsappOrderTotalHelper::order_mentions_promo('que puedo sumar', 'Podés sumar el ' . $estuche . ' a $69.000.', '', [$estuche]));

        // El cliente pide una promo, o dice «mix» (aunque sea parte de un nombre): como en develop, queda incompleto por prudencia.
        $this->assertTrue(WhatsappOrderTotalHelper::order_mentions_promo('quiero la promo catena y 1 fernet', '', '', []));
        $this->assertTrue(WhatsappOrderTotalHelper::order_mentions_promo('quiero el estuche mix', '', '', [$estuche]));

        // El modelo anota un combo que no es un artículo del catálogo.
        $this->assertTrue(WhatsappOrderTotalHelper::order_mentions_promo('quiero un fernet', 'Anotado el combo Catena.', '', []));

        // El bloque de promos del turno cuenta como en develop.
        $this->assertTrue(WhatsappOrderTotalHelper::order_mentions_promo('quiero un fernet', 'Anotado.', "- Promo: CATENA X 6", []));

        // Sin nada de eso.
        $this->assertFalse(WhatsappOrderTotalHelper::order_mentions_promo('quiero un fernet', 'Anotado.', '', []));
    }

    /**
     * 🔴 RONDA 2 (punto 5) — Dos turnos: «quiero la promo catena y 1 fernet» (detalle incompleto) y después «dale, cuanto es todo?» sin la palabra promo:
     * el segundo detalle sigue sin subtotal completo, porque el anterior cerró incompleto por esa promo.
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_la_promo_pedida_antes_sigue_incompleta_en_el_turno_siguiente()
    {
        $chat = $this->chat();
        $this->mensaje($chat, 'in', 'tienen fernet?', 90);
        $this->mensaje($chat, 'out', 'Tengo el FERNET BRANCA 750 a $18.000.', 80, ['ai_catalog_article_ids' => [(int) $this->a['fernet']->id]]);
        $this->mensaje($chat, 'in', 'quiero la promo catena y 1 fernet', 70);
        $this->mensaje($chat, 'out', "Anotado.\n\nDetalle del pedido:\n• 1 × FERNET BRANCA 750 — \$18.000\nHay un producto que no pude cotizar: el subtotal te lo confirma el equipo.", 60, [
            'ai_catalog_article_ids' => [(int) $this->a['fernet']->id],
        ]);
        $this->mensaje($chat, 'in', 'dale, cuanto es todo?', 0);

        $this->texto_de_la_ia = "Le paso el detalle.\n[TOTAL:art" . $this->a['fernet']->id . 'x1]';

        $cuerpo = (string) $this->correr_job($chat)->body;

        $this->assertStringContainsString(self::INCOMPLETO, $cuerpo, 'Salió: «' . $cuerpo . '»');
        $this->assertStringNotContainsString('Subtotal de productos', $cuerpo);
    }
}
