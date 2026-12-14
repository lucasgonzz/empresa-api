<?php

namespace App\Services\Meta;

use App\Models\MetaObjetoPublicitario;

/**
 * Las métricas de los anuncios por conjunto o por anuncio, con recomendaciones (misión meta-campanas-agente,
 * 14/12/2026, etapa E1). Reutiliza de `MetaRendimientoService` el rango de fechas (máximo 90 días) y la regla de
 * resultados (un `action_type` por grupo, nunca la suma de equivalentes).
 *
 * 🔴 SÓLO LEE (`GET act_x/insights`) y sólo RECOMIENDA: pausar, escalar o cambiar un creativo es otra herramienta
 * (o la tarjeta de gasto); acá no se escribe nada en Meta.
 *
 * Recomendaciones, con umbrales constantes:
 *   - cambiar_creativo (anuncio): ≥ 1.000 impresiones y CTR < 0,5 %.
 *   - renovar_creativo (conjunto): frecuencia > 3,0.
 *   - escalar (conjunto): ≥ 10 resultados y costo por resultado ≤ 0,7 × el de la campaña (los conjuntos de la respuesta).
 *   - pausar (conjunto): gasto ≥ 2 × su presupuesto diario (registro local) y ningún resultado.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaMetricasService extends MetaRendimientoService
{
    /** Impresiones mínimas para opinar del CTR de un anuncio. */
    const IMPRESIONES_MINIMAS_PARA_CTR = 1000;

    /** CTR (%) por debajo del cual se recomienda cambiar el creativo. */
    const CTR_MINIMO = 0.5;

    /** Frecuencia por encima de la cual se recomienda renovar el creativo. */
    const FRECUENCIA_MAXIMA = 3.0;

    /** Resultados mínimos de un conjunto para recomendar escalarlo. */
    const RESULTADOS_MINIMOS_PARA_ESCALAR = 10;

    /** Un conjunto escala si su costo por resultado es a lo sumo esta parte del de la campaña. */
    const PARTE_DEL_COSTO_PARA_ESCALAR = 0.7;

    /** Veces su presupuesto diario que tiene que haber gastado sin resultados para recomendar pausarlo. */
    const VECES_DE_PRESUPUESTO_PARA_PAUSAR = 2;

    /** Filas que trae como máximo una consulta. */
    const MAXIMO_DE_FILAS = 500;

    /**
     * Lee las métricas y calcula las recomendaciones.
     *
     * @param  int  $owner_id
     * @param  array  $input  `campana_id?`, `nivel` (conjunto o anuncio), `desde?`, `hasta?`, `por_dia?`.
     * @return array  `['filas' => [...], 'recomendaciones' => [...]]` o `['error' => texto]`.
     */
    public function metricas($owner_id, array $input)
    {
        $nivel = isset($input['nivel']) && (string) $input['nivel'] === 'anuncio' ? 'ad' : 'adset';

        $rango = $this->resolver_rango(
            isset($input['desde']) ? $input['desde'] : null,
            isset($input['hasta']) ? $input['hasta'] : null
        );

        if (isset($rango['error'])) {

            return $rango;
        }

        $base = new MetaAnunciosService();

        $contexto = $base->contexto($owner_id);

        if (isset($contexto['error'])) {

            return $contexto;
        }

        $por_dia = !empty($input['por_dia']);
        $campana_id = isset($input['campana_id']) ? trim((string) $input['campana_id']) : '';

        $consulta = [
            'level'      => $nivel,
            'time_range' => json_encode(['since' => $rango['desde'], 'until' => $rango['hasta']]),
            'fields'     => ($nivel === 'adset' ? 'campaign_id,adset_id,adset_name' : 'campaign_id,adset_id,ad_id,ad_name')
                . ',spend,impressions,reach,clicks,ctr,frequency,actions',
            'limit'      => self::MAXIMO_DE_FILAS,
        ];

        if ($por_dia) {

            $consulta['time_increment'] = 1;
        }

        if ($campana_id !== '') {

            $consulta['filtering'] = json_encode([['field' => 'campaign.id', 'operator' => 'IN', 'value' => [$campana_id]]]);
        }

        try {

            $respuesta = $contexto['cliente']->get($contexto['cuenta'] . '/insights', $consulta);

        } catch (MetaGraphException $e) {

            return ['error' => $base->falla($contexto, $e)];
        }

        $filas = [];

        foreach ((isset($respuesta['data']) && is_array($respuesta['data']) ? $respuesta['data'] : []) as $fila) {

            if (!is_array($fila)) {
                continue;
            }

            $filas[] = $this->fila_de_salida($fila, $nivel);
        }

        return [
            'cuenta'          => $contexto['cuenta'],
            'moneda'          => $contexto['moneda'],
            'desde'           => $rango['desde'],
            'hasta'           => $rango['hasta'],
            'filas'           => $filas,
            'recomendaciones' => $this->recomendaciones($owner_id, $filas, $nivel, $contexto),
        ];
    }

    /**
     * Una fila de Graph como la ve el agente.
     *
     * @param  array  $fila
     * @param  string  $nivel  adset o ad.
     * @return array
     */
    protected function fila_de_salida(array $fila, $nivel)
    {
        $salida = $nivel === 'adset'
            ? ['conjunto_id' => isset($fila['adset_id']) ? (string) $fila['adset_id'] : '', 'conjunto' => isset($fila['adset_name']) ? (string) $fila['adset_name'] : '']
            : ['anuncio_id' => isset($fila['ad_id']) ? (string) $fila['ad_id'] : '', 'anuncio' => isset($fila['ad_name']) ? (string) $fila['ad_name'] : ''];

        return array_merge($salida, [
            'fecha'       => isset($fila['date_start']) ? (string) $fila['date_start'] : null,
            'gasto'       => isset($fila['spend']) ? round((float) $fila['spend'], 2) : 0.0,
            'impresiones' => isset($fila['impressions']) ? (int) $fila['impressions'] : 0,
            'alcance'     => isset($fila['reach']) ? (int) $fila['reach'] : 0,
            'clics'       => isset($fila['clicks']) ? (int) $fila['clicks'] : 0,
            'ctr'         => isset($fila['ctr']) ? round((float) $fila['ctr'], 2) : 0.0,
            'frecuencia'  => isset($fila['frequency']) ? round((float) $fila['frequency'], 2) : 0.0,
            'resultados'  => $this->resultados(isset($fila['actions']) && is_array($fila['actions']) ? $fila['actions'] : []),
        ]);
    }

    /**
     * Cuántos resultados cuentan para costo por resultado: conversaciones, clientes potenciales y compras.
     *
     * @param  array  $resultados  `[{tipo, cantidad}]` de una fila.
     * @return int
     */
    protected function resultados_que_cuentan(array $resultados)
    {
        $total = 0;

        foreach ($resultados as $resultado) {

            if (in_array($resultado['tipo'], ['conversaciones iniciadas', 'clientes potenciales', 'compras'], true)) {

                $total += (int) $resultado['cantidad'];
            }
        }

        return $total;
    }

    /**
     * Las recomendaciones, calculadas sobre las filas JUNTADAS por objeto (una consulta por día no cambia el veredicto).
     *
     * @param  int  $owner_id
     * @param  array  $filas  Las filas de salida.
     * @param  string  $nivel  adset o ad.
     * @param  array  $contexto
     * @return array<int, array{tipo: string, objeto_id: string, texto: string}>
     */
    protected function recomendaciones($owner_id, array $filas, $nivel, array $contexto)
    {
        $clave_id = $nivel === 'adset' ? 'conjunto_id' : 'anuncio_id';
        $clave_nombre = $nivel === 'adset' ? 'conjunto' : 'anuncio';

        // Un acumulado por objeto, en el orden en que aparecen.
        $objetos = [];

        foreach ($filas as $fila) {

            $id = (string) $fila[$clave_id];

            if (!isset($objetos[$id])) {

                $objetos[$id] = ['nombre' => $fila[$clave_nombre], 'gasto' => 0.0, 'impresiones' => 0, 'clics' => 0, 'frecuencia_ponderada' => 0.0, 'resultados' => 0];
            }

            $objetos[$id]['gasto'] += $fila['gasto'];
            $objetos[$id]['impresiones'] += $fila['impresiones'];
            $objetos[$id]['clics'] += $fila['clics'];
            $objetos[$id]['frecuencia_ponderada'] += $fila['frecuencia'] * $fila['impresiones'];
            $objetos[$id]['resultados'] += $this->resultados_que_cuentan($fila['resultados']);
        }

        $recomendaciones = [];

        if ($nivel === 'ad') {

            foreach ($objetos as $id => $objeto) {

                $ctr = $objeto['impresiones'] > 0 ? ($objeto['clics'] / $objeto['impresiones']) * 100 : 0.0;

                if ($objeto['impresiones'] >= self::IMPRESIONES_MINIMAS_PARA_CTR && $ctr < self::CTR_MINIMO) {

                    $recomendaciones[] = [
                        'tipo'      => 'cambiar_creativo',
                        'objeto_id' => (string) $id,
                        'texto'     => 'El anuncio "' . $objeto['nombre'] . '" tiene un CTR de ' . round($ctr, 2) . ' % con ' . $objeto['impresiones'] . ' impresiones: conviene cambiar el video o la imagen.',
                    ];
                }
            }

            return $recomendaciones;
        }

        // Costo por resultado de toda la campaña (los conjuntos de la respuesta).
        $gasto_total = 0.0;
        $resultados_totales = 0;

        foreach ($objetos as $objeto) {

            $gasto_total += $objeto['gasto'];
            $resultados_totales += $objeto['resultados'];
        }

        $costo_de_campana = $resultados_totales > 0 ? $gasto_total / $resultados_totales : null;

        foreach ($objetos as $id => $objeto) {

            $frecuencia = $objeto['impresiones'] > 0 ? $objeto['frecuencia_ponderada'] / $objeto['impresiones'] : 0.0;

            if ($frecuencia > self::FRECUENCIA_MAXIMA) {

                $recomendaciones[] = [
                    'tipo'      => 'renovar_creativo',
                    'objeto_id' => (string) $id,
                    'texto'     => 'El conjunto "' . $objeto['nombre'] . '" tiene frecuencia ' . round($frecuencia, 2) . ': la gente ya vio tanto el anuncio que conviene renovar el creativo.',
                ];
            }

            if (!is_null($costo_de_campana) && $objeto['resultados'] >= self::RESULTADOS_MINIMOS_PARA_ESCALAR
                && ($objeto['gasto'] / $objeto['resultados']) <= self::PARTE_DEL_COSTO_PARA_ESCALAR * $costo_de_campana) {

                $recomendaciones[] = [
                    'tipo'      => 'escalar',
                    'objeto_id' => (string) $id,
                    'texto'     => 'El conjunto "' . $objeto['nombre'] . '" consigue resultados bastante más baratos que el resto de la campaña: conviene escalar 20 % su presupuesto (es una tarjeta de gasto que el dueño confirma).',
                ];
            }

            if ($objeto['resultados'] === 0) {

                $fila_del_registro = MetaObjetoPublicitario::where('owner_id', (int) $owner_id)->where('meta_id', (string) $id)->first();

                if ($fila_del_registro && (int) $fila_del_registro->presupuesto_diario > 0) {

                    $presupuesto = (int) $fila_del_registro->presupuesto_diario / (int) $contexto['offset'];

                    if ($objeto['gasto'] >= self::VECES_DE_PRESUPUESTO_PARA_PAUSAR * $presupuesto) {

                        $recomendaciones[] = [
                            'tipo'      => 'pausar',
                            'objeto_id' => (string) $id,
                            'texto'     => 'El conjunto "' . $objeto['nombre'] . '" gastó ' . round($objeto['gasto'], 2) . ' (más del doble de su presupuesto diario) sin ningún resultado: conviene pausar.',
                        ];
                    }
                }
            }
        }

        return $recomendaciones;
    }
}
