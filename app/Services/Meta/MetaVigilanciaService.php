<?php

namespace App\Services\Meta;

use App\Http\Controllers\Helpers\asistente_ia\AsistenteCanalHelper;
use App\Models\AiAvisoDelAsistente;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\MetaObjetoPublicitario;
use App\Models\User;
use Carbon\Carbon;

/**
 * La vigilancia de las campañas de Meta que armó el asistente (misión meta-campanas-agente, 14/12/2026, etapa E1).
 *
 * Corre cada hora (`meta:vigilar-campanas`) y SÓLO mira los objetos del registro `meta_objetos_publicitarios` que están
 * ACTIVE. Tres reglas:
 *  - R1: un anuncio DISAPPROVED se pausa (`POST <ad> {status: PAUSED}`), con el motivo que dio Meta.
 *  - R2: un conjunto se pausa si en los últimos 3 días el costo por resultado supera 2,5 veces el de los 14 días
 *    anteriores (con referencia: al menos 5 resultados) o, sin referencia, si gastó 3 veces su presupuesto diario sin un
 *    solo resultado.
 *  - R3: una campaña que gastó el 90 % de su tope sólo AVISA (Meta frena sola al llegar al tope).
 *
 * 🔴 Esta clase JAMÁS activa nada ni toca plata: lo único que escribe en Meta es `{status: PAUSED}`. Cada pausa deja
 * `pausado_automaticamente_at` y `motivo_pausa` en el registro, un `AiAvisoDelAsistente` (uno por objeto por día, con
 * un uuid determinístico) que sale por el camino de avisos del admin, y un mensaje del asistente en la conversación del
 * dueño (la ventana de WhatsApp puede estar cerrada).
 *
 * PHP 7.4: sin match, sin propiedades tipadas, sin str_contains, sin nullsafe, sin argumentos nombrados.
 */
class MetaVigilanciaService extends MetaMetricasService
{
    /** Días «recientes» que se comparan contra la referencia. */
    const DIAS_RECIENTES = 3;

    /** Días de la referencia (los anteriores a los recientes). */
    const DIAS_DE_REFERENCIA = 14;

    /** Resultados mínimos de la referencia para poder comparar costos. */
    const RESULTADOS_DE_REFERENCIA = 5;

    /** Veces el costo de referencia a partir de las cuales se pausa. */
    const VECES_EL_COSTO = 2.5;

    /** Veces el presupuesto diario gastadas sin resultados (sin referencia) para pausar. */
    const VECES_EL_PRESUPUESTO = 3;

    /** Parte del tope de gasto a partir de la cual se avisa. */
    const PARTE_DEL_TOPE = 0.9;

    /**
     * ¿Hay algo ACTIVE en el registro de este dueño (o de cualquiera si es null)?
     *
     * @param  int|null  $owner_id
     * @return bool
     */
    public static function hay_activos($owner_id = null)
    {
        $consulta = MetaObjetoPublicitario::where('estado_meta', 'ACTIVE');

        if (!is_null($owner_id)) {

            $consulta->where('owner_id', (int) $owner_id);
        }

        return $consulta->exists();
    }

    /**
     * Vigila las campañas de un dueño.
     *
     * @param  \App\Models\User  $dueno
     * @return int  Cuántos avisos nuevos dejó.
     */
    public function vigilar(User $dueno)
    {
        if (!config('services.meta.anuncios_disponibles') || !self::hay_activos($dueno->id)) {

            return 0;
        }

        $base = new MetaAnunciosService();

        $meta = $base->contexto($dueno->id);

        if (isset($meta['error'])) {

            return 0;
        }

        $avisos = 0;

        $avisos += $this->anuncios_rechazados($dueno, $meta);
        $avisos += $this->conjuntos_que_no_rinden($dueno, $meta);
        $avisos += $this->campanas_cerca_del_tope($dueno, $meta);

        return $avisos;
    }

    /**
     * R1: pausa los anuncios ACTIVE que Meta rechazó.
     *
     * @param  \App\Models\User  $dueno
     * @param  array  $meta  Contexto de la cuenta.
     * @return int
     */
    protected function anuncios_rechazados(User $dueno, array $meta)
    {
        $avisos = 0;

        $anuncios = MetaObjetoPublicitario::where('owner_id', (int) $dueno->id)
            ->where('nivel', MetaObjetoPublicitario::NIVEL_ANUNCIO)
            ->where('estado_meta', 'ACTIVE')
            ->orderBy('id')
            ->get();

        foreach ($anuncios as $anuncio) {

            if ($this->aviso_de_hoy($dueno, AiAvisoDelAsistente::TIPO_META_PAUSA, $anuncio->meta_id)) {
                continue;
            }

            try {

                $estado = $meta['cliente']->get((string) $anuncio->meta_id, ['fields' => 'effective_status,ad_review_feedback']);

            } catch (MetaGraphException $e) {

                continue;
            }

            if (!isset($estado['effective_status']) || (string) $estado['effective_status'] !== 'DISAPPROVED') {
                continue;
            }

            $motivo_de_meta = $this->motivo_de_rechazo($estado);

            $motivo = 'Meta rechazó el anuncio' . ($motivo_de_meta !== '' ? ': ' . $motivo_de_meta : '');

            $texto = 'Pausé el anuncio «' . $anuncio->nombre . '» porque Meta lo rechazó' . ($motivo_de_meta !== '' ? ' (' . $motivo_de_meta . ')' : '')
                . '. Cambiá el texto o el material y te armo uno nuevo en pausa.';

            if ($this->pausar_y_avisar($dueno, $meta, $anuncio, $motivo, $texto, AiAvisoDelAsistente::TIPO_META_PAUSA)) {

                $avisos++;
            }
        }

        return $avisos;
    }

    /**
     * El motivo del rechazo de un anuncio, de `ad_review_feedback.global` (los títulos de cada motivo y su explicación).
     *
     * @param  array  $estado  Lo que devolvió Graph.
     * @return string
     */
    protected function motivo_de_rechazo(array $estado)
    {
        $partes = [];

        if (isset($estado['ad_review_feedback']['global']) && is_array($estado['ad_review_feedback']['global'])) {

            foreach ($estado['ad_review_feedback']['global'] as $titulo => $explicacion) {

                $partes[] = trim((string) $titulo) . (is_string($explicacion) && trim($explicacion) !== '' ? ' - ' . trim($explicacion) : '');
            }
        }

        return implode('; ', $partes);
    }

    /**
     * R2: pausa los conjuntos ACTIVE cuyo gasto reciente no rinde.
     *
     * @param  \App\Models\User  $dueno
     * @param  array  $meta
     * @return int
     */
    protected function conjuntos_que_no_rinden(User $dueno, array $meta)
    {
        $conjuntos = MetaObjetoPublicitario::where('owner_id', (int) $dueno->id)
            ->where('nivel', MetaObjetoPublicitario::NIVEL_CONJUNTO)
            ->where('estado_meta', 'ACTIVE')
            ->orderBy('id')
            ->get();

        if (!$conjuntos->count()) {

            return 0;
        }

        $hoy = Carbon::today();

        // Un solo pedido cubre la referencia y los días recientes.
        try {

            $respuesta = $meta['cliente']->get($meta['cuenta'] . '/insights', [
                'level'          => 'adset',
                'time_increment' => 1,
                'time_range'     => json_encode([
                    'since' => $hoy->copy()->subDays(self::DIAS_RECIENTES + self::DIAS_DE_REFERENCIA - 1)->format('Y-m-d'),
                    'until' => $hoy->format('Y-m-d'),
                ]),
                'fields'         => 'campaign_id,adset_id,adset_name,spend,actions',
                'limit'          => self::MAXIMO_DE_FILAS,
            ]);

        } catch (MetaGraphException $e) {

            return 0;
        }

        // Los últimos 3 días son hoy-2, hoy-1 y hoy (la referencia llega hasta hoy-3).
        $inicio_reciente = $hoy->copy()->subDays(self::DIAS_RECIENTES - 1)->format('Y-m-d');

        // Acumulados por conjunto: gasto y resultados de los días recientes y de la referencia.
        $acumulado = [];

        foreach ((isset($respuesta['data']) && is_array($respuesta['data']) ? $respuesta['data'] : []) as $fila) {

            if (!is_array($fila) || empty($fila['adset_id']) || empty($fila['date_start'])) {
                continue;
            }

            $id = (string) $fila['adset_id'];

            if (!isset($acumulado[$id])) {

                $acumulado[$id] = ['reciente_gasto' => 0.0, 'reciente_resultados' => 0, 'referencia_gasto' => 0.0, 'referencia_resultados' => 0];
            }

            $clave = (string) $fila['date_start'] >= $inicio_reciente ? 'reciente' : 'referencia';

            $acumulado[$id][$clave . '_gasto'] += isset($fila['spend']) ? (float) $fila['spend'] : 0.0;
            $acumulado[$id][$clave . '_resultados'] += $this->resultados_que_cuentan($this->resultados(isset($fila['actions']) && is_array($fila['actions']) ? $fila['actions'] : []));
        }

        $avisos = 0;

        foreach ($conjuntos as $conjunto) {

            $id = (string) $conjunto->meta_id;

            if (!isset($acumulado[$id]) || $acumulado[$id]['reciente_gasto'] <= 0) {
                continue;
            }

            if ($this->aviso_de_hoy($dueno, AiAvisoDelAsistente::TIPO_META_PAUSA, $id)) {
                continue;
            }

            $dato = $acumulado[$id];

            $motivo = null;

            if ($dato['referencia_resultados'] >= self::RESULTADOS_DE_REFERENCIA) {

                $costo_de_referencia = $dato['referencia_gasto'] / $dato['referencia_resultados'];

                $costo_reciente = $dato['reciente_gasto'] / max(1, $dato['reciente_resultados']);

                if ($costo_reciente > self::VECES_EL_COSTO * $costo_de_referencia) {

                    $motivo = 'el costo por resultado de los últimos ' . self::DIAS_RECIENTES . ' días ($ ' . number_format($costo_reciente, 0, ',', '.')
                        . ') es más de 2,5 veces el de las dos semanas anteriores ($ ' . number_format($costo_de_referencia, 0, ',', '.') . ')';
                }

            } elseif ($dato['reciente_resultados'] === 0 && !is_null($conjunto->presupuesto_diario) && (int) $conjunto->presupuesto_diario > 0) {

                $diario = (new MetaAnunciosService())->a_pesos((int) $conjunto->presupuesto_diario, $meta);

                if ($dato['reciente_gasto'] >= self::VECES_EL_PRESUPUESTO * $diario) {

                    $motivo = 'gastó $ ' . number_format($dato['reciente_gasto'], 0, ',', '.') . ' en ' . self::DIAS_RECIENTES
                        . ' días (3 veces su presupuesto diario) sin un solo resultado';
                }
            }

            if (is_null($motivo)) {
                continue;
            }

            $texto = 'Pausé el conjunto «' . $conjunto->nombre . '» porque el gasto no está rindiendo: ' . $motivo
                . '. Si querés lo revisamos y lo volvés a activar con una tarjeta.';

            if ($this->pausar_y_avisar($dueno, $meta, $conjunto, 'Gasto sin rendimiento: ' . $motivo, $texto, AiAvisoDelAsistente::TIPO_META_PAUSA)) {

                $avisos++;
            }
        }

        return $avisos;
    }

    /**
     * R3: avisa (sin pausar) de las campañas ACTIVE que ya gastaron el 90 % de su tope.
     *
     * @param  \App\Models\User  $dueno
     * @param  array  $meta
     * @return int
     */
    protected function campanas_cerca_del_tope(User $dueno, array $meta)
    {
        $campanas = MetaObjetoPublicitario::where('owner_id', (int) $dueno->id)
            ->where('nivel', MetaObjetoPublicitario::NIVEL_CAMPANA)
            ->where('estado_meta', 'ACTIVE')
            ->whereNotNull('spend_cap')
            ->where('spend_cap', '>', 0)
            ->orderBy('id')
            ->get();

        if (!$campanas->count()) {

            return 0;
        }

        try {

            // El tope (`spend_cap`) es de toda la vida de la campaña: se lee el gasto de toda su vida, no de una ventana.
            $respuesta = $meta['cliente']->get($meta['cuenta'] . '/insights', [
                'level'       => 'campaign',
                'date_preset' => 'maximum',
                'fields'      => 'campaign_id,campaign_name,spend',
                'limit'      => self::MAXIMO_DE_FILAS,
            ]);

        } catch (MetaGraphException $e) {

            return 0;
        }

        $gastado = [];

        foreach ((isset($respuesta['data']) && is_array($respuesta['data']) ? $respuesta['data'] : []) as $fila) {

            if (is_array($fila) && !empty($fila['campaign_id'])) {

                $id = (string) $fila['campaign_id'];

                $gastado[$id] = (isset($gastado[$id]) ? $gastado[$id] : 0.0) + (isset($fila['spend']) ? (float) $fila['spend'] : 0.0);
            }
        }

        $avisos = 0;

        foreach ($campanas as $campana) {

            $id = (string) $campana->meta_id;

            $tope = (new MetaAnunciosService())->a_pesos((int) $campana->spend_cap, $meta);

            if (!isset($gastado[$id]) || $tope <= 0 || $gastado[$id] < self::PARTE_DEL_TOPE * $tope) {
                continue;
            }

            if ($this->aviso_de_hoy($dueno, AiAvisoDelAsistente::TIPO_META_TOPE, $id)) {
                continue;
            }

            $texto = 'La campaña «' . $campana->nombre . '» ya gastó $ ' . number_format($gastado[$id], 0, ',', '.') . ' de su tope de $ '
                . number_format($tope, 0, ',', '.') . ' (más del 90 %). Meta la frena sola al llegar al tope; si querés seguir, te armo la tarjeta para subirlo.';

            $this->dejar_aviso($dueno, AiAvisoDelAsistente::TIPO_META_TOPE, $id, $texto);

            $avisos++;
        }

        return $avisos;
    }

    /**
     * Pausa un objeto en Meta (lo ÚNICO que escribe esta clase), actualiza el registro y deja el aviso.
     *
     * @param  \App\Models\User  $dueno
     * @param  array  $meta
     * @param  \App\Models\MetaObjetoPublicitario  $objeto
     * @param  string  $motivo  Para `motivo_pausa`.
     * @param  string  $texto  Para el aviso.
     * @param  string  $tipo
     * @return bool  true si quedó pausado y avisado.
     */
    protected function pausar_y_avisar(User $dueno, array $meta, MetaObjetoPublicitario $objeto, $motivo, $texto, $tipo)
    {
        try {

            // 🔴 Sólo PAUSED: la vigilancia nunca manda ACTIVE ni toca plata.
            $meta['cliente']->post((string) $objeto->meta_id, ['status' => 'PAUSED']);

        } catch (MetaOperacionNoPermitidaException $e) {

            return false;

        } catch (MetaGraphException $e) {

            return false;
        }

        $objeto->update([
            'estado_meta'                => 'PAUSED',
            'pausado_automaticamente_at' => Carbon::now(),
            'motivo_pausa'               => mb_substr((string) $motivo, 0, 250),
        ]);

        $this->dejar_aviso($dueno, $tipo, (string) $objeto->meta_id, $texto);

        return true;
    }

    /**
     * El uuid determinístico de un aviso (uno por objeto, por tipo y por día), con forma de UUID para entrar en 36 caracteres.
     *
     * @param  string  $tipo
     * @param  string  $meta_id
     * @return string
     */
    public static function uuid_del_aviso($tipo, $meta_id)
    {
        $hash = md5($tipo . ':' . $meta_id . ':' . Carbon::today()->format('Y-m-d'));

        return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-' . substr($hash, 12, 4) . '-' . substr($hash, 16, 4) . '-' . substr($hash, 20, 12);
    }

    /**
     * ¿Ya hay un aviso de este tipo para este objeto hoy?
     *
     * @param  \App\Models\User  $dueno
     * @param  string  $tipo
     * @param  string  $meta_id
     * @return bool
     */
    protected function aviso_de_hoy(User $dueno, $tipo, $meta_id)
    {
        return AiAvisoDelAsistente::where('owner_id', (int) $dueno->id)
            ->where('tipo', $tipo)
            ->where('uuid', self::uuid_del_aviso($tipo, $meta_id))
            ->exists();
    }

    /**
     * Deja el aviso (para el camino de avisos del admin) y el mensaje del asistente en la conversación del dueño.
     *
     * @param  \App\Models\User  $dueno
     * @param  string  $tipo
     * @param  string  $meta_id
     * @param  string  $texto
     * @return void
     */
    protected function dejar_aviso(User $dueno, $tipo, $meta_id, $texto)
    {
        $conversacion = AsistenteCanalHelper::conversacion_vigente($dueno);

        if (!$conversacion) {

            $conversacion = AiConversation::create([
                'user_id'         => $dueno->id,
                'auth_user_id'    => $dueno->id,
                'origen'          => AiConversation::ORIGEN_WHATSAPP,
                'titulo'          => 'Avisos de anuncios en Meta',
                'last_message_at' => Carbon::now(),
            ]);
        }

        $mensaje = AiMessage::create([
            'ai_conversation_id' => $conversacion->id,
            'rol'                => 'assistant',
            'contenido'          => $texto,
            'estado'             => 'listo',
            'canal'              => AiMessage::CANAL_SISTEMA,
        ]);

        $conversacion->last_message_at = Carbon::now();
        $conversacion->save();

        AiAvisoDelAsistente::create([
            'uuid'               => self::uuid_del_aviso($tipo, $meta_id),
            'owner_id'           => (int) $dueno->id,
            'ai_conversation_id' => (int) $conversacion->id,
            'ai_message_id'      => (int) $mensaje->id,
            'tipo'               => $tipo,
            'texto'              => $texto,
        ]);
    }
}
