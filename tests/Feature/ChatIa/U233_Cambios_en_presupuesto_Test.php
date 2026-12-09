<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeAccionesDePantallaIaHelper as Catalogo;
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
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261204, unidad U4 (problema D2, alta) — herramienta `proponer_cambios_en_presupuesto`.
 *
 * 🔴 EL CASO REAL (Truvari, conversación 93, mensajes 1025-1027): la dueña pidió «sacale la bonificación al presupuesto»
 * y el asistente no tenía herramienta para editar un presupuesto: armó el `PUT api/budget/{budget}` a mano por
 * `accion_pantalla`, con el cuerpo «tal cual lo armó el modelo» (sin `id` en los renglones, sin `pivot.location`, con
 * listas en null) → «Undefined index: id/location» y «Invalid argument supplied for foreach()»; con un id equivocado
 * salieron renglones con nombres de bodega. La herramienta nueva arma el PUT desde el presupuesto completo y cambia
 * SÓLO lo pedido; el sistema calcula el total.
 *
 * Fixture (PLAN §6): presupuesto N° 990026 (el número es alto a propósito, como en el test 53: ningún presupuesto que
 * haya quedado en la base choca) de dos renglones, «VINO A» (precio 10.000 × 2, bonif. 10 %) y «VINO B» (5.000 × 1,
 * bonif. 10 %), total 22.500, con cliente y observaciones; sin confirmar.
 *
 * Los renglones de la tarjeta se comparan como «etiqueta: valor» para no atar el test a cómo se parte el texto.
 * Ningún test sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U233_Cambios_en_presupuesto_Test extends EmpresaTestCase
{
    /** Número del presupuesto del fixture. */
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

    /** @var Client */
    protected $cliente;

    protected function setUp(): void
    {
        parent::setUp();

        // 🔴 Nunca la clave real del .env.testing: este archivo no sale a la red.
        config(['services.anthropic.api_key' => 'clave-de-prueba-u233']);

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
    protected function crear_articulo_u233($nombre, $precio)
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
     * Arma el presupuesto del PLAN §6 directamente en la base (no pasa por el asistente: es el dato de partida).
     *
     * @return void
     */
    protected function armar_presupuesto()
    {
        $this->vino_a = $this->crear_articulo_u233('VINO A', 10000);
        $this->vino_b = $this->crear_articulo_u233('VINO B', 5000);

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
     * @param  AiConversation|null  $conversation  Si se omite, abre una nueva.
     * @return array{0: AiConversation, 1: AiMessage, 2: array}
     */
    protected function proponer(array $input, $conversation = null, $assistant = null)
    {
        if (is_null($conversation)) {
            list($conversation, $assistant) = $this->conversacion('Corregí el presupuesto');
        }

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
    // CA14-CA19
    // ---------------------------------------------------------------------

    /**
     * CA14: sacar la bonificación a todos → la tarjeta dice qué cambia en cada renglón y el total que calcula el sistema.
     *
     * @test
     */
    public function sacar_la_bonificacion_a_todos()
    {
        list(, , $respuesta) = $this->proponer(['numero' => self::NUMERO, 'bonificacion_todos' => 0]);

        $this->assertTrue(!empty($respuesta['ok']), 'La herramienta tiene que existir y armar la tarjeta: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $texto = $this->tarjeta_como_texto($respuesta['tarjeta_id']);

        $this->assertStringContainsString('VINO A: bonif. 10 % → 0 %', $texto);
        $this->assertStringContainsString('VINO B: bonif. 10 % → 0 %', $texto);
        $this->assertStringContainsString('Total: $ 22.500 → $ 25.000', $texto);

        // Proponer no escribe nada.
        $this->assertEqualsWithDelta(22500, (float) DB::table('budgets')->where('id', $this->presupuesto->id)->value('total'), 0.01);
    }

    /**
     * CA15: al confirmar quedan los MISMOS artículos y nombres (nada de renglones con nombres de bodega), cantidades y
     * precios iguales, sin bonificación; total 25.000; cliente, observaciones y estado intactos.
     *
     * @test
     */
    public function confirmar_conserva_articulos_y_datos()
    {
        $antes = $this->renglones_guardados();

        list($conversation, $assistant, $respuesta) = $this->proponer(['numero' => self::NUMERO, 'bonificacion_todos' => 0]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $despues = $this->renglones_guardados();

        $this->assertEqualsCanonicalizing(array_keys($antes), array_keys($despues), 'Los mismos article_id.');

        foreach ($antes as $article_id => $fila) {
            $this->assertSame($fila['name'], $despues[$article_id]['name'], 'El nombre del renglón no cambia.');
            $this->assertEqualsWithDelta($fila['amount'], $despues[$article_id]['amount'], 0.001);
            $this->assertEqualsWithDelta($fila['price'], $despues[$article_id]['price'], 0.001);
            $this->assertEqualsWithDelta(0, $despues[$article_id]['bonus'], 0.001, 'Sin bonificación.');
        }

        $presupuesto = DB::table('budgets')->where('id', $this->presupuesto->id)->first();

        $this->assertEqualsWithDelta(25000, (float) $presupuesto->total, 0.01);
        $this->assertSame((int) $this->cliente->id, (int) $presupuesto->client_id);
        $this->assertSame('Entrega en 48 hs', $presupuesto->observations);
        $this->assertSame(PropuestaPresupuestoIaHelper::ESTADO_SIN_CONFIRMAR, (int) $presupuesto->budget_status_id);
    }

    /**
     * CA16: cambiar la cantidad de un renglón por parte de su nombre; total por la cuenta del sistema
     * (A: 2 × 10.000 × 0,9 = 18.000; B: 3 × 5.000 × 0,9 = 13.500 → 31.500).
     *
     * @test
     */
    public function cambiar_cantidad_de_un_renglon()
    {
        list($conversation, $assistant, $respuesta) = $this->proponer(['numero' => self::NUMERO, 'renglones' => [['renglon' => 'vino b', 'cantidad' => 3]]]);

        $this->assertTrue(!empty($respuesta['ok']), 'La herramienta tiene que existir y armar la tarjeta: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $texto = $this->tarjeta_como_texto($respuesta['tarjeta_id']);

        $this->assertStringContainsString('VINO B: cantidad 1 → 3', $texto);
        $this->assertStringContainsString('$ 31.500', $texto);

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $this->assertEqualsWithDelta(31500, (float) DB::table('budgets')->where('id', $this->presupuesto->id)->value('total'), 0.01);

        $guardados = $this->renglones_guardados();

        $this->assertEqualsWithDelta(3, $guardados[(int) $this->vino_b->id]['amount'], 0.001);
        $this->assertEqualsWithDelta(2, $guardados[(int) $this->vino_a->id]['amount'], 0.001, 'El otro renglón no se toca.');
        $this->assertEqualsWithDelta(10, $guardados[(int) $this->vino_b->id]['bonus'], 0.001, 'La bonificación que no se pidió cambiar se conserva.');
    }

    /**
     * CA17: un renglón ambiguo («vino») devuelve `faltan` con las dos opciones y NO crea tarjeta; un presupuesto
     * confirmado da el error de «anularlo primero», también sin tarjeta.
     *
     * @test
     */
    public function renglon_ambiguo_y_presupuesto_confirmado()
    {
        list($conversation, $assistant, $respuesta) = $this->proponer(['numero' => self::NUMERO, 'renglones' => [['renglon' => 'vino', 'cantidad' => 3]]]);

        $texto = json_encode($respuesta, JSON_UNESCAPED_UNICODE);

        $this->assertArrayHasKey('faltan', $respuesta, 'Un renglón ambiguo pide aclarar: ' . $texto);
        $this->assertStringContainsString('VINO A', $texto);
        $this->assertStringContainsString('VINO B', $texto);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Sin tarjeta.');

        // Presupuesto confirmado: primero hay que anularlo.
        DB::table('budgets')->where('id', $this->presupuesto->id)->update(['budget_status_id' => 2]);

        list($conversation, , $respuesta) = $this->proponer(['numero' => self::NUMERO, 'bonificacion_todos' => 0]);

        $texto = json_encode($respuesta, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('está confirmado: para cambiarlo primero hay que anularlo', $texto);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Sin tarjeta.');
    }

    /**
     * CA18: `accion_pantalla` deja de armar el PUT del presupuesto a mano (lo cubre la herramienta nueva) y el motivo
     * lo dice; anular y confirmar siguen en el catálogo.
     *
     * @test
     */
    public function el_put_por_pantalla_va_a_la_herramienta()
    {
        $this->assertNull(Catalogo::declaracion('PUT', 'api/budget/{budget}'), 'El PUT del presupuesto sale del catálogo de acciones de pantalla.');
        $this->assertStringContainsString('proponer_cambios_en_presupuesto', (string) Catalogo::motivo_de_exclusion('PUT', 'api/budget/{budget}'));

        $acciones = [];

        foreach (Catalogo::todas() as $declaracion) {
            $acciones[] = $declaracion['accion'];
        }

        $this->assertContains('BudgetController@anular', $acciones);
        $this->assertContains('BudgetController@confirmar', $acciones);
    }

    /**
     * CA19: si el presupuesto se editó entre la tarjeta y la confirmación, confirmar da 409 (vencida) y no escribe nada.
     *
     * @test
     */
    public function vencida_da_409()
    {
        list($conversation, $assistant, $respuesta) = $this->proponer(['numero' => self::NUMERO, 'bonificacion_todos' => 0]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        // Alguien lo editó desde la pantalla después de armada la tarjeta.
        DB::table('budgets')->where('id', $this->presupuesto->id)->update(['observations' => 'Editado a mano', 'updated_at' => Carbon::now()->addMinutes(5)]);

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(409);

        $this->assertEqualsWithDelta(22500, (float) DB::table('budgets')->where('id', $this->presupuesto->id)->value('total'), 0.01, 'No escribió nada.');
        $this->assertEqualsWithDelta(10, $this->renglones_guardados()[(int) $this->vino_a->id]['bonus'], 0.001);
    }
}
