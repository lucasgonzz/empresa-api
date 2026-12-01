<?php

namespace Tests\Feature\Precios\MasivaPorLista;

/**
 * "Precio manual, lista X" en la actualización masiva de artículos (misión precios-masivos-listas,
 * 1/12/2026; PLAN CA5 y CA6). Entradas `{increment|decrement|set}_price_lista_{id}` en
 * `update_form` de `PUT api/update/article`.
 *
 * Lo que se fija, contra el endpoint real y con la cola de tandas real:
 *  - "Setear" un precio manual pone setear_precio_final 1 y final_price = X, SIN redondear (como la
 *    ficha), aunque el dueño tenga el redondeo de decenas prendido. Cero o negativo no escribe nada.
 *  - Aumentar / disminuir un % sólo cambia a los artículos que YA tienen precio manual en esa lista
 *    (un % sobre un precio que no existe no hace nada). Si el resultado es 0 o menos, no escribe.
 *
 * Hoy estas claves caen en la rama genérica y la masiva falla con "Unknown column".
 *
 * IMPORTANTE (PHP 7.4): no usar sintaxis ni funciones de PHP 8 ni de PHP 8.1 (expresiones de
 * comparación nuevas, operador de acceso seguro, argumentos nombrados, tipos unión, etc.).
 *
 * @group precios-masivos-listas
 */
class Precio_manual_por_lista_Test extends MasivaPorListaTestCase
{
    use \Tests\Support\EjecutaMasivasAsincronas;

    /**
     * CA5: setear un precio manual de Mayorista en un artículo que calculaba con margen. Con el
     * redondeo de decenas prendido el precio manual NO se redondea: se usa 183 y no 180 porque 180
     * ya es una decena y no probaría nada (ajuste del fixture respecto del PLAN, ver Pendientes).
     * Minorista queda como estaba.
     *
     * @return void
     */
    public function test_setear_precio_manual_sin_redondeo()
    {
        $this->armar_comercios(['redondear_precios_en_decenas' => 1]);

        $a = $this->articulo_a();

        $minorista_antes = $this->pivote($a->id, $this->minorista->id);

        $masiva = $this->masiva([$a->id], [
            $this->item(
                'set_price_lista_' . $this->mayorista->id,
                183,
                $this->etiqueta('Setear el', 'Precio manual', $this->mayorista)
            ),
        ]);

        $this->assertSame(1, (int) $masiva->changes_count);

        $this->afirmar_pivote($this->pivote($a->id, $this->mayorista->id), false, 183, 1, 'A / Mayorista con precio manual');
        $this->assertSame($minorista_antes, $this->pivote($a->id, $this->minorista->id), 'Minorista no se toca.');
    }

    /**
     * CA5: cero o negativo no es un precio: no escribe nada y la masiva termina bien sin cambios.
     *
     * @return void
     */
    public function test_setear_cero_no_escribe()
    {
        $this->armar_comercios();

        $a = $this->articulo_a();

        $antes = $this->pivote($a->id, $this->mayorista->id);

        $cero = $this->masiva([$a->id], [
            $this->item('set_price_lista_' . $this->mayorista->id, 0, $this->etiqueta('Setear el', 'Precio manual', $this->mayorista)),
        ]);

        $this->assertSame(0, (int) $cero->changes_count, 'Setear 0 no es un cambio.');
        $this->assertSame($antes, $this->pivote($a->id, $this->mayorista->id), 'Setear 0 no escribe.');

        $negativo = $this->masiva([$a->id], [
            $this->item('set_price_lista_' . $this->mayorista->id, -50, $this->etiqueta('Setear el', 'Precio manual', $this->mayorista)),
        ]);

        $this->assertSame(0, (int) $negativo->changes_count, 'Setear un negativo no es un cambio.');
        $this->assertSame($antes, $this->pivote($a->id, $this->mayorista->id), 'Setear un negativo no escribe.');
    }

    /**
     * CA6: "Aumentar el precio manual 10 %" sobre A (margen) y B (precio manual 200): sólo B cambia,
     * a 220. A no tiene precio manual en esa lista y queda igual. Un artículo afectado.
     *
     * @return void
     */
    public function test_aumentar_precio_manual_solo_los_manuales()
    {
        $this->armar_comercios();

        $a = $this->articulo_a();
        $b = $this->articulo_b();

        $a_antes = $this->pivote($a->id, $this->mayorista->id);

        $clave = 'increment_price_lista_' . $this->mayorista->id;

        $masiva = $this->masiva([$a->id, $b->id], [
            $this->item($clave, 10, $this->etiqueta('Aumentar el', 'Precio manual', $this->mayorista), 0),
        ]);

        $this->assertSame(1, (int) $masiva->affected_count, 'Sólo B cambia.');
        $this->assertSame(1, (int) $masiva->changes_count);

        $this->assertSame(1, $this->pivote($b->id, $this->mayorista->id)['setear_precio_final']);
        $this->assertEqualsWithDelta(220, $this->pivote($b->id, $this->mayorista->id)['final_price'], 0.005, 'B / Mayorista 200 +10 %');
        $this->assertSame($a_antes, $this->pivote($a->id, $this->mayorista->id), 'A no tiene precio manual: no cambia.');

        $cambios = $this->cambios($masiva, $b->id);
        $prop    = 'price_lista_' . $this->mayorista->id;

        $this->assertArrayHasKey($prop, $cambios);
        $this->assertEquals(200, $cambios[$prop]['old']);
        $this->assertEquals(220, $cambios[$prop]['new']);
        $this->assertSame('increment', $cambios[$prop]['operation']);
        $this->assertSame($clave, $cambios[$prop]['form_key']);
    }

    /**
     * CA6: "Disminuir 100 %" deja el precio en 0: no es un precio, no se escribe y B conserva su 200.
     *
     * @return void
     */
    public function test_disminuir_a_cero_no_escribe()
    {
        $this->armar_comercios();

        $b = $this->articulo_b();

        $antes = $this->pivote($b->id, $this->mayorista->id);

        $masiva = $this->masiva([$b->id], [
            $this->item(
                'decrement_price_lista_' . $this->mayorista->id,
                100,
                $this->etiqueta('Disminuir el', 'Precio manual', $this->mayorista),
                0
            ),
        ]);

        $this->assertSame(0, (int) $masiva->changes_count, 'Un resultado de 0 no se escribe.');
        $this->assertSame($antes, $this->pivote($b->id, $this->mayorista->id));

        // Con 50 % la misma clave SÍ se aplica: B pasa de 200 a 100. Sin esta mitad, el test pasaría
        // también en un sistema que ignora la clave por completo.
        $mitad = $this->masiva([$b->id], [
            $this->item(
                'decrement_price_lista_' . $this->mayorista->id,
                50,
                $this->etiqueta('Disminuir el', 'Precio manual', $this->mayorista),
                0
            ),
        ]);

        $this->assertSame(1, (int) $mitad->changes_count);
        $this->afirmar_pivote($this->pivote($b->id, $this->mayorista->id), false, 100, 1, 'B / Mayorista 200 -50 %');
    }
}
