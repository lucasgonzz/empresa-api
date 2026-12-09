<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\PermisosCatalogoHelper;
use App\Models\User;

/**
 * Herramienta de lectura `consultar_permisos_de_empleados` (misión asistente-diario-20261208, D7: I5).
 *
 * 🔴 EL CASO REAL (San Blas, 07/12): el dueño preguntó qué podía ver cada empleado en ventas y el asistente no tenía de dónde leerlo
 * (los permisos viven en el pivote `permission_empresa_user`, que está fuera de `consultar_datos`): dijo que no lo sabía y mandó a mirar
 * la pantalla de usuarios. Con esta herramienta contesta en lenguaje llano.
 *
 * Qué devuelve:
 *  - sin `empleado`: TODOS los empleados del dueño, cada uno con `administrador`, el resumen de `ventas` (si ve el listado, si ve días
 *    anteriores, de qué sucursales y de qué empleados) y la `cantidad_de_permisos`;
 *  - con `empleado` (su nombre): sólo ese empleado, con el mismo resumen y además sus `permisos` agrupados por módulo, con los NOMBRES
 *    del catálogo (`PermisosCatalogoHelper::catalogo()`: «Ver el listado de ventas»), nunca los códigos internos. Si el nombre encaja con
 *    varios, devuelve las opciones para elegir; si no encaja con ninguno, los parecidos.
 *
 * Reglas:
 *  - Sólo el DUEÑO la usa (o un turno sin persona: el canal del dueño). Cualquier otra persona recibe un rechazo, también un
 *    administrador: decidir qué ve cada uno es del dueño.
 *  - Sólo lectura. Nunca expone el email, la contraseña ni datos de otro dueño: los empleados salen de `users.owner_id` = el dueño.
 *
 * PHP 7.4: sin match, nullsafe ni funciones de PHP 8.
 */
class PermisosDeEmpleadosIaHelper
{
    /** Lo que se le contesta a quien no es el dueño. */
    const MENSAJE_SOLO_DUENO = 'Los permisos de los empleados sólo se los informo al dueño.';

    /** Cuántas opciones se ofrecen si el nombre encaja con varios empleados. */
    const MAX_OPCIONES = 10;

    /** Los permisos de ventas que arman el resumen. */
    const VER_LISTADO               = 'sale.index';
    const VER_DIAS_ANTERIORES       = 'sale.index.previus_days';
    const SUCURSALES_TODAS          = 'sale.index.addresses.all';
    const SUCURSAL_PROPIA           = 'sale.index.addresses.only_your';
    const EMPLEADOS_TODOS           = 'sale.index.employees.all';
    const EMPLEADO_PROPIO           = 'sale.index.employees.only_your';

    /**
     * La herramienta: qué puede ver y hacer cada empleado del dueño.
     *
     * @param  int  $owner_id  Dueño (nunca Auth).
     * @param  User|null  $persona  Quien pregunta (null = el canal del dueño).
     * @param  array  $input  empleado (nombre, opcional).
     * @return array<string, mixed>
     */
    public static function consultar($owner_id, $persona, array $input): array
    {
        $owner_id = (int) $owner_id;

        // Sólo el dueño: un turno sin persona es el del dueño; cualquier otra persona, aunque sea administrador, no.
        if (!is_null($persona) && !PermisosIaHelper::es_dueno($persona)) {

            return ['error' => self::MENSAJE_SOLO_DUENO];
        }

        $empleados = User::where('owner_id', $owner_id)
            ->with('permissions')
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $nombre = isset($input['empleado']) ? trim((string) $input['empleado']) : '';

        if ($nombre === '') {

            $lista = [];

            foreach ($empleados as $empleado) {

                $lista[] = self::resumen_de($empleado);
            }

            return [
                'ok'                      => true,
                'empleados_encontrados'   => count($lista),
                'empleados'               => $lista,
                'nota'                    => count($lista)
                    ? 'Contá lo que ve cada uno con estas palabras. Para el detalle de uno, volvé a llamar con su nombre en empleado.'
                    : 'El negocio no tiene empleados cargados.',
            ];
        }

        $encontrados = self::empleados_que_encajan($empleados, $nombre);

        if (!count($encontrados)) {

            return self::sin_coincidencias($owner_id, $nombre);
        }

        if (count($encontrados) > 1) {

            $opciones = [];

            foreach (array_slice($encontrados, 0, self::MAX_OPCIONES) as $encontrado) {

                $opciones[] = ['id' => (int) $encontrado->id, 'nombre' => (string) $encontrado->name];
            }

            return [
                'ok'       => false,
                'error'    => 'Hay varios empleados que encajan con «' . $nombre . '»: preguntale a la persona de cuál habla y volvé a consultar con su nombre completo.',
                'opciones' => $opciones,
            ];
        }

        $uno = $encontrados[0];

        // El resumen de siempre, más el detalle de sus permisos con los nombres del catálogo.
        $respuesta = self::resumen_de($uno);

        $respuesta['permisos'] = self::permisos_en_lenguaje_llano($uno);

        return array_merge(['ok' => true], $respuesta, [
            'nota' => 'Estos son los permisos que tiene tildados; lo que no está en la lista no lo puede hacer. Decilos con estas palabras.',
        ]);
    }

    /**
     * El resumen de un empleado: nombre, si es administrador, qué ve en ventas y cuántos permisos tiene.
     *
     * 🔴 Las reglas son las de `ListadoVentasHelper` (alcance_permitido y solo_hoy_permitido): un administrador lo ve todo; «de todas las
     * sucursales» gana sobre «sólo la suya»; sin ninguno de los dos permisos de un eje no hay restricción en ese eje.
     *
     * @param  User  $empleado  Con sus permisos cargados.
     * @return array<string, mixed>
     */
    protected static function resumen_de(User $empleado): array
    {
        $es_administrador = !empty($empleado->admin_access);

        $slugs = $empleado->permissions->pluck('slug')->all();

        // Un administrador puede todo: es lo que hace `can()` en la interfaz.
        $tiene = function ($slug) use ($es_administrador, $slugs) {

            return $es_administrador || in_array($slug, $slugs, true);
        };

        $ve_el_listado = $tiene(self::VER_LISTADO);

        $ventas = [
            've_el_listado'   => $ve_el_listado,
            'dias_anteriores' => $ve_el_listado && $tiene(self::VER_DIAS_ANTERIORES),
            'sucursales'      => '—',
            'ventas_de'       => '—',
        ];

        if ($ve_el_listado) {

            $ventas['sucursales'] = (!$es_administrador && !in_array(self::SUCURSALES_TODAS, $slugs, true) && in_array(self::SUCURSAL_PROPIA, $slugs, true))
                ? 'solo la suya'
                : 'todas';

            $ventas['ventas_de'] = (!$es_administrador && !in_array(self::EMPLEADOS_TODOS, $slugs, true) && in_array(self::EMPLEADO_PROPIO, $slugs, true))
                ? 'solo las suyas'
                : 'todos';
        }

        return [
            'nombre'               => (string) $empleado->name,
            'administrador'        => $es_administrador,
            'ventas'               => $ventas,
            'cantidad_de_permisos' => count($slugs),
        ];
    }

    /**
     * Los permisos de un empleado agrupados por módulo y con el nombre del catálogo (nunca el código interno).
     *
     * Los permisos que el catálogo no conoce no se nombran (no hay un texto legible para mostrar): se cuentan en `otros_permisos`.
     *
     * @param  User  $empleado  Con sus permisos cargados.
     * @return array<int, array{grupo: string, permisos: array<int, string>}>|array
     */
    protected static function permisos_en_lenguaje_llano(User $empleado): array
    {
        $slugs = $empleado->permissions->pluck('slug')->all();

        $agrupados = [];
        $conocidos = [];

        foreach (PermisosCatalogoHelper::catalogo() as $grupo => $permisos) {

            $nombres = [];

            foreach ($permisos as $slug => $nombre) {

                if (in_array($slug, $slugs, true)) {

                    $nombres[] = (string) $nombre;
                    $conocidos[$slug] = true;
                }
            }

            if (count($nombres)) {

                $agrupados[] = ['grupo' => (string) $grupo, 'permisos' => $nombres];
            }
        }

        $otros = count($slugs) - count($conocidos);

        if ($otros > 0) {

            $agrupados[] = ['grupo' => 'Otros', 'permisos' => [$otros . ' permiso' . ($otros === 1 ? '' : 's') . ' más, sin descripción']];
        }

        return $agrupados;
    }

    /**
     * Los empleados cuyo nombre encaja con lo pedido, comparando sin tildes ni mayúsculas. Si alguno se llama EXACTAMENTE así, es ése.
     *
     * @param  \Illuminate\Support\Collection  $empleados
     * @param  string  $nombre
     * @return array<int, User>
     */
    protected static function empleados_que_encajan($empleados, $nombre): array
    {
        $pedido = BusquedaPorPalabrasIaHelper::normalizar($nombre);

        $exactos = [];
        $que_lo_contienen = [];

        foreach ($empleados as $empleado) {

            $del_empleado = BusquedaPorPalabrasIaHelper::normalizar((string) $empleado->name);

            if ($del_empleado === $pedido) {

                $exactos[] = $empleado;

            } elseif ($pedido !== '' && self::contiene_todas_las_palabras($del_empleado, $pedido)) {

                $que_lo_contienen[] = $empleado;
            }
        }

        return count($exactos) === 1 ? $exactos : (count($exactos) > 1 ? $exactos : $que_lo_contienen);
    }

    /**
     * true si el nombre del empleado contiene TODAS las palabras de lo pedido.
     *
     * @param  string  $del_empleado  Ya normalizado.
     * @param  string  $pedido  Ya normalizado.
     * @return bool
     */
    protected static function contiene_todas_las_palabras($del_empleado, $pedido): bool
    {
        foreach (preg_split('/\s+/u', $pedido, -1, PREG_SPLIT_NO_EMPTY) as $palabra) {

            if (strpos($del_empleado, $palabra) === false) {

                return false;
            }
        }

        return true;
    }

    /**
     * El «no encontré» con los nombres que se le parecen (por si lo escribió o lo dictó distinto), sin elegir ninguno.
     *
     * @param  int  $owner_id
     * @param  string  $nombre
     * @return array<string, mixed>
     */
    protected static function sin_coincidencias($owner_id, $nombre): array
    {
        $respuesta = [
            'ok'    => false,
            'error' => 'No encontré ningún empleado que se llame «' . $nombre . '».',
        ];

        $parecidos = BusquedaPorPalabrasIaHelper::parecidos(User::where('owner_id', $owner_id), $nombre, 'name');

        if (count($parecidos)) {

            $respuesta['parecidos'] = $parecidos;
            $respuesta['nota']      = 'Preguntale a la persona si es alguno de estos y volvé a consultar con su nombre; nunca elijas uno sin que te lo confirme.';
        }

        return $respuesta;
    }
}
