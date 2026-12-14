<?php

namespace App\Services\Meta;

use App\Http\Controllers\Helpers\ConsultasSistemaIaHelper;
use App\Models\MetaGuion;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * El inventario de los videos que el negocio ya tiene en su Página de Facebook y en Instagram, con sus métricas y una
 * propuesta de en qué etapa del embudo usar cada uno, más los guiones de los videos que hay que grabar (misión
 * meta-campanas-agente, 14/12/2026, etapa E3).
 *
 * 🔴 SÓLO LEE DE META (`GET`): ninguna escritura sale a Graph desde acá. `guardar_guion` escribe en la base local.
 *
 * Qué lee (contrato con enmienda 13, métricas vigentes):
 *   - Facebook, con el token de la PÁGINA (`GET {pagina}?fields=access_token`, no se guarda): `GET {pagina}/videos` con
 *     duración, enlace, comentarios y reacciones, y por video `GET {video}/video_insights?metric=total_video_views,
 *     total_video_avg_time_watched,total_video_complete_views` (requiere el permiso `read_insights`).
 *   - Instagram: `GET {ig}/media` (sólo los videos) y por reel `GET {media}/insights?metric=views,reach,saved,shares,
 *     total_interactions,ig_reels_avg_watch_time` (requiere `instagram_manage_insights`).
 *
 * Degradado: sin el permiso de métricas no se pide ningún insights; salen las métricas básicas y una nota «volver a conectar
 * con permisos nuevos». Un error de permisos de Graph (10, 200…) en las métricas de un video vuelve como nota y el resto del
 * inventario sale igual; sólo un token vencido (190) corta con el pedido de reconectar.
 *
 * Propuesta por etapa (determinista; el agente la explica y el dueño decide):
 *   - frío: los 3 de mayor retención con al menos 100 reproducciones;
 *   - remarketing: los que en el texto mencionan testimonio, opinión, envío, cuotas, garantía o «cómo comprar»;
 *   - carrito: los que nombran un artículo de los 200 más vendidos del catálogo.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaVideosService
{
    /**
     * El método de grabación de ComercioCity, tal como se lo entrega el agente al dueño con cada guion.
     */
    const METODO_DE_GRABACION = 'Cómo grabarlo: una sola toma, de corrido, leyendo el guion; no lo cortes ni lo edites, de eso se encarga ComercioCity. '
        . 'Si te equivocás, no pares: decí «voy de vuelta», repetí la frase desde el principio y seguí. '
        . 'Grabá con el celular vertical, con la luz de frente (de espaldas a la ventana no) y en un lugar sin ruido, sin música ni gente hablando. '
        . 'Después subí el video desde Videos para anuncios y nosotros lo editamos.';

    /** Cuántos videos trae como máximo una consulta si no se pide otro límite, y el tope. */
    const LIMITE_POR_DEFECTO = 25;
    const LIMITE_MAXIMO = 50;

    /** Reproducciones mínimas para que un video entre a la propuesta de frío (menos es ruido), y cuántos se proponen. */
    const REPRODUCCIONES_MINIMAS_PARA_EL_FRIO = 100;
    const CUPO_DEL_FRIO = 3;

    /** Segundos de tiempo promedio de visualización que tiene que superar un reel de Instagram para entrar al frío (el gancho). */
    const SEGUNDOS_MINIMOS_DE_REEL_PARA_EL_FRIO = 3;

    /** Por qué un reel de Instagram no trae retención y con qué se lo evalúa en su lugar. */
    const CRITERIO_DE_REEL_DE_INSTAGRAM = 'Instagram no informa la duración del reel, así que no hay retención: se usó el tiempo promedio de visualización '
        . '(entra al frío si es de 3 segundos o más) y las reproducciones para ordenar.';

    /** Cuántos artículos más vendidos se comparan contra el texto de los videos (se leen de a 100). */
    const ARTICULOS_PARA_EL_CARRITO = 200;

    /** Días hacia atrás que se miran las ventas para saber cuáles son los artículos más vendidos. */
    const DIAS_DE_VENTAS = 365;

    /** Métricas vigentes de un video de Página y de un reel (enmienda 13). */
    const METRICAS_DE_VIDEO_DE_PAGINA = 'total_video_views,total_video_avg_time_watched,total_video_complete_views';
    const METRICAS_DE_REEL = 'views,reach,saved,shares,total_interactions,ig_reels_avg_watch_time';

    /** Permisos que hacen falta para leer las métricas de cada plataforma. */
    const PERMISO_DE_METRICAS_DE_PAGINA = 'read_insights';
    const PERMISO_DE_METRICAS_DE_INSTAGRAM = 'instagram_manage_insights';

    /** Palabras que, en el texto de un video, lo hacen candidato a remarketing (sin tildes ni mayúsculas). */
    const PALABRAS_DE_REMARKETING = ['testimonio', 'opinion', 'envio', 'cuotas', 'garantia', 'como comprar'];

    /** La nota cuando faltan los permisos de métricas. */
    const NOTA_SIN_PERMISOS = 'Para ver reproducciones y retención hay que volver a conectar con permisos nuevos (Integraciones → Facebook e Instagram → Conectar de nuevo). Mientras tanto salen sólo los datos básicos.';

    /* ─────────────────────────────── inventario de videos ─────────────────────────────── */

    /**
     * El inventario de videos de la Página y de Instagram, con métricas y propuesta por etapa.
     *
     * @param  int  $owner_id
     * @param  array  $input  `desde?` (AAAA-MM-DD: sólo lo publicado desde ese día) y `limite?` (1 a 50, 25 por defecto).
     * @return array  `['videos' => [...], 'propuesta' => ['frio','remarketing','carrito'], 'nota'?]` o `['error' => texto]`.
     */
    public function consultar_videos($owner_id, array $input)
    {
        $desde = null;

        if (isset($input['desde']) && trim((string) $input['desde']) !== '') {

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string) $input['desde'])) !== 1) {

                return ['error' => 'No entendí la fecha «desde»: usá AAAA-MM-DD.'];
            }

            $desde = Carbon::parse(trim((string) $input['desde']))->startOfDay();
        }

        $limite = isset($input['limite']) ? (int) $input['limite'] : self::LIMITE_POR_DEFECTO;
        $limite = max(1, min(self::LIMITE_MAXIMO, $limite > 0 ? $limite : self::LIMITE_POR_DEFECTO));

        $base = new MetaAnunciosService();

        $contexto = $base->contexto($owner_id, false);

        if (isset($contexto['error'])) {

            return $contexto;
        }

        if ($contexto['pagina_id'] === '' && $contexto['instagram_id'] === '') {

            return ['error' => 'No hay una Página de Facebook ni una cuenta de Instagram elegidas: el dueño tiene que elegirlas en Integraciones → Facebook e Instagram.'];
        }

        $scopes = isset($contexto['extra']['scopes']) && is_array($contexto['extra']['scopes']) ? $contexto['extra']['scopes'] : [];

        $notas = [];
        $videos = [];

        if ($contexto['pagina_id'] !== '') {

            $de_la_pagina = $this->videos_de_la_pagina($base, $contexto, $limite, $desde, in_array(self::PERMISO_DE_METRICAS_DE_PAGINA, $scopes, true), $notas);

            if (isset($de_la_pagina['error'])) {

                return $de_la_pagina;
            }

            $videos = array_merge($videos, $de_la_pagina['videos']);
        }

        if ($contexto['instagram_id'] !== '') {

            $de_instagram = $this->reels_de_instagram($base, $contexto, $limite, $desde, in_array(self::PERMISO_DE_METRICAS_DE_INSTAGRAM, $scopes, true), $notas);

            if (isset($de_instagram['error'])) {

                return $de_instagram;
            }

            $videos = array_merge($videos, $de_instagram['videos']);
        }

        // Sin alguno de los permisos de métricas de las plataformas que el negocio tiene conectadas: la nota de reconexión, primero.
        $falta_permiso = ($contexto['pagina_id'] !== '' && !in_array(self::PERMISO_DE_METRICAS_DE_PAGINA, $scopes, true))
            || ($contexto['instagram_id'] !== '' && !in_array(self::PERMISO_DE_METRICAS_DE_INSTAGRAM, $scopes, true));

        if ($falta_permiso) {

            array_unshift($notas, self::NOTA_SIN_PERMISOS);
        }

        $respuesta = [
            'videos'    => $videos,
            'propuesta' => $this->proponer_por_etapa($owner_id, $videos),
        ];

        if (!count($videos)) {

            $notas[] = 'No encontré videos publicados' . ($desde ? ' desde el ' . $desde->format('d/m/Y') : '') . ' en la Página ni en Instagram.';
        }

        if (count($notas)) {

            $respuesta['nota'] = implode(' ', $notas);
        }

        return $respuesta;
    }

    /**
     * Los videos de la Página de Facebook, con sus métricas si hay permiso.
     *
     * @param  \App\Services\Meta\MetaAnunciosService  $base  Para traducir los errores de Graph.
     * @param  array  $contexto  Lo que devolvió `MetaAnunciosService::contexto()`.
     * @param  int  $limite
     * @param  \Carbon\Carbon|null  $desde
     * @param  bool  $con_metricas  true si el conector tiene `read_insights`.
     * @param  array  $notas  Se le suman las notas de lo que no se pudo leer (por referencia).
     * @return array  `['videos' => [...]]` o `['error' => texto]` (token vencido).
     */
    protected function videos_de_la_pagina(MetaAnunciosService $base, array $contexto, $limite, $desde, $con_metricas, array &$notas)
    {
        $pagina_id = $contexto['pagina_id'];

        try {

            // Las métricas de un video de Página se leen con el token de la Página (se pide en el momento y no se guarda).
            $pagina = $contexto['cliente']->get($pagina_id, ['fields' => 'access_token']);

            if (empty($pagina['access_token']) || !is_string($pagina['access_token'])) {

                $notas[] = 'Meta no entregó el acceso a la Página: no pude leer sus videos.';

                return ['videos' => []];
            }

            $de_pagina = new MetaGraphClient($pagina['access_token']);

            $lista = $de_pagina->get($pagina_id . '/videos', [
                'fields' => 'id,title,description,length,created_time,permalink_url,comments.summary(true).limit(0),reactions.summary(true).limit(0)',
                'limit'  => $limite,
            ]);

        } catch (MetaGraphException $e) {

            if ($e->es_token_invalido()) {

                return ['error' => $base->falla($contexto, $e)];
            }

            $notas[] = 'No pude leer los videos de la Página: ' . $this->motivo_corto($e);

            return ['videos' => []];
        }

        $videos = [];

        foreach ((isset($lista['data']) && is_array($lista['data']) ? $lista['data'] : []) as $fila) {

            if (!is_array($fila) || empty($fila['id']) || !$this->es_desde($fila, 'created_time', $desde)) {

                continue;
            }

            $id = (string) $fila['id'];

            $largo = isset($fila['length']) && is_numeric($fila['length']) ? (float) $fila['length'] : null;

            $video = [
                'plataforma'        => 'facebook',
                'id'                => $id,
                'enlace'            => $this->enlace_de_facebook(isset($fila['permalink_url']) ? (string) $fila['permalink_url'] : ''),
                'publicado_at'      => $this->fecha_de(isset($fila['created_time']) ? $fila['created_time'] : null),
                'texto'             => mb_substr(trim((string) (isset($fila['title']) ? $fila['title'] : '') . '. ' . (isset($fila['description']) ? $fila['description'] : ''), ". \t\n"), 0, 300),
                'duracion_segundos' => $largo,
                'reproducciones'    => null,
                'retencion_pct'     => null,
                'me_gusta'          => $this->total_de($fila, 'reactions'),
                'comentarios'       => $this->total_de($fila, 'comments'),
                'compartidos'       => null,
                'guardados'         => null,
            ];

            if ($con_metricas) {

                try {

                    $metricas = $de_pagina->get($id . '/video_insights', ['metric' => self::METRICAS_DE_VIDEO_DE_PAGINA]);

                    $video['reproducciones'] = $this->valor_de($metricas, 'total_video_views');

                    $promedio_ms = $this->valor_de($metricas, 'total_video_avg_time_watched');

                    if (!is_null($promedio_ms) && $largo > 0) {

                        $video['retencion_pct'] = round(min(100, ($promedio_ms / 1000) / $largo * 100), 1);
                    }

                } catch (MetaGraphException $e) {

                    if ($e->es_token_invalido()) {

                        return ['error' => $base->falla($contexto, $e)];
                    }

                    $notas[] = 'No pude leer las métricas del video ' . $id . ' (' . $this->motivo_corto($e) . ').';
                }
            }

            $videos[] = $video;
        }

        return ['videos' => $videos];
    }

    /**
     * Los videos (reels) de Instagram, con sus métricas si hay permiso. Las fotos y los carruseles no entran.
     *
     * @param  \App\Services\Meta\MetaAnunciosService  $base
     * @param  array  $contexto
     * @param  int  $limite
     * @param  \Carbon\Carbon|null  $desde
     * @param  bool  $con_metricas  true si el conector tiene `instagram_manage_insights`.
     * @param  array  $notas  Por referencia.
     * @return array  `['videos' => [...]]` o `['error' => texto]` (token vencido).
     */
    protected function reels_de_instagram(MetaAnunciosService $base, array $contexto, $limite, $desde, $con_metricas, array &$notas)
    {
        $instagram_id = $contexto['instagram_id'];

        try {

            $lista = $contexto['cliente']->get($instagram_id . '/media', [
                'fields' => 'id,caption,media_type,media_product_type,timestamp,permalink,like_count,comments_count',
                'limit'  => $limite,
            ]);

        } catch (MetaGraphException $e) {

            if ($e->es_token_invalido()) {

                return ['error' => $base->falla($contexto, $e)];
            }

            $notas[] = 'No pude leer los videos de Instagram: ' . $this->motivo_corto($e);

            return ['videos' => []];
        }

        $videos = [];

        foreach ((isset($lista['data']) && is_array($lista['data']) ? $lista['data'] : []) as $fila) {

            if (!is_array($fila) || empty($fila['id']) || !isset($fila['media_type']) || strtoupper((string) $fila['media_type']) !== 'VIDEO'
                || !$this->es_desde($fila, 'timestamp', $desde)) {

                continue;
            }

            $id = (string) $fila['id'];

            $video = [
                'plataforma'               => 'instagram',
                'id'                       => $id,
                'enlace'                   => isset($fila['permalink']) ? (string) $fila['permalink'] : null,
                'publicado_at'             => $this->fecha_de(isset($fila['timestamp']) ? $fila['timestamp'] : null),
                'texto'                    => mb_substr(trim((string) (isset($fila['caption']) ? $fila['caption'] : '')), 0, 300),
                'duracion_segundos'        => null,
                'reproducciones'           => null,
                'retencion_pct'            => null,
                'tiempo_promedio_segundos' => null,
                'me_gusta'                 => isset($fila['like_count']) ? (int) $fila['like_count'] : null,
                'comentarios'              => isset($fila['comments_count']) ? (int) $fila['comments_count'] : null,
                'compartidos'              => null,
                'guardados'                => null,
                'criterio'                 => self::CRITERIO_DE_REEL_DE_INSTAGRAM,
            ];

            if ($con_metricas) {

                try {

                    $metricas = $contexto['cliente']->get($id . '/insights', ['metric' => self::METRICAS_DE_REEL]);

                    $video['reproducciones'] = $this->valor_de($metricas, 'views');
                    $video['compartidos'] = $this->valor_de($metricas, 'shares');
                    $video['guardados'] = $this->valor_de($metricas, 'saved');

                    $promedio_ms = $this->valor_de($metricas, 'ig_reels_avg_watch_time');

                    $video['tiempo_promedio_segundos'] = is_null($promedio_ms) ? null : round($promedio_ms / 1000, 1);

                } catch (MetaGraphException $e) {

                    if ($e->es_token_invalido()) {

                        return ['error' => $base->falla($contexto, $e)];
                    }

                    $notas[] = 'No pude leer las métricas del video de Instagram ' . $id . ' (' . $this->motivo_corto($e) . ').';
                }
            }

            $videos[] = $video;
        }

        return ['videos' => $videos];
    }

    /* ─────────────────────────────── propuesta por etapa ─────────────────────────────── */

    /**
     * Qué video conviene usar en cada etapa del embudo (determinista).
     *
     * @param  int  $owner_id
     * @param  array  $videos  Los videos ya armados por `consultar_videos()`.
     * @return array  `['frio' => [ids], 'remarketing' => [ids], 'carrito' => [ids]]`.
     */
    public function proponer_por_etapa($owner_id, array $videos)
    {
        // Frío: la mayor retención entre los que tienen reproducciones suficientes (los 3 primeros; empata el que salió antes).
        $candidatos = [];

        // Los reels de Instagram no tienen retención (Instagram no informa la duración): van aparte, por tiempo promedio.
        $reels = [];

        foreach ($videos as $posicion => $video) {

            if ($video['plataforma'] === 'instagram') {

                if (!is_null($video['tiempo_promedio_segundos']) && $video['tiempo_promedio_segundos'] >= self::SEGUNDOS_MINIMOS_DE_REEL_PARA_EL_FRIO) {

                    $reels[] = ['id' => (string) $video['id'], 'reproducciones' => (int) $video['reproducciones'], 'posicion' => $posicion];
                }

                continue;
            }

            if (!is_null($video['retencion_pct']) && !is_null($video['reproducciones']) && $video['reproducciones'] >= self::REPRODUCCIONES_MINIMAS_PARA_EL_FRIO) {

                $candidatos[] = ['id' => (string) $video['id'], 'retencion' => (float) $video['retencion_pct'], 'posicion' => $posicion];
            }
        }

        usort($candidatos, function ($a, $b) {

            if ($a['retencion'] === $b['retencion']) {

                return $a['posicion'] <=> $b['posicion'];
            }

            return $b['retencion'] <=> $a['retencion'];
        });

        // Entre los reels elegibles manda la cantidad de reproducciones (empata el que salió antes).
        usort($reels, function ($a, $b) {

            if ($a['reproducciones'] === $b['reproducciones']) {

                return $a['posicion'] <=> $b['posicion'];
            }

            return $b['reproducciones'] <=> $a['reproducciones'];
        });

        // Primero los de Facebook por retención; si sobra cupo, los reels de Instagram.
        $frio = [];

        foreach (array_slice(array_merge($candidatos, $reels), 0, self::CUPO_DEL_FRIO) as $candidato) {

            $frio[] = $candidato['id'];
        }

        // Remarketing: lo que habla de testimonios, envíos, cuotas, garantía o cómo comprar.
        $remarketing = [];

        foreach ($videos as $video) {

            $texto = $this->normalizar((string) $video['texto']);

            foreach (self::PALABRAS_DE_REMARKETING as $palabra) {

                if (strpos($texto, $palabra) !== false) {

                    $remarketing[] = (string) $video['id'];

                    break;
                }
            }
        }

        // Carrito: lo que nombra un artículo de los más vendidos.
        $carrito = [];

        $articulos = count($videos) ? $this->articulos_mas_vendidos($owner_id) : [];

        if (count($articulos)) {

            foreach ($videos as $video) {

                $palabras = array_flip(preg_split('/[^a-z0-9]+/', $this->normalizar((string) $video['texto']), -1, PREG_SPLIT_NO_EMPTY));

                foreach ($articulos as $claves) {

                    if ($this->nombra_el_articulo($palabras, $claves)) {

                        $carrito[] = (string) $video['id'];

                        break;
                    }
                }
            }
        }

        return ['frio' => $frio, 'remarketing' => $remarketing, 'carrito' => $carrito];
    }

    /**
     * Los artículos más vendidos del último año, cada uno como la lista de sus palabras clave (hasta 2 palabras de 4 letras
     * o más del nombre).
     *
     * @param  int  $owner_id
     * @return array<int, array<int, string>>
     */
    protected function articulos_mas_vendidos($owner_id)
    {
        $claves = [];

        try {

            for ($pagina = 1; $pagina <= (int) ceil(self::ARTICULOS_PARA_EL_CARRITO / 100); $pagina++) {

                $filas = ConsultasSistemaIaHelper::mas_vendidos((int) $owner_id, self::DIAS_DE_VENTAS, null, null, 100, null, $pagina);

                foreach ($filas as $fila) {

                    $palabras = array_values(array_filter(
                        preg_split('/[^a-z0-9]+/', $this->normalizar((string) (isset($fila['nombre']) ? $fila['nombre'] : '')), -1, PREG_SPLIT_NO_EMPTY),
                        function ($palabra) {
                            return strlen($palabra) >= 4;
                        }
                    ));

                    if (count($palabras)) {

                        $claves[] = array_slice($palabras, 0, 2);
                    }
                }

                if (count($filas) < 100) {

                    break;
                }
            }

        } catch (\Throwable $e) {

            // Sin el ranking de ventas la propuesta de carrito queda vacía; el resto del inventario sale igual.
            return [];
        }

        return $claves;
    }

    /**
     * ¿El texto (como conjunto de palabras) nombra al artículo? Tienen que estar todas sus palabras clave.
     *
     * @param  array<string, int>  $palabras_del_texto  Palabras del video como claves.
     * @param  array<int, string>  $claves  Palabras clave del artículo.
     * @return bool
     */
    protected function nombra_el_articulo(array $palabras_del_texto, array $claves)
    {
        foreach ($claves as $clave) {

            if (!isset($palabras_del_texto[$clave])) {

                return false;
            }
        }

        return true;
    }

    /* ─────────────────────────────── guiones ─────────────────────────────── */

    /**
     * Guarda el guion de un video que el dueño tiene que grabar. Escribe en la base local; no sale nada a Meta.
     *
     * @param  int  $owner_id
     * @param  array  $input  `etapa` (frio, remarketing, carrito o contenido), `titulo` (hasta 150) y `texto`.
     * @return array  `['ok' => true, 'guion' => [...], 'instrucciones' => METODO_DE_GRABACION]` o `['error' => texto]`.
     */
    public function guardar_guion($owner_id, array $input)
    {
        $etapa = isset($input['etapa']) ? strtolower(trim((string) $input['etapa'])) : '';
        $titulo = isset($input['titulo']) ? trim((string) $input['titulo']) : '';
        $texto = isset($input['texto']) ? trim((string) $input['texto']) : '';

        if (!in_array($etapa, MetaGuion::ETAPAS, true)) {

            return ['error' => 'La etapa tiene que ser una de estas: ' . implode(', ', MetaGuion::ETAPAS) . '.'];
        }

        if ($titulo === '') {

            return ['error' => 'Falta el título del guion (titulo).'];
        }

        if (mb_strlen($titulo) > 150) {

            return ['error' => 'El título es demasiado largo (' . mb_strlen($titulo) . ' caracteres): el máximo es 150.'];
        }

        if ($texto === '') {

            return ['error' => 'Falta el texto del guion (texto).'];
        }

        $guion = MetaGuion::create([
            'owner_id' => (int) $owner_id,
            'etapa'    => $etapa,
            'titulo'   => $titulo,
            'texto'    => $texto,
            'estado'   => MetaGuion::ESTADO_PENDIENTE_DE_GRABAR,
        ]);

        return [
            'ok'            => true,
            'guion'         => $this->guion_para_el_agente($guion),
            'instrucciones' => self::METODO_DE_GRABACION,
        ];
    }

    /**
     * Los guiones del dueño, el más nuevo primero.
     *
     * @param  int  $owner_id
     * @return array  `['guiones' => [...]]`.
     */
    public function consultar_guiones($owner_id)
    {
        $guiones = [];

        foreach (MetaGuion::where('owner_id', (int) $owner_id)->orderByDesc('id')->limit(50)->get() as $guion) {

            $guiones[] = $this->guion_para_el_agente($guion);
        }

        return ['guiones' => $guiones, 'instrucciones' => self::METODO_DE_GRABACION];
    }

    /**
     * Un guion como lo ve el agente.
     *
     * @param  \App\Models\MetaGuion  $guion
     * @return array<string, mixed>
     */
    public function guion_para_el_agente(MetaGuion $guion)
    {
        return [
            'id'     => (int) $guion->id,
            'etapa'  => (string) $guion->etapa,
            'titulo' => (string) $guion->titulo,
            'texto'  => (string) $guion->texto,
            'estado' => (string) $guion->estado,
        ];
    }

    /* ─────────────────────────────── lectura de las respuestas de Graph ─────────────────────────────── */

    /**
     * El valor de una métrica de la respuesta de insights (`data[].name` y `values[0].value`, o `total_value.value`).
     *
     * @param  array  $respuesta
     * @param  string  $nombre
     * @return int|float|null  null si la métrica no vino.
     */
    protected function valor_de(array $respuesta, $nombre)
    {
        foreach ((isset($respuesta['data']) && is_array($respuesta['data']) ? $respuesta['data'] : []) as $metrica) {

            if (!is_array($metrica) || !isset($metrica['name']) || $metrica['name'] !== $nombre) {

                continue;
            }

            if (isset($metrica['values'][0]['value']) && is_numeric($metrica['values'][0]['value'])) {

                return $metrica['values'][0]['value'] + 0;
            }

            if (isset($metrica['total_value']['value']) && is_numeric($metrica['total_value']['value'])) {

                return $metrica['total_value']['value'] + 0;
            }
        }

        return null;
    }

    /**
     * El total de un campo con resumen (`comments.summary(true)` → `comments.summary.total_count`).
     *
     * @param  array  $fila
     * @param  string  $campo
     * @return int|null
     */
    protected function total_de(array $fila, $campo)
    {
        return isset($fila[$campo]['summary']['total_count']) ? (int) $fila[$campo]['summary']['total_count'] : null;
    }

    /**
     * ¿Lo publicado en `$campo` es de `$desde` en adelante? (sin `desde`, todo).
     *
     * @param  array  $fila
     * @param  string  $campo  `created_time` o `timestamp`.
     * @param  \Carbon\Carbon|null  $desde
     * @return bool
     */
    protected function es_desde(array $fila, $campo, $desde)
    {
        if (is_null($desde)) {

            return true;
        }

        if (!isset($fila[$campo])) {

            return false;
        }

        try {

            return Carbon::parse((string) $fila[$campo])->gte($desde);

        } catch (\Throwable $e) {

            return false;
        }
    }

    /**
     * La fecha de un video como `AAAA-MM-DD HH:MM` (hora de la app), o null.
     *
     * @param  mixed  $valor
     * @return string|null
     */
    protected function fecha_de($valor)
    {
        try {

            return $valor ? Carbon::parse((string) $valor)->setTimezone(config('app.timezone'))->format('Y-m-d H:i') : null;

        } catch (\Throwable $e) {

            return null;
        }
    }

    /**
     * El enlace público de un video de Facebook (Graph devuelve la ruta relativa).
     *
     * @param  string  $permalink
     * @return string|null
     */
    protected function enlace_de_facebook($permalink)
    {
        if ($permalink === '') {

            return null;
        }

        return strpos($permalink, 'http') === 0 ? $permalink : 'https://www.facebook.com' . $permalink;
    }

    /**
     * Texto en minúsculas y sin tildes, para comparar palabras.
     *
     * @param  string  $texto
     * @return string
     */
    protected function normalizar($texto)
    {
        return Str::ascii(mb_strtolower($texto));
    }

    /**
     * Por qué falló una lectura de Graph, en pocas palabras y sin datos internos.
     *
     * @param  \App\Services\Meta\MetaGraphException  $e
     * @return string
     */
    protected function motivo_corto(MetaGraphException $e)
    {
        if (in_array($e->meta_code(), [10, 200, 283], true)) {

            return 'faltan permisos en la conexión con Meta';
        }

        return $e->status() >= 500 || $e->status() === 0 ? 'Meta no respondió' : 'Meta rechazó el pedido';
    }
}
