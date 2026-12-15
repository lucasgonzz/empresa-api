<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El registro local de lo que el asistente armó en la cuenta publicitaria de Meta (misión meta-campanas-agente,
 * 14/12/2026): campañas, conjuntos, anuncios, creativos, públicos y videos.
 *
 * Sirve para tres cosas: que el agente sólo edite y active lo que armó él (no lo que el dueño hizo a mano en Meta),
 * que la tarjeta de gasto compare contra lo que sabía al proponer, y que la vigilancia sepa qué anuncios activos
 * tiene que mirar y pueda dejar anotado por qué pausó uno.
 *
 * Importes en UNIDADES MENORES de la moneda de la cuenta (ARS: centavos), igual que Meta.
 *
 * Aditiva, sin claves foráneas, sin uniques largos y con guarda por tabla (correrla dos veces no rompe).
 */
class CreateMetaObjetosPublicitariosTable extends Migration
{
    /**
     * Crea la tabla si todavía no existe.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('meta_objetos_publicitarios')) {
            return;
        }

        Schema::create('meta_objetos_publicitarios', function (Blueprint $table) {
            $table->increments('id');

            /* El dueño del negocio (owner). */
            $table->unsignedBigInteger('owner_id');

            /* La cuenta publicitaria donde vive el objeto (`act_123`). */
            $table->string('cuenta_publicitaria_id', 40);

            /* campaign | adset | ad | creative | audience | video */
            $table->string('nivel', 20);

            /* El id del objeto en Meta (numérico, como texto). */
            $table->string('meta_id', 40);

            /* El id del objeto de arriba en Meta (conjunto de un anuncio, campaña de un conjunto). */
            $table->string('padre_meta_id', 40)->nullable();

            $table->string('nombre', 200);

            /* frio | remarketing | carrito (sólo conjuntos del embudo). */
            $table->string('etapa', 20)->nullable();

            /* El último estado que se conoce en Meta (PAUSED, ACTIVE...). */
            $table->string('estado_meta', 30)->default('PAUSED');

            /* Presupuesto diario del conjunto y tope de gasto de la campaña, en unidades menores. */
            $table->bigInteger('presupuesto_diario')->nullable();

            $table->bigInteger('spend_cap')->nullable();

            /* Datos sueltos (fecha de fin pedida, tamaño del público, motivo...). */
            $table->longText('datos')->nullable();

            /* El mensaje del asistente que lo armó. */
            $table->unsignedBigInteger('ai_message_id')->nullable();

            /* Si la vigilancia lo pausó sola: cuándo y por qué. */
            $table->timestamp('pausado_automaticamente_at')->nullable();

            $table->string('motivo_pausa', 255)->nullable();

            $table->timestamps();

            $table->index(['owner_id', 'nivel'], 'mop_owner_nivel_idx');
            $table->index('meta_id', 'mop_meta_id_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('meta_objetos_publicitarios');
    }
}
