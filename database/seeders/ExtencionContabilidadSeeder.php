<?php

namespace Database\Seeders;

use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra la extension "Contabilidad" (slug `contabilidad`) en el catalogo `extencion_empresas`
 * (mision contabilidad-nucleo, bloque b1).
 *
 * Es EL interruptor de la contabilidad por partida doble: sin ella los endpoints
 * `contabilidad/*` responden 403, los observers de ventas, compras, cobros y caja no dejan nada en
 * la bandeja de eventos y el programador de tareas no agenda ningun comando contable. El seeder crea
 * la fila del catalogo, NO la asignacion: la extension queda apagada para todos los comercios y se
 * prende desde el admin, cliente por cliente. El plan de cuentas NO se siembra aca: se siembra al
 * activar la extension de cada comercio.
 *
 * Para bases de produccion que ya existen (nunca correr ExtencionSeeder, que hace `create` sin
 * chequear): `php artisan db:seed --class=ExtencionContabilidadSeeder`. Idempotente.
 */
class ExtencionContabilidadSeeder extends Seeder
{
    /** Slug que usan el middleware, los observers, el gate y la SPA. */
    const SLUG = 'contabilidad';

    /** Descripcion que ve el administrador en el configurador de extensiones. */
    const DESCRIPCION = 'Encendida, el comercio lleva contabilidad por partida doble: se arma un plan de cuentas editable y, sin tocar como se vende, se compra, se cobra o se paga, cada venta, factura, compra, cobro, pago, cheque, gasto y movimiento de caja genera solo su asiento (incluido el costo de lo vendido, con el costo del lote si se usan lotes). Aparece la pantalla Contabilidad con libro diario, mayor, sumas y saldos, plan de cuentas, asientos manuales y cierre de periodo. Si se edita o anula un comprobante, el asiento viejo se revierte y se genera el nuevo; los periodos cerrados no se mueven. Apagada no aparece nada de eso y vender, comprar, cobrar y la caja funcionan igual, sin ninguna consulta ni escritura extra.';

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
        $extension->name = 'Contabilidad';
        $extension->modulo = 'Contabilidad';
        $extension->description = self::DESCRIPCION;
        $extension->save();
    }
}
