<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\PermisosDeLecturaIaHelper;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\PermissionEmpresa;
use App\Models\Provider;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261204, unidad U1 (problema E1, alta) — herramienta de lectura `consultar_faltantes`.
 *
 * 🔴 EL CASO REAL (San Cayetano, conversación 11, mensajes 31-32): «qué me falta de Lekons en la sucursal Pje.
 * Carmen Frías». No existía una consulta «qué falta de un proveedor en un depósito»: el modelo sumó a mano y dio un
 * total («23.356») que ningún dato respaldaba. La herramienta nueva devuelve la lista y el total calculados por el
 * sistema.
 *
 * Fixture común (el del PLAN §6): dueño con dos depósitos «LOCAL (PJE CARMEN FRIAS)» (A) y «DEPOSITO CENTRAL» (B),
 * proveedores «LEKONS» y «OTRO».
 *  - L1: A 0 (mínimo en A: 5), B 50.     - L2: A 2 (mínimo en A: 6).    - L3: A 10 (mínimo en A: 3).
 *  - L4: A 0 sin mínimo en A, pero `articles.stock_min` = 4.             - L5: sin fila en A, B 7.
 *  - O1 (proveedor OTRO): A 0 (mínimo 5).
 *
 * Los tests llaman a la herramienta por el despacho real del bucle (`execute_tool_calls`), así no dependen de la
 * firma interna del helper. Ninguno sale a la red: el modelo es un `Http::fake`.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U230_Faltantes_por_proveedor_y_deposito_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User El dueño del negocio. */
    protected $comercio;

    /** @var Address Depósito A: «LOCAL (PJE CARMEN FRIAS)». */
    protected $deposito_a;

    /** @var Address Depósito B: «DEPOSITO CENTRAL». */
    protected $deposito_b;

    /** @var array<string, Article> Los artículos del fixture por clave (L1…L5, O1). */
    protected $articulos = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u230',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u230',
            'services.deepseek.model'          => 'deepseek-general-u230',
            'services.deepseek.model_agil'     => 'deepseek-flash-u230',
            'services.deepseek.model_profundo' => 'deepseek-pro-u230',
            'services.deepseek.model_vision'   => 'deepseek-vision-u230',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio faltantes U230',
            'company_name' => 'Mayorista U230',
            'email'        => 'faltantes-u230-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();

        $this->armar_fixture();
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Arma los dos depósitos, los dos proveedores y los seis artículos del PLAN §6.
     *
     * @return void
     */
    protected function armar_fixture()
    {
        $this->deposito_a = Address::create(['street' => 'LOCAL (PJE CARMEN FRIAS)', 'user_id' => $this->comercio->id]);
        $this->deposito_b = Address::create(['street' => 'DEPOSITO CENTRAL', 'user_id' => $this->comercio->id]);

        $lekons = Provider::create(['name' => 'LEKONS', 'user_id' => $this->comercio->id]);
        $otro   = Provider::create(['name' => 'OTRO', 'user_id' => $this->comercio->id]);

        $this->articulos['L1'] = $this->articulo('Lekons L1 U230', $lekons, 50, null);
        $this->articulos['L2'] = $this->articulo('Lekons L2 U230', $lekons, 2, null);
        $this->articulos['L3'] = $this->articulo('Lekons L3 U230', $lekons, 10, null);
        // El mínimo GLOBAL del artículo (4) no cuenta cuando se pregunta por un depósito.
        $this->articulos['L4'] = $this->articulo('Lekons L4 U230', $lekons, 0, 4);
        $this->articulos['L5'] = $this->articulo('Lekons L5 U230', $lekons, 7, null);
        $this->articulos['O1'] = $this->articulo('Otro O1 U230', $otro, 0, null);

        // Depósito A: stock y mínimo propios del depósito.
        $this->articulos['L1']->addresses()->attach($this->deposito_a->id, ['amount' => 0, 'stock_min' => 5]);
        $this->articulos['L2']->addresses()->attach($this->deposito_a->id, ['amount' => 2, 'stock_min' => 6]);
        $this->articulos['L3']->addresses()->attach($this->deposito_a->id, ['amount' => 10, 'stock_min' => 3]);
        $this->articulos['L4']->addresses()->attach($this->deposito_a->id, ['amount' => 0]);
        $this->articulos['O1']->addresses()->attach($this->deposito_a->id, ['amount' => 0, 'stock_min' => 5]);

        // Depósito B: L1 tiene 50 y L5 tiene 7 (L5 no tiene fila en A: sin fila = sin stock en A).
        $this->articulos['L1']->addresses()->attach($this->deposito_b->id, ['amount' => 50]);
        $this->articulos['L5']->addresses()->attach($this->deposito_b->id, ['amount' => 7]);
    }

    /**
     * Un artículo activo del comercio.
     *
     * @param  string  $nombre
     * @param  Provider  $proveedor
     * @param  int|float  $stock  Stock total del artículo.
     * @param  int|null  $minimo_global  `articles.stock_min`.
     * @return Article
     */
    protected function articulo($nombre, Provider $proveedor, $stock, $minimo_global)
    {
        $articulo = Article::create([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 1000,
            'cost'        => 500,
            'stock'       => $stock,
            'iva_id'      => 2,
            'provider_id' => $proveedor->id,
        ]);

        if (!is_null($minimo_global)) {
            DB::table('articles')->where('id', $articulo->id)->update(['stock_min' => $minimo_global]);
        }

        return $articulo->fresh();
    }

    /**
     * Conversación de WhatsApp con el pedido y el mensaje del asistente pendiente.
     *
     * @param  string  $pedido
     * @param  int|null  $persona_id  Quien escribe (por defecto el dueño).
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido, $persona_id = null)
    {
        $conversation = AiConversation::create([
            'user_id'      => $this->comercio->id,
            'auth_user_id' => is_null($persona_id) ? $this->comercio->id : $persona_id,
        ]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Corre `consultar_faltantes` por el despacho real del bucle y devuelve lo que ve el modelo.
     *
     * @param  array  $input
     * @return array{0: bool, 1: array}  [es_error, cuerpo decodificado]
     */
    protected function faltantes(array $input)
    {
        list($conversation, $assistant) = $this->conversacion('qué me falta de Lekons');

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u230_' . uniqid(),
            'name'  => 'consultar_faltantes',
            'input' => $input,
        ]], $conversation, $assistant);

        $this->assertCount(1, $resultados);

        $cuerpo = json_decode($resultados[0]['content'], true);

        return [!empty($resultados[0]['is_error']) || (is_array($cuerpo) && isset($cuerpo['ok']) && $cuerpo['ok'] === false), is_array($cuerpo) ? $cuerpo : ['_crudo' => (string) $resultados[0]['content']]];
    }

    /**
     * Las filas de la respuesta (la lista cuyos elementos traen `articulo_id`), por nombre de artículo.
     * No depende del nombre de la clave que use la herramienta para la lista.
     *
     * @param  array  $cuerpo
     * @return array<string, array>  Fila por `articulo` (nombre).
     */
    protected function filas_por_nombre(array $cuerpo)
    {
        $filas = [];

        foreach ($cuerpo as $valor) {
            if (is_array($valor) && isset($valor[0]) && is_array($valor[0]) && array_key_exists('articulo_id', $valor[0])) {
                foreach ($valor as $fila) {
                    $filas[$fila['articulo']] = $fila;
                }
            }
        }

        return $filas;
    }

    protected function respuesta($stop_reason, array $bloques)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => $stop_reason,
            'content'     => $bloques,
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    protected function end_turn($texto)
    {
        return $this->respuesta('end_turn', [['type' => 'text', 'text' => $texto]]);
    }

    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U230)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake([
            'api.deepseek.com/*' => $secuencia,
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    protected function bodies_enviados()
    {
        $bodies = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $bodies[] = json_decode($par[0]->body(), true);
            }
        }

        return $bodies;
    }

    // ---------------------------------------------------------------------
    // CA1-CA3: la consulta
    // ---------------------------------------------------------------------

    /**
     * CA1: «Lekons» en «Pje, Carmen Frías» (con coma y tilde, que no es el nombre exacto) → L1, L2, L4 y L5; sin L3 ni O1.
     *
     * @test
     */
    public function faltantes_de_un_proveedor_en_un_deposito()
    {
        list($es_error, $cuerpo) = $this->faltantes(['proveedor' => 'Lekons', 'deposito' => 'Pje, Carmen Frías']);

        $this->assertFalse($es_error, 'La herramienta tiene que existir y resolver el depósito sin puntuación: ' . json_encode($cuerpo));

        $filas = $this->filas_por_nombre($cuerpo);

        $this->assertEqualsCanonicalizing(['Lekons L1 U230', 'Lekons L2 U230', 'Lekons L4 U230', 'Lekons L5 U230'], array_keys($filas), 'Sin L3 (tiene de sobra) ni O1 (otro proveedor).');

        $this->assertEquals(5, $filas['Lekons L1 U230']['faltan']);
        $this->assertEquals(4, $filas['Lekons L2 U230']['faltan']);
        $this->assertNull($filas['Lekons L4 U230']['faltan'], 'Sin mínimo en el depósito no hay cuánto falta.');
        $this->assertNull($filas['Lekons L5 U230']['faltan']);

        $this->assertEquals(9, $cuerpo['total_faltante']);
        $this->assertEquals(4, $cuerpo['articulos']);
        $this->assertSame('LOCAL (PJE CARMEN FRIAS)', $cuerpo['deposito']);
        $this->assertFalse((bool) $cuerpo['hay_mas']);
    }

    /**
     * CA2: `bajo_minimo` = sólo L1 y L2 (L4 no entra: con depósito no se usa el mínimo global); `sin_stock` = L1, L4 y L5.
     *
     * @test
     */
    public function solo_bajo_minimo_y_solo_sin_stock()
    {
        list($es_error, $cuerpo) = $this->faltantes(['proveedor' => 'Lekons', 'deposito' => 'Pje, Carmen Frías', 'solo' => 'bajo_minimo']);

        $this->assertFalse($es_error, json_encode($cuerpo));
        $this->assertEqualsCanonicalizing(['Lekons L1 U230', 'Lekons L2 U230'], array_keys($this->filas_por_nombre($cuerpo)));
        $this->assertEquals(9, $cuerpo['total_faltante']);

        list($es_error, $cuerpo) = $this->faltantes(['proveedor' => 'Lekons', 'deposito' => 'Pje, Carmen Frías', 'solo' => 'sin_stock']);

        $this->assertFalse($es_error, json_encode($cuerpo));
        $this->assertEqualsCanonicalizing(['Lekons L1 U230', 'Lekons L4 U230', 'Lekons L5 U230'], array_keys($this->filas_por_nombre($cuerpo)));
    }

    /**
     * CA3: sin proveedor ni depósito pide uno de los dos; un depósito inexistente da error con la lista de depósitos.
     *
     * @test
     */
    public function sin_filtros_o_deposito_inexistente()
    {
        list($es_error, $cuerpo) = $this->faltantes([]);

        $this->assertTrue($es_error, 'Sin proveedor ni depósito tiene que ser un error: ' . json_encode($cuerpo));
        $this->assertNotEmpty($cuerpo, 'El error tiene que venir con un mensaje (no un «herramienta desconocida» vacío).');
        $this->assertStringContainsString('proveedor', json_encode($cuerpo), 'El mensaje pide proveedor o depósito.');
        $this->assertStringNotContainsString('desconocida', json_encode($cuerpo));

        list($es_error, $cuerpo) = $this->faltantes(['proveedor' => 'Lekons', 'deposito' => 'Sucursal Marte']);

        $this->assertTrue($es_error);
        $this->assertStringContainsString('DEPOSITO CENTRAL', json_encode($cuerpo), 'El error lista los depósitos del negocio.');
        $this->assertStringNotContainsString('desconocida', json_encode($cuerpo));
    }

    // ---------------------------------------------------------------------
    // CA4-CA5: el turno y el permiso
    // ---------------------------------------------------------------------

    /**
     * CA4: el modelo pide `consultar_faltantes` y contesta con el total del sistema: 2 llamadas (sin reintento de
     * cifras) y la persona recibe ese texto.
     *
     * @test
     */
    public function el_turno_contesta_con_el_total_sin_reintento()
    {
        $texto_final = 'De Lekons en el local te faltan 9 unidades: Lekons L1 U230 (5) y Lekons L2 U230 (4).';

        $this->el_modelo_contesta([
            $this->respuesta('tool_use', [[
                'type'  => 'tool_use',
                'id'    => 'toolu_u230_' . uniqid(),
                'name'  => 'consultar_faltantes',
                'input' => ['proveedor' => 'Lekons', 'deposito' => 'Pje, Carmen Frías', 'solo' => 'bajo_minimo'],
            ]]),
            $this->end_turn($texto_final),
            // Si hubiera reintento de cifras, esta tercera respuesta lo dejaría grabado.
            $this->end_turn($texto_final),
        ]);

        list($conversation, $assistant) = $this->conversacion('¿Qué me falta de Lekons en Pje. Carmen Frías?');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $bodies = $this->bodies_enviados();

        $this->assertCount(2, $bodies, 'Consulta + respuesta: el total viene de la herramienta, no hay reintento de cifras.');
        $this->assertSame($texto_final, $texto);

        $nombres_de_herramientas = isset($bodies[0]['tools']) ? json_encode($bodies[0]['tools']) : '';
        $this->assertStringContainsString('consultar_faltantes', $nombres_de_herramientas, 'La herramienta se le ofrece al modelo en el canal de WhatsApp.');
    }

    /**
     * CA5: un empleado sin `article.index` recibe la negativa del gate de lectura para `consultar_faltantes`;
     * con `article.index` pasa.
     *
     * @test
     */
    public function el_empleado_sin_permiso_no_la_usa()
    {
        $empleado = User::create([
            'name'     => 'Empleado U230',
            'email'    => 'empleado-u230-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->comercio->id,
        ]);

        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $empleado->id]);

        $rechazo = PermisosDeLecturaIaHelper::rechazo($conversation, 'consultar_faltantes', ['proveedor' => 'Lekons']);

        $this->assertNotNull($rechazo, 'Sin article.index el gate tiene que rechazar consultar_faltantes.');
        $this->assertStringContainsString('artículos', $rechazo);

        // Con el permiso de ver artículos, pasa.
        $permiso = PermissionEmpresa::where('slug', 'article.index')->first();
        if (!$permiso) {
            $permiso = PermissionEmpresa::forceCreate(['slug' => 'article.index', 'name' => 'article.index']);
        }
        $empleado->permissions()->attach($permiso->id);

        $this->assertNull(PermisosDeLecturaIaHelper::rechazo($conversation, 'consultar_faltantes', ['proveedor' => 'Lekons']));
    }
}
