<?php

namespace Tests\Feature\VentaEnDolaresConfig;

use App\Models\Article;
use App\Models\User;

/**
 * Misión venta-en-dolares, ronda 3 (hallazgo H2 de la revisión 2): el ALTA de un artículo en una cuenta híbrida.
 *
 * En un alta, la SPA manda la lista con el margen por defecto de la lista en la pivot (`price_types`, p. ej. 30) y
 * la fila en PESOS editable (cotizar 0, con los valores que el usuario cargó, p. ej. 40) más la de dólares. La
 * fila nativa con valores manda sobre la pivot de esa lista, esté o no guardada de antes (igual que la edición de
 * una ficha existente): si no, el usuario carga 40 % y el artículo queda con 30 % en la pivot (la que lee la
 * tienda) y en la fila.
 *
 * @group venta-en-dolares-config
 */
class Alta_con_pesos_editables_Test extends VentaEnDolaresBase
{
    /**
     * Variantes de la cuenta de referencia: sin redondeo y con redondeo por centenas.
     *
     * @return array
     */
    public function variantes()
    {
        return [
            'simple'   => ['simple'],
            'redondeo' => ['redondeo'],
        ];
    }

    /**
     * Da de alta un artículo por el endpoint real con el payload de la SPA y devuelve el artículo creado.
     *
     * @param  array  $price_types  La pivot por lista que manda la SPA.
     * @param  array  $filas        Las filas por moneda.
     * @param  array  $extra        Campos del artículo que se pisan (costo, cost_in_dollars...).
     * @return \App\Models\Article
     */
    protected function alta_por_api(array $price_types, array $filas, array $extra = [])
    {
        $this->actingAs(User::find($this->dueno->id), 'web');

        $respuesta = $this->postJson('api/article', array_merge([
            'name'                           => 'zz Alta hibrida ' . uniqid(),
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
            'price_types'                    => $price_types,
            'price_type_monedas'             => $filas,
            'tags'                           => [],
        ], $extra));

        $this->assertEquals(201, $respuesta->getStatusCode(), substr($respuesta->getContent(), 0, 600));

        return Article::find((int) $respuesta->json('model.id'));
    }

    /**
     * Pivot de la lista A con el margen por defecto de la lista (30) y la de B como siempre.
     *
     * @return array
     */
    protected function pivots_por_defecto()
    {
        return [
            ['id' => $this->lista_a->id, 'pivot' => ['percentage' => 30, 'final_price' => null, 'setear_precio_final' => 0]],
            ['id' => $this->lista_b->id, 'pivot' => ['percentage' => 0, 'final_price' => 20000, 'setear_precio_final' => 1]],
        ];
    }

    /**
     * El precio que da el motor en pesos para la lista A con ese margen: se arma un artículo de referencia con ese
     * margen en la pivot y SIN filas por moneda.
     *
     * @param  float  $margen
     * @return float
     */
    protected function precio_del_motor_en_pesos($margen)
    {
        $pivots = $this->pivots_por_defecto();
        $pivots[0]['pivot']['percentage'] = $margen;

        $referencia = $this->alta_por_api($pivots, []);

        return (float) $this->pivote($referencia, $this->lista_a)->final_price;
    }

    /**
     * Alta con la pivot por defecto en 30 y la fila de pesos en 40 (cotizar 0): manda el 40, en la pivot y en la fila.
     *
     * @dataProvider variantes
     * @test
     *
     * @param  string  $variante
     */
    public function alta_con_margen_editado_en_pesos_manda_sobre_la_pivot_por_defecto($variante)
    {
        $this->armar_cuenta($variante);
        $this->prender_por_api();

        $esperado = $this->precio_del_motor_en_pesos(40);

        $nuevo = $this->alta_por_api($this->pivots_por_defecto(), [
            ['price_type_id' => $this->lista_a->id, 'moneda_id' => self::PESOS,   'percentage' => 40, 'final_price' => '', 'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 0],
            ['price_type_id' => $this->lista_a->id, 'moneda_id' => self::DOLARES, 'percentage' => '', 'final_price' => '', 'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 1],
        ]);

        $pivot = $this->pivote($nuevo, $this->lista_a);

        $this->assertEqualsWithDelta(40, (float) $pivot->percentage, 0.001, 'La pivot (la que lee la tienda) tiene que quedar con el 40 % que cargó el usuario (' . $variante . ').');
        $this->assertMismoPrecio($esperado, (float) $pivot->final_price, 'El precio de la pivot es el del motor en pesos con 40 % (' . $variante . ').');

        $fila = $this->fila_moneda($nuevo, $this->lista_a, self::PESOS);

        $this->assertNotNull($fila, 'Falta la fila de pesos.');
        $this->assertEqualsWithDelta(40, (float) $fila->percentage, 0.001, 'La fila de pesos queda en 40 %.');
        $this->assertMismoPrecio($esperado, (float) $fila->final_price, 'La fila de pesos tiene el mismo precio que la pivot.');
    }

    /**
     * Alta con precio fijo en pesos en la fila nativa: la pivot queda manual con ese precio.
     *
     * @dataProvider variantes
     * @test
     *
     * @param  string  $variante
     */
    public function alta_con_precio_fijo_en_pesos_manda_sobre_la_pivot_por_defecto($variante)
    {
        $this->armar_cuenta($variante);
        $this->prender_por_api();

        $nuevo = $this->alta_por_api($this->pivots_por_defecto(), [
            ['price_type_id' => $this->lista_a->id, 'moneda_id' => self::PESOS,   'percentage' => '', 'final_price' => 25000, 'setear_precio_final' => 1, 'cotizar_desde_otra_moneda' => 0],
            ['price_type_id' => $this->lista_a->id, 'moneda_id' => self::DOLARES, 'percentage' => '', 'final_price' => '', 'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 1],
        ]);

        $pivot = $this->pivote($nuevo, $this->lista_a);

        $this->assertSame(1, (int) $pivot->setear_precio_final, 'La pivot queda con precio fijo.');
        $this->assertMismoPrecio(25000, (float) $pivot->final_price, 'La pivot tiene el precio fijo que cargó el usuario (' . $variante . ').');

        $fila = $this->fila_moneda($nuevo, $this->lista_a, self::PESOS);

        $this->assertSame(1, (int) $fila->setear_precio_final);
        $this->assertMismoPrecio(25000, (float) $fila->final_price, 'La fila de pesos tiene el precio fijo.');
    }

    /**
     * Alta sin tocar nada (pesos «de fábrica»: cotizar 1 y vacío): la pivot sigue siendo la del motor (D3.3).
     *
     * @test
     */
    public function alta_con_la_fila_de_pesos_de_fabrica_deja_la_pivot_por_defecto()
    {
        $this->armar_cuenta('simple');
        $this->prender_por_api();

        $esperado = $this->precio_del_motor_en_pesos(30);

        $nuevo = $this->alta_por_api($this->pivots_por_defecto(), [
            ['price_type_id' => $this->lista_a->id, 'moneda_id' => self::PESOS,   'percentage' => '', 'final_price' => '', 'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 1],
            ['price_type_id' => $this->lista_a->id, 'moneda_id' => self::DOLARES, 'percentage' => 50, 'final_price' => '', 'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 0],
        ]);

        $this->assertMismoPrecio($esperado, (float) $this->pivote($nuevo, $this->lista_a)->final_price, 'La fila de fábrica no manda sobre la pivot.');
    }

    /**
     * Artículo con costo en dólares (moneda nativa 2) en la híbrida: la fila nativa es la de dólares, y los pesos no
     * quedan con un precio en dólares. Si ya andaba, queda como guarda.
     *
     * @test
     */
    public function alta_con_costo_en_dolares_la_fila_nativa_es_la_de_dolares()
    {
        $this->armar_cuenta('costo_en_dolares');
        $this->prender_por_api();

        $nuevo = $this->alta_por_api($this->pivots_por_defecto(), [
            ['price_type_id' => $this->lista_a->id, 'moneda_id' => self::DOLARES, 'percentage' => 40, 'final_price' => '', 'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 0],
            ['price_type_id' => $this->lista_a->id, 'moneda_id' => self::PESOS,   'percentage' => '', 'final_price' => '', 'setear_precio_final' => 0, 'cotizar_desde_otra_moneda' => 1],
        ], ['cost' => 10, 'cost_in_dollars' => 1]);

        $dolares = $this->fila_moneda($nuevo, $this->lista_a, self::DOLARES);
        $pesos   = $this->fila_moneda($nuevo, $this->lista_a, self::PESOS);

        $this->assertNotNull($dolares, 'Falta la fila en dólares (la nativa).');
        $this->assertEqualsWithDelta(40, (float) $dolares->percentage, 0.001, 'El 40 % de la fila nativa en dólares se respeta.');

        $pivot = $this->pivote($nuevo, $this->lista_a);
        $cotizacion = (float) User::find($this->dueno->id)->dollar;

        if (!is_null($pesos) && !is_null($pesos->final_price) && $cotizacion > 1) {
            $this->assertGreaterThan((float) $dolares->final_price * 2, (float) $pesos->final_price, 'Los pesos no pueden quedar con un precio en dólares.');
        }

        $this->assertNotNull($pivot->final_price);
    }
}
