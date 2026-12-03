<?php

namespace Tests\Feature\Lotes;

use App\Models\ProviderOrder;
use App\Models\Sale;

/**
 * Lotes y vencimientos (a1) - trazabilidad de un lote en ambos sentidos.
 *
 * Cubre CA12: el lote L-AZ-01 se compra (CA3) y se vende 30 a "Heladeria Sur";
 * `GET api/article-lots/{id}/trazabilidad` lo cuenta de las dos puntas.
 *
 * Contrato de la respuesta: `de_donde_vino` y `a_donde_fue`, dos listas. Cada fila trae `tipo`
 * ('compra', 'activacion', 'conciliacion', 'venta', 'transferencia', 'baja', 'ajuste'), `amount`
 * (con signo) y, segun el tipo: `provider_order_id`, `provider_name` y `numero` (compra);
 * `sale_id`, `client_name` y `numero` (venta).
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union
 * types, promocion de constructor, readonly, enum ni #[...].
 */
class Trazabilidad_de_lote_Test extends LotesTestCase
{
    /**
     * Primera fila de una lista con ese tipo, o null.
     *
     * @param array $filas
     * @param string $tipo
     * @return array|null
     */
    protected function fila_de_tipo($filas, $tipo)
    {
        foreach ($filas as $fila) {
            if (isset($fila['tipo']) && $fila['tipo'] === $tipo) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * CA12: compra de 100 con lote L-AZ-01 y venta de 30 a "Heladeria Sur".
     *
     * @group lotes
     * @test
     */
    public function test_trazabilidad_compra_a_cliente()
    {
        $a = $this->sucursal();

        $azucar = $this->crear_articulo('zz Azucar lotes trazabilidad', ['stock' => 0]);

        $this->activar_lotes($azucar, 1)->assertStatus(200);

        $compra = $this->crear_compra_con($this->payload_compra_de($azucar, $a, 100, 1350, [
            'lot_code'            => 'L-AZ-01',
            'lot_expiration_date' => '2027-03-31',
        ]));

        $cliente = $this->crear_cliente('Heladería Sur');

        $venta = $this->crear_venta(
            [['article' => $azucar, 'amount' => 30, 'price' => 100]],
            ['client_id' => $cliente->id]
        );

        $lote_id = $this->lote_id($azucar, 'L-AZ-01');

        $this->assertNotNull($lote_id, 'La compra tenia que crear el lote L-AZ-01.');

        $respuesta = $this->getJson('api/article-lots/'.$lote_id.'/trazabilidad');

        $respuesta->assertStatus(200);

        /* De donde vino: la compra, con proveedor y numero. */
        $origen = $this->fila_de_tipo($respuesta->json('de_donde_vino'), 'compra');

        $this->assertNotNull($origen, '"De donde vino" tiene que traer la compra.');
        $this->assertEquals($compra->id, (int) $origen['provider_order_id']);
        $this->assertEquals($compra->provider->name, $origen['provider_name']);
        $this->assertEquals(ProviderOrder::find($compra->id)->num, $origen['numero']);
        $this->assertEquals(100.0, (float) $origen['amount']);

        /* A donde fue: la venta, con cliente, numero y -30. */
        $destino = $this->fila_de_tipo($respuesta->json('a_donde_fue'), 'venta');

        $this->assertNotNull($destino, '"A donde fue" tiene que traer la venta.');
        $this->assertEquals($venta->id, (int) $destino['sale_id']);
        $this->assertEquals('Heladería Sur', $destino['client_name']);
        $this->assertEquals(Sale::find($venta->id)->num, $destino['numero']);
        $this->assertEquals(-30.0, (float) $destino['amount']);
    }
}
