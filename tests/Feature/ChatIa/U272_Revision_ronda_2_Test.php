<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\MovimientosDeStockIaHelper;
use App\Http\Controllers\Helpers\sale\ArticlePurchaseHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\PermissionEmpresa;
use App\Models\Sale;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261208, ronda 2 de la revisión (REVISION-1.md): cuatro correcciones.
 *
 *  1. Una fecha con hora («2026-12-08T00:00:00») no puede pasar el permiso de «sólo hoy» y dejar la consulta sin filtro de fecha.
 *  2. Un empleado que no puede exportar el Excel de ventas recibe, al final de la respuesta, una `alternativa`.
 *  3. `exportar_ventas_excel` no es una lectura «sin efectos» (guarda un archivo): igual que `exportar_excel`.
 *  4. `consultar_movimientos_de_stock` con una fecha inválida devuelve un error en castellano, sin excepción.
 *
 * PHP 7.4: sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U272_Revision_ronda_2_Test extends EmpresaTestCase
{
    /** @var User */
    protected $dueno;

    /** @var Article */
    protected $articulo;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key' => null,
            'services.deepseek.api_key'  => 'clave-deepseek-de-prueba-u272',
            'broadcasting.default'       => 'null',
        ]);

        $this->dueno = auth()->user();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        $this->articulo = Article::create([
            'name' => 'TORNILLO U272', 'user_id' => $this->dueno->id, 'status' => 'active',
            'final_price' => 1000, 'cost' => 500, 'stock' => 10, 'iva_id' => 2,
        ])->fresh();
    }

    /** Un empleado con EXACTAMENTE los permisos pedidos. */
    protected function empleado_con(array $slugs)
    {
        $empleado = User::create([
            'name' => 'EMPLEADO U272', 'email' => 'u272-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'), 'owner_id' => $this->dueno->id,
        ]);

        $ids = [];

        foreach ($slugs as $slug) {
            $permiso = PermissionEmpresa::where('slug', $slug)->first()
                ?: PermissionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug, 'model_name' => 'Asistente']);

            $ids[] = $permiso->id;
        }

        $empleado->permissions()->sync($ids);
        $empleado->load('permissions');

        return $empleado;
    }

    /** Una venta del artículo en la fecha dada. */
    protected function venta_de($unidades, $cuando)
    {
        $venta = Sale::create([
            'user_id' => $this->dueno->id, 'employee_id' => $this->dueno->id, 'total' => $unidades * 1000,
            'terminada' => 1, 'moneda_id' => 1, 'created_at' => $cuando,
        ]);

        $venta->articles()->attach($this->articulo->id, ['amount' => $unidades, 'price' => 1000, 'cost' => 500]);

        (new ArticlePurchaseHelper())->set_article_purcase($venta->fresh());

        return $venta;
    }

    /** Corre una herramienta por el despacho real y devuelve el cuerpo decodificado. */
    protected function llamar($herramienta, array $input, $persona)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $persona->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'consulta', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type' => 'tool_use', 'id' => 'toolu_u272_' . uniqid(), 'name' => $herramienta, 'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return $cuerpo;
    }

    /**
     * 🔴 (1) Un empleado de sólo hoy con fechas «con hora» de hoy: o se rechaza, o se trata como hoy (sólo las 10 unidades de hoy).
     * Nunca pasa el permiso y queda sin filtro (15 unidades = toda la historia).
     *
     * @test
     */
    public function test_fecha_con_hora_no_saltea_el_permiso_de_solo_hoy()
    {
        $this->venta_de(10, Carbon::now());
        $this->venta_de(5, Carbon::now()->subDays(3));

        $empleado = $this->empleado_con(['sale.index']);

        $hoy = Carbon::today()->toDateString();

        foreach (['T', ' '] as $separador) {

            $cuerpo = $this->llamar('consultar_quien_compro_un_articulo', [
                'busqueda' => 'tornillo u272', 'desde' => $hoy . $separador . '00:00:00', 'hasta' => $hoy . $separador . '23:59:59',
            ], $empleado);

            if (empty($cuerpo['sin_permiso'])) {

                $this->assertEqualsWithDelta(10, (float) $cuerpo['unidades_vendidas_en_total'], 0.005, 'Si pasa, filtra por hoy (no toda la historia): ' . json_encode($cuerpo));
            }
        }

        $viejo = Carbon::today()->subDays(3)->toDateString();

        $de_otro_dia = $this->llamar('consultar_quien_compro_un_articulo', [
            'busqueda' => 'tornillo u272', 'desde' => $viejo . 'T00:00:00', 'hasta' => $viejo . 'T23:59:59',
        ], $empleado);

        $this->assertTrue(!empty($de_otro_dia['sin_permiso']), 'Otro día con hora: rechazo. ' . json_encode($de_otro_dia));
    }

    /**
     * 🔴 (2) El empleado que no puede exportar recibe el `error` de siempre y, AL FINAL, una `alternativa` (pantalla de Ventas y
     * entrega por tandas por el chat); la descripción de la herramienta y el prompt lo dicen.
     *
     * @test
     */
    public function test_negativa_de_excel_trae_alternativa()
    {
        $empleado = $this->empleado_con(['sale.index']);

        $cuerpo = $this->llamar('exportar_ventas_excel', ['desde' => '2026-12-01', 'hasta' => '2026-12-07'], $empleado);

        $this->assertSame('Solo el dueño o un administrador puede exportar las ventas a Excel.', $cuerpo['error']);
        $this->assertArrayHasKey('alternativa', $cuerpo, json_encode($cuerpo));

        $claves = array_keys($cuerpo);

        $this->assertSame('alternativa', end($claves), '`alternativa` va al final.');
        $this->assertStringContainsString('Ventas', (string) $cuerpo['alternativa']);
        $this->assertStringContainsString('tandas', (string) $cuerpo['alternativa']);

        $servicio = new AsistenteIaService();

        $descripcion = '';

        foreach ($servicio->herramientas_de_lectura() as $herramienta) {
            if ($herramienta['name'] === 'exportar_ventas_excel') {
                $descripcion = $herramienta['description'];
                $this->assertLessThanOrEqual(700, mb_strlen($descripcion));
            }
        }

        $this->assertStringContainsString('alternativa', $descripcion);

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);
        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'hola', 'estado' => 'listo']);

        $prompt = $servicio->build_system_prompt($conversation, $this->dueno, true, false, false);

        $this->assertStringContainsString('por tandas', $prompt);
    }

    /**
     * 🔴 (3) exportar_ventas_excel guarda un archivo: no es una lectura sin efectos.
     *
     * @test
     */
    public function test_exportar_ventas_excel_no_es_lectura_sin_efectos()
    {
        $metodo = new \ReflectionMethod(AsistenteIaService::class, 'es_lectura_sin_efectos');
        $metodo->setAccessible(true);

        $servicio = new AsistenteIaService();

        $this->assertFalse($metodo->invoke($servicio, 'exportar_ventas_excel'));
        $this->assertFalse($metodo->invoke($servicio, 'exportar_excel'), 'Precondición: el hermano ya lo es.');
        $this->assertTrue($metodo->invoke($servicio, 'consultar_movimientos_de_stock'), 'Una consulta sigue siéndolo.');
    }

    /**
     * 🔴 (4) Una fecha inválida en los movimientos de stock da un error en castellano de la herramienta, sin excepción.
     *
     * @test
     */
    public function test_movimientos_con_fecha_invalida_dan_error_en_castellano()
    {
        foreach (['hoy', 'basura', '2026-13-45', '08/12/2026'] as $invalida) {

            foreach (['desde', 'hasta'] as $clave) {

                $cuerpo = MovimientosDeStockIaHelper::consultar($this->dueno->id, null, ['articulo_id' => $this->articulo->id, $clave => $invalida]);

                $this->assertArrayHasKey('error', $cuerpo, $clave . '=' . $invalida);
                $this->assertStringContainsString('AAAA-MM-DD', (string) $cuerpo['error']);
            }
        }
    }
}
