<?php

namespace Tests\Feature\Precios\MasivaPorLista;

/**
 * "Margen de ganancia, lista X" en la actualización masiva de artículos (misión
 * precios-masivos-listas, 1/12/2026; PLAN CA1 a CA4). `PUT api/update/article` con entradas
 * `{increment|decrement|set}_percentage_gain_lista_{id}` en `update_form`.
 *
 * Lo que se fija, contra el endpoint real y con la cola de tandas real:
 *  - Aumentar / disminuir es MULTIPLICATIVO sobre el margen de la lista (20 % +10 % = 22 %), como
 *    la tarjeta global `percentage_gain`, y el precio de la lista lo recalcula el motor de siempre.
 *  - "Redondear" deja el margen entero.
 *  - "Setear" pasa el artículo a calcular con margen (setear_precio_final 0) y, si no tenía la
 *    lista atada, se la ata con ese margen.
 *  - Aumentar el margen NO toca a los artículos con precio manual en esa lista.
 *  - Cada cambio queda en `changes_json` como `percentage_gain_lista_{id}` con `pivot_anterior`.
 *
 * Hoy estas claves caen en la rama genérica de `apply_form_change()` y la masiva falla con
 * "Unknown column".
 *
 * IMPORTANTE (PHP 7.4): no usar sintaxis ni funciones de PHP 8 ni de PHP 8.1 (expresiones de
 * comparación nuevas, operador de acceso seguro, argumentos nombrados, tipos unión, etc.).
 *
 * @group precios-masivos-listas
 */
class Margen_por_lista_Test extends MasivaPorListaTestCase
{
    use \Tests\Support\EjecutaMasivasAsincronas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_comercios();
    }

    /**
     * CA1: "Aumentar el margen 10 %" de Mayorista sobre A: 20 -> 22, precio 147,62. Minorista no se
     * toca. Un cambio, registrado con el margen efectivo de antes y de después y el pivote anterior.
     *
     * @return void
     */
    public function test_aumentar_margen_de_una_lista()
    {
        $a = $this->articulo_a();

        $this->afirmar_pivote($this->pivote($a->id, $this->mayorista->id), 20, 145.20, 0, 'Fixture: A / Mayorista');
        $this->afirmar_pivote($this->pivote($a->id, $this->minorista->id), 30, 157.30, 0, 'Fixture: A / Minorista');

        $clave = 'increment_percentage_gain_lista_' . $this->mayorista->id;

        $masiva = $this->masiva([$a->id], [
            $this->item($clave, 10, $this->etiqueta('Aumentar el', 'Margen de ganancia', $this->mayorista), 0),
        ]);

        $this->assertSame(1, (int) $masiva->affected_count);
        $this->assertSame(1, (int) $masiva->changes_count);

        $this->afirmar_pivote($this->pivote($a->id, $this->mayorista->id), 22, 147.62, 0, 'A / Mayorista tras +10 %');
        $this->afirmar_pivote($this->pivote($a->id, $this->minorista->id), 30, 157.30, 0, 'A / Minorista no se toca');

        $cambios = $this->cambios($masiva, $a->id);
        $prop    = 'percentage_gain_lista_' . $this->mayorista->id;

        $this->assertArrayHasKey($prop, $cambios);
        $this->assertEquals(20, $cambios[$prop]['old']);
        $this->assertEquals(22, $cambios[$prop]['new']);
        $this->assertSame('increment', $cambios[$prop]['operation']);
        $this->assertSame($clave, $cambios[$prop]['form_key']);

        $anterior = $cambios[$prop]['pivot_anterior'];
        $this->assertTrue((bool) $anterior['existia'], 'La fila existía antes de la masiva.');
        $this->assertEquals(20, $anterior['percentage']);
        $this->assertEquals(145.2, $anterior['final_price']);
        $this->assertEquals(0, $anterior['setear_precio_final']);
    }

    /**
     * CA2: "Disminuir 15 %" con "Redondear" sobre A: 20 x 0,85 = 17 (entero), precio 117 x 1,21 =
     * 141,57.
     *
     * @return void
     */
    public function test_disminuir_y_redondear()
    {
        $a = $this->articulo_a();

        $masiva = $this->masiva([$a->id], [
            $this->item(
                'decrement_percentage_gain_lista_' . $this->mayorista->id,
                15,
                $this->etiqueta('Disminuir el', 'Margen de ganancia', $this->mayorista),
                1
            ),
        ]);

        $this->assertSame(1, (int) $masiva->changes_count);

        $pivote = $this->pivote($a->id, $this->mayorista->id);

        $this->afirmar_pivote($pivote, 17, 141.57, 0, 'A / Mayorista tras -15 % redondeado');
        $this->assertSame(17.0, round($pivote['percentage'], 2), 'El margen quedó entero.');
    }

    /**
     * CA3: "Setear el margen en 25" lleva al margen a 25 y el artículo vuelve a calcular con margen:
     * el que tenía precio manual (B) pasa a setear_precio_final 0, y el que no tenía la lista atada
     * (C) queda atado con 25 y precio 151,25 (100 x 1,25 x 1,21).
     *
     * @return void
     */
    public function test_setear_margen_pasa_a_margen_y_ata_la_fila()
    {
        $a = $this->articulo_a();
        $b = $this->articulo_b();
        $c = $this->crear_articulo($this->dueno, ['name' => 'zz Articulo C', 'cost' => 100]);

        $this->afirmar_pivote($this->pivote($b->id, $this->mayorista->id), 65.29, 200, 1, 'Fixture: B / Mayorista con precio manual');
        $this->assertSame(0, $this->cantidad_de_filas($c->id, $this->mayorista->id), 'Fixture: C no tiene la lista atada.');

        $masiva = $this->masiva([$a->id, $b->id, $c->id], [
            $this->item(
                'set_percentage_gain_lista_' . $this->mayorista->id,
                25,
                $this->etiqueta('Setear el', 'Margen de ganancia', $this->mayorista)
            ),
        ]);

        $this->assertSame(3, (int) $masiva->affected_count);

        $this->afirmar_pivote($this->pivote($a->id, $this->mayorista->id), 25, 151.25, 0, 'A / Mayorista');
        $this->afirmar_pivote($this->pivote($b->id, $this->mayorista->id), 25, 151.25, 0, 'B pasa de precio manual a margen');
        $this->afirmar_pivote($this->pivote($c->id, $this->mayorista->id), 25, 151.25, 0, 'C queda atado con el margen');

        // La otra lista no se toca.
        $this->afirmar_pivote($this->pivote($a->id, $this->minorista->id), 30, 157.30, 0, 'A / Minorista');
    }

    /**
     * CA4: "Aumentar el margen" no toca a los artículos con precio manual en esa lista: B sigue en
     * setear 1 / 200 y la masiva no cuenta ningún artículo afectado.
     *
     * @return void
     */
    public function test_aumentar_margen_no_toca_precio_manual()
    {
        $b = $this->articulo_b();

        $masiva = $this->masiva([$b->id], [
            $this->item(
                'increment_percentage_gain_lista_' . $this->mayorista->id,
                10,
                $this->etiqueta('Aumentar el', 'Margen de ganancia', $this->mayorista),
                0
            ),
        ]);

        $this->assertSame(0, (int) $masiva->affected_count, 'Ningún artículo cambió.');
        $this->assertSame(0, (int) $masiva->changes_count);

        $this->afirmar_pivote($this->pivote($b->id, $this->mayorista->id), 65.29, 200, 1, 'B sigue con su precio manual');

        // El mismo formulario sobre A y B juntos: A (calcula con margen) sube a 22 y B sigue igual.
        // Sin esta mitad, el test pasaría también en un sistema que ignora la clave por completo.
        $a = $this->articulo_a();

        $mixta = $this->masiva([$a->id, $b->id], [
            $this->item(
                'increment_percentage_gain_lista_' . $this->mayorista->id,
                10,
                $this->etiqueta('Aumentar el', 'Margen de ganancia', $this->mayorista),
                0
            ),
        ]);

        $this->assertSame(1, (int) $mixta->affected_count, 'Sólo A cambia.');
        $this->afirmar_pivote($this->pivote($a->id, $this->mayorista->id), 22, 147.62, 0, 'A sube a 22');
        $this->afirmar_pivote($this->pivote($b->id, $this->mayorista->id), 65.29, 200, 1, 'B sigue con su precio manual');
    }
}
