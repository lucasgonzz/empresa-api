<?php

namespace Tests\Feature\Whatsapp;

use App\Http\Controllers\Helpers\WhatsappChatHelper;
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
 * Misión asistente-diario-20261225 (AC2, CA10 a CA12 y CA14) — el detalle trae lo que el texto suma y «Falta
 * confirmar» queda limpio.
 *
 * El caso real (chat 186 de una ferretería, mensajes 1545 a 1550): el texto del agente sumaba el aguarrás pero el
 * detalle no lo traía, y «Falta confirmar» listaba «consultar el precio de Aguarrás 1l o tiner…», «Cetol roble claro
 * 1l» (ya resuelto por el cetol satinado), «dos lijas de 180» y «lijas de mano sisi» (el mismo pedido dos veces).
 *
 * Los mensajes del cliente y del agente son los textuales. Nada sale a la red. PHP 7.4.
 *
 * @group whatsapp
 */
class AC25_2_Detalle_y_falta_confirmar_del_chat_186_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** [1547] CLIENTE, textual. */
    const PEDIDO = "Te quería consultar el precio de \n-Aguarrás 1l o tiner es para madera nose si cambia algo \n-Cetol roble claro 1l \n-Un pincel de 3 cm\n-rodillo de 8cm maso \n-dos lijas de 180";

    /** [1548] AGENTE, textual (sin marca de total). */
    const RESPUESTA_CON_PRECIOS = "Te paso lo que encontré:\n\nCetol roble claro 1L: lo tengo en brillante a \$24.602,01 y en satinado a \$18.925,10. ¿Cuál preferís?\nAguarrás 1L: hay diluyente aguarrás de 1L a \$4.203,54. El aguarrás de otra marca está sin stock. Para el Cetol sirve el aguarrás, no el tiner.\nPincel de 3 cm: pincel mecánico N°3 a \$6.177,45 (el N°3 son unos 3 cm). Los Essamet de 3\" están sin stock.\nRodillo de 8 cm: rodillo mini de 8 cm, apto epoxi, a \$1.155,88.\nLija 180: disco lija antiempaste 5 g gr. 180 a \$751,88 cada uno. Si necesitás lija de mano de 180 en otra presentación, decime.\n\n¿Confirmás el Cetol brillante o satinado, y si las lijas son dos unidades de ese disco?";

    /** [1550] AGENTE, el texto del modelo (lo que va antes del detalle que escribe el sistema). */
    const RESPUESTA_CON_EL_RESTO = "Dale, el Cetol satinado roble 1L va. Sobre las lijas de mano de 180, en la búsqueda sólo aparecen lijas con velcro de grano 120, 40 y 60: de mano de 180 no las tengo cargadas, así que no te quiero ofrecer otra cosa como si fuera lo que pediste. Lo consulto con el equipo.\n\n¿Te armo el pedido con el resto? Sería el Cetol satinado roble 1L, el aguarrás de 1L, el pincel mecánico N°3 y el rodillo mini de 8 cm. Decime a nombre de quién lo dejo y si las lijas las querés sumar cuando te confirme.";

    /** El mismo turno sin que el texto enumere el aguarrás (CA11). */
    const RESPUESTA_SIN_EL_AGUARRAS = "Dale, el Cetol satinado roble 1L va.\n\n¿Te armo el pedido con el resto? Sería el Cetol satinado roble 1L, el pincel mecánico N°3 y el rodillo mini de 8 cm.";

    /** El renglón del aguarrás tal como lo escribe el sistema. */
    const RENGLON_DEL_AGUARRAS = '• 1 × DILUYENTE AGUARRAS 1L — $4.203,54';

    /** @var User */
    protected $comercio;

    /** @var string */
    protected $texto_de_la_ia = '';

    /** @var array<string,\App\Models\Article> Catálogo del test, por clave corta. */
    protected $articulos = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp AC25-2',
            'company_name' => 'Ferretería AC25',
            'email'        => 'whatsapp-ac25-2-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-ac25-2',
            'phone_number_id'          => '5491100000252',
            'webhook_secret'           => 'secreto-ac25-2',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        // Los cuatro últimos están para que «claro», «mano» y «madera» sean palabras del catálogo, como en el real.
        $this->articulos = [
            'satinado'   => $this->articulo('CETOL SATINADO, ROBLE 1L', 18925.10),
            'brillante'  => $this->articulo('CETOL BRILLANTE, ROBLE CLARO 1L', 24602.01),
            'aguarras'   => $this->articulo('DILUYENTE AGUARRAS 1L', 4203.54),
            'pincel'     => $this->articulo('PINCEL MECANICO NRO.3', 6177.45),
            'rodillo'    => $this->articulo('RODILLO MINI TERMOF.(APTO EPOXI) DE 8 CMS.', 1155.88),
            'disco'      => $this->articulo('DISCO LIJA ANTIEMPASTE 5G GR. 180', 751.88),
            'velcro'     => $this->articulo('LIJA VELCRO GR 120', 300),
            'guante'     => $this->articulo('GUANTE DE MANO MOTEADO', 900),
            'barniz'     => $this->articulo('BARNIZ PARA MADERA 1L', 9000),
            'madera'     => $this->articulo('MADERA PINO CEPILLADA', 5000),
        ];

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

    /**
     * CA10 y CA14 (el chat 186 entero): el aguarrás que el texto suma entra al detalle y queda un solo pendiente.
     *
     * @test
     */
    public function ca10_chat_186()
    {
        $mensaje = $this->chat_186(self::RESPUESTA_CON_EL_RESTO);
        $bloque  = $this->bloque($mensaje);

        // Precondición de la regla del aguarrás: el artículo está en el catálogo que vio el modelo en ese turno.
        $this->assertContains($this->articulos['aguarras']->id, (array) $mensaje->ai_catalog_article_ids, 'El aguarrás tiene que estar en el catálogo del turno.');

        $this->assertStringContainsString(self::RENGLON_DEL_AGUARRAS, $bloque);
        $this->assertStringContainsString('• 1 × CETOL SATINADO, ROBLE 1L — $18.925,10', $bloque);
        $this->assertStringContainsString('• 1 × PINCEL MECANICO NRO.3 — $6.177,45', $bloque);
        $this->assertStringContainsString('• 1 × RODILLO MINI TERMOF.(APTO EPOXI) DE 8 CMS. — $1.155,88', $bloque);

        $this->assertSame(['• dos lijas de 180 (lijas de mano)'], $this->pendientes($bloque), $bloque);
        $this->assertStringContainsString('Subtotal parcial, sin lo que falta confirmar: $30.461,97', $bloque);

        $this->assertStringNotContainsString('Cetol roble claro', $bloque);
        $this->assertStringNotContainsString('sisi', $bloque);
        $this->assertStringNotContainsString('consultar el precio', $bloque);
        $this->assertStringNotContainsString('Aguarrás 1l o tiner', $bloque);
    }

    /**
     * CA11: si el texto del modelo no enumera el aguarrás, no se agrega: queda pendiente, con el texto limpio.
     *
     * @test
     */
    public function ca11_sin_enumeracion_no_agrega()
    {
        $bloque = $this->bloque($this->chat_186(self::RESPUESTA_SIN_EL_AGUARRAS));

        $this->assertStringNotContainsString('DILUYENTE AGUARRAS', $bloque);
        $this->assert_aguarras_pendiente_y_limpio($bloque);
    }

    /**
     * CA11: con dos aguarrás en el catálogo del turno no se elige ninguno.
     *
     * @test
     */
    public function ca11_dos_candidatos_no_agrega()
    {
        $puro = $this->articulo('AGUARRAS PURO 1L', 5000);

        $mensaje = $this->chat_186(self::RESPUESTA_CON_EL_RESTO);
        $bloque  = $this->bloque($mensaje);

        $vistos = (array) $mensaje->ai_catalog_article_ids;
        $this->assertContains($this->articulos['aguarras']->id, $vistos, 'Los dos aguarrás tienen que estar en el catálogo del turno.');
        $this->assertContains($puro->id, $vistos, 'Los dos aguarrás tienen que estar en el catálogo del turno.');

        $this->assertStringNotContainsString('DILUYENTE AGUARRAS', $bloque);
        $this->assertStringNotContainsString('AGUARRAS PURO', $bloque);
        $this->assert_aguarras_pendiente_y_limpio($bloque);
    }

    /**
     * CA12 (guarda, pasa hoy y tiene que seguir): dos pedidos distintos de lijas quedan en dos viñetas.
     *
     * @test
     */
    public function ca12_dos_lijas_distintas_quedan_dos()
    {
        $pendientes = $this->pendientes_de_las_lijas('y también una lija de mano');

        $this->assertCount(2, $pendientes, implode("\n", $pendientes));
        $this->assertStringContainsString('180', $pendientes[0]);
        $this->assertStringContainsString('mano', $pendientes[1]);
    }

    /**
     * CA12 (guarda, pasa hoy y tiene que seguir): aunque el segundo pedido contenga las palabras del primero, la
     * señal de sumar («también») los mantiene separados.
     *
     * @test
     */
    public function ca12_con_senal_de_sumar_no_se_fusionan()
    {
        $pendientes = $this->pendientes_de_las_lijas('y también otra lija de 180 de mano');

        $this->assertCount(2, $pendientes, implode("\n", $pendientes));
    }

    // --- Revisión independiente (ronda 1): ante la duda, el texto del modelo NO suma un renglón ----------------

    /**
     * «un pincel para barniz» con «el pincel… para el barniz» no suma el barniz: es para qué sirve, no un producto pedido.
     *
     * @test
     */
    public function r1_un_complemento_con_para_no_suma_un_renglon()
    {
        $chat = $this->chat();
        $this->entrante($chat, 'Necesito un cetol satinado roble 1l, un pincel para barniz y un rodillo de 8cm');

        $this->texto_de_la_ia = 'Sería el Cetol satinado roble 1L, el pincel mecánico N°3 para el barniz y el rodillo mini de 8 cm.'
            . ' [TOTAL:art' . $this->articulos['satinado']->id . 'x1, art' . $this->articulos['pincel']->id . 'x1, art'
            . $this->articulos['rodillo']->id . 'x1]';

        $mensaje = $this->correr_job($chat);
        $bloque  = $this->bloque($mensaje);

        $this->assertContains($this->articulos['barniz']->id, (array) $mensaje->ai_catalog_article_ids, 'El barniz tiene que estar en el catálogo del turno.');
        $this->assertStringNotContainsString('BARNIZ PARA MADERA', $bloque, $bloque);
    }

    /**
     * El aguarrás diferido, ofrecido o negado en el texto del modelo no entra al detalle.
     *
     * @test
     * @dataProvider textos_que_no_suman_el_aguarras
     *
     * @param  string  $texto
     * @return void
     */
    public function r1_diferido_u_ofrecido_no_suma($texto)
    {
        $bloque = $this->bloque($this->chat_186($texto));

        $this->assertStringNotContainsString('DILUYENTE AGUARRAS', $bloque, $bloque);
    }

    /**
     * @return array<string,array{0: string}>
     */
    public function textos_que_no_suman_el_aguarras()
    {
        $pedido = 'Sería el Cetol satinado roble 1L, el pincel mecánico N°3 y el rodillo mini de 8 cm';

        return [
            'diferido'                 => [$pedido . ', y el aguarrás lo vemos cuando me confirmes.'],
            'oferta en pregunta'       => [$pedido . ', ¿te sumo también el aguarrás?'],
            'pregunta sin espacio'     => [$pedido . ' y el aguarrás?Avisame.'],
            'oferta condicional'       => [$pedido . ' y si querés te agrego el aguarrás.'],
            'para después'             => [$pedido . ' y después el aguarrás.'],
        ];
    }

    /**
     * La limpieza nunca deja una viñeta sin producto: «1 maso» (un mazo escrito con s) no queda en «1».
     *
     * @test
     */
    public function la_limpieza_no_deja_una_vineta_sin_producto()
    {
        $limpiar = new \ReflectionMethod(\App\Http\Controllers\Helpers\WhatsappOrderRetentionHelper::class, 'clean_piece');
        $limpiar->setAccessible(true);

        $this->assertSame('1 maso', $limpiar->invoke(null, '1 maso'));
        $this->assertSame('rodillo de 8cm', $limpiar->invoke(null, 'rodillo de 8cm maso'));
    }

    // ---------------------------------------------------------------------

    /**
     * Los mensajes del chat 186 en dos turnos del agente; devuelve el segundo (el del detalle).
     *
     * @param  string  $texto_del_segundo_turno  Texto del modelo en el turno del detalle (sin la marca).
     * @return \App\Models\WhatsappChatMessage
     */
    protected function chat_186($texto_del_segundo_turno)
    {
        $chat = $this->chat();

        $this->entrante($chat, 'Holaaa buen dia');
        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'out', 'source' => 'ia', 'body' => 'Hola. ¿En qué te puedo ayudar?']);
        $this->entrante($chat, self::PEDIDO);

        $this->texto_de_la_ia = self::RESPUESTA_CON_PRECIOS;
        WhatsappChatHelper::mark_ai_message_sent($this->correr_job($chat), 'wamid.AC25.2');

        $this->entrante($chat, 'El satinado y lijas de mano sisi');

        $this->texto_de_la_ia = $texto_del_segundo_turno . ' [TOTAL:art' . $this->articulos['satinado']->id . 'x1, art'
            . $this->articulos['pincel']->id . 'x1, art' . $this->articulos['rodillo']->id . 'x1]';

        return $this->correr_job($chat);
    }

    /**
     * Un pedido de pincel y dos lijas de 180, y después otro mensaje con más lijas. Devuelve las viñetas pendientes.
     *
     * @param  string  $segundo_mensaje
     * @return array<int,string>
     */
    protected function pendientes_de_las_lijas($segundo_mensaje)
    {
        $chat = $this->chat();
        $this->entrante($chat, 'Necesito un pincel de 3 cm y dos lijas de 180');
        $this->entrante($chat, $segundo_mensaje);
        $this->texto_de_la_ia = 'Te paso el detalle. [TOTAL:art' . $this->articulos['pincel']->id . 'x1]';

        return $this->pendientes($this->bloque($this->correr_job($chat)));
    }

    /**
     * El bloque que escribe el sistema, desde «Detalle del pedido:».
     *
     * @param  \App\Models\WhatsappChatMessage  $mensaje
     * @return string
     */
    protected function bloque(WhatsappChatMessage $mensaje)
    {
        $cuerpo = (string) $mensaje->body;
        $desde  = strpos($cuerpo, 'Detalle del pedido');

        $this->assertNotFalse($desde, 'La respuesta tenía que traer el detalle del pedido: ' . $cuerpo);

        return substr($cuerpo, $desde);
    }

    /**
     * Las viñetas que siguen a «Falta confirmar:».
     *
     * @param  string  $bloque
     * @return array<int,string>
     */
    protected function pendientes($bloque)
    {
        $desde = strpos($bloque, 'Falta confirmar:');

        if ($desde === false) {
            return [];
        }

        $vinetas = [];
        foreach (array_slice(explode("\n", substr($bloque, $desde)), 1) as $linea) {
            if (strpos(trim($linea), '•') !== 0) {
                break;
            }
            $vinetas[] = trim($linea);
        }

        return $vinetas;
    }

    /**
     * El aguarrás sigue en «Falta confirmar», y la viñeta empieza por el producto, sin la frase de consulta.
     *
     * @param  string  $bloque
     * @return void
     */
    protected function assert_aguarras_pendiente_y_limpio($bloque)
    {
        $empiezan = array_filter($this->pendientes($bloque), function ($vineta) {
            return strpos($vineta, '• Aguarrás 1l') === 0;
        });

        $this->assertCount(1, $empiezan, 'El aguarrás queda pendiente y su viñeta empieza con «Aguarrás 1l»: ' . $bloque);
        $this->assertStringNotContainsString('consultar el precio', $bloque);
    }

    /** Artículo activo con stock. */
    protected function articulo($nombre, $precio)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => $precio,
            'stock'       => 100,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
        ]);
    }

    /** @return WhatsappChat */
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

    /** Entrante del cliente. */
    protected function entrante(WhatsappChat $chat, $texto)
    {
        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => $texto]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /** @return WhatsappChatMessage La saliente más nueva. */
    protected function correr_job(WhatsappChat $chat)
    {
        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderBy('id', 'DESC')->first();

        $this->assertNotNull($mensaje, 'El job tenía que dejar una respuesta.');

        return $mensaje;
    }
}
