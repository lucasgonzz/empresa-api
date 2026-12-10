<?php

namespace App\Http\Controllers\Helpers\asistente_ia;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Los topes por hora de las tools de listas en Excel del MCP (misión mcp-listas-excel, 10/12/2026), POR CLAVE.
 *
 * Es un freno ADEMÁS del presupuesto común del asistente (PresupuestoDeOperacionesIaHelper, 30 herramientas por minuto):
 * una automatización que se descontrola no puede disparar cientos de exportaciones o importaciones de fondo en un
 * catálogo de 800.000 artículos. En noviembre, una sola sesión de Servian hizo 31.934 pedidos en cinco horas; acá
 * cada pedido pesado es un trabajo de fondo entero, así que el techo se mide por clave y por hora.
 *
 *  - `pesada`: exportar con formato sistema + importar, juntos (config mcp_excel.pesadas_hora, 10 por hora).
 *  - `estado`: estado_exportacion + estado_importacion, juntos (config mcp_excel.estados_hora, 60 por hora).
 *
 * "Por clave" es POR PERSONA: cada persona tiene a lo sumo una clave MCP viva (McpConexionController::crear), y así
 * regenerar la clave no reinicia el cupo. El contador por hora usa el mismo esquema que el presupuesto común (un
 * contador {bucket, cantidad} de clave ESTABLE, para que el FileStore no acumule un archivo por ventana) y el mismo
 * store, bajo un lock corto. Falla CERRADO: si el store no sirve, el pedido se rechaza.
 *
 * También ofrece el candado por negocio ("una exportación y una importación a la vez") sobre ese mismo store.
 *
 * IMPORTANTE: sintaxis de PHP 7.4 estricto.
 */
class CupoDeExcelIaHelper
{
    /** Los dos tipos de cupo: la clave de config, el default y cómo se nombra en el mensaje. */
    const TIPOS = [
        'pesada' => ['config' => 'pesadas_hora', 'default' => 10, 'texto' => 'pedidos pesados'],
        'estado' => ['config' => 'estados_hora', 'default' => 60, 'texto' => 'consultas de estado'],
    ];

    /** Segundos de la ventana del cupo (una hora). */
    const VENTANA = 3600;

    /** Cuánto dura como mucho el lock corto con el que se actualiza el contador. */
    const LOCK_DEL_CONTADOR = 10;

    /**
     * Cuenta un pedido de la persona contra su cupo por hora.
     *
     * @param  int  $persona_id  La persona dueña de la clave.
     * @param  string  $tipo  'pesada' | 'estado'
     * @return array|null  null si el pedido pasa; si no, la respuesta negativa (ok false, error, retry_after).
     */
    public static function consumir($persona_id, $tipo)
    {
        $definicion = self::TIPOS[$tipo];

        $admision = null;

        try {

            // Tope vigente (config mcp_excel.*), con el default del plan si falta o es inválido.
            $tope = (int) config('proteccion_asistente.mcp_excel.' . $definicion['config'], $definicion['default']);

            if ($tope < 1) {

                $tope = $definicion['default'];
            }

            $store = self::store();

            $clave = 'asistente:v1:' . sha1(DB::connection()->getDatabaseName()) . ':persona:' . (int) $persona_id . ':excel:' . $tipo . ':hora';

            $admision = $store->lock($clave . ':lock', self::LOCK_DEL_CONTADOR);

            if (!$admision->get()) {

                $admision = null;

                return self::rechazo_por_sistema(1);
            }

            $ahora = now()->timestamp;

            $bucket = intdiv($ahora, self::VENTANA);

            $guardado = $store->get($clave);

            if ($guardado !== null && (!is_array($guardado) || !isset($guardado['bucket'], $guardado['cantidad'])
                || !is_int($guardado['bucket']) || !is_int($guardado['cantidad']) || $guardado['cantidad'] < 0)) {

                throw new \RuntimeException('El contador del cupo de Excel es inválido.');
            }

            $cantidad = $guardado !== null && $guardado['bucket'] === $bucket ? $guardado['cantidad'] : 0;

            if ($cantidad >= $tope) {

                $segundos = self::VENTANA - $ahora % self::VENTANA;

                $minutos = (int) ceil($segundos / 60);

                $rechazo = RespuestaDeCargaIa::error(
                    'Llegaste al tope de ' . $tope . ' ' . $definicion['texto'] . ' por hora de esta clave. Volvé a intentar en ' . $minutos . ' ' . ($minutos === 1 ? 'minuto' : 'minutos') . '.'
                );

                $rechazo['retry_after'] = $segundos;

                return $rechazo;
            }

            if (!$store->put($clave, ['bucket' => $bucket, 'cantidad' => $cantidad + 1], self::VENTANA * 2)) {

                throw new \RuntimeException('No se pudo guardar el contador del cupo de Excel.');
            }

            return null;

        } catch (\Throwable $e) {

            Log::error('CupoDeExcelIaHelper: el cupo de Excel no está disponible.', ['clase' => get_class($e), 'motivo' => $e->getMessage()]);

            return self::rechazo_por_sistema(5);

        } finally {

            if (!is_null($admision)) {

                try {

                    $admision->release();

                } catch (\Throwable $e) {

                    Log::error('CupoDeExcelIaHelper: no se pudo liberar el lock del contador.', ['motivo' => $e->getMessage()]);
                }
            }
        }
    }

    /**
     * Toma un candado corto por negocio sobre el store de los cupos (para "una exportación / una importación a la vez").
     *
     * @param  int  $owner_id
     * @param  string  $nombre  'exportacion' | 'importacion'
     * @param  int  $segundos  Cuánto como mucho.
     * @return \Illuminate\Contracts\Cache\Lock|null  El candado ya tomado, o null si otro lo tiene (o el store no sirve).
     */
    public static function tomar_candado($owner_id, $nombre, $segundos)
    {
        try {

            $candado = self::store()->lock(
                'asistente:v1:' . sha1(DB::connection()->getDatabaseName()) . ':negocio:' . (int) $owner_id . ':excel:' . $nombre,
                (int) $segundos
            );

            return $candado->get() ? $candado : null;

        } catch (\Throwable $e) {

            Log::error('CupoDeExcelIaHelper: no se pudo tomar el candado de ' . $nombre . '.', ['motivo' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Suelta un candado tomado con tomar_candado(), sin que una falla al soltarlo rompa el pedido.
     *
     * @param  \Illuminate\Contracts\Cache\Lock|null  $candado
     * @return void
     */
    public static function soltar_candado($candado)
    {
        if (is_null($candado)) {

            return;
        }

        try {

            $candado->release();

        } catch (\Throwable $e) {

            Log::error('CupoDeExcelIaHelper: no se pudo soltar el candado.', ['motivo' => $e->getMessage()]);
        }
    }

    /**
     * La respuesta cuando alguien más tiene el candado de ese negocio (dos pedidos pesados a la vez).
     *
     * @param  string  $que  'una exportación' | 'una importación'
     * @return array
     */
    public static function rechazo_por_candado($que)
    {
        $rechazo = RespuestaDeCargaIa::error('Hay ' . $que . ' arrancando en este momento. Esperá unos segundos y consultá su estado antes de pedir otra.');

        $rechazo['retry_after'] = 5;

        return $rechazo;
    }

    /**
     * El store de cache de los cupos del asistente (el mismo del presupuesto común). Exige un store persistente con locks.
     *
     * @return \Illuminate\Contracts\Cache\Repository
     *
     * @throws \RuntimeException
     */
    protected static function store()
    {
        $store = Cache::store(config('proteccion_asistente.store') ?: config('recursos_articulos.store'));

        $backend = $store->getStore();

        if ($backend instanceof \Illuminate\Cache\ArrayStore || $backend instanceof \Illuminate\Cache\NullStore) {

            throw new \RuntimeException('Los cupos del asistente requieren cache persistente con locks.');
        }

        return $store;
    }

    /**
     * La respuesta cuando el cupo no se puede comprobar (el store falló): se rechaza el pedido, nunca se deja pasar.
     *
     * @param  int  $segundos
     * @return array
     */
    protected static function rechazo_por_sistema($segundos)
    {
        $rechazo = RespuestaDeCargaIa::error('No se puede procesar este pedido ahora. Volvé a intentar en unos minutos.');

        $rechazo['retry_after'] = (int) $segundos;

        return $rechazo;
    }
}
