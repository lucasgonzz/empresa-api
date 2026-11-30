<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bloqueo administrativo del sistema y marcas de cobro de la mensualidad (misión
 * cobranza-sincronia-y-bloqueo, 30/11/2026).
 *
 * Columnas en `users` de la fila del DUEÑO (como `payment_expired_at` y los precios de la mensualidad):
 *  - `sistema_bloqueado` / `sistema_bloqueado_at`: el admin bloquea el sistema del cliente por falta de pago u
 *    otro motivo; ningún usuario del comercio puede ingresar y las sesiones abiertas se cortan.
 *  - `mensualidad_tiene_ecommerce`, `mensualidad_tiene_mercado_libre`, `mensualidad_tiene_tienda_nube`:
 *    decisión del admin sobre qué módulos se cobran. NULL = "el admin todavía no decidió": se cobra por el
 *    conteo vivo, como hasta hoy (compatibilidad hacia atrás).
 *
 * Aditiva, sin claves foráneas, con defaults y con guard por columna (correrla dos veces no rompe).
 */
class AddSistemaBloqueadoYMarcasDeCobroToUsersTable extends Migration
{
    /**
     * Agrega las columnas que todavía no existen.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'sistema_bloqueado')) {
                // Bloqueo administrativo: false = el sistema funciona normal.
                $table->boolean('sistema_bloqueado')->default(false);
            }

            if (!Schema::hasColumn('users', 'sistema_bloqueado_at')) {
                // Cuándo se bloqueó por última vez; NULL al desbloquear.
                $table->timestamp('sistema_bloqueado_at')->nullable();
            }

            if (!Schema::hasColumn('users', 'mensualidad_tiene_ecommerce')) {
                // NULL = sin decisión del admin (cobra por conteo vivo); true/false = decisión explícita.
                $table->boolean('mensualidad_tiene_ecommerce')->nullable();
            }

            if (!Schema::hasColumn('users', 'mensualidad_tiene_mercado_libre')) {
                $table->boolean('mensualidad_tiene_mercado_libre')->nullable();
            }

            if (!Schema::hasColumn('users', 'mensualidad_tiene_tienda_nube')) {
                $table->boolean('mensualidad_tiene_tienda_nube')->nullable();
            }
        });
    }

    /**
     * Quita las columnas agregadas.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['sistema_bloqueado', 'sistema_bloqueado_at', 'mensualidad_tiene_ecommerce', 'mensualidad_tiene_mercado_libre', 'mensualidad_tiene_tienda_nube'] as $columna) {
                if (Schema::hasColumn('users', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }
}
