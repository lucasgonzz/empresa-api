<?php

namespace Database\Seeders;

use App\Http\Controllers\Helpers\UnidadMedidaHelper;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Completa la magnitud y el factor base de las unidades de medida existentes (mision
 * formulas-produccion-lotes, sub-bloque a2a), para bases de produccion anteriores a la mision.
 *
 * Este seeder NO crea ni borra filas, solo actualiza `magnitude` y `base_factor` de las unidades
 * del sistema (`user_id` null) donde `magnitude` todavia es null, reconociendo cada una por su
 * nombre (sin distinguir mayusculas ni tildes) y sus alias comunes ("Kg", "Lts", "Mt"...). Una
 * unidad que no se reconoce (Rollo) queda sin magnitud y solo admite "igual que el insumo" en las
 * formulas. Idempotente: no pisa lo que ya tenga magnitud. Las propias de un comercio no se tocan:
 * su familia la eligio el dueño en el ABM.
 *
 * Correr con: `php artisan db:seed --class=UnidadMedidaMagnitudesSeeder`.
 */
class UnidadMedidaMagnitudesSeeder extends Seeder
{
    /**
     * Magnitud y factor por nombre normalizado (minusculas, sin tildes, sin puntos ni espacios),
     * armados desde el catalogo de UnidadMedidaHelper. Factor = cuantas unidades base (g, ml, cm,
     * unidad) vale una unidad. Las que no tienen magnitud (Rollo) no figuran.
     *
     * @return array nombre_normalizado => [magnitud, factor]
     */
    public static function tabla()
    {
        $tabla = [];

        foreach (UnidadMedidaHelper::CATALOGO as $definicion) {
            if (is_null($definicion['magnitude'])) {
                continue;
            }

            foreach ($definicion['alias'] as $alias) {
                $tabla[$alias] = [$definicion['magnitude'], $definicion['base_factor']];
            }
        }

        return $tabla;
    }

    /**
     * Normaliza un nombre de unidad para buscarlo en la tabla.
     *
     * @param string $nombre
     * @return string
     */
    public static function normalizar($nombre)
    {
        return UnidadMedidaHelper::normalizar($nombre);
    }

    /**
     * Recorre las unidades sin magnitud y completa las que reconoce.
     *
     * @return void
     */
    public function run()
    {
        $tabla = self::tabla();

        DB::table('unidad_medidas')->whereNull('user_id')->whereNull('magnitude')->orderBy('id')->get()->each(function ($unidad) use ($tabla) {

            $clave = self::normalizar($unidad->name);

            if (!isset($tabla[$clave])) {
                return;
            }

            DB::table('unidad_medidas')->where('id', $unidad->id)->update([
                'magnitude'   => $tabla[$clave][0],
                'base_factor' => $tabla[$clave][1],
            ]);
        });
    }
}
