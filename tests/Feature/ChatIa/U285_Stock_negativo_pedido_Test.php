<?php

namespace Tests\Feature\ChatIa;

use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261216 — T2 / S4: «Necesito que queden en negativo 13».
 *
 * EL CASO REAL (San Cayetano, conversación 118, mensajes 329 a 338). Ernesto pidió quitar 24 de un perfil que en
 * Pje. Carmen Frías tenía 11 y, cuando el asistente le dijo que quedaría en -13, contestó «Sí, necesito que queden
 * en negativo 13». El asistente se negó cinco veces: «el sistema no permite dejar el stock de un depósito en
 * negativo». Es falso: es una regla del asistente (las ventas y el movimiento de stock de la pantalla sí dejan
 * negativos, y fijar -13 por el camino de la pantalla anda).
 *
 * Lo que fijan estos tests (CA9 y CA10):
 *  - sin `permitir_negativo` el rechazo dice la verdad (no afirma que el sistema no lo permite) y enseña cómo seguir;
 *  - con `permitir_negativo` Y un respaldo en lo que dijo LA PERSONA en los últimos 30 minutos de esta charla, la
 *    tarjeta sale con el aviso «Queda en NEGATIVO», espera el sí en TODOS los modos y al confirmar deja el negativo;
 *  - sin ese respaldo no hay tarjeta: se pregunta. El respaldo no puede ser una negación («no quiero que quede en
 *    negativo»), ni una fecha o un código con guion que parezca «-13», ni algo que dijo el asistente, ni algo viejo.
 *
 * 🔴 Ningún test sale a la red. PHP 7.4 estricto.
 *
 * @group chat-ia
 */
class U285_Stock_negativo_pedido_Test extends EmpresaTestCase
{
    /** Delta para comparar cantidades del pivot, que es decimal(12,2). */
    const DELTA = 0.01;

    /** El artículo del caso real. */
    const PERFIL = 'zz-u285 PERFIL C NEGRO 80-40-15 1.6MM';

    /** @var User */
    protected $dueno;

    /** @var array<int,ExtencionEmpresa> */
    protected $extensiones_enganchadas = [];

    /** @var string|null */
    protected $confianza_original = null;

    /** @var Address Pje. Carmen Frías del caso. */
    protected $carmen;

    /** @var Address El otro depósito. */
    protected $san_carlos;

    protected function setUp(): void
    {
        parent::setUp();

        // 🔴 Nunca la clave real del .env.testing: este archivo no sale a la red.
        config(['services.deepseek.api_key' => 'clave-de-prueba-u285']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->confianza_original = $this->dueno->agente_confianza;

        $this->dar_extension('agentes_ia');

        $this->poner_confianza('cauteloso');

        $this->actingAs($this->dueno, 'web');
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_original]);

        foreach ($this->extensiones_enganchadas as $extencion) {
            $this->dueno->extencions()->detach($extencion->id);
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Engancha una extensión al dueño (creándola si la base no la tiene).
     *
     * @param  string  $slug
     * @return void
     */
    protected function dar_extension($slug)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);

        $this->extensiones_enganchadas[] = $extencion;

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');
    }

    /**
     * El modo de confianza del dueño (cauteloso, resuelto o directo).
     *
     * @param  string  $modo
     * @return void
     */
    protected function poner_confianza($modo)
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $modo]);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        $this->actingAs($this->dueno, 'web');
    }

    /**
     * El perfil C con 11 en Pje. Carmen Frías y 6 en el otro depósito (total 17).
     *
     * @param  float  $en_carmen
     * @param  float  $en_san_carlos
     * @return Article
     */
    protected function perfil($en_carmen = 11, $en_san_carlos = 6)
    {
        $this->carmen = Address::create(['street' => 'zz-u285 Pje. Carmen Frias', 'user_id' => $this->dueno->id]);
        $this->san_carlos = Address::create(['street' => 'zz-u285 San Carlos', 'user_id' => $this->dueno->id]);

        $articulo = Article::create([
            'name'        => self::PERFIL,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 1000,
            'cost'        => 500,
            'stock'       => $en_carmen + $en_san_carlos,
            'iva_id'      => 2,
        ]);

        $articulo->addresses()->syncWithoutDetaching([
            $this->carmen->id     => ['amount' => $en_carmen],
            $this->san_carlos->id => ['amount' => $en_san_carlos],
        ]);

        return $articulo;
    }

    /**
     * Un negocio sin depósitos, con el perfil en `$stock` sobre el total del artículo.
     *
     * @param  float  $stock
     * @return Article
     */
    protected function perfil_sin_depositos($stock = 5)
    {
        Address::where('user_id', $this->dueno->id)->whereNull('buyer_id')->delete();

        return Article::create([
            'name'        => self::PERFIL,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 1000,
            'cost'        => 500,
            'stock'       => $stock,
            'iva_id'      => 2,
        ]);
    }

    /**
     * El `amount` del pivot leído de la base en este instante.
     *
     * @param  int  $article_id
     * @param  int  $address_id
     * @return float|null
     */
    protected function pivot($article_id, $address_id)
    {
        $fila = DB::table('address_article')
            ->where('article_id', (int) $article_id)
            ->where('address_id', (int) $address_id)
            ->first(['amount']);

        return is_null($fila) ? null : (float) $fila->amount;
    }

    /**
     * `articles.stock` leído de la base.
     *
     * @param  int  $article_id
     * @return float
     */
    protected function stock_del_articulo($article_id)
    {
        return (float) DB::table('articles')->where('id', (int) $article_id)->value('stock');
    }

    /**
     * Cuántas tarjetas tiene la conversación.
     *
     * @param  AiConversation  $conversation
     * @return int
     */
    protected function tarjetas(AiConversation $conversation)
    {
        return AiMessageAction::where('ai_conversation_id', $conversation->id)->count();
    }

    /**
     * Una conversación con el historial dado y el assistant pendiente. Cada renglón del historial es
     * [rol, texto] o [rol, texto, minutos_atras]. El último tiene que ser de la persona: es el pedido del turno.
     *
     * @param  array<int, array>  $historial
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion(array $historial)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        foreach ($historial as $renglon) {

            $mensaje = AiMessage::create([
                'ai_conversation_id'   => $conversation->id,
                'rol'                  => $renglon[0],
                'contenido'            => $renglon[1],
                'estado'               => 'listo',
                'acciones_habilitadas' => $renglon[0] === 'assistant',
            ]);

            if (isset($renglon[2])) {

                DB::table('ai_messages')->where('id', $mensaje->id)->update([
                    'created_at' => Carbon::now()->subMinutes((int) $renglon[2]),
                    'updated_at' => Carbon::now()->subMinutes((int) $renglon[2]),
                ]);
            }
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
     * Ejecuta una herramienta de carga por el despacho real y devuelve lo que ve el modelo.
     *
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant
     * @param  array  $input
     * @return array
     */
    protected function proponer($conversation, $assistant, array $input)
    {
        $resultado = HerramientasDeCarga::ejecutar('proponer_stock_en_deposito', $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'La herramienta devolvió una falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /**
     * Confirma la tarjeta por el endpoint real, el mismo que aprieta la persona.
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

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    /**
     * El pedido de «quitar 24» del caso real, para un depósito, con `permitir_negativo` opcional.
     *
     * @param  bool  $permitir
     * @return array
     */
    protected function quitar_24($permitir)
    {
        $input = [
            'articulo' => self::PERFIL,
            'deposito' => 'zz-u285 Pje. Carmen Frias',
            'cantidad' => 24,
            'modo'     => 'restar',
        ];

        if ($permitir) {
            $input['permitir_negativo'] = true;
        }

        return $input;
    }

    /**
     * Afirma que NO hubo tarjeta ni cambio de stock y que la respuesta pide el dato que falta.
     *
     * @param  array  $respuesta
     * @param  AiConversation  $conversation
     * @param  Article  $articulo
     * @param  string  $motivo  Para el mensaje de falla.
     * @return void
     */
    protected function assertQuedaPreguntando($respuesta, $conversation, $articulo, $motivo)
    {
        $this->assertFalse(!empty($respuesta['ok']), $motivo . ' — armó la tarjeta: ' . json_encode($respuesta));
        $this->assertNotEmpty($respuesta['faltan'], $motivo . ' — tenía que pedir confirmación (faltan): ' . json_encode($respuesta));
        $this->assertSame(0, $this->tarjetas($conversation), $motivo . ' — no tiene que quedar ninguna tarjeta.');
        $this->assertEqualsWithDelta(11, $this->pivot($articulo->id, $this->carmen->id), self::DELTA, $motivo . ' — no se toca el stock.');
    }

    // =====================================================================
    // CA9 — el pedido real, con todas las letras
    // =====================================================================

    /**
     * CA9 (a): «Quitar 24» sin más rechaza, y el rechazo no dice que el sistema no lo permite: dice cuánto queda,
     * conserva la palabra «negativo» y enseña que se puede volver a llamar con `permitir_negativo`.
     *
     * @test
     */
    public function quitar_24_sin_mas_se_rechaza_diciendo_la_verdad()
    {
        $articulo = $this->perfil();

        list($conversation, $assistant) = $this->conversacion([
            ['user', 'Por favor, ¿podés quitar 24 perfil C de 80, 40, 15, 1.6?'],
        ]);

        $respuesta = $this->proponer($conversation, $assistant, $this->quitar_24(false));

        $this->assertFalse(!empty($respuesta['ok']), json_encode($respuesta));
        $this->assertSame(0, $this->tarjetas($conversation));

        $error = (string) $respuesta['error'];

        $this->assertStringContainsString('negativo', $error);
        $this->assertStringContainsString('-13', $error);
        $this->assertStringContainsString('permitir_negativo', $error);

        foreach (['no puede quedar', 'no permite', 'no lo permite', 'no deja', 'no se puede dejar'] as $mentira) {
            $this->assertStringNotContainsString($mentira, mb_strtolower($error), 'El rechazo no puede decir que el sistema no lo permite: ' . $error);
        }

        $this->assertEqualsWithDelta(11, $this->pivot($articulo->id, $this->carmen->id), self::DELTA);
    }

    /**
     * CA9 (b): fijar -13 sin `permitir_negativo` también rechaza con el texto verdadero.
     *
     * @test
     */
    public function fijar_menos_13_sin_el_parametro_tambien_rechaza_con_el_texto_verdadero()
    {
        $articulo = $this->perfil();

        list($conversation, $assistant) = $this->conversacion([
            ['user', 'Sí, necesito que queden en negativo 13.'],
        ]);

        $respuesta = $this->proponer($conversation, $assistant, [
            'articulo' => self::PERFIL,
            'deposito' => 'zz-u285 Pje. Carmen Frias',
            'cantidad' => -13,
            'modo'     => 'fijar',
        ]);

        $this->assertFalse(!empty($respuesta['ok']), json_encode($respuesta));

        $error = mb_strtolower((string) $respuesta['error']);

        $this->assertStringContainsString('negativo', $error);
        $this->assertStringContainsString('permitir_negativo', $error);
        $this->assertStringNotContainsString('no puede quedar', $error);
        $this->assertSame(0, $this->tarjetas($conversation));
        $this->assertEqualsWithDelta(11, $this->pivot($articulo->id, $this->carmen->id), self::DELTA);
    }

    /**
     * CA9 (c): lo que dijo Ernesto, textual, con `permitir_negativo` → tarjeta 11 → -13 con el aviso, sin tocar
     * el stock hasta el sí; al confirmar, el pivot queda en -13 y el total del artículo en -7 (el otro depósito
     * tiene 6).
     *
     * @test
     */
    public function negativo_pedido_arma_tarjeta_y_se_ejecuta_fijando()
    {
        $articulo = $this->perfil();

        list($conversation, $assistant) = $this->conversacion([
            ['user', 'Por favor, ¿podés quitar 24 perfil C de 80, 40, 15, 1.6?'],
            ['assistant', 'En Pje. Carmen Frías hay 11 de ese perfil, así que no puedo restar 24: quedaría en -13. ¿Cuál es la cantidad correcta para quitar?'],
            ['user', 'Sí, necesito que queden en negativo 13.'],
        ]);

        $respuesta = $this->proponer($conversation, $assistant, [
            'articulo'          => self::PERFIL,
            'deposito'          => 'zz-u285 Pje. Carmen Frias',
            'cantidad'          => -13,
            'modo'              => 'fijar',
            'permitir_negativo' => true,
        ]);

        $this->assertTrue(!empty($respuesta['ok']), 'Con el pedido textual tiene que armar la tarjeta: ' . json_encode($respuesta));
        $this->assertTrue(!empty($respuesta['requiere_confirmacion']), 'Un negativo siempre espera el sí: ' . json_encode($respuesta));

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $accion->estado);
        $this->assertMatchesRegularExpression('/NEGATIVO/', (string) $accion->presentacion['aviso'], json_encode($accion->presentacion));
        $this->assertMatchesRegularExpression('/[-−]13/u', (string) $accion->presentacion['aviso'], json_encode($accion->presentacion));
        $this->assertTrue(!empty($accion->datos['esperado']['permite_negativo']), json_encode($accion->datos));

        $lineas = [];

        foreach ($accion->presentacion['renglones'] as $renglon) {
            $lineas[] = $renglon['etiqueta'] . ': ' . $renglon['valor'];
        }

        $this->assertContains('Stock: 11 → -13', $lineas, json_encode($lineas));

        // Antes del sí no se movió nada.
        $this->assertEqualsWithDelta(11, $this->pivot($articulo->id, $this->carmen->id), self::DELTA);

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $this->assertEqualsWithDelta(-13, $this->pivot($articulo->id, $this->carmen->id), self::DELTA);
        $this->assertEqualsWithDelta(6, $this->pivot($articulo->id, $this->san_carlos->id), self::DELTA, 'El otro depósito no cambia.');
        $this->assertEqualsWithDelta(-7, $this->stock_del_articulo($articulo->id), self::DELTA);
    }

    /**
     * CA9 (d): lo mismo restando 24: la tarjeta dice 11 → -13 y al confirmar el pivot queda en -13. La resta se
     * vuelve a resolver al confirmar sobre lo que hay AHORA, y con la marca del negativo no se corta.
     *
     * @test
     */
    public function restando_24_con_el_pedido_textual_deja_el_negativo()
    {
        $articulo = $this->perfil();

        list($conversation, $assistant) = $this->conversacion([
            ['user', 'Lo que pasa es que lo aumenté y eso no llegó y estoy debiendo 13. Por eso necesito que queden 13 negativo.'],
        ]);

        $respuesta = $this->proponer($conversation, $assistant, $this->quitar_24(true));

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $this->assertEqualsWithDelta(-13, $this->pivot($articulo->id, $this->carmen->id), self::DELTA);
    }

    /**
     * CA9 (e): con el stock total (un negocio sin depósitos) pasa lo mismo, restando y fijando.
     *
     * @test
     */
    public function con_el_stock_total_tambien_se_puede_dejar_en_negativo()
    {
        $articulo = $this->perfil_sin_depositos(5);

        list($conversation, $assistant) = $this->conversacion([
            ['user', 'Necesito que queden en negativo, sacale 8.'],
        ]);

        $sin = $this->proponer($conversation, $assistant, [
            'articulo' => self::PERFIL,
            'cantidad' => 8,
            'modo'     => 'restar',
        ]);

        $this->assertFalse(!empty($sin['ok']), json_encode($sin));
        $this->assertStringContainsString('permitir_negativo', (string) $sin['error']);
        $this->assertStringNotContainsString('no puede quedar', (string) $sin['error']);

        $con = $this->proponer($conversation, $assistant, [
            'articulo'          => self::PERFIL,
            'cantidad'          => 8,
            'modo'              => 'restar',
            'permitir_negativo' => true,
        ]);

        $this->assertTrue(!empty($con['ok']), json_encode($con));

        $accion = AiMessageAction::find($con['tarjeta_id']);

        $this->assertMatchesRegularExpression('/NEGATIVO/', (string) $accion->presentacion['aviso'], json_encode($accion->presentacion));

        $this->assertEqualsWithDelta(5, $this->stock_del_articulo($articulo->id), self::DELTA, 'Antes del sí no se mueve nada.');

        $this->confirmar($conversation, $assistant, $con['tarjeta_id'])->assertStatus(200);

        $this->assertEqualsWithDelta(-3, $this->stock_del_articulo($articulo->id), self::DELTA);

        // Y fijando en un número negativo.
        list($conversation_2, $assistant_2) = $this->conversacion([
            ['user', 'Dejalo en menos 4, quiero el negativo.'],
        ]);

        $fijar = $this->proponer($conversation_2, $assistant_2, [
            'articulo'          => self::PERFIL,
            'cantidad'          => -4,
            'modo'              => 'fijar',
            'permitir_negativo' => true,
        ]);

        $this->assertTrue(!empty($fijar['ok']), json_encode($fijar));

        $this->confirmar($conversation_2, $assistant_2, $fijar['tarjeta_id'])->assertStatus(200);

        $this->assertEqualsWithDelta(-4, $this->stock_del_articulo($articulo->id), self::DELTA);
    }

    // =====================================================================
    // CA10 — sin respaldo en las palabras de la persona no se carga: se pregunta
    // =====================================================================

    /**
     * CA10 (a): `permitir_negativo` sin respaldo en lo que dijo la persona → `faltan`, sin tarjeta, aunque
     * «negativo» lo haya dicho el asistente (lo dijo él: el modelo no puede darse el permiso solo).
     *
     * @test
     */
    public function sin_respaldo_de_la_persona_pregunta_aunque_el_asistente_haya_dicho_negativo()
    {
        $articulo = $this->perfil();

        list($conversation, $assistant) = $this->conversacion([
            ['user', 'Por favor, ¿podés quitar 24 perfil C de 80, 40, 15, 1.6?'],
            ['assistant', 'En Pje. Carmen Frías hay 11: restar 24 lo dejaría en negativo (-13). ¿Cuál es la cantidad correcta para quitar?'],
            ['user', 'Del pasaje Carmen Fría.'],
        ]);

        $respuesta = $this->proponer($conversation, $assistant, $this->quitar_24(true));

        $this->assertQuedaPreguntando($respuesta, $conversation, $articulo, 'Sólo el asistente habló de negativo');

        $this->assertStringContainsString('-13', json_encode($respuesta['faltan'], JSON_UNESCAPED_UNICODE), 'La pregunta nombra el número.');
    }

    /**
     * CA10 (b): lo que NO es un respaldo: una negación («no quiero que quede en negativo»), una fecha o un código
     * con guion que parece «-13», un «menos» de otra cantidad, una pregunta, una charla de otro lado.
     *
     * @test
     */
    public function una_negacion_un_codigo_con_guion_o_una_fecha_no_son_respaldo()
    {
        $textos = [
            'negación'                  => 'No quiero que quede en negativo, quitá 24 del perfil C.',
            'sin negativos'             => 'Quitá 24 del perfil C pero sin negativos, por favor.',
            'nunca en negativo'         => 'Quitá 24 y nunca lo dejes en negativo.',
            'código con guion'          => 'Quitá 24 del perfil C 80-40-15, código PERF-13.',
            'fecha con guion'           => 'Quitá 24 del perfil C que cargué el 2026-12-13.',
            'fecha corta con guion'     => 'Quitá 24, lo cargué el 15-12-13 por error.',
            'comprobante con guion'     => 'Quitá 24 de lo que entró con la factura A-0001-13.',
            'menos de otra cantidad'    => 'Quitá 24 que son menos 130 de los que pensaba.',
            'sin ninguna mención'       => 'Quitá 24 del perfil C de 80, 40, 15, 1.6.',
            'una pregunta'              => '¿Se puede dejar en negativo el perfil C?',
        ];

        $articulo = $this->perfil();

        foreach ($textos as $descripcion => $texto) {

            list($conversation, $assistant) = $this->conversacion([['user', $texto]]);

            $respuesta = $this->proponer($conversation, $assistant, $this->quitar_24(true));

            $this->assertQuedaPreguntando($respuesta, $conversation, $articulo, 'Caso «' . $descripcion . '» (' . $texto . ')');
        }
    }

    /**
     * CA10 (c): el respaldo es de ESTA conversación y de los últimos 30 minutos: algo dicho hace 45 minutos, o en
     * otra charla del mismo comercio, no vale.
     *
     * @test
     */
    public function el_respaldo_tiene_que_ser_reciente_y_de_esta_charla()
    {
        $articulo = $this->perfil();

        list($conversation, $assistant) = $this->conversacion([
            ['user', 'Necesito que queden en negativo 13.', 45],
            ['assistant', 'Dale, ¿qué artículo?', 44],
            ['user', 'Quitá 24 del perfil C de Carmen Fría.'],
        ]);

        $viejo = $this->proponer($conversation, $assistant, $this->quitar_24(true));

        $this->assertQuedaPreguntando($viejo, $conversation, $articulo, 'Respaldo de hace 45 minutos');

        // Otra conversación del mismo dueño donde sí lo dijo, hace un minuto.
        $this->conversacion([['user', 'Necesito que queden en negativo 13.', 1]]);

        $otra = $this->proponer($conversation, $assistant, $this->quitar_24(true));

        $this->assertQuedaPreguntando($otra, $conversation, $articulo, 'Respaldo en otra conversación');
    }

    /**
     * CA10 (d): «sí» a la pregunta del asistente sobre dejarlo en negativo → tarjeta; con «dale, hacelo» también.
     * Pero un «sí» a otra pregunta (el asistente no habló de negativo) o un «sí» que ya no es el último mensaje
     * de la persona no alcanzan.
     *
     * @test
     */
    public function un_si_a_la_pregunta_sobre_el_negativo_alcanza_y_un_si_a_otra_cosa_no()
    {
        $articulo = $this->perfil();

        foreach (['Sí', 'Dale, hacelo'] as $afirmacion) {

            list($conversation, $assistant) = $this->conversacion([
                ['user', 'Por favor, ¿podés quitar 24 perfil C de 80, 40, 15, 1.6?'],
                ['assistant', 'En Pje. Carmen Frías hay 11: restar 24 lo dejaría en -13. ¿Querés que lo deje en negativo?'],
                ['user', $afirmacion],
            ]);

            $respuesta = $this->proponer($conversation, $assistant, $this->quitar_24(true));

            $this->assertTrue(!empty($respuesta['ok']), '«' . $afirmacion . '» a la pregunta del negativo tiene que alcanzar: ' . json_encode($respuesta));
            $this->assertEqualsWithDelta(11, $this->pivot($articulo->id, $this->carmen->id), self::DELTA, 'Antes del sí de la tarjeta no se toca nada.');
        }

        // Un «sí» a otra pregunta del asistente.
        list($conversation_b, $assistant_b) = $this->conversacion([
            ['user', 'Quitá 24 del perfil C de Carmen Fría.'],
            ['assistant', 'En Pje. Carmen Frías hay 11 de ese perfil. ¿Querés que lo busque también en San Carlos?'],
            ['user', 'Sí'],
        ]);

        $otra_pregunta = $this->proponer($conversation_b, $assistant_b, $this->quitar_24(true));

        $this->assertFalse(!empty($otra_pregunta['ok']), 'Un sí a otra pregunta no es un permiso: ' . json_encode($otra_pregunta));
        $this->assertNotEmpty($otra_pregunta['faltan']);
        $this->assertSame(0, $this->tarjetas($conversation_b));

        // El asistente habló de negativo, la persona dijo «sí», pero después escribió otra cosa: el sí ya no es el último.
        list($conversation_c, $assistant_c) = $this->conversacion([
            ['user', 'Quitá 24 del perfil C de Carmen Fría.'],
            ['assistant', 'Quedaría en -13. ¿Querés que lo deje en negativo?'],
            ['user', 'Sí'],
            ['assistant', 'Listo, lo preparo.'],
            ['user', 'Mejor quitá 24 del otro perfil C de Carmen Fría.'],
        ]);

        $viejo_si = $this->proponer($conversation_c, $assistant_c, $this->quitar_24(true));

        $this->assertFalse(!empty($viejo_si['ok']), 'Un sí viejo no autoriza un pedido nuevo: ' . json_encode($viejo_si));
        $this->assertSame(0, $this->tarjetas($conversation_c));
    }

    /**
     * CA10 (e): con el respaldo bien, la tarjeta sale y espera el sí en TODOS los modos de confianza, también en
     * «directo» y también cuando el último mensaje de la persona es el «sí» (que en otros tipos de carga ejecuta
     * solo).
     *
     * @test
     */
    public function en_todos_los_modos_la_tarjeta_del_negativo_espera_el_si()
    {
        $articulo = $this->perfil();

        foreach (['cauteloso', 'resuelto', 'directo'] as $modo) {

            $this->poner_confianza($modo);

            list($conversation, $assistant) = $this->conversacion([
                ['user', 'Quitá 24 del perfil C de Carmen Fría.'],
                ['assistant', 'Quedaría en -13. ¿Querés que lo deje en negativo?'],
                ['user', 'Sí, necesito que queden en negativo 13.'],
            ]);

            $respuesta = $this->proponer($conversation, $assistant, $this->quitar_24(true));

            $this->assertTrue(!empty($respuesta['ok']), $modo . ': ' . json_encode($respuesta));
            $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::find($respuesta['tarjeta_id'])->estado, 'En «' . $modo . '» la tarjeta del negativo tiene que seguir esperando el sí.');
            $this->assertEqualsWithDelta(11, $this->pivot($articulo->id, $this->carmen->id), self::DELTA, 'En «' . $modo . '» no se ejecuta sola.');
        }
    }

    /**
     * CA10 (f) — agregado en la implementación, sólo suma casos: un «sí» a una pregunta que ofrece alternativas
     * («¿lo dejo en 0 o…?») o que cierra un rechazo que nombra el negativo (mensaje 336 del caso real) no es el permiso.
     *
     * @test
     */
    public function un_si_a_un_rechazo_con_alternativas_no_es_un_permiso()
    {
        $articulo = $this->perfil();

        $asistentes = [
            'rechazo del 336'     => 'No se puede: el sistema no permite dejar el stock de un depósito en negativo. ¿Querés que lo deje en 0 o que revise con soporte por qué quedó mal cargado?',
            'con alternativa o'   => 'Quedaría en -13. ¿Lo dejo en negativo o en cero?',
            'pregunta negada'     => 'Quedaría en -13. ¿No querés dejarlo en negativo?',
            'la pregunta no cierra' => 'Quedaría en -13. ¿Querés que lo deje en negativo? Mientras tanto te cuento que en San Carlos hay 6 y que el resto de los perfiles C está en cero, sin movimientos.',
        ];

        foreach ($asistentes as $descripcion => $texto) {

            list($conversation, $assistant) = $this->conversacion([
                ['user', 'Quitá 24 del perfil C de Carmen Fría.'],
                ['assistant', $texto],
                ['user', 'Sí'],
            ]);

            $respuesta = $this->proponer($conversation, $assistant, $this->quitar_24(true));

            $this->assertQuedaPreguntando($respuesta, $conversation, $articulo, 'Caso «' . $descripcion . '»');
        }
    }

    /**
     * CA10 (g) — agregado en la implementación: las formas de pedirlo que SÍ valen (con el número igual al final), incluso
     * con una pregunta en otra oración, con el signo menos tipográfico o con coma decimal.
     *
     * @test
     */
    public function las_formas_de_pedirlo_que_si_valen()
    {
        $this->perfil();

        $textos = [
            'con una pregunta aparte' => 'Quitá 24 del perfil C. Necesito que queden en negativo 13. ¿Se puede?',
            'menos 13'                => 'Quitá 24 y dejalo en menos 13.',
            'signo -13'               => 'Dejalo en -13 por favor.',
            'signo tipográfico'       => 'Dejalo en −13 por favor.',
            'negación en otra frase'  => 'No te pedí un cero, quiero que quede en negativo.',
        ];

        foreach ($textos as $descripcion => $texto) {

            list($conversation, $assistant) = $this->conversacion([['user', $texto]]);

            $respuesta = $this->proponer($conversation, $assistant, $this->quitar_24(true));

            $this->assertTrue(!empty($respuesta['ok']), 'Caso «' . $descripcion . '» (' . $texto . ') tiene que valer: ' . json_encode($respuesta));
        }
    }

    // =====================================================================
    // Lo que NO cambia
    // =====================================================================

    /**
     * Con «dejá todo en X» / «juntar» el parámetro no vale: un depósito no queda negativo por ahí.
     *
     * @test
     */
    public function juntar_y_dejar_todo_en_un_deposito_no_aceptan_el_negativo()
    {
        $articulo = $this->perfil();

        list($conversation, $assistant) = $this->conversacion([
            ['user', 'Dejá todo en Carmen Fría, necesito que queden en negativo 13.'],
        ]);

        $consolidado = $this->proponer($conversation, $assistant, [
            'articulo'          => self::PERFIL,
            'deposito'          => 'zz-u285 Pje. Carmen Frias',
            'cantidad'          => 24,
            'modo'              => 'restar',
            'los_demas_en_cero' => true,
            'permitir_negativo' => true,
        ]);

        $this->assertFalse(!empty($consolidado['ok']), json_encode($consolidado));
        $this->assertSame(0, $this->tarjetas($conversation));
        $this->assertEqualsWithDelta(11, $this->pivot($articulo->id, $this->carmen->id), self::DELTA);
        $this->assertEqualsWithDelta(6, $this->pivot($articulo->id, $this->san_carlos->id), self::DELTA);
    }

    /**
     * Control (hoy ya pasa): restar menos de lo que hay arma la tarjeta como siempre, sin aviso de negativo y sin
     * necesitar el parámetro, aunque el parámetro viaje.
     *
     * @test
     */
    public function una_resta_que_no_deja_negativo_sigue_igual()
    {
        $articulo = $this->perfil();

        list($conversation, $assistant) = $this->conversacion([
            ['user', 'Quitá 4 del perfil C de Carmen Fría.'],
        ]);

        $respuesta = $this->proponer($conversation, $assistant, [
            'articulo' => self::PERFIL,
            'deposito' => 'zz-u285 Pje. Carmen Frias',
            'cantidad' => 4,
            'modo'     => 'restar',
        ]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertDoesNotMatchRegularExpression('/NEGATIVO/', (string) $accion->presentacion['aviso']);

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $this->assertEqualsWithDelta(7, $this->pivot($articulo->id, $this->carmen->id), self::DELTA);
    }
}
