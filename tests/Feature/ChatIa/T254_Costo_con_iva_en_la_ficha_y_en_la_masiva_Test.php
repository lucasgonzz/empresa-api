<?php

namespace Tests\Feature\ChatIa;

use App\Events\ChatIaMensajeActualizado;
use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\FormatoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Http\Controllers\Helpers\MasiveUpdateHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\MasiveUpdate;
use App\Models\Provider;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\EmpresaTestCase;

/**
 * Misión soporte-t254-m87 — el asistente sabe que el costo se ve y se carga con y sin IVA.
 *
 * 🔴 EL CASO REAL (ticket de soporte 254, cliente 3DTisk, versión 4.4.9): el cliente le preguntó al asistente personal si había un
 * campo de costo con IVA y le contestó «no hay un campo aparte de costo con IVA». Falso: la ficha del artículo tiene DOS campos
 * sincronizados («Costo sin IVA (neto)» y «Costo con IVA (bruto)»; 9.920 neto = 12.003,20 con IVA al 21 %) y la actualización
 * masiva admite las dos bases desde la 4.3.6. El prompt explicaba cómo se GUARDA el costo (uno solo, neto) y el modelo lo leyó
 * como lo que la pantalla MUESTRA. Además la herramienta `proponer_actualizacion_masiva` no exponía la base del importe, y la
 * línea de ejemplos decía «tiene precio manual: el precio de venta no se mueve» aunque el precio sí cambiara.
 *
 * Contrato (CA1 a CA11 del PLAN): el prompt dice, según la cuenta, que hay dos campos (o uno solo en un monotributista); el
 * esquema suma `base_del_importe` al final de los cambios; setear un costo sin decir si incluye IVA devuelve «faltan» y no arma
 * tarjeta; con `con_iva` la tarjeta lo dice y el motor guarda el neto por la alícuota de cada artículo; con `neto` se guarda tal
 * cual; un monotributista y los porcentajes siguen como antes; una base inválida da un motivo claro; y la línea de ejemplos no
 * dice «no se mueve» cuando el precio sí se mueve.
 *
 * PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class T254_Costo_con_iva_en_la_ficha_y_en_la_masiva_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** Texto del renglón «Base del costo» cuando el importe incluye IVA (PLAN §2.b, TEXTO_BASE_CON_IVA). */
    const TEXTO_BASE_CON_IVA = 'El importe incluye IVA: a cada artículo se le saca el IVA de su alícuota y se guarda el costo sin IVA (neto).';

    /** Texto del renglón «Base del costo» cuando el importe es sin IVA (PLAN §2.b, TEXTO_BASE_NETO). */
    const TEXTO_BASE_NETO = 'El importe es sin IVA (neto) y se guarda tal cual.';

    /** @var Provider El proveedor de los artículos A y B. */
    protected $proveedor;

    /** @var Article IVA 21 %, costo en dólares, costo 5. */
    protected $articulo_a;

    /** @var Article IVA 10,5 %, costo en dólares, costo 5. */
    protected $articulo_b;

    /** @var Article De otro proveedor: la masiva no lo alcanza. */
    protected $articulo_c;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        Event::fake([ChatIaMensajeActualizado::class]);
    }

    /**
     * Un dueño nuevo con la configuración fiscal que se pase (para los prompts de CA1 y CA2).
     *
     * @param  array  $configuracion
     * @return User
     */
    protected function dueno_con(array $configuracion)
    {
        $dueno = User::create([
            'name'     => 'Dueño T254',
            'email'    => 't254-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $dueno->forceFill($configuracion)->save();

        return $dueno->fresh();
    }

    /**
     * Cambia la configuración fiscal del dueño del negocio del test (el que usan `vuelta()` y `herramienta()`).
     *
     * @param  array  $configuracion
     * @return void
     */
    protected function configurar_dueno(array $configuracion)
    {
        // forceFill + save: las columnas fiscales pueden vivir en la configuración del usuario (accesores del modelo).
        $this->dueno->forceFill($configuracion)->save();

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        $this->actuar_como($this->dueno);
    }

    /**
     * El system prompt para un dueño dado, con acciones habilitadas.
     *
     * @param  User  $dueno
     * @return string
     */
    protected function prompt_de(User $dueno)
    {
        $conversation = AiConversation::create(['user_id' => $dueno->id, 'auth_user_id' => $dueno->id]);

        return (new AsistenteIaService())->build_system_prompt($conversation, $dueno, true);
    }

    /**
     * Arma los artículos del caso: A (IVA 21 %) y B (IVA 10,5 %) del mismo proveedor, los dos con costo 5 en dólares, y C de otro
     * proveedor (no alcanzado por la masiva).
     *
     * @return void
     */
    protected function armar_articulos_del_proveedor()
    {
        $this->proveedor = Provider::create(['name' => 'Proveedor T254', 'user_id' => $this->dueno->id]);
        $otro_proveedor  = Provider::create(['name' => 'Otro proveedor T254', 'user_id' => $this->dueno->id]);

        $iva_21   = (int) DB::table('ivas')->where('percentage', '21')->value('id');
        $iva_10_5 = (int) DB::table('ivas')->where('percentage', '10.5')->value('id');

        $this->articulo_a = $this->articulo_en_dolares('zz-t254 filamento a', $this->proveedor->id, $iva_21);
        $this->articulo_b = $this->articulo_en_dolares('zz-t254 filamento b', $this->proveedor->id, $iva_10_5);
        $this->articulo_c = $this->articulo_en_dolares('zz-t254 filamento c', $otro_proveedor->id, $iva_21);
    }

    /**
     * Un artículo con costo 5 en dólares.
     *
     * @param  string  $nombre
     * @param  int  $proveedor_id
     * @param  int  $iva_id
     * @return Article
     */
    protected function articulo_en_dolares($nombre, $proveedor_id, $iva_id)
    {
        $articulo = Article::create([
            'name'            => $nombre,
            'user_id'         => $this->dueno->id,
            'status'          => 'active',
            'provider_id'     => $proveedor_id,
            'iva_id'          => $iva_id,
            'cost'            => 5,
            'cost_in_dollars' => 1,
        ]);

        DB::table('articles')->where('id', $articulo->id)->update(['cost' => 5, 'cost_in_dollars' => 1]);

        return $articulo->fresh();
    }

    /**
     * El input de «poneles costo X a los de este proveedor», con la base opcional.
     *
     * @param  string  $operacion
     * @param  float  $valor
     * @param  string|null  $base  null = no se manda la clave.
     * @param  array  $extra  Claves de más del cambio (p. ej. redondear).
     * @return array
     */
    protected function input_de_costo($operacion = 'setear', $valor = 6.62, $base = null, array $extra = [])
    {
        $cambio = array_merge(['campo' => 'costo', 'operacion' => $operacion, 'valor' => $valor], $extra);

        if (!is_null($base)) {
            $cambio['base_del_importe'] = $base;
        }

        return [
            'filtros' => [['campo' => 'proveedor', 'operador' => 'igual', 'valor' => 'Proveedor T254']],
            'cambios' => [$cambio],
        ];
    }

    /**
     * Pide la masiva por el despacho real de herramientas (lo que ve el modelo).
     *
     * @param  array  $input
     * @return array  [contenido de la respuesta, conversación, assistant]
     */
    protected function pedir_masiva(array $input)
    {
        list($conversation, $assistant) = $this->vuelta('poneles costo 6,62 a los del proveedor', null, null);

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_actualizacion_masiva', $input);

        return [$respuesta, $conversation, $assistant];
    }

    /**
     * Los renglones de la tarjeta de una propuesta.
     *
     * @param  array  $respuesta
     * @return array
     */
    protected function renglones_de(array $respuesta)
    {
        return AiMessageAction::find($respuesta['tarjeta_id'])->presentacion['renglones'];
    }

    /**
     * 🔴 CA1 (la causa, régimen con dos campos): el prompt de un responsable inscripto —legacy sin IVA al costo, con IVA al costo y
     * migrado— dice que la ficha tiene DOS campos de costo sincronizados y que la masiva elige la base, y conserva las frases de
     * siempre (el costo guardado es NETO). Hoy la frase de los dos campos no existe.
     *
     * @test
     */
    public function test_el_prompt_de_un_responsable_inscripto_dice_que_hay_dos_campos_de_costo()
    {
        $legacy           = $this->dueno_con(['usar_condicion_fiscal_en_costeo' => 0, 'aplicar_iva_al_costo' => 0]);
        $con_iva_al_costo = $this->dueno_con(['usar_condicion_fiscal_en_costeo' => 0, 'aplicar_iva_al_costo' => 1]);
        $migrado          = $this->dueno_con(['usar_condicion_fiscal_en_costeo' => 1, 'condicion_iva_precios' => User::CONDICION_RRII]);

        foreach ([$legacy, $con_iva_al_costo, $migrado] as $dueno) {

            $prompt = $this->prompt_de($dueno);

            $this->assertStringContainsString('hay DOS campos de costo sincronizados', $prompt);
            $this->assertStringContainsString('«Costo con IVA (bruto)»', $prompt);
            $this->assertStringContainsString('9.920 neto = 12.003,20 con IVA al 21 %', $prompt);
            $this->assertStringContainsString('se elige si el importe es sin IVA o con IVA', $prompt);
            $this->assertStringContainsString('Nunca digas que no hay un campo de costo con IVA', $prompt);
            $this->assertStringContainsString('El costo guardado de un artículo es NETO, sin IVA', $prompt, 'La frase de siempre se conserva.');
        }

        $this->assertStringContainsString('le suma el IVA al costo antes del margen', $this->prompt_de($con_iva_al_costo));
    }

    /**
     * 🔴 CA2 (la causa, monotributista): el prompt del monotributista —migrado y legacy— dice que hay un solo campo de costo y NO
     * habla de dos campos. El migrado conserva «el IVA no se suma ni al costo ni al precio» y no tiene la frase del costo NETO.
     *
     * @test
     */
    public function test_el_prompt_de_un_monotributista_dice_que_hay_un_solo_campo()
    {
        $migrado = $this->dueno_con(['usar_condicion_fiscal_en_costeo' => 1, 'condicion_iva_precios' => User::CONDICION_MT]);

        $prompt = $this->prompt_de($migrado);

        $this->assertStringContainsString('el IVA no se suma ni al costo ni al precio', $prompt);
        $this->assertStringContainsString('hay un solo campo de costo', $prompt);
        $this->assertStringNotContainsString('DOS campos de costo', $prompt);
        $this->assertStringNotContainsString('El costo guardado de un artículo es NETO, sin IVA', $prompt);

        $legacy = $this->dueno_con(['usar_condicion_fiscal_en_costeo' => 0, 'condicion_iva_precios' => User::CONDICION_MT]);

        $prompt = $this->prompt_de($legacy);

        $this->assertStringContainsString('hay un solo campo de costo', $prompt);
        $this->assertStringNotContainsString('DOS campos de costo', $prompt);
    }

    /**
     * Un turno real de `responder()` con DeepSeek simulado: devuelve el pedido que salió hacia el proveedor (system en texto y las
     * definiciones de herramientas).
     *
     * @param  User  $dueno
     * @return array  ['system' => string, 'tools' => array]
     */
    protected function turno_capturando_lo_que_sale(User $dueno)
    {
        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-t254',
            'services.deepseek.model'          => 'deepseek-general-t254',
            'services.deepseek.model_agil'     => 'deepseek-flash-t254',
            'services.deepseek.model_profundo' => 'deepseek-pro-t254',
            'services.deepseek.model_vision'   => 'deepseek-vision-t254',
        ]);

        $dueno->agente_proveedor   = 'deepseek';
        $dueno->agente_pensamiento = 'agil';
        $dueno->save();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first()
            ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);

        $dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $dueno->load('extencions');

        $capturado = [];

        // El stub se rearma en cada turno: sin limpiar, ganaría el del turno anterior del mismo test.
        Http::swap(new \Tests\Fakes\HttpFactorySinSalida(app('events')));

        Http::fake(function ($request) use (&$capturado) {
            if (strpos($request->url(), 'deepseek') === false) {
                return Http::response(['error' => 'host sin stub'], 500);
            }

            $cuerpo = $request->data();
            $system = '';

            foreach ($cuerpo['system'] as $bloque) {
                $system .= $bloque['text'];
            }

            $capturado = ['system' => $system, 'tools' => isset($cuerpo['tools']) ? $cuerpo['tools'] : []];

            return Http::response([
                'model'       => 'deepseek-flash-t254',
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => 'Listo.']],
                'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
            ], 200);
        });

        $conversation = AiConversation::create(['user_id' => $dueno->id, 'auth_user_id' => $dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => '¿Hay un campo de costo con IVA?', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertNotEmpty($capturado, 'Fixture: el turno tiene que haber llamado al proveedor.');

        return $capturado;
    }

    /**
     * La propiedad `base_del_importe` de la herramienta que salió hacia el modelo, o null si no está.
     *
     * @param  array  $tools
     * @return array|null
     */
    protected function base_del_importe_enviada(array $tools)
    {
        foreach ($tools as $tool) {
            if (isset($tool['name']) && $tool['name'] === 'proponer_actualizacion_masiva') {
                $propiedades = $tool['input_schema']['properties']['cambios']['items']['properties'];

                return isset($propiedades['base_del_importe']) ? $propiedades['base_del_importe'] : null;
            }
        }

        $this->fail('proponer_actualizacion_masiva tiene que viajar entre las herramientas del turno.');
    }

    /**
     * 🔴 CA3 (la conversación real llega al modelo): en un turno de `responder()` el system que sale hacia el proveedor trae la
     * regla de los dos campos para un responsable inscripto y la del campo único para un monotributista, y la definición de
     * `proponer_actualizacion_masiva` que sale trae `base_del_importe` en los items de los cambios.
     *
     * @test
     */
    public function test_la_conversacion_le_manda_al_modelo_la_regla_y_el_parametro_segun_la_cuenta()
    {
        $inscripto = $this->turno_capturando_lo_que_sale($this->dueno);

        $this->assertStringContainsString('hay DOS campos de costo sincronizados', $inscripto['system']);
        $this->assertNotNull($this->base_del_importe_enviada($inscripto['tools']), 'El parámetro base_del_importe viaja al modelo.');

        $monotributista = $this->dueno_con(['usar_condicion_fiscal_en_costeo' => 1, 'condicion_iva_precios' => User::CONDICION_MT]);

        $enviado = $this->turno_capturando_lo_que_sale($monotributista);

        $this->assertStringNotContainsString('hay DOS campos de costo sincronizados', $enviado['system']);
        $this->assertStringContainsString('hay un solo campo de costo', $enviado['system']);
    }

    /**
     * 🔴 CA4 (esquema compatible): las propiedades de los cambios son las de siempre más `base_del_importe` AL FINAL (por el prefijo
     * del caché), con su enum; `required` no cambia y la descripción de la herramienta termina con la pregunta sobre el IVA.
     *
     * @test
     */
    public function test_el_esquema_suma_base_del_importe_al_final_sin_tocar_lo_anterior()
    {
        $herramienta = null;

        foreach (HerramientasDeCarga::definiciones() as $definicion) {
            if ($definicion['name'] === 'proponer_actualizacion_masiva') {
                $herramienta = $definicion;
            }
        }

        $this->assertNotNull($herramienta, 'proponer_actualizacion_masiva tiene que estar entre las definiciones.');

        $items = $herramienta['input_schema']['properties']['cambios']['items'];

        $this->assertSame(['campo', 'operacion', 'valor', 'redondear', 'sucursal', 'lista', 'base_del_importe'], array_keys($items['properties']));
        $this->assertSame(['neto', 'con_iva'], $items['properties']['base_del_importe']['enum']);
        $this->assertSame(['campo', 'operacion'], $items['required']);

        $this->assertStringEndsWith('preguntá si ese importe incluye IVA antes de armar la tarjeta.', $herramienta['description']);
    }

    /**
     * 🔴 CA5 (el caso original → pregunta, sin tarjeta): «poneles costo 6,62» sin decir si incluye IVA, en un responsable
     * inscripto, devuelve «faltan» con la pregunta y las opciones, no arma tarjeta y no toca los costos. Hoy arma la tarjeta.
     *
     * @test
     */
    public function test_setear_un_costo_sin_decir_si_incluye_iva_pregunta_y_no_arma_tarjeta()
    {
        $this->armar_articulos_del_proveedor();

        $tarjetas_antes = AiMessageAction::count();

        list($respuesta) = $this->pedir_masiva($this->input_de_costo('setear', 6.62));

        $this->assertFalse($respuesta['ok'], 'Sin saber la base no se arma la tarjeta: ' . json_encode($respuesta));
        $this->assertNotEmpty($respuesta['faltan'], json_encode($respuesta));
        $this->assertStringContainsString('si el costo de 6,62 que dijo la persona incluye IVA o es sin IVA (neto)', $respuesta['faltan'][0]);
        $this->assertSame(['con_iva', 'neto'], $respuesta['opciones']['base_del_importe']);
        $this->assertNull($respuesta['error']);

        $this->assertSame($tarjetas_antes, AiMessageAction::count(), 'Ninguna tarjeta nueva.');
        $this->assertEquals(5, (float) $this->articulo_a->fresh()->cost);
        $this->assertEquals(5, (float) $this->articulo_b->fresh()->cost);
    }

    /**
     * 🔴 CA6 (con IVA): la tarjeta dice con qué base se leyó el importe, manda `cost_incluye_iva` al motor y, al confirmar, cada
     * artículo guarda su costo NETO por su propia alícuota (6,62 / 1,21 y 6,62 / 1,105) sin dejar de ser costo en dólares; el que
     * no estaba alcanzado no cambia. La tarjeta nunca se auto-confirma, ni con la confianza en «resuelto».
     *
     * @test
     */
    public function test_costo_con_iva_lo_dice_la_tarjeta_y_guarda_el_neto_por_alicuota_en_dolares()
    {
        $this->armar_articulos_del_proveedor();

        DB::table('users')->where('id', $this->dueno->id)->update(['agente_confianza' => 'resuelto']);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');
        $this->actuar_como($this->dueno);

        list($respuesta, $conversation, $assistant) = $this->pedir_masiva($this->input_de_costo('setear', 6.62, 'con_iva'));

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));
        $this->assertSame(['Costo → ' . FormatoIaHelper::monto(6.62) . ' con IVA'], $respuesta['cambios_legibles']);

        $tarjeta = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tarjeta->estado_guardado(), 'No se auto-confirma ni con la confianza en resuelto.');
        $this->assertSame([['type' => 'number', 'key' => 'set_cost', 'value' => 6.62, 'cost_incluye_iva' => true]], $tarjeta->datos['update_form']);

        $renglones = $this->renglones_de($respuesta);

        $this->assertContains(['etiqueta' => 'Base del costo', 'valor' => self::TEXTO_BASE_CON_IVA], $renglones);
        $this->assertContains(self::TEXTO_BASE_CON_IVA, $respuesta['avisos']);

        // Los renglones de la base van después de los del cambio.
        $posicion_cambio = null;
        $posicion_base   = null;

        foreach ($renglones as $indice => $renglon) {
            if ($renglon['etiqueta'] === 'Cambio') {
                $posicion_cambio = $indice;
            }

            if ($renglon['etiqueta'] === 'Base del costo') {
                $posicion_base = $indice;
            }
        }

        $this->assertNotNull($posicion_base, 'Tiene que haber un renglón Base del costo.');
        $this->assertGreaterThan($posicion_cambio, $posicion_base);

        // Confirmar por el endpoint de la tarjeta y correr el motor a mano, como lo haría el worker.
        $assistant->estado = 'listo';
        $assistant->save();

        Queue::fake();
        Notification::fake();

        $this->actuar_como($this->dueno);

        $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $respuesta['tarjeta_id'] . '/confirmar')->assertStatus(200);

        $masiva = MasiveUpdate::where('user_id', $this->dueno->id)->orderBy('id', 'DESC')->first();

        $this->assertNotNull($masiva);

        MasiveUpdateHelper::process_update($masiva->fresh());

        $a = $this->articulo_a->fresh();
        $b = $this->articulo_b->fresh();

        $this->assertEqualsWithDelta(5.471074, (float) $a->cost, 0.0000005, 'A: 6,62 / 1,21.');
        $this->assertEqualsWithDelta(5.990950, (float) $b->cost, 0.0000005, 'B: 6,62 / 1,105.');
        $this->assertEquals(1, (int) $a->cost_in_dollars);
        $this->assertEquals(1, (int) $b->cost_in_dollars);
        $this->assertEquals(5, (float) $this->articulo_c->fresh()->cost, 'C es de otro proveedor.');
    }

    /**
     * 🔴 CA7 (sin IVA): con `neto` el update_form es el de siempre (sin la clave), el legible dice «sin IVA», la tarjeta dice la base
     * y los costos quedan tal cual en 6,62.
     *
     * @test
     */
    public function test_costo_sin_iva_se_guarda_tal_cual_y_la_tarjeta_lo_dice()
    {
        $this->armar_articulos_del_proveedor();

        list($respuesta, $conversation, $assistant) = $this->pedir_masiva($this->input_de_costo('setear', 6.62, 'neto'));

        $this->assertTrue($respuesta['ok'], json_encode($respuesta));
        $this->assertSame(['Costo → ' . FormatoIaHelper::monto(6.62) . ' sin IVA'], $respuesta['cambios_legibles']);
        $this->assertSame([['type' => 'number', 'key' => 'set_cost', 'value' => 6.62]], AiMessageAction::find($respuesta['tarjeta_id'])->datos['update_form']);
        $this->assertContains(['etiqueta' => 'Base del costo', 'valor' => self::TEXTO_BASE_NETO], $this->renglones_de($respuesta));

        $assistant->estado = 'listo';
        $assistant->save();

        Queue::fake();
        Notification::fake();

        $this->actuar_como($this->dueno);

        $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $respuesta['tarjeta_id'] . '/confirmar')->assertStatus(200);

        $masiva = MasiveUpdate::where('user_id', $this->dueno->id)->orderBy('id', 'DESC')->first();

        $this->assertNotNull($masiva);

        MasiveUpdateHelper::process_update($masiva->fresh());

        $this->assertEqualsWithDelta(6.62, (float) $this->articulo_a->fresh()->cost, 0.0000005);
        $this->assertEqualsWithDelta(6.62, (float) $this->articulo_b->fresh()->cost, 0.0000005);
    }

    /**
     * CA8 (compatibilidad; puede pasar en parte hoy): un monotributista —migrado y legacy— setea 6,62 sin base y con `con_iva` y
     * sale lo mismo de siempre, sin renglón «Base del costo» ni `cost_incluye_iva`; un inscripto con subir 10 % sin base, setear 0
     * sin base y subir 10 % redondeado con `con_iva` salen como dice el PLAN.
     *
     * @test
     */
    public function test_monotributista_y_porcentajes_siguen_como_antes()
    {
        $this->armar_articulos_del_proveedor();

        $esperado_form = [['type' => 'number', 'key' => 'set_cost', 'value' => 6.62]];

        $monotributistas = [
            'migrado' => ['usar_condicion_fiscal_en_costeo' => 1, 'condicion_iva_precios' => User::CONDICION_MT],
            'legacy'  => ['usar_condicion_fiscal_en_costeo' => 0, 'condicion_iva_precios' => User::CONDICION_MT],
        ];

        foreach ($monotributistas as $nombre => $configuracion) {

            $this->configurar_dueno($configuracion);

            foreach ([null, 'con_iva'] as $base) {

                list($respuesta) = $this->pedir_masiva($this->input_de_costo('setear', 6.62, $base));

                $detalle = $nombre . ' / base ' . json_encode($base) . ': ' . json_encode($respuesta);

                $this->assertTrue($respuesta['ok'], $detalle);
                $this->assertSame($esperado_form, AiMessageAction::find($respuesta['tarjeta_id'])->datos['update_form'], $detalle);
                $this->assertSame(['Costo → ' . FormatoIaHelper::monto(6.62)], $respuesta['cambios_legibles'], $detalle);

                foreach ($this->renglones_de($respuesta) as $renglon) {
                    $this->assertNotSame('Base del costo', $renglon['etiqueta'], $detalle);
                }
            }
        }

        // Un responsable inscripto.
        $this->configurar_dueno(['usar_condicion_fiscal_en_costeo' => 0, 'condicion_iva_precios' => User::CONDICION_RRII]);

        list($sube) = $this->pedir_masiva($this->input_de_costo('subir_porcentaje', 10));

        $this->assertTrue($sube['ok'], json_encode($sube));
        $this->assertSame(['Costo sube 10 %'], $sube['cambios_legibles']);
        $this->assertSame([['type' => 'number', 'key' => 'increment_cost', 'value' => 10]], AiMessageAction::find($sube['tarjeta_id'])->datos['update_form']);

        list($cero) = $this->pedir_masiva($this->input_de_costo('setear', 0));

        $this->assertTrue($cero['ok'], 'Setear 0 no pregunta la base: ' . json_encode($cero));

        list($con_base) = $this->pedir_masiva($this->input_de_costo('subir_porcentaje', 10, 'con_iva', ['redondear' => true]));

        $this->assertTrue($con_base['ok'], json_encode($con_base));
        $this->assertSame(['Costo sube 10 % sobre el costo con IVA (redondeado)'], $con_base['cambios_legibles']);
        $this->assertSame(
            [['type' => 'number', 'key' => 'increment_cost', 'value' => 10, 'round' => true, 'cost_incluye_iva' => true]],
            AiMessageAction::find($con_base['tarjeta_id'])->datos['update_form']
        );
    }

    /**
     * 🔴 CA9 (dato inválido → mensaje claro, nunca «Server Error»): una base que no es ninguna de las dos devuelve el motivo en
     * `error` y no arma tarjeta; «bruto» y «sin iva» se aceptan y dan con IVA y sin IVA.
     *
     * @test
     */
    public function test_una_base_invalida_devuelve_un_motivo_claro()
    {
        $this->armar_articulos_del_proveedor();

        $tarjetas_antes = AiMessageAction::count();

        list($respuesta) = $this->pedir_masiva($this->input_de_costo('setear', 6.62, 'mitad'));

        $this->assertFalse($respuesta['ok'], json_encode($respuesta));
        $this->assertSame('base_del_importe tiene que ser con_iva (el importe incluye IVA) o neto (sin IVA).', $respuesta['error']);
        $this->assertSame($tarjetas_antes, AiMessageAction::count(), 'Sin tarjeta.');

        list($bruto) = $this->pedir_masiva($this->input_de_costo('setear', 6.62, 'bruto'));

        $this->assertTrue($bruto['ok'], json_encode($bruto));
        $this->assertSame(['Costo → ' . FormatoIaHelper::monto(6.62) . ' con IVA'], $bruto['cambios_legibles']);

        list($sin_iva) = $this->pedir_masiva($this->input_de_costo('setear', 6.62, 'sin iva'));

        $this->assertTrue($sin_iva['ok'], json_encode($sin_iva));
        $this->assertSame(['Costo → ' . FormatoIaHelper::monto(6.62) . ' sin IVA'], $sin_iva['cambios_legibles']);
    }

    /**
     * Propone «costo +10 %» a los artículos del nombre dado, por el helper, y devuelve la tarjeta con los ejemplos.
     *
     * @param  string  $nombre
     * @return array  [respuesta, ejemplos guardados en la tarjeta]
     */
    protected function proponer_subida_de_costo($nombre)
    {
        list($conversation, $assistant) = $this->vuelta('subile el costo 10 %', null, null);

        $respuesta = PropuestaActualizacionMasivaIaHelper::proponer(ContextoDeCargaIa::de_la_conversacion($conversation), $assistant, [
            'filtros' => [['campo' => 'nombre', 'operador' => 'contiene', 'valor' => $nombre]],
            'cambios' => [['campo' => 'costo', 'operacion' => 'subir_porcentaje', 'valor' => 10]],
        ]);

        $this->assertTrue(!empty($respuesta['ok']), 'La tarjeta tiene que salir: ' . json_encode($respuesta));

        $ejemplos = AiMessageAction::find($respuesta['tarjeta_id'])->datos[PropuestaActualizacionMasivaIaHelper::CLAVE_EJEMPLOS];

        return [$respuesta, $ejemplos];
    }

    /**
     * 🔴 CA10 (c, listas de precio sin la lista «Precio final»): con listas, el precio de venta sale del costo aunque `price` esté
     * cargado; el ejemplo no puede decir «tiene precio manual». Hoy el flag sale true por `price > 0`.
     *
     * @test
     */
    public function test_con_listas_sin_precio_final_el_ejemplo_no_dice_precio_manual()
    {
        $this->configurar_dueno(['listas_de_precio' => 1]);

        $articulo = Article::create([
            'name'            => 'zz-t254 listas sin precio final',
            'user_id'         => $this->dueno->id,
            'status'          => 'active',
            'cost'            => 1000,
            'price'           => 800,
            'percentage_gain' => 0,
            'apply_provider_percentage_gain' => 0,
        ]);

        DB::table('articles')->where('id', $articulo->id)->update(['cost' => 1000, 'price' => 800, 'percentage_gain' => 0, 'final_price' => 1000]);

        list($respuesta, $ejemplos) = $this->proponer_subida_de_costo('zz-t254 listas sin precio final');

        $this->assertCount(1, $ejemplos, 'Guarda: el ejemplo del artículo tiene que existir (final_price > 0): ' . json_encode($respuesta));
        $this->assertFalse((bool) $ejemplos[0]['precio_manual'], json_encode($ejemplos[0]));

        $this->assertCount(1, $respuesta[PropuestaActualizacionMasivaIaHelper::CLAVE_EJEMPLOS]);
        $this->assertStringNotContainsString('tiene precio manual', $respuesta[PropuestaActualizacionMasivaIaHelper::CLAVE_EJEMPLOS][0]);
    }

    /**
     * 🔴 CA11 (c, final_price guardado desactualizado): un precio manual de 1000 con el final_price guardado en 1210 (quedó con el
     * IVA sumado) y un costo que no participa: el ejemplo va de 1210 a 1000, y la línea dice que el costo no lo mueve y que la
     * diferencia sale de recalcular el precio manual, no que «el precio de venta no se mueve».
     *
     * @test
     */
    public function test_precio_manual_desactualizado_no_dice_que_no_se_mueve()
    {
        $articulo = Article::create([
            'name'            => 'zz-t254 manual desactualizado',
            'user_id'         => $this->dueno->id,
            'status'          => 'active',
            'cost'            => 500,
            'price'           => 1000,
            'percentage_gain' => 0,
            'iva_id'          => null,
            'apply_provider_percentage_gain' => 0,
        ]);

        DB::table('articles')->where('id', $articulo->id)->update(['cost' => 500, 'price' => 1000, 'percentage_gain' => 0, 'iva_id' => null, 'final_price' => 1210]);

        list($respuesta, $ejemplos) = $this->proponer_subida_de_costo('zz-t254 manual desactualizado');

        $this->assertCount(1, $ejemplos, json_encode($respuesta));
        $this->assertEqualsWithDelta(1210, (float) $ejemplos[0]['antes'], 0.01);
        $this->assertEqualsWithDelta(1000, (float) $ejemplos[0]['despues'], 0.01);
        $this->assertTrue((bool) $ejemplos[0]['precio_manual'], json_encode($ejemplos[0]));

        $linea = $respuesta[PropuestaActualizacionMasivaIaHelper::CLAVE_EJEMPLOS][0];

        $this->assertStringContainsString('tiene precio manual: el costo no lo mueve, la diferencia sale de recalcular el precio manual', $linea);
        $this->assertStringNotContainsString('el precio de venta no se mueve', $linea);
    }
}
