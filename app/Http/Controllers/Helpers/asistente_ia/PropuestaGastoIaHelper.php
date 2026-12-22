<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\expense\ExpenseHelper;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper as Catalogo;
use App\Models\ExpenseCategory;
use App\Models\ExpenseConcept;
use Carbon\Carbon;

/**
 * Gasto propuesto por el asistente de IA (misión asistente-ia-acciones, §3.4 del plan): validación al
 * proponer, tarjeta, datos de ejecución y ejecución al confirmar.
 *
 * Se ejecuta por ExpenseHelper::crear(), el MISMO camino que `POST api/expense` de la pantalla de
 * Gastos: una sola forma de dar de alta un gasto con su desglose y sus movimientos de caja.
 */
class PropuestaGastoIaHelper {

    /**
     * Qué hacer si la subcategoría que nombró la persona no está (misión asistente-altas-y-conversacion,
     * 16/10/2026). En demo3 el dueño pidió "creala vos, ponele servicios" y el asistente contestó "no
     * puedo crear categorías nuevas de gasto: eso se carga desde la pantalla de Gastos". Sí puede: es
     * una entidad más del ABM genérico. Esta respuesta no lo decía y el modelo inventó la negativa.
     */
    const SI_NO_ESTA = 'Si la subcategoría que nombró la persona no está en la lista, NO hace falta crearla antes con proponer_alta '
        . '(expense_concept / expense_category): volvé a llamar a proponer_gasto con subcategoria_nueva (su nombre) y categoria '
        . '(el nombre de la categoría de gasto, de las que tiene o una nueva) y armo el alta de las dos y el gasto en UNA sola tarjeta. '
        . 'No la mandes a la pantalla de Gastos.';

    /**
     * Lo que se le dice al modelo cuando la subcategoría nueva va en una categoría que ya tiene otras (misión
     * asistente-diario-20261222, AA7): en Ferre Total se creó «931» existiendo «CARGAS SOCIALES».
     */
    const ANTES_DE_CONFIRMAR = 'Antes de que la persona confirme, si alguna de estas subcategorías corresponde por significado '
        . '(por ejemplo formulario 931 → CARGAS SOCIALES), ofrecésela en la misma respuesta: "¿lo cargo en X o creo Y?".';

    /** Cuántas subcategorías de la categoría viajan como máximo en la respuesta. */
    const SUBCATEGORIAS_DE_LA_CATEGORIA_TOPE = 40;

    /**
     * Herramienta proponer_gasto.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input  subcategoria_id (o subcategoria_nueva + categoria), monto*, fecha, moneda, pagos,
     *                        observaciones, importe_iva, reemplaza_a
     * @return array  Respuesta de la herramienta (propuesta creada o respuesta de negocio).
     */
    static function proponer(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input) {

        if (!PermisosIaHelper::puede($contexto->persona, PermisosIaHelper::GASTOS)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_permiso('gastos'));
        }

        $subcategoria_id = (int) EntradaDeCargaIa::valor($input, 'subcategoria_id');
        $monto = EntradaDeCargaIa::valor($input, 'monto');

        /*
         * 30/10 #3 (misión asistente-diario-20261116, rama B): la subcategoría (y su categoría) NUEVAS por
         * nombre. En Ferre Total la cadena «categoría → subcategoría → gasto» en tres tarjetas se cortó
         * después de la primera: quedó la categoría y nada más. Ahora va todo en UNA tarjeta.
         */
        $subcategoria_nueva = $subcategoria_id > 0 ? '' : EntradaDeCargaIa::texto($input, 'subcategoria_nueva');

        /*
         * Misión asistente-diario-20261213-b (N3): el NOMBRE que el modelo le anuncia a la persona se contrasta con el id que mandó.
         * Ferre Total: «ABL en IMPUESTOS MUNICIPALES» y la tarjeta salió en HONORARIOS CONTADOR (el id corrido por uno en la lista
         * alfabética), y el modelo lo vio en el resumen pero no lo corrigió. Ahora manda el nombre; si no coincide con el id se usa
         * la subcategoría que se llama así y se le avisa al modelo (`aviso_subcategoria`); si no existe ninguna, se pregunta y no
         * se arma tarjeta. Sin `subcategoria` (ni con `subcategoria_nueva`, que gana) el comportamiento es el de siempre.
         */
        $aviso_subcategoria = null;
        $anunciada = $subcategoria_nueva === '' ? EntradaDeCargaIa::texto($input, 'subcategoria') : '';

        if ($anunciada !== '') {

            $contrastada = self::contrastar_subcategoria_anunciada($contexto, $subcategoria_id, $anunciada);

            if (RespuestaDeCargaIa::es_negativa($contrastada)) {

                return $contrastada;
            }

            $subcategoria_id = $contrastada['subcategoria_id'];
            $aviso_subcategoria = $contrastada['aviso'];
        }

        $faltan = [];

        if ($subcategoria_id <= 0 && $subcategoria_nueva === '') {

            $faltan[] = 'qué subcategoría de gasto es';
        }

        if (EntradaDeCargaIa::vacio($monto)) {

            $faltan[] = 'de cuánto fue el gasto';
        }

        if (count($faltan)) {

            $opciones = ($subcategoria_id <= 0 && $subcategoria_nueva === '')
                ? ['subcategorias' => OpcionesDeCargaIaHelper::subcategorias_de_gasto($contexto->owner_id, ''), 'si_no_esta' => self::SI_NO_ESTA]
                : [];

            return RespuestaDeCargaIa::faltan($faltan, $opciones);
        }

        /* El alta encadenada (categoría y/o subcategoría nuevas) que va en la misma tarjeta, o null. */
        $alta = null;

        if ($subcategoria_nueva !== '') {

            $resuelta = self::resolver_subcategoria_por_nombre($contexto, $subcategoria_nueva, EntradaDeCargaIa::texto($input, 'categoria'));

            if (RespuestaDeCargaIa::es_negativa($resuelta)) {

                return $resuelta;
            }

            $concepto = $resuelta['concepto'];
            $alta = $resuelta['alta'];

        } else {

            $concepto = ExpenseConcept::where('user_id', $contexto->owner_id)
                                        ->where('id', $subcategoria_id)
                                        ->with('expense_category')
                                        ->first();
        }

        if (is_null($concepto) && is_null($alta)) {

            return RespuestaDeCargaIa::error(
                'Esa subcategoría de gasto no existe entre las tuyas.',
                ['subcategorias' => OpcionesDeCargaIaHelper::subcategorias_de_gasto($contexto->owner_id, ''), 'si_no_esta' => self::SI_NO_ESTA]
            );
        }

        $monto = EntradaDeCargaIa::monto_positivo($monto, 'El monto del gasto tiene que ser un número mayor a 0.');

        if (is_array($monto)) {

            return $monto;
        }

        /*
         * Misión asistente-diario-20261220 (Y2): con un mensaje de varios renglones con monto, el renglón de ESTE gasto tiene que decir de qué es.
         * La subcategoría no se saca del renglón de al lado (Ferre Total, conv 210: «PAGO SISTEMA» salió del renglón «381000 DE SISTEMA» para los $400.000).
         */
        if ($subcategoria_nueva === '' && ! is_null($concepto)) {

            $sin_concepto = self::renglon_sin_concepto($mensaje, (float) $monto, $concepto);

            if (! is_null($sin_concepto)) {

                return RespuestaDeCargaIa::faltan(
                    ['qué subcategoría de gasto es (el renglón de $'.number_format((float) $monto, fmod((float) $monto, 1.0) == 0.0 ? 0 : 2, ',', '.').' no lo dice)'],
                    ['subcategorias' => OpcionesDeCargaIaHelper::subcategorias_de_gasto($contexto->owner_id, ''), 'si_no_esta' => self::SI_NO_ESTA]
                );
            }
        }

        $moneda_id = EntradaDeCargaIa::moneda($contexto, EntradaDeCargaIa::valor($input, 'moneda'));

        if (is_array($moneda_id)) {

            return $moneda_id;
        }

        $fecha = EntradaDeCargaIa::fecha($contexto, EntradaDeCargaIa::valor($input, 'fecha'));

        if (is_array($fecha)) {

            return $fecha;
        }

        $observaciones = EntradaDeCargaIa::texto($input, 'observaciones');
        $reemplaza_a = EntradaDeCargaIa::valor($input, 'reemplaza_a');

        /*
         * 🔴 Decisión 2 de Lucas: un gasto con fecha futura todavía NO es un gasto. Registrarlo hoy
         * movería la caja hoy por una plata que sale otro día. Se agenda como tarea con su gasto
         * asociado (subcategoría + monto estimado) y, ese día, al marcarla como hecha, se pregunta
         * cómo se pagó y se registra el gasto. Por eso acá no se piden los pagos.
         */
        if ($fecha->gt($contexto->hoy)) {

            /*
             * La tarea de un gasto futuro guarda el id de su subcategoría, y una subcategoría que
             * todavía no existe no tiene id: se dice qué hacer en vez de agendar algo a medias.
             */
            if (is_null($concepto)) {

                return RespuestaDeCargaIa::error(
                    CategoriasDelNegocioIaHelper::NO_SE_ARMO . 'un gasto con fecha futura se agenda sobre una subcategoría que ya existe, y "'
                    . $alta['subcategoria'] . '" todavía no existe. Primero creala con proponer_alta (expense_concept) o cargá el gasto con fecha de hoy.'
                );
            }

            $tarea = PropuestaTareaIaHelper::proponer_desde_carga_futura($contexto, $mensaje, [
                'detalle'            => $observaciones !== '' ? $observaciones : (string) $concepto->name,
                'fecha'              => $fecha,
                'expense_concept_id' => (int) $concepto->id,
                'expense_amount'     => $monto,
                'notas'              => null,
                'convertido_desde'   => AiMessageAction::TIPO_GASTO,
                'clave'              => 'tarea_nueva:gasto:'.$concepto->id,
                'reemplaza_a'        => $reemplaza_a,
            ]);

            if (!is_null($aviso_subcategoria) && is_array($tarea)) {

                $tarea['aviso_subcategoria'] = $aviso_subcategoria;
            }

            return $tarea;
        }

        $importe_iva = 0;
        $iva_pedido = EntradaDeCargaIa::valor($input, 'importe_iva');

        if (!EntradaDeCargaIa::vacio($iva_pedido)) {

            if (!is_numeric($iva_pedido) || (float) $iva_pedido < 0) {

                return RespuestaDeCargaIa::error('El importe de IVA tiene que ser un número mayor o igual a 0.');
            }

            $importe_iva = round((float) $iva_pedido, 2);
        }

        // 30/10 #3: con el criterio de caja de la pantalla de Gastos (ver PagosIaHelper::validar()).
        // K2 (asistente-diario-20261210): se pasa también lo último que escribió la persona, para respetar la caja que nombró.
        $pagos = PagosIaHelper::validar($contexto, EntradaDeCargaIa::valor($input, 'pagos'), $monto, $moneda_id, true, self::ultimo_texto_de_la_persona($mensaje));

        if (RespuestaDeCargaIa::es_negativa($pagos)) {

            return $pagos;
        }

        /*
         * L1 (asistente-diario-20261211): el método de pago lo dice la persona. Un «dale» no es un método: si nadie lo nombró (ni lo
         * propuso el asistente y la persona aceptó, ni hay uno solo habilitado), se pregunta en vez de elegirlo.
         */
        $metodo_dicho = self::verificar_el_metodo_dicho($contexto, $mensaje, $pagos, $moneda_id);

        if (RespuestaDeCargaIa::es_negativa($metodo_dicho)) {

            return $metodo_dicho;
        }

        $subcategoria = is_null($concepto) ? self::nombre_de_la_nueva($alta) : OpcionesDeCargaIaHelper::nombre_de_subcategoria($concepto);

        $renglones = [
            ['etiqueta' => 'Subcategoría', 'valor' => $subcategoria],
            ['etiqueta' => 'Monto', 'valor' => FormatoIaHelper::monto($monto, $moneda_id)],
        ];

        foreach ($pagos['renglones'] as $renglon) {

            $renglones[] = $renglon;
        }

        $renglones[] = ['etiqueta' => 'Fecha', 'valor' => FormatoIaHelper::fecha_con_dia($fecha)];

        if ($importe_iva > 0) {

            // El IVA de un gasto va SIEMPRE en pesos (descripción del campo en src/models/expense.js).
            $renglones[] = ['etiqueta' => 'IVA', 'valor' => FormatoIaHelper::monto($importe_iva)];
        }

        if ($observaciones !== '') {

            $renglones[] = ['etiqueta' => 'Observaciones', 'valor' => $observaciones];
        }

        $datos = [
            'expense_concept_id' => is_null($concepto) ? 0 : (int) $concepto->id,
            'amount'             => $monto,
            'moneda_id'          => $moneda_id,
            'importe_iva'        => $importe_iva,
            'observations'       => $observaciones !== '' ? $observaciones : null,
            'fecha'              => $fecha->format('Y-m-d'),
            'payment_methods'    => $pagos['filas'],
        ];

        /*
         * 30/10 #3: el alta de la subcategoría (y de su categoría, si tampoco existe), con la forma que
         * ejecuta EjecutorGenericoIaHelper. Clave nueva y opcional: una tarjeta vieja no la trae y se
         * ejecuta como siempre.
         */
        if (!is_null($alta)) {

            $datos['alta_de_subcategoria'] = $alta;
        }

        $avisos = array_values(array_filter([
            is_null($alta) ? null : 'Al confirmar creo '.self::que_se_crea($alta).' y cargo el gasto ahí, todo junto.',
            isset($pagos['aviso_de_caja']) ? $pagos['aviso_de_caja'] : null,
            $metodo_dicho['aviso'],
        ]));

        $clave = is_null($concepto) ? self::clave_de_nueva($alta) : self::clave_de_la_subcategoria($contexto, $concepto);

        // L1 (revisión 2): conviven sólo con es_otro_gasto=true; con reemplaza_a se toca sólo esa; si no, la misma clave reemplaza como siempre.
        $no_reemplazar = self::tarjetas_que_conviven($contexto, $clave, $reemplaza_a, EntradaDeCargaIa::valor($input, 'es_otro_gasto'));

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_GASTO,
            $clave,
            $datos,
            ['titulo' => 'Gasto', 'renglones' => $renglones, 'aviso' => count($avisos) ? implode(' ', $avisos) : null],
            $reemplaza_a,
            null,
            $no_reemplazar
        );

        $resumen = 'Gasto '.$subcategoria.' '.FormatoIaHelper::monto($monto, $moneda_id).' · '.$pagos['resumen'].' · '.FormatoIaHelper::fecha_con_dia($fecha);

        /*
         * Decisión del coordinador de la misión (revisión de la rama B): si la tarjeta CREA una
         * categoría o una subcategoría, espera el sí de la persona en todos los modos, también en
         * "directo". `requiere_confirmacion` lo respeta la puerta única
         * (HerramientasDeCarga::quizas_auto_confirmar); un gasto sobre una subcategoría que ya existe
         * sigue como siempre.
         */
        $extra = is_null($alta) ? [] : ['requiere_confirmacion' => true];

        // AA7: antes de crear una subcategoría, el modelo mira las que ya hay en esa categoría. La tarjeta se arma igual.
        if (!is_null($alta) && count($alta['subcategorias_de_la_categoria'])) {

            $extra['subcategorias_de_la_categoria'] = $alta['subcategorias_de_la_categoria'];
            $extra['antes_de_confirmar'] = self::ANTES_DE_CONFIRMAR;
        }

        // N3: la subcategoría que se usó no es la del id que mandó el modelo: lo sabe y se lo cuenta a la persona.
        if (!is_null($aviso_subcategoria)) {

            $extra['aviso_subcategoria'] = $aviso_subcategoria;
        }

        // Revisión 2: si reemplazó una tarjeta de otro monto en este turno, el modelo lo sabe y puede volver a proponerla como otro gasto.
        $aviso_de_reemplazo = self::aviso_de_reemplazo_de_otro_monto($creada, $mensaje, $monto, $moneda_id);

        if (!is_null($aviso_de_reemplazo)) {

            $extra['aviso_de_reemplazo'] = $aviso_de_reemplazo;
        }

        return AccionesIaHelper::respuesta_de_propuesta($creada, $resumen, $extra);
    }

    /**
     * Qué tarjetas vivas de la misma clave NO se reemplazan (revisión 2 de asistente-diario-20261211): decisión ESTRUCTURAL, sin leer el texto de la persona.
     *
     * 🔴 Detectar por palabras si dos gastos son «pedidos juntos» o una «corrección» falla para los dos lados («cambiá el de 5000 por 6000» dejaba dos tarjetas
     * confirmables; «los gastos de hoy eran 7500 de hojas y 1650 de azúcar» perdía uno). Por eso:
     *  - por defecto la misma clave reemplaza a la viva, como siempre (cero riesgo de duplicar);
     *  - con `es_otro_gasto` = true la nueva NO reemplaza a ninguna de las vivas de la misma clave (conviven): el modelo lo manda desde el segundo gasto cuando
     *    la persona pidió varios gastos distintos;
     *  - con `reemplaza_a` (una tarjeta viva de esta clave) manda `reemplaza_a`: sólo ésa se reemplaza y las otras vivas de la clave se quedan.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  string  $clave  La clave de la tarjeta nueva.
     * @param  mixed  $reemplaza_a  Lo que mandó el modelo en `reemplaza_a`.
     * @param  mixed  $es_otro_gasto  Lo que mandó el modelo en `es_otro_gasto`.
     * @return int[]  Ids de tarjetas vivas que no se tocan.
     */
    protected static function tarjetas_que_conviven(ContextoDeCargaIa $contexto, $clave, $reemplaza_a, $es_otro_gasto) {

        $reemplaza_a = (int) $reemplaza_a;
        $es_otro_gasto = $es_otro_gasto === true || $es_otro_gasto === 1 || $es_otro_gasto === '1' || (is_string($es_otro_gasto) && strtolower($es_otro_gasto) === 'true');

        if ($reemplaza_a <= 0 && !$es_otro_gasto) {

            return [];
        }

        $vivas = AiMessageAction::where('ai_conversation_id', $contexto->conversation->id)
                                ->where('tipo', AiMessageAction::TIPO_GASTO)
                                ->where('estado', AiMessageAction::ESTADO_PROPUESTA)
                                ->where('clave', mb_substr((string) $clave, 0, 100))
                                ->pluck('id')
                                ->all();

        $vivas = array_map('intval', $vivas);

        if ($reemplaza_a > 0) {

            // Sólo si la nombrada es una de las vivas de esta clave; si no, se reemplaza como siempre.
            return in_array($reemplaza_a, $vivas, true) ? array_values(array_diff($vivas, [$reemplaza_a])) : [];
        }

        return $vivas;
    }

    /**
     * El aviso para el modelo cuando la propuesta reemplazó una tarjeta de OTRO monto del mismo turno (revisión 2): si eran dos gastos distintos, tiene que volver
     * a proponer el reemplazado con `es_otro_gasto` = true. No crea nada solo.
     *
     * @param  array  $creada  Lo que devolvió AccionesIaHelper::crear().
     * @param  \App\Models\AiMessage  $mensaje  El assistant que propone.
     * @param  float  $monto  El monto de la tarjeta nueva.
     * @param  int  $moneda_id
     * @return string|null
     */
    protected static function aviso_de_reemplazo_de_otro_monto(array $creada, AiMessage $mensaje, $monto, $moneda_id) {

        if (!count($creada['reemplazadas'])) {

            return null;
        }

        $montos = [];

        foreach (AiMessageAction::whereIn('id', $creada['reemplazadas'])->where('ai_message_id', $mensaje->id)->get() as $reemplazada) {

            $monto_viejo = is_array($reemplazada->datos) && isset($reemplazada->datos['amount']) ? (float) $reemplazada->datos['amount'] : 0.0;

            if (abs($monto_viejo - (float) $monto) >= 0.005) {

                $montos[] = FormatoIaHelper::monto($monto_viejo, $moneda_id);
            }
        }

        if (!count($montos)) {

            return null;
        }

        return 'Reemplacé la tarjeta de ' . implode(' y la de ', $montos) . ' (misma subcategoría). Si eran dos gastos distintos pedidos juntos, volvé a proponer '
            . 'el reemplazado con es_otro_gasto=true; si era una corrección del monto, está bien así.';
    }

    /**
     * Verifica que el método de pago de un gasto lo haya dicho la persona (L1, asistente-diario-20261211).
     *
     * 🔴 EL CASO REAL (Ferre Total, conversación 152): el asistente preguntó el método dos veces y la persona contestó «dale»; el modelo
     * eligió efectivo por su cuenta. Para ventas existe CobroDichoIaHelper::sin_lo_no_dicho(); acá el gasto manda ids y se verifica la
     * fila ya validada. El método cuenta como dicho si:
     *  - lo nombró la persona (o la caja de la fila: «MOSTRADOR 1 EFECTIVO» dice el método de esa caja), o
     *  - el último mensaje de la persona es una afirmación («dale») y el último mensaje del asistente nombraba UN solo método (el que
     *    propuso y la persona aceptó), o
     *  - no se puede verificar (un adjunto reciente: mismo criterio que en las ventas), o es un cheque (su fila lleva número y banco).
     * Si ninguna fila tiene el método dicho y hay MÁS de un método posible, se pregunta: `faltan` «cómo se pagó». Si hay un solo método
     * habilitado en las cajas que se pueden usar, se usa y la tarjeta lo dice.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessage  $mensaje  El assistant que propone.
     * @param  array  $pagos  El resultado ok de PagosIaHelper::validar().
     * @param  int  $moneda_id
     * @return array  ['ok' => true, 'aviso' => string|null] o la respuesta `faltan` de RespuestaDeCargaIa.
     */
    protected static function verificar_el_metodo_dicho(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $pagos, $moneda_id) {

        $dicho = CobroDichoIaHelper::lo_dicho($contexto, $mensaje);

        // Sin conversación o con un adjunto reciente no se puede verificar: no se descarta nada.
        if (is_null($dicho)) {

            return ['ok' => true, 'aviso' => null];
        }

        $metodos = OpcionesDeCargaIaHelper::metodos_de_pago();

        $nombres_de_los_metodos = [];

        foreach ($metodos as $metodo) {

            $nombres_de_los_metodos[] = (string) $metodo->name;
        }

        $nombres_de_las_cajas = [];

        foreach (OpcionesDeCargaIaHelper::cajas_de_la_cuenta($contexto->owner_id) as $caja) {

            $nombres_de_las_cajas[(int) $caja->id] = (string) $caja->name;
        }

        /** Ids de los métodos de las filas que se están pagando. */
        $ids_de_las_filas = [];

        foreach ($pagos['filas'] as $fila) {

            $metodo_id = (int) $fila['current_acount_payment_method_id'];
            $ids_de_las_filas[] = $metodo_id;

            $metodo = null;

            foreach ($metodos as $candidato) {

                if ((int) $candidato->id === $metodo_id) {
                    $metodo = $candidato;
                }
            }

            if (is_null($metodo)) {

                continue;
            }

            // Un cheque lleva su número y su banco: lo dijo la persona.
            if (OpcionesDeCargaIaHelper::es_cheque($metodo)) {

                return ['ok' => true, 'aviso' => null];
            }

            if (CobroDichoIaHelper::nombra_el_metodo($dicho, (string) $metodo->name, $nombres_de_los_metodos)) {

                return ['ok' => true, 'aviso' => null];
            }

            $caja_id = isset($fila['caja_id']) ? (int) $fila['caja_id'] : 0;

            if ($caja_id > 0 && isset($nombres_de_las_cajas[$caja_id])
                && CobroDichoIaHelper::nombra_la_caja($dicho, $nombres_de_las_cajas[$caja_id], array_values($nombres_de_las_cajas))) {

                return ['ok' => true, 'aviso' => null];
            }
        }

        // Lo último que dijo la persona y lo último que dijo el asistente antes de esta propuesta.
        $ultimo_de_la_persona = self::ultimo_texto_de_la_persona($mensaje);
        $es_un_si = ConfirmacionDeterministaIaHelper::es_afirmacion($ultimo_de_la_persona);

        $anterior = AiMessage::where('ai_conversation_id', $mensaje->ai_conversation_id)
                              ->where('rol', 'assistant')
                              ->where('id', '<', $mensaje->id)
                              ->orderBy('id', 'DESC')
                              ->first();

        /** Los métodos usables que nombró el último mensaje del asistente. */
        $nombrados = [];

        if (!is_null($anterior)) {

            $texto_normalizado = ' '.CobroDichoIaHelper::normalizar((string) $anterior->contenido).' ';

            foreach ($metodos as $metodo) {

                if (is_null(OpcionesDeCargaIaHelper::motivo_no_usable($metodo))
                    && CobroDichoIaHelper::nombra_el_metodo($texto_normalizado, (string) $metodo->name, $nombres_de_los_metodos)) {

                    $nombrados[] = (int) $metodo->id;
                }
            }
        }

        // El asistente propuso UN método y la persona dijo «dale»: cuenta como dicho si es el de la fila.
        if ($es_un_si && count($nombrados) === 1 && in_array($nombrados[0], $ids_de_las_filas, true)) {

            return ['ok' => true, 'aviso' => null];
        }

        // Nadie lo dijo: si el sistema sólo admite UN método en las cajas que se pueden usar, no hay qué preguntar.
        $unico = self::unico_metodo_habilitado($contexto, $metodos, $moneda_id);

        if (!is_null($unico) && count($ids_de_las_filas) && count(array_unique($ids_de_las_filas)) === 1 && (int) $ids_de_las_filas[0] === (int) $unico->id) {

            return ['ok' => true, 'aviso' => 'Usé '.(string) $unico->name.' porque es el único método de pago que tenés habilitado.'];
        }

        /*
         * Sólo se corta cuando el método ESTABA EN JUEGO: el asistente acababa de preguntar cuál (nombró dos o más métodos) o la persona
         * contestó con un «dale». Un pedido que nunca habló del método y no vino de una pregunta sigue como hasta ahora (el modelo lo
         * resuelve y la tarjeta lo muestra): cortarlo también rompe cargas legítimas por WhatsApp («cargame el gasto del impuesto») y
         * 8 tests de T161 que asumen ese camino; ver «Decisiones» del plan.
         */
        if (!$es_un_si && count($nombrados) < 2) {

            return ['ok' => true, 'aviso' => null];
        }

        return RespuestaDeCargaIa::faltan(
            ['cómo se pagó'],
            [
                'metodos_de_pago' => OpcionesDeCargaIaHelper::opciones_de_metodos($metodos),
                'nota'            => 'La persona no dijo cómo se pagó (un «dale» o un «sí» no es un método): preguntale; no lo elijas vos.',
            ]
        );
    }

    /**
     * El único método de pago que aceptan las cajas que se pueden usar, o null si hay más de uno (o ninguno).
     *
     * Misma semántica que la pantalla de Gastos: una caja con métodos cargados acepta sólo ésos, una sin métodos cargados acepta todos los
     * usables; sin cajas en la cuenta, valen todos los métodos usables.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \Illuminate\Support\Collection  $metodos  El catálogo de métodos (OpcionesDeCargaIaHelper::metodos_de_pago()).
     * @param  int  $moneda_id
     * @return \App\Models\CurrentAcountPaymentMethod|null
     */
    protected static function unico_metodo_habilitado(ContextoDeCargaIa $contexto, $metodos, $moneda_id) {

        /** Métodos usables del catálogo por id. */
        $usables = [];

        foreach ($metodos as $metodo) {

            if (is_null(OpcionesDeCargaIaHelper::motivo_no_usable($metodo))) {

                $usables[(int) $metodo->id] = $metodo;
            }
        }

        $cajas = OpcionesDeCargaIaHelper::hay_cajas($contexto->owner_id) ? OpcionesDeCargaIaHelper::cajas_de_la_cuenta($contexto->owner_id) : [];
        $ofrecibles = count($cajas) ? OpcionesDeCargaIaHelper::cajas_ofrecibles($contexto, $moneda_id, $cajas) : [];

        // Sin cajas que se puedan usar, el método no lo restringe ninguna caja: valen todos los usables.
        $aceptados = $usables;

        if (count($ofrecibles)) {

            $aceptados = [];

            foreach ($ofrecibles as $caja) {

                $acepta = OpcionesDeCargaIaHelper::metodos_que_acepta($caja);

                foreach ($usables as $id => $metodo) {

                    if ($acepta === 'todos' || in_array((string) $metodo->name, $acepta, true)) {

                        $aceptados[$id] = $metodo;
                    }
                }
            }
        }

        return count($aceptados) === 1 ? array_values($aceptados)[0] : null;
    }

    /** Las palabras que no dicen de qué es un gasto: el verbo de cargar, «gasto», conectores y la forma de pago (normalizadas, con sus errores de tipeo). */
    const PALABRAS_QUE_NO_DICEN_DE_QUE_ES = [
        'cargar', 'cargame', 'cargalo', 'carga', 'cargo', 'gasto', 'gastos', 'en', 'de', 'del', 'por', 'un', 'una', 'el', 'la', 'al', 'y', 'a', 'con', 'pago', 'pagado',
        'pague', 'pagar', 'monto', 'pesos', 'transferencia', 'trasnferencia', 'tranferencia', 'transferencias', 'transf', 'efectivo', 'cheque', 'cheques',
        'tarjeta', 'debito', 'credito', 'mercadopago', 'mercado', 'qr', 'caja', 'cajas', 'banco', 'cuenta', 'corriente',
    ];

    /**
     * Si en el último mensaje de la persona el renglón de ESTE gasto no dice de qué es, devuelve una descripción (para el log); si no, null.
     *
     * 🔴 EL CASO REAL (Ferre Total, conversación 210, 20/12/2026). Pablo escribió en un solo mensaje cuatro renglones («CARGAR EN GASTOS $400.000 EN
     * TRANSFERENCIA», «381000 DE SISTEMA TRASNFERENCIA», «3400000 EN EFECTIVO», « 500.000 CUENTA CORRIENTE DE TRASCARTON»). El de $400.000 no dice de qué es;
     * el asistente le puso «PAGO SISTEMA», que es del renglón de al lado, y Pablo tuvo que corregirla a ALQUILER.
     *
     * El renglón se considera SIN CONCEPTO si (a) no le queda ninguna palabra de contenido después de sacar números, `$`, el relleno y la forma de pago,
     * o (b) ninguna palabra de la subcategoría (ni de su categoría) está en el renglón pero sí en otro. No dispara con un solo renglón con monto, ni
     * cuando ningún renglón tiene el monto del gasto (no se puede verificar), ni si algún renglón con ese monto sí lo dice. Un falso positivo cuesta
     * una pregunta de más, nunca un dato mal cargado.
     *
     * @param  \App\Models\AiMessage  $mensaje  El assistant que propone.
     * @param  float  $monto  El monto del gasto.
     * @param  \App\Models\ExpenseConcept  $concepto  La subcategoría con la que se quiere armar la tarjeta.
     * @return string|null
     */
    protected static function renglon_sin_concepto(AiMessage $mensaje, $monto, $concepto) {

        $renglones = preg_split('/\r\n|\n|\r/', self::ultimo_texto_de_la_persona($mensaje));

        if (! is_array($renglones)) {

            return null;
        }

        // Cada renglón con al menos un monto: [texto normalizado, montos].
        $con_monto = [];
        $todos = [];

        foreach ($renglones as $renglon) {

            if (trim($renglon) === '') {

                continue;
            }

            $montos = self::montos_del_renglon($renglon);
            $todos[] = CobroDichoIaHelper::normalizar($renglon);

            if (count($montos)) {

                $con_monto[] = ['normalizado' => CobroDichoIaHelper::normalizar($renglon), 'montos' => $montos];
            }
        }

        if (count($con_monto) < 2) {

            return null;
        }

        // Las palabras que identifican a la subcategoría y a su categoría.
        $palabras_del_concepto = self::palabras_de_contenido(
            (string) $concepto->name.' '.($concepto->expense_category ? (string) $concepto->expense_category->name : '')
        );

        $del_gasto = [];

        foreach ($con_monto as $fila) {

            foreach ($fila['montos'] as $candidato) {

                if (abs($candidato - $monto) < 0.01) {

                    $del_gasto[] = $fila;
                    break;
                }
            }
        }

        if (! count($del_gasto)) {

            return null;
        }

        foreach ($del_gasto as $fila) {

            $palabras_del_renglon = self::palabras_de_contenido($fila['normalizado']);

            // (a) con algo más que números y relleno, dice de qué es (salvo (b)).
            if (! count($palabras_del_renglon)) {

                continue;
            }

            // (b) alguna palabra de la subcategoría está en el renglón, o en ningún otro: lo que dice el renglón es suyo.
            $en_este = false;
            $en_otro = false;

            foreach ($palabras_del_concepto as $palabra) {

                if (strpos($fila['normalizado'], $palabra) !== false) {

                    $en_este = true;
                }

                foreach ($todos as $otro) {

                    if ($otro !== $fila['normalizado'] && strpos($otro, $palabra) !== false) {

                        $en_otro = true;
                    }
                }
            }

            if ($en_este || ! $en_otro) {

                return null;
            }
        }

        return 'el renglón del monto no dice de qué es el gasto';
    }

    /**
     * Los montos de un renglón: «$400.000», «400000», «400.000,50», « 500.000». Los números de menos de 3 cifras no cuentan (cantidades, días).
     *
     * @param  string  $renglon
     * @return array<int, float>
     */
    protected static function montos_del_renglon($renglon) {

        $montos = [];

        if (! preg_match_all('/\d[\d.,]*/', (string) $renglon, $coincidencias)) {

            return $montos;
        }

        foreach ($coincidencias[0] as $crudo) {

            $crudo = rtrim($crudo, '.,');

            if ($crudo === '') {

                continue;
            }

            if (strpos($crudo, ',') !== false) {

                // «400.000,50»: el punto separa miles y la coma los decimales.
                $numero = (float) str_replace(',', '.', str_replace('.', '', $crudo));

            } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $crudo)) {

                // «400.000»: puntos de miles.
                $numero = (float) str_replace('.', '', $crudo);

            } else {

                $numero = (float) $crudo;
            }

            if ($numero >= 100) {

                $montos[] = $numero;
            }
        }

        return $montos;
    }

    /**
     * Las palabras de contenido de un texto normalizado: sin números, sin el relleno de PALABRAS_QUE_NO_DICEN_DE_QUE_ES y de al menos 3 letras.
     *
     * @param  string  $texto
     * @return array<int, string>
     */
    protected static function palabras_de_contenido($texto) {

        $palabras = [];

        foreach (explode(' ', CobroDichoIaHelper::normalizar($texto)) as $palabra) {

            if (strlen($palabra) >= 3 && ! ctype_digit($palabra) && ! in_array($palabra, self::PALABRAS_QUE_NO_DICEN_DE_QUE_ES, true)) {

                $palabras[] = $palabra;
            }
        }

        return array_values(array_unique($palabras));
    }

    /**
     * El último mensaje de la persona de la conversación, anterior a la respuesta del asistente que está proponiendo (K2,
     * asistente-diario-20261210). Es donde la persona dice «la caja MOSTRADOR 1 GALICIA TRANSFERENCIA»; PagosIaHelper lo usa
     * para no cambiarle la caja en silencio.
     *
     * @param  \App\Models\AiMessage  $mensaje  El assistant que propone.
     * @return string  El texto, o '' si no hay.
     */
    protected static function ultimo_texto_de_la_persona(AiMessage $mensaje) {

        $ultimo = AiMessage::where('ai_conversation_id', $mensaje->ai_conversation_id)
                            ->where('rol', 'user')
                            ->where('id', '<', $mensaje->id)
                            ->orderBy('id', 'DESC')
                            ->first();

        return is_null($ultimo) ? '' : (string) $ultimo->contenido;
    }

    /**
     * Identidad de un gasto para el reemplazo: una corrección del mismo gasto reemplaza la tarjeta,
     * y un gasto de otra subcategoría ("cargame también la nafta") no la pisa.
     *
     * @param  int  $expense_concept_id
     * @return string
     */
    static function clave($expense_concept_id) {

        return 'gasto:'.(int) $expense_concept_id;
    }

    /**
     * Clave de un gasto sobre una subcategoría que todavía no existe: por su nombre normalizado, para que
     * una corrección del mismo gasto reemplace la tarjeta (30/10 #3).
     *
     * @param  array  $alta
     * @return string
     */
    static function clave_de_nueva(array $alta) {

        return self::clave_por_nombre($alta['subcategoria']);
    }

    /**
     * La clave por nombre normalizado de la subcategoría: la de una tarjeta que la crea.
     *
     * @param  string  $nombre
     * @return string
     */
    protected static function clave_por_nombre($nombre) {

        return 'gasto:nueva:'.md5(self::normalizado($nombre));
    }

    /**
     * La clave de un gasto sobre una subcategoría que YA existe (revisión de la rama B, hallazgo 1).
     *
     * 🔴 La guarda de doble registro (el reemplazo y `confirmada_parecida` de AccionesIaHelper::crear) es
     * por clave. Si en esta conversación hubo una tarjeta que CREABA esta subcategoría (clave por nombre)
     * y después se vuelve a proponer el mismo gasto con la subcategoría ya creada (clave por id), las dos
     * claves no coincidían y el segundo gasto pasaba, en "directo", sin aviso: el mismo gasto dos veces.
     * Por eso, si existe esa tarjeta por nombre en la conversación, se usa SU clave; si no, la de siempre
     * (`gasto:<id>`, la que leen los tests y las tarjetas viejas).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\ExpenseConcept  $concepto
     * @return string
     */
    protected static function clave_de_la_subcategoria(ContextoDeCargaIa $contexto, ExpenseConcept $concepto) {

        $por_nombre = self::clave_por_nombre($concepto->name);

        $hubo_una_que_la_creaba = AiMessageAction::where('ai_conversation_id', $contexto->conversation->id)
                                                ->where('tipo', AiMessageAction::TIPO_GASTO)
                                                ->where('clave', $por_nombre)
                                                ->exists();

        return $hubo_una_que_la_creaba ? $por_nombre : self::clave($concepto->id);
    }

    /**
     * La subcategoría que la persona nombró como NUEVA (30/10 #3), resuelta: si ya existe una con ese
     * nombre (sin importar mayúsculas, tildes ni puntuación) se usa ésa y no se crea nada; si no, se arma
     * su alta y la de su categoría, si tampoco existe.
     *
     * Las altas se arman con las MISMAS piezas que proponer_alta (PropuestaGenericaIaHelper::entidad_para,
     * validar_campos y payload_de_alta) y al confirmar las ejecuta EjecutorGenericoIaHelper, que llama a
     * ExpenseCategoryController::store() y ExpenseConceptController::store() como la pantalla del ABM.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  string  $subcategoria  El nombre de la subcategoría nueva.
     * @param  string  $categoria  El nombre de su categoría (existente o nueva); vacío si no vino.
     * @return array  ['concepto' => ExpenseConcept|null, 'alta' => array|null] o la respuesta negativa.
     */
    protected static function resolver_subcategoria_por_nombre(ContextoDeCargaIa $contexto, $subcategoria, $categoria) {

        $subcategoria = trim((string) $subcategoria);
        $categoria = trim((string) $categoria);

        $existente = self::subcategoria_existente($contexto->owner_id, $subcategoria);

        if (!is_null($existente)) {

            return ['concepto' => $existente, 'alta' => null];
        }

        if ($categoria === '') {

            return RespuestaDeCargaIa::faltan(
                ['en qué categoría de gasto va la subcategoría nueva "'.$subcategoria.'" (una de las que tiene o una nueva)'],
                ['categorias' => self::nombres_de_categorias($contexto->owner_id)]
            );
        }

        $categoria_existente = null;

        foreach (ExpenseCategory::where('user_id', $contexto->owner_id)->get(['id', 'name']) as $fila) {

            if (self::normalizado($fila->name) === self::normalizado($categoria)) {

                $categoria_existente = $fila;

                break;
            }
        }

        $alta_categoria = null;

        if (is_null($categoria_existente)) {

            $alta_categoria = self::alta_generica($contexto, 'expense_category', $categoria);

            if (RespuestaDeCargaIa::es_negativa($alta_categoria)) {

                return $alta_categoria;
            }
        }

        $alta_concepto = self::alta_generica($contexto, 'expense_concept', $subcategoria);

        if (RespuestaDeCargaIa::es_negativa($alta_concepto)) {

            return $alta_concepto;
        }

        return [
            'concepto' => null,
            'alta'     => [
                'subcategoria'        => $subcategoria,
                'categoria'           => is_null($categoria_existente) ? $categoria : (string) $categoria_existente->name,
                'expense_category_id' => is_null($categoria_existente) ? null : (int) $categoria_existente->id,
                'alta_categoria'      => $alta_categoria,
                'alta_concepto'       => $alta_concepto,
                'subcategorias_de_la_categoria' => is_null($categoria_existente)
                    ? []
                    : self::subcategorias_de_la_categoria($contexto->owner_id, (int) $categoria_existente->id),
            ],
        ];
    }

    /**
     * Las subcategorías de gasto de una categoría del dueño (AA7), por nombre.
     *
     * @param  int  $owner_id
     * @param  int  $expense_category_id
     * @return array  [['id' => int, 'nombre' => string], ...] con tope SUBCATEGORIAS_DE_LA_CATEGORIA_TOPE.
     */
    protected static function subcategorias_de_la_categoria($owner_id, $expense_category_id) {

        $resultado = [];

        $filas = ExpenseConcept::where('user_id', (int) $owner_id)
                               ->where('expense_category_id', (int) $expense_category_id)
                               ->orderBy('name')
                               ->limit(self::SUBCATEGORIAS_DE_LA_CATEGORIA_TOPE)
                               ->get(['id', 'name']);

        foreach ($filas as $fila) {

            $resultado[] = ['id' => (int) $fila->id, 'nombre' => (string) $fila->name];
        }

        return $resultado;
    }

    /**
     * El alta de una entidad del ABM genérico con solo su nombre, con la forma que lee
     * EjecutorGenericoIaHelper (mismo armado que PropuestaCompraConFacturaIaHelper::alta_del_proveedor()).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  string  $entidad  expense_category | expense_concept
     * @param  string  $nombre
     * @return array  [entidad, operacion, payload, pedidos] o la respuesta negativa.
     */
    protected static function alta_generica(ContextoDeCargaIa $contexto, $entidad, $nombre) {

        $declaracion = PropuestaGenericaIaHelper::entidad_para($contexto, $entidad, Catalogo::OP_ALTA);

        if (RespuestaDeCargaIa::es_negativa($declaracion)) {

            return RespuestaDeCargaIa::error('No puedo crear "'.$nombre.'": '.$declaracion['error']);
        }

        $validado = PropuestaGenericaIaHelper::validar_campos($contexto, $declaracion, Catalogo::OP_ALTA, ['name' => $nombre]);

        if (RespuestaDeCargaIa::es_negativa($validado)) {

            return $validado;
        }

        return [
            'entidad'   => $declaracion['entidad'],
            'operacion' => Catalogo::OP_ALTA,
            'payload'   => PropuestaGenericaIaHelper::payload_de_alta($declaracion, $validado['payload']),
            'pedidos'   => $validado['pedidos'],
        ];
    }

    /**
     * Contrasta el nombre de subcategoría que anunció el modelo con el id que mandó (misión asistente-diario-20261213-b, N3).
     *
     *  - Sin id: la subcategoría que se llama así; si no existe, `faltan` con la lista (acá no se crea nada: crear es subcategoria_nueva).
     *  - Con id y un nombre que coincide con el de ese id (normalizado): se sigue con ese id, sin aviso.
     *  - Con id y un nombre que no coincide: si hay UNA del dueño con ese nombre se usa ésa y se devuelve el aviso; si no hay ninguna,
     *    `faltan` con la lista y sin tarjeta.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  int  $subcategoria_id  El id que mandó el modelo (0 si no mandó).
     * @param  string  $anunciada  El nombre que le anuncia a la persona.
     * @return array  ['subcategoria_id' => int, 'aviso' => string|null] o la respuesta negativa.
     */
    protected static function contrastar_subcategoria_anunciada(ContextoDeCargaIa $contexto, $subcategoria_id, $anunciada) {

        $subcategoria_id = (int) $subcategoria_id;

        $del_id = $subcategoria_id > 0
            ? ExpenseConcept::where('user_id', $contexto->owner_id)->where('id', $subcategoria_id)->with('expense_category')->first()
            : null;

        $existentes = self::subcategorias_que_se_llaman($contexto->owner_id, $anunciada);

        /*
         * Ronda 3 (revisión 2): primero lo EXACTO. Si alguna subcategoría se llama como lo anunciado (o «Categoría · Subcategoría») y el id es
         * una de ellas, el id vale. Si el id es otra, manda la exacta (con aviso), y con dos o más se pregunta. Recién sin ninguna exacta
         * vale el «contenido»: «IMPUESTOS» (id) está contenido en «IMPUESTOS MUNICIPALES», pero si ésa existe, es la que se nombró.
         */
        if (count($existentes)) {

            foreach ($existentes as $exacta) {

                if ((int) $exacta->id === $subcategoria_id) {

                    return ['subcategoria_id' => $subcategoria_id, 'aviso' => null];
                }
            }

        } elseif (!is_null($del_id) && self::contenido_en_lo_anunciado($del_id->name, $anunciada)) {

            // Ronda 2: sin exacta, el id vale si el nombre de su subcategoría está CONTENIDO en lo anunciado («Honorarios del contador»).
            return ['subcategoria_id' => $subcategoria_id, 'aviso' => null];
        }

        // Ronda 2: con DOS o más con ese nombre no se elige cualquiera: se pregunta cuál (con la categoría de cada una).
        if (count($existentes) > 1) {

            $opciones = [];

            foreach ($existentes as $concepto) {

                $opciones[] = [
                    'id'           => (int) $concepto->id,
                    'subcategoria' => (string) $concepto->name,
                    'categoria'    => is_null($concepto->expense_category) ? null : (string) $concepto->expense_category->name,
                ];
            }

            return RespuestaDeCargaIa::faltan(
                ['cuál de las subcategorías de gasto "' . $anunciada . '" (hay más de una con ese nombre)'],
                ['subcategorias' => $opciones]
            );
        }

        if (count($existentes) === 1) {

            $existente = $existentes[0];

            $aviso = null;

            if ($subcategoria_id > 0) {

                $aviso = 'Usé ' . OpcionesDeCargaIaHelper::nombre_de_subcategoria($existente) . ', la que nombraste: el id ' . $subcategoria_id
                    . (is_null($del_id) ? ' no es de ninguna subcategoría tuya' : ' era ' . OpcionesDeCargaIaHelper::nombre_de_subcategoria($del_id)) . '.';
            }

            return ['subcategoria_id' => (int) $existente->id, 'aviso' => $aviso];
        }

        // AA7 (asistente-diario-20261222): el texto es para el MODELO. Decía «nombraste…» y el modelo le contó al dueño que «el
        // sistema no reconoció el nombre que mandé».
        $falta = $subcategoria_id > 0
            ? 'qué subcategoría de gasto es: la subcategoría que anunciaste ("' . $anunciada . '") no coincide con el id ' . $subcategoria_id
                . (is_null($del_id) ? ', que no existe' : ', que es "' . $del_id->name . '"') . ': usá el id de la lista o subcategoria_nueva'
            : 'qué subcategoría de gasto es: no hay ninguna llamada "' . $anunciada . '"';

        return RespuestaDeCargaIa::faltan(
            [$falta],
            ['subcategorias' => OpcionesDeCargaIaHelper::subcategorias_de_gasto($contexto->owner_id, ''), 'si_no_esta' => self::SI_NO_ESTA]
        );
    }

    /**
     * Las palabras de un nombre para compararlo: normalizadas y sin los conectores («de», «del», «la»…).
     *
     * @param  string  $texto
     * @return array<int, string>
     */
    protected static function palabras_para_comparar($texto) {

        $palabras = [];

        foreach (explode(' ', self::normalizado($texto)) as $palabra) {

            if ($palabra !== '' && !in_array($palabra, ['de', 'del', 'la', 'las', 'el', 'los', 'y', 'e'], true)) {

                $palabras[] = $palabra;
            }
        }

        return $palabras;
    }

    /**
     * ¿Todas las palabras del nombre de la subcategoría están en lo anunciado? Cubre «Categoría · Subcategoría» y «del/de la».
     *
     * @param  string  $nombre
     * @param  string  $anunciada
     * @return bool
     */
    protected static function contenido_en_lo_anunciado($nombre, $anunciada) {

        $del_nombre = self::palabras_para_comparar($nombre);

        return count($del_nombre) > 0 && count(array_diff($del_nombre, self::palabras_para_comparar($anunciada))) === 0;
    }

    /**
     * TODAS las subcategorías del dueño que se llaman como lo anunciado: igual al nombre, o a «Categoría · Subcategoría» (sin conectores).
     *
     * @param  int  $owner_id
     * @param  string  $anunciada
     * @return array<int, \App\Models\ExpenseConcept>
     */
    protected static function subcategorias_que_se_llaman($owner_id, $anunciada) {

        $buscado = self::palabras_para_comparar($anunciada);

        if (!count($buscado)) {

            return [];
        }

        $encontradas = [];

        foreach (ExpenseConcept::where('user_id', (int) $owner_id)->with('expense_category')->get() as $concepto) {

            $nombre = self::palabras_para_comparar($concepto->name);

            $con_categoria = is_null($concepto->expense_category)
                ? $nombre
                : array_merge(self::palabras_para_comparar($concepto->expense_category->name), $nombre);

            if ($nombre === $buscado || $con_categoria === $buscado) {

                $encontradas[] = $concepto;
            }
        }

        return $encontradas;
    }

    /**
     * La subcategoría del dueño que ya se llama así (normalizado), o null.
     *
     * @param  int  $owner_id
     * @param  string  $nombre
     * @return \App\Models\ExpenseConcept|null
     */
    protected static function subcategoria_existente($owner_id, $nombre) {

        $buscado = self::normalizado($nombre);

        if ($buscado === '') {

            return null;
        }

        foreach (ExpenseConcept::where('user_id', (int) $owner_id)->with('expense_category')->get() as $concepto) {

            if (self::normalizado($concepto->name) === $buscado) {

                return $concepto;
            }
        }

        return null;
    }

    /**
     * Los nombres de las categorías de gasto del dueño, para ofrecerlas.
     *
     * @param  int  $owner_id
     * @return array<int, array{id: int, nombre: string}>
     */
    protected static function nombres_de_categorias($owner_id) {

        $opciones = [];

        foreach (ExpenseCategory::where('user_id', (int) $owner_id)->orderBy('name')->limit(50)->get(['id', 'name']) as $categoria) {

            $opciones[] = ['id' => (int) $categoria->id, 'nombre' => (string) $categoria->name];
        }

        return $opciones;
    }

    /**
     * Un nombre comparable: minúsculas, sin tildes ni puntuación (el normalizador de los proveedores, sin
     * sacar sufijos societarios).
     *
     * @param  string|null  $texto
     * @return string
     */
    protected static function normalizado($texto) {

        return ProveedorDeLaFacturaIaHelper::normalizar((string) $texto, false);
    }

    /**
     * El renglón «Subcategoría» de una nueva: «Impuesto al cheque (nueva, en la categoría nueva Gastos bancarios)».
     *
     * @param  array  $alta
     * @return string
     */
    protected static function nombre_de_la_nueva(array $alta) {

        return $alta['subcategoria'].' (nueva, en la categoría '.(is_null($alta['alta_categoria']) ? '' : 'nueva ').$alta['categoria'].')';
    }

    /**
     * Lo que se crea al confirmar, en palabras, para el aviso de la tarjeta.
     *
     * @param  array  $alta
     * @return string
     */
    protected static function que_se_crea(array $alta) {

        if (is_null($alta['alta_categoria'])) {

            return 'la subcategoría "'.$alta['subcategoria'].'" en "'.$alta['categoria'].'"';
        }

        return 'la categoría "'.$alta['categoria'].'" con la subcategoría "'.$alta['subcategoria'].'"';
    }

    /**
     * Crea (o reusa) la categoría y la subcategoría del alta encadenada, adentro de la transacción del
     * gasto: si después el gasto no se puede registrar, el rollback se lleva también las altas, y nunca
     * queda una categoría suelta de un gasto que no existe (lo que pasó en Ferre Total el 30/10).
     *
     * 🔴 Se vuelve a mirar si ya existen: entre la tarjeta y el sí alguien pudo crearlas desde la pantalla.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $alta
     * @return int  El id de la subcategoría.
     *
     * @throws AccionIaException
     */
    protected static function crear_lo_que_falta(ContextoDeCargaIa $contexto, array $alta) {

        $existente = self::subcategoria_existente($contexto->owner_id, $alta['subcategoria']);

        if (!is_null($existente)) {

            return (int) $existente->id;
        }

        $categoria_id = isset($alta['expense_category_id']) ? (int) $alta['expense_category_id'] : 0;

        if ($categoria_id <= 0) {

            foreach (ExpenseCategory::where('user_id', $contexto->owner_id)->get(['id', 'name']) as $fila) {

                if (self::normalizado($fila->name) === self::normalizado($alta['categoria'])) {

                    $categoria_id = (int) $fila->id;

                    break;
                }
            }
        }

        if ($categoria_id <= 0) {

            if (empty($alta['alta_categoria'])) {

                throw new AccionIaException(422, 'La categoría de gasto de la tarjeta ya no existe. Pedímelo de nuevo.');
            }

            $categoria_id = self::ejecutar_alta($contexto, $alta['alta_categoria'], ExpenseCategory::class);
        }

        $alta_concepto = $alta['alta_concepto'];
        $alta_concepto['payload']['expense_category_id'] = $categoria_id;
        $alta_concepto['pedidos']['expense_category_id'] = $categoria_id;

        return self::ejecutar_alta($contexto, $alta_concepto, ExpenseConcept::class);
    }

    /**
     * Ejecuta un alta del ABM genérico por EjecutorGenericoIaHelper (el controller de la pantalla) y
     * devuelve el id creado, verificado contra el dueño.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $datos_del_alta
     * @param  string  $modelo  Clase del modelo, para verificar el id.
     * @return int
     *
     * @throws AccionIaException
     */
    protected static function ejecutar_alta(ContextoDeCargaIa $contexto, array $datos_del_alta, $modelo) {

        /* Una tarjeta de alta "de mentira", sin guardar: el mismo camino que proponer_alta. */
        $accion = new AiMessageAction();
        $accion->tipo = AiMessageAction::TIPO_ALTA;
        $accion->datos = $datos_del_alta;

        $resultado = EjecutorGenericoIaHelper::ejecutar($contexto, $accion);

        $id = isset($resultado['id']) ? (int) $resultado['id'] : 0;

        if ($id <= 0 || !$modelo::where('user_id', $contexto->owner_id)->where('id', $id)->exists()) {

            throw new AccionIaException(422, 'No se pudo crear la categoría o la subcategoría del gasto. No se cargó nada.');
        }

        return $id;
    }

    /**
     * Registra el gasto de la tarjeta. Corre adentro de la transacción de EjecutorAccionesIaHelper,
     * autenticado como la persona que confirma.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiMessageAction  $accion
     * @param  callable  $num_expense_resolver  Controller::num('expenses'), resuelto adentro de la transacción.
     * @return array  resultado {texto, ruta}
     *
     * @throws AccionIaException  422 si la carga ya no se puede hacer.
     */
    static function ejecutar(ContextoDeCargaIa $contexto, AiMessageAction $accion, $num_expense_resolver) {

        if (!PermisosIaHelper::puede($contexto->persona, PermisosIaHelper::GASTOS)) {

            throw new AccionIaException(422, PermisosIaHelper::mensaje_sin_permiso('gastos'));
        }

        $datos = is_array($accion->datos) ? $accion->datos : [];

        $expense_concept_id = isset($datos['expense_concept_id']) ? (int) $datos['expense_concept_id'] : 0;

        // 30/10 #3: la categoría y/o subcategoría nuevas de la misma tarjeta, antes del gasto.
        if (!empty($datos['alta_de_subcategoria']) && is_array($datos['alta_de_subcategoria'])) {

            $expense_concept_id = self::crear_lo_que_falta($contexto, $datos['alta_de_subcategoria']);
        }

        if (!ExpenseConcept::where('user_id', $contexto->owner_id)->where('id', $expense_concept_id)->exists()) {

            throw new AccionIaException(422, 'La subcategoría de gasto de la tarjeta ya no existe. Pedímelo de nuevo.');
        }

        $payment_methods = isset($datos['payment_methods']) && is_array($datos['payment_methods']) ? $datos['payment_methods'] : [];

        // Mismo 422 que ExpenseController::store() para una caja que nunca se abrió.
        PagosIaHelper::verificar_para_ejecutar($contexto, $payment_methods, 'el gasto');

        $fecha = Carbon::createFromFormat('Y-m-d', $datos['fecha'])->startOfDay();
        $ahora = Carbon::now();

        /*
         * La hora del gasto: si la fecha es hoy, ahora; si es anterior, ese día con la hora actual
         * (el formulario de Gastos manda solo el día y el listado ordena por created_at).
         */
        $created_at = $fecha->gte($contexto->hoy)
            ? $ahora->format('Y-m-d H:i:s')
            : $fecha->format('Y-m-d').' '.$ahora->format('H:i:s');

        $gasto = ExpenseHelper::crear([
            'expense_concept_id' => $expense_concept_id,
            'amount'             => isset($datos['amount']) ? (float) $datos['amount'] : 0,
            'moneda_id'          => ExpenseHelper::normalizar_moneda_id(isset($datos['moneda_id']) ? $datos['moneda_id'] : null),
            'importe_iva'        => isset($datos['importe_iva']) ? (float) $datos['importe_iva'] : 0,
            'observations'       => isset($datos['observations']) ? $datos['observations'] : null,
            'created_at'         => $created_at,
            'payment_methods'    => $payment_methods,
        ], $contexto->owner_id, $num_expense_resolver);

        /*
         * `fecha` (Y-m-d) es el día que tiene que mostrar Gastos para que se vea el gasto: el
         * listado es por día (from-date) y un gasto con fecha anterior queda en ESE día, no en hoy.
         * La lee la SPA al tocar "Ver en Gastos" (ai_chat/refrescarPantallaDeLaAccion); es una
         * clave nueva y opcional: una SPA vieja la ignora, y una SPA nueva con una tarjeta vieja
         * (sin `fecha`) abre hoy (misión ver-en-del-asistente-refresca-destino, 10/10/2026).
         */
        return [
            'texto' => 'Gasto N° '.$gasto->num.' registrado',
            'ruta'  => [
                'name'   => 'expense',
                'params' => new \stdClass(),
                'texto'  => 'Ver en Gastos',
                'fecha'  => substr($created_at, 0, 10),
            ],
        ];
    }
}
