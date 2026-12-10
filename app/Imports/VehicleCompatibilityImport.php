<?php

namespace App\Imports;

use App\Http\Controllers\Helpers\import\excel\ExcelWorkbookReader;
use App\Models\Article;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/** Lee la primera hoja del Excel de compatibilidades y resuelve códigos de ese comercio. */
class VehicleCompatibilityImport
{
    /** Encabezados aceptados, con independencia de caso, espacios o tildes. */
    const HEADINGS = [
        'codigo_interno' => 'internal_code',
        'codigo_proveedor' => 'provider_code',
        'marca' => 'brand',
        'modelo' => 'model',
        'version' => 'version',
        'motor' => 'version',
        'anio_desde' => 'year_from',
        'ano_desde' => 'year_from',
        'anio_hasta' => 'year_to',
        'ano_hasta' => 'year_to',
        'observacion' => 'observation',
    ];

    /**
     * Devuelve filas no vacías conservando su número físico de la planilla.
     * @param string $path
     * @return Generator
     */
    public function rows(string $path): Generator
    {
        $this->check_archive($path);
        try {
            $sheet = ExcelWorkbookReader::abrir($path);
        } catch (RuntimeException $error) {
            throw new InvalidArgumentException(ExcelWorkbookReader::MENSAJE_ARCHIVO_ILEGIBLE, 0, $error);
        }

        $columns = null;
        try {
            foreach ($sheet->filas() as $row_number => $row) {
                $cells = $row->getCells();
                if ($columns === null) {
                    $columns = $this->columns($cells);
                    continue;
                }

                $data = [];
                foreach ($columns as $position => $key) {
                    $data[$key] = isset($cells[$position]) ? $cells[$position]->getValue() : null;
                }
                $has_values = array_filter($data, function ($value) {
                    return $value !== null && (!is_string($value) || trim($value) !== '');
                });
                if ($has_values !== []) {
                    yield $row_number => $data;
                }
            }
        } finally {
            $sheet->cerrar();
        }

        if ($columns === null) {
            throw new InvalidArgumentException('La primera hoja está vacía.');
        }
    }

    /**
     * Rechaza archivos que no son un libro o descomprimen un volumen desproporcionado.
     * @param string $path
     */
    private function check_archive(string $path): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException(ExcelWorkbookReader::MENSAJE_ARCHIVO_ILEGIBLE);
        }

        try {
            $size = 0;
            for ($position = 0; $position < $zip->numFiles; $position++) {
                $entry = $zip->statIndex($position);
                $size += $entry['size'] ?? 0;
                if ($size > 100 * 1024 * 1024 || $zip->numFiles > 1000) {
                    throw new InvalidArgumentException('El contenido del Excel es demasiado grande. Dividilo en varios archivos.');
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Resuelve encabezados de la primera fila, sin exigir orden fijo.
     * @param array $cells
     * @return array
     */
    protected function columns(array $cells): array
    {
        $columns = [];
        foreach ($cells as $position => $cell) {
            $value = $cell->getValue();
            if (!is_string($value)) {
                continue;
            }
            $name = Str::slug($value, '_');
            $name = $name === 'codigo_de_proveedor' ? 'codigo_proveedor' : $name;
            if (!isset(static::HEADINGS[$name])) {
                continue;
            }
            $key = static::HEADINGS[$name];
            if (in_array($key, $columns, true)) {
                throw new InvalidArgumentException("El encabezado {$name} aparece más de una vez.");
            }
            $columns[$position] = $key;
        }

        if (array_diff($this->required_columns(), $columns)
            || !array_intersect(['internal_code', 'provider_code'], $columns)) {
            throw new InvalidArgumentException($this->missing_columns_message());
        }
        return $columns;
    }

    /**
     * Claves que la primera fila tiene que traer (además de un encabezado de código).
     * @return array
     */
    protected function required_columns(): array
    {
        return ['brand', 'model', 'year_from', 'year_to'];
    }

    /**
     * Mensaje cuando faltan encabezados obligatorios.
     * @return string
     */
    protected function missing_columns_message(): string
    {
        return 'La primera fila debe incluir marca, modelo, año desde, año hasta y al menos un encabezado de código.';
    }

    /**
     * Busca por código interno, por proveedor o por ambos. Confirma que quede un solo artículo.
     * @param int $owner_id
     * @param array $row
     * @return Article
     */
    public static function article_for_codes(int $owner_id, array $row): Article
    {
        $internal = self::code($row['internal_code'] ?? null);
        $supplier = self::code($row['provider_code'] ?? null);
        if ($internal === null && $supplier === null) {
            throw new InvalidArgumentException('Ingresá un código interno o de proveedor.');
        }

        $internal_ids = $internal === null ? [] : Article::where('user_id', $owner_id)
            ->where('sku', $internal)->whereRaw('BINARY sku = ?', [$internal])->limit(2)->pluck('id')->all();
        $supplier_ids = $supplier === null ? [] : self::provider_article_ids($owner_id, $supplier);
        if (count($internal_ids) > 1 || count($supplier_ids) > 1) {
            throw new InvalidArgumentException('El código corresponde a más de un artículo.');
        }
        if (($internal !== null && !$internal_ids) || ($supplier !== null && !$supplier_ids)) {
            throw new InvalidArgumentException('No encontramos un artículo con el código indicado.');
        }
        if ($internal_ids && $supplier_ids && (int) $internal_ids[0] !== (int) $supplier_ids[0]) {
            throw new InvalidArgumentException('El código interno y el de proveedor corresponden a artículos distintos.');
        }

        // La importación y la ficha comparten el bloqueo de artículo para evitar perder escrituras.
        $article = Article::where('user_id', $owner_id)->whereKey($internal_ids[0] ?? $supplier_ids[0])
            ->lockForUpdate()->first();
        if ($article === null) {
            throw new InvalidArgumentException('El artículo dejó de estar disponible.');
        }

        // La selección pudo usar una lectura anterior. Revisamos el código actual antes de escribir.
        $internal_changed = $internal !== null && $article->getRawOriginal('sku') !== $internal;
        $supplier_changed = $supplier !== null && $article->getRawOriginal('provider_code') !== $supplier
            && self::provider_pivot_query($owner_id, $supplier)->where('pivot.article_id', $article->id)
                ->sharedLock()->first(['pivot.id']) === null;
        if ($internal_changed || $supplier_changed) {
            throw new InvalidArgumentException('El código del artículo cambió durante la importación. Revisá la fila.');
        }
        return $article;
    }

    /**
     * Conserva la comparación exacta y cuenta artículos distintos, aun si comparten varios proveedores.
     * @param int $owner_id
     * @param string $code
     * @return array
     */
    private static function provider_article_ids(int $owner_id, string $code): array
    {
        $from_main_provider = Article::where('user_id', $owner_id)->where('provider_code', $code)
            ->whereRaw('BINARY provider_code = ?', [$code])->limit(2)->pluck('id')->all();

        // El DISTINCT va antes de LIMIT: dos proveedores del mismo artículo no deben ocultar un segundo artículo.
        $from_pivot = self::provider_pivot_query($owner_id, $code)
            ->distinct()->limit(2)->pluck('pivot.article_id')->all();

        return array_values(array_unique(array_merge($from_main_provider, $from_pivot)));
    }

    /**
     * Resuelve el código sólo en relaciones entre artículos y proveedores del dueño.
     * @param int $owner_id
     * @param string $code
     * @return \Illuminate\Database\Query\Builder
     */
    private static function provider_pivot_query(int $owner_id, string $code)
    {
        return DB::table('article_provider as pivot')
            ->join('articles as article', 'article.id', '=', 'pivot.article_id')
            ->join('providers as supplier', 'supplier.id', '=', 'pivot.provider_id')
            ->where('article.user_id', $owner_id)->where('supplier.user_id', $owner_id)
            ->whereNull('article.deleted_at')->whereNull('supplier.deleted_at')
            ->where('pivot.provider_code', $code)->whereRaw('BINARY pivot.provider_code = ?', [$code]);
    }

    /**
     * Interpreta celdas de código sin recortar ceros de la representación textual.
     * @param mixed $value
     * @return string|null
     */
    private static function code($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) && !is_int($value) && !(is_float($value) && floor($value) === $value)) {
            throw new InvalidArgumentException('Ingresá los códigos como texto en Excel.');
        }

        $text = is_float($value) ? sprintf('%.0F', $value) : trim((string) $value);
        if (mb_strlen($text) > 255) {
            throw new InvalidArgumentException('El código debe tener hasta 255 caracteres.');
        }
        return $text === '' ? null : $text;
    }
}
