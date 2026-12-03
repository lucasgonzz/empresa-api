<?php

namespace Database\Seeders;

use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra la extension "Importaciones" (slug `importaciones`) en el catalogo `extencion_empresas` (mision
 * importaciones-despachos, d3).
 *
 * Crea la fila del catalogo, NO la asignacion: queda apagada para todos los comercios y se prende desde el admin,
 * cliente por cliente. Para bases existentes: `php artisan db:seed --class=ExtencionImportacionesSeeder`. Idempotente.
 */
class ExtencionImportacionesSeeder extends Seeder
{
    /** Slug que usan el middleware y la SPA. */
    const SLUG = 'importaciones';

    /** Descripcion que ve el administrador en el configurador de extensiones. */
    const DESCRIPCION = 'Despachos de importacion con costo puesto: se carga el despacho con el proveedor del exterior, la moneda, el tipo de cambio y los gastos (flete, seguro, derechos, tasa de estadistica, despachante). El sistema reparte los gastos por valor o por peso, deja el costo real puesto en cada insumo y en su lote, y la deuda con el proveedor queda en su cuenta corriente en dolares. El IVA y las percepciones de aduana quedan como credito fiscal (en una cuenta que no recupera IVA, el IVA suma al costo). El stock entra al liquidar el despacho y se puede deshacer. Si el comercio usa Contabilidad, asienta solo la mercaderia en transito y su liquidacion. Apagada no cambia nada del sistema.';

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
        $extension->name = 'Importaciones';
        $extension->modulo = 'Compras y proveedores';
        $extension->description = self::DESCRIPCION;
        $extension->save();
    }
}
