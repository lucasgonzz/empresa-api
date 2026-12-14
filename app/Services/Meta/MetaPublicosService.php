<?php

namespace App\Services\Meta;

use App\Models\Client;
use App\Models\MetaObjetoPublicitario;

/**
 * Los públicos personalizados del agente de anuncios (misión meta-campanas-agente, 14/12/2026, etapa E1): los de
 * interacción (Página e Instagram) y de video, la lectura de los de la cuenta, y la lista de clientes del sistema
 * (cifrada con SHA-256).
 *
 * 🔴 Un público no gasta plata: se crean sin tarjeta. La lista de clientes SÍ pasa por tarjeta (sale del sistema
 * información de terceros) y sube sólo hashes (`NormalizadorDeDatosMeta`); ningún dato en claro llega a Graph.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaPublicosService
{
    /** Retención máxima de un público de Página o Instagram (días). */
    const MAXIMO_DE_DIAS = 730;

    /** Filas por lote al subir clientes (el tope de Meta es 10.000). */
    const FILAS_POR_LOTE = 10000;

    /** Subcódigo de Graph: el dueño no aceptó los términos de públicos personalizados. */
    const SUBCODIGO_TERMINOS_SIN_ACEPTAR = 1870090;

    /** @var \App\Services\Meta\MetaAnunciosService */
    protected $base;

    public function __construct()
    {
        $this->base = new MetaAnunciosService();
    }

    /**
     * Crea un público de interacción o de video (o devuelve el que ya existe con ese nombre en el registro).
     *
     * @param  int  $owner_id
     * @param  array  $input  `tipo` (interaccion o video), `dias` (1 a 730).
     * @param  int|null  $ai_message_id
     * @param  bool  $reutilizar  true = si ya hay uno del registro con ese nombre, no crea otro.
     * @return array  `['publico_id', 'nombre', 'texto']` o `['error' => texto]`.
     */
    public function crear_publico($owner_id, array $input, $ai_message_id = null, $reutilizar = false)
    {
        $tipo = isset($input['tipo']) ? strtolower(trim((string) $input['tipo'])) : '';
        $dias = isset($input['dias']) && is_numeric($input['dias']) ? (int) $input['dias'] : 30;

        if (!in_array($tipo, ['interaccion', 'video'], true)) {

            return ['error' => 'Por ahora sólo armo públicos de interacción (gente que interactuó con la Página o con Instagram) y de video (gente que miró el 50 % de tus videos). Los del sitio web llegan más adelante.'];
        }

        if ($dias < 1 || $dias > self::MAXIMO_DE_DIAS) {

            return ['error' => 'Los días de retención van de 1 a ' . self::MAXIMO_DE_DIAS . '.'];
        }

        $contexto = $this->base->contexto($owner_id);

        if (isset($contexto['error'])) {

            return $contexto;
        }

        $comercio = $this->base->nombre_del_comercio($contexto);

        $nombre = $tipo === 'interaccion'
            ? $comercio . ' | Interacción ' . $dias . ' d'
            : $comercio . ' | Video 50 % ' . $dias . ' d';

        if ($reutilizar) {

            $existente = MetaObjetoPublicitario::where('owner_id', (int) $owner_id)
                ->where('nivel', MetaObjetoPublicitario::NIVEL_PUBLICO)
                ->where('nombre', $nombre)
                ->first();

            if ($existente) {

                return ['publico_id' => (string) $existente->meta_id, 'nombre' => $nombre, 'reutilizado' => true, 'texto' => 'Ya existía el público "' . $nombre . '" (id ' . $existente->meta_id . ').'];
            }
        }

        if ($tipo === 'interaccion') {

            $cuerpo = $this->cuerpo_de_interaccion($contexto, $nombre, $dias);

            if (isset($cuerpo['error'])) {

                return $cuerpo;
            }

        } else {

            $cuerpo = $this->cuerpo_de_video($contexto, $nombre, $dias);

            if (isset($cuerpo['error'])) {

                return $cuerpo;
            }
        }

        try {

            $creado = $contexto['cliente']->post($contexto['cuenta'] . '/customaudiences', $cuerpo);

        } catch (MetaOperacionNoPermitidaException $e) {

            return ['error' => 'No se pudo crear el público: ' . $e->getMessage()];

        } catch (MetaGraphException $e) {

            return ['error' => $this->mensaje_de_falla($contexto, $e)];
        }

        if (empty($creado['id'])) {

            return ['error' => 'Meta no devolvió el id del público: revisá tu Administrador de anuncios antes de volver a intentarlo.'];
        }

        $this->base->registrar($owner_id, $contexto, MetaObjetoPublicitario::NIVEL_PUBLICO, (string) $creado['id'], $nombre, [
            'estado_meta'   => 'CREATED',
            'ai_message_id' => $ai_message_id,
            'datos'         => ['tipo' => $tipo, 'dias' => $dias],
        ]);

        return [
            'ok'         => true,
            'publico_id' => (string) $creado['id'],
            'nombre'     => $nombre,
            'texto'      => 'Quedó creado el público "' . $nombre . '" (id ' . $creado['id'] . '). Meta tarda un rato en llenarlo: no gasta nada.',
        ];
    }

    /**
     * El cuerpo del público de interacción: regla con la Página y, si hay, la cuenta de Instagram. Sin `subtype`.
     *
     * @param  array  $contexto
     * @param  string  $nombre
     * @param  int  $dias
     * @return array
     */
    protected function cuerpo_de_interaccion(array $contexto, $nombre, $dias)
    {
        if ($contexto['pagina_id'] === '') {

            return ['error' => 'No hay una Página de Facebook elegida: pedile al dueño que la elija en Integraciones → Facebook e Instagram.'];
        }

        $segundos = $dias * 86400;

        $reglas = [[
            'event_sources'     => [['id' => $contexto['pagina_id'], 'type' => 'page']],
            'retention_seconds' => $segundos,
            'filter'            => ['operator' => 'and', 'filters' => [['field' => 'event', 'operator' => 'eq', 'value' => 'page_engaged']]],
        ]];

        if ($contexto['instagram_id'] !== '') {

            $reglas[] = [
                'event_sources'     => [['id' => $contexto['instagram_id'], 'type' => 'ig_business']],
                'retention_seconds' => $segundos,
                'filter'            => ['operator' => 'and', 'filters' => [['field' => 'event', 'operator' => 'eq', 'value' => 'ig_business_profile_all']]],
            ];
        }

        return [
            'name' => $nombre,
            'rule' => ['inclusions' => ['operator' => 'or', 'rules' => $reglas]],
        ];
    }

    /**
     * El cuerpo del público de video 50 %: lee los videos de la Página y arma una regla por video.
     *
     * @param  array  $contexto
     * @param  string  $nombre
     * @param  int  $dias
     * @return array
     */
    protected function cuerpo_de_video(array $contexto, $nombre, $dias)
    {
        if ($contexto['pagina_id'] === '') {

            return ['error' => 'No hay una Página de Facebook elegida: pedile al dueño que la elija en Integraciones → Facebook e Instagram.'];
        }

        try {

            $lectura = $contexto['cliente']->get($contexto['pagina_id'] . '/videos', ['fields' => 'id', 'limit' => 25]);

        } catch (MetaGraphException $e) {

            return ['error' => $this->mensaje_de_falla($contexto, $e)];
        }

        $reglas = [];

        foreach ((isset($lectura['data']) && is_array($lectura['data']) ? $lectura['data'] : []) as $video) {

            if (is_array($video) && !empty($video['id'])) {

                $reglas[] = ['object_id' => (string) $video['id'], 'event_name' => 'video_view_50_percent'];
            }
        }

        if (!count($reglas)) {

            return ['error' => 'La Página no tiene videos publicados: para armar un público de video primero hace falta publicar un video en la Página.'];
        }

        return [
            'name'           => $nombre,
            'subtype'        => 'ENGAGEMENT',
            'rule'           => $reglas,
            'prefill'        => 1,
            'retention_days' => $dias,
        ];
    }

    /**
     * Lee los públicos de la cuenta con su tamaño (sólo lectura).
     *
     * @param  int  $owner_id
     * @return array  `['publicos' => [{id, nombre, tipo, tamano}]]` o `['error' => texto]`.
     */
    public function consultar_publicos($owner_id)
    {
        $contexto = $this->base->contexto($owner_id);

        if (isset($contexto['error'])) {

            return $contexto;
        }

        try {

            $lectura = $contexto['cliente']->get($contexto['cuenta'] . '/customaudiences', [
                'fields' => 'id,name,subtype,approximate_count_lower_bound,approximate_count_upper_bound',
                'limit'  => 100,
            ]);

        } catch (MetaGraphException $e) {

            return ['error' => $this->mensaje_de_falla($contexto, $e)];
        }

        $publicos = [];

        foreach ((isset($lectura['data']) && is_array($lectura['data']) ? $lectura['data'] : []) as $fila) {

            if (!is_array($fila) || empty($fila['id'])) {
                continue;
            }

            $publicos[] = [
                'id'     => (string) $fila['id'],
                'nombre' => isset($fila['name']) ? (string) $fila['name'] : '',
                'tipo'   => isset($fila['subtype']) ? (string) $fila['subtype'] : null,
                'tamano' => isset($fila['approximate_count_lower_bound']) ? (int) $fila['approximate_count_lower_bound'] : null,
            ];
        }

        return ['publicos' => $publicos];
    }

    /**
     * El tamaño (cota inferior) de cada público de la lista, por id. Lo que no aparece no está en el resultado.
     *
     * @param  array  $contexto
     * @return array<string, int>|null  Null si no se pudo leer.
     */
    public function tamanos_por_id(array $contexto)
    {
        try {

            $lectura = $contexto['cliente']->get($contexto['cuenta'] . '/customaudiences', [
                'fields' => 'id,name,approximate_count_lower_bound',
                'limit'  => 100,
            ]);

        } catch (MetaGraphException $e) {

            return null;
        }

        $tamanos = [];

        foreach ((isset($lectura['data']) && is_array($lectura['data']) ? $lectura['data'] : []) as $fila) {

            if (is_array($fila) && !empty($fila['id'])) {

                $tamanos[(string) $fila['id']] = isset($fila['approximate_count_lower_bound']) ? (int) $fila['approximate_count_lower_bound'] : 0;
            }
        }

        return $tamanos;
    }

    /* ─────────────────────────────── lista de clientes del sistema ─────────────────────────────── */

    /**
     * El enlace de Meta para aceptar los términos de públicos personalizados de una cuenta (no se automatiza).
     *
     * @param  string  $cuenta  `act_301`.
     * @return string
     */
    public function enlace_de_terminos($cuenta)
    {
        return 'https://business.facebook.com/ads/manage/customaudiences/tos/?act=' . preg_replace('/^act_/', '', (string) $cuenta);
    }

    /**
     * El mensaje para el dueño cuando los términos de públicos personalizados no están aceptados.
     *
     * @param  string  $cuenta
     * @return string
     */
    public function mensaje_de_terminos($cuenta)
    {
        return 'Para subir tu lista de clientes primero hay que aceptar las condiciones de públicos personalizados de Meta en esta cuenta publicitaria. Las acepta el dueño, una sola vez, acá: ' . $this->enlace_de_terminos($cuenta) . ' . Cuando las acepte, volvé a pedirme la lista.';
    }

    /**
     * true si la cuenta (o el usuario) ya aceptó los términos de públicos personalizados.
     *
     * @param  array  $contexto
     * @return bool|null  Null si no se pudo leer la cuenta (el motivo viaja en `$error`).
     */
    public function terminos_aceptados(array $contexto, &$error = null)
    {
        try {

            $cuenta = $contexto['cliente']->get($contexto['cuenta'], ['fields' => 'id,name,currency,tos_accepted,user_tos_accepted']);

        } catch (MetaGraphException $e) {

            $error = $this->mensaje_de_falla($contexto, $e);

            return null;
        }

        foreach (['tos_accepted', 'user_tos_accepted'] as $campo) {

            if (isset($cuenta[$campo]['custom_audience_tos']) && (int) $cuenta[$campo]['custom_audience_tos'] === 1) {

                return true;
            }
        }

        return false;
    }

    /**
     * Cuántos clientes del dueño tienen algún dato utilizable (email o teléfono que se pueda cifrar).
     *
     * @param  int  $owner_id
     * @return int
     */
    public function contar_clientes_con_datos($owner_id)
    {
        $cuenta = 0;

        Client::query()->where('user_id', (int) $owner_id)
            ->where(function ($q) {
                $q->whereNotNull('email')->orWhereNotNull('phone');
            })
            ->select(['id', 'email', 'phone'])
            ->chunkById(1000, function ($clientes) use (&$cuenta) {

                foreach ($clientes as $cliente) {

                    if (count(NormalizadorDeDatosMeta::filas_de_cliente($cliente->email, $cliente->phone))) {

                        $cuenta++;
                    }
                }
            });

        return $cuenta;
    }

    /**
     * Las filas cifradas `[EMAIL, PHONE]` de todos los clientes del dueño, ya sin repetidos.
     *
     * @param  int  $owner_id
     * @return array<int, array<int, string>>
     */
    public function filas_cifradas($owner_id)
    {
        $filas = [];
        $vistas = [];

        Client::query()->where('user_id', (int) $owner_id)
            ->where(function ($q) {
                $q->whereNotNull('email')->orWhereNotNull('phone');
            })
            ->select(['id', 'email', 'phone'])
            ->chunkById(1000, function ($clientes) use (&$filas, &$vistas) {

                foreach ($clientes as $cliente) {

                    foreach (NormalizadorDeDatosMeta::filas_de_cliente($cliente->email, $cliente->phone) as $fila) {

                        $clave = $fila[0] . '|' . $fila[1];

                        if (!isset($vistas[$clave])) {

                            $vistas[$clave] = true;
                            $filas[] = $fila;
                        }
                    }
                }
            });

        return $filas;
    }

    /**
     * Crea el público «Clientes del sistema» y le sube la lista cifrada en lotes de 10.000 filas.
     *
     * @param  int  $owner_id
     * @param  int|null  $ai_message_id
     * @return array  `['publico_id', 'filas', 'lotes', 'texto']`, o `['error' => texto]`, o `['terminos' => true, 'error' => texto]`.
     */
    public function subir_lista_de_clientes($owner_id, $ai_message_id = null)
    {
        $contexto = $this->base->contexto($owner_id);

        if (isset($contexto['error'])) {

            return $contexto;
        }

        $nombre = $this->base->nombre_del_comercio($contexto) . ' | Clientes del sistema';

        $filas = $this->filas_cifradas($owner_id);

        if (!count($filas)) {

            return ['error' => 'No hay clientes con email o teléfono para subir.'];
        }

        try {

            $creado = $contexto['cliente']->post($contexto['cuenta'] . '/customaudiences', [
                'name'                 => $nombre,
                'subtype'              => 'CUSTOM',
                'customer_file_source' => 'USER_PROVIDED_ONLY',
            ]);

        } catch (MetaOperacionNoPermitidaException $e) {

            return ['error' => 'No se pudo crear el público: ' . $e->getMessage()];

        } catch (MetaGraphException $e) {

            if ((int) $e->meta_subcode() === self::SUBCODIGO_TERMINOS_SIN_ACEPTAR) {

                return ['terminos' => true, 'error' => $this->mensaje_de_terminos($contexto['cuenta'])];
            }

            return ['error' => $this->mensaje_de_falla($contexto, $e)];
        }

        if (empty($creado['id'])) {

            return ['error' => 'Meta no devolvió el id del público: revisá tu Administrador de anuncios antes de volver a intentarlo.'];
        }

        $publico_id = (string) $creado['id'];

        $this->base->registrar($owner_id, $contexto, MetaObjetoPublicitario::NIVEL_PUBLICO, $publico_id, $nombre, [
            'estado_meta'   => 'CREATED',
            'ai_message_id' => $ai_message_id,
            'datos'         => ['tipo' => 'clientes', 'filas' => count($filas)],
        ]);

        // Una sola sesión para todos los lotes; el último lleva `last_batch_flag`.
        $sesion = mt_rand(100000000, 2000000000);
        $lotes = array_chunk($filas, self::FILAS_POR_LOTE);
        $total_de_lotes = count($lotes);

        foreach ($lotes as $posicion => $lote) {

            try {

                $contexto['cliente']->post($publico_id . '/users', [
                    'payload' => ['schema' => ['EMAIL', 'PHONE'], 'data' => $lote],
                    'session' => [
                        'session_id'      => $sesion,
                        'batch_seq'       => $posicion + 1,
                        'last_batch_flag' => ($posicion + 1) === $total_de_lotes,
                        'estimated_num_total' => count($filas),
                    ],
                ]);

            } catch (MetaOperacionNoPermitidaException $e) {

                return ['error' => 'No se pudo subir la lista: ' . $e->getMessage()];

            } catch (MetaGraphException $e) {

                // El público ya existe: no es un fallo para reintentar solo (duplicaría el público), se informa parcial.
                return ['parcial' => true, 'publico_id' => $publico_id, 'error' => 'Resultado parcial: el público ' . $publico_id . ' quedó creado pero la subida de clientes se cortó en el lote ' . ($posicion + 1) . ' de ' . $total_de_lotes . ' (' . $this->mensaje_de_falla($contexto, $e) . '). No reintento solo: revisalo en el Administrador de anuncios.'];
            }
        }

        return [
            'ok'         => true,
            'publico_id' => $publico_id,
            'filas'      => count($filas),
            'lotes'      => $total_de_lotes,
            'texto'      => 'Listo: subí tu lista de clientes cifrada a Meta (público "' . $nombre . '", ' . count($filas) . ' filas en ' . $total_de_lotes . ' lote' . ($total_de_lotes === 1 ? '' : 's') . '). Meta tarda un rato en procesarla.',
        ];
    }

    /**
     * El texto de un error de Graph (delegado en la base).
     *
     * @param  array  $contexto
     * @param  \App\Services\Meta\MetaGraphException  $e
     * @return string
     */
    protected function mensaje_de_falla(array $contexto, MetaGraphException $e)
    {
        return $this->base->falla($contexto, $e);
    }
}
