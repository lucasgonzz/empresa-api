<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateVehicleCompatibilityTables extends Migration
{
    /**
     * Establece el catálogo que comparte la tienda y el registro privado de importaciones.
     * Cada creación es reanudable si el motor confirmó sólo parte de la migración.
     */
    public function up(): void
    {
        if (!Schema::hasTable('vehicle_brands')) {
            Schema::create('vehicle_brands', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id');
                $table->string('name', 80);
                $table->string('normalized_name', 80)->collation('utf8mb4_bin');
                $table->timestamps();
                $table->unique(['user_id', 'normalized_name'], 'vb_owner_name_uq');
            });
        }

        if (!Schema::hasTable('vehicle_models')) {
            Schema::create('vehicle_models', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('vehicle_brand_id');
                $table->string('name', 80);
                $table->string('normalized_name', 80)->collation('utf8mb4_bin');
                $table->timestamps();
                $table->unique(['user_id', 'vehicle_brand_id', 'normalized_name'], 'vm_brand_name_uq');
            });
        }

        if (!Schema::hasTable('article_vehicle_compatibilities')) {
            Schema::create('article_vehicle_compatibilities', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('article_id');
                $table->unsignedBigInteger('vehicle_model_id');
                $table->unsignedSmallInteger('year_from');
                $table->unsignedSmallInteger('year_to');
                $table->string('observation', 255)->nullable();
                $table->timestamps();
                $table->unique(['user_id', 'article_id', 'vehicle_model_id', 'year_from', 'year_to'], 'avc_article_range_uq');
                $table->index(['user_id', 'vehicle_model_id', 'year_from', 'year_to'], 'avc_model_year_idx');
            });
        }

        if (!Schema::hasTable('vehicle_compatibility_imports')) {
            Schema::create('vehicle_compatibility_imports', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id')->index('vci_owner_idx');
                $table->unsignedBigInteger('auth_user_id');
                $table->string('file_path')->nullable();
                $table->string('status', 16)->default('queued');
                $table->unsignedInteger('processed')->default(0);
                $table->unsignedInteger('imported')->default(0);
                $table->longText('errors')->nullable();
                $table->timestamps();
            });
        }
    }

    /** Revierte las tablas en orden de dependencia. */
    public function down(): void
    {
        Schema::dropIfExists('vehicle_compatibility_imports');
        Schema::dropIfExists('article_vehicle_compatibilities');
        Schema::dropIfExists('vehicle_models');
        Schema::dropIfExists('vehicle_brands');
    }
}
