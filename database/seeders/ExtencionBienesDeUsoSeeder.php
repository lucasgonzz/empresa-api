<?php

namespace Database\Seeders;

use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra la extension "Bienes de uso y amortizaciones" (slug `bienes_de_uso`) en el catalogo
 * `extencion_empresas` (mision bienes-de-uso, d2).
 *
 * Crea la fila del catalogo, NO la asignacion: queda apagada para todos los comercios y se prende desde
 * el admin, cliente por cliente. Para bases existentes:
 * `php artisan db:seed --class=ExtencionBienesDeUsoSeeder`. Idempotente.
 */
class ExtencionBienesDeUsoSeeder extends Seeder
{
    /** Slug que usan el middleware y la SPA. */
    const SLUG = 'bienes_de_uso';

    /** Descripcion que ve el administrador en el configurador de extensiones. */
    const DESCRIPCION = 'Carga de bienes de uso (máquinas, freezers, rodados) con fecha de alta, valor de origen, vida útil, valor residual y rubro. Cada mes calcula la amortización lineal (por comando o con el botón "Amortizar hasta..."), muestra el valor residual contable a la fecha que elijas y permite dar de baja o vender el bien viendo si hubo ganancia o pérdida. Si el comercio usa Contabilidad, genera solo los asientos de amortización y de la baja, y el cierre de ejercicio exige tener las amortizaciones al día. Apagada no cambia nada del sistema.';

    /**
     * Crea la fila si falta; si ya existe la deja como esta.
     *
     * @return void
     */
    public function run()
    {
        if (ExtencionEmpresa::where('slug', self::SLUG)->exists()) {
            return;
        }

        $extension = new ExtencionEmpresa();
        $extension->slug = self::SLUG;
        $extension->name = 'Bienes de uso y amortizaciones';
        $extension->modulo = 'Contabilidad';
        $extension->description = self::DESCRIPCION;
        $extension->save();
    }
}
