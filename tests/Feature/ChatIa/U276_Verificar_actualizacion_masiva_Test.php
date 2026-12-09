<?php

namespace Tests\Feature\ChatIa;

use App\Events\BackgroundProcessUpdated;
use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\MasiveUpdate;
use App\Models\PermissionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261209, unidad U276 (J3) — «Revisalos vos» después de una actualización masiva.
 *
 * 🔴 EL CASO REAL (Pesca, conversación 98): el dueño subió precios con una masiva y pidió «revisalos vos». El asistente no tenía
 * cómo: no hay herramienta que diga si la masiva terminó ni que compare el antes y el después de TODOS los artículos (el historial
 * es por artículo). Terminó mandándole un Excel para que lo comparara él.
 *
 * Contrato (CA7, CA8 del PLAN):
 *  - herramienta de lectura nueva `consultar_actualizacion_masiva` (`masiva_id` opcional; sin id, la última del dueño de las
 *    últimas 24 h). Devuelve `estado` (pendiente | procesando | terminada | falló | revertida), `articulos` y, si terminó,
 *    `variaciones` por campo (`variaciones.costo = [{porcentaje, articulos}]`), `sin_cambio` (old == new) y `distintos`;
 *  - los campos de costo sólo los ve quien tiene `article.cost`;
 *  - el id de otro dueño → error «no encontré esa actualización»;
 *  - la tarjeta confirmada de `proponer_actualizacion_masiva` guarda `masive_update_id` en su resultado, y el system prompt manda
 *    a usar la herramienta («Revisalo vos…») y nunca a mandar un Excel para que la persona compare.
 *
 * Nada sale a la red. PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U276_Verificar_actualizacion_masiva_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();
    }

    /**
     * Una masiva ya registrada del dueño indicado (o del dueño del test) con sus renglones por artículo.
     *
     * @param  string  $status  completed | pending | processing | failed | reverted.
     * @param  array  $renglones  Pares [nombre del artículo, costo antes, costo después].
     * @param  int|null  $owner_id
     * @return MasiveUpdate
     */
    protected function masiva_registrada($status, array $renglones, $owner_id = null)
    {
        $owner_id = is_null($owner_id) ? $this->dueno->id : $owner_id;

        $masiva = MasiveUpdate::create([
            'user_id'        => $owner_id,
            'employee_id'    => $owner_id,
            'model_name'     => 'article',
            'action'         => 'update',
            'status'         => $status,
            'from_filter'    => false,
            'affected_count' => count($renglones),
            'changes_count'  => count($renglones),
        ]);

        foreach ($renglones as $renglon) {

            $articulo = Article::create(['name' => $renglon[0], 'user_id' => $owner_id, 'status' => 'active', 'cost' => $renglon[2]]);

            DB::table('masive_update_article')->insert([
                'masive_update_id' => $masiva->id,
                'article_id'       => $articulo->id,
                'changes_json'     => json_encode(['cost' => ['old' => $renglon[1], 'new' => $renglon[2], 'operation' => 'increase_percentage', 'form_key' => 'cost']]),
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
        }

        return $masiva;
    }

    /**
     * Ejecuta `consultar_actualizacion_masiva` por el despacho real del bucle y devuelve el cuerpo decodificado.
     *
     * @param  array  $input
     * @param  AiConversation|null  $conversation  Para preguntar como otra persona (un empleado).
     * @return array
     */
    protected function consultar(array $input = [], $conversation = null)
    {
        $this->assertContains('consultar_actualizacion_masiva', (new AsistenteIaService())->nombres_de_lectura(), 'La herramienta nueva tiene que estar entre las de lectura.');

        list($conversation, $assistant) = $this->vuelta('revisalos vos, ¿quedó como lo pedí?', $conversation);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u276_' . uniqid(),
            'name'  => 'consultar_actualizacion_masiva',
            'input' => $input,
        ]], $conversation, $assistant);

        $this->assertArrayNotHasKey('is_error', $resultados[0], $resultados[0]['content']);

        return json_decode($resultados[0]['content'], true);
    }

    /**
     * 🔴 CA7 (a): masiva terminada con tres artículos (100→110, 200→220, 50→50) y sin id: `estado` terminada, 3 artículos,
     * `variaciones.costo = [{porcentaje: 10, articulos: 2}]` y el tercero en `sin_cambio` con su nombre y 50 → 50. Hoy la herramienta
     * no existe.
     *
     * @test
     */
    public function test_ca7_una_masiva_terminada_dice_cuantos_subieron_y_cuales_no()
    {
        $this->masiva_registrada('completed', [['zz-u276 primero', 100, 110], ['zz-u276 segundo', 200, 220], ['zz-u276 tercero', 50, 50]]);

        $r = $this->consultar();

        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame('terminada', $r['estado']);
        $this->assertSame(3, $r['articulos']);

        $this->assertArrayHasKey('variaciones', $r);
        $this->assertArrayHasKey('costo', $r['variaciones'], 'Las variaciones van por campo: ' . json_encode($r['variaciones']));
        $this->assertCount(1, $r['variaciones']['costo'], 'Un solo grupo: los dos que subieron 10 %.');
        $this->assertEquals(10, $r['variaciones']['costo'][0]['porcentaje']);
        $this->assertSame(2, $r['variaciones']['costo'][0]['articulos']);

        $this->assertArrayHasKey('sin_cambio', $r);

        $sin_cambio = json_encode($r['sin_cambio'], JSON_UNESCAPED_UNICODE);

        $this->assertNotFalse(strpos($sin_cambio, 'zz-u276 tercero'), 'El que no cambió va con su nombre: ' . $sin_cambio);
        $this->assertNotFalse(strpos($sin_cambio, '50'), 'Con el valor que quedó: ' . $sin_cambio);
        $this->assertFalse(strpos($sin_cambio, 'zz-u276 primero'), 'Los que sí cambiaron no van en sin_cambio.');
        $this->assertFalse(strpos($sin_cambio, 'zz-u276 segundo'), 'Los que sí cambiaron no van en sin_cambio.');
    }

    /**
     * 🔴 CA7 (b): una masiva `pending` dice `estado: pendiente` y no inventa variaciones. Hoy la herramienta no existe.
     *
     * @test
     */
    public function test_ca7_una_masiva_pendiente_no_trae_variaciones()
    {
        $this->masiva_registrada('pending', [['zz-u276 pendiente uno', 100, 100], ['zz-u276 pendiente dos', 200, 200]]);

        $r = $this->consultar();

        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame('pendiente', $r['estado']);
        $this->assertTrue(empty($r['variaciones']), 'Una masiva que no terminó no tiene nada que comparar: ' . json_encode($r));
    }

    /**
     * 🔴 CA7 (c): un empleado SIN `article.cost` (con `article.index`) no ve los campos de costo: ni la variación ni los artículos
     * de `sin_cambio` / `distintos` que son de costo. Hoy la herramienta no existe.
     *
     * @test
     */
    public function test_ca7_sin_permiso_de_costo_no_se_ven_los_campos_de_costo()
    {
        $this->masiva_registrada('completed', [['zz-u276 con costo A', 100, 110], ['zz-u276 con costo B', 50, 50]]);

        $empleado = User::create([
            'name'       => 'Empleado U276',
            'email'      => 'u276-empleado-' . uniqid() . '@test.local',
            'password'   => Hash::make('secret'),
            'owner_id'   => $this->dueno->id,
        ]);

        foreach (['article.index'] as $slug) {

            $permiso = PermissionEmpresa::where('slug', $slug)->first() ?: PermissionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);

            $empleado->permissions()->attach($permiso->id);
        }

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $empleado->id]);

        $r = $this->consultar([], $conversation);

        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame('terminada', $r['estado']);
        $this->assertTrue(!isset($r['variaciones']['costo']), 'Sin article.cost no se ve la variación de costo: ' . json_encode($r));
        $this->assertFalse(strpos(json_encode($r, JSON_UNESCAPED_UNICODE), 'zz-u276 con costo'), 'Tampoco los artículos cuyo único cambio es de costo: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 🔴 CA7 (d): la masiva de OTRO dueño, pedida con su id, no existe para este: error «no encontré esa actualización». Hoy la
     * herramienta no existe.
     *
     * @test
     */
    public function test_ca7_la_masiva_de_otro_dueno_no_se_ve()
    {
        $otro = User::create(['name' => 'Otro dueño U276', 'email' => 'u276-otro-' . uniqid() . '@test.local', 'password' => Hash::make('secret')]);

        $ajena = $this->masiva_registrada('completed', [['zz-u276 ajeno', 100, 110]], $otro->id);

        $r = $this->consultar(['masiva_id' => $ajena->id]);

        $this->assertFalse($r['ok'], json_encode($r));
        $this->assertNotFalse(strpos(mb_strtolower($r['error']), 'no encontré esa actualización'), 'Salió: ' . $r['error']);
    }

    /**
     * 🔴 CA8: la tarjeta confirmada de `proponer_actualizacion_masiva` guarda `masive_update_id` (el de la masiva que quedó en
     * cola) en su resultado, y el system prompt trae la consigna: «Revisalo vos…» → `consultar_actualizacion_masiva`, y nunca un
     * Excel para que la persona compare. Hoy el resultado sólo trae `texto` y `ruta`.
     *
     * @test
     */
    public function test_ca8_la_tarjeta_guarda_el_id_de_la_masiva_y_el_prompt_manda_a_verificar()
    {
        Article::create(['name' => 'zz-u276 para subir', 'user_id' => $this->dueno->id, 'status' => 'active', 'cost' => 1000, 'percentage_gain' => 30]);

        list($conversation, $assistant) = $this->vuelta('Subile el costo 10% a los zz-u276');

        $respuesta = PropuestaActualizacionMasivaIaHelper::proponer(
            ContextoDeCargaIa::de_la_conversacion($conversation),
            $assistant,
            [
                'filtros' => [['campo' => 'nombre', 'operador' => 'contiene', 'valor' => 'zz-u276 para subir']],
                'cambios' => [['campo' => 'costo', 'operacion' => 'subir_porcentaje', 'valor' => 10]],
            ]
        );

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));

        $assistant->estado = 'listo';
        $assistant->save();

        Queue::fake();
        Event::fake([BackgroundProcessUpdated::class]);

        $this->actuar_como($this->dueno);

        $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $respuesta['tarjeta_id'] . '/confirmar')->assertStatus(200);

        $masiva = MasiveUpdate::where('user_id', $this->dueno->id)->orderBy('id', 'DESC')->first();

        $this->assertNotNull($masiva, 'La confirmación encola la masiva.');

        $resultado = AiMessageAction::find($respuesta['tarjeta_id'])->resultado;

        $this->assertTrue(isset($resultado->masive_update_id), 'El resultado de la tarjeta tiene que traer masive_update_id: ' . json_encode($resultado));
        $this->assertSame((int) $masiva->id, (int) $resultado->masive_update_id);

        $prompt = (new AsistenteIaService())->build_system_prompt(AiConversation::find($conversation->id), $this->dueno, true);

        // Con stripos y no assertStringContainsString: si falla no vuelca el prompt entero en la salida.
        $this->assertNotFalse(stripos($prompt, 'revisalo vos'), 'El prompt tiene que traer la consigna «Revisalo vos…».');
        $this->assertNotFalse(strpos($prompt, 'consultar_actualizacion_masiva'), 'Y mandar a la herramienta nueva.');
        $this->assertNotFalse(strpos($prompt, 'nunca mandes un Excel para que'), 'Y prohibir el Excel para que la persona compare.');
    }
}
