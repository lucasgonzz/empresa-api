<?php

namespace Tests\Feature\SinAnthropic;

use App\Models\AiTokenUsage;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión producto-sin-anthropic (8/12/2026), CA3 (b, e, f-API, g): el CONTRATO de empresa-api con el admin y
 * con las SPA, que tiene que funcionar con las dos puntas en cualquier orden de despliegue (decisión de Lucas
 * del 14/8/2026: compatible hacia atrás, siempre).
 *
 *  - `GET|PUT admin-sync/modelos-ia` (admin-api → admin-spa): la empresa nueva ofrece SÓLO opciones DeepSeek,
 *    agrega el campo opcional `tareas.*.opcion_guardada`, y el PUT sigue ACEPTANDO `claude_*` (un admin viejo no
 *    se rompe) normalizándolas a su equivalente DeepSeek; una opción que no existe sigue dando 422.
 *  - `GET|PUT user/asistente-config` (ia-spa, empresa-spa): las claves `proveedor`, `proveedores_disponibles` y
 *    `pensamientos_por_proveedor` se conservan (sólo con deepseek adentro); un PUT con `proveedor: 'anthropic'`
 *    (ia-spa viejo) contesta 200 y se ignora.
 *  - `GET admin-sync/asistente/disponibilidad`: sólo con la clave de DeepSeek alcanza; sólo con la de Anthropic
 *    es 503 `ia_sin_credenciales`. El motivo `escaneo_factura_sin_credenciales` deja de emitirse.
 *  - Consumo histórico: las filas `proveedor = 'anthropic'` siguen saliendo igual en `admin-sync/consumo-ia` y
 *    en `mi-consumo-ia`.
 *
 * 🔴 Ningún test sale a la red (Http::fake vacío; el freno de internet de los tests frena todo lo demás).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
class ContratoConAdminYSpasTest extends TestCase
{
    use DatabaseTransactions;

    /** La clave del header que tiene cargada este cliente. */
    const CLAVE = 'clave-admin-de-prueba-u1';

    /** @var User El dueño de la instancia. */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();

        config([
            'services.admin_api.api_key'         => self::CLAVE,
            'services.admin_api.require_api_key' => false,
            'services.deepseek.api_key'          => 'sk-deepseek-de-prueba',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio contrato U1',
            'company_name' => 'Ferretería contrato U1',
            'email'        => 'contrato-u1-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        config(['app.USER_ID' => $this->comercio->id]);

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (! $extencion) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }

        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');
    }

    /**
     * @return array
     */
    protected function headers(): array
    {
        return ['X-Admin-Api-Key' => self::CLAVE];
    }

    /**
     * Escribe columnas del dueño SIN pasar por el helper: una configuración VIEJA tal como quedó en la base.
     *
     * @param  array  $columnas
     * @return void
     */
    protected function escribir_columnas(array $columnas): void
    {
        DB::table('users')->where('id', $this->comercio->id)->update($columnas);
    }

    /**
     * El GET ofrece sólo opciones DeepSeek y agrega `opcion_guardada` (null cuando no hay valor viejo).
     *
     * @group admin-sync
     * @return void
     */
    public function test_el_get_de_modelos_ia_ofrece_solo_deepseek_y_suma_opcion_guardada(): void
    {
        $r = $this->getJson('api/admin-sync/modelos-ia', $this->headers());

        $r->assertStatus(200)->assertJsonCount(2, 'opciones');

        $this->assertSame(['deepseek_flash', 'deepseek_pro'], array_column($r->json('opciones'), 'id'));
        $this->assertSame(['deepseek_flash', 'deepseek_pro'], $r->json('tareas.whatsapp.opciones_validas'));
        $this->assertSame(['deepseek_flash'], $r->json('tareas.imagenes.opciones_validas'));
        $this->assertArrayHasKey('opcion_guardada', $r->json('tareas.whatsapp'));
        $this->assertNull($r->json('tareas.whatsapp.opcion_guardada'));
    }

    /**
     * CA3b: el GET de un cliente con opciones viejas guardadas las muestra normalizadas y trae el valor crudo.
     *
     * @group admin-sync
     * @return void
     */
    public function test_el_get_de_un_cliente_con_opciones_viejas_muestra_deepseek_y_el_valor_guardado(): void
    {
        $this->escribir_columnas([
            'ia_modelo_whatsapp' => 'claude_sonnet',
            'ia_modelo_imagenes' => 'claude_opus',
            'ia_modelo_excel'    => 'claude_opus',
        ]);

        $r = $this->getJson('api/admin-sync/modelos-ia', $this->headers());

        $r->assertStatus(200)
          ->assertJsonPath('tareas.whatsapp.opcion', 'deepseek_flash')
          ->assertJsonPath('tareas.whatsapp.opcion_guardada', 'claude_sonnet')
          ->assertJsonPath('tareas.imagenes.opcion', 'deepseek_flash')
          ->assertJsonPath('tareas.imagenes.opcion_guardada', 'claude_opus')
          ->assertJsonPath('tareas.excel.opcion', 'deepseek_pro')
          ->assertJsonPath('tareas.excel.efectiva.proveedor', 'deepseek')
          ->assertJsonPath('tareas.excel.efectiva.modelo', 'deepseek-v4-pro');
    }

    /**
     * CA3b: un admin VIEJO manda `claude_haiku` por PUT: 200 y la columna queda en `deepseek_flash`.
     *
     * @group admin-sync
     * @return void
     */
    public function test_un_put_con_una_opcion_claude_se_acepta_y_se_guarda_normalizada(): void
    {
        $r = $this->putJson('api/admin-sync/modelos-ia', ['whatsapp' => 'claude_haiku', 'excel' => 'claude_sonnet', 'imagenes' => 'claude_opus'], $this->headers());

        $r->assertStatus(200);

        $fila = DB::table('users')->where('id', $this->comercio->id)->first();

        $this->assertSame('deepseek_flash', $fila->ia_modelo_whatsapp);
        $this->assertSame('deepseek_flash', $fila->ia_modelo_excel);
        $this->assertSame('deepseek_flash', $fila->ia_modelo_imagenes, 'Imágenes no acepta Pro: Opus se guarda como Flash.');
    }

    /**
     * CA3b: una opción que no existe sigue dando 422 y no se guarda nada.
     *
     * @group admin-sync
     * @return void
     */
    public function test_un_put_con_una_opcion_que_no_existe_da_422_y_no_guarda_nada(): void
    {
        $r = $this->putJson('api/admin-sync/modelos-ia', ['whatsapp' => 'gpt', 'excel' => 'deepseek_pro'], $this->headers());

        $r->assertStatus(422);

        $fila = DB::table('users')->where('id', $this->comercio->id)->first();

        $this->assertNull($fila->ia_modelo_whatsapp);
        $this->assertNull($fila->ia_modelo_excel, 'Con un solo error no se guarda ninguna.');
    }

    /**
     * CA3f: ia-spa viejo manda `proveedor: 'anthropic'`: 200 y se ignora; el asistente queda en DeepSeek.
     *
     * @group admin-sync
     * @return void
     */
    public function test_el_put_de_asistente_config_acepta_proveedor_anthropic_y_lo_ignora(): void
    {
        $r = $this->actingAs($this->comercio, 'sanctum')
            ->putJson('api/user/asistente-config', ['confianza' => 'resuelto', 'pensamiento' => 'agil', 'proveedor' => 'anthropic']);

        $r->assertStatus(200)->assertJsonPath('proveedor', 'deepseek');

        $this->assertSame('deepseek', (string) $this->comercio->fresh()->agente_proveedor);
    }

    /**
     * CA3f: el GET conserva las tres claves del contrato, con DeepSeek adentro.
     *
     * @group admin-sync
     * @return void
     */
    public function test_el_get_de_asistente_config_conserva_las_claves_con_solo_deepseek(): void
    {
        $r = $this->actingAs($this->comercio, 'sanctum')->getJson('api/user/asistente-config');

        $r->assertStatus(200)
          ->assertJsonPath('proveedor', 'deepseek')
          ->assertJsonPath('proveedores_disponibles', ['deepseek']);

        $this->assertSame(['deepseek'], array_keys($r->json('pensamientos_por_proveedor')));
        $this->assertSame(['agil', 'profundo'], $r->json('pensamientos_por_proveedor.deepseek'));
    }

    /**
     * CA3f: sin clave de DeepSeek (aunque haya una de Anthropic) `proveedores_disponibles` es vacío: ia-spa lo
     * usa para decir «la IA no está configurada en este sistema».
     *
     * @group admin-sync
     * @return void
     */
    public function test_sin_clave_de_deepseek_los_proveedores_disponibles_son_vacios(): void
    {
        config(['services.deepseek.api_key' => '', 'services.anthropic.api_key' => 'sk-ant-de-prueba']);

        $r = $this->actingAs($this->comercio, 'sanctum')->getJson('api/user/asistente-config');

        $r->assertStatus(200)->assertJsonPath('proveedores_disponibles', []);
    }

    /**
     * CA3g: con sólo la clave de DeepSeek el canal de WhatsApp del dueño está disponible (200).
     *
     * @group admin-sync
     * @return void
     */
    public function test_la_disponibilidad_con_solo_deepseek_es_200(): void
    {
        config(['services.anthropic.api_key' => '']);

        $this->getJson('api/admin-sync/asistente/disponibilidad', $this->headers())
            ->assertStatus(200)
            ->assertExactJson(['disponible' => true, 'user_id' => (int) $this->comercio->id]);
    }

    /**
     * CA3g: con sólo la clave de Anthropic es 503 `ia_sin_credenciales` (la de Anthropic ya no sirve de nada).
     *
     * @group admin-sync
     * @return void
     */
    public function test_la_disponibilidad_con_solo_anthropic_es_503_ia_sin_credenciales(): void
    {
        config(['services.deepseek.api_key' => '', 'services.anthropic.api_key' => 'sk-ant-de-prueba']);

        $this->getJson('api/admin-sync/asistente/disponibilidad', $this->headers())
            ->assertStatus(503)
            ->assertExactJson(['disponible' => false, 'motivo' => 'ia_sin_credenciales']);
    }

    /**
     * CA3e: el consumo histórico con `proveedor = 'anthropic'` sigue saliendo igual en el endpoint del admin
     * y en el consumo del dueño.
     *
     * @group admin-sync
     * @return void
     */
    public function test_el_consumo_historico_de_anthropic_sigue_saliendo(): void
    {
        AiTokenUsage::create([
            'user_id'                     => $this->comercio->id,
            'auth_user_id'                => null,
            'proceso'                     => 'chat_mensaje',
            'proveedor'                   => 'anthropic',
            'modelo'                      => 'claude-historico-de-prueba',
            'input_tokens'                => 120,
            'output_tokens'               => 30,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens'     => 0,
        ]);

        $r = $this->getJson('api/admin-sync/consumo-ia', $this->headers());

        $r->assertStatus(200);

        $texto = json_encode($r->json());

        $this->assertStringContainsString('"anthropic"', $texto, 'La fila histórica conserva su proveedor.');
        $this->assertStringContainsString('claude-historico-de-prueba', $texto);

        $this->actingAs($this->comercio, 'sanctum')->getJson('api/mi-consumo-ia')->assertStatus(200);
    }
}
