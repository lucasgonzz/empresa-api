<?php

namespace App\Http\Controllers\Helpers;

use App\Models\Client;
use App\Models\ClientWhatsappNumber;
use Carbon\Carbon;
use Illuminate\Database\QueryException;

/**
 * Lógica de los números extra de WhatsApp de un cliente (misión whatsapp-numeros-del-cliente).
 *
 * Normaliza lo que escribió el usuario, aísla por comercio y registra el uso de cada número sin
 * duplicarlo. No toca `clients.phone`.
 */
class ClientWhatsappNumberHelper
{
    /** Largo máximo del texto que se acepta antes de normalizar. */
    const MAX_INPUT_LENGTH = 40;

    /** Mínimo de dígitos de un número internacional (código de país + número). */
    const MIN_INTERNATIONAL_DIGITS = 11;

    /** Máximo de dígitos de un número internacional (E.164). */
    const MAX_INTERNATIONAL_DIGITS = 15;

    /**
     * Normaliza un número a sólo dígitos listo para api.whatsapp.com.
     *
     * Primero valida el texto crudo (tipo, largo y caracteres permitidos: dígitos, espacios, `+`, `-`,
     * `.`, `(` y `)`); recién después lo canoniza. Argentina se lleva a E.164 (`549…`); otros países se
     * aceptan sólo con 11 a 15 dígitos (con código de país).
     *
     * @param mixed $raw Texto tal cual lo escribió el usuario.
     * @return string|null Número normalizado, o null si no es confiable.
     */
    public static function normalize_phone($raw)
    {
        if (!is_string($raw) && !is_int($raw)) {
            return null;
        }

        $raw = trim((string) $raw);

        if ($raw === '' || strlen($raw) > self::MAX_INPUT_LENGTH) {
            return null;
        }

        if (!preg_match('/^[0-9+\-.()\s]+$/', $raw)) {
            return null;
        }

        $argentino = TelefonoArgentinoHelper::a_e164($raw);

        if (!is_null($argentino)) {
            return $argentino;
        }

        $digits = WhatsappPhoneHelper::normalize($raw);

        if (strlen($digits) >= self::MIN_INTERNATIONAL_DIGITS && strlen($digits) <= self::MAX_INTERNATIONAL_DIGITS) {
            return $digits;
        }

        return null;
    }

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
     * Todos los números extra del cliente, el de uso más reciente primero.
     *
     * @param \App\Models\Client $client
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public static function list_for_client($client)
    {
        return ClientWhatsappNumber::where('client_id', $client->id)
            ->where('user_id', $client->user_id)
            ->orderBy('last_used_at', 'desc')
            ->orderBy('id', 'desc')
            ->get();
    }

    /**
     * Registra el uso de un número: lo crea si no existe o sólo sube su último uso. Si ya existe se
     * conservan el dueño y el autor originales.
     *
     * @param \App\Models\Client $client
     * @param mixed $raw Número como lo escribió el usuario.
     * @param int $owner_id Dueño del comercio.
     * @param int|null $created_by_user_id Usuario de la sesión (dueño o empleado).
     * @return array ['result' => invalid|main_phone|created|updated, 'model' => ClientWhatsappNumber|null]
     */
    public static function register_use($client, $raw, $owner_id, $created_by_user_id)
    {
        $phone = self::normalize_phone($raw);

        if (is_null($phone)) {
            return ['result' => 'invalid', 'model' => null];
        }

        if ($phone === self::normalize_phone($client->phone)) {
            return ['result' => 'main_phone', 'model' => null];
        }

        $existing = self::touch_existing($client->id, $phone);

        if ($existing) {
            return ['result' => 'updated', 'model' => $existing];
        }

        try {
            $model = ClientWhatsappNumber::create([
                'user_id'            => $owner_id,
                'client_id'          => $client->id,
                'phone'              => $phone,
                'last_used_at'       => Carbon::now(),
                'created_by_user_id' => $created_by_user_id,
            ]);
        } catch (QueryException $e) {
            // Otra solicitud lo creó entre la lectura y el insert (índice único): sólo subimos su uso.
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }

            $existing = self::touch_existing($client->id, $phone);

            if (is_null($existing)) {
                throw $e;
            }

            return ['result' => 'updated', 'model' => $existing];
        }

        return ['result' => 'created', 'model' => $model];
    }

    /**
     * Si el número ya existe para el cliente, actualiza su último uso (sin tocar dueño ni autor).
     *
     * @param int $client_id
     * @param string $phone Número normalizado.
     * @return \App\Models\ClientWhatsappNumber|null El registro actualizado, o null si no existe.
     */
    protected static function touch_existing($client_id, $phone)
    {
        $model = ClientWhatsappNumber::where('client_id', $client_id)->where('phone', $phone)->first();

        if (is_null($model)) {
            return null;
        }

        $model->last_used_at = Carbon::now();
        $model->save();

        return $model;
    }
}
