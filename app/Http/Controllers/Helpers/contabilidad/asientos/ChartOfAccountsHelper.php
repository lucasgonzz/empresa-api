<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos;

use App\Http\Controllers\Helpers\fixed_assets\FixedAssetAccountsHelper;
use App\Http\Controllers\Helpers\import_dispatches\ImportDispatchAccountsHelper;
use App\Models\AccountingAccount;
use App\Models\AccountingAccountRole;
use App\Models\Caja;
use App\Models\ExpenseConcept;
use Illuminate\Support\Facades\DB;

/**
 * Plan de cuentas de cada dueño y "a que cuenta va cada operacion" (mision contabilidad-nucleo, b1).
 *
 * - `seed_if_missing()` siembra el plan por defecto (35 cuentas) y sus roles, de forma idempotente
 *   por (dueño, codigo) y (dueño, rol).
 * - `account_for()` resuelve rol (+ referencia) -> id de cuenta. Si la referencia es una caja o un
 *   concepto de gasto y todavia no tiene cuenta, crea la SUBCUENTA automatica (siguiente codigo libre
 *   del padre) con su fila de rol.
 */
class ChartOfAccountsHelper
{
    /**
     * Plan por defecto: [codigo, nombre, tipo, codigo del padre, imputable, rol].
     *
     * @var array
     */
    const DEFAULT_PLAN = [
        ['1',         'Activo',                                      'asset',     null,        0, null],
        ['1.1',       'Activo corriente',                            'asset',     '1',         0, null],
        ['1.1.01',    'Caja y bancos',                               'asset',     '1.1',       0, null],
        ['1.1.01.01', 'Caja',                                        'asset',     '1.1.01',    1, 'cash'],
        ['1.1.02',    'Valores a depositar',                         'asset',     '1.1',       1, 'checks_to_deposit'],
        ['1.1.03',    'Deudores por ventas',                         'asset',     '1.1',       1, 'receivables'],
        ['1.1.04',    'Cobros a acreditar (tarjetas y billeteras)',  'asset',     '1.1',       1, 'collections_in_transit'],
        ['1.1.05',    'Créditos fiscales',                           'asset',     '1.1',       0, null],
        ['1.1.05.01', 'IVA crédito fiscal',                          'asset',     '1.1.05',    1, 'vat_input'],
        ['1.1.05.02', 'Percepciones de IVA sufridas',                'asset',     '1.1.05',    1, 'vat_perceptions'],
        ['1.1.05.03', 'Percepciones de IIBB sufridas',               'asset',     '1.1.05',    1, 'iibb_perceptions'],
        ['1.1.05.04', 'Retenciones sufridas',                        'asset',     '1.1.05',    1, 'withholdings_suffered'],
        ['1.1.06',    'Bienes de cambio',                            'asset',     '1.1',       0, null],
        ['1.1.06.01', 'Mercaderías',                                 'asset',     '1.1.06',    1, 'inventory'],
        ['1.2',       'Activo no corriente',                         'asset',     '1',         0, null],
        ['1.2.01',    'Bienes de uso',                               'asset',     '1.2',       1, null],
        ['2',         'Pasivo',                                      'liability', null,        0, null],
        ['2.1',       'Pasivo corriente',                            'liability', '2',         0, null],
        ['2.1.01',    'Proveedores',                                 'liability', '2.1',       1, 'payables'],
        ['2.1.02',    'Cheques diferidos a pagar',                   'liability', '2.1',       1, 'checks_payable'],
        ['2.1.03',    'IVA débito fiscal',                           'liability', '2.1',       1, 'vat_output'],
        ['2.1.04',    'Movimientos de caja a imputar',               'liability', '2.1',       1, 'cash_to_classify'],
        ['3',         'Patrimonio neto',                             'equity',    null,        0, null],
        ['3.1',       'Capital',                                     'equity',    '3',         1, 'capital'],
        ['3.2',       'Resultados no asignados',                     'equity',    '3',         1, 'current_account_adjustments'],
        ['3.3',       'Resultado del ejercicio',                     'equity',    '3',         1, null],
        ['4',         'Ingresos',                                    'income',    null,        0, null],
        ['4.1',       'Ventas',                                      'income',    '4',         1, 'sales'],
        ['4.2',       'Otros ingresos',                              'income',    '4',         1, null],
        ['5',         'Egresos',                                     'expense',   null,        0, null],
        ['5.1',       'Costo de mercaderías vendidas',               'expense',   '5',         1, 'cogs'],
        ['5.2',       'Gastos',                                      'expense',   '5',         0, null],
        ['5.2.01',    'Gastos generales',                            'expense',   '5.2',       1, 'expenses'],
        ['5.3',       'Comisiones de vendedores',                    'expense',   '5',         1, 'sales_commissions'],
        ['5.4',       'Diferencias de redondeo',                     'expense',   '5',         1, 'rounding_difference'],
    ];

    /**
     * Roles que el cierre de ejercicio necesita sobre cuentas que el plan ya trae (b2): [rol, codigo de la cuenta,
     * nombre si hay que crearla]. Una cuenta del plan admite un solo rol en DEFAULT_PLAN; estos se suman aparte y
     * `seed_if_missing` los crea la primera vez que se pide la cuenta, sin seeder para los dueños ya activados.
     *
     * @var array
     */
    const EXTRA_ROLES = [
        ['fiscal_year_result', '3.3', 'Resultado del ejercicio'],
        ['retained_earnings',  '3.2', 'Resultados no asignados'],
    ];

    /**
     * Roles generales: rol => [descripcion para la pantalla].
     * (Los nombres legibles de la pantalla los pone la SPA.)
     *
     * Roles con referencia y el padre bajo el que nacen sus subcuentas.
     *
     * @var array
     */
    const REFERENCE_PARENTS = [
        'caja'            => ['role' => 'cash',     'parent_code' => '1.1.01', 'type' => 'asset'],
        'expense_concept' => ['role' => 'expenses', 'parent_code' => '5.2',    'type' => 'expense'],
    ];

    /**
     * Mapa rol (con referencia) => id de cuenta, por dueño, memorizado durante un `sync`.
     *
     * @var array
     */
    protected static $roles_memo = [];

    /**
     * Olvida el mapa de roles memorizado (cada sincronizacion arranca de cero).
     *
     * @return void
     */
    public static function forget_memo()
    {
        self::$roles_memo = [];
    }

    /**
     * Siembra el plan por defecto y los roles generales del dueño si faltan. Idempotente.
     *
     * @param int $owner_id
     * @return void
     */
    public static function seed_if_missing($owner_id)
    {
        $by_code = AccountingAccount::where('user_id', $owner_id)->pluck('id', 'code')->all();

        foreach (self::DEFAULT_PLAN as $row) {

            list($code, $name, $type, $parent_code, $postable, $role) = $row;

            if (!isset($by_code[$code])) {
                $account = AccountingAccount::create([
                    'user_id'     => $owner_id,
                    'code'        => $code,
                    'name'        => $name,
                    'type'        => $type,
                    'parent_id'   => is_null($parent_code) ? null : $by_code[$parent_code],
                    'is_postable' => $postable,
                    'is_active'   => 1,
                    'is_system'   => is_null($role) ? 0 : 1,
                ]);
                $by_code[$code] = $account->id;
            }

            if (!is_null($role)) {

                $exists = AccountingAccountRole::where('user_id', $owner_id)
                    ->where('role', $role)
                    ->whereNull('reference_type')
                    ->exists();

                if (!$exists) {
                    AccountingAccountRole::create([
                        'user_id'               => $owner_id,
                        'role'                  => $role,
                        'accounting_account_id' => $by_code[$code],
                    ]);
                }
            }
        }

        // Roles del cierre de ejercicio sobre cuentas del plan (si la cuenta no esta, se crea bajo Patrimonio neto).
        foreach (self::EXTRA_ROLES as $extra) {

            list($role, $code, $name) = $extra;

            if (AccountingAccountRole::where('user_id', $owner_id)->where('role', $role)->whereNull('reference_type')->exists()) {
                continue;
            }

            if (!isset($by_code[$code])) {
                $by_code[$code] = AccountingAccount::create([
                    'user_id' => $owner_id, 'code' => $code, 'name' => $name, 'type' => 'equity', 'parent_id' => isset($by_code['3']) ? $by_code['3'] : null,
                    'is_postable' => 1, 'is_active' => 1, 'is_system' => 1,
                ])->id;
            }

            AccountingAccountRole::create(['user_id' => $owner_id, 'role' => $role, 'accounting_account_id' => $by_code[$code]]);
        }

        self::forget_memo();
    }

    /**
     * Mapa de roles del dueño: clave "rol|tipo_ref|id_ref" => id de cuenta.
     *
     * @param int $owner_id
     * @return array
     */
    protected static function roles_map($owner_id)
    {
        if (!isset(self::$roles_memo[$owner_id])) {

            $map = [];

            foreach (AccountingAccountRole::where('user_id', $owner_id)->get() as $row) {
                $map[self::key($row->role, $row->reference_type, $row->reference_id)] = (int) $row->accounting_account_id;
            }

            self::$roles_memo[$owner_id] = $map;
        }

        return self::$roles_memo[$owner_id];
    }

    /**
     * Clave del mapa de roles.
     *
     * @param string $role
     * @param string|null $reference_type
     * @param int|null $reference_id
     * @return string
     */
    protected static function key($role, $reference_type, $reference_id)
    {
        return $role.'|'.(is_null($reference_type) ? '' : $reference_type).'|'.(is_null($reference_id) ? '' : (int) $reference_id);
    }

    /**
     * Cuenta a la que va un rol, con su referencia si la hay (caja o concepto de gasto). Si la
     * referencia no tiene cuenta todavia, crea la subcuenta automatica.
     *
     * @param int $owner_id
     * @param string $role
     * @param string|null $reference_type
     * @param int|null $reference_id
     * @return int  Id de la cuenta.
     *
     * @throws \DomainException  Si el rol no tiene cuenta.
     */
    public static function account_for($owner_id, $role, $reference_type = null, $reference_id = null)
    {
        $map = self::roles_map($owner_id);

        if (!is_null($reference_type) && !is_null($reference_id)) {

            $key = self::key($role, $reference_type, $reference_id);

            if (isset($map[$key])) {
                return $map[$key];
            }

            if (isset(self::REFERENCE_PARENTS[$reference_type]) && self::REFERENCE_PARENTS[$reference_type]['role'] === $role) {
                return self::create_subaccount($owner_id, $reference_type, (int) $reference_id);
            }
        }

        $key = self::key($role, null, null);

        // La cuenta de muestras (remitos, a3a) tambien nace la primera vez que hace falta: no esta en el plan base.
        if (!isset($map[$key]) && $role === 'samples') {
            return self::create_samples_account($owner_id);
        }

        // Las cuentas de bienes de uso (mision bienes-de-uso, d2) tambien nacen la primera vez que hacen falta.
        if (!isset($map[$key]) && in_array($role, FixedAssetAccountsHelper::ROLES, true)) {
            return FixedAssetAccountsHelper::create_default_account($owner_id, $role);
        }

        // Las cuentas de importaciones (mision importaciones-despachos, d3) tambien nacen la primera vez que hacen falta.
        if (!isset($map[$key]) && in_array($role, ImportDispatchAccountsHelper::ROLES, true)) {
            return ImportDispatchAccountsHelper::create_default_account($owner_id, $role);
        }

        if (!isset($map[$key])) {
            self::seed_if_missing($owner_id);
            $map = self::roles_map($owner_id);
        }

        // La cuenta de diferencias de cambio nace la primera vez que hace falta (no es parte del plan base).
        if (!isset($map[$key]) && $role === 'exchange_difference') {
            return self::create_exchange_difference_account($owner_id);
        }

        if (!isset($map[$key])) {
            throw new \DomainException('Falta la cuenta contable del rol "'.$role.'" en "A qué cuenta va cada operación".');
        }

        return $map[$key];
    }

    /**
     * Crea la cuenta de resultado "Diferencias de cambio" (bajo Egresos) con su rol. Ganancia al haber y
     * perdida al debe.
     *
     * @param int $owner_id
     * @return int  Id de la cuenta.
     */
    protected static function create_exchange_difference_account($owner_id)
    {
        $parent = AccountingAccount::where('user_id', $owner_id)->where('code', '5')->first();

        $number = 5;
        $codes = AccountingAccount::where('user_id', $owner_id)->where('code', 'like', '5.%')->pluck('code')->all();

        while (in_array('5.'.$number, $codes, true)) {
            $number++;
        }

        $account = AccountingAccount::create([
            'user_id'     => $owner_id,
            'code'        => '5.'.$number,
            'name'        => 'Diferencias de cambio',
            'type'        => 'expense',
            'parent_id'   => is_null($parent) ? null : $parent->id,
            'is_postable' => 1,
            'is_active'   => 1,
            'is_system'   => 1,
        ]);

        AccountingAccountRole::create([
            'user_id'               => $owner_id,
            'role'                  => 'exchange_difference',
            'accounting_account_id' => $account->id,
        ]);

        self::$roles_memo[$owner_id][self::key('exchange_difference', null, null)] = (int) $account->id;

        return (int) $account->id;
    }

    /**
     * Crea la cuenta de resultado "Muestras sin cargo" (bajo Gastos, 5.2) con su rol `samples`, en el
     * primer remito de muestra que se asienta (mision remitos-entregas, a3a). No esta en el plan por
     * defecto: asi los planes ya sembrados y el test del plan base no cambian, y un dueño sin muestras no
     * tiene una cuenta de mas. Toma el primer codigo libre bajo 5.2 (5.2.02 si no hay otras subcuentas).
     *
     * @param int $owner_id
     * @return int  Id de la cuenta.
     */
    protected static function create_samples_account($owner_id)
    {
        $parent = AccountingAccount::where('user_id', $owner_id)->where('code', '5.2')->first();

        if (is_null($parent)) {
            self::seed_if_missing($owner_id);
            $parent = AccountingAccount::where('user_id', $owner_id)->where('code', '5.2')->first();
        }

        $account = AccountingAccount::create([
            'user_id'     => $owner_id,
            'code'        => self::next_child_code($owner_id, $parent),
            'name'        => 'Muestras sin cargo',
            'type'        => 'expense',
            'parent_id'   => $parent->id,
            'is_postable' => 1,
            'is_active'   => 1,
            'is_system'   => 1,
        ]);

        AccountingAccountRole::create([
            'user_id'               => $owner_id,
            'role'                  => 'samples',
            'accounting_account_id' => $account->id,
        ]);

        self::$roles_memo[$owner_id][self::key('samples', null, null)] = (int) $account->id;

        return (int) $account->id;
    }

    /**
     * Crea la subcuenta automatica de una caja o de un concepto de gasto y su fila de rol.
     *
     * @param int $owner_id
     * @param string $reference_type  'caja' | 'expense_concept'
     * @param int $reference_id
     * @return int  Id de la cuenta creada.
     */
    protected static function create_subaccount($owner_id, $reference_type, $reference_id)
    {
        $config = self::REFERENCE_PARENTS[$reference_type];

        $parent = AccountingAccount::where('user_id', $owner_id)->where('code', $config['parent_code'])->first();

        if (is_null($parent)) {
            self::seed_if_missing($owner_id);
            $parent = AccountingAccount::where('user_id', $owner_id)->where('code', $config['parent_code'])->first();
        }

        if ($reference_type === 'caja') {
            $record = Caja::find($reference_id);
            $name = is_null($record) ? 'Caja '.$reference_id : $record->name;
        } else {
            $record = ExpenseConcept::find($reference_id);
            $name = is_null($record) ? 'Gasto '.$reference_id : $record->name;
        }

        $code = self::next_child_code($owner_id, $parent);

        $account = AccountingAccount::create([
            'user_id'     => $owner_id,
            'code'        => $code,
            'name'        => mb_substr((string) $name, 0, 120),
            'type'        => $config['type'],
            'parent_id'   => $parent->id,
            'is_postable' => 1,
            'is_active'   => 1,
            'is_system'   => 1,
        ]);

        AccountingAccountRole::create([
            'user_id'               => $owner_id,
            'role'                  => $config['role'],
            'reference_type'        => $reference_type,
            'reference_id'          => $reference_id,
            'accounting_account_id' => $account->id,
        ]);

        self::$roles_memo[$owner_id][self::key($config['role'], $reference_type, $reference_id)] = (int) $account->id;

        return (int) $account->id;
    }

    /**
     * Siguiente codigo libre bajo un padre: "<codigo del padre>.NN" (NN = mayor sufijo numerico + 1).
     *
     * @param int $owner_id
     * @param \App\Models\AccountingAccount $parent
     * @return string
     */
    protected static function next_child_code($owner_id, $parent)
    {
        $prefix = $parent->code.'.';
        $max = 0;

        $codes = AccountingAccount::where('user_id', $owner_id)->where('code', 'like', $prefix.'%')->pluck('code')->all();

        foreach ($codes as $code) {
            $suffix = substr($code, strlen($prefix));
            if (ctype_digit($suffix) && (int) $suffix > $max) {
                $max = (int) $suffix;
            }
        }

        do {
            $max++;
            $candidate = $prefix.str_pad((string) $max, 2, '0', STR_PAD_LEFT);
        } while (in_array($candidate, $codes, true));

        return $candidate;
    }

    // ------------------------------------------------------------------------------------------
    // ABM del plan de cuentas y de "a que cuenta va cada operacion" (lo usan los controladores)
    // ------------------------------------------------------------------------------------------

    /**
     * Plan de cuentas del dueño ordenado por codigo (orden natural, 1.1.2 antes que 1.1.10).
     *
     * @param int $owner_id
     * @return array  Modelos AccountingAccount.
     */
    public static function list_accounts($owner_id)
    {
        $models = AccountingAccount::where('user_id', $owner_id)->get()->all();

        usort($models, function ($a, $b) {
            return strnatcmp($a->code, $b->code);
        });

        return $models;
    }

    /**
     * Alta de una cuenta.
     *
     * @param int $owner_id
     * @param array $data  code, name, type, parent_id, is_postable, is_active.
     * @return \App\Models\AccountingAccount
     *
     * @throws \DomainException  Con el mensaje para mostrar si los datos no son validos.
     */
    public static function create_account($owner_id, array $data)
    {
        self::validate_account($owner_id, $data, null);

        return AccountingAccount::create([
            'user_id'     => $owner_id,
            'code'        => trim($data['code']),
            'name'        => trim($data['name']),
            'type'        => $data['type'],
            'parent_id'   => !empty($data['parent_id']) ? (int) $data['parent_id'] : null,
            'is_postable' => array_key_exists('is_postable', $data) ? ($data['is_postable'] ? 1 : 0) : 1,
            'is_active'   => array_key_exists('is_active', $data) ? ($data['is_active'] ? 1 : 0) : 1,
            'is_system'   => 0,
        ]);
    }

    /**
     * Edicion de una cuenta.
     *
     * @param int $owner_id
     * @param int $id
     * @param array $data
     * @return \App\Models\AccountingAccount
     *
     * @throws \DomainException  Con codigo 404 si no existe; 422 para datos invalidos.
     */
    public static function update_account($owner_id, $id, array $data)
    {
        $model = self::own_account($owner_id, $id);

        self::validate_account($owner_id, $data, $model);

        $model->code = trim($data['code']);
        $model->name = trim($data['name']);
        $model->type = $data['type'];
        $model->parent_id = !empty($data['parent_id']) ? (int) $data['parent_id'] : null;

        if (array_key_exists('is_postable', $data)) {
            $model->is_postable = $data['is_postable'] ? 1 : 0;
        }

        if (array_key_exists('is_active', $data)) {
            $model->is_active = $data['is_active'] ? 1 : 0;
        }

        $model->save();

        return $model;
    }

    /**
     * Baja de una cuenta sin movimientos, sin subcuentas y que ningun rol necesite.
     *
     * @param int $owner_id
     * @param int $id
     * @return void
     *
     * @throws \DomainException
     */
    public static function delete_account($owner_id, $id)
    {
        $model = self::own_account($owner_id, $id);

        $has_lines = DB::table('journal_entry_lines')->where('accounting_account_id', $model->id)->exists();
        $has_role = AccountingAccountRole::where('accounting_account_id', $model->id)->exists();

        if ((int) $model->is_system || $has_lines || $has_role) {
            throw new \DomainException('La cuenta tiene movimientos: desactivala en lugar de borrarla', 422);
        }

        if (AccountingAccount::where('parent_id', $model->id)->exists()) {
            throw new \DomainException('La cuenta agrupa otras cuentas: borrá o movés primero sus subcuentas.', 422);
        }

        $model->delete();
    }

    /**
     * Filas de "a que cuenta va cada operacion", con el nombre de la caja o del concepto de gasto
     * cuando tienen referencia.
     *
     * @param int $owner_id
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public static function roles_with_names($owner_id)
    {
        $models = AccountingAccountRole::where('user_id', $owner_id)->orderBy('id')->get();

        $cajas = Caja::where('user_id', $owner_id)->pluck('name', 'id')->all();
        $concepts = ExpenseConcept::where('user_id', $owner_id)->pluck('name', 'id')->all();

        // Rubros de bienes de uso: solo se consultan si alguna fila los referencia.
        $categories = $models->contains('reference_type', FixedAssetAccountsHelper::REFERENCE_TYPE)
            ? \App\Models\FixedAssetCategory::where('user_id', $owner_id)->pluck('name', 'id')->all()
            : [];

        foreach ($models as $model) {

            $name = null;

            if ($model->reference_type === 'caja' && isset($cajas[$model->reference_id])) {
                $name = $cajas[$model->reference_id];
            } elseif ($model->reference_type === 'expense_concept' && isset($concepts[$model->reference_id])) {
                $name = $concepts[$model->reference_id];
            }
            elseif ($model->reference_type === FixedAssetAccountsHelper::REFERENCE_TYPE && isset($categories[$model->reference_id])) {
                $name = $categories[$model->reference_id];
            }

            $model->setAttribute('reference_name', $name);
        }

        return $models;
    }

    /**
     * Cambia la cuenta a la que va un rol (afecta solo a los asientos que se generen despues).
     *
     * @param int $owner_id
     * @param int $role_id
     * @param int $account_id
     * @return \App\Models\AccountingAccountRole
     *
     * @throws \DomainException
     */
    public static function change_role($owner_id, $role_id, $account_id)
    {
        $role = AccountingAccountRole::where('user_id', $owner_id)->where('id', $role_id)->first();

        if (is_null($role)) {
            throw new \DomainException('No encontramos la fila.', 404);
        }

        $account = AccountingAccount::where('user_id', $owner_id)->where('id', (int) $account_id)->first();

        if (is_null($account)) {
            throw new \DomainException('Elegí una cuenta del plan de cuentas.', 422);
        }

        if (!(int) $account->is_postable) {
            throw new \DomainException('La cuenta '.$account->code.' '.$account->name.' agrupa otras cuentas: elegí una subcuenta.', 422);
        }

        $role->accounting_account_id = $account->id;
        $role->save();

        // La cuenta que un rol usa pasa a ser de sistema (no se borra).
        if (!(int) $account->is_system) {
            $account->is_system = 1;
            $account->save();
        }

        self::forget_memo();

        return $role;
    }

    /**
     * La cuenta del dueño, o un error 404.
     *
     * @param int $owner_id
     * @param int $id
     * @return \App\Models\AccountingAccount
     *
     * @throws \DomainException
     */
    protected static function own_account($owner_id, $id)
    {
        $model = AccountingAccount::where('user_id', $owner_id)->where('id', $id)->first();

        if (is_null($model)) {
            throw new \DomainException('No encontramos la cuenta.', 404);
        }

        return $model;
    }

    /**
     * Valida los datos de una cuenta (alta o edicion).
     *
     * @param int $owner_id
     * @param array $data
     * @param \App\Models\AccountingAccount|null $current  La cuenta que se edita.
     * @return void
     *
     * @throws \DomainException
     */
    protected static function validate_account($owner_id, array $data, $current)
    {
        $code = isset($data['code']) ? trim((string) $data['code']) : '';
        $name = isset($data['name']) ? trim((string) $data['name']) : '';

        if ($code === '' || $name === '') {
            throw new \DomainException('La cuenta necesita código y nombre.', 422);
        }

        if (!isset($data['type']) || !in_array($data['type'], ['asset', 'liability', 'equity', 'income', 'expense'], true)) {
            throw new \DomainException('Elegí el tipo de cuenta.', 422);
        }

        $duplicate = AccountingAccount::where('user_id', $owner_id)->where('code', $code);

        if (!is_null($current)) {
            $duplicate->where('id', '!=', $current->id);
        }

        if ($duplicate->exists()) {
            throw new \DomainException('Ya existe una cuenta con el código '.$code.'.', 422);
        }

        if (!empty($data['parent_id'])) {

            $parent = AccountingAccount::where('user_id', $owner_id)->where('id', (int) $data['parent_id'])->first();

            if (is_null($parent)) {
                throw new \DomainException('La cuenta padre no existe.', 422);
            }

            if (!is_null($current) && (int) $parent->id === (int) $current->id) {
                throw new \DomainException('Una cuenta no puede ser su propio padre.', 422);
            }
        }

        if (!is_null($current) && array_key_exists('is_postable', $data) && !$data['is_postable']
            && DB::table('journal_entry_lines')->where('accounting_account_id', $current->id)->exists()) {
            throw new \DomainException('La cuenta tiene movimientos: no puede pasar a agrupar otras cuentas.', 422);
        }
    }
}
