<?php

namespace App\Http\Controllers\Helpers\cost_centers;

use App\Http\Controllers\Helpers\UserHelper;
use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingEventRecorder;
use App\Http\Controllers\Helpers\contabilidad\asientos\AccountingGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Distribución de un gasto o una compra entre centros de costo (misión centros-de-costo, d1).
 *
 * Se guarda lo que cargó el usuario (porcentaje O importe por centro) y se reparte por participación:
 * `peso_i / suma_de_pesos`. Así, si el comprobante cambia de monto después, la distribución sigue
 * proporcional. Base imputable: gasto = `amount - importe_iva`; compra = `total`.
 *
 * Contrato con los controladores: la clave opcional `cost_center_allocations` del request. Sin la clave
 * no se ejecuta NI UNA consulta de este módulo (quien no usa la extensión no paga nada).
 */
class CostCenterAllocationHelper
{
    /** Slug de la extensión. */
    const EXTENSION = 'centros_de_costo';

    /** Clave del request con la distribución. */
    const KEY = 'cost_center_allocations';

    /** Marca en `$request->attributes` para no envolver dos veces el mismo request. */
    const MARK = 'cost_center_wrapped';

    /** Tolerancia de las sumas (centavos / centésimas de punto). */
    const TOLERANCE = 0.01;

    /** Tipos de documento imputable => tabla. */
    const TABLES = ['expense' => 'expenses', 'provider_order' => 'provider_orders'];

    /**
     * ¿El request trae la clave de distribución (aunque sea vacía) y todavía no se envolvió?
     *
     * @param \Illuminate\Http\Request $request
     * @return bool
     */
    public static function applies(Request $request)
    {
        if ($request->attributes->has(self::MARK)) {
            return false;
        }

        return is_array($request->input(self::KEY));
    }

    /**
     * Ejecuta la acción del controlador (alta o edición) dentro de una transacción, valida la distribución
     * contra la base imputable FINAL del documento (la compra calcula su total al guardar), la sincroniza y
     * confirma. Si algo falla se revierte todo y se responde 422 sin haber escrito nada.
     *
     * @param \Illuminate\Http\Request $request
     * @param string $type  'expense' | 'provider_order'
     * @param int $owner_id
     * @param callable $inner  Vuelve a llamar a la acción del controlador (con la marca puesta).
     * @param int|string|null $document_id  Id del documento que se edita (null en un alta): de ahí salen la
     *                                      distribución guardada y la base anterior.
     * @return \Illuminate\Http\JsonResponse
     */
    public static function run_wrapped(Request $request, $type, $owner_id, callable $inner, $document_id = null)
    {
        $request->attributes->set(self::MARK, true);

        $raw = $request->input(self::KEY);

        if (count($raw) === 0) {

            // `[]` sin la extensión: es el camino de hoy, sin tocar nada.
            if (!UserHelper::hasExtencion(self::EXTENSION)) {
                return $inner();
            }

            $rows = [];

        } else {

            try {
                $rows = self::validate_structure($owner_id, $raw, $type, $document_id);
            } catch (\DomainException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        // Foto del documento ANTES de editarlo: importes guardados y base imputable de entonces.
        $previous = is_null($document_id) ? null : self::snapshot($type, $document_id, $owner_id);

        DB::beginTransaction();

        try {

            $response = $inner();

            $status = $response->getStatusCode();

            if ($status !== 200 && $status !== 201) {
                DB::rollBack();
                return $response;
            }

            $data = method_exists($response, 'getData') ? $response->getData(true) : [];
            $id = isset($data['model']['id']) ? (int) $data['model']['id'] : 0;

            $document = $id > 0 ? DB::table(self::TABLES[$type])->where('id', $id)->where('user_id', $owner_id)->first() : null;

            if (is_null($document)) {
                DB::rollBack();
                return $response;
            }

            $rows = self::rescale_if_base_changed($type, $document, $rows, $previous);

            self::validate_total($type, $document, $rows);

            self::sync($type, $document, $owner_id, $rows);

            DB::commit();

            return $response;

        } catch (\DomainException $e) {

            DB::rollBack();

            return response()->json(['message' => $e->getMessage()], 422);

        } catch (\Throwable $e) {

            DB::rollBack();

            throw $e;
        }
    }

    /**
     * Valida la estructura de la distribución (sin mirar el importe del documento) y la normaliza.
     *
     * @param int $owner_id
     * @param array $raw  Renglones como llegan: cost_center_id y percentage o amount.
     * @param string|null $type  Tipo del documento que se edita (para saber qué centros ya tenía).
     * @param int|string|null $document_id  Id del documento que se edita (null en un alta).
     * @return array  Renglones normalizados: cost_center_id, percentage, amount (uno de los dos en null).
     *
     * @throws \DomainException  Con el mensaje exacto que ve el usuario.
     */
    public static function validate_structure($owner_id, array $raw, $type = null, $document_id = null)
    {
        if (!UserHelper::hasExtencion(self::EXTENSION)) {
            throw new \DomainException('Los centros de costo no están habilitados para tu comercio.');
        }

        $ids = [];

        foreach ($raw as $row) {
            $ids[] = is_array($row) && isset($row['cost_center_id']) ? (int) $row['cost_center_id'] : 0;
        }

        $centers = DB::table('cost_centers')->where('user_id', $owner_id)->whereIn('id', $ids)->get()->keyBy('id');

        foreach ($ids as $id) {
            if (!isset($centers[$id])) {
                throw new \DomainException('Elegí un centro de costo válido en cada renglón.');
            }
        }

        $rows = [];
        $with_percentage = 0;
        $with_amount = 0;

        foreach ($raw as $row) {

            $has_percentage = isset($row['percentage']) && $row['percentage'] !== '';
            $has_amount = isset($row['amount']) && $row['amount'] !== '';

            if ($has_percentage === $has_amount) {
                // Los dos o ninguno: no se sabe qué quiso cargar.
                throw new \DomainException($has_percentage
                    ? 'Usá porcentajes o importes en todos los renglones, no los dos.'
                    : 'Cada centro tiene que llevar un porcentaje o un importe mayor que cero.');
            }

            $with_percentage += $has_percentage ? 1 : 0;
            $with_amount += $has_amount ? 1 : 0;

            $rows[] = [
                'cost_center_id' => (int) $row['cost_center_id'],
                'percentage'     => $has_percentage ? round((float) $row['percentage'], 4) : null,
                'amount'         => $has_amount ? round((float) $row['amount'], 2) : null,
            ];
        }

        if ($with_percentage > 0 && $with_amount > 0) {
            throw new \DomainException('Usá porcentajes o importes en todos los renglones, no los dos.');
        }

        foreach ($rows as $row) {

            $value = is_null($row['percentage']) ? $row['amount'] : $row['percentage'];

            if ($value <= 0) {
                throw new \DomainException('Cada centro tiene que llevar un porcentaje o un importe mayor que cero.');
            }
        }

        $seen = [];

        foreach ($rows as $row) {

            if (isset($seen[$row['cost_center_id']])) {
                throw new \DomainException('El centro de costo '.$centers[$row['cost_center_id']]->name.' está repetido en la distribución.');
            }

            $seen[$row['cost_center_id']] = true;
        }

        // Un centro desactivado se acepta si YA figuraba en la distribución guardada de ESE documento (la SPA
        // reenvía lo guardado en cada edición); se rechaza sólo si entra como nuevo.
        $already_in_document = [];

        if (!is_null($type) && !is_null($document_id)) {
            $already_in_document = DB::table('cost_center_allocations')
                ->where('allocatable_type', $type)
                ->where('allocatable_id', $document_id)
                ->pluck('cost_center_id')
                ->map(function ($id) {
                    return (int) $id;
                })->all();
        }

        foreach ($rows as $row) {

            if (!(int) $centers[$row['cost_center_id']]->is_active && !in_array($row['cost_center_id'], $already_in_document, true)) {
                throw new \DomainException('El centro de costo '.$centers[$row['cost_center_id']]->name.' está desactivado.');
            }
        }

        return $rows;
    }

    /**
     * Foto de un documento antes de editarlo: su distribución guardada y su base imputable.
     *
     * @param string $type
     * @param int|string $document_id
     * @param int $owner_id
     * @return array|null  null si el documento no es del dueño.
     */
    protected static function snapshot($type, $document_id, $owner_id)
    {
        $document = DB::table(self::TABLES[$type])->where('id', $document_id)->where('user_id', $owner_id)->first();

        if (is_null($document)) {
            return null;
        }

        $amounts = [];

        $saved = DB::table('cost_center_allocations')->where('allocatable_type', $type)->where('allocatable_id', $document_id)->get();

        foreach ($saved as $row) {
            if (!is_null($row->amount)) {
                $amounts[(int) $row->cost_center_id] = round((float) $row->amount, 2);
            }
        }

        return ['base' => self::base_of($type, $document), 'amounts' => $amounts];
    }

    /**
     * Modo importe: si los importes que llegan son IDÉNTICOS a los guardados y la base del documento cambió, se
     * reescalan en proporción (la SPA reenvía lo guardado en cada edición). Si el usuario cambió los importes,
     * se devuelven tal cual para validarlos contra la base nueva.
     *
     * @param string $type
     * @param object $document  Fila del documento ya editado.
     * @param array $rows  Renglones normalizados que llegan.
     * @param array|null $previous  Salida de `snapshot()` antes de la edición.
     * @return array  Renglones (reescalados o los mismos).
     */
    protected static function rescale_if_base_changed($type, $document, array $rows, $previous)
    {
        if (is_null($previous) || count($rows) === 0 || is_null($rows[0]['amount']) || count($previous['amounts']) !== count($rows)) {
            return $rows;
        }

        $new_base = self::base_of($type, $document);

        if (abs($new_base - $previous['base']) < 0.005) {
            return $rows;
        }

        $shares = [];

        foreach ($rows as $row) {

            if (!isset($previous['amounts'][$row['cost_center_id']]) || abs($previous['amounts'][$row['cost_center_id']] - $row['amount']) >= 0.005) {
                return $rows;
            }

            $shares[] = ['cost_center_id' => $row['cost_center_id'], 'weight' => $row['amount']];
        }

        $rescaled = [];

        foreach (self::split($new_base, $shares) as $part) {
            $rescaled[] = ['cost_center_id' => $part['cost_center_id'], 'percentage' => null, 'amount' => $part['amount']];
        }

        return $rescaled;
    }

    /**
     * Valida la suma de la distribución contra la base imputable del documento ya guardado.
     *
     * @param string $type
     * @param object $document  Fila de la tabla del documento.
     * @param array $rows  Renglones normalizados (vacío = no hay nada que validar).
     * @return void
     *
     * @throws \DomainException
     */
    public static function validate_total($type, $document, array $rows)
    {
        if (count($rows) === 0) {
            return;
        }

        if (!is_null($rows[0]['percentage'])) {

            $sum = 0.0;

            foreach ($rows as $row) {
                $sum += $row['percentage'];
            }

            if (abs(round($sum - 100, 4)) > self::TOLERANCE) {
                throw new \DomainException('La distribución suma '.self::plain_number($sum).'%, tiene que sumar 100%.');
            }

            return;
        }

        $sum = 0.0;

        foreach ($rows as $row) {
            $sum += $row['amount'];
        }

        $base = self::base_of($type, $document);

        if (abs(round($sum - $base, 4)) > self::TOLERANCE) {
            $label = $type === 'expense' ? 'el neto del gasto' : 'el total de la compra';

            throw new \DomainException('La distribución suma $ '.number_format($sum, 2, ',', '.').' y '.$label.' es $ '.number_format($base, 2, ',', '.').': tienen que coincidir.');
        }
    }

    /**
     * Reemplaza la distribución de un documento, ajusta su bandera y anota los eventos contables.
     *
     * @param string $type
     * @param object $document  Fila del documento (id, user_id).
     * @param int $owner_id
     * @param array $rows  Renglones normalizados; vacío borra la distribución.
     * @return void
     */
    public static function sync($type, $document, $owner_id, array $rows)
    {
        $table = self::TABLES[$type];

        $had = (int) DB::table($table)->where('id', $document->id)->value('cost_center_allocated') === 1;

        if (count($rows) === 0 && !$had) {
            return;
        }

        DB::table('cost_center_allocations')->where('allocatable_type', $type)->where('allocatable_id', $document->id)->delete();

        $now = date('Y-m-d H:i:s');
        $insert = [];

        foreach ($rows as $row) {
            $insert[] = [
                'user_id'          => $owner_id,
                'allocatable_type' => $type,
                'allocatable_id'   => $document->id,
                'cost_center_id'   => $row['cost_center_id'],
                'percentage'       => $row['percentage'],
                'amount'           => $row['amount'],
                'created_at'       => $now,
                'updated_at'       => $now,
            ];
        }

        if (count($insert)) {
            DB::table('cost_center_allocations')->insert($insert);
        }

        DB::table($table)->where('id', $document->id)->update(['cost_center_allocated' => count($rows) ? 1 : 0]);

        self::record_accounting_events($type, $document->id, $owner_id);
    }

    /**
     * Anota el evento contable del documento (y de las facturas de una compra) si el dueño tiene contabilidad:
     * cambiar sólo la distribución no dispara los observers, y el asiento tiene que re-asentarse.
     *
     * @param string $type
     * @param int $id
     * @param int $owner_id
     * @return void
     */
    protected static function record_accounting_events($type, $id, $owner_id)
    {
        if (!AccountingGate::owner_enabled($owner_id)) {
            return;
        }

        // El recorder deduplica por request; acá el evento tiene que quedar siempre anotado.
        AccountingEventRecorder::forget_recorded();

        AccountingEventRecorder::record(self::TABLES[$type], $id, $owner_id, 'updated');

        if ($type === 'provider_order') {

            $tickets = DB::table('provider_order_afip_tickets')->where('provider_order_id', $id)->pluck('id')->all();

            foreach ($tickets as $ticket_id) {
                AccountingEventRecorder::record('provider_order_afip_tickets', $ticket_id, $owner_id, 'updated');
            }
        }
    }

    /**
     * Participaciones de un documento para repartir un importe (las usan los generadores de asientos):
     * `[['cost_center_id' => id, 'weight' => peso], ...]` en el orden en que se guardaron.
     *
     * @param string $type
     * @param int $id
     * @return array
     */
    public static function shares($type, $id)
    {
        $rows = DB::table('cost_center_allocations')
            ->where('allocatable_type', $type)
            ->where('allocatable_id', $id)
            ->orderBy('id')
            ->get();

        $shares = [];

        foreach ($rows as $row) {
            $shares[] = [
                'cost_center_id' => (int) $row->cost_center_id,
                'weight'         => (float) (is_null($row->percentage) ? $row->amount : $row->percentage),
            ];
        }

        return $shares;
    }

    /**
     * Participaciones de VARIOS documentos de un tipo con una sola consulta (el informe no puede consultar por
     * documento): `[id_documento => shares()]`.
     *
     * @param string $type
     * @param array $ids  Ids de documentos.
     * @return array
     */
    public static function shares_for_many($type, array $ids)
    {
        $by_document = [];

        if (count($ids) === 0) {
            return $by_document;
        }

        foreach (array_chunk($ids, 1000) as $chunk) {

            $rows = DB::table('cost_center_allocations')
                ->where('allocatable_type', $type)
                ->whereIn('allocatable_id', $chunk)
                ->orderBy('id')
                ->get();

            foreach ($rows as $row) {
                $by_document[(int) $row->allocatable_id][] = [
                    'cost_center_id' => (int) $row->cost_center_id,
                    'weight'         => (float) (is_null($row->percentage) ? $row->amount : $row->percentage),
                ];
            }
        }

        return $by_document;
    }

    /**
     * Reparte un importe entre las participaciones: cada centro `round(importe * peso / suma, 2)` y la
     * diferencia de centavos va al último renglón.
     *
     * @param float $amount
     * @param array $shares  Salida de `shares()`.
     * @return array  `[['cost_center_id' => id, 'amount' => importe], ...]` (vacío si no hay participaciones).
     */
    public static function split($amount, array $shares)
    {
        $total_weight = 0.0;

        foreach ($shares as $share) {
            $total_weight += $share['weight'];
        }

        if ($total_weight <= 0) {
            return [];
        }

        $parts = [];
        $given = 0.0;
        $last = count($shares) - 1;

        foreach ($shares as $index => $share) {

            $part = $index === $last
                ? round($amount - $given, 2)
                : round($amount * $share['weight'] / $total_weight, 2);

            $given += $part;

            $parts[] = ['cost_center_id' => $share['cost_center_id'], 'amount' => $part];
        }

        return $parts;
    }

    /**
     * Distribución de un documento del dueño con lo que le toca hoy a cada centro (`imputed_amount`).
     *
     * @param string $type
     * @param int $id
     * @param int $owner_id
     * @return array|null  null si el documento no es del dueño.
     */
    public static function for_document($type, $id, $owner_id)
    {
        if (!isset(self::TABLES[$type])) {
            return null;
        }

        $document = DB::table(self::TABLES[$type])->where('id', $id)->where('user_id', $owner_id)->first();

        if (is_null($document)) {
            return null;
        }

        $rows = DB::table('cost_center_allocations')
            ->where('allocatable_type', $type)
            ->where('allocatable_id', $id)
            ->orderBy('id')
            ->get();

        $parts = self::split(self::base_of($type, $document), self::shares($type, $id));

        $result = [];

        foreach ($rows as $index => $row) {
            $result[] = [
                'id'             => $row->id,
                'cost_center_id' => (int) $row->cost_center_id,
                'percentage'     => is_null($row->percentage) ? null : (float) $row->percentage,
                'amount'         => is_null($row->amount) ? null : (float) $row->amount,
                'imputed_amount' => isset($parts[$index]) ? $parts[$index]['amount'] : 0.0,
            ];
        }

        return $result;
    }

    /**
     * Base imputable del documento: gasto = amount - importe_iva; compra = total.
     *
     * @param string $type
     * @param object $document
     * @return float
     */
    public static function base_of($type, $document)
    {
        if ($type === 'expense') {
            return round((float) $document->amount - (float) $document->importe_iva, 2);
        }

        return round((float) $document->total, 2);
    }

    /**
     * Número sin ceros finales para el mensaje de porcentajes: 90 => "90", 99.5 => "99,5".
     *
     * @param float $value
     * @return string
     */
    protected static function plain_number($value)
    {
        $text = number_format($value, 2, ',', '.');

        return rtrim(rtrim($text, '0'), ',');
    }
}
