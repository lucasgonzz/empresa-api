<?php

namespace Tests\Feature\Sales;

use App\Models\Sale;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\Hash;
use Tests\EmpresaTestCase;

/**
 * Misión soporte-t216-m86 (ticket #216, cliente Únicas): listado de Por entregar > Ventas.
 *
 * Síntoma: las ventas con `fecha_entrega` que nacen de un pedido web (terminada = 0 y
 * to_check = checked = confirmed = 0) no aparecían en la carga inicial, pero sí al pulsar Buscar.
 *
 * Contrato (PLAN §2.2 y §6):
 *  - GET api/sale/from-date/por_entregar (sin fechas): soloVentasReales + terminada = 0 +
 *    (fecha_entrega NOT NULL OR to_check OR checked OR confirmed). Incluye atrasadas y futuras.
 *  - GET api/sale/por-entregar/{desde}/{hasta}: pendientes con fecha_entrega entre `desde 00:00:00`
 *    y `hasta 23:59:59` (el último día entra completo). Fecha inválida o desde > hasta: 422 con
 *    `message` (nunca 500).
 *
 * Fixture V1..V11 del plan §6, fechas relativas a Carbon::today(); las aserciones se filtran a los
 * ids creados por el test (la base sembrada tiene otras ventas).
 *
 * Estado esperado HOY (antes de implementar): CA1, CA2 (los dos de rango), CA3 (los tres) fallan.
 * No-regresión que ya pasa: ver test_las_ventas_que_nunca_deben_aparecer_no_aparecen.
 *
 * DatabaseTransactions (vía EmpresaTestCase). PHP 7.4: sin match, str_contains ni argumentos nombrados.
 */
class Por_entregar_listado_y_rango_Test extends EmpresaTestCase
{
    /** @var array Ids de las ventas del fixture, por nombre (V1..V11). */
    protected $v = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_fixture();
    }

    /**
     * Id del comercio del fixture.
     *
     * @return int
     */
    protected function user_id()
    {
        return (int) User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail()->id;
    }

    /**
     * Fecha `Y-m-d` relativa a hoy.
     *
     * @param  int  $dias
     * @return string
     */
    protected function dia($dias)
    {
        return Carbon::today()->addDays($dias)->format('Y-m-d');
    }

    /**
     * Venta guardada directo en la base (lo que se mide es el listado).
     *
     * @param  array  $overrides
     * @return \App\Models\Sale
     */
    protected function venta($overrides = [])
    {
        return Sale::create(array_merge([
            'user_id'                    => $this->user_id(),
            'client_id'                  => null,
            'omitir_en_cuenta_corriente' => 0,
            'save_current_acount'        => 0,
            'terminada'                  => 0,
            'to_check'                   => 0,
            'checked'                    => 0,
            'confirmed'                  => 0,
            'is_cerrada'                 => 0,
            'discount_stock'             => 0,
            'iva_aplicado'               => 0,
            'moneda_id'                  => 1,
            'sub_total'                  => 100,
            'total'                      => 100,
        ], $overrides));
    }

    /**
     * Arma V1..V11 (PLAN §6).
     *
     * @return void
     */
    protected function armar_fixture()
    {
        $hoy = Carbon::today();

        $otro = User::create([
            'name'     => 'Otro comercio por entregar',
            'email'    => 'otro-por-entregar-' . uniqid() . '@test.local',
            'password' => Hash::make('secret'),
        ]);

        $this->v['V1']  = $this->venta(['fecha_entrega' => $hoy->copy()->addDays(2)->setTime(10, 0)])->id;
        $this->v['V2']  = $this->venta(['fecha_entrega' => $hoy->copy()->addDays(5)->setTime(0, 0)])->id;
        $this->v['V3']  = $this->venta(['fecha_entrega' => $hoy->copy()->addDays(7)->setTime(15, 30)])->id;
        $this->v['V4']  = $this->venta(['fecha_entrega' => $hoy->copy()->setTime(9, 0)])->id;
        $this->v['V5']  = $this->venta(['terminada' => 1, 'terminada_at' => Carbon::now(), 'confirmed' => 1, 'fecha_entrega' => $hoy->copy()->addDay()])->id;
        $this->v['V6']  = $this->venta(['user_id' => $otro->id, 'fecha_entrega' => $hoy->copy()->addDay()])->id;
        $this->v['V7']  = $this->venta(['confirmed' => 1, 'is_consolidacion_facturacion' => 1, 'fecha_entrega' => $hoy->copy()->addDay()])->id;
        $this->v['V8']  = $this->venta(['confirmed' => 1, 'fecha_entrega' => null])->id;
        $this->v['V9']  = $this->venta(['fecha_entrega' => $hoy->copy()->subDays(3)->setTime(11, 0)])->id;
        $this->v['V10'] = $this->venta(['checked' => 1, 'fecha_entrega' => $hoy->copy()->addDays(3)])->id;
        $this->v['V11'] = $this->venta(['fecha_entrega' => $hoy->copy()->addDays(8)->setTime(0, 0)])->id;
    }

    /**
     * Nombres (V1..V11, ordenados por número) de las ventas del fixture presentes en una respuesta.
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @return array
     */
    protected function nombres_en($respuesta)
    {
        $ids = collect($respuesta->json('models'))->pluck('id')->all();

        $nombres = [];

        foreach ($this->v as $nombre => $id) {
            if (in_array($id, $ids)) {
                $nombres[] = $nombre;
            }
        }

        sort($nombres, SORT_NATURAL);

        return $nombres;
    }

    /**
     * CA1. Carga inicial: todas las pendientes con fecha (atrasadas, de hoy, futuras, de pedido web
     * con flags en 0) más las que ya llegaban por flags (V8, V10). No V5, V6, V7.
     * Hoy devuelve {V7?, V8, V10}: faltan V1, V2, V3, V4, V9, V11.
     *
     * @group sales
     * @test
     */
    public function test_listado_inicial_incluye_pendientes_de_pedido_web_y_atrasadas()
    {
        $respuesta = $this->getJson('api/sale/from-date/por_entregar')->assertStatus(200);

        $this->assertSame(
            ['V1', 'V10', 'V11', 'V2', 'V3', 'V4', 'V8', 'V9'],
            $this->nombres_en($respuesta),
            'La carga inicial de Por entregar tiene que traer todas las pendientes con fecha (también las de pedido web con flags en 0).'
        );
    }

    /**
     * No-regresión (puede pasar hoy, ver el docblock de la clase): terminadas (V5), de otro comercio
     * (V6) y consolidación de facturación (V7) nunca aparecen, ni en el listado ni en el rango.
     * V7 SÍ aparece hoy en el listado inicial (index no usa soloVentasReales): este test va por el
     * rango, donde ya se excluye, y por V5/V6 en el listado inicial.
     *
     * @group sales
     * @test
     */
    public function test_las_ventas_que_nunca_deben_aparecer_no_aparecen()
    {
        $inicial = $this->nombres_en($this->getJson('api/sale/from-date/por_entregar')->assertStatus(200));
        $rango   = $this->nombres_en(
            $this->getJson('api/sale/por-entregar/' . $this->dia(-10) . '/' . $this->dia(10))->assertStatus(200)
        );

        foreach (['V5', 'V6'] as $nombre) {
            $this->assertNotContains($nombre, $inicial, $nombre . ' no puede estar en el listado inicial.');
        }

        foreach (['V5', 'V6', 'V7', 'V8'] as $nombre) {
            $this->assertNotContains($nombre, $rango, $nombre . ' no puede estar en el rango.');
        }
    }

    /**
     * CA2. El rango hoy..hoy+7 incluye el último día completo (V3 a las 15:30) y deja afuera
     * V9 (atrasada), V11 (hoy+8), V8 (sin fecha). Hoy falta V3.
     *
     * @group sales
     * @test
     */
    public function test_rango_incluye_el_ultimo_dia_completo()
    {
        $respuesta = $this->getJson('api/sale/por-entregar/' . $this->dia(0) . '/' . $this->dia(7))
                          ->assertStatus(200);

        $this->assertSame(
            ['V1', 'V10', 'V2', 'V3', 'V4'],
            $this->nombres_en($respuesta),
            'El rango tiene que incluir el último día completo (V3 a las 15:30) y dejar afuera lo atrasado y el día siguiente.'
        );
    }

    /**
     * CA2. Rango de un solo día en el borde: hoy+7..hoy+7 trae sólo V3. Hoy devuelve vacío.
     *
     * @group sales
     * @test
     */
    public function test_rango_de_un_dia()
    {
        $respuesta = $this->getJson('api/sale/por-entregar/' . $this->dia(7) . '/' . $this->dia(7))
                          ->assertStatus(200);

        $this->assertSame(['V3'], $this->nombres_en($respuesta));
    }

    /**
     * CA3. Rango invertido: 422 con el texto exacto, nunca 200 vacío ni 500.
     *
     * @group sales
     * @test
     */
    public function test_rango_invertido_da_422_con_mensaje()
    {
        $this->getJson('api/sale/por-entregar/' . $this->dia(7) . '/' . $this->dia(0))
             ->assertStatus(422)
             ->assertJson(['message' => 'La fecha «Desde» no puede ser posterior a «Hasta».']);
    }

    /**
     * CA3. Fecha mal escrita en «Desde»: 422 con el texto exacto.
     *
     * @group sales
     * @test
     */
    public function test_fecha_mal_escrita_da_422()
    {
        $this->getJson('api/sale/por-entregar/abc/' . $this->dia(0))
             ->assertStatus(422)
             ->assertJson(['message' => 'La fecha «Desde» no es válida.']);
    }

    /**
     * CA3. Fecha imposible en «Hasta» (30 de febrero): 422 con el texto exacto.
     *
     * @group sales
     * @test
     */
    public function test_fecha_imposible_da_422()
    {
        $this->getJson('api/sale/por-entregar/' . $this->dia(0) . '/2026-02-30')
             ->assertStatus(422)
             ->assertJson(['message' => 'La fecha «Hasta» no es válida.']);
    }
}
