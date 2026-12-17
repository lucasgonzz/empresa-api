<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\ConfianzaDelAgenteIaHelper;
use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\Provider;
use App\Models\User;
use App\Services\AsistenteIa\HerramientasDeCarga;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Tests\EmpresaTestCase;
use Tests\Feature\AgentesIa\OtorgaAgentesIa;

/**
 * Misión asistente-diario-20261217: cruce A9 (código exacto primero) × B1 (compra con artículos). Cuando dos artículos tienen EXACTAMENTE el
 * código dictado, la pregunta de la venta (resolver_articulo) traía esos dos y la compra la descartaba para buscar de nuevo por CONTENIDO entre
 * los del proveedor: ofrecía sólo los de relleno, armaba la tarjeta con «broca 80007 larga» sin preguntar, o preguntaba por el equivocado.
 *
 * Regla: si hubo coincidencias exactas (de código o de nombre), el proveedor SÓLO desempata entre ESAS opciones (si una sola es suya, ésa);
 * si no desempata, la pregunta ofrece ésas. La búsqueda por contenido entre los del proveedor queda para cuando no hubo ninguna exacta.
 *
 * Nombres inventados con prefijo «zz-w1715». Sin red. PHP 7.4.
 *
 * @group chat-ia
 */
class W17_15_Compra_con_codigo_exacto_Test extends EmpresaTestCase
{
    use OtorgaAgentesIa;

    const PROVEEDOR = 'zz-w1715 PINTURAS DEL SUR SRL';

    /** @var User */
    protected $dueno;

    /** @var Provider */
    protected $proveedor;

    /** @var Provider */
    protected $otro;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.deepseek.api_key' => 'clave-de-prueba-w1715']);

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->first();
        $this->otorgar_agentes_ia($this->dueno);

        User::where('id', $this->dueno->id)->update(['agente_confianza' => ConfianzaDelAgenteIaHelper::CAUTELOSO]);
        $this->dueno = User::find($this->dueno->id);
        $this->dueno->load('extencions');

        $this->proveedor = $this->proveedor_nuevo(self::PROVEEDOR);
        $this->otro      = $this->proveedor_nuevo('zz-w1715 OTRA DISTRIBUIDORA SA');

        Auth::forgetGuards();
        $this->actingAs($this->dueno, 'web');
    }

    // ---------------------------------------------------------------------------------- helpers

    /**
     * @param  string  $nombre
     * @return Provider
     */
    protected function proveedor_nuevo($nombre)
    {
        $proveedor = Provider::create(['user_id' => $this->dueno->id, 'name' => $nombre]);

        CreditAccountHelper::crear_credit_accounts('provider', $proveedor->id, $this->dueno->id);

        return $proveedor;
    }

    /**
     * Un artículo activo con nombre, código de barras y proveedor dados.
     *
     * @param  string  $nombre
     * @param  string|null  $codigo
     * @param  Provider  $proveedor
     * @return Article
     */
    protected function articulo_de($nombre, $codigo, Provider $proveedor)
    {
        $articulo = Article::create([
            'name'        => $nombre,
            'user_id'     => $this->dueno->id,
            'status'      => 'active',
            'cost'        => 500,
            'final_price' => 1000,
            'stock'       => 7,
            'iva_id'      => 2,
            'bar_code'    => $codigo,
            'provider_id' => $proveedor->id,
        ]);

        $articulo->providers()->attach($proveedor->id, ['cost' => 500]);

        return $articulo;
    }

    /**
     * Pide 3 unidades de lo que dice el texto al proveedor de la escena y devuelve [respuesta, conversación].
     *
     * @param  string  $texto
     * @return array{0: array, 1: AiConversation}
     */
    protected function pedir($texto)
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'user', 'contenido' => 'Pedile 3 de ' . $texto . ' a ' . self::PROVEEDOR, 'estado' => 'listo']);

        $assistant = AiMessage::create(['ai_conversation_id' => $conversation->id, 'rol' => 'assistant', 'estado' => 'pendiente', 'acciones_habilitadas' => true]);

        $resultado = HerramientasDeCarga::ejecutar('proponer_compra_con_articulos', [
            'proveedor' => self::PROVEEDOR,
            'items'     => [['articulo' => $texto, 'cantidad' => 3]],
        ], $conversation, $assistant);

        $this->assertFalse($resultado['is_error'], $resultado['content']);

        return [json_decode($resultado['content'], true), $conversation];
    }

    /**
     * Los ids de los artículos que se le ofrecen a la persona en la pregunta.
     *
     * @param  array  $respuesta
     * @return array<int, int>
     */
    protected function ids_ofrecidos(array $respuesta)
    {
        preg_match_all('/"articulo_id":(\d+)/', json_encode($respuesta), $m);

        return array_values(array_unique(array_map('intval', $m[1])));
    }

    // ------------------------------------------------------------------------------------ tests

    /**
     * (a) Dos exactos «80005» del proveedor y cuatro suyos que lo CONTIENEN: la pregunta ofrece los dos exactos, no los de relleno.
     *
     * @test
     */
    public function a_dos_exactos_del_proveedor_y_cuatro_que_lo_contienen_ofrece_los_exactos()
    {
        $uno  = $this->articulo_de('zz-w1715 Tornillo A', '80005', $this->proveedor);
        $dos  = $this->articulo_de('zz-w1715 Tornillo B', '80005', $this->proveedor);

        for ($i = 1; $i <= 4; $i++) {
            $this->articulo_de('zz-w1715 Relleno ' . $i, '9980005' . $i, $this->proveedor);
        }

        list($respuesta, $conversation) = $this->pedir('80005');

        $this->assertFalse(!empty($respuesta['ok']), json_encode($respuesta));
        $this->assertEqualsCanonicalizing([(int) $uno->id, (int) $dos->id], $this->ids_ofrecidos($respuesta), 'Sólo los dos exactos.');
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
    }

    /**
     * (b) Dos exactos «80007» de OTRO proveedor y «broca 80007 larga» del proveedor: se pregunta por los dos exactos; no se arma la tarjeta con
     * la broca sin preguntar.
     *
     * @test
     */
    public function b_dos_exactos_de_otro_proveedor_no_se_reemplazan_por_uno_que_lo_contiene()
    {
        $uno = $this->articulo_de('zz-w1715 Mecha A', '80007', $this->otro);
        $dos = $this->articulo_de('zz-w1715 Mecha B', '80007', $this->otro);
        $this->articulo_de('zz-w1715 broca 80007 larga', 'BR-1', $this->proveedor);

        list($respuesta, $conversation) = $this->pedir('80007');

        $this->assertFalse(!empty($respuesta['ok']), 'No se arma la tarjeta sin preguntar: ' . json_encode($respuesta));
        $this->assertEqualsCanonicalizing([(int) $uno->id, (int) $dos->id], $this->ids_ofrecidos($respuesta));
        $this->assertSame(0, AiMessageAction::where('ai_conversation_id', $conversation->id)->count());
    }

    /**
     * (c) Dos exactos «80006» ajenos y uno del proveedor que lo contiene: se pregunta por los exactos, no sólo por el que contiene.
     *
     * @test
     */
    public function c_dos_exactos_ajenos_y_uno_del_proveedor_que_lo_contiene_pregunta_por_los_exactos()
    {
        $uno = $this->articulo_de('zz-w1715 Disco A', '80006', $this->otro);
        $dos = $this->articulo_de('zz-w1715 Disco B', '80006', $this->otro);
        $this->articulo_de('zz-w1715 Disco C', '980006', $this->proveedor);

        list($respuesta) = $this->pedir('80006');

        $this->assertFalse(!empty($respuesta['ok']), json_encode($respuesta));
        $this->assertEqualsCanonicalizing([(int) $uno->id, (int) $dos->id], $this->ids_ofrecidos($respuesta));
    }

    /**
     * (d, ya anda) Dos exactos y UNO solo es del proveedor: se toma ése.
     *
     * @test
     */
    public function d_dos_exactos_y_uno_solo_del_proveedor_se_toma_ese()
    {
        $suyo = $this->articulo_de('zz-w1715 Cinta A', '80008', $this->proveedor);
        $this->articulo_de('zz-w1715 Cinta B', '80008', $this->otro);

        list($respuesta, $conversation) = $this->pedir('80008');

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));
        $this->assertStringContainsString($suyo->name, json_encode(AiMessageAction::where('ai_conversation_id', $conversation->id)->firstOrFail()->presentacion, JSON_UNESCAPED_UNICODE));
    }

    /**
     * (e, ya anda) El nombre exacto de uno es el código de OTRO y ninguno es del proveedor: se pregunta con los dos.
     *
     * @test
     */
    public function e_nombre_exacto_de_uno_y_codigo_de_otro_sin_ser_del_proveedor_pregunta_con_los_dos()
    {
        $por_nombre = $this->articulo_de('80009', null, $this->otro);
        $por_codigo = $this->articulo_de('zz-w1715 Lija', '80009', $this->otro);

        list($respuesta) = $this->pedir('80009');

        $this->assertFalse(!empty($respuesta['ok']), json_encode($respuesta));
        $this->assertEqualsCanonicalizing([(int) $por_nombre->id, (int) $por_codigo->id], $this->ids_ofrecidos($respuesta));
    }
}
