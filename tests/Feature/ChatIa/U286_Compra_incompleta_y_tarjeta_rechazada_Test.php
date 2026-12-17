<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ConfianzaDelAgenteIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ProviderOrder;
use App\Models\ProviderOrderStatus;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;

/**
 * Misión asistente-diario-20261216 — T2 / S10 y S9.
 *
 * S10 (Ferre Total, conversación 189, mensajes 1204-1205): el asistente ofreció «activarle la cuenta corriente» a una
 * compra. `PUT api/provider-order/{id}` está disponible como acción de pantalla y guarda el FORMULARIO ENTERO: sin
 * `provider_id` deja la compra sin proveedor y sin `articles` corre `sync([])`, que le saca TODOS los artículos.
 * Un «sí» a esa oferta podía dejar vacía la compra N° 1522. Se frena al proponer y otra vez al ejecutar (una tarjeta
 * vieja con ese cuerpo no puede dañar).
 *
 * S9 (San Cayetano, conversación 127, mensajes 389-392): con la venta del Éccole esperando, Ernesto dijo «Disculpa,
 * tampoco registré eso. Registrame una zapatilla de la marca Superbomb». No había zapatilla, y la tarjeta del Éccole
 * quedó pendiente sin que el asistente lo dijera ni la diera de baja. El servidor decide el MOMENTO (una nota en el
 * último mensaje de la persona con la tarjeta que sigue viva); que el modelo la cancele es consigna y no se prueba
 * acá. La nota nunca cancela nada sola.
 *
 * 🔴 Sin red. PHP 7.4.
 *
 * @group chat-ia
 */
class U286_Compra_incompleta_y_tarjeta_rechazada_Test extends EmpresaTestCase
{
    use OtorgaAgentesIa;

    /** @var User */
    protected $dueno;

    /** @var string|null */
    protected $confianza_original = null;

    /** @var array<string,mixed> Los campos del dueño que el test toca y se restauran. */
    protected $dueno_original = [];

    /** @var \App\Models\ProviderOrder */
    protected $compra;

    /** @var array<int,\App\Models\Article> */
    protected $articulos_de_la_compra = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.deepseek.api_key'        => 'clave-de-prueba-u286',
            'services.deepseek.model'          => 'deepseek-general-u286',
            'services.deepseek.model_agil'     => 'deepseek-flash-u286',
            'services.deepseek.model_profundo' => 'deepseek-pro-u286',
            'broadcasting.default'             => 'null',
        ]);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->dueno_original = [
            'agente_confianza'    => $this->dueno->agente_confianza,
            'agente_proveedor'    => $this->dueno->agente_proveedor,
            'agente_pensamiento'  => $this->dueno->agente_pensamiento,
        ];

        $this->otorgar_agentes_ia($this->dueno);

        // En «cauteloso» toda propuesta de pantalla deja tarjeta.
        User::where('id', $this->dueno->id)->update([
            'agente_confianza'   => ConfianzaDelAgenteIaHelper::CAUTELOSO,
            'agente_proveedor'   => 'deepseek',
            'agente_pensamiento' => 'agil',
        ]);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update($this->dueno_original);

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture de la compra
    // ---------------------------------------------------------------------

    /**
     * El estado de compra por NOMBRE (nunca por id).
     *
     * @param  string  $nombre
     * @return \App\Models\ProviderOrderStatus
     */
    protected function estado_de_compra($nombre)
    {
        return ProviderOrderStatus::firstOrCreate(['name' => $nombre]);
    }

    /**
     * La compra N° 1522 del caso: proveedor «Buenos Aires», En proceso y dos artículos.
     *
     * @return void
     */
    protected function armar_la_compra()
    {
        $this->compra = ProviderOrder::create([
            'provider_id'              => $this->proveedor(TestingFerreteriaSeeder::PROVIDER_BSAS)->id,
            'user_id'                  => $this->dueno->id,
            'provider_order_status_id' => $this->estado_de_compra('En proceso')->id,
        ]);

        foreach (['zz-u286 Artículo uno', 'zz-u286 Artículo dos'] as $nombre) {

            $articulo = Article::create(['name' => $nombre, 'user_id' => $this->dueno->id, 'status' => 'active']);

            $this->compra->articles()->attach($articulo->id, ['amount' => 1, 'cost' => 100]);

            $this->articulos_de_la_compra[] = $articulo;
        }
    }

    /**
     * El cuerpo COMPLETO de la compra, como lo manda el formulario de Compras al guardar.
     *
     * @param  array  $cambios  Lo que se pisa.
     * @return array
     */
    protected function cuerpo_completo(array $cambios = [])
    {
        $articulos = [];

        foreach ($this->articulos_de_la_compra as $articulo) {
            $articulos[] = ['id' => (int) $articulo->id, 'pivot' => ['amount' => 1, 'cost' => 100]];
        }

        return array_merge([
            'provider_id'              => (int) $this->compra->provider_id,
            'provider_order_status_id' => (int) $this->compra->provider_order_status_id,
            'articles'                 => $articulos,
        ], $cambios);
    }

    /**
     * Una conversación con su pedido y el assistant pendiente.
     *
     * @param  string  $pedido
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Propone un `PUT api/provider-order/...` como lo haría el modelo.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  string  $ruta
     * @param  array  $parametros
     * @param  array  $cuerpo
     * @return array
     */
    protected function proponer_put($conversation, $assistant, $ruta, array $parametros, array $cuerpo)
    {
        $resultado = HerramientasDeCarga::ejecutar('proponer_accion_de_pantalla', [
            'metodo'      => 'PUT',
            'ruta'        => $ruta,
            'parametros'  => $parametros,
            'cuerpo'      => $cuerpo,
            'descripcion' => 'Activar la cuenta corriente de la compra',
        ], $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'La herramienta devolvió una falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /**
     * Afirma que la compra quedó como estaba: mismo proveedor y sus dos artículos.
     *
     * @param  string  $motivo
     * @return void
     */
    protected function assertCompraIntacta($motivo)
    {
        $compra = ProviderOrder::find($this->compra->id);

        $this->assertSame((int) $this->compra->provider_id, (int) $compra->provider_id, $motivo . ': la compra perdió el proveedor.');
        $this->assertSame(2, $compra->articles()->count(), $motivo . ': la compra perdió artículos.');
    }

    // =====================================================================
    // CA11 — una compra no se guarda incompleta
    // =====================================================================

    /**
     * 🔴 CA11 (a): el caso del informe. `PUT` de una compra con 2 artículos y el cuerpo `{generate_current_acount: 1}`
     * → error claro, sin tarjeta, y la compra conserva proveedor y artículos.
     *
     * @test
     */
    public function una_compra_no_se_guarda_incompleta()
    {
        $this->armar_la_compra();

        list($conversation, $assistant) = $this->conversacion('Sí, activale la cuenta corriente a la compra');

        $respuesta = $this->proponer_put($conversation, $assistant, 'api/provider-order/{provider_order}', ['provider_order' => (int) $this->compra->id], ['generate_current_acount' => 1]);

        $this->assertFalse(!empty($respuesta['ok']), json_encode($respuesta));
        $this->assertStringContainsString('No cambié nada', (string) $respuesta['error'], json_encode($respuesta));
        $this->assertStringContainsString('Compras', (string) $respuesta['error'], json_encode($respuesta));
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'No tiene que quedar tarjeta.');
        $this->assertCompraIntacta('Proponer');
    }

    /**
     * CA11 (b): el freno no depende de cómo llegue el id ni de cómo venga roto el cuerpo: el id como texto, escrito en
     * la ruta, con otro nombre de parámetro; `articles` en null, vacío o que no es una lista; `provider_id` en null,
     * en 0 o vacío; pasar a «Recibido» sólo con el estado.
     *
     * @test
     */
    public function el_freno_vale_para_cualquier_forma_del_id_y_del_cuerpo_roto()
    {
        $this->armar_la_compra();

        $id = (int) $this->compra->id;

        $recibido = (int) $this->estado_de_compra('Recibido')->id;

        $casos = [
            'id como texto'                  => ['api/provider-order/{provider_order}', ['provider_order' => (string) $id], ['generate_current_acount' => 1]],
            'id escrito en la ruta'          => ['api/provider-order/' . $id, [], ['generate_current_acount' => 1]],
            'id con otro nombre de param'    => ['api/provider-order/{id}', ['id' => $id], ['generate_current_acount' => 1]],
            'articles en null'               => ['api/provider-order/{provider_order}', ['provider_order' => $id], $this->cuerpo_completo(['articles' => null])],
            'articles vacío'                 => ['api/provider-order/{provider_order}', ['provider_order' => $id], $this->cuerpo_completo(['articles' => []])],
            'articles que no es una lista'   => ['api/provider-order/{provider_order}', ['provider_order' => $id], $this->cuerpo_completo(['articles' => 'los mismos'])],
            'sin articles'                   => ['api/provider-order/{provider_order}', ['provider_order' => $id], ['provider_id' => (int) $this->compra->provider_id, 'generate_current_acount' => 1]],
            'provider_id en null'            => ['api/provider-order/{provider_order}', ['provider_order' => $id], $this->cuerpo_completo(['provider_id' => null])],
            'provider_id en 0'               => ['api/provider-order/{provider_order}', ['provider_order' => $id], $this->cuerpo_completo(['provider_id' => 0])],
            'provider_id vacío'              => ['api/provider-order/{provider_order}', ['provider_order' => $id], $this->cuerpo_completo(['provider_id' => ''])],
            'sin provider_id'                => ['api/provider-order/{provider_order}', ['provider_order' => $id], array_diff_key($this->cuerpo_completo(), ['provider_id' => 1])],
            'a Recibido sólo con el estado'  => ['api/provider-order/{provider_order}', ['provider_order' => $id], ['provider_order_status_id' => $recibido]],
        ];

        foreach ($casos as $descripcion => $caso) {

            list($conversation, $assistant) = $this->conversacion('Sí, dale');

            $respuesta = $this->proponer_put($conversation, $assistant, $caso[0], $caso[1], $caso[2]);

            $this->assertFalse(!empty($respuesta['ok']), 'Caso «' . $descripcion . '» no se frenó: ' . json_encode($respuesta));
            $this->assertStringContainsString('No cambié nada', (string) $respuesta['error'], 'Caso «' . $descripcion . '»: ' . json_encode($respuesta));
            $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Caso «' . $descripcion . '» dejó tarjeta.');
            $this->assertCompraIntacta('Caso «' . $descripcion . '»');
        }
    }

    /**
     * CA11 (c): una tarjeta vieja —armada cuando esto no se frenaba— con el cuerpo incompleto también se frena al
     * ejecutar: 422 y la compra intacta.
     *
     * @test
     */
    public function una_tarjeta_vieja_con_el_cuerpo_incompleto_se_frena_al_ejecutar()
    {
        $this->armar_la_compra();

        list($conversation, $assistant) = $this->conversacion('Guardá la compra como está');

        $respuesta = $this->proponer_put($conversation, $assistant, 'api/provider-order/{provider_order}', ['provider_order' => (int) $this->compra->id], $this->cuerpo_completo());

        $this->assertTrue(!empty($respuesta['ok']), 'Con el cuerpo completo arma la tarjeta: ' . json_encode($respuesta));

        // La tarjeta como la habría dejado la versión anterior: sólo el dato suelto.
        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        $datos = $accion->datos;
        $datos['cuerpo'] = ['generate_current_acount' => 1];
        $accion->datos = $datos;
        $accion->save();

        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        $http = $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $accion->id . '/confirmar');

        $http->assertStatus(422);

        $this->assertStringContainsString('No cambié nada', (string) json_encode($http->json(), JSON_UNESCAPED_UNICODE));
        $this->assertCompraIntacta('Ejecutar');
    }

    /**
     * CA11 (control): con el cuerpo completo arma la tarjeta como hoy. Y la compra de OTRO comercio sigue sin poder
     * tocarse con ningún cuerpo.
     *
     * @test
     */
    public function con_el_cuerpo_completo_arma_tarjeta_y_la_compra_ajena_no_se_toca()
    {
        $this->armar_la_compra();

        list($conversation, $assistant) = $this->conversacion('Activá la cuenta corriente y guardala');

        $completo = $this->proponer_put($conversation, $assistant, 'api/provider-order/{provider_order}', ['provider_order' => (int) $this->compra->id], $this->cuerpo_completo(['generate_current_acount' => 1]));

        $this->assertTrue(!empty($completo['ok']), json_encode($completo));
        $this->assertSame(1, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());

        $otro = User::create([
            'name'     => 'Otro comercio u286',
            'email'    => 'otro-u286-' . uniqid() . '@test.local',
            'password' => bcrypt('secreto'),
        ]);

        $ajena = ProviderOrder::create([
            'provider_id'              => $this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO)->id,
            'user_id'                  => $otro->id,
            'provider_order_status_id' => $this->estado_de_compra('En proceso')->id,
        ]);

        list($conversation_2, $assistant_2) = $this->conversacion('Guardala');

        $rechazada = $this->proponer_put($conversation_2, $assistant_2, 'api/provider-order/{provider_order}', ['provider_order' => (int) $ajena->id], ['provider_id' => (int) $ajena->provider_id, 'articles' => []]);

        $this->assertFalse(!empty($rechazada['ok']), json_encode($rechazada));
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation_2->id)->count());
    }

    // =====================================================================
    // CA12 — la tarjeta que la persona rechazó, en la nota
    // =====================================================================

    /**
     * El cuerpo del último mensaje de la persona tal como viajó al modelo (con las notas del servidor).
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @return string
     */
    protected function lo_que_viaja_como_ultimo_mensaje($conversation, $assistant)
    {
        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'model'       => 'lo-que-diga-el-proveedor',
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => 'Listo.']],
                'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
            ], 200),
            '*' => Http::response(['error' => 'host sin stub'], 500),
        ]);

        (new AsistenteIaService())->responder($conversation, $assistant);

        $cuerpo = null;

        foreach (Http::recorded() as $par) {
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

    /**
     * Una tarjeta de venta del Éccole, como la del mensaje 390.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $mensaje
     * @param  string  $estado
     * @param  int  $minutos  Hace cuánto se armó.
     * @return AiMessageAction
     */
    protected function tarjeta_del_eccole($conversation, $mensaje, $estado = AiMessageAction::ESTADO_PROPUESTA, $minutos = 2)
    {
        $tarjeta = AiMessageAction::create([
            'ai_conversation_id' => $conversation->id,
            'user_id'            => $this->dueno->id,
            'auth_user_id'       => $this->dueno->id,
            'ai_message_id'      => $mensaje->id,
            'tipo'               => AiMessageAction::TIPO_VENTA,
            'clave'              => 'venta:u286:' . uniqid(),
            'estado'             => $estado,
            'datos'              => ['payload' => []],
            'presentacion'       => [
                'titulo'    => 'Venta a cuenta corriente',
                'renglones' => [['etiqueta' => 'Artículo', 'valor' => '1 × ECCOLE® 9G']],
            ],
        ]);

        DB::table('ai_message_actions')->where('id', $tarjeta->id)->update(['created_at' => Carbon::now()->subMinutes($minutos)]);

        return $tarjeta;
    }

    /**
     * La escena 388-391: el asistente dejó la venta del Éccole esperando y la persona escribe `$pedido`.
     *
     * @param  string  $pedido
     * @param  string  $canal
     * @param  string  $estado  Estado de la tarjeta.
     * @param  int  $minutos  Antigüedad de la tarjeta.
     * @return array{0: AiConversation, 1: AiMessage, 2: AiMessageAction}
     */
    protected function escena_del_eccole($pedido, $canal = AiMessage::CANAL_WHATSAPP, $estado = AiMessageAction::ESTADO_PROPUESTA, $minutos = 2)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'No, no, mejor registra un École, del grande.', 'estado' => 'listo', 'canal' => $canal]);

        $propuso = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'contenido'            => 'Cambio la propuesta del pegatodo por el ÉCCOLE del grande: 1 × ECCOLE® 9G a $6.158. ¿Lo registro?',
            'estado'               => 'listo',
            'acciones_habilitadas' => true,
            'canal'                => $canal,
        ]);

        $tarjeta = $this->tarjeta_del_eccole($conversation, $propuso, $estado, $minutos);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo', 'canal' => $canal]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
            'canal'                => $canal,
        ]);

        return [$conversation, $assistant, $tarjeta];
    }

    /** El pedido textual del mensaje 391. */
    const PEDIDO_DEL_391 = 'Disculpa, tampoco registré eso. Registrame una zapatilla de la marca Superbomb.';

    /**
     * 🔴 CA12 (a): con la venta esperando y «Disculpa, tampoco registré eso. Registrame una zapatilla…», el último
     * mensaje que viaja al modelo lleva la nota con el id de la tarjeta que sigue esperando y la consigna de darla
     * de baja con `cancelar_carga_pendiente`. El servidor no cancela nada solo.
     *
     * @test
     */
    public function la_tarjeta_rechazada_viaja_en_la_nota()
    {
        list($conversation, $assistant, $tarjeta) = $this->escena_del_eccole(self::PEDIDO_DEL_391);

        $viaja = $this->lo_que_viaja_como_ultimo_mensaje($conversation, $assistant);

        $this->assertStringContainsString('sigue esperando la decisión', $viaja, 'Tiene que viajar la nota de la tarjeta viva.');
        $this->assertMatchesRegularExpression('/\b' . $tarjeta->id . '\b/', $viaja, 'La nota nombra la tarjeta por su id.');
        $this->assertStringContainsString('cancelar_carga_pendiente', $viaja);
        $this->assertStringContainsString('ECCOLE', $viaja, 'La nota dice cuál es: el primer renglón de la tarjeta.');
        $this->assertStringContainsString(self::PEDIDO_DEL_391, $viaja, 'El texto de la persona viaja intacto.');

        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::find($tarjeta->id)->estado, 'La nota no cancela: lo decide el modelo.');
    }

    /**
     * CA12 (b): la nota NO viaja con una pregunta, sin tarjetas vivas, con una tarjeta ya resuelta o de hace más de
     * 30 minutos, ni en el chat de pantalla. Cada caso exige que el turno llame al modelo. El «Sí» de WhatsApp (que
     * confirma) se prueba aparte, porque ese turno ya no llega al modelo.
     *
     * @test
     */
    public function la_nota_no_viaja_cuando_no_corresponde()
    {
        $casos = [
            'una pregunta'                  => ['¿Cuánto me debe Juan?', AiMessage::CANAL_WHATSAPP, AiMessageAction::ESTADO_PROPUESTA, 2],
            'tarjeta ya confirmada'         => [self::PEDIDO_DEL_391, AiMessage::CANAL_WHATSAPP, AiMessageAction::ESTADO_CONFIRMADA, 2],
            'tarjeta ya cancelada'          => [self::PEDIDO_DEL_391, AiMessage::CANAL_WHATSAPP, AiMessageAction::ESTADO_CANCELADA, 2],
            'tarjeta de hace 40 minutos'    => [self::PEDIDO_DEL_391, AiMessage::CANAL_WHATSAPP, AiMessageAction::ESTADO_PROPUESTA, 40],
            'chat de pantalla'              => [self::PEDIDO_DEL_391, AiMessage::CANAL_SISTEMA, AiMessageAction::ESTADO_PROPUESTA, 2],
        ];

        foreach ($casos as $descripcion => $caso) {

            list($conversation, $assistant) = $this->escena_del_eccole($caso[0], $caso[1], $caso[2], $caso[3]);

            $viaja = $this->lo_que_viaja_como_ultimo_mensaje($conversation, $assistant);

            $this->assertStringNotContainsString('sigue esperando la decisión', $viaja, 'Caso «' . $descripcion . '»: no tiene que viajar la nota.');
        }
    }

    /**
     * CA12 (b'): el «Sí» de WhatsApp que intenta resolver la tarjeta viva se contesta desde el resultado, sin llamar
     * al modelo: no sale ninguna llamada y, por lo tanto, tampoco viaja la nota de la tarjeta rechazada. Que la venta
     * se registre de verdad lo cubre `ConfirmacionesWhatsAppSinModeloTest`; acá el fixture tiene el payload vacío y
     * la confirmación puede dar un error determinista, y el turno igual tiene que cerrarse sin el modelo.
     *
     * @test
     */
    public function el_si_de_whatsapp_no_llama_al_modelo_ni_manda_la_nota()
    {
        list($conversation, $assistant) = $this->escena_del_eccole('Sí', AiMessage::CANAL_WHATSAPP, AiMessageAction::ESTADO_PROPUESTA, 2);

        Http::fake([
            '*' => Http::response(['error' => 'el turno no debería salir a la red'], 500),
        ]);

        $respuesta = (new AsistenteIaService())->responder($conversation, $assistant);

        Http::assertNothingSent();

        /*
         * `responder` devuelve el texto y no lo guarda (lo persiste el job): la fila pendiente no sirve para
         * afirmar nada, se mira lo que el servicio retornó.
         */
        $this->assertIsString($respuesta);
        $this->assertNotSame('', trim($respuesta), 'El «Sí» se contesta desde el resultado, con un texto.');
        $this->assertStringNotContainsString('sigue esperando la decisión', $respuesta, 'El «Sí» no lleva la nota de la tarjeta rechazada.');
    }

    /**
     * CA12 (c): sin ninguna tarjeta en la charla, y en el turno SIGUIENTE (cuando el último mensaje del asistente ya
     * no dejó tarjeta, aunque la vieja siga esperando), tampoco hay nota: no se repite turno tras turno.
     *
     * @test
     */
    public function la_nota_no_se_repite_en_el_turno_siguiente_ni_sin_tarjetas()
    {
        list($conversation, $assistant) = $this->escena_del_eccole(self::PEDIDO_DEL_391);

        $this->lo_que_viaja_como_ultimo_mensaje($conversation, $assistant);

        // El asistente contestó (sin tarjeta nueva): la del Éccole sigue esperando, pero es del turno anterior.
        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Dale, gracias igual.', 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);

        $siguiente = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

        $viaja = $this->lo_que_viaja_como_ultimo_mensaje($conversation, $siguiente);

        $this->assertStringNotContainsString('sigue esperando la decisión', $viaja, 'En el turno siguiente la nota no se repite.');

        // Una charla sin ninguna tarjeta.
        list($sin_tarjetas, $assistant_sin) = $this->conversacion(self::PEDIDO_DEL_391);

        $this->assertStringNotContainsString('sigue esperando la decisión', $this->lo_que_viaja_como_ultimo_mensaje($sin_tarjetas, $assistant_sin));
    }
}
