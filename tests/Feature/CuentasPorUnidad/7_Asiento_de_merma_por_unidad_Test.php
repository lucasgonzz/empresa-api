<?php

namespace Tests\Feature\CuentasPorUnidad;

use Illuminate\Support\Facades\DB;
use Tests\Feature\TransferenciasEntreUnidades\TransferenciasTestCase;

/**
 * Cuentas por unidad (c3) - el asiento de la MERMA de una transferencia entre unidades (c2) lleva la unidad de DESTINO de la
 * transferencia (fuente `deposit_movement_differences`). Se agrego al integrar c2: el resolver de unidades de c3 no conocia esa
 * fuente y la dejaba sin unidad.
 *
 * Escenario de c2: transferencia de Deposito A (Fabrica) a Deposito B (Local), recibida con una merma de 5.
 *
 * IMPORTANTE (PHP 7.4): el codigo tiene que correr en PHP 7.4 (ver RESTRICCIONES.md de la mision).
 *
 * @group cuentas-por-unidad
 */
class Asiento_de_merma_por_unidad_Test extends TransferenciasTestCase
{
    /**
     * Id de la merma (primera diferencia de tipo merma) de una transferencia.
     *
     * @param int $transferencia_id
     * @return int|null
     */
    protected function merma_de($transferencia_id)
    {
        $valor = DB::table('deposit_movement_differences')->where('deposit_movement_id', $transferencia_id)->where('kind', 'merma')->orderBy('id')->value('id');

        return is_null($valor) ? null : (int) $valor;
    }

    /**
     * La merma asienta con la unidad de destino (Local), no con la de origen. Con la fotografia de la transferencia y tambien si
     * la transferencia no la guardo (se cae a la unidad del deposito de destino).
     *
     * @test
     */
    public function test_la_merma_lleva_la_unidad_de_destino()
    {
        $e = $this->escenario();

        /* El gate de multiempresa es memoria de proceso: se olvida porque la extension se acaba de dar (en produccion lo hace UserExtencionController). */
        \App\Http\Controllers\Helpers\business_units\MultiempresaGate::forget();

        $this->activar_contabilidad();
        $this->assert_esquema_transferencias();

        $id = $this->transferencia_enviada($e);

        $this->recibir($id, [$this->clave($e['chocolate'], $e['l1']) => [95, 'merma']])->assertStatus(200);

        $this->procesar();

        $merma = $this->merma_de($id);

        $this->assertNotNull($merma, 'Precondicion: la recepcion dejo una merma.');

        $asientos = $this->activos_de('deposit_movement_differences', $merma);

        $this->assertCount(1, $asientos, 'Precondicion: la merma tiene su asiento.');
        $this->assertSame($e['unidad_local'], (int) $asientos[0]->business_unit_id, 'El asiento de la merma es de la unidad de destino (Local).');

        /* Sin la fotografia de la transferencia se cae a la unidad del deposito de destino: otro asiento nuevo, misma unidad. */
        DB::table('deposit_movements')->where('id', $id)->update(['to_business_unit_id' => null]);

        $this->assertSame($e['unidad_local'], (int) DB::table('addresses')->where('id', $e['id_b'])->value('business_unit_id'), 'Precondicion: el deposito de destino es de Local.');

        $this->assertSame(
            $e['unidad_local'],
            (int) \App\Http\Controllers\Helpers\business_units\UnidadDeAsientoResolver::resolver($this->usuario()->id, 'deposit_movement_differences', $merma),
            'Sin la fotografia, la unidad sale del deposito de destino.'
        );
    }
}
