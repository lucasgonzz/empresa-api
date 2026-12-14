<?php

namespace Tests\Feature\VentaEnDolaresConfig;

use App\Http\Controllers\Helpers\article\ArticlePriceTypeHelper;
use App\Http\Controllers\Helpers\article\ArticlePriceTypeMonedaHelper;
use App\Http\Controllers\Helpers\asistente_ia\MargenesPorListaIaHelper;
use App\Models\Article;
use App\Models\PriceChange;
use App\Models\User;
use App\Services\OfertasClientes\TechoDeDescuentoService;
use Illuminate\Support\Facades\DB;

/**
 * Misión venta-en-dolares (14/12/2026) — CA4, CA5, CA6 y CA9: el motor «híbrido» de una cuenta que
 * prende la opción sin tener la extensión (D3).
 *
 * Los pesos los sigue calculando el motor en pesos de siempre y escribe la pivot (que lee la
 * tienda); encima se agregan los dólares por lista (margen propio, precio fijo o cotizado desde los
 * pesos) y el usuario puede pedir lo contrario (cotizar los pesos desde los dólares).
 *
 * Todos los tests parten de la cuenta de referencia ya prendida: costo 10.000, dólar 1000, IVA 21 %,
 * A margen 30 % (pivot 15.730,00) y B manual 20.000,00. La ficha se guarda por el endpoint real.
 *
 * @group venta-en-dolares-config
 */
class Motor_hibrido_Test extends VentaEnDolaresBase
{
    /**
     * Cuenta de referencia prendida por la configuración, lista para editar su ficha.
     *
     * @return void
     */
    protected function cuenta_prendida()
    {
        $this->armar_cuenta('simple');
        $this->prender_por_api();
    }

    /**
     * CA4: la ficha cambia la fila en dólares de A a margen propio 50 % y la de B a precio fijo 25:
     * los dólares se calculan sobre el costo llevado a dólares y las pivots (pesos) no se mueven.
     *
     * @test
     */
    public function margen_y_manual_en_dolares_por_lista()
    {
        $this->cuenta_prendida();

        $antes = $this->foto_de_precios();

        $this->guardar_ficha([
            $this->lista_a->id . ':' . self::DOLARES => ['percentage' => 50, 'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 0],
            $this->lista_b->id . ':' . self::DOLARES => ['final_price' => 25, 'setear_precio_final' => 1, 'cotizar_desde_otra_moneda' => 0],
        ]);

        $a = $this->exigir_fila($this->lista_a->id, self::DOLARES);
        $b = $this->exigir_fila($this->lista_b->id, self::DOLARES);

        // 10.000 / 1000 = 10 USD de costo; x 1,5 de margen x 1,21 de IVA.
        $this->assertMismoPrecio(18.15, (float) $a->final_price, 'USD de A con margen propio 50 %: 10 x 1,5 x 1,21.');
        $this->assertSame(0, (int) $a->cotizar_desde_otra_moneda);
        $this->assertMismoPrecio(25.00, (float) $b->final_price, 'USD de B con precio final fijo 25.');
        $this->assertSame(1, (int) $b->setear_precio_final);

        $this->assertMismaFoto($antes, $this->foto_de_precios(), 'Editar los dólares no toca los pesos:');
    }

    /**
     * CA4: cambiar el margen en pesos de A (la fila nativa) a 40 % lo escribe en la pivot y el motor
     * en pesos lo usa: 10.000 x 1,4 x 1,21 = 16.940,00.
     *
     * @test
     */
    public function el_margen_en_pesos_va_a_la_pivot()
    {
        $this->cuenta_prendida();

        $this->guardar_ficha([
            $this->lista_a->id . ':' . self::PESOS => ['percentage' => 40, 'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 0],
        ]);

        $pivot_a = $this->pivote($this->articulo, $this->lista_a);
        $this->assertMismoPrecio(16940.00, (float) $pivot_a->final_price, 'La pivot de A (lo que lee la tienda) toma el 40 %.');
        $this->assertMismoPrecio(40.0, (float) $pivot_a->percentage, 'El margen editado en la fila en pesos va a la pivot.');

        $a_pesos = $this->exigir_fila($this->lista_a->id, self::PESOS);
        $this->assertMismoPrecio(16940.00, (float) $a_pesos->final_price, 'La fila en pesos de A refleja la pivot.');

        $this->assertMismoPrecio(20000.00, (float) $this->pivote($this->articulo, $this->lista_b)->final_price, 'B no se movió.');
    }

    /**
     * CA4: «cotizar desde la otra moneda» marcado en la fila en pesos de B, con USD B manual 25: la
     * pivot de B pasa a 25 x 1000 = 25.000,00 (es el único caso en que los dólares escriben la pivot).
     *
     * @test
     */
    public function cotizar_los_pesos_desde_los_dolares()
    {
        $this->cuenta_prendida();

        $this->guardar_ficha([
            $this->lista_b->id . ':' . self::DOLARES => ['final_price' => 25, 'setear_precio_final' => 1, 'cotizar_desde_otra_moneda' => 0],
            $this->lista_b->id . ':' . self::PESOS   => ['setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 1],
        ]);

        $this->assertMismoPrecio(25000.00, (float) $this->pivote($this->articulo, $this->lista_b)->final_price, 'La pivot de B se cotiza desde los 25 USD fijos: 25 x 1000.');
        $this->assertMismoPrecio(25.00, (float) $this->exigir_fila($this->lista_b->id, self::DOLARES)->final_price, 'La fila en dólares de B sigue en 25.');
        $this->assertMismoPrecio(15730.00, (float) $this->pivote($this->articulo, $this->lista_a)->final_price, 'A no se movió.');
    }

    /**
     * CA4: cambiar el dólar a 1100 y recalcular recotiza las filas en dólares que cotizan desde los
     * pesos (15.730 / 1100 = 14,30; 20.000 / 1100 = 18,18) y no mueve ninguna pivot.
     *
     * @test
     */
    public function cambiar_el_dolar_recotiza_la_fila_usd()
    {
        $this->cuenta_prendida();

        $antes = $this->foto_de_precios();

        DB::table('users')->where('id', $this->dueno->id)->update(['dollar' => 1100]);

        $this->recalcular($this->articulo, User::find($this->dueno->id));

        $this->assertMismoPrecio(14.30, (float) $this->exigir_fila($this->lista_a->id, self::DOLARES)->final_price, 'USD de A cotizada: 15.730 / 1100 redondeado a 2.');
        $this->assertMismoPrecio(18.18, (float) $this->exigir_fila($this->lista_b->id, self::DOLARES)->final_price, 'USD de B cotizada: 20.000 / 1100 redondeado a 2.');
        $this->assertMismaFoto($antes, $this->foto_de_precios(), 'Cambiar el dólar no mueve los pesos:');
    }

    /**
     * CA5: la ficha manda la fila en pesos de A con `percentage` y `final_price` vacíos ('') y la de
     * dólares con margen 50: lo vacío no pisa la pivot (sin esto, `(float) ''` = 0 y el precio de la
     * lista caería al costo).
     *
     * @test
     */
    public function filas_vacias_no_pisan_la_pivot()
    {
        $this->cuenta_prendida();

        $antes = $this->foto_de_precios();

        $this->guardar_ficha([
            $this->lista_a->id . ':' . self::PESOS   => ['percentage' => '', 'final_price' => ''],
            $this->lista_a->id . ':' . self::DOLARES => ['percentage' => 50, 'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 0],
        ]);

        $this->assertMismoPrecio(15730.00, (float) $this->pivote($this->articulo, $this->lista_a)->final_price, 'La pivot de A sigue en 15.730,00: no cae al costo.');
        $this->assertMismaFoto($antes, $this->foto_de_precios(), 'Filas vacías en la ficha:');
        $this->assertMismoPrecio(18.15, (float) $this->exigir_fila($this->lista_a->id, self::DOLARES)->final_price, 'La fila en dólares con margen 50 se guarda igual.');
    }

    /**
     * CA5: un artículo NUEVO creado por la ficha sin tocar la tarjeta de dólares queda con sus dos
     * filas por lista después del guardado (la ficha no manda `price_type_monedas`).
     *
     * @test
     */
    public function articulo_nuevo_nace_con_sus_filas()
    {
        $this->cuenta_prendida();

        $this->actingAs(User::find($this->dueno->id), 'web');

        $respuesta = $this->postJson('api/article', [
            'name'                           => 'zz Articulo nuevo venta en dolares ' . uniqid(),
            'cost'                           => 10000,
            'cost_in_dollars'                => 0,
            'percentage_gain'                => 30,
            'online'                         => 0,
            'precio_pausado'                 => 0,
            'aplicar_iva'                    => 1,
            'iva_id'                         => self::IVA_21,
            'apply_provider_percentage_gain' => 0,
            'status'                         => 'active',
            'in_offer'                       => 0,
            'default_in_vender'              => 0,
            'cost_incluye_iva'               => 0,
            'price_types'                    => [
                ['id' => $this->lista_a->id, 'pivot' => ['percentage' => 30, 'final_price' => null, 'setear_precio_final' => 0]],
                ['id' => $this->lista_b->id, 'pivot' => ['percentage' => 0, 'final_price' => 20000, 'setear_precio_final' => 1]],
            ],
            'price_type_monedas'             => [],
            'tags'                           => [],
        ]);

        $this->assertEquals(201, $respuesta->getStatusCode(), 'POST api/article no devolvió 201. Cuerpo: ' . substr($respuesta->getContent(), 0, 600));

        $nuevo = Article::find((int) $respuesta->json('model.id'));

        $this->assertSame(4, $this->cantidad_de_filas_por_moneda($nuevo->id), 'El artículo nuevo tiene que tener pesos y dólares en cada una de sus dos listas.');

        foreach ([$this->lista_a, $this->lista_b] as $lista) {
            foreach ([self::PESOS, self::DOLARES] as $moneda_id) {
                $this->assertNotNull($this->fila_moneda($nuevo, $lista, $moneda_id), 'Falta la fila lista ' . $lista->id . ' moneda ' . $moneda_id . ' del artículo nuevo.');
            }
        }

        $this->assertMismoPrecio(15730.00, (float) $this->pivote($nuevo, $this->lista_a)->final_price, 'El artículo nuevo calcula la lista A como siempre.');
    }

    /**
     * Una cuenta «legada» (con la extensión desde antes) arma las listas por moneda de punta a punta.
     *
     * @param  string  $etiqueta
     * @param  int|null  $flag  null = sin tocar la columna; 1 = prendida.
     * @return array  ['dueno', 'articulo', 'listas' => [A, B]]
     */
    protected function armar_cuenta_legada($etiqueta, $flag)
    {
        $dueno = $this->dueno_de_dolares('legada-' . $etiqueta);
        $dueno = $this->con_ventas_en_dolares($dueno);

        if (!is_null($flag)) {
            $dueno = $this->fijar_flag($dueno->id, $flag);
        }

        $lista_a = $this->otra_lista($dueno, 'zz Legada A ' . $etiqueta, 30, 1);
        $lista_b = $this->otra_lista($dueno, 'zz Legada B ' . $etiqueta, 100, 2);

        $articulo = $this->articulo($dueno, 'legada ' . $etiqueta, ['cost' => 10000, 'percentage_gain' => 30, 'iva_id' => self::IVA_21, 'aplicar_iva' => 1]);

        $price_types = [
            ['id' => $lista_a->id, 'pivot' => ['percentage' => 30, 'setear_precio_final' => 0]],
            ['id' => $lista_b->id, 'pivot' => ['percentage' => 0, 'setear_precio_final' => 1, 'final_price' => 20000]],
        ];

        ArticlePriceTypeHelper::attach_price_types($articulo, $price_types);

        ArticlePriceTypeMonedaHelper::attach_price_type_monedas_sin_historial($articulo, [
            ['price_type_id' => $lista_a->id, 'moneda_id' => self::PESOS,   'percentage' => 30, 'final_price' => 0,     'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 0],
            ['price_type_id' => $lista_a->id, 'moneda_id' => self::DOLARES, 'percentage' => 50, 'final_price' => 0,     'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 0],
            ['price_type_id' => $lista_b->id, 'moneda_id' => self::PESOS,   'percentage' => 0,  'final_price' => 20000, 'setear_precio_final' => 1, 'cotizar_desde_otra_moneda' => 0],
            ['price_type_id' => $lista_b->id, 'moneda_id' => self::DOLARES, 'percentage' => 0,  'final_price' => 25,    'setear_precio_final' => 1, 'cotizar_desde_otra_moneda' => 0],
        ], $dueno, $price_types);

        $this->actingAs($dueno, 'web');

        $this->recalcular($articulo, $dueno);

        return ['dueno' => $dueno, 'articulo' => $articulo, 'listas' => [$lista_a, $lista_b]];
    }

    /**
     * Foto comparable de una cuenta legada: precio del artículo, pivot y filas por moneda de cada
     * lista (por posición, no por id: las listas son de cada cuenta).
     *
     * @param  array  $cuenta
     * @return array
     */
    protected function foto_de_cuenta_legada(array $cuenta)
    {
        $foto = ['final_price' => $this->final_price_de($cuenta['articulo']), 'listas' => []];

        foreach ($cuenta['listas'] as $posicion => $lista) {

            $linea = ['pivot' => (float) $this->pivote($cuenta['articulo'], $lista)->final_price];

            foreach ([self::PESOS, self::DOLARES] as $moneda_id) {

                $fila = $this->fila_moneda($cuenta['articulo'], $lista, $moneda_id);

                $linea['moneda_' . $moneda_id] = is_null($fila) ? null : [
                    round((float) $fila->final_price, 2),
                    round((float) $fila->percentage, 2),
                    (int) $fila->setear_precio_final,
                    (int) $fila->cotizar_desde_otra_moneda,
                ];
            }

            $foto['listas'][$posicion] = $linea;
        }

        return $foto;
    }

    /**
     * CA6: una cuenta con la extensión produce EXACTAMENTE lo mismo con el flag en NULL que en 1
     * (mismo artículo, mismas filas y misma pivot): el motor legado no se toca.
     *
     * @test
     */
    public function la_cuenta_legada_da_lo_mismo_con_null_y_con_1()
    {
        $con_null = $this->armar_cuenta_legada('null', null);
        $con_uno  = $this->armar_cuenta_legada('uno', 1);

        $foto_null = $this->foto_de_cuenta_legada($con_null);
        $foto_uno  = $this->foto_de_cuenta_legada($con_uno);

        // Sanidad del fixture: el motor legado calcula los dólares por lista.
        $this->assertSame(18.15, $foto_null['listas'][0]['moneda_' . self::DOLARES][0], 'Fixture: USD de A legada con margen 50 = 18,15.');
        $this->assertSame(25.0, $foto_null['listas'][1]['moneda_' . self::DOLARES][0], 'Fixture: USD de B legada fija en 25.');

        $this->assertEquals($foto_null, $foto_uno, 'Una cuenta con la extensión no puede cambiar de motor por tener el flag en 1.');
    }

    /**
     * CA9: un cambio de la fila en dólares queda en el historial de precios (con su moneda) en la
     * cuenta híbrida.
     *
     * @test
     */
    public function el_historial_registra_la_fila_usd()
    {
        $this->cuenta_prendida();

        $eventos_antes = PriceChange::where('article_id', $this->articulo->id)->count();

        $this->guardar_ficha([
            $this->lista_a->id . ':' . self::DOLARES => ['percentage' => 50, 'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 0],
        ]);

        $this->assertGreaterThan($eventos_antes, PriceChange::where('article_id', $this->articulo->id)->count(), 'Cambiar la fila en dólares tiene que dejar un evento en el historial.');

        $evento = PriceChange::where('article_id', $this->articulo->id)->orderByDesc('id')->first();

        $detalle = collect($evento->cambios_listas)->first(function ($cambio) {
            return (int) $cambio['lista_id'] === (int) $this->lista_a->id && isset($cambio['moneda_id']) && (int) $cambio['moneda_id'] === self::DOLARES;
        });

        $this->assertNotNull($detalle, 'El historial tiene que registrar la fila en dólares de la lista A (lista_id + moneda_id = 2).');
        $this->assertEquals(18.15, (float) $detalle['precio_nuevo'], 'El precio nuevo registrado es el de la fila en dólares.');
    }

    /**
     * CA9: el asistente de IA puede cargar márgenes por lista en la cuenta híbrida (la pivot manda) y
     * lo sigue negando en la legada (su motor es el de las filas por moneda).
     *
     * @test
     */
    public function el_asistente_carga_margenes_en_la_hibrida()
    {
        $this->cuenta_prendida();

        $this->assertTrue(
            MargenesPorListaIaHelper::aplica(User::find($this->dueno->id)),
            'En la cuenta híbrida la pivot manda: el asistente tiene que poder cargar márgenes por lista.'
        );

        $legada = $this->armar_cuenta_legada('asistente', 1);

        $this->assertFalse(
            MargenesPorListaIaHelper::aplica(User::find($legada['dueno']->id)),
            'En la cuenta legada (con la extensión) sigue sin aplicar.'
        );
    }

    /**
     * CA9: `TechoDeDescuentoService::el_precio_se_cotiza_y_el_costo_no` espeja el ruteo del motor: en la
     * híbrida da lo mismo que en una cuenta sin dólares, y en la legada, lo de siempre (false).
     *
     * @test
     */
    public function techo_de_descuento_espeja_el_motor()
    {
        // Costo en dólares cotizado a pesos, listas prendidas: el caso en que el ruteo importa.
        $this->armar_cuenta('costo_en_dolares');

        $articulo_sin_dolares = Article::find($this->articulo->id);
        $sin_dolares = TechoDeDescuentoService::el_precio_se_cotiza_y_el_costo_no($articulo_sin_dolares, User::find($this->dueno->id));

        $this->prender_por_api();

        $hibrida = TechoDeDescuentoService::el_precio_se_cotiza_y_el_costo_no(Article::find($this->articulo->id), User::find($this->dueno->id));

        $this->assertSame($sin_dolares, $hibrida, 'La híbrida calcula el precio como una cuenta sin dólares: el techo tiene que dar lo mismo.');

        $legada = $this->armar_cuenta_legada('techo', 1);

        DB::table('users')->where('id', $legada['dueno']->id)->update(['cotizar_precios_en_dolares' => 1]);
        DB::table('articles')->where('id', $legada['articulo']->id)->update(['cost_in_dollars' => 1]);

        $this->assertFalse(
            TechoDeDescuentoService::el_precio_se_cotiza_y_el_costo_no(Article::find($legada['articulo']->id), User::find($legada['dueno']->id)),
            'La legada (extensión + listas) no cotiza el costo en el precio de la lista: sigue dando false.'
        );
    }
}
