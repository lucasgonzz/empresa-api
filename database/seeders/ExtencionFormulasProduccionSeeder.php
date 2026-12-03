<?php

namespace Database\Seeders;

use App\Models\ExtencionEmpresa;
use Illuminate\Database\Seeder;

/**
 * Registra la extension "Fórmulas y producción" (slug `formulas_produccion`) en el catalogo
 * `extencion_empresas` (mision formulas-produccion-lotes, sub-bloque a2a).
 *
 * Es EL interruptor del modulo: sin ella los endpoints `formulas*` y `production-runs*` responden
 * 403 y el menu no aparece. El seeder crea la fila del catalogo, NO la asignacion: la extension
 * queda apagada para todos los comercios y se prende desde el admin, cliente por cliente.
 *
 * Para bases de produccion que ya existen (nunca correr ExtencionSeeder, que hace `create` sin
 * chequear): `php artisan db:seed --class=ExtencionFormulasProduccionSeeder`. Idempotente.
 */
class ExtencionFormulasProduccionSeeder extends Seeder
{
    /** Slug que usan el middleware, el motor y la SPA. */
    const SLUG = 'formulas_produccion';

    /** Descripcion que ve el administrador en el configurador de extensiones. */
    const DESCRIPCION = 'Encendida, aparece la pantalla Fórmulas y producción: se cargan fórmulas con insumos en gramos, mililitros u otras unidades (aunque se compren por kilo o litro), con rendimiento, merma y costos fijos, y el sistema calcula el costo del producto con el costo de compra de los insumos. Las órdenes de producción muestran antes de confirmar qué insumos y qué lotes se van a usar, descuentan las materias primas (primero los lotes que vencen antes, si el comercio usa lotes), dan de alta el producto terminado con su lote, vencimiento y costo real, se pueden anular y dejan la trazabilidad entre lotes de insumo y de producto. Apagada no aparece nada de eso y ninguna operación hace una consulta de más.';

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
        $extension->name = 'Fórmulas y producción';
        $extension->modulo = 'Produccion y depositos';
        $extension->description = self::DESCRIPCION;
        $extension->save();
    }
}
