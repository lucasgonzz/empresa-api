<?php

namespace Database\Seeders;

use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra la extension "Aviso de precio en compras" (slug `aviso_precio_compras`) en el catalogo
 * `extencion_empresas` (mision aviso-precio-compras).
 *
 * Crea la fila del catalogo, NO la asignacion: queda apagada para todos los comercios y se prende desde
 * el admin, cliente por cliente. Para bases existentes:
 * `php artisan db:seed --class=ExtencionAvisoPrecioComprasSeeder`. Idempotente.
 */
class ExtencionAvisoPrecioComprasSeeder extends Seeder
{
    /** Slug que usan el middleware y la SPA. */
    const SLUG = 'aviso_precio_compras';

    /** Descripcion que ve el administrador en el configurador de extensiones. */
    const DESCRIPCION = 'Al cargar una compra, a mano o escaneando la factura del proveedor, cada artículo muestra su costo anterior, el nuevo y cuánto cambió en %, con el último costo que pagaste a ese proveedor. Si la variación supera el porcentaje que elijas en Configuración (10 % por defecto), el renglón se resalta y debajo de la tabla aparece un resumen. Además, con "Actualizar precios" prendido, aparece la columna "Actualizar costo": permite decidir artículo por artículo si el costo nuevo actualiza el artículo y su precio de venta, o si ese renglón queda como estaba. Si el artículo se usa en fórmulas de producción, avisa en cuáles. Apagada no cambia nada de las compras.';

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
        $extension->name = 'Aviso de precio en compras';
        $extension->modulo = 'Compras y proveedores';
        $extension->description = self::DESCRIPCION;
        $extension->save();
    }
}
