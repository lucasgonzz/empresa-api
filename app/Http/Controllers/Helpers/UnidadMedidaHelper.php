<?php

namespace App\Http\Controllers\Helpers;

use App\Models\Article;
use App\Models\UnidadMedida;
use Illuminate\Support\Facades\DB;

/**
 * Unidades de medida por familia (mision unidades-medida-familias): la fuente unica de las familias,
 * del catalogo de unidades del sistema, de la equivalencia y de las validaciones del ABM.
 *
 * La familia es la columna `magnitude` (null = familia "Otras"). `base_factor` son las unidades base
 * de la familia (g, ml, cm, unidad) que vale una unidad; la equivalencia que ve el usuario es ese
 * factor medido en la unidad de referencia de la familia (Kilo, Litro, Metro, Unidad).
 *
 * PHP 7.4: sin match, str_contains, nullsafe, argumentos nombrados ni union types.
 */
class UnidadMedidaHelper
{
    /** Largo maximo del nombre de una unidad. */
    const LARGO_MAXIMO_DEL_NOMBRE = 60;

    /** El `base_factor` es decimal(18,6): desde este valor no entra en la columna. */
    const FACTOR_MAXIMO = 1000000000000;

    /**
     * Familias, en el orden en que se muestran. `factor` = base_factor de la unidad de referencia.
     *
     * @var array<string, array<string, mixed>>
     */
    const FAMILIAS = [
        'unit'   => ['nombre' => 'Unidades', 'referencia' => 'Unidad', 'en_plural' => 'unidades', 'cuantos' => 'cuántas', 'factor' => 1],
        'mass'   => ['nombre' => 'Peso', 'referencia' => 'Kilo', 'en_plural' => 'kilos', 'cuantos' => 'cuántos', 'factor' => 1000],
        'volume' => ['nombre' => 'Volumen', 'referencia' => 'Litro', 'en_plural' => 'litros', 'cuantos' => 'cuántos', 'factor' => 1000],
        'length' => ['nombre' => 'Longitud', 'referencia' => 'Metro', 'en_plural' => 'metros', 'cuantos' => 'cuántos', 'factor' => 100],
        'other'  => ['nombre' => 'Otras', 'referencia' => null, 'en_plural' => null, 'cuantos' => null, 'factor' => null],
    ];

    /**
     * Catalogo de unidades conocidas: clave canonica => nombre, magnitud, factor base y alias ya
     * normalizados (ver normalizar()). El orden es el de siembra: las ocho primeras son las
     * historicas y en una base vacia conservan los ids 1 a 8 (la balanza usa el 2 = Gramo).
     * `sembrar` en false = se reconoce pero no se crea.
     *
     * @var array<string, array<string, mixed>>
     */
    const CATALOGO = [
        'unidad'     => ['nombre' => 'Unidad', 'magnitude' => 'unit', 'base_factor' => 1, 'sembrar' => true,
                         'alias' => ['unidad', 'unidades', 'u', 'un', 'und', 'uni', 'unid', 'ud', 'uds']],
        'gramo'      => ['nombre' => 'Gramo', 'magnitude' => 'mass', 'base_factor' => 1, 'sembrar' => true,
                         'alias' => ['gramo', 'gramos', 'gr', 'grs', 'g', 'grm', 'grms']],
        'kilo'       => ['nombre' => 'Kilo', 'magnitude' => 'mass', 'base_factor' => 1000, 'sembrar' => true,
                         'alias' => ['kilo', 'kilos', 'kg', 'kgs', 'kilogramo', 'kilogramos']],
        'litro'      => ['nombre' => 'Litro', 'magnitude' => 'volume', 'base_factor' => 1000, 'sembrar' => true,
                         'alias' => ['litro', 'litros', 'lt', 'lts', 'l', 'ltr', 'ltrs']],
        'centimetro' => ['nombre' => 'Centimetro', 'magnitude' => 'length', 'base_factor' => 1, 'sembrar' => true,
                         'alias' => ['centimetro', 'centimetros', 'cm', 'cms']],
        'metro'      => ['nombre' => 'Metro', 'magnitude' => 'length', 'base_factor' => 100, 'sembrar' => true,
                         'alias' => ['metro', 'metros', 'mt', 'mts', 'm', 'mtr', 'mtrs']],
        'rollo'      => ['nombre' => 'Rollo', 'magnitude' => null, 'base_factor' => null, 'sembrar' => true,
                         'alias' => ['rollo', 'rollos']],
        'par'        => ['nombre' => 'Par', 'magnitude' => 'unit', 'base_factor' => 2, 'sembrar' => true,
                         'alias' => ['par', 'pares']],
        'miligramo'  => ['nombre' => 'Miligramo', 'magnitude' => 'mass', 'base_factor' => 0.001, 'sembrar' => true,
                         'alias' => ['miligramo', 'miligramos', 'mg', 'mgs']],
        'tonelada'   => ['nombre' => 'Tonelada', 'magnitude' => 'mass', 'base_factor' => 1000000, 'sembrar' => true,
                         'alias' => ['tonelada', 'toneladas', 'tn', 'tns', 'ton']],
        'mililitro'  => ['nombre' => 'Mililitro', 'magnitude' => 'volume', 'base_factor' => 1, 'sembrar' => true,
                         'alias' => ['mililitro', 'mililitros', 'ml', 'mls']],
        'milimetro'  => ['nombre' => 'Milimetro', 'magnitude' => 'length', 'base_factor' => 0.1, 'sembrar' => true,
                         'alias' => ['milimetro', 'milimetros', 'mm']],
        'kilometro'  => ['nombre' => 'Kilometro', 'magnitude' => 'length', 'base_factor' => 100000, 'sembrar' => true,
                         'alias' => ['kilometro', 'kilometros', 'km', 'kms']],
        'docena'     => ['nombre' => 'Docena', 'magnitude' => 'unit', 'base_factor' => 12, 'sembrar' => true,
                         'alias' => ['docena', 'docenas', 'doc']],
        'cc'         => ['nombre' => 'Cc', 'magnitude' => 'volume', 'base_factor' => 1, 'sembrar' => false,
                         'alias' => ['cc', 'cm3']],
    ];

    /**
     * Nombre comparable: minusculas, sin tildes, sin puntos ni espacios, salvo el separador decimal.
     * El punto o la coma ENTRE DIGITOS distingue ("Bolsa 2.5 kg" no es "Bolsa 25 kg") y los dos
     * valen lo mismo; "KG." sigue siendo "kg".
     *
     * @param  string  $nombre
     * @return string
     */
    public static function normalizar($nombre)
    {
        $nombre = mb_strtolower(trim((string) $nombre), 'UTF-8');

        $nombre = strtr($nombre, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);

        // La coma decimal se lee como punto.
        $nombre = preg_replace('/(?<=\d),(?=\d)/', '.', $nombre);

        // Se sacan los puntos que no tengan un digito a cada lado.
        $nombre = preg_replace('/(?<!\d)\.|\.(?!\d)/', '', $nombre);

        return str_replace(' ', '', $nombre);
    }

    /**
     * Clave del catalogo que corresponde a un nombre (por nombre o alias), o null.
     *
     * @param  string  $nombre
     * @return string|null
     */
    public static function canonica($nombre)
    {
        $normalizado = self::normalizar($nombre);

        foreach (self::CATALOGO as $clave => $definicion) {
            if (in_array($normalizado, $definicion['alias'], true)) {
                return $clave;
            }
        }

        return null;
    }

    /**
     * Familia de una unidad segun su magnitud; lo desconocido o vacio es 'other'.
     *
     * @param  string|null  $magnitude
     * @return string
     */
    public static function familia($magnitude)
    {
        return isset(self::FAMILIAS[$magnitude]) ? $magnitude : 'other';
    }

    /**
     * Cuantas unidades de referencia de su familia vale la unidad, o null si no tiene equivalencia.
     *
     * @param  \App\Models\UnidadMedida  $unidad
     * @return float|null
     */
    public static function equivalencia($unidad)
    {
        $familia = self::familia($unidad->magnitude);

        if ($familia === 'other' || is_null($unidad->base_factor)) {
            return null;
        }

        return round((float) $unidad->base_factor / self::FAMILIAS[$familia]['factor'], 9);
    }

    /**
     * La equivalencia escrita para la persona: "1 Tonelada = 1.000 Kilos", "1 Kilo = 1.000 Gramos".
     *
     * @param  \App\Models\UnidadMedida  $unidad
     * @return string
     */
    public static function texto_de_equivalencia($unidad)
    {
        $equivalencia = self::equivalencia($unidad);

        if (is_null($equivalencia) || $equivalencia <= 0) {
            return 'Sin equivalencia';
        }

        $definicion = self::FAMILIAS[self::familia($unidad->magnitude)];
        $referencia = $definicion['referencia'];
        $nombre = trim((string) $unidad->name);

        if (abs($equivalencia - 1) < 0.000000001) {
            if (self::canonica($nombre) === self::canonica($referencia)) {
                return 'Unidad de referencia';
            }

            return '1 ' . $nombre . ' = 1 ' . $referencia;
        }

        if ($equivalencia < 1) {
            // Cuantas de estas entran en la de referencia: si es un numero entero se lee mejor al reves.
            $inversa = $definicion['factor'] / (float) $unidad->base_factor;

            if (abs($inversa - round($inversa)) < 0.000001) {
                return '1 ' . $referencia . ' = ' . self::numero(round($inversa)) . ' ' . self::plural($nombre);
            }
        }

        return '1 ' . $nombre . ' = ' . self::numero($equivalencia) . ' ' . self::plural($referencia);
    }

    /**
     * Numero con coma decimal y punto de miles, sin ceros sobrantes.
     *
     * @param  float  $numero
     * @return string
     */
    protected static function numero($numero)
    {
        $texto = number_format($numero, 9, ',', '.');

        return rtrim(rtrim($texto, '0'), ',');
    }

    /**
     * Plural simple: vocal + s, consonante + es. Solo para nombres de una sola palabra de letras.
     *
     * @param  string  $nombre
     * @return string
     */
    protected static function plural($nombre)
    {
        if (!preg_match('/^\p{L}+$/u', $nombre)) {
            return $nombre;
        }

        return preg_match('/[aeiouáéíóú]$/iu', $nombre) ? $nombre . 's' : $nombre . 'es';
    }

    /**
     * Los datos de un alta o edicion a partir del pedido. El `user_id` del pedido no se lee nunca.
     *
     * En una edicion sin `family` ni `equivalence` (la SPA anterior manda solo el nombre) la magnitud
     * y el factor quedan como estan.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\UnidadMedida|null  $unidad  La que se edita; null en un alta.
     * @return array{name: string, family: string, equivalence: mixed, cambia_equivalencia: bool, magnitude: string|null, base_factor: float|null}
     */
    public static function datos_desde_request($request, $unidad = null)
    {
        $family = $request->input('family');
        $equivalence = $request->input('equivalence');

        $cambia_equivalencia = is_null($unidad)
            || !is_null($family) && $family !== ''
            || !is_null($equivalence) && $equivalence !== '';

        if (is_null($family) || $family === '') {
            $family = is_null($unidad) ? 'other' : self::familia($unidad->magnitude);
        }

        $family = is_scalar($family) ? (string) $family : '';

        $datos = [
            'name'                => trim((string) $request->input('name')),
            'family'              => $family,
            'equivalence'         => $equivalence,
            'cambia_equivalencia' => $cambia_equivalencia,
            'magnitude'           => is_null($unidad) ? null : $unidad->magnitude,
            'base_factor'         => is_null($unidad) ? null : $unidad->base_factor,
        ];

        if ($cambia_equivalencia && isset(self::FAMILIAS[$family])) {
            $datos['magnitude'] = $family === 'other' ? null : $family;
            $datos['base_factor'] = self::factor_desde_equivalencia($family, $equivalence);
        }

        return $datos;
    }

    /**
     * El `base_factor` de una equivalencia, o null si no sirve (no es un numero positivo que entre en
     * la columna con seis decimales) o si la familia no tiene equivalencia.
     *
     * @param  string  $family
     * @param  mixed  $equivalence
     * @return float|null
     */
    protected static function factor_desde_equivalencia($family, $equivalence)
    {
        if ($family === 'other' || !is_numeric($equivalence)) {
            return null;
        }

        $factor = round((float) $equivalence * self::FAMILIAS[$family]['factor'], 6);

        if (!is_finite($factor) || $factor <= 0 || $factor >= self::FACTOR_MAXIMO) {
            return null;
        }

        return $factor;
    }

    /**
     * Por que no se puede guardar la unidad, o null si se puede.
     *
     * @param  array  $datos  Lo que devuelve datos_desde_request().
     * @param  int  $owner_id
     * @param  \App\Models\UnidadMedida|null  $unidad  La que se edita; null en un alta.
     * @return string|null
     */
    public static function error_de_validacion($datos, $owner_id, $unidad = null)
    {
        if ($datos['name'] === '') {
            return 'Escribí el nombre de la unidad de medida.';
        }

        if (mb_strlen($datos['name']) > self::LARGO_MAXIMO_DEL_NOMBRE) {
            return 'El nombre puede tener hasta ' . self::LARGO_MAXIMO_DEL_NOMBRE . ' caracteres.';
        }

        $repetida = self::repetida($datos['name'], $owner_id, $unidad);

        if (!is_null($repetida)) {
            return 'Ya existe la unidad ' . $repetida->name . '.';
        }

        if (!$datos['cambia_equivalencia']) {
            return null;
        }

        if (!isset(self::FAMILIAS[$datos['family']])) {
            return 'Elegí una familia de la lista.';
        }

        if ($datos['family'] !== 'other' && is_null($datos['base_factor'])) {
            $definicion = self::FAMILIAS[$datos['family']];

            return 'Indicá a ' . $definicion['cuantos'] . ' ' . $definicion['en_plural'] . ' equivale (un número mayor a 0).';
        }

        if (!is_null($unidad) && self::cambia_la_conversion($datos, $unidad)) {
            $cantidad = self::articulos_que_la_usan($unidad->id, $owner_id);

            if ($cantidad > 0) {
                return self::la_usan($cantidad) . ': cambiar la familia o la equivalencia alteraría sus fórmulas. '
                    . 'Creá una unidad nueva o cambiásela antes a esos artículos.';
            }
        }

        return null;
    }

    /**
     * La unidad (del sistema o propia) que ya se llama asi, sin contar la que se edita.
     *
     * @param  string  $nombre
     * @param  int  $owner_id
     * @param  \App\Models\UnidadMedida|null  $unidad
     * @return \App\Models\UnidadMedida|null
     */
    protected static function repetida($nombre, $owner_id, $unidad)
    {
        $canonica = self::canonica($nombre);
        $normalizado = self::normalizar($nombre);

        $visibles = UnidadMedida::delDuenoConGlobales($owner_id)->orderBy('id')->get();

        foreach ($visibles as $otra) {
            if (!is_null($unidad) && (int) $otra->id === (int) $unidad->id) {
                continue;
            }

            if (self::normalizar($otra->name) === $normalizado
                || !is_null($canonica) && self::canonica($otra->name) === $canonica) {

                return $otra;
            }
        }

        return null;
    }

    /**
     * Si la edicion cambia la magnitud o el factor (comparado a seis decimales).
     *
     * @param  array  $datos
     * @param  \App\Models\UnidadMedida  $unidad
     * @return bool
     */
    protected static function cambia_la_conversion($datos, $unidad)
    {
        $comparable = function ($factor) {
            return is_null($factor) ? '' : number_format((float) $factor, 6, '.', '');
        };

        return (string) $datos['magnitude'] !== (string) $unidad->magnitude
            || $comparable($datos['base_factor']) !== $comparable($unidad->base_factor);
    }

    /**
     * Articulos del dueño, sin los de la papelera, que usan la unidad.
     *
     * @param  int  $unidad_id
     * @param  int  $owner_id
     * @return int
     */
    public static function articulos_que_la_usan($unidad_id, $owner_id)
    {
        return Article::where('user_id', $owner_id)
            ->where('unidad_medida_id', $unidad_id)
            ->count();
    }

    /**
     * "La usa 1 artículo" / "La usan N artículos".
     *
     * @param  int  $cantidad
     * @return string
     */
    public static function la_usan($cantidad)
    {
        return (int) $cantidad === 1 ? 'La usa 1 artículo' : 'La usan ' . $cantidad . ' artículos';
    }

    /**
     * Borra una unidad propia que ningun articulo activo usa. Los articulos de la papelera que la
     * tenian pasan a "Unidad" (asi restaurarlos no los deja apuntando a una unidad inexistente), por
     * DB::table para no tocar su `updated_at`.
     *
     * @param  \App\Models\UnidadMedida  $unidad
     * @param  int  $owner_id
     * @return void
     */
    public static function eliminar($unidad, $owner_id)
    {
        DB::transaction(function () use ($unidad, $owner_id) {
            DB::table('articles')
                ->where('user_id', $owner_id)
                ->where('unidad_medida_id', $unidad->id)
                ->whereNotNull('deleted_at')
                ->update(['unidad_medida_id' => self::id_de_la_unidad_por_defecto()]);

            $unidad->delete();
        });
    }

    /**
     * La unidad 1 (default de `articles.unidad_medida_id`); si no existe, la del sistema "Unidad".
     *
     * @return int
     */
    protected static function id_de_la_unidad_por_defecto()
    {
        if (DB::table('unidad_medidas')->where('id', 1)->exists()) {
            return 1;
        }

        $id = DB::table('unidad_medidas')->whereNull('user_id')->where('name', 'Unidad')->value('id');

        return is_null($id) ? 1 : (int) $id;
    }

    /**
     * Orden del listado: familia, del sistema antes que propias, factor e id.
     *
     * @param  \Illuminate\Support\Collection  $unidades
     * @return \Illuminate\Support\Collection
     */
    public static function ordenar($unidades)
    {
        $orden_de_familias = array_flip(array_keys(self::FAMILIAS));

        return $unidades->sort(function ($a, $b) use ($orden_de_familias) {
            $clave = function ($unidad) use ($orden_de_familias) {
                return [
                    $orden_de_familias[self::familia($unidad->magnitude)],
                    is_null($unidad->user_id) ? 0 : 1,
                    (float) $unidad->base_factor,
                    (int) $unidad->id,
                ];
            };

            return $clave($a) <=> $clave($b);
        })->values();
    }

    /**
     * Crea como unidad del sistema cada una del catalogo que todavia no exista entre las globales,
     * reconociendolas por nombre o alias ("Kg" cargado a mano cuenta como Kilo). Idempotente.
     *
     * @return void
     */
    public static function sembrar_faltantes()
    {
        $existentes = [];

        foreach (UnidadMedida::whereNull('user_id')->pluck('name') as $nombre) {
            $clave = self::canonica($nombre);

            if (!is_null($clave)) {
                $existentes[$clave] = true;
            }
        }

        foreach (self::CATALOGO as $clave => $definicion) {
            if (!$definicion['sembrar'] || isset($existentes[$clave])) {
                continue;
            }

            UnidadMedida::create([
                'name'        => $definicion['nombre'],
                'magnitude'   => $definicion['magnitude'],
                'base_factor' => $definicion['base_factor'],
            ]);
        }
    }
}
