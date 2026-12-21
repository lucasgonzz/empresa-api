<?php

namespace Tests\Feature\CuentasPorUnidad;

use App\Models\CurrentAcount;
use App\Models\ExtencionEmpresa;
use Illuminate\Support\Facades\DB;

/**
 * Misión soporte-t250-m82 (ticket 250, Arfren) — CA10: la nota de crédito de proveedor dirigida a una compra respeta la
 * unidad de negocio. Una NC de la unidad A no puede dirigirse a una compra de la unidad B (el motor filtra la cola por
 * unidad pero toma el destino por `find()`, así que hay que rechazarlo en la entrada), y una compra de la misma unidad
 * se aplica y se mantiene después del `checkPagos` que el controlador corre al grabar la unidad.
 *
 * Escenario: extensión `multiempresa` y las unidades Fábrica y Local del escenario base de `CuentasPorUnidadTestCase`;
 * proveedor con una compra de Fábrica de 1.000 (1/11), una de Local de 500 (1/11, la más vieja de Local) y otra de Local
 * de 800 (3/11). Sin el destino, una NC de Local iría a la compra vieja de Local (500): el test distingue las dos.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 *
 * @group cuentas-por-unidad
 */
class Nota_credito_dirigida_por_unidad_Test extends CuentasPorUnidadTestCase
{
    /** Slug de la extensión nueva. */
    const SLUG_NC_A_COMPRA = 'nota_credito_proveedor_a_compra';

    /**
     * Arma el escenario de unidades, prende la extensión del dueño y siembra las tres compras del proveedor.
     *
     * @return array [cuenta, compra_fabrica, compra_local_vieja, compra_local_nueva]
     */
    protected function escenario_con_compras()
    {
        $this->armar_escenario(false);

        $extension = ExtencionEmpresa::where('slug', self::SLUG_NC_A_COMPRA)->first();

        if (is_null($extension)) {
            $extension = ExtencionEmpresa::forceCreate(['slug' => self::SLUG_NC_A_COMPRA, 'name' => 'Nota de crédito de proveedor a la compra elegida']);
        }

        $this->usuario()->extencions()->syncWithoutDetaching([$extension->id]);

        $proveedor = $this->crear_proveedor_cc('zz Proveedor NC por unidad');
        $cuenta = $this->cuenta_corriente_de('provider', $proveedor->id);

        $fabrica = $this->sembrar_compra_a_cuenta($proveedor, $this->e['sucursal_fabrica'], 1000, '2026-11-01');
        $local_vieja = $this->sembrar_compra_a_cuenta($proveedor, $this->e['sucursal_local'], 500, '2026-11-01');
        $local_nueva = $this->sembrar_compra_a_cuenta($proveedor, $this->e['sucursal_local'], 800, '2026-11-03');

        return [$cuenta, $fabrica, $local_vieja, $local_nueva];
    }

    /**
     * Foto de la cuenta: movimientos, imputaciones y saldo, para afirmar "no se escribió nada".
     *
     * @param \App\Models\CreditAccount $cuenta
     * @return array
     */
    protected function foto_de_la_cuenta($cuenta)
    {
        $movimientos = CurrentAcount::where('credit_account_id', $cuenta->id)->orderBy('id')
            ->get(['id', 'debe', 'haber', 'saldo', 'status', 'pagandose', 'to_pay_id', 'business_unit_id'])->toArray();

        $ids = array_column($movimientos, 'id');

        $imputaciones = DB::table('pagado_por')->whereIn('debe_id', $ids)->orderBy('debe_id')->orderBy('haber_id')
            ->get(['debe_id', 'haber_id', 'pagado'])->map(function ($fila) {
                return (array) $fila;
            })->all();

        return [$movimientos, $imputaciones, (float) DB::table('credit_accounts')->where('id', $cuenta->id)->value('saldo')];
    }

    /**
     * CA10: NC de la unidad Local dirigida a una compra de Fábrica -> 422 con los nombres de las dos unidades y nada escrito.
     * Hoy el endpoint ignora el destino y responde 201.
     *
     * @test
     */
    public function destino_de_otra_unidad_se_rechaza()
    {
        list($cuenta, $fabrica) = $this->escenario_con_compras();

        $antes = $this->foto_de_la_cuenta($cuenta);

        $respuesta = $this->nota_de_credito($cuenta, 300, '2026-11-10', [
            'business_unit_id' => $this->e['unidad_local'],
            'to_pay_id'        => $fabrica->id,
        ]);

        $respuesta->assertStatus(422);
        $this->assertStringContainsString('El movimiento elegido es de la unidad «Fábrica» y el pago es de «Local»', (string) $respuesta->json('message'));
        $this->assertEquals($antes, $this->foto_de_la_cuenta($cuenta), 'El rechazo no puede dejar nada escrito.');
    }

    /**
     * CA10: NC de Local dirigida a una compra de Local (la NUEVA, no la más vieja) -> se aplica ahí y se mantiene después del
     * `checkPagos` que corre el controlador al grabar la unidad.
     *
     * @test
     */
    public function destino_de_la_misma_unidad_se_aplica_y_se_mantiene()
    {
        list($cuenta, $fabrica, $local_vieja, $local_nueva) = $this->escenario_con_compras();

        $respuesta = $this->nota_de_credito($cuenta, 300, '2026-11-10', [
            'business_unit_id' => $this->e['unidad_local'],
            'to_pay_id'        => $local_nueva->id,
        ]);

        $respuesta->assertStatus(201);

        $nota = CurrentAcount::find((int) $respuesta->json('current_acount.id'));

        $this->assertEquals($local_nueva->id, $nota->to_pay_id, 'La NC guarda su destino.');
        $this->assertEquals($this->e['unidad_local'], (int) $nota->business_unit_id, 'Y su unidad.');

        $this->assertSame('pagandose', $local_nueva->fresh()->status);
        $this->assertEquals(300, (float) $local_nueva->fresh()->pagandose, 'Se aplicó a la compra elegida de Local.');
        $this->assertEquals(0, (float) $local_vieja->fresh()->pagandose, 'No a la más vieja de Local.');
        $this->assertEquals(0, (float) $fabrica->fresh()->pagandose, 'Ni a la de Fábrica.');
        $this->assertEquals([[(int) $local_nueva->id, 300.0]], $this->imputaciones_de($nota->id));
    }
}
