<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\GenerateWhatsappAiReplyJob;
use App\Models\User;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\WhatsappAgentScheduler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261209, unidad 63 (J5 y J8) — la regla de envío con montos viaja al modelo y el bloque se pega UNA vez por chat.
 *
 * 🔴 EL CASO REAL (Truvari, 08/12, chat 77): la regla del dueño dice «el envío cuesta $7.000 … desde $80.000 sin cargo», pero el modelo
 * nunca la veía (la ENMIENDA 2 de la misión 20261128-envio la dejó fuera del prompt) y el filtro `CotizacionEnvioGuardHelper` borraba
 * toda oración con un importe de envío. El cliente preguntaba «¿cuánto sale el envío?» y recibía «lo confirma el equipo» más el bloque
 * entero de la regla, que además salió CUATRO veces en el mismo chat: el dueño editó la regla entre mensajes y la comparación
 * «¿ya salió?» era por el bloque literal con la regla de hoy, sólo entre los últimos 10 salientes.
 *
 * Contrato (CA11, CA12 del PLAN):
 *  - con una regla de envío que trae importes, el prompt suma AL FINAL (el prompt de develop sigue siendo prefijo) una capa con la
 *    regla y la consigna de decir el monto con su condición; con flag prendido y apagado;
 *  - el filtro rescata una oración si TODOS sus importes están literalmente en la regla y no es un total ni una suma; el resto se
 *    deriva como hoy («Total con envío $25.000», un «$9.000» que la regla no dice);
 *  - «ya salió» = algún saliente del CHAT (no sólo los últimos 20 mensajes) lleva el encabezado «Nuestra regla de envío:» o «Nuestra
 *    regla de venta:», aunque la regla se haya editado después.
 *
 * Nada sale a la red: el modelo es un Http::fake. PHP 7.4.
 */
class Test63_Regla_de_envio_con_montos_y_una_vez_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    /** Frase fija que el filtro agrega cuando deriva. */
    const FRASE = 'El costo de envío y el total final los confirma el equipo en breve.';

    /** Regla de Truvari (la de los tests 45 y 46). */
    const REGLA = "Envío sin cargo en Córdoba capital con compras desde \$80.000.\nEn Córdoba capital, para compras de menos de \$80.000, el envío cuesta \$7.000.\nA La Calera, Villa Allende y Carlos Paz se suma el peaje.";

    /** Regla de venta del caso. */
    const REGLA_DE_VENTA = 'Vendemos por caja de 6 botellas; compra mínima de una caja.';

    /** @var User */
    protected $comercio;

    /** @var WhatsappBotConfig */
    protected $config;

    /** @var string Lo que contesta el modelo. */
    protected $texto_de_la_ia = 'Claro.';

    /** @var array Los cuerpos que salieron hacia el modelo (el último es el del turno). */
    protected $payloads = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba']);
        config(['services.openai.api_key' => null]);
        config(['broadcasting.default' => 'null']);

        $this->comercio = User::create([
            'name'         => 'Comercio whatsapp 63',
            'company_name' => 'Ferreteria 63',
            'email'        => 'whatsapp-63-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->config = WhatsappBotConfig::create([
            'user_id'                  => $this->comercio->id,
            'kapso_api_key'            => 'kapso-63',
            'phone_number_id'          => '5491100000063',
            'webhook_secret'           => 'secreto-63',
            'is_active'                => true,
            'ai_enabled_default'       => true,
            'ai_confirm_delay_seconds' => 120,
            'derivar_cotizacion_envio' => false,
        ]);

        $this->otorgar_agentes_ia($this->comercio);

        Queue::fake();
        Event::fake();

        Http::fake([
            'api.openai.com/*'    => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0]]]], 200),
            'api.deepseek.com/*' => function ($request) {
                $this->payloads[] = $request->data();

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
     * Carga la regla de envío (null = sin regla) y el flag del filtro.
     *
     * @param  string|null  $regla
     * @param  bool  $flag
     * @return void
     */
    protected function cargar_regla($regla, $flag = false)
    {
        $this->config->shipping_rule            = $regla;
        $this->config->derivar_cotizacion_envio = $flag;
        $this->config->save();
    }

    /**
     * Chat nuevo con mensajes entrantes sin responder.
     *
     * @param  array<int, string>  $textos
     * @return WhatsappChat
     */
    protected function chat_con($textos)
    {
        $chat = WhatsappChat::create([
            'user_id'         => $this->comercio->id,
            'phone'           => '549341' . random_int(1000000, 9999999),
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        foreach ($textos as $texto) {
            $this->mensaje($chat, 'in', $texto);
        }

        return $chat;
    }

    /**
     * Agrega un mensaje al chat (los salientes son de la IA) y bumpea el token de debounce.
     *
     * @param  WhatsappChat  $chat
     * @param  string  $direccion
     * @param  string  $texto
     * @return void
     */
    protected function mensaje(WhatsappChat $chat, $direccion, $texto)
    {
        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => $direccion,
            'source'           => $direccion === 'in' ? 'cliente' : 'ia',
            'body'             => $texto,
        ]);

        (new WhatsappAgentScheduler())->cancel((int) $chat->id);
    }

    /**
     * Corre el job y devuelve la respuesta guardada (la saliente más nueva).
     *
     * @param  WhatsappChat  $chat
     * @return WhatsappChatMessage
     */
    protected function correr_job(WhatsappChat $chat)
    {
        $token = (int) $chat->fresh()->ai_schedule_token;
        (new GenerateWhatsappAiReplyJob((int) $chat->id, $token))->handle(app(WhatsappAgentScheduler::class));

        $mensaje = WhatsappChatMessage::where('whatsapp_chat_id', $chat->id)->where('direction', 'out')->orderBy('id', 'DESC')->first();

        $this->assertNotNull($mensaje, 'El job tenía que dejar una respuesta.');

        return $mensaje;
    }

    /**
     * El `system` del último pedido al modelo.
     *
     * @return string
     */
    protected function ultimo_system()
    {
        return (string) $this->payloads[count($this->payloads) - 1]['system'];
    }

    /**
     * Cuerpo de la respuesta del modelo con un turno nuevo (limpia el estado de «esperando confirmación» del anterior).
     *
     * @param  string  $texto_del_modelo
     * @return WhatsappChatMessage
     */
    protected function responder_con($texto_del_modelo)
    {
        WhatsappChatMessage::query()->update(['ai_status' => null]);

        $this->texto_de_la_ia = $texto_del_modelo;

        return $this->correr_job($this->chat_con(['¿Cuánto sale el envío a Córdoba capital?']));
    }

    /**
     * 🔴 CA11 (prompt): con la regla de envío con importes, con el flag apagado y prendido, el prompt de develop (el del mismo negocio
     * con una regla SIN importes, que no suma capa) es prefijo y lo que sigue es la capa nueva: la regla literal y la consigna de decir
     * el monto con su condición. La capa no puede llevar el texto «Regla de envío del negocio» (lo niegan los tests 45 y 46). Hoy la
     * regla no viaja y los dos prompts son idénticos.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca11_la_regla_con_importes_viaja_en_una_capa_al_final_del_prompt()
    {
        foreach ([false, true] as $flag) {

            $caso = 'flag ' . ($flag ? 'prendido' : 'apagado');

            // El prompt de develop para este negocio: una regla sin importes no suma ninguna capa.
            WhatsappChatMessage::query()->update(['ai_status' => null]);
            $this->cargar_regla('Hacemos envíos a todo el país; el costo lo coordinamos por mensaje.', $flag);
            $this->correr_job($this->chat_con(['Hola']));
            $de_develop = $this->ultimo_system();

            WhatsappChatMessage::query()->update(['ai_status' => null]);
            $this->cargar_regla(self::REGLA, $flag);
            $this->correr_job($this->chat_con(['Hola']));
            $con_importes = $this->ultimo_system();

            $this->assertSame(0, strpos($con_importes, $de_develop), $caso . ': el prompt de develop sigue siendo prefijo.');

            $capa = substr($con_importes, strlen($de_develop));

            $this->assertNotFalse(strpos($capa, 'Córdoba capital'), $caso . ': la capa trae la regla. Capa: «' . $capa . '»');
            $this->assertNotFalse(strpos($capa, '$7.000'), $caso . ': y sus importes.');
            $this->assertNotFalse(strpos($capa, 'monto y la condición'), $caso . ': la consigna pide decir el monto con su condición. Capa: «' . $capa . '»');
            $this->assertNotFalse(strpos($capa, 'No sumes totales con envío'), $caso . ': y no sumar totales.');
            $this->assertNotFalse(strpos($capa, '[CONSULTA:cotizar envío y total]'), $caso . ': y lo que la regla no dice se consulta.');
            $this->assertFalse(strpos($con_importes, 'Regla de envío del negocio'), $caso . ': la capa no puede llevar el texto de los tests 45 y 46.');
        }
    }

    /**
     * 🔴 CA11 (filtro): con la regla cargada, flag apagado y prendido, el modelo dice «El envío le sale $7.000 porque el pedido no
     * supera los $80.000. En La Calera se suma el peaje vigente, que se lo confirmamos.» → la primera oración llega intacta; un total
     * con envío y un importe que la regla no dice se derivan como hoy (frase fija y seguimiento `consulta`). Hoy el filtro borra la
     * primera oración.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca11_el_monto_que_la_regla_dice_llega_y_lo_demas_se_deriva()
    {
        foreach ([false, true] as $flag) {

            $caso = 'flag ' . ($flag ? 'prendido' : 'apagado');

            $this->cargar_regla(self::REGLA, $flag);

            $mensaje = $this->responder_con('El envío le sale $7.000 porque el pedido no supera los $80.000. En La Calera se suma el peaje vigente, que se lo confirmamos.');

            $this->assertNotFalse(
                strpos((string) $mensaje->body, 'El envío le sale $7.000 porque el pedido no supera los $80.000.'),
                $caso . ': la primera oración, con importes de la regla, llega intacta. Salió: «' . $mensaje->body . '»'
            );

            // Un total con envío (aritmética que la regla no dice) se sigue derivando.
            $total = $this->responder_con('Total con envío $25.000.');

            $this->assertSame(0, strpos((string) $total->body, self::FRASE), $caso . ': un total con envío se deriva. Salió: «' . $total->body . '»');
            $this->assertSame('consulta', $total->ai_follow_up, $caso);

            // Un importe que la regla NO dice se deriva.
            $ajeno = $this->responder_con('El envío le sale $9.000.');

            $this->assertSame(0, strpos((string) $ajeno->body, self::FRASE), $caso . ': un importe que la regla no dice se deriva. Salió: «' . $ajeno->body . '»');
            $this->assertSame('consulta', $ajeno->ai_follow_up, $caso);
        }
    }

    /**
     * 🔴 CA11 (gratuidad): «sin cargo porque supera $80.000» es literal de la regla (que tiene gratuidad desde $80.000) y llega intacto.
     * Hoy el filtro lo deriva.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca11_la_gratuidad_que_la_regla_dice_llega_intacta()
    {
        $this->cargar_regla(self::REGLA, false);

        $mensaje = $this->responder_con('En Córdoba capital el envío es sin cargo porque tu compra supera los $80.000.');

        $this->assertNotFalse(
            strpos((string) $mensaje->body, 'el envío es sin cargo porque tu compra supera los $80.000.'),
            'La gratuidad de la regla llega intacta. Salió: «' . $mensaje->body . '»'
        );
    }

    /**
     * Deja en el chat un saliente viejo con el bloque dado y 12 intercambios después (24 mensajes: el bloque queda fuera de los
     * últimos 20 del historial y de los últimos 10 salientes), más el entrante nuevo sin responder.
     *
     * @param  string  $bloque_viejo
     * @return WhatsappChat
     */
    protected function chat_donde_el_bloque_salio_hace_mucho($bloque_viejo)
    {
        $chat = $this->chat_con(['¿Hacen envíos?']);

        $this->mensaje($chat, 'out', 'Te paso la información.' . "\n\n" . $bloque_viejo);

        for ($i = 1; $i <= 12; $i++) {
            $this->mensaje($chat, 'in', 'Consulta número ' . $i . ' sobre otra cosa');
            $this->mensaje($chat, 'out', 'Respuesta número ' . $i . ' sobre otra cosa.');
        }

        $this->mensaje($chat, 'in', 'Che, ¿y el envío a Carlos Paz cómo es?');

        return $chat;
    }

    /**
     * 🔴 CA12 (envío): el bloque «Nuestra regla de envío:» salió hace 25 mensajes con un texto que el dueño después EDITÓ (el de hoy es
     * otro) → la respuesta nueva con `[CONSULTA:cotizar envío y total]` NO lleva el bloque otra vez. Hoy lo pega (la comparación es
     * por el bloque literal de hoy y sólo entre los últimos 10 salientes).
     *
     * @group whatsapp
     * @test
     */
    public function test_ca12_el_bloque_de_envio_no_se_repite_aunque_la_regla_se_haya_editado()
    {
        $this->cargar_regla(self::REGLA, false);

        $chat = $this->chat_donde_el_bloque_salio_hace_mucho("Nuestra regla de envío:\nEnvío a toda la ciudad, consultar costo (texto viejo del dueño).");

        $this->texto_de_la_ia = "Es lo que te pasé antes.\n[CONSULTA:cotizar envío y total]";

        $mensaje = $this->correr_job($chat);

        $this->assertSame(0, substr_count((string) $mensaje->body, 'Nuestra regla de envío:'), 'El bloque ya salió en este chat: no se repite. Salió: «' . $mensaje->body . '»');
        $this->assertSame('Es lo que te pasé antes.', $mensaje->body);
    }

    /**
     * 🔴 CA12 (venta): lo mismo para «Nuestra regla de venta:» con `[CONSULTA:regla de venta]` y el cuerpo no vacío. Hoy lo repite.
     *
     * @group whatsapp
     * @test
     */
    public function test_ca12_el_bloque_de_venta_no_se_repite_aunque_la_regla_se_haya_editado()
    {
        WhatsappBotConfig::where('id', $this->config->id)->update(['sales_rule' => self::REGLA_DE_VENTA]);

        $chat = $this->chat_donde_el_bloque_salio_hace_mucho("Nuestra regla de venta:\nVendemos por unidad (texto viejo del dueño).");

        $this->texto_de_la_ia = "Eso ya te lo pasé.\n[CONSULTA:regla de venta]";

        $mensaje = $this->correr_job($chat);

        $this->assertSame(0, substr_count((string) $mensaje->body, 'Nuestra regla de venta:'), 'El bloque ya salió en este chat: no se repite. Salió: «' . $mensaje->body . '»');
        $this->assertSame('Eso ya te lo pasé.', $mensaje->body);
    }
}
