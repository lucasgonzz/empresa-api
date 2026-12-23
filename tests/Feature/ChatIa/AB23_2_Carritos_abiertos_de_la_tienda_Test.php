<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ProgresoIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\PermissionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\Mcp\McpHerramientasHelper;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261223 (AB2, CA5 a CA9) — los carritos abiertos de la tienda online.
 *
 * EL CASO REAL (Pesca Mayorista, conv 169): el dueño preguntó por los carritos abiertos y el asistente miró las cajas y después los
 * pedidos, porque no había herramienta que leyera `carts`.
 *
 * «Abierto» es lo mismo que en la tienda: del negocio, sin `order_id` y con al menos un renglón. Sólo lectura. PHP 7.4.
 *
 * @group chat-ia
 */
class AB23_2_Carritos_abiertos_de_la_tienda_Test extends TestCase
{
    use DatabaseTransactions;
    use OtorgaAgentesIa;

    const HERRAMIENTA = 'consultar_carritos_abiertos';

    /** @var User El dueño del negocio. */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba-ab23']);

        Carbon::setTestNow('2026-12-23 12:00:00');

        $this->comercio = $this->negocio();
        $this->otorgar_agentes_ia($this->comercio);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * @return User
     */
    protected function negocio()
    {
        return User::create(['name' => 'Tienda AB23', 'email' => 'ab23-2-' . uniqid() . '@test.local', 'password' => Hash::make('secret')]);
    }

    /**
     * Un artículo del negocio.
     *
     * @param  string  $nombre
     * @return int
     */
    protected function articulo($nombre)
    {
        return DB::table('articles')->insertGetId(['name' => $nombre, 'user_id' => $this->comercio->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Un carrito de la tienda.
     *
     * @param  array  $columnas  Las de `carts` que cambian.
     * @param  array  $renglones  Pares [cantidad, precio] de artículos.
     * @return int
     */
    protected function carrito(array $columnas = [], array $renglones = [])
    {
        $id = DB::table('carts')->insertGetId(array_merge([
            'user_id' => $this->comercio->id, 'created_at' => now(), 'updated_at' => now(),
        ], $columnas));

        foreach ($renglones as $i => $renglon) {
            DB::table('article_cart')->insert([
                'cart_id' => $id, 'article_id' => $this->articulo('zz-ab23 ARTICULO ' . $id . '-' . $i), 'amount' => $renglon[0], 'price' => $renglon[1],
            ]);
        }

        return $id;
    }

    /**
     * Corre la herramienta por el despacho real del bucle y devuelve el contenido crudo del tool_result.
     *
     * @param  array  $input
     * @param  User|null  $persona
     * @return string
     */
    protected function crudo(array $input, $persona = null)
    {
        $persona = is_null($persona) ? $this->comercio : $persona;

        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $persona->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => '¿cuáles son los carritos abiertos?', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type' => 'tool_use', 'id' => 'toolu_ab23_' . uniqid(), 'name' => self::HERRAMIENTA, 'input' => $input,
        ]], $conversation, $assistant);

        return (string) $resultados[0]['content'];
    }

    /**
     * La respuesta decodificada.
     *
     * @param  array  $input
     * @param  User|null  $persona
     * @return array
     */
    protected function consultar(array $input = [], $persona = null)
    {
        $crudo = $this->crudo($input, $persona);

        $cuerpo = json_decode($crudo, true);

        $this->assertIsArray($cuerpo, $crudo);

        return $cuerpo;
    }

    /**
     * El buyer del caso.
     *
     * @return int
     */
    protected function juan_perez()
    {
        return DB::table('buyers')->insertGetId([
            'name' => 'Juan', 'surname' => 'Pérez', 'phone' => '3415550001', 'email' => 'juan.ab23@test.local',
            'user_id' => $this->comercio->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Un empleado del negocio con exactamente esos permisos.
     *
     * @param  array<int, string>  $slugs
     * @return User
     */
    protected function empleado_con(array $slugs)
    {
        $empleado = User::create(['name' => 'Empleado AB23', 'email' => 'ab23-e-' . uniqid() . '@test.local', 'password' => Hash::make('secret'), 'owner_id' => $this->comercio->id]);

        $ids = [];

        foreach ($slugs as $slug) {
            $permiso = PermissionEmpresa::where('slug', $slug)->first()
                ?: PermissionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug, 'model_name' => 'order']);

            $ids[] = $permiso->id;
        }

        $empleado->permissions()->sync($ids);
        $empleado->load('permissions');

        return $empleado;
    }

    // ---------------------------------------------------------------------
    // CA5 a CA9
    // ---------------------------------------------------------------------

    /**
     * CA5: sólo los abiertos, del más nuevo al más viejo, con comprador, renglones y total.
     *
     * @test
     */
    public function ca5_lista_los_abiertos_con_comprador_renglones_y_total()
    {
        $c1 = $this->carrito(['buyer_id' => $this->juan_perez(), 'total' => 350, 'payment_id' => 777, 'updated_at' => '2026-12-22 10:00:00'], [[3, 100], [1, 50]]);
        $c2 = $this->carrito(['total' => null, 'updated_at' => '2026-12-21 09:00:00'], [[2, 75]]);
        $c3 = $this->carrito(['order_id' => 5, 'total' => 999], [[1, 999]]);
        $c4 = $this->carrito(['total' => 40]);
        $c5 = $this->carrito(['user_id' => $this->negocio()->id, 'total' => 10], [[1, 10]]);

        $respuesta = $this->consultar();

        $this->assertTrue($respuesta['ok'] ?? false, json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame(2, $respuesta['carritos_abiertos']);
        $this->assertEquals(500.00, $respuesta['total_en_pesos']);
        $this->assertSame(2, $respuesta['con_actividad_en_15_dias']);
        $this->assertSame([$c1, $c2], array_column($respuesta['carritos'], 'carrito_id'), 'Ni ' . implode(', ', [$c3, $c4, $c5]) . '.');

        list($primero, $segundo) = $respuesta['carritos'];

        $this->assertSame('Juan Pérez', $primero['comprador']);
        $this->assertSame('3415550001', $primero['telefono']);
        $this->assertSame('juan.ab23@test.local', $primero['email']);
        $this->assertCount(2, $primero['renglones']);
        $this->assertEquals([3, 1], array_column($primero['renglones'], 'cantidad'));
        $this->assertEquals([100, 50], array_column($primero['renglones'], 'precio'));
        $this->assertEquals(350, $primero['total']);
        $this->assertTrue($primero['pago_iniciado']);
        $this->assertSame('2026-12-22 10:00', $primero['ultima_actividad']);

        $this->assertSame('Sin identificar (visitante)', $segundo['comprador']);
        $this->assertEquals(150, $segundo['total']);
        $this->assertFalse($segundo['pago_iniciado']);
    }

    /**
     * CA6: el tope de la lista no recorta los totales; `limite` y `dias`.
     *
     * @test
     */
    public function ca6_tope_hay_mas_y_totales_completos()
    {
        for ($i = 0; $i < 12; $i++) {
            $this->carrito(['total' => 10, 'updated_at' => $i < 2 ? now()->subDays(30) : now()->subHours($i)], [[1, 10]]);
        }

        $por_defecto = $this->consultar();

        $this->assertSame(10, $por_defecto['carritos_en_esta_lista'] ?? null);
        $this->assertTrue($por_defecto['hay_mas']);
        $this->assertSame(12, $por_defecto['carritos_abiertos']);
        $this->assertEquals(120.00, $por_defecto['total_en_pesos']);

        $todos = $this->consultar(['limite' => 50]);

        $this->assertSame(12, $todos['carritos_en_esta_lista']);
        $this->assertFalse($todos['hay_mas']);

        $this->assertSame(10, $this->consultar(['dias' => 7])['carritos_abiertos']);
    }

    /**
     * CA7: un carrito con sólo un combo también es abierto.
     *
     * @test
     */
    public function ca7_un_carrito_con_solo_un_combo_es_abierto()
    {
        if (!Schema::hasTable('cart_combo')) {
            $this->markTestSkipped('La base no tiene cart_combo.');
        }

        $carrito = $this->carrito(['total' => 500]);

        $combo = DB::table('combos')->insertGetId(['num' => 1, 'name' => 'Combo asado', 'user_id' => $this->comercio->id, 'price' => 500, 'created_at' => now(), 'updated_at' => now()]);

        DB::table('cart_combo')->insert(['cart_id' => $carrito, 'combo_id' => $combo, 'amount' => 1, 'price' => 500]);

        $respuesta = $this->consultar();

        $this->assertSame(1, $respuesta['carritos_abiertos'] ?? null, json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame('combo', $respuesta['carritos'][0]['renglones'][0]['tipo']);
        $this->assertSame('Combo asado', $respuesta['carritos'][0]['renglones'][0]['nombre']);
    }

    /**
     * CA8: pide el permiso de ver los pedidos de la tienda.
     *
     * @test
     */
    public function ca8_sin_order_index_no_ve_los_carritos()
    {
        $this->carrito(['buyer_id' => $this->juan_perez(), 'total' => 10], [[1, 10]]);

        $sin = $this->crudo([], $this->empleado_con(['article.index']));
        $cuerpo = json_decode($sin, true);

        $this->assertNotEmpty($cuerpo['sin_permiso'] ?? null, $sin);
        $this->assertStringNotContainsString('Juan', $sin);

        $con = $this->consultar([], $this->empleado_con(['order.index']));

        $this->assertTrue($con['ok'] ?? false, json_encode($con, JSON_UNESCAPED_UNICODE));
        $this->assertSame('Juan Pérez', $con['carritos'][0]['comprador']);
    }

    /**
     * CA9: registrada al final, en todos los canales y en el MCP, con su etiqueta y su consigna.
     *
     * @test
     */
    public function ca9_registro_canales_mcp_progreso_y_consigna()
    {
        $service = new AsistenteIaService();

        $nombres = $service->nombres_de_lectura();

        $this->assertSame(self::HERRAMIENTA, $nombres[count($nombres) - 1], 'Al final del registro (prefijo del caché).');

        // Panel, WhatsApp y app.
        foreach ([[true, false, false], [true, true, false], [true, false, true]] as $canal) {
            $tools = $service->build_tools($canal[0], $canal[1], $this->comercio, $canal[2]);

            $this->assertContains(self::HERRAMIENTA, array_column($tools, 'name'), json_encode($canal));
        }

        $this->assertTrue(McpHerramientasHelper::existe(self::HERRAMIENTA));
        $this->assertSame('Revisando los carritos de la tienda…', ProgresoIaHelper::etiqueta(self::HERRAMIENTA));

        $descripcion = '';

        foreach ($service->herramientas_de_lectura() as $herramienta) {
            if ($herramienta['name'] === self::HERRAMIENTA) {
                $descripcion = $herramienta['description'];
            }
        }

        $this->assertStringContainsString('CARRITOS ABIERTOS DE LA TIENDA ONLINE', $descripcion);
        $this->assertStringContainsString('nunca las cajas', $descripcion);

        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        foreach ([[true, false, false], [false, false, false], [true, true, false], [true, false, true]] as $caso) {
            $prompt = $service->build_system_prompt($conversation, $this->comercio, $caso[0], $caso[1], $caso[2]);

            $this->assertSame(1, substr_count($prompt, 'son los carritos de la TIENDA ONLINE: consultar_carritos_abiertos'), json_encode($caso));
        }
    }
}
