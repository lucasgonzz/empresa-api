<?php

namespace Tests\Unit\Contabilidad;

use App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft;
use PHPUnit\Framework\TestCase;

/**
 * Contabilidad (b1) - hash del asiento que se espera generar (`EntryDraft::hash()`).
 *
 * El hash es lo que hace idempotente la regeneracion: se calcula sobre las lineas expresadas POR ROL
 * (rol, referencia, debe y haber redondeados a 2 decimales) mas la fecha, nunca sobre la cuenta a la
 * que hoy apunta cada rol. Asi cambiar el mapeo de una operacion a otra cuenta no obliga a re-asentar
 * todo lo anterior.
 *
 * Contrato de la API que fijan estos tests (el plan solo nombra `EntryDraft`):
 *  - `new EntryDraft($fecha 'Y-m-d', $descripcion)`
 *  - `add_line($rol, $debe, $haber, $tipo_de_referencia = null, $id_de_referencia = null)`
 *  - `hash()` devuelve el sha256 en hexadecimal (64 caracteres).
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 */
class EntryHashTest extends TestCase
{
    /**
     * Arma el borrador de una venta a cuenta corriente con costo.
     *
     * @param string $fecha
     * @param float $total
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft
     */
    protected function borrador_de_venta($fecha, $total)
    {
        $borrador = new EntryDraft($fecha, 'Venta N° 1');

        $borrador->add_line('receivables', $total, 0);
        $borrador->add_line('sales', 0, $total);
        $borrador->add_line('cogs', 600, 0);
        $borrador->add_line('inventory', 0, 600);

        return $borrador;
    }

    /**
     * El mismo contenido da el mismo hash (sha256 de 64 caracteres hexadecimales), aunque los importes
     * lleguen como texto o con mas decimales que los dos que se guardan.
     *
     * @group contabilidad
     * @test
     */
    public function mismo_contenido_mismo_hash()
    {
        $uno = $this->borrador_de_venta('2030-06-01', 1210);
        $otro = $this->borrador_de_venta('2030-06-01', 1210);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $uno->hash(), 'El hash es un sha256 hexadecimal.');
        $this->assertSame($uno->hash(), $otro->hash(), 'Mismo contenido, mismo hash.');
        $this->assertSame($uno->hash(), $uno->hash(), 'Calcularlo dos veces da lo mismo.');

        /* Redondeo a 2 decimales y tipo del importe: 1210.004 y "1210.00" son el mismo 1.210,00. */
        $redondeado = $this->borrador_de_venta('2030-06-01', 1210.004);
        $como_texto = $this->borrador_de_venta('2030-06-01', '1210.00');

        $this->assertSame($uno->hash(), $redondeado->hash(), 'Los importes se redondean a 2 decimales antes del hash.');
        $this->assertSame($uno->hash(), $como_texto->hash(), 'El tipo con que llega el importe no cambia el hash.');

        /* La referencia (por ejemplo la caja) entra al hash con el mismo criterio. */
        $con_caja = new EntryDraft('2030-06-01', 'Venta de contado');
        $con_caja->add_line('cash', 1000, 0, 'caja', 7);
        $con_caja->add_line('sales', 0, 1000);

        $con_caja_como_texto = new EntryDraft('2030-06-01', 'Venta de contado');
        $con_caja_como_texto->add_line('cash', '1000.00', 0, 'caja', '7');
        $con_caja_como_texto->add_line('sales', 0, '1000');

        $this->assertSame($con_caja->hash(), $con_caja_como_texto->hash());
    }

    /**
     * El hash depende del ROL, la referencia, los importes y la fecha; no de ninguna cuenta (el
     * borrador ni siquiera conoce cuentas): cambiar cualquiera de esas cuatro cosas cambia el hash.
     *
     * @group contabilidad
     * @test
     */
    public function hash_no_depende_de_la_cuenta()
    {
        $base = $this->borrador_de_venta('2030-06-01', 1210);

        $this->assertNotSame($base->hash(), $this->borrador_de_venta('2030-06-02', 1210)->hash(), 'Otra fecha, otro hash.');
        $this->assertNotSame($base->hash(), $this->borrador_de_venta('2030-06-01', 1211)->hash(), 'Otro importe, otro hash.');

        $otro_rol = new EntryDraft('2030-06-01', 'Venta N° 1');
        $otro_rol->add_line('receivables', 1210, 0);
        $otro_rol->add_line('expenses', 0, 1210);
        $otro_rol->add_line('cogs', 600, 0);
        $otro_rol->add_line('inventory', 0, 600);

        $this->assertNotSame($base->hash(), $otro_rol->hash(), 'Otro rol, otro hash.');

        $con_referencia_a = new EntryDraft('2030-06-01', 'Venta de contado');
        $con_referencia_a->add_line('cash', 1000, 0, 'caja', 7);
        $con_referencia_a->add_line('sales', 0, 1000);

        $con_referencia_b = new EntryDraft('2030-06-01', 'Venta de contado');
        $con_referencia_b->add_line('cash', 1000, 0, 'caja', 8);
        $con_referencia_b->add_line('sales', 0, 1000);

        $this->assertNotSame($con_referencia_a->hash(), $con_referencia_b->hash(), 'Otra caja de referencia, otro hash.');

        /* El borrador no expone ninguna cuenta: el hash no tiene de donde depender de ellas. */
        $this->assertFalse(method_exists($base, 'set_account'), 'El borrador trabaja con roles, no con cuentas.');
        $this->assertFalse(property_exists($base, 'accounting_account_id'));
    }
}
