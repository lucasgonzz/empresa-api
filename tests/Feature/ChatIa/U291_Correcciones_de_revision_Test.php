<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\Mail\ComercioCityMail;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\Provider;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderStatus;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use App\Services\Compras\CodigosDeProveedor;
use Carbon\Carbon;
use Database\Seeders\PdfColumnOptionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261216 — RONDA 2: un test por hallazgo de los revisores (T2 a T5).
 *
 * Cada método dice a qué hallazgo responde (H1 a H10). Todos con sus frases y casos reproducidos por el revisor. Sin red. PHP 7.4.
 *
 * @group chat-ia
 */
class U291_Correcciones_de_revision_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** La nota de la tarjeta que sigue esperando (S9). */
    const NOTA_TARJETA = 'sigue esperando la decisión';

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u291',
            'services.deepseek.model'          => 'deepseek-general-u291',
            'services.deepseek.model_agil'     => 'deepseek-flash-u291',
            'services.deepseek.model_profundo' => 'deepseek-pro-u291',
        ]);

        $this->dueno->agente_proveedor   = 'deepseek';
        $this->dueno->agente_pensamiento = 'agil';
        $this->dueno->agente_confianza   = 'cauteloso';
        $this->dueno->save();

        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'model'       => 'lo-que-diga-el-proveedor',
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => 'Dale.']],
                'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
            ], 200),
            '*' => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    // ---------------------------------------------------------------------
    // Fixture común
    // ---------------------------------------------------------------------

    /**
     * Conversación por WhatsApp con el historial [rol, texto, minutos_atras?] y el assistant pendiente.
     *
     * @param  array<int, array>  $historial
     * @param  string  $canal
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion(array $historial, $canal = AiMessage::CANAL_WHATSAPP)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        foreach ($historial as $renglon) {
            $this->sumar($conversation, $renglon, $canal);
        }

        return [$conversation, $this->assistant_pendiente($conversation, $canal)];
    }

    protected function sumar(AiConversation $conversation, array $renglon, $canal = AiMessage::CANAL_WHATSAPP)
    {
        $mensaje = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => $renglon[0],
            'contenido'            => $renglon[1],
            'estado'               => 'listo',
            'acciones_habilitadas' => $renglon[0] === 'assistant',
            'canal'                => $canal,
        ]);

        if (isset($renglon[2])) {
            DB::table('ai_messages')->where('id', $mensaje->id)->update([
                'created_at' => Carbon::now()->subMinutes((int) $renglon[2]),
                'updated_at' => Carbon::now()->subMinutes((int) $renglon[2]),
            ]);
        }

        return $mensaje;
    }

    protected function assistant_pendiente(AiConversation $conversation, $canal = AiMessage::CANAL_WHATSAPP)
    {
        return AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
            'canal'                => $canal,
        ]);
    }

    /**
     * Corre el turno con el modelo simulado y devuelve el último mensaje de la persona tal como viajó.
     */
    protected function lo_que_viaja($conversation, $assistant)
    {
        (new AsistenteIaService())->responder($conversation, $assistant);

        $cuerpo = null;

        foreach (array_reverse(Http::recorded()->all()) as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $cuerpo = json_decode($par[0]->body(), true);
                break;
            }
        }

        $this->assertNotNull($cuerpo, 'El turno tiene que llamar al modelo.');

        $ultimo = $cuerpo['messages'][count($cuerpo['messages']) - 1];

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

    protected function tarjeta(AiConversation $conversation, AiMessage $mensaje, $tipo, $estado = AiMessageAction::ESTADO_PROPUESTA)
    {
        return AiMessageAction::create([
            'ai_conversation_id' => $conversation->id,
            'user_id'            => $this->dueno->id,
            'auth_user_id'       => $this->dueno->id,
            'ai_message_id'      => $mensaje->id,
            'tipo'               => $tipo,
            'clave'              => $tipo . ':u291:' . uniqid(),
            'estado'             => $estado,
            'datos'              => ['payload' => []],
            'presentacion'       => ['titulo' => 'Venta de prueba u291', 'renglones' => [['etiqueta' => 'Artículo', 'valor' => '1 × ECCOLE® 9G']]],
        ]);
    }

    /**
     * Corre una herramienta de carga por el despacho real.
     */
    protected function proponer($herramienta, $conversation, $assistant, array $input)
    {
        $resultado = HerramientasDeCarga::ejecutar($herramienta, $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    // =====================================================================
    // H1 — la nota de la tarjeta viva no viaja con un rechazo solo ni con una aceptación
    // =====================================================================

    /**
     * H1: «No, dejá» (un rechazo solo) y una aceptación («Sí, registralo a Cutipa», «Está bien, cargala nomás») no llevan la nota; sí la lleva
     * un rechazo que además pide otra cosa.
     *
     * @test
     */
    public function h1_la_nota_de_la_tarjeta_no_viaja_con_un_rechazo_solo_ni_con_una_aceptacion()
    {
        foreach (['No, dejá', 'No, dejá nomás', 'Sí, registralo a Cutipa', 'Está bien, cargala nomás'] as $pedido) {

            $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);
            $this->sumar($conversation, ['user', 'Registrame un Éccole del grande']);
            $propuso = $this->sumar($conversation, ['assistant', 'Va 1 × ECCOLE® 9G a $6.158. ¿Lo registro?']);
            $this->tarjeta($conversation, $propuso, AiMessageAction::TIPO_VENTA);
            $this->sumar($conversation, ['user', $pedido]);

            $viaja = $this->lo_que_viaja($conversation, $this->assistant_pendiente($conversation));

            $this->assertStringNotContainsString(self::NOTA_TARJETA, $viaja, '«' . $pedido . '» no lleva la nota.');
        }

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);
        $this->sumar($conversation, ['user', 'Registrame un Éccole del grande']);
        $propuso = $this->sumar($conversation, ['assistant', 'Va 1 × ECCOLE® 9G a $6.158. ¿Lo registro?']);
        $this->tarjeta($conversation, $propuso, AiMessageAction::TIPO_VENTA);
        $this->sumar($conversation, ['user', 'No, mejor registrame una zapatilla de la marca Superbomb']);

        $this->assertStringContainsString(self::NOTA_TARJETA, $this->lo_que_viaja($conversation, $this->assistant_pendiente($conversation)), 'Un rechazo que pide otra cosa sí la lleva.');
    }

    // =====================================================================
    // H2 — una compra no se guarda con menos artículos de los que tiene
    // =====================================================================

    /** @var ProviderOrder */
    protected $compra;

    /** @var array<int, Article> */
    protected $articulos_de_la_compra = [];

    protected function armar_la_compra()
    {
        $proveedor = Provider::create(['name' => 'Proveedor u291', 'user_id' => $this->dueno->id]);

        $this->compra = ProviderOrder::create([
            'provider_id'              => $proveedor->id,
            'user_id'                  => $this->dueno->id,
            'provider_order_status_id' => ProviderOrderStatus::firstOrCreate(['name' => 'En proceso'])->id,
        ]);

        foreach (['zz-u291 Artículo uno', 'zz-u291 Artículo dos'] as $nombre) {
            $articulo = Article::create(['name' => $nombre, 'user_id' => $this->dueno->id, 'status' => 'active']);
            $this->compra->articles()->attach($articulo->id, ['amount' => 1, 'cost' => 100]);
            $this->articulos_de_la_compra[] = $articulo;
        }
    }

    protected function renglon($articulo)
    {
        return ['id' => (int) $articulo->id, 'pivot' => ['amount' => 1, 'cost' => 100]];
    }

    protected function put_de_la_compra($conversation, $assistant, array $articulos)
    {
        return $this->proponer('proponer_accion_de_pantalla', $conversation, $assistant, [
            'metodo'      => 'PUT',
            'ruta'        => 'api/provider-order/{provider_order}',
            'parametros'  => ['provider_order' => (int) $this->compra->id],
            'cuerpo'      => ['provider_id' => (int) $this->compra->provider_id, 'generate_current_acount' => 1, 'articles' => $articulos],
            'descripcion' => 'Activar la cuenta corriente de la compra',
        ]);
    }

    /**
     * H2: un PUT con parte de los artículos (2 → 1) se frena al proponer, también en modo «directo», y la compra queda como estaba; con los dos pasa;
     * y una tarjeta vieja con la lista parcial se frena al ejecutar.
     *
     * @test
     */
    public function h2_una_compra_no_se_guarda_con_menos_articulos_de_los_que_tiene()
    {
        $this->armar_la_compra();

        foreach (['cauteloso', 'directo'] as $modo) {

            $this->dueno->agente_confianza = $modo;
            $this->dueno->save();

            list($conversation, $assistant) = $this->conversacion([['user', 'Activale la cuenta corriente a la compra']]);

            $parcial = $this->put_de_la_compra($conversation, $assistant, [$this->renglon($this->articulos_de_la_compra[0])]);

            $this->assertFalse(!empty($parcial['ok']), $modo . ': ' . json_encode($parcial, JSON_UNESCAPED_UNICODE));
            $this->assertStringContainsString('No cambié nada', (string) $parcial['error']);
            $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
            $this->assertSame(2, ProviderOrder::find($this->compra->id)->articles()->count(), $modo . ': la compra perdió un artículo.');
        }

        $this->dueno->agente_confianza = 'cauteloso';
        $this->dueno->save();

        list($conversation, $assistant) = $this->conversacion([['user', 'Activale la cuenta corriente a la compra']]);

        $completa = $this->put_de_la_compra($conversation, $assistant, array_map([$this, 'renglon'], $this->articulos_de_la_compra));

        $this->assertTrue(!empty($completa['ok']), 'La edición completa sigue pasando: ' . json_encode($completa, JSON_UNESCAPED_UNICODE));

        // Una tarjeta vieja con la lista parcial.
        $tarjeta = AiMessageAction::find($completa['tarjeta_id']);
        $datos = $tarjeta->datos;
        $datos['cuerpo']['articles'] = [$this->renglon($this->articulos_de_la_compra[0])];
        $tarjeta->datos = $datos;
        $tarjeta->save();

        $assistant->contenido = 'Te dejé la tarjeta.';
        $assistant->estado = 'listo';
        $assistant->save();

        $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta->id . '/confirmar')->assertStatus(422);

        $this->assertSame(2, ProviderOrder::find($this->compra->id)->articles()->count());
    }

    /**
     * H2 (mismo artículo en dos renglones): si la compra tiene el mismo artículo dos veces, mandarlo una sola vez también es perder un renglón.
     *
     * @test
     */
    public function h2_el_mismo_articulo_en_dos_renglones_no_se_pierde()
    {
        $this->armar_la_compra();

        $this->compra->articles()->attach($this->articulos_de_la_compra[0]->id, ['amount' => 2, 'cost' => 100]);

        list($conversation, $assistant) = $this->conversacion([['user', 'Activale la cuenta corriente a la compra']]);

        $una_vez = $this->put_de_la_compra($conversation, $assistant, array_map([$this, 'renglon'], $this->articulos_de_la_compra));

        $this->assertFalse(!empty($una_vez['ok']), json_encode($una_vez, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('No cambié nada', (string) $una_vez['error']);
    }

    // =====================================================================
    // H3 — el respaldo del negativo
    // =====================================================================

    protected function perfil()
    {
        $carmen = Address::create(['street' => 'zz-u291 Pje. Carmen Frias', 'user_id' => $this->dueno->id]);
        $san_carlos = Address::create(['street' => 'zz-u291 San Carlos', 'user_id' => $this->dueno->id]);

        $articulo = Article::create([
            'name' => 'zz-u291 PERFIL C NEGRO 80-40-15', 'user_id' => $this->dueno->id, 'status' => 'active',
            'final_price' => 1000, 'cost' => 500, 'stock' => 17, 'iva_id' => 2,
        ]);

        $articulo->addresses()->syncWithoutDetaching([$carmen->id => ['amount' => 11], $san_carlos->id => ['amount' => 6]]);

        return [$articulo, $carmen];
    }

    protected function quitar_24($conversation, $assistant)
    {
        return $this->proponer('proponer_stock_en_deposito', $conversation, $assistant, [
            'articulo'          => 'zz-u291 PERFIL C NEGRO 80-40-15',
            'deposito'          => 'zz-u291 Pje. Carmen Frias',
            'cantidad'          => 24,
            'modo'              => 'restar',
            'permitir_negativo' => true,
        ]);
    }

    /**
     * H3 (a, b, c): los casos del revisor dan `faltan` (sin tarjeta y sin tocar el stock); las frases reales de Ernesto, también sin el punto, siguen
     * armando la tarjeta.
     *
     * @test
     */
    public function h3_el_respaldo_del_negativo_es_estricto()
    {
        list($articulo, $carmen) = $this->perfil();

        $dan_faltan = [
            'otro artículo y después otro pedido' => [['user', 'Necesito que el Pegatodo transparente quede en negativo 5'], ['assistant', 'Dale, lo preparo.'], ['user', 'Ahora quitá 24 del perfil C']],
            'saldo negativo de un cliente'       => [['user', 'El cliente Cutipa me figura con saldo negativo'], ['assistant', 'Sí, tiene saldo.'], ['user', 'Quitá 24 del perfil C']],
            'otro número'                        => [['user', 'Necesito que queden en negativo 2']],
            'retractado'                         => [['user', 'Necesito que queden en negativo 13'], ['assistant', 'Lo dejo en -13, ¿ok?'], ['user', 'No, dejá, mejor no lo dejes así. Quitá 24 de los que haya sin pasarte']],
            'una queja'                          => [['user', 'El perfil C me aparece en negativo y está mal, quitá 24 de lo que cargaste de más']],
        ];

        foreach ($dan_faltan as $descripcion => $historial) {

            list($conversation, $assistant) = $this->conversacion($historial);

            $respuesta = $this->quitar_24($conversation, $assistant);

            $this->assertFalse(!empty($respuesta['ok']), 'Caso «' . $descripcion . '» no tiene que armar tarjeta: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
            $this->assertNotEmpty($respuesta['faltan'], 'Caso «' . $descripcion . '»: tiene que preguntar.');
            $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
        }

        $siguen_valiendo = [
            'con el punto'  => 'Lo que pasa es que lo aumenté y eso no llegó y estoy debiendo 13. Por eso necesito que queden 13 negativo.',
            'sin el punto'  => 'Lo que pasa es que lo aumenté y eso no llegó y estoy debiendo 13 por eso necesito que queden 13 negativo',
            'la otra frase' => 'Sí, necesito que queden en negativo 13.',
        ];

        foreach ($siguen_valiendo as $descripcion => $texto) {

            list($conversation, $assistant) = $this->conversacion([['user', $texto]]);

            $respuesta = $this->quitar_24($conversation, $assistant);

            $this->assertTrue(!empty($respuesta['ok']), 'Caso «' . $descripcion . '» tiene que seguir armando la tarjeta: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        }

        $this->assertEqualsWithDelta(11, (float) DB::table('address_article')->where('article_id', $articulo->id)->where('address_id', $carmen->id)->value('amount'), 0.01);
    }

    // =====================================================================
    // H4 — la cuenta corriente: el cliente no se elige solo y un saldo a favor se dice «a favor»
    // =====================================================================

    protected function cuenta_de(Client $client, $moneda_id, $saldo)
    {
        // La del fixture (pesos, con un movimiento) se reutiliza: no puede haber dos cuentas en la misma moneda.
        $cuenta = CreditAccount::where('model_name', 'client')->where('model_id', $client->id)->where('moneda_id', $moneda_id)->first()
            ?: CreditAccount::create(['user_id' => $client->user_id, 'model_name' => 'client', 'model_id' => $client->id, 'moneda_id' => $moneda_id]);

        $cuenta->saldo = $saldo;
        $cuenta->save();

        CurrentAcount::create([
            'user_id' => $client->user_id, 'client_id' => $client->id, 'credit_account_id' => $cuenta->id, 'moneda_id' => $moneda_id,
            'debe' => max($saldo, 0), 'haber' => max(-$saldo, 0), 'saldo' => $saldo, 'status' => 'sin_pagar',
        ]);

        return $cuenta;
    }

    protected function proponer_cuenta(array $input)
    {
        list($conversation, $assistant) = $this->vuelta('mandale la cuenta corriente');

        return [$this->herramienta($conversation, $assistant, 'proponer_envio_de_comprobante', array_merge(['tipo' => 'cuenta_corriente'], $input)), $conversation, $assistant];
    }

    /**
     * H4 (a): dos clientes con el mismo nombre exacto → `faltan` con id y teléfono enmascarado; «Isa» no es «Marisa Gomez» (se propone el nombre
     * completo); con el id, directo.
     *
     * @test
     */
    public function h4_el_cliente_no_se_elige_solo()
    {
        $uno = $this->cliente('Juan Perez', '5493444001111', 'uno@test.local');
        $dos = $this->cliente('Juan Perez', '5493444002222', 'dos@test.local');
        $this->cuenta_de($uno, 1, 100);
        $this->cuenta_de($dos, 1, 200);

        list($repetido, $conversation) = $this->proponer_cuenta(['cliente' => 'Juan Perez']);

        $this->assertFalse(!empty($repetido['ok']), json_encode($repetido, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($repetido['faltan']);
        $json = json_encode($repetido, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString((string) $uno->id, $json);
        $this->assertStringContainsString((string) $dos->id, $json);
        $this->assertStringNotContainsString('5493444001111', $json, 'El teléfono va enmascarado.');
        $this->assertStringContainsString('1111', $json);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());

        $marisa = $this->cliente('Marisa Gomez', '5493444003333', 'marisa@test.local');
        $this->cuenta_de($marisa, 1, 300);

        list($parecido, $conversation_b) = $this->proponer_cuenta(['cliente' => 'Isa']);

        $this->assertFalse(!empty($parecido['ok']), 'Isa no es Marisa Gomez: ' . json_encode($parecido, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Marisa Gomez', json_encode($parecido, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation_b->id)->count());

        list($por_id) = $this->proponer_cuenta(['cliente' => (int) $dos->id]);

        $this->assertTrue(!empty($por_id['ok']), json_encode($por_id, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Juan Perez', AiMessageAction::find($por_id['tarjeta_id'])->presentacion['titulo']);
    }

    /**
     * H4 (b): un saldo a favor se dice «a favor», no «$ -5.000,00», en la tarjeta y en el mail.
     *
     * @test
     */
    public function h4_un_saldo_a_favor_se_dice_a_favor()
    {
        $this->seed(PdfColumnOptionSeeder::class);
        Mail::fake();

        $ana = $this->cliente('Ana Favorable', '5493444004444', 'ana@test.local');
        $this->cuenta_de($ana, 1, -5000);

        list($respuesta, $conversation, $assistant) = $this->proponer_cuenta(['cliente' => 'Ana Favorable']);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $tarjeta = json_encode(AiMessageAction::find($respuesta['tarjeta_id'])->presentacion, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('a favor', $tarjeta);
        $this->assertStringNotContainsString('-5.000', $tarjeta);

        $this->confirmar_en_la_vuelta_siguiente($conversation, $assistant, $respuesta['tarjeta_id']);

        Mail::assertQueued(ComercioCityMail::class, function ($mail) {
            $detalle = json_encode($mail->payload->detail_lines, JSON_UNESCAPED_UNICODE);

            return strpos($detalle, 'a favor') !== false && strpos($detalle, '-5.000') === false;
        });
    }

    // =====================================================================
    // H5 a H8 — equivalentes y vehículos
    // =====================================================================

    protected function consultar(array $input)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);
        $assistant = $this->assistant_pendiente($conversation, AiMessage::CANAL_APP);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type' => 'tool_use', 'id' => 'toolu_u291_' . uniqid(), 'name' => 'consultar_equivalentes_y_vehiculos', 'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return $cuerpo;
    }

    protected function articulo_de($nombre, array $extra = [])
    {
        return Article::forceCreate(array_merge(['name' => $nombre, 'user_id' => $this->dueno->id, 'status' => 'active', 'final_price' => 100, 'stock' => 1], $extra));
    }

    protected function describir($article_id, $content)
    {
        DB::table('descriptions')->insert(['article_id' => $article_id, 'title' => null, 'content' => $content, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function codigo_de($article_id, $code)
    {
        DB::table('article_reference_codes')->insert([
            'user_id' => $this->dueno->id, 'article_id' => $article_id, 'code' => $code, 'normalized_code' => CodigosDeProveedor::normalize_code($code),
            'source' => 'manual', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function marca_modelo($marca, $modelo)
    {
        $brand = DB::table('vehicle_brands')->where('user_id', $this->dueno->id)->where('normalized_name', VehicleCompatibilityHelper::normalize_name($marca))->value('id')
            ?: DB::table('vehicle_brands')->insertGetId(['user_id' => $this->dueno->id, 'name' => $marca, 'normalized_name' => VehicleCompatibilityHelper::normalize_name($marca), 'created_at' => now(), 'updated_at' => now()]);

        return (int) DB::table('vehicle_models')->insertGetId([
            'user_id' => $this->dueno->id, 'vehicle_brand_id' => $brand, 'name' => $modelo, 'normalized_name' => VehicleCompatibilityHelper::normalize_name($modelo),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function version_de($modelo_id, $nombre)
    {
        return (int) DB::table('vehicle_versions')->insertGetId([
            'user_id' => $this->dueno->id, 'vehicle_model_id' => $modelo_id, 'name' => $nombre, 'normalized_name' => VehicleCompatibilityHelper::normalize_name($nombre),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function compatible($article_id, $modelo_id, $desde = 2000, $hasta = 2010, $version_id = 0)
    {
        DB::table('article_vehicle_compatibilities')->insert([
            'user_id' => $this->dueno->id, 'article_id' => $article_id, 'vehicle_model_id' => $modelo_id, 'vehicle_version_id' => $version_id,
            'year_from' => $desde, 'year_to' => $hasta, 'observation' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * H5: el código no es de ningún artículo propio, pero otra ficha lo nombra: se dice cuál, sin decir que no existe.
     *
     * @test
     */
    public function h5_un_codigo_ajeno_igual_se_busca_en_las_descripciones()
    {
        $this->dar_extension('compatibilidad_vehiculos');

        $menciona = $this->articulo_de('FILTRO DE AIRE ALTERNATIVO');
        $this->describir($menciona->id, 'Reemplaza al QX7714 original.');

        $respuesta = $this->consultar(['articulo' => 'QX7714']);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $respuesta['articulos']);
        $this->assertSame([(int) $menciona->id], array_map('intval', array_column($respuesta['lo_mencionan'], 'id')));
        $this->assertStringNotContainsString('no existe', mb_strtolower(json_encode($respuesta, JSON_UNESCAPED_UNICODE)));
        $this->assertArrayNotHasKey('como_vincular', $respuesta['lo_mencionan'][0]);
    }

    /**
     * H6: la versión se filtra antes de cortar, se compara por palabras, las marcas tienen un mapa corto y lo que no se encuentra se dice «no lo
     * encontré con ese nombre».
     *
     * @test
     */
    public function h6_versiones_y_marcas_se_encuentran_por_palabras()
    {
        $this->dar_extension('compatibilidad_vehiculos');

        $gol = $this->marca_modelo('Volkswagen', 'Gol');

        for ($i = 1; $i <= 24; $i++) {
            $this->version_de($gol, 'Aaa versión ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT));
        }

        $this->version_de($gol, 'Saveirox');

        foreach (['Saveirox', 'Volkswagen Saveirox', 'Saveirox 1.6'] as $dicho) {

            $respuesta = $this->consultar(['modelo' => 'Gol', 'version' => $dicho]);

            $this->assertTrue(!empty($respuesta['ok']), '«' . $dicho . '»: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
            $this->assertSame('Saveirox', $respuesta['vehiculo']['version'], '«' . $dicho . '»');
        }

        $vw = $this->consultar(['modelo' => 'Gol', 'marca' => 'VW']);

        $this->assertTrue(!empty($vw['ok']), 'VW es Volkswagen: ' . json_encode($vw, JSON_UNESCAPED_UNICODE));

        $mal_escrita = $this->consultar(['modelo' => 'Gol', 'version' => 'Saveirx']);

        $this->assertFalse(!empty($mal_escrita['ok']));
        $this->assertStringContainsString('Saveirox', json_encode($mal_escrita, JSON_UNESCAPED_UNICODE), 'Ofrece el parecido, no los primeros por orden alfabético.');
        $this->assertStringContainsString('no lo encontré con ese nombre', json_encode($mal_escrita, JSON_UNESCAPED_UNICODE));

        $sin_modelo = $this->consultar(['modelo' => 'Zzzzz']);

        $this->assertFalse(!empty($sin_modelo['ok']));
        $this->assertStringContainsString('no lo encontré con ese nombre', (string) $sin_modelo['error']);
        $this->assertStringNotContainsString('no existe', mb_strtolower((string) $sin_modelo['error']));
    }

    /**
     * H7: cada lista lleva su total y su hay_mas, y los equivalentes con stock van primero.
     *
     * @test
     */
    public function h7_las_listas_dicen_su_total_y_si_hay_mas()
    {
        $this->dar_extension('compatibilidad_vehiculos');

        $origen = $this->articulo_de('ORIGEN H7', ['provider_code' => 'ORI7']);
        $this->codigo_de($origen->id, 'EQ-H7');

        // 25 equivalentes: los 5 con stock se llaman «Zeta» (últimos por nombre).
        for ($i = 1; $i <= 25; $i++) {
            $equivalente = $this->articulo_de(($i <= 5 ? 'Zeta ' : 'Alfa ') . $i, ['stock' => $i <= 5 ? 3 : 0]);
            $this->codigo_de($equivalente->id, 'EQ-H7');
        }

        // 25 vehículos propios del origen.
        $modelo = $this->marca_modelo('Ford', 'Fiesta H7');

        for ($i = 0; $i < 25; $i++) {
            $this->compatible($origen->id, $modelo, 1990 + $i, 1990 + $i);
        }

        // 12 fichas que nombran el código pedido.
        for ($i = 1; $i <= 12; $i++) {
            $this->describir($this->articulo_de('Menciona ' . $i)->id, 'Reemplaza al ORI7 de fábrica');
        }

        $ficha = $this->consultar(['articulo' => 'ORI7'])['articulos'][0];

        $this->assertSame(25, (int) $ficha['equivalentes_total']);
        $this->assertTrue(!empty($ficha['equivalentes_hay_mas']));
        $this->assertCount(20, $ficha['equivalentes']);
        $this->assertGreaterThan(0, (float) $ficha['equivalentes'][0]['stock'], 'Los que tienen stock van primero.');
        $this->assertStringStartsWith('Zeta', $ficha['equivalentes'][0]['nombre']);

        $this->assertSame(25, (int) $ficha['sirve_para_total']);
        $this->assertTrue(!empty($ficha['sirve_para_hay_mas']));

        $this->assertCount(10, $ficha['lo_mencionan']);
        $this->assertTrue(!empty($ficha['lo_mencionan_hay_mas']));
    }

    /**
     * H8: las menciones buscan sólo el código pedido (con borde, sin falsas), nunca los códigos de referencia, sólo con artículos activos y sin
     * `como_vincular`; un código corto o un año no se busca.
     *
     * @test
     */
    public function h8_las_menciones_son_precisas_y_baratas()
    {
        $this->dar_extension('compatibilidad_vehiculos');

        $a = $this->articulo_de('FILTRO WK31', ['provider_code' => 'WK31']);

        $prefijo = $this->articulo_de('OTRO FILTRO');
        $this->describir($prefijo->id, 'Compatible con WK3145 original');

        $bien = $this->articulo_de('FILTRO ALTERNATIVO');
        $this->describir($bien->id, 'Reemplaza al wk31.');

        $inactivo = $this->articulo_de('FILTRO VIEJO', ['status' => 'inactive']);
        $this->describir($inactivo->id, 'Reemplaza al WK31');

        $respuesta = $this->consultar(['articulo' => 'WK31'])['articulos'][0];

        $this->assertSame([(int) $bien->id], array_map('intval', array_column($respuesta['lo_mencionan'], 'id')), 'WK31 no es WK3145, y el inactivo no cuenta.');
        $this->assertArrayNotHasKey('como_vincular', $respuesta['lo_mencionan'][0], 'Una mención es una aclaración, nunca un vínculo.');

        // Un año no es un código.
        $anio = $this->articulo_de('ARTICULO 2000', ['provider_code' => '2000']);
        $this->describir($this->articulo_de('Modelo del año')->id, 'Fabricado en el año 2000');

        $this->assertSame([], $this->consultar(['articulo' => '2000'])['articulos'][0]['lo_mencionan']);

        // Sólo el código que se pidió: los de referencia no se buscan.
        $beta = $this->articulo_de('BETA', ['provider_code' => 'BETA7']);
        $this->codigo_de($beta->id, 'REF-9981X');
        $this->describir($this->articulo_de('Nombra la referencia')->id, 'Sirve como REF-9981X');

        $this->assertSame([], $this->consultar(['articulo' => 'BETA7'])['articulos'][0]['lo_mencionan']);

        // Un equivalente inactivo no se ofrece.
        $c = $this->articulo_de('CON EQUIVALENTE', ['provider_code' => 'CE100']);
        $this->codigo_de($c->id, 'EQ-C1');
        $viejo = $this->articulo_de('EQUIVALENTE INACTIVO', ['status' => 'inactive']);
        $this->codigo_de($viejo->id, 'EQ-C1');

        $this->assertSame([], $this->consultar(['articulo' => 'CE100'])['articulos'][0]['equivalentes']);
        $this->assertNotNull($a);
        $this->assertNotNull($anio);
    }

    // =====================================================================
    // H9 — la nota de consumidor final
    // =====================================================================

    const NOTA_CF = 'ya dijo que va a Consumidor Final';

    /**
     * H9: sólo viaja cuando «consumidor final» fue el destinatario de la carga, y ningún mensaje posterior empieza una carga nueva ni nombra a
     * otro. Contestarle al asistente que preguntó el cliente también cuenta.
     *
     * @test
     */
    public function h9_la_nota_de_consumidor_final_es_para_el_destinatario_de_una_carga()
    {
        $no_viaja = [
            'una consulta de ventas y después otro pedido' => [['user', 'Pasame las ventas de consumidor final de hoy'], ['assistant', 'Hoy hubo 3.'], ['user', 'Armame un presupuesto de 10 chapas']],
            'después otro cliente'                         => [['user', 'Presupuesto a nombre de consumidor final'], ['assistant', 'Lo armo. ¿Lo registro?'], ['user', 'Mejor para Juan Perez']],
            'cambiado a otro cliente'                      => [['user', 'Presupuesto para consumidor final de 3 palos'], ['assistant', 'Lo armo.'], ['user', 'Cambialo a Ferretería López']],
            'después empieza una carga nueva'              => [['user', 'Presupuesto a nombre de consumidor final'], ['assistant', 'Listo.'], ['user', 'Ahora armame otro presupuesto de 3 palos']],
        ];

        foreach ($no_viaja as $descripcion => $historial) {

            list($conversation, $assistant) = $this->conversacion($historial);

            $this->assertStringNotContainsString(self::NOTA_CF, $this->lo_que_viaja($conversation, $assistant), 'Caso «' . $descripcion . '».');
        }

        $viaja = [
            'para consumidor final'                 => [['user', 'Armame un presupuesto de 3 palos para consumidor final'], ['assistant', 'Va.'], ['user', 'Poné cuatro palos']],
            'contestando la pregunta del asistente' => [['user', 'Armame un presupuesto de 3 palos'], ['assistant', '¿A nombre de quién lo hago?'], ['user', 'Consumidor final']],
            'ponele consumidor final'               => [['user', 'Falta el cliente'], ['assistant', '¿Cuál es el cliente?'], ['user', 'Ponele consumidor final y pasame en PDF.']],
        ];

        foreach ($viaja as $descripcion => $historial) {

            list($conversation, $assistant) = $this->conversacion($historial);

            $this->assertStringContainsString(self::NOTA_CF, $this->lo_que_viaja($conversation, $assistant), 'Caso «' . $descripcion . '».');
        }
    }

    // =====================================================================
    // H10 — el emoji que puede ser un sí
    // =====================================================================

    /**
     * H10: «👍» después de «Si querés, te paso el Excel…» puede ser un sí: la nota dice qué hacer en cada caso y no manda a «no volver a consultar».
     *
     * @test
     */
    public function h10_el_emoji_despues_de_un_ofrecimiento_puede_ser_un_si()
    {
        list($conversation, $assistant) = $this->conversacion([
            ['user', 'Cuántos clavos tengo'],
            ['assistant', 'Tenés 340 clavos de 2 pulgadas. Si querés, te paso el Excel con todos los clavos.'],
            ['user', '👍'],
        ]);

        $viaja = $this->lo_que_viaja($conversation, $assistant);

        $this->assertStringContainsString('es un acuse', $viaja);
        $this->assertStringContainsString('si aceptó tu ofrecimiento y no falta ningún dato, hacelo', $viaja);
        $this->assertStringContainsString('si falta, pedí sólo', $viaja);
        $this->assertStringNotContainsString('no vuelvas a consultar', $viaja);
    }
}
