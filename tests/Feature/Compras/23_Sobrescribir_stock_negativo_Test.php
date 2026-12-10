<?php

namespace Tests\Feature\Compras;

use App\Http\Controllers\Stock\StockMovementController;
use App\Models\Address;
use App\Models\ConceptoStockMovement;
use App\Models\ProviderOrder;
use App\Models\StockMovement;
use Database\Seeders\ConceptoStockMovementReemplazoNegativoSeeder;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Misión `stock-compras-y-reset-filtrados` (parte compras) — criterios de aceptación CA1 a CA4
 * del PLAN: la casilla «Sobrescribir stock de los negativos» del renglón de la compra.
 *
 * El pedido: si se compran 4 unidades de un artículo que tiene -2 de stock, hoy queda en 2; con
 * la casilla tildada tiene que quedar directamente en 4 (lo recibido), con un movimiento propio
 * (`Reemplazo de stock negativo`) que lo explica y que se deshace exactamente al borrar la compra
 * o al destildar la casilla en una edición.
 *
 * Todos los tests le pegan a los endpoints reales (`POST/PUT/DELETE/GET api/provider-order`) con
 * base de por medio, sobre artículos PROPIOS del test (prefijo "zz", dueño = el usuario de la
 * sesión) para no depender del stock acumulado del fixture. `DatabaseTransactions` revierte todo
 * (el guard de InnoDB de EmpresaTestCase garantiza que el rollback sea real).
 *
 * Hoy, en rojo: no existe la columna `article_provider_order.overwrite_negative_stock`, ni el
 * concepto `Reemplazo de stock negativo`, ni su seeder standalone, ni el helper que reemplaza.
 *
 * IMPORTANTE (PHP 7.4): sólo sintaxis de PHP 7.4, sin nada de PHP 8 (ni match, ni
 * str_contains, ni argumentos nombrados, ni tipos unión, ni promoción de constructor).
 */
class Sobrescribir_stock_negativo_Test extends ComprasTestCase
{
    /**
     * Nombre exacto del concepto de movimiento de stock que explica el reemplazo.
     */
    const CONCEPTO_REEMPLAZO = 'Reemplazo de stock negativo';

    /**
     * Tolerancia para comparar cantidades (el stock es decimal).
     */
    const DELTA = 0.001;

    /**
     * setUp: además de los guards y la sesión de EmpresaTestCase, siembra (idempotente) el
     * concepto nuevo, porque la base de testing se sembró antes de que existiera. Se resuelve
     * por clase a propósito: mientras el seeder standalone no exista, todo el archivo está en
     * rojo por "seeder inexistente".
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->set_condicion_iva('RRII');

        $this->seed(ConceptoStockMovementReemplazoNegativoSeeder::class);
    }

    /**
     * Crea un artículo propio del dueño de la sesión, activo, con el stock global indicado y el
     * IVA del fixture (para que el costeo de la compra tenga todo lo que necesita).
     *
     * @param string $nombre Nombre del artículo (prefijo "zz" para no chocar con el fixture).
     * @param float $stock Stock global inicial (puede ser negativo).
     * @param array<string,mixed> $extra Columnas extra de `articles` (ej. unidades_individuales).
     * @return \App\Models\Article
     */
    protected function articulo_propio($nombre, $stock, $extra = [])
    {
        /** Momento fijo de alta, para las columnas de fechas. */
        $ahora = '2026-12-09 10:00:00';

        /** IVA de un artículo del fixture: el costeo de la compra lo necesita. */
        $iva_id = $this->articulo('Pinza')->iva_id;

        /** Proveedor del fixture (el mismo que usa payload_compra). */
        $proveedor = $this->proveedor(TestingFerreteriaSeeder::PROVIDER_BSAS);

        $id = DB::table('articles')->insertGetId(array_merge([
            'user_id'     => (int) auth()->id(),
            'name'        => $nombre,
            'provider_id' => $proveedor->id,
            'iva_id'      => $iva_id,
            'cost'        => 1000,
            'stock'       => $stock,
            'status'      => 'active',
            'created_at'  => $ahora,
            'updated_at'  => $ahora,
        ], $extra));

        return \App\Models\Article::find($id);
    }

    /**
     * Arma el renglón de la compra de un artículo propio. Si `$casilla` no es null, manda la
     * clave `overwrite_negative_stock` en el pivote (con null NO manda la clave: así se prueba el
     * payload de los llamadores viejos).
     *
     * @param \App\Models\Article $articulo
     * @param float $amount Cantidad pedida.
     * @param float|null $received Cantidad recibida (null = sin cargar).
     * @param int|null $casilla 1 / 0, o null para no mandar la clave.
     * @return array<string,mixed>
     */
    protected function renglon($articulo, $amount, $received, $casilla)
    {
        /** Pivote base, con las claves reales que lee attach_articles(). */
        $pivot = [
            'cost'            => 1000,
            'amount'          => $amount,
            'received'        => $received,
            'price'           => null,
            'discount'        => null,
            'iva_id'          => $articulo->iva_id,
            'cost_in_dollars' => 0,
            'update_provider' => 1,
        ];

        if (!is_null($casilla)) {
            $pivot['overwrite_negative_stock'] = $casilla;
        }

        return [
            'id'            => $articulo->id,
            'bar_code'      => $articulo->bar_code,
            'provider_code' => $articulo->provider_code,
            'pivot'         => $pivot,
        ];
    }

    /**
     * Payload de la compra con las banderas del escenario base de la misión: actualiza stock, no
     * actualiza precios, sin IVA en el total, moneda 1.
     *
     * @param array<int,array<string,mixed>> $renglones
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    protected function payload_con($renglones, $overrides = [])
    {
        return $this->payload_compra(array_merge([
            'moneda_id'      => 1,
            'total_with_iva' => 0,
            'update_stock'   => 1,
            'update_prices'  => 0,
            'articles'       => $renglones,
        ], $overrides));
    }

    /**
     * Da de alta la compra por el endpoint real y devuelve el modelo persistido.
     *
     * @param array<string,mixed> $payload
     * @return \App\Models\ProviderOrder
     */
    protected function crear_compra($payload)
    {
        $response = $this->postJson('api/provider-order', $payload);

        $response->assertStatus(201);

        return ProviderOrder::find($response->json('model.id'));
    }

    /**
     * Edita la compra por el endpoint real.
     *
     * @param \App\Models\ProviderOrder $compra
     * @param array<string,mixed> $payload
     * @return void
     */
    protected function editar_compra($compra, $payload)
    {
        $this->putJson('api/provider-order/'.$compra->id, $payload)->assertStatus(200);
    }

    /**
     * Stock global del artículo leído de la base (nunca del modelo en memoria).
     *
     * @param int $article_id
     * @return float
     */
    protected function stock_de($article_id)
    {
        return (float) DB::table('articles')->where('id', $article_id)->value('stock');
    }

    /**
     * Stock de un artículo en un depósito (fila de `address_article`).
     *
     * @param int $article_id
     * @param int $address_id
     * @return float
     */
    protected function stock_en_deposito($article_id, $address_id)
    {
        return (float) DB::table('address_article')
                            ->where('article_id', $article_id)
                            ->where('address_id', $address_id)
                            ->value('amount');
    }

    /**
     * Movimientos de stock del artículo, en orden, opcionalmente de un concepto por nombre.
     *
     * @param int $article_id
     * @param string|null $concepto Nombre del concepto, o null para todos.
     * @param int|null $compra_id Limita a los movimientos de esa compra.
     * @return \Illuminate\Support\Collection
     */
    protected function movimientos_de($article_id, $concepto = null, $compra_id = null)
    {
        $query = StockMovement::where('article_id', $article_id)->orderBy('id', 'ASC');

        if (!is_null($compra_id)) {
            $query->where('provider_order_id', $compra_id);
        }

        if (!is_null($concepto)) {
            $concepto_id = ConceptoStockMovement::where('name', $concepto)->value('id');

            $this->assertNotNull($concepto_id, 'La base no tiene el concepto de stock "'.$concepto.'".');

            $query->where('concepto_stock_movement_id', $concepto_id);
        }

        return $query->get();
    }

    /**
     * Suma neta de los movimientos de reemplazo de una compra y un artículo.
     *
     * @param int $article_id
     * @param int $compra_id
     * @return float
     */
    protected function neto_de_reemplazo($article_id, $compra_id)
    {
        return (float) $this->movimientos_de($article_id, self::CONCEPTO_REEMPLAZO, $compra_id)->sum('amount');
    }

    /**
     * Valor de la casilla guardada en el pivote (fila cruda de la base).
     *
     * @param \App\Models\ProviderOrder $compra
     * @param int $article_id
     * @return mixed
     */
    protected function casilla_guardada($compra, $article_id)
    {
        return DB::table('article_provider_order')
                    ->where('provider_order_id', $compra->id)
                    ->where('article_id', $article_id)
                    ->value('overwrite_negative_stock');
    }

    /**
     * CA1 — la casilla tildada queda guardada en el renglón de la compra y vuelve en el
     * `GET api/provider-order/{id}` (así la pantalla la muestra tildada al reabrir).
     *
     * @group compras
     * @test
     */
    public function la_casilla_queda_guardada_en_el_renglon()
    {
        $negativo = $this->articulo_propio('zz Negativo casilla guardada', -2);
        $positivo = $this->articulo_propio('zz Positivo casilla guardada', 3);

        $compra = $this->crear_compra($this->payload_con([
            $this->renglon($negativo, 4, 4, 1),
            $this->renglon($positivo, 4, 4, 0),
        ]));

        $this->assertEquals(
            1,
            (int) $this->casilla_guardada($compra, $negativo->id),
            'El renglón con la casilla tildada tiene que guardar overwrite_negative_stock = 1.'
        );
        $this->assertEquals(
            0,
            (int) $this->casilla_guardada($compra, $positivo->id),
            'El renglón sin tildar tiene que guardar overwrite_negative_stock = 0.'
        );

        $respuesta = $this->getJson('api/provider-order/'.$compra->id);

        $respuesta->assertStatus(200);

        /** Renglones de la respuesta indexados por id de artículo. */
        $renglones = [];
        foreach ($respuesta->json('model.articles') as $renglon) {
            $renglones[$renglon['id']] = $renglon;
        }

        $this->assertArrayHasKey($negativo->id, $renglones, 'El show de la compra no trajo el renglón del negativo.');
        $this->assertEquals(
            1,
            (int) $renglones[$negativo->id]['pivot']['overwrite_negative_stock'],
            'El show de la compra tiene que devolver pivot.overwrite_negative_stock = 1.'
        );
        $this->assertEquals(
            0,
            (int) $renglones[$positivo->id]['pivot']['overwrite_negative_stock'],
            'El renglón sin tildar vuelve con overwrite_negative_stock = 0.'
        );
    }

    /**
     * CA2 — stock -2, compra de 4 con la casilla: el stock queda en 4 (no en 2). Quedan dos
     * movimientos: "Compra a proveedor" +4 (resultante 2) y "Reemplazo de stock negativo" +2
     * (resultante 4) con la observación que dice qué se reemplazó.
     *
     * @group compras
     * @test
     */
    public function con_la_casilla_el_negativo_queda_en_lo_recibido()
    {
        $articulo = $this->articulo_propio('zz Negativo con casilla', -2);

        $compra = $this->crear_compra($this->payload_con([
            $this->renglon($articulo, 4, 4, 1),
        ]));

        $this->assertEqualsWithDelta(
            4,
            $this->stock_de($articulo->id),
            self::DELTA,
            'Con la casilla, el stock -2 tiene que quedar en lo recibido (4), no en 2.'
        );

        $de_compra = $this->movimientos_de($articulo->id, 'Compra a proveedor', $compra->id);
        $this->assertCount(1, $de_compra, 'Tiene que haber un movimiento "Compra a proveedor".');
        $this->assertEqualsWithDelta(4, (float) $de_compra[0]->amount, self::DELTA, 'La compra mueve +4, igual que hoy.');
        $this->assertEqualsWithDelta(2, (float) $de_compra[0]->stock_resultante, self::DELTA, 'Tras la compra el stock es 2.');

        $de_reemplazo = $this->movimientos_de($articulo->id, self::CONCEPTO_REEMPLAZO, $compra->id);
        $this->assertCount(1, $de_reemplazo, 'Tiene que haber un único movimiento de reemplazo.');
        $this->assertEqualsWithDelta(2, (float) $de_reemplazo[0]->amount, self::DELTA, 'El reemplazo suma lo que falta para llegar a lo recibido: +2.');
        $this->assertEqualsWithDelta(4, (float) $de_reemplazo[0]->stock_resultante, self::DELTA, 'Tras el reemplazo el stock es 4.');
        $this->assertEquals($compra->id, (int) $de_reemplazo[0]->provider_order_id, 'El reemplazo cuelga de la compra.');
        $this->assertStringStartsWith(
            'Compra N° '.$compra->num.': se reemplazó un stock negativo de -2',
            (string) $de_reemplazo[0]->observations,
            'La observación tiene que decir de qué compra viene y cuál era el negativo.'
        );
    }

    /**
     * CA2 — sin la casilla se comporta exactamente como hoy: -2 + 4 = 2 y ningún reemplazo. El
     * renglón manda la casilla apagada y queda guardada en 0.
     *
     * @group compras
     * @test
     */
    public function sin_la_casilla_suma_como_siempre()
    {
        $articulo = $this->articulo_propio('zz Negativo sin casilla', -2);

        $compra = $this->crear_compra($this->payload_con([
            $this->renglon($articulo, 4, 4, 0),
        ]));

        $this->assertEqualsWithDelta(2, $this->stock_de($articulo->id), self::DELTA, 'Sin la casilla el stock suma normal: -2 + 4 = 2.');
        $this->assertCount(0, $this->movimientos_de($articulo->id, self::CONCEPTO_REEMPLAZO, $compra->id), 'Sin la casilla no hay movimiento de reemplazo.');
        $this->assertEquals(
            0,
            (int) $this->casilla_guardada($compra, $articulo->id),
            'La casilla apagada se guarda en 0 (la columna existe y nace apagada).'
        );
    }

    /**
     * CA2 — con stock positivo la casilla no cambia nada: 3 + 4 = 7 y sin reemplazo.
     *
     * @group compras
     * @test
     */
    public function con_stock_positivo_la_casilla_no_cambia_nada()
    {
        $articulo = $this->articulo_propio('zz Positivo con casilla', 3);

        $compra = $this->crear_compra($this->payload_con([
            $this->renglon($articulo, 4, 4, 1),
        ]));

        $this->assertEqualsWithDelta(7, $this->stock_de($articulo->id), self::DELTA, 'Con stock positivo la casilla no reemplaza: 3 + 4 = 7.');
        $this->assertCount(0, $this->movimientos_de($articulo->id, self::CONCEPTO_REEMPLAZO, $compra->id), 'Con stock positivo no hay movimiento de reemplazo.');
        $this->assertEquals(
            1,
            (int) $this->casilla_guardada($compra, $articulo->id),
            'La casilla tildada se guarda igual aunque no haya tenido efecto.'
        );
    }

    /**
     * CA2 — con stock por depósito, el reemplazo es sobre el depósito que recibe: depósito de la
     * compra en -2 y otro depósito en 5; compra de 4 al depósito de la compra con la casilla →
     * el de la compra queda en 4, el otro sigue en 5 y el stock global es 9.
     *
     * @group compras
     * @test
     */
    public function con_depositos_reemplaza_solo_el_deposito_que_recibe()
    {
        $articulo = $this->articulo_propio('zz Negativo con depositos', 3);

        /** Depósito de la compra (el que usa payload_compra por defecto). */
        $deposito_compra = Address::where('street', TestingFerreteriaSeeder::DEPOSITO)->first();

        /** Otro depósito del mismo dueño. */
        $otro_deposito = Address::create(['street' => 'zz Otro deposito negativos', 'user_id' => (int) auth()->id()]);

        $articulo->addresses()->attach($deposito_compra->id, ['amount' => -2]);
        $articulo->addresses()->attach($otro_deposito->id, ['amount' => 5]);

        $compra = $this->crear_compra($this->payload_con([
            $this->renglon($articulo, 4, 4, 1),
        ], ['address_id' => $deposito_compra->id]));

        $this->assertEqualsWithDelta(4, $this->stock_en_deposito($articulo->id, $deposito_compra->id), self::DELTA, 'El depósito que recibe tiene que quedar en lo recibido (4).');
        $this->assertEqualsWithDelta(5, $this->stock_en_deposito($articulo->id, $otro_deposito->id), self::DELTA, 'El otro depósito no se toca.');
        $this->assertEqualsWithDelta(9, $this->stock_de($articulo->id), self::DELTA, 'El stock global es la suma de los depósitos: 4 + 5.');

        $de_reemplazo = $this->movimientos_de($articulo->id, self::CONCEPTO_REEMPLAZO, $compra->id);
        $this->assertCount(1, $de_reemplazo, 'Tiene que haber un único movimiento de reemplazo.');
        $this->assertEquals($deposito_compra->id, (int) $de_reemplazo[0]->to_address_id, 'El reemplazo va al mismo depósito que recibió la compra.');
        $this->assertEqualsWithDelta(2, (float) $de_reemplazo[0]->amount, self::DELTA, 'El reemplazo suma +2 sobre el depósito que recibe.');
    }

    /**
     * CA2 — con un artículo que se compra por bulto (`unidades_individuales` = 10) y stock -2:
     * un bulto con la casilla deja el stock en las 10 unidades recibidas (el reemplazo es en
     * unidades de stock, no en bultos).
     *
     * @group compras
     * @test
     */
    public function con_bultos_queda_en_las_unidades_recibidas()
    {
        $articulo = $this->articulo_propio('zz Negativo por bulto', -2, ['unidades_individuales' => 10]);

        $compra = $this->crear_compra($this->payload_con([
            $this->renglon($articulo, 1, 1, 1),
        ]));

        $this->assertEqualsWithDelta(10, $this->stock_de($articulo->id), self::DELTA, 'Un bulto de 10 sobre -2 con la casilla tiene que dejar 10 (no 8).');

        $de_reemplazo = $this->movimientos_de($articulo->id, self::CONCEPTO_REEMPLAZO, $compra->id);
        $this->assertCount(1, $de_reemplazo, 'Tiene que haber un único movimiento de reemplazo.');
        $this->assertEqualsWithDelta(2, (float) $de_reemplazo[0]->amount, self::DELTA, 'El reemplazo es de +2 unidades (10 - 8).');
    }

    /**
     * CA2 — si el concepto no existe en la base, la compra suma normal (-2 + 4 = 2) y NO se crea
     * ningún movimiento sin concepto: nunca se deja un movimiento huérfano.
     *
     * @group compras
     * @test
     */
    public function sin_el_concepto_suma_normal()
    {
        $articulo = $this->articulo_propio('zz Negativo sin concepto', -2);

        // Precondición armada dentro de la transacción del test (se revierte sola).
        ConceptoStockMovement::where('name', self::CONCEPTO_REEMPLAZO)->delete();

        $compra = $this->crear_compra($this->payload_con([
            $this->renglon($articulo, 4, 4, 1),
        ]));

        $this->assertEqualsWithDelta(2, $this->stock_de($articulo->id), self::DELTA, 'Sin el concepto la compra suma normal: -2 + 4 = 2.');

        $todos = $this->movimientos_de($articulo->id, null, $compra->id);
        $this->assertCount(1, $todos, 'Sólo tiene que quedar el movimiento de la compra, sin reemplazo.');
        $this->assertNotNull($todos[0]->concepto_stock_movement_id, 'Ningún movimiento puede quedar sin concepto.');
        $this->assertEquals(
            1,
            (int) $this->casilla_guardada($compra, $articulo->id),
            'La casilla tildada se guarda en el renglón aunque el reemplazo no pueda aplicarse.'
        );
    }

    /**
     * CA2 — el concepto nuevo está en el seeder general y el standalone es idempotente: dos
     * corridas dejan exactamente una fila "Reemplazo de stock negativo".
     *
     * @group compras
     * @test
     */
    public function los_seeders_dejan_un_solo_concepto()
    {
        $this->assertStringContainsString(
            self::CONCEPTO_REEMPLAZO,
            file_get_contents(base_path('database/seeders/ConceptoStockMovementSeeder.php')),
            'ConceptoStockMovementSeeder (el general) tiene que incluir "'.self::CONCEPTO_REEMPLAZO.'".'
        );

        // Precondición "base vieja" armada dentro de la transacción del test.
        ConceptoStockMovement::where('name', self::CONCEPTO_REEMPLAZO)->delete();

        $this->assertEquals(0, ConceptoStockMovement::where('name', self::CONCEPTO_REEMPLAZO)->count(), 'Precondición: la base no tiene el concepto.');

        $this->seed(ConceptoStockMovementReemplazoNegativoSeeder::class);
        $this->seed(ConceptoStockMovementReemplazoNegativoSeeder::class);

        $this->assertEquals(
            1,
            ConceptoStockMovement::where('name', self::CONCEPTO_REEMPLAZO)->count(),
            'Dos corridas del standalone dejan UNA fila del concepto.'
        );
    }

    /**
     * CA3 — recepción parcial: stock -2, pedida 4 con casilla. Primero se recibe 2 (alta) → stock 2
     * (el reemplazo ocurre ahí, con +2); después la edición completa la recepción a 4 → stock 4.
     * En el libro hay exactamente UN movimiento de reemplazo: sólo la primera recepción que
     * encuentra negativo reemplaza.
     *
     * @group compras
     * @test
     */
    public function recepcion_parcial_reemplaza_solo_la_primera()
    {
        $articulo = $this->articulo_propio('zz Negativo recepcion parcial', -2);

        $compra = $this->crear_compra($this->payload_con([
            $this->renglon($articulo, 4, 2, 1),
        ]));

        $this->assertEqualsWithDelta(2, $this->stock_de($articulo->id), self::DELTA, 'La primera recepción (2) con la casilla deja el stock en 2.');

        $this->editar_compra($compra, $this->payload_con([
            $this->renglon($articulo, 4, 4, 1),
        ]));

        $this->assertEqualsWithDelta(4, $this->stock_de($articulo->id), self::DELTA, 'Completar la recepción a 4 suma los 2 que faltan: stock 4.');

        $reemplazos = $this->movimientos_de($articulo->id, self::CONCEPTO_REEMPLAZO, $compra->id);
        $this->assertCount(1, $reemplazos, 'Sólo la primera recepción reemplaza: un único movimiento de reemplazo.');
        $this->assertEqualsWithDelta(2, (float) $reemplazos[0]->amount, self::DELTA, 'Ese reemplazo es de +2.');
    }

    /**
     * CA3 — variante: tras la primera recepción (stock 2) un ingreso manual de -3 lo deja en -1; la
     * edición a recibida 4 suma normal (+2) y queda en 1, porque el reemplazo ya se usó.
     *
     * @group compras
     * @test
     */
    public function un_negativo_nuevo_entre_recepciones_suma_normal()
    {
        $articulo = $this->articulo_propio('zz Negativo entre recepciones', -2);

        $compra = $this->crear_compra($this->payload_con([
            $this->renglon($articulo, 4, 2, 1),
        ]));

        $this->assertEqualsWithDelta(2, $this->stock_de($articulo->id), self::DELTA, 'Escenario: tras la primera recepción el stock es 2.');

        // Movimiento manual (motor real) que lo vuelve a dejar en negativo.
        (new StockMovementController())->crear([
            'model_id'                     => $articulo->id,
            'amount'                       => -3,
            'concepto_stock_movement_name' => 'Ingreso manual',
        ]);

        $this->assertEqualsWithDelta(-1, $this->stock_de($articulo->id), self::DELTA, 'Escenario: tras el movimiento manual el stock es -1.');

        $this->editar_compra($compra, $this->payload_con([
            $this->renglon($articulo, 4, 4, 1),
        ]));

        $this->assertEqualsWithDelta(1, $this->stock_de($articulo->id), self::DELTA, 'La segunda recepción suma normal: -1 + 2 = 1 (no vuelve a reemplazar).');
        $this->assertCount(
            1,
            $this->movimientos_de($articulo->id, self::CONCEPTO_REEMPLAZO, $compra->id),
            'Sigue habiendo un único movimiento de reemplazo.'
        );
    }

    /**
     * CA4 — borrar la compra vuelve exactamente al negativo de antes: -2 → (compra y reemplazo,
     * recepción parcial completada) 4 → borrar → -2, y la suma de TODOS los movimientos de esa
     * compra y ese artículo es 0.
     *
     * @group compras
     * @test
     */
    public function borrar_la_compra_vuelve_al_negativo()
    {
        $articulo = $this->articulo_propio('zz Negativo borrar compra', -2);

        $compra = $this->crear_compra($this->payload_con([
            $this->renglon($articulo, 4, 2, 1),
        ]));

        $this->editar_compra($compra, $this->payload_con([
            $this->renglon($articulo, 4, 4, 1),
        ]));

        $this->assertEqualsWithDelta(4, $this->stock_de($articulo->id), self::DELTA, 'Escenario: la compra dejó el stock en 4.');

        $this->deleteJson('api/provider-order/'.$compra->id)->assertStatus(200);

        $this->assertEqualsWithDelta(-2, $this->stock_de($articulo->id), self::DELTA, 'Borrar la compra tiene que dejar el stock en el negativo original (-2).');

        $this->assertEqualsWithDelta(
            0,
            (float) $this->movimientos_de($articulo->id, null, $compra->id)->sum('amount'),
            self::DELTA,
            'La suma de todos los movimientos de la compra para el artículo tiene que ser 0.'
        );
    }

    /**
     * CA4 — destildar la casilla en una edición deshace el reemplazo: stock 4 (por la casilla) →
     * se edita con la casilla en 0 → stock 2 (como si la compra hubiera sumado normal) y el neto
     * de reemplazo de la compra queda en 0.
     *
     * @group compras
     * @test
     */
    public function destildar_en_una_edicion_deshace_el_reemplazo()
    {
        $articulo = $this->articulo_propio('zz Negativo destildar', -2);

        $compra = $this->crear_compra($this->payload_con([
            $this->renglon($articulo, 4, 4, 1),
        ]));

        $this->assertEqualsWithDelta(4, $this->stock_de($articulo->id), self::DELTA, 'Escenario: con la casilla el stock quedó en 4.');

        $this->editar_compra($compra, $this->payload_con([
            $this->renglon($articulo, 4, 4, 0),
        ]));

        $this->assertEqualsWithDelta(2, $this->stock_de($articulo->id), self::DELTA, 'Destildar tiene que dejar el stock como si hubiera sumado normal: 2.');
        $this->assertEqualsWithDelta(0, $this->neto_de_reemplazo($articulo->id, $compra->id), self::DELTA, 'El neto de reemplazo de la compra tiene que quedar en 0.');
        $this->assertEquals(0, (int) $this->casilla_guardada($compra, $articulo->id), 'La casilla queda guardada en 0.');
    }

    /**
     * CA4 — una edición cuyo payload NO trae la clave (llamadores viejos: Excel, escaneo,
     * sugerencias) no deshace nada: el stock sigue en 4 y la casilla sigue tildada en la base.
     *
     * @group compras
     * @test
     */
    public function una_edicion_sin_la_clave_no_deshace()
    {
        $articulo = $this->articulo_propio('zz Negativo edicion sin clave', -2);

        $compra = $this->crear_compra($this->payload_con([
            $this->renglon($articulo, 4, 4, 1),
        ]));

        $this->assertEqualsWithDelta(4, $this->stock_de($articulo->id), self::DELTA, 'Escenario: con la casilla el stock quedó en 4.');

        $this->editar_compra($compra, $this->payload_con([
            $this->renglon($articulo, 4, 4, null),
        ]));

        $this->assertEqualsWithDelta(4, $this->stock_de($articulo->id), self::DELTA, 'Un payload sin la clave no deshace el reemplazo: el stock sigue en 4.');
        $this->assertEqualsWithDelta(2, $this->neto_de_reemplazo($articulo->id, $compra->id), self::DELTA, 'El reemplazo sigue vigente en el libro.');
        $this->assertEquals(1, (int) $this->casilla_guardada($compra, $articulo->id), 'La casilla sigue tildada en la base.');
    }
}
