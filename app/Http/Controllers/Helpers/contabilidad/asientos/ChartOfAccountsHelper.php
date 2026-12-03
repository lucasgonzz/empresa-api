<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos;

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

        if (!isset($map[$key])) {
            self::seed_if_missing($owner_id);
            $map = self::roles_map($owner_id);
        }

        if (!isset($map[$key])) {
            throw new \DomainException('Falta la cuenta contable del rol "'.$role.'" en "A qué cuenta va cada operación".');
        }

        return $map[$key];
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
}
