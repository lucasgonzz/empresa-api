<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión recap-anual-link: tabla donde el admin deja, por dueño y año, el link del recap anual y si el
 * dueño ya lo vio. La llena `PUT api/admin-sync/recap-anual` y la lee el login para mostrar el ítem de la
 * barra. Sin claves foráneas; idempotente (migrar dos veces o con la tabla ya creada no rompe).
 */
class CreateAnnualRecapsTable extends Migration
{
    /**
     * Crea `annual_recaps` si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('annual_recaps')) {
            return;
        }

        Schema::create('annual_recaps', function (Blueprint $table) {
            $table->id();
            // Dueño del comercio (users.id con owner_id null). Sin FK.
            $table->unsignedBigInteger('owner_id');
            // Año que resume el recap.
            $table->unsignedSmallInteger('year');
            // Link público del recap; null = dado de baja en el admin.
            $table->string('url', 255)->nullable();
            // Cuándo lo vio el dueño (zona de la aplicación); null = todavía no.
            $table->timestamp('viewed_at')->nullable();
            // Versión del estado que mandó el admin: una más vieja no pisa a una más nueva.
            $table->unsignedInteger('state_version')->default(0);
            $table->timestamps();

            $table->unique(['owner_id', 'year'], 'ar_owner_year_uq');
        });
    }

    /**
     * Quita la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('annual_recaps');
    }
}
