<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use Illuminate\Support\Str;

/**
 * El precio de venta en la tarjeta del alta de un artículo que se vende por caja o que ya ES un pack.
 *
 * Misión asistente-diario-20261225 (AC1). Caso real (Truvari, conv. 226, vinoteca): «Cerveza Corona Cero Alcohol pack
 * x 24», costo $ 41.800 (el del pack), margen 25 %. Se cargó con presentación 24, la tarjeta no mostraba ningún precio y
 * al confirmar quedó en $ 1.254.000 (41.800 × 1,25 × 24) en vez de $ 52.250. Este helper no cambia ninguna cuenta: lee
 * las unidades del pack en el nombre, le pide el precio al sistema (PrecioFinalObjetivoIaHelper) y arma los textos.
 */
class PrecioDelAltaPorCajaIaHelper
{
    /** Lo que, detrás de un número, dice que es una MEDIDA del contenido y no una cantidad de unidades del pack. */
    const UNIDADES_DE_MEDIDA = 'ml|cc|cm3|l|lt|lts|litros?|g|gr|grs|gramos?|kg|kgs|kilos?|cm|mm|m|mt|mts|metros?|oz';

    /**
     * Cuántas unidades dice el nombre que trae el pack: «pack x 24», «caja de 6», «x24», «24 u.», «12 latas».
     * Sin importar mayúsculas ni tildes. «x 750ml» o «x 1,5 L» son medidas y no cuentan.
     *
     * @param  string  $nombre  Nombre del artículo.
     * @return int|null  Las unidades, o null si el nombre no las dice.
     */
    public static function unidades_del_pack_en_el_nombre(string $nombre): ?int
    {
        $texto = mb_strtolower(Str::ascii($nombre));

        // Un número entero (nunca la primera parte de «1,5») que no esté seguido de una unidad de medida.
        $numero = '(\d{1,4})(?!\d|[.,]\d)(?!\s*(?:'.self::UNIDADES_DE_MEDIDA.')\b)';

        $patrones = [
            // «pack x 24», «caja de 6», «bulto 12».
            '/\b(?:six\s*pack|pack|caja|cajon|bulto|fardo|display)\s*(?:de\s+)?(?:x\s*)?'.$numero.'/',
            // «x 24», «x24».
            '/\bx\s*'.$numero.'/',
            // «24 u.», «12 unidades», «6 botellas».
            '/(?<![\d.,])(\d{1,4})\s*(?:u\.|un\.|(?:u|un|unid|unids|uds|unidades|botellas|latas)\b)/',
        ];

        foreach ($patrones as $patron) {

            if (preg_match($patron, $texto, $encontrado)) {

                return (int) $encontrado[1];
            }
        }

        return null;
    }

    /**
     * El renglón «Precio de venta» de la tarjeta del alta, con el precio que calcula el sistema.
     *
     * Con listas de precio no se muestra (el precio va por lista; mismo criterio que la edición, U3 y K9).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $payload  El payload del alta.
     * @param  int  $presentacion  La presentación con la que queda el artículo.
     * @param  bool  $es_el_pack  true si el artículo es el pack entero (presentación 1).
     * @param  int|null  $pack_de  Unidades del pack, si se saben.
     * @return array|null  `['etiqueta' => …, 'valor' => …]`, o null si no hay un precio que mostrar.
     */
    public static function renglon_del_precio(ContextoDeCargaIa $contexto, array $payload, int $presentacion, bool $es_el_pack, ?int $pack_de): ?array
    {
        $precio = self::precio($contexto, $payload);

        if (is_null($precio)) {

            return null;
        }

        $valor = FormatoIaHelper::monto($precio);

        if ($es_el_pack) {

            $valor .= is_null($pack_de) ? ' el pack' : ' el pack de '.$pack_de;

        } elseif ($presentacion >= 2) {

            $valor .= ' la caja de '.$presentacion.' ('.FormatoIaHelper::monto($precio / $presentacion).' por unidad)';
        }

        return ['etiqueta' => 'Precio de venta', 'valor' => $valor];
    }

    /**
     * La pregunta «¿el costo es del pack entero o de cada botella?», con los precios de las dos lecturas cuando el
     * sistema los puede calcular.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $payload  El payload del alta tal como queda en la tarjeta.
     * @param  int  $pack_de  Unidades del pack.
     * @param  bool  $cargado_como_pack  true si la tarjeta ya quedó como el pack (alta de bebidas); false si quedó con
     *                                   presentación N (alta genérica, que no cambia la presentación).
     * @return string
     */
    public static function aviso_del_pack(ContextoDeCargaIa $contexto, array $payload, int $pack_de, bool $cargado_como_pack = true): string
    {
        $costo = isset($payload['cost']) ? (float) $payload['cost'] : 0;

        // El costo en dólares se escribe en dólares, como en el renglón «Costo» de la tarjeta.
        $costo_escrito = !empty($payload['cost_in_dollars'])
            ? 'US$ '.number_format($costo, 2, ',', '.')
            : FormatoIaHelper::monto($costo);

        $como_pack = self::precio($contexto, array_merge($payload, ['presentacion' => 1]));
        $por_botella = self::precio($contexto, array_merge($payload, ['presentacion' => $pack_de]));

        $pregunta = '¿'.$costo_escrito.' es el costo del pack entero o de cada botella?';

        if ($cargado_como_pack) {

            return $pregunta.' Lo cargo como el pack de '.$pack_de.' (presentación 1)'
                .(is_null($como_pack) ? '.' : ': precio de venta '.FormatoIaHelper::monto($como_pack).' el pack.')
                .' Si '.$costo_escrito.' era el costo de cada botella, decime «por botella» y '
                .(is_null($por_botella)
                    ? 'lo cargo por caja de '.$pack_de.'.'
                    : 'la caja de '.$pack_de.' queda en '.FormatoIaHelper::monto($por_botella).'.');
        }

        return $pregunta.' Así como está queda con presentación '.$pack_de
            .(is_null($por_botella) ? '.' : ': precio de venta '.FormatoIaHelper::monto($por_botella).' la caja de '.$pack_de.'.')
            .' Si '.$costo_escrito.' es el costo del pack entero, va con presentación 1'
            .(is_null($como_pack) ? '.' : ': '.FormatoIaHelper::monto($como_pack).' el pack.');
    }

    /**
     * El precio de venta calculado por el sistema para ese alta, o null con listas de precio o sin cálculo posible.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $payload
     * @return float|null
     */
    protected static function precio(ContextoDeCargaIa $contexto, array $payload)
    {
        if (MargenesPorListaIaHelper::aplica($contexto->owner)) {

            return null;
        }

        return PrecioFinalObjetivoIaHelper::simular_precio_de_alta($contexto, $payload);
    }
}
