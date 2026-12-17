<?php

namespace App\Http\Controllers\Helpers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * La unidad del precio en el catálogo del agente de WhatsApp (misión asistente-diario-20261217, tanda B, unidad B3, problema W11).
 *
 * 🔴 EL CASO REAL. Un cliente preguntó por un polietileno «ROLLO 200MICR 3X50MTS»: el agente dio el precio sin decir si era por rollo o por metro y en otro
 * mensaje afirmó que era «por rollo» sin saberlo. `articles.unidad_medida_id` existe con default 1 («Unidad»), que no informa nada, y `medida` es el contenido del
 * envase (2,5 litros), no «precio por litro»: al modelo no le llegaba ninguna de las dos.
 *
 * Una consulta por turno, y un sufijo al final de la línea del catálogo:
 *  - unidad Metro, Kilo o Rollo con `medida` vacía, 0 o 1 → « | Unidad de venta: metro» (kilo, rollo). «Unidad», Litro, Gramo y el resto: nada;
 *  - sin esa unidad (sólo «Unidad» o sin unidad) y con nombre de «rollo» o «bobina» más ancho×largo en metros (ancho ≤ 10 y largo ≥ 10: «3X50MTS») →
 *    « | Unidad del precio: sin cargar». No entran «ROLLO 10 MTS», «18MM X 10MTS» ni «48X100 MTS»;
 *  - un artículo que se vende por caja («Precio por: caja de N») no lleva sufijo.
 * Sólo si hay algún «sin cargar», el turno lleva la nota que le dice al modelo qué no afirmar. Es dato del servidor más indicación: no toca el detalle del pedido.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class WhatsappPriceUnitHelper
{
    /** Lo que dice el sufijo cuando la unidad del precio no está cargada. */
    const UNSET_SUFFIX = ' | Unidad del precio: sin cargar';

    /** Prefijo del sufijo cuando la unidad sí está cargada (se le agrega la unidad en minúsculas). */
    const SET_SUFFIX_PREFIX = ' | Unidad de venta: ';

    /** Las unidades que dicen «el precio es por…» (en minúsculas y sin tildes). */
    const SELLING_UNITS = ['metro', 'kilo', 'rollo'];

    /** Nota del turno cuando hay algún artículo con la unidad del precio sin cargar. */
    const NOTE = '[Nota interna del sistema, el cliente no la ve] Algún producto del catálogo dice «Unidad del precio: sin cargar»: no sabemos si su precio es por rollo, por metro o por otra unidad. No afirmes que es por rollo ni por metro, y no multipliques ni sumes ese precio por una cantidad. Decí el precio que figura y que el local confirma la unidad. Si el cliente lo pide, en la marca [TOTAL] ponelo como ?<producto> (confirmar si el precio es por rollo o por metro).';

    /**
     * Los sufijos del catálogo de un turno.
     *
     * @param  array  $articles  Los artículos del catálogo del turno (stdClass o array con id).
     * @param  int  $owner_id  Dueño del catálogo.
     * @param  array<int,int>  $box_ids  Ids de los artículos que se venden por caja (no llevan sufijo).
     * @return array<int,string>  id del artículo => sufijo (sólo los que lo llevan).
     */
    public static function suffixes(array $articles, int $owner_id, array $box_ids = []): array
    {
        $ids = [];
        foreach ($articles as $article) {
            $id = (int) (is_array($article) ? (isset($article['id']) ? $article['id'] : 0) : (isset($article->id) ? $article->id : 0));
            if ($id > 0 && ! in_array($id, $box_ids, true)) {
                $ids[$id] = $id;
            }
        }

        if (empty($ids)) {
            return [];
        }

        $rows = DB::table('articles as a')
            ->leftJoin('unidad_medidas as u', 'u.id', '=', 'a.unidad_medida_id')
            ->where('a.user_id', $owner_id)
            ->whereIn('a.id', array_values($ids))
            ->get(['a.id', 'a.name', 'a.medida', 'u.name as unit_name']);

        $suffixes = [];

        foreach ($rows as $row) {
            $unit = strtolower(Str::ascii(trim((string) $row->unit_name)));

            if (in_array($unit, self::SELLING_UNITS, true) && self::content_is_empty($row->medida)) {
                $suffixes[(int) $row->id] = self::SET_SUFFIX_PREFIX . $unit;
                continue;
            }

            if (($unit === '' || $unit === 'unidad') && self::looks_like_a_roll_by_meters((string) $row->name)) {
                $suffixes[(int) $row->id] = self::UNSET_SUFFIX;
            }
        }

        return $suffixes;
    }

    /**
     * Los ids con la unidad del precio sin cargar (para que ninguna cuenta los multiplique).
     *
     * @param  array<int,string>  $suffixes  Lo que devuelve `suffixes()` (más lo que sumen otras unidades).
     * @return array<int,int>
     */
    public static function unset_ids(array $suffixes): array
    {
        $ids = [];
        foreach ($suffixes as $id => $suffix) {
            if (strpos((string) $suffix, 'Unidad del precio: sin cargar') !== false) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * La nota del turno: sólo si algún artículo tiene la unidad del precio sin cargar.
     *
     * @param  array<int,string>  $suffixes
     * @return string
     */
    public static function note(array $suffixes): string
    {
        return empty(self::unset_ids($suffixes)) ? '' : self::NOTE;
    }

    /**
     * ¿La medida (contenido del envase) está vacía, en 0 o en 1? Entonces no dice nada distinto de «una unidad».
     *
     * @param  mixed  $medida
     * @return bool
     */
    protected static function content_is_empty($medida): bool
    {
        return is_null($medida) || trim((string) $medida) === '' || (float) $medida == 0.0 || (float) $medida == 1.0;
    }

    /**
     * ¿El nombre es de un rollo o bobina de ancho × largo en metros (ancho ≤ 10, largo ≥ 10: «3X50MTS»)?
     *
     * @param  string  $name
     * @return bool
     */
    protected static function looks_like_a_roll_by_meters(string $name): bool
    {
        $name = strtolower(Str::ascii($name));

        if (! preg_match('/\b(?:rollo|bobina)s?\b/', $name)) {
            return false;
        }

        if (! preg_match('/(?<![\d\/.,])\b(\d+(?:[.,]\d+)?)\s*x\s*(\d+(?:[.,]\d+)?)\s*(?:mts|mt|metros|m)\b/', $name, $matches)) {
            return false;
        }

        $width  = (float) str_replace(',', '.', $matches[1]);
        $length = (float) str_replace(',', '.', $matches[2]);

        return $width <= 10 && $length >= 10;
    }
}
