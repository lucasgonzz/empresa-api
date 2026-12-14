<?php

namespace Tests\Feature\VentaEnDolaresConfig;

use App\Events\BackgroundProcessUpdated;
use App\Jobs\ProcessSetFinalPrices;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

/**
 * Misión venta-en-dolares (14/12/2026) — CA3, el riesgo central del plan (R1): prender «Vendo en
 * dólares» en una cuenta que ya trabaja con listas NO puede mover ningún precio en pesos, ni en
 * Listado, ni en Vender, ni en lo que lee la tienda (la pivot `article_price_type`).
 *
 * Cada aserción de precios compara contra el valor medido ANTES de prender, en el mismo test (nunca
 * contra una constante recalculada). Y cada test exige además que prender haya TENIDO efecto (el flag
 * guardado y las filas por moneda sembradas): sin eso, «la pivot no cambió» sería trivialmente cierto.
 *
 * La cuenta de referencia está en VentaEnDolaresBase::armar_cuenta(): dólar 1000, IVA 21 %, costo
 * 10.000, lista A margen 30 % (15.730,00) y lista B manual 20.000,00.
 *
 * @group venta-en-dolares-config
 */
class Activar_no_cambia_precios_Test extends VentaEnDolaresBase
{
    /**
     * Las seis variantes de la matriz del CA3 (i a vi).
     *
     * @return array
     */
    public function variantes_de_la_matriz()
    {
        return [
            'i caso simple'                        => ['simple'],
            'ii redondeo por centenas'             => ['redondeo'],
            'iii percepcion (sale_tax) activa'     => ['percepcion'],
            'iv margen de proveedor en la lista'   => ['proveedor'],
            'v costo en dolares cotizado'          => ['costo_en_dolares'],
            'vi una sola lista Precio final'       => ['precio_final'],
        ];
    }

    /**
     * Exige que, después de prender y recalcular, la lista tenga sus dos filas por moneda y que la
     * fila en dólares sea la cotizada de la pivot (pivot / dólar), como dice el plan para A y B.
     *
     * @param  float  $dolar
     * @return void
     */
    protected function assertFilasSembradasYCotizadas($dolar = 1000.0)
    {
        foreach ($this->listas_de_la_cuenta() as $lista) {

            $pesos    = $this->exigir_fila($lista->id, self::PESOS);
            $dolares  = $this->exigir_fila($lista->id, self::DOLARES);
            $pivot    = $this->pivote($this->articulo, $lista);

            if (!is_null($this->lista_precio_final)) {
                // El espejo de «Precio final» escribe sus filas con la fórmula propia: acá basta con que existan.
                continue;
            }

            $this->assertMismoPrecio((float) $pivot->final_price, (float) $pesos->final_price, 'La fila en pesos de la lista ' . $lista->id . ' tiene que ser la pivot.');
            $this->assertSame(1, (int) $dolares->cotizar_desde_otra_moneda, 'La fila en dólares sembrada cotiza desde los pesos (cotizar_desde_otra_moneda = 1).');
            $this->assertMismoPrecio(round((float) $pivot->final_price / $dolar, 2), (float) $dolares->final_price, 'La fila en dólares de la lista ' . $lista->id . ' es la pivot dividida por el dólar.');
        }
    }

    /**
     * CA3 (cuenta de referencia): `PUT user` con `vende_en_dolares: 1` deja las pivots y el precio del
     * artículo EXACTAMENTE como estaban y siembra las dos filas por lista (D4), sin recalcular.
     *
     * @test
     */
    public function prender_siembra_y_no_mueve_la_pivot()
    {
        $this->armar_cuenta('simple');

        $antes = $this->foto_de_precios();

        // La cuenta de referencia da los números del plan: si no, el fixture está mal.
        $this->assertMismoPrecio(15730.00, $antes['pivot'][$this->lista_a->id], 'Fixture: la lista A (margen 30 %, IVA 21 %) tiene que valer 15.730,00.');
        $this->assertMismoPrecio(20000.00, $antes['pivot'][$this->lista_b->id], 'Fixture: la lista B es manual y vale 20.000,00.');

        $this->assertSame(0, $this->cantidad_de_filas_por_moneda($this->articulo->id), 'Una cuenta sin la extensión no tiene filas por moneda antes de prender.');

        $this->prender_por_api();

        $this->assertMismaFoto($antes, $this->foto_de_precios(), 'Después de prender:');

        // Lista A: pesos 15.730,00 / margen 30 / no manual / no cotiza; dólares 15,73 cotizada.
        $a_pesos = $this->exigir_fila($this->lista_a->id, self::PESOS);
        $this->assertMismoPrecio(15730.00, (float) $a_pesos->final_price, 'A en pesos.');
        $this->assertMismoPrecio(30.0, (float) $a_pesos->percentage, 'A en pesos conserva el margen de la pivot.');
        $this->assertSame(0, (int) $a_pesos->setear_precio_final);
        $this->assertSame(0, (int) $a_pesos->cotizar_desde_otra_moneda);

        $a_dolares = $this->exigir_fila($this->lista_a->id, self::DOLARES);
        $this->assertMismoPrecio(15.73, (float) $a_dolares->final_price, 'A en dólares = 15.730 / 1000.');
        $this->assertSame(1, (int) $a_dolares->cotizar_desde_otra_moneda);

        // Lista B: pesos 20.000,00 manual; dólares 20,00 cotizada.
        $b_pesos = $this->exigir_fila($this->lista_b->id, self::PESOS);
        $this->assertMismoPrecio(20000.00, (float) $b_pesos->final_price, 'B en pesos.');
        $this->assertSame(1, (int) $b_pesos->setear_precio_final, 'B en pesos sigue siendo manual.');

        $b_dolares = $this->exigir_fila($this->lista_b->id, self::DOLARES);
        $this->assertMismoPrecio(20.00, (float) $b_dolares->final_price, 'B en dólares = 20.000 / 1000.');
        $this->assertSame(1, (int) $b_dolares->cotizar_desde_otra_moneda);
    }

    /**
     * CA3: después de prender, recalcular el artículo con el motor real (setFinalPrice) deja la pivot
     * igual a la de antes de prender, en las seis variantes de la matriz.
     *
     * @dataProvider variantes_de_la_matriz
     * @test
     *
     * @param  string  $variante
     */
    public function recalcular_despues_de_prender_deja_la_pivot_igual($variante)
    {
        $this->armar_cuenta($variante);

        $antes = $this->foto_de_precios();

        $this->assertNotNull($antes['final_price'], 'Fixture ' . $variante . ': el artículo tiene que tener precio calculado.');

        $this->prender_por_api();

        $this->recalcular($this->articulo, $this->dueno);

        $this->assertMismaFoto($antes, $this->foto_de_precios(), 'Variante ' . $variante . ', después de recalcular:');

        $this->assertFilasSembradasYCotizadas();
    }

    /**
     * CA3: lo mismo por el camino del recálculo en lote (ProcessSetFinalPrices con la cola sync, que
     * es el que corre al cambiar el dólar, un margen o una lista).
     *
     * @dataProvider variantes_de_la_matriz
     * @test
     *
     * @param  string  $variante
     */
    public function el_recalculo_en_lote_deja_la_pivot_igual($variante)
    {
        Notification::fake();
        Event::fake([BackgroundProcessUpdated::class]);

        $this->armar_cuenta($variante);

        $antes = $this->foto_de_precios();

        $this->prender_por_api();

        $job = new ProcessSetFinalPrices($this->dueno->id, null, null, false, 'otro');
        $job->handle();

        $this->assertMismaFoto($antes, $this->foto_de_precios(), 'Variante ' . $variante . ', después del recálculo en lote:');

        $this->assertFilasSembradasYCotizadas();
    }
}
