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
use App\Http\Controllers\Helpers\ColorContrastHelper;
use App\Http\Controllers\Helpers\DimensionSearchRunHelper;
use App\Http\Controllers\Helpers\ImageAssignmentRunHelper;
use App\Http\Controllers\Helpers\import\excel\OpenSpoutCompatible;
use App\Models\User;
use App\Services\ActividadDeClientes\ResumenIaActividadService;
use App\Services\ArticleDescriptionAiService;
use App\Services\ArticleImageValidationService;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\Importacion\CatalogoPdf;
use App\Services\LogoPaletteAiService;
use App\Services\OfertasClientes\ResumenIaOfertasService;
use App\Services\PurchaseSuggestion\ResumenIaComprasService;
use App\Services\StockSuggestion\ResumenIaService;
use App\Services\BusquedaPorCodigoDeBarrasService;
use App\Services\EscaneoFacturaCompraService;
use App\Services\ProductFacts\ArticleWebFactsService;
use App\Services\ProductFacts\Gtin;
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
     * Los flujos de U2: los cuatro resúmenes, las descripciones, las paletas, el catálogo PDF y los motivos «sin
     * clave» de las corridas de imágenes y de medidas (ampliación autorizada).
     *
     * @return array<string, array>
     */
    public function proveedor_de_flujos_u2(): array
    {
        return $this->filas_de([
            'resumen_stock', 'resumen_compras', 'resumen_ofertas', 'resumen_actividad', 'resumen_ofertas_con_prosa',
            'descripcion_fiel', 'descripcion_con_rasgo_inventado', 'descripcion_con_numero_inventado', 'descripcion_prompt_sin_datos_ajenos',
            'paletas_validas', 'paletas_con_color_invalido', 'paletas_con_prosa',
            'catalogo_pdf_con_texto', 'catalogo_pdf_escaneado',
            'sin_clave_de_deepseek_en_los_flujos_de_texto', 'motivos_sin_clave_de_las_corridas',
        ]);
    }

    /**
     * Los flujos de U3: el escaneo de una factura ficticia (lectura que cierra y relectura de revisión), la ficha por
     * código de barras (búsqueda web, sin confirmar y extracción con fuentes) y los hechos web de un artículo.
     *
     * @return array<string, array>
     */
    public function proveedor_de_flujos_u3(): array
    {
        return $this->filas_de([
            'escaneo_factura', 'escaneo_factura_relectura',
            'codigo_de_barras_ficha', 'codigo_de_barras_sin_confirmar', 'ficha_producto_con_fuentes',
            'hechos_web_con_fuentes', 'hechos_web_con_cita_inventada',
        ]);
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

    /* =====================================================================
     * U2 — ayudas
     * ================================================================== */

    /**
     * Afirma lo común de un pedido de U2 a DeepSeek: la URL del endpoint compatible, el modelo, el razonamiento
     * apagado (salvo que se pida lo contrario) y la clave por Bearer, sin ningún header de Anthropic.
     *
     * @param  int     $indice  Qué pedido (0 = el primero).
     * @param  string  $modelo
     * @param  string  $thinking
     * @return void
     */
    protected function afirmar_pedido_de_u2(int $indice, string $modelo = 'deepseek-flash', string $thinking = 'disabled'): void
    {
        $this->assertSame(self::URL_DEEPSEEK, $this->pedidos_detalle[$indice]['url']);
        $this->assertSame($modelo, $this->payloads_a_deepseek[$indice]['model']);
        $this->assertSame($thinking, $this->payloads_a_deepseek[$indice]['thinking']['type']);

        $headers = array_change_key_case($this->pedidos_detalle[$indice]['headers'], CASE_LOWER);

        $this->assertSame(['Bearer sk-deepseek-de-prueba'], $headers['authorization']);
        $this->assertArrayNotHasKey('x-api-key', $headers);
        $this->assertArrayNotHasKey('anthropic-version', $headers);
    }

    /**
     * Responde con una fixture, siempre, a todo pedido a DeepSeek.
     *
     * @param  string  $archivo
     * @return void
     */
    protected function fingir_con_fixture(string $archivo): void
    {
        $this->fingir_deepseek(function () use ($archivo) {
            return Http::response($this->fixture($archivo), 200);
        });
    }

    /* =====================================================================
     * U2 — los cuatro resúmenes de IA (E8-E11)
     * ================================================================== */

    /**
     * Pide el resumen con el servicio y verifica la forma: texto pelado, un pedido a Flash con el techo de tokens
     * del servicio y el gasto registrado con `proveedor = deepseek` y el proceso propio.
     *
     * @param  object  $servicio
     * @param  string  $proceso
     * @return void
     */
    protected function verificar_un_resumen_de_calidad($servicio, string $proceso): void
    {
        $this->fingir_con_fixture('resumen_texto_flash.json');

        $texto = $servicio->pedir_resumen('Resumí los datos ficticios.', $this->dueno->id, 7);

        $this->assertStringStartsWith('Conviene mover primero', $texto);
        $this->assertSame(trim($texto), $texto, 'El texto sale sin espacios alrededor.');
        $this->assertLessThanOrEqual(6, preg_match_all('/[.!?](\s|$)/u', $texto), 'Hasta 6 oraciones.');
        $this->assertSame(0, preg_match('/^\s*[-*#]/m', $texto), 'Sin listas ni markdown.');

        $this->assertSame(1, $this->pedidos_a_deepseek);
        $this->afirmar_pedido_de_u2(0);
        $this->assertSame(get_class($servicio)::MAX_TOKENS, $this->payloads_a_deepseek[0]['max_tokens'], 'El techo de tokens del servicio no cambia.');
        $this->assertSame('user', $this->payloads_a_deepseek[0]['messages'][0]['role']);

        $fila = AiTokenUsage::where('user_id', $this->dueno->id)->where('proceso', $proceso)->first();

        $this->assertNotNull($fila, 'Falta el consumo registrado del proceso ' . $proceso);
        $this->assertSame('deepseek', $fila->proveedor);
        $this->assertSame('deepseek-flash', $fila->modelo);
        $this->assertSame(800, (int) $fila->input_tokens);
        $this->assertSame(120, (int) $fila->output_tokens);
    }

    protected function calidad_resumen_stock(): void
    {
        $this->verificar_un_resumen_de_calidad(new ResumenIaService(), 'resumen_sugerencia_stock');
    }

    protected function calidad_resumen_compras(): void
    {
        $this->verificar_un_resumen_de_calidad(new ResumenIaComprasService(), 'resumen_sugerencia_compra');
    }

    protected function calidad_resumen_ofertas(): void
    {
        $this->verificar_un_resumen_de_calidad(new ResumenIaOfertasService(), 'sugerencia_oferta');
    }

    protected function calidad_resumen_actividad(): void
    {
        $this->verificar_un_resumen_de_calidad(new ResumenIaActividadService(), 'actividad_cliente');
    }

    /**
     * Ofertas: aunque el prompt pide «solo JSON», Flash a veces escribe prosa antes. El recorte tiene que leer el
     * objeto igual (si no, la corrida quedaría sin resumen con una respuesta buena).
     *
     * @return void
     */
    protected function calidad_resumen_ofertas_con_prosa(): void
    {
        $this->fingir_con_fixture('resumen_ofertas_con_prosa_flash.json');

        $servicio  = new ResumenIaOfertasService();
        $texto     = $servicio->pedir_resumen('Armá las ofertas.', $this->dueno->id, 7);
        $decodifica = $servicio->decodificar_respuesta($texto);

        $this->assertNotNull($decodifica, 'La prosa antes del JSON no puede tirar la respuesta.');
        $this->assertStringContainsString('Armé 2 ofertas', $decodifica['resumen']);
        $this->assertCount(2, $decodifica['lineas']);
        $this->assertSame(101, $decodifica['lineas'][0]['id']);
        $this->assertSame(12, $decodifica['lineas'][0]['porcentaje']);

        /* Y una respuesta sin forma de resumen sigue siendo null (el job deja los deterministas). */
        $this->assertNull($servicio->decodificar_respuesta('No pude armar nada.'));
    }

    /* =====================================================================
     * U2 — descripciones de artículos (E1): sin inventar características
     * ================================================================== */

    /**
     * La evidencia ficticia: el artículo y la búsqueda hablan de «Taladro percutor 13 mm 650 W».
     *
     * @return array
     */
    protected function evidencia_ficticia_del_taladro(): array
    {
        return [
            'found'          => true,
            'source'         => 'google',
            'query'          => 'taladro percutor 13 mm 650 w',
            'max_confidence' => 'high',
            'structured'     => [],
            'evidence'       => [[
                'title'   => 'Taladro percutor 13 mm 650 W',
                'snippet' => 'Taladro percutor con mandril de 13 mm y 650 W de potencia.',
                'url'     => 'https://ejemplo.test/taladro',
            ]],
        ];
    }

    /**
     * Genera la descripción con la fixture dada y devuelve [resultado, artículo].
     *
     * @param  string  $fixture
     * @return array
     */
    protected function generar_descripcion_con(string $fixture): array
    {
        $this->fingir_con_fixture($fixture);

        $articulo = Article::create(['name' => 'Taladro percutor 13 mm 650 W', 'user_id' => $this->dueno->id]);

        $resultado = (new ArticleDescriptionAiService())->generate($articulo, $this->evidencia_ficticia_del_taladro());

        return [$resultado, $articulo];
    }

    protected function calidad_descripcion_fiel(): void
    {
        [$resultado, $articulo] = $this->generar_descripcion_con('descripcion_fiel_flash.json');

        $this->assertTrue($resultado['found'], 'Una respuesta fiel a la evidencia se guarda: ' . (string) $resultado['reason']);
        $this->assertCount(2, $resultado['sections']);
        $this->assertSame('Descripcion del producto', $resultado['sections'][0]['title']);
        $this->assertStringContainsString('13 mm', $resultado['sections'][0]['content']);
        $this->assertStringContainsString('650 W', $resultado['sections'][0]['content']);
        $this->assertSame('high', $resultado['confidence']);
        $this->assertSame('https://ejemplo.test/taladro', $resultado['sources'][0]['url']);

        $this->assertSame(1, $this->pedidos_a_deepseek);
        $this->afirmar_pedido_de_u2(0);
        $this->assertSame(1500, $this->payloads_a_deepseek[0]['max_tokens']);

        $fila = AiTokenUsage::where('user_id', $this->dueno->id)->where('proceso', 'descripcion_articulo')->first();

        $this->assertNotNull($fila);
        $this->assertSame('deepseek', $fila->proveedor);
        $this->assertSame((int) $articulo->id, (int) $fila->referencia_id);
    }

    /**
     * La IA agrega «inalámbrico» y «a batería», que la evidencia no dice: se descarta TODA la descripción (violar la
     * regla es peor que no generar nada) y la guarda lo deja dicho. El gasto igual se registra: la llamada se hizo.
     *
     * @return void
     */
    protected function calidad_descripcion_con_rasgo_inventado(): void
    {
        [$resultado] = $this->generar_descripcion_con('descripcion_con_rasgo_inventado_flash.json');

        $this->assertFalse($resultado['found'], 'La descripción con un rasgo inventado no se guarda.');
        $this->assertSame([], $resultado['sections']);
        $this->assertStringContainsString('no estan en la evidencia', (string) $resultado['reason']);
        $this->assertStringContainsString('inalambrico', mb_strtolower(strtr((string) $resultado['reason'], ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u'])));

        $this->assertSame(1, AiTokenUsage::where('user_id', $this->dueno->id)->where('proceso', 'descripcion_articulo')->count());
    }

    /**
     * La IA agrega «3000 rpm» y «3 m», cifras que la evidencia no trae: tampoco se guarda.
     *
     * @return void
     */
    protected function calidad_descripcion_con_numero_inventado(): void
    {
        [$resultado] = $this->generar_descripcion_con('descripcion_con_numero_inventado_flash.json');

        $this->assertFalse($resultado['found'], 'La descripción con una cifra inventada no se guarda.');
        $this->assertStringContainsString('3000 rpm', (string) $resultado['reason']);
    }

    /**
     * El pedido a DeepSeek sólo lleva lo que está en el artículo y en la evidencia, más las reglas absolutas:
     * ni marca ni descripción interna que el artículo no tiene.
     *
     * @return void
     */
    protected function calidad_descripcion_prompt_sin_datos_ajenos(): void
    {
        $this->generar_descripcion_con('descripcion_fiel_flash.json');

        $payload = $this->payloads_a_deepseek[0];

        $this->assertStringContainsString('REGLAS ABSOLUTAS', $payload['system']);
        $this->assertStringContainsString('Prohibido inventar especificaciones tecnicas', $payload['system']);

        $usuario = $payload['messages'][0]['content'];

        $this->assertStringContainsString('- Nombre: Taladro percutor 13 mm 650 W', $usuario);
        $this->assertStringContainsString('Taladro percutor con mandril de 13 mm y 650 W de potencia.', $usuario);
        $this->assertStringNotContainsString('Marca cargada en el sistema', $usuario, 'El artículo ficticio no tiene marca: no se manda una.');
        $this->assertStringNotContainsString('Descripcion interna cargada', $usuario, 'El artículo ficticio no tiene descripción interna.');
    }

    /* =====================================================================
     * U2 — paletas de colores de un logo (E2)
     * ================================================================== */

    /**
     * Genera las paletas con la fixture dada, de un logo real en disco, y devuelve el resultado.
     *
     * @param  string  $fixture
     * @return array
     */
    protected function generar_paletas_con(string $fixture): array
    {
        $this->fingir_con_fixture($fixture);

        $ruta = storage_path('app/logo-u2-calidad-' . uniqid() . '.png');
        file_put_contents($ruta, $this->png_binario());

        $this->beforeApplicationDestroyed(function () use ($ruta) {
            @unlink($ruta);
        });

        User::where('id', $this->dueno->id)->update(['image_url' => $ruta]);

        return (new LogoPaletteAiService())->generate($this->dueno->id);
    }

    /**
     * Cada paleta que sale es consumible por el que ya la lee: ids, nombre, los cinco colores `#RRGGBB`, el texto
     * legible sobre el primario (contraste mínimo 4,5) y la bandera del fondo oscuro.
     *
     * @param  array  $paleta
     * @return void
     */
    protected function afirmar_paleta_consumible(array $paleta): void
    {
        foreach (['id', 'nombre', 'descripcion', 'primary_color', 'secondary_color', 'text_color', 'hover_text_color', 'background_color', 'background_is_dark', 'warnings'] as $clave) {
            $this->assertArrayHasKey($clave, $paleta, 'Falta la clave ' . $clave . ' de la paleta.');
        }

        foreach (['primary_color', 'secondary_color', 'text_color', 'hover_text_color', 'background_color'] as $color) {
            $this->assertSame(1, preg_match('/^#[0-9A-F]{6}$/', $paleta[$color]), $color . ' no es un #RRGGBB válido: ' . $paleta[$color]);
        }

        $this->assertGreaterThanOrEqual(4.5, ColorContrastHelper::contrast_ratio($paleta['text_color'], $paleta['primary_color']));
        $this->assertGreaterThanOrEqual(4.5, ColorContrastHelper::contrast_ratio($paleta['hover_text_color'], $paleta['primary_color']));
        $this->assertIsBool($paleta['background_is_dark']);
        $this->assertIsArray($paleta['warnings']);
    }

    protected function calidad_paletas_validas(): void
    {
        $resultado = $this->generar_paletas_con('paletas_validas_flash.json');

        $this->assertTrue($resultado['ok'], (string) $resultado['message']);
        $this->assertCount(3, $resultado['palettes'], 'La cantidad esperada es de tres paletas.');
        $this->assertSame(['fiel', 'sobria', 'contraste'], array_column($resultado['palettes'], 'id'));
        $this->assertSame('empresa', $resultado['logo_source']);
        $this->assertFalse($resultado['logo_is_monochrome']);

        foreach ($resultado['palettes'] as $paleta) {
            $this->afirmar_paleta_consumible($paleta);
        }

        /* El logo viaja como bloque de imagen base64 PNG, a Flash (el único DeepSeek que ve imágenes). */
        $this->assertSame(1, $this->pedidos_a_deepseek);
        $this->afirmar_pedido_de_u2(0);

        $bloques = $this->payloads_a_deepseek[0]['messages'][0]['content'];

        $this->assertSame('image', $bloques[0]['type']);
        $this->assertSame('image/png', $bloques[0]['source']['media_type']);

        $fila = AiTokenUsage::where('user_id', $this->dueno->id)->where('proceso', 'paleta_logo')->first();

        $this->assertNotNull($fila);
        $this->assertSame('deepseek', $fila->proveedor);
        $this->assertSame('deepseek-flash', $fila->modelo);
    }

    protected function calidad_paletas_con_color_invalido(): void
    {
        $resultado = $this->generar_paletas_con('paletas_con_color_invalido_flash.json');

        $this->assertTrue($resultado['ok']);
        $this->assertSame(['fiel', 'contraste'], array_column($resultado['palettes'], 'id'), 'La paleta con #GGG000 se descarta entera.');

        foreach ($resultado['palettes'] as $paleta) {
            $this->afirmar_paleta_consumible($paleta);
        }
    }

    protected function calidad_paletas_con_prosa(): void
    {
        $resultado = $this->generar_paletas_con('paletas_con_prosa_flash.json');

        $this->assertTrue($resultado['ok'], 'La prosa antes del JSON no tira las paletas.');
        $this->assertCount(3, $resultado['palettes']);
    }

    /* =====================================================================
     * U2 — catálogo PDF de la prueba (E4): el PDF viaja como TEXTO
     * ================================================================== */

    /**
     * Un PDF de dos páginas con texto, o sin ninguna capa de texto (una página dibujada, como un escaneo).
     *
     * @param  bool  $con_texto
     * @return string  Ruta absoluta.
     */
    protected function pdf_ficticio(bool $con_texto): string
    {
        /*
         * TCPDF estampa «Powered by TCPDF (www.tcpdf.org)» como texto en la última página salvo que se apague su
         * enlace (propiedad protegida, sin setter): para armar un PDF SIN capa de texto, como un escaneo, se apaga
         * desde una subclase.
         */
        $pdf = new class extends \TCPDF {
            public function sin_enlace_de_tcpdf(): void
            {
                $this->tcpdflink = false;
            }
        };
        $pdf->sin_enlace_de_tcpdf();
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);

        $pdf->AddPage();
        $con_texto ? $pdf->Cell(0, 0, '00031 Tuerca para estante 120,50') : $pdf->Rect(20, 20, 100, 40, 'F');
        $pdf->AddPage();
        $con_texto ? $pdf->Cell(0, 0, 'Condiciones de venta') : $pdf->Rect(20, 20, 100, 40, 'F');

        $ruta = sys_get_temp_dir() . '/sin_anthropic_' . uniqid() . '.pdf';
        file_put_contents($ruta, $pdf->Output('catalogo.pdf', 'S'));

        $this->beforeApplicationDestroyed(function () use ($ruta) {
            @unlink($ruta);
            @unlink($ruta . '.xlsx');
        });

        return $ruta;
    }

    protected function calidad_catalogo_pdf_con_texto(): void
    {
        $this->fingir_con_fixture('catalogo_pdf_flash.json');

        $ruta  = $this->pdf_ficticio(true);
        $filas = (new CatalogoPdf())->convertir($ruta, $ruta . '.xlsx', $this->dueno->id);

        $this->assertSame(2, $filas);
        $this->assertSame(1, $this->pedidos_a_deepseek);
        $this->afirmar_pedido_de_u2(0);

        $payload = $this->payloads_a_deepseek[0];

        /* Incompatibilidad declarada: DeepSeek no acepta el PDF base64; se manda el texto extraído, página por página. */
        $this->assertArrayNotHasKey('output_config', $payload, 'DeepSeek ignora output_config: no se manda.');
        $this->assertIsString($payload['messages'][0]['content'], 'El contenido es texto: no hay bloque `document`.');
        $this->assertStringNotContainsString('application/pdf', json_encode($payload));
        $this->assertStringContainsString('00031 Tuerca para estante 120,50', $payload['messages'][0]['content']);
        $this->assertStringContainsString('Condiciones de venta', $payload['messages'][0]['content']);
        $this->assertSame(1, preg_match('/P[áa]gina 1\b.*P[áa]gina 2\b/su', $payload['messages'][0]['content']), 'Cada página va marcada por su número.');

        /* La planilla sale con las columnas y las filas de la fixture. */
        $lector = OpenSpoutCompatible::createXLSXReader();
        $lector->open($ruta . '.xlsx');
        $celdas = [];

        try {
            foreach ($lector->getSheetIterator() as $hoja) {
                foreach ($hoja->getRowIterator() as $fila) {
                    $celdas[] = array_map(function ($celda) {
                        return $celda->getValue();
                    }, $fila->getCells());
                }
            }
        } finally {
            $lector->close();
        }

        $this->assertSame(['codigo_de_proveedor', 'nombre', 'precio'], $celdas[0]);
        $this->assertSame(['00031', 'Tuerca para estante', '120,50'], $celdas[1], 'Los ceros iniciales y los decimales quedan literales.');

        $fila = AiTokenUsage::where('user_id', $this->dueno->id)->where('proceso', 'import_pdf_articulos')->first();

        $this->assertNotNull($fila);
        $this->assertSame('deepseek', $fila->proveedor);
        $this->assertSame('deepseek-flash', $fila->modelo);
    }

    /**
     * Un PDF sin capa de texto (escaneado) no se puede leer sin visión de documentos: error claro y CERO pedidos.
     *
     * @return void
     */
    protected function calidad_catalogo_pdf_escaneado(): void
    {
        $this->fingir_con_fixture('catalogo_pdf_flash.json');

        $ruta    = $this->pdf_ficticio(false);
        $mensaje = null;

        try {
            (new CatalogoPdf())->convertir($ruta, $ruta . '.xlsx', $this->dueno->id);
        } catch (\RuntimeException $e) {
            $mensaje = $e->getMessage();
        }

        $this->assertSame(
            'Este PDF es una imagen escaneada y no se puede leer automáticamente. Mandalo en Excel o pedile a soporte que lo cargue.',
            $mensaje
        );
        $this->assertSame(0, $this->pedidos_a_deepseek, 'Sin texto no se gasta un pedido.');
        $this->assertFileDoesNotExist($ruta . '.xlsx');
    }

    /* =====================================================================
     * U2 — sin clave de DeepSeek: cada flujo usa su camino «sin configurar» y no sale ningún pedido
     * ================================================================== */

    protected function calidad_sin_clave_de_deepseek_en_los_flujos_de_texto(): void
    {
        /* La instalación quedó con la clave VIEJA de Anthropic y sin la de DeepSeek: no hay otro proveedor al que caer. */
        config(['services.deepseek.api_key' => null, 'services.anthropic.api_key' => 'sk-ant-de-prueba-vieja']);

        $this->fingir_deepseek(function () {
            return Http::response($this->respuesta_de_texto('no tendría que llegar'), 200);
        });

        foreach ([new ResumenIaService(), new ResumenIaComprasService(), new ResumenIaOfertasService(), new ResumenIaActividadService()] as $servicio) {
            $this->assertFalse($servicio->hay_credenciales(), get_class($servicio) . ' no puede darse por configurado sin DeepSeek.');

            try {
                $servicio->pedir_resumen('x', $this->dueno->id, 1);
                $this->fail(get_class($servicio) . ' tenía que fallar sin la clave de DeepSeek.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('DEEPSEEK_API_KEY', $e->getMessage());
                $this->assertStringNotContainsString('ANTHROPIC', $e->getMessage());
            }
        }

        /* Descripciones: error de configuración que nombra la clave de DeepSeek. */
        $articulo = Article::create(['name' => 'Taladro percutor 13 mm 650 W', 'user_id' => $this->dueno->id]);

        try {
            (new ArticleDescriptionAiService())->generate($articulo, $this->evidencia_ficticia_del_taladro());
            $this->fail('Las descripciones tenían que fallar sin la clave de DeepSeek.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('DEEPSEEK_API_KEY', $e->getMessage());
        }

        /* Paletas: mensaje al usuario, sin pedido. */
        $ruta = storage_path('app/logo-u2-sinclave-' . uniqid() . '.png');
        file_put_contents($ruta, $this->png_binario());
        $this->beforeApplicationDestroyed(function () use ($ruta) {
            @unlink($ruta);
        });
        User::where('id', $this->dueno->id)->update(['image_url' => $ruta]);

        $paletas = (new LogoPaletteAiService())->generate($this->dueno->id);

        $this->assertFalse($paletas['ok']);
        $this->assertStringContainsString('no esta disponible', $paletas['message']);

        /* Catálogo PDF: el mensaje de «no disponible por el momento». */
        $pdf = $this->pdf_ficticio(true);

        try {
            (new CatalogoPdf())->convertir($pdf, $pdf . '.xlsx', $this->dueno->id);
            $this->fail('El catálogo PDF tenía que fallar sin la clave de DeepSeek.');
        } catch (\RuntimeException $e) {
            $this->assertSame('La lectura de PDF no está disponible por el momento. Podés seguir importando en Excel.', $e->getMessage());
        }

        $this->assertSame(0, $this->pedidos_a_deepseek);
        $this->assertSame([], $this->hosts_vistos, 'Ningún pedido a ningún host.');
    }

    /**
     * Los motivos visibles de las corridas de imágenes y de medidas, sin clave de DeepSeek, nombran la clave de
     * DeepSeek (la única que sirve) y no la de Anthropic.
     *
     * @return void
     */
    protected function calidad_motivos_sin_clave_de_las_corridas(): void
    {
        config([
            'services.deepseek.api_key'                  => null,
            'services.anthropic.api_key'                 => 'sk-ant-de-prueba-vieja',
            'services.article_image_validation.enabled'  => true,
        ]);

        $this->fingir_deepseek(function () {
            return Http::response($this->respuesta_de_texto('no tendría que llegar'), 200);
        });

        $imagenes = ImageAssignmentRunHelper::ia_disponible($this->dueno_fresco());
        $medidas  = DimensionSearchRunHelper::ia_disponible($this->dueno_fresco());

        foreach ([$imagenes, $medidas] as $disponibilidad) {
            $this->assertFalse($disponibilidad['configurada']);
            $this->assertStringContainsString('DEEPSEEK_API_KEY', $disponibilidad['motivo']);
            $this->assertStringNotContainsString('ANTHROPIC', $disponibilidad['motivo']);
            $this->assertStringNotContainsString('Anthropic', $disponibilidad['motivo']);
        }

        $this->assertStringStartsWith('Falta la clave de la IA (DEEPSEEK_API_KEY)', $imagenes['motivo']);
        $this->assertSame(0, $this->pedidos_a_deepseek);
    }

    /* =====================================================================
     * U3 — escaneo de una factura ficticia (E5)
     * ================================================================== */

    /**
     * La cuenta de un renglón: cantidad × costo × (1 − descuento %) tiene que dar el total impreso del renglón.
     *
     * @param  array  $renglon
     * @return void
     */
    protected function afirmar_que_el_renglon_cierra(array $renglon): void
    {
        $descuento = $renglon['descuento_porcentaje'] === null ? 0 : $renglon['descuento_porcentaje'];

        $this->assertEqualsWithDelta(
            $renglon['cantidad'] * $renglon['costo_unitario'] * (1 - $descuento / 100),
            $renglon['total_linea'],
            0.01,
            'El renglón ' . $renglon['codigo_proveedor'] . ' no cierra: cantidad × costo × (1 − descuento) ≠ total.'
        );
    }

    /**
     * Los tipos y el cierre de totales de una factura leída: renglones numéricos, suma de renglones = neto,
     * neto + IVA = total, y el número de comprobante armado con punto de venta y número.
     *
     * @param  array  $lectura  Lo que devuelve escanear().
     * @return void
     */
    protected function afirmar_factura_ficticia_bien_leida(array $lectura): void
    {
        $this->assertSame(EscaneoFacturaCompraService::VERSION_CONTRATO, $lectura['version']);
        $this->assertSame(1, $lectura['paginas_procesadas']);
        $this->assertCount(3, $lectura['articulos'], 'La factura ficticia tiene tres renglones.');

        $suma = 0;

        foreach ($lectura['articulos'] as $renglon) {
            foreach (['cantidad', 'costo_unitario', 'total_linea'] as $campo) {
                $this->assertIsNumeric($renglon[$campo], $campo . ' tiene que ser un número.');
            }

            $this->assertIsString($renglon['nombre']);
            $this->assertIsString($renglon['codigo_proveedor']);
            $this->assertGreaterThan(0, $renglon['cantidad']);
            $this->assertGreaterThan(0, $renglon['costo_unitario']);
            $this->afirmar_que_el_renglon_cierra($renglon);

            $suma += $renglon['total_linea'];
        }

        $factura = $lectura['factura'];

        $this->assertEqualsWithDelta($suma, $factura['neto_gravado'], 0.01, 'La suma de los renglones es el neto gravado.');
        $this->assertEqualsWithDelta($factura['neto_gravado'] + $factura['total_iva'], $factura['total'], 0.01, 'Neto + IVA = total.');
        $this->assertSame('0005-00001234', $factura['code']);
        $this->assertSame('A', $factura['tipo_comprobante']);
        $this->assertCount(1, $factura['ivas']);
        $this->assertEquals(21, $factura['ivas'][0]['porcentaje']);
    }

    protected function calidad_escaneo_factura(): void
    {
        $this->fingir_deepseek(function () {
            return Http::response($this->fixture('escaneo_factura_flash.json'), 200);
        });

        $scan    = $this->escaneo_con_foto();
        $lectura = (new EscaneoFacturaCompraService())->escanear($scan);

        $this->afirmar_factura_ficticia_bien_leida($lectura);

        /* La lectura cierra: UN pedido, sin relectura. */
        $this->assertSame(1, $this->pedidos_a_deepseek);
        $this->assertFalse($lectura['lectura']['revisada']);
        $this->assertSame('deepseek-flash', $lectura['lectura']['modelo']);
        $this->assertSame(2400, $lectura['tokens']['input']);

        $payload = $this->payloads_a_deepseek[0];

        $this->assertSame('deepseek-flash', $payload['model'], 'La foto se lee con Flash, el único DeepSeek con visión.');
        $this->assertSame('disabled', $payload['thinking']['type']);
        $this->assertArrayNotHasKey('fallbacks', $payload, 'El fallback de servidor era de Anthropic: no existe.');
        $this->assertArrayNotHasKey('tools', $payload);

        $headers = array_change_key_case($this->pedidos_detalle[0]['headers'], CASE_LOWER);

        $this->assertSame(['Bearer sk-deepseek-de-prueba'], $headers['authorization']);
        $this->assertArrayNotHasKey('anthropic-beta', $headers);
        $this->assertArrayNotHasKey('x-api-key', $headers);

        $tipos = [];

        foreach ($payload['messages'][0]['content'] as $bloque) {
            $tipos[] = $bloque['type'];
        }

        $this->assertContains('image', $tipos, 'La foto viaja como bloque de imagen.');

        $fila = AiTokenUsage::where('user_id', $this->dueno->id)->where('proceso', 'escaneo_factura_compra')->first();

        $this->assertNotNull($fila);
        $this->assertSame('deepseek', $fila->proveedor);
        $this->assertSame('deepseek-flash', $fila->modelo);
        $this->assertEquals($scan->id, $fila->referencia_id);
    }

    protected function calidad_escaneo_factura_relectura(): void
    {
        /* La primera lectura no cierra (el renglón 2 sin el descuento): relee Flash con el razonamiento prendido. */
        $this->fingir_deepseek(function ($numero) {
            return Http::response($this->fixture($numero === 1 ? 'escaneo_factura_mal_leida_flash.json' : 'escaneo_factura_flash.json'), 200);
        });

        $lectura = (new EscaneoFacturaCompraService())->escanear($this->escaneo_con_foto());

        $this->assertSame(2, $this->pedidos_a_deepseek);
        $this->assertTrue($lectura['lectura']['revisada']);
        $this->assertNotNull($lectura['lectura']['motivo_revision']);
        $this->assertNull($lectura['lectura']['sigue_sin_cerrar'], 'La revisión cierra.');
        $this->afirmar_factura_ficticia_bien_leida($lectura);

        $this->assertSame('disabled', $this->payloads_a_deepseek[0]['thinking']['type']);
        $this->assertSame('enabled', $this->payloads_a_deepseek[1]['thinking']['type'], 'La relectura razona.');
        $this->assertSame('deepseek-flash', $this->payloads_a_deepseek[1]['model'], 'Pro no ve imágenes: la relectura de una foto es de Flash.');
        $this->assertArrayNotHasKey('fallbacks', $this->payloads_a_deepseek[1]);

        $filas = AiTokenUsage::where('user_id', $this->dueno->id)->where('proceso', 'escaneo_factura_compra')->get();

        $this->assertCount(2, $filas, 'Las dos lecturas se pagan y se registran.');

        foreach ($filas as $fila) {
            $this->assertSame('deepseek', $fila->proveedor);
        }

        $this->assertSame(4800, $lectura['tokens']['input'], 'El escaneo informa lo que costaron las dos lecturas.');
    }

    /* =====================================================================
     * U3 — ficha por código de barras con búsqueda web de DeepSeek (E6)
     * ================================================================== */

    protected function calidad_codigo_de_barras_ficha(): void
    {
        $this->fingir_con_fixture('busqueda_web_flash.json');

        $servicio = new BusquedaPorCodigoDeBarrasService($this->dueno);
        $web      = $servicio->buscar_en_la_web('7799999000018');

        $this->assertNotNull($web);
        $this->assertSame('Cinta Métrica Ferrolux 5 m x 19 mm', $web['nombre']);
        $this->assertSame('Ferrolux', $web['marca']);
        $this->assertSame(['https://tienda.example/cinta-ferrolux-5m'], $web['fuentes']);
        $this->assertSame(['https://tienda.example/cinta-ferrolux-5m', 'https://otra.example/ferrolux-5m'], $web['resultados'], 'Los resultados salen de los bloques web_search_tool_result.');
        $this->assertSame(1, $web['busquedas'], 'Las búsquedas se cuentan por bloques server_tool_use, sin depender de usage.');
        $this->assertSame(1450, $web['usage']['input_tokens']);
        $this->assertSame('deepseek-flash', $web['modelo']);
        $this->assertNull($servicio->motivo_de_falla());

        /* La descripción no trae ninguna palabra que las fuentes no digan: no inventa características. */
        $respuesta = $this->fixture('busqueda_web_flash.json');
        $snippets  = '';

        foreach ($respuesta['content'] as $bloque) {
            if ($bloque['type'] === 'web_search_tool_result') {
                foreach ($bloque['content'] as $resultado) {
                    $snippets .= ' ' . $resultado['snippet'] . ' ' . $resultado['title'];
                }
            }
        }

        $palabras_de_las_fuentes = array_unique(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($snippets), -1, PREG_SPLIT_NO_EMPTY));

        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $web['descripcion']), -1, PREG_SPLIT_NO_EMPTY) as $palabra) {
            $this->assertContains($palabra, $palabras_de_las_fuentes, 'La descripción dice «' . $palabra . '» y las fuentes no.');
        }

        /* El pedido: Flash, sin razonar, con la herramienta de DeepSeek declarada tal cual la publica su doc. */
        $declaracion = $this->fixture('busqueda_web_declaracion_deepseek.json');
        $payload     = $this->payloads_a_deepseek[0];

        $this->assertSame($declaracion['declaracion'], $payload['tools']);
        $this->assertSame('deepseek-flash', $payload['model']);
        $this->assertSame('disabled', $payload['thinking']['type']);
        $this->assertArrayNotHasKey('tool_choice', $payload, 'La doc: tool_choice no puede nombrar la herramienta.');
        $this->assertStringContainsString('SIEMPRE EN ESPAÑOL', $payload['system']);
        $this->assertStringContainsString('no inventes', $payload['system']);
        $this->assertStringContainsString('7799999000018', json_encode($payload['messages']));
    }

    protected function calidad_codigo_de_barras_sin_confirmar(): void
    {
        $this->fingir_con_fixture('busqueda_web_sin_confirmar_flash.json');

        $web = (new BusquedaPorCodigoDeBarrasService($this->dueno))->buscar_en_la_web('7799999000025');

        $this->assertNotNull($web, 'La búsqueda funcionó: no confirmó ningún producto.');
        $this->assertNull($web['nombre'], 'Sin una fuente que confirme el código, NO se inventa un producto.');
        $this->assertNull($web['marca']);
        $this->assertNull($web['descripcion']);
        $this->assertSame([], $web['fuentes']);
    }

    /* =====================================================================
     * U3 — ficha por código con fuentes y hechos web de un artículo (E7)
     * ================================================================== */

    /**
     * Un servicio de fichas con el descargador reemplazado: sirve el HTML que le dé el test.
     *
     * @param  array<string, string>  $paginas  url => html
     * @return object
     */
    protected function servicio_de_fichas_con_paginas(array $paginas)
    {
        $servicio = new class($this->dueno) extends ArticleWebFactsService {
            public $html = [];

            public function extraer_para_el_test($gtin, array $pages)
            {
                return $this->extraer_ficha($gtin, $pages);
            }

            protected function descargar($url, $tipo, $timeout_maximo)
            {
                return isset($this->html[$url]) ? $this->html[$url] : null;
            }
        };

        $servicio->html = $paginas;

        return $servicio;
    }

    protected function calidad_ficha_producto_con_fuentes(): void
    {
        $this->fingir_con_fixture('ficha_producto_flash.json');

        $url   = 'https://tienda.example/cinta-ferrolux-5m';
        $ficha = $this->servicio_de_fichas_con_paginas([])->extraer_para_el_test(Gtin::canonical('7799999000018'), [
            $url => ['url' => $url, 'title' => 'Cinta Ferrolux', 'text' => 'Cinta métrica Ferrolux 5 m. EAN 7799999000018.'],
        ]);

        $this->assertSame('Cinta Métrica Ferrolux 5 m x 19 mm', $ficha['name']);
        $this->assertSame('Ferrolux', $ficha['brand']);
        $this->assertSame('5 m', $ficha['net_content']);
        $this->assertSame([['url' => $url, 'title' => 'Cinta Ferrolux']], $ficha['sources'], 'Sólo fuentes que SON las páginas leídas.');

        foreach (['weight_kg', 'width_cm', 'height_cm', 'length_cm'] as $campo) {
            $this->assertNull($ficha[$campo], 'Sin evidencia de envío en la página no se inventa ' . $campo . '.');
        }

        $this->assertSame('deepseek-flash', $this->payloads_a_deepseek[0]['model']);

        $fila = AiTokenUsage::where('user_id', $this->dueno->id)->where('proceso', 'ficha_producto_extraccion')->first();

        $this->assertNotNull($fila);
        $this->assertSame('deepseek', $fila->proveedor);
    }

    /** La página ficticia de la bodega: trae las dos citas del fixture `hechos_web_flash.json`. */
    const PAGINA_DE_LA_BODEGA = '<html><body><h1>Malbec Ficticio Reserva</h1><p>Los viñedos están en Luján de Cuyo, Mendoza, a 980 metros sobre el nivel del mar.</p><p>Fermentación en tanques de acero inoxidable y 12 meses en barricas de roble francés.</p></body></html>';

    protected function calidad_hechos_web_con_fuentes(): void
    {
        $this->fingir_con_fixture('hechos_web_flash.json');

        $url      = 'https://bodega.test/malbec-ficticio';
        $articulo = Article::create(['name' => 'Malbec Ficticio Reserva', 'user_id' => $this->dueno->id]);
        $ficha    = $this->servicio_de_fichas_con_paginas([$url => self::PAGINA_DE_LA_BODEGA])->investigar($articulo, '', $url);

        $this->assertTrue($ficha['found']);
        $this->assertSame(['Origen', 'Elaboración'], array_column($ficha['sections'], 'title'));

        foreach ($ficha['sections'] as $seccion) {
            $this->assertStringContainsString($seccion['evidence'], strip_tags(self::PAGINA_DE_LA_BODEGA), 'Cada hecho es una cita LITERAL de la página.');
            $this->assertSame($seccion['evidence'], $seccion['content'], 'Se publica el extracto literal, no un resumen del modelo.');
            $this->assertSame($url, $seccion['source_url']);
        }

        $this->assertCount(1, $ficha['sources']);
        $this->assertSame($url, $ficha['sources'][0]['url']);
        $this->assertCount(2, $ficha['sources'][0]['evidence']);
        $this->assertSame('No informa la temperatura de servicio.', $ficha['faltantes']);

        $this->assertSame(1, $this->pedidos_a_deepseek, 'Con un enlace de la persona no hay búsqueda: sólo la extracción.');
        $this->assertArrayNotHasKey('tools', $this->payloads_a_deepseek[0]);

        $fila = AiTokenUsage::where('user_id', $this->dueno->id)->where('proceso', 'ficha_articulo_extraccion')->first();

        $this->assertNotNull($fila);
        $this->assertSame('deepseek', $fila->proveedor);
        $this->assertSame('deepseek-flash', $fila->modelo);
    }

    protected function calidad_hechos_web_con_cita_inventada(): void
    {
        $this->fingir_con_fixture('hechos_web_con_cita_inventada_flash.json');

        $url      = 'https://bodega.test/malbec-ficticio';
        $articulo = Article::create(['name' => 'Malbec Ficticio Reserva', 'user_id' => $this->dueno->id]);
        $ficha    = $this->servicio_de_fichas_con_paginas([$url => self::PAGINA_DE_LA_BODEGA])->investigar($articulo, '', $url);

        $this->assertTrue($ficha['found']);
        $this->assertSame(['Origen'], array_column($ficha['sections'], 'title'), 'La «Vista» cita algo que la página NO dice: se descarta.');
    }

    /* =====================================================================
     * Ronda 2 — descripciones: la unidad de la cifra también tiene que estar respaldada (datos ficticios)
     * ================================================================== */

    /**
     * Corre ArticleDescriptionAiService::datos_no_respaldados() (protegido) con una evidencia ficticia y una
     * descripción de una sola sección.
     *
     * @param  string  $evidencia  Texto que la IA tenía a la vista (va como título de la evidencia).
     * @param  string  $descripcion  Lo que dijo la IA.
     * @return array<int, string>
     */
    protected function no_respaldados_de(string $evidencia, string $descripcion): array
    {
        $articulo = new Article();
        $articulo->name = 'Producto ficticio de prueba';

        $lookup = [
            'found'    => true,
            'query'    => '',
            'evidence' => [['title' => $evidencia, 'snippet' => '', 'url' => 'https://ejemplo.test/x']],
        ];

        $metodo = new \ReflectionMethod(ArticleDescriptionAiService::class, 'datos_no_respaldados');
        $metodo->setAccessible(true);

        return $metodo->invoke(new ArticleDescriptionAiService(), $articulo, $lookup, [['title' => 'Descripcion', 'content' => $descripcion]]);
    }

    /**
     * La evidencia dice «13 mm 650 W» y la IA escribe «13 cm y 650 V»: el número coincide pero la unidad no.
     *
     * @return void
     */
    public function test_una_cifra_con_otra_unidad_no_esta_respaldada(): void
    {
        $faltantes = $this->no_respaldados_de('Taladro 13 mm 650 W', 'Mandril de 13 cm y motor de 650 V.');

        $this->assertContains('13 cm', $faltantes);
        $this->assertContains('650 V', $faltantes);
    }

    /**
     * Una descripción fiel pasa, aunque escriba las unidades distinto (mayúsculas, sin espacio, abreviatura larga).
     *
     * @return void
     */
    public function test_una_descripcion_fiel_con_unidades_pasa(): void
    {
        $this->assertSame([], $this->no_respaldados_de('Taladro 13 mm 650 W', 'Mandril de 13mm y motor de 650 w.'));
        $this->assertSame([], $this->no_respaldados_de('Cable de 3 mts, 1,5 kW, 220 V, 2 kgs', 'Largo 3 m, potencia 1.5 kw, 220 volts, 2 kg.'));
        $this->assertSame([], $this->no_respaldados_de('Tanque de 5 litros', 'Capacidad de 5 L.'));
    }

    /**
     * «1/2 pulgada» respaldada por «1/2"» (y al revés) pasa; con otra unidad no.
     *
     * @return void
     */
    public function test_la_pulgada_se_respalda_con_las_comillas(): void
    {
        $this->assertSame([], $this->no_respaldados_de('Llave de paso 1/2"', 'Rosca de 1/2 pulgada.'));
        $this->assertSame([], $this->no_respaldados_de('Llave de paso 1/2 pulgadas', 'Rosca de 1/2".'));
        $this->assertNotSame([], $this->no_respaldados_de('Llave de paso 1/2"', 'Rosca de 2 cm.'));
    }

    /**
     * Las cifras sin unidad se siguen comparando sólo por el número, y un número que la evidencia trae suelto (sin
     * unidad) tampoco se rechaza por la unidad de la descripción.
     *
     * @return void
     */
    public function test_las_cifras_sin_unidad_se_comparan_como_antes(): void
    {
        $this->assertSame([], $this->no_respaldados_de('Set de 13 piezas', 'Incluye 13 piezas.'));
        $this->assertSame([], $this->no_respaldados_de('Taladro 13 mm', 'Trae 13 puntas.'));
        $this->assertSame([], $this->no_respaldados_de('Taladro modelo 13', 'Mandril de 13 mm.'), 'La evidencia trae el 13 sin unidad: no hay contradicción.');
        $this->assertSame(['99'], $this->no_respaldados_de('Taladro 13 mm', 'Incluye 99 piezas.'));
    }

    /**
     * Los giros como «entre 5 a 10» no se toman por amperes: sólo se comparan las unidades de la lista.
     *
     * @return void
     */
    public function test_las_unidades_fuera_de_la_lista_no_agregan_rechazos(): void
    {
        $this->assertSame([], $this->no_respaldados_de('Pinza de 5 a 10 piezas, 3000 rpm', 'Vienen de 5 a 10 piezas y gira a 3000 rpm.'));
    }

    /**
     * Los rasgos «recargable» y «LED» no se inventan: la descripción que los trae sin que la evidencia los diga no
     * pasa, y con la evidencia pasa.
     *
     * @return void
     */
    public function test_recargable_y_led_no_se_inventan(): void
    {
        $this->assertContains('recargable', $this->no_respaldados_de('Linterna de mano', 'Linterna recargable.'));
        $this->assertContains('LED', array_map('strtoupper', $this->no_respaldados_de('Linterna de mano', 'Linterna con luz LED.')));
        $this->assertContains('inalambrico', $this->no_respaldados_de('Aspiradora', 'Aspiradora inalámbrico.'));
        $this->assertContains('bateria', $this->no_respaldados_de('Aspiradora', 'Funciona a batería.'));
        $this->assertSame([], $this->no_respaldados_de('Linterna LED recargable', 'Linterna LED, recargable.'));
        $this->assertSame([], $this->no_respaldados_de('Ledger de oficina', 'Un cuaderno.'), 'La raíz led no se confunde con otras palabras.');
    }
}

