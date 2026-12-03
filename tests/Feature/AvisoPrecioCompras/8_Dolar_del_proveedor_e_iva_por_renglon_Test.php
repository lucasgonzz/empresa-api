<?php

namespace Tests\Feature\AvisoPrecioCompras;

use App\Models\Iva;
use Illuminate\Support\Facades\DB;

/**
 * Aviso de precio en compras - ronda 2: cotizacion del dolar y IVA del renglon.
 *
 * El sistema cotiza primero con el dolar del PROVEEDOR (`providers.dolar` mayor a 0) y solo si no lo
 * tiene, con el del dueño (`ArticleHelper::cotizar`, `NewProviderOrderHelper::get_total_article`): el
 * aviso tiene que decir lo mismo que la compra. Y el costo nuevo se descompone con el IVA del RENGLON
 * (`iva_id` del pivot, que es el que usa `update_article`) si el renglon lo trae.
 *
 * 🔴 Rojo esperado ANTES de arreglar: el aviso cotiza siempre con `users.dollar` y usa el IVA del catalogo.
 *
 * Sintaxis: PHP 7.4 estricto (nada de PHP 8).
 */
class Dolar_del_proveedor_e_iva_por_renglon_Test extends AvisoPrecioComprasTestCase
{
    /**
     * Le pone dolar propio al proveedor P.
     *
     * @param float|null $dolar
     * @return void
     */
    protected function dolar_del_proveedor($dolar)
    {
        DB::table('providers')->where('id', $this->proveedor_p->id)->update(['dolar' => $dolar]);
    }

    /**
     * Costo actual en dolares: se cotiza con el dolar del proveedor del articulo (1200), no con el del
     * dueño (1000). 10 USD = 12.000; el renglon en pesos de 11.500 BAJA 4,17 % (no sube 15 %).
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_costo_actual_en_dolares_usa_el_dolar_del_proveedor()
    {
        $this->dolar_del_proveedor(1200);

        $en_dolares = $this->crear_articulo('Insumo en dolares proveedor', 10, ['cost_in_dollars' => 1]);

        $fila = $this->aviso_de($en_dolares, 11500);

        $this->assertEqualsWithDelta(-4.17, (float) $fila['variacion_porcentaje'], 0.001, 'Contra 10 USD a 1200 = 12.000, 11.500 baja 4,17 %.');
        $this->assertSame('baja', $fila['sentido']);
        $this->assertEqualsWithDelta(12000, (float) $fila['costo_actual'], 0.01, 'El costo actual viaja en pesos, cotizado como el sistema.');
    }

    /**
     * Costo nuevo en dolares: se cotiza con el dolar del proveedor de la compra (1200). 11 USD = 13.200
     * contra 12.000 en pesos: +10,00 % (con el dolar del dueño daria -8,33 %).
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_costo_nuevo_en_dolares_usa_el_dolar_del_proveedor_de_la_compra()
    {
        $this->dolar_del_proveedor(1200);

        $en_pesos = $this->crear_articulo('Insumo en pesos proveedor', 12000);

        $fila = $this->aviso_de($en_pesos, 11, [], 1);

        $this->assertEqualsWithDelta(10.00, (float) $fila['variacion_porcentaje'], 0.001);
        $this->assertEqualsWithDelta(13200, (float) $fila['costo_nuevo'], 0.01);
    }

    /**
     * Con dolar del dueño en 0 pero dolar del proveedor cargado, el sistema SI cotiza: el aviso tambien.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_duenio_sin_dolar_pero_proveedor_con_dolar_cotiza()
    {
        $this->owner->dollar = 0;
        $this->owner->save();

        $this->dolar_del_proveedor(1200);

        $en_dolares = $this->crear_articulo('Insumo en dolares sin dolar del dueno', 10, ['cost_in_dollars' => 1]);

        $fila = $this->aviso_de($en_dolares, 13200);

        $this->assertNull($fila['motivo_sin_variacion'], 'No es "sin cotizacion": el proveedor tiene dolar.');
        $this->assertEqualsWithDelta(10.00, (float) $fila['variacion_porcentaje'], 0.001);
    }

    /**
     * Sin dolar del proveedor se sigue usando el del dueño, y sin ninguno de los dos es "sin cotizacion".
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_sin_dolar_del_proveedor_cae_al_del_duenio()
    {
        $this->dolar_del_proveedor(null);

        $en_dolares = $this->crear_articulo('Insumo en dolares dolar global', 10, ['cost_in_dollars' => 1]);

        $fila = $this->aviso_de($en_dolares, 11000);

        $this->assertEqualsWithDelta(10.00, (float) $fila['variacion_porcentaje'], 0.001, '10 USD a 1000 = 10.000.');

        $this->owner->dollar = 0;
        $this->owner->save();

        $sin_nada = $this->aviso_de($en_dolares, 11000);

        $this->assertSame('sin_cotizacion', $sin_nada['motivo_sin_variacion']);
    }

    /**
     * IVA del renglon: con "precios incluyen IVA", un renglon con `iva_id` de 10,5 % se descompone con
     * 10,5 % (1.105 -> 1.000), no con el 21 % del catalogo. Sin `iva_id` se usa el del catalogo.
     *
     * @group aviso-precio-compras
     * @test
     */
    public function test_el_iva_del_renglon_manda_sobre_el_del_catalogo()
    {
        $iva_105 = Iva::where('percentage', '10.5')->first();

        $this->assertNotNull($iva_105, 'Premisa: existe el IVA de 10,5 %.');

        $articulo = $this->crear_articulo('Insumo iva por renglon', 1000);

        $renglon = $this->renglon($articulo, 1105);
        $renglon['iva_id'] = $iva_105->id;

        $respuesta = $this->pedir_avisos([$renglon], ['precios_incluyen_iva' => 1]);

        $respuesta->assertStatus(200);

        $fila = $this->fila($respuesta, $articulo->id);

        $this->assertEqualsWithDelta(1000.00, (float) $fila['costo_nuevo'], 0.01, 'Se descompone con el IVA del renglon (10,5 %).');
        $this->assertEqualsWithDelta(0.00, (float) $fila['variacion_porcentaje'], 0.001);

        $del_catalogo = $this->aviso_de($articulo, 1105, ['precios_incluyen_iva' => 1]);

        $this->assertEqualsWithDelta(913.22, (float) $del_catalogo['costo_nuevo'], 0.01, 'Sin iva_id en el renglon manda el IVA del catalogo (21 %).');
    }
}
