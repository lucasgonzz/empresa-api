<?php

namespace App\Services\Meta;

use App\Models\MetaObjetoPublicitario;
use Illuminate\Support\Facades\DB;

/**
 * La receta del embudo del agente de anuncios (misión meta-campanas-agente, 14/12/2026).
 *
 * SIN TIENDA (etapa E1): una campaña de Interacción con destino WhatsApp, dos públicos (interacción y video) y dos
 * conjuntos, uno frío (80 % del presupuesto) y otro de remarketing (20 %).
 *
 * CON TIENDA (etapa E2): si el comercio tiene tienda online y el píxel de Meta cargado y prendido (ver
 * `MetaPublicosService::pixel_de_la_tienda()`), una campaña de Ventas (`OUTCOME_SALES`, destino el sitio, optimización
 * por conversiones del píxel), siete públicos (interacción, video, visitas, carrito y compras a 14, 30 y 180 días) y
 * tres conjuntos 70 / 20 / 10: 1 Frío (optimiza AddToCart), 2 Remarketing y 3 Carrito (optimizan Purchase), con las
 * exclusiones de la especificación. Un público de menos de 1.000 personas (o un píxel que nunca disparó, para el
 * carrito) saca su conjunto y el presupuesto se reparte entre los que quedan.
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

    /** Parte del presupuesto diario que va al conjunto de carrito abandonado (sólo con tienda). */
    const PARTE_DE_CARRITO = 0.1;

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

    /** Días de los públicos de carrito y de compras del conjunto 3 (carrito 14 d, compras 14 d). */
    const DIAS_DE_CARRITO = 14;

    /** Días de las compras que excluye el frío (180 d). */
    const DIAS_DE_COMPRAS_LARGO = 180;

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

        // Con tienda y píxel prendido la receta es la de Ventas (E2); si no, la de mensajes a WhatsApp (E1).
        $pixel = MetaPublicosService::pixel_de_la_tienda($owner_id);
        $con_tienda = !is_null($pixel);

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
        $carrito_menores = $con_tienda ? (int) round($diario_menores * self::PARTE_DE_CARRITO) : 0;
        $frio_menores = $diario_menores - $remarketing_menores - $carrito_menores;

        if (!empty($cuenta['min_campaign_group_spend_cap']) && $tope_menores < (int) $cuenta['min_campaign_group_spend_cap']) {

            return ['error' => 'El tope total es menor al mínimo que acepta esta cuenta publicitaria: ' . $this->pesos($this->base->a_pesos($cuenta['min_campaign_group_spend_cap'], $contexto)) . '. Subí el tope (o preguntale al dueño si quiere gastar al menos eso).'];
        }

        if (!empty($cuenta['min_daily_budget'])) {

            $minimo = (int) $cuenta['min_daily_budget'];

            // Con tienda el conjunto más chico es el de carrito (10 %): si ése llega al mínimo, los otros también.
            $mas_chico = $con_tienda ? min($frio_menores, $remarketing_menores, $carrito_menores) : min($frio_menores, $remarketing_menores);

            if ($mas_chico < $minimo) {

                return ['error' => 'Con ' . $this->pesos($diario) . ' por día el reparto (' . ($con_tienda ? '70 % frío, 20 % remarketing, 10 % carrito' : '80 % frío, 20 % remarketing') . ') deja un conjunto en ' . $this->pesos($this->base->a_pesos($mas_chico, $contexto)) . ', y esta cuenta pide al menos ' . $this->pesos($this->base->a_pesos($minimo, $contexto)) . ' por día en cada conjunto. Subí el presupuesto diario total.'];
            }
        }

        // 3. Los intereses que Meta todavía acepta.
        $intereses = $this->intereses_vigentes($contexto, isset($input['intereses']) && is_array($input['intereses']) ? $input['intereses'] : []);

        if (isset($intereses['error'])) {

            return $intereses;
        }

        // 3 bis. Con tienda: ¿el píxel ya recibió algún evento alguna vez? (sólo lectura). Uno mudo no alimenta el conjunto 3.
        $pixel_disparo = false;
        $aviso_del_pixel = '';

        if ($con_tienda) {

            $lectura_del_pixel = $this->publicos->leer_pixel($contexto, $pixel);

            $pixel_disparo = $lectura_del_pixel['disparo'];

            if (!$pixel_disparo) {

                $aviso_del_pixel = isset($lectura_del_pixel['error'])
                    ? 'No pude leer tu píxel en Meta (' . $lectura_del_pixel['error'] . ').'
                    : 'Tu píxel todavía no registró ningún evento en Meta: revisá en el Administrador de eventos que la tienda lo esté mandando.';
            }
        }

        // 4. Los públicos (los que ya existen en el registro se reutilizan). Con tienda se suman los del sitio.
        $avisos = [];
        $publicos_ids = [];
        $ids_por_clave = [];

        $planes_de_publicos = [
            'interaccion' => ['interaccion', self::DIAS_DE_RETENCION],
            'video'       => ['video', self::DIAS_DE_RETENCION],
        ];

        if ($con_tienda) {

            $planes_de_publicos['visitas'] = ['visitas', self::DIAS_DE_RETENCION];
            $planes_de_publicos['carrito'] = ['carrito', self::DIAS_DE_CARRITO];
            $planes_de_publicos['compras_14'] = ['compras', self::DIAS_DE_CARRITO];
            $planes_de_publicos['compras_30'] = ['compras', self::DIAS_DE_RETENCION];
            $planes_de_publicos['compras_180'] = ['compras', self::DIAS_DE_COMPRAS_LARGO];
        }

        foreach ($planes_de_publicos as $clave => $plan) {

            $publico = $this->publicos->crear_publico($owner_id, ['tipo' => $plan[0], 'dias' => $plan[1]], $ai_message_id, true);

            if (isset($publico['error'])) {

                $avisos[] = 'No pude armar el público de ' . $plan[0] . ': ' . $publico['error'];

                continue;
            }

            $publicos_ids[] = $publico['publico_id'];
            $ids_por_clave[$clave] = $publico['publico_id'];
        }

        // 5. Los tamaños: el remarketing y el carrito sólo valen con sus públicos grandes.
        $tamanos = $this->publicos->tamanos_por_id($contexto);

        $es_grande = function ($clave) use ($ids_por_clave, $tamanos) {

            if (!isset($ids_por_clave[$clave])) {

                return false;
            }

            $publico_id = $ids_por_clave[$clave];

            return is_array($tamanos) && isset($tamanos[$publico_id]) && (int) $tamanos[$publico_id] >= self::MINIMO_PARA_REMARKETING;
        };

        if ($con_tienda) {

            // El remarketing incluye interacción, video y visitas, y excluye carrito y compras 30 d: tienen que existir los cinco.
            $con_remarketing = $es_grande('interaccion') && $es_grande('video') && $es_grande('visitas')
                && isset($ids_por_clave['carrito']) && isset($ids_por_clave['compras_30']);

            // El carrito incluye carrito 14 d y excluye compras 14 d; además el píxel tiene que haber disparado alguna vez.
            $con_carrito = $pixel_disparo && $es_grande('carrito') && isset($ids_por_clave['compras_14']);

        } else {

            $con_remarketing = count($publicos_ids) === 2 && $es_grande('interaccion') && $es_grande('video');
            $con_carrito = false;
        }

        $reparto = $this->repartir_presupuesto($diario_menores, $con_remarketing, $con_carrito);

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
        $para_la_huella['_frio'] = $reparto['frio'];
        $para_la_huella['_remarketing'] = $reparto['remarketing'];

        if ($con_tienda) {

            // Con tienda la receta es otra (Ventas, píxel y un tercer conjunto): entra en la huella para no retomar una de mensajes.
            $para_la_huella['_carrito'] = $reparto['carrito'];
            $para_la_huella['_pixel'] = $pixel;
        }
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
            'objective'                       => $con_tienda ? 'OUTCOME_SALES' : 'OUTCOME_ENGAGEMENT',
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

        // Lo que excluye el frío: los públicos de la receta y, si el dueño la subió, la lista de clientes del sistema.
        $excluidos_del_frio = $publicos_ids;

        if ($con_tienda) {

            $excluidos_del_frio = $this->ids_de($ids_por_clave, ['interaccion', 'video', 'visitas', 'carrito', 'compras_180']);

            $clientes_id = $this->publico_de_clientes($owner_id, $comercio);

            if ($clientes_id !== '') {

                $excluidos_del_frio[] = $clientes_id;
            }
        }

        $frio = $this->crear_conjunto($owner_id, $contexto, $ai_message_id, $campana_id, [
            'nombre'       => $nombre_de_campana . ' | 1 Frío',
            'etapa'        => 'frio',
            'presupuesto'  => $reparto['frio'],
            'segmentacion' => $this->segmentacion_fria($geo, $input, $intereses['validos'], $excluidos_del_frio),
            'pixel'        => $con_tienda ? $pixel : null,
            'evento'       => 'ADD_TO_CART',
        ]);

        if (isset($frio['error'])) {

            return ['error' => $frio['error'] . ' Ya quedó creada la campaña ' . $campana_id . ' (en pausa).', 'campana_id' => $campana_id];
        }

        $creados[] = ['id' => $frio['id'], 'nombre' => $nombre_de_campana . ' | 1 Frío', 'presupuesto_diario' => $this->base->a_pesos(isset($frio['presupuesto']) ? $frio['presupuesto'] : $reparto['frio'], $contexto)];

        if ($con_remarketing) {

            $incluidos_del_remarketing = $con_tienda ? $this->ids_de($ids_por_clave, ['interaccion', 'video', 'visitas']) : $publicos_ids;
            $excluidos_del_remarketing = $con_tienda ? $this->ids_de($ids_por_clave, ['carrito', 'compras_30']) : [];

            $remarketing = $this->crear_conjunto($owner_id, $contexto, $ai_message_id, $campana_id, [
                'nombre'       => $nombre_de_campana . ' | 2 Remarketing',
                'etapa'        => 'remarketing',
                'presupuesto'  => $reparto['remarketing'],
                'segmentacion' => $this->segmentacion_de_remarketing($geo, $incluidos_del_remarketing, $excluidos_del_remarketing),
                'pixel'        => $con_tienda ? $pixel : null,
                'evento'       => 'PURCHASE',
            ]);

            if (isset($remarketing['error'])) {

                return ['error' => $remarketing['error'] . ' Ya quedaron creados la campaña ' . $campana_id . ' y el conjunto ' . $frio['id'] . ' (en pausa).', 'campana_id' => $campana_id];
            }

            $creados[] = ['id' => $remarketing['id'], 'nombre' => $nombre_de_campana . ' | 2 Remarketing', 'presupuesto_diario' => $this->base->a_pesos(isset($remarketing['presupuesto']) ? $remarketing['presupuesto'] : $reparto['remarketing'], $contexto)];

        } elseif ($con_tienda) {

            $avisos[] = 'No creé el conjunto 2 Remarketing: todavía hay un público con menos de 1.000 personas (interacción, video o visitas de la tienda). Su presupuesto quedó en los otros conjuntos; cuando los públicos crezcan se puede armar.';

        } else {

            $avisos[] = 'No creé el conjunto 2 Remarketing: todavía hay un público con menos de 1.000 personas (o no existe). Todo el presupuesto diario quedó en el conjunto 1 Frío; cuando los públicos crezcan se puede armar el remarketing.';
        }

        if ($con_carrito) {

            $carrito = $this->crear_conjunto($owner_id, $contexto, $ai_message_id, $campana_id, [
                'nombre'       => $nombre_de_campana . ' | 3 Carrito',
                'etapa'        => 'carrito',
                'presupuesto'  => $reparto['carrito'],
                'segmentacion' => $this->segmentacion_de_remarketing($geo, $this->ids_de($ids_por_clave, ['carrito']), $this->ids_de($ids_por_clave, ['compras_14'])),
                'pixel'        => $pixel,
                'evento'       => 'PURCHASE',
            ]);

            if (isset($carrito['error'])) {

                $ya_creados = [$campana_id, $frio['id']];

                foreach ($creados as $creado) {

                    $ya_creados[] = $creado['id'];
                }

                return ['error' => $carrito['error'] . ' Ya quedaron creados ' . implode(', ', array_unique($ya_creados)) . ' (en pausa).', 'campana_id' => $campana_id];
            }

            $creados[] = ['id' => $carrito['id'], 'nombre' => $nombre_de_campana . ' | 3 Carrito', 'presupuesto_diario' => $this->base->a_pesos(isset($carrito['presupuesto']) ? $carrito['presupuesto'] : $reparto['carrito'], $contexto)];

        } elseif ($con_tienda) {

            $avisos[] = $aviso_del_pixel !== ''
                ? 'No creé el conjunto 3 Carrito: ' . $aviso_del_pixel
                : 'No creé el conjunto 3 Carrito: el público de carrito todavía tiene menos de 1.000 personas (o no existe). Su presupuesto quedó en los otros conjuntos.';
        }

        if ($con_tienda && (!$con_remarketing || !$con_carrito) && ($con_remarketing || $con_carrito)) {

            $avisos[] = 'Si preferís, cuando los públicos crezcan se pueden unir el remarketing y el carrito en un solo conjunto.';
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
     * @param  array  $datos  `nombre`, `etapa`, `presupuesto` (unidades menores), `segmentacion` y, con tienda, `pixel` y `evento`
     *                        (el `custom_event_type` que optimiza: ADD_TO_CART o PURCHASE).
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

        $destino = 'WHATSAPP';
        $optimizacion = 'CONVERSATIONS';

        // Con tienda el conjunto lleva al sitio y optimiza la conversión del píxel (AddToCart o Purchase).
        if (!empty($datos['pixel'])) {

            $destino = 'WEBSITE';
            $optimizacion = 'OFFSITE_CONVERSIONS';
            $objeto_promocionado = ['pixel_id' => (string) $datos['pixel'], 'custom_event_type' => (string) $datos['evento']];
        }

        $conjunto = $this->base->crear_objeto($contexto, 'adsets', [
            'name'              => $datos['nombre'],
            'campaign_id'       => $campana_id,
            'status'            => 'PAUSED',
            'daily_budget'      => $datos['presupuesto'],
            'billing_event'     => 'IMPRESSIONS',
            'optimization_goal' => $optimizacion,
            'bid_strategy'      => 'LOWEST_COST_WITHOUT_CAP',
            'destination_type'  => $destino,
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
     * @param  array  $publicos_ids  Los públicos que excluye.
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
     * La segmentación de un conjunto de remarketing (el 2 y, con tienda, el 3 Carrito): la misma ubicación, los públicos
     * incluidos, los excluidos (si hay), sin intereses y sin público ampliado.
     *
     * @param  array  $geo
     * @param  array  $publicos_ids  Los públicos que incluye.
     * @param  array  $excluidos_ids  Los públicos que excluye (vacío = ninguno, como en E1).
     * @return array
     */
    protected function segmentacion_de_remarketing(array $geo, array $publicos_ids, array $excluidos_ids = [])
    {
        $incluidos = [];

        foreach ($publicos_ids as $id) {

            $incluidos[] = ['id' => (string) $id];
        }

        $segmentacion = [
            'geo_locations'        => $geo,
            'custom_audiences'     => $incluidos,
            'targeting_automation' => ['advantage_audience' => 0],
        ];

        if (count($excluidos_ids)) {

            $excluidos = [];

            foreach ($excluidos_ids as $id) {

                $excluidos[] = ['id' => (string) $id];
            }

            $segmentacion['excluded_custom_audiences'] = $excluidos;
        }

        return $segmentacion;
    }

    /**
     * Reparte el presupuesto diario entre los conjuntos que van a existir: 70 / 20 / 10 con los tres; 80 / 20 sin carrito;
     * 90 / 10 sin remarketing; todo al frío si es el único. El resto del redondeo queda en el frío.
     *
     * @param  int  $diario_menores  Presupuesto diario total en unidades menores.
     * @param  bool  $con_remarketing
     * @param  bool  $con_carrito
     * @return array{frio: int, remarketing: int, carrito: int}
     */
    protected function repartir_presupuesto($diario_menores, $con_remarketing, $con_carrito)
    {
        $remarketing = $con_remarketing ? (int) round($diario_menores * self::PARTE_DE_REMARKETING) : 0;
        $carrito = $con_carrito ? (int) round($diario_menores * self::PARTE_DE_CARRITO) : 0;

        return ['frio' => $diario_menores - $remarketing - $carrito, 'remarketing' => $remarketing, 'carrito' => $carrito];
    }

    /**
     * Los ids de los públicos de las claves pedidas, en ese orden, salteando los que no se pudieron crear.
     *
     * @param  array<string,string>  $ids_por_clave
     * @param  array<int,string>  $claves
     * @return array<int,string>
     */
    protected function ids_de(array $ids_por_clave, array $claves)
    {
        $ids = [];

        foreach ($claves as $clave) {

            if (isset($ids_por_clave[$clave])) {

                $ids[] = (string) $ids_por_clave[$clave];
            }
        }

        return $ids;
    }

    /**
     * El id del público «Clientes del sistema» si el dueño ya lo subió (está en el registro), o '' si no.
     *
     * @param  int  $owner_id
     * @param  string  $comercio  Nombre del comercio (el público se llama «<comercio> | Clientes del sistema»).
     * @return string
     */
    protected function publico_de_clientes($owner_id, $comercio)
    {
        $fila = MetaObjetoPublicitario::where('owner_id', (int) $owner_id)
            ->where('nivel', MetaObjetoPublicitario::NIVEL_PUBLICO)
            ->where('nombre', $comercio . ' | Clientes del sistema')
            ->orderBy('id', 'DESC')
            ->first();

        return $fila ? (string) $fila->meta_id : '';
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
