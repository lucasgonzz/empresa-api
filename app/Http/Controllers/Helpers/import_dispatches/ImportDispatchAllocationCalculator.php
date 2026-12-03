<?php

namespace App\Http\Controllers\Helpers\import_dispatches;

/**
 * Calculo PURO del prorrateo de un despacho de importacion (mision importaciones-despachos, d3). Sin base de datos:
 * recibe arreglos y devuelve arreglos, asi se prueba con tests unitarios.
 *
 * Reglas (plan §2, "Calculo"; y la decision del Coordinador del 3/12/2026 sobre el IVA):
 *  - Valor FOB del renglon en pesos = cantidad x FOB unitario x tipo de cambio (el tipo de cambio vale 1 si el despacho
 *    es en pesos). Un gasto en dolares se pasa a pesos con el tipo de cambio del despacho.
 *  - Cada gasto aporta a su tipo su NETO (que es costo). Si la cuenta NO recupera IVA, el IVA del gasto tambien es
 *    costo; las percepciones (de IVA, de Ganancias y de IIBB) son SIEMPRE credito.
 *  - Cada tipo de gasto se reparte entre los renglones por valor (FOB en pesos) o por peso (peso unitario x cantidad),
 *    segun el metodo del despacho. Redondeo a 2 decimales por renglon y por tipo: el ULTIMO renglon absorbe la
 *    diferencia, asi la suma por tipo es exacta.
 *  - Costo total del renglon = FOB en pesos + gasto asignado; costo unitario puesto = total / cantidad (4 decimales).
 */
class ImportDispatchAllocationCalculator
{
    /** Metodo de reparto por valor. */
    const METHOD_VALUE = 'value';

    /** Metodo de reparto por peso. */
    const METHOD_WEIGHT = 'weight';

    /**
     * Calcula el reparto del despacho.
     *
     * @param array $dispatch  ['moneda_id', 'exchange_rate', 'allocation_method'].
     * @param array $items  Renglones en orden: [['article_id', 'name', 'amount', 'fob_unit', 'unit_weight'], ...].
     * @param array $costs  Gastos: [['type', 'moneda_id', 'amount', 'vat', 'vat_perception', 'income_tax_perception',
     *                      'iibb_perception'], ...].
     * @param bool $vat_is_cost  true cuando la cuenta NO recupera IVA (el IVA suma al costo a repartir).
     * @return array  ['rows' => [...], 'credits' => [...], 'cost_to_allocate' => float]. Cada fila trae article_id,
     *                amount, fob_pesos, allocated_by_type (tipo => monto), allocated_cost, total_cost y unit_cost.
     *
     * @throws \DomainException  Si el metodo es por peso y a algun renglon le falta el peso.
     */
    public static function calculate(array $dispatch, array $items, array $costs, $vat_is_cost)
    {
        $method = isset($dispatch['allocation_method']) ? $dispatch['allocation_method'] : self::METHOD_VALUE;

        // Tipo de cambio del despacho: 1 si es en pesos.
        $rate = ((int) $dispatch['moneda_id'] === 2) ? (float) $dispatch['exchange_rate'] : 1.0;

        if ($method === self::METHOD_WEIGHT) {
            self::assert_weights($items);
        }

        // Valor FOB en pesos de cada renglon y la base de reparto (valor o peso).
        $fob_pesos = [];
        $bases = [];

        foreach ($items as $index => $item) {

            $fob_pesos[$index] = round((float) $item['amount'] * (float) $item['fob_unit'] * $rate, 2);

            $bases[$index] = ($method === self::METHOD_WEIGHT)
                ? (float) $item['unit_weight'] * (float) $item['amount']
                : $fob_pesos[$index];
        }

        // Gastos que son costo, por tipo, y creditos fiscales (todo en pesos).
        $summary = self::summarize_costs($dispatch, $costs, $vat_is_cost);
        $by_type = $summary['by_type'];
        $credits = $summary['credits'];

        // Reparto de cada tipo entre los renglones.
        $rows = [];

        foreach ($items as $index => $item) {

            $rows[$index] = [
                'article_id'        => isset($item['article_id']) ? $item['article_id'] : null,
                'amount'            => (float) $item['amount'],
                'fob_pesos'         => $fob_pesos[$index],
                'allocated_by_type' => [],
                'allocated_cost'    => 0.0,
            ];
        }

        foreach ($by_type as $type => $total) {

            $parts = self::split($total, $bases);

            foreach ($parts as $index => $part) {

                $rows[$index]['allocated_by_type'][$type] = $part;
                $rows[$index]['allocated_cost'] = round($rows[$index]['allocated_cost'] + $part, 2);
            }
        }

        foreach ($rows as $index => $row) {

            $rows[$index]['total_cost'] = round($row['fob_pesos'] + $row['allocated_cost'], 2);
            $rows[$index]['unit_cost'] = $row['amount'] > 0 ? round($rows[$index]['total_cost'] / $row['amount'], 4) : 0.0;
        }

        return [
            'rows'             => array_values($rows),
            'credits'          => $credits,
            'cost_to_allocate' => round(array_sum($by_type), 2),
        ];
    }

    /**
     * Totales de los gastos en pesos: lo que es costo por tipo de gasto y los creditos fiscales. No necesita los
     * renglones (el asiento de registro lo usa sin repartir nada).
     *
     * @param array $dispatch  ['moneda_id', 'exchange_rate'].
     * @param array $costs  Gastos del despacho.
     * @param bool $vat_is_cost  true cuando la cuenta NO recupera IVA.
     * @return array  ['by_type' => [tipo => costo], 'credits' => [vat, vat_perception, income_tax_perception,
     *                iibb_perception], 'cost_to_allocate' => float].
     */
    public static function summarize_costs(array $dispatch, array $costs, $vat_is_cost)
    {
        $by_type = [];
        $credits = ['vat' => 0.0, 'vat_perception' => 0.0, 'income_tax_perception' => 0.0, 'iibb_perception' => 0.0];

        foreach ($costs as $cost) {

            // Un gasto en dolares se pasa a pesos con el tipo de cambio del despacho.
            $cost_rate = ((int) (isset($cost['moneda_id']) ? $cost['moneda_id'] : 1) === 2) ? (float) $dispatch['exchange_rate'] : 1.0;

            $type = (string) $cost['type'];

            if (!isset($by_type[$type])) {
                $by_type[$type] = 0.0;
            }

            // El neto es costo.
            $by_type[$type] += (float) $cost['amount'] * $cost_rate;

            // El IVA es costo solo en una cuenta que no lo recupera; si no, es credito fiscal.
            $vat = (float) (isset($cost['vat']) ? $cost['vat'] : 0) * $cost_rate;

            if ($vat_is_cost) {
                $by_type[$type] += $vat;
            } else {
                $credits['vat'] += $vat;
            }

            // Las percepciones son SIEMPRE credito.
            foreach (['vat_perception', 'income_tax_perception', 'iibb_perception'] as $key) {
                $credits[$key] += (float) (isset($cost[$key]) ? $cost[$key] : 0) * $cost_rate;
            }
        }

        foreach ($by_type as $type => $total) {
            $by_type[$type] = round($total, 2);
        }

        foreach ($credits as $key => $total) {
            $credits[$key] = round($total, 2);
        }

        return ['by_type' => $by_type, 'credits' => $credits, 'cost_to_allocate' => round(array_sum($by_type), 2)];
    }

    /**
     * Reparte un importe entre las bases proporcionalmente, con redondeo a 2 decimales; el ultimo renglon absorbe la
     * diferencia. Si la base total es cero se reparte en partes iguales.
     *
     * @param float $total  Importe a repartir.
     * @param array $bases  Base de cada renglon (indice => numero).
     * @return array  indice => parte.
     */
    protected static function split($total, array $bases)
    {
        $parts = [];
        $sum_bases = array_sum($bases);
        $count = count($bases);
        $assigned = 0.0;
        $position = 0;

        foreach ($bases as $index => $base) {

            $position++;

            if ($position === $count) {
                $part = round($total - $assigned, 2);
            } elseif ($sum_bases > 0) {
                $part = round($total * $base / $sum_bases, 2);
            } else {
                $part = round($total / $count, 2);
            }

            $assigned = round($assigned + $part, 2);
            $parts[$index] = $part;
        }

        return $parts;
    }

    /**
     * Frena si algun renglon no tiene peso (para el reparto por peso).
     *
     * @param array $items
     * @return void
     *
     * @throws \DomainException  "Para repartir por peso falta el peso de: <A>, <B>."
     */
    protected static function assert_weights(array $items)
    {
        $missing = [];

        foreach ($items as $item) {

            if (!isset($item['unit_weight']) || is_null($item['unit_weight']) || (float) $item['unit_weight'] <= 0) {
                $missing[] = isset($item['name']) ? $item['name'] : '#'.(isset($item['article_id']) ? $item['article_id'] : '?');
            }
        }

        if (count($missing) > 0) {
            throw new \DomainException('Para repartir por peso falta el peso de: '.implode(', ', $missing).'.');
        }
    }
}
