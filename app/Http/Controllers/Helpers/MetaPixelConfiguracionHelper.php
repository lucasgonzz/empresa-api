<?php

namespace App\Http\Controllers\Helpers;

use App\Models\MetaConversionesCredencial;
use App\Models\OnlineConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Guarda en la configuración online de la tienda lo del píxel de Meta y de la API de conversiones (misión
 * meta-campanas-agente, etapa E2, 14/12/2026).
 *
 * Lo público (`meta_pixel_id`, `meta_eventos_activos`) vive en `online_configurations`; los secretos (token de la API de
 * conversiones y código de pruebas) viven en la tabla propia `meta_conversiones_credenciales` (enmienda 17: la tienda ya
 * publicada serializa `online_configurations` entera salvo su `$hidden` y los filtraría). tienda-api lee las dos. Reglas:
 *   - Una pantalla abierta desde antes de la actualización (sin las claves nuevas) NO pisa lo que el dueño ya cargó.
 *   - El token es de sólo escritura (molde `mail_password`): ausente, vacío o con espacios conserva el guardado, y el
 *     cast `encrypted` del modelo lo cifra con la APP_KEY (la misma que usa tienda-api para descifrarlo). Nunca se
 *     devuelve: la pantalla sólo sabe si hay uno (`has_meta_capi_token`).
 *   - El código de pruebas: ausente conserva; vacío de forma explícita lo borra.
 *   - Los secretos se guardan con updateOrCreate por `online_configuration_id` (una fila por configuración).
 *   - El id del píxel entra en la dirección que arma tienda-api (`/<pixel>/events`): sólo dígitos (8 a 20), y el código
 *     de eventos de prueba sólo letras, números, guion y guion bajo (hasta 30). Si no, 422 y no se toca nada.
 *   - Con la base sin migrar (código nuevo antes que la migración) se ignora todo sin romper el guardado.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaPixelConfiguracionHelper
{
    /** Formato del id de un píxel de Meta: sólo dígitos. */
    const PATRON_DEL_PIXEL = '/^[0-9]{8,20}$/';

    /** Formato del código de eventos de prueba de Meta (por ejemplo TEST12345). */
    const PATRON_DEL_CODIGO_DE_PRUEBA = '/^[A-Za-z0-9_-]{1,30}$/';

    /**
     * Aplica al modelo lo que traiga el pedido sobre el píxel de Meta (sin guardarlo: lo guarda el controlador).
     *
     * @param  \App\Models\OnlineConfiguration  $model  La configuración que se está guardando.
     * @param  \Illuminate\Http\Request  $request  El PUT del formulario.
     * @return void
     * @throws \Illuminate\Validation\ValidationException  Si el id del píxel o el código de prueba tienen un formato inválido.
     */
    public static function aplicar(OnlineConfiguration $model, Request $request)
    {
        if (!Schema::hasColumn('online_configurations', 'meta_pixel_id') || !Schema::hasTable('meta_conversiones_credenciales')) {

            return;
        }

        // Primero se valida todo y recién después se asigna: un 422 no deja el modelo a medio cambiar.
        $pixel = null;
        $cambia_el_pixel = $request->has('meta_pixel_id');

        if ($cambia_el_pixel) {

            $pixel = self::texto_o_null($request->input('meta_pixel_id'));

            if (!is_null($pixel) && preg_match(self::PATRON_DEL_PIXEL, $pixel) !== 1) {

                throw ValidationException::withMessages(['meta_pixel_id' => 'El id del píxel de Meta son sólo números (entre 8 y 20 dígitos). Lo ves en el Administrador de eventos de Meta.']);
            }
        }

        $codigo = null;
        $cambia_el_codigo = $request->has('meta_capi_test_event_code');

        if ($cambia_el_codigo) {

            $codigo = self::texto_o_null($request->input('meta_capi_test_event_code'));

            if (!is_null($codigo) && preg_match(self::PATRON_DEL_CODIGO_DE_PRUEBA, $codigo) !== 1) {

                throw ValidationException::withMessages(['meta_capi_test_event_code' => 'El código de eventos de prueba lleva sólo letras, números, guion y guion bajo (hasta 30), por ejemplo TEST12345.']);
            }
        }

        if ($cambia_el_pixel) {

            $model->meta_pixel_id = $pixel;
        }

        // Booleano NOT NULL: si la clave no viene (pantalla vieja) se conserva el valor actual y nunca se pisa con null.
        $model->meta_eventos_activos = $request->boolean('meta_eventos_activos', (bool) $model->meta_eventos_activos);

        // Los secretos van a la tabla propia. El token es de sólo escritura: sólo se pisa si viene con contenido (el cast
        // `encrypted` lo cifra); el código de pruebas se pisa o se borra sólo si la clave viene.
        $token = self::texto_o_null($request->input('meta_capi_token'));

        if (is_null($token) && !$cambia_el_codigo) {

            return;
        }

        $credencial = MetaConversionesCredencial::firstOrNew(['online_configuration_id' => $model->id]);

        $credencial->user_id = $model->user_id;

        if (!is_null($token)) {

            $credencial->capi_token = $token;
        }

        if ($cambia_el_codigo) {

            $credencial->test_event_code = $codigo;
        }

        $credencial->save();
    }

    /**
     * Un valor del pedido como texto sin espacios en los bordes, o null si está ausente o vacío.
     *
     * @param  mixed  $valor
     * @return string|null
     */
    protected static function texto_o_null($valor)
    {
        if (is_null($valor) || !is_scalar($valor)) {

            return null;
        }

        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }
}
