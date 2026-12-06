<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Http\Controllers\Helpers\MasiveUpdateHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\MasiveUpdate;
use App\Models\PermissionEmpresa;
use App\Models\Provider;
use App\Models\ProviderOrder;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use App\Events\BackgroundProcessUpdated;
use Tests\Feature\Compras\ComprasTestCase;

/**
 * Misión asistente-diario-20261206, unidad U1 (G1 + G5, alta) — la herramienta de lectura
 * `consultar_historial_de_articulo`: qué le cambió a un artículo, cuándo y desde dónde.
 *
 * 🔴 EL CASO REAL G1 (Pesca Mayorista, conv. 71): tres masivas sobre la «caña 180 cm» (costo 3.090, sin margen): precio final
 * +8 %, costo +8 % y margen setear 0. El costo se subió UNA sola vez, pero el asistente dijo «el costo está incrementado dos
 * veces» y «no tengo el costo original»: ninguna herramienta lee `masive_update_article.changes_json`, que sí guarda el
 * antes→después de cada masiva.
 *
 * 🔴 EL CASO REAL G5 (Ferre Total, conv. 125): una compra con «Actualizar precios» cambió el proveedor y el código de proveedor
 * de la ficha y el asistente se contradijo. La regla de la compra es deliberada (P1: se deja); el asistente tiene que poder
 * explicarla con el historial (`audit_logs`): «la compra N° …», proveedor A→B, código COD-A→COD-B.
 *
 * Los tests de esta clase usan el dueño y el fixture de `TestingFerreteriaSeeder` (como los de compras: la compra se carga por
 * el endpoint real `api/provider-order`). Nada sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U249_Historial_de_articulo_masivas_y_compras_Test extends ComprasTestCase
{
    const HERRAMIENTA = 'consultar_historial_de_articulo';

    /** @var User El dueño autenticado del fixture. */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key' => null,
            'services.deepseek.api_key'  => 'clave-deepseek-de-prueba-u249',
            'broadcasting.default'       => 'null',
        ]);

        $this->comercio = auth()->user();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (!$extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }

        $this->comercio->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->comercio->load('extencions');
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Un artículo activo del dueño.
     *
     * @param  array  $atributos
     * @return Article
     */
    protected function articulo_del_historial(array $atributos = [])
    {
        return Article::create(array_merge([
            'name'    => 'Artículo U249 ' . uniqid(),
            'user_id' => $this->comercio->id,
            'status'  => 'active',
        ], $atributos))->fresh();
    }

    /**
     * Conversación de la persona con el assistant pendiente.
     *
     * @param  User|null  $persona
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion_de($persona = null)
    {
        $persona = is_null($persona) ? $this->comercio : $persona;

        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $persona->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => '¿Qué le pasó a este artículo?', 'estado' => 'listo']);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Corre `consultar_historial_de_articulo` por el despacho real del bucle y devuelve el cuerpo decodificado (sin exigir
     * que no sea un error: cada test mira lo que le toca).
     *
     * @param  array  $input
     * @param  User|null  $persona
     * @return array
     */
    protected function historial(array $input, $persona = null)
    {
        list($conversation, $assistant) = $this->conversacion_de($persona);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u249_' . uniqid(),
            'name'  => self::HERRAMIENTA,
            'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return $cuerpo;
    }

    /**
     * Confirma por la tarjeta del asistente una masiva sobre el artículo y la procesa a mano (como el worker). Después le
     * pone a la masiva y a su pivote una fecha propia (hace `$minutos` minutos) para que el orden sea determinista.
     *
     * @param  Article  $articulo
     * @param  array  $cambios  Los cambios de la herramienta `proponer_actualizacion_masiva`.
     * @param  int  $minutos  Hace cuántos minutos «ocurrió».
     * @return MasiveUpdate
     */
    protected function masiva_por_el_asistente(Article $articulo, array $cambios, $minutos)
    {
        list($conversation, $assistant) = $this->conversacion_de();

        $respuesta = PropuestaActualizacionMasivaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, [
            'filtros' => [['campo' => 'nombre', 'operador' => 'contiene', 'valor' => $articulo->name]],
            'cambios' => $cambios,
        ]);

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        $assistant->estado = 'listo';
        $assistant->save();

        Queue::fake();
        Event::fake([BackgroundProcessUpdated::class]);

        Auth::forgetGuards();
        $this->actingAs($this->comercio, 'web');

        $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $respuesta['tarjeta_id'] . '/confirmar')->assertStatus(200);

        $masiva = MasiveUpdate::where('user_id', $this->comercio->id)->orderBy('id', 'DESC')->first();

        $this->assertNotNull($masiva);

        Notification::fake();
        MasiveUpdateHelper::process_update($masiva->fresh());

        $this->assertSame('completed', $masiva->fresh()->status);

        $momento = Carbon::now()->subMinutes($minutos)->format('Y-m-d H:i:s');

        DB::table('masive_updates')->where('id', $masiva->id)->update(['created_at' => $momento]);
        DB::table('masive_update_article')->where('masive_update_id', $masiva->id)->update(['created_at' => $momento]);

        return $masiva->fresh();
    }

    /**
     * Los renglones de campos de un cambio, indexados por su etiqueta en minúsculas.
     *
     * @param  array  $cambio
     * @return array<string, array>
     */
    protected function campos_por_etiqueta(array $cambio)
    {
        $campos = [];

        foreach ($cambio['campos'] as $campo) {
            $campos[mb_strtolower($campo['campo'])] = $campo;
        }

        return $campos;
    }

    /**
     * El renglón de campos cuya etiqueta contiene el texto (en minúsculas) y NO contiene ninguna de las exclusiones.
     *
     * @param  array  $cambio
     * @param  string  $contiene
     * @param  array  $excluye
     * @return array|null
     */
    protected function campo_con(array $cambio, $contiene, array $excluye = [])
    {
        foreach ($this->campos_por_etiqueta($cambio) as $etiqueta => $campo) {
            if (strpos($etiqueta, $contiene) === false) {
                continue;
            }

            foreach ($excluye as $excluido) {
                if (strpos($etiqueta, $excluido) !== false) {
                    continue 2;
                }
            }

            return $campo;
        }

        return null;
    }

    // ---------------------------------------------------------------------
    // CA1 (reproduce G1)
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA1: el artículo con costo 3.090 y sin margen pasa por tres masivas del asistente (precio final +8 %, costo +8 %, margen
     * setear 0). La herramienta devuelve el estado actual (costo 3.337,2, margen 0, precio final 3.337,2) y los tres cambios con su
     * antes→después: margen 0→8, costo 3.090→3.337,2 y margen 8→0, del más nuevo al más viejo. El costo se subió UNA sola vez.
     *
     * @test
     */
    public function test_tres_masivas_dejan_el_antes_y_despues_de_costo_y_margen()
    {
        // Preparación del escenario del caso real (sin IVA ni otras reglas que suban el precio): el seeder del dueño trae un impuesto
        // sobre ventas activo (IIBB 3,5 %, se aplica dividiendo por 0,965) y el IVA 21 % es el default de la columna; se apagan para
        // que el precio final sea el de la masiva y no el de esas reglas. No cambia ninguna aserción ni valor esperado.
        DB::table('sale_taxes')->where('user_id', $this->comercio->id)->update(['activo' => 0]);

        $articulo = $this->articulo_del_historial([
            'name'            => 'Caña 180 cm U249',
            'cost'            => 3090,
            'iva_id'          => null,
            'percentage_gain' => 0,
            'final_price'     => 3090,
        ]);

        $masiva_1 = $this->masiva_por_el_asistente($articulo, [['campo' => 'precio_final', 'operacion' => 'subir_porcentaje', 'valor' => 8]], 30);
        $masiva_2 = $this->masiva_por_el_asistente($articulo, [['campo' => 'costo', 'operacion' => 'subir_porcentaje', 'valor' => 8]], 20);
        $masiva_3 = $this->masiva_por_el_asistente($articulo, [['campo' => 'margen_de_ganancia', 'operacion' => 'setear', 'valor' => 0]], 10);

        // Precondición del fixture: así quedó el artículo (la herramienta tiene que decir lo mismo).
        $this->assertEqualsWithDelta(3337.2, (float) $articulo->fresh()->cost, 0.005, 'Precondición: el costo se subió una sola vez.');

        $cuerpo = $this->historial(['articulo_id' => $articulo->id]);

        $this->assertArrayNotHasKey('error', $cuerpo, json_encode($cuerpo));
        $this->assertArrayHasKey('actual', $cuerpo, json_encode($cuerpo));
        $this->assertEqualsWithDelta(3337.2, (float) $cuerpo['actual']['costo'], 0.005);
        $this->assertEqualsWithDelta(0, (float) $cuerpo['actual']['margen'], 0.005);
        $this->assertEqualsWithDelta(3337.2, (float) $cuerpo['actual']['precio_final'], 0.005);

        $desde_masivas = [];

        foreach ($cuerpo['cambios'] as $cambio) {
            if (strpos($cambio['desde'], 'actualización masiva #') === 0) {
                $desde_masivas[] = $cambio;
            }
        }

        $this->assertCount(3, $desde_masivas, 'Tres masivas, tres cambios: ' . json_encode($cuerpo['cambios']));

        // Del más nuevo al más viejo.
        $this->assertSame('actualización masiva #' . $masiva_3->id, $desde_masivas[0]['desde']);
        $this->assertSame('actualización masiva #' . $masiva_2->id, $desde_masivas[1]['desde']);
        $this->assertSame('actualización masiva #' . $masiva_1->id, $desde_masivas[2]['desde']);

        $margen_ultima = $this->campo_con($desde_masivas[0], 'margen');
        $this->assertNotNull($margen_ultima, json_encode($desde_masivas[0]));
        $this->assertEqualsWithDelta(8, (float) $margen_ultima['antes'], 0.005);
        $this->assertEqualsWithDelta(0, (float) $margen_ultima['despues'], 0.005);

        $costo_medio = $this->campo_con($desde_masivas[1], 'costo');
        $this->assertNotNull($costo_medio, json_encode($desde_masivas[1]));
        $this->assertEqualsWithDelta(3090, (float) $costo_medio['antes'], 0.005);
        $this->assertEqualsWithDelta(3337.2, (float) $costo_medio['despues'], 0.005);

        $margen_primera = $this->campo_con($desde_masivas[2], 'margen');
        $this->assertNotNull($margen_primera, json_encode($desde_masivas[2]));
        $this->assertEqualsWithDelta(0, (float) $margen_primera['antes'], 0.005);
        $this->assertEqualsWithDelta(8, (float) $margen_primera['despues'], 0.005);

        // El costo aparece cambiado en UNA sola de las tres: nada de «dos veces».
        $con_costo = 0;

        foreach ($desde_masivas as $cambio) {
            if (!is_null($this->campo_con($cambio, 'costo'))) {
                $con_costo++;
            }
        }

        $this->assertSame(1, $con_costo, 'El costo se tocó una sola vez.');

        foreach ($desde_masivas as $cambio) {
            $this->assertNotEmpty($cambio['fecha'], 'Cada cambio trae su fecha.');
            $this->assertArrayHasKey('quien', $cambio);
        }
    }

    // ---------------------------------------------------------------------
    // CA2 (reproduce G5)
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA2: artículo con proveedor A y código «COD-A»; se carga por `api/provider-order` una compra del proveedor B con
     * «Actualizar precios» y el renglón con código «COD-B», sin decisión explícita. La herramienta devuelve un cambio desde
     * «la compra N° <num>» con proveedor A→B y código de proveedor COD-A→COD-B.
     *
     * @test
     */
    public function test_la_compra_que_cambio_proveedor_y_codigo_figura_con_su_numero()
    {
        $proveedor_a = $this->proveedor(TestingFerreteriaSeeder::PROVIDER_BSAS);
        $proveedor_b = $this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO);
        $iva_id      = $this->articulo(TestingFerreteriaSeeder::ARTICULO_CENTINELA)->iva_id;

        $articulo = $this->articulo_del_historial([
            'name'          => 'Producto de la compra U249',
            'provider_id'   => $proveedor_a->id,
            'provider_code' => 'COD-A',
            'cost'          => 100,
            'final_price'   => 200,
            'iva_id'        => $iva_id,
        ]);

        // El código que el proveedor B le da a este producto (el formulario de la compra lo trae de la ficha de B).
        $articulo->providers()->attach($proveedor_a->id, ['provider_code' => 'COD-A', 'cost' => 100]);
        $articulo->providers()->attach($proveedor_b->id, ['provider_code' => 'COD-B', 'cost' => 100]);

        $payload = $this->payload_compra([
            'provider_id'             => $proveedor_b->id,
            'update_prices'           => 1,
            'update_stock'            => 0,
            'total_with_iva'          => 0,
            'generate_current_acount' => 0,
            'modo_facturacion'        => 'sin factura',
            'articles'                => [[
                'id'            => $articulo->id,
                'bar_code'      => $articulo->bar_code,
                'provider_code' => 'COD-B',
                'pivot'         => [
                    'cost' => 100, 'amount' => 1, 'received' => 1, 'price' => null, 'discount' => null,
                    'iva_id' => $iva_id, 'cost_in_dollars' => 0,
                ],
            ]],
        ]);

        $respuesta = $this->postJson('api/provider-order', $payload);

        $respuesta->assertStatus(201);

        $compra = ProviderOrder::find($respuesta->json('model.id'));

        // Precondición: la regla histórica de la compra escribió proveedor y código en la ficha.
        $this->assertEquals($proveedor_b->id, $articulo->fresh()->provider_id, 'Precondición: la compra cambió el proveedor de la ficha.');
        $this->assertSame('COD-B', $articulo->fresh()->provider_code, 'Precondición: la compra cambió el código de la ficha.');

        $cuerpo = $this->historial(['articulo_id' => $articulo->id]);

        $this->assertArrayNotHasKey('error', $cuerpo, json_encode($cuerpo));
        $this->assertSame($proveedor_b->name, $cuerpo['actual']['proveedor']);
        $this->assertSame('COD-B', $cuerpo['actual']['codigo_de_proveedor']);

        $de_la_compra = null;

        foreach ($cuerpo['cambios'] as $cambio) {
            if (strpos($cambio['desde'], 'la compra N° ' . $compra->num) !== false) {
                $de_la_compra = $cambio;
            }
        }

        $this->assertNotNull($de_la_compra, 'Un cambio «desde la compra N° ' . $compra->num . '»: ' . json_encode($cuerpo['cambios']));
        $this->assertNotEmpty($de_la_compra['fecha']);

        $proveedor = $this->campo_con($de_la_compra, 'proveedor', ['código', 'codigo']);
        $this->assertNotNull($proveedor, json_encode($de_la_compra));
        $this->assertSame($proveedor_a->name, $proveedor['antes']);
        $this->assertSame($proveedor_b->name, $proveedor['despues']);

        $codigo = $this->campo_con($de_la_compra, 'código') ?: $this->campo_con($de_la_compra, 'codigo');
        $this->assertNotNull($codigo, json_encode($de_la_compra));
        $this->assertSame('COD-A', $codigo['antes']);
        $this->assertSame('COD-B', $codigo['despues']);
    }

    // ---------------------------------------------------------------------
    // CA3: costo y permisos
    // ---------------------------------------------------------------------

    /**
     * Un empleado del dueño con los permisos pedidos.
     *
     * @param  array<int, string>  $slugs
     * @return User
     */
    protected function empleado_con(array $slugs)
    {
        $empleado = User::create([
            'name'     => 'Empleado U249',
            'email'    => 'historial-u249-emp-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
            'owner_id' => $this->comercio->id,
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

    /**
     * CA3: el empleado sin `article.cost` no ve ni costo ni margen (ni en `actual` ni en `cambios`); con `article.cost`, sí. Sin
     * `article.index`, responde el rechazo de permisos de siempre.
     *
     * @test
     */
    public function test_sin_permiso_de_costo_no_hay_costo_ni_margen()
    {
        $articulo = $this->articulo_del_historial([
            'name'            => 'Cable U249 permisos',
            'cost'            => 7771,
            'percentage_gain' => 20,
            'final_price'     => 9325.2,
        ]);

        // Un cambio de la ficha que toca el nombre Y el costo (el costo 7771 → 7772 no lo puede ver el empleado raso).
        $articulo->name = 'Cable U249 renombrado';
        $articulo->cost = 7772;
        $articulo->save();

        $sin_costo = $this->empleado_con(['article.index']);

        $cuerpo = $this->historial(['articulo_id' => $articulo->id], $sin_costo);

        $this->assertArrayNotHasKey('error', $cuerpo, json_encode($cuerpo));
        $this->assertArrayNotHasKey('costo', $cuerpo['actual'], 'Sin article.cost no hay costo en actual.');
        $this->assertArrayNotHasKey('margen', $cuerpo['actual'], 'Sin article.cost no hay margen en actual.');
        $this->assertNotEmpty($cuerpo['cambios'], 'El cambio de nombre sí lo ve.');

        foreach ($cuerpo['cambios'] as $cambio) {
            foreach ($cambio['campos'] as $campo) {
                $etiqueta = mb_strtolower($campo['campo']);

                $this->assertStringNotContainsString('costo', $etiqueta);
                $this->assertStringNotContainsString('margen', $etiqueta);
                $this->assertStringNotContainsString('ganancia', $etiqueta);
            }
        }

        $json = json_encode($cuerpo);

        $this->assertStringNotContainsString('7771', $json, 'El costo no se filtra en ninguna parte de la respuesta.');
        $this->assertStringNotContainsString('7772', $json);

        // Con article.cost, sí.
        $con_costo = $this->empleado_con(['article.index', 'article.cost']);

        $cuerpo_con_costo = $this->historial(['articulo_id' => $articulo->id], $con_costo);

        $this->assertArrayNotHasKey('error', $cuerpo_con_costo, json_encode($cuerpo_con_costo));
        $this->assertEqualsWithDelta(7772, (float) $cuerpo_con_costo['actual']['costo'], 0.005);
        $this->assertArrayHasKey('margen', $cuerpo_con_costo['actual']);

        $costos_en_cambios = 0;

        foreach ($cuerpo_con_costo['cambios'] as $cambio) {
            if (!is_null($this->campo_con($cambio, 'costo'))) {
                $costos_en_cambios++;
            }
        }

        $this->assertGreaterThanOrEqual(1, $costos_en_cambios, 'Con article.cost el cambio de costo figura: ' . json_encode($cuerpo_con_costo['cambios']));

        // Sin article.index: el rechazo de permisos de siempre.
        $sin_permiso = $this->empleado_con([]);

        $rechazo = $this->historial(['articulo_id' => $articulo->id], $sin_permiso);

        $this->assertTrue(!empty($rechazo['sin_permiso']), 'Sin article.index responde sin_permiso: ' . json_encode($rechazo));
        $this->assertArrayNotHasKey('cambios', $rechazo);
    }

    // ---------------------------------------------------------------------
    // CA4: tenencia y varios que encajan
    // ---------------------------------------------------------------------

    /**
     * CA4: con el id de un artículo de OTRO dueño responde `error` y no lista nada; un texto que encaja con varios artículos
     * devuelve `faltan` con opciones `{id, nombre, codigo}`.
     *
     * @test
     */
    public function test_tenencia_y_varios_que_encajan()
    {
        $otro_dueno = User::create([
            'name'     => 'Otro dueño U249',
            'email'    => 'historial-u249-otro-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $ajeno = Article::create(['name' => 'Ajeno U249 secreto', 'user_id' => $otro_dueno->id, 'status' => 'active', 'cost' => 555]);

        $cuerpo = $this->historial(['articulo_id' => $ajeno->id]);

        $this->assertArrayHasKey('error', $cuerpo, 'Un artículo de otro dueño no existe para esta persona: ' . json_encode($cuerpo));
        $this->assertArrayNotHasKey('cambios', $cuerpo);
        $this->assertArrayNotHasKey('actual', $cuerpo);
        $this->assertStringNotContainsString('Ajeno U249', json_encode($cuerpo));

        $this->articulo_del_historial(['name' => 'Tornillo hexagonal U249 A']);
        $this->articulo_del_historial(['name' => 'Tornillo hexagonal U249 B']);

        $varios = $this->historial(['articulo' => 'Tornillo hexagonal U249']);

        $this->assertArrayHasKey('faltan', $varios, 'Dos artículos encajan: hay que elegir: ' . json_encode($varios));
        $this->assertArrayNotHasKey('cambios', $varios);

        $opciones = isset($varios['faltan']['opciones']) ? $varios['faltan']['opciones'] : $varios['faltan'];

        $this->assertGreaterThanOrEqual(2, count($opciones), json_encode($varios));

        foreach ($opciones as $opcion) {
            $this->assertArrayHasKey('id', $opcion);
            $this->assertArrayHasKey('nombre', $opcion);
            $this->assertArrayHasKey('codigo', $opcion);
        }
    }

    // ---------------------------------------------------------------------
    // CA5: prompt y registro
    // ---------------------------------------------------------------------

    /**
     * CA5: el system prompt contiene las dos reglas de U1 y la herramienta figura al final del registro de lectura, justo
     * después de `consultar_faltantes`.
     *
     * @test
     */
    public function test_reglas_en_el_prompt_y_al_final_del_registro()
    {
        list($conversation) = $this->conversacion_de();

        $servicio = new AsistenteIaService();

        $system = implode("\n", array_column($servicio->build_system_payload($conversation, $this->comercio, true, true), 'text'));

        $this->assertEnElTexto('Corregir lo que hizo una actualización masiva', $system, 'Regla 1 (corregir lo que hizo una masiva).');
        $this->assertEnElTexto('partí de ahí', $system);
        $this->assertEnElTexto('sin que yo lo toque', $system, 'Regla 2 («me cambió X solo»).');
        $this->assertEnElTexto('decí qué cambió, cuándo y desde dónde', $system);
        $this->assertGreaterThanOrEqual(2, substr_count($system, 'consultá consultar_historial_de_articulo'), 'Las dos reglas mandan a la herramienta.');

        $nombres = array_column($servicio->build_tools(false), 'name');

        $this->assertContains('consultar_faltantes', $nombres, 'Precondición.');
        $this->assertContains(self::HERRAMIENTA, $nombres, 'La herramienta está registrada.');
        $this->assertSame(
            array_search('consultar_faltantes', $nombres, true) + 1,
            array_search(self::HERRAMIENTA, $nombres, true),
            'Va al final del registro de lectura, justo después de consultar_faltantes.'
        );
    }

    /**
     * Afirma que el texto grande (el system del turno) contiene lo buscado, sin volcar el texto entero si falla.
     *
     * @param  string  $buscado
     * @param  string  $texto
     * @param  string  $mensaje
     * @return void
     */
    protected function assertEnElTexto($buscado, $texto, $mensaje = '')
    {
        $this->assertTrue(strpos($texto, $buscado) !== false, ($mensaje !== '' ? $mensaje . ' — ' : '') . 'No figura en el system: «' . $buscado . '»');
    }

    /**
     * Afirma que el texto grande (el system del turno) NO contiene lo buscado, sin volcar el texto entero si falla.
     *
     * @param  string  $buscado
     * @param  string  $texto
     * @param  string  $mensaje
     * @return void
     */
    protected function assertNoEnElTexto($buscado, $texto, $mensaje = '')
    {
        $this->assertTrue(strpos($texto, $buscado) === false, ($mensaje !== '' ? $mensaje . ' — ' : '') . 'No tendría que figurar en el system: «' . $buscado . '»');
    }
}
