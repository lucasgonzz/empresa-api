<?php

namespace Database\Seeders;

use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra la extension "Remitos y entregas" (slug `remitos_entregas`) en el catalogo
 * `extencion_empresas` (mision remitos-entregas, sub-bloque a3a).
 *
 * Es EL interruptor del modulo: sin ella los endpoints `delivery-notes*` responden 403, Vender no
 * ofrece "Entregar por remitos" y el menu no muestra Remitos. El seeder crea la fila del catalogo,
 * NO la asignacion: la extension queda apagada para todos los comercios y se prende desde el admin,
 * cliente por cliente.
 *
 * Para bases de produccion que ya existen (nunca correr ExtencionSeeder, que hace `create` sin
 * chequear): `php artisan db:seed --class=ExtencionRemitosEntregasSeeder`. Idempotente.
 */
class ExtencionRemitosEntregasSeeder extends Seeder
{
    /** Slug que usan el middleware, las guardas de venta y la SPA. */
    const SLUG = 'remitos_entregas';

    /** Descripcion que ve el administrador en el configurador de extensiones. */
    const DESCRIPCION = 'Encendida, en Vender aparece la opción "Entregar por remitos" junto a "Descontar stock": la venta queda como un pedido y el stock baja recién con cada remito, por lo que de verdad se entrega (entrega parcial). Cada remito tiene número propio, muestra pedido, entregado y pendiente de cada artículo, se imprime con o sin precios y se puede anular (la mercadería vuelve al stock y, si el artículo usa lotes, al mismo lote). Si el artículo usa lotes, el remito propone el lote que vence primero y se puede cambiar, así la trazabilidad del lote llega hasta el cliente. Aparece la pantalla Remitos (emitidos y pendientes de remitir) y el remito de muestra, que descuenta stock sin venta, sin deuda y sin factura (con el permiso "Emitir remitos de muestra"; con Contabilidad va a la cuenta Muestras sin cargo). Es un remito interno numerado, no el remito electrónico de ARCA. Apagada no aparece nada de eso y ninguna operación hace una consulta de más.';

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
        $extension->name = 'Remitos y entregas';
        $extension->modulo = 'Ventas y comprobantes';
        $extension->description = self::DESCRIPCION;
        $extension->save();
    }
}
