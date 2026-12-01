<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\BusquedaPorPalabrasIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261201 (P2, CA6 a CA9): un código numérico dictado partido por espacios o puntos
 * («58 786», «58.786») se busca también junto («58786») en el código de proveedor, el código propio (sku) y el
 * de barras, antes de decir que el artículo no existe.
 *
 * 🔴 EL CASO REAL (Ferre Total, WhatsApp): «costo real de 58 786 […]» → «No encontré ningún artículo con ese
 * código». El dueño dicta los números como los lee («cincuenta y ocho setecientos ochenta y seis») y el sistema
 * los tiene pegados, o con un guion («58-786»). La búsqueda de la frase entera sólo probaba «58 786» tal cual.
 *
 * Fixtures sintéticos (sufijo «P221»):
 *   A «Disco Zeta corte fino P221»  provider_code «58-786»
 *   B «Llave Zeta francesa P221»    sku «58786»
 *   C «Mecha Zeta P221»             bar_code «7791234558786» (contiene 58786 PEGADO a otros dígitos: no es el código)
 *   D «Tornillo 2 10 P221»          el «2 10» está en el NOMBRE (una medida: no es un código partido)
 *
 * Lo que NO tiene que romperse: las medidas y cantidades («2 10», «60 x 60», «x 5 lts»), `compacto()` (U216 CA14) y
 * que las palabras sueltas no se busquen en los códigos (test 69).
 *
 * IMPORTANTE (PHP 7.4): sin match, sin str_contains, sin nullsafe, sin argumentos nombrados, sin union types ni enum.
 *
 * @group chat-ia
 */
class U221_Codigo_numerico_partido_por_espacios_Test extends EmpresaTestCase
{
    /** @var User */
    protected $dueno;

    /** @var string|null */
    protected $confianza_original = null;

    /** @var array<string, Article> Los artículos del fixture, por letra. */
    protected $articulos = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => 'clave-de-prueba-u221']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        $this->confianza_original = $this->dueno->agente_confianza;

        $extencion = (ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']));
        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);

        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso']);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');

        $this->articulos['A'] = $this->crear_articulo('Disco Zeta corte fino P221', ['provider_code' => '58-786']);
        $this->articulos['B'] = $this->crear_articulo('Llave Zeta francesa P221', ['sku' => '58786']);
        $this->articulos['C'] = $this->crear_articulo('Mecha Zeta P221', ['bar_code' => '7791234558786']);
        $this->articulos['D'] = $this->crear_articulo('Tornillo 2 10 P221');
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_original]);

        parent::tearDown();
    }

    /**
     * Artículo del fixture, con stock y precio.
     *
     * @param  string  $nombre
     * @param  array  $extra  Columnas de código (provider_code, sku, bar_code).
     * @return Article
     */
    protected function crear_articulo($nombre, array $extra = [])
    {
        return Article::create(array_merge([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'price'       => 1000,
            'final_price' => 1000,
            'cost'        => 500,
            'stock'       => 5,
            'iva_id'      => 2,
        ], $extra));
    }

    /**
     * Los nombres del fixture que devolvió la consulta de stock, en el orden en que vinieron.
     *
     * @param  string  $busqueda
     * @return array<int, string>
     */
    protected function encontrados($busqueda)
    {
        $propios = array_map(function ($articulo) {
            return $articulo->name;
        }, $this->articulos);

        $nombres = [];

        foreach (ConsultasSistemaIaHelper::stock_de_articulos($this->dueno->id, $busqueda) as $fila) {

            if (in_array($fila['nombre'], $propios, true)) {
                $nombres[] = $fila['nombre'];
            }
        }

        return $nombres;
    }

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

    // ---------------------------------------------------------------------
    // CA6 — la consulta de stock
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA6: «58 786» y «58.786» encuentran A (código de proveedor «58-786») y B (sku «58786»). C tiene «58786»
     * pegado a otros dígitos del código de barras: no es ese código, y si aparece va después de A y de B (orden
     * por frase). Hoy las dos búsquedas devuelven vacío.
     *
     * @test
     */
    public function el_numero_partido_encuentra_codigo_de_proveedor_y_sku()
    {
        $A = $this->articulos['A']->name;
        $B = $this->articulos['B']->name;
        $C = $this->articulos['C']->name;

        foreach (['58 786', '58.786'] as $dicho) {

            $encontrados = $this->encontrados($dicho);

            $this->assertContains($A, $encontrados, '«' . $dicho . '» tiene que encontrar el código de proveedor «58-786».');
            $this->assertContains($B, $encontrados, '«' . $dicho . '» tiene que encontrar el sku «58786».');

            if (in_array($C, $encontrados, true)) {

                $this->assertLessThan(array_search($C, $encontrados, true), array_search($A, $encontrados, true), 'A va antes que C.');
                $this->assertLessThan(array_search($C, $encontrados, true), array_search($B, $encontrados, true), 'B va antes que C.');
            }
        }
    }

    // ---------------------------------------------------------------------
    // CA7 — el resolver de un solo artículo
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA7: `proponer_stock_en_deposito` con `articulo: '58 786'` arma la tarjeta sobre A o B (los dos tienen el
     * código con borde): el resolver ya no dice «no encontré». Con sólo A en la base (B y C fuera), la tarjeta es
     * sobre A.
     *
     * @test
     */
    public function el_resolver_no_dice_que_no_existe()
    {
        list($conversation, $assistant) = $this->conversacion('Sumale 1 al 58 786');

        $resultado = HerramientasDeCarga::ejecutar('proponer_stock_en_deposito', ['articulo' => '58 786', 'cantidad' => 1, 'modo' => 'sumar'], $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], $resultado['content']);

        $respuesta = json_decode($resultado['content'], true);

        $this->assertTrue(!empty($respuesta['ok']), 'La tarjeta tenía que armarse con «58 786»: ' . $resultado['content']);

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertContains((int) $accion->datos['esperado']['article_id'], [(int) $this->articulos['A']->id, (int) $this->articulos['B']->id], 'La tarjeta va sobre A o B.');

        // Con sólo A en la base, la tarjeta es sobre A.
        Article::whereIn('id', [$this->articulos['B']->id, $this->articulos['C']->id])->forceDelete();

        list($conversation, $assistant) = $this->conversacion('Sumale 1 al 58 786');

        $resultado = HerramientasDeCarga::ejecutar('proponer_stock_en_deposito', ['articulo' => '58 786', 'cantidad' => 1, 'modo' => 'sumar'], $conversation, $assistant);

        $respuesta = json_decode($resultado['content'], true);

        $this->assertTrue(!empty($respuesta['ok']), 'Con sólo A también: ' . $resultado['content']);

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        $this->assertSame((int) $this->articulos['A']->id, (int) $accion->datos['esperado']['article_id'], 'Con sólo A en la base, la tarjeta va sobre A.');
    }

    // ---------------------------------------------------------------------
    // CA8 — sólo los códigos, no las medidas
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA8: `numero_partido()` junta los dígitos de un código dictado y devuelve null para todo lo demás
     * (medidas, cantidades, fracciones, decimales, frases, un solo grupo). `compacto('25')` sigue siendo null
     * (U216 CA14) y «2 10» sigue encontrando el artículo D por sus palabras.
     *
     * @test
     */
    public function numero_partido_solo_para_codigos()
    {
        $this->assertTrue(method_exists(BusquedaPorPalabrasIaHelper::class, 'numero_partido'), 'Falta BusquedaPorPalabrasIaHelper::numero_partido().');

        $this->assertSame('58786', BusquedaPorPalabrasIaHelper::numero_partido('58 786'));
        $this->assertSame('58786', BusquedaPorPalabrasIaHelper::numero_partido('58.786'));
        $this->assertSame('12345678', BusquedaPorPalabrasIaHelper::numero_partido('12 345 678'));

        foreach (['2 10', '60 x 60', 'x 5 lts', '1/2 3/4', '2.5', '58786', 'pintura 58 786', '2 1000'] as $no_es_un_codigo_partido) {
            $this->assertNull(BusquedaPorPalabrasIaHelper::numero_partido($no_es_un_codigo_partido), '«' . $no_es_un_codigo_partido . '» no es un código partido.');
        }

        // Regresión (U216 CA14): el compacto de un número suelto sigue sin existir.
        $this->assertNull(BusquedaPorPalabrasIaHelper::compacto('25'));

        // «2 10» es una medida del nombre del artículo D: se sigue encontrando por palabras.
        $this->assertContains($this->articulos['D']->name, $this->encontrados('2 10'), '«2 10» sigue encontrando el tornillo por su nombre.');
    }

    // ---------------------------------------------------------------------
    // CA9 — rendimiento
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA9: con 20.000 artículos de relleno, buscar «58 786» encuentra A en menos de 2 segundos. Imprime el
     * tiempo medido (el molde de U216 CA15 mide 0,054 s para «QB202»). Hoy no lo encuentra.
     *
     * @test
     */
    public function veinte_mil_articulos_en_tiempo_acotado()
    {
        for ($lote = 0; $lote < 20; $lote++) {

            $filas = [];

            for ($i = 0; $i < 1000; $i++) {

                $numero = $lote * 1000 + $i;

                $filas[] = [
                    'name'          => 'Relleno U221 número ' . $numero . ' con descripción larga de ejemplo',
                    'user_id'       => $this->dueno->id,
                    'status'        => 'active',
                    'provider_code' => 'RL-' . $numero,
                    'price'         => 100,
                    'final_price'   => 100,
                    'stock'         => 1,
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ];
            }

            DB::table('articles')->insert($filas);
        }

        $inicio = microtime(true);

        $nombres = $this->encontrados('58 786');

        $segundos = microtime(true) - $inicio;

        fwrite(STDERR, "\n[U221 CA9] «58 786» con 20.000 artículos: " . round($segundos, 3) . " s\n");

        $this->assertContains($this->articulos['A']->name, $nombres, '«58 786» tiene que encontrar A aun con 20.000 artículos.');
        $this->assertLessThan(2.0, $segundos, 'La búsqueda con 20.000 artículos tardó ' . round($segundos, 2) . ' s.');
    }
}
