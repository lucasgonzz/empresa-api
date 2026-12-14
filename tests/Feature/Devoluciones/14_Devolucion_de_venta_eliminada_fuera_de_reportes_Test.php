<?php

namespace Tests\Feature\Devoluciones;

use App\Http\Controllers\Helpers\CajaReportsHelper;
use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\PerformanceHelper;
use App\Http\Controllers\Helpers\contabilidad\ContabilidadRepository;
use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\Sale;
use App\Services\Mostrador\RecolectorDia;
use Carbon\Carbon;
use Tests\Feature\Stock\AuditoriaStockTestCase;

/**
 * Una devolución SIN cuenta corriente no frena el borrado de la venta (CA4) y los reportes dejan de
 * contar las devoluciones de ventas eliminadas, y las vuelven a contar al restaurarla (CA5).
 * Misión venta-eliminada-con-devolucion.
 *
 * Los cinco lectores: Estado de resultados (devoluciones y costo devuelto), reporte de caja,
 * PerformanceHelper (mes) y el informe diario del mostrador. Todo se mide POR DIFERENCIA contra lo
 * que había antes del escenario, y se fecha AYER (el mostrador habla de ayer).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 *
 * @group devoluciones
 */
class Devolucion_de_venta_eliminada_fuera_de_reportes_Test extends AuditoriaStockTestCase
{
    /** Precio y total de cada venta del escenario. */
    const PRECIO = 850;

    /** @var \Carbon\Carbon Ayer al mediodía: fecha de ventas y devoluciones. */
    protected $ayer;

    /** @var \App\Models\Client|null Cliente propio del test. */
    protected $cliente_propio = null;

    /**
     * Fecha todo lo que cree el test en ayer al mediodía.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->ayer = Carbon::now()->subDay()->setTime(12, 0, 0);

        Carbon::setTestNow($this->ayer);
    }

    /**
     * Devuelve el reloj a la normalidad.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Cliente PROPIO con su cuenta corriente (saldo absoluto desde cero).
     *
     * @return \App\Models\Client
     */
    protected function cliente_cc()
    {
        if (is_null($this->cliente_propio)) {

            $this->cliente_propio = Client::create([
                'name'    => 'zz Cliente reportes devolucion '.uniqid(),
                'user_id' => $this->usuario()->id,
            ]);

            CreditAccountHelper::crear_credit_accounts('client', $this->cliente_propio->id);
        }

        return $this->cliente_propio;
    }

    /**
     * Cuenta en pesos del cliente propio.
     *
     * @return \App\Models\CreditAccount
     */
    protected function cuenta()
    {
        return CreditAccount::where('model_name', 'client')
                            ->where('model_id', $this->cliente_cc()->id)
                            ->where('moneda_id', 1)
                            ->firstOrFail();
    }

    /**
     * Crea una venta de 1 u. a $850 y su devolución de esa unidad.
     *
     * Con `$con_cliente = false` es una venta de mostrador (CA4 a). Con cliente, la venta va a la
     * cuenta corriente y `$a_cuenta_corriente` dice si la devolución acredita en ella (CA4 b = no).
     *
     * @param string $nombre_articulo
     * @param bool $con_cliente
     * @param int $a_cuenta_corriente
     * @return array{0: \App\Models\Sale, 1: \App\Models\Article, 2: \App\Models\CurrentAcount}
     */
    protected function venta_devuelta($nombre_articulo, $con_cliente, $a_cuenta_corriente)
    {
        $articulo = $this->crear_articulo($nombre_articulo, ['stock' => 10]);

        $venta = $this->crear_venta(
            [['article' => $articulo, 'amount' => 1, 'price' => self::PRECIO]],
            $con_cliente ? [] : ['client_id' => null]
        );

        $this->assertEquals(9.0, $this->stock($articulo), 'Precondición: la venta descuenta 1.');

        $this->postJson('api/devoluciones', [
            'sale_id'                   => $venta->id,
            'client_id'                 => $venta->client_id,
            'address_id'                => $venta->address_id,
            'total_devolucion'          => self::PRECIO,
            'observaciones'             => 'zz devolucion',
            'generar_current_acount'    => $a_cuenta_corriente,
            'update_unidades_devueltas' => 1,
            'regresar_stock'            => 1,
            'facturar_nota_credito'     => null,
            'discounts'                 => [],
            'surchages'                 => [],
            'descriptions'              => [],
            'items'                     => [[
                'is_article'         => true,
                'id'                 => $articulo->id,
                'name'               => $articulo->name,
                'stock'              => $this->stock($articulo),
                'unidades_devueltas' => 1,
                'returned_amount'    => 1,
                'price_vender'       => self::PRECIO,
                'discount'           => null,
                'costo_real'         => $articulo->costo_real,
            ]],
        ])->assertStatus(201);

        $this->assertEquals(10.0, $this->stock($articulo), 'Precondición: la devolución repone 1.');

        $nota = CurrentAcount::where('sale_id', $venta->id)->where('status', 'nota_credito')->latest('id')->first();

        $this->assertNotNull($nota, 'Precondición: la devolución creó la nota de crédito.');

        return [$venta, $articulo, $nota];
    }

    /**
     * Lo que dice cada uno de los cinco lectores para el día (o el mes) de ayer.
     *
     * @return array{devoluciones: float, costo_devuelto: float, caja: float, rendimiento: float, mostrador: float}
     */
    protected function medir()
    {
        $user = $this->usuario();
        $dia = $this->ayer->toDateString();

        // CajaReportsHelper recibe el controlador como "instancia" solo para leer el usuario.
        $instancia = new class($user->id) {
            private $user_id;

            public function __construct($user_id)
            {
                $this->user_id = $user_id;
            }

            public function userId()
            {
                return $this->user_id;
            }
        };

        $rendimiento = new PerformanceHelper($this->ayer->month, $this->ayer->year, $user->id);
        $rendimiento->procesar_devoluciones();

        $informe = (new RecolectorDia())->recolectar($user, $this->ayer->copy());

        return [
            'devoluciones'   => (float) ContabilidadRepository::devoluciones($user->id, $dia, $dia),
            'costo_devuelto' => (float) ContabilidadRepository::costo_mercaderia_devuelta($user->id, $dia, $dia),
            'caja'           => (float) CajaReportsHelper::devoluciones($instancia, $dia, null),
            'rendimiento'    => (float) $rendimiento->total_devolucion,
            'mostrador'      => (float) $informe['ventas']['devoluciones'],
        ];
    }

    /**
     * Compara lo medido ahora contra la línea de base: los cuatro importes tienen que haber subido
     * `$importe` y el costo devuelto `$costo`.
     *
     * @param array $antes
     * @param float $importe
     * @param float $costo
     * @param string $momento
     * @return void
     */
    protected function assert_diferencia($antes, $importe, $costo, $momento)
    {
        $ahora = $this->medir();

        foreach (['devoluciones', 'caja', 'rendimiento', 'mostrador'] as $lector) {
            $this->assertEqualsWithDelta($importe, $ahora[$lector] - $antes[$lector], 0.01, $momento.': lector "'.$lector.'".');
        }

        $this->assertEqualsWithDelta($costo, $ahora['costo_devuelto'] - $antes['costo_devuelto'], 0.01, $momento.': costo devuelto.');
    }

    /**
     * Cuánto sumó la devolución al costo devuelto (tiene que ser positivo para que el test mida algo).
     *
     * @param array $antes
     * @return float
     */
    protected function costo_sumado($antes)
    {
        $costo = $this->medir()['costo_devuelto'] - $antes['costo_devuelto'];

        $this->assertGreaterThan(0, $costo, 'Precondición: la devolución suma costo de mercadería devuelta.');

        return $costo;
    }

    /**
     * CA4 (a): venta de mostrador con devolución sin cliente: se borra, la nota sigue.
     *
     * @test
     */
    public function venta_sin_cliente_con_devolucion_se_borra()
    {
        list($venta, $articulo, $nota) = $this->venta_devuelta('zz CA4 mostrador', false, 1);

        $this->assertNull($nota->credit_account_id, 'Precondición: sin cuenta corriente.');

        $this->deleteJson('api/sale/'.$venta->id)->assertStatus(200);

        $this->assertNull(Sale::find($venta->id));
        $this->assertEquals(10.0, $this->stock($articulo));
        $this->assertNotNull(CurrentAcount::find($nota->id), 'La nota de crédito sigue existiendo.');
    }

    /**
     * CA4 (b): venta a cuenta corriente con devolución que no acreditó en la cuenta: se borra.
     *
     * @test
     */
    public function devolucion_sin_cuenta_corriente_no_frena()
    {
        list($venta, $articulo, $nota) = $this->venta_devuelta('zz CA4 sin cc', true, 0);

        $this->assertNull($nota->credit_account_id, 'Precondición: sin cuenta corriente.');

        $this->deleteJson('api/sale/'.$venta->id)->assertStatus(200);

        $this->assertNull(Sale::find($venta->id));
        $this->assertEquals(10.0, $this->stock($articulo));
        $this->assertNotNull(CurrentAcount::find($nota->id), 'La nota de crédito sigue existiendo.');
        $this->assertEquals(0, (float) $this->cuenta()->saldo, 'El débito de la venta se borró.');
    }

    /**
     * CA5: borrada la venta, ninguno de los cinco lectores cuenta su devolución (mostrador y sin
     * cuenta corriente).
     *
     * @test
     */
    public function los_cinco_lectores_no_cuentan_la_devolucion_de_una_venta_eliminada()
    {
        // [con cliente, a cuenta corriente]: CA4 (a) y CA4 (b), cada uno con su línea de base.
        foreach ([[false, 1], [true, 0]] as $indice => $caso) {

            $antes = $this->medir();

            list($venta) = $this->venta_devuelta('zz CA5 lectores '.$indice, $caso[0], $caso[1]);

            $this->assert_diferencia($antes, self::PRECIO, $this->costo_sumado($antes), 'Antes de borrar (caso '.$indice.')');

            $this->deleteJson('api/sale/'.$venta->id)->assertStatus(200);

            $this->assert_diferencia($antes, 0, 0, 'Después de borrar (caso '.$indice.')');
        }
    }

    /**
     * CA5: al restaurar la venta, su devolución vuelve a contar.
     *
     * @test
     */
    public function restaurar_la_vuelve_a_contar()
    {
        $antes = $this->medir();

        list($venta) = $this->venta_devuelta('zz CA5 restaurar', true, 0);

        $costo = $this->costo_sumado($antes);

        $this->deleteJson('api/sale/'.$venta->id)->assertStatus(200);

        $this->assert_diferencia($antes, 0, 0, 'Después de borrar');

        $this->putJson('api/papelera/restaurar/sale/'.$venta->id)->assertStatus(200);

        $this->assertNotNull(Sale::find($venta->id));
        $this->assert_diferencia($antes, self::PRECIO, $costo, 'Después de restaurar');
    }

    /**
     * CA5 (control): la devolución de una venta viva y una nota de crédito libre (sin venta) siguen
     * contando; solo sale la de la venta eliminada.
     *
     * @test
     */
    public function nc_de_venta_viva_y_nc_libre_siguen_contando()
    {
        $antes = $this->medir();

        // Venta viva con devolución (con cliente, sin cuenta corriente).
        $this->venta_devuelta('zz CA5 viva', true, 0);

        $costo_de_la_viva = $this->costo_sumado($antes);

        // Nota de crédito libre de $500 desde la cuenta corriente.
        $this->postJson('api/current-acount/nota-credito', [
            'credit_account_id' => $this->cuenta()->id,
            'model_name'        => 'client',
            'model_id'          => $this->cliente_cc()->id,
            'form'              => ['nota_credito' => 500, 'description' => 'zz nc libre'],
        ])->assertStatus(201);

        // Venta de mostrador con devolución, que se elimina.
        list($eliminada) = $this->venta_devuelta('zz CA5 eliminada', false, 1);

        $this->deleteJson('api/sale/'.$eliminada->id)->assertStatus(200);

        $this->assert_diferencia($antes, self::PRECIO + 500, $costo_de_la_viva, 'Con la eliminada fuera');
    }
}
