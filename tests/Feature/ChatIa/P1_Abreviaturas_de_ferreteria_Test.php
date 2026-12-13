<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\BusquedaPorPalabrasIaHelper;
use App\Models\Address;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión asistente-diario-20261213-b (P1) — el asistente entiende las abreviaturas de ferretería y elige el artículo «normal».
 *
 * 🔴 EL CASO REAL (San Cayetano, conversación 75, 3 👎): «ingresar 3000 tornillos auto perforante 14 × 2 pulgadas punta mecha a
 * la sucursal Pje Carmen Frías». El catálogo los tiene cargados como «TORN, AUTOP, P/M MET, VUL, 14X2 (BF)»: ninguna palabra del
 * pedido está en el nombre («tornillo» no es «TORN», «autoperforante» no es «AUTOP», «punta mecha» no es «P/M», «pulgadas» no
 * está) y la búsqueda dio cero candidatos. Además hay una variante «* OFERTA * … PRECIO IND X BULTO CERRADO» y la de 14X2 1/2
 * que comparten la medida «14x2»: no hay por qué preguntar si no se dijo «oferta» ni «1/2».
 *
 * Lo que fija este archivo:
 *  - CA12: la carga de stock encuentra el artículo normal, arma UNA tarjeta con el stock final y avisa cuáles otros parecidos
 *    había (`articulo_elegido`);
 *  - CA13: las palabras del pedido se reducen a las del nombre cargado y «tornillo» no trae «TORNO DE BANCO»;
 *  - CA14 (guardas): con dos normales del mismo tamaño pregunta (las que no son oferta primero) y si el pedido dice «oferta»
 *    toma la oferta de esa medida (no la de 1/2).
 *
 * Todos los artículos de este archivo son del comercio del test (sin red, sin IA). PHP 7.4.
 *
 * @group chat-ia
 * @group asistente-diario-20261213-b
 */
class P1_Abreviaturas_de_ferreteria_Test extends TestCase
{
    use DatabaseTransactions;

    /** El pedido real, con la «×» y las «pulgadas». */
    const PEDIDO = 'tornillos auto perforante 14 × 2 pulgadas punta mecha';

    /** Los nombres reales cargados. */
    const NORMAL      = 'TORN, AUTOP, P/M MET, VUL, 14X2 (BF)';
    const OFERTA      = '* OFERTA * TORN, AUTOP, P/M MET, VUL, 14X2 PRECIO IND X BULTO CERRADO';
    const MEDIO       = 'TORN, AUTOP, P/M MET, VUL, 14X2 1/2 (BF)';
    const OFERTA_MEDIO = '* OFERTA * TORN, AUTOP, P/M MET, VUL, 14X2 1/2 PRECIO IND X BULTO CERRADO';
    const CHAPA       = 'TORNILLO AUTOPERFORANTE CHAPA-MAD. 14x3" C/ARANDELA';
    const TORNO       = 'TORNO DE BANCO 4"';

    /** @var User */
    protected $comercio;

    /** @var Address */
    protected $pje;

    /** @var Address */
    protected $corralon;

    /** @var Article[] */
    protected $articulos = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => null]);

        $this->comercio = User::create([
            'name'             => 'Comercio abreviaturas P1',
            'company_name'     => 'Ferreteria abreviaturas P1',
            'email'            => 'abreviaturas-p1-' . uniqid() . '@test.local',
            'password'         => Hash::make('secret'),
            'agente_confianza' => 'cauteloso',
        ]);

        $extencion = ExtencionEmpresa::where('slug', 'agentes_ia')->first() ?: ExtencionEmpresa::forceCreate(['slug' => 'agentes_ia', 'name' => 'agentes_ia']);
        $this->comercio->extencions()->attach($extencion->id);
        $this->comercio->load('extencions');

        $this->pje      = Address::create(['street' => 'LOCAL PJE CARMEN FRIAS', 'user_id' => $this->comercio->id]);
        $this->corralon = Address::create(['street' => 'CORRALON', 'user_id' => $this->comercio->id]);
    }

    /**
     * Un artículo del comercio sin stock en ningún depósito.
     *
     * @param  string  $nombre
     * @return \App\Models\Article
     */
    protected function articulo($nombre)
    {
        $articulo = Article::create([
            'name'        => $nombre,
            'user_id'     => $this->comercio->id,
            'status'      => 'active',
            'final_price' => 1000,
            'cost'        => 500,
        ]);

        $this->articulos[$nombre] = $articulo;

        return $articulo;
    }

    /**
     * Los artículos del caso real de San Cayetano.
     *
     * @return void
     */
    protected function catalogo_del_caso()
    {
        foreach ([self::NORMAL, self::OFERTA, self::MEDIO, self::OFERTA_MEDIO, self::CHAPA, self::TORNO] as $nombre) {

            $this->articulo($nombre);
        }
    }

    /**
     * proponer_stock_en_deposito por el despacho real: [respuesta decodificada, conversación].
     *
     * @param  array  $input
     * @return array
     */
    protected function proponer_stock(array $input)
    {
        $conversation = AiConversation::create(['user_id' => $this->comercio->id, 'auth_user_id' => $this->comercio->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Ingresá tornillos', 'estado' => 'listo']);

        $assistant = AiMessage::create([
            'ai_conversation_id'   => $conversation->id,
            'rol'                  => 'assistant',
            'estado'               => 'pendiente',
            'acciones_habilitadas' => true,
        ]);

        $resultado = HerramientasDeCarga::ejecutar('proponer_stock_en_deposito', $input, $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], 'Falla técnica: ' . $resultado['content']);

        return [json_decode($resultado['content'], true), $conversation];
    }

    /**
     * CA12 — El pedido real: una tarjeta con el artículo normal, stock final 3000 en Pje y el aviso de los otros parecidos.
     *
     * @test
     */
    public function ca12_el_pedido_real_arma_la_tarjeta_del_articulo_normal_y_avisa_los_parecidos()
    {
        $this->catalogo_del_caso();

        list($respuesta, $conversation) = $this->proponer_stock([
            'articulo' => self::PEDIDO,
            'deposito' => 'Pje Carmen Frías',
            'modo'     => 'sumar',
            'cantidad' => 3000,
        ]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $tarjetas = AiMessageAction::where('ai_conversation_id', $conversation->id)->get();

        $this->assertCount(1, $tarjetas, 'UNA tarjeta.');
        $this->assertSame(AiMessageAction::TIPO_STOCK_DEPOSITO, $tarjetas[0]->tipo);

        $esperado = $tarjetas[0]->datos['esperado'];

        $this->assertSame((int) $this->articulos[self::NORMAL]->id, (int) $esperado['article_id'], 'Es el artículo normal, no la oferta ni el de 1/2.');
        $this->assertSame((int) $this->pje->id, (int) $esperado['address_id']);
        $this->assertEqualsWithDelta(3000, (float) $esperado['final'], 0.01, 'Stock final 3000 en Pje (venía sin stock).');

        $this->assertArrayHasKey('articulo_elegido', $respuesta, 'Tiene que decir qué artículo tomó entre los parecidos.');
        $this->assertSame(self::NORMAL, $respuesta['articulo_elegido']['nombre']);
        $this->assertContains(self::OFERTA, $respuesta['articulo_elegido']['otros_parecidos']);
        $this->assertContains(self::MEDIO, $respuesta['articulo_elegido']['otros_parecidos']);
    }

    /**
     * CA13 — Las palabras del pedido real se reducen a las del nombre cargado.
     *
     * @test
     */
    public function ca13_las_palabras_del_pedido_son_las_del_nombre_cargado()
    {
        $this->assertSame(
            ['tornillo', 'autoperforante', '14x2', 'p/m'],
            BusquedaPorPalabrasIaHelper::palabras(self::PEDIDO)
        );
    }

    /**
     * CA13 — Buscar «tornillo» trae los TORN y los TORNILLO, pero no «TORNO DE BANCO».
     *
     * @test
     */
    public function ca13_tornillo_trae_los_torn_y_no_el_torno_de_banco()
    {
        $this->catalogo_del_caso();

        $nombres = Article::query()
            ->where('user_id', $this->comercio->id)
            ->where(function ($sub) {
                BusquedaPorPalabrasIaHelper::filtrar($sub, 'tornillo', ['name']);
            })
            ->pluck('name')
            ->all();

        sort($nombres);

        $esperados = [self::NORMAL, self::OFERTA, self::MEDIO, self::OFERTA_MEDIO, self::CHAPA];
        sort($esperados);

        $this->assertSame($esperados, $nombres);
        $this->assertNotContains(self::TORNO, $nombres);
    }

    /**
     * CA14 (guarda) — Con dos artículos normales de la misma medida no adivina: pregunta, y las opciones que no son oferta van primero.
     *
     * @test
     */
    public function ca14_con_dos_normales_del_mismo_tamano_pregunta_y_las_no_oferta_van_primero()
    {
        $zinc = 'TORN, AUTOP, P/M MET, VUL, 14X2 (ZINC)';

        foreach ([self::OFERTA, self::NORMAL, $zinc] as $nombre) {

            $this->articulo($nombre);
        }

        list($respuesta, $conversation) = $this->proponer_stock([
            'articulo' => self::PEDIDO,
            'deposito' => 'Pje Carmen Frías',
            'modo'     => 'sumar',
            'cantidad' => 3000,
        ]);

        $this->assertFalse($respuesta['ok'], json_encode($respuesta, JSON_UNESCAPED_UNICODE));
        $this->assertContains('a cuál de estos artículos', $respuesta['faltan']);
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count(), 'Sin tarjeta mientras no se sepa cuál.');

        $opciones = json_encode($respuesta['opciones'], JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('(BF)', $opciones);
        $this->assertStringContainsString('(ZINC)', $opciones);

        // Las dos normales van antes que la oferta (hoy «* OFERTA *» queda primero por orden alfabético).
        $primera_oferta = strpos($opciones, 'OFERTA');

        $this->assertNotFalse(strpos($opciones, '(BF)'));
        $this->assertTrue($primera_oferta === false || strpos($opciones, '(BF)') < $primera_oferta, 'La oferta no va primera.');
        $this->assertTrue($primera_oferta === false || strpos($opciones, '(ZINC)') < $primera_oferta, 'La oferta no va antes que la otra normal.');
    }

    /**
     * CA14 (guarda) — Si el pedido dice «oferta» y «bulto cerrado» toma la oferta de esa medida (14X2, no la de 14X2 1/2).
     *
     * @test
     */
    public function ca14_si_el_pedido_dice_oferta_toma_la_oferta_de_esa_medida()
    {
        $this->catalogo_del_caso();

        list($respuesta, $conversation) = $this->proponer_stock([
            'articulo' => 'oferta tornillo 14x2 bulto cerrado',
            'deposito' => 'Pje Carmen Frías',
            'modo'     => 'sumar',
            'cantidad' => 500,
        ]);

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta, JSON_UNESCAPED_UNICODE));

        $tarjetas = AiMessageAction::where('ai_conversation_id', $conversation->id)->get();

        $this->assertCount(1, $tarjetas);
        $this->assertSame((int) $this->articulos[self::OFERTA]->id, (int) $tarjetas[0]->datos['esperado']['article_id'], 'La oferta de 14X2, no la de 14X2 1/2.');
    }
}
