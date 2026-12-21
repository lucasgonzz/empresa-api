<?php

namespace App\Http\Controllers\Helpers\currentAcount;

use App\Http\Controllers\Helpers\business_units\CuentaPorUnidadHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use Illuminate\Support\Facades\DB;

/**
 * Destino elegido para una nota de crédito de proveedor por importe libre (misión soporte-t250-m82, ticket 250, Arfren).
 *
 * 🔴 POR QUÉ EXISTE. El motor de imputación ya sabe dirigir una nota de crédito a una deuda concreta (`to_pay_id`: lo usan
 * los pagos dirigidos y la devolución de compras) y después sigue FIFO con el sobrante. Pero el punto de entrada de la NC
 * por importe (`CurrentAcountController::notaCredito()`) no le pasaba el destino: la NC entraba a la cola y salda la
 * deuda MÁS VIEJA aunque el usuario tuviera marcada otra compra. Este helper valida lo que el usuario eligió ANTES de
 * escribir y, bajo el candado de la cuenta, vuelve a mirar que siga sirviendo; el motor no se toca.
 *
 * REGLAS (todas devuelven un 422 con `error_destino_nota_credito` y NO escriben nada, nunca caen a FIFO en silencio):
 *  - la extensión `nota_credito_proveedor_a_compra` tiene que estar prendida en el comercio (apagada por defecto);
 *  - sólo cuentas de proveedor (las NC de clientes no cambian);
 *  - la cuenta es del dueño de la sesión y el proveedor del pedido es el de la cuenta;
 *  - el destino existe, es una deuda (debe > 0, sin haber, no provisoria) de ESTA cuenta (eso cubre moneda y proveedor)
 *    y todavía tiene saldo pendiente;
 *  - con unidad de negocio, el destino es de la misma unidad (el motor filtra la cola por unidad pero toma el destino por
 *    `find()`, así que no lo rechazaría solo).
 *
 * Los textos son los del plan (CA7, CA8 y CA9) y los lee la SPA en el `message` del 422: no llevan clave `errors`.
 *
 * IMPORTANTE (PHP 7.4): sin match, str_contains, nullsafe (?->), argumentos nombrados, union types, promoción de
 * constructor, readonly, enum ni #[...].
 */
class NotaCreditoDestinoHelper
{
    /** Slug de la extensión que lo habilita (apagada por defecto). */
    const SLUG = 'nota_credito_proveedor_a_compra';

    /** Códigos de `error_destino_nota_credito`. */
    const EXTENSION_APAGADA = 'extension_apagada';
    const SOLO_PROVEEDORES = 'solo_proveedores';
    const DESTINO_INVALIDO = 'destino_invalido';
    const CUENTA_AJENA = 'cuenta_ajena';
    const SIN_SALDO_PENDIENTE = 'sin_saldo_pendiente';
    const DESTINO_INEXISTENTE = 'destino_inexistente';

    /** Tolerancia para decir que una deuda "ya no tiene saldo". */
    const CENTAVO = 0.005;

    /**
     * El `to_pay_id` que trae el pedido, o null si no vino (ausente, null o vacío: el camino de siempre).
     *
     * @param \Illuminate\Http\Request $request
     * @return mixed  El valor tal cual llegó (todavía sin validar) o null.
     */
    public static function destino_pedido($request)
    {
        $to_pay_id = $request->input('to_pay_id');

        if (is_null($to_pay_id) || $to_pay_id === '') {
            return null;
        }

        return $to_pay_id;
    }

    /**
     * Validación previa, SIN candado y antes de abrir la transacción: nada se escribe si devuelve un motivo.
     *
     * @param \Illuminate\Http\Request $request  Pedido de la NC (`credit_account_id`, `model_name`, `model_id`).
     * @param mixed $to_pay_id  Salida de `destino_pedido()` (no null).
     * @param int $owner_id  Dueño del comercio de la sesión.
     * @param \App\Models\BusinessUnit|null $unidad  Unidad de negocio del pedido, ya validada (null = sin unidad).
     * @return array|null  null si sirve; si no, `['codigo' => ..., 'message' => ...]`.
     * @throws \Illuminate\Validation\ValidationException  422 de la unidad (texto de CuentaPorUnidadHelper) si el destino es de otra.
     */
    public static function motivo_previo($request, $to_pay_id, $owner_id, $unidad)
    {
        // Apagada: un destino no se ignora (si se ignorara, la NC se aplicaría en silencio a la deuda más vieja).
        if (!UserHelper::hasExtencion(self::SLUG)) {
            return self::motivo(self::EXTENSION_APAGADA, 'La opción de aplicar una nota de crédito a la compra elegida no está activada en este comercio. No se registró nada; podés registrarla sin elegir compra.');
        }

        // Las NC de clientes no cambian.
        if ($request->input('model_name') !== 'provider') {
            return self::motivo(self::SOLO_PROVEEDORES, 'Elegir la deuda a la que se aplica la nota de crédito sólo está disponible en la cuenta corriente de un proveedor. No se registró nada.');
        }

        // Un id que no es un entero positivo no puede ser un movimiento.
        if (!self::es_id_valido($to_pay_id)) {
            return self::motivo(self::DESTINO_INVALIDO, self::texto_destino_invalido($to_pay_id));
        }

        // La cuenta es del dueño de la sesión y el proveedor del pedido es el de la cuenta.
        $cuenta = CreditAccount::find((int) $request->input('credit_account_id'));

        if (is_null($cuenta)
            || (int) $cuenta->user_id !== (int) $owner_id
            || $cuenta->model_name !== 'provider'
            || (int) $cuenta->model_id !== (int) $request->input('model_id')) {

            return self::motivo(self::CUENTA_AJENA, 'La cuenta corriente indicada no corresponde a este proveedor. No se registró nada.');
        }

        $destino = CurrentAcount::find((int) $to_pay_id);

        if (is_null($destino)) {
            return self::motivo(self::DESTINO_INEXISTENTE, 'El movimiento elegido ya no existe. No se registró nada.');
        }

        $motivo = self::motivo_del_destino($destino, $cuenta->id);

        if (!is_null($motivo)) {
            return $motivo;
        }

        // Con unidad, el destino tiene que ser de la misma: lanza el 422 de siempre de las cuentas por unidad.
        if (!is_null($unidad)) {
            CuentaPorUnidadHelper::validar_movimientos_dirigidos($owner_id, $unidad, [(int) $destino->id]);
        }

        return null;
    }

    /**
     * Segunda mirada BAJO el candado de la cuenta: relee el destino con `FOR UPDATE` (siempre ve lo último commiteado) y repite
     * estado y saldo pendiente. Entre la validación previa y el candado otra NC o un pago pudo saldarlo.
     *
     * Hay que llamarlo dentro de la transacción y DESPUÉS de `CuentaCorrienteLock::bloquear_duenio()`.
     *
     * @param mixed $to_pay_id  Destino pedido (ya validado por `motivo_previo()`).
     * @param int $credit_account_id  Cuenta de la NC.
     * @return array|null  null si sigue sirviendo; si no, `['codigo' => ..., 'message' => ...]`.
     */
    public static function motivo_bajo_candado($to_pay_id, $credit_account_id)
    {
        $destino = CurrentAcount::where('id', (int) $to_pay_id)->lockForUpdate()->first();

        if (is_null($destino)) {
            return self::motivo(self::DESTINO_INEXISTENTE, 'El movimiento elegido ya no existe. No se registró nada.');
        }

        return self::motivo_del_destino($destino, $credit_account_id);
    }

    /**
     * Resumen del destino que va en la respuesta 201: cuánto de la NC fue a la compra elegida y cuánto siguió FIFO o quedó a favor.
     *
     * @param int $to_pay_id  Destino.
     * @param \App\Models\CurrentAcount $nota_credito  La NC ya imputada.
     * @return array  `['id', 'detalle', 'aplicado', 'remanente']`.
     */
    public static function resumen_del_destino($to_pay_id, $nota_credito)
    {
        $destino = CurrentAcount::find((int) $to_pay_id);

        // Lo que la NC imputó a ESTE destino (suma de las filas de `pagado_por` de la pareja destino-NC).
        $aplicado = round((float) DB::table('pagado_por')
            ->where('debe_id', (int) $to_pay_id)
            ->where('haber_id', (int) $nota_credito->id)
            ->sum('pagado'), 2);

        // El resto de la NC siguió a las demás deudas (FIFO) o quedó a favor.
        $remanente = round(max(0, (float) $nota_credito->haber - $aplicado), 2);

        return [
            'id'        => (int) $to_pay_id,
            'detalle'   => is_null($destino) ? null : $destino->detalle,
            'aplicado'  => $aplicado,
            'remanente' => $remanente,
        ];
    }

    /**
     * Reglas del movimiento elegido, comunes a la validación previa y a la de bajo el candado.
     *
     * @param \App\Models\CurrentAcount $destino
     * @param int $credit_account_id  Cuenta de la NC: el destino tiene que ser de ella (eso cubre la moneda y el proveedor).
     * @return array|null
     */
    protected static function motivo_del_destino($destino, $credit_account_id)
    {
        // Tiene que ser una deuda (debe > 0, sin haber, no provisoria) de ESTA cuenta.
        $es_deuda = (int) $destino->credit_account_id === (int) $credit_account_id
            && !is_null($destino->debe)
            && (float) $destino->debe > 0
            && is_null($destino->haber)
            && empty($destino->is_provisorio)
            && in_array($destino->status, ['sin_pagar', 'pagandose', 'pagado'], true);

        if (!$es_deuda) {
            return self::motivo(self::DESTINO_INVALIDO, self::texto_destino_invalido($destino->id));
        }

        // Y tiene que quedarle saldo por pagar.
        $pendiente = (float) $destino->debe - (float) $destino->pagandose;

        if ($destino->status === 'pagado' || $pendiente <= self::CENTAVO) {
            return self::motivo(self::SIN_SALDO_PENDIENTE, 'La '.$destino->detalle.' ya no tiene saldo pendiente. No se registró nada: elegí otra compra o registrala sin elegir compra.');
        }

        return null;
    }

    /**
     * Un id es válido si es un entero positivo (número o texto de dígitos).
     *
     * @param mixed $valor
     * @return bool
     */
    protected static function es_id_valido($valor)
    {
        return is_scalar($valor) && !is_bool($valor) && preg_match('/^[1-9][0-9]*$/', (string) $valor) === 1;
    }

    /**
     * Texto del 422 de un movimiento que no es una deuda pendiente de la cuenta.
     *
     * @param mixed $id  Id del movimiento, o lo que llegó si ni siquiera es un id.
     * @return string
     */
    protected static function texto_destino_invalido($id)
    {
        $nombre = self::es_id_valido($id) ? '#'.$id : 'elegido';

        return 'El movimiento '.$nombre.' no es una deuda pendiente de esta cuenta corriente (puede ser de otra moneda, de otro proveedor, un pago o un movimiento provisorio). No se registró nada.';
    }

    /**
     * Arma el motivo que devuelven las validaciones.
     *
     * @param string $codigo  Uno de los códigos de `error_destino_nota_credito`.
     * @param string $message  Texto para el usuario.
     * @return array
     */
    protected static function motivo($codigo, $message)
    {
        return ['codigo' => $codigo, 'message' => $message];
    }
}
