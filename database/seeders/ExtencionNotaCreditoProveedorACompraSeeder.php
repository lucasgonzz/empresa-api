<?php

namespace Database\Seeders;

use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra la extensión "Nota de crédito de proveedor a la compra elegida" (slug `nota_credito_proveedor_a_compra`) en el
 * catálogo `extencion_empresas` (misión soporte-t250-m82, ticket 250).
 *
 * Crea la fila del catálogo, NO la asignación: queda APAGADA para todos los comercios y se prende por cliente desde el
 * configurador de extensiones. Para bases existentes (producción):
 * `php artisan db:seed --class=ExtencionNotaCreditoProveedorACompraSeeder --force`. Idempotente. No itera usuarios: sólo crea
 * la fila. El seeder general es `ExtencionSeeder` (bases nuevas) y la descripción del padrón vive en
 * `ExtencionEmpresaDescriptionSeeder`.
 */
class ExtencionNotaCreditoProveedorACompraSeeder extends Seeder
{
    /** Slug que lee `CurrentAcountController::notaCredito()` (vía `NotaCreditoDestinoHelper`) y la SPA. */
    const SLUG = 'nota_credito_proveedor_a_compra';

    /** Nombre que ve el administrador en el configurador de extensiones. */
    const NOMBRE = 'Nota de crédito de proveedor a la compra elegida';

    /** Módulo del configurador donde se agrupa. */
    const MODULO = 'Compras y proveedores';

    /** Descripción que ve el administrador en el configurador de extensiones. */
    const DESCRIPCION = 'Permite aplicar una nota de crédito de proveedor, cargada por importe, a la compra que se eligió en la cuenta corriente del proveedor. Con la opción prendida, al marcar una compra pendiente y tocar "Nota de crédito", el sistema muestra a qué compra se aplica, la salda hasta su saldo pendiente y lo que sobra va a las demás deudas, de la más vieja a la más nueva (si no queda deuda, queda a favor). Si la selección no sirve (dos compras, un pago, una compra ya saldada) lo explica y no aplica la nota a otro destino en silencio. Sin compra marcada, o con la opción apagada, la nota se aplica a la deuda más vieja como siempre. No cambia las devoluciones de mercadería, el stock, el Libro IVA, los pagos ni las notas de crédito de clientes.';

    /**
     * Crea la fila si falta; si ya existe la deja como está.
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
        $extension->name = self::NOMBRE;
        $extension->modulo = self::MODULO;
        $extension->description = self::DESCRIPCION;
        $extension->save();
    }
}
