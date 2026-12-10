<?php

namespace Tests\Feature\Reportes;

use App\Http\Controllers\Helpers\contabilidad\ContabilidadRepository;
use App\Models\Article;
use App\Models\Combo;
use App\Models\PromocionVinoteca;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\testing\TestingFerreteriaSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EscenariosDePlata;
use Tests\EmpresaTestCase;

/**
 * Misión costo-promos-combos (10/12/2026) — el costo de las promociones y de los combos vendidos
 * tiene que aparecer en el costo de mercadería del Estado de Resultados.
 *
 * `sales.total_cost` ya suma las tres fuentes (`SaleTotalesHelper::set_total_cost()`): artículos
 * (`article_sale`), promociones (`promocion_vinoteca_sale` x `promocion_vinotecas.cost`) y combos
 * (`combo_sale`). La tarjeta "costo de mercadería vendida" y su detalle sólo miraban la primera, así
 * que el resultado bruto salía inflado en el costo de cada promo y combo vendido.
 *
 * Escenario base de casi todos los tests, con costos distintos para saber qué fuente falta:
 *
 * | Renglón | Cantidad | Costo unitario | Costo | Precio unitario | Venta |
 * |---|---|---|---|---|---|
 * | Artículo | 2 | 100 | 200 | 200 | 400 |
 * | Promo | 3 | 60 | 180 | 150 | 450 |
 * | Combo | 2 | 45 | 90 | 120 | 240 |
 * | Total | | | **470** | | 1090 |
 *
 * Rango de fechas propio: el año **2011**, con un mes por test.
 *
 * @group reportes
 */
class Costo_De_Promos_Y_Combos_Test extends EmpresaTestCase
{
    use EscenariosDePlata;

    /** Delta de tolerancia para comparar floats. */
    const DELTA = 0.01;

    /**
     * Cada test arranca con una cuenta de costo NETO (el caso normal); el de costo bruto lo cambia.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        User::where('id', $this->usuario_de_testing()->id)->update([
            'usar_condicion_fiscal_en_costeo' => 1,
            'aplicar_iva_al_costo'            => 0,
            'condicion_iva_precios'           => User::CONDICION_RRII,
        ]);
    }

    /**
     * Limpia las ventas sembradas antes del rollback de `DatabaseTransactions`.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->limpiar_escenarios();

        parent::tearDown();
    }

    /**
     * CA1 — La tarjeta suma artículo + promo + combo y coincide con `sales.total_cost`.
     *
     * @group reportes
     * @test
     */
    public function la_tarjeta_suma_articulos_promos_y_combos()
    {
        $this->fijar_reloj_en('2011-01-10 10:00:00');

        $venta = $this->crear_venta_mixta();

        // Guard del escenario: la venta ya tiene el costo completo.
        $this->assertEqualsWithDelta(470.00, (float) $venta->total_cost, self::DELTA, 'Guard: sales.total_cost tiene que ser 470.');

        $this->assertEqualsWithDelta(
            (float) $venta->total_cost,
            $this->costo_vendido('2011-01-01', '2011-01-31'),
            self::DELTA,
            'El costo de mercadería vendida tiene que ser el mismo que el de la venta: artículo 200 + promo 180 + combo 90.'
        );
    }

    /**
     * CA2 — El detalle trae un renglón por cada línea, su suma es la tarjeta y todos linkean a la
     * venta, con la misma forma de registro de siempre.
     *
     * @group reportes
     * @test
     */
    public function el_detalle_trae_los_tres_renglones_y_cierra_con_la_tarjeta()
    {
        $this->fijar_reloj_en('2011-02-10 10:00:00');

        $venta = $this->crear_venta_mixta();

        $detalle = $this->pedir_detalle('2011-02-01', '2011-02-28');

        $this->assertCount(3, $detalle['registros'], 'Un renglón por el artículo, uno por la promo y uno por el combo.');
        $this->assertSame(3, (int) $detalle['paginacion']['total_registros']);
        $this->assertEqualsWithDelta(470.00, $this->suma($detalle['registros']), self::DELTA);
        $this->assertEqualsWithDelta(470.00, (float) $detalle['total'], self::DELTA);

        $montos = [];

        foreach ($detalle['registros'] as $registro) {
            $this->assertSame(
                ['id', 'fecha', 'descripcion', 'monto', 'link_tipo', 'link_id'],
                array_keys($registro),
                'La forma del registro no cambia.'
            );
            $this->assertSame('sale', $registro['link_tipo']);
            $this->assertEquals($venta->id, $registro['link_id'], 'link_id es el id de la VENTA.');
            $this->assertStringContainsString('— Venta N° '.$venta->num, $registro['descripcion']);

            $montos[round((float) $registro['monto'], 2).''] = $registro['descripcion'];
        }

        $this->assertStringContainsString('zz Articulo del costo', $montos['200']);
        $this->assertStringContainsString('zz Promo del costo', $montos['180']);
        $this->assertStringContainsString(' x3 — ', $montos['180']);
        $this->assertStringContainsString('zz Combo del costo', $montos['90']);
        $this->assertStringContainsString(' x2 — ', $montos['90']);
    }

    /**
     * CA3 — Paginado de a uno: tres páginas con renglones distintos que suman la tarjeta.
     *
     * @group reportes
     * @test
     */
    public function el_detalle_pagina_las_tres_fuentes_sin_repetir_renglones()
    {
        $this->fijar_reloj_en('2011-03-10 10:00:00');

        $this->crear_venta_mixta();

        $registros = [];

        foreach ([1, 2, 3] as $pagina) {
            $detalle = $this->pedir_detalle('2011-03-01', '2011-03-31', ['page' => $pagina, 'per_page' => 1]);

            $this->assertCount(1, $detalle['registros'], 'La página '.$pagina.' tiene que traer un renglón.');
            $this->assertSame(3, (int) $detalle['paginacion']['total_registros']);

            $registros[] = $detalle['registros'][0];
        }

        $descripciones = [];

        foreach ($registros as $registro) {
            $descripciones[] = $registro['descripcion'];
        }

        $this->assertCount(3, array_unique($descripciones), 'Las tres páginas traen renglones distintos.');
        $this->assertEqualsWithDelta(470.00, $this->suma($registros), self::DELTA);
    }

    /**
     * CA4 — Las promos y los combos respetan los mismos filtros que los artículos: moneda, venta
     * terminada, contenedora de facturación, venta eliminada, usuario, sucursal, empleado y lista
     * de precios.
     *
     * @group reportes
     * @test
     */
    public function las_ventas_excluidas_no_suman_sus_promos_ni_combos()
    {
        $this->fijar_reloj_en('2011-04-10 10:00:00');

        $valida = $this->crear_venta_mixta();

        // Un segundo usuario (sales.user_id tiene clave foránea contra users). Con owner_id para que
        // no dispare el sembrado de una cuenta nueva.
        $otro_usuario = User::create([
            'name'     => 'zz Otro usuario del costo',
            'email'    => 'zz-costo-'.uniqid().'@example.test',
            'password' => bcrypt(uniqid()),
            'owner_id' => $this->usuario_de_testing()->id,
        ])->id;

        $excluidas = [
            ['moneda_id' => 2],
            ['terminada' => 0],
            ['is_consolidacion_facturacion' => 1],
            ['deleted_at' => '2011-04-11 00:00:00'],
            ['user_id' => $otro_usuario],
        ];

        foreach ($excluidas as $cambio) {
            DB::table('sales')->where('id', $this->crear_venta_mixta()->id)->update($cambio);
        }

        $this->assertEqualsWithDelta(470.00, $this->costo_vendido('2011-04-01', '2011-04-30'), self::DELTA);

        $detalle = $this->pedir_detalle('2011-04-01', '2011-04-30');

        $this->assertSame(3, (int) $detalle['paginacion']['total_registros']);
        $this->assertEqualsWithDelta(470.00, $this->suma($detalle['registros']), self::DELTA);

        // La venta en dólares sí aparece, completa, cuando se pide esa moneda.
        $en_dolares = $this->pedir_detalle('2011-04-01', '2011-04-30', ['moneda' => 'dolares']);

        $this->assertEqualsWithDelta(470.00, $this->suma($en_dolares['registros']), self::DELTA);

        // Sucursal, empleado y lista de precios: sólo la venta marcada con ese valor.
        DB::table('sales')->where('id', $valida->id)->update([
            'address_id'    => 900001,
            'employee_id'   => 900002,
            'price_type_id' => 900003,
        ]);

        $this->crear_venta_mixta();

        $usuario = $this->usuario_de_testing()->id;

        foreach (['address_id' => 900001, 'employee_id' => 900002, 'price_type_id' => 900003] as $filtro => $valor) {
            $this->assertEqualsWithDelta(
                470.00,
                ContabilidadRepository::costo_mercaderia_vendida($usuario, '2011-04-01', '2011-04-30', [$filtro => $valor]),
                self::DELTA,
                'Tarjeta filtrada por '.$filtro
            );

            $filtrado = ContabilidadRepository::costo_mercaderia_vendida_detalle($usuario, '2011-04-01', '2011-04-30', [$filtro => $valor]);

            $this->assertSame(3, (int) $filtrado['total'], 'Detalle filtrado por '.$filtro);
        }
    }

    /**
     * CA5 — Cuenta con el costo BRUTO: el artículo sale neto de IVA y la promo y el combo entran
     * tal como los suma `set_total_cost()` (no tienen alícuota propia).
     *
     * @group reportes
     * @test
     */
    public function con_costo_bruto_se_netea_el_articulo_y_no_la_promo_ni_el_combo()
    {
        User::where('id', $this->usuario_de_testing()->id)->update([
            'usar_condicion_fiscal_en_costeo' => 0,
            'aplicar_iva_al_costo'            => 1,
        ]);

        $this->fijar_reloj_en('2011-05-10 10:00:00');

        $venta = $this->crear_venta_mixta(['costo_articulo' => 121]);

        // Guard: 121 x 2 + 180 + 90 = 512.
        $this->assertEqualsWithDelta(512.00, (float) $venta->total_cost, self::DELTA);

        // 200 netos del artículo + 180 + 90.
        $this->assertEqualsWithDelta(470.00, $this->costo_vendido('2011-05-01', '2011-05-31'), self::DELTA);

        $detalle = $this->pedir_detalle('2011-05-01', '2011-05-31');

        $this->assertEqualsWithDelta(470.00, $this->suma($detalle['registros']), self::DELTA);
    }

    /**
     * CA6 — Una promo borrada después de venderse sigue aportando su costo.
     *
     * @group reportes
     * @test
     */
    public function una_promo_borrada_sigue_aportando_su_costo()
    {
        $this->fijar_reloj_en('2011-06-10 10:00:00');

        $this->crear_venta_mixta();

        PromocionVinoteca::where('name', 'like', 'zz Promo del costo%')->delete();

        $this->assertEqualsWithDelta(470.00, $this->costo_vendido('2011-06-01', '2011-06-30'), self::DELTA);

        $detalle = $this->pedir_detalle('2011-06-01', '2011-06-30');

        $this->assertEqualsWithDelta(470.00, $this->suma($detalle['registros']), self::DELTA);
    }

    /**
     * CA6 — Promo y combo sin costo cargado: aportan 0, aparecen en el detalle y no rompen nada.
     *
     * @group reportes
     * @test
     */
    public function una_promo_y_un_combo_sin_costo_aportan_cero()
    {
        $this->fijar_reloj_en('2011-07-10 10:00:00');

        $this->crear_venta_mixta(['costo_promo' => null, 'costo_combo' => null]);

        $this->assertEqualsWithDelta(200.00, $this->costo_vendido('2011-07-01', '2011-07-31'), self::DELTA);

        $detalle = $this->pedir_detalle('2011-07-01', '2011-07-31');

        $this->assertCount(3, $detalle['registros']);
        $this->assertEqualsWithDelta(200.00, $this->suma($detalle['registros']), self::DELTA);
    }

    /**
     * CA7 — El Estado de Resultados refleja el costo completo y el resultado bruto que queda.
     *
     * @group reportes
     * @test
     */
    public function el_estado_de_resultados_usa_el_costo_completo()
    {
        $this->fijar_reloj_en('2011-08-10 10:00:00');

        $this->crear_venta_mixta();

        $response = $this->getJson('api/reportes/estado-resultados?desde=2011-08-01&hasta=2011-08-31&moneda=pesos');

        $response->assertStatus(200);

        $estado = $response->json('estado_resultados');

        $this->assertEqualsWithDelta(1090.00, (float) $estado['ventas_netas'], self::DELTA, 'Guard del escenario.');
        $this->assertEqualsWithDelta(470.00, (float) $estado['costo_mercaderia_vendida'], self::DELTA);
        $this->assertEqualsWithDelta(620.00, (float) $estado['resultado_bruto'], self::DELTA);
    }

    /**
     * Regresión — Una venta sólo con artículos informa exactamente lo mismo que antes, incluida la
     * descripción del renglón.
     *
     * @group reportes
     * @test
     */
    public function una_venta_solo_con_articulos_no_cambia()
    {
        $this->fijar_reloj_en('2011-09-10 10:00:00');

        $venta = $this->crear_venta_mixta(['solo_articulo' => true]);

        $this->assertEqualsWithDelta(200.00, $this->costo_vendido('2011-09-01', '2011-09-30'), self::DELTA);

        $detalle = $this->pedir_detalle('2011-09-01', '2011-09-30');
        $linea = DB::table('article_sale')->where('sale_id', $venta->id)->first();

        $this->assertCount(1, $detalle['registros']);
        $this->assertSame($linea->id, $detalle['registros'][0]['id']);
        $this->assertSame(
            ($linea->name ?: 'Artículo').' x'.$linea->amount.' — Venta N° '.$venta->num,
            $detalle['registros'][0]['descripcion']
        );
    }

    // =========================================================================================
    // Helpers del archivo
    // =========================================================================================

    /**
     * Usuario dueño del fixture de testing.
     *
     * @return \App\Models\User
     */
    protected function usuario_de_testing()
    {
        return User::where('email', TestingFerreteriaSeeder::USER_EMAIL)->firstOrFail();
    }

    /**
     * Crea, contra `POST api/sale`, una venta de contado con un artículo, una promo y un combo.
     *
     * @param  array $opciones `costo_articulo`, `costo_promo`, `costo_combo` (admiten null) y
     *                         `solo_articulo` para dejar afuera la promo y el combo.
     * @return \App\Models\Sale
     */
    protected function crear_venta_mixta(array $opciones = [])
    {
        $opciones = array_merge([
            'costo_articulo' => 100,
            'costo_promo'    => 60,
            'costo_combo'    => 45,
            'solo_articulo'  => false,
        ], $opciones);

        $user_id = $this->usuario_de_testing()->id;

        $articulo = Article::create([
            'name'       => 'zz Articulo del costo '.uniqid(),
            'user_id'    => $user_id,
            'costo_real' => $opciones['costo_articulo'],
        ]);

        $items = [[
            'is_article'   => true,
            'id'           => $articulo->id,
            'price_vender' => 200,
            'amount'       => 2,
            'costo_real'   => $opciones['costo_articulo'],
        ]];

        $total = 400;

        if (!$opciones['solo_articulo']) {
            $promo = PromocionVinoteca::create([
                'name'        => 'zz Promo del costo '.uniqid(),
                'user_id'     => $user_id,
                'cost'        => $opciones['costo_promo'],
                'final_price' => 150,
                'stock'       => 50,
            ]);

            $combo = Combo::create([
                'num'     => 980000 + random_int(1, 9999),
                'name'    => 'zz Combo del costo '.uniqid(),
                'user_id' => $user_id,
                'cost'    => $opciones['costo_combo'],
                'price'   => 120,
            ]);

            $combo->articles()->attach($articulo->id, ['amount' => 1]);

            $items[] = [
                'is_promocion_vinoteca' => true,
                'id'                    => $promo->id,
                'name'                  => $promo->name,
                'price_vender'          => 150,
                'amount'                => 3,
            ];

            $items[] = [
                'is_combo'     => true,
                'id'           => $combo->id,
                'name'         => $combo->name,
                'price_vender' => 120,
                'amount'       => 2,
                'articles'     => [['id' => $articulo->id, 'pivot' => ['amount' => 1]]],
            ];

            $total = 1090;
        }

        $venta = $this->crear_venta_cobrada(
            TestingFerreteriaSeeder::CAJA_EFECTIVO,
            TestingFerreteriaSeeder::PAGO_EFECTIVO,
            $total,
            ['items' => $items]
        );

        // Guard del escenario: sin las líneas persistidas, las aserciones medirían otra cosa.
        $esperadas = $opciones['solo_articulo'] ? 0 : 1;

        $this->assertSame(1, DB::table('article_sale')->where('sale_id', $venta->id)->count(), 'Guard: línea de artículo.');
        $this->assertSame($esperadas, DB::table('promocion_vinoteca_sale')->where('sale_id', $venta->id)->count(), 'Guard: línea de promo.');
        $this->assertSame($esperadas, DB::table('combo_sale')->where('sale_id', $venta->id)->count(), 'Guard: línea de combo.');

        return Sale::find($venta->id);
    }

    /**
     * La tarjeta "costo de mercadería vendida" del período, en pesos.
     *
     * @param  string $desde
     * @param  string $hasta
     * @return float
     */
    protected function costo_vendido($desde, $hasta)
    {
        return ContabilidadRepository::costo_mercaderia_vendida($this->usuario_de_testing()->id, $desde, $hasta);
    }

    /**
     * Pega contra `GET api/reportes/detalle` con el concepto del costo de mercadería vendida.
     *
     * @param  string $desde
     * @param  string $hasta
     * @param  array  $extra Parámetros adicionales (`page`, `per_page`, `moneda`).
     * @return array
     */
    protected function pedir_detalle($desde, $hasta, array $extra = [])
    {
        $response = $this->getJson('api/reportes/detalle?'.http_build_query(array_merge([
            'concepto' => 'costo_mercaderia_vendida',
            'desde'    => $desde,
            'hasta'    => $hasta,
        ], $extra)));

        $response->assertStatus(200);

        return $response->json();
    }

    /**
     * Suma de los montos de los renglones de un detalle.
     *
     * @param  array $registros
     * @return float
     */
    protected function suma(array $registros)
    {
        $suma = 0.0;

        foreach ($registros as $registro) {
            $suma += (float) $registro['monto'];
        }

        return $suma;
    }
}
