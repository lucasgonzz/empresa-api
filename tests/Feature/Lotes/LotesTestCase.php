<?php

namespace Tests\Feature\Lotes;

use App\Models\Address;
use App\Models\Article;
use App\Models\Client;
use App\Models\ConceptoStockMovement;
use App\Models\CreditAccount;
use App\Models\DepositMovement;
use App\Models\DepositMovementStatus;
use App\Models\ExtencionEmpresa;
use App\Models\ProviderOrder;
use App\Models\StockMovement;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Stock\AuditoriaStockTestCase;

/**
 * Base comun de los tests de "Lotes y vencimientos" (mision lotes-formulas-remitos, sub-bloque a1).
 *
 * Extiende `AuditoriaStockTestCase` (que a su vez extiende `Tests\EmpresaTestCase`): de ahi salen el
 * guard de base de testing, `DatabaseTransactions`, el usuario del fixture, los articulos propios
 * ("zz"), las sucursales y el armado de ventas por el endpoint real.
 *
 * Reglas de esta base:
 *  - El dueño de testing recibe la extension `lotes_vencimientos` en el setUp (se puede apagar con
 *    `$con_extension = false` en la clase concreta).
 *  - La fecha queda fija en 2027-01-01 10:00 (`Carbon::setTestNow`), para que los vencimientos sean
 *    deterministas.
 *  - Los lotes de PARTIDA (los que un test necesita ya existentes antes de la operacion que mide) se
 *    siembran por SQL directo (`articulo_con_lotes`): asi lo que falla en cada test es el motor, no
 *    el armado del escenario. Las operaciones que se miden van siempre por el endpoint real.
 *  - Todo se verifica leyendo la BASE, nunca el retorno de un helper.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union types,
 * promocion de constructor, readonly, enum ni #[...].
 */
abstract class LotesTestCase extends AuditoriaStockTestCase
{
    /** Slug de la extension que gatea todo el modulo. */
    const SLUG = 'lotes_vencimientos';

    /** Fecha fija de "hoy" para todos los tests. */
    const HOY = '2027-01-01 10:00:00';

    /**
     * Si el setUp le da la extension al dueño. Las clases que prueban "sin extension" lo apagan.
     *
     * @var bool
     */
    protected $con_extension = true;

    /**
     * Si el setUp deja creado el concepto de stock "Baja de lote" (en produccion lo crea el seeder
     * standalone). La clase de seeders lo apaga para probar que el seeder lo crea.
     *
     * @var bool
     */
    protected $con_concepto_baja = true;

    /**
     * setUp: fija la fecha, da la extension y deja el concepto "Baja de lote".
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::HOY));

        if ($this->con_extension) {
            $this->dar_extencion();
        }

        if ($this->con_concepto_baja) {
            $this->asegurar_concepto_baja();
        }
    }

    /**
     * tearDown: suelta la fecha fija para no contaminar a otras suites del mismo proceso.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow(null);

        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------------
    // Extension y conceptos
    // ------------------------------------------------------------------------------------------

    /**
     * Le asigna al dueño de testing la extension `lotes_vencimientos` (la crea si falta en el
     * catalogo). `forceCreate` porque el modelo no declara `$fillable`.
     *
     * @return \App\Models\ExtencionEmpresa
     */
    protected function dar_extencion()
    {
        $extencion = ExtencionEmpresa::where('slug', self::SLUG)->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate([
                'slug' => self::SLUG,
                'name' => 'Lotes y vencimientos',
            ]);
        }

        $user = $this->usuario();

        $user->extencions()->syncWithoutDetaching([$extencion->id]);

        return $extencion;
    }

    /**
     * Le saca al dueño de testing la extension `lotes_vencimientos`.
     *
     * @return void
     */
    protected function quitar_extencion()
    {
        $extencion = ExtencionEmpresa::where('slug', self::SLUG)->first();

        if (!is_null($extencion)) {
            $this->usuario()->extencions()->detach($extencion->id);
        }
    }

    /**
     * Deja creado el concepto de stock "Baja de lote" (como lo deja el seeder standalone en una
     * base de produccion).
     *
     * @return void
     */
    protected function asegurar_concepto_baja()
    {
        if (!ConceptoStockMovement::where('name', 'Baja de lote')->exists()) {
            ConceptoStockMovement::forceCreate(['name' => 'Baja de lote']);
        }
    }

    // ------------------------------------------------------------------------------------------
    // Escenarios
    // ------------------------------------------------------------------------------------------

    /**
     * Crea un articulo propio con stock por deposito, cargado por el endpoint real
     * ("Creacion de deposito"), SIN lotes todavia.
     *
     * @param string $nombre
     * @param array $stock_por_deposito  [address_id => cantidad]; las cantidades en 0 se omiten.
     * @return \App\Models\Article
     */
    protected function articulo_con_stock($nombre, $stock_por_deposito)
    {
        $articulo = $this->crear_articulo($nombre, ['stock' => 0]);

        foreach ($stock_por_deposito as $address_id => $cantidad) {

            if ($cantidad > 0) {
                $this->cargar_deposito($articulo, Address::find($address_id), $cantidad);
            }
        }

        return $articulo->fresh();
    }

    /**
     * Le carga stock a un deposito por el endpoint real, como el modal de crear depositos
     * ("Creacion de deposito").
     *
     * @param \App\Models\Article $articulo
     * @param \App\Models\Address $address
     * @param float $cantidad
     * @return void
     */
    protected function cargar_deposito($articulo, $address, $cantidad)
    {
        $this->postJson('api/stock-movement', [
            'model_id'                     => $articulo->id,
            'amount'                       => $cantidad,
            'to_address_id'                => $address->id,
            'concepto_stock_movement_name' => 'Creacion de deposito',
        ])->assertStatus(201);
    }

    /**
     * Crea un cliente propio con su cuenta corriente en pesos (una venta con
     * `save_current_acount` la necesita).
     *
     * @param string $nombre
     * @return \App\Models\Client
     */
    protected function crear_cliente($nombre)
    {
        $user_id = $this->usuario()->id;

        $cliente = Client::create(['name' => $nombre, 'user_id' => $user_id]);

        CreditAccount::create([
            'model_name' => 'client',
            'model_id'   => $cliente->id,
            'moneda_id'  => 1,
            'user_id'    => $user_id,
            'saldo'      => 0,
        ]);

        return $cliente;
    }

    /**
     * Crea un articulo con stock por deposito Y con lotes de partida, sembrados por SQL directo.
     *
     * Cada lote: `['code' => 'L1', 'vence' => '2027-01-10'|null, 'saldos' => [address_id => cantidad],
     * 'sin_identificar' => bool]`. El stock de cada deposito se carga primero con la suma de los
     * saldos de sus lotes (todavia sin lotes), y despues se prende `usa_lotes` y se insertan los
     * lotes con sus saldos: el invariante `address_article = suma de lotes` queda cumplido.
     *
     * @param string $nombre
     * @param array $lotes
     * @return array  [Article, [code => article_lot_id]]
     */
    protected function articulo_con_lotes($nombre, $lotes)
    {
        /** Suma de saldos por deposito = stock de partida de cada deposito. */
        $stock_por_deposito = [];

        foreach ($lotes as $lote) {
            foreach ($lote['saldos'] as $address_id => $cantidad) {
                $stock_por_deposito[$address_id] = (isset($stock_por_deposito[$address_id]) ? $stock_por_deposito[$address_id] : 0) + $cantidad;
            }
        }

        $articulo = $this->articulo_con_stock($nombre, $stock_por_deposito);

        DB::table('articles')->where('id', $articulo->id)->update(['usa_lotes' => 1]);

        /** Ids de los lotes sembrados, por codigo. */
        $ids = [];

        foreach ($lotes as $lote) {

            $ids[$lote['code']] = $this->sembrar_lote(
                $articulo,
                $lote['code'],
                isset($lote['vence']) ? $lote['vence'] : null,
                $lote['saldos'],
                !empty($lote['sin_identificar'])
            );
        }

        return [$articulo->fresh(), $ids];
    }

    /**
     * Inserta por SQL un lote con sus saldos por deposito (no toca el stock del articulo).
     *
     * @param \App\Models\Article $articulo
     * @param string $codigo
     * @param string|null $vence  'Y-m-d' o null (sin vencimiento).
     * @param array $saldos  [address_id => cantidad]
     * @param bool $sin_identificar
     * @return int  id del lote.
     */
    protected function sembrar_lote($articulo, $codigo, $vence, $saldos, $sin_identificar = false)
    {
        $ahora = Carbon::now();

        $lote_id = DB::table('article_lots')->insertGetId([
            'user_id'         => $this->usuario()->id,
            'article_id'      => $articulo->id,
            'code'            => $codigo,
            'expiration_date' => $vence,
            'is_unidentified' => $sin_identificar ? 1 : 0,
            'created_at'      => $ahora,
            'updated_at'      => $ahora,
        ]);

        foreach ($saldos as $address_id => $cantidad) {

            DB::table('article_lot_address')->insert([
                'article_lot_id' => $lote_id,
                'address_id'     => $address_id,
                'amount'         => $cantidad,
                'created_at'     => $ahora,
                'updated_at'     => $ahora,
            ]);
        }

        return $lote_id;
    }

    // ------------------------------------------------------------------------------------------
    // Llamadas a los endpoints de lotes
    // ------------------------------------------------------------------------------------------

    /**
     * Prende o apaga "Controla lotes y vencimientos" en un articulo, por el endpoint real.
     *
     * @param \App\Models\Article $articulo
     * @param int $usa_lotes
     * @return \Illuminate\Testing\TestResponse
     */
    protected function activar_lotes($articulo, $usa_lotes = 1)
    {
        return $this->putJson('api/article-lots/article/'.$articulo->id.'/usa-lotes', ['usa_lotes' => $usa_lotes]);
    }

    // ------------------------------------------------------------------------------------------
    // Lecturas de la base
    // ------------------------------------------------------------------------------------------

    /**
     * Id del lote de un articulo por codigo.
     *
     * @param \App\Models\Article|int $articulo
     * @param string $codigo
     * @return int|null
     */
    protected function lote_id($articulo, $codigo)
    {
        $id = is_object($articulo) ? $articulo->id : $articulo;

        $lote_id = DB::table('article_lots')->where('article_id', $id)->where('code', $codigo)->value('id');

        return is_null($lote_id) ? null : (int) $lote_id;
    }

    /**
     * Fila de un lote.
     *
     * @param int $lote_id
     * @return object|null
     */
    protected function lote($lote_id)
    {
        return DB::table('article_lots')->where('id', $lote_id)->first();
    }

    /**
     * Lotes "Sin identificar" de un articulo.
     *
     * @param \App\Models\Article|int $articulo
     * @return \Illuminate\Support\Collection
     */
    protected function lotes_sin_identificar($articulo)
    {
        $id = is_object($articulo) ? $articulo->id : $articulo;

        return DB::table('article_lots')->where('article_id', $id)->where('is_unidentified', 1)->get();
    }

    /**
     * Saldo de un lote en un deposito (0 si no hay fila).
     *
     * @param int|null $lote_id
     * @param int|null $address_id
     * @return float
     */
    protected function saldo($lote_id, $address_id)
    {
        if (is_null($lote_id)) {
            return 0.0;
        }

        $query = DB::table('article_lot_address')->where('article_lot_id', $lote_id);

        if (is_null($address_id)) {
            $query->whereNull('address_id');
        } else {
            $query->where('address_id', $address_id);
        }

        return (float) $query->sum('amount');
    }

    /**
     * Suma de los saldos de TODOS los lotes de un articulo en un deposito.
     *
     * @param \App\Models\Article|int $articulo
     * @param int $address_id
     * @return float
     */
    protected function suma_de_lotes($articulo, $address_id)
    {
        $id = is_object($articulo) ? $articulo->id : $articulo;

        return (float) DB::table('article_lot_address')
            ->join('article_lots', 'article_lots.id', '=', 'article_lot_address.article_lot_id')
            ->where('article_lots.article_id', $id)
            ->where('article_lot_address.address_id', $address_id)
            ->sum('article_lot_address.amount');
    }

    /**
     * Verifica el invariante del motor: en el deposito, `address_article.amount` es igual a la
     * suma de los saldos de los lotes del articulo.
     *
     * @param \App\Models\Article $articulo
     * @param int $address_id
     * @return void
     */
    protected function assert_invariante($articulo, $address_id)
    {
        $this->assertEquals(
            $this->stock_en_deposito($articulo, $address_id),
            $this->suma_de_lotes($articulo, $address_id),
            'Invariante roto: address_article.amount tiene que ser la suma de los lotes en el deposito '.$address_id.'.'
        );
    }

    /**
     * Filas de `stock_movement_lots` de un movimiento de stock, como `[article_lot_id => cantidad]`
     * (suma por lote).
     *
     * @param int $stock_movement_id
     * @return array
     */
    protected function firma_del_movimiento($stock_movement_id)
    {
        $filas = DB::table('stock_movement_lots')->where('stock_movement_id', $stock_movement_id)->get();

        $firma = [];

        foreach ($filas as $fila) {
            $firma[(int) $fila->article_lot_id] = (isset($firma[(int) $fila->article_lot_id]) ? $firma[(int) $fila->article_lot_id] : 0) + (float) $fila->amount;
        }

        return $firma;
    }

    /**
     * Movimientos de stock de una venta para un articulo.
     *
     * @param \App\Models\Sale $venta
     * @param \App\Models\Article $articulo
     * @return \Illuminate\Support\Collection
     */
    protected function movimientos_de_venta($venta, $articulo)
    {
        return StockMovement::where('sale_id', $venta->id)->where('article_id', $articulo->id)->orderBy('id')->get();
    }

    // ------------------------------------------------------------------------------------------
    // Compras
    // ------------------------------------------------------------------------------------------

    /**
     * Payload de `POST api/provider-order` para comprar UN articulo en un deposito, con lote
     * opcional. Mismas claves reales que lee `NewProviderOrderHelper::attach_articles`.
     *
     * @param \App\Models\Article $articulo
     * @param \App\Models\Address $address  Deposito que recibe.
     * @param float $cantidad
     * @param float $costo
     * @param array $pivot_extra  Claves del pivot a sumar (`lot_code`, `lot_expiration_date`...).
     * @return array
     */
    protected function payload_compra_de($articulo, $address, $cantidad, $costo, $pivot_extra = [])
    {
        $proveedor = $this->proveedor(TestingFerreteriaSeeder::PROVIDER_OTRO);

        $pivot = array_merge([
            'cost'            => $costo,
            'amount'          => $cantidad,
            'received'        => $cantidad,
            'price'           => null,
            'discount'        => null,
            'iva_id'          => $articulo->iva_id,
            'cost_in_dollars' => 0,
            'update_provider' => 1,
        ], $pivot_extra);

        return [
            'provider_id'                            => $proveedor->id,
            'address_id'                             => $address->id,
            'modo_facturacion'                       => 'manual',
            'update_prices'                          => 0,
            'update_stock'                           => 1,
            'total_with_iva'                         => 0,
            'precios_incluyen_iva'                   => 0,
            'moneda_id'                              => 2,
            'generate_current_acount'                => 0,
            'total_from_provider_order_afip_tickets' => 0,
            'provider_order_status_id'               => 1,
            'days_to_advise'                         => null,
            'numero_comprobante'                     => null,
            'articles'                               => [[
                'id'            => $articulo->id,
                'bar_code'      => $articulo->bar_code,
                'provider_code' => $articulo->provider_code,
                'pivot'         => $pivot,
            ]],
        ];
    }

    /**
     * Crea una compra por el endpoint real y la devuelve.
     *
     * @param array $payload
     * @return \App\Models\ProviderOrder
     */
    protected function crear_compra_con($payload)
    {
        $respuesta = $this->postJson('api/provider-order', $payload);

        $respuesta->assertStatus(201);

        $compra = ProviderOrder::find($respuesta->json('model.id'));

        $this->assertNotNull($compra, 'El POST no dejo la compra.');

        return $compra;
    }

    // ------------------------------------------------------------------------------------------
    // Transferencias entre depositos
    // ------------------------------------------------------------------------------------------

    /**
     * Crea un movimiento de deposito (un articulo) por el endpoint real y lo "mueve"
     * (`move-stock`), como el boton de la SPA.
     *
     * @param \App\Models\Article $articulo
     * @param \App\Models\Address $origen
     * @param \App\Models\Address $destino
     * @param float $cantidad
     * @return \App\Models\DepositMovement
     */
    protected function transferir($articulo, $origen, $destino, $cantidad)
    {
        $estado = DepositMovementStatus::whereNull('user_id')->where('name', 'En proceso')->orderBy('id')->first();

        $this->assertNotNull($estado, 'El fixture no tiene el estado fijo "En proceso".');

        $respuesta = $this->postJson('api/deposit-movement', [
            'from_address_id'            => $origen->id,
            'to_address_id'              => $destino->id,
            'deposit_movement_status_id' => $estado->id,
            'employee_id'                => null,
            'recibido_at'                => null,
            'notes'                      => 'zz transferencia de lotes',
            'articles'                   => [[
                'id'    => $articulo->id,
                'pivot' => ['amount' => $cantidad, 'article_variant_id' => null],
            ]],
        ]);

        $respuesta->assertStatus(201);

        $movimiento = DepositMovement::find($respuesta->json('model.id'));

        $this->assertNotNull($movimiento, 'El POST no dejo el movimiento de deposito.');

        $this->postJson('api/deposit-movement/'.$movimiento->id.'/move-stock')->assertStatus(200);

        return $movimiento;
    }

    /**
     * Reautentica como el dueño del fixture (para tests que cambian de usuario).
     *
     * @return void
     */
    protected function volver_al_duenio()
    {
        Auth::forgetGuards();

        $this->actingAs($this->usuario(), 'web');
    }
}
