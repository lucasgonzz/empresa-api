<?php

namespace Database\Seeders;

use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra la extension "Acceso a datos para tableros" (slug `api_datos`) en el catalogo `extencion_empresas`
 * (mision api-datos-tableros, f2).
 *
 * Crea la fila del catalogo, NO la asignacion: queda apagada para todos los comercios y se prende desde el admin,
 * cliente por cliente. Para bases existentes: `php artisan db:seed --class=ExtencionApiDatosSeeder`. Idempotente.
 */
class ExtencionApiDatosSeeder extends Seeder
{
    /** Slug que usan el middleware, las rutas y la SPA. */
    const SLUG = 'api_datos';

    /** Descripcion que ve el administrador en el configurador de extensiones. */
    const DESCRIPCION = 'Permite conectar Power BI, Excel o Looker Studio a los datos del comercio con claves de acceso de solo lectura: ventas por día, artículo y cliente, compras, stock, lotes con vencimientos, cuentas corrientes, saldos, caja, asientos contables (con la extensión de contabilidad) y producción. El dueño genera las claves desde "Tableros externos", elige qué datos comparte con cada una y las revoca cuando quiere (dejan de funcionar al instante). Apagada, no cambia nada del sistema.';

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
        $extension->name = 'Acceso a datos para tableros';
        $extension->modulo = 'Tienda e integraciones';
        $extension->description = self::DESCRIPCION;
        $extension->save();
    }
}
