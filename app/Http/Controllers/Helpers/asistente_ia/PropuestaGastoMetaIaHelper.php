<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\MetaObjetoPublicitario;
use App\Services\Meta\AutorizacionDeGastoMeta;
use App\Services\Meta\MetaAnunciosService;
use App\Services\Meta\MetaGraphException;
use App\Services\Meta\MetaOperacionNoPermitidaException;
use Carbon\Carbon;

/**
 * La tarjeta de GASTO en Meta (misión meta-campanas-agente, 14/12/2026, etapa E1): la ÚNICA puerta del asistente a
 * ACTIVAR anuncios, subir un presupuesto diario o subir el tope de gasto de una campaña.
 *
 * 🔴 Reglas:
 *  - Al proponer sólo se mira el registro LOCAL (`meta_objetos_publicitarios`): no se lee ni se escribe nada en Meta.
 *    Todos los ids tienen que ser del dueño: uno ajeno rechaza la lista entera y no deja tarjeta.
 *  - NUNCA se auto-confirma (tampoco en modo directo), por MCP no se confirma, y por WhatsApp sólo con un sí explícito
 *    del dueño que tenía el bloque a la vista (ver ConfirmacionPorTextoIaHelper::rechazo()).
 *  - Al confirmar, la tarjeta reservada `en_curso` fabrica la `AutorizacionDeGastoMeta` (lista cerrada de
 *    `{objeto_id, campo, valor}`) con la que se escribe. Antes de escribir se RELEE cada objeto en Meta: si el
 *    presupuesto, el tope o el estado ya no son los que decía la tarjeta, 422 «Cambió…» y no se escribe nada.
 *  - Un objeto que ya está en el valor pedido no se reescribe. Un fallo de uno no frena a los demás ni se reintenta
 *    solo: el resultado dice «parcial».
 *
 * Los importes entran y salen en PESOS; hacia Graph viajan en unidades menores de la moneda de la cuenta.
 *
 * PHP 7.4: sin match, sin propiedades tipadas, sin str_contains, sin nullsafe, sin argumentos nombrados.
 */
class PropuestaGastoMetaIaHelper
{
    const TITULO_ACTIVAR = 'Activar anuncios en Meta';

    const TITULO_PRESUPUESTO = 'Cambiar el presupuesto diario en Meta';

    const TITULO_TOPE = 'Cambiar el tope de gasto en Meta';

    /** La instrucción que acompaña al bloque en la respuesta de la herramienta (la usan las dos tarjetas de Meta). */
    const NOTA_DEL_BLOQUE = 'Pegá el bloque en tu mensaje al dueño, tal cual y completo, y pedile el sí: por WhatsApp sólo se confirma si él lo vio.';

    const AVISO = 'Desde que confirmes, Meta empieza a cobrar a la tarjeta de tu cuenta publicitaria hasta el tope.';

    const SIN_FECHA_DE_FIN = 'Sin fecha de fin: corre hasta llegar al tope';

    /** Campos que se relee de cada objeto antes de escribir. */
    const CAMPOS_A_RELEER = 'status,daily_budget,spend_cap,end_time';

    /**
     * Herramienta proponer_gasto_en_meta.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input  operacion, objeto_ids, presupuesto_diario, tope_total, fecha_fin, reemplaza_a
     * @return array  La respuesta de la herramienta.
     */
    public static function proponer(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input)
    {
        $operacion = isset($input['operacion']) ? strtolower(trim((string) $input['operacion'])) : '';

        if (!in_array($operacion, ['activar', 'presupuesto', 'tope'], true)) {

            return RespuestaDeCargaIa::error('La operación tiene que ser activar, presupuesto o tope.');
        }

        $ids = [];

        foreach ((isset($input['objeto_ids']) && is_array($input['objeto_ids']) ? $input['objeto_ids'] : []) as $id) {

            $id = trim((string) $id);

            if (preg_match('/^[0-9]+$/', $id) !== 1) {

                return RespuestaDeCargaIa::error('Los ids de objeto (objeto_ids) son números de Meta: el de la campaña, los conjuntos y los anuncios que armó el asistente.');
            }

            $ids[$id] = $id;
        }

        if (!count($ids)) {

            return RespuestaDeCargaIa::error('Decime qué objetos (objeto_ids): los ids de la campaña, los conjuntos y los anuncios.');
        }

        $base = new MetaAnunciosService();

        $meta = $base->contexto($contexto->owner_id);

        if (isset($meta['error'])) {

            return RespuestaDeCargaIa::error($meta['error']);
        }

        // Sólo lo del registro del dueño: lo ajeno rechaza todo.
        $objetos = [];

        foreach ($ids as $id) {

            $fila = $base->objeto_del_registro($contexto->owner_id, $id);

            if (!$fila || !in_array($fila->nivel, [MetaObjetoPublicitario::NIVEL_CAMPANA, MetaObjetoPublicitario::NIVEL_CONJUNTO, MetaObjetoPublicitario::NIVEL_ANUNCIO], true)) {

                return RespuestaDeCargaIa::error('El objeto ' . $id . ' no lo armó el asistente de este negocio: sólo activo y cambio plata de lo que armé yo. Mirá los ids con consultar_campanas_en_meta.');
            }

            $objetos[] = $fila;
        }

        // Se lee cada objeto de Meta para anotar su fecha de fin en la foto.
        $fines = [];

        $falla = self::sincronizar_con_meta($objetos, $meta, $base, $fines);

        if (!is_null($falla)) {

            return RespuestaDeCargaIa::error($falla . ' No armé la tarjeta.');
        }

        // Los conjuntos de esas campañas que ya están ACTIVE en Meta (aunque no vengan en objeto_ids) también gastan.
        $hermanos = [];

        $falla = self::hermanos_activos($contexto->owner_id, $objetos, $meta, $base, $hermanos);

        if (!is_null($falla)) {

            return RespuestaDeCargaIa::error($falla . ' No armé la tarjeta.');
        }

        $pedido = self::armar_operaciones($operacion, $objetos, $input, $base, $meta);

        if (isset($pedido['error'])) {

            return RespuestaDeCargaIa::error($pedido['error']);
        }

        $presentacion = self::presentacion($operacion, $objetos, $pedido, $base, $meta, $hermanos);

        $datos = [
            'operacion'   => $operacion,
            'objetos'     => self::instantanea($objetos, $fines),
            'operaciones' => $pedido['operaciones'],
            'fecha_fin'   => $pedido['fecha_fin'],
            'bloque'      => self::bloque($presentacion),
        ];

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_GASTO_META,
            'gasto_meta:' . md5(json_encode($pedido['operaciones'])),
            $datos,
            $presentacion,
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        return AccionesIaHelper::respuesta_de_propuesta(
            $creada,
            $presentacion['titulo'] . ' (' . count($objetos) . ' objeto' . (count($objetos) === 1 ? '' : 's') . ').',
            ['operacion' => $operacion, 'bloque' => $datos['bloque'], 'nota_del_bloque' => self::NOTA_DEL_BLOQUE]
        );
    }

    /**
     * Lee de Meta el estado, el presupuesto diario, el tope y el fin de cada objeto y deja el registro local igual.
     *
     * @param  array  $objetos  Filas del registro (se actualizan en el lugar).
     * @param  array  $meta  Contexto de la cuenta.
     * @param  MetaAnunciosService  $base
     * @param  array  $fines  Se llena con `[meta_id => end_time|null]`.
     * @return string|null  El motivo si Meta no contestó, o null.
     */
    protected static function sincronizar_con_meta(array $objetos, array $meta, MetaAnunciosService $base, array &$fines)
    {
        foreach ($objetos as $objeto) {

            try {

                $actual = $meta['cliente']->get((string) $objeto->meta_id, ['fields' => self::CAMPOS_A_RELEER]);

            } catch (MetaGraphException $e) {

                return $base->falla($meta, $e);
            }

            // Sólo se anota el fin (para que «Cambió» también lo compare). El resto de la foto sigue saliendo del registro:
            // los tests de aceptación CA8 fijan que un presupuesto o tope distinto en Meta al proponer da 422 al confirmar.
            $fines[(string) $objeto->meta_id] = self::fin_de($actual);
        }

        return null;
    }

    /**
     * Deja en el registro local lo que se acaba de leer de Meta (estado, presupuesto, tope y fin). No escribe en Meta.
     *
     * @param  int  $owner_id
     * @param  array  $actuales  `[meta_id => respuesta de Graph]`.
     * @return void
     */
    protected static function sincronizar_registro_con_lo_leido($owner_id, array $actuales)
    {
        foreach ($actuales as $meta_id => $actual) {

            $fila = MetaObjetoPublicitario::where('owner_id', (int) $owner_id)->where('meta_id', (string) $meta_id)->first();

            if (!$fila) {
                continue;
            }

            $cambios = self::cambios_del_registro($actual);

            $datos = is_array($fila->datos) ? $fila->datos : [];
            $datos['end_time'] = self::fin_de($actual);
            $cambios['datos'] = $datos;

            $fila->update($cambios);
        }
    }

    /**
     * Lo que Meta dijo de un objeto, como columnas del registro.
     *
     * @param  array  $actual  La respuesta de Graph.
     * @return array
     */
    protected static function cambios_del_registro(array $actual)
    {
        $cambios = [];

        if (isset($actual['status'])) {

            $cambios['estado_meta'] = (string) $actual['status'];
        }

        if (isset($actual['daily_budget'])) {

            $cambios['presupuesto_diario'] = (int) $actual['daily_budget'];
        }

        if (isset($actual['spend_cap'])) {

            $cambios['spend_cap'] = (int) $actual['spend_cap'];
        }

        return $cambios;
    }

    /**
     * El `end_time` de una respuesta de Graph (o null si no tiene).
     *
     * @param  array  $actual
     * @return string|null
     */
    protected static function fin_de(array $actual)
    {
        return isset($actual['end_time']) && trim((string) $actual['end_time']) !== '' ? (string) $actual['end_time'] : null;
    }

    /**
     * Los conjuntos de las campañas involucradas que NO vienen en la lista y que en Meta ya están ACTIVE (gastan igual).
     *
     * @param  int  $owner_id
     * @param  array  $objetos
     * @param  array  $meta
     * @param  MetaAnunciosService  $base
     * @param  array  $hermanos  Se llena con las filas del registro (ya sincronizadas) de esos conjuntos.
     * @return string|null  El motivo si Meta no contestó, o null.
     */
    protected static function hermanos_activos($owner_id, array $objetos, array $meta, MetaAnunciosService $base, array &$hermanos)
    {
        $en_la_lista = [];

        foreach ($objetos as $objeto) {

            $en_la_lista[(string) $objeto->meta_id] = true;
        }

        $campanas = self::campanas_de($objetos, $base);

        if (!count($campanas)) {

            return null;
        }

        $candidatos = MetaObjetoPublicitario::where('owner_id', (int) $owner_id)
            ->where('nivel', MetaObjetoPublicitario::NIVEL_CONJUNTO)
            ->whereIn('padre_meta_id', array_keys($campanas))
            ->orderBy('id')
            ->get();

        foreach ($candidatos as $candidato) {

            if (isset($en_la_lista[(string) $candidato->meta_id])) {
                continue;
            }

            try {

                $actual = $meta['cliente']->get((string) $candidato->meta_id, ['fields' => self::CAMPOS_A_RELEER]);

            } catch (MetaGraphException $e) {

                return $base->falla($meta, $e);
            }

            $candidato->update(self::cambios_del_registro($actual));

            if (isset($actual['status']) && (string) $actual['status'] === 'ACTIVE') {

                $hermanos[] = $candidato;
            }
        }

        return null;
    }

    /**
     * Las campañas de una lista de objetos (la propia, o la del conjunto o el anuncio), por id de Meta.
     *
     * @param  array  $objetos
     * @param  MetaAnunciosService  $base
     * @return array<string, MetaObjetoPublicitario>
     */
    protected static function campanas_de(array $objetos, MetaAnunciosService $base)
    {
        $campanas = [];

        foreach ($objetos as $objeto) {

            if ($objeto->nivel === MetaObjetoPublicitario::NIVEL_CAMPANA) {

                $campanas[(string) $objeto->meta_id] = $objeto;

                continue;
            }

            $actual = $objeto;

            // Del anuncio al conjunto y de ahí a la campaña (máximo dos saltos).
            for ($salto = 0; $salto < 2 && $actual && $actual->nivel !== MetaObjetoPublicitario::NIVEL_CAMPANA; $salto++) {

                $actual = empty($actual->padre_meta_id) ? null : $base->objeto_del_registro($objeto->owner_id, $actual->padre_meta_id);
            }

            if ($actual && $actual->nivel === MetaObjetoPublicitario::NIVEL_CAMPANA) {

                $campanas[(string) $actual->meta_id] = $actual;
            }
        }

        return $campanas;
    }

    /**
     * Arma la lista cerrada de operaciones (`{objeto_id, campo, valor}`) de lo que se pide y valida los importes.
     *
     * @param  string  $operacion
     * @param  array  $objetos  Filas del registro.
     * @param  array  $input
     * @param  MetaAnunciosService  $base
     * @param  array  $meta  Contexto de la cuenta.
     * @return array  `['operaciones', 'fecha_fin', 'nuevo_valor']` o `['error' => texto]`.
     */
    protected static function armar_operaciones($operacion, array $objetos, array $input, MetaAnunciosService $base, array $meta)
    {
        $operaciones = [];
        $fecha_fin = null;
        $nuevo_valor = null;

        if ($operacion === 'activar') {

            // La fecha de fin que dijo el dueño, o la que quedó anotada al armar la campaña.
            $texto_de_fecha = isset($input['fecha_fin']) ? trim((string) $input['fecha_fin']) : '';

            if ($texto_de_fecha === '') {

                foreach ($objetos as $objeto) {

                    $datos_del_objeto = is_array($objeto->datos) ? $objeto->datos : [];

                    if ($objeto->nivel === MetaObjetoPublicitario::NIVEL_CAMPANA && !empty($datos_del_objeto['fecha_fin'])) {

                        $texto_de_fecha = (string) $datos_del_objeto['fecha_fin'];
                    }
                }
            }

            if ($texto_de_fecha !== '') {

                try {

                    $fecha = Carbon::createFromFormat('!Y-m-d', $texto_de_fecha);

                } catch (\Throwable $e) {

                    $fecha = false;
                }

                if (!$fecha || $fecha->format('Y-m-d') !== $texto_de_fecha) {

                    return ['error' => 'La fecha de fin tiene que venir como AAAA-MM-DD (por ejemplo 2026-12-31).'];
                }

                if ($fecha->lt(Carbon::today())) {

                    return ['error' => 'La fecha de fin ya pasó: elegí una fecha de hoy en adelante.'];
                }

                $fecha_fin = $fecha->format('Y-m-d');
            }

            foreach ($objetos as $objeto) {

                $operaciones[] = ['objeto_id' => (string) $objeto->meta_id, 'campo' => 'status', 'valor' => 'ACTIVE'];

                if (!is_null($fecha_fin) && $objeto->nivel === MetaObjetoPublicitario::NIVEL_CONJUNTO) {

                    $operaciones[] = ['objeto_id' => (string) $objeto->meta_id, 'campo' => 'end_time', 'valor' => $fecha_fin . 'T23:59:59-0300'];
                }
            }

            return ['operaciones' => $operaciones, 'fecha_fin' => $fecha_fin, 'nuevo_valor' => null];
        }

        if ($operacion === 'presupuesto') {

            $pesos = isset($input['presupuesto_diario']) && is_numeric($input['presupuesto_diario']) ? (float) $input['presupuesto_diario'] : 0.0;

            if ($pesos <= 0) {

                return ['error' => 'Falta el presupuesto diario nuevo (presupuesto_diario, en pesos, mayor a cero).'];
            }

            $nuevo_valor = $base->a_menores($pesos, $meta);

            foreach ($objetos as $objeto) {

                if ($objeto->nivel !== MetaObjetoPublicitario::NIVEL_CONJUNTO) {

                    return ['error' => 'El presupuesto diario se cambia en los conjuntos: ' . $objeto->meta_id . ' no es un conjunto.'];
                }

                $operaciones[] = ['objeto_id' => (string) $objeto->meta_id, 'campo' => 'daily_budget', 'valor' => $nuevo_valor];
            }

            return ['operaciones' => $operaciones, 'fecha_fin' => null, 'nuevo_valor' => $nuevo_valor];
        }

        $pesos = isset($input['tope_total']) && is_numeric($input['tope_total']) ? (float) $input['tope_total'] : 0.0;

        if ($pesos <= 0) {

            return ['error' => 'Falta el tope total nuevo (tope_total, en pesos, mayor a cero).'];
        }

        $nuevo_valor = $base->a_menores($pesos, $meta);

        foreach ($objetos as $objeto) {

            if ($objeto->nivel !== MetaObjetoPublicitario::NIVEL_CAMPANA) {

                return ['error' => 'El tope de gasto se cambia en la campaña: ' . $objeto->meta_id . ' no es una campaña.'];
            }

            $operaciones[] = ['objeto_id' => (string) $objeto->meta_id, 'campo' => 'spend_cap', 'valor' => $nuevo_valor];
        }

        return ['operaciones' => $operaciones, 'fecha_fin' => null, 'nuevo_valor' => $nuevo_valor];
    }

    /**
     * La foto de lo que el dueño está viendo (en unidades menores), para comparar al confirmar.
     *
     * @param  array  $objetos  Filas del registro (ya sincronizadas con Meta).
     * @param  array  $fines  `[meta_id => end_time|null]` que Meta devolvió.
     * @return array
     */
    protected static function instantanea(array $objetos, array $fines = [])
    {
        $foto = [];

        foreach ($objetos as $objeto) {

            $foto[] = [
                'id'                 => (string) $objeto->meta_id,
                'nivel'              => (string) $objeto->nivel,
                'nombre'             => (string) $objeto->nombre,
                'estado'             => (string) $objeto->estado_meta,
                'presupuesto_diario' => is_null($objeto->presupuesto_diario) ? null : (int) $objeto->presupuesto_diario,
                'spend_cap'          => is_null($objeto->spend_cap) ? null : (int) $objeto->spend_cap,
                'fin'                => isset($fines[(string) $objeto->meta_id]) ? $fines[(string) $objeto->meta_id] : null,
            ];
        }

        return $foto;
    }

    /**
     * La presentación de la tarjeta (título, renglones y aviso).
     *
     * @param  string  $operacion
     * @param  array  $objetos
     * @param  array  $pedido  Lo que devolvió armar_operaciones().
     * @param  MetaAnunciosService  $base
     * @param  array  $meta
     * @param  array  $hermanos  Conjuntos ya ACTIVE en Meta que no vienen en la lista (gastan igual).
     * @return array
     */
    protected static function presentacion($operacion, array $objetos, array $pedido, MetaAnunciosService $base, array $meta, array $hermanos = [])
    {
        $campanas = [];
        $conjuntos = [];
        $anuncios = 0;
        $diario_total = 0;

        foreach ($objetos as $objeto) {

            if ($objeto->nivel === MetaObjetoPublicitario::NIVEL_CAMPANA) {

                $campanas[(string) $objeto->meta_id] = $objeto;

            } elseif ($objeto->nivel === MetaObjetoPublicitario::NIVEL_CONJUNTO) {

                $conjuntos[] = $objeto;

            } else {

                $anuncios++;
            }
        }

        // La campaña de los conjuntos y anuncios que no la trajeron en la lista.
        foreach (self::campanas_de($objetos, $base) as $id_de_campana => $campana_de_la_lista) {

            $campanas[$id_de_campana] = $campana_de_la_lista;
        }

        $lineas_de_conjuntos = [];

        foreach ($conjuntos as $conjunto) {

            $diario = $operacion === 'presupuesto' ? $pedido['nuevo_valor'] : (int) $conjunto->presupuesto_diario;

            $diario_total += $diario;

            $lineas_de_conjuntos[] = $conjunto->nombre . ' (' . self::pesos($base->a_pesos($diario, $meta)) . ' por día)';
        }

        // Lo que ya está activo en esas campañas sigue gastando: entra en el total diario.
        foreach ($hermanos as $hermano) {

            $diario_total += (int) $hermano->presupuesto_diario;

            $lineas_de_conjuntos[] = $hermano->nombre . ' (' . self::pesos($base->a_pesos((int) $hermano->presupuesto_diario, $meta)) . ' por día, ya activo)';
        }

        $tope_total = 0;

        foreach ($campanas as $campana) {

            $tope_total += $operacion === 'tope' ? $pedido['nuevo_valor'] : (int) $campana->spend_cap;
        }

        $nombres_de_campanas = [];

        foreach ($campanas as $campana) {

            $nombres_de_campanas[] = $campana->nombre;
        }

        if ($operacion === 'activar') {

            $que = 'Activar ' . (count($campanas) ? count($campanas) . ' campaña' . (count($campanas) === 1 ? '' : 's') . ', ' : '')
                . count($conjuntos) . ' conjunto' . (count($conjuntos) === 1 ? '' : 's') . ' y ' . $anuncios . ' anuncio' . ($anuncios === 1 ? '' : 's');
            $titulo = self::TITULO_ACTIVAR;

        } elseif ($operacion === 'presupuesto') {

            $que = 'Cambiar el presupuesto diario de ' . count($conjuntos) . ' conjunto' . (count($conjuntos) === 1 ? '' : 's') . ' a ' . self::pesos($base->a_pesos($pedido['nuevo_valor'], $meta)) . ' por día';
            $titulo = self::TITULO_PRESUPUESTO;

        } else {

            $que = 'Cambiar el tope total de gasto a ' . self::pesos($base->a_pesos($pedido['nuevo_valor'], $meta));
            $titulo = self::TITULO_TOPE;
        }

        return [
            'titulo'    => $titulo,
            'renglones' => [
                ['etiqueta' => 'Qué', 'valor' => $que],
                ['etiqueta' => 'Campaña', 'valor' => count($nombres_de_campanas) ? implode('; ', $nombres_de_campanas) : '—'],
                ['etiqueta' => 'Conjuntos', 'valor' => count($lineas_de_conjuntos) ? implode('; ', $lineas_de_conjuntos) : '—'],
                ['etiqueta' => 'Presupuesto diario total', 'valor' => self::pesos($base->a_pesos($diario_total, $meta))],
                ['etiqueta' => 'Tope total de gasto', 'valor' => self::pesos($base->a_pesos($tope_total, $meta))],
                ['etiqueta' => 'Fecha de fin', 'valor' => is_null($pedido['fecha_fin']) ? self::SIN_FECHA_DE_FIN : Carbon::createFromFormat('!Y-m-d', $pedido['fecha_fin'])->format('d/m/Y')],
                ['etiqueta' => 'Moneda', 'valor' => $meta['moneda'] !== '' ? $meta['moneda'] : 'ARS'],
            ],
            'aviso'     => self::AVISO,
        ];
    }

    /**
     * El bloque de texto con lo que la persona tiene que ver antes de decir que sí (para WhatsApp).
     *
     * @param  array  $presentacion
     * @return string
     */
    public static function bloque(array $presentacion)
    {
        $lineas = [$presentacion['titulo']];

        foreach ($presentacion['renglones'] as $renglon) {

            $lineas[] = $renglon['etiqueta'] . ': ' . $renglon['valor'];
        }

        $lineas[] = $presentacion['aviso'];
        $lineas[] = '¿Confirmás?';

        return implode("\n", $lineas);
    }

    /**
     * Un importe en pesos como lo muestra la tarjeta (`$ 8.000,00`).
     *
     * @param  float|int|null  $pesos
     * @return string
     */
    protected static function pesos($pesos)
    {
        return '$ ' . number_format((float) $pesos, 2, ',', '.');
    }

    /**
     * Ejecuta la tarjeta confirmada: relee, compara y escribe con la autorización (corre con la reserva `en_curso`
     * y sin ninguna transacción abierta).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessageAction  $accion
     * @return array  resultado {texto}
     *
     * @throws AccionIaException  422 si cambió algo, si no se puede hablar con Meta o si no se pudo escribir nada.
     */
    public static function ejecutar(ContextoDeCargaIa $contexto, AiMessageAction $accion)
    {
        $datos = is_array($accion->datos) ? $accion->datos : [];

        if (empty($datos['objetos']) || empty($datos['operaciones'])) {

            throw new AccionIaException(422, 'Esta tarjeta no tiene nada para hacer en Meta. Pedímela de nuevo.');
        }

        try {

            $autorizacion = AutorizacionDeGastoMeta::desde_tarjeta($accion);

        } catch (\InvalidArgumentException $e) {

            throw new AccionIaException(422, 'Esta tarjeta no se puede ejecutar: ' . $e->getMessage());
        }

        $base = new MetaAnunciosService();

        $meta = $base->contexto($contexto->owner_id);

        if (isset($meta['error'])) {

            throw new AccionIaException(422, $meta['error']);
        }

        $cliente = $meta['cliente']->con_autorizacion($autorizacion);

        // Lo pedido por objeto: `[id => [campo => valor]]`.
        $pedido_por_objeto = [];

        foreach ($datos['operaciones'] as $operacion) {

            $pedido_por_objeto[(string) $operacion['objeto_id']][(string) $operacion['campo']] = $operacion['valor'];
        }

        // 1. Se relee TODO antes de escribir: si algo cambió no se escribe nada.
        $actuales = [];

        foreach ($datos['objetos'] as $objeto) {

            try {

                $actuales[(string) $objeto['id']] = $cliente->get((string) $objeto['id'], ['fields' => self::CAMPOS_A_RELEER]);

            } catch (MetaGraphException $e) {

                throw new AccionIaException(422, $base->falla($meta, $e) . ' No escribí nada.');
            }
        }

        foreach ($datos['objetos'] as $objeto) {

            $cambio = self::que_cambio($objeto, $actuales[(string) $objeto['id']], $pedido_por_objeto[(string) $objeto['id']], $base, $meta);

            if (!is_null($cambio)) {

                // Se deja el registro como está Meta (sin escribir nada en Meta): la próxima tarjeta sale con los números
                // reales y se puede confirmar, en vez de quedar trabada para siempre con la foto vieja.
                self::sincronizar_registro_con_lo_leido($contexto->owner_id, $actuales);

                throw new AccionIaException(422, 'Cambió «' . $objeto['nombre'] . '» en Meta desde que armé la tarjeta (' . $cambio . '). No escribí nada: pedime la tarjeta de nuevo para que veas lo nuevo antes de confirmar.');
            }
        }

        // 2. Se escribe un objeto por vez, sólo lo que falta, y un fallo no frena a los demás.
        $hechos = [];
        $salteados = [];
        $fallidos = [];

        foreach ($datos['objetos'] as $objeto) {

            $id = (string) $objeto['id'];

            $cuerpo = self::lo_que_falta($actuales[$id], $pedido_por_objeto[$id]);

            if (!count($cuerpo)) {

                $salteados[] = $objeto['nombre'];

                self::actualizar_registro($contexto->owner_id, $id, $pedido_por_objeto[$id]);

                continue;
            }

            try {

                $cliente->post($id, $cuerpo);

            } catch (MetaOperacionNoPermitidaException $e) {

                $fallidos[] = $objeto['nombre'] . ' (' . $e->getMessage() . ')';

                continue;

            } catch (MetaGraphException $e) {

                $fallidos[] = $objeto['nombre'] . ' (' . $e->getMessage() . ')';

                continue;
            }

            $hechos[] = $objeto['nombre'];

            self::actualizar_registro($contexto->owner_id, $id, $pedido_por_objeto[$id]);
        }

        if (!count($hechos) && !count($salteados) && count($fallidos)) {

            throw new AccionIaException(422, 'Meta no aceptó ningún cambio: ' . implode('; ', $fallidos) . '. No quedó nada cambiado: podés volver a confirmar.');
        }

        $texto = count($fallidos) ? 'Resultado parcial: ' : 'Listo: ';
        $texto .= count($hechos) ? 'cambié ' . count($hechos) . ' objeto' . (count($hechos) === 1 ? '' : 's') . ' en Meta' : 'no hizo falta cambiar nada';

        if (count($salteados)) {

            $texto .= '; ' . count($salteados) . ' ya estaban como se pidió';
        }

        if (count($fallidos)) {

            $texto .= '. No pude con: ' . implode('; ', $fallidos) . '. No reintento solo: decime si querés que lo pruebe de nuevo';
        }

        return ['texto' => $texto . '.'];
    }

    /**
     * Qué cambió en Meta respecto de lo que decía la tarjeta (o null si nada). Un valor que ya está en el pedido no
     * cuenta como cambio.
     *
     * @param  array  $objeto  La foto de la tarjeta.
     * @param  array  $actual  Lo que Meta devuelve hoy.
     * @param  array  $pedido  `[campo => valor]` de este objeto.
     * @param  MetaAnunciosService  $base
     * @param  array  $meta
     * @return string|null
     */
    protected static function que_cambio(array $objeto, array $actual, array $pedido, MetaAnunciosService $base, array $meta)
    {
        if (isset($actual['status']) && !is_null($objeto['estado']) && (string) $actual['status'] !== (string) $objeto['estado']
            && !(isset($pedido['status']) && (string) $pedido['status'] === (string) $actual['status'])) {

            return 'el estado pasó de ' . $objeto['estado'] . ' a ' . $actual['status'];
        }

        // El fin: si Meta hoy tiene otra fecha que la de la tarjeta (y no es la que se pide), cambió.
        $fin_de_la_tarjeta = isset($objeto['fin']) ? $objeto['fin'] : null;

        $fin_de_hoy = self::fin_de($actual);

        if (!self::mismo_momento($fin_de_la_tarjeta, $fin_de_hoy) && !(isset($pedido['end_time']) && self::mismo_momento((string) $pedido['end_time'], $fin_de_hoy))) {

            return 'la fecha de fin pasó de ' . (is_null($fin_de_la_tarjeta) ? 'sin fecha' : $fin_de_la_tarjeta) . ' a ' . (is_null($fin_de_hoy) ? 'sin fecha' : $fin_de_hoy);
        }

        foreach (['daily_budget' => 'presupuesto_diario', 'spend_cap' => 'spend_cap'] as $campo => $clave) {

            if (!isset($actual[$campo]) || is_null($objeto[$clave])) {
                continue;
            }

            $ya_pedido = isset($pedido[$campo]) && (int) $pedido[$campo] === (int) $actual[$campo];

            if ((int) $actual[$campo] !== (int) $objeto[$clave] && !$ya_pedido) {

                return ($campo === 'daily_budget' ? 'el presupuesto diario' : 'el tope de gasto') . ' pasó de '
                    . self::pesos($base->a_pesos($objeto[$clave], $meta)) . ' a ' . self::pesos($base->a_pesos($actual[$campo], $meta));
            }
        }

        return null;
    }

    /**
     * ¿Dos fechas de Meta son el mismo momento? (null = sin fecha; se compara por instante y no por texto).
     *
     * @param  string|null  $a
     * @param  string|null  $b
     * @return bool
     */
    protected static function mismo_momento($a, $b)
    {
        if (is_null($a) || is_null($b)) {

            return is_null($a) && is_null($b);
        }

        $ta = strtotime($a);
        $tb = strtotime($b);

        return $ta !== false && $tb !== false ? $ta === $tb : $a === $b;
    }

    /**
     * Lo que todavía hay que escribir de un objeto: lo pedido menos lo que Meta ya tiene en ese valor.
     *
     * @param  array  $actual
     * @param  array  $pedido  `[campo => valor]`.
     * @return array
     */
    protected static function lo_que_falta(array $actual, array $pedido)
    {
        $falta = [];

        foreach ($pedido as $campo => $valor) {

            if ($campo === 'status' && isset($actual['status']) && (string) $actual['status'] === (string) $valor) {
                continue;
            }

            if (in_array($campo, ['daily_budget', 'spend_cap'], true) && isset($actual[$campo]) && (int) $actual[$campo] === (int) $valor) {
                continue;
            }

            if ($campo === 'end_time' && isset($actual['end_time']) && (string) $actual['end_time'] === (string) $valor) {
                continue;
            }

            $falta[$campo] = in_array($campo, ['daily_budget', 'spend_cap'], true) ? (int) $valor : $valor;
        }

        return $falta;
    }

    /**
     * Deja el registro local como quedó el objeto en Meta.
     *
     * @param  int  $owner_id
     * @param  string  $id
     * @param  array  $pedido  `[campo => valor]`.
     * @return void
     */
    protected static function actualizar_registro($owner_id, $id, array $pedido)
    {
        $cambios = [];

        if (isset($pedido['status'])) {

            $cambios['estado_meta'] = (string) $pedido['status'];
        }

        if (isset($pedido['daily_budget'])) {

            $cambios['presupuesto_diario'] = (int) $pedido['daily_budget'];
        }

        if (isset($pedido['spend_cap'])) {

            $cambios['spend_cap'] = (int) $pedido['spend_cap'];
        }

        if (count($cambios)) {

            MetaObjetoPublicitario::where('owner_id', (int) $owner_id)->where('meta_id', (string) $id)->update($cambios);
        }
    }
}
