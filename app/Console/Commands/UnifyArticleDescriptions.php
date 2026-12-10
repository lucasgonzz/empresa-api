<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\ArticleChannelDescriptionHelper;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Unifica las filas de la tabla `descriptions` en el único campo Categoría (`general_description`)
 * de cada artículo (misión descripcion-articulo-por-canal, 10/12/2026).
 *
 * Qué hace por artículo legado (`general_description_source` null) con al menos una fila válida:
 *  - proyecta las filas, en orden, como HTML saneado (título escapado como texto, contenido HTML seguro o
 *    texto plano con saltos) en `general_description` y deja `general_description_source = 'rows'`;
 *  - deja en `descripcion` el texto visible de esa proyección (el buscador interno);
 *  - si `descripcion` tenía otro texto (que las filas ocultaban), lo guarda en `general_description_backup`
 *    y NO lo publica.
 *
 * Garantías: no borra ni modifica las filas de `descriptions` (metadata de IA incluida), no toca
 * `articles.updated_at` (clave del sync de la SPA), no dispara observers ni jobs (todo con Query Builder),
 * es transaccional con lock de fila por artículo e idempotente (una segunda pasada no encuentra
 * artículos legados que unificar). Los artículos 'manual' o ya 'rows' no se tocan; las filas sin título
 * ni contenido no cuentan.
 *
 * Errores: un artículo que falla se informa (`Artículo <id>: <mensaje>`) y no interrumpe a los demás; al
 * final el comando sale con código distinto de cero si hubo algún error (0 si todo salió bien), así un
 * script o el scheduler lo detecta. Como es idempotente, se puede volver a correr para reintentar.
 *
 * Uso:
 *   php artisan articles:unify-descriptions --dry-run                 # simula, todos los negocios
 *   php artisan articles:unify-descriptions --dry-run --user_id=12    # simula un negocio
 *   php artisan articles:unify-descriptions --user_id=12              # aplica a un negocio
 *
 * 🔴 No se corre contra producción desde la misión: lo ejecuta el Coordinador, negocio por negocio y con el
 * OK de Lucas, después de revisar la simulación y 3–5 fichas.
 */
class UnifyArticleDescriptions extends Command
{
    /**
     * @var string
     */
    protected $signature = 'articles:unify-descriptions
                            {--dry-run : Simula: informa qué haría, sin escribir nada}
                            {--user_id= : Limita el lote al negocio (dueño) indicado}';

    /**
     * @var string
     */
    protected $description = 'Unifica las filas de descriptions en el campo Categoría de cada artículo (con --dry-run simula)';

    /**
     * Cuántos artículos legados se leen por tanda dentro de cada negocio.
     *
     * @var int
     */
    const CHUNK_SIZE = 200;

    /**
     * Cuántos ids de artículos de ejemplo se informan por negocio para revisar las fichas a mano.
     *
     * @var int
     */
    const SAMPLE_SIZE = 5;

    /**
     * Recorre los negocios (sólo dueños, owner_id NULL) y unifica sus artículos legados.
     *
     * @return int Código de salida: 0 si todo salió bien; 1 si algún artículo falló o el parámetro es inválido.
     *             Un artículo con error se informa (id y mensaje) y los demás se siguen procesando.
     */
    public function handle()
    {
        $dry_run = (bool) $this->option('dry-run');
        $user_id = $this->option('user_id');

        if ($user_id !== null && $user_id !== '' && ! ctype_digit((string) $user_id)) {
            $this->error('--user_id tiene que ser el número del negocio (dueño).');

            return 1;
        }

        $this->info($dry_run ? 'SIMULACIÓN: no se escribe nada.' : 'Unificando descripciones de artículos.');

        $resumen = [];

        $owners = User::query()->whereNull('owner_id');

        if ($user_id !== null && $user_id !== '') {
            $owners->where('id', (int) $user_id);
        }

        $owners->chunkById(200, function ($users) use ($dry_run, &$resumen) {
            foreach ($users as $user) {
                $resumen[] = $this->unify_owner($user, $dry_run);
            }
        });

        $this->table(
            ['Negocio', 'Con filas', 'Unificados', 'Con texto respaldado', 'Sin filas válidas', 'Con error'],
            array_map(function ($fila) {
                return [
                    $fila['user_id'].' '.$fila['name'], $fila['legacy_with_rows'], $fila['unified'],
                    $fila['with_backup'], $fila['skipped_no_valid_rows'], $fila['errors'],
                ];
            }, $resumen)
        );

        // JSON para revisar la simulación (incluye ids de ejemplo para mirar 3–5 fichas por negocio).
        $this->line(json_encode([
            'dry_run' => $dry_run,
            'owners'  => $resumen,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $con_error = array_sum(array_column($resumen, 'errors'));

        if ($con_error > 0) {
            $this->error($con_error.' artículo(s) con error (detalle arriba, uno por línea). El resto se procesó; se puede volver a correr.');

            return 1;
        }

        return 0;
    }

    /**
     * Unifica los artículos legados de un negocio.
     *
     * Candidatos: artículos del dueño con `general_description_source` NULL y al menos una fila en
     * `descriptions` (incluye los eliminados en papelera: si se restauran no tienen que perder las filas).
     *
     * @param User $user Dueño del negocio.
     * @param bool $dry_run Si es true no escribe.
     * @return array<string, mixed> Conteos del negocio e ids de ejemplo.
     */
    protected function unify_owner(User $user, $dry_run)
    {
        $conteo = [
            'user_id'               => $user->id,
            'name'                  => (string) ($user->company_name ?: $user->name),
            'legacy_with_rows'      => 0,
            'unified'               => 0,
            'with_backup'           => 0,
            'skipped_no_valid_rows' => 0,
            'errors'                => 0,
            'sample_article_ids'    => [],
        ];

        // Sólo el id: la fila entera trae el vector de embedding (~29 KB por artículo).
        $query = DB::table('articles')
            ->select('id')
            ->where('user_id', $user->id)
            ->whereNull('general_description_source')
            ->whereExists(function ($sub) {
                $sub->select(DB::raw(1))->from('descriptions')->whereColumn('descriptions.article_id', 'articles.id');
            });

        // chunkById pagina por id: las filas que pasan a 'rows' salen del filtro sin saltear a las demás.
        $query->chunkById(self::CHUNK_SIZE, function ($articles) use ($dry_run, &$conteo) {
            foreach ($articles as $article) {
                $conteo['legacy_with_rows']++;

                try {
                    $resultado = ArticleChannelDescriptionHelper::unify_article($article->id, $dry_run);
                } catch (\Throwable $e) {
                    $conteo['errors']++;
                    $this->error('Artículo '.$article->id.': '.$e->getMessage());
                    continue;
                }

                if ($resultado === 'skipped_no_valid_rows') {
                    $conteo['skipped_no_valid_rows']++;
                } elseif ($resultado === 'unified' || $resultado === 'unified_with_backup') {
                    $conteo['unified']++;

                    if ($resultado === 'unified_with_backup') {
                        $conteo['with_backup']++;
                    }

                    if (count($conteo['sample_article_ids']) < self::SAMPLE_SIZE) {
                        $conteo['sample_article_ids'][] = (int) $article->id;
                    }
                }
            }
        }, 'id');

        return $conteo;
    }
}
