<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\MetaPublicacion;
use App\Services\Meta\MetaConexionService;
use App\Services\Meta\MetaPublicacionService;
use Carbon\Carbon;

/**
 * Publicar (o programar) un posteo en la Página de Facebook y/o en Instagram del negocio, con tarjeta de
 * confirmación (misión meta-conexion-clientes, 10/12/2026).
 *
 * 🔴 Reglas:
 *  - NUNCA se auto-confirma, tampoco en modo directo (HerramientasDeCarga::NUNCA_AUTO_CONFIRMABLES): es contenido
 *    público con la marca del cliente. Hasta el sí del dueño no sale NADA a Meta.
 *  - Se valida TODO al proponer (destinos, texto, imagen https, Instagram con imagen, fecha entre 10 minutos y 90
 *    días, Página e Instagram elegidos): lo inválido no deja tarjeta y el agente recibe el motivo.
 *  - Al confirmar se vuelve a validar (la fecha puede haber vencido mientras la tarjeta esperaba, la conexión
 *    puede haber caído, el dueño pudo cambiar de Página) y recién entonces se publica o se programa.
 *  - Confirmar dos veces la misma tarjeta no publica dos veces (la fila de `meta_publicaciones` es única por tarjeta).
 *  - Sin sí no hay publicación: el rechazo de la herramienta en un turno desatendido vive en AsistenteIaService.
 *
 * PHP 7.4: sin match, sin propiedades tipadas, sin str_contains, sin nullsafe, sin argumentos nombrados.
 */
class PropuestaPublicacionMetaIaHelper
{
    const TITULO_PUBLICAR = 'Publicar en redes';

    const TITULO_PROGRAMAR = 'Programar una publicación en redes';

    const AVISO_PUBLICO = 'Es contenido público: lo va a ver cualquiera que siga la cuenta. Revisá el texto y la imagen antes de confirmar.';

    /**
     * Herramienta proponer_publicacion_en_redes.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessage  $mensaje  El assistant que propone.
     * @param  array  $input  destinos, texto, imagen_url, programar_para, reemplaza_a
     * @return array  La respuesta de la herramienta.
     */
    public static function proponer(ContextoDeCargaIa $contexto, AiMessage $mensaje, array $input)
    {
        $conexion = new MetaConexionService();

        $conector = $conexion->conector($contexto->owner_id);

        $falla = $conexion->falla_si_no_usable($conector);

        if ($falla) {

            return RespuestaDeCargaIa::error($falla['message']);
        }

        $extra = is_array($conector->extra_config) ? $conector->extra_config : [];

        $pedido = (new MetaPublicacionService())->validar_pedido($input, $extra);

        if (isset($pedido['error'])) {

            return RespuestaDeCargaIa::error($pedido['error']);
        }

        $programada = $pedido['programada_para'];

        $renglones = [
            ['etiqueta' => 'Dónde', 'valor' => self::nombre_de_destinos($pedido['destinos'])],
        ];

        if (in_array('facebook', $pedido['destinos'], true)) {

            $renglones[] = ['etiqueta' => 'Página de Facebook', 'valor' => isset($extra['pagina_nombre']) ? (string) $extra['pagina_nombre'] : (string) $extra['pagina_id']];
        }

        if (in_array('instagram', $pedido['destinos'], true)) {

            $renglones[] = ['etiqueta' => 'Instagram', 'valor' => '@' . (isset($extra['instagram_usuario']) ? (string) $extra['instagram_usuario'] : (string) $extra['instagram_id'])];
        }

        $renglones[] = ['etiqueta' => 'Texto', 'valor' => $pedido['texto']];
        $renglones[] = ['etiqueta' => 'Imagen', 'valor' => !is_null($pedido['imagen_url']) ? $pedido['imagen_url'] : 'Sin imagen'];
        $renglones[] = ['etiqueta' => 'Cuándo', 'valor' => $programada ? $programada->format('d/m/Y H:i') . ' (hora de Argentina)' : 'Apenas confirmes'];

        $datos = [
            'destinos'        => $pedido['destinos'],
            'texto'           => $pedido['texto'],
            'imagen_url'      => $pedido['imagen_url'],
            'programada_para' => $programada ? $programada->format('Y-m-d H:i:s') : null,
            'pagina_id'       => isset($extra['pagina_id']) ? (string) $extra['pagina_id'] : null,
            'instagram_id'    => isset($extra['instagram_id']) ? (string) $extra['instagram_id'] : null,
        ];

        $clave = 'publicacion_meta:' . md5(json_encode($datos));

        $creada = AccionesIaHelper::crear(
            $contexto,
            $mensaje,
            AiMessageAction::TIPO_PUBLICACION_META,
            $clave,
            $datos,
            [
                'titulo'    => $programada ? self::TITULO_PROGRAMAR : self::TITULO_PUBLICAR,
                'renglones' => $renglones,
                'aviso'     => self::AVISO_PUBLICO,
            ],
            EntradaDeCargaIa::valor($input, 'reemplaza_a')
        );

        return AccionesIaHelper::respuesta_de_propuesta(
            $creada,
            ($programada ? 'Programar para el ' . $programada->format('d/m/Y H:i') . ' una publicación en ' : 'Publicar ahora en ') . self::nombre_de_destinos($pedido['destinos']) . '.',
            ['destinos' => $pedido['destinos'], 'programada_para' => $programada ? $programada->format('Y-m-d H:i') : null]
        );
    }

    /**
     * Publica o programa al confirmar la tarjeta (corre con la transacción del ejecutor ya cerrada: sale a Meta).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessageAction  $accion
     * @return array  resultado {texto}
     *
     * @throws AccionIaException  422 si ya no se puede hacer o si no salió nada (la tarjeta sigue confirmable).
     */
    public static function ejecutar(ContextoDeCargaIa $contexto, AiMessageAction $accion)
    {
        $datos = is_array($accion->datos) ? $accion->datos : [];

        if (empty($datos['destinos']) || !is_array($datos['destinos']) || !isset($datos['texto'])) {

            throw new AccionIaException(422, 'Esta tarjeta no tiene ninguna publicación para hacer. Pedímela de nuevo.');
        }

        $conexion = new MetaConexionService();

        $conector = $conexion->conector($contexto->owner_id);

        $falla = $conexion->falla_si_no_usable($conector);

        if ($falla) {

            throw new AccionIaException(422, $falla['message']);
        }

        $extra = is_array($conector->extra_config) ? $conector->extra_config : [];

        // Si el dueño cambió de Página mientras la tarjeta esperaba, no se publica en una que no vio.
        if ((isset($datos['pagina_id']) ? (string) $datos['pagina_id'] : '') !== (isset($extra['pagina_id']) ? (string) $extra['pagina_id'] : '')
            || (isset($datos['instagram_id']) ? (string) $datos['instagram_id'] : '') !== (isset($extra['instagram_id']) ? (string) $extra['instagram_id'] : '')) {

            throw new AccionIaException(422, 'Cambió la Página o la cuenta de Instagram elegida desde que armé esta tarjeta. Pedime la publicación de nuevo.');
        }

        $servicio = new MetaPublicacionService();

        $pedido = $servicio->validar_pedido([
            'destinos'       => $datos['destinos'],
            'texto'          => $datos['texto'],
            'imagen_url'     => isset($datos['imagen_url']) ? $datos['imagen_url'] : null,
            'programar_para' => isset($datos['programada_para']) ? $datos['programada_para'] : null,
        ], $extra);

        if (isset($pedido['error'])) {

            throw new AccionIaException(422, $pedido['error'] . ' Pedime la publicación de nuevo.');
        }

        $fila = $servicio->registrar_y_publicar($contexto->owner_id, $accion->id, [
            'destinos'        => $pedido['destinos'],
            'texto'           => $pedido['texto'],
            'imagen_url'      => $pedido['imagen_url'],
            'programada_para' => $pedido['programada_para'] ? $pedido['programada_para']->format('Y-m-d H:i:s') : null,
        ]);

        $donde = self::nombre_de_destinos($fila->destinos_como_lista());

        switch ($fila->estado) {

            case MetaPublicacion::ESTADO_PENDIENTE:

                return ['texto' => 'Listo: dejé programada la publicación en ' . $donde . ' para el ' . $fila->programada_para->format('d/m/Y H:i') . '. Si querés cambiarla, pedime que la cancele.'];

            case MetaPublicacion::ESTADO_PUBLICADA:

                return ['texto' => 'Listo: publiqué en ' . $donde . '.'];

            case MetaPublicacion::ESTADO_PARCIAL:

                return ['texto' => 'Se publicó en parte: salió en ' . (!empty($fila->facebook_post_id) ? 'Facebook, pero en Instagram no' : 'Instagram, pero en Facebook no') . ' (' . (string) $fila->error . '). Esta tarjeta no se vuelve a ejecutar: si querés completar el otro destino, pedime una publicación nueva sólo para ese.'];

            case MetaPublicacion::ESTADO_PUBLICANDO:

                return ['texto' => 'La publicación en ' . $donde . ' se está enviando en este momento.'];

            default:

                throw new AccionIaException(422, 'No se pudo publicar: ' . (string) $fila->error);
        }
    }

    /**
     * «Facebook», «Instagram» o «Facebook e Instagram».
     *
     * @param  array<int, string>  $destinos
     * @return string
     */
    protected static function nombre_de_destinos(array $destinos)
    {
        $nombres = [];

        foreach ($destinos as $destino) {

            $nombres[] = $destino === 'instagram' ? 'Instagram' : 'Facebook';
        }

        return implode(' e ', $nombres);
    }
}
