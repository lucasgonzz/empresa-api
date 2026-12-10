<?php

namespace App\Services\Meta;

use Carbon\Carbon;

/**
 * El rendimiento de los anuncios del comercio por campaña (gasto, alcance, impresiones, clics y resultados),
 * leído de la cuenta publicitaria que el dueño eligió (misión meta-conexion-clientes, 10/12/2026).
 *
 * 🔴 SÓLO LEE. Va por `MetaGraphClient::get()` (`GET act_x/insights`); crear, activar, pausar o tocar el
 * presupuesto de una campaña no existe en esta clase ni es alcanzable (la lista blanca del cliente de Graph lo
 * corta). Es la garantía de que esta misión no gasta plata.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaRendimientoService
{
    /** Máximo de días que abarca una consulta. */
    const MAX_DIAS = 90;

    /** Cuántos días mira si el agente no dice fechas (termina ayer: el día de hoy está incompleto). */
    const DIAS_POR_DEFECTO = 7;

    /** Cuántas campañas trae como máximo una consulta. */
    const MAX_CAMPANAS = 100;

    /**
     * Los resultados que le sirven al dueño: por grupo, los tipos de acción EQUIVALENTES en orden de prioridad. Meta
     * suele informar el mismo hecho con dos tipos a la vez (por ejemplo `lead` y `onsite_conversion.lead_grouped`):
     * se toma SÓLO el primero que exista, nunca la suma (contaría doble). Lo que no figura acá (reacciones, vistas
     * de video, etc.) no se cuenta como «resultado» para no llenar la respuesta de ruido.
     *
     * @var array<string, array<int, string>>
     */
    const GRUPOS_DE_RESULTADOS = [
        'conversaciones iniciadas'       => ['onsite_conversion.messaging_conversation_started_7d'],
        'clientes potenciales'           => ['lead', 'onsite_conversion.lead_grouped'],
        'compras'                        => ['omni_purchase', 'purchase'],
        'clics en el enlace'             => ['link_click'],
        'visitas a la página de destino' => ['landing_page_view'],
    ];

    /**
     * Lee el rendimiento por campaña de la cuenta publicitaria elegida.
     *
     * @param  int  $owner_id  Dueño del comercio.
     * @param  string|null  $desde  AAAA-MM-DD (sin fechas: los últimos 7 días).
     * @param  string|null  $hasta  AAAA-MM-DD.
     * @return array  `['cuenta', 'moneda', 'desde', 'hasta', 'campanas', 'totales']` o `['error' => texto]`.
     */
    public function consultar($owner_id, $desde = null, $hasta = null)
    {
        $conexion = new MetaConexionService();

        $conector = $conexion->conector($owner_id);

        $falla = $conexion->falla_si_no_usable($conector);

        if ($falla) {

            return ['error' => $falla['message']];
        }

        $extra = is_array($conector->extra_config) ? $conector->extra_config : [];

        if (empty($extra['cuenta_publicitaria_id'])) {

            return ['error' => 'Todavía no hay una cuenta publicitaria elegida: pedile al dueño que elegí la cuenta publicitaria en Integraciones → Facebook e Instagram.'];
        }

        $rango = $this->resolver_rango($desde, $hasta);

        if (isset($rango['error'])) {

            return $rango;
        }

        try {

            $respuesta = (new MetaGraphClient((string) $conector->access_token))->get($extra['cuenta_publicitaria_id'] . '/insights', [
                'level'      => 'campaign',
                'time_range' => json_encode(['since' => $rango['desde'], 'until' => $rango['hasta']]),
                'fields'     => 'campaign_name,spend,reach,impressions,clicks,actions',
                'limit'      => self::MAX_CAMPANAS,
            ]);

        } catch (MetaGraphException $e) {

            $falla = $conexion->falla_de_graph($conector, $e);

            return ['error' => $falla['message']];
        }

        $campanas = [];
        $total_gasto = 0.0;
        $total_impresiones = 0;
        $total_clics = 0;

        foreach ((isset($respuesta['data']) && is_array($respuesta['data']) ? $respuesta['data'] : []) as $fila) {

            if (!is_array($fila)) {

                continue;
            }

            $campana = [
                'nombre'      => isset($fila['campaign_name']) ? (string) $fila['campaign_name'] : '(sin nombre)',
                'gasto'       => isset($fila['spend']) ? round((float) $fila['spend'], 2) : 0.0,
                'alcance'     => isset($fila['reach']) ? (int) $fila['reach'] : 0,
                'impresiones' => isset($fila['impressions']) ? (int) $fila['impressions'] : 0,
                'clics'       => isset($fila['clicks']) ? (int) $fila['clicks'] : 0,
                'resultados'  => $this->resultados(isset($fila['actions']) && is_array($fila['actions']) ? $fila['actions'] : []),
            ];

            $total_gasto += $campana['gasto'];
            $total_impresiones += $campana['impresiones'];
            $total_clics += $campana['clics'];

            $campanas[] = $campana;
        }

        $resultado = [
            'cuenta'   => isset($extra['cuenta_publicitaria_nombre']) ? (string) $extra['cuenta_publicitaria_nombre'] : (string) $extra['cuenta_publicitaria_id'],
            'moneda'   => isset($extra['cuenta_publicitaria_moneda']) ? (string) $extra['cuenta_publicitaria_moneda'] : '',
            'desde'    => $rango['desde'],
            'hasta'    => $rango['hasta'],
            'campanas' => $campanas,
            'totales'  => [
                'gasto'       => round($total_gasto, 2),
                'impresiones' => $total_impresiones,
                'clics'       => $total_clics,
            ],
        ];

        if (!count($campanas)) {

            $resultado['aviso'] = 'No hubo campañas con actividad en ese período.';
        }

        if (!empty($respuesta['paging']['next'])) {

            $resultado['aviso'] = 'Hay más de ' . self::MAX_CAMPANAS . ' campañas: estas son las primeras, los totales no incluyen el resto.';
        }

        return $resultado;
    }

    /**
     * El rango de fechas pedido, o los últimos 7 días (hasta ayer) si no dijo nada. Máximo 90 días.
     *
     * @param  string|null  $desde
     * @param  string|null  $hasta
     * @return array  `['desde' => 'AAAA-MM-DD', 'hasta' => 'AAAA-MM-DD']` o `['error' => texto]`.
     */
    protected function resolver_rango($desde, $hasta)
    {
        $desde = trim((string) $desde);
        $hasta = trim((string) $hasta);

        $ayer = Carbon::today()->subDay();

        $fin = $hasta !== '' ? $this->fecha($hasta) : ($desde !== '' ? Carbon::today() : $ayer);
        $inicio = $desde !== '' ? $this->fecha($desde) : (!is_null($fin) ? $fin->copy()->subDays(self::DIAS_POR_DEFECTO - 1) : null);

        if (is_null($inicio) || is_null($fin)) {

            return ['error' => 'Las fechas tienen que venir como AAAA-MM-DD (por ejemplo 2026-12-01).'];
        }

        if ($inicio->gt($fin)) {

            return ['error' => 'La fecha "desde" es posterior a la fecha "hasta". Revisalas.'];
        }

        if ($inicio->diffInDays($fin) + 1 > self::MAX_DIAS) {

            return ['error' => 'El rango es demasiado largo: como máximo se consultan ' . self::MAX_DIAS . ' días de una vez. Pedí un período más corto.'];
        }

        return ['desde' => $inicio->format('Y-m-d'), 'hasta' => $fin->format('Y-m-d')];
    }

    /**
     * Una fecha AAAA-MM-DD estricta, o null.
     *
     * @param  string  $texto
     * @return \Carbon\Carbon|null
     */
    protected function fecha($texto)
    {
        try {

            $fecha = Carbon::createFromFormat('!Y-m-d', $texto);

        } catch (\Throwable $e) {

            return null;
        }

        return $fecha && $fecha->format('Y-m-d') === $texto ? $fecha : null;
    }

    /**
     * Las acciones de una campaña como resultados con nombre para el dueño (uno por grupo de GRUPOS_DE_RESULTADOS,
     * el primer tipo que exista: nunca la suma de equivalentes).
     *
     * @param  array  $acciones  `actions` de Graph: `[{action_type, value}]`.
     * @return array<int, array{tipo: string, cantidad: int}>
     */
    protected function resultados(array $acciones)
    {
        // Valor de cada tipo de acción que vino.
        $valores = [];

        foreach ($acciones as $accion) {

            if (is_array($accion) && isset($accion['action_type'])) {

                $valores[(string) $accion['action_type']] = (int) (isset($accion['value']) ? $accion['value'] : 0);
            }
        }

        $lista = [];

        foreach (self::GRUPOS_DE_RESULTADOS as $nombre => $tipos) {

            foreach ($tipos as $tipo) {

                if (isset($valores[$tipo])) {

                    $lista[] = ['tipo' => $nombre, 'cantidad' => $valores[$tipo]];

                    break;
                }
            }
        }

        return $lista;
    }
}
