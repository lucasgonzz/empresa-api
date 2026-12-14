<?php

namespace Tests\Feature\Presupuestos;

use App\Http\Controllers\Helpers\Budget\VarianteEnPresupuestoEsquemaHelper;
use App\Models\Article;
use App\Models\ArticleVariant;
use App\Models\Budget;
use App\Models\BudgetStatus;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\PriceType;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Misión soporte-t205-m62 (ticket #205, Doblep Herrajes), CA11: GUARDIA del contrato del PUT de un
 * presupuesto. La acción «Recalcular precios» de la SPA no cambia el PUT: la SPA reemplaza los
 * renglones por otros ya preciados con la lista nueva (planos, sin `pivot`) y los guarda por el
 * flujo normal. La API tiene que guardar esos precios tal cual y devolverlos igual al reabrir.
 *
 * Escenario numérico del PLAN §6: Lista 1 y Mayorista. A: 100 / 80. B (variante V): 200 / 150.
 * Presupuesto sin confirmar en Lista 1: A x 2 a 100; B/V x 3 a 200 con 10 % de bonificación del
 * renglón; un servicio S x 1 a 50. Luego se hace el PUT que manda la SPA después de recalcular a
 * Mayorista: A y B/V planos a 80 y 150 (mismas cantidades, bonus y variante), `price_type_id` =
 * Mayorista y el servicio bajo `pivot` a 50.
 *
 * Totales: el alta valida el total contra los renglones (tolerancia de 3), así que acá van los
 * reales sin el descuento de venta del 5 % del PLAN (ese descuento es cuenta de la SPA y no cambia
 * lo que guarda la API): en Lista 1, 100 x 2 + 200 x 3 x 0,9 + 50 = 790; en Mayorista,
 * 80 x 2 + 150 x 3 x 0,9 + 50 = 615.
 *
 * ESTADO ESPERADO ANTES DE IMPLEMENTAR: pasan (el PUT no cambia en esta misión); si alguno falla,
 * el contrato del PUT es otro del que supone el PLAN y hay que frenar.
 *
 * DatabaseTransactions sobre la base sembrada del slot: todo queda adentro de la transacción del
 * test. Lo que se mide se lee de la base (`DB::table()`) y del GET, nunca del modelo en memoria.
 *
 * PHP 7.4: sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 */
class Update_con_renglones_recalculados_Test extends TestCase
{
    use DatabaseTransactions;

    /** Ids de `budget_statuses`, tabla global sembrada por `BudgetStatusSeeder`. */
    const ESTADO_SIN_CONFIRMAR = 1;
    const ESTADO_CONFIRMADO    = 2;

    /** @var int Usuario (dueño) del fixture de testing. */
    const USER_ID = 500;

    /** @var float Tolerancia de un centavo. */
    const DELTA = 0.01;

    /** @var \App\Models\User */
    protected $user;

    /** @var \App\Models\PriceType */
    protected $lista_1;

    /** @var \App\Models\PriceType */
    protected $mayorista;

    /** @var \App\Models\Article Artículo A: 100 / 80. */
    protected $article_a;

    /** @var \App\Models\Article Artículo B: 200 / 150. */
    protected $article_b;

    /** @var \App\Models\ArticleVariant Variante V de B. */
    protected $variante_v;

    /** @var \App\Models\Service Servicio S a 50. */
    protected $servicio;

    /**
     * Arma el escenario del PLAN §6 y siembra los estados del presupuesto.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $estados = [
            self::ESTADO_SIN_CONFIRMAR => 'Sin confirmar',
            self::ESTADO_CONFIRMADO    => 'Confirmado',
        ];

        foreach ($estados as $id => $name) {

            if (is_null(BudgetStatus::find($id))) {

                $estado = new BudgetStatus();
                $estado->id = $id;
                $estado->name = $name;
                $estado->save();
            }
        }

        $this->user = User::find(self::USER_ID);

        if (is_null($this->user)) {
            $this->markTestSkipped('La base de testing no tiene el usuario 500 sembrado.');
        }

        if (!VarianteEnPresupuestoEsquemaHelper::hay_columna()) {
            $this->markTestSkipped('La base de testing no tiene la variante en article_budget: no se puede medir la variante del renglón.');
        }

        $this->actingAs($this->user, 'web');

        $this->lista_1 = PriceType::create([
            'name'     => 'zz Lista 1 (update recalculados)',
            'user_id'  => self::USER_ID,
            'position' => 5,
        ]);

        $this->mayorista = PriceType::create([
            'name'     => 'zz Mayorista (update recalculados)',
            'user_id'  => self::USER_ID,
            'position' => 6,
        ]);

        $this->article_a = $this->crear_articulo('A', 100, 80);

        $this->article_b = $this->crear_articulo('B', 200, 150);

        $this->variante_v = ArticleVariant::create([
            'article_id'          => $this->article_b->id,
            'variant_description' => 'Talle V',
        ]);

        // La tabla `services` viene vacía en la base del slot: el servicio se crea.
        $this->servicio = Service::create([
            'name'    => 'zz Servicio update recalculados '.uniqid(),
            'price'   => 50,
            'user_id' => self::USER_ID,
        ]);
    }

    /**
     * Crea un artículo del dueño con su precio en las dos listas.
     *
     * @param  string  $sufijo        Para distinguirlo en el nombre.
     * @param  float   $en_lista_1    Precio en Lista 1 (también `final_price`).
     * @param  float   $en_mayorista  Precio en Mayorista.
     * @return \App\Models\Article
     */
    protected function crear_articulo($sufijo, $en_lista_1, $en_mayorista)
    {
        $article = Article::create([
            'name'        => 'zz Articulo '.$sufijo.' update recalculados',
            'user_id'     => self::USER_ID,
            'final_price' => $en_lista_1,
            'costo_real'  => 50,
            'status'      => 'active',
        ]);

        $article->price_types()->attach($this->lista_1->id, ['final_price' => $en_lista_1]);
        $article->price_types()->attach($this->mayorista->id, ['final_price' => $en_mayorista]);

        return $article;
    }

    /**
     * Un cliente del dueño con su cuenta corriente en pesos.
     *
     * @return \App\Models\Client
     */
    protected function cliente()
    {
        $client = Client::create([
            'name'    => 'zz Cliente update recalculados '.uniqid(),
            'user_id' => self::USER_ID,
        ]);

        CreditAccount::firstOrCreate(
            ['model_name' => 'client', 'model_id' => $client->id, 'moneda_id' => 1],
            ['saldo' => 0, 'user_id' => self::USER_ID]
        );

        return $client;
    }

    /**
     * Un renglón de artículo PLANO, como lo manda la SPA en el alta y en los renglones que
     * reemplazan a los guardados al recalcular (sin `pivot`).
     *
     * @param  \App\Models\Article  $article
     * @param  int                  $variante_id  0 = sin variante.
     * @param  float                $amount
     * @param  float                $price
     * @param  float|null           $bonus        Bonificación del renglón en %.
     * @return array
     */
    protected function renglon_plano($article, $variante_id, $amount, $price, $bonus)
    {
        return [
            'id'                          => $article->id,
            'status'                      => $article->status,
            'cost_in_dollars'             => null,
            'name'                        => $article->name,
            'name_vender_personalizado'   => null,
            'article_variant_id'          => $variante_id,
            'amount'                      => $amount,
            'price'                       => $price,
            'cost'                        => 50,
            'costo_real'                  => $article->costo_real,
            'unidades_individuales'       => null,
            'presentacion'                => null,
            'price_type_personalizado_id' => null,
            'bonus'                       => $bonus,
            'location'                    => null,
        ];
    }

    /**
     * El servicio como lo manda la SPA: siempre bajo `pivot`.
     *
     * @param  float  $price
     * @return array
     */
    protected function renglon_servicio($price)
    {
        return [
            'id'    => $this->servicio->id,
            'name'  => $this->servicio->name,
            'pivot' => ['amount' => 1, 'price' => $price],
        ];
    }

    /**
     * Crea por el endpoint el presupuesto sin confirmar del escenario, en Lista 1: A x 2 a 100,
     * B/V x 3 a 200 con 10 % de bonificación y el servicio a 50.
     *
     * @return \App\Models\Budget
     */
    protected function presupuesto_en_lista_1()
    {
        $id = $this->postJson('api/budget', [
            'client_id'                        => $this->cliente()->id,
            'start_at'                         => null,
            'finish_at'                        => null,
            'observations'                     => 'presupuesto de prueba',
            'price_type_id'                    => $this->lista_1->id,
            'sale_status_id'                   => null,
            'discount_stock'                   => 0,
            'iva_aplicado'                     => 1,
            'total'                            => 790,
            'budget_status_id'                 => self::ESTADO_SIN_CONFIRMAR,
            'address_id'                       => null,
            'surchages_in_services'            => 1,
            'discounts_in_services'            => 1,
            'aplicar_recargos_directo_a_items' => null,
            'moneda_id'                        => 1,
            'valor_dolar'                      => null,
            'omitir_en_cuenta_corriente'       => 0,
            'discounts'                        => [],
            'surchages'                        => [],
            'services'                         => [$this->renglon_servicio(50)],
            'promocion_vinotecas'              => [],
            'articles'                         => [
                $this->renglon_plano($this->article_a, 0, 2, 100, null),
                $this->renglon_plano($this->article_b, $this->variante_v->id, 3, 200, 10),
            ],
        ])->assertStatus(201)->json('model.id');

        return Budget::find($id);
    }

    /**
     * El PUT que manda la SPA después de recalcular a Mayorista: los artículos planos (sin `pivot`)
     * con los precios nuevos, mismas cantidades, bonus y variante; `price_type_id` = Mayorista; y el
     * servicio sin cambios bajo `pivot`.
     *
     * @param  \App\Models\Budget  $budget
     * @return array
     */
    protected function payload_recalculado($budget)
    {
        return [
            'client_id'             => $budget->client_id,
            'start_at'              => null,
            'finish_at'             => null,
            'observations'          => 'presupuesto de prueba',
            'price_type_id'         => $this->mayorista->id,
            'total'                 => 586.75,
            'budget_status_id'      => self::ESTADO_SIN_CONFIRMAR,
            'address_id'            => null,
            'surchages_in_services' => 1,
            'discounts_in_services' => 1,
            'moneda_id'             => 1,
            'sale_status_id'        => null,
            'discount_stock'        => 0,
            'iva_aplicado'          => 1,
            'articles'              => [
                $this->renglon_plano($this->article_a, 0, 2, 80, null),
                $this->renglon_plano($this->article_b, $this->variante_v->id, 3, 150, 10),
            ],
            'services'              => [$this->renglon_servicio(50)],
            'promocion_vinotecas'   => [],
            'discounts'             => [],
            'surchages'             => [],
        ];
    }

    /**
     * Las filas de `article_budget` de un presupuesto, indexadas por artículo, leídas crudas.
     *
     * @param  int  $budget_id
     * @return array  [article_id => fila]
     */
    protected function filas_de_articulos($budget_id)
    {
        $filas = [];

        foreach (DB::table('article_budget')->where('budget_id', $budget_id)->get() as $fila) {
            $filas[(int) $fila->article_id] = $fila;
        }

        return $filas;
    }

    /**
     * CA11: el PUT con los renglones recalculados guarda precios, cantidades, bonus y variante tal
     * cual vienen; `budgets.price_type_id` queda en Mayorista; el servicio sigue en 50; y reabrir
     * (`GET budget/{id}`) devuelve esos mismos precios.
     *
     * @group presupuestos
     * @test
     */
    public function test_put_guarda_los_precios_recalculados_y_reabre_igual()
    {
        $budget = $this->presupuesto_en_lista_1();

        $this->putJson('api/budget/'.$budget->id, $this->payload_recalculado($budget))->assertStatus(200);

        $filas = $this->filas_de_articulos($budget->id);

        $this->assertCount(2, $filas, 'El presupuesto tiene que seguir con sus dos artículos.');

        // Artículo A: 80 x 2, sin variante ni bonus.
        $this->assertEqualsWithDelta(80, (float) $filas[$this->article_a->id]->price, self::DELTA);
        $this->assertEqualsWithDelta(2, (float) $filas[$this->article_a->id]->amount, self::DELTA);
        $this->assertNull($filas[$this->article_a->id]->article_variant_id);

        // Artículo B con la variante V: 150 x 3, bonus 10.
        $this->assertEqualsWithDelta(150, (float) $filas[$this->article_b->id]->price, self::DELTA);
        $this->assertEqualsWithDelta(3, (float) $filas[$this->article_b->id]->amount, self::DELTA);
        $this->assertEqualsWithDelta(10, (float) $filas[$this->article_b->id]->bonus, self::DELTA);
        $this->assertEquals($this->variante_v->id, (int) $filas[$this->article_b->id]->article_variant_id);

        // La lista del presupuesto quedó en Mayorista.
        $this->assertEquals($this->mayorista->id, (int) DB::table('budgets')->where('id', $budget->id)->value('price_type_id'));

        // El servicio sigue en 50.
        $servicio = DB::table('budget_service')->where('budget_id', $budget->id)->first();
        $this->assertNotNull($servicio, 'El servicio tiene que seguir en el presupuesto.');
        $this->assertEqualsWithDelta(50, (float) $servicio->price, self::DELTA);

        // Reabrir: el GET devuelve los mismos precios, cantidades y la lista elegida.
        $model = $this->getJson('api/budget/'.$budget->id)->assertStatus(200)->json('model');

        $this->assertEquals($this->mayorista->id, (int) $model['price_type_id']);

        $precios = [];

        foreach ($model['articles'] as $article) {
            $precios[(int) $article['id']] = $article['pivot'];
        }

        $this->assertEqualsWithDelta(80, (float) $precios[$this->article_a->id]['price'], self::DELTA);
        $this->assertEqualsWithDelta(150, (float) $precios[$this->article_b->id]['price'], self::DELTA);
        $this->assertEqualsWithDelta(2, (float) $precios[$this->article_a->id]['amount'], self::DELTA);
        $this->assertEqualsWithDelta(3, (float) $precios[$this->article_b->id]['amount'], self::DELTA);
    }

    /**
     * CA11: un presupuesto confirmado no se edita: el PUT contesta 422 y `article_budget` queda
     * con los precios de antes (la acción no existe para comprobantes no editables).
     *
     * @group presupuestos
     * @test
     */
    public function test_confirmado_sigue_en_422()
    {
        $budget = $this->presupuesto_en_lista_1();

        // Se marca confirmado directo en la base: lo que se mide es el rechazo del PUT.
        DB::table('budgets')->where('id', $budget->id)->update(['budget_status_id' => self::ESTADO_CONFIRMADO]);

        $this->putJson('api/budget/'.$budget->id, $this->payload_recalculado($budget))->assertStatus(422);

        $filas = $this->filas_de_articulos($budget->id);

        $this->assertEqualsWithDelta(100, (float) $filas[$this->article_a->id]->price, self::DELTA, 'El confirmado conserva su precio.');
        $this->assertEqualsWithDelta(200, (float) $filas[$this->article_b->id]->price, self::DELTA, 'El confirmado conserva su precio.');
    }
}
