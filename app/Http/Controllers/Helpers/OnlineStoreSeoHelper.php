<?php

namespace App\Http\Controllers\Helpers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Persiste texto SEO opcional de la tienda propia sin afectar otros canales. */
class OnlineStoreSeoHelper
{
    /** Límites de la portada, en caracteres. */
    const HOME_FIELDS = ['home_seo_title' => 70];

    /** Límites de la ficha del artículo, en caracteres. */
    const ARTICLE_FIELDS = [
        'online_store_seo_title' => 70,
        'online_store_seo_description' => 160,
    ];

    /**
     * Lee sólo claves SEO del grupo que la SPA arma al editar un campo.
     * Las SPA anteriores pueden reenviar cualquier clave de la lectura al guardar el resto del formulario.
     *
     * @param Request $request Formulario de la tienda propia.
     * @param array<string, int> $field_limits Campos permitidos y largos máximos.
     * @return array<string, mixed> Campos que se pidieron cambiar.
     */
    public static function submitted_changes(Request $request, array $field_limits)
    {
        $changes = $request->input('online_store_seo_changes');
        return is_array($changes) ? array_intersect_key($changes, $field_limits) : [];
    }

    /**
     * Aplica las claves presentes en el formulario y deja el guardado al controlador.
     * Sólo un vacío explícito limpia un texto. Los formularios anteriores pueden omitir las claves.
     *
     * @param Model $model Configuración o artículo a guardar.
     * @param Request $request Formulario de la tienda propia.
     * @param array<string, int> $field_limits Campos permitidos y largos máximos.
     * @return void
     */
    public static function apply_request(Model $model, Request $request, array $field_limits)
    {
        foreach (self::submitted_changes($request, $field_limits) as $field => $value) {
            // Las ediciones cargan la fila completa. En un alta se detecta el esquema antes de escribir.
            $column_exists = $model->exists
                ? array_key_exists($field, $model->getRawOriginal())
                : Schema::hasColumn($model->getTable(), $field);
            if (!$column_exists) {
                continue;
            }

            // Una colección u otro tipo de dato enviado directamente a la API no se convierte en texto.
            if ($value !== null && !is_string($value)) {
                throw ValidationException::withMessages([$field => 'Ingresá un texto.']);
            }

            // Se descarta el marcado y se unifican saltos y espacios antes del recorte multibyte.
            $plain_text = trim(preg_replace('/\s+/u', ' ', DescriptionHtmlHelper::to_plain_text($value)));
            $limit = $field_limits[$field];
            $model->{$field} = $plain_text !== '' ? rtrim(mb_substr($plain_text, 0, $limit, 'UTF-8')) : null;
        }
    }
}
