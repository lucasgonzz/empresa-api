<?php

namespace Tests\Feature\ChatIa;

use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Client;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261217, unidad A9 (W16): el código exacto primero.
 *
 * Caso real: un dueño pidió un artículo por su código («001»). La búsqueda trajo 233 artículos cuyo código CONTIENE
 * esas tres cifras, ordenados por nombre, y el que tenía exactamente el código 001 no salió primero ni se distinguió
 * de los demás. En la venta pasaba algo peor: la búsqueda corta en los primeros candidatos por nombre (el exacto
 * podía quedar afuera) y, si había varios con el mismo código exacto, cobraba el primero sin preguntar.
 *
 * Lo que se pide, cuando la búsqueda es UNA sola palabra con un dígito:
 *  - la consulta de stock pone primero lo que tiene el código IGUAL a lo dicho y lo dice (`con_codigo_exacto`);
 *  - la venta busca primero por igualdad: uno, ése; varios, pregunta cuál (con sólo esos); ninguno, como siempre.
 *
 * Los tests usan las herramientas reales del asistente. Los de «una palabra sin dígitos» o «dos palabras» son de no
 * regresión: la forma de la búsqueda no cambia.
 *
 * @group w17
 */
class W17_9_Codigo_exacto_primero_Test extends EmpresaTestCase
{
    /** @var \App\Models\User */
    protected $dueno;

    /** @var \App\Models\Address */
    protected $sucursal;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-deepseek-de-prueba-w17-9', 'broadcasting.default' => 'null']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
        $this->dueno->forceFill(['agente_confianza' => 'cauteloso'])->save();

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']);
        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        $this->actingAs($this->dueno, 'web');

        $this->sucursal = Address::create(['user_id' => $this->dueno->id, 'street' => 'Sucursal W17']);
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * Un artículo del negocio con el código dado.
     *
     * @param  string  $nombre
     * @param  string|null  $bar_code
     * @param  string|null  $provider_code
     * @return \App\Models\Article
     */
    protected function articulo_con_codigo($nombre, $bar_code, $provider_code = null)
    {
        return Article::create([
            'name'          => $nombre,
            'user_id'       => $this->dueno->id,
            'status'        => 'active',
            'final_price'   => 1000,
            'price'         => 1000,
            'cost'          => 500,
            'stock'         => 10,
            'iva_id'        => 2,
            'bar_code'      => $bar_code,
            'provider_code' => $provider_code,
        ]);
    }

    /**
     * Veinticinco artículos cuyo código CONTIENE 001 (nombres que ordenan antes que «Zeta»).
     *
     * @param  string  $prefijo
     * @return void
     */
    protected function artefactos_con_001_adentro($prefijo = 'Artefacto')
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->articulo_con_codigo($prefijo . ' ' . str_pad($i, 2, '0', STR_PAD_LEFT) . ' W17', '7' . str_pad($i, 2, '0', STR_PAD_LEFT) . '001');
        }
    }

    /**
     * Una conversación del dueño con su assistant pendiente.
     *
     * @param  string  $pedido
     * @return array{0: \App\Models\AiConversation, 1: \App\Models\AiMessage}
     */
    protected function conversacion($pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * Corre `consultar_stock_de_articulos` por el despacho real y devuelve el cuerpo completo (con o sin el sobre de
     * paginación).
     *
     * @param  string  $busqueda
     * @return array
     */
    protected function consultar($busqueda)
    {
        list($conversation, $assistant) = $this->conversacion('Buscame ' . $busqueda);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_w17_9_' . uniqid(),
            'name'  => 'consultar_stock_de_articulos',
            'input' => ['busqueda' => $busqueda],
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);

        return $cuerpo;
    }

    /**
     * Arma una venta de un solo renglón con la herramienta real y devuelve su respuesta decodificada.
     *
     * @param  string  $articulo  Lo que dijo la persona (nombre o código).
     * @return array
     */
    protected function proponer_venta($articulo)
    {
        list($conversation, $assistant) = $this->conversacion('Vendé 1 ' . $articulo . ' a ' . TestingFerreteriaSeeder::CLIENTE_CC . ', a cuenta corriente');

        $resultado = HerramientasDeCarga::ejecutar('proponer_venta', [
            'items'    => [['articulo' => $articulo, 'cantidad' => 1]],
            'sucursal' => $this->sucursal->street,
            'cliente'  => TestingFerreteriaSeeder::CLIENTE_CC,
            'cobro'    => 'cuenta_corriente',
        ], $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], $resultado['content']);

        $respuesta = json_decode($resultado['content'], true);
        $respuesta['__conversation_id'] = $conversation->id;

        return $respuesta;
    }

    // ------------------------------------------------------------------------------------ tests

    /**
     * CA30. 25 artículos cuyo código contiene 001 y uno con código exactamente 001 y nombre «Zeta…»: sale primero y
     * `con_codigo_exacto` vale 1, con una frase en la nota que lo explica.
     *
     * @test
     */
    public function ca30_el_articulo_con_el_codigo_exacto_sale_primero_y_se_distingue()
    {
        $this->artefactos_con_001_adentro();
        $this->articulo_con_codigo('Zeta exacto W17', '001');

        $cuerpo = $this->consultar('001');

        $this->assertArrayHasKey('articulos', $cuerpo, 'Son más de 20: viene con el sobre de paginación. ' . json_encode(array_keys($cuerpo)));
        $this->assertSame('Zeta exacto W17', $cuerpo['articulos'][0]['nombre'], 'El del código exacto va primero.');
        $this->assertSame(1, (int) $cuerpo['con_codigo_exacto']);
        $this->assertMatchesRegularExpression('/exactamente el c[oó]digo 001/iu', (string) $cuerpo['nota']);
    }

    /**
     * CA30 (también por código de proveedor). El exacto puede ser el código del proveedor y no el de barras.
     *
     * @test
     */
    public function ca30_el_codigo_de_proveedor_exacto_tambien_sale_primero()
    {
        $this->artefactos_con_001_adentro();
        $this->articulo_con_codigo('Zeta proveedor W17', null, '001');

        $cuerpo = $this->consultar('001');

        $this->assertSame('Zeta proveedor W17', $cuerpo['articulos'][0]['nombre']);
        $this->assertSame(1, (int) $cuerpo['con_codigo_exacto']);
    }

    /**
     * CA30 (no regresión). Una búsqueda que no es «una palabra con un dígito» no cambia: ni sobre nuevo ni orden
     * distinto. «Artefacto» (una palabra sin dígitos) y «artefacto 01» (dos palabras) salen como siempre.
     *
     * @test
     */
    public function ca30_las_otras_busquedas_no_cambian_de_forma()
    {
        $this->artefactos_con_001_adentro();
        $this->articulo_con_codigo('Zeta exacto W17', '001');

        foreach (['artefacto', 'artefacto 01'] as $busqueda) {
            $cuerpo = $this->consultar($busqueda);

            $this->assertArrayNotHasKey('con_codigo_exacto', $cuerpo, 'Sin cambios para «' . $busqueda . '».');

            $filas = isset($cuerpo['articulos']) ? $cuerpo['articulos'] : $cuerpo;

            $this->assertNotEmpty($filas, 'La búsqueda «' . $busqueda . '» encuentra artículos.');
            $this->assertNotSame('Zeta exacto W17', $filas[0]['nombre'], 'Sin cambios de orden para «' . $busqueda . '».');
        }
    }

    /**
     * CA31 (a). En la venta, con UN artículo de código exacto 001 (aunque haya muchos con código parecido que ordenan
     * antes por nombre), se toma ése: la tarjeta queda armada con él.
     *
     * @test
     */
    public function ca31_la_venta_con_un_solo_codigo_exacto_toma_ese_articulo()
    {
        $this->artefactos_con_001_adentro();
        $exacto = $this->articulo_con_codigo('Zeta exacto W17', '001');

        $respuesta = $this->proponer_venta('001');

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));

        $tarjeta = AiMessageAction::findOrFail($respuesta['tarjeta_id']);

        $this->assertStringContainsString('Zeta exacto W17', json_encode($tarjeta->presentacion, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString((string) $exacto->id, json_encode($tarjeta->datos, JSON_UNESCAPED_UNICODE));
    }

    /**
     * CA31 (b). Con DOS artículos de código exacto 001 (uno por código de barras y otro por código de proveedor) no
     * se cobra el primero: la respuesta pide elegir entre esos dos y no queda ninguna tarjeta de venta.
     *
     * @test
     */
    public function ca31_con_dos_codigos_exactos_pregunta_cual_y_no_arma_la_venta()
    {
        $this->artefactos_con_001_adentro();
        $uno  = $this->articulo_con_codigo('Exacto uno W17', '001');
        $otro = $this->articulo_con_codigo('Exacto dos W17', null, '001');

        $respuesta = $this->proponer_venta('001');

        $this->assertFalse(!empty($respuesta['ok']), 'No se arma la venta: ' . json_encode($respuesta));
        $this->assertNotEmpty($respuesta['faltan'], json_encode($respuesta));
        $this->assertCount(2, $respuesta['opciones']['articulos'], 'Sólo los dos exactos, no los parecidos.');
        $this->assertEqualsCanonicalizing([(int) $uno->id, (int) $otro->id], array_column($respuesta['opciones']['articulos'], 'articulo_id'));
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $respuesta['__conversation_id'])->count());
    }

    /**
     * CA31 (c, no regresión). Sin ningún exacto (los 25 sólo CONTIENEN 001) todo sigue como hoy: se pregunta cuál,
     * con las opciones de siempre (hasta diez) y sin tarjeta.
     *
     * @test
     */
    public function ca31_sin_codigo_exacto_la_venta_sigue_preguntando_como_siempre()
    {
        $this->artefactos_con_001_adentro();

        $respuesta = $this->proponer_venta('001');

        $this->assertFalse(!empty($respuesta['ok']), json_encode($respuesta));
        $this->assertNotEmpty($respuesta['faltan']);
        $this->assertCount(10, $respuesta['opciones']['articulos']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $respuesta['__conversation_id'])->count());
    }

    /**
     * CA31 (RONDA 2). Si el nombre exacto y el código exacto apuntan a artículos DISTINTOS, se pregunta con esas opciones: nunca se
     * cambia en silencio lo que la base cobraba (el artículo que se llama «001»).
     *
     * @test
     */
    public function ca31_si_el_nombre_exacto_y_el_codigo_exacto_son_distintos_se_pregunta()
    {
        $por_nombre = $this->articulo_con_codigo('001', null);
        $por_codigo = $this->articulo_con_codigo('Zeta con el codigo W17', '001');

        $respuesta = $this->proponer_venta('001');

        $this->assertFalse(!empty($respuesta['ok']), 'No se arma la venta en silencio: ' . json_encode($respuesta));
        $this->assertNotEmpty($respuesta['faltan']);
        $this->assertEqualsCanonicalizing([(int) $por_nombre->id, (int) $por_codigo->id], array_column($respuesta['opciones']['articulos'], 'articulo_id'));
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $respuesta['__conversation_id'])->count());
    }

    /**
     * CA30 (RONDA 2). `con_codigo_exacto` cuenta sólo lo que está en el resultado: en la página 2 (donde el exacto ya no viene) no
     * aparece, ni la frase de la nota.
     *
     * @test
     */
    public function ca30_con_codigo_exacto_cuenta_solo_lo_que_esta_en_el_resultado()
    {
        $this->artefactos_con_001_adentro();
        $this->articulo_con_codigo('Zeta exacto W17', '001');

        list($conversation, $assistant) = $this->conversacion('Buscame 001');

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_w17_9_p2',
            'name'  => 'consultar_stock_de_articulos',
            'input' => ['busqueda' => '001', 'limite' => 10, 'pagina' => 2],
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertArrayHasKey('articulos', $cuerpo);
        $this->assertArrayNotHasKey('con_codigo_exacto', $cuerpo, 'El exacto vino en la página 1, no en ésta.');
        $this->assertStringNotContainsString('exactamente el codigo', (string) $cuerpo['nota']);
    }
}
