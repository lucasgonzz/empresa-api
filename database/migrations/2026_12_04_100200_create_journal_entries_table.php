<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad por partida doble (mision contabilidad-nucleo, b1): la cabecera de los asientos.
 *
 * `source_type` es el nombre de la tabla del documento que origino el asiento (`sales`,
 * `expenses`...) y `source_id` su id; los asientos manuales los dejan en null. `version` sube
 * cuando el documento se edita (el asiento viejo pasa a `reversed`, aparece su contraasiento
 * `reversal` y el nuevo `active`). `hash` es la huella del contenido esperado: si no cambia, no se
 * regenera. `fiscal_year_id` queda para b2 (ejercicios) y `business_unit_id` para el bloque c.
 *
 * Sin foreign keys (regla del proyecto).
 */
class CreateJournalEntriesTable extends Migration
{
    /**
     * Crea la tabla si no existe (idempotente).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('journal_entries')) {
            return;
        }

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            // Unidad de negocio (bloque c): siempre null en b1.
            $table->unsignedBigInteger('business_unit_id')->nullable();
            // Ejercicio (b2): siempre null en b1.
            $table->unsignedBigInteger('fiscal_year_id')->nullable();
            // Numero correlativo por dueño (por orden de generacion).
            $table->integer('num')->default(0);
            $table->date('date')->nullable();
            $table->string('description', 255)->default('');
            $table->string('source_type', 40)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->integer('version')->default(1);
            // active | reversed | reversal
            $table->string('status', 15)->default('active');
            $table->unsignedBigInteger('reverses_entry_id')->nullable();
            // sha256 del contenido esperado (por rol, no por cuenta).
            $table->string('hash', 64)->nullable();
            $table->tinyInteger('is_manual')->default(0);
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->timestamps();

            $table->index(['source_type', 'source_id'], 'je_source_idx');
            $table->index(['user_id', 'date'], 'je_user_date_idx');
            $table->index(['user_id', 'num'], 'je_user_num_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('journal_entries');
    }
}
