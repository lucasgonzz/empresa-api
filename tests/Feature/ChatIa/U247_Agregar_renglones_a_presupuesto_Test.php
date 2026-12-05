<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\PropuestaPresupuestoIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Budget;
use App\Models\Client;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261205, unidad U9 (problema F8, media) — agregar renglones a un presupuesto que ya existe con
 * `proponer_cambios_en_presupuesto`.
 *
 * 🔴 EL CASO REAL (Truvari, conversación 109 del 04/12/2026): «agregale al presupuesto 3 botellas de tal vino». La
 * herramienta que edita presupuestos (`457cb172a`) cambia cantidad, bonificación y quita renglones, pero NO agrega: la
 * dueña tuvo que armar otro presupuesto. Se suma el parámetro `agregar` (`[{articulo, articulo_id?, cantidad,
 * bonificacion?}]`, hasta 30): los renglones nuevos se resuelven como en el alta de un presupuesto (con la lista de
 * precios del propio presupuesto), la tarjeta dice «Agregar: <nombre> × <cantidad> a $ <precio>» más el «Total: $A → $B» que
 * calcula el sistema, y al confirmar se agregan SIN tocar lo demás.
 *
 * Fixture (el de `U233_…`): presupuesto N° 990026 de dos renglones, «VINO A» (10.000 × 2, bonif. 10 %) y «VINO B»
 * (5.000 × 1, bonif. 10 %), total 22.500, con cliente y observaciones, sin confirmar; más «VINO C» a 3.000 que no está en él.
 *
 * Los renglones de la tarjeta se comparan como «etiqueta: valor». Ningún test sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U247_Agregar_renglones_a_presupuesto_Test extends EmpresaTestCase
{
    /** Número del presupuesto del fixture (alto a propósito: ningún presupuesto que haya quedado en la base choca). */
    const NUMERO = 990026;

    /** @var User */
    protected $dueno;

    /** @var array<int,ExtencionEmpresa> */
    protected $extensiones_enganchadas = [];

    /** @var Budget */
    protected $presupuesto;

    /** @var Article */
    protected $vino_a;

    /** @var Article */
    protected $vino_b;

    /** @var Article El que NO está en el presupuesto. */
    protected $vino_c;

    /** @var Client */
    protected $cliente;

    protected function setUp(): void
    {
        parent::setUp();

        // 🔴 Nunca la clave real del .env.testing: este archivo no sale a la red.
        config(['services.anthropic.api_key' => 'clave-de-prueba-u247']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->dar_extension('agentes_ia');
        $this->dar_extension(PropuestaPresupuestoIaHelper::EXTENSION);

        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso']);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        $this->actuar_como_el_dueno();

        $this->cliente = Client::where('user_id', $this->dueno->id)->where('name', TestingFerreteriaSeeder::CLIENTE_CONTADO)->first();

        $this->armar_presupuesto();
    }

    protected function tearDown(): void
    {
        foreach ($this->extensiones_enganchadas as $extencion) {
            $this->dueno->extencions()->detach($extencion->id);
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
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
        $this->dueno->load('extencions');

        $this->extensiones_enganchadas[] = $extencion;
    }

    /**
     * @return void
     */
    protected function actuar_como_el_dueno()
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');

        $this->actingAs($this->dueno, 'web');
    }

    /**
     * Un artículo del dueño con el precio fijo dado.
     *
     * @param  string  $nombre
     * @param  int|float  $precio
     * @return Article
     */
    protected function crear_articulo_u247($nombre, $precio)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => $precio,
            'cost'        => $precio / 2,
            'stock'       => 100,
            'iva_id'      => 2,
        ]);
    }

    /**
     * Arma el presupuesto del fixture directamente en la base (es el dato de partida) y el artículo que se va a agregar.
     *
     * @return void
     */
    protected function armar_presupuesto()
    {
        $this->vino_a = $this->crear_articulo_u247('VINO A', 10000);
        $this->vino_b = $this->crear_articulo_u247('VINO B', 5000);
        $this->vino_c = $this->crear_articulo_u247('VINO C', 3000);

        $this->presupuesto = Budget::create([
            'num'              => self::NUMERO,
            'user_id'          => $this->dueno->id,
            'client_id'        => $this->cliente->id,
            'observations'     => 'Entrega en 48 hs',
            'total'            => 22500,
            'budget_status_id' => PropuestaPresupuestoIaHelper::ESTADO_SIN_CONFIRMAR,
            'moneda_id'        => 1,
        ]);

        $this->presupuesto->articles()->attach($this->vino_a->id, ['amount' => 2, 'bonus' => 10, 'price' => 10000, 'name' => 'VINO A']);
        $this->presupuesto->articles()->attach($this->vino_b->id, ['amount' => 1, 'bonus' => 10, 'price' => 5000, 'name' => 'VINO B']);
    }

    /**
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
     * Llama a `proponer_cambios_en_presupuesto` por el despacho real y devuelve lo que ve el modelo.
     *
     * @param  array  $input
     * @return array{0: AiConversation, 1: AiMessage, 2: array}
     */
    protected function proponer(array $input)
    {
        list($conversation, $assistant) = $this->conversacion('Agregale al presupuesto');

        $resultado = HerramientasDeCarga::ejecutar('proponer_cambios_en_presupuesto', $input, $conversation, $assistant);

        $cuerpo = json_decode($resultado['content'], true);

        return [$conversation, $assistant, is_array($cuerpo) ? $cuerpo : ['_crudo' => (string) $resultado['content']]];
    }

    /**
     * Los renglones de la tarjeta como «etiqueta: valor», más el aviso, en una sola cadena.
     *
     * @param  int  $tarjeta_id
     * @return string
     */
    protected function tarjeta_como_texto($tarjeta_id)
    {
        $presentacion = AiMessageAction::find($tarjeta_id)->presentacion;

        $lineas = [];

        foreach ((isset($presentacion['renglones']) ? $presentacion['renglones'] : []) as $renglon) {
            $lineas[] = $renglon['etiqueta'] . ': ' . $renglon['valor'];
        }

        if (!empty($presentacion['aviso'])) {
            $lineas[] = (string) $presentacion['aviso'];
        }

        return implode("\n", $lineas);
    }

    /**
     * Confirma la tarjeta por el endpoint real.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function confirmar($conversation, $assistant, $tarjeta_id)
    {
        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        $this->actuar_como_el_dueno();

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    /**
     * Los renglones del presupuesto en la base, por `article_id`: [article_id => [amount, bonus, price, name]].
     *
     * @return array<int, array>
     */
    protected function renglones_guardados()
    {
        $filas = [];

        foreach (DB::table('article_budget')->where('budget_id', $this->presupuesto->id)->get() as $fila) {
            $filas[(int) $fila->article_id] = [
                'amount' => (float) $fila->amount,
                'bonus'  => is_null($fila->bonus) ? 0.0 : (float) $fila->bonus,
                'price'  => (float) $fila->price,
                'name'   => (string) $fila->name,
            ];
        }

        return $filas;
    }

    // ---------------------------------------------------------------------
    // CA26 a CA30
    // ---------------------------------------------------------------------

    /**
     * CA26: agregar «vino c» × 2 → la tarjeta dice «Agregar: VINO C × 2 a $ 3.000» y el total que calcula el sistema
     * (22.500 + 2 × 3.000 = 28.500); proponer no escribe nada.
     *
     * @test
     */
    public function agregar_un_renglon()
    {
        list(, , $respuesta) = $this->proponer(['numero' => self::NUMERO, 'agregar' => [['articulo' => 'vino c', 'cantidad' => 2]]]);

        $this->assertTrue(!empty($respuesta['ok']), 'La herramienta acepta `agregar` y arma la tarjeta: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $texto = $this->tarjeta_como_texto($respuesta['tarjeta_id']);

        $this->assertStringContainsString('Agregar: VINO C × 2 a $ 3.000', $texto);
        $this->assertStringContainsString('Total: $ 22.500 → $ 28.500', $texto);

        // Proponer no escribe nada.
        $this->assertCount(2, $this->renglones_guardados());
        $this->assertEqualsWithDelta(22500, (float) DB::table('budgets')->where('id', $this->presupuesto->id)->value('total'), 0.01);
    }

    /**
     * CA27: al confirmar quedan 3 renglones: VINO C × 2 a 3.000 y A y B idénticos a antes; total 28.500; cliente,
     * observaciones y estado sin cambios.
     *
     * @test
     */
    public function confirmar_agrega_sin_tocar_lo_demas()
    {
        $antes = $this->renglones_guardados();

        list($conversation, $assistant, $respuesta) = $this->proponer(['numero' => self::NUMERO, 'agregar' => [['articulo' => 'vino c', 'cantidad' => 2]]]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $despues = $this->renglones_guardados();

        $this->assertCount(3, $despues, 'Los dos de antes y el nuevo.');

        $id_c = (int) $this->vino_c->id;

        $this->assertArrayHasKey($id_c, $despues, 'VINO C quedó en el presupuesto.');
        $this->assertEqualsWithDelta(2, $despues[$id_c]['amount'], 0.001);
        $this->assertEqualsWithDelta(3000, $despues[$id_c]['price'], 0.001);
        $this->assertSame('VINO C', $despues[$id_c]['name']);

        foreach ($antes as $article_id => $fila) {
            $this->assertSame($fila, $despues[$article_id], 'Los renglones que ya estaban quedan idénticos.');
        }

        $presupuesto = DB::table('budgets')->where('id', $this->presupuesto->id)->first();

        $this->assertEqualsWithDelta(28500, (float) $presupuesto->total, 0.01);
        $this->assertSame((int) $this->cliente->id, (int) $presupuesto->client_id);
        $this->assertSame('Entrega en 48 hs', $presupuesto->observations);
        $this->assertSame(PropuestaPresupuestoIaHelper::ESTADO_SIN_CONFIRMAR, (int) $presupuesto->budget_status_id);
    }

    /**
     * CA28: un nombre ambiguo («vino» encaja con los tres) devuelve `faltan` con las opciones de artículos y sin
     * tarjeta; un artículo que no existe es un `error` sin tarjeta; un presupuesto confirmado da el error de hoy
     * («primero hay que anularlo»).
     *
     * @test
     */
    public function agregar_ambiguo_inexistente_confirmado()
    {
        list($conversation, , $respuesta) = $this->proponer(['numero' => self::NUMERO, 'agregar' => [['articulo' => 'vino', 'cantidad' => 1]]]);

        $texto = json_encode($respuesta, JSON_UNESCAPED_UNICODE);

        $this->assertArrayHasKey('faltan', $respuesta, 'Un artículo ambiguo pide aclarar: ' . $texto);
        $this->assertNotEmpty($respuesta['faltan'], $texto);
        $this->assertArrayHasKey('opciones', $respuesta, $texto);
        $this->assertArrayHasKey('articulos', $respuesta['opciones'], 'Las opciones traen los artículos candidatos: ' . $texto);
        $this->assertStringContainsString('VINO C', $texto);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Sin tarjeta.');

        // Un artículo que no existe.
        list($conversation, , $inexistente) = $this->proponer(['numero' => self::NUMERO, 'agregar' => [['articulo' => 'zzz articulo que no existe u247', 'cantidad' => 1]]]);

        $this->assertNotEmpty($inexistente['error'], 'Un artículo inexistente es un error: ' . json_encode($inexistente, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Sin tarjeta.');

        // Presupuesto confirmado: primero hay que anularlo.
        DB::table('budgets')->where('id', $this->presupuesto->id)->update(['budget_status_id' => 2]);

        list($conversation, , $confirmado) = $this->proponer(['numero' => self::NUMERO, 'agregar' => [['articulo' => 'vino c', 'cantidad' => 1]]]);

        $this->assertStringContainsString('está confirmado: para cambiarlo primero hay que anularlo', json_encode($confirmado, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Sin tarjeta.');
    }

    /**
     * CA29: con `bonificacion_todos: 0` junto a `agregar`, la bonificación se aplica también al renglón nuevo (que no trae
     * la suya): A y B pasan a 20.000 + 5.000 = 25.000 y VINO C × 1 suma 3.000 → $ 28.000.
     *
     * @test
     */
    public function agregar_con_bonificacion_a_todos()
    {
        list(, , $respuesta) = $this->proponer(['numero' => self::NUMERO, 'bonificacion_todos' => 0, 'agregar' => [['articulo' => 'vino c', 'cantidad' => 1]]]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $texto = $this->tarjeta_como_texto($respuesta['tarjeta_id']);

        $this->assertStringContainsString('Agregar: VINO C × 1 a $ 3.000', $texto);
        $this->assertStringContainsString('VINO A: bonif. 10 % → 0 %', $texto);
        $this->assertStringContainsString('Total: $ 22.500 → $ 28.000', $texto);
    }

    /**
     * CA30: el esquema de la herramienta trae `agregar` como ÚLTIMA propiedad (lo nuevo va al final: prefijo del caché) y
     * la descripción le dice al modelo que para sumar artículos a un presupuesto que ya existe se usa `agregar`.
     *
     * @test
     */
    public function esquema_con_agregar()
    {
        $definicion = null;

        foreach (HerramientasDeCarga::definiciones(true) as $herramienta) {
            if ($herramienta['name'] === 'proponer_cambios_en_presupuesto') {
                $definicion = $herramienta;
            }
        }

        $this->assertNotNull($definicion, 'proponer_cambios_en_presupuesto está entre las definiciones de carga.');

        $propiedades = array_keys($definicion['input_schema']['properties']);

        $this->assertContains('agregar', $propiedades, 'El esquema ofrece `agregar`: ' . json_encode($propiedades));
        $this->assertSame('agregar', end($propiedades), '`agregar` va al final del esquema.');
        $this->assertTrue(strpos((string) $definicion['description'], 'Para AGREGAR artículos') !== false, 'La descripción dice «Para AGREGAR artículos…».');
    }
}
