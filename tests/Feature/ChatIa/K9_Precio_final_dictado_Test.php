<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\article\ArticlePricesHelper;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\asistente_ia\FormatoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PrecioGuardadoIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Client;
use App\Models\ExtencionEmpresa;
use App\Models\Iva;
use App\Models\PriceType;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261214, K9 — «que el precio de venta quede en 9.000»: el asistente calcula el margen que
 * deja el precio guardado más cercano al pedido y nunca afirma un precio distinto del que quedó guardado.
 *
 * 🔴 EL CASO REAL (Truvari, informe 10/12, conversación 139, mensajes 1155–1160): la dueña dictó «que el precio de venta
 * quede en 9.000 pesos, fijate qué porcentaje de ganancia le aplicás». El asistente dividió 9.000 / 6.700 = 1,343, cargó
 * margen 34,30 % y afirmó «$6.700 × 1,343 = $9.000» y «el precio de venta final es $9.000». Con costo 6.700 y margen 34,30
 * el sistema guarda 8.998,10 (6.700 × 1,343 = 8.998,10). Además habló del IVA sin que el artículo lo llevara.
 *
 * Lo que protege este archivo (CA1–CA8 de .mision/PLAN.md §6):
 *  - CA1–CA3: `proponer_edicion` acepta `precio_final_objetivo`; el margen sale de SIMULAR la cadena real del sistema
 *    (redondeo, IVA), a 2 decimales, el más cercano al pedido; la tarjeta muestra el precio que queda; la respuesta
 *    dice si es exacto, si el artículo lleva IVA y qué decirle a la persona.
 *  - CA4: lo guardado al confirmar es lo que se simuló, y si no es exacto el resultado trae el aviso con el número real.
 *  - CA5: los límites (precio manual, listas, objetivo por debajo del margen 0, valores inválidos, otra entidad) dan un
 *    error claro y no arman tarjeta.
 *  - CA6: compatibilidad: la edición directa del margen también muestra «Precio de venta: antes → después».
 *  - CA7–CA8: la guarda de veracidad `PrecioGuardadoIaHelper` detecta y corrige la afirmación de un precio distinto del
 *    guardado (a mano y por el servicio completo con la IA simulada).
 *
 * Fixture (mismo molde que 72_Alta_con_categoria_y_precio_de_venta_Test y U238): dueño del TestingFerreteriaSeeder con
 * `listas_de_precio = 0`, ganancia general 0, sin impuesto sobre ventas (el fixture trae un IIBB de 3,5 % que divide el
 * precio: se apaga para que la cuenta sea lineal y los números sean los del informe) y sin modos de redondeo. El artículo
 * `zz-k9 MARTINI ROSSO` cuesta 6.700, no lleva IVA y tiene margen 19,40 (precio guardado 7.999,80).
 *
 * Números medidos con la cadena real en este fixture (costo 6.700, sin redondeo): margen 34,30 → 8.998,10 · 34,32 →
 * 8.999,44 · 34,33 → 9.000,11 · 34,34 → 9.000,78. Con redondeo al peso: 34,33 → 9.000 exacto. Con IVA 21 % al vender el
 * margen más cercano NO se fija a mano acá (CA3 lo verifica por propiedad contra la simulación del propio sistema).
 *
 * 🔴 Ningún test sale a la red (Http::fake y clave de prueba).
 *
 * 🔴 Contrato del detector de K9-B: el PLAN §2 no nombra el método que detecta; este archivo usa
 * `PrecioGuardadoIaHelper::afirma_otro_precio($texto, AiMessage $assistant)` por analogía con
 * `VentaConDatosInventadosIaHelper::afirma_otro_total()` (devuelve bool).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types, promoción de constructor,
 * readonly, enum ni #[...].
 *
 * @group chat-ia
 */
class K9_Precio_final_dictado_Test extends EmpresaTestCase
{
    /** Tolerancia para comparar montos (un centavo). */
    const DELTA = 0.01;

    /** El precio final que dicta la persona en el caso real. */
    const OBJETIVO = 9000;

    /** La oración del caso real que afirma un precio que no quedó guardado. */
    const ORACION_DEL_CASO_REAL = 'Quedó aplicado: el MARTINI ROSSO ahora tiene margen de ganancia del 34,30 % y el precio de venta final es $9.000 (costo $6.700).';

    /** @var User */
    protected $dueno;

    /** @var array Las columnas del dueño que este archivo mueve, como estaban. */
    protected $columnas_originales = [];

    /** @var array<int, ExtencionEmpresa> */
    protected $extensiones_enganchadas = [];

    /** @var Article El Martini del caso: costo 6.700, margen 19,40, sin IVA. */
    protected $martini;

    protected function setUp(): void
    {
        parent::setUp();

        // 🔴 Nunca la clave real del .env.testing: este archivo no sale a la red.
        config(['services.deepseek.api_key' => 'clave-de-prueba-k9']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();

        $this->columnas_originales = [
            'listas_de_precio'              => $this->dueno->listas_de_precio,
            'agente_confianza'              => $this->dueno->agente_confianza,
            'percentage_gain'               => $this->dueno->percentage_gain,
            'redondear_precios_en_centavos' => $this->dueno->redondear_precios_en_centavos,
        ];

        $this->dar_extension('agentes_ia');

        $this->dueno_con([
            'agente_confianza'              => 'cauteloso',
            'listas_de_precio'              => 0,
            'percentage_gain'               => 0,
            'redondear_precios_en_centavos' => 0,
        ]);

        // Sin impuesto sobre ventas: el precio es exactamente costo × (1 + margen) (y × 1,21 si lleva IVA).
        DB::table('sale_taxes')->where('user_id', $this->dueno->id)->update(['activo' => 0]);
        ArticlePricesHelper::$sale_taxes_cache = [];

        $this->martini = $this->articulo_k9('zz-k9 MARTINI ROSSO', false);
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update($this->columnas_originales);

        foreach ($this->extensiones_enganchadas as $extencion) {
            $this->dueno->extencions()->detach($extencion->id);
        }

        // La caché en memoria no se deshace con la transacción: que los otros tests la vuelvan a leer.
        ArticlePricesHelper::$sale_taxes_cache = [];

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Fixture
    // ---------------------------------------------------------------------

    /**
     * Engancha una extensión al dueño (la crea si no existe).
     *
     * @param  string  $slug
     * @return void
     */
    protected function dar_extension($slug)
    {
        $extencion = ExtencionEmpresa::where('slug', $slug)->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate(['slug' => $slug, 'name' => $slug]);
        }

        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);
        $this->dueno->load('extencions');

        $this->extensiones_enganchadas[] = $extencion;
    }

    /**
     * Cambia columnas del dueño y vuelve a actuar como él.
     *
     * @param  array  $columnas
     * @return void
     */
    protected function dueno_con(array $columnas)
    {
        User::where('id', $this->dueno->id)->update($columnas);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        $this->actuar_como_el_dueno();
    }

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
     * Un artículo de costo 6.700 y margen 19,40, con el precio de venta guardado por el sistema (setFinalPrice).
     *
     * @param  string  $nombre
     * @param  bool  $con_iva  true: `aplicar_iva` 1 con IVA 21 % (el precio lo suma al vender).
     * @param  float  $precio_manual  Distinto de 0: precio cargado a mano (el margen no lo mueve).
     * @param  float  $margen  El margen del artículo (para un precio manual de verdad tiene que ser 0).
     * @return Article
     */
    protected function articulo_k9($nombre, $con_iva = false, $precio_manual = 0, $margen = 19.4)
    {
        $articulo = Article::create([
            'name'            => $nombre,
            'user_id'         => $this->dueno->id,
            'status'          => 'active',
            'cost'            => 6700,
            'percentage_gain' => $margen,
            'aplicar_iva'     => $con_iva ? 1 : 0,
            'iva_id'          => Iva::where('percentage', 21)->first()->id,
            'price'           => $precio_manual,
        ]);

        ArticleHelper::setFinalPrice($articulo, $this->dueno->id, $this->dueno, null, true);

        return Article::find($articulo->id);
    }

    /**
     * Una conversación con el pedido y el mensaje del asistente que la atiende.
     *
     * @param  string  $pedido
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido = 'Que el precio de venta quede en 9000, fijate qué porcentaje de ganancia le aplicás')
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
     * Ejecuta una herramienta de carga por el despacho real y devuelve lo que ve el modelo.
     *
     * @return array
     */
    protected function herramienta($conversation, $assistant, $herramienta, array $input)
    {
        $resultado = HerramientasDeCarga::ejecutar($herramienta, $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'La herramienta devolvió una falla técnica: ' . $resultado['content']);

        return json_decode($resultado['content'], true);
    }

    /**
     * Pide que el artículo quede en un precio final (lo que hace el modelo con "que quede en $X").
     *
     * @param  Article  $articulo
     * @param  mixed  $objetivo
     * @param  array  $extra  Claves de más para el input (p. ej. `cambios`).
     * @return array{0: AiConversation, 1: AiMessage, 2: array}
     */
    protected function pedir_precio_final(Article $articulo, $objetivo, array $extra = [])
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_edicion', array_merge([
            'entidad'               => 'article',
            'registro'              => $articulo->id,
            'cambios'               => [],
            'precio_final_objetivo' => $objetivo,
        ], $extra));

        return [$conversation, $assistant, $respuesta];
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

    /**
     * Los renglones de la tarjeta como [etiqueta => valor].
     *
     * @param  int  $tarjeta_id
     * @return array<string, string>
     */
    protected function renglones($tarjeta_id)
    {
        return array_column(AiMessageAction::find($tarjeta_id)->presentacion['renglones'], 'valor', 'etiqueta');
    }

    /**
     * El resultado guardado de una tarjeta, como array.
     *
     * @param  int  $tarjeta_id
     * @return array
     */
    protected function resultado_de($tarjeta_id)
    {
        return json_decode(json_encode(AiMessageAction::find($tarjeta_id)->resultado), true);
    }

    /**
     * Todo lo que la tarjeta le muestra a la persona (título, renglones y aviso) como un solo texto.
     *
     * @param  int  $tarjeta_id
     * @return string
     */
    protected function tarjeta_como_texto($tarjeta_id)
    {
        return json_encode(AiMessageAction::find($tarjeta_id)->presentacion, JSON_UNESCAPED_UNICODE);
    }

    /**
     * El precio que el sistema da a un artículo con un margen, SIN guardar nada: la misma cadena de
     * ArticleHelper::setFinalPrice() dentro de una transacción que se deshace. Es la vara independiente con la que
     * se mide lo que hace la herramienta (no usa ningún helper nuevo).
     *
     * @param  Article  $articulo
     * @param  float  $margen
     * @return float
     */
    protected function precio_con_margen(Article $articulo, $margen)
    {
        $copia = Article::find($articulo->id);
        $copia->percentage_gain = $margen;

        DB::beginTransaction();

        try {
            ArticleHelper::setFinalPrice_sin_historial($copia, $this->dueno->id, $this->dueno, null, false);
            $precio = round((float) $copia->final_price, 2);
        } finally {
            DB::rollBack();
        }

        return $precio;
    }

    /**
     * Arma el turno de K9-B: una tarjeta de edición del margen (34,30 → precio guardado 8.998,10) propuesta Y
     * confirmada dentro del mismo mensaje del asistente. Con la fecha de creación del mensaje unos minutos atrás,
     * para que `resuelta_at >= created_at` valga sin depender del segundo en que corre el test.
     *
     * @return array{0: AiConversation, 1: AiMessage, 2: int}  Conversación, mensaje y id de la tarjeta.
     */
    protected function turno_con_el_margen_confirmado()
    {
        list($conversation, $assistant) = $this->conversacion();

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_edicion', [
            'entidad'  => 'article',
            'registro' => $this->martini->id,
            'cambios'  => ['percentage_gain' => 34.3],
        ]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        AiMessage::where('id', $assistant->id)->update(['created_at' => now()->subMinutes(5)]);

        return [$conversation, AiMessage::find($assistant->id), $respuesta['tarjeta_id']];
    }

    // =====================================================================
    // CA1 — el margen sale del sistema: el caso real
    // =====================================================================

    /**
     * CA1 (K9-A, caso real): «que quede en 9.000» con costo 6.700 y sin IVA ni redondeo. La herramienta calcula
     * margen 34,33 (el más cercano: 34,32 → 8.999,44 y 34,33 → 9.000,11; 0,56 contra 0,11 de diferencia), la tarjeta
     * muestra «Precio de venta: antes → después» y la respuesta le dice al modelo el número real y que no mencione el IVA.
     *
     * @test
     */
    public function ca1_el_precio_final_dictado_calcula_el_margen_mas_cercano_y_muestra_el_precio_que_queda()
    {
        $antes = (float) DB::table('articles')->where('id', $this->martini->id)->value('final_price');

        $this->assertEqualsWithDelta(7999.80, $antes, self::DELTA, 'El fixture: costo 6.700 con margen 19,40.');

        list(, , $respuesta) = $this->pedir_precio_final($this->martini, self::OBJETIVO);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $tarjeta = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertEqualsWithDelta(34.33, (float) $tarjeta->datos['cambios']['percentage_gain'], 0.0001, 'El margen que deja el precio más cercano a 9.000.');
        $this->assertEquals(self::OBJETIVO, $tarjeta->datos['precio_final_objetivo'], 'La tarjeta recuerda lo que pidió la persona.');

        $renglones = $this->renglones($respuesta['tarjeta_id']);

        $this->assertSame(
            FormatoIaHelper::monto($antes) . ' → ' . FormatoIaHelper::monto(9000.11),
            $renglones['Precio de venta'],
            'El renglón nuevo: el precio guardado hoy y el que queda. ' . json_encode($renglones, JSON_UNESCAPED_UNICODE)
        );

        $this->assertSame('34,33 %', $respuesta['margen_calculado']);
        $this->assertSame(FormatoIaHelper::monto(9000.11), $respuesta['precio_que_queda']);
        $this->assertFalse($respuesta['exacto'], '34,33 deja 9.000,11: no es exacto.');
        $this->assertFalse($respuesta['lleva_iva'], 'El Martini no lleva IVA en el precio.');

        $nota = (string) $respuesta['nota_del_precio'];

        $this->assertStringContainsString('$ 9.000,11', $nota, 'La nota dice el número real.');
        $this->assertStringContainsString('precio manual', $nota, 'Y ofrece fijarlo como precio manual.');
        $this->assertStringContainsString('no menciones el IVA', $nota, 'Y le dice que no hable del IVA.');

        // Lo que ve la persona en la tarjeta tampoco habla del IVA.
        $this->assertStringNotContainsString('IVA', $this->tarjeta_como_texto($respuesta['tarjeta_id']));
    }

    // =====================================================================
    // CA2 — con redondeo al peso
    // =====================================================================

    /**
     * CA2 (K9-A, redondeo): con `redondear_precios_en_centavos` el sistema redondea al peso y el margen 34,33 deja
     * 9.000 justo: es exacto y no hay aviso de precio manual.
     *
     * @test
     */
    public function ca2_con_redondeo_al_peso_el_mismo_margen_deja_el_precio_exacto()
    {
        $this->dueno_con(['redondear_precios_en_centavos' => 1]);

        $martini = $this->articulo_k9('zz-k9 MARTINI ROSSO REDONDEO');

        list(, , $respuesta) = $this->pedir_precio_final($martini, self::OBJETIVO);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $tarjeta = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertEqualsWithDelta(34.33, (float) $tarjeta->datos['cambios']['percentage_gain'], 0.0001);
        $this->assertSame('34,33 %', $respuesta['margen_calculado']);
        $this->assertSame(FormatoIaHelper::monto(9000), $respuesta['precio_que_queda']);
        $this->assertTrue($respuesta['exacto'], 'Con redondeo al peso 34,33 deja 9.000 justo.');
        $this->assertStringNotContainsString('precio manual', (string) $respuesta['nota_del_precio'], 'Si es exacto no hay nada que ofrecer.');
        $this->assertStringNotContainsString('precio manual', $this->tarjeta_como_texto($respuesta['tarjeta_id']));
    }

    // =====================================================================
    // CA3 — con IVA: por propiedad, no por un número inventado
    // =====================================================================

    /**
     * CA3 (K9-A, con IVA): el artículo lleva IVA 21 % al vender. El margen que elige la herramienta es el que, entre
     * sus vecinos de ±0,01, deja el precio MÁS CERCANO al pedido, medido con la simulación del propio sistema
     * (`precio_con_margen()`), y lo que la respuesta y la tarjeta dicen es ese precio. Sin números ajustados a mano.
     *
     * @test
     */
    public function ca3_con_iva_el_margen_elegido_es_el_mas_cercano_segun_la_simulacion_del_sistema()
    {
        $con_iva = $this->articulo_k9('zz-k9 MARTINI CON IVA', true);

        list(, , $respuesta) = $this->pedir_precio_final($con_iva, self::OBJETIVO);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $tarjeta = AiMessageAction::find($respuesta['tarjeta_id']);

        $margen = round((float) $tarjeta->datos['cambios']['percentage_gain'], 2);

        $this->assertGreaterThan(0, $margen);
        $this->assertLessThan(100, $margen, 'Con IVA el margen es mucho menor que sin IVA (el IVA ya suma el 21 %).');

        $distancia = function ($m) use ($con_iva) {
            return abs($this->precio_con_margen($con_iva, $m) - self::OBJETIVO);
        };

        $this->assertLessThanOrEqual($distancia(round($margen - 0.01, 2)) + 0.000001, $distancia($margen), 'El vecino de abajo no deja el precio más cerca.');
        $this->assertLessThanOrEqual($distancia(round($margen + 0.01, 2)) + 0.000001, $distancia($margen), 'El vecino de arriba no deja el precio más cerca.');

        $precio = $this->precio_con_margen($con_iva, $margen);

        $this->assertSame(FormatoIaHelper::monto($precio), $respuesta['precio_que_queda'], 'El precio que se dice es el de la simulación.');
        $this->assertSame(abs($precio - self::OBJETIVO) < 0.005, $respuesta['exacto']);
        $this->assertTrue($respuesta['lleva_iva'], 'Este artículo sí lleva IVA en el precio.');
        $this->assertStringNotContainsString('no menciones el IVA', (string) $respuesta['nota_del_precio']);
        $this->assertStringEndsWith(FormatoIaHelper::monto($precio), $this->renglones($respuesta['tarjeta_id'])['Precio de venta']);
    }

    // =====================================================================
    // CA4 — lo que queda guardado
    // =====================================================================

    /**
     * CA4 (K9-A, lo guardado): al confirmar queda margen 34,33 y precio 9.000,11 (lo que se simuló), el resultado trae
     * ese precio releído y un aviso con el número real y la oferta del precio manual; el texto del resultado no cambia.
     * Con redondeo al peso (exacto) el aviso no existe.
     *
     * @test
     */
    public function ca4_al_confirmar_queda_lo_simulado_y_el_aviso_dice_el_numero_real()
    {
        list($conversation, $assistant, $respuesta) = $this->pedir_precio_final($this->martini, self::OBJETIVO);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $guardado = DB::table('articles')->where('id', $this->martini->id)->first();

        $this->assertEqualsWithDelta(34.33, (float) $guardado->percentage_gain, 0.0001);
        $this->assertEqualsWithDelta(9000.11, (float) $guardado->final_price, self::DELTA);

        $resultado = $this->resultado_de($respuesta['tarjeta_id']);

        $this->assertEqualsWithDelta((float) $guardado->final_price, (float) $resultado['precio_de_venta'], self::DELTA, 'El precio del resultado es el releído.');
        // Defecto del test, no del comportamiento: el sistema guarda el nombre con la primera letra en mayúscula
        // («Zz-k9 …»), como siempre. Se compara con el nombre tal como quedó guardado en la base.
        $nombre_guardado = (string) DB::table('articles')->where('id', $this->martini->id)->value('name');

        $this->assertSame('Artículo ' . $nombre_guardado . ' actualizado', $resultado['texto'], 'El texto no cambia.');

        $aviso = (string) (isset($resultado['aviso']) ? $resultado['aviso'] : '');

        $this->assertStringContainsString('$ 9.000,11', $aviso, 'El aviso dice el precio real.');
        $this->assertStringContainsString('$ 9.000', $aviso, 'Y lo que se había pedido.');
        $this->assertStringContainsString('precio manual', $aviso, 'Y ofrece fijarlo a mano.');

        // El caso exacto: sin aviso del precio.
        $this->dueno_con(['redondear_precios_en_centavos' => 1]);

        $redondeado = $this->articulo_k9('zz-k9 MARTINI ROSSO EXACTO');

        list($conversation2, $assistant2, $respuesta2) = $this->pedir_precio_final($redondeado, self::OBJETIVO);

        $this->confirmar($conversation2, $assistant2, $respuesta2['tarjeta_id'])->assertStatus(200);

        $resultado2 = $this->resultado_de($respuesta2['tarjeta_id']);

        $this->assertEqualsWithDelta(9000, (float) $resultado2['precio_de_venta'], self::DELTA);
        $this->assertStringNotContainsString('precio manual', (string) (isset($resultado2['aviso']) ? $resultado2['aviso'] : ''));
    }

    // =====================================================================
    // CA5 — los límites: error claro, sin tarjeta
    // =====================================================================

    /**
     * Cuenta las tarjetas de la conversación (ninguna de estas pruebas debe dejar una).
     *
     * @param  AiConversation  $conversation
     * @return int
     */
    protected function tarjetas_de($conversation)
    {
        return AiMessageAction::where('ai_conversation_id', $conversation->id)->count();
    }

    /**
     * CA5 (K9-A, límites): precio manual, negocio con listas, objetivo por debajo del margen 0, objetivo inválido y
     * otra entidad. Cada uno da un error que explica qué hacer y no crea ninguna tarjeta.
     *
     * @test
     */
    public function ca5_los_limites_dan_un_error_claro_y_no_arman_tarjeta()
    {
        // 1) Precio manual: el margen no mueve su precio.
        // Defecto del test, no del comportamiento: ArticleHelper::setFinalPrice anula `price` cuando el margen es > 0,
        // así que con margen 19,4 el artículo no quedaba manual. Con margen 0 el precio manual queda de verdad.
        $manual = $this->articulo_k9('zz-k9 MARTINI MANUAL', false, 7500, 0);

        $this->assertEqualsWithDelta(7500, (float) DB::table('articles')->where('id', $manual->id)->value('price'), self::DELTA, 'La ficha quedó con precio manual.');
        $this->assertEqualsWithDelta(7500, (float) DB::table('articles')->where('id', $manual->id)->value('final_price'), self::DELTA);

        list($conversation, , $respuesta) = $this->pedir_precio_final($manual, self::OBJETIVO);

        $this->assertFalse($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('precio manual', (string) $respuesta['error']);
        $this->assertSame(0, $this->tarjetas_de($conversation), 'Precio manual: sin tarjeta.');

        // 2) Objetivo por debajo del margen 0 (costo 6.700): nunca margen negativo; ofrece el precio manual.
        list($conversation, , $respuesta) = $this->pedir_precio_final($this->martini, 5000);

        $this->assertFalse($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('$ 6.700', (string) $respuesta['error'], 'Dice a cuánto llega con margen 0.');
        $this->assertStringContainsString('precio manual', (string) $respuesta['error']);
        $this->assertSame(0, $this->tarjetas_de($conversation), 'Objetivo por debajo del costo: sin tarjeta.');

        // 3) Objetivo inválido: cero y texto.
        foreach ([0, 'abc'] as $invalido) {
            list($conversation, , $respuesta) = $this->pedir_precio_final($this->martini, $invalido);

            $this->assertFalse($respuesta['ok'], 'Objetivo ' . json_encode($invalido) . ': ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));
            $this->assertStringContainsString('precio_final_objetivo', (string) $respuesta['error'], 'El error nombra el parámetro inválido.');
            $this->assertSame(0, $this->tarjetas_de($conversation), 'Objetivo inválido: sin tarjeta.');
        }

        // 4) Otra entidad: el objetivo es sólo para un artículo.
        $cliente = Client::where('user_id', $this->dueno->id)->first();

        $this->assertNotNull($cliente, 'El fixture trae clientes.');

        list($conversation, $assistant) = $this->conversacion();

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_edicion', [
            'entidad'               => 'client',
            'registro'              => $cliente->id,
            'cambios'               => [],
            'precio_final_objetivo' => self::OBJETIVO,
        ]);

        $this->assertFalse($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('precio_final_objetivo', (string) $respuesta['error']);
        $this->assertSame(0, $this->tarjetas_de($conversation), 'Otra entidad: sin tarjeta.');

        // 5) Negocio con listas de precio: el precio de cada lista sale de su margen.
        $this->dueno_con(['listas_de_precio' => 1]);

        PriceType::create(['name' => 'LISTA K9 GENERAL', 'percentage' => 30, 'position' => 1, 'user_id' => $this->dueno->id]);
        PriceType::create(['name' => 'LISTA K9 MAYORISTA', 'percentage' => 20, 'position' => 2, 'user_id' => $this->dueno->id]);

        list($conversation, , $respuesta) = $this->pedir_precio_final($this->martini, self::OBJETIVO);

        $this->assertFalse($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('margenes_por_lista', (string) $respuesta['error'], 'El error manda a la herramienta de las listas.');
        $this->assertSame(0, $this->tarjetas_de($conversation), 'Con listas: sin tarjeta.');
    }

    // =====================================================================
    // CA6 — compatibilidad: la edición directa del margen también muestra el precio
    // =====================================================================

    /**
     * CA6 (K9-A, compatibilidad): la edición del margen sin objetivo (`percentage_gain` 34,3) muestra el renglón
     * «Precio de venta» (7.999,80 → 8.998,10) y la respuesta trae `precio_que_queda`, pero ninguno de los campos del
     * objetivo (`exacto`). Una edición que no mueve el precio (el nombre) no suma el renglón.
     *
     * 🔴 Último ítem del plan (la edición de un proveedor sigue con 1 renglón): lo cubre
     * 35_Cargas_genericas_de_punta_a_punta_Test (editar_un_proveedor_con_descuentos…), que está en la lista de regresión.
     *
     * @test
     */
    public function ca6_la_edicion_directa_del_margen_muestra_el_precio_que_queda()
    {
        $antes = (float) DB::table('articles')->where('id', $this->martini->id)->value('final_price');

        list($conversation, $assistant) = $this->conversacion('Ponele margen 34,3 al Martini');

        $respuesta = $this->herramienta($conversation, $assistant, 'proponer_edicion', [
            'entidad'  => 'article',
            'registro' => $this->martini->id,
            'cambios'  => ['percentage_gain' => 34.3],
        ]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $renglones = $this->renglones($respuesta['tarjeta_id']);

        $this->assertSame(
            FormatoIaHelper::monto($antes) . ' → ' . FormatoIaHelper::monto(8998.10),
            isset($renglones['Precio de venta']) ? $renglones['Precio de venta'] : null,
            json_encode($renglones, JSON_UNESCAPED_UNICODE)
        );

        $this->assertSame(FormatoIaHelper::monto(8998.10), isset($respuesta['precio_que_queda']) ? $respuesta['precio_que_queda'] : null);
        $this->assertArrayNotHasKey('exacto', $respuesta, 'Sin objetivo no hay exacto.');

        // Una edición que no mueve el precio no suma el renglón.
        list($conversation2, $assistant2) = $this->conversacion('Cambiale el nombre');

        $nombre = $this->herramienta($conversation2, $assistant2, 'proponer_edicion', [
            'entidad'  => 'article',
            'registro' => $this->martini->id,
            'cambios'  => ['name' => 'zz-k9 MARTINI ROSSO 750'],
        ]);

        $this->assertTrue(!empty($nombre['ok']), json_encode($nombre, JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('Precio de venta', $this->renglones($nombre['tarjeta_id']));
        $this->assertArrayNotHasKey('precio_que_queda', $nombre);
    }

    // =====================================================================
    // CA7 — la guarda de veracidad: el detector
    // =====================================================================

    /**
     * CA7 (K9-B, detector): con la tarjeta del margen 34,30 confirmada en el turno (precio guardado 8.998,10), la
     * oración del caso real («el precio de venta final es $9.000») dispara; las que dicen el número guardado, la
     * ganancia o el costo, no. Sin una edición confirmada en el turno la guarda no corre.
     *
     * 🔴 Negativos que hoy están verdes por no existir la clase: el test entero falla igual (la clase no existe).
     *
     * @test
     */
    public function ca7_el_detector_dispara_con_el_precio_que_no_quedo_y_no_con_los_numeros_guardados()
    {
        list(, $assistant) = $this->turno_con_el_margen_confirmado();

        $this->assertEqualsWithDelta(8998.10, (float) DB::table('articles')->where('id', $this->martini->id)->value('final_price'), self::DELTA);

        $this->assertTrue(PrecioGuardadoIaHelper::afirma_otro_precio(self::ORACION_DEL_CASO_REAL, $assistant), 'El caso real: dijo $9.000 y quedó 8.998,10.');

        $negativos = [
            'El precio de venta quedó en $ 8.998,10 (costo $ 6.700).',
            'Quedó en $ 8.998,10, no justo en $ 9.000.',
            'La ganancia es de $ 2.298,10 por botella.',
        ];

        foreach ($negativos as $texto) {
            $this->assertFalse(PrecioGuardadoIaHelper::afirma_otro_precio($texto, $assistant), $texto);
        }

        // Sin edición confirmada en el turno (otro mensaje del asistente, posterior a la confirmación) no corre.
        $otro = AiMessage::create(['ai_conversation_id' => $assistant->ai_conversation_id, 'rol' => 'assistant', 'estado' => 'pendiente']);

        AiMessage::where('id', $otro->id)->update(['created_at' => now()->addMinutes(5)]);

        $this->assertFalse(PrecioGuardadoIaHelper::afirma_otro_precio(self::ORACION_DEL_CASO_REAL, AiMessage::find($otro->id)), 'Sin edición confirmada en el turno, nada.');
    }

    // =====================================================================
    // CA8 — por el servicio, con la IA simulada
    // =====================================================================

    /**
     * Una respuesta de texto del proveedor simulado (formato Anthropic que usa el servicio con deepseek).
     *
     * @param  string  $texto
     * @return array
     */
    protected function respuesta_de_texto($texto)
    {
        return ['model' => 'x', 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $texto]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    }

    /**
     * CA8 (K9-B, por el servicio): la tarjeta del margen 34,30 quedó propuesta en el mensaje anterior, la persona
     * escribe «Sí» (confirmación determinista) y el modelo contesta dos veces la oración del caso real. La tarjeta
     * queda confirmada, la persona NO lee «$9.000» sino el precio guardado, y hubo un solo reintento cuya nota dice
     * «quedó GUARDADO».
     *
     * @test
     */
    public function ca8_por_el_servicio_el_precio_inventado_reintenta_y_no_llega()
    {
        config([
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-k9',
            'services.deepseek.model'          => 'deepseek-general-k9',
            'services.deepseek.model_agil'     => 'deepseek-flash-k9',
            'services.deepseek.model_profundo' => 'deepseek-pro-k9',
            'broadcasting.default'             => 'null',
        ]);

        $this->dueno_con(['agente_proveedor' => 'deepseek', 'agente_pensamiento' => 'agil']);

        // El turno anterior: la tarjeta del margen 34,30 propuesta, y el «¿Lo cargo así?» del asistente.
        list($conversation, $anterior) = $this->conversacion('Ponele margen 34,3 al Martini');

        $propuesta = $this->herramienta($conversation, $anterior, 'proponer_edicion', [
            'entidad'  => 'article',
            'registro' => $this->martini->id,
            'cambios'  => ['percentage_gain' => 34.3],
        ]);

        $this->assertTrue(!empty($propuesta['ok']), json_encode($propuesta, JSON_UNESCAPED_UNICODE));

        $anterior->contenido = '¿Lo cargo así?';
        $anterior->estado = 'listo';
        $anterior->canal = AiMessage::CANAL_WHATSAPP;
        $anterior->save();

        // El «Sí» y el mensaje del asistente que lo atiende.
        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Sí', 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

        $secuencia = Http::sequence()
            ->push($this->respuesta_de_texto(self::ORACION_DEL_CASO_REAL), 200)
            ->push($this->respuesta_de_texto(self::ORACION_DEL_CASO_REAL), 200)
            ->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'agotada k9']], 500));

        Http::fake(['api.deepseek.com/*' => $secuencia, '*' => Http::response(['error' => 'sin stub'], 500)]);

        $this->actuar_como_el_dueno();

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame(AiMessageAction::ESTADO_CONFIRMADA, AiMessageAction::find($propuesta['tarjeta_id'])->estado_guardado(), 'El «Sí» confirmó la tarjeta.');
        $this->assertEqualsWithDelta(8998.10, (float) DB::table('articles')->where('id', $this->martini->id)->value('final_price'), self::DELTA);

        $this->assertStringNotContainsString('$9.000', $texto, 'La persona no lee un precio que no quedó.');
        $this->assertStringContainsString('$ 8.998,10', $texto, 'Lee el precio que quedó guardado.');

        $bodies = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                // Defecto del test, no del comportamiento: el cuerpo viaja con unicode escapado («qued\u00f3»). Se lo
                // decodifica y se lo vuelve a escribir con los acentos para buscar la frase tal cual.
                $bodies[] = json_encode(json_decode($par[0]->body(), true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        $this->assertCount(2, $bodies, 'La respuesta y un solo reintento.');
        $this->assertStringContainsString('quedó GUARDADO', $bodies[1], 'La nota del reintento dice cuál es el precio guardado.');
    }

    // =====================================================================
    // Ronda 2 de la revisión
    // =====================================================================

    /**
     * Ronda 2, hallazgo 1 (K9-A en modo «directo»): el caso real de Truvari estaba en «directo»: la edición se confirma en el
     * acto y el modelo lee el RESULTADO de la confirmación, no la respuesta de la propuesta. Las claves de K9 (margen calculado,
     * precio que queda, exacto, lleva_iva y la nota que dice «no menciones el IVA») tienen que llegarle también ahí.
     *
     * @test
     */
    public function ca9_en_modo_directo_el_modelo_recibe_las_claves_del_precio_final()
    {
        $this->dueno_con(['agente_confianza' => 'directo']);

        list(, , $respuesta) = $this->pedir_precio_final($this->martini, self::OBJETIVO);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertSame('confirmada', isset($respuesta['estado']) ? $respuesta['estado'] : null, 'En directo se confirma en el acto: ' . json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $this->assertSame('34,33 %', isset($respuesta['margen_calculado']) ? $respuesta['margen_calculado'] : null);
        $this->assertSame(FormatoIaHelper::monto(9000.11), isset($respuesta['precio_que_queda']) ? $respuesta['precio_que_queda'] : null);
        $this->assertFalse(isset($respuesta['exacto']) ? $respuesta['exacto'] : null);
        $this->assertFalse(isset($respuesta['lleva_iva']) ? $respuesta['lleva_iva'] : null);
        $this->assertStringContainsString('no menciones el IVA', (string) (isset($respuesta['nota_del_precio']) ? $respuesta['nota_del_precio'] : ''));
        $this->assertStringContainsString('$ 9.000,11', (string) (isset($respuesta['nota_del_precio']) ? $respuesta['nota_del_precio'] : ''));
    }

    /**
     * Ronda 2, hallazgo 2 (K9-B): una oración correcta sobre OTRO artículo no es una afirmación del precio del editado: ni
     * dispara la guarda ni se reemplaza por el precio del Martini.
     *
     * @test
     */
    public function ca7_una_oracion_sobre_otro_articulo_no_dispara_la_guarda_ni_se_reemplaza()
    {
        list(, $assistant) = $this->turno_con_el_margen_confirmado();

        Article::create(['name' => 'zz-k9 CINZANO', 'user_id' => $this->dueno->id, 'status' => 'active', 'cost' => 5000, 'percentage_gain' => 50]);

        $otras = [
            'El precio del Cinzano es $7.500.',
            'El Cinzano sigue con precio $7.500, ¿le cambio el margen también?',
        ];

        foreach ($otras as $texto) {
            $this->assertFalse(PrecioGuardadoIaHelper::afirma_otro_precio($texto, $assistant), $texto);
            $this->assertSame($texto, PrecioGuardadoIaHelper::texto_honesto($texto, $assistant), 'No se reemplaza por el precio del Martini.');
        }

        // Y la del Martini sigue disparando aunque haya otro artículo en el negocio.
        $this->assertTrue(PrecioGuardadoIaHelper::afirma_otro_precio(self::ORACION_DEL_CASO_REAL, $assistant));
    }

    /**
     * Ronda 3 (achique): la guarda sólo juzga oraciones que AFIRMAN UN RESULTADO del turno («quedó», «aplicado», «ya está»…).
     * Con artículos de nombre parecido en el negocio («ESTUCHE PARA BOTELLA», «VERMUT CINZANO») la afirmación falsa sigue
     * disparando, y las oraciones que sólo informan del Cinzano no se juzgan.
     *
     * @test
     */
    public function ca7_la_guarda_juzga_las_afirmaciones_de_resultado_y_no_las_que_solo_informan()
    {
        list(, $assistant) = $this->turno_con_el_margen_confirmado();

        foreach (['zz-k9 ESTUCHE PARA BOTELLA', 'zz-k9 VERMUT CINZANO'] as $nombre) {
            Article::create(['name' => $nombre, 'user_id' => $this->dueno->id, 'status' => 'active', 'cost' => 5000, 'percentage_gain' => 50]);
        }

        $dispara = [
            'Quedó aplicado: el precio de venta final de la botella es $9.000 (costo $6.700).',
            'Ya está: el vermut quedó en $9.000.',
        ];

        foreach ($dispara as $texto) {
            $this->assertTrue(PrecioGuardadoIaHelper::afirma_otro_precio($texto, $assistant), $texto);
        }

        $informan = [
            'El precio del Cinzano es $7.500.',
            'El Cinzano sigue con precio $7.500, ¿le cambio el margen también?',
        ];

        foreach ($informan as $texto) {
            $this->assertFalse(PrecioGuardadoIaHelper::afirma_otro_precio($texto, $assistant), $texto);
            $this->assertSame($texto, PrecioGuardadoIaHelper::texto_honesto($texto, $assistant));
        }
    }

    /**
     * Ronda 3: la guarda no busca artículos por nombre (nada de LIKE sobre `articles`), y una oración que no afirma un resultado ni
     * siquiera consulta la base.
     *
     * @test
     */
    public function ca7_la_guarda_no_hace_consultas_de_nombres_de_articulos()
    {
        list(, $assistant) = $this->turno_con_el_margen_confirmado();

        DB::flushQueryLog();
        DB::enableQueryLog();

        PrecioGuardadoIaHelper::afirma_otro_precio('El Cinzano sigue con precio $7.500, ¿le cambio el margen también?', $assistant);

        $sin_resultado = count(DB::getQueryLog());

        PrecioGuardadoIaHelper::afirma_otro_precio(self::ORACION_DEL_CASO_REAL, $assistant);

        $consultas = DB::getQueryLog();

        DB::disableQueryLog();

        $con_like = array_filter($consultas, function ($consulta) {
            return stripos($consulta['query'], ' like ') !== false;
        });

        $this->assertSame(0, $sin_resultado, 'Una oración que sólo informa no consulta la base.');
        $this->assertCount(0, $con_like, 'Sin búsquedas de artículos por nombre.');
    }
}
