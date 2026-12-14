<?php

namespace App\Http\Controllers\Helpers\Afip;

use App\Models\Address;
use App\Models\AfipInformation;

/**
 * Valida el punto de venta fiscal (afip_information) que se le asigna a un medio de pago.
 *
 * El catálogo de medios de pago es global (sin user_id), así que la pertenencia se controla
 * contra los puntos de venta del dueño logueado. Este helper NO elige emisor de ninguna venta:
 * sólo normaliza y valida lo que el comercio configura en el medio de pago.
 */
class PuntoFiscalDelMedioDePagoHelper
{
    /** Mensaje (exacto) que devuelve la API cuando el punto no es del negocio. */
    const MENSAJE_PUNTO_AJENO = 'El punto de venta elegido no es de este negocio.';

    /** Mensaje (exacto) cuando el mapa de sucursal => punto trae algo que no es del negocio o no es compatible. */
    const MENSAJE_MAPEO_INVALIDO = 'El punto de venta por sucursal elegido no es de este negocio o no corresponde a esa sucursal.';

    /**
     * Normaliza el valor recibido para `afip_information_id` de un medio de pago.
     *
     * - null, '', 0 y '0' significan "sin punto de venta" y dan valor null.
     * - Un id de un AfipInformation del dueño da ese id como entero.
     * - Cualquier otro valor (punto de otro dueño, inexistente, texto) es inválido.
     *
     * @param  mixed  $valor     Valor crudo del request.
     * @param  int    $owner_id  Id del dueño del negocio.
     * @return array  ['valido' => bool, 'valor' => int|null, 'motivo' => string|null]
     */
    public static function normalizar($valor, $owner_id)
    {
        // Valores que significan "sin punto de venta asignado".
        if (is_null($valor) || $valor === '' || $valor === 0 || $valor === '0') {
            return ['valido' => true, 'valor' => null, 'motivo' => null];
        }

        // Sólo se aceptan enteros (o su texto numérico): lo demás no puede ser un id.
        if (!is_numeric($valor) || (float) $valor != (int) $valor) {
            return ['valido' => false, 'valor' => null, 'motivo' => self::MENSAJE_PUNTO_AJENO];
        }

        // Id ya convertido a entero.
        $punto_id = (int) $valor;

        if ($punto_id <= 0) {
            return ['valido' => false, 'valor' => null, 'motivo' => self::MENSAJE_PUNTO_AJENO];
        }

        // El punto tiene que ser del dueño.
        $es_del_negocio = AfipInformation::where('id', $punto_id)
                                            ->where('user_id', $owner_id)
                                            ->exists();

        if (!$es_del_negocio) {
            return ['valido' => false, 'valor' => null, 'motivo' => self::MENSAJE_PUNTO_AJENO];
        }

        return ['valido' => true, 'valor' => $punto_id, 'motivo' => null];
    }

    /**
     * Normaliza el valor recibido al EDITAR un medio de pago que ya tiene un punto guardado.
     *
     * Si el valor enviado es igual (comparación laxa: mismo entero, o ambos vacíos) al que el medio
     * ya tiene guardado, no es un cambio: se conserva la columna tal cual SIN validar. Esto evita
     * el 422 cuando el punto guardado fue borrado (AfipInformationController@destroy no limpia la
     * columna) y el formulario del SPA reenvía el id viejo. Si el valor cambia, se valida con
     * normalizar() (un id inexistente o ajeno sigue dando inválido; null/0/'' limpian).
     *
     * @param  mixed     $valor     Valor crudo del request.
     * @param  int|null  $guardado  Valor que el medio tiene hoy en la columna.
     * @param  int       $owner_id  Id del dueño del negocio.
     * @return array  ['valido' => bool, 'valor' => int|null, 'motivo' => string|null]
     */
    public static function normalizar_al_editar($valor, $guardado, $owner_id)
    {
        // Valor enviado y guardado llevados a entero (vacío = 0) para comparar sin importar el tipo.
        $enviado_comparable  = is_numeric($valor) ? (int) $valor : 0;
        $guardado_comparable = is_numeric($guardado) ? (int) $guardado : 0;

        // Sólo se conserva sin validar si lo enviado es numérico o vacío (no texto basura) y coincide.
        $es_vacio_o_numerico = is_null($valor) || $valor === '' || is_numeric($valor);

        if ($es_vacio_o_numerico && $enviado_comparable === $guardado_comparable && (!is_numeric($valor) || (float) $valor == (int) $valor)) {
            // Sin cambio: la columna queda como está (null si no había nada).
            return ['valido' => true, 'valor' => $guardado_comparable > 0 ? $guardado_comparable : null, 'motivo' => null];
        }

        return self::normalizar($valor, $owner_id);
    }

    /**
     * Normaliza y valida el mapa `branch_afip_information_ids` de un medio de pago.
     *
     * - null, [] y {} (borrar todo) dan valor null.
     * - Cada par sucursal => punto debe tener ids enteros positivos, la sucursal y el punto tienen que ser del dueño,
     *   un punto con sucursal propia (`address_id`) sólo sirve para esa sucursal (un punto global, sin sucursal, sirve
     *   para cualquiera) y, si ambos tienen unidad de negocio, tiene que ser la misma.
     * - Un par idéntico al que el medio ya tiene guardado no se valida (la sucursal o el punto pudieron borrarse
     *   después y el formulario los reenvía): sólo se valida lo que se agrega o cambia.
     *
     * @param  mixed       $valor     Valor crudo del request.
     * @param  array|null  $guardado  Mapa que el medio tiene hoy guardado.
     * @param  int         $owner_id  Id del dueño del negocio.
     * @return array  ['valido' => bool, 'valor' => array|null, 'motivo' => string|null]
     */
    public static function normalizar_mapeo_por_sucursal($valor, $guardado, $owner_id)
    {
        if (is_null($valor) || $valor === '' || $valor === []) {
            return ['valido' => true, 'valor' => null, 'motivo' => null];
        }

        if (!is_array($valor)) {
            return self::mapeo_invalido();
        }

        // Pares ya guardados (id de sucursal => id de punto) para saber cuáles no se editaron.
        $pares_guardados = [];

        foreach ((array) $guardado as $sucursal_guardada => $punto_guardado) {
            $pares_guardados[(int) $sucursal_guardada] = (int) $punto_guardado;
        }

        // Mapa limpio que se va a guardar.
        $mapeo = [];

        foreach ($valor as $sucursal_id => $punto_id) {
            if (!self::es_id_entero($sucursal_id) || !self::es_id_entero($punto_id)) {
                return self::mapeo_invalido();
            }

            $sucursal_id = (int) $sucursal_id;
            $punto_id    = (int) $punto_id;

            $sin_cambio = isset($pares_guardados[$sucursal_id]) && $pares_guardados[$sucursal_id] === $punto_id;

            if (!$sin_cambio && !self::par_compatible($sucursal_id, $punto_id, $owner_id)) {
                return self::mapeo_invalido();
            }

            $mapeo[(string) $sucursal_id] = $punto_id;
        }

        return ['valido' => true, 'valor' => $mapeo, 'motivo' => null];
    }

    /**
     * Indica si el mapa recibido equivale al guardado (mismos pares sucursal => punto, sin importar el orden de las
     * claves ni si los ids vienen como entero o texto numérico). null, [] y {} equivalen a "sin mapa".
     *
     * @param  mixed       $valor     Lo que mandó el cliente.
     * @param  array|null  $guardado  Mapa que el medio ya tiene.
     * @return bool
     */
    public static function mapeo_equivalente($valor, $guardado)
    {
        if (is_null($valor) || $valor === '' || $valor === []) {
            $recibido = [];
        } elseif (!is_array($valor)) {
            return false;
        } else {
            $recibido = [];

            foreach ($valor as $sucursal_id => $punto_id) {
                if (!self::es_id_entero($sucursal_id) || !self::es_id_entero($punto_id)) {
                    return false;
                }

                $recibido[(int) $sucursal_id] = (int) $punto_id;
            }
        }

        $actual = [];

        foreach ((array) $guardado as $sucursal_id => $punto_id) {
            $actual[(int) $sucursal_id] = (int) $punto_id;
        }

        ksort($recibido);
        ksort($actual);

        return $recibido === $actual;
    }

    /**
     * Indica si el valor es un id entero positivo (entero o texto numérico entero).
     *
     * @param  mixed  $valor
     * @return bool
     */
    protected static function es_id_entero($valor)
    {
        return (is_int($valor) || (is_string($valor) && ctype_digit($valor))) && (int) $valor > 0;
    }

    /**
     * Indica si la sucursal y el punto son del dueño y compatibles entre sí.
     *
     * @param  int  $sucursal_id
     * @param  int  $punto_id
     * @param  int  $owner_id
     * @return bool
     */
    protected static function par_compatible($sucursal_id, $punto_id, $owner_id)
    {
        $sucursal = Address::where('id', $sucursal_id)->where('user_id', $owner_id)->first(['id', 'business_unit_id']);
        $punto    = AfipInformation::where('id', $punto_id)->where('user_id', $owner_id)->first(['id', 'address_id', 'business_unit_id']);

        if (is_null($sucursal) || is_null($punto)) {
            return false;
        }

        // Punto con sucursal propia: sólo sirve para esa sucursal (el global, address_id null, sirve para todas).
        if (!is_null($punto->address_id) && (int) $punto->address_id !== $sucursal_id) {
            return false;
        }

        // Unidades de negocio distintas (cuando ambos tienen): incompatibles.
        if (!is_null($sucursal->business_unit_id) && !is_null($punto->business_unit_id)
            && (int) $sucursal->business_unit_id !== (int) $punto->business_unit_id) {
            return false;
        }

        return true;
    }

    /**
     * Resultado inválido del mapa por sucursal.
     *
     * @return array
     */
    protected static function mapeo_invalido()
    {
        return ['valido' => false, 'valor' => null, 'motivo' => self::MENSAJE_MAPEO_INVALIDO];
    }
}
