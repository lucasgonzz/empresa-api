<?php

namespace Tests\Feature\VentasEliminadas;

use App\Models\Address;
use App\Models\Article;
use App\Models\CurrentAcount;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión ventas-eliminadas-y-devoluciones — CA5 de PLAN.md §6 (lado API).
 *
 * Cada venta del listado paginado de Ventas trae `devoluciones_count`: la cantidad de notas de crédito
 * que tienen artículos (una nota de monto libre, sin artículos, no cuenta). Se calcula con UNA
 * subconsulta del mismo SELECT del listado: la cantidad de consultas del pedido no crece con la cantidad
 * de ventas con devoluciones.
 *
 * Las ventas y las notas se crean directo (como en `Sales/20_Listado_De_Ventas_Paginado_Test`) en un día
 * fijo y lejano, para no mezclarse con el fixture.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 *
 * @group sales
 */
class Devoluciones_en_el_listado_Test extends EmpresaTestCase
{
    /** Día fijo y lejano de las ventas de esta suite. */
    const DIA = '2037-07-20';

    /** @var User Dueño del fixture. */
    protected $dueno;

    /** @var \App\Models\Article Artículo propio de la suite, devuelto en las notas con renglones. */
    protected $articulo;

    /**
     * Carga el dueño del fixture y crea el artículo de las notas.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dueno = User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();

        $this->articulo = Article::create(['name' => 'Artículo listado devoluciones', 'user_id' => $this->dueno->id]);
    }

    /**
     * Venta mínima del día fijo, creada directo (mismo molde que el test del listado paginado).
     *
     * @return \App\Models\Sale
     */
    protected function crear_venta()
    {
        $address = Address::where('user_id', $this->dueno->id)->orderBy('id')->first();

        return Sale::create([
            'user_id'                      => $this->dueno->id,
            'address_id'                   => is_null($address) ? null : $address->id,
            'moneda_id'                    => 1,
            'total'                        => 100,
            'sub_total'                    => 100,
            'total_cost'                   => 60,
            'ganancia'                     => 40,
            'terminada'                    => 1,
            'confirmed'                    => 1,
            'omitir_en_cuenta_corriente'   => 1,
            'is_consolidacion_facturacion' => 0,
            'created_at'                   => self::DIA.' 12:00:00',
            'terminada_at'                 => self::DIA.' 12:00:00',
        ]);
    }

    /**
     * Nota de crédito de la venta; con $con_articulos adjunta un renglón (una devolución real), sin eso
     * es una nota de monto libre.
     *
     * @param \App\Models\Sale $venta
     * @param bool $con_articulos
     * @return \App\Models\CurrentAcount
     */
    protected function crear_nota($venta, $con_articulos)
    {
        $nota = CurrentAcount::create([
            'detalle'   => 'Nota Credito N°'.rand(1000, 9999),
            'haber'     => 100,
            'status'    => 'nota_credito',
            'sale_id'   => $venta->id,
            'client_id' => null,
            'user_id'   => $this->dueno->id,
            'moneda_id' => 1,
        ]);

        if ($con_articulos) {
            $nota->articles()->attach($this->articulo->id, ['amount' => 1, 'price' => 100, 'cost' => 0, 'discount' => 0]);
        }

        return $nota;
    }

    /**
     * Pide la primera página del listado del día fijo.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function listado()
    {
        $respuesta = $this->getJson('api/sale/from-date/ventas/'.self::DIA.'?per_page=25&page=1');

        $respuesta->assertStatus(200);

        return $respuesta;
    }

    /**
     * Fila del listado con ese id de venta, o null.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta
     * @param int $venta_id
     * @return array|null
     */
    protected function fila($respuesta, $venta_id)
    {
        foreach ((array) $respuesta->json('models.data') as $fila) {
            if ((int) $fila['id'] === (int) $venta_id) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * Cantidad de consultas SQL que dispara el pedido del listado.
     *
     * @return int
     */
    protected function consultas_del_listado()
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->listado();

        $cantidad = count(DB::getQueryLog());

        DB::disableQueryLog();

        return $cantidad;
    }

    /**
     * CA5: la venta con 2 notas con artículos trae 2, la que no tiene ninguna trae 0 y una nota de monto
     * libre de la misma venta no suma.
     *
     * @test
     */
    public function cuenta_solo_notas_con_articulos()
    {
        $con_devoluciones = $this->crear_venta();
        $sin_devoluciones = $this->crear_venta();

        $this->crear_nota($con_devoluciones, true);
        $this->crear_nota($con_devoluciones, true);

        $respuesta = $this->listado();

        $fila_con = $this->fila($respuesta, $con_devoluciones->id);
        $fila_sin = $this->fila($respuesta, $sin_devoluciones->id);

        $this->assertNotNull($fila_con, 'La venta con devoluciones no salió en el listado.');
        $this->assertNotNull($fila_sin, 'La venta sin devoluciones no salió en el listado.');

        $this->assertArrayHasKey('devoluciones_count', $fila_con, 'Cada venta del listado tiene que traer devoluciones_count.');
        $this->assertSame(2, (int) $fila_con['devoluciones_count']);
        $this->assertSame(0, (int) $fila_sin['devoluciones_count']);

        // Una nota de monto libre (sin artículos) de la misma venta no es una devolución.
        $this->crear_nota($con_devoluciones, false);

        $fila_despues = $this->fila($this->listado(), $con_devoluciones->id);

        $this->assertSame(2, (int) $fila_despues['devoluciones_count'], 'Una nota sin artículos no puede sumar al badge.');
    }

    /**
     * CA5: con 3 ventas con devoluciones el pedido hace las MISMAS consultas que con 1 (el conteo no es
     * una consulta por fila).
     *
     * @test
     */
    public function el_listado_no_suma_consultas_por_fila()
    {
        $primera = $this->crear_venta();
        $this->crear_nota($primera, true);
        $this->crear_nota($primera, true);

        // Pedido de calentamiento: cachés de permisos, configuración y demás de la primera vez.
        $this->listado();

        $con_una = $this->consultas_del_listado();

        $fila = $this->fila($this->listado(), $primera->id);
        $this->assertNotNull($fila);
        $this->assertSame(2, (int) (isset($fila['devoluciones_count']) ? $fila['devoluciones_count'] : -1), 'Sin devoluciones_count no hay nada que medir.');

        $segunda = $this->crear_venta();
        $this->crear_nota($segunda, true);

        $tercera = $this->crear_venta();
        $this->crear_nota($tercera, true);
        $this->crear_nota($tercera, true);

        $con_tres = $this->consultas_del_listado();

        $respuesta = $this->listado();

        foreach ([$primera, $segunda, $tercera] as $venta) {
            $fila_de_la_venta = $this->fila($respuesta, $venta->id);

            $this->assertNotNull($fila_de_la_venta);
            $this->assertGreaterThan(0, (int) (isset($fila_de_la_venta['devoluciones_count']) ? $fila_de_la_venta['devoluciones_count'] : 0), 'Cada venta con devoluciones trae su cantidad.');
        }

        $this->assertSame($con_una, $con_tres, 'El listado con 3 ventas con devoluciones hizo más consultas que con 1: el conteo es por fila.');
    }
}
