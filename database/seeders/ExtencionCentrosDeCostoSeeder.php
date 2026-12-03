<?php

namespace Database\Seeders;

use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra la extension "Centros de costo" (slug `centros_de_costo`) en el catalogo `extencion_empresas`
 * (mision centros-de-costo, d1).
 *
 * Crea la fila del catalogo, NO la asignacion: queda apagada y se prende desde el admin, cliente por cliente.
 * Para bases existentes: `php artisan db:seed --class=ExtencionCentrosDeCostoSeeder`. Idempotente.
 */
class ExtencionCentrosDeCostoSeeder extends Seeder
{
    /** Slug que usan el middleware y la SPA. */
    const SLUG = 'centros_de_costo';

    /** Descripcion que ve el administrador en el configurador de extensiones. */
    const DESCRIPCION = 'Repartí un gasto o una compra entre uno o varios centros de costo (por ejemplo Helados y Polvos), por porcentaje o por importe, y mirá cuánto cuesta cada sector en el informe de imputaciones. Con Contabilidad, además, cada asiento abre la línea por centro: el mayor y el estado de resultados se pueden filtrar por centro, el asiento manual lleva el centro por renglón y aparece el informe de resultados por centro. Sin Contabilidad funciona igual con el informe operativo. Apagada no cambia nada.';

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
        $extension->name = 'Centros de costo';
        $extension->modulo = 'Contabilidad';
        $extension->description = self::DESCRIPCION;
        $extension->save();
    }
}
