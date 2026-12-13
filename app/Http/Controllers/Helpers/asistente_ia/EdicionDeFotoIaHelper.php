<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use App\Models\AiMessageImagen;
use App\Models\Article;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Intervention\Image\ImageManager;

/**
 * EDITAR Y MOSTRAR LAS FOTOS DE LA CONVERSACIÓN (misión asistente-diario-20261213, M4, M5 y M6).
 *
 * 🔴 LOS CASOS REALES (informe del 13/12, Truvari):
 *  - M4 (conv 1215): el dueño pidió ver por WhatsApp la foto candidata que el asistente había encontrado y cuánto medía.
 *    «Desde acá no puedo adjuntarte la imagen… la podés ver en la tarjeta pendiente del sistema»: por WhatsApp no hay
 *    tarjeta, y la foto (guardada en el disco privado, colgada del mensaje del ASISTENTE) no tenía cómo viajar.
 *  - M5: «recortá la foto de arriba, que sobra, y que quede del mismo tamaño que la principal».
 *  - M6 (conv 1191): el dueño mandó su logo y pidió ponérselo como marca de agua a las fotos.
 *
 * Tres herramientas, SIN tarjeta propia (no tocan el negocio): arman una foto, la dejan colgada del mensaje del asistente
 * como una imagen más de la conversación (`imagen_id` nuevo) y devuelven un LINK público con token (el mismo mecanismo que
 * `ajustar_foto_a_medida`: FotoAMedidaIaHelper::guardar_link) y el adjunto `adjuntos_de_la_respuesta` para que la persona
 * la vea por el canal. Para dejarla en un artículo, la confirmación es la tarjeta de siempre: `proponer_foto_articulo`
 * con ese `imagen_id`.
 *
 *  - mostrar_foto_de_la_conversacion: manda por el canal una foto que ya está en la conversación, con sus medidas.
 *  - recortar_foto: recorta por bordes (porcentajes) o a la proporción de la portada de un artículo. Nunca agranda ni deforma.
 *  - poner_marca_de_agua: superpone el logo que mandó la persona sobre una foto (o la portada de un artículo).
 *
 * 🔴 DE DÓNDE SALEN LAS FOTOS: sólo de las conversaciones de esta persona en este canal y del dueño de la cuenta, de las
 * últimas FotosDeLaConversacionIaHelper::HORAS horas (FotoAMedidaIaHelper::foto): un `imagen_id` ajeno es «no está».
 *
 * Usa Intervention Image 2 (ya está en composer.json) con GD. Antes de decodificar se mira la memoria
 * (FotoAMedidaIaHelper::alcanza_la_memoria): pasarse del memory_limit es un fatal que ningún catch agarra.
 *
 * PHP 7.4: sin match, sin str_contains, sin nullsafe, sin argumentos nombrados, sin union types.
 */
class EdicionDeFotoIaHelper
{
    /** Los nombres de las tres herramientas. */
    const MOSTRAR = 'mostrar_foto_de_la_conversacion';
    const RECORTAR = 'recortar_foto';
    const MARCA_DE_AGUA = 'poner_marca_de_agua';

    /** Permiso para leer la portada de un artículo. */
    const PERMISO_DE_ARTICULOS = 'article.index';

    /** Tope de recorte por borde (%) y suma máxima por eje (exclusiva): no se puede dejar la foto en la nada. */
    const RECORTE_MAXIMO_POR_BORDE = 45;
    const RECORTE_SUMA_MAXIMA_POR_EJE = 90;

    /** Las posiciones de la marca de agua y su equivalente en Intervention. */
    const POSICIONES = [
        'abajo_derecha'   => 'bottom-right',
        'abajo_izquierda' => 'bottom-left',
        'arriba_derecha'  => 'top-right',
        'arriba_izquierda' => 'top-left',
        'centro'          => 'center',
    ];

    /** Opacidad (%) y tamaño (% del ancho de la base) de la marca, con sus topes y defaults; el margen es % del ancho. */
    const OPACIDAD_MINIMA = 10;
    const OPACIDAD_MAXIMA = 100;
    const OPACIDAD_POR_DEFECTO = 50;
    const TAMANO_MINIMO = 5;
    const TAMANO_MAXIMO = 60;
    const TAMANO_POR_DEFECTO = 25;
    const MARGEN_PORCENTAJE = 3;

    /** Calidad del jpg del link. */
    const CALIDAD = 90;

    // =====================================================================================
    // mostrar_foto_de_la_conversacion
    // =====================================================================================

    /**
     * La herramienta mostrar_foto_de_la_conversacion: manda por el canal una foto que ya está en la conversación.
     *
     * Sin `imagen_id` elige, en este orden: la foto de la tarjeta `foto_articulo` propuesta más reciente; la última foto
     * colgada de un mensaje del ASISTENTE (candidata de internet, ajustada, recortada); la última que mandó la persona.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessage|null  $mensaje  El assistant en curso.
     * @param  array  $input  imagen_id (opcional)
     * @return array
     */
    public static function mostrar(ContextoDeCargaIa $contexto, $mensaje, array $input)
    {
        $imagen_id = EntradaDeCargaIa::valor($input, 'imagen_id');

        $foto = EntradaDeCargaIa::vacio($imagen_id)
            ? self::foto_por_defecto($contexto)
            : FotoAMedidaIaHelper::foto($contexto, $imagen_id);

        if (is_null($foto)) {

            return RespuestaDeCargaIa::error(
                'No encontré esa foto en esta conversación. Si la persona habla de una foto que mandó, pedile que la mande de nuevo; '
                . 'si me pasaste un imagen_id, tiene que ser de una foto de esta conversación de las últimas ' . FotosDeLaConversacionIaHelper::HORAS . ' horas.'
            );
        }

        $binario = AsistenteImagenHelper::binario($foto);

        if (is_null($binario)) {

            return RespuestaDeCargaIa::error('La foto ya no está guardada en el sistema: pedile a la persona que la mande de nuevo.');
        }

        $medidas = @getimagesizefromstring($binario);

        if ($medidas === false) {

            return RespuestaDeCargaIa::error('No pude leer esa foto. Decíselo a la persona tal cual; no inventes otro motivo.');
        }

        $ancho = (int) $medidas[0];
        $alto = (int) $medidas[1];

        $respuesta = [
            'ok'        => true,
            'imagen_id' => (int) $foto->id,
            'ancho'     => $ancho,
            'alto'      => $alto,
            'peso_kb'   => round(strlen($binario) / 1024, 2),
        ];

        $imagen = self::abrir($binario, $ancho, $alto);

        if (is_null($imagen)) {

            return RespuestaDeCargaIa::error('No pude procesar esa foto por una falla del sistema. Decíselo a la persona tal cual; no inventes otro motivo.');
        }

        $respuesta = array_merge($respuesta, self::link_y_adjunto($contexto, $mensaje, $imagen, $ancho, $alto, 'Foto encontrada'));

        $respuesta['nota'] = 'La foto va adjunta a tu respuesta: decile sus medidas (' . $ancho . ' × ' . $alto . ' px). '
            . (!empty($respuesta['link']) ? 'El link es el mismo adjunto; no hace falta pegarlo. ' : 'No pude armar el link: ' . (isset($respuesta['sin_link']) ? $respuesta['sin_link'] : '') . ' Decíselo tal cual. ')
            . 'Nunca la mandes a ver una tarjeta ni una pantalla del sistema. Para ponerla en un artículo, proponer_foto_articulo con imagen_id ' . (int) $foto->id . '.';

        return $respuesta;
    }

    // =====================================================================================
    // recortar_foto
    // =====================================================================================

    /**
     * La herramienta recortar_foto: recorta una foto por bordes o a la proporción de la portada de un artículo.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessage|null  $mensaje
     * @param  array  $input  imagen_id, arriba, abajo, izquierda, derecha, igualar_a_articulo_id, quitar_de
     * @return array
     */
    public static function recortar(ContextoDeCargaIa $contexto, $mensaje, array $input)
    {
        $bordes = self::bordes_pedidos($input);

        if (RespuestaDeCargaIa::es_negativa($bordes)) {

            return $bordes;
        }

        $igualar = EntradaDeCargaIa::valor($input, 'igualar_a_articulo_id');
        $quiere_igualar = !EntradaDeCargaIa::vacio($igualar);

        if ($quiere_igualar && array_sum($bordes) > 0) {

            return RespuestaDeCargaIa::error('Mandá una de las dos formas de recortar: los porcentajes de los bordes o igualar_a_articulo_id, no las dos.');
        }

        if (!$quiere_igualar && array_sum($bordes) <= 0) {

            return RespuestaDeCargaIa::error(
                'Decime cuánto recortar: un porcentaje de arriba, abajo, izquierda o derecha (por ejemplo 15 % de arriba), '
                . 'o con qué artículo igualar la proporción de la foto principal.'
            );
        }

        $objetivo = null;

        if ($quiere_igualar) {

            $objetivo = self::proporcion_de_la_portada($contexto, $igualar);

            if (RespuestaDeCargaIa::es_negativa($objetivo)) {

                return $objetivo;
            }
        }

        $foto = FotoAMedidaIaHelper::foto($contexto, EntradaDeCargaIa::valor($input, 'imagen_id'));

        if (is_null($foto)) {

            return RespuestaDeCargaIa::error(
                'No encontré esa foto en esta conversación. Si la persona habla de una foto que mandó, pedile que la mande de nuevo; '
                . 'si me pasaste un imagen_id, tiene que ser de una foto de esta conversación de las últimas ' . FotosDeLaConversacionIaHelper::HORAS . ' horas.'
            );
        }

        $binario = AsistenteImagenHelper::binario($foto);

        if (is_null($binario)) {

            return RespuestaDeCargaIa::error('La foto ya no está guardada en el sistema: pedile a la persona que la mande de nuevo.');
        }

        $medidas = @getimagesizefromstring($binario);

        if ($medidas === false) {

            return RespuestaDeCargaIa::error('No pude leer esa foto. Decíselo a la persona tal cual; no inventes otro motivo.');
        }

        $ancho_original = (int) $medidas[0];
        $alto_original = (int) $medidas[1];

        // El rectángulo que queda: [x, y, ancho, alto].
        $recuadro = $quiere_igualar
            ? self::recuadro_a_la_proporcion($ancho_original, $alto_original, $objetivo['ancho'], $objetivo['alto'], EntradaDeCargaIa::texto($input, 'quitar_de'))
            : self::recuadro_por_bordes($ancho_original, $alto_original, $bordes);

        if (is_null($recuadro)) {

            return RespuestaDeCargaIa::error(
                $quiere_igualar
                    ? 'Esa foto ya tiene la misma proporción que la foto principal del artículo (' . $objetivo['ancho'] . ' × ' . $objetivo['alto'] . ' px): no hay nada que recortar.'
                    : 'Con esos porcentajes la foto quedaría sin nada: pedile a la persona un recorte más chico.'
            );
        }

        $imagen = self::abrir($binario, $recuadro[2], $recuadro[3]);

        if (is_null($imagen)) {

            return RespuestaDeCargaIa::error('No pude procesar esa foto por una falla del sistema. Decíselo a la persona tal cual; no inventes otro motivo.');
        }

        try {

            $imagen->crop($recuadro[2], $recuadro[3], $recuadro[0], $recuadro[1]);

        } catch (\Throwable $e) {

            Log::warning('EdicionDeFotoIaHelper: no se pudo recortar la foto.', ['error' => $e->getMessage()]);

            return RespuestaDeCargaIa::error('No pude recortar esa foto por una falla del sistema. Decíselo a la persona tal cual; no inventes otro motivo.');
        }

        $respuesta = self::resultado_de_la_edicion($contexto, $mensaje, $imagen, 'Foto recortada');

        if (RespuestaDeCargaIa::es_negativa($respuesta)) {

            return $respuesta;
        }

        // La original ya cumplió: deja de ser «la foto sin usar» que toma por defecto proponer_foto_articulo.
        self::sellar([(int) $foto->id]);

        $respuesta['imagen_original'] = (int) $foto->id;
        $respuesta['tamano_original'] = $ancho_original . ' × ' . $alto_original . ' px';
        $respuesta['nota'] = 'La foto quedó en ' . $respuesta['ancho'] . ' × ' . $respuesta['alto'] . ' px, recortada sin agrandar ni deformar; va adjunta a tu respuesta '
            . '(la original no se tocó). ' . self::nota_para_dejarla_en_un_articulo($respuesta);

        return $respuesta;
    }

    // =====================================================================================
    // poner_marca_de_agua
    // =====================================================================================

    /**
     * La herramienta poner_marca_de_agua: superpone el logo sobre una foto (o la portada de un artículo).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessage|null  $mensaje
     * @param  array  $input  imagen_id, articulo_id, articulo, logo_imagen_id, posicion, opacidad, tamano
     * @return array
     */
    public static function poner_marca_de_agua(ContextoDeCargaIa $contexto, $mensaje, array $input)
    {
        $posicion = EntradaDeCargaIa::texto($input, 'posicion');
        $posicion = $posicion === '' ? 'abajo_derecha' : $posicion;

        if (!isset(self::POSICIONES[$posicion])) {

            return RespuestaDeCargaIa::error('La posición tiene que ser una de: ' . implode(', ', array_keys(self::POSICIONES)) . '.');
        }

        $opacidad = self::entero_en_rango(EntradaDeCargaIa::valor($input, 'opacidad'), self::OPACIDAD_POR_DEFECTO, self::OPACIDAD_MINIMA, self::OPACIDAD_MAXIMA);
        $tamano = self::entero_en_rango(EntradaDeCargaIa::valor($input, 'tamano'), self::TAMANO_POR_DEFECTO, self::TAMANO_MINIMO, self::TAMANO_MAXIMO);

        if (is_null($opacidad)) {

            return RespuestaDeCargaIa::error('La opacidad va de ' . self::OPACIDAD_MINIMA . ' a ' . self::OPACIDAD_MAXIMA . ' (en %). Si la persona no dijo, no la mandes: se usa ' . self::OPACIDAD_POR_DEFECTO . '.');
        }

        if (is_null($tamano)) {

            return RespuestaDeCargaIa::error('El tamaño del logo va de ' . self::TAMANO_MINIMO . ' a ' . self::TAMANO_MAXIMO . ' (en % del ancho de la foto). Si la persona no dijo, no lo mandes: se usa ' . self::TAMANO_POR_DEFECTO . '.');
        }

        // 1. La base: una foto de la conversación o la portada de un artículo.
        $base = self::base_de_la_marca($contexto, $input);

        if (RespuestaDeCargaIa::es_negativa($base)) {

            return $base;
        }

        // 2. El logo: el imagen_id que se pase o la última foto que mandó la persona.
        $logo_foto = FotoAMedidaIaHelper::foto($contexto, EntradaDeCargaIa::valor($input, 'logo_imagen_id'));

        if (is_null($logo_foto) || (!is_null($base['foto_id']) && (int) $logo_foto->id === (int) $base['foto_id'])) {

            return RespuestaDeCargaIa::error(
                'No encontré el logo. Pedile a la persona que lo mande como foto (si tiene fondo, mejor en PNG sin fondo) '
                . 'o pasame el logo_imagen_id de una foto de esta conversación de las últimas ' . FotosDeLaConversacionIaHelper::HORAS . ' horas.'
            );
        }

        $binario_del_logo = AsistenteImagenHelper::binario($logo_foto);

        if (is_null($binario_del_logo)) {

            return RespuestaDeCargaIa::error('El logo ya no está guardado en el sistema: pedile a la persona que lo mande de nuevo.');
        }

        // El logo también se mide ANTES de abrirlo: un logo gigante tumba el turno con un fatal que ningún catch agarra.
        $medidas_del_logo = @getimagesizefromstring($binario_del_logo);

        if ($medidas_del_logo === false) {

            return RespuestaDeCargaIa::error('No pude leer el logo: pedile a la persona que lo mande de nuevo (mejor en PNG).');
        }

        if (!FotoAMedidaIaHelper::alcanza_la_memoria($binario_del_logo, (int) $medidas_del_logo[0], (int) $medidas_del_logo[1])) {

            return RespuestaDeCargaIa::error('El logo es más grande de lo que el sistema puede procesar ahora (' . (int) $medidas_del_logo[0] . ' × ' . (int) $medidas_del_logo[1] . ' px). Pedile a la persona un logo más chico (por ejemplo de 1000 px de lado).');
        }

        $ancho = (int) $base['ancho'];
        $alto = (int) $base['alto'];

        // Antes de decodificar nada: un fatal por memoria no lo agarra ningún catch y se cae el turno.
        if (!FotoAMedidaIaHelper::alcanza_la_memoria($base['binario'], $ancho, $alto)) {

            return RespuestaDeCargaIa::error('Esa foto es más grande de lo que el sistema puede procesar ahora. Probá con una foto más chica.');
        }

        try {

            $manager = new ImageManager();

            $imagen = $manager->make($base['binario']);

            $logo = $manager->make($binario_del_logo);

            // El logo a tamano % del ancho de la base, sin deformar; la altura sigue su proporción.
            $ancho_del_logo = max(1, (int) round($ancho * $tamano / 100));

            $logo->resize($ancho_del_logo, null, function ($constraint) {
                $constraint->aspectRatio();
            });

            $logo->opacity($opacidad);

            $margen = (int) round($ancho * self::MARGEN_PORCENTAJE / 100);

            $imagen->insert($logo, self::POSICIONES[$posicion], $posicion === 'centro' ? 0 : $margen, $posicion === 'centro' ? 0 : $margen);

            $logo->destroy();

        } catch (\Throwable $e) {

            Log::warning('EdicionDeFotoIaHelper: no se pudo poner la marca de agua.', ['error' => $e->getMessage()]);

            return RespuestaDeCargaIa::error('No pude poner la marca de agua por una falla del sistema. Decíselo a la persona tal cual; no inventes otro motivo.');
        }

        $respuesta = self::resultado_de_la_edicion($contexto, $mensaje, $imagen, 'Foto con marca de agua');

        if (RespuestaDeCargaIa::es_negativa($respuesta)) {

            return $respuesta;
        }

        // El logo (y la foto base, si era de la conversación) ya se usaron: no son el default de proponer_foto_articulo.
        self::sellar([(int) $logo_foto->id, is_null($base['foto_id']) ? 0 : (int) $base['foto_id']]);

        $respuesta['logo_imagen_id'] = (int) $logo_foto->id;
        $respuesta['posicion'] = $posicion;
        $respuesta['opacidad'] = $opacidad;
        $respuesta['tamano'] = $tamano;
        $respuesta['nota'] = 'La foto quedó en ' . $respuesta['ancho'] . ' × ' . $respuesta['alto'] . ' px con el logo (' . str_replace('_', ' ', $posicion) . ', ' . $opacidad
            . '% de opacidad, ' . $tamano . '% del ancho); va adjunta a tu respuesta para que la persona vea cómo queda. Si el logo se ve con un recuadro, '
            . 'pedile el logo en PNG sin fondo. ' . self::nota_para_dejarla_en_un_articulo($respuesta);

        return $respuesta;
    }

    // =====================================================================================
    // Lo que usa la propuesta de foto de artículo (M4)
    // =====================================================================================

    /**
     * El adjunto (link + medidas) de una foto de la conversación, para que la persona vea por WhatsApp lo que va a
     * confirmar. null si no se pudo armar (sin base pública, foto ilegible): la propuesta sigue sin adjunto.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessage|null  $mensaje
     * @param  AiMessageImagen  $foto
     * @return array|null  {tipo, url, texto}
     */
    public static function adjunto_de_una_foto(ContextoDeCargaIa $contexto, $mensaje, AiMessageImagen $foto)
    {
        try {

            $binario = AsistenteImagenHelper::binario($foto);

            if (is_null($binario)) {

                return null;
            }

            $medidas = @getimagesizefromstring($binario);

            if ($medidas === false) {

                return null;
            }

            $imagen = self::abrir($binario, (int) $medidas[0], (int) $medidas[1]);

            if (is_null($imagen)) {

                return null;
            }

            $armado = self::link_y_adjunto($contexto, $mensaje, $imagen, (int) $medidas[0], (int) $medidas[1], 'Foto encontrada');

            return isset($armado['adjuntos_de_la_respuesta'][0]) ? $armado['adjuntos_de_la_respuesta'][0] : null;

        } catch (\Throwable $e) {

            Log::warning('EdicionDeFotoIaHelper: no se pudo armar el adjunto de la foto.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    // =====================================================================================
    // La foto editada en el turno siguiente (ronda 2 de asistente-diario-20261213)
    // =====================================================================================

    /**
     * La última foto que ARMÓ el asistente en esta conversación (recortada, con marca de agua o ajustada) y todavía no se
     * usó, de las últimas HORAS horas; null si no hay. Se reconoce por el sufijo del archivo (FotoAMedidaIaHelper).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @return AiMessageImagen|null
     */
    public static function ultima_foto_editada(ContextoDeCargaIa $contexto)
    {
        if (!($contexto->conversation instanceof AiConversation)) {

            return null;
        }

        $conversation_id = (int) $contexto->conversation->id;

        return AiMessageImagen::where('user_id', (int) $contexto->owner_id)
            ->sinGestionar()
            ->where('path', 'LIKE', '%' . FotoAMedidaIaHelper::SUFIJO_DE_FOTO_EDITADA . '.webp')
            ->where('created_at', '>=', Carbon::now()->subHours(FotosDeLaConversacionIaHelper::HORAS))
            ->whereHas('message', function ($q) use ($conversation_id) {
                $q->where('ai_conversation_id', $conversation_id)->where('rol', 'assistant');
            })
            ->orderBy('id', 'DESC')
            ->first();
    }

    /**
     * La marca del historial con las fotos que armó el asistente en un mensaje suyo: «[Foto que armaste] [imagen_id 12]»,
     * como las del dueño, para que el turno siguiente pueda decir «ponésela al barril» con ese id. '' si no hay.
     *
     * @param  AiMessage  $mensaje  Un mensaje del asistente.
     * @return string
     */
    public static function marca_de_historial(AiMessage $mensaje)
    {
        $ids = AiMessageImagen::where('ai_message_id', (int) $mensaje->id)
            ->where('path', 'LIKE', '%' . FotoAMedidaIaHelper::SUFIJO_DE_FOTO_EDITADA . '.webp')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        if (!count($ids)) {

            return '';
        }

        return (count($ids) === 1 ? '[Foto que armaste]' : '[' . count($ids) . ' fotos que armaste]') . ' [imagen_id ' . implode(', ', $ids) . ']';
    }

    /**
     * Marca fotos como usadas (gestionada_at) para que no sean «la última foto sin usar» por defecto. Ignora los ids <= 0.
     *
     * @param  array<int,int>  $ids
     * @return void
     */
    protected static function sellar(array $ids)
    {
        $ids = array_values(array_filter($ids, function ($id) {
            return (int) $id > 0;
        }));

        if (!count($ids)) {

            return;
        }

        AiMessageImagen::whereIn('id', $ids)->whereNull('gestionada_at')->update(['gestionada_at' => Carbon::now()]);
    }

    // =====================================================================================
    // Lecturas y cuentas
    // =====================================================================================

    /**
     * La foto que se muestra cuando no se pasa `imagen_id`: la de la tarjeta de foto de artículo propuesta más reciente
     * de esta conversación; si no, la última foto colgada de un mensaje del asistente; si no, la última que mandó la persona.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @return AiMessageImagen|null
     */
    protected static function foto_por_defecto(ContextoDeCargaIa $contexto)
    {
        if (!($contexto->conversation instanceof AiConversation)) {

            return null;
        }

        // 1. La foto de la tarjeta propuesta más reciente.
        $tarjetas = AiMessageAction::where('ai_conversation_id', $contexto->conversation->id)
            ->where('tipo', AiMessageAction::TIPO_FOTO_ARTICULO)
            ->where('estado', AiMessageAction::ESTADO_PROPUESTA)
            ->orderBy('id', 'DESC')
            ->get();

        foreach ($tarjetas as $tarjeta) {

            $datos = is_array($tarjeta->datos) ? $tarjeta->datos : [];

            if (isset($datos['imagen_id'])) {

                $foto = FotoAMedidaIaHelper::foto($contexto, $datos['imagen_id']);

                if (!is_null($foto)) {

                    return $foto;
                }
            }
        }

        // 2 y 3. La última del asistente y, si no hay, la última de la persona.
        $conversaciones = FotosDeLaConversacionIaHelper::conversaciones_del_mismo_canal($contexto);

        $desde = Carbon::now()->subHours(FotosDeLaConversacionIaHelper::HORAS);

        foreach (['assistant', 'user'] as $rol) {

            $foto = AiMessageImagen::where('user_id', (int) $contexto->owner_id)
                ->where('created_at', '>=', $desde)
                ->whereHas('message', function ($q) use ($conversaciones, $rol) {
                    $q->whereIn('ai_conversation_id', $conversaciones)->where('rol', $rol);
                })
                ->orderBy('ai_message_id', 'DESC')
                ->orderBy('orden', 'DESC')
                ->orderBy('id', 'DESC')
                ->first();

            if (!is_null($foto)) {

                return $foto;
            }
        }

        return null;
    }

    /**
     * Abre el binario con Intervention, si alcanza la memoria para la imagen original más una copia del tamaño de salida.
     *
     * @param  string  $binario
     * @param  int  $ancho_de_salida
     * @param  int  $alto_de_salida
     * @return \Intervention\Image\Image|null
     */
    protected static function abrir($binario, $ancho_de_salida, $alto_de_salida)
    {
        if (!FotoAMedidaIaHelper::alcanza_la_memoria($binario, (int) $ancho_de_salida, (int) $alto_de_salida)) {

            return null;
        }

        try {

            return (new ImageManager())->make((string) $binario);

        } catch (\Throwable $e) {

            Log::warning('EdicionDeFotoIaHelper: no se pudo abrir la foto.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * El link para bajar la foto (jpg) y el adjunto para verla por el canal.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessage|null  $mensaje
     * @param  \Intervention\Image\Image  $imagen
     * @param  int  $ancho
     * @param  int  $alto
     * @param  string  $etiqueta  «Foto encontrada», «Foto recortada»…
     * @return array  link, nombre_archivo, vence, adjuntos_de_la_respuesta (o link null y sin_link)
     */
    protected static function link_y_adjunto(ContextoDeCargaIa $contexto, $mensaje, $imagen, $ancho, $alto, $etiqueta)
    {
        $link = FotoAMedidaIaHelper::guardar_link($contexto, $mensaje, $imagen, FotoAMedidaIaHelper::FORMATO_JPG, $ancho, $alto);

        if (isset($link['error'])) {

            return ['link' => null, 'sin_link' => $link['error']];
        }

        return [
            'link'                     => $link['link'],
            'nombre_archivo'           => $link['nombre'],
            'vence'                    => $link['vence'],
            'adjuntos_de_la_respuesta' => [[
                'tipo'  => 'imagen',
                'url'   => $link['link'],
                'texto' => $etiqueta . ': ' . (int) $ancho . ' × ' . (int) $alto . ' px',
            ]],
        ];
    }

    /**
     * Guarda la foto editada como imagen NUEVA de la conversación (colgada del asistente) y arma el link y el adjunto.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  AiMessage|null  $mensaje
     * @param  \Intervention\Image\Image  $imagen
     * @param  string  $etiqueta
     * @return array
     */
    protected static function resultado_de_la_edicion(ContextoDeCargaIa $contexto, $mensaje, $imagen, $etiqueta)
    {
        $ancho = (int) $imagen->width();
        $alto = (int) $imagen->height();

        $nueva = FotoAMedidaIaHelper::guardar_en_la_conversacion($mensaje, $contexto->owner_id, $imagen);

        if (is_null($nueva)) {

            return RespuestaDeCargaIa::error('No pude guardar la foto nueva por una falla del sistema. Decíselo a la persona tal cual; no inventes otro motivo.');
        }

        $respuesta = [
            'ok'        => true,
            'imagen_id' => (int) $nueva->id,
            'ancho'     => $ancho,
            'alto'      => $alto,
        ];

        return array_merge($respuesta, self::link_y_adjunto($contexto, $mensaje, $imagen, $ancho, $alto, $etiqueta));
    }

    /**
     * Lo que sigue para dejar la foto en un artículo: la confirmación es la tarjeta de siempre.
     *
     * @param  array  $respuesta
     * @return string
     */
    protected static function nota_para_dejarla_en_un_articulo(array $respuesta)
    {
        return 'Para que quede en un artículo, proponer_foto_articulo con imagen_id ' . (int) $respuesta['imagen_id']
            . ' (si va a reemplazar la portada, decilo): esa tarjeta es la confirmación, y no digas que ya quedó puesta antes de que la persona confirme.'
            . (empty($respuesta['link']) ? ' No hay link: ' . (isset($respuesta['sin_link']) ? $respuesta['sin_link'] : '') . ' Decíselo tal cual; no inventes un link.' : '');
    }

    /**
     * Los cuatro bordes pedidos, en % y validados: ['arriba' =>, 'abajo' =>, 'izquierda' =>, 'derecha' =>] o el error.
     *
     * @param  array  $input
     * @return array
     */
    protected static function bordes_pedidos(array $input)
    {
        $bordes = [];

        foreach (['arriba', 'abajo', 'izquierda', 'derecha'] as $borde) {

            $valor = EntradaDeCargaIa::valor($input, $borde);

            if (EntradaDeCargaIa::vacio($valor)) {

                $bordes[$borde] = 0.0;

                continue;
            }

            if (is_string($valor)) {

                $valor = str_replace(',', '.', trim(str_replace('%', '', $valor)));
            }

            if (!is_numeric($valor) || (float) $valor < 0 || (float) $valor > self::RECORTE_MAXIMO_POR_BORDE) {

                return RespuestaDeCargaIa::error(
                    'El recorte de "' . $borde . '" tiene que ser un porcentaje entre 0 y ' . self::RECORTE_MAXIMO_POR_BORDE
                    . '. Si la persona pidió más, decile que el tope por borde es ' . self::RECORTE_MAXIMO_POR_BORDE . ' %.'
                );
            }

            $bordes[$borde] = (float) $valor;
        }

        if ($bordes['arriba'] + $bordes['abajo'] >= self::RECORTE_SUMA_MAXIMA_POR_EJE || $bordes['izquierda'] + $bordes['derecha'] >= self::RECORTE_SUMA_MAXIMA_POR_EJE) {

            return RespuestaDeCargaIa::error('Arriba más abajo (o izquierda más derecha) tiene que dar menos de ' . self::RECORTE_SUMA_MAXIMA_POR_EJE . ' %: si no, la foto casi desaparece.');
        }

        return $bordes;
    }

    /**
     * El rectángulo [x, y, ancho, alto] que queda al sacar esos porcentajes de cada borde, o null si no queda nada.
     *
     * @param  int  $ancho
     * @param  int  $alto
     * @param  array  $bordes
     * @return array|null
     */
    protected static function recuadro_por_bordes($ancho, $alto, array $bordes)
    {
        $izquierda = (int) round($ancho * $bordes['izquierda'] / 100);
        $derecha = (int) round($ancho * $bordes['derecha'] / 100);
        $arriba = (int) round($alto * $bordes['arriba'] / 100);
        $abajo = (int) round($alto * $bordes['abajo'] / 100);

        $nuevo_ancho = $ancho - $izquierda - $derecha;
        $nuevo_alto = $alto - $arriba - $abajo;

        if ($nuevo_ancho < 1 || $nuevo_alto < 1 || ($nuevo_ancho === $ancho && $nuevo_alto === $alto)) {

            return null;
        }

        return [$izquierda, $arriba, $nuevo_ancho, $nuevo_alto];
    }

    /**
     * El rectángulo [x, y, ancho, alto] que deja la foto en la proporción del objetivo SIN agrandar ni deformar (sólo
     * recorta). `quitar_de` dice de qué lado sale lo que sobra: arriba/abajo (si sobra alto) o izquierda/derecha (si sobra
     * ancho); «parejo» (o un lado que no corresponde al eje que sobra) lo saca de los dos lados por igual.
     *
     * @param  int  $ancho
     * @param  int  $alto
     * @param  int  $objetivo_ancho
     * @param  int  $objetivo_alto
     * @param  string  $quitar_de
     * @return array|null  null si ya tiene esa proporción.
     */
    protected static function recuadro_a_la_proporcion($ancho, $alto, $objetivo_ancho, $objetivo_alto, $quitar_de)
    {
        $proporcion = $objetivo_ancho / $objetivo_alto;

        $quitar_de = mb_strtolower($quitar_de);

        if ($ancho / $alto > $proporcion) {

            // Sobra ancho: se achica el ancho y sale de los costados.
            $nuevo_ancho = max(1, (int) round($alto * $proporcion));
            $sobra = $ancho - $nuevo_ancho;

            if ($sobra <= 0) {

                return null;
            }

            $x = $quitar_de === 'izquierda' ? $sobra : ($quitar_de === 'derecha' ? 0 : (int) floor($sobra / 2));

            return [$x, 0, $nuevo_ancho, $alto];
        }

        // Sobra alto: se achica el alto y sale de arriba, de abajo o de los dos.
        $nuevo_alto = max(1, (int) round($ancho / $proporcion));
        $sobra = $alto - $nuevo_alto;

        if ($sobra <= 0) {

            return null;
        }

        $y = $quitar_de === 'arriba' ? $sobra : ($quitar_de === 'abajo' ? 0 : (int) floor($sobra / 2));

        return [0, $y, $ancho, $nuevo_alto];
    }

    /**
     * Las medidas de la portada de un artículo del negocio, o la respuesta de error. Pide el permiso de ver artículos y
     * que la portada sea un archivo de este frente (si es una URL externa no hay cómo leerla).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  mixed  $articulo_id
     * @return array|array{ancho: int, alto: int}
     */
    protected static function proporcion_de_la_portada(ContextoDeCargaIa $contexto, $articulo_id)
    {
        $portada = self::portada_del_articulo($contexto, $articulo_id);

        if (RespuestaDeCargaIa::es_negativa($portada)) {

            return $portada;
        }

        if (is_null($portada['ruta'])) {

            return RespuestaDeCargaIa::error(
                'No puedo leer la foto principal de "' . $portada['nombre'] . '" (' . $portada['motivo'] . '): decime cuánto recortar (por ejemplo 15 % de arriba).'
            );
        }

        return ['ancho' => (int) $portada['ancho'], 'alto' => (int) $portada['alto']];
    }

    /**
     * La portada de un artículo del negocio: ['nombre', 'ruta' (o null), 'motivo', 'ancho', 'alto'] o el error.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  mixed  $articulo_id
     * @return array
     */
    protected static function portada_del_articulo(ContextoDeCargaIa $contexto, $articulo_id)
    {
        if (!PermisosIaHelper::puede($contexto->persona, self::PERMISO_DE_ARTICULOS)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_permiso('lo que sale de las fotos de los artículos') . ' Necesita poder ver artículos.');
        }

        if (!is_numeric($articulo_id) || (int) $articulo_id <= 0) {

            return RespuestaDeCargaIa::error('El articulo_id tiene que ser el id de un artículo (el que devolvió otra herramienta).');
        }

        $articulo = Article::where('user_id', (int) $contexto->owner_id)->where('id', (int) $articulo_id)->first(['id', 'name']);

        if (is_null($articulo)) {

            return RespuestaDeCargaIa::error('No encontré ese artículo en este negocio.');
        }

        $nombre = trim((string) $articulo->name);

        $imagen = PropuestaFotoArticuloIaHelper::portada_del_articulo($articulo->id);

        if (is_null($imagen)) {

            return RespuestaDeCargaIa::error('El artículo "' . $nombre . '" no tiene foto principal: decime cuánto recortar (por ejemplo 15 % de arriba).');
        }

        $archivo = PropuestaFotoArticuloIaHelper::archivo_de_la_imagen($imagen);

        if (is_null($archivo['ruta'])) {

            return ['nombre' => $nombre, 'ruta' => null, 'motivo' => $archivo['motivo'] === 'externa' ? 'está en otro servidor' : 'el archivo no está', 'ancho' => 0, 'alto' => 0];
        }

        $medidas = @getimagesize($archivo['ruta']);

        if ($medidas === false) {

            return ['nombre' => $nombre, 'ruta' => null, 'motivo' => 'no se puede leer', 'ancho' => 0, 'alto' => 0];
        }

        return ['nombre' => $nombre, 'ruta' => $archivo['ruta'], 'motivo' => 'ok', 'ancho' => (int) $medidas[0], 'alto' => (int) $medidas[1]];
    }

    /**
     * La base de la marca de agua: ['binario', 'ancho', 'alto', 'foto_id' (o null)] o el error. Por `imagen_id` (foto de la
     * conversación) o por `articulo_id` / `articulo` (su portada, con el permiso de ver artículos).
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  array  $input
     * @return array
     */
    protected static function base_de_la_marca(ContextoDeCargaIa $contexto, array $input)
    {
        $imagen_id = EntradaDeCargaIa::valor($input, 'imagen_id');

        $articulo_id = EntradaDeCargaIa::valor($input, 'articulo_id');

        $articulo_texto = EntradaDeCargaIa::texto($input, 'articulo');

        if (EntradaDeCargaIa::vacio($imagen_id) && EntradaDeCargaIa::vacio($articulo_id) && $articulo_texto === '') {

            return RespuestaDeCargaIa::error('Decime sobre qué foto va la marca de agua: un articulo_id (su foto principal) o el imagen_id de una foto de la conversación.');
        }

        if (!EntradaDeCargaIa::vacio($imagen_id)) {

            $foto = FotoAMedidaIaHelper::foto($contexto, $imagen_id);

            if (is_null($foto)) {

                return RespuestaDeCargaIa::error('No encontré esa foto en esta conversación (tiene que ser de las últimas ' . FotosDeLaConversacionIaHelper::HORAS . ' horas).');
            }

            $binario = AsistenteImagenHelper::binario($foto);

            $medidas = is_null($binario) ? false : @getimagesizefromstring($binario);

            if ($medidas === false) {

                return RespuestaDeCargaIa::error('No pude leer esa foto: pedile a la persona que la mande de nuevo.');
            }

            return ['binario' => $binario, 'ancho' => (int) $medidas[0], 'alto' => (int) $medidas[1], 'foto_id' => (int) $foto->id];
        }

        if (EntradaDeCargaIa::vacio($articulo_id)) {

            $articulo_id = self::resolver_articulo_por_nombre($contexto, $articulo_texto);

            if (RespuestaDeCargaIa::es_negativa($articulo_id)) {

                return $articulo_id;
            }
        }

        $portada = self::portada_del_articulo($contexto, $articulo_id);

        if (RespuestaDeCargaIa::es_negativa($portada)) {

            return $portada;
        }

        if (is_null($portada['ruta'])) {

            return RespuestaDeCargaIa::error('No puedo leer la foto principal de "' . $portada['nombre'] . '" (' . $portada['motivo'] . '): pedile a la persona que mande la foto y usá su imagen_id.');
        }

        $binario = @file_get_contents($portada['ruta']);

        if ($binario === false) {

            return RespuestaDeCargaIa::error('No pude leer la foto principal de "' . $portada['nombre'] . '".');
        }

        return ['binario' => $binario, 'ancho' => $portada['ancho'], 'alto' => $portada['alto'], 'foto_id' => null];
    }

    /**
     * El id de un artículo del negocio por su nombre (coincidencia parcial): el id si hay uno solo, o el error con los candidatos.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  string  $texto
     * @return int|array
     */
    protected static function resolver_articulo_por_nombre(ContextoDeCargaIa $contexto, $texto)
    {
        if (!PermisosIaHelper::puede($contexto->persona, self::PERMISO_DE_ARTICULOS)) {

            return RespuestaDeCargaIa::error(PermisosIaHelper::mensaje_sin_permiso('lo que sale de las fotos de los artículos') . ' Necesita poder ver artículos.');
        }

        $candidatos = Article::where('user_id', (int) $contexto->owner_id)
            ->where('name', 'LIKE', '%' . str_replace(['%', '_'], ['\\%', '\\_'], $texto) . '%')
            ->orderBy('name')
            ->limit(6)
            ->get(['id', 'name']);

        if (count($candidatos) === 1) {

            return (int) $candidatos[0]->id;
        }

        if (!count($candidatos)) {

            return RespuestaDeCargaIa::error('No encontré ningún artículo que se llame así. Buscalo primero y pasame su articulo_id.');
        }

        $nombres = [];

        foreach ($candidatos as $candidato) {

            $nombres[] = $candidato->name . ' (id ' . (int) $candidato->id . ')';
        }

        return RespuestaDeCargaIa::error('Hay más de un artículo con ese nombre: ' . implode('; ', $nombres) . '. Preguntale a la persona cuál y pasame su articulo_id.');
    }

    /**
     * Un entero dentro de [minimo, maximo]; el default si no vino; null si vino y no sirve.
     *
     * @param  mixed  $valor
     * @param  int  $por_defecto
     * @param  int  $minimo
     * @param  int  $maximo
     * @return int|null
     */
    protected static function entero_en_rango($valor, $por_defecto, $minimo, $maximo)
    {
        if (EntradaDeCargaIa::vacio($valor)) {

            return $por_defecto;
        }

        if (is_string($valor)) {

            $valor = str_replace(',', '.', trim(str_replace('%', '', $valor)));
        }

        if (!is_numeric($valor) || (float) $valor < $minimo || (float) $valor > $maximo) {

            return null;
        }

        return (int) round((float) $valor);
    }
}
