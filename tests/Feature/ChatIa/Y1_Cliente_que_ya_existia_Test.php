<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\ExtencionEmpresa;
use App\Models\IvaCondition;
use App\Models\Provider;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261220, Y1 — el cliente que ya existía y el asistente dio por inexistente.
 *
 * 🔴 EL CASO REAL (Ferre Total, conversación 210, mensajes 1255–1270). El dueño pidió «$500.000 a cuenta
 * corriente de TRASCARTON». El cliente existía («TRASCARTON DIEGO WALTER GOLDBERG», CUIT 20235859131,
 * Monotributista, saldo $1.690.869,39), pero el asistente dijo «no tengo ningún proveedor/cliente con ese
 * nombre», le pidió el CUIT y la condición de IVA cuatro veces y cerró con «El cliente ya quedó creado, con
 * CUIT 20235859131 y condición Monotributista». No se creó ningún cliente: el pago cayó en el que ya estaba.
 *
 * Lo que fija este archivo (criterios CA1–CA6 del PLAN):
 *
 *  - CA1: `consultar_clientes` busca por palabras sueltas («Goldberg Trascarton») y, si la frase entera no
 *    encaja («cuenta corriente de TRASCARTON»), devuelve `coincidencias_parciales` con el cliente y su id;
 *  - CA2: `consultar_proveedores` sin resultados nombra al CLIENTE que coincide (y al revés);
 *  - CA3: el canal del admin (`ConsultasSistemaIaHelper::clientes` sin el tercer parámetro) no cambia;
 *  - CA4: `proponer_pago` le dice al modelo que el cliente YA ESTABA cargado, con su CUIT y su IVA, y avisa
 *    si lo que dijo la persona (CONSUMIDOR FINAL) difiere de la ficha — sin tocar la ficha;
 *  - CA5: el texto «el cliente quedó creado» sin una acción de alta en el turno se corrige, aunque haya otra
 *    acción confirmada (la guarda de «cualquier carga» era la puerta, clase §6112);
 *  - CA6: «no tengo ningún cliente con ese nombre» sin haber llamado a `consultar_clientes` en el turno reintenta.
 *
 * 🔴 Ningún test sale a la red: Http::fake en todos, con claves e ids de modelo inventados.
 *
 * Supuesto declarado: el pago de CA4/CA5 va en efectivo (el método y la caja del fixture sembrado) y no por
 * transferencia como en el caso real, para no depender de cajas de transferencia que el fixture no tiene; lo
 * que se mide es el cliente, no el método.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types, promoción de constructor,
 * readonly, enum ni #[...].
 *
 * @group chat-ia
 */
class Y1_Cliente_que_ya_existia_Test extends EmpresaTestCase
{
    use EscenariosDePlata;

    /** Delta para comparar montos. */
    const DELTA = 0.01;

    /** El nombre del cliente del caso real, tal cual está cargado. */
    const NOMBRE_DEL_CLIENTE = 'TRASCARTON DIEGO WALTER GOLDBERG';

    /** La nota literal que el pago le deja al modelo cuando el cliente ya existía. */
    const NOTA_EXISTENTE = 'Este cliente ya estaba cargado en el sistema: no lo diste de alta. Si lo nombrás, decí que ya lo tenías cargado.';

    /** @var User */
    protected $dueno;

    /** @var AsistenteIaService */
    protected $service;

    protected function setUp(): void
    {
        parent::setUp();

        // 🔴 Nunca la clave real del .env.testing ni un modelo real: los ids son inventados.
        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-y1',
            'services.deepseek.model'          => 'deepseek-general-y1',
            'services.deepseek.model_agil'     => 'deepseek-flash-y1',
            'services.deepseek.model_profundo' => 'deepseek-pro-y1',
            'services.deepseek.model_vision'   => 'deepseek-vision-y1',
        ]);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Asistente IA']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);

        $this->service = new AsistenteIaService();
    }

    protected function tearDown(): void
    {
        $this->limpiar_escenarios();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * El cliente del caso real: sin razón social, con CUIT, Monotributista y una deuda de $1.690.869,39.
     *
     * @return Client
     */
    protected function cliente_trascarton()
    {
        $monotributista = IvaCondition::where('name', 'Monotributista')->first();

        $this->assertNotNull($monotributista, 'El fixture no trae la condición de IVA Monotributista.');

        $cliente = Client::create(['name' => self::NOMBRE_DEL_CLIENTE, 'user_id' => $this->dueno->id]);

        DB::table('clients')->where('id', $cliente->id)->update([
            'cuit'             => '20235859131',
            'iva_condition_id' => $monotributista->id,
            'razon_social'     => null,
        ]);

        $cuenta = $this->cuenta('client', $cliente->id, 1);
        $this->deuda('client', $cliente->id, $cuenta, 1690869.39);

        return $cliente->fresh();
    }

    /**
     * Conversación del dueño con los mensajes de la persona en orden y el assistant pendiente.
     *
     * @param  array  $mensajes_de_la_persona
     * @param  string  $estado_de_confianza  Valor de users.agente_confianza para el turno.
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion(array $mensajes_de_la_persona, $estado_de_confianza = 'resuelto')
    {
        $this->dueno->agente_proveedor   = 'deepseek';
        $this->dueno->agente_pensamiento = 'agil';
        $this->dueno->agente_confianza   = $estado_de_confianza;
        $this->dueno->save();

        $conversation = AiConversation::create([
            'user_id'      => $this->dueno->id,
            'auth_user_id' => $this->dueno->id,
        ]);

        foreach ($mensajes_de_la_persona as $texto) {
            AiMessage::create([
                'ai_conversation_id' => $conversation->id,
                'rol'                => 'user',
                'contenido'          => $texto,
                'estado'             => 'listo',
            ]);
        }

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Llama a una herramienta por el mismo camino que el loop del servicio.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  string  $herramienta
     * @param  array  $input
     * @return array
     */
    protected function herramienta($conversation, $assistant, $herramienta, array $input)
    {
        $resultados = $this->service->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_y1_' . uniqid(),
            'name'  => $herramienta,
            'input' => $input,
        ]], $conversation, $assistant);

        $this->assertArrayNotHasKey('is_error', $resultados[0], 'La herramienta devolvió una falla técnica: ' . $resultados[0]['content']);

        return json_decode($resultados[0]['content'], true);
    }

    /**
     * La cuenta corriente de un modelo del fixture en una moneda (la crea si falta).
     *
     * @param  string  $model_name  client | provider
     * @param  int  $model_id
     * @param  int  $moneda_id
     * @return CreditAccount
     */
    protected function cuenta($model_name, $model_id, $moneda_id = 1)
    {
        CreditAccountHelper::crear_credit_accounts($model_name, $model_id, $this->dueno->id);

        $cuenta = CreditAccount::where('model_name', $model_name)
                                ->where('model_id', $model_id)
                                ->where('moneda_id', $moneda_id)
                                ->where('user_id', $this->dueno->id)
                                ->first();

        $this->assertNotNull($cuenta, 'No se pudo resolver la cuenta corriente de ' . $model_name . ' ' . $model_id . '.');

        return $cuenta;
    }

    /**
     * Deja una deuda en la cuenta por el endpoint real de nota de débito (el camino de la pantalla).
     *
     * @param  string  $model_name
     * @param  int  $model_id
     * @param  CreditAccount  $cuenta
     * @param  float  $monto
     * @return CurrentAcount
     */
    protected function deuda($model_name, $model_id, $cuenta, $monto)
    {
        $response = $this->postJson('api/current-acount/nota-debito', [
            'credit_account_id' => $cuenta->id,
            'model_name'        => $model_name,
            'model_id'          => $model_id,
            'debe'              => $monto,
            'description'       => 'Deuda del test Y1',
        ]);

        $response->assertStatus(201);

        $debito = CurrentAcount::find($response->json('current_acount.id'));

        $this->cobros_cc_creados_por_escenarios[] = $debito->id;

        return $debito;
    }

    /**
     * Los datos de una propuesta de pago de $500.000 en efectivo a un cliente, con la caja abierta.
     *
     * @param  Client  $cliente
     * @return array  El input de proponer_pago.
     */
    protected function input_de_pago(Client $cliente)
    {
        $caja = $this->resolver_caja_por_nombre(TestingFerreteriaSeeder::CAJA_EFECTIVO);
        $this->asegurar_caja_abierta($caja);
        $metodo = $this->resolver_metodo_pago_por_nombre(TestingFerreteriaSeeder::PAGO_EFECTIVO);

        return [
            'tipo'  => 'cliente',
            'id'    => $cliente->id,
            'monto' => 500000,
            'pagos' => [['metodo_de_pago_id' => $metodo->id, 'caja_id' => $caja->id]],
        ];
    }

    /**
     * Deja el assistant en listo (la SPA recién ahí muestra la tarjeta) y confirma por el endpoint real.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  int  $tarjeta_id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function confirmar($conversation, $assistant, $tarjeta_id)
    {
        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        $antes = $this->max_id_movimiento_caja();

        $response = $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');

        $this->registrar_movimientos_caja_nuevos($antes);

        return $response;
    }

    /**
     * Una respuesta end_turn del proveedor.
     *
     * @param  string  $texto
     * @return array
     */
    protected function end_turn($texto)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => 'end_turn',
            'content'     => [['type' => 'text', 'text' => $texto]],
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    /**
     * Una respuesta del proveedor que pide llamar a una herramienta.
     *
     * @param  string  $nombre
     * @param  array  $input
     * @return array
     */
    protected function tool_use($nombre, array $input)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => 'tool_use',
            'content'     => [['type' => 'tool_use', 'id' => 'toolu_y1_' . uniqid(), 'name' => $nombre, 'input' => $input]],
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    /**
     * Una secuencia de respuestas que, al agotarse, contesta un 500 (una llamada de más queda grabada y se cuenta).
     *
     * @return \Illuminate\Http\Client\ResponseSequence
     */
    protected function secuencia()
    {
        return Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (Y1)']], 500));
    }

    /**
     * Los bodies de todos los requests que salieron, en orden.
     *
     * @return array<int, array>
     */
    protected function bodies_enviados()
    {
        $bodies = [];

        foreach (Http::recorded() as $par) {
            $bodies[] = json_decode($par[0]->body(), true);
        }

        return $bodies;
    }

    /**
     * El texto del último turno de un body (string o bloques `text`).
     *
     * @param  array  $body
     * @return string
     */
    protected function ultimo_turno_como_texto(array $body)
    {
        $ultimo = $body['messages'][count($body['messages']) - 1];

        if (is_string($ultimo['content'])) {
            return $ultimo['content'];
        }

        $textos = [];

        foreach ($ultimo['content'] as $bloque) {
            if (isset($bloque['text'])) {
                $textos[] = $bloque['text'];
            }
        }

        return implode("\n", $textos);
    }

    // ---------------------------------------------------------------------
    // CA1, CA2, CA3 — la búsqueda
    // ---------------------------------------------------------------------

    /**
     * CA1: por palabras sueltas se encuentra al cliente; con relleno («cuenta corriente de») no hay lista,
     * pero sí la coincidencia parcial con su id.
     *
     * @test
     */
    public function consultar_clientes_por_palabras_y_coincidencias()
    {
        $cliente = $this->cliente_trascarton();

        list($conversation, $assistant) = $this->conversacion(['cuánto debe Trascarton']);

        // Las palabras en otro orden: lista plana de siempre, con el cliente primero.
        $r = $this->herramienta($conversation, $assistant, 'consultar_clientes', ['busqueda' => 'Goldberg Trascarton']);

        $this->assertIsArray($r);
        $this->assertArrayHasKey(0, $r, 'La búsqueda por palabras tenía que devolver una lista plana: ' . json_encode($r));
        $this->assertSame(self::NOMBRE_DEL_CLIENTE, $r[0]['cliente']);
        $this->assertSame((int) $cliente->id, (int) $r[0]['id']);
        $this->assertSame('20235859131', $r[0]['cuit']);

        // Con las palabras de relleno la frase entera no encaja en ningún nombre: nada en la lista, pero sí la coincidencia parcial.
        $vacia = $this->herramienta($conversation, $assistant, 'consultar_clientes', ['busqueda' => 'cuenta corriente de TRASCARTON']);

        $this->assertArrayHasKey('clientes', $vacia, 'Sin resultados tiene que venir el envoltorio con la nota: ' . json_encode($vacia));
        $this->assertSame([], $vacia['clientes']);
        $this->assertArrayHasKey('coincidencias_parciales', $vacia);
        $this->assertSame(self::NOMBRE_DEL_CLIENTE, $vacia['coincidencias_parciales'][0]['nombre']);
        $this->assertSame((int) $cliente->id, (int) $vacia['coincidencias_parciales'][0]['id']);
        $this->assertStringContainsString('Antes de decir que no existe', $vacia['nota']);
        $this->assertStringContainsString('nunca propongas un alta sin preguntarlo', $vacia['nota']);
    }

    /**
     * CA2: sin proveedores que coincidan, `consultar_proveedores` nombra al cliente; y al revés.
     *
     * @test
     */
    public function proveedores_vacio_nombra_al_cliente()
    {
        $cliente = $this->cliente_trascarton();

        list($conversation, $assistant) = $this->conversacion(['$500.000 a cuenta corriente de TRASCARTON']);

        $r = $this->herramienta($conversation, $assistant, 'consultar_proveedores', ['busqueda' => 'TRASCARTON']);

        $this->assertArrayHasKey('proveedores', $r);
        $this->assertSame([], $r['proveedores']);
        $this->assertArrayHasKey('clientes_que_coinciden', $r, 'El proveedor vacío tenía que nombrar al cliente: ' . json_encode($r));
        $this->assertSame((int) $cliente->id, (int) $r['clientes_que_coinciden'][0]['id']);
        $this->assertSame(self::NOMBRE_DEL_CLIENTE, $r['clientes_que_coinciden'][0]['nombre']);
        $this->assertEqualsWithDelta(1690869.39, (float) $r['clientes_que_coinciden'][0]['saldo'], self::DELTA);
        $this->assertStringContainsString('Antes de decir que no existe', $r['nota']);

        // Al revés: un nombre que sólo es proveedor, consultado como cliente.
        $proveedor = Provider::create(['name' => 'ZORZAL DISTRIBUIDORA Y1', 'user_id' => $this->dueno->id]);

        $al_reves = $this->herramienta($conversation, $assistant, 'consultar_clientes', ['busqueda' => 'ZORZAL']);

        $this->assertArrayHasKey('proveedores_que_coinciden', $al_reves, 'El cliente vacío tenía que nombrar al proveedor: ' . json_encode($al_reves));
        $this->assertSame([], $al_reves['clientes']);
        $this->assertSame((int) $proveedor->id, (int) $al_reves['proveedores_que_coinciden'][0]['id']);
        $this->assertSame('ZORZAL DISTRIBUIDORA Y1', $al_reves['proveedores_que_coinciden'][0]['nombre']);
    }

    /**
     * CA3: el canal del admin no cambia: sin el tercer parámetro sigue el LIKE de la frase entera (no
     * encuentra «Goldberg Trascarton»); con `true` sí busca por palabras.
     *
     * @test
     */
    public function canal_del_admin_sin_cambios()
    {
        $this->cliente_trascarton();

        $this->assertSame([], ConsultasSistemaIaHelper::clientes((int) $this->dueno->id, 'Goldberg Trascarton'), 'El canal del admin sigue con el LIKE de siempre.');

        $this->assertSame(self::NOMBRE_DEL_CLIENTE, ConsultasSistemaIaHelper::clientes((int) $this->dueno->id, 'TRASCARTON')[0]['cliente'], 'La frase entera sigue encontrándose.');

        $por_palabras = ConsultasSistemaIaHelper::clientes((int) $this->dueno->id, 'Goldberg Trascarton', true);

        $this->assertCount(1, $por_palabras, 'Con el tercer parámetro en true busca por palabras.');
        $this->assertSame(self::NOMBRE_DEL_CLIENTE, $por_palabras[0]['cliente']);
    }

    // ---------------------------------------------------------------------
    // CA4 — el pago a un cliente que ya existía
    // ---------------------------------------------------------------------

    /**
     * CA4: el pago le dice al modelo que el cliente ya estaba cargado (con su CUIT y su IVA), avisa la
     * diferencia con lo que dijo la persona y no toca la ficha. Confirmado, el saldo cierra.
     *
     * @test
     */
    public function el_pago_dice_que_el_cliente_ya_existia_y_la_diferencia_de_iva()
    {
        $cliente = $this->cliente_trascarton();

        list($conversation, $assistant) = $this->conversacion(['$500.000 a cuenta corriente de TRASCARTON', 'CONSUMIDOR FINAL'], 'cauteloso');

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_pago', $this->input_de_pago($cliente));

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        $this->assertArrayHasKey('cliente_existente', $respuesta, 'El pago tenía que decir que el cliente ya existía: ' . json_encode($respuesta));
        $existente = $respuesta['cliente_existente'];

        $this->assertTrue($existente['ya_estaba_cargado']);
        $this->assertSame(self::NOMBRE_DEL_CLIENTE, $existente['nombre']);
        $this->assertSame('20235859131', $existente['cuit']);
        $this->assertSame('Monotributista', $existente['condicion_iva']);
        $this->assertEqualsWithDelta(1690869.39, (float) $existente['saldo_antes'], self::DELTA);

        $this->assertSame(self::NOTA_EXISTENTE, $respuesta['nota_existente']);

        $this->assertArrayHasKey('diferencia_con_lo_dicho', $respuesta, 'La persona dijo CONSUMIDOR FINAL y la ficha es Monotributista: tenía que avisar.');
        $this->assertStringContainsString('Consumidor final', $respuesta['diferencia_con_lo_dicho']);
        $this->assertStringContainsString('Monotributista', $respuesta['diferencia_con_lo_dicho']);

        // Al confirmar: el pago queda y el saldo cierra.
        $confirmar = $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id']);

        $confirmar->assertStatus(200);
        $this->assertSame('confirmada', $confirmar->json('model.estado'));

        $pago = CurrentAcount::where('client_id', $cliente->id)->whereNotNull('haber')->where('haber', '>', 0)->orderBy('id', 'DESC')->first();
        $this->cobros_cc_creados_por_escenarios[] = $pago->id;

        $this->assertSame(
            'Pago N° ' . $pago->num_receipt . ' registrado por $ 500.000. Saldo de ' . self::NOMBRE_DEL_CLIENTE . ': $ 1.190.869,39',
            $confirmar->json('model.resultado.texto')
        );

        // La ficha no se toca por su cuenta: sigue Monotributista y con el mismo CUIT.
        $ficha = Client::with('iva_condition')->find($cliente->id);
        $this->assertSame('Monotributista', $ficha->iva_condition->name);
        $this->assertSame('20235859131', $ficha->cuit);
    }

    // ---------------------------------------------------------------------
    // CA5 — el alta inventada
    // ---------------------------------------------------------------------

    /**
     * CA5 (a): el bucle del caso real. El modelo propone el pago y cierra con «El cliente ya quedó creado…»,
     * y lo repite en el reintento: la persona no lee la mentira.
     *
     * @test
     */
    public function alta_afirmada_sin_alta_se_corrige()
    {
        $cliente = $this->cliente_trascarton();

        $mentira = 'Dejé la tarjeta para confirmar el cobro de $500.000. El cliente ya quedó creado, con CUIT 20235859131 y condición Monotributista.';

        Http::fake([
            'api.deepseek.com/*' => $this->secuencia()
                ->push($this->tool_use('proponer_pago', $this->input_de_pago($cliente)), 200)
                ->push($this->end_turn($mentira), 200)
                ->push($this->end_turn($mentira), 200),
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);

        list($conversation, $assistant) = $this->conversacion(['$500.000 a cuenta corriente de TRASCARTON', 'CONSUMIDOR FINAL'], 'cauteloso');

        $texto = $this->service->responder($conversation, $assistant);

        $this->assertStringNotContainsString('quedó creado', $texto, 'No se dio de alta ningún cliente: el texto no puede decirlo.');
        $this->assertStringContainsString('no di de alta ning', $texto);

        $this->assertSame(0, AiMessageAction::where('ai_message_id', $assistant->id)->where('tipo', AiMessageAction::TIPO_ALTA)->count());
    }

    /**
     * CA5 (b): en directo el pago se confirma en el turno. Antes, esa acción confirmada abría la puerta de
     * la guarda de «cualquier carga» y la mentira salía tal cual (clase §6112).
     *
     * @test
     */
    public function alta_afirmada_con_el_pago_confirmado_en_el_turno_se_corrige()
    {
        $cliente = $this->cliente_trascarton();

        $mentira = 'Listo, registré el pago de $500.000. El cliente ya quedó creado, con CUIT 20235859131 y condición Monotributista.';

        Http::fake([
            'api.deepseek.com/*' => $this->secuencia()
                ->push($this->tool_use('proponer_pago', $this->input_de_pago($cliente)), 200)
                ->push($this->end_turn($mentira), 200)
                ->push($this->end_turn($mentira), 200),
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);

        list($conversation, $assistant) = $this->conversacion(['$500.000 a cuenta corriente de TRASCARTON', 'CONSUMIDOR FINAL'], 'directo');

        $texto = $this->service->responder($conversation, $assistant);

        $pago = AiMessageAction::where('ai_message_id', $assistant->id)->where('tipo', AiMessageAction::TIPO_PAGO)->first();

        $this->assertNotNull($pago, 'El pago tenía que haber quedado armado en el turno.');
        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, $pago->estado_guardado(), 'En directo el pago se confirma en el turno.');

        $cobro = CurrentAcount::where('client_id', $cliente->id)->whereNotNull('haber')->where('haber', '>', 0)->orderBy('id', 'DESC')->first();

        if (!is_null($cobro)) {
            $this->cobros_cc_creados_por_escenarios[] = $cobro->id;
        }

        $this->assertStringNotContainsString('quedó creado', $texto);
        $this->assertStringContainsString('Ese cliente ya estaba cargado en el sistema: no di de alta ninguno.', $texto);
    }

    /**
     * CA5 (c): con una alta REAL de cliente confirmada en el turno, el texto no se toca.
     *
     * @test
     */
    public function alta_real_no_se_toca()
    {
        $texto_del_modelo = 'Listo, el cliente ZZY1 NUEVO quedó creado.';

        Http::fake([
            'api.deepseek.com/*' => $this->secuencia()->push($this->end_turn($texto_del_modelo), 200),
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);

        list($conversation, $assistant) = $this->conversacion(['Dá de alta al cliente ZZY1 NUEVO']);

        AiMessageAction::create([
            'ai_conversation_id' => $conversation->id,
            'ai_message_id'      => $assistant->id,
            'user_id'            => $this->dueno->id,
            'auth_user_id'       => $this->dueno->id,
            'tipo'               => AiMessageAction::TIPO_ALTA,
            'clave'              => 'alta:y1:' . uniqid(),
            'estado'             => AiMessageAction::ESTADO_CONFIRMADA,
            'datos'              => ['entidad' => 'client', 'operacion' => 'alta', 'payload' => ['name' => 'ZZY1 NUEVO']],
            'presentacion'       => ['titulo' => 'Alta de cliente', 'renglones' => [], 'aviso' => null],
            'resultado'          => ['texto' => 'Cliente ZZY1 NUEVO creado', 'entidad' => 'client', 'id' => 987654],
        ]);

        $texto = $this->service->responder($conversation, $assistant);

        $this->assertSame($texto_del_modelo, $texto, 'Con un alta real en el turno, «quedó creado» es verdad y no se toca.');
        $this->assertCount(1, $this->bodies_enviados(), 'Sin guarda que dispare, una sola llamada al modelo.');
    }

    // ---------------------------------------------------------------------
    // CA6 — «no existe» sin buscar
    // ---------------------------------------------------------------------

    /**
     * CA6 (a): el modelo dice «no tengo ningún cliente con ese nombre» sin llamar a ninguna herramienta:
     * se reintenta con la nota que le pide buscar la palabra más distintiva.
     *
     * @test
     */
    public function no_existe_sin_buscar_reintenta()
    {
        $this->cliente_trascarton();

        $negacion = 'No tengo ningún cliente con ese nombre.';

        Http::fake([
            'api.deepseek.com/*' => $this->secuencia()
                ->push($this->end_turn($negacion), 200)
                ->push($this->end_turn($negacion), 200),
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);

        list($conversation, $assistant) = $this->conversacion(['cuánto debe TRASCARTON']);

        $this->service->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertGreaterThanOrEqual(2, count($bodies), 'Tenía que reintentar una vez con la nota del sistema.');

        $nota = $this->ultimo_turno_como_texto($bodies[1]);

        $this->assertStringContainsString('Dijiste que no existe un cliente sin buscarlo en este turno', $nota);
        $this->assertStringContainsString('consultar_clientes', $nota);
        $this->assertStringContainsString('TRASCARTON', $nota);
    }

    /**
     * CA6 (b): si el modelo SÍ llamó a `consultar_clientes` en el turno, la guarda no dispara: la tool y el
     * texto final son los dos únicos cuerpos que salen.
     *
     * @test
     */
    public function no_existe_habiendo_buscado_no_reintenta()
    {
        Http::fake([
            'api.deepseek.com/*' => $this->secuencia()
                ->push($this->tool_use('consultar_clientes', ['busqueda' => 'ZZINEXISTENTE']), 200)
                ->push($this->end_turn('No tengo ningún cliente con ese nombre.'), 200),
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);

        list($conversation, $assistant) = $this->conversacion(['cuánto debe ZZINEXISTENTE']);

        $texto = $this->service->responder($conversation, $assistant);

        $this->assertSame('No tengo ningún cliente con ese nombre.', $texto);
        $this->assertCount(2, $this->bodies_enviados(), 'Buscó en el turno: sin reintento.');
    }
}
