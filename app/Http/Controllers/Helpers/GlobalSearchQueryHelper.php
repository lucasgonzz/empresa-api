<?php

namespace App\Http\Controllers\Helpers;

use Illuminate\Support\Facades\Schema;

/**
 * Helper del "grupo de coincidencia de texto" del buscador general.
 *
 * Antes de este helper, `SearchController::globalSearch` armaba SIEMPRE la misma estructura:
 * OR entre propiedades, con AND de palabras adentro de cada propiedad (modo "todas"). Esa
 * estructura es distinta de la que usa `VenderController::search_nombre` (AND de palabras, con
 * OR de propiedades adentro de cada palabra; modo "alguna"), y esa diferencia era la razón real
 * por la que el buscador de Vender "encuentra" cosas que el buscador general "no encuentra" con
 * los mismos datos (ej: criterio "8 pinza" contra un artículo "Pinza universal" con
 * provider_code "8532": en modo "todas" ninguna propiedad sola contiene las dos palabras, así
 * que no aparece; en modo "alguna" "pinza" la aporta el name y "8" el provider_code).
 *
 * Este helper baja esa decisión a configuración del usuario: cada propiedad (y cada relación)
 * tiene su propio `keyword_mode` ('todas' o 'alguna'), y el modelo tiene un `conector` ('or' u
 * 'and') que combina el grupo de props en modo 'todas' con el grupo de props en modo 'alguna'.
 * Todas las props en 'todas' reproduce exactamente el comportamiento de antes del buscador
 * general; todas en 'alguna' reproduce exactamente el de Vender.
 */
class GlobalSearchQueryHelper
{
    /**
     * Aplica el grupo de coincidencia de texto sobre una query ya armada, segun el modo de
     * coincidencia elegido por el usuario para cada propiedad.
     *
     * @param \Illuminate\Database\Eloquent\Builder $models Query base.
     * @param string $query_value Criterio de texto tal como lo escribio el usuario.
     * @param array $props Props propias: [{ key, keyword_mode }] o strings sueltos (default 'alguna').
     * @param array $relation_props Relaciones: [{ relation, props, keyword_mode }].
     * @param string $conector 'or' o 'and'. Une el grupo estricto con el distribuido.
     * @param string $table Tabla del modelo, para validar columnas y tipos contra el schema.
     * @param \Illuminate\Database\Eloquent\Model $model_instance Instancia para chequear relaciones.
     * @param callable|null $extra_text_conditions (Prompt 04, contexto Vender del buscador general)
     *        Callback opcional `function($sub, array $keywords)` con condiciones extra de texto
     *        (ej: coincidencia exacta de codigo de barras) que se agregan DENTRO del mismo grupo de
     *        coincidencia de texto, en vez de colgarse como un AND aparte. Se invoca una vez por
     *        cada alternativa del grupo estricto (recibe TODAS las palabras, un `orWhere` mas del
     *        grupo) y una vez por cada palabra del grupo distribuido (recibe tambien todas las
     *        palabras, para que el callback decida si le aporta algo a esa palabra puntual o no; es
     *        una prop mas del "pozo comun"). El callback es responsable de no agregar ninguna
     *        condicion cuando no corresponda (Eloquent ignora un nested where sin condiciones).
     * @param callable|null $name_extension_condition (mision busqueda-vender-por-variantes) Callback
     *        opcional `function($sub, string $keyword)` que EXTIENDE la propiedad `name`: agrega una
     *        alternativa mas para una palabra puntual (hoy, "alguna variante disponible cuya
     *        descripcion la contiene", ver `VenderSearchHelper::variant_description_condition_callback`).
     *        Solo participa si `name` esta entre las props tildadas, porque lo que extiende ES el
     *        nombre: en el grupo 'alguna' es una alternativa mas del "pozo comun" de cada palabra
     *        (va ULTIMA, para que MySQL solo la evalue si el articulo no matcheo ya por otra prop);
     *        en el grupo 'todas' va adentro de la prop `name` (cada palabra: `name LIKE kw` o la
     *        alternativa), nunca en las demas props. Con `null` el SQL generado es identico al de
     *        siempre.
     * @param callable|null $complete_criterion_condition Coincidencia aditiva del criterio completo.
     *        Se ejecuta una sola vez, por fuera de los grupos por palabra y dentro del grupo de texto.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public static function apply($models, $query_value, $props, $relation_props, $conector, $table, $model_instance, $extra_text_conditions = null, $name_extension_condition = null, array $property_conditions = [], ?callable $complete_criterion_condition = null)
    {
        // Criterio de texto normalizado. Si viene vacío, la búsqueda puede ser solo por filtros
        // fijos (extra_filters): no tocamos la query.
        $query_value = trim((string) $query_value);
        if ($query_value === '') {
            return $models;
        }

        // Palabras del criterio, descartando vacíos (dos espacios seguidos no generan un
        // LIKE '%%' que matchee todo).
        $keywords = array_values(array_filter(explode(' ', $query_value), function ($keyword) {
            return trim($keyword) !== '';
        }));

        if (empty($keywords)) {
            return $models;
        }

        // Props propias normalizadas y separadas por modo, ya validadas contra el schema real.
        $strict_props = [];
        $distributed_props = [];

        foreach ((array) $props as $prop) {
            // Normalizacion de entrada: puede venir como string suelto (payload viejo del
            // frontend) o como objeto { key, keyword_mode }. Un string, o un objeto sin
            // keyword_mode, se trata como 'alguna' (nuevo default).
            if (is_array($prop)) {
                $key = isset($prop['key']) ? $prop['key'] : null;
                $keyword_mode = isset($prop['keyword_mode']) ? $prop['keyword_mode'] : 'alguna';
            } else {
                $key = $prop;
                $keyword_mode = 'alguna';
            }

            if (empty($key) || !Schema::hasColumn($table, $key)) {
                // Prop inexistente en la tabla: se ignora (no rompe la busqueda).
                continue;
            }

            // Cualquier valor de keyword_mode que no sea 'todas' se trata como 'alguna'.
            if ($keyword_mode === 'todas') {
                $strict_props[] = $key;
            } else {
                $distributed_props[] = $key;
            }
        }

        // Relaciones normalizadas y separadas por modo, ya validadas contra el modelo real.
        $strict_relations = [];
        $distributed_relations = [];

        foreach ((array) $relation_props as $relation_prop) {
            if (!is_array($relation_prop) || !isset($relation_prop['relation']) || !isset($relation_prop['props'])) {
                continue;
            }

            $relation = $relation_prop['relation'];

            // Props de la relacion ya validadas contra el schema real de la tabla relacionada
            // (mismo criterio que Schema::hasColumn para las props propias): si la relacion no
            // existe, no es una relacion de Eloquent real, o ninguna de sus props resuelve contra
            // el schema, valid_relation_props() devuelve un array vacio.
            $relation_field_props = self::valid_relation_props($model_instance, $relation, (array) $relation_prop['props']);

            if (empty($relation_field_props)) {
                // Relacion inexistente, no-relacion, o sin ninguna columna real por la que
                // buscar: se ignora (no rompe la busqueda).
                continue;
            }

            // keyword_mode a nivel relacion, mismo default y misma normalizacion que las props.
            $keyword_mode = isset($relation_prop['keyword_mode']) ? $relation_prop['keyword_mode'] : 'alguna';

            $relation_entry = [
                'relation' => $relation,
                'props'    => $relation_field_props,
            ];

            if ($keyword_mode === 'todas') {
                $strict_relations[] = $relation_entry;
            } else {
                $distributed_relations[] = $relation_entry;
            }
        }

        // Si tras normalizar no quedo ninguna prop ni relacion valida, y tampoco hay condiciones
        // extra de texto (contexto Vender), no filtrar por nada es preferible a devolver cero
        // resultados sin explicacion.
        if (
            empty($strict_props) && empty($distributed_props)
            && empty($strict_relations) && empty($distributed_relations)
            && is_null($extra_text_conditions)
            && is_null($complete_criterion_condition)
        ) {
            return $models;
        }

        // Todo el armado va envuelto en UN solo where(function...) para no romper el AND con
        // user_id, con status ni con los extra_filters que se ANDean despues de este metodo.
        return $models->where(function ($query) use (
            $strict_props,
            $distributed_props,
            $strict_relations,
            $distributed_relations,
            $keywords,
            $conector,
            $table,
            $extra_text_conditions,
            $name_extension_condition,
            $property_conditions,
            $complete_criterion_condition
        ) {
            // Hay grupo estricto si hay al menos una prop o relacion en modo 'todas'.
            $has_strict_group = !empty($strict_props) || !empty($strict_relations);
            // Hay grupo distribuido si hay al menos una prop o relacion en modo 'alguna'.
            $has_distributed_group = !empty($distributed_props) || !empty($distributed_relations);

            // Conector real a usar cuando existen los dos grupos: 'and' solo si se pidio
            // explicitamente y hay dos grupos para combinar; cualquier otro valor es 'or'.
            $use_and_conector = ($conector === 'and') && $has_strict_group && $has_distributed_group;

            if ($has_strict_group) {
                // Grupo estricto: estructura de hoy del buscador general. OR entre props/relaciones,
                // con AND de todas las palabras adentro de cada una.
                $add_strict_group = function ($grupo) use ($strict_props, $strict_relations, $keywords, $table, $extra_text_conditions, $name_extension_condition, $property_conditions) {
                    foreach ($strict_props as $prop) {
                        if (isset($property_conditions[$prop])) {
                            $condicion = $property_conditions[$prop];
                            $grupo->orWhere(function ($sub) use ($condicion, $keywords) {
                                foreach ($keywords as $keyword) {
                                    $sub->where(function ($palabra) use ($condicion, $keyword) { $condicion($palabra, $keyword); });
                                }
                            });
                            continue;
                        }
                        // La extension de `name` (variantes) solo se cuelga de la prop `name`.
                        $extension_de_la_prop = $prop === 'name' ? $name_extension_condition : null;

                        $grupo->orWhere(function ($sub) use ($prop, $keywords, $table, $extension_de_la_prop) {
                            self::apply_all_keywords($sub, $prop, $keywords, $table, $extension_de_la_prop);
                        });
                    }

                    // Condiciones extra de texto (contexto Vender, Prompt 04): un `orWhere` mas del
                    // grupo. El callback decide si le aporta algo a este criterio o no.
                    if ($extra_text_conditions) {
                        $grupo->orWhere(function ($sub) use ($extra_text_conditions, $keywords) {
                            call_user_func($extra_text_conditions, $sub, $keywords);
                        });
                    }

                    foreach ($strict_relations as $relation_entry) {
                        $relation = $relation_entry['relation'];
                        $relation_field_props = $relation_entry['props'];

                        // Misma estructura que ya tenia el buscador general para relaciones (OR
                        // entre las props de la relacion, con AND de todas las palabras adentro
                        // de cada prop) - se preserva tal cual para que el modo 'todas' siga dando
                        // exactamente el SQL de hoy.
                        $grupo->orWhereHas($relation, function ($sub_relation) use ($relation_field_props, $keywords) {
                            $sub_relation->where(function ($sub) use ($relation_field_props, $keywords) {
                                foreach ($relation_field_props as $relation_field_prop) {
                                    $sub->orWhere(function ($sub_prop) use ($relation_field_prop, $keywords) {
                                        foreach ($keywords as $keyword) {
                                            $sub_prop->whereRaw($relation_field_prop.' LIKE ?', ['%'.$keyword.'%']);
                                        }
                                    });
                                }
                            });
                        });
                    }
                };

                if ($use_and_conector) {
                    $query->where(function ($grupo) use ($add_strict_group) {
                        $add_strict_group($grupo);
                    });
                } else {
                    $query->orWhere(function ($grupo) use ($add_strict_group) {
                        $add_strict_group($grupo);
                    });
                }
            }

            if ($has_distributed_group) {
                // Grupo distribuido: estructura de Vender. AND de palabras, con OR entre props y
                // relaciones del "pozo comun" adentro de cada palabra.
                $add_distributed_group = function ($grupo) use ($distributed_props, $distributed_relations, $keywords, $table, $extra_text_conditions, $name_extension_condition, $property_conditions) {
                    foreach ($keywords as $keyword) {
                        $grupo->where(function ($sub) use ($distributed_props, $distributed_relations, $keyword, $keywords, $table, $extra_text_conditions, $name_extension_condition, $property_conditions) {
                            foreach ($distributed_props as $prop) {
                                if (isset($property_conditions[$prop])) {
                                    $condicion = $property_conditions[$prop];
                                    $sub->orWhere(function ($palabra) use ($condicion, $keyword) { $condicion($palabra, $keyword); });
                                } else {
                                    self::apply_single_keyword($sub, $prop, $keyword, $table);
                                }
                            }

                            foreach ($distributed_relations as $relation_entry) {
                                $relation = $relation_entry['relation'];
                                $relation_field_props = $relation_entry['props'];

                                $sub->orWhereHas($relation, function ($sub_relation) use ($relation_field_props, $keyword) {
                                    $sub_relation->where(function ($sub_prop) use ($relation_field_props, $keyword) {
                                        foreach ($relation_field_props as $relation_field_prop) {
                                            $sub_prop->orWhereRaw($relation_field_prop.' LIKE ?', ['%'.$keyword.'%']);
                                        }
                                    });
                                });
                            }

                            // Condiciones extra de texto (contexto Vender, Prompt 04): una prop mas
                            // del "pozo comun" de esta palabra. Se le pasan TODAS las palabras del
                            // criterio (no solo esta) para que el callback pueda decidir que solo
                            // aporta cuando el criterio completo es una unica palabra (ej: codigo de
                            // barras exacto).
                            if ($extra_text_conditions) {
                                $sub->orWhere(function ($extra_sub) use ($extra_text_conditions, $keywords) {
                                    call_user_func($extra_text_conditions, $extra_sub, $keywords);
                                });
                            }

                            // Extension de `name` (mision busqueda-vender-por-variantes): la palabra
                            // tambien puede estar en la descripcion de una variante del articulo.
                            // Va ULTIMA del pozo a proposito: es un EXISTS (mas caro que un LIKE sobre
                            // una columna del propio articulo) y MySQL corta el OR en la primera
                            // alternativa verdadera, asi que solo se evalua cuando ninguna de las
                            // otras matcheo. Solo si `name` esta tildada: lo que extiende es el nombre.
                            if ($name_extension_condition && in_array('name', $distributed_props, true)) {
                                call_user_func($name_extension_condition, $sub, $keyword);
                            }
                        });
                    }
                };

                if ($use_and_conector || !$has_strict_group) {
                    $query->where(function ($grupo) use ($add_distributed_group) {
                        $add_distributed_group($grupo);
                    });
                } else {
                    $query->orWhere(function ($grupo) use ($add_distributed_group) {
                        $add_distributed_group($grupo);
                    });
                }
            }

            // Caso borde: no hay props ni relaciones validas (ni estrictas ni distribuidas), pero
            // sí hay condiciones extra de texto (contexto Vender sin props configuradas). Sin esto
            // el metodo ya habria retornado antes de armar este where(function...) y el callback
            // nunca se ejecutaria.
            if (!$has_strict_group && !$has_distributed_group && $extra_text_conditions) {
                $query->where(function ($grupo) use ($extra_text_conditions, $keywords) {
                    call_user_func($extra_text_conditions, $grupo, $keywords);
                });
            }

            // La coincidencia completa suma filas sin modificar los modos de los grupos anteriores.
            if ($complete_criterion_condition) {
                $query->orWhere($complete_criterion_condition);
            }
        });
    }

    /**
     * Valida las props de una relacion tildada en el buscador general contra el schema real de
     * la tabla relacionada, con el mismo criterio que ya se usa para las props propias
     * (Schema::hasColumn): lo que no se puede resolver se ignora en silencio, nunca rompe la
     * busqueda. Ademas de existir como columna, la relacion en si tiene que ser una relacion de
     * Eloquent real (instanceof Relation) y no simplemente un metodo publico cualquiera del
     * modelo que coincida con method_exists (ver contexto tecnico del prompt 01, grupo 195).
     *
     * @param \Illuminate\Database\Eloquent\Model $model_instance Instancia del modelo base (ej: Article).
     * @param mixed $relation Nombre del metodo de relacion tal como llega del frontend.
     * @param array $props Props de la relacion tal como llegan del frontend (sin validar).
     * @return array Subconjunto de $props que existen como columna en la tabla relacionada
     *         (reindexado), o array vacio si la relacion no resuelve a una relacion de Eloquent.
     */
    protected static function valid_relation_props($model_instance, $relation, $props)
    {
        // Relacion vacia o de tipo invalido: no hay nada que resolver.
        if (empty($relation) || !is_string($relation)) {
            return [];
        }

        /*
         * 🔴 El nombre de la relacion sale del pedido y se INVOCA como metodo del modelo. Antes
         * alcanzaba con method_exists + try/catch: `relation = "save"` o `"touch"` ejecutaba
         * (new Modelo)->save() y el catch se tragaba el error del INSERT (o no habia error y la
         * fila quedaba). No volver a invocar nada sin pasar por relacion_real(), que es la unica
         * guarda para esto en todo el sistema (mision filtros-key-sin-inyeccion, 5/10/2026): solo
         * acepta una relacion de Eloquent declarada en un archivo de app/, y recien ahi la invoca.
         */
        $relation_instance = ColumnFiltersHelper::relacion_real(get_class($model_instance), $relation);

        if (is_null($relation_instance)) {
            return [];
        }

        // Tabla real de la relacion, para validar las props contra su schema.
        $related_table = $relation_instance->getRelated()->getTable();

        // Solo quedan las props que son string no vacio, con formato de nombre de columna
        // (sin espacios ni caracteres raros que puedan colarse en el whereRaw), y que existen
        // de verdad en la tabla relacionada.
        $valid_props = [];
        foreach ($props as $prop) {
            if (!is_string($prop) || $prop === '') {
                continue;
            }

            if (!preg_match('/^[a-zA-Z0-9_]+$/', $prop)) {
                continue;
            }

            if (!Schema::hasColumn($related_table, $prop)) {
                continue;
            }

            $valid_props[] = $prop;
        }

        return array_values($valid_props);
    }

    /**
     * Agrega, dentro del closure de una prop, el AND de todas las palabras del criterio contra
     * esa prop (grupo estricto / modo 'todas'). Aplica el guard numerico: si la prop es numerica,
     * solo participa cuando TODAS las palabras del criterio son numericas (si alguna palabra no
     * lo es, la prop no puede cumplir "todas las palabras" y queda fuera del grupo, sin agregar
     * ninguna condicion; Eloquent omite un nested where sin condiciones adentro, asi que el
     * efecto es identico a no participar del OR, mismo resultado que hoy).
     *
     * @param \Illuminate\Database\Eloquent\Builder $sub Sub-query del grupo AND de esta prop.
     * @param string $prop Columna sobre la que se arma el AND.
     * @param array $keywords Palabras del criterio.
     * @param string $table Tabla, para resolver si la columna es numerica.
     * @param callable|null $keyword_extension Callback opcional `function($sub, string $keyword)`
     *        que agrega una alternativa a la coincidencia de CADA palabra (`prop LIKE kw` o la
     *        extension). Solo lo recibe la prop `name` (ver `$name_extension_condition` de `apply`).
     *        Con `null`, el SQL es el de siempre. No aplica a props numericas.
     * @return void
     */
    protected static function apply_all_keywords($sub, $prop, $keywords, $table, $keyword_extension = null)
    {
        // Guard numerico: id, num, o cualquier columna numerica segun el schema real.
        $is_numeric_column = ($prop === 'id' || $prop === 'num' || ExtraFiltersHelper::is_numeric_column($table, $prop));

        if ($is_numeric_column) {
            // Solo participa si TODAS las palabras del criterio son numericas (si el criterio
            // tiene una sola palabra numerica, esto reduce al match exacto de siempre).
            $all_keywords_numeric = true;
            foreach ($keywords as $keyword) {
                if (!is_numeric($keyword)) {
                    $all_keywords_numeric = false;
                    break;
                }
            }

            if ($all_keywords_numeric) {
                foreach ($keywords as $keyword) {
                    // Match exacto por numero, nunca LIKE sobre columna numerica.
                    $sub->where($prop, $keyword);
                }
            }
            // Si alguna palabra no es numerica, no se agrega ninguna condicion: la prop queda
            // fuera del grupo (ver PHPDoc de este metodo).
            return;
        }

        foreach ($keywords as $keyword) {
            if ($keyword_extension) {
                // La palabra tiene que estar en la prop O en lo que la extiende (variantes).
                $sub->where(function ($por_palabra) use ($prop, $keyword, $keyword_extension) {
                    $por_palabra->where($prop, 'LIKE', '%'.$keyword.'%');
                    call_user_func($keyword_extension, $por_palabra, $keyword);
                });
            } else {
                $sub->where($prop, 'LIKE', '%'.$keyword.'%');
            }
        }
    }

    /**
     * Agrega, dentro del closure de una palabra, el OR de esa prop contra esa palabra puntual
     * (grupo distribuido / modo 'alguna'). Aplica el guard numerico: la prop numerica solo aporta
     * a las palabras que son numericas (con match exacto), y no participa del OR para palabras de
     * texto.
     *
     * @param \Illuminate\Database\Eloquent\Builder $sub Sub-query del OR de esta palabra.
     * @param string $prop Columna a evaluar contra la palabra.
     * @param string $keyword Palabra puntual del criterio.
     * @param string $table Tabla, para resolver si la columna es numerica.
     * @return void
     */
    protected static function apply_single_keyword($sub, $prop, $keyword, $table)
    {
        $is_numeric_column = ($prop === 'id' || $prop === 'num' || ExtraFiltersHelper::is_numeric_column($table, $prop));

        if ($is_numeric_column) {
            if (is_numeric($keyword)) {
                // Match exacto por numero, nunca LIKE sobre columna numerica.
                $sub->orWhere($prop, $keyword);
            }
            // Palabra no numerica: esta prop numerica no aporta a esta palabra.
            return;
        }

        $sub->orWhere($prop, 'LIKE', '%'.$keyword.'%');
    }
}
