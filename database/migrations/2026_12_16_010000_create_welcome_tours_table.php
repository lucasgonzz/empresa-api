<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateWelcomeToursTable extends Migration
{
    /** Solo el alta de una instalación nueva crea una fila. Migrar no inscribe a clientes existentes. */
    public function up()
    {
        if (!Schema::hasTable('welcome_tours')) {
            Schema::create('welcome_tours', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('owner_id')->unique();
                $table->string('primer_recorrido_url', 500)->nullable();
                $table->json('primer_recorrido_progreso')->nullable();
                $table->timestamps();
            });
        }
    }

    /** La bienvenida de pruebas sigue en su tabla original. */
    public function down()
    {
        Schema::dropIfExists('welcome_tours');
    }
}
