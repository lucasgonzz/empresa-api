<?php

namespace App\Services\Meta;

use App\Models\MetaObjetoPublicitario;
use Illuminate\Support\Facades\DB;

/**
 * La receta del embudo SIN TIENDA del agente de anuncios (misión meta-campanas-agente, 14/12/2026, etapa E1):
 * una campaña de Interacción con destino WhatsApp, dos públicos (interacción y video) y dos conjuntos, uno frío
 * (80 % del presupuesto) y otro de remarketing (20 %).
 *
 * 🔴 TODO SALE EN PAUSA y NADA ACTIVA NI GASTA. La campaña lleva un tope total de gasto (`spend_cap`) obligatorio y
 * mayor a cero; el presupuesto vive en los conjuntos. Para activar, el dueño confirma una tarjeta `gasto_meta`
 * (ver PropuestaGastoMetaIaHelper): esta clase no tiene cómo hacerlo.
 *
 * Todo se valida ANTES de escribir (tope, mínimos de la cuenta, radio de la ciudad, intereses vigentes) y todo lo
 * que se crea queda en el registro local `meta_objetos_publicitarios`. Los importes entran en PESOS.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaEmbudoService
{
    /** Parte del presupuesto diario que va al conjunto de remarketing (el resto va al frío). */
    const PARTE_DE_REMARKETING = 0.2;

    /** Personas mínimas en CADA público para que valga la pena el remarketing. */
    const MINIMO_PARA_REMARKETING = 1000;

    /** Radio permitido para una ciudad (km): Meta no acepta menos de 17 ni más de 80. */
    const RADIO_MINIMO_DE_CIUDAD = 17;
    const RADIO_MAXIMO_DE_CIUDAD = 80;

    /** Radio por defecto de una ciudad y de una sucursal (km). */
    const RADIO_POR_DEFECTO_DE_CIUDAD = 20;
    const RADIO_POR_DEFECTO_DE_SUCURSAL = 10;

    /** Edad máxima de `age_min` cuando el público ampliado está prendido (Meta no deja más). */
    const EDAD_MINIMA_CON_PUBLICO_AMPLIADO = 25;

    /** Días de retención de los públicos de la receta. */
    const DIAS_DE_RETENCION = 30;

    /** @var \App\Services\Meta\MetaAnunciosService */
    protected $base;

    /** @var \App\Services\Meta\MetaPublicosService */
    protected $publicos;

    public function __construct()
    {
        $this->base = new MetaAnunciosService();
        $this->publicos = new MetaPublicosService();
    }

    /**
     * Arma el embudo en pausa.
     *
     * @param  int  $owner_id
     * @param  array  $input  `presupuesto_diario_total`, `tope_total`, `fecha_fin?`, `ubicacion`, `edad_min?`, `edad_max?`,
     *                        `generos?`, `intereses?`, `publico_ampliado?`.
     * @param  int|null  $ai_message_id
     * @return array  Resultado con los ids y el texto para el dueño, o `['error' => texto]`.
     */
    public function armar($owner_id, array $input, $ai_message_id = null)
    {
        // 1. Lo que se valida sin salir a Meta.
        $tope = isset($input['tope_total']) && is_numeric($input['tope_total']) ? (float) $input['tope_total'] : 0.0;

        if ($tope <= 0) {

            return ['error' => 'Necesito el tope total de gasto (en pesos): es lo máximo que la campaña puede gastar en total y Meta la corta al llegar. Sin tope no armo nada. Preguntale al dueño cuánto como máximo quiere gastar en total.'];
        }

        $diario = isset($input['presupuesto_diario_total']) && is_numeric($input['presupuesto_diario_total']) ? (float) $input['presupuesto_diario_total'] : 0.0;

        if ($diario <= 0) {

            return ['error' => 'Necesito el presupuesto diario total (en pesos): lo que querés gastar por día entre todos los conjuntos.'];
        }

        $ubicacion = isset($input['ubicacion']) && is_array($input['ubicacion']) ? $input['ubicacion'] : [];

        $geo = $this->ubicacion_de_meta($owner_id, $ubicacion);

        if (isset($geo['error'])) {

            return $geo;
        }

        $contexto = $this->base->contexto($owner_id);

        if (isset($contexto['error'])) {

            return $contexto;
        }

        if ($contexto['pagina_id'] === '') {

            return ['error' => 'No hay una Página de Facebook elegida: pedile al dueño que la elija en Integraciones → Facebook e Instagram.'];
        }

        // 2. Los mínimos de la cuenta.
        try {

            $cuenta = $contexto['cliente']->get($contexto['cuenta'], ['fields' => 'currency,min_daily_budget,min_campaign_group_spend_cap']);

        } catch (MetaGraphException $e) {

            return ['error' => $this->base->falla($contexto, $e)];
        }

        $tope_menores = $this->base->a_menores($tope, $contexto);
        $diario_menores = $this->base->a_menores($diario, $contexto);
        $remarketing_menores = (int) round($diario_menores * self::PARTE_DE_REMARKETING);
        $frio_menores = $diario_menores - $remarketing_menores;

        if (!empty($cuenta['min_campaign_group_spend_cap']) && $tope_menores < (int) $cuenta['min_campaign_group_spend_cap']) {

            return ['error' => 'El tope total es menor al mínimo que acepta esta cuenta publicitaria: ' . $this->pesos($this->base->a_pesos($cuenta['min_campaign_group_spend_cap'], $contexto)) . '. Subí el tope (o preguntale al dueño si quiere gastar al menos eso).'];
        }

        if (!empty($cuenta['min_daily_budget'])) {

            $minimo = (int) $cuenta['min_daily_budget'];

            if ($remarketing_menores < $minimo || $frio_menores < $minimo) {

                return ['error' => 'Con ' . $this->pesos($diario) . ' por día el reparto (80 % frío, 20 % remarketing) deja un conjunto en ' . $this->pesos($this->base->a_pesos(min($frio_menores, $remarketing_menores), $contexto)) . ', y esta cuenta pide al menos ' . $this->pesos($this->base->a_pesos($minimo, $contexto)) . ' por día en cada conjunto. Subí el presupuesto diario total.'];
            }
        }

        // 3. Los intereses que Meta todavía acepta.
        $intereses = $this->intereses_vigentes($contexto, isset($input['intereses']) && is_array($input['intereses']) ? $input['intereses'] : []);

        if (isset($intereses['error'])) {

            return $intereses;
        }

        // 4. Los públicos (los que ya existen en el registro se reutilizan).
        $avisos = [];
        $publicos_ids = [];

        foreach (['interaccion', 'video'] as $tipo_de_publico) {

            $publico = $this->publicos->crear_publico($owner_id, ['tipo' => $tipo_de_publico, 'dias' => self::DIAS_DE_RETENCION], $ai_message_id, true);

            if (isset($publico['error'])) {

                $avisos[] = 'No pude armar el público de ' . $tipo_de_publico . ': ' . $publico['error'];

                continue;
            }

            $publicos_ids[] = $publico['publico_id'];
        }

        // 5. Los tamaños: el remarketing sólo vale con todos los públicos grandes.
        $tamanos = $this->publicos->tamanos_por_id($contexto);

        $con_remarketing = count($publicos_ids) === 2;

        foreach ($publicos_ids as $publico_id) {

            $tamano = is_array($tamanos) && isset($tamanos[$publico_id]) ? (int) $tamanos[$publico_id] : 0;

            if ($tamano < self::MINIMO_PARA_REMARKETING) {

                $con_remarketing = false;
            }
        }

        // 6. La campaña. 🔴 Sólo se reutiliza lo que está EN PAUSA y es lo mismo que se pide ahora (la huella de los parámetros);
        // si ya hay un embudo que no está en pausa no se arma otro, y si está en pausa con otros parámetros se arma uno nuevo con otro nombre.
        $comercio = $this->base->nombre_del_comercio($contexto);
        $nombre_base = $comercio . ' | Embudo';

        // 🔴 La huella cubre TODO lo que entra a armar() y cambia lo que se manda a Meta (no sólo unos campos): el pedido normalizado
        // (claves y listas ordenadas, números como números), con lo ya resuelto (montos en unidades menores, ubicación de Meta e
        // intereses vigentes) en lugar de lo crudo. Sólo se saca lo que no viaja a Meta (`fecha_fin` queda para la tarjeta de gasto).
        // Un parámetro nuevo que se agregue al pedido entra solo en la huella.
        $ids_de_intereses = [];

        foreach ($intereses['validos'] as $interes) {

            $ids_de_intereses[] = (string) (isset($interes['id']) ? $interes['id'] : '');
        }

        $para_la_huella = $input;

        unset($para_la_huella['fecha_fin'], $para_la_huella['presupuesto_diario_total'], $para_la_huella['tope_total'], $para_la_huella['ubicacion'], $para_la_huella['intereses']);

        $para_la_huella['publico_ampliado'] = !array_key_exists('publico_ampliado', $input) || filter_var($input['publico_ampliado'], FILTER_VALIDATE_BOOLEAN);
        $para_la_huella['_tope'] = $tope_menores;
        $para_la_huella['_frio'] = $con_remarketing ? $frio_menores : $diario_menores;
        $para_la_huella['_remarketing'] = $con_remarketing ? $remarketing_menores : 0;
        $para_la_huella['_ubicacion'] = $geo;
        $para_la_huella['_intereses'] = $ids_de_intereses;

        $huella = md5(json_encode($this->normalizar_para_la_huella($para_la_huella)));

        $existentes = $this->base->embudos_del_registro($owner_id, $nombre_base);

        foreach ($existentes as $existente) {

            if ((string) $existente->estado_meta !== 'PAUSED') {

                return ['error' => $this->texto_de_embudo_vigente($owner_id, $existente, $contexto)];
            }
        }

        $registrada = null;

        foreach ($existentes as $existente) {

            $datos_existentes = is_array($existente->datos) ? $existente->datos : [];

            if (isset($datos_existentes['huella']) && $datos_existentes['huella'] === $huella) {

                $registrada = $existente;

                break;
            }
        }

        // Antes de retomarla se relee su estado en Meta: si allá ya no está en pausa, es un embudo vigente (no se toca ni se arma otro).
        if ($registrada) {

            try {

                $en_meta = $contexto['cliente']->get((string) $registrada->meta_id, ['fields' => 'status']);

            } catch (MetaGraphException $e) {

                return ['error' => $this->base->falla($contexto, $e) . ' No armé nada: no pude confirmar que el embudo ' . $registrada->meta_id . ' siga en pausa.'];
            }

            if (isset($en_meta['status']) && (string) $en_meta['status'] !== 'PAUSED') {

                $registrada->update(['estado_meta' => (string) $en_meta['status']]);

                return ['error' => $this->texto_de_embudo_vigente($owner_id, $registrada, $contexto)];
            }
        }

        $nombre_de_campana = $registrada ? (string) $registrada->nombre : $nombre_base;

        if (!$registrada && count($existentes)) {

            // Hay un embudo en pausa con otros parámetros: el nuevo lleva la fecha (y la hora si hiciera falta) para no chocar.
            $usados = [];

            foreach ($existentes as $existente) {

                $usados[] = (string) $existente->nombre;
            }

            $nombre_de_campana = $nombre_base . ' ' . \Carbon\Carbon::now()->format('d/m/Y');

            if (in_array($nombre_de_campana, $usados, true)) {

                $nombre_de_campana = $nombre_base . ' ' . \Carbon\Carbon::now()->format('d/m/Y H:i');
            }
        }

        $campana = $registrada ? ['id' => (string) $registrada->meta_id] : $this->base->crear_objeto($contexto, 'campaigns', [
            'name'                            => $nombre_de_campana,
            'objective'                       => 'OUTCOME_ENGAGEMENT',
            'status'                          => 'PAUSED',
            'special_ad_categories'           => [],
            'spend_cap'                       => $tope_menores,
            'buying_type'                     => 'AUCTION',
            'is_adset_budget_sharing_enabled' => false,
        ]);

        if (isset($campana['error'])) {

            return $campana;
        }

        $campana_id = $campana['id'];

        if (!$registrada) {

            $this->base->registrar($owner_id, $contexto, MetaObjetoPublicitario::NIVEL_CAMPANA, $campana_id, $nombre_de_campana, [
                'estado_meta'   => 'PAUSED',
                'spend_cap'     => $tope_menores,
                'ai_message_id' => $ai_message_id,
                'datos'         => [
                    'fecha_fin' => isset($input['fecha_fin']) && trim((string) $input['fecha_fin']) !== '' ? trim((string) $input['fecha_fin']) : null,
                    'huella'    => $huella,
                ],
            ]);
        }

        // 7. Los conjuntos.
        $creados = [];

        $frio = $this->crear_conjunto($owner_id, $contexto, $ai_message_id, $campana_id, [
            'nombre'       => $nombre_de_campana . ' | 1 Frío',
            'etapa'        => 'frio',
            'presupuesto'  => $con_remarketing ? $frio_menores : $diario_menores,
            'segmentacion' => $this->segmentacion_fria($geo, $input, $intereses['validos'], $publicos_ids),
        ]);

        if (isset($frio['error'])) {

            return ['error' => $frio['error'] . ' Ya quedó creada la campaña ' . $campana_id . ' (en pausa).', 'campana_id' => $campana_id];
        }

        $creados[] = ['id' => $frio['id'], 'nombre' => $nombre_de_campana . ' | 1 Frío', 'presupuesto_diario' => $this->base->a_pesos(isset($frio['presupuesto']) ? $frio['presupuesto'] : ($con_remarketing ? $frio_menores : $diario_menores), $contexto)];

        if ($con_remarketing) {

            $remarketing = $this->crear_conjunto($owner_id, $contexto, $ai_message_id, $campana_id, [
                'nombre'       => $nombre_de_campana . ' | 2 Remarketing',
                'etapa'        => 'remarketing',
                'presupuesto'  => $remarketing_menores,
                'segmentacion' => $this->segmentacion_de_remarketing($geo, $publicos_ids),
            ]);

            if (isset($remarketing['error'])) {

                return ['error' => $remarketing['error'] . ' Ya quedaron creados la campaña ' . $campana_id . ' y el conjunto ' . $frio['id'] . ' (en pausa).', 'campana_id' => $campana_id];
            }

            $creados[] = ['id' => $remarketing['id'], 'nombre' => $nombre_de_campana . ' | 2 Remarketing', 'presupuesto_diario' => $this->base->a_pesos(isset($remarketing['presupuesto']) ? $remarketing['presupuesto'] : $remarketing_menores, $contexto)];

        } else {

            $avisos[] = 'No creé el conjunto 2 Remarketing: todavía hay un público con menos de 1.000 personas (o no existe). Todo el presupuesto diario quedó en el conjunto 1 Frío; cuando los públicos crezcan se puede armar el remarketing.';
        }

        if (count($intereses['descartados'])) {

            $avisos[] = 'Descarté estos intereses porque Meta ya no los acepta: ' . implode(', ', $intereses['descartados']) . '.';
        }

        $ids = [$campana_id];

        foreach ($creados as $creado) {

            $ids[] = $creado['id'];
        }

        // Lo que quedó en Meta (si se retomó un embudo en pausa, sus valores del registro y no los de este pedido).
        $tope_en_meta = $registrada && !is_null($registrada->spend_cap) ? $this->base->a_pesos((int) $registrada->spend_cap, $contexto) : $tope;
        $suma_diaria = 0;

        foreach ($creados as $creado) {

            $suma_diaria += $creado['presupuesto_diario'];
        }

        $encabezado = $registrada ? 'Retomé el embudo que ya estaba armado EN PAUSA (' . $nombre_de_campana . ')' : 'Armé el embudo EN PAUSA (' . $nombre_de_campana . ')';

        return [
            'ok'          => true,
            'campana_id'  => $campana_id,
            'conjuntos'   => $creados,
            'publicos'    => $publicos_ids,
            'tope_total'  => $tope_en_meta,
            'avisos'      => $avisos,
            'texto'       => $encabezado . ': campaña ' . $campana_id . ' (tope de gasto ' . $this->pesos($tope_en_meta) . ', presupuesto diario total ' . $this->pesos($suma_diaria) . '), ' . count($creados) . ' conjunto' . (count($creados) === 1 ? '' : 's') . ' (ids ' . implode(', ', array_slice($ids, 1)) . ') y los públicos. Nada gasta todavía. Faltan los anuncios (crear_anuncio_en_meta) y, para activarlo, la tarjeta de gasto: proponer_gasto_en_meta con operacion activar y los ids ' . implode(', ', $ids) . '. ' . implode(' ', $avisos),
        ];
    }

    /**
     * Normaliza un valor para la huella: claves ordenadas, listas ordenadas, números como números (los montos enteros) y sin nulos.
     *
     * @param  mixed  $valor
     * @return mixed
     */
    protected function normalizar_para_la_huella($valor)
    {
        if (is_array($valor)) {

            $limpio = [];

            foreach ($valor as $clave => $elemento) {

                if (is_null($elemento)) {
                    continue;
                }

                $limpio[$clave] = $this->normalizar_para_la_huella($elemento);
            }

            if (array_keys($limpio) === range(0, count($limpio) - 1)) {

                // Una lista: el orden no cambia lo que se manda.
                usort($limpio, function ($a, $b) {
                    return strcmp(json_encode($a), json_encode($b));
                });

                return $limpio;
            }

            ksort($limpio);

            return $limpio;
        }

        if (is_string($valor) && is_numeric($valor)) {

            $valor = $valor + 0;
        }

        if (is_float($valor) && floor($valor) == $valor) {

            return (int) $valor;
        }

        return $valor;
    }

    /**
     * El aviso de que ya hay un embudo que no está en pausa, con sus valores REALES del registro.
     *
     * @param  int  $owner_id
     * @param  \App\Models\MetaObjetoPublicitario  $campana
     * @param  array  $contexto
     * @return string
     */
    protected function texto_de_embudo_vigente($owner_id, MetaObjetoPublicitario $campana, array $contexto)
    {
        $conjuntos = MetaObjetoPublicitario::where('owner_id', (int) $owner_id)
            ->where('nivel', MetaObjetoPublicitario::NIVEL_CONJUNTO)
            ->where('padre_meta_id', (string) $campana->meta_id)
            ->orderBy('id')
            ->get();

        $lineas = [];

        foreach ($conjuntos as $conjunto) {

            $lineas[] = $conjunto->nombre . ' (' . $conjunto->estado_meta . ', ' . $this->pesos($this->base->a_pesos((int) $conjunto->presupuesto_diario, $contexto)) . ' por día)';
        }

        return 'Ya existe un embudo activo: «' . $campana->nombre . '» (campaña ' . $campana->meta_id . ', estado ' . $campana->estado_meta
            . ', tope de gasto ' . $this->pesos($this->base->a_pesos((int) $campana->spend_cap, $contexto)) . ')'
            . (count($lineas) ? ', con los conjuntos ' . implode('; ', $lineas) : '')
            . '. No armé otro ni toqué nada. Si querés cambiarlo, usá proponer_gasto_en_meta (presupuesto o tope) o pausalo con pausar_en_meta.';
    }

    /**
     * Crea un conjunto en pausa (con el anti-duplicado) y lo registra.
     *
     * @param  int  $owner_id
     * @param  array  $contexto
     * @param  int|null  $ai_message_id
     * @param  string  $campana_id
     * @param  array  $datos  `nombre`, `etapa`, `presupuesto` (unidades menores), `segmentacion`.
     * @return array  `['id']` o `['error']`.
     */
    protected function crear_conjunto($owner_id, array $contexto, $ai_message_id, $campana_id, array $datos)
    {
        $objeto_promocionado = ['page_id' => $contexto['pagina_id']];

        // El número de WhatsApp, sólo si se conoce en dígitos con código de país (nunca `page_whatsapp_number_id`).
        $numero = isset($contexto['extra']['whatsapp_numero']) ? preg_replace('/\D+/', '', (string) $contexto['extra']['whatsapp_numero']) : '';

        if (preg_match('/^[0-9]{10,15}$/', (string) $numero) === 1) {

            $objeto_promocionado['whatsapp_phone_number'] = $numero;
        }

        // 🔴 Idempotente: el conjunto de esa campaña con ese nombre que ya está en el registro se reutiliza.
        $registrado = $this->base->objeto_del_registro_por_nombre($owner_id, MetaObjetoPublicitario::NIVEL_CONJUNTO, $datos['nombre'], $campana_id);

        if ($registrado) {

            if ((string) $registrado->estado_meta !== 'PAUSED') {

                return ['error' => 'El conjunto «' . $registrado->nombre . '» (' . $registrado->meta_id . ') ya existe y está en estado ' . $registrado->estado_meta . ': no lo toco ni armo otro.'];
            }

            // Se devuelve lo que quedó en Meta (el presupuesto del registro), no lo que se pidió ahora.
            return ['id' => (string) $registrado->meta_id, 'presupuesto' => (int) $registrado->presupuesto_diario, 'reutilizado' => true];
        }

        $conjunto = $this->base->crear_objeto($contexto, 'adsets', [
            'name'              => $datos['nombre'],
            'campaign_id'       => $campana_id,
            'status'            => 'PAUSED',
            'daily_budget'      => $datos['presupuesto'],
            'billing_event'     => 'IMPRESSIONS',
            'optimization_goal' => 'CONVERSATIONS',
            'bid_strategy'      => 'LOWEST_COST_WITHOUT_CAP',
            'destination_type'  => 'WHATSAPP',
            'promoted_object'   => $objeto_promocionado,
            'targeting'         => $datos['segmentacion'],
        ]);

        if (isset($conjunto['error'])) {

            return $conjunto;
        }

        $this->base->registrar($owner_id, $contexto, MetaObjetoPublicitario::NIVEL_CONJUNTO, $conjunto['id'], $datos['nombre'], [
            'padre_meta_id'      => $campana_id,
            'etapa'              => $datos['etapa'],
            'estado_meta'        => 'PAUSED',
            'presupuesto_diario' => $datos['presupuesto'],
            'ai_message_id'      => $ai_message_id,
        ]);

        return $conjunto;
    }

    /**
     * La segmentación del conjunto frío: ubicación, edad, géneros, intereses y los dos públicos EXCLUIDOS (el frío es
     * para gente que todavía no interactuó).
     *
     * @param  array  $geo  `geo_locations` ya armado.
     * @param  array  $input
     * @param  array  $intereses  `[{id, name}]` vigentes.
     * @param  array  $publicos_ids
     * @return array
     */
    protected function segmentacion_fria(array $geo, array $input, array $intereses, array $publicos_ids)
    {
        $ampliado = !array_key_exists('publico_ampliado', $input) || filter_var($input['publico_ampliado'], FILTER_VALIDATE_BOOLEAN);

        $edad_min = isset($input['edad_min']) && is_numeric($input['edad_min']) ? (int) $input['edad_min'] : null;
        $edad_max = isset($input['edad_max']) && is_numeric($input['edad_max']) ? (int) $input['edad_max'] : null;

        $segmentacion = ['geo_locations' => $geo];

        if ($ampliado) {

            // Con público ampliado Meta no deja pasar de 25 en age_min y no admite age_max: la franja viaja de sugerencia.
            $segmentacion['age_min'] = is_null($edad_min) ? 18 : min($edad_min, self::EDAD_MINIMA_CON_PUBLICO_AMPLIADO);

            if (!is_null($edad_min) || !is_null($edad_max)) {

                $segmentacion['age_range'] = [is_null($edad_min) ? 18 : $edad_min, is_null($edad_max) ? 65 : $edad_max];
            }

        } else {

            if (!is_null($edad_min)) {

                $segmentacion['age_min'] = $edad_min;
            }

            if (!is_null($edad_max)) {

                $segmentacion['age_max'] = $edad_max;
            }
        }

        $generos = [];

        foreach ((isset($input['generos']) && is_array($input['generos']) ? $input['generos'] : []) as $genero) {

            if ((string) $genero === 'hombres' || (string) $genero === '1') {

                $generos[] = 1;

            } elseif ((string) $genero === 'mujeres' || (string) $genero === '2') {

                $generos[] = 2;
            }
        }

        if (count($generos) === 1) {

            $segmentacion['genders'] = $generos;
        }

        if (count($intereses)) {

            $segmentacion['flexible_spec'] = [['interests' => $intereses]];
        }

        $segmentacion['targeting_automation'] = ['advantage_audience' => $ampliado ? 1 : 0];

        if (count($publicos_ids)) {

            $excluidos = [];

            foreach ($publicos_ids as $id) {

                $excluidos[] = ['id' => (string) $id];
            }

            $segmentacion['excluded_custom_audiences'] = $excluidos;
        }

        return $segmentacion;
    }

    /**
     * La segmentación del remarketing: la misma ubicación, los dos públicos incluidos, sin intereses y sin público
     * ampliado.
     *
     * @param  array  $geo
     * @param  array  $publicos_ids
     * @return array
     */
    protected function segmentacion_de_remarketing(array $geo, array $publicos_ids)
    {
        $incluidos = [];

        foreach ($publicos_ids as $id) {

            $incluidos[] = ['id' => (string) $id];
        }

        return [
            'geo_locations'        => $geo,
            'custom_audiences'     => $incluidos,
            'targeting_automation' => ['advantage_audience' => 0],
        ];
    }

    /**
     * La ubicación del pedido como `geo_locations` de Meta (país, provincia, ciudad con radio, o la sucursal).
     *
     * @param  int  $owner_id
     * @param  array  $ubicacion  `tipo`, `key?`, `radio_km?`, `nombre?`.
     * @return array  El `geo_locations` o `['error' => texto]`.
     */
    protected function ubicacion_de_meta($owner_id, array $ubicacion)
    {
        $tipo = isset($ubicacion['tipo']) ? strtolower(trim((string) $ubicacion['tipo'])) : '';
        $key = isset($ubicacion['key']) ? trim((string) $ubicacion['key']) : '';
        $radio = isset($ubicacion['radio_km']) && is_numeric($ubicacion['radio_km']) ? (int) $ubicacion['radio_km'] : null;

        if ($tipo === 'pais') {

            return ['countries' => ['AR']];
        }

        if ($tipo === 'provincia') {

            if ($key === '') {

                return ['error' => 'Para una provincia necesito su key: buscala con buscar_ubicaciones_en_meta.'];
            }

            return ['regions' => [['key' => $key]]];
        }

        if ($tipo === 'ciudad') {

            if ($key === '') {

                return ['error' => 'Para una ciudad necesito su key: buscala con buscar_ubicaciones_en_meta.'];
            }

            $radio = is_null($radio) ? self::RADIO_POR_DEFECTO_DE_CIUDAD : $radio;

            if ($radio < self::RADIO_MINIMO_DE_CIUDAD || $radio > self::RADIO_MAXIMO_DE_CIUDAD) {

                return ['error' => 'El radio de una ciudad va de ' . self::RADIO_MINIMO_DE_CIUDAD . ' a ' . self::RADIO_MAXIMO_DE_CIUDAD . ' km (Meta no acepta otro). Elegí un radio en ese rango.'];
            }

            return ['cities' => [['key' => $key, 'radius' => $radio, 'distance_unit' => 'kilometer']]];
        }

        if ($tipo === 'sucursal') {

            $radio = is_null($radio) ? self::RADIO_POR_DEFECTO_DE_SUCURSAL : $radio;

            if ($radio < 1 || $radio > self::RADIO_MAXIMO_DE_CIUDAD) {

                return ['error' => 'El radio de la sucursal va de 1 a ' . self::RADIO_MAXIMO_DE_CIUDAD . ' km.'];
            }

            $direccion = DB::table('addresses')
                ->where('user_id', (int) $owner_id)
                ->whereNotNull('lat')
                ->whereNotNull('lng')
                ->orderBy('default_address', 'DESC')
                ->orderBy('id')
                ->first();

            if (!$direccion) {

                return ['error' => 'El comercio no tiene una sucursal con ubicación cargada (latitud y longitud): usá una ciudad o una provincia.'];
            }

            return ['custom_locations' => [[
                'latitude'      => (float) $direccion->lat,
                'longitude'     => (float) $direccion->lng,
                'radius'        => $radio,
                'distance_unit' => 'kilometer',
            ]]];
        }

        return ['error' => 'Decime dónde anunciar (ubicacion.tipo): pais, provincia, ciudad o sucursal.'];
    }

    /**
     * Valida los intereses contra Meta (`search?type=adinterestvalid`): los que ya no vigentes se descartan.
     *
     * @param  array  $contexto
     * @param  array  $pedidos  `[{id, nombre}]`.
     * @return array  `['validos' => [{id, name}], 'descartados' => [nombre]]` o `['error']`.
     */
    protected function intereses_vigentes(array $contexto, array $pedidos)
    {
        $lista = [];

        foreach ($pedidos as $interes) {

            if (is_array($interes) && !empty($interes['id'])) {

                $lista[(string) $interes['id']] = isset($interes['nombre']) ? (string) $interes['nombre'] : (isset($interes['name']) ? (string) $interes['name'] : (string) $interes['id']);
            }
        }

        if (!count($lista)) {

            return ['validos' => [], 'descartados' => []];
        }

        try {

            $respuesta = $contexto['cliente']->get('search', [
                'type'              => 'adinterestvalid',
                'interest_fbid_list' => json_encode(array_map('strval', array_keys($lista))),
            ]);

        } catch (MetaGraphException $e) {

            return ['error' => $this->base->falla($contexto, $e)];
        }

        $vigentes = [];

        foreach ((isset($respuesta['data']) && is_array($respuesta['data']) ? $respuesta['data'] : []) as $fila) {

            if (is_array($fila) && isset($fila['id']) && !empty($fila['valid'])) {

                $vigentes[(string) $fila['id']] = true;
            }
        }

        $validos = [];
        $descartados = [];

        foreach ($lista as $id => $nombre) {

            if (isset($vigentes[(string) $id])) {

                $validos[] = ['id' => (string) $id, 'name' => $nombre];

            } else {

                $descartados[] = $nombre;
            }
        }

        return ['validos' => $validos, 'descartados' => $descartados];
    }

    /**
     * Un importe en pesos para el texto («$ 120.000»).
     *
     * @param  float|int|null  $pesos
     * @return string
     */
    protected function pesos($pesos)
    {
        return '$ ' . number_format((float) $pesos, 0, ',', '.');
    }
}
