<?php

namespace Tests\Feature\SinAnthropic;

use App\Http\Controllers\Helpers\AiTokenUsageHelper;
use App\Http\Controllers\Helpers\asistente_ia\ModelosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ProveedorIaHelper;
use App\Models\AiTokenUsage;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Misión producto-sin-anthropic (8/12/2026), CA2 y CA3 (a, b, c) del núcleo de empresa-api: con qué modelo y
 * con qué thinking corre CADA tarea, y que NO existe camino de vuelta a Anthropic.
 *
 * Evidencia de los modelos (PLAN §2, doc oficial de DeepSeek leída el 8/12/2026: api-docs.deepseek.com
 * /quick_start/pricing y /guides/anthropic_api): `deepseek-flash` (config `services.deepseek.model_agil` y
 * `model_vision`) ve imágenes y corre con el thinking apagado; `deepseek-v4-pro` (`model_profundo`) razona
 * (thinking `enabled`) y NO ve imágenes. Los ids salen de config/services.php (nunca inventados): estos tests
 * los leen de ahí y verifican además que son los de la doc.
 *
 * Tabla de modelos por flujo (§2): Excel = Pro (default existente); WhatsApp / imágenes / asistente / medidas =
 * Flash; un turno con foto va siempre al modelo de visión (Flash), aunque la opción elegida sea Pro.
 *
 * 🔴 Ningún test sale a la red: acá sólo se resuelve y, donde se llama, el Http::fake atiende a DeepSeek.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
class ResolucionDeModelosTest extends TestCase
{
    use DatabaseTransactions;

    /** @var User El dueño del comercio de prueba. */
    protected $dueno;

    protected function setUp(): void
    {
        parent::setUp();

        /* La clave de DeepSeek (falsa) y NADA de Anthropic: el entorno de tests ya es así, se explicita. */
        config(['services.deepseek.api_key' => 'sk-deepseek-de-prueba']);

        $this->dueno = User::create([
            'name'         => 'Comercio resolución de modelos',
            'company_name' => 'Ferretería resolución',
            'email'        => 'resolucion-modelos-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);
    }

    /**
     * Escribe columnas del dueño SIN pasar por Eloquent ni por `ModelosIaHelper::guardar()`: así se arma una
     * configuración VIEJA (`claude_*`) tal como quedó guardada en la base de un cliente real.
     *
     * @param  array  $columnas
     * @return \App\Models\User El dueño recargado de la base.
     */
    protected function dueno_con_columnas(array $columnas): User
    {
        DB::table('users')->where('id', $this->dueno->id)->update($columnas);

        return User::find($this->dueno->id);
    }

    /**
     * Los ids de la doc: si alguien los cambia en config, estos tests avisan antes de afirmar sobre ellos.
     *
     * @return void
     */
    public function test_los_ids_de_modelo_son_los_de_la_doc_de_deepseek(): void
    {
        $this->assertSame('deepseek-flash', config('services.deepseek.model_agil'));
        $this->assertSame('deepseek-flash', config('services.deepseek.model_vision'));
        $this->assertSame('deepseek-v4-pro', config('services.deepseek.model_profundo'));
        $this->assertSame('https://api.deepseek.com/anthropic', config('services.deepseek.base_url'));
    }

    /**
     * CA2: con la config por defecto, la importación de Excel corre en Pro con el razonamiento prendido.
     *
     * @return void
     */
    public function test_excel_corre_en_pro_con_thinking_enabled(): void
    {
        $ia = ModelosIaHelper::resolver($this->dueno, ModelosIaHelper::TAREA_EXCEL);

        $this->assertNotNull($ia);
        $this->assertSame('deepseek', $ia['proveedor']);
        $this->assertSame('deepseek-v4-pro', $ia['modelo']);
        $this->assertSame('enabled', $ia['thinking']['type']);
        $this->assertSame('deepseek_pro', $ia['opcion_efectiva']);
        $this->assertFalse((bool) $ia['fallback']);
    }

    /**
     * CA2: WhatsApp con la opción Pro y una foto en el turno → Flash (el modelo de visión), porque Pro no ve.
     *
     * @return void
     */
    public function test_whatsapp_con_pro_y_foto_va_a_flash(): void
    {
        $dueno = $this->dueno_con_columnas(['ia_modelo_whatsapp' => 'deepseek_pro']);

        $con_foto = ModelosIaHelper::resolver($dueno, ModelosIaHelper::TAREA_WHATSAPP, true);
        $sin_foto = ModelosIaHelper::resolver($dueno, ModelosIaHelper::TAREA_WHATSAPP, false);

        $this->assertSame('deepseek-flash', $con_foto['modelo'], 'Con foto, Pro no ve: va el modelo de visión.');
        $this->assertTrue($con_foto['vision']);
        $this->assertSame('deepseek-v4-pro', $sin_foto['modelo'], 'Sin foto, la opción elegida manda.');
    }

    /**
     * CA2: la validación de imágenes es de visión pura: Flash, thinking apagado, con visión.
     *
     * @return void
     */
    public function test_imagenes_corre_en_flash_con_vision(): void
    {
        $ia = ModelosIaHelper::resolver($this->dueno, ModelosIaHelper::TAREA_IMAGENES, true);

        $this->assertSame('deepseek', $ia['proveedor']);
        $this->assertSame('deepseek-flash', $ia['modelo']);
        $this->assertSame('disabled', $ia['thinking']['type']);
        $this->assertTrue($ia['vision']);
    }

    /**
     * CA2: la búsqueda masiva de medidas (sin columna propia) también es Flash.
     *
     * @return void
     */
    public function test_busqueda_de_medidas_corre_en_flash(): void
    {
        $ia = ModelosIaHelper::resolver($this->dueno, ModelosIaHelper::TAREA_BUSQUEDA_MEDIDAS);

        $this->assertSame('deepseek', $ia['proveedor']);
        $this->assertSame('deepseek-flash', $ia['modelo']);
    }

    /**
     * CA2: el asistente con una foto en el turno corre en el modelo de visión de DeepSeek (Flash), no en Haiku.
     *
     * @return void
     */
    public function test_asistente_con_foto_corre_en_flash_y_no_en_haiku(): void
    {
        $ia      = ModelosIaHelper::resolver($this->dueno, ModelosIaHelper::TAREA_ASISTENTE, true);
        $eleccion = ProveedorIaHelper::modelo_del_asistente($this->dueno, true);

        $this->assertNotNull($ia, 'Con la clave de DeepSeek el asistente con foto tiene con qué correr.');
        $this->assertSame('deepseek', $ia['proveedor']);
        $this->assertSame('deepseek-flash', $ia['modelo']);
        $this->assertTrue($ia['vision']);
        $this->assertSame('deepseek', $eleccion['proveedor']);
        $this->assertSame('deepseek-flash', $eleccion['modelo']);
    }

    /**
     * CA3a: con `ANTHROPIC_API_KEY` cargada y la clave de DeepSeek VACÍA, `resolver()` devuelve null para cada
     * tarea (el camino "sin configurar" de cada flujo) y NO sale ningún pedido a ningún host.
     *
     * @return void
     */
    public function test_sin_clave_de_deepseek_resolver_da_null_aunque_haya_clave_de_anthropic(): void
    {
        config(['services.deepseek.api_key' => '', 'services.anthropic.api_key' => 'sk-ant-de-prueba']);
        Http::fake();

        foreach ([
            ModelosIaHelper::TAREA_ASISTENTE,
            ModelosIaHelper::TAREA_WHATSAPP,
            ModelosIaHelper::TAREA_IMAGENES,
            ModelosIaHelper::TAREA_EXCEL,
            ModelosIaHelper::TAREA_BUSQUEDA_MEDIDAS,
        ] as $tarea) {
            $this->assertNull(ModelosIaHelper::resolver($this->dueno, $tarea, false), 'Sin clave de DeepSeek ' . $tarea . ' queda sin configurar.');
            $this->assertNull(ModelosIaHelper::resolver($this->dueno, $tarea, true), $tarea . ' con foto también.');
        }

        Http::assertNothingSent();
    }

    /**
     * CA3a: cuando no hay clave, queda un warning que nombra la variable que falta (uno por dueño y tarea).
     *
     * @return void
     */
    public function test_sin_clave_de_deepseek_resolver_avisa_en_el_log(): void
    {
        config(['services.deepseek.api_key' => '']);
        Log::spy();

        $this->assertNull(ModelosIaHelper::resolver($this->dueno, ModelosIaHelper::TAREA_EXCEL));

        Log::shouldHaveReceived('warning')->withArgs(function ($mensaje) {
            return strpos((string) $mensaje, 'DEEPSEEK_API_KEY') !== false;
        })->atLeast()->once();
    }

    /**
     * CA3a: el payload para el admin muestra `efectiva: null` en cada tarea sin clave, y las opciones del catálogo
     * son sólo DeepSeek (ninguna `claude_*`).
     *
     * @return void
     */
    public function test_el_payload_para_el_admin_sin_clave_muestra_efectiva_null_y_solo_deepseek(): void
    {
        config(['services.deepseek.api_key' => '', 'services.anthropic.api_key' => 'sk-ant-de-prueba']);

        $payload = ModelosIaHelper::payload_para_admin($this->dueno);

        $ids = [];
        foreach ($payload['opciones'] as $opcion) {
            $ids[] = $opcion['id'];
            $this->assertSame('deepseek', $opcion['proveedor']);
            $this->assertFalse($opcion['disponible'], 'Sin clave, ninguna opción está disponible.');
        }

        $this->assertSame(['deepseek_flash', 'deepseek_pro'], $ids);

        foreach ($payload['tareas'] as $tarea => $datos) {
            $this->assertNull($datos['efectiva'], 'efectiva null en ' . $tarea);
        }
    }

    /**
     * CA3b: las opciones viejas se normalizan al LEER (Sonnet/Haiku → Flash, Opus → Pro; imágenes siempre Flash)
     * y NO se reescribe la fila (`updated_at` queda igual). El payload conserva el valor crudo en
     * `opcion_guardada` para que el admin lo muestre.
     *
     * @return void
     */
    public function test_las_opciones_viejas_se_normalizan_al_leer_sin_escribir_la_fila(): void
    {
        $dueno = $this->dueno_con_columnas([
            'ia_modelo_whatsapp' => 'claude_sonnet',
            'ia_modelo_imagenes' => 'claude_opus',
            'ia_modelo_excel'    => 'claude_opus',
        ]);

        $antes = DB::table('users')->where('id', $dueno->id)->value('updated_at');

        $this->assertSame('deepseek_flash', ModelosIaHelper::opcion_elegida($dueno, ModelosIaHelper::TAREA_WHATSAPP));
        $this->assertSame('deepseek_flash', ModelosIaHelper::opcion_elegida($dueno, ModelosIaHelper::TAREA_IMAGENES));
        $this->assertSame('deepseek_pro', ModelosIaHelper::opcion_elegida($dueno, ModelosIaHelper::TAREA_EXCEL));

        $payload = ModelosIaHelper::payload_para_admin($dueno);

        $this->assertSame('claude_sonnet', $payload['tareas']['whatsapp']['opcion_guardada']);
        $this->assertSame('claude_opus', $payload['tareas']['imagenes']['opcion_guardada']);
        $this->assertSame('claude_opus', $payload['tareas']['excel']['opcion_guardada']);
        $this->assertSame('deepseek_flash', $payload['tareas']['whatsapp']['opcion']);
        $this->assertSame('deepseek_pro', $payload['tareas']['excel']['opcion']);

        $this->assertSame('deepseek', $payload['tareas']['excel']['efectiva']['proveedor']);
        $this->assertSame('deepseek-v4-pro', $payload['tareas']['excel']['efectiva']['modelo']);

        $this->assertSame($antes, DB::table('users')->where('id', $dueno->id)->value('updated_at'), 'Leer no reescribe la fila.');
        $this->assertSame('claude_sonnet', DB::table('users')->where('id', $dueno->id)->value('ia_modelo_whatsapp'), 'La columna sigue con el valor viejo.');
    }

    /**
     * CA3c: un empleado o dueño con `agente_proveedor = 'anthropic'` guardado: el asistente corre DeepSeek.
     *
     * @return void
     */
    public function test_agente_proveedor_anthropic_guardado_corre_deepseek(): void
    {
        $dueno = $this->dueno_con_columnas(['agente_proveedor' => 'anthropic', 'agente_pensamiento' => 'equilibrado']);

        $this->assertSame('deepseek', ProveedorIaHelper::proveedor_de($dueno));
        $this->assertSame('deepseek', ProveedorIaHelper::proveedor_elegido($dueno));

        $eleccion = ProveedorIaHelper::modelo_del_asistente($dueno);

        $this->assertSame('deepseek', $eleccion['proveedor']);
        $this->assertSame('agil', $eleccion['pensamiento'], 'Un "equilibrado" viejo corre como ágil: DeepSeek no tiene equilibrado.');
        $this->assertSame('deepseek-flash', $eleccion['modelo']);
    }

    /**
     * El catálogo y el helper de proveedor ya no conocen a Anthropic: sin constantes, sin opciones `claude_*`,
     * `PROVEEDORES` es sólo DeepSeek y existe la tabla de normalización de las opciones legadas.
     *
     * @return void
     */
    public function test_el_catalogo_y_los_proveedores_son_solo_deepseek(): void
    {
        $this->assertSame(['deepseek'], ProveedorIaHelper::PROVEEDORES);
        $this->assertSame(['deepseek_flash', 'deepseek_pro'], array_keys(ModelosIaHelper::OPCIONES));

        foreach (['ANTHROPIC', 'MODELO_HAIKU_IMAGENES', 'ANTHROPIC_VERSION', 'ANTHROPIC_BETA'] as $constante) {
            $this->assertFalse(defined(ProveedorIaHelper::class . '::' . $constante), 'ProveedorIaHelper::' . $constante . ' tiene que desaparecer.');
        }

        foreach (['CLAUDE_HAIKU', 'CLAUDE_SONNET', 'CLAUDE_OPUS', 'CONFIG_LEGADO_ANTHROPIC'] as $constante) {
            $this->assertFalse(defined(ModelosIaHelper::class . '::' . $constante), 'ModelosIaHelper::' . $constante . ' tiene que desaparecer.');
        }

        $this->assertSame(
            ['claude_haiku' => 'deepseek_flash', 'claude_sonnet' => 'deepseek_flash', 'claude_opus' => 'deepseek_pro'],
            ModelosIaHelper::OPCIONES_LEGADAS
        );

        $this->assertNull(config('services.anthropic'), 'El bloque de configuración services.anthropic ya no existe.');
        $this->assertSame('DeepSeek', ProveedorIaHelper::nombre_de('deepseek'));
        $this->assertSame('otro', ProveedorIaHelper::nombre_de('otro'), 'Un proveedor desconocido no se llama "Claude" por defecto.');
    }

    /**
     * El cliente HTTP le habla a DeepSeek con `Authorization: Bearer` y NO manda `x-api-key`, `anthropic-version`
     * ni `anthropic-beta` (DeepSeek acepta Bearer e ignora los otros; doc anthropic_api, 8/12/2026).
     *
     * @return void
     */
    public function test_el_cliente_http_usa_bearer_y_no_manda_headers_de_anthropic(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        ProveedorIaHelper::cliente_http('deepseek', 5)->post(ProveedorIaHelper::url_messages('deepseek'), ['model' => 'deepseek-flash']);

        Http::assertSent(function ($request) {
            $headers = array_change_key_case($request->headers(), CASE_LOWER);

            return $request->url() === 'https://api.deepseek.com/anthropic/v1/messages'
                && isset($headers['authorization'])
                && $headers['authorization'] === ['Bearer sk-deepseek-de-prueba']
                && ! isset($headers['x-api-key'])
                && ! isset($headers['anthropic-version'])
                && ! isset($headers['anthropic-beta']);
        });
    }

    /**
     * C10: un consumo registrado sin proveedor queda como `deepseek` (hoy el default es 'anthropic').
     *
     * @return void
     */
    public function test_el_consumo_sin_proveedor_se_registra_como_deepseek(): void
    {
        AiTokenUsageHelper::registrar([
            'user_id' => $this->dueno->id,
            'proceso' => 'resumen_prueba_u1',
            'body'    => ['model' => 'deepseek-flash', 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]],
        ]);

        $fila = AiTokenUsage::where('user_id', $this->dueno->id)->where('proceso', 'resumen_prueba_u1')->first();

        $this->assertNotNull($fila);
        $this->assertSame('deepseek', $fila->proveedor);
    }

    /**
     * Los consumos HISTÓRICOS con `proveedor = 'anthropic'` siguen existiendo y se pueden leer (no se tocan).
     *
     * @return void
     */
    public function test_un_consumo_historico_de_anthropic_se_conserva(): void
    {
        AiTokenUsageHelper::registrar([
            'user_id'   => $this->dueno->id,
            'proceso'   => 'historico_u1',
            'proveedor' => 'anthropic',
            'modelo'    => 'claude-haiku-historico',
            'body'      => ['usage' => ['input_tokens' => 10, 'output_tokens' => 5]],
        ]);

        $fila = AiTokenUsage::where('user_id', $this->dueno->id)->where('proceso', 'historico_u1')->first();

        $this->assertSame('anthropic', $fila->proveedor);
    }
}
