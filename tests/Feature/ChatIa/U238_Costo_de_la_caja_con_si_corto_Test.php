<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as Catalogo;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Http\Controllers\Helpers\asistente_ia\ConfirmacionDeterministaIaHelper;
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
 * Misión asistente-diario-20261204, ronda 2 (hallazgo mayor de la revisión sobre U3/E2) — el «sí» corto sobre un costo que parece el de la caja.
 *
 * Ronda 2: la tarjeta de CA10 preguntaba «¿$ 6.150 es el costo de la caja?» pero dejaba el costo POR BOTELLA en la tarjeta, y un «Sí» corto la
 * auto-confirma (ConfirmacionDeterministaIaHelper) → cost = 6.150 por botella, el error real de Truvari. La tarjeta tiene que PROPONER el costo
 * por unidad (6.150 ÷ 6 = 1.025): el «Sí» confirma ese valor; si era por botella, se rearma con el valor tal cual.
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
class U238_Costo_de_la_caja_con_si_corto_Test extends EmpresaTestCase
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
    // Ronda 2
    // ---------------------------------------------------------------------

    /**
     * Propone, deja el mensaje `listo` y le suma un «Sí» corto con el mensaje del asistente que lo va a atender.
     *
     * @param  int|float  $costo
     * @return array{0: AiConversation, 1: AiMessage, 2: array, 3: AiMessage}
     */
    protected function proponer_y_decir_si($costo)
    {
        list($conversation, $assistant, $respuesta) = $this->proponer_costo($this->caja, $costo);

        $assistant->contenido = '¿Lo cargo así?';
        $assistant->estado = 'listo';
        $assistant->save();

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Sí', 'estado' => 'listo']);

        $siguiente = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant, $respuesta, $siguiente];
    }

    /**
     * El caso de CA10 seguido de un «Sí» en un turno con acciones: el costo que queda es 1.025 (6.150 ÷ 6), no 6.150.
     *
     * @test
     */
    public function el_si_corto_carga_el_costo_por_unidad_y_no_el_de_la_caja()
    {
        list($conversation, , $respuesta, $siguiente) = $this->proponer_y_decir_si(6150);

        $renglones = array_column(AiMessageAction::find($respuesta['tarjeta_id'])->presentacion['renglones'], 'valor', 'etiqueta');

        $this->assertStringContainsString('1.025', (string) $renglones['Costo por unidad (caja de 6)'], 'La tarjeta propone el costo por unidad.');

        $this->actuar_como_el_dueno();

        $confirmada = ConfirmacionDeterministaIaHelper::quizas_confirmar($conversation, $siguiente);

        $this->assertNotNull($confirmada, 'El «Sí» corto confirma la única tarjeta pendiente.');
        $this->assertEqualsWithDelta(1025, (float) DB::table('articles')->where('id', $this->caja->id)->value('cost'), 0.01, 'Queda por unidad, no 6.150.');
    }

    /**
     * «Era por botella»: el modelo vuelve a proponer el mismo valor reemplazando la tarjeta y esa vez se toma tal cual (sin volver a preguntar).
     *
     * @test
     */
    public function si_era_por_botella_se_rearma_con_el_valor_tal_cual()
    {
        list($conversation, $assistant, $respuesta) = $this->proponer_costo($this->caja, 6150);

        $resultado = HerramientasDeCarga::ejecutar('proponer_edicion', [
            'entidad'     => 'article',
            'registro'    => $this->caja->id,
            'cambios'     => ['cost' => 6150],
            'reemplaza_a' => $respuesta['tarjeta_id'],
        ], $conversation, $assistant);

        $segunda = json_decode($resultado['content'], true);

        $this->assertTrue(!empty($segunda['ok']), $resultado['content']);
        $this->assertArrayNotHasKey('requiere_confirmacion', $segunda, 'Ya se aclaró: no se vuelve a preguntar.');

        $renglones = array_column(AiMessageAction::find($segunda['tarjeta_id'])->presentacion['renglones'], 'valor', 'etiqueta');

        $this->assertStringContainsString('6.150', (string) $renglones['Costo por unidad (caja de 6)']);

        $this->confirmar($conversation, $assistant, $segunda['tarjeta_id'])->assertStatus(200);

        $this->assertEqualsWithDelta(6150, (float) DB::table('articles')->where('id', $this->caja->id)->value('cost'), 0.01);
    }
}
