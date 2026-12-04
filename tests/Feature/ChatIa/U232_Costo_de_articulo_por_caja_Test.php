<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as Catalogo;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261204, unidad U3 (problema E2, alta) — el costo de un artículo que se vende por caja.
 *
 * 🔴 EL CASO REAL (Truvari, conversación 101, mensajes 1075-1088): con la extensión vinoteca, `articles.presentacion`
 * multiplica el precio: costo por BOTELLA × (1 + margen) × presentación = precio de la CAJA. La persona dio el costo
 * de la caja (X6) y el asistente lo cargó como costo por botella: la tarjeta decía «Costo: $ 48.000 → $ 295.000» sin
 * aclarar que es por unidad y, al confirmar, el texto comparaba el precio de la caja contra el costo de una botella
 * («precio de venta $ 2.124.000 (costo $ 295.000)») y el modelo inventó un «margen del 620 %».
 *
 * Fixture (PLAN §6): vinoteca activa, artículo «JUDAS MALBEC CAJA MADERA X6», presentación 6, costo 1.000,
 * `percentage_gain` 20, sin IVA que sume ni redondeo → precio de la caja = 1.000 × 1,2 × 6 = 7.200.
 * El dueño sembrado (TestingFerreteriaSeeder) trae un impuesto sobre ventas activo (≈ 3,5 %, por división: con él el
 * precio de la caja de 1.100 daba $ 8.207,25 en vez de 7.920) y el artículo no suma IVA. Para que la cuenta del PLAN dé
 * exacta, setUp() apaga ese impuesto DENTRO de la transacción del test (se deshace sola) y limpia su caché en memoria.
 *
 * Ningún test sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U232_Costo_de_articulo_por_caja_Test extends EmpresaTestCase
{
    /** @var User */
    protected $dueno;

    /** @var string|null Confianza del agente con la que estaba el dueño. */
    protected $confianza_original = null;

    /** @var Article La caja de 6: costo por botella 1.000, margen 20 %. */
    protected $caja;

    protected function setUp(): void
    {
        parent::setUp();

        // 🔴 Nunca la clave real del .env.testing: este archivo no sale a la red.
        config(['services.anthropic.api_key' => 'clave-de-prueba-u232']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        $this->confianza_original = $this->dueno->agente_confianza;

        foreach (['agentes_ia', 'vinoteca'] as $slug) {
            $extencion = (ExtencionEmpresa::where('slug', $slug)->first() ?: ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]));
            $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        }

        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso']);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        $this->actuar_como_el_dueno();

        // Sin impuesto sobre ventas: el precio de la caja es exactamente costo × (1 + margen) × presentación.
        DB::table('sale_taxes')->where('user_id', $this->dueno->id)->update(['activo' => 0]);
        ArticlePricesHelper::$sale_taxes_cache = [];

        Catalogo::olvidar();

        $this->caja = $this->articulo_por_caja('JUDAS MALBEC CAJA MADERA X6', 6);
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_original]);

        // La caché en memoria no se deshace con la transacción: que los otros tests la vuelvan a leer.
        ArticlePricesHelper::$sale_taxes_cache = [];

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Utilidades
    // ---------------------------------------------------------------------

    /**
     * @return void
     */
    protected function actuar_como_el_dueno()
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');

        $this->actingAs($this->dueno, 'web');
    }

    /**
     * Un artículo de la vinoteca: costo 1.000 por unidad, margen 20 %, y el precio sale del cálculo.
     *
     * @param  string  $nombre
     * @param  int|null  $presentacion  Unidades por caja (null = no se vende por caja).
     * @return Article
     */
    protected function articulo_por_caja($nombre, $presentacion)
    {
        $articulo = Article::create([
            'name'            => $nombre,
            'user_id'         => $this->dueno->id,
            'status'          => 'active',
            'cost'            => 1000,
            'percentage_gain' => 20,
            'presentacion'    => $presentacion,
            'stock'           => 0,
            'iva_id'          => null,
        ]);

        return $articulo->fresh();
    }

    /**
     * @param  string  $pedido
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Propone la edición del costo de un artículo por el despacho real de herramientas.
     *
     * @param  Article  $articulo
     * @param  int|float  $costo
     * @return array{0: AiConversation, 1: AiMessage, 2: array}  Conversación, mensaje y la respuesta decodificada.
     */
    protected function proponer_costo(Article $articulo, $costo)
    {
        list($conversation, $assistant) = $this->conversacion('Cambiale el costo');

        $resultado = HerramientasDeCarga::ejecutar('proponer_edicion', [
            'entidad'  => 'article',
            'registro' => $articulo->id,
            'cambios'  => ['cost' => $costo],
        ], $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'La herramienta devolvió una falla técnica: ' . $resultado['content']);

        $respuesta = json_decode($resultado['content'], true);

        $this->assertTrue(!empty($respuesta['ok']), $resultado['content']);

        return [$conversation, $assistant, $respuesta];
    }

    /**
     * La tarjeta propuesta como texto plano (título, renglones y aviso) para buscar frases.
     *
     * @param  int  $tarjeta_id
     * @return string
     */
    protected function tarjeta_como_texto($tarjeta_id)
    {
        return json_encode(AiMessageAction::find($tarjeta_id)->presentacion, JSON_UNESCAPED_UNICODE) . ' ' . json_encode(AiMessageAction::find($tarjeta_id)->datos, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Confirma la tarjeta por el endpoint real.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function confirmar($conversation, $assistant, $tarjeta_id)
    {
        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        $this->actuar_como_el_dueno();

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    // ---------------------------------------------------------------------
    // CA9-CA13
    // ---------------------------------------------------------------------

    /**
     * CA9: costo 1.100 → renglón «Costo por unidad (caja de 6)», aviso con el precio de la caja y el de la unidad, sin
     * pedir confirmación aparte.
     *
     * @test
     */
    public function tarjeta_dice_costo_por_unidad_y_precio_de_caja()
    {
        list(, , $respuesta) = $this->proponer_costo($this->caja, 1100);

        $renglones = array_column(AiMessageAction::find($respuesta['tarjeta_id'])->presentacion['renglones'], 'valor', 'etiqueta');

        $this->assertArrayHasKey('Costo por unidad (caja de 6)', $renglones, 'La etiqueta aclara que es por unidad: ' . json_encode(array_keys($renglones), JSON_UNESCAPED_UNICODE));

        $texto = $this->tarjeta_como_texto($respuesta['tarjeta_id']) . ' ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('la caja de 6 queda en $ 7.920', $texto);
        $this->assertStringContainsString('$ 1.320 por unidad', $texto);
        $this->assertArrayNotHasKey('requiere_confirmacion', $respuesta, 'Un costo normal no frena la auto-confirmación.');
    }

    /**
     * CA10: 6.150 es 1,025 veces el costo de la caja (6 × 1.000): parece el costo de la caja → aviso, la confirma la
     * persona aun en «directo» y el costo no cambia hasta entonces.
     *
     * @test
     */
    public function costo_que_parece_de_la_caja_pide_confirmar()
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'directo']);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');
        $this->actuar_como_el_dueno();

        list(, , $respuesta) = $this->proponer_costo($this->caja, 6150);

        $texto = $this->tarjeta_como_texto($respuesta['tarjeta_id']) . ' ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('¿$ 6.150 es el costo de la caja?', $texto);
        $this->assertStringContainsString('por unidad sería $ 1.025', $texto);
        $this->assertTrue(!empty($respuesta['requiere_confirmacion']), 'La tarjeta tiene que pedir confirmación de la persona.');

        // En «directo» no se ejecutó sola: sigue propuesta y el costo es el de antes.
        $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, AiMessageAction::find($respuesta['tarjeta_id'])->estado);
        $this->assertEqualsWithDelta(1000, (float) DB::table('articles')->where('id', $this->caja->id)->value('cost'), 0.01);
    }

    /**
     * CA11: al confirmar 1.100 el texto del resultado dice caja, unidad y margen, y el precio queda en 7.920.
     *
     * @test
     */
    public function al_confirmar_el_texto_dice_caja_unidad_y_margen()
    {
        list($conversation, $assistant, $respuesta) = $this->proponer_costo($this->caja, 1100);

        $confirmacion = $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id']);

        $confirmacion->assertStatus(200);

        $texto = (string) $confirmacion->json('model.resultado.detalle.precio_de_venta_texto') . ' ' . (string) $confirmacion->json('model.resultado.precio_de_venta_texto');

        $this->assertStringContainsString('la caja de 6', $texto);
        $this->assertStringContainsString('$ 1.320 por unidad', $texto);
        $this->assertStringContainsString('costo $ 1.100 por unidad', $texto);
        $this->assertStringContainsString('margen 20 %', $texto);

        $this->assertEqualsWithDelta(7920, (float) DB::table('articles')->where('id', $this->caja->id)->value('final_price'), 0.01, 'El precio de la caja es 1.100 × 1,2 × 6.');
    }

    /**
     * CA12 (no regresión: puede estar verde antes de la implementación): un artículo SIN presentación se edita
     * como siempre, sin etiqueta de caja ni avisos de caja.
     *
     * @test
     */
    public function sin_presentacion_queda_como_hoy()
    {
        $suelto = $this->articulo_por_caja('LLAVE SUELTA U232', null);

        list($conversation, $assistant, $respuesta) = $this->proponer_costo($suelto, 1100);

        $renglones = array_column(AiMessageAction::find($respuesta['tarjeta_id'])->presentacion['renglones'], 'valor', 'etiqueta');

        $this->assertArrayHasKey('Costo', $renglones, 'La etiqueta de siempre.');
        $this->assertStringNotContainsString('caja', $this->tarjeta_como_texto($respuesta['tarjeta_id']) . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('requiere_confirmacion', $respuesta);

        $confirmacion = $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id']);

        $confirmacion->assertStatus(200);

        $this->assertStringNotContainsString('la caja de', json_encode($confirmacion->json('model.resultado'), JSON_UNESCAPED_UNICODE));
    }

    /**
     * CA13: la descripción de `proponer_edicion` le dice al modelo que el costo es por unidad.
     *
     * @test
     */
    public function la_descripcion_dice_por_unidad()
    {
        $descripcion = '';

        foreach (HerramientasDeCarga::definiciones() as $herramienta) {
            if (isset($herramienta['name']) && $herramienta['name'] === 'proponer_edicion') {
                $descripcion = (string) $herramienta['description'];
            }
        }

        $this->assertNotSame('', $descripcion, 'proponer_edicion tiene que estar entre las definiciones.');
        $this->assertStringContainsString('el costo es POR UNIDAD', $descripcion);
    }
}
