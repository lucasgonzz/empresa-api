<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Http\Controllers\Helpers\currentAcount\CurrentAcountCajaHelper;
use App\Models\Caja;
use App\Models\CurrentAcountPaymentMethod;
use Carbon\Carbon;

/**
 * Validación común de "cómo se pagó" para las tres cargas del asistente de IA que mueven plata: el
 * gasto, el pago de cuenta corriente y marcar hecha una tarea con gasto (misión
 * asistente-ia-acciones, §3.4 del plan).
 *
 * Lo que valida es lo mismo que la pantalla no deja pasar, con los criterios de
 * PaymentMethodsStep.vue que espeja OpcionesDeCargaIaHelper:
 *   - Cada fila con un método existente y usable (ni tarjeta de crédito, ni retención).
 *   - Una sola fila sin monto toma el total; varias filas tienen que traer monto y sumar el total.
 *   - 🔴 EL CHEQUE, DESDE EL 22/9/2026 (misión asistente-capacidades-y-hilos). Su fila lleva seis
 *     claves más —número, banco, las dos fechas, si es e-cheq y las notas— que lee
 *     `ChequeHelper::crear_cheque()`, y NO lleva caja: un cheque no mueve caja al cargarse, la
 *     plata se mueve recién cuando se lo cobra o se lo entrega. Ver fila_de_cheque() y
 *     validar_cheque(). 🔴 Lo que sigue siendo de la pantalla es ENDOSAR un cheque recibido
 *     (`cheque_id`), porque sus prevalidaciones viven en `CurrentAcountController::pago()` y el
 *     camino del asistente no pasa por ahí.
 *   - 🔴 CAJA OBLIGATORIA. Espejo de `hay_metodo_de_pago_sin_caja()` de
 *     src/mixins/metodos_de_pago_validacion.js (develop, misión agenda-ajustes-ux): si la cuenta
 *     tiene cajas, toda fila con monto necesita una caja; la que vino (tiene que estar entre las
 *     ofrecibles), la de por defecto, o se pregunta. Si la cuenta NO tiene ninguna caja, la fila va
 *     sin caja: PaymentMethodsStep.vue::show_caja_select() no dibuja el selector cuando
 *     `store.caja.models` está vacío, y ese store es CajaController@index (todas las cajas del
 *     dueño, abiertas o no), que es el universo de OpcionesDeCargaIaHelper::hay_cajas().
 *
 * Una fila con monto y sin caja no la rechaza el backend (solo loguea un warning), así que sin esta
 * validación la plata de esa fila no impacta en ninguna caja y el único rastro es un log.
 */
class PagosIaHelper {

    /**
     * Tolerancia para comparar la suma de los pagos con el total (centavos de redondeo).
     */
    const TOLERANCIA = 0.01;

    /**
     * Valida las filas de pago que mandó la IA y las devuelve con la forma completa que manda la
     * pantalla.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  mixed  $pagos  Input `pagos` de la herramienta: [{metodo_de_pago_id, monto?, caja_id?}].
     * @param  float  $total  Monto total de la carga.
     * @param  int  $moneda_id  Moneda de la carga (1 pesos, 2 dólares): filtra las cajas ofrecibles.
     * @param  bool  $criterio_de_gastos  true para el GASTO (misión asistente-diario-20261116, rama B, 30/10
     *                                    #3): la pantalla de Gastos NO exige caja (su modal solo valida que
     *                                    cada fila tenga método: expenses/modals/payment-methods/Index.vue
     *                                    no llama a hay_metodo_de_pago_sin_caja), así que la caja vacía
     *                                    es válida en un gasto. Sobre eso, el asistente decide así (es
     *                                    criterio del asistente, NO lo que hace la pantalla, que nunca
     *                                    elige sola): sin caja en la fila y sin caja por defecto, si UNA
     *                                    sola caja ofrecible acepta el método de la fila (mismo filtro
     *                                    que get_caja_options() de empresa-spa mixins/expense/cajas.js:
     *                                    una caja con métodos cargados acepta solo ésos, sin métodos
     *                                    acepta todos) se usa ésa y la tarjeta la nombra; con cajas pero
     *                                    NINGUNA ofrecible la fila va sin caja con el aviso, en vez de
     *                                    cortar con «abrila en Tesorería». Con varias se sigue
     *                                    preguntando: elegir una al azar movería la plata de otra caja.
     *                                    El pago y la tarea con gasto siguen como siempre.
     *                                    Misión asistente-diario-20261210 (K2), sólo con este criterio: una caja
     *                                    que no acepta el método es un error (antes se aceptaba en silencio), la
     *                                    caja que la persona nombró no se cambia por la de por defecto, y si el
     *                                    sistema eligió la de por defecto habiendo alternativas la tarjeta lo dice.
     * @param  string  $texto_de_la_persona  Último mensaje de la persona (opcional, al final por compatibilidad): sirve
     *                                       para detectar la caja que nombró. Sólo lo mira el criterio de Gastos.
     * @return array  ['ok' => true, 'filas' => [...], 'renglones' => [...], 'resumen' => string,
     *                'aviso_de_caja' => string|null], o la respuesta negativa de RespuestaDeCargaIa.
     */
    static function validar(ContextoDeCargaIa $contexto, $pagos, $total, $moneda_id, $criterio_de_gastos = false, $texto_de_la_persona = '') {

        $aviso_de_caja = null;

        $metodos = OpcionesDeCargaIaHelper::metodos_de_pago();

        $opciones_de_metodos = ['metodos_de_pago' => OpcionesDeCargaIaHelper::opciones_de_metodos($metodos)];

        if (!is_array($pagos) || !count($pagos)) {

            return RespuestaDeCargaIa::faltan(['cómo se pagó'], $opciones_de_metodos);
        }

        $filas = [];

        foreach (array_values($pagos) as $indice => $pago) {

            $pago = is_array($pago) ? $pago : [];

            $metodo_id = isset($pago['metodo_de_pago_id']) ? (int) $pago['metodo_de_pago_id'] : 0;

            if ($metodo_id <= 0) {

                return RespuestaDeCargaIa::faltan(['con qué método se hizo el pago '.($indice + 1)], $opciones_de_metodos);
            }

            $metodo = null;

            foreach ($metodos as $candidato) {

                if ((int) $candidato->id === $metodo_id) {

                    $metodo = $candidato;
                    break;
                }
            }

            if (is_null($metodo)) {

                return RespuestaDeCargaIa::error('No existe el método de pago con id '.$metodo_id.'.', $opciones_de_metodos);
            }

            $motivo = OpcionesDeCargaIaHelper::motivo_no_usable($metodo);

            if (!is_null($motivo)) {

                return RespuestaDeCargaIa::error($motivo, $opciones_de_metodos);
            }

            /*
             * El CHEQUE (misión asistente-capacidades-y-hilos, 22/9/2026): su fila lleva seis
             * claves más y NO lleva caja. Se valida acá, con la fila todavía en la mano, para que
             * el "faltan" nombre el método del que se está hablando.
             */
            $es_cheque = OpcionesDeCargaIaHelper::es_cheque($metodo);

            $cheque = null;

            if ($es_cheque) {

                if (isset($pago['caja_id']) && (int) $pago['caja_id'] > 0) {

                    return RespuestaDeCargaIa::error(
                        'Un cheque no entra a ninguna caja al cargarse: la plata se mueve recién cuando lo cobrás o lo entregás, desde la pantalla de Cheques. No me mandes caja para el cheque.'
                    );
                }

                $cheque = self::validar_cheque($contexto, EntradaDeCargaIa::valor($pago, 'cheque'), (string) $metodo->name);

                if (RespuestaDeCargaIa::es_negativa($cheque)) {

                    return $cheque;
                }
            }

            $filas[] = [
                'metodo'  => $metodo,
                'monto'   => array_key_exists('monto', $pago) ? $pago['monto'] : null,
                'caja_id' => isset($pago['caja_id']) ? (int) $pago['caja_id'] : 0,
                'caja'    => null,
                'cheque'  => $cheque,
            ];
        }

        // Una sola fila sin monto toma el total (es lo que hace el botón "completar" de la pantalla).
        if (count($filas) === 1 && self::vacio($filas[0]['monto'])) {

            $filas[0]['monto'] = $total;
        }

        $suma = 0;

        foreach ($filas as $fila) {

            if (self::vacio($fila['monto'])) {

                return RespuestaDeCargaIa::faltan(['cuánto se pagó con '.$fila['metodo']->name]);
            }

            if (!is_numeric($fila['monto']) || (float) $fila['monto'] <= 0) {

                return RespuestaDeCargaIa::error('El monto de cada pago tiene que ser un número mayor a 0.');
            }

            $suma += (float) $fila['monto'];
        }

        if (abs($suma - (float) $total) > self::TOLERANCIA) {

            return RespuestaDeCargaIa::error(
                'Los pagos suman '.FormatoIaHelper::monto($suma, $moneda_id).' y el total es '.FormatoIaHelper::monto($total, $moneda_id).': tienen que coincidir.'
            );
        }

        $calles = OpcionesDeCargaIaHelper::calles_de_sucursales($contexto->owner_id);

        $cajas = OpcionesDeCargaIaHelper::hay_cajas($contexto->owner_id) ? OpcionesDeCargaIaHelper::cajas_de_la_cuenta($contexto->owner_id) : [];
        $ofrecibles = count($cajas) ? OpcionesDeCargaIaHelper::cajas_ofrecibles($contexto, $moneda_id, $cajas) : [];

        /*
         * 🔴 Gasto con cajas pero ninguna abierta (30/10 #3, Ferre Total): la pantalla de Gastos lo deja
         * guardar sin caja, así que el asistente no le pide al dueño que abra una. La fila va sin caja
         * (el camino del `else` de abajo) y la tarjeta lo avisa. Una caja pedida que no se puede usar
         * sigue siendo un error: no se la cambia por "sin caja" en silencio.
         */
        $gasto_sin_caja_abierta = $criterio_de_gastos && count($cajas) && !count($ofrecibles);

        if ($gasto_sin_caja_abierta) {

            foreach ($filas as $fila) {

                if ($fila['caja_id'] > 0) {

                    return RespuestaDeCargaIa::error('La caja elegida para el pago con '.$fila['metodo']->name.' no está abierta: el gasto puede ir sin caja, o abrila en Tesorería.');
                }
            }

            $aviso_de_caja = 'No hay ninguna caja que puedas usar para este gasto: queda sin caja (no mueve ninguna caja), como cuando se carga desde Gastos sin elegir caja.';
        }

        if (count($cajas) && !$gasto_sin_caja_abierta) {

            if (!count($ofrecibles)) {

                return RespuestaDeCargaIa::error('No tenés ninguna caja abierta disponible, abrila en Tesorería.');
            }

            $opciones_de_cajas = [];

            foreach ($ofrecibles as $ofrecible) {

                $opciones_de_cajas[] = OpcionesDeCargaIaHelper::opcion_de_caja($ofrecible, $calles);
            }

            $faltan = [];

            /*
             * K2 (asistente-diario-20261210): la caja que la persona nombró en su último mensaje. Sólo en un gasto y con UNA
             * fila que no sea cheque (con varias filas no se sabe a cuál se refería: no se adivina).
             */
            $caja_nombrada = null;
            $filas_de_caja = 0;

            if ($criterio_de_gastos) {

                foreach ($filas as $fila) {

                    if (is_null($fila['cheque'])) {

                        $filas_de_caja++;
                    }
                }

                if ($filas_de_caja === 1) {

                    $caja_nombrada = self::caja_nombrada_por_la_persona((string) $texto_de_la_persona, $ofrecibles, $calles);
                }
            }

            foreach ($filas as $indice => $fila) {

                /*
                 * 🔴 EL CHEQUE NO PASA POR ACÁ. No mueve caja al cargarse, y la pantalla tampoco le
                 * dibuja el selector (`PaymentMethodsStep.vue::show_caja_select()`): pedirle una
                 * caja sería inventar un requisito que el sistema no tiene, y elegirle la de por
                 * defecto sería colgar el movimiento de una caja que no recibió nada.
                 */
                if (!is_null($fila['cheque'])) {

                    continue;
                }

                if ($fila['caja_id'] > 0) {

                    $caja = null;

                    foreach ($ofrecibles as $ofrecible) {

                        if ((int) $ofrecible->id === $fila['caja_id']) {

                            $caja = $ofrecible;
                            break;
                        }
                    }

                    if (is_null($caja)) {

                        return RespuestaDeCargaIa::error(
                            'La caja elegida para el pago con '.$fila['metodo']->name.' no está entre las que podés usar.',
                            ['cajas' => $opciones_de_cajas]
                        );
                    }

                    // K2: una caja que el modelo mandó explícita y no acepta el método ya no se acepta en silencio.
                    if ($criterio_de_gastos && !self::la_caja_acepta($caja, (int) $fila['metodo']->id)) {

                        return self::error_de_caja_que_no_acepta($caja, $fila['metodo'], $ofrecibles, $opciones_de_cajas, $calles);
                    }

                } else {

                    $caja = OpcionesDeCargaIaHelper::caja_por_defecto($contexto, $fila['metodo']->id, $moneda_id, $ofrecibles, $cajas);

                    /*
                     * 30/10 #3: en un gasto, con UNA sola caja que se puede usar PARA ESTE MÉTODO no
                     * hay nada que preguntar. Se usa ésa y el renglón de la tarjeta la nombra
                     * (" → Caja X"). Las cajas que no aceptan el método de la fila no cuentan (ver
                     * cajas_que_aceptan_el_metodo()).
                     */
                    if (is_null($caja) && $criterio_de_gastos) {

                        $para_el_metodo = self::cajas_que_aceptan_el_metodo($ofrecibles, (int) $fila['metodo']->id);

                        if (count($para_el_metodo) === 1) {

                            $caja = $para_el_metodo[0];
                        }
                    }

                    if (is_null($caja)) {

                        $faltan[] = 'a qué caja va el pago con '.$fila['metodo']->name;

                        continue;
                    }

                    // K2: la caja la eligió el sistema (la de por defecto): si había otra posible, la tarjeta lo dice.
                    if ($criterio_de_gastos) {

                        $aviso_por_defecto = self::aviso_de_caja_por_defecto($caja, $fila['metodo'], $ofrecibles, $calles);

                        if (!is_null($aviso_por_defecto)) {

                            $aviso_de_caja = is_null($aviso_de_caja) ? $aviso_por_defecto : $aviso_de_caja.' '.$aviso_por_defecto;
                        }
                    }
                }

                /*
                 * K2 (Ferre Total, 10/12/2026): la persona confirmó «MOSTRADOR 1 GALICIA TRANSFERENCIA» y la tarjeta salió con la caja
                 * por defecto del método (QR MERCADO PAGO) sin decirlo. Si la persona nombró una caja y la que se iba a usar es otra,
                 * es un error ANTES de armar la tarjeta: el modelo la vuelve a proponer con el caja_id que la persona eligió.
                 */
                if ($criterio_de_gastos && !is_null($caja_nombrada) && is_null($fila['cheque'])) {

                    if (!self::la_caja_acepta($caja_nombrada, (int) $fila['metodo']->id)) {

                        return self::error_de_caja_que_no_acepta($caja_nombrada, $fila['metodo'], $ofrecibles, $opciones_de_cajas, $calles);
                    }

                    if ((int) $caja_nombrada->id !== (int) $caja->id) {

                        return RespuestaDeCargaIa::error(
                            'La persona eligió la caja «'.OpcionesDeCargaIaHelper::nombre_de_caja($caja_nombrada, $calles).'» (caja_id '.(int) $caja_nombrada->id.') y la propuesta iba a «'
                            .OpcionesDeCargaIaHelper::nombre_de_caja($caja, $calles).'». Volvé a proponer con caja_id '.(int) $caja_nombrada->id.'.',
                            ['cajas' => $opciones_de_cajas]
                        );
                    }
                }

                $filas[$indice]['caja'] = $caja;
            }

            if (count($faltan)) {

                return RespuestaDeCargaIa::faltan($faltan, ['cajas' => $opciones_de_cajas]);
            }

        } else {

            foreach ($filas as $fila) {

                if ($fila['caja_id'] > 0) {

                    return RespuestaDeCargaIa::error('Esta cuenta no tiene ninguna caja creada: no me mandes caja.');
                }
            }
        }

        $datos = [];
        $renglones = [];
        $partes = [];

        foreach ($filas as $fila) {

            $caja = $fila['caja'];

            if (!is_null($fila['cheque'])) {

                $datos[] = self::fila_de_cheque($fila['metodo']->id, (float) $fila['monto'], $moneda_id, $fila['cheque']);

                $detalle = ' · N° '.$fila['cheque']['numero'].' de '.$fila['cheque']['banco']
                    .' · vence '.FormatoIaHelper::fecha_con_dia(Carbon::createFromFormat('Y-m-d', $fila['cheque']['fecha_pago'])->startOfDay())
                    // Misión agente-mejoras-uso-real: la emisión que no vino se dice, no se esconde.
                    .(!empty($fila['cheque']['emision_supuesta']) ? ' · emisión: sin informar' : '');

                $renglones[] = [
                    'etiqueta' => 'Cheque',
                    'valor'    => FormatoIaHelper::monto($fila['monto'], $moneda_id).$detalle,
                ];

                $partes[] = $fila['metodo']->name.' N° '.$fila['cheque']['numero'];

                continue;
            }

            $datos[] = self::fila_de_pantalla($fila['metodo']->id, (float) $fila['monto'], is_null($caja) ? 0 : (int) $caja->id, $moneda_id);

            $destino = is_null($caja) ? ' (sin caja)' : ' → '.OpcionesDeCargaIaHelper::nombre_de_caja($caja, $calles);

            $renglones[] = [
                'etiqueta' => 'Pago',
                'valor'    => $fila['metodo']->name.' · '.FormatoIaHelper::monto($fila['monto'], $moneda_id).$destino,
            ];

            $partes[] = $fila['metodo']->name.$destino;
        }

        return [
            'ok'        => true,
            'filas'     => $datos,
            'renglones' => $renglones,
            'resumen'   => implode(' + ', $partes),
            // 30/10 #3 (misión asistente-diario-20261116): solo el gasto, cuando va sin caja por no haber ninguna abierta.
            'aviso_de_caja' => $aviso_de_caja,
            // Misión agente-mejoras-uso-real: lo que la tarjeta tiene que marcar de los cheques (ver avisos_de_cheques()).
            'avisos_de_cheques'        => self::avisos_de_cheques($filas),
            'cheques_para_revisar'     => self::numeros_para_revisar($filas),
        ];
    }

    /**
     * Los números de cheque mínimos para que una tanda se considere "numerada a mano".
     */
    const CHEQUES_PARA_SOSPECHAR = 2;

    /** Hasta cuántos dígitos un número de cheque se considera "corto" (los impresos tienen 8). */
    const DIGITOS_DE_UN_NUMERO_CORTO = 4;

    /**
     * Lo que la tarjeta de un pago con cheques tiene que MARCAR porque no vino de la persona (misión
     * agente-mejoras-uso-real, 29/10/2026, revisión independiente).
     *
     * EL CASO REAL (CONV 23 de Ferre Total): un pago a Pinturas Sudamericanas con 5 e-cheq desde una
     * foto. El agente cargó los números 7, 8, 9, 10 y 11 —correlativos y de un dígito, cuando un cheque
     * impreso tiene 8— y la fecha de emisión de hoy en los cinco. Con la confianza en "directo" el pago se
     * registró en el acto y nadie lo vio. Desde acá:
     *
     *   - la fecha de emisión que NO vino queda vacía y se indica en la tarjeta;
     *   - los números CORTOS y CORRELATIVOS de una misma tanda se marcan como para revisar
     *     (numeros_para_revisar), y la propuesta los hace esperar el sí de la persona aunque el modo sea
     *     "directo". No se rechazan: los cheques de una misma chequera SÍ son correlativos (por eso
     *     también se mira que sean cortos), y el dato lo decide la persona, no esta cuenta.
     *
     * @param  array  $filas  Las filas ya validadas de validar().
     * @return array<int, string>
     */
    protected static function avisos_de_cheques(array $filas)
    {
        $avisos = [];

        $sin_emision = 0;

        foreach ($filas as $fila) {

            if (!is_null($fila['cheque']) && !empty($fila['cheque']['emision_supuesta'])) {
                $sin_emision++;
            }
        }

        if ($sin_emision > 0) {

            $avisos[] = $sin_emision === 1
                ? 'La fecha de emisión del cheque no vino: queda sin informar.'
                : 'La fecha de emisión de ' . $sin_emision . ' cheques no vino: queda sin informar.';
        }

        $para_revisar = self::numeros_para_revisar($filas);

        if (count($para_revisar)) {

            $avisos[] = 'Los números de cheque ' . self::lista_de_numeros($para_revisar) . ' son correlativos y muy cortos (un cheque impreso tiene 8 dígitos): '
                . 'confirmá que sean los que figuran en los cheques antes de cargar el pago.';
        }

        return $avisos;
    }

    /**
     * Los números de cheque de la tanda que parecen numerados a mano: al menos CHEQUES_PARA_SOSPECHAR
     * cheques, todos con números de hasta DIGITOS_DE_UN_NUMERO_CORTO dígitos y consecutivos entre sí
     * (en el orden en que vinieron, o al revés). Vacío si no hay sospecha.
     *
     * @param  array  $filas
     * @return array<int, string>
     */
    public static function numeros_para_revisar(array $filas)
    {
        $numeros = [];

        foreach ($filas as $fila) {

            if (!is_null($fila['cheque'])) {
                $numeros[] = trim((string) $fila['cheque']['numero']);
            }
        }

        if (count($numeros) < self::CHEQUES_PARA_SOSPECHAR) {

            return [];
        }

        foreach ($numeros as $numero) {

            if (!preg_match('/^\d{1,' . self::DIGITOS_DE_UN_NUMERO_CORTO . '}$/', $numero)) {

                return [];
            }
        }

        $suben = true;
        $bajan = true;

        for ($i = 1; $i < count($numeros); $i++) {

            if ((int) $numeros[$i] !== (int) $numeros[$i - 1] + 1) {
                $suben = false;
            }

            if ((int) $numeros[$i] !== (int) $numeros[$i - 1] - 1) {
                $bajan = false;
            }
        }

        return ($suben || $bajan) ? $numeros : [];
    }

    /**
     * "7, 8, 9, 10 y 11".
     *
     * @param  array<int, string>  $numeros
     * @return string
     */
    protected static function lista_de_numeros(array $numeros)
    {
        if (count($numeros) < 2) {

            return implode('', $numeros);
        }

        $ultimo = array_pop($numeros);

        return implode(', ', $numeros) . ' y ' . $ultimo;
    }

    /**
     * Revalida las filas de pago de una tarjeta al CONFIRMARLA, adentro de la transacción del
     * ejecutor y antes de escribir nada.
     *
     * Entre la propuesta y el clic pueden pasar horas: una caja se pudo borrar, un método de pago
     * también, y una caja nueva nunca abierta pudo haber quedado elegida. Los tres casos, si pasaran,
     * terminarían a mitad de camino (un método borrado se saltea en silencio en
     * PaymentMethodHelper::attach_payment_methods(); una caja sin apertura revienta en
     * MovimientoCajaHelper con parte de la carga ya escrita), así que se cortan acá con un 422 que
     * dice qué pasó. La prevalidación de cajas sin apertura es la misma que hacen las pantallas
     * (CurrentAcountCajaHelper::cajas_sin_apertura_en_payload()), con el texto de cada una.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  mixed  $payment_methods  Filas guardadas en `datos` de la tarjeta.
     * @param  string  $que  "el gasto" o "el pago", para el texto del 422 (el mismo que la pantalla).
     * @return void
     *
     * @throws AccionIaException
     */
    static function verificar_para_ejecutar(ContextoDeCargaIa $contexto, $payment_methods, $que) {

        $payment_methods = is_array($payment_methods) ? $payment_methods : [];

        foreach ($payment_methods as $fila) {

            $metodo_id = is_array($fila) && isset($fila['current_acount_payment_method_id']) ? (int) $fila['current_acount_payment_method_id'] : 0;

            if ($metodo_id <= 0 || !CurrentAcountPaymentMethod::where('id', $metodo_id)->exists()) {

                throw new AccionIaException(422, 'Uno de los métodos de pago de la tarjeta ya no existe. Pedímelo de nuevo.');
            }

            $caja_id = isset($fila['caja_id']) ? (int) $fila['caja_id'] : 0;

            if ($caja_id > 0 && !Caja::where('id', $caja_id)->where('user_id', $contexto->owner_id)->exists()) {

                throw new AccionIaException(422, 'Una de las cajas de la tarjeta ya no existe. Pedímelo de nuevo.');
            }
        }

        self::verificar_cajas_ofrecibles($contexto, $payment_methods);

        $sin_apertura = CurrentAcountCajaHelper::cajas_sin_apertura_en_payload($payment_methods);

        if (count($sin_apertura)) {

            throw new AccionIaException(
                422,
                'Las siguientes cajas nunca se abrieron: '.implode(', ', $sin_apertura).'. Hay que abrirlas para poder registrar '.$que.'.'
            );
        }
    }

    /**
     * 🔴 LA CAJA TIENE QUE SEGUIR SIENDO OFRECIBLE, NO SOLO TENER ALGUNA APERTURA.
     *
     * `cajas_sin_apertura_en_payload()` deja pasar a propósito una caja CERRADA que tenga aperturas
     * previas, y para la pantalla eso está bien: su desplegable nunca ofrece una caja cerrada
     * (`get_caja_options()` arranca con `filter(caja => caja.abierta)`), así que el caso no puede
     * darse desde ahí. Acá sí puede: la tarjeta se propone con la caja abierta y la persona la
     * confirma hasta 24 h después, con el cajero habiendo cerrado la caja en el medio. El movimiento
     * se colgaría de una apertura YA CERRADA y descuadraría ese arqueo, sin que nada lo avise.
     *
     * Se revalida contra el MISMO desplegable que se le ofreció (`cajas_ofrecibles`), no contra una
     * condición propia: eso cubre de una las otras tres cosas que podían cambiar entre la propuesta y
     * el clic y tampoco se revisaban — la sucursal de la caja, su moneda y quién la puede usar
     * (`caja_user`).
     *
     * La moneda sale de cada fila (`moneda_id`, que guarda `fila_de_pantalla()`), porque un pago
     * repartido puede tener una fila en pesos y otra en dólares y cada una tiene su propio universo
     * de cajas.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $payment_methods  Filas guardadas en `datos` de la tarjeta.
     * @return void
     *
     * @throws AccionIaException
     */
    protected static function verificar_cajas_ofrecibles(ContextoDeCargaIa $contexto, array $payment_methods) {

        /** Cajas de la cuenta, cargadas una sola vez (null = todavía no hizo falta). */
        $cajas = null;

        /** Calles de las sucursales, para nombrar las cajas igual que el desplegable. */
        $calles = [];

        /** Ofrecibles por moneda, para no recalcular el filtro en cada fila. */
        $ofrecibles_por_moneda = [];

        foreach ($payment_methods as $fila) {

            $caja_id = is_array($fila) && isset($fila['caja_id']) ? (int) $fila['caja_id'] : 0;

            // Una fila sin caja es válida (cuenta sin cajas): no hay nada que revalidar.
            if ($caja_id <= 0) {

                continue;
            }

            $moneda_id = is_array($fila) && isset($fila['moneda_id']) ? (int) $fila['moneda_id'] : 1;

            if (is_null($cajas)) {

                $cajas = OpcionesDeCargaIaHelper::cajas_de_la_cuenta($contexto->owner_id);
                $calles = OpcionesDeCargaIaHelper::calles_de_sucursales($contexto->owner_id);
            }

            if (!isset($ofrecibles_por_moneda[$moneda_id])) {

                $ofrecibles_por_moneda[$moneda_id] = OpcionesDeCargaIaHelper::cajas_ofrecibles($contexto, $moneda_id, $cajas);
            }

            $sigue_ofrecible = false;

            foreach ($ofrecibles_por_moneda[$moneda_id] as $ofrecible) {

                if ((int) $ofrecible->id === $caja_id) {

                    $sigue_ofrecible = true;
                    break;
                }
            }

            if ($sigue_ofrecible) {

                continue;
            }

            throw new AccionIaException(422, self::mensaje_de_caja_no_ofrecible($cajas, $ofrecibles_por_moneda[$moneda_id], $calles, $caja_id));
        }
    }

    /**
     * El 422 de una caja que salió del desplegable: la nombra y dice cuáles quedan, para que la
     * persona pueda pedir la carga de nuevo sin adivinar (el prompt obliga a repetir el motivo tal
     * cual, así que el texto es el que va a leer).
     *
     * @param  \Illuminate\Support\Collection  $cajas  Cajas de la cuenta.
     * @param  array  $ofrecibles  Las que el desplegable ofrece ahora para esa moneda.
     * @param  array<int,string>  $calles
     * @param  int  $caja_id  La que ya no se puede usar.
     * @return string
     */
    protected static function mensaje_de_caja_no_ofrecible($cajas, array $ofrecibles, array $calles, $caja_id) {

        $nombre = 'La caja de la tarjeta';

        foreach ($cajas as $candidata) {

            if ((int) $candidata->id === (int) $caja_id) {

                $nombre = OpcionesDeCargaIaHelper::nombre_de_caja($candidata, $calles);
                break;
            }
        }

        if (!count($ofrecibles)) {

            return $nombre.' ya no está disponible y no te queda ninguna otra: abrí una caja en Tesorería y pedímelo de nuevo.';
        }

        $nombres = [];

        foreach ($ofrecibles as $ofrecible) {

            $nombres[] = OpcionesDeCargaIaHelper::nombre_de_caja($ofrecible, $calles);
        }

        return $nombre.' ya no está disponible (la cerraron, cambió de sucursal o de moneda, o ya no la podés usar). '.
            'Ahora podés usar: '.implode(', ', $nombres).'. Pedímelo de nuevo con una de esas.';
    }

    /**
     * Una fila de pago con TODAS las claves que manda MultiPaymentMethods en la pantalla (la misma
     * forma que tests/Feature/Agenda/AgendaTestCase.php::fila_metodo_de_pago). Se arma completa y no
     * con las tres claves que usa el alta, porque la carga va por los mismos helpers que la pantalla
     * y esos helpers leen más claves de las que parece (moneda, cotización, cuota): ejecutar con un
     * payload que el front nunca manda es otra clase de error conocida.
     *
     * @param  int  $metodo_id
     * @param  float  $monto
     * @param  int  $caja_id  0 = sin caja.
     * @param  int  $moneda_id
     * @return array
     */
    static function fila_de_pantalla($metodo_id, $monto, $caja_id, $moneda_id) {

        return [
            'current_acount_payment_method_id'  => (int) $metodo_id,
            'amount'                            => (float) $monto,
            'caja_id'                           => (int) $caja_id,
            'moneda_id'                         => (int) $moneda_id,
            'cotizacion'                        => 0,
            'amount_cotizado'                   => 0,
            'cuota_id'                          => 0,
            'bank'                              => '',
            'payment_date'                      => '',
            'num'                               => '',
            'credit_card_id'                    => 0,
            'credit_card_payment_plan_id'       => 0,
        ];
    }

    /**
     * La fila de pantalla MÁS las claves del cheque (misión asistente-capacidades-y-hilos,
     * 22/9/2026).
     *
     * 🔴 SON EXACTAMENTE LAS QUE LEE `ChequeHelper::crear_cheque()` (`:58-129`), con sus nombres.
     * `fila_de_pantalla()` manda `bank`, `payment_date` y `num` —nombres viejos de otra época— que
     * `crear_cheque()` NO lee: si la fila de un cheque fuera solo ésa, el cheque se crearía con
     * número, banco y fechas en null y nadie se enteraría, porque todas las columnas de `cheques`
     * son nullable y el helper no valida nada.
     *
     * 🔴 Y EL `caja_id` VA EN 0 SIEMPRE. Un cheque no mueve caja al cargarse: la plata se mueve
     * recién con `PUT /cheque/cobrar` o `/pagar`, que el asistente NO llama. Es lo mismo que hace
     * la pantalla, que para este método no dibuja el selector de caja.
     *
     * ⚠️ SIN `cheque_id`, a propósito: ese campo ENDOSA un cheque recibido en vez de crear uno
     * nuevo, solo vale en un pago a proveedor o en un gasto, y tiene sus propias cinco
     * prevalidaciones (`ChequeHelper::problemas_de_endoso_en_payload()`) que el camino del
     * asistente NO ejecuta — porque no pasa por `CurrentAcountController::pago()`, va directo a
     * `CurrentAcountPagoAltaHelper::registrar()`. Endosar se sigue haciendo desde la pantalla.
     *
     * @param  int  $metodo_id
     * @param  float  $monto
     * @param  int  $moneda_id
     * @param  array  $cheque  numero, banco, fecha_emision, fecha_pago, es_echeq, notes.
     * @return array
     */
    static function fila_de_cheque($metodo_id, $monto, $moneda_id, array $cheque) {

        $fila = self::fila_de_pantalla($metodo_id, $monto, 0, $moneda_id);

        $fila['numero']          = $cheque['numero'];
        $fila['banco']           = $cheque['banco'];
        // 0 = sin banco del catálogo. `ChequeHelper::cheque_banco_id_de()` lo lee como null, y el
        // texto libre de `banco` queda igual: el catálogo se arma después con
        // proponer_unificar_bancos_de_cheques, que es la herramienta que existe para eso.
        $fila['cheque_banco_id'] = 0;
        $fila['fecha_emision']   = $cheque['fecha_emision'];
        $fila['fecha_pago']      = $cheque['fecha_pago'];
        $fila['es_echeq']        = $cheque['es_echeq'];
        $fila['notes']           = $cheque['notes'];

        return $fila;
    }

    /**
     * Valida los datos del cheque de una fila y los devuelve normalizados, o la respuesta negativa.
     *
     * Qué se pide y por qué: el NÚMERO y el BANCO son lo que identifica al cheque en la cartera (sin
     * ellos, la pantalla de Cheques muestra una fila en blanco que nadie puede reconciliar), y la
     * FECHA DE PAGO es el vencimiento: es el dato con el que el comercio decide si lo deposita, lo
     * endosa o lo espera. La fecha de emisión, si no la dicen, queda vacía.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  mixed  $cheque  El objeto `cheque` de la fila que mandó la IA.
     * @param  string  $nombre_del_metodo  Para el texto de lo que falta.
     * @return array  ['numero', 'banco', 'fecha_emision', 'fecha_pago', 'es_echeq', 'notes'] o la negativa.
     */
    static function validar_cheque(ContextoDeCargaIa $contexto, $cheque, $nombre_del_metodo) {

        $cheque = is_array($cheque) ? $cheque : [];

        $faltan = [];

        $numero = EntradaDeCargaIa::texto($cheque, 'numero');

        if ($numero === '') {

            $faltan[] = 'el número del cheque';
        }

        $banco = EntradaDeCargaIa::texto($cheque, 'banco');

        if ($banco === '') {

            $faltan[] = 'de qué banco es el cheque';
        }

        $fecha_pago = EntradaDeCargaIa::valor($cheque, 'fecha_pago');

        if (EntradaDeCargaIa::vacio($fecha_pago)) {

            $faltan[] = 'para qué fecha es el cheque (su vencimiento)';
        }

        if (count($faltan)) {

            return RespuestaDeCargaIa::faltan($faltan);
        }

        $fecha_pago = EntradaDeCargaIa::fecha($contexto, $fecha_pago);

        if (RespuestaDeCargaIa::es_negativa($fecha_pago)) {

            return $fecha_pago;
        }

        $fecha_emision = EntradaDeCargaIa::valor($cheque, 'fecha_emision');

        // La emisión desconocida se conserva vacía; no se deduce del vencimiento ni de hoy.
        $emision_supuesta = EntradaDeCargaIa::vacio($fecha_emision);

        if ($emision_supuesta) {

            $fecha_emision = null;

        } else {

            $fecha_emision = EntradaDeCargaIa::fecha($contexto, $fecha_emision);

            if (RespuestaDeCargaIa::es_negativa($fecha_emision)) {

                return $fecha_emision;
            }
        }

        if (!is_null($fecha_emision) && $fecha_pago->lt($fecha_emision)) {

            return RespuestaDeCargaIa::error(
                'El cheque no puede vencer antes de emitirse: decime bien la fecha de pago del cheque de '.$nombre_del_metodo.'.'
            );
        }

        $notas = EntradaDeCargaIa::texto($cheque, 'notes');

        return [
            'numero'        => mb_substr($numero, 0, 191),
            'banco'         => mb_substr($banco, 0, 191),
            'fecha_emision' => is_null($fecha_emision) ? null : $fecha_emision->format('Y-m-d'),
            'fecha_pago'    => $fecha_pago->format('Y-m-d'),
            'es_echeq'      => EntradaDeCargaIa::valor($cheque, 'es_echeq') ? 1 : 0,
            'notes'         => $notas === '' ? null : mb_substr($notas, 0, 500),
            // Solo para la tarjeta: fila_de_cheque() no la copia, así que no llega al backend.
            'emision_supuesta' => $emision_supuesta,
        ];
    }

    /**
     * @param  mixed  $valor
     * @return bool
     */
    /**
     * Las cajas que aceptan un método de pago, con el mismo filtro que get_caja_options() de empresa-spa
     * (mixins/expense/cajas.js): una caja con métodos cargados (`current_acount_payment_methods`) acepta
     * solo ésos; una sin ninguno cargado acepta todos (revisión de la rama B, misión
     * asistente-diario-20261116).
     *
     * @param  array  $cajas  Cajas ya ofrecibles (abiertas, de la sucursal, de la moneda, con acceso).
     * @param  int  $metodo_id
     * @return array
     */
    protected static function cajas_que_aceptan_el_metodo(array $cajas, $metodo_id) {

        $aceptan = [];

        foreach ($cajas as $caja) {

            $metodos = $caja->current_acount_payment_methods()->pluck('current_acount_payment_methods.id')->all();

            if (!count($metodos) || in_array((int) $metodo_id, array_map('intval', $metodos), true)) {

                $aceptan[] = $caja;
            }
        }

        return $aceptan;
    }

    /**
     * K2: ¿la caja acepta ese método de pago? Misma semántica que `cajas_que_aceptan_el_metodo()` (una caja sin métodos
     * cargados acepta todos).
     *
     * @param  \App\Models\Caja  $caja
     * @param  int  $metodo_id
     * @return bool
     */
    protected static function la_caja_acepta($caja, $metodo_id) {

        return count(self::cajas_que_aceptan_el_metodo([$caja], $metodo_id)) > 0;
    }

    /**
     * K2: el error «esta caja no acepta este método», con lo que acepta y qué cajas sí lo aceptan, y las cajas ofrecibles
     * con su forma de siempre (la misma que `consultar_opciones_de_carga`).
     *
     * @param  \App\Models\Caja  $caja  La caja que no lo acepta.
     * @param  \App\Models\CurrentAcountPaymentMethod  $metodo
     * @param  array  $ofrecibles  Cajas ofrecibles.
     * @param  array  $opciones_de_cajas  Opciones de caja ya armadas para la respuesta.
     * @param  array  $calles  calles_de_sucursales().
     * @return array  Respuesta de error de RespuestaDeCargaIa.
     */
    protected static function error_de_caja_que_no_acepta($caja, $metodo, array $ofrecibles, array $opciones_de_cajas, array $calles) {

        $acepta = OpcionesDeCargaIaHelper::metodos_que_acepta($caja);

        $nombres_que_si = [];

        foreach (self::cajas_que_aceptan_el_metodo($ofrecibles, (int) $metodo->id) as $que_si) {

            $nombres_que_si[] = '«'.OpcionesDeCargaIaHelper::nombre_de_caja($que_si, $calles).'» (caja_id '.(int) $que_si->id.')';
        }

        return RespuestaDeCargaIa::error(
            'La caja «'.OpcionesDeCargaIaHelper::nombre_de_caja($caja, $calles).'» no acepta '.$metodo->name.' (acepta: '.(is_array($acepta) ? implode(', ', $acepta) : 'todos los métodos').').'
            .(count($nombres_que_si) ? ' Las que aceptan '.$metodo->name.': '.implode(', ', $nombres_que_si).'.' : ''),
            ['cajas' => $opciones_de_cajas]
        );
    }

    /**
     * K2: el aviso de la tarjeta cuando la caja la eligió el SISTEMA (la de por defecto del método) y había al menos otra caja
     * ofrecible que acepta el método. Sin alternativa no hay nada que avisar (null). El renglón Pago no cambia de formato.
     *
     * @param  \App\Models\Caja  $caja  La caja por defecto resuelta.
     * @param  \App\Models\CurrentAcountPaymentMethod  $metodo
     * @param  array  $ofrecibles  Cajas ofrecibles.
     * @param  array  $calles  calles_de_sucursales().
     * @return string|null
     */
    protected static function aviso_de_caja_por_defecto($caja, $metodo, array $ofrecibles, array $calles) {

        $hay_alternativa = false;

        foreach (self::cajas_que_aceptan_el_metodo($ofrecibles, (int) $metodo->id) as $candidata) {

            if ((int) $candidata->id !== (int) $caja->id) {

                $hay_alternativa = true;
            }
        }

        if (!$hay_alternativa) {

            return null;
        }

        return 'La caja la eligió el sistema: '.$metodo->name.' va a «'.OpcionesDeCargaIaHelper::nombre_de_caja($caja, $calles)
            .'» (su caja por defecto). Si es otra, decímelo antes de confirmar.';
    }

    /**
     * K2: la caja ofrecible cuyo nombre completo aparece en el texto de la persona, o null si no aparece ninguna o es ambiguo.
     *
     * Se compara sin acentos, sin mayúsculas y con la puntuación y los espacios colapsados, buscando el nombre COMPLETO (con
     * bordes de palabra). Si aparecen varios nombres, gana el más largo (un nombre contenido en otro es el mismo pedido); dos
     * nombres distintos que no se contienen, o dos cajas con el mismo nombre, son ambiguos y no se aplica nada.
     *
     * @param  string  $texto
     * @param  array  $ofrecibles  Cajas ofrecibles.
     * @param  array  $calles  calles_de_sucursales().
     * @return \App\Models\Caja|null
     */
    protected static function caja_nombrada_por_la_persona($texto, array $ofrecibles, array $calles) {

        $texto_normalizado = ' '.self::normalizar_para_comparar($texto).' ';

        if (trim($texto_normalizado) === '') {

            return null;
        }

        // Candidatas que aparecen: [caja, nombre normalizado].
        $encontradas = [];

        foreach ($ofrecibles as $caja) {

            $variantes = [self::normalizar_para_comparar((string) $caja->name), self::normalizar_para_comparar(OpcionesDeCargaIaHelper::nombre_de_caja($caja, $calles))];

            foreach ($variantes as $nombre) {

                if ($nombre !== '' && strpos($texto_normalizado, ' '.$nombre.' ') !== false) {

                    $encontradas[] = ['caja' => $caja, 'nombre' => $nombre];
                    break;
                }
            }
        }

        if (!count($encontradas)) {

            return null;
        }

        // La de nombre más largo.
        usort($encontradas, function ($a, $b) {

            return strlen($b['nombre']) <=> strlen($a['nombre']);
        });

        $ganadora = $encontradas[0];

        foreach ($encontradas as $otra) {

            if ((int) $otra['caja']->id === (int) $ganadora['caja']->id) {

                continue;
            }

            // Otra caja cuyo nombre no está contenido en el de la ganadora (o es idéntico): ambiguo.
            if (strpos(' '.$ganadora['nombre'].' ', ' '.$otra['nombre'].' ') === false || $otra['nombre'] === $ganadora['nombre']) {

                return null;
            }
        }

        return $ganadora['caja'];
    }

    /**
     * K2: texto en minúsculas, sin acentos, con todo lo que no sea letra o número convertido en un espacio y sin espacios dobles.
     *
     * @param  string  $texto
     * @return string
     */
    protected static function normalizar_para_comparar($texto) {

        $ascii = strtolower(\Illuminate\Support\Str::ascii((string) $texto));

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $ascii));
    }

    protected static function vacio($valor) {

        return is_null($valor) || $valor === '';
    }
}
