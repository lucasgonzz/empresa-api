<?php

namespace App\Http\Controllers\Helpers\currentAcount;

use App\Http\Controllers\Helpers\CurrentAcountHelper;
use App\Models\CreditAccount;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Reparación controlada del destino de UNA nota de crédito de proveedor (misión soporte-t250-m82, ticket 250, Arfren).
 *
 * 🔴 EL CASO. Antes de esta misión el modal de la NC por importe no mandaba destino, así que una NC cargada "para la compra
 * N°99" se imputó FIFO a la deuda más vieja. Esta rutina deja esa NC dirigida a la compra correcta SIN tocar importes,
 * fechas ni saldos: persiste el `to_pay_id` de la NC y vuelve a imputar la cuenta con la rutina existente
 * (`CurrentAcountHelper::check_saldos_y_pagos()`, que respeta el destino). Es independiente de la extensión
 * `nota_credito_proveedor_a_compra`: es una corrección de datos de soporte, no una función del comercio.
 *
 * GARANTÍAS (el comando que la usa es `cuenta_corriente:dirigir_nota_credito`):
 *  - parametrizada por tres ids (cuenta, NC, destino); nunca recorre otras cuentas;
 *  - simula por defecto: todo corre dentro de una transacción con el candado de la cuenta y se revierte;
 *  - con `--aplicar` exige un respaldo JSON en una ruta absoluta fuera del código y de la carpeta pública, lo escribe, lo relee
 *    y compara con la base antes de confirmar;
 *  - antes de escribir comprueba que la rutina de reimputación, sin cambiar nada, deje la cuenta como está (si no, la cuenta
 *    ya tenía diferencias ajenas a esta NC y `--aplicar` se niega);
 *  - después de la reimputación comprueba que `debe`, `haber`, `created_at` y `saldo` de cada movimiento y los saldos de la
 *    cuenta y del proveedor sean idénticos, que la NC imputó algo al destino y que ningún haber imputa más que su importe;
 *  - `--revertir` restaura EXACTO el estado del respaldo (sin volver a correr la rutina: lo de producción puede no ser lo
 *    que la rutina produce) y verifica que la foto quede igual a la de antes.
 *
 * La "foto" de una cuenta es un arreglo de TEXTOS (los valores de la base pasados a string) para que sobreviva idéntica
 * al ir y volver por JSON. La comparación "semántica" ignora las marcas de tiempo propias de la reimputación (la rutina borra
 * y vuelve a crear las filas de `pagado_por`, y reescribe `updated_at`); la restauración, en cambio, las devuelve exactas.
 *
 * IMPORTANTE: corre en PHP 7.4 de producción; nada de sintaxis de PHP 8 en este archivo.
 */
class NotaCreditoDestinoReparacionHelper
{
    /** Formato del archivo de respaldo. */
    const FORMATO = 'nota-credito-destino-v1';

    /** Tolerancia en pesos para comparar importes. */
    const TOLERANCIA = 0.01;

    /** Columnas de `current_acounts` que entran en la foto (las que no existan en la base se guardan como null). */
    const COLUMNAS_MOVIMIENTO = ['detalle', 'debe', 'haber', 'saldo', 'status', 'pagandose', 'to_pay_id', 'to_pay_ids', 'is_provisorio', 'created_at', 'updated_at'];

    /** Columnas de `pagado_por` que entran en la foto. */
    const COLUMNAS_IMPUTACION = ['debe_id', 'haber_id', 'pagado', 'total_pago', 'a_cubrir', 'fondos_iniciales', 'nuevos_fondos', 'remantente', 'created_at', 'updated_at'];

    /**
     * Corre la reparación (o su reversión), simulando o aplicando.
     *
     * @param array $parametros  `cuenta`, `nota`, `destino` (ids enteros positivos), `aplicar` (bool), `revertir` (bool),
     *                           `respaldo` (ruta absoluta o null).
     * @param object $salida  Algo con `info()`, `line()` y `error()` (el comando de Artisan).
     * @return int  Código de salida: 0 todo bien (incluido "ya está aplicada"), 1 si se rechazó.
     * @throws \RuntimeException  Con el motivo del rechazo (el comando lo imprime y sale con 1). No se escribió nada.
     */
    public static function ejecutar(array $parametros, $salida)
    {
        $cuenta_id = (int) $parametros['cuenta'];
        $nota_id = (int) $parametros['nota'];
        $destino_id = (int) $parametros['destino'];
        $aplicar = !empty($parametros['aplicar']);
        $revertir = !empty($parametros['revertir']);
        $ruta = isset($parametros['respaldo']) ? $parametros['respaldo'] : null;

        // El respaldo se pide y se protege ANTES de abrir la transacción: sin ruta válida no se toca nada.
        if (($aplicar || $revertir) && empty($ruta)) {
            throw new RuntimeException('Indicá --respaldo con un archivo JSON absoluto, fuera del código y de la carpeta pública. No se escribió nada.');
        }

        if (!empty($ruta)) {
            $ruta = self::ruta_protegida($ruta);
        }

        $cuenta = CreditAccount::find($cuenta_id);

        if (is_null($cuenta) || $cuenta->model_name !== 'provider') {
            throw new RuntimeException('La cuenta #'.$cuenta_id.' no existe o no es la cuenta corriente de un proveedor. No se escribió nada.');
        }

        // Nivel de transacción al entrar: si algo falla en medio de un savepoint se vuelve hasta acá, no sólo un nivel.
        $nivel_inicial = DB::transactionLevel();

        // Una sola transacción con el candado del proveedor primero (misma disciplina que los demás comandos de cuenta corriente).
        DB::beginTransaction();

        try {

            CuentaCorrienteLock::bloquear('provider', $cuenta->model_id);

            $cuenta = CreditAccount::where('id', $cuenta_id)->lockForUpdate()->first();

            if (is_null($cuenta)) {
                throw new RuntimeException('La cuenta #'.$cuenta_id.' dejó de existir. No se escribió nada.');
            }

            $confirmar = $revertir
                ? self::revertir($cuenta, $nota_id, $destino_id, $aplicar, $ruta, $salida)
                : self::dirigir($cuenta, $nota_id, $destino_id, $aplicar, $ruta, $salida);

        } catch (\Throwable $e) {

            while (DB::transactionLevel() > $nivel_inicial) {
                DB::rollBack();
            }

            throw $e;
        }

        // Sin cambios que confirmar (simulación, o "ya está aplicada"): se descarta la transacción.
        if ($confirmar) {
            DB::commit();
        } else {
            DB::rollBack();
        }

        return 0;
    }

    // ------------------------------------------------------------------------------------------
    // Reparar
    // ------------------------------------------------------------------------------------------

    /**
     * Dirige la NC al destino: valida, reimputa y comprueba. Devuelve si hay que confirmar la transacción.
     *
     * @param \App\Models\CreditAccount $cuenta  Cuenta ya bloqueada.
     * @param int $nota_id
     * @param int $destino_id
     * @param bool $aplicar
     * @param string|null $ruta  Respaldo ya protegido.
     * @param object $salida
     * @return bool  true = confirmar (se aplicó), false = descartar.
     */
    protected static function dirigir($cuenta, $nota_id, $destino_id, $aplicar, $ruta, $salida)
    {
        $nota = DB::table('current_acounts')->where('id', $nota_id)->lockForUpdate()->first();
        $destino = DB::table('current_acounts')->where('id', $destino_id)->lockForUpdate()->first();

        // La NC: de esta cuenta, nota de crédito con importe y sin destinos previos distintos del pedido.
        if (is_null($nota) || (int) $nota->credit_account_id !== (int) $cuenta->id || $nota->status !== 'nota_credito' || (float) $nota->haber <= 0) {
            throw new RuntimeException('El movimiento #'.$nota_id.' no es una nota de crédito (con importe) de la cuenta #'.$cuenta->id.'. No se escribió nada.');
        }

        if (!empty($nota->to_pay_ids)) {
            throw new RuntimeException('La nota de crédito #'.$nota_id.' ya está dirigida a varios movimientos. No se toca. No se escribió nada.');
        }

        if (!is_null($nota->to_pay_id) && (int) $nota->to_pay_id === (int) $destino_id) {
            $salida->info('La nota de crédito #'.$nota_id.' ya está aplicada al movimiento #'.$destino_id.'. No hay cambios.');
            return false;
        }

        if (!is_null($nota->to_pay_id)) {
            throw new RuntimeException('La nota de crédito #'.$nota_id.' ya está dirigida al movimiento #'.$nota->to_pay_id.', que no es el pedido (#'.$destino_id.'). No se pisa. No se escribió nada.');
        }

        // El destino: una deuda de ESTA cuenta (misma moneda y proveedor), no provisoria. El saldo pendiente se mira después de reimputar.
        $es_deuda = !is_null($destino)
            && (int) $destino->credit_account_id === (int) $cuenta->id
            && (int) $destino->provider_id === (int) $cuenta->model_id
            && !is_null($destino->debe) && (float) $destino->debe > 0
            && is_null($destino->haber)
            && empty($destino->is_provisorio)
            && in_array($destino->status, ['sin_pagar', 'pagandose', 'pagado'], true);

        if (!$es_deuda) {
            throw new RuntimeException('El movimiento #'.$destino_id.' no es una deuda (compra o nota de débito, no provisoria) de la cuenta #'.$cuenta->id.'. No se escribió nada.');
        }

        // Duplicado: otra NC de la cuenta ya está dirigida a ese destino o es la devolución de su compra.
        $duplicadas = DB::table('current_acounts')
            ->where('credit_account_id', $cuenta->id)
            ->where('status', 'nota_credito')
            ->where('id', '!=', $nota_id)
            ->where(function ($q) use ($destino) {
                $q->where('to_pay_id', $destino->id);
                if (!is_null($destino->provider_order_id)) {
                    $q->orWhere('devolucion_provider_order_id', $destino->provider_order_id);
                }
            })->pluck('id')->all();

        if (count($duplicadas)) {
            throw new RuntimeException('Ya hay otra nota de crédito de la cuenta dirigida a ese destino o devolviendo esa compra (#'.implode(', #', $duplicadas).'). No se duplica. No se escribió nada.');
        }

        $antes = self::foto($cuenta);

        // Paso A: la rutina de reimputación, sin cambiar nada, tiene que dejar la cuenta como está.
        DB::beginTransaction();
        CurrentAcountHelper::check_saldos_y_pagos($cuenta->id);
        $recalculada = self::foto($cuenta);
        DB::rollBack();

        if (self::semantica($recalculada) !== self::semantica($antes)) {

            $salida->error('La cuenta #'.$cuenta->id.' ya tiene diferencias ajenas a esta nota de crédito: la rutina de reimputación, sin tocar nada, la deja distinta de como está.');

            foreach (self::diferencias($antes, $recalculada, $nota_id) as $linea) {
                $salida->line($linea);
            }

            if ($aplicar) {
                throw new RuntimeException('Con diferencias previas no se aplica. Revisá la cuenta antes. No se escribió nada.');
            }

            $salida->info('SIMULACIÓN: no se escribió nada. --aplicar se negará mientras la cuenta tenga esas diferencias.');

            return false;
        }

        // Paso B: dirigir la NC (sin tocar su fecha de modificación) y reimputar la cuenta entera.
        DB::table('current_acounts')->where('id', $nota_id)->update(['to_pay_id' => $destino_id]);

        CurrentAcountHelper::check_saldos_y_pagos($cuenta->id);

        $despues = self::foto($cuenta);

        self::validar_alcance($antes, $despues, $nota_id, $destino_id);

        $salida->info('Cambios que produce la reparación (nota de crédito #'.$nota_id.' -> movimiento #'.$destino_id.'):');

        foreach (self::diferencias($antes, $despues, $nota_id) as $linea) {
            $salida->line($linea);
        }

        if (!$aplicar) {

            $salida->info('SIMULACIÓN: no se escribió nada. Para aplicar: --aplicar --respaldo=/ruta/absoluta/respaldo.json (fuera del código).');

            return false;
        }

        // Respaldo: se escribe, se relee y se compara con la base ANTES de confirmar; cualquier diferencia revierte todo.
        $datos = [
            'formato'     => self::FORMATO,
            'base'        => DB::connection()->getDatabaseName(),
            'instalacion' => (string) config('app.url'),
            'cuenta'      => (int) $cuenta->id,
            'nota'        => (int) $nota_id,
            'destino'     => (int) $destino_id,
            'fecha'       => gmdate('c'),
            'antes'       => $antes,
            'despues'     => $despues,
        ];

        self::guardar_respaldo($ruta, $datos);

        $leido = self::leer_respaldo($ruta, $cuenta->id, $nota_id, $destino_id);

        if (json_encode($leido['despues']) !== json_encode(self::foto($cuenta))) {
            throw new RuntimeException('El respaldo no coincide con la base. Se revierte la reparación.');
        }

        $salida->info('Reparación aplicada y verificada. Respaldo: '.$ruta);

        return true;
    }

    /**
     * Comprobaciones de alcance entre la foto previa y la posterior a reimputar.
     *
     * @param array $antes
     * @param array $despues
     * @param int $nota_id
     * @param int $destino_id
     * @return void
     * @throws \RuntimeException  Si algo que no podía cambiar cambió, o la NC no le imputó al destino.
     */
    protected static function validar_alcance($antes, $despues, $nota_id, $destino_id)
    {
        if (array_keys($antes['movimientos']) !== array_keys($despues['movimientos'])) {
            throw new RuntimeException('La reparación habría creado o borrado movimientos. Se revierte.');
        }

        // Importes, fechas y saldos: idénticos.
        foreach ($antes['movimientos'] as $id => $movimiento) {
            foreach (['debe', 'haber', 'created_at', 'saldo'] as $columna) {
                if ($movimiento[$columna] !== $despues['movimientos'][$id][$columna]) {
                    throw new RuntimeException('La reparación habría cambiado "'.$columna.'" del movimiento #'.$id.' ('.$movimiento[$columna].' -> '.$despues['movimientos'][$id][$columna].'). Se revierte.');
                }
            }
        }

        foreach (['cuenta_saldo', 'proveedor_saldo_pesos', 'proveedor_saldo_dolares'] as $clave) {
            if ($antes[$clave] !== $despues[$clave]) {
                throw new RuntimeException('La reparación habría cambiado el saldo ('.$clave.': '.$antes[$clave].' -> '.$despues[$clave].'). Se revierte.');
            }
        }

        // La NC tiene que haberle imputado algo al destino.
        $imputado_al_destino = 0.0;
        $imputado_por_haber = [];

        foreach ($despues['imputaciones'] as $fila) {

            $haber_id = (int) $fila['haber_id'];

            $imputado_por_haber[$haber_id] = (isset($imputado_por_haber[$haber_id]) ? $imputado_por_haber[$haber_id] : 0.0) + (float) $fila['pagado'];

            if ($haber_id === (int) $nota_id && (int) $fila['debe_id'] === (int) $destino_id) {
                $imputado_al_destino += (float) $fila['pagado'];
            }
        }

        if ($imputado_al_destino <= self::TOLERANCIA) {
            throw new RuntimeException('Después de reimputar, la nota de crédito no le imputa nada al movimiento #'.$destino_id.' (quedó saldado por movimientos anteriores). No hay nada que dirigir. Se revierte.');
        }

        // Ningún haber de la cuenta imputa más que su importe.
        foreach ($imputado_por_haber as $haber_id => $suma) {
            if (isset($despues['movimientos'][$haber_id]) && $suma > (float) $despues['movimientos'][$haber_id]['haber'] + self::TOLERANCIA) {
                throw new RuntimeException('El movimiento #'.$haber_id.' quedaría imputando más que su importe. Se revierte.');
            }
        }
    }

    // ------------------------------------------------------------------------------------------
    // Revertir
    // ------------------------------------------------------------------------------------------

    /**
     * Restaura el estado previo desde el respaldo: sólo cambia lo que la reparación cambió, sin correr la rutina.
     *
     * @param \App\Models\CreditAccount $cuenta  Cuenta ya bloqueada.
     * @param int $nota_id
     * @param int $destino_id
     * @param bool $aplicar
     * @param string $ruta  Respaldo ya protegido.
     * @param object $salida
     * @return bool  true = confirmar, false = descartar.
     */
    protected static function revertir($cuenta, $nota_id, $destino_id, $aplicar, $ruta, $salida)
    {
        $respaldo = self::leer_respaldo($ruta, $cuenta->id, $nota_id, $destino_id);

        $actual = self::foto($cuenta);

        // Se compara lo relevante (importes, estados, imputaciones y saldos), no las fechas de modificación: una escritura
        // posterior ajena en updated_at del proveedor no puede bloquear la reversión.
        if (json_encode(self::semantica($actual)) === json_encode(self::semantica($respaldo['antes']))) {
            $salida->info('La cuenta ya está como antes de la reparación. No hay cambios.');
            return false;
        }

        if (json_encode(self::semantica($actual)) !== json_encode(self::semantica($respaldo['despues']))) {
            throw new RuntimeException('La cuenta cambió desde la reparación respaldada (hay movimientos o imputaciones posteriores). No se revierte para no pisarlos. No se escribió nada.');
        }

        $salida->info('Se restaura el estado previo a la reparación (nota de crédito #'.$nota_id.' sin destino):');

        foreach (self::diferencias($actual, $respaldo['antes'], $nota_id) as $linea) {
            $salida->line($linea);
        }

        if (!$aplicar) {

            $salida->info('SIMULACIÓN: no se escribió nada. Para revertir: --revertir --aplicar --respaldo=<el mismo archivo>.');

            return false;
        }

        $antes = $respaldo['antes'];

        // Movimientos: estado, imputado y marca de modificación exactos; la NC vuelve a no tener destino.
        foreach ($antes['movimientos'] as $id => $movimiento) {

            $campos = ['status' => $movimiento['status'], 'pagandose' => $movimiento['pagandose'], 'updated_at' => $movimiento['updated_at']];

            if ((int) $id === (int) $nota_id) {
                $campos['to_pay_id'] = $movimiento['to_pay_id'];
            }

            DB::table('current_acounts')->where('id', (int) $id)->update($campos);
        }

        // Imputaciones: las filas de la cuenta se reemplazan por las del respaldo.
        $ids = array_map('intval', array_keys($antes['movimientos']));

        DB::table('pagado_por')->where(function ($q) use ($ids) {
            $q->whereIn('debe_id', $ids)->orWhereIn('haber_id', $ids);
        })->delete();

        foreach ($antes['imputaciones'] as $fila) {
            DB::table('pagado_por')->insert($fila);
        }

        // Marcas de la cuenta y del proveedor que la reimputación reescribió: se devuelven exactas (sin tocar saldos).
        DB::table('credit_accounts')->where('id', $cuenta->id)->update(['updated_at' => $antes['cuenta_updated_at']]);

        $del_proveedor = ['updated_at' => $antes['proveedor_updated_at']];

        if (!is_null($antes['proveedor_pagos_checkeados'])) {
            $del_proveedor['pagos_checkeados'] = $antes['proveedor_pagos_checkeados'];
        }

        DB::table('providers')->where('id', $cuenta->model_id)->update($del_proveedor);

        if (json_encode(self::foto($cuenta)) !== json_encode($antes)) {
            throw new RuntimeException('Tras restaurar, la cuenta no quedó idéntica al respaldo. Se revierte la reversión.');
        }

        $salida->info('Reversión aplicada y verificada: la cuenta quedó idéntica a antes de la reparación.');

        return true;
    }

    // ------------------------------------------------------------------------------------------
    // Foto de la cuenta
    // ------------------------------------------------------------------------------------------

    /**
     * Foto de la cuenta: sus movimientos, las imputaciones que los tocan y los saldos de la cuenta y del proveedor. Todo en texto.
     *
     * @param \App\Models\CreditAccount $cuenta
     * @return array  `movimientos` (id => columnas), `imputaciones` (filas), `cuenta_saldo`, `proveedor_saldo_pesos`, `proveedor_saldo_dolares`.
     */
    protected static function foto($cuenta)
    {
        $movimientos = [];

        foreach (DB::table('current_acounts')->where('credit_account_id', $cuenta->id)->orderBy('id')->get() as $fila) {

            $fila = (array) $fila;
            $movimiento = [];

            foreach (self::COLUMNAS_MOVIMIENTO as $columna) {
                $movimiento[$columna] = array_key_exists($columna, $fila) ? self::texto($fila[$columna]) : null;
            }

            $movimientos[(int) $fila['id']] = $movimiento;
        }

        $ids = array_keys($movimientos);

        $imputaciones = [];

        $filas = DB::table('pagado_por')->where(function ($q) use ($ids) {
            $q->whereIn('debe_id', $ids)->orWhereIn('haber_id', $ids);
        })->orderBy('debe_id')->orderBy('haber_id')->orderBy('id')->get();

        foreach ($filas as $fila) {

            $fila = (array) $fila;
            $imputacion = [];

            foreach (self::COLUMNAS_IMPUTACION as $columna) {
                $imputacion[$columna] = array_key_exists($columna, $fila) ? self::texto($fila[$columna]) : null;
            }

            $imputaciones[] = $imputacion;
        }

        $proveedor = DB::table('providers')->where('id', $cuenta->model_id)->first();

        $cuenta_fila = DB::table('credit_accounts')->where('id', $cuenta->id)->first();

        /*
         * Además de los saldos se guardan las marcas que la rutina de reimputación reescribe sola al recalcular
         * (`updated_at` de la cuenta y del proveedor y su `pagos_checkeados`): no entran en la comparación "semántica", pero
         * `--revertir` las devuelve exactas para dejar la cuenta idéntica a antes.
         */
        return [
            'movimientos'                => $movimientos,
            'imputaciones'               => $imputaciones,
            'cuenta_saldo'               => self::texto($cuenta_fila->saldo),
            'cuenta_updated_at'          => self::texto($cuenta_fila->updated_at),
            'proveedor_saldo_pesos'      => is_null($proveedor) ? null : self::texto($proveedor->saldo_pesos),
            'proveedor_saldo_dolares'    => is_null($proveedor) ? null : self::texto($proveedor->saldo_dolares),
            'proveedor_pagos_checkeados' => is_null($proveedor) || !isset($proveedor->pagos_checkeados) ? null : self::texto($proveedor->pagos_checkeados),
            'proveedor_updated_at'       => is_null($proveedor) ? null : self::texto($proveedor->updated_at),
        ];
    }

    /**
     * Valor de la base como texto (o null), para que la foto sea idéntica antes y después de pasar por JSON.
     *
     * @param mixed $valor
     * @return string|null
     */
    protected static function texto($valor)
    {
        return is_null($valor) ? null : (string) $valor;
    }

    /**
     * La foto sin las marcas de tiempo que la reimputación reescribe sola (`updated_at`, y las de las filas de `pagado_por`, que
     * se borran y se vuelven a crear). Sirve para decir "esto no cambió" con lo que importa: estados, imputado e importes.
     *
     * @param array $foto
     * @return array
     */
    protected static function semantica($foto)
    {
        $semantica = $foto;

        foreach ($semantica['movimientos'] as $id => $movimiento) {
            unset($semantica['movimientos'][$id]['updated_at']);
        }

        // Marcas de la cuenta y del proveedor: checkSaldos() las reescribe siempre (saldo numérico vs texto), así que una
        // cuenta real consistente con fecha vieja NO tiene "diferencias" por eso. Sólo se guardan para restituirlas.
        unset($semantica['cuenta_updated_at'], $semantica['proveedor_updated_at'], $semantica['proveedor_pagos_checkeados']);

        $imputaciones = [];

        foreach ($foto['imputaciones'] as $fila) {
            $imputaciones[] = [(int) $fila['debe_id'], (int) $fila['haber_id'], (float) $fila['pagado']];
        }

        $semantica['imputaciones'] = $imputaciones;

        return $semantica;
    }

    /**
     * Líneas legibles con lo que cambia entre dos fotos: estado e imputado de cada movimiento y las imputaciones de la NC.
     *
     * @param array $antes
     * @param array $despues
     * @param int $nota_id
     * @return array<int,string>
     */
    protected static function diferencias($antes, $despues, $nota_id)
    {
        $lineas = [];

        foreach ($antes['movimientos'] as $id => $movimiento) {

            if (!isset($despues['movimientos'][$id])) {
                continue;
            }

            $nuevo = $despues['movimientos'][$id];

            if ($movimiento['status'] === $nuevo['status'] && (float) $movimiento['pagandose'] === (float) $nuevo['pagandose'] && $movimiento['to_pay_id'] === $nuevo['to_pay_id']) {
                continue;
            }

            $lineas[] = '  #'.$id.' '.$movimiento['detalle'].': pagandose '.number_format((float) $movimiento['pagandose'], 2, '.', '').' -> '.number_format((float) $nuevo['pagandose'], 2, '.', '')
                .', estado '.$movimiento['status'].' -> '.$nuevo['status']
                .($movimiento['to_pay_id'] !== $nuevo['to_pay_id'] ? ', destino '.(is_null($movimiento['to_pay_id']) ? 'ninguno' : '#'.$movimiento['to_pay_id']).' -> '.(is_null($nuevo['to_pay_id']) ? 'ninguno' : '#'.$nuevo['to_pay_id']) : '');
        }

        $lineas[] = '  Imputaciones de la nota de crédito #'.$nota_id.': '.self::imputaciones_de($antes, $nota_id).' -> '.self::imputaciones_de($despues, $nota_id);

        return $lineas;
    }

    /**
     * Las imputaciones de una NC en una foto, como texto ("#12=300.00, #13=50.00" o "ninguna").
     *
     * @param array $foto
     * @param int $nota_id
     * @return string
     */
    protected static function imputaciones_de($foto, $nota_id)
    {
        $partes = [];

        foreach ($foto['imputaciones'] as $fila) {
            if ((int) $fila['haber_id'] === (int) $nota_id) {
                $partes[] = '#'.$fila['debe_id'].'='.number_format((float) $fila['pagado'], 2, '.', '');
            }
        }

        return count($partes) ? implode(', ', $partes) : 'ninguna';
    }

    // ------------------------------------------------------------------------------------------
    // Respaldo
    // ------------------------------------------------------------------------------------------

    /**
     * Valida la ruta del respaldo: absoluta, en una carpeta existente, fuera del código, de la carpeta pública y de cualquier
     * repositorio, y que no sea un enlace simbólico (misma regla que `cuenta_corriente:reparar_creditos_historicos`).
     *
     * @param string $ruta
     * @return string  La ruta normalizada.
     * @throws \RuntimeException
     */
    protected static function ruta_protegida($ruta)
    {
        if (!preg_match('~^(?:[A-Za-z]:[\\\\/]|/)~', $ruta) || !is_dir(dirname($ruta))) {
            throw new RuntimeException('El respaldo necesita una ruta absoluta y una carpeta existente, fuera del código y de la carpeta pública. No se escribió nada.');
        }

        $carpeta = realpath(dirname($ruta));
        $ruta = $carpeta.DIRECTORY_SEPARATOR.basename($ruta);

        foreach ([base_path(), public_path()] as $prohibida) {

            $prefijo = strtolower(str_replace('\\', '/', realpath($prohibida) ?: $prohibida));
            $comparar = strtolower(str_replace('\\', '/', $ruta));

            if ($comparar === $prefijo || strpos($comparar, rtrim($prefijo, '/').'/') === 0) {
                throw new RuntimeException('El respaldo debe quedar fuera del repositorio y de la carpeta pública. Elegí una carpeta protegida de operaciones. No se escribió nada.');
            }
        }

        for ($ancestro = $carpeta; $ancestro && dirname($ancestro) !== $ancestro; $ancestro = dirname($ancestro)) {
            if (file_exists($ancestro.DIRECTORY_SEPARATOR.'.git')) {
                throw new RuntimeException('El respaldo no puede guardarse dentro de otro repositorio. Elegí una carpeta protegida de operaciones. No se escribió nada.');
            }
        }

        if (is_link($ruta)) {
            throw new RuntimeException('El respaldo no puede ser un enlace simbólico. Elegí un archivo local protegido. No se escribió nada.');
        }

        return $ruta;
    }

    /**
     * Escribe el respaldo con creación exclusiva (nunca pisa uno anterior), con su huella `sha256`, y lo relee.
     *
     * @param string $ruta
     * @param array $datos
     * @return void
     * @throws \RuntimeException  Si no se pudo escribir completo.
     */
    protected static function guardar_respaldo($ruta, array $datos)
    {
        $datos['sha256'] = hash('sha256', json_encode($datos, JSON_UNESCAPED_UNICODE));

        $contenido = json_encode($datos, JSON_UNESCAPED_UNICODE);

        $mascara = umask(0077);

        try {
            $archivo = @fopen($ruta, 'x+b');
        } finally {
            umask($mascara);
        }

        if (!$archivo) {
            throw new RuntimeException('No se pudo crear el respaldo exclusivo (¿ya existe?). No se sobrescribe un archivo anterior y se revierte la reparación.');
        }

        try {
            if (fwrite($archivo, $contenido) !== strlen($contenido) || !fflush($archivo)) {
                throw new RuntimeException('El respaldo no se escribió completo. Se revierte la reparación.');
            }
        } finally {
            fclose($archivo);
        }

        @chmod($ruta, 0600);

        if (file_get_contents($ruta) !== $contenido) {
            throw new RuntimeException('El respaldo no superó la relectura. Se revierte la reparación.');
        }
    }

    /**
     * Lee y valida un respaldo: formato, huella y que sea de esta cuenta, nota y destino.
     *
     * @param string $ruta
     * @param int $cuenta_id
     * @param int $nota_id
     * @param int $destino_id
     * @return array  Los datos del respaldo.
     * @throws \RuntimeException
     */
    protected static function leer_respaldo($ruta, $cuenta_id, $nota_id, $destino_id)
    {
        if (!is_file($ruta)) {
            throw new RuntimeException('No existe el respaldo '.$ruta.'. No se escribió nada.');
        }

        $datos = json_decode((string) file_get_contents($ruta), true);

        if (!is_array($datos) || !isset($datos['sha256']) || !isset($datos['antes']) || !isset($datos['despues'])) {
            throw new RuntimeException('El respaldo está incompleto o no es de esta herramienta. No se escribió nada.');
        }

        $huella = $datos['sha256'];

        unset($datos['sha256']);

        if (!hash_equals($huella, hash('sha256', json_encode($datos, JSON_UNESCAPED_UNICODE)))) {
            throw new RuntimeException('La huella del respaldo no coincide: el archivo se modificó. No se escribió nada.');
        }

        if ($datos['formato'] !== self::FORMATO || (int) $datos['cuenta'] !== (int) $cuenta_id || (int) $datos['nota'] !== (int) $nota_id || (int) $datos['destino'] !== (int) $destino_id) {
            throw new RuntimeException('El respaldo es de otra cuenta, nota o destino. No se escribió nada.');
        }

        return $datos;
    }
}
