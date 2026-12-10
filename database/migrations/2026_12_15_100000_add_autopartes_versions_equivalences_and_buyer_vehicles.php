<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Autopartes: versiones de vehículo, códigos de referencia (equivalencias) y vehículos de los compradores.
 *
 * Cada paso tiene su guarda (hasTable / hasColumn / índice existente) para que la migración sea reanudable
 * si MySQL confirmó sólo una parte (DDL no es transaccional). Sin foreign keys, con defaults.
 *
 * `vehicle_version_id` es NOT NULL DEFAULT 0 (0 = sirve para todas las versiones): con NULL el UNIQUE no
 * protege las filas duplicadas "todas las versiones".
 */
class AddAutopartesVersionsEquivalencesAndBuyerVehicles extends Migration
{
    /**
     * Indica si un índice existe en una tabla.
     *
     * @param string $table
     * @param string $index
     * @return bool
     */
    private function index_exists(string $table, string $index): bool
    {
        return count(DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$index])) > 0;
    }

    /**
     * Aplica el esquema nuevo de forma idempotente.
     *
     * @return void
     */
    public function up(): void
    {
        if (!Schema::hasTable('vehicle_versions')) {
            Schema::create('vehicle_versions', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('vehicle_model_id');
                $table->string('name', 80);
                $table->string('normalized_name', 80)->collation('utf8mb4_bin');
                $table->timestamps();
                $table->unique(['user_id', 'vehicle_model_id', 'normalized_name'], 'vv_model_name_uq');
            });
        }

        if (!Schema::hasColumn('article_vehicle_compatibilities', 'vehicle_version_id')) {
            Schema::table('article_vehicle_compatibilities', function (Blueprint $table) {
                $table->unsignedBigInteger('vehicle_version_id')->default(0)->after('vehicle_model_id');
            });
        }
        // Primero se crea el único nuevo y recién después se borra el viejo (nunca queda sin protección).
        if (!$this->index_exists('article_vehicle_compatibilities', 'avc_article_ver_range_uq')) {
            Schema::table('article_vehicle_compatibilities', function (Blueprint $table) {
                $table->unique(
                    ['user_id', 'article_id', 'vehicle_model_id', 'vehicle_version_id', 'year_from', 'year_to'],
                    'avc_article_ver_range_uq'
                );
            });
        }
        if ($this->index_exists('article_vehicle_compatibilities', 'avc_article_range_uq')) {
            Schema::table('article_vehicle_compatibilities', function (Blueprint $table) {
                $table->dropUnique('avc_article_range_uq');
            });
        }
        if (!$this->index_exists('article_vehicle_compatibilities', 'avc_version_idx')) {
            Schema::table('article_vehicle_compatibilities', function (Blueprint $table) {
                $table->index(['user_id', 'vehicle_version_id'], 'avc_version_idx');
            });
        }

        if (!Schema::hasTable('article_reference_codes')) {
            Schema::create('article_reference_codes', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('article_id');
                $table->string('code', 80);
                $table->string('normalized_code', 80)->collation('utf8mb4_bin');
                $table->string('source', 10)->default('manual');
                $table->timestamps();
                $table->unique(['user_id', 'article_id', 'normalized_code'], 'arc_article_code_uq');
                $table->index(['user_id', 'normalized_code'], 'arc_owner_code_idx');
            });
        }

        if (!Schema::hasTable('buyer_vehicles')) {
            Schema::create('buyer_vehicles', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('buyer_id');
                $table->unsignedBigInteger('vehicle_brand_id')->nullable();
                $table->unsignedBigInteger('vehicle_model_id')->nullable();
                $table->unsignedBigInteger('vehicle_version_id')->nullable();
                $table->string('brand_text', 80);
                $table->string('model_text', 80);
                $table->string('version_text', 80)->nullable();
                $table->unsignedSmallInteger('year')->nullable();
                $table->string('plate', 12)->nullable();
                $table->string('alias', 60)->nullable();
                $table->boolean('is_default')->default(false);
                $table->timestamps();
                $table->index(['user_id', 'buyer_id'], 'bv_owner_buyer_idx');
                $table->index(['user_id', 'vehicle_model_id'], 'bv_owner_model_idx');
            });
        }

        if (!Schema::hasColumn('users', 'equivalences_share_vehicles')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('equivalences_share_vehicles')->default(true);
            });
        }

        if (!Schema::hasColumn('vehicle_compatibility_imports', 'kind')) {
            Schema::table('vehicle_compatibility_imports', function (Blueprint $table) {
                $table->string('kind', 20)->default('compatibilities');
            });
        }
        if (!Schema::hasColumn('vehicle_compatibility_imports', 'mode')) {
            Schema::table('vehicle_compatibility_imports', function (Blueprint $table) {
                $table->string('mode', 10)->default('add');
            });
        }
    }

    /**
     * Revierte el esquema. Sólo es válido si no se cargaron versiones: recrear el único viejo
     * (sin versión) falla si hay filas que sólo difieren en `vehicle_version_id`.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('buyer_vehicles');
        Schema::dropIfExists('article_reference_codes');
        Schema::dropIfExists('vehicle_versions');

        if (Schema::hasColumn('users', 'equivalences_share_vehicles')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('equivalences_share_vehicles');
            });
        }
        foreach (['kind', 'mode'] as $column) {
            if (Schema::hasColumn('vehicle_compatibility_imports', $column)) {
                Schema::table('vehicle_compatibility_imports', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }

        if (!$this->index_exists('article_vehicle_compatibilities', 'avc_article_range_uq')) {
            Schema::table('article_vehicle_compatibilities', function (Blueprint $table) {
                $table->unique(['user_id', 'article_id', 'vehicle_model_id', 'year_from', 'year_to'], 'avc_article_range_uq');
            });
        }
        if ($this->index_exists('article_vehicle_compatibilities', 'avc_version_idx')) {
            Schema::table('article_vehicle_compatibilities', function (Blueprint $table) {
                $table->dropIndex('avc_version_idx');
            });
        }
        if ($this->index_exists('article_vehicle_compatibilities', 'avc_article_ver_range_uq')) {
            Schema::table('article_vehicle_compatibilities', function (Blueprint $table) {
                $table->dropUnique('avc_article_ver_range_uq');
            });
        }
        if (Schema::hasColumn('article_vehicle_compatibilities', 'vehicle_version_id')) {
            Schema::table('article_vehicle_compatibilities', function (Blueprint $table) {
                $table->dropColumn('vehicle_version_id');
            });
        }
    }
}
