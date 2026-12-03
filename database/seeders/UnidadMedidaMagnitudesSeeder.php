<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Completa la magnitud y el factor base de las unidades de medida existentes (mision
 * formulas-produccion-lotes, sub-bloque a2a), para bases de produccion anteriores a la mision.
 *
 * `unidad_medidas` es un catalogo global: este seeder NO crea ni borra filas, solo actualiza
 * `magnitude` y `base_factor` donde `magnitude` todavia es null, reconociendo cada unidad por su
 * nombre (sin distinguir mayusculas ni tildes) y sus alias comunes ("Kg", "Lts", "Mt"...). Una
 * unidad que no se reconoce (Rollo, Par) queda sin magnitud y solo admite "igual que el insumo"
 * en las formulas. Idempotente: no pisa lo que ya tenga magnitud.
 *
 * Correr con: `php artisan db:seed --class=UnidadMedidaMagnitudesSeeder`.
 */
class UnidadMedidaMagnitudesSeeder extends Seeder
{
    /**
     * Magnitud y factor por nombre normalizado (minusculas, sin tildes, sin puntos ni espacios).
     * Factor = cuantas unidades base (g, ml, cm, unidad) vale una unidad.
     *
     * @return array nombre_normalizado => [magnitud, factor]
     */
    public static function tabla()
    {
        return [
            'kilo'       => ['mass', 1000],
            'kg'         => ['mass', 1000],
            'kgs'        => ['mass', 1000],
            'kilogramo'  => ['mass', 1000],
            'kilogramos' => ['mass', 1000],
            'kilos'      => ['mass', 1000],
            'gramo'      => ['mass', 1],
            'gramos'     => ['mass', 1],
            'gr'         => ['mass', 1],
            'grs'        => ['mass', 1],
            'g'          => ['mass', 1],
            'litro'      => ['volume', 1000],
            'litros'     => ['volume', 1000],
            'lt'         => ['volume', 1000],
            'lts'        => ['volume', 1000],
            'l'          => ['volume', 1000],
            'mililitro'  => ['volume', 1],
            'mililitros' => ['volume', 1],
            'ml'         => ['volume', 1],
            'centimetro' => ['length', 1],
            'centimetros' => ['length', 1],
            'cm'         => ['length', 1],
            'metro'      => ['length', 100],
            'metros'     => ['length', 100],
            'mt'         => ['length', 100],
            'mts'        => ['length', 100],
            'm'          => ['length', 100],
            'unidad'     => ['unit', 1],
            'unidades'   => ['unit', 1],
            'un'         => ['unit', 1],
            'u'          => ['unit', 1],
        ];
    }

    /**
     * Normaliza un nombre de unidad para buscarlo en la tabla.
     *
     * @param string $nombre
     * @return string
     */
    public static function normalizar($nombre)
    {
        $nombre = mb_strtolower(trim((string) $nombre), 'UTF-8');

        $nombre = strtr($nombre, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);

        return str_replace(['.', ' '], '', $nombre);
    }

    /**
     * Recorre las unidades sin magnitud y completa las que reconoce.
     *
     * @return void
     */
    public function run()
    {
        $tabla = self::tabla();

        DB::table('unidad_medidas')->whereNull('magnitude')->orderBy('id')->get()->each(function ($unidad) use ($tabla) {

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
