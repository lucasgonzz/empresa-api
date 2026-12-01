<?php

namespace App\Http\Controllers\Helpers;

use Illuminate\Support\Facades\Schema;

/**
 * Lógica de la mensualidad que el admin sincroniza por `api/admin-sync/mensualidad-*` (misión
 * cobranza-sincronia-y-bloqueo, 30/11/2026).
 *
 * El admin DECIDE qué módulos se cobran (marcas de e-commerce, Mercado Libre y Tienda Nube) y este sistema los
 * guarda; mientras una marca es null ("el admin todavía no decidió") se cobra por el conteo vivo, igual que antes
 * de existir las marcas. Las marcas sólo cambian lo que se COBRA: no prenden ni apagan extensiones ni la tienda.
 */
class MensualidadHelper
{
    /** Columnas de `users` con las marcas de cobro, por clave del contrato. */
    const COLUMNAS_DE_MARCAS = [
        'tiene_ecommerce'     => 'mensualidad_tiene_ecommerce',
        'tiene_mercado_libre' => 'mensualidad_tiene_mercado_libre',
        'tiene_tienda_nube'   => 'mensualidad_tiene_tienda_nube',
    ];

    /**
     * ¿Existe la columna en `users`? Una instancia que todavía no corrió la migración nueva tiene que seguir
     * aplicando fecha y precios sin romper (contrato §5.3). El resultado se recuerda por proceso.
     *
     * @param string $columna Nombre de la columna de `users`.
     * @return bool
     */
    public static function existe_columna($columna)
    {
        /** Resultados ya consultados en este proceso. */
        static $conocidas = [];

        if (!array_key_exists($columna, $conocidas)) {
            try {
                $conocidas[$columna] = Schema::hasColumn('users', $columna);
            } catch (\Throwable $e) {
                $conocidas[$columna] = false;
            }
        }

        return $conocidas[$columna];
    }

    /**
     * Los conteos vivos del sistema: empleados, e-commerce (propiedad `online`), Mercado Libre y Tienda Nube
     * (extensiones). Es el dato "funcional", no el que se cobra.
     *
     * @param \App\Models\User $user Dueño con `employees` y `extencions` cargados (o cargables).
     * @return array {empleados, ecommerce, mercado_libre, tienda_nube}
     */
    public static function conteos_vivos($user)
    {
        /** Slugs de las extensiones asignadas al dueño. */
        $slugs = $user->extencions->pluck('slug')->toArray();

        return [
            // Empleados: usuarios hijos (el dueño se cobra aparte en precio_plan).
            'empleados'     => $user->employees->count(),
            // E-commerce: +1 si la propiedad 'online' tiene una URL.
            'ecommerce'     => !empty($user->online) ? 1 : 0,
            // Mercado Libre: +1 si tiene la extensión 'mercado_libre'.
            'mercado_libre' => in_array('mercado_libre', $slugs) ? 1 : 0,
            // Tienda Nube: +1 si tiene la extensión 'usa_tienda_nube'.
            'tienda_nube'   => in_array('usa_tienda_nube', $slugs) ? 1 : 0,
        ];
    }

    /**
     * Las marcas de cobro guardadas por el admin; cada una es true, false o null (sin decisión).
     *
     * @param \App\Models\User $user Dueño.
     * @return array {tiene_ecommerce, tiene_mercado_libre, tiene_tienda_nube}
     */
    public static function marcas_de_cobro($user)
    {
        /** Marcas a devolver, por clave del contrato. */
        $marcas = [];

        foreach (self::COLUMNAS_DE_MARCAS as $clave => $columna) {
            /** Valor crudo de la columna (null si no existe o no se decidió). */
            $valor = $user->getAttribute($columna);
            $marcas[$clave] = is_null($valor) ? null : (bool) $valor;
        }

        return $marcas;
    }

    /**
     * Qué se cobra de cada módulo: la marca del admin si la hay, y si no, el conteo vivo.
     *
     * @param \App\Models\User $user Dueño con `employees` y `extencions` cargados.
     * @param array|null $marcas Marcas a usar en lugar de las guardadas (null = las guardadas).
     * @return array {empleados, tiene_ecommerce, tiene_mercado_libre, tiene_tienda_nube}
     */
    public static function cobro($user, $marcas = null)
    {
        $marcas = is_null($marcas) ? self::marcas_de_cobro($user) : $marcas;
        $conteos = self::conteos_vivos($user);

        return [
            'empleados'           => $conteos['empleados'],
            'tiene_ecommerce'     => is_null($marcas['tiene_ecommerce']) ? $conteos['ecommerce'] > 0 : (bool) $marcas['tiene_ecommerce'],
            'tiene_mercado_libre' => is_null($marcas['tiene_mercado_libre']) ? $conteos['mercado_libre'] > 0 : (bool) $marcas['tiene_mercado_libre'],
            'tiene_tienda_nube'   => is_null($marcas['tiene_tienda_nube']) ? $conteos['tienda_nube'] > 0 : (bool) $marcas['tiene_tienda_nube'],
        ];
    }

    /**
     * El total de la mensualidad: plan base (dueño) + empleados + módulos cobrados. Misma fórmula de siempre:
     * un módulo sin precio propio cae al precio por cuenta.
     *
     * @param \App\Models\User $user Dueño con `employees` y `extencions` cargados.
     * @param array $precios {precio_plan, precio_por_cuenta, precio_ecommerce, precio_mercado_libre, precio_tienda_nube}
     * @param array|null $marcas Marcas a usar en lugar de las guardadas (null = las guardadas).
     * @return float|int
     */
    public static function calcular_total($user, array $precios, $marcas = null)
    {
        $cobro = self::cobro($user, $marcas);

        /** Precio de cada módulo: el propio o, si no hay, el precio por cuenta. */
        $precio_ecommerce     = isset($precios['precio_ecommerce']) ? $precios['precio_ecommerce'] : $precios['precio_por_cuenta'];
        $precio_mercado_libre = isset($precios['precio_mercado_libre']) ? $precios['precio_mercado_libre'] : $precios['precio_por_cuenta'];
        $precio_tienda_nube   = isset($precios['precio_tienda_nube']) ? $precios['precio_tienda_nube'] : $precios['precio_por_cuenta'];

        /** Suma en número (los precios guardados vuelven de la base como string decimal). */
        $total = (float) $precios['precio_plan']
            + ((float) $precios['precio_por_cuenta'] * $cobro['empleados'])
            + ((float) $precio_ecommerce * ($cobro['tiene_ecommerce'] ? 1 : 0))
            + ((float) $precio_mercado_libre * ($cobro['tiene_mercado_libre'] ? 1 : 0))
            + ((float) $precio_tienda_nube * ($cobro['tiene_tienda_nube'] ? 1 : 0));

        // Un total redondo viaja como entero (16000, no 16000.0), igual que cuando venía de precios enteros del request.
        return floor($total) == $total ? (int) $total : $total;
    }
}
