<?php

namespace App\Http\Controllers\Helpers\sale;

use App\Http\Controllers\Helpers\Afip\AfipImportesResolver;
use App\Http\Controllers\Helpers\AfipHelper;
use App\Http\Controllers\Helpers\puntos\PuntosCanjeHelper;
use App\Models\AfipInformation;
use App\Models\AfipSelectedPaymentMethod;
use App\Models\AfipTipoComprobante;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Previsualización fiscal de una Factura A mientras se carga en Vender (misión soporte-t205-m75, ticket #205).
 *
 * Recibe el BORRADOR de la venta y devuelve el subtotal sin IVA, el IVA por alícuota y el total con IVA que
 * saldrían en la factura. El número no se replica: sale del MISMO código de la emisión
 * (`AfipHelper::getImportes()` en modo emisión, es decir sin tolerar alícuotas desconocidas) aplicado a una
 * venta armada en memoria por `DraftSaleForFiscalPreview`. No guarda nada, no emite y no consulta a ARCA.
 *
 * Cada salida temprana es un estado del contrato (`.mision/PLAN.md` §2.4):
 *   ok | vacio | faltan_datos | no_disponible  (HTTP 200, con `importes` null salvo `ok`)
 *   opcion_apagada (403) | datos_invalidos (422).
 * Toda respuesta devuelve la `secuencia` recibida, para que la pantalla descarte respuestas viejas.
 */
class SaleFiscalPreviewHelper
{
    /** Códigos de ARCA de Factura A y de Factura de Crédito Electrónica MiPyMEs A. */
    const CODIGOS_FACTURA_A = [1, 201];

    /** Nombre de la condición de IVA del emisor que discrimina IVA por alícuota. */
    const CONDICION_RESPONSABLE_INSCRIPTO = 'Responsable inscripto';

    /** Texto de pantalla cuando el cálculo falla por algo que no se puede explicar mejor. */
    const MENSAJE_CALCULO_GENERICO = 'No se pudo calcular el IVA con los datos de esta venta.';

    /**
     * Calcula la previsualización de un borrador.
     *
     * @param  \Illuminate\Http\Request  $request  Borrador (ver contrato en el PLAN §2.4).
     * @param  \App\Models\User          $dueno    Dueño de la cuenta (nunca el empleado).
     * @return array  ['http' => int, 'cuerpo' => array] listo para `response()->json()`.
     */
    public static function preview($request, $dueno)
    {
        /** @var mixed $secuencia Número de consulta que manda la pantalla; se devuelve tal cual. */
        $secuencia = $request->input('secuencia');

        // 1. Las opciones por negocio (resumen de Factura A o precios sin IVA), leídas frescas de la base
        // (la copia de la sesión puede estar vieja). Alcanza con que una de las dos esté prendida.
        $opciones = User::where('id', $dueno->id)->first(['vender_factura_a_iva_summary', 'vender_net_unit_prices']);

        if (is_null($opciones) || !($opciones->vender_factura_a_iva_summary || $opciones->vender_net_unit_prices)) {
            return self::respuesta(403, ['estado' => 'opcion_apagada', 'secuencia' => $secuencia]);
        }

        // 2. Punto de venta de ESTA cuenta. Uno inexistente y uno ajeno dan exactamente la misma respuesta.
        $punto_de_venta = null;

        if (is_numeric($request->input('afip_information_id')) && (int) $request->input('afip_information_id') > 0) {
            $punto_de_venta = AfipInformation::where('user_id', $dueno->id)->find((int) $request->input('afip_information_id'));
        }

        if (is_null($punto_de_venta)) {
            return self::datos_invalidos($secuencia, 'punto_de_venta_no_encontrado', 'No se encontró el punto de venta elegido.');
        }

        // 3. Sólo Factura A (código 1) y FCE A (código 201).
        /** @var mixed $tipo_id_crudo Id recibido; un arreglo u objeto (payload malformado) se trata como inexistente, nunca como 500. */
        $tipo_id_crudo = $request->input('afip_tipo_comprobante_id');

        $tipo = is_scalar($tipo_id_crudo) && is_numeric($tipo_id_crudo) ? AfipTipoComprobante::find((int) $tipo_id_crudo) : null;

        if (is_null($tipo) || !in_array((int) $tipo->codigo, self::CODIGOS_FACTURA_A, true)) {
            return self::estado_sin_importes('no_disponible', $secuencia, 'no_es_factura_a', 'El resumen de IVA sólo está disponible para Factura A.');
        }

        // 4. El emisor tiene que ser Responsable inscripto: es el único que discrimina IVA por alícuota.
        $condicion = optional($punto_de_venta->iva_condition)->name;

        if (is_null($condicion)) {
            return self::estado_sin_importes(
                'faltan_datos',
                $secuencia,
                'emisor_sin_condicion_iva',
                'El punto de venta '.$punto_de_venta->punto_venta.' no tiene cargada la condición de IVA. Completala en la configuración de facturación.'
            );
        }

        if ($condicion !== self::CONDICION_RESPONSABLE_INSCRIPTO) {
            return self::estado_sin_importes(
                'faltan_datos',
                $secuencia,
                'emisor_no_responsable_inscripto',
                'El punto de venta '.$punto_de_venta->punto_venta.' es '.$condicion.': no discrimina IVA en la factura.'
            );
        }

        // 5. Facturar sólo algunos medios de pago depende del reparto de pagos, que acá todavía no existe.
        if (AfipSelectedPaymentMethod::where('user_id', $dueno->id)->exists()) {
            return self::estado_sin_importes(
                'no_disponible',
                $secuencia,
                'factura_por_metodos_de_pago',
                'Este comercio factura sólo algunos medios de pago: el IVA depende de cómo se cobre y no se puede anticipar.'
            );
        }

        // 6. Cotización del dólar: se normaliza la moneda sobre el request como hace el alta real.
        $request->merge(['moneda_id' => CotizacionDeVentaHelper::normalizar_moneda_id($request->input('moneda_id'))]);

        $error_cotizacion = CotizacionDeVentaHelper::validar_venta_nueva($request);

        if (!is_null($error_cotizacion)) {
            return self::estado_sin_importes('faltan_datos', $secuencia, 'cotizacion_dolar', $error_cotizacion['message']);
        }

        // 7. Canje de puntos (sólo lee la base).
        $error_canje = PuntosCanjeHelper::validar_venta_nueva($request);

        if (!is_null($error_canje)) {
            return self::estado_sin_importes('faltan_datos', $secuencia, 'canje_de_puntos', $error_canje['message']);
        }

        try {

            // 8. La venta en memoria.
            $borrador = DraftSaleForFiscalPreview::build($request, $dueno, $punto_de_venta);

            if ($borrador['item_no_encontrado']) {
                // Mismo texto para un ítem inexistente y uno de otra cuenta, sin nombrarlo.
                return self::datos_invalidos($secuencia, 'item_no_encontrado', 'Uno de los renglones de la venta no se encontró en tu cuenta.');
            }

            // 9. Sin renglones con importe no hay nada que calcular.
            if (!$borrador['hay_renglones']) {
                return self::respuesta(200, [
                    'estado'    => 'vacio',
                    'secuencia' => $secuencia,
                    'motivos'   => [],
                    'importes'  => null,
                ]);
            }

            // 10. Alícuota que ARCA no reconoce: no se muestran importes que la emisión no podría facturar.
            $motivos_alicuota = self::motivos_por_alicuota_desconocida($borrador['articles']);

            if (count($motivos_alicuota) > 0) {
                return self::respuesta(200, [
                    'estado'    => 'faltan_datos',
                    'secuencia' => $secuencia,
                    'motivos'   => $motivos_alicuota,
                    'importes'  => null,
                ]);
            }

            // 11. El cálculo de la emisión, en modo emisión (sin tolerar alícuotas desconocidas).
            $afip_helper = new AfipHelper($borrador['ticket'], $borrador['articles'], $borrador['services'], $dueno, $borrador['sale']);

            $importes_crudos = $afip_helper->getImportes();

        } catch (\InvalidArgumentException $e) {

            return self::estado_sin_importes('faltan_datos', $secuencia, 'calculo_fiscal', $e->getMessage());

        } catch (\Illuminate\Validation\ValidationException $e) {

            $errores = $e->errors();
            $primero = count($errores) > 0 ? reset($errores) : [];

            return self::estado_sin_importes(
                'faltan_datos',
                $secuencia,
                'calculo_fiscal',
                isset($primero[0]) ? $primero[0] : self::MENSAJE_CALCULO_GENERICO
            );

        } catch (\Throwable $e) {

            // Nunca un 500: el motivo real queda en el log y la pantalla recibe un texto genérico.
            Log::error('SaleFiscalPreviewHelper: falló el cálculo fiscal de la previsualización: '.$e->getMessage());

            return self::estado_sin_importes('faltan_datos', $secuencia, 'calculo_fiscal', self::MENSAJE_CALCULO_GENERICO);
        }

        // 12. Todo bien.
        $importes = self::armar_importes($importes_crudos);

        return self::respuesta(200, [
            'estado'                  => 'ok',
            'secuencia'               => $secuencia,
            'motivos'                 => [],
            'importes'                => $importes,
            'diferencia_con_la_venta' => self::diferencia_con_la_venta($importes['total'], $borrador['sale']),
        ]);
    }

    /**
     * Traduce el arreglo crudo de `AfipHelper::getImportes()` al bloque `importes` del contrato.
     *
     * @param  array  $crudos  `gravado`, `neto_no_gravado`, `exento`, `iva`, `ivas` (una fila por alícuota con `Id`, `BaseImp`, `Importe`) y `total`.
     * @return array
     */
    protected static function armar_importes($crudos)
    {
        /** @var float $neto_gravado Base imponible total de los renglones gravados. */
        $neto_gravado = round((float) $crudos['gravado'], 2);

        /** @var float $no_gravado Neto no gravado. */
        $no_gravado = round((float) $crudos['neto_no_gravado'], 2);

        /** @var float $exento Neto exento. */
        $exento = round((float) $crudos['exento'], 2);

        /** @var array $alicuotas Alícuotas con importe, en el orden fijo de la tabla de la emisión. */
        $alicuotas = [];

        /** @var array $filas_por_clave Filas del cálculo indexadas por la clave interna de alícuota. */
        $filas_por_clave = [];

        foreach ($crudos['ivas'] as $fila) {
            $filas_por_clave[(string) AfipImportesResolver::clave_de_id($fila['Id'])] = $fila;
        }

        foreach (array_keys(AfipImportesResolver::alicuotas()) as $clave) {

            $clave = (string) $clave;

            if (!isset($filas_por_clave[$clave])) {
                continue;
            }

            $fila = $filas_por_clave[$clave];

            // Una alícuota sin base ni IVA no se muestra.
            if (abs((float) $fila['BaseImp']) < 0.005 && abs((float) $fila['Importe']) < 0.005) {
                continue;
            }

            $porcentaje = AfipImportesResolver::porcentaje_de_clave($clave);

            $alicuotas[] = [
                'clave'          => $clave,
                'porcentaje'     => $porcentaje,
                // Etiqueta para pantalla: coma decimal (10,5).
                'etiqueta'       => str_replace('.', ',', AfipImportesResolver::etiqueta_de_clave($clave)),
                'base_imponible' => round((float) $fila['BaseImp'], 2),
                'iva'            => round((float) $fila['Importe'], 2),
            ];
        }

        return [
            'neto_gravado'     => $neto_gravado,
            'no_gravado'       => $no_gravado,
            'exento'           => $exento,
            'subtotal_sin_iva' => round($neto_gravado + $no_gravado + $exento, 2),
            'alicuotas'        => $alicuotas,
            'iva_total'        => round((float) $crudos['iva'], 2),
            'total'            => round((float) $crudos['total'], 2),
        ];
    }

    /**
     * Diferencia entre el total de la factura y el total de la venta cotizado a pesos.
     *
     * @param  float             $total_factura  `importes.total`.
     * @param  \App\Models\Sale  $sale           Venta en memoria (`total`, `moneda_id`, `valor_dolar`).
     * @return float  `round(factura - venta, 2)`; 0 si no hay diferencia.
     */
    protected static function diferencia_con_la_venta($total_factura, $sale)
    {
        /** @var float $total_venta Total de la venta tal como lo cargó la pantalla. */
        $total_venta = is_numeric($sale->total) ? (float) $sale->total : 0.0;

        // La factura va en pesos: una venta en dólares se cotiza antes de comparar.
        if ($sale->moneda_id == 2 && (float) $sale->valor_dolar > 0) {
            $total_venta *= (float) $sale->valor_dolar;
        }

        return round($total_factura - $total_venta, 2);
    }

    /**
     * Un motivo por cada artículo cuya alícuota de IVA no está en la tabla de ARCA.
     *
     * Exento y No Gravado no son alícuotas numéricas: son válidos. Cualquier otro texto que no sea una
     * alícuota conocida (p. ej. '50') haría que la emisión sumara IVA sin poder discriminarlo.
     *
     * @param  \Illuminate\Database\Eloquent\Collection  $articles  Renglones de artículos con su pivot.
     * @return array  Lista de `['codigo' => 'alicuota_desconocida', 'mensaje' => ...]`.
     */
    protected static function motivos_por_alicuota_desconocida($articles)
    {
        /** @var array $motivos Resultado. */
        $motivos = [];

        /** @var array $ya_avisados Artículos ya nombrados (un artículo en varios renglones se avisa una vez). */
        $ya_avisados = [];

        foreach ($articles as $renglon) {

            /** @var mixed $crudo Alícuota del renglón: la del pivot, o la del artículo, o 21 (como la resuelve la emisión). */
            $crudo = isset($renglon->pivot->iva_percentage) ? $renglon->pivot->iva_percentage : null;

            if (is_null($crudo)) {
                $crudo = !is_null($renglon->iva) ? $renglon->iva->percentage : 21;
            }

            /** @var string $porcentaje Alícuota normalizada para compararla. */
            $porcentaje = AfipImportesResolver::normalizar_porcentaje($crudo);

            if ($porcentaje === 'Exento' || $porcentaje === 'No Gravado') {
                continue;
            }

            if (!is_null(AfipImportesResolver::clave_de_porcentaje($porcentaje))) {
                continue;
            }

            if (isset($ya_avisados[$renglon->id])) {
                continue;
            }

            $ya_avisados[$renglon->id] = true;

            $motivos[] = [
                'codigo'  => 'alicuota_desconocida',
                'mensaje' => 'El artículo «'.$renglon->name.'» tiene una alícuota de IVA ('.$porcentaje.' %) que ARCA no reconoce. Corregila en el artículo antes de facturar.',
            ];
        }

        return $motivos;
    }

    /**
     * Respuesta 200 sin importes con un solo motivo.
     *
     * @param  string  $estado     `faltan_datos` o `no_disponible`.
     * @param  mixed   $secuencia  Eco de la consulta.
     * @param  string  $codigo     Código del motivo.
     * @param  string  $mensaje    Texto para la pantalla.
     * @return array
     */
    protected static function estado_sin_importes($estado, $secuencia, $codigo, $mensaje)
    {
        return self::respuesta(200, [
            'estado'    => $estado,
            'secuencia' => $secuencia,
            'motivos'   => [['codigo' => $codigo, 'mensaje' => $mensaje]],
            'importes'  => null,
        ]);
    }

    /**
     * Respuesta 422 `datos_invalidos`.
     *
     * @param  mixed   $secuencia  Eco de la consulta.
     * @param  string  $codigo     `punto_de_venta_no_encontrado` o `item_no_encontrado`.
     * @param  string  $mensaje    Texto para la pantalla (sin nombrar nada de otra cuenta).
     * @return array
     */
    protected static function datos_invalidos($secuencia, $codigo, $mensaje)
    {
        return self::respuesta(422, [
            'estado'    => 'datos_invalidos',
            'secuencia' => $secuencia,
            'motivos'   => [['codigo' => $codigo, 'mensaje' => $mensaje]],
        ]);
    }

    /**
     * Empaqueta código HTTP y cuerpo.
     *
     * @param  int    $http    Código HTTP.
     * @param  array  $cuerpo  Cuerpo JSON.
     * @return array
     */
    protected static function respuesta($http, $cuerpo)
    {
        return ['http' => $http, 'cuerpo' => $cuerpo];
    }
}
