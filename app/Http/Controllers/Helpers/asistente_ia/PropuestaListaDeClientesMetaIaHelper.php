<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Services\Meta\MetaAnunciosService;
use App\Services\Meta\MetaPublicosService;

/**
 * La tarjeta para SUBIR LA LISTA DE CLIENTES del sistema a Meta como público personalizado (misión
 * meta-campanas-agente, 14/12/2026, etapa E1).
 *
 * 🔴 Reglas:
 *  - Son datos personales de terceros que salen del sistema: la tarjeta nunca se auto-confirma y el dueño tiene que
 *    confirmar que sus clientes le dieron sus datos y que acepta las condiciones de públicos personalizados de Meta.
 *  - Sin los términos de la cuenta aceptados (`tos_accepted` o `user_tos_accepted`) no se deja tarjeta: se devuelve el
 *    enlace de Meta para aceptarlos (no se automatiza).
 *  - Lo que se sube va CIFRADO (SHA-256 de email y teléfono normalizados, `NormalizadorDeDatosMeta`); en la tarjeta ni
 *    en Graph hay un solo dato en claro.
 *  - Si al confirmar Meta contesta 1870090 (términos sin aceptar) se devuelve el mismo enlace, sin subir nada.
 *
 * PHP 7.4: sin match, sin propiedades tipadas, sin str_contains, sin nullsafe, sin argumentos nombrados.
 */
class PropuestaListaDeClientesMetaIaHelper
{
    const TITULO = 'Subir tu lista de clientes a Meta';

    const AVISO = 'Confirmás que tus clientes te dieron sus datos y aceptás las condiciones de públicos personalizados de Meta.';

    /**
     * Herramienta proponer_lista_de_clientes_en_meta.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input  reemplaza_a
     * @return array  La respuesta de la herramienta.
     */
    public static function proponer(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input)
    {
        $base = new MetaAnunciosService();
        $publicos = new MetaPublicosService();

        $meta = $base->contexto($contexto->owner_id);

        if (isset($meta['error'])) {

            return RespuestaDeCargaIa::error($meta['error']);
        }

        $error = null;

        $terminos = $publicos->terminos_aceptados($meta, $error);

        if (is_null($terminos)) {

            return RespuestaDeCargaIa::error($error);
        }

        if (!$terminos) {

            return RespuestaDeCargaIa::error($publicos->mensaje_de_terminos($meta['cuenta']));
        }

        $cantidad = $publicos->contar_clientes_con_datos($contexto->owner_id);

        if ($cantidad < 1) {

            return RespuestaDeCargaIa::error('No hay clientes con email o teléfono cargados para subir.');
        }

        $nombre = $base->nombre_del_comercio($meta) . ' | Clientes del sistema';

        $presentacion = [
            'titulo'    => self::TITULO,
            'renglones' => [
                ['etiqueta' => 'Clientes', 'valor' => $cantidad . ' cliente' . ($cantidad === 1 ? '' : 's') . ' con email o teléfono'],
                ['etiqueta' => 'Qué se sube', 'valor' => 'Email y teléfono cifrados con SHA-256 antes de salir: Meta no recibe ningún dato en claro'],
                ['etiqueta' => 'Público', 'valor' => $nombre],
                ['etiqueta' => 'Cuenta publicitaria', 'valor' => $meta['cuenta']],
            ],
            'aviso'     => self::AVISO,
        ];

        $datos = [
            'nombre_del_publico' => $nombre,
            'clientes'           => $cantidad,
            'cuenta'             => $meta['cuenta'],
            // El bloque que el dueño tiene que ver antes de decir que sí (sin él, el sí por WhatsApp se rechaza siempre).
            'bloque'             => PropuestaGastoMetaIaHelper::bloque($presentacion),
        ];

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_LISTA_CLIENTES_META,
            'lista_clientes_meta:' . $meta['cuenta'],
            $datos,
            $presentacion,
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        return AccionesIaHelper::respuesta_de_propuesta($creada, 'Subir ' . $cantidad . ' cliente' . ($cantidad === 1 ? '' : 's') . ' cifrados a Meta.', ['clientes' => $cantidad, 'bloque' => $datos['bloque'], 'nota_del_bloque' => PropuestaGastoMetaIaHelper::NOTA_DEL_BLOQUE]);
    }

    /**
     * Sube la lista al confirmar la tarjeta (corre con la reserva `en_curso` y sin transacción abierta).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessageAction  $accion
     * @return array  resultado {texto}
     *
     * @throws AccionIaException  422 si Meta pide aceptar los términos, si no se pudo crear el público o no hay clientes.
     */
    public static function ejecutar(ContextoDeCargaIa $contexto, AiMessageAction $accion)
    {
        $resultado = (new MetaPublicosService())->subir_lista_de_clientes($contexto->owner_id, $accion->ai_message_id);

        if (!empty($resultado['parcial'])) {

            return ['texto' => (string) $resultado['error']];
        }

        if (isset($resultado['error'])) {

            throw new AccionIaException(422, (string) $resultado['error']);
        }

        return ['texto' => (string) $resultado['texto']];
    }
}
