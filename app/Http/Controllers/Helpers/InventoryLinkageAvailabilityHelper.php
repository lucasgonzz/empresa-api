<?php

namespace App\Http\Controllers\Helpers;

use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Disponibilidad de las copias vinculadas (ticket #222).
 *
 * El vínculo de inventario transmite DISPONIBILIDAD, nunca cantidades del proveedor:
 *  - origen con stock > 0  → la copia queda "disponible sin cantidad" (articles.stock = NULL);
 *  - origen con stock <= 0 → la copia queda "agotada" (articles.stock = 0).
 *
 * Regla única ("copia sin inventario propio"). Una copia sólo se toca si:
 *  - es de un usuario cliente vivo de una vinculación del dueño del origen y apunta al origen por
 *    `provider_article_id`;
 *  - ni la copia ni el origen están en la papelera;
 *  - no tiene movimientos de stock propios, ni variantes, ni filas de depósito con cantidad distinta de 0;
 *  - su stock es NULL o 0 (cualquier otro valor es stock propio);
 *  - no hay otra copia viva del mismo origen en el mismo cliente (duplicada = ambigua);
 *  - el origen tiene control de stock (stock no NULL).
 *
 * Sólo cambia `articles.stock` de la copia (ni `updated_at`, ni `stock_updated_at`, ni depósitos, variantes,
 * movimientos, publicación o imágenes). La escritura es condicional y atómica: el estado del origen y de la
 * copia se vuelve a verificar dentro de la misma sentencia UPDATE, así un reintento no cambia nada y dos
 * transiciones concurrentes del origen convergen al último valor confirmado.
 *
 * Los métodos son de instancia (se resuelve con app()) para poder sustituir la clase en los tests.
 */
class InventoryLinkageAvailabilityHelper
{
    use DetectsConcurrencyErrors;

    /** Motivo de exclusión: la copia tiene movimientos de stock propios. */
    const MOTIVO_MOVIMIENTOS = 'movimientos propios';

    /** Motivo de exclusión: la copia tiene una fila de depósito con cantidad. */
    const MOTIVO_DEPOSITOS = 'depósitos con cantidad';

    /** Motivo de exclusión: la copia tiene variantes. */
    const MOTIVO_VARIANTES = 'variantes';

    /** Motivo de exclusión: la copia tiene un stock propio (distinto de NULL y de 0). */
    const MOTIVO_STOCK_PROPIO = 'stock propio';

    /** Motivo de exclusión: hay más de una copia viva del mismo origen en el mismo cliente. */
    const MOTIVO_DUPLICADA = 'copia duplicada';

    /** Motivo de exclusión: el origen no controla stock (NULL), no se sabe si está disponible. */
    const MOTIVO_ORIGEN_SIN_CONTROL = 'origen sin control de stock';

    /** Tamaño de las tandas de ids en las sentencias IN (...). */
    const TANDA = 500;

    /**
     * Ids de los usuarios cliente vivos de las vinculaciones de un dueño (una sola consulta). Ignora
     * clientes en la papelera y clientes sin cuenta de ComercioCity.
     *
     * @param  int $owner_id Dueño del inventario origen (proveedor).
     * @return array Lista de ids de usuario (enteros, sin repetidos).
     */
    public function client_user_ids_for_owner($owner_id)
    {
        $ids = DB::table('inventory_linkages as il')
            ->join('clients as cl', 'cl.id', '=', 'il.client_id')
            ->where('il.user_id', $owner_id)
            ->whereNull('cl.deleted_at')
            ->whereNotNull('cl.comercio_city_user_id')
            ->distinct()
            ->pluck('cl.comercio_city_user_id')
            ->all();

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Copias del dueño que necesitan cambiar su disponibilidad, más las que se excluyeron y por qué.
     * Es sólo lectura. La selección va en un SELECT (no en el UPDATE) porque MySQL no deja consultar la
     * tabla que se actualiza (error 1093) y así se detectan las copias duplicadas.
     *
     * @param  int        $owner_id        Dueño del inventario origen.
     * @param  array      $client_user_ids Usuarios cliente a considerar.
     * @param  array|null $origin_ids      Ids de orígenes a considerar (null = todos).
     * @return array ['candidates' => filas, 'excluded' => [motivo => [copy_id, ...]]]
     */
    public function diagnose($owner_id, array $client_user_ids, $origin_ids = null)
    {
        $resultado = ['candidates' => [], 'excluded' => []];

        if (empty($client_user_ids) || (is_array($origin_ids) && empty($origin_ids))) {
            return $resultado;
        }

        // Tandas de clientes y de orígenes para no armar IN gigantes.
        $tandas_de_origenes = is_array($origin_ids) ? array_chunk(array_values($origin_ids), self::TANDA) : [null];

        foreach (array_chunk(array_values($client_user_ids), self::TANDA) as $clientes) {
            foreach ($tandas_de_origenes as $origenes) {
                $filas = $this->select_copies($owner_id, $clientes, $origenes);

                foreach ($filas as $fila) {
                    $this->classify_row($fila, $resultado);
                }
            }
        }

        return $resultado;
    }

    /**
     * Copias que necesitan cambiar su disponibilidad (sin las excluidas).
     *
     * @param  int        $owner_id        Dueño del inventario origen.
     * @param  array      $client_user_ids Usuarios cliente a considerar.
     * @param  array|null $origin_ids      Ids de orígenes (null = todos).
     * @return array Filas con copy_id, origin_id, client_user_id, stock_before, stock_after.
     */
    public function find_candidates($owner_id, array $client_user_ids, $origin_ids = null)
    {
        return $this->diagnose($owner_id, $client_user_ids, $origin_ids)['candidates'];
    }

    /**
     * Escribe los candidatos con dos UPDATE condicionales atómicos (uno por sentido). Cada sentencia
     * vuelve a exigir, en la propia base, el estado del origen y que la copia siga sin inventario propio;
     * lo que cambió entre la selección y la escritura no se toca y se informa.
     *
     * @param  array $candidates Filas de find_candidates().
     * @return array ['disponible' => copias pasadas a NULL, 'agotado' => copias pasadas a 0,
     *                'en_el_medio' => candidatas que cambiaron antes de escribir y no se tocaron]
     */
    public function apply(array $candidates)
    {
        // Ids a pasar a disponible (NULL) y a agotado (0), según el stock destino de cada candidata.
        $a_disponible = [];
        $a_agotado = [];

        foreach ($candidates as $candidata) {
            $fila = (array) $candidata;
            if (is_null($fila['stock_after'])) {
                $a_disponible[] = (int) $fila['copy_id'];
            } else {
                $a_agotado[] = (int) $fila['copy_id'];
            }
        }

        $disponible = 0;
        $agotado = 0;

        foreach (array_chunk($a_disponible, self::TANDA) as $ids) {
            $disponible += $this->update_copies($ids, true);
        }

        foreach (array_chunk($a_agotado, self::TANDA) as $ids) {
            $agotado += $this->update_copies($ids, false);
        }

        return [
            'disponible'  => $disponible,
            'agotado'     => $agotado,
            'en_el_medio' => count($a_disponible) + count($a_agotado) - $disponible - $agotado,
        ];
    }

    /**
     * Gancho del movimiento de stock del origen: propaga la disponibilidad a sus copias. Decide con el
     * estado del origen en la base, no con el modelo en memoria.
     *
     * @param  \App\Models\Article $article Origen que acaba de cambiar de stock.
     * @return int Cantidad de copias cuyo stock cambió.
     */
    public function propagate_from_origin($article)
    {
        return $this->propagate_for_origins($article->user_id, [$article->id]);
    }

    /**
     * Igual que propagate_from_origin() pero para varios orígenes de un mismo dueño (import por lote).
     *
     * @param  int   $owner_id   Dueño de los orígenes.
     * @param  array $origin_ids Ids de los orígenes que cambiaron.
     * @return int Cantidad de copias cuyo stock cambió.
     */
    public function propagate_for_origins($owner_id, array $origin_ids)
    {
        // Sin vinculaciones (el caso común) alcanza con una consulta.
        $client_user_ids = $this->client_user_ids_for_owner($owner_id);

        if (empty($client_user_ids) || empty($origin_ids)) {
            return 0;
        }

        $cambiadas = 0;

        foreach (array_chunk(array_values($origin_ids), self::TANDA) as $tanda) {
            $resultado = $this->apply($this->find_candidates($owner_id, $client_user_ids, $tanda));
            $cambiadas += $resultado['disponible'] + $resultado['agotado'];
        }

        if ($cambiadas > 0) {
            Log::info('Disponibilidad de copias vinculadas: ' . $cambiadas . ' copias actualizadas desde ' . count($origin_ids) . ' artículo(s) del proveedor ' . $owner_id . '.');
        }

        return $cambiadas;
    }

    /**
     * Versión del gancho que nunca rompe el movimiento del proveedor: cualquier falla se registra y el
     * reconciliador horario (check_inventory_linkages) lo vuelve a intentar. Única excepción: un deadlock
     * dentro de una transacción abierta (InnoDB ya la revirtió entera), que se relanza para no ocultar
     * el rollback.
     *
     * @param  \App\Models\Article $article Origen que acaba de cambiar de stock.
     * @return int Copias cambiadas (0 si falló).
     * @throws \Throwable Sólo si es un error de concurrencia con transacción abierta.
     */
    public function propagate_from_origin_safely($article)
    {
        try {
            return (int) $this->propagate_from_origin($article);
        } catch (\Throwable $e) {
            if (DB::transactionLevel() > 0 && $this->causedByConcurrencyError($e)) {
                throw $e;
            }

            $this->log_failure([$article->id], $e);

            return 0;
        }
    }

    /**
     * Igual que propagate_for_origins() pero sin romper nunca al llamador (import por lote, que ya
     * confirmó su transacción): ante cualquier falla deja el aviso y sigue.
     *
     * @param  int   $owner_id   Dueño de los orígenes.
     * @param  array $origin_ids Ids de los orígenes que cambiaron.
     * @return int Copias cambiadas (0 si falló).
     */
    public function propagate_for_origins_safely($owner_id, array $origin_ids)
    {
        try {
            return $this->propagate_for_origins($owner_id, $origin_ids);
        } catch (\Throwable $e) {
            $this->log_failure($origin_ids, $e);

            return 0;
        }
    }

    /**
     * Reconcilia las copias de UNA vinculación (reconciliador horario y comando de reparación).
     *
     * @param  \App\Models\InventoryLinkage $inventory_linkage Vinculación a reconciliar.
     * @param  array|null                   $origin_ids        Orígenes a considerar (null = todos).
     * @param  bool                         $write             false = sólo simula.
     * @return array ['candidates' => filas, 'excluded' => [motivo => ids], 'disponible' => n,
     *                'agotado' => n, 'en_el_medio' => n, 'respaldo' => ruta del respaldo.json de lo que
     *                realmente cambió (null si no cambió nada o es simulación), 'respaldo_error' => mensaje
     *                si no se pudo escribir el respaldo y por eso no se reparó (sólo en ese caso)]
     */
    public function reconcile_linkage($inventory_linkage, $origin_ids = null, $write = true)
    {
        $resultado = ['candidates' => [], 'excluded' => [], 'disponible' => 0, 'agotado' => 0, 'en_el_medio' => 0, 'respaldo' => null];

        $client = $inventory_linkage->client;

        // Cliente en la papelera o sin cuenta: no hay copias que reconciliar.
        if (is_null($client) || is_null($client->comercio_city_user_id)) {
            return $resultado;
        }

        $diagnostico = $this->diagnose($inventory_linkage->user_id, [(int) $client->comercio_city_user_id], $origin_ids);

        $resultado['candidates'] = $diagnostico['candidates'];
        $resultado['excluded'] = $diagnostico['excluded'];

        if ($write && !empty($diagnostico['candidates'])) {
            // Respaldo write-ahead: sin respaldo reversible no se repara este vínculo.
            $filas_respaldo = $this->backup_rows($diagnostico['candidates'], $inventory_linkage->id);
            $carpeta = $this->unique_backup_folder($inventory_linkage->user_id);
            $respaldo = $this->write_backup_file($carpeta, $filas_respaldo);

            if (!is_null($respaldo['error'])) {
                $resultado['respaldo_error'] = 'No se pudo escribir el respaldo en ' . $respaldo['ruta'] . ': no se reparó la disponibilidad de la vinculación '
                    . $inventory_linkage->id . ' (no se escribe sin respaldo). Revisá que ' . $this->backup_base_dir()
                    . ' exista y tenga permisos de escritura y espacio en disco; la próxima corrida lo reintenta.';

                return $resultado;
            }

            $escritura = $this->apply($diagnostico['candidates']);
            $resultado['disponible'] = $escritura['disponible'];
            $resultado['agotado'] = $escritura['agotado'];
            $resultado['en_el_medio'] = $escritura['en_el_medio'];
            $resultado['respaldo'] = $this->trim_backup_to_changed($respaldo['ruta'], $carpeta, $filas_respaldo);
        } else {
            // Simulación: se informa lo que pasaría.
            foreach ($diagnostico['candidates'] as $fila) {
                if (is_null($fila['stock_after'])) {
                    $resultado['disponible']++;
                } else {
                    $resultado['agotado']++;
                }
            }
        }

        return $resultado;
    }

    /**
     * Carpeta base de los respaldos del reconciliador (configurable con
     * `inventory_linkage.availability_backup_dir`, por ejemplo en los tests).
     *
     * @return string
     */
    public function backup_base_dir()
    {
        $configurada = config('inventory_linkage.availability_backup_dir');

        return rtrim(!empty($configurada) ? $configurada : storage_path('app/vinculacion-disponibilidad/reconciliador'), '/');
    }

    /**
     * Filas del respaldo (mismo formato que el comando vinculacion:disponibilidad-de-copias) de una lista
     * de candidatas de una vinculación.
     *
     * @param  array $candidates    Filas de find_candidates().
     * @param  int   $linkage_id    Vinculación a la que pertenecen.
     * @return array Filas con copia_id, origen_id, vinculacion_id, cliente_user_id, stock_antes, stock_despues.
     */
    public function backup_rows(array $candidates, $linkage_id)
    {
        $filas = [];

        foreach ($candidates as $candidata) {
            $filas[] = [
                'copia_id'        => $candidata['copy_id'],
                'origen_id'       => $candidata['origin_id'],
                'vinculacion_id'  => $linkage_id,
                'cliente_user_id' => $candidata['client_user_id'],
                'stock_antes'     => $candidata['stock_before'],
                'stock_despues'   => $candidata['stock_after'],
            ];
        }

        return $filas;
    }

    /**
     * Escribe el respaldo.json (version 1) en una carpeta, sin pisar uno existente. Nunca lanza.
     *
     * @param  string $carpeta Carpeta destino (se crea si no existe).
     * @param  array  $filas   Filas de backup_rows().
     * @return array ['ruta' => ruta del archivo, 'error' => null | 'existe' | 'escritura']
     */
    public function write_backup_file($carpeta, array $filas)
    {
        $ruta = rtrim($carpeta, '/') . '/respaldo.json';

        if (file_exists($ruta)) {
            return ['ruta' => $ruta, 'error' => 'existe'];
        }

        try {
            if (!is_dir($carpeta) && !@mkdir($carpeta, 0775, true) && !is_dir($carpeta)) {
                return ['ruta' => $ruta, 'error' => 'escritura'];
            }

            $contenido = json_encode([
                'version' => 1,
                'creado'  => date('c'),
                'filas'   => $filas,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

            if ($contenido === false || @file_put_contents($ruta, $contenido) === false) {
                return ['ruta' => $ruta, 'error' => 'escritura'];
            }
        } catch (\Throwable $e) {
            return ['ruta' => $ruta, 'error' => 'escritura'];
        }

        return ['ruta' => $ruta, 'error' => null];
    }

    /**
     * Carpeta de respaldo de una corrida del reconciliador: <base>/<AAAAMMDD-HHMMSS>-proveedor<id>, con un
     * sufijo -2, -3... si ya existe (dos vinculaciones del mismo proveedor en el mismo segundo).
     *
     * @param  int $owner_id Proveedor dueño de las vinculaciones.
     * @return string
     */
    protected function unique_backup_folder($owner_id)
    {
        $base = $this->backup_base_dir() . '/' . date('Ymd-His') . '-proveedor' . (int) $owner_id;
        $carpeta = $base;
        $contador = 2;

        while (file_exists($carpeta) && $contador < 1000) {
            $carpeta = $base . '-' . $contador;
            $contador++;
        }

        return $carpeta;
    }

    /**
     * Después de escribir, deja en el respaldo sólo las copias que REALMENTE cambiaron (su stock actual es
     * el de destino). Si ninguna cambió borra el archivo y su carpeta. Si no puede reescribirlo deja el
     * respaldo completo (revertir es condicional, así que sobrar filas es inofensivo).
     *
     * @param  string $ruta   Ruta del respaldo.json escrito antes de reparar.
     * @param  string $carpeta Carpeta del respaldo.
     * @param  array  $filas  Filas escritas (todas las candidatas).
     * @return string|null Ruta del respaldo vigente o null si no cambió nada.
     */
    protected function trim_backup_to_changed($ruta, $carpeta, array $filas)
    {
        $ids = [];
        foreach ($filas as $fila) {
            $ids[] = (int) $fila['copia_id'];
        }

        // Stock actual de cada candidata, leído en tandas.
        $actuales = [];
        foreach (array_chunk($ids, self::TANDA) as $tanda) {
            foreach (DB::table('articles')->whereIn('id', $tanda)->pluck('stock', 'id')->all() as $id => $stock) {
                $actuales[(int) $id] = is_null($stock) ? null : (float) $stock;
            }
        }

        $cambiadas = [];
        foreach ($filas as $fila) {
            $copia_id = (int) $fila['copia_id'];
            $destino = is_null($fila['stock_despues']) ? null : (float) $fila['stock_despues'];

            if (array_key_exists($copia_id, $actuales) && $actuales[$copia_id] === $destino) {
                $cambiadas[] = $fila;
            }
        }

        if (empty($cambiadas)) {
            @unlink($ruta);
            @rmdir($carpeta);

            return null;
        }

        if (count($cambiadas) < count($filas)) {
            $contenido = json_encode([
                'version' => 1,
                'creado'  => date('c'),
                'filas'   => $cambiadas,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

            if ($contenido !== false) {
                @file_put_contents($ruta, $contenido);
            }
        }

        return $ruta;
    }

    /**
     * SELECT de las copias de un lote de clientes con todo lo necesario para clasificarlas. Deja afuera
     * las que ya están como corresponde (origen > 0 con copia NULL, u origen <= 0 con copia en 0).
     *
     * @param  int        $owner_id Dueño del origen.
     * @param  array      $clientes Ids de usuarios cliente (una tanda).
     * @param  array|null $origenes Ids de orígenes (una tanda) o null para todos.
     * @return array Filas (objetos) de la consulta.
     */
    protected function select_copies($owner_id, array $clientes, $origenes)
    {
        $consulta = DB::table('articles as c')
            ->join('articles as o', 'o.id', '=', 'c.provider_article_id')
            ->where('o.user_id', $owner_id)
            ->whereNull('o.deleted_at')
            ->whereNull('c.deleted_at')
            ->whereIn('c.user_id', $clientes)
            ->whereRaw('(o.stock IS NULL OR NOT ((o.stock > 0 AND c.stock IS NULL) OR (o.stock <= 0 AND c.stock IS NOT NULL AND c.stock = 0)))');

        if (!is_null($origenes)) {
            $consulta->whereIn('o.id', $origenes);
        }

        return $consulta->selectRaw(
            'c.id AS copy_id, o.id AS origin_id, c.user_id AS client_user_id, c.stock AS copy_stock, o.stock AS origin_stock, '
            . 'EXISTS (SELECT 1 FROM stock_movements sm WHERE sm.article_id = c.id) AS has_movements, '
            . 'EXISTS (SELECT 1 FROM article_variants av WHERE av.article_id = c.id) AS has_variants, '
            . 'EXISTS (SELECT 1 FROM address_article aa WHERE aa.article_id = c.id AND aa.amount <> 0) AS has_deposits, '
            . '(SELECT COUNT(*) FROM articles d WHERE d.user_id = c.user_id AND d.provider_article_id = c.provider_article_id AND d.deleted_at IS NULL) AS live_copies'
        )->get()->all();
    }

    /**
     * Clasifica una fila: candidata a cambiar o excluida (con su motivo). Una copia con varios motivos
     * se informa por el primero, en el orden de las constantes MOTIVO_*.
     *
     * @param  object $fila      Fila de select_copies().
     * @param  array  $resultado Acumulador (por referencia): candidates y excluded.
     * @return void
     */
    protected function classify_row($fila, array &$resultado)
    {
        $copy_id = (int) $fila->copy_id;

        // Origen sin control de cantidad: no se sabe si está disponible, no se toca.
        if (is_null($fila->origin_stock)) {
            $resultado['excluded'][self::MOTIVO_ORIGEN_SIN_CONTROL][] = $copy_id;
            return;
        }

        $copy_stock = is_null($fila->copy_stock) ? null : (float) $fila->copy_stock;
        $origin_available = (float) $fila->origin_stock > 0;

        // Stock propio: ni NULL ni 0.
        if (!is_null($copy_stock) && $copy_stock != 0.0) {
            $resultado['excluded'][self::MOTIVO_STOCK_PROPIO][] = $copy_id;
            return;
        }

        // Transición que correspondería: origen disponible con copia en 0, u origen agotado con copia NULL.
        $stock_after = null;
        if ($origin_available && $copy_stock === 0.0) {
            $stock_after = null;
        } elseif (!$origin_available && is_null($copy_stock)) {
            $stock_after = 0.0;
        } else {
            return;
        }

        if ((int) $fila->has_movements > 0) {
            $resultado['excluded'][self::MOTIVO_MOVIMIENTOS][] = $copy_id;
            return;
        }

        if ((int) $fila->has_deposits > 0) {
            $resultado['excluded'][self::MOTIVO_DEPOSITOS][] = $copy_id;
            return;
        }

        if ((int) $fila->has_variants > 0) {
            $resultado['excluded'][self::MOTIVO_VARIANTES][] = $copy_id;
            return;
        }

        if ((int) $fila->live_copies > 1) {
            $resultado['excluded'][self::MOTIVO_DUPLICADA][] = $copy_id;
            return;
        }

        $resultado['candidates'][] = [
            'copy_id'        => $copy_id,
            'origin_id'      => (int) $fila->origin_id,
            'client_user_id' => (int) $fila->client_user_id,
            'stock_before'   => $copy_stock,
            'stock_after'    => $stock_after,
        ];
    }

    /**
     * UPDATE condicional de una tanda de copias en un sentido. Las condiciones (estado del origen, estado
     * actual de la copia y ausencia de inventario propio) se evalúan dentro de la sentencia.
     *
     * @param  array $ids           Ids de copias candidatas.
     * @param  bool  $to_available  true = pasar de 0 a NULL; false = pasar de NULL a 0.
     * @return int Filas realmente actualizadas.
     */
    protected function update_copies(array $ids, $to_available)
    {
        if (empty($ids)) {
            return 0;
        }

        $marcas = implode(',', array_fill(0, count($ids), '?'));

        // Valor nuevo y condiciones de origen/copia según el sentido.
        $nuevo = $to_available ? 'NULL' : '0';
        $condicion = $to_available
            ? 'o.stock > 0 AND c.stock = 0'
            : 'o.stock <= 0 AND c.stock IS NULL';

        $sql = 'UPDATE articles c INNER JOIN articles o ON o.id = c.provider_article_id '
            . 'SET c.stock = ' . $nuevo . ' '
            . 'WHERE c.id IN (' . $marcas . ') AND ' . $condicion . ' '
            . 'AND c.deleted_at IS NULL AND o.deleted_at IS NULL '
            . 'AND NOT EXISTS (SELECT 1 FROM stock_movements sm WHERE sm.article_id = c.id) '
            . 'AND NOT EXISTS (SELECT 1 FROM article_variants av WHERE av.article_id = c.id) '
            . 'AND NOT EXISTS (SELECT 1 FROM address_article aa WHERE aa.article_id = c.id AND aa.amount <> 0)';

        return (int) DB::update($sql, $ids);
    }

    /**
     * Deja el aviso de una propagación que falló (texto fijo: lo busca soporte).
     *
     * @param  array       $origin_ids Orígenes afectados.
     * @param  \Throwable  $e          Error ocurrido.
     * @return void
     */
    protected function log_failure(array $origin_ids, \Throwable $e)
    {
        Log::warning(
            'No se pudo actualizar la disponibilidad de las copias vinculadas del artículo ' . implode(', ', $origin_ids)
            . ': ' . $e->getMessage()
            . '. El movimiento de stock quedó guardado; el reconciliador horario (check_inventory_linkages) lo vuelve a intentar.'
        );
    }
}
