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
 * Misión asistente-diario-20261130 (P4, CA12 a CA15): el asistente encuentra un artículo por su código
 * aunque se escriba sin guiones, con espacios o pegado.
 *
 * 🔴 EL CASO REAL (Pescamayorista, WhatsApp): «CRFB109», «FB206» y «FB202» no encontraban artículos
 * cargados como «CR-FB109», «BT-FB206» o «BT-FB 202». Los fixtures son sintéticos (prefijos «ZZ» y «BT»,
 * letras «QB»).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, ?->, argumentos nombrados, union types ni enum.
 *
 * @group chat-ia
 */
class U216_Busqueda_por_codigo_con_guiones_Test extends EmpresaTestCase
{
    /** @var User */
    protected $dueno;

    /** @var string|null */
    protected $confianza_original = null;

    /** @var array<string, Article> Los cinco artículos del fixture, por letra. */
    protected $articulos = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.api_key' => 'clave-de-prueba-u216']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        $this->confianza_original = $this->dueno->agente_confianza;

        $extencion = (ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']));
        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);

        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso']);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');

        $this->articulos['A'] = $this->articulo_del_fixture('Bolso Pechera Zeta modelo ZZ-QB109', 'ZZ-QB109');
        $this->articulos['B'] = $this->articulo_del_fixture('Bolso Beast BT-QB206');
        $this->articulos['C'] = $this->articulo_del_fixture('Bolso Beast BT-QB 202');
        $this->articulos['D'] = $this->articulo_del_fixture('Bolso Beast BT-QB2020');
        $this->articulos['E'] = $this->articulo_del_fixture('Bolso Zeta Chico cierres Reforzados.', 'ZZ-QB101');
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
     * @param  string|null  $codigo_de_proveedor
     * @return Article
     */
    protected function articulo_del_fixture($nombre, $codigo_de_proveedor = null)
    {
        return Article::create([
            'name'          => $nombre,
            'user_id'       => $this->dueno->id,
            'status'        => 'active',
            'provider_code' => $codigo_de_proveedor,
            'price'         => 1000,
            'final_price'   => 1000,
            'cost'          => 500,
            'stock'         => 5,
            'iva_id'        => 2,
        ]);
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
    // CA12 — la consulta de stock
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA12: el código se encuentra escrito pegado, con guion, con espacio, en minúsculas o a medias, y
     * mezclado con palabras del nombre.
     *
     * @test
     */
    public function el_codigo_se_encuentra_con_o_sin_guiones_y_espacios()
    {
        $A = $this->articulos['A']->name;
        $B = $this->articulos['B']->name;
        $C = $this->articulos['C']->name;
        $D = $this->articulos['D']->name;
        $E = $this->articulos['E']->name;

        $this->assertSame([$A], $this->encontrados('ZZQB109'), 'Pegado.');
        $this->assertSame([$A], $this->encontrados('ZZ-QB 109'), 'Con guion y con espacio.');
        $this->assertSame([$A], $this->encontrados('zz-qb109'), 'En minúsculas.');
        $this->assertSame([$B], $this->encontrados('QB206'), 'El código del nombre sin el prefijo.');
        $this->assertSame([$C, $D], $this->encontrados('QB202'), 'El nombre con espacio y el que lo tiene pegado a otro dígito; el exacto primero.');
        $this->assertContains($C, $this->encontrados('bolso beast QB202'));
        $this->assertSame([$E], $this->encontrados('ZZQB101'), 'El código sólo está en provider_code.');
        $this->assertSame([$E], $this->encontrados('bolso zeta QB101'), 'Palabras del nombre y un código de proveedor.');
    }

    // ---------------------------------------------------------------------
    // CA13 — el resolver de un solo artículo
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA13: el resolver de «proponer_stock_en_deposito» arma la tarjeta sobre el artículo cuyo código es
     * exacto («QB202» es C, no D que lo tiene pegado a otro dígito) y sobre A con «ZZQB109».
     *
     * @test
     */
    public function el_resolver_elige_el_codigo_con_borde()
    {
        foreach ([['QB202', 'C'], ['ZZQB109', 'A']] as $caso) {

            list($conversation, $assistant) = $this->conversacion('Sumale 1 al ' . $caso[0]);

            $resultado = HerramientasDeCarga::ejecutar('proponer_stock_en_deposito', [
                'articulo' => $caso[0],
                'cantidad' => 1,
                'modo'     => 'sumar',
            ], $conversation, $assistant);

            $this->assertFalse($resultado['is_error'], $resultado['content']);

            $respuesta = json_decode($resultado['content'], true);

            $this->assertTrue(!empty($respuesta['ok']), 'La tarjeta tenía que armarse para ' . $caso[0] . ': ' . $resultado['content']);

            $accion = AiMessageAction::find($respuesta['tarjeta_id']);

            $this->assertSame((int) $this->articulos[$caso[1]]->id, (int) $accion->datos['esperado']['article_id'], 'La tarjeta de ' . $caso[0] . ' va sobre ' . $caso[1]);
        }
    }

    // ---------------------------------------------------------------------
    // CA14 — regresión: lo que no es un código
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA14: `compacto()` sólo devuelve algo para un código (1 a 4 letras, 2 o más dígitos, hasta 3 letras
     * de cola); las medidas, los números sueltos y las frases dan null. Y las palabras sueltas siguen sin
     * buscarse en los códigos (test 69).
     *
     * @test
     */
    public function compacto_solo_para_codigos()
    {
        foreach (['4litros', '60x60', '25', 'pinturablanca4litros', '10mm', 'allen'] as $no_es_codigo) {
            $this->assertNull(BusquedaPorPalabrasIaHelper::compacto($no_es_codigo), $no_es_codigo . ' no es un código.');
        }

        foreach (['2.5', 'pintura blanca 4 litros', '4 litros'] as $frase) {
            $this->assertNull(BusquedaPorPalabrasIaHelper::compacto($frase), $frase . ' no es un código.');
        }

        $this->assertSame('crfb109', BusquedaPorPalabrasIaHelper::compacto('CR-FB109'));
        $this->assertSame('crfb109', BusquedaPorPalabrasIaHelper::compacto('crfb109'));
        $this->assertSame('fb202', BusquedaPorPalabrasIaHelper::compacto('FB 202'));
        $this->assertSame('btfb206', BusquedaPorPalabrasIaHelper::compacto('bt-fb206'));

        $this->assertSame([], ConsultasSistemaIaHelper::stock_de_articulos($this->dueno->id, 'zzp69 allen francesa'), 'Las palabras sueltas no se buscan en los códigos (test 69).');
    }

    // ---------------------------------------------------------------------
    // CA15 — rendimiento
    // ---------------------------------------------------------------------

    /**
     * 🔴 CA15: con 20.000 artículos del dueño, buscar «QB202» tarda menos de 2 segundos.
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
                    'name'          => 'Relleno U216 número ' . $numero . ' con descripción larga de ejemplo',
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

        $nombres = $this->encontrados('QB202');

        $segundos = microtime(true) - $inicio;

        fwrite(STDERR, "\n[U216 CA15] «QB202» con 20.000 artículos de relleno: " . round($segundos, 3) . " s\n");

        $this->assertSame([$this->articulos['C']->name, $this->articulos['D']->name], $nombres);
        $this->assertLessThan(2.0, $segundos, 'La búsqueda por código con 20.000 artículos tardó ' . round($segundos, 2) . ' s.');
    }
}
