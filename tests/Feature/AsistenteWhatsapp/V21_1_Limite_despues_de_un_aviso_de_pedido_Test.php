<?php

namespace Tests\Feature\AsistenteWhatsapp;

use App\Http\Controllers\Helpers\asistente_ia\AvisosDelDuenoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\TopeDeTokensHelper;
use App\Jobs\ResponderMensajeChatIaJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiTokenUsage;
use App\Models\Article;
use App\Models\Buyer;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Misión asistente-diario-20261221 — TESTS DE ACEPTACIÓN (CA1 a CA8): cuando el dueño contesta un aviso de pedido de
 * la tienda con el plan de IA agotado, el texto del límite aclara que los avisos de pedidos siguen llegando.
 *
 * EL CASO REAL (Truvari): el aviso de un pedido decía una cosa, el dueño contestó «Quiero que me sigan llegando así los
 * pedidos que ingresan» y recibió sólo «Llegaste al límite de tu plan de este mes. Escribinos para ampliarlo.», que se lee
 * como «se cortaron los avisos». Los avisos de pedidos no usan IA y siguen saliendo.
 *
 * Todo pasa por el endpoint real (POST api/admin-sync/asistente/mensajes). Los avisos se sellan por el camino real del
 * admin (recordatorios-pendientes + recordatorios/avisado), que deja el AiAvisoDelAsistente y el mensaje en la
 * conversación del dueño. Sin red ni cola.
 *
 * Reloj fijo (RecordatoriosTestCase): viernes 16/10/2026 a las 10:30.
 *
 * PHP 7.4: sin match, sin el operador nullsafe, sin str_contains, sin argumentos nombrados, sin union types.
 */
class V21_1_Limite_despues_de_un_aviso_de_pedido_Test extends RecordatoriosTestCase
{
    /** La aclaración que se agrega al texto del límite (literal a propósito: el test no depende de la constante). */
    const ACLARACION = 'Los avisos de pedidos de la tienda no usan ese saldo: te siguen llegando igual.';

    /** Las horas fijas del resumen de pedidos. */
    const HORAS = '08:00,10:00,16:00,22:00';

    protected function setUp(): void
    {
        parent::setUp();

        // Nada sale a la red ni a la cola: cualquier llamada a un proveedor de IA es un fallo del test.
        config(['services.deepseek.api_key' => 'clave-de-prueba-v21-1']);
        Http::fake(['*' => Http::response(['error' => 'sin red en los tests'], 500)]);
        Queue::fake();
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * Deja el tope mensual de tokens superado para un dueño.
     *
     * @param  \App\Models\User  $dueno
     * @return void
     */
    protected function superar_el_tope_mensual(User $dueno)
    {
        $dueno->plan_ia_tope_tokens_mensual = 1000;
        $dueno->save();

        AiTokenUsage::create([
            'user_id'                     => $dueno->id,
            'auth_user_id'                => $dueno->id,
            'proceso'                     => TopeDeTokensHelper::PROCESO_CHAT,
            'proveedor'                   => 'deepseek',
            'modelo'                      => 'deepseek-flash',
            'input_tokens'                => 5000,
            'output_tokens'               => 100,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
            'created_at'                  => Carbon::now(),
            'updated_at'                  => Carbon::now(),
        ]);

        $this->assertTrue(TopeDeTokensHelper::estado(User::find($dueno->id))['supero'], 'Fixture: el tope mensual tiene que estar superado.');
    }

    /**
     * Deja el tope diario de interacciones superado: el consumo cuelga de una respuesta del asistente de la conversación
     * dada (así no aparece una conversación nueva que cambie cuál es la vigente).
     *
     * @param  \App\Models\User  $dueno
     * @param  \App\Models\AiMessage  $respuesta
     * @return void
     */
    protected function superar_el_tope_diario(User $dueno, AiMessage $respuesta)
    {
        $dueno->plan_ia_tope_interacciones_diarias = 1;
        $dueno->save();

        AiTokenUsage::create([
            'user_id'                     => $dueno->id,
            'auth_user_id'                => $dueno->id,
            'proceso'                     => TopeDeTokensHelper::PROCESO_CHAT,
            'proveedor'                   => 'deepseek',
            'modelo'                      => 'deepseek-flash',
            'input_tokens'                => 10,
            'output_tokens'               => 10,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
            'ai_conversation_id'          => $respuesta->ai_conversation_id,
            'referencia_id'               => $respuesta->id,
            'created_at'                  => Carbon::now(),
            'updated_at'                  => Carbon::now(),
        ]);

        $estado = TopeDeTokensHelper::estado(User::find($dueno->id));

        $this->assertTrue($estado['supero'], 'Fixture: el tope diario tiene que estar superado.');
        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE_DIARIO, TopeDeTokensHelper::mensaje_limite($estado), 'Fixture: el que corta es el diario.');
    }

    /**
     * Prende los avisos de un dueño. Sin cursor dado, arranca donde arranca la tarjeta (el id más alto de la tabla).
     *
     * @param  \App\Models\User  $dueno
     * @param  array  $columnas
     * @return void
     */
    protected function preferencias_de(User $dueno, array $columnas)
    {
        if (isset($columnas['agente_aviso_pedidos']) && !array_key_exists('agente_aviso_pedidos_cursor', $columnas)) {
            $columnas['agente_aviso_pedidos_cursor'] = AvisosDelDuenoIaHelper::ultimo_id('orders');
        }

        if (!empty($columnas['agente_aviso_stock_cero']) && !array_key_exists('agente_aviso_stock_cursor', $columnas)) {
            $columnas['agente_aviso_stock_cursor'] = AvisosDelDuenoIaHelper::ultimo_id('stock_movements');
        }

        DB::table('users')->where('id', $dueno->id)->update($columnas);
    }

    /**
     * Un dueño nuevo con la extensión de Agentes de IA y su comprador.
     *
     * @return array{0: \App\Models\User, 1: \App\Models\Buyer}
     */
    protected function dueno_con_comprador()
    {
        $dueno = User::create([
            'name'         => 'Comercio V21 ' . uniqid(),
            'company_name' => 'Comercio V21',
            'email'        => 'v21-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->dar_extension(self::SLUG_ASISTENTE, $dueno);

        return [$dueno, $this->comprador_de($dueno)];
    }

    /**
     * Un comprador de la tienda de ese dueño.
     *
     * @param  \App\Models\User  $dueno
     * @return \App\Models\Buyer
     */
    protected function comprador_de(User $dueno)
    {
        return Buyer::create([
            'name'    => 'Gabriel',
            'surname' => 'Domínguez',
            'email'   => 'comprador-v21-' . uniqid() . '@testing.local',
            'user_id' => $dueno->id,
        ]);
    }

    /**
     * Un pedido de la tienda con un renglón, creado a esa hora.
     *
     * @param  \App\Models\User  $dueno
     * @param  \App\Models\Buyer  $comprador
     * @param  int  $num
     * @param  string  $creado_a
     * @return \App\Models\Order
     */
    protected function pedido_de(User $dueno, Buyer $comprador, $num, $creado_a)
    {
        Carbon::setTestNow(Carbon::parse($creado_a));

        $estado = OrderStatus::first();

        $pedido = Order::create([
            'num'             => $num,
            'status'          => 'unconfirmed',
            'deliver'         => 0,
            'buyer_id'        => $comprador->id,
            'order_status_id' => is_null($estado) ? 1 : $estado->id,
            'user_id'         => $dueno->id,
            'total'           => 0,
        ]);

        $articulo = Article::create(['name' => 'Vino V21 ' . $num, 'user_id' => $dueno->id, 'status' => 'active']);
        $pedido->articles()->attach($articulo->id, ['price' => 1000, 'amount' => 1]);

        Carbon::setTestNow(Carbon::parse(self::AHORA));

        return $pedido->fresh();
    }

    /**
     * Un artículo sin stock con su movimiento (el aviso de stock cero).
     *
     * @param  \App\Models\User  $dueno
     * @param  string  $nombre
     * @return void
     */
    protected function sin_stock_de(User $dueno, $nombre)
    {
        $articulo = Article::create(['name' => $nombre, 'user_id' => $dueno->id, 'status' => 'active']);
        DB::table('articles')->where('id', $articulo->id)->update(['stock' => 0]);

        DB::table('stock_movements')->insert([
            'article_id'       => $articulo->id,
            'user_id'          => $dueno->id,
            'concepto'         => 'Venta',
            'amount'           => -3,
            'stock_resultante' => 0,
            'created_at'       => '2026-10-16 10:10:00',
            'updated_at'       => '2026-10-16 10:10:00',
        ]);
    }

    /**
     * Sella por el camino real del admin el único aviso propio que toca ahora (recordatorios-pendientes y
     * recordatorios/avisado) y devuelve su mensaje en la conversación del dueño.
     *
     * @param  string  $prefijo_esperado  Prefijo del id del aviso (para fallar con claridad si el fixture no armó el aviso).
     * @param  string|null  $wamid  El wamid con el que lo mandó el admin; null o '' = sin wamid.
     * @return \App\Models\AiMessage
     */
    protected function sellar_el_aviso($prefijo_esperado, $wamid = 'wamid.AVISO.V21')
    {
        $respuesta = $this->pendientes();
        $respuesta->assertStatus(200);

        $propios = [];

        foreach ($respuesta->json('recordatorios') as $item) {

            if (AvisosDelDuenoIaHelper::es_id_propio($item['id'])) {
                $propios[] = $item;
            }
        }

        $this->assertCount(1, $propios, 'Fixture: tiene que haber un único aviso propio para sellar.');
        $this->assertStringStartsWith($prefijo_esperado, $propios[0]['id'], 'Fixture: el aviso es del tipo esperado.');

        $this->avisado($propios[0]['id'], $wamid)->assertStatus(200);

        $mensaje = AiMessage::where('rol', 'assistant')
            ->where('contenido', $propios[0]['texto'])
            ->orderBy('id', 'DESC')
            ->first();

        $this->assertNotNull($mensaje, 'Fixture: el aviso sellado dejó su mensaje en la conversación del dueño.');

        return $mensaje;
    }

    /**
     * La escena del caso real: pedido «al toque» avisado y sellado. Devuelve el mensaje del aviso.
     *
     * @param  string|null  $wamid
     * @return \App\Models\AiMessage
     */
    protected function aviso_de_pedido_al_toque($wamid = 'wamid.AVISO.V21')
    {
        $this->preferencias_de($this->comercio, ['agente_aviso_pedidos' => 'al_toque', 'agente_aviso_pedidos_desde' => '2026-10-16 09:00:00']);
        $this->pedido_de($this->comercio, $this->comprador_de($this->comercio), 71, '2026-10-16 10:05:00');

        return $this->sellar_el_aviso(AvisosDelDuenoIaHelper::PREFIJO_PEDIDO, $wamid);
    }

    /**
     * El dueño contesta (endpoint real). Devuelve la respuesta del asistente que quedó guardada.
     *
     * @param  string  $texto
     * @param  array  $extra
     * @return \App\Models\AiMessage
     */
    protected function contestar($texto = 'Quiero que me sigan llegando así los pedidos que ingresan.', array $extra = [])
    {
        $respuesta = $this->mandar(array_merge(['texto' => $texto, 'whatsapp_message_id' => 'wamid.V21.' . uniqid()], $extra));
        $respuesta->assertStatus(202);

        return AiMessage::findOrFail((int) $respuesta->json('ai_message_id'));
    }

    /**
     * El corte salió como corresponde: listo, sin llamar a la IA ni despachar el job.
     *
     * @param  \App\Models\AiMessage  $respuesta
     * @return void
     */
    protected function assertCortoSinIa(AiMessage $respuesta)
    {
        $this->assertSame('listo', (string) $respuesta->estado);

        Http::assertNothingSent();
        Queue::assertNotPushed(ResponderMensajeChatIaJob::class);
    }

    // ------------------------------------------------------------------------------------ CA1

    /**
     * 🔴 CA1: aviso de pedido «al toque» sellado, el dueño contesta con el tope mensual superado: el límite mensual y
     * la aclaración, en la misma conversación del aviso y sin despachar el job.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca1_tope_mensual_despues_de_un_aviso_de_pedido_aclara()
    {
        $aviso = $this->aviso_de_pedido_al_toque();
        $this->superar_el_tope_mensual($this->comercio);

        $respuesta = $this->contestar();

        $this->assertSame((int) $aviso->ai_conversation_id, (int) $respuesta->ai_conversation_id, 'Contesta en la conversación del aviso.');
        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE . "\n\n" . self::ACLARACION, (string) $respuesta->contenido);
        $this->assertCortoSinIa($respuesta);
    }

    // ------------------------------------------------------------------------------------ CA2

    /**
     * 🔴 CA2: lo mismo con el tope diario: el límite diario y la aclaración.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca2_tope_diario_despues_de_un_aviso_de_pedido_aclara()
    {
        $aviso = $this->aviso_de_pedido_al_toque();
        $this->superar_el_tope_diario($this->comercio, $aviso);

        $respuesta = $this->contestar();

        $this->assertSame((int) $aviso->ai_conversation_id, (int) $respuesta->ai_conversation_id);
        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE_DIARIO . "\n\n" . self::ACLARACION, (string) $respuesta->contenido);
        $this->assertCortoSinIa($respuesta);
    }

    // ------------------------------------------------------------------------------------ CA3

    /**
     * 🔴 CA3: el resumen de pedidos por hora también lleva la aclaración.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca3_resumen_de_pedidos_por_hora_tambien_aclara()
    {
        $this->preferencias_de($this->comercio, ['agente_aviso_pedidos' => 'horas', 'agente_aviso_pedidos_horas' => self::HORAS, 'agente_aviso_pedidos_desde' => '2026-10-16 07:00:00']);
        $this->pedido_de($this->comercio, $this->comprador_de($this->comercio), 72, '2026-10-16 09:45:00');

        $aviso = $this->sellar_el_aviso(AvisosDelDuenoIaHelper::PREFIJO_HORA);
        $this->superar_el_tope_mensual($this->comercio);

        $respuesta = $this->contestar('Ok, gracias');

        $this->assertSame((int) $aviso->ai_conversation_id, (int) $respuesta->ai_conversation_id);
        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE . "\n\n" . self::ACLARACION, (string) $respuesta->contenido);
        $this->assertCortoSinIa($respuesta);
    }

    // ------------------------------------------------------------------------------------ CA4

    /**
     * CA4 (no cambia, hoy ya pasa): con los avisos de pedidos apagados después del aviso, sólo el límite exacto (la
     * aclaración sería mentira: ya no le llegan).
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca4_con_los_avisos_de_pedidos_apagados_sale_solo_el_limite()
    {
        $this->aviso_de_pedido_al_toque();
        $this->preferencias_de($this->comercio, ['agente_aviso_pedidos' => 'apagado']);
        $this->superar_el_tope_mensual($this->comercio);

        $respuesta = $this->contestar();

        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE, (string) $respuesta->contenido);
        $this->assertCortoSinIa($respuesta);
    }

    // ------------------------------------------------------------------------------------ CA5

    /**
     * CA5 (no cambia, hoy ya pasa): si lo último del asistente es una respuesta común, sólo el límite.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca5_si_lo_ultimo_es_una_respuesta_comun_sale_solo_el_limite()
    {
        $aviso = $this->aviso_de_pedido_al_toque();
        $this->mensaje($aviso->conversation, 'assistant', 'listo', ['contenido' => 'Claro, te cuento cómo viene el día.']);
        $this->superar_el_tope_mensual($this->comercio);

        $respuesta = $this->contestar();

        $this->assertSame((int) $aviso->ai_conversation_id, (int) $respuesta->ai_conversation_id);
        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE, (string) $respuesta->contenido);
        $this->assertCortoSinIa($respuesta);
    }

    /**
     * CA5 (no cambia, hoy ya pasa): si lo último es un aviso de stock cero, sólo el límite (no es un aviso de pedido).
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca5_si_lo_ultimo_es_un_aviso_de_stock_sale_solo_el_limite()
    {
        $this->preferencias_de($this->comercio, ['agente_aviso_stock_cero' => 1, 'agente_aviso_stock_desde' => '2026-10-16 09:00:00']);
        $this->sin_stock_de($this->comercio, 'Aceite V21');

        $aviso = $this->sellar_el_aviso(AvisosDelDuenoIaHelper::PREFIJO_STOCK);
        $this->superar_el_tope_mensual($this->comercio);

        $respuesta = $this->contestar('Reponelo');

        $this->assertSame((int) $aviso->ai_conversation_id, (int) $respuesta->ai_conversation_id);
        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE, (string) $respuesta->contenido);
        $this->assertCortoSinIa($respuesta);
    }

    /**
     * 🔴 CA5: la aclaración sale una sola vez. En un segundo mensaje, lo último del asistente es el propio límite (ya
     * no es el aviso de pedido) y sale sólo el límite. El primero sí lleva la aclaración: eso lo vuelve rojo.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca5_en_el_segundo_mensaje_la_aclaracion_no_se_repite()
    {
        $aviso = $this->aviso_de_pedido_al_toque();
        $this->superar_el_tope_mensual($this->comercio);

        $primera = $this->contestar('Quiero que me sigan llegando así los pedidos que ingresan.');
        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE . "\n\n" . self::ACLARACION, (string) $primera->contenido, 'Fixture: el primero lleva la aclaración.');

        $segunda = $this->contestar('¿Y ahora?');

        $this->assertSame((int) $aviso->ai_conversation_id, (int) $segunda->ai_conversation_id);
        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE, (string) $segunda->contenido);
        $this->assertCortoSinIa($segunda);
    }

    // ------------------------------------------------------------------------------------ CA6

    /**
     * CA6 (no cambia, hoy ya pasa): un aviso sellado en OTRA conversación del dueño no cuenta: si el dueño contesta en
     * una conversación citada cuyo último mensaje del asistente tiene el mismo texto pero no es un aviso sellado ahí,
     * sólo el límite.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca6_un_aviso_de_otra_conversacion_no_cuenta()
    {
        $aviso = $this->aviso_de_pedido_al_toque();

        $otra = $this->conversacion_whatsapp(now()->addMinute());
        $this->mensaje($otra, 'assistant', 'listo', ['contenido' => $aviso->contenido]);

        $this->superar_el_tope_mensual($this->comercio);

        $respuesta = $this->contestar('Ok', ['ai_conversation_id' => $otra->id]);

        $this->assertSame((int) $otra->id, (int) $respuesta->ai_conversation_id, 'Fixture: contesta en la conversación citada.');
        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE, (string) $respuesta->contenido);
        $this->assertCortoSinIa($respuesta);
    }

    /**
     * CA6 (no cambia, hoy ya pasa): un aviso sellado de OTRO dueño no cuenta, aunque el texto sea idéntico.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca6_un_aviso_de_otro_dueno_no_cuenta()
    {
        // El otro dueño sella su aviso de pedido (camino real del helper, que es el que usa el endpoint).
        list($otro, $comprador_otro) = $this->dueno_con_comprador();
        $this->preferencias_de($otro, ['agente_aviso_pedidos' => 'al_toque', 'agente_aviso_pedidos_desde' => '2026-10-16 09:00:00']);
        $this->pedido_de($otro, $comprador_otro, 73, '2026-10-16 10:05:00');

        $avisos = AvisosDelDuenoIaHelper::pendientes(User::find($otro->id));
        $this->assertCount(1, $avisos, 'Fixture: el otro dueño tiene su aviso.');
        $this->assertTrue(AvisosDelDuenoIaHelper::marcar(User::find($otro->id), $avisos[0]['item']['id'], 'wamid.OTRO.V21'));

        // El dueño de la instancia tiene, en su conversación, un mensaje con el mismo texto que no es un aviso suyo.
        $propia = $this->conversacion_whatsapp();
        $this->mensaje($propia, 'assistant', 'listo', ['contenido' => $avisos[0]['item']['texto'], 'whatsapp_message_id' => 'wamid.OTRO.V21']);
        $this->preferencias_de($this->comercio, ['agente_aviso_pedidos' => 'al_toque', 'agente_aviso_pedidos_desde' => '2026-10-16 09:00:00']);
        $this->superar_el_tope_mensual($this->comercio);

        $respuesta = $this->contestar();

        $this->assertSame((int) $propia->id, (int) $respuesta->ai_conversation_id);
        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE, (string) $respuesta->contenido);
        $this->assertCortoSinIa($respuesta);
    }

    /**
     * CA6 (no cambia, hoy ya pasa): un empleado que escribe no recibe la aclaración (es del dueño: la conversación del
     * aviso no es suya). Se arma el aviso del dueño y su conversación pasa a ser de la persona empleado.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca6_un_empleado_que_escribe_no_recibe_la_aclaracion()
    {
        $aviso = $this->aviso_de_pedido_al_toque();

        DB::table('ai_conversations')->where('id', $aviso->ai_conversation_id)->update(['auth_user_id' => $this->empleado->id]);
        $this->superar_el_tope_mensual($this->comercio);

        $respuesta = $this->postJson('api/admin-sync/asistente/empleados/mensajes', [
            'texto'               => 'Ok',
            'tipo'                => 'texto',
            'empresa_user_id'     => $this->empleado->id,
            'whatsapp_message_id' => 'wamid.V21.EMPLEADO' . uniqid(),
            'ai_conversation_id'  => $aviso->ai_conversation_id,
        ], $this->headers());

        $respuesta->assertStatus(202);

        $mensaje = AiMessage::findOrFail((int) $respuesta->json('ai_message_id'));

        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE, (string) $mensaje->contenido);
        $this->assertCortoSinIa($mensaje);
    }

    // ------------------------------------------------------------------------------------ CA7

    /**
     * 🔴 CA7: un aviso sellado sin wamid se reconoce por el texto idéntico.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca7_un_aviso_sellado_sin_wamid_se_reconoce_por_el_texto()
    {
        $aviso = $this->aviso_de_pedido_al_toque('');

        $this->assertEmpty($aviso->whatsapp_message_id, 'Fixture: el aviso quedó sin wamid.');

        $this->superar_el_tope_mensual($this->comercio);

        $respuesta = $this->contestar();

        $this->assertSame((int) $aviso->ai_conversation_id, (int) $respuesta->ai_conversation_id);
        $this->assertSame(TopeDeTokensHelper::MENSAJE_LIMITE . "\n\n" . self::ACLARACION, (string) $respuesta->contenido);
        $this->assertCortoSinIa($respuesta);
    }

    // ------------------------------------------------------------------------------------ CA8

    /**
     * CA8 (no cambia, hoy ya pasa): con saldo disponible no hay corte: se despacha el job y no hay aclaración.
     *
     * @group asistente-whatsapp
     * @test
     */
    public function test_ca8_con_saldo_disponible_se_despacha_el_job()
    {
        $this->aviso_de_pedido_al_toque();

        $respuesta = $this->contestar();

        $this->assertSame('pendiente', (string) $respuesta->estado);
        $this->assertStringNotContainsString(self::ACLARACION, (string) $respuesta->contenido);
        Queue::assertPushed(ResponderMensajeChatIaJob::class);
    }
}
