<?php

namespace App\Http\Controllers\Helpers\deposit_movement;

use App\Http\Controllers\Pdf\Ticket\TextoDeTicket;
use App\Http\Controllers\Pdf\Ticket\TicketComanderaEscPos;
use App\Models\ArticleVariant;
use App\Models\DepositMovement;

/**
 * Ticket térmico de control de un movimiento de depósito (misión soporte-t249-m80, ticket de
 * soporte #249).
 *
 * Arma, para un movimiento YA GUARDADO, el texto y los bytes ESC/POS (CP850) de un ticket para
 * quien recibe la mercadería: número y fecha del movimiento, depósitos de origen y destino,
 * artículos con código, variante y cantidad exacta, y la observación. NUNCA lleva precios,
 * costos ni importes: el helper no lee ninguna de esas columnas.
 *
 * No escribe nada: ni el movimiento, ni el stock, ni la cola de impresión. Los bytes los
 * manda después la SPA por el canal que ya usa la venta (agente de impresión o QZ). Reusa, sin
 * modificarlos, el motor de texto (`TextoDeTicket`) y las constantes ESC/POS
 * (`TicketComanderaEscPos`) del ticket de comandera.
 *
 * IMPORTANTE: código compatible con PHP 7.4.
 */
class DepositMovementThermalTicketHelper
{
    /** Nombre de la opción del dueño (columna `users.deposit_movement_thermal_ticket`). */
    const OPTION = 'deposit_movement_thermal_ticket';

    /** Ancho mínimo de rollo que se acepta, en milímetros. */
    const MIN_WIDTH_MM = 40;

    /** Ancho máximo de rollo que se acepta, en milímetros. */
    const MAX_WIDTH_MM = 120;

    /** Ancho de rollo cuando el pedido no dice ninguno (el de siempre del Ticket 2.0). */
    const DEFAULT_WIDTH_MM = 80;

    /** Largo mínimo que tiene que quedarle al nombre del artículo al lado de la cantidad. */
    const MIN_NAME_WIDTH = 12;

    /**
     * ¿El dueño activó la opción? Si el atributo no existe (la migración todavía no corrió) o es
     * nulo, está apagada.
     *
     * @param  \App\Models\User|null  $owner  Dueño del comercio.
     * @return bool
     */
    public static function option_enabled($owner)
    {
        if (is_null($owner)) {
            return false;
        }

        $attributes = $owner->getAttributes();

        if (!array_key_exists(self::OPTION, $attributes)) {
            return false;
        }

        return (bool) $attributes[self::OPTION];
    }

    /**
     * Interpreta el ancho que manda la SPA.
     *
     * @param  mixed  $raw  Valor crudo de `ancho_mm` (null o vacío = no vino).
     * @return int|null  El ancho en mm (80 si no vino) o null si vino y no sirve para un rollo
     *                   de ticket (no numérico o fuera de 40-120 mm).
     */
    public static function parse_width_mm($raw)
    {
        // Un array (?ancho_mm[]=1) no es un ancho válido: se rechaza con el 422 del contrato.
        if (is_array($raw)) {
            return null;
        }

        if (is_null($raw) || trim((string) $raw) === '') {
            return self::DEFAULT_WIDTH_MM;
        }

        if (!is_numeric($raw)) {
            return null;
        }

        $width = (int) round((float) $raw);

        if ($width < self::MIN_WIDTH_MM || $width > self::MAX_WIDTH_MM) {
            return null;
        }

        return $width;
    }

    /**
     * Texto del 422 por un ancho que no corresponde a un rollo de ticket.
     *
     * @param  mixed  $raw  Valor crudo de `ancho_mm`, tal como vino.
     * @return string
     */
    public static function invalid_width_message($raw)
    {
        // Si vino un array no se puede mostrar como texto: se usa un valor vacío en el mensaje.
        if (is_array($raw)) {
            $raw = '';
        }

        return 'El ancho configurado en este puesto (' . $raw . ' mm) no corresponde a un rollo de ticket. '
            . 'Configurá un rollo de entre ' . self::MIN_WIDTH_MM . ' y ' . self::MAX_WIDTH_MM
            . ' mm (por ejemplo 55, 58 u 80 mm) en la impresora del puesto.';
    }

    /**
     * Caracteres por renglón de un rollo: floor(mm * 48 / 80), igual que el Ticket 2.0.
     *
     * @param  int  $width_mm
     * @return int
     */
    public static function chars_per_line($width_mm)
    {
        return (int) floor($width_mm * 48 / 80);
    }

    /**
     * Cantidad exacta para el papel: 2 decimales, coma decimal, sin separador de miles y sin
     * ceros a la derecha. No redondea: la columna ya es decimal(12,2).
     *
     * @param  mixed  $amount
     * @return string  "12,5", "3", "0,25", "1500", "1234567,25"; "0" si es nulo.
     */
    public static function format_amount($amount)
    {
        if (is_null($amount) || $amount === '') {
            return '0';
        }

        $text = number_format((float) $amount, 2, ',', '');

        /** Sin ceros ni coma sobrantes a la derecha ("3,00" => "3", "12,50" => "12,5"). */
        if (strpos($text, ',') !== false) {
            $text = rtrim(rtrim($text, '0'), ',');
        }

        return $text === '' || $text === '-' ? '0' : $text;
    }

    /**
     * Código que se imprime para un renglón: el de la variante si lo tiene; si no, el del
     * artículo; si no, el código de proveedor con el prefijo "prov. ".
     *
     * @param  \App\Models\Article|null  $article
     * @param  \App\Models\ArticleVariant|null  $variant
     * @return string|null  null si no hay ninguno (el renglón se omite).
     */
    public static function article_code($article, $variant)
    {
        if (!is_null($variant) && trim((string) $variant->bar_code) !== '') {
            return trim((string) $variant->bar_code);
        }

        if (!is_null($article) && trim((string) $article->bar_code) !== '') {
            return trim((string) $article->bar_code);
        }

        if (!is_null($article) && trim((string) $article->provider_code) !== '') {
            return 'prov. ' . trim((string) $article->provider_code);
        }

        return null;
    }

    /**
     * Arma el ticket completo del movimiento para un ancho de rollo.
     *
     * @param  \App\Models\DepositMovement  $movement
     * @param  int  $width_mm  Ancho ya validado (40-120).
     * @return array  ['ancho_mm', 'caracteres_por_renglon', 'lineas', 'payload_base64'].
     */
    public static function build(DepositMovement $movement, $width_mm)
    {
        $chars = self::chars_per_line($width_mm);

        $entries = self::entries($movement, $chars);

        /** Texto plano (UTF-8 ya limpio): un renglón por elemento, los separadores incluidos. */
        $lines = [];
        foreach ($entries as $entry) {
            $lines[] = $entry['text'];
        }

        return [
            'ancho_mm'               => (int) $width_mm,
            'caracteres_por_renglon' => $chars,
            'lineas'                 => $lines,
            'payload_base64'         => base64_encode(self::bytes($entries)),
        ];
    }

    /**
     * Los renglones del ticket, ya partidos al ancho del rollo.
     *
     * Cada elemento: ['text' => texto limpio, 'kind' => 'text' | 'title' | 'sep'].
     *  - title: negrita y centrado.
     *  - sep: renglón de guiones SIN salto de línea (si el renglón ocupa todo el ancho, la
     *    impresora ya baja sola; un "\n" más dejaría un renglón en blanco).
     *
     * @param  \App\Models\DepositMovement  $movement
     * @param  int  $chars  Caracteres por renglón (N).
     * @return array<int, array<string, string>>
     */
    protected static function entries(DepositMovement $movement, $chars)
    {
        /** Renglones que se van armando, en orden. */
        $entries = [];

        /** Separador de ancho completo. */
        $separator = ['text' => str_repeat('-', $chars), 'kind' => 'sep'];

        /** Encabezado: título y aclaración centrados (la aclaración no nombra precios ni importes: el ticket no los lleva y el test CA5 prohíbe esas palabras en cualquier renglón). */
        foreach (['CONTROL DE MOVIMIENTO', 'Uso interno - no es comprobante'] as $position => $heading) {
            foreach (TextoDeTicket::partir($heading, $chars) as $piece) {
                $padding = max(0, (int) floor(($chars - TextoDeTicket::largo($piece)) / 2));
                $entries[] = [
                    'text' => str_repeat(' ', $padding) . $piece,
                    'kind' => $position === 0 ? 'title' : 'text',
                ];
            }
        }

        $entries[] = $separator;

        /** Datos del movimiento: número, fecha (zona horaria de la app) y depósitos. */
        $created_at = $movement->created_at;
        $header_texts = [
            'Movimiento N° ' . $movement->num,
            'Fecha: ' . (is_null($created_at) ? '-' : $created_at->format('d/m/Y H:i')),
            'Origen: ' . self::address_name($movement->from_address),
            'Destino: ' . self::address_name($movement->to_address),
        ];
        foreach ($header_texts as $header_text) {
            foreach (TextoDeTicket::partir(TextoDeTicket::limpiar($header_text), $chars) as $piece) {
                $entries[] = ['text' => $piece, 'kind' => 'text'];
            }
        }

        $entries[] = $separator;

        /** Renglones del pivot, en el orden en que se cargaron (artículos borrados incluidos). */
        $rows = self::rows($movement);

        foreach (self::item_lines($rows, $chars) as $item_line) {
            $entries[] = ['text' => $item_line, 'kind' => 'text'];
        }

        $entries[] = $separator;

        $entries[] = ['text' => 'Renglones: ' . count($rows), 'kind' => 'text'];

        /** Observación, si hay. Conserva los saltos de línea que escribió el usuario. */
        $notes = TextoDeTicket::limpiar($movement->notes, true);
        if (trim($notes) !== '') {
            $entries[] = ['text' => 'Observación:', 'kind' => 'text'];
            foreach (TextoDeTicket::partir($notes, $chars) as $piece) {
                $entries[] = ['text' => $piece, 'kind' => 'text'];
            }
        }

        return $entries;
    }

    /**
     * Nombre de un depósito para el ticket.
     *
     * @param  \App\Models\Address|null  $address
     * @return string  La calle del depósito o "-" si no tiene.
     */
    protected static function address_name($address)
    {
        if (is_null($address) || trim((string) $address->street) === '') {
            return '-';
        }

        return (string) $address->street;
    }

    /**
     * Los renglones del movimiento con todo lo que hace falta para imprimirlos, sin N+1: las
     * variantes se traen en UNA consulta. Incluye artículos borrados (soft delete).
     *
     * @param  \App\Models\DepositMovement  $movement
     * @return array<int, array<string, mixed>>  Cada uno: amount, name, code, variant.
     */
    protected static function rows(DepositMovement $movement)
    {
        $articles = $movement->articles()
            ->withTrashed()
            ->orderBy('article_deposit_movement.id', 'ASC')
            ->get();

        /** Ids de variantes usadas por los renglones. */
        $variant_ids = [];
        foreach ($articles as $article) {
            if (!empty($article->pivot->article_variant_id)) {
                $variant_ids[] = (int) $article->pivot->article_variant_id;
            }
        }

        /** Variantes indexadas por id (una sola consulta). */
        $variants = [];
        if (count($variant_ids) > 0) {
            $variants = ArticleVariant::whereIn('id', array_unique($variant_ids))->get()->keyBy('id');
        }

        $rows = [];
        foreach ($articles as $article) {
            $variant_id = $article->pivot->article_variant_id;
            $variant = (!empty($variant_id) && isset($variants[$variant_id])) ? $variants[$variant_id] : null;

            $rows[] = [
                'amount'  => $article->pivot->amount,
                'name'    => (string) $article->name,
                'code'    => self::article_code($article, $variant),
                'variant' => is_null($variant) ? null : (string) $variant->variant_description,
            ];
        }

        return $rows;
    }

    /**
     * Los renglones de texto de los artículos: cantidad alineada a la derecha, nombre partido
     * con sangría, y debajo la variante y el código.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  int  $chars  Caracteres por renglón (N).
     * @return array<int, string>
     */
    protected static function item_lines(array $rows, $chars)
    {
        /** Cantidades formateadas y el ancho de la más larga (W). */
        $amounts = [];
        $amount_width = 0;
        foreach ($rows as $index => $row) {
            $amounts[$index] = self::format_amount($row['amount']);
            $amount_width = max($amount_width, TextoDeTicket::largo($amounts[$index]));
        }

        /** Sangría (S): la cantidad más un espacio. */
        $indent_width = $amount_width + 1;

        /** Si al nombre le quedan al menos 12 caracteres, va al lado de la cantidad. */
        $inline = ($chars - $indent_width) >= self::MIN_NAME_WIDTH;

        /** Sangría que llevan los renglones que siguen a la cantidad. */
        $indent = str_repeat(' ', $inline ? $indent_width : 2);

        $lines = [];

        foreach ($rows as $index => $row) {

            $name_pieces = TextoDeTicket::partir(
                TextoDeTicket::limpiar($row['name']),
                $chars - TextoDeTicket::largo($indent)
            );

            if ($inline) {
                $lines[] = str_pad($amounts[$index], $amount_width, ' ', STR_PAD_LEFT) . ' ' . $name_pieces[0];
                $name_pieces = array_slice($name_pieces, 1);
            } else {
                $lines[] = $amounts[$index];
            }

            foreach ($name_pieces as $piece) {
                $lines[] = $indent . $piece;
            }

            /** Detalles opcionales con la misma sangría. */
            $details = [];
            if (!is_null($row['variant']) && trim($row['variant']) !== '') {
                $details[] = 'Var: ' . $row['variant'];
            }
            if (!is_null($row['code'])) {
                $details[] = 'Cód: ' . $row['code'];
            }

            foreach ($details as $detail) {
                $detail_pieces = TextoDeTicket::partir(
                    TextoDeTicket::limpiar($detail),
                    $chars - TextoDeTicket::largo($indent)
                );
                foreach ($detail_pieces as $piece) {
                    $lines[] = $indent . $piece;
                }
            }
        }

        return $lines;
    }

    /**
     * Los bytes ESC/POS del ticket: tabla CP850, cada renglón con su salto de línea (los
     * separadores no), el título en negrita y un solo corte de papel al final.
     *
     * @param  array<int, array<string, string>>  $entries
     * @return string
     */
    protected static function bytes(array $entries)
    {
        /** Arranca con la tabla CP850, sin negrita y en tamaño normal (por si quedó a medias). */
        $output = TicketComanderaEscPos::INICIO . TicketComanderaEscPos::NEGRITA_NO . TicketComanderaEscPos::TAMANO_NORMAL;

        foreach ($entries as $entry) {

            $text_bytes = TextoDeTicket::a_cp850($entry['text']);

            if ($entry['kind'] === 'title') {
                $output .= TicketComanderaEscPos::NEGRITA_SI . $text_bytes . "\n" . TicketComanderaEscPos::NEGRITA_NO;
                continue;
            }

            if ($entry['kind'] === 'sep') {
                $output .= $text_bytes;
                continue;
            }

            $output .= $text_bytes . "\n";
        }

        return $output . TicketComanderaEscPos::CORTE;
    }
}
