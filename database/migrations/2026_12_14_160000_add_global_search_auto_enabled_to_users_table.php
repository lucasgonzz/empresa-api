<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddGlobalSearchAutoEnabledToUsersTable extends Migration
{
    /** Agrega la preferencia apagada para comercios existentes y nuevos. */
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'global_search_auto_enabled')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('global_search_auto_enabled')->default(false);
            });
        }
    }

    /** Quita la preferencia si la migración se revierte. */
    public function down(): void
    {
        if (Schema::hasColumn('users', 'global_search_auto_enabled')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('global_search_auto_enabled');
            });
        }
    }
}
