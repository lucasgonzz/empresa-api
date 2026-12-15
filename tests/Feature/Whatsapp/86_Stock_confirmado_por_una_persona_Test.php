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
 * Misión asistente-diario-20261215-b (R4a, D1) — lo que una persona del comercio confirma en el chat vale más que el stock del sistema.
 *
 * 🔴 EL CASO REAL (Ferre Total, chat 139): la IA dijo que el bulón 1/4 x 3 1/2 «figura a $199,27 pero sin stock», una persona contestó desde el
 * celular «tenemos cuantos necesitas» y la IA siguió diciendo «sin stock» cuatro veces: el mismo turno le mandaba la línea «Stock: 0» y la
 * sección «SIN STOCK: no los ofrezcas», que contradecía la consigna de «lo que dijo una persona vale».
 *
 * Contrato (con el modelo simulado, mirando el payload que viaja):
 *  - una saliente de una persona («tenemos», «hay stock», «tengo 5»...) sin «?», de hasta 60 caracteres, confirma el ÚNICO artículo sin stock
 *    que nombró la respuesta de la IA a la que contesta (dentro de los 10 mensajes previos), durante 7 días y en ese chat;
 *  - el artículo confirmado sale de la sección SIN STOCK, su línea dice «Stock: confirmado por una persona del comercio» y hay una nota interna
 *    que lo nombra;
 *  - «tenemos que ver», «hay que pedirlo», «¿tenemos?», un «no hay» posterior, un mensaje de hace 8 días o de otro chat NO confirman;
 *  - con dos artículos sin stock en la respuesta no se marca ninguno: sólo se cita lo que dijo la persona;
 *  - sin confirmación el payload no lleva ni la nota ni el texto nuevo.
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 *
 * @group whatsapp
 */
class Test86_Stock_confirmado_por_una_persona_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Lo que dice la línea del artículo confirmado en lugar de «Stock: 0». */
    const ETIQUETA_CONFIRMADO = 'Stock: confirmado por una persona del comercio';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var array Los cuerpos que salieron hacia el modelo, en orden. */
    protected $payloads = [];

    /** @var Article Bulón de 3 1/2: el de la charla real, sin stock en el sistema. */
    protected $bulon_3_y_medio;

    /** @var Article Bulón de 3, con stock. */
    protected $bulon_3;

    /** @var Article Un perno, también sin stock (para el caso de dos agotados en la misma respuesta). */
    protected $perno;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 86',
            'company_name' => 'Ferretería 86',
            'email'        => 'whatsapp-86-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-86',
            'phone_number_id'          => '5491100000086',
            'webhook_secret'           => 'secreto-86',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        $this->bulon_3_y_medio = $this->articulo('BULON CABEZA REDONDA 1/4 X 3 1/2', 199.27, 0);
        $this->bulon_3         = $this->articulo('BULON CABEZA REDONDA 1/4 X 3', 175.85, 10);
        $this->perno           = $this->articulo('PERNO HEXAGONAL 5/16 X 2', 88.50, 0);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'   => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
                $this->payloads[] = $request->data();

                return Http::response([
                    'model'   => 'deepseek-de-prueba',
                    'content' => [['type' => 'text', 'text' => 'Perfecto, lo anoto.']],
                    'usage'   => ['input_tokens' => 100, 'output_tokens' => 20],
                ], 200);
            },
            '*' => Http::response([], 200),
        ]);
    }

    /** Crea un artículo activo del comercio con el stock dado. */
    protected function articulo($nombre, $precio, $stock)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => $precio,
            'stock'       => $stock,
            'slug'        => Str::slug($nombre) . '-' . uniqid(),
        ]);
    }

    /** Chat nuevo del comercio. */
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
     * Agrega un mensaje al chat con la antigüedad dada (en minutos). `$extra` pisa las columnas (source, ai_catalog_article_ids...).
     * Una persona del comercio escribe con source `celular`.
     */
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

    /** Un mensaje de una persona del comercio, escrito desde el celular. */
    protected function persona(WhatsappChat $chat, $texto, $hace_minutos)
    {
        $this->mensaje($chat, 'out', $texto, $hace_minutos, ['source' => 'celular']);
    }

    /** Corre el job del chat. */
    protected function correr_job(WhatsappChat $chat)
    {
        $this->payloads = [];

        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $this->assertNotEmpty($this->payloads, 'El agente tenía que llamar al modelo.');
    }

    /** Todo lo que viajó al modelo en la primera llamada (los turnos) como un solo texto. */
    protected function texto_del_payload()
    {
        $texto = '';

        foreach ($this->payloads[0]['messages'] as $turno) {
            if (is_string($turno['content'])) {
                $texto .= $turno['content'] . "\n";
                continue;
            }

            foreach ((array) $turno['content'] as $bloque) {
                $texto .= (isset($bloque['text']) ? $bloque['text'] : '') . "\n";
            }
        }

        return $texto;
    }

    /**
     * Chat donde la IA ofreció los artículos dados con sus precios y el cliente ya preguntó. No agrega a la persona.
     *
     * @param  string  $texto_de_la_ia
     * @param  array   $articulos  Los artículos que el catálogo de ese turno recordó.
     * @param  int     $hace_minutos  Antigüedad de la respuesta de la IA.
     */
    protected function chat_con_oferta($texto_de_la_ia, array $articulos, $hace_minutos = 300)
    {
        $chat = $this->chat();

        $this->mensaje($chat, 'in', 'necesito bulones de cabeza redonda', $hace_minutos + 5);
        $this->mensaje($chat, 'out', $texto_de_la_ia, $hace_minutos, [
            'ai_catalog_article_ids' => array_map(function ($articulo) {
                return (int) $articulo->id;
            }, $articulos),
        ]);

        return $chat;
    }

    /** La oferta real: el de 3 con stock y el de 3 1/2 sin stock. */
    protected function texto_de_la_oferta_real()
    {
        return 'Tengo el de 3 a $175,85. El 1/4 x 3 1/2 cabeza redonda figura a $199,27 pero sin stock.';
    }

    /** Cierra el chat con el entrante que el job va a contestar. */
    protected function ultimo_del_cliente(WhatsappChat $chat)
    {
        $this->mensaje($chat, 'in', 'dale, mandame 10 del de 3 1/2', 0);
    }

    /**
     * 🔴 CA1 — La secuencia real: la IA dijo «sin stock» del 3 1/2 ($199,27), una persona contestó «tenemos cuantos necesitas» y el cliente
     * insiste. El payload trae el artículo con «Stock: confirmado por una persona del comercio», fuera de la sección SIN STOCK, sin AGOTADO y con
     * la nota que lo nombra. Hoy sale «Stock: 0 ... | AGOTADO» bajo la orden de no ofrecerlo.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca1_lo_confirmado_por_una_persona_gana_al_stock_cero()
    {
        $chat = $this->chat_con_oferta($this->texto_de_la_oferta_real(), [$this->bulon_3_y_medio, $this->bulon_3]);
        $this->persona($chat, 'tenemos cuantos necesitas', 280);
        $this->ultimo_del_cliente($chat);

        $this->correr_job($chat);
        $payload = $this->texto_del_payload();

        $this->assertStringContainsString(
            '- BULON CABEZA REDONDA 1/4 X 3 1/2 | Precio: $199,27 | ' . self::ETIQUETA_CONFIRMADO,
            $payload,
            'La línea del artículo dice que una persona confirmó el stock.'
        );
        $this->assertStringNotContainsString('Stock: 0', $payload, 'Ninguna línea dice Stock: 0.');
        $this->assertStringNotContainsString('AGOTADO', $payload, 'Ya no está marcado como agotado.');
        $this->assertStringNotContainsString('SIN STOCK', $payload, 'La sección SIN STOCK no viaja: no queda ningún agotado.');
        $this->assertStringContainsString(
            'Una persona del comercio confirmó en este chat que hay: BULON CABEZA REDONDA 1/4 X 3 1/2',
            $payload,
            'La nota interna nombra el artículo confirmado.'
        );
        $this->assertStringContainsString('no digas que no hay', $payload);
    }

    /**
     * 🔴 CA1 (afuera del historial) — La respuesta de la IA y el «tenemos» quedaron fuera de los últimos 20 mensajes: el artículo no está en el
     * catálogo del turno por ninguna otra vía. La confirmación se lee de la base (7 días, 100 mensajes) y el artículo se suma al catálogo.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca1_la_confirmacion_vieja_se_lee_de_la_base_y_suma_el_articulo()
    {
        $chat = $this->chat_con_oferta($this->texto_de_la_oferta_real(), [$this->bulon_3_y_medio, $this->bulon_3], 600);
        $this->persona($chat, 'tenemos cuantos necesitas', 590);

        // 22 mensajes de otra charla empujan la oferta fuera de los 20 del historial.
        for ($i = 1; $i <= 11; $i++) {
            $this->mensaje($chat, 'in', 'Consulta número ' . $i . ' sobre otra cosa', 400 - $i * 10);
            $this->mensaje($chat, 'out', 'Respuesta número ' . $i . ' sobre otra cosa.', 395 - $i * 10);
        }

        $this->ultimo_del_cliente($chat);

        $this->correr_job($chat);
        $payload = $this->texto_del_payload();

        $this->assertStringContainsString('- BULON CABEZA REDONDA 1/4 X 3 1/2 | Precio: $199,27 | ' . self::ETIQUETA_CONFIRMADO, $payload, 'El artículo confirmado entra al catálogo aunque su oferta ya no esté en el historial.');
        $this->assertStringNotContainsString('AGOTADO', $payload);
        $this->assertStringContainsString('Una persona del comercio confirmó en este chat que hay: BULON CABEZA REDONDA 1/4 X 3 1/2', $payload);
    }

    /**
     * 🔴 CA2 — Lo que NO confirma: «tenemos que ver», «hay que pedirlo», «¿tenemos?», un «no tenemos» posterior, un mensaje de 8 días atrás y la
     * confirmación de OTRO chat. En todos el artículo sigue agotado y el payload no trae ni la etiqueta nueva ni ninguna de las dos notas.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca2_frases_que_no_confirman_y_negacion_posterior()
    {
        $escenarios = [
            'tenemos que ver'    => function ($chat) {
                $this->persona($chat, 'tenemos que ver', 280);
            },
            'hay que pedirlo'    => function ($chat) {
                $this->persona($chat, 'hay que pedirlo', 280);
            },
            '¿tenemos?'          => function ($chat) {
                $this->persona($chat, '¿tenemos?', 280);
            },
            'no hay más tarde'   => function ($chat) {
                $this->persona($chat, 'tenemos', 280);
                $this->persona($chat, 'uy no tenemos, se terminó', 270);
            },
            'sin ninguna persona' => function ($chat) {
            },
        ];

        foreach ($escenarios as $nombre => $armar) {
            $chat = $this->chat_con_oferta($this->texto_de_la_oferta_real(), [$this->bulon_3_y_medio, $this->bulon_3]);
            $armar($chat);
            $this->ultimo_del_cliente($chat);

            $this->correr_job($chat);
            $this->verificar_que_sigue_agotado($nombre);
        }

        // Un mensaje de hace 8 días (la oferta y el «tenemos» son de esa fecha): fuera de la ventana de 7 días.
        $ocho_dias = 8 * 24 * 60;
        $chat = $this->chat_con_oferta($this->texto_de_la_oferta_real(), [$this->bulon_3_y_medio, $this->bulon_3], $ocho_dias);
        $this->persona($chat, 'tenemos', $ocho_dias - 10);
        $this->ultimo_del_cliente($chat);
        $this->correr_job($chat);
        $this->verificar_que_sigue_agotado('hace 8 días');

        // La confirmación está en OTRO chat del mismo comercio: no cuenta acá.
        $otro = $this->chat_con_oferta($this->texto_de_la_oferta_real(), [$this->bulon_3_y_medio, $this->bulon_3]);
        $this->persona($otro, 'tenemos', 280);
        $este = $this->chat_con_oferta($this->texto_de_la_oferta_real(), [$this->bulon_3_y_medio, $this->bulon_3]);
        $this->ultimo_del_cliente($este);
        $this->correr_job($este);
        $this->verificar_que_sigue_agotado('otro chat');
    }

    /**
     * Afirma que el artículo de 3 1/2 sigue marcado como agotado y que el payload no lleva nada de lo nuevo.
     *
     * @param  string  $escenario  Para el mensaje de la falla.
     */
    protected function verificar_que_sigue_agotado($escenario)
    {
        $payload = $this->texto_del_payload();

        $this->assertStringContainsString('BULON CABEZA REDONDA 1/4 X 3 1/2 | Precio: $199,27 | Stock: 0 | ', $payload, $escenario . ': sigue con su stock del sistema.');
        $this->assertStringContainsString('| AGOTADO', $payload, $escenario . ': sigue agotado.');
        $this->assertStringNotContainsString(self::ETIQUETA_CONFIRMADO, $payload, $escenario . ': nadie confirmó nada.');
        $this->assertStringNotContainsString('Una persona del comercio confirmó', $payload, $escenario . ': no hay nota de confirmación.');
        $this->assertStringNotContainsString('Una persona del comercio contestó', $payload, $escenario . ': tampoco hay cita (no era una confirmación).');
    }

    /**
     * 🔴 CA2 (dos agotados) — El «tenemos» contesta a una respuesta que nombra DOS artículos sin stock: no se sabe a cuál se refiere, así que
     * ninguno se marca (los dos siguen agotados) y al modelo sólo le llega la cita de lo que dijo la persona y a qué contestaba.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca2_con_dos_agotados_en_la_respuesta_no_se_marca_ninguno_y_va_la_cita()
    {
        $chat = $this->chat_con_oferta(
            'El 1/4 x 3 1/2 figura a $199,27 y el perno de 5/16 a $88,50, pero los dos sin stock.',
            [$this->bulon_3_y_medio, $this->perno]
        );
        $this->persona($chat, 'tenemos', 280);
        $this->ultimo_del_cliente($chat);

        $this->correr_job($chat);
        $payload = $this->texto_del_payload();

        $this->assertSame(2, substr_count($payload, '| AGOTADO'), 'Los dos siguen agotados.');
        $this->assertStringNotContainsString(self::ETIQUETA_CONFIRMADO, $payload);
        $this->assertStringContainsString('Una persona del comercio contestó «tenemos»', $payload, 'La cita de lo que dijo la persona.');
        $this->assertStringContainsString('respondiendo a «El 1/4 x 3 1/2 figura a $199,27', $payload, 'Y la frase de la IA a la que contestaba.');
    }

    /**
     * 🔴 RONDA 2 (punto 3) — Confirma sólo el mensaje ENTERO de una lista cerrada. «tenemos de 3 nomás», «tenemos de otra marca», «tenemos todo menos
     * ese», «hay 0», «hay stock recien el jueves» y «quedan 2» no confirman. Un entrante que es una pregunta o un pedido de otra cosa entre la
     * respuesta de la IA y el «tenemos» lo invalida («Tenes arandelas de 1/4?»). Un entrante que no pregunta ni pide («10 UNIDADES con sus tuercas.»)
     * no lo invalida: es la secuencia real.
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_la_confirmacion_es_el_mensaje_entero()
    {
        foreach (['tenemos de 3 nomás', 'tenemos de otra marca', 'tenemos todo menos ese', 'hay 0', 'hay stock recien el jueves', 'quedan 2'] as $frase) {
            $chat = $this->chat_con_oferta($this->texto_de_la_oferta_real(), [$this->bulon_3_y_medio, $this->bulon_3]);
            $this->persona($chat, $frase, 280);
            $this->ultimo_del_cliente($chat);

            $this->correr_job($chat);
            $this->verificar_que_sigue_agotado('«' . $frase . '»');
        }

        // Una pregunta de otra cosa entre la oferta y el «tenemos»: el «tenemos» contesta a eso.
        foreach (['Tenes arandelas de 1/4?', 'necesito arandelas', 'tienen tuercas'] as $pregunta) {
            $chat = $this->chat_con_oferta($this->texto_de_la_oferta_real(), [$this->bulon_3_y_medio, $this->bulon_3]);
            $this->mensaje($chat, 'in', $pregunta, 285);
            $this->persona($chat, 'tenemos', 280);
            $this->ultimo_del_cliente($chat);

            $this->correr_job($chat);
            $this->verificar_que_sigue_agotado('«' . $pregunta . '» y después «tenemos»');
        }

        // La secuencia real: oferta, «10 UNIDADES con sus tuercas.» del cliente y «tenemos» de la persona.
        $chat = $this->chat_con_oferta($this->texto_de_la_oferta_real(), [$this->bulon_3_y_medio, $this->bulon_3]);
        $this->mensaje($chat, 'in', '10 UNIDADES con sus tuercas.', 285);
        $this->persona($chat, 'tenemos', 280);
        $this->ultimo_del_cliente($chat);

        $this->correr_job($chat);
        $this->assertStringContainsString(self::ETIQUETA_CONFIRMADO, $this->texto_del_payload());
    }

    /**
     * 🔴 RONDA 2 (punto 4) — «no hay problema», «no tenemos drama», «no hay apuro» o «no hay inconveniente» NO anulan lo confirmado; «no hay más», «no
     * tenemos ese» y «sin stock» sí.
     *
     * @group whatsapp
     * @test
     */
    public function test_r2_la_negacion_con_problema_no_anula()
    {
        foreach (['no hay problema', 'no tenemos drama', 'no hay apuro', 'no hay ningún inconveniente'] as $frase) {
            $chat = $this->chat_con_oferta($this->texto_de_la_oferta_real(), [$this->bulon_3_y_medio, $this->bulon_3]);
            $this->persona($chat, 'tenemos', 280);
            $this->persona($chat, $frase . ', te lo mando', 270);
            $this->ultimo_del_cliente($chat);

            $this->correr_job($chat);
            $this->assertStringContainsString(self::ETIQUETA_CONFIRMADO, $this->texto_del_payload(), '«' . $frase . '» no anula.');
        }

        foreach (['no hay más', 'no tenemos ese', 'sin stock'] as $frase) {
            $chat = $this->chat_con_oferta($this->texto_de_la_oferta_real(), [$this->bulon_3_y_medio, $this->bulon_3]);
            $this->persona($chat, 'tenemos', 280);
            $this->persona($chat, $frase, 270);
            $this->ultimo_del_cliente($chat);

            $this->correr_job($chat);
            $this->verificar_que_sigue_agotado('«' . $frase . '» anula');
        }
    }
}
