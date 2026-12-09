<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CifrasDeArticulosIaHelper;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Article;
use App\Models\Provider;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261205, unidad U4 (problema F3, alta) — lo que sigue roto de «Mas Brillo: 11 vs 53», el
 * descargo contradictorio y el «Corrijo lo que dije antes» sobre un borrador que la persona nunca vio.
 *
 * 🔴 EL CASO REAL (Mas Brillo, 04/12/2026, WhatsApp): preguntaron cuántos artículos de un proveedor tenían faltantes;
 * el asistente contestó «11» y, a la repregunta, «53», y entre medio «ninguno en cero» y «dos en cero». Tres defectos
 * que `457cb172a` (en develop, sin release) no cerró del todo:
 *   1. `consultar_faltantes` devuelve `articulos` = cantidad de FALTANTES, no de cuántos artículos del proveedor se
 *      miraron; el modelo arma «tenés N artículos del proveedor» con números de otras consultas y las dos respuestas
 *      no concilian. Se suma `articulos_considerados` (los que cumplen el filtro, sin el recorte de `solo`) y la nota
 *      obliga a decir el alcance.
 *   2. `texto_seguro()` agrega SIEMPRE «No te paso ese stock ni ese precio porque no los pude verificar…» aunque el texto
 *      que queda tenga cifras verificadas: la persona lee cifras y abajo «no te paso ese stock». Con cifras que quedan, el
 *      aviso es otro (AVISO_PARCIAL).
 *   3. Tras el reintento por cifras, el modelo abre con «Corrijo lo que dije antes…»: el borrador anterior nunca llegó a
 *      la persona. Se saca esa apertura, sólo si hubo reintento por cifras.
 *
 * Fixture de `U230_…`: dueño con depósitos «LOCAL (PJE CARMEN FRIAS)» (A) y «DEPOSITO CENTRAL» (B), proveedores
 * «LEKONS» (L1..L5) y «OTRO» (O1):
 *  - L1: A 0 (mínimo en A: 5), B 50.   - L2: A 2 (mínimo en A: 6).   - L3: A 10 (mínimo en A: 3).
 *  - L4: A 0 sin mínimo en A.          - L5: sin fila en A, B 7.     - O1 (OTRO): A 0 (mínimo 5).
 * En A faltan 9 unidades de Lekons (5 de L1 y 4 de L2) en 4 artículos; Lekons tiene 5 artículos.
 *
 * El modelo es un `Http::fake` con una secuencia (agotada, contesta 500: una llamada de más queda grabada y el conteo la
 * ve). Ningún test sale a la red.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U243_Faltantes_con_alcance_y_aviso_parcial_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var User El dueño del negocio. */
    protected $comercio;

    /** @var array<string, Article> Los artículos del fixture por clave (L1…L5, O1). */
    protected $articulos = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key'       => 'clave-anthropic-de-prueba-u243',
            'services.deepseek.api_key'        => 'clave-deepseek-de-prueba-u243',
            'services.deepseek.model'          => 'deepseek-general-u243',
            'services.deepseek.model_agil'     => 'deepseek-flash-u243',
            'services.deepseek.model_profundo' => 'deepseek-pro-u243',
            'services.deepseek.model_vision'   => 'deepseek-vision-u243',
            'broadcasting.default'             => 'null',
        ]);

        $this->comercio = User::create([
            'name'         => 'Comercio faltantes U243',
            'company_name' => 'Mayorista U243',
            'email'        => 'faltantes-u243-' . uniqid() . '@test.local',
            'password'     => Hash::make('secret'),
        ]);

        $this->comercio->agente_proveedor   = 'deepseek';
        $this->comercio->agente_pensamiento = 'agil';
        $this->comercio->agente_confianza   = 'resuelto';
        $this->comercio->save();

        $this->armar_fixture();
    }

    // ---------------------------------------------------------------------
    // Fixture y utilidades
    // ---------------------------------------------------------------------

    /**
     * Arma los dos depósitos, los dos proveedores y los seis artículos (mismo fixture que U230).
     *
     * @return void
     */
    protected function armar_fixture()
    {
        $deposito_a = Address::create(['street' => 'LOCAL (PJE CARMEN FRIAS)', 'user_id' => $this->comercio->id]);
        $deposito_b = Address::create(['street' => 'DEPOSITO CENTRAL', 'user_id' => $this->comercio->id]);

        $lekons = Provider::create(['name' => 'LEKONS', 'user_id' => $this->comercio->id]);
        $otro   = Provider::create(['name' => 'OTRO', 'user_id' => $this->comercio->id]);

        $this->articulos['L1'] = $this->articulo('Lekons L1 U243', $lekons, 50);
        $this->articulos['L2'] = $this->articulo('Lekons L2 U243', $lekons, 2);
        $this->articulos['L3'] = $this->articulo('Lekons L3 U243', $lekons, 10);
        $this->articulos['L4'] = $this->articulo('Lekons L4 U243', $lekons, 0);
        $this->articulos['L5'] = $this->articulo('Lekons L5 U243', $lekons, 7);
        $this->articulos['O1'] = $this->articulo('Otro O1 U243', $otro, 0);

        $this->articulos['L1']->addresses()->attach($deposito_a->id, ['amount' => 0, 'stock_min' => 5]);
        $this->articulos['L2']->addresses()->attach($deposito_a->id, ['amount' => 2, 'stock_min' => 6]);
        $this->articulos['L3']->addresses()->attach($deposito_a->id, ['amount' => 10, 'stock_min' => 3]);
        $this->articulos['L4']->addresses()->attach($deposito_a->id, ['amount' => 0]);
        $this->articulos['O1']->addresses()->attach($deposito_a->id, ['amount' => 0, 'stock_min' => 5]);

        $this->articulos['L1']->addresses()->attach($deposito_b->id, ['amount' => 50]);
        $this->articulos['L5']->addresses()->attach($deposito_b->id, ['amount' => 7]);
    }

    /**
     * Un artículo activo del comercio.
     *
     * @param  string  $nombre
     * @param  Provider  $proveedor
     * @param  int|float  $stock  Stock total del artículo.
     * @return Article
     */
    protected function articulo($nombre, Provider $proveedor, $stock)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 1000,
            'cost'        => 500,
            'stock'       => $stock,
            'iva_id'      => 2,
            'provider_id' => $proveedor->id,
        ])->fresh();
    }

    /**
     * Conversación de WhatsApp con el pedido y el mensaje del asistente pendiente.
     *
     * @param  string  $pedido
     * @return array{0: AiConversation, 1: AiMessage}
     */
    protected function conversacion($pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo', 'canal' => AiMessage::CANAL_WHATSAPP]);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
            'canal'                => AiMessage::CANAL_WHATSAPP,
        ]);

        return [$conversation, $assistant];
    }

    /**
     * Corre `consultar_faltantes` por el despacho real del bucle y devuelve el cuerpo decodificado.
     *
     * @param  array  $input
     * @return array
     */
    protected function faltantes(array $input)
    {
        list($conversation, $assistant) = $this->conversacion('qué me falta de Lekons');

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u243_' . uniqid(),
            'name'  => 'consultar_faltantes',
            'input' => $input,
        ]], $conversation, $assistant);

        $cuerpo = json_decode($resultados[0]['content'], true);

        $this->assertIsArray($cuerpo, (string) $resultados[0]['content']);
        $this->assertArrayNotHasKey('error', $cuerpo, json_encode($cuerpo));

        return $cuerpo;
    }

    protected function respuesta($stop_reason, array $bloques)
    {
        return [
            'model'       => 'lo-que-diga-el-proveedor',
            'stop_reason' => $stop_reason,
            'content'     => $bloques,
            'usage'       => ['input_tokens' => 11, 'output_tokens' => 7],
        ];
    }

    protected function end_turn($texto)
    {
        return $this->respuesta('end_turn', [['type' => 'text', 'text' => $texto]]);
    }

    /**
     * La consulta de faltantes de Lekons en el local (total 9).
     *
     * @return array
     */
    protected function consulta_de_faltantes()
    {
        return $this->respuesta('tool_use', [[
            'type' => 'tool_use', 'id' => 'toolu_u243_' . uniqid(), 'name' => 'consultar_faltantes', 'input' => ['proveedor' => 'Lekons', 'deposito' => 'Pje, Carmen Frías'],
        ]]);
    }

    protected function el_modelo_contesta(array $respuestas)
    {
        $secuencia = Http::sequence()->whenEmpty(Http::response(['error' => ['type' => 'api_error', 'message' => 'la secuencia se agotó (U243)']], 500));

        foreach ($respuestas as $respuesta) {
            $secuencia->push($respuesta, 200);
        }

        Http::fake([
            'api.deepseek.com/*' => $secuencia,
            '*'                  => Http::response(['error' => 'host sin stub'], 500),
        ]);
    }

    protected function bodies_enviados()
    {
        $bodies = [];

        foreach (Http::recorded() as $par) {
            if (strpos($par[0]->url(), 'api.deepseek.com') !== false) {
                $bodies[] = json_decode($par[0]->body(), true);
            }
        }

        return $bodies;
    }

    // ---------------------------------------------------------------------
    // CA12: el alcance de la consulta
    // ---------------------------------------------------------------------

    /**
     * CA12: `articulos` sigue siendo la cantidad de FALTANTES (4) y `articulos_considerados` dice cuántos artículos del
     * proveedor se miraron (5, sin el recorte de `solo`), con depósito y sin él; la nota obliga a decir el alcance.
     *
     * @test
     */
    public function faltantes_trae_articulos_considerados()
    {
        $en_el_local = $this->faltantes(['proveedor' => 'Lekons', 'deposito' => 'Pje, Carmen Frías']);

        $this->assertEquals(4, $en_el_local['articulos'], 'Los faltantes, como hoy.');
        $this->assertArrayHasKey('articulos_considerados', $en_el_local, 'Cuántos artículos del proveedor se miraron: ' . json_encode(array_keys($en_el_local)));
        $this->assertEquals(5, $en_el_local['articulos_considerados'], 'Lekons tiene 5 artículos (L1..L5); el filtro del depósito no los saca.');
        $this->assertStringContainsString('articulos_considerados', $en_el_local['nota']);

        $sin_deposito = $this->faltantes(['proveedor' => 'Lekons']);

        $this->assertArrayHasKey('articulos_considerados', $sin_deposito, json_encode(array_keys($sin_deposito)));
        $this->assertEquals(5, $sin_deposito['articulos_considerados']);

        // El recorte de `solo` no cambia cuántos se miraron.
        $solo_sin_stock = $this->faltantes(['proveedor' => 'Lekons', 'deposito' => 'Pje, Carmen Frías', 'solo' => 'sin_stock']);

        $this->assertArrayHasKey('articulos_considerados', $solo_sin_stock, json_encode(array_keys($solo_sin_stock)));
        $this->assertEquals(5, $solo_sin_stock['articulos_considerados'], 'Con `solo`, los considerados son los del filtro, no los recortados.');
        $this->assertEquals(3, $solo_sin_stock['articulos'], 'Sin stock en el local: L1, L4 y L5.');
    }

    // ---------------------------------------------------------------------
    // CA13: el aviso parcial
    // ---------------------------------------------------------------------

    /**
     * CA13: si la oración sin respaldo se saca pero quedan cifras verificadas, el aviso es AVISO_PARCIAL (distinto de
     * «no te paso ese stock…»): ni contradice las cifras que quedan ni dice que no las pasó. Si no queda ninguna cifra,
     * sigue el AVISO_SIN_VERIFICAR de siempre.
     *
     * @test
     */
    public function aviso_parcial_si_quedan_cifras()
    {
        $texto = "L1 tiene *5 unidades* en el local.\nL2 tiene *7 unidades* en el local.";

        // Sólo el 5 sale de una consulta del turno: la oración de L2 no tiene respaldo.
        $sin_respaldo = CifrasDeArticulosIaHelper::sin_respaldo($texto, [5]);

        $this->assertNotEmpty($sin_respaldo, 'Precondición: la oración de L2 está marcada como sin respaldo.');

        $this->assertTrue(defined(CifrasDeArticulosIaHelper::class . '::AVISO_PARCIAL'), 'Existe la constante CifrasDeArticulosIaHelper::AVISO_PARCIAL.');

        $aviso_parcial = constant(CifrasDeArticulosIaHelper::class . '::AVISO_PARCIAL');

        $this->assertNotSame(CifrasDeArticulosIaHelper::AVISO_SIN_VERIFICAR, $aviso_parcial);

        $seguro = CifrasDeArticulosIaHelper::texto_seguro($texto, $sin_respaldo);

        $this->assertStringContainsString('L1 tiene *5 unidades*', $seguro, 'Lo verificado queda.');
        $this->assertStringNotContainsString('7 unidades', $seguro, 'Lo que no se pudo verificar sale.');
        $this->assertStringEndsWith($aviso_parcial, $seguro);
        $this->assertStringNotContainsString(CifrasDeArticulosIaHelper::AVISO_SIN_VERIFICAR, $seguro, 'No se contradice: hay cifras verificadas arriba y abajo diría «no te paso ese stock».');

        // Guardián: si no queda ninguna cifra, el aviso es el de siempre (lo fija también el unitario existente).
        $solo_la_oracion = 'L2 tiene *7 unidades* en el local.';

        $this->assertSame(
            CifrasDeArticulosIaHelper::AVISO_SIN_VERIFICAR,
            CifrasDeArticulosIaHelper::texto_seguro($solo_la_oracion, CifrasDeArticulosIaHelper::sin_respaldo($solo_la_oracion, [5]))
        );
    }

    // ---------------------------------------------------------------------
    // CA14: «Corrijo lo que dije antes» tras el reintento
    // ---------------------------------------------------------------------

    /**
     * El helper que saca la apertura de corrección: «Corrijo lo que dije antes.», «Me corrijo.», «Perdón, me equivoqué.»
     * (oración propia) o «Corrijo lo que dije antes: …» (con el resto de la oración detrás de los dos puntos). Un texto sin
     * esa apertura queda igual, y una corrección que no está AL COMIENZO no se toca.
     *
     * @test
     */
    public function la_correccion_de_un_borrador_se_saca()
    {
        $this->assertTrue(is_callable([CifrasDeArticulosIaHelper::class, 'sin_correccion_de_un_borrador']), 'Existe CifrasDeArticulosIaHelper::sin_correccion_de_un_borrador().');

        $this->assertSame('De Lekons faltan 9 unidades en el local.', CifrasDeArticulosIaHelper::sin_correccion_de_un_borrador('Corrijo lo que dije antes. De Lekons faltan 9 unidades en el local.'));
        $this->assertSame('De Lekons faltan 9 unidades en el local.', CifrasDeArticulosIaHelper::sin_correccion_de_un_borrador('Me corrijo. De Lekons faltan 9 unidades en el local.'));
        $this->assertSame('De Lekons faltan 9 unidades en el local.', CifrasDeArticulosIaHelper::sin_correccion_de_un_borrador('Perdón, me equivoqué. De Lekons faltan 9 unidades en el local.'));

        $con_dos_puntos = CifrasDeArticulosIaHelper::sin_correccion_de_un_borrador('Corrijo lo que dije antes: de Lekons faltan 9 unidades en el local.');

        $this->assertStringNotContainsString('Corrijo', $con_dos_puntos);
        $this->assertStringContainsString('faltan 9 unidades en el local', $con_dos_puntos, 'Lo que sigue a los dos puntos es la respuesta: se conserva.');

        $this->assertSame('De Lekons faltan 9 unidades en el local.', CifrasDeArticulosIaHelper::sin_correccion_de_un_borrador('De Lekons faltan 9 unidades en el local.'));
        $this->assertSame(
            'De Lekons faltan 9 unidades. Me corrijo: eran 8 en el depósito.',
            CifrasDeArticulosIaHelper::sin_correccion_de_un_borrador('De Lekons faltan 9 unidades. Me corrijo: eran 8 en el depósito.'),
            'Sólo al comienzo.'
        );
    }

    /**
     * 🔴 CA14 (el caso real): una cifra sin respaldo («23.356 unidades») dispara el reintento por cifras; el reintento
     * consulta `consultar_faltantes` y el modelo abre con «Corrijo lo que dije antes: de Lekons faltan 9 unidades…».
     * La persona nunca vio el borrador: no lee «Corrijo lo que dije antes» y sí «…faltan 9 unidades en el local».
     *
     * @test
     */
    public function sin_corrijo_tras_el_reintento()
    {
        $this->el_modelo_contesta([
            $this->end_turn('Hay un faltante de 23.356 unidades de Lekons en el local.'),
            $this->consulta_de_faltantes(),
            $this->end_turn('Corrijo lo que dije antes: de Lekons faltan 9 unidades en el local.'),
        ]);

        list($conversation, $assistant) = $this->conversacion('¿Qué me falta de Lekons en el local?');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(3, $this->bodies_enviados(), 'Borrador + consulta del reintento + respuesta: el reintento por cifras ocurrió.');
        $this->assertStringNotContainsString('Corrijo lo que dije antes', $texto, 'El borrador nunca llegó a la persona: no hay nada que corregir.');
        $this->assertStringContainsString('faltan 9 unidades en el local', $texto, 'La respuesta verificada se conserva.');
        $this->assertStringNotContainsString('23.356', $texto);
    }

    /**
     * Lo mismo con la apertura como oración propia («Me corrijo. De Lekons faltan…»): la persona lee sólo la respuesta.
     *
     * @test
     */
    public function sin_corrijo_tras_el_reintento_en_otra_oracion()
    {
        $this->el_modelo_contesta([
            $this->end_turn('Hay un faltante de 23.356 unidades de Lekons en el local.'),
            $this->consulta_de_faltantes(),
            $this->end_turn('Me corrijo. De Lekons faltan 9 unidades en el local.'),
        ]);

        list($conversation, $assistant) = $this->conversacion('¿Qué me falta de Lekons en el local?');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertCount(3, $this->bodies_enviados());
        $this->assertSame('De Lekons faltan 9 unidades en el local.', $texto);
    }

    /**
     * Guardián (verde hoy y después): SIN reintento por cifras, una corrección real de algo que la persona sí vio sigue
     * permitida («Me corrijo: …» llega intacto).
     *
     * @test
     */
    public function sin_reintento_la_correccion_llega_intacta()
    {
        $texto_del_modelo = 'Me corrijo: el cliente de esa venta es Pérez, no López.';

        $this->el_modelo_contesta([$this->end_turn($texto_del_modelo)]);

        list($conversation, $assistant) = $this->conversacion('¿De quién es la venta 12?');

        $texto = (new AsistenteIaService())->responder($conversation, $assistant);

        $this->assertSame($texto_del_modelo, $texto);
        $this->assertCount(1, $this->bodies_enviados());
    }
}
