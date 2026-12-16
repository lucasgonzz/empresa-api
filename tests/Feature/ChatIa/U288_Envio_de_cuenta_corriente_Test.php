<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\CurrentAcountController;
use App\Http\Controllers\Helpers\asistente_ia\ConfianzaDelAgenteIaHelper;
use App\Http\Controllers\Helpers\PdfLinkHelper;
use App\Mail\ComercioCityMail;
use App\Models\AiMessageAction;
use App\Models\Budget;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\User;
use App\Models\WhatsappChatMessage;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\PdfColumnOptionSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261216 — T4 / S8: mandarle al cliente su CUENTA CORRIENTE.
 *
 * EL CASO REAL (Ferre Total, conversación 188, mensajes 1200-1201): «como le envio a un cliente el detalle de la cuenta corriente».
 * El asistente contestó que no tenía herramienta: sólo mandaba ventas, presupuestos y recibos. El PDF de la cuenta corriente existe (el
 * recordatorio de cobro ya lo manda). `proponer_envio_de_comprobante` suma el tipo `cuenta_corriente`, con `cliente` y `moneda`.
 *
 * Lo que fijan estos tests (CA16 y CA17):
 *  - la tarjeta dice a quién, el saldo EN SU MONEDA, por dónde y el link (los últimos 60 movimientos); nada sale antes del sí, tampoco en
 *    modo «directo», y al confirmar sale UNA vez por canal;
 *  - el link abre el PDF de ESA cuenta sin sesión y da 404 con otra cuenta o sin token;
 *  - con cuenta en pesos y en dólares sin decir cuál es `faltan`; en dólares el saldo dice «US$» y el link es el de la cuenta en dólares;
 *  - un cliente de otro comercio no se encuentra, dos clientes parecidos (o uno sólo parecido) son `faltan`, una cuenta sin movimientos es un
 *    error sin link, y la cuenta de un PROVEEDOR con el mismo id de cliente nunca se mezcla;
 *  - con la ventana abierta sale como documento de cuenta corriente (no como «recibo»), y por mail con su propio asunto;
 *  - venta, presupuesto y recibo siguen igual (control).
 *
 * 🔴 Nada sale a Kapso (envío simulado + Http::fake) ni a SMTP (Mail::fake). PHP 7.4.
 *
 * @group chat-ia
 */
class U288_Envio_de_cuenta_corriente_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio(['agente_confianza' => ConfianzaDelAgenteIaHelper::DIRECTO]);

        Http::fake(['*' => Http::response([], 200)]);
        Mail::fake();

        $this->seed(PdfColumnOptionSeeder::class);
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Le deja al cliente una cuenta corriente en la moneda pedida con su saldo (positivo = debe) y, si se quiere, un movimiento.
     *
     * @param  Client  $client
     * @param  int  $moneda_id  1 pesos, 2 dólares.
     * @param  float  $saldo
     * @param  bool  $con_movimientos
     * @return CreditAccount
     */
    protected function cuenta_de(Client $client, $moneda_id, $saldo, $con_movimientos = true)
    {
        $cuenta = CreditAccount::where('model_name', 'client')->where('model_id', $client->id)->where('moneda_id', $moneda_id)->first();

        if (is_null($cuenta)) {

            $cuenta = CreditAccount::create([
                'user_id'    => $client->user_id,
                'model_name' => 'client',
                'model_id'   => $client->id,
                'moneda_id'  => $moneda_id,
                'saldo'      => $saldo,
            ]);

        } else {

            $cuenta->saldo = $saldo;
            $cuenta->save();
        }

        if ($con_movimientos && !CurrentAcount::where('credit_account_id', $cuenta->id)->where('status', 'sin_pagar')->exists()) {

            CurrentAcount::create([
                'user_id'           => $client->user_id,
                'client_id'         => $client->id,
                'credit_account_id' => $cuenta->id,
                'moneda_id'         => $moneda_id,
                'debe'              => $saldo,
                'haber'             => 0,
                'saldo'             => $saldo,
                'status'            => 'sin_pagar',
            ]);
        }

        return $cuenta;
    }

    /**
     * El cliente del caso con su cuenta en pesos (la que arma el fixture) y el saldo que se pide.
     *
     * @param  float  $saldo
     * @return array{0: Client, 1: CreditAccount}
     */
    protected function luis($saldo = 12500.50)
    {
        $luis = $this->cliente('Luis Diaz', '5493444005566', 'luis@test.local');

        return [$luis, $this->cuenta_de($luis, 1, $saldo)];
    }

    /**
     * Propone el envío de la cuenta corriente como lo haría el modelo.
     *
     * @param  array  $input  Lo que se suma a tipo = cuenta_corriente.
     * @return array{0: array, 1: \App\Models\AiConversation, 2: \App\Models\AiMessage}  La respuesta, la conversación y el assistant.
     */
    protected function proponer_cuenta(array $input)
    {
        list($conversation, $assistant) = $this->vuelta('mandale la cuenta corriente a Luis');

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_envio_de_comprobante', array_merge(['tipo' => 'cuenta_corriente'], $input));

        return [$respuesta, $conversation, $assistant];
    }

    /**
     * Cuántos WhatsApp salientes tiene el negocio.
     *
     * @return int
     */
    protected function whatsapp_salientes()
    {
        return WhatsappChatMessage::where('direction', 'out')->whereIn('whatsapp_chat_id', function ($q) {
            $q->select('id')->from('whatsapp_chats')->where('user_id', $this->dueno->id);
        })->count();
    }

    /**
     * Los renglones de una tarjeta como un solo texto, para buscar adentro.
     *
     * @param  int  $tarjeta_id
     * @return string
     */
    protected function renglones_de($tarjeta_id)
    {
        $tarjeta = AiMessageAction::find($tarjeta_id);

        return json_encode([$tarjeta->presentacion['titulo'], $tarjeta->presentacion['renglones'], $tarjeta->presentacion['aviso'] ?? null], JSON_UNESCAPED_UNICODE);
    }

    // =====================================================================
    // CA16 — la cuenta sale sólo con el sí y es la del cliente
    // =====================================================================

    /**
     * 🔴 CA16 (a): la tarjeta de la cuenta corriente dice el cliente, el saldo en su moneda, el destino y el link (60 movimientos); nada
     * sale antes del sí, tampoco en modo «directo»; al confirmar sale UNA sola vez por WhatsApp y por mail, y una segunda confirmación no
     * repite nada.
     *
     * @test
     */
    public function la_cuenta_sale_solo_con_el_si_y_es_la_del_cliente()
    {
        list($luis, $cuenta) = $this->luis(12500.50);

        list($respuesta, $conversation, $assistant) = $this->proponer_cuenta(['cliente' => 'Luis Diaz']);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame(AiMessageAction::TIPO_ENVIO_COMPROBANTE, $respuesta['tipo']);
        $this->assertArrayNotHasKey('estado', $respuesta, 'Se ejecutó sola en directo.');

        $tarjeta = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tarjeta->estado_guardado());
        $this->assertStringContainsString('la cuenta corriente', $tarjeta->presentacion['titulo']);
        $this->assertStringContainsString('Luis Diaz', $tarjeta->presentacion['titulo']);

        $texto = $this->renglones_de($respuesta['tarjeta_id']);

        $this->assertStringContainsString('12.500,50', $texto, 'El saldo, en la tarjeta.');
        $this->assertStringContainsString('5493444005566', $texto, 'El teléfono.');
        $this->assertStringContainsString('luis@test.local', $texto, 'El mail.');
        $this->assertStringContainsString('los últimos 60 movimientos', $texto, 'Dice qué trae el PDF: no es la cuenta entera.');

        $link = (string) $tarjeta->datos['pdf_url'];

        $this->assertStringContainsString('/current-acount/pdf/' . $cuenta->id . '/60/simple', $link);
        $this->assertTrue(PdfLinkHelper::token_valido('credit_account', $cuenta->id, $this->token_de($link)), 'El link lleva un token de ESA cuenta.');

        // Nada salió antes del sí.
        $this->assertSame(0, $this->whatsapp_salientes());
        Mail::assertNothingQueued();
        Http::assertNothingSent();

        $confirmada = $this->confirmar_en_la_vuelta_siguiente($conversation, $assistant, $respuesta['tarjeta_id']);

        $this->assertSame('confirmada', $confirmada['estado'], json_encode($confirmada, JSON_UNESCAPED_UNICODE));
        $this->assertCount(2, $confirmada['detalle']['enviados'], json_encode($confirmada, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $this->whatsapp_salientes());

        $mensaje = WhatsappChatMessage::where('direction', 'out')->orderBy('id', 'DESC')->first();

        $this->assertStringContainsString('cuenta corriente', (string) $mensaje->body);
        $this->assertStringContainsString('/current-acount/pdf/' . $cuenta->id . '/60/simple', (string) $mensaje->body);
        $this->assertStringNotContainsString('recibo', mb_strtolower((string) $mensaje->body), 'No es un recibo.');

        Mail::assertQueued(ComercioCityMail::class, function ($mail) {
            return $mail->hasTo('luis@test.local')
                && $mail->payload->subject === 'Te enviamos tu cuenta corriente'
                && strpos(json_encode($mail->payload->links), 'current-acount') !== false
                && strpos(json_encode($mail->payload->detail_lines, JSON_UNESCAPED_UNICODE), '12.500,50') !== false;
        });
        Mail::assertQueued(ComercioCityMail::class, 1);

        // Un segundo «sí» a la misma tarjeta no manda nada más.
        HerramientasDeCarga::ejecutar('confirmar_carga_pendiente', ['tarjeta_id' => $respuesta['tarjeta_id']], $conversation, $assistant);

        $this->assertSame(1, $this->whatsapp_salientes());
        Mail::assertQueued(ComercioCityMail::class, 1);
    }

    /**
     * El token `t` de un link.
     *
     * @param  string  $link
     * @return string
     */
    protected function token_de($link)
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

        return isset($query['t']) ? (string) $query['t'] : '';
    }

    /**
     * CA16 (b): el link abre el PDF de ESA cuenta sin sesión; con el token de otra cuenta del mismo negocio, o sin token, da 404.
     *
     * @test
     */
    public function el_link_abre_la_cuenta_del_cliente_y_ninguna_otra()
    {
        // El PDF real termina en exit() y mataría el proceso del test: se contesta un texto fijo detrás de la ruta y el middleware reales.
        $this->app->instance(CurrentAcountController::class, new class extends CurrentAcountController {
            function pdfFromModel($current_acount_id, $cantidad_movimientos = 0, $type = 'simple') { return response('CUENTA-SERVIDA', 200); }
        });

        list($luis, $cuenta) = $this->luis();

        $ana = $this->cliente('Ana Gomez', '5493444007788', 'ana@test.local');
        $cuenta_de_ana = $this->cuenta_de($ana, 1, 800);

        list($respuesta) = $this->proponer_cuenta(['cliente' => 'Luis Diaz']);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $link = (string) AiMessageAction::find($respuesta['tarjeta_id'])->datos['pdf_url'];

        $ruta = parse_url($link, PHP_URL_PATH);
        $query = parse_url($link, PHP_URL_QUERY);

        $this->app['auth']->forgetGuards();

        $this->get($ruta . '?' . $query)->assertStatus(200)->assertSee('CUENTA-SERVIDA');

        $this->get($ruta)->assertStatus(404);

        $otra = str_replace('/pdf/' . $cuenta->id . '/60/', '/pdf/' . $cuenta_de_ana->id . '/60/', $ruta);

        $this->assertNotSame($ruta, $otra);

        $this->get($otra . '?' . $query)->assertStatus(404);
    }

    /**
     * CA16 (c): con la ventana de 24 h abierta sale como DOCUMENTO de cuenta corriente (el epígrafe lo dice) y no como un recibo.
     *
     * @test
     */
    public function con_la_ventana_abierta_sale_como_cuenta_corriente_y_no_como_recibo()
    {
        list($luis, $cuenta) = $this->luis();

        $this->chat_abierto($luis);

        list($respuesta, $conversation, $assistant) = $this->proponer_cuenta(['cliente' => 'Luis Diaz', 'canales' => ['whatsapp']]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $confirmada = $this->confirmar_en_la_vuelta_siguiente($conversation, $assistant, $respuesta['tarjeta_id']);

        $this->assertSame('confirmada', $confirmada['estado'], json_encode($confirmada, JSON_UNESCAPED_UNICODE));

        $mensaje = WhatsappChatMessage::where('direction', 'out')->orderBy('id', 'DESC')->first();

        $this->assertNotNull($mensaje);
        $this->assertStringContainsString('Cuenta corriente', (string) $mensaje->body);
        $this->assertStringNotContainsString('Recibo', (string) $mensaje->body);
        $this->assertStringContainsString('/current-acount/pdf/' . $cuenta->id . '/60/simple', (string) $mensaje->media_url);
    }

    // =====================================================================
    // CA17 — moneda, cliente y cuenta vacía
    // =====================================================================

    /**
     * 🔴 CA17 (a): con movimientos en pesos y en dólares y sin decir cuál → `faltan`, sin tarjeta; en dólares el saldo dice US$ y el link es
     * el de la cuenta en dólares (nunca la de pesos); en pesos, la de pesos. Los saldos no se suman.
     *
     * @test
     */
    public function moneda_cliente_y_cuenta_vacia()
    {
        list($luis, $cuenta_pesos) = $this->luis(12500.50);

        $cuenta_dolares = $this->cuenta_de($luis, 2, 100);

        list($sin_moneda, $conversation) = $this->proponer_cuenta(['cliente' => 'Luis Diaz']);

        $this->assertFalse(!empty($sin_moneda['ok']), json_encode($sin_moneda, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($sin_moneda['faltan']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Sin la moneda no hay tarjeta.');

        $opciones = mb_strtolower(json_encode($sin_moneda, JSON_UNESCAPED_UNICODE));

        $this->assertStringContainsString('pesos', $opciones);
        $this->assertStringContainsString('dólares', $opciones);

        list($en_dolares, $conversation_dolares, $assistant_dolares) = $this->proponer_cuenta(['cliente' => 'Luis Diaz', 'moneda' => 'dolares']);

        $this->assertTrue(!empty($en_dolares['ok']), json_encode($en_dolares, JSON_UNESCAPED_UNICODE));

        $texto = $this->renglones_de($en_dolares['tarjeta_id']);

        $this->assertStringContainsString('US$ 100,00', $texto, 'El saldo en dólares lleva su símbolo.');
        $this->assertStringContainsString('dólares', $texto);
        $this->assertStringNotContainsString('12.500,50', $texto, 'Los pesos no se mezclan.');
        $this->assertStringContainsString('/current-acount/pdf/' . $cuenta_dolares->id . '/60/simple', (string) AiMessageAction::find($en_dolares['tarjeta_id'])->datos['pdf_url']);
        $this->assertStringNotContainsString('/current-acount/pdf/' . $cuenta_pesos->id . '/', (string) AiMessageAction::find($en_dolares['tarjeta_id'])->datos['pdf_url']);

        list($en_pesos) = $this->proponer_cuenta(['cliente' => 'Luis Diaz', 'moneda' => 'pesos']);

        $this->assertTrue(!empty($en_pesos['ok']), json_encode($en_pesos, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('12.500,50', $this->renglones_de($en_pesos['tarjeta_id']));
        $this->assertStringNotContainsString('US$', $this->renglones_de($en_pesos['tarjeta_id']));

        // Por mail el saldo también lleva su símbolo.
        $confirmada = $this->confirmar_en_la_vuelta_siguiente($conversation_dolares, $assistant_dolares, $en_dolares['tarjeta_id']);

        $this->assertSame('confirmada', $confirmada['estado'], json_encode($confirmada, JSON_UNESCAPED_UNICODE));

        Mail::assertQueued(ComercioCityMail::class, function ($mail) {
            return strpos(json_encode($mail->payload->detail_lines, JSON_UNESCAPED_UNICODE), 'US$ 100,00') !== false;
        });
    }

    /**
     * CA17 (b): con una sola cuenta con movimientos va esa, sin preguntar la moneda; si se pide una moneda que el cliente no tiene, error que
     * dice cuál tiene.
     *
     * @test
     */
    public function con_una_sola_cuenta_no_pregunta_y_una_moneda_que_no_tiene_se_dice()
    {
        list($luis, $cuenta) = $this->luis(300);

        list($sola) = $this->proponer_cuenta(['cliente' => 'Luis Diaz']);

        $this->assertTrue(!empty($sola['ok']), json_encode($sola, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('/current-acount/pdf/' . $cuenta->id . '/60/simple', (string) AiMessageAction::find($sola['tarjeta_id'])->datos['pdf_url']);

        list($sin_dolares, $conversation) = $this->proponer_cuenta(['cliente' => 'Luis Diaz', 'moneda' => 'dolares']);

        $this->assertFalse(!empty($sin_dolares['ok']), json_encode($sin_dolares, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('dólares', (string) $sin_dolares['error']);
        $this->assertStringContainsString('pesos', (string) $sin_dolares['error'], 'Dice en qué moneda sí tiene.');
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
    }

    /**
     * CA17 (c): un cliente de OTRO comercio no se encuentra (por nombre ni por id); dos clientes parecidos o uno sólo parecido son `faltan`;
     * y sin cliente, también.
     *
     * @test
     */
    public function el_cliente_ajeno_o_dudoso_no_se_elige_solo()
    {
        $this->luis();

        $otro = User::create([
            'name'     => 'ZZE Otro negocio u288',
            'email'    => 'zze-otro-u288-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $ajeno = $this->cliente('Cliente Ajeno Cuenta', '5493444009999', 'ajeno@test.local', $otro->id);
        $this->cuenta_de($ajeno, 1, 777);

        foreach (['Cliente Ajeno Cuenta', (int) $ajeno->id] as $dicho) {

            list($respuesta, $conversation) = $this->proponer_cuenta(['cliente' => $dicho]);

            $this->assertFalse(!empty($respuesta['ok']), 'Un cliente de otro comercio no existe: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
            $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
            $this->assertStringNotContainsString('777', json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        }

        // Dos clientes que contienen lo que dijo la persona.
        $hijo = $this->cliente('Luis Diaz Hijo', '5493444001111', 'hijo@test.local');
        $this->cuenta_de($hijo, 1, 50);

        list($dos, $conversation_dos) = $this->proponer_cuenta(['cliente' => 'Luis']);

        $this->assertFalse(!empty($dos['ok']), json_encode($dos, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($dos['faltan']);
        $this->assertStringContainsString('Luis Diaz Hijo', json_encode($dos, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation_dos->id)->count());

        // Uno sólo parecido (mal dictado): se pregunta, no se manda.
        list($parecido, $conversation_parecido) = $this->proponer_cuenta(['cliente' => 'Luiz Dias']);

        $this->assertFalse(!empty($parecido['ok']), json_encode($parecido, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation_parecido->id)->count());

        // Sin cliente.
        list($sin_cliente) = $this->proponer_cuenta([]);

        $this->assertFalse(!empty($sin_cliente['ok']), json_encode($sin_cliente, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($sin_cliente['faltan']);
    }

    /**
     * CA17 (d): una cuenta sin movimientos (o un cliente sin cuenta) es un error claro y SIN link: el PDF daría 500.
     *
     * @test
     */
    public function una_cuenta_sin_movimientos_es_un_error_sin_link()
    {
        $vacio = $this->cliente('Cliente Sin Movimientos', '5493444002222', 'vacio@test.local');

        CurrentAcount::where('client_id', $vacio->id)->delete();

        $sin_cuenta = Client::create(['name' => 'Cliente Sin Cuenta', 'user_id' => $this->dueno->id, 'phone' => '5493444003333', 'email' => 'sincuenta@test.local']);

        foreach (['Cliente Sin Movimientos', 'Cliente Sin Cuenta'] as $nombre) {

            list($respuesta, $conversation) = $this->proponer_cuenta(['cliente' => $nombre]);

            $this->assertFalse(!empty($respuesta['ok']), $nombre . ': ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
            $this->assertStringContainsString('movimientos', (string) $respuesta['error']);
            $this->assertStringNotContainsString('current-acount', json_encode($respuesta, JSON_UNESCAPED_UNICODE), 'Sin link.');
            $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
        }

        $this->assertNotNull($sin_cuenta);
    }

    /**
     * CA17 (e): la cuenta corriente de un PROVEEDOR con el mismo id que el cliente nunca se mezcla: es otra `model_name`.
     *
     * @test
     */
    public function la_cuenta_de_un_proveedor_con_el_mismo_id_no_se_mezcla()
    {
        list($luis, $cuenta_pesos) = $this->luis(300);

        $de_proveedor = CreditAccount::create([
            'user_id'    => $this->dueno->id,
            'model_name' => 'provider',
            'model_id'   => $luis->id,
            'moneda_id'  => 2,
            'saldo'      => 999,
        ]);

        CurrentAcount::create([
            'user_id'           => $this->dueno->id,
            'provider_id'       => $luis->id,
            'credit_account_id' => $de_proveedor->id,
            'moneda_id'         => 2,
            'debe'              => 0,
            'haber'             => 999,
            'saldo'             => 999,
            'status'            => 'sin_pagar',
        ]);

        // Sin moneda: la única cuenta del CLIENTE es la de pesos (no hay nada que preguntar).
        list($sola) = $this->proponer_cuenta(['cliente' => 'Luis Diaz']);

        $this->assertTrue(!empty($sola['ok']), json_encode($sola, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('/current-acount/pdf/' . $cuenta_pesos->id . '/60/simple', (string) AiMessageAction::find($sola['tarjeta_id'])->datos['pdf_url']);
        $this->assertStringNotContainsString('999', $this->renglones_de($sola['tarjeta_id']));

        // En dólares: el cliente no tiene; la del proveedor no vale.
        list($dolares) = $this->proponer_cuenta(['cliente' => 'Luis Diaz', 'moneda' => 'dolares']);

        $this->assertFalse(!empty($dolares['ok']), json_encode($dolares, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('999', json_encode($dolares, JSON_UNESCAPED_UNICODE));
    }

    // =====================================================================
    // Permisos, herramienta y prompt
    // =====================================================================

    /**
     * Un empleado sin el permiso de los clientes (el del recibo) no manda cuentas corrientes.
     *
     * @test
     */
    public function un_empleado_sin_permiso_no_manda_la_cuenta()
    {
        $empleado = User::create([
            'name'     => 'ZZE Empleado u288',
            'email'    => 'zze-empleado-u288-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id,
        ]);

        $this->luis();

        list($conversation, $assistant) = $this->vuelta('mandale la cuenta a Luis');

        $conversation->auth_user_id = $empleado->id;
        $conversation->save();

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_envio_de_comprobante', ['tipo' => 'cuenta_corriente', 'cliente' => 'Luis Diaz']);

        $this->assertFalse(!empty($respuesta['ok']));
        $this->assertStringContainsString('No tenés permiso para ver las cuentas corrientes', (string) $respuesta['error']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
    }

    /**
     * La herramienta declara el tipo y sus dos datos nuevos, y el prompt le dice al modelo que la cuenta corriente se manda con ella.
     *
     * @test
     */
    public function la_herramienta_y_el_prompt_conocen_la_cuenta_corriente()
    {
        $servicio = new AsistenteIaService();

        $definicion = null;

        foreach (HerramientasDeCarga::definiciones(true) as $herramienta) {
            if ($herramienta['name'] === 'proponer_envio_de_comprobante') {
                $definicion = $herramienta;
            }
        }

        $this->assertNotNull($definicion);
        $this->assertContains('cuenta_corriente', $definicion['input_schema']['properties']['tipo']['enum']);
        $this->assertArrayHasKey('cliente', $definicion['input_schema']['properties']);
        $this->assertArrayHasKey('moneda', $definicion['input_schema']['properties']);

        list($conversation) = $this->vuelta('hola');

        $prompt = $servicio->build_system_prompt($conversation, $this->dueno->fresh(), true, false);

        $this->assertStringContainsString('tipo cuenta_corriente', $prompt, 'El prompt explica cómo se manda una cuenta corriente.');
    }

    // =====================================================================
    // Control: venta, presupuesto y recibo siguen igual
    // =====================================================================

    /**
     * Control (hoy ya pasa): la venta, el presupuesto y el recibo siguen proponiéndose y saliendo por su camino, con su título, su número y su
     * asunto; ninguno se contagia de la cuenta corriente.
     *
     * @test
     */
    public function venta_presupuesto_y_recibo_siguen_igual()
    {
        $marcos = $this->cliente('Marcos Perez', '5493444001122', 'marcos@test.local');

        $presupuesto = Budget::create(['user_id' => $this->dueno->id, 'client_id' => $marcos->id, 'num' => 900004, 'total' => 99813.83, 'moneda_id' => 1]);

        $recibo = CurrentAcount::create([
            'user_id'     => $this->dueno->id,
            'client_id'   => $marcos->id,
            'status'      => 'pago_from_client',
            'num_receipt' => 77,
            'detalle'     => 'Pago N°77',
            'haber'       => 30000,
            'debe'        => 0,
            'saldo'       => 0,
            'moneda_id'   => 1,
        ]);

        list($conversation, $assistant) = $this->vuelta('mandale el presupuesto 900004 y el recibo 77 a Marcos');

        $del_presupuesto = $this->herramienta($conversation, $assistant, 'proponer_envio_de_comprobante', ['tipo' => 'presupuesto', 'numero' => 900004, 'canales' => ['mail']]);

        $this->assertTrue(!empty($del_presupuesto['ok']), json_encode($del_presupuesto, JSON_UNESCAPED_UNICODE));
        $this->assertSame('Mandar el presupuesto N° 900004 a Marcos Perez', AiMessageAction::find($del_presupuesto['tarjeta_id'])->presentacion['titulo']);
        $this->assertStringContainsString('/budget/pdf/' . $presupuesto->id . '/1/0', (string) AiMessageAction::find($del_presupuesto['tarjeta_id'])->datos['pdf_url']);

        list($conversation_2, $assistant_2) = $this->vuelta('mandale el recibo 77 a Marcos');

        $del_recibo = $this->herramienta($conversation_2, $assistant_2, 'proponer_envio_de_comprobante', ['tipo' => 'recibo', 'numero' => 77]);

        $this->assertTrue(!empty($del_recibo['ok']), json_encode($del_recibo, JSON_UNESCAPED_UNICODE));
        $this->assertSame('Mandar el recibo N° 77 a Marcos Perez', AiMessageAction::find($del_recibo['tarjeta_id'])->presentacion['titulo']);
        $this->assertStringContainsString('/current-acount/pdf/' . $recibo->id, (string) AiMessageAction::find($del_recibo['tarjeta_id'])->datos['pdf_url']);
        $this->assertStringNotContainsString('/60/', (string) AiMessageAction::find($del_recibo['tarjeta_id'])->datos['pdf_url'], 'El recibo es UN movimiento, no la cuenta.');
        $this->assertStringContainsString('te mandamos el recibo de tu pago N° 77. Lo ves acá: https://', $this->para_mostrar($del_recibo)['texto_que_sale']);

        $confirmada = $this->confirmar_en_la_vuelta_siguiente($conversation_2, $assistant_2, $del_recibo['tarjeta_id']);

        $this->assertSame('confirmada', $confirmada['estado'], json_encode($confirmada, JSON_UNESCAPED_UNICODE));

        Mail::assertQueued(ComercioCityMail::class, function ($mail) {
            return $mail->hasTo('marcos@test.local') && $mail->payload->subject === 'Te enviamos el recibo de tu pago';
        });
    }
}
