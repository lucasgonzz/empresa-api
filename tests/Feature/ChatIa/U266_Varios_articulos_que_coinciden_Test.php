<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\PermisosIaHelper;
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
 * Misión asistente-diario-20261208, unidad U266 (I2 + I9, alta) — cuando la frase coincide con VARIOS artículos, el asistente no
 * elige uno en silencio.
 *
 * 🔴 EL CASO REAL (San Blas, «¿quién compró cemento hoy?»): «cemento» coincide con «CEMENTO BLANCO x 1 Kg.», «CEMENTO LOMA NEGRA x
 * 50 KG» y «CEMENTO PORTLAND LOMA NEGRA X 25 KG». `resolver_articulo` devolvía el primero por nombre (el blanco, que casi no se vende)
 * y el asistente contestó «cero». Además `consultar_quien_compro_un_articulo` no tenía «hoy» (sólo 7/30/90/365 días: se pidió «los
 * últimos 7 días») y no decía quién cargó cada venta.
 *
 * Contrato (CA5 a CA7 del PLAN):
 *  - `consultar_quien_compro_un_articulo` con varios candidatos SUMA a todos (`articulos_incluidos`, `articulo_id` null) y, siempre,
 *    suma AL FINAL `cargadas_por` (quién cargó las ventas). Con un solo candidato la respuesta es la de siempre más `cargadas_por`.
 *  - Nuevos `desde`/`hasta` (AAAA-MM-DD) para pedir «hoy».
 *  - `consultar_stock_por_deposito`, `consultar_compras_de_un_articulo` y `consultar_interesados_en_un_articulo` siguen contestando
 *    sobre el primero, pero con `otros_que_coinciden` al final: nunca más en silencio.
 *  - Un empleado que sólo ve las ventas de hoy puede pedir «hoy» (desde = hasta = hoy) pero no `dias`.
 *
 * Nada sale a la red. IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U266_Varios_articulos_que_coinciden_Test extends EmpresaTestCase
{
    /** @var User El dueño autenticado del fixture. */
    protected $dueno;

    /** @var Article «CEMENTO BLANCO x 1 Kg.» (el que gana por orden alfabético). */
    protected $blanco;

    /** @var Article «CEMENTO LOMA NEGRA x 50 KG». */
    protected $loma_negra;

    /** @var Article «CEMENTO PORTLAND LOMA NEGRA X 25 KG» (el que de verdad se vende). */
    protected $portland;

    /** @var User Empleado que carga ventas. */
    protected $leonardo;

    /** @var User Empleado que carga ventas. */
    protected $darian;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key' => null,
            'services.deepseek.api_key'  => 'clave-deepseek-de-prueba-u266',
            'broadcasting.default'       => 'null',
        ]);

        $this->dueno = auth()->user();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        $this->blanco     = $this->articulo_llamado('CEMENTO BLANCO x 1 Kg.');
        $this->loma_negra = $this->articulo_llamado('CEMENTO LOMA NEGRA x 50 KG');
        $this->portland   = $this->articulo_llamado('CEMENTO PORTLAND LOMA NEGRA X 25 KG');

        $this->leonardo = $this->empleado_llamado('LEONARDO');
        $this->darian   = $this->empleado_llamado('DARIAN');
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Un artículo activo del dueño.
     *
     * @param  string  $nombre
     * @return Article
     */
    protected function articulo_llamado($nombre)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 1000,
            'cost'        => 500,
            'stock'       => 10,
            'iva_id'      => 2,
        ])->fresh();
    }

    /**
     * Un empleado del dueño con el nombre pedido.
     *
     * @param  string  $nombre
     * @return User
     */
    protected function empleado_llamado($nombre)
    {
        return User::create([
            'name'     => $nombre,
            'email'    => 'u266-' . strtolower($nombre) . '-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->dueno->id,
        ]);
    }

    /**
     * Un empleado del dueño con EXACTAMENTE los permisos pedidos.
     *
     * @param  array<int, string>  $slugs
     * @return User
     */
    protected function empleado_con(array $slugs)
    {
        $empleado = $this->empleado_llamado('EMPLEADO' . uniqid());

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

    /**
     * Una venta de HOY con un renglón y su fila de `article_purchases` escrita por el sistema, cargada por el empleado pedido.
     *
     * @param  Article  $articulo
     * @param  float  $unidades
     * @param  User  $quien
     * @return Sale
     */
    protected function venta_de($articulo, $unidades, User $quien)
    {
        $venta = Sale::create([
            'user_id'     => $this->dueno->id,
            'employee_id' => $quien->id,
            'total'       => $unidades * 1000,
            'terminada'   => 1,
            'moneda_id'   => 1,
            'created_at'  => now(),
        ]);

        $venta->articles()->attach($articulo->id, ['amount' => $unidades, 'price' => 1000, 'cost' => 500]);

        (new ArticlePurchaseHelper())->set_article_purcase($venta->fresh());

        return $venta;
    }

    /**
     * Las ventas del caso real: hoy se vendió el Portland por 10 (LEONARDO), 40 (LEONARDO) y 10 (DARIAN) unidades.
     *
     * @return void
     */
    protected function ventas_del_dia()
    {
        $this->venta_de($this->portland, 10, $this->leonardo);
        $this->venta_de($this->portland, 40, $this->leonardo);
        $this->venta_de($this->portland, 10, $this->darian);
    }

    /**
     * Conversación de la persona con el assistant pendiente.
     *
     * @param  User|null  $persona
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion_de($persona = null)
    {
        $persona = is_null($persona) ? $this->dueno : $persona;

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $persona->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => '¿Quién compró cemento hoy?', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * Corre una herramienta por el despacho real del bucle y devuelve el cuerpo decodificado (con el `is_error` si lo hubo).
     *
     * @param  string  $herramienta
     * @param  array  $input
     * @param  User|null  $persona
     * @return array
     */
    protected function llamar($herramienta, array $input, $persona = null)
    {
        list($conversation, $assistant) = $this->conversacion_de($persona);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u266_' . uniqid(),
            'name'  => $herramienta,
            'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return $cuerpo;
    }

    /**
     * Las unidades por nombre de cada elemento de una lista `[{<clave_nombre>, unidades, …}]`.
     *
     * @param  array  $lista
     * @param  string  $clave_nombre
     * @return array<string, float>
     */
    protected function unidades_por($lista, $clave_nombre)
    {
        $mapa = [];

        foreach ($lista as $fila) {
            $mapa[$fila[$clave_nombre]] = (float) $fila['unidades'];
        }

        return $mapa;
    }

    // ---------------------------------------------------------------------
    // CA5
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA5 (reproduce I2): «cemento» con desde = hasta = hoy suma los TRES artículos (60 unidades, todas del Portland), no
     * contesta sobre «CEMENTO BLANCO» (hoy da 0), y dice quién cargó: LEONARDO 50 y DARIAN 10.
     *
     * @test
     */
    public function test_cemento_suma_las_variantes_y_dice_quien_cargo()
    {
        $this->ventas_del_dia();

        $hoy = Carbon::today()->toDateString();

        $cuerpo = $this->llamar('consultar_quien_compro_un_articulo', ['busqueda' => 'cemento', 'desde' => $hoy, 'hasta' => $hoy]);

        $this->assertArrayNotHasKey('error', $cuerpo, json_encode($cuerpo));

        $this->assertEqualsWithDelta(60, (float) $cuerpo['unidades_vendidas_en_total'], 0.005, 'Suma las tres variantes: ' . json_encode($cuerpo));
        $this->assertNull($cuerpo['articulo_id'], 'No es UN artículo: articulo_id va en null.');
        $this->assertStringContainsString('3 artículos que coinciden con «cemento»', (string) $cuerpo['articulo']);

        $this->assertArrayHasKey('articulos_incluidos', $cuerpo, json_encode($cuerpo));
        $this->assertCount(3, $cuerpo['articulos_incluidos'], 'Van TODOS los candidatos, también los de 0.');

        $por_id = [];

        foreach ($cuerpo['articulos_incluidos'] as $incluido) {
            $por_id[(int) $incluido['articulo_id']] = (float) $incluido['unidades'];

            $this->assertArrayHasKey('articulo', $incluido);
            $this->assertArrayHasKey('ventas', $incluido);
            $this->assertArrayHasKey('monto_en_pesos', $incluido);
        }

        $this->assertEqualsWithDelta(60, $por_id[$this->portland->id], 0.005);
        $this->assertEqualsWithDelta(0, $por_id[$this->blanco->id], 0.005);
        $this->assertEqualsWithDelta(0, $por_id[$this->loma_negra->id], 0.005);

        $this->assertStringContainsString('Sumé estos 3 artículos', (string) $cuerpo['nota'], 'La nota dice que se sumaron y manda a desglosar.');

        $this->assertArrayHasKey('cargadas_por', $cuerpo, json_encode($cuerpo));

        $cargadas = $this->unidades_por($cuerpo['cargadas_por'], 'empleado');

        $this->assertEqualsWithDelta(50, $cargadas['LEONARDO'], 0.005, json_encode($cuerpo['cargadas_por']));
        $this->assertEqualsWithDelta(10, $cargadas['DARIAN'], 0.005, json_encode($cuerpo['cargadas_por']));
    }

    // ---------------------------------------------------------------------
    // CA6
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA6: con un solo candidato («cemento portland») la respuesta es la de siempre —con el `articulo_id` del Portland y sin
     * `articulos_incluidos`— y suma `cargadas_por` como ÚLTIMA clave.
     *
     * @test
     */
    public function test_un_solo_candidato_respuesta_de_siempre()
    {
        $this->ventas_del_dia();

        $cuerpo = $this->llamar('consultar_quien_compro_un_articulo', ['busqueda' => 'cemento portland']);

        $this->assertArrayNotHasKey('error', $cuerpo, json_encode($cuerpo));
        $this->assertSame((int) $this->portland->id, (int) $cuerpo['articulo_id']);
        $this->assertSame($this->portland->name, $cuerpo['articulo']);
        $this->assertArrayNotHasKey('articulos_incluidos', $cuerpo, 'Un solo candidato: nada que desglosar.');
        $this->assertEqualsWithDelta(60, (float) $cuerpo['unidades_vendidas_en_total'], 0.005);

        $this->assertArrayHasKey('cargadas_por', $cuerpo, json_encode(array_keys($cuerpo)));

        $claves = array_keys($cuerpo);

        $this->assertSame('cargadas_por', end($claves), '`cargadas_por` va al final de la respuesta (después de todo lo de hoy).');

        $cargadas = $this->unidades_por($cuerpo['cargadas_por'], 'empleado');

        $this->assertEqualsWithDelta(50, $cargadas['LEONARDO'], 0.005);
        $this->assertEqualsWithDelta(10, $cargadas['DARIAN'], 0.005);
    }

    /**
     * 🔴 CA6: stock por depósito, compras e interesados con «cemento» siguen contestando sobre el primero pero traen
     * `otros_que_coinciden` (los otros 2, con id y nombre) y la nota que lo dice. Nunca más en silencio.
     *
     * @test
     */
    public function test_otras_consultas_avisan_las_otras_coincidencias()
    {
        foreach (['consultar_stock_por_deposito', 'consultar_compras_de_un_articulo', 'consultar_interesados_en_un_articulo'] as $herramienta) {

            $cuerpo = $this->llamar($herramienta, ['busqueda' => 'cemento']);

            $this->assertArrayHasKey('otros_que_coinciden', $cuerpo, $herramienta . ' avisa las otras coincidencias: ' . json_encode(array_keys($cuerpo)));
            $this->assertArrayHasKey('nota_de_coincidencias', $cuerpo, $herramienta);

            $otros = [];

            foreach ($cuerpo['otros_que_coinciden'] as $otro) {
                $this->assertArrayHasKey('articulo_id', $otro, $herramienta);
                $this->assertArrayHasKey('nombre', $otro, $herramienta);

                $otros[(int) $otro['articulo_id']] = $otro['nombre'];
            }

            $this->assertCount(2, $otros, $herramienta . ': contestó sobre el primero (el blanco) y avisa los otros dos: ' . json_encode($cuerpo['otros_que_coinciden']));
            $this->assertSame($this->loma_negra->name, $otros[(int) $this->loma_negra->id], $herramienta);
            $this->assertSame($this->portland->name, $otros[(int) $this->portland->id], $herramienta);
        }
    }

    // ---------------------------------------------------------------------
    // CA7
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA7: un empleado con `sale.index` y SIN `sale.index.previus_days` (sólo ve las ventas de hoy) puede pedir quién compró un
     * artículo con desde = hasta = hoy, y con `dias` 7 sigue recibiendo el mensaje de días anteriores de siempre.
     *
     * @test
     */
    public function test_empleado_de_solo_hoy_puede_pedir_hoy()
    {
        $this->ventas_del_dia();

        $empleado = $this->empleado_con(['sale.index']);

        $hoy = Carbon::today()->toDateString();

        $de_hoy = $this->llamar('consultar_quien_compro_un_articulo', ['busqueda' => 'cemento portland', 'desde' => $hoy, 'hasta' => $hoy], $empleado);

        $this->assertEmpty($de_hoy['sin_permiso'] ?? null, 'Pedir hoy no se rechaza: ' . json_encode($de_hoy));
        $this->assertArrayHasKey('unidades_vendidas_en_total', $de_hoy, json_encode($de_hoy));

        $de_siete_dias = $this->llamar('consultar_quien_compro_un_articulo', ['busqueda' => 'cemento portland', 'dias' => 7], $empleado);

        $this->assertTrue(!empty($de_siete_dias['sin_permiso']), 'Con dias 7 sí se rechaza: ' . json_encode($de_siete_dias));
        $this->assertSame(PermisosIaHelper::mensaje_sin_permiso_de_dias_anteriores('ventas'), $de_siete_dias['motivo']);
    }
}
