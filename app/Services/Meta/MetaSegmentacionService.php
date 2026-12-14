<?php

namespace App\Services\Meta;

/**
 * Las lecturas de segmentación del agente de anuncios (misión meta-campanas-agente, 14/12/2026, etapa E1): buscar
 * intereses, buscar ubicaciones y estimar el tamaño de un público antes de gastar.
 *
 * 🔴 SÓLO LEE (`GET search`, `GET act_x/delivery_estimate`): nada de esto escribe en Meta. Un error de Graph vuelve
 * como `['error' => texto]` con el mensaje de Meta, nunca como excepción.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaSegmentacionService
{
    /** Cuántos intereses o ubicaciones trae una búsqueda. */
    const LIMITE_DE_BUSQUEDA = 25;

    /** Tipos de ubicación que entiende la búsqueda, con su nombre en Meta. */
    const TIPOS_DE_UBICACION = ['pais' => 'country', 'provincia' => 'region', 'ciudad' => 'city'];

    /** Objetivos de optimización que acepta la estimación. */
    const OBJETIVOS_DE_ESTIMACION = ['CONVERSATIONS', 'REACH', 'IMPRESSIONS', 'LINK_CLICKS', 'LEAD_GENERATION', 'OFFSITE_CONVERSIONS'];

    /** @var \App\Services\Meta\MetaAnunciosService */
    protected $base;

    public function __construct()
    {
        $this->base = new MetaAnunciosService();
    }

    /**
     * Busca intereses de Meta para segmentar (`GET search?type=adinterest`).
     *
     * @param  int  $owner_id
     * @param  array  $input  `texto`.
     * @return array  `['intereses' => [{id, nombre, tamano}]]` o `['error' => texto]`.
     */
    public function buscar_intereses($owner_id, array $input)
    {
        $texto = isset($input['texto']) ? trim((string) $input['texto']) : '';

        if ($texto === '') {

            return ['error' => 'Decime qué buscar (texto), por ejemplo "ferretería".'];
        }

        $contexto = $this->base->contexto($owner_id, false);

        if (isset($contexto['error'])) {

            return $contexto;
        }

        try {

            $respuesta = $contexto['cliente']->get('search', [
                'type'   => 'adinterest',
                'q'      => $texto,
                'locale' => 'es_LA',
                'limit'  => self::LIMITE_DE_BUSQUEDA,
            ]);

        } catch (MetaGraphException $e) {

            return ['error' => $this->base->falla($contexto, $e)];
        }

        $intereses = [];

        foreach ((isset($respuesta['data']) && is_array($respuesta['data']) ? $respuesta['data'] : []) as $fila) {

            if (!is_array($fila) || empty($fila['id'])) {
                continue;
            }

            $tamano = null;

            if (isset($fila['audience_size_lower_bound'])) {

                $tamano = (int) $fila['audience_size_lower_bound'];

            } elseif (isset($fila['audience_size'])) {

                $tamano = (int) $fila['audience_size'];
            }

            $intereses[] = [
                'id'     => (string) $fila['id'],
                'nombre' => isset($fila['name']) ? (string) $fila['name'] : '',
                'tamano' => $tamano,
                'tema'   => isset($fila['topic']) ? (string) $fila['topic'] : null,
            ];
        }

        return ['intereses' => $intereses];
    }

    /**
     * Busca ubicaciones de Argentina para segmentar (`GET search?type=adgeolocation`).
     *
     * @param  int  $owner_id
     * @param  array  $input  `texto`, `tipos?` (pais, provincia, ciudad).
     * @return array  `['ubicaciones' => [{key, nombre, tipo, provincia}]]` o `['error' => texto]`.
     */
    public function buscar_ubicaciones($owner_id, array $input)
    {
        $texto = isset($input['texto']) ? trim((string) $input['texto']) : '';

        if ($texto === '') {

            return ['error' => 'Decime qué lugar buscar (texto), por ejemplo "Rafaela".'];
        }

        // Los tipos pedidos (en castellano) como los nombra Meta; por defecto país, provincia y ciudad.
        $tipos = [];

        foreach ((isset($input['tipos']) && is_array($input['tipos']) ? $input['tipos'] : []) as $tipo) {

            if (isset(self::TIPOS_DE_UBICACION[(string) $tipo])) {

                $tipos[] = self::TIPOS_DE_UBICACION[(string) $tipo];
            }
        }

        if (!count($tipos)) {

            $tipos = array_values(self::TIPOS_DE_UBICACION);
        }

        $contexto = $this->base->contexto($owner_id, false);

        if (isset($contexto['error'])) {

            return $contexto;
        }

        try {

            $respuesta = $contexto['cliente']->get('search', [
                'type'           => 'adgeolocation',
                'q'              => $texto,
                'country_code'   => 'AR',
                'location_types' => json_encode(array_values(array_unique($tipos))),
                'limit'          => self::LIMITE_DE_BUSQUEDA,
            ]);

        } catch (MetaGraphException $e) {

            return ['error' => $this->base->falla($contexto, $e)];
        }

        $ubicaciones = [];

        foreach ((isset($respuesta['data']) && is_array($respuesta['data']) ? $respuesta['data'] : []) as $fila) {

            if (!is_array($fila) || empty($fila['key'])) {
                continue;
            }

            $ubicaciones[] = [
                'key'       => (string) $fila['key'],
                'nombre'    => isset($fila['name']) ? (string) $fila['name'] : '',
                'tipo'      => isset($fila['type']) ? (string) $fila['type'] : '',
                'provincia' => isset($fila['region']) ? (string) $fila['region'] : null,
                'pais'      => isset($fila['country_code']) ? (string) $fila['country_code'] : null,
            ];
        }

        return ['ubicaciones' => $ubicaciones];
    }

    /**
     * Estima cuánta gente alcanza una segmentación (`GET act_x/delivery_estimate`), con los campos vigentes
     * (`estimate_mau_lower_bound`, `estimate_mau_upper_bound` y `estimate_ready`; `estimate_dau` está dado de baja).
     *
     * @param  int  $owner_id
     * @param  array  $input  `segmentacion` (targeting spec), `objetivo?`.
     * @return array  `['minimo','maximo','lista','texto']` o `['error' => texto]`.
     */
    public function estimar($owner_id, array $input)
    {
        $segmentacion = isset($input['segmentacion']) && is_array($input['segmentacion']) ? $input['segmentacion'] : [];

        if (!count($segmentacion)) {

            return ['error' => 'Falta la segmentación (segmentacion): al menos la ubicación (geo_locations).'];
        }

        $objetivo = isset($input['objetivo']) ? strtoupper(trim((string) $input['objetivo'])) : 'CONVERSATIONS';

        if (!in_array($objetivo, self::OBJETIVOS_DE_ESTIMACION, true)) {

            $objetivo = 'CONVERSATIONS';
        }

        $contexto = $this->base->contexto($owner_id);

        if (isset($contexto['error'])) {

            return $contexto;
        }

        try {

            $respuesta = $contexto['cliente']->get($contexto['cuenta'] . '/delivery_estimate', [
                'targeting_spec'    => json_encode($segmentacion),
                'optimization_goal' => $objetivo,
            ]);

        } catch (MetaGraphException $e) {

            return ['error' => $this->base->falla($contexto, $e)];
        }

        $fila = isset($respuesta['data'][0]) && is_array($respuesta['data'][0]) ? $respuesta['data'][0] : [];

        $minimo = isset($fila['estimate_mau_lower_bound']) ? (int) $fila['estimate_mau_lower_bound'] : null;
        $maximo = isset($fila['estimate_mau_upper_bound']) ? (int) $fila['estimate_mau_upper_bound'] : null;
        $lista = isset($fila['estimate_ready']) ? (bool) $fila['estimate_ready'] : false;

        if (is_null($minimo) || is_null($maximo)) {

            return ['error' => 'Meta todavía no tiene una estimación para esa segmentación: probá con una más amplia.'];
        }

        return [
            'minimo' => $minimo,
            'maximo' => $maximo,
            'lista'  => $lista,
            'texto'  => 'Con esa segmentación Meta estima entre ' . $minimo . ' y ' . $maximo . ' personas por mes.',
        ];
    }
}
