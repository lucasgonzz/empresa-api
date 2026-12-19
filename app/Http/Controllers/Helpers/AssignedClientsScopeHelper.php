<?php

namespace App\Http\Controllers\Helpers;

use App\Models\Client;
use App\Models\CreditAccount;
use App\Models\CurrentAcount;
use App\Models\Seller;
use Illuminate\Support\Facades\DB;

/**
 * Consulta de cuentas corrientes limitada a los clientes asignados al vendedor
 * (misión soporte-t241-m78, ticket de soporte #241).
 *
 * Es LA regla, en un solo lugar. Un empleado queda «limitado» sólo si se cumplen las cuatro cosas:
 *   1. es empleado (`owner_id` no vacío);
 *   2. no tiene «Acceso de administrador» (`admin_access`; equivale al dueño en todo el sistema);
 *   3. la fila del dueño tiene prendida la opción `users.assigned_clients_scope_enabled` (apagada por defecto);
 *   4. el empleado tiene guardado el permiso `client.index.only_assigned`.
 *
 * Limitado, el empleado sólo ve los clientes cuyo vendedor (`clients.seller_id`) es el de su «Perfil de Vendedor»
 * (`users.seller_id`), sólo lee sus saldos y movimientos y no puede cobrar, editar ni ajustar nada. Un perfil vacío,
 * borrado o de otro comercio no habilita acceso general: la lista queda vacía.
 *
 * Con la opción apagada, para el dueño y para cualquier empleado no limitado, `is_limited()` es false y TODOS los
 * métodos de esta clase devuelven la consulta intacta / true / null: los controladores no agregan ningún chequeo
 * nuevo para ellos. Sin caché por proceso: la opción y los permisos se leen de la base en cada llamada.
 */
class AssignedClientsScopeHelper
{
    /** Slug del permiso que limita al empleado. */
    const PERMISSION_SLUG = 'client.index.only_assigned';

    /** Columna de la opción por negocio, en la fila del dueño. */
    const OPTION_COLUMN = 'assigned_clients_scope_enabled';

    /** Mensaje del 403 de toda escritura del empleado limitado. */
    const MENSAJE_SOLO_LECTURA = 'Tu usuario sólo puede consultar las cuentas corrientes de tus clientes asignados.';

    /**
     * Permisos guardados que la sesión del limitado NO recibe (los de escribir sobre clientes y planes de pago).
     * `client.store` se conserva a propósito: el alta de un cliente desde Vender es parte del flujo de venta.
     */
    const PERMISSIONS_REMOVED_FROM_SESSION = [
        'client.update',
        'client.delete',
        'client.excel.import',
        'client.excel.export',
        'payment_plan.store',
        'payment_plan.update',
    ];

    /**
     * Lista blanca de columnas de identificación de `clients` que el limitado puede usar para buscar, filtrar y
     * ordenar en el catálogo de selección (ninguna es de saldo). Se compara exacta, sin normalizar.
     */
    const CATALOG_COLUMNS = [
        'id', 'num', 'name', 'email', 'phone', 'address', 'cuil', 'cuit', 'dni', 'razon_social', 'description',
        'link_google_maps', 'iva_condition_id', 'price_type_id', 'location_id', 'address_id', 'provincia_id',
        'seller_id', 'status', 'created_at', 'updated_at',
    ];

    /**
     * ¿El empleado está limitado a sus clientes asignados?
     *
     * @param  \App\Models\User|null  $employee  null = el usuario de la sesión (`UserHelper::user(false)`).
     * @return bool  Dueño, sin sesión, administrador, opción apagada o sin el permiso => false.
     */
    public static function is_limited($employee = null)
    {
        $employee = self::resolve_employee($employee);

        // Sin usuario o dueño (sin `owner_id`): nunca limitado.
        if (is_null($employee) || empty($employee->owner_id)) {
            return false;
        }

        // «Acceso de administrador» equivale al dueño en todo el sistema (decisión P2): no queda limitado.
        if (!empty($employee->admin_access)) {
            return false;
        }

        // La opción vive en la fila del dueño; se lee de la base, sin caché.
        $option_enabled = (int) DB::table('users')->where('id', $employee->owner_id)->value(self::OPTION_COLUMN);

        if ($option_enabled !== 1) {
            return false;
        }

        return DB::table('permission_empresa_user')
            ->join('permission_empresas', 'permission_empresas.id', '=', 'permission_empresa_user.permission_empresa_id')
            ->where('permission_empresa_user.user_id', $employee->id)
            ->where('permission_empresas.slug', self::PERMISSION_SLUG)
            ->exists();
    }

    /**
     * El vendedor asignado al empleado: su «Perfil de Vendedor», sólo si existe y es del comercio del dueño.
     *
     * @param  \App\Models\User|null  $employee  null = el usuario de la sesión.
     * @return int|null  null si no tiene perfil, el vendedor fue borrado o es de otro comercio.
     */
    public static function assigned_seller_id($employee = null)
    {
        $employee = self::resolve_employee($employee);

        if (is_null($employee) || (int) $employee->seller_id <= 0) {
            return null;
        }

        $owner_id = $employee->owner_id ? $employee->owner_id : $employee->id;

        $seller = Seller::where('id', (int) $employee->seller_id)->where('user_id', $owner_id)->first();

        return $seller ? (int) $seller->id : null;
    }

    /**
     * Acota una consulta sobre `clients` a los clientes del vendedor del empleado limitado.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  La misma consulta (intacta si no está limitado).
     */
    public static function scope_clients($query)
    {
        if (!self::is_limited()) {
            return $query;
        }

        $seller_id = self::assigned_seller_id();

        // Sin vendedor válido: nada (una asignación vacía no habilita acceso general).
        if (is_null($seller_id)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('clients.seller_id', $seller_id);
    }

    /**
     * Subconsulta con los ids de los clientes visibles para el empleado limitado (del dueño y de su vendedor).
     * Sólo tiene sentido llamarla estando limitado.
     *
     * @return \Illuminate\Database\Query\Builder
     */
    public static function assigned_client_ids_query()
    {
        $employee = self::resolve_employee(null);
        $owner_id = $employee && $employee->owner_id ? $employee->owner_id : ($employee ? $employee->id : 0);
        $seller_id = self::assigned_seller_id();

        $query = DB::table('clients')->select('clients.id')->where('clients.user_id', $owner_id);

        // Sin vendedor válido la subconsulta no devuelve ningún cliente.
        if (is_null($seller_id)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('clients.seller_id', $seller_id);
    }

    /**
     * Acota los movimientos de cuenta corriente: los de clientes sólo si son de los asignados; los que no tienen
     * cliente (proveedores) no cambian, no son del alcance.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     */
    public static function scope_current_acounts($query)
    {
        if (!self::is_limited()) {
            return $query;
        }

        $assigned_ids = self::assigned_client_ids_query();

        return $query->where(function ($inner) use ($assigned_ids) {
            $inner->whereNull('current_acounts.client_id')
                  ->orWhereIn('current_acounts.client_id', $assigned_ids);
        });
    }

    /**
     * Acota las cuentas corrientes: las de clientes sólo si son de los asignados; las de proveedores no cambian.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     */
    public static function scope_credit_accounts($query)
    {
        if (!self::is_limited()) {
            return $query;
        }

        $assigned_ids = self::assigned_client_ids_query();

        return $query->where(function ($inner) use ($assigned_ids) {
            $inner->where('credit_accounts.model_name', '<>', 'client')
                  ->orWhereIn('credit_accounts.model_id', $assigned_ids);
        });
    }

    /**
     * ¿Puede el usuario de la sesión ver a este cliente?
     *
     * @param  int|string|null  $client_id
     * @return bool  No limitado => true siempre (no agrega ningún chequeo nuevo).
     */
    public static function can_see_client($client_id)
    {
        if (!self::is_limited()) {
            return true;
        }

        return self::assigned_client_ids_query()->where('clients.id', (int) $client_id)->exists();
    }

    /**
     * ¿Puede el usuario de la sesión ver esta cuenta corriente?
     *
     * @param  int|string|null  $credit_account_id
     * @return bool  No limitado => true. Cuenta inexistente o de proveedor => true (que decida el flujo de hoy).
     */
    public static function can_see_credit_account($credit_account_id)
    {
        if (!self::is_limited()) {
            return true;
        }

        $credit_account = CreditAccount::find($credit_account_id);

        if (is_null($credit_account) || $credit_account->model_name !== 'client') {
            return true;
        }

        return self::can_see_client($credit_account->model_id);
    }

    /**
     * ¿Puede el usuario de la sesión ver este movimiento de cuenta corriente?
     *
     * @param  int|string|null  $current_acount_id
     * @return bool  No limitado => true. Movimiento inexistente o sin cliente (proveedor) => true.
     */
    public static function can_see_current_acount($current_acount_id)
    {
        if (!self::is_limited()) {
            return true;
        }

        $current_acount = CurrentAcount::find($current_acount_id);

        if (is_null($current_acount) || empty($current_acount->client_id)) {
            return true;
        }

        return self::can_see_client($current_acount->client_id);
    }

    /**
     * Respuesta 403 de toda escritura del empleado limitado. Se llama en la primera línea del método, antes de
     * tocar la base.
     *
     * @return \Illuminate\Http\JsonResponse|null  null si no está limitado (el método sigue como hoy).
     */
    public static function deny_write_response()
    {
        if (!self::is_limited()) {
            return null;
        }

        return response()->json(['message' => self::MENSAJE_SOLO_LECTURA], 403);
    }

    /**
     * Respuesta 404 «no encontrado» de una lectura ajena (misma respuesta que un id inexistente).
     *
     * @param  string  $message
     * @return \Illuminate\Http\JsonResponse
     */
    public static function not_found_response($message = 'No encontrado.')
    {
        return response()->json(['message' => $message], 404);
    }

    /**
     * En un catálogo de selección (Vender, Presupuestos) el limitado ve a todos los clientes como hoy, pero sin los
     * saldos de los que no tiene asignados: `saldo`, `saldo_pesos` y `saldo_dolares` en null, `credit_accounts`
     * vacío y `tiene_acopio_pendiente` en null (si la página lo trae). Los asignados quedan intactos. Modifica los modelos en el lugar.
     *
     * @param  \Illuminate\Support\Collection|\Illuminate\Contracts\Pagination\Paginator|array  $clients
     * @return \Illuminate\Support\Collection|\Illuminate\Contracts\Pagination\Paginator|array  Lo mismo que entró.
     */
    public static function strip_foreign_balances($clients)
    {
        if (!self::is_limited()) {
            return $clients;
        }

        $items = $clients instanceof \Illuminate\Contracts\Pagination\Paginator
            ? $clients->getCollection()
            : collect($clients);

        $ids = $items->pluck('id')->filter()->values()->all();

        // Ids visibles de entre los de la página (una sola consulta).
        $visible_ids = [];

        if (count($ids)) {
            $visible_ids = self::assigned_client_ids_query()->whereIn('clients.id', $ids)->pluck('id')->map(function ($id) {
                return (int) $id;
            })->all();
        }

        foreach ($items as $client) {
            if (!($client instanceof Client) || in_array((int) $client->id, $visible_ids, true)) {
                continue;
            }

            $client->saldo = null;
            $client->saldo_pesos = null;
            $client->saldo_dolares = null;
            $client->setRelation('credit_accounts', collect());

            // El acopio pendiente (dato de ventas del cliente) tampoco se revela: null, que la SPA no toma por true.
            if (array_key_exists('tiene_acopio_pendiente', $client->getAttributes())) {
                $client->tiene_acopio_pendiente = null;
            }
        }

        return $clients;
    }

    /**
     * Los permisos que recibe la sesión del empleado (payload de `GET api/user` y del login). Nunca se guardan.
     * Limitado: se agrega `client.index` (la fila real del catálogo) y se quitan los de escribir sobre clientes.
     *
     * @param  \App\Models\User  $employee
     * @return \Illuminate\Support\Collection|null  null si no está limitado (el payload queda idéntico al de hoy).
     */
    public static function effective_permissions_for_session($employee)
    {
        if (!self::is_limited($employee)) {
            return null;
        }

        $permissions = $employee->permissions;

        if (is_null($permissions)) {
            $permissions = collect();
        }

        $permissions = $permissions->reject(function ($permission) {
            return in_array($permission->slug, self::PERMISSIONS_REMOVED_FROM_SESSION, true);
        });

        if (!$permissions->contains('slug', 'client.index')) {
            $client_index = \App\Models\PermissionEmpresa::where('slug', 'client.index')->first();

            if ($client_index) {
                $permissions->push($client_index);
            }
        }

        return $permissions->values();
    }

    /**
     * ¿Es uno de los modelos genéricos (por nombre en la URL) que esta regla cubre?
     *
     * @param  string|null  $model_name  `client`, `current_acount`, `credit_account` o su clase (`App\Models\Client`…).
     * @return bool
     */
    public static function is_generic_model_in_scope($model_name)
    {
        $short = strtolower((string) $model_name);

        if (strpos($short, '\\') !== false) {
            $short = strtolower(substr($short, strrpos($short, '\\') + 1));
        }

        // `CurrentAcount`, `current_acount` y `current-acount`: se compara sin guiones.
        $short = str_replace(['_', '-'], '', $short);

        return in_array($short, ['client', 'currentacount', 'creditaccount'], true);
    }

    /**
     * ¿La columna es de identificación de `clients` (lista blanca)? Comparación EXACTA: sensible a mayúsculas y sin
     * normalizar, así que `SALDO_PESOS` o `saldo_pesos` no pasan.
     *
     * @param  mixed  $column
     * @return bool
     */
    public static function is_catalog_column($column)
    {
        return is_string($column) && in_array($column, self::CATALOG_COLUMNS, true);
    }

    /**
     * En el catálogo de selección de clientes del limitado deja sólo los criterios de identificación: strings de la
     * lista blanca y arrays con `key` string de la lista blanca (que no sean de tipo `images`). Descarta todo lo
     * demás (relaciones, claves no string, saldos). Quien no está limitado recibe la lista intacta.
     *
     * @param  mixed  $criteria  Lista de criterios; cualquier cosa que no sea array vuelve igual.
     * @return mixed
     */
    public static function only_identification_criteria($criteria)
    {
        if (!is_array($criteria) || !self::is_limited()) {
            return $criteria;
        }

        $kept = [];

        foreach ($criteria as $criterion) {
            if (is_string($criterion)) {
                if (self::is_catalog_column($criterion)) {
                    $kept[] = $criterion;
                }

                continue;
            }

            if (is_array($criterion)
                && isset($criterion['key'])
                && self::is_catalog_column($criterion['key'])
                && (!isset($criterion['type']) || $criterion['type'] !== 'images')) {
                $kept[] = $criterion;
            }
        }

        return $kept;
    }

    /**
     * Acota una consulta de un modelo genérico (por su clase) a lo que el empleado limitado puede ver. Sólo actúa
     * sobre `Client`, `CurrentAcount` y `CreditAccount`; con cualquier otro modelo, o sin estar limitado, devuelve la
     * consulta intacta.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  string                                    $model_class  Clase con namespace (`GeneralHelper::getModelName()`).
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public static function scope_for_model($query, $model_class)
    {
        if ($model_class === Client::class) {
            return self::scope_clients($query);
        }

        if ($model_class === CurrentAcount::class) {
            return self::scope_current_acounts($query);
        }

        if ($model_class === CreditAccount::class) {
            return self::scope_credit_accounts($query);
        }

        return $query;
    }

    /**
     * El usuario a evaluar: el pedido o, si es null, el de la sesión sin pasar al dueño.
     *
     * @param  \App\Models\User|null  $employee
     * @return \App\Models\User|null
     */
    private static function resolve_employee($employee)
    {
        if (!is_null($employee)) {
            return $employee;
        }

        return UserHelper::user(false);
    }
}
