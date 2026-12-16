<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Acelera el conteo agrupado de marcas publicadas en la tienda.
 *
 * Las cuatro columnas iniciales son condiciones de igualdad. InnoDB puede
 * recorrer ese segmento del índice ordenado por marca sin volver a la tabla.
 */
class AddStoreBrandCountIndexToArticlesTable extends Migration
{
    /** Nombre fijo para reconocer también el índice agregado en una intervención operativa. */
    const INDEX = 'art_tienda_marca_idx';

    /** Orden exacto de las columnas de la migración y de la intervención en Servian. */
    const COLUMNS = ['user_id', 'status', 'online', 'deleted_at', 'brand_id'];

    /**
     * Agrega el índice en línea en las tablas InnoDB que lo necesitan.
     * @return void
     */
    public function up(): void
    {
        if (! $this->can_manage_index() || $this->has_expected_index()) {
            return;
        }

        $this->run_online_alter(
            'ALTER TABLE `articles` ADD INDEX `' . self::INDEX . '` (`'
            . implode('`, `', self::COLUMNS) . '`), ALGORITHM=INPLACE, LOCK=NONE'
        );
    }

    /**
     * Retira únicamente el índice de esta migración, sin bloquear escrituras deliberadamente.
     * @return void
     */
    public function down(): void
    {
        if (! $this->can_manage_index() || ! $this->has_expected_index()) {
            return;
        }

        $this->run_online_alter(
            'ALTER TABLE `articles` DROP INDEX `' . self::INDEX . '`, ALGORITHM=INPLACE, LOCK=NONE'
        );
    }

    /**
     * Identifica un motor compatible con el índice en línea.
     * @return bool
     */
    private function can_manage_index(): bool
    {
        // Usamos el motor de la tabla y no el motor predeterminado de la instancia.
        $engine = DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', 'articles')
            ->value('ENGINE');

        if (is_null($engine)) {
            return false;
        }

        if (strcasecmp($engine, 'InnoDB') !== 0) {
            // En un motor antiguo el índice es opcional: se evita un ALTER bloqueante.
            Log::warning('Se omitió el índice de marcas de tienda porque articles no es InnoDB.', [
                'indice' => self::INDEX,
                'motor'  => $engine,
            ]);

            return false;
        }

        return true;
    }

    /**
     * Reconoce el índice exacto sin adoptar ni quitar otro índice con el mismo nombre.
     * @return bool
     * @throws \RuntimeException Si el nombre está ocupado por un índice diferente.
     */
    private function has_expected_index(): bool
    {
        // La inspección incluye el orden, la unicidad y que ninguna columna sea un prefijo.
        $index = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', 'articles')
            ->where('INDEX_NAME', self::INDEX)
            ->orderBy('SEQ_IN_INDEX')
            ->get(['COLUMN_NAME', 'NON_UNIQUE', 'SUB_PART']);

        if ($index->isEmpty()) {
            return false;
        }

        // Un índice manual sólo se adopta si respeta la definición completa.
        $columns = $index->pluck('COLUMN_NAME')->all();
        $has_different_definition = $index->contains(function ($column) {
            return (int) $column->NON_UNIQUE !== 1 || ! is_null($column->SUB_PART);
        });

        if ($columns !== self::COLUMNS || $has_different_definition) {
            throw new \RuntimeException('El índice art_tienda_marca_idx ya existe con otra definición.');
        }

        return true;
    }

    /**
     * Ejecuta el ALTER online sin esperar más de cinco segundos por el bloqueo de metadatos.
     * @param string $statement ALTER de esquema con ALGORITHM=INPLACE y LOCK=NONE.
     * @return void
     */
    private function run_online_alter(string $statement): void
    {
        // Conservamos la configuración de la sesión incluso cuando el ALTER falla.
        $previous_timeout = (int) DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS timeout')->timeout;
        DB::statement('SET SESSION lock_wait_timeout = ' . min($previous_timeout, 5));

        try {
            DB::statement($statement);
        } finally {
            DB::statement('SET SESSION lock_wait_timeout = ' . $previous_timeout);
        }
    }
}
