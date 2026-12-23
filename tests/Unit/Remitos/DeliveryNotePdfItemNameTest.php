<?php

namespace Tests\Unit\Remitos;

use App\Http\Controllers\Pdf\DeliveryNotePdf;
use App\Models\Article;
use App\Models\DeliveryNoteItem;
use App\Models\Service;
use PHPUnit\Framework\TestCase;

/**
 * Servicios en remitos (mision soporte-t251-m88, ticket 251) - nombre del renglon en el PDF del remito (CA2).
 *
 * Contrato que fija este test (seccion 2.9 del plan): `DeliveryNotePdf::item_name($item)` es publico y
 * estatico y devuelve el nombre del articulo del renglon; si el renglon es de servicio, el nombre del
 * servicio; si no tiene ninguno de los dos, un texto vacio (como hoy). No toca la base: las relaciones se
 * cargan a mano en el renglon.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class DeliveryNotePdfItemNameTest extends TestCase
{
    /**
     * Renglon de remito con las relaciones ya cargadas (null = relacion cargada pero vacia).
     *
     * @param \App\Models\Article|null $articulo
     * @param \App\Models\Service|null $servicio
     * @return \App\Models\DeliveryNoteItem
     */
    protected function renglon($articulo, $servicio)
    {
        $item = new DeliveryNoteItem();

        $item->setRelation('article', $articulo);
        $item->setRelation('service', $servicio);

        return $item;
    }

    /**
     * El nombre sale del articulo, del servicio, o es vacio si no hay ninguno.
     *
     * @test
     */
    public function test_nombre_de_articulo_servicio_y_vacio()
    {
        $articulo = (new Article())->forceFill(['name' => 'Tornillo zz']);
        $servicio = (new Service())->forceFill(['name' => 'Colocación zz']);

        $this->assertSame('Tornillo zz', DeliveryNotePdf::item_name($this->renglon($articulo, null)), 'Renglon de articulo.');
        $this->assertSame('Colocación zz', DeliveryNotePdf::item_name($this->renglon(null, $servicio)), 'Renglon de servicio.');
        $this->assertSame('', DeliveryNotePdf::item_name($this->renglon(null, null)), 'Sin articulo ni servicio: vacio, como hoy.');
    }
}
