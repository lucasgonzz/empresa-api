<?php

namespace App\Http\Controllers\Helpers\Budget;

use App\Http\Controllers\Helpers\Numbers;
use App\Http\Controllers\Helpers\SaleHelper;
use App\Models\Article;
use App\Models\Budget;
use App\Models\Combo;
use App\Models\PromocionVinoteca;
use App\Models\Service;
use Illuminate\Support\Facades\Schema;

/**
 * Conserva el IVA que ya estaba incluido en los precios de un presupuesto y lo presenta en su PDF.
 * El dato es independiente del catálogo y no participa del cálculo o guardado de la venta.
 */
class BudgetPdfIva
{
    /** Relaciones de todos los tipos de renglón que constituyen el total del presupuesto. */
    private const RELATIONS = [
        Article::class => 'articles',
        Service::class => 'services',
        PromocionVinoteca::class => 'promocion_vinotecas',
        Combo::class => 'combos',
    ];

    /**
     * Lee la foto más reciente bajo el candado del presupuesto, antes de tocar sus renglones.
     * Una edición que empezó antes de otro guardado no debe restaurar su evidencia anterior.
     *
     * @param Budget $budget Modelo que va a actualizarse dentro de la transacción.
     * @return void
     */
    public static function lock_snapshot_for_update(Budget $budget): void
    {
        if (! array_key_exists('pdf_iva_snapshot', $budget->getAttributes())) {
            return;
        }

        $locked = $budget->newQuery()->whereKey($budget->id)->lockForUpdate()->first(['pdf_iva_snapshot']);
        if ($locked) {
            $budget->pdf_iva_snapshot = $locked->pdf_iva_snapshot;
            $budget->syncOriginalAttribute('pdf_iva_snapshot');
        }
    }

    /**
     * Guarda únicamente datos comprobables del precio que realmente quedó en cada pivot.
     * La clave omitida preserva evidencia compatible; null explícito indica alícuota desconocida.
     *
     * @param Budget $budget Documento guardado con sus renglones recién adjuntados.
     * @param array $payload Solicitud de alta o edición del presupuesto.
     * @return void
     */
    public static function capture(Budget $budget, array $payload): void
    {
        $snapshot = self::compatible_snapshot($budget);
        $old_snapshot = $budget->pdf_iva_snapshot;
        $declared = [];
        foreach (self::RELATIONS as $relation) {
            foreach (self::rows($payload[$relation] ?? null) as $line) {
                if (array_key_exists('pdf_iva_rate', $line)) {
                    $declared[$relation] = true;
                    break;
                }
            }
        }

        // La SPA anterior, las altas sin datos y la ventana previa a la migración siguen funcionando.
        if ((! $old_snapshot && ! $declared) || ! Schema::hasColumn('budgets', 'pdf_iva_snapshot')) {
            return;
        }

        $lines = [];
        if (self::includes_iva($budget)) {
            foreach (self::RELATIONS as $relation) {
                // Un combo se puede enviar desde una SPA nueva antes de que se haya creado su tabla.
                if ($relation === 'combos' && ! ComboEsquemaHelper::hay_tabla()) {
                    continue;
                }

                // Consultar la relación evita recuperar las instancias cacheadas antes del detach.
                $stored = [];
                foreach ($budget->{$relation}()->get() as $line) {
                    $key = self::stored_key($line);
                    $stored[$key] = ($stored[$key] ?? 0) + 1;
                }

                $incoming = self::incoming_lines($relation, self::rows($payload[$relation] ?? null));
                foreach ($stored as $key => $count) {
                    $old = $snapshot[$key] ?? null;
                    $old = $old && $old['count'] === $count ? $old : null;
                    $input = $incoming[$key] ?? [];

                    // Sólo se puede etiquetar un grupo de filas idénticas con evidencia consistente.
                    // Sin filas comparables se permite recuperar la foto por identidad ya guardada.
                    $evidence = $input ? self::group_evidence($input, $count, $old) : $old;
                    if ($evidence !== null) {
                        $lines[$key] = $evidence;
                    }
                }
            }
        }

        ksort($lines);
        $budget->pdf_iva_snapshot = $lines ? ['context' => self::context($budget), 'lines' => $lines] : null;
        if ($budget->isDirty('pdf_iva_snapshot')) {
            $budget->save();
        }
    }

    /**
     * Copia la evidencia con los precios del original al duplicar el presupuesto.
     * El reparto por medio de pago cambia al duplicar y se volverá a calcular sólo al imprimir.
     *
     * @param Budget $source Presupuesto original.
     * @param Budget $copy Presupuesto nuevo con los mismos precios por renglón.
     * @return void
     */
    public static function copy(Budget $source, Budget $copy): void
    {
        if (self::context($source) !== self::context($copy) || ! self::compatible_snapshot($source)) {
            return;
        }

        $copy->pdf_iva_snapshot = $source->pdf_iva_snapshot;
        $copy->save();
    }

    /**
     * El check apagado de forma explícita acredita que los precios se guardaron sin IVA incluido.
     * En cambio los valores históricos ausentes no acreditan que se haya excluido.
     *
     * @param Budget $budget Documento a inspeccionar.
     * @return bool
     */
    private static function includes_iva(Budget $budget): bool
    {
        return $budget->iva_aplicado === null || (bool) $budget->iva_aplicado;
    }

    /**
     * Contexto que determina si la foto todavía corresponde al precio de esa versión del documento.
     *
     * @param Budget $budget Presupuesto guardado.
     * @return array
     */
    private static function context(Budget $budget): array
    {
        return [
            'iva_aplicado' => self::includes_iva($budget),
            'iva_en_articulos_sin_iva' => (bool) $budget->iva_en_articulos_sin_iva,
            'moneda_id' => (int) $budget->moneda_id,
        ];
    }

    /**
     * Lee las tasas guardadas cuando los datos del presupuesto todavía son compatibles.
     *
     * @param Budget $budget Documento del que se toman los precios.
     * @return array
     */
    private static function compatible_snapshot(Budget $budget): array
    {
        $snapshot = $budget->pdf_iva_snapshot;

        return is_array($snapshot) && ($snapshot['context'] ?? null) === self::context($budget)
            && is_array($snapshot['lines'] ?? null) ? $snapshot['lines'] : [];
    }

    /**
     * Toma sólo filas del payload. Un campo ausente o no-array no aporta evidencia.
     *
     * @param mixed $rows Renglones enviados para una relación.
     * @return array
     */
    private static function rows($rows): array
    {
        return is_array($rows) ? array_filter($rows, 'is_array') : [];
    }

    /**
     * Asocia cada dato entrante a una identidad comercial sin depender del orden de los pivots.
     *
     * @param string $relation Tipo de renglón.
     * @param array $rows Renglones tal como llegan de Vender o de un formulario anterior.
     * @return array
     */
    private static function incoming_lines(string $relation, array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            // Los artículos admiten precio plano o en el pivot; los otros tipos lo mandan en el pivot.
            $price_row = is_array($row['pivot'] ?? null) ? $row['pivot'] : $row;
            $variant = $relation === 'articles'
                ? ($row['article_variant_id'] ?? $price_row['article_variant_id'] ?? null)
                : null;
            $price = $price_row['price'] ?? null;
            if (! is_numeric($price) || ! is_finite((float) $price) || ! isset($row['id'])) {
                continue;
            }

            $key = self::key($relation, $row['id'], $variant, $price);
            $grouped[$key][] = ['unit_price' => (float) $price] + array_intersect_key($row, ['pdf_iva_rate' => true]);
        }

        return $grouped;
    }

    /**
     * Resuelve la alícuota si es común a todas las filas del grupo. Guarda el precio enviado antes
     * del redondeo del pivot sólo cuando también es inequívoco en ese grupo.
     *
     * @param array $input Datos enviados para esa identidad.
     * @param int $count Cantidad de filas persistidas con esa identidad.
     * @param array|null $old Evidencia preservable de las filas originales.
     * @return array|null
     */
    private static function group_evidence(array $input, int $count, ?array $old): ?array
    {
        if (count($input) !== $count) {
            return null;
        }

        $group_rate = null;
        $group_unit_price = null;
        $old_rate = self::normalize_rate($old['rate'] ?? null);
        $old_unit_price = $old['unit_price'] ?? null;
        foreach ($input as $row) {
            $declared = array_key_exists('pdf_iva_rate', $row);
            $rate = $declared ? self::normalize_rate($row['pdf_iva_rate']) : $old_rate;
            $unit_price = $declared ? $row['unit_price'] : $old_unit_price;
            $unit_price = $unit_price === null ? null : (float) $unit_price;
            if ($rate === null || ($group_rate !== null && $rate !== $group_rate)) {
                return null;
            }

            // Con precios distintos que llegaron al mismo pivot redondeado, ninguno identifica una fila.
            $group_unit_price = $group_rate === null || $group_unit_price === $unit_price ? $unit_price : null;
            $group_rate = $rate;
        }

        return ['rate' => $group_rate, 'count' => $count, 'unit_price' => $group_unit_price];
    }

    /**
     * Valida la forma de una tasa sin reemplazar una entrada ausente o inválida por exento.
     *
     * @param mixed $rate Valor potencialmente enviado por la SPA.
     * @return float|null Cero explícito, una tasa porcentual, o null si no hay evidencia.
     */
    private static function normalize_rate($rate): ?float
    {
        if (! is_numeric($rate) || ! is_finite((float) $rate) || $rate < 0 || $rate > 100) {
            return null;
        }

        return Numbers::cuantizar($rate, 4);
    }

    /**
     * Firma de un renglón efectivamente guardado.
     *
     * @param object $line Modelo del renglón con pivot.
     * @param float|null $price Precio utilizado para cotejar una cotización anterior.
     * @return string
     */
    private static function stored_key($line, ?float $price = null): string
    {
        $relation = self::RELATIONS[get_class($line)];
        $variant = $line instanceof Article ? $line->pivot->article_variant_id : null;

        return self::key($relation, $line->id, $variant, $price ?? $line->pivot->price);
    }

    /**
     * Identidad del precio a la precisión de los pivots. La cantidad no cambia el IVA de la unidad.
     *
     * @param string $relation Tipo de renglón.
     * @param int|string $id Identificador en la relación.
     * @param int|string|null $variant Variante del artículo, si la hay.
     * @param float|string $price Importe que se guarda en el pivot.
     * @return string
     */
    private static function key(string $relation, $id, $variant, $price): string
    {
        return implode(':', [$relation, (int) $id, (int) $variant, number_format((float) $price, 2, '.', '')]);
    }

    /**
     * Determina el desglose y reconcilia las partes del pie con el total guardado.
     * Todas las salidas monetarias van en centavos enteros para que el pie siempre sume.
     *
     * @param Budget $budget Presupuesto que se imprime.
     * @param array $items Renglones con los pivots que usará la tabla del PDF.
     * @return array|null El neto, IVA por tasa y precio neto por objeto, o null si falta evidencia.
     */
    public static function breakdown(Budget $budget, array $items): ?array
    {
        if (! is_numeric($budget->total) || abs((float) $budget->total) >= PHP_INT_MAX / 100) {
            return null;
        }

        $saved_total = self::cents($budget->total);
        $prices = [];
        $groups = [];
        $original_groups = [];
        $original_prices = [];
        $has_original_prices = true;
        $snapshot = self::compatible_snapshot($budget);
        $includes_iva = self::includes_iva($budget);
        $counts = [];
        foreach ($items as $item) {
            $key = self::stored_key($item);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        // Con los precios sin IVA, el total ya es neto y nunca se le agrega impuesto en el PDF.
        if (! $includes_iva) {
            foreach ($items as $item) {
                $prices[spl_object_id($item)] = (float) $item->pivot->price;
            }
            return ['net' => $saved_total, 'tax' => [], 'prices' => $prices];
        }

        $discount_factor = $budget->aplicar_descuentos_directo_a_items
            ? 1.0 : self::percentage_factor($budget->discounts, -1);
        $surcharge_factor = $budget->aplicar_recargos_directo_a_items
            ? 1.0 : self::percentage_factor($budget->surchages, 1);
        foreach ($items as $item) {
            $key = self::stored_key($item);
            $entry = $snapshot[$key] ?? null;
            $rate = $entry && $entry['count'] === $counts[$key] ? self::normalize_rate($entry['rate']) : null;
            $unit_price = (float) $item->pivot->price;

            // Una unidad sin precio no necesita que se le atribuya una alícuota.
            if ($rate === null && $unit_price != 0.0) {
                return null;
            }
            // El precio original sólo es utilizable si redondea al precio que conserva este pivot.
            $original_unit_price = $entry['unit_price'] ?? null;
            if ($rate === null && $unit_price == 0.0) {
                $original_unit_price = 0.0;
            }
            if (! is_numeric($original_unit_price) || ! is_finite((float) $original_unit_price)
                || self::stored_key($item, (float) $original_unit_price) !== $key) {
                $has_original_prices = false;
                $original_unit_price = $unit_price;
            }

            $rate = $rate ?? 0.0;
            $iva_factor = 1 + $rate / 100;
            $object_id = spl_object_id($item);
            $prices[$object_id] = $unit_price / $iva_factor;
            $original_prices[$object_id] = $original_unit_price / $iva_factor;

            // Coincide con BudgetHelper::getTotal: bonificación, porcentajes por línea y flags de servicios.
            $adjusted_quantity = (float) $item->pivot->amount * (1 - (float) $item->pivot->bonus / 100);
            if (! ($item instanceof Service) || $budget->discounts_in_services) {
                $adjusted_quantity *= $discount_factor;
            }
            if (! ($item instanceof Service) || $budget->surchages_in_services) {
                $adjusted_quantity *= $surcharge_factor;
            }
            $rate_label = (string) $rate;
            $groups[$rate_label] = ($groups[$rate_label] ?? 0.0) + $unit_price * $adjusted_quantity;
            $original_groups[$rate_label] = ($original_groups[$rate_label] ?? 0.0) + $original_unit_price * $adjusted_quantity;
        }

        $base = array_sum($groups);
        $payment_adjustment = BudgetCobroHelper::ajuste_por_metodos_de_pago($budget);
        $adjusted_total = SaleHelper::aplicar_forzar_total_monto($budget, $base + $payment_adjustment);

        // El pivot manda si reconcilia. Sólo se usa más precisión si toda la evidencia reconcilia el acumulado.
        if (abs(self::cents($adjusted_total) - $saved_total) > 1) {
            $original_base = array_sum($original_groups);
            $original_total = SaleHelper::aplicar_forzar_total_monto($budget, $original_base + $payment_adjustment);
            if (! $has_original_prices || self::cents($original_total) !== $saved_total) {
                return null;
            }

            $base = $original_base;
            $adjusted_total = $original_total;
            $groups = $original_groups;
            $prices = $original_prices;
        }
        if ($base == 0.0 && ($adjusted_total != 0.0 || $saved_total !== 0)) {
            return null;
        }

        // Distribuye los ajustes monetarios conocidos proporcionalmente, sin volver a aplicar porcentajes.
        $factor = $base == 0.0 ? 1.0 : $adjusted_total / $base;
        ksort($groups, SORT_NUMERIC);
        $gross_cents = [];
        $largest = null;
        foreach ($groups as $rate_label => $gross) {
            $gross_cents[$rate_label] = self::cents($gross * $factor);
            if ($largest === null || abs($gross) > abs($groups[$largest])) {
                $largest = $rate_label;
            }
        }
        if ($largest !== null) {
            // Cierra el redondeo entre grupos en el de mayor importe. Los empates siguen el orden de alícuota.
            $gross_cents[$largest] += $saved_total - array_sum($gross_cents);
        }

        $tax = [];
        foreach ($gross_cents as $rate_label => $gross) {
            $rate = (float) $rate_label;
            if ($rate > 0.0) {
                $tax[$rate_label] = $gross - (int) Numbers::cuantizar($gross / (1 + $rate / 100), 0);
            }
        }

        return ['net' => $saved_total - array_sum($tax), 'tax' => $tax, 'prices' => $prices];
    }

    /**
     * Multiplica los ajustes porcentuales en el mismo orden que BudgetHelper::getTotal.
     *
     * @param iterable $adjustments Descuentos o recargos guardados.
     * @param int $sign -1 para descuentos y +1 para recargos.
     * @return float
     */
    private static function percentage_factor(iterable $adjustments, int $sign): float
    {
        $factor = 1.0;
        foreach ($adjustments as $adjustment) {
            $factor *= 1 + $sign * (float) $adjustment->pivot->percentage / 100;
        }

        return $factor;
    }

    /**
     * Convierte un importe en unidades monetarias a centavos.
     *
     * @param float|string $amount Valor en unidades.
     * @return int
     */
    private static function cents($amount): int
    {
        return (int) Numbers::cuantizar((float) $amount * 100, 0);
    }
}
