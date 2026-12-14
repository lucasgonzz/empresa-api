<?php

namespace Tests\Feature\Presupuestos;

use App\Models\Article;
use App\Models\ArticleVariant;
use App\Models\PriceType;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Misión soporte-t205-m62 (ticket #205, Doblep Herrajes), CA9 y CA10: el endpoint que le trae a la
 * SPA los artículos VIGENTES del catálogo de los renglones de un presupuesto reabierto, para que la
 * acción «Recalcular precios» los precie con la lista elegida igual que VENDER.
 *
 * CONTRATO (el que consume la SPA, fijado en empresa-spa tests/budget-repricing.test.cjs):
 *
 *      POST api/vender/articulos-para-recalcular-precios
 *      { renglones: [{ article_id, article_variant_id }] }      (variante 0 o null = sin variante)
 *      => 200 { renglones: [{ article_id, article_variant_id, articulo, motivo }] }
 *
 * Una fila por renglón pedido, en el MISMO orden y sin deduplicar. `articulo` es la fila de
 * `VenderSearchHelper::build_row()` (la misma forma que VENDER recibe al buscar un artículo) o null,
 * y entonces `motivo` dice por qué: `articulo_no_encontrado` o `variante_no_encontrada`. Cuando se
 * encuentra, `motivo` viene null.
 *
 * Escenario numérico del PLAN §6: Lista 1 y Mayorista. A: 100 / 80. B (con variante V, sin precio
 * propio de la variante): 200 / 150.
 *
 * ESTADO ESPERADO ANTES DE IMPLEMENTAR: todos fallan, porque la ruta no existe todavía (404/405).
 *
 * DatabaseTransactions sobre la base sembrada del slot: todo lo que se crea queda adentro de la
 * transacción del test y se revierte solo. Los nombres llevan prefijo `zz`.
 *
 * PHP 7.4: sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 */
class Articulos_para_recalcular_precios_Test extends TestCase
{
    use DatabaseTransactions;

    /** @var string Ruta del endpoint bajo prueba. */
    const RUTA = 'api/vender/articulos-para-recalcular-precios';

    /** @var int Usuario (dueño) del fixture de testing. */
    const USER_ID = 500;

    /** @var float Tolerancia de un centavo. */
    const DELTA = 0.01;

    /** @var \App\Models\User El dueño autenticado. */
    protected $user;

    /** @var \App\Models\PriceType Lista 1. */
    protected $lista_1;

    /** @var \App\Models\PriceType Mayorista. */
    protected $mayorista;

    /** @var \App\Models\Article Artículo A sin variantes: Lista 1 = 100, Mayorista = 80. */
    protected $article_a;

    /** @var \App\Models\Article Artículo B con una variante: Lista 1 = 200, Mayorista = 150. */
    protected $article_b;

    /** @var \App\Models\ArticleVariant Variante V de B, sin precio propio. */
    protected $variante_v;

    /**
     * Arma el escenario del PLAN §6 dentro de la transacción del test.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::find(self::USER_ID);

        if (is_null($this->user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        $this->actingAs($this->user, 'web');

        $this->lista_1 = PriceType::create([
            'name'     => 'zz Lista 1 (recalcular precios)',
            'user_id'  => self::USER_ID,
            'position' => 5,
        ]);

        $this->mayorista = PriceType::create([
            'name'     => 'zz Mayorista (recalcular precios)',
            'user_id'  => self::USER_ID,
            'position' => 6,
        ]);

        $this->article_a = $this->crear_articulo('A', 100, 100, 80);

        $this->article_b = $this->crear_articulo('B', 200, 200, 150);

        $this->variante_v = ArticleVariant::create([
            'article_id'          => $this->article_b->id,
            'variant_description' => 'Talle V',
        ]);
    }

    /**
     * Crea un artículo del dueño con su precio en las dos listas.
     *
     * @param  string  $sufijo        Para distinguirlo en el nombre.
     * @param  float   $precio_base   `articles.final_price`.
     * @param  float   $en_lista_1    Precio en Lista 1.
     * @param  float   $en_mayorista  Precio en Mayorista.
     * @return \App\Models\Article
     */
    protected function crear_articulo($sufijo, $precio_base, $en_lista_1, $en_mayorista)
    {
        $article = Article::create([
            'name'        => 'zz Articulo '.$sufijo.' recalcular precios',
            'user_id'     => self::USER_ID,
            'final_price' => $precio_base,
            'costo_real'  => 50,
            'status'      => 'active',
        ]);

        $article->price_types()->attach($this->lista_1->id, ['final_price' => $en_lista_1]);
        $article->price_types()->attach($this->mayorista->id, ['final_price' => $en_mayorista]);

        return $article;
    }

    /**
     * Un renglón del pedido, con la forma que manda la SPA.
     *
     * @param  int       $article_id
     * @param  int|null  $article_variant_id  0 o null = sin variante.
     * @return array
     */
    protected function pedido($article_id, $article_variant_id = 0)
    {
        return ['article_id' => $article_id, 'article_variant_id' => $article_variant_id];
    }

    /**
     * El precio de un artículo en una lista, leído del `price_types` de la fila devuelta.
     *
     * @param  array|null  $articulo  La clave `articulo` de una fila de la respuesta.
     * @param  int         $lista_id
     * @return float|null  null si la fila no trae esa lista.
     */
    protected function precio_en_lista($articulo, $lista_id)
    {
        foreach ($articulo['price_types'] as $price_type) {

            if ((int) $price_type['id'] === (int) $lista_id) {
                return (float) $price_type['pivot']['final_price'];
            }
        }

        return null;
    }

    /**
     * CA9: tres renglones pedidos ([A,0], [B,V], [A,0]) vuelven como tres filas en ese orden, sin
     * deduplicar. La de A trae las dos listas (100 y 80) y la clave `price_type_monedas`; la de B/V
     * es la fila de variante (`is_variant`, `variant_id`) con sus listas.
     *
     * @group presupuestos
     * @test
     */
    public function test_devuelve_filas_vigentes_en_orden()
    {
        $response = $this->postJson(self::RUTA, [
            'renglones' => [
                $this->pedido($this->article_a->id, 0),
                $this->pedido($this->article_b->id, $this->variante_v->id),
                $this->pedido($this->article_a->id, 0),
            ],
        ]);

        $response->assertStatus(200);

        $filas = $response->json('renglones');

        $this->assertCount(3, $filas, 'Tiene que haber una fila por renglón pedido, sin deduplicar.');

        // Orden: A, B/V, A.
        $this->assertEquals($this->article_a->id, $filas[0]['article_id']);
        $this->assertEquals($this->article_b->id, $filas[1]['article_id']);
        $this->assertEquals($this->variante_v->id, $filas[1]['article_variant_id']);
        $this->assertEquals($this->article_a->id, $filas[2]['article_id']);

        // Fila de A (sin variante): precios vigentes en las dos listas y la clave de monedas.
        $this->assertNull($filas[0]['motivo'], 'Un artículo encontrado no trae motivo.');
        $this->assertEqualsWithDelta(100, $this->precio_en_lista($filas[0]['articulo'], $this->lista_1->id), self::DELTA);
        $this->assertEqualsWithDelta(80, $this->precio_en_lista($filas[0]['articulo'], $this->mayorista->id), self::DELTA);
        $this->assertArrayHasKey('price_type_monedas', $filas[0]['articulo'], 'La fila tiene que traer price_type_monedas: aplicar_tipos_de_precio de la SPA lo lee sin guarda.');

        // Fila de B con la variante V: forma de variante de build_row().
        $this->assertNull($filas[1]['motivo']);
        $this->assertTrue((bool) $filas[1]['articulo']['is_variant'], 'La fila de una variante lleva is_variant en true.');
        $this->assertEquals($this->variante_v->id, $filas[1]['articulo']['variant_id']);
        $this->assertEqualsWithDelta(200, $this->precio_en_lista($filas[1]['articulo'], $this->lista_1->id), self::DELTA);
        $this->assertEqualsWithDelta(150, $this->precio_en_lista($filas[1]['articulo'], $this->mayorista->id), self::DELTA);

        // La tercera fila repite a A, con los mismos precios.
        $this->assertEqualsWithDelta(80, $this->precio_en_lista($filas[2]['articulo'], $this->mayorista->id), self::DELTA);
    }

    /**
     * CA9: una variante con precio propio (`article_variants.price` = 175) devuelve `final_price`
     * 175, como lo arma VENDER al agregar esa variante.
     *
     * @group presupuestos
     * @test
     */
    public function test_variante_con_precio_propio()
    {
        $this->variante_v->price = 175;
        $this->variante_v->save();

        $response = $this->postJson(self::RUTA, [
            'renglones' => [$this->pedido($this->article_b->id, $this->variante_v->id)],
        ]);

        $response->assertStatus(200);

        $fila = $response->json('renglones.0');

        $this->assertNull($fila['motivo']);
        $this->assertTrue((bool) $fila['articulo']['is_variant']);
        $this->assertEqualsWithDelta(175, (float) $fila['articulo']['final_price'], self::DELTA, 'El precio propio de la variante manda sobre el del artículo.');
    }

    /**
     * CA10: un artículo de OTRO dueño y uno borrado (soft delete) no se encuentran: la fila viene
     * con `articulo` null y `motivo` `articulo_no_encontrado`; el artículo propio vigente sí viene.
     *
     * @group presupuestos
     * @test
     */
    public function test_ajeno_y_borrado_no_se_encuentran()
    {
        // Otro dueño real (sin owner_id): articles.user_id tiene clave foránea a users.
        $otro_dueno = User::create([
            'name'     => 'zz Otro dueño (recalcular precios)',
            'email'    => 'zz-otro-dueno-recalcular-'.uniqid().'@test.local',
            'password' => Hash::make('zz-password-testing'),
            'status'   => 'commerce',
        ]);

        // Artículo de ese otro dueño.
        $ajeno = Article::create([
            'name'        => 'zz Articulo ajeno recalcular precios',
            'user_id'     => $otro_dueno->id,
            'final_price' => 10,
            'status'      => 'active',
        ]);

        // Artículo propio borrado: un borrado no vuelve a aparecer en el recálculo.
        $borrado = $this->crear_articulo('borrado', 300, 300, 250);
        $borrado->delete();

        $response = $this->postJson(self::RUTA, [
            'renglones' => [
                $this->pedido($ajeno->id, 0),
                $this->pedido($borrado->id, 0),
                $this->pedido($this->article_a->id, 0),
            ],
        ]);

        $response->assertStatus(200);

        $filas = $response->json('renglones');

        $this->assertCount(3, $filas);

        $this->assertNull($filas[0]['articulo'], 'El artículo de otro dueño no se devuelve.');
        $this->assertEquals('articulo_no_encontrado', $filas[0]['motivo']);

        $this->assertNull($filas[1]['articulo'], 'El artículo borrado no se devuelve.');
        $this->assertEquals('articulo_no_encontrado', $filas[1]['motivo']);

        $this->assertNotNull($filas[2]['articulo'], 'El artículo propio vigente sí se devuelve.');
        $this->assertNull($filas[2]['motivo']);
    }

    /**
     * CA10: una variante que no pertenece al artículo (o no existe) vuelve con `articulo` null y
     * `motivo` `variante_no_encontrada`.
     *
     * @group presupuestos
     * @test
     */
    public function test_variante_inexistente()
    {
        $response = $this->postJson(self::RUTA, [
            'renglones' => [
                // Variante que no existe.
                $this->pedido($this->article_b->id, 999999999),
                // Variante de B pedida con el artículo A: no pertenece a A.
                $this->pedido($this->article_a->id, $this->variante_v->id),
            ],
        ]);

        $response->assertStatus(200);

        $filas = $response->json('renglones');

        $this->assertCount(2, $filas);

        foreach ($filas as $fila) {
            $this->assertNull($fila['articulo']);
            $this->assertEquals('variante_no_encontrada', $fila['motivo']);
        }
    }

    /**
     * CA10: 501 renglones se rechazan con 422 y un mensaje legible (no un "Server Error"). El tope
     * es de 500 renglones por pedido.
     *
     * @group presupuestos
     * @test
     */
    public function test_mas_de_500_es_422_legible()
    {
        $renglones = [];

        for ($i = 0; $i < 501; $i++) {
            $renglones[] = $this->pedido($this->article_a->id, 0);
        }

        $response = $this->postJson(self::RUTA, ['renglones' => $renglones]);

        $response->assertStatus(422);

        $message = (string) $response->json('message');

        $this->assertNotEmpty($message, 'El 422 tiene que traer un message legible.');
        $this->assertStringContainsString('demasiados renglones', $message);
        $this->assertStringNotContainsString('Server Error', $message);
    }

    /**
     * CA10: una lista vacía de renglones contesta 200 con `renglones` vacío (no es un error).
     *
     * @group presupuestos
     * @test
     */
    public function test_vacio()
    {
        $response = $this->postJson(self::RUTA, ['renglones' => []]);

        $response->assertStatus(200);

        $this->assertSame([], $response->json('renglones'), 'Sin renglones pedidos, la respuesta trae renglones vacío.');
    }

    /**
     * CA10: un empleado del dueño ve los artículos del dueño (el dueño es `UserHelper::userId()`).
     *
     * @group presupuestos
     * @test
     */
    public function test_empleado_ve_los_del_dueno()
    {
        $empleado = User::create([
            'name'     => 'zz Empleado (recalcular precios)',
            'email'    => 'zz-recalcular-precios-'.uniqid().'@test.local',
            'password' => Hash::make('zz-password-testing'),
            'status'   => 'commerce',
            'owner_id' => self::USER_ID,
        ]);

        $this->actingAs($empleado, 'web');

        $response = $this->postJson(self::RUTA, [
            'renglones' => [$this->pedido($this->article_a->id, 0)],
        ]);

        $response->assertStatus(200);

        $fila = $response->json('renglones.0');

        $this->assertNull($fila['motivo'], 'El empleado ve los artículos de su dueño.');
        $this->assertEqualsWithDelta(80, $this->precio_en_lista($fila['articulo'], $this->mayorista->id), self::DELTA);
    }
}
