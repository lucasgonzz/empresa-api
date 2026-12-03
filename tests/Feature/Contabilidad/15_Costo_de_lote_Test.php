<?php

namespace Tests\Feature\Contabilidad;

use App\Models\ExtencionEmpresa;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Contabilidad (b1) - costo de ventas con costo de lote (CA20, integra con "Lotes y vencimientos"):
 * si el articulo controla lotes y el lote consumido tiene costo, ese costo es el de la cantidad
 * vendida; si no (sin lotes, o lote "Sin identificar" sin costo) se usa el costo del renglon.
 *
 * El articulo cuesta 600 en su ficha; el lote L1 cuesta 500.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class Costo_de_lote_Test extends ContabilidadTestCase
{
    /**
     * Activa contabilidad y lotes y deja un articulo con 10 unidades en la sucursal principal.
     *
     * @param string $nombre
     * @return \App\Models\Article
     */
    protected function articulo_con_stock_en_sucursal($nombre)
    {
        $this->activar_contabilidad();

        $extension = ExtencionEmpresa::where('slug', 'lotes_vencimientos')->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => 'lotes_vencimientos', 'name' => 'Lotes y vencimientos']);
        }

        $this->usuario()->extencions()->syncWithoutDetaching([$extension->id]);

        $articulo = $this->crear_articulo($nombre, ['cost' => 600, 'stock' => 0]);

        $this->postJson('api/stock-movement', [
            'model_id'                     => $articulo->id,
            'amount'                       => 10,
            'to_address_id'                => $this->sucursal()->id,
            'concepto_stock_movement_name' => 'Creacion de deposito',
        ])->assertStatus(201);

        return $articulo->fresh();
    }

    /**
     * Prende `usa_lotes` en el articulo y siembra un lote con todo el saldo en la sucursal principal.
     *
     * @param \App\Models\Article $articulo
     * @param string $codigo
     * @param float|null $costo  null = lote sin costo.
     * @param bool $sin_identificar
     * @return int  id del lote.
     */
    protected function sembrar_lote_con_costo($articulo, $codigo, $costo, $sin_identificar = false)
    {
        DB::table('articles')->where('id', $articulo->id)->update(['usa_lotes' => 1]);

        $ahora = Carbon::now();

        $lote_id = DB::table('article_lots')->insertGetId([
            'user_id'         => $this->usuario()->id,
            'article_id'      => $articulo->id,
            'code'            => $codigo,
            'expiration_date' => null,
            'cost'            => $costo,
            'is_unidentified' => $sin_identificar ? 1 : 0,
            'created_at'      => $ahora,
            'updated_at'      => $ahora,
        ]);

        DB::table('article_lot_address')->insert([
            'article_lot_id' => $lote_id,
            'address_id'     => $this->sucursal()->id,
            'amount'         => 10,
            'created_at'     => $ahora,
            'updated_at'     => $ahora,
        ]);

        return $lote_id;
    }

    /**
     * CA20: lote L1 con costo 500 (stock 10) y `articles.cost` 600: la venta de 2 u da costo de ventas
     * 1.000 (2 x 500), no 1.200.
     *
     * @group contabilidad
     * @test
     */
    public function test_cmv_con_costo_de_lote()
    {
        $articulo = $this->articulo_con_stock_en_sucursal('zz Articulo con lote costeado');

        $lote_id = $this->sembrar_lote_con_costo($articulo, 'L1', 500);

        $venta = $this->venta_a_cuenta_corriente($articulo, 2, 2000);

        $this->assertEquals(
            2.0,
            abs((float) DB::table('stock_movement_lots')
                ->join('stock_movements', 'stock_movements.id', '=', 'stock_movement_lots.stock_movement_id')
                ->where('stock_movements.sale_id', $venta->id)
                ->where('stock_movement_lots.article_lot_id', $lote_id)
                ->sum('stock_movement_lots.amount')),
            'Precondicion: la venta consumio 2 u del lote L1.'
        );

        $this->procesar();

        $this->assertEqualsWithDelta(1000, $this->delta('5.1'), self::DELTA, 'El costo de ventas usa el costo del lote (2 x 500).');
        $this->assertEqualsWithDelta(-1000, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderias baja lo mismo.');
    }

    /**
     * CA20: el mismo caso sin lotes da 1.200 (2 x 600, costo del renglon).
     *
     * @group contabilidad
     * @test
     */
    public function test_sin_lotes_costo_de_renglon()
    {
        $articulo = $this->articulo_con_stock_en_sucursal('zz Articulo sin lotes costeado');

        $this->venta_a_cuenta_corriente($articulo, 2, 2000);

        $this->procesar();

        $this->assertEqualsWithDelta(1200, $this->delta('5.1'), self::DELTA, 'Sin lotes el costo es el del renglon (2 x 600).');
        $this->assertEqualsWithDelta(-1200, $this->delta('1.1.06.01'), self::DELTA, 'Mercaderias');
    }

    /**
     * CA20: un lote "Sin identificar" (costo null) no aporta costo: se usa el costo del renglon.
     *
     * @group contabilidad
     * @test
     */
    public function test_lote_sin_costo_usa_renglon()
    {
        $articulo = $this->articulo_con_stock_en_sucursal('zz Articulo lote sin costo');

        $this->sembrar_lote_con_costo($articulo, 'SIN-IDENT', null, true);

        $this->venta_a_cuenta_corriente($articulo, 2, 2000);

        $this->procesar();

        $this->assertEqualsWithDelta(1200, $this->delta('5.1'), self::DELTA, 'El lote sin costo usa el costo del renglon (2 x 600).');
    }
}
