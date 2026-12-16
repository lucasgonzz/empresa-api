<?php

namespace App\Models;

use App\Services\MercadoLibre\ErrorHandler;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SyncToMeliArticle extends Model
{
    protected $guarded = [];

    /** El diagnóstico interno se conserva para soporte y no se serializa a la interfaz. */
    protected $hidden = ['error_message_crudo'];

    /** Expone las indicaciones preparadas por ComercioCity, también en registros históricos. */
    public function getErrorMessageAttribute($value): ?string
    {
        return ErrorHandler::mensaje_del_historial($value, $this->attributes['error_message_crudo'] ?? null);
    }


    /** `error_corregido` no es una columna: la calcula `scopeWithAll` y viaja como booleano. */
    protected $casts = [
        'error_corregido' => 'boolean',
    ];

    /**
     * Expresión SQL de "este error ya se corrigió": la fila terminó en error y DESPUÉS (id mayor)
     * hubo una exitosa (incluye "Con aviso") del mismo artículo y usuario. Misión
     * meli-salientes-errores (10/12/2026).
     *
     * Se calcula en la consulta, no se persiste: así no hay que mantenerla en cada sincronización ni
     * rellenar el historial, y ve filas de otros días y páginas (la SPA no podría).
     *
     * @return string
     */
    public static function sql_error_corregido()
    {
        return "(sync_to_meli_articles.status = 'error' AND EXISTS ("
            . "SELECT 1 FROM sync_to_meli_articles AS smp"
            . " WHERE smp.article_id = sync_to_meli_articles.article_id"
            . " AND smp.user_id = sync_to_meli_articles.user_id"
            . " AND smp.id > sync_to_meli_articles.id"
            . " AND smp.status = 'exitosa'))";
    }

    /**
     * Relaciones y columnas calculadas que consume la tabla (listado del día, errores vigentes y
     * el buscador general).
     *
     * @param \Illuminate\Database\Eloquent\Builder $q
     * @return void
     */
    function scopeWithAll($q) {
        $q->with('article');

        // Sólo si nadie eligió columnas antes: un `select` propio de quien llama no se pisa.
        if (is_null($q->getQuery()->columns)) {
            $q->select('sync_to_meli_articles.*')
              ->selectRaw(self::sql_error_corregido() . ' as error_corregido');
        }
    }

    /**
     * Columnas que el listado MUESTRA distinto de como están guardadas (ver "COLUMNAS MOSTRADAS"
     * en ColumnFiltersHelper): la lupa y el orden de "Estado" van por lo que se ve.
     *
     * Misión mercado-libre-pruebas (27/10/2026): la SPA muestra el estado traducido
     * (`sync_meli_estado_texto` de src/mixins/model_functions.js) y filtrar por "con error" no
     * encontraba nada porque se buscaba sobre `error`. Se cambia junto con esa función.
     *
     * @return array<string, string>  columna => expresión SQL de lo que la tabla muestra.
     */
    public static function columnas_mostradas_para_filtros()
    {
        $estado = "CASE"
            . " WHEN sync_to_meli_articles.status = 'pendiente' THEN 'En cola'"
            . " WHEN sync_to_meli_articles.status = 'en_progreso' THEN 'Enviando'"
            . " WHEN sync_to_meli_articles.status = 'exitosa' AND sync_to_meli_articles.error_message LIKE 'Aviso:%' THEN 'Con aviso'"
            . " WHEN sync_to_meli_articles.status = 'exitosa' THEN 'Actualizada'"
            // 🔴 Va ANTES que 'Con error': un error corregido también tiene status 'error'.
            . " WHEN " . self::sql_error_corregido() . " THEN 'Error corregido'"
            . " WHEN sync_to_meli_articles.status = 'error' THEN 'Con error'"
            . " ELSE sync_to_meli_articles.status END";

        return [
            'status' => 'CONVERT((' . $estado . ') USING utf8mb4) COLLATE utf8mb4_unicode_ci',
        ];
    }

    function article() {
        return $this->belongsTo(Article::class);
    }
}
