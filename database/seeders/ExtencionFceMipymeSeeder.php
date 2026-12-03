<?php

namespace Database\Seeders;

use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra la extension "Facturas de crédito MiPyME" (slug `fce_mipyme`) en el catalogo `extencion_empresas`
 * (mision fce-mipyme).
 *
 * Es EL interruptor del modulo: sin ella los endpoints `fce-trackings*` responden 403 y el menu no muestra
 * "Facturas de crédito". El seeder crea la fila del catalogo, NO la asignacion: queda apagada para todos los
 * comercios y se prende desde el admin, cliente por cliente.
 *
 * Para bases de produccion que ya existen: `php artisan db:seed --class=ExtencionFceMipymeSeeder`. Idempotente.
 */
class ExtencionFceMipymeSeeder extends Seeder
{
    /** Slug que usan el middleware, las rutas y la SPA. */
    const SLUG = 'fce_mipyme';

    /** Descripcion que ve el administrador en el configurador de extensiones. */
    const DESCRIPCION = 'Encendida, aparece la pantalla Facturas de crédito: cada Factura de Crédito Electrónica MiPyME autorizada (201, 206 y 211) con su vencimiento de pago y su plazo de aceptación de 30 días. El sistema calcula solo la aceptación tácita, si está vencida, cuánto se cobró (desde la cuenta corriente del cliente) y si se anuló con una nota de crédito; el usuario anota con un clic si el comprador la aceptó, la rechazó o si pasó a un agente de depósito colectivo, y queda el historial. Avisa las que vencen en 7 días, las vencidas sin cobrar, las que están por cumplir el plazo de aceptación y las rechazadas sin nota de crédito. No consulta ARCA ni mueve plata ni asientos: el cobro se carga en la cuenta corriente como siempre. Apagada no aparece nada de eso y la emisión de facturas no cambia.';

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
        $extension->name = 'Facturas de crédito MiPyME';
        $extension->modulo = 'Ventas y comprobantes';
        $extension->description = self::DESCRIPCION;
        $extension->save();
    }
}
