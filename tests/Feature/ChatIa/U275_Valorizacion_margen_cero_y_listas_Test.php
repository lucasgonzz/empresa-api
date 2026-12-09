<?php

namespace Tests\Feature\ChatIa;

use App\Models\Article;
use App\Services\AsistenteIa\AsistenteIaService;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión asistente-diario-20261209, unidad U275 (J2b) — la valorización avisa del margen 0 y da el valor por lista de precios.
 *
 * 🔴 EL CASO REAL (Pesca, 08/12): `valorizar_stock` devolvió una ganancia potencial de $4,53 sobre $152 millones de stock. El
 * asistente la presentó como «ganancia potencial de $4,53». No era una ganancia: 942 de 1.053 artículos tienen el precio base
 * IGUAL al costo (margen 0, el negocio vende por listas). La herramienta tenía el dato (`con_stock_y_precio_igual_al_costo`) pero
 * no decía que la cifra era un hallazgo, y con listas sólo valorizaba a la lista principal.
 *
 * Contrato (CA5, CA6 del PLAN), sólo con permiso de costo:
 *  - `hallazgo_margen_cero = {articulos, de, texto}` cuando al menos el 50 % de los artículos con stock y costo tienen el precio
 *    igual al costo; `ganancia_potencial_es_de_centavos = true` si |ganancia| < 1 % del valor a costo; la nota dice que no se
 *    presente como ganancia;
 *  - con listas de precio, `por_lista = [{lista, valor_a_precio, ganancia_potencial}]` ordenado por `position` desc, y
 *    `valor_a_precio` sigue siendo el de la lista principal (la de mayor position).
 *
 * Nada sale a la red. PHP 7.4: sin match, str_contains, ?->, argumentos nombrados, union types.
 *
 * @group chat-ia
 */
class U275_Valorizacion_margen_cero_y_listas_Test extends EmpresaTestCase
{
    use EnviosAClientesFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_negocio();
    }

    /**
     * Un artículo activo con stock 2 y costo 1.000 (exactos) al precio pedido.
     *
     * @param  string  $nombre
     * @param  float  $precio
     * @return Article
     */
    protected function articulo_a($nombre, $precio)
    {
        $articulo = Article::create(['name' => $nombre, 'user_id' => $this->dueno->id, 'status' => 'active', 'cost' => 1000]);

        DB::table('articles')->where('id', $articulo->id)->update(['stock' => 2, 'cost' => 1000, 'final_price' => $precio]);

        return $articulo->fresh();
    }

    /**
     * `valorizar_stock` por el despacho real del bucle.
     *
     * @return array
     */
    protected function valorizar()
    {
        list($conversation, $assistant) = $this->vuelta('cuánta ganancia potencial hay en el stock');

        $resultados = (new AsistenteIaService())->execute_tool_calls([[
            'type'  => 'tool_use',
            'id'    => 'toolu_u275_' . uniqid(),
            'name'  => 'valorizar_stock',
            'input' => [],
        ]], $conversation, $assistant);

        $this->assertArrayNotHasKey('is_error', $resultados[0], $resultados[0]['content']);

        $r = json_decode($resultados[0]['content'], true);

        $this->assertTrue($r['ok'], json_encode($r));

        return $r;
    }

    /**
     * 🔴 CA5 (a): 10 artículos con stock 2 y costo 1.000, 8 con precio 1.000 y 2 con 1.500 → hallazgo `{articulos:8, de:10}`,
     * ganancia 2.000 (el 10 % del costo: NO es «de centavos») y la nota con la consigna. Hoy no hay hallazgo.
     *
     * @test
     */
    public function test_ca5_ocho_de_diez_con_precio_igual_al_costo_es_un_hallazgo()
    {
        for ($i = 0; $i < 8; $i++) {
            $this->articulo_a('zz-u275 igual ' . $i, 1000);
        }

        $this->articulo_a('zz-u275 con margen A', 1500);
        $this->articulo_a('zz-u275 con margen B', 1500);

        $r = $this->valorizar();

        $this->assertEquals(2000, $r['ganancia_potencial']);
        $this->assertSame(8, $r['con_stock_y_precio_igual_al_costo'], 'El dato de base ya existe hoy.');

        $this->assertArrayHasKey('hallazgo_margen_cero', $r, 'Con 8 de 10 al costo tiene que haber hallazgo: ' . json_encode(array_keys($r)));
        $this->assertSame(8, $r['hallazgo_margen_cero']['articulos']);
        $this->assertSame(10, $r['hallazgo_margen_cero']['de']);
        $this->assertNotFalse(strpos($r['hallazgo_margen_cero']['texto'], '8 de 10 artículos con stock tienen el precio igual al costo'), 'El texto dice cuántos: ' . $r['hallazgo_margen_cero']['texto']);
        $this->assertNotFalse(strpos($r['hallazgo_margen_cero']['texto'], 'margen 0'));

        $this->assertTrue(empty($r['ganancia_potencial_es_de_centavos']), 'Una ganancia de 2.000 sobre 20.000 a costo no es «de centavos».');

        $this->assertNotFalse(strpos($r['nota'], 'no la presentes como ganancia'), 'La nota trae la consigna: decí el hallazgo, no la cifra como ganancia.');
    }

    /**
     * 🔴 CA5 (b): 9 de 10 a 1.000 y uno a 1.000,50 → ganancia 1,00 sobre 20.000 a costo: hallazgo y
     * `ganancia_potencial_es_de_centavos = true`. Hoy ninguna de las dos claves existe.
     *
     * @test
     */
    public function test_ca5_una_ganancia_de_un_peso_sobre_veinte_mil_es_de_centavos()
    {
        for ($i = 0; $i < 9; $i++) {
            $this->articulo_a('zz-u275 al costo ' . $i, 1000);
        }

        $this->articulo_a('zz-u275 un poco arriba', 1000.50);

        $r = $this->valorizar();

        $this->assertEquals(1, $r['ganancia_potencial'], 'La ganancia son 2 × 0,50 = 1,00.');
        $this->assertArrayHasKey('hallazgo_margen_cero', $r);
        $this->assertSame(10, $r['hallazgo_margen_cero']['de']);
        $this->assertArrayHasKey('ganancia_potencial_es_de_centavos', $r);
        $this->assertTrue($r['ganancia_potencial_es_de_centavos'], 'Menos del 1 % del valor a costo es de centavos.');
    }

    /**
     * 🔴 CA5 (c): 2 de 10 con precio igual al costo → no hay hallazgo (el negocio tiene margen). Este caso ya se cumple hoy por
     * no existir la clave; el test arma además el hallazgo del caso (a) en OTRO catálogo vacío para que la guarda
     * «menos del 50 % no avisa» no se pueda cumplir por no haber implementado nada: primero exige el hallazgo con 8 de 10 y
     * recién después comprueba que con 2 de 10 no aparece.
     *
     * @test
     */
    public function test_ca5_dos_de_diez_al_costo_no_son_un_hallazgo_pero_ocho_de_diez_si()
    {
        // 8 de 10: tiene que haber hallazgo (hoy falla acá).
        for ($i = 0; $i < 8; $i++) {
            $this->articulo_a('zz-u275 mayoria al costo ' . $i, 1000);
        }

        $this->articulo_a('zz-u275 mayoria margen A', 1500);
        $this->articulo_a('zz-u275 mayoria margen B', 1500);

        $con_mayoria = $this->valorizar();

        $this->assertArrayHasKey('hallazgo_margen_cero', $con_mayoria, 'Con 8 de 10 al costo hay hallazgo.');

        // Se pasan 6 de los 8 a un precio con margen: quedan 2 de 10 al costo.
        $ids = Article::where('user_id', $this->dueno->id)->where('name', 'like', 'zz-u275 mayoria al costo%')->orderBy('id')->take(6)->pluck('id')->all();

        DB::table('articles')->whereIn('id', $ids)->update(['final_price' => 1500]);

        $con_minoria = $this->valorizar();

        $this->assertSame(2, $con_minoria['con_stock_y_precio_igual_al_costo']);
        $this->assertArrayNotHasKey('hallazgo_margen_cero', $con_minoria, 'Con 2 de 10 al costo no es un hallazgo.');
    }

    /**
     * 🔴 CA6: dueño con listas de precio y dos listas (Mayorista, position 1, +20 % → 1.200; Minorista, position 2, +50 % →
     * 1.500) para 3 artículos con stock 1 y costo 1.000: `por_lista` trae Minorista 4.500 / ganancia 1.500 y Mayorista 3.600 /
     * ganancia 600, en ese orden, y `valor_a_precio` sigue siendo 4.500 (la lista principal). Hoy no hay `por_lista`.
     *
     * @test
     */
    public function test_ca6_con_listas_de_precio_se_valoriza_cada_lista()
    {
        DB::table('users')->where('id', $this->dueno->id)->update(['listas_de_precio' => 1]);

        $mayorista = DB::table('price_types')->insertGetId(['name' => 'Mayorista U275', 'user_id' => $this->dueno->id, 'num' => 1, 'position' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $minorista = DB::table('price_types')->insertGetId(['name' => 'Minorista U275', 'user_id' => $this->dueno->id, 'num' => 2, 'position' => 2, 'created_at' => now(), 'updated_at' => now()]);

        for ($i = 0; $i < 3; $i++) {

            $articulo = Article::create(['name' => 'zz-u275 lista ' . $i, 'user_id' => $this->dueno->id, 'status' => 'active', 'cost' => 1000]);

            DB::table('articles')->where('id', $articulo->id)->update(['stock' => 1, 'cost' => 1000, 'final_price' => 1000]);

            DB::table('article_price_type')->insert(['article_id' => $articulo->id, 'price_type_id' => $mayorista, 'final_price' => 1200]);
            DB::table('article_price_type')->insert(['article_id' => $articulo->id, 'price_type_id' => $minorista, 'final_price' => 1500]);
        }

        $r = $this->valorizar();

        $this->assertEquals(4500, $r['valor_a_precio'], 'La lista principal (la de mayor position) es la que valoriza hoy y mañana.');

        $this->assertArrayHasKey('por_lista', $r, 'Con listas tiene que traer el valor de cada una: ' . json_encode(array_keys($r)));
        $this->assertCount(2, $r['por_lista']);

        $this->assertSame('Minorista U275', $r['por_lista'][0]['lista']);
        $this->assertEquals(4500, $r['por_lista'][0]['valor_a_precio']);
        $this->assertEquals(1500, $r['por_lista'][0]['ganancia_potencial']);

        $this->assertSame('Mayorista U275', $r['por_lista'][1]['lista']);
        $this->assertEquals(3600, $r['por_lista'][1]['valor_a_precio']);
        $this->assertEquals(600, $r['por_lista'][1]['ganancia_potencial']);
    }

    /**
     * 🔴 CA6 (contraste): sin listas de precio la respuesta no trae `por_lista`. Se exige primero el caso con listas de CA6 para que
     * este contraste no pase por no haber implementado nada.
     *
     * @test
     */
    public function test_ca6_sin_listas_no_hay_por_lista()
    {
        DB::table('users')->where('id', $this->dueno->id)->update(['listas_de_precio' => 1]);

        $minorista = DB::table('price_types')->insertGetId(['name' => 'Minorista U275 b', 'user_id' => $this->dueno->id, 'num' => 1, 'position' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $articulo = $this->articulo_a('zz-u275 una lista', 1000);

        DB::table('article_price_type')->insert(['article_id' => $articulo->id, 'price_type_id' => $minorista, 'final_price' => 1500]);

        $con_listas = $this->valorizar();

        $this->assertArrayHasKey('por_lista', $con_listas, 'Con listas hay por_lista.');

        DB::table('users')->where('id', $this->dueno->id)->update(['listas_de_precio' => 0]);

        $sin_listas = $this->valorizar();

        $this->assertArrayNotHasKey('por_lista', $sin_listas, 'Sin listas de precio no hay nada que desglosar por lista.');
    }
}
