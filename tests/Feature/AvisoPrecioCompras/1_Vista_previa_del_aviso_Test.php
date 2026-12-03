<?php

namespace Tests\Feature\AvisoPrecioCompras;

use App\Models\Article;
use App\Models\ExtencionEmpresa;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Aviso de precio en compras - vista previa (`POST api/provider-order/price-warnings`).
 *
 * Cubre CA1, CA2, CA3 (cuentas del aviso), CA7 (formulas afectadas) y CA8 (permisos, tope y consultas
 * acotadas). Los casos de IVA, moneda y edicion de una compra guardada viven en el archivo 2.
 *
 * 🔴 Rojo esperado ANTES de construir: la ruta no existe (404 en vez de 200).
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Vista_previa_del_aviso_Test extends AvisoPrecioComprasTestCase
{
    /**
     * CA1: el azucar de 1.350 que ahora cuesta 1.500, con una compra anterior a 1.300.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_sube_mas_del_umbral()
    {
        $azucar = $this->azucar();

        $respuesta = $this->pedir_avisos([$this->renglon($azucar, 1500)]);

        $respuesta->assertStatus(200);

        $this->assertEquals(10, (float) $respuesta->json('umbral'), 'El umbral por defecto es 10 %.');
        $this->assertTrue((bool) $respuesta->json('can_see_cost'), 'El dueño ve los costos.');

        $fila = $this->fila($respuesta, $azucar->id);

        $this->assertNotNull($fila, 'El azucar tiene que venir en `rows`.');

        $this->assertEqualsWithDelta(1500, (float) $fila['costo_nuevo'], 0.01);
        $this->assertEqualsWithDelta(1350, (float) $fila['costo_actual'], 0.01);
        $this->assertEqualsWithDelta(1300, (float) $fila['ultimo_costo_proveedor'], 0.01);
        $this->assertStringStartsWith('2026-11-20', (string) $fila['ultima_compra_fecha']);
        $this->assertEqualsWithDelta(11.11, (float) $fila['variacion_porcentaje'], 0.001);
        $this->assertEqualsWithDelta(15.38, (float) $fila['variacion_proveedor_porcentaje'], 0.001);
        $this->assertSame('sube', $fila['sentido']);
        $this->assertTrue($fila['supera_umbral']);
        $this->assertNull($fila['motivo_sin_variacion']);
    }

    /**
     * CA2: dentro del umbral, en el borde exacto (10,00 con umbral 10 NO avisa), bajando y sin cambio.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_dentro_borde_baja_igual()
    {
        $azucar = $this->azucar();

        $dentro = $this->aviso_de($azucar, 1400);
        $this->assertEqualsWithDelta(3.70, (float) $dentro['variacion_porcentaje'], 0.001);
        $this->assertSame('sube', $dentro['sentido']);
        $this->assertFalse($dentro['supera_umbral'], '3,70 % no supera el 10 %.');

        $borde = $this->aviso_de($azucar, 1485);
        $this->assertEqualsWithDelta(10.00, (float) $borde['variacion_porcentaje'], 0.001);
        $this->assertFalse($borde['supera_umbral'], 'El umbral es estricto: 10,00 con umbral 10 no avisa.');

        $baja = $this->aviso_de($azucar, 1200);
        $this->assertEqualsWithDelta(-11.11, (float) $baja['variacion_porcentaje'], 0.001);
        $this->assertSame('baja', $baja['sentido']);
        $this->assertTrue($baja['supera_umbral'], 'Una baja de mas del 10 % tambien avisa.');

        $igual = $this->aviso_de($azucar, 1350);
        $this->assertEqualsWithDelta(0.00, (float) $igual['variacion_porcentaje'], 0.001);
        $this->assertSame('igual', $igual['sentido']);
        $this->assertFalse($igual['supera_umbral']);
    }

    /**
     * CA3: sin costo anterior (articulo sin costo), sin compra previa al proveedor y sin costo nuevo.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_sin_costo_anterior()
    {
        $sin_costo = $this->crear_articulo('Articulo sin costo aviso', null);

        $fila = $this->aviso_de($sin_costo, 1500);

        $this->assertNull($fila['variacion_porcentaje'], 'Sin costo anterior no hay variacion.');
        $this->assertSame('sin_costo_anterior', $fila['motivo_sin_variacion']);
        $this->assertFalse($fila['supera_umbral']);
        $this->assertNull($fila['ultimo_costo_proveedor']);

        /* Con costo actual pero sin ninguna compra previa a P: el ultimo costo del proveedor viene vacio. */
        $harina = $this->crear_articulo('Harina aviso', 1000);

        $fila = $this->aviso_de($harina, 1100);

        $this->assertNull($fila['ultimo_costo_proveedor'], 'Sin compra previa a P no hay ultimo costo del proveedor.');
        $this->assertNull($fila['ultima_compra_fecha']);
        $this->assertNull($fila['variacion_proveedor_porcentaje']);
        $this->assertEqualsWithDelta(10.00, (float) $fila['variacion_porcentaje'], 0.001, 'La comparacion contra el costo actual sigue andando.');

        /* Un renglon sin costo nuevo no se compara. */
        $fila = $this->aviso_de($harina, null);

        $this->assertNull($fila['variacion_porcentaje']);
        $this->assertSame('sin_costo_nuevo', $fila['motivo_sin_variacion']);
    }

    /**
     * CA7: con `formulas_produccion`, el insumo usado en 2 formulas trae el total y sus 2 nombres.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_formulas_afectadas()
    {
        $this->dar_formulas_produccion();

        $azucar = $this->azucar();
        $otro_insumo = $this->crear_articulo('Insumo en una sola formula', 500);

        $helado = $this->crear_articulo('Helado de crema aviso', 3000);
        $alfajor = $this->crear_articulo('Alfajor aviso', 800);
        $postre = $this->crear_articulo('Postre aviso', 900);

        $this->crear_formula($helado, [$azucar]);
        $this->crear_formula($alfajor, [$azucar, $otro_insumo]);
        $this->crear_formula($postre, [$otro_insumo]);

        $fila = $this->aviso_de($azucar, 1500);

        $this->assertSame(2, (int) $fila['formulas_total'], 'El azucar se usa en 2 formulas.');
        $this->assertCount(2, $fila['formulas']);
        $this->assertContains('Helado de crema aviso', $fila['formulas']);
        $this->assertContains('Alfajor aviso', $fila['formulas']);
        $this->assertNotContains('Postre aviso', $fila['formulas'], 'El postre no usa azucar.');

        $fila = $this->aviso_de($otro_insumo, 600);

        $this->assertSame(2, (int) $fila['formulas_total']);
    }

    /**
     * CA7: sin la extension de formulas el total es 0 y no se consulta `article_recipe_route`.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_sin_formulas_produccion_no_consulta()
    {
        $azucar = $this->azucar();
        $helado = $this->crear_articulo('Helado sin extension aviso', 3000);

        /* Las filas de la formula existen en la base, pero el dueño no tiene la extension. */
        $this->crear_formula($helado, [$azucar]);

        $this->assertFalse(
            collect($this->owner->fresh()->extencions)->contains('slug', 'formulas_produccion'),
            'Premisa: el dueño no tiene formulas_produccion.'
        );

        $consultas = $this->consultas_de(function () use ($azucar) {
            $respuesta = $this->pedir_avisos([$this->renglon($azucar, 1500)]);

            $respuesta->assertStatus(200);

            $fila = $this->fila($respuesta, $azucar->id);

            $this->assertNotNull($fila);
            $this->assertSame(0, (int) $fila['formulas_total'], 'Sin formulas_produccion el total es 0.');
            $this->assertEmpty($fila['formulas']);
        });

        foreach ($consultas as $sql) {
            $this->assertStringNotContainsString('article_recipe_route', $sql, 'Sin la extension no se consulta article_recipe_route.');
        }
    }

    /**
     * CA8: un empleado sin permiso de costos recibe los importes en null y el aviso completo; y un
     * articulo de otro dueño no se devuelve.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_permiso_costos_y_ajenos()
    {
        $azucar = $this->azucar();

        $otro_dueno = User::create([
            'name'     => 'Otro dueño aviso',
            'email'    => uniqid('otro_aviso_') . '@test.local',
            'password' => bcrypt(uniqid()),
        ]);

        $ajeno = $this->crear_articulo('Articulo ajeno aviso', 1000, ['user_id' => $otro_dueno->id]);

        /* El dueño pide el suyo y el ajeno: el ajeno no vuelve. */
        $respuesta = $this->pedir_avisos([$this->renglon($azucar, 1500), $this->renglon($ajeno, 2000)]);

        $respuesta->assertStatus(200);

        $this->assertNotNull($this->fila($respuesta, $azucar->id));
        $this->assertNull($this->fila($respuesta, $ajeno->id), 'Un articulo de otro dueño no se devuelve.');
        $this->assertCount(1, $respuesta->json('rows'));

        /* Empleado sin permiso de costos. */
        $empleado = $this->crear_empleado(0);

        /* El guard de Sanctum guarda al usuario de la peticion anterior (dueño): se lo olvida para que mande el empleado. */
        app('auth')->forgetGuards();

        $this->actingAs($empleado, 'web');

        $respuesta = $this->pedir_avisos([$this->renglon($azucar, 1500)]);

        $respuesta->assertStatus(200);

        $this->assertFalse((bool) $respuesta->json('can_see_cost'));

        $fila = $this->fila($respuesta, $azucar->id);

        $this->assertNotNull($fila);

        foreach (['costo_nuevo', 'costo_actual', 'ultimo_costo_proveedor'] as $importe) {
            $this->assertArrayHasKey($importe, $fila, 'La clave ' . $importe . ' viaja (con valor null).');
            $this->assertNull($fila[$importe], 'Sin permiso de costos ' . $importe . ' va en null.');
        }

        $this->assertEqualsWithDelta(11.11, (float) $fila['variacion_porcentaje'], 0.001, 'El porcentaje si viaja.');
        $this->assertSame('sube', $fila['sentido']);
        $this->assertTrue($fila['supera_umbral'], 'El aviso si viaja.');
    }

    /**
     * CA8: 301 renglones es un error claro, 300 pasan.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_tope_de_renglones()
    {
        $azucar = $this->azucar();

        $renglones = [];

        for ($i = 0; $i < 301; $i++) {
            $renglones[] = $this->renglon($azucar, 1500);
        }

        $respuesta = $this->pedir_avisos($renglones);

        $respuesta->assertStatus(422);

        $this->assertSame('Podés revisar hasta 300 artículos por vez.', $respuesta->json('message'));

        $this->pedir_avisos(array_slice($renglones, 0, 300))->assertStatus(200);
    }

    /**
     * CA8: la cantidad de consultas no crece con la de renglones (nunca una por renglon) y las propias
     * son pocas: una a articulos y una a ofertas.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_consultas_acotadas()
    {
        $this->set_condicion_iva('RRII');

        $articulos = [];

        for ($i = 0; $i < 50; $i++) {
            $articulos[] = $this->crear_articulo('Insumo masivo aviso ' . $i, 1000 + $i);
        }

        /* Hay compras previas para varios: el camino de las ofertas tiene que correr de verdad. */
        for ($i = 0; $i < 50; $i += 5) {
            $this->oferta_previa($articulos[$i], 900 + $i);
        }

        $con_iva = ['precios_incluyen_iva' => 1];

        $renglones_50 = [];

        foreach ($articulos as $articulo) {
            $renglones_50[] = $this->renglon($articulo, 1200);
        }

        /* Calentamiento: caches de la aplicacion. */
        $this->pedir_avisos([$renglones_50[0]], $con_iva)->assertStatus(200);

        $consultas_1 = $this->consultas_de(function () use ($renglones_50, $con_iva) {
            $this->pedir_avisos([$renglones_50[0]], $con_iva)->assertStatus(200);
        });

        $consultas_50 = $this->consultas_de(function () use ($renglones_50, $con_iva) {
            $this->pedir_avisos($renglones_50, $con_iva)->assertStatus(200);
        });

        $this->assertLessThanOrEqual(
            count($consultas_1),
            count($consultas_50),
            'Con 50 renglones no puede haber mas consultas que con 1 (nunca una por renglon). '
            . 'Con 1: ' . count($consultas_1) . ', con 50: ' . count($consultas_50) . '.'
        );

        $a_articulos = 0;
        $a_ofertas = 0;

        foreach ($consultas_50 as $sql) {

            if (preg_match('/from\s+`?articles`?/i', $sql)) {
                $a_articulos++;
            }

            if (stripos($sql, 'provider_price_offers') !== false) {
                $a_ofertas++;
            }
        }

        $this->assertLessThanOrEqual(1, $a_articulos, 'Una sola consulta a articles.');
        $this->assertLessThanOrEqual(1, $a_ofertas, 'Una sola consulta a provider_price_offers.');
        $this->assertGreaterThanOrEqual(1, $a_ofertas, 'Premisa: la consulta de ofertas existe (si no, el test no mide nada).');
    }

    /* ==================================================================
     * Helpers de formulas
     * ================================================================== */

    /**
     * Le da al dueño la extension `formulas_produccion`.
     *
     * @return void
     */
    protected function dar_formulas_produccion()
    {
        $extencion = ExtencionEmpresa::where('slug', 'formulas_produccion')->first();

        if (is_null($extencion)) {
            $extencion = ExtencionEmpresa::forceCreate([
                'slug' => 'formulas_produccion',
                'name' => 'Fórmulas y producción',
            ]);
        }

        $this->owner->extencions()->syncWithoutDetaching([$extencion->id]);

        $this->owner->load('extencions');
        auth()->user()->load('extencions');
    }

    /**
     * Arma por SQL una formula: receta del producto + ruta por defecto + insumos con unidad de formula.
     *
     * @param \App\Models\Article $producto
     * @param array $insumos  Articulos que lleva la formula.
     * @return void
     */
    protected function crear_formula($producto, $insumos)
    {
        $receta_id = DB::table('recipes')->insertGetId([
            'article_id' => $producto->id,
            'user_id'    => $this->owner->id,
            'name'       => $producto->name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $ruta_id = DB::table('recipe_routes')->insertGetId([
            'recipe_id'  => $receta_id,
            'is_default' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($insumos as $insumo) {
            DB::table('article_recipe_route')->insert([
                'recipe_route_id' => $ruta_id,
                'article_id'      => $insumo->id,
                'amount'          => 1,
                'formula_amount'  => 500,
                'formula_unit'    => 'g',
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);
        }
    }
}
