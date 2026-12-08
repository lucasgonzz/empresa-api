<?php

namespace Tests\Feature\SinAnthropic;

use App\Exceptions\AsistenteIaException;
use App\Http\Controllers\Helpers\import\article\AiExcelAnalyzer;
use App\Http\Controllers\Helpers\import\client\AiClientAnalyzer;
use App\Http\Controllers\Helpers\import\provider\AiProviderAnalyzer;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\WhatsappBotConfig;
use App\Models\WhatsappChat;
use App\Models\WhatsappChatMessage;
use App\Services\ArticleImageValidationService;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\WhatsappBotAiService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;

/**
 * Misión producto-sin-anthropic (8/12/2026), CA4c: DeepSeek FALLA de cada forma en cada flujo, y aun con la
 * configuración VIEJA de un cliente (Claude elegido, clave de Anthropic cargada, modelos legados) el flujo termina
 * en su estado de error existente y hace CERO pedidos a un host `anthropic.com`.
 *
 * Las seis fallas (SinAnthropicTestCase::FALLAS): timeout (cURL 28), 429, 500/503, cuerpo vacío (`content: []`),
 * JSON inválido en el texto y reintentos agotados (el respaldo Pro↔Flash también cae). Cada una se corre con la
 * configuración limpia y con la vieja: 12 casos por flujo.
 *
 * ESTRUCTURA PARA SUMAR FLUJOS (U2 y U3 agregan SUS casos sin tocar los de U1):
 *  - `proveedor_de_casos_u1()` (este archivo): Excel x3, validación de imágenes, asistente, bot de WhatsApp.
 *  - `proveedor_de_casos_u2()` y `proveedor_de_casos_u3()`: declarados VACÍOS; cada unidad los llena con los
 *    nombres de sus flujos.
 *  - Por cada flujo `X`: un método `ejecutar_flujo_X(string $falla): array` que corre el flujo real y devuelve lo
 *    que pasó, y opcionalmente `verificar_flujo_X(string $falla, array $resultado): void` con las afirmaciones del
 *    estado de error propio del flujo. La afirmación de CERO pedidos a Anthropic la hace el test genérico, siempre.
 *
 * 🔴 Ningún test sale a la red: el fake atiende sólo a DeepSeek; cualquier otro host lo frena el freno de internet
 * de los tests, y un host de Anthropic se frena aunque haya un fake.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
class FallasDeDeepSeekPorFlujoTest extends SinAnthropicTestCase
{
    /* =====================================================================
     * Data providers
     * ================================================================== */

    /**
     * Los flujos de U1 (el núcleo y los flujos configurables de empresa-api).
     *
     * @return array<int, string>
     */
    protected function flujos_de_u1(): array
    {
        return ['excel_articulos', 'excel_clientes', 'excel_proveedores', 'validacion_imagenes', 'asistente', 'whatsapp'];
    }

    /**
     * Arma las filas del data provider: flujo × falla × configuración (limpia | vieja).
     *
     * @param  array<int, string>  $flujos
     * @return array<string, array>
     */
    protected function casos_de(array $flujos): array
    {
        $casos = [];

        foreach ($flujos as $flujo) {
            foreach (self::FALLAS as $falla) {
                foreach ([false, true] as $config_vieja) {
                    $casos[$flujo . ' | ' . $falla . ' | ' . ($config_vieja ? 'config vieja' : 'config limpia')] = [$flujo, $falla, $config_vieja];
                }
            }
        }

        return $casos;
    }

    /**
     * @return array<string, array>
     */
    public function proveedor_de_casos_u1(): array
    {
        return $this->casos_de($this->flujos_de_u1());
    }

    /**
     * U2 (flujos de texto: resúmenes, descripciones, paletas, catálogo PDF) llena este método con
     * `$this->casos_de([...])`. Declarado vacío por U1.
     *
     * @return array<string, array>
     */
    public function proveedor_de_casos_u2(): array
    {
        return [];
    }

    /**
     * U3 (flujos con capacidades: escaneo, código de barras, fichas web) llena este método con
     * `$this->casos_de([...])`. Declarado vacío por U1.
     *
     * @return array<string, array>
     */
    public function proveedor_de_casos_u3(): array
    {
        return [];
    }

    /**
     * Todos los casos: los de U1 más los de U2 y U3.
     *
     * @return array<string, array>
     */
    public function proveedor_de_casos(): array
    {
        return array_merge($this->proveedor_de_casos_u1(), $this->proveedor_de_casos_u2(), $this->proveedor_de_casos_u3());
    }

    /* =====================================================================
     * El test genérico
     * ================================================================== */

    /**
     * @dataProvider proveedor_de_casos
     *
     * @param  string  $flujo
     * @param  string  $falla
     * @param  bool    $config_vieja
     * @return void
     */
    public function test_cero_pedidos_a_anthropic_con_cada_falla(string $flujo, string $falla, bool $config_vieja): void
    {
        $contexto = $flujo . ' / ' . $falla . ($config_vieja ? ' / config vieja' : '');

        if ($config_vieja) {
            $this->aplicar_configuracion_vieja();
        }

        $this->fingir_falla($falla);

        $ejecutar = 'ejecutar_flujo_' . $flujo;

        $this->assertTrue(method_exists($this, $ejecutar), 'Falta el método ' . $ejecutar . '() para el flujo ' . $flujo);

        $resultado = $this->{$ejecutar}($falla);

        /* La afirmación central, siempre: cero pedidos a Anthropic. */
        $this->afirmar_cero_pedidos_a_anthropic($contexto);

        $verificar = 'verificar_flujo_' . $flujo;

        if (method_exists($this, $verificar)) {
            $this->{$verificar}($falla, $resultado);
        }
    }

    /* =====================================================================
     * Excel de artículos, clientes y proveedores (E3)
     * ================================================================== */

    /**
     * Corre el análisis de un Excel con el analizador dado y devuelve el mensaje de la excepción (o null).
     *
     * @param  object  $analizador
     * @return array{mensaje: string|null, clase: string, pedidos: int}
     */
    protected function analizar_un_excel($analizador): array
    {
        $ruta = $this->xlsx_de(
            ['Código', 'Producto', 'Costo', 'Precio'],
            [['7791234000011', 'Martillo 500 g', 100, 150], ['7791234000028', 'Destornillador Phillips', 80, 120]]
        );

        $mensaje = null;

        try {
            $analizador->analyze($ruta, 'lista.xlsx');
        } catch (\RuntimeException $e) {
            $mensaje = $e->getMessage();
        }

        return ['mensaje' => $mensaje, 'clase' => get_class($analizador), 'pedidos' => $this->pedidos_a_deepseek];
    }

    /**
     * El mensaje al usuario que corresponde a cada falla (los cinco textos existentes de los analizadores).
     *
     * @param  string  $clase
     * @param  string  $falla
     * @return string
     */
    protected function mensaje_esperado_de_importacion(string $clase, string $falla): string
    {
        switch ($falla) {
            case 'timeout':
                return constant($clase . '::MENSAJE_IA_SIN_RESPUESTA');

            case 'vacio':
            case 'json_invalido':
                return constant($clase . '::MENSAJE_IA_RESPUESTA_ILEGIBLE');

            default:
                /* 429, 500/503 y reintentos agotados son "el proveedor saturado". */
                return constant($clase . '::MENSAJE_IA_NO_DISPONIBLE');
        }
    }

    /**
     * Afirma el estado de error de un analizador: el mensaje de siempre y a lo sumo dos pedidos (Pro + Flash).
     *
     * @param  string  $falla
     * @param  array   $resultado
     * @return void
     */
    protected function verificar_importacion(string $falla, array $resultado): void
    {
        $this->assertNotNull($resultado['mensaje'], 'Con DeepSeek fallando (' . $falla . ') el análisis tiene que terminar en error.');
        $this->assertSame($this->mensaje_esperado_de_importacion($resultado['clase'], $falla), $resultado['mensaje']);
        $this->assertLessThanOrEqual(2, $resultado['pedidos'], 'Un pedido a Pro y, a lo sumo, uno de respaldo a Flash.');
        $this->assertGreaterThanOrEqual(1, $resultado['pedidos'], 'El análisis tuvo que intentar con DeepSeek.');
    }

    protected function ejecutar_flujo_excel_articulos(string $falla): array
    {
        return $this->analizar_un_excel(new AiExcelAnalyzer($this->dueno->id));
    }

    protected function verificar_flujo_excel_articulos(string $falla, array $resultado): void
    {
        $this->verificar_importacion($falla, $resultado);
    }

    protected function ejecutar_flujo_excel_clientes(string $falla): array
    {
        return $this->analizar_un_excel(new AiClientAnalyzer($this->dueno->id));
    }

    protected function verificar_flujo_excel_clientes(string $falla, array $resultado): void
    {
        $this->verificar_importacion($falla, $resultado);
    }

    protected function ejecutar_flujo_excel_proveedores(string $falla): array
    {
        return $this->analizar_un_excel(new AiProviderAnalyzer($this->dueno->id));
    }

    protected function verificar_flujo_excel_proveedores(string $falla, array $resultado): void
    {
        $this->verificar_importacion($falla, $resultado);
    }

    /* =====================================================================
     * Validación de imágenes de artículos (E15)
     * ================================================================== */

    /**
     * Valida una imagen contra un artículo. La validación es FAIL-OPEN: si la IA no sirve, devuelve
     * "no evaluada" y el sistema sigue (asigna igual para revisar a mano).
     *
     * @param  string  $falla
     * @return array
     */
    protected function ejecutar_flujo_validacion_imagenes(string $falla): array
    {
        config(['services.article_image_validation.enabled' => true]);

        $articulo = Article::create(['name' => 'Taladro percutor 13 mm', 'user_id' => $this->dueno->id]);

        $veredicto = (new ArticleImageValidationService())->validate($this->png_binario(), $articulo, $this->dueno->id);

        return ['veredicto' => $veredicto, 'pedidos' => $this->pedidos_a_deepseek];
    }

    protected function verificar_flujo_validacion_imagenes(string $falla, array $resultado): void
    {
        $this->assertFalse($resultado['veredicto']['evaluated'], 'Con DeepSeek fallando (' . $falla . ') la imagen queda sin evaluar (fail-open).');
        $this->assertTrue($resultado['veredicto']['accepted'], 'Fail-open: se asigna igual para revisar a mano.');
        $this->assertGreaterThanOrEqual(1, $resultado['pedidos'], 'La validación tuvo que intentar con DeepSeek.');
    }

    /* =====================================================================
     * Asistente del dueño (E17 + E12/E13)
     * ================================================================== */

    /**
     * Un turno del asistente: conversación con un mensaje del dueño y la respuesta pendiente.
     *
     * @return array{0: \App\Models\AiConversation, 1: \App\Models\AiMessage}
     */
    protected function turno_del_asistente(): array
    {
        Event::fake([\App\Events\ChatIaMensajeActualizado::class]);

        $extension = ExtencionEmpresa::where('slug', 'agentes_ia')->first();

        if (! $extension) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'Agentes de IA']);
        }

        $this->dueno->extencions()->attach($extension->id);
        $this->dueno->load('extencions');

        $conversation = AiConversation::create([
            'user_id'      => $this->dueno->id,
            'auth_user_id' => $this->dueno->id,
            'origen'       => 'usuario',
        ]);

        AiMessage::create([
            'ai_conversation_id' => $conversation->id,
            'rol'                => 'user',
            'contenido'          => 'Anotame una tarea para mañana',
            'estado'             => 'listo',
        ]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * @param  string  $falla
     * @return array
     */
    protected function ejecutar_flujo_asistente(string $falla): array
    {
        [$conversation, $assistant] = $this->turno_del_asistente();

        $texto     = null;
        $excepcion = null;

        try {
            $texto = (new AsistenteIaService())->responder($conversation, $assistant);
        } catch (ConnectionException $e) {
            $excepcion = $e;
        } catch (AsistenteIaException $e) {
            $excepcion = $e;
        }

        return ['texto' => $texto, 'excepcion' => $excepcion, 'pedidos' => $this->pedidos_a_deepseek];
    }

    protected function verificar_flujo_asistente(string $falla, array $resultado): void
    {
        $this->assertGreaterThanOrEqual(1, $resultado['pedidos'], 'El asistente tuvo que intentar con DeepSeek.');

        if (in_array($falla, ['timeout', 'http_429', 'http_5xx', 'reintentos_agotados'], true)) {
            $this->assertNotNull($resultado['excepcion'], 'Con DeepSeek caído (' . $falla . ') el turno termina en su error existente.');
        }

        /* Como mucho: un pedido y uno del respaldo por vuelta (nunca un tercero ni otro proveedor). */
        $this->assertLessThanOrEqual(4, $resultado['pedidos']);
    }

    /* =====================================================================
     * Bot de WhatsApp a clientes (E14)
     * ================================================================== */

    /**
     * @param  string  $falla
     * @return array
     */
    protected function ejecutar_flujo_whatsapp(string $falla): array
    {
        config(['broadcasting.default' => 'null']);

        $config = WhatsappBotConfig::create([
            'user_id'         => $this->dueno->id,
            'kapso_api_key'   => 'kapso-u1',
            'phone_number_id' => '5491100000011',
            'webhook_secret'  => 'secreto-u1',
            'is_active'       => true,
        ]);

        $chat = WhatsappChat::create([
            'user_id'         => $this->dueno->id,
            'phone'           => '5493416001111',
            'ai_enabled'      => true,
            'unread_count'    => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);

        WhatsappChatMessage::create([
            'whatsapp_chat_id' => $chat->id,
            'direction'        => 'in',
            'source'           => 'cliente',
            'body'             => '¿Tenés tornillos de 3 pulgadas?',
        ]);

        $respuesta = (new WhatsappBotAiService())->generate_response_with_photo($chat, $config->fresh());

        return ['respuesta' => $respuesta, 'pedidos' => $this->pedidos_a_deepseek];
    }

    protected function verificar_flujo_whatsapp(string $falla, array $resultado): void
    {
        $this->assertGreaterThanOrEqual(1, $resultado['pedidos'], 'El bot tuvo que intentar con DeepSeek.');

        if ($falla !== 'json_invalido') {
            $this->assertSame('', $resultado['respuesta']['body'], 'Con DeepSeek fallando (' . $falla . ') el bot no inventa una respuesta.');
            $this->assertNotSame('', (string) $resultado['respuesta']['motivo'], 'El bot dice por qué no contestó.');
        }

        $this->assertLessThanOrEqual(2, $resultado['pedidos'], 'Un pedido y, a lo sumo, uno de respaldo.');
    }
}
