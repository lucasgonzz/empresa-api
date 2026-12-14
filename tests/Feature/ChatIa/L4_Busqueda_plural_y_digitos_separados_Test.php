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
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261211 (L4 y K6) — probar variantes antes de decir que un artículo no existe.
 *
 * 🔴 LOS DOS CASOS REALES:
 *  - L4 (San Cayetano, conversación 67, mensajes 149-152): el dueño pidió ajustar el stock de «ADOBES» y el asistente dijo «no hay
 *    ninguno con nombre ADOBES» con «ADOBE» y «ADOBE CEMENTO» en el catálogo (con «Adobe» había salido en el acto): el plural no
 *    es substring del singular, así que no había candidato único y la comparación exacta tampoco igualaba plural con singular.
 *  - K6 (conversación del 10/12): «619» no encontró «PIEDRAS 6/19»: un número suelto se buscaba tal cual y el nombre lo tiene
 *    partido por la barra (también por «-», «.» o espacio).
 *
 * Lo que fija este archivo:
 *  - CA12: el ajuste de stock con «ADOBES» elige «ADOBE» (no «ADOBE CEMENTO») y arma la tarjeta;
 *  - CA13: «piedra 619» encuentra «PIEDRAS 6/19» (y las variantes 6-19, 6.19, 6 19); un «619» solo lo toma si es el único; entre
 *    «6/19» y «6/190» elige «6/19»;
 *  - CA14: «619» NO encuentra un artículo cuyo único número es «61» o «1961».
 *
 * Nada sale a la red. PHP 7.4.
 *
 * @group chat-ia
 */
class L4_Busqueda_plural_y_digitos_separados_Test extends EmpresaTestCase
{
    /** Marca que se le agrega a los nombres del fixture para no chocar con el catálogo sembrado. */
    const MARCA = 'ZZL4';

    /** @var User */
    protected $dueno;

    /** @var string|null */
    protected $confianza_original = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba-l4']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        $this->confianza_original = $this->dueno->agente_confianza;

        $extencion = (ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']));
        $this->dueno->extencions()->syncWithoutDetaching([$extencion->id]);

        User::where('id', $this->dueno->id)->update(['agente_confianza' => 'cauteloso']);

        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');
    }

    protected function tearDown(): void
    {
        User::where('id', $this->dueno->id)->update(['agente_confianza' => $this->confianza_original]);

        parent::tearDown();
    }

    /** Un artículo activo del dueño. */
    protected function crear_articulo($nombre)
    {
        return Article::create([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'final_price' => 1000,
            'cost'        => 500,
            'stock'       => 10,
            'iva_id'      => 2,
        ]);
    }

    /** Una conversación del dueño con el pedido y el assistant pendiente. */
    protected function conversacion($pedido)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => $pedido, 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        return [$conversation, $assistant];
    }

    /**
     * Pide un ajuste de stock (+1) sobre el artículo dicho y devuelve el id del artículo de la tarjeta, o null si no se armó.
     *
     * @param  string  $dicho
     * @return array{0: int|null, 1: string}  [article_id de la tarjeta o null, la respuesta cruda]
     */
    protected function articulo_de_la_tarjeta($dicho)
    {
        list($conversation, $assistant) = $this->conversacion('Sumale 1 a ' . $dicho);

        $resultado = HerramientasDeCarga::ejecutar('proponer_stock_en_deposito', ['articulo' => $dicho, 'cantidad' => 1, 'modo' => 'sumar'], $conversation, $assistant);

        $respuesta = json_decode($resultado['content'], true);

        if (empty($respuesta['ok'])) {
            return [null, (string) $resultado['content']];
        }

        $accion = AiMessageAction::find($respuesta['tarjeta_id']);

        return [(int) $accion->datos['esperado']['article_id'], (string) $resultado['content']];
    }

    /** Los nombres que devuelve la consulta de stock para un texto. */
    protected function encontrados($dicho)
    {
        $nombres = [];

        foreach (ConsultasSistemaIaHelper::stock_de_articulos($this->dueno->id, $dicho) as $fila) {
            $nombres[] = $fila['nombre'];
        }

        return $nombres;
    }

    /**
     * 🔴 CA12 — «ADOBES» elige «ADOBE» (no «ADOBE CEMENTO») y arma la tarjeta de stock sobre su id, en vez de «a cuál de estos».
     *
     * @test
     */
    public function ca12_el_plural_elige_el_articulo_en_singular()
    {
        $adobe   = $this->crear_articulo('ADOBE ' . self::MARCA);
        $cemento = $this->crear_articulo('ADOBE CEMENTO ' . self::MARCA);

        list($article_id, $crudo) = $this->articulo_de_la_tarjeta('ADOBES ' . self::MARCA);

        $this->assertNotNull($article_id, 'La tarjeta tenía que armarse con «ADOBES»: ' . $crudo);
        $this->assertSame((int) $adobe->id, $article_id, 'Elige «ADOBE», no «ADOBE CEMENTO».');
        $this->assertNotSame((int) $cemento->id, $article_id);
    }

    /**
     * 🔴 CA12 (unitario) — `mismo_nombre_salvo_plural` iguala palabra por palabra salvo la «s» / «es» del final.
     *
     * @test
     */
    public function ca12_mismo_nombre_salvo_plural()
    {
        $this->assertTrue(BusquedaPorPalabrasIaHelper::mismo_nombre_salvo_plural('ADOBE', 'ADOBES'));
        $this->assertTrue(BusquedaPorPalabrasIaHelper::mismo_nombre_salvo_plural('ADOBES', 'ADOBE'));
        $this->assertTrue(BusquedaPorPalabrasIaHelper::mismo_nombre_salvo_plural('MARTILLO TRAMONTINA', 'martillos tramontina'));
        $this->assertFalse(BusquedaPorPalabrasIaHelper::mismo_nombre_salvo_plural('ADOBE CEMENTO', 'ADOBES'));
        $this->assertFalse(BusquedaPorPalabrasIaHelper::mismo_nombre_salvo_plural('LADRILLO', 'ADOBES'));
    }

    /**
     * 🔴 CA13 — «piedra 619» encuentra «PIEDRAS 6/19» en la consulta de stock, y con las variantes del nombre (6-19, 6.19, 6 19).
     *
     * @test
     */
    public function ca13_un_numero_pegado_encuentra_el_que_tiene_separadores()
    {
        foreach (['6/19', '6-19', '6.19', '6 19'] as $variante) {

            $articulo = $this->crear_articulo('PIEDRAS ' . $variante . ' ' . self::MARCA);

            $this->assertContains($articulo->name, $this->encontrados('piedra 619'), '«piedra 619» tiene que encontrar «' . $articulo->name . '».');

            $articulo->forceDelete();
        }
    }

    /**
     * 🔴 CA13 — Resolver un solo artículo con «619» (tarjeta de stock): lo toma si es el único con ese número; entre «6/19» y «6/190»
     * elige «6/19» (no «6/190»).
     *
     * @test
     */
    public function ca13_el_resolver_toma_el_unico_y_entre_619_y_6190_elige_el_justo()
    {
        $justo = $this->crear_articulo('PIEDRAS 6/19 ' . self::MARCA);

        list($article_id, $crudo) = $this->articulo_de_la_tarjeta('619');

        $this->assertSame((int) $justo->id, $article_id, 'Con un solo candidato «619» alcanza: ' . $crudo);

        $mas_largo = $this->crear_articulo('PIEDRAS 6/190 ' . self::MARCA);

        list($article_id_b, $crudo_b) = $this->articulo_de_la_tarjeta('619');

        $this->assertSame((int) $justo->id, $article_id_b, 'Entre 6/19 y 6/190 elige 6/19: ' . $crudo_b);
        $this->assertNotSame((int) $mas_largo->id, $article_id_b);
    }

    /**
     * 🔴 CA13 (unitario) — `es_seguro`: «619» es un token entero de «PIEDRAS 6/19» sin los separadores, pero no de «6/190» ni de «61».
     *
     * @test
     */
    public function ca13_es_seguro_con_digitos_separados()
    {
        $this->assertTrue(BusquedaPorPalabrasIaHelper::es_seguro('PIEDRAS 6/19', '619'));
        $this->assertFalse(BusquedaPorPalabrasIaHelper::es_seguro('PIEDRAS 6/190', '619'));
        $this->assertFalse(BusquedaPorPalabrasIaHelper::es_seguro('PIEDRAS 61', '619'));
    }

    /**
     * CA14 (sin falsos positivos, hoy ya pasa) — «619» no encuentra un artículo cuyo único número es «61» o «1961». Se exige primero
     * que «619» sí encuentre el «6/19» para que el contraste no pase por no estar implementada la búsqueda.
     *
     * @test
     */
    public function ca14_un_numero_suelto_no_encuentra_cualquier_cosa_con_digitos_parecidos()
    {
        $justo   = $this->crear_articulo('PIEDRAS 6/19 ' . self::MARCA);
        $sesenta = $this->crear_articulo('PIEDRAS 61 ' . self::MARCA);
        $anio    = $this->crear_articulo('PIEDRAS 1961 ' . self::MARCA);

        $encontrados = $this->encontrados('619');

        $this->assertContains($justo->name, $encontrados, 'Primero: «619» encuentra «6/19».');
        $this->assertNotContains($sesenta->name, $encontrados);
        $this->assertNotContains($anio->name, $encontrados);
    }
}
