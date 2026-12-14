<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\VentaEnDolaresHelper;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Migración de datos de la configuración «Vendo en dólares» (misión venta-en-dolares, 14/12/2026, D5).
 *
 * Deja `users.vende_en_dolares` en 1 a cada dueño que ya trabaja en dólares y en 0 a los demás, para
 * que al actualizar nadie pierda lo que ya usa:
 *
 *     php artisan ventas-en-dolares:migrar --simular     # sólo lista dueño -> valor y motivo
 *     php artisan ventas-en-dolares:migrar               # escribe
 *     php artisan ventas-en-dolares:migrar --user_id=38  # un solo dueño
 *
 * Criterio (VentaEnDolaresHelper::criterio_del_dueno()): 1 si tiene la extensión `ventas_en_dolares`,
 * o ventas / presupuestos / compras / gastos en dólares, o movimientos o saldo de cuenta corriente en
 * dólares, o precios por moneda en dólares en sus listas; si no, 0. A los que quedan en 1 SIN la
 * extensión se les siembran las filas por moneda de sus listas (sin mover un solo precio en pesos).
 *
 * Reglas:
 *  - Sólo dueños (`owner_id` NULL), de a 200 (`chunkById`); nunca empleados.
 *  - Sólo toca a quien tiene la columna en NULL: quien ya eligió 0 o 1 no se toca. Es idempotente:
 *    la segunda corrida no cambia nada.
 *  - `--simular` no escribe nada (ni la columna ni las filas por moneda).
 *
 * Salida, una línea por dueño, apta para grep:
 *     VENTAS_EN_DOLARES dueno=<id> valor=<0|1> motivo=<motivo> filas_sembradas=<n>
 * (con `--simular` la última clave es `filas_a_sembrar=<pares artículo-lista>`).
 */
class MigrarVentaEnDolares extends Command
{
    /**
     * @var string
     */
    protected $signature = 'ventas-en-dolares:migrar {--simular : Sólo lista qué haría, sin escribir} {--user_id= : Migrar sólo a este dueño}';

    /**
     * @var string
     */
    protected $description = 'Deja users.vende_en_dolares en 1 para los dueños que ya trabajan en dólares y en 0 para el resto';

    /**
     * Recorre los dueños sin migrar y les asigna su valor.
     *
     * @return int  Código de salida (0 = bien).
     */
    public function handle()
    {
        // En simulación no se escribe nada.
        $simular = (bool) $this->option('simular');

        // Si se pidió un dueño puntual, sólo ése.
        $user_id = $this->option('user_id');

        // Contadores del resumen final.
        $total = array('prendidos' => 0, 'apagados' => 0, 'filas_sembradas' => 0);

        $consulta = User::query()->whereNull('owner_id')->whereNull('vende_en_dolares');

        if (!empty($user_id)) {
            $consulta->where('id', (int) $user_id);
        }

        $consulta->chunkById(200, function ($duenos) use ($simular, &$total) {

            foreach ($duenos as $dueno) {

                list($valor, $motivo) = VentaEnDolaresHelper::criterio_del_dueno($dueno);

                // Una cuenta que queda prendida SIN la extensión necesita las filas por moneda.
                $necesita_siembra = $valor === 1 && !UserHelper::tiene_extension_ventas_en_dolares_cruda($dueno);

                if ($simular) {

                    $a_sembrar = $necesita_siembra ? VentaEnDolaresHelper::contar_pares_a_sembrar($dueno) : 0;

                    $this->line('VENTAS_EN_DOLARES dueno=' . $dueno->id . ' valor=' . $valor . ' motivo=' . $motivo . ' filas_a_sembrar=' . $a_sembrar . ' simulado=1');

                } else {

                    $sembradas = 0;

                    DB::transaction(function () use ($dueno, $valor, $necesita_siembra, &$sembradas) {

                        // Primero la siembra y después el valor: si la siembra falla, el dueño sigue en NULL y la
                        // próxima corrida lo retoma.
                        if ($necesita_siembra) {
                            $sembradas = VentaEnDolaresHelper::sembrar_filas_por_moneda($dueno);
                        }

                        DB::table('users')->where('id', $dueno->id)->whereNull('vende_en_dolares')->update(array('vende_en_dolares' => $valor));
                    });

                    $total['filas_sembradas'] += $sembradas;

                    $this->line('VENTAS_EN_DOLARES dueno=' . $dueno->id . ' valor=' . $valor . ' motivo=' . $motivo . ' filas_sembradas=' . $sembradas);
                }

                $total[$valor === 1 ? 'prendidos' : 'apagados']++;
            }
        });

        $this->line('VENTAS_EN_DOLARES_RESUMEN prendidos=' . $total['prendidos'] . ' apagados=' . $total['apagados'] . ' filas_sembradas=' . $total['filas_sembradas'] . ($simular ? ' simulado=1' : ''));

        return 0;
    }
}
