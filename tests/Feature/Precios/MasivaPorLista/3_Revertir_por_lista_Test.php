<?php

namespace Tests\Feature\Precios\MasivaPorLista;

/**
 * Revertir una masiva por lista (misión precios-masivos-listas, 1/12/2026; PLAN CA7), por
 * `POST api/masive-update/{id}/revert` y con la cola de tandas real.
 *
 * Lo que se fija: cada pivote vuelve a como estaba ANTES de la masiva (margen, si el precio era
 * manual y precio final recalculado por el motor); un artículo al que la masiva le ató la fila
 * queda calculando con el margen de la lista; y una masiva con margen Y precio manual de la misma
 * lista en el mismo formulario se revierte al estado previo a la masiva (no al intermedio).
 *
 * Hoy la masiva misma ya falla con "Unknown column", y la reversión tampoco tiene rama para estas
 * claves.
 *
 * IMPORTANTE (PHP 7.4): no usar sintaxis ni funciones de PHP 8 ni de PHP 8.1 (expresiones de
 * comparación nuevas, operador de acceso seguro, argumentos nombrados, tipos unión, etc.).
 *
 * @group precios-masivos-listas
 */
class Revertir_por_lista_Test extends MasivaPorListaTestCase
{
    use \Tests\Support\EjecutaMasivasAsincronas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armar_comercios();
    }

    /**
     * CA7: revertir "Aumentar el margen 10 %" deja A / Mayorista en 20 / 145,20.
     *
     * @return void
     */
    public function test_revertir_margen()
    {
        $a = $this->articulo_a();

        $masiva = $this->masiva([$a->id], [
            $this->item(
                'increment_percentage_gain_lista_' . $this->mayorista->id,
                10,
                $this->etiqueta('Aumentar el', 'Margen de ganancia', $this->mayorista),
                0
            ),
        ]);

        $this->afirmar_pivote($this->pivote($a->id, $this->mayorista->id), 22, 147.62, 0, 'Tras la masiva');

        $this->revertir($masiva);

        $this->afirmar_pivote($this->pivote($a->id, $this->mayorista->id), 20, 145.20, 0, 'A / Mayorista revertido');
        $this->afirmar_pivote($this->pivote($a->id, $this->minorista->id), 30, 157.30, 0, 'A / Minorista intacto');
    }

    /**
     * CA7: revertir "Setear el margen en 25" sobre A, B y C: A vuelve a 20 / 145,20; B vuelve a su
     * precio manual (setear 1 / 200); C, al que la masiva le ató la fila, queda calculando con el
     * margen de la lista (20 / 145,20, sin precio manual).
     *
     * @return void
     */
    public function test_revertir_setear_margen_y_fila_atada()
    {
        $a = $this->articulo_a();
        $b = $this->articulo_b();
        $c = $this->crear_articulo($this->dueno, ['name' => 'zz Articulo C', 'cost' => 100]);

        $masiva = $this->masiva([$a->id, $b->id, $c->id], [
            $this->item(
                'set_percentage_gain_lista_' . $this->mayorista->id,
                25,
                $this->etiqueta('Setear el', 'Margen de ganancia', $this->mayorista)
            ),
        ]);

        $this->afirmar_pivote($this->pivote($b->id, $this->mayorista->id), 25, 151.25, 0, 'Tras la masiva: B calcula con margen');

        $this->revertir($masiva);

        $this->afirmar_pivote($this->pivote($a->id, $this->mayorista->id), 20, 145.20, 0, 'A / Mayorista revertido');
        $this->afirmar_pivote($this->pivote($b->id, $this->mayorista->id), 65.29, 200, 1, 'B vuelve a su precio manual');
        $this->afirmar_pivote($this->pivote($c->id, $this->mayorista->id), 20, 145.20, 0, 'C calcula con el margen de la lista');
    }

    /**
     * CA7: revertir "Setear el precio manual 180" sobre A (vuelve al margen de la lista) y
     * "Aumentar el precio manual 10 %" sobre B (vuelve a 200).
     *
     * @return void
     */
    public function test_revertir_precio_manual()
    {
        $a = $this->articulo_a();
        $b = $this->articulo_b();

        $seteo = $this->masiva([$a->id], [
            $this->item('set_price_lista_' . $this->mayorista->id, 180, $this->etiqueta('Setear el', 'Precio manual', $this->mayorista)),
        ]);

        $this->afirmar_pivote($this->pivote($a->id, $this->mayorista->id), false, 180, 1, 'Tras setear 180');

        $this->revertir($seteo);

        $this->afirmar_pivote($this->pivote($a->id, $this->mayorista->id), 20, 145.20, 0, 'A / Mayorista vuelve al margen de la lista');

        $aumento = $this->masiva([$b->id], [
            $this->item('increment_price_lista_' . $this->mayorista->id, 10, $this->etiqueta('Aumentar el', 'Precio manual', $this->mayorista), 0),
        ]);

        $this->afirmar_pivote($this->pivote($b->id, $this->mayorista->id), false, 220, 1, 'Tras aumentar 10 %');

        $this->revertir($aumento);

        $this->afirmar_pivote($this->pivote($b->id, $this->mayorista->id), 65.29, 200, 1, 'B vuelve a 200');
    }

    /**
     * CA7: margen Y precio manual de la MISMA lista en un solo formulario: se aplican en el orden
     * del formulario (primero el margen, después el precio) y queda el precio manual. Al revertir
     * vuelve al estado previo a la masiva (20 / 145,20), no al margen intermedio de 25.
     *
     * @return void
     */
    public function test_margen_y_precio_misma_lista()
    {
        $a = $this->articulo_a();

        $masiva = $this->masiva([$a->id], [
            $this->item('set_percentage_gain_lista_' . $this->mayorista->id, 25, $this->etiqueta('Setear el', 'Margen de ganancia', $this->mayorista)),
            $this->item('set_price_lista_' . $this->mayorista->id, 180, $this->etiqueta('Setear el', 'Precio manual', $this->mayorista)),
        ]);

        $this->afirmar_pivote($this->pivote($a->id, $this->mayorista->id), false, 180, 1, 'Gana el precio manual');

        $this->revertir($masiva);

        $this->afirmar_pivote($this->pivote($a->id, $this->mayorista->id), 20, 145.20, 0, 'Vuelve al estado previo a la masiva');
    }
}
