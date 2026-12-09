<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Formulas y produccion (mision formulas-produccion-lotes, sub-bloque a2a).
 *
 * Una orden de produccion simple (un paso) se guarda en `production_batches` con
 * `is_production_run = 1`. Esta migracion suma las columnas que necesita:
 * numero de orden, fecha, codigo y vencimiento del lote del producto, cantidad obtenida, costos,
 * token anti doble clic, depositos, movimiento de alta del producto y fecha de anulacion.
 * Produccion V2 no usa ninguna: sus lotes quedan con `is_production_run = 0`.
 *
 * Idempotente (cada columna e indice se agrega solo si falta), sin foreign keys.
 */
class AddProductionRunColumnsToProductionBatchesTable extends Migration
{
    /**
     * Columnas nuevas: nombre => funcion que la declara en el Blueprint.
     *
     * @return array
     */
    protected function columnas()
    {
        return [
            // 1 = orden simple de "Formulas y produccion"; 0 = lote de Produccion V2.
            'is_production_run' => function (Blueprint $table) {
                $table->tinyInteger('is_production_run')->default(0);
            },
            // Numero correlativo de la orden por dueño.
            'run_number' => function (Blueprint $table) {
                $table->integer('run_number')->nullable();
            },
            'production_date' => function (Blueprint $table) {
                $table->date('production_date')->nullable();
            },
            // Codigo del lote del producto (queda aca aunque el producto no use lotes).
            'lot_code' => function (Blueprint $table) {
                $table->string('lot_code', 60)->nullable();
            },
            'expiration_date' => function (Blueprint $table) {
                $table->date('expiration_date')->nullable();
            },
            // Unidades realmente obtenidas (por defecto las planeadas).
            'obtained_amount' => function (Blueprint $table) {
                $table->decimal('obtained_amount', 18, 4)->nullable();
            },
            'materials_cost' => function (Blueprint $table) {
                $table->decimal('materials_cost', 18, 2)->nullable();
            },
            'total_cost' => function (Blueprint $table) {
                $table->decimal('total_cost', 18, 2)->nullable();
            },
            'unit_cost' => function (Blueprint $table) {
                $table->decimal('unit_cost', 18, 4)->nullable();
            },
            // Token que genera la SPA al abrir el formulario: evita ordenes dobles por doble clic.
            'client_token' => function (Blueprint $table) {
                $table->string('client_token', 40)->nullable();
            },
            // Movimiento de stock con el que entro el producto terminado.
            'output_stock_movement_id' => function (Blueprint $table) {
                $table->integer('output_stock_movement_id')->nullable();
            },
            // Deposito de donde salen los insumos y deposito donde entra el producto.
            'address_id' => function (Blueprint $table) {
                $table->integer('address_id')->nullable();
            },
            'to_address_id' => function (Blueprint $table) {
                $table->integer('to_address_id')->nullable();
            },
            'canceled_at' => function (Blueprint $table) {
                $table->timestamp('canceled_at')->nullable();
            },
        ];
    }

    /**
     * Agrega las columnas y los indices que falten.
     *
     * @return void
     */
    public function up()
    {
        foreach ($this->columnas() as $nombre => $declarar) {
            if (!Schema::hasColumn('production_batches', $nombre)) {
                Schema::table('production_batches', $declarar);
            }
        }

        $indices = $this->indices_existentes();

        if (!in_array('pb_user_run_idx', $indices)) {
            Schema::table('production_batches', function (Blueprint $table) {
                $table->index(['user_id', 'is_production_run'], 'pb_user_run_idx');
            });
        }

        if (!in_array('pb_user_token_idx', $indices)) {
            Schema::table('production_batches', function (Blueprint $table) {
                $table->index(['user_id', 'client_token'], 'pb_user_token_idx');
            });
        }
    }

    /**
     * Retira los indices y las columnas que agrego up().
     *
     * @return void
     */
    public function down()
    {
        $indices = $this->indices_existentes();

        foreach (['pb_user_run_idx', 'pb_user_token_idx'] as $indice) {
            if (in_array($indice, $indices)) {
                Schema::table('production_batches', function (Blueprint $table) use ($indice) {
                    $table->dropIndex($indice);
                });
            }
        }

        foreach (array_keys($this->columnas()) as $nombre) {
            if (Schema::hasColumn('production_batches', $nombre)) {
                Schema::table('production_batches', function (Blueprint $table) use ($nombre) {
                    $table->dropColumn($nombre);
                });
            }
        }
    }

    /**
     * Nombres de los indices que hoy tiene `production_batches`.
     *
     * @return array
     */
    protected function indices_existentes()
    {
        $nombres = [];

        foreach (\Illuminate\Support\Facades\DB::select('SHOW INDEX FROM production_batches') as $fila) {
            $nombres[] = $fila->Key_name;
        }

        return $nombres;
    }
}
