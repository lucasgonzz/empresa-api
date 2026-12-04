<?php

namespace Database\Seeders;

use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra la extension "Unidades de negocio (multiempresa)" (slug `multiempresa`) en el catalogo `extencion_empresas`
 * (mision unidades-de-negocio, c1).
 *
 * Crea la fila del catalogo, NO la asignacion: queda apagada para todos los comercios y se prende desde el admin, cliente
 * por cliente. Para bases existentes: `php artisan db:seed --class=ExtencionMultiempresaSeeder`. Idempotente. No itera
 * usuarios: solo crea la fila.
 */
class ExtencionMultiempresaSeeder extends Seeder
{
    /** Slug que usan el middleware y la SPA. */
    const SLUG = 'multiempresa';

    /** Descripcion que ve el administrador en el configurador de extensiones. */
    const DESCRIPCION = 'Permite manejar varias unidades de negocio (por ejemplo fábrica y local) dentro de un mismo comercio, con un solo ingreso. Cada unidad agrupa sus sucursales, cajas y puntos de venta; en Vender cada empleado ve solo lo de su unidad. Un tablero central muestra las ventas brutas del período y los saldos de cajas por unidad; el total del negocio descuenta las notas de crédito y da las "Ventas netas" de Reportes, junto con la deuda de clientes. Los clientes y los productos se comparten entre las unidades. Apagada no cambia nada del sistema.';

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
        $extension->name = 'Unidades de negocio (multiempresa)';
        $extension->modulo = 'General';
        $extension->description = self::DESCRIPCION;
        $extension->save();
    }
}
