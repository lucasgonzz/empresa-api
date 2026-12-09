<?php

namespace Tests\Feature\ChatIa;

use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeAccionesDePantallaIaHelper as Catalogo;
use App\Http\Controllers\Helpers\asistente_ia\ConfianzaDelAgenteIaHelper;
use App\Models\AiConversation;
use App\Models\AiMessageAction;
use App\Models\Article;
use App\Models\PromocionVinoteca;
use App\Models\User;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261209, ronda 2 (U280, J4): la promo que arma el asistente sale en la tienda (online = 1) como la que arma la pantalla; el dueño puede pedir que no salga.
 *
 * @group chat-ia
 */
class U280_Promo_de_vinoteca_sale_en_la_tienda_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    /** @var Article Malbec: stock 12, costo 1.000. */
    protected $malbec;

    /** @var Article Cabernet: stock 6, costo 2.000. */
    protected $cabernet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();

        $this->dar_extension('vinoteca');

        Catalogo::olvidar();

        // Modo «resuelto»: el default del negocio nuevo es otro y los tests de la confirmación parten de una tarjeta; «directo» se prueba aparte.
        $this->dueno->agente_confianza = ConfianzaDelAgenteIaHelper::RESUELTO;
        $this->dueno->save();

        $this->malbec   = $this->articulo_de_vinoteca('Malbec U280', 12, 1000);
        $this->cabernet = $this->articulo_de_vinoteca('Cabernet U280', 6, 2000);
    }

    /**
     * Un artículo activo del dueño dado con el stock y el costo EXACTOS.
     *
     * @param  string  $nombre
     * @param  float  $stock
     * @param  float  $costo
     * @param  int|null  $owner_id
     * @return Article
     */
    protected function articulo_de_vinoteca($nombre, $stock, $costo, $owner_id = null)
    {
        $articulo = Article::create(['name' => $nombre, 'user_id' => is_null($owner_id) ? $this->dueno->id : $owner_id, 'status' => 'active']);

        DB::table('articles')->where('id', $articulo->id)->update(['stock' => $stock, 'cost' => $costo, 'final_price' => $costo * 2]);

        return $articulo->fresh();
    }

    /**
     * El cuerpo del pedido del caso (Mix Alta Gama: 2× Malbec y 1× Cabernet por promo, 3 promos, a $69.000).
     *
     * @param  array  $cambios
     * @return array
     */
    protected function cuerpo_del_mix(array $cambios = [])
    {
        return array_merge([
            'name'               => 'Mix Alta Gama',
            'final_price'        => 69000,
            'cantidad_de_promos' => 3,
            'articulos'          => [
                ['id' => $this->malbec->id, 'unidades_por_promo' => 2],
                ['id' => $this->cabernet->id, 'unidades_por_promo' => 1],
            ],
        ], $cambios);
    }

    /**
     * Propone la alta de la promo por la herramienta real y devuelve lo que ve el modelo.
     *
     * @param  array  $cuerpo
     * @param  AiConversation|null  $conversation
     * @return array{0: array, 1: AiConversation, 2: \App\Models\AiMessage}
     */
    protected function proponer(array $cuerpo, $conversation = null)
    {
        list($conversation, $assistant) = $this->vuelta('armá una promoción Mix Alta Gama', $conversation, null);

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u277_' . uniqid(),
            'name'  => 'proponer_accion_de_pantalla',
            // La descripción NO es el título que se espera: el título «Crear promo <nombre>» lo arma el sistema.
            'input' => ['metodo' => 'POST', 'ruta' => 'api/promocion-vinoteca', 'cuerpo' => $cuerpo, 'descripcion' => 'Armar la promo que pidió'],
        ]], $conversation, $assistant);

        $this->assertArrayNotHasKey('is_error', $resultados[0], $resultados[0]['content']);

        return [json_decode($resultados[0]['content'], true), $conversation, $assistant];
    }

    /**
     * Confirma la tarjeta por el endpoint de la pantalla (el mensaje pasa a listo antes).
     *
     * @param  AiConversation  $conversation
     * @param  \App\Models\AiMessage  $assistant
     * @param  int  $tarjeta_id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function confirmar($conversation, $assistant, $tarjeta_id)
    {
        $assistant->contenido = 'Te dejé la tarjeta para confirmar.';
        $assistant->estado = 'listo';
        $assistant->save();

        $this->actuar_como($this->dueno);

        return $this->postJson('api/ai-conversations/' . $conversation->id . '/acciones/' . $tarjeta_id . '/confirmar');
    }

    /**
     * El texto que ve la persona de una tarjeta (la respuesta al modelo y la presentación), para buscar frases sin atarse a la clave.
     *
     * @param  array  $respuesta
     * @return string
     */
    protected function texto_de_la_tarjeta(array $respuesta)
    {
        $tarjeta = AiMessageAction::find($respuesta['tarjeta_id']);

        return json_encode([$respuesta, $tarjeta->presentacion], JSON_UNESCAPED_UNICODE);
    }

    /**
     * 🔴 La promo creada desde el chat queda con `online = 1` (la pantalla la manda así) y la tarjeta lo dice. Hoy queda NULL y no sale en la tienda.
     *
     * @test
     */
    public function test_la_promo_sale_en_la_tienda_por_defecto_y_la_tarjeta_lo_dice()
    {
        list($respuesta, $conversation, $assistant) = $this->proponer($this->cuerpo_del_mix());

        $this->assertNotFalse(strpos($this->texto_de_la_tarjeta($respuesta), 'Sale en la tienda'), 'La tarjeta dice que sale en la tienda: ' . $this->texto_de_la_tarjeta($respuesta));

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $promo = PromocionVinoteca::where('user_id', $this->dueno->id)->where('name', 'Mix Alta Gama')->first();

        $this->assertNotNull($promo);
        $this->assertSame(1, (int) $promo->online, 'Sale en la tienda: online = 1.');
    }

    /**
     * 🔴 Si el dueño pide que no salga en la tienda (`en_tienda: false`), queda `online = 0` y la tarjeta dice que no sale.
     *
     * @test
     */
    public function test_el_dueno_puede_pedir_que_no_salga_en_la_tienda()
    {
        list($respuesta, $conversation, $assistant) = $this->proponer($this->cuerpo_del_mix(['en_tienda' => false]));

        $this->assertNotFalse(strpos($this->texto_de_la_tarjeta($respuesta), 'Sale en la tienda'), 'La tarjeta lo menciona igual.');
        $this->assertNotFalse(strpos($this->texto_de_la_tarjeta($respuesta), 'no'), 'Y dice que no.');

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $promo = PromocionVinoteca::where('user_id', $this->dueno->id)->where('name', 'Mix Alta Gama')->first();

        $this->assertNotNull($promo);
        $this->assertNotNull($promo->online, 'Un no explícito es 0, no NULL.');
        $this->assertSame(0, (int) $promo->online);
    }
}
