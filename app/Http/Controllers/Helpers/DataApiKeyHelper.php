<?php

namespace App\Http\Controllers\Helpers;

use App\Http\Controllers\Helpers\data_api\DataApiDatasetCatalog;
use App\Models\DataApiKey;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Logica de las claves de acceso a datos (mision api-datos-tableros, f2): crear, listar, revocar, validar y
 * registrar el uso. Los controladores solo traducen request y respuesta.
 *
 * 🔴 La clave en claro existe un instante: la genera `crear()`, se devuelve en el 201 y no se guarda en ningun
 * lado (ni base, ni log, ni registro de uso). En la base queda su sha256.
 */
class DataApiKeyHelper
{
    /** Prefijo de toda clave: permite reconocerla en un escaneo de secretos. */
    const PREFIJO = 'ccd_';

    /** Caracteres aleatorios despues del prefijo (~285 bits). */
    const LARGO_ALEATORIO = 48;

    /** Largo maximo del nombre. */
    const LARGO_MAXIMO_DEL_NOMBRE = 60;

    /**
     * Valida un pedido de nueva clave.
     *
     * @param int $owner_id
     * @param mixed $nombre
     * @param mixed $alcances
     * @return string|null  El mensaje de error, o null si esta todo bien.
     */
    public static function validar($owner_id, $nombre, $alcances)
    {
        $nombre = is_string($nombre) ? trim($nombre) : '';

        if ($nombre === '') {
            return 'Escribí un nombre para la clave.';
        }

        if (mb_strlen($nombre) > self::LARGO_MAXIMO_DEL_NOMBRE) {
            return 'El nombre puede tener hasta ' . self::LARGO_MAXIMO_DEL_NOMBRE . ' caracteres.';
        }

        if (!is_array($alcances) || !count($alcances)) {
            return 'Elegí al menos un conjunto de datos.';
        }

        $disponibles = DataApiDatasetCatalog::available_slugs($owner_id);

        foreach ($alcances as $alcance) {
            if (!is_string($alcance) || !in_array($alcance, $disponibles, true)) {
                return "El conjunto de datos '" . (is_string($alcance) ? $alcance : '?') . "' no existe o no está disponible";
            }
        }

        return null;
    }

    /**
     * Crea una clave. Respeta el tope de claves activas con el dueño bloqueado (dos pedidos a la vez no lo pasan).
     *
     * @param int $owner_id
     * @param int|null $persona_id  Quien la crea (auditoria).
     * @param string $nombre
     * @param array $alcances
     * @return array  ['model' => DataApiKey, 'clave' => texto en claro] o ['error' => mensaje].
     */
    public static function crear($owner_id, $persona_id, $nombre, array $alcances)
    {
        $clave = self::PREFIJO . Str::random(self::LARGO_ALEATORIO);

        return DB::transaction(function () use ($owner_id, $persona_id, $nombre, $alcances, $clave) {

            // Candado sobre la fila del dueño: dos creaciones simultaneas se hacen en fila.
            DB::table('users')->where('id', $owner_id)->lockForUpdate()->value('id');

            $tope = (int) config('api_datos.max_claves');

            $activas = DataApiKey::where('user_id', $owner_id)->whereNull('revoked_at')->count();

            if ($activas >= $tope) {
                return ['error' => 'Podés tener hasta ' . $tope . ' claves activas: revocá una para crear otra'];
            }

            $modelo = DataApiKey::create([
                'user_id'            => $owner_id,
                'created_by_user_id' => $persona_id,
                'name'               => trim($nombre),
                'token_hash'         => hash('sha256', $clave),
                'token_prefix'       => substr($clave, 0, 10),
                'scopes'             => array_values(array_unique($alcances)),
            ]);

            return ['model' => $modelo, 'clave' => $clave];
        });
    }

    /**
     * Revoca una clave del dueño (queda la fila con `revoked_at`).
     *
     * @param int $owner_id
     * @param int $id
     * @return DataApiKey|null  null si no existe o es de otro dueño.
     */
    public static function revocar($owner_id, $id)
    {
        $modelo = DataApiKey::where('id', $id)->where('user_id', $owner_id)->first();

        if (is_null($modelo)) {
            return null;
        }

        if (is_null($modelo->revoked_at)) {
            $modelo->revoked_at = Carbon::now();
            $modelo->save();
        }

        return $modelo;
    }

    /**
     * Las claves del dueño con su uso de los ultimos 30 dias. De paso borra del registro de uso de ESTE dueño lo
     * que supera la retencion (no hay tarea programada: se poda al listar).
     *
     * @param int $owner_id
     * @return array  Arreglos listos para el JSON (sin el hash).
     */
    public static function listado($owner_id)
    {
        DB::table('data_api_requests')
            ->where('user_id', $owner_id)
            ->where('created_at', '<', Carbon::now()->subDays((int) config('api_datos.retencion_dias')))
            ->delete();

        $uso = DB::table('data_api_requests')
            ->where('user_id', $owner_id)
            ->where('created_at', '>=', Carbon::now()->subDays(30))
            ->groupBy('data_api_key_id')
            ->get(['data_api_key_id', DB::raw('COUNT(*) as consultas'), DB::raw('COALESCE(SUM(`rows`), 0) as filas')]);

        $por_clave = [];

        foreach ($uso as $fila) {
            $por_clave[$fila->data_api_key_id] = $fila;
        }

        $modelos = [];

        foreach (DataApiKey::where('user_id', $owner_id)->orderBy('id', 'desc')->get() as $clave) {
            $propio = isset($por_clave[$clave->id]) ? $por_clave[$clave->id] : null;

            $arreglo = $clave->toArray();
            $arreglo['ultimo_uso_at'] = $arreglo['last_used_at'];
            $arreglo['ultimo_uso_ip'] = $arreglo['last_used_ip'];
            $arreglo['consultas_30_dias'] = is_null($propio) ? 0 : (int) $propio->consultas;
            $arreglo['filas_30_dias'] = is_null($propio) ? 0 : (int) $propio->filas;

            $modelos[] = $arreglo;
        }

        return $modelos;
    }

    /**
     * El catalogo de datasets para la pantalla: los 11 con su disponibilidad para el dueño.
     *
     * @param int $owner_id
     * @return array
     */
    public static function catalogo($owner_id)
    {
        $modelos = [];

        foreach (DataApiDatasetCatalog::slugs() as $slug) {
            $dataset = DataApiDatasetCatalog::make($slug);

            $modelos[] = [
                'slug'         => $slug,
                'nombre'       => $dataset->name(),
                'descripcion'  => $dataset->description(),
                'columnas'     => $dataset->columns(),
                'filtro_fecha' => $dataset->date_column(),
                'disponible'   => $dataset->available_for($owner_id),
            ];
        }

        return $modelos;
    }

    /**
     * Registra una consulta con clave valida y marca el ultimo uso de la clave. Nunca guarda la clave ni la URL.
     *
     * @param DataApiKey $clave
     * @param string $dataset
     * @param string $formato  json | csv
     * @param int $filas
     * @param int $estado  Estado HTTP de la respuesta.
     * @param string|null $ip
     * @param float $inicio  microtime(true) al empezar.
     * @return void
     */
    public static function registrar_uso(DataApiKey $clave, $dataset, $formato, $filas, $estado, $ip, $inicio)
    {
        $ahora = Carbon::now();

        DB::table('data_api_requests')->insert([
            'user_id'         => $clave->user_id,
            'data_api_key_id' => $clave->id,
            'dataset'         => substr((string) $dataset, 0, 40),
            'format'          => $formato,
            'rows'            => (int) $filas,
            'status'          => (int) $estado,
            'ip'              => substr((string) $ip, 0, 45),
            'duration_ms'     => (int) round((microtime(true) - $inicio) * 1000),
            'created_at'      => $ahora,
        ]);

        DB::table('data_api_keys')->where('id', $clave->id)->update([
            'last_used_at' => $ahora,
            'last_used_ip' => substr((string) $ip, 0, 45),
        ]);
    }
}
