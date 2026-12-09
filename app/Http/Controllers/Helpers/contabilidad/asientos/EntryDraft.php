<?php

namespace App\Http\Controllers\Helpers\contabilidad\asientos;

/**
 * Borrador de un asiento contable (mision contabilidad-nucleo, b1): lo que un comprobante ESPERA
 * que se asiente, expresado por ROL de operacion (`sales`, `receivables`, `cash`...) y no por
 * cuenta.
 *
 * Es un objeto puro: no conoce la base ni el plan de cuentas. Los generadores lo arman leyendo el
 * estado ACTUAL del documento y `JournalEntryService` lo traduce a cuentas, lo compara por hash con
 * el asiento vigente y decide si no hace falta nada, si hay que revertir y rehacer, o si hay que
 * crear uno nuevo.
 *
 * El hash se calcula sobre la fecha y las lineas (rol, referencia, debe y haber redondeados a 2
 * decimales), nunca sobre la cuenta a la que hoy apunta cada rol: asi cambiar el mapeo de una
 * operacion a otra cuenta no obliga a re-asentar todo lo anterior.
 */
class EntryDraft
{
    /**
     * Fecha del asiento ('Y-m-d'): la del documento.
     *
     * @var string
     */
    public $date;

    /**
     * Descripcion que ve el contador en el diario (ej. "Venta N° 12").
     *
     * @var string
     */
    public $description;

    /**
     * Como se nombra el documento en los mensajes de error (ej. "Gasto N° 12"). Por defecto, la
     * descripcion. No entra al hash.
     *
     * @var string
     */
    public $label;

    /**
     * Renglones: cada uno es un arreglo con role, debit, credit, reference_type, reference_id,
     * cost_center_id, currency_id, exchange_rate, currency_amount y detail.
     *
     * @var array
     */
    public $lines = [];

    /**
     * @param string $date         Fecha del asiento, 'Y-m-d'.
     * @param string $description  Descripcion del asiento.
     */
    public function __construct($date, $description)
    {
        $this->date = (string) $date;
        $this->description = (string) $description;
        $this->label = (string) $description;
    }

    /**
     * Redondea un importe a 2 decimales (acepta numeros o texto).
     *
     * @param mixed $value
     * @return float
     */
    public static function money($value)
    {
        return round((float) $value, 2);
    }

    /**
     * Agrega un renglon. Los renglones con debe y haber en cero se ignoran (asi los generadores no
     * tienen que preguntar "si hay importe" antes de cada linea).
     *
     * @param string $role                 Rol de la operacion (se resuelve a cuenta al grabar).
     * @param float|string $debit          Importe al debe.
     * @param float|string $credit         Importe al haber.
     * @param string|null $reference_type  Tipo de referencia del rol ('caja', 'expense_concept').
     * @param int|string|null $reference_id  Id de la referencia (la caja, el concepto de gasto).
     * @param int|string|null $cost_center_id  Centro de costo del renglon (mision centros-de-costo); null = sin centro.
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft  El mismo borrador.
     */
    public function add_line($role, $debit, $credit, $reference_type = null, $reference_id = null, $cost_center_id = null)
    {
        $debit = self::money($debit);
        $credit = self::money($credit);

        if ($debit == 0 && $credit == 0) {
            return $this;
        }

        $this->lines[] = [
            'role'            => (string) $role,
            'debit'           => $debit,
            'credit'          => $credit,
            'reference_type'  => is_null($reference_type) ? null : (string) $reference_type,
            'reference_id'    => is_null($reference_id) ? null : (int) $reference_id,
            'cost_center_id'  => is_null($cost_center_id) ? null : (int) $cost_center_id,
            'currency_id'     => null,
            'exchange_rate'   => null,
            'currency_amount' => null,
            'detail'          => null,
        ];

        return $this;
    }

    /**
     * Marca el ultimo renglon agregado con los datos de la moneda original (la linea esta en pesos).
     *
     * @param int $currency_id        Moneda original.
     * @param float $exchange_rate    Cotizacion usada.
     * @param float $currency_amount  Importe en la moneda original.
     * @return \App\Http\Controllers\Helpers\contabilidad\asientos\EntryDraft
     */
    public function with_currency_on_last_line($currency_id, $exchange_rate, $currency_amount)
    {
        $last = count($this->lines) - 1;

        if ($last >= 0) {
            $this->lines[$last]['currency_id'] = (int) $currency_id;
            $this->lines[$last]['exchange_rate'] = (float) $exchange_rate;
            $this->lines[$last]['currency_amount'] = self::money($currency_amount);
        }

        return $this;
    }

    /**
     * Si el borrador no tiene ningun renglon (el documento no genera asiento).
     *
     * @return bool
     */
    public function is_empty()
    {
        return count($this->lines) === 0;
    }

    /**
     * Suma del debe.
     *
     * @return float
     */
    public function total_debit()
    {
        $total = 0.0;

        foreach ($this->lines as $line) {
            $total += $line['debit'];
        }

        return round($total, 2);
    }

    /**
     * Suma del haber.
     *
     * @return float
     */
    public function total_credit()
    {
        $total = 0.0;

        foreach ($this->lines as $line) {
            $total += $line['credit'];
        }

        return round($total, 2);
    }

    /**
     * Huella del contenido esperado: sha256 de la fecha y los renglones por rol.
     *
     * @return string  64 caracteres hexadecimales.
     */
    public function hash()
    {
        $parts = [$this->date];

        foreach ($this->lines as $line) {
            $parts[] = implode('|', [
                $line['role'],
                is_null($line['reference_type']) ? '' : $line['reference_type'],
                is_null($line['reference_id']) ? '' : (string) $line['reference_id'],
                number_format($line['debit'], 2, '.', ''),
                number_format($line['credit'], 2, '.', ''),
            ]) . (empty($line['cost_center_id']) ? '' : '|cc:'.$line['cost_center_id']);
            // Ojo: el centro entra al hash SOLO si no es null. Si entrara siempre, el hash de TODOS los asientos
            // existentes cambiaria y la conciliacion nocturna los re-asentaria a todos (misión centros-de-costo).
        }

        return hash('sha256', implode("\n", $parts));
    }
}
