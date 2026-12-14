<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\Article;

/**
 * Guarda de VERACIDAD del precio guardado: el texto no puede afirmar un precio de venta distinto del que quedó guardado
 * al confirmar una edición o un alta de artículo en este turno (misión asistente-diario-20261214, K9).
 *
 * 🔴 EL CASO REAL (Truvari, informe 10/12, conversación 139, mensajes 1155–1160): la dueña pidió «que el precio de venta
 * quede en 9.000». El asistente cargó margen 34,30 % y afirmó «$6.700 × 1,343 = $9.000» y «el precio de venta final es
 * $9.000», cuando el sistema guardó 8.998,10. El resultado de la confirmación ya traía el precio real
 * (`precio_de_venta_texto`), pero nada lo contrastaba con lo que el modelo escribió.
 *
 * Misma mecánica que VentaConDatosInventadosIaHelper (que mira el TOTAL de una venta): corre sólo cuando en ESTE turno se
 * confirmó una edición o un alta de artículo con `precio_de_venta` numérico; una oración que habla del precio y cita
 * montos dispara si alguno no es un monto conocido (el precio guardado, el costo, la ganancia, el precio anterior o algo
 * que muestra la tarjeta) y la oración no cita el precio guardado. Primero un reintento con una nota que dice cuál es el
 * precio guardado; si insiste, se cambian SÓLO esas oraciones por el precio real.
 *
 * Qué NO hace: no verifica cualquier precio suelto del texto (decisión R3 de Lucas del 1/12, ver CifrasDeArticulosIaHelper);
 * sólo contrasta contra lo guardado en el MISMO turno.
 *
 * PHP 7.4: sin match, sin str_contains, sin argumentos nombrados, sin union types.
 */
class PrecioGuardadoIaHelper
{
    /** El nombre de la guarda en AsistenteIaService::GUARDAS_DE_VERACIDAD. */
    const GUARDA = 'precio_guardado';

    /** Diferencia en pesos que todavía es «el mismo precio» (medio centavo). */
    const TOLERANCIA = 0.005;

    /**
     * true si alguna oración del texto afirma un precio de venta distinto del que quedó guardado en este turno.
     *
     * @param  string  $texto
     * @param  \App\Models\AiMessage  $assistant  El mensaje del turno.
     * @return bool
     */
    public static function afirma_otro_precio($texto, AiMessage $assistant)
    {
        $tarjetas = self::tarjetas_del_turno($assistant);

        if (!count($tarjetas)) {
            return false;
        }

        return VeracidadDelTurnoIaHelper::alguna_oracion($texto, function ($oracion) use ($tarjetas) {
            return self::oracion_afirma_otro_precio($oracion, $tarjetas);
        });
    }

    /**
     * Las ediciones y altas CONFIRMADAS en este turno que dejaron un precio de venta guardado.
     *
     * «En este turno» = confirmadas de la conversación con `resuelta_at` igual o posterior a la creación del mensaje del
     * asistente: cubre el «sí» determinista, `confirmar_carga_pendiente` y el modo directo. Por cada una devuelve:
     *   - `precio`: el precio de venta guardado (releído);
     *   - `validos`: los montos que el texto puede citar sin que sea un error (precio, costo, ganancia, precio anterior y lo
     *     que muestra la tarjeta, salvo el precio que pidió la persona: ese se acepta sólo junto al precio guardado);
     *   - `objetivo`: el precio final que pidió la persona (K9-A), o null.
     *
     * @param  \App\Models\AiMessage  $assistant
     * @return array<int, array{precio: float, validos: array<int, float>, objetivo: float|null}>
     */
    protected static function tarjetas_del_turno(AiMessage $assistant)
    {
        if (is_null($assistant->created_at)) {
            return [];
        }

        $acciones = AiMessageAction::where('ai_conversation_id', (int) $assistant->ai_conversation_id)
            ->whereIn('tipo', [AiMessageAction::TIPO_EDICION, AiMessageAction::TIPO_ALTA])
            ->where('estado', AiMessageAction::ESTADO_CONFIRMADA)
            ->where('resuelta_at', '>=', $assistant->created_at)
            ->get();

        $tarjetas = [];

        foreach ($acciones as $accion) {

            $resultado = json_decode(json_encode($accion->resultado), true);

            if (!is_array($resultado) || !isset($resultado['precio_de_venta']) || !is_numeric($resultado['precio_de_venta'])) {
                continue;
            }

            $precio = (float) $resultado['precio_de_venta'];

            $datos = is_array($accion->datos) ? $accion->datos : [];

            $objetivo = isset($datos['precio_final_objetivo']) && is_numeric($datos['precio_final_objetivo']) ? (float) $datos['precio_final_objetivo'] : null;

            // Los montos que muestra la tarjeta: renglones («$ 7.999,80 → $ 8.998,10», el costo…) y su aviso.
            $presentacion = json_decode(json_encode($accion->presentacion), true);

            $de_la_tarjeta = '';

            if (is_array($presentacion)) {

                $renglones = isset($presentacion['renglones']) && is_array($presentacion['renglones']) ? $presentacion['renglones'] : [];

                foreach ($renglones as $renglon) {
                    $de_la_tarjeta .= ' ' . (isset($renglon['valor']) ? (string) $renglon['valor'] : '');
                }

                $de_la_tarjeta .= ' ' . (isset($presentacion['aviso']) ? (string) $presentacion['aviso'] : '');
            }

            $montos_de_la_tarjeta = VentaConDatosInventadosIaHelper::montos_citados($de_la_tarjeta);

            // Lo que pidió la persona NO es un monto conocido por sí solo: es justo lo que no quedó guardado.
            if (!is_null($objetivo)) {

                $montos_de_la_tarjeta = array_values(array_filter($montos_de_la_tarjeta, function ($monto) use ($objetivo, $precio) {
                    return abs($monto - $objetivo) >= self::TOLERANCIA || abs($monto - $precio) < self::TOLERANCIA;
                }));
            }

            $validos = array_merge([$precio], $montos_de_la_tarjeta);

            // El texto del resultado dice el precio y el costo («precio de venta $ 8.998,10 (costo $ 6.700)»).
            if (isset($resultado['precio_de_venta_texto']) && is_string($resultado['precio_de_venta_texto'])) {
                $validos = array_merge($validos, VentaConDatosInventadosIaHelper::montos_citados($resultado['precio_de_venta_texto']));
            }

            // El costo guardado y la ganancia por unidad (precio − costo).
            if (isset($resultado['id']) && isset($resultado['entidad']) && $resultado['entidad'] === AltaDeArticuloConFotoIaHelper::ENTIDAD) {

                $articulo = Article::find((int) $resultado['id']);

                if (!is_null($articulo) && is_numeric($articulo->cost) && (float) $articulo->cost > 0) {

                    $validos[] = (float) $articulo->cost;
                    $validos[] = round($precio - (float) $articulo->cost, 2);
                }
            }

            $tarjetas[] = [
                'precio'      => $precio,
                'validos'     => $validos,
                'objetivo'    => $objetivo,
                'nombre'      => isset($resultado['nombre']) ? (string) $resultado['nombre'] : '',
                'article_id'  => isset($resultado['id']) ? (int) $resultado['id'] : 0,
                'user_id'     => (int) $accion->user_id,
            ];
        }

        return $tarjetas;
    }

    /**
     * La oración habla del precio de venta, cita montos y alguno no es conocido, sin citar el precio guardado.
     *
     * Hablar del precio = dice «precio» o «queda/quedó/quedaría en». Si la oración también cita el precio guardado
     * («quedó en $ 8.998,10, no justo en $ 9.000») es la contraposición honesta: no dispara.
     *
     * @param  string  $oracion
     * @param  array  $tarjetas  De tarjetas_del_turno().
     * @return bool
     */
    protected static function oracion_afirma_otro_precio($oracion, array $tarjetas)
    {
        $o = VentaConDatosInventadosIaHelper::normalizar($oracion);

        // Una oración sobre OTRO artículo del negocio no habla del precio del que se editó.
        if (self::habla_de_otro_articulo($o, $tarjetas)) {
            return false;
        }

        if (!preg_match('/\bprecio|\bqued(a|o|aria|an|aron) en\b/u', $o)) {
            return false;
        }

        $montos = VentaConDatosInventadosIaHelper::montos_citados($oracion);

        if (!count($montos)) {
            return false;
        }

        $hay_desconocido = false;

        foreach ($montos as $monto) {

            $es_conocido = false;

            foreach ($tarjetas as $tarjeta) {

                // Un precio entero («$ 8.998») es el guardado redondeado al peso.
                if (abs($monto - floor($tarjeta['precio'])) < self::TOLERANCIA && $monto == floor($monto)) {
                    $es_conocido = true;
                }

                foreach ($tarjeta['validos'] as $valido) {
                    if (abs($monto - $valido) < self::TOLERANCIA) {
                        $es_conocido = true;
                    }
                }
            }

            if (!$es_conocido) {
                $hay_desconocido = true;
            }
        }

        if (!$hay_desconocido) {
            return false;
        }

        // Si la oración cita el precio guardado, lo otro que dice es el contraste (lo pedido, el precio anterior).
        foreach ($montos as $monto) {
            foreach ($tarjetas as $tarjeta) {
                if (abs($monto - $tarjeta['precio']) < self::TOLERANCIA) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * true si la oración (normalizada) habla de otro artículo del negocio y no del editado: no nombra a ninguno de los artículos de
     * las tarjetas confirmadas, pero sí alguna palabra que es parte del nombre de OTRO artículo («el Cinzano»). Sin nombre propio
     * de otro artículo, se la toma como del editado (el caso real: «el precio de venta final es $9.000»).
     *
     * @param  string  $o  La oración normalizada.
     * @param  array  $tarjetas  De tarjetas_del_turno().
     * @return bool
     */
    protected static function habla_de_otro_articulo($o, array $tarjetas)
    {
        // Palabras de relleno que no identifican a ningún artículo.
        $genericas = ['precio', 'venta', 'final', 'queda', 'quedo', 'quedan', 'sigue', 'costo', 'margen', 'ganancia', 'cambio', 'tambien',
            'aplicado', 'ahora', 'tiene', 'cuesta', 'vale', 'para', 'este', 'esta', 'como', 'pero', 'desde', 'hasta', 'cada', 'unidad'];

        $palabras_de_las_tarjetas = [];

        foreach ($tarjetas as $tarjeta) {

            foreach (preg_split('/\s+/', VentaConDatosInventadosIaHelper::normalizar($tarjeta['nombre'])) as $palabra) {
                if (mb_strlen($palabra) >= 4) {
                    $palabras_de_las_tarjetas[] = $palabra;
                }
            }
        }

        $palabras = array_unique(array_filter(preg_split('/\s+/', $o), function ($palabra) use ($genericas) {
            return mb_strlen($palabra) >= 4 && !preg_match('/^\d/', $palabra) && !in_array($palabra, $genericas, true);
        }));

        // Si nombra al editado, es sobre el editado.
        foreach ($palabras as $palabra) {
            if (in_array($palabra, $palabras_de_las_tarjetas, true)) {
                return false;
            }
        }

        $dueno = count($tarjetas) ? (int) $tarjetas[0]['user_id'] : 0;

        foreach ($palabras as $palabra) {

            $coincidencias = Article::where('user_id', $dueno)->where('name', 'like', '%' . $palabra . '%')->limit(20)->get(['id', 'name']);

            foreach ($coincidencias as $otro) {

                $es_del_turno = false;

                foreach ($tarjetas as $tarjeta) {
                    if ((int) $tarjeta['article_id'] === (int) $otro->id) {
                        $es_del_turno = true;
                    }
                }

                if (!$es_del_turno && preg_match('/\b' . preg_quote($palabra, '/') . '\b/u', VentaConDatosInventadosIaHelper::normalizar($otro->name))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * La nota del reintento: dice cuál es el precio de venta que quedó guardado.
     *
     * @param  \App\Models\AiMessage  $assistant
     * @return string
     */
    public static function nota_para_reintentar(AiMessage $assistant)
    {
        $tarjetas = self::tarjetas_del_turno($assistant);

        $guardado = count($tarjetas) === 1
            ? 'es ' . FormatoIaHelper::monto($tarjetas[0]['precio']) . ' (el `precio_de_venta_texto` del `detalle`)'
            : 'es el que figura en el `precio_de_venta_texto` del `detalle` de cada una';

        return '[Aviso del sistema: el precio de venta que quedó GUARDADO ' . $guardado . '. No digas otro precio de venta, ni uno '
            . 'redondeado ni el que pidió la persona si no quedó así: si pidió otro número y no quedó exacto, decí el número real y '
            . 'ofrecé fijarlo como precio manual (sin hacerlo hasta que lo pida). '
            . VeracidadDelTurnoIaHelper::FRASE_DE_LA_RESPUESTA_COMPLETA;
    }

    /**
     * El texto con las oraciones que afirman otro precio cambiadas por el precio guardado.
     *
     * @param  string  $texto
     * @param  \App\Models\AiMessage  $assistant
     * @return string
     */
    public static function texto_honesto($texto, AiMessage $assistant)
    {
        $tarjetas = self::tarjetas_del_turno($assistant);

        if (!count($tarjetas) || !self::afirma_otro_precio($texto, $assistant)) {
            return $texto;
        }

        if (count($tarjetas) === 1) {

            $aviso = 'El precio de venta que quedó guardado es ' . FormatoIaHelper::monto($tarjetas[0]['precio']) . '.';

            // La persona pidió otro número y no quedó justo: se lo dice y se ofrece el precio manual.
            if (!is_null($tarjetas[0]['objetivo']) && abs($tarjetas[0]['objetivo'] - $tarjetas[0]['precio']) >= self::TOLERANCIA) {

                $aviso .= ' No quedó justo en ' . FormatoIaHelper::monto($tarjetas[0]['objetivo']) . ': si querés, lo fijo como precio manual.';
            }

        } else {

            $aviso = 'Ojo: el precio de venta de cada artículo es el que quedó guardado.';
        }

        return VeracidadDelTurnoIaHelper::sin_las_oraciones($texto, function ($oracion) use ($tarjetas) {
            return self::oracion_afirma_otro_precio($oracion, $tarjetas);
        }, $aviso);
    }
}
