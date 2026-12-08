<?php

namespace Tests\Feature\SinAnthropic;

use App\Http\Controllers\Helpers\import\article\AiExcelAnalyzer;
use App\Http\Controllers\Helpers\import\client\AiClientAnalyzer;
use App\Http\Controllers\Helpers\import\provider\AiProviderAnalyzer;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiTokenUsage;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\ArticleImageValidationService;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\WhatsappBotAiService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/**
 * Misión producto-sin-anthropic (8/12/2026), CA5: CALIDAD Y FORMATO con datos ficticios. No se mide qué tan bien
 * contesta DeepSeek (no hay llamadas reales ni comparación con Claude): se mide que, dada una respuesta
 * PLAUSIBLE de DeepSeek (fixtures armadas a mano en `tests/Fixtures/SinAnthropic/`), cada flujo la lee bien y deja
 * el resultado en el FORMATO de siempre: el contrato de salida de los analizadores de Excel, el veredicto de la
 * validación de imágenes, el texto del bot y el gasto registrado con `proveedor = deepseek`.
 *
 * ESTRUCTURA PARA SUMAR FLUJOS (U2 y U3 agregan SUS casos sin tocar los de U1): `proveedor_de_flujos_u1()` (acá),
 * `proveedor_de_flujos_u2()` y `proveedor_de_flujos_u3()` (declarados VACÍOS) devuelven nombres de flujo; por cada
 * flujo `X` existe un método `calidad_X()` con sus afirmaciones.
 *
 * 🔴 Ningún test sale a la red: el fake atiende sólo a DeepSeek.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
class CalidadYFormatoTest extends SinAnthropicTestCase
{
    /** La URL exacta del endpoint compatible de DeepSeek. */
    const URL_DEEPSEEK = 'https://api.deepseek.com/anthropic/v1/messages';

    /* =====================================================================
     * Data providers
     * ================================================================== */

    /**
     * @param  array<int, string>  $flujos
     * @return array<string, array>
     */
    protected function filas_de(array $flujos): array
    {
        $filas = [];

        foreach ($flujos as $flujo) {
            $filas[$flujo] = [$flujo];
        }

        return $filas;
    }

    /**
     * @return array<string, array>
     */
    public function proveedor_de_flujos_u1(): array
    {
        return $this->filas_de(['excel_articulos', 'excel_clientes', 'excel_proveedores', 'validacion_imagenes', 'asistente', 'whatsapp']);
    }

    /**
     * U2 llena este método con `$this->filas_de([...])` (resúmenes, descripciones, paletas, catálogo PDF).
     *
     * @return array<string, array>
     */
    public function proveedor_de_flujos_u2(): array
    {
        return [];
    }

    /**
     * U3 llena este método con `$this->filas_de([...])` (escaneo, código de barras, fichas web).
     *
     * @return array<string, array>
     */
    public function proveedor_de_flujos_u3(): array
    {
        return [];
    }

    /**
     * @return array<string, array>
     */
    public function proveedor_de_flujos(): array
    {
        return array_merge($this->proveedor_de_flujos_u1(), $this->proveedor_de_flujos_u2(), $this->proveedor_de_flujos_u3());
    }

    /**
     * @dataProvider proveedor_de_flujos
     *
     * @param  string  $flujo
     * @return void
     */
    public function test_calidad_y_formato_por_flujo(string $flujo): void
    {
        $metodo = 'calidad_' . $flujo;

        $this->assertTrue(method_exists($this, $metodo), 'Falta el método ' . $metodo . '() para el flujo ' . $flujo);

        $this->{$metodo}();

        $this->afirmar_cero_pedidos_a_anthropic($flujo);
    }

    /* =====================================================================
     * Excel: artículos, clientes y proveedores (E3) — respuesta de Pro con `thinking` primero y prosa
     * ================================================================== */

    /**
     * Diez filas ficticias de artículos.
     *
     * @return array<int, array>
     */
    protected function filas_de_articulos(): array
    {
        $filas = [];

        for ($i = 1; $i <= 10; $i++) {
            $filas[] = ['77912340000' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'Artículo ficticio ' . $i, 'Marca ' . (($i % 3) + 1), 100 + $i, 150 + $i, 20 + $i];
        }

        return $filas;
    }

    /**
     * Diez filas ficticias de clientes o proveedores (la quinta columna es Teléfono/Email según el tipo).
     *
     * @param  string  $cuarta  Valor de la cuarta columna (localidad o email).
     * @return array<int, array>
     */
    protected function filas_de_terceros(string $cuarta): array
    {
        $filas = [];

        for ($i = 1; $i <= 10; $i++) {
            $filas[] = ['Razón ficticia ' . $i . ' S.A.', '30-7000000' . $i . '-' . ($i % 10), '341-555-010' . $i, $cuarta . ' ' . $i, 1000 * $i];
        }

        return $filas;
    }

    /**
     * Corre el análisis con la respuesta fixture de Pro y verifica el formato de salida y el pedido.
     *
     * @param  object  $analizador
     * @param  array   $encabezados
     * @param  array   $filas
     * @param  string  $fixture
     * @param  array   $esperado  excel_column => system_property
     * @param  string  $proceso   El proceso con el que se registra el consumo.
     * @return void
     */
    protected function verificar_mapeo_de_excel($analizador, array $encabezados, array $filas, string $fixture, array $esperado, string $proceso): void
    {
        $this->fingir_deepseek(function () use ($fixture) {
            return Http::response($this->fixture($fixture), 200);
        });

        $resultado = $analizador->analyze($this->xlsx_de($encabezados, $filas), 'lista.xlsx');

        /* El contrato de salida de siempre. */
        foreach (['column_mapping', 'provider_id', 'provider_confidence'] as $clave) {
            $this->assertArrayHasKey($clave, $resultado, 'Falta la clave ' . $clave . ' del contrato de salida.');
        }

        $obtenido = [];

        foreach ($resultado['column_mapping'] as $columna) {
            $this->assertArrayHasKey('excel_column', $columna);
            $this->assertArrayHasKey('system_property', $columna);
            $obtenido[$columna['excel_column']] = $columna['system_property'];
        }

        foreach ($esperado as $columna => $propiedad) {
            $this->assertSame($propiedad, isset($obtenido[$columna]) ? $obtenido[$columna] : null, 'La columna «' . $columna . '» tenía que mapearse a ' . $propiedad . '.');
        }

        /* Un solo pedido a DeepSeek Pro, con el razonamiento prendido y la clave por Bearer. */
        $this->assertSame(1, $this->pedidos_a_deepseek);
        $this->assertSame(self::URL_DEEPSEEK, $this->pedidos_detalle[0]['url']);
        $this->assertSame('deepseek-v4-pro', $this->payloads_a_deepseek[0]['model']);
        $this->assertSame('enabled', $this->payloads_a_deepseek[0]['thinking']['type']);

        $headers = array_change_key_case($this->pedidos_detalle[0]['headers'], CASE_LOWER);

        $this->assertArrayHasKey('authorization', $headers, 'La clave de DeepSeek viaja por Authorization: Bearer.');
        $this->assertSame(['Bearer sk-deepseek-de-prueba'], $headers['authorization']);
        $this->assertArrayNotHasKey('x-api-key', $headers);
        $this->assertArrayNotHasKey('anthropic-version', $headers);

        /* El gasto queda registrado con el proveedor que contestó. */
        $fila = AiTokenUsage::where('user_id', $this->dueno->id)->where('proceso', $proceso)->first();

        $this->assertNotNull($fila, 'Falta el consumo registrado del proceso ' . $proceso);
        $this->assertSame('deepseek', $fila->proveedor);
        $this->assertSame('deepseek-v4-pro', $fila->modelo);
    }

    protected function calidad_excel_articulos(): void
    {
        $this->verificar_mapeo_de_excel(
            new AiExcelAnalyzer($this->dueno->id),
            ['Código', 'Producto', 'Marca', 'Costo', 'Precio', 'Stock'],
            $this->filas_de_articulos(),
            'excel_articulos_pro.json',
            ['Código' => 'codigo_de_barras', 'Producto' => 'nombre', 'Marca' => 'marca', 'Costo' => 'costo', 'Precio' => 'precio', 'Stock' => 'stock_actual'],
            'import_excel_articulos'
        );
    }

    protected function calidad_excel_clientes(): void
    {
        $this->verificar_mapeo_de_excel(
            new AiClientAnalyzer($this->dueno->id),
            ['Razón social', 'CUIT', 'Teléfono', 'Localidad', 'Saldo'],
            $this->filas_de_terceros('Rosario'),
            'excel_clientes_pro.json',
            ['Razón social' => 'razon_social', 'CUIT' => 'cuit', 'Teléfono' => 'telefono', 'Localidad' => 'localidad', 'Saldo' => 'saldo_actual'],
            'import_excel_clientes'
        );
    }

    protected function calidad_excel_proveedores(): void
    {
        $this->verificar_mapeo_de_excel(
            new AiProviderAnalyzer($this->dueno->id),
            ['Razón social', 'CUIT', 'Teléfono', 'Email', 'Saldo'],
            $this->filas_de_terceros('compras@proveedor.test'),
            'excel_proveedores_pro.json',
            ['Razón social' => 'razon_social', 'CUIT' => 'cuit', 'Teléfono' => 'telefono', 'Email' => 'email', 'Saldo' => 'saldo_actual'],
            'import_excel_proveedores'
        );
    }

    /* =====================================================================
     * Validación de imágenes de artículos (E15)
     * ================================================================== */

    protected function calidad_validacion_imagenes(): void
    {
        config(['services.article_image_validation.enabled' => true]);

        $this->fingir_deepseek(function () {
            return Http::response($this->fixture('validacion_imagen_flash.json'), 200);
        });

        $articulo = Article::create(['name' => 'Destornillador Phillips 6 mm', 'user_id' => $this->dueno->id]);

        $veredicto = (new ArticleImageValidationService())->validate($this->png_binario(), $articulo, $this->dueno->id);

        $this->assertTrue($veredicto['evaluated']);
        $this->assertTrue($veredicto['accepted']);
        $this->assertSame('producto', $veredicto['type']);
        $this->assertSame('high', $veredicto['confidence']);
        $this->assertNotSame('', trim((string) $veredicto['reason']));

        $this->assertSame(1, $this->pedidos_a_deepseek);
        $this->assertSame(self::URL_DEEPSEEK, $this->pedidos_detalle[0]['url']);
        $this->assertSame('deepseek-flash', $this->payloads_a_deepseek[0]['model']);
        $this->assertSame('disabled', $this->payloads_a_deepseek[0]['thinking']['type']);

        $fila = AiTokenUsage::where('user_id', $this->dueno->id)->where('proceso', 'validacion_imagen_articulo')->first();

        $this->assertNotNull($fila);
        $this->assertSame('deepseek', $fila->proveedor);
    }

    /* =====================================================================
     * Asistente del dueño (E17)
     * ================================================================== */

    protected function calidad_asistente(): void
    {
        $this->fingir_deepseek(function () {
            return Http::response($this->fixture('whatsapp_respuesta_flash.json'), 200);
        });

        Event::fake([\App\Events\ChatIaMensajeActualizado::class]);

        $extension = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (! $extension) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }

        $this->dueno->extencions()->attach($extension->id);
        $this->dueno->load('extencions');

        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id, 'origen' => 'usuario']);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Hola, ¿cómo vengo?', 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame('¡Hola! Sí, tenemos tornillos de 3 pulgadas. ¿Cuántos necesitás?', $texto);
        $this->assertSame(self::URL_DEEPSEEK, $this->pedidos_detalle[0]['url']);
        $this->assertSame('deepseek-flash', $this->payloads_a_deepseek[0]['model']);

        $filas = AiTokenUsage::where('user_id', $this->dueno->id)->get();

        $this->assertGreaterThanOrEqual(1, $filas->count());

        foreach ($filas as $fila) {
            $this->assertSame('deepseek', $fila->proveedor, 'Todo el gasto del asistente se registra con deepseek.');
        }
    }

    /* =====================================================================
     * Bot de WhatsApp a clientes (E14)
     * ================================================================== */

    protected function calidad_whatsapp(): void
    {
        config(['broadcasting.default' => 'null']);

        $this->fingir_deepseek(function () {
            return Http::response($this->fixture('whatsapp_respuesta_flash.json'), 200);
        });

        $config = WhatsappBotConfig::create([
            'user_id' => $this->dueno->id, 'kapso_api_key' => 'kapso-u1', 'phone_number_id' => '5491100000012',
            'webhook_secret' => 'secreto-u1', 'is_active' => true,
        ]);

        $chat = WhatsappChat::create([
            'user_id' => $this->dueno->id, 'phone' => '5493416001112', 'ai_enabled' => true,
            'unread_count' => 1, 'last_message_at' => now(), 'last_inbound_at' => now(),
        ]);

        WhatsappChatMessage::create(['whatsapp_chat_id' => $chat->id, 'direction' => 'in', 'source' => 'cliente', 'body' => '¿Tenés tornillos de 3 pulgadas?']);

        $texto = (new WhatsappBotAiService())->generate_response($chat, $config->fresh());

        $this->assertSame('¡Hola! Sí, tenemos tornillos de 3 pulgadas. ¿Cuántos necesitás?', $texto);
        $this->assertSame(self::URL_DEEPSEEK, $this->pedidos_detalle[0]['url']);
        $this->assertSame('deepseek-flash', $this->payloads_a_deepseek[0]['model']);
        $this->assertSame('disabled', $this->payloads_a_deepseek[0]['thinking']['type']);

        $fila = AiTokenUsage::where('user_id', $this->dueno->id)->where('proceso', 'whatsapp_respuesta')->first();

        $this->assertNotNull($fila);
        $this->assertSame('deepseek', $fila->proveedor);
        $this->assertSame('deepseek-flash', $fila->modelo);
    }
}
