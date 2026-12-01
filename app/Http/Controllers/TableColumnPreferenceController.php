<?php

namespace App\Http\Controllers;

use App\Models\TableColumnPreference;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

class TableColumnPreferenceController extends Controller
{
    /**
     * Tipos de preference_type soportados:
     * - table: columnas visibles de la tabla principal de un modelo.
     * - search: columnas del modal de búsqueda de un modelo.
     * - form_has_many: columnas del formulario has_many embebido.
     * - global_search: props que entran en la búsqueda por texto del buscador general
     *   (guarda también, por columna, `keyword_mode`, y a nivel de fila el `settings` con el
     *   modo de búsqueda del modelo, ej: { "conector": "or" }).
     * - global_search_filters: filtros fijos que el usuario agrega al lado del buscador general
     *   (guarda por columna `filter_kind`, `operator`, `default_value` y `shortcut`).
     * - btm_*: columnas de una relación belongs_to_many puntual (ej: btm_provider_order_articles).
     * - search_*: columnas del modal de búsqueda de una relación con ámbito propio, es decir cuando
     *   el consumidor declara sus propias `props_to_show` (ej: search_provider_order_articles, el
     *   buscador de artículos dentro de una compra). El ámbito lo arma la SPA en
     *   `ModelForm.search_preference_scope()` como `<modelo padre>_<relación>`, y sirve para que un
     *   mismo modelo tenga columnas distintas según desde dónde se lo busque. Toda relación
     *   belongs_to_many de `empresa-spa/src/models` que declara sus propias `props_to_show` genera
     *   un ámbito así: son alrededor de 44 (medido el 17/8/2026; el conteo exacto varía según cómo
     *   se asocien las keys con su bloque, así que si el número importa hay que volver a barrer y
     *   no confiar en este comentario). Lo que sí es firme: ninguno de los ámbitos que la SPA
     *   puede generar hoy queda afuera del regex, y el más largo mide 53 caracteres
     *   (`search_pago_de_cliente_current_acount_payment_methods`) contra la columna
     *   `preference_type varchar(60)` — quedan 7 de margen.
     * - table_*: columnas de la tabla principal de un modelo con ámbito de vista, es decir cuando una
     *   misma tabla se mira desde más de una pantalla y cada una quiere sus propias columnas sin pisar
     *   la preferencia `table` genérica del modelo. El primer ámbito es `table_por_entregar` sobre
     *   `sale` (la vista Ventas > Por Entregar, que hasta entonces tenía cinco columnas fijas). Las
     *   columnas de esta familia pueden traer keys con punto (`client.description`: una propiedad
     *   del modelo relacionado) y varias filas con el mismo `order` (las hijas de un bloque comparten
     *   la posición del bloque); ninguna de las dos cosas la toca `normalize_column_payload()`.
     *
     * Valida que preference_type sea alguno de los anteriores; aborta con 404 si no.
     */
    protected function assert_preference_type(string $preference_type): void
    {
        if (in_array($preference_type, ['table', 'search', 'form_has_many', 'global_search', 'global_search_filters'], true)) {
            return;
        }

        if (preg_match('/^btm_[a-z0-9_]+$/', $preference_type)) {
            return;
        }

        // Va preg_match y no str_starts_with porque el repo está clavado en PHP 7.4, donde esa
        // función no existe. Tampoco se colapsa con el patrón de btm_*: son dos familias distintas
        // (columnas de una tabla belongs_to_many vs. columnas de un buscador con ámbito) y unirlas
        // en un solo regex haría que cualquier prefijo nuevo entre sin que nadie lo decida.
        // El regex además exige el guion bajo: `searchx` no es un ámbito y tiene que seguir en 404.
        if (preg_match('/^search_[a-z0-9_]+$/', $preference_type)) {
            return;
        }

        // Tercera familia, aparte de las otras dos por el mismo motivo: son columnas de la tabla
        // principal de un modelo con ámbito de vista (el primer ámbito es `table_por_entregar`
        // sobre `sale`), no de un buscador ni de una belongs_to_many, y cada prefijo nuevo se
        // decide acá y no entra por arrastre de un regex más ancho. El guion bajo es obligatorio:
        // `tablex` no es un ámbito y tiene que seguir en 404.
        if (preg_match('/^table_[a-z0-9_]+$/', $preference_type)) {
            return;
        }

        abort(404);
    }

    /**
     * Normaliza una columna guardada en JSON (tabla, búsqueda o belongs_to_many).
     *
     * @param array $item Columna validada del payload.
     * @param bool $allow_shortcut Habilita el símbolo sólo en filtros fijos.
     */
    protected function normalize_column_payload(array $item, bool $allow_shortcut = false): array
    {
        $column = [
            'key' => $item['key'],
            'visible' => (bool) $item['visible'],
            'order' => (int) $item['order'],
            'width' => isset($item['width']) ? (int) $item['width'] : null,
            'wrap_content' => isset($item['wrap_content']) ? (bool) $item['wrap_content'] : false,
        ];

        if (isset($item['source']) && $item['source'] !== '') {
            $column['source'] = $item['source'];
        }

        if (isset($item['row_id']) && $item['row_id'] !== '') {
            $column['row_id'] = $item['row_id'];
        }

        // Normaliza y castea el ancho (cols, 1..12) de la columna dentro del formulario has_many
        if (isset($item['cols']) && $item['cols'] !== '' && $item['cols'] !== null) {
            $column['cols'] = (int) $item['cols'];
        }

        // filter_kind: tipo de filtro fijo del buscador general (solo global_search_filters).
        // Se conserva únicamente si viene y es uno de los tres valores soportados.
        if (isset($item['filter_kind']) && in_array($item['filter_kind'], ['relation', 'numeric_comparison', 'numeric_presence'], true)) {
            $column['filter_kind'] = $item['filter_kind'];
        }

        // operator: operador de comparación del filtro fijo (solo global_search_filters).
        if (isset($item['operator']) && in_array($item['operator'], ['=', '>', '<', '>=', '<='], true)) {
            $column['operator'] = $item['operator'];
        }

        // default_value: valor por defecto del filtro fijo, casteado a string. Se descarta si viene vacío.
        if (isset($item['default_value']) && $item['default_value'] !== '') {
            $column['default_value'] = (string) $item['default_value'];
        }

        // Las preferencias anteriores y las de otras familias siguen sin este campo.
        if ($allow_shortcut && isset($item['shortcut']) && $item['shortcut'] !== '') {
            $column['shortcut'] = $item['shortcut'];
        }

        // keyword_mode: cómo se comporta esta prop frente a las palabras del criterio (solo global_search).
        if (isset($item['keyword_mode']) && in_array($item['keyword_mode'], ['todas', 'alguna'], true)) {
            $column['keyword_mode'] = $item['keyword_mode'];
        }

        return $column;
    }

    public function show($model_name, $preference_type)
    {
        $this->assert_preference_type($preference_type);

        // Id real del usuario autenticado (dueño o empleado) y del dueño de la cuenta.
        $real_user_id = $this->userId(false);
        $owner_id = $this->userId(true);

        // orderBy determinista por id: si por algun motivo quedaran duplicados sin limpiar
        // (por ejemplo si la migracion de dedupe todavia no corrio en esta base), siempre
        // se toma la misma fila entre requests.
        $model = TableColumnPreference::where('user_id', $real_user_id)
            ->where('model_name', $model_name)
            ->where('preference_type', $preference_type)
            ->orderBy('id', 'desc')
            ->first();

        // El usuario (empleado) no tiene override propio: cae a la config compartida del dueño.
        if (!$model && $real_user_id != $owner_id) {
            $model = TableColumnPreference::where('user_id', $owner_id)
                ->where('model_name', $model_name)
                ->where('preference_type', $preference_type)
                ->orderBy('id', 'desc')
                ->first();
        }

        return response()->json([
            'model' => $model,
        ], 200);
    }

    public function update(Request $request, $model_name, $preference_type)
    {
        $this->assert_preference_type($preference_type);

        // El símbolo pertenece a la fila de preferencias de este usuario y modelo.
        $allow_shortcut = $preference_type === 'global_search_filters';
        $rules = [
            'columns' => 'required|array',
            'columns.*.key' => 'required|string',
            'columns.*.visible' => 'required|boolean',
            'columns.*.order' => 'required|integer',
            'columns.*.width' => 'nullable|integer|min:40|max:1200',
            'columns.*.wrap_content' => 'nullable|boolean',
            'columns.*.source' => 'nullable|string|in:model_prop,pivot_show,pivot_set',
            'columns.*.row_id' => 'nullable|string|max:120',
            // Ancho de columna (en unidades de grilla, 1..12) para formularios has_many
            'columns.*.cols' => 'nullable|integer|min:1|max:12',
            // Filtro fijo del buscador general (solo global_search_filters).
            'columns.*.filter_kind' => 'nullable|string|in:relation,numeric_comparison,numeric_presence',
            'columns.*.operator' => 'nullable|string|in:=,>,<,>=,<=',
            'columns.*.default_value' => 'nullable|string|max:120',
            // Modo de coincidencia por palabra clave de la prop (solo global_search).
            'columns.*.keyword_mode' => 'nullable|string|in:todas,alguna',
            // Modo de búsqueda a nivel de modelo (no por columna): { conector: 'or' | 'and' }.
            'settings' => 'nullable|array',
            'settings.conector' => 'nullable|string|in:or,and',
        ];
        if ($allow_shortcut) {
            $rules['columns.*.shortcut'] = ['nullable', 'string', 'regex:/\A[\p{P}\p{S}]\z/u', 'distinct:strict'];
        }
        $request->validate($rules);

        $columns = collect($request->columns)
            ->map(function ($item) use ($allow_shortcut) {
                return $this->normalize_column_payload($item, $allow_shortcut);
            })
            ->sortBy('order')
            ->values()
            ->all();

        // Cada usuario (dueño o empleado) guarda su propia fila, sin pisar la de otros.
        $keys = [
            'user_id' => $this->userId(false),
            'model_name' => $model_name,
            'preference_type' => $preference_type,
        ];

        // Valores a persistir: columns siempre se reemplaza entero.
        $values = [
            'columns' => $columns,
        ];

        // settings solo se toca si vino en el request: un PUT que solo actualiza columnas
        // no debe borrar el modo de búsqueda ya guardado.
        if ($request->has('settings') && is_array($request->settings)) {
            // Se queda únicamente con las claves conocidas (hoy: conector), descartando el resto.
            $values['settings'] = array_intersect_key($request->settings, array_flip(['conector']));
        }

        try {
            $model = TableColumnPreference::updateOrCreate($keys, $values);
        } catch (QueryException $e) {
            // updateOrCreate hace SELECT y despues INSERT: no es atomico. Con el indice unico
            // (migracion 2026_07_24_100000) dos PUT simultaneos del mismo usuario para el mismo
            // modelo y tipo pueden intentar insertar los dos; el segundo choca con el unico.
            // Ese caso puntual se reintenta como update, que es lo que el usuario pidio.
            if (!$this->is_duplicate_entry_exception($e)) {
                throw $e;
            }

            $model = TableColumnPreference::where($keys)->first();

            if (!$model) {
                throw $e;
            }

            $model->update($values);
        }

        return response()->json([
            'model' => $model,
        ], 200);
    }

    /**
     * Indica si la excepcion de base corresponde a una violacion de indice unico (MySQL 1062).
     */
    protected function is_duplicate_entry_exception(QueryException $e)
    {
        return isset($e->errorInfo[1]) && $e->errorInfo[1] == 1062;
    }
}
