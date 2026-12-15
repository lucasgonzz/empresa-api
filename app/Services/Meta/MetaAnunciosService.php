<?php

namespace App\Services\Meta;

use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\FotosDeLaConversacionIaHelper;
use App\Http\Controllers\Helpers\MetaVideoHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\MetaVideo;
use App\Models\MetaObjetoPublicitario;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * La base del agente de anuncios de Meta (misión meta-campanas-agente, 14/12/2026, etapa E1): el contexto de la
 * cuenta publicitaria del dueño, el registro local de lo que armó el asistente, la creación de objetos CON verificación
 * anti-duplicado, y las herramientas chicas que no tienen servicio propio (leer la estructura, editar un conjunto,
 * pausar, subir un video y crear un anuncio).
 *
 * 🔴 TODO LO QUE SE CREA SALE EN PAUSA (la lista blanca de `MetaReglasDeEscritura` lo exige) y NADA ACÁ ACTIVA NI
 * TOCA PLATA de un objeto que ya existe: eso sólo lo hace la tarjeta `gasto_meta` con su `AutorizacionDeGastoMeta`.
 *
 * Los importes entran y salen de las herramientas en PESOS; hacia Graph viajan en unidades menores de la moneda de
 * la cuenta (ARS: centavos).
 *
 * Los métodos que pueden fallar por una regla de negocio devuelven `['error' => texto]` en lugar de lanzar.
 *
 * PHP 7.4: sin match, sin nullsafe, sin str_contains ni argumentos nombrados.
 */
class MetaAnunciosService
{
    /**
     * El llamado a la acción de un anuncio con VIDEO que abre WhatsApp (enmienda 7): con `video_data` el enlace va
     * adentro de `value`.
     */
    const CTA_WHATSAPP_VIDEO = [
        'type'  => 'WHATSAPP_MESSAGE',
        'value' => ['app_destination' => 'WHATSAPP', 'link' => 'https://api.whatsapp.com/send'],
    ];

    /** Enlace de WhatsApp de un anuncio con IMAGEN (`link_data`): va al lado del CTA. */
    const ENLACE_DE_WHATSAPP = 'https://api.whatsapp.com/send';

    /** Monedas que Meta cuenta sin decimales (offset 1); todas las demás van en centésimos (offset 100). */
    const MONEDAS_SIN_DECIMALES = ['CLP', 'JPY', 'KRW', 'PYG', 'VND', 'UGX', 'ISK'];

    /** Minutos hacia atrás en que una campaña encontrada se considera «la que acabo de intentar crear». */
    const MINUTOS_DE_ADOPCION = 2;

    /** Mensaje de cuando no hay una cuenta publicitaria elegida. */
    const SIN_CUENTA = 'Todavía no hay una cuenta publicitaria elegida: pedile al dueño que elegí la cuenta publicitaria en Integraciones → Facebook e Instagram.';

    /** Lo que se le dice al dueño cuando no se pudo confirmar si un objeto se creó. */
    const REVISAR_EN_META = 'No pude confirmar si Meta creó el objeto: no reintento para no duplicarlo. Decile al dueño que revisá tu Administrador de anuncios de Meta antes de volver a intentarlo.';

    /**
     * El contexto para hablar con la cuenta publicitaria del dueño: cliente de Graph con su token, la cuenta, la
     * moneda y lo que el dueño eligió (Página e Instagram).
     *
     * @param  int  $owner_id  Dueño del comercio.
     * @param  bool  $exige_cuenta  false = alcanza con el token (por ejemplo para buscar intereses).
     * @return array  `['owner','conector','cliente','cuenta','moneda','offset','pagina_id','instagram_id','extra']` o `['error' => texto]`.
     */
    public function contexto($owner_id, $exige_cuenta = true)
    {
        $conexion = new MetaConexionService();

        $conector = $conexion->conector($owner_id);

        $falla = $conexion->falla_si_no_usable($conector);

        if ($falla) {

            return ['error' => $falla['message']];
        }

        $extra = is_array($conector->extra_config) ? $conector->extra_config : [];

        if ($exige_cuenta && empty($extra['cuenta_publicitaria_id'])) {

            return ['error' => self::SIN_CUENTA];
        }

        $moneda = isset($extra['cuenta_publicitaria_moneda']) ? strtoupper((string) $extra['cuenta_publicitaria_moneda']) : '';

        return [
            'owner'        => User::find((int) $owner_id),
            'conector'     => $conector,
            'cliente'      => new MetaGraphClient((string) $conector->access_token),
            'cuenta'       => isset($extra['cuenta_publicitaria_id']) ? (string) $extra['cuenta_publicitaria_id'] : '',
            'moneda'       => $moneda,
            'offset'       => in_array($moneda, self::MONEDAS_SIN_DECIMALES, true) ? 1 : 100,
            'pagina_id'    => isset($extra['pagina_id']) ? (string) $extra['pagina_id'] : '',
            'instagram_id' => isset($extra['instagram_id']) ? (string) $extra['instagram_id'] : '',
            'extra'        => $extra,
        ];
    }

    /**
     * El texto de un error de Graph para el agente: con el mensaje de Meta (que el dueño puede leer) y, si el token
     * ya no sirve, la indicación de reconectar (y el conector queda en «Reconectar»).
     *
     * @param  array  $contexto  Lo que devolvió `contexto()`.
     * @param  \App\Services\Meta\MetaGraphException  $e
     * @return string
     */
    public function falla(array $contexto, MetaGraphException $e)
    {
        if ($e->es_token_invalido()) {

            $falla = (new MetaConexionService())->falla_de_graph($contexto['conector'], $e);

            return $falla['message'];
        }

        Log::warning('[META_ANUNCIOS] Graph respondió con error (estado ' . $e->status() . ', código ' . $e->meta_code() . ').');

        if ($e->status() >= 500 || $e->status() === 0) {

            return 'Meta no respondió bien en este momento (' . $e->getMessage() . '). Probá de nuevo en unos minutos.';
        }

        return 'Meta rechazó el pedido: ' . $e->getMessage();
    }

    /**
     * Pesos a la unidad menor de la moneda de la cuenta (ARS: ×100).
     *
     * @param  int|float  $pesos
     * @param  array  $contexto
     * @return int
     */
    public function a_menores($pesos, array $contexto)
    {
        return (int) round(((float) $pesos) * (int) $contexto['offset']);
    }

    /**
     * Unidad menor a pesos (para mostrar).
     *
     * @param  int|string|null  $menores
     * @param  array  $contexto
     * @return float|null
     */
    public function a_pesos($menores, array $contexto)
    {
        if (is_null($menores) || $menores === '') {

            return null;
        }

        return round(((float) $menores) / (int) $contexto['offset'], 2);
    }

    /**
     * El nombre del comercio con el que se nombran campañas, conjuntos y públicos.
     *
     * @param  array  $contexto
     * @return string
     */
    public function nombre_del_comercio(array $contexto)
    {
        $owner = $contexto['owner'];

        if (!$owner) {

            return 'Comercio';
        }

        $nombre = trim((string) $owner->company_name);

        return $nombre !== '' ? $nombre : trim((string) $owner->name);
    }

    /* ─────────────────────────────── registro local ─────────────────────────────── */

    /**
     * Anota (o actualiza) en el registro local un objeto que armó el asistente.
     *
     * @param  int  $owner_id
     * @param  array  $contexto  Para la cuenta publicitaria.
     * @param  string  $nivel  MetaObjetoPublicitario::NIVEL_*.
     * @param  string  $meta_id  Id en Meta.
     * @param  string  $nombre
     * @param  array  $extra  `padre_meta_id`, `etapa`, `estado_meta`, `presupuesto_diario`, `spend_cap`, `datos`, `ai_message_id`.
     * @return \App\Models\MetaObjetoPublicitario
     */
    public function registrar($owner_id, array $contexto, $nivel, $meta_id, $nombre, array $extra = [])
    {
        $fila = MetaObjetoPublicitario::where('owner_id', (int) $owner_id)->where('meta_id', (string) $meta_id)->first();

        $columnas = array_merge([
            'cuenta_publicitaria_id' => $contexto['cuenta'],
            'nivel'                  => $nivel,
            'nombre'                 => mb_substr((string) $nombre, 0, 200),
            'estado_meta'            => 'PAUSED',
        ], $extra);

        if ($fila) {

            $fila->update($columnas);

            return $fila;
        }

        return MetaObjetoPublicitario::create(array_merge($columnas, [
            'owner_id' => (int) $owner_id,
            'meta_id'  => (string) $meta_id,
        ]));
    }

    /**
     * Las campañas del registro del dueño que son «ese embudo» (el nombre base o el nombre base con un sufijo), no borradas
     * ni archivadas y de los últimos 7 días. Sirve para no volver a armar lo que un intento anterior ya dejó.
     *
     * @param  int  $owner_id
     * @param  string  $nombre_base
     * @return \Illuminate\Support\Collection  De `MetaObjetoPublicitario`, la más nueva primero.
     */
    public function embudos_del_registro($owner_id, $nombre_base)
    {
        return MetaObjetoPublicitario::where('owner_id', (int) $owner_id)
            ->where('nivel', MetaObjetoPublicitario::NIVEL_CAMPANA)
            ->whereNotIn('estado_meta', ['DELETED', 'ARCHIVED'])
            ->where('created_at', '>=', \Carbon\Carbon::now()->subDays(7))
            ->orderBy('id', 'DESC')
            ->get()
            ->filter(function ($campana) use ($nombre_base) {
                return (string) $campana->nombre === $nombre_base || strpos((string) $campana->nombre, $nombre_base . ' ') === 0;
            })
            ->values();
    }

    /**
     * El objeto del registro del dueño con ese nivel y ese nombre (y, si se pasa, esa campaña o conjunto padre).
     * Sirve para no volver a crear lo que un intento anterior ya dejó armado: sólo cuenta lo no borrado ni archivado de los últimos 7 días.
     *
     * @param  int  $owner_id
     * @param  string  $nivel  `MetaObjetoPublicitario::NIVEL_*`.
     * @param  string  $nombre
     * @param  string|null  $padre_meta_id
     * @return \App\Models\MetaObjetoPublicitario|null
     */
    public function objeto_del_registro_por_nombre($owner_id, $nivel, $nombre, $padre_meta_id = null)
    {
        $consulta = MetaObjetoPublicitario::where('owner_id', (int) $owner_id)->where('nivel', $nivel)->where('nombre', (string) $nombre);

        if (!is_null($padre_meta_id)) {

            $consulta->where('padre_meta_id', (string) $padre_meta_id);
        }

        // Nada borrado ni archivado, y nada de hace más de 7 días (no se revive un embudo viejo).
        $consulta->whereNotIn('estado_meta', ['DELETED', 'ARCHIVED'])->where('created_at', '>=', \Carbon\Carbon::now()->subDays(7));

        return $consulta->orderBy('id')->first();
    }

    /**
     * Un objeto del registro del dueño (null si no existe o si no es de ese nivel).
     *
     * @param  int  $owner_id
     * @param  string  $meta_id
     * @param  string|null  $nivel  null = cualquiera.
     * @return \App\Models\MetaObjetoPublicitario|null
     */
    public function objeto_del_registro($owner_id, $meta_id, $nivel = null)
    {
        $consulta = MetaObjetoPublicitario::where('owner_id', (int) $owner_id)->where('meta_id', (string) $meta_id);

        if (!is_null($nivel)) {

            $consulta->where('nivel', $nivel);
        }

        return $consulta->first();
    }

    /* ─────────────────────────────── crear con verificación ─────────────────────────────── */

    /**
     * Crea un objeto en Meta (campaña, conjunto o anuncio) SIN duplicar: si el POST vuelve con un error 5xx, sin
     * conexión o sin id, ANTES de reintentar se lee la cuenta buscando un objeto con ese nombre creado hace un
     * instante; si está, se adopta; si no está se reintenta UNA vez; si no se puede leer, no se escribe más.
     *
     * @param  array  $contexto
     * @param  string  $recurso  `campaigns`, `adsets` o `ads`.
     * @param  array  $datos  Cuerpo del POST (lleva `name`).
     * @return array  `['id' => '...']` o `['error' => texto]`.
     */
    public function crear_objeto(array $contexto, $recurso, array $datos)
    {
        $ruta = $contexto['cuenta'] . '/' . $recurso;

        $desde = Carbon::now()->subMinutes(self::MINUTOS_DE_ADOPCION);

        for ($intento = 1; $intento <= 2; $intento++) {

            try {

                $respuesta = $contexto['cliente']->post($ruta, $datos);

                if (!empty($respuesta['id'])) {

                    return ['id' => (string) $respuesta['id']];
                }

            } catch (MetaOperacionNoPermitidaException $e) {

                return ['error' => 'No se pudo crear: ' . $e->getMessage()];

            } catch (MetaGraphException $e) {

                // Un rechazo claro de Meta (4xx) no es ambiguo: no se creó nada.
                if ($e->status() > 0 && $e->status() < 500) {

                    return ['error' => $this->falla($contexto, $e)];
                }
            }

            // Ambiguo: puede haberse creado. Se lee antes de reintentar.
            $encontrado = $this->buscar_creado($contexto, $ruta, (string) $datos['name'], $desde);

            if (isset($encontrado['error'])) {

                return $encontrado;
            }

            if (!empty($encontrado['id'])) {

                return ['id' => (string) $encontrado['id']];
            }
        }

        return ['error' => self::REVISAR_EN_META];
    }

    /**
     * Busca en la cuenta un objeto con ese nombre exacto creado desde `$desde`.
     *
     * @param  array  $contexto
     * @param  string  $ruta  `act_1/campaigns`, etc.
     * @param  string  $nombre
     * @param  \Carbon\Carbon  $desde
     * @return array  `['id' => ...]`, `[]` si no está, o `['error' => texto]` si no se pudo leer.
     */
    protected function buscar_creado(array $contexto, $ruta, $nombre, Carbon $desde)
    {
        try {

            $lectura = $contexto['cliente']->get($ruta, [
                'fields'    => 'id,name,created_time',
                'filtering' => json_encode([['field' => 'name', 'operator' => 'EQUAL', 'value' => $nombre]]),
                'limit'     => 25,
            ]);

        } catch (MetaGraphException $e) {

            return ['error' => self::REVISAR_EN_META];
        }

        foreach ((isset($lectura['data']) && is_array($lectura['data']) ? $lectura['data'] : []) as $fila) {

            if (!is_array($fila) || empty($fila['id']) || empty($fila['created_time'])) {
                continue;
            }

            try {

                $creada = Carbon::parse($fila['created_time']);

            } catch (\Throwable $e) {

                continue;
            }

            if ($creada->gte($desde)) {

                return ['id' => (string) $fila['id']];
            }
        }

        return [];
    }

    /* ─────────────────────────────── lecturas ─────────────────────────────── */

    /**
     * Lee la estructura de la cuenta (campañas, conjuntos y anuncios con sus estados) y la devuelve anidada. Sólo lee.
     *
     * @param  int  $owner_id
     * @return array  `['cuenta','moneda','campanas' => [...]]` o `['error' => texto]`.
     */
    public function consultar_campanas($owner_id)
    {
        $contexto = $this->contexto($owner_id);

        if (isset($contexto['error'])) {

            return $contexto;
        }

        try {

            $campanas = $contexto['cliente']->get($contexto['cuenta'] . '/campaigns', [
                'fields' => 'id,name,status,effective_status,spend_cap,start_time,stop_time',
                'limit'  => 100,
            ]);

            $conjuntos = $contexto['cliente']->get($contexto['cuenta'] . '/adsets', [
                'fields' => 'id,name,campaign_id,status,effective_status,daily_budget,end_time',
                'limit'  => 200,
            ]);

            $anuncios = $contexto['cliente']->get($contexto['cuenta'] . '/ads', [
                'fields' => 'id,name,adset_id,status,effective_status',
                'limit'  => 300,
            ]);

        } catch (MetaGraphException $e) {

            return ['error' => $this->falla($contexto, $e)];
        }

        // Anuncios por conjunto.
        $anuncios_de = [];

        foreach ($this->filas($anuncios) as $anuncio) {

            $anuncios_de[(string) $anuncio['adset_id']][] = [
                'id'     => (string) $anuncio['id'],
                'nombre' => (string) $anuncio['name'],
                'estado' => isset($anuncio['effective_status']) ? (string) $anuncio['effective_status'] : (string) $anuncio['status'],
            ];
        }

        // Conjuntos por campaña.
        $conjuntos_de = [];

        foreach ($this->filas($conjuntos) as $conjunto) {

            $conjuntos_de[(string) $conjunto['campaign_id']][] = [
                'id'                 => (string) $conjunto['id'],
                'nombre'             => (string) $conjunto['name'],
                'estado'             => isset($conjunto['effective_status']) ? (string) $conjunto['effective_status'] : (string) $conjunto['status'],
                'presupuesto_diario' => isset($conjunto['daily_budget']) ? $this->a_pesos($conjunto['daily_budget'], $contexto) : null,
                'fin'                => isset($conjunto['end_time']) ? (string) $conjunto['end_time'] : null,
                'anuncios'           => isset($anuncios_de[(string) $conjunto['id']]) ? $anuncios_de[(string) $conjunto['id']] : [],
            ];
        }

        $salida = [];

        foreach ($this->filas($campanas) as $campana) {

            $salida[] = [
                'id'        => (string) $campana['id'],
                'nombre'    => (string) $campana['name'],
                'estado'    => isset($campana['effective_status']) ? (string) $campana['effective_status'] : (string) $campana['status'],
                'tope'      => isset($campana['spend_cap']) ? $this->a_pesos($campana['spend_cap'], $contexto) : null,
                'conjuntos' => isset($conjuntos_de[(string) $campana['id']]) ? $conjuntos_de[(string) $campana['id']] : [],
            ];
        }

        return ['cuenta' => $contexto['cuenta'], 'moneda' => $contexto['moneda'], 'campanas' => $salida];
    }

    /**
     * Las filas (`data`) de una respuesta de Graph que son arrays con id y nombre.
     *
     * @param  array  $respuesta
     * @return array
     */
    protected function filas(array $respuesta)
    {
        $filas = [];

        foreach ((isset($respuesta['data']) && is_array($respuesta['data']) ? $respuesta['data'] : []) as $fila) {

            if (is_array($fila) && isset($fila['id'])) {

                $filas[] = array_merge(['name' => '', 'status' => '', 'adset_id' => '', 'campaign_id' => ''], $fila);
            }
        }

        return $filas;
    }

    /* ─────────────────────────────── editar y pausar ─────────────────────────────── */

    /**
     * Edita el nombre y/o la segmentación de un conjunto que armó el asistente. NO toca presupuesto, estado ni fechas:
     * eso es de la tarjeta de gasto.
     *
     * @param  int  $owner_id
     * @param  array  $input  `conjunto_id`, `nombre?`, `segmentacion?`.
     * @return array
     */
    public function editar_conjunto($owner_id, array $input)
    {
        foreach (['presupuesto_diario', 'presupuesto', 'tope_total'] as $clave) {

            if (isset($input[$clave])) {

                return ['error' => 'El presupuesto no se cambia por acá: usá proponer_gasto_en_meta para que el dueño lo confirme.'];
            }
        }

        $conjunto_id = isset($input['conjunto_id']) ? trim((string) $input['conjunto_id']) : '';

        if (preg_match('/^[0-9]+$/', $conjunto_id) !== 1) {

            return ['error' => 'Falta el id del conjunto (conjunto_id).'];
        }

        $cambios = [];

        if (isset($input['nombre']) && trim((string) $input['nombre']) !== '') {

            $cambios['name'] = mb_substr(trim((string) $input['nombre']), 0, 200);
        }

        if (isset($input['segmentacion']) && is_array($input['segmentacion']) && count($input['segmentacion'])) {

            $cambios['targeting'] = $input['segmentacion'];
        }

        if (!count($cambios)) {

            return ['error' => 'No hay nada para cambiar: pasá un nombre nuevo o una segmentación nueva.'];
        }

        $contexto = $this->contexto($owner_id);

        if (isset($contexto['error'])) {

            return $contexto;
        }

        $fila = $this->objeto_del_registro($owner_id, $conjunto_id, MetaObjetoPublicitario::NIVEL_CONJUNTO);

        if (!$fila) {

            return ['error' => 'Ese conjunto no lo armó el asistente: sólo edito lo que armé yo. Mirá los ids con consultar_campanas_en_meta.'];
        }

        try {

            $contexto['cliente']->post($conjunto_id, $cambios);

        } catch (MetaOperacionNoPermitidaException $e) {

            return ['error' => 'No se pudo editar: ' . $e->getMessage()];

        } catch (MetaGraphException $e) {

            return ['error' => $this->falla($contexto, $e)];
        }

        if (isset($cambios['name'])) {

            $fila->update(['nombre' => $cambios['name']]);
        }

        return ['ok' => true, 'conjunto_id' => $conjunto_id, 'texto' => 'Listo: el conjunto quedó editado. Sigue en el estado que tenía.'];
    }

    /**
     * Pausa un objeto de la cuenta (campaña, conjunto o anuncio): `POST <id> {status: PAUSED}`. Pausar nunca gasta.
     *
     * @param  int  $owner_id
     * @param  array  $input  `objeto_id`, `motivo?`.
     * @return array
     */
    public function pausar($owner_id, array $input)
    {
        $objeto_id = isset($input['objeto_id']) ? trim((string) $input['objeto_id']) : '';

        if (preg_match('/^[0-9]+$/', $objeto_id) !== 1) {

            return ['error' => 'Falta el id del objeto a pausar (objeto_id, el número de la campaña, el conjunto o el anuncio).'];
        }

        $contexto = $this->contexto($owner_id, false);

        if (isset($contexto['error'])) {

            return $contexto;
        }

        try {

            $contexto['cliente']->post($objeto_id, ['status' => 'PAUSED']);

        } catch (MetaOperacionNoPermitidaException $e) {

            return ['error' => 'No se pudo pausar: ' . $e->getMessage()];

        } catch (MetaGraphException $e) {

            return ['error' => $this->falla($contexto, $e)];
        }

        $fila = $this->objeto_del_registro($owner_id, $objeto_id);

        if ($fila) {

            $fila->update(['estado_meta' => 'PAUSED']);
        }

        return ['ok' => true, 'objeto_id' => $objeto_id, 'texto' => 'Listo: quedó en pausa y no gasta.'];
    }

    /* ─────────────────────────────── videos y anuncios ─────────────────────────────── */

    /**
     * Sube un video por URL pública (`POST act_x/advideos {file_url, name}`) y espera a que Meta lo procese.
     *
     * @param  int  $owner_id
     * @param  array  $input  `nombre` y `video_url` (https) o `video_uuid` (un video editado del dueño: la URL firmada de corta vida
     *                        se la pide al admin en este momento; el id de Meta queda guardado en `meta_videos.meta_ad_video_id`).
     * @return array  `['video_id', 'estado', 'texto']` o `['error' => texto]`.
     */
    public function subir_video($owner_id, array $input)
    {
        $url = isset($input['video_url']) ? trim((string) $input['video_url']) : '';
        $nombre = isset($input['nombre']) ? trim((string) $input['nombre']) : '';
        $video_local = null;

        // Un video editado del circuito del crudo (misión meta-campanas-agente, etapa E4): se rechaza antes de tocar a Meta.
        if (isset($input['video_uuid']) && trim((string) $input['video_uuid']) !== '') {

            $video_local = MetaVideoHelper::del_dueno($owner_id, strtolower(trim((string) $input['video_uuid'])));

            if (!$video_local) {

                return ['error' => 'No encontré ese video entre los tuyos (video_uuid). Consultalos con consultar_videos_para_anuncios.'];
            }

            if ($video_local->estado !== MetaVideo::ESTADO_EDITADO) {

                return ['error' => 'Ese video todavía no está editado (estado: ' . $video_local->estado . '): sólo se puede usar uno editado.'];
            }

            $enlace = MetaVideoHelper::enlace($video_local);

            if ($enlace['status'] !== 200) {

                return ['error' => isset($enlace['body']['error']) ? (string) $enlace['body']['error'] : 'No pude pedir el enlace del video editado.'];
            }

            $url = (string) $enlace['body']['url'];
        }

        if (strpos($url, 'https://') !== 0) {

            return ['error' => 'El video tiene que estar en una dirección pública que empiece con https:// (Meta lo descarga desde ahí).'];
        }

        if ($nombre === '') {

            return ['error' => 'Falta el nombre del video (nombre).'];
        }

        $contexto = $this->contexto($owner_id);

        if (isset($contexto['error'])) {

            return $contexto;
        }

        try {

            $subida = $contexto['cliente']->post($contexto['cuenta'] . '/advideos', ['file_url' => $url, 'name' => mb_substr($nombre, 0, 200)]);

        } catch (MetaOperacionNoPermitidaException $e) {

            return ['error' => 'No se pudo subir el video: ' . $e->getMessage()];

        } catch (MetaGraphException $e) {

            return ['error' => $this->falla($contexto, $e)];
        }

        if (empty($subida['id'])) {

            return ['error' => 'Meta no devolvió el id del video: revisá tu Administrador de anuncios antes de volver a subirlo.'];
        }

        $video_id = (string) $subida['id'];

        $maximo = max(1, (int) config('services.meta.video_lecturas_maximas', 18));
        $espera = max(0, (int) config('services.meta.video_espera_segundos', 5));

        $estado = '';

        for ($lectura = 1; $lectura <= $maximo; $lectura++) {

            try {

                $respuesta = $contexto['cliente']->get($video_id, ['fields' => 'status']);

            } catch (MetaGraphException $e) {

                return ['error' => $this->falla($contexto, $e) . ' El video ' . $video_id . ' ya se subió: no lo subas de nuevo.'];
            }

            $estado = isset($respuesta['status']['video_status']) ? strtolower((string) $respuesta['status']['video_status']) : '';

            if ($estado === 'ready') {

                $this->registrar($owner_id, $contexto, MetaObjetoPublicitario::NIVEL_VIDEO, $video_id, $nombre, ['estado_meta' => 'READY']);

                if ($video_local) {

                    $video_local->meta_ad_video_id = $video_id;
                    $video_local->save();
                }

                return ['ok' => true, 'video_id' => $video_id, 'estado' => 'ready', 'texto' => 'El video quedó listo en Meta (id ' . $video_id . ').'];
            }

            if (in_array($estado, ['error', 'upload_failed', 'expired'], true)) {

                return ['error' => 'Meta no pudo procesar el video (estado ' . $estado . '). Probá con otro archivo (mp4, vertical o cuadrado, menos de 4 GB).'];
            }

            if ($espera > 0 && $lectura < $maximo) {

                sleep($espera);
            }
        }

        return ['error' => 'El video ' . $video_id . ' sigue procesándose en Meta (estado ' . $estado . '). No lo subas de nuevo: esperá unos minutos y usá ese id para crear el anuncio.', 'video_id' => $video_id];
    }

    /**
     * Crea un anuncio EN PAUSA en un conjunto que armó el asistente: primero el creativo (video, imagen o posteo
     * existente) y después el anuncio atado al conjunto.
     *
     * @param  int  $owner_id
     * Con la foto del chat (misión meta-fotos-del-chat): SÓLO `imagen_id` (explícito: el anuncio no tiene tarjeta y `con_foto` podría tomar una
     * factura recién llegada; con `con_foto` sin id es un error) usa una foto que el dueño mandó por el chat o por
     * WhatsApp como material del anuncio. Se valida primero (sin hacer pública ninguna), y la copia JPEG pública se crea recién DESPUÉS
     * de todas las validaciones y ANTES de hablar con Meta; si algo falla antes, no queda ninguna copia. Un `imagen_id` inválido es un
     * error: nunca se usa otra foto. Una `imagen_url` propia (WebP del storage) también sale como copia JPEG.
     *
     * @param  int  $owner_id
     * @param  array  $input  `conjunto_id`, `nombre`, `texto`, `titulo?`, y `video_id` o `imagen_url` o `con_foto`/`imagen_id` o `publicacion_id`.
     * @param  int|null  $ai_message_id  El mensaje `assistant` del turno (de ahí sale «la foto más nueva sin usar»).
     * @param  \App\Models\AiConversation|null  $conversacion  La conversación del dueño (hace falta para usar la foto del chat).
     * @return array
     */
    public function crear_anuncio($owner_id, array $input, $ai_message_id = null, $conversacion = null)
    {
        $conjunto_id = isset($input['conjunto_id']) ? trim((string) $input['conjunto_id']) : '';
        $nombre = isset($input['nombre']) ? trim((string) $input['nombre']) : '';
        $texto = isset($input['texto']) ? trim((string) $input['texto']) : '';
        $titulo = isset($input['titulo']) ? trim((string) $input['titulo']) : '';
        $video_id = isset($input['video_id']) ? trim((string) $input['video_id']) : '';
        $imagen_url = isset($input['imagen_url']) ? trim((string) $input['imagen_url']) : '';
        $publicacion_id = isset($input['publicacion_id']) ? trim((string) $input['publicacion_id']) : '';

        if ($nombre === '' || $texto === '') {

            return ['error' => 'Falta el nombre del anuncio (nombre) o el texto (texto).'];
        }

        $pide_foto_del_chat = MetaFotoPublicaService::pide_foto_del_chat($input);

        // 🔴 Un anuncio no tiene tarjeta de confirmación: «la foto más nueva» podría ser una factura que acaba de llegar. Por eso
        // sólo se usa una foto del chat por su imagen_id explícito, el de la foto que el dueño señaló.
        if ($pide_foto_del_chat && !MetaFotoPublicaService::hay_imagen_id($input)) {

            return ['error' => 'Para un anuncio no uso «la foto más nueva» (con_foto): puede no ser la que el dueño quiere. Pasame el imagen_id de la foto que señaló (el de la marca «[imagen_id N]» de esa foto en el historial); si no estás seguro de cuál es, preguntale.'];
        }

        if ($video_id === '' && $imagen_url === '' && $publicacion_id === '' && !$pide_foto_del_chat) {

            return ['error' => 'No hay con qué armar el anuncio: pasá un video (video_id), una imagen (imagen_url), la foto que mandó el dueño por el chat (con_foto) o un posteo ya publicado (publicacion_id).'];
        }

        if ($pide_foto_del_chat && ($video_id !== '' || $imagen_url !== '' || $publicacion_id !== '')) {

            return ['error' => 'Un anuncio lleva UN solo material: la foto del chat (con_foto / imagen_id) no se combina con video_id, imagen_url ni publicacion_id.'];
        }

        if ($imagen_url !== '' && strpos($imagen_url, 'https://') !== 0) {

            return ['error' => 'La imagen tiene que estar en una dirección pública que empiece con https://.'];
        }

        // La foto del chat se RESUELVE ahora (para que un id inválido no deje nada hecho) pero no se hace pública todavía.
        $fotos = new MetaFotoPublicaService();

        $foto_del_chat = null;

        // Nombre de la copia creada en ESTE intento (si se crea): si el anuncio falla en Meta se borra, y sólo ésa.
        $copia_de_este_intento = null;

        if ($pide_foto_del_chat) {

            $resolucion = $this->resolver_foto_del_chat($fotos, $conversacion, $ai_message_id, $input);

            if (isset($resolucion['error'])) {

                return $resolucion;
            }

            $foto_del_chat = $resolucion['foto'];
        }

        $contexto = $this->contexto($owner_id);

        if (isset($contexto['error'])) {

            return $contexto;
        }

        $conjunto = $this->objeto_del_registro($owner_id, $conjunto_id, MetaObjetoPublicitario::NIVEL_CONJUNTO);

        if (!$conjunto) {

            return ['error' => 'Ese conjunto no lo armó el asistente: sólo creo anuncios en los conjuntos que armé yo. Mirá los ids con consultar_campanas_en_meta.'];
        }

        if ($contexto['pagina_id'] === '' && $publicacion_id === '') {

            return ['error' => 'No hay una Página de Facebook elegida: pedile al dueño que la elija en Integraciones → Facebook e Instagram.'];
        }

        // Pasadas TODAS las validaciones y antes de hablar con Meta: recién ahora se hace pública la copia JPEG de la foto
        // (la del chat o la propia en WebP). Una imagen de otro host sale igual, y la portada de un video no se toca.
        if (!is_null($foto_del_chat)) {

            $copia = $fotos->copia_de_la_foto($foto_del_chat);

            if (isset($copia['error'])) {

                return $copia;
            }

            $imagen_url = $copia['url'];
            $copia_de_este_intento = $copia['nombre'];

        } elseif ($imagen_url !== '' && $video_id === '' && $publicacion_id === '') {

            $adaptada = $fotos->adaptar_url_propia($imagen_url);

            if (isset($adaptada['error'])) {

                return $adaptada;
            }

            $imagen_url = $adaptada['url'];
            $copia_de_este_intento = isset($adaptada['nombre']) ? $adaptada['nombre'] : null;
        }

        $creativo = ['name' => mb_substr($nombre, 0, 200)];

        if ($publicacion_id !== '') {

            // Un posteo que ya existe: el anuncio lo promociona tal cual.
            $creativo['object_story_id'] = $publicacion_id;

        } else {

            $historia = ['page_id' => $contexto['pagina_id']];

            if ($contexto['instagram_id'] !== '') {

                $historia['instagram_user_id'] = $contexto['instagram_id'];
            }

            if ($video_id !== '') {

                // La miniatura es obligatoria en video_data: la que pasó el dueño o la que Meta le puso al video.
                if ($imagen_url === '') {

                    try {

                        $video = $contexto['cliente']->get($video_id, ['fields' => 'status,picture']);

                    } catch (MetaGraphException $e) {

                        return ['error' => $this->falla($contexto, $e)];
                    }

                    $imagen_url = isset($video['picture']) ? (string) $video['picture'] : '';
                }

                if ($imagen_url === '') {

                    return ['error' => 'Meta todavía no generó la miniatura del video: pasá una imagen_url para usar de portada.'];
                }

                $datos_de_video = [
                    'video_id'       => $video_id,
                    'image_url'      => $imagen_url,
                    'message'        => $texto,
                    'call_to_action' => self::CTA_WHATSAPP_VIDEO,
                ];

                if ($titulo !== '') {

                    $datos_de_video['title'] = $titulo;
                }

                $historia['video_data'] = $datos_de_video;

            } else {

                $datos_de_imagen = [
                    'message'        => $texto,
                    'picture'        => $imagen_url,
                    'link'           => self::ENLACE_DE_WHATSAPP,
                    'call_to_action' => ['type' => 'WHATSAPP_MESSAGE', 'value' => ['app_destination' => 'WHATSAPP']],
                ];

                if ($titulo !== '') {

                    $datos_de_imagen['name'] = $titulo;
                }

                $historia['link_data'] = $datos_de_imagen;
            }

            $creativo['object_story_spec'] = $historia;
        }

        try {

            $creado = $contexto['cliente']->post($contexto['cuenta'] . '/adcreatives', $creativo);

        } catch (MetaOperacionNoPermitidaException $e) {

            $fotos->borrar_copia($copia_de_este_intento);

            return ['error' => 'No se pudo crear el creativo: ' . $e->getMessage()];

        } catch (MetaGraphException $e) {

            $fotos->borrar_copia($copia_de_este_intento);

            return ['error' => $this->falla($contexto, $e)];
        }

        if (empty($creado['id'])) {

            $fotos->borrar_copia($copia_de_este_intento);

            return ['error' => 'Meta no devolvió el id del creativo: revisá tu Administrador de anuncios antes de volver a intentarlo.'];
        }

        $creativo_id = (string) $creado['id'];

        $this->registrar($owner_id, $contexto, MetaObjetoPublicitario::NIVEL_CREATIVO, $creativo_id, $nombre, [
            'estado_meta' => 'CREATED', 'ai_message_id' => $ai_message_id,
        ]);

        $anuncio = $this->crear_objeto($contexto, 'ads', [
            'name'     => mb_substr($nombre, 0, 200),
            'adset_id' => $conjunto_id,
            'creative' => ['creative_id' => $creativo_id],
            'status'   => 'PAUSED',
        ]);

        if (isset($anuncio['error'])) {

            $fotos->borrar_copia($copia_de_este_intento);

            return ['error' => $anuncio['error'] . ' (El creativo ' . $creativo_id . ' ya quedó creado.)'];
        }

        $this->registrar($owner_id, $contexto, MetaObjetoPublicitario::NIVEL_ANUNCIO, $anuncio['id'], $nombre, [
            'padre_meta_id' => $conjunto_id, 'estado_meta' => 'PAUSED', 'ai_message_id' => $ai_message_id,
        ]);

        $respuesta = [
            'ok'          => true,
            'anuncio_id'  => $anuncio['id'],
            'creativo_id' => $creativo_id,
            'texto'       => 'El anuncio quedó creado EN PAUSA (id ' . $anuncio['id'] . ') en el conjunto ' . $conjunto_id . '. Todavía no gasta: para activarlo se arma la tarjeta de gasto con proponer_gasto_en_meta.',
        ];

        // Con la foto del chat: se dice cuál se usó y cuándo llegó, para que el dueño pueda corregirla (el anuncio no tiene tarjeta).
        if (!is_null($foto_del_chat)) {

            $llego = FotosDeLaConversacionIaHelper::cuando_llego($foto_del_chat);

            $respuesta['foto_usada'] = ['imagen_id' => (int) $foto_del_chat->id, 'llego' => $llego];
            $respuesta['texto'] .= ' Usé la foto imagen_id ' . (int) $foto_del_chat->id . ' que el dueño mandó ' . $llego . ': decile cuál usaste para que confirme que es la que quería.';
        }

        return $respuesta;
    }

    /**
     * La foto del chat que pidió el modelo para un anuncio, ya validada (sin hacerla pública).
     *
     * @param  \App\Services\Meta\MetaFotoPublicaService  $fotos
     * @param  \App\Models\AiConversation|null  $conversacion
     * @param  int|null  $ai_message_id  El mensaje `assistant` del turno.
     * @param  array  $input  Lo que mandó el modelo (`con_foto`, `imagen_id`).
     * @return array  `['foto' => AiMessageImagen]` o `['error' => texto]`.
     */
    protected function resolver_foto_del_chat(MetaFotoPublicaService $fotos, $conversacion, $ai_message_id, array $input)
    {
        if (!($conversacion instanceof AiConversation)) {

            return ['error' => 'La foto del chat sólo se puede usar desde una conversación con el dueño: pasame una imagen_url.'];
        }

        $mensaje = $ai_message_id ? AiMessage::find((int) $ai_message_id) : null;

        return $fotos->foto_del_chat(
            ContextoDeCargaIa::de_la_conversacion($conversacion),
            $mensaje,
            MetaFotoPublicaService::hay_imagen_id($input) ? $input['imagen_id'] : null
        );
    }
}
