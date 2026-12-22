<?php

namespace App\Http\Controllers\Helpers\caja;

use App\Exceptions\OperacionDeCajaInvalidaException;
use App\Models\Caja;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Regla ÚNICA de «quién ve y quién usa una caja» (misión cajas-permisos-claros, ticket 167 de Trama).
 *
 * Hasta esta misión la regla vivía sólo en la SPA (`Caja.vue`) y el servidor entregaba todas las cajas
 * del dueño, con saldos, aperturas y movimientos, a cualquier empleado; además el buscador de Tesorería
 * la esquivaba. Ahora la regla se aplica acá, en el servidor, y la SPA la usa sólo para mostrarla.
 *
 * Hay dos listas por caja, con dos significados distintos:
 *  - `treasury_users` (tabla `caja_treasury_user`): quiénes VEN la caja en Tesorería.
 *  - `users` (tabla `caja_user`): quiénes la USAN en Vender.
 *
 * Regla de Tesorería (NO cambia de significado respecto de lo que ya hacía la SPA):
 *  1. Dueño o empleado con `admin_access`: ve todas.
 *  2. Si `treasury_users` tiene gente: sólo ellos.
 *  3. Si no, y `users` tiene gente: sólo ellos (herencia de la lista de Vender).
 *  4. Si las dos están vacías: la ven todos.
 *
 * Regla de Vender: administrador → opera todas; `users` con gente → sólo ellos; vacía → todos.
 */
class CajaVisibilidadHelper
{
    /** El origen de la regla cuando manda la lista propia de Tesorería. */
    const ORIGEN_LISTA_TESORERIA = 'lista_tesoreria';

    /** El origen de la regla cuando la lista de Tesorería está vacía y se hereda la de Vender. */
    const ORIGEN_LISTA_VENDER = 'lista_vender';

    /** El origen de la regla cuando las dos listas están vacías (la ven todos). */
    const ORIGEN_TODOS = 'todos';

    /** Mensaje (403) cuando el actor no ve en Tesorería una caja que quiso operar; `%s` = nombres entre «». */
    const MENSAJE_CAJA_NO_OPERABLE = 'No tenés permiso para operar la caja %s. Pedile al dueño que te agregue en «Quiénes la ven en Tesorería» de esa caja.';

    /** Mensaje (422) cuando la caja no existe en la cuenta del dueño (inexistente o de otro dueño). */
    const MENSAJE_CAJA_INEXISTENTE = 'La caja N° %s no existe en tu cuenta. Actualizá la pantalla y elegí otra.';

    /** Mensaje (422) cuando el importe de una transferencia hacia una caja receptora no es un número mayor a cero. */
    const MENSAJE_IMPORTE_INVALIDO = 'El importe de la transferencia tiene que ser mayor a cero.';

    /** Mensaje (422) cuando origen y destino tienen monedas distintas; los `%s` son los nombres entre «». */
    const MENSAJE_MONEDAS_DISTINTAS = 'No se puede transferir de %s a %s: son cajas de monedas distintas.';

    /** Mensaje (422) cuando falta una punta de la transferencia o su id no es un entero válido. */
    const MENSAJE_CAJAS_DE_TRANSFERENCIA = 'Elegí la caja de origen y la de destino.';

    /**
     * ¿El usuario es administrador a estos efectos? El dueño (sin `owner_id`) o un empleado con
     * `admin_access`. Es la misma noción que `is_admin` en la SPA.
     *
     * @param \App\Models\User $user Usuario autenticado (no el dueño resuelto).
     * @return bool
     */
    public static function es_admin(User $user)
    {
        return is_null($user->owner_id) || (bool) $user->admin_access;
    }

    /**
     * ¿El usuario ve la caja en Tesorería (listado, saldo, aperturas y movimientos)?
     *
     * @param \App\Models\Caja $caja
     * @param \App\Models\User $user
     * @return bool
     */
    public static function ve_en_tesoreria(Caja $caja, User $user)
    {
        if (self::es_admin($user)) {
            return true;
        }

        $ids_tesoreria = self::ids_de_lista($caja, 'treasury_users');

        if (count($ids_tesoreria) > 0) {
            return in_array((int) $user->id, $ids_tesoreria, true);
        }

        $ids_vender = self::ids_de_lista($caja, 'users');

        if (count($ids_vender) > 0) {
            return in_array((int) $user->id, $ids_vender, true);
        }

        return true;
    }

    /**
     * ¿El usuario puede usar la caja en Vender?
     *
     * @param \App\Models\Caja $caja
     * @param \App\Models\User $user
     * @return bool
     */
    public static function opera_en_vender(Caja $caja, User $user)
    {
        if (self::es_admin($user)) {
            return true;
        }

        $ids_vender = self::ids_de_lista($caja, 'users');

        if (count($ids_vender) > 0) {
            return in_array((int) $user->id, $ids_vender, true);
        }

        return true;
    }

    /**
     * De dónde sale la visibilidad de la caja en Tesorería, para mostrarla explícita en la SPA.
     *
     * @param \App\Models\Caja $caja
     * @return string `lista_tesoreria` | `lista_vender` | `todos`.
     */
    public static function origen_tesoreria(Caja $caja)
    {
        if (count(self::ids_de_lista($caja, 'treasury_users')) > 0) {
            return self::ORIGEN_LISTA_TESORERIA;
        }

        if (count(self::ids_de_lista($caja, 'users')) > 0) {
            return self::ORIGEN_LISTA_VENDER;
        }

        return self::ORIGEN_TODOS;
    }

    /**
     * Suma a una caja (modelo ya cargado) los tres campos de visibilidad para el usuario dado y, si
     * no la ve en Tesorería y no es administrador, anula sus saldos (ni siquiera se calculan).
     *
     * Los campos son NUEVOS y opcionales: una SPA vieja los ignora. `saldo` sigue existiendo, en null
     * sólo para cajas ajenas de empleados no administradores.
     *
     * @param \App\Models\Caja $caja
     * @param \App\Models\User $user
     * @return bool true si la ve en Tesorería (hay que calcular los saldos), false si no.
     */
    public static function marcar(Caja $caja, User $user)
    {
        $ve = self::ve_en_tesoreria($caja, $user);

        $caja->ve_en_tesoreria = $ve;
        $caja->opera_en_vender = self::opera_en_vender($caja, $user);
        $caja->origen_visibilidad_tesoreria = self::origen_tesoreria($caja);

        if (!$ve) {
            $caja->saldo = null;
            $caja->saldo_contable = null;
            $caja->saldo_disponible = null;
            $caja->saldo_a_liquidar = null;
        }

        return $ve;
    }

    /**
     * Acota una query de cajas a las que el usuario ve en Tesorería (misma regla, en SQL). Al
     * administrador no se le toca la query. Es lo que cierra el buscador de Tesorería.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Query sobre `Caja`.
     * @param \App\Models\User $user
     * @return \Illuminate\Database\Eloquent\Builder La misma query, acotada.
     */
    public static function acotar_a_tesoreria($query, User $user)
    {
        if (self::es_admin($user)) {
            return $query;
        }

        $user_id = (int) $user->id;

        return $query->where(function ($q) use ($user_id) {
            $q->whereHas('treasury_users', function ($sub) use ($user_id) {
                $sub->where('users.id', $user_id);
            })->orWhere(function ($sin_lista_propia) use ($user_id) {
                $sin_lista_propia->doesntHave('treasury_users')
                    ->where(function ($heredada) use ($user_id) {
                        $heredada->whereHas('users', function ($sub) use ($user_id) {
                            $sub->where('users.id', $user_id);
                        })->orDoesntHave('users');
                    });
            });
        });
    }

    /**
     * Prevalida, ANTES de escribir nada, que las cajas de una operación existan en la cuenta del dueño
     * y que el actor las vea en Tesorería (misión soporte-t249-m81: la regla vivía sólo en el listado y
     * cada endpoint que recibe un id de caja la esquivaba).
     *
     * - Una caja que no es del dueño (inexistente o de otro dueño) da 422 para TODOS, también el dueño.
     * - Una caja que el actor no ve en Tesorería da 403 (sólo si hay un empleado no administrador
     *   autenticado; sin usuario o con administrador no se chequea visibilidad: operaciones
     *   automáticas, asistente IA y semillas siguen igual).
     * No escribe ni bloquea filas: el lock y la apertura vigente siguen en validar_cajas_para_operacion.
     *
     * @param array $caja_ids Ids de caja de la operación (se normalizan: enteros, sin ceros ni repetidos).
     * @param int $owner_id Id del dueño de la cuenta.
     * @param \App\Models\User|null $auth_user Actor autenticado (null si no hay).
     * @param bool $ignorar_inexistentes false (por defecto) para ids que vienen del PEDIDO (alta): una caja que no es
     *     del dueño da 422. true para ids de registros YA GUARDADOS (show/update/destroy de un gasto o una transferencia):
     *     una caja que ya no existe (se borró después) no bloquea a nadie; se ignora y sólo cuentan las existentes.
     * @return void
     * @throws \App\Exceptions\OperacionDeCajaInvalidaException 422 o 403 con mensaje accionable.
     */
    public static function validar_cajas_de_tesoreria(array $caja_ids, $owner_id, $auth_user, $ignorar_inexistentes = false)
    {
        // Ids normalizados: enteros positivos, únicos y en orden de aparición.
        $ids = [];

        foreach ($caja_ids as $caja_id) {
            $caja_id = (int) $caja_id;

            if ($caja_id > 0 && !in_array($caja_id, $ids, true)) {
                $ids[] = $caja_id;
            }
        }

        if (count($ids) === 0) {
            return;
        }

        // Cajas que sí son del dueño, indexadas por id (con sus listas para la regla de visibilidad).
        $cajas = Caja::where('user_id', $owner_id)->whereIn('id', $ids)
            ->with('treasury_users', 'users')->get()->keyBy('id');

        foreach ($ids as $caja_id) {
            if (!$cajas->has($caja_id) && !$ignorar_inexistentes) {
                $mensaje = sprintf(self::MENSAJE_CAJA_INEXISTENTE, $caja_id);
                self::rechazar($mensaje, 422, []);
            }
        }

        if (is_null($auth_user) || self::es_admin($auth_user)) {
            return;
        }

        // Cajas del pedido que el empleado no ve en Tesorería.
        $no_permitidas = [];
        $nombres = [];

        foreach ($ids as $caja_id) {
            $caja = $cajas->get($caja_id);

            // Caja borrada de un registro ya guardado: no hay nada que ver ni que proteger.
            if (is_null($caja)) {
                continue;
            }

            if (!self::ve_en_tesoreria($caja, $auth_user)) {
                $no_permitidas[] = (int) $caja->id;
                $nombres[] = '«' . $caja->name . '»';
            }
        }

        if (count($no_permitidas) > 0) {
            $mensaje = sprintf(self::MENSAJE_CAJA_NO_OPERABLE, implode(', ', $nombres));
            self::rechazar($mensaje, 403, ['cajas_no_permitidas' => $no_permitidas]);
        }
    }

    /**
     * Exige un permiso de operación a un empleado no administrador (ronda 2, H1). Dueño, administrador y llamadas
     * sin usuario autenticado (automáticos) pasan siempre. Lanza el 403 ANTES de que el llamador valide cajas o escriba.
     *
     * @param \App\Models\User|null $auth_user Actor autenticado.
     * @param string $slug Permiso (p. ej. `expense.store`).
     * @param string $accion Acción en infinitivo para el mensaje (p. ej. «crear gastos»).
     * @return void
     * @throws \App\Exceptions\OperacionDeCajaInvalidaException 403 «No tenés permiso para <acción>. Pedíselo al dueño.»
     */
    public static function exigir_permiso_de_operacion($auth_user, $slug, $accion)
    {
        if (is_null($auth_user) || self::es_admin($auth_user)) {
            return;
        }

        if (!$auth_user->permissions->contains('slug', $slug)) {
            self::rechazar('No tenés permiso para ' . $accion . '. Pedíselo al dueño.', 403, []);
        }
    }

    /**
     * Respuesta de rechazo para una acción sobre UNA caja por id (ronda 2, H2): 404 si la caja no es del dueño
     * (inexistente o de otro dueño) y 403 si hay un empleado no administrador que no la ve en Tesorería.
     *
     * @param int|string $caja_id Id de la caja de la ruta.
     * @param int $owner_id Id del dueño de la cuenta.
     * @param \App\Models\User|null $auth_user Actor autenticado.
     * @return \Illuminate\Http\JsonResponse|null El rechazo, o null si puede seguir.
     */
    public static function rechazo_de_caja_por_id($caja_id, $owner_id, $auth_user)
    {
        $caja = Caja::where('id', (int) $caja_id)->where('user_id', $owner_id)->withAll()->first();

        if (is_null($caja)) {
            return response()->json(['message' => 'La caja no existe en tu cuenta. Actualizá la pantalla y elegí otra.'], 404);
        }

        if (!is_null($auth_user) && !self::ve_en_tesoreria($caja, $auth_user)) {
            return response()->json(['message' => \App\Http\Controllers\AperturaCajaController::MENSAJE_CAJA_NO_VISIBLE], 403);
        }

        return null;
    }

    /**
     * Lanza la excepción de caja inválida con su respuesta propia (el Handler reemplaza el mensaje
     * nativo de ValidationException por uno genérico, así que la respuesta va armada acá).
     *
     * @param string $mensaje Texto para el usuario.
     * @param int $codigo 403 o 422.
     * @param array $extra Campos extra del JSON (p. ej. `cajas_no_permitidas`).
     * @return void
     * @throws \App\Exceptions\OperacionDeCajaInvalidaException
     */
    protected static function rechazar($mensaje, $codigo, array $extra)
    {
        $errores = ['caja_id' => [$mensaje]];
        $excepcion = OperacionDeCajaInvalidaException::withMessages($errores);
        $excepcion->response = response()->json(array_merge(['message' => $mensaje, 'errors' => $errores], $extra), $codigo);
        throw $excepcion;
    }

    /**
     * Ids de las cajas que el usuario ve en Tesorería dentro de la cuenta del dueño.
     *
     * @param int $owner_id Id del dueño.
     * @param \App\Models\User|null $auth_user Actor autenticado.
     * @return int[]|null null si no hay que acotar (sin usuario o administrador).
     */
    public static function ids_visibles_en_tesoreria($owner_id, $auth_user)
    {
        if (is_null($auth_user) || self::es_admin($auth_user)) {
            return null;
        }

        $ids = self::acotar_a_tesoreria(Caja::where('user_id', $owner_id), $auth_user)->pluck('id')->all();

        return array_map('intval', $ids);
    }

    /**
     * Acota una query de gastos: oculta los que tienen alguna caja (en el desglose o en `expenses.caja_id`)
     * que el actor no ve en Tesorería. Un gasto sin caja sigue visible.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Query sobre `Expense` (tabla `expenses`).
     * @param int $owner_id Id del dueño.
     * @param \App\Models\User|null $auth_user Actor autenticado.
     * @return \Illuminate\Database\Eloquent\Builder La misma query, acotada (intacta si no hay que acotar).
     */
    public static function acotar_gastos_a_tesoreria($query, $owner_id, $auth_user)
    {
        $visibles = self::ids_visibles_en_tesoreria($owner_id, $auth_user);

        if (is_null($visibles)) {
            return $query;
        }

        // Ningún gasto con una fila de desglose en caja no visible.
        $query->whereNotExists(function ($sub) use ($visibles) {
            $sub->select(DB::raw(1))
                ->from('expense_current_acount_payment_method as pivot_tes')
                ->whereColumn('pivot_tes.expense_id', 'expenses.id')
                ->where('pivot_tes.caja_id', '>', 0);

            if (count($visibles) > 0) {
                $sub->whereNotIn('pivot_tes.caja_id', $visibles);
            }
        });

        // La caja propia de la fila (gastos viejos) sin caja o visible.
        return $query->where(function ($q) use ($visibles) {
            $q->whereNull('expenses.caja_id')->orWhere('expenses.caja_id', 0);

            if (count($visibles) > 0) {
                $q->orWhereIn('expenses.caja_id', $visibles);
            }
        });
    }

    /**
     * ¿La caja es «receptora» para este actor? Es decir: está marcada para recibir transferencias de empleados
     * y el actor es un empleado NO administrador que no la ve en Tesorería. Para esa combinación (y sólo esa) el
     * destino de una transferencia se acepta aunque no la vea. Dueño, administradores y empleados que ya la ven
     * siguen por el camino general. No cambia `ve_en_tesoreria`: la caja sigue rechazada para todo lo demás.
     *
     * @param \App\Models\Caja $caja Caja con `treasury_users` y `users` cargadas.
     * @param \App\Models\User $user Actor autenticado.
     * @return bool
     */
    public static function es_receptora_para(Caja $caja, User $user)
    {
        return !self::es_admin($user)
            && (bool) $caja->recibe_transferencias_de_empleados
            && !self::ve_en_tesoreria($caja, $user);
    }

    /**
     * Prevalidación del alta de una transferencia entre cajas. Reemplaza a `validar_cajas_de_tesoreria` en
     * `MovimientoEntreCajaController@store`.
     *
     * Camino general (idéntico al de siempre): sin usuario, administrador, destino que no es receptora para el actor
     * o destino inexistente en la cuenta. Camino de excepción (sólo si el destino es receptora para el actor):
     * ids enteros exactos, origen del dueño y visible, origen distinto de destino, importe mayor a cero y misma
     * moneda. Todo antes de la transacción y de cualquier escritura.
     *
     * @param mixed $from_caja_id Id de la caja origen tal cual llegó en el pedido.
     * @param mixed $to_caja_id Id de la caja destino tal cual llegó en el pedido.
     * @param mixed $amount Importe tal cual llegó en el pedido.
     * @param int $owner_id Id del dueño de la cuenta.
     * @param \App\Models\User|null $auth_user Actor autenticado (null si no hay).
     * @return void
     * @throws \App\Exceptions\OperacionDeCajaInvalidaException 422 o 403 con mensaje accionable.
     */
    public static function validar_cajas_de_transferencia($from_caja_id, $to_caja_id, $amount, $owner_id, $auth_user)
    {
        // a. Sin usuario o administrador: exactamente la validación de siempre.
        if (is_null($auth_user) || self::es_admin($auth_user)) {
            self::validar_cajas_de_tesoreria([$from_caja_id, $to_caja_id], $owner_id, $auth_user);
            return;
        }

        // b. Un id que no es escalar (array, objeto) terminaba en un 500: se rechaza con mensaje claro.
        if (!is_scalar($from_caja_id) || !is_scalar($to_caja_id)) {
            self::rechazar(self::MENSAJE_CAJAS_DE_TRANSFERENCIA, 422, []);
        }

        // c. Si el destino no existe en la cuenta o no es receptora para el actor: camino general.
        $destino = Caja::where('user_id', $owner_id)->where('id', (int) $to_caja_id)
            ->with('treasury_users', 'users')->first();

        if (is_null($destino) || !self::es_receptora_para($destino, $auth_user)) {
            self::validar_cajas_de_tesoreria([$from_caja_id, $to_caja_id], $owner_id, $auth_user);
            return;
        }

        // d. Camino de excepción: ids enteros positivos exactos (nada de "5abc" ni "5.0").
        if (!preg_match('/^[1-9][0-9]*$/', (string) $from_caja_id) || !preg_match('/^[1-9][0-9]*$/', (string) $to_caja_id)) {
            self::rechazar(self::MENSAJE_CAJAS_DE_TRANSFERENCIA, 422, []);
        }

        // El origen tiene que ser del dueño (422) y visible para el actor (403); una receptora no visible como
        // origen da el mismo 403 de siempre: sólo sirve de destino.
        self::validar_cajas_de_tesoreria([$from_caja_id], $owner_id, $auth_user);

        if ((int) $from_caja_id === (int) $to_caja_id) {
            self::rechazar(self::MENSAJE_CAJAS_DE_TRANSFERENCIA, 422, []);
        }

        // Un importe negativo hacia la receptora sería sacar plata de ella.
        if (!is_numeric($amount) || (float) $amount <= 0) {
            self::rechazar(self::MENSAJE_IMPORTE_INVALIDO, 422, []);
        }

        // Misma moneda (una caja sin moneda acepta cualquiera, igual que el selector de la SPA).
        $origen = Caja::where('user_id', $owner_id)->where('id', (int) $from_caja_id)->first();

        if (!is_null($origen) && !empty($origen->moneda_id) && !empty($destino->moneda_id)
            && (int) $origen->moneda_id !== (int) $destino->moneda_id) {
            $mensaje = sprintf(self::MENSAJE_MONEDAS_DISTINTAS, '«' . $origen->name . '»', '«' . $destino->name . '»');
            self::rechazar($mensaje, 422, []);
        }
    }

    /**
     * ¿La transferencia es un envío PROPIO del actor a una caja receptora? Habilita que el empleado vea su
     * comprobante (sólo lectura) aunque no vea el destino. Exige: actor empleado no administrador, que él la haya
     * hecho, en la cuenta del dueño, con origen que ve en Tesorería y destino con la marca encendida.
     *
     * @param \App\Models\MovimientoEntreCaja $movimiento Transferencia ya guardada.
     * @param int $owner_id Id del dueño de la cuenta.
     * @param \App\Models\User|null $auth_user Actor autenticado.
     * @return bool
     */
    public static function es_envio_propio_a_receptora($movimiento, $owner_id, $auth_user)
    {
        if (is_null($auth_user) || self::es_admin($auth_user)) {
            return false;
        }

        if ((int) $movimiento->employee_id !== (int) $auth_user->id || (int) $movimiento->user_id !== (int) $owner_id) {
            return false;
        }

        $origen = Caja::where('user_id', $owner_id)->where('id', $movimiento->from_caja_id)
            ->with('treasury_users', 'users')->first();

        if (is_null($origen) || !self::ve_en_tesoreria($origen, $auth_user)) {
            return false;
        }

        return Caja::where('user_id', $owner_id)->where('id', $movimiento->to_caja_id)
            ->where('recibe_transferencias_de_empleados', 1)->exists();
    }

    /**
     * Acota una query de transferencias entre cajas: sólo las que tienen las DOS puntas visibles, más los envíos
     * propios del actor hacia una caja receptora de transferencias de empleados (aunque no la vea).
     *
     * @param \Illuminate\Database\Eloquent\Builder $query Query sobre `MovimientoEntreCaja`.
     * @param int $owner_id Id del dueño.
     * @param \App\Models\User|null $auth_user Actor autenticado.
     * @return \Illuminate\Database\Eloquent\Builder La misma query, acotada (intacta si no hay que acotar).
     */
    public static function acotar_transferencias_a_tesoreria($query, $owner_id, $auth_user)
    {
        $visibles = self::ids_visibles_en_tesoreria($owner_id, $auth_user);

        if (is_null($visibles)) {
            return $query;
        }

        if (count($visibles) === 0) {
            return $query->whereRaw('1 = 0');
        }

        // Cajas del dueño marcadas como receptoras: el empleado ve sus PROPIOS envíos hacia ellas.
        $receptoras = Caja::where('user_id', $owner_id)->where('recibe_transferencias_de_empleados', 1)
            ->pluck('id')->map(function ($id) {
                return (int) $id;
            })->all();

        // Sin receptoras la consulta queda idéntica a la de siempre (las dos puntas visibles).
        if (count($receptoras) === 0) {
            return $query->whereIn('from_caja_id', $visibles)->whereIn('to_caja_id', $visibles);
        }

        // Origen siempre visible; destino visible, o receptora con un envío del propio actor.
        return $query->whereIn('from_caja_id', $visibles)->where(function ($q) use ($visibles, $receptoras, $auth_user) {
            $q->whereIn('to_caja_id', $visibles)
                ->orWhere(function ($propio) use ($receptoras, $auth_user) {
                    $propio->where('employee_id', $auth_user->id)->whereIn('to_caja_id', $receptoras);
                });
        });
    }

    /**
     * Ids de las cajas que toca un gasto: las del desglose y la propia del gasto (mayores que 0).
     *
     * @param \App\Models\Expense $expense
     * @return int[]
     */
    public static function caja_ids_de_gasto(Expense $expense)
    {
        $ids = DB::table('expense_current_acount_payment_method')
            ->where('expense_id', $expense->id)->where('caja_id', '>', 0)->pluck('caja_id')->all();

        if ((int) $expense->caja_id > 0) {
            $ids[] = $expense->caja_id;
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Ids (enteros) de una de las dos listas de empleados de la caja. Usa la relación ya cargada si
     * está (el `index` trae `withAll()`), si no la consulta.
     *
     * @param \App\Models\Caja $caja
     * @param string $relacion `treasury_users` o `users`.
     * @return int[]
     */
    protected static function ids_de_lista(Caja $caja, $relacion)
    {
        $ids = [];

        foreach ($caja->{$relacion} as $empleado) {
            $ids[] = (int) $empleado->id;
        }

        return $ids;
    }
}
