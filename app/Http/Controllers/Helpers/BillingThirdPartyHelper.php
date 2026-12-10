<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\Afip\FacturaDeVentaHelper;
use App\Models\BillingThirdParty;
use App\Models\Client;
use App\Models\IvaCondition;
use Carbon\Carbon;

/**
 * Lógica de los terceros de facturación de un cliente (misión facturar-a-terceros).
 *
 * Normaliza lo que cargó el usuario, valida el documento (es dato fiscal que viaja a ARCA), aísla por comercio,
 * evita duplicados por cliente y resuelve el tercero que se elige al facturar una venta.
 *
 * La validación vive acá (y no en un `$request->validate()`) por una razón fuerte: el documento va tal cual a
 * ARCA, y un dígito verificador mal hace que el comprobante se rechace después de numerado.
 */
class BillingThirdPartyHelper
{
    /** Tipos de documento aceptados (códigos de ARCA): CUIT, CUIL y DNI. */
    const DOC_TYPES = [80, 86, 96];

    /** Pesos del módulo 11 del CUIT/CUIL. */
    const CUIT_WEIGHTS = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];

    /**
     * Busca un cliente del comercio (no borrado); null si no existe, es de otro comercio o el id es raro.
     *
     * @param mixed $client_id Id que vino en la URL.
     * @param int $owner_id Dueño del comercio de la sesión.
     * @return \App\Models\Client|null
     */
    public static function find_client_of_owner($client_id, $owner_id)
    {
        if (!is_string($client_id) && !is_int($client_id)) {
            return null;
        }

        if (!ctype_digit((string) $client_id) || (int) $client_id < 1 || strlen((string) $client_id) > 18) {
            return null;
        }

        return Client::where('id', (int) $client_id)->where('user_id', $owner_id)->first();
    }

    /**
     * Busca un tercero no borrado del comercio; null si no existe, es de otro comercio, está borrado o el id es raro.
     *
     * @param mixed $id Id que vino en la URL.
     * @param int $owner_id Dueño del comercio de la sesión.
     * @return \App\Models\BillingThirdParty|null
     */
    public static function find_of_owner($id, $owner_id)
    {
        if (!is_string($id) && !is_int($id)) {
            return null;
        }

        if (!ctype_digit((string) $id) || (int) $id < 1 || strlen((string) $id) > 18) {
            return null;
        }

        return BillingThirdParty::where('id', (int) $id)->where('user_id', $owner_id)->first();
    }

    /**
     * Terceros no borrados del cliente: el último usado primero, los nunca usados al final y, entre empates, el
     * de id mayor primero.
     *
     * @param \App\Models\Client $client
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public static function list_for_client($client)
    {
        return BillingThirdParty::withAll()
            ->where('client_id', $client->id)
            ->where('user_id', $client->user_id)
            ->orderByRaw('last_used_at IS NULL')
            ->orderBy('last_used_at', 'desc')
            ->orderBy('id', 'desc')
            ->get();
    }

    /**
     * Deja los datos del formulario en la forma que se guarda: documento sólo con dígitos, textos recortados y
     * vacíos como null. No valida nada (eso es `validate()`).
     *
     * @param array $datos Cuerpo de la request (`doc_type`, `doc_number`, `name`, `iva_condition_id`, `address`, `email`).
     * @return array Las mismas claves, normalizadas.
     */
    public static function normalize(array $datos)
    {
        // Tipo de documento: entero si es numérico, null si no.
        $doc_type = isset($datos['doc_type']) && is_numeric($datos['doc_type']) ? (int) $datos['doc_type'] : null;

        // Documento: sólo los dígitos (acepta guiones, puntos y espacios).
        $doc_number = isset($datos['doc_number']) && (is_string($datos['doc_number']) || is_int($datos['doc_number']))
            ? preg_replace('/\D/', '', (string) $datos['doc_number'])
            : '';

        // Condición frente al IVA: entero positivo o null.
        $iva_condition_id = isset($datos['iva_condition_id']) && is_numeric($datos['iva_condition_id']) && (int) $datos['iva_condition_id'] > 0
            ? (int) $datos['iva_condition_id']
            : null;

        return [
            'doc_type'         => $doc_type,
            'doc_number'       => $doc_number,
            'name'             => self::clean_text(isset($datos['name']) ? $datos['name'] : null, 255),
            'iva_condition_id' => $iva_condition_id,
            'address'          => self::clean_text(isset($datos['address']) ? $datos['address'] : null, 255),
            'email'            => self::clean_text(isset($datos['email']) ? $datos['email'] : null, 120),
        ];
    }

    /**
     * Texto recortado y acotado; null si no es un texto o queda vacío.
     *
     * @param mixed $value
     * @param int $max_length Largo máximo (la columna).
     * @return string|null
     */
    protected static function clean_text($value, $max_length)
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max_length);
    }

    /**
     * Valida los datos YA normalizados de un tercero.
     *
     * @param array $datos Salida de `normalize()`.
     * @param int $client_id Cliente al que pertenece (para el duplicado).
     * @param int|null $except_id Tercero que se está editando (no cuenta como duplicado de sí mismo).
     * @return string|null El mensaje del primer error, o null si todo está bien.
     */
    public static function validate(array $datos, $client_id, $except_id = null)
    {
        if (!in_array($datos['doc_type'], self::DOC_TYPES, true)) {
            return 'Elegí el tipo de documento (CUIT, CUIL o DNI).';
        }

        if ($datos['doc_type'] === 96) {
            if (strlen($datos['doc_number']) < 7 || strlen($datos['doc_number']) > 8) {
                return 'El DNI tiene que tener 7 u 8 números.';
            }
        } elseif (!self::cuit_is_valid($datos['doc_number'])) {
            return 'El CUIT o CUIL tiene que tener 11 números y un dígito verificador válido.';
        }

        if (is_null($datos['name'])) {
            return 'Completá la razón social o el nombre.';
        }

        if (is_null($datos['iva_condition_id']) || is_null(IvaCondition::find($datos['iva_condition_id']))) {
            return 'Elegí la condición frente al IVA.';
        }

        if (!is_null($datos['email']) && filter_var($datos['email'], FILTER_VALIDATE_EMAIL) === false) {
            return 'El email no es válido.';
        }

        $duplicado = BillingThirdParty::where('client_id', $client_id)->where('doc_number', $datos['doc_number']);

        if (!is_null($except_id)) {
            $duplicado->where('id', '!=', $except_id);
        }

        if ($duplicado->exists()) {
            return 'Ese documento ya está en la lista de terceros de este cliente. Elegilo de la lista.';
        }

        return null;
    }

    /**
     * Valida un CUIT o CUIL: 11 dígitos y dígito verificador por módulo 11 (pesos 5432765432; resto 11 = 0 y
     * resto 10 = 9).
     *
     * @param string $number Sólo dígitos.
     * @return bool
     */
    public static function cuit_is_valid($number)
    {
        if (!is_string($number) || !preg_match('/^[0-9]{11}$/D', $number)) {
            return false;
        }

        $sum = 0;

        foreach (self::CUIT_WEIGHTS as $position => $weight) {
            $sum += ((int) $number[$position]) * $weight;
        }

        $check_digit = 11 - ($sum % 11);

        if ($check_digit === 11) {
            $check_digit = 0;
        } elseif ($check_digit === 10) {
            $check_digit = 9;
        }

        return $check_digit === (int) $number[10];
    }

    /**
     * Crea un tercero del cliente (los datos ya validados).
     *
     * @param \App\Models\Client $client
     * @param array $datos Salida de `normalize()`.
     * @param int|null $created_by_user_id Usuario de la sesión (dueño o empleado).
     * @return \App\Models\BillingThirdParty
     */
    public static function create($client, array $datos, $created_by_user_id)
    {
        return BillingThirdParty::create($datos + [
            'user_id'            => $client->user_id,
            'client_id'          => $client->id,
            'created_by_user_id' => $created_by_user_id,
        ]);
    }

    /**
     * Actualiza un tercero (los datos ya validados). El cliente y el dueño no cambian.
     *
     * @param \App\Models\BillingThirdParty $third_party
     * @param array $datos Salida de `normalize()`.
     * @return \App\Models\BillingThirdParty
     */
    public static function update($third_party, array $datos)
    {
        $third_party->update($datos);

        return $third_party;
    }

    /**
     * Borrado lógico: las facturas ya emitidas conservan su propia foto del receptor.
     *
     * @param \App\Models\BillingThirdParty $third_party
     * @return void
     */
    public static function delete($third_party)
    {
        $third_party->delete();
    }

    /**
     * Resuelve el tercero con el que se factura una venta, o rechaza (422, sin tocar ARCA).
     *
     * Reglas: la venta tiene que tener cliente; el tercero tiene que ser del mismo comercio y del cliente de la
     * venta; si está borrado sólo se acepta cuando la venta tiene un intento pendiente con ese mismo tercero
     * (así se puede conciliar o consultar ese comprobante aunque se haya borrado de la lista).
     *
     * @param mixed $third_party_id Id que vino en el cuerpo.
     * @param \App\Models\Sale $venta
     * @param int $owner_id Dueño del comercio.
     * @return \App\Models\BillingThirdParty
     */
    public static function for_invoice($third_party_id, $venta, $owner_id)
    {
        if (!$venta->client_id) {
            FacturaDeVentaHelper::rechazar('Para facturar a un tercero la venta tiene que tener un cliente.');
        }

        $third_party = FacturaDeVentaHelper::es_id($third_party_id)
            ? BillingThirdParty::withTrashed()->where('id', (int) $third_party_id)->first()
            : null;

        if (is_null($third_party)
            || (int) $third_party->user_id !== (int) $owner_id
            || (int) $third_party->client_id !== (int) $venta->client_id) {
            FacturaDeVentaHelper::rechazar('El tercero no existe o no pertenece al cliente de esta venta.');
        }

        if ($third_party->trashed()) {
            $pendiente = FacturaDeVentaHelper::intento_incierto($venta->id);

            if (is_null($pendiente) || (int) $pendiente->billing_third_party_id !== (int) $third_party->id) {
                FacturaDeVentaHelper::rechazar('El tercero no existe o no pertenece al cliente de esta venta.');
            }
        }

        return $third_party;
    }

    /**
     * Marca al tercero como el último usado (ordena la lista de la próxima venta). No cambia `updated_at`.
     *
     * @param \App\Models\BillingThirdParty $third_party
     * @return void
     */
    public static function touch_last_used($third_party)
    {
        BillingThirdParty::withTrashed()
            ->where('id', $third_party->id)
            ->update(['last_used_at' => Carbon::now()]);
    }
}
