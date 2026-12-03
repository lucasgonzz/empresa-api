<?php

namespace Database\Seeders;

use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra la extension "Lotes y vencimientos" (slug `lotes_vencimientos`) en el catalogo
 * `extencion_empresas` (mision lotes-formulas-remitos, sub-bloque a1).
 *
 * Es EL interruptor del modulo: sin ella los endpoints `article-lots*` responden 403 y ningun
 * articulo puede prender `usa_lotes`. El seeder crea la fila del catalogo, NO la asignacion: la
 * extension queda apagada para todos los comercios y se prende desde el admin, cliente por
 * cliente.
 *
 * Para bases de produccion que ya existen (nunca correr ExtencionSeeder, que hace `create` sin
 * chequear): `php artisan db:seed --class=ExtencionLotesVencimientosSeeder`. Idempotente.
 */
class ExtencionLotesVencimientosSeeder extends Seeder
{
    /** Slug que usan el middleware, el motor y la SPA. */
    const SLUG = 'lotes_vencimientos';

    /** Descripcion que ve el administrador en el configurador de extensiones. */
    const DESCRIPCION = 'Encendida, los articulos pueden controlar lotes y vencimientos: cada compra puede traer su lote y su fecha de vencimiento, las ventas y las salidas descuentan primero del lote que vence antes (FEFO), aparece la pantalla Lotes y vencimientos (vencidos, por vencer en 7 y 30 dias, baja de lote y trazabilidad del proveedor al cliente) y el ajuste manual de stock permite elegir el lote. Cada articulo se prende por separado desde esa pantalla. Apagada no aparece nada de eso y el stock se mueve como siempre, sin ninguna consulta extra.';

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
        $extension->name = 'Lotes y vencimientos';
        $extension->modulo = 'Produccion y depositos';
        $extension->description = self::DESCRIPCION;
        $extension->save();
    }
}
