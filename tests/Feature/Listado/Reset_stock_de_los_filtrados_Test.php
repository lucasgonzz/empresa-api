<?php

namespace Tests\Feature\Listado;

use App\Events\BackgroundProcessUpdated;
use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeAccionesDePantallaIaHelper as Catalogo;
use App\Jobs\ProcessResetStockFilteredJob;
use App\Models\Address;
use App\Models\Article;
use App\Models\ArticleVariant;
use App\Models\BackgroundProcess;
use App\Models\ConceptoStockMovement;
use App\Models\StockMovement;
use App\Models\User;
use App\Notifications\GlobalNotification;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\EmpresaTestCase;

/**
 * Misión `stock-compras-y-reset-filtrados` (parte listado) — criterios de aceptación CA5 a CA8
 * del PLAN: «Resetear Stock a 0» tiene que alcanzar a TODOS los artículos del filtro y no sólo a
 * los de la página que la pantalla descargó.
 *
 * Hoy el botón manda los ids de lo descargado (50 por página) a `PUT api/article/reset-stock/to-0`:
 * con 30.000 resultados reseteaba 50. El arreglo: la pantalla manda los FILTROS, el back los
 * reaplica y procesa en segundo plano por tandas, con avance y aviso. Además `ResetStockHelper`
 * no controlaba el dueño del id (reseteaba artículos ajenos) y arrastraba `from_address_id` de una
 * variante con depósitos a la siguiente variante sin depósitos.
 *
 * Todos los tests le pegan a los endpoints reales con base de por medio. Los 250 artículos se
 * siembran en bloque (`DB::table('articles')->insert`), como en
 * `Exportacion_De_Articulos_Filtrados_Test`, no por endpoint. `phpunit.xml` fuerza
 * `QUEUE_CONNECTION=sync`: sin `Queue::fake()` el job corre en línea (y sus re-despachos también).
 *
 * Hoy, en rojo: no existen las rutas `.../to-0/filtrados` y `.../filtrados/contar`, ni el job, ni
 * el helper; el id ajeno se resetea; y la variante sin depósitos hereda el depósito de la anterior.
 *
 * IMPORTANTE (PHP 7.4): sólo sintaxis de PHP 7.4, sin nada de PHP 8 (ni match, ni
 * str_contains, ni argumentos nombrados, ni tipos unión, ni promoción de constructor).
 */
class Reset_stock_de_los_filtrados_Test extends EmpresaTestCase
{
    /**
     * Ruta del reseteo de los filtrados.
     */
    const RUTA_FILTRADOS = 'api/article/reset-stock/to-0/filtrados';

    /**
     * Ruta que cuenta cuántos artículos alcanza el filtro (para el texto del modal).
     */
    const RUTA_CONTAR = 'api/article/reset-stock/to-0/filtrados/contar';

    /**
     * Ruta de siempre, por ids (selección manual). Conserva su contrato.
     */
    const RUTA_POR_IDS = 'api/article/reset-stock/to-0';

    /**
     * Nombre del concepto con el que el motor deja el reseteo.
     */
    const CONCEPTO_RESETEO = 'Reseteo de stock';

    /**
     * Cantidad de artículos del proveedor P que siembra el test.
     */
    const CANTIDAD_DE_P = 250;

    /**
     * Id del dueño de la sesión (el comercio del fixture).
     *
     * @var int
     */
    protected $user_id;

    /**
     * Id del proveedor P (250 artículos, los que se resetean).
     *
     * @var int
     */
    protected $proveedor_p_id;

    /**
     * Id del proveedor Q (3 artículos con stock 7, los que NO se tocan).
     *
     * @var int
     */
    protected $proveedor_q_id;

    /**
     * Ids de los artículos de P, en orden.
     *
     * @var array<int,int>
     */
    protected $ids_de_p = [];

    /**
     * Ids de los artículos de Q.
     *
     * @var array<int,int>
     */
    protected $ids_de_q = [];

    /**
     * Ids de los 5 artículos de P que reparten stock en dos depósitos.
     *
     * @var array<int,int>
     */
    protected $ids_con_depositos = [];

    /**
     * Depósito del fixture (el "Principal").
     *
     * @var \App\Models\Address
     */
    protected $deposito_a;

    /**
     * Segundo depósito, creado por el test.
     *
     * @var \App\Models\Address
     */
    protected $deposito_b;

    /**
     * setUp: guarda el dueño de la sesión y siembra el escenario de CA5 (250 de P, 5 de ellos con
     * dos depósitos, y 3 de Q con stock 7).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->user_id = (int) auth()->id();

        $this->sembrar();
    }

    /**
     * Siembra 250 artículos del proveedor P con stocks variados (positivos y negativos, ninguno
     * en 0 para que cada reseteo tenga que dejar un movimiento), 5 de ellos repartidos en dos
     * depósitos con stock distinto de 0 en cada uno, y 3 artículos del proveedor Q con stock 7.
     *
     * @return void
     */
    protected function sembrar()
    {
        /** Momento fijo de alta de las filas. */
        $ahora = '2026-12-09 10:00:00';

        $this->proveedor_p_id = DB::table('providers')->insertGetId(['user_id' => $this->user_id, 'name' => 'zz Proveedor P reset', 'created_at' => $ahora, 'updated_at' => $ahora]);
        $this->proveedor_q_id = DB::table('providers')->insertGetId(['user_id' => $this->user_id, 'name' => 'zz Proveedor Q reset', 'created_at' => $ahora, 'updated_at' => $ahora]);

        $this->deposito_a = Address::where('street', TestingFerreteriaSeeder::DEPOSITO)->first();
        $this->deposito_b = Address::create(['street' => 'zz Segundo deposito reset', 'user_id' => $this->user_id]);

        /** Filas de los 250 artículos de P, insertadas en un solo bloque. */
        $filas = [];
        for ($i = 1; $i <= self::CANTIDAD_DE_P; $i++) {

            // Los 5 primeros llevan stock por depósito: su stock global es la suma de los dos depósitos (3 + 4 = 7).
            $stock = $i <= 5 ? 7 : ($i % 7 == 0 ? -(($i % 5) + 1) : (($i % 11) + 1));

            $filas[] = [
                'user_id'     => $this->user_id,
                'name'        => 'zz Reset P ' . $i,
                'provider_id' => $this->proveedor_p_id,
                'cost'        => 100,
                'stock'       => $stock,
                'status'      => 'active',
                'created_at'  => $ahora,
                'updated_at'  => $ahora,
            ];
        }
        DB::table('articles')->insert($filas);

        $this->ids_de_p = DB::table('articles')->where('provider_id', $this->proveedor_p_id)->orderBy('id')->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();

        /** Filas de los 3 artículos de Q, con stock 7. */
        $filas_q = [];
        for ($i = 1; $i <= 3; $i++) {
            $filas_q[] = [
                'user_id'     => $this->user_id,
                'name'        => 'zz Reset Q ' . $i,
                'provider_id' => $this->proveedor_q_id,
                'cost'        => 100,
                'stock'       => 7,
                'status'      => 'active',
                'created_at'  => $ahora,
                'updated_at'  => $ahora,
            ];
        }
        DB::table('articles')->insert($filas_q);

        $this->ids_de_q = DB::table('articles')->where('provider_id', $this->proveedor_q_id)->orderBy('id')->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();

        // Los 5 primeros de P reparten en dos depósitos, los dos con stock distinto de 0.
        $this->ids_con_depositos = array_slice($this->ids_de_p, 0, 5);

        foreach ($this->ids_con_depositos as $article_id) {
            DB::table('address_article')->insert([
                ['article_id' => $article_id, 'address_id' => $this->deposito_a->id, 'amount' => 3, 'created_at' => $ahora, 'updated_at' => $ahora],
                ['article_id' => $article_id, 'address_id' => $this->deposito_b->id, 'amount' => 4, 'created_at' => $ahora, 'updated_at' => $ahora],
            ]);
        }
    }

    /**
     * Filtro del listado "proveedor igual a P" con la forma que manda la SPA.
     *
     * @return array<int,array<string,mixed>>
     */
    protected function filtro_de_p()
    {
        return [['key' => 'provider_id', 'type' => 'search', 'igual_que' => $this->proveedor_p_id]];
    }

    /**
     * Stock global de un artículo leído de la base.
     *
     * @param int $article_id
     * @return float
     */
    protected function stock_de($article_id)
    {
        return (float) DB::table('articles')->where('id', $article_id)->value('stock');
    }

    /**
     * Cuántos artículos del conjunto tienen un stock global DISTINTO de 0.
     *
     * @param array<int,int> $ids
     * @return int
     */
    protected function cuantos_distintos_de_cero($ids)
    {
        return DB::table('articles')->whereIn('id', $ids)->where('stock', '<>', 0)->count();
    }

    /**
     * Cuenta los movimientos "Reseteo de stock" de los artículos indicados.
     *
     * @param array<int,int> $ids
     * @return \Illuminate\Support\Collection Movimientos agrupados por article_id.
     */
    protected function movimientos_de_reseteo($ids)
    {
        $concepto_id = ConceptoStockMovement::where('name', self::CONCEPTO_RESETEO)->value('id');

        $this->assertNotNull($concepto_id, 'La base de testing no tiene el concepto "' . self::CONCEPTO_RESETEO . '".');

        return StockMovement::whereIn('article_id', $ids)
                            ->where('concepto_stock_movement_id', $concepto_id)
                            ->get()
                            ->groupBy('article_id');
    }

    /**
     * Procesos en segundo plano de reseteo de stock del dueño.
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    protected function procesos_de_reseteo()
    {
        return BackgroundProcess::where('user_id', $this->user_id)->where('tipo', 'reseteo_stock')->orderBy('id')->get();
    }

    /**
     * CA5 — el endpoint que alimenta el texto del modal cuenta TODOS los filtrados (250), no los
     * que la pantalla descargó.
     *
     * @group listado
     * @test
     */
    public function cuenta_los_250_filtrados()
    {
        $respuesta = $this->postJson(self::RUTA_CONTAR, ['filters' => $this->filtro_de_p()]);

        $respuesta->assertStatus(200);

        $this->assertSame(self::CANTIDAD_DE_P, (int) $respuesta->json('total'), 'El conteo tiene que ser el total real del filtro (250).');
    }

    /**
     * CA5 — «todos los filtrados»: los 250 de P quedan en 0 (también cada depósito de los 5 que
     * reparten), cada uno con su movimiento "Reseteo de stock" nuevo, y los 3 de Q siguen en 7.
     * Hoy, con página de 50 en el front, sólo se reseteaban los descargados.
     *
     * @group listado
     * @test
     */
    public function pone_en_cero_los_250_y_no_los_de_otro_proveedor()
    {
        Notification::fake();
        Event::fake([BackgroundProcessUpdated::class]);

        $respuesta = $this->postJson(self::RUTA_FILTRADOS, ['filters' => $this->filtro_de_p()]);

        $respuesta->assertStatus(200);
        $this->assertSame(self::CANTIDAD_DE_P, (int) $respuesta->json('total'), 'La respuesta tiene que informar los 250 artículos alcanzados.');

        $this->assertSame(0, $this->cuantos_distintos_de_cero($this->ids_de_p), 'Los 250 artículos del filtro tienen que quedar con stock 0.');

        foreach ($this->ids_con_depositos as $article_id) {
            $en_depositos = DB::table('address_article')->where('article_id', $article_id)->pluck('amount')->all();

            $this->assertCount(2, $en_depositos, 'El artículo conserva sus dos filas de depósito.');

            foreach ($en_depositos as $monto) {
                $this->assertEquals(0, (float) $monto, 'Cada depósito del artículo con stock repartido tiene que quedar en 0.');
            }
        }

        $reseteos = $this->movimientos_de_reseteo($this->ids_de_p);
        $this->assertCount(self::CANTIDAD_DE_P, $reseteos, 'Cada uno de los 250 artículos tiene que tener su movimiento "Reseteo de stock".');

        foreach ($this->ids_de_q as $article_id) {
            $this->assertEquals(7, $this->stock_de($article_id), 'Los artículos de otro proveedor no se tocan.');
        }
    }

    /**
     * CA6 — selección manual: `PUT api/article/reset-stock/to-0` con 3 ids de P resetea sólo esos
     * 3; los otros 247 quedan como estaban. El contrato de siempre no cambia.
     *
     * @group listado
     * @test
     */
    public function la_seleccion_manual_resetea_solo_esos_tres()
    {
        // Se eligen tres sin depósitos (los 5 primeros reparten en dos).
        $elegidos = array_slice($this->ids_de_p, 10, 3);
        $resto = array_values(array_diff($this->ids_de_p, $elegidos));

        $stock_del_resto_antes = DB::table('articles')->whereIn('id', $resto)->sum('stock');

        $this->putJson(self::RUTA_POR_IDS, ['articles_id' => $elegidos])->assertStatus(200);

        foreach ($elegidos as $article_id) {
            $this->assertEquals(0, $this->stock_de($article_id), 'Los 3 artículos elegidos tienen que quedar en 0.');
        }

        $this->assertCount(247, $resto, 'Escenario: quedan 247 sin elegir.');
        $this->assertEquals(
            (float) $stock_del_resto_antes,
            (float) DB::table('articles')->whereIn('id', $resto)->sum('stock'),
            'Los otros 247 artículos no cambian.'
        );
        $this->assertSame(0, $this->procesos_de_reseteo()->count(), 'La selección manual va en línea: no abre un proceso en segundo plano.');
    }

    /**
     * CA6 — un id de un artículo de OTRO dueño en la misma lista no se toca (stock 9 sigue 9) y la
     * respuesta es 200. Los ids propios de la lista sí se resetean.
     *
     * @group listado
     * @test
     */
    public function un_id_ajeno_no_se_toca()
    {
        /**
         * Dueño que no es el de la sesión (un comercio ajeno). Se inserta la fila a mano, sin
         * pasar por el modelo, para no disparar el alta de datos por defecto del observer; la
         * clave foránea de articles.user_id exige que el usuario exista.
         */
        $otro_dueno_id = DB::table('users')->insertGetId([
            'name'       => 'zz Dueño ajeno reset',
            'email'      => 'zz-dueno-ajeno-reset-' . uniqid() . '@test.local',
            'password'   => 'sin-acceso',
            'created_at' => '2026-12-09 10:00:00',
            'updated_at' => '2026-12-09 10:00:00',
        ]);

        $ajeno_id = DB::table('articles')->insertGetId([
            'user_id'    => $otro_dueno_id,
            'name'       => 'zz Reset articulo ajeno',
            'cost'       => 100,
            'stock'      => 9,
            'status'     => 'active',
            'created_at' => '2026-12-09 10:00:00',
            'updated_at' => '2026-12-09 10:00:00',
        ]);

        $propio_id = $this->ids_de_p[10];

        $this->putJson(self::RUTA_POR_IDS, ['articles_id' => [$propio_id, $ajeno_id]])->assertStatus(200);

        $this->assertEquals(0, $this->stock_de($propio_id), 'El artículo propio de la lista se resetea.');
        $this->assertEquals(9, $this->stock_de($ajeno_id), 'El artículo de otro dueño no se toca: sigue en 9.');
        $this->assertCount(0, StockMovement::where('article_id', $ajeno_id)->get(), 'Tampoco se le crea ningún movimiento.');
    }

    /**
     * CA6 (complemento) — un id que no existe en la lista no rompe el reseteo: los demás ids se
     * procesan y la respuesta es 200 (hoy revienta con un error 500).
     *
     * @group listado
     * @test
     */
    public function un_id_inexistente_no_rompe_el_reseteo()
    {
        $propio_id = $this->ids_de_p[10];

        $inexistente_id = (int) Article::max('id') + 100000;

        $this->putJson(self::RUTA_POR_IDS, ['articles_id' => [$inexistente_id, $propio_id]])->assertStatus(200);

        $this->assertEquals(0, $this->stock_de($propio_id), 'El artículo existente de la lista se resetea igual.');
    }

    /**
     * CA7 — segundo plano: con la cola falseada la respuesta trae el total y el id del proceso;
     * existe un `background_processes` pendiente de tipo `reseteo_stock` con el total y el dueño;
     * se encoló el job; y los artículos todavía NO cambiaron.
     *
     * @group listado
     * @test
     */
    public function encola_y_registra_el_proceso_pendiente()
    {
        Queue::fake();
        Event::fake([BackgroundProcessUpdated::class]);

        $stock_de_p_antes = DB::table('articles')->whereIn('id', $this->ids_de_p)->sum('stock');

        $respuesta = $this->postJson(self::RUTA_FILTRADOS, ['filters' => $this->filtro_de_p()]);

        $respuesta->assertStatus(200);
        $this->assertSame(self::CANTIDAD_DE_P, (int) $respuesta->json('total'), 'La respuesta trae el total: 250.');
        $this->assertNotEmpty($respuesta->json('background_process_id'), 'La respuesta trae el id del proceso en segundo plano.');

        $procesos = $this->procesos_de_reseteo();
        $this->assertCount(1, $procesos, 'Tiene que haber un único proceso de reseteo.');
        $this->assertSame(BackgroundProcess::STATUS_PENDIENTE, $procesos[0]->status, 'Arranca pendiente.');
        $this->assertSame(self::CANTIDAD_DE_P, (int) $procesos[0]->total, 'El total del proceso son los 250 alcanzados.');
        $this->assertSame($this->user_id, (int) $procesos[0]->user_id, 'El proceso es del dueño.');

        Queue::assertPushed(ProcessResetStockFilteredJob::class);

        $this->assertEquals(
            (float) $stock_de_p_antes,
            (float) DB::table('articles')->whereIn('id', $this->ids_de_p)->sum('stock'),
            'Con la cola falseada los artículos todavía no cambiaron: el request no resetea nada.'
        );
    }

    /**
     * CA7 — con la cola en línea (sync) el proceso termina `completado` con los 250 procesados y se
     * notifica al dueño UNA sola vez con el resultado.
     *
     * @group listado
     * @test
     */
    public function al_terminar_completa_el_proceso_y_avisa()
    {
        Notification::fake();
        Event::fake([BackgroundProcessUpdated::class]);

        $this->postJson(self::RUTA_FILTRADOS, ['filters' => $this->filtro_de_p()])->assertStatus(200);

        $procesos = $this->procesos_de_reseteo();
        $this->assertCount(1, $procesos, 'Tiene que haber un único proceso de reseteo.');
        $this->assertSame(BackgroundProcess::STATUS_COMPLETADO, $procesos[0]->status, 'El proceso termina completado.');
        $this->assertSame(self::CANTIDAD_DE_P, (int) $procesos[0]->procesados, 'Procesó los 250.');

        /** Avisos de resultado que recibió el dueño (se descartan otras notificaciones del motor, como las de stock mínimo). */
        $avisos = Notification::sent(
            User::find($this->user_id),
            GlobalNotification::class,
            function ($notification) {
                return strpos((string) $notification->message_text, 'Se puso en cero el stock de 250') !== false;
            }
        );

        $this->assertCount(1, $avisos, 'El dueño recibe UN solo aviso: "Se puso en cero el stock de 250 artículos".');
    }

    /**
     * CA7 — no se puede lanzar un segundo reseteo mientras hay uno pendiente o en curso: 409. El
     * primero queda como único proceso.
     *
     * @group listado
     * @test
     */
    public function no_deja_dos_reseteos_a_la_vez()
    {
        Queue::fake();
        Event::fake([BackgroundProcessUpdated::class]);

        $this->postJson(self::RUTA_FILTRADOS, ['filters' => $this->filtro_de_p()])->assertStatus(200);

        $this->postJson(self::RUTA_FILTRADOS, ['filters' => $this->filtro_de_p()])->assertStatus(409);

        $this->assertCount(1, $this->procesos_de_reseteo(), 'El segundo pedido no abre otro proceso.');
    }

    /**
     * CA7 — sin filtros activos (`filters: []` o sin la clave) es 422; un filtro sin resultados
     * también es 422; y en ninguno se encola nada ni se abre un proceso. El conteo también exige
     * filtros.
     *
     * @group listado
     * @test
     */
    public function sin_filtros_o_sin_resultados_da_422()
    {
        Queue::fake();
        Event::fake([BackgroundProcessUpdated::class]);

        $sin_resultados = [['key' => 'name', 'type' => 'text', 'que_contenga' => 'no-existe-ningun-articulo-asi-xyz']];

        $this->postJson(self::RUTA_FILTRADOS, ['filters' => []])->assertStatus(422);
        $this->postJson(self::RUTA_FILTRADOS, [])->assertStatus(422);
        $this->postJson(self::RUTA_FILTRADOS, ['filters' => $sin_resultados])->assertStatus(422);
        $this->postJson(self::RUTA_CONTAR, ['filters' => []])->assertStatus(422);

        Queue::assertNothingPushed();
        $this->assertCount(0, $this->procesos_de_reseteo(), 'Un pedido rechazado no deja procesos.');
        $this->assertSame(self::CANTIDAD_DE_P, $this->cuantos_distintos_de_cero($this->ids_de_p), 'Nada se reseteó: los 250 siguen con stock.');
    }

    /**
     * CA7 — el asistente de IA no ofrece las rutas nuevas (masiva sin tarjeta): existen en el
     * router, el catálogo no las declara y tienen motivo de exclusión (viven bajo
     * `article/reset-stock/`, como la ruta vieja).
     *
     * @group listado
     * @test
     */
    public function el_asistente_no_ofrece_las_rutas_nuevas()
    {
        /** URIs registradas en el router. */
        $uris = [];
        foreach (Route::getRoutes()->getRoutes() as $ruta) {
            $uris[] = $ruta->uri();
        }

        foreach ([self::RUTA_FILTRADOS, self::RUTA_CONTAR] as $ruta) {
            $this->assertContains($ruta, $uris, 'La ruta ' . $ruta . ' tiene que estar registrada.');
            $this->assertNull(Catalogo::declaracion('POST', $ruta), 'POST ' . $ruta . ' no se le ofrece al asistente.');
            $this->assertNotNull(Catalogo::motivo_de_exclusion('POST', $ruta), 'POST ' . $ruta . ' tiene que figurar como excluida, con su motivo.');
        }

        $this->assertNull(Catalogo::declaracion('PUT', self::RUTA_POR_IDS), 'La ruta de siempre sigue excluida.');
    }

    /**
     * CA8 — reset de variantes sin herencia de depósito: el artículo tiene la variante V1 con
     * depósito D (stock 4) y la variante V2 SIN depósitos (stock 6), en ese orden. Tras el reset:
     * V1 en D = 0, V2 con stock 0, V2 SIN fila en `address_article_variant` y ningún movimiento
     * de V2 con `from_address_id`. Hoy el `$data` de la vuelta de V1 contamina la de V2.
     *
     * @group listado
     * @test
     */
    public function el_reset_de_variantes_no_arrastra_el_deposito()
    {
        /** Momento fijo de alta de las filas. */
        $ahora = '2026-12-09 10:00:00';

        $articulo = Article::find(DB::table('articles')->insertGetId([
            'user_id'    => $this->user_id,
            'name'       => 'zz Reset con variantes',
            'cost'       => 100,
            'stock'      => 10,
            'status'     => 'active',
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]));

        // Primero la variante CON depósito (V1) y después la SIN depósitos (V2): el orden es el del defecto.
        $variante_1 = ArticleVariant::create(['article_id' => $articulo->id, 'variant_description' => 'zz V1 con deposito', 'oculta' => false, 'stock' => 4]);
        $variante_2 = ArticleVariant::create(['article_id' => $articulo->id, 'variant_description' => 'zz V2 sin depositos', 'oculta' => false, 'stock' => 6]);

        DB::table('address_article_variant')->insert([
            'address_id'         => $this->deposito_a->id,
            'article_variant_id' => $variante_1->id,
            'amount'             => 4,
            'created_at'         => $ahora,
            'updated_at'         => $ahora,
        ]);

        $this->putJson(self::RUTA_POR_IDS, ['articles_id' => [$articulo->id]])->assertStatus(200);

        $this->assertEquals(
            0,
            (float) DB::table('address_article_variant')->where('article_variant_id', $variante_1->id)->where('address_id', $this->deposito_a->id)->value('amount'),
            'V1 tiene que quedar en 0 en su depósito.'
        );

        $this->assertEquals(0, (float) DB::table('article_variants')->where('id', $variante_2->id)->value('stock'), 'V2 tiene que quedar con stock 0.');

        $this->assertSame(
            0,
            DB::table('address_article_variant')->where('article_variant_id', $variante_2->id)->count(),
            'V2 no tiene depósitos: el reset no le puede abrir una fila en el depósito de V1.'
        );

        $de_v2 = StockMovement::where('article_variant_id', $variante_2->id)->get();
        $this->assertCount(1, $de_v2, 'V2 tiene su movimiento de reseteo.');
        $this->assertNull($de_v2[0]->from_address_id, 'El movimiento de V2 no hereda el depósito de V1.');
    }
}
