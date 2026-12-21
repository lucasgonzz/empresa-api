<?php

namespace Tests\Feature\CurrentAcount;

use App\Http\Controllers\Helpers\CreditAccountHelper;
use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\Provider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\EmpresaTestCase;

/**
 * Misión soporte-t250-m82, ronda 2 (hallazgo MAYOR del revisor): una cuenta real consistente tiene `updated_at` viejo en la
 * cuenta y en el proveedor; la reimputación los reescribe siempre (saldo numérico vs texto), así que el Paso A de
 * `cuenta_corriente:dirigir_nota_credito` NO puede tomarlos como "diferencias previas" (la cuenta 343 de Arfren quedaría
 * sin reparar). Tampoco `--revertir` puede bloquearse por una escritura posterior ajena en esas marcas.
 *
 * Los tests de `13_` corren check_saldos justo antes, en el mismo segundo, y por eso no lo veían: acá se atrasan las marcas.
 *
 * IMPORTANTE: corre en PHP 7.4 de producción; nada de sintaxis de PHP 8 en este archivo.
 *
 * @group cuenta-corriente
 */
class Reparar_destino_con_fechas_de_modificacion_viejas_Test extends EmpresaTestCase
{
    const COMANDO = 'cuenta_corriente:dirigir_nota_credito';

    /** @var string */
    private $carpeta;

    /** @return void */
    protected function setUp(): void
    {
        parent::setUp();
        $this->carpeta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cc-nc-viejas-'.bin2hex(random_bytes(8));
        mkdir($this->carpeta, 0700);
    }

    /** @return void */
    protected function tearDown(): void
    {
        foreach (glob($this->carpeta.DIRECTORY_SEPARATOR.'*') ?: [] as $archivo) {
            unlink($archivo);
        }
        rmdir($this->carpeta);
        parent::tearDown();
    }

    /**
     * Escenario del plan (D_viejo 1.000, D_destino 500, NC 300 FIFO a D_viejo) con TODAS las marcas de modificación en 2026-03-10.
     *
     * @return array cuenta, destino, nc
     */
    private function escenario_con_marcas_viejas()
    {
        $usuario = $this->app['auth']->user()->id;
        $proveedor = Provider::create(['name' => 'zz NC viejas '.bin2hex(random_bytes(3)), 'user_id' => $usuario, 'status' => 'active']);
        CreditAccountHelper::crear_credit_accounts('provider', $proveedor->id, $usuario);
        $cuenta = CreditAccount::where('model_name', 'provider')->where('model_id', $proveedor->id)->where('moneda_id', 1)->first();

        $filas = [[1000, null, '2026-01-10', 'sin_pagar'], [500, null, '2026-02-10', 'sin_pagar'], [null, 300, '2026-03-10', 'nota_credito']];
        $ids = [];
        foreach ($filas as $i => $f) {
            $ids[] = CurrentAcount::create(['credit_account_id' => $cuenta->id, 'provider_id' => $proveedor->id, 'user_id' => $usuario,
                'moneda_id' => 1, 'debe' => $f[0], 'haber' => $f[1], 'pagandose' => 0, 'is_provisorio' => 0, 'status' => $f[3],
                'detalle' => 'Movimiento '.$i, 'created_at' => $f[2].' 10:00:00', 'updated_at' => $f[2].' 10:00:00'])->id;
        }
        CurrentAcountHelper::check_saldos_y_pagos($cuenta->id);

        // Lo que tiene una cuenta real: todo con fecha de modificación vieja.
        $vieja = '2026-03-10 10:00:00';
        DB::table('current_acounts')->where('credit_account_id', $cuenta->id)->update(['updated_at' => $vieja]);
        DB::table('pagado_por')->whereIn('haber_id', $ids)->update(['created_at' => $vieja, 'updated_at' => $vieja]);
        DB::table('credit_accounts')->where('id', $cuenta->id)->update(['updated_at' => $vieja]);
        DB::table('providers')->where('id', $proveedor->id)->update(['updated_at' => $vieja]);

        return ['cuenta' => $cuenta->fresh(), 'destino' => $ids[1], 'nc' => $ids[2]];
    }

    /**
     * Foto cruda y completa de la cuenta, del proveedor y de sus movimientos e imputaciones.
     *
     * @param \App\Models\CreditAccount $cuenta
     * @return array
     */
    private function foto($cuenta)
    {
        $ids = DB::table('current_acounts')->where('credit_account_id', $cuenta->id)->pluck('id')->all();
        return [
            (array) DB::table('credit_accounts')->where('id', $cuenta->id)->first(),
            (array) DB::table('providers')->where('id', $cuenta->model_id)->first(),
            DB::table('current_acounts')->where('credit_account_id', $cuenta->id)->orderBy('id')->get()->map(function ($f) { return (array) $f; })->all(),
            DB::table('pagado_por')->whereIn('haber_id', $ids)->orderBy('debe_id')->orderBy('haber_id')
                ->get(['debe_id', 'haber_id', 'pagado', 'total_pago', 'a_cubrir', 'fondos_iniciales', 'nuevos_fondos', 'remantente', 'created_at', 'updated_at'])
                ->map(function ($f) { return (array) $f; })->all(),
        ];
    }

    /**
     * @param array $e
     * @param array $extra
     * @return array [exit, salida]
     */
    private function correr($e, $extra)
    {
        $exit = Artisan::call(self::COMANDO, array_merge(['--cuenta' => $e['cuenta']->id, '--nota' => $e['nc'], '--destino' => $e['destino']], $extra));
        return [$exit, Artisan::output()];
    }

    /**
     * Con marcas viejas la simulación y la aplicación NO ven "diferencias previas", y aplicar + revertir deja todo exacto.
     *
     * @test
     */
    public function marcas_viejas_no_son_diferencias_previas_y_revertir_es_exacto()
    {
        $e = $this->escenario_con_marcas_viejas();
        $antes = $this->foto($e['cuenta']);
        $respaldo = $this->carpeta.DIRECTORY_SEPARATOR.'respaldo.json';

        list($exit, $salida) = $this->correr($e, []);
        $this->assertSame(0, $exit, $salida);
        $this->assertStringNotContainsString('diferencias ajenas', $salida);
        $this->assertStringContainsString('SIMULACIÓN: no se escribió nada', $salida);
        $this->assertEquals($antes, $this->foto($e['cuenta']), 'Simular no escribe ni toca fechas.');

        list($exit, $salida) = $this->correr($e, ['--aplicar' => true, '--respaldo' => $respaldo]);
        $this->assertSame(0, $exit, $salida);
        $this->assertEquals($e['destino'], CurrentAcount::find($e['nc'])->to_pay_id);

        list($exit, $salida) = $this->correr($e, ['--revertir' => true, '--aplicar' => true, '--respaldo' => $respaldo]);
        $this->assertSame(0, $exit, $salida);
        $this->assertEquals($antes, $this->foto($e['cuenta']), 'Revertir restituye exacto, marcas viejas incluidas.');
    }

    /**
     * Una escritura posterior ajena en `updated_at` del proveedor no bloquea la reversión (que igual deja las marcas del respaldo).
     *
     * @test
     */
    public function una_escritura_ajena_en_las_marcas_no_bloquea_revertir()
    {
        $e = $this->escenario_con_marcas_viejas();
        $antes = $this->foto($e['cuenta']);
        $respaldo = $this->carpeta.DIRECTORY_SEPARATOR.'respaldo.json';

        list($exit, $salida) = $this->correr($e, ['--aplicar' => true, '--respaldo' => $respaldo]);
        $this->assertSame(0, $exit, $salida);

        // Alguien toca el proveedor y la cuenta (p. ej. un recálculo) sin cambiar nada relevante.
        DB::table('providers')->where('id', $e['cuenta']->model_id)->update(['updated_at' => '2026-12-01 09:00:00']);
        DB::table('credit_accounts')->where('id', $e['cuenta']->id)->update(['updated_at' => '2026-12-01 09:00:00']);

        list($exit, $salida) = $this->correr($e, ['--revertir' => true, '--aplicar' => true, '--respaldo' => $respaldo]);
        $this->assertSame(0, $exit, $salida);
        $this->assertEquals($antes, $this->foto($e['cuenta']));
    }
}
