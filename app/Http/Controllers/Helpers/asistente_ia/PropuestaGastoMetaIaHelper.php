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

        $pedido = self::armar_operaciones($operacion, $objetos, $input, $base, $meta);

        if (isset($pedido['error'])) {

            return RespuestaDeCargaIa::error($pedido['error']);
        }

        $presentacion = self::presentacion($operacion, $objetos, $pedido, $base, $meta);

        $datos = [
            'operacion'   => $operacion,
            'objetos'     => self::instantanea($objetos),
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
            ['operacion' => $operacion, 'bloque' => $datos['bloque']]
        );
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
     * @param  array  $objetos  Filas del registro.
     * @return array
     */
    protected static function instantanea(array $objetos)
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
     * @return array
     */
    protected static function presentacion($operacion, array $objetos, array $pedido, MetaAnunciosService $base, array $meta)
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
        foreach ($objetos as $objeto) {

            if ($objeto->nivel !== MetaObjetoPublicitario::NIVEL_CAMPANA && !empty($objeto->padre_meta_id)) {

                $padre = $base->objeto_del_registro($objeto->owner_id, $objeto->padre_meta_id);

                if ($padre && $padre->nivel === MetaObjetoPublicitario::NIVEL_CAMPANA) {

                    $campanas[(string) $padre->meta_id] = $padre;

                } elseif ($padre && !empty($padre->padre_meta_id)) {

                    $abuelo = $base->objeto_del_registro($objeto->owner_id, $padre->padre_meta_id);

                    if ($abuelo && $abuelo->nivel === MetaObjetoPublicitario::NIVEL_CAMPANA) {

                        $campanas[(string) $abuelo->meta_id] = $abuelo;
                    }
                }
            }
        }

        $lineas_de_conjuntos = [];

        foreach ($conjuntos as $conjunto) {

            $diario = $operacion === 'presupuesto' ? $pedido['nuevo_valor'] : (int) $conjunto->presupuesto_diario;

            $diario_total += $diario;

            $lineas_de_conjuntos[] = $conjunto->nombre . ' (' . self::pesos($base->a_pesos($diario, $meta)) . ' por día)';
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
    protected static function bloque(array $presentacion)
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
