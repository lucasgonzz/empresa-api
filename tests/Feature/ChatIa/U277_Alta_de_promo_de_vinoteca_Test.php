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
 * Misión asistente-diario-20261209, unidad U277 (J4) — «armá una promoción Mix Alta Gama» desde el chat (vinoteca).
 *
 * 🔴 EL CASO REAL (Truvari, 👎): el dueño pidió «armá una promoción Mix Alta Gama» y el asistente contestó que no podía. La promo
 * de vinoteca (`PromocionVinoteca`, con sus botellas por promo) se crea desde la pantalla con `POST api/promocion-vinoteca`, pero
 * el asistente la trataba como una acción genérica sin indicaciones y el prompt sólo decía que las promos «se consultan».
 *
 * Contrato (CA9, CA10 del PLAN): `proponer_accion_de_pantalla` con `POST api/promocion-vinoteca` y el cuerpo
 * `{name, final_price, cantidad_de_promos, articulos: [{id, unidades_por_promo}]}`:
 *  - deja SIEMPRE tarjeta (también en modo «directo»: descuenta stock), con título «Crear promo <nombre>» y un resumen que dice
 *    cuántas botellas descuenta de cada artículo;
 *  - al confirmar crea UNA promo con el costo por promo y descuenta el stock con el concepto «Creacion de Promocion»; confirmar
 *    dos veces no crea dos;
 *  - sin la extensión `vinoteca`, con un artículo ajeno, sin nombre o con precio ≤ 0 corta sin tarjeta;
 *  - con `vinoteca` el prompt dice que las promos de vinoteca se crean con la acción de pantalla.
 *
 * Nada sale a la red. PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U277_Alta_de_promo_de_vinoteca_Test extends EmpresaTestCase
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

        $this->malbec   = $this->articulo_de_vinoteca('Malbec U277', 12, 1000);
        $this->cabernet = $this->articulo_de_vinoteca('Cabernet U277', 6, 2000);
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
     * 🔴 CA9 (la tarjeta): en «resuelto» y en «directo» (descuenta stock: nunca se ejecuta sola) la propuesta deja tarjeta propuesta,
     * titulada «Crear promo Mix Alta Gama», con «descuenta 6 de Malbec U277 y 3 de Cabernet U277»; nada se descontó todavía.
     * Hoy el título es la descripción y en «directo» se ejecuta sola.
     *
     * @test
     */
    public function test_ca9_la_propuesta_deja_tarjeta_con_titulo_y_resumen_en_los_dos_modos()
    {
        foreach ([ConfianzaDelAgenteIaHelper::RESUELTO, ConfianzaDelAgenteIaHelper::DIRECTO] as $modo) {

            $this->dueno->agente_confianza = $modo;
            $this->dueno->save();

            list($respuesta) = $this->proponer($this->cuerpo_del_mix());

            $this->assertTrue(!empty($respuesta['ok']), $modo . ': ' . json_encode($respuesta));
            $this->assertArrayNotHasKey('estado', $respuesta, $modo . ': descontar stock siempre pide confirmación, no se ejecuta sola.');

            $tarjeta = AiMessageAction::find($respuesta['tarjeta_id']);

            $this->assertSame(AiMessageAction::ESTADO_PROPUESTA, $tarjeta->estado_guardado(), $modo);
            $this->assertSame('Crear promo Mix Alta Gama', $tarjeta->presentacion['titulo'], $modo);

            $this->assertNotFalse(
                strpos($this->texto_de_la_tarjeta($respuesta), 'descuenta 6 de Malbec U277 y 3 de Cabernet U277'),
                $modo . ': el resumen dice cuánto descuenta de cada artículo: ' . $this->texto_de_la_tarjeta($respuesta)
            );

            $this->assertSame(12.0, (float) $this->malbec->fresh()->stock, 'Nada se descontó todavía.');
            $this->assertSame(0, PromocionVinoteca::where('user_id', $this->dueno->id)->count(), 'Nada se creó todavía.');
        }
    }

    /**
     * 🔴 CA9 (la confirmación): confirmar crea la promo con precio 69.000, stock 3 y costo por promo 4.000; el pivote de Malbec
     * es amount 6 / unidades_por_promo 2 y el de Cabernet amount 3 / unidades_por_promo 1; los artículos quedan en 6 y 3 con
     * movimientos «Creacion de Promocion»; confirmar dos veces deja una sola promo. Hoy la tarjeta no traduce el cuerpo
     * (`cantidad_de_promos` y `unidades_por_promo` no son lo que el controlador lee).
     *
     * @test
     */
    public function test_ca9_confirmar_crea_la_promo_descuenta_el_stock_y_no_se_duplica()
    {
        list($respuesta, $conversation, $assistant) = $this->proponer($this->cuerpo_del_mix());

        $this->assertTrue(!empty($respuesta['ok']), json_encode($respuesta));

        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id'])->assertStatus(200);

        $promos = PromocionVinoteca::where('user_id', $this->dueno->id)->where('name', 'Mix Alta Gama')->get();

        $this->assertCount(1, $promos, 'Confirmar crea la promo.');

        $promo = $promos[0];

        $this->assertEquals(69000, $promo->final_price);
        $this->assertEquals(3, $promo->stock, 'cantidad_de_promos pasa a ser el stock de la promo.');
        $this->assertEquals(4000, $promo->cost, 'Costo por promo: (6 × 1.000 + 3 × 2.000) / 3.');

        $pivote_malbec   = DB::table('article_promocion_vinoteca')->where('promocion_vinoteca_id', $promo->id)->where('article_id', $this->malbec->id)->first();
        $pivote_cabernet = DB::table('article_promocion_vinoteca')->where('promocion_vinoteca_id', $promo->id)->where('article_id', $this->cabernet->id)->first();

        $this->assertNotNull($pivote_malbec);
        $this->assertNotNull($pivote_cabernet);
        $this->assertEquals(6, $pivote_malbec->amount, 'amount = unidades por promo × cantidad de promos.');
        $this->assertEquals(2, $pivote_malbec->unidades_por_promo);
        $this->assertEquals(3, $pivote_cabernet->amount);
        $this->assertEquals(1, $pivote_cabernet->unidades_por_promo);

        $this->assertEquals(6, $this->malbec->fresh()->stock);
        $this->assertEquals(3, $this->cabernet->fresh()->stock);

        $movimientos = DB::table('stock_movements')
            ->join('concepto_stock_movements', 'concepto_stock_movements.id', '=', 'stock_movements.concepto_stock_movement_id')
            ->where('concepto_stock_movements.name', 'Creacion de Promocion')
            ->whereIn('stock_movements.article_id', [$this->malbec->id, $this->cabernet->id])
            ->count();

        $this->assertSame(2, $movimientos, 'Un movimiento «Creacion de Promocion» por artículo.');

        // Confirmar de nuevo (doble clic) no arma otra promo ni descuenta otra vez.
        $this->confirmar($conversation, $assistant, $respuesta['tarjeta_id']);

        $this->assertSame(1, PromocionVinoteca::where('user_id', $this->dueno->id)->where('name', 'Mix Alta Gama')->count(), 'Confirmar dos veces deja una sola promo.');
        $this->assertEquals(6, $this->malbec->fresh()->stock, 'Y no descuenta dos veces.');
    }

    /**
     * 🔴 CA10 (cortes): sin la extensión `vinoteca` → error «no tiene activado el módulo»; un artículo de otro dueño → error; sin
     * nombre o con precio ≤ 0 → `faltan`. Ninguno deja tarjeta. Primero se exige la tarjeta del caso feliz (con `vinoteca`) para
     * que los cortes no se cumplan por no estar implementada la alta.
     *
     * @test
     */
    public function test_ca10_los_cortes_no_dejan_tarjeta()
    {
        list($feliz) = $this->proponer($this->cuerpo_del_mix());

        $this->assertTrue(!empty($feliz['ok']), 'El caso feliz deja tarjeta: ' . json_encode($feliz));

        $tarjetas_antes = AiMessageAction::where('user_id', $this->dueno->id)->count();

        // Un artículo de otro dueño.
        $otro = User::create(['name' => 'Otra vinoteca U277', 'email' => 'u277-otro-' . uniqid() . '@test.local', 'password' => Hash::make('secret')]);
        $ajeno = $this->articulo_de_vinoteca('Malbec ajeno U277', 10, 1000, $otro->id);

        list($con_ajeno) = $this->proponer($this->cuerpo_del_mix(['articulos' => [['id' => $ajeno->id, 'unidades_por_promo' => 1]]]));

        $this->assertFalse(!empty($con_ajeno['ok']), 'Un artículo de otro dueño no se mete en la promo: ' . json_encode($con_ajeno));
        $this->assertNotEmpty($con_ajeno['error'], json_encode($con_ajeno));

        // Sin nombre.
        list($sin_nombre) = $this->proponer($this->cuerpo_del_mix(['name' => '']));

        $this->assertFalse(!empty($sin_nombre['ok']), json_encode($sin_nombre));
        $this->assertNotEmpty($sin_nombre['faltan'], 'Sin nombre: faltan, no error: ' . json_encode($sin_nombre));

        // Precio en cero.
        list($sin_precio) = $this->proponer($this->cuerpo_del_mix(['final_price' => 0]));

        $this->assertFalse(!empty($sin_precio['ok']), json_encode($sin_precio));
        $this->assertNotEmpty($sin_precio['faltan'], 'Precio 0: faltan, no error: ' . json_encode($sin_precio));

        $this->assertSame($tarjetas_antes, AiMessageAction::where('user_id', $this->dueno->id)->count(), 'Ninguno de los cortes dejó tarjeta.');

        // Sin la extensión.
        $this->sacar_extension('vinoteca');
        Catalogo::olvidar();

        list($sin_modulo) = $this->proponer($this->cuerpo_del_mix());

        $this->assertFalse(!empty($sin_modulo['ok']), json_encode($sin_modulo));
        $this->assertNotFalse(strpos((string) $sin_modulo['error'], 'no tiene activado el módulo'), 'Salió: ' . json_encode($sin_modulo, JSON_UNESCAPED_UNICODE));
        $this->assertSame($tarjetas_antes, AiMessageAction::where('user_id', $this->dueno->id)->count());
    }

    /**
     * 🔴 CA10 (prompt): con `vinoteca` (y sin `combos`) el system prompt dice que las promos de vinoteca se CREAN con la acción de
     * pantalla (`POST api/promocion-vinoteca`); hoy sólo dice que se consultan.
     *
     * @test
     */
    public function test_ca10_el_prompt_dice_que_la_promo_de_vinoteca_se_crea_con_la_accion_de_pantalla()
    {
        $conversation = AiConversation::create(['user_id' => $this->dueno->id, 'auth_user_id' => $this->dueno->id]);

        $prompt = (new AsistenteIaService())->build_system_prompt($conversation, $this->dueno, true);

        // Con strpos y no assertStringContainsString: si falla no vuelca el prompt entero en la salida.
        $this->assertNotFalse(strpos($prompt, 'POST api/promocion-vinoteca'), 'El prompt tiene que decir cómo se crea una promo de vinoteca.');
        $this->assertNotFalse(strpos($prompt, 'proponer_accion_de_pantalla'));
    }
}
