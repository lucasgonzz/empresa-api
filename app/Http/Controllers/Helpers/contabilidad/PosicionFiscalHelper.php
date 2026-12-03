<?php

namespace App\Http\Controllers\Helpers\contabilidad;

use App\Models\SaleTax;

/**
 * Posición fiscal del período: IVA, IIBB y pagos a cuenta de Ganancias (Grupo 225, Prompt 02).
 *
 * Le dice al negocio cuánto impuesto le va a tocar pagar, con los renglones separados como los pide
 * la DDJJ (nunca pre-neteados): un contador necesita ver cada línea, no un número final solo.
 *
 * Los campos fiscales (`percepcion_iva`, `percepcion_iibb`, `retencion_iva`, `retencion_iibb`,
 * `retencion_ganancias` en `provider_order_afip_tickets`) ya existen desde la migración de
 * 2026-02-25 y los clientes ya los cargan, pero hasta este prompt eran puramente informativos:
 * nunca se conectaron a nada. Este prompt los conecta del lado de REPORTES. Lo que queda pendiente
 * para el Grupo D es el otro lado (que la percepción sume a la deuda con el proveedor en su cuenta
 * corriente) — NO se toca acá.
 *
 * 🔴 Cero queries propias: este helper consume EXCLUSIVAMENTE `ContabilidadRepository`, mismo
 * contrato que `EstadoResultadosHelper` (prompt 01).
 *
 * 🔴 Cero `auth()` / `Auth::` / `request()` / sesión global: igual que `EstadoResultadosHelper`,
 * este helper puede terminar consumido por procesos sin sesión HTTP (crons). Todos los métodos
 * reciben `$user_id` como primer parámetro explícito. El controller es el único que puede leer
 * `auth()->user()`, y lo hace para pasarle el id acá.
 *
 * 🔴 Sin COTIZACIÓN: a diferencia de `EstadoResultadosHelper::estado_resultados()`, ningún método de
 * acá convierte importes con una cotización. Todos los renglones (IVA débito, IVA crédito,
 * percepciones, retenciones, IIBB determinado) ya vienen en pesos, porque los impuestos se liquidan
 * en pesos sobre toda la operación. Combinarlos con una cotización los infla por error (bug real que
 * ya hizo fallar tres veces al prompt 01 de este mismo grupo).
 *
 * Misión iva-posicion-fiscal-pv: la posición de IVA SÍ acepta dos filtros fiscales opcionales
 * (`$filtros_fiscales`): la MONEDA DE LA OPERACIÓN (pesos / dólares / consolidado: solo selecciona qué
 * operaciones entran, los importes siguen siendo los declarados en pesos) y el PUNTO DE VENTA de ARCA
 * (solo afecta IVA débito y notas de crédito: compras, percepciones y retenciones no tienen punto de
 * venta). IIBB, Ganancias y otras retenciones NO reciben filtros: el pedido era "la información del IVA".
 */
class PosicionFiscalHelper
{
    /**
     * Posición de IVA del período: débito de ventas menos crédito de compras/gastos, menos
     * percepciones y retenciones de IVA sufridas como comprador (créditos fiscales recuperables,
     * renglones separados, nunca neteados de entrada).
     *
     * Fórmula:
     *   IVA débito − IVA de notas de crédito emitidas − IVA crédito − Percepciones de IVA sufridas
     *   − Retenciones de IVA sufridas
     *   = IVA estimado a pagar (o a favor, si el resultado es negativo)
     *
     * Ambas puntas (débito y crédito) ya filtran por fecha de EMISION del comprobante
     * (`ContabilidadRepository::iva_debito()`/`iva_credito()`), consistencia resuelta por el grupo
     * 224 — este método no vuelve a tocar esa lógica, solo la consume.
     *
     * 🔴 Con `punto_venta` en `$filtros_fiscales` NO hay saldo (`saldo` y `tipo` en null): el débito sería
     * el de UN punto de venta contra un crédito de TODO el negocio (las compras no tienen punto de
     * venta), y ese número no existe en ninguna declaración. En su lugar va `debito_neto_punto_venta`
     * (débito − notas de crédito de ese punto de venta). Sin punto de venta todo es como siempre y
     * `debito_neto_punto_venta` es null. `alcance` le dice a la pantalla qué renglones dependen del punto
     * de venta y cuáles son "del negocio".
     *
     * @param  int $user_id Owner dueño del reporte (nunca el usuario de sesión).
     * @param  string $desde Fecha de inicio del período (Y-m-d), inclusive.
     * @param  string $hasta Fecha de fin del período (Y-m-d), inclusive.
     * @param  array $filtros_fiscales Opcional: `moneda_operacion` (null consolidado | 1 pesos | 2 dólares),
     *                                 `punto_venta` (int) y `cuit` (11 dígitos). Vacío = todo, como antes.
     * @return array{iva_debito: float, iva_notas_credito: float, notas_credito_sin_medir: int,
     *               iva_credito: float, percepcion_iva_sufrida: float, retencion_iva_sufrida: float,
     *               saldo: float|null, tipo: string|null, debito_neto_punto_venta: float|null,
     *               comprobantes_sin_iva: int, total_facturado: float, total_notas_credito: float,
     *               facturado_neto: float, alcance: array}
     */
    public static function posicion_iva($user_id, $desde, $hasta, $filtros_fiscales = [])
    {
        // Renglones separados, cada uno de una fuente única del repository (regla del prompt: la
        // DDJJ necesita cada línea discriminada, no un neto).
        $iva_debito = ContabilidadRepository::iva_debito($user_id, $desde, $hasta, $filtros_fiscales);

        /*
         * Debito fiscal cancelado. Una nota de credito facturada ante ARCA sobre una venta que ya
         * se habia facturado devuelve ese IVA: el comercio ya no lo debe. Va como renglon aparte y
         * no pre-neteado del debito porque la DDJJ los pide discriminados (misma regla que el resto
         * de los renglones de este helper).
         *
         * No hay riesgo de doble conteo con `iva_debito`: el afip_ticket de una NC nace sin
         * `sale_id` (AfipNotaCreditoHelper::create_afip_ticket()), asi que el `join sales` de
         * `query_iva_debito()` lo descarta.
         */
        $iva_notas_credito = ContabilidadRepository::iva_notas_credito($user_id, $desde, $hasta, $filtros_fiscales);

        /*
         * Cuantas notas de credito emitidas todavia no tienen el IVA medido, para que la UI pueda
         * decir "no lo se todavia" en vez de mostrar un cero que parece un dato.
         *
         * Sin esto, el dia del despliegue el renglon de arriba da $0 para todo el historico —el IVA
         * de las notas de credito no se persistio hasta el 1/9/2026— y ese cero es visualmente
         * identico al de un mes sin ninguna devolucion. La diferencia entre los dos es el impuesto
         * que el comercio paga de mas, asi que no puede quedar librada a que alguien se acuerde de
         * correr el backfill.
         */
        $notas_credito_sin_medir = ContabilidadRepository::notas_credito_sin_medir($user_id, $desde, $hasta, $filtros_fiscales);

        $iva_credito = ContabilidadRepository::iva_credito($user_id, $desde, $hasta, $filtros_fiscales);

        $percepciones = ContabilidadRepository::percepciones_sufridas($user_id, $desde, $hasta, $filtros_fiscales);
        $retenciones = ContabilidadRepository::retenciones_sufridas($user_id, $desde, $hasta, $filtros_fiscales);

        $percepcion_iva_sufrida = $percepciones['iva'];
        $retencion_iva_sufrida = $retenciones['iva'];

        // Lo facturado, con IVA o sin él (una factura C no suma IVA débito pero sí facturación), y cuántos
        // comprobantes no discriminan IVA, para que un IVA débito en cero se pueda explicar en pantalla.
        $total_facturado = ContabilidadRepository::total_facturado($user_id, $desde, $hasta, $filtros_fiscales);
        $total_notas_credito = ContabilidadRepository::total_notas_credito_emitidas($user_id, $desde, $hasta, $filtros_fiscales);
        $comprobantes_sin_iva = ContabilidadRepository::comprobantes_sin_iva($user_id, $desde, $hasta, $filtros_fiscales);

        // ¿Hay un punto de venta elegido? Entonces el débito y las notas de crédito son de ese punto
        // de venta y lo demás del negocio entero.
        $hay_punto_de_venta = self::hay_punto_de_venta($filtros_fiscales);

        $alcance_debito = $hay_punto_de_venta ? 'punto_venta' : 'negocio';

        $alcance = [
            'iva_debito'             => $alcance_debito,
            'iva_notas_credito'      => $alcance_debito,
            'iva_credito'            => 'negocio',
            'percepcion_iva_sufrida' => 'negocio',
            'retencion_iva_sufrida'  => 'negocio',
        ];

        if ($hay_punto_de_venta) {

            // Sin saldo: ver el PHPDoc del método.
            $saldo_normalizado = [null, null];
            $debito_neto_punto_venta = $iva_debito - $iva_notas_credito;

        } else {

            // Saldo final: positivo = a pagar, negativo = a favor del contribuyente. El signo se
            // normaliza recién al armar la respuesta (self::signo_y_monto), acá se deja crudo.
            $saldo = $iva_debito - $iva_notas_credito - $iva_credito - $percepcion_iva_sufrida - $retencion_iva_sufrida;

            $saldo_normalizado = self::signo_y_monto($saldo);
            $debito_neto_punto_venta = null;
        }

        list($monto, $tipo) = $saldo_normalizado;

        return [
            'iva_debito'              => $iva_debito,
            'iva_notas_credito'       => $iva_notas_credito,
            'notas_credito_sin_medir' => $notas_credito_sin_medir,
            'iva_credito'             => $iva_credito,
            'percepcion_iva_sufrida'  => $percepcion_iva_sufrida,
            'retencion_iva_sufrida'   => $retencion_iva_sufrida,
            'saldo'                   => $monto,
            'tipo'                    => $tipo,
            'debito_neto_punto_venta' => $debito_neto_punto_venta,
            'comprobantes_sin_iva'    => $comprobantes_sin_iva,
            'total_facturado'         => $total_facturado,
            'total_notas_credito'     => $total_notas_credito,
            'facturado_neto'          => $total_facturado - $total_notas_credito,
            'alcance'                 => $alcance,
        ];
    }

    /**
     * Resuelve los parámetros fiscales que llegan del request (`moneda`, `punto_venta`, `cuit`) a lo
     * que entiende el repository, validándolos con mensajes en castellano.
     *
     * Vive acá y no en el controller porque es lógica de negocio (qué es un parámetro válido) que
     * comparten `PosicionFiscalController` y `ReporteDetalleController`, y es cron-safe: recibe valores
     * planos, nunca el request ni la sesión. No usa `$request->validate()` (razón documentada en
     * `RangoFechasReporteHelper`): el mensaje es de negocio y la respuesta lleva `errors` con el formato de
     * Laravel para que el interceptor de la SPA la reconozca.
     *
     * Reglas: `moneda` ausente o vacía = `consolidado` (lo que se ve hoy); `punto_venta` es un entero
     * positivo; `cuit` son 11 dígitos (se aceptan guiones, puntos y espacios). `cuit` sin `punto_venta`
     * se acepta (filtra por emisor).
     *
     * @param  mixed $moneda `pesos` | `dolares` | `consolidado` | null.
     * @param  mixed $punto_venta Número de punto de venta o null/vacío.
     * @param  mixed $cuit CUIT del emisor o null/vacío.
     * @return array{error: array{campo: string, mensaje: string}|null, filtros_fiscales: array, filtros: array}
     *         `error` es null si todo es válido. `filtros_fiscales` es lo que se le pasa al repository;
     *         `filtros` es lo que la respuesta informa como aplicado (`moneda`, `punto_venta`, `cuit`).
     */
    public static function resolver_filtros_fiscales($moneda, $punto_venta, $cuit)
    {
        $resultado = [
            'error'            => null,
            'filtros_fiscales' => [],
            'filtros'          => ['moneda' => 'consolidado', 'punto_venta' => null, 'cuit' => null],
        ];

        $moneda = (is_null($moneda) || $moneda === '') ? 'consolidado' : $moneda;

        if (!is_string($moneda) || !in_array($moneda, ['pesos', 'dolares', 'consolidado'], true)) {

            $resultado['error'] = [
                'campo'   => 'moneda',
                'mensaje' => 'La moneda no es válida. Elegí Pesos, Dólares o Consolidado.',
            ];

            return $resultado;
        }

        $resultado['filtros']['moneda'] = $moneda;

        if ($moneda === 'pesos') {
            $resultado['filtros_fiscales']['moneda_operacion'] = 1;
        } elseif ($moneda === 'dolares') {
            $resultado['filtros_fiscales']['moneda_operacion'] = 2;
        }

        if (!is_null($punto_venta) && $punto_venta !== '') {

            if (!is_scalar($punto_venta) || !preg_match('/^\d{1,5}$/', trim((string) $punto_venta)) || (int) $punto_venta <= 0) {

                $resultado['error'] = [
                    'campo'   => 'punto_venta',
                    'mensaje' => 'El punto de venta no es válido. Elegilo de la lista de puntos de venta.',
                ];

                return $resultado;
            }

            $resultado['filtros']['punto_venta'] = (int) $punto_venta;
            $resultado['filtros_fiscales']['punto_venta'] = (int) $punto_venta;
        }

        if (!is_null($cuit) && $cuit !== '') {

            $solo_digitos = is_scalar($cuit) ? preg_replace('/[\s\-\.]/', '', (string) $cuit) : '';

            if (!preg_match('/^\d{11}$/', $solo_digitos)) {

                $resultado['error'] = [
                    'campo'   => 'cuit',
                    'mensaje' => 'El CUIT del punto de venta no es válido: tiene que tener 11 dígitos.',
                ];

                return $resultado;
            }

            $resultado['filtros']['cuit'] = $solo_digitos;
            $resultado['filtros_fiscales']['cuit'] = $solo_digitos;
        }

        return $resultado;
    }

    /**
     * Puntos de venta del negocio para la barra de la pantalla (ver
     * `ContabilidadRepository::puntos_de_venta_del_negocio()`).
     *
     * @param  int $user_id Owner dueño del reporte.
     * @return array<int, array{clave: string, cuit: string, punto_venta: int, nombre: string|null, etiqueta: string, configurado: bool}>
     */
    public static function puntos_de_venta($user_id)
    {
        return ContabilidadRepository::puntos_de_venta_del_negocio($user_id);
    }

    /**
     * ¿Los filtros incluyen un punto de venta puntual?
     *
     * @param  array $filtros_fiscales
     * @return bool
     */
    private static function hay_punto_de_venta($filtros_fiscales)
    {
        return isset($filtros_fiscales['punto_venta']) && $filtros_fiscales['punto_venta'] !== '';
    }

    /**
     * Posición de IIBB del período: impuesto determinado sobre las ventas menos percepciones y
     * retenciones de IIBB sufridas como comprador.
     *
     * Fórmula:
     *   IIBB determinado − Percepciones de IIBB sufridas − Retenciones de IIBB sufridas
     *   = Saldo IIBB (a pagar o a favor)
     *
     * Si el negocio no tiene `sale_taxes` activos configurados, el IIBB determinado es 0 y se
     * devuelve `iibb_configurado: false`, para que la UI pueda explicarlo en vez de mostrar ceros
     * sin contexto (regla 05 del prompt).
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @return array{iibb_determinado: float, percepcion_iibb_sufrida: float,
     *               retencion_iibb_sufrida: float, saldo: float, tipo: string,
     *               iibb_configurado: bool}
     */
    public static function posicion_iibb($user_id, $desde, $hasta)
    {
        // El negocio tiene sale_taxes activos configurados: si no, iibb_determinado() ya devuelve 0
        // por su cuenta, pero acá se necesita el flag explícito para que la UI no muestre ceros sin
        // explicación (regla 05 del prompt).
        $iibb_configurado = SaleTax::where('user_id', $user_id)->where('activo', 1)->exists();

        $iibb_determinado = ContabilidadRepository::iibb_determinado($user_id, $desde, $hasta);

        $percepciones = ContabilidadRepository::percepciones_sufridas($user_id, $desde, $hasta);
        $retenciones = ContabilidadRepository::retenciones_sufridas($user_id, $desde, $hasta);

        $percepcion_iibb_sufrida = $percepciones['iibb'];
        $retencion_iibb_sufrida = $retenciones['iibb'];

        $saldo = $iibb_determinado - $percepcion_iibb_sufrida - $retencion_iibb_sufrida;

        list($monto, $tipo) = self::signo_y_monto($saldo);

        return [
            'iibb_determinado'        => $iibb_determinado,
            'percepcion_iibb_sufrida' => $percepcion_iibb_sufrida,
            'retencion_iibb_sufrida'  => $retencion_iibb_sufrida,
            'saldo'                   => $monto,
            'tipo'                    => $tipo,
            'iibb_configurado'        => $iibb_configurado,
        ];
    }

    /**
     * Pagos a cuenta de Ganancias del período: acumulador puramente informativo de las retenciones
     * de Ganancias sufridas como comprador. No calcula el impuesto (eso lo hace el contador); solo
     * entrega el total de pagos a cuenta ya efectuados.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @return array{retencion_ganancias_sufrida: float}
     */
    public static function pagos_a_cuenta_ganancias($user_id, $desde, $hasta)
    {
        $retenciones = ContabilidadRepository::retenciones_sufridas($user_id, $desde, $hasta);

        return [
            'retencion_ganancias_sufrida' => $retenciones['ganancias'],
        ];
    }

    /**
     * Otras retenciones sufridas del período: las de los impuestos propios del comercio
     * (`imp_<id>`, misión retenciones-abm-impuestos, 8/10/2026), un renglón por impuesto.
     *
     * 🔴 SON PURAMENTE INFORMATIVAS, igual que los pagos a cuenta de Ganancias, y NO restan contra
     * ningún saldo: ni posicion_iva() ni posicion_iibb() ni pagos_a_cuenta_ganancias() las miran.
     * Existen para que el comercio vea cuánto le retuvieron de SUSS (o lo que haya dado de alta) sin
     * que eso toque lo que declara de IVA o de IIBB.
     *
     * @param  int $user_id
     * @param  string $desde
     * @param  string $hasta
     * @return array<int, array{impuesto: string, nombre: string, monto: float}> Vacío si no hay.
     */
    public static function otras_retenciones($user_id, $desde, $hasta)
    {
        $retenciones = ContabilidadRepository::retenciones_sufridas($user_id, $desde, $hasta);

        return $retenciones['otros_detalle'];
    }

    /**
     * Normaliza el signo de un saldo fiscal: cuando el resultado da negativo (más crédito/pago a
     * cuenta que débito/impuesto determinado), es un saldo A FAVOR del contribuyente, no una deuda
     * (regla 03 del prompt). Devuelve siempre el monto en valor absoluto más el tipo explícito, para
     * que la UI no tenga que inferirlo del signo.
     *
     * @param  float $saldo Puede venir positivo o negativo.
     * @return array{0: float, 1: string} [monto (siempre positivo), tipo ('a_pagar'|'a_favor')]
     */
    private static function signo_y_monto($saldo)
    {
        if ($saldo < 0) {
            return [abs($saldo), 'a_favor'];
        }

        return [$saldo, 'a_pagar'];
    }
}
