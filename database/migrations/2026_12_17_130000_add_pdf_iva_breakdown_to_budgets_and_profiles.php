<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddPdfIvaBreakdownToBudgetsAndProfiles extends Migration
{
    /**
     * Agrega la evidencia opcional del presupuesto y el ajuste de presentación del diseño.
     * @return void
     */
    public function up()
    {
        // Los dos ALTER no son transaccionales en MariaDB. Un reintento continúa el que falte.
        if (! Schema::hasColumn('budgets', 'pdf_iva_snapshot')) {
            Schema::table('budgets', function (Blueprint $table) {
                $table->json('pdf_iva_snapshot')->nullable();
            });
        }
        if (! Schema::hasColumn('pdf_column_profiles', 'show_budget_iva_breakdown')) {
            Schema::table('pdf_column_profiles', function (Blueprint $table) {
                $table->boolean('show_budget_iva_breakdown')->default(false);
            });
        }
    }

    /**
     * Quita los datos que sólo usa la presentación opcional del presupuesto.
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('pdf_column_profiles', 'show_budget_iva_breakdown')) {
            Schema::table('pdf_column_profiles', function (Blueprint $table) {
                $table->dropColumn('show_budget_iva_breakdown');
            });
        }
        if (Schema::hasColumn('budgets', 'pdf_iva_snapshot')) {
            Schema::table('budgets', function (Blueprint $table) {
                $table->dropColumn('pdf_iva_snapshot');
            });
        }
    }
}
