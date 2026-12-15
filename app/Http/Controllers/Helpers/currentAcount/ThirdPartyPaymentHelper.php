<?php

namespace App\Http\Controllers\Helpers\currentAcount;

use App\Models\Client;
use Illuminate\Validation\ValidationException;

/**
 * Pago de un tercero (misión pago-terceros-cc): el pago de una cuenta corriente de CLIENTE puede indicar que lo hizo
 * otro cliente ya cargado en el sistema. Este helper concentra la validación del tercero y el texto del recibo; el
 * tercero es sólo una referencia, no mueve ningún saldo.
 */
class ThirdPartyPaymentHelper
{
    /**
     * Resuelve el cliente tercero de un pago o rechaza el pedido con 422 (clave `cuenta_corriente`).
     *
     * @param string $model_name Dueño de la cuenta que se paga ('client' | 'provider').
     * @param int|string $model_id Id del dueño de la cuenta.
     * @param mixed $third_party_client_id Lo que llegó en `third_party_client_id` (null, '', 0 o '0' = sin tercero).
     * @param int $owner_id Dueño del comercio: el tercero tiene que ser cliente suyo.
     * @return \App\Models\Client|null Null si el pago no tiene tercero.
     * @throws ValidationException Si el tercero no corresponde.
     */
    static function resolve_third_party_client($model_name, $model_id, $third_party_client_id, $owner_id)
    {
        // Sin tercero: el cobro de siempre.
        if (is_null($third_party_client_id) || $third_party_client_id === '' || $third_party_client_id === 0 || $third_party_client_id === '0') {
            return null;
        }

        // Un tercero sólo tiene sentido en la cuenta de un cliente.
        if ($model_name != 'client') {
            throw ValidationException::withMessages(['cuenta_corriente' => 'Un pago de un tercero se registra sólo en la cuenta corriente de un cliente.']);
        }

        // El tercero no puede ser el mismo cliente de la cuenta.
        if ((int) $third_party_client_id === (int) $model_id) {
            throw ValidationException::withMessages(['cuenta_corriente' => 'El cliente que hizo el pago no puede ser el mismo de la cuenta corriente.']);
        }

        // Cliente de este comercio y no borrado (Client usa SoftDeletes: find() ya lo excluye).
        $tercero = Client::where('user_id', $owner_id)->find((int) $third_party_client_id);

        if (is_null($tercero)) {
            throw ValidationException::withMessages(['cuenta_corriente' => 'El cliente que hizo el pago no existe en este comercio.']);
        }

        return $tercero;
    }

    /**
     * Texto del recibo: quién hizo el pago. Lee la relación con borrados, así que sigue funcionando si el tercero se eliminó.
     *
     * @param \App\Models\CurrentAcount $payment Pago de cuenta corriente.
     * @return string|null Null si el pago no tiene tercero.
     */
    static function receipt_text($payment)
    {
        $tercero = $payment->third_party_client;

        if (is_null($tercero)) {
            return null;
        }

        $texto = 'Pago realizado por '.$tercero->name;

        if (!empty($tercero->cuit)) {
            $texto .= ' (CUIT '.$tercero->cuit.')';
        } elseif (!empty($tercero->dni)) {
            $texto .= ' (DNI '.$tercero->dni.')';
        }

        return $texto;
    }
}
